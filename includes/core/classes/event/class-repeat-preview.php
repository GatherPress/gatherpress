<?php
/**
 * Previews the dates an unsaved repeat schedule change adds, removes and moves.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Validate;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Repeat_Preview.
 *
 * A REST route the Repeat schedule panel asks, while a schedule change is
 * unsaved, which dates the change would add, remove and move. It plans the
 * change the way a save does, with `Repeat_Planner`, and compares the two
 * schedules the way `Date_Aliases` does after the write, so a date shown
 * as moved is one whose RSVPs would follow it. A removed date says how
 * many RSVPs it has, since they stay with a date the series no longer has.
 *
 * @since TBD
 *
 * @phpstan-type PreviewDate array{id: string, label: string, rsvps: int}
 * @phpstan-type PreviewGroup array{total: int, dates: array<int, mixed>}
 */
final class Repeat_Preview {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The route, under the event routes.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const ROUTE = 'repeat-preview';

	/**
	 * The most dates of each kind listed, besides those with RSVPs, which are always listed.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const SHOWN = 10;

	/**
	 * Works out what a save does with the schedule.
	 *
	 * @since TBD
	 *
	 * @var Repeat_Planner
	 */
	protected Repeat_Planner $planner;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->planner = new Repeat_Planner();
		$this->setup_hooks();
	}

	/**
	 * Register the route once REST starts.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Register the route.
	 *
	 * It takes what a save sends: the event's ID, the `gatherpress_repeat`
	 * value, checked against the field's schema as a save checks it, and
	 * the event's dates as `meta`, which the saved ones stand in for when
	 * left out. Only someone who can edit the event may ask.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ),
			sprintf( '/%s', self::ROUTE ),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
				),
				'args'                => array(
					'post_id'           => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					Repeat_Field::FIELD => array_merge(
						Repeat_Field::get_instance()->schema(),
						array(
							'required' => true,
							'type'     => 'object',
						)
					),
					'meta'              => array(
						'required' => false,
						'type'     => 'object',
					),
				),
			)
		);
	}

	/**
	 * The dates a schedule change would add, remove and move, or why it can't be saved.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The `removed`, `moved` and `added` dates, or the error a save would give.
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request['post_id'];
		$plan    = $this->planner->plan( $post_id, $request );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$new = $this->next_rules( $post_id, $plan );

		return is_wp_error( $new ) ? $new : new WP_REST_Response( $this->changes( $post_id, $plan, $new, $request ) );
	}

	/**
	 * The rules a plan would leave the event with.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID.
	 * @param array<string, mixed> $plan    The plan, from `Repeat_Planner::plan()`.
	 *
	 * @return Rule[]|WP_Error The rules, or why the rows a change would leave can't be built.
	 */
	protected function next_rules( int $post_id, array $plan ): array|WP_Error {
		$rules = ( new Event( $post_id ) )->rules();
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
	 * @param int                  $post_id The event's post ID.
	 * @param array<string, mixed> $plan    The plan.
	 * @param Rule[]               $next    The rules the plan would leave.
	 * @param WP_REST_Request      $request The request, for the event's dates in it.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> The `removed`, `moved` and `added` groups, each with its `total` and `dates`,
	 *                              and `through`, the last date compared in full, or null when every date was.
	 * @phpstan-return array{removed: PreviewGroup, moved: PreviewGroup, added: PreviewGroup, through: ?string}
	 */
	protected function changes( int $post_id, array $plan, array $next, WP_REST_Request $request ): array {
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

		$event    = new Event( $post_id );
		$current  = $event->occurrences();
		$from     = 'replace' === $plan['action'] ? null : (string) $plan['from'];
		$gone     = $this->gone( $post_id, $next, $request );
		$compared = Date_Aliases::get_instance()->compare( $post_id, $event->rules()->all(), $next, $from, $gone );
		$map      = $compared['map'];
		$through  = $compared['through'];
		$before   = self::by_id( $compared['before'] );
		$after    = self::by_id( $compared['after'] );
		// Past the last date both lists hold, a date missing from one may only be past its end.
		$within = static fn( Occurrence $date ): bool => ! $through || $date->start <= $through->start;

		// As `Date_Aliases` pairs them: only a date the new schedule doesn't have is removed, and a date the
		// event already has, such as a one-off event's own date, isn't added.
		$removed = array_diff_key( array_filter( array_diff_key( $before, $after ), $gone ), $map );
		$removed = array_filter( $removed, $within ) + $this->removed_beyond( $post_id, $through, $gone, $map );
		$added   = array_filter(
			array_diff_key( $after, $before, array_flip( $map ) ),
			static fn( Occurrence $date ): bool => $within( $date ) && null === $current->find( $date->recurrence_id )
		);
		$moved   = array_map(
			static fn( string $from_id, string $to_id ): array => array( $before[ $from_id ], $after[ $to_id ] ),
			array_keys( $map ),
			$map
		);
		$rsvps   = $this->rsvp_counts( $post_id, array_merge( array_keys( $removed ), array_keys( $map ) ) );

		return array(
			'removed' => $this->group( array_values( $removed ), $rsvps ),
			'moved'   => $this->moved_group( $moved, $rsvps ),
			'added'   => $this->group( array_values( $added ), array() ),
			'through' => $through?->label(),
		);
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
	 * @param int                   $post_id The event's post ID.
	 * @param Occurrence|null       $through The last date compared in full, or null when every date was.
	 * @param callable              $gone    Whether a date of the current schedule would be gone, given the date.
	 * @param array<string, string> $map     Each moved date's old ID to its new one.
	 *
	 * @return array<string, Occurrence> The dates by ID, in start order.
	 */
	protected function removed_beyond( int $post_id, ?Occurrence $through, callable $gone, array $map ): array {
		$removed = array();

		// Every date was compared, so the compared lists already hold every removed date.
		if ( ! $through ) {
			return $removed;
		}

		$current = ( new Event( $post_id ) )->occurrences();
		$ids     = Occurrence_Link::get_instance()->dates_with_rsvps( $post_id );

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
	 * @param int             $post_id The event's post ID.
	 * @param Rule[]          $next    The rules the plan would leave.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return callable The check, given a date.
	 */
	protected function gone( int $post_id, array $next, WP_REST_Request $request ): callable {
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

		$dates = $this->planner->request_dates( $post_id, $request );
		$own   = null === $dates ? null : Occurrences::recurrence_id( $dates['start'], $dates['is_all_day'] );

		return static fn( Occurrence $date ): bool => $date->recurrence_id !== $own;
	}

	/**
	 * How many RSVPs each of some dates has, for those that have any.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string[] $ids     The dates' IDs.
	 *
	 * @return array<string, int> Each date's ID to its number of RSVPs, leaving out dates without RSVPs.
	 */
	protected function rsvp_counts( int $post_id, array $ids ): array {
		$counts = array();
		$dates  = array_intersect( $ids, Occurrence_Link::get_instance()->dates_with_rsvps( $post_id ) );

		foreach ( $dates as $id ) {
			// A count, so a long roster isn't loaded. The first date has RSVPs without a row, so it can be
			// listed without any.
			$count = (int) Query::get_instance()->get_rsvps(
				array(
					'post_id'                  => $post_id,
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
