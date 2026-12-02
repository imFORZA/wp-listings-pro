<?php
/**
 * Authorization spec for custom listing and agent taxonomy deletion.
 *
 * The delete handlers run from admin_init. These tests drive the real
 * WordPress front controllers that fire that hook (wp-admin/admin-ajax.php,
 * wp-admin/admin-post.php, and wp-admin/admin.php) and require both of the
 * following before a custom taxonomy may be removed from its option:
 *
 * - the current user has the manage_options capability
 * - the request carries a valid nonce for the action already placed on the
 *   delete link (wp_listings-action_delete-taxonomy or
 *   WPLPROAgents-action_delete-taxonomy, query argument _wpnonce)
 *
 * They fail while a request can remove a taxonomy without both checks.
 * Built-in status, location, property type, and feature taxonomies are not
 * stored in the custom-taxonomy option and are not part of this delete.
 *
 * Run (plugin active in the WordPress install at WP_ROOT):
 *
 *   WP_ROOT=/path/to/wordpress php tests/test-taxonomy-delete-authorization.php
 *
 * @package wp-listings-pro
 */

if ( 'cli' !== PHP_SAPI ) {
	return;
}

if ( getenv( 'WPLPRO_DELETE_AUTH_CHILD' ) ) {
	wplpro_delete_auth_child();
	return;
}

if ( isset( $argv[0] ) && realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	exit( wplpro_delete_auth_main() );
}

/**
 * Child process: populate the request the way the SAPI does, then load a real front controller.
 */
function wplpro_delete_auth_child() {
	$cookies = json_decode( base64_decode( (string) getenv( 'WPLPRO_COOKIES_B64' ) ), true );
	if ( is_array( $cookies ) ) {
		foreach ( $cookies as $name => $value ) {
			$_COOKIE[ $name ] = $value;
		}
	}

	$query  = json_decode( base64_decode( (string) getenv( 'WPLPRO_QUERY_B64' ) ), true );
	$method = getenv( 'WPLPRO_METHOD' ) === 'POST' ? 'POST' : 'GET';
	if ( ! is_array( $query ) ) {
		$query = array();
	}

	if ( 'POST' === $method ) {
		$_GET     = array();
		$_POST    = $query;
		$_REQUEST = $query;
	} else {
		$_GET     = $query;
		$_POST    = array();
		$_REQUEST = $query;
	}

	$host = getenv( 'WPLPRO_HTTP_HOST' );
	if ( ! is_string( $host ) || '' === $host ) {
		$host = '127.0.0.1';
	}

	$script = getenv( 'WPLPRO_SCRIPT_NAME' );
	if ( ! is_string( $script ) || '' === $script ) {
		$script = '/wp-admin/admin-ajax.php';
	}

	$_SERVER['HTTP_HOST']      = $host;
	$_SERVER['SERVER_NAME']    = $host;
	$_SERVER['REQUEST_METHOD'] = $method;
	$_SERVER['QUERY_STRING']   = http_build_query( $query );
	$_SERVER['REQUEST_URI']    = $script . ( $_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : '' );
	$_SERVER['HTTPS']          = '';

	$front = getenv( 'WPLPRO_FRONT' );
	if ( ! is_string( $front ) || ! is_file( $front ) ) {
		fwrite( STDERR, "missing front controller\n" );
		exit( 2 );
	}

	require $front;
}

/**
 * @return int Exit status. 0 when every expectation holds, 1 when the vulnerability is still present.
 */
