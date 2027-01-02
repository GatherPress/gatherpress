<?php
/**
 * Works out the occurrences an unsaved repeat schedule change adds, removes and moves.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Choice;
use GatherPress\Core\Rsvp\Schedule_Change_Targets;
use WP_Error;
use WP_REST_Request;

/**
 * Class Changes.
 *
 * One event's schedule change, as a request describes it, and what saving
 * it would do to the event's occurrences. It plans the change the way a save
 * does, with `Planner`, and compares the two schedules the way
 * `Occurrence_Aliases` does after the write, so an occurrence shown as moved is one
 * whose RSVPs would follow it. One that would move to a date with RSVPs, comments
 * or changes of its own is removed instead. A removed occurrence says how many RSVPs it has,
 * and where they could move, since they stay with an occurrence the series no
 * longer has unless the organizer chooses otherwise. `Preview` answers its
 * route with this.
 *
 * @since TBD
 *
 * @phpstan-type PreviewTarget array{id: string, label: string}
 * @phpstan-type PreviewOccurrence array{
 *     id: string,
 *     label: string,
 *     rsvps: int,
 *     targets?: array{next: ?PreviewTarget, same_month: ?PreviewTarget},
 *     kept?: int
 * }
 * @phpstan-type PreviewGroup array{total: int, occurrences: array<int, mixed>}
 * @phpstan-type PreviewChanges array{
 *     removed: PreviewGroup,
 *     moved: PreviewGroup,
 *     added: PreviewGroup,
 *     through: ?string,
 *     notifies: bool,
 *     blocked: bool
 * }
 */
final class Changes {

	/**
	 * The most occurrences of each kind listed, besides those with RSVPs, which are always listed.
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
	 * @param Planner         $planner Works out what a save does with the schedule.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function __construct(
		protected readonly int $post_id,
		protected readonly WP_REST_Request $request,
		protected readonly Planner $planner
	) {
		$this->event = new Event( $post_id );
	}

	/**
	 * The occurrences the request's change would add, remove and move, or why it can't be saved.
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
	 * The occurrences a plan would add, remove and move, or why the rules it leaves can't be built.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $plan The plan, from `Planner::plan()`.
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
	 * @param array<string, mixed> $plan The plan, from `Planner::plan()`.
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
	 * The occurrences a plan would add, remove and move.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $plan The plan.
	 * @param Rule[]               $next The rules the plan would leave.
	 *
	 * @return array<string, mixed>|WP_Error The `removed`, `moved` and `added` groups, each with its `total` and
	 *                                       `occurrences`, `through`, the last occurrence compared in full, or null
	 *                                       when every occurrence was, `notifies`, whether a save emails any attendee,
	 *                                       and `blocked`, whether an occurrence is removed because the date it would
	 *                                       move to has records of its own. The error a save would give when those
	 *                                       records can't be read.
	 * @phpstan-return PreviewChanges|WP_Error
	 */
	protected function changes( array $plan, array $next ): array|WP_Error {
		$empty = array(
			'total'       => 0,
			'occurrences' => array(),
		);

		if ( 'none' === $plan['action'] ) {
			return array(
				'removed'  => $empty,
				'moved'    => $empty,
				'added'    => $empty,
				'through'  => null,
				'notifies' => false,
				'blocked'  => false,
			);
		}

		$previous = $this->event->rules()->all();
		$from     = 'replace' === $plan['action'] ? null : (string) $plan['from'];
		$gone     = $this->gone( $next );
		$compared = Occurrence_Aliases::get_instance()->compare( $this->post_id, $previous, $next, $from, $gone );
		$map      = $compared['map'];

		if ( null === $compared['blocked'] ) {
			return Rules::not_carried();
		}

		$through = self::shown_through( array_merge( $compared['before'], $compared['after'] ), $compared['through'] );
		$before  = self::by_id( $compared['before'] );
		$after   = self::by_id( $compared['after'] );
		$moves   = Move::of_occurrences( $this->post_id );
		// Listed where they are, which for one that moved on its own isn't where the schedule has it.
		$removed = array_map(
			static fn( Occurrence $occurrence ): Occurrence => self::at( $occurrence, $occurrence, $moves ),
			$this->removed( $before, $after, $map, $through, $gone )
		);
		$pairs   = array_map(
			static fn( array $pair ): array => array(
				self::at( $pair[0], $pair[0], $moves ),
				self::at( $pair[1], $pair[0], $moves ),
			),
			self::moved( $before, $after, $map )
		);
		// Not one that is removed, since the event keeps another date than its first occurrence's.
		$pairs = $next ? $pairs : $this->put_back( array_diff_key( $before, $removed ), $moves );
		// One that moved on its own keeps its date when the change carries it along.
		$pairs  = array_filter( $pairs, static fn( array $pair ): bool => ! $pair[0]->is_same_time( $pair[1] ) );
		$told   = array_map( static fn( array $pair ): string => $pair[0]->recurrence_id, $pairs );
		$counts = Occurrence_Link::get_instance()
			->count_rsvps( $this->post_id, Schedule_Change::AFFECTED_STATUSES ) ?? array();
		$rsvps  = array_combine( array_keys( $counts ), array_column( $counts, 'total' ) );
		$held   = Occurrence_Link::get_instance()->occurrences_with_rsvps( $this->post_id, false );
		// Past the last occurrence compared in full, only those with RSVPs, pending ones too, as for removed ones.
		$moved = array_filter(
			$pairs,
			static fn( array $pair ): bool => self::within( $pair[0], $through )
				|| in_array( $pair[0]->recurrence_id, $held, true )
		);

		return array(
			'removed'  => $this->with_targets(
				$this->group( array_values( $removed ), $rsvps ),
				$removed,
				$next,
				array_combine( array_keys( $counts ), array_column( $counts, 'matching' ) ),
				$map
			),
			'moved'    => $this->moved_group( array_values( $moved ), $rsvps ),
			// One that comes back can have RSVPs from before it was removed.
			'added'    => $this->group( array_values( $this->added( $before, $after, $map, $through ) ), $rsvps ),
			'through'  => $through?->label(),
			// An event that starts to repeat with this change has the notice that offers to tell attendees instead.
			'notifies' => Schedule_Notifier::get_instance()->would_email(
				$this->post_id,
				$previous,
				$this->to_tell( $before, $after, $removed, array_fill_keys( $told, '' ) ),
				$this->returning( $held, $next )
			),
			'blocked'  => array() !== array_intersect_key( $compared['blocked'], $removed ),
		);
	}

