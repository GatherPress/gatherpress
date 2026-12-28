<?php
/**
 * The occurrences of a repeating event around one of them.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Validate;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Nearby.
 *
 * Picks the occurrences the Occurrence Selector block lists: the one being viewed, and
 * the nearest before and after it. Those stop at the occurrence index's horizon, as
 * event lists do, since nothing can act on a later one yet.
 *
 * @since TBD
 *
 * @phpstan-import-type RouteDefinition from Rest_Api
 */
final class Nearby {

	/**
	 * How many occurrences to list unless told otherwise.
	 *
	 * @since TBD
	 * @var int
	 */
	const DEFAULT_COUNT = 10;

	/**
	 * The most occurrences to list.
	 *
	 * @since TBD
	 * @var int
	 */
	const MAX_COUNT = 50;

	/**
	 * How many days the first range read covers. Each one after it is twice as long.
	 *
	 * @since TBD
	 * @var int
	 */
	const FIRST_RANGE_DAYS = 7;

	/**
	 * Pick from the occurrences of an event.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 */
	public function __construct( protected readonly Event $event ) {}

	/**
	 * Define the route the block editor previews the occurrences with.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	public static function route(): array {
		return array(
			'route' => 'nearby-occurrences',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'respond' ),
				'permission_callback' => array( Row::class, 'can_list' ),
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'recurrence_id' => array(
						'type'    => 'string',
						'default' => '',
					),
					'count'         => array(
						'type'    => 'integer',
						'default' => self::DEFAULT_COUNT,
						'minimum' => 1,
						'maximum' => self::MAX_COUNT,
					),
					'include_past'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
		);
	}

	/**
	 * The occurrences around one of an event's, as event blocks read them from a list row.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request: `post_id`, `recurrence_id`, `count` and `include_past`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `active` occurrence's recurrence ID, empty for an event that doesn't repeat, and the
	 *                          `occurrences`, in occurrence order, each with its `status` when it sets its own.
	 */
	public static function respond( WP_REST_Request $request ): WP_REST_Response {
		$nearby      = new self( new Event( (int) $request['post_id'] ) );
		$active      = $nearby->active( (string) $request['recurrence_id'] );
		$occurrences = $active
			? $nearby->around( $active, (int) $request['count'], (bool) $request['include_past'] )
			: array();
		// Only what an occurrence sets for itself, so the editor can show the event's unsaved status on the others.
		$statuses = Status::of_occurrences( (int) $request['post_id'] );

		return new WP_REST_Response(
			array(
				'active'      => $active->recurrence_id ?? '',
				'occurrences' => array_map(
					static function ( Occurrence $occurrence ) use ( $statuses ): array {
						$fields = Current::from_occurrence( $occurrence );
						$status = $statuses[ strtolower( $occurrence->recurrence_id ) ] ?? null;

						return array(
							'recurrence_id' => $occurrence->recurrence_id,
							'start'         => $fields['datetime_start'],
							'end'           => $fields['datetime_end'],
							'is_all_day'    => $occurrence->is_all_day,
							'timezone'      => $fields['timezone'],
						) + array_filter( array( 'status' => $status ) );
					},
					$occurrences
				),
			)
		);
	}

	/**
	 * The occurrence being viewed: the one named, or else the event's current occurrence, or else its next.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID, or empty for the current occurrence.
	 *
	 * @return Occurrence|null The occurrence, or null for an event that doesn't repeat.
	 */
	public function active( string $recurrence_id = '' ): ?Occurrence {
		if ( ! $this->event->post || ! $this->event->rules()->all() ) {
			return null;
		}

		$current     = Current::get_instance()->get( $this->event->post->ID );
		$id          = '' === $recurrence_id ? (string) ( $current['recurrence_id'] ?? '' ) : $recurrence_id;
		$occurrences = $this->event->occurrences();

		return ( '' === $id ? null : $occurrences->find( $id ) ) ?? $occurrences->primary();
	}

