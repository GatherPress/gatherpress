<?php
/**
 * The dates of a repeating event around one of them.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Validate;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Nearby_Dates.
 *
 * Picks the dates the Date Selector block lists: the one being viewed, and
 * the nearest before and after it. Those stop at the date index's horizon, as
 * event lists do, since nothing can act on a later one yet.
 *
 * @since TBD
 *
 * @phpstan-import-type RouteDefinition from Rest_Api
 */
final class Nearby_Dates {

	/**
	 * How many dates to list unless told otherwise.
	 *
	 * @since TBD
	 * @var int
	 */
	const DEFAULT_COUNT = 10;

	/**
	 * The most dates to list.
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
	 * Pick from the dates of an event.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 */
	public function __construct( protected readonly Event $event ) {}

	/**
	 * Define the route the block editor previews the dates with.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	public static function route(): array {
		return array(
			'route' => 'nearby-dates',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'respond' ),
				'permission_callback' => array( Row_Date::class, 'can_list' ),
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
	 * The dates around one of an event's, as event blocks read them from a list row.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request: `post_id`, `recurrence_id`, `count` and `include_past`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `active` date's recurrence ID, empty for an event that doesn't repeat, and the
	 *                          `dates`, in date order, each with its `status` when it sets its own.
	 */
	public static function respond( WP_REST_Request $request ): WP_REST_Response {
		$nearby = new self( new Event( (int) $request['post_id'] ) );
		$active = $nearby->active( (string) $request['recurrence_id'] );
		$dates  = $active
			? $nearby->around( $active, (int) $request['count'], (bool) $request['include_past'] )
			: array();
		// Only what a date sets for itself, so the editor can show the event's unsaved status on the others.
		$statuses = Occurrence_Status::of_dates( (int) $request['post_id'] );

		return new WP_REST_Response(
			array(
				'active' => $active->recurrence_id ?? '',
				'dates'  => array_map(
					static function ( Occurrence $date ) use ( $statuses ): array {
						$fields = Current_Occurrence::from_occurrence( $date );
						$status = $statuses[ strtolower( $date->recurrence_id ) ] ?? null;

						return array(
							'recurrence_id' => $date->recurrence_id,
							'start'         => $fields['datetime_start'],
							'end'           => $fields['datetime_end'],
							'is_all_day'    => $date->is_all_day,
							'timezone'      => $fields['timezone'],
						) + array_filter( array( 'status' => $status ) );
					},
					$dates
				),
			)
		);
	}

	/**
	 * The date being viewed: the one named, or else the event's current date, or else its next.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The date's key, or empty for the current date.
	 *
	 * @return Occurrence|null The date, or null for an event that doesn't repeat.
	 */
	public function active( string $recurrence_id = '' ): ?Occurrence {
		if ( ! $this->event->post || ! $this->event->rules()->all() ) {
			return null;
		}

		$current = Current_Occurrence::get_instance()->get( $this->event->post->ID );
		$key     = '' === $recurrence_id ? (string) ( $current['recurrence_id'] ?? '' ) : $recurrence_id;
		$dates   = $this->event->occurrences();

		return ( '' === $key ? null : $dates->find( $key ) ) ?? $dates->primary();
	}

	/**
	 * A date with the nearest ones around it, in date order.
	 *
	 * As many before it as after it, or more of one where the other runs out.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $active       The date in the middle, which is always included.
	 * @param int        $count        How many dates to return, itself included, up to `MAX_COUNT`.
	 * @param bool       $include_past Whether to include other dates that have ended.
	 *
	 * @return Occurrence[] The dates.
	 */
	public function around( Occurrence $active, int $count, bool $include_past ): array {
		$count  = max( 1, min( $count, self::MAX_COUNT ) );
		$since  = $include_past ? null : new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$before = $this->before( $active, $count - 1, $since );
		$after  = $this->after( $active, $count - 1, $since );
		$dates  = array_merge( $before, array( $active ), $after );
		$offset = max( 0, min( count( $before ) - intdiv( $count - 1, 2 ), count( $dates ) - $count ) );

		return array_slice( $dates, $offset, $count );
	}

