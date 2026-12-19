<?php
/**
 * Turns a calendar entry's content into a note: no link to the event, and no way to RSVP.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Rsvp;
use GatherPress\Core\Blocks\Rsvp_Form;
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
	 * The blocks a viewer responds to an event with.
	 *
	 * @since TBD
	 *
	 * @var string[]
	 */
	const RSVP_BLOCKS = array( Rsvp::BLOCK_NAME, Rsvp_Form::BLOCK_NAME );

	/**
	 * The class of a Calendar block's wrapper.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CALENDAR_CLASS = 'wp-block-gatherpress-calendar';

	/**
	 * Change one block of a note as it renders: no way to RSVP, and a modal's trigger that only opens the modal.
	 *
	 * A note says a date is due, and its modal can give the details, but
	 * the date isn't one to respond to yet. A trigger's link stays as an
	 * element without `href`: the modal manager wires its trigger after
	 * this, and gives such a link the keyboard focus and the address that
	 * opens the modal without JavaScript.
	 *
	 * @since TBD
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $parsed_block  Parsed block.
	 *
	 * @return string Nothing for an RSVP block, a trigger without link destinations, or else the HTML unchanged.
	 */
	public static function block( string $block_content, array $parsed_block ): string {
		if ( in_array( $parsed_block['blockName'] ?? '', self::RSVP_BLOCKS, true ) ) {
			return '';
		}

		if ( ! Utility::has_css_class( $parsed_block['attrs']['className'] ?? '', self::TRIGGER_CLASS ) ) {
			return $block_content;
		}

		$tags = new WP_HTML_Tag_Processor( $block_content );

		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			self::remove_destination( $tags );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Take every link to the event out of an entry's content, leaving its text.
	 *
	 * Three kinds of link stay: one that opens a modal, the modal manager's
	 * own, which stay on this page, and those of a calendar inside the
	 * entry, since its entries decide for themselves.
	 *
	 * @since TBD
	 *
	 * @param string $content The entry's rendered content.
	 *
	 * @return string The content, with no link of its own to follow to the event.
	 */
	public static function without_links( string $content ): string {
		$tags  = new WP_HTML_Tag_Processor( $content );
		$depth = 0;
		$drops = array();

		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag     = $tags->get_tag();
			$is_open = ! $tags->is_tag_closer();
			$is_div  = 'DIV' === $tag;

			// Inside a calendar, count its elements until the one that closes it.
			if ( 0 < $depth || ( $is_div && $is_open && $tags->has_class( self::CALENDAR_CLASS ) ) ) {
				$step   = $is_open ? 1 : -1;
				$depth += $is_div ? $step : 0;
			}

			if ( 'A' === $tag && $is_open ) {
				$drops[] = 0 === $depth && self::leads_to_event( $tags );
			}

			if ( 'A' === $tag && $is_open && end( $drops ) ) {
				self::remove_destination( $tags );
			}
		}

		return self::unwrap( $tags->get_updated_html(), $drops );
	}

	/**
	 * Whether a link leads to the event: not one that opens a modal, and not one that stays on this page.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $tags Processor positioned on the link.
	 *
	 * @return bool True for a link a note leaves out.
	 */
	private static function leads_to_event( WP_HTML_Tag_Processor $tags ): bool {
		$href = $tags->get_attribute( 'href' );

		return null === $tags->get_attribute( 'data-wp-on--click' )
			&& ! ( is_string( $href ) && strtok( $href, '?#' ) === strtok( Utility::get_current_url(), '?#' ) );
	}

	/**
	 * Take a link's destination off it.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $tags Processor positioned on the link.
	 *
	 * @return void
	 */
	private static function remove_destination( WP_HTML_Tag_Processor $tags ): void {
		$tags->remove_attribute( 'href' );
		$tags->remove_attribute( 'target' );
		$tags->remove_attribute( 'rel' );
	}

	/**
	 * Take the chosen links' tags out of HTML, leaving what they wrapped.
	 *
	 * Links don't nest, so each closing tag belongs to the link opened last.
	 * If the links found here aren't the ones chosen, for example when an
	 * attribute holds a `>`, the HTML is returned as it is, where the chosen
	 * links are already without their destinations.
	 *
	 * @since TBD
	 *
	 * @param string $html  The HTML.
	 * @param bool[] $drops For each link in order, whether to take its tags out.
	 *
	 * @return string The HTML without those tags.
	 */
	private static function unwrap( string $html, array $drops ): string {
		$index = 0;
		$drop  = false;

		if ( count( $drops ) !== preg_match_all( '/<a[\s>]/i', $html ) ) {
			return $html;
		}

		// An opening tag's quoted attribute values can hold a `>`.
		$result = preg_replace_callback(
			'/<a(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?>|<\/a\s*>/i',
			static function ( array $found ) use ( $drops, &$index, &$drop ): string {
				if ( '/' !== $found[0][1] ) {
					$drop = $drops[ $index ] ?? false;
					++$index;
				}

				return $drop ? '' : $found[0];
			},
			$html
		);

		return $result ?? $html;
	}
}
