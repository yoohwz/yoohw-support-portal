<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YoOhw_Support_Email_Settings {

	const RETRY_HOOK = 'yoohw_retry_topic_notification';

	public static function init(): void {
		add_filter( 'pre_update_option_' . YoOhw_Support_Settings::OPTION_NAME, [ __CLASS__, 'prepare_update' ], 10, 2 );
		add_action( 'update_option_' . YoOhw_Support_Settings::OPTION_NAME, [ __CLASS__, 'cancel_disabled_retries' ], 10, 2 );
		add_action( 'add_option_' . YoOhw_Support_Settings::OPTION_NAME, static function ( $name, $value ) { self::cancel_disabled_retries( [], $value ); }, 10, 2 );
		add_filter( 'option_page_capability_yoohw_support_portal', static function () { return YoOhw_Support_Capabilities::MANAGE_SETTINGS; } );
		add_action( 'admin_post_yoohw_support_email_preview', [ __CLASS__, 'handle_preview' ] );
		add_action( 'admin_post_yoohw_support_email_test', [ __CLASS__, 'handle_test' ] );
	}

	public static function defaults(): array {
		return [
			'email_from_name'       => '',
			'email_from_address'    => '',
			'email_admin_recipient' => '',
			'email_notify_admin'   => '1',
			'email_notify_author'  => '1',
			'email_notify_reply'   => '1',
			'email_notify_followup' => '1',
			'email_notify_close'    => '1',
			'email_followup_hours' => null,
			'email_close_hours'    => null,
			'email_global_template' => '1',
			'email_show_site_icon'  => '1',
			'email_resume_after'    => [],
			'isolated_email_admin_recipient' => '',
			'isolated_email_admin'  => '0',
			'isolated_email_owner'  => '0',
			'isolated_email_participants' => '0',
			'isolated_email_generation'   => [],
			'isolated_email_followup_hours' => 0,
			'isolated_email_close_hours'    => 0,
			'isolated_reminder_after'       => [],
		];
	}

	public static function enabled( string $type ): bool {
		// A long-running worker must observe a different request disabling this type.
		// Keep get_option filters, but discard its per-request caches at send boundaries.
		self::refresh_option_cache( YoOhw_Support_Settings::OPTION_NAME );
		if ( in_array( $type, [ 'followup', 'close' ], true ) ) {
			return self::reminder_hours( $type ) > 0 && ( 'close' !== $type || YoOhw_Support_Settings::auto_resolve_hours() > self::reminder_hours( 'close' ) );
		}
		return in_array( $type, [ 'admin', 'author', 'reply', 'followup', 'close' ], true ) && YoOhw_Support_Settings::feature_enabled( 'email_notify_' . $type );
	}

	public static function reminder_hours( string $type, ?array $settings = null ): int {
		if ( ! in_array( $type, [ 'followup', 'close' ], true ) ) {
			return 0;
		}
		$settings = $settings ?? YoOhw_Support_Settings::get();
		$value = $settings['email_' . $type . '_hours'] ?? null;
		// Preserve saved switches until an explicit duration has been saved.
		return null === $value ? ( empty( $settings['email_notify_' . $type] ) ? 0 : ( 'followup' === $type ? 12 : 24 ) ) : (int) $value;
	}

	private static function refresh_option_cache( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	public static function reminder_allowed( string $type, int $comment_id ): bool {
		if ( ! self::enabled( $type ) ) {
			return false;
		}
		$cutoffs = YoOhw_Support_Settings::get()['email_resume_after'];
		return $comment_id > (int) ( $cutoffs[$type] ?? 0 );
	}

	public static function admin_recipient(): string {
		return YoOhw_Support_Settings::get()['email_admin_recipient'] ?: sanitize_email( get_option( 'admin_email' ) );
	}

	public static function isolated_channels(): array {
		return [ 'admin', 'owner', 'participants' ];
	}

	public static function isolated_settings( bool $fresh = false ): array {
		if ( $fresh ) {
			self::refresh_option_cache( YoOhw_Support_Settings::OPTION_NAME );
			self::refresh_option_cache( 'admin_email' );
		}
		return YoOhw_Support_Settings::get();
	}

	public static function isolated_address( array $settings ): string {
		return strtolower( sanitize_email( $settings['isolated_email_admin_recipient'] ?: get_option( 'admin_email' ) ) );
	}

	public static function address_fingerprint( string $email ): string {
		return hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
	}

	public static function new_isolated_event( bool $reply ): array {
		$settings = self::isolated_settings();
		$policy   = [];
		if ( YoOhw_Support_Settings::STORAGE_ISOLATED === $settings['dedicated_portal_mode'] ) {
			foreach ( $reply ? [ 'owner', 'participants' ] : [ 'admin' ] as $channel ) {
				$generation = $settings['isolated_email_generation'][ $channel ] ?? '';
				if ( ! empty( $settings[ 'isolated_email_' . $channel ] ) && $generation ) {
					$policy[ $channel ] = $generation;
				}
			}
		}
		if ( ! $policy ) {
			return [ null, null ];
		}
		$event = [ 'policy' => $policy ];
		if ( isset( $policy['admin'] ) ) {
			$event['admin_address'] = self::address_fingerprint( self::isolated_address( $settings ) );
		}
		return [ time(), wp_json_encode( $event ) ];
	}

	public static function sanitize( array $value, array $current ): array {
		$clean = array_intersect_key( $current, self::defaults() );
		foreach ( [ 'email_from_name', 'email_from_address', 'email_admin_recipient' ] as $key ) {
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			$raw = is_string( $value[$key] ) ? trim( wp_unslash( $value[$key] ) ) : null;
			if ( null === $raw || ( 'email_from_name' !== $key && '' !== $raw && ! is_email( $raw ) ) ) {
				add_settings_error( 'yoohw_support_portal', $key, __( 'Enter one valid email address per field. Invalid values were not saved.', 'yoohw-support-portal' ) );
				continue;
			}
			$clean[$key] = 'email_from_name' === $key ? sanitize_text_field( $raw ) : sanitize_email( $raw );
		}
		foreach ( [ 'email_notify_admin', 'email_notify_author', 'email_notify_reply', 'email_notify_followup', 'email_notify_close', 'email_global_template', 'email_show_site_icon' ] as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				$clean[$key] = in_array( $value[$key], [ '1', 1, true ], true ) ? '1' : '0';
			}
		}
		$isolated = YoOhw_Support_Settings::STORAGE_ISOLATED === ( $current['dedicated_portal_mode'] ?? '' );
		if ( $isolated ) {
			foreach ( self::isolated_channels() as $channel ) {
				$key = 'isolated_email_' . $channel;
				if ( array_key_exists( $key, $value ) ) {
					$clean[ $key ] = in_array( $value[ $key ], [ '1', 1, true ], true ) ? '1' : '0';
				}
			}
			if ( array_key_exists( 'isolated_email_admin_recipient', $value ) ) {
				$raw = is_string( $value['isolated_email_admin_recipient'] ) ? trim( wp_unslash( $value['isolated_email_admin_recipient'] ) ) : null;
				if ( null === $raw || ( '' !== $raw && ! is_email( $raw ) ) ) {
					add_settings_error( 'yoohw_support_portal', 'isolated_email_admin_recipient', __( 'Enter one valid email address for isolated topic notifications.', 'yoohw-support-portal' ) );
				} else {
					$clean['isolated_email_admin_recipient'] = sanitize_email( $raw );
				}
			}
		}
		foreach ( [ 'followup', 'close' ] as $type ) {
			$key = ( $isolated ? 'isolated_email_' : 'email_' ) . $type . '_hours';
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			// Null is the internal legacy fallback; a submitted empty string means off.
			if ( null === $value[$key] && null === ( $current[$key] ?? null ) ) {
				continue;
			}
			$raw = is_scalar( $value[$key] ) && ! is_bool( $value[$key] ) ? trim( (string) $value[$key] ) : null;
			$max = intdiv( PHP_INT_MAX, HOUR_IN_SECONDS );
			$hours = '' === $raw ? 0 : filter_var( $raw, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => $max ] ] );
			if ( null === $raw || false === $hours ) {
				add_settings_error( 'yoohw_support_portal', $key, __( 'Enter a non-negative whole number of hours for the reminder. Invalid values were not saved.', 'yoohw-support-portal' ) );
				continue;
			}
			$clean[$key] = $hours;
		}
		return $clean;
	}

	public static function prepare_update( $value, $old ): array {
		$value = is_array( $value ) ? $value : [];
		$old   = array_merge( self::defaults(), is_array( $old ) ? $old : [] );
		// Internal resume points are never accepted from a submitted form.
		$value['email_resume_after'] = $old['email_resume_after'];
		$previous_mode = $old['dedicated_portal_mode'] ?? '';
		$new_mode      = $value['dedicated_portal_mode'] ?? '';
		$generations  = [];
		foreach ( self::isolated_channels() as $channel ) {
			$key = 'isolated_email_' . $channel;
			if ( YoOhw_Support_Settings::STORAGE_ISOLATED !== $new_mode || empty( $value[ $key ] ) ) {
				continue;
			}
			$current = $old['isolated_email_generation'][ $channel ] ?? '';
			$address_changed = 'admin' === $channel && $old['isolated_email_admin_recipient'] !== ( $value['isolated_email_admin_recipient'] ?? '' );
			$generations[ $channel ] = $current && ! empty( $old[ $key ] ) && $previous_mode === $new_mode && ! $address_changed
				? $current
				: wp_generate_uuid4();
		}
		$value['isolated_email_generation'] = $generations;
		foreach ( [ 'followup', 'close' ] as $type ) {
			$key = 'email_' . $type . '_hours';
			if ( 0 === self::reminder_hours( $type, $old ) && self::reminder_hours( $type, array_merge( self::defaults(), $value ) ) > 0 ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Single bounded watermark; re-enabling must not backfill old reminders.
				$last = $wpdb->get_var( "SELECT MAX(comment_ID) FROM {$wpdb->comments}" );
				if ( $wpdb->last_error ) {
					$value[$key] = 0;
					add_settings_error( 'yoohw_support_portal', $key, __( 'The reminder could not be enabled. Please try saving again.', 'yoohw-support-portal' ) );
				} else {
					$value['email_resume_after'][$type] = (int) $last;
				}
			}
		}
		$value['isolated_reminder_after'] = $old['isolated_reminder_after'];
		if ( YoOhw_Support_Settings::STORAGE_ISOLATED === $new_mode ) {
			$enabled = static function ( array $policy, string $type ): bool {
				$hours = (int) ( $policy[ 'isolated_email_' . $type . '_hours' ] ?? 0 );
				return $hours > 0 && ( 'close' !== $type || (int) ( $policy['isolated_auto_resolve_hours'] ?? 0 ) > $hours );
			};
			foreach ( [ 'followup', 'close' ] as $type ) {
				if ( ! $enabled( $value, $type ) || ( $new_mode === $previous_mode && $enabled( $old, $type ) ) ) {
					continue;
				}
				$last = YoOhw_Support_Database::last_reply_id();
				if ( null === $last ) {
					$key = 'isolated_email_' . $type . '_hours';
					$value[ $key ] = 0;
					add_settings_error( 'yoohw_support_portal', $key, __( 'The reminder could not be enabled. Please try saving again.', 'yoohw-support-portal' ) );
				} else {
					$value['isolated_reminder_after'][ $type ] = $last;
				}
			}
		}

		return $value;
	}

	public static function suppress( string $type, int $id ): void {
		update_metadata( 'admin' === $type ? 'post' : 'comment', $id, '_yoohw_email_suppressed_' . $type . '_v1', 1 );
		wp_clear_scheduled_hook( self::RETRY_HOOK, [ $type, $id ] );
	}

	public static function cancel_disabled_retries( $old, $value ): void {
		$value = array_merge( self::defaults(), is_array( $value ) ? $value : [] );
		// init may have cached cron before a different worker queued its retry.
		self::refresh_option_cache( 'cron' );
		if ( YoOhw_Support_Settings::STORAGE_ISOLATED === ( $old['dedicated_portal_mode'] ?? '' )
			&& YoOhw_Support_Settings::STORAGE_ISOLATED !== ( $value['dedicated_portal_mode'] ?? '' ) ) {
			wp_unschedule_hook( 'yoohw_isolated_mail' );
			wp_unschedule_hook( 'yoohw_isolated_lifecycle' );
		}
		foreach ( _get_cron_array() as $events ) {
			foreach ( $events[self::RETRY_HOOK] ?? [] as $event ) {
				$type = $event['args'][0] ?? '';
				$id   = (int) ( $event['args'][1] ?? 0 );
				if ( in_array( $type, [ 'admin', 'author', 'reply' ], true ) && empty( $value['email_notify_' . $type] ) ) {
					self::suppress( $type, $id );
				}
			}
		}
	}

	private static function authorize( string $action, string $method ): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to manage support email settings.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}
		if ( $method !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Invalid request method.', 'yoohw-support-portal' ), '', [ 'response' => 405 ] );
		}
		check_admin_referer( $action );
	}

	public static function handle_preview(): void {
		self::authorize( 'yoohw_support_email_preview', 'GET' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes the fixed sample and site settings.
		echo YoOhw_Support_Email_Template::sample_html();
		exit;
	}

	public static function handle_test(): void {
		self::authorize( 'yoohw_support_email_test', 'POST' );
		$raw = isset( $_POST['recipient'] ) && is_string( $_POST['recipient'] ) ? trim( wp_unslash( $_POST['recipient'] ) ) : '';
		$status = 'invalid';
		if ( is_email( $raw ) ) {
			$status = YoOhw_Support_Email_Template::send_test( sanitize_email( $raw ) ) ? 'accepted' : 'failed';
		}
		wp_safe_redirect( add_query_arg( [ 'page' => 'yoohw-support-portal', 'tab' => 'emails', 'email_test' => $status ], admin_url( 'options-general.php' ) ) );
		exit;
	}

	private static function text_field( string $key, string $label, string $placeholder, bool $email = false ): void {
		$settings = YoOhw_Support_Settings::get();
		$id = 'yoohw-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" id="' . esc_attr( $id ) . '" type="' . ( $email ? 'email' : 'text' ) . '" name="' . esc_attr( YoOhw_Support_Settings::OPTION_NAME . '[' . $key . ']' ) . '" value="' . esc_attr( $settings[$key] ) . '" placeholder="' . esc_attr( $placeholder ) . '"><p class="description">' . esc_html__( 'Leave blank to use the default shown above.', 'yoohw-support-portal' ) . '</p></td></tr>';
	}

	private static function checkbox( string $key, string $label ): void {
		$name = YoOhw_Support_Settings::OPTION_NAME . '[' . $key . ']';
		echo '<p><label><input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( YoOhw_Support_Settings::feature_enabled( $key ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}

	private static function reminder_field( string $type, string $label, string $description, bool $isolated, int $resolve_hours ): void {
		$key = ( $isolated ? 'isolated_email_' : 'email_' ) . $type . '_hours';
		$hours = $isolated ? (int) YoOhw_Support_Settings::get()[ $key ] : self::reminder_hours( $type );
		$id = 'yoohw-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input class="small-text" type="number" min="0" step="1" ' . ( 'close' === $type && $resolve_hours > 0 ? 'max="' . esc_attr( $resolve_hours - 1 ) . '" ' : '' ) . 'id="' . esc_attr( $id ) . '" name="' . esc_attr( YoOhw_Support_Settings::OPTION_NAME . '[' . $key . ']' ) . '" value="' . esc_attr( $hours ) . '"> ' . esc_html__( 'hours', 'yoohw-support-portal' ) . '<p class="description">' . esc_html( $description ) . '</p></td></tr>';
	}

	public static function render_fields(): void {
		$isolated = YoOhw_Support_Settings::uses_isolated_storage();
		?>
		<h2><?php esc_html_e( 'Sender', 'yoohw-support-portal' ); ?></h2>
		<p><?php esc_html_e( 'Used for Support Portal notifications and test messages. Your mail transport may override the sender.', 'yoohw-support-portal' ); ?></p>
		<table class="form-table" role="presentation">
		<?php
		self::text_field( 'email_from_name', __( 'From name', 'yoohw-support-portal' ), get_bloginfo( 'name' ) );
		self::text_field( 'email_from_address', __( 'From email', 'yoohw-support-portal' ), get_option( 'admin_email' ), true );
		?>
		</table>
		<h2><?php esc_html_e( 'Topic notifications', 'yoohw-support-portal' ); ?></h2>
		<table class="form-table" role="presentation">
		<?php self::text_field( $isolated ? 'isolated_email_admin_recipient' : 'email_admin_recipient', __( 'Admin notification recipient', 'yoohw-support-portal' ), get_option( 'admin_email' ), true ); ?>
		<tr><th scope="row"><?php esc_html_e( 'Notifications', 'yoohw-support-portal' ); ?></th><td>
		<?php
		self::checkbox( $isolated ? 'isolated_email_admin' : 'email_notify_admin', __( 'Notify the administrator when a new topic is published', 'yoohw-support-portal' ) );
		self::checkbox( $isolated ? 'isolated_email_owner' : 'email_notify_author', __( 'Notify the topic owner about new replies', 'yoohw-support-portal' ) );
		self::checkbox( $isolated ? 'isolated_email_participants' : 'email_notify_reply', __( 'Notify previous participants about new replies', 'yoohw-support-portal' ) );
		?>
		</td></tr></table>
		<?php if ( $isolated ) : ?>
			<p class="description"><?php esc_html_e( 'Changes apply to new events. These emails link to the portal. Failed sends retry after 15 minutes, up to three times per recipient.', 'yoohw-support-portal' ); ?></p>
		<?php endif; ?>
		<h3><?php esc_html_e( 'Reminders', 'yoohw-support-portal' ); ?></h3>
		<table class="form-table" role="presentation">
		<?php
		$resolve_hours = $isolated ? (int) YoOhw_Support_Settings::get()['isolated_auto_resolve_hours'] : YoOhw_Support_Settings::auto_resolve_hours();
		self::reminder_field( 'followup', __( 'Support follow-up', 'yoohw-support-portal' ), __( 'Hours counted on working days after the latest customer reply to remind support. Leave empty or enter 0 to disable.', 'yoohw-support-portal' ), $isolated, $resolve_hours );
		self::reminder_field( 'close', __( 'Topic closing warning', 'yoohw-support-portal' ), __( 'Hours counted on working days after the latest support reply to warn the topic owner. Must be earlier than auto-resolve. No closing warning is sent while auto-resolve is disabled. Leave empty or enter 0 to disable.', 'yoohw-support-portal' ), $isolated, $resolve_hours );
		?>
		</table>
		<p class="description"><?php
		/* translators: %d: Number of hours after the latest support reply before automatic resolution. */
		echo esc_html( $resolve_hours > 0 ? sprintf( __( 'Topics automatically resolve after %d hours counted on working days following the latest support reply without a customer response.', 'yoohw-support-portal' ), $resolve_hours ) : __( 'Auto-resolve is disabled. The saved closing warning is retained but will not be sent.', 'yoohw-support-portal' ) );
		?> <a href="<?php echo esc_url( admin_url( 'options-general.php?page=yoohw-support-portal&tab=general#yoohw-auto-resolve-hours' ) ); ?>"><?php esc_html_e( 'Change in General', 'yoohw-support-portal' ); ?></a></p>
		<?php if ( $isolated ) : ?>
			<p class="description"><?php esc_html_e( 'Disabling email does not disable auto-resolve. When enabled, reminders apply to new replies. If cron runs after the closing window, an overdue topic can resolve without a warning.', 'yoohw-support-portal' ); ?></p>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'Disabling email does not disable auto-resolve. Re-enabling a notification applies to new events only; old events are not backfilled. Failed immediate notifications retry after 15 minutes, up to 3 times.', 'yoohw-support-portal' ); ?></p>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Email appearance', 'yoohw-support-portal' ); ?></h2>
		<table class="form-table" role="presentation"><tr><th scope="row"><?php esc_html_e( 'Email template', 'yoohw-support-portal' ); ?></th><td>
		<?php if ( ! $isolated ) : ?>
			<?php self::checkbox( 'email_global_template', __( 'Apply the Support Portal template to all WordPress emails', 'yoohw-support-portal' ) ); ?>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'The global template applies in WordPress posts/comments mode. Support notifications and sample messages always use the portal template. Topic notification switches do not disable registration or password reset emails.', 'yoohw-support-portal' ); ?></p>
		<?php self::checkbox( 'email_show_site_icon', __( 'Show the site icon in the email header', 'yoohw-support-portal' ) ); ?>
		<p class="description"><?php esc_html_e( 'Uses the WordPress Site Icon shown in the Support Portal header.', 'yoohw-support-portal' ); ?></p>
		</td></tr></table>
		<?php
	}

	public static function render_tools(): void {
		$messages = [
			'accepted' => __( 'The mail transport accepted the test email. This does not confirm inbox delivery.', 'yoohw-support-portal' ),
			'failed'   => __( 'The test email could not be sent. Check your WordPress mail transport.', 'yoohw-support-portal' ),
			'invalid'  => __( 'Enter one valid test recipient email address.', 'yoohw-support-portal' ),
		];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status enum; no message or recipient is accepted from the URL.
		$status = isset( $_GET['email_test'] ) && is_string( $_GET['email_test'] ) ? sanitize_key( wp_unslash( $_GET['email_test'] ) ) : '';
		if ( isset( $messages[$status] ) ) {
			echo '<div class="notice notice-' . ( 'accepted' === $status ? 'success' : 'error' ) . '"><p>' . esc_html( $messages[$status] ) . '</p></div>';
		}
		?>
		<h2><?php esc_html_e( 'Preview and test', 'yoohw-support-portal' ); ?></h2>
		<p><?php esc_html_e( 'Save changes before previewing or testing. These tools use fixed sample content and never include support conversations.', 'yoohw-support-portal' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="yoohw_support_email_test">
			<?php wp_nonce_field( 'yoohw_support_email_test' ); ?>
			<table class="form-table" role="presentation"><tr><th scope="row"><label for="yoohw-test-recipient"><?php esc_html_e( 'Test recipient', 'yoohw-support-portal' ); ?></label></th><td>
			<input type="email" class="regular-text" id="yoohw-test-recipient" name="recipient" required value="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
			<?php submit_button( __( 'Send test email', 'yoohw-support-portal' ), 'secondary', 'yoohw_email_test_submit', false ); ?>
		<p class="description"><a target="_blank" rel="noopener" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yoohw_support_email_preview' ), 'yoohw_support_email_preview' ) ); ?>"><?php esc_html_e( 'Preview email', 'yoohw-support-portal' ); ?></a></p>
			</td></tr></table>
		</form>
		<?php
	}
}
