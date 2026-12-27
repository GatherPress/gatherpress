<?php
/**
 * Decides which blocks an RSVP Form shows for the state it renders in.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Core\Blocks\Rsvp_Form;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use WP_HTML_Tag_Processor;

/**
 * Class Visibility.
 *
 * Reads a block's gatherpressRsvpFormVisibility rule against the form's
 * state: just submitted, the event has passed, or the event takes no RSVPs.
 *
 * @since 0.37.0
 */
final class Visibility {

	/**
	 * The rule for each state of an event that takes no RSVPs, though it hasn't passed.
	 *
	 * The editor and the form's view script read these from NO_RSVP_RULES in
	 * src/blocks/rsvp-form/visibility.js, so keep the two the same.
	 *
	 * @since TBD
	 * @var array<string, string>
	 */
	const NO_RSVP_RULES = array(
		'canceled'     => 'whenCanceled',
		'not_open_yet' => 'whenNotOpenYet',
		'closed'       => 'whenClosed',
	);

	/**
	 * Class constructor.
	 *
	 * @since 0.37.0
	 *
	 * @param bool   $is_success  Whether the form was successfully submitted.
	 * @param string $event_state Optional. The event's state: `past`, a key of NO_RSVP_RULES, or empty.
	 */
	public function __construct(
		private bool $is_success,
		private string $event_state = ''
	) {}

	/**
	 * The state of an event that takes no RSVPs.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string `canceled`, `not_open_yet`, `closed` or `past`, or empty when the event takes RSVPs.
	 */
	public static function get_event_state( int $post_id ): string {
		$window_state = ( new Rsvp( $post_id ) )->window()->state();

		return match ( true ) {
			( new Event_Status( $post_id ) )->is_canceled() => 'canceled',
			'' !== $window_state                            => $window_state,
			( new Event( $post_id ) )->has_event_past()     => 'past',
			default                                         => '',
		};
	}

	/**
	 * Whether a block with this visibility rule is shown.
	 *
	 * @since 0.37.0
	 *
	 * @param string $visibility_rule The visibility rule as a JSON object.
	 *
	 * @return bool|null True to show, false to hide, null for no change (always visible).
	 */
	public function should_show( string $visibility_rule ): ?bool {
		$visibility = json_decode( $visibility_rule, true );

		if ( ! is_array( $visibility ) ) {
			return null;
		}

		if ( isset( self::NO_RSVP_RULES[ $this->event_state ] ) ) {
			return self::should_show_without_rsvps( $visibility, $this->event_state );
		}

		$is_past    = 'past' === $this->event_state;
		$on_success = $visibility['onSuccess'] ?? '';
		$when_past  = $visibility['whenPast'] ?? '';

		$result = null;

		if ( $is_past && ! empty( $when_past ) ) {
			// When event is past, whenPast takes precedence.
			$result = 'show' === $when_past;
		} elseif ( self::is_notice( $visibility ) ) {
			// A block meant only for an event that takes no RSVPs stays hidden otherwise.
			$result = false;
		} elseif ( ! $is_past && ! empty( $when_past ) && empty( $on_success ) ) {
			// Not past but block has ONLY whenPast: hide-if-set-to-show
			// (it shouldn't appear yet).
			$result = 'show' !== $when_past;
		} elseif ( ! empty( $on_success ) ) {
			// Success: show-if-set-to-show. Not success: hide-if-set-to-show.
			$result = $this->is_success ? ( 'show' === $on_success ) : ( 'show' !== $on_success );
		}

		return $result;
	}

	/**
	 * Whether a form's blocks include a notice for this state that is shown.
	 *
	 * A notice inside a block hidden in this state does not count.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $blocks          The parsed inner blocks.
	 * @param string                           $event_state     A key of NO_RSVP_RULES.
	 * @param bool                             $ancestor_hidden Whether a parent block is hidden.
	 *
	 * @return bool True when a shown block has the state's rule set to show.
	 */
	public static function has_notice( array $blocks, string $event_state, bool $ancestor_hidden = false ): bool {
		foreach ( $blocks as $block ) {
			$visibility  = (array) ( $block['attrs']['metadata']['gatherpressRsvpFormVisibility'] ?? array() );
			$should_show = self::should_show_without_rsvps( $visibility, $event_state );
			$hidden      = $ancestor_hidden || false === $should_show;

			if (
				( ! $hidden && true === $should_show )
				|| self::has_notice( (array) ( $block['innerBlocks'] ?? array() ), $event_state, $hidden )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hides a block, keeping its other styles.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $tag The block's tag.
	 *
	 * @return void
	 */
	public static function hide( WP_HTML_Tag_Processor $tag ): void {
		$styles = $tag->get_attribute( 'style' );

		// A valueless attribute reads back as true. Blocks save their styles without a semicolon at the end, and
		// the browser drops a declaration that follows one without it.
		$styles = is_string( $styles ) ? rtrim( $styles, "; \n\r\t" ) : '';
		$styles = '' === $styles ? '' : $styles . '; ';

		$tag->set_attribute( 'style', $styles . 'display: none;' );
		$tag->set_attribute( 'aria-hidden', 'true' );
	}

	/**
	 * Takes away the hiding a block got for the current post's event.
	 *
	 * Blocks render before their form, which can be set to another event and
	 * then decides again.
	 *
	 * @since TBD
	 *
	 * @param WP_HTML_Tag_Processor $tag The block's tag.
	 *
	 * @return void
	 */
	public static function reset( WP_HTML_Tag_Processor $tag ): void {
		if ( 'true' !== $tag->get_attribute( 'aria-hidden' ) ) {
			return;
		}

		$styles = trim( str_replace( 'display: none;', '', (string) $tag->get_attribute( 'style' ) ) );

		$tag->remove_attribute( 'aria-hidden' );

		if ( '' === $styles ) {
			$tag->remove_attribute( 'style' );
		} else {
			$tag->set_attribute( 'style', $styles );
		}
	}

	/**
	 * Whether a block is only for an event that takes no RSVPs.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $visibility The decoded visibility rule.
	 *
	 * @return bool True when one of those states shows it.
	 */
	private static function is_notice( array $visibility ): bool {
		return in_array( 'show', array_intersect_key( $visibility, array_flip( self::NO_RSVP_RULES ) ), true );
	}

	/**
	 * Whether a block is shown while the event takes no RSVPs.
	 *
	 * The state's own rule decides when it is set. Otherwise a block tied to
	 * the RSVP flow, through onSuccess or whenPast, is hidden, and so is a
	 * notice for another state.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $visibility  The decoded visibility rule.
	 * @param string               $event_state A key of NO_RSVP_RULES.
	 *
	 * @return bool|null True to show, false to hide, null for no change (always visible).
	 */
	private static function should_show_without_rsvps( array $visibility, string $event_state ): ?bool {
		$rule = $visibility[ self::NO_RSVP_RULES[ $event_state ] ] ?? '';

		if ( ! empty( $rule ) ) {
			return 'show' === $rule;
		}

		if (
			! empty( $visibility['onSuccess'] )
			|| ! empty( $visibility['whenPast'] )
			|| self::is_notice( $visibility )
		) {
			return false;
		}

		return null;
	}
}
