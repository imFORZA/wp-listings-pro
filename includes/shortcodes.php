<?php
/**
 * Support Shortcodes
 *
 * @package WP-Listings-Pro
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds shortcode to display listings
 * Adds shortcode to display post meta
 */
add_shortcode( 'listings', 'wplpro_shortcode' );

/**
 * WPL Pro Shortcode.
 *
 * @access public
 * @param mixed $atts ATTS.
 * @param mixed $content (default: null) Content.
 * @return Shortcode.
 */
function wplpro_shortcode( $atts, $content = null ) {

	$obj        = shortcode_atts(
		array(
			'id'       => '',
			'taxonomy' => '',
			'term'     => '',
			'limit'    => '',
			'columns'  => '',
		),
		$atts
	);
	$identifier = $obj['id'];
	$taxonomy   = $obj['taxonomy'];
	$term       = $obj['term'];
	$limit      = $obj['limit'];
	$columns    = $obj['columns'];

	 // If limit is empty set to all.
	if ( ! $limit ) {
		$limit = -1;
	}

	// If columns is empty set to 0.
	if ( ! $columns ) {
		$columns = 0;
	}

	// Query args based on parameters.
	$query_args = array(
		'post_type'      => 'listing',
		'posts_per_page' => $limit,
	);

	if ( $identifier ) {
		$query_args = array(
			'post_type' => 'listing',
			'post__in'  => explode( ',', $identifier ),
		);
	}

	if ( $term && $taxonomy ) {
		$query_args = array(
			'post_type'      => 'listing',
			'posts_per_page' => $limit,
			'tax_query'      => array(
				array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $term,
				),
			),
		);
	}

	// Start Loop.
	global $post;

	$listings_array = get_posts( $query_args );

	$count = 0;

	$output = '<div class="wplpro wplpro-shortcode">';

	foreach ( $listings_array as $post ) :
		setup_postdata( $post );

		$count = ( $count === $columns ) ? 1 : $count + 1;

		$first_class = ( 1 === $count ) ? 'first' : '';

		$output .= '<div class="listing-wrap ' . esc_attr( get_column_class( $columns ) . ' ' . $first_class ) . '"><div class="listing-widget-thumb"><a href="' . esc_url( get_permalink() ) . '" class="listing-image-link">' . get_the_post_thumbnail( $post->ID, 'listings' ) . '</a>';

		if ( '' !== wplpro_get_status() ) {
			$output .= '<span class="listing-status ' . esc_attr( strtolower( str_replace( ' ', '-', wplpro_get_status() ) ) ) . '">' . esc_html( wplpro_get_status() ) . '</span>';
		}

		$output .= '<div class="listing-thumb-meta">';

		if ( '' !== get_post_meta( $post->ID, '_listing_text', true ) ) {
			$output .= '<span class="listing-text">' . esc_html( get_post_meta( $post->ID, '_listing_text', true ) ) . '</span>';
		} elseif ( '' !== wplpro_get_property_types() ) {
			$output .= '<span class="listing-property-type">' . esc_html( wplpro_get_property_types() ) . '</span>';
		}

		if ( '' !== get_post_meta( $post->ID, '_listing_price', true ) ) {
			$output .= '<span class="listing-price">' . esc_html( get_post_meta( $post->ID, '_listing_price', true ) ) . '</span>';
		}

		$output .= '</div><!-- .listing-thumb-meta --></div><!-- .listing-widget-thumb -->';

		if ( '' !== get_post_meta( $post->ID, '_listing_open_house', true ) ) {
			$output .= '<span class="listing-open-house">' . esc_html__( 'Open House', 'wp-listings-pro' ) . ': ' . esc_html( get_post_meta( $post->ID, '_listing_open_house', true ) ) . '</span>';
		}

		$output .= '<div class="listing-widget-details"><h3 class="listing-title"><a href="' . esc_url( get_permalink() ) . '">' . get_the_title() . '</a></h3>';
		$output .= '<p class="listing-address"><span class="listing-address">' . esc_html( wplpro_get_address() ) . '</span><br />';
		$output .= '<span class="listing-city-state-zip">' . esc_html( wplpro_get_city() ) . ', ' . esc_html( wplpro_get_state() ) . ' ' . esc_html( get_post_meta( $post->ID, '_listing_zip', true ) ) . '</span></p>';

		if ( '' !== get_post_meta( $post->ID, '_listing_bedrooms', true ) || '' !== get_post_meta( $post->ID, '_listing_bathrooms', true ) || '' !== get_post_meta( $post->ID, '_listing_sqft', true ) ) {
			$output .= '<ul class="listing-beds-baths-sqft"><li class="beds">' . esc_html( get_post_meta( $post->ID, '_listing_bedrooms', true ) ) . '<span>' . esc_html__( 'Beds', 'wp-listings-pro' ) . '</span></li> <li class="baths">' . esc_html( get_post_meta( $post->ID, '_listing_bathrooms', true ) ) . '<span>' . esc_html__( 'Baths', 'wp-listings-pro' ) . '</span></li> <li class="sqft">' . esc_html( get_post_meta( $post->ID, '_listing_sqft', true ) ) . '<span>' . esc_html__( 'Square Feet', 'wp-listings-pro' ) . '</span></li></ul>';
		}

		$output .= '</div><!-- .listing-widget-details --></div><!-- .listing-wrap -->';

	endforeach;

	$output .= '</div><!-- .wp-listings-shortcode -->';

	wp_reset_postdata();

	return $output;

}

