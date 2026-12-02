<?php
/**
 * Spec for IDX Broker TLS verification.
 *
 * These checks fail while the client sends the stored API key to a peer that
 * presents an untrusted certificate. They pass once that key is sent only
 * after the peer certificate verifies.
 *
 * Run from the repository root:
 *   php tests/idx-tls-verification.php
 *
 * The script needs passwordless sudo. It binds 203.0.113.10:443, points
 * api.idxbroker.com at that address for the duration of the run, and
 * temporarily appends a test CA to the system CA bundle. It restores both
 * before it exits. It refuses to run if that name does not resolve to the
 * test address, so it does not contact the live IDX host.
 *
 * WordPress HTTP behavior is the 5.1.1 tree this plugin's readme declares
 * as "Tested up to" (wordpress.org wordpress-5.1.1.tar.gz,
 * sha256 edec479a8ffbd4db3af4fe4c3bf42291ecba1e2849bac3d52d2ff8ec0fd8d18b).
 * The requests below execute that tree's WP_Http and Requests cURL transport.
 *
 * Operations covered, each on an untrusted certificate and on a certificate
 * signed by the test CA:
 * - Listing import admin screen: WPLPRO_Idx_Api::client_properties()
 *   (includes/class-listing-import.php, wp_listings_idx_listing_setting_page)
 * - Agent import admin screen: WPLPRO_Idx_Api::idx_api() GET
 *   (includes/class-agent-import.php, WPLPROAgents_idx_agent_setting_page)
 * - Wrapper URL update: WPLPRO_Idx_Api::set_wrapper() POST
 * - Wrapper cache delete: WPLPRO_Idx_Api::clear_wrapper_cache()
 * - Daily cron: WPLPRO_Idx_Api::idx_clean_transients(), which is the body of
 *   wplpro_clear_transient_cache()
 *
 * Other readers (system/saved link helpers, city and county lists, leads,
 * featured listings, search fields, account type) call idx_api() with the
 * same default request arguments and do not set sslverify. They are not
 * invoked one by one. includes/wp-background-processing does not send the
 * IDX access key; it is out of scope.
 */

error_reporting( E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED );
ini_set( 'display_errors', '1' );

const IDX_TLS_PLACEHOLDER_KEY = 'PLACEHOLDER_IDX_API_KEY';
const IDX_TLS_ORACLE_MARKER   = 'ORACLE_NOT_A_KEY';
const IDX_TLS_SINK_IP         = '203.0.113.10';
const IDX_TLS_SINK_HOST       = 'api.idxbroker.com';
const IDX_TLS_WP_SHA256       = 'edec479a8ffbd4db3af4fe4c3bf42291ecba1e2849bac3d52d2ff8ec0fd8d18b';
const IDX_TLS_WP_URL          = 'https://wordpress.org/wordpress-5.1.1.tar.gz';

$idx_tls_failures = array();
$idx_tls_harness  = null;

register_shutdown_function( 'idx_tls_cleanup' );

set_error_handler(
	function ( $severity, $message, $file, $line ) {
		if ( $severity & ( E_DEPRECATED | E_USER_DEPRECATED ) ) {
			return true;
		}
		return false;
	}
);

try {
	idx_tls_main();
} catch ( Throwable $e ) {
	$idx_tls_harness = $e;
}

if ( null !== $idx_tls_harness ) {
	fwrite( STDERR, 'HARNESS: ' . $idx_tls_harness->getMessage() . "\n" );
	fwrite( STDERR, $idx_tls_harness->getTraceAsString() . "\n" );
	exit( 2 );
}

if ( $idx_tls_failures ) {
	fwrite( STDERR, count( $idx_tls_failures ) . " assertion(s) failed.\n" );
	exit( 1 );
}

echo "All IDX TLS assertions passed.\n";
exit( 0 );

/**
 * Run the oracle and the plugin calls.
 */
