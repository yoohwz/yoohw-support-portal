<?php
/** Local WP-CLI with the isolated candidate active. Uses only synthetic rows in a transaction. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache()
	|| ! YoOhw_Support_Settings::uses_isolated_storage() || ! taxonomy_exists( YoOhw_Support_Categories::TAXONOMY ) ) {
	throw new RuntimeException( 'Use Local WP-CLI with the isolated candidate and no persistent object cache.' );
}

global $wpdb;
foreach ( [ $wpdb->terms, $wpdb->term_taxonomy, $wpdb->termmeta, $wpdb->users, $wpdb->usermeta, YoOhw_Support_Database::topics_table() ] as $table ) {
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	if ( 'InnoDB' !== $engine ) {
		throw new RuntimeException( 'Fixture tables must be transactional.' );
	}
}

$taxonomy = YoOhw_Support_Categories::TAXONOMY;
$prefix   = 'ysp-category-' . strtolower( wp_generate_password( 8, false, false ) );
$checks   = 0;
$assert   = static function ( bool $pass, string $message ) use ( &$checks ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$expect_error = static function ( callable $operation, string $message ) use ( $assert ): void {
	try {
		$operation();
	} catch ( RuntimeException $error ) {
		$assert( str_contains( $error->getMessage(), $message ), 'Expected error: ' . $message . '. Actual: ' . $error->getMessage() );
		return;
	}
	$assert( false, 'Expected error: ' . $message );
};
$render_field = static function ( string $category_type ): string {
	ob_start();
	do_action( $category_type . '_add_form_fields', $category_type );
	return ob_get_clean();
};
$policy_form = static function ( string $category_type, int $term, int $parent, string $method, string $code = '', array $roles = [] ): array {
	return [
		'parent'                      => (string) $parent,
		'yoohw_category_access_nonce' => wp_create_nonce( 'yoohw_save_category_access_' . $category_type . '_' . $term ),
		'yoohw_access_type'            => $method,
		'yoohw_support_access_code'    => $code,
		'yoohw_access_roles'           => $roles,
	];
};
$get_policy = static function ( int $id ) use ( $taxonomy ): ?array {
	return YoOhw_Support_Categories::policy( get_term( $id, $taxonomy ) );
};
$insert = static function ( string $suffix, int $parent = 0 ) use ( $prefix, $taxonomy, $assert ): int {
	$result = wp_insert_term( "$prefix-$suffix", $taxonomy, [ 'parent' => $parent ] );
	$assert( ! is_wp_error( $result ), 'Create synthetic support category ' . $suffix );
	return (int) $result['term_id'];
};
$filter_ids = static function ( bool $legacy = true ): array {
	return array_map( static function ( array $option ): int { return (int) $option['term']->term_id; }, YoOhw_Support_Controller::topic_category_filter_options( $legacy ) );
};
$submit = static function ( int $id ) use ( $prefix ): void {
	$_POST = [
		'yoohw_post_title'        => $prefix,
		'yoohw_post_category'     => (string) $id,
		'yoohw_post_content'      => 'Synthetic message.',
		'yoohw_submit_post_nonce' => wp_create_nonce( 'yoohw_submit_post' ),
	];
	YoOhw_Form_Handler::handle_post_submission();
};
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_handler', static function () {
	return static function ( $message ): void {
		throw new RuntimeException( wp_strip_all_tags( $message ) );
	};
} );
add_filter( 'wp_redirect', static function () { throw new RuntimeException( 'Redirected after successful submission.' ); }, -999 );

$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Start fixture transaction.' );
try {
	$definition = get_taxonomy( $taxonomy );
	$assert( ! $definition->public && ! $definition->publicly_queryable && ! $definition->show_in_rest && ! $definition->show_in_nav_menus
		&& false === $definition->rewrite && false === $definition->query_var && [] === $definition->object_type
		&& 'do_not_allow' === $definition->cap->assign_terms, 'Support category taxonomy has no WordPress object or public surface.' );
	$external_menu_item = [ 'menu-item-type' => 'taxonomy', 'menu-item-object' => $taxonomy ];
	$assert( is_wp_error( apply_filters( 'rest_pre_insert_nav_menu_item', $external_menu_item ) ), 'Reject an explicit isolated taxonomy reference in a REST menu item.' );
	$native_menu_item = (object) [ 'type' => 'taxonomy', 'object' => 'category' ];
	$assert( [ $native_menu_item ] === apply_filters( 'wp_get_nav_menu_items', [ (object) [ 'type' => 'taxonomy', 'object' => $taxonomy ], $native_menu_item ] ),
		'Navigation output excludes isolated taxonomy items and keeps native items.' );
	$admin  = (int) get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] )[0];
	$users  = [];
	foreach ( [ 'owner' => 'subscriber', 'other' => 'contributor', 'staff' => 'subscriber' ] as $name => $role ) {
		$id = wp_insert_user( [ 'user_login' => "$prefix-$name", 'user_email' => "$prefix-$name@example.invalid", 'user_pass' => wp_generate_password(), 'role' => $role ] );
		$assert( is_int( $id ), 'Create synthetic ' . $name );
		$users[ $name ] = $id;
	}
	( new WP_User( $users['staff'] ) )->add_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );
	wp_set_current_user( $admin );
	$assert( str_contains( $render_field( $taxonomy ), 'Access method' ) && '' === $render_field( 'category' ), 'Isolated admin shows Access method only for support categories.' );
	$legacy = (int) wp_insert_term( "$prefix-legacy", 'category' )['term_id'];
	$assert( is_wp_error( wp_insert_term( "$prefix-wrong-parent", $taxonomy, [ 'parent' => $legacy ] ) ), 'Foreign parent is rejected.' );
	$_POST = $policy_form( $taxonomy, 0, 0, 'access_code', $prefix );
	$root  = $insert( 'restricted' );
	$assert( $prefix === $get_policy( $root )['code'], 'Create hook saves access-code policy.' );
	$_POST = $policy_form( $taxonomy, 0, $root, 'user_role', '', [ 'subscriber' ] );
	$child = $insert( 'role', $root );
	$_POST = $policy_form( $taxonomy, 0, $child, 'access_code' );
	$leaf  = $insert( 'leaf', $child );
	$_POST = [];
	$unconfigured = $insert( 'unconfigured' );
	$topic_count = static function () use ( $prefix ): int { return YoOhw_Support_Database::query_topics( [ 'search' => $prefix ] )['total']; };
	$assert( ! in_array( $unconfigured, $filter_ids(), true ), 'No policy fails closed even for managers.' );
	$expect_error( static function () use ( $submit, $legacy ) { $submit( $legacy ); }, 'Invalid category' );
	$expect_error( static function () use ( $submit, $unconfigured ) { $submit( $unconfigured ); }, 'permission' );

	wp_set_current_user( $users['staff'] );
	$_POST = $policy_form( $taxonomy, $root, 0, 'access_code' );
	yoohw_category_save_access_code( $root, $taxonomy, $root );
	$assert( $prefix === $get_policy( $root )['code'] && '' === $render_field( $taxonomy ), 'View-only staff cannot read or write category settings.' );

	wp_set_current_user( $admin );
	$_POST = $policy_form( $taxonomy, $child, 0, 'access_code' );
	yoohw_category_save_access_code( $root, $taxonomy, $root );
	$assert( $prefix === $get_policy( $root )['code'], 'Policy nonce cannot apply to another term.' );
	$_POST = $policy_form( $taxonomy, $root, 0, 'user_role', '', [ 'missing-role' ] );
	$expect_error( static function () use ( $root, $taxonomy ) { yoohw_category_save_access_code( $root, $taxonomy, $root ); }, 'could not be saved' );
	$assert( $prefix === $get_policy( $root )['code'], 'Invalid role input cannot replace a restricted policy with an empty one.' );
	$_POST = $policy_form( 'category', $legacy, 0, 'access_code', 'disabled-post-category-policy' );
	wp_update_term( $legacy, 'category', [ 'description' => 'Ordinary WordPress category edit.' ] );
	$assert( '' === get_term_meta( $legacy, 'yoohw_support_access_code', true ), 'Isolated mode rejects writes to Post category access settings.' );
	$_POST = [];
	$expect_error( static function () use ( $root, $taxonomy ) { wp_delete_term( $root, $taxonomy ); }, 'child support categories' );
	$assert( ! is_wp_error( wp_update_term( $leaf, $taxonomy, [ 'parent' => 0 ] ) ) && null === $get_policy( $leaf ), 'Parent changes fail closed before a matching policy is saved.' );
	$_POST = $policy_form( $taxonomy, $leaf, $child, 'access_code' );
	$assert( ! is_wp_error( wp_update_term( $leaf, $taxonomy, [ 'parent' => $child ] ) ) && $get_policy( $leaf ), 'A full edit saves the intended parent and policy.' );

	wp_set_current_user( $users['other'] );
	update_user_meta( $users['other'], 'yoohw_support_access_codes', [ $prefix ] );
	$assert( ! in_array( $leaf, $filter_ids(), true ), 'The ancestor role restriction still applies with a matching access code.' );
	$expect_error( static function () use ( $submit, $leaf ) { $submit( $leaf ); }, 'permission' );
	wp_set_current_user( $users['owner'] );
	$expect_error( static function () use ( $submit, $leaf ) { $submit( $leaf ); }, 'permission' );
	update_user_meta( $users['owner'], 'yoohw_support_access_codes', [ $prefix ] );
	$assert( in_array( $leaf, $filter_ids( false ), true ), 'The eligible customer can select a category nested more than two levels deep.' );
	$expect_error( static function () use ( $submit, $leaf ) { $submit( $leaf ); }, 'Redirected after successful submission.' );
	$assert( 1 === $topic_count(), 'Only the authorized submission created a topic.' );
	$topic = YoOhw_Support_Database::query_topics( [ 'search' => $prefix ] )['items'][0];
	$assert( $leaf === $topic['category_id'], 'The new topic references the dedicated category.' );
	wp_set_current_user( $users['other'] );
	$assert( ! YoOhw_Support_Controller::current_user_can_view_isolated_topic( $topic ), 'An unrelated customer cannot read the topic.' );
	wp_set_current_user( $users['owner'] );
	$assert( YoOhw_Support_Controller::current_user_can_view_isolated_topic( $topic ), 'The owner can still view the topic.' );
	$legacy_topic_id = YoOhw_Support_Database::create_topic( [ 'title' => "$prefix-legacy", 'content' => 'Existing support topic.', 'author_id' => $users['owner'], 'category_id' => $legacy ] );
	$assert( is_int( $legacy_topic_id ) && in_array( $legacy, $filter_ids(), true ) && ! in_array( $legacy, $filter_ids( false ), true ), 'Existing legacy assignments are filterable, never candidates for reassignment.' );
	wp_set_current_user( $users['other'] );
	$assert( ! in_array( $legacy, $filter_ids(), true ), 'Legacy ID discovery is scoped to topics visible to the viewer.' );

	wp_set_current_user( $admin );
	update_term_meta( $legacy, 'yoohw_support_access_code', "$prefix-native-code" );
	$registration = new ReflectionMethod( YoOhw_Support_Controller::class, 'registration_access_codes' );
	$registration->setAccessible( true );
	$codes = $registration->invoke( null );
	$assert( in_array( $prefix, $codes, true ) && ! in_array( "$prefix-native-code", $codes, true ), 'Isolated registration accepts dedicated codes only.' );
	$_POST = [];
	$assert( true === wp_delete_term( $leaf, $taxonomy ) && [ 'Uncategorized' ] === YoOhw_Support_Controller::isolated_category_path( $leaf )
		&& $leaf === YoOhw_Support_Database::get_topic_by_id( $topic['id'] )['category_id'], 'Deleting a leaf preserves the isolated topic and its historical category ID.' );
	$settings = YoOhw_Support_Settings::get();
	add_filter( 'pre_option_' . YoOhw_Support_Settings::OPTION_NAME, static function () use ( $settings ): array {
		return array_merge( $settings, [ 'dedicated_portal_mode' => 'wordpress' ] );
	} );
	$assert( str_contains( $render_field( 'category' ), 'Access method' ) && '' === $render_field( $taxonomy ), 'Native mode retains Access method for Post categories.' );
	$_POST = $policy_form( 'category', $legacy, 0, 'access_code', $prefix );
	wp_update_term( $legacy, 'category', [ 'description' => 'Native access-policy edit.' ] );
	$assert( $prefix === get_term_meta( $legacy, 'yoohw_support_access_code', true ), 'Native mode saves the existing Post category policy format.' );
	$expect_error( static function () use ( $submit, $child ) { $submit( $child ); }, 'Invalid category' );
	WP_CLI::success( "Isolated categories: $checks checks." );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
