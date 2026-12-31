<?php
/**
 * The iCal output of a repeating event.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status;

/**
 * Class Repeating_Vevents.
 *
 * A series is one repeating `VEVENT` for each rule and time of day, so a
 * subscriber sees one series however far ahead it runs. An occurrence canceled
 * on its own is left out of it with an `EXDATE`, and one with other changes is
 * a second `VEVENT` with the same `UID` and a `RECURRENCE-ID`. So is one that a
 * clock change makes longer or shorter than the others, or that starts the
 * second time the clocks show its time. The download of one occurrence is that
 * second `VEVENT` alone, so it doesn't replace the series, or another of its
 * occurrences, in a calendar that has them.
 *
 * @since TBD
 */
final class Repeating_Vevents {

	/**
	 * The series' entries.
	 *
	 * @since TBD
	 *
	 * @var Repeating_Vevent[]
	 */
	private readonly array $entries;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param External $calendar The event's calendar output.
	 */
	public function __construct( private readonly External $calendar ) {
		$this->entries = Repeating_Vevent::all( $calendar->event );
	}

	/**
	 * Whether the event repeats.
	 *
	 * @since TBD
	 *
	 * @return bool True when it has repeat rules.
	 */
	public function exists(): bool {
		return array() !== $this->entries;
	}

	/**
	 * Whether the request is for an iCal or Outlook download, which can hold a whole series.
	 *
	 * The Google and Yahoo endpoints open a form for one date.
	 *
	 * @since TBD
	 *
	 * @return bool True for a download.
	 */
	public static function is_download_request(): bool {
		return in_array( get_query_var( Setup::QUERY_VAR ), array( Setup::ICAL_SLUG, Setup::OUTLOOK_SLUG ), true );
	}

	/**
	 * The `VEVENT` blocks of the whole series.
	 *
	 * @since TBD
	 *
	 * @return string The blocks.
	 */
	public function get_vevents(): string {
		$vevents                  = array();
		list( $excluded, $owned ) = $this->changes();

		$single = array_filter( $this->entries, static fn( Repeating_Vevent $entry ): bool => ! $entry->repeats );
		$first  = array_map( static fn( Repeating_Vevent $entry ): string => $entry->first_id(), $single );
		// All at once, since each look reads every occurrence's changes.
		$found = $this->calendar->event->occurrences()->find_all( array_merge( $first, ...$owned ) );

		foreach ( $this->entries as $index => $entry ) {
			$vevents[] = $entry->repeats
				? $this->calendar->get_vevent(
					$entry->date_lines( $excluded[ $index ] ?? array() ),
					$entry->uid,
					$this->rule_venue( $entry->rule )
				)
				: $this->get_own_vevent( $found[ $first[ $index ] ] ?? null );

			foreach ( $owned[ $index ] ?? array() as $recurrence_id ) {
				$vevents[] = $this->get_own_vevent( $found[ $recurrence_id ] ?? null );
			}
		}

		return implode( "\r\n", array_filter( $vevents ) );
	}

	/**
	 * The `VEVENT` block of the occurrence being shown.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $shown The occurrence, keyed by `Current::FIELDS`.
	 *
	 * @return string The block, or an empty string when no rule makes the occurrence.
	 */
	public function get_occurrence_vevent( array $shown ): string {
		foreach ( $this->entries as $entry ) {
			$instance = $entry->instance( $shown['recurrence_id'] );

			if ( null === $instance ) {
				continue;
			}

			$lines = self::shown_date_lines( $shown, $entry->rule->timezone );

			// One date that doesn't repeat has no series to be told apart from.
			if ( $entry->repeats ) {
				$lines[] = ( new Timezone( $entry->rule->timezone ) )->line( 'RECURRENCE-ID', $instance );
			}

			return $this->calendar->get_vevent( $lines, $entry->uid );
		}

		return '';
	}

