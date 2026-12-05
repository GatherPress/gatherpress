<?php
/**
 * Render Online Event block.
 *
 * This block provides context-aware online event link display
 * for events with RSVP-aware URL handling.
 *
 * @package GatherPress
 * @subpackage Core
 * @since 0.34.0
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Online_Event;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Occurrence_Link;

if ( ! isset( $attributes ) || ! is_array( $attributes ) ) {
	return;
}

// Get the event post ID from block context (set by online-event via providesContext).
// Fall back to get_the_ID() for standalone usage outside venue.
$gatherpress_current_post_id = ! empty( $block->context['postId'] )
	? (int) $block->context['postId']
	: (int) get_the_ID();

$gatherpress_is_event = post_type_supports( (string) get_post_type( $gatherpress_current_post_id ), Event::SUPPORT );

// Get the link text from block attributes, default to "Online event".
$gatherpress_link_text = Online_Event::get_instance()->limit_link_text( (string) ( $attributes['linkText'] ?? '' ) );
if ( empty( $gatherpress_link_text ) ) {
	$gatherpress_link_text = __( 'Online event', 'gatherpress' );
}

// Determine the full URL and RSVP-aware URL.
$gatherpress_full_url          = '';
$gatherpress_online_event_link = '';

// Only events have online event links.
if ( $gatherpress_is_event ) {
	$gatherpress_full_url          = get_post_meta( $gatherpress_current_post_id, 'gatherpress_online_event_link', true );
	$gatherpress_event             = new Event( $gatherpress_current_post_id );
	$gatherpress_online_event_link = $gatherpress_event->maybe_get_online_event_link();
}

$gatherpress_has_link = ! empty( $gatherpress_online_event_link );

// The saved link text can carry an "attendees only" tooltip, which explains
// why there is no link. A working link shows the text without it. The
// context keeps the full text, so view.js can restore the tooltip when the
// link goes away after an RSVP change.
$gatherpress_link_html = $gatherpress_has_link
	? Online_Event::get_instance()->remove_tooltips( $gatherpress_link_text )
	: $gatherpress_link_text;

// The post ID, and the date for a repeating event, so this shares the RSVP blocks' state for that date.
$gatherpress_context_json = wp_json_encode(
	array_merge(
		Occurrence_Link::get_instance()->context( $gatherpress_current_post_id ),
		array( 'linkText' => wp_kses_post( $gatherpress_link_text ) )
	),
	JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
);

?>

<div <?php echo wp_kses_data( get_block_wrapper_attributes( array( 'class' => 'gatherpress-online-event__link' ) ) ); ?>
	data-wp-interactive="gatherpress"
	data-wp-context='<?php echo $gatherpress_context_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>'
	data-wp-watch="callbacks.updateOnlineEventLink">
	<?php if ( $gatherpress_has_link ) : ?>
		<a class="gatherpress-online-event__text" href="<?php echo esc_url( $gatherpress_online_event_link ); ?>" target="_blank" rel="noopener noreferrer">
			<?php echo wp_kses_post( $gatherpress_link_html ); ?>
		</a>
	<?php else : ?>
		<span class="gatherpress-online-event__text">
			<?php echo wp_kses_post( $gatherpress_link_text ); ?>
		</span>
	<?php endif; ?>
</div>
