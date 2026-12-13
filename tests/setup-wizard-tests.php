<?php
/** Run with the candidate active on a disposable Local WordPress install. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() ) {
	throw new RuntimeException( 'Use disposable Local WordPress without a persistent object cache.' );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';

global $wpdb;
foreach ( [ $wpdb->posts, $wpdb->postmeta, $wpdb->options ] as $table ) {
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	if ( 'InnoDB' !== $engine ) {
		throw new RuntimeException( 'The setup fixtures require transactional tables.' );
	}
}

$checks = 0;
$assert = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$settings = YoOhw_Support_Settings::get();
$mode = '0';
$status = YoOhw_Support_Setup_Wizard::STATUS_PENDING;
add_filter( 'pre_option_' . YoOhw_Support_Settings::OPTION_NAME, static function () use ( &$mode, $settings ): array {
	return array_merge( $settings, [ 'dedicated_portal_mode' => $mode ] );
} );
add_filter( 'pre_option_' . YoOhw_Support_Setup_Wizard::STATUS_OPTION, static function () use ( &$status ): string {
	return $status;
} );
$admin = (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0];
wp_set_current_user( $admin );

$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Start fixture transaction.' );
try {
	$native = YoOhw_Support_Settings::STORAGE_WORDPRESS;
	$isolated = YoOhw_Support_Settings::STORAGE_ISOLATED;
	$assert( ! YoOhw_Support_Settings::dedicated_portal_mode_enabled(), 'Pending setup leaves the portal off.' );
	foreach ( [ [], [ 'dedicated_portal_mode' => $native ], [ 'dedicated_portal_mode' => $isolated ] ] as $input ) {
		$clean = YoOhw_Support_Settings::sanitize( $input + [ '_tab' => 'general' ] );
		$assert( '0' === $clean['dedicated_portal_mode'], 'A direct General save cannot activate setup.' );
	}
	$status = YoOhw_Support_Setup_Wizard::STATUS_DEFERRED;
	$assert( str_contains( YoOhw_Support_Setup_Wizard::plugin_action_links( [] )[0], 'Run setup' ), 'A deferred setup remains resumable.' );

	foreach ( [
		[ '/support/', true, true ],
		[ '/support/topics/new/', false, true ],
		[ '/support/topics/abc/', false, true ],
		[ '/support/customers/42/', false, true ],
		[ '/support/docs/getting-started/', false, false ],
		[ '/login/', true, false ],
		[ '/support/add-new/', true, false ],
		[ '/topic/42/', true, false ],
	] as [ $path, $native_match, $isolated_match ] ) {
		$assert( $native_match === YoOhw_Support_Router::reserves_content_url( home_url( $path ), $native ), 'WordPress mode route ' . $path );
		$assert( $isolated_match === YoOhw_Support_Router::reserves_content_url( home_url( $path ), $isolated ), 'Isolated mode route ' . $path );
	}
	$legacy_page = new WP_Post( (object) [ 'post_type' => 'page', 'post_name' => 'support', 'post_title' => 'Help center' ] );
	$assert( YoOhw_Support_Router::reserves_content_url( home_url( '/account/support/' ), $native, $legacy_page ), 'Native legacy redirects can match aliases by nested page slug.' );
	$legacy_page = new WP_Post( (object) [ 'post_type' => 'page', 'post_name' => 'customer-signin', 'post_title' => 'login' ] );
	$assert( YoOhw_Support_Router::reserves_content_url( home_url( '/customer-signin/' ), $native, $legacy_page ), 'Native legacy redirects can match a page title.' );
	$legacy_page = new WP_Post( (object) [ 'ID' => 12345, 'post_type' => 'page', 'post_name' => 'news', 'post_title' => 'Latest news' ] );
	add_filter( 'pre_option_show_on_front', static function () { return 'page'; } );
	add_filter( 'pre_option_page_for_posts', static function () { return 12345; } );
	$assert( YoOhw_Support_Router::reserves_content_url( home_url( '/news/' ), $native, $legacy_page ), 'Native mode takes over an assigned posts page.' );
	$assert( ! YoOhw_Support_Router::reserves_content_url( 'https://example.invalid/support/', $isolated ), 'External permalinks are outside the portal.' );
	$support = get_page_by_path( 'support' );
	if ( ! $support ) {
		$id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'support', 'post_title' => 'Onboarding fixture' ], true );
		$assert( is_int( $id ), 'Create a published /support/ fixture.' );
	}
	$conflicts = YoOhw_Support_Site_Check::route_conflicts_for_modes( [ $native, $isolated ] );
	$assert( $conflicts[ $native ] && $conflicts[ $isolated ], 'Both choices report the existing /support/ URL while the portal is off.' );
	$mode = $native;
	$assert( $native === YoOhw_Support_Settings::sanitize( [ '_tab' => 'general', 'dedicated_portal_mode' => $isolated ] )['dedicated_portal_mode'], 'General rejects switching to a conflicted mode.' );

	$sample = get_page_by_path( 'sample-page' );
	if ( $sample && 'publish' === $sample->post_status ) {
		wp_update_post( [ 'ID' => $sample->ID, 'post_content' => 'This published page now contains the site owner’s own text.' ] );
		$scan = YoOhw_Support_Site_Check::scan();
		$assert( ! in_array( $sample->ID, array_column( $scan['starter_content'], 'post_id' ), true ), 'An edited Sample Page is not classified as starter content.' );
	}
	WP_CLI::success( "Setup wizard: $checks checks." );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
