<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Applies the isolated topic policy to the latest visible reply. */
class YoOhw_Isolated_Lifecycle extends YoOhw_Support_Email_Template {

	const HOOK = 'yoohw_isolated_lifecycle';
	const JOB = 'isolated_lifecycle';
	const CURSOR = 'yoohw_support_cursor_isolated_lifecycle';
	const BATCH_SIZE = 100;

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'schedule' ], 20 );
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
	}

	public static function schedule(): void {
		$settings = YoOhw_Support_Settings::get();
		if ( self::enabled( $settings ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, YoOhw_Isolated_Email_Notification::INTERVAL, self::HOOK );
		}
	}

	private static function enabled( array $settings ): bool {
		return YoOhw_Support_Settings::STORAGE_ISOLATED === $settings['dedicated_portal_mode']
			&& ( (int) $settings['isolated_auto_resolve_hours'] > 0 || (int) $settings['isolated_email_followup_hours'] > 0 );
	}

	public static function run(): void {
		$settings = YoOhw_Support_Email_Settings::isolated_settings( true );
		if ( ! self::enabled( $settings ) || ! YoOhw_Support_Calendar::is_working_day( time(), $settings['isolated_working_days'] ) ) {
			return;
		}
		require_once __DIR__ . '/class-yoohw-support-background.php';
		$lock = YoOhw_Support_Background::acquire_lock( self::JOB );
		if ( ! $lock ) {
			return;
		}
		try {
			$cursor = get_option( self::CURSOR, [] );
			$batch = YoOhw_Support_Database::lifecycle_batch( (int) ( $cursor['after'] ?? 0 ), (int) ( $cursor['until'] ?? 0 ), self::BATCH_SIZE );
			if ( null === $batch ) {
				return;
			}
			[ $ids, $until ] = $batch;
			$can_resolve = YoOhw_Support_Database::isolated_tables_are_transactional();
			foreach ( $ids as $id ) {
				self::process_topic( (int) $id, $can_resolve );
			}
			$after = (int) end( $ids );
			update_option( self::CURSOR, count( $ids ) < self::BATCH_SIZE || $after >= $until ? [] : [ 'after' => $after, 'until' => $until ], false );
		} finally {
			YoOhw_Support_Background::release_lock( self::JOB, $lock );
		}
	}

	private static function action( array $reply, array $settings, bool $can_resolve ): string {
		if ( ! self::enabled( $settings ) || (int) $reply['id'] <= (int) $reply['lifecycle_after_reply'] ) {
			return '';
		}
		$now   = time();
		$days  = $settings['isolated_working_days'];
		$start = strtotime( $reply['created_at'] . ' UTC' );
		if ( ! $start || $start > $now || ! YoOhw_Support_Calendar::is_working_day( $now, $days ) ) {
			return '';
		}
		$elapsed  = intdiv( YoOhw_Support_Calendar::elapsed( $start, $now, $days ), HOUR_IN_SECONDS );
		$resolve  = (int) $settings['isolated_auto_resolve_hours'];
		$followup = (int) $settings['isolated_email_followup_hours'];
		$warning  = (int) $settings['isolated_email_close_hours'];
		$staff_due = $can_resolve && $resolve > 0 && $elapsed >= ( $warning > 0 ? min( $warning, $resolve ) : $resolve );
		if ( ! $staff_due && ( $followup <= 0 || $elapsed < $followup ) ) {
			return '';
		}

		$actor   = (int) $reply['actor_id'];
		wp_cache_delete( $actor, 'users' );
		wp_cache_delete( $actor, 'user_meta' );
		$roles = wp_roles();
		wp_cache_delete( $roles->role_key, 'options' );
		$roles->for_site();
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':site_admins', 'site-options' );
		}
		$user = get_userdata( $actor );
		if ( ! $user ) {
			return '';
		}
		$customer = $actor === (int) $reply['owner_id'];
		if ( ! $customer && ( ! $staff_due || ! user_can( $user, YoOhw_Support_Capabilities::VIEW_ALL_TOPICS )
			|| ! user_can( $user, YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) ) {
			return '';
		}
		if ( ! $customer && $elapsed >= $resolve ) {
			return 'resolve';
		}
		$type = $customer ? 'followup' : 'close';
		$hours = $customer ? $followup : $warning;
		return $hours > 0 && ( $customer || $hours < $resolve ) && $elapsed >= $hours ? $type : '';
	}

	private static function process_topic( int $topic_id, bool $can_resolve ): void {
		$reply = YoOhw_Support_Database::lifecycle_latest( $topic_id );
		if ( ! $reply ) {
			return;
		}

		// Compare the same saved policy in the write. A concurrent change must
		// not let a worker change an inactive dataset or claim under stale rules.
		YoOhw_Support_Email_Settings::isolated_settings( true );
		$saved = get_option( YoOhw_Support_Settings::OPTION_NAME, [] );
		if ( ! is_array( $saved ) ) {
			return;
		}
		$settings = array_merge( YoOhw_Support_Settings::defaults(), $saved );
		$type = self::action( $reply, $settings, $can_resolve );
		if ( ! $type ) {
			return;
		}
		$snapshot = maybe_serialize( $saved );
		if ( 'resolve' === $type ) {
			YoOhw_Support_Database::apply_lifecycle( $topic_id, $reply, $type, current_time( 'mysql', true ), $snapshot );
			return;
		}
		$generation = $settings['isolated_reminder_generation'][ $type ] ?? '';
		$column = 'lifecycle_' . $type . '_claim';
		if ( ! $generation || $reply[ $column ] !== $generation ) {
			return;
		}

		$token = wp_generate_uuid4();
		if ( ! YoOhw_Support_Database::apply_lifecycle( $topic_id, $reply, $type, $token, $snapshot, $generation ) ) {
			return;
		}

		$subject = 'close' === $type ? __( 'Your support conversation is due to close', 'yoohw-support-portal' ) : __( 'Support conversation awaiting a reply', 'yoohw-support-portal' );
		$description = 'close' === $type
			? __( 'If you still need help, please reply in Support Portal before the conversation closes automatically.', 'yoohw-support-portal' )
			: __( 'A customer reply is awaiting follow-up in Support Portal.', 'yoohw-support-portal' );
		$url = YoOhw_Support_Router::url( 'topics' );
		$content = '<p>' . esc_html( $description ) . '</p><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open Support Portal', 'yoohw-support-portal' ) . '</a></p>';
		$message = self::build_email_html( $subject, $content );
		$headers = self::get_headers();

		$current = YoOhw_Support_Database::lifecycle_latest( $topic_id );
		$settings = YoOhw_Support_Email_Settings::isolated_settings( true );
		if ( $current && $current['id'] === $reply['id'] && $current['owner_id'] === $reply['owner_id']
			&& $current[ $column ] === $token && $generation === ( $settings['isolated_reminder_generation'][ $type ] ?? '' )
			&& self::action( $current, $settings, $can_resolve ) === $type ) {
			$address = self::recipient( $type, $current, $settings );
			if ( is_email( $address ) ) {
				try {
					if ( false !== wp_mail( $address, $subject, $message, $headers ) ) {
						return;
					}
				} catch ( Throwable $error ) {
					// Delivery is uncertain. Preserve the claim to avoid a duplicate.
					return;
				}
			}
		}
		YoOhw_Support_Database::release_lifecycle_claim( $topic_id, (int) $reply['id'], $type, $token, $generation );
	}

	private static function recipient( string $type, array $reply, array $settings ): string {
		if ( 'followup' === $type ) {
			return YoOhw_Support_Email_Settings::isolated_address( $settings );
		}
		$owner = (int) $reply['owner_id'];
		wp_cache_delete( $owner, 'users' );
		wp_cache_delete( $owner, 'user_meta' );
		$user = get_userdata( $owner );
		$actor = get_userdata( (int) $reply['actor_id'] );
		$email = $user ? strtolower( sanitize_email( $user->user_email ) ) : '';
		return $actor && $email === strtolower( sanitize_email( $actor->user_email ) ) ? '' : $email;
	}
}
