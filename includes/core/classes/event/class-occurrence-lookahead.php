<?php
/**
 * Indexes repeating events' dates past the date index's horizon when a list or calendar reads that far ahead.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Traits\Singleton;
use WP_Query;

/**
 * Class Occurrence_Lookahead.
 *
 * The date index holds repeating events' dates up to its horizon, 12 months
 * ahead by default, so a calendar or list that reads further ahead would find
 * no repeating dates there. Before such a query runs, this adds the dates it
 * needs to the index, from each event's last row, so the rows stay unbroken
 * and the daily run, which trims rows past the horizon, never leaves a gap.
 *
 * @since TBD
 */
final class Occurrence_Lookahead {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * How many months ahead a list or calendar can index repeating events' dates when viewed, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const BROWSE_MONTHS = 60;

	/**
	 * Option noting how far past the horizon every published repeating event has been indexed.
	 *
	 * Holds a GMT datetime. Anything that can drop rows past the horizon, a
	 * rebuild, the daily run, a build or a failed write, deletes it, so the
	 * next list or calendar that reads that far ahead adds the dates again.
	 *
	 * @since TBD
	 * @var string
	 */
	const THROUGH_OPTION = 'gatherpress_occurrence_index_through';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hook that reads a query's date range before it runs.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Priority 11: after `Query` resolves a date query into the window at 10.
		add_action( 'pre_get_posts', array( $this, 'prepare_query' ), 11 );
	}

	/**
	 * Index repeating events' dates as far ahead as a query's date window or month reaches.
	 *
	 * Hooked to `pre_get_posts`. A local bound is compared against each
	 * event's own clock, so it is read as UTC plus the widest offset, which
	 * covers every timezone.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query being prepared.
	 *
	 * @return void
	 */
	public function prepare_query( WP_Query $query ): void {
		$window = $query->get( Query::EVENT_DATE_WINDOW_PARAM );
		// The month is a public query var, but only the admin event list filters by it.
		$month  = self::is_admin_event_list( $query ) ? $query->get( Query::EVENT_DATE_QUERY_PARAM ) : '';
		$bounds = Date_Query::month_bounds( is_scalar( $month ) ? (string) $month : '' );
		$local  = true;
		$closes = $bounds[1] ?? '';

		if ( is_array( $window ) && ! empty( $window['end'] ) ) {
			$local  = 'datetime_start' === ( $window['column'] ?? '' );
			$closes = (string) $window['end'];
		}

		$until = '' !== $closes ? date_create_immutable( $closes, new DateTimeZone( 'UTC' ) ) : false;

		if ( false === $until ) {
			return;
		}

		$slack = $local ? Occurrences::MAX_UTC_OFFSET_HOURS * HOUR_IN_SECONDS : 0;

		// The window's end is inclusive and the index's is not, so a date starting at its last second is indexed.
		$this->extend_through( $until->modify( sprintf( '+%d seconds', $slack + 1 ) ) );
	}

	/**
	 * Index every published repeating event's dates up to a moment past the horizon.
	 *
	 * The moment is capped at `browse_limit()`, so a view of a far-off page
	 * writes no more than that. How far ahead every event has been indexed
	 * is noted in `THROUGH_OPTION`, so a view that reads no further costs one
	 * read. Drafts and trashed events aren't listed, as in the daily run.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $until The moment, in any timezone. Dates starting before it are indexed.
	 *
	 * @return void
	 */
	public function extend_through( DateTimeImmutable $until ): void {
		global $wpdb;

		$index = Occurrence_Index::get_instance();
		$until = min( $until->setTimezone( new DateTimeZone( 'UTC' ) ), $this->browse_limit() );
		// To the second, as the note stores it, so the same view finds itself noted.
		$until = new DateTimeImmutable( $until->format( Event::DATETIME_FORMAT ), new DateTimeZone( 'UTC' ) );
		$noted = get_option( self::THROUGH_OPTION );
		$noted = is_string( $noted ) ? $noted : '';
		// A claim left by a walk that's still running, or that stopped, notes nothing.
		$noted = date_create_immutable_from_format( Event::DATETIME_FORMAT, $noted ) ? $noted : '';

		// Within the horizon every date is indexed already, and before the index is ready nothing reads it.
		if (
			$until <= $index->horizon()
			|| ! $index->is_ready()
			|| $noted >= $until->format( Event::DATETIME_FORMAT )
		) {
			return;
		}

		// Anything that drops rows past the horizon deletes the claim, so the note isn't written over dropped rows.
		$claim = wp_generate_uuid4();
		update_option( self::THROUGH_OPTION, $claim, false );

		$written = $this->extend_all( $index, $until );

		if ( false === $written ) {
			$index->invalidate();

			return;
		}

		$claimed = array(
			'option_name'  => self::THROUGH_OPTION,
			'option_value' => $claim,
		);
		$note    = array( 'option_value' => $until->format( Event::DATETIME_FORMAT ) );

		// Only where the claim is still stored, in one statement, so a claim deleted or replaced meanwhile stays
		// so. Noted only once every event is indexed that far; a walk that stopped leaves no claim behind.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( true === $written ) {
			$wpdb->update( $wpdb->options, $note, $claimed );
		} else {
			$wpdb->delete( $wpdb->options, $claimed );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( self::THROUGH_OPTION, 'options' );

		// New dates change what a cached date-window query finds, even after a later batch failed, and WordPress
		// keys that cache on posts changing.
		wp_cache_set_posts_last_changed();
	}

	/**
	 * Add every published repeating event's dates up to a moment, a batch at a time.
	 *
	 * @since TBD
	 *
	 * @param Occurrence_Index  $index The date index.
	 * @param DateTimeImmutable $until The moment, in UTC.
	 *
	 * @return bool|null True if every event was written, false if a write failed, null if the events couldn't be
	 *                   listed and no write had failed.
	 */
	private function extend_all( Occurrence_Index $index, DateTimeImmutable $until ): ?bool {
		$after   = 0;
		$written = true;
		$more    = true;

		while ( $more ) {
			$batch = $index->repeating( $after, true );

			// A failed write comes first, so the index is marked unready even if a later batch can't be listed.
			if ( null === $batch ) {
				return $written ? null : false;
			}

			foreach ( $batch as $post_id ) {
				$written = $index->extend_rows( $post_id, $until ) && $written;
			}

			// A full batch may have more after it.
			$more  = Occurrence_Index::BATCH_SIZE === count( $batch );
			$after = (int) end( $batch );
		}

		return $written;
	}

	/**
	 * How far ahead a list or calendar can index repeating events' dates when viewed.
	 *
	 * @since TBD
	 *
	 * @return DateTimeImmutable The moment, in UTC, never before the horizon.
	 */
	public function browse_limit(): DateTimeImmutable {
		/**
		 * Filters how many months ahead lists and calendars can show a repeating event's dates.
		 *
		 * Dates up to the index horizon are indexed ahead of time. A list or
		 * calendar that reads further ahead indexes the dates it needs when
		 * it is viewed, up to this far, and the daily run drops them again.
		 * A longer limit lets people browse further ahead, and lets one view
		 * write more rows. A limit shorter than the horizon has no effect.
		 *
		 * @since TBD
		 *
		 * @param int $months The number of months. Defaults to 60.
		 *
		 * @return int The number of months.
		 */
		$months = (int) apply_filters( 'gatherpress_event_occurrence_index_browse_limit', self::BROWSE_MONTHS );
		// From the start of the day, so it holds all day and a view capped to it finds itself noted.
		$limit = new DateTimeImmutable( sprintf( 'today +%d months', max( 1, $months ) ), new DateTimeZone( 'UTC' ) );

		return max( Occurrence_Index::get_instance()->horizon(), $limit );
	}

	/**
	 * Whether a query is the admin's list of an event post type, the one place that filters by month.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query.
	 *
	 * @return bool True on the admin event list.
	 */
	private static function is_admin_event_list( WP_Query $query ): bool {
		$screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen
			&& 'edit' === $screen->base
			&& post_type_supports( $screen->post_type, Event::SUPPORT )
			&& $query->get( 'post_type' ) === $screen->post_type;
	}
}