function wplpro_delete_auth_main() {
	$wp_root = getenv( 'WP_ROOT' );
	if ( ! is_string( $wp_root ) || ! is_file( $wp_root . '/wp-load.php' ) ) {
		fwrite( STDERR, "Set WP_ROOT to a WordPress install that has this plugin active.\n" );
		return 2;
	}

	$host = getenv( 'WPLPRO_HTTP_HOST' );
	if ( ! is_string( $host ) || '' === $host ) {
		$host = '127.0.0.1';
	}

	$_SERVER['HTTP_HOST']      = $host;
	$_SERVER['SERVER_NAME']    = $host;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/';
	$_SERVER['HTTPS']          = '';

	require $wp_root . '/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	$plugin = 'wp-listings-pro/wp-listings-pro.php';
	if ( ! is_plugin_active( $plugin ) ) {
		$activated = activate_plugin( $plugin );
		if ( is_wp_error( $activated ) ) {
			fwrite( STDERR, "plugin activation failed: " . $activated->get_error_message() . "\n" );
			return 2;
		}
	}

	if ( ! class_exists( 'WPLPRO_Taxonomies' ) || ! class_exists( 'WPLPROAgents_Taxonomies' ) ) {
		fwrite( STDERR, "taxonomy classes did not load with the plugin\n" );
		return 2;
	}

	delete_transient( '_welcome_redirect_wplpro' );

	$subscriber_id = wplpro_delete_auth_user( 'wplpro_delete_auth_subscriber', 'subscriber' );
	$admin_id      = wplpro_delete_auth_user( 'wplpro_delete_auth_admin', 'administrator' );

	$listing_nonce = 'wp_listings-action_delete-taxonomy';
	$agent_nonce   = 'WPLPROAgents-action_delete-taxonomy';

	$failures = array();

		$case = function ( $name, $front, $method, $query, $user_id, $nonce_action, $expect ) use ( &$failures, $wp_root, $host ) {
		wplpro_delete_auth_reset_options();
		$cookies = array();
		if ( $user_id ) {
			$cookies = wplpro_delete_auth_cookies( $user_id );
			if ( is_string( $nonce_action ) && '' !== $nonce_action ) {
				$query['_wpnonce'] = wplpro_delete_auth_nonce( $user_id, $cookies, $nonce_action );
			}
		} elseif ( is_string( $nonce_action ) && '' !== $nonce_action ) {
			$query['_wpnonce'] = 'not-a-valid-nonce';
		}

		$result = wplpro_delete_auth_request( $wp_root, $host, $front, $method, $query, $cookies );
		$listing = wplpro_delete_auth_stored( 'WPLPRO_Taxonomies' );
		$agents  = wplpro_delete_auth_stored( 'WPLPROAgents_taxonomies' );

		$problems = array();
		if ( ! empty( $result['fatal'] ) ) {
			$problems[] = 'front controller fatals: ' . $result['fatal'];
		}
		foreach ( $expect as $option => $keys ) {
			$actual = 'WPLPRO_Taxonomies' === $option ? array_keys( $listing ) : array_keys( $agents );
			sort( $actual );
			$wanted = $keys;
			sort( $wanted );
			if ( $actual !== $wanted ) {
				$problems[] = $option . ' keys are [' . implode( ',', $actual ) . '], expected [' . implode( ',', $wanted ) . ']';
			}
		}
		if ( $problems ) {
			$failures[] = $name . ': ' . implode( '; ', $problems );
			echo "FAIL {$name}\n";
		} else {
			echo "PASS {$name}\n";
		}
	};

	$both = array(
		'WPLPRO_Taxonomies'         => array( 'neighborhoods', 'schools' ),
		'WPLPROAgents_taxonomies'   => array( 'teams', 'languages' ),
	);

	// Unauthenticated callers.
	$case(
		'unauthenticated GET admin-ajax.php does not delete a listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		0,
		null,
		$both
	);

	$case(
		'unauthenticated POST admin-ajax.php does not delete a listing taxonomy',
		'admin-ajax.php',
		'POST',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		0,
		null,
		$both
	);

	$case(
		'unauthenticated admin-post.php does not delete an agent taxonomy',
		'admin-post.php',
		'GET',
		array(
			'page'   => 'wplpro-agents-taxonomies',
			'action' => 'delete',
			'id'     => 'teams',
		),
		0,
		null,
		$both
	);

	$case(
		'unauthenticated admin-ajax.php delete of builtin status leaves custom taxonomies',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'status',
		),
		0,
		null,
		$both
	);

	// Subscriber, including one who possesses a nonce for the delete action.
	$case(
		'subscriber admin-ajax.php does not delete a listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'schools',
		),
		$subscriber_id,
		null,
		$both
	);

	$case(
		'subscriber with delete nonce still cannot delete a listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$subscriber_id,
		$listing_nonce,
		$both
	);

	$case(
		'subscriber admin-post.php does not delete an agent taxonomy',
		'admin-post.php',
		'GET',
		array(
			'page'   => 'wplpro-agents-taxonomies',
			'action' => 'delete',
			'id'     => 'languages',
		),
		$subscriber_id,
		null,
		$both
	);

	$case(
		'subscriber admin.php does not delete a listing taxonomy',
		'admin.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$subscriber_id,
		null,
		$both
	);

	// manage_options without the delete-link nonce.
	$case(
		'administrator admin.php without nonce does not delete a listing taxonomy',
		'admin.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$admin_id,
		null,
		$both
	);

	$case(
		'administrator admin-ajax.php without nonce does not delete a listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$admin_id,
		null,
		$both
	);

	$case(
		'administrator admin-post.php without nonce does not delete an agent taxonomy',
		'admin-post.php',
		'GET',
		array(
			'page'   => 'wplpro-agents-taxonomies',
			'action' => 'delete',
			'id'     => 'teams',
		),
		$admin_id,
		null,
		$both
	);

	$case(
		'administrator with a nonce for the wrong action does not delete a listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$admin_id,
		'wp_listings-action_create-taxonomy',
		$both
	);

	// Authorized delete removes only the requested id from the matching option.
	$case(
		'administrator with the listing delete nonce removes only that listing taxonomy',
		'admin-ajax.php',
		'GET',
		array(
			'page'   => 'register-taxonomies',
			'action' => 'delete',
			'id'     => 'neighborhoods',
		),
		$admin_id,
		$listing_nonce,
		array(
			'WPLPRO_Taxonomies'       => array( 'schools' ),
			'WPLPROAgents_taxonomies' => array( 'teams', 'languages' ),
		)
	);

	$case(
		'administrator with the agent delete nonce removes only that agent taxonomy',
		'admin-post.php',
		'POST',
		array(
			'page'   => 'wplpro-agents-taxonomies',
			'action' => 'delete',
			'id'     => 'teams',
		),
		$admin_id,
		$agent_nonce,
		array(
			'WPLPRO_Taxonomies'       => array( 'neighborhoods', 'schools' ),
			'WPLPROAgents_taxonomies' => array( 'languages' ),
		)
	);

	if ( $failures ) {
		fwrite( STDERR, "\n" . count( $failures ) . " expectation(s) failed:\n- " . implode( "\n- ", $failures ) . "\n" );
		return 1;
	}

	echo "\nAll taxonomy delete authorization expectations hold.\n";
	return 0;
}

