<?php
/**
 * Stored XSS through listing meta on public listing pages.
 *
 * These checks describe the safe behavior. They fail while an Author or
 * Contributor can store markup in listing fields and a public template, the
 * listings shortcode, or the showcase widget prints that markup unescaped.
 *
 * Requires a WordPress install with this plugin active.
 *
 *   WPLPRO_WP_ROOT=/path/to/wordpress php tests/listing-stored-xss-test.php
 *
 * Exit status 0 means every listing field covered here is safe on output.
 * Exit status 1 means at least one field still renders raw markup.
 * Exit status 2 means WordPress or the plugin could not be loaded.
 *
 * @package WP-Listings-Pro
 */

$wp_root = getenv( 'WPLPRO_WP_ROOT' );
if ( ! $wp_root ) {
	fwrite( STDERR, "Set WPLPRO_WP_ROOT to a WordPress directory with this plugin active.\n" );
	exit( 2 );
}

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

require rtrim( $wp_root, '/' ) . '/wp-load.php';

if ( ! post_type_exists( 'listing' ) || ! function_exists( 'wplpro_shortcode' ) || ! class_exists( 'WP_Listings_Featured_Listings_Widget' ) ) {
	fwrite( STDERR, "The listing post type is not registered. Activate WP Listings Pro in this WordPress install.\n" );
	exit( 2 );
}

update_option(
	'wplpro_plugin_settings',
	array(
		'wplpro_currency_symbol'       => '$',
		'wplpro_display_currency_code' => 0,
		'wplpro_archive_posts_num'     => 9,
		'wplpro_listings_slug'         => 'listings',
	)
);

$failures = array();

/**
 * Record a failed expectation.
 *
 * @param string $message Failure message.
 */
function wplpro_xss_fail( $message ) {
	global $failures;
	$failures[] = $message;
	fwrite( STDERR, "FAIL: {$message}\n" );
}

/**
 * True when rendered HTML still contains an executable form of the marker.
 *
 * @param string $html   Rendered fragment.
 * @param string $marker Marker embedded in the submitted payload.
 * @return bool
 */
