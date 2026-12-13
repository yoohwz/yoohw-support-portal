<?php
/** Local only. Run WP-CLI with --skip-plugins=yoohw-support-portal. All fixtures roll back. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() || class_exists( 'YoOhw_Support_Center', false ) ) {
	throw new RuntimeException( 'Use Local WP-CLI with the plugin skipped and no persistent object cache.' );
}

$settings = [ 'dedicated_portal_mode' => 'isolated' ];
add_filter( 'pre_option_yoohw_support_portal_settings', static function () use ( &$settings ): array { return $settings; } );
require dirname( __DIR__ ) . '/yoohw-support-portal.php';
yoohw_support_portal_init();

global $wpdb;
$topics_table  = YoOhw_Support_Database::topics_table();
$replies_table = YoOhw_Support_Database::replies_table();
$checks = 0;
$assert = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
foreach ( [ $wpdb->users, $wpdb->usermeta, $wpdb->options, $topics_table, $replies_table ] as $table ) {
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	$assert( 'InnoDB' === $engine, 'Fixtures require existing transactional tables.' );
}
$assert( YoOhw_Support_Database::VERSION === (string) get_option( YoOhw_Support_Database::VERSION_OPTION ), 'Run against a migrated isolated schema.' );
foreach ( [ $topics_table, $replies_table ] as $table ) {
	$assert( '0' === (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE mail_due IS NOT NULL" ), 'Run where no genuine mail events are pending.' );
}

$prefix = 'ysp-mail-' . strtolower( wp_generate_password( 8, false, false ) );
$attempts = [];
$failure = '';
$uncertain = '';
$reenter = false;
$mail_filter = static function ( $result, $mail ) use ( &$attempts, &$failure, &$uncertain, &$reenter, $prefix ) {
	$to = strtolower( (string) $mail['to'] );
	$attempts[] = $to;
	if ( ! str_starts_with( $to, $prefix ) || str_contains( $mail['subject'], 'synthetic private' ) || str_contains( $mail['message'], 'synthetic private' ) ) {
		return null === $result ? false : $result;
	}
	if ( $reenter ) {
		$reenter = false;
		YoOhw_Isolated_Email_Notification::run();
	}
	if ( $to === $uncertain ) {
		throw new RuntimeException( 'Synthetic uncertain transport result.' );
	}
	return $to !== $failure;
};

$advance = static function ( string $table, int $id ) use ( $wpdb ): void {
	$state = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT mail_state FROM {$table} WHERE id = %d", $id ) ), true );
	foreach ( $state['targets'] ?? [] as $key => $target ) {
		$state['targets'][ $key ]['next'] = 0;
	}
	$wpdb->update( $table, [ 'mail_due' => 1, 'mail_state' => wp_json_encode( $state ) ], [ 'id' => $id ] );
};
$topic = static function ( int $user ): int {
	return YoOhw_Support_Database::create_topic( [ 'title' => 'synthetic private topic', 'content' => 'synthetic private body', 'author_id' => $user, 'category_id' => 0 ] );
};
$reply = static function ( int $topic, int $user ): int {
	return YoOhw_Support_Database::create_reply( [ 'topic_id' => $topic, 'author_id' => $user, 'content' => 'synthetic private reply' ] );
};

$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Start isolated email test transaction.' );
add_filter( 'pre_wp_mail', $mail_filter, PHP_INT_MAX, 2 );
try {
	$users = $email = [];
	foreach ( [ 'owner', 'actor', 'staff', 'removed', 'later', 'outsider' ] as $key ) {
		$email[ $key ] = "$prefix-$key@example.invalid";
		$users[ $key ] = wp_insert_user( [ 'user_login' => "$prefix-$key", 'user_email' => $email[ $key ], 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ] );
		$assert( is_int( $users[ $key ] ), 'Create test user.' );
		if ( in_array( $key, [ 'actor', 'staff', 'removed', 'later' ], true ) ) {
			( new WP_User( $users[ $key ] ) )->add_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );
		}
	}

	$id = $topic( $users['owner'] );
	$reply( $id, $users['staff'] );
	$reply( $id, $users['staff'] );
	$reply( $id, $users['removed'] );
	$reply( $id, $users['outsider'] );
	$reply( $id, $users['owner'] );
	$reply( $id, $users['actor'] );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'Disabled defaults do not backfill existing topics or replies.' );

	$admin = "$prefix-admin@example.invalid";
	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, [
		'isolated_email_admin' => '1',
		'isolated_email_admin_recipient' => $admin,
		'isolated_email_owner' => '1',
		'isolated_email_participants' => '1',
	] ), $settings );
	$admin_topic = $topic( $users['owner'] );
	$mail_data = [];
	$capture = static function ( $value, $message ) use ( &$mail_data ) { $mail_data = $message; return $value; };
	add_filter( 'pre_wp_mail', $capture, PHP_INT_MAX - 1, 2 );
	$reenter = true;
	YoOhw_Isolated_Email_Notification::run();
	YoOhw_Isolated_Email_Notification::run();
	remove_filter( 'pre_wp_mail', $capture, PHP_INT_MAX - 1 );
	$assert( [ $admin ] === $attempts, 'New topic sends to the configured administrator only, once across nested and repeated cron runs.' );
	$assert( str_contains( $mail_data['message'], '/support/topics/' ) && ! str_contains( $mail_data['message'] . $mail_data['subject'], 'synthetic private' ), 'Email contains an authenticated portal destination without conversation text.' );
	$assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT mail_state FROM {$topics_table} WHERE id = %d", $admin_topic ) ), 'Terminal events clear recipient state.' );

	$delay_topic = $topic( $users['owner'] );
	$fail_lookup = static function ( string $query ) use ( $topics_table ): string {
		return str_starts_with( $query, "SELECT * FROM {$topics_table} WHERE id =" ) ? 'SELECT * FROM yoohw_missing_email_test_table' : $query;
	};
	$attempts = [];
	$show_errors = $wpdb->suppress_errors( true );
	add_filter( 'query', $fail_lookup );
	try {
		YoOhw_Isolated_Email_Notification::run();
	} finally {
		remove_filter( 'query', $fail_lookup );
		$wpdb->suppress_errors( $show_errors );
	}
	$assert( [] === $attempts && time() < (int) $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$topics_table} WHERE id = %d", $delay_topic ) ), 'A failed source lookup defers the event without calling mail.' );
	$advance( $topics_table, $delay_topic );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [ $admin ] === $attempts, 'An event deferred because of a read error sends after recovery.' );

	$event = $reply( $id, $users['actor'] );
	$failure = $email['staff'];
	$attempts = [];
	( new WP_User( $users['removed'] ) )->remove_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );
	YoOhw_Isolated_Email_Notification::run();
	sort( $attempts );
	$assert( [ $email['owner'], $email['staff'] ] === $attempts, 'Only the owner and an authorized earlier participant are notified. The actor and duplicate posts are excluded.' );
	$now = time();
	$assert( $now + 899 <= (int) $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$replies_table} WHERE id = %d", $event ) ), 'Known failures wait fifteen minutes.' );
	$attempts = [];
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'A scheduled retry cannot send before its due time.' );
	$reply( $id, $users['later'] );
	$wpdb->update( $replies_table, [ 'mail_state' => null, 'mail_due' => null ], [ 'topic_id' => $id, 'author_id' => $users['later'] ] );
	$failure = '';
	$advance( $replies_table, $event );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [ $email['staff'] ] === $attempts, 'Only the failed frozen recipient retries, never a new participant or successful owner.' );

	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, [ 'isolated_email_participants' => '0' ] ), $settings );
	$event = $reply( $id, $users['actor'] );
	$failure = $email['owner'];
	$attempts = [];
	YoOhw_Isolated_Email_Notification::run();
	for ( $i = 0; $i < 3; ++$i ) {
		$advance( $replies_table, $event );
		YoOhw_Isolated_Email_Notification::run();
	}
	YoOhw_Isolated_Email_Notification::run();
	$assert( array_fill( 0, 4, $email['owner'] ) === $attempts, 'One initial failure plus exactly three retries.' );
	$assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$replies_table} WHERE id = %d", $event ) ), 'Exhausted retries are retired.' );

	$reply( $id, $users['actor'] );
	$failure = '';
	$uncertain = $email['owner'];
	$attempts = [];
	YoOhw_Isolated_Email_Notification::run();
	YoOhw_Isolated_Email_Notification::run();
	$assert( [ $email['owner'] ] === $attempts, 'Unknown transport outcome is not retried.' );
	$uncertain = '';

	$event = $reply( $id, $users['actor'] );
	YoOhw_Support_Database::moderate_replies( $id, [ $event ], 'spam' );
	$attempts = [];
	YoOhw_Isolated_Email_Notification::run();
	YoOhw_Support_Database::moderate_replies( $id, [ $event ], 'approve' );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'A hidden reply is suppressed and reapproval does not enqueue it again.' );

	$topic( $users['owner'] );
	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, [ 'isolated_email_admin_recipient' => "$prefix-other-admin@example.invalid" ] ), $settings );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'Changing the admin address prevents delivery of already queued events.' );
	$reply( $id, $users['actor'] );
	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, [ 'dedicated_portal_mode' => 'wordpress' ] ), $settings );
	YoOhw_Isolated_Email_Notification::run();
	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, [ 'dedicated_portal_mode' => 'isolated' ] ), $settings );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'Switching storage modes invalidates queued mail on return.' );

	$event = $reply( $id, $users['actor'] );
	$failure = $email['owner'];
	YoOhw_Isolated_Email_Notification::run();
	$assert( [ $email['owner'] ] === $attempts, 'The original owner was selected before the retry.' );
	$assert( 1 === $wpdb->update( $wpdb->users, [ 'user_email' => "$prefix-changed-owner@example.invalid" ], [ 'ID' => $users['owner'] ] ), 'Change the synthetic owner mailbox between attempts.' );
	$attempts = [];
	$failure = '';
	$advance( $replies_table, $event );
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts, 'A changed owner mailbox suppresses retry instead of retargeting it.' );

	$event = $reply( $id, $users['actor'] );
	$failure = "$prefix-changed-owner@example.invalid";
	YoOhw_Isolated_Email_Notification::run();
	$state = json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT mail_state FROM {$replies_table} WHERE id = %d", $event ) ), true );
	$state['targets'][0]['status'] = 'claimed';
	$assert( 1 === $wpdb->update( $replies_table, [ 'mail_due' => 1, 'mail_state' => wp_json_encode( $state ) ], [ 'id' => $event ] ), 'Simulate a persisted claim left by an interrupted worker.' );
	$attempts = [];
	YoOhw_Isolated_Email_Notification::run();
	$assert( [] === $attempts && null === $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$replies_table} WHERE id = %d", $event ) ), 'An abandoned in-flight claim retires without another send.' );

	WP_CLI::success( "isolated-notification-delivery: $checks checks" );
} finally {
	$wpdb->query( 'ROLLBACK' );
	remove_filter( 'pre_wp_mail', $mail_filter, PHP_INT_MAX );
}