/**
 * @param string $login User login.
 * @param string $role  Role slug.
 * @return int
 */
function wplpro_delete_auth_user( $login, $role ) {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		$existing->set_role( $role );
		return (int) $existing->ID;
	}

	$user_id = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24, true, true ),
			'user_email' => $login . '@example.com',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $user_id ) ) {
		fwrite( STDERR, "could not create {$login}: " . $user_id->get_error_message() . "\n" );
		exit( 2 );
	}
	return (int) $user_id;
}

/**
 * Session cookies for a user. Values stay in the child process environment and are not recorded.
 *
 * @param int $user_id User ID.
 * @return array<string,string>
 */
function wplpro_delete_auth_cookies( $user_id ) {
	$expiration = time() + HOUR_IN_SECONDS;
	$manager    = WP_Session_Tokens::get_instance( $user_id );
	$token      = $manager->create( $expiration );

	return array(
		AUTH_COOKIE       => wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token ),
		LOGGED_IN_COOKIE  => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ),
	);
}

/**
 * Nonce tied to the same session token the cookies carry.
 *
 * @param int                  $user_id User ID.
 * @param array<string,string> $cookies Cookie name to value.
 * @param string               $action  Nonce action.
 * @return string
 */
function wplpro_delete_auth_nonce( $user_id, $cookies, $action ) {
	$previous = isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? $_COOKIE[ LOGGED_IN_COOKIE ] : null;
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
	wp_set_current_user( $user_id );
	$nonce = wp_create_nonce( $action );
	if ( null === $previous ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	} else {
		$_COOKIE[ LOGGED_IN_COOKIE ] = $previous;
	}
	wp_set_current_user( 0 );
	return $nonce;
}

