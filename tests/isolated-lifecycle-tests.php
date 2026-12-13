<?php
/** Local only. Run with WP-CLI --skip-plugins=yoohw-support-portal. All fixtures roll back. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() || class_exists( 'YoOhw_Support_Center', false ) ) {
	throw new RuntimeException( 'Use Local WP-CLI with the plugin skipped and no persistent object cache.' );
}

require dirname( __DIR__ ) . '/yoohw-support-portal.php';
yoohw_support_portal_init();
if ( ! class_exists( 'YoOhw_Isolated_Lifecycle', false ) ) {
	throw new RuntimeException( 'Use an isolated Local site.' );
}
YoOhw_Support_Database::maybe_upgrade();

global $wpdb;
$topics  = YoOhw_Support_Database::topics_table();
$replies = YoOhw_Support_Database::replies_table();
$option  = YoOhw_Support_Settings::OPTION_NAME;
$saved   = get_option( $option );
$checks  = 0;
$assert  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};

foreach ( [ $wpdb->options, $wpdb->users, $wpdb->usermeta, $topics, $replies ] as $table ) {
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	$assert( 'InnoDB' === $engine, 'Fixtures require transactional tables.' );
}

$prefix   = 'ysp-lifecycle-' . strtolower( wp_generate_password( 8, false, false ) );
$mail     = [];
$result   = true;
$reenter  = true;
$intercept = static function ( $pre, array $message ) use ( &$mail, &$result, &$reenter ) {
	$mail[] = $message;
	if ( $reenter ) {
		$reenter = false;
		YoOhw_Isolated_Lifecycle::run();
	}
	if ( null === $result ) {
		throw new RuntimeException( 'Simulated uncertain delivery.' );
	}
	return $result;
};
$settings = array_merge( $saved, [
	'dedicated_portal_mode' => 'isolated',
	'working_days' => [ 1, 3 ],
	'auto_resolve_hours' => 72,
	'isolated_show_working_days' => '0',
	'isolated_working_days' => range( 0, 6 ),
	'isolated_auto_resolve_hours' => 0,
	'isolated_email_admin_recipient' => "$prefix-team@example.invalid",
	'isolated_email_admin' => '0',
	'isolated_email_owner' => '0',
	'isolated_email_participants' => '0',
	'isolated_email_followup_hours' => 0,
	'isolated_email_close_hours' => 0,
] );
$save = static function ( array $changes, ?callable $before_write = null ) use ( &$settings, $wpdb, $option ): void {
	$settings = YoOhw_Support_Email_Settings::prepare_update( array_merge( $settings, $changes ), $settings );
	if ( $before_write ) {
		$before_write();
	}
	if ( false === $wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $settings ) ], [ 'option_name' => $option ] ) ) {
		throw new RuntimeException( $wpdb->last_error );
	}
	YoOhw_Support_Email_Settings::isolated_settings( true );
};
$topic = static function ( int $owner ) use ( $assert ): int {
	$id = YoOhw_Support_Database::create_topic( [ 'title' => 'private-fixture', 'content' => 'private-fixture', 'author_id' => $owner ] );
	$assert( is_int( $id ), 'Create a topic fixture.' );
	return $id;
};
$time = static function ( int $id, int $hours ) use ( $wpdb, $replies ): void {
	$wpdb->update( $replies, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) ], [ 'id' => $id ] );
};
$reply = static function ( int $topic, int $author, int $hours = 0 ) use ( $assert, $time ): int {
	$id = YoOhw_Support_Database::create_reply( [ 'topic_id' => $topic, 'author_id' => $author, 'content' => 'private-fixture' ] );
	$assert( is_int( $id ), 'Create a reply fixture.' );
	$time( $id, $hours );
	return $id;
};
$status = static function ( int $topic ): string {
	return YoOhw_Support_Database::get_topic_by_id( $topic, true )['status'];
};
$run = [ 'YoOhw_Isolated_Lifecycle', 'run' ];
$original_user = get_current_user_id();
$assert( false !== $wpdb->query( 'START TRANSACTION' ), 'Begin fixture transaction.' );
add_filter( 'pre_wp_mail', $intercept, PHP_INT_MAX, 2 );
try {
	$wpdb->query( "UPDATE {$topics} SET trashed_at = '2000-01-01 00:00:00' WHERE trashed_at IS NULL" );
	$save( [] );
	$users = [];
	foreach ( [ 'owner', 'staff', 'revoked_manage', 'revoked_view' ] as $role ) {
		$users[ $role ] = wp_insert_user( [ 'user_login' => "$prefix-$role", 'user_pass' => wp_generate_password(), 'user_email' => "$prefix-$role@example.invalid", 'role' => 'subscriber' ] );
		$assert( is_int( $users[ $role ] ), 'Create synthetic user.' );
		$user = new WP_User( $users[ $role ] );
		$user->add_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );
		$user->add_cap( YoOhw_Support_Capabilities::MANAGE_TOPICS );
	}
	$owner = $users['owner'];
	$staff = $users['staff'];
	$old = $topic( $owner );
	$reply( $old, $owner, 2 );
	$run();
	$assert( [] === $mail && 'open' === $status( $old ), 'Disabled settings have no lifecycle effects.' );
	$transition = $topic( $owner );
	$save( [ 'isolated_email_followup_hours' => 1, 'isolated_email_close_hours' => 2 ], static function () use ( $reply, $transition, $owner ): void {
		$reply( $transition, $owner, 2 );
	} );
	$transition_reply = YoOhw_Support_Database::lifecycle_latest( $transition );
	$assert( ! empty( $settings['isolated_reminder_generation']['followup'] )
		&& $transition_reply && null === $transition_reply['lifecycle_followup_claim'], 'A reply written before enable is saved does not get a generation.' );
	$warning_transition = $topic( $owner );
	$save( [ 'isolated_auto_resolve_hours' => 4 ], static function () use ( $reply, $warning_transition, $staff ): void {
		$reply( $warning_transition, $staff, 3 );
	} );
	$transition_reply = YoOhw_Support_Database::lifecycle_latest( $warning_transition );
	$assert( ! empty( $settings['isolated_reminder_generation']['close'] )
		&& $transition_reply && null === $transition_reply['lifecycle_close_claim'], 'Saving auto-resolve only enables closing warnings for replies created under the new policy.' );
	$clean = YoOhw_Support_Settings::sanitize( [ '_tab' => 'general', 'isolated_working_days' => [ '', '6', '0', '6' ], 'isolated_show_working_days' => '1', 'working_days' => [ 5 ] ] );
	$assert( [ 0, 6 ] === $clean['isolated_working_days'] && '1' === $clean['isolated_show_working_days'] && [ 1, 3 ] === $clean['working_days'], 'General validates isolated weekdays separately.' );
	$clean = YoOhw_Support_Settings::sanitize( [ '_tab' => 'emails', 'isolated_email_close_hours' => 4 ] );
	$assert( 2 === $clean['isolated_email_close_hours'], 'A closing warning must precede auto-resolve.' );

	$waiting = $topic( $owner );
	$reply( $waiting, $owner, 2 );
	$warning = $topic( $owner );
	$reply( $warning, $staff, 3 );
	$expired = $topic( $owner );
	$reply( $expired, $staff, 5 );
	$trashed = $topic( $owner );
	$reply( $trashed, $staff, 6 );
	YoOhw_Support_Database::update_topics_trash( [ $trashed ], true );
	$guarded = $topic( $owner );
	$reply( $guarded, $staff, 8 );
	$pending = $reply( $guarded, $staff, 6 );
	YoOhw_Support_Database::moderate_replies( $guarded, [ $pending ], 'unapprove' );
	$reply_in_trash = $reply( $guarded, $staff, 6 );
	YoOhw_Support_Database::update_reply_trash( $guarded, $reply_in_trash, true );
	$latest_customer = $reply( $guarded, $owner, 0 );
	$revoked_manage = $topic( $owner );
	$reply( $revoked_manage, $users['revoked_manage'], 8 );
	( new WP_User( $users['revoked_manage'] ) )->remove_cap( YoOhw_Support_Capabilities::MANAGE_TOPICS );
	$revoked_view = $topic( $owner );
	$reply( $revoked_view, $users['revoked_view'], 8 );
	( new WP_User( $users['revoked_view'] ) )->remove_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );

	$today = (int) wp_date( 'w' );
	$save( [ 'isolated_working_days' => array_values( array_diff( range( 0, 6 ), [ $today ] ) ) ] );
	$run();
	$assert( [] === $mail && 'open' === $status( $expired ), 'Days off pause both transport and auto-resolve.' );
	$save( [ 'isolated_working_days' => range( 0, 6 ) ] );
	$run();
	$assert( [ "$prefix-team@example.invalid", "$prefix-owner@example.invalid" ] === array_column( $mail, 'to' ), 'The owner counts as customer even with staff capabilities. Revoked staff replies and late warnings send nothing.' );
	foreach ( $mail as $message ) {
		$assert( strpos( $message['message'], '/support/topics/' ) !== false && strpos( $message['message'] . $message['subject'], 'private-fixture' ) === false, 'Reminders carry a generic portal URL and no conversation data.' );
	}
	$assert( 'resolved' === $status( $expired ) && 'open' === $status( $guarded ) && 'open' === $status( $trashed ) && 'open' === $status( $revoked_manage ) && 'open' === $status( $revoked_view ), 'Only eligible active staff conversations resolve.' );
	$assert( is_wp_error( YoOhw_Support_Database::create_reply( [ 'topic_id' => $expired, 'author_id' => $owner ] ) ), 'A resolved topic rejects new replies.' );
	$run();
	$assert( 2 === count( $mail ), 'Successful reminders are deduped across repeated and nested runs.' );

	$stale = $topic( $owner );
	$reply( $stale, $staff, 8 );
	$candidate = YoOhw_Support_Database::lifecycle_latest( $stale );
	$stale_customer = $reply( $stale, $owner, 8 );
	$wpdb->update( $replies, [ 'created_at' => $candidate['created_at'] ], [ 'id' => $stale_customer ] );
	$assert( (int) YoOhw_Support_Database::lifecycle_latest( $stale )['id'] === $stale_customer, 'The higher reply ID breaks a same-second tie.' );
	$assert( ! YoOhw_Support_Database::apply_lifecycle( $stale, $candidate, 'resolve', current_time( 'mysql', true ), maybe_serialize( $settings ) ), 'Atomic close rejects a superseded candidate.' );
	YoOhw_Support_Database::update_reply_trash( $stale, $stale_customer, true );
	$old_policy = maybe_serialize( $settings );
	$save( [ 'isolated_auto_resolve_hours' => 0 ] );
	$assert( ! YoOhw_Support_Database::apply_lifecycle( $stale, $candidate, 'resolve', current_time( 'mysql', true ), $old_policy ), 'Atomic close rejects a stale saved policy.' );
	$save( [ 'isolated_auto_resolve_hours' => 4 ] );
	$run();
	$assert( 'resolved' === $status( $stale ), 'Only approved, non-trashed replies drive auto-resolve.' );
	YoOhw_Support_Database::update_topic_status( $stale, 'open' );
	YoOhw_Support_Database::update_reply_trash( $stale, $stale_customer, false );
	$time( $latest_customer, 5 );
	$run();
	$assert( 'open' === $status( $stale ), 'Reopen ignores prior activity even if an old reply is restored.' );
	$reply( $stale, $staff, 4 );
	$run();
	$assert( 'resolved' === $status( $stale ), 'New staff activity after reopening arms auto-resolve again.' );

	$failed = $topic( $owner );
	$reply( $failed, $owner, 2 );
	$result = false;
	$mail = [];
	$run();
	$assert( [ "$prefix-team@example.invalid" ] === array_column( $mail, 'to' ), 'Known false transport result is attempted once in a pass.' );
	$result = true;
	$run();
	$run();
	$assert( 2 === count( $mail ), 'Known failure can retry, and accepted retry is not duplicated.' );
	$unknown = $topic( $owner );
	$reply( $unknown, $owner, 2 );
	$result = null;
	$run();
	$result = true;
	$run();
	$assert( 3 === count( $mail ), 'An uncertain outcome is never replayed.' );

	$fresh = $topic( $owner );
	$reply( $fresh, $staff, 6 );
	$previous_mode = $topic( $owner );
	$reply( $previous_mode, $owner, 2 );
	$save( [ 'dedicated_portal_mode' => 'wordpress' ] );
	$run();
	$assert( 'open' === $status( $fresh ) && 3 === count( $mail ), 'A stale isolated worker is inert in native mode.' );
	$save( [ 'dedicated_portal_mode' => 'isolated' ] );
	$run();
	$assert( 'resolved' === $status( $fresh ) && 3 === count( $mail ), 'Returning to isolated mode can resolve old topics and does not backfill reminders.' );

	$interrupted = $topic( $owner );
	$reply( $interrupted, $staff, 3 );
	$lookups = 0;
	$interrupt = static function ( string $sql ) use ( &$lookups, $interrupted, $reply, $owner ): string {
		if ( false !== strpos( $sql, 'SELECT t.author_id AS owner_id' ) && false !== strpos( $sql, "WHERE t.id = {$interrupted} " ) && 2 === ++$lookups ) {
			$reply( $interrupted, $owner );
		}
		return $sql;
	};
	add_filter( 'query', $interrupt );
	try {
		$run();
	} finally {
		remove_filter( 'query', $interrupt );
	}
	$assert( 2 === $lookups && 3 === count( $mail ) && 'open' === $status( $interrupted ), 'A reply published after the claim cancels the stale closing warning.' );

	$save( [ 'isolated_show_working_days' => '1', 'isolated_working_days' => [ 1, 3 ] ] );
	wp_set_current_user( $staff );
	$assert( false !== strpos( YoOhw_Support_Controller::render_topic_form(), 'yoohw-working-days' ), 'The isolated new-topic form can display working days.' );
	WP_CLI::log( "isolated-lifecycle-ok: $checks checks; synthetic mail intercepted" );
} finally {
	wp_set_current_user( $original_user );
	$wpdb->query( 'ROLLBACK' );
	YoOhw_Support_Email_Settings::isolated_settings( true );
	remove_filter( 'pre_wp_mail', $intercept, PHP_INT_MAX );
}
