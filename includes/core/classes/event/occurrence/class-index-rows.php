<?php
/**
 * Writes an event's rows in the occurrence index.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;

/**
 * Class Index_Rows.
 *
 * `Index` decides when an event's rows are written and which occurrences they
 * hold. These are the writes themselves, each saying whether it worked.
 *
 * @since TBD
 */
final class Index_Rows {

	/**
	 * Seconds before an event's last occurrence going ahead ends that the next one past the horizon is stored.
	 *
	 * The index moves forward once a day, so without this a list could show a
	 * canceled occurrence until the next run, or for longer where WP-Cron runs late.
	 *
	 * @since TBD
	 * @var int
	 */
	const PAST_HORIZON_LEAD = WEEK_IN_SECONDS;

	/**
	 * Insert occurrences, skipping any already stored.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[] $occurrences  The occurrences.
	 * @param bool         $past_horizon Optional. Whether they are past the horizon, for lists of each event once only.
	 *
	 * @return bool True if written, including when there was nothing to write.
	 */
	public static function insert( array $occurrences, bool $past_horizon = false ): bool {
		global $wpdb;

		$values = array();
		$utc    = new DateTimeZone( 'UTC' );

		foreach ( $occurrences as $occurrence ) {
			$values[] = $wpdb->prepare(
				'(%d, %s, %s, %s, %s, %s, %s, %s, %d, %d)',
				$occurrence->series_post_id,
				$occurrence->recurrence_id,
				$occurrence->start->format( Event::DATETIME_FORMAT ),
				$occurrence->start->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
				$occurrence->end->format( Event::DATETIME_FORMAT ),
				$occurrence->end->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
				$occurrence->start->getTimezone()->getName(),
				$occurrence->status,
				(int) $past_horizon,
				$occurrence->venue
			);
		}

		if ( ! $values ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Each row is prepared above.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
					(post_id, recurrence_id, datetime_start, datetime_start_gmt,
					datetime_end, datetime_end_gmt, timezone, status, past_horizon, venue_term_id)
				VALUES ',
				Index::table()
			) . implode( ', ', $values )
		);

