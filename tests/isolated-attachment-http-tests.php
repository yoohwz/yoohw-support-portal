<?php
/** Run on a dedicated Local isolated site with the candidate active and real HTTP available. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() || ! YoOhw_Support_Settings::uses_isolated_storage()
	|| ! class_exists( 'YoOhw_Isolated_Attachments' ) || ! preg_match( '/\.local$/', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
	throw new RuntimeException( 'Use the active candidate on a dedicated .local WordPress site.' );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$option = YoOhw_Support_Settings::OPTION_NAME;
$original = get_option( $option );
$settings = YoOhw_Support_Settings::get();
foreach ( [ 'isolated_email_admin', 'isolated_email_owner', 'isolated_email_participants', 'isolated_auto_resolve_hours', 'isolated_email_followup_hours' ] as $key ) {
	if ( ! empty( $settings[ $key ] ) ) {
		throw new RuntimeException( 'Turn off automated mail and resolution on the Local test site.' );
	}
}

$settings = array_merge( $original, [
	'isolated_allow_topic_attachments' => '1',
	'isolated_allow_reply_attachments' => '1',
	'isolated_attachment_max_count' => 1,
	'isolated_attachment_max_size_mb' => 1,
	'isolated_attachment_types' => [ 'images', 'video', 'zip' ],
	'isolated_attachment_display' => 'preview',
] );
$save = static function ( array $value ) use ( $option, $wpdb ): void {
	if ( false === $wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $value ) ], [ 'option_name' => $option ] ) ) {
		throw new RuntimeException( 'Could not set test options.' );
	}
	wp_cache_delete( $option, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
};
$checks = 0;
$assert = static function ( bool $pass, string $message ) use ( &$checks ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $message );
	}
	++$checks;
};
$prefix = 'ysp-private-' . strtolower( wp_generate_password( 8, false, false ) );
$users = $cookies = $files = $topics = [];
$topic_table = YoOhw_Support_Database::topics_table();
$reply_table = YoOhw_Support_Database::replies_table();
$request = static function ( string $url, string $cookie = '', ?array $post = null, string $method = 'GET', array $extra_headers = [] ): array {
	$headers = [];
	$curl = curl_init( $url );
	curl_setopt_array( $curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_SSL_VERIFYPEER => false,
		CURLOPT_SSL_VERIFYHOST => 0,
		CURLOPT_HTTPHEADER => $extra_headers,
		CURLOPT_COOKIE => $cookie,
		CURLOPT_TIMEOUT => 30,
		CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$headers ): int {
			$parts = explode( ':', $line, 2 );
			if ( count( $parts ) === 2 ) {
				$headers[ strtolower( $parts[0] ) ] = trim( $parts[1] );
			}
			return strlen( $line );
		},
	] );
	if ( null !== $post ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, $post );
	} elseif ( 'HEAD' === $method ) {
		curl_setopt( $curl, CURLOPT_NOBODY, true );
	}
	$body = curl_exec( $curl );
	$code = curl_getinfo( $curl, CURLINFO_HTTP_CODE );
	if ( false === $body ) {
		throw new RuntimeException( curl_error( $curl ) );
	}
	return [ $code, $headers, $body ];
};
$session = static function ( int $id ) use ( &$cookies ): string {
	$expires = time() + HOUR_IN_SECONDS;
	$token = WP_Session_Tokens::get_instance( $id )->create( $expires );
	$cookies[ $id ] = $token;
	return AUTH_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'auth', $token ) . '; '
		. SECURE_AUTH_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'secure_auth', $token ) . '; '
		. LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $id, $expires, 'logged_in', $token );
};
$xpath = static function ( string $html ): DOMXPath {
	$dom = new DOMDocument();
	$dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET );
	return new DOMXPath( $dom );
};
$nonce = static function ( string $html, string $name ) use ( $xpath, $assert ): string {
	$value = $xpath( $html )->evaluate( 'string(//input[@name="' . $name . '"]/@value)' );
	$assert( '' !== $value, 'Form renders nonce ' . $name );
	return $value;
};
$urls = static function ( string $html ) use ( $xpath ): array {
	$result = [];
	foreach ( $xpath( $html )->query( '//a[@download and contains(@href, "yoohw_isolated_attachment")]' ) as $node ) {
		$result[ trim( $node->getElementsByTagName( 'span' )->item( 1 )->textContent ) ] = $node->getAttribute( 'href' );
	}
	return $result;
};
$record_url = static function ( string $url, int $user, int $topic, int $reply, string $key ) use ( &$cookies ): string {
	wp_set_current_user( $user );
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user, time() + HOUR_IN_SECONDS, 'logged_in', $cookies[ $user ] );
	return add_query_arg( [
		'topic_id' => $topic, 'reply_id' => $reply, 'file' => $key,
		'_wpnonce' => wp_create_nonce( 'yoohw_isolated_attachment_' . $topic . '_' . $reply . '_' . $key ),
	], $url );
};
$assert( is_dir( $_SERVER['DOCUMENT_ROOT'] ?? '' ), 'Provide the actual Local DOCUMENT_ROOT to the CLI process.' );
try {
	foreach ( [ 'owner', 'outsider', 'staff', 'manager' ] as $role ) {
		$id = wp_insert_user( [ 'user_login' => "$prefix-$role", 'user_email' => "$prefix-$role@example.invalid", 'user_pass' => wp_generate_password(), 'role' => 'contributor' ] );
		$assert( is_int( $id ), 'Create a synthetic user.' );
		$users[ $role ] = $id;
		$user = new WP_User( $id );
		if ( in_array( $role, [ 'staff', 'manager' ], true ) ) {
			$user->add_cap( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS );
		}
		if ( 'manager' === $role ) {
			$user->add_cap( YoOhw_Support_Capabilities::MANAGE_TOPICS );
		}
	}
	$owner_cookie = $session( $users['owner'] );
	$outsider_cookie = $session( $users['outsider'] );
	$staff_cookie = $session( $users['staff'] );
	$manager_cookie = $session( $users['manager'] );
	$save( $settings );
	$term = wp_insert_term( $prefix, YoOhw_Support_Categories::TAXONOMY );
	$assert( ! is_wp_error( $term ), 'Create a dedicated category for upload fixtures.' );
	$category_id = (int) $term['term_id'];
	update_term_meta( $category_id, YoOhw_Support_Categories::POLICY, [ 'parent' => 0, 'type' => 'access_code', 'code' => '', 'roles' => [] ] );
	$clean = YoOhw_Support_Settings::sanitize( [
		'_tab' => 'general',
		'isolated_attachment_max_count' => '99',
		'isolated_attachment_max_size_mb' => '2',
		'isolated_attachment_types' => [ '', 'zip', 'html' ],
		'allow_topic_attachments' => '0',
	] );
	$assert( 20 === $clean['isolated_attachment_max_count'] && 2 === $clean['isolated_attachment_max_size_mb']
		&& [ 'zip' ] === $clean['isolated_attachment_types'] && $clean['allow_topic_attachments'] === YoOhw_Support_Settings::get()['allow_topic_attachments'], 'Attachment policy sanitizes the isolated fields independently.' );

	$new = YoOhw_Support_Router::url( 'new' );
	[ $code, , $form ] = $request( $new, $owner_cookie );
	$assert( 200 === $code && false !== strpos( $form, 'name="yoohw_attachments[]"' ), 'New topic renders multipart file controls.' );
	$image = $files[] = wp_tempnam( $prefix . '.png' );
	$picture = imagecreatetruecolor( 24, 16 );
	imagepng( $picture, $image );
	$zip = $files[] = wp_tempnam( $prefix . '.zip' );
	$archive = new ZipArchive();
	$archive->open( $zip, ZipArchive::OVERWRITE );
	$archive->addFromString( 'sample.txt', 'synthetic support attachment' );
	$archive->close();
	$invalid = $files[] = wp_tempnam( $prefix . '.zip' );
	file_put_contents( $invalid, '<html>synthetic invalid bytes</html>' );
	$oversize = $files[] = wp_tempnam( $prefix . '.png' );
	copy( $image, $oversize );
	file_put_contents( $oversize, str_repeat( 'a', MB_IN_BYTES ), FILE_APPEND );
	$png_name = "$prefix-topic.png";
	$post = [
		'yoohw_post_title' => $prefix,
		'yoohw_post_category' => (string) $category_id,
		'yoohw_post_content' => 'Synthetic upload test.',
		'yoohw_submit_post_nonce' => $nonce( $form, 'yoohw_submit_post_nonce' ),
		'yoohw_attachments[0]' => new CURLFile( $image, 'image/png', $png_name ),
	];
	$bad = $post;
	$bad['yoohw_attachments[1]'] = new CURLFile( $image, 'image/png', "$prefix-extra.png" );
	$assert( 400 === $request( $new, $owner_cookie, $bad )[0], 'Server enforces configured attachment count.' );
	$bad = $post;
	$bad['yoohw_attachments[0]'] = new CURLFile( $oversize, 'image/png', $png_name );
	$assert( 400 === $request( $new, $owner_cookie, $bad )[0], 'Server enforces configured attachment size.' );
	$bad['yoohw_attachments[0]'] = new CURLFile( $invalid, 'application/zip', "$prefix-invalid.zip" );
	$assert( 400 === $request( $new, $owner_cookie, $bad )[0], 'Claimed MIME and extension cannot disguise unrelated bytes.' );
	$save( array_merge( $settings, [ 'isolated_attachment_types' => [ 'zip' ] ] ) );
	$assert( 400 === $request( $new, $owner_cookie, $post )[0], 'Server enforces enabled file groups.' );
	$save( $settings );

	[ $code, $response ] = $request( $new, $owner_cookie, $post );
	$assert( 302 === $code && isset( $response['location'] ), 'Topic upload creates a record and redirects. HTTP ' . $code );
	$topic_url = $response['location'];
	$topic_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$topic_table} WHERE title = %s AND author_id = %d", $prefix, $users['owner'] ) );
	$topics[] = $topic_id;
	$topic = YoOhw_Support_Database::get_topic_by_id( $topic_id );
	$first_key = array_key_first( $topic['private_files'] );
	$assert( $first_key && [] === $topic['attachment_ids'], 'A typed manifest never decodes as native media IDs.' );
	$assert( true === YoOhw_Support_Database::attachment_manifest_exists( $topic['private_files'], 0 )
		&& false === YoOhw_Support_Database::attachment_manifest_exists( $topic['private_files'], $topic_id ), 'Cleanup proof checks the exact manifest in its own record type.' );
	$query_failure = static function ( string $query ) use ( $wpdb ): string {
		if ( false !== strpos( $query, 'BINARY attachment_ids' ) && false !== strpos( $query, 'FOR UPDATE' ) ) {
			$wpdb->last_error = '';
			return '';
		}
		return $query;
	};
	add_filter( 'query', $query_failure );
	try {
		$assert( null === YoOhw_Support_Database::attachment_manifest_exists( $topic['private_files'], 0 ), 'A failed DB read without last_error never proves bytes can be discarded.' );
	} finally {
		remove_filter( 'query', $query_failure );
	}
	$assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_title LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ), 'No WordPress media record was created.' );
	[ , , $html ] = $request( $topic_url, $owner_cookie );
	$links = $urls( $html );
	$img = $xpath( $html )->evaluate( 'string(//img[@alt="' . $png_name . '"]/@src)' );
	$assert( isset( $links[ $png_name ] ) && '' !== $img, 'Image has separate preview and download URLs.' );
	$topic_download = $links[ $png_name ];
	[ $code, $response, $body ] = $request( $img, $owner_cookie );
	$assert( 200 === $code && $body === file_get_contents( $image ) && 'image/png' === $response['content-type']
		&& 'nosniff' === $response['x-content-type-options'] && false !== strpos( $response['cache-control'], 'no-store' ), 'Authorized preview sends exact bytes, validated MIME and private headers.' );
	[ $code, $response, $body ] = $request( $topic_download, $owner_cookie );
	$assert( 200 === $code && 0 === strpos( $response['content-disposition'], 'attachment' ), 'Download prompts save.' );
	[ $code, $response, $body ] = $request( $img, $owner_cookie, null, 'HEAD' );
	$assert( 200 === $code && '' === $body && (int) $response['content-length'] === filesize( $image ), 'HEAD returns metadata with no body.' );
	[ $code, $response, $body ] = $request( $img, $owner_cookie, null, 'GET', [ 'Range: bytes=-8' ] );
	$assert( 206 === $code && $body === substr( file_get_contents( $image ), -8 ) && isset( $response['content-range'] ), 'Suffix range returns the correct bytes.' );
	$assert( 416 === $request( $img, $owner_cookie, null, 'GET', [ 'Range: bytes=99999-' ] )[0], 'An unsatisfiable range returns 416.' );

	$assert( 404 === $request( $topic_download )[0], 'Guests cannot use an owner link.' );
	$assert( 404 === $request( $record_url( $topic_download, $users['outsider'], $topic_id, 0, $first_key ), $outsider_cookie )[0], 'An unrelated customer is denied with their own valid nonce.' );
	$assert( 200 === $request( $record_url( $topic_download, $users['staff'], $topic_id, 0, $first_key ), $staff_cookie )[0], 'View-all staff can download an active topic attachment.' );
	$assert( 404 === $request( add_query_arg( 'file', '../' . $first_key, $topic_download ), $owner_cookie )[0], 'A modified path-like file identifier is denied.' );
	$dir = YoOhw_Support_Private_Storage::isolated_directory();
	$old_https = $_SERVER['HTTPS'] ?? null;
	try {
		$_SERVER['HTTPS'] = 'off';
		$http_dir = YoOhw_Support_Private_Storage::isolated_directory();
		$_SERVER['HTTPS'] = 'on';
		$assert( $dir === $http_dir && $dir === YoOhw_Support_Private_Storage::isolated_directory(), 'HTTP upload and HTTPS download resolve the same isolated directory.' );
	} finally {
		if ( null === $old_https ) {
			unset( $_SERVER['HTTPS'] );
		} else {
			$_SERVER['HTTPS'] = $old_https;
		}
	}
	$public_child = static function ( array $uploads ) use ( $dir ): array {
		$uploads['basedir'] = strtoupper( $dir );
		return $uploads;
	};
	add_filter( 'upload_dir', $public_child );
	try {
		$assert( is_wp_error( YoOhw_Support_Private_Storage::isolated_directory( true, true ) ), 'A site-specific child inside a case-aliased public upload root is rejected.' );
	} finally {
		remove_filter( 'upload_dir', $public_child );
	}
	$public_alias = static function ( $pre, array $args, string $url ) use ( $dir ) {
		$leaf = basename( wp_parse_url( $url, PHP_URL_PATH ) );
		if ( preg_match( '/^[0-9a-f]{32}$/D', $leaf ) && is_file( $dir . '/' . $leaf ) ) {
			return [ 'response' => [ 'code' => 200 ], 'body' => file_get_contents( $dir . '/' . $leaf ) ];
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $public_alias, 10, 3 );
	try {
		$assert( is_wp_error( YoOhw_Support_Private_Storage::isolated_directory( true, true ) ), 'A public mapping that exposes extensionless bytes blocks new uploads.' );
	} finally {
		remove_filter( 'pre_http_request', $public_alias, 10 );
	}
	$assert( $dir === YoOhw_Support_Private_Storage::isolated_directory( true, true ), 'Private storage re-verifies after the alias check.' );
	$relative = '/' . basename( dirname( dirname( $dir ) ) ) . '/' . basename( dirname( $dir ) ) . '/isolated-attachments/' . $first_key;
	foreach ( [ home_url( $relative ), home_url( '/isolated-attachments/' . $first_key ) ] as $direct ) {
		$assert( 200 !== $request( $direct )[0], 'Direct HTTP does not expose the private path.' );
	}
	$hold = $dir . '/' . $first_key . '.hold';
	rename( $dir . '/' . $first_key, $hold );
	symlink( $image, $dir . '/' . $first_key );
	try {
		$symlink_code = $request( $topic_download, $owner_cookie )[0];
		$assert( 404 === $symlink_code, 'A file symlink outside private storage cannot be streamed. HTTP ' . $symlink_code );
	} finally {
		unlink( $dir . '/' . $first_key );
		rename( $hold, $dir . '/' . $first_key );
	}

	$zip_name = "$prefix-reply.zip";
	$reply_post = [
		'yoohw_isolated_reply' => '1', 'topic_id' => (string) $topic_id, 'comment' => 'Synthetic reply file.',
		'yoohw_isolated_reply_nonce' => $nonce( $html, 'yoohw_isolated_reply_nonce' ),
		'yoohw_attachments[0]' => new CURLFile( $zip, 'application/zip', $zip_name ),
	];
	$save( array_merge( $settings, [ 'isolated_allow_reply_attachments' => '0' ] ) );
	$assert( 403 === $request( $topic_url, $owner_cookie, $reply_post )[0] && ! YoOhw_Support_Database::get_replies( $topic_id ), 'The reply switch is independent and rejects crafted uploads.' );
	$save( $settings );
	$assert( 302 === $request( $topic_url, $owner_cookie, $reply_post )[0], 'Portal multipart reply succeeds.' );
	$replies = YoOhw_Support_Database::get_replies( $topic_id );
	$reply = reset( $replies );
	$reply_key = array_key_first( $reply['private_files'] );
	[ , , $html ] = $request( $topic_url, $owner_cookie );
	$reply_link = $urls( $html )[ $zip_name ];
	[ $code, $response, $body ] = $request( add_query_arg( 'download', '0', $reply_link ), $owner_cookie );
	$assert( 200 === $code && 0 === strpos( $response['content-disposition'], 'attachment' ) && $body === file_get_contents( $zip ), 'ZIP always downloads with its original bytes.' );
	$other_topic = YoOhw_Support_Database::create_topic( [ 'title' => "$prefix other", 'author_id' => $users['owner'] ] );
	$topics[] = $other_topic;
	$assert( 404 === $request( $record_url( $reply_link, $users['owner'], $other_topic, $reply['id'], $reply_key ), $owner_cookie )[0], 'A signed link with the wrong parent is denied.' );
	YoOhw_Support_Database::moderate_replies( $topic_id, [ $reply['id'] ], 'unapprove' );
	$assert( 404 === $request( $reply_link, $owner_cookie )[0], 'Pending reply files are denied even with the original URL.' );
	YoOhw_Support_Database::moderate_replies( $topic_id, [ $reply['id'] ], 'spam' );
	$assert( 404 === $request( $record_url( $reply_link, $users['staff'], $topic_id, $reply['id'], $reply_key ), $staff_cookie )[0], 'Spam reply files are denied to staff too.' );
	YoOhw_Support_Database::moderate_replies( $topic_id, [ $reply['id'] ], 'approve' );
	YoOhw_Support_Database::update_reply_trash( $topic_id, $reply['id'], true );
	$assert( 404 === $request( $reply_link, $owner_cookie )[0], 'Trashed reply files are denied.' );
	YoOhw_Support_Database::update_reply_trash( $topic_id, $reply['id'], false );
	$assert( 200 === $request( $reply_link, $owner_cookie )[0], 'Restore re-enables the file link.' );

	$admin_editor = admin_url( 'admin.php?page=yoohw-support-topics&topic_id=' . $topic_id . '&reply_editor=new' );
	[ $code, , $admin_form ] = $request( $admin_editor, $manager_cookie );
	$assert( 200 === $code && false !== strpos( $admin_form, 'name="yoohw_attachments[]"' ), 'The staff reply editor has an upload control.' );
	$admin_post = [
		'return_topic' => (string) $topic_id, 'yoohw_reply_action' => 'create', 'yoohw_reply_content' => 'Synthetic staff upload.',
		'yoohw_reply_nonce' => $nonce( $admin_form, 'yoohw_reply_nonce' ),
		'yoohw_attachments[0]' => new CURLFile( $image, 'image/png', "$prefix-staff.png" ),
	];
	$assert( 303 === $request( $admin_editor, $manager_cookie, $admin_post )[0], 'Staff can attach a file in wp-admin.' );
	$video = getenv( 'YSP_ATTACHMENT_VIDEO_FIXTURE' );
	if ( $video && is_file( $video ) ) {
		$video_name = "$prefix-video.mp4";
		$reply_post['yoohw_attachments[0]'] = new CURLFile( $video, 'video/mp4', $video_name );
		$assert( 302 === $request( $topic_url, $owner_cookie, $reply_post )[0], 'Portal accepts an actual MP4 file.' );
		[ , , $html ] = $request( $topic_url, $owner_cookie );
		$video_url = $xpath( $html )->evaluate( 'string(//video/@src)' );
		$assert( '' !== $video_url && isset( $urls( $html )[ $video_name ] ), 'Video preview and download both render.' );
		[ $code, $response, $body ] = $request( $video_url, $owner_cookie, null, 'GET', [ 'Range: bytes=0-31' ] );
		$assert( 206 === $code && 'video/mp4' === $response['content-type'] && $body === substr( file_get_contents( $video ), 0, 32 ), 'Video preview receives the requested MP4 byte range.' );
	}
	YoOhw_Support_Database::update_topic_status( $topic_id, 'resolved' );
	$assert( 200 === $request( $topic_download, $owner_cookie )[0], 'Files on resolved topics remain readable.' );
	YoOhw_Support_Database::update_topics_trash( [ $topic_id ], true );
	$assert( 404 === $request( $topic_download, $owner_cookie )[0] && 404 === $request( $reply_link, $owner_cookie )[0], 'Trash denies the topic and all its reply files.' );
	YoOhw_Support_Database::update_topics_trash( [ $topic_id ], false );

	$save( array_merge( $settings, [ 'isolated_allow_topic_attachments' => '0', 'isolated_attachment_types' => [], 'isolated_attachment_display' => 'links' ] ) );
	[ , , $html ] = $request( $topic_url, $owner_cookie );
	$assert( false === strpos( $html, 'alt="' . $png_name . '"' ) && isset( $urls( $html )[ $png_name ] ), 'Link-only display works while groups and new uploads are disabled.' );
	$assert( 200 === $request( $topic_download, $owner_cookie )[0], 'Existing files are readable when upload controls are disabled.' );
	$save( array_merge( $settings, [ 'dedicated_portal_mode' => 'wordpress' ] ) );
	$assert( 200 !== $request( $topic_download, $owner_cookie )[0], 'Native mode cannot serve isolated files.' );
	$save( $settings );
	WP_CLI::log( "isolated-attachment-http-ok: $checks checks" );
} finally {
	$save( $original );
	$dir = YoOhw_Support_Private_Storage::isolated_directory();
	// Recover test inserts made before a request assertion failed. Scope by synthetic author and title.
	if ( isset( $users['owner'] ) ) {
		$topics = array_unique( array_merge( $topics, $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$topic_table} WHERE author_id = %d AND title LIKE %s", $users['owner'], $wpdb->esc_like( $prefix ) . '%' ) ) ) );
	}
	foreach ( array_filter( $topics ) as $id ) {
		$rows = array_merge( [ YoOhw_Support_Database::get_topic_by_id( $id, true ) ], YoOhw_Support_Database::get_replies( $id, true ) );
		foreach ( $rows as $row ) {
			foreach ( array_keys( $row['private_files'] ?? [] ) as $file ) {
				if ( is_wp_error( $dir ) ) {
					continue;
				}
				$path = $dir . '/' . $file;
				if ( preg_match( '/^[0-9a-f]{32}$/D', $file ) && realpath( $path ) === $path ) {
					unlink( $path );
				}
			}
		}
		$wpdb->delete( $reply_table, [ 'topic_id' => $id ] );
		$wpdb->delete( $topic_table, [ 'id' => $id ] );
	}
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
	if ( isset( $category_id ) ) {
		wp_delete_term( $category_id, YoOhw_Support_Categories::TAXONOMY );
	}
	foreach ( $files as $file ) {
		unlink( $file );
	}
}
