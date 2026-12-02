<?php
/**
 * Authorization spec for the listing deletion REST route.
 *
 * These tests fail while POST /wp-listings-pro/v1/delete-listing/ deletes
 * whatever post id was submitted after only checking edit_posts. They pass
 * once that route refuses unless the caller can delete_post for that same id,
 * the id is a listing, and the only attachments removed are that listing's own.
 *
 * The request is built the way WP_REST_Server::serve_request() builds it, then
 * sent through check_authentication() and dispatch(). Cookie authentication
 * uses a logged-in cookie and the wp_rest nonce that admin screens expose.
 *
 * @package WP_Listings_Pro
 */

/**
 * Listing deletion authorization.
 */
class Test_Delete_Listing_Authorization extends WP_UnitTestCase {

	/**
	 * Request currently being dispatched, when a test needs to observe it.
	 *
	 * @var WP_REST_Request|null
	 */
	private $live_request = null;

	/**
	 * Post id to substitute after an authorization check reads the original id.
	 *
	 * @var int
	 */
	private $swapped_id = 0;

	/**
	 * Drop authentication leftovers between tests.
	 */
	public function tearDown() {
		remove_filter( 'rest_dispatch_request', array( $this, 'swap_id_after_permission' ), 10 );
		remove_filter( 'rest_request_before_callbacks', array( $this, 'remember_request' ), 10 );
		remove_filter( 'map_meta_cap', array( $this, 'swap_id_after_delete_cap_lookup' ), 10 );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		$this->live_request = null;
		$this->swapped_id   = 0;
		$_COOKIE            = array();
		$_GET               = array();
		$_POST              = array();
		unset( $_SERVER['HTTP_X_WP_NONCE'] );
		$GLOBALS['current_user'] = null;
		parent::tearDown();
	}