	/**
	 * What the occurrences with changes of their own do to each entry.
	 *
	 * One that a clock change makes longer or shorter, or that starts in the second of a repeated hour, counts as
	 * changed, since a repeating entry can't say so.
	 *
	 * When two rules make the same occurrence, it belongs to the first entry, and the others leave it out.
	 *
	 * @since TBD
	 *
	 * @return array{0: array<int, string[]>, 1: array<int, string[]>} By the entry's index, the local starts it leaves
	 *                                                                 out, and the recurrence IDs of the occurrences
	 *                                                                 that get a `VEVENT` of their own.
	 */
	private function changes(): array {
		$post_id  = (int) ( $this->calendar->event->post->ID ?? 0 );
		$statuses = Occurrence_Status::of_occurrences( $post_id );
		$excluded = array();
		$owned    = array();
		$shifted  = array_map(
			static fn( Repeating_Vevent $entry ): array => $entry->clock_change_ids(),
			$this->entries
		);
		$slugs    = array_unique(
			array_merge(
				array_keys( Occurrence_Overrides::get_instance()->published( $post_id ) ),
				array_map( 'strtolower', array_merge( ...$shifted ) )
			)
		);

		foreach ( $slugs as $slug ) {
			// The slug is the recurrence ID in lowercase.
			$recurrence_id = strtoupper( (string) $slug );
			$is_left_out   = Status::STATUS_CANCELED === ( $statuses[ $slug ] ?? '' );
			$is_owned      = false;

			foreach ( $this->entries as $index => $entry ) {
				$instance = $entry->instance( $recurrence_id );

				if ( null === $instance ) {
					continue;
				}

				if ( $entry->repeats && ( $is_left_out || $is_owned ) ) {
					$excluded[ $index ][] = $instance;
				} elseif ( $entry->repeats ) {
					$owned[ $index ][] = $recurrence_id;
				}

				$is_owned = true;
			}
		}

		return array( $excluded, $owned );
	}

	/**
	 * The `VEVENT` block of one occurrence, with its own details and dates.
	 *
	 * @since TBD
	 *
	 * @param Occurrence|null $occurrence The occurrence, or null when the event doesn't have it.
	 *
	 * @return string The block, or an empty string without an occurrence.
	 */
	private function get_own_vevent( ?Occurrence $occurrence ): string {
		if ( ! $occurrence ) {
			return '';
		}

		return (string) Current_Occurrence::get_instance()->with(
			$occurrence->series_post_id,
			$occurrence,
			fn(): string => $this->get_occurrence_vevent( Current_Occurrence::from_occurrence( $occurrence ) )
		);
	}

	/**
	 * The venue a rule sets for its occurrences.
	 *
	 * A venue is read for an occurrence, so this reads it for one without
	 * changes, which could have a venue of its own.
	 *
	 * @since TBD
	 *
	 * @param Rule $rule The rule.
	 *
	 * @return array<string, string>|null The venue's public information, or null when the rule follows the event's.
	 */
	private function rule_venue( Rule $rule ): ?array {
		if ( 0 === $rule->venue ) {
			return null;
		}

		$event     = $this->calendar->event;
		$post_id   = (int) ( $event->post->ID ?? 0 );
		$overrides = Occurrence_Overrides::get_instance()->published( $post_id );

		// One more than have changes, so one of them has none, unless they all do, and then no date shows this.
		$occurrences = $rule->starting(
			$rule->starts_on->modify( '-1 day' ),
			new DateTimeImmutable( '9999-12-31', new DateTimeZone( 'UTC' ) ),
			$post_id,
			Status::STATUS_SCHEDULED,
			count( $overrides ) + 1
		);
		$unchanged   = array_filter(
			$occurrences,
			static fn( Occurrence $occurrence ): bool => ! isset(
				$overrides[ strtolower( $occurrence->recurrence_id ) ]
			)
		);

		return Current_Occurrence::get_instance()->with(
			$post_id,
			reset( $unchanged ) ? reset( $unchanged ) : null,
			array( $event, 'get_public_venue_information' )
		);
	}

	/**
	 * The start and end lines of the occurrence being shown.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $shown The occurrence, keyed by `Current::FIELDS`.
	 * @param DateTimeZone          $zone  The time zone its rule is in.
	 *
	 * @return string[] The content lines.
	 */
	private static function shown_date_lines( array $shown, DateTimeZone $zone ): array {
		$timezone = new Timezone( $zone );
		$utc      = new DateTimeZone( 'UTC' );
		$start    = ( new DateTimeImmutable( $shown['datetime_start_gmt'], $utc ) )->setTimezone( $zone );
		$end      = ( new DateTimeImmutable( $shown['datetime_end_gmt'], $utc ) )->setTimezone( $zone );

		if ( Current_Occurrence::is_all_day_recurrence_id( $shown['recurrence_id'] ) ) {
			return array(
				$timezone->line( 'DTSTART', $start->format( 'Ymd' ) ),
				// It lasts until 23:59:59, and its end in iCal is the day after.
				$timezone->line( 'DTEND', $end->modify( '+1 day' )->format( 'Ymd' ) ),
			);
		}

		return array(
			$timezone->start_line( $start ),
			$timezone->end_line( $start, $end ),
		);
	}
}
