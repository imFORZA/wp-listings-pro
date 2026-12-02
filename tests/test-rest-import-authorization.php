<?php
/**
 * Authorization for the listing import, sync, and delete REST routes.
 *
 * These tests describe the required behavior: a user who can edit_posts but
 * cannot manage_options must not publish, overwrite, or delete listing and
 * agent records through these routes. They fail while that permission check
 * is only current_user_can( 'edit_posts' ).
 *
 * Run:
 *   WP_TESTS_DIR=/tmp/wordpress-tests-lib \
 *   WP_TESTS_PHPUNIT_POLYFILLS_PATH=/path/to/phpunit-polyfills \
 *   phpunit -c tests/phpunit-rest-authorization.xml
 *
 * @package WP-Listings-Pro
 */

/**
 * Exercises import-listings, sync-all, and delete-listing as low-privilege users.
 */
class WPLPRO_Rest_Import_Authorization_Test extends WP_UnitTestCase {

	const KEPT_MLS  = 'MLS-KEEP';
	const NEW_MLS   = 'MLS-NEW';
	const AGENT_ID  = '42';
	const API_KEY   = 'placeholder-not-a-real-key';

	/**
	 * Featured feed shared by the import and sync requests.
	 *
	 * @var array
	 */
	private $featured = array();

	/**
	 * Sold feed. Empty unless a test is covering sold-delete during sync.
	 *
	 * @var array
	 */
	private $sold = array();

	/**
	 * Agent feed.
	 *
	 * @var array
	 */
	private $agents = array();

	public function set_up() {
		parent::set_up();
		$this->install_required_idx_file();
		$this->featured = array(
			$this->property( self::KEPT_MLS, '100 Keep St', '100000' ),
			$this->property( self::NEW_MLS, '200 New St', '200000' ),
		);
		$this->sold   = array();
		$this->agents = array(
			'agent' => array(
				$this->agent_record( 'Original Title', '555-0100' ),
			),
		);
		add_filter( 'pre_http_request', array( $this, 'filter_http_request' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'filter_http_request' ), 10 );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		parent::tear_down();
	}

	/**
	 * Users who can reach the routes in the reported attack.
	 *
	 * @return array
	 */
	public function low_privilege_roles() {
		return array(
			array( 'contributor' ),
			array( 'author' ),
			array( 'editor' ),
		);
	}

