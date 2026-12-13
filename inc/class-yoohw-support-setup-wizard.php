<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YoOhw_Support_Setup_Wizard {

	const STATUS_OPTION = 'yoohw_support_setup_wizard_status';
	const STATUS_PENDING = 'pending';
	const STATUS_COMPLETE = 'complete';
	const STATUS_DEFERRED = 'deferred';
	const STATUS_CATEGORIES = 'categories';
	const PAGE_SLUG = 'yoohw-support-setup-wizard';
	const ACTION_COMPLETE = 'yoohw_support_complete_setup_wizard';
	const ACTION_DEFER = 'yoohw_support_defer_setup_wizard';

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'register_page' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_admin_assets' ] );
		add_action( 'admin_notices', [ __CLASS__, 'category_screen_notice' ] );
		add_action( 'admin_post_' . self::ACTION_COMPLETE, [ __CLASS__, 'handle_complete' ] );
		add_action( 'admin_post_' . self::ACTION_DEFER, [ __CLASS__, 'handle_defer' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( YOOHW_SUPPORT_PORTAL_FILE ), [ __CLASS__, 'plugin_action_links' ] );
	}

	public static function mark_pending_on_first_install( bool $is_first_install ): void {
		if ( $is_first_install && false === get_option( self::STATUS_OPTION, false ) ) {
			add_option( self::STATUS_OPTION, self::STATUS_PENDING, '', false );
		}
	}

	public static function register_page(): void {
		$page_title = __( 'Set up Support Portal', 'yoohw-support-portal' );
		$hook = add_submenu_page(
			'',
			$page_title,
			__( 'Support Portal Setup', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::MANAGE_SETTINGS,
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ]
		);

		if ( $hook ) {
			// WordPress cannot infer the title of a page without a visible parent menu.
			add_action( 'load-' . $hook, static function () use ( $page_title ): void {
				$GLOBALS['title'] = $page_title;
			} );
		}
	}

	public static function enqueue_admin_assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( self::PAGE_SLUG !== $page ) {
			return;
		}

		$path = YOOHW_SUPPORT_PORTAL_PATH . 'assets/css/admin.css';
		wp_enqueue_style( 'yoohw-support-portal-admin', YOOHW_SUPPORT_PORTAL_URL . 'assets/css/admin.css', [], YoOhw_Support_Assets::version( $path ) );
	}

	public static function render_page(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to set up the support portal.', 'yoohw-support-portal' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only return link from the category editor.
		$category_step = isset( $_GET['setup_step'] ) && 'categories' === $_GET['setup_step'];
		if ( YoOhw_Support_Settings::uses_isolated_storage() && (
			$category_step || self::STATUS_CATEGORIES === get_option( self::STATUS_OPTION ) || ! self::has_category()
		) ) {
			self::render_category_step();
			return;
		}

		$conflicts   = YoOhw_Support_Site_Check::route_conflicts_for_modes(
			[ YoOhw_Support_Settings::STORAGE_ISOLATED, YoOhw_Support_Settings::STORAGE_WORDPRESS ]
		);
		$result      = YoOhw_Support_Site_Check::scan( $conflicts[ YoOhw_Support_Settings::STORAGE_WORDPRESS ] );
		$recommended = ! empty( $result['compatible'] )
			? YoOhw_Support_Settings::STORAGE_WORDPRESS
			: YoOhw_Support_Settings::STORAGE_ISOLATED;
		if ( $conflicts[ $recommended ] ) {
			$recommended = '';
		}
		?>
		<div class="wrap yoohw-setup-wizard">
			<div class="yoohw-setup-shell">
				<header class="yoohw-setup-header">
					<span class="yoohw-setup-step"><?php esc_html_e( 'Initial setup', 'yoohw-support-portal' ); ?></span>
					<h1><?php esc_html_e( 'Choose how your support data is stored', 'yoohw-support-portal' ); ?></h1>
					<p><?php esc_html_e( 'Support Portal can run independently alongside an existing website, or use native WordPress posts and comments on a dedicated support site.', 'yoohw-support-portal' ); ?></p>
				</header>
				<?php self::render_error(); ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_COMPLETE ); ?>">
					<?php wp_nonce_field( self::ACTION_COMPLETE ); ?>

					<div class="yoohw-setup-options">
						<?php self::render_mode_card(
							YoOhw_Support_Settings::STORAGE_ISOLATED,
							__( 'Create isolated support data', 'yoohw-support-portal' ),
							__( 'Best for an existing website, content site, store, or community where regular posts and comments must remain untouched.', 'yoohw-support-portal' ),
							[
								__( 'Stores support topics and replies in dedicated plugin tables.', 'yoohw-support-portal' ),
								__( 'Runs the support portal under the /support/ namespace.', 'yoohw-support-portal' ),
								__( 'Keeps existing posts, comments, archives, and theme pages separate.', 'yoohw-support-portal' ),
							],
							$recommended,
							$conflicts[ YoOhw_Support_Settings::STORAGE_ISOLATED ]
						); ?>

						<?php self::render_mode_card(
							YoOhw_Support_Settings::STORAGE_WORDPRESS,
							__( 'Use WordPress posts and comments', 'yoohw-support-portal' ),
							__( 'Best for a new blank WordPress installation used entirely as a support portal.', 'yoohw-support-portal' ),
							[
								__( 'Stores topics as posts and replies as comments.', 'yoohw-support-portal' ),
								__( 'Works naturally with the native WordPress post and comment tools.', 'yoohw-support-portal' ),
								__( 'Replaces the site homepage with the support dashboard and treats WordPress posts as support topics.', 'yoohw-support-portal' ),
							],
							$recommended,
							$conflicts[ YoOhw_Support_Settings::STORAGE_WORDPRESS ]
						); ?>
					</div>

					<div class="yoohw-setup-note">
						<strong><?php esc_html_e( 'Before you continue', 'yoohw-support-portal' ); ?></strong>
						<span><?php esc_html_e( 'Switching modes later does not migrate or delete data. Dedicated database tables are prepared when you continue with isolated mode.', 'yoohw-support-portal' ); ?></span>
					</div>

					<div class="yoohw-setup-actions">
						<button type="submit" class="button button-primary button-hero" <?php disabled( ! in_array( [], $conflicts, true ) ); ?>><?php esc_html_e( 'Continue', 'yoohw-support-portal' ); ?></button>
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION_DEFER ), self::ACTION_DEFER ) ); ?>"><?php esc_html_e( 'Set up later', 'yoohw-support-portal' ); ?></a>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	private static function render_mode_card( string $value, string $title, string $description, array $benefits, string $recommended, array $conflicts ): void {
		$is_recommended = $value === $recommended;
		?>
		<label class="yoohw-setup-option">
			<span class="yoohw-setup-option-heading">
				<input type="radio" name="storage_mode" value="<?php echo esc_attr( $value ); ?>" <?php checked( $is_recommended ); ?> <?php disabled( (bool) $conflicts ); ?> required>
				<strong><?php echo esc_html( $title ); ?></strong>
				<?php if ( $is_recommended ) : ?>
					<span class="yoohw-setup-recommended"><?php esc_html_e( 'Recommended for this site', 'yoohw-support-portal' ); ?></span>
				<?php endif; ?>
			</span>
			<span class="yoohw-setup-description"><?php echo esc_html( $description ); ?></span>
			<ul>
				<?php foreach ( $benefits as $benefit ) : ?>
					<li><?php echo esc_html( $benefit ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $conflicts ) : ?>
				<div class="yoohw-setup-conflicts">
					<strong><?php esc_html_e( 'URL conflict', 'yoohw-support-portal' ); ?></strong>
					<p><?php esc_html_e( 'These URLs are already in use. Move the existing content before selecting this mode.', 'yoohw-support-portal' ); ?></p>
					<ul>
						<?php foreach ( $conflicts as $path ) : ?>
							<li><code><?php echo esc_html( $path ); ?></code></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</label>
		<?php
	}

	private static function has_category(): bool {
		if ( YoOhw_Support_Database::VERSION !== (string) get_option( YoOhw_Support_Database::VERSION_OPTION )
			|| ! YoOhw_Support_Database::tables_exist() ) {
			return false;
		}
		$terms = get_terms( [ 'taxonomy' => YoOhw_Support_Categories::TAXONOMY, 'hide_empty' => false ] );
		$user_id = get_current_user_id();
		$manage  = current_user_can( YoOhw_Support_Capabilities::MANAGE_CATEGORIES );
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( YoOhw_Support_Categories::allows( $term, [], $user_id, true )
				&& YoOhw_Shortcode::topic_category_selectable( $term->term_id, $user_id, $manage ) ) {
				return true;
			}
		}
		return false;
	}

	private static function render_category_step(): void {
		$ready = self::has_category();
		?>
		<div class="wrap yoohw-setup-wizard">
			<div class="yoohw-setup-shell">
				<header class="yoohw-setup-header">
					<span class="yoohw-setup-step"><?php esc_html_e( 'Step 2 of 2 · Isolated support data', 'yoohw-support-portal' ); ?></span>
					<h1><?php esc_html_e( 'Set up your first support category', 'yoohw-support-portal' ); ?></h1>
					<p><?php esc_html_e( 'Customers need an available category before they can create topics. Add a category and choose Access code or User role as its access method.', 'yoohw-support-portal' ); ?></p>
				</header>
				<?php self::render_error(); ?>
				<div class="yoohw-setup-note">
					<strong><?php echo esc_html( $ready ? __( 'Category ready', 'yoohw-support-portal' ) : __( 'Category required', 'yoohw-support-portal' ) ); ?></strong>
					<span><?php echo esc_html( $ready
						? __( 'A configured category is available for new topics. You can now finish setup.', 'yoohw-support-portal' )
						: __( 'Open Support topics → Categories, add a category and save its access method. Then return here to finish setup.', 'yoohw-support-portal' ) ); ?></span>
				</div>
				<div class="yoohw-setup-actions">
					<?php if ( current_user_can( YoOhw_Support_Capabilities::MANAGE_CATEGORIES ) ) : ?>
						<a class="button <?php echo $ready ? 'button-secondary' : 'button-primary'; ?>" href="<?php echo esc_url( add_query_arg( 'yoohw_setup', 'categories', admin_url( YoOhw_Support_Categories::MENU ) ) ); ?>"><?php esc_html_e( 'Manage support categories', 'yoohw-support-portal' ); ?></a>
					<?php elseif ( ! $ready ) : ?>
						<p><?php esc_html_e( 'Ask a team member who manages support categories to finish this step.', 'yoohw-support-portal' ); ?></p>
					<?php endif; ?>
					<a class="button button-secondary" href="<?php echo esc_url( admin_url( 'options-general.php?page=yoohw-support-portal' ) ); ?>"><?php esc_html_e( 'Open Support Portal settings', 'yoohw-support-portal' ); ?></a>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_COMPLETE ); ?>">
						<input type="hidden" name="setup_step" value="categories">
						<?php wp_nonce_field( self::ACTION_COMPLETE ); ?>
						<button type="submit" class="button <?php echo $ready ? 'button-primary' : 'button-secondary'; ?>" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Finish setup', 'yoohw-support-portal' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	private static function render_error(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only error code.
		$error = isset( $_GET['setup_error'] ) && is_string( $_GET['setup_error'] ) ? sanitize_key( wp_unslash( $_GET['setup_error'] ) ) : '';
		$errors = [
			'invalid_mode'      => __( 'Choose a valid storage mode.', 'yoohw-support-portal' ),
			'route_conflict'   => __( 'This mode cannot be enabled while its portal URLs are in use. Review the conflicts below.', 'yoohw-support-portal' ),
			'category_required' => __( 'Add an available support category before finishing setup.', 'yoohw-support-portal' ),
			'save_failed'       => __( 'The storage choice could not be saved. Try again.', 'yoohw-support-portal' ),
		];
		if ( isset( $errors[ $error ] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $errors[ $error ] ) . '</p></div>';
		}
	}

	public static function category_screen_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only link back to the wizard.
		$from_wizard = isset( $_GET['yoohw_setup'] ) && 'categories' === $_GET['yoohw_setup'];
		if ( ! YoOhw_Support_Settings::uses_isolated_storage()
			|| ( ! $from_wizard && self::STATUS_CATEGORIES !== get_option( self::STATUS_OPTION ) )
			|| ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS )
			|| YoOhw_Support_Categories::TAXONOMY !== ( get_current_screen()->taxonomy ?? '' ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'After saving a support category, return to the setup wizard.', 'yoohw-support-portal' )
			. ' <a href="' . esc_url( add_query_arg( 'setup_step', 'categories', self::url() ) ) . '">' . esc_html__( 'Return to setup', 'yoohw-support-portal' ) . '</a></p></div>';
	}

	public static function handle_complete(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to set up the support portal.', 'yoohw-support-portal' ) );
		}

		check_admin_referer( self::ACTION_COMPLETE );

		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Submit the setup form to continue.', 'yoohw-support-portal' ), '', [ 'response' => 405 ] );
		}

		if ( ! empty( $_POST['setup_step'] ) && 'categories' === $_POST['setup_step'] ) {
			if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ! self::has_category() ) {
				self::redirect_to_step( 'category_required' );
			}
		} else {
			if ( YoOhw_Support_Settings::uses_isolated_storage() && self::STATUS_CATEGORIES === get_option( self::STATUS_OPTION ) ) {
				self::redirect_to_step();
			}
			$mode = isset( $_POST['storage_mode'] ) && is_string( $_POST['storage_mode'] ) ? sanitize_key( wp_unslash( $_POST['storage_mode'] ) ) : '';
			if ( ! in_array( $mode, [ YoOhw_Support_Settings::STORAGE_ISOLATED, YoOhw_Support_Settings::STORAGE_WORDPRESS ], true ) ) {
				self::redirect_to_step( 'invalid_mode' );
			}
			if ( YoOhw_Support_Site_Check::route_conflicts( $mode ) ) {
				self::redirect_to_step( 'route_conflict' );
			}
			if ( ! YoOhw_Support_Settings::save_wizard_mode( $mode ) ) {
				self::redirect_to_step( 'save_failed' );
			}
			if ( YoOhw_Support_Settings::STORAGE_ISOLATED === $mode ) {
				update_option( self::STATUS_OPTION, self::STATUS_CATEGORIES, false );
				self::redirect_to_step();
			}
		}
		update_option( self::STATUS_OPTION, self::STATUS_COMPLETE, false );

		wp_safe_redirect(
			add_query_arg(
				[
					'page'                => 'yoohw-support-portal',
					'yoohw_portal_setup'  => 'wizard_complete',
				],
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	private static function redirect_to_step( string $error = '' ): void {
		wp_safe_redirect( $error ? add_query_arg( 'setup_error', $error, self::url() ) : self::url() );
		exit;
	}

	public static function plugin_action_links( array $links ): array {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			return $links;
		}
		$show_setup = ! YoOhw_Support_Settings::dedicated_portal_mode_enabled()
			|| in_array( get_option( self::STATUS_OPTION, '' ), [ self::STATUS_PENDING, self::STATUS_DEFERRED, self::STATUS_CATEGORIES ], true )
			|| ( YoOhw_Support_Settings::uses_isolated_storage() && ! self::has_category() );
		$url   = $show_setup
			? self::url()
			: admin_url( 'options-general.php?page=yoohw-support-portal' );
		$label = $show_setup
			? __( 'Run setup', 'yoohw-support-portal' )
			: __( 'Settings', 'yoohw-support-portal' );

		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' );

		return $links;
	}

	public static function handle_defer(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to set up the support portal.', 'yoohw-support-portal' ) );
		}

		check_admin_referer( self::ACTION_DEFER );
		update_option( self::STATUS_OPTION, self::STATUS_DEFERRED, false );

		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

}