	/**
	 * An occurrence with the nearest ones around it, in occurrence order.
	 *
	 * As many before it as after it, or more of one where the other runs out.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $active       The occurrence in the middle, which is always included.
	 * @param int        $count        How many occurrences to return, itself included, up to `MAX_COUNT`.
	 * @param bool       $include_past Whether to include other occurrences that have ended.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	public function around( Occurrence $active, int $count, bool $include_past ): array {
		$count       = max( 1, min( $count, self::MAX_COUNT ) );
		$since       = $include_past ? null : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$before      = $this->before( $active, $count - 1, $since );
		$after       = $this->after( $active, $count - 1, $since );
		$occurrences = array_merge( $before, array( $active ), $after );
		$offset      = max( 0, min( count( $before ) - intdiv( $count - 1, 2 ), count( $occurrences ) - $count ) );

		return array_slice( $occurrences, $offset, $count );
	}

	/**
	 * The nearest occurrences that start before an occurrence, up to the occurrence index's horizon.
	 *
	 * @since TBD
	 *
	 * @param Occurrence             $active The occurrence.
	 * @param int                    $limit  The most occurrences to return.
	 * @param DateTimeImmutable|null $since  Leave out occurrences that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The occurrences, in occurrence order.
	 */
	protected function before( Occurrence $active, int $limit, ?DateTimeImmutable $since ): array {
		$first = $this->event->occurrences()->first_start() ?? $active->start;
		$first = $since ? max( $first, $this->earliest_running( $since ) ) : $first;
		$to    = min( $active->start, Index::get_instance()->horizon() );
		$days  = self::FIRST_RANGE_DAYS;

		do {
			$from        = max( $first, $to->modify( sprintf( '-%d days', $days ) ) );
			$occurrences = $this->between( $from, $to, $since );
			$found       = count( $occurrences );
			$days       *= 2;
		} while ( $found < $limit && $from > $first );

		return array_slice( $occurrences, max( 0, $found - $limit ) );
	}

	/**
	 * The nearest occurrences after an occurrence, up to the occurrence index's horizon.
	 *
	 * @since TBD
	 *
	 * @param Occurrence             $active The occurrence.
	 * @param int                    $limit  The most occurrences to return.
	 * @param DateTimeImmutable|null $since  Leave out occurrences that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The occurrences, in occurrence order.
	 */
	protected function after( Occurrence $active, int $limit, ?DateTimeImmutable $since ): array {
		$from = $since ? max( $active->start, $this->earliest_running( $since ) ) : $active->start;
		$last = Index::get_instance()->horizon();
		$days = self::FIRST_RANGE_DAYS;

		do {
			$to          = min( $last, $from->modify( sprintf( '+%d days', $days ) ) );
			$occurrences = array_filter(
				$this->between( $from, $to, $since ),
				// Another occurrence can start with this one.
				static fn( Occurrence $occurrence ): bool => $occurrence->recurrence_id !== $active->recurrence_id
			);
			$found = count( $occurrences );
			$days *= 2;
		} while ( $found < $limit && $to < $last );

		return array_slice( $occurrences, 0, $limit );
	}

	/**
	 * The earliest an occurrence that is still running at a moment can have started.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return DateTimeImmutable The earliest start.
	 */
	protected function earliest_running( DateTimeImmutable $moment ): DateTimeImmutable {
		$minutes = max(
			0,
			...array_column( $this->event->rules()->all(), 'duration' ),
			// One that moved can last longer than its rule says.
			...array_map(
				static fn( Occurrence $occurrence ): int => (int) ceil(
					( $occurrence->end->getTimestamp() - $occurrence->start->getTimestamp() ) / MINUTE_IN_SECONDS
				),
				array_values( $this->event->occurrences()->moved() )
			)
		);

		// With a day to spare, as clocks changing can stretch an all-day occurrence.
		return $moment->modify( sprintf( '-%d minutes -1 day', $minutes ) );
	}

	/**
	 * The event's occurrences that start in a range.
	 *
	 * Read by start, not by overlap: the earliest of many long occurrences would fill `Occurrences::MAX_OCCURRENCES`.
	 * A range with more starts than that takes several reads, each from the last start of the one before, as
	 * another occurrence can start with it.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $from  Start of the range.
	 * @param DateTimeImmutable      $to    End of the range, exclusive.
	 * @param DateTimeImmutable|null $since Leave out occurrences that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The occurrences, in occurrence order.
	 */
	protected function between( DateTimeImmutable $from, DateTimeImmutable $to, ?DateTimeImmutable $since ): array {
		$occurrences = array();

		do {
			$seen         = count( $occurrences );
			$read         = $from < $to ? $this->event->occurrences()->starting_in( $from, $to ) : array();
			$occurrences += array_column( $read, null, 'recurrence_id' );
			$from         = $read ? end( $read )->start : $to;
			$is_cut       = count( $read ) >= Occurrences::MAX_OCCURRENCES && count( $occurrences ) > $seen;
		} while ( $is_cut );

		return array_values(
			array_filter(
				$occurrences,
				static fn( Occurrence $occurrence ): bool => ! $since || $occurrence->end >= $since
			)
		);
	}
}
