<?php
/**
 * Stored XSS in public listing fields.
 *
 * An Author can publish a listing. These tests save the fields from the listing
 * edit screen and render the public templates, shortcode, and widget that print
 * them. They fail while those values are written into the page as HTML.
 *
 * Paths that share the same stored values but are not asserted here:
 * - includes/class-listing-import.php writes state and ZIP from the IDX response
 *   the site operator configures. That response is not Author input.
 * - includes/wp-api.php update callback runs sanitize_text_field() and strip_tags()
 *   before update_post_meta(), so the REST write is not this bug.
 * - templates/single-listing.php details table already passes state and ZIP through
 *   esc_html(). The archive, shortcode, and widget do not.
 * - _listing_map and _listing_contact_form are passed through sanitize_text_field()
 *   in metabox_save(), so this HTML payload does not survive that write.
 * - Admin column output in includes/class-listings.php uses esc_html().
 *
 * @package Wp_Listings_Pro
 */

/**
 * Author-supplied listing meta must not run in public HTML.
 */
class Listing_Stored_Xss_Test extends WP_UnitTestCase {

	/**
	 * Author who publishes the listing.
	 *
	 * @var int
	 */
	private $author_id;

	/**
	 * Published listing.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * Create an Author listing and save the edit-screen fields.
	 */
	public function set_up() {
		parent::set_up();

		update_option(
			'wplpro_plugin_settings',
			array(
				'wplpro_currency_symbol'   => '$',
				'wplpro_listings_slug'     => 'listings',
				'wplpro_archive_posts_num' => 9,
			)
		);

		$this->author_id = self::factory()->user->create(
			array(
				'role' => 'author',
			)
		);
		wp_set_current_user( $this->author_id );

		$created = wp_insert_post(
			array(
				'post_type'    => 'listing',
				'post_status'  => 'publish',
				'post_title'   => 'Public listing',
				'post_author'  => $this->author_id,
				'post_content' => 'Listing body',
			),
			true
		);
		$this->assertNotWPError( $created );
		$this->post_id = (int) $created;

		$_POST = array(
			'wp_listings_metabox_nonce' => wp_create_nonce( 'wp_listings_metabox_save' ),
			'wp_listings'               => array(
				'_listing_text'                => $this->payload( 'ovl7text' ),
				'_listing_open_house'          => $this->payload( 'oh7time' ),
				'_listing_state'               => $this->payload( 'st7code' ),
				'_listing_zip'                 => $this->payload( 'zp7code' ),
				'_listing_video'               => $this->payload( 'vid7embed' ),
				'_listing_home_sum'            => $this->payload( 'sum7home' ),
				'_listing_kitchen_sum'         => $this->payload( 'sum7kitchen' ),
				'_listing_living_room'         => $this->payload( 'sum7living' ),
				'_listing_master_suite'        => $this->payload( 'sum7master' ),
				'_listing_school_neighborhood' => $this->payload( 'sum7school' ),
			),
		);
		// wp-settings.php slashes request data before the edit screen runs.
		$_POST    = wp_slash( $_POST );
		$_REQUEST = $_POST;

		$updated = wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_title'  => 'Public listing',
				'post_type'   => 'listing',
				'post_status' => 'publish',
				'post_author' => $this->author_id,
			),
			true
		);
		$this->assertNotWPError( $updated );
	}

	/**
	 * Drop the simulated edit-screen request.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Image markup with an error handler, prefixed so the field is still identifiable once escaped.
	 *
	 * @param string $marker Field marker.
	 * @return string
	 */
	private function payload( $marker ) {
		return $marker . '<img src=x onerror=alert(1)>';
	}

	/**
	 * The stored text is visible and is not an image tag with an error handler.
	 *
	 * @param string $html   Rendered fragment.
	 * @param string $marker Field marker.
	 */
	private function assert_field_is_not_executable( $html, $marker ) {
		$position = strpos( $html, $marker );
		$this->assertTrue( false !== $position, 'Rendered HTML omitted the stored text for ' . $marker . '.' );

		$window = substr( $html, $position, strlen( $marker ) + 80 );
		$this->assertSame(
			0,
			preg_match( '/<img\b[^>]*\bonerror\s*=/i', $window ),
			'Rendered HTML for ' . $marker . ' still contains an image tag with an error handler: ' . $window
		);
	}

	/**
	 * Render a logged-out request for a plugin template.
	 *
	 * @param string $url Request URL.
	 * @return string
	 */
	private function render_public_template( $url ) {
		wp_set_current_user( 0 );
		$this->go_to( $url );
		$template = wplpro_template_include( 'index.php' );
		$this->assertTrue( is_readable( $template ), 'Listing template was not selected: ' . $template );

		ob_start();
		include $template;
		return ob_get_clean();
	}

	/**
	 * An Author can publish a listing and does not have the capability that bypasses post KSES.
	 */
	public function test_author_can_publish_listing_without_unfiltered_html() {
		$author = get_userdata( $this->author_id );

		$this->assertTrue( user_can( $author, 'publish_posts' ) );
		$this->assertTrue( user_can( $author, 'edit_published_posts' ) );
		$this->assertFalse( user_can( $author, 'unfiltered_html' ) );
		$this->assertTrue( current_user_can( 'edit_post', $this->post_id ) );

		$listing = get_post( $this->post_id );
		$this->assertSame( 'listing', $listing->post_type );
		$this->assertSame( 'publish', $listing->post_status );
		$this->assertSame( $this->author_id, (int) $listing->post_author );
		$this->assertTrue( is_post_publicly_viewable( $this->post_id ) );

		$stored = get_post_meta( $this->post_id, '_listing_text', true );
		$this->assertTrue( false !== strpos( (string) $stored, 'ovl7text' ), 'Author save did not persist the overlay text.' );

		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->payload( 'post-body' ),
			)
		);
		$body = get_post( $this->post_id )->post_content;
		$this->assertSame(
			0,
			preg_match( '/<img\b[^>]*\bonerror\s*=/i', $body ),
			'Author post content retained an image error handler, so the meta fields are not a separate path.'
		);
	}

	/**
	 * The public archive prints overlay text, open house, state, and ZIP.
	 */
	public function test_public_archive_does_not_emit_listing_field_handlers() {
		$html = $this->render_public_template( home_url( '/?post_type=listing' ) );
		$this->assertTrue( false !== strpos( wplpro_template_include( 'index.php' ), 'archive-listing.php' ) );

		foreach ( array( 'ovl7text', 'oh7time', 'st7code', 'zp7code' ) as $marker ) {
			$this->assert_field_is_not_executable( $html, $marker );
		}
	}

	/**
	 * The public single listing prints the video embed and summary fields.
	 */
	public function test_public_single_listing_does_not_emit_video_or_summary_handlers() {
		$html = $this->render_public_template( get_permalink( $this->post_id ) );
		$this->assertTrue( false !== strpos( wplpro_template_include( 'index.php' ), 'single-listing.php' ) );

		foreach ( array( 'vid7embed', 'sum7home', 'sum7kitchen', 'sum7living', 'sum7master', 'sum7school' ) as $marker ) {
			$this->assert_field_is_not_executable( $html, $marker );
		}
	}

	/**
	 * The [listings] shortcode prints the same archive fields.
	 */
	public function test_listings_shortcode_does_not_emit_listing_field_handlers() {
		wp_set_current_user( 0 );
		$html = wplpro_shortcode(
			array(
				'id' => (string) $this->post_id,
			)
		);

		foreach ( array( 'ovl7text', 'oh7time', 'st7code', 'zp7code' ) as $marker ) {
			$this->assert_field_is_not_executable( $html, $marker );
		}
	}

	/**
	 * The featured listings widget prints the same archive fields.
	 */
	public function test_featured_listings_widget_does_not_emit_listing_field_handlers() {
		wp_set_current_user( 0 );
		$widget = new WP_Listings_Featured_Listings_Widget();

		ob_start();
		$widget->widget(
			array(
				'before_widget' => '<div class="widget">',
				'after_widget'  => '</div>',
				'before_title'  => '<h2>',
				'after_title'   => '</h2>',
				'name'          => 'Sidebar',
				'id'            => 'sidebar-1',
				'description'   => '',
				'class'         => '',
				'widget_id'     => 'wplpro_listings_showcase-1',
				'widget_name'   => 'Listings Showcase',
			),
			array(
				'title'          => 'Listings',
				'posts_per_page' => 5,
				'image_size'     => 'listings',
				'use_columns'    => 0,
				'number_columns' => 1,
				'posts_term'     => '',
			)
		);
		$html = ob_get_clean();

		foreach ( array( 'ovl7text', 'oh7time', 'st7code', 'zp7code' ) as $marker ) {
			$this->assert_field_is_not_executable( $html, $marker );
		}
	}

	/**
	 * [wp_listings_meta] prints the stored field for whatever key the shortcode names.
	 */
	public function test_listing_meta_shortcode_does_not_emit_field_handlers() {
		wp_set_current_user( 0 );
		global $post;
		$post = get_post( $this->post_id );
		setup_postdata( $post );

		$keys = array(
			'text'                 => 'ovl7text',
			'open_house'           => 'oh7time',
			'state'                => 'st7code',
			'zip'                  => 'zp7code',
			'video'                => 'vid7embed',
			'home_sum'             => 'sum7home',
			'kitchen_sum'          => 'sum7kitchen',
			'living_room'          => 'sum7living',
			'master_suite'         => 'sum7master',
			'school_neighborhood'  => 'sum7school',
		);

		foreach ( $keys as $key => $marker ) {
			$this->assert_field_is_not_executable( wplpro_meta_shortcode( array( 'key' => $key ) ), $marker );
		}

		wp_reset_postdata();
	}
}
