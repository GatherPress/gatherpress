<?php
/**
 * Works out the occurrences of an event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Utility;
use WP_Post;

/**
 * Class Occurrences.
 *
 * The one place callers ask for an event's occurrences, through `Event::occurrences()`.
 * Every event is a series of one today, read from its saved dates. Repeat
 * rules plug in later through the filters here, so callers don't change when
 * they do.
 *
 * @since TBD
 */
final class Occurrences {

	/**
	 * Recurrence ID format for an occurrence with a time: its local start, as
	 * an RFC 5545 `RECURRENCE-ID`.
	 *
	 * @since TBD
	 * @var string
	 */
	const KEY_FORMAT = 'Ymd\THis';

	/**
	 * Recurrence ID format for an all-day occurrence: its local date.
	 *
	 * @since TBD
	 * @var string
	 */
	const ALL_DAY_KEY_FORMAT = 'Ymd';

	/**
	 * The widest UTC offset a timezone can have, in hours.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_UTC_OFFSET_HOURS = 14;

	/**
	 * Most occurrences one range returns.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_OCCURRENCES = 1000;

	/**
	 * The event's one occurrence without repeat rules, once worked out.
	 *
	 * False until it is, and null if the event has no start.
	 *
	 * @since TBD
	 * @var Occurrence|false|null
	 */
	protected Occurrence|false|null $single = false;

	/**
	 * The event's valid repeat rules, once read.
	 *
	 * @since TBD
	 * @var Rule[]|null
	 */
	protected ?array $rules = null;

	/**
	 * Build the occurrences of an event.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 */
	public function __construct( protected readonly Event $event ) {}

	/**
	 * The recurrence ID of an occurrence, which identifies it within its series.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $start   The occurrence's start, in the event's timezone.
	 * @param bool              $is_all_day Whether the occurrence lasts all day.
	 *
	 * @return string The recurrence ID, such as `20261211T200000`, or `20261211` for an all-day occurrence.
	 */
	public static function recurrence_id( DateTimeInterface $start, bool $is_all_day = false ): string {
		return $start->format( $is_all_day ? self::ALL_DAY_KEY_FORMAT : self::KEY_FORMAT );
	}

	/**
	 * The event's occurrences that overlap a range, in start order.
	 *
	 * A range with more occurrences than `MAX_OCCURRENCES`, or than one rule's
	 * `Rule::MAX_DATES`, returns the earliest ones, so callers paging through
	 * a long series should ask for shorter ranges.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from Start of the range.
	 * @param DateTimeInterface $to   End of the range, exclusive.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	public function in_range( DateTimeInterface $from, DateTimeInterface $to ): array {
		return $this->collect( $from, $to, true );
	}

	/**
	 * The event's occurrences that start in a range, in start order.
	 *
	 * Unlike `in_range()`, an occurrence that started earlier and still runs
	 * isn't included, so a caller paging by start always moves forward. A
	 * range with more starts than `MAX_OCCURRENCES` returns the earliest.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from Start of the range.
	 * @param DateTimeInterface $to   End of the range, exclusive.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	public function starting_in( DateTimeInterface $from, DateTimeInterface $to ): array {
		return $this->collect( $from, $to, false );
	}

	/**
	 * The event's occurrences in a range, by overlap or by start, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from        Start of the range.
	 * @param DateTimeInterface $to          End of the range, exclusive.
	 * @param bool              $overlapping True for those that overlap the range, false for those that start in it.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function collect( DateTimeInterface $from, DateTimeInterface $to, bool $overlapping ): array {
		if ( $this->rules() ) {
			$occurrences = $this->with_own_statuses( $this->schedule()->in_range( $from, $to, $overlapping ) );
		} else {
			$single      = $this->single();
			$reaches     = $single && ( $overlapping ? $single->end >= $from : $single->start >= $from );
			$occurrences = ( $reaches && $single->start < $to ) ? array( $single ) : array();
		}

		/**
		 * Lets repeat rules supply an event's occurrences within a range.
		 *
		 * Calendars, lists and feeds ask for occurrences through here, so a plugin that
		 * expands repeat rules returns each occurrence in the range as an occurrence.
		 *
		 * @since TBD
		 *
		 * @param Occurrence[]      $occurrences The occurrences. Without repeat rules, the event's one occurrence
		 *                                       if it overlaps the range.
		 * @param int               $post_id     The event post ID.
		 * @param DateTimeInterface $from        Start of the range.
		 * @param DateTimeInterface $to          End of the range, exclusive.
		 *
		 * @return Occurrence[] The occurrences that overlap the range.
		 */
		$occurrences = apply_filters( 'gatherpress_event_occurrences', $occurrences, $this->post_id(), $from, $to );

