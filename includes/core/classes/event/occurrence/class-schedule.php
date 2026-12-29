<?php
/**
 * The occurrences a repeating event's rules make, with those moved on their own at their new dates.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeInterface;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Year_Limit;

/**
 * Class Schedule.
 *
 * Rules know nothing of a moved occurrence, so everything that picks
 * occurrences by date asks here: a moved one is left out where the rules put
 * it and counted where it moved to. It works from a list of rules, so a
 * schedule that isn't saved can be read the same way.
 *
 * @since TBD
 */
final class Schedule {

	/**
	 * The moved occurrences, at their new dates, by recurrence ID in lowercase.
	 *
	 * @since TBD
	 *
	 * @var array<int|string, Occurrence>
	 */
	private readonly array $moved;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int                                  $post_id The event post ID.
	 * @param Rule[]                               $rules   The event's rules.
	 * @param string                               $status  The event status slug each occurrence takes.
	 * @param array<int|string, array<int|string>> $moves   The dates each moved occurrence has, by recurrence ID in
	 *                                                      lowercase, as `Move::own()` gives them. One the rules don't
	 *                                                      make is left out.
	 * @phpstan-param array<int|string, array{start: string, end: string}> $moves
	 */
	public function __construct(
		private readonly int $post_id,
		private readonly array $rules,
		private readonly string $status,
		array $moves
	) {
		$moved = array();

		foreach ( $moves as $key => $move ) {
			// The key is the recurrence ID in lowercase.
			$occurrence = $this->scheduled( strtoupper( (string) $key ) );

			if ( $occurrence ) {
				$moved[ $key ] = Move::apply( $occurrence, $move );
			}
		}

		$this->moved = $moved;
	}

	/**
	 * The occurrences moved on their own, at their new dates.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, Occurrence> The occurrences, by recurrence ID in lowercase.
	 */
	public function moved(): array {
		return $this->moved;
	}

	/**
	 * An occurrence at the date the rules give it, even when it moved.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return Occurrence|null The occurrence, or null if no rule makes it.
	 */
	public function scheduled( string $recurrence_id ): ?Occurrence {
		$matches = array_map(
			fn( Rule $rule ): ?Occurrence => $rule->find( $recurrence_id, $this->post_id, $this->status ),
			$this->rules
		);

		// Imported rows in different timezones can give two occurrences one
		// recurrence ID. The earliest wins, so an ID names one occurrence.
		return self::merge( array_filter( $matches ) )[0] ?? null;
	}

	/**
	 * An occurrence at the date it has.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return Occurrence|null The occurrence, or null if no rule makes it.
	 */
	public function find( string $recurrence_id ): ?Occurrence {
		return $this->moved[ strtolower( $recurrence_id ) ] ?? $this->scheduled( $recurrence_id );
	}

	/**
	 * The occurrences in a range, by overlap or by start, in start order, at most `Occurrences::MAX_OCCURRENCES`.
	 *
	 * @since TBD
	 *
	 * @param DateTimeInterface $from        Start of the range.
	 * @param DateTimeInterface $to          End of the range, exclusive.
	 * @param bool              $overlapping True for those that overlap the range, false for those that start in it.
	 *
	 * @return Occurrence[] The earliest occurrences.
	 */
	public function in_range( DateTimeInterface $from, DateTimeInterface $to, bool $overlapping ): array {
		$found = array_filter(
			$this->moved,
			static fn( Occurrence $occurrence ): bool => $occurrence->start < $to
				&& ( $overlapping ? $occurrence->end : $occurrence->start ) >= $from
		);

		foreach ( $this->rules as $rule ) {
			$found = array_merge( $found, $this->made_by( $rule, $from, $to, $overlapping ) );
		}

		return array_slice( self::merge( $found ), 0, Occurrences::MAX_OCCURRENCES );
	}

	/**
	 * The first occurrence that hasn't ended by a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now  The moment.
	 * @param string[]          $skip Optional. Recurrence IDs in lowercase of occurrences to pass over.
	 *
	 * @return Occurrence|null The occurrence, or null if there is none.
	 */
	public function next( DateTimeImmutable $now, array $skip = array() ): ?Occurrence {
		return $this->upcoming( $now, $skip )[0] ?? null;
	}

	/**
	 * The first occurrence that starts after a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now The moment.
	 *
	 * @return Occurrence|null The occurrence, or null if there is none.
	 */
	public function next_start( DateTimeImmutable $now ): ?Occurrence {
		$found = array_filter( $this->moved, static fn( Occurrence $occurrence ): bool => $occurrence->start > $now );
		$to    = Year_Limit::last_day()->modify( '+2 days' );

		foreach ( $this->rules as $rule ) {
			$from = $now;

			// By start, since many long occurrences can be under way at once. Each step passes one that moved.
			do {
				$from = $from->modify( '+1 second' );
				$next = $rule->starting( $from, $to, $this->post_id, $this->status, 1 )[0] ?? null;
				$from = $next->start ?? $from;
			} while ( $next && $this->is_passed( $next ) );

			$found[] = $next;
		}

		return self::merge( array_filter( $found ) )[0] ?? null;
	}

