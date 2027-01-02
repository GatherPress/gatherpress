<?php
/**
 * Plugin Name: GatherPress E2E Event Type
 * Description: Registers event post types with GatherPress's event supports. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * Meetups take capabilities of their own, which only administrators and the
 * Meetup Manager role have. A Meetup Manager publishes meetups without
 * `publish_posts` (#3197).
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

add_action(
	'init',
	static function (): void {
		register_post_type(
			'e2e_meetup',
			array(
				'label'           => 'Meetups',
				'public'          => true,
				'show_in_rest'    => true,
				// Query-string links, so no rewrite rules need flushing.
				'rewrite'         => false,
				'capability_type' => array( 'e2e_meetup', 'e2e_meetups' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'editor', 'gatherpress-event-date' ),
			)
		);

		if ( ! get_role( 'e2e_meetup_manager' ) ) {
			add_role( 'e2e_meetup_manager', 'Meetup Manager', array_fill_keys( meetup_caps(), true ) );
		}

		$admin = get_role( 'administrator' );

		foreach ( meetup_caps() as $cap ) {
			$admin->add_cap( $cap );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		remove_role( 'e2e_meetup_manager' );

		$admin = get_role( 'administrator' );

		foreach ( meetup_caps() as $cap ) {
			if ( 'read' !== $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}
);

/**
 * The capabilities of a Meetup Manager: meetups only, no posts.
 *
 * @since TBD
 *
 * @return string[] The capabilities.
 */
function meetup_caps(): array {
	$caps = array( 'read' );

	$kinds = array( 'edit', 'edit_others', 'edit_published', 'publish', 'delete', 'delete_others', 'delete_published' );

	foreach ( $kinds as $kind ) {
		$caps[] = $kind . '_e2e_meetups';
	}

	return $caps;
}
