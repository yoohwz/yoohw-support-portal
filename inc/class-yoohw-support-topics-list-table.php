<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

/** WordPress admin list controls backed by isolated support topics. */
class YoOhw_Support_Topics_List_Table extends WP_List_Table {

	private $list_url;
	private $can_manage;
	private $categories = [];
	private $months = [];
	private $statuses;
	private $filters;
	private $page_number = 1;

	public function __construct( string $list_url ) {
		$this->list_url   = $list_url;
		$this->can_manage = current_user_can( YoOhw_Support_Capabilities::MANAGE_TOPICS );
		$this->statuses   = [
			'open'     => __( 'Open', 'yoohw-support-portal' ),
			'resolved' => __( 'Resolved', 'yoohw-support-portal' ),
		];

		parent::__construct(
			[
				'singular' => 'yoohw-support-topic',
				'plural'   => 'yoohw-support-topics',
				'screen'   => 'toplevel_page_yoohw-support-topics',
			]
		);
	}

	public function get_columns(): array {
		$selection = $this->can_manage ? [ 'cb' => '<input type="checkbox" />' ] : [];
		return $selection + [
			'title'    => __( 'Title', 'yoohw-support-portal' ),
			'sender'   => __( 'Sender', 'yoohw-support-portal' ),
			'category' => __( 'Category', 'yoohw-support-portal' ),
			'status'   => __( 'Status', 'yoohw-support-portal' ),
			'created'  => __( 'Created', 'yoohw-support-portal' ),
		];
	}

	protected function get_sortable_columns(): array {
		return [
			'title'   => [ 'title', false ],
			'created' => [ 'created', true, '', __( 'Created', 'yoohw-support-portal' ), 'desc' ],
		];
	}

	protected function get_bulk_actions(): array {
		if ( ! $this->can_manage ) {
			return [];
		}
		if ( 'trash' === $this->filters['status'] ) {
			return [ 'restore' => __( 'Restore', 'yoohw-support-portal' ) ];
		}
		return [
			'resolve' => __( 'Mark as resolved', 'yoohw-support-portal' ),
			'reopen'  => __( 'Reopen', 'yoohw-support-portal' ),
			'trash'   => __( 'Move to Trash', 'yoohw-support-portal' ),
		];
	}

	protected function get_views(): array {
		$labels = [ 'all' => __( 'All', 'yoohw-support-portal' ) ] + $this->statuses;
		if ( $this->can_manage ) {
			$labels['trash'] = __( 'Trash', 'yoohw-support-portal' );
		}
		$counts = YoOhw_Support_Database::topic_status_counts( $this->can_manage );
		$links  = [];
		foreach ( $labels as $view => $label ) {
			$status = 'all' === $view ? '' : $view;
			$links[ $view ] = [
				'url'     => add_query_arg(
					[
						's'              => rawurlencode( $this->filters['search'] ),
						'm'              => $this->filters['month'],
						'topic_category' => $this->filters['category'],
						'topic_status'   => $status,
						'orderby'        => $this->filters['orderby'],
						'order'          => $this->filters['order'],
					],
					$this->list_url
				),
				'label'   => sprintf( '%s <span class="count">(%s)</span>', esc_html( $label ), esc_html( number_format_i18n( $counts[ $view ] ) ) ),
				'current' => $status === $this->filters['status'],
			];
		}
		return $this->get_views_links( $links );
	}

