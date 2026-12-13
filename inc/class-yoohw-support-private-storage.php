<?php

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_is_writable,WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.unlink_unlink -- Canonical local paths, restrictive permissions, flock and checked retirement require native filesystem operations; remote filesystem adapters cannot establish these guarantees.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit CLI inventory/relocation must read current ownership and metadata, never a cached retirement decision.

/** Local filesystem storage; never publishes a filesystem directory as a media URL. */
final class YoOhw_Support_Private_Storage {
	const JOURNAL = '_yoohw_private_relocation';
	const ERROR_OPTION = 'yoohw_support_private_storage_error';

	public static function init(): void {
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'ysp attachments', [ __CLASS__, 'command' ] );
		}
	}

	private static function error( string $message ) {
		update_option( self::ERROR_OPTION, $message, false );
		return new WP_Error( 'yoohw_private_storage', $message );
	}

	public static function notice(): void {
		$message = get_option( self::ERROR_OPTION );
		if ( $message && current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	private static function within( string $path, string $directory ): bool {
		$path = wp_normalize_path( $path );
		$directory = untrailingslashit( wp_normalize_path( $directory ) );
		return $path === $directory || 0 === strpos( $path, $directory . '/' );
	}

	/** Deny alternate case spellings and filesystem aliases to known web roots. */
	private static function inside_web_root( string $path, array $roots ): bool {
		$identities = [];
		foreach ( array_filter( $roots ) as $root ) {
			if ( self::within( strtolower( $path ), strtolower( $root ) ) ) {
				return true;
			}
			$info = is_dir( $root ) ? stat( $root ) : false;
			if ( $info && $info['ino'] ) {
				$identities[ $info['dev'] . ':' . $info['ino'] ] = true;
			}
		}
		for ( $ancestor = $path; $identities; $ancestor = $parent ) {
			$info = is_dir( $ancestor ) ? stat( $ancestor ) : false;
			if ( $info && isset( $identities[ $info['dev'] . ':' . $info['ino'] ] ) ) {
				return true;
			}
			$parent = dirname( $ancestor );
			if ( $parent === $ancestor ) {
				break;
			}
		}
		return false;
	}

	/** Requires the real HTTP document root, including on CLI. Unknown layouts fail closed. */
	public static function root( bool $isolated = false ) {
		$reported_root = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ?? '' ) );
		// realpath('') resolves cwd; an absent, empty or relative root is never evidence of web isolation.
		$document_root = $reported_root && path_is_absolute( $reported_root ) ? realpath( $reported_root ) : false;
		if ( ! $document_root || DIRECTORY_SEPARATOR === $document_root || ! is_dir( $document_root ) ) {
			return self::error( __( 'Support uploads are blocked: the web document root is unknown. Ask your administrator to configure private storage using the Support Portal attachment storage guide.', 'yoohw-support-portal' ) );
		}
		$uploads = wp_get_upload_dir();
		$roots = [
			$document_root,
			realpath( ABSPATH ),
			realpath( WP_CONTENT_DIR ),
			realpath( $uploads['basedir'] ) ?: $uploads['basedir'],
		];
		// The script must actually belong to the reported web root. Do not trust a guessed CLI root.
		if ( ! self::within( (string) realpath( ABSPATH ), $document_root ) ) {
			return self::error( __( 'Support uploads are blocked: the WordPress and web document roots disagree. Ask your administrator to verify the hosting layout.', 'yoohw-support-portal' ) );
		}
		$base = defined( 'YOOHW_SUPPORT_PRIVATE_ROOT' ) ? YOOHW_SUPPORT_PRIVATE_ROOT : dirname( $document_root ) . '/yoohw-support-private';
		if ( ! is_string( $base ) || ! path_is_absolute( $base ) || strpos( wp_normalize_path( $base ), '/../' ) !== false ) {
			return self::error( __( 'Support uploads are blocked: private storage must be an absolute directory outside every web root.', 'yoohw-support-portal' ) );
		}
		// Resolve the existing parent before mkdir, so a symlink cannot create files in public storage.
		$parent = realpath( dirname( $base ) );
		if ( ! $parent ) {
			return self::error( __( 'Support uploads are blocked: the private storage parent directory does not exist.', 'yoohw-support-portal' ) );
		}
		$base = file_exists( $base ) ? realpath( $base ) : $parent . '/' . basename( $base );
		if ( ! $base || self::inside_web_root( $base, $roots ) ) {
			return self::error( __( 'Support uploads are blocked: private storage resolves inside a web-served directory.', 'yoohw-support-portal' ) );
		}
		global $wpdb;
		// Isolated links can go through HTTPS wp-admin from an HTTP frontend.
		$site_url = $isolated ? site_url( '', 'https' ) : site_url();
		$site = substr( hash( 'sha256', $site_url . '|' . $wpdb->prefix ), 0, 24 );
		$root = $base . '/' . $site;
		if ( self::inside_web_root( $isolated ? $root . '/isolated-attachments' : $root, $roots ) ) {
			return self::error( __( 'Support uploads are blocked: the site attachment directory resolves inside a web-served directory.', 'yoohw-support-portal' ) );
		}
		if ( ! wp_mkdir_p( $root ) || ! is_writable( $root ) || is_link( $root ) || realpath( $root ) !== $root ) {
			return self::error( __( 'Support uploads are blocked: private storage cannot be created or written safely. Check directory ownership and permissions.', 'yoohw-support-portal' ) );
		}
		return $root;
	}

	/** Check known public mappings with a harmless canary as well as canonical root containment. */
	public static function verify( bool $fresh = false ) {
		$root = self::root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$relative = '/' . rawurlencode( basename( dirname( $root ) ) ) . '/' . rawurlencode( basename( $root ) );
		return self::verify_directory( $root, [ $relative ], $fresh );
	}

	/** The isolated attachment directory never shares a file family with native media. */
	public static function isolated_directory( bool $upload = false, bool $fresh = false ) {
		$root = self::root( true );
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		$path = $root . '/isolated-attachments';
		clearstatcache( true, $path );
		if ( ( $upload && ! wp_mkdir_p( $path ) ) || is_link( $path ) || realpath( $path ) !== $path || ! is_dir( $path ) ) {
			return new WP_Error( 'yoohw_isolated_storage', __( 'Private attachment storage is unavailable.', 'yoohw-support-portal' ) );
		}
		if ( ! $upload ) {
			return $path;
		}
		$site_path = '/' . rawurlencode( basename( dirname( $root ) ) ) . '/' . rawurlencode( basename( $root ) );
		return self::verify_directory( $path, [ $site_path . '/isolated-attachments', '/isolated-attachments' ], $fresh, true );
	}

	private static function verify_directory( string $root, array $relative_paths, bool $fresh, bool $isolated = false ) {
		$key = 'yoohw_private_probe_' . md5( $root . '|' . sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ) . '|' . home_url() );
		if ( ! $fresh && get_transient( $key ) ) { return $root; }
		delete_transient( $key );
		$name = $isolated ? str_replace( '-', '', wp_generate_uuid4() ) : 'ysp-storage-probe-' . wp_generate_password( 24, false, false ) . '.png';
		$marker = wp_generate_password( 48, false, false );
		$probe = $root . '/' . $name;
		$handle = fopen( $probe, 'xb' );
		if ( false === $handle ) {
			return self::error( __( 'Support uploads are blocked: private storage write verification failed.', 'yoohw-support-portal' ) );
		}
		try {
			$written = fwrite( $handle, $marker ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write only the newly reserved probe file.
			fclose( $handle );
			if ( strlen( $marker ) !== $written ) {
				return self::error( __( 'Support uploads are blocked: private storage write verification failed.', 'yoohw-support-portal' ) );
			}
			$uploads = wp_get_upload_dir();
			$urls = [ trailingslashit( $uploads['baseurl'] ) . rawurlencode( $name ) ];
			foreach ( $relative_paths as $relative ) {
				$path = $relative . '/' . rawurlencode( $name );
				$urls[] = home_url( $path );
				$urls[] = site_url( $path );
				$urls[] = trailingslashit( $uploads['baseurl'] ) . ltrim( $path, '/' );
			}
			foreach ( array_unique( $urls ) as $url ) {
				$response = wp_remote_get( $url, [ 'timeout' => 5, 'redirection' => 3, 'limit_response_size' => 4096, 'sslverify' => 'local' !== wp_get_environment_type(), 'headers' => [ 'Cache-Control' => 'no-cache, no-store' ] ] );
				if ( is_wp_error( $response ) || ! in_array( wp_remote_retrieve_response_code( $response ), [ 200, 403, 404 ], true ) || false !== strpos( wp_remote_retrieve_body( $response ), $marker ) ) {
					return self::error( __( 'Support uploads are blocked: the private storage HTTP check failed. Verify loopback HTTP access and remove any web-server aliases to private storage; then run wp ysp attachments verify.', 'yoohw-support-portal' ) );
				}
			}
			set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );
			delete_option( self::ERROR_OPTION );
			return $root;
		} finally {
			unlink( $probe );
		}
	}

	public static function upload_directory( array $uploads ): array {
		$root = self::verify();
		if ( is_wp_error( $root ) ) {
			$uploads['error'] = $root->get_error_message();
			return $uploads;
		}
		$subdir = '/' . gmdate( 'Y/m' );
		$path = $root . $subdir;
		if ( ! wp_mkdir_p( $path ) || ! is_writable( $path ) || realpath( $path ) !== $path ) {
			$uploads['error'] = self::error( __( 'Support uploads are blocked: the private upload directory is not writable or resolves through a symlink.', 'yoohw-support-portal' ) )->get_error_message();
			return $uploads;
		}
		$uploads['path'] = $path;
		$uploads['subdir'] = $subdir;
		$uploads['url'] = home_url( '/yoohw-support-private/' . basename( $root ) . $subdir );
		// Keep the real public basedir: WordPress must store an absolute _wp_attached_file.
		return $uploads;
	}

	/** Stream only a file path already resolved and authorized by the caller. */
	public static function stream( string $file, string $mime, string $name, bool $download = false ): void {
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			nocache_headers();
			wp_die( esc_html__( 'Attachment not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
		}

		$size = (int) fstat( $handle )['size'];
		$head = 'HEAD' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$range = $head ? '' : sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ?? '' ) );
		$start = 0;
		$end   = $size - 1;
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Accept-Ranges: bytes' );

		if ( '' !== $range ) {
			if ( preg_match( '/^bytes=(\d*)-(\d*)$/D', $range, $matches ) && ( '' !== $matches[1] || '' !== $matches[2] ) ) {
				if ( '' === $matches[1] ) {
					$start = max( 0, $size - (int) $matches[2] );
				} else {
					$start = (int) $matches[1];
					$end = '' === $matches[2] ? $end : min( $end, (int) $matches[2] );
				}
			} else {
				$start = $size;
			}
			if ( $start > $end || 0 !== fseek( $handle, $start ) ) {
				fclose( $handle );
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				header( 'Content-Length: 0' );
				exit;
			}
			status_header( 206 );
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		}

		$name = sanitize_file_name( $name );
		$fallback = preg_replace( '/[^a-zA-Z0-9._-]/', '_', $name );
		$disposition = $download ? 'attachment' : 'inline';
		$remaining = $end - $start + 1;
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . $remaining );
		header( 'Content-Disposition: ' . $disposition . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );

		while ( ! $head && $remaining > 0 && ! feof( $handle ) ) {
			$chunk = fread( $handle, min( 8192, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded response streaming.
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized binary response.
			$remaining -= strlen( $chunk );
		}
		fclose( $handle );
		exit;
	}

	/** Include every core-generated member of an attachment family; never coerce traversal to basename. */
	private static function family( int $id, ?string $file = null, bool $include_companions = true ): array {
		$file = $file ?? get_attached_file( $id, true );
		if ( ! $file || ! path_is_absolute( $file ) ) {
			throw new RuntimeException( 'Attachment file path is unavailable.' );
		}
		$metadata = wp_get_attachment_metadata( $id, true );
		$names = [ basename( $file ) ];
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) { $names[] = $size['file'] ?? ''; }
		$keys = [ 'original_image', 'thumb' ];
		if ( $include_companions ) {
			$keys = array_merge( $keys, [ 'source_image', 'animated_video', 'animated_video_poster' ] );
		}
		foreach ( $keys as $key ) {
			if ( ! empty( $metadata[ $key ] ) ) { $names[] = $metadata[ $key ]; }
		}
		$backups = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
		foreach ( is_array( $backups ) ? $backups : [] as $size ) { $names[] = $size['file'] ?? ''; }
		$files = [];
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || ! $name || basename( $name ) !== $name || false !== strpos( $name, '\\' ) || false !== strpos( $name, "\0" ) || in_array( $name, [ '.', '..' ], true ) ) {
				throw new RuntimeException( 'Unsafe attachment variant name.' );
			}
			$files[ $name ] = dirname( $file ) . '/' . $name;
		}
		return array_values( $files );
	}

	/** A retired source may be absent, but its directory must still be canonical. */
	private static function has_public_source( string $source, string $source_root ): bool {
		if ( ! self::within( $source, $source_root ) || realpath( dirname( $source ) ) !== dirname( $source ) || is_link( $source ) ) {
			throw new RuntimeException( 'A legacy source path is unsafe; no further files were retired.' );
		}
		if ( ! file_exists( $source ) ) {
			return false;
		}
		if ( ! is_file( $source ) || realpath( $source ) !== $source ) {
			throw new RuntimeException( 'A legacy source is not a regular file.' );
		}
		return true;
	}

	private static function assert_exclusive( int $id, string $source ): void {
		global $wpdb;
		$others = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE post_id <> %d AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes') AND meta_value LIKE %s", $id, '%' . $wpdb->esc_like( basename( $source ) ) . '%' ) );
		foreach ( $others as $other ) {
			if ( 'attachment' !== get_post_type( $other ) ) {
				continue;
			}
			foreach ( self::family( (int) $other ) as $member ) {
				if ( $member === $source || realpath( $member ) === $source ) {
					throw new RuntimeException( 'A file is shared with another media attachment; resolve ownership before relocation.' );
				}
			}
		}
	}

	private static function verified_copy( string $source, string $target, string $hash ): void {
		if ( is_link( $target ) || ( file_exists( $target ) && ( ! is_file( $target ) || hash_file( 'sha256', $target ) !== $hash ) ) ) {
			throw new RuntimeException( 'Destination conflict; original files and recovery copies are retained.' );
		}
		if ( ( ! file_exists( $target ) && ! copy( $source, $target ) ) || ! chmod( $target, 0600 ) ) {
			throw new RuntimeException( 'Private file copy failed; retry after fixing filesystem permissions.' );
		}
		if ( hash_file( 'sha256', $target ) !== $hash ) { throw new RuntimeException( 'Private file hash verification failed.' ); }
	}

	/** One explicit attachment per invocation; journal survives interruption and is never an activation task. */
	public static function secure( int $id, bool $stage_only = false ) {
		if ( ! YoOhw_Protected_Attachments::topic_id_for_attachment( $id ) ) {
			return new WP_Error( 'yoohw_not_owned', 'Not an owned support attachment; public site media are excluded.' );
		}
		$root = self::verify();
		if ( is_wp_error( $root ) ) { return $root; }
		$directory = $root . '/relocated-' . $id;
		// A per-attachment filesystem lock prevents concurrent CLI invocations changing the journal.
		if ( ! wp_mkdir_p( $directory ) || realpath( $directory ) !== $directory ) { return new WP_Error( 'yoohw_copy', 'Unsafe relocation directory.' ); }
		$lock_path = $directory . '/lock';
		if ( is_link( $lock_path ) ) { return new WP_Error( 'yoohw_lock', 'Unsafe lock path.' ); }
		$lock = fopen( $lock_path, 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			if ( $lock ) { fclose( $lock ); }
			return new WP_Error( 'yoohw_busy', 'Attachment relocation is already running.' );
		}
		try {
			$journal = get_post_meta( $id, self::JOURNAL, true );
			$resuming = (bool) $journal;
			if ( ! $resuming ) {
				$file = get_attached_file( $id, true );
				if ( $file && self::within( $file, $root ) ) {
					foreach ( self::family( $id ) as $member ) {
						if ( is_link( $member ) || realpath( $member ) !== $member || ! is_file( $member ) || ! is_readable( $member ) ) { throw new RuntimeException( 'Private attachment family is incomplete or unsafe.' ); }
					}
					return 'already-private';
				}
				$journal = [ 'backup_sizes' => get_post_meta( $id, '_wp_attachment_backup_sizes', true ), 'attached_file' => get_post_meta( $id, '_wp_attached_file', true ), 'metadata' => wp_get_attachment_metadata( $id, true ), 'files' => [] ];
			}

			$uploads = wp_get_upload_dir();
			$source_root = realpath( $uploads['basedir'] );
			$original = $journal['attached_file'] ?? '';
			if ( ! $source_root || ! is_string( $original ) || '' === $original || ! is_array( $journal['files'] ?? null ) || ! array_key_exists( 'metadata', $journal ) || ! array_key_exists( 'backup_sizes', $journal ) ) {
				throw new RuntimeException( 'The original attachment path or recovery journal is unavailable.' );
			}
			$original = path_is_absolute( $original ) ? $original : $uploads['basedir'] . '/' . $original;
			$target = $directory . '/files/' . basename( $original );
			$expected_metadata = $journal['metadata'];
			if ( is_array( $expected_metadata ) ) { $expected_metadata['file'] = $target; }
			$current_file = get_post_meta( $id, '_wp_attached_file', true );
			$current_metadata = wp_get_attachment_metadata( $id, true );
			if ( ! in_array( $current_file, [ $journal['attached_file'], $target ], true ) || ( $current_metadata !== $journal['metadata'] && $current_metadata !== $expected_metadata ) || get_post_meta( $id, '_wp_attachment_backup_sizes', true ) !== $journal['backup_sizes'] ) {
				throw new RuntimeException( 'Attachment metadata changed after staging; resolve the conflict before continuing.' );
			}
			$family = self::family( $id, $original );
			$recorded = [];
			foreach ( $journal['files'] as $entry ) {
				$source = $entry['source'] ?? null;
				$hash = $entry['hash'] ?? null;
				if ( ! in_array( $source, $family, true ) || isset( $recorded[ $source ] ) || ! is_string( $hash ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $hash ) ) {
					throw new RuntimeException( 'The recovery journal does not match the attachment family.' );
				}
				$recorded[ $source ] = true;
			}
			if ( $resuming && array_diff( self::family( $id, $original, false ), array_keys( $recorded ) ) ) {
				throw new RuntimeException( 'The recovery journal is missing an original file record.' );
			}
			foreach ( $family as $source ) {
				$exists = self::has_public_source( $source, $source_root );
				self::assert_exclusive( $id, $source );
				if ( isset( $recorded[ $source ] ) ) {
					continue;
				}
				// Older journals can omit companions, even after the main file moved.
				$hash = $exists ? hash_file( 'sha256', $source ) : false;
				if ( false === $hash ) {
					throw new RuntimeException( 'A missing or unreadable legacy file could not be added to the recovery journal.' );
				}
				$journal['files'][] = [ 'source' => $source, 'hash' => $hash ];
			}
			if ( count( $recorded ) !== count( $family ) ) {
				update_post_meta( $id, self::JOURNAL, $journal );
				if ( get_post_meta( $id, self::JOURNAL, true ) !== $journal ) { throw new RuntimeException( 'Could not persist recovery journal.' ); }
			}
			foreach ( [ 'backup', 'files' ] as $folder ) {
				$path = $directory . '/' . $folder;
				if ( ! wp_mkdir_p( $path ) || realpath( $path ) !== $path ) { throw new RuntimeException( 'Unsafe recovery directory.' ); }
			}
			foreach ( $journal['files'] as $entry ) {
				$backup = $directory . '/backup/' . basename( $entry['source'] );
				$exists = self::has_public_source( $entry['source'], $source_root );
				if ( $exists && hash_file( 'sha256', $entry['source'] ) !== $entry['hash'] ) { throw new RuntimeException( 'Legacy source changed; no further files were retired.' ); }
				self::verified_copy( $exists ? $entry['source'] : $backup, $backup, $entry['hash'] );
				self::verified_copy( $backup, $directory . '/files/' . basename( $entry['source'] ), $entry['hash'] );
			}
			if ( $stage_only ) { return 'staged-not-secured'; }
			update_post_meta( $id, '_wp_attached_file', $target );
			$metadata = $journal['metadata'];
			if ( is_array( $metadata ) ) { $metadata['file'] = $target; update_post_meta( $id, '_wp_attachment_metadata', $metadata ); }
			if ( get_attached_file( $id, true ) !== $target || ( is_array( $metadata ) && wp_get_attachment_metadata( $id, true ) !== $metadata ) ) { throw new RuntimeException( 'Metadata update failed; recovery copies and original files are retained.' ); }
			foreach ( $journal['files'] as $entry ) {
				$source = $entry['source'];
				clearstatcache( true, $source );
				if ( self::has_public_source( $source, $source_root ) && ( hash_file( 'sha256', $source ) !== $entry['hash'] || ! unlink( $source ) ) ) { throw new RuntimeException( 'Public copy changed or could not be retired; relocation remains incomplete. Retry and keep server deny protection in place.' ); }
				clearstatcache( true, $source );
				if ( self::has_public_source( $source, $source_root ) ) { throw new RuntimeException( 'A public copy remains; relocation is incomplete.' ); }
			}
			return 'secured';
		} catch ( RuntimeException $error ) {
			return new WP_Error( 'yoohw_relocation', $error->getMessage() );
		} finally {
			flock( $lock, LOCK_UN ); fclose( $lock );
		}
	}

	/** wp ysp attachments inventory [--after=<id>] [--limit=<n>] | secure <id> [--stage-only] */
	public static function command( array $args, array $options ): void {
		if ( 'verify' === ( $args[0] ?? '' ) ) {
			$result = YoOhw_Support_Settings::uses_isolated_storage() ? self::isolated_directory( true, true ) : self::verify( true );
			if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
			WP_CLI::success( 'Private storage filesystem and HTTP checks passed. Hosting aliases must also be audited by the operator.' ); return;
		}
		if ( YoOhw_Support_Settings::uses_isolated_storage() ) { WP_CLI::error( 'Select WordPress posts/comments storage; isolated mode does not migrate attachments.' ); }
		if ( 'secure' === ( $args[0] ?? '' ) && ! empty( $args[1] ) && ctype_digit( $args[1] ) ) {
			$result = self::secure( (int) $args[1], isset( $options['stage-only'] ) );
			if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
			WP_CLI::success( $result ); return;
		}
		if ( 'inventory' !== ( $args[0] ?? '' ) ) { WP_CLI::error( 'Use inventory [--after=<id>] [--limit=100] or secure <id> [--stage-only].' ); }
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID > %d ORDER BY ID LIMIT %d", absint( $options['after'] ?? 0 ), min( 100, max( 1, absint( $options['limit'] ?? 100 ) ) ) ) );
		foreach ( $ids as $id ) {
			if ( YoOhw_Protected_Attachments::topic_id_for_attachment( $id ) ) { WP_CLI::line( 'owned-attachment ' . $id ); }
		}
		WP_CLI::line( 'next-after=' . ( $ids ? end( $ids ) : 'end' ) );
	}
}