	/**
	 * The nearest dates that start before a date, up to the date index's horizon.
	 *
	 * @since TBD
	 *
	 * @param Occurrence             $active The date.
	 * @param int                    $limit  The most dates to return.
	 * @param DateTimeImmutable|null $since  Leave out dates that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The dates, in date order.
	 */
	protected function before( Occurrence $active, int $limit, ?DateTimeImmutable $since ): array {
		// The saved date is the series' first.
		$first = new DateTimeImmutable(
			$this->event->get_saved_datetime()['datetime_start_gmt'],
			new DateTimeZone( 'UTC' )
		);
		$first = $since ? max( $first, $this->earliest_running( $since ) ) : $first;
		$to    = min( $active->start, Occurrence_Index::get_instance()->horizon() );
		$days  = self::FIRST_RANGE_DAYS;

		do {
			$from  = max( $first, $to->modify( sprintf( '-%d days', $days ) ) );
			$dates = $this->between( $from, $to, $since );
			$found = count( $dates );
			$days *= 2;
		} while ( $found < $limit && $from > $first );

		return array_slice( $dates, max( 0, $found - $limit ) );
	}

	/**
	 * The nearest dates after a date, up to the date index's horizon.
	 *
	 * @since TBD
	 *
	 * @param Occurrence             $active The date.
	 * @param int                    $limit  The most dates to return.
	 * @param DateTimeImmutable|null $since  Leave out dates that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The dates, in date order.
	 */
	protected function after( Occurrence $active, int $limit, ?DateTimeImmutable $since ): array {
		$from = $since ? max( $active->start, $this->earliest_running( $since ) ) : $active->start;
		$last = Occurrence_Index::get_instance()->horizon();
		$days = self::FIRST_RANGE_DAYS;

		do {
			$to    = min( $last, $from->modify( sprintf( '+%d days', $days ) ) );
			$dates = array_filter(
				$this->between( $from, $to, $since ),
				// Another date can start with this one.
				static fn( Occurrence $date ): bool => $date->recurrence_id !== $active->recurrence_id
			);
			$found = count( $dates );
			$days *= 2;
		} while ( $found < $limit && $to < $last );

		return array_slice( $dates, 0, $limit );
	}

	/**
	 * The earliest a date that is still running at a moment can have started.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $moment The moment.
	 *
	 * @return DateTimeImmutable The earliest start.
	 */
	protected function earliest_running( DateTimeImmutable $moment ): DateTimeImmutable {
		$minutes = max( 0, ...array_column( $this->event->rules()->all(), 'duration' ) );

		// With a day to spare, as clocks changing can stretch an all-day date.
		return $moment->modify( sprintf( '-%d minutes -1 day', $minutes ) );
	}

	/**
	 * The event's dates that start in a range.
	 *
	 * Read by start, not by overlap: the earliest of many long dates would fill `Occurrences::MAX_OCCURRENCES`.
	 * A range with more starts than that takes several reads, each from the last start of the one before, as
	 * another date can start with it.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable      $from  Start of the range.
	 * @param DateTimeImmutable      $to    End of the range, exclusive.
	 * @param DateTimeImmutable|null $since Leave out dates that ended before this, or null to keep them.
	 *
	 * @return Occurrence[] The dates, in date order.
	 */
	protected function between( DateTimeImmutable $from, DateTimeImmutable $to, ?DateTimeImmutable $since ): array {
		$dates = array();

		do {
			$seen   = count( $dates );
			$read   = $from < $to ? $this->event->occurrences()->starting_in( $from, $to ) : array();
			$dates += array_column( $read, null, 'recurrence_id' );
			$from   = $read ? end( $read )->start : $to;
			$is_cut = count( $read ) >= Occurrences::MAX_OCCURRENCES && count( $dates ) > $seen;
		} while ( $is_cut );

		return array_values(
			array_filter( $dates, static fn( Occurrence $date ): bool => ! $since || $date->end >= $since )
		);
	}
}
