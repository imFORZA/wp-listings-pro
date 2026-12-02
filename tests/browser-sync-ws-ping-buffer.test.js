'use strict';

/**
 * Spec for the browser-sync WebSocket server started by the default gulp task.
 *
 * gulpfile.js default task calls browserSync.init({ proxy: WEBSITE }). That
 * starts browser-sync's socket.io / engine.io server on the HTTP port. engine.io
 * builds that server with the nested ws package and leaves automatic Pong
 * responses enabled. A peer that can open that socket can send Ping frames and
 * stop reading. These tests fail while those Pong frames are queued without a
 * pending-response bound, and pass once that queue is bounded (the connection
 * is closed, or the buffered output stays within the bound below).
 *
 * The ws 6.1.2 copy at the top of the lockfile is not covered. browser-sync-ui
 * depends on socket.io-client, which depends on that copy, but no server in
 * this repository requires socket.io-client or constructs a WebSocket server
 * from it.
 *
 * Run (dependencies must already be installed from the lockfile):
 *   npm ci --ignore-scripts
 *   node --test tests/browser-sync-ws-ping-buffer.test.js
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const http = require('http');
const net = require('net');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const browserSync = require('browser-sync');

// 60 automatic pongs of the maximum control-frame payload (125 bytes) plus a
// small header are under 16 KiB. 256 KiB is above that default pending-pong
// cap and below the growth seen when the queue is unbounded.
const PONG_BUFFER_BOUND = 256 * 1024;
const PING_PAYLOAD = Buffer.alloc(125, 0x61);

function maskedFrame(opcode, payload) {
  const mask = crypto.randomBytes(4);
  const header = Buffer.alloc(6);
  header[0] = 0x80 | opcode;
  header[1] = 0x80 | payload.length;
  mask.copy(header, 2);
  const masked = Buffer.alloc(payload.length);
  for (let i = 0; i < payload.length; i++) {
    masked[i] = payload[i] ^ mask[i % 4];
  }
  return Buffer.concat([header, masked]);
}

function listen(server, host) {
  return new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, host, () => resolve(server.address()));
  });
}

function startBrowserSync(proxy) {
  return new Promise((resolve, reject) => {
    const bs = browserSync.create('ws-ping-' + crypto.randomBytes(4).toString('hex'));
    const sockets = [];
    const timer = setTimeout(() => {
      reject(new Error('browser-sync init timed out'));
    }, 15000);
    bs.init(
      {
        proxy: proxy,
        // The gulp task does not set these. They keep the test from opening a
        // browser or waiting on a DNS lookup; they do not change the socket
        // server, its path, or the address it binds.
        open: false,
        online: false,
        logLevel: 'silent',
        notify: false
      },
      (err, instance) => {
        clearTimeout(timer);
        if (err) {
          reject(err);
          return;
        }
        instance.server.on('connection', (sock) => {
          sockets.push(sock);
        });
        resolve({ bs: instance, sockets: sockets });
      }
    );
  });
}

function upgrade(port, socketPath) {
  return new Promise((resolve, reject) => {
    const client = net.connect({ host: '127.0.0.1', port: port });
    const fail = (err) => {
      client.destroy();
      reject(err);
    };
    client.once('error', fail);
    client.once('connect', () => {
      const key = crypto.randomBytes(16).toString('base64');
      client.write(
        'GET ' + socketPath + '/?EIO=3&transport=websocket HTTP/1.1\r\n' +
          'Host: 127.0.0.1:' + port + '\r\n' +
          'Upgrade: websocket\r\n' +
          'Connection: Upgrade\r\n' +
          'Sec-WebSocket-Key: ' + key + '\r\n' +
          'Sec-WebSocket-Version: 13\r\n' +
          '\r\n'
      );
    });
    let buf = Buffer.alloc(0);
    const onData = (chunk) => {
      buf = Buffer.concat([buf, chunk]);
      const headerEnd = buf.indexOf('\r\n\r\n');
      if (headerEnd === -1) return;
      client.off('data', onData);
      client.pause();
      const rest = buf.subarray(headerEnd + 4);
      if (rest.length) client.unshift(rest);
      const status = buf.subarray(0, buf.indexOf('\r\n')).toString('latin1');
      resolve({ client: client, status: status });
    };
    client.on('data', onData);
  });
}

function floodPings(client, serverSock) {
  const frame = maskedFrame(0x9, PING_PAYLOAD);
  let sent = 0;
  return new Promise((resolve) => {
    let settled = false;
    const finish = (reason) => {
      if (settled) return;
      settled = true;
      resolve({
        reason: reason,
        sent: sent,
        writableLength: serverSock.writableLength,
        destroyed: serverSock.destroyed || !serverSock.writable
      });
    };
    client.on('error', () => finish('client-error'));
    client.on('close', () => finish('client-close'));
    serverSock.on('close', () => finish('server-close'));
    const pump = () => {
      if (settled) return;
      if (serverSock.destroyed || client.destroyed) {
        finish('destroyed');
        return;
      }
      let ok = true;
      let batch = 0;
      try {
        while (ok && batch < 200 && sent < 200000 && !serverSock.destroyed) {
          ok = client.write(frame);
          sent += 1;
          batch += 1;
        }
      } catch (err) {
        finish('write-error');
        return;
      }
      if (serverSock.writableLength > PONG_BUFFER_BOUND) {
        finish('over-bound');
        return;
      }
      if (sent >= 200000) {
        finish('sent-cap');
        return;
      }
      setImmediate(pump);
    };
    pump();
    setTimeout(() => finish('timeout'), 10000);
  });
}

async function assertPongsAreBounded(proxy) {
  const started = await startBrowserSync(proxy);
  const address = started.bs.server.address();
  assert.ok(address && typeof address.port === 'number', 'browser-sync did not listen');
  const socketPath = started.bs.options.getIn(['socket', 'path']);
  let client;
  try {
    const upgraded = await upgrade(address.port, socketPath);
    client = upgraded.client;
    assert.equal(
      upgraded.status,
      'HTTP/1.1 101 Switching Protocols',
      'engine.io did not accept a WebSocket upgrade on ' + socketPath
    );
    const serverSock = started.sockets[started.sockets.length - 1];
    assert.ok(serverSock, 'no server socket for the peer connection');
    const result = await floodPings(client, serverSock);
    assert.ok(
      result.sent > 0,
      'peer could not send a Ping on the upgraded socket'
    );
    assert.ok(
      result.destroyed || result.writableLength <= PONG_BUFFER_BOUND,
      'automatic Pong responses were buffered without a pending-response bound ' +
        '(writableLength=' + result.writableLength +
        ', sent=' + result.sent +
        ', reason=' + result.reason +
        ', destroyed=' + result.destroyed + ')'
    );
  } finally {
    if (client) client.destroy();
    started.bs.exit();
  }
}

test('gulpfile default task is the browser-sync proxy entry point', () => {
  const gulpfile = fs.readFileSync(path.join(__dirname, '..', 'gulpfile.js'), 'utf8');
  assert.match(gulpfile, /browserSync\s*=\s*require\('browser-sync'\)\.create\(\)/);
  assert.match(
    gulpfile,
    /gulp\.task\(\s*'default'[\s\S]*browserSync\.init\(\s*\{\s*proxy:\s*WEBSITE\s*\}\s*\)/
  );
});

test('proxy server bounds automatic Pong buffering for a peer that stops reading', { timeout: 20000 }, async () => {
  const target = http.createServer((req, res) => {
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    res.end('<!doctype html><html><body>ok</body></html>');
  });
  await listen(target, '127.0.0.1');
  try {
    await assertPongsAreBounded('http://127.0.0.1:' + target.address().port);
  } finally {
    target.close();
  }
});

test('empty proxy from the committed gulp config bounds automatic Pong buffering', { timeout: 20000 }, async () => {
  const conf = fs.readFileSync(path.join(__dirname, '..', 'gulpconf.js'), 'utf8');
  assert.match(conf, /WEBSITE\s*=\s*''/);
  await assertPongsAreBounded('');
});
