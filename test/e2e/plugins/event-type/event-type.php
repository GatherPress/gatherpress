<?php
/**
 * Plugin Name: GatherPress E2E Event Type
 * Description: Registers an event post type with every GatherPress event support. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Event_Type;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function (): void {
		register_post_type(
			'e2e_talk',
			array(
				'label'        => 'Talks',
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'talk' ),
				'supports'     => array(
					'title',
					'editor',
					'gatherpress-event-date',
					'gatherpress-rsvp',
					'gatherpress-venue',
					'gatherpress-online-event',
				),
			)
		);
	}
);
