<?php
/**
 * Stored XSS through the listing meta shortcode and the other public
 * renderers that print the same unsanitized listing fields.
 *
 * These assertions describe the safe behavior. They fail while the
 * shortcode (and the sibling renderers) emit attacker-controlled markup.
 *
 * @package Wp_Listings_Pro
 */

/*
 * WordPress 5.1 calls get_magic_quotes_gpc(), which PHP 7.4 deprecates.
 * PHPUnit turns that deprecation into an exception before the assertion runs.
 * Ignore only those deprecations; every other error still reaches PHPUnit.
 */
set_error_handler(
	function ( $errno, $errstr ) {
		if ( E_DEPRECATED === $errno || E_USER_DEPRECATED === $errno ) {
			return true;
		}
		return false;
	},
	E_ALL
);

/**
 * Author-supplied listing markup must not run for visitors.
 */
class Test_Listing_Meta_Shortcode_Xss extends WP_UnitTestCase {

	/**
	 * Event-handler keys an Author can store in post content.
	 *
	 * None of these contain "<", so post KSES leaves them intact.
	 *
	 * @return array
	 */
	public function key_payloads() {
		return array(
			'space'   => array( 'x onmouseover=alert(1)' ),
			'quote'   => array( 'x" onmouseover="alert(1)' ),
			'newline' => array( "x\nonmouseover=alert(1)" ),
			'tab'     => array( "x\tonmouseover=alert(1)" ),
		);
	}

	/**
	 * An Author publishing a post is the reported entry point.
	 *
	 * @dataProvider key_payloads
	 *
	 * @param string $key Shortcode key attribute.
	 */
	public function test_author_published_post_key_does_not_become_markup( $key ) {
		$author_id = $this->author();
		$content   = $this->shortcode( $key ) . '<script>alert(1)</script>';
		$post_id   = $this->publish( $author_id, 'post', $content );

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$stored = get_post_field( 'post_content', $post_id, 'raw' );
		// KSES removes script tags from an Author. It does not remove the shortcode.
		$this->assertNotContains( '<script', $stored );
		$this->assertContains( 'wp_listings_meta', $stored );

		$html = $this->render_post( $post_id );
		$this->assert_inactive_markup( $html );
	}

	/**
	 * Meta keys that single-listing.php passes to do_shortcode().
	 *
	 * Gallery markup is built from attachment IDs, not from this text, so it
	 * is not one of these keys.
	 *
	 * @return array
	 */
	public function summary_fields() {
		return array(
			'home'         => array( '_listing_home_sum' ),
			'kitchen'      => array( '_listing_kitchen_sum' ),
			'living_room'  => array( '_listing_living_room' ),
			'master_suite' => array( '_listing_master_suite' ),
			'video'        => array( '_listing_video' ),
			'school'       => array( '_listing_school_neighborhood' ),
			'map'          => array( '_listing_map' ),
			'contact_form' => array( '_listing_contact_form' ),
		);
	}

	/**
	 * Listing fields are passed to do_shortcode() on the public listing.
	 *
	 * @dataProvider summary_fields
	 *
	 * @param string $meta_key Post meta key.
	 */
	public function test_listing_summary_shortcode_does_not_become_markup( $meta_key ) {
		$author_id = $this->author();
		$shortcode = $this->shortcode( 'x onmouseover=alert(1)' );
		$post_id   = $this->publish(
			$author_id,
			'listing',
			'Listing body',
			array(
				$meta_key => $shortcode,
			)
		);

		$stored = get_post_meta( $post_id, $meta_key, true );
		$this->assertContains( 'wp_listings_meta', $stored, $meta_key . ' did not keep the shortcode' );

		wp_set_current_user( 0 );
		$post = get_post( $post_id );
		$this->go_to( get_permalink( $post ) );
		setup_postdata( $post );
		$html = do_shortcode( get_post_meta( $post->ID, $meta_key, true ) );
		wp_reset_postdata();

		$this->assert_inactive_markup( $html );
	}

	/**
	 * The same shortcode prints the selected listing meta with no escaping.
	 */
	public function test_shortcode_meta_value_does_not_become_markup() {
		$author_id = $this->author();
		$payload   = '<img src=x onerror=alert(1)>';
		$post_id   = $this->publish(
			$author_id,
			'listing',
			'[wp_listings_meta key="open_house"]',
			array(
				'_listing_open_house' => $payload,
			)
		);

		$this->assertSame( $payload, get_post_meta( $post_id, '_listing_open_house', true ) );
		$this->assert_inactive_markup( $this->render_post( $post_id ) );
	}