	/**
	 * The occurrence that ends first among those that haven't ended by a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now The moment.
	 *
	 * @return Occurrence|null The occurrence, or null if every one has ended.
	 */
	public function next_end( DateTimeImmutable $now ): ?Occurrence {
		// A rule's occurrences last equally long, so the first to start is the first to end.
		$found = $this->upcoming( $now );

		usort( $found, static fn( Occurrence $a, Occurrence $b ): int => $a->end <=> $b->end );

		return $found[0] ?? null;
	}

	/**
	 * The last occurrence of each rule that ended before a moment, and every moved one that did, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now The moment.
	 *
	 * @return Occurrence[] The occurrences. The last of them is the last to start.
	 */
	public function last_ended( DateTimeImmutable $now ): array {
		$found = array_filter( $this->moved, static fn( Occurrence $occurrence ): bool => $occurrence->end < $now );

		foreach ( $this->rules as $rule ) {
			$last = $rule->previous_occurrence( $now, $this->post_id, $this->status );

			while ( $last && $this->is_passed( $last ) ) {
				$last = $rule->previous_occurrence( $last->end, $this->post_id, $this->status );
			}

			$found[] = $last;
		}

		return self::merge( array_filter( $found ) );
	}

	/**
	 * The first occurrence of all.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The occurrence, or null without rules.
	 */
	public function first(): ?Occurrence {
		$found = $this->moved;

		foreach ( $this->rules as $rule ) {
			$first = $rule->first_occurrence( $this->post_id, $this->status );

			while ( $first && $this->is_passed( $first ) ) {
				$first = $rule->next_occurrence( $first->end->modify( '+1 second' ), $this->post_id, $this->status );
			}

			$found[] = $first;
		}

		return self::merge( array_filter( $found ) )[0] ?? null;
	}

	/**
	 * Sort occurrences by start and count one that two rules both produce once.
	 *
	 * Occurrences with the same recurrence ID and the same start are the same
	 * occurrence. The same ID with different starts, from rules in different
	 * timezones, are two occurrences, so both are kept.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences.
	 *
	 * @return Occurrence[] The occurrences in start order.
	 */
	public static function merge( array $occurrences ): array {
		$unique = array();

		foreach ( $occurrences as $occurrence ) {
			$unique[ $occurrence->recurrence_id . '|' . $occurrence->start->getTimestamp() ] ??= $occurrence;
		}

		$unique = array_values( $unique );

		usort( $unique, array( Occurrences::class, 'compare_start' ) );

		return $unique;
	}

	/**
	 * The first occurrence of each rule that hasn't ended by a moment, and every moved one that hasn't, in start order.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $now  The moment.
	 * @param string[]          $skip Optional. Recurrence IDs in lowercase of occurrences to pass over.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	private function upcoming( DateTimeImmutable $now, array $skip = array() ): array {
		$skip  = array_fill_keys( $skip, true );
		$found = array_filter(
			array_diff_key( $this->moved, $skip ),
			static fn( Occurrence $occurrence ): bool => $occurrence->end >= $now
		);

		foreach ( $this->rules as $rule ) {
			$next = $rule->next_occurrence( $now, $this->post_id, $this->status );

			// Each step passes one occurrence, and few are moved or skipped.
			while ( $next && $this->is_passed( $next, $skip ) ) {
				$next = $rule->next_occurrence( $next->end->modify( '+1 second' ), $this->post_id, $this->status );
			}

			$found[] = $next;
		}

		return self::merge( array_filter( $found ) );
	}

	/**
	 * A rule's occurrences in a range, without those that moved.
	 *
	 * Leaving some out must not make a full read look like the last one, so
	 * it reads on until it has `Occurrences::MAX_OCCURRENCES` or the rule has no more.
	 *
	 * @since TBD
	 *
	 * @param Rule              $rule        The rule.
	 * @param DateTimeInterface $from        Start of the range.
	 * @param DateTimeInterface $to          End of the range, exclusive.
	 * @param bool              $overlapping True for those that overlap the range, false for those that start in it.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	private function made_by( Rule $rule, DateTimeInterface $from, DateTimeInterface $to, bool $overlapping ): array {
		$limit = Occurrences::MAX_OCCURRENCES;
		$args  = array( $from, $to, $this->post_id, $this->status, $limit );
		$read  = $overlapping ? $rule->occurrences( ...$args ) : $rule->starting( ...$args );
		$found = array();

		do {
			$found = array_merge(
				$found,
				array_filter( $read, fn( Occurrence $occurrence ): bool => ! $this->is_passed( $occurrence ) )
			);
			$last  = count( $read ) >= $limit ? end( $read ) : null;
			$read  = $last && count( $found ) < $limit
				? $rule->starting( $last->start->modify( '+1 second' ), $to, $this->post_id, $this->status, $limit )
				: array();
		} while ( $read );

		return $found;
	}

	/**
	 * Whether an occurrence a rule makes is passed over, since it moved or a caller skips it.
	 *
	 * @since TBD
	 *
	 * @param Occurrence          $occurrence The occurrence, at the date the rule gives it.
	 * @param array<string, true> $skip       Optional. Recurrence IDs in lowercase to skip, as keys.
	 *
	 * @return bool True when it is.
	 */
	private function is_passed( Occurrence $occurrence, array $skip = array() ): bool {
		$key = strtolower( $occurrence->recurrence_id );

		return isset( $this->moved[ $key ] ) || isset( $skip[ $key ] );
	}
}
