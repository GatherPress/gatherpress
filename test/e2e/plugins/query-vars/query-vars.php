<?php
/**
 * Plugin Name: GatherPress E2E Query Vars
 * Description: Registers types and taxonomies with their own query var or no rewrites, or that nest. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Query_Vars;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function (): void {
		register_post_type(
			'e2e_host',
			array(
				'label'        => 'Hosts',
				'public'       => true,
				'show_in_rest' => true,
				'query_var'    => false,
				'rewrite'      => array( 'slug' => 'host' ),
				'supports'     => array( 'title', 'editor', 'gatherpress-shadow-source' ),
			)
		);

		$event = array(
			'public'       => true,
			'show_in_rest' => true,
			// Their query vars are `category_name` and `tag`, so they have other names too.
			'taxonomies'   => array( 'category', 'post_tag' ),
			'supports'     => array( 'title', 'editor', 'custom-fields', 'gatherpress-event-date' ),
		);

		register_post_type(
			'e2e_renamed',
			array(
				'label'     => 'Renamed',
				'query_var' => 'meetup',
				'rewrite'   => array( 'slug' => 'renamed-event' ),
			) + $event
		);
		register_post_type(
			'e2e_disabled',
			array(
				'label'     => 'Disabled',
				'query_var' => false,
				'rewrite'   => array( 'slug' => 'disabled-event' ),
			) + $event
		);
		register_post_type(
			'e2e_nested',
			array(
				'label'        => 'Nested',
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'nested-event' ),
				'supports'     => array_merge( $event['supports'], array( 'page-attributes' ) ),
			) + $event
		);
		register_taxonomy(
			'e2e_track',
			array( 'e2e_renamed', 'e2e_disabled' ),
			array(
				'label'        => 'Tracks',
				'show_in_rest' => true,
				'query_var'    => false,
				'rewrite'      => array( 'slug' => 'track' ),
			)
		);
		register_taxonomy(
			'e2e_series',
			array( 'e2e_disabled' ),
			array(
				'label'        => 'Series',
				'show_in_rest' => true,
				'rewrite'      => false,
			)
		);
	}
);

// Lets an event have hosts, which gives each host a calendar feed.
add_filter(
	'gatherpress_shadow_taxonomy_object_types',
	static fn( array $types, string $source ): array => 'e2e_host' === $source
		? array_merge( $types, array( 'e2e_renamed', 'e2e_disabled' ) )
		: $types,
	10,
	2
);
