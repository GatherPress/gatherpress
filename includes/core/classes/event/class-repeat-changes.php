<?php
/**
 * Works out the dates an unsaved repeat schedule change adds, removes and moves.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query;
use WP_Error;
use WP_REST_Request;

/**
 * Class Repeat_Changes.
 *
 * One event's schedule change, as a request describes it, and what saving
 * it would do to the event's dates. It plans the change the way a save
 * does, with `Repeat_Planner`, and compares the two schedules the way
 * `Date_Aliases` does after the write, so a date shown as moved is one
 * whose RSVPs would follow it. A removed date says how many RSVPs it has,
 * since they stay with a date the series no longer has. `Repeat_Preview`
 * answers its route with this.
 *
 * @since TBD
 *
 * @phpstan-type PreviewDate array{id: string, label: string, rsvps: int}
 * @phpstan-type PreviewGroup array{total: int, dates: array<int, mixed>}
 * @phpstan-type PreviewChanges array{
 *     removed: PreviewGroup,
 *     moved: PreviewGroup,
 *     added: PreviewGroup,
 *     through: ?string
 * }
 */
final class Repeat_Changes {

	/**
	 * The most dates of each kind listed, besides those with RSVPs, which are always listed.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const SHOWN = 10;

	/**
	 * The event.
	 *
	 * @since TBD
	 *
	 * @var Event
	 */
	protected readonly Event $event;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event's post ID.
	 * @param WP_REST_Request $request The request, with the `gatherpress_repeat` value and the event's dates.
	 * @param Repeat_Planner  $planner Works out what a save does with the schedule.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function __construct(
		protected readonly int $post_id,
		protected readonly WP_REST_Request $request,
		protected readonly Repeat_Planner $planner
	) {
		$this->event = new Event( $post_id );
	}

	/**
	 * The dates the request's change would add, remove and move, or why it can't be saved.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed>|WP_Error The `removed`, `moved` and `added` groups and `through`, or the
	 *                                       error a save would give.
	 * @phpstan-return PreviewChanges|WP_Error
	 */
	public function get(): array|WP_Error {
		$plan = $this->planner->plan( $this->post_id, $this->request );

		return is_wp_error( $plan ) ? $plan : $this->for_plan( $plan );
	}

	/**
	 * The dates a plan would add, remove and move, or why the rules it leaves can't be built.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $plan The plan, from `Repeat_Planner::plan()`.
	 *
	 * @return array<string, mixed>|WP_Error The `removed`, `moved` and `added` groups and `through`, or the error.
	 * @phpstan-return PreviewChanges|WP_Error
	 */
	public function for_plan( array $plan ): array|WP_Error {
		$next = $this->next_rules( $plan );

		return is_wp_error( $next ) ? $next : $this->changes( $plan, $next );
	}

	/**
	 * The rules a plan would leave the event with.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $plan The plan, from `Repeat_Planner::plan()`.
	 *
	 * @return Rule[]|WP_Error The rules, or why the rows a change would leave can't be built.
	 */
	protected function next_rules( array $plan ): array|WP_Error {
		$rules = $this->event->rules();
		$new   = (array) ( $plan['rows'] ?? array() );
		$rows  = match ( $plan['action'] ) {
			'none'    => array_map( static fn( Rule $rule ): array => $rule->to_meta(), $rules->all() ),
			'replace' => $new,
			default   => $rules->rows_after( $new, $plan['from'], $plan['seed'] ?? null ),
		};

		return is_wp_error( $rows )
			? $rows
			: array_values( array_filter( array_map( array( Rule::class, 'from_meta' ), $rows ) ) );
	}