		return false !== $inserted;
	}

	/**
	 * Delete an event's rows, as `Index::delete()` does, saying whether it worked.
	 *
	 * @since TBD
	 *
	 * @param int                    $post_id The event's post ID.
	 * @param DateTimeImmutable|null $from    Delete only rows starting at or after this, if given.
	 *
	 * @return bool True if deleted, including when there was nothing to delete.
	 */
	public static function delete( int $post_id, ?DateTimeImmutable $from = null ): bool {
		global $wpdb;

		$where = $wpdb->prepare( 'post_id = %d', $post_id );

		if ( $from ) {
			$where .= $wpdb->prepare( ' AND datetime_start_gmt >= %s', $from->format( Event::DATETIME_FORMAT ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ', Index::table() ) . $where );
	}

	/**
	 * Delete the rows of some of an event's occurrences, whatever their dates, but not one past the horizon.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id The event's post ID.
	 * @param string[] $keys    The occurrences' recurrence IDs.
	 *
	 * @return bool True if deleted, including when there was nothing to delete.
	 */
	public static function delete_occurrences( int $post_id, array $keys ): bool {
		global $wpdb;

		$quoted = implode(
			', ',
			array_map( static fn( string $key ): string => $wpdb->prepare( '%s', $key ), $keys )
		);

		if ( '' === $quoted ) {
			return true;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Writing a plugin-owned cache table; $quoted is prepared above.
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d AND past_horizon = 0', Index::table(), $post_id )
				. " AND recurrence_id IN ( {$quoted} )"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $deleted;
	}

	/**
	 * Store an event's next occurrence going ahead past the horizon, when those left within it are canceled.
	 *
	 * A list that shows each event once then shows it, as the event's own link
	 * does. Stored `PAST_HORIZON_LEAD` before it's needed.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $end   Where its rows within the horizon end.
	 *
	 * @return bool True if written, including when it isn't needed.
	 */
	public static function insert_past_horizon( Event $event, DateTimeImmutable $end ): bool {
		global $wpdb;

		if ( ! $event->rules()->all() ) {
			return true;
		}

		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading this cache table.
		$left = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT MAX( CASE WHEN status = %s THEN 1 ELSE 0 END ) AS canceled,
				MAX( CASE WHEN status <> %s AND datetime_end_gmt >= %s THEN 1 ELSE 0 END ) AS active
				FROM %i WHERE post_id = %d AND datetime_end_gmt >= %s',
				Event_Status::STATUS_CANCELED,
				Event_Status::STATUS_CANCELED,
				$now->modify( sprintf( '+%d seconds', self::PAST_HORIZON_LEAD ) )->format( Event::DATETIME_FORMAT ),
				Index::table(),
				$event->post->ID ?? 0,
				$now->format( Event::DATETIME_FORMAT )
			)
		);

		if ( ! $left ) {
			return false;
		}

		$next = $left->canceled && ! $left->active
			? $event->occurrences()->next_active_from( $end )
			: null;

		return ! $next || self::insert( array( $next ), true );
	}

	/**
	 * Delete an event's row past the horizon, if it has one.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True if deleted, including when there was nothing to delete.
	 */
	public static function delete_past_horizon( int $post_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Writing a plugin-owned cache table.
		$deleted = $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d AND past_horizon = 1', Index::table(), $post_id )
		);

		return false !== $deleted;
	}

	/**
	 * Insert the event's occurrences that start in a range, a month at a time.
	 *
	 * Reading by start rather than overlap keeps each read moving forward, and
	 * a rebuild only replaces rows from its start on. A read that reaches the
	 * occurrence cap continues from its last start; an occurrence two reads
	 * both reach is stored once.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $from  Start of the range.
	 * @param DateTimeImmutable $to    End of the range.
	 *
	 * @return bool True if every batch was written.
	 */
	public static function insert_between( Event $event, DateTimeImmutable $from, DateTimeImmutable $to ): bool {
		$occurrences = $event->occurrences();
		$cursor      = $from;
		$written     = true;

		while ( $cursor < $to ) {
			$end     = min( $to, $cursor->modify( '+1 month' ) );
			$batch   = $occurrences->starting_in( $cursor, $end );
			$written = self::insert( $batch ) && $written;
			$cursor  = self::next_cursor( $batch, $cursor, $end );
		}

		return $written;
	}

	/**
	 * Where the next read starts after a batch.
	 *
	 * A batch at the cap may stop short of its range, so the next read starts
	 * at its last start. If that doesn't move forward, as when more occurrences than
	 * the cap start at one moment, the next read starts at the range's end.
	 *
	 * @since TBD
	 *
	 * @param Occurrence[]      $batch  The batch, in start order.
	 * @param DateTimeImmutable $cursor Where the batch's read started.
	 * @param DateTimeImmutable $end    Where the batch's read ended.
	 *
	 * @return DateTimeImmutable Where the next read starts.
	 */
	public static function next_cursor(
		array $batch,
		DateTimeImmutable $cursor,
		DateTimeImmutable $end
	): DateTimeImmutable {
		$last = count( $batch ) >= Occurrences::MAX_OCCURRENCES ? end( $batch ) : null;
		$next = $last ? $last->start->setTimezone( new DateTimeZone( 'UTC' ) ) : $end;

		return $next > $cursor ? $next : $end;
	}

	/**
	 * Store each of an event's moved occurrences at its new date only.
	 *
	 * One that moved and is no longer on the schedule loses its row, which can be
	 * before the dates a schedule change writes again.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $end   Where the event's rows end.
	 * @param string[]          $keys  Optional. Recurrence IDs of more occurrences to store again, such as one that
	 *                                 went back to its scheduled date.
	 *
	 * @return bool True if written, including when none moved.
	 */
	public static function place_moved( Event $event, DateTimeImmutable $end, array $keys = array() ): bool {
		$occurrences = $event->occurrences();
		$post_id     = $event->post->ID ?? 0;
		$moved       = array_column( $occurrences->moved(), null, 'recurrence_id' );
		// An override's slug is the recurrence ID in lowercase.
		$stored = array_map( 'strtoupper', array_map( 'strval', array_keys( Move::of_occurrences( $post_id ) ) ) );
		$keys   = array_unique( array_merge( $keys, $stored ) );
		$placed = array_filter(
			array_map(
				static fn( string $key ): ?Occurrence => $moved[ $key ] ?? $occurrences->find( $key ),
				$keys
			),
			static fn( ?Occurrence $occurrence ): bool => $occurrence && $occurrence->start < $end
		);

		return self::delete_occurrences( $post_id, $keys ) && self::insert( $placed );
	}

	/**
	 * The start of an event's last row within the horizon.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return DateTimeImmutable|null The start, in UTC, or null if it has no rows.
	 */
	public static function last_start( int $post_id ): ?DateTimeImmutable {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading this cache table.
		$last = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX( datetime_start_gmt ) FROM %i WHERE post_id = %d AND past_horizon = 0',
				Index::table(),
				$post_id
			)
		);

		return $last ? new DateTimeImmutable( $last, new DateTimeZone( 'UTC' ) ) : null;
	}
}
