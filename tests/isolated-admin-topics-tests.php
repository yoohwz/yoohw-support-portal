<?php
/** Local only. Run with --skip-plugins=yoohw-support-portal against existing isolated tables. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() || class_exists( 'YoOhw_Support_Center', false ) ) {
	throw new RuntimeException( 'Use Local WP-CLI without a persistent object cache, skipping Support Portal.' );
}

$mode = getenv( 'YSP_ADMIN_TOPICS_MODE' ) ?: 'isolated';
if ( ! in_array( $mode, [ 'isolated', 'wordpress', 'off' ], true ) ) {
	throw new RuntimeException( 'Unknown storage mode.' );
}
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
add_filter(
	'pre_option_yoohw_support_portal_settings',
	static function () use ( $mode ) {
		return [ 'dedicated_portal_mode' => 'off' === $mode ? '' : $mode ];
	}
);
require_once ABSPATH . 'wp-admin/includes/admin.php';
require dirname( __DIR__ ) . '/yoohw-support-portal.php';
yoohw_support_portal_init();

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$read = static function ( array $query = [] ): string {
	$_GET                   = $query;
	$_REQUEST               = $query;
	$_SERVER['HTTP_HOST']   = wp_parse_url( admin_url(), PHP_URL_HOST );
	$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( [ 'page' => 'yoohw-support-topics' ] + $query );
	ob_start();
	try {
		YoOhw_Support_Admin_Topics::render_page();
		return ob_get_contents();
	} finally {
		ob_end_clean();
	}
};
$reject = static function ( array $query, int $status ) use ( $read, $assert ): void {
	try {
		$read( $query );
	} catch ( RuntimeException $exception ) {
		$assert( $status === $exception->getCode(), 'Unexpected response status: ' . $exception->getMessage() );
		return;
	}
	throw new RuntimeException( 'Expected rejection with status ' . $status );
};
add_filter(
	'wp_die_handler',
	static function () {
		return static function ( $message, $title, $args ): void {
			throw new RuntimeException( $message, $args['response'] );
		};
	}
);

$menu_callback = [ 'YoOhw_Support_Admin_Topics', 'register_menu' ];
$assert( ( 'isolated' === $mode ) === ( false !== has_action( 'admin_menu', $menu_callback ) ), 'Menu registration must depend on isolated mode.' );
$capability = YoOhw_Support_Capabilities::VIEW_ALL_TOPICS;
$admin_ids  = get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] );
wp_set_current_user( (int) $admin_ids[0] );
$assert( current_user_can( $capability ), 'Local administrator needs the support read capability.' );
if ( 'isolated' !== $mode ) {
	require dirname( __DIR__ ) . '/inc/class-yoohw-support-admin-topics.php';
	$reject( [], 403 );
	$reject( [ 'topic_id' => '1' ], 403 );
	WP_CLI::success( "Admin topics are disabled in $mode mode." );
	return;
}

global $wpdb, $menu;
$tables = [ $wpdb->users, $wpdb->usermeta, YoOhw_Support_Database::topics_table(), YoOhw_Support_Database::replies_table() ];
foreach ( $tables as $table ) {
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	$assert( 'InnoDB' === $engine, "Test fixtures require an existing transactional table: $table" );
}
$token = 'ysp-admin-' . strtolower( wp_generate_password( 10, false, false ) );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_option_timezone_string', static function (): string { return 'Asia/Ho_Chi_Minh'; } );
$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Could not start fixture transaction.' );
try {
	$viewers = [];
	foreach ( [ 'owner', 'other', 'staff' ] as $name ) {
		$id = wp_insert_user( [ 'user_login' => "$token-$name", 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		$assert( is_int( $id ), 'Create a synthetic viewer.' );
		$viewers[ $name ] = $id;
	}
	( new WP_User( $viewers['staff'] ) )->add_cap( $capability );
	wp_set_current_user( $viewers['staff'] );
	$assert( current_user_can( $capability ) && ! current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS ), 'A read-only staff member needs no manage capability.' );
	$menu = [];
	call_user_func( $menu_callback );
	$entry = reset( $menu );
	$assert( $capability === $entry[1] && 'yoohw-support-topics' === $entry[2], 'Menu must use the existing read capability.' );

	$assert( str_contains( $read( [ 's' => $token ] ), 'No topics found.' ), 'An empty search has a clear empty state.' );
	$category_id = (int) get_option( 'default_category' );
	$option_ids  = array_map( static function ( array $option ): int { return (int) $option['term']->term_id; }, YoOhw_Support_Controller::topic_category_filter_options() );
	$assert( in_array( $category_id, $option_ids, true ), 'Use the accessible default category on the Local test site.' );
	$topics = [];
	for ( $index = 1; $index <= 21; ++$index ) {
		$id = YoOhw_Support_Database::create_topic(
			[
				'author_id'   => $viewers['owner'],
				'category_id' => $index <= 2 ? $category_id : 0,
				'title'       => sprintf( '%s topic %02d', $token, $index ),
				'content'     => '<strong>Original message</strong>',
			]
		);
		$assert( is_int( $id ), 'Create a synthetic topic.' );
		$topics[] = $id;
	}
	$assert( YoOhw_Support_Database::update_topic_status( $topics[0], 'resolved' ), 'Resolve one synthetic topic.' );
	$assert( YoOhw_Support_Database::update_topic_status( $topics[2], 'resolved' ), 'Resolve another topic outside the selected category.' );
	$first_page = $read( [ 's' => $token, 'filter_action' => 'Filter' ] );
	$assert( str_contains( $first_page, 'Next page' ) && str_contains( $first_page, '21 items' ), 'More than 20 matching topics must paginate.' );
	preg_match( "/class='next-page button' href='([^']+)'/", $first_page, $next_page );
	$assert( isset( $next_page[1] ) && str_contains( $next_page[1], 'paged=2' ) && ! str_contains( $next_page[1], 'filter_action=' ), 'Page links must not repeat the filter submission.' );
	$page_two = $read( [ 's' => $token, 'paged' => '2' ] );
	$assert( 1 === substr_count( $page_two, 'class="row-title"' ), 'The last page contains only one matching row.' );
	$filtered = $read( [ 's' => $token, 'topic_status' => 'resolved', 'topic_category' => (string) $category_id ] );
	$assert( str_contains( $filtered, "$token topic 01" ) && ! str_contains( $filtered, "$token topic 02" ) && ! str_contains( $filtered, "$token topic 03" ), 'Status and category independently exclude nonmatching topics.' );
	$assert( false !== $wpdb->update( YoOhw_Support_Database::topics_table(), [ 'created_at' => '2023-07-31 16:59:00' ], [ 'id' => $topics[0] ] ), 'Create a July topic in site time.' );
	$assert( false !== $wpdb->update( YoOhw_Support_Database::topics_table(), [ 'created_at' => '2023-07-31 17:01:00' ], [ 'id' => $topics[1] ] ), 'Create an August topic on the same UTC day.' );
	$date_filtered = $read( [ 's' => $token, 'm' => '202308' ] );
	$assert( str_contains( $date_filtered, 'All dates' ) && str_contains( $date_filtered, 'value="202307"' ) && str_contains( $date_filtered, 'value="202308"' ), 'The date picker lists months in site time.' );
	$assert( str_contains( $date_filtered, "$token topic 02" ) && ! str_contains( $date_filtered, "$token topic 01" ) && 1 === substr_count( $date_filtered, 'class="row-title"' ), 'The date filter uses site month boundaries.' );
	$selected = $read( [ 'action2' => 'show_selected', 'topic_ids' => [ (string) $topics[0], (string) $topics[2] ] ] );
	$assert( str_contains( $selected, "$token topic 01" ) && str_contains( $selected, "$token topic 03" ) && 2 === substr_count( $selected, 'class="row-title"' ), 'The bottom bulk action displays only the selected topics.' );
	$assert( str_contains( $read( [ 'action' => 'show_selected' ] ), 'Select at least one topic to show.' ), 'An empty selection has clear feedback.' );
	$sorted = $read( [ 's' => $token, 'orderby' => 'title', 'order' => 'asc' ] );
	$assert( strpos( $sorted, "$token topic 01" ) < strpos( $sorted, "$token topic 02" ), 'The Title column can sort ascending.' );
	$assert( str_contains( $read( [ 'topic_id' => (string) $topics[0] ] ), 'No replies yet.' ), 'A topic can be read before receiving any replies.' );

	add_shortcode( 'ysp_admin_test', static function (): string { return 'unexpected shortcode execution'; } );
	foreach (
		[
			[ $topics[0], '<strong>First reply</strong> [ysp_admin_test] <img src="https://example.invalid/test.png" alt="Test image">' ],
			[ $topics[1], 'Reply from a different topic' ],
			[ $topics[0], 'Second reply' ],
		] as [ $topic_id, $content ]
	) {
		$assert( is_int( YoOhw_Support_Database::create_reply( [ 'topic_id' => $topic_id, 'author_id' => $viewers['owner'], 'content' => $content ] ) ), 'Create a synthetic reply.' );
	}
	$detail_query = [ 'topic_id' => (string) $topics[0] ];
	$detail       = $read( $detail_query );
	$topic        = YoOhw_Support_Database::get_topic_by_id( $topics[0] );
	$assert( str_contains( $detail, '<strong>Original message</strong>' ) && str_contains( $detail, $token . '-owner' ), 'Original content and sender are shown.' );
	$first  = strpos( $detail, '<strong>First reply</strong>' );
	$second = strpos( $detail, 'Second reply' );
	$assert( false !== $first && false !== $second && $first < $second && ! str_contains( $detail, 'Reply from a different topic' ), 'Show every reply in order for the selected topic only.' );
	$assert( str_contains( $detail, '[ysp_admin_test]' ) && ! str_contains( $detail, 'example.invalid' ) && str_contains( $detail, $topic['public_key'] ) && ! str_contains( $detail, '<form' ), 'Message markup stays inert and replying remains on the portal.' );
	$reject( [ 'topic_id' => [ '1' ] ], 404 );
	$reject( [ 'topic_id' => (string) PHP_INT_MAX ], 404 );
	foreach ( [ 0, $viewers['owner'], $viewers['other'] ] as $id ) {
		wp_set_current_user( $id );
		$reject( [], 403 );
		$reject( $detail_query, 403 );
	}
	WP_CLI::success( 'Isolated topics admin list, detail, filters, chronology and capability checks.' );
} finally {
	$wpdb->query( 'ROLLBACK' );
}
