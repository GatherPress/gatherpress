<?php
/**
 * Finds the occurrences a removed occurrence's RSVPs can move to.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Settings;

/**
 * Class Rsvp_Targets.
 *
 * Works from a list of rules, so the editor's preview, whose rules aren't
 * saved, and the save itself find the same occurrences. Only an upcoming
 * occurrence that takes RSVPs counts: one that isn't canceled, that doesn't
 * have RSVPs turned off, and that starts before the occurrence index's horizon or is the series' first.
 *
 * @since TBD
 */
final class Rsvp_Targets {

	/**
	 * The most occurrences of each rule looked through for the next one that isn't canceled.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const LIMIT = 100;

	/**
	 * The status of each occurrence that has its own, by its recurrence ID in lowercase.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	protected readonly array $own_statuses;

	/**
	 * The event's status, which its other occurrences have.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	protected readonly string $status;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param Rule[] $rules   The schedule after the change.
	 */
	public function __construct( protected readonly int $post_id, protected readonly array $rules ) {
		$this->own_statuses = Occurrence_Status::of_occurrences( $post_id );
		$this->status       = Occurrence_Status::of_series( $post_id );
	}

	/**
	 * The occurrence a choice moves a removed occurrence's RSVPs to.
	 *
	 * @since TBD
	 *
	 * @param Rsvp_Choice $choice  The choice.
	 * @param Occurrence  $removed The removed occurrence.
	 *
	 * @return Occurrence|null The occurrence, or null when the choice moves nothing or the schedule has none.
	 */
	public function find( Rsvp_Choice $choice, Occurrence $removed ): ?Occurrence {
		return match ( $choice ) {
			Rsvp_Choice::NEXT       => $this->next( $removed ),
			Rsvp_Choice::SAME_MONTH => $this->same_month( $removed ),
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
		$from = $removed->start->modify( '+1 second' );

		return $this->open_between( $from, null, self::LIMIT )[0] ?? null;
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
	 * @param DateTimeImmutable      $from  Start of the range. An occurrence that has started isn't included.
	 * @param DateTimeImmutable|null $to    End of the range, exclusive, or null for no end.
	 * @param int                    $limit The most occurrences of each rule to read.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function open_between(
		DateTimeImmutable $from,
		?DateTimeImmutable $to,
		int $limit = PHP_INT_MAX
	): array {
		$from    = max( $from, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		$horizon = Occurrence_Index::get_instance()->horizon();
		$until   = $to ? min( $to, $horizon ) : $horizon;
		$found   = array();
		$firsts  = array();

		foreach ( $this->rules as $rule ) {
			$firsts[] = $rule->first_occurrence( $this->post_id, $this->status );
			$found    = array_merge(
				$found,
				$from < $until ? $rule->starting( $from, $until, $this->post_id, $this->status, $limit ) : array()
			);
		}

		// The series' first occurrence takes RSVPs however far ahead it is.
		usort( $firsts, array( Occurrences::class, 'compare_start' ) );

		$first = $firsts[0] ?? null;

		if ( $first && $first->start >= max( $from, $until ) && ( ! $to || $first->start < $to ) ) {
			$found[] = $first;
		}

		usort( $found, array( Occurrences::class, 'compare_start' ) );

		return array_values(
			array_filter(
				$found,
				fn( Occurrence $occurrence ): bool => $this->takes_rsvps( $occurrence ) && ! $occurrence->with_status(
					$this->own_statuses[ strtolower( $occurrence->recurrence_id ) ] ?? $this->status
				)->is_canceled()
			)
		);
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
		$override = Overrides::get_instance()->published( $this->post_id )[ strtolower( $occurrence->recurrence_id ) ]
			?? null;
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
