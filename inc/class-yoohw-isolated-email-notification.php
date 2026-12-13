<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Delivers the notification events stored atomically with isolated topics and replies. */
class YoOhw_Isolated_Email_Notification extends YoOhw_Support_Email_Template {

	const HOOK = 'yoohw_isolated_mail';
	const INTERVAL = 'yoohw_isolated_mail_interval';
	const RETRY_DELAY = 15 * MINUTE_IN_SECONDS;
	const ATTEMPTS = 4;

	public static function init(): void {
		add_filter( 'cron_schedules', [ __CLASS__, 'schedules' ] );
		add_action( 'init', [ __CLASS__, 'schedule' ], 20 );
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
	}

	public static function schedules( array $schedules ): array {
		$schedules[ self::INTERVAL ] = [
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes for Support Portal email', 'yoohw-support-portal' ),
		];
		return $schedules;
	}

	public static function schedule(): void {
		if ( YoOhw_Support_Settings::uses_isolated_storage() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK );
		}
	}

	public static function run(): void {
		if ( YoOhw_Support_Settings::STORAGE_ISOLATED !== YoOhw_Support_Email_Settings::isolated_settings( true )['dedicated_portal_mode'] ) {
			return;
		}
		require_once __DIR__ . '/class-yoohw-support-background.php';
		$lock = YoOhw_Support_Background::acquire_lock( 'isolated_mail' );
		if ( ! $lock ) {
			return;
		}
		try {
			foreach ( [ false, true ] as $is_reply ) {
				$budget = 20;
				foreach ( YoOhw_Support_Database::due_mail_events( $is_reply, 10 ) as $event ) {
					self::process_event( $is_reply, $event, $budget );
					if ( ! $budget ) {
						break;
					}
				}
			}
		} finally {
			YoOhw_Support_Background::release_lock( 'isolated_mail', $lock );
		}
	}

	private static function process_event( bool $is_reply, array $event, int &$budget ): void {
		$state = json_decode( (string) $event['mail_state'], true );
		$topic_id = (int) $event['topic_id'];
		$reply_id = $is_reply ? (int) $event['id'] : 0;
		$source   = self::source( $topic_id, $reply_id );
		if ( is_wp_error( $source ) && is_array( $state ) ) {
			YoOhw_Support_Database::replace_mail_event( $is_reply, $event, $state, time() + self::RETRY_DELAY );
			return;
		}
		if ( ! is_array( $state ) || ! $source ) {
			YoOhw_Support_Database::replace_mail_event( $is_reply, $event, null, null );
			return;
		}
		$settings = YoOhw_Support_Email_Settings::isolated_settings( true );
		if ( ! isset( $state['targets'] ) ) {
			$targets = self::targets( $source, $reply_id, $state, $settings );
			if ( null === $targets ) {
				YoOhw_Support_Database::replace_mail_event( $is_reply, $event, $state, time() + self::RETRY_DELAY );
				return;
			}
			$state['targets'] = $targets;
		}

		// A previous worker may have stopped after handing a message to the transport.
		// A persisted claim is never sent again unless that worker recorded explicit failure.
		$next_due = null;
		foreach ( $state['targets'] as $index => $target ) {
			if ( 'claimed' === $target['status'] ) {
				$state['targets'][ $index ]['status'] = 'done';
			}
			if ( 'pending' !== $target['status'] ) {
				continue;
			}
			if ( ! $budget || $target['next'] > time() ) {
				$next_due = min( $next_due ?? PHP_INT_MAX, $target['next'] );
				continue;
			}
			--$budget;
			$target['status'] = 'claimed';
			++$target['attempts'];
			$state['targets'][ $index ] = $target;
			$state['version'] = wp_generate_uuid4();
			$claim_due = time() + self::RETRY_DELAY;
			if ( ! YoOhw_Support_Database::replace_mail_event( $is_reply, $event, $state, $claim_due ) ) {
				return;
			}
			$event['mail_state'] = wp_json_encode( $state );
			$event['mail_due'] = $claim_due;

			$result = self::deliver( $topic_id, $reply_id, $state, $target );
			if ( is_wp_error( $result ) ) {
				// The transport was never called, so this read failure does not consume a send attempt.
				--$target['attempts'];
			}
			if ( ( false === $result || is_wp_error( $result ) ) && $target['attempts'] < self::ATTEMPTS ) {
				$target['status'] = 'pending';
				$target['next']   = time() + self::RETRY_DELAY;
				$next_due = min( $next_due ?? PHP_INT_MAX, $target['next'] );
			} else {
				$target['status'] = 'done';
			}
			$state['targets'][ $index ] = $target;
		}
		YoOhw_Support_Database::replace_mail_event( $is_reply, $event, null === $next_due ? null : $state, $next_due );
	}

	/** @return array|WP_Error|null Visible source, transient read error, or unavailable source. */
	private static function source( int $topic_id, int $reply_id ) {
		global $wpdb;
		$topic = YoOhw_Support_Database::get_topic_by_id( $topic_id );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'yoohw_isolated_mail_read' );
		}
		if ( ! $topic ) {
			return null;
		}
		$reply = $reply_id ? YoOhw_Support_Database::get_reply_for_edit( $topic_id, $reply_id ) : null;
		if ( $wpdb->last_error ) {
			return new WP_Error( 'yoohw_isolated_mail_read' );
		}
		if ( $reply_id && ( ! $reply || 'approved' !== $reply['moderation_status'] ) ) {
			return null;
		}
		return [ 'topic' => $topic, 'actor' => $reply['author_id'] ?? $topic['author_id'] ];
	}

	private static function enabled( string $channel, array $state, array $settings ): bool {
		$saved = $state['policy'][ $channel ] ?? '';
		return YoOhw_Support_Settings::STORAGE_ISOLATED === $settings['dedicated_portal_mode']
			&& $saved && ! empty( $settings[ 'isolated_email_' . $channel ] )
			&& $saved === ( $settings['isolated_email_generation'][ $channel ] ?? '' );
	}

	private static function mailbox( int $user_id ): string {
		$user = get_userdata( $user_id );
		return $user ? strtolower( sanitize_email( $user->user_email ) ) : '';
	}

	private static function targets( array $source, int $reply_id, array $state, array $settings ): ?array {
		$targets = [];
		$seen    = [];
		$add     = static function ( string $channel, string $email, int $user = 0, int $proof = 0 ) use ( &$targets, &$seen ): void {
			if ( ! is_email( $email ) || isset( $seen[ $email ] ) ) {
				return;
			}
			$seen[ $email ] = true;
			$targets[] = [
				'channel' => $channel,
				'user' => $user,
				'proof' => $proof,
				'address' => YoOhw_Support_Email_Settings::address_fingerprint( $email ),
				'attempts' => 0,
				'next' => 0,
				'status' => 'pending',
			];
		};

		if ( ! $reply_id ) {
			if ( self::enabled( 'admin', $state, $settings ) ) {
				$add( 'admin', YoOhw_Support_Email_Settings::isolated_address( $settings ) );
			}
			return $targets;
		}

		$owner = $source['topic']['author_id'];
		$actor = $source['actor'];
		$owner_email = self::mailbox( $owner );
		$actor_email = self::mailbox( $actor );
		$seen[ $actor_email ] = true;
		if ( $owner !== $actor && self::enabled( 'owner', $state, $settings ) ) {
			$add( 'owner', $owner_email, $owner );
		}
		$seen[ $owner_email ] = true;
		if ( self::enabled( 'participants', $state, $settings ) ) {
			$participants = YoOhw_Support_Database::earlier_mail_participants( $source['topic']['id'], $reply_id );
			if ( null === $participants ) {
				return null;
			}
			foreach ( $participants as $entry ) {
				$user = (int) $entry['author_id'];
				if ( $user !== $owner && $user !== $actor && user_can( $user, YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) ) {
					$add( 'participants', self::mailbox( $user ), $user, (int) $entry['proof'] );
				}
			}
		}
		return $targets;
	}

	/** @return bool|WP_Error|null Transport result, read failure before send, or no replay. */
	private static function deliver( int $topic_id, int $reply_id, array $state, array $target ) {
		$channel  = $target['channel'];
		$settings = YoOhw_Support_Email_Settings::isolated_settings( true );
		$source   = self::source( $topic_id, $reply_id );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( ! $source || ! self::enabled( $channel, $state, $settings ) ) {
			return null;
		}
		$email = self::recipient( $topic_id, $reply_id, $source, $state, $target, $settings );
		if ( is_wp_error( $email ) ) {
			return $email;
		}
		if ( ! is_email( $email ) || ! hash_equals( $target['address'], YoOhw_Support_Email_Settings::address_fingerprint( $email ) ) ) {
			return null;
		}
		$subject = $reply_id ? __( 'New support reply', 'yoohw-support-portal' ) : __( 'New support topic', 'yoohw-support-portal' );
		$url     = YoOhw_Support_Router::topic_url( $source['topic'] );
		$url    .= $reply_id ? '#reply-' . $reply_id : '';
		$content = '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the conversation in Support Portal', 'yoohw-support-portal' ) . '</a></p>';
		try {
			$result = wp_mail( $email, $subject, self::build_email_html( $subject, $content ), self::get_headers() );
			return is_bool( $result ) ? $result : null;
		} catch ( Throwable $error ) {
			// The transport outcome is unknown. Do not replay the durable claim.
			return null;
		}
	}

	/** @return string|WP_Error Current allowed address, empty address, or transient read failure. */
	private static function recipient( int $topic_id, int $reply_id, array $source, array $state, array $target, array $settings ) {
		global $wpdb;
		if ( 'admin' === $target['channel'] ) {
			$email = YoOhw_Support_Email_Settings::isolated_address( $settings );
			return hash_equals( $state['admin_address'], YoOhw_Support_Email_Settings::address_fingerprint( $email ) ) ? $email : '';
		}

		$owner = $source['topic']['author_id'];
		$user  = $target['user'];
		foreach ( array_unique( [ $source['actor'], $owner, $user ] ) as $id ) {
			wp_cache_delete( $id, 'users' );
			wp_cache_delete( $id, 'user_meta' );
		}
		$email = self::mailbox( $user );
		if ( $user === $source['actor'] || $email === self::mailbox( $source['actor'] ) ) {
			return '';
		}
		if ( 'owner' === $target['channel'] ) {
			return $user === $owner ? $email : '';
		}
		if ( $user === $owner || $email === self::mailbox( $owner ) || $target['proof'] >= $reply_id ) {
			return '';
		}
		$roles = wp_roles();
		wp_cache_delete( $roles->role_key, 'options' );
		$roles->for_site();
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':site_admins', 'site-options' );
		}
		if ( ! user_can( $user, YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) ) {
			return '';
		}
		$proof = YoOhw_Support_Database::get_reply_for_edit( $topic_id, $target['proof'] );
		if ( $wpdb->last_error ) {
			return new WP_Error( 'yoohw_isolated_mail_read' );
		}
		return $proof && 'approved' === $proof['moderation_status'] && $proof['author_id'] === $user ? $email : '';
	}
}
