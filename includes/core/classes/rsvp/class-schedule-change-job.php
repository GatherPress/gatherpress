<?php
/**
 * Finishes moving and canceling RSVPs in the background after a schedule change.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;

/**
 * Class Schedule_Change_Job.
 *
 * `Schedule_Change::finish()` schedules the job before it changes any RSVP, and
 * clears it once it's through. So the job runs only when there were too many
 * RSVPs for one request, or when the request was cut short.
 *
 * @since TBD
 */
final class Schedule_Change_Job {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Cron action that carries on with an event's RSVPs.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const HOOK = 'gatherpress_finish_schedule_change';

	/**
	 * How long after a request starts on the RSVPs the job checks that it finished, in seconds.
	 *
	 * Twice as long after each time the job itself doesn't.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const CHECK_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * How many times in a row the job is tried again without getting further, before it's left to the organizer.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const MAX_RETRIES = 5;

	/**
	 * How long the job takes at most before it leaves the rest to its next run, in seconds.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const TIME_LIMIT = 20;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ), 10, 2 );
	}

	/**
	 * Carry on with an event's RSVPs.
	 *
	 * In several goes, each with the schedule's lock of its own, so people who
	 * respond meanwhile get their turn.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 * @param int $retries Optional. How many times in a row this has been tried again. Default 0.
	 *
	 * @return void
	 */
	public function run( int $post_id, int $retries = 0 ): void {
		$end    = microtime( true ) + self::TIME_LIMIT;
		$change = new Schedule_Change( $post_id );
		$rules  = ( new Event( $post_id ) )->rules();

		// First, since WP-Cron has dropped this run's event, and a run that is cut short can't schedule another.
		if ( $retries < self::MAX_RETRIES ) {
			$this->check_later( $post_id, $retries + 1 );
		}

		do {
			$changed = array();

			$rules->locked(
				static function () use ( $change, &$changed ): bool {
					$changed = $change->finish();

					return true;
				}
			);
		} while ( $changed && $change->carries_on() && microtime( true ) < $end );
	}

	/**
	 * Schedule the job in case the request that is about to change the RSVPs is cut short.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 * @param int $retries Optional. How many times in a row the job has been tried again. Default 0.
	 *
	 * @return void
	 */
	public function check_later( int $post_id, int $retries = 0 ): void {
		$this->schedule( $post_id, self::CHECK_DELAY * 2 ** $retries, $retries );
	}

	/**
	 * Schedule the job for now, for the RSVPs a request has no time left for.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function carry_on( int $post_id ): void {
		$this->schedule( $post_id, 0, 0 );
	}

	/**
	 * Drop an event's job.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function clear( int $post_id ): void {
		foreach ( range( 0, self::MAX_RETRIES ) as $retries ) {
			wp_clear_scheduled_hook( self::HOOK, array( $post_id, $retries ) );
		}
	}

	/**
	 * Whether an event's RSVPs are still being moved or canceled.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True while the job is scheduled.
	 */
	public function is_scheduled( int $post_id ): bool {
		foreach ( range( 0, self::MAX_RETRIES ) as $retries ) {
			if ( false !== wp_next_scheduled( self::HOOK, array( $post_id, $retries ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Schedule an event's job, in place of any it has.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 * @param int $delay   How many seconds from now it runs.
	 * @param int $retries How many times in a row it has been tried again.
	 *
	 * @return void
	 */
	private function schedule( int $post_id, int $delay, int $retries ): void {
		$time = time() + $delay;
		$args = array( $post_id, $retries );

		// Cleared first, since WordPress refuses a second one within ten minutes.
		$this->clear( $post_id );

		// WP-Cron can fail transiently, so try once more, as `Mailer` does.
		if ( ! wp_schedule_single_event( $time, self::HOOK, $args ) ) {
			wp_schedule_single_event( $time, self::HOOK, $args );
		}
	}
}
