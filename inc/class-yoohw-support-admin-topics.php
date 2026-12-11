<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Read-only administration for isolated support conversations. */
class YoOhw_Support_Admin_Topics {

	const PAGE_SLUG = 'yoohw-support-topics';
	const PER_PAGE  = 20;

	public static function register_menu(): void {
		add_menu_page(
			__( 'Support Topics', 'yoohw-support-portal' ),
			__( 'Support Topics', 'yoohw-support-portal' ),
			YoOhw_Support_Capabilities::VIEW_ALL_TOPICS,
			self::PAGE_SLUG,
			[ __CLASS__, 'render_page' ],
			'dashicons-sos'
		);
	}

	public static function render_page(): void {
		if ( ! YoOhw_Support_Settings::uses_isolated_storage() || ! current_user_can( YoOhw_Support_Capabilities::VIEW_ALL_TOPICS ) ) {
			wp_die( esc_html__( 'You are not allowed to view support topics on this screen.', 'yoohw-support-portal' ), '', [ 'response' => 403 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation with capability checked above.
		if ( isset( $_GET['topic_id'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Validated as a positive integer, with no state change.
			$topic_id = filter_var( $_GET['topic_id'], FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
			$topic    = $topic_id ? YoOhw_Support_Database::get_topic_by_id( $topic_id ) : null;

			if ( ! $topic ) {
				wp_die( esc_html__( 'Support topic not found.', 'yoohw-support-portal' ), '', [ 'response' => 404 ] );
			}

			self::render_topic( $topic );
			return;
		}

		self::render_list();
	}

	private static function page_url( array $args = [] ): string {
		return add_query_arg( [ 'page' => self::PAGE_SLUG ] + $args, admin_url( 'admin.php' ) );
	}

	private static function render_list(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filtering and pagination.
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status   = isset( $_GET['topic_status'] ) && is_string( $_GET['topic_status'] ) ? sanitize_key( wp_unslash( $_GET['topic_status'] ) ) : '';
		$category = isset( $_GET['topic_category'] ) && is_string( $_GET['topic_category'] ) ? absint( $_GET['topic_category'] ) : 0;
		$page     = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$statuses   = [
			'open'     => __( 'Open', 'yoohw-support-portal' ),
			'resolved' => __( 'Resolved', 'yoohw-support-portal' ),
		];
		$status     = isset( $statuses[ $status ] ) ? $status : '';
		$page       = max( 1, min( $page, intdiv( PHP_INT_MAX, self::PER_PAGE ) ) );
		$categories = [];
		foreach ( YoOhw_Support_Controller::topic_category_filter_options() as $option ) {
			$categories[ $option['term']->term_id ] = $option['label'];
		}
		$category = isset( $categories[ $category ] ) ? $category : 0;
		$result   = YoOhw_Support_Database::query_topics(
			[
				'search'      => $search,
				'status'      => $status,
				'category_id' => $category,
				'page'        => $page,
				'per_page'    => self::PER_PAGE,
			]
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Support Topics', 'yoohw-support-portal' ); ?></h1>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<div class="tablenav top">
					<div class="alignleft actions">
						<label class="screen-reader-text" for="yoohw-admin-topic-search"><?php esc_html_e( 'Search topics', 'yoohw-support-portal' ); ?></label>
						<input type="search" name="s" id="yoohw-admin-topic-search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search topics', 'yoohw-support-portal' ); ?>">
						<label class="screen-reader-text" for="yoohw-admin-topic-status"><?php esc_html_e( 'Filter by status', 'yoohw-support-portal' ); ?></label>
						<select name="topic_status" id="yoohw-admin-topic-status">
							<option value=""><?php esc_html_e( 'All statuses', 'yoohw-support-portal' ); ?></option>
							<?php foreach ( $statuses as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<label class="screen-reader-text" for="yoohw-admin-topic-category"><?php esc_html_e( 'Filter by category', 'yoohw-support-portal' ); ?></label>
						<select name="topic_category" id="yoohw-admin-topic-category">
							<option value="0"><?php esc_html_e( 'All categories', 'yoohw-support-portal' ); ?></option>
							<?php foreach ( $categories as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $category, $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<button class="button" type="submit"><?php esc_html_e( 'Filter', 'yoohw-support-portal' ); ?></button>
					</div>
				</div>
			</form>
			<table class="widefat fixed striped">
				<thead><tr>
					<th scope="col" class="column-primary"><?php esc_html_e( 'Title', 'yoohw-support-portal' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sender', 'yoohw-support-portal' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Category', 'yoohw-support-portal' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'yoohw-support-portal' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'yoohw-support-portal' ); ?></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $result['items'] as $topic ) : ?>
						<tr>
							<th scope="row" class="column-primary"><a class="row-title" href="<?php echo esc_url( self::page_url( [ 'topic_id' => $topic['id'] ] ) ); ?>"><?php echo esc_html( $topic['title'] ); ?></a></th>
							<td><?php echo esc_html( self::sender_name( $topic['author_id'] ) ); ?></td>
							<td><?php echo esc_html( implode( ' / ', YoOhw_Support_Controller::isolated_category_path( $topic['category_id'] ) ) ); ?></td>
							<td><?php echo esc_html( $statuses[ $topic['status'] ] ?? $topic['status'] ); ?></td>
							<td><?php YoOhw_Support_Date_Time::output( $topic['created_at'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					<?php if ( empty( $result['items'] ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No topics found.', 'yoohw-support-portal' ); ?></td></tr>
					<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $result['max_pages'] > 1 ) : ?>
				<nav class="tablenav" aria-label="<?php esc_attr_e( 'Topic pagination', 'yoohw-support-portal' ); ?>">
					<div class="tablenav-pages">
						<?php
						echo wp_kses_post(
							paginate_links(
								[
									'base'     => self::page_url( [ 'paged' => '%#%' ] ),
									'format'   => '',
									'current'  => $page,
									'total'    => $result['max_pages'],
									'add_args' => [ 's' => $search, 'topic_status' => $status, 'topic_category' => $category ],
								]
							)
						);
						?>
					</div>
				</nav>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_topic( array $topic ): void {
		$replies = YoOhw_Support_Database::get_replies( $topic['id'] );
		?>
		<div class="wrap">
			<p><a href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Back to Support Topics', 'yoohw-support-portal' ); ?></a></p>
			<h1><?php echo esc_html( $topic['title'] ); ?></h1>
			<p><a class="button button-primary" href="<?php echo esc_url( YoOhw_Support_Router::topic_url_by_key( $topic['public_key'] ) ); ?>"><?php esc_html_e( 'Open on portal', 'yoohw-support-portal' ); ?></a></p>
			<div class="card">
				<?php self::render_message( $topic ); ?>
			</div>
			<h2><?php esc_html_e( 'Replies', 'yoohw-support-portal' ); ?></h2>
			<?php if ( ! $replies ) : ?>
				<p><?php esc_html_e( 'No replies yet.', 'yoohw-support-portal' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $replies as $reply ) : ?>
				<article class="card">
					<?php self::render_message( $reply ); ?>
				</article>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function sender_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : __( 'Unknown user', 'yoohw-support-portal' );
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
		<p><strong><?php echo esc_html( self::sender_name( $message['author_id'] ) ); ?></strong> &middot; <?php YoOhw_Support_Date_Time::output( $message['created_at'], true ); ?></p>
		<div><?php echo wp_kses( wpautop( $message['content'] ), $allowed_html ); ?></div>
		<?php
	}
}
