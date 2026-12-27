<?php
/**
 * Plugin Name: GatherPress E2E RSVP Interruption
 * Description: Ends a request once it has moved or canceled one RSVP of a removed occurrence. For tests only.
 *
 * As when the server stops it, no `finally` block or later code runs.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Rsvp_Interruption;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

add_action(
	'gatherpress_rsvp_schedule_changed',
	static function (): never {
		status_header( 500 );
		exit;
	}
);