function idx_tls_main() {
	if ( ! function_exists( 'curl_init' ) ) {
		throw new RuntimeException( 'PHP curl extension is required.' );
	}

	$root = idx_tls_workdir();
	idx_tls_make_certificates( $root );
	$wp = idx_tls_wordpress_root( $root );
	idx_tls_install_trust( $root, $wp );
	idx_tls_claim_sink();
	idx_tls_boot_wordpress_http( $wp );
	idx_tls_boot_plugin_options();

	require dirname( __DIR__ ) . '/includes/class-wplpro-idx-api.php';

	$resolved = gethostbyname( IDX_TLS_SINK_HOST );
	if ( IDX_TLS_SINK_IP !== $resolved ) {
		throw new RuntimeException( 'Refusing to run because ' . IDX_TLS_SINK_HOST . ' resolved to ' . $resolved . '.' );
	}

	idx_tls_oracle( $root );
	idx_tls_plugin_cases( $root, false );
	idx_tls_plugin_cases( $root, true );
}

/**
 * Directory for certs, capture logs, and the WordPress tree.
 */
function idx_tls_workdir() {
	$dir = sys_get_temp_dir() . '/idx-tls-verification';
	if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		throw new RuntimeException( 'Could not create ' . $dir );
	}
	$GLOBALS['idx_tls_workdir'] = $dir;
	return $dir;
}

/**
 * CA, a leaf it signs for the IDX host, and a self-signed leaf.
 */
function idx_tls_make_certificates( $root ) {
	$ca_key  = $root . '/ca.key';
	$ca_cert = $root . '/ca.crt';
	$leaf_key = $root . '/leaf.key';
	$leaf_csr = $root . '/leaf.csr';
	$leaf_crt = $root . '/leaf.crt';
	$leaf_ext = $root . '/leaf.ext';
	$bad_key  = $root . '/bad.key';
	$bad_crt  = $root . '/bad.crt';

	idx_tls_openssl(
		'req -x509 -newkey rsa:2048 -keyout ' . idx_tls_arg( $ca_key ) . ' -out ' . idx_tls_arg( $ca_cert ) .
		' -days 2 -nodes -subj ' . idx_tls_arg( '/CN=Idx Tls Test CA' ) .
		' -addext ' . idx_tls_arg( 'basicConstraints=critical,CA:TRUE' ) .
		' -addext ' . idx_tls_arg( 'keyUsage=critical,keyCertSign,cRLSign' )
	);
	idx_tls_openssl(
		'req -newkey rsa:2048 -keyout ' . idx_tls_arg( $leaf_key ) . ' -out ' . idx_tls_arg( $leaf_csr ) .
		' -nodes -subj ' . idx_tls_arg( '/CN=' . IDX_TLS_SINK_HOST )
	);
	file_put_contents(
		$leaf_ext,
		"subjectAltName=DNS:" . IDX_TLS_SINK_HOST . "\nextendedKeyUsage=serverAuth\n"
	);
	idx_tls_openssl(
		'x509 -req -in ' . idx_tls_arg( $leaf_csr ) . ' -CA ' . idx_tls_arg( $ca_cert ) .
		' -CAkey ' . idx_tls_arg( $ca_key ) . ' -CAcreateserial -out ' . idx_tls_arg( $leaf_crt ) .
		' -days 2 -extfile ' . idx_tls_arg( $leaf_ext )
	);
	idx_tls_openssl(
		'verify -CAfile ' . idx_tls_arg( $ca_cert ) . ' ' . idx_tls_arg( $leaf_crt )
	);
	idx_tls_openssl(
		'req -x509 -newkey rsa:2048 -keyout ' . idx_tls_arg( $bad_key ) . ' -out ' . idx_tls_arg( $bad_crt ) .
		' -days 2 -nodes -subj ' . idx_tls_arg( '/CN=' . IDX_TLS_SINK_HOST ) .
		' -addext ' . idx_tls_arg( 'subjectAltName=DNS:' . IDX_TLS_SINK_HOST )
	);

	$GLOBALS['idx_tls_ca']       = $ca_cert;
	$GLOBALS['idx_tls_leaf_crt'] = $leaf_crt;
	$GLOBALS['idx_tls_leaf_key'] = $leaf_key;
	$GLOBALS['idx_tls_bad_crt']  = $bad_crt;
	$GLOBALS['idx_tls_bad_key']  = $bad_key;
}

/**
 * Run openssl and keep its output out of the assertion log.
 */