add_shortcode( 'wp_listings_meta', 'wplpro_meta_shortcode' );

/**
 * Listing field suffixes (the part after "_listing_") the meta shortcode may print.
 *
 * @return array
 */
function wplpro_meta_shortcode_keys() {
	global $_wp_listings;

	$meta_keys = array(
		'_listing_text',
		'_listing_price_alt',
		'_listing_postal_city',
		'_listing_zip_plus_4',
		'_listing_virtualtour',
		'_listing_featured_on',
		'_listing_home_sum',
		'_listing_kitchen_sum',
		'_listing_living_room',
		'_listing_master_suite',
		'_listing_school_neighborhood',
		'_listing_disclaimer',
		'_listing_courtesy',
	);

	if ( $_wp_listings instanceof WP_Listings ) {
		foreach ( array( $_wp_listings->property_details, $_wp_listings->extended_property_details ) as $detail_group ) {
			foreach ( (array) $detail_group as $column ) {
				$meta_keys = array_merge( $meta_keys, array_values( (array) $column ) );
			}
		}
	}

	$keys = array();
	foreach ( $meta_keys as $meta_key ) {
		if ( is_string( $meta_key ) && 0 === strpos( $meta_key, '_listing_' ) ) {
			$keys[] = substr( $meta_key, strlen( '_listing_' ) );
		}
	}

	/**
	 * Filters the listing field suffixes accepted by the wp_listings_meta shortcode key attribute.
	 *
	 * @param array $keys Field suffixes, such as "city" for the _listing_city meta key.
	 */
	return (array) apply_filters( 'wp_listings_meta_shortcode_keys', array_unique( $keys ) );
}

/**
 * Returns meta data for listings
 *
 * @param  array $atts meta key.
 * @return string meta value wrapped in span.
 */
function wplpro_meta_shortcode( $atts ) {
	$key = shortcode_atts(
		array(
			'key' => '',
		),
		$atts,
		'wp_listings_meta'
	)['key'];

	if ( ! is_string( $key ) || '' === $key || ! in_array( $key, wplpro_meta_shortcode_keys(), true ) ) {
		return '';
	}

	$value = get_post_meta( get_the_ID(), '_listing_' . $key, true );
	if ( ! is_scalar( $value ) ) {
		return '';
	}

	return '<span class="' . esc_attr( $key ) . '">' . esc_html( $value ) . '</span>';
}


/**
 * Adds shortcode to display agent profiles.
 */
add_shortcode( 'employee_profiles', 'wplpro_profile_shortcode' );

/**
 * Profile Shortcode.
 *
 * @access public
 * @param mixed $atts ATTS.
 * @param mixed $content (default: null) Content.
 * @return Profile Shortcode.
 */
function wplpro_profile_shortcode( $atts, $content = null ) {

	$obj     = shortcode_atts(
		array(
			'id'      => '',
			'orderby' => 'menu_order',
			'order'   => 'ASC',
		),
		$atts
	);
	$id      = $obj['id'];
	$orderby = $obj['orderby'];
	$order   = $obj['order'];

	if ( '' === $id ) {
		$query_args = array(
			'post_type'      => 'employee',
			'posts_per_page' => -1,
			'orderby'        => $orderby,
			'order'          => $order,

		);
	} else {
		$query_args = array(
			'post_type'      => 'employee',
			'post__in'       => explode( ',', $id ),
			'posts_per_page' => -1,
			'orderby'        => $orderby,
			'order'          => $order,

		);
	}

	global $post;

	$profiles_array = get_posts( $query_args );

	$output = '';

	foreach ( $profiles_array as $post ) :
		setup_postdata( $post );

		$output .= '<div class="shortcode-agent-wrap">';
		$output .= '<a href="' . get_permalink() . '">' . get_the_post_thumbnail( $post->ID, 'employee-thumbnail' ) . '</a>';
		$output .= '<div class="shortcode-agent-details"><a class="fn" href="' . get_permalink() . '">' . get_the_title() . '</a>';
		$output .= wplpro_employee_details();
		if ( function_exists( '_p2p_init' ) && function_exists( 'agentpress_listings_init' ) || function_exists( '_p2p_init' ) && function_exists( 'wplpro_init' ) ) {
			$has_listings = wplpro_has_listings( $post->ID );
			if ( ! empty( $has_listings ) ) {
				echo '<p><a class="agent-listings-link" href="' . esc_url( get_permalink() ) . '#agent-listings">View My Listings</a></p>';
			}
		}

		$output .= '</div>';
		$output .= wplpro_employee_social();

		$output .= '</div><!-- .shortcode-agent-wrap -->';

	endforeach;
	wp_reset_postdata();

	return $output;

}
