<?php
/**
 * Plugin Name: GatherPress E2E Mail Log
 * Description: Keeps outgoing emails instead of sending them, so end-to-end tests can read them. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it: PHPUnit runs in the same site and tests real mail calls.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Mail_Log;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use GatherPress\Core\Event\Reminder;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use WP_REST_Request;

const OPTION_PREFIX = 'gatherpress_e2e_mail_';

// The mail route runs the jobs, so WP-Cron must not run the same ones meanwhile.
remove_action( 'init', 'wp_cron' );

/**
 * Keep an email instead of sending it.
 *
 * @since TBD
 *
 * @param bool|null            $sent What an earlier filter decided.
 * @param array<string, mixed> $mail The `wp_mail()` arguments.
 *
 * @return bool True, as for a sent email.
 */
function keep( ?bool $sent, array $mail ): bool {
	unset( $sent );

	// An option each, so two requests sending at once don't overwrite each other.
	add_option(
		OPTION_PREFIX . wp_generate_uuid4(),
		array(
			'to'      => implode( ', ', (array) $mail['to'] ),
			'subject' => $mail['subject'],
			'message' => $mail['message'],
		),
		'',
		false
	);

	return true;
}
add_filter( 'pre_wp_mail', __NAMESPACE__ . '\keep', 10, 2 );

/**
 * Run the queued email jobs, and those they queue for the next batch.
 *
 * Without the wait before a schedule change's emails, whose own job queues them.
 *
 * @since TBD
 *
 * @return void
 */
function run_jobs(): void {
	do {
		$ran = false;

		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks[ Schedule_Change_Job::HOOK ] ?? array() as $job ) {
				wp_unschedule_event( $time, Schedule_Change_Job::HOOK, $job['args'] );
				Schedule_Change_Job::get_instance()->run( ...$job['args'] );
				$ran = true;
			}

			foreach ( $hooks[ Schedule_Notifier::JOB_HOOK ] ?? array() as $job ) {
				wp_unschedule_event( $time, Schedule_Notifier::JOB_HOOK, $job['args'] );
				Schedule_Notifier::get_instance()->notify( ...$job['args'] );
				$ran = true;
			}

			foreach ( $hooks[ Mailer::JOB_HOOK ] ?? array() as $job ) {
				wp_unschedule_event( $time, Mailer::JOB_HOOK, $job['args'] );
				Mailer::get_instance()->process_job( ...$job['args'] );
				$ran = true;
			}
		}
	} while ( $ran );
}

/**
 * Run the hourly check for reminders now, if GatherPress has it scheduled.
 *
 * @since TBD
 *
 * @return void
 */
function run_reminders(): void {
	if ( wp_next_scheduled( Reminder::SWEEP_ACTION ) ) {
		Reminder::get_instance()->sweep();
	}
}

/**
 * The kept emails whose text or subject has a string in it.
 *
 * @since TBD
 *
 * @param WP_REST_Request $request The request, with the string in `search`, and `reminders` to check for those first.
 *
 * @return array<int, array<string, string>> Each email's `to`, `subject` and `message`, in recipient order.
 */
function read( WP_REST_Request $request ): array {
	global $wpdb;

	if ( $request->get_param( 'reminders' ) ) {
		run_reminders();
	}

	run_jobs();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
	$names  = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT option_name FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( OPTION_PREFIX ) . '%'
		)
	);
	$search = (string) $request->get_param( 'search' );
	$mails  = array_filter(
		array_map( 'get_option', $names ),
		static fn( array $mail ): bool => str_contains( $mail['subject'] . $mail['message'], $search )
	);

	usort( $mails, static fn( array $a, array $b ): int => $a['to'] <=> $b['to'] );

	return $mails;
}

/**
 * Delete the kept emails when the plugin is deactivated.
 *
 * @since TBD
 *
 * @return void
 */
function clear(): void {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test data.
	$wpdb->query(
		$wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s',
			$wpdb->options,
			$wpdb->esc_like( OPTION_PREFIX ) . '%'
		)
	);
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\clear' );

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'gatherpress-e2e/v1',
			'/mail',
			array(
				'methods'             => 'GET',
				'callback'            => __NAMESPACE__ . '\read',
				'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
			)
		);
	}
);
