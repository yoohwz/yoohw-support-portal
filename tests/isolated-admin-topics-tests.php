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

$bulk = static function ( array $data, string $method = 'POST' ): array {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST                     = $data;
	$destination               = '';
	$intercept                 = static function ( string $location, int $status ) use ( &$destination ): string {
		$destination = $location;
		throw new RuntimeException( 'Redirect intercepted.', $status );
	};
	add_filter( 'wp_redirect', $intercept, 0, 2 );
	try {
		YoOhw_Support_Admin_Topics::handle_form_submission();
		return [ 200, '' ];
	} catch ( RuntimeException $exception ) {
		return [ $exception->getCode(), $destination ];
	} finally {
		remove_filter( 'wp_redirect', $intercept, 0 );
		$_POST = [];
	}
};
require_once ABSPATH . 'wp-admin/includes/admin.php';
require dirname( __DIR__ ) . '/yoohw-support-portal.php';
yoohw_support_portal_init();
if ( 'isolated' === $mode ) {
	YoOhw_Support_Categories::register();
}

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
			throw new RuntimeException( is_wp_error( $message ) ? $message->get_error_message() : (string) $message, $args['response'] );
		};
	}
);

$menu_callback = [ 'YoOhw_Support_Admin_Topics', 'register_menu' ];
$assert( ( 'isolated' === $mode ) === ( false !== has_action( 'admin_menu', $menu_callback ) ), 'Menu registration must depend on isolated mode.' );
$assert( 3 === has_action( 'init', [ 'YoOhw_Support_Database', 'maybe_upgrade' ] ), 'The schema is initialized on init.' );
if ( 'off' !== $mode ) {
	$assert( 4 === has_action( 'init', [ 'YoOhw_Support_Controller', 'handle_isolated_reply_submission' ] ), 'Portal reply processing runs after schema initialization.' );
}
$capability = YoOhw_Support_Capabilities::VIEW_ALL_TOPICS;
$admin_ids  = get_users( [ 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ] );
wp_set_current_user( (int) $admin_ids[0] );
$assert( current_user_can( $capability ), 'Local administrator needs the support read capability.' );
if ( 'isolated' !== $mode ) {
	require dirname( __DIR__ ) . '/inc/class-yoohw-support-admin-topics.php';
	$reject( [], 403 );
	$assert( 403 === $bulk( [ 'yoohw_reply_action' => 'create' ] )[0], 'Isolated reply writes require the active storage mode.' );
	$reject( [ 'topic_id' => '1' ], 403 );
	$assert( 403 === $bulk( [ 'bulk_action' => 'top' ] )[0], 'The bulk handler must reject inactive storage modes.' );
	$assert( 403 === $bulk( [ 'yoohw_topic_edit' => 'quick' ] )[0], 'Isolated edits are disabled in inactive storage modes.' );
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
$site_timezone = 'Asia/Ho_Chi_Minh';
add_filter( 'pre_option_timezone_string', static function () use ( &$site_timezone ): string { return $site_timezone; } );
$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Could not start fixture transaction.' );
try {
	$viewers = [];
	foreach ( [ 'owner', 'other', 'staff', 'manager', 'manager-only' ] as $name ) {
		$id = wp_insert_user( [ 'user_login' => "$token-$name", 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		$assert( is_int( $id ), 'Create a synthetic viewer.' );
		$viewers[ $name ] = $id;
	}
	( new WP_User( $viewers['staff'] ) )->add_cap( $capability );
	( new WP_User( $viewers['manager'] ) )->add_cap( $capability );
	foreach ( [ 'manager', 'manager-only' ] as $name ) {
		( new WP_User( $viewers[ $name ] ) )->add_cap( YoOhw_Support_Capabilities::MANAGE_TOPICS );
	}
	wp_set_current_user( $viewers['staff'] );
	$assert( current_user_can( $capability ) && ! current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS ), 'A read-only staff member needs no manage capability.' );
	$menu = [];
	call_user_func( $menu_callback );
	$entry = reset( $menu );
	$assert( $capability === $entry[1] && 'yoohw-support-topics' === $entry[2], 'Menu must use the existing read capability.' );
	$assert( false !== has_action( 'load-' . $entry[5], [ 'YoOhw_Support_Admin_Topics', 'handle_form_submission' ] ), 'Bulk POST handling must be scoped to the list screen.' );

	$assert( str_contains( $read( [ 's' => $token ] ), 'No topics found.' ), 'An empty search has a clear empty state.' );
	$term = wp_insert_term( $token, YoOhw_Support_Categories::TAXONOMY );
	$assert( ! is_wp_error( $term ), 'Create a dedicated support category.' );
	$category_id = (int) $term['term_id'];
	update_term_meta( $category_id, YoOhw_Support_Categories::POLICY, [ 'parent' => 0, 'type' => 'access_code', 'code' => '', 'roles' => [] ] );
	$option_ids  = array_map( static function ( array $option ): int { return (int) $option['term']->term_id; }, YoOhw_Support_Controller::topic_category_filter_options() );
	$assert( in_array( $category_id, $option_ids, true ), 'Use the accessible dedicated category.' );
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
	$site_timezone = 'America/Asuncion';
	$assert( false !== $wpdb->update( YoOhw_Support_Database::topics_table(), [ 'created_at' => '2023-11-01 02:55:00' ], [ 'id' => $topics[2] ] ), 'Create a topic shortly before local November.' );
	$assert( false !== $wpdb->update( YoOhw_Support_Database::topics_table(), [ 'created_at' => '2023-11-01 03:15:00' ], [ 'id' => $topics[3] ] ), 'Create a topic shortly after local November.' );
	$dst_filtered = $read( [ 's' => $token, 'm' => '202310' ] );
	$assert( str_contains( $dst_filtered, "$token topic 03" ) && ! str_contains( $dst_filtered, "$token topic 04" ), 'The DST gap at the start of October must not shift the November boundary.' );
	$site_timezone = 'Asia/Ho_Chi_Minh';
	$assert( ! str_contains( $first_page, 'Bulk actions' ) && ! str_contains( $first_page, 'name="topic_ids[]"' ) && ! str_contains( $first_page, 'topic_status=trash' ), 'View-only staff cannot see the bulk controls or Trash.' );
	$assert( str_contains( $first_page, 'subsubsub' ) && str_contains( $first_page, 'topic_status=resolved' ) && ! str_contains( $first_page, 'id="yoohw-topic-status"' ), 'Status views appear as WordPress list links.' );
	$sorted = $read( [ 's' => $token, 'orderby' => 'title', 'order' => 'asc' ] );
	$assert( strpos( $sorted, "$token topic 01" ) < strpos( $sorted, "$token topic 02" ), 'The Title column can sort ascending.' );
	$special_search = 'R&D + #1';
	$status_links   = $read( [ 's' => $special_search ] );
	preg_match( '/href="([^"]*topic_status=resolved[^"]*)"/', $status_links, $status_link );
	$status_params = [];
	parse_str( (string) wp_parse_url( html_entity_decode( $status_link[1] ?? '' ), PHP_URL_QUERY ), $status_params );
	$assert( $special_search === ( $status_params['s'] ?? '' ), 'Status links preserve literal search punctuation.' );
	[ $code, $destination ] = $bulk( [ 's' => $special_search, 'topic_status' => 'open', 'search_topics' => 'Search topics', 'paged' => '2', 'current_paged' => '2', '_wpnonce' => 'never-in-url' ] );
	$read_params = [];
	parse_str( (string) wp_parse_url( $destination, PHP_URL_QUERY ), $read_params );
	$assert( 303 === $code && $special_search === ( $read_params['s'] ?? '' ) && 'open' === ( $read_params['topic_status'] ?? '' ) && ! isset( $read_params['_wpnonce'] ) && ! isset( $read_params['paged'] ), 'Search redirects to a clean URL with the active view and literal punctuation.' );
	[ $code, $destination ] = $bulk( [ 's' => $special_search, 'search_topics' => 'Search topics', 'paged' => '3', 'current_paged' => '2' ] );
	$assert( 303 === $code && str_contains( $destination, 'paged=3' ), 'Submitting an edited page number keeps the target page.' );
	$empty_detail = $read( [ 'topic_id' => (string) $topics[0] ] );
	$assert( str_contains( $empty_detail, 'yoohw-topic-reply-count">(0)' ) && str_contains( $empty_detail, 'No replies yet.' ) && ! str_contains( $empty_detail, 'yoohw-topic-timeline' ), 'A topic without replies shows a count and empty state without a timeline.' );

	add_shortcode( 'ysp_admin_test', static function (): string { return 'unexpected shortcode execution'; } );
	$assert( YoOhw_Support_Database::update_topic_status( $topics[0], 'open' ), 'Reopen the fixture before inserting replies.' );
	foreach (
		[
			[ $topics[0], '<strong>First reply</strong> [ysp_admin_test] <img src="https://example.invalid/test.png" alt="Test image">' ],
			[ $topics[1], 'Reply from a different topic' ],
			[ $topics[0], 'Second reply' ],
		] as [ $topic_id, $content ]
	) {
		$assert( is_int( YoOhw_Support_Database::create_reply( [ 'topic_id' => $topic_id, 'author_id' => $viewers['owner'], 'content' => $content ] ) ), 'Create a synthetic reply.' );
	}
	$assert( YoOhw_Support_Database::update_topic_status( $topics[0], 'resolved' ), 'Resolve the topic after recording its replies.' );
	$assert( is_wp_error( YoOhw_Support_Database::create_reply( [ 'topic_id' => $topics[0], 'author_id' => $viewers['owner'], 'content' => 'Must stay absent' ] ) ), 'The persistence boundary also rejects replies on resolved topics.' );
	$detail_query = [ 'topic_id' => (string) $topics[0] ];
	$detail       = $read( $detail_query );
	$topic        = YoOhw_Support_Database::get_topic_by_id( $topics[0] );
	$assert( str_contains( $detail, '<strong>Original message</strong>' ) && str_contains( $detail, $token . '-owner' ), 'Original content and sender are shown.' );
	$assert( str_contains( $detail, 'yoohw-topic-status is-resolved">Resolved' ) && str_contains( $detail, 'yoohw-topic-reply-count">(2)' ) && str_contains( $detail, 'yoohw-topic-timeline' ), 'Detail displays its status and the visible reply count above the timeline.' );
	$first  = strpos( $detail, '<strong>First reply</strong>' );
	$second = strpos( $detail, 'Second reply' );
	$assert( false !== $first && false !== $second && $first < $second && ! str_contains( $detail, 'Reply from a different topic' ), 'Show every reply in order for the selected topic only.' );
	$assert( str_contains( $detail, '[ysp_admin_test]' ) && ! str_contains( $detail, 'example.invalid' ) && str_contains( $detail, $topic['public_key'] ) && ! str_contains( $detail, '<form' ), 'Message markup stays inert and replying remains on the portal.' );

	$request = [
		'bulk_action' => 'top',
		'action'      => 'resolve',
		'action2'     => 'reopen',
		'topic_ids'   => array_map( 'strval', [ $topics[0], $topics[1], $topics[3], $topics[3], PHP_INT_MAX ] ),
		's'           => $token,
		'redirect_to' => 'https://example.invalid/',
	];
	foreach ( [ 'staff', 'manager-only', 'owner' ] as $viewer ) {
		wp_set_current_user( $viewers[ $viewer ] );
		$request['_wpnonce'] = wp_create_nonce( 'bulk-yoohw-support-topics' );
		$assert( 403 === $bulk( $request )[0], 'The bulk action must require both support capabilities.' );
	}
	wp_set_current_user( $viewers['manager'] );
	$request['_wpnonce'] = wp_create_nonce( 'bulk-yoohw-support-topics' );
	$controls = $read( [ 's' => $token ] );
	$assert( 2 === substr_count( $controls, 'name="bulk_action"' ) && str_contains( $controls, 'Mark as resolved' ) && str_contains( $controls, 'Reopen' ) && str_contains( $controls, 'Move to Trash' ), 'Managers can apply bulk actions at both ends of the list.' );
	$assert( 200 === $bulk( $request, 'GET' )[0], 'GET requests must not trigger a bulk action.' );
	$assert( 403 === $bulk( array_merge( $request, [ '_wpnonce' => 'invalid' ] ) )[0], 'Invalid nonce must be denied.' );
	$without_nonce = $request;
	unset( $without_nonce['_wpnonce'] );
	$assert( 403 === $bulk( $without_nonce )[0], 'A missing POST nonce must be denied.' );
	$assert( 400 === $bulk( array_merge( $request, [ 'action' => 'delete' ] ) )[0], 'Permanent deletion is outside the action allowlist.' );
	$assert( 400 === $bulk( array_merge( $request, [ 'topic_ids' => [ (string) $topics[1], [ '2' ] ] ] ) )[0], 'Reject a malformed selection before any write.' );
	$assert( 400 === $bulk( array_merge( $request, [ 'topic_ids' => array_fill( 0, 21, (string) $topics[1] ) ] ) )[0], 'Reject more than one page of selected IDs.' );
	[ $code, $destination ] = $bulk( array_merge( $request, [ 'topic_ids' => [] ] ) );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_result=empty' ), 'No selection returns the empty selection notice.' );
	[ $code, $destination ] = $bulk( array_merge( $request, [ 's' => $special_search, 'topic_ids' => [] ] ) );
	$action_params = [];
	parse_str( (string) wp_parse_url( $destination, PHP_URL_QUERY ), $action_params );
	$assert( 303 === $code && $special_search === ( $action_params['s'] ?? '' ) && ! isset( $action_params['_wpnonce'] ), 'Action redirects preserve literal punctuation without a nonce in the URL.' );
	$assert( 'open' === YoOhw_Support_Database::get_topic_by_id( $topics[1] )['status'], 'Rejected requests do not change status.' );

	[ $code, $destination ] = $bulk( $request );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=2' ) && str_contains( $destination, 's=' . $token ) && ! str_contains( $destination, 'example.invalid' ), 'Resolve only eligible rows and redirect with the known filter.' );
	$assert( 'resolved' === YoOhw_Support_Database::get_topic_by_id( $topics[1] )['status'] && 'resolved' === YoOhw_Support_Database::get_topic_by_id( $topics[3] )['status'], 'The selected open topics are resolved.' );
	$assert( 'open' === YoOhw_Support_Database::get_topic_by_id( $topics[4] )['status'] && 2 === YoOhw_Support_Database::count_replies( $topics[0] ), 'Unrelated topic and replies are preserved.' );
	$previous_time = '2023-02-03 04:05:06';
	$wpdb->update( YoOhw_Support_Database::topics_table(), [ 'updated_at' => $previous_time ], [ 'id' => $topics[1] ] );
	[ $code, $destination ] = $bulk( $request );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=0' ) && $previous_time === YoOhw_Support_Database::get_topic_by_id( $topics[1] )['updated_at'], 'Repeating the action does not churn timestamps.' );
	[ $code, $destination ] = $bulk( array_merge( $request, [ 'bulk_action' => 'bottom' ] ) );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_result=reopen' ) && str_contains( $destination, 'yoohw_bulk_count=3' ), 'The bottom control uses its own reopen action.' );
	$assert( 'open' === YoOhw_Support_Database::get_topic_by_id( $topics[1] )['status'] && 'resolved' === YoOhw_Support_Database::get_topic_by_id( $topics[2] )['status'], 'Reopen only the selected topics.' );

	// An incomplete migration must not make v2 data available to v3 readers and writers.
	$old_schema = static function (): string { return '3'; };
	$schema_filter = 'pre_option_' . YoOhw_Support_Database::VERSION_OPTION;
	add_filter( $schema_filter, $old_schema );
	$assert( null === YoOhw_Support_Database::get_topic_by_id( $topics[0], true ) && [] === YoOhw_Support_Database::get_replies( $topics[0], true ), 'Incomplete schema reads fail closed, even for Trash staff.' );
	$assert( false === YoOhw_Support_Database::update_topics_trash( [ $topics[0] ], true ), 'Incomplete schema cannot change Trash state.' );
	remove_filter( $schema_filter, $old_schema );

	$reply = YoOhw_Support_Database::get_replies( $topics[0] )[0];
	$reply_action = [
		'yoohw_row_action' => 'trash_reply:' . $reply['id'],
		'return_topic'     => (string) $topics[1],
		'_wpnonce'         => $request['_wpnonce'],
	];
	[ $code, $destination ] = $bulk( $reply_action );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=0' ), 'A reply cannot be trashed through a different topic.' );
	$reply_action['return_topic'] = (string) $topics[0];
	[ $code, $destination ] = $bulk( $reply_action );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=1' ) && str_contains( $destination, 'topic_id=' . $topics[0] ), 'A reply is trashed and redirects to its topic.' );
	$assert( 1 === YoOhw_Support_Database::count_replies( $topics[0] ) && 2 === count( YoOhw_Support_Database::get_replies( $topics[0], true ) ), 'Portal replies exclude Trash while staff can restore them.' );
	$assert( [ 'total' => 21, 'open' => 20, 'resolved' => 1, 'replies' => 2 ] === YoOhw_Support_Database::customer_topic_stats( $viewers['owner'] ), 'Customer statistics exclude a trashed reply and count each topic once.' );
	$trashed_reply_detail = $read( [ 'topic_id' => (string) $topics[0] ] );
	$assert( str_contains( $trashed_reply_detail, 'yoohw-topic-status is-trash">Trash' ) && str_contains( $trashed_reply_detail, 'yoohw-topic-reply-count">(2)' ), 'Manager detail identifies a trashed reply and includes it in the visible count.' );

	$trash_request = array_merge( $request, [ 'action' => 'trash', 'topic_ids' => [ (string) $topics[0], (string) $topics[2] ] ] );
	$before_counts = YoOhw_Support_Database::topic_status_counts( true );
	[ $code, $destination ] = $bulk( $trash_request );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=2' ), 'Bulk Move to Trash changes two selected topics.' );
	$trashed_topic = YoOhw_Support_Database::get_topic_by_id( $topics[0], true );
	$assert( ! empty( $trashed_topic['trashed_at'] ) && null === YoOhw_Support_Database::get_topic( $trashed_topic['public_key'] ), 'A trashed topic is hidden on its public route.' );
	$assert( 0 === YoOhw_Support_Database::count_replies( $topics[0] ) && [] === YoOhw_Support_Database::get_replies( $topics[0] ), 'The trashed parent hides all replies.' );
	$assert( [ 'total' => 19, 'open' => 19, 'resolved' => 0, 'replies' => 1 ] === YoOhw_Support_Database::customer_topic_stats( $viewers['owner'] ), 'Customer statistics exclude trashed topics and all replies on those topics.' );
	$assert( is_wp_error( YoOhw_Support_Database::create_reply( [ 'topic_id' => $topics[0], 'author_id' => $viewers['owner'], 'content' => 'Not stored' ] ) ), 'Persistence rejects replies on a trashed topic.' );
	$assert( 0 === YoOhw_Support_Database::update_topics_status( [ $topics[0] ], 'resolved' ), 'Resolve does not change a trashed topic.' );
	$assert( 0 === YoOhw_Support_Database::update_reply_trash( $topics[0], $reply['id'], false ), 'Reply restoration requires a live parent.' );
	$after_counts = YoOhw_Support_Database::topic_status_counts( true );
	$assert( $before_counts['all'] - 2 === $after_counts['all'] && $before_counts['trash'] + 2 === $after_counts['trash'], 'All excludes the topics counted in Trash.' );
	$trash_list = $read( [ 's' => $token, 'topic_status' => 'trash' ] );
	$assert( 2 === substr_count( $trash_list, 'class="row-title"' ) && str_contains( $trash_list, '>Restore<' ) && ! str_contains( $trash_list, 'Mark as resolved' ), 'Trash contains only trashed topics and offers restoration.' );
	$assert( ! str_contains( $read( [ 's' => $token ] ), "$token topic 01" ), 'Search on All does not return trashed topics.' );
	wp_set_current_user( $viewers['staff'] );
	$reject( [ 'topic_status' => 'trash' ], 403 );
	$reject( [ 'topic_id' => (string) $topics[0] ], 404 );
	set_query_var( YoOhw_Support_Router::QUERY_VAR_CUSTOMER, $viewers['owner'] );
	foreach ( [ 0, $viewers['owner'], $viewers['other'], $viewers['staff'] ] as $id ) {
		wp_set_current_user( $id );
		$profile = YoOhw_Support_Controller::render_isolated_customer_profile();
		$assert( ! str_contains( $profile, 'Customer support stats' ) && ! str_contains( $profile, "$token topic" ), 'The profile capability guards statistics, dates and customer topics.' );
	}
	( new WP_User( $viewers['staff'] ) )->add_cap( YoOhw_Support_Capabilities::VIEW_CUSTOMERS );
	wp_set_current_user( 0 );
	wp_set_current_user( $viewers['staff'] );
	$assert( false !== $wpdb->update( YoOhw_Support_Database::topics_table(), [ 'updated_at' => '2099-01-01 00:00:00' ], [ 'id' => $topics[1] ] ), 'Put the topic with a visible reply on the first profile page.' );
	$profile = YoOhw_Support_Controller::render_isolated_customer_profile();
	$assert( str_contains( $profile, 'Customer support stats' ) && str_contains( $profile, 'Joined ' ) && str_contains( $profile, '#latest-reply' ) && ! str_contains( $profile, "$token topic 01" ), 'Authorized staff can see the profile date, statistics and latest link without seeing trashed topics.' );
	set_query_var( YoOhw_Support_Router::QUERY_VAR_CUSTOMER, 0 );
	wp_set_current_user( $viewers['manager'] );
	[ $code, $destination ] = $bulk( array_merge( $trash_request, [ 'action' => 'restore', 'topic_status' => 'trash' ] ) );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_count=2' ) && str_contains( $destination, 'topic_status=trash' ), 'Restore preserves the active view in the redirect.' );
	$assert( 'open' === YoOhw_Support_Database::get_topic_by_id( $topics[0] )['status'] && 'resolved' === YoOhw_Support_Database::get_topic_by_id( $topics[2] )['status'], 'Restoration preserves the topic status.' );
	$assert( 1 === YoOhw_Support_Database::count_replies( $topics[0] ), 'Topic restoration keeps an independently trashed reply hidden.' );
	$reply_action['yoohw_row_action'] = 'restore_reply:' . $reply['id'];
	$assert( 303 === $bulk( $reply_action )[0] && 2 === YoOhw_Support_Database::count_replies( $topics[0] ), 'Restoring a reply makes it visible again.' );

	$moderated_topic = $topics[0];
	$moderated = YoOhw_Support_Database::get_replies( $moderated_topic );
	$other_reply = YoOhw_Support_Database::get_replies( $topics[1] )[0];
	$moderation = [
		'yoohw_reply_action' => 'unapprove:' . $moderated[1]['id'],
		'return_topic'       => (string) $moderated_topic,
		'yoohw_reply_nonce' => wp_create_nonce( 'yoohw_moderate_' . $moderated_topic ),
	];
	$assert( 403 === $bulk( array_merge( $moderation, [ 'yoohw_reply_nonce' => wp_create_nonce( 'bulk-yoohw-support-topics' ) ] ) )[0], 'Topic list nonces cannot moderate replies.' );
	$assert( 403 === $bulk( array_merge( $moderation, [ 'return_topic' => (string) $topics[1] ] ) )[0], 'A moderator nonce cannot be replayed against another topic.' );
	$assert( 303 === $bulk( $moderation )[0] && 1 === YoOhw_Support_Database::count_replies( $moderated_topic ), 'Unapproval hides the selected reply.' );
	$assert( str_contains( $bulk( $moderation )[1], 'yoohw_bulk_count=0' ), 'Replaying an unchanged moderation action has no side effect.' );
	$manager_detail = $read( $detail_query );
	$assert( str_contains( $manager_detail, 'Second reply' ) && str_contains( $manager_detail, 'is-pending">Pending' ), 'Managers see the pending reply and its state.' );
	wp_set_current_user( $viewers['staff'] );
	$assert( ! str_contains( $read( $detail_query ), 'Second reply' ) && ! str_contains( $read( $detail_query ), 'Apply to replies' ), 'Read-only staff cannot see pending replies or moderation controls.' );
	$assert( 403 === $bulk( array_merge( $moderation, [ 'yoohw_reply_nonce' => wp_create_nonce( 'yoohw_moderate_' . $moderated_topic ) ] ) )[0], 'A valid nonce cannot elevate read-only staff.' );
	$reject( array_merge( $detail_query, [ 'reply_editor' => (string) $moderated[1]['id'] ] ), 403 );
	wp_set_current_user( $viewers['owner'] );
	set_query_var( YoOhw_Support_Router::QUERY_VAR_TOPIC, $topic['public_key'] );
	$portal = YoOhw_Support_Controller::render_topic_single();
	$assert( ! str_contains( $portal, 'Second reply' ) && str_contains( $portal, 'id="reply-' . $moderated[0]['id'] . '"' ) && str_contains( $portal, 'id="latest-reply"' ), 'The portal hides the pending reply and retains a latest approved reply target.' );
	set_query_var( YoOhw_Support_Router::QUERY_VAR_TOPIC, '' );
	wp_set_current_user( $viewers['manager'] );
	$bulk_replies = array_merge(
		$moderation,
		[
			'yoohw_reply_action' => 'bulk',
			'yoohw_reply_bulk'   => 'spam',
			'reply_ids'         => array_map( 'strval', [ $moderated[0]['id'], $moderated[1]['id'], $other_reply['id'] ] ),
		]
	);
	$assert( 400 === $bulk( array_merge( $bulk_replies, [ 'reply_ids' => array_fill( 0, 101, '1' ) ] ) )[0], 'Reply bulk selections are bounded.' );
	$assert( 400 === $bulk( array_merge( $bulk_replies, [ 'reply_ids' => [ (string) $moderated[0]['id'], [ 'invalid' ] ] ] ) )[0], 'Malformed selections fail before any moderation write.' );
	$assert( str_contains( $bulk( $bulk_replies )[1], 'yoohw_bulk_count=2' ) && 0 === YoOhw_Support_Database::count_replies( $moderated_topic ), 'Bulk Spam hides eligible replies only within the selected topic.' );
	$assert( 1 === YoOhw_Support_Database::count_replies( $topics[1] ) && 1 === YoOhw_Support_Database::customer_topic_stats( $viewers['owner'] )['replies'], 'Card and profile counts exclude spam without changing another topic.' );
	$assert( str_contains( $bulk( array_merge( $bulk_replies, [ 'yoohw_reply_bulk' => 'unspam' ] ) )[1], 'yoohw_bulk_count=2' ) && 0 === YoOhw_Support_Database::count_replies( $moderated_topic ), 'Not spam moves the replies to Pending instead of publishing them.' );
	$assert( str_contains( $bulk( array_merge( $bulk_replies, [ 'yoohw_reply_bulk' => 'trash' ] ) )[1], 'yoohw_bulk_count=2' ), 'Bulk Trash keeps moderation state separate.' );
	$assert( str_contains( $bulk( array_merge( $bulk_replies, [ 'yoohw_reply_bulk' => 'approve' ] ) )[1], 'yoohw_bulk_count=0' ), 'Approve does not publish trashed replies.' );
	$assert( str_contains( $bulk( array_merge( $bulk_replies, [ 'yoohw_reply_bulk' => 'restore' ] ) )[1], 'yoohw_bulk_count=2' ) && 0 === YoOhw_Support_Database::count_replies( $moderated_topic ), 'Restore returns the replies to their Pending state.' );
	$assert( str_contains( $bulk( array_merge( $bulk_replies, [ 'yoohw_reply_bulk' => 'approve' ] ) )[1], 'yoohw_bulk_count=2' ) && 2 === YoOhw_Support_Database::count_replies( $moderated_topic ), 'Approval makes the two restored replies visible.' );

	$create_reply = [
		'yoohw_reply_action'  => 'create',
		'return_topic'       => (string) $moderated_topic,
		'yoohw_reply_nonce'  => wp_create_nonce( "yoohw_reply_{$moderated_topic}_0" ),
		'yoohw_reply_content'=> '<strong>Support reply from wp-admin</strong>',
	];
	$assert( 400 === $bulk( array_merge( $create_reply, [ 'yoohw_reply_content' => '<p>&nbsp;</p>' ] ) )[0], 'The shared composer rejects empty admin replies.' );
	$assert( 303 === $bulk( $create_reply )[0], 'A manager can add a reply in wp-admin.' );
	$live_replies = YoOhw_Support_Database::get_replies( $moderated_topic );
	$created_reply = end( $live_replies );
	$assert( 'approved' === $created_reply['moderation_status'] && $viewers['manager'] === $created_reply['author_id'], 'The newly visible reply is attributed to the current manager.' );
	$edit_reply = array_merge(
		$create_reply,
		[
			'yoohw_reply_action'  => 'edit:' . $created_reply['id'],
			'yoohw_reply_nonce'   => wp_create_nonce( "yoohw_reply_{$moderated_topic}_{$created_reply['id']}" ),
			'yoohw_reply_content' => 'Updated from wp-admin.',
			'yoohw_reply_version' => hash( 'sha256', $created_reply['content'] ),
		]
	);
	$assert( 403 === $bulk( array_merge( $edit_reply, [ 'yoohw_reply_nonce' => $create_reply['yoohw_reply_nonce'] ] ) )[0], 'A create nonce does not authorize an edit.' );
	$assert( 303 === $bulk( $edit_reply )[0] && 409 === $bulk( $edit_reply )[0], 'An edit saves once and a stale edit cannot overwrite it.' );
	$assert( YoOhw_Support_Database::update_topic_status( $moderated_topic, 'resolved' ), 'Close the fixture for admin reply validation.' );
	$assert( 409 === $bulk( $create_reply )[0], 'Managers cannot reply on resolved topics.' );
	$reject( array_merge( $detail_query, [ 'reply_editor' => 'new' ] ), 409 );

	$row_request = [ 'yoohw_row_action' => 'trash:' . $topics[4], '_wpnonce' => $request['_wpnonce'] ];
	$assert( 303 === $bulk( $row_request )[0] && null === YoOhw_Support_Database::get_topic_by_id( $topics[4] ), 'The individual topic row action is functional.' );

	$edit_topic = YoOhw_Support_Database::get_topic_by_id( $topics[3] );
	$edit_query = [ 'topic_id' => (string) $edit_topic['id'], 'topic_edit' => 'quick' ];
	$quick_html = $read( $edit_query );
	preg_match( '/name="topic_edit_version" value="([a-f0-9]+)"/', $quick_html, $edit_version );
	$assert( isset( $edit_version[1] ) && ! str_contains( $quick_html, 'name="topic_edit_content"' ), 'Quick Edit shows title and category controls without exposing the editor.' );
	$edit_request = [
		'yoohw_topic_edit'     => 'quick',
		'return_topic'        => (string) $edit_topic['id'],
		'topic_edit_version'  => $edit_version[1],
		'topic_edit_title'    => "$token renamed",
		'topic_edit_category' => (string) $category_id,
		'topic_edit_content'  => 'Quick Edit must ignore this body.',
		'_wpnonce'            => wp_create_nonce( 'yoohw_topic_edit_quick_' . $edit_topic['id'] ),
	];
	$assert( 403 === $bulk( array_merge( $edit_request, [ 'yoohw_topic_edit' => 'full' ] ) )[0], 'A Quick Edit nonce cannot update the body.' );
	$assert( 403 === $bulk( array_merge( $edit_request, [ 'return_topic' => (string) $topics[1] ] ) )[0], 'An edit nonce cannot change a different topic.' );
	$assert( 400 === $bulk( array_merge( $edit_request, [ 'topic_edit_category' => (string) PHP_INT_MAX ] ) )[0], 'A missing category is rejected.' );
	$deny_category = static function (): bool { return false; };
	add_filter( 'yoohw_support_topic_category_selectable', $deny_category );
	$assert( 400 === $bulk( $edit_request )[0], 'The existing category selection policy applies to reassignment.' );
	remove_filter( 'yoohw_support_topic_category_selectable', $deny_category );

	foreach ( [ 'staff', 'manager-only', 'owner' ] as $viewer ) {
		wp_set_current_user( $viewers[ $viewer ] );
		$reject( $edit_query, 403 );
		$assert( 403 === $bulk( array_merge( $edit_request, [ '_wpnonce' => wp_create_nonce( 'yoohw_topic_edit_quick_' . $edit_topic['id'] ) ] ) )[0], 'Editing requires both support capabilities.' );
	}
	wp_set_current_user( $viewers['manager'] );
	[ $code, $destination ] = $bulk( $edit_request );
	$renamed = YoOhw_Support_Database::get_topic_by_id( $edit_topic['id'] );
	$assert( 303 === $code && str_contains( $destination, 'yoohw_bulk_result=edited' ) && "$token renamed" === $renamed['title'] && $category_id === $renamed['category_id'], 'Quick Edit changes title and category and redirects to the topic.' );
	$assert( $edit_topic['content'] === $renamed['content'] && $edit_topic['public_key'] === $renamed['public_key'] && $edit_topic['slug'] === $renamed['slug'] && $edit_topic['status'] === $renamed['status'] && $edit_topic['author_id'] === $renamed['author_id'], 'Quick Edit preserves the body, identity and status.' );
	$assert( 409 === $bulk( $edit_request )[0], 'A stale edit form cannot overwrite newer changes.' );
	$stale = $renamed;
	$stale['title'] = strtoupper( $stale['title'] );
	$assert( 0 === YoOhw_Support_Database::edit_topic( $stale, 'Concurrent write', $category_id, null ), 'The conditional write treats case-only differences as conflicts.' );

	$full_html = $read( array_merge( $edit_query, [ 'topic_edit' => 'full' ] ) );
	preg_match( '/name="topic_edit_version" value="([a-f0-9]+)"/', $full_html, $full_version );
	$assert( isset( $full_version[1] ) && str_contains( $full_html, 'name="topic_edit_content"' ), 'Full Edit shows the editor.' );
	$full_request = array_merge(
		$edit_request,
		[
			'yoohw_topic_edit'    => 'full',
			'topic_edit_version' => $full_version[1],
			'topic_edit_content' => '<strong>Edited message</strong>',
			'_wpnonce'           => wp_create_nonce( 'yoohw_topic_edit_full_' . $edit_topic['id'] ),
		]
	);
	$assert( 400 === $bulk( array_merge( $full_request, [ 'topic_edit_content' => '<p>&nbsp;</p>' ] ) )[0], 'The composer rejects an empty edited body.' );
	$assert( 303 === $bulk( $full_request )[0], 'Full Edit saves the body.' );
	$assert( str_contains( YoOhw_Support_Database::get_topic_by_id( $edit_topic['id'] )['content'], '<strong>Edited message</strong>' ), 'The saved body preserves supported formatting.' );
	$reject( [ 'topic_id' => (string) $topics[4], 'topic_edit' => 'quick' ], 403 );
	$assert( 404 === $bulk( array_merge( $edit_request, [ 'return_topic' => (string) $topics[4], '_wpnonce' => wp_create_nonce( 'yoohw_topic_edit_quick_' . $topics[4] ) ] ) )[0], 'A manager cannot update a trashed topic.' );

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