		if ( ! $overlapping ) {
			// The filter returns overlapping occurrences, so keep only those starting in the range.
			$starts_in   = static fn( Occurrence $occurrence ): bool => $occurrence->start >= $from;
			$occurrences = array_filter( $occurrences, $starts_in );
		}

		usort( $occurrences, array( self::class, 'compare_start' ) );

		return $occurrences;
	}

	/**
	 * Whether the occurrence index holds an occurrence of the event: it starts before the horizon, or it is the saved
	 * date.
	 *
	 * The saved date is a series' first occurrence, unless one of them moved,
	 * and an event that doesn't repeat has no other, so the first is indexed
	 * however far ahead it is.
	 * An occurrence the index doesn't hold has no row yet: a calendar can
	 * say it is due, and nothing can act on it.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $start When the occurrence starts.
	 *
	 * @return bool True for an occurrence the index holds, or will once the event is indexed.
	 */
	public function is_indexed( DateTimeInterface $start ): bool {
		return $start < Index::get_instance()->horizon()
			|| $this->first_start()?->getTimestamp() === $start->getTimestamp();
	}

	/**
	 * When the event's first occurrence starts.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable|null The start: the event's saved one, unless an occurrence moved. Null if the event
	 *                                has no start.
	 */
	public function first_start(): ?DateTimeImmutable {
		$first = $this->moved() ? $this->schedule()->first() : null;
		$saved = $this->event->get_saved_datetime()['datetime_start_gmt'];

		return $first->start ?? ( '' === $saved ? null : new DateTimeImmutable( $saved, new DateTimeZone( 'UTC' ) ) );
	}

	/**
	 * The occurrences that moved on their own, at their new dates.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, Occurrence> The occurrences, by recurrence ID in lowercase.
	 */
	public function moved(): array {
		return $this->schedule()->moved();
	}

	/**
	 * Whether the event repeats, or stopped, which put back its first occurrence after that had moved.
	 *
	 * @since TBD
	 *
	 * @return bool True when it does, or when the one occurrence it has left had dates of its own.
	 */
	public function has_moves_to_report(): bool {
		$left = $this->rules() ? null : $this->primary();

		return ! $left
			|| isset( Move::of_occurrences( $left->series_post_id )[ strtolower( $left->recurrence_id ) ] );
	}

	/**
	 * The occurrence a page shows, at the date the page shows it.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID, from the URL.
	 *
	 * @return Occurrence|null The occurrence, or null if the event doesn't have it. A preview shows the date a draft
	 *                         moves it to.
	 */
	public function shown( string $recurrence_id ): ?Occurrence {
		$occurrence = $this->find( $recurrence_id );
		$override   = $occurrence && is_preview()
			? Overrides::get_instance()->find( $occurrence->series_post_id, $recurrence_id )
			: null;
		$draft      = $override ? Editor::get_instance()->shown( $override ) : null;
		$dates      = $draft ? ( new Move( $draft ) )->own() : null;

		return $occurrence && $dates ? $occurrence->moved_to( $dates ) : $occurrence;
	}

	/**
	 * The occurrence that moved on its own from a local day.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $day The day, at midnight UTC.
	 *
	 * @return Occurrence|null The occurrence, the first of several, or null if none did.
	 */
	public function moved_from( DateTimeInterface $day ): ?Occurrence {
		$date = $day->format( 'Ymd' );
		$from = array_filter(
			$this->moved(),
			// The recurrence ID keeps the date the schedule gives it.
			static fn( Occurrence $occurrence ): bool => str_starts_with( $occurrence->recurrence_id, $date )
		);

		return Schedule::merge( $from )[0] ?? null;
	}

	/**
	 * One of a repeating event's occurrences at the date its schedule gives it, even when it moved.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return Occurrence|null The occurrence, or null if the schedule has none with that recurrence ID.
	 */
	public function scheduled( string $recurrence_id ): ?Occurrence {
		// Without the moves, which don't matter here and take a read each.
		$schedule = new Schedule( $this->post_id(), $this->rules(), $this->status(), array() );

		return $schedule->scheduled( $recurrence_id );
	}

	/**
	 * The last occurrence of each of the event's rules that ended before a moment, and every moved one that did.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return Occurrence[] The occurrences, in start order.
	 */
	public function last_ended( DateTimeImmutable $moment ): array {
		return $this->schedule()->last_ended( $moment );
	}

	/**
	 * One of the event's occurrences, by its recurrence ID.
	 *
	 * Saved rules can't give two occurrences one recurrence ID, since `Rules`
	 * refuses them. For rows stored another way, such as by an import, the
	 * earlier one is returned.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return Occurrence|null The occurrence, or null if the event has none with that recurrence ID.
	 */
	public function find( string $recurrence_id ): ?Occurrence {
		return $this->find_all( array( $recurrence_id ) )[ $recurrence_id ] ?? null;
	}

	/**
	 * Several of the event's occurrences, by their recurrence IDs.
	 *
	 * Reads what each occurrence changes once, where `find()` reads it for every recurrence ID.
	 *
	 * @since TBD
	 *
	 * @param string[] $recurrence_ids The occurrences' recurrence IDs.
	 *
	 * @return array<int|string, Occurrence> The occurrences by recurrence ID, without those the event doesn't have.
	 */
	public function find_all( array $recurrence_ids ): array {
		$schedule = $this->rules() ? $this->schedule() : null;
		$single   = $schedule ? null : $this->single();
		$found    = array();

		foreach ( $recurrence_ids as $recurrence_id ) {
			$found[ $recurrence_id ] = $schedule
				? $schedule->find( $recurrence_id )
				: ( $single?->recurrence_id === $recurrence_id ? $single : null );
		}

		// Without rules, the event's own status is the occurrence's.
		$known = $schedule ? $this->with_own_statuses( array_filter( $found ) ) : array_filter( $found );
		$found = array();

		foreach ( $recurrence_ids as $recurrence_id ) {
			$occurrence = $known[ $recurrence_id ] ?? null;

			/**
			 * Lets repeat rules supply the occurrence for a recurrence ID.
			 *
			 * Per-occurrence pages and RSVPs look an occurrence up by its recurrence ID, so a plugin
			 * that expands repeat rules returns the occurrence that ID names. For an occurrence moved
			 * on its own, that is the start its schedule gives it, not the new start its URL key has.
			 * A URL key is tried as a recurrence ID first, so return the value unchanged for an ID
			 * the plugin doesn't know.
			 *
			 * @since TBD
			 *
			 * @param Occurrence|null $occurrence    The occurrence. Without repeat rules, the event's one
			 *                                       occurrence if its recurrence ID matches.
			 * @param int             $post_id       The event post ID.
			 * @param string          $recurrence_id The occurrence's recurrence ID.
			 *
			 * @return Occurrence|null The occurrence, or null if the event has none with that recurrence ID.
			 */
			$occurrence = apply_filters(
				'gatherpress_event_occurrence_by_recurrence_id',
				$occurrence,
				$this->post_id(),
				$recurrence_id
			);

			if ( $occurrence instanceof Occurrence ) {
				$found[ $recurrence_id ] = $occurrence;
			}
		}

		return $found;
	}

	/**
	 * The series' primary occurrence, the one it shows by default.
	 *
	 * That is the first occurrence that has not ended, preferring one that is
	 * not canceled, or the last occurrence when all have ended.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The occurrence, or null if the event has none.
	 */
	public function primary(): ?Occurrence {
		$occurrence = $this->rules() ? $this->primary_from_rules() : $this->single();

		/**
		 * Lets repeat rules pick a series' primary occurrence.
		 *
		 * The event page and lists show this occurrence for a series, so a plugin that
		 * expands repeat rules returns the next occurrence that has not ended.
		 *
		 * @since TBD
		 *
		 * @param Occurrence|null $occurrence The occurrence. Without repeat rules, the event's one occurrence.
		 * @param int             $post_id    The event post ID.
		 *
		 * @return Occurrence|null The primary occurrence, or null if the event has none.
		 */
		$occurrence = apply_filters( 'gatherpress_event_occurrence_primary', $occurrence, $this->post_id() );

		return $occurrence instanceof Occurrence ? $occurrence : null;
	}

	/**
	 * The series' first occurrence going ahead that hasn't ended by a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $from The moment.
	 *
	 * @return Occurrence|null The occurrence, or null if every one left is canceled, or the event doesn't repeat.
	 */
	public function next_active_from( DateTimeImmutable $from ): ?Occurrence {
		$active = $this->next_active( $from );

		return $active ? $this->with_own_statuses( array( $active ) )[0] : null;
	}

	/**
	 * The series' first occurrence, canceled or not, that starts after a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return Occurrence|null The occurrence, or null if none starts later, or the event doesn't repeat.
	 */
	public function next_start( DateTimeImmutable $moment ): ?Occurrence {
		return $this->schedule()->next_start( $moment );
	}

	/**
	 * The series' occurrence, canceled or not, that ends first among those that haven't ended by a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return Occurrence|null The occurrence, or null if every one has ended, or the event doesn't repeat.
	 */
	public function next_end( DateTimeImmutable $moment ): ?Occurrence {
		return $this->schedule()->next_end( $moment );
	}

	/**
	 * The first of the event's occurrences that starts on a date.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $day The date, as a local date in the event's timezone.
	 *
	 * @return Occurrence|null The occurrence, or null if none starts on that date.
	 */
	public function on_day( DateTimeInterface $day ): ?Occurrence {
		$date   = $day->format( self::ALL_DAY_KEY_FORMAT );
		$utc    = new DateTimeZone( 'UTC' );
		$offset = sprintf( '%d hours', self::MAX_UTC_OFFSET_HOURS );

		// Widen the range by the largest UTC offset so the occurrence is covered in any timezone.
		$from = ( new DateTimeImmutable( $day->format( 'Y-m-d' ), $utc ) )->modify( '-' . $offset );
		$to   = ( new DateTimeImmutable( $day->format( 'Y-m-d' ), $utc ) )->modify( '+1 day +' . $offset );

		// By start, so occurrences that started earlier and still run can't fill the cap.
		foreach ( $this->starting_in( $from, $to ) as $occurrence ) {
			// The start, not the recurrence ID: a moved occurrence keeps its original ID.
			if ( $occurrence->start->format( self::ALL_DAY_KEY_FORMAT ) === $date ) {
				return $occurrence;
			}
		}

		return null;
	}

	/**
	 * The event's post ID.
	 *
	 * @since TBD
	 *
	 * @return int The post ID, or 0 if the post is not an event.
	 */
	protected function post_id(): int {
		return $this->event->post->ID ?? 0;
	}

	/**
	 * The primary occurrence of a series with rules.
	 *
	 * The earliest occurrence that hasn't ended and isn't canceled, or the
	 * earliest that hasn't ended when every one is canceled, or the latest
	 * when every occurrence has ended.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable|null $now The moment to look from. Defaults to now.
	 *
	 * @return Occurrence|null The occurrence, or null if the rules produce none.
	 *
	 * @throws Exception If an occurrence cannot be built.
	 */
	protected function primary_from_rules( ?DateTimeImmutable $now = null ): ?Occurrence {
		$now      = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$schedule = $this->schedule();
		$primary  = $this->next_active( $now ) ?? $schedule->next( $now );

		if ( ! $primary ) {
			$ended   = $schedule->last_ended( $now );
			$primary = end( $ended );
		}

		return $primary ? $this->with_own_statuses( array( $primary ) )[0] : null;
	}

	/**
	 * The first occurrence that hasn't ended and isn't canceled.
	 *
	 * In a canceled series, that's one that sets another status.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now The moment to look from.
	 *
	 * @return Occurrence|null The occurrence, or null if every one left is canceled.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	protected function next_active( DateTimeImmutable $now ): ?Occurrence {
		$statuses = Status::of_occurrences( $this->post_id() );
		$canceled = array_filter( $statuses, static fn( string $own ): bool => Event_Status::STATUS_CANCELED === $own );
		$schedule = $this->schedule();

		if ( Event_Status::STATUS_CANCELED !== $this->status() ) {
			return $schedule->next( $now, array_map( 'strval', array_keys( $canceled ) ) );
		}

		$kept = array_map(
			static fn( int|string $key ): ?Occurrence => $schedule->find( strtoupper( (string) $key ) ),
			array_keys( array_diff_key( $statuses, $canceled ) )
		);
		$kept = array_filter(
			$kept,
			static fn( ?Occurrence $occurrence ): bool => $occurrence && $occurrence->end >= $now
		);

		return Schedule::merge( $kept )[0] ?? null;
	}

	/**
	 * Occurrences with the status each one sets for itself, such as canceled.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences, with the event's status.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function with_own_statuses( array $occurrences ): array {
		$statuses = $occurrences ? Status::of_occurrences( $this->post_id() ) : array();

		if ( ! $statuses ) {
			return $occurrences;
		}

		return array_map(
			static fn( Occurrence $occurrence ): Occurrence => $occurrence->with_status(
				$statuses[ strtolower( $occurrence->recurrence_id ) ] ?? $occurrence->status
			),
			$occurrences
		);
	}

	/**
	 * Compare two occurrences by start, for sorting.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $a An occurrence.
	 * @param Occurrence $b Another occurrence.
	 *
	 * @return int Negative, zero or positive as `$a` starts before, with or after `$b`.
	 */
	public static function compare_start( Occurrence $a, Occurrence $b ): int {
		return $a->start <=> $b->start;
	}

	/**
	 * The event's valid repeat rules, read once per instance.
	 *
	 * @since TBD
	 *
	 * @return Rule[] The rules, empty when the event doesn't repeat.
	 */
	protected function rules(): array {
		$this->rules ??= $this->event->rules()->all();

		return $this->rules;
	}

	/**
	 * The event's rules with the occurrences that moved, read fresh, since a move can be saved between two reads.
	 *
	 * @since TBD
	 *
	 * @return Schedule The schedule, which has no occurrences when the event doesn't repeat.
	 */
	protected function schedule(): Schedule {
		$rules = $this->rules();
		$moves = $rules ? Move::of_occurrences( $this->post_id() ) : array();

		return new Schedule( $this->post_id(), $rules, $this->status(), $moves );
	}

	/**
	 * The occurrence an override is for.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $post The override, if any.
	 *
	 * @return Occurrence|null The occurrence, or null for another post or when the schedule no longer has it.
	 */
	public static function of_override( ?WP_Post $post ): ?Occurrence {
		$series = Editor::series_of( $post );

		// The slug is the recurrence ID in lowercase.
		return $post && $series
			? ( new Event( $series->ID ) )->occurrences()->find( strtoupper( $post->post_name ) )
			: null;
	}

	/**
	 * The event's own status, which every occurrence takes unless it sets its own.
	 *
	 * @since TBD
	 *
	 * @return string The event status slug.
	 */
	protected function status(): string {
		return Status::of_series( $this->post_id() );
	}

	/**
	 * The event's one occurrence without repeat rules, from its saved dates.
	 *
	 * The recurrence ID and local times use the event's own timezone, not a
	 * viewer's preference, so the same occurrence always gets the same ID.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The occurrence, or null if the post is not an event or has no start.
	 *
	 * @throws Exception If a stored datetime cannot be parsed.
	 */
	protected function single(): ?Occurrence {
		if ( false !== $this->single ) {
			return $this->single;
		}

		$this->single = null;
		$datetime     = $this->event->get_saved_datetime();

		if ( ! $this->event->post || empty( $datetime['datetime_start_gmt'] ) ) {
			return null;
		}

		$utc        = new DateTimeZone( 'UTC' );
		$timezone   = new DateTimeZone( Utility::normalize_timezone_string( $this->event->get_timezone() ) );
		$start      = ( new DateTimeImmutable( $datetime['datetime_start_gmt'], $utc ) )->setTimezone( $timezone );
		$end        = empty( $datetime['datetime_end_gmt'] )
			? $start
			: ( new DateTimeImmutable( $datetime['datetime_end_gmt'], $utc ) )->setTimezone( $timezone );
		$is_all_day = (bool) get_post_meta( $this->post_id(), 'gatherpress_is_all_day', true );

		$recurrence_id = self::recurrence_id( $start, $is_all_day );
		$status        = $this->status();
		$this->single  = new Occurrence( $this->post_id(), $recurrence_id, $start, $end, $is_all_day, $status );

		return $this->single;
	}
}
