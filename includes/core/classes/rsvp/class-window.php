<?php
/**
 * When an event, or one of its occurrences, takes RSVPs.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Closure;
use DateTimeImmutable;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Occurrence;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\User;

/**
 * Class Window.
 *
 * An event can open for RSVPs a while before it starts, and close a while
 * before it starts: a number of hours, to the minute, or of days or weeks,
 * from the beginning of the opening day to the end of the closing day in the
 * event's timezone. Each occurrence of a repeating event has its own window. Events
 * still show everywhere; only new RSVPs are held back.
 *
 * A window is read once, so its state, date and message always agree. Get a
 * current one from `Rsvp::window()`.
 *
 * @since TBD
 */
final class Window {

	/**
	 * The state before RSVPs open.
	 *
	 * @since TBD
	 * @var string
	 */
	public const NOT_OPEN_YET = 'not_open_yet';

	/**
	 * The state from when RSVPs close until the event ends.
	 *
	 * @since TBD
	 * @var string
	 */
	public const CLOSED = 'closed';

	/**
	 * The window's state: one of the constants above, or empty while RSVPs are open or the event is over.
	 *
	 * @since TBD
	 * @var string
	 */
	private string $state = '';

	/**
	 * When RSVPs open, before they do, or closed, once they have.
	 *
	 * @since TBD
	 * @var DateTimeImmutable|null
	 */
	private ?DateTimeImmutable $moment = null;

	/**
	 * How long before the event that moment is.
	 *
	 * @since TBD
	 * @var Window_Offset|null
	 */
	private ?Window_Offset $offset = null;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int                $post_id    The event's post ID.
	 * @param Occurrence|null    $occurrence The event's date, or null for an event without one or that takes no RSVPs.
	 * @param bool               $is_date    Whether it's one occurrence of a repeating event.
	 * @param Window_Offset|null $opens      How long before the event RSVPs open, or null for once it's published.
	 * @param Window_Offset|null $closes     How long before the event RSVPs close, or null for when it ends.
	 * @param Closure            $on_occurrence    Runs a callback with that occurrence as the event's current one.
	 */
	public function __construct(
		private readonly int $post_id,
		?Occurrence $occurrence,
		private readonly bool $is_date,
		?Window_Offset $opens,
		?Window_Offset $closes,
		private readonly Closure $on_occurrence
	) {
		$now = time();

		if ( null === $occurrence || $occurrence->end->getTimestamp() < $now ) {
			return;
		}

		$opens_at  = $opens?->opening( $occurrence->start );
		$closes_at = $closes?->closing( $occurrence->start );

		// Closed comes first: RSVPs set to close before they open never do.
		if ( null !== $closes_at && $closes_at->getTimestamp() <= $now ) {
			$this->state  = self::CLOSED;
			$this->moment = $closes_at;
			$this->offset = $closes;
		} elseif ( null !== $opens_at && $opens_at->getTimestamp() > $now ) {
			$this->state  = self::NOT_OPEN_YET;
			$this->moment = $opens_at;
			$this->offset = $opens;
		}
	}

	/**
	 * Why the event, or its occurrence, takes no new RSVPs.
	 *
	 * Doesn't ask whether the event is canceled.
	 *
	 * @since TBD
	 *
	 * @return string `not_open_yet` or `closed`, or empty when its window isn't what holds them back.
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * When RSVPs open, before they do, or closed, once they have.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable|null The moment, in the event's timezone, or null while RSVPs are open.
	 */
	public function moment(): ?DateTimeImmutable {
		return $this->moment;
	}