function idx_tls_openssl( $args ) {
	$command = 'openssl ' . $args . ' 2>&1';
	exec( $command, $output, $status );
	if ( 0 !== $status ) {
		throw new RuntimeException( "openssl failed ($status): " . implode( "\n", $output ) );
	}
}

/**
 * Unpack WordPress 5.1.1 if this workdir does not already have that tree.
 */
function idx_tls_wordpress_root( $root ) {
	$dest = $root . '/wordpress';
	if ( is_file( $dest . '/wp-includes/class-http.php' ) ) {
		return $dest;
	}
	$tarball = $root . '/wordpress-5.1.1.tar.gz';
	if ( ! is_file( $tarball ) ) {
		$command = 'curl -fsSL ' . idx_tls_arg( IDX_TLS_WP_URL ) . ' -o ' . idx_tls_arg( $tarball );
		exec( $command, $output, $status );
		if ( 0 !== $status ) {
			throw new RuntimeException( 'Could not download WordPress 5.1.1.' );
		}
	}
	$hash = hash_file( 'sha256', $tarball );
	if ( IDX_TLS_WP_SHA256 !== $hash ) {
		throw new RuntimeException( 'WordPress 5.1.1 tarball hash mismatch.' );
	}
	exec( 'tar -xzf ' . idx_tls_arg( $tarball ) . ' -C ' . idx_tls_arg( $root ), $output, $status );
	if ( 0 !== $status || ! is_file( $dest . '/wp-includes/class-http.php' ) ) {
		throw new RuntimeException( 'Could not unpack WordPress 5.1.1.' );
	}
	return $dest;
}

/**
 * Trust the test CA from libcurl's default bundle and from the bundle
 * WP_Http uses when sslverify is left at its default.
 */
function idx_tls_install_trust( $root, $wp ) {
	$system = '/etc/ssl/certs/ca-certificates.crt';
	$backup = $root . '/ca-certificates.crt.orig';
	if ( ! copy( $system, $backup ) ) {
		throw new RuntimeException( 'Could not read the system CA bundle.' );
	}
	$GLOBALS['idx_tls_system_bundle']        = $system;
	$GLOBALS['idx_tls_system_bundle_backup'] = $backup;

	$appended = file_get_contents( $backup ) . "\n" . file_get_contents( $GLOBALS['idx_tls_ca'] ) . "\n";
	$staged   = $root . '/ca-certificates.crt.staged';
	file_put_contents( $staged, $appended );
	$status = idx_tls_sudo( 'cp ' . idx_tls_arg( $staged ) . ' ' . idx_tls_arg( $system ) );
	if ( 0 !== $status ) {
		throw new RuntimeException( 'Could not install the test CA into the system bundle.' );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', $root . '/wp-abspath/' );
	}
	if ( ! defined( 'WPINC' ) ) {
		define( 'WPINC', 'wp-includes' );
	}
	$bundle_dir = ABSPATH . WPINC . '/certificates';
	if ( ! is_dir( $bundle_dir ) && ! mkdir( $bundle_dir, 0700, true ) ) {
		throw new RuntimeException( 'Could not create ' . $bundle_dir );
	}
	$wp_bundle = $wp . '/wp-includes/certificates/ca-bundle.crt';
	$target    = $bundle_dir . '/ca-bundle.crt';
	file_put_contents( $target, file_get_contents( $wp_bundle ) . "\n" . file_get_contents( $GLOBALS['idx_tls_ca'] ) . "\n" );
}

/**
 * Address and hosts entry for a public-looking sink. WordPress 5.1.1
 * wp_http_validate_url() allows this address and rejects loopback.
 */
function idx_tls_claim_sink() {
	$status = idx_tls_sudo( '/usr/sbin/ip addr add ' . IDX_TLS_SINK_IP . '/32 dev lo' );
	if ( 0 !== $status ) {
		throw new RuntimeException( 'Could not add ' . IDX_TLS_SINK_IP . ' to the loopback interface.' );
	}
	$GLOBALS['idx_tls_ip_added'] = true;
	$line = IDX_TLS_SINK_IP . ' ' . IDX_TLS_SINK_HOST . ' idx-tls-verification-test';
	$file = $GLOBALS['idx_tls_workdir'] . '/hosts-line';
	file_put_contents( $file, $line . "\n" );
	$status = idx_tls_sudo( 'tee -a /etc/hosts < ' . idx_tls_arg( $file ) . ' >/dev/null' );
	if ( 0 !== $status ) {
		throw new RuntimeException( 'Could not point ' . IDX_TLS_SINK_HOST . ' at the test sink.' );
	}
	$GLOBALS['idx_tls_hosts_line'] = $line;
}

