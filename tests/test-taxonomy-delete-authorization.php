<?php
/**
 * Authorization for custom taxonomy deletion.
 *
 * Custom employee and listing taxonomies are removed from their options by
 * admin_init handlers. These tests drive the real WordPress admin entry points
 * that fire admin_init: wp-admin/admin-ajax.php, wp-admin/admin-post.php, and
 * wp-admin/admin.php. A caller who cannot manage_options, including a logged-out
 * visitor, must not remove a stored taxonomy. An administrator must present the
 * delete nonce printed by the taxonomy screen, and only the requested slug may
 * be removed.
 *
 * @package Wp_Listings_Pro
 */

/**
 * Taxonomy delete authorization.
 */
class Test_Taxonomy_Delete_Authorization extends WP_UnitTestCase {

	/**
	 * Employee taxonomies stored before each request.
	 *
	 * @var array
	 */
	private $employee_taxonomies;

	/**
	 * Listing taxonomies stored before each request.
	 *
	 * @var array
	 */
	private $listing_taxonomies;

	/**
	 * Subscriber user ID.
	 *
	 * @var int
	 */
	private $subscriber_id;

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	private $administrator_id;

	/**
	 * Active plugins before the test activates this plugin for a subprocess.
	 *
	 * @var mixed
	 */
	private $original_active_plugins;

	/**
	 * Original wp-config.php contents, restored after each test.
	 *
	 * @var string
	 */
	private $original_wp_config = '';

	/**
	 * Whether this test replaced wp-config.php.
	 *
	 * @var bool
	 */
	private $rewrote_config = false;

	/**
	 * Path of the temporary front controller used to enter WordPress.
	 *
	 * @var string
	 */
	private $dispatcher;

	/**
	 * Prepare stored taxonomies, users, and the plugin for a subprocess request.
	 */
	public function set_up() {
		parent::set_up();

		$this->employee_taxonomies = array(
			'regions'   => array(
				'labels'   => array(
					'name'          => 'Regions',
					'singular_name' => 'Region',
				),
				'editable' => 1,
			),
			'languages' => array(
				'labels'   => array(
					'name'          => 'Languages',
					'singular_name' => 'Language',
				),
				'editable' => 1,
			),
		);
		$this->listing_taxonomies  = array(
			'views'         => array(
				'labels'   => array(
					'name'          => 'Views',
					'singular_name' => 'View',
				),
				'editable' => 1,
			),
			'neighborhoods' => array(
				'labels'   => array(
					'name'          => 'Neighborhoods',
					'singular_name' => 'Neighborhood',
				),
				'editable' => 1,
			),
		);

		update_option( 'WPLPROAgents_taxonomies', $this->employee_taxonomies );
		update_option( 'WPLPRO_Taxonomies', $this->listing_taxonomies );

		$this->subscriber_id    = self::factory()->user->create(
			array(
				'role' => 'subscriber',
			)
		);
		$this->administrator_id = self::factory()->user->create(
			array(
				'role' => 'administrator',
			)
		);

		$this->assertFalse( user_can( $this->subscriber_id, 'manage_options' ) );
		$this->assertTrue( user_can( $this->administrator_id, 'manage_options' ) );

		$this->original_active_plugins = get_option( 'active_plugins' );
		$this->activate_plugin_for_subprocess();
		$this->install_request_tracer();

		$this->original_wp_config = file_get_contents( ABSPATH . 'wp-config.php' );
		$this->write_subprocess_wp_config();
		$this->rewrote_config = true;

		$this->dispatcher = tempnam( sys_get_temp_dir(), 'wplpro-dispatch' );
		file_put_contents( $this->dispatcher, $this->dispatcher_source() );

		// The request runs in another PHP process, so the fixture has to be committed.
		self::commit_transaction();
	}