	/**
	 * The occurrence an event that stops repeating is left with, when it had moved and goes back to its saved start.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence>                $before The schedule's occurrences, by recurrence ID.
	 * @param array<int|string, array<string, string>> $moves  The dates of each occurrence that moved on its own.
	 * @phpstan-param array<int|string, array{start: string, end: string}> $moves
	 *
	 * @return array<int, Occurrence[]> The occurrence where it is and where it goes back to, or empty without one.
	 */
	protected function put_back( array $before, array $moves ): array {
		$first = $before[ Occurrence_Link::get_instance()->first_occurrence( $this->post_id ) ] ?? null;
		$moved = $first ? self::at( $first, $first, $moves ) : null;

		return $moved && $moved->start->getTimestamp() !== $first->start->getTimestamp()
			? array( array( $moved, $first ) )
			: array();
	}

	/**
	 * An occurrence at the dates its override sets, which a schedule change that carries it leaves as they are.
	 *
	 * @since TBD
	 *
	 * @param Occurrence                               $occurrence The occurrence, before or after the change.
	 * @param Occurrence                               $before     The occurrence before the change.
	 * @param array<int|string, array<string, string>> $moves      The dates of each occurrence that moved on its own.
	 * @phpstan-param array<int|string, array{start: string, end: string}> $moves
	 *
	 * @return Occurrence The occurrence.
	 */
	protected static function at( Occurrence $occurrence, Occurrence $before, array $moves ): Occurrence {
		$dates = $moves[ strtolower( $before->recurrence_id ) ] ?? null;

		return $dates ? $occurrence->moved_to( $dates ) : $occurrence;
	}

	/**
	 * The occurrences a change removes.
	 *
	 * An occurrence is removed when the old schedule has it, the new one doesn't,
	 * and it didn't move to a new occurrence. An occurrence missing from the new list
	 * may only be past that list's end, so `$gone` has the last word on
	 * whether the new schedule lacks it. Past the last occurrence compared in
	 * full, only the occurrences with RSVPs are found.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before  The old schedule's occurrences, by recurrence ID.
	 * @param array<string, Occurrence> $after   The new schedule's occurrences, by recurrence ID.
	 * @param array<string, string>     $map     Each moved occurrence's old recurrence ID to its new one.
	 * @param Occurrence|null           $through The last occurrence compared in full, or null when every occurrence
	 *                                           was.
	 * @param callable                  $gone    Whether an occurrence of the old schedule would be gone, given the
	 *                                           occurrence.
	 *
	 * @return array<string, Occurrence> The removed occurrences, by recurrence ID.
	 */
	protected function removed( array $before, array $after, array $map, ?Occurrence $through, callable $gone ): array {
		$missing  = array_filter( array_diff_key( $before, $after, $map ), $gone );
		$compared = array_filter(
			$missing,
			static fn( Occurrence $occurrence ): bool => self::within( $occurrence, $through )
		);

		return $compared + $this->removed_beyond( $through, $gone, $map );
	}