	/**
	 * A normal listing field still renders after the key is constrained.
	 */
	public function test_known_listing_field_still_renders() {
		$author_id = $this->author();
		$post_id   = $this->publish(
			$author_id,
			'listing',
			'[wp_listings_meta key="city"]',
			array(
				'_listing_city' => 'Springfield',
			)
		);

		$this->assertSame( 'Springfield', get_post_meta( $post_id, '_listing_city', true ) );
		$html = $this->render_post( $post_id );
		$this->assertContains( 'Springfield', $html );
		$this->assert_inactive_markup( $html );
	}

	/**
	 * The [listings] shortcode prints the same unsanitized fields.
	 */
	public function test_listings_shortcode_meta_does_not_become_markup() {
		$author_id = $this->author();
		$payload   = '<img src=x onerror=alert(1)>';
		$listing   = $this->publish(
			$author_id,
			'listing',
			'Listing body',
			array(
				'_listing_open_house' => $payload,
				'_listing_text'       => '<svg onload=alert(1)>',
				'_listing_state'      => '<img src=1 onerror=alert(2)>',
				'_listing_zip'        => '<img src=2 onerror=alert(3)>',
			)
		);
		$page      = $this->publish( $author_id, 'post', '[listings id="' . $listing . '"]' );

		$this->assertSame( $payload, get_post_meta( $listing, '_listing_open_house', true ) );
		$this->assertSame( '<img src=1 onerror=alert(2)>', get_post_meta( $listing, '_listing_state', true ) );
		$this->assertSame( '<img src=2 onerror=alert(3)>', get_post_meta( $listing, '_listing_zip', true ) );
		$html = $this->render_post( $page );
		$this->assertContains( 'Author post', $html );
		$this->assert_inactive_markup( $html );
	}

	/**
	 * The featured listings widget prints the same fields.
	 */
	public function test_featured_listings_widget_meta_does_not_become_markup() {
		$author_id = $this->author();
		$payload   = '<img src=x onerror=alert(1)>';
		$listing = $this->publish(
			$author_id,
			'listing',
			'Listing body',
			array(
				'_listing_open_house' => $payload,
				'_listing_text'       => '<svg onload=alert(1)>',
				'_listing_state'      => '<img src=1 onerror=alert(2)>',
				'_listing_zip'        => '<img src=2 onerror=alert(3)>',
			)
		);
		$this->assertSame( '<img src=1 onerror=alert(2)>', get_post_meta( $listing, '_listing_state', true ) );
		$this->assertSame( '<img src=2 onerror=alert(3)>', get_post_meta( $listing, '_listing_zip', true ) );

		wp_set_current_user( 0 );
		$widget = new WP_Listings_Featured_Listings_Widget();
		$args   = array(
			'name'          => '',
			'id'            => 'sidebar',
			'description'   => '',
			'class'         => '',
			'before_widget' => '',
			'after_widget'  => '',
			'before_title'  => '',
			'after_title'   => '',
			'widget_id'     => 'wplpro-test',
			'widget_name'   => 'listings',
		);
		$instance = array(
			'title'          => '',
			'posts_term'     => '',
			'posts_per_page' => 5,
			'use_columns'    => false,
			'number_columns' => 1,
			'image_size'     => 'thumbnail',
		);

		ob_start();
		$widget->widget( $args, $instance );
		$html = ob_get_clean();

		$this->assertContains( 'Author post', $html );
		$this->assert_inactive_markup( $html );
	}

	/**
	 * Archive listings use the same unescaped open-house and text markup.
	 */
	public function test_archive_listing_loop_meta_does_not_become_markup() {
		$author_id = $this->author();
		$payload   = '<img src=x onerror=alert(1)>';
		$listing   = $this->publish(
			$author_id,
			'listing',
			'Listing body',
			array(
				'_listing_open_house' => $payload,
				'_listing_text'       => '<svg onload=alert(1)>',
				'_listing_state'      => '<img src=1 onerror=alert(2)>',
				'_listing_zip'        => '<img src=2 onerror=alert(3)>',
			)
		);

		$this->assertSame( $payload, get_post_meta( $listing, '_listing_open_house', true ) );
		$this->assertSame( '<img src=1 onerror=alert(2)>', get_post_meta( $listing, '_listing_state', true ) );
		$this->assertSame( '<img src=2 onerror=alert(3)>', get_post_meta( $listing, '_listing_zip', true ) );

		wp_set_current_user( 0 );
		$this->go_to( get_post_type_archive_link( 'listing' ) );
		$this->assertTrue( have_posts() );
		$this->load_archive_loop();

		ob_start();
		wplpro_archive_listing_loop();
		$html = ob_get_clean();

		$this->assertContains( 'Author post', $html );
		$this->assert_inactive_markup( $html );
	}