/**
 * Load the WordPress 5.1.1 HTTP API and the small helpers it calls that do
 * not decide TLS verification.
 */
function idx_tls_boot_wordpress_http( $wp ) {
	$inc = $wp . '/wp-includes';

	// option.php get_option() returns maybe_unserialize() of the stored value
	// and then apply_filters( "option_{$option}" ). This plugin registers no
	// such filter. The stub returns the array the test stored, which is the
	// value get_option() would return after unserializing the settings option.
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $option, $default = false ) {
			$option = trim( $option );
			if ( '' === $option ) {
				return false;
			}
			if ( array_key_exists( $option, $GLOBALS['idx_tls_options'] ) ) {
				return $GLOBALS['idx_tls_options'][ $option ];
			}
			return $default;
		}
	}
	if ( ! function_exists( 'update_option' ) ) {
		function update_option( $option, $value, $autoload = null ) {
			$GLOBALS['idx_tls_options'][ $option ] = $value;
			return true;
		}
	}
	if ( ! function_exists( 'delete_option' ) ) {
		function delete_option( $option ) {
			unset( $GLOBALS['idx_tls_options'][ $option ] );
			return true;
		}
	}
	if ( ! function_exists( 'get_bloginfo' ) ) {
		function get_bloginfo( $show = '', $filter = 'raw' ) {
			if ( 'version' === $show ) {
				return '5.1.1';
			}
			if ( 'url' === $show ) {
				return 'https://listings.example.test';
			}
			return '';
		}
	}
	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = 'default' ) {
			return $text;
		}
	}
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		function wp_schedule_single_event( $timestamp, $hook, $args = array(), $wp_error = false ) {
			return true;
		}
	}
	// wp-includes/load.php:1241
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ) {
			return ( $thing instanceof WP_Error );
		}
	}
	// wp-includes/functions.php:4283
	if ( ! function_exists( 'absint' ) ) {
		function absint( $maybeint ) {
			return abs( intval( $maybeint ) );
		}
	}
	// Response label only. The request has already been sent.
	if ( ! function_exists( 'get_status_header_desc' ) ) {
		function get_status_header_desc( $code ) {
			$code = absint( $code );
			$map  = array(
				200 => 'OK',
				204 => 'No Content',
			);
			return isset( $map[ $code ] ) ? $map[ $code ] : '';
		}
	}
	// wp-includes/functions.php:3956. Callers in this test pass arrays.
	if ( ! function_exists( 'wp_parse_args' ) ) {
		function wp_parse_args( $args, $defaults = '' ) {
			if ( is_object( $args ) ) {
				$r = get_object_vars( $args );
			} elseif ( is_array( $args ) ) {
				$r =& $args;
			} else {
				throw new RuntimeException( 'wp_parse_args received a non-array.' );
			}
			if ( is_array( $defaults ) ) {
				return array_merge( $defaults, $r );
			}
			return $r;
		}
	}
	// wp-includes/functions.php:6090. func_overload is absent on PHP 8, so
	// this returns before it changes encoding. Included so WP_Http::request()
	// calls the same helper it ships with.
	if ( ! function_exists( 'mbstring_binary_safe_encoding' ) ) {
		function mbstring_binary_safe_encoding( $reset = false ) {
			static $encodings  = array();
			static $overloaded = null;
			if ( is_null( $overloaded ) ) {
				$overloaded = function_exists( 'mb_internal_encoding' ) && ( ini_get( 'mbstring.func_overload' ) & 2 );
			}
			if ( false === $overloaded ) {
				return;
			}
			if ( ! $reset ) {
				$encoding = mb_internal_encoding();
				array_push( $encodings, $encoding );
				mb_internal_encoding( 'ISO-8859-1' );
			}
			if ( $reset && $encodings ) {
				$encoding = array_pop( $encodings );
				mb_internal_encoding( $encoding );
			}
		}
	}
	if ( ! function_exists( 'reset_mbstring_encoding' ) ) {
		function reset_mbstring_encoding() {
			mbstring_binary_safe_encoding( true );
		}
	}

	require_once $inc . '/plugin.php';
	require_once $inc . '/class-wp-error.php';
	require_once $inc . '/kses.php';
	require_once $inc . '/class-wp-http-proxy.php';
	require_once $inc . '/class-requests.php';
	Requests::register_autoloader();
	require_once $inc . '/class-wp-http-response.php';
	require_once $inc . '/class-wp-http-requests-response.php';
	require_once $inc . '/class-wp-http-requests-hooks.php';
	require_once $inc . '/class-http.php';
	require_once $inc . '/http.php';
}