	protected function bulk_actions( $which = '' ): void {
		$actions = $this->get_bulk_actions();
		if ( ! $actions ) {
			return;
		}
		$selector = 'bulk-action-selector-' . $which;
		$suffix   = 'bottom' === $which ? '2' : '';
		?>
		<label class="screen-reader-text" for="<?php echo esc_attr( $selector ); ?>"><?php esc_html_e( 'Select bulk action', 'yoohw-support-portal' ); ?></label>
		<select name="<?php echo esc_attr( 'action' . $suffix ); ?>" id="<?php echo esc_attr( $selector ); ?>">
			<option value="-1"><?php esc_html_e( 'Bulk actions', 'yoohw-support-portal' ); ?></option>
			<?php foreach ( $actions as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<button type="submit" name="bulk_action" value="<?php echo esc_attr( $which ); ?>" id="<?php echo esc_attr( 'doaction' . $suffix ); ?>"
			class="button action" formmethod="post" formaction="<?php echo esc_url( $this->list_url ); ?>"><?php esc_html_e( 'Apply', 'yoohw-support-portal' ); ?></button>
		<?php
	}

	public function get_pagenum(): int {
		return $this->page_number;
	}

	public function prepare_items(): void {
		foreach ( YoOhw_Support_Controller::topic_category_filter_options() as $option ) {
			$this->categories[ $option['term']->term_id ] = $option['label'];
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- All list controls are read-only.
		$search    = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status    = isset( $_GET['topic_status'] ) && is_string( $_GET['topic_status'] ) ? sanitize_key( wp_unslash( $_GET['topic_status'] ) ) : '';
		$category  = isset( $_GET['topic_category'] ) && is_string( $_GET['topic_category'] ) ? absint( $_GET['topic_category'] ) : 0;
		$month     = isset( $_GET['m'] ) && is_string( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
		$page      = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		$orderby   = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order     = isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		$filtering = isset( $_GET['filter_action'] ) || isset( $_GET['search_topics'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$trashed      = $this->can_manage && 'trash' === $status;
		$this->months = YoOhw_Support_Database::topic_creation_months( $trashed );

		$this->filters = [
			'search'    => $search,
			'status'    => $trashed || isset( $this->statuses[ $status ] ) ? $status : '',
			'category'  => isset( $this->categories[ $category ] ) ? $category : 0,
			'month'     => in_array( $month, $this->months, true ) ? $month : '',
			'orderby'   => 'title' === $orderby ? 'title' : 'created',
			'order'     => 'asc' === $order ? 'asc' : 'desc',
		];

		$per_page          = YoOhw_Support_Admin_Topics::PER_PAGE;
		$this->page_number = $filtering ? 1 : max( 1, min( $page, intdiv( PHP_INT_MAX, $per_page ) ) );
		$args              = [
			'search'      => $this->filters['search'],
			'status'      => $trashed ? '' : $this->filters['status'],
			'category_id' => $this->filters['category'],
			'orderby'     => $this->filters['orderby'],
			'order'       => $this->filters['order'],
			'page'        => $this->page_number,
			'per_page'    => $per_page,
			'trashed'     => $trashed,
		];
		if ( $this->filters['month'] ) {
			$local                  = DateTimeImmutable::createFromFormat( '!Ym', $this->filters['month'], wp_timezone() );
			$utc                    = new DateTimeZone( 'UTC' );
			$args['created_from']   = $local->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$args['created_before'] = $local->modify( 'first day of next month' )->setTime( 0, 0 )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
		}
		$result = YoOhw_Support_Database::query_topics( $args );
		if ( $result['max_pages'] > 0 && $this->page_number > $result['max_pages'] ) {
			$this->page_number = $result['max_pages'];
			$args['page']      = $this->page_number;
			$result            = YoOhw_Support_Database::query_topics( $args );
		}

		$this->items           = $result['items'];
		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns(), 'title' ];
		$this->set_pagination_args(
			[
				'total_items' => $result['total'],
				'total_pages' => $result['max_pages'],
				'per_page'    => $per_page,
			]
		);
	}

	public function display(): void {
		add_filter( 'removable_query_args', [ $this, 'pagination_removable_args' ] );
		parent::display();
		remove_filter( 'removable_query_args', [ $this, 'pagination_removable_args' ] );
	}

	public function pagination_removable_args( array $args ): array {
		return array_merge( $args, [ 'filter_action', 'search_topics', 'yoohw_bulk_result', 'yoohw_bulk_count', '_wpnonce', '_wp_http_referer' ] );
	}

	public function render_search(): void {
		?>
		<p class="search-box">
			<label class="screen-reader-text" for="yoohw-topic-search-input"><?php esc_html_e( 'Search topics', 'yoohw-support-portal' ); ?></label>
			<input type="search" id="yoohw-topic-search-input" name="s" value="<?php echo esc_attr( $this->filters['search'] ); ?>">
			<?php submit_button( __( 'Search topics', 'yoohw-support-portal' ), 'compact', 'search_topics', false ); ?>
		</p>
		<input type="hidden" name="orderby" value="<?php echo esc_attr( $this->filters['orderby'] ); ?>">
		<input type="hidden" name="order" value="<?php echo esc_attr( $this->filters['order'] ); ?>">
		<input type="hidden" name="topic_status" value="<?php echo esc_attr( $this->filters['status'] ); ?>">
		<input type="hidden" name="current_paged" value="<?php echo esc_attr( $this->page_number ); ?>">
		<?php
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		?>
		<div class="alignleft actions">
			<?php if ( $this->can_manage && 'trash' === $this->filters['status'] ) : ?>
				<a class="button" href="<?php echo esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'topics' ) ); ?>"><?php esc_html_e( 'Empty Trash', 'yoohw-support-portal' ); ?></a>
			<?php endif; ?>
			<label class="screen-reader-text" for="yoohw-topic-month"><?php esc_html_e( 'Filter by date', 'yoohw-support-portal' ); ?></label>
			<select name="m" id="yoohw-topic-month">
				<option value=""><?php esc_html_e( 'All dates', 'yoohw-support-portal' ); ?></option>
				<?php foreach ( $this->months as $month ) : ?>
					<option value="<?php echo esc_attr( $month ); ?>" <?php selected( $this->filters['month'], $month ); ?>><?php echo esc_html( wp_date( 'F Y', strtotime( $month . '01 UTC' ), new DateTimeZone( 'UTC' ) ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="yoohw-topic-category"><?php esc_html_e( 'Filter by category', 'yoohw-support-portal' ); ?></label>
			<select name="topic_category" id="yoohw-topic-category">
				<option value="0"><?php esc_html_e( 'All categories', 'yoohw-support-portal' ); ?></option>
				<?php foreach ( $this->categories as $id => $label ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $this->filters['category'], $id ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'yoohw-support-portal' ), 'compact', 'filter_action', false ); ?>
		</div>
		<?php
	}

	public function no_items(): void {
		esc_html_e( 'No topics found.', 'yoohw-support-portal' );
	}

	protected function column_cb( $item ): string {
		if ( ! empty( $item['purge_pending'] ) ) {
			return '';
		}
		/* translators: %s: Topic title. */
		$label = sprintf( __( 'Select %s', 'yoohw-support-portal' ), $item['title'] );
		return sprintf( '<input type="checkbox" name="topic_ids[]" value="%1$s" aria-label="%2$s">', esc_attr( $item['id'] ), esc_attr( $label ) );
	}

	protected function column_default( $item, $column_name ): string {
		switch ( $column_name ) {
			case 'title':
				return sprintf( '<a class="row-title" href="%1$s">%2$s</a>', esc_url( add_query_arg( 'topic_id', $item['id'], $this->list_url ) ), esc_html( $item['title'] ) );
			case 'sender':
				$user = get_userdata( $item['author_id'] );
				return esc_html( $user ? $user->display_name : __( 'Unknown user', 'yoohw-support-portal' ) );
			case 'category':
				return esc_html( implode( ' / ', YoOhw_Support_Controller::isolated_category_path( $item['category_id'] ) ) );
			case 'status':
				if ( ! empty( $item['purge_pending'] ) ) {
					return YoOhw_Support_Admin_Topics::status_badge( 'deleting' );
				}
				return YoOhw_Support_Admin_Topics::status_badge( empty( $item['trashed_at'] ) ? $item['status'] : 'trash' );
			case 'created':
				return YoOhw_Support_Date_Time::html( $item['created_at'] );
		}
		return '';
	}

	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( ! $this->can_manage || $column_name !== $primary ) {
			return parent::handle_row_actions( $item, $column_name, $primary );
		}
		$trashed = ! empty( $item['trashed_at'] );
		$actions = [];
		if ( ! $trashed ) {
			$url = add_query_arg( 'topic_id', $item['id'], $this->list_url );
			$actions['edit']  = sprintf( '<a href="%1$s">%2$s</a>', esc_url( add_query_arg( 'topic_edit', 'full', $url ) ), esc_html__( 'Edit', 'yoohw-support-portal' ) );
			$actions['quick'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( add_query_arg( 'topic_edit', 'quick', $url ) ), esc_html__( 'Quick Edit', 'yoohw-support-portal' ) );
		}
		$pending = ! empty( $item['purge_pending'] );
		if ( ! $pending ) {
			$actions[ $trashed ? 'restore' : 'trash' ] = YoOhw_Support_Admin_Topics::trash_action_button( $item['id'], $trashed, false );
		}
		if ( $trashed ) {
			$actions['delete'] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( YoOhw_Isolated_Data_Tools::purge_url( 'topic', $item['id'] ) ), esc_html( $pending ? __( 'Retry cleanup', 'yoohw-support-portal' ) : __( 'Delete Permanently', 'yoohw-support-portal' ) ) );
		}
		return $this->row_actions( $actions );
	}
}
