<?php
/**
 * Plugin Name: GatherPress E2E Mail Failure
 * Description: Keeps GatherPress emails from being queued. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Mail_Failure;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

use GatherPress\Core\Mailer;

/**
 * Refuse to schedule an email job, as WordPress does when it can't save it.
 *
 * @since TBD
 *
 * @param mixed  $pre   What an earlier filter decided.
 * @param object $event The job.
 *
 * @return mixed False for an email job.
 */
function refuse( mixed $pre, object $event ): mixed {
	return Mailer::JOB_HOOK === $event->hook ? false : $pre;
}

add_filter( 'pre_schedule_event', __NAMESPACE__ . '\refuse', 10, 2 );