/**
 * Restore both custom-taxonomy options.
 */
function wplpro_delete_auth_reset_options() {
	update_option(
		'WPLPRO_Taxonomies',
		array(
			'neighborhoods' => array(
				'labels'       => array(
					'name'          => 'Neighborhoods',
					'singular_name' => 'Neighborhood',
				),
				'hierarchical' => true,
				'editable'     => 1,
			),
			'schools'        => array(
				'labels'       => array(
					'name'          => 'Schools',
					'singular_name' => 'School',
				),
				'hierarchical' => true,
				'editable'     => 1,
			),
		)
	);
	update_option(
		'WPLPROAgents_taxonomies',
		array(
			'teams'     => array(
				'labels'       => array(
					'name'          => 'Teams',
					'singular_name' => 'Team',
				),
				'hierarchical' => true,
				'editable'     => 1,
			),
			'languages' => array(
				'labels'       => array(
					'name'          => 'Languages',
					'singular_name' => 'Language',
				),
				'hierarchical' => true,
				'editable'     => 1,
			),
		)
	);
	wp_cache_flush();
}

/**
 * @param string $option_name Option name.
 * @return array<string,mixed>
 */
function wplpro_delete_auth_stored( $option_name ) {
	global $wpdb;
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option_name ) );
	$value = maybe_unserialize( $raw );
	return is_array( $value ) ? $value : array();
}

/**
 * @param string               $wp_root WordPress root.
 * @param string               $host    HTTP host header.
 * @param string               $front   Front controller filename under wp-admin.
 * @param string               $method  GET or POST.
 * @param array<string,string> $query   Request parameters.
 * @param array<string,string> $cookies Cookie name to value.
 * @return array{fatal:string}
 */
function wplpro_delete_auth_request( $wp_root, $host, $front, $method, $query, $cookies ) {
	$script = '/wp-admin/' . $front;
	$env    = array(
		'PATH'                      => getenv( 'PATH' ) ? getenv( 'PATH' ) : '/usr/bin',
		'HOME'                      => getenv( 'HOME' ) ? getenv( 'HOME' ) : '/tmp',
		'WPLPRO_DELETE_AUTH_CHILD'  => '1',
		'WPLPRO_FRONT'              => $wp_root . $script,
		'WPLPRO_SCRIPT_NAME'        => $script,
		'WPLPRO_HTTP_HOST'          => $host,
		'WPLPRO_METHOD'             => $method,
		'WPLPRO_QUERY_B64'          => base64_encode( wp_json_encode( $query ) ),
		'WPLPRO_COOKIES_B64'        => base64_encode( wp_json_encode( $cookies ) ),
	);

	$cmd = PHP_BINARY . ' ' . escapeshellarg( __FILE__ );
	$descriptors = array(
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$process = proc_open( $cmd, $descriptors, $pipes, null, $env );
	if ( ! is_resource( $process ) ) {
		return array( 'fatal' => 'could not start front controller process' );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $process );

	$fatal = '';
	if ( is_string( $stderr ) && preg_match( '/Fatal error:(.*)/', $stderr, $match ) ) {
		$fatal = trim( $match[1] );
	} elseif ( is_string( $stdout ) && preg_match( '/Fatal error:(.*)/', $stdout, $match ) ) {
		$fatal = trim( $match[1] );
	}

	return array( 'fatal' => $fatal );
}
