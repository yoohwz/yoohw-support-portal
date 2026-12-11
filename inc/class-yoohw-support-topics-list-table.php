<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

/** WordPress admin list controls backed by isolated support topics. */
class YoOhw_Support_Topics_List_Table extends WP_List_Table {

	private const PER_PAGE = 20;

	private $list_url;
	private $categories = [];
	private $months = [];
	private $statuses;
	private $filters;
	private $page_number = 1;

	public function __construct( string $list_url ) {
		$this->list_url = $list_url;
		$this->statuses = [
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
		return [
			'cb'       => '<input type="checkbox" />',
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
		return [ 'show_selected' => __( 'Show selected topics', 'yoohw-support-portal' ) ];
	}

	public function get_pagenum(): int {
		return $this->page_number;
	}

	public function prepare_items(): void {
		foreach ( YoOhw_Support_Controller::topic_category_filter_options() as $option ) {
			$this->categories[ $option['term']->term_id ] = $option['label'];
		}
		$this->months = YoOhw_Support_Database::topic_creation_months();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- All list controls are read-only.
		$search        = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status        = isset( $_GET['topic_status'] ) && is_string( $_GET['topic_status'] ) ? sanitize_key( wp_unslash( $_GET['topic_status'] ) ) : '';
		$category      = isset( $_GET['topic_category'] ) && is_string( $_GET['topic_category'] ) ? absint( $_GET['topic_category'] ) : 0;
		$month         = isset( $_GET['m'] ) && is_string( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
		$page          = isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		$orderby       = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order         = isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';
		$filtering     = isset( $_GET['filter_action'] ) || isset( $_GET['search_topics'] );
		$show_selected = ! $filtering && ( 'show_selected' === ( $_GET['action'] ?? '' ) || 'show_selected' === ( $_GET['action2'] ?? '' ) );
		$selected      = [];
		if ( $show_selected && isset( $_GET['topic_ids'] ) && is_array( $_GET['topic_ids'] ) ) {
			foreach ( array_slice( wp_unslash( $_GET['topic_ids'] ), 0, self::PER_PAGE ) as $id ) {
				if ( is_string( $id ) && ctype_digit( $id ) && (int) $id > 0 ) {
					$selected[] = (int) $id;
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->filters = [
			'search'    => $search,
			'status'    => isset( $this->statuses[ $status ] ) ? $status : '',
			'category'  => isset( $this->categories[ $category ] ) ? $category : 0,
			'month'     => in_array( $month, $this->months, true ) ? $month : '',
			'orderby'   => 'title' === $orderby ? 'title' : 'created',
			'order'     => 'asc' === $order ? 'asc' : 'desc',
			'selection' => $show_selected,
			'selected'  => ! empty( $selected ),
		];

		$this->page_number = $filtering || $selected ? 1 : max( 1, min( $page, intdiv( PHP_INT_MAX, self::PER_PAGE ) ) );
		$args              = [
			'search'      => $this->filters['search'],
			'status'      => $this->filters['status'],
			'category_id' => $this->filters['category'],
			'orderby'     => $this->filters['orderby'],
			'order'       => $this->filters['order'],
			'topic_ids'   => array_unique( $selected ),
			'page'        => $this->page_number,
			'per_page'    => self::PER_PAGE,
		];
		if ( $this->filters['month'] ) {
			$local                  = DateTimeImmutable::createFromFormat( '!Ym', $this->filters['month'], wp_timezone() );
			$utc                    = new DateTimeZone( 'UTC' );
			$args['created_from']   = $local->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$args['created_before'] = $local->modify( '+1 month' )->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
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
				'per_page'    => self::PER_PAGE,
			]
		);
	}

	public function display(): void {
		add_filter( 'removable_query_args', [ $this, 'pagination_removable_args' ] );
		parent::display();
		remove_filter( 'removable_query_args', [ $this, 'pagination_removable_args' ] );
	}

	public function pagination_removable_args( array $args ): array {
		return array_merge( $args, [ 'filter_action', 'search_topics', '_wpnonce', '_wp_http_referer' ] );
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
		<?php if ( $this->filters['selected'] ) : ?>
			<p><a class="button" href="<?php echo esc_url( $this->list_url ); ?>"><?php esc_html_e( 'Show all topics', 'yoohw-support-portal' ); ?></a></p>
		<?php elseif ( $this->filters['selection'] ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Select at least one topic to show.', 'yoohw-support-portal' ); ?></p></div>
		<?php endif; ?>
		<?php
	}

	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		?>
		<div class="alignleft actions">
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
			<label class="screen-reader-text" for="yoohw-topic-status"><?php esc_html_e( 'Filter by status', 'yoohw-support-portal' ); ?></label>
			<select name="topic_status" id="yoohw-topic-status">
				<option value=""><?php esc_html_e( 'All statuses', 'yoohw-support-portal' ); ?></option>
				<?php foreach ( $this->statuses as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $this->filters['status'], $value ); ?>><?php echo esc_html( $label ); ?></option>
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
				return esc_html( $this->statuses[ $item['status'] ] ?? $item['status'] );
			case 'created':
				return YoOhw_Support_Date_Time::html( $item['created_at'] );
		}
		return '';
	}
}
