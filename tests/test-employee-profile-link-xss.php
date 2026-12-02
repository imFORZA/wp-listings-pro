<?php
/**
 * Stored XSS through employee website and social profile links.
 *
 * These tests exercise the author edit form save path and the public
 * renderers. They fail while website and social values are printed inside
 * href attributes without URL escaping, and pass once those values cannot
 * break out of the attribute or use a non-http(s) scheme.
 *
 * @package Wp_Listings_Pro
 */

/**
 * Profile link escaping for employee website and social fields.
 */
class EmployeeProfileLinkXssTest extends WP_UnitTestCase {

	/**
	 * Website and social meta keys rendered in href attributes.
	 *
	 * @var string[]
	 */
	private $link_meta_keys = array(
		'_employee_website',
		'_employee_facebook',
		'_employee_twitter',
		'_employee_linkedin',
		'_employee_googleplus',
		'_employee_pinterest',
		'_employee_youtube',
		'_employee_instagram',
	);

	/**
	 * Attribute-breakout value. No angle brackets, so sanitize_text_field keeps it.
	 *
	 * @var string
	 */
	private $breakout = '" autofocus onfocus="alert(1)" x="';

	/**
	 * Script URL. sanitize_text_field keeps the scheme and the colon.
	 *
	 * @var string
	 */
	private $script_url = 'javascript:alert(1)';

	/**
	 * Ensure the employee post type is registered before each test.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! post_type_exists( 'employee' ) ) {
			global $_wplpro_agents;
			$_wplpro_agents->create_post_type();
		}
	}

	/**
	 * Clear the simulated edit-form request.
	 */
	public function tear_down() {
		$_POST    = array();
		$_GET     = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * An author can publish an employee, and a visitor then receives safe profile links.
	 *
	 * Covers every website and social href written by metabox_save() and printed by
	 * wplpro_employee_details(), wplpro_employee_social(), the single employee
	 * template, and the employee_profiles shortcode.
	 */
	public function test_author_submitted_profile_links_are_safe_for_visitors() {
		$author_id = $this->factory->user->create(
			array(
				'role' => 'author',
			)
		);
		$this->assertTrue( user_can( $author_id, 'publish_posts' ) );
		$this->assertFalse( user_can( $author_id, 'unfiltered_html' ) );

		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'employee',
				'post_status' => 'publish',
				'post_author' => $author_id,
				'post_title'  => 'Public Agent',
			)
		);
		$this->assertTrue( user_can( $author_id, 'edit_post', $post_id ) );

		$submitted = array(
			'_employee_website'    => $this->breakout,
			'_employee_facebook'   => $this->script_url,
			'_employee_twitter'    => $this->breakout,
			'_employee_linkedin'   => $this->script_url,
			'_employee_googleplus' => $this->breakout,
			'_employee_pinterest'  => $this->script_url,
			'_employee_youtube'    => $this->breakout,
			'_employee_instagram'  => $this->script_url,
		);
		$this->save_employee_fields_as( $author_id, $post_id, $submitted );

		wp_set_current_user( 0 );

		$fragments = $this->rendered_profile_fragments( $post_id );
		$outputs   = array(
			'wplpro_employee_details' => $fragments['details'],
			'wplpro_employee_social'  => $fragments['social'],
		);

		$template_html                    = $this->rendered_single_employee_template( $post_id );
		$outputs['single-employee.php']   = $template_html;
		$shortcode_html                   = wplpro_profile_shortcode(
			array(
				'id' => (string) $post_id,
			)
		);
		$outputs['employee_profiles']     = $shortcode_html;

		$this->assertStringContainsString( $fragments['details'], $template_html );
		$this->assertStringContainsString( $fragments['social'], $template_html );
		$this->assertStringContainsString( $fragments['details'], $shortcode_html );
		$this->assertStringContainsString( $fragments['social'], $shortcode_html );

		$problems = array();
		foreach ( $outputs as $label => $html ) {
			$problems = array_merge( $problems, $this->profile_markup_problems( $html, $label ) );
		}
		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	/**
	 * A normal https website and social URL still round-trips onto the public profile.
	 */
	public function test_author_submitted_https_profile_links_are_preserved() {
		$author_id = $this->factory->user->create(
			array(
				'role' => 'author',
			)
		);
		$post_id   = $this->factory->post->create(
			array(
				'post_type'   => 'employee',
				'post_status' => 'publish',
				'post_author' => $author_id,
				'post_title'  => 'Listed Agent',
			)
		);

		$website = 'https://example.com/agent';
		$social  = 'https://example.com/social';
		$fields  = array();
		foreach ( $this->link_meta_keys as $key ) {
			$fields[ $key ] = ( '_employee_website' === $key ) ? $website : $social;
		}
		$this->save_employee_fields_as( $author_id, $post_id, $fields );

		wp_set_current_user( 0 );
		$fragments = $this->rendered_profile_fragments( $post_id );

		$this->assertStringContainsString( 'href="' . $website . '"', $fragments['details'] );
		foreach ( array( 'facebook', 'twitter', 'linkedin', 'google-plus', 'pinterest', 'youtube', 'instagram' ) as $network ) {
			$this->assertStringContainsString( 'href="' . $social . '"', $fragments['social'] );
			$this->assertStringContainsString( $network, $fragments['social'] );
		}
		$this->assert_profile_markup_is_safe( $fragments['details'] );
		$this->assert_profile_markup_is_safe( $fragments['social'] );
	}

