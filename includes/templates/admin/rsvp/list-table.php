<?php
/**
 * Admin RSVP list table template.
 *
 * @package GatherPress\Core
 */

defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Utility;

if ( ! isset( $rsvp_table, $search_term, $status, $post_id, $responses, $check_in, $recurrence_id ) ) {
	return;
}

$rsvp_table->prepare_items();
?>

<div class="wrap">
	<h1 class="wp-heading-inline">
	<?php
	// Already read from the request by List_Table::get_filtered_post_id().
	$gatherpress_post_id = (int) $post_id;

	if ( $gatherpress_post_id ) {
		printf(
			/* translators: %s: Event title. */
			esc_html__( 'RSVPs for &#8220;%s&#8221;', 'gatherpress' ),
			esc_html( wp_html_excerpt( get_the_title( $gatherpress_post_id ), 50, '&hellip;' ) )
		);
	} else {
		esc_html_e( 'RSVPs', 'gatherpress' );
	}
	?>
	</h1>

	<?php
	// A request can name a post that no longer exists, in which case there is no link to render.
	$gatherpress_event_link = $gatherpress_post_id ? get_permalink( $gatherpress_post_id ) : false;

	if ( $gatherpress_event_link ) {
		printf(
			'<a href="%1$s" class="comments-view-item-link">%2$s</a>',
			esc_url( $gatherpress_event_link ),
			esc_html(
				sprintf(
					/* translators: %s: Singular post type label, e.g. "Event". */
					__( 'View %s', 'gatherpress' ),
					Utility::post_type_label( 'singular_name', (string) get_post_type( $gatherpress_post_id ) )
				)
			)
		);
	}
	?>

	<hr class="wp-header-end">

	<?php echo wp_kses_post( $rsvp_table->get_action_notice() ); ?>

	<form method="get">
		<input type="hidden" name="post_type" value="<?php echo esc_attr( Event::POST_TYPE ); ?>" />
		<input type="hidden" name="page" value="<?php echo esc_attr( Rsvp::COMMENT_TYPE ); ?>" />
		<p class="search-box">
			<label class="screen-reader-text" for="rsvp-search-input">
				<?php echo esc_html__( 'Search RSVPs', 'gatherpress' ); ?>
			</label>
			<input type="search" id="rsvp-search-input" name="s"
					value="<?php echo esc_attr( $search_term ); ?>" />
			<input type="submit" id="search-submit" class="button"
					value="<?php echo esc_attr__( 'Search RSVPs', 'gatherpress' ); ?>" />
		</p>

		<?php if ( ! empty( $status ) ) : ?>
			<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>" />
		<?php endif; ?>

		<?php /* Searching from a filtered screen keeps the filter, rather than widening the list. */ ?>
		<?php if ( ! empty( $post_id ) ) : ?>
			<input type="hidden" name="post_id" value="<?php echo absint( $post_id ); ?>" />
		<?php endif; ?>

		<?php if ( ! empty( $recurrence_id ) ) : ?>
			<input type="hidden" name="recurrence_id" value="<?php echo esc_attr( $recurrence_id ); ?>" />
		<?php endif; ?>

		<?php if ( ! empty( $responses ) ) : ?>
			<input type="hidden" name="response" value="<?php echo esc_attr( implode( ',', $responses ) ); ?>" />
		<?php endif; ?>

		<?php if ( ! empty( $check_in ) ) : ?>
			<input type="hidden" name="check_in" value="<?php echo esc_attr( $check_in ); ?>" />
		<?php endif; ?>
	</form>

	<form method="post">
		<?php
		// Display the views.
		$gatherpress_views = $rsvp_table->get_views();
		echo '<ul class="subsubsub">';
		foreach ( $gatherpress_views as $gatherpress_class => $gatherpress_view ) {
			$gatherpress_views[ $gatherpress_class ] = "\t<li class='$gatherpress_class'>$gatherpress_view";
		}
		echo wp_kses_post( implode( " |</li>\n", $gatherpress_views ) . "</li>\n" );
		echo '</ul>';

		$rsvp_table->display();
		?>
	</form>
</div>
