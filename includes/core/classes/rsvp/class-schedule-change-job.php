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
	 * @since TBD
	 *
	 * @var int
	 */
	const CHECK_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * How long after the job itself starts it checks again, in seconds.
	 *
	 * Longer, so one that is cut short every time doesn't keep a site busy.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const RECHECK_DELAY = HOUR_IN_SECONDS;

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
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Carry on with an event's RSVPs.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function run( int $post_id ): void {
		$done = ( new Event( $post_id ) )->rules()->locked(
			static function () use ( $post_id ): bool {
				( new Schedule_Change( $post_id ) )->finish();

				return true;
			}
		);

		// Another request holds the schedule's lock. When it's a save, it carries on with them itself.
		if ( true !== $done ) {
			$this->check_later( $post_id );
		}
	}

	/**
	 * Schedule the job in case the request that is about to change the RSVPs is cut short.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return void
	 */
	public function check_later( int $post_id ): void {
		$this->schedule( $post_id, wp_doing_cron() ? self::RECHECK_DELAY : self::CHECK_DELAY );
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
		$this->schedule( $post_id, 0 );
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
		wp_clear_scheduled_hook( self::HOOK, array( $post_id ) );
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
		return false !== wp_next_scheduled( self::HOOK, array( $post_id ) );
	}

	/**
	 * Schedule an event's job, in place of any it has.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 * @param int $delay   How many seconds from now it runs.
	 *
	 * @return void
	 */
	private function schedule( int $post_id, int $delay ): void {
		// Cleared first, since WordPress refuses a second one within ten minutes.
		$this->clear( $post_id );
		wp_schedule_single_event( time() + $delay, self::HOOK, array( $post_id ) );
	}
}
