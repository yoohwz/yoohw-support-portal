<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are intentionally scoped to this rendered template.

$is_resolved = 'resolved' === $topic['status'];
$path        = YoOhw_Support_Controller::isolated_category_path( (int) $topic['category_id'] );
$topic_url   = YoOhw_Support_Router::topic_url( $topic );
$reply_count = YoOhw_Support_Database::count_replies( (int) $topic['id'] );
/* translators: %s: Number of replies on the topic. */
$reply_label = sprintf( _n( 'Jump to latest reply (%s reply)', 'Jump to latest reply (%s replies)', $reply_count, 'yoohw-support-portal' ), number_format_i18n( $reply_count ) );
?>
<article class="yoohw-topic-card">
	<div class="yoohw-topic-card-main">
		<div class="yoohw-topic-meta-row">
			<span class="yoohw-status-pill <?php echo $is_resolved ? 'is-resolved' : 'is-open'; ?>">
				<?php YoOhw_Support_Icons::output( $is_resolved ? 'circle-check' : 'message-circle' ); ?>
				<?php echo esc_html( $is_resolved ? __( 'Resolved', 'yoohw-support-portal' ) : __( 'Open', 'yoohw-support-portal' ) ); ?>
			</span>
			<span class="yoohw-topic-meta"><?php YoOhw_Support_Icons::output( 'tag' ); ?> <?php echo esc_html( implode( ' / ', $path ) ); ?></span>
			<span class="yoohw-topic-meta"><?php YoOhw_Support_Icons::output( 'calendar' ); ?> <?php YoOhw_Support_Date_Time::output( $topic['created_at'] ); ?></span>
		</div>
		<h2 class="yoohw-topic-card-title"><a href="<?php echo esc_url( $topic_url ); ?>"><?php echo esc_html( $topic['title'] ); ?></a></h2>
		<div class="yoohw-topic-card-excerpt"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $topic['content'] ), 28 ) ); ?></div>
	</div>
	<a class="yoohw-topic-card-action" href="<?php echo esc_url( $topic_url . ( $reply_count ? '#latest-reply' : '' ) ); ?>" aria-label="<?php echo esc_attr( $reply_count ? $reply_label : __( 'View topic (no replies)', 'yoohw-support-portal' ) ); ?>">
		<span><?php echo esc_html( number_format_i18n( $reply_count ) ); ?></span><?php YoOhw_Support_Icons::output( 'message-square' ); ?>
	</a>
</article>
