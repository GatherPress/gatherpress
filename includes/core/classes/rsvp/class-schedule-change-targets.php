<?php
/**
 * Finds the occurrences a removed occurrence's RSVPs can move to.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Schedule;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Settings;
use WP_Post;

/**
 * Class Schedule_Change_Targets.
 *
 * Works from a list of rules, so the editor's preview, whose rules aren't
 * saved, and the save itself find the same occurrences. Only an upcoming
 * occurrence that takes RSVPs counts: one that isn't canceled, that doesn't
 * have RSVPs turned off, and that starts before the occurrence index's horizon or is the series' first.
 *
 * @since TBD
 */
final class Schedule_Change_Targets {

	/**
	 * The event's published overrides, by the recurrence ID in lowercase each has after the change.
	 *
	 * @since TBD
	 *
	 * @var array<string, WP_Post>
	 */
	protected readonly array $overrides;

	/**
	 * The event's status, which its other occurrences have.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	protected readonly string $status;

	/**
	 * The schedule after the change, with the occurrences that moved on their own at their dates.
	 *
	 * @since TBD
	 *
	 * @var Schedule
	 */
	protected readonly Schedule $schedule;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param Rule[]                $rules   The schedule after the change.
	 * @param array<string, string> $moved   For a change that isn't saved, each moved occurrence's recurrence ID now to
	 *                                       its one after the change, since its override moves with it.
	 */
	public function __construct(
		protected readonly int $post_id,
		array $rules,
		array $moved = array()
	) {
		$this->status    = Occurrence_Status::of_series( $post_id );
		$this->overrides = $this->carried( $moved );
		$this->schedule  = new Schedule(
			$post_id,
			$rules,
			$this->status,
			array_filter(
				array_map(
					static fn( WP_Post $override ): ?array => ( new Move( $override ) )->own(),
					$this->overrides
				)
			)
		);
	}

	/**
	 * The published overrides by the occurrences a change would leave them on, as `Overrides::carry()` does on a save.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $moved Each moved occurrence's old recurrence ID to its new one.
	 *
	 * @return array<string, WP_Post> The overrides, by the new recurrence IDs in lowercase.
	 */
	protected function carried( array $moved ): array {
		$overrides = Overrides::get_instance();
		$moved     = array_map( 'strtolower', array_change_key_case( $moved ) );
		$carried   = array_diff_key( $overrides->published( $this->post_id ), $moved );

		// Drafts too, since each moves with its occurrence. They're left out below.
		foreach ( $moved as $from => $to ) {
			$override = $overrides->find( $this->post_id, $from );

			if ( $override ) {
				$carried[ $to ] = $override;
			}
		}

		return array_filter(
			$carried,
			static fn( WP_Post $override ): bool => Overrides::STATUS === $override->post_status
		);
	}

	/**
	 * The occurrence a choice moves a removed occurrence's RSVPs to.
	 *
	 * @since TBD
	 *
	 * @param Schedule_Change_Choice $choice  The choice.
	 * @param Occurrence             $removed The removed occurrence.
	 *
	 * @return Occurrence|null The occurrence, or null when the choice moves nothing or the schedule has none.
	 */
	public function find( Schedule_Change_Choice $choice, Occurrence $removed ): ?Occurrence {
		return match ( $choice ) {
			Schedule_Change_Choice::NEXT       => $this->next( $removed ),
			Schedule_Change_Choice::SAME_MONTH => $this->same_month( $removed ),
			default                 => null,
		};
	}

	/**
	 * The schedule's first occurrence after a removed one.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $removed The removed occurrence.
	 *
	 * @return Occurrence|null The occurrence, or null when none follows.
	 */
	protected function next( Occurrence $removed ): ?Occurrence {
		$from    = $removed->start->modify( '+1 second' );
		$horizon = Occurrence_Index::get_instance()->horizon();
		$found   = array();

		// A month at a time, since the next one that takes RSVPs is usually near.
		while ( ! $found && $from < $horizon ) {
			$to    = $from->modify( '+1 month' );
			$found = $this->open_between( $from, $to );
			$from  = $to;
		}

		// Past the horizon, only the series' first occurrence takes RSVPs.
		return $found[0] ?? $this->open_between( $from, null )[0] ?? null;
	}

	/**
	 * The schedule's occurrence nearest a removed one, in the same calendar month.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $removed The removed occurrence.
	 *
	 * @return Occurrence|null The occurrence, or null when the month has none.
	 */
	protected function same_month( Occurrence $removed ): ?Occurrence {
		$from    = $removed->start->modify( 'first day of this month' )->setTime( 0, 0 );
		$found   = $this->open_between( $from, $from->modify( '+1 month' ) );
		$moment  = $removed->start->getTimestamp();
		$nearest = null;

		foreach ( $found as $occurrence ) {
			$gap = abs( $occurrence->start->getTimestamp() - $moment );

			if ( null === $nearest || $gap < abs( $nearest->start->getTimestamp() - $moment ) ) {
				$nearest = $occurrence;
			}
		}

		return $nearest;
	}

	/**
	 * The upcoming occurrences that take RSVPs and start in a range, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $from Start of the range. An occurrence that has started isn't included.
	 * @param DateTimeImmutable|null $to   End of the range, exclusive, or null for no end.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function open_between( DateTimeImmutable $from, ?DateTimeImmutable $to ): array {
		$from    = max( $from, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		$horizon = Occurrence_Index::get_instance()->horizon();
		$until   = $to ? min( $to, $horizon ) : $horizon;
		$found   = $from < $until ? $this->schedule->in_range( $from, $until, false ) : array();
		// The series' first occurrence takes RSVPs however far ahead it is.
		$first = $this->schedule->first();

		if ( $first && $first->start >= max( $from, $until ) && ( ! $to || $first->start < $to ) ) {
			$found[] = $first;
		}

		return array_values(
			array_filter(
				$found,
				fn( Occurrence $occurrence ): bool => $this->takes_rsvps( $occurrence )
					&& ! $this->is_canceled( $occurrence )
			)
		);
	}

	/**
	 * Whether an occurrence is canceled, by its own status or else the event's.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return bool True when it's canceled.
	 */
	protected function is_canceled( Occurrence $occurrence ): bool {
		$own = Occurrence_Status::own( $this->overrides[ strtolower( $occurrence->recurrence_id ) ] ?? null );

		return $occurrence->with_status( '' === $own ? $this->status : $own )->is_canceled();
	}

	/**
	 * Whether RSVPs are on for an occurrence, by its own setting or else the event's.
	 *
	 * `Rsvp::is_enabled()` reads the schedule as saved, which doesn't have the occurrences of one being previewed.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return bool True when it takes RSVPs.
	 */
	protected function takes_rsvps( Occurrence $occurrence ): bool {
		$mode     = Settings::get_instance()->get( 'rsvp_mode' );
		$override = $this->overrides[ strtolower( $occurrence->recurrence_id ) ] ?? null;
		$enabled  = 'per_event_disabled' !== $mode;

		if ( ! in_array( $mode, array( 'per_event_enabled', 'per_event_disabled' ), true ) ) {
			return 'disabled' !== $mode;
		}

		foreach ( array( $this->post_id, (int) $override?->ID ) as $id ) {
			if ( $id && metadata_exists( 'post', $id, 'gatherpress_enable_rsvp' ) ) {
				$enabled = '0' !== (string) get_post_meta( $id, 'gatherpress_enable_rsvp', true );
			}
		}

		return $enabled;
	}
}