	/**
	 * The dates a plan would add, remove and move.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $plan The plan.
	 * @param Rule[]               $next The rules the plan would leave.
	 *
	 * @return array<string, mixed> The `removed`, `moved` and `added` groups, each with its `total` and `dates`,
	 *                              and `through`, the last date compared in full, or null when every date was.
	 * @phpstan-return PreviewChanges
	 */
	protected function changes( array $plan, array $next ): array {
		$empty = array(
			'total' => 0,
			'dates' => array(),
		);

		if ( 'none' === $plan['action'] ) {
			return array(
				'removed' => $empty,
				'moved'   => $empty,
				'added'   => $empty,
				'through' => null,
			);
		}

		$previous = $this->event->rules()->all();
		$from     = 'replace' === $plan['action'] ? null : (string) $plan['from'];
		$gone     = $this->gone( $next );
		$compared = Date_Aliases::get_instance()->compare( $this->post_id, $previous, $next, $from, $gone );
		$map      = $compared['map'];
		$through  = self::shown_through( array_merge( $compared['before'], $compared['after'] ), $compared['through'] );
		$before   = self::by_id( $compared['before'] );
		$after    = self::by_id( $compared['after'] );
		$removed  = $this->removed( $before, $after, $map, $through, $gone );
		$rsvps    = $this->rsvp_counts( array_merge( array_keys( $removed ), array_keys( $map ) ) );
		$moved    = array_filter(
			self::moved( $before, $after, $map ),
			static fn( array $pair ): bool => self::within( $pair[0], $through )
		);

		return array(
			'removed' => $this->group( array_values( $removed ), $rsvps ),
			'moved'   => $this->moved_group( array_values( $moved ), $rsvps ),
			'added'   => $this->group( array_values( $this->added( $before, $after, $map, $through ) ), array() ),
			'through' => $through?->label(),
		);
	}

	/**
	 * The dates a change removes.
	 *
	 * A date is removed when the old schedule has it, the new one doesn't,
	 * and it didn't move to a new date. A date missing from the new list
	 * may only be past that list's end, so `$gone` has the last word on
	 * whether the new schedule lacks it. Past the last date compared in
	 * full, only the dates with RSVPs are found.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before  The old schedule's dates, by ID.
	 * @param array<string, Occurrence> $after   The new schedule's dates, by ID.
	 * @param array<string, string>     $map     Each moved date's old ID to its new one.
	 * @param Occurrence|null           $through The last date compared in full, or null when every date was.
	 * @param callable                  $gone    Whether a date of the old schedule would be gone, given the date.
	 *
	 * @return array<string, Occurrence> The removed dates, by ID.
	 */
	protected function removed( array $before, array $after, array $map, ?Occurrence $through, callable $gone ): array {
		$missing  = array_filter( array_diff_key( $before, $after, $map ), $gone );
		$compared = array_filter( $missing, static fn( Occurrence $date ): bool => self::within( $date, $through ) );

		return $compared + $this->removed_beyond( $through, $gone, $map );
	}

	/**
	 * The dates a change adds.
	 *
	 * A date is added when the new schedule has it, the old one doesn't,
	 * and no old date moved to it. A date the event already has, such as a
	 * one-off event's own date, isn't added. Nor is one past the last date
	 * compared in full, which the old schedule may have too.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before  The old schedule's dates, by ID.
	 * @param array<string, Occurrence> $after   The new schedule's dates, by ID.
	 * @param array<string, string>     $map     Each moved date's old ID to its new one.
	 * @param Occurrence|null           $through The last date compared in full, or null when every date was.
	 *
	 * @return array<string, Occurrence> The added dates, by ID.
	 */
	protected function added( array $before, array $after, array $map, ?Occurrence $through ): array {
		$current = $this->event->occurrences();

		return array_filter(
			array_diff_key( $after, $before, array_flip( $map ) ),
			static fn( Occurrence $date ): bool => self::within( $date, $through )
				&& null === $current->find( $date->recurrence_id )
		);
	}