/**
 * Stored plugin settings the constructor reads.
 */
function idx_tls_boot_plugin_options() {
	$GLOBALS['idx_tls_options'] = array(
		'home'                   => 'https://listings.example.test',
		'siteurl'                => 'https://listings.example.test',
		'wplpro_plugin_settings' => array(
			'wplpro_api_key' => IDX_TLS_PLACEHOLDER_KEY,
		),
	);
}

/**
 * Prove the capture server distinguishes a verified handshake from one
 * that skipped verification, before any plugin code runs.
 */
function idx_tls_oracle( $root ) {
	idx_tls_start_server( $GLOBALS['idx_tls_bad_crt'], $GLOBALS['idx_tls_bad_key'] );
	idx_tls_clear_capture();
	idx_tls_raw_curl( false, IDX_TLS_ORACLE_MARKER );
	idx_tls_check(
		false === strpos( idx_tls_capture(), IDX_TLS_ORACLE_MARKER ),
		'oracle: default curl verification does not deliver a header to the untrusted certificate'
	);

	idx_tls_clear_capture();
	idx_tls_raw_curl( true, IDX_TLS_ORACLE_MARKER );
	idx_tls_check(
		false !== strpos( idx_tls_capture(), IDX_TLS_ORACLE_MARKER ),
		'oracle: curl with peer and host verification disabled delivers a header to the untrusted certificate'
	);
	idx_tls_stop_server();

	idx_tls_start_server( $GLOBALS['idx_tls_leaf_crt'], $GLOBALS['idx_tls_leaf_key'] );
	idx_tls_clear_capture();
	idx_tls_raw_curl( false, IDX_TLS_ORACLE_MARKER );
	idx_tls_check(
		false !== strpos( idx_tls_capture(), IDX_TLS_ORACLE_MARKER ),
		'oracle: default curl verification delivers a header to the test CA certificate'
	);
	idx_tls_stop_server();

	if ( $GLOBALS['idx_tls_failures'] ) {
		throw new RuntimeException( 'TLS oracle failed, so plugin results would not be meaningful.' );
	}
}

/**
 * Plugin calls. $trusted selects the certificate the sink presents.
 */
function idx_tls_plugin_cases( $root, $trusted ) {
	if ( $trusted ) {
		idx_tls_start_server( $GLOBALS['idx_tls_leaf_crt'], $GLOBALS['idx_tls_leaf_key'] );
		$expect_delivery = true;
		$label_prefix    = 'trusted peer';
	} else {
		idx_tls_start_server( $GLOBALS['idx_tls_bad_crt'], $GLOBALS['idx_tls_bad_key'] );
		$expect_delivery = false;
		$label_prefix    = 'untrusted peer';
	}

	$operations = array(
		'listing import client_properties' => function () {
			$api = new WPLPRO_Idx_Api();
			$api->client_properties( 'featured' );
		},
		'agent import idx_api GET'         => function () {
			$api = new WPLPRO_Idx_Api();
			$api->idx_api(
				'agents',
				'1.2.2',
				'clients',
				array(),
				7200,
				'GET',
				true
			);
		},
		'set_wrapper POST'                 => function () {
			$api = new WPLPRO_Idx_Api();
			$api->set_wrapper( 'global', 'https://listings.example.test/wrapper' );
		},
		'clear_wrapper_cache'              => function () {
			$api = new WPLPRO_Idx_Api();
			$api->clear_wrapper_cache();
		},
		'daily cron idx_clean_transients'  => function () {
			$GLOBALS['wpdb'] = new Idx_Tls_Wpdb_Stub();
			$api             = new WPLPRO_Idx_Api();
			$api->idx_clean_transients();
		},
	);

	foreach ( $operations as $name => $operation ) {
		idx_tls_reset_transients();
		idx_tls_clear_capture();
		try {
			$operation();
		} catch ( Throwable $e ) {
			// A handshake failure surfaces as an error after the client has
			// already decided whether to send the request. The capture is the
			// assertion, not the PHP return value.
			$GLOBALS['idx_tls_last_throw'] = $e->getMessage();
		}
		$delivered = false !== strpos( idx_tls_capture(), IDX_TLS_PLACEHOLDER_KEY );
		if ( $expect_delivery ) {
			idx_tls_check( $delivered, $label_prefix . ' still receives the access key from ' . $name );
		} else {
			idx_tls_check( ! $delivered, $label_prefix . ' does not receive the access key from ' . $name );
		}
	}

	idx_tls_stop_server();
}