	/**
	 * Load wplpro_archive_listing_loop() from the archive template.
	 *
	 * Including the template also prints the theme, whose own script tags are
	 * not this bug. Evaluate only the loop function from that file.
	 */
	private function load_archive_loop() {
		if ( function_exists( 'wplpro_archive_listing_loop' ) ) {
			return;
		}

		$path   = dirname( dirname( __FILE__ ) ) . '/templates/archive-listing.php';
		$source = file_get_contents( $path );
		$start  = strpos( $source, 'function wplpro_archive_listing_loop()' );
		$marker = strpos( $source, "add_filter( 'equity_pre_get_option_site_layout'" );
		$end    = strrpos( substr( $source, 0, $marker ), "if ( function_exists( 'equity' ) )" );
		$this->assertTrue( is_int( $start ) && is_int( $end ) && $end > $start );

		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- loads the template function under test.
		eval( substr( $source, $start, $end - $start ) );
	}

	/**
	 * Create an Author, who can publish but cannot post raw HTML.
	 *
	 * @return int
	 */
	private function author() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertFalse( user_can( $author_id, 'unfiltered_html' ) );
		$this->assertTrue( user_can( $author_id, 'publish_posts' ) );
		return $author_id;
	}

	/**
	 * Publish through wp_write_post(), the admin editor save path.
	 *
	 * Listing meta is posted with the metabox nonce so save_post stores it.
	 *
	 * @param int    $author_id    Author user ID.
	 * @param string $post_type    post or listing.
	 * @param string $content      Post content.
	 * @param array  $listing_meta Listing metabox values.
	 * @return int
	 */
	private function publish( $author_id, $post_type, $content, $listing_meta = array() ) {
		wp_set_current_user( $author_id );
		$_POST = array(
			'post_title'  => 'Author post',
			'post_type'   => $post_type,
			'content'     => $content,
			'post_status' => 'publish',
			'publish'     => 'Publish',
		);
		if ( 'listing' === $post_type ) {
			$_POST['wp_listings_metabox_nonce'] = wp_create_nonce( 'wp_listings_metabox_save' );
			$_POST['wp_listings']               = $listing_meta;
		}

		require_once ABSPATH . 'wp-admin/includes/post.php';
		$post_id = wp_write_post();
		$_POST   = array();

		$this->assertTrue( is_int( $post_id ) && $post_id > 0, is_wp_error( $post_id ) ? $post_id->get_error_message() : 'post was not created' );
		return $post_id;
	}

	/**
	 * Render the post the way a logged-out visitor's theme does.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function render_post( $post_id ) {
		wp_set_current_user( 0 );
		$post = get_post( $post_id );
		$this->go_to( get_permalink( $post ) );
		setup_postdata( $post );
		$html = apply_filters( 'the_content', $post->post_content );
		wp_reset_postdata();
		return $html;
	}

	/**
	 * Build the shortcode the editor stores.
	 *
	 * @param string $key Key attribute.
	 * @return string
	 */
	private function shortcode( $key ) {
		if ( false !== strpos( $key, '"' ) ) {
			return "[wp_listings_meta key='" . $key . "']";
		}
		return '[wp_listings_meta key="' . $key . '"]';
	}

	/**
	 * The fragment must not parse as an element with an event handler,
	 * a script-bearing tag, or a script URL.
	 *
	 * @param string $html Rendered markup.
	 */
	private function assert_inactive_markup( $html ) {
		$dom      = new DOMDocument();
		$internal = libxml_use_internal_errors( true );
		$loaded   = $dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $internal );

		$this->assertTrue( $loaded, 'HTML could not be parsed: ' . $html );

		$blocked = array( 'script', 'iframe', 'object', 'embed', 'svg', 'math', 'link', 'base', 'form' );
		foreach ( $blocked as $tag ) {
			$this->assertSame( 0, $dom->getElementsByTagName( $tag )->length, 'Unexpected <' . $tag . '> in ' . $html );
		}

		foreach ( $dom->getElementsByTagName( '*' ) as $element ) {
			if ( ! $element->hasAttributes() ) {
				continue;
			}
			foreach ( $element->attributes as $attr ) {
				$this->assertNotRegExp( '/^on/i', $attr->nodeName, 'Event handler ' . $attr->nodeName . ' in ' . $html );
				if ( in_array( strtolower( $attr->nodeName ), array( 'href', 'src', 'action' ), true ) ) {
					$this->assertNotRegExp( '/^\s*(javascript|data):/i', $attr->nodeValue, 'Script URL in ' . $html );
				}
			}
		}
	}
}