	/**
	 * IDX import writes the website into the same public href with no URL sanitizing.
	 *
	 * The photo URL is null and image updates are off, so this does not fetch a file.
	 */
	public function test_idx_imported_website_is_safe_on_the_public_profile() {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'employee',
				'post_status' => 'publish',
				'post_title'  => 'Imported Agent',
			)
		);

		WPLPROAgentsImport::WPLPROAgents_idx_insert_post_meta(
			$post_id,
			array(
				'agentTitle'    => 'Broker',
				'agentURL'      => $this->breakout,
				'agentPhotoURL' => null,
			),
			true,
			false
		);

		wp_set_current_user( 0 );
		$fragments = $this->rendered_profile_fragments( $post_id );
		$this->assertSame( array(), $this->profile_markup_problems( $fragments['details'], 'idx website' ) );
	}

	/**
	 * Post the employee edit form the way wp-admin does, including magic quotes.
	 *
	 * @param int                  $user_id Author saving the employee.
	 * @param int                  $post_id Employee post ID.
	 * @param array<string,string> $fields  WPLPROAgents meta values.
	 */
	private function save_employee_fields_as( $user_id, $post_id, $fields ) {
		wp_set_current_user( $user_id );
		$_POST = array(
			'WPLPROAgents_metabox_nonce' => wp_create_nonce( 'WPLPROAgents_metabox_save' ),
			'WPLPROAgents'               => $fields,
		);
		$_GET     = array();
		$_REQUEST = array();
		wp_magic_quotes();

		$result = wp_update_post(
			array(
				'ID' => $post_id,
			),
			true
		);
		$this->assertNotWPError( $result );
	}

	/**
	 * Render the two profile HTML builders against the employee post.
	 *
	 * @param int $post_id Employee post ID.
	 * @return array{details:string,social:string}
	 */
	private function rendered_profile_fragments( $post_id ) {
		global $post;
		$post = get_post( $post_id );
		setup_postdata( $post );

		return array(
			'details' => wplpro_employee_details(),
			'social'  => wplpro_employee_social(),
		);
	}

	/**
	 * Render the public single-employee template for a visitor.
	 *
	 * @param int $post_id Employee post ID.
	 * @return string Template HTML.
	 */
	private function rendered_single_employee_template( $post_id ) {
		$this->go_to( get_permalink( $post_id ) );
		$this->assertTrue( is_singular( 'employee' ) );

		$template = apply_filters( 'template_include', get_stylesheet_directory() . '/index.php' );
		$this->assertStringEndsWith( 'templates/single-employee.php', wp_normalize_path( $template ) );

		ob_start();
		include $template;
		return ob_get_clean();
	}

	/**
	 * Describe event-handler attributes and disallowed link schemes.
	 *
	 * mailto is allowed because the email field is a separate renderer.
	 *
	 * @param string $html  Markup from a profile renderer.
	 * @param string $label Renderer name used in failure messages.
	 * @return string[] Problems found. Empty when the markup is safe.
	 */
	private function profile_markup_problems( $html, $label ) {
		$problems = array();
		if ( ! is_string( $html ) ) {
			return array( $label . ' did not return a string' );
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$elements = $dom->getElementsByTagName( '*' );
		foreach ( $elements as $element ) {
			if ( ! $element->hasAttributes() ) {
				continue;
			}
			foreach ( iterator_to_array( $element->attributes ) as $attribute ) {
				if ( preg_match( '/^on/i', $attribute->name ) ) {
					$problems[] = 'Event handler ' . $attribute->name . ' was rendered by ' . $label;
				}
			}
		}

		$links = $dom->getElementsByTagName( 'a' );
		foreach ( $links as $link ) {
			$href = $link->getAttribute( 'href' );
			if ( '' === $href ) {
				continue;
			}
			$scheme = wp_parse_url( $href, PHP_URL_SCHEME );
			if ( null === $scheme || false === $scheme ) {
				continue;
			}
			if ( ! in_array( strtolower( (string) $scheme ), array( 'http', 'https', 'mailto' ), true ) ) {
				$problems[] = 'Profile link used scheme ' . $scheme . ' from ' . $label . ' href ' . $href;
			}
		}

		return $problems;
	}

	/**
	 * Fail when markup contains an event-handler attribute or a non-http(s) link.
	 *
	 * @param string $html  Markup from a profile renderer.
	 * @param string $label Renderer name used in failure messages.
	 */
	private function assert_profile_markup_is_safe( $html, $label = 'profile' ) {
		$this->assertSame( array(), $this->profile_markup_problems( $html, $label ) );
	}
}