/**
 * Drop cached IDX responses so the next call opens a connection.
 */
function idx_tls_reset_transients() {
	foreach ( array_keys( $GLOBALS['idx_tls_options'] ) as $name ) {
		if ( 0 === strpos( $name, 'idx_' ) ) {
			unset( $GLOBALS['idx_tls_options'][ $name ] );
		}
	}
}

/**
 * One HTTPS request used only to check the server and trust store.
 */
function idx_tls_raw_curl( $disable_verification, $marker ) {
	$handle = curl_init( 'https://' . IDX_TLS_SINK_HOST . '/' );
	curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
	curl_setopt( $handle, CURLOPT_TIMEOUT, 10 );
	curl_setopt( $handle, CURLOPT_HTTPHEADER, array( 'X-Oracle: ' . $marker ) );
	if ( $disable_verification ) {
		curl_setopt( $handle, CURLOPT_SSL_VERIFYPEER, false );
		curl_setopt( $handle, CURLOPT_SSL_VERIFYHOST, false );
	}
	curl_exec( $handle );
	curl_close( $handle );
}

/**
 * @param bool   $condition Condition.
 * @param string $label     Label.
 */
function idx_tls_check( $condition, $label ) {
	if ( $condition ) {
		echo 'PASS ' . $label . "\n";
		return;
	}
	echo 'FAIL ' . $label . "\n";
	$GLOBALS['idx_tls_failures'][] = $label;
}

/**
 * @param string $cert Certificate path.
 * @param string $key  Key path.
 */
function idx_tls_start_server( $cert, $key ) {
	idx_tls_stop_server();
	$root    = $GLOBALS['idx_tls_workdir'];
	$capture = $root . '/capture.log';
	$pidfile = $root . '/server.pid';
	$script  = dirname( __FILE__ ) . '/support/idx-tls-capture-server.py';
	file_put_contents( $capture, '' );
	chmod( $capture, 0666 );
	@unlink( $pidfile );
	$GLOBALS['idx_tls_capture'] = $capture;

	$command = 'sudo -n python3 ' . idx_tls_arg( $script ) . ' '
		. idx_tls_arg( $cert ) . ' ' . idx_tls_arg( $key ) . ' '
		. idx_tls_arg( IDX_TLS_SINK_IP ) . ' 443 '
		. idx_tls_arg( $capture ) . ' ' . idx_tls_arg( $pidfile );
	$GLOBALS['idx_tls_server_command'] = $command;
	$handle = proc_open(
		$command,
		array(
			0 => array( 'file', '/dev/null', 'r' ),
			1 => array( 'file', $root . '/server.out', 'a' ),
			2 => array( 'file', $root . '/server.err', 'a' ),
		),
		$pipes
	);
	if ( ! is_resource( $handle ) ) {
		throw new RuntimeException( 'Could not start the TLS capture server.' );
	}
	$GLOBALS['idx_tls_server_proc'] = $handle;

	$ready = false;
	for ( $i = 0; $i < 50; $i++ ) {
		$socket = @fsockopen( IDX_TLS_SINK_IP, 443, $errno, $errstr, 0.2 );
		if ( $socket ) {
			fclose( $socket );
			$ready = true;
			break;
		}
		usleep( 100000 );
	}
	if ( ! $ready ) {
		$error = is_file( $root . '/server.err' ) ? file_get_contents( $root . '/server.err' ) : '';
		throw new RuntimeException( 'TLS capture server did not listen. ' . $error );
	}
}