	/**
	 * The message for an event, or an occurrence, that takes no new RSVPs now.
	 *
	 * Names the day, and the time too when RSVPs open or close at a time of day.
	 *
	 * @since TBD
	 *
	 * @return string The message saying when RSVPs open or closed, or empty when they're open or the event is canceled.
	 */
	public function message(): string {
		$settings = Settings::get_instance();
		/** This filter is documented in includes/core/classes/event/class-event.php */
		$format = (string) apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) );
		$when   = $this->format( $format );

		// The RSVP Form's handlers refuse while there is a message, so a format that shows nothing still gives one.
		if ( '' === trim( $when ) ) {
			$when = $this->format( 'F j, Y' );
		}

		if ( '' === $when ) {
			return '';
		}

		if ( $this->offset?->is_exact() ) {
			/** This filter is documented in includes/core/classes/event/class-event.php */
			$format = (string) apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) );
			$when   = sprintf(
				/* translators: %1$s: A date. %2$s: A time. */
				__( '%1$s at %2$s', 'gatherpress' ),
				$when,
				$this->format( $format )
			);
		}

		if ( self::CLOSED === $this->state ) {
			$message = $this->is_date
				/* translators: %s: An occurrence, or a date and time. */
				? __( 'RSVPs for this occurrence closed on %s.', 'gatherpress' )
				/* translators: %s: An occurrence, or a date and time. */
				: __( 'RSVPs closed on %s.', 'gatherpress' );
		} else {
			$message = $this->is_date
				/* translators: %s: An occurrence, or a date and time. */
				? __( 'RSVPs for this occurrence open on %s.', 'gatherpress' )
				/* translators: %s: An occurrence, or a date and time. */
				: __( 'RSVPs open on %s.', 'gatherpress' );
		}

		return sprintf( $message, $when );
	}

	/**
	 * What to tell someone about to give up their place, which they can't take back now.
	 *
	 * @since TBD
	 *
	 * @return string The warning.
	 */
	public function cancel_warning(): string {
		$warning = self::CLOSED === $this->state
			/* translators: %s: When RSVPs closed, such as "RSVPs closed on December 29.". */
			? __( '%s If you cancel now, you can\'t RSVP again.', 'gatherpress' )
			/* translators: %s: When RSVPs open, such as "RSVPs open on December 29.". */
			: __( '%s If you cancel now, you can\'t RSVP again until then.', 'gatherpress' );

		return sprintf( $warning, $this->message() );
	}

	/**
	 * When RSVPs open or closed, in a date format.
	 *
	 * In the event's timezone. At a time of day, it's in the viewer's
	 * timezone when they set one, and names the timezone after the time when
	 * the event's date does. When it's a whole day, a format with an occurrence and
	 * a time gives only the occurrence.
	 *
	 * @since TBD
	 *
	 * @param string $format A PHP date format.
	 *
	 * @return string The date, or empty when RSVPs are open or the event is canceled.
	 */
	public function format( string $format ): string {
		$post_id = $this->post_id;

		if (
			null === $this->offset
			|| null === $this->moment
			|| ( $this->on_occurrence )( static fn(): bool => ( new Event_Status( $post_id ) )->is_canceled() )
		) {
			return '';
		}

		$zone = $this->moment->getTimezone();

		return (string) wp_date(
			$this->offset->display_format( $format, $this->shows_timezone() ),
			$this->moment->getTimestamp(),
			$this->offset->is_exact() ? Occurrence::viewer_timezone( $zone ) : $zone
		);
	}

	/**
	 * What the browser needs to add when RSVPs open or closed in the viewer's own timezone.
	 *
	 * Follows the Event Date block: only for a time of day that names its
	 * timezone, when the site shows viewers their time, and not when a saved
	 * timezone already converts the message.
	 *
	 * @since TBD
	 *
	 * @return array<string, string> The context for the Event Date block's view script, or empty for nothing to add.
	 */
	public function viewer_time(): array {
		if (
			null === $this->moment
			|| ! $this->offset?->is_exact()
			|| ! Settings::get_instance()->get( 'show_viewer_timezone' )
			|| ! $this->shows_timezone()
			|| '' !== User::get_instance()->get_saved_timezone()
		) {
			return array();
		}

		return array(
			'startGmt'      => gmdate( 'Y-m-d H:i:s', $this->moment->getTimestamp() ),
			'endGmt'        => '',
			'eventTimezone' => $this->moment->getTimezone()->getName(),
			/* translators: %s: event start in the viewer's timezone. */
			'singleFormat'  => __( '%s your time', 'gatherpress' ),
		);
	}

	/**
	 * Writes the site's default window to a new event that has none.
	 *
	 * Stored on the event rather than read live, so changing the site's
	 * default never opens or closes RSVPs on an event that already exists.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	public static function initialize( int $post_id ): void {
		$settings = Settings::get_instance();
		$defaults = array(
			Rsvp::OPENS_BEFORE_META  => Window_Offset::sanitize(
				array(
					'amount' => $settings->get( 'rsvp_opens_before' ),
					'unit'   => $settings->get( 'rsvp_opens_unit' ),
				)
			),
			Rsvp::CLOSES_BEFORE_META => Window_Offset::sanitize(
				array(
					'amount' => $settings->get( 'rsvp_closes_before' ),
					'unit'   => $settings->get( 'rsvp_closes_unit' ),
				),
				0
			),
		);

		foreach ( $defaults as $meta_key => $offset ) {
			// Its registered default hides from get_post_meta() that the meta was never set.
			if (
				'' !== $offset
				&& registered_meta_key_exists( 'post', $meta_key, (string) get_post_type( $post_id ) )
				&& ! metadata_exists( 'post', $post_id, $meta_key )
			) {
				update_post_meta( $post_id, $meta_key, $offset );
			}
		}
	}

	/**
	 * Whether the event, on this window's occurrence, names the timezone of its times.
	 *
	 * @since TBD
	 *
	 * @return bool True when the timezone is shown.
	 */
	private function shows_timezone(): bool {
		$post_id = $this->post_id;

		return (bool) ( $this->on_occurrence )( static fn(): bool => ( new Event( $post_id ) )->shows_timezone() );
	}
}
