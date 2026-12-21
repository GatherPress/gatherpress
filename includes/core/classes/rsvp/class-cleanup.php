<?php
/**
 * Class responsible for scheduling rsvp cleanup cron jobs.
 *
 * @since 0.34.0
 *
 * @package GatherPress\Core\Rsvp
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;

/**
 * Class Cleanup.
 *
 * @since 0.34.0
 *
 * This class manages rsvp cleanup events.
 */
final class Cleanup {

	use Singleton;

	/**
	 * Initializes hooks needed for the cleanup cron event.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Sets up WordPress action hooks for managing cron scheduling and cleanup operations.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	private function setup_hooks(): void {
		add_action( 'init', array( $this, 'schedule_cleanup_cron' ) );
		add_action( 'gatherpress_rsvp_cleanup', array( $this, 'rsvp_cleanup' ), 10, 0 );
		add_action( 'update_option_gatherpress_settings', array( $this, 'reschedule_cleanup_cron' ), 10, 2 );
	}

	/**
	 * Cleans up old RSVP entries by removing comments and their associated metadata.
	 *
	 * This method performs the following steps:
	 * 1. Retrieves all RSVPs with a comment status of 'hold' and a date before today.
	 * 2. Filters the retrieved RSVPs to those whose confirmation link went out more than 24 hours ago,
	 *    leaving out any a moderator unapproved.
	 * 3. Deletes the filtered RSVP comments along with their associated metadata.
	 *
	 * @since 0.34.0
	 * @since 0.37.3    Keeps an RSVP a moderator unapproved.
	 *
	 * @return void
	 */
	public function rsvp_cleanup(): void {
		// Perform cleanup.
		$rsvp_query = Query::get_instance();
		$rsvps      = $rsvp_query->get_rsvps(
			array(
				// 1. Find all rsvps with comment approved = 0.
				'status'     => 'hold',
				'date_query' => array(
					'before' => array(
						'year'  => gmdate( 'Y' ),
						'month' => gmdate( 'm' ),
						'day'   => gmdate( 'd' ),
					),
				),
			)
		);

		// 2. Further filter by those whose link went out more than 24hrs ago,
		// so a link sent late isn't left pointing at a deleted RSVP. Keep one a
		// moderator unapproved: it was confirmed, and deleting it would let the
		// person send the form again and confirm a new one.
		$rsvps = array_filter(
			$rsvps,
			static function ( $rsvp ): bool {
				$token = new Token( (int) $rsvp->comment_ID );
				$diff  = strtotime( 'now' ) - $token->get_issued_time();

				return $diff >= HOUR_IN_SECONDS * 24 && ! $token->is_moderated();
			}
		);

		// 3. Delete RSVP comment + associated meta.
		foreach ( $rsvps as $rsvp ) {
			$meta_keys = array_keys( get_comment_meta( $rsvp->comment_ID ) );

			foreach ( $meta_keys as $meta_key ) {
				// A numeric meta key comes back from `array_keys()` as an int.
				delete_comment_meta( $rsvp->comment_ID, (string) $meta_key );
			}

			wp_delete_comment( $rsvp->comment_ID, true );
		}

		// Schedule the next event.
		wp_clear_scheduled_hook( 'gatherpress_rsvp_cleanup' );
		$this->schedule_cleanup_cron();
	}

	/**
	 * Determines if rsvp cleanup is enabled and schedules the next cleanup event.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function schedule_cleanup_cron(): void {
		$settings = Settings::get_instance();
		$switch   = $settings->get( 'enable_rsvp_cleanup' );

		if ( 'enabled' === $switch && ! wp_next_scheduled( 'gatherpress_rsvp_cleanup' ) ) {
			$frequency       = $settings->get( 'rsvp_cleanup_frequency' );
			$interval        = $settings->get( 'rsvp_cleanup_multiplier' );
			$time_in_seconds = $this->convert_to_seconds( $frequency, $interval );

			wp_schedule_single_event( time() + $time_in_seconds, 'gatherpress_rsvp_cleanup' );
		}
	}

	/**
	 * Converts a frequency and interval into the equivalent number of seconds.
	 *
	 * This method calculates the total seconds for a given frequency and
	 * multiplier interval. Supported frequencies include 'hourly', 'daily',
	 * 'weekly', 'monthly', and 'yearly'.
	 *
	 * @since 0.34.0
	 *
	 * @param string $frequency The recurrence frequency (e.g., 'hourly', 'daily').
	 * @param int    $interval The interval multiplier for the frequency.
	 *
	 * @return int The total number of seconds, or 0 if the frequency is not recognized.
	 */
	private function convert_to_seconds( string $frequency, int $interval ): int {
		// Assign per-arm and return once so the dispatch isn't a five-arm
		// return chain.
		$multiplier = match ( $frequency ) {
			'daily'   => DAY_IN_SECONDS,
			'weekly'  => WEEK_IN_SECONDS,
			'monthly' => MONTH_IN_SECONDS,
			'yearly'  => YEAR_IN_SECONDS,
			// 'hourly' and any unrecognized frequency fall back to hourly.
			default   => HOUR_IN_SECONDS,
		};

		return $interval * $multiplier;
	}

	/**
	 * Reschedules the RSVP cleanup cron job if the interval or frequency has changed.
	 *
	 * This method checks the old and new RSVP cleanup settings for changes in the interval
	 * or frequency. If a change is detected, it clears the existing scheduled cron job
	 * and schedules a new one with the updated settings.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, bool|int|string> $old_value The previous RSVP cleanup settings including interval and
	 *                                                  frequency.
	 * @param array<string, bool|int|string> $new_value The updated RSVP cleanup settings including interval and
	 *                                                  frequency.
	 *
	 * @return void
	 */
	public function reschedule_cleanup_cron( $old_value, $new_value ): void {
		$old_interval  = $old_value['rsvp_cleanup_multiplier'] ?? null;
		$new_interval  = $new_value['rsvp_cleanup_multiplier'] ?? null;
		$old_frequency = $old_value['rsvp_cleanup_frequency'] ?? null;
		$new_frequency = $new_value['rsvp_cleanup_frequency'] ?? null;

		if ( $old_interval !== $new_interval || $old_frequency !== $new_frequency ) {
			wp_clear_scheduled_hook( 'gatherpress_rsvp_cleanup' );
			$this->schedule_cleanup_cron();
		}
	}
}
