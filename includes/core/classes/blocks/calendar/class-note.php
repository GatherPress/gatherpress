<?php
/**
 * Turns a calendar entry's content into a note: no link to follow to the event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Note.
 *
 * A repeating event's date past the date index's horizon shows on a calendar
 * as a note that it is due, not as a way in to it. `Calendar_Entries`
 * decides which entries those are, and this class changes their content.
 *
 * @since TBD
 */
final class Note {

	/**
	 * The class of a block that opens its modal manager's modal.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const TRIGGER_CLASS = 'gatherpress-modal--trigger-open';

	/**
	 * The class of a Calendar block's wrapper.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CALENDAR_CLASS = 'wp-block-gatherpress-calendar';

	/**
	 * Take the event's link off a block that opens a modal, so it only opens the modal.
	 *
	 * The modal manager wires its trigger after this, and gives a link
	 * without `href` the keyboard focus and the address that opens the modal
	 * without JavaScript.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $parsed_block  Parsed block.
	 *
	 * @return string A trigger without link destinations, or else the HTML unchanged.
	 */
	public static function without_trigger_link( string $block_content, array $parsed_block ): string {
		$is_trigger = Utility::has_css_class( $parsed_block['attrs']['className'] ?? '', self::TRIGGER_CLASS );

		return $is_trigger ? self::without_links( $block_content ) : $block_content;
	}

	/**
	 * Take the destination off every link in an entry's content.
	 *
	 * A link without `href` is a placeholder: it keeps its text and its
	 * styles, and can't be followed or focused. The links of a calendar
	 * inside the entry stay, since its entries decide for themselves, and so
	 * do the modal manager's own links, which open and close a modal.
	 *
	 * @since TBD
	 *
	 * @param string $content The entry's rendered content.
	 *
	 * @return string The content, with no link of its own to follow.
	 */
	public static function without_links( string $content ): string {
		$tags  = new WP_HTML_Tag_Processor( $content );
		$depth = 0;

		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag     = $tags->get_tag();
			$is_open = ! $tags->is_tag_closer();
			$is_div  = 'DIV' === $tag;

			// Inside a calendar, count its elements until the one that closes it.
			if ( 0 < $depth || ( $is_div && $is_open && $tags->has_class( self::CALENDAR_CLASS ) ) ) {
				$step   = $is_open ? 1 : -1;
				$depth += $is_div ? $step : 0;
			} elseif ( 'A' === $tag && $is_open && ! self::stays_on_page( $tags->get_attribute( 'href' ) ) ) {
				$tags->remove_attribute( 'href' );
				$tags->remove_attribute( 'target' );
				$tags->remove_attribute( 'rel' );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Whether a link stays on this page, as the modal manager's links that open and close a modal do.
	 *
	 * @since TBD
	 *
	 * @param mixed $href The link's `href`.
	 *
	 * @return bool True for a link to this page, whatever its query and fragment, which leads to no event.
	 */
	private static function stays_on_page( mixed $href ): bool {
		return is_string( $href ) && strtok( $href, '?#' ) === strtok( Utility::get_current_url(), '?#' );
	}
}
