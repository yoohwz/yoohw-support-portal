<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Administration for isolated support conversations. */
class YoOhw_Support_Admin_Topics {

	const PAGE_SLUG = 'yoohw-support-topics';
	const PER_PAGE  = 20;
	const REPLY_BULK_LIMIT = 100;

	private static function menu_icon(): string {
		// Filled outlines allow the legacy WordPress SVG painter to recolor the icon.
		$svg = <<<'SVG'
		<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="#a7aaad">
			<path d="M5.25 12V5.25A.75 .75 0 0 1 6 4.5h12a.75 .75 0 0 1 .75 .75V12h-1.5V6H6.75v6z M8.75 8h6.5v1.5h-6.5z"/>
			<path fill-rule="evenodd" d="
				M4 11.25h5.25a.75 .75 0 0 1 .681.436l.949 2.064h2.24l.949-2.064a.75 .75 0 0 1 .681-.436H20a.75 .75 0 0 1 .75 .75v5.25a2.5 2.5 0 0 1-2.5 2.5H5.75a2.5 2.5 0 0 1-2.5-2.5V12a.75 .75 0 0 1 .75-.75z
				M4.75 12.75h4.02l.949 2.064a.75 .75 0 0 0 .681.436h3.2a.75 .75 0 0 0 .681-.436l.949-2.064h4.02v4.5a1 1 0 0 1-1 1H5.75a1 1 0 0 1-1-1z"/>
		</svg>
		SVG;

		if ( function_exists( 'wp_is_valid_icon_name' )
			&& function_exists( 'wp_register_icon_collection' )
			&& function_exists( 'wp_register_icon' ) ) {
			$collection = 'yoohw-support-portal';
			$icon_name  = $collection . '/support-inbox';
			$label      = __( 'Support topics', 'yoohw-support-portal' );

			if ( wp_register_icon_collection( $collection, [ 'label' => $label, 'public' => false ] )
				&& wp_register_icon( $icon_name, [ 'label' => $label, 'content' => $svg ] ) ) {
				return $icon_name;
			}
		}

		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	public static function register_menu(): void {
		add_menu_page(
			__( 'Support topics', 'yoohw-support-portal' ),
			__( 'Support topics', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::VIEW_ALL_TOPICS,
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ],
			self::menu_icon(),
			26
		);
		add_action( 'load-' . get_plugin_page_hookname( self::PAGE_SLUG, '' ), [ __CLASS__, 'handle_form_submission' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_styles' ] );
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Support topics', 'yoohw-support-portal' ),
			__( 'All topics', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::VIEW_ALL_TOPICS,
			self::PAGE_SLUG
		);
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Support categories', 'yoohw-support-portal' ),
			__( 'Categories', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::MANAGE_CATEGORIES,
			YoOhw_Support_Categories::MENU
		);
		add_filter( 'parent_file', [ __CLASS__, 'category_parent_menu' ] );
		add_filter( 'submenu_file', [ __CLASS__, 'category_submenu' ] );
	}

	public static function category_parent_menu( $parent ) {
		return YoOhw_Support_Categories::TAXONOMY === ( get_current_screen()->taxonomy ?? '' ) ? self::PAGE_SLUG : $parent;
	}

	public static function category_submenu( $submenu ) {
		return YoOhw_Support_Categories::TAXONOMY === ( get_current_screen()->taxonomy ?? '' ) ? YoOhw_Support_Categories::MENU : $submenu;
	}

	public static function enqueue_styles( string $hook_suffix ): void {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		$stylesheet = 'assets/css/admin.css';
		wp_enqueue_style(
			'yoohw-support-portal-admin',
			YOOHW_SUPPORT_PORTAL_URL . $stylesheet,
			[],
			YoOhw_Support_Assets::version( YOOHW_SUPPORT_PORTAL_PATH . $stylesheet )
		);
	}

	public static function handle_form_submission(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ! current_user_can( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to view support topics on this screen.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The edit handler verifies its topic-specific nonce before writing.
		if ( isset( $_POST['yoohw_topic_edit'] ) ) {
			self::save_topic_edit();
			return;
		}

		$redirect = self::posted_list_args();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The reply handler verifies a nonce bound to the topic before writing.
		if ( isset( $_POST['yoohw_reply_action'] ) ) {
			self::handle_reply_submission();
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Search and paging redirect without changing state.
		if ( ! isset( $_POST['bulk_action'] ) && ! isset( $_POST['yoohw_row_action'] ) ) {
			wp_safe_redirect( self::page_url( $redirect ), 303 );
			exit;
		}

		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to manage support topics.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This value is the nonce being checked.
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'bulk-yoohw-support-topics' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The POST nonce and capabilities were verified above.
		if ( isset( $_POST['yoohw_row_action'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Action and ID are checked against strict allowlists in handle_row_action().
			$row_action = is_string( $_POST['yoohw_row_action'] ) ? wp_unslash( $_POST['yoohw_row_action'] ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated as a positive integer.
			$topic_id = self::positive_id( $_POST['return_topic'] ?? '' );
			[ $action, $count ] = self::handle_row_action( $row_action, $topic_id );
			if ( $topic_id ) {
				$redirect['topic_id'] = $topic_id;
			}
		} else {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared against an exact allowlist before use.
			$control = $_POST['bulk_action'];
			$field   = 'bottom' === $control ? 'action2' : 'action';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict allowlist below.
			$action = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- All IDs are validated in update_selected_topics().
			$selection = isset( $_POST['topic_ids'] ) ? wp_unslash( $_POST['topic_ids'] ) : [];
			if ( ! in_array( $control, [ 'top', 'bottom' ], true ) || ! in_array( $action, [ 'resolve', 'reopen', 'trash', 'restore' ], true ) ) {
				wp_die( esc_html__( 'Select a valid bulk action.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
			}
			$count = self::update_selected_topics( $action, $selection );
			if ( [] === $selection ) {
				$action = 'empty';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$redirect['yoohw_bulk_result'] = false === $count ? 'error' : $action;
		$redirect['yoohw_bulk_count']  = (int) $count;
		wp_safe_redirect( self::page_url( $redirect ), 303 );
		exit;
	}

	private static function save_topic_edit(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to manage support topics.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Action and topic ID are validated before verifying the bound nonce.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Strict allowlist below.
		$mode = $_POST['yoohw_topic_edit'] ?? '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated as a positive integer.
		$id = self::positive_id( $_POST['return_topic'] ?? '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! $id || ! in_array( $mode, [ 'full', 'quick' ], true ) ) {
			wp_die( esc_html__( 'Select a valid topic to edit.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This value is the nonce being checked.
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'yoohw_topic_edit_' . $mode . '_' . $id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		$topic = YoOhw_Support_Database::get_topic_by_id( $id );
		if ( ! $topic ) {
			wp_die( esc_html__( 'Support topic not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The bound edit nonce was verified above.
		$version = isset( $_POST['topic_edit_version'] ) && is_string( $_POST['topic_edit_version'] ) ? sanitize_text_field( wp_unslash( $_POST['topic_edit_version'] ) ) : '';
		$title   = isset( $_POST['topic_edit_title'] ) && is_string( $_POST['topic_edit_title'] ) ? sanitize_text_field( wp_unslash( $_POST['topic_edit_title'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Immediately validated as a nonnegative integer.
		$category_input = $_POST['topic_edit_category'] ?? '';
		$category_id = is_string( $category_input ) && '' !== $category_input
			? filter_var( $category_input, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] )
			: false;
		if ( ! hash_equals( self::topic_edit_version( $topic ), $version ) ) {
			wp_die( esc_html__( 'This topic changed while you were editing. Open it again to see the latest version.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}
		if ( '' === $title || false === $category_id || ! array_key_exists( $category_id, self::topic_edit_categories( $topic ) ) ) {
			wp_die( esc_html__( 'Enter a title and select an available category.', 'yoohw-support-portal' ), '', [ 'response' => 400, 'back_link' => true ] );
		}

		$content = null;
		if ( 'full' === $mode ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The shared composer sanitizes the raw editor markup.
			$input   = isset( $_POST['topic_edit_content'] ) && is_string( $_POST['topic_edit_content'] ) ? wp_unslash( $_POST['topic_edit_content'] ) : '';
			$content = YoOhw_Support_Composer::prepare( $input );
			if ( is_wp_error( $content ) ) {
				wp_die( esc_html( $content->get_error_message() ), '', [ 'response' => 400, 'back_link' => true ] );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $title !== $topic['title'] || $category_id !== $topic['category_id'] || ( null !== $content && $content !== $topic['content'] ) ) {
			$changed = YoOhw_Support_Database::edit_topic( $topic, $title, $category_id, $content );
			if ( false === $changed ) {
				wp_die( esc_html__( 'The topic could not be saved.', 'yoohw-support-portal' ), '', [ 'response' => 500, 'back_link' => true ] );
			}
			if ( 0 === $changed ) {
				wp_die( esc_html__( 'This topic changed while you were editing. Open it again to see the latest version.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
			}
		}

		wp_safe_redirect( self::page_url( [ 'topic_id' => $id, 'yoohw_bulk_result' => 'edited' ] ), 303 );
		exit;
	}

	private static function topic_edit_version( array $topic ): string {
		return hash( 'sha256', serialize( [ $topic['title'], $topic['category_id'], $topic['content'] ] ) );
	}

	private static function topic_edit_categories( array $topic ): array {
		$current_id = $topic['category_id'];
		$categories = [
			$current_id => implode( ' / ', YoOhw_Support_Controller::isolated_category_path( $current_id ) ),
		];
		$user_id           = get_current_user_id();
		$manage_categories = current_user_can( YoOhw_Support_Capabilities::MANAGE_CATEGORIES );
		foreach ( YoOhw_Support_Controller::topic_category_filter_options( false ) as $category ) {
			$id = (int) $category['term']->term_id;
			if ( YoOhw_Shortcode::topic_category_selectable( $id, $user_id, $manage_categories ) ) {
				$categories[ $id ] = $category['label'];
			}
		}
		return $categories;
	}

	private static function posted_list_args(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- List parameters only affect the redirect, never a write.
		$query = [];
		foreach ( [ 's', 'm', 'topic_category', 'topic_status', 'orderby', 'order' ] as $key ) {
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				$query[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
			}
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Both page inputs are validated as positive integers.
		$page = self::positive_id( $_POST['paged'] ?? '' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Both page inputs are validated as positive integers.
		$current = self::positive_id( $_POST['current_paged'] ?? '' );
		if ( $page && ( $page !== $current || ( ! isset( $_POST['filter_action'] ) && ! isset( $_POST['search_topics'] ) ) ) ) {
			$query['paged'] = $page;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return $query;
	}

	private static function positive_id( $value ): int {
		return is_string( $value ) ? (int) filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] ) : 0;
	}

	private static function update_selected_topics( string $action, $selection ) {
		$ids = [];
		if ( ! is_array( $selection ) || count( $selection ) > self::PER_PAGE ) {
			wp_die( esc_html__( 'The topic selection is invalid.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		}
		foreach ( $selection as $value ) {
			$id = self::positive_id( $value );
			if ( ! $id ) {
				wp_die( esc_html__( 'The topic selection is invalid.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
			}
			$ids[] = $id;
		}
		if ( ! $ids ) {
			return 0;
		}

		$ids = array_unique( $ids );
		if ( 'trash' === $action || 'restore' === $action ) {
			return YoOhw_Support_Database::update_topics_trash( $ids, 'trash' === $action );
		}
		return YoOhw_Support_Database::update_topics_status( $ids, 'resolve' === $action ? 'resolved' : 'open' );
	}

	private static function handle_row_action( string $request, int $topic_id ): array {
		[ $action, $value ] = array_pad( explode( ':', $request, 2 ), 2, '' );
		$id                 = self::positive_id( $value );
		if ( ! $id || ! in_array( $action, [ 'trash', 'restore', 'trash_reply', 'restore_reply' ], true ) ) {
			wp_die( esc_html__( 'Select a valid Trash action.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		}
		if ( 'trash_reply' === $action || 'restore_reply' === $action ) {
			if ( ! $topic_id ) {
				wp_die( esc_html__( 'The reply must belong to a topic.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
			}
			return [ $action, YoOhw_Support_Database::update_reply_trash( $topic_id, $id, 'trash_reply' === $action ) ];
		}

		return [ $action, YoOhw_Support_Database::update_topics_trash( [ $id ], 'trash' === $action ) ];
	}

	private static function reply_actions(): array {
		return [
			'approve'   => __( 'Approve', 'yoohw-support-portal' ),
			'unapprove' => __( 'Unapprove', 'yoohw-support-portal' ),
			'spam'      => __( 'Spam', 'yoohw-support-portal' ),
			'unspam'    => __( 'Not spam', 'yoohw-support-portal' ),
			'trash'     => __( 'Move to Trash', 'yoohw-support-portal' ),
			'restore'   => __( 'Restore', 'yoohw-support-portal' ),
		];
	}

	private static function handle_reply_submission(): void {
		if ( ! current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to manage support topics.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict action allowlist and validated IDs are used to verify the bound nonce.
		$request  = isset( $_POST['yoohw_reply_action'] ) && is_string( $_POST['yoohw_reply_action'] ) ? wp_unslash( $_POST['yoohw_reply_action'] ) : '';
		$topic_id = self::positive_id( $_POST['return_topic'] ?? '' );
		$nonce    = isset( $_POST['yoohw_reply_nonce'] ) && is_string( $_POST['yoohw_reply_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['yoohw_reply_nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		[ $action, $value ] = array_pad( explode( ':', $request, 2 ), 2, '' );
		$reply_id = self::positive_id( $value );
		$actions  = self::reply_actions();
		$is_form  = in_array( $action, [ 'create', 'edit' ], true );

		if ( ! $topic_id || ( ! $is_form && 'bulk' !== $action && ! isset( $actions[ $action ] ) )
			|| ( in_array( $action, [ 'bulk', 'create' ], true ) ? '' !== $value : ! $reply_id ) ) {
			wp_die( esc_html__( 'Select a valid reply action.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
		}

		$nonce_action = $is_form ? "yoohw_reply_{$topic_id}_{$reply_id}" : "yoohw_moderate_{$topic_id}";
		if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
			wp_die( esc_html__( 'Security check failed.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		$topic = YoOhw_Support_Database::get_topic_by_id( $topic_id );
		if ( ! $topic ) {
			wp_die( esc_html__( 'Support topic not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
		}

		if ( $is_form ) {
			$result = self::save_reply( $topic, $reply_id );
			wp_safe_redirect( self::page_url( [ 'topic_id' => $topic_id, 'yoohw_bulk_result' => $reply_id ? 'reply_edited' : 'reply_created' ] ) . '#support-reply-' . $result, 303 );
			exit;
		}

		$ids = [ $reply_id ];
		if ( 'bulk' === $action ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- Topic nonce verified above; the action and each selected ID are validated below.
			$action    = $_POST['yoohw_reply_bulk'] ?? '';
			$selection = $_POST['reply_ids'] ?? [];
			// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
			if ( ! is_string( $action ) || ! isset( $actions[ $action ] ) || ! is_array( $selection ) || ! $selection || count( $selection ) > self::REPLY_BULK_LIMIT ) {
				wp_die( esc_html__( 'Select a bulk action and between 1 and 100 replies.', 'yoohw-support-portal' ), '', [ 'response' => 400, 'back_link' => true ] );
			}
			$ids = array_map( [ __CLASS__, 'positive_id' ], $selection );
			if ( in_array( 0, $ids, true ) ) {
				wp_die( esc_html__( 'The reply selection is invalid.', 'yoohw-support-portal' ), '', [ 'response' => 400 ] );
			}
		}

		$ids = array_unique( $ids );
		$count = in_array( $action, [ 'trash', 'restore' ], true )
			? YoOhw_Support_Database::update_replies_trash( $topic_id, $ids, 'trash' === $action )
			: YoOhw_Support_Database::moderate_replies( $topic_id, $ids, $action );
		wp_safe_redirect(
			self::page_url( [ 'topic_id' => $topic_id, 'yoohw_bulk_result' => false === $count ? 'error' : 'replies_updated', 'yoohw_bulk_count' => (int) $count ] ) . '#yoohw-topic-replies-heading',
			303
		);
		exit;
	}

	private static function save_reply( array $topic, int $reply_id ): int {
		$reply = $reply_id ? YoOhw_Support_Database::get_reply_for_edit( $topic['id'], $reply_id ) : null;
		if ( $reply_id && ! $reply ) {
			wp_die( esc_html__( 'Support reply not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
		}
		if ( ! $reply_id && 'open' !== $topic['status'] ) {
			wp_die( esc_html__( 'This topic is closed to new replies.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bound nonce verified by caller. The composer sanitizes raw markup.
		$raw = isset( $_POST['yoohw_reply_content'] ) && is_string( $_POST['yoohw_reply_content'] ) ? wp_unslash( $_POST['yoohw_reply_content'] ) : '';
		$version = isset( $_POST['yoohw_reply_version'] ) && is_string( $_POST['yoohw_reply_version'] ) ? sanitize_text_field( wp_unslash( $_POST['yoohw_reply_version'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$content = YoOhw_Support_Composer::prepare( $raw );
		if ( is_wp_error( $content ) ) {
			wp_die( esc_html( $content->get_error_message() ), '', [ 'response' => 400, 'back_link' => true ] );
		}
		$content = wp_kses_post( $content );

		if ( ! $reply ) {
			$created = YoOhw_Isolated_Attachments::submit( 'reply', [ 'topic_id' => $topic['id'], 'author_id' => get_current_user_id(), 'content' => $content ] );
			if ( is_wp_error( $created ) ) {
				YoOhw_Isolated_Attachments::submission_error( $created, 409 );
			}
			return $created;
		}

		if ( ! hash_equals( hash( 'sha256', $reply['content'] ), $version ) ) {
			wp_die( esc_html__( 'This reply changed while you were editing. Open it again to see the latest version.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}
		if ( $reply['content'] !== $content && 1 !== YoOhw_Support_Database::edit_reply( $reply, $content ) ) {
			wp_die( esc_html__( 'The reply could not be saved. It may have changed while you were editing.', 'yoohw-support-portal' ), '', [ 'response' => 409, 'back_link' => true ] );
		}
		return $reply_id;
	}

	public static function render_page(): void {
		if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ! current_user_can( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to view support topics on this screen.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Render a confirmation page; deletion requires a separate nonce-protected POST.
		if ( isset( $_GET['confirm_purge'] ) ) {
			YoOhw_Isolated_Data_Tools::confirm();
			return;
		}

		$can_manage = current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view routing.
		if ( ! $can_manage && 'trash' === ( $_GET['topic_status'] ?? '' ) ) {
			wp_die( esc_html__( 'You are not allowed to view the Trash.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation with capability checked above.
		if ( isset( $_GET['topic_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Validated as a positive integer, with no state change.
			$topic_id = filter_var( $_GET['topic_id'], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
			$topic    = $topic_id ? YoOhw_Support_Database::get_topic_by_id( $topic_id, $can_manage ) : null;

			if ( ! $topic ) {
				wp_die( esc_html__( 'Support topic not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
			}

			if ( ! empty( $topic['purge_pending'] ) ) {
				?>
				<div class="wrap">
					<h1><?php esc_html_e( 'Topic deletion pending', 'yoohw-support-portal' ); ?></h1>
					<p><?php esc_html_e( 'The permanent deletion can be retried from Trash.', 'yoohw-support-portal' ); ?></p>
					<a class="button" href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'topic', $topic['id'] ) ); ?>"><?php esc_html_e( 'Retry cleanup', 'yoohw-support-portal' ); ?></a>
					<a class="button" href="<?php echo esc_url( self::page_url( [ 'topic_status' => 'trash' ] ) ); ?>"><?php esc_html_e( 'Back to Trash', 'yoohw-support-portal' ); ?></a>
				</div>
				<?php
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Read-only display mode with an exact allowlist.
			$edit = $_GET['topic_edit'] ?? '';
			if ( in_array( $edit, [ 'full', 'quick' ], true ) ) {
				if ( ! $can_manage || ! empty( $topic['trashed_at'] ) ) {
					wp_die( esc_html__( 'You are not allowed to edit this support topic.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
				}
				self::render_topic_edit( $topic, $edit );
				return;
			}

			self::render_topic( $topic, $can_manage );
			return;
		}

		self::render_list();
	}

	public static function page_url( array $args = [] ): string {
		return add_query_arg( [ 'page' => self::PAGE_SLUG ] + $args, admin_url( 'admin.php' ) );
	}

	private static function render_list(): void {
		require_once __DIR__ . '/class-yoohw-support-topics-list-table.php';
		$table = new YoOhw_Support_Topics_List_Table( self::page_url() );
		$table->prepare_items();
		$can_export = YoOhw_Isolated_Data_Tools::can_export();
		?>
		<div class="wrap">
			<div class="yoohw-support-topics-header">
				<h1><?php esc_html_e( 'Support topics', 'yoohw-support-portal' ); ?></h1>
				<?php if ( $can_export ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( YoOhw_Isolated_Data_Tools::EXPORT_ACTION ); ?>">
						<?php wp_nonce_field( YoOhw_Isolated_Data_Tools::EXPORT_ACTION ); ?>
						<button class="button" type="submit" aria-describedby="yoohw-topics-export-description"><?php esc_html_e( 'Export topics and replies (JSON)', 'yoohw-support-portal' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end">
			<?php if ( $can_export ) : ?>
				<p class="description" id="yoohw-topics-export-description"><?php esc_html_e( 'Includes messages, moderation and Trash across all isolated conversations. Keep the downloaded file private.', 'yoohw-support-portal' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php self::render_bulk_notice(); ?>
				<?php $table->views(); ?>
				<?php $table->render_search(); ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	private static function render_bulk_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only feedback after the POST redirect.
		$result = isset( $_GET['yoohw_bulk_result'] ) && is_string( $_GET['yoohw_bulk_result'] ) ? sanitize_key( wp_unslash( $_GET['yoohw_bulk_result'] ) ) : '';
		$count  = isset( $_GET['yoohw_bulk_count'] ) && is_string( $_GET['yoohw_bulk_count'] ) ? absint( $_GET['yoohw_bulk_count'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$class = 'notice-success';
		switch ( $result ) {
			case 'resolve':
			case 'reopen':
				if ( ! $count ) {
					$message = __( 'No topics needed a status change.', 'yoohw-support-portal' );
				} elseif ( 'resolve' === $result ) {
					/* translators: %s: Number of resolved topics. */
					$message = sprintf( _n( '%s topic marked as resolved.', '%s topics marked as resolved.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) );
				} else {
					/* translators: %s: Number of reopened topics. */
					$message = sprintf( _n( '%s topic reopened.', '%s topics reopened.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) );
				}
				break;
			case 'trash':
				/* translators: %s: Number of trashed topics. */
				$message = $count ? sprintf( _n( '%s topic moved to Trash.', '%s topics moved to Trash.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) )
					: __( 'No topics were moved to Trash.', 'yoohw-support-portal' );
				break;
			case 'purged':
				/* translators: %s: Number of records permanently deleted. */
				$message = $count ? sprintf( _n( '%s item permanently deleted.', '%s items permanently deleted.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) ) : __( 'No matching Trash items were deleted.', 'yoohw-support-portal' );
				break;
			case 'purge_incomplete':
				$class = 'notice-warning';
				/* translators: %s: Number of records permanently deleted. */
				$message = sprintf( __( 'Permanently deleted %s items. Some items could not be completed. Review Trash and retry cleanup.', 'yoohw-support-portal' ), number_format_i18n( $count ) );
				break;
			case 'restore':
				/* translators: %s: Number of restored topics. */
				$message = $count ? sprintf( _n( '%s topic restored.', '%s topics restored.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) )
					: __( 'No topics were restored.', 'yoohw-support-portal' );
				break;
			case 'trash_reply':
				$message = $count ? __( 'Reply moved to Trash.', 'yoohw-support-portal' ) : __( 'No reply was moved to Trash.', 'yoohw-support-portal' );
				break;
			case 'restore_reply':
				$message = $count ? __( 'Reply restored.', 'yoohw-support-portal' ) : __( 'No reply was restored.', 'yoohw-support-portal' );
				break;
			case 'edited':
				$message = __( 'Topic saved.', 'yoohw-support-portal' );
				break;
			case 'empty':
				$class   = 'notice-warning';
				$message = __( 'Select at least one topic.', 'yoohw-support-portal' );
				break;
			case 'error':
				$class   = 'notice-error';
				$message = __( 'The selected items could not be updated.', 'yoohw-support-portal' );
				break;
			case 'reply_created':
				$message = __( 'Reply added.', 'yoohw-support-portal' );
				break;
			case 'reply_edited':
				$message = __( 'Reply saved.', 'yoohw-support-portal' );
				break;
			case 'replies_updated':
				/* translators: %s: Number of updated replies. */
				$message = $count ? sprintf( _n( '%s reply updated.', '%s replies updated.', $count, 'yoohw-support-portal' ), number_format_i18n( $count ) )
					: __( 'No replies were changed.', 'yoohw-support-portal' );
				break;
			default:
				return;
		}

		printf( '<div class="notice inline %1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
	}

	private static function render_topic( array $topic, bool $can_manage ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Read-only route with capability and reply-parent checks below.
		$reply_editor = $_GET['reply_editor'] ?? '';
		if ( '' !== $reply_editor ) {
			if ( ! $can_manage || ! empty( $topic['trashed_at'] ) ) {
				wp_die( esc_html__( 'You are not allowed to manage replies for this topic.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
			}
			$reply_id = self::positive_id( $reply_editor );
			$reply    = $reply_id ? YoOhw_Support_Database::get_reply_for_edit( $topic['id'], $reply_id ) : null;
			if ( 'new' === $reply_editor && 'open' !== $topic['status'] ) {
				wp_die( esc_html__( 'This topic is closed to new replies.', 'yoohw-support-portal' ), '', [ 'response' => 409 ] );
			}
			if ( 'new' !== $reply_editor && ! $reply ) {
				wp_die( esc_html__( 'Support reply not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
			}
			self::render_reply_editor( $topic, $reply );
			return;
		}

		$trashed  = ! empty( $topic['trashed_at'] );
		$replies  = YoOhw_Support_Database::get_replies( $topic['id'], $can_manage );
		$category = implode( ' / ', YoOhw_Support_Controller::isolated_category_path( $topic['category_id'] ) );
		?>
		<div class="wrap yoohw-topic-detail">
			<p><a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Back to support topics', 'yoohw-support-portal' ); ?></a></p>
			<?php if ( $can_manage ) : ?>
				<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
					<?php wp_nonce_field( 'bulk-yoohw-support-topics' ); ?>
					<?php wp_nonce_field( 'yoohw_moderate_' . $topic['id'], 'yoohw_reply_nonce', false ); ?>
					<input type="hidden" name="return_topic" value="<?php echo esc_attr( $topic['id'] ); ?>">
			<?php endif; ?>
			<header class="yoohw-topic-detail-header">
				<div class="yoohw-topic-detail-title">
					<h1><?php echo esc_html( $topic['title'] ); ?></h1>
					<?php echo self::status_badge( $trashed ? 'trash' : $topic['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Badge markup is escaped. ?>
				</div>
				<div class="yoohw-topic-detail-actions">
					<?php if ( ! $trashed ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( YoOhw_Support_Router::topic_url_by_key( $topic['public_key'] ) ); ?>"><?php esc_html_e( 'Open on portal', 'yoohw-support-portal' ); ?></a>
						<?php if ( $can_manage ) : ?>
							<a class="button" href="<?php echo esc_url( self::page_url( [ 'topic_id' => $topic['id'], 'topic_edit' => 'full' ] ) ); ?>"><?php esc_html_e( 'Edit topic', 'yoohw-support-portal' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( $can_manage ) : ?>
						<?php echo self::trash_action_button( $topic['id'], $trashed, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Button output is escaped. ?>
						<?php if ( $trashed ) : ?>
							<a class="button-link-delete" href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'topic', $topic['id'] ) ); ?>"><?php esc_html_e( 'Delete Permanently', 'yoohw-support-portal' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</header>
			<hr class="wp-header-end">
			<?php self::render_bulk_notice(); ?>
			<?php if ( $trashed ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This topic is in Trash.', 'yoohw-support-portal' ); ?></p></div>
			<?php endif; ?>
			<section class="yoohw-topic-panel" aria-labelledby="yoohw-topic-details-heading">
				<h2 id="yoohw-topic-details-heading"><?php esc_html_e( 'Topic details', 'yoohw-support-portal' ); ?></h2>
				<dl class="yoohw-topic-details-grid">
					<div>
						<dt><?php esc_html_e( 'Sender', 'yoohw-support-portal' ); ?></dt>
						<dd><?php echo esc_html( self::sender_name( $topic['author_id'] ) ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Category', 'yoohw-support-portal' ); ?></dt>
						<dd><?php echo esc_html( $category ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Created', 'yoohw-support-portal' ); ?></dt>
						<dd><?php YoOhw_Support_Date_Time::output( $topic['created_at'], true ); ?></dd>
					</div>
				</dl>
			</section>
			<article class="yoohw-topic-panel" aria-labelledby="yoohw-topic-original-heading">
				<h2 id="yoohw-topic-original-heading"><?php esc_html_e( 'Original message', 'yoohw-support-portal' ); ?></h2>
				<?php self::render_message( $topic ); ?>
				<?php if ( ! $trashed ) { YoOhw_Isolated_Attachments::output( $topic['id'], 0, $topic['private_files'] ); } ?>
			</article>
			<section class="yoohw-topic-replies" aria-labelledby="yoohw-topic-replies-heading">
				<div class="yoohw-topic-detail-header">
					<h2 id="yoohw-topic-replies-heading"><?php esc_html_e( 'Replies', 'yoohw-support-portal' ); ?> <span class="yoohw-topic-reply-count">(<?php echo esc_html( number_format_i18n( count( $replies ) ) ); ?>)</span></h2>
					<?php if ( $can_manage && ! $trashed && array_filter( array_column( $replies, 'trashed_at' ) ) ) : ?>
						<a class="button" href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'replies', $topic['id'] ) ); ?>"><?php esc_html_e( 'Empty Trash', 'yoohw-support-portal' ); ?></a>
					<?php endif; ?>
					<?php if ( $can_manage && ! $trashed && 'open' === $topic['status'] ) : ?>
						<a class="button" href="<?php echo esc_url( self::page_url( [ 'topic_id' => $topic['id'], 'reply_editor' => 'new' ] ) ); ?>"><?php esc_html_e( 'Reply in wp-admin', 'yoohw-support-portal' ); ?></a>
					<?php endif; ?>
				</div>
				<?php if ( ! $replies ) : ?>
					<p><?php esc_html_e( 'No replies yet.', 'yoohw-support-portal' ); ?></p>
				<?php else : ?>
					<?php if ( $can_manage && ! $trashed ) : ?>
						<div class="yoohw-topic-detail-actions yoohw-reply-bulk">
							<label class="screen-reader-text" for="yoohw-reply-bulk"><?php esc_html_e( 'Reply bulk actions', 'yoohw-support-portal' ); ?></label>
							<select id="yoohw-reply-bulk" name="yoohw_reply_bulk">
								<option value=""><?php esc_html_e( 'Bulk actions', 'yoohw-support-portal' ); ?></option>
								<?php foreach ( self::reply_actions() as $action => $label ) : ?>
									<option value="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="submit" class="button" name="yoohw_reply_action" value="bulk"><?php esc_html_e( 'Apply to replies', 'yoohw-support-portal' ); ?></button>
						</div>
					<?php endif; ?>
					<ol class="yoohw-topic-timeline" role="list">
						<?php foreach ( $replies as $reply ) : ?>
							<?php if ( ! empty( $reply['purge_pending'] ) ) : ?>
								<li class="yoohw-topic-panel">
									<?php esc_html_e( 'Reply deletion pending.', 'yoohw-support-portal' ); ?>
									<?php if ( $can_manage && ! $trashed ) : ?>
										<a href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'reply', $topic['id'], $reply['id'] ) ); ?>"><?php esc_html_e( 'Retry cleanup', 'yoohw-support-portal' ); ?></a>
									<?php endif; ?>
								</li>
								<?php continue; ?>
							<?php endif; ?>
							<?php $reply_trashed = ! empty( $reply['trashed_at'] ); ?>
							<li id="support-reply-<?php echo esc_attr( $reply['id'] ); ?>">
								<article class="yoohw-topic-panel">
									<header class="yoohw-topic-reply-header">
										<?php if ( $can_manage && ! $trashed ) : ?>
											<input type="checkbox" name="reply_ids[]" value="<?php echo esc_attr( $reply['id'] ); ?>" aria-label="<?php /* translators: %s: Reply ID. */ echo esc_attr( sprintf( __( 'Select reply %s', 'yoohw-support-portal' ), $reply['id'] ) ); ?>">
										<?php endif; ?>
										<strong><?php echo esc_html( self::sender_name( $reply['author_id'] ) ); ?></strong>
										<?php YoOhw_Support_Date_Time::output( $reply['created_at'], true ); ?>
										<?php if ( $can_manage ) : ?>
											<?php echo self::status_badge( $reply_trashed ? 'trash' : $reply['moderation_status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Badge markup is escaped. ?>
										<?php endif; ?>
									</header>
									<?php self::render_message( $reply ); ?>
									<?php if ( ! $trashed && ! $reply_trashed && 'approved' === $reply['moderation_status'] ) { YoOhw_Isolated_Attachments::output( $topic['id'], $reply['id'], $reply['private_files'] ); } ?>
									<?php if ( $can_manage && ! $trashed ) : ?>
										<?php self::render_reply_actions( $topic['id'], $reply, $reply_trashed ); ?>
									<?php endif; ?>
								</article>
							</li>
						<?php endforeach; ?>
					</ol>
				<?php endif; ?>
			</section>
			<?php if ( $can_manage ) : ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_topic_edit( array $topic, string $mode ): void {
		$detail_url = self::page_url( [ 'topic_id' => $topic['id'] ] );
		?>
		<div class="wrap yoohw-topic-detail">
			<h1><?php echo esc_html( 'quick' === $mode ? __( 'Quick Edit', 'yoohw-support-portal' ) : __( 'Edit topic', 'yoohw-support-portal' ) ); ?></h1>
			<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php wp_nonce_field( 'yoohw_topic_edit_' . $mode . '_' . $topic['id'] ); ?>
				<input type="hidden" name="yoohw_topic_edit" value="<?php echo esc_attr( $mode ); ?>">
				<input type="hidden" name="return_topic" value="<?php echo esc_attr( $topic['id'] ); ?>">
				<input type="hidden" name="topic_edit_version" value="<?php echo esc_attr( self::topic_edit_version( $topic ) ); ?>">
				<div class="yoohw-topic-panel">
					<p>
						<label for="topic_edit_title"><strong><?php esc_html_e( 'Title', 'yoohw-support-portal' ); ?></strong></label><br>
						<input type="text" class="widefat" id="topic_edit_title" name="topic_edit_title" value="<?php echo esc_attr( $topic['title'] ); ?>" required>
					</p>
					<p>
						<label for="topic_edit_category"><strong><?php esc_html_e( 'Category', 'yoohw-support-portal' ); ?></strong></label><br>
						<select id="topic_edit_category" name="topic_edit_category">
							<?php foreach ( self::topic_edit_categories( $topic ) as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $topic['category_id'], $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<?php if ( 'full' === $mode ) : ?>
						<p><label for="topic_edit_content"><strong><?php esc_html_e( 'Original message', 'yoohw-support-portal' ); ?></strong></label></p>
						<?php wp_editor( $topic['content'], 'topic_edit_content', YoOhw_Support_Composer::editor_settings( 'topic_edit_content' ) ); ?>
					<?php endif; ?>
				</div>
				<p class="submit">
					<button class="button button-primary" type="submit"><?php esc_html_e( 'Save changes', 'yoohw-support-portal' ); ?></button>
					<a class="button" href="<?php echo esc_url( $detail_url ); ?>"><?php esc_html_e( 'Cancel', 'yoohw-support-portal' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	public static function status_badge( string $status ): string {
		$labels = [
			'open'     => __( 'Open', 'yoohw-support-portal' ),
			'resolved' => __( 'Resolved', 'yoohw-support-portal' ),
			'trash'    => __( 'Trash', 'yoohw-support-portal' ),
			'deleting' => __( 'Deletion pending', 'yoohw-support-portal' ),
			'approved' => __( 'Approved', 'yoohw-support-portal' ),
			'pending'  => __( 'Pending', 'yoohw-support-portal' ),
			'spam'     => __( 'Spam', 'yoohw-support-portal' ),
		];
		return sprintf(
			'<span class="yoohw-topic-status %1$s">%2$s</span>',
			esc_attr( isset( $labels[ $status ] ) ? 'is-' . $status : '' ),
			esc_html( $labels[ $status ] ?? $status )
		);
	}

	public static function trash_action_button( int $id, bool $trashed, bool $reply ): string {
		$action = $trashed ? 'restore' : 'trash';
		if ( $reply ) {
			$action .= '_reply';
		}
		$label = $trashed ? __( 'Restore', 'yoohw-support-portal' ) : ( $reply ? __( 'Trash', 'yoohw-support-portal' ) : __( 'Move to Trash', 'yoohw-support-portal' ) );
		$class = $trashed ? 'button-link' : 'button-link button-link-delete';
		return sprintf(
			'<button type="submit" name="yoohw_row_action" value="%1$s" class="%2$s" formmethod="post" formaction="%3$s">%4$s</button>',
			esc_attr( $action . ':' . $id ),
			esc_attr( $class ),
			esc_url( self::page_url() ),
			esc_html( $label )
		);
	}

	private static function sender_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : __( 'Unknown user', 'yoohw-support-portal' );
	}

	private static function render_reply_actions( int $topic_id, array $reply, bool $trashed ): void {
		$status = $reply['moderation_status'];
		$labels = self::reply_actions();
		?>
		<div class="yoohw-topic-detail-actions yoohw-reply-actions">
			<?php if ( ! $trashed ) : ?>
				<a href="<?php echo esc_url( self::page_url( [ 'topic_id' => $topic_id, 'reply_editor' => $reply['id'] ] ) ); ?>"><?php esc_html_e( 'Edit reply', 'yoohw-support-portal' ); ?></a>
				<?php foreach ( [ 'approved' === $status ? 'unapprove' : 'approve', 'spam' === $status ? 'unspam' : 'spam' ] as $action ) : ?>
					<button type="submit" class="button-link" name="yoohw_reply_action" value="<?php echo esc_attr( $action . ':' . $reply['id'] ); ?>"><?php echo esc_html( $labels[ $action ] ); ?></button>
				<?php endforeach; ?>
			<?php endif; ?>
			<?php echo self::trash_action_button( $reply['id'], $trashed, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Button output is escaped. ?>
			<?php if ( $trashed ) : ?>
				<a class="button-link-delete" href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'reply', $topic_id, $reply['id'] ) ); ?>"><?php esc_html_e( 'Delete Permanently', 'yoohw-support-portal' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_reply_editor( array $topic, ?array $reply ): void {
		$reply_id = $reply['id'] ?? 0;
		$return   = self::page_url( [ 'topic_id' => $topic['id'] ] );
		?>
		<div class="wrap yoohw-topic-detail">
			<h1><?php echo esc_html( $reply ? __( 'Edit reply', 'yoohw-support-portal' ) : __( 'Reply in wp-admin', 'yoohw-support-portal' ) ); ?></h1>
			<p><a href="<?php echo esc_url( $return ); ?>"><?php echo esc_html( $topic['title'] ); ?></a></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::page_url() ); ?>">
				<?php wp_nonce_field( "yoohw_reply_{$topic['id']}_{$reply_id}", 'yoohw_reply_nonce' ); ?>
				<input type="hidden" name="return_topic" value="<?php echo esc_attr( $topic['id'] ); ?>">
				<?php if ( $reply ) : ?>
					<input type="hidden" name="yoohw_reply_version" value="<?php echo esc_attr( hash( 'sha256', $reply['content'] ) ); ?>">
				<?php endif; ?>
				<div class="yoohw-topic-panel">
					<p><label for="yoohw_reply_content"><strong><?php esc_html_e( 'Message', 'yoohw-support-portal' ); ?></strong></label></p>
					<?php wp_editor( $reply['content'] ?? '', 'yoohw_reply_content', YoOhw_Support_Composer::editor_settings( 'yoohw_reply_content' ) ); ?>
				</div>
				<?php if ( ! $reply && YoOhw_Support_Settings::uploads_enabled( 'reply' ) ) : ?>
					<p>
						<label for="yoohw_admin_reply_files"><strong><?php esc_html_e( 'Attachments', 'yoohw-support-portal' ); ?></strong></label><br>
						<input type="file" id="yoohw_admin_reply_files" name="yoohw_attachments[]" multiple accept="<?php echo esc_attr( YoOhw_Support_Settings::attachment_accept() ); ?>">
						<span class="description"><?php
							/* translators: 1: Maximum attachment count, 2: Maximum size per attachment. */
							printf( esc_html__( 'Up to %1$d files, %2$s each', 'yoohw-support-portal' ), absint( YoOhw_Support_Settings::attachment_max_count() ), esc_html( size_format( YoOhw_Support_Settings::attachment_max_bytes() ) ) );
						?></span>
					</p>
				<?php endif; ?>
				<p class="submit">
					<button type="submit" class="button button-primary" name="yoohw_reply_action" value="<?php echo esc_attr( $reply ? 'edit:' . $reply_id : 'create' ); ?>"><?php echo esc_html( $reply ? __( 'Save changes', 'yoohw-support-portal' ) : __( 'Submit reply', 'yoohw-support-portal' ) ); ?></button>
					<a class="button" href="<?php echo esc_url( $return ); ?>"><?php esc_html_e( 'Cancel', 'yoohw-support-portal' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	private static function render_message( array $message ): void {
		// Preserve formatting without loading embedded resources or executing shortcodes in wp-admin.
		$allowed_html = [
			'a'          => [ 'href' => true ],
			'blockquote' => [],
			'br'         => [],
			'code'       => [],
			'em'         => [],
			'li'         => [],
			'ol'         => [],
			'p'          => [],
			'pre'        => [],
			'strong'     => [],
			'ul'         => [],
		];
		?>
		<div class="yoohw-topic-message"><?php echo wp_kses( wpautop( $message['content'] ), $allowed_html ); ?></div>
		<?php
	}
}