	/**
	 * @dataProvider low_privilege_roles
	 *
	 * @param string $role Role slug.
	 */
	public function test_low_privilege_user_cannot_publish_or_delete_via_import( $role ) {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => $role ) );
		$this->assertTrue( user_can( $user_id, 'edit_posts' ) );
		$this->assertFalse( user_can( $user_id, 'manage_options' ) );

		$kept_id = $this->listing( $admin_id, 'Original kept listing', 'publish', self::KEPT_MLS, '100000' );
		$this->remember_listing( self::KEPT_MLS, $kept_id, 'publish' );
		$this->settings( $admin_id, 'sold-delete' );

		foreach ( array( 'GET', 'POST' ) as $method ) {
			$response = $this->dispatch_rest(
				$user_id,
				$method,
				'/wp-listings-pro/v1/import-listings',
				array( 'mlses' => self::NEW_MLS )
			);

			$created = $this->listing_ids_for_mls( self::NEW_MLS );
			$detail  = array();
			foreach ( $created as $created_id ) {
				$detail[] = get_post_status( $created_id ) . ' author ' . get_post_field( 'post_author', $created_id );
			}
			$this->assertSame(
				array(),
				$created,
				$method . ' import by ' . $role . ' published ' . implode( ', ', $detail ) . ' under import author ' . $admin_id
			);
			$this->assertSame( array(), $this->listing_import_batches(), $method . ' import must not enqueue a publish' );
			$this->assertNotNull( get_post( $kept_id ) );
			$this->assertSame( 'publish', get_post_status( $kept_id ) );
			$this->assertGreaterThanOrEqual(
				400,
				$this->response_status( $response ),
				$method . ' import-listings must be rejected for ' . $role
			);
		}
	}

	/**
	 * @dataProvider low_privilege_roles
	 *
	 * @param string $role Role slug.
	 */
	public function test_low_privilege_user_cannot_republish_an_imported_listing( $role ) {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => $role ) );
		$draft_id = $this->listing( $admin_id, 'Draft imported listing', 'draft', self::KEPT_MLS, '100000' );
		$this->remember_listing( self::KEPT_MLS, $draft_id, 'draft' );
		$this->settings( $admin_id, '' );

		$response = $this->dispatch_rest(
			$user_id,
			'GET',
			'/wp-listings-pro/v1/import-listings',
			array( 'mlses' => self::KEPT_MLS )
		);

		$this->assertSame( 'draft', get_post_status( $draft_id ) );
		$this->assertGreaterThanOrEqual( 400, $this->response_status( $response ) );
	}

	/**
	 * @dataProvider low_privilege_roles
	 *
	 * @param string $role Role slug.
	 */
	public function test_low_privilege_user_cannot_overwrite_listing_or_agent_via_sync( $role ) {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => $role ) );
		$kept_id  = $this->listing( $admin_id, 'Synced listing', 'publish', self::KEPT_MLS, '100000' );
		$this->remember_listing( self::KEPT_MLS, $kept_id, 'publish' );
		update_post_meta( $kept_id, '_listing_sync_update', '' );

		$agent_post = $this->factory->post->create(
			array(
				'post_type'   => 'employee',
				'post_status' => 'publish',
				'post_title'  => 'Original agent',
				'post_author' => $admin_id,
			)
		);
		update_option(
			'WPLPROAgents_idx_agent_wp_options',
			array(
				self::AGENT_ID => array(
					'agentID' => self::AGENT_ID,
					'post_id' => $agent_post,
					'status'  => 'publish',
				),
			)
		);
		$this->agents = array(
			'agent' => array(
				$this->agent_record( 'Feed Title', '555-0199' ),
			),
		);
		$this->featured[0]['listingPrice'] = '999999';
		$this->settings( $admin_id, '' );

		foreach ( array( 'GET', 'POST' ) as $method ) {
			$response = $this->dispatch_rest(
				$user_id,
				$method,
				'/wp-listings-pro/v1/sync-all',
				array()
			);

			$changes = array();
			$price   = get_post_meta( $kept_id, '_listing_price', true );
			if ( '100000' !== $price ) {
				$changes[] = 'listing price ' . $price;
			}
			if ( 'Synced listing' !== get_post_field( 'post_title', $kept_id ) ) {
				$changes[] = 'listing title ' . get_post_field( 'post_title', $kept_id );
			}
			$phone = get_post_meta( $agent_post, '_employee_phone', true );
			if ( '' !== $phone ) {
				$changes[] = 'agent phone ' . $phone;
			}
			$jobs = wp_get_object_terms( $agent_post, 'job-types', array( 'fields' => 'names' ) );
			if ( ! empty( $jobs ) && ! is_wp_error( $jobs ) ) {
				$changes[] = 'agent job-types ' . implode( ',', $jobs );
			}
			$this->assertSame( array(), $changes, $method . ' sync-all by ' . $role . ' changed records' );
			$this->assertGreaterThanOrEqual( 400, $this->response_status( $response ), $method . ' sync-all must be rejected for ' . $role );
		}
	}

	/**
	 * @dataProvider low_privilege_roles
	 *
	 * @param string $role Role slug.
	 */
	public function test_low_privilege_user_cannot_delete_sold_listing_via_sync( $role ) {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => $role ) );
		$kept_id  = $this->listing( $admin_id, 'Sold listing', 'publish', self::KEPT_MLS, '100000' );
		$this->remember_listing( self::KEPT_MLS, $kept_id, 'publish' );
		$this->sold = array(
			$this->property( self::KEPT_MLS, '100 Keep St', '100000' ),
		);
		$this->settings( $admin_id, 'sold-delete' );

		$response = $this->dispatch_rest(
			$user_id,
			'GET',
			'/wp-listings-pro/v1/sync-all',
			array()
		);

		$this->assertNotNull( get_post( $kept_id ) );
		$this->assertSame( 'publish', get_post_status( $kept_id ) );
		$this->assertGreaterThanOrEqual( 400, $this->response_status( $response ) );
	}

	/**
	 * @dataProvider low_privilege_roles
	 *
	 * @param string $role Role slug.
	 */
	public function test_low_privilege_user_cannot_delete_listing_by_id( $role ) {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$user_id  = $this->factory->user->create( array( 'role' => $role ) );
		$target   = $this->listing( $admin_id, 'Delete target', 'publish', self::KEPT_MLS, '100000' );
		$other    = $this->listing( $admin_id, 'Untargeted listing', 'publish', self::NEW_MLS, '200000' );

		$response = $this->dispatch_rest(
			$user_id,
			'POST',
			'/wp-listings-pro/v1/delete-listing',
			array( 'id' => (string) $target )
		);

		$this->assertNotNull( get_post( $target ), 'The listing id in the request must not be deleted' );
		$this->assertNotNull( get_post( $other ) );
		$this->assertGreaterThanOrEqual( 400, $this->response_status( $response ) );
	}

	public function test_subscriber_and_guest_cannot_import() {
		$admin_id     = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$subscriber   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$this->assertFalse( user_can( $subscriber, 'edit_posts' ) );
		$kept_id = $this->listing( $admin_id, 'Original kept listing', 'publish', self::KEPT_MLS, '100000' );
		$this->remember_listing( self::KEPT_MLS, $kept_id, 'publish' );
		$this->settings( $admin_id, 'sold-delete' );

		foreach ( array( $subscriber, 0 ) as $user_id ) {
			$response = $this->dispatch_rest(
				$user_id,
				'GET',
				'/wp-listings-pro/v1/import-listings',
				array( 'mlses' => self::NEW_MLS )
			);
			$this->assertGreaterThanOrEqual( 400, $this->response_status( $response ) );
			$this->assertNotNull( get_post( $kept_id ) );
			$this->assertSame( array(), $this->listing_ids_for_mls( self::NEW_MLS ) );
		}
	}

	/**
	 * An administrator is still able to run the import on a method the route accepts.
	 */
	public function test_administrator_can_import_on_an_accepted_method() {
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( user_can( $admin_id, 'manage_options' ) );
		$this->settings( $admin_id, 'sold-delete' );

		$method = $this->accepted_method( '/wp-listings-pro/v1/import-listings' );
		$this->assertNotEmpty( $method );

		$response = $this->dispatch_rest(
			$admin_id,
			$method,
			'/wp-listings-pro/v1/import-listings',
			array( 'mlses' => self::NEW_MLS )
		);

		$this->assertSame( 200, $this->response_status( $response ) );
		$created = $this->listing_ids_for_mls( self::NEW_MLS );
		$this->assertCount( 1, $created );
		$this->assertSame( 'publish', get_post_status( $created[0] ) );
		$this->assertEquals( $admin_id, get_post_field( 'post_author', $created[0] ) );
	}

	/**
	 * Short-circuit transport only. idx_api still parses the response, and the
	 * background importer still runs its own ajax handler.
	 *
	 * @param false|array|WP_Error $preempt Preemptive response.
	 * @param array                $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return false|array
	 */
	public function filter_http_request( $preempt, $args, $url ) {
		if ( false !== strpos( $url, 'api.idxbroker.com' ) ) {
			if ( false !== strpos( $url, '/clients/agents' ) ) {
				$body = wp_json_encode( $this->agents );
			} elseif ( false !== strpos( $url, 'soldpending' ) ) {
				$body = wp_json_encode( $this->sold );
			} elseif ( false !== strpos( $url, 'featured' ) ) {
				$body = wp_json_encode( $this->featured );
			} else {
				$body = '[]';
			}
			return $this->http_response( $body );
		}

		if ( false !== strpos( $url, 'admin-ajax.php' ) ) {
			$query = array();
			$parts = wp_parse_url( $url );
			if ( ! empty( $parts['query'] ) ) {
				parse_str( $parts['query'], $query );
			}
			if ( ! empty( $query['nonce'] ) ) {
				$_REQUEST['nonce'] = $query['nonce'];
			}
			if ( ! empty( $query['action'] ) ) {
				try {
					do_action( 'wp_ajax_nopriv_' . $query['action'] );
				} catch ( WPDieException $exception ) {
					// The background handler ends in wp_die() after the task runs.
				}
			}
			return $this->http_response( '' );
		}

		return $preempt;
	}

	/**
	 * Build the request the way WP_REST_Server::serve_request() does, then run
	 * its authentication check and dispatch. Header emission is not part of
	 * the authorization decision.
	 *
	 * @param int    $user_id User ID, or 0 for a logged-out request.
	 * @param string $method  HTTP method.
	 * @param string $route   REST route.
	 * @param array  $params  Query or body parameters.
	 * @return WP_REST_Response|WP_Error
	 */
	private function dispatch_rest( $user_id, $method, $route, $params ) {
		wp_set_current_user( $user_id );
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		$_SERVER['REQUEST_METHOD']      = $method;
		$_GET                           = $params;
		$_POST                          = ( 'GET' === $method ) ? array() : $params;
		$_REQUEST                       = array_merge( array( '_wpnonce' => $_SERVER['HTTP_X_WP_NONCE'] ), $_GET, $_POST );

		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( wp_unslash( $_GET ) );
		$request->set_body_params( wp_unslash( $_POST ) );

		$server = rest_get_server();
		$auth   = $server->check_authentication();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		return $server->dispatch( $request );
	}

	/**
	 * @param WP_REST_Response|WP_Error $result Dispatch result.
	 * @return int
	 */
	private function response_status( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) ) {
				return (int) $data['status'];
			}
			return 500;
		}
		return (int) $result->get_status();
	}

	/**
	 * @param string $route Route without a trailing slash.
	 * @return string
	 */
	private function accepted_method( $route ) {
		$server = rest_get_server();
		foreach ( $server->get_routes() as $pattern => $handlers ) {
			if ( ! preg_match( '@^' . $pattern . '$@i', $route ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				if ( ! empty( $handler['methods']['GET'] ) ) {
					return 'GET';
				}
				if ( ! empty( $handler['methods']['POST'] ) ) {
					return 'POST';
				}
			}
		}
		return '';
	}

	/**
	 * wp_listings_update_post requires this file before it updates listings.
	 * The update does not call anything defined in that file.
	 */
	private function install_required_idx_file() {
		$dir = ABSPATH . 'wp-content/plugins/idx-broker-platinum/idx';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		$path = $dir . '/idx-api.php';
		if ( ! file_exists( $path ) ) {
			file_put_contents( $path, "<?php\n" );
		}
	}

	/**
	 * @param string $mls     Listing id.
	 * @param string $address Address.
	 * @param string $price   Price.
	 * @return array
	 */
	private function property( $mls, $address, $price ) {
		return array(
			'listingID'      => $mls,
			'address'        => $address,
			'remarksConcat'  => 'Remarks ' . $mls,
			'listingPrice'   => $price,
			'propStatus'     => 'A',
			'idxPropType'    => 'Residential',
			'cityName'       => 'Test City',
			'countyName'     => 'Test County',
			'state'          => 'CA',
			'zipcode'        => '00000',
			'sqFt'           => '10',
			'yearBuilt'      => '1990',
			'bedrooms'       => '3',
			'totalBaths'     => '2',
			'partialBaths'   => '0',
			'acres'          => '1',
			'archiveStatus'  => 'Sold',
			'fullDetailsURL' => 'https://example.test/listing/' . $mls,
			'image'          => array(
				'totalCount' => 0,
			),
		);
	}

	/**
	 * @param string $title Job title from the feed.
	 * @param string $phone Phone from the feed.
	 * @return array
	 */
	private function agent_record( $title, $phone ) {
		return array(
			'agentID'           => self::AGENT_ID,
			'agentTitle'        => $title,
			'agentDisplayName'  => 'Feed Agent',
			'agentFirstName'    => 'Feed',
			'agentLastName'     => 'Agent',
			'agentContactPhone' => $phone,
			'agentCellPhone'    => '',
			'agentEmail'        => 'feed-agent@example.test',
			'agentURL'          => '',
			'address'           => '',
			'city'              => '',
			'stateProvince'     => '',
			'zipCode'           => '',
			'bioDetails'        => '',
			'agentPhotoURL'     => null,
		);
	}

	/**
	 * @param int    $author Author ID.
	 * @param string $title  Post title.
	 * @param string $status Post status.
	 * @param string $mls    MLS id.
	 * @param string $price  Stored price.
	 * @return int
	 */
	private function listing( $author, $title, $status, $mls, $price ) {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'listing',
				'post_status' => $status,
				'post_title'  => $title,
				'post_author' => $author,
			)
		);
		update_post_meta( $post_id, '_listing_mls', $mls );
		update_post_meta( $post_id, '_listing_price', $price );
		return $post_id;
	}

	/**
	 * @param string $mls     MLS id.
	 * @param int    $post_id Listing ID.
	 * @param string $status  Stored import status.
	 */
	private function remember_listing( $mls, $post_id, $status ) {
		$options          = get_option( 'wplpro_idx_featured_listing_wp_options' );
		$options          = is_array( $options ) ? $options : array();
		$options[ $mls ]  = array(
			'listingID' => $mls,
			'post_id'   => $post_id,
			'status'    => $status,
		);
		update_option( 'wplpro_idx_featured_listing_wp_options', $options );
	}

	/**
	 * @param int    $import_author User credited for imported posts.
	 * @param string $sold          Sold handling. Empty leaves the stored behavior unset.
	 */
	private function settings( $import_author, $sold ) {
		$settings = array(
			'wplpro_api_key'       => self::API_KEY,
			'import_author'        => $import_author,
			'wplpro_listings_slug' => 'listings',
			'wplpro_idx_update'    => 'update-all',
		);
		if ( '' !== $sold ) {
			$settings['wplpro_idx_sold'] = $sold;
		}
		update_option( 'wplpro_plugin_settings', $settings );
	}

	/**
	 * @param string $mls MLS id.
	 * @return int[]
	 */
	private function listing_ids_for_mls( $mls ) {
		return get_posts(
			array(
				'post_type'      => 'listing',
				'post_status'    => 'any',
				'meta_key'       => '_listing_mls',
				'meta_value'     => $mls,
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
	}

	/**
	 * @return array
	 */
	private function listing_import_batches() {
		global $wpdb;
		$like = $wpdb->esc_like( 'wp_background-processing-listings_batch_' ) . '%';
		return $wpdb->get_results( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
	}

	/**
	 * @param string $body Response body.
	 * @return array
	 */
	private function http_response( $body ) {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
