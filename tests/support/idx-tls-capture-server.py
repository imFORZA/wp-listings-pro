#!/usr/bin/env python3
"""Local TLS peer that records the HTTP request after the handshake.

The plugin talks to api.idxbroker.com. The test points that name at this
process and presents either an untrusted certificate or one signed by a CA
the test installed. Application data (including request headers) arrives
only after the client finishes the handshake.
"""

import os
import ssl
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

cert_path, key_path, host, port, capture_path, pid_path = sys.argv[1:7]


class CaptureHandler(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.1'

    def _capture(self):
        length = int(self.headers.get('Content-Length', '0') or 0)
        body = self.rfile.read(length) if length else b''
        with open(capture_path, 'ab') as handle:
            handle.write(b'---\n')
            handle.write(('%s %s\n' % (self.command, self.path)).encode('iso-8859-1', 'replace'))
            handle.write(str(self.headers).encode('iso-8859-1', 'replace'))
            handle.write(body)
            handle.write(b'\n')
            handle.flush()
            os.fsync(handle.fileno())

    def _reply(self, code, payload):
        data = payload.encode('ascii')
        self.send_response(code)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.send_header('Connection', 'close')
        self.end_headers()
        if data and self.command != 'HEAD':
            self.wfile.write(data)

    def do_GET(self):
        self._capture()
        self._reply(200, '[]')

    def do_POST(self):
        self._capture()
        self._reply(200, '[]')

    def do_DELETE(self):
        self._capture()
        self._reply(204, '')

    def log_message(self, fmt, *args):
        return


class ReuseServer(ThreadingHTTPServer):
    allow_reuse_address = True


def main():
    with open(pid_path, 'w') as handle:
        handle.write(str(os.getpid()))
    server = ReuseServer((host, int(port)), CaptureHandler)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(cert_path, key_path)
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.serve_forever()


if __name__ == '__main__':
    main()