	/**
	 * The dates a change moves, each as its old date and its new one.
	 *
	 * `Date_Aliases` pairs them, as it does on a save, so a moved date is
	 * one whose RSVPs would follow it.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before The old schedule's dates, by ID.
	 * @param array<string, Occurrence> $after  The new schedule's dates, by ID.
	 * @param array<string, string>     $map    Each moved date's old ID to its new one.
	 *
	 * @return array<int, Occurrence[]> Each moved date's old and new occurrence, in start order.
	 */
	protected static function moved( array $before, array $after, array $map ): array {
		return array_map(
			static fn( string $from_id, string $to_id ): array => array( $before[ $from_id ], $after[ $to_id ] ),
			array_keys( $map ),
			$map
		);
	}

	/**
	 * The last date the preview lists: the last one compared in full, but no further than the date index's horizon.
	 *
	 * The comparison reads years ahead, so a schedule change carries far
	 * dates' links too, but the preview stops where the index does,
	 * counted from the first date compared, or from now if that is later,
	 * so every date that can take RSVPs is listed.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $dates   Both schedules' dates compared.
	 * @param Occurrence|null $through The last date compared in full, or null when every date was.
	 *
	 * @return Occurrence|null The last date listed, or null when every date is.
	 */
	protected static function shown_through( array $dates, ?Occurrence $through ): ?Occurrence {
		if ( ! $dates ) {
			return $through;
		}

		$index  = Occurrence_Index::get_instance();
		$starts = array_map( static fn( Occurrence $date ): DateTimeImmutable => $date->start, $dates );
		$limit  = max( $index->horizon( min( $starts ) ), $index->horizon() );

		if ( $through ? $through->start <= $limit : max( $starts ) <= $limit ) {
			return $through;
		}

		$last = null;

		foreach ( $dates as $date ) {
			if ( $date->start <= $limit && ( ! $last || $date->start > $last->start ) ) {
				$last = $date;
			}
		}

		return $last;
	}

	/**
	 * Whether a date is one the comparison held in full.
	 *
	 * Past the last date both lists hold, a date missing from one may only
	 * be past its end.
	 *
	 * @since TBD
	 *
	 * @param Occurrence      $date    The date.
	 * @param Occurrence|null $through The last date compared in full, or null when every date was.
	 *
	 * @return bool True when it is.
	 */
	protected static function within( Occurrence $date, ?Occurrence $through ): bool {
		return ! $through || $date->start <= $through->start;
	}

	/**
	 * The dates with RSVPs past the dates compared that a plan would remove.
	 *
	 * Each list compared stops at a limit, and a removed date's RSVPs stay
	 * with a date the series no longer has, so these are found by their
	 * RSVPs instead.
	 *
	 * @since TBD
	 *
	 * @param Occurrence|null       $through The last date compared in full, or null when every date was.
	 * @param callable              $gone    Whether a date of the current schedule would be gone, given the date.
	 * @param array<string, string> $map     Each moved date's old ID to its new one.
	 *
	 * @return array<string, Occurrence> The dates by ID, in start order.
	 */
	protected function removed_beyond( ?Occurrence $through, callable $gone, array $map ): array {
		$removed = array();

		// Every date was compared, so the compared lists already hold every removed date.
		if ( ! $through ) {
			return $removed;
		}

		$current = $this->event->occurrences();
		$ids     = Occurrence_Link::get_instance()->dates_with_rsvps( $this->post_id );

		foreach ( array_diff( $ids, array_keys( $map ) ) as $id ) {
			$date = $current->find( $id );

			if ( $date && $date->start > $through->start && $gone( $date ) ) {
				$removed[ $id ] = $date;
			}
		}

		return $removed;
	}

	/**
	 * Whether a date of the current schedule would be gone once the plan is saved.
	 *
	 * A schedule that stops repeating keeps only the event's own date, the
	 * start the request leaves it with.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $next The rules the plan would leave.
	 *
	 * @return callable The check, given a date.
	 */
	protected function gone( array $next ): callable {
		$post_id = $this->post_id;

		if ( $next ) {
			return static fn( Occurrence $date ): bool => array() === array_filter(
				$next,
				static fn( Rule $rule ): bool => null !== $rule->find(
					$date->recurrence_id,
					$post_id,
					Status::STATUS_SCHEDULED
				)
			);
		}

		$dates = $this->planner->request_dates( $post_id, $this->request );
		$own   = null === $dates ? null : Occurrences::recurrence_id( $dates['start'], $dates['is_all_day'] );

		return static fn( Occurrence $date ): bool => $date->recurrence_id !== $own;
	}

