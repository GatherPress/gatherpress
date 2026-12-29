<?php
/**
 * Runs a write of an event's repeat rules, and what follows its occurrences, as one.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Repeat\Venues;
use WP_Error;

/**
 * Class Schedule_Transaction.
 *
 * A schedule change, its aliases and the RSVPs' occurrence links are one write:
 * a savepoint, inside a transaction of its own unless the request already
 * has one. Anything that fails undoes all of it.
 *
 * @since TBD
 */
final class Schedule_Transaction {

	/**
	 * How many writes this request is inside, so each nested one has a savepoint of its own name.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	protected static int $depth = 0;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 */
	public function __construct( protected readonly int $post_id ) {
	}

	/**
	 * Run a write and what follows it together: kept only if all of it succeeds.
	 *
	 * The write gets a savepoint, inside a transaction of its own unless the
	 * request already has one, which is then left to the caller. A write
	 * that can't be made atomic, or whose end can't be confirmed, is refused
	 * or undone. On a database without transactions, such as MyISAM tables,
	 * nothing can be undone, and a failure is still reported.
	 *
	 * @since TBD
	 *
	 * @param callable $write The write, returning true once saved.
	 *
	 * @return bool|WP_Error The write's result, or why it couldn't be kept.
	 */
	public function run( callable $write ): bool|WP_Error {
		global $wpdb;

		$not_saved = new WP_Error(
			'gatherpress_rules_not_saved',
			__( "The schedule couldn't be saved. Try again.", 'gatherpress' )
		);

		// Inside its own write, such as a listener writing rules again, a transaction is open.
		$nested = 0 < self::$depth ? true : self::in_open_transaction();

		// Unknown, so neither a savepoint alone nor a transaction of its own is safe.
		if ( null === $nested ) {
			return $not_saved;
		}

		$savepoint = 'gatherpress_rules_' . self::$depth;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		$begun = ( $nested || false !== $wpdb->query( 'START TRANSACTION' ) )
			&& false !== $wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $savepoint ) );

		if ( ! $begun ) {
			if ( ! $nested ) {
				$wpdb->query( 'ROLLBACK' );
			}

			return $not_saved;
		}
		// phpcs:enable

		$result = false;

		++self::$depth;

		try {
			$result = $write();
		} finally {
			--self::$depth;
			$result = $this->end( $nested, $savepoint, $result, $not_saved );
		}

		return $result;
	}

	/**
	 * Whether the request is already in a transaction, if that can be told.
	 *
	 * On MySQL a savepoint lasts only inside a transaction: outside one, the
	 * statement that sets it commits and ends it, so rolling back to it
	 * fails with "does not exist", which wpdb records though output hides
	 * it. That holds whether the caller turned autocommit off or ran START
	 * TRANSACTION, and on SQLite, whose WordPress driver follows MySQL here.
	 * Any other failure tells nothing. That driver's 3.0.2 release rolls back
	 * an open transaction on any failed statement other than a missing
	 * savepoint, which nothing here can prevent; a write is then refused
	 * rather than run outside one.
	 *
	 * @since TBD
	 *
	 * @return bool|null True when a transaction is open, false when none is, or null when it can't be told.
	 */
	protected static function in_open_transaction(): ?bool {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		$open = null;

		if ( false !== $wpdb->query( 'SAVEPOINT gatherpress_probe' ) ) {
			if ( false !== $wpdb->query( 'ROLLBACK TO SAVEPOINT gatherpress_probe' ) ) {
				// A failed release may have ended the transaction, as the SQLite driver's 3.0.2 release does.
				$open = false !== $wpdb->query( 'RELEASE SAVEPOINT gatherpress_probe' ) ? true : null;
			} elseif ( str_contains( strtolower( (string) $wpdb->last_error ), 'does not exist' ) ) {
				$open = false;
			}
		}
		// phpcs:enable

		$wpdb->suppress_errors( $suppressed );

		return $open;
	}

	/**
	 * Keep or undo a write's transaction, and say whether the write was kept.
	 *
	 * Releasing the savepoint also confirms the transaction is still open: one
	 * the database rolled back on its own, as on a deadlock, has lost it.
	 *
	 * @since TBD
	 *
	 * @param bool     $nested    Whether the write ran in the caller's transaction.
	 * @param string   $savepoint The write's savepoint.
	 * @param mixed    $result    The write's result.
	 * @param WP_Error $not_saved The error for a write whose end couldn't be confirmed.
	 *
	 * @return bool|WP_Error The write's result, or why it wasn't kept.
	 */
	protected function end(
		bool $nested,
		string $savepoint,
		mixed $result,
		WP_Error $not_saved
	): bool|WP_Error {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction, not data.
		if ( true === $result ) {
			$kept = false !== $wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) )
				&& ( $nested || false !== $wpdb->query( 'COMMIT' ) );

			if ( $kept ) {
				return true;
			}

			$result = $not_saved;
		}

		if ( $nested ) {
			$undone = false !== $wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $savepoint ) );
			$wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $savepoint ) );
		} else {
			$undone = false !== $wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable

		$this->forget_undone();

		if ( ! $undone ) {
			return $not_saved;
		}

		return $result instanceof WP_Error ? $result : $not_saved;
	}

	/**
	 * Drop the caches an undone write may have filled.
	 *
	 * The write and its listeners change the event's meta, its scheduled
	 * events in the `cron` option, and options of their own, which a
	 * persistent object cache would otherwise keep after the rollback.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function forget_undone(): void {
		clean_post_cache( $this->post_id );
		Venues::get_instance()->forget_undone( $this->post_id );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$options = array(
			Scheduler::OPTION_NAME,
			Occurrence_Index::STALE_OPTION,
			Occurrence_Index::BUILD_OPTION,
			Index_Retries::OPTION,
		);

		foreach ( $options as $option ) {
			wp_cache_delete( $option, 'options' );
		}
	}
}
