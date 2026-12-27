<?php
/**
 * Plugin Name: GatherPress E2E Event Field
 * Description: Registers a Speaker field for events, as another plugin would. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Event_Field;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function (): void {
		register_post_meta(
			'gatherpress_event',
			'e2e_speaker',
			array(
				'label'        => 'Speaker',
				'show_in_rest' => true,
				'single'       => true,
				'type'         => 'string',
			)
		);
	}
);