	/**
	 * The occurrences whose attendees have something to hear: removed, moved, or at another moment on the same date.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before  The old schedule's occurrences, by recurrence ID.
	 * @param array<string, Occurrence> $after   The new schedule's occurrences, by recurrence ID.
	 * @param array<string, Occurrence> $removed The removed occurrences, by recurrence ID.
	 * @param array<string, string>     $map     Each moved occurrence's old recurrence ID to its new one.
	 *
	 * @return string[] Their recurrence IDs, without those canceled on their own.
	 */
	protected function to_tell( array $before, array $after, array $removed, array $map ): array {
		// A change of timezone keeps an occurrence's recurrence ID, but not its moment.
		$retimed = array_filter(
			array_intersect_key( $before, $after ),
			static fn( Occurrence $was ): bool => $was->start->getTimestamp()
				!== $after[ $was->recurrence_id ]->start->getTimestamp()
		);

		return $this->not_canceled( $removed + $map + $retimed );
	}

	/**
	 * The occurrences with RSVPs that the change would bring back, however far ahead.
	 *
	 * @since TBD
	 *
	 * @param string[] $held The recurrence IDs of occurrences with RSVPs.
	 * @param Rule[]   $next The rules the plan would leave.
	 *
	 * @return string[] Their recurrence IDs, without those canceled on their own.
	 */
	protected function returning( array $held, array $next ): array {
		$current   = $this->event->occurrences();
		$returning = array_filter(
			$held,
			fn( string $id ): bool => null === $current->find( $id ) && array_filter(
				$next,
				fn( Rule $rule ): bool => null !== $rule->find( $id, $this->post_id, Status::STATUS_SCHEDULED )
			)
		);

		return $this->not_canceled( array_flip( $returning ) );
	}

	/**
	 * The recurrence IDs of occurrences that aren't canceled on their own.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $occurrences Anything, by the occurrences' recurrence IDs.
	 *
	 * @return string[] The recurrence IDs.
	 */
	protected function not_canceled( array $occurrences ): array {
		$statuses = Occurrence_Status::of_occurrences( $this->post_id );

		return array_filter(
			array_map( 'strval', array_keys( $occurrences ) ),
			static fn( string $id ): bool => Status::STATUS_CANCELED !== ( $statuses[ strtolower( $id ) ] ?? '' )
		);
	}

	/**
	 * The occurrences a change adds.
	 *
	 * An occurrence is added when the new schedule has it, the old one doesn't,
	 * and no old occurrence moved to it. An occurrence the event already has, such as a
	 * one-off event's own occurrence, isn't added. Nor is one past the last occurrence
	 * compared in full, which the old schedule may have too.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before  The old schedule's occurrences, by recurrence ID.
	 * @param array<string, Occurrence> $after   The new schedule's occurrences, by recurrence ID.
	 * @param array<string, string>     $map     Each moved occurrence's old recurrence ID to its new one.
	 * @param Occurrence|null           $through The last occurrence compared in full, or null when every occurrence
	 *                                           was.
	 *
	 * @return array<string, Occurrence> The added occurrences, by recurrence ID.
	 */
	protected function added( array $before, array $after, array $map, ?Occurrence $through ): array {
		$current = $this->event->occurrences();

		return array_filter(
			array_diff_key( $after, $before, array_flip( $map ) ),
			static fn( Occurrence $occurrence ): bool => self::within( $occurrence, $through )
				&& null === $current->find( $occurrence->recurrence_id )
		);
	}

	/**
	 * The occurrences a change moves, each as its old occurrence and its new one.
	 *
	 * `Occurrence_Aliases` pairs them, as it does on a save, so a moved occurrence is
	 * one whose RSVPs would follow it.
	 *
	 * @since TBD
	 *
	 * @param array<string, Occurrence> $before The old schedule's occurrences, by recurrence ID.
	 * @param array<string, Occurrence> $after  The new schedule's occurrences, by recurrence ID.
	 * @param array<string, string>     $map    Each moved occurrence's old recurrence ID to its new one.
	 *
	 * @return array<int, Occurrence[]> Each moved occurrence's old and new occurrence, in start order.
	 */
	protected static function moved( array $before, array $after, array $map ): array {
		return array_map(
			static fn( string $from_id, string $to_id ): array => array( $before[ $from_id ], $after[ $to_id ] ),
			array_keys( $map ),
			$map
		);
	}

