<?php

defined( 'ABSPATH' ) || exit;

/** Private export and confirmed Trash operations for isolated conversations. */
final class YoOhw_Isolated_Data_Tools {

	const EXPORT_ACTION = 'yoohw_isolated_export';
	const PURGE_ACTION  = 'yoohw_isolated_purge';
	const PURGE_LIMIT   = 500;

	public static function init(): void {
		add_action( 'admin_post_' . self::EXPORT_ACTION, [ __CLASS__, 'download' ] );
		add_action( 'admin_post_' . self::PURGE_ACTION, [ __CLASS__, 'handle_purge' ] );
	}

	public static function can_export(): bool {
		return YoOhw_Support_Settings::uses_isolated_storage() && current_user_can( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS )
			&& current_user_can( YoOhw_Support_Capabilities::EXPORT_TOPICS );
	}

	private static function current_authority( string $capability ): bool {
		$id = get_current_user_id();
		if ( ! $id ) {
			return false;
		}
		wp_cache_delete( $id, 'users' );
		wp_cache_delete( $id, 'user_meta' );
		$roles = wp_roles();
		wp_cache_delete( $roles->role_key, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$roles->for_site();
		if ( ! $roles->roles ) {
			return false;
		}
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':site_admins', 'site-options' );
		}
		$user = get_userdata( $id );
		return $user && user_can( $user, YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) && user_can( $user, $capability );
	}

	private static function denied(): void {
		nocache_headers();
		wp_die( esc_html__( 'You are not allowed to use this support data tool.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
	}

	public static function download(): void {
		global $wpdb;
		$show_errors = $wpdb->hide_errors();
		try {
			if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::can_export()
				|| ! self::current_authority( YoOhw_Support_Capabilities::EXPORT_TOPICS ) || ! YoOhw_Support_Database::data_tools_policy() ) {
				self::denied();
			}
			check_admin_referer( self::EXPORT_ACTION );
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			nocache_headers();
			header( 'Cache-Control: private, no-store, max-age=0' );
			header( 'Content-Type: application/json; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="support-conversations.json"' );
			header( 'X-Content-Type-Options: nosniff' );
			self::write_export();
		} finally {
			$wpdb->show_errors( $show_errors );
		}
		exit;
	}

	public static function write_export(): void {
		global $wpdb;
		$show_errors = $wpdb->hide_errors();
		try {
			self::stream_export();
		} finally {
			$wpdb->show_errors( $show_errors );
		}
	}

	private static function stream_export(): void {
		$bounds = YoOhw_Support_Database::export_bounds();
		$complete = null !== $bounds;
		$after = 0;
		echo '{"version":1,"timezone":"UTC","topics":[';
		while ( $complete && $after < (int) $bounds['topic'] ) {
			$policy = YoOhw_Support_Database::data_tools_policy();
			if ( ! $policy || ! self::current_authority( YoOhw_Support_Capabilities::EXPORT_TOPICS ) ) {
				$complete = false;
				break;
			}
			$topics = YoOhw_Support_Database::export_batch( 0, $after, (int) $bounds['topic'], $policy );
			if ( ! $topics ) {
				$complete = null !== $topics;
				break;
			}
			foreach ( $topics as $topic ) {
				$topic['id'] = (int) $topic['id'];
				$topic['author_id'] = (int) $topic['author_id'];
				$topic['category_id'] = (int) $topic['category_id'];
				$json = wp_json_encode( $topic );
				if ( false === $json ) {
					$complete = false;
					break 2;
				}
				echo $after ? ',' : '';
				echo substr( $json, 0, -1 ) . ',"replies":['; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download; each row is JSON-encoded.
				$after = (int) $topic['id'];
				$reply_after = 0;
				while ( $reply_after < (int) $bounds['reply'] ) {
					$policy = YoOhw_Support_Database::data_tools_policy();
					if ( ! $policy || ! self::current_authority( YoOhw_Support_Capabilities::EXPORT_TOPICS ) ) {
						$complete = false;
						break;
					}
					$replies = YoOhw_Support_Database::export_batch( $after, $reply_after, (int) $bounds['reply'], $policy );
					if ( ! $replies ) {
						$complete = null !== $replies;
						break;
					}
					foreach ( $replies as $reply ) {
						$reply['id'] = (int) $reply['id'];
						$reply['author_id'] = (int) $reply['author_id'];
						$json = wp_json_encode( $reply );
						if ( false === $json ) {
							$complete = false;
							break 2;
						}
						echo $reply_after ? ',' : '';
						echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
						$reply_after = (int) $reply['id'];
					}
				}
				echo ']}';
				if ( ! $complete ) {
					break;
				}
			}
		}
		echo $complete ? '],"complete":true}' : '],"complete":false}';
	}

	public static function purge_url( string $scope, int $topic = 0, int $reply = 0 ): string {
		return YoOhw_Support_Admin_Topics::page_url( [ 'confirm_purge' => $scope, 'purge_topic' => $topic, 'purge_reply' => $reply ] );
	}

	private static function value( array $input, string $name ): string {
		return isset( $input[ $name ] ) && is_string( $input[ $name ] ) ? sanitize_text_field( wp_unslash( $input[ $name ] ) ) : '';
	}

	private static function scope( array $input ): array {
		$scope = self::value( $input, 'confirm_purge' );
		$topic = filter_var( self::value( $input, 'purge_topic' ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		$reply = filter_var( self::value( $input, 'purge_reply' ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		if ( ( 'topics' === $scope && 0 === $topic && 0 === $reply ) || ( 'topic' === $scope && $topic > 0 && 0 === $reply )
			|| ( 'replies' === $scope && $topic > 0 && 0 === $reply ) || ( 'reply' === $scope && $topic > 0 && $reply > 0 ) ) {
			return [ $scope, $topic, $reply ];
		}
		wp_die( esc_html__( 'Invalid support Trash selection.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		return [];
	}

	private static function nonce_action( string $scope, int $topic, int $reply, string $digest ): string {
		return self::PURGE_ACTION . ':' . $scope . ':' . $topic . ':' . $reply . ':' . $digest;
	}

	private static function selection_digest( array $rows ): string {
		return hash( 'sha256', wp_json_encode( $rows ) );
	}

	private static function return_url( int $parent ): string {
		return YoOhw_Support_Admin_Topics::page_url( $parent ? [ 'topic_id' => $parent ] : [ 'topic_status' => 'trash' ] );
	}

	public static function confirm(): void {
		if ( ! self::current_authority( YoOhw_Support_Capabilities::MANAGE_TOPICS ) || ! YoOhw_Support_Database::data_tools_policy() ) {
			self::denied();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Read-only confirmation. scope() validates the supplied fields.
		[ $scope, $topic, $reply ] = self::scope( $_GET );
		$parent = in_array( $scope, [ 'reply', 'replies' ], true ) ? $topic : 0;
		$id = 'topic' === $scope ? $topic : $reply;
		$rows = YoOhw_Support_Database::trash_targets( $parent, $id, self::PURGE_LIMIT + 1 );
		if ( null === $rows ) {
			wp_die( esc_html__( 'Could not read the support Trash. Try again.', 'yoohw-support-portal' ), '', [ 'response' => 503 ] );
		}
		if ( ! $rows ) {
			wp_die( esc_html__( 'There are no matching items in the support Trash.', 'yoohw-support-portal' ), '', [ 'response' => 404, 'back_link' => true ] );
		}
		$has_more = count( $rows ) > self::PURGE_LIMIT;
		$rows = array_slice( $rows, 0, self::PURGE_LIMIT );
		$digest = self::selection_digest( $rows );
		$topic_record = $id && ! $parent ? YoOhw_Support_Database::get_topic_by_id( $id, true ) : null;
		$parent_topic = $parent ? YoOhw_Support_Database::get_topic_by_id( $parent ) : null;
		$descriptions = [
			'topic' => __( 'Permanently delete this topic, every reply in it, and their owned files.', 'yoohw-support-portal' ),
			'reply' => __( 'Permanently delete this reply and its owned files.', 'yoohw-support-portal' ),
			'topics' => __( 'Permanently delete the confirmed topics in Trash, including their replies and owned files. Search and list filters do not change this selection.', 'yoohw-support-portal' ),
			'replies' => __( 'Permanently delete the confirmed replies in Trash for this topic, including their owned files.', 'yoohw-support-portal' ),
		];
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $id ? __( 'Delete Permanently', 'yoohw-support-portal' ) : __( 'Empty Trash', 'yoohw-support-portal' ) ); ?></h1>
			<?php if ( $topic_record ) : ?>
				<h2><?php echo esc_html( $topic_record['title'] ); ?></h2>
			<?php elseif ( $parent_topic ) : ?>
				<h2><?php echo esc_html( $parent_topic['title'] ); ?></h2>
			<?php endif; ?>
			<?php if ( 'reply' === $scope ) : ?>
				<p><?php /* translators: %d: Reply ID. */ printf( esc_html__( 'Reply #%d', 'yoohw-support-portal' ), absint( $reply ) ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( $descriptions[ $scope ] ); ?></p>
			<?php if ( ! $id ) : ?>
				<p><?php /* translators: %s: Number of selected Trash items. */ printf( esc_html( _n( '%s item in this selection.', '%s items in this selection.', count( $rows ), 'yoohw-support-portal' ) ), esc_html( number_format_i18n( count( $rows ) ) ) ); ?></p>
			<?php endif; ?>
			<?php if ( $has_more ) : ?>
				<p><?php esc_html_e( 'Run Empty Trash again to confirm the remaining items after this batch.', 'yoohw-support-portal' ); ?></p>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'This action cannot be undone.', 'yoohw-support-portal' ); ?></strong></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::PURGE_ACTION ); ?>">
				<input type="hidden" name="confirm_purge" value="<?php echo esc_attr( $scope ); ?>">
				<input type="hidden" name="purge_topic" value="<?php echo esc_attr( $topic ); ?>">
				<input type="hidden" name="purge_reply" value="<?php echo esc_attr( $reply ); ?>">
				<input type="hidden" name="purge_digest" value="<?php echo esc_attr( $digest ); ?>">
				<?php wp_nonce_field( self::nonce_action( $scope, $topic, $reply, $digest ) ); ?>
				<p><label><input type="checkbox" name="purge_confirmed" value="1" required> <?php esc_html_e( 'I confirm the permanent deletion described above.', 'yoohw-support-portal' ); ?></label></p>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php echo esc_html( $id ? __( 'Delete Permanently', 'yoohw-support-portal' ) : __( 'Empty Trash', 'yoohw-support-portal' ) ); ?></button>
					<a class="button" href="<?php echo esc_url( self::return_url( $parent ) ); ?>"><?php esc_html_e( 'Cancel', 'yoohw-support-portal' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	public static function handle_purge(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! self::current_authority( YoOhw_Support_Capabilities::MANAGE_TOPICS )
			|| ! YoOhw_Support_Database::data_tools_policy() ) {
			self::denied();
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- All fields pass scope()/value() and are bound to the nonce below.
		[ $scope, $topic, $reply ] = self::scope( $_POST );
		$digest = self::value( $_POST, 'purge_digest' );
		$confirm = self::value( $_POST, 'purge_confirmed' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		check_admin_referer( self::nonce_action( $scope, $topic, $reply, $digest ) );
		if ( '1' !== $confirm || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) {
			wp_die( esc_html__( 'Confirm the permanent deletion before continuing.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		}
		if ( ! YoOhw_Support_Database::isolated_tables_are_transactional() ) {
			wp_die( esc_html__( 'Permanent deletion requires transactional support tables.', 'yoohw-support-portal' ), '', [ 'response' => 503 ] );
		}

		$parent = in_array( $scope, [ 'reply', 'replies' ], true ) ? $topic : 0;
		$id = 'topic' === $scope ? $topic : $reply;
		$targets = YoOhw_Support_Database::trash_targets( $parent, $id, self::PURGE_LIMIT );
		if ( null === $targets ) {
			wp_die( esc_html__( 'Could not read the support Trash. Try again.', 'yoohw-support-portal' ), '', [ 'response' => 503 ] );
		}
		if ( ! hash_equals( $digest, self::selection_digest( $targets ) ) ) {
			wp_die( esc_html__( 'The Trash selection changed. Return to Trash and confirm the current selection.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}
		[ $deleted, $pending ] = self::purge_trash( $parent, $targets );
		wp_safe_redirect( add_query_arg( [
			'yoohw_bulk_result' => $pending ? 'purge_incomplete' : 'purged',
			'yoohw_bulk_count'  => $deleted,
		], self::return_url( $parent ) ), 303 );
		exit;
	}

	private static function purge_trash( int $parent, array $targets ): array {
		$deleted = 0;
		$pending = false;
		foreach ( $targets as $target ) {
			$policy = YoOhw_Support_Database::data_tools_policy();
			if ( ! $policy || ! self::current_authority( YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) {
				return [ $deleted, true ];
			}
			$result = self::purge_item( $parent, (int) $target['id'], $target['trashed_at'], $policy );
			$deleted += 'deleted' === $result ? 1 : 0;
			$pending = $pending || 'error' === $result;
		}
		return [ $deleted, $pending ];
	}

	private static function purge_item( int $parent, int $id, string $stamp, string $policy ): string {
		$claimed = YoOhw_Support_Database::claim_purge( $parent, $id, $stamp, $policy );
		if ( false === $claimed || ! YoOhw_Support_Database::data_tools_policy() ) {
			return 'error';
		}
		$rows = YoOhw_Support_Database::claimed_purge( $parent, $id, $stamp );
		if ( null === $rows ) {
			return 'error';
		}
		if ( ! $rows ) {
			return 'skipped';
		}

		$topic_id = $parent ?: $id;
		if ( ! YoOhw_Isolated_Attachments::purge_owned_manifest( $rows[0]['attachment_ids'], $topic_id, $parent ? $id : 0 ) ) {
			return 'error';
		}
		if ( ! $parent ) {
			$after = 0;
			do {
				$replies = YoOhw_Support_Database::purge_reply_manifests( $id, $stamp, $after );
				if ( null === $replies ) {
					return 'error';
				}
				foreach ( $replies as $reply ) {
					$after = (int) $reply['id'];
					if ( ! YoOhw_Isolated_Attachments::purge_owned_manifest( $reply['attachment_ids'], $id, 0 ) ) {
						return 'error';
					}
				}
			} while ( $replies );
		}
		$policy = YoOhw_Support_Database::data_tools_policy();
		if ( ! $policy || ! self::current_authority( YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) {
			return 'error';
		}
		$changed = YoOhw_Support_Database::finish_purge( $parent, $id, $stamp, $policy );
		return is_int( $changed ) && $changed > 0 ? 'deleted' : 'error';
	}
}