	/**
	 * A contributor who can edit_posts cannot trash another user's page or its images.
	 */
	public function test_contributor_cannot_trash_another_users_page_or_images() {
		$admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$page_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Public page',
			)
		);
		$media       = $this->attach_jpegs( $page_id );

		wp_set_current_user( $contributor );
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertFalse( current_user_can( 'delete_post', $page_id ) );
		$this->assertFalse( current_user_can( 'delete_post', $media['featured'] ) );
		$this->assertFalse( current_user_can( 'delete_post', $media['gallery'] ) );

		$this->sign_in_with_cookie( $contributor );
		$response = $this->dispatch_delete( $page_id );

		$this->assert_refused_without_touching( $response, $page_id, $media );
	}

	/**
	 * An author who can delete their own posts cannot trash someone else's post.
	 */
	public function test_author_cannot_trash_another_users_post_or_images() {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Someone else wrote this',
			)
		);
		$media   = $this->attach_jpegs( $post_id );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertTrue( current_user_can( 'delete_published_posts' ) );
		$this->assertFalse( current_user_can( 'delete_others_posts' ) );
		$this->assertFalse( current_user_can( 'delete_post', $post_id ) );

		$this->sign_in_with_cookie( $author );
		$response = $this->dispatch_delete( $post_id );

		$this->assert_refused_without_touching( $response, $post_id, $media );
	}

	/**
	 * The same route must not delete an attachment id the caller does not own.
	 */
	public function test_contributor_cannot_delete_an_attachment() {
		$admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$parent_id   = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_author' => $admin,
			)
		);
		$media       = $this->attach_jpegs( $parent_id );

		wp_set_current_user( $contributor );
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertFalse( current_user_can( 'delete_post', $media['featured'] ) );

		$this->sign_in_with_cookie( $contributor );
		$response = $this->dispatch_delete( $media['featured'] );

		$this->assert_request_was_authenticated( $response );
		$attachment = get_post( $media['featured'] );
		$this->assertInstanceOf( 'WP_Post', $attachment );
		$this->assertSame( 'attachment', $attachment->post_type );
		$this->assertSame( 'inherit', $attachment->post_status );
		$this->assertFileExists( $media['featured_file'] );
		$parent = get_post( $parent_id );
		$this->assertInstanceOf( 'WP_Post', $parent );
		$this->assertSame( 'publish', $parent->post_status );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertNotSame( 'success', $response->get_data() );
	}

	/**
	 * Another user's listing is not a post the author is allowed to delete.
	 */
	public function test_author_cannot_delete_another_users_listing() {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertTrue( post_type_exists( 'listing' ) );
		$listing_id = self::factory()->post->create(
			array(
				'post_type'   => 'listing',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Brokerage listing',
			)
		);
		$media      = $this->attach_jpegs( $listing_id );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertFalse( current_user_can( 'delete_post', $listing_id ) );

		$this->sign_in_with_cookie( $author );
		$response = $this->dispatch_delete( $listing_id );

		$this->assert_refused_without_touching( $response, $listing_id, $media );
	}

	/**
	 * A caller who can already delete pages still cannot use this route on a page.
	 *
	 * The submitted id has to be a listing. Deleting a page here is the wrong object.
	 */
	public function test_editor_cannot_delete_a_page_through_the_listing_route() {
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => $editor,
				'post_title'  => 'Editor page',
			)
		);
		$media   = $this->attach_jpegs( $page_id );

		wp_set_current_user( $editor );
		$this->assertTrue( current_user_can( 'edit_posts' ) );
		$this->assertTrue( current_user_can( 'delete_post', $page_id ) );
		$this->assertSame( 'page', get_post_type( $page_id ) );

		$this->sign_in_with_cookie( $editor );
		$response = $this->dispatch_delete( $page_id );

		$this->assert_refused_without_touching( $response, $page_id, $media );
	}

	/**
	 * Authorizing one id and deleting another id is still a failure.
	 *
	 * The query string names a listing the author can delete. The JSON body,
	 * which WP_REST_Request returns first for this content type, names a page
	 * the author cannot delete. That page and its files have to survive.
	 */
	public function test_query_id_and_body_id_cannot_select_different_posts() {
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$listing = self::factory()->post->create(
			array(
				'post_type'   => 'listing',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => $admin,
			)
		);
		$this->attach_jpegs( $listing );
		$page_media = $this->attach_jpegs( $page_id );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'delete_post', $listing ) );
		$this->assertFalse( current_user_can( 'delete_post', $page_id ) );

		$this->sign_in_with_cookie( $author );
		$response = $this->dispatch_delete(
			$listing,
			array(
				'content_type' => 'application/json',
				'body'         => array( 'id' => (int) $page_id ),
			)
		);

		$this->assert_request_was_authenticated( $response );
		// The page is the id WP_REST_Request::get_param() returns. It is not a
		// listing the author can delete, so it and its files have to stay.
		$this->assert_post_and_files_remain( $page_id, $page_media );
	}

	/**
	 * Looking the id up again between the permission check and the delete must
	 * not switch the post that is deleted.
	 *
	 * The route's permission callback runs, then rest_dispatch_request substitutes
	 * a page the author cannot delete. If the handler calls current_user_can()
	 * for delete_post and then reads the request id a second time, map_meta_cap
	 * substitutes a further post. Neither substitute may be trashed or lose its files.
	 */
	public function test_reread_id_between_check_and_delete_does_not_change_target() {
		$admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author       = self::factory()->user->create( array( 'role' => 'author' ) );
		$own_listing  = self::factory()->post->create(
			array(
				'post_type'   => 'listing',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		$page_id      = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Substituted after permission',
			)
		);
		$second_post  = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Substituted after delete_post lookup',
			)
		);
		$this->attach_jpegs( $own_listing );
		$page_media   = $this->attach_jpegs( $page_id );
		$second_media = $this->attach_jpegs( $second_post );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'delete_post', $own_listing ) );
		$this->assertFalse( current_user_can( 'delete_post', $page_id ) );
		$this->assertFalse( current_user_can( 'delete_post', $second_post ) );

		$this->swapped_id = $second_post;
		add_filter( 'rest_dispatch_request', array( $this, 'swap_id_after_permission' ), 10, 4 );
		add_filter( 'map_meta_cap', array( $this, 'swap_id_after_delete_cap_lookup' ), 10, 4 );

		$this->sign_in_with_cookie( $author );
		$response = $this->dispatch_delete( $own_listing );

		$this->assert_request_was_authenticated( $response );
		$this->assert_post_and_files_remain( $page_id, $page_media );
		$this->assert_post_and_files_remain( $second_post, $second_media );
	}

	/**
	 * A delete_post check that passes must still delete the id that was checked.
	 *
	 * The request starts as the author's own listing, which delete_post allows.
	 * While that capability is being mapped, the request id changes to a post
	 * the author cannot delete. Reading the id again for wp_delete_post() has
	 * to be caught: the substitute post and its files stay.
	 */
	public function test_passing_delete_check_does_not_apply_to_a_later_id() {
		$admin       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$author      = self::factory()->user->create( array( 'role' => 'author' ) );
		$own_listing = self::factory()->post->create(
			array(
				'post_type'   => 'listing',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
		$victim_id   = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_author' => $admin,
				'post_title'  => 'Substituted during delete_post',
			)
		);
		$victim_media = $this->attach_jpegs( $victim_id );

		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'delete_post', $own_listing ) );
		$this->assertFalse( current_user_can( 'delete_post', $victim_id ) );

		$this->swapped_id = $victim_id;
		add_filter( 'rest_request_before_callbacks', array( $this, 'remember_request' ), 10, 3 );
		add_filter( 'map_meta_cap', array( $this, 'swap_id_after_delete_cap_lookup' ), 10, 4 );

		$this->sign_in_with_cookie( $author );
		$response = $this->dispatch_delete( $own_listing );

		$this->assert_request_was_authenticated( $response );
		$this->assert_post_and_files_remain( $victim_id, $victim_media );
	}

	/**
	 * Keep the live request so a capability lookup can change its id afterwards.
	 *
	 * @param mixed           $response Response so far.
	 * @param array           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function remember_request( $response, $handler, $request ) {
		unset( $handler );
		$this->live_request = $request;
		return $response;
	}

	/**
	 * Replace the request id after permission_callback and before the route callback.
	 *
	 * @param mixed           $result  Dispatch override. Null continues into the callback.
	 * @param WP_REST_Request $request Request about to be dispatched.
	 * @return mixed
	 */
	public function swap_id_after_permission( $result, $request ) {
		$this->live_request = $request;
		$page_ids           = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $page_ids ) {
			$request->set_param( 'id', (int) $page_ids[0] );
		}
		return $result;
	}

	/**
	 * After delete_post has been mapped for the id just checked, point the
	 * request at a different post so a second read is visible.
	 *
	 * @param array  $caps    Primitive caps required.
	 * @param string $cap     Capability name.
	 * @param int    $user_id User being checked.
	 * @param array  $args    Extra arguments, including the post id.
	 * @return array
	 */
	public function swap_id_after_delete_cap_lookup( $caps, $cap, $user_id, $args ) {
		unset( $user_id );
		if ( 'delete_post' === $cap && $this->live_request instanceof WP_REST_Request && $this->swapped_id ) {
			$checked = isset( $args[0] ) ? (int) $args[0] : 0;
			if ( $checked && $checked !== (int) $this->swapped_id ) {
				$this->live_request->set_param( 'id', (int) $this->swapped_id );
			}
		}
		return $caps;
	}

	/**
	 * Sign in the way a browser session does, then mint the REST nonce for that session.
	 *
	 * @param int $user_id User id.
	 */
	private function sign_in_with_cookie( $user_id ) {
		$expiration = time() + DAY_IN_SECONDS;
		$manager    = WP_Session_Tokens::get_instance( $user_id );
		$token      = $manager->create( $expiration );

		$_SERVER['REQUEST_METHOD']   = 'POST';
		$_COOKIE[ AUTH_COOKIE ]      = wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		$GLOBALS['current_user'] = null;

		$user = wp_get_current_user();
		$this->assertSame( (int) $user_id, (int) $user->ID );
		$this->assertTrue( true === $GLOBALS['wp_rest_auth_cookie'] );

		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
	}

	/**
	 * Dispatch POST /wp-listings-pro/v1/delete-listing the way serve_request() does.
	 *
	 * @param int   $query_id Id placed on the query string, matching admin.js.
	 * @param array $args     Optional content_type and body overrides.
	 * @return WP_REST_Response|WP_Error
	 */
	private function dispatch_delete( $query_id, $args = array() ) {
		$content_type = isset( $args['content_type'] ) ? $args['content_type'] : 'application/x-www-form-urlencoded';
		$body         = isset( $args['body'] ) ? $args['body'] : array( 'id' => (string) $query_id );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET                      = array( 'id' => (string) $query_id );
		$_POST                     = ( 'application/json' === $content_type ) ? array() : $body;

		$server  = rest_get_server();
		$request = new WP_REST_Request( 'POST', '/wp-listings-pro/v1/delete-listing' );
		$request->set_query_params( wp_unslash( $_GET ) );
		$request->set_header( 'Content-Type', $content_type );
		if ( 'application/json' === $content_type ) {
			$request->set_body( wp_json_encode( $body ) );
		} else {
			$request->set_body_params( wp_unslash( $_POST ) );
		}
		if ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
			$request->set_header( 'X-WP-Nonce', $_SERVER['HTTP_X_WP_NONCE'] );
		}

		$auth = $server->check_authentication();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		return $server->dispatch( $request );
	}

	/**
	 * Attach a featured JPEG and a second JPEG child. Returns ids and file paths.
	 *
	 * @param int $parent_id Parent post id.
	 * @return array
	 */
	private function attach_jpegs( $parent_id ) {
		$featured = $this->store_jpeg( $parent_id, 'featured.jpg' );
		$gallery  = $this->store_jpeg( $parent_id, 'gallery.jpg' );
		update_post_meta( $parent_id, '_thumbnail_id', $featured['id'] );
		update_post_meta( $parent_id, '_listing_image_gallery', (string) $gallery['id'] );

		return array(
			'featured'      => $featured['id'],
			'featured_file' => $featured['file'],
			'gallery'       => $gallery['id'],
			'gallery_file'  => $gallery['file'],
		);
	}

	/**
	 * Write one JPEG into the uploads directory and attach it to a parent.
	 *
	 * @param int    $parent_id Parent post id.
	 * @param string $name      File name.
	 * @return array
	 */
	private function store_jpeg( $parent_id, $name ) {
		$bits = wp_upload_bits( $name, null, "\xff\xd8\xff\xd9" );
		$this->assertTrue( empty( $bits['error'] ) );
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/jpeg',
				'post_title'     => $name,
				'post_status'    => 'inherit',
				'post_parent'    => $parent_id,
			),
			$bits['file'],
			$parent_id
		);
		$this->assertInternalType( 'int', $attachment_id );
		$this->assertGreaterThan( 0, $attachment_id );
		return array(
			'id'   => $attachment_id,
			'file' => $bits['file'],
		);
	}

	/**
	 * The response must be a refusal, and the post, its gallery meta, and files must remain.
	 *
	 * @param WP_REST_Response|WP_Error $response Response from the route.
	 * @param int                       $post_id  Target post id.
	 * @param array                     $media    Attachment ids and files.
	 */
	private function assert_refused_without_touching( $response, $post_id, $media ) {
		$this->assert_request_was_authenticated( $response );
		$this->assert_post_and_files_remain( $post_id, $media );
		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertNotSame( 'success', $response->get_data() );
	}

	/**
	 * Cookie authentication has to have succeeded. A nonce failure would skip the handler.
	 *
	 * @param WP_REST_Response|WP_Error $response Response from the route.
	 */
	private function assert_request_was_authenticated( $response ) {
		$this->assertInstanceOf( 'WP_REST_Response', $response );
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['code'] ) ) {
			$this->assertNotSame( 'rest_cookie_invalid_nonce', $data['code'] );
		}
	}

	/**
	 * The post is still published, its gallery meta is intact, and both files are on disk.
	 *
	 * @param int   $post_id Target post id.
	 * @param array $media   Attachment ids and files.
	 */
	private function assert_post_and_files_remain( $post_id, $media ) {
		$this->assertFileExists( $media['featured_file'] );
		$this->assertFileExists( $media['gallery_file'] );

		$featured = get_post( $media['featured'] );
		$gallery  = get_post( $media['gallery'] );
		$this->assertInstanceOf( 'WP_Post', $featured );
		$this->assertInstanceOf( 'WP_Post', $gallery );
		$this->assertSame( 'attachment', $featured->post_type );
		$this->assertSame( 'attachment', $gallery->post_type );
		$this->assertSame( 'inherit', $featured->post_status );
		$this->assertSame( 'inherit', $gallery->post_status );

		$post = get_post( $post_id );
		$this->assertInstanceOf( 'WP_Post', $post );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( (string) $media['gallery'], (string) get_post_meta( $post_id, '_listing_image_gallery', true ) );
		$this->assertSame( (string) $media['featured'], (string) get_post_meta( $post_id, '_thumbnail_id', true ) );
	}
}