	/**
	 * The last occurrence the preview lists: the last one compared in full, but no further than the occurrence index's
	 * horizon.
	 *
	 * The comparison reads years ahead, so a schedule change carries far
	 * occurrences' links too, but the preview stops where the index does,
	 * counted from the first occurrence compared, or from now if that is later,
	 * so every occurrence that can take RSVPs is listed.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]    $occurrences   Both schedules' occurrences compared.
	 * @param Occurrence|null $through The last occurrence compared in full, or null when every occurrence was.
	 *
	 * @return Occurrence|null The last occurrence listed, or null when every occurrence is.
	 */
	protected static function shown_through( array $occurrences, ?Occurrence $through ): ?Occurrence {
		if ( ! $occurrences ) {
			return $through;
		}

		$index  = Occurrence_Index::get_instance();
		$starts = array_map(
			static fn( Occurrence $occurrence ): DateTimeImmutable => $occurrence->start,
			$occurrences
		);
		$limit  = max( $index->horizon( min( $starts ) ), $index->horizon() );

		if ( $through ? $through->start <= $limit : max( $starts ) <= $limit ) {
			return $through;
		}

		$last = null;

		foreach ( $occurrences as $occurrence ) {
			if ( $occurrence->start <= $limit && ( ! $last || $occurrence->start > $last->start ) ) {
				$last = $occurrence;
			}
		}

		return $last;
	}

	/**
	 * Whether an occurrence is one the comparison held in full.
	 *
	 * Past the last occurrence both lists hold, an occurrence missing from one may only
	 * be past its end.
	 *
	 * @since TBD
	 *
	 * @param Occurrence      $occurrence    The occurrence.
	 * @param Occurrence|null $through The last occurrence compared in full, or null when every occurrence was.
	 *
	 * @return bool True when it is.
	 */
	protected static function within( Occurrence $occurrence, ?Occurrence $through ): bool {
		return ! $through || $occurrence->start <= $through->start;
	}

	/**
	 * The occurrences with RSVPs past the occurrences compared that a plan would remove.
	 *
	 * Each list compared stops at a limit, and a removed occurrence's RSVPs stay
	 * with an occurrence the series no longer has, so these are found by their
	 * RSVPs instead.
	 *
	 * @since TBD
	 *
	 * @param Occurrence|null       $through The last occurrence compared in full, or null when every occurrence was.
	 * @param callable              $gone    Whether an occurrence of the current schedule would be gone, given the
	 *                                       occurrence.
	 * @param array<string, string> $map     Each moved occurrence's old recurrence ID to its new one.
	 *
	 * @return array<string, Occurrence> The occurrences by recurrence ID, in start order.
	 */
	protected function removed_beyond( ?Occurrence $through, callable $gone, array $map ): array {
		$removed = array();

		// Every occurrence was compared, so the compared lists already hold every removed occurrence.
		if ( ! $through ) {
			return $removed;
		}

		$current = $this->event->occurrences();
		$ids     = Occurrence_Link::get_instance()->occurrences_with_rsvps( $this->post_id, false );

		foreach ( array_diff( $ids, array_keys( $map ) ) as $id ) {
			$occurrence = $current->find( $id );

			if ( $occurrence && $occurrence->start > $through->start && $gone( $occurrence ) ) {
				$removed[ $id ] = $occurrence;
			}
		}

		return $removed;
	}

	/**
	 * Whether an occurrence of the current schedule would be gone once the plan is saved.
	 *
	 * A schedule that stops repeating keeps only the event's own occurrence, the
	 * start the request leaves it with.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $next The rules the plan would leave.
	 *
	 * @return callable The check, given an occurrence.
	 */
	protected function gone( array $next ): callable {
		$post_id = $this->post_id;

		if ( $next ) {
			return static fn( Occurrence $occurrence ): bool => array() === array_filter(
				$next,
				static fn( Rule $rule ): bool => null !== $rule->find(
					$occurrence->recurrence_id,
					$post_id,
					Status::STATUS_SCHEDULED
				)
			);
		}

		$dates = $this->planner->request_dates( $post_id, $this->request );
		$own   = null === $dates ? null : Occurrences::recurrence_id( $dates['start'], $dates['is_all_day'] );

		return static fn( Occurrence $occurrence ): bool => $occurrence->recurrence_id !== $own;
	}

