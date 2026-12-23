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
	 * Key format for an occurrence with a time: its local start, as an
	 * RFC 5545 `RECURRENCE-ID`.
	 *
	 * @since TBD
	 * @var string
	 */
	const KEY_FORMAT = 'Ymd\THis';

	/**
	 * Key format for an all-day occurrence: its local date.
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
	 * The key of an occurrence within its series.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $start   The occurrence's start, in the event's timezone.
	 * @param bool              $is_all_day Whether the occurrence lasts all day.
	 *
	 * @return string The key, such as `20261211T200000`, or `20261211` for an all-day occurrence.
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
		$rules = $this->rules();

		if ( $rules ) {
			$occurrences = array();

			foreach ( $rules as $rule ) {
				$args        = array( $from, $to, $this->post_id(), $this->status(), self::MAX_OCCURRENCES );
				$from_rule   = $overlapping ? $rule->occurrences( ...$args ) : $rule->starting( ...$args );
				$occurrences = array_merge( $occurrences, $from_rule );
			}

			$occurrences = array_slice( self::merge( $occurrences ), 0, self::MAX_OCCURRENCES );
			$occurrences = $this->with_own_statuses( $occurrences );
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
	 * The saved date is a series' first occurrence, and an event that
	 * doesn't repeat has no other, so it is indexed however far ahead it is.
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
		$saved = $this->event->get_saved_datetime()['datetime_start_gmt'];
		$first = '' === $saved ? null : new DateTimeImmutable( $saved, new DateTimeZone( 'UTC' ) );

		return $start < Index::get_instance()->horizon()
			|| $first?->getTimestamp() === $start->getTimestamp();
	}

	/**
	 * One of the event's occurrences, by its key.
	 *
	 * Saved rules can't give two occurrences one key, since `Rules` refuses
	 * them. For rows stored another way, such as by an import, the earlier
	 * one is returned.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's key.
	 *
	 * @return Occurrence|null The occurrence, or null if the event has none with that key.
	 */
	public function find( string $recurrence_id ): ?Occurrence {
		$matches = array();
		$rules   = $this->rules();

		foreach ( $rules as $rule ) {
			$matches[] = $rule->find( $recurrence_id, $this->post_id(), $this->status() );
		}

		// Imported rows in different timezones can give two occurrences one
		// key. The earliest wins, so a key names one occurrence.
		$occurrence = $this->with_own_statuses( self::merge( array_filter( $matches ) ) )[0] ?? null;

		if ( ! $rules ) {
			$single     = $this->single();
			$occurrence = ( $single && $single->recurrence_id === $recurrence_id ) ? $single : null;
		}

		/**
		 * Lets repeat rules supply the occurrence for a key.
		 *
		 * Per-occurrence pages and RSVPs look an occurrence up by its key, so a plugin that
		 * expands repeat rules returns the occurrence that key names.
		 *
		 * @since TBD
		 *
		 * @param Occurrence|null $occurrence    The occurrence. Without repeat rules, the event's one occurrence
		 *                                       if its key matches.
		 * @param int             $post_id       The event post ID.
		 * @param string          $recurrence_id The occurrence's key.
		 *
		 * @return Occurrence|null The occurrence, or null if the event has none with that key.
		 */
		$occurrence = apply_filters(
			'gatherpress_event_occurrence_by_key',
			$occurrence,
			$this->post_id(),
			$recurrence_id
		);

		return $occurrence instanceof Occurrence ? $occurrence : null;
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
		$rules      = $this->rules();
		$occurrence = $rules ? $this->primary_from_rules( $rules ) : $this->single();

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
		$occurrence = apply_filters( 'gatherpress_event_primary_occurrence', $occurrence, $this->post_id() );

		return $occurrence instanceof Occurrence ? $occurrence : null;
	}

	/**
	 * The first occurrence across the rules that hasn't ended at a moment and isn't canceled on its own.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $moment The moment to look from.
	 * @param Rule[]|null            $rules  Optional. The rules to look in. Defaults to the event's.
	 * @param DateTimeImmutable|null $after  Optional. A moment the occurrence has to start after.
	 *
	 * @return Occurrence|null The occurrence, or null if every one left is canceled.
	 *
	 * @throws Exception If an occurrence cannot be built.
	 */
	public function next_to_go_ahead(
		DateTimeImmutable $moment,
		?array $rules = null,
		?DateTimeImmutable $after = null
	): ?Occurrence {
		$next = array_map(
			fn( Rule $rule ): ?Occurrence => $this->next_active( $rule, $moment, $after ),
			$rules ?? $this->rules()
		);

		return self::merge( array_filter( $next ) )[0] ?? null;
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
			// The start, not the key: a moved occurrence keeps its original key.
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
	 * The earliest occurrence across the rules that hasn't ended and isn't canceled,
	 * or the earliest that hasn't ended when every one is canceled, or the
	 * latest when every occurrence has ended.
	 *
	 * @since TBD
	 *
	 * @param Rule[]                 $rules The event's rules.
	 * @param DateTimeImmutable|null $now   The moment to look from. Defaults to now.
	 *
	 * @return Occurrence|null The occurrence, or null if the rules produce none.
	 *
	 * @throws Exception If an occurrence cannot be built.
	 */
	protected function primary_from_rules( array $rules, ?DateTimeImmutable $now = null ): ?Occurrence {
		$now      = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$upcoming = array();
		$ended    = array();

		foreach ( $rules as $rule ) {
			$upcoming[] = $rule->next_occurrence( $now, $this->post_id(), $this->status() );
			$ended[]    = $rule->previous_occurrence( $now, $this->post_id(), $this->status() );
		}

		$upcoming = self::merge( array_filter( $upcoming ) );
		$ended    = self::merge( array_filter( $ended ) );
		$primary  = $this->next_to_go_ahead( $now, $rules ) ?? $upcoming[0] ?? end( $ended );

		return $primary ? $this->with_own_statuses( array( $primary ) )[0] : null;
	}

	/**
	 * A rule's first occurrence that hasn't ended and isn't canceled on its own.
	 *
	 * Once the whole series is canceled, one canceled on its own is no different from the others.
	 *
	 * @since TBD
	 *
	 * @param Rule                   $rule  The rule.
	 * @param DateTimeImmutable      $now   The moment to look from.
	 * @param DateTimeImmutable|null $after Optional. A moment the occurrence has to start after.
	 *
	 * @return Occurrence|null The occurrence, or null if every one left is canceled.
	 *
	 * @throws Exception If a date cannot be built.
	 */
	protected function next_active(
		Rule $rule,
		DateTimeImmutable $now,
		?DateTimeImmutable $after = null
	): ?Occurrence {
		$status   = $this->status();
		$canceled = Event_Status::STATUS_CANCELED === $status ? array() : array_filter(
			Status::of_occurrences( $this->post_id() ),
			static fn( string $own ): bool => Event_Status::STATUS_CANCELED === $own
		);
		$next     = $rule->next_occurrence( $now, $this->post_id(), $status );

		// Each step passes a canceled occurrence, or one already running at the moment. A series has few of either.
		while (
			$next
			&& ( isset( $canceled[ strtolower( $next->recurrence_id ) ] ) || ( $after && $next->start <= $after ) )
		) {
			$next = $rule->next_occurrence( $next->end->modify( '+1 second' ), $this->post_id(), $status );
		}

		return $next;
	}

	/**
	 * Occurrences with the status each one sets for itself, such as canceled.
	 *
	 * Every occurrence of a canceled series stays canceled, whatever it sets.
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
			static fn( Occurrence $occurrence ): Occurrence => $occurrence->is_canceled()
				? $occurrence
				: $occurrence->with_status(
					$statuses[ strtolower( $occurrence->recurrence_id ) ] ?? $occurrence->status
				),
			$occurrences
		);
	}

	/**
	 * Sort occurrences by start and count one that two rules both produce once.
	 *
	 * Occurrences with the same key and the same start are the same occurrence. The
	 * same key with different starts, from rules in different timezones, are
	 * two occurrences, so both are kept.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences.
	 *
	 * @return Occurrence[] The occurrences in start order.
	 */
	protected static function merge( array $occurrences ): array {
		$unique = array();

		foreach ( $occurrences as $occurrence ) {
			$unique[ $occurrence->recurrence_id . '|' . $occurrence->start->getTimestamp() ] ??= $occurrence;
		}

		$unique = array_values( $unique );

		usort( $unique, array( self::class, 'compare_start' ) );

		return $unique;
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
	 * The key and local times use the event's own timezone, not a viewer's
	 * preference, so the same occurrence always gets the same key.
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

		$key          = self::recurrence_id( $start, $is_all_day );
		$status       = $this->status();
		$this->single = new Occurrence( $this->post_id(), $key, $start, $end, $is_all_day, $status );

		return $this->single;
	}
}