	/**
	 * Remove fixtures that were committed for the subprocess.
	 */
	public function tear_down() {
		global $wpdb;

		if ( $this->dispatcher && file_exists( $this->dispatcher ) ) {
			unlink( $this->dispatcher );
		}

		$tracer = WPMU_PLUGIN_DIR . '/wplpro-delete-trace.php';
		if ( file_exists( $tracer ) ) {
			unlink( $tracer );
		}

		if ( $this->rewrote_config ) {
			file_put_contents( ABSPATH . 'wp-config.php', $this->original_wp_config );
		}

		delete_option( 'WPLPROAgents_taxonomies' );
		delete_option( 'WPLPRO_Taxonomies' );
		update_option( 'active_plugins', $this->original_active_plugins );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( $this->subscriber_id ) {
			wp_delete_user( $this->subscriber_id );
		}
		if ( $this->administrator_id ) {
			wp_delete_user( $this->administrator_id );
		}

		$wpdb->query( 'COMMIT' );
		self::commit_transaction();

		parent::tear_down();
	}

	/**
	 * Logged-out and low-privilege callers must not delete a custom taxonomy.
	 *
	 * @dataProvider unauthorized_delete_cases
	 *
	 * @param string $script        Admin entry point.
	 * @param string $page          Requested page slug.
	 * @param string $option        Option that stores the taxonomy.
	 * @param string $target        Slug the request tries to delete.
	 * @param string $nonce_action  Delete nonce action for this screen.
	 * @param string $role          subscriber, administrator, or logged-out.
	 * @param string $nonce_mode    none, own, or wrong.
	 * @param string $method        GET or POST.
	 */
	public function test_unauthorized_delete_leaves_stored_taxonomies_in_place( $script, $page, $option, $target, $nonce_action, $role, $nonce_mode, $method ) {
		$query = $this->request_for( $page, $target, $role, $nonce_mode, $nonce_action );
		$trace = $this->dispatch( $script, $query, $method, $nonce_action );

		if ( 'own' === $nonce_mode ) {
			$this->assertSame( (string) $query['user_id'] . ' 1', $trace, 'The request reached admin_init as the low-privilege user with a nonce that verifies for that user.' );
		}

		$this->assertSame( $this->employee_taxonomies, $this->fresh_option( 'WPLPROAgents_taxonomies' ) );
		$this->assertSame( $this->listing_taxonomies, $this->fresh_option( 'WPLPRO_Taxonomies' ) );
	}

	/**
	 * An administrator with the screen's delete nonce removes only the requested slug.
	 *
	 * @dataProvider authorized_delete_cases
	 *
	 * @param string $script       Admin entry point.
	 * @param string $page         Requested page slug.
	 * @param string $option       Option that stores the taxonomy.
	 * @param string $target       Slug the request deletes.
	 * @param string $nonce_action Delete nonce action for this screen.
	 */
	public function test_administrator_with_delete_nonce_removes_only_the_requested_taxonomy( $script, $page, $option, $target, $nonce_action ) {
		$query = $this->request_for( $page, $target, 'administrator', 'own', $nonce_action );
		$trace = $this->dispatch( $script, $query, 'GET', $nonce_action );

		$this->assertSame( (string) $this->administrator_id . ' 1', $trace );

		$employee = $this->employee_taxonomies;
		$listing  = $this->listing_taxonomies;
		if ( 'WPLPROAgents_taxonomies' === $option ) {
			unset( $employee[ $target ] );
		} else {
			unset( $listing[ $target ] );
		}

		$this->assertSame( $employee, $this->fresh_option( 'WPLPROAgents_taxonomies' ) );
		$this->assertSame( $listing, $this->fresh_option( 'WPLPRO_Taxonomies' ) );
	}

