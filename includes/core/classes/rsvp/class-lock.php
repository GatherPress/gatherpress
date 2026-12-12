<?php
/**
 * Serializes one kind of change to an event, such as its RSVP capacity or its repeat rules.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.37.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Runs code that reads part of an event and then changes it one request at a time.
 *
 * Each scope has its own lock: `rsvp` for reading the attendee count and
 * then changing an RSVP's status, `rules` for writing the repeat rules.
 * Uses the database's named lock, which the database releases when the
 * request ends, even if it fails. On SQLite, such as WordPress Playground,
 * the lock functions do nothing, and the code runs without a lock.
 *
 * Code that holds both scopes takes `rules` before `rsvp`. Holding two at
 * once needs MySQL 5.7.5 or later, or MariaDB, since older MySQL keeps one
 * named lock per connection.
 *
 * @since 0.37.0
 */
final class Lock {

	/**
	 * Seconds to wait for the lock.
	 *
	 * @since 0.37.0
	 *
	 * @var int
	 */
	const TIMEOUT = 10;

	/**
	 * Names of the locks this request holds, one per event and scope.
	 *
	 * Shared by every instance, since one request can create several for the
	 * same event and scope, and a nested run must not wait on its own lock.
	 *
	 * @since 0.37.0
	 * @since TBD    Keyed by the lock's name, so locks of different scopes don't share it.
	 *
	 * @var array<string, true>
	 */
	private static array $held = array();

	/**
	 * The lock's name.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	public readonly string $name;

	/**
	 * Class constructor.
	 *
	 * Named locks are shared by every database on the server, so the table
	 * prefix keeps sites apart. MySQL allows 64 characters, so a long prefix
	 * is cut from the front, keeping the post ID.
	 *
	 * @since 0.37.0
	 * @since TBD    Takes a scope, so other work on an event, such as writing its repeat rules, has its own lock.
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $scope   What the lock serializes. Defaults to RSVP capacity changes.
	 */
	public function __construct( int $post_id, string $scope = 'rsvp' ) {
		global $wpdb;

		$this->name = substr( sprintf( '%sgatherpress_%s_%d', $wpdb->prefix, $scope, $post_id ), -64 );
	}

	/**
	 * Runs a callback while holding the event's lock for this scope.
	 *
	 * When the lock is not granted in time, the fallback runs instead, so the
	 * callback never runs unlocked. A run inside another run of the same lock
	 * runs straight away.
	 *
	 * @since 0.37.0
	 * @since TBD    Re-entrant by the lock's name, so each scope is held separately.
	 *
	 * @param callable      $callback The code to run.
	 * @param callable|null $fallback Optional. What to run when the lock is not granted.
	 *
	 * @return mixed The callback's return value, or the fallback's.
	 */
	public function run( callable $callback, ?callable $fallback = null ): mixed {
		global $wpdb;

		// Re-entrant, so code holding the lock can call code that takes it.
		if ( isset( self::$held[ $this->name ] ) ) {
			return $callback();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
		$granted = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $this->name, self::TIMEOUT ) );

		// MySQL returns 1 when granted, 0 on timeout and NULL on error. SQLite's
		// stand-in returns a non-numeric string, which counts as granted.
		if ( null === $granted || '0' === (string) $granted ) {
			return $fallback ? $fallback() : null;
		}

		self::$held[ $this->name ] = true;

		try {
			return $callback();
		} finally {
			unset( self::$held[ $this->name ] );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock, not data.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->name ) );
		}
	}
}