/**
 * Stop the capture server if it is running.
 */
function idx_tls_stop_server() {
	$root    = isset( $GLOBALS['idx_tls_workdir'] ) ? $GLOBALS['idx_tls_workdir'] : '';
	$pidfile = $root ? $root . '/server.pid' : '';
	if ( $pidfile && is_file( $pidfile ) ) {
		$pid = (int) file_get_contents( $pidfile );
		if ( $pid > 0 ) {
			idx_tls_sudo( 'kill ' . $pid . ' >/dev/null 2>&1 || true' );
		}
		@unlink( $pidfile );
	}
	if ( isset( $GLOBALS['idx_tls_server_proc'] ) && is_resource( $GLOBALS['idx_tls_server_proc'] ) ) {
		proc_terminate( $GLOBALS['idx_tls_server_proc'] );
		proc_close( $GLOBALS['idx_tls_server_proc'] );
		unset( $GLOBALS['idx_tls_server_proc'] );
	}
}

/**
 * Empty the capture log.
 */
function idx_tls_clear_capture() {
	file_put_contents( $GLOBALS['idx_tls_capture'], '' );
}

/**
 * @return string
 */
function idx_tls_capture() {
	$path = $GLOBALS['idx_tls_capture'];
	return is_file( $path ) ? (string) file_get_contents( $path ) : '';
}

/**
 * @param string $command Command without the sudo prefix.
 */
function idx_tls_sudo( $command ) {
	exec( 'sudo -n ' . $command, $output, $status );
	$GLOBALS['idx_tls_last_sudo_status'] = $status;
	$GLOBALS['idx_tls_last_sudo_output'] = $output;
	return $status;
}

/**
 * @param string $value Shell argument.
 * @return string
 */
function idx_tls_arg( $value ) {
	return escapeshellarg( $value );
}

/**
 * Restore hosts, the address, the CA bundle, and the server.
 */
function idx_tls_cleanup() {
	idx_tls_stop_server();
	if ( ! empty( $GLOBALS['idx_tls_hosts_line'] ) && ! empty( $GLOBALS['idx_tls_workdir'] ) ) {
		$filtered = $GLOBALS['idx_tls_workdir'] . '/hosts.filtered';
		$script   = 'grep -v -F ' . idx_tls_arg( $GLOBALS['idx_tls_hosts_line'] ) . ' /etc/hosts > ' . idx_tls_arg( $filtered ) . ' && cp ' . idx_tls_arg( $filtered ) . ' /etc/hosts';
		idx_tls_sudo( 'sh -c ' . idx_tls_arg( $script ) );
	}
	if ( ! empty( $GLOBALS['idx_tls_ip_added'] ) ) {
		idx_tls_sudo( '/usr/sbin/ip addr del ' . IDX_TLS_SINK_IP . '/32 dev lo >/dev/null 2>&1 || true' );
	}
	if ( ! empty( $GLOBALS['idx_tls_system_bundle'] ) && ! empty( $GLOBALS['idx_tls_system_bundle_backup'] ) && is_file( $GLOBALS['idx_tls_system_bundle_backup'] ) ) {
		idx_tls_sudo( 'cp ' . idx_tls_arg( $GLOBALS['idx_tls_system_bundle_backup'] ) . ' ' . idx_tls_arg( $GLOBALS['idx_tls_system_bundle'] ) );
	}
}

/**
 * Query stand-in. idx_clean_transients() does not branch on the query result
 * before it calls clear_wrapper_cache().
 */
class Idx_Tls_Wpdb_Stub {
	/**
	 * Table name interpolated into the delete statement.
	 *
	 * @var string
	 */
	public $options = 'wp_options';

	/**
	 * @param string $query Query.
	 * @param string $value Placeholder value.
	 * @return string
	 */
	public function prepare( $query, $value ) {
		return $query;
	}

	/**
	 * @param string $sql SQL.
	 * @return int
	 */
	public function query( $sql ) {
		return 0;
	}
}
