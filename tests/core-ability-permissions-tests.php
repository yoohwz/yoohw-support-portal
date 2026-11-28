<?php
/** Run with wp eval-file on a disposable WordPress install, in each storage mode. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Core ability permission tests require a Local test installation.' );
}

require_once ABSPATH . 'wp-admin/includes/user.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$capability = YoOhw_Support_Capabilities::VIEW_ALL_TOPICS;
$guard = [ YoOhw_Support_REST_Security::class, 'protect_core_abilities' ];
$assert( false !== has_filter( 'wp_ability_permission_result', $guard ), 'Core ability guard is active.' );
$denial = new WP_Error( 'fixture_denial' );
$users = [];
$post_id = 0;
$old_user = get_current_user_id();
try {
	foreach ( [ 'owner', 'other', 'staff' ] as $viewer ) {
		$login = 'ysp-ability-' . $viewer . '-' . wp_generate_password( 12, false, false );
		$id = wp_insert_user( [ 'user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		$assert( is_int( $id ), 'Create synthetic viewer.' );
		$users[ $viewer ] = $id;
	}
	( new WP_User( $users['staff'] ) )->add_cap( $capability );
	$post_id = wp_insert_post( [ 'post_title' => 'Synthetic permission fixture', 'post_author' => $users['owner'], 'post_status' => 'publish' ] );
	$assert( $post_id > 0, 'Create synthetic native topic.' );
	$post = get_post( $post_id );
	$isolated = YoOhw_Support_Settings::uses_isolated_storage();
	foreach ( [ 'guest' => 0 ] + $users as $viewer => $id ) {
		wp_set_current_user( $id );
		$allowed = 'staff' === $viewer;
		$can_view_topic = $isolated
			? YoOhw_Support_Controller::current_user_can_view_isolated_topic( [ 'author_id' => $users['owner'] ] )
			: YoOhw_Support_Controller::current_user_can_view_topic( $post );
		$assert( ( $allowed || 'owner' === $viewer ) === $can_view_topic, "Portal ownership rules for $viewer." );
		$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
		$request->set_query_params( [ 'per_page' => 1 ] );
		$status = rest_do_request( $request )->get_status();
		$assert( $allowed ? 200 === $status : in_array( $status, [ 401, 403 ], true ), "Existing Core REST authorization for $viewer ($status)." );
		foreach ( [ 'core/content-query', 'core/users-query' ] as $ability_name ) {
			$assert( $allowed === $guard( true, $ability_name ), "$viewer must obey the support capability." );
			$assert( $denial === $guard( $denial, $ability_name ) && false === $guard( false, $ability_name ), 'Preserve Core denials.' );
			$ability = wp_get_ability( $ability_name );
			if ( ! $ability ) {
				$assert( version_compare( get_bloginfo( 'version' ), '7.2-beta1', '<' ), 'Expected Core ability registration.' );
				continue;
			}
			// Validate authorization on the patched installation with a benign, bounded query.
			$input = [ 'pagination' => [ 'per_page' => 1 ] ];
			if ( 'core/content-query' === $ability_name ) {
				$input['where'] = [ 'type' => 'page' ];
			}
			$assert( $allowed === $ability->check_permissions( $input ), "Core permission check for $viewer." );
			$result = $ability->execute( $input );
			$assert( $allowed ? is_array( $result ) : is_wp_error( $result ) && 'ability_invalid_permissions' === $result->get_error_code(), "Core execution authorization for $viewer." );

			$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/' . $ability_name . '/run' );
			$request->set_query_params( [ 'input' => $input ] );
			$status = rest_do_request( $request )->get_status();
			$assert( $allowed ? 200 === $status : in_array( $status, [ 401, 403 ], true ), "REST ability authorization for $viewer ($status)." );
		}
		$assert( true === $guard( true, 'core/settings-get' ), 'Leave unrelated ability permissions unchanged.' );
	}
	echo 'core-ability-permissions-ok: ' . get_bloginfo( 'version' ) . ' / ' . YoOhw_Support_Settings::storage_mode() . PHP_EOL;
} finally {
	wp_set_current_user( $old_user );
	if ( $post_id ) {
		wp_delete_post( $post_id, true );
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
}