	/**
	 * Occurrences as a group: how many there are, and the first few with every one that has RSVPs.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]       $occurrences The occurrences, in start order.
	 * @param array<string, int> $rsvps The RSVPs each occurrence has.
	 *
	 * @return array<string, mixed> The group's `total` and `occurrences`.
	 * @phpstan-return PreviewGroup
	 */
	protected function group( array $occurrences, array $rsvps ): array {
		$listed = array();

		foreach ( $occurrences as $index => $occurrence ) {
			if ( $index < self::SHOWN || isset( $rsvps[ $occurrence->recurrence_id ] ) ) {
				$listed[] = self::entry( $occurrence, $rsvps );
			}
		}

		return array(
			'total'       => count( $occurrences ),
			'occurrences' => $listed,
		);
	}

	/**
	 * A group of removed occurrences, with where the RSVPs of each could move.
	 *
	 * Only an occurrence someone is attending, or on the waiting list of, has
	 * RSVPs to move or cancel. A schedule that stops repeating has no other
	 * occurrence to choose.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed>      $group   The group.
	 * @param array<string, Occurrence> $removed The removed occurrences, by recurrence ID.
	 * @param Rule[]                    $next    The rules the plan would leave.
	 * @param array<string, int>        $holding How many of each occurrence's RSVPs attend or wait, by recurrence ID.
	 * @param array<string, string>     $map     Each moved occurrence's old recurrence ID to its new one.
	 * @phpstan-param PreviewGroup $group
	 *
	 * @return array<string, mixed> The group. Each occurrence whose RSVPs need a choice has `targets`, and in `kept`
	 *                              how many of its RSVPs stay whatever is chosen.
	 * @phpstan-return PreviewGroup
	 */
	protected function with_targets(
		array $group,
		array $removed,
		array $next,
		array $holding,
		array $map = array()
	): array {
		$targets = $next ? new Schedule_Change_Targets( $this->post_id, $next, $map ) : null;
		$now     = time();

		foreach ( $group['occurrences'] as $index => $entry ) {
			$occurrence = $removed[ $entry['id'] ];
			$affected   = $holding[ $entry['id'] ] ?? 0;

			if ( ! $targets || ! $affected || $occurrence->start->getTimestamp() <= $now ) {
				continue;
			}

			$group['occurrences'][ $index ]['kept'] = $entry['rsvps'] - $affected;

			foreach ( array( Schedule_Change_Choice::NEXT, Schedule_Change_Choice::SAME_MONTH ) as $choice ) {
				$target = $targets->find( $choice, $occurrence );

				$group['occurrences'][ $index ]['targets'][ $choice->value ] = $target ? array(
					'id'    => $target->recurrence_id,
					'label' => $target->label(),
				) : null;
			}
		}

		return $group;
	}

	/**
	 * Moved occurrences as a group, each from its old occurrence to its new one.
	 *
	 * @since TBD
	 *
	 * @param array<int, Occurrence[]> $pairs Each moved occurrence's old and new occurrence, in start order.
	 * @param array<string, int>       $rsvps The RSVPs each old occurrence has.
	 *
	 * @return array<string, mixed> The group's `total` and `occurrences`, each with its `from` and `to`.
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
			'total'       => count( $pairs ),
			'occurrences' => $listed,
		);
	}

	/**
	 * An occurrence as the editor lists it.
	 *
	 * @since TBD
	 *
	 * @param Occurrence         $occurrence  The occurrence.
	 * @param array<string, int> $rsvps The RSVPs each occurrence has.
	 *
	 * @return array<string, mixed> The occurrence's `id`, `label` and number of `rsvps`.
	 * @phpstan-return PreviewOccurrence
	 */
	protected static function entry( Occurrence $occurrence, array $rsvps ): array {
		return array(
			'id'    => $occurrence->recurrence_id,
			'label' => $occurrence->label(),
			'rsvps' => $rsvps[ $occurrence->recurrence_id ] ?? 0,
		);
	}

	/**
	 * Occurrences by recurrence ID, each once at its first occurrence, in start order.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences The occurrences, in start order.
	 *
	 * @return array<string, Occurrence> The occurrences by recurrence ID.
	 */
	protected static function by_id( array $occurrences ): array {
		$ids = array();

		foreach ( $occurrences as $occurrence ) {
			$ids[ $occurrence->recurrence_id ] ??= $occurrence;
		}

		return $ids;
	}
}
