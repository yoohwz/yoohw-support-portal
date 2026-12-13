<?php
/** Run on a Local isolated site with real InnoDB tables and mysqli async support. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! YoOhw_Support_Settings::uses_isolated_storage()
	|| ! YoOhw_Support_Database::isolated_tables_are_transactional() || ! YoOhw_Support_Database::data_tools_policy() ) {
	throw new RuntimeException( 'Use the migrated candidate on a dedicated Local isolated test site.' );
}
$settings = YoOhw_Support_Settings::get();
if ( $settings['isolated_email_admin'] || $settings['isolated_email_owner'] || $settings['isolated_email_participants']
	|| $settings['isolated_auto_resolve_hours'] || $settings['isolated_email_followup_hours'] ) {
	throw new RuntimeException( 'Use a Local site with mail and lifecycle automation disabled.' );
}
global $wpdb;
$policy = YoOhw_Support_Database::data_tools_policy();
$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$connection = $second->dbh;
$topics = [];
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$ready = static function ( int $seconds, int $micros ) use ( $connection ): int {
	$read = $error = $reject = [ $connection ];
	return mysqli_poll( $read, $error, $reject, $seconds, $micros );
};
$capture = static function ( callable $callback ): string {
	$sql = '';
	$intercept = static function ( string $query ) use ( &$sql ): string {
		if ( 0 !== strpos( $query, 'UPDATE ' ) ) {
			return $query;
		}
		$sql = $query;
		return 'SELECT 1';
	};
	add_filter( 'query', $intercept );
	try {
		$callback();
	} finally {
		remove_filter( 'query', $intercept );
	}
	return $sql;
};
try {
	foreach ( [ 'READ COMMITTED', 'REPEATABLE READ' ] as $isolation ) {
		$assert( false !== $wpdb->query( "SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}" ), 'Set main connection isolation.' );
		$assert( false !== $second->query( "SET SESSION TRANSACTION ISOLATION LEVEL {$isolation}" ), 'Set second connection isolation.' );
		foreach ( [ 'topic', 'reply' ] as $scope ) {
			foreach ( [ 'restore', 'claim' ] as $winner ) {
				$topic = YoOhw_Support_Database::create_topic( [ 'title' => 'Synthetic purge race', 'author_id' => 0 ] );
				$assert( is_int( $topic ), 'Create an isolated topic.' );
				$topics[] = $topic;
				$parent = 'topic' === $scope ? 0 : $topic;
				$id = $parent ? YoOhw_Support_Database::create_reply( [ 'topic_id' => $parent ] ) : $topic;
				$assert( is_int( $id ), 'Create the race target.' );
				$move = static function ( bool $trash ) use ( $parent, $id ): int {
					return $parent ? YoOhw_Support_Database::update_reply_trash( $parent, $id, $trash ) : YoOhw_Support_Database::update_topics_trash( [ $id ], $trash );
				};
				$assert( 1 === $move( true ), 'Move synthetic row to Trash.' );
				$targets = YoOhw_Support_Database::trash_targets( $parent, $id, YoOhw_Support_Database::trash_cutoff() );
				$stamp = $targets[0]['trashed_at'];
				$claim = static function () use ( $parent, $id, $stamp, $policy ): int {
					return YoOhw_Support_Database::claim_purge( $parent, $id, $stamp, $policy );
				};
				$other_sql = 'restore' === $winner ? $capture( $claim ) : $capture( static function () use ( $move ) { $move( false ); } );

				$wpdb->query( 'START TRANSACTION' );
				$assert( 1 === ( 'restore' === $winner ? $move( false ) : $claim() ), 'Perform the winning write.' );
				$assert( mysqli_query( $connection, $other_sql, MYSQLI_ASYNC ), 'Start the competing write on a separate connection.' );
				$assert( 0 === $ready( 0, 250000 ), 'The second write waits for the row lock.' );
				$wpdb->query( 'COMMIT' );
				$assert( $ready( 5, 0 ) > 0 && mysqli_reap_async_query( $connection ) && 0 === mysqli_affected_rows( $connection ), 'After lock release, the competing write finds no eligible row.' );
				$pending = YoOhw_Support_Database::claimed_purge( $parent, $id, $stamp );
				$assert( 'claim' === $winner ? count( $pending ) === 1 : [] === $pending, 'Only a winning claim authorizes file cleanup.' );
			}
			WP_CLI::log( "isolated-purge-concurrency-ok: {$scope}, {$isolation}, both orders" );
		}
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	mysqli_close( $connection );
	foreach ( $topics as $topic ) {
		$wpdb->delete( YoOhw_Support_Database::replies_table(), [ 'topic_id' => $topic ] );
		$wpdb->delete( YoOhw_Support_Database::topics_table(), [ 'id' => $topic ] );
	}
}