	/**
	 * Cases that must not change either taxonomy option.
	 *
	 * @return array
	 */
	public static function unauthorized_delete_cases() {
		$cases   = array();
		$screens = array(
			'employee' => array( 'wplpro-agents-taxonomies', 'WPLPROAgents_taxonomies', 'regions', 'WPLPROAgents-action_delete-taxonomy' ),
			'listing'  => array( 'register-taxonomies', 'WPLPRO_Taxonomies', 'views', 'wp_listings-action_delete-taxonomy' ),
		);
		$attacks = array(
			'logged out admin-ajax'                  => array( 'admin-ajax.php', 'logged-out', 'none', 'GET' ),
			'logged out admin-post'                  => array( 'admin-post.php', 'logged-out', 'none', 'GET' ),
			'subscriber admin-ajax'                  => array( 'admin-ajax.php', 'subscriber', 'none', 'GET' ),
			'subscriber admin-post'                  => array( 'admin-post.php', 'subscriber', 'none', 'GET' ),
			'subscriber admin-ajax via POST'         => array( 'admin-ajax.php', 'subscriber', 'none', 'POST' ),
			'subscriber admin-ajax own nonce'        => array( 'admin-ajax.php', 'subscriber', 'own', 'GET' ),
			'subscriber admin.php'                   => array( 'admin.php', 'subscriber', 'none', 'GET' ),
			'administrator admin-ajax without nonce' => array( 'admin-ajax.php', 'administrator', 'none', 'GET' ),
			'administrator admin.php without nonce'  => array( 'admin.php', 'administrator', 'none', 'GET' ),
			'administrator admin-ajax wrong nonce'   => array( 'admin-ajax.php', 'administrator', 'wrong', 'GET' ),
		);

		foreach ( $screens as $screen_name => $screen ) {
			foreach ( $attacks as $attack_name => $attack ) {
				$cases[ $screen_name . ' ' . $attack_name ] = array_merge(
					array( $attack[0] ),
					$screen,
					array( $attack[1], $attack[2], $attack[3] )
				);
			}
		}

		return $cases;
	}

	/**
	 * Cases that must delete one slug and leave the other stored taxonomy alone.
	 *
	 * @return array
	 */
	public static function authorized_delete_cases() {
		return array(
			'employee admin-ajax' => array( 'admin-ajax.php', 'wplpro-agents-taxonomies', 'WPLPROAgents_taxonomies', 'regions', 'WPLPROAgents-action_delete-taxonomy' ),
			'employee admin.php'  => array( 'admin.php', 'wplpro-agents-taxonomies', 'WPLPROAgents_taxonomies', 'regions', 'WPLPROAgents-action_delete-taxonomy' ),
			'listing admin-ajax'  => array( 'admin-ajax.php', 'register-taxonomies', 'WPLPRO_Taxonomies', 'views', 'wp_listings-action_delete-taxonomy' ),
			'listing admin.php'   => array( 'admin.php', 'register-taxonomies', 'WPLPRO_Taxonomies', 'views', 'wp_listings-action_delete-taxonomy' ),
		);
	}

	/**
	 * Build the query the taxonomy screen's delete link uses.
	 *
	 * @param string $page         Page slug.
	 * @param string $target       Taxonomy slug.
	 * @param string $role         subscriber, administrator, or logged-out.
	 * @param string $nonce_mode   none, own, or wrong.
	 * @param string $nonce_action Nonce action.
	 * @return array
	 */
	private function request_for( $page, $target, $role, $nonce_mode, $nonce_action ) {
		$user_id = 0;
		if ( 'subscriber' === $role ) {
			$user_id = $this->subscriber_id;
		} elseif ( 'administrator' === $role ) {
			$user_id = $this->administrator_id;
		}

		$params = array(
			'page'   => $page,
			'action' => 'delete',
			'id'     => $target,
		);

		$cookies = $this->auth_cookies_for( $user_id );
		if ( 'none' !== $nonce_mode ) {
			$params['_wpnonce'] = $this->nonce_for( $user_id, isset( $cookies[ LOGGED_IN_COOKIE ] ) ? $cookies[ LOGGED_IN_COOKIE ] : '', $nonce_mode, $nonce_action );
		}

		return array(
			'params'  => $params,
			'user_id' => $user_id,
			'cookies' => $cookies,
		);
	}

	/**
	 * Create the auth and logged-in cookies the subprocess will send.
	 *
	 * admin.php validates the auth cookie. admin-ajax.php and nonce checks use
	 * the logged-in cookie. Both sessions are committed before the request.
	 *
	 * @param int $user_id User ID. Zero is logged out.
	 * @return array
	 */
	private function auth_cookies_for( $user_id ) {
		if ( ! $user_id ) {
			return array();
		}

		$expiration = time() + DAY_IN_SECONDS;
		$cookies    = array(
			AUTH_COOKIE       => wp_generate_auth_cookie( $user_id, $expiration, 'auth' ),
			LOGGED_IN_COOKIE  => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in' ),
		);
		self::commit_transaction();
		return $cookies;
	}

