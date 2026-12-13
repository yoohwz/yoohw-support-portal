<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are intentionally scoped to this rendered template.

?>
<section class="yoohw-panel yoohw-topic-toolbar" aria-label="<?php esc_attr_e( 'Topic filters', 'yoohw-support-portal' ); ?>">
	<form class="yoohw-filter-form" action="<?php echo esc_url( $base_url ); ?>" method="get">
		<?php foreach ( $form_query as $name => $value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
		<?php endforeach; ?>
		<div class="yoohw-search-field">
			<?php YoOhw_Support_Icons::output( 'search' ); ?>
			<input type="search" name="<?php echo esc_attr( $filter_names[ 'search' ] ); ?>" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search topics', 'yoohw-support-portal' ); ?>">
		</div>
		<select class="yoohw-filter-status" name="<?php echo esc_attr( $filter_names[ 'status' ] ); ?>" aria-label="<?php esc_attr_e( 'Filter by status', 'yoohw-support-portal' ); ?>">
			<option value=""><?php esc_html_e( 'All statuses', 'yoohw-support-portal' ); ?></option>
			<option value="publish" <?php selected( $status, 'publish' ); ?>><?php esc_html_e( 'Open', 'yoohw-support-portal' ); ?></option>
			<option value="resolved" <?php selected( $status, 'resolved' ); ?>><?php esc_html_e( 'Resolved', 'yoohw-support-portal' ); ?></option>
		</select>
		<select class="yoohw-filter-category" name="<?php echo esc_attr( $filter_names[ 'category' ] ); ?>" aria-label="<?php esc_attr_e( 'Filter by category', 'yoohw-support-portal' ); ?>">
			<option value="0"><?php esc_html_e( 'All categories', 'yoohw-support-portal' ); ?></option>
			<?php foreach ( $categories as $category ) : ?>
				<?php $term = $category['term'] ?? null; ?>
				<?php if ( $term instanceof WP_Term ) : ?>
					<option value="<?php echo esc_attr( $term->term_id ); ?>" <?php selected( $category_id, $term->term_id ); ?>><?php echo esc_html( $category['label'] ?? $term->name ); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
		<button type="submit" class="yoohw-button yoohw-button-secondary"><?php YoOhw_Support_Icons::output( 'list' ); ?> <?php esc_html_e( 'Apply', 'yoohw-support-portal' ); ?></button>
	</form>
	<a class="yoohw-button yoohw-button-primary" href="<?php echo esc_url( YoOhw_Support_Router::url( 'new' ) ); ?>"><?php YoOhw_Support_Icons::output( 'plus' ); ?> <?php esc_html_e( 'New topic', 'yoohw-support-portal' ); ?></a>
</section>

<section class="yoohw-topic-list" aria-label="<?php esc_attr_e( 'Topics', 'yoohw-support-portal' ); ?>">
	<?php if ( ! empty( $topics ) ) : ?>
		<?php foreach ( $topics as $topic ) : ?>
			<?php echo YoOhw_Support_Controller::render_template( 'topic-card-isolated', [ 'topic' => $topic ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared template escapes its output. ?>
		<?php endforeach; ?>
		<?php
		$pagination = paginate_links(
			[
				'base'      => add_query_arg( $page_key, '%#%', $pagination_url ),
				'format'    => '',
				'current'   => $paged,
				'total'     => max( 1, (int) $max_pages ),
				'prev_text' => YoOhw_Support_Icons::render( 'chevron-left' ) . esc_html__( 'Previous', 'yoohw-support-portal' ),
				'next_text' => esc_html__( 'Next', 'yoohw-support-portal' ) . YoOhw_Support_Icons::render( 'chevron-right' ),
				'type'      => 'list',
			]
		);
		?>
		<?php if ( $pagination ) : ?><nav class="yoohw-pagination"><?php echo wp_kses_post( $pagination ); ?></nav><?php endif; ?>
	<?php else : ?>
		<div class="yoohw-empty-state">
			<?php YoOhw_Support_Icons::output( 'message-square' ); ?>
			<h2><?php esc_html_e( 'No topics found.', 'yoohw-support-portal' ); ?></h2>
			<p><?php esc_html_e( 'Create a new topic or adjust the filters.', 'yoohw-support-portal' ); ?></p>
		</div>
	<?php endif; ?>
</section>
