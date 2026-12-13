<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Settings are also loaded directly by activation and site setup before runtime initialization.
require_once __DIR__ . '/class-yoohw-support-email-settings.php';
require_once __DIR__ . '/class-yoohw-support-calendar.php';
require_once __DIR__ . '/class-yoohw-support-date-time.php';

class YoOhw_Support_Settings {

	const OPTION_NAME        = 'yoohw_support_portal_settings';
	const LEGACY_OPTION_NAME = 'yoohw_support_center_settings';
	private static $wizard_update = false;
	const CREDIT_URL         = 'https://yoohw.com';
	const STORAGE_WORDPRESS  = 'wordpress';
	const STORAGE_ISOLATED   = 'isolated';

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'maybe_migrate_legacy_option' ], 1 );
		add_action( 'init', [ __CLASS__, 'maybe_cleanup_removed_options' ], 2 );
		add_action( 'init', [ 'YoOhw_Support_Database', 'maybe_upgrade' ], 3 );
		add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
		add_action( 'admin_menu', [ __CLASS__, 'register_options_page' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
		add_action( 'add_option_' . self::OPTION_NAME, [ __CLASS__, 'maybe_install_isolated_storage_on_add' ], 10, 2 );
		add_action( 'update_option_' . self::OPTION_NAME, [ __CLASS__, 'maybe_flush_rewrites_after_mode_change' ], 10, 2 );
	}

	public static function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'settings_page_yoohw-support-portal' !== $hook_suffix ) {
			return;
		}

		add_thickbox();

		$css_path = YOOHW_SUPPORT_PORTAL_PATH . 'assets/css/admin.css';
		$js_path  = YOOHW_SUPPORT_PORTAL_PATH . 'assets/js/admin.js';

		wp_enqueue_style(
			'yoohw-support-portal-admin',
			YOOHW_SUPPORT_PORTAL_URL . 'assets/css/admin.css',
			[],
			YoOhw_Support_Assets::version( $css_path )
		);
		wp_enqueue_script(
			'yoohw-support-portal-admin',
			YOOHW_SUPPORT_PORTAL_URL . 'assets/js/admin.js',
			[ 'thickbox' ],
			YoOhw_Support_Assets::version( $js_path ),
			true
		);
	}

	public static function maybe_migrate_legacy_option(): void {
		if ( false !== get_option( self::OPTION_NAME, false ) ) {
			return;
		}

		$legacy_settings = get_option( self::LEGACY_OPTION_NAME, false );

		if ( is_array( $legacy_settings ) ) {
			update_option( self::OPTION_NAME, array_merge( self::defaults(), $legacy_settings ), false );
		}
	}

	public static function defaults(): array {
		$defaults = [
			'allow_topic_attachments'    => '1',
			'allow_reply_attachments'    => '1',
			'attachment_max_count'       => 5,
			'attachment_max_size_mb'     => 5,
			'attachment_types'           => [ 'images', 'video', 'zip' ],
			'attachment_display'         => 'preview',
			'isolated_allow_topic_attachments' => '0',
			'isolated_allow_reply_attachments' => '0',
			'isolated_attachment_max_count'    => 5,
			'isolated_attachment_max_size_mb'  => 5,
			'isolated_attachment_types'        => [ 'images', 'video', 'zip' ],
			'isolated_attachment_display'      => 'preview',
			'collapse_older_replies'     => '1',
			'reply_batch_size'           => 5,
			'topics_per_page'            => 8,
			'auto_resolve_hours'         => 48,
			'working_days'               => [ 0, 1, 2, 3, 4, 5, 6 ],
			'show_working_days'          => '0',
			'isolated_auto_resolve_hours' => 0,
			'isolated_working_days'       => [ 0, 1, 2, 3, 4, 5, 6 ],
			'isolated_show_working_days'  => '0',
			'frontend_date_time'         => 'site',
			'reply_avatar_mode'          => 'wordpress',
			'docs_url'                   => self::default_site_url( '/docs/' ),
			'dedicated_portal_mode'      => self::STORAGE_WORDPRESS,
			'enable_page_ui'             => '1',
			'show_footer_credit'         => '0',
			'ui_primary_color'           => '#225c56',
			'ui_background_color'        => '#f3f7f5',
			'ui_heading_font'            => 'Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
			'ui_content_font'            => 'Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
			'reply_support_badge_label'  => 'Support',
			'reply_customer_badge_label' => 'Customer',
		];

		return apply_filters( 'yoohw_support_settings_defaults', array_merge( $defaults, YoOhw_Support_Email_Settings::defaults() ) );
	}

	public static function get(): array {
		$settings = get_option( self::OPTION_NAME, [] );

		if ( ! is_array( $settings ) ) {
			$settings = [];
		}

		if ( [] === $settings ) {
			$legacy_settings = get_option( self::LEGACY_OPTION_NAME, [] );

			if ( is_array( $legacy_settings ) ) {
				$settings = $legacy_settings;
			}
		}

		return array_merge( self::defaults(), $settings );
	}

	public static function auto_resolve_hours(): int {
		// Cron must observe policy changes made by another request during a batch.
		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return max( 0, (int) self::get()['auto_resolve_hours'] );
	}

	public static function working_days(): array {
		// Re-read the policy at action boundaries in long-running cron batches.
		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return self::get()['working_days'];
	}

	public static function render_frontend_date_time_field(): void {
		$mode = self::get()['frontend_date_time'];
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Frontend date & time', 'yoohw-support-portal' ) . '</legend>';
		foreach ( [ 'site' => __( 'Site settings', 'yoohw-support-portal' ), 'browser' => __( 'Visitor’s browser', 'yoohw-support-portal' ) ] as $value => $label ) {
			echo '<label style="display:block;margin-bottom:8px"><input type="radio" name="' . esc_attr( self::OPTION_NAME . '[frontend_date_time]' ) . '" value="' . esc_attr( $value ) . '" ' . checked( $mode, $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Site settings uses the WordPress date format, time format and timezone. Visitor’s browser uses each visitor’s browser locale and timezone on frontend pages in either storage mode. Support schedules, emails and wp-admin still use site settings. If JavaScript is unavailable, site settings are used.', 'yoohw-support-portal' ) . '</p>';
	}

	public static function render_working_days_field(): void {
		global $wp_locale;
		$settings = self::get();
		$prefix = self::uses_isolated_storage() ? 'isolated_' : '';
		$days   = $settings[ $prefix . 'working_days' ];
		$name   = self::OPTION_NAME . '[' . $prefix . 'working_days][]';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Working days', 'yoohw-support-portal' ) . '</legend>';
		// The hidden sentinel distinguishes an empty selection from an omitted field.
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="">';
		for ( $i = 1; $i <= 7; ++$i ) {
			$day = $i % 7;
			echo '<label style="display:inline-block;margin:0 16px 8px 0"><input type="checkbox" name="' . esc_attr( $name ) . '" value="' . esc_attr( $day ) . '" ' . checked( in_array( $day, $days, true ), true, false ) . '> ' . esc_html( $wp_locale->get_weekday( $day ) ) . '</label> ';
		}
		$name = self::OPTION_NAME . '[' . $prefix . 'show_working_days]';
		echo '<p><input type="hidden" name="' . esc_attr( $name ) . '" value="0">';
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $settings[ $prefix . 'show_working_days' ], '1', false ) . '> ' . esc_html__( 'Show working days to customers', 'yoohw-support-portal' ) . '</label></p>';
		echo '</fieldset><p class="description">' . esc_html__( 'Auto-resolve and reminders count time only on selected days. Unselected days pause the timer and these actions. Each selected day counts in full, without daily office hours. Select at least one day.', 'yoohw-support-portal' ) . '</p>';
		/* translators: %s: WordPress timezone. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Uses the WordPress timezone: %s. Changes apply to existing open topics; overdue actions may run on the next working-day cron pass. Sent reminders are not repeated and resolved topics are not reopened.', 'yoohw-support-portal' ), wp_timezone_string() ) ) . '</p>';
	}

	private static function validate_closing_policy( array $value, array $current ): array {
		$isolated = self::STORAGE_ISOLATED === $value['dedicated_portal_mode'];
		$resolve  = (int) $value[ $isolated ? 'isolated_auto_resolve_hours' : 'auto_resolve_hours' ];
		$warning  = $isolated ? (int) $value['isolated_email_close_hours'] : YoOhw_Support_Email_Settings::reminder_hours( 'close', $value );
		if ( $resolve > 0 && $warning >= $resolve ) {
			add_settings_error( 'yoohw_support_portal', 'closing_policy', __( 'The closing warning must be earlier than auto-resolve. Your changes were not saved. Adjust the warning in Emails or the duration in General first.', 'yoohw-support-portal' ) );
			return $current;
		}
		return $value;
	}

	public static function render_auto_resolve_field(): void {
		$settings = self::get();
		$key      = self::uses_isolated_storage() ? 'isolated_auto_resolve_hours' : 'auto_resolve_hours';
		?>
		<input type="number" class="small-text" id="yoohw-auto-resolve-hours" name="<?php echo esc_attr( self::OPTION_NAME . '[' . $key . ']' ); ?>" min="0" step="1" value="<?php echo esc_attr( $settings[ $key ] ); ?>"> <?php esc_html_e( 'hours', 'yoohw-support-portal' ); ?>
		<p class="description"><?php esc_html_e( 'Hours counted on working days after the latest support reply without a customer response. Leave empty or enter 0 to disable. Resolving prevents new replies. Changes apply to existing open topics; shortening this time or re-enabling may resolve overdue topics on a later cron pass. Resolved topics are not reopened.', 'yoohw-support-portal' ); ?></p>
		<?php
	}

	public static function feature_enabled( string $key ): bool {
		return in_array( self::get()[ $key ] ?? false, [ '1', 1, true ], true );
	}

	private static function bounded_number( $value, int $default, int $maximum ): int {
		return is_scalar( $value ) && is_numeric( $value ) ? max( 1, min( $maximum, (int) $value ) ) : $default;
	}

	private static function attachment_prefix(): string {
		return self::uses_isolated_storage() ? 'isolated_' : '';
	}

	public static function attachment_max_count(): int {
		$limit = self::bounded_number( self::get()[ self::attachment_prefix() . 'attachment_max_count' ], 5, 20 );
		$server_limit = ini_get( 'max_file_uploads' );
		return is_numeric( $server_limit ) ? max( 0, min( $limit, (int) $server_limit ) ) : $limit;
	}

	public static function attachment_max_bytes(): int {
		$mb = self::bounded_number( self::get()[ self::attachment_prefix() . 'attachment_max_size_mb' ], 5, 1024 );
		return max( 0, min( $mb * MB_IN_BYTES, wp_max_upload_size() ) );
	}

	public static function topics_per_page(): int {
		return self::bounded_number( self::get()['topics_per_page'], 8, 100 );
	}

	public static function reply_batch_size(): int {
		return self::bounded_number( self::get()['reply_batch_size'], 5, 100 );
	}

	public static function attachment_mimes( ?array $selected = null ): array {
		$groups = [
			'images' => [ 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif' ],
			'video'  => [ 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov|qt' => 'video/quicktime' ],
			'zip'    => [ 'zip' => 'application/zip' ],
		];
		$selected = $selected ?? self::get()[ self::attachment_prefix() . 'attachment_types' ];
		$mimes = [];
		foreach ( is_array( $selected ) ? $selected : [] as $group ) {
			if ( is_string( $group ) && isset( $groups[ $group ] ) ) {
				$mimes = array_merge( $mimes, $groups[ $group ] );
			}
		}
		return $mimes;
	}

	public static function uploads_enabled( string $context ): bool {
		return in_array( $context, [ 'topic', 'reply' ], true )
			&& self::feature_enabled( self::attachment_prefix() . 'allow_' . $context . '_attachments' )
			&& self::attachment_max_count() > 0 && self::attachment_max_bytes() > 0
			&& ! empty( self::attachment_mimes() );
	}

	public static function attachment_accept(): string {
		$mimes = self::attachment_mimes();
		return implode( ',', array_values( $mimes ) ) . ( isset( $mimes['zip'] ) ? ',.zip' : '' );
	}

	public static function attachment_type_label(): string {
		return strtoupper( str_replace( '|', ', ', implode( ', ', array_keys( self::attachment_mimes() ) ) ) );
	}

	public static function attachment_previews_enabled(): bool {
		return 'links' !== self::get()[ self::attachment_prefix() . 'attachment_display' ];
	}

	public static function wordpress_reply_avatars_enabled(): bool {
		return 'initials' !== self::get()['reply_avatar_mode'];
	}

	public static function render_attachment_options(): void {
		$settings = self::get();
		$name = self::OPTION_NAME;
		$prefix = self::attachment_prefix();
		?>
		<p class="description"><?php esc_html_e( 'Attachment settings apply to the selected storage mode. Existing files keep their protected download links when new uploads are disabled.', 'yoohw-support-portal' ); ?></p>
		<fieldset class="yoohw-feature-options">
			<legend class="screen-reader-text"><?php esc_html_e( 'Attachment options', 'yoohw-support-portal' ); ?></legend>
			<?php foreach ( [ 'allow_topic_attachments' => __( 'Allow attachments in new topics', 'yoohw-support-portal' ), 'allow_reply_attachments' => __( 'Allow attachments in replies', 'yoohw-support-portal' ) ] as $key => $label ) : ?>
				<label><input type="hidden" name="<?php echo esc_attr( $name . '[' . $prefix . $key . ']' ); ?>" value="0"><input type="checkbox" name="<?php echo esc_attr( $name . '[' . $prefix . $key . ']' ); ?>" value="1" <?php checked( self::feature_enabled( $prefix . $key ) ); ?>> <?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>
			<label><?php esc_html_e( 'Maximum files per submission', 'yoohw-support-portal' ); ?> <input type="number" class="small-text" name="<?php echo esc_attr( $name . '[' . $prefix . 'attachment_max_count]' ); ?>" min="1" max="20" step="1" value="<?php echo esc_attr( self::bounded_number( $settings[ $prefix . 'attachment_max_count' ], 5, 20 ) ); ?>"></label>
			<label><?php esc_html_e( 'Maximum size per file (MB)', 'yoohw-support-portal' ); ?> <input type="number" class="small-text" name="<?php echo esc_attr( $name . '[' . $prefix . 'attachment_max_size_mb]' ); ?>" min="1" max="1024" step="1" value="<?php echo esc_attr( self::bounded_number( $settings[ $prefix . 'attachment_max_size_mb' ], 5, 1024 ) ); ?>"></label>
			<p class="description"><?php /* translators: 1: Effective file count, 2: Effective file-size limit. */ echo esc_html( sprintf( __( 'Current effective limit: %1$d files, %2$s each. WordPress/PHP limits can lower your configured limits.', 'yoohw-support-portal' ), self::attachment_max_count(), size_format( self::attachment_max_bytes() ) ) ); ?></p>
			<fieldset>
				<legend><?php esc_html_e( 'Allowed file groups', 'yoohw-support-portal' ); ?></legend>
				<input type="hidden" name="<?php echo esc_attr( $name . '[' . $prefix . 'attachment_types][]' ); ?>" value="">
				<?php foreach ( [ 'images' => __( 'Images (JPG, PNG, WebP, GIF)', 'yoohw-support-portal' ), 'video' => __( 'Videos (MP4, WebM, MOV)', 'yoohw-support-portal' ), 'zip' => __( 'ZIP archives', 'yoohw-support-portal' ) ] as $key => $label ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $name . '[' . $prefix . 'attachment_types][]' ); ?>" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $settings[ $prefix . 'attachment_types' ], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
				<?php endforeach; ?>
				<p class="description"><?php esc_html_e( 'Select at least one group to accept new files. These choices do not change access to existing files.', 'yoohw-support-portal' ); ?></p>
			</fieldset>
			<div>
				<label for="yoohw-attachment-display"><?php esc_html_e( 'Display existing attachments', 'yoohw-support-portal' ); ?></label>
				<select id="yoohw-attachment-display" name="<?php echo esc_attr( $name . '[' . $prefix . 'attachment_display]' ); ?>">
					<option value="preview" <?php selected( self::attachment_previews_enabled() ); ?>><?php esc_html_e( 'Preview images and videos', 'yoohw-support-portal' ); ?></option>
					<option value="links" <?php selected( ! self::attachment_previews_enabled() ); ?>><?php esc_html_e( 'Download links only', 'yoohw-support-portal' ); ?></option>
				</select>
			</div>
		</fieldset>
		<?php
	}

	public static function render_conversation_options(): void {
		$name = self::OPTION_NAME;
		?>
		<fieldset class="yoohw-feature-options">
			<legend class="screen-reader-text"><?php esc_html_e( 'Conversation options', 'yoohw-support-portal' ); ?></legend>
			<label><input type="hidden" name="<?php echo esc_attr( $name . '[collapse_older_replies]' ); ?>" value="0"><input type="checkbox" name="<?php echo esc_attr( $name . '[collapse_older_replies]' ); ?>" value="1" <?php checked( self::feature_enabled( 'collapse_older_replies' ) ); ?>> <?php esc_html_e( 'Collapse older replies', 'yoohw-support-portal' ); ?></label>
			<label><?php esc_html_e( 'Replies shown initially and per expansion', 'yoohw-support-portal' ); ?> <input type="number" class="small-text" name="<?php echo esc_attr( $name . '[reply_batch_size]' ); ?>" min="1" max="100" step="1" value="<?php echo esc_attr( self::reply_batch_size() ); ?>"></label>
			<label><?php esc_html_e( 'Topics per page', 'yoohw-support-portal' ); ?> <input type="number" class="small-text" name="<?php echo esc_attr( $name . '[topics_per_page]' ); ?>" min="1" max="100" step="1" value="<?php echo esc_attr( self::topics_per_page() ); ?>"></label>
			<div>
				<label for="yoohw-reply-avatar-mode"><?php esc_html_e( 'Reply avatars', 'yoohw-support-portal' ); ?></label>
				<select id="yoohw-reply-avatar-mode" name="<?php echo esc_attr( $name . '[reply_avatar_mode]' ); ?>">
					<option value="wordpress" <?php selected( self::wordpress_reply_avatars_enabled() ); ?>><?php esc_html_e( 'Use WordPress avatars', 'yoohw-support-portal' ); ?></option>
					<option value="initials" <?php selected( ! self::wordpress_reply_avatars_enabled() ); ?>><?php esc_html_e( 'Initials only', 'yoohw-support-portal' ); ?></option>
				</select>
			</div>
			<p class="description"><?php esc_html_e( 'WordPress avatars also respect the WordPress Show Avatars setting. Topic limits apply to the portal, embedded lists, and customer profiles.', 'yoohw-support-portal' ); ?></p>
		</fieldset>
		<?php
	}

	public static function get_url( string $key ): string {
		$settings = self::get();
		$defaults = self::defaults();
		$url      = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';

		if ( '' === $url && isset( $defaults[ $key ] ) && ! self::url_field_allows_empty( $key ) ) {
			$url = $defaults[ $key ];
		}

		return esc_url_raw( $url );
	}

	public static function page_ui_enabled(): bool {
		if ( ! self::dedicated_portal_mode_enabled() || self::uses_isolated_storage() ) {
			return false;
		}

		$settings = self::get();

		return ! empty( $settings['enable_page_ui'] );
	}

	public static function dedicated_portal_mode_enabled(): bool {
		$settings = self::get();

		return in_array( $settings['dedicated_portal_mode'], [ self::STORAGE_WORDPRESS, self::STORAGE_ISOLATED, '1', 1, true ], true );
	}

	public static function storage_mode(): string {
		$settings = self::get();
		$mode     = isset( $settings['dedicated_portal_mode'] ) ? sanitize_key( (string) $settings['dedicated_portal_mode'] ) : '';

		if ( self::STORAGE_ISOLATED === $mode ) {
			return self::STORAGE_ISOLATED;
		}

		return self::STORAGE_WORDPRESS;
	}

	public static function uses_isolated_storage(): bool {
		return self::STORAGE_ISOLATED === self::storage_mode();
	}

	public static function footer_credit_enabled(): bool {
		$settings = self::get();

		return ! empty( $settings['show_footer_credit'] );
	}

	public static function credit_url(): string {
		return self::CREDIT_URL;
	}

	public static function credit_label(): string {
		return __( 'Power by YoOhw Studio', 'yoohw-support-portal' );
	}

	public static function reply_side_labels(): array {
		$settings = self::get();
		$labels   = [
			'support'  => self::sanitize_badge_label( $settings['reply_support_badge_label'] ?? '' ),
			'customer' => self::sanitize_badge_label( $settings['reply_customer_badge_label'] ?? '' ),
		];

		if ( '' === $labels['support'] ) {
			$labels['support'] = __( 'Support', 'yoohw-support-portal' );
		}

		if ( '' === $labels['customer'] ) {
			$labels['customer'] = __( 'Customer', 'yoohw-support-portal' );
		}

		$labels = apply_filters( 'yoohw_support_reply_side_labels', $labels );
		$labels = is_array( $labels ) ? $labels : [];

		return [
			'support'  => self::sanitize_badge_label( $labels['support'] ?? '' ) ?: __( 'Support', 'yoohw-support-portal' ),
			'customer' => self::sanitize_badge_label( $labels['customer'] ?? '' ) ?: __( 'Customer', 'yoohw-support-portal' ),
		];
	}

	public static function ui_palette(): array {
		$settings = self::get();
		$defaults = self::defaults();
		$base     = self::derive_ui_palette( $settings, $defaults );
		$palette  = apply_filters( 'yoohw_support_ui_palette', $base, $settings, $defaults );

		return is_array( $palette ) ? array_merge( $base, $palette ) : $base;
	}

	public static function register_settings(): void {
		register_setting(
			'yoohw_support_portal',
			self::OPTION_NAME,
			[
				'type'              => 'array',
				'sanitize_callback' => [ __CLASS__, 'sanitize' ],
				'default'           => self::defaults(),
			]
		);

		add_settings_section(
			'yoohw_support_portal_setup',
			__( 'Site purpose', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_setup_section_description' ],
			'yoohw-support-portal'
		);

		add_settings_field(
			'dedicated_portal_mode',
			__( 'Dedicated portal mode', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_storage_mode_field' ],
			'yoohw-support-portal',
			'yoohw_support_portal_setup',
			[ 'key' => 'dedicated_portal_mode' ]
		);

		add_settings_section(
			'yoohw_support_portal_links',
			__( 'Support links', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_section_description' ],
			'yoohw-support-portal'
		);

		foreach ( self::field_labels() as $key => $label ) {
			add_settings_field(
				$key,
				$label,
				[ __CLASS__, 'render_url_field' ],
				'yoohw-support-portal',
				'yoohw_support_portal_links',
				[
					'key'   => $key,
					'label' => $label,
				]
			);
		}

		add_settings_section(
			'yoohw_support_portal_ui',
			__( 'Plugin UI', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_ui_section_description' ],
			'yoohw-support-portal'
		);

		add_settings_field(
			'portal_identity',
			__( 'Portal identity', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_portal_identity_field' ],
			'yoohw-support-portal',
			'yoohw_support_portal_ui'
		);

		if ( ! self::uses_isolated_storage() ) {
			add_settings_field(
				'enable_page_ui',
				__( 'WordPress pages', 'yoohw-support-portal' ),
				[ __CLASS__, 'render_checkbox_field' ],
				'yoohw-support-portal',
				'yoohw_support_portal_ui',
				[
					'key'         => 'enable_page_ui',
					'label'       => __( 'Render standard WordPress pages with the plugin UI.', 'yoohw-support-portal' ),
					'description' => __( 'Support routes always use the plugin UI. This option also applies the same shell, assets, and content styling to regular pages you create in WordPress.', 'yoohw-support-portal' ),
				]
			);
		}

		add_settings_field(
			'show_footer_credit',
			__( 'Footer credit', 'yoohw-support-portal' ),
			[ __CLASS__, 'render_checkbox_field' ],
			'yoohw-support-portal',
			'yoohw_support_portal_ui',
			[
				'key'         => 'show_footer_credit',
				'label'       => __( 'Show "Power by YoOhw Studio" in the portal footer and email footer.', 'yoohw-support-portal' ),
				'description' => __( 'Disabled by default. Enable only when you explicitly want to display plugin credit on your support portal.', 'yoohw-support-portal' ),
			]
		);

		foreach ( self::ui_color_fields() as $key => $field ) {
			add_settings_field(
				$key,
				$field['label'],
				[ __CLASS__, 'render_color_field' ],
				'yoohw-support-portal',
				'yoohw_support_portal_ui',
				[
					'key'         => $key,
					'label'       => $field['label'],
					'description' => $field['description'] ?? '',
				]
			);
		}

		foreach ( self::ui_font_fields() as $key => $field ) {
			add_settings_field(
				$key,
				$field['label'],
				[ __CLASS__, 'render_font_field' ],
				'yoohw-support-portal',
				'yoohw_support_portal_ui',
				[
					'key'         => $key,
					'label'       => $field['label'],
					'description' => $field['description'] ?? '',
				]
			);
		}

		foreach ( self::ui_badge_label_fields() as $key => $field ) {
			add_settings_field(
				$key,
				$field['label'],
				[ __CLASS__, 'render_text_field' ],
				'yoohw-support-portal',
				'yoohw_support_portal_ui',
				[
					'key'         => $key,
					'label'       => $field['label'],
					'description' => $field['description'] ?? '',
					'maxlength'   => 32,
				]
			);
		}

		add_settings_field( 'frontend_date_time', __( 'Frontend date & time', 'yoohw-support-portal' ), [ __CLASS__, 'render_frontend_date_time_field' ], 'yoohw-support-portal', 'yoohw_support_portal_ui' );

		add_settings_section( 'yoohw_support_portal_features', __( 'Support features', 'yoohw-support-portal' ), '__return_false', 'yoohw-support-portal' );
		add_settings_field( 'attachment_options', __( 'Attachments', 'yoohw-support-portal' ), [ __CLASS__, 'render_attachment_options' ], 'yoohw-support-portal', 'yoohw_support_portal_features' );
		add_settings_field( 'conversation_options', __( 'Conversations and lists', 'yoohw-support-portal' ), [ __CLASS__, 'render_conversation_options' ], 'yoohw-support-portal', 'yoohw_support_portal_features' );

		add_settings_section( 'yoohw_support_portal_lifecycle', __( 'Topic lifecycle', 'yoohw-support-portal' ), '__return_false', 'yoohw-support-portal' );
		add_settings_field( 'auto_resolve_hours', __( 'Auto-resolve after', 'yoohw-support-portal' ), [ __CLASS__, 'render_auto_resolve_field' ], 'yoohw-support-portal', 'yoohw_support_portal_lifecycle', [ 'label_for' => 'yoohw-auto-resolve-hours' ] );

		add_settings_field( 'working_days', __( 'Working days', 'yoohw-support-portal' ), [ __CLASS__, 'render_working_days_field' ], 'yoohw-support-portal', 'yoohw_support_portal_lifecycle' );

		add_settings_section( 'yoohw_support_portal_shortcodes', __( 'Shortcodes', 'yoohw-support-portal' ), [ __CLASS__, 'render_shortcode_guide' ], 'yoohw-support-portal' );
	}

	public static function register_options_page(): void {
		add_options_page(
			__( 'Support Portal', 'yoohw-support-portal' ),
			__( 'Support Portal', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::MANAGE_SETTINGS,
			'yoohw-support-portal',
			[ __CLASS__, 'render_options_page' ]
		);
	}

	/** Persist the mode selected by the nonce-checked wizard without processing a General form. */
	public static function save_wizard_mode( string $mode ): bool {
		if ( ! in_array( $mode, [ self::STORAGE_WORDPRESS, self::STORAGE_ISOLATED ], true ) ) {
			return false;
		}
		$settings = self::get();
		$settings['dedicated_portal_mode'] = $mode;
		self::$wizard_update = true;
		try {
			update_option( self::OPTION_NAME, $settings, false );
		} finally {
			self::$wizard_update = false;
		}
		return $mode === self::get()['dedicated_portal_mode'];
	}

	public static function sanitize( $value ): array {
		$clean    = [];
		$value    = is_array( $value ) ? $value : [];
		if ( self::$wizard_update ) {
			return $value;
		}
		$defaults = self::defaults();
		$current  = self::get();
		$tab      = isset( $value['_tab'] ) && is_string( $value['_tab'] ) ? $value['_tab'] : '';
		if ( 'emails' === $tab ) {
			return self::validate_closing_policy( array_merge( $current, YoOhw_Support_Email_Settings::sanitize( $value, $current ) ), $current );
		}

		foreach ( self::field_labels() as $key => $label ) {
			$default = $defaults[ $key ] ?? '';
			$url = isset( $value[ $key ] ) ? trim( (string) wp_unslash( $value[ $key ] ) ) : '';

			if ( '' === $url ) {
				$clean[ $key ] = self::url_field_allows_empty( $key ) ? '' : $default;
				continue;
			}

			$clean[ $key ] = esc_url_raw( $url );
		}

		$active_mode  = self::dedicated_portal_mode_enabled() ? self::storage_mode() : '0';
		$storage_mode = isset( $value['dedicated_portal_mode'] ) && is_string( $value['dedicated_portal_mode'] )
			? sanitize_key( $value['dedicated_portal_mode'] ) : $active_mode;
		$clean['dedicated_portal_mode'] = $active_mode;
		$modes = [ self::STORAGE_WORDPRESS, self::STORAGE_ISOLATED ];
		if ( $active_mode !== $storage_mode && in_array( $active_mode, $modes, true ) && in_array( $storage_mode, $modes, true ) ) {
			$conflicts = YoOhw_Support_Site_Check::route_conflicts( $storage_mode );
			if ( $conflicts ) {
				add_settings_error( 'yoohw_support_portal', 'portal_route_conflict', sprintf(
					/* translators: %s: comma-separated existing website paths. */
					__( 'The storage mode was not changed because these URLs are already in use: %s', 'yoohw-support-portal' ),
					implode( ', ', $conflicts )
				) );
			} else {
				$clean['dedicated_portal_mode'] = $storage_mode;
			}
		}
		$clean['enable_page_ui'] = self::STORAGE_WORDPRESS === $active_mode
			? ( ! empty( $value['enable_page_ui'] ) ? '1' : '0' )
			: $current['enable_page_ui'];
		$clean['show_footer_credit']    = ! empty( $value['show_footer_credit'] ) ? '1' : '0';

		foreach ( self::ui_color_fields() as $key => $field ) {
			$default = $defaults[ $key ] ?? '';
			$raw     = $value[ $key ] ?? $current[ $key ];
			$color   = is_string( $raw ) ? sanitize_hex_color( wp_unslash( $raw ) ) : '';

			$clean[ $key ] = $color ?: $default;
		}

		foreach ( self::ui_font_fields() as $key => $field ) {
			$default = $defaults[ $key ] ?? '';
			$font    = isset( $value[ $key ] ) ? self::sanitize_font_stack( $value[ $key ] ) : '';

			$clean[ $key ] = '' !== $font ? $font : $default;
		}

		foreach ( self::ui_badge_label_fields() as $key => $field ) {
			$default = $defaults[ $key ] ?? '';
			$label   = isset( $value[ $key ] ) ? self::sanitize_badge_label( $value[ $key ] ) : '';

			$clean[ $key ] = '' !== $label ? $label : $default;
		}

		// Keep attachment and lifecycle options separate across storage modes.
		$prefix = self::STORAGE_ISOLATED === $current['dedicated_portal_mode'] ? 'isolated_' : '';
		$mode_input = $clean['dedicated_portal_mode'] === $current['dedicated_portal_mode'] ? $value : [];
		$clean['collapse_older_replies'] = in_array( $value['collapse_older_replies'] ?? $current['collapse_older_replies'], [ '1', 1, true ], true ) ? '1' : '0';
		foreach ( [ 'reply_batch_size' => 100, 'topics_per_page' => 100 ] as $key => $maximum ) {
			$clean[ $key ] = self::bounded_number( $value[ $key ] ?? $current[ $key ], (int) $defaults[ $key ], $maximum );
		}
		foreach ( [ 'allow_topic_attachments', 'allow_reply_attachments', 'attachment_max_count', 'attachment_max_size_mb', 'attachment_types', 'attachment_display' ] as $field ) {
			$clean[ $field ] = $current[ $field ];
			$clean[ 'isolated_' . $field ] = $current[ 'isolated_' . $field ];
		}
		foreach ( [ 'allow_topic_attachments', 'allow_reply_attachments' ] as $field ) {
			$key = $prefix . $field;
			$clean[ $key ] = in_array( $mode_input[ $key ] ?? $current[ $key ], [ '1', 1, true ], true ) ? '1' : '0';
		}
		foreach ( [ 'attachment_max_count' => 20, 'attachment_max_size_mb' => 1024 ] as $field => $maximum ) {
			$key = $prefix . $field;
			$clean[ $key ] = self::bounded_number( $mode_input[ $key ] ?? $current[ $key ], (int) $defaults[ $key ], $maximum );
		}
		$key = $prefix . 'attachment_types';
		$types = $mode_input[ $key ] ?? $current[ $key ];
		$clean[ $key ] = array_values( array_intersect( [ 'images', 'video', 'zip' ], is_array( $types ) ? array_filter( $types, 'is_string' ) : [] ) );
		$key = $prefix . 'attachment_display';
		$clean[ $key ] = 'links' === ( $mode_input[ $key ] ?? $current[ $key ] ) ? 'links' : 'preview';
		$clean['reply_avatar_mode'] = 'initials' === ( $value['reply_avatar_mode'] ?? $current['reply_avatar_mode'] ) ? 'initials' : 'wordpress';

		$clean['frontend_date_time'] = $current['frontend_date_time'];
		if ( array_key_exists( 'frontend_date_time', $value ) ) {
			if ( in_array( $value['frontend_date_time'], [ 'site', 'browser' ], true ) ) {
				$clean['frontend_date_time'] = $value['frontend_date_time'];
			} else {
				add_settings_error( 'yoohw_support_portal', 'frontend_date_time', __( 'Choose a valid frontend date and time setting. Your previous selection was retained.', 'yoohw-support-portal' ) );
			}
		}

		foreach ( [ 'working_days', 'auto_resolve_hours', 'show_working_days' ] as $field ) {
			$clean[ $field ] = $current[ $field ];
			$clean[ 'isolated_' . $field ] = $current[ 'isolated_' . $field ];
		}
		$key = $prefix . 'show_working_days';
		$clean[ $key ] = in_array( $mode_input[ $key ] ?? $current[ $key ], [ '1', 1, true ], true ) ? '1' : '0';
		$key = $prefix . 'working_days';
		if ( array_key_exists( $key, $mode_input ) ) {
			$raw = $mode_input[ $key ];
			$days = [];
			$valid = is_array( $raw );
			foreach ( is_array( $raw ) ? $raw : [] as $day ) {
				if ( '' === $day ) {
					continue;
				}
				if ( ! in_array( $day, [ 0, 1, 2, 3, 4, 5, 6, '0', '1', '2', '3', '4', '5', '6' ], true ) ) {
					$valid = false;
					break;
				}
				$days[] = (int) $day;
			}
			if ( ! $valid || ! $days ) {
				add_settings_error( 'yoohw_support_portal', 'working_days', __( 'Select at least one valid working day. Your previous working days were retained.', 'yoohw-support-portal' ) );
			} else {
				$clean[ $key ] = array_values( array_unique( $days ) );
				sort( $clean[ $key ] );
			}
		}

		$key = $prefix . 'auto_resolve_hours';
		if ( array_key_exists( $key, $mode_input ) ) {
			$raw = is_scalar( $mode_input[ $key ] ) && ! is_bool( $mode_input[ $key ] ) ? trim( (string) $mode_input[ $key ] ) : null;
			$hours = '' === $raw ? 0 : filter_var( $raw, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => intdiv( PHP_INT_MAX, HOUR_IN_SECONDS ) ] ] );
			if ( null === $raw || false === $hours ) {
				add_settings_error( 'yoohw_support_portal', 'auto_resolve_hours', __( 'Enter a non-negative whole number of hours for auto-resolve. The previous duration was retained.', 'yoohw-support-portal' ) );
			} else {
				$clean[ $key ] = $hours;
			}
		}
		return self::validate_closing_policy( array_merge( $clean, YoOhw_Support_Email_Settings::sanitize( 'general' === $tab ? [] : $value, $current ) ), $current );
	}

	public static function render_section_description(): void {
		echo '<p>' . esc_html__( 'Configure external URLs used by the plugin UI.', 'yoohw-support-portal' ) . '</p>';
	}

	public static function render_setup_section_description(): void {
		echo '<p>' . esc_html__( 'Choose where support topics and replies are stored. Switching modes does not migrate or delete either dataset.', 'yoohw-support-portal' ) . '</p>';
	}

	public static function render_ui_section_description(): void {
		if ( self::uses_isolated_storage() ) {
			echo '<p>' . esc_html__( 'The isolated support portal uses the plugin layout only within the /support/ namespace. The site homepage, WordPress pages, author archives, and 404 pages continue to use the active theme.', 'yoohw-support-portal' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Support routes use the plugin layout instead of the active theme template. You can optionally apply the same layout to standard WordPress pages and 404 pages, then customize its identity, colors, typography, and reply badge labels below.', 'yoohw-support-portal' ) . '</p>';
	}

	public static function render_url_field( array $args ): void {
		$key      = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : '';
		$settings = self::get();
		$value    = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
		$id       = self::OPTION_NAME . '_' . $key;
		$name     = self::OPTION_NAME . '[' . $key . ']';

		?>
		<input
			type="url"
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text code"
		>
		<?php
	}

	public static function render_checkbox_field( array $args ): void {
		$key         = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : '';
		$label       = isset( $args['label'] ) ? (string) $args['label'] : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$settings    = self::get();
		$value       = ! empty( $settings[ $key ] );
		$id          = self::OPTION_NAME . '_' . $key;
		$name        = self::OPTION_NAME . '[' . $key . ']';

		?>
		<label for="<?php echo esc_attr( $id ); ?>">
			<input
				type="checkbox"
				id="<?php echo esc_attr( $id ); ?>"
				name="<?php echo esc_attr( $name ); ?>"
				value="1"
				<?php checked( $value ); ?>
			>
			<?php echo esc_html( $label ); ?>
		</label>
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function render_portal_identity_field(): void {
		$site_title    = get_bloginfo( 'name' ) ?: __( 'Support Portal', 'yoohw-support-portal' );
		$site_tagline  = trim( (string) get_bloginfo( 'description' ) );
		$site_icon_url = get_site_icon_url( 64 );
		$general_url   = admin_url( 'options-general.php' );
		?>
		<div class="yoohw-portal-identity-preview">
			<?php if ( $site_icon_url ) : ?>
				<img src="<?php echo esc_url( $site_icon_url ); ?>" alt="">
			<?php else : ?>
				<span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
			<?php endif; ?>
			<span>
				<strong><?php echo esc_html( $site_title ); ?></strong>
				<span><?php echo esc_html( '' !== $site_tagline ? $site_tagline : __( 'No tagline configured', 'yoohw-support-portal' ) ); ?></span>
			</span>
		</div>
		<p class="description">
			<?php esc_html_e( 'The portal icon, title, and subtitle use the Site Icon, Site Title, and Tagline from General Settings.', 'yoohw-support-portal' ); ?>
		</p>
		<p>
			<a class="button button-secondary" href="<?php echo esc_url( $general_url ); ?>">
				<?php esc_html_e( 'Open General Settings', 'yoohw-support-portal' ); ?>
			</a>
		</p>
		<?php
	}

	public static function render_storage_mode_field( array $args ): void {
		$key      = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : 'dedicated_portal_mode';
		$mode     = self::dedicated_portal_mode_enabled() ? self::storage_mode() : '0';
		$name     = self::OPTION_NAME . '[' . $key . ']';
		$choices  = [
			self::STORAGE_ISOLATED  => [
				'label'       => __( 'Create isolated support data', 'yoohw-support-portal' ),
				'description' => __( 'Stores new topics and replies in dedicated plugin tables under the /support/ namespace. These tables are created only after this option is saved.', 'yoohw-support-portal' ),
				'recommended' => false,
			],
			self::STORAGE_WORDPRESS => [
				'label'       => __( 'Use WordPress posts and comments', 'yoohw-support-portal' ),
				'description' => __( 'Stores topics and replies in the native posts and comments tables. Recommended for a new, blank WordPress installation dedicated entirely to the support portal.', 'yoohw-support-portal' ),
				'recommended' => true,
			],
		];
		?>
		<?php if ( ! self::dedicated_portal_mode_enabled() ) : ?>
			<p>
				<?php esc_html_e( 'The portal is off. Choose a storage mode in the setup wizard to enable it.', 'yoohw-support-portal' ); ?>
				<a class="button" href="<?php echo esc_url( YoOhw_Support_Setup_Wizard::url() ); ?>"><?php esc_html_e( 'Run setup', 'yoohw-support-portal' ); ?></a>
			</p>
		<?php endif; ?>
		<fieldset class="yoohw-storage-mode-options" <?php disabled( ! self::dedicated_portal_mode_enabled() ); ?>>
			<legend class="screen-reader-text"><?php esc_html_e( 'Dedicated portal data mode', 'yoohw-support-portal' ); ?></legend>
			<?php foreach ( $choices as $value => $choice ) : ?>
				<label class="yoohw-storage-mode-option">
					<input
						type="radio"
						name="<?php echo esc_attr( $name ); ?>"
						value="<?php echo esc_attr( $value ); ?>"
						<?php checked( $mode, $value ); ?>
					>
					<span>
						<strong>
							<?php echo esc_html( $choice['label'] ); ?>
							<?php if ( ! empty( $choice['recommended'] ) ) : ?>
								<span class="yoohw-storage-mode-recommendation"><?php esc_html_e( 'Recommended for new blank sites', 'yoohw-support-portal' ); ?></span>
							<?php endif; ?>
						</strong>
						<span class="description"><?php echo esc_html( $choice['description'] ); ?></span>
					</span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<p class="description"><?php esc_html_e( 'After switching storage modes, configure attachments, Working days, and lifecycle automation for the selected mode.', 'yoohw-support-portal' ); ?></p>
		<?php if ( self::uses_isolated_storage() && current_user_can( YoOhw_Support_Capabilities::MANAGE_CATEGORIES ) ) : ?>
			<p class="description">
				<?php esc_html_e( 'New isolated topics use dedicated support categories. Set their access methods in Support topics.', 'yoohw-support-portal' ); ?>
				<a href="<?php echo esc_url( admin_url( YoOhw_Support_Categories::MENU ) ); ?>"><?php esc_html_e( 'Manage support categories', 'yoohw-support-portal' ); ?></a>
			</p>
		<?php endif; ?>
		<?php
	}

	public static function render_color_field( array $args ): void {
		$key         = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$settings    = self::get();
		$value       = isset( $settings[ $key ] ) ? sanitize_hex_color( (string) $settings[ $key ] ) : '';
		$id          = self::OPTION_NAME . '_' . $key;
		$name        = self::OPTION_NAME . '[' . $key . ']';

		if ( ! $value ) {
			$defaults = self::defaults();
			$value    = $defaults[ $key ] ?? '#000000';
		}

		?>
		<span class="yoohw-color-field" data-yoohw-color-field>
			<input
				type="color"
				id="<?php echo esc_attr( $id ); ?>"
				name="<?php echo esc_attr( $name ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				data-yoohw-color-picker
			>
			<input
				type="text"
				value="<?php echo esc_attr( $value ); ?>"
				class="yoohw-color-hex code"
				pattern="^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$"
				maxlength="7"
				aria-label="<?php /* translators: %s: Color setting label. */ echo esc_attr( sprintf( __( '%s hex color', 'yoohw-support-portal' ), $args['label'] ?? $key ) ); ?>"
				data-yoohw-color-hex
			>
		</span>
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function render_font_field( array $args ): void {
		$key         = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : '';
		$label       = isset( $args['label'] ) ? (string) $args['label'] : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$settings    = self::get();
		$value       = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		$id          = self::OPTION_NAME . '_' . $key;
		$name        = self::OPTION_NAME . '[' . $key . ']';
		$options     = self::font_options();

		?>
		<select
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			class="regular-text yoohw-font-source-select"
			data-yoohw-font-select
			data-yoohw-font-label="<?php echo esc_attr( $label ); ?>"
		>
			<?php if ( '' !== $value && ! array_key_exists( $value, $options ) ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" selected>
					<?php /* translators: %s: Current custom font stack. */ echo esc_html( sprintf( __( 'Current custom font (%s)', 'yoohw-support-portal' ), $value ) ); ?>
				</option>
			<?php endif; ?>
			<?php foreach ( $options as $font_stack => $label ) : ?>
				<option value="<?php echo esc_attr( $font_stack ); ?>" <?php selected( $value, $font_stack ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function render_text_field( array $args ): void {
		$key         = isset( $args['key'] ) ? sanitize_key( $args['key'] ) : '';
		$description = isset( $args['description'] ) ? (string) $args['description'] : '';
		$maxlength   = isset( $args['maxlength'] ) ? max( 1, (int) $args['maxlength'] ) : 80;
		$settings    = self::get();
		$value       = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
		$id          = self::OPTION_NAME . '_' . $key;
		$name        = self::OPTION_NAME . '[' . $key . ']';

		?>
		<input
			type="text"
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			class="regular-text"
			maxlength="<?php echo esc_attr( (string) $maxlength ); ?>"
		>
		<?php if ( $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	public static function custom_ui_css(): string {
		$settings = self::get();
		$defaults = self::defaults();
		$palette  = self::ui_palette();
		$vars     = [
			'--yoohw-bg'                 => $palette['background'],
			'--yoohw-surface'            => $palette['surface'],
			'--yoohw-surface-muted'      => $palette['surface_muted'],
			'--yoohw-customer-surface'   => $palette['customer_surface'],
			'--yoohw-customer-border'    => $palette['customer_border'],
			'--yoohw-border'             => $palette['border'],
			'--yoohw-text'               => $palette['text'],
			'--yoohw-muted'              => $palette['muted'],
			'--yoohw-primary'            => $palette['primary'],
			'--yoohw-primary-text'       => $palette['primary_text'],
			'--yoohw-primary-hover-text' => $palette['primary_hover_text'],
			'--yoohw-primary-link'       => $palette['primary_link'],
			'--yoohw-primary-strong'     => $palette['primary_strong'],
			'--yoohw-primary-soft'       => $palette['primary_soft'],
			'--yoohw-primary-faint'      => $palette['primary_faint'],
			'--yoohw-primary-border'     => $palette['primary_border'],
			'--yoohw-primary-shadow'     => $palette['primary_shadow'],
			'--yoohw-font-heading'       => self::sanitize_font_stack( $settings['ui_heading_font'] ?? $defaults['ui_heading_font'] ) ?: $defaults['ui_heading_font'],
			'--yoohw-font-content'       => self::sanitize_font_stack( $settings['ui_content_font'] ?? $defaults['ui_content_font'] ) ?: $defaults['ui_content_font'],
		];

		$declarations = '';

		foreach ( $vars as $property => $value ) {
			$declarations .= $property . ':' . $value . ';';
		}

		return '.yoohw-support-body,.yoohw-support{' . $declarations . '}';
	}

	public static function render_shortcode_guide(): void {
		$shortcodes = [
			'yoohw_post_form'          => __( 'New-topic form with category selection and attachments when enabled. Guests see a login prompt.', 'yoohw-support-portal' ),
			'yoohw_login_form'         => __( 'Login form using the existing authentication and SSO rules.', 'yoohw-support-portal' ),
			'yoohw_lost_password_form' => __( 'Password-recovery form. Reset links continue to use the portal.', 'yoohw-support-portal' ),
			'yoohw_support_topics'     => __( 'Topic list with search, filters, and pagination. Customers see their own topics; staff access follows existing permissions.', 'yoohw-support-portal' ),
		];
		?>
		<p><?php esc_html_e( 'Embed support forms and topic lists in pages using your theme. The existing portal stays available.', 'yoohw-support-portal' ); ?></p>
		<p><button type="button" class="button" id="yoohw-shortcode-guide-open" data-dialog-title="<?php esc_attr_e( 'Shortcode guide', 'yoohw-support-portal' ); ?>" aria-haspopup="dialog"><?php esc_html_e( 'View shortcode guide', 'yoohw-support-portal' ); ?></button></p>
		<div id="yoohw-shortcode-guide" hidden>
			<div class="yoohw-shortcode-guide">
				<p><?php esc_html_e( 'Add a Shortcode block to a regular WordPress page, then paste one of these tags. No attributes are required.', 'yoohw-support-portal' ); ?></p>
				<dl class="yoohw-shortcode-list">
					<?php foreach ( $shortcodes as $tag => $description ) : ?>
						<div><dt><code><?php echo esc_html( '[' . $tag . ']' ); ?></code></dt><dd><?php echo esc_html( $description ); ?></dd></div>
					<?php endforeach; ?>
				</dl>
				<h3><?php esc_html_e( 'Use your theme', 'yoohw-support-portal' ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Choose a unique page slug, such as customer-help. Avoid portal routes such as /topics/, /new/, /login/, and /support/.', 'yoohw-support-portal' ); ?></li>
					<li><?php esc_html_e( 'With WordPress posts/comments storage, turn off the WordPress pages option under Plugin UI and use pretty permalinks. The homepage remains the portal dashboard. In isolated storage, regular pages already use your theme.', 'yoohw-support-portal' ); ?></li>
					<li><?php esc_html_e( 'Use each shortcode at most once per page. Place login and password-recovery forms on separate pages. Add headings using your page editor.', 'yoohw-support-portal' ); ?></li>
				</ol>
				<h3><?php esc_html_e( 'Keep in mind', 'yoohw-support-portal' ); ?></h3>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'Exclude these pages from page, CDN, and builder caches for every visitor. Builders must render shortcodes on the server before footer scripts; cached HTML and client-side insertion are not supported.', 'yoohw-support-portal' ); ?></li>
					<li><?php esc_html_e( 'Topic details, replies, new-topic links, and successful topic submissions open the existing portal. Authentication rules and redirects remain unchanged.', 'yoohw-support-portal' ); ?></li>
					<li><?php esc_html_e( 'Portal and embedded components share Support features settings, colors, and fonts. Both storage modes support protected uploads when uploads are enabled for the selected mode.', 'yoohw-support-portal' ); ?></li>
				</ul>
			</div>
		</div>
		<?php
	}

	private static function active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		return isset( $_GET['tab'] ) && 'emails' === $_GET['tab'] ? 'emails' : 'general';
	}

	public static function render_options_page(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}

		$tab = self::active_tab();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Support Portal', 'yoohw-support-portal' ); ?></h1>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success message flag. ?>
			<?php if ( isset( $_GET['yoohw_portal_setup'] ) && 'wizard_complete' === sanitize_key( wp_unslash( $_GET['yoohw_portal_setup'] ) ) ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Support Portal setup is complete. You can fine-tune the portal settings below.', 'yoohw-support-portal' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( self::uses_isolated_storage() && YoOhw_Support_Setup_Wizard::STATUS_CATEGORIES === get_option( YoOhw_Support_Setup_Wizard::STATUS_OPTION ) ) : ?>
				<div class="notice notice-info">
					<p>
						<?php esc_html_e( 'Support Portal setup is still in progress.', 'yoohw-support-portal' ); ?>
						<a href="<?php echo esc_url( YoOhw_Support_Setup_Wizard::url() ); ?>"><?php esc_html_e( 'Return to setup', 'yoohw-support-portal' ); ?></a>
					</p>
				</div>
			<?php endif; ?>
			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Support Portal settings', 'yoohw-support-portal' ); ?>">
				<?php foreach ( [ 'general' => __( 'General', 'yoohw-support-portal' ), 'emails' => __( 'Emails', 'yoohw-support-portal' ) ] as $key => $label ) : ?>
					<a class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>" <?php echo $tab === $key ? 'aria-current="page"' : ''; ?> href="<?php echo esc_url( add_query_arg( [ 'page' => 'yoohw-support-portal', 'tab' => $key ], admin_url( 'options-general.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
			<?php
			if ( 'general' === $tab && class_exists( 'YoOhw_Support_Site_Check' ) ) {
				YoOhw_Support_Site_Check::render_setup_panel();
			}
			?>
			<?php settings_errors( 'yoohw_support_portal' ); ?>
			<form method="post" action="options.php">
				<input type="hidden" name="<?php echo esc_attr( self::OPTION_NAME . '[_tab]' ); ?>" value="<?php echo esc_attr( $tab ); ?>">
				<?php
				settings_fields( 'yoohw_support_portal' );
				if ( 'emails' === $tab ) {
					YoOhw_Support_Email_Settings::render_fields();
				} else {
					do_settings_sections( 'yoohw-support-portal' );
				}
				submit_button();
				?>
			</form>
			<?php if ( 'emails' === $tab ) { YoOhw_Support_Email_Settings::render_tools(); } ?>
			</div>
		<?php
	}

	private static function default_site_url( string $path ): string {
		return function_exists( 'home_url' ) ? home_url( $path ) : $path;
	}

	public static function maybe_flush_rewrites_after_mode_change( $old_value, $value ): void {
		$old_value   = is_array( $old_value ) ? $old_value : [];
		$value       = is_array( $value ) ? $value : [];
		$old_mode    = sanitize_key( (string) ( $old_value['dedicated_portal_mode'] ?? '' ) );
		$new_mode    = sanitize_key( (string) ( $value['dedicated_portal_mode'] ?? '' ) );
		$old_enabled = ! empty( $old_mode );
		$new_enabled = ! empty( $new_mode );

		if (
			self::STORAGE_ISOLATED === $new_mode &&
			self::STORAGE_ISOLATED !== $old_mode &&
			class_exists( 'YoOhw_Support_Database' )
		) {
			YoOhw_Support_Database::install();
		}

		if ( $old_enabled === $new_enabled && $old_mode === $new_mode ) {
			return;
		}

		// The next request registers only the new mode's rules before rebuilding.
		delete_option( 'yoohw_support_routes_version' );
	}

	public static function maybe_install_isolated_storage_on_add( $option_name, $value ): void {
		$value = is_array( $value ) ? $value : [];
		$mode  = sanitize_key( (string) ( $value['dedicated_portal_mode'] ?? '' ) );

		if ( self::STORAGE_ISOLATED === $mode && class_exists( 'YoOhw_Support_Database' ) ) {
			YoOhw_Support_Database::install();
		}
	}

	private static function field_labels(): array {
		$labels = [
			'docs_url'          => __( 'Documentation URL', 'yoohw-support-portal' ),
		];

		return apply_filters( 'yoohw_support_settings_url_fields', $labels );
	}

	private static function url_field_allows_empty( string $key ): bool {
		$keys = apply_filters( 'yoohw_support_settings_empty_url_fields', [ 'docs_url' ] );
		$keys = is_array( $keys ) ? array_map( 'sanitize_key', $keys ) : [ 'docs_url' ];

		return in_array( sanitize_key( $key ), $keys, true );
	}

	public static function maybe_cleanup_removed_options(): void {
		$settings = get_option( self::OPTION_NAME, false );

		if ( ! is_array( $settings ) ) {
			return;
		}

		$removed = [ 'contact_url', 'footer_url', 'enable_not_found_ui' ];
		$changed = false;

		foreach ( $removed as $key ) {
			if ( array_key_exists( $key, $settings ) ) {
				unset( $settings[ $key ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			update_option( self::OPTION_NAME, $settings, false );
		}
	}

	private static function render_color_sync_script(): void {
		?>
		<?php
	}

	private static function render_font_select_script(): void {
		?>
		<?php
	}

	private static function ui_color_fields(): array {
		return [
			'ui_primary_color'    => [
				'label'       => __( 'Primary color', 'yoohw-support-portal' ),
				'description' => __( 'Used by primary buttons, links, and active states. Hover states are generated automatically.', 'yoohw-support-portal' ),
			],
			'ui_background_color' => [
				'label'       => __( 'Background color', 'yoohw-support-portal' ),
				'description' => __( 'Main background color. Surface, border, text, and muted colors are generated automatically.', 'yoohw-support-portal' ),
			],
		];
	}

	private static function derive_ui_palette( array $settings, array $defaults ): array {
		$primary       = sanitize_hex_color( (string) ( $settings['ui_primary_color'] ?? '' ) ) ?: $defaults['ui_primary_color'];
		$background    = sanitize_hex_color( (string) ( $settings['ui_background_color'] ?? '' ) ) ?: $defaults['ui_background_color'];
		$is_light      = self::hex_luminance( $background ) >= 0.179;
		$surface       = self::mix_hex_colors( $background, '#ffffff', $is_light ? 0.82 : 0.08 );
		$muted_surface = $is_light ? '#f8fafc' : self::mix_hex_colors( $background, '#ffffff', 0.12 );

		// Mid-tone dark backgrounds need darker surfaces to retain readable light text.
		if ( ! $is_light && self::hex_luminance( $background ) > 0.1 ) {
			$surface       = self::mix_hex_colors( $background, '#000000', 0.16 );
			$muted_surface = self::mix_hex_colors( $background, '#000000', 0.08 );
		}

		$soft          = self::mix_hex_colors( $primary, $is_light ? '#ffffff' : $surface, 0.9 );
		$faint         = self::mix_hex_colors( $primary, $is_light ? '#ffffff' : $surface, 0.96 );
		$strong        = self::mix_hex_colors( $primary, '#000000', 0.16 );
		$customer      = $is_light ? '#fffdf4' : self::mix_hex_colors( $surface, '#fef3c7', 0.06 );
		$surfaces      = [ $background, $surface, $muted_surface, $soft, $faint, $customer ];

		return [
			'primary'            => $primary,
			'primary_strong'     => $strong,
			'primary_soft'       => $soft,
			'primary_faint'      => $faint,
			'primary_border'     => self::mix_hex_colors( $primary, $is_light ? '#ffffff' : $surface, 0.62 ),
			'primary_shadow'     => self::hex_to_rgba( $primary, 0.16 ),
			'primary_text'       => self::contrasting_ui_color( self::hex_luminance( $primary ) >= 0.179 ? '#18212f' : '#ffffff', [ $primary ] ),
			'primary_hover_text' => self::contrasting_ui_color( self::hex_luminance( $strong ) >= 0.179 ? '#18212f' : '#ffffff', [ $strong ] ),
			'primary_link'       => self::contrasting_ui_color( $strong, $surfaces ),
			'background'         => $background,
			'surface'            => $surface,
			'surface_muted'      => $muted_surface,
			'customer_surface'   => $customer,
			'customer_border'    => $is_light ? '#fde68a' : self::mix_hex_colors( $surface, '#fbbf24', 0.35 ),
			'border'             => self::mix_hex_colors( $background, $is_light ? '#647084' : '#ffffff', $is_light ? 0.22 : 0.2 ),
			'text'               => self::contrasting_ui_color( $is_light ? '#18212f' : '#f8fafc', $surfaces ),
			'muted'              => self::contrasting_ui_color( $is_light ? '#647084' : '#cbd5e1', $surfaces ),
		];
	}

	private static function contrasting_ui_color( string $color, array $backgrounds ): string {
		$minimum_contrast = static function ( string $candidate ) use ( $backgrounds ): float {
			$luminance = self::hex_luminance( $candidate );
			$minimum   = 21.0;

			foreach ( $backgrounds as $background ) {
				$other   = self::hex_luminance( $background );
				$minimum = min( $minimum, ( max( $luminance, $other ) + 0.05 ) / ( min( $luminance, $other ) + 0.05 ) );
			}

			return $minimum;
		};

		$target = $minimum_contrast( '#000000' ) > $minimum_contrast( '#ffffff' ) ? '#000000' : '#ffffff';

		for ( $step = 0; $step <= 20; $step++ ) {
			$candidate = self::mix_hex_colors( $color, $target, $step / 20 );
			if ( $minimum_contrast( $candidate ) >= 4.5 ) {
				return $candidate;
			}
		}

		return $target;
	}

	private static function mix_hex_colors( string $base, string $target, float $amount ): string {
		$base_rgb   = self::hex_to_rgb( $base );
		$target_rgb = self::hex_to_rgb( $target );
		$amount     = max( 0, min( 1, $amount ) );
		$output     = [];

		foreach ( [ 'r', 'g', 'b' ] as $channel ) {
			$output[ $channel ] = (int) round( $base_rgb[ $channel ] + ( ( $target_rgb[ $channel ] - $base_rgb[ $channel ] ) * $amount ) );
		}

		return self::rgb_to_hex( $output );
	}

	private static function hex_luminance( string $hex ): float {
		$rgb = self::hex_to_rgb( $hex );

		foreach ( $rgb as $channel => $value ) {
			$value           = $value / 255;
			$rgb[ $channel ] = $value <= 0.03928 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 );
		}

		return ( 0.2126 * $rgb['r'] ) + ( 0.7152 * $rgb['g'] ) + ( 0.0722 * $rgb['b'] );
	}

	private static function hex_to_rgb( string $hex ): array {
		$hex = ltrim( $hex, '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return [
			'r' => hexdec( substr( $hex, 0, 2 ) ),
			'g' => hexdec( substr( $hex, 2, 2 ) ),
			'b' => hexdec( substr( $hex, 4, 2 ) ),
		];
	}

	private static function hex_to_rgba( string $hex, float $alpha ): string {
		$rgb   = self::hex_to_rgb( $hex );
		$alpha = max( 0, min( 1, $alpha ) );

		return 'rgba(' . (int) $rgb['r'] . ', ' . (int) $rgb['g'] . ', ' . (int) $rgb['b'] . ', ' . $alpha . ')';
	}

	private static function rgb_to_hex( array $rgb ): string {
		return sprintf(
			'#%02x%02x%02x',
			max( 0, min( 255, (int) $rgb['r'] ) ),
			max( 0, min( 255, (int) $rgb['g'] ) ),
			max( 0, min( 255, (int) $rgb['b'] ) )
		);
	}

	private static function ui_font_fields(): array {
		return [
			'ui_heading_font' => [
				'label'       => __( 'Heading font', 'yoohw-support-portal' ),
				'description' => __( 'CSS font-family stack used for headings. The plugin does not load external font files automatically.', 'yoohw-support-portal' ),
			],
			'ui_content_font' => [
				'label'       => __( 'Content font', 'yoohw-support-portal' ),
				'description' => __( 'CSS font-family stack used for body text and form controls.', 'yoohw-support-portal' ),
			],
		];
	}

	private static function font_options(): array {
		return [
			'Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif' => __( 'Inter / System UI', 'yoohw-support-portal' ),
			'ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif'        => __( 'System UI', 'yoohw-support-portal' ),
			'Arial, Helvetica, sans-serif'                                                              => __( 'Arial', 'yoohw-support-portal' ),
			'Helvetica, Arial, sans-serif'                                                              => __( 'Helvetica', 'yoohw-support-portal' ),
			'Verdana, Geneva, sans-serif'                                                               => __( 'Verdana', 'yoohw-support-portal' ),
			'Tahoma, Geneva, sans-serif'                                                                => __( 'Tahoma', 'yoohw-support-portal' ),
			'Trebuchet MS, Arial, sans-serif'                                                           => __( 'Trebuchet MS', 'yoohw-support-portal' ),
			'Georgia, "Times New Roman", serif'                                                         => __( 'Georgia', 'yoohw-support-portal' ),
			'"Times New Roman", Times, serif'                                                           => __( 'Times New Roman', 'yoohw-support-portal' ),
			'Palatino, "Palatino Linotype", "Book Antiqua", serif'                                      => __( 'Palatino', 'yoohw-support-portal' ),
			'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace'                          => __( 'System Monospace', 'yoohw-support-portal' ),
		];
	}

	private static function ui_badge_label_fields(): array {
		return [
			'reply_support_badge_label'  => [
				'label'       => __( 'Support reply badge', 'yoohw-support-portal' ),
				'description' => __( 'Label shown on replies from support/admin users.', 'yoohw-support-portal' ),
			],
			'reply_customer_badge_label' => [
				'label'       => __( 'Customer reply badge', 'yoohw-support-portal' ),
				'description' => __( 'Label shown on replies from regular customers.', 'yoohw-support-portal' ),
			],
		];
	}

	private static function sanitize_font_stack( $value ): string {
		$value = trim( wp_strip_all_tags( wp_unslash( (string) $value ) ) );
		$value = preg_replace( '/[^a-zA-Z0-9\s,\-_".\']/', '', $value );
		$value = preg_replace( '/\s+/', ' ', (string) $value );

		return trim( (string) $value );
	}

	private static function sanitize_badge_label( $value ): string {
		$value = sanitize_text_field( wp_unslash( (string) $value ) );
		$value = preg_replace( '/\s+/', ' ', $value );
		$value = trim( (string) $value );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, 32 );
		}

		return substr( $value, 0, 32 );
	}
}