	/**
	 * Create a nonce tied to the same session the subprocess will send.
	 *
	 * @param int    $user_id      User ID. Zero is logged out.
	 * @param string $cookie       Logged-in cookie for that session.
	 * @param string $nonce_mode   own or wrong.
	 * @param string $nonce_action Nonce action.
	 * @return string
	 */
	private function nonce_for( $user_id, $cookie, $nonce_mode, $nonce_action ) {
		if ( 'wrong' === $nonce_mode ) {
			return 'incorrect-nonce';
		}

		if ( $cookie ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		} else {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
		wp_set_current_user( $user_id );
		$nonce = wp_create_nonce( $nonce_action );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( 0 );

		return $nonce;
	}

	/**
	 * Include this plugin from the subprocess WordPress load.
	 */
	private function activate_plugin_for_subprocess() {
		$plugin_dir = WP_PLUGIN_DIR . '/wp-listings-pro';
		$source     = dirname( __DIR__ );
		if ( ! file_exists( $plugin_dir ) ) {
			symlink( $source, $plugin_dir );
		}

		$active = get_option( 'active_plugins' );
		if ( ! is_array( $active ) ) {
			$active = array();
		}
		$plugin = 'wp-listings-pro/wp-listings-pro.php';
		if ( ! in_array( $plugin, $active, true ) ) {
			$active[] = $plugin;
			update_option( 'active_plugins', $active );
		}
	}

	/**
	 * Record the user and nonce result at the start of admin_init.
	 */
	private function install_request_tracer() {
		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			mkdir( WPMU_PLUGIN_DIR, 0777, true );
		}

		$source = <<<'PHP'
<?php
add_action(
	'admin_init',
	function () {
		$action = getenv( 'WPLPRO_NONCE_ACTION' );
		$nonce  = 'absent';
		if ( isset( $_REQUEST['_wpnonce'] ) ) {
			$nonce = wp_verify_nonce( wp_unslash( $_REQUEST['_wpnonce'] ), $action ) ? '1' : '0';
		}
		file_put_contents( getenv( 'WPLPRO_TRACE' ), get_current_user_id() . ' ' . $nonce );
	},
	0
);
PHP;
		file_put_contents( WPMU_PLUGIN_DIR . '/wplpro-delete-trace.php', $source );
	}

	/**
	 * Point the subprocess at the test database and salts.
	 */
	private function write_subprocess_wp_config() {
		global $wpdb;

		$constants = array(
			'DB_NAME',
			'DB_USER',
			'DB_PASSWORD',
			'DB_HOST',
			'DB_CHARSET',
			'DB_COLLATE',
			'AUTH_KEY',
			'SECURE_AUTH_KEY',
			'LOGGED_IN_KEY',
			'NONCE_KEY',
			'AUTH_SALT',
			'SECURE_AUTH_SALT',
			'LOGGED_IN_SALT',
			'NONCE_SALT',
		);

		$lines   = array( '<?php' );
		$lines[] = 'global $table_prefix;';
		foreach ( $constants as $constant ) {
			$lines[] = 'define( ' . var_export( $constant, true ) . ', ' . var_export( constant( $constant ), true ) . ' );';
		}
		$lines[] = '$table_prefix = ' . var_export( $wpdb->prefix, true ) . ';';
		$lines[] = "define( 'WP_DEBUG', false );";
		$lines[] = "if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', " . var_export( ABSPATH, true ) . ' ); }';
		$lines[] = "require_once ABSPATH . 'wp-settings.php';";

		file_put_contents( ABSPATH . 'wp-config.php', implode( "\n", $lines ) . "\n" );
	}

