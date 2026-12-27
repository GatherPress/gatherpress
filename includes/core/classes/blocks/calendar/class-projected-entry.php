<?php
/**
 * Shows a calendar entry for a projected date: its details, with no link to the event and nothing to act on.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Calendar;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Dropdown;
use GatherPress\Core\Blocks\Modal_Manager;
use GatherPress\Core\Blocks\Rsvp;
use GatherPress\Core\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Projected_Entry.
 *
 * A repeating event's date past the occurrence index's horizon shows on a calendar
 * to say it is due, not as a way in to it. `Calendar_Entries`
 * decides which entries those are, and this class changes their content.
 *
 * @since TBD
 */
final class Projected_Entry {

	/**
	 * The class of a block that opens its modal manager's modal.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const TRIGGER_CLASS = 'gatherpress-modal--trigger-open';

	/**
	 * The blocks a viewer acts on a date with, or that show what others did: responding, saving it, joining it.
	 *
	 * A projected date has no occurrence yet, so there is nothing to act on.
	 * The blocks that only describe the event, such as its date and venue,
	 * aren't listed.
	 *
	 * @since TBD
	 *
	 * @var string[]
	 */
	const ACTION_BLOCKS = array(
		'gatherpress/rsvp',
		'gatherpress/rsvp-form',
		'gatherpress/rsvp-response',
		'gatherpress/rsvp-response-toggle',
		'gatherpress/rsvp-template',
		'gatherpress/rsvp-count',
		'gatherpress/rsvp-guest-count-display',
		'gatherpress/add-to-calendar',
		'gatherpress/online-event',
		'gatherpress/online-event-link',
	);

	/**
	 * The class of a Calendar block's wrapper.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const CALENDAR_CLASS = 'wp-block-gatherpress-calendar';

	/**
	 * Change one block of a projected entry as it renders: nothing to act with, and a trigger that only opens a modal.
	 *
	 * A projected entry says a date is due, and its modal can give the details, but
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
	 * @return string Nothing for an action block, a trigger without link destinations, or else the HTML unchanged.
	 */
	public static function block( string $block_content, array $parsed_block ): string {
		if ( in_array( $parsed_block['blockName'] ?? '', self::action_blocks(), true ) ) {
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
	 * The blocks left out of a projected entry.
	 *
	 * @since TBD
	 *
	 * @return string[] Block names.
	 */
	public static function action_blocks(): array {
		/**
		 * Filters the blocks a calendar leaves out of a repeating event's date past the occurrence index's horizon.
		 *
		 * Such a date has no occurrence yet, so a calendar shows its details
		 * without anything to act on it with. Add a block of your own that
		 * responds to an event's date, saves it or joins it, so it doesn't
		 * show for a date it can't work for. Remove one to show it again.
		 * The default list is the RSVP blocks, Add to Calendar, and the Online
		 * Event blocks.
		 *
		 * @since TBD
		 *
		 * @param string[] $blocks Block names, such as `gatherpress/rsvp`.
		 *
		 * @return string[] Block names.
		 */
		$blocks = (array) apply_filters( 'gatherpress_calendar_projection_action_blocks', self::ACTION_BLOCKS );

		return array_values( array_filter( $blocks, 'is_string' ) );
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
	 * @return bool True for a link a projected entry leaves out.
	 */
	private static function leads_to_event( WP_HTML_Tag_Processor $tags ): bool {
		$href = $tags->get_attribute( 'href' );
		$args = array(
			Modal_Manager::OPEN_QUERY_ARG,
			Dropdown::OPEN_QUERY_ARG,
			Rsvp::ERROR_QUERY_ARG,
			Rsvp::CONFIRMED_QUERY_ARG,
		);

		// The modal manager's links are this page's address, with or without the modal to open, and a fragment.
		return null === $tags->get_attribute( 'data-wp-on--click' )
			&& ! (
				is_string( $href )
				&& remove_query_arg( $args, (string) strtok( $href, '#' ) ) === Utility::get_current_url( $args )
			);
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
