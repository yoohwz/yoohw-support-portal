<?php
/** Local WP-CLI with the plugin skipped. Requires mysqli async and removes only its own committed fixtures. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || class_exists( 'YoOhw_Support_Center', false ) ) {
	throw new RuntimeException( 'Use Local WP-CLI with the plugin skipped.' );
}
require dirname( __DIR__ ) . '/yoohw-support-portal.php';
yoohw_support_portal_init();
$settings = YoOhw_Support_Settings::get();
if ( ! YoOhw_Support_Settings::uses_isolated_storage()
	|| $settings['isolated_email_admin'] || $settings['isolated_email_owner'] || $settings['isolated_email_participants']
	|| $settings['isolated_auto_resolve_hours'] || $settings['isolated_email_followup_hours'] ) {
	throw new RuntimeException( 'Use an isolated Local site with notifications and lifecycle automation disabled.' );
}
YoOhw_Support_Database::maybe_upgrade();

global $wpdb;
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$connection = $other->dbh;
$snapshot = maybe_serialize( get_option( YoOhw_Support_Settings::OPTION_NAME ) );
$topic_table = YoOhw_Support_Database::topics_table();
$reply_table = YoOhw_Support_Database::replies_table();
$topics = [];
$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$topic = static function () use ( &$topics, $check ): int {
	$id = YoOhw_Support_Database::create_topic( [ 'title' => 'Synthetic concurrency test', 'author_id' => 0 ] );
	$check( is_int( $id ), 'Create a topic fixture.' );
	$topics[] = $id;
	return $id;
};
$reply = static function ( int $id ) use ( $check ): void {
	$check( is_int( YoOhw_Support_Database::create_reply( [ 'topic_id' => $id, 'author_id' => 0, 'content' => 'Synthetic concurrency test' ] ) ), 'Create a reply fixture.' );
};
$ready = static function ( int $secs, int $micros ) use ( $connection ): int {
	$read = $errors = $reject = [ $connection ];
	return mysqli_poll( $read, $errors, $reject, $secs, $micros );
};
$resolve = static function ( int $id, array $row ) use ( $snapshot ): bool {
	return YoOhw_Support_Database::apply_lifecycle( $id, $row, 'resolve', current_time( 'mysql', true ), $snapshot );
};

try {
	foreach ( [ 'READ COMMITTED', 'REPEATABLE READ' ] as $level ) {
		$check( false !== $wpdb->query( "SET SESSION TRANSACTION ISOLATION LEVEL {$level}" ), 'Set primary session isolation.' );
		$check( false !== $other->query( "SET SESSION TRANSACTION ISOLATION LEVEL {$level}" ), 'Set secondary session isolation.' );
		$id = $topic();
		$reply( $id );
		$stale = YoOhw_Support_Database::lifecycle_latest( $id );
		$wpdb->query( 'START TRANSACTION' );
		$reply( $id );
		$check( ! $resolve( $id, $stale ), 'Same-session latest check sees the new reply.' );
		$close_sql = $wpdb->last_query;
		$check( mysqli_query( $connection, $close_sql, MYSQLI_ASYNC ), 'Start an independent close.' );
		$check( 0 === $ready( 0, 250000 ), 'Close waits for the uncommitted insert.' );
		$wpdb->query( 'COMMIT' );
		$check( $ready( 5, 0 ) > 0 && mysqli_reap_async_query( $connection ) && 0 === mysqli_affected_rows( $connection ), 'Close skips a superseded candidate.' );
		$check( 'open' === YoOhw_Support_Database::get_topic_by_id( $id )['status'], 'The winning reply leaves the topic open.' );

		$id = $topic();
		$reply( $id );
		$latest = YoOhw_Support_Database::lifecycle_latest( $id );
		$wpdb->query( 'START TRANSACTION' );
		$reply( $id );
		$insert_sql = $wpdb->last_query;
		$wpdb->query( 'ROLLBACK' );
		$wpdb->query( 'START TRANSACTION' );
		$check( $resolve( $id, $latest ), 'Close holds the parent lock.' );
		$check( mysqli_query( $connection, $insert_sql, MYSQLI_ASYNC ), 'Start an independent insert.' );
		$check( 0 === $ready( 0, 250000 ), 'Reply waits for the uncommitted close.' );
		$wpdb->query( 'COMMIT' );
		$check( $ready( 5, 0 ) > 0 && mysqli_reap_async_query( $connection ) && 0 === mysqli_affected_rows( $connection ), 'A concurrent reply cannot insert after close wins.' );
		$check( 'resolved' === YoOhw_Support_Database::get_topic_by_id( $id )['status'], 'The winning close leaves the topic resolved.' );
		WP_CLI::log( "isolated-lifecycle-concurrency-ok: {$level}, both orders" );
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	mysqli_close( $connection );
	foreach ( $topics as $id ) {
		$wpdb->delete( $reply_table, [ 'topic_id' => $id ] );
		$wpdb->delete( $topic_table, [ 'id' => $id ] );
	}
}