	/**
	 * Front controller that sets the request the way PHP would, then loads WordPress.
	 *
	 * @return string
	 */
	private function dispatcher_source() {
		return <<<'PHP'
<?php
$script = getenv( 'WPLPRO_SCRIPT' );
$allowed = array( 'admin-ajax.php', 'admin-post.php', 'admin.php' );
if ( ! in_array( $script, $allowed, true ) ) {
	fwrite( STDERR, "unsupported entry point\n" );
	exit( 2 );
}
$get  = json_decode( getenv( 'WPLPRO_GET' ), true );
$post = json_decode( getenv( 'WPLPRO_POST' ), true );
if ( ! is_array( $get ) ) {
	$get = array();
}
if ( ! is_array( $post ) ) {
	$post = array();
}
$cookies = json_decode( getenv( 'WPLPRO_COOKIES' ), true );
if ( is_array( $cookies ) ) {
	foreach ( $cookies as $cookie_name => $cookie_value ) {
		$_COOKIE[ $cookie_name ] = $cookie_value;
	}
}
$_GET     = $get;
$_POST    = $post;
$_REQUEST = array_merge( $get, $post );
$method   = getenv( 'WPLPRO_METHOD' ) === 'POST' ? 'POST' : 'GET';
$host     = getenv( 'WPLPRO_HOST' );
$_SERVER['HTTP_HOST']       = $host;
$_SERVER['SERVER_NAME']     = $host;
$_SERVER['REQUEST_METHOD']  = $method;
$_SERVER['QUERY_STRING']    = http_build_query( $get );
$_SERVER['REQUEST_URI']     = '/wp-admin/' . $script . ( $_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : '' );
$_SERVER['PHP_SELF']        = '/wp-admin/' . $script;
$_SERVER['SCRIPT_NAME']     = '/wp-admin/' . $script;
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
if ( getenv( 'WPLPRO_REFERER' ) ) {
	$_SERVER['HTTP_REFERER'] = getenv( 'WPLPRO_REFERER' );
}
require getenv( 'WPLPRO_ABSPATH' ) . 'wp-admin/' . $script;
PHP;
	}

	/**
	 * Run one admin entry point and return the admin_init trace.
	 *
	 * @param string $script       Entry point file.
	 * @param array  $get          Query arguments.
	 * @param array  $post         Body arguments.
	 * @param int    $user_id      Authenticated user, or 0.
	 * @param string $method       GET or POST.
	 * @param string $nonce_action Nonce action recorded by the tracer.
	 * @return string
	 */
	private function dispatch( $script, $query, $method, $nonce_action ) {
		$get     = $query['params'];
		$post    = array();
		$user_id = $query['user_id'];
		$cookies = $query['cookies'];

		if ( 'POST' === $method ) {
			$post = $get;
			$get  = array();
		}

		$trace = tempnam( sys_get_temp_dir(), 'wplpro-trace' );
		$env   = array(
			'WPLPRO_SCRIPT'       => $script,
			'WPLPRO_GET'          => wp_json_encode( $get ),
			'WPLPRO_POST'         => wp_json_encode( $post ),
			'WPLPRO_COOKIES'      => wp_json_encode( $cookies ),
			'WPLPRO_METHOD'       => $method,
			'WPLPRO_HOST'         => WP_TESTS_DOMAIN,
			'WPLPRO_ABSPATH'      => ABSPATH,
			'WPLPRO_TRACE'        => $trace,
			'WPLPRO_NONCE_ACTION' => $nonce_action,
			'WPLPRO_REFERER'      => '',
		);

		$nonce_params = 'POST' === $method ? $post : $get;
		if ( $user_id && user_can( $user_id, 'manage_options' ) && isset( $nonce_params['_wpnonce'] ) && 'incorrect-nonce' !== $nonce_params['_wpnonce'] ) {
			$env['WPLPRO_REFERER'] = 'http://' . WP_TESTS_DOMAIN . '/wp-admin/admin.php?page=' . $nonce_params['page'];
		}

		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $this->dispatcher );
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			ABSPATH,
			$env
		);

		$this->assertIsResource( $process );
		fclose( $pipes[0] );
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );

		$contents = file_get_contents( $trace );
		unlink( $trace );
		if ( false === $contents ) {
			return '';
		}
		return trim( $contents );
	}

	/**
	 * Read an option from the database, not from the parent process cache.
	 *
	 * @param string $name Option name.
	 * @return mixed
	 */
	private function fresh_option( $name ) {
		self::commit_transaction();
		wp_cache_flush();
		return get_option( $name );
	}
}
