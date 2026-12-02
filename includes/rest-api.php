<?php
/**
 * REST API for retirement calculator.
 *
 * @package retirement-calc
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// TODO Just use Delete method on /listings.
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wp-listings-pro/v1',
			'delete-listing/',
			array(
				'methods'             => 'POST',
				'callback'            => 'wplpro_rest_delete_listing',
				'permission_callback' => 'wplpro_rest_delete_listing_permission_check',
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => 'wplpro_rest_validate_id',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
);

// TODO Just use Put/Post method on /listings.
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wp-listings-pro/v1',
			'import-listings/',
			array(
				'methods'             => 'GET',
				'callback'            => 'wplpro_rest_import_listings',
				'permission_callback' => 'wplpro_rest_permission_check',
			)
		);
	}
);

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'wp-listings-pro/v1',
			'sync-all/',
			array(
				'methods'             => 'GET',
				'callback'            => 'wplpro_sync_listings_and_agents',
				'permission_callback' => 'wplpro_rest_permission_check',
			)
		);
	}
);

/**
 * REST api call, returns formatted html block
 *
 * @param  array $data  array block of data.
 * @return string       Formatted HTML block
 */
function wplpro_rest_delete_listing( $data ) {
	$authorized_id = wplpro_rest_authorized_listing( $data );

	if ( ! $authorized_id || absint( $data['id'] ) !== $authorized_id ) {
		return new WP_Error( 'wplpro_cannot_delete', __( 'Sorry, you are not allowed to delete this post.', 'wp-listings-pro' ), array( 'status' => rest_authorization_required_code() ) );
	}

	return rest_ensure_response( wp_listings_idx_listing_delete( $authorized_id ) );
}

/**
 * Validate that a REST id parameter is a positive integer.
 *
 * @param mixed $value Parameter value.
 * @return bool
 */
function wplpro_rest_validate_id( $value ) {
	return is_numeric( $value ) && absint( $value ) > 0;
}

/**
 * Store or take the listing ID authorized for a delete-listing request.
 *
 * The permission callback records the ID it authorized; the route callback
 * takes it and refuses if the request now names a different post.
 *
 * @param WP_REST_Request $request    Request.
 * @param int|null        $listing_id ID to record, or null to take the recorded ID.
 * @return int Recorded ID, or 0 if none.
 */
function wplpro_rest_authorized_listing( $request, $listing_id = null ) {
	static $authorized = null;
	if ( null === $authorized ) {
		$authorized = new SplObjectStorage();
	}

	if ( null !== $listing_id ) {
		$authorized[ $request ] = (int) $listing_id;
		return (int) $listing_id;
	}

	if ( ! $authorized->contains( $request ) ) {
		return 0;
	}

	$recorded = $authorized[ $request ];
	$authorized->detach( $request );
	return $recorded;
}

/**
 * Permission check for deleting a listing: the id must be a listing the user may delete.
 *
 * @param WP_REST_Request $request Request.
 * @return true|WP_Error
 */
function wplpro_rest_delete_listing_permission_check( $request ) {
	$listing = wplpro_get_deletable_post( $request['id'], 'listing' );
	if ( is_wp_error( $listing ) ) {
		return $listing;
	}

	wplpro_rest_authorized_listing( $request, $listing->ID );
	return true;
}

/**
 * REST api call, returns formatted html block
 *
 * @param  array $data  array block of data.
 * @return string       Formatted HTML block
 */
function wplpro_rest_import_listings( $data ) {
	return rest_ensure_response( WPLPROIdxListing::wp_listings_idx_create_post( explode( ',', $data['mlses'] ) ) );
}

/**
 * Sync Listings and Agents.
 *
 * @access public
 * @param mixed $data Data.
 * @return Rest Response.
 */
function wplpro_sync_listings_and_agents( $data ) {
	wplpro_clear_transient_cache();
	WPLPROAgentsImport::WPLPROAgents_update_post();
	WPLPROIdxListing::wp_listings_update_post();

	// Can take an unreasonable amount of time to get here, should force it to use WP Background Processing.
	return rest_ensure_response( 'success' );
}

/**
 * wplpro_rest_permission_check function.
 *
 * @access public
 * @return void
 */
function wplpro_rest_permission_check() {
	return current_user_can( 'edit_posts' );
}
