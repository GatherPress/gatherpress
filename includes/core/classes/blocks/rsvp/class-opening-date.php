<?php
/**
 * Fills in the date in what an event shows before it opens for RSVPs.
 *
 * @package GatherPress\Core\Blocks
 * @since TBD
 */

namespace GatherPress\Core\Blocks\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Setup;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Opening_Date.
 *
 * Organizers write the date as a PHP date format in brackets, such as
 * "RSVPs open on [F j, Y].", anywhere in the text.
 *
 * @since TBD
 */
final class Opening_Date {

	/**
	 * Matches text in brackets.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const PLACEHOLDER = '/\[([^\[\]<>]+)\]/';

	/**
	 * Replaces each date format in brackets with when RSVPs open.
	 *
	 * Only text changes, not attributes, scripts or styles.
	 *
	 * @since TBD
	 *
	 * @param string $html The rendered blocks.
	 * @param Rsvp   $rsvp The event's, or one of its dates', RSVPs.
	 *
	 * @return string The HTML, unchanged when RSVPs are open or the event is canceled.
	 */
	public static function fill( string $html, Rsvp $rsvp ): string {
		if ( ! str_contains( $html, '[' ) || '' === $rsvp->opens_message() ) {
			return $html;
		}

		$tag         = new WP_HTML_Tag_Processor( $html );
		$viewer_time = $rsvp->opens_viewer_time();
		$tooltips    = array();

		while ( $tag->next_token() ) {
			if ( '#text' !== $tag->get_token_type() ) {
				continue;
			}

			$text   = $tag->get_modifiable_text();
			$filled = (string) preg_replace_callback(
				self::PLACEHOLDER,
				static function ( array $matches ) use ( $rsvp, $viewer_time, &$tooltips ): string {
					if ( ! self::is_format( $matches[1] ) ) {
						return $matches[0];
					}

					$date = $rsvp->format_opens_at( $matches[1] );

					if ( array() === $viewer_time || '' === Utility::remove_non_time_format_chars( $matches[1] ) ) {
						return $date;
					}

					// Text can't take markup here, so the tooltip replaces this once the text is in place.
					$key              = sprintf( 'gatherpress-%s', wp_generate_uuid4() );
					$tooltips[ $key ] = Setup::get_instance()->add_viewer_time( esc_html( $date ), $viewer_time );

					return $key;
				},
				$text
			);

			if ( $filled !== $text ) {
				$tag->set_modifiable_text( $filled );
			}
		}

		return strtr( $tag->get_updated_html(), $tooltips );
	}

	/**
	 * Whether text in brackets is a date format, rather than words.
	 *
	 * Most letters mean something in a date format, so a word such as "date"
	 * would be read as one. A format doesn't run three letters together.
	 *
	 * Keep the same as isDateFormat() in src/helpers/opening-date.js.
	 *
	 * @since TBD
	 *
	 * @param string $text The text inside the brackets.
	 *
	 * @return bool True for a date format.
	 */
	private static function is_format( string $text ): bool {
		// A backslash escapes the letter after it, as in "\a\t".
		$codes = (string) preg_replace( '/\\\\./su', ' ', $text );

		return 1 === preg_match( '/[dDjlFmMnYygGhH]/', $codes )
			&& 1 !== preg_match( '/[A-Za-z]{3}|[bCEfJkKqQRVxX]/', $codes );
	}
}
