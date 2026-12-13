<?php
/** Local-only end-to-end test. Run against an isolated test site whose existing Trash is empty. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! YoOhw_Support_Settings::uses_isolated_storage()
	|| ! preg_match( '/\.local$/', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) || ! class_exists( 'YoOhw_Isolated_Attachments' ) ) {
	throw new RuntimeException( 'Use a dedicated isolated .local test site running the candidate.' );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once dirname( __DIR__ ) . '/inc/class-yoohw-isolated-data-tools.php';
global $wpdb;
$topics_table = YoOhw_Support_Database::topics_table();
$replies_table = YoOhw_Support_Database::replies_table();
foreach ( [ $topics_table, $replies_table ] as $table ) {
	if ( '0' !== (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE trashed_at IS NOT NULL" ) ) {
		throw new RuntimeException( 'Existing Trash must be empty before starting this test.' );
	}
}
$policy = YoOhw_Support_Database::data_tools_policy();
if ( ! $policy || ! YoOhw_Support_Database::isolated_tables_are_transactional() ) {
	throw new RuntimeException( 'Use a migrated InnoDB test site.' );
}
$settings = YoOhw_Support_Settings::get();
foreach ( [ 'isolated_email_admin', 'isolated_email_owner', 'isolated_email_participants', 'isolated_auto_resolve_hours', 'isolated_email_followup_hours' ] as $key ) {
	if ( ! empty( $settings[ $key ] ) ) {
		throw new RuntimeException( 'Use a test site with isolated mail and lifecycle automation off.' );
	}
}

$checks = 0;
$assert = static function ( bool $condition, string $message ) use ( &$checks ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$users = $tokens = $cookies = $topics = $files = [];
$prefix = 'synthetic-purge-' . wp_generate_password( 9, false, false );
$directory = YoOhw_Support_Private_Storage::isolated_directory( true, true );
$assert( ! is_wp_error( $directory ), 'Private directory ready.' );

$http = static function ( string $url, string $cookie = '', ?array $post = null ): array {
	$headers = [];
	$handle = curl_init( $url );
	curl_setopt_array( $handle, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_COOKIE => $cookie,
		CURLOPT_TIMEOUT => 30,
		CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( &$headers ): int {
			$parts = explode( ':', $line, 2 );
			if ( count( $parts ) === 2 ) {
				$headers[ strtolower( $parts[0] ) ] = trim( $parts[1] );
			}
			return strlen( $line );
		},
	] );
	if ( null !== $post ) {
		curl_setopt( $handle, CURLOPT_POSTFIELDS, http_build_query( $post ) );
	}
	$body = curl_exec( $handle );
	if ( false === $body ) {
		throw new RuntimeException( curl_error( $handle ) );
	}
	return [ curl_getinfo( $handle, CURLINFO_HTTP_CODE ), $headers, $body ];
};
$cookie_for = static function ( int $id ) use ( &$tokens ): string {
	$expires = time() + HOUR_IN_SECONDS;
	$token = WP_Session_Tokens::get_instance( $id )->create( $expires );
	$tokens[ $id ] = $token;
	return AUTH_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'auth', $token ) . '; '
		. SECURE_AUTH_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'secure_auth', $token ) . '; '
		. LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'logged_in', $token );
};
$nonce_for = static function ( int $user, string $action ) use ( &$tokens ): string {
	wp_set_current_user( $user );
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $tokens[ $user ] );
	return wp_create_nonce( $action );
};
$confirmation_url = static function ( string $scope, int $topic = 0, int $reply = 0 ): string {
	return add_query_arg( [
		'page' => 'yoohw-support-topics', 'confirm_purge' => $scope, 'purge_topic' => $topic, 'purge_reply' => $reply,
	], admin_url( 'admin.php' ) );
};
$confirmation = static function ( string $url ) use ( $http, &$cookies, $assert ): array {
	[ $code, , $html ] = $http( $url, $cookies['manager'] );
	$assert( 200 === $code && false !== strpos( $html, 'This action cannot be undone.' ), 'A server-rendered irreversible-action confirmation is shown.' );
	$dom = new DOMDocument();
	$dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET );
	$xpath = new DOMXPath( $dom );
	$data = [];
	foreach ( $xpath->query( '//form[input[@name="action" and @value="yoohw_isolated_purge"]]/input[@type="hidden"]' ) as $field ) {
		$data[ $field->getAttribute( 'name' ) ] = $field->getAttribute( 'value' );
	}
	$data['purge_confirmed'] = '1';
	$assert( ! empty( $data['_wpnonce'] ) && ! empty( $data['purge_stamp'] ), 'Confirmation POST contains a bound nonce and Trash timestamp.' );
	return $data;
};
$topic = static function ( string $name, array $manifest = [] ) use ( &$topics, &$users, $prefix, $assert ): int {
	$id = YoOhw_Support_Database::create_topic( [ 'title' => "$prefix $name", 'content' => 'Topic <strong>fixture</strong>.', 'author_id' => $users['customer'], 'private_files' => $manifest ] );
	$assert( is_int( $id ), 'Create a synthetic topic.' );
	$topics[] = $id;
	return $id;
};
$reply = static function ( int $topic, string $body, array $manifest = [] ) use ( &$users, $assert ): int {
	$id = YoOhw_Support_Database::create_reply( [ 'topic_id' => $topic, 'author_id' => $users['customer'], 'content' => $body, 'private_files' => $manifest ] );
	$assert( is_int( $id ), 'Create a synthetic reply.' );
	return $id;
};
$fixture_file = static function ( bool $symlink = false ) use ( &$files, $directory, $assert ): array {
	$key = str_replace( '-', '', wp_generate_uuid4() );
	$path = "$directory/$key";
	if ( $symlink ) {
		$assert( symlink( ABSPATH . 'wp-includes/version.php', $path ), 'Make a synthetic invalid file entry.' );
	} else {
		$assert( false !== file_put_contents( $path, 'Synthetic private fixture' ), 'Create synthetic private bytes.' );
	}
	$files[] = $path;
	return [ $key => [ 'name' => 'fixture.zip', 'mime' => 'application/zip', 'size' => 25 ] ];
};
$export = static function ( int $user ) use ( $nonce_for ): array {
	return [
		'action' => YoOhw_Isolated_Data_Tools::EXPORT_ACTION,
		'_wpnonce' => $nonce_for( $user, YoOhw_Isolated_Data_Tools::EXPORT_ACTION ),
	];
};
$endpoint = admin_url( 'admin-post.php' );
$native_media = 0;
try {
	foreach ( [
		'customer' => [],
		'viewer' => [ YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ],
		'manager' => [ YoOhw_Support_Capabilities::VIEW_ALL_TOPICS, YoOhw_Support_Capabilities::MANAGE_TOPICS ],
		'exporter' => [ YoOhw_Support_Capabilities::VIEW_ALL_TOPICS, YoOhw_Support_Capabilities::EXPORT_TOPICS ],
	] as $name => $caps ) {
		$id = wp_insert_user( [ 'user_login' => "$prefix-$name", 'user_pass' => wp_generate_password(), 'user_email' => "$prefix-$name@example.invalid", 'role' => 'contributor' ] );
		$assert( is_int( $id ), 'Create synthetic account.' );
		$users[ $name ] = $id;
		foreach ( $caps as $cap ) {
			( new WP_User( $id ) )->add_cap( $cap );
		}
		$cookies[ $name ] = $cookie_for( $id );
	}
	$root = $topic( 'main' );
	$other = $topic( 'other' );
	$trashed = $reply( $root, 'Reply already in scope.' );
	$deleted_later = $reply( $root, 'Reply moved after confirmation.' );
	$pending = $reply( $root, 'Pending reply for export.' );
	$spam = $reply( $root, 'Spam reply for export.' );
	$outside = $reply( $other, 'Outside reply Trash.' );
	YoOhw_Support_Database::moderate_replies( $root, [ $pending ], 'unapprove' );
	YoOhw_Support_Database::moderate_replies( $root, [ $spam ], 'spam' );
	YoOhw_Support_Database::update_reply_trash( $root, $trashed, true );
	YoOhw_Support_Database::update_reply_trash( $other, $outside, true );

	$assert( 403 === $http( $endpoint, $cookies['viewer'], $export( $users['viewer'] ) )[0], 'A view-only nonce does not grant export.' );
	$assert( 403 === $http( $endpoint, $cookies['manager'], $export( $users['manager'] ) )[0], 'Support manager does not automatically have bulk export.' );
	$assert( 403 === $http( $endpoint, $cookies['exporter'], [ 'action' => YoOhw_Isolated_Data_Tools::EXPORT_ACTION ] )[0], 'An authorized exporter still requires a nonce.' );
	[ $code, $headers, $json ] = $http( $endpoint, $cookies['exporter'], $export( $users['exporter'] ) );
	$payload = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
	$assert( 200 === $code && 'application/json; charset=UTF-8' === $headers['content-type']
		&& false !== strpos( $headers['cache-control'], 'no-store' ) && ! empty( $payload['complete'] ), 'Export is a complete, private JSON download.' );
	$rows = array_column( $payload['topics'], null, 'id' );
	$messages = array_column( $rows[ $root ]['replies'], null, 'id' );
	$assert( isset( $messages[ $trashed ]['trashed_at'] ) && 'pending' === $messages[ $pending ]['moderation_status']
		&& 'spam' === $messages[ $spam ]['moderation_status'] && ! isset( $messages[ $outside ] ), 'Export includes the correct linked visibility states.' );
	$assert( ! isset( $rows[ $root ]['public_key'], $rows[ $root ]['attachment_ids'], $rows[ $root ]['mail_state'] )
		&& ! isset( $messages[ $pending ]['author_email'] ), 'The export does not include internal fields or account email fields.' );
	$read_failure = static function ( string $query ): string {
		return false !== strpos( $query, 'SELECT r.id, r.author_id, r.content' ) ? '' : $query;
	};
	$nonce_for( $users['exporter'], YoOhw_Isolated_Data_Tools::EXPORT_ACTION );
	add_filter( 'query', $read_failure );
	ob_start();
	try {
		YoOhw_Isolated_Data_Tools::write_export();
		$incomplete = json_decode( ob_get_contents(), true, 512, JSON_THROW_ON_ERROR );
		$assert( false === $incomplete['complete'], 'A read failure with no error string still emits valid incomplete JSON.' );
	} finally {
		ob_end_clean();
		remove_filter( 'query', $read_failure );
	}

	[ , , $wrong_parent ] = $http( $confirmation_url( 'reply', $other, $trashed ), $cookies['manager'] );
	$assert( false !== strpos( $wrong_parent, 'There are no matching items' ) && false === strpos( $wrong_parent, 'name="purge_confirmed"' ), 'A reply cannot be confirmed under the wrong parent.' );
	[ , , $viewer ] = $http( $confirmation_url( 'replies', $root ), $cookies['viewer'] );
	$assert( false !== strpos( $viewer, 'You are not allowed' ) && false === strpos( $viewer, 'name="purge_confirmed"' ), 'A view-only account cannot open a delete confirmation.' );
	[ , , $active ] = $http( $confirmation_url( 'reply', $root, $deleted_later ), $cookies['manager'] );
	$assert( false !== strpos( $active, 'There are no matching items' ) && false === strpos( $active, 'name="purge_confirmed"' ), 'An active reply cannot be confirmed for deletion.' );
	$confirm = $confirmation( $confirmation_url( 'replies', $root ) );
	$assert( 403 === $http( $endpoint, $cookies['exporter'], $confirm )[0], 'Exporter without Manage topics cannot delete.' );
	$assert( 400 === $http( $endpoint, $cookies['manager'], array_diff_key( $confirm, [ 'purge_confirmed' => true ] ) )[0], 'The irreversible POST requires an explicit confirmation.' );
	$assert( 403 === $http( $endpoint, $cookies['manager'], array_replace( $confirm, [ 'purge_topic' => $other ] ) )[0], 'Tampering with the confirmed parent invalidates the nonce.' );
	$assert( 403 === $http( $endpoint, $cookies['manager'], array_replace( $confirm, [ 'purge_stamp' => '2099-01-01 00:00:00.000000' ] ) )[0], 'The nonce binds the confirmed Empty Trash cutoff.' );
	$assert( 403 === $http( $endpoint . '?' . http_build_query( $confirm ), $cookies['manager'] )[0], 'A GET with valid form fields cannot delete data.' );
	YoOhw_Support_Database::update_reply_trash( $root, $deleted_later, true );
	$assert( 303 === $http( $endpoint, $cookies['manager'], $confirm )[0], 'Empty reply Trash redirects after deletion.' );
	$left = array_column( YoOhw_Support_Database::get_replies( $root, true ), null, 'id' );
	$assert( ! isset( $left[ $trashed ] ) && isset( $left[ $deleted_later ], $left[ $spam ], $left[ $pending ] )
		&& 1 === count( YoOhw_Support_Database::get_replies( $other, true ) ), 'Empty reply Trash preserves later, active and other-parent records.' );

	$confirm = $confirmation( $confirmation_url( 'reply', $root, $deleted_later ) );
	YoOhw_Support_Database::update_reply_trash( $root, $deleted_later, false );
	YoOhw_Support_Database::update_reply_trash( $root, $deleted_later, true );
	$http( $endpoint, $cookies['manager'], $confirm );
	$left = array_column( YoOhw_Support_Database::get_replies( $root, true ), null, 'id' );
	$assert( isset( $left[ $deleted_later ] ) && ! $left[ $deleted_later ]['purge_pending'], 'An old confirmation cannot claim a restored and re-trashed reply.' );

	$shared = $fixture_file();
	$owned = $fixture_file();
	$broken = $fixture_file( true );
	$child_owned = $fixture_file();
	$shared_keeper = $topic( 'shared keeper', $shared );
	$victim = $topic( 'cascade target', $owned + $shared + $broken );
	$child = $reply( $victim, 'Child must be removed by the assigned topic purge.', $child_owned );
	YoOhw_Support_Database::moderate_replies( $victim, [ $child ], 'spam' );
	$native_media = wp_insert_attachment( [ 'post_title' => "$prefix legacy numeric", 'post_mime_type' => 'image/png' ] );
	$legacy_child = $reply( $victim, 'Legacy numeric media is not owned by the isolated record.' );
	$wpdb->update( $replies_table, [ 'attachment_ids' => wp_json_encode( [ $native_media ] ) ], [ 'id' => $legacy_child ] );
	YoOhw_Support_Database::update_topics_trash( [ $victim ], true );

	$confirm = $confirmation( $confirmation_url( 'topic', $victim ) );
	[ $code, $headers ] = $http( $endpoint, $cookies['manager'], $confirm );
	$assert( 303 === $code && false !== strpos( $headers['location'], 'purge_incomplete' ), 'Invalid canonical path pauses purge and reports incomplete work.' );
	$claimed = YoOhw_Support_Database::get_topic_by_id( $victim, true );
	$assert( ! empty( $claimed['purge_pending'] ) && 0 === YoOhw_Support_Database::update_topics_trash( [ $victim ], false ), 'Pending deletion cannot be restored.' );
	$broken_path = "$directory/" . array_key_first( $broken );
	$assert( is_link( $broken_path ) && is_file( ABSPATH . 'wp-includes/version.php' ), 'A malicious file symlink and its target were left untouched.' );
	[ , , $json ] = $http( $endpoint, $cookies['exporter'], $export( $users['exporter'] ) );
	$assert( ! in_array( $victim, array_column( json_decode( $json, true )['topics'], 'id' ), true ), 'The export excludes already-claimed permanent deletion.' );
	unlink( $broken_path );
	$assert( false !== file_put_contents( $broken_path, 'synthetic repair' ), 'Prepare a safe retry of the synthetic file.' );
	$confirm = $confirmation( $confirmation_url( 'topic', $victim ) );
	$assert( 303 === $http( $endpoint, $cookies['manager'], $confirm )[0], 'A failed deletion can be resumed.' );
	$assert( null === YoOhw_Support_Database::get_topic_by_id( $victim, true ) && ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$replies_table} WHERE topic_id = %d LIMIT 1", $victim ) ), 'Permanent topic deletion cascades to all its replies.' );
	$assert( ! is_file( "$directory/" . array_key_first( $owned ) ) && ! is_file( "$directory/" . array_key_first( $child_owned ) )
		&& is_file( "$directory/" . array_key_first( $shared ) ) && is_file( ABSPATH . 'wp-includes/version.php' )
		&& get_post( $native_media ) && YoOhw_Support_Database::get_topic_by_id( $shared_keeper ), 'Only owned files are deleted; shared bytes, native media and the other topic survive.' );

	$old_topic = $topic( 'empty eligible' );
	$late_topic = $topic( 'empty late' );
	YoOhw_Support_Database::update_topics_trash( [ $old_topic ], true );
	$confirm = $confirmation( $confirmation_url( 'topics' ) );
	YoOhw_Support_Database::update_topics_trash( [ $late_topic ], true );
	$assert( 303 === $http( $endpoint, $cookies['manager'], $confirm )[0], 'Empty topics Trash completes.' );
	$assert( ! YoOhw_Support_Database::get_topic_by_id( $old_topic, true ) && YoOhw_Support_Database::get_topic_by_id( $late_topic, true )
		&& YoOhw_Support_Database::get_topic_by_id( $root ) && YoOhw_Support_Database::get_topic_by_id( $other ), 'Empty topics Trash preserves active and later entries.' );

	$late_confirm = $confirmation( $confirmation_url( 'topic', $late_topic ) );
	$saved_option = get_option( YoOhw_Support_Settings::OPTION_NAME );
	$mode_native = array_merge( $saved_option, [ 'dedicated_portal_mode' => 'wordpress' ] );
	try {
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $mode_native ) ], [ 'option_name' => YoOhw_Support_Settings::OPTION_NAME ] );
		$assert( 200 !== $http( $endpoint, $cookies['exporter'], $export( $users['exporter'] ) )[0]
			&& 303 !== $http( $endpoint, $cookies['manager'], $late_confirm )[0], 'Native mode cannot invoke the isolated export or deletion endpoints.' );
	} finally {
		$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $saved_option ) ], [ 'option_name' => YoOhw_Support_Settings::OPTION_NAME ] );
	}
	$assert( YoOhw_Support_Database::get_topic_by_id( $late_topic, true ) !== null, 'A formerly valid confirmation cannot delete the inactive dataset.' );
	WP_CLI::log( "isolated-data-tools-http-ok: $checks checks" );
} finally {
	wp_set_current_user( 0 );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	foreach ( $files as $file ) {
		if ( is_file( $file ) || is_link( $file ) ) {
			unlink( $file );
		}
	}
	foreach ( $topics as $id ) {
		$wpdb->delete( $replies_table, [ 'topic_id' => $id ] );
		$wpdb->delete( $topics_table, [ 'id' => $id ] );
	}
	if ( $native_media ) {
		wp_delete_attachment( $native_media, true );
	}
	foreach ( $users as $user ) {
		wp_delete_user( $user );
	}
}