	/**
	 * How many RSVPs each of some dates has, for those that have any.
	 *
	 * @since TBD
	 *
	 * @param string[] $ids The dates' IDs.
	 *
	 * @return array<string, int> Each date's ID to its number of RSVPs, leaving out dates without RSVPs.
	 */
	protected function rsvp_counts( array $ids ): array {
		$counts = array();
		$dates  = array_intersect( $ids, Occurrence_Link::get_instance()->dates_with_rsvps( $this->post_id ) );

		foreach ( $dates as $id ) {
			// A count, so a long roster isn't loaded. The first date has RSVPs without a row, so it can be
			// listed without any.
			$count = (int) Query::get_instance()->get_rsvps(
				array(
					'post_id'                  => $this->post_id,
					'status'                   => 'approve',
					'count'                    => true,
					Occurrence_Link::QUERY_VAR => $id,
				)
			);

			if ( 0 < $count ) {
				$counts[ $id ] = $count;
			}
		}

		return $counts;
	}

	/**
	 * Dates as a group: how many there are, and the first few with every one that has RSVPs.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]       $dates The dates, in start order.
	 * @param array<string, int> $rsvps The RSVPs each date has.
	 *
	 * @return array<string, mixed> The group's `total` and `dates`.
	 * @phpstan-return PreviewGroup
	 */
	protected function group( array $dates, array $rsvps ): array {
		$listed = array();

		foreach ( $dates as $index => $date ) {
			if ( $index < self::SHOWN || isset( $rsvps[ $date->recurrence_id ] ) ) {
				$listed[] = self::entry( $date, $rsvps );
			}
		}

		return array(
			'total' => count( $dates ),
			'dates' => $listed,
		);
	}

	/**
	 * Moved dates as a group, each from its old date to its new one.
	 *
	 * @since TBD
	 *
	 * @param array<int, Occurrence[]> $pairs Each moved date's old and new occurrence, in start order.
	 * @param array<string, int>       $rsvps The RSVPs each old date has.
	 *
	 * @return array<string, mixed> The group's `total` and `dates`, each with its `from` and `to`.
	 * @phpstan-return PreviewGroup
	 */
	protected function moved_group( array $pairs, array $rsvps ): array {
		$listed = array();

		foreach ( $pairs as $index => $pair ) {
			if ( $index < self::SHOWN || isset( $rsvps[ $pair[0]->recurrence_id ] ) ) {
				$listed[] = array(
					'from' => self::entry( $pair[0], $rsvps ),
					'to'   => self::entry( $pair[1], array() ),
				);
			}
		}

		return array(
			'total' => count( $pairs ),
			'dates' => $listed,
		);
	}

	/**
	 * A date as the editor lists it.
	 *
	 * @since TBD
	 *
	 * @param Occurrence         $date  The date.
	 * @param array<string, int> $rsvps The RSVPs each date has.
	 *
	 * @return array<string, mixed> The date's `id`, `label` and number of `rsvps`.
	 * @phpstan-return PreviewDate
	 */
	protected static function entry( Occurrence $date, array $rsvps ): array {
		return array(
			'id'    => $date->recurrence_id,
			'label' => $date->label(),
			'rsvps' => $rsvps[ $date->recurrence_id ] ?? 0,
		);
	}

	/**
	 * Dates by ID, each ID once at its first date, in start order.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $dates The dates, in start order.
	 *
	 * @return array<string, Occurrence> The dates by ID.
	 */
	protected static function by_id( array $dates ): array {
		$ids = array();

		foreach ( $dates as $date ) {
			$ids[ $date->recurrence_id ] ??= $date;
		}

		return $ids;
	}
}
