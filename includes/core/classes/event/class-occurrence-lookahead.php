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
	const BROWSE_LIMIT_MONTHS = 60;

	/**
	 * How many seconds one query can spend indexing repeating events' dates, by default.
	 *
	 * @since TBD
	 * @var int
	 */
	const BROWSE_BUDGET_SECONDS = 1;

	/**
	 * How many seconds past its budget a walk's claim keeps other views from starting one.
	 *
	 * A walk checks its budget between events, so one event with many dates
	 * can run it over. A claim older than this was left by a walk that died.
	 *
	 * @since TBD
	 * @var int
	 */
	const CLAIM_SECONDS = 30;

	/**
	 * Option noting how far past the horizon every published repeating event has been indexed.
	 *
	 * Holds a GMT datetime, followed by `|` and a post ID while only the
	 * events up to that one are indexed that far. While a walk runs it holds
	 * that walk's claim instead, the time it started and a token. Anything
	 * that can drop rows past the horizon, a rebuild, the daily run, a build
	 * or a failed write, deletes it, so the next list or calendar that reads
	 * that far ahead adds the dates again.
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
	 * writes no more than that, and one query works no longer than
	 * `budget()`. Drafts and trashed events aren't listed, as in the daily
	 * run.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $until The moment, in any timezone. Dates starting before it are indexed.
	 *
	 * @return void
	 */
	public function extend_through( DateTimeImmutable $until ): void {
		$index = Occurrence_Index::get_instance();
		$utc   = new DateTimeZone( 'UTC' );
		$until = min( $until->setTimezone( $utc ), $this->browse_limit() );

		// Within the horizon every date is indexed already, and before the index is ready nothing reads it. Checked
		// first, so a query that reads no further than the horizon doesn't read the note.
		if ( $until > $index->horizon() && $index->is_ready() ) {
			// To the second, as the note stores it, so the same view finds itself noted.
			$this->walk( $index, new DateTimeImmutable( $until->format( Event::DATETIME_FORMAT ), $utc ) );
		}
	}

	/**
	 * Index every published repeating event's dates up to a moment, unless they are already or another view is.
	 *
	 * How far ahead every event has been indexed is noted in
	 * `THROUGH_OPTION`, so a view that reads no further costs one read. A
	 * walk that ran out of time notes the event it stopped after instead,
	 * and the next view that reads that far carries on from there. While a
	 * walk runs, its claim keeps other views from starting one.
	 *
	 * @since TBD
	 *
	 * @param Occurrence_Index  $index The date index.
	 * @param DateTimeImmutable $until The moment, in UTC, to the second.
	 *
	 * @return void
	 */
	private function walk( Occurrence_Index $index, DateTimeImmutable $until ): void {
		global $wpdb;

		// Read from its row: another request may have deleted or replaced it since this one cached its options.
		$stored = (string) $index->stored( self::THROUGH_OPTION );

		list( $noted, $after ) = self::read_note( $stored );

		$reaches = $noted >= $until->format( Event::DATETIME_FORMAT );

		if ( ( $reaches && null === $after ) || $this->is_claimed( $stored ) ) {
			return;
		}

		// A walk that stopped part-way carries on from where it stopped, to where it was going, or to the browse
		// limit if that is nearer now: the events before it are indexed at least that far.
		$until = $reaches
			? min( new DateTimeImmutable( $noted, $until->getTimezone() ), $this->browse_limit() )
			: $until;
		// Anything that drops rows past the horizon deletes the claim, so the note isn't written over dropped rows.
		$claim = $this->claim( $stored, $reaches );

		if ( null === $claim ) {
			return;
		}

		list( $written, $stopped ) = $this->extend_all( $index, $until, $reaches ? (int) $after : 0 );

		if ( false === $written ) {
			$index->invalidate();

			return;
		}

		$claimed = array(
			'option_name'  => self::THROUGH_OPTION,
			'option_value' => $claim,
		);
		$note    = $until->format( Event::DATETIME_FORMAT ) . ( null === $stopped ? '' : '|' . $stopped );

		// Only where the claim is still stored, in one statement, so a claim deleted or replaced meanwhile stays
		// so. Noted only for the events indexed that far; a walk that couldn't list them leaves no claim behind.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compared and written in one statement, which update_option() can't do.
		if ( true === $written ) {
			$wpdb->update( $wpdb->options, array( 'option_value' => $note ), $claimed );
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
	 * Read what `THROUGH_OPTION` notes.
	 *
	 * A finished walk notes the moment it indexed every event up to. A walk
	 * that ran out of time adds `|` and the ID of the event it stopped
	 * after: events up to that one are indexed that far.
	 *
	 * @since TBD
	 *
	 * @param string $stored The option's value.
	 *
	 * @return array{0: string, 1: int|null} The moment as a GMT datetime and the event the walk stopped after, null
	 *                                       once it finished. A claim, or no note, reads as an empty moment.
	 */
	private static function read_note( string $stored ): array {
		$parts = explode( '|', $stored, 2 );

		// A claim notes nothing.
		if ( ! date_create_immutable_from_format( Event::DATETIME_FORMAT, $parts[0] ) ) {
			return array( '', null );
		}

		return array( $parts[0], isset( $parts[1] ) ? (int) $parts[1] : null );
	}

	/**
	 * Whether `THROUGH_OPTION` holds the claim of a walk that may still be running.
	 *
	 * Views that arrive while a walk runs leave it to finish, rather than
	 * each walking every event themselves and replacing its claim, which
	 * would lose its note. A claim past its time was left by a walk that
	 * died, and the next view replaces it.
	 *
	 * @since TBD
	 *
	 * @param string $stored The option's value.
	 *
	 * @return bool True if a walk claimed it within its budget and `CLAIM_SECONDS`.
	 */
	private function is_claimed( string $stored ): bool {
		$parts = explode( ':', $stored, 2 );

		return isset( $parts[1] )
			&& ctype_digit( $parts[0] )
			&& time() - (int) $parts[0] < $this->budget() + self::CLAIM_SECONDS;
	}

	/**
	 * Store a claim in `THROUGH_OPTION` for a walk about to start.
	 *
	 * A walk that carries on from a note relies on that note still being
	 * true, so its claim replaces exactly that note, in one statement. If a
	 * trim deleted the note meanwhile, or another view claimed it, this view
	 * leaves the walk to the next one.
	 *
	 * @since TBD
	 *
	 * @param string $stored The option's value as this view read it.
	 * @param bool   $resume Whether the walk carries on from that value.
	 *
	 * @return string|null The claim, when it was made and a token, or null if the note to carry on from is gone.
	 */
	private function claim( string $stored, bool $resume ): ?string {
		global $wpdb;

		$claim = sprintf( '%d:%s', time(), wp_generate_uuid4() );

		// A persistent object cache can hold a value whose row another request deleted, which would stop
		// update_option() writing, so it compares against the row.
		wp_cache_delete( self::THROUGH_OPTION, 'options' );

		if ( ! $resume ) {
			update_option( self::THROUGH_OPTION, $claim, false );

			return $claim;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compared and written in one statement, which update_option() can't do.
		$swapped = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $claim ),
			array(
				'option_name'  => self::THROUGH_OPTION,
				'option_value' => $stored,
			)
		);

		wp_cache_delete( self::THROUGH_OPTION, 'options' );

		return $swapped ? $claim : null;
	}

	/**
	 * Add every published repeating event's dates up to a moment, a batch at a time, until the budget runs out.
	 *
	 * At least one event is indexed, so every walk gets further.
	 *
	 * @since TBD
	 *
	 * @param Occurrence_Index  $index The date index.
	 * @param DateTimeImmutable $until The moment, in UTC.
	 * @param int               $after Index the events after this post ID.
	 *
	 * @return array{0: bool|null, 1: int|null} First, true if every event reached was written, false if a write
	 *                                          failed, null if the events couldn't be listed and no write had
	 *                                          failed. Second, the event the walk stopped after when its time ran
	 *                                          out, null if it reached the last one.
	 */
	private function extend_all( Occurrence_Index $index, DateTimeImmutable $until, int $after ): array {
		$stop    = microtime( true ) + $this->budget();
		$written = true;
		$walked  = 0;
		$more    = true;

		while ( $more ) {
			$batch = $index->repeating( $after, true );

			// A failed write comes first, so the index is marked unready even if a later batch can't be listed.
			if ( null === $batch ) {
				return array( $written ? null : false, null );
			}

			foreach ( $batch as $post_id ) {
				// Checked only with another event still to index, so a walk that fits its budget notes it finished.
				if ( $walked > 0 && microtime( true ) >= $stop ) {
					return array( $written, $after );
				}

				$written = $index->extend_rows( $post_id, $until ) && $written;
				$after   = $post_id;
				++$walked;
			}

			// A full batch may have more after it.
			$more = Occurrence_Index::BATCH_SIZE === count( $batch );
		}

		return array( $written, null );
	}

	/**
	 * How long one query can spend indexing repeating events' dates.
	 *
	 * @since TBD
	 *
	 * @return float The seconds, never negative.
	 */
	public function budget(): float {
		/**
		 * Filters how many seconds one query can spend indexing repeating events' dates past the index horizon.
		 *
		 * A list or calendar that reads past the horizon indexes the dates
		 * it needs before its query runs, one event at a time. Once this
		 * long has passed it stops, and the next view that reads that far
		 * carries on from the event it stopped after, so on a site with
		 * many repeating events the first views of a far-off page can miss
		 * some of their dates. At least one event is indexed per query, even
		 * at 0, and each list or calendar on a page that reads past the
		 * horizon is a query. A longer budget fills a page in fewer views,
		 * and lets one view work longer.
		 *
		 * @since TBD
		 *
		 * @param int|float $seconds The number of seconds. Defaults to 1.
		 *
		 * @return int|float The number of seconds.
		 */
		$seconds = apply_filters( 'gatherpress_event_occurrence_index_browse_budget', self::BROWSE_BUDGET_SECONDS );

		return max( 0.0, (float) $seconds );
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
		$months = (int) apply_filters( 'gatherpress_event_occurrence_index_browse_limit', self::BROWSE_LIMIT_MONTHS );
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
