<?php
/**
 * Turns a calendar entry's content into a note: no modal, and no link to follow.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Modal;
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
	 * Leave a modal, or what opens it, out of a block of a note.
	 *
	 * A trigger without its class is plain content, which the modal manager
	 * wires to nothing.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $parsed_block  Parsed block.
	 *
	 * @return string Nothing for a modal, a trigger without its class, or else the HTML unchanged.
	 */
	public static function without_modal( string $block_content, array $parsed_block ): string {
		if ( Modal::BLOCK_NAME === ( $parsed_block['blockName'] ?? '' ) ) {
			return '';
		}

		if ( ! Utility::has_css_class( $parsed_block['attrs']['className'] ?? '', self::TRIGGER_CLASS ) ) {
			return $block_content;
		}

		$tags = new WP_HTML_Tag_Processor( $block_content );

		while ( $tags->next_tag( array( 'class_name' => self::TRIGGER_CLASS ) ) ) {
			$tags->remove_class( self::TRIGGER_CLASS );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Take the destination off every link in an entry's content.
	 *
	 * A link without `href` is a placeholder: it keeps its text and its
	 * styles, and can't be followed or focused. The links of a calendar
	 * inside the entry stay, since its entries decide for themselves.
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
			} elseif ( 'A' === $tag && $is_open ) {
				$tags->remove_attribute( 'href' );
				$tags->remove_attribute( 'target' );
				$tags->remove_attribute( 'rel' );
			}
		}

		return $tags->get_updated_html();
	}
}