function wplpro_xss_has_raw_markup( $html, $marker ) {
	$quoted = preg_quote( $marker, '/' );
	$patterns = array(
		'/<img\b[^>]*\sonerror\s*=\s*["\']?' . $quoted . '/i',
		'/<script\b[^>]*>\s*' . $quoted . '/i',
		'/<iframe\b[^>]*javascript:\s*' . $quoted . '/i',
	);
	foreach ( $patterns as $pattern ) {
		if ( preg_match( $pattern, $html ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The field must still be shown, and the marker must not be executable HTML.
 *
 * @param string $html   Rendered fragment.
 * @param string $label  Which surface failed.
 * @param string $kept   Plain text that must survive sanitization or escaping.
 * @param string $marker Marker embedded in the submitted payload.
 */
function wplpro_xss_expect_safe( $html, $label, $kept, $marker ) {
	if ( wplpro_xss_has_raw_markup( $html, $marker ) ) {
		wplpro_xss_fail( "{$label} prints the stored markup as HTML." );
	}
	if ( false === strpos( $html, $kept ) ) {
		wplpro_xss_fail( "{$label} dropped the stored field text ({$kept})." );
	}
}

/**
 * Save listing metabox fields the way the edit screen does.
 *
 * WordPress slash-escapes $_POST before metabox_save reads it.
 *
 * @param int   $post_id Post being saved.
 * @param int   $user_id User submitting the form.
 * @param array $fields  wp_listings field values, unslashed.
 */
function wplpro_xss_save_fields( $post_id, $user_id, array $fields ) {
	wp_set_current_user( $user_id );
	$_POST = array(
		'wp_listings_metabox_nonce' => wp_create_nonce( 'wp_listings_metabox_save' ),
		'wp_listings'               => $fields,
	);
	$_POST = wp_slash( $_POST );
	wp_update_post(
		array(
			'ID' => $post_id,
		)
	);
	unset( $_POST['wp_listings'], $_POST['wp_listings_metabox_nonce'] );
}

/**
 * Render the listing archive template against the main query.
 *
 * @return string
 */
function wplpro_xss_render_archive() {
	$GLOBALS['wp_query'] = new WP_Query(
		array(
			'post_type'      => 'listing',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
		)
	);
	ob_start();
	if ( ! function_exists( 'wplpro_archive_listing_loop' ) ) {
		include WPLPRO_DIR . '/templates/archive-listing.php';
	} else {
		wplpro_archive_listing_loop();
	}
	return ob_get_clean();
}

/**
 * Render one listing through the single listing template.
 *
 * @param int          $post_id Listing ID.
 * @param string|array $status  Statuses the query may return.
 * @return string
 */
function wplpro_xss_render_single( $post_id, $status ) {
	$GLOBALS['wp_query'] = new WP_Query(
		array(
			'p'              => $post_id,
			'post_type'      => 'listing',
			'post_status'    => $status,
			'posts_per_page' => 1,
		)
	);
	ob_start();
	if ( ! function_exists( 'wplpro_single_listing_post_content' ) ) {
		include WPLPRO_DIR . '/templates/single-listing.php';
	} elseif ( have_posts() ) {
		the_post();
		wplpro_single_listing_post_content();
	}
	return ob_get_clean();
}

/**
 * Render the listings showcase widget.
 *
 * @return string
 */
function wplpro_xss_render_widget() {
	$widget = new WP_Listings_Featured_Listings_Widget();
	ob_start();
	$widget->widget(
		array(
			'before_widget' => '<div class="widget">',
			'after_widget'  => '</div>',
			'before_title'  => '<h2>',
			'after_title'   => '</h2>',
			'name'          => '',
			'id'             => 'sidebar-1',
			'description'    => '',
			'class'          => '',
			'widget_id'      => 'wplpro_listings_showcase-1',
			'widget_name'    => 'WP Listings Pro - Listings Showcase',
		),
		array(
			'title'          => 'Showcase',
			'posts_per_page' => 10,
			'number_columns' => 3,
			'use_columns'    => false,
			'image_size'     => 'thumbnail',
			'posts_term'     => '',
		)
	);
	return ob_get_clean();
}

$marker = 'wplproxsstest';
$img    = '<img src=x onerror=' . $marker . '>';
$video  = '<script>' . $marker . '</script><iframe src=javascript:' . $marker . '></iframe>';

$author_id = wp_insert_user(
	array(
		'user_login' => 'listingauthor' . wp_rand( 1000, 9999 ),
		'user_pass'  => wp_generate_password( 24, true ),
		'user_email' => 'listingauthor' . wp_rand( 1000, 9999 ) . '@example.com',
		'role'       => 'author',
	)
);
$contributor_id = wp_insert_user(
	array(
		'user_login' => 'listingcontrib' . wp_rand( 1000, 9999 ),
		'user_pass'  => wp_generate_password( 24, true ),
		'user_email' => 'listingcontrib' . wp_rand( 1000, 9999 ) . '@example.com',
		'role'       => 'contributor',
	)
);
$subscriber_id = wp_insert_user(
	array(
		'user_login' => 'listingsub' . wp_rand( 1000, 9999 ),
		'user_pass'  => wp_generate_password( 24, true ),
		'user_email' => 'listingsub' . wp_rand( 1000, 9999 ) . '@example.com',
		'role'       => 'subscriber',
	)
);

if ( is_wp_error( $author_id ) || is_wp_error( $contributor_id ) || is_wp_error( $subscriber_id ) ) {
	fwrite( STDERR, "Could not create the Author, Contributor, and Subscriber users.\n" );
	exit( 2 );
}

wp_set_current_user( $author_id );
if ( current_user_can( 'unfiltered_html' ) || ! current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_posts' ) ) {
	fwrite( STDERR, "This WordPress Author role does not match the core Author capabilities.\n" );
	exit( 2 );
}

$author_post = wp_insert_post(
	array(
		'post_type'    => 'listing',
		'post_status'  => 'publish',
		'post_title'   => 'Author listing',
		'post_author'  => $author_id,
		'post_content' => $img . 'KeptContent',
	),
	true
);
if ( is_wp_error( $author_post ) ) {
	fwrite( STDERR, "Could not create the author listing.\n" );
	exit( 2 );
}

if ( ! current_user_can( 'edit_post', $author_post ) ) {
	fwrite( STDERR, "Author cannot edit their own listing, so the edit-screen path is not reachable here.\n" );
	exit( 2 );
}

$author_fields = array(
	'_listing_text'                 => $img . 'KeptText',
	'_listing_open_house'           => $img . 'KeptOpen',
	'_listing_state'                => $img . 'KeptState',
	'_listing_zip'                  => $img . 'KeptZip',
	'_listing_home_sum'             => $img . 'KeptHome',
	'_listing_kitchen_sum'          => $img . 'KeptKitchen',
	'_listing_living_room'          => $img . 'KeptLiving',
	'_listing_master_suite'         => $img . 'KeptMaster',
	'_listing_school_neighborhood'  => $img . 'KeptSchool',
	'_listing_video'                => $video . 'KeptVideo',
);
wplpro_xss_save_fields( $author_post, $author_id, $author_fields );

$other_post = wp_insert_post(
	array(
		'post_type'   => 'listing',
		'post_status' => 'publish',
		'post_title'  => 'Someone elses listing',
		'post_author' => 1,
	),
	true
);
wplpro_xss_save_fields(
	$other_post,
	$author_id,
	array(
		'_listing_text' => $img . 'KeptStolen',
	)
);
$stolen = get_post_meta( $other_post, '_listing_text', true );
if ( false !== strpos( (string) $stolen, 'KeptStolen' ) ) {
	wplpro_xss_fail( 'Author wrote listing text onto a listing they are not allowed to edit.' );
}

wp_set_current_user( $subscriber_id );
$before_subscriber = get_post_meta( $author_post, '_listing_text', true );
wplpro_xss_save_fields(
	$author_post,
	$subscriber_id,
	array(
		'_listing_text' => $img . 'KeptHijack',
	)
);
$after_subscriber = get_post_meta( $author_post, '_listing_text', true );
if ( $after_subscriber !== $before_subscriber || false !== strpos( (string) $after_subscriber, 'KeptHijack' ) ) {
	wplpro_xss_fail( 'Subscriber changed listing text without edit permission.' );
}

wp_set_current_user( 0 );
$content_html = apply_filters( 'the_content', get_post_field( 'post_content', $author_post ) );
if ( wplpro_xss_has_raw_markup( $content_html, $marker ) ) {
	wplpro_xss_fail( 'Author post content itself still contains executable markup, so this is not a meta-only bypass.' );
}

$archive_html = wplpro_xss_render_archive();
wplpro_xss_expect_safe( $archive_html, 'Listing archive overlay text', 'KeptText', $marker );
wplpro_xss_expect_safe( $archive_html, 'Listing archive open house', 'KeptOpen', $marker );
wplpro_xss_expect_safe( $archive_html, 'Listing archive state', 'KeptState', $marker );
wplpro_xss_expect_safe( $archive_html, 'Listing archive postal code', 'KeptZip', $marker );

$widget_html = wplpro_xss_render_widget();
wplpro_xss_expect_safe( $widget_html, 'Showcase widget overlay text', 'KeptText', $marker );
wplpro_xss_expect_safe( $widget_html, 'Showcase widget open house', 'KeptOpen', $marker );
wplpro_xss_expect_safe( $widget_html, 'Showcase widget state', 'KeptState', $marker );
wplpro_xss_expect_safe( $widget_html, 'Showcase widget postal code', 'KeptZip', $marker );

$shortcode_html = wplpro_shortcode(
	array(
		'id' => (string) $author_post,
	),
	null
);
wplpro_xss_expect_safe( $shortcode_html, 'Listings shortcode overlay text', 'KeptText', $marker );
wplpro_xss_expect_safe( $shortcode_html, 'Listings shortcode open house', 'KeptOpen', $marker );
wplpro_xss_expect_safe( $shortcode_html, 'Listings shortcode state', 'KeptState', $marker );
wplpro_xss_expect_safe( $shortcode_html, 'Listings shortcode postal code', 'KeptZip', $marker );

$GLOBALS['post'] = get_post( $author_post );
setup_postdata( $GLOBALS['post'] );
$meta_html = '';
foreach ( array( 'text', 'open_house', 'state', 'zip', 'home_sum', 'kitchen_sum', 'living_room', 'master_suite', 'school_neighborhood', 'video' ) as $meta_key ) {
	$meta_html .= wplpro_meta_shortcode(
		array(
			'key' => $meta_key,
		)
	);
}
wplpro_xss_expect_safe( $meta_html, 'Listing meta shortcode', 'KeptText', $marker );
wplpro_xss_expect_safe( $meta_html, 'Listing meta shortcode video', 'KeptVideo', $marker );
wp_reset_postdata();

$single_html = wplpro_xss_render_single( $author_post, 'publish' );
wplpro_xss_expect_safe( $single_html, 'Single listing home summary', 'KeptHome', $marker );
wplpro_xss_expect_safe( $single_html, 'Single listing kitchen summary', 'KeptKitchen', $marker );
wplpro_xss_expect_safe( $single_html, 'Single listing living room', 'KeptLiving', $marker );
wplpro_xss_expect_safe( $single_html, 'Single listing master suite', 'KeptMaster', $marker );
wplpro_xss_expect_safe( $single_html, 'Single listing schools and neighborhood', 'KeptSchool', $marker );
wplpro_xss_expect_safe( $single_html, 'Single listing video', 'KeptVideo', $marker );

wp_set_current_user( $contributor_id );
if ( current_user_can( 'publish_posts' ) || ! current_user_can( 'edit_posts' ) ) {
	fwrite( STDERR, "This WordPress Contributor role does not match the core Contributor capabilities.\n" );
	exit( 2 );
}

$draft_marker = 'wplproxsstestdraft';
$draft_post   = wp_insert_post(
	array(
		'post_type'   => 'listing',
		'post_status' => 'draft',
		'post_title'  => 'Contributor draft',
		'post_author' => $contributor_id,
	),
	true
);
if ( is_wp_error( $draft_post ) || ! current_user_can( 'edit_post', $draft_post ) ) {
	fwrite( STDERR, "Contributor cannot edit their draft listing.\n" );
	exit( 2 );
}

wplpro_xss_save_fields(
	$draft_post,
	$contributor_id,
	array(
		'_listing_home_sum' => '<script>' . $draft_marker . '</script>KeptDraftHome',
		'_listing_video'    => '<iframe src=javascript:' . $draft_marker . '></iframe>KeptDraftVideo',
	)
);

wp_set_current_user( 0 );
$public_draft = wplpro_xss_render_archive();
if ( false !== strpos( $public_draft, $draft_marker ) ) {
	wplpro_xss_fail( 'A logged-out visitor received the contributor draft.' );
}

wp_set_current_user( 1 );
if ( ! current_user_can( 'edit_post', $draft_post ) ) {
	fwrite( STDERR, "Administrator cannot preview the contributor draft.\n" );
	exit( 2 );
}
$preview_html = wplpro_xss_render_single( $draft_post, array( 'draft', 'publish' ) );
wplpro_xss_expect_safe( $preview_html, 'Administrator preview of contributor home summary', 'KeptDraftHome', $draft_marker );
wplpro_xss_expect_safe( $preview_html, 'Administrator preview of contributor video', 'KeptDraftVideo', $draft_marker );

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " expectation(s) failed.\n" );
	exit( 1 );
}

echo "All listing stored-XSS expectations passed.\n";
exit( 0 );
