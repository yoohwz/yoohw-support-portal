<?php

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-yoohw-support-private-storage.php';

/** Files owned by isolated support records, with no WordPress media records. */
final class YoOhw_Isolated_Attachments {

	const ACTION = 'yoohw_isolated_attachment';

	public static function init(): void {
		YoOhw_Support_Private_Storage::init();
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'serve' ] );
		add_action( 'admin_post_nopriv_' . self::ACTION, [ __CLASS__, 'deny' ] );
		add_filter( 'yoohw_extra_support_non_admin_admin_post_actions', static function ( array $actions ): array {
			$actions[] = self::ACTION;
			return $actions;
		} );
	}

	/** @return int|WP_Error The new record ID, or a failure with no published partial upload. */
	public static function submit( string $context, array $data ) {
		$uploads = YoOhw_Shortcode::validate_attachment_uploads( 'yoohw_attachments', $context );
		if ( ! $uploads ) {
			return 'reply' === $context ? YoOhw_Support_Database::create_reply( $data ) : YoOhw_Support_Database::create_topic( $data );
		}

		$files = self::store( $uploads );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		$data['private_files'] = $files;
		$id = 'reply' === $context ? YoOhw_Support_Database::create_reply( $data ) : YoOhw_Support_Database::create_topic( $data );
		if ( is_wp_error( $id ) && false === YoOhw_Support_Database::attachment_manifest_exists( $files, (int) ( $data['topic_id'] ?? 0 ) ) ) {
			$directory = YoOhw_Support_Private_Storage::isolated_directory();
			if ( ! is_wp_error( $directory ) ) {
				self::discard( $directory, $files );
			}
		}
		return $id;
	}

	public static function submission_error( WP_Error $error, int $default ): void {
		$status = $error->get_error_data();
		wp_die( esc_html( $error->get_error_message() ), '', [ 'response' => absint( is_int( $status ) ? $status : $default ), 'back_link' => true ] );
	}

	/** @return array|WP_Error */
	private static function store( array $uploads ) {
		$detector = class_exists( 'finfo' ) ? new finfo( FILEINFO_MIME_TYPE ) : null;
		if ( ! $detector ) {
			return new WP_Error( 'yoohw_isolated_fileinfo', __( 'PHP Fileinfo is required for isolated attachment uploads.', 'yoohw-support-portal' ), 503 );
		}
		foreach ( $uploads as $file ) {
			if ( ! is_uploaded_file( $file['tmp_name'] ) || filesize( $file['tmp_name'] ) <= 0 ) {
				return new WP_Error( 'yoohw_isolated_file_upload', __( 'One of the attachments did not upload correctly.', 'yoohw-support-portal' ), 400 );
			}
			$mime = $detector->file( $file['tmp_name'] );
			$zip_match = 'application/zip' === $file['type'] && in_array( $mime, [ 'application/x-zip', 'application/x-zip-compressed' ], true );
			if ( $file['type'] !== $mime && ! $zip_match ) {
				return new WP_Error( 'yoohw_isolated_file_type', __( 'The contents of an attachment do not match its file type.', 'yoohw-support-portal' ), 400 );
			}
		}

		$directory = YoOhw_Support_Private_Storage::isolated_directory( true );
		if ( is_wp_error( $directory ) ) {
			return new WP_Error( 'yoohw_isolated_storage', __( 'Private attachment storage is unavailable. Contact the site administrator before retrying.', 'yoohw-support-portal' ), 503 );
		}

		$staged = [];
		foreach ( $uploads as $file ) {
			$key = str_replace( '-', '', wp_generate_uuid4() );
			$path = $directory . '/' . $key;
			// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- PHP enforces authentic upload origin while targeting a verified private path outside the public WordPress media flow.
			if ( file_exists( $path ) || is_link( $path ) || ! move_uploaded_file( $file['tmp_name'], $path ) ) {
				self::discard( $directory, $staged );
				return new WP_Error( 'yoohw_isolated_file_store', __( 'An attachment could not be saved. Try uploading the files again.', 'yoohw-support-portal' ), 503 );
			}
			$staged[ $key ] = [
				'name' => sanitize_file_name( $file['name'] ) ?: 'attachment',
				'mime' => $file['type'],
				'size' => (int) filesize( $path ),
			];
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set local private permissions before publishing the manifest.
			if ( ! chmod( $path, 0600 ) || realpath( $path ) !== $path ) {
				self::discard( $directory, $staged );
				return new WP_Error( 'yoohw_isolated_file_store', __( 'An attachment could not be saved with private permissions.', 'yoohw-support-portal' ), 503 );
			}
		}
		return $staged;
	}

	/** Remove only unpublished files made by this submission. */
	private static function discard( string $directory, array $files ): void {
		foreach ( array_keys( $files ) as $key ) {
			$path = $directory . '/' . $key;
			clearstatcache( true, $path );
			if ( ! is_link( $path ) && realpath( $path ) === $path && is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this request's validated unpublished path.
				unlink( $path );
			}
		}
	}

	private static function nonce_action( int $topic_id, int $reply_id, string $key ): string {
		return self::ACTION . '_' . $topic_id . '_' . $reply_id . '_' . $key;
	}

	private static function url( int $topic_id, int $reply_id, string $key, bool $download ): string {
		return add_query_arg(
			[
				'action'      => self::ACTION,
				'topic_id'    => $topic_id,
				'reply_id'    => $reply_id,
				'file'        => $key,
				'download'    => (int) $download,
				'_wpnonce'    => wp_create_nonce( self::nonce_action( $topic_id, $reply_id, $key ) ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	private static function valid_file( string $key, array $file ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/D', $key )
			&& isset( $file['name'], $file['mime'], $file['size'] )
			&& is_string( $file['name'] ) && '' !== $file['name'] && is_int( $file['size'] ) && $file['size'] > 0
			&& in_array( $file['mime'], YoOhw_Support_Settings::attachment_mimes( [ 'images', 'video', 'zip' ] ), true );
	}

	/** @return array|null An authorized, canonical file with metadata, or no access. */
	public static function resolve( int $topic_id, int $reply_id, string $key ): ?array {
		if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ! is_user_logged_in() ) {
			return null;
		}
		$record = YoOhw_Support_Database::get_attachment_record( $topic_id, $reply_id );
		if ( ! $record || ! YoOhw_Support_Controller::current_user_can_view_isolated_topic( $record ) ) {
			return null;
		}
		$file = $record['private_files'][ $key ] ?? null;
		if ( ! is_array( $file ) || ! self::valid_file( $key, $file ) ) {
			return null;
		}
		$directory = YoOhw_Support_Private_Storage::isolated_directory();
		if ( is_wp_error( $directory ) ) {
			return null;
		}
		$path = $directory . '/' . $key;
		clearstatcache( true, $path );
		if ( is_link( $path ) || realpath( $path ) !== $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		return [ 'path' => $path ] + $file;
	}

	/** Remove only files in a claimed isolated manifest, preserving unrelated references. */
	public static function purge_owned_manifest( ?string $raw, int $topic_id, int $reply_id ): bool {
		if ( null === $raw || '' === $raw ) {
			return true;
		}
		$manifest = json_decode( $raw, true );
		if ( ! is_array( $manifest ) ) {
			return false;
		}
		// Legacy numeric IDs never establish ownership of Media Library files.
		if ( ! array_key_exists( 'isolated_files', $manifest ) ) {
			return true;
		}
		$files = $manifest['isolated_files'];
		if ( ! is_array( $files ) ) {
			return false;
		}
		if ( ! $files ) {
			return true;
		}
		$directory = YoOhw_Support_Private_Storage::isolated_directory();
		if ( is_wp_error( $directory ) || ! is_readable( $directory ) || ! is_executable( $directory ) ) {
			return false;
		}
		foreach ( $files as $key => $file ) {
			if ( ! is_string( $key ) || ! is_array( $file ) || ! self::valid_file( $key, $file ) ) {
				return false;
			}
			$shared = YoOhw_Support_Database::purge_file_is_shared( $key, $topic_id, $reply_id );
			if ( null === $shared || ! YoOhw_Support_Database::data_tools_policy() ) {
				return false;
			}
			if ( $shared ) {
				continue;
			}
			$path = $directory . '/' . $key;
			clearstatcache( true );
			if ( realpath( $directory ) !== $directory || is_link( $directory ) || ! is_readable( $directory ) || ! is_executable( $directory ) || is_link( $path ) ) {
				return false;
			}
			if ( ! file_exists( $path ) ) {
				continue;
			}
			if ( realpath( $path ) !== $path || ! is_file( $path ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- The exact owned canonical path must not be rewritten by a deletion filter.
			if ( ! unlink( $path ) ) {
				// A concurrent retry may already have removed this same file.
				clearstatcache( true, $path );
				if ( file_exists( $path ) || is_link( $path ) ) {
					return false;
				}
			}
		}
		return true;
	}

	public static function deny(): void {
		nocache_headers();
		wp_die( esc_html__( 'Attachment not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
	}

	public static function serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Values define the expected nonce, verified before looking up any file.
		$topic_id = filter_var( wp_unslash( $_GET['topic_id'] ?? '' ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		$reply_id = filter_var( wp_unslash( $_GET['reply_id'] ?? '' ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Below, the raw key must match the complete generated pattern before any lookup.
		$key = isset( $_GET['file'] ) && is_string( $_GET['file'] ) ? wp_unslash( $_GET['file'] ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$download = isset( $_GET['download'] ) && is_string( $_GET['download'] ) && '1' === sanitize_key( wp_unslash( $_GET['download'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) || ! $topic_id || false === $reply_id
			|| ! preg_match( '/^[0-9a-f]{32}$/D', $key ) || ! wp_verify_nonce( $nonce, self::nonce_action( $topic_id, $reply_id, $key ) ) ) {
			self::deny();
		}
		$file = self::resolve( $topic_id, $reply_id, $key );
		if ( ! $file ) {
			self::deny();
		}
		$download = $download || 'application/zip' === $file['mime'] || ! YoOhw_Support_Settings::attachment_previews_enabled();
		YoOhw_Support_Private_Storage::stream( $file['path'], $file['mime'], $file['name'], $download );
	}

	public static function output( int $topic_id, int $reply_id, array $files ): void {
		if ( ! $files ) {
			return;
		}
		$preview = YoOhw_Support_Settings::attachment_previews_enabled();
		?>
		<ul class="yoohw-attachments" aria-label="<?php esc_attr_e( 'Attachments', 'yoohw-support-portal' ); ?>">
			<?php foreach ( $files as $key => $file ) : ?>
				<?php if ( ! is_string( $key ) || ! is_array( $file ) || ! self::valid_file( $key, $file ) ) { continue; } ?>
				<li class="yoohw-attachment">
					<?php if ( $preview && 0 === strpos( $file['mime'], 'image/' ) ) : ?>
						<img class="yoohw-attachment-image" loading="lazy" decoding="async" src="<?php echo esc_url( self::url( $topic_id, $reply_id, $key, false ) ); ?>" alt="<?php echo esc_attr( $file['name'] ); ?>">
					<?php elseif ( $preview && 0 === strpos( $file['mime'], 'video/' ) ) : ?>
						<video class="yoohw-attachment-video" controls preload="metadata" src="<?php echo esc_url( self::url( $topic_id, $reply_id, $key, false ) ); ?>"></video>
					<?php endif; ?>
					<a class="yoohw-attachment-file-card" href="<?php echo esc_url( self::url( $topic_id, $reply_id, $key, true ) ); ?>" download>
						<span class="yoohw-attachment-file-info">
							<span class="yoohw-attachment-file-name"><?php echo esc_html( $file['name'] ); ?></span>
							<span class="yoohw-attachment-file-meta"><?php echo esc_html( size_format( $file['size'] ) ); ?></span>
						</span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}
}
