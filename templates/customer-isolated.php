<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are intentionally scoped to this rendered template.

$display_name = $customer->display_name ?: $customer->user_login;
$registered   = $customer->user_registered ? YoOhw_Support_Date_Time::html( $customer->user_registered ) : '';
$base_url     = home_url( '/support/customers/' . absint( $customer->ID ) . '/' );
$stat_labels  = [
	'total'    => __( 'Topics', 'yoohw-support-portal' ),
	'open'     => __( 'Open', 'yoohw-support-portal' ),
	'resolved' => __( 'Resolved', 'yoohw-support-portal' ),
	'replies'  => __( 'Replies', 'yoohw-support-portal' ),
];
?>
<section class="yoohw-panel yoohw-author-profile" aria-label="<?php esc_attr_e( 'Customer profile', 'yoohw-support-portal' ); ?>">
	<div class="yoohw-author-avatar" aria-hidden="true"><?php echo esc_html( strtoupper( substr( $display_name, 0, 1 ) ) ); ?></div>
	<div class="yoohw-author-profile-main">
		<p class="yoohw-kicker"><?php esc_html_e( 'Customer', 'yoohw-support-portal' ); ?></p>
		<h2><?php echo esc_html( $display_name ); ?></h2>
		<div class="yoohw-author-meta">
			<span><?php YoOhw_Support_Icons::output( 'user' ); ?> @<?php echo esc_html( $customer->user_login ); ?></span>
			<?php if ( $registered ) : ?>
				<span>
					<?php
					YoOhw_Support_Icons::output( 'calendar' );
					/* translators: %s: User registration date. */
					printf( esc_html__( 'Joined %s', 'yoohw-support-portal' ), $registered ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Date_Time::html() escapes the markup.
					?>
				</span>
			<?php endif; ?>
		</div>
	</div>
	<div class="yoohw-author-stats" aria-label="<?php esc_attr_e( 'Customer support stats', 'yoohw-support-portal' ); ?>">
		<?php foreach ( $stat_labels as $key => $label ) : ?>
			<div class="yoohw-author-stat">
				<strong><?php echo esc_html( number_format_i18n( $stats[ $key ] ) ); ?></strong>
				<span><?php echo esc_html( $label ); ?></span>
			</div>
		<?php endforeach; ?>
	</div>
</section>

<section class="yoohw-topic-list" aria-label="<?php esc_attr_e( 'Customer topics', 'yoohw-support-portal' ); ?>">
	<?php if ( ! empty( $topics ) ) : ?>
		<?php foreach ( $topics as $topic ) : ?>
			<?php echo YoOhw_Support_Controller::render_template( 'topic-card-isolated', [ 'topic' => $topic ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared template escapes its output. ?>
		<?php endforeach; ?>
		<?php
		$pagination = paginate_links(
			[
				'base'      => add_query_arg( 'support_page', '%#%', $base_url ),
				'format'    => '',
				'current'   => $paged,
				'total'     => max( 1, (int) $max_pages ),
				'prev_text' => esc_html__( 'Previous', 'yoohw-support-portal' ),
				'next_text' => esc_html__( 'Next', 'yoohw-support-portal' ),
				'type'      => 'list',
			]
		);
		?>
		<?php if ( $pagination ) : ?><nav class="yoohw-pagination"><?php echo wp_kses_post( $pagination ); ?></nav><?php endif; ?>
	<?php else : ?>
		<div class="yoohw-empty-state"><p><?php esc_html_e( 'This customer has no isolated support topics.', 'yoohw-support-portal' ); ?></p></div>
	<?php endif; ?>
</section>
