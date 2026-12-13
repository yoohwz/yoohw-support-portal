<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dedicated storage for support data.
 *
 * Tables are intentionally installed lazily. Plugin activation and the default
 * WordPress storage mode never call install().
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This repository class owns dedicated, prefix-derived tables; live support data is not safely cacheable.
class YoOhw_Support_Database {

	const VERSION        = '7';
	const VERSION_OPTION = 'yoohw_support_database_version';

	public static function topics_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'yoohw_support_topics';
	}

	public static function replies_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'yoohw_support_replies';
	}

	public static function tables_exist(): bool {
		global $wpdb;

		$topics  = self::topics_table();
		$replies = self::replies_table();

		return $topics === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $topics ) ) )
			&& $replies === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $replies ) ) );
	}

	public static function maybe_upgrade(): void {
		if (
			class_exists( 'YoOhw_Support_Settings' ) &&
			YoOhw_Support_Settings::uses_isolated_storage() &&
			self::VERSION !== (string) get_option( self::VERSION_OPTION, '' )
		) {
			self::install();
		}
	}

	private static function schema_is_ready(): bool {
		return self::VERSION === (string) get_option( self::VERSION_OPTION, '' ) && self::tables_exist();
	}

	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$topics_table    = self::topics_table();
		$replies_table   = self::replies_table();

		dbDelta(
			"CREATE TABLE {$topics_table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				public_key varchar(64) NOT NULL,
				author_id bigint(20) unsigned NOT NULL,
				category_id bigint(20) unsigned NOT NULL DEFAULT 0,
				title text NOT NULL,
				slug varchar(200) NOT NULL,
				content longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'open',
				trashed_at datetime(6) DEFAULT NULL,
				purge_pending tinyint(1) NOT NULL DEFAULT 0,
				attachment_ids longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				mail_due bigint(20) unsigned DEFAULT NULL,
				mail_state longtext NULL,
				lifecycle_after_reply bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY public_key (public_key),
				KEY author_id (author_id),
				KEY category_id (category_id),
				KEY status (status),
				KEY slug (slug),
				KEY mail_due (mail_due)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$replies_table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				topic_id bigint(20) unsigned NOT NULL,
				author_id bigint(20) unsigned NOT NULL,
				content longtext NOT NULL,
				moderation_status varchar(20) NOT NULL DEFAULT 'approved',
				attachment_ids longtext NULL,
				trashed_at datetime(6) DEFAULT NULL,
				purge_pending tinyint(1) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				mail_due bigint(20) unsigned DEFAULT NULL,
				mail_state longtext NULL,
				lifecycle_followup_claim varchar(36) DEFAULT NULL,
				lifecycle_close_claim varchar(36) DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY topic_id (topic_id),
				KEY author_id (author_id),
				KEY created_at (created_at),
				KEY mail_due (mail_due)
			) {$charset_collate};"
		);

		if ( self::tables_exist()
			&& self::has_trash_columns( $topics_table )
			&& self::has_trash_columns( $replies_table )
			&& 'moderation_status' === $wpdb->get_var( 'SHOW COLUMNS FROM ' . esc_sql( $replies_table ) . " WHERE Field = 'moderation_status'" )
			&& self::has_mail_columns( $topics_table )
			&& self::has_mail_columns( $replies_table )
			&& 'lifecycle_after_reply' === $wpdb->get_var( 'SHOW COLUMNS FROM ' . esc_sql( $topics_table ) . " WHERE Field = 'lifecycle_after_reply'" )
			&& 2 === count( (array) $wpdb->get_col( 'SHOW COLUMNS FROM ' . esc_sql( $replies_table ) . " WHERE Field IN ('lifecycle_followup_claim', 'lifecycle_close_claim')" ) ) ) {
			if ( version_compare( (string) get_option( self::VERSION_OPTION, '0' ), '2', '<' ) ) {
				self::backfill_public_keys();
			}
			update_option( self::VERSION_OPTION, self::VERSION, false );
		}
	}

	private static function has_trash_columns( string $table ): bool {
		global $wpdb;
		$table = esc_sql( $table );
		return 'datetime(6)' === $wpdb->get_var( "SHOW COLUMNS FROM {$table} WHERE Field = 'trashed_at'", 1 )
			&& 'purge_pending' === $wpdb->get_var( "SHOW COLUMNS FROM {$table} WHERE Field = 'purge_pending'" );
	}

	private static function has_mail_columns( string $table ): bool {
		global $wpdb;

		$table = esc_sql( $table );
		return 2 === count( (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table} WHERE Field IN ('mail_due', 'mail_state')" ) )
			&& (bool) $wpdb->get_row( "SHOW INDEX FROM {$table} WHERE Key_name = 'mail_due'", ARRAY_A );
	}

	public static function create_topic( array $data ) {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return new WP_Error( 'yoohw_support_tables_missing', __( 'The isolated support tables are not available.', 'yoohw-support-portal' ) );
		}

		$now    = current_time( 'mysql', true );
		$title  = sanitize_text_field( (string) ( $data['title'] ?? '' ) );
		$slug   = sanitize_title( $title );
		$public_key = self::generate_public_key();
		[ $due, $mail ] = YoOhw_Support_Email_Settings::new_isolated_event( false );
		$insert = $wpdb->insert(
			self::topics_table(),
			[
				'public_key'     => $public_key,
				'author_id'      => absint( $data['author_id'] ?? 0 ),
				'category_id'    => absint( $data['category_id'] ?? 0 ),
				'title'          => $title,
				'slug'           => $slug,
				'content'        => wp_kses_post( (string) ( $data['content'] ?? '' ) ),
				'status'         => 'open',
				'attachment_ids' => self::encode_attachments( $data['private_files'] ?? [] ),
				'created_at'     => $now,
				'updated_at'     => $now,
				'mail_due'       => $due,
				'mail_state'     => $mail,
			],
			[ '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
		);

		if ( false === $insert ) {
			return new WP_Error( 'yoohw_support_topic_insert_failed', __( 'The topic could not be created.', 'yoohw-support-portal' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/** @return int|false Changed rows, or false if the write failed. */
	public static function edit_topic( array $previous, string $title, int $category_id, ?string $content ) {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return false;
		}

		$table       = esc_sql( self::topics_table() );
		$content_sql = null === $content ? '' : 'content = %s,';
		$values      = null === $content ? [] : [ $content ];
		$values      = array_merge(
			$values,
			[ $title, $category_id, current_time( 'mysql', true ), $previous['id'], $previous['title'], $previous['category_id'], $previous['content'] ]
		);
		$sql         = "UPDATE {$table} SET {$content_sql} title = %s, category_id = %d, updated_at = %s
			WHERE id = %d AND trashed_at IS NULL AND BINARY title = %s AND category_id = %d AND BINARY content = %s";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed content clause, escaped table and prepared values.
		return $wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	public static function update_topic_attachments( int $topic_id, array $attachment_ids ): bool {
		global $wpdb;
		if ( ! self::schema_is_ready() ) {
			return false;
		}
		$table = esc_sql( self::topics_table() );
		return false !== $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET attachment_ids = %s, updated_at = %s
			WHERE id = %d AND trashed_at IS NULL AND LEFT(LTRIM(COALESCE(attachment_ids, '')), 1) <> '{'",
			wp_json_encode( array_values( array_filter( array_map( 'absint', $attachment_ids ) ) ) ),
			current_time( 'mysql', true ),
			absint( $topic_id )
		) );
	}

	public static function update_topic_status( int $topic_id, string $status ): bool {
		$status = in_array( $status, [ 'open', 'resolved' ], true ) ? $status : 'open';
		return false !== self::update_topics_status( [ absint( $topic_id ) ], $status );
	}

	/** @return int|false Number of changed topics, or false on failure. */
	public static function update_topics_status( array $topic_ids, string $status ) {
		global $wpdb;

		if ( ! $topic_ids || ! in_array( $status, [ 'open', 'resolved' ], true ) || ! self::schema_is_ready() ) {
			return false;
		}

		$table        = esc_sql( self::topics_table() );
		$placeholders = implode( ', ', array_fill( 0, count( $topic_ids ), '%d' ) );
		$previous     = 'resolved' === $status ? 'open' : 'resolved';
		$values       = array_merge( [ $status, current_time( 'mysql', true ), $previous ], $topic_ids );
		$replies      = esc_sql( self::replies_table() );
		// Restoring a pending, spam or trashed reply must not arm a reopened topic.
		$watermark    = 'open' === $status ? ", lifecycle_after_reply = (SELECT COALESCE(MAX(r.id), 0) FROM {$replies} AS r WHERE r.topic_id = t.id)" : '';
		$sql          = "UPDATE {$table} AS t SET status = %s, updated_at = %s {$watermark} WHERE trashed_at IS NULL AND status = %s AND id IN ({$placeholders})";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table is escaped, the ID list is generated placeholders, and all values are prepared.
		return $wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	/** @return int|false Number of changed topics, or false on failure. */
	public static function update_topics_trash( array $topic_ids, bool $trash ) {
		global $wpdb;

		if ( ! $topic_ids || ! self::schema_is_ready() ) {
			return false;
		}

		$table        = esc_sql( self::topics_table() );
		$placeholders = implode( ', ', array_fill( 0, count( $topic_ids ), '%d' ) );
		$condition    = $trash ? 'IS NULL' : 'IS NOT NULL';
		$value        = $trash ? 'UTC_TIMESTAMP(6)' : 'NULL';
		$sql          = "UPDATE {$table} SET trashed_at = {$value} WHERE purge_pending = 0 AND trashed_at {$condition} AND id IN ({$placeholders})";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed conditions and generated placeholders; all values are prepared.
		return $wpdb->query( $wpdb->prepare( $sql, $topic_ids ) );
	}

	/** @return int|false Number of changed replies, or false on failure. */
	public static function update_reply_trash( int $topic_id, int $reply_id, bool $trash ) {
		return self::update_replies_trash( $topic_id, [ $reply_id ], $trash );
	}

	/** @return int|false Number of changed replies, or false on failure. */
	public static function update_replies_trash( int $topic_id, array $reply_ids, bool $trash ) {
		global $wpdb;

		if ( ! $reply_ids || ! self::schema_is_ready() ) {
			return false;
		}

		$topics    = esc_sql( self::topics_table() );
		$replies   = esc_sql( self::replies_table() );
		$condition = $trash ? 'IS NULL' : 'IS NOT NULL';
		$value     = $trash ? 'UTC_TIMESTAMP(6)' : 'NULL';
		$id_args   = implode( ', ', array_fill( 0, count( $reply_ids ), '%d' ) );
		$values    = array_merge( [ $topic_id ], $reply_ids );
		$sql       = "UPDATE {$replies} AS r INNER JOIN {$topics} AS t ON r.topic_id = t.id
			SET r.trashed_at = {$value} WHERE t.trashed_at IS NULL AND r.topic_id = %d AND r.id IN ({$id_args}) AND r.trashed_at {$condition} AND r.purge_pending = 0";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- The table names are escaped, conditions are fixed, and all values are prepared.
		return $wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	public static function create_reply( array $data ) {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return new WP_Error( 'yoohw_support_tables_missing', __( 'The isolated support tables are not available.', 'yoohw-support-portal' ) );
		}

		$now     = current_time( 'mysql', true );
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		[ $due, $mail ] = YoOhw_Support_Email_Settings::new_isolated_event( true );
		// A reply participates only in the reminder policies active at creation.
		$reminders = YoOhw_Support_Email_Settings::isolated_settings()['isolated_reminder_generation'];
		// Keep a parent-row read lock through insertion, including at READ COMMITTED.
		$insert  = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$replies} (topic_id, author_id, content, attachment_ids, created_at, updated_at, mail_due, mail_state,
					lifecycle_followup_claim, lifecycle_close_claim)
				SELECT id, %d, %s, %s, %s, %s, NULLIF(%d, 0), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, '') FROM {$topics} WHERE id = %d AND status = 'open' AND trashed_at IS NULL LOCK IN SHARE MODE",
				absint( $data['author_id'] ?? 0 ),
				wp_kses_post( (string) ( $data['content'] ?? '' ) ),
				self::encode_attachments( $data['private_files'] ?? [] ),
				$now,
				$now,
				(int) $due,
				(string) $mail,
				$reminders['followup'] ?? '',
				$reminders['close'] ?? '',
				absint( $data['topic_id'] ?? 0 )
			)
		);

		if ( 1 !== $insert ) {
			return new WP_Error( 'yoohw_support_reply_insert_failed', __( 'The reply could not be created.', 'yoohw-support-portal' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/** Use a frozen upper ID so a busy site still finishes each sweep. */
	public static function lifecycle_batch( int $after, int $until, int $limit ): ?array {
		global $wpdb;
		if ( self::VERSION !== (string) get_option( self::VERSION_OPTION, '' ) ) {
			return null;
		}
		$topics = esc_sql( self::topics_table() );
		if ( 0 === $until ) {
			$until = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$topics}" );
			if ( $wpdb->last_error ) {
				return null;
			}
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$topics} WHERE status = 'open' AND trashed_at IS NULL AND id > %d AND id <= %d ORDER BY id LIMIT %d",
			$after,
			$until,
			$limit
		) );
		return $wpdb->last_error ? null : [ $ids, $until ];
	}

	public static function lifecycle_latest( int $topic_id ): ?array {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		// Select the latest visible reply first. A pre-reopen reply must not be
		// skipped in favor of a backdated reply with a higher ID.
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT t.author_id AS owner_id, r.author_id AS actor_id, r.id, r.created_at, t.lifecycle_after_reply,
				r.lifecycle_followup_claim, r.lifecycle_close_claim
			FROM {$topics} AS t INNER JOIN {$replies} AS r ON r.topic_id = t.id
			WHERE t.id = %d AND t.status = 'open' AND t.trashed_at IS NULL
				AND r.moderation_status = 'approved' AND r.trashed_at IS NULL
			ORDER BY r.created_at DESC, r.id DESC LIMIT 1",
			$topic_id
		), ARRAY_A ) ?: null;
	}

	public static function isolated_tables_are_transactional(): bool {
		global $wpdb;
		$engines = $wpdb->get_col( $wpdb->prepare(
			'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
			self::topics_table(),
			self::replies_table()
		) );
		return 2 === count( $engines ) && [ 'InnoDB' ] === array_values( array_unique( $engines ) );
	}

	/**
	 * Claim a reminder or resolve only while the candidate is still live.
	 * Keep the parent first so its lock orders the close against reply insertion.
	 */
	public static function apply_lifecycle( int $topic_id, array $reply, string $action, string $value, string $settings_snapshot, string $generation = '' ): bool {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		if ( 'resolve' === $action ) {
			$set = "t.status = 'resolved', t.updated_at = %s";
			$unclaimed = '';
		} else {
			if ( '' === $generation || ! in_array( $action, [ 'followup', 'close' ], true ) ) {
				return false;
			}
			$column = 'followup' === $action ? 'lifecycle_followup_claim' : 'lifecycle_close_claim';
			$set = "r.{$column} = %s";
			$unclaimed = "AND r.{$column} = %s";
		}
		$sql = "UPDATE {$topics} AS t
			STRAIGHT_JOIN {$wpdb->options} AS policy ON policy.option_name = %s AND BINARY policy.option_value = %s
			STRAIGHT_JOIN {$replies} AS r ON r.topic_id = t.id AND r.id = %d
			LEFT JOIN {$replies} AS newer ON newer.topic_id = t.id AND newer.moderation_status = 'approved' AND newer.trashed_at IS NULL
				AND (newer.created_at > r.created_at OR (newer.created_at = r.created_at AND newer.id > r.id))
			SET {$set}
			WHERE t.id = %d AND t.author_id = %d AND t.status = 'open' AND t.trashed_at IS NULL
				AND r.created_at = %s AND r.author_id = %d AND r.id > t.lifecycle_after_reply
				AND r.moderation_status = 'approved' AND r.trashed_at IS NULL AND newer.id IS NULL {$unclaimed}";
		$args = [
			YoOhw_Support_Settings::OPTION_NAME,
			$settings_snapshot,
			$reply['id'],
			$value,
			$topic_id,
			$reply['owner_id'],
			$reply['created_at'],
			$reply['actor_id'],
		];
		if ( $unclaimed ) {
			$args[] = $generation;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers come from the fixed query above.
		return 1 === $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	public static function release_lifecycle_claim( int $topic_id, int $reply_id, string $type, string $token, string $generation ): void {
		global $wpdb;
		$column = 'followup' === $type ? 'lifecycle_followup_claim' : 'lifecycle_close_claim';
		$table  = esc_sql( self::replies_table() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The column is a fixed identifier and the table is escaped.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = %s WHERE topic_id = %d AND id = %d AND {$column} = %s", $generation, $topic_id, $reply_id, $token ) );
	}

	public static function due_mail_events( bool $reply, int $limit ): array {
		global $wpdb;
		if ( ! self::schema_is_ready() ) {
			return [];
		}
		$table = esc_sql( $reply ? self::replies_table() : self::topics_table() );
		$parent = $reply ? 'topic_id' : 'id AS topic_id';
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT id, {$parent}, mail_due, mail_state FROM {$table} WHERE mail_due <= %d ORDER BY mail_due, id LIMIT %d", time(), $limit ),
			ARRAY_A
		);
	}

	public static function replace_mail_event( bool $reply, array $row, ?array $state, ?int $due ): bool {
		global $wpdb;
		$table = esc_sql( $reply ? self::replies_table() : self::topics_table() );
		$encoded = null === $state ? '' : wp_json_encode( $state );
		if ( false === $encoded ) {
			return false;
		}
		return 1 === $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET mail_state = NULLIF(%s, ''), mail_due = NULLIF(%d, 0)
				WHERE id = %d AND mail_due = %d AND BINARY mail_state = %s",
				$encoded,
				(int) $due,
				$row['id'],
				$row['mail_due'],
				$row['mail_state']
			)
		);
	}

	public static function earlier_mail_participants( int $topic_id, int $reply_id ): ?array {
		global $wpdb;
		$table = esc_sql( self::replies_table() );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT author_id, MAX(id) AS proof FROM {$table}
				WHERE topic_id = %d AND id < %d AND trashed_at IS NULL AND moderation_status = 'approved'
				GROUP BY author_id ORDER BY proof DESC LIMIT 100",
				$topic_id,
				$reply_id
			),
			ARRAY_A
		);
		return $wpdb->last_error ? null : (array) $rows;
	}

	/** @return int|false Changed rows, or false if the moderation request failed. */
	public static function moderate_replies( int $topic_id, array $reply_ids, string $action ) {
		global $wpdb;

		$transitions = [
			'approve'   => [ 'approved', 'pending', 'spam' ],
			'unapprove' => [ 'pending', 'approved', 'approved' ],
			'spam'      => [ 'spam', 'approved', 'pending' ],
			'unspam'    => [ 'pending', 'spam', 'spam' ],
		];
		if ( ! isset( $transitions[ $action ] ) || ! $reply_ids || ! self::schema_is_ready() ) {
			return false;
		}

		$topics       = esc_sql( self::topics_table() );
		$replies      = esc_sql( self::replies_table() );
		$placeholders = implode( ', ', array_fill( 0, count( $reply_ids ), '%d' ) );
		[ $next, $previous, $alternate ] = $transitions[ $action ];
		$values = array_merge( [ $next, current_time( 'mysql', true ), $topic_id, $previous, $alternate ], $reply_ids );
		$sql    = "UPDATE {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
			SET r.moderation_status = %s, r.updated_at = %s
			WHERE r.topic_id = %d AND r.moderation_status IN (%s, %s)
			AND r.trashed_at IS NULL AND t.trashed_at IS NULL AND r.id IN ({$placeholders})";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed clauses and generated placeholders, with prepared values.
		return $wpdb->query( $wpdb->prepare( $sql, $values ) );
	}

	public static function get_reply_for_edit( int $topic_id, int $reply_id ): ?array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return null;
		}

		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT r.* FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
				WHERE r.topic_id = %d AND r.id = %d AND r.trashed_at IS NULL AND t.trashed_at IS NULL",
				$topic_id,
				$reply_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::prepare_reply( $row ) : null;
	}

	/** @return int|false Changed rows, or false if the edit failed. */
	public static function edit_reply( array $previous, string $content ) {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return false;
		}

		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		return $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
				SET r.content = %s, r.updated_at = %s WHERE r.topic_id = %d AND r.id = %d
				AND r.trashed_at IS NULL AND t.trashed_at IS NULL AND BINARY r.content = %s",
				wp_kses_post( $content ),
				current_time( 'mysql', true ),
				$previous['topic_id'],
				$previous['id'],
				$previous['content']
			)
		);
	}

	public static function get_topic( $key ): ?array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return null;
		}

		$table = esc_sql( self::topics_table() );
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE public_key = %s AND trashed_at IS NULL LIMIT 1", sanitize_text_field( (string) $key ) ),
			ARRAY_A
		);

		return is_array( $row ) ? self::prepare_topic( $row ) : null;
	}

	public static function get_topic_by_id( int $topic_id, bool $include_trashed = false ): ?array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return null;
		}

		$table     = esc_sql( self::topics_table() );
		$condition = $include_trashed ? '' : 'AND trashed_at IS NULL';
		$row       = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d {$condition} LIMIT 1", absint( $topic_id ) ),
			ARRAY_A
		);

		return is_array( $row ) ? self::prepare_topic( $row ) : null;
	}

	public static function get_replies( int $topic_id, bool $include_trashed = false ): array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return [];
		}

		$topics    = esc_sql( self::topics_table() );
		$replies   = esc_sql( self::replies_table() );
		$condition = $include_trashed ? '' : "AND r.trashed_at IS NULL AND t.trashed_at IS NULL AND r.moderation_status = 'approved'";
		$rows      = $wpdb->get_results(
			$wpdb->prepare( "SELECT r.* FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id WHERE r.topic_id = %d {$condition} ORDER BY r.created_at ASC, r.id ASC", absint( $topic_id ) ),
			ARRAY_A
		);

		return array_map( [ __CLASS__, 'prepare_reply' ], is_array( $rows ) ? $rows : [] );
	}

	public static function query_topics( array $args = [] ): array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return [
				'items'     => [],
				'total'     => 0,
				'max_pages' => 0,
			];
		}

		$defaults = [
			'page'            => 1,
			'per_page'        => 8,
			'search'          => '',
			'category_id'     => 0,
			'status'          => '',
			'author_ids'      => [],
			'author_id'       => 0,
			'created_from'    => '',
			'created_before'  => '',
			'orderby'         => 'updated',
			'order'           => 'desc',
			'trashed'         => false,
		];
		$args     = wp_parse_args( $args, $defaults );
		$where    = [ $args['trashed'] ? 'trashed_at IS NOT NULL' : 'trashed_at IS NULL' ];
		$values   = [];

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(title LIKE %s OR content LIKE %s)';
			$values[] = $like;
			$values[] = $like;
		}

		if ( absint( $args['category_id'] ) ) {
			$where[]  = 'category_id = %d';
			$values[] = absint( $args['category_id'] );
		}

		if ( '' !== $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = sanitize_key( (string) $args['status'] );
		}

		if ( '' !== $args['created_from'] ) {
			$where[]  = 'created_at >= %s';
			$values[] = $args['created_from'];
		}

		if ( '' !== $args['created_before'] ) {
			$where[]  = 'created_at < %s';
			$values[] = $args['created_before'];
		}

		if ( absint( $args['author_id'] ) ) {
			$where[]  = 'author_id = %d';
			$values[] = absint( $args['author_id'] );
		} elseif ( ! empty( $args['author_ids'] ) ) {
			$author_ids = array_values( array_filter( array_map( 'absint', (array) $args['author_ids'] ) ) );

			if ( ! empty( $author_ids ) ) {
				$where[] = 'author_id IN (' . implode( ',', array_fill( 0, count( $author_ids ), '%d' ) ) . ')';
				$values  = array_merge( $values, $author_ids );
			}
		}

		$where_sql = implode( ' AND ', $where );
		$table     = esc_sql( self::topics_table() );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table is escaped, clauses are fixed, and values use placeholders.
		$total     = (int) $wpdb->get_var( $values ? $wpdb->prepare( $count_sql, $values ) : $count_sql );
		$per_page  = max( 1, min( 100, absint( $args['per_page'] ) ) );
		$page      = max( 1, absint( $args['page'] ) );
		$offset    = ( $page - 1 ) * $per_page;
		$columns   = [ 'title' => 'title', 'created' => 'created_at', 'updated' => 'updated_at' ];
		$orderby   = is_string( $args['orderby'] ) ? ( $columns[ $args['orderby'] ] ?? 'updated_at' ) : 'updated_at';
		$order     = 'asc' === $args['order'] ? 'ASC' : 'DESC';
		$list_sql  = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d";
		$list_args = array_merge( $values, [ $per_page, $offset ] );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table is escaped, clauses are fixed, and values use placeholders.
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ), ARRAY_A );

		return [
			'items'     => array_map( [ __CLASS__, 'prepare_topic' ], is_array( $rows ) ? $rows : [] ),
			'total'     => $total,
			'max_pages' => (int) ceil( $total / $per_page ),
		];
	}

	/** Legacy Post categories still referenced by isolated topics visible to this viewer. */
	public static function legacy_category_ids( int $user_id, bool $view_all, bool $include_trash ): array {
		global $wpdb;

		if ( ( ! $view_all && ! $user_id ) || ! self::schema_is_ready() ) {
			return [];
		}

		$table = esc_sql( self::topics_table() );
		$sql   = "SELECT DISTINCT t.category_id FROM {$table} t
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.category_id AND tt.taxonomy = 'category'
			WHERE t.purge_pending = 0 AND ( %d = 1 OR t.trashed_at IS NULL ) AND ( %d = 1 OR t.author_id = %d )";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only prefix-derived table names are interpolated above.
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, (int) $include_trash, (int) $view_all, $user_id ) ) );
	}

	/** Available topic months in the site timezone, where the list dates are displayed. */
	public static function topic_creation_months( bool $trashed = false ): array {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return [];
		}

		$table     = esc_sql( self::topics_table() );
		$condition = $trashed ? 'IS NOT NULL' : 'IS NULL';
		// Group by UTC day so the first and last timestamp capture both sides of each local midnight.
		$days   = $wpdb->get_results( "SELECT MIN(created_at) AS first_topic, MAX(created_at) AS last_topic FROM {$table} WHERE trashed_at {$condition} GROUP BY DATE(created_at)", ARRAY_A );
		$months = [];
		foreach ( (array) $days as $day ) {
			foreach ( $day as $utc ) {
				$month = get_date_from_gmt( $utc, 'Ym' );
				if ( preg_match( '/^[1-9]\d{3}(0[1-9]|1[0-2])$/D', $month ) ) {
					$months[ $month ] = $month;
				}
			}
		}
		krsort( $months );
		return array_values( $months );
	}

	public static function topic_status_counts( bool $include_trash = false ): array {
		global $wpdb;

		$counts = [ 'all' => 0, 'open' => 0, 'resolved' => 0, 'trash' => 0 ];
		if ( ! self::schema_is_ready() ) {
			return $counts;
		}

		$table     = esc_sql( self::topics_table() );
		$condition = $include_trash ? '' : 'WHERE trashed_at IS NULL';
		$rows      = $wpdb->get_results( "SELECT CASE WHEN trashed_at IS NULL THEN status ELSE 'trash' END AS topic_status, COUNT(*) AS total FROM {$table} {$condition} GROUP BY topic_status", ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$count = (int) $row['total'];
			if ( 'all' !== $row['topic_status'] && isset( $counts[ $row['topic_status'] ] ) ) {
				$counts[ $row['topic_status'] ] = $count;
			}
			if ( 'trash' !== $row['topic_status'] ) {
				$counts['all'] += $count;
			}
		}
		return $counts;
	}

	public static function count_replies( int $topic_id ): int {
		global $wpdb;

		if ( ! self::schema_is_ready() ) {
			return 0;
		}

		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );

		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id WHERE r.topic_id = %d AND r.trashed_at IS NULL AND t.trashed_at IS NULL AND r.moderation_status = 'approved'", absint( $topic_id ) )
		);
	}

	public static function customer_topic_stats( int $customer_id ): array {
		global $wpdb;

		$stats = [ 'total' => 0, 'open' => 0, 'resolved' => 0, 'replies' => 0 ];
		if ( $customer_id <= 0 || ! self::schema_is_ready() ) {
			return $stats;
		}

		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.status, COUNT(DISTINCT t.id) AS topics, COUNT(r.id) AS replies
				FROM {$topics} AS t
				LEFT JOIN {$replies} AS r ON r.topic_id = t.id AND r.trashed_at IS NULL AND r.moderation_status = 'approved'
				WHERE t.author_id = %d AND t.trashed_at IS NULL
				GROUP BY t.status",
				$customer_id
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$count = (int) $row['topics'];
			if ( in_array( $row['status'], [ 'open', 'resolved' ], true ) ) {
				$stats[ $row['status'] ] = $count;
			}
			$stats['total']   += $count;
			$stats['replies'] += (int) $row['replies'];
		}

		return $stats;
	}

	private static function prepare_topic( array $row ): array {
		unset( $row['mail_due'], $row['mail_state'], $row['lifecycle_after_reply'] );
		$row['id']             = absint( $row['id'] ?? 0 );
		$row['author_id']      = absint( $row['author_id'] ?? 0 );
		$row['category_id']    = absint( $row['category_id'] ?? 0 );

		return self::decode_attachments( $row );
	}

	private static function generate_public_key(): string {
		global $wpdb;

		$table = esc_sql( self::topics_table() );

		do {
			$key    = strtolower( wp_generate_password( 20, false, false ) );
			$exists = $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$table} WHERE public_key = %s LIMIT 1", $key )
			);
		} while ( $exists );

		return $key;
	}

	private static function backfill_public_keys(): void {
		global $wpdb;

		$table     = esc_sql( self::topics_table() );
		$topic_ids = $wpdb->get_col( "SELECT id FROM {$table} WHERE public_key = '' OR public_key IS NULL" );

		foreach ( $topic_ids as $topic_id ) {
			$wpdb->update(
				self::topics_table(),
				[ 'public_key' => self::generate_public_key() ],
				[ 'id' => absint( $topic_id ) ],
				[ '%s' ],
				[ '%d' ]
			);
		}
	}

	private static function prepare_reply( array $row ): array {
		unset( $row['mail_due'], $row['mail_state'], $row['lifecycle_followup_claim'], $row['lifecycle_close_claim'] );
		$row['id']             = absint( $row['id'] ?? 0 );
		$row['topic_id']       = absint( $row['topic_id'] ?? 0 );
		$row['author_id']      = absint( $row['author_id'] ?? 0 );

		return self::decode_attachments( $row );
	}

	private static function encode_attachments( array $files ): string {
		return wp_json_encode( $files ? [ 'isolated_files' => $files ] : [] );
	}

	private static function decode_attachments( array $row ): array {
		$value = json_decode( (string) ( $row['attachment_ids'] ?? '' ), true );
		$row['private_files'] = is_array( $value['isolated_files'] ?? null ) ? $value['isolated_files'] : [];
		$row['attachment_ids'] = is_array( $value ) && ! array_key_exists( 'isolated_files', $value )
			? array_values( array_filter( array_map( 'absint', array_filter( $value, 'is_scalar' ) ) ) )
			: [];
		return $row;
	}

	/** A failed insert may have been replayed by wpdb. Never discard bytes on an uncertain read. */
	public static function attachment_manifest_exists( array $files, int $parent_id ): ?bool {
		global $wpdb;
		$table = esc_sql( $parent_id ? self::replies_table() : self::topics_table() );
		$manifest = self::encode_attachments( $files );
		// Use a locking read of the complete manifest, including rows already moved to Trash.
		$query = $parent_id
			? $wpdb->prepare( "SELECT id FROM {$table} WHERE topic_id = %d AND BINARY attachment_ids = %s LIMIT 1 FOR UPDATE", $parent_id, $manifest )
			: $wpdb->prepare( "SELECT id FROM {$table} WHERE BINARY attachment_ids = %s LIMIT 1 FOR UPDATE", $manifest );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both branches prepare the full query above.
		$found = $wpdb->query( $query );
		if ( $wpdb->last_error || ( 0 !== $found && 1 !== $found ) ) {
			return null;
		}
		return 1 === $found;
	}

	/** Use the actual result count. wpdb get_results() can mask a failed query as an empty set. */
	private static function data_rows( string $query ): ?array {
		global $wpdb;
		$show_errors = $wpdb->hide_errors();
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers pass complete prepared statements or a constant query.
			$count = $wpdb->query( $query );
			return is_int( $count ) && ! $wpdb->last_error ? array_map( 'get_object_vars', $wpdb->last_result ) : null;
		} finally {
			$wpdb->show_errors( $show_errors );
		}
	}

	/** Current stored policy for mode-scoped data tools. */
	public static function data_tools_policy(): ?string {
		global $wpdb;
		if ( self::VERSION !== (string) get_option( self::VERSION_OPTION, '' ) ) {
			return null;
		}
		$rows = self::data_rows( $wpdb->prepare(
			"SELECT option_value, SHA2(option_value, 256) AS policy_digest FROM {$wpdb->options} WHERE option_name = %s",
			YoOhw_Support_Settings::OPTION_NAME
		) );
		$saved = maybe_unserialize( $rows[0]['option_value'] ?? '' );
		$digest = $rows[0]['policy_digest'] ?? '';
		// Hash the stored bytes in SQL, before a legacy column charset is converted for PHP.
		return is_array( $saved ) && YoOhw_Support_Settings::STORAGE_ISOLATED === ( $saved['dedicated_portal_mode'] ?? '' )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/D', $digest ) ? $digest : null;
	}

	/** Read an exact confirmation set in one statement. One extra row signals a remaining batch. */
	public static function trash_targets( int $parent, int $id, int $limit ): ?array {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		if ( $parent ) {
			return self::data_rows( $wpdb->prepare(
				"SELECT r.id, r.trashed_at FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
				WHERE t.id = %d AND t.trashed_at IS NULL AND r.trashed_at IS NOT NULL AND (%d = 0 OR r.id = %d)
				ORDER BY r.id LIMIT %d",
				$parent, $id, $id, $limit
			) );
		}
		return self::data_rows( $wpdb->prepare(
			"SELECT id, trashed_at FROM {$topics}
			WHERE trashed_at IS NOT NULL AND (%d = 0 OR id = %d) ORDER BY id LIMIT %d",
			$id, $id, $limit
		) );
	}

	/** Trash-to-purge is irreversible. Restore and this update compete on the same row. */
	public static function claim_purge( int $parent, int $id, string $stamp, string $policy ) {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$option  = YoOhw_Support_Settings::OPTION_NAME;
		if ( $parent ) {
			return $wpdb->query( $wpdb->prepare(
				"UPDATE {$topics} AS t
				STRAIGHT_JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
				STRAIGHT_JOIN {$replies} AS r ON r.topic_id = t.id
				SET r.purge_pending = 1 WHERE t.id = %d AND t.trashed_at IS NULL
					AND r.id = %d AND r.trashed_at = %s AND r.purge_pending = 0",
				$option, $policy, $parent, $id, $stamp
			) );
		}
		return $wpdb->query( $wpdb->prepare(
			"UPDATE {$topics} AS t STRAIGHT_JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
			SET t.purge_pending = 1 WHERE t.id = %d AND t.trashed_at = %s AND t.purge_pending = 0",
			$option, $policy, $id, $stamp
		) );
	}

	/** Verify the exact claimed generation, including after an idempotent retry. */
	public static function claimed_purge( int $parent, int $id, string $stamp ): ?array {
		global $wpdb;
		$table = esc_sql( $parent ? self::replies_table() : self::topics_table() );
		return $parent
			? self::data_rows( $wpdb->prepare( "SELECT id, attachment_ids FROM {$table} WHERE id = %d AND topic_id = %d AND purge_pending = 1 AND trashed_at = %s", $id, $parent, $stamp ) )
			: self::data_rows( $wpdb->prepare( "SELECT id, attachment_ids FROM {$table} WHERE id = %d AND purge_pending = 1 AND trashed_at = %s", $id, $stamp ) );
	}

	public static function purge_reply_manifests( int $topic_id, string $stamp, int $after ): ?array {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		return self::data_rows( $wpdb->prepare(
			"SELECT r.id, r.attachment_ids FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
			WHERE t.id = %d AND t.purge_pending = 1 AND t.trashed_at = %s AND r.id > %d ORDER BY r.id LIMIT 50",
			$topic_id, $stamp, $after
		) );
	}

	/** Check for the same file key anywhere outside the records in this purge. */
	public static function purge_file_is_shared( string $key, int $topic_id, int $reply_id ): ?bool {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$search  = '%' . $wpdb->esc_like( '"' . $key . '"' ) . '%';
		$replies_scope = $reply_id ? 'id <> %d' : 'topic_id <> %d';
		$sql = "SELECT (EXISTS (SELECT 1 FROM {$topics} WHERE id <> %d AND attachment_ids LIKE %s)
			OR EXISTS (SELECT 1 FROM {$replies} WHERE {$replies_scope} AND attachment_ids LIKE %s)) AS shared";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed column comparisons, with escaped table names and prepared values.
		$rows = self::data_rows( $wpdb->prepare( $sql, $reply_id ? 0 : $topic_id, $search, $reply_id ?: $topic_id, $search ) );
		return isset( $rows[0]['shared'] ) ? (bool) $rows[0]['shared'] : null;
	}

	public static function finish_purge( int $parent, int $id, string $stamp, string $policy ) {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$option  = YoOhw_Support_Settings::OPTION_NAME;
		if ( $parent ) {
			return $wpdb->query( $wpdb->prepare(
				"DELETE r FROM {$replies} AS r INNER JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
				WHERE r.id = %d AND r.topic_id = %d AND r.trashed_at = %s AND r.purge_pending = 1",
				$option, $policy, $id, $parent, $stamp
			) );
		}
		return $wpdb->query( $wpdb->prepare(
			"DELETE t, r FROM {$topics} AS t INNER JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
			LEFT JOIN {$replies} AS r ON r.topic_id = t.id
			WHERE t.id = %d AND t.trashed_at = %s AND t.purge_pending = 1",
			$option, $policy, $id, $stamp
		) );
	}

	/** Freeze upper IDs so continuous writes cannot keep a streamed export running indefinitely. */
	public static function export_bounds(): ?array {
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Both names are prefix-derived and escaped.
		$rows = self::data_rows( "SELECT (SELECT MAX(id) FROM {$topics}) AS topic, (SELECT MAX(id) FROM {$replies}) AS reply" );
		return $rows[0] ?? null;
	}

	public static function export_batch( int $parent, int $after, int $until, string $policy ): ?array {
		global $wpdb;
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$option  = YoOhw_Support_Settings::OPTION_NAME;
		if ( $parent ) {
			$rows = self::data_rows( $wpdb->prepare(
				"SELECT r.id, r.author_id, r.content, r.moderation_status, r.created_at, r.updated_at, r.trashed_at
				FROM {$replies} AS r INNER JOIN {$topics} AS t ON t.id = r.topic_id
				INNER JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
				WHERE t.id = %d AND t.purge_pending = 0 AND r.purge_pending = 0 AND r.id > %d AND r.id <= %d ORDER BY r.id LIMIT 100",
				$option, $policy, $parent, $after, $until
			) );
		} else {
			$rows = self::data_rows( $wpdb->prepare(
				"SELECT t.id, t.author_id, t.category_id, t.title, t.content, t.status, t.created_at, t.updated_at, t.trashed_at
				FROM {$topics} AS t INNER JOIN {$wpdb->options} AS o ON o.option_name = %s AND SHA2(o.option_value, 256) = %s
				WHERE t.purge_pending = 0 AND t.id > %d AND t.id <= %d ORDER BY t.id LIMIT 100",
				$option, $policy, $after, $until
			) );
		}
		return [] === $rows && self::data_tools_policy() !== $policy ? null : $rows;
	}

	public static function get_attachment_record( int $topic_id, int $reply_id ): ?array {
		global $wpdb;
		if ( ! self::schema_is_ready() ) {
			return null;
		}
		$topics  = esc_sql( self::topics_table() );
		$replies = esc_sql( self::replies_table() );
		$row = $reply_id
			? $wpdb->get_row( $wpdb->prepare(
				"SELECT t.author_id, r.attachment_ids FROM {$topics} AS t
				INNER JOIN {$replies} AS r ON r.topic_id = t.id
				WHERE t.id = %d AND r.id = %d AND t.trashed_at IS NULL AND r.trashed_at IS NULL AND r.moderation_status = 'approved'",
				$topic_id,
				$reply_id
			), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( "SELECT author_id, attachment_ids FROM {$topics} WHERE id = %d AND trashed_at IS NULL", $topic_id ), ARRAY_A );
		return $row ? self::decode_attachments( $row ) : null;
	}
}
