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

use GatherPress\Core\Blocks\Rsvp_Form\Visibility;
use GatherPress\Core\Blocks\Setup;
use GatherPress\Core\Rsvp\Window;
use GatherPress\Core\Utility;
use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

/**
 * Class Window_Date.
 *
 * Organizers write the date as a PHP date format in brackets, such as
 * "RSVPs open on [F j, Y].", anywhere in the text.
 *
 * @since TBD
 */
final class Window_Date {

	/**
	 * Matches text in brackets.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const PLACEHOLDER = '/\[([^\[\]<>]+)\]/';

	/**
	 * Replaces each date format in brackets with when RSVPs open or closed.
	 *
	 * Only text changes, not attributes, scripts or styles.
	 *
	 * @since TBD
	 *
	 * @param string $html   The rendered blocks.
	 * @param Window $window The RSVP window of the event, or of one of its dates.
	 *
	 * @return string The HTML, unchanged when RSVPs are open or the event is canceled.
	 */
	public static function fill( string $html, Window $window ): string {
		return self::replace( $html, $window, false );
	}

	/**
	 * Does the same in an RSVP Form, only inside its blocks set to show in the window's state.
	 *
	 * Elsewhere in a form, short text in brackets such as "[Y/N]" is an answer.
	 *
	 * @since TBD
	 *
	 * @param string $html   The form's rendered blocks.
	 * @param Window $window The RSVP window of the event, or of one of its dates.
	 *
	 * @return string The HTML, unchanged when RSVPs are open or the event is canceled.
	 */
	public static function fill_notices( string $html, Window $window ): string {
		return self::replace( $html, $window, true );
	}

	/**
	 * Replaces the date formats.
	 *
	 * @since TBD
	 *
	 * @param string $html            The HTML.
	 * @param Window $window          The RSVP window.
	 * @param bool   $is_notices_only Whether to leave text outside a form's notices.
	 *
	 * @return string The HTML.
	 */
	private static function replace( string $html, Window $window, bool $is_notices_only ): string {
		if ( ! str_contains( $html, '[' ) || '' === $window->message() ) {
			return $html;
		}

		$tag         = new WP_HTML_Tag_Processor( $html );
		$viewer_time = $window->viewer_time();
		$tooltips    = array();
		$notice      = array();
		$rule        = Visibility::NO_RSVP_RULES[ $window->state() ];

		while ( $tag->next_token() ) {
			$notice = self::track_notice( $tag, $notice, $rule );

			if ( '#text' !== $tag->get_token_type() || ( $is_notices_only && array() === $notice ) ) {
				continue;
			}

			$text   = $tag->get_modifiable_text();
			$filled = (string) preg_replace_callback(
				self::PLACEHOLDER,
				static function ( array $matches ) use ( $window, $viewer_time, &$tooltips ): string {
					if ( ! self::is_format( $matches[1] ) ) {
						return $matches[0];
					}

					$date = $window->format( $matches[1] );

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
	 * Follows whether the processor is inside a block set to show in the window's state.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $tag    The processor, at its current token.
	 * @param string[]              $notice The notice's tag name, once for each one open, or empty outside a notice.
	 * @param string                $rule   The state's visibility rule.
	 *
	 * @return string[] The same, after this token.
	 */
	private static function track_notice( WP_HTML_Tag_Processor $tag, array $notice, string $rule ): array {
		$name = (string) $tag->get_tag();

		if ( '#tag' !== $tag->get_token_type() || WP_HTML_Processor::is_void( $name ) ) {
			return $notice;
		}

		if ( array() !== $notice ) {
			// Only tags of the same name can close it.
			if ( $name === $notice[0] && $tag->is_tag_closer() ) {
				array_pop( $notice );
			} elseif ( $name === $notice[0] ) {
				$notice[] = $name;
			}

			return $notice;
		}

		$visibility = $tag->get_attribute( 'data-gatherpress-rsvp-form-visibility' );
		$visibility = is_string( $visibility ) ? json_decode( $visibility, true ) : null;

		return 'show' === ( $visibility[ $rule ] ?? '' ) ? array( $name ) : array();
	}

	/**
	 * Whether text in brackets is a date format, rather than words.
	 *
	 * Most letters mean something in a date format, so a word such as "date"
	 * would be read as one. A format doesn't run three letters together.
	 *
	 * Keep the same as isDateFormat() in src/helpers/window-date.js.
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
