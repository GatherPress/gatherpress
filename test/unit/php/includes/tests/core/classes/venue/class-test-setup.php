<?php
/**
 * Class handles unit tests for GatherPress\Core\Venue\Setup.
 *
 * @package GatherPress\Core\Venue
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Venue;

use GatherPress\Core\Event;
use GatherPress\Core\Setup as Core_Setup;
use GatherPress\Core\Venue\Map\Setup as Map_Setup;
use GatherPress\Core\Venue\Meta;
use GatherPress\Core\Venue\Setup;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_Block;
use WP_Block_Patterns_Registry;
use WP_Error;
use WP_Query;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Terms_Controller;
use WP_Sitemaps_Taxonomies;
use WP_Term;

/**
 * Class Test_Setup.
 *
 * @group multisite
 * @coversDefaultClass \GatherPress\Core\Venue\Setup
 */
class Test_Setup extends Base {

	/**
	 * Venue\Setup hands the map subsystem off to `Map\Setup` and the
	 * meta surface off to `Venue\Meta`. Per-sibling internals are
	 * proved by their own test classes.
	 *
	 * @covers ::__construct
	 * @covers ::instantiate_classes
	 *
	 * @return void
	 */
	public function test_instantiate_classes_hands_off_to_siblings(): void {
		// Force the method to run inside the test's coverage window —
		// Setup is a singleton cached during plugin bootstrap, so
		// `get_instance()` here returns the cached instance and doesn't
		// re-fire the constructor.
		Utility::invoke_hidden_method( Setup::get_instance(), 'instantiate_classes' );

		$this->assertInstanceOf(
			Map_Setup::class,
			Map_Setup::get_instance(),
			'Map\Setup must be instantiated so the map subsystem is wired.'
		);
		$this->assertInstanceOf(
			Meta::class,
			Meta::get_instance(),
			'Venue\Meta must be instantiated so meta registration is wired.'
		);
	}

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Setup::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => sprintf( 'save_post_%s', Venue::POST_TYPE ),
				'priority' => 10,
				'callback' => array( $instance, 'maybe_apply_venue_template' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'register_post_type' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 9,
				'callback' => array( $instance, 'maybe_link_shadow_source_support' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'register_taxonomy' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'register_starter_pattern' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_editor_settings_all',
				'priority' => 10,
				'callback' => array( $instance, 'add_editor_settings' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'gatherpress_shadow_taxonomy_object_types',
				'priority' => 10,
				'callback' => array( $instance, 'attach_venue_taxonomy_to_event_types' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'rest_api_init',
				'priority' => 10,
				'callback' => array( $instance, 'register_password_protected_venue_rest_hooks' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'post_class',
				'priority' => 10,
				'callback' => array( $instance, 'hide_password_protected_venue_class' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'pre_get_posts',
				'priority' => 11,
				'callback' => array( $instance, 'leave_password_protected_events_out' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/post-terms',
				'priority' => 10,
				'callback' => array( $instance, 'hide_password_protected_venue_post_terms' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_terms_args',
				'priority' => 10,
				'callback' => array( $instance, 'leave_unviewable_venue_terms_out' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'pre_handle_404',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_archive' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_request_before_callbacks',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_term_route' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_term_search_query',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_terms_from_rest' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for maybe_link_shadow_source_support — venue support implicitly
	 * declares gatherpress-shadow-source so the shadow-taxonomy primitive
	 * wires up automatically for venue post types.
	 *
	 * @covers ::maybe_link_shadow_source_support
	 *
	 * @return void
	 */
	public function test_maybe_link_shadow_source_support(): void {
		$instance = Setup::get_instance();

		// A venue post type carries gatherpress-venue-information and should be auto-linked.
		$instance->maybe_link_shadow_source_support( Venue::POST_TYPE );

		$this->assertTrue(
			post_type_supports( Venue::POST_TYPE, 'gatherpress-shadow-source' ),
			'Failed to assert venue post type implicitly declares gatherpress-shadow-source.'
		);
	}

	/**
	 * Coverage for maybe_link_shadow_source_support — bails when the post type
	 * does not declare gatherpress-venue-information.
	 *
	 * @covers ::maybe_link_shadow_source_support
	 *
	 * @return void
	 */
	public function test_maybe_link_shadow_source_support_skips_unsupported_post_type(): void {
		$instance = Setup::get_instance();

		$instance->maybe_link_shadow_source_support( 'post' );

		$this->assertFalse(
			post_type_supports( 'post', 'gatherpress-shadow-source' ),
			'Failed to assert non-venue post type is not auto-linked.'
		);
	}

	/**
	 * Coverage for register_post_type method.
	 *
	 * @covers ::register_post_type
	 *
	 * @return void
	 */
	public function test_register_post_type(): void {
		$instance = Setup::get_instance();

		unregister_post_type( Venue::POST_TYPE );

		$this->assertFalse( post_type_exists( Venue::POST_TYPE ), 'Failed to assert that post type does not exist.' );

		$instance->register_post_type();

		$this->assertTrue( post_type_exists( Venue::POST_TYPE ), 'Failed to assert that post type exists.' );
		$this->assertFalse(
			get_post_type_object( Venue::POST_TYPE )->randomable,
			'Failed to assert venues are kept out of the random redirect.'
		);
	}


	/**
	 * Coverage for register_taxonomy method.
	 *
	 * @covers ::register_taxonomy
	 *
	 * @return void
	 */
	public function test_register_taxonomy(): void {
		$instance = Setup::get_instance();

		unregister_taxonomy( Venue::TAXONOMY );

		$this->assertFalse( taxonomy_exists( Venue::TAXONOMY ), 'Failed to assert that taxonomy does not exist.' );

		$instance->register_taxonomy();

		$this->assertTrue( taxonomy_exists( Venue::TAXONOMY ), 'Failed to assert that taxonomy exists.' );

		// Verify taxonomy properties needed for Query Loop block integration.
		$taxonomy = get_taxonomy( Venue::TAXONOMY );

		$this->assertTrue(
			$taxonomy->publicly_queryable,
			'Taxonomy should be publicly queryable for Query Loop block taxonomy filters.'
		);
		$this->assertFalse(
			$taxonomy->rewrite,
			'Taxonomy rewrite should be disabled to prevent public archive URLs.'
		);
		$this->assertTrue(
			$taxonomy->show_in_rest,
			'Taxonomy should be available in REST API.'
		);
		$this->assertFalse(
			$taxonomy->show_ui,
			'Taxonomy should remain hidden from admin UI as a shadow taxonomy.'
		);
	}

	/**
	 * Filter callbacks may return entries that aren't valid pattern
	 * definitions (missing `name`, non-array values). The registration
	 * loop must skip those gracefully so one bad entry from a
	 * third-party filter doesn't bring down the rest of the chooser.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_skips_malformed_filter_entries(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'gatherpress/venue-with-map' ) ) {
			$registry->unregister( 'gatherpress/venue-with-map' );
		}

		$inject_garbage = static function ( array $patterns ): array {
			$patterns[] = array( 'title' => 'No name key — must be skipped.' );
			$patterns[] = 'not-an-array — must be skipped.';
			return $patterns;
		};

		add_filter( 'gatherpress_venue_starter_patterns', $inject_garbage );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_venue_starter_patterns', $inject_garbage );

		$this->assertTrue(
			$registry->is_registered( 'gatherpress/venue-with-map' ),
			'Bundled pattern should still register when filter entries before/after it are malformed.'
		);

		$registry->unregister( 'gatherpress/venue-with-map' );
	}

	/**
	 * Bails before registering when no post type declares
	 * `gatherpress-venue-information` support. Without the guard,
	 * `register_block_pattern` would be called with an empty
	 * `postTypes` array and the chooser modal would have no
	 * post-type scope to match against.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_bails_without_supported_post_types(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'gatherpress/venue-with-map' ) ) {
			$registry->unregister( 'gatherpress/venue-with-map' );
		}

		// Strip the support from every post type that currently declares
		// it so `get_post_types_by_support()` returns an empty array.
		$supported = get_post_types_by_support( 'gatherpress-venue-information' );
		foreach ( $supported as $post_type ) {
			remove_post_type_support( $post_type, 'gatherpress-venue-information' );
		}

		$instance->register_starter_pattern();

		$this->assertFalse(
			$registry->is_registered( 'gatherpress/venue-with-map' ),
			'Starter pattern must not be registered when no post type declares the venue-information support.'
		);

		// Restore support.
		foreach ( $supported as $post_type ) {
			add_post_type_support( $post_type, 'gatherpress-venue-information' );
		}
	}

	/**
	 * Registers the user-facing starter pattern scoped to core/post-content
	 * and every post type declaring `gatherpress-venue-information` so the
	 * starter pattern modal surfaces it on new venues.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'gatherpress/venue-with-map' ) ) {
			$registry->unregister( 'gatherpress/venue-with-map' );
		}

		$instance->register_starter_pattern();

		$this->assertTrue(
			$registry->is_registered( 'gatherpress/venue-with-map' ),
			'Starter pattern should be registered.'
		);

		$pattern = $registry->get_registered( 'gatherpress/venue-with-map' );

		$this->assertContains(
			'core/post-content',
			$pattern['blockTypes'],
			'Starter pattern must scope to core/post-content so the chooser modal surfaces it.'
		);
		$this->assertContains(
			Venue::POST_TYPE,
			$pattern['postTypes'],
			'Starter pattern must scope to gatherpress_venue post type.'
		);

		$registry->unregister( 'gatherpress/venue-with-map' );
	}

	/**
	 * Third parties can append their own pattern definitions via the
	 * `gatherpress_venue_starter_patterns` filter without having to
	 * call `register_block_pattern()` themselves.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_filter_extends(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'unit-test/extra-venue-pattern' ) ) {
			$registry->unregister( 'unit-test/extra-venue-pattern' );
		}

		$append_pattern = static function ( array $patterns ): array {
			$patterns[] = array(
				'name'        => 'unit-test/extra-venue-pattern',
				'title'       => 'Extra Venue Pattern',
				'description' => 'Added through the filter.',
				'content'     => '<!-- wp:paragraph --><p>Extra</p><!-- /wp:paragraph -->',
			);
			return $patterns;
		};

		add_filter( 'gatherpress_venue_starter_patterns', $append_pattern );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_venue_starter_patterns', $append_pattern );

		$this->assertTrue(
			$registry->is_registered( 'unit-test/extra-venue-pattern' ),
			'Patterns appended via the filter must be registered alongside the bundled defaults.'
		);

		$registry->unregister( 'unit-test/extra-venue-pattern' );
	}

	/**
	 * A filter-supplied definition carrying its own `postTypes` key
	 * registers against exactly those slugs, while definitions without
	 * one keep the full `gatherpress-venue-information` support list.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_honors_per_pattern_post_types(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'unit-test/scoped-venue-pattern' ) ) {
			$registry->unregister( 'unit-test/scoped-venue-pattern' );
		}

		$append_pattern = static function ( array $patterns ): array {
			$patterns[] = array(
				'name'      => 'unit-test/scoped-venue-pattern',
				'title'     => 'Scoped Venue Pattern',
				'content'   => '<!-- wp:paragraph --><p>Scoped</p><!-- /wp:paragraph -->',
				'postTypes' => array( 'my_custom_venue' ),
			);
			return $patterns;
		};

		add_filter( 'gatherpress_venue_starter_patterns', $append_pattern );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_venue_starter_patterns', $append_pattern );

		$this->assertSame(
			array( 'my_custom_venue' ),
			$registry->get_registered( 'unit-test/scoped-venue-pattern' )['postTypes'],
			'The per-pattern postTypes key must narrow registration to those slugs only.'
		);
		$this->assertContains(
			Venue::POST_TYPE,
			$registry->get_registered( 'gatherpress/venue-with-map' )['postTypes'],
			'Definitions without postTypes keep the support-resolved list.'
		);

		$registry->unregister( 'unit-test/scoped-venue-pattern' );
	}

	/**
	 * The `gatherpress_venue_starter_patterns` filter passes the array of
	 * post types about to receive the registered patterns as its second
	 * argument, so consumers can vary the returned patterns based on which
	 * venue-acting post types are in scope.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_filter_receives_post_types(): void {
		$instance        = Setup::get_instance();
		$captured_pt_arg = null;

		$capture_post_types = static function ( array $patterns, array $post_types ) use ( &$captured_pt_arg ): array {
			$captured_pt_arg = $post_types;
			return $patterns;
		};

		add_filter( 'gatherpress_venue_starter_patterns', $capture_post_types, 10, 2 );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_venue_starter_patterns', $capture_post_types, 10 );

		$this->assertIsArray(
			$captured_pt_arg,
			'Filter must receive the post-type array as its second argument.'
		);
		$this->assertContains(
			Venue::POST_TYPE,
			$captured_pt_arg,
			'Post-type array must include every post type declaring gatherpress-venue-information support.'
		);
	}

	/**
	 * Coverage for get_venue_meta method.
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta(): void {
		$event = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_name' => 'unit-test-event',
			)
		)->get();
		wp_set_post_terms( $event->ID, 'dummy-venue', Venue::TAXONOMY );

		$venue_meta = Setup::get_instance()->get_venue_meta( $event->ID, Event::POST_TYPE );

		// Generic test for an in person event.
		$this->assertFalse( $venue_meta['isOnlineEventTerm'] );

		$venue_title = 'Unit Test Venue';

		$venue = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'unit-test-venue',
				'post_title' => $venue_title,
			)
		)->get();

		$venue_meta = Setup::get_instance()->get_venue_meta( $venue->ID, Venue::POST_TYPE );

		// Test for a venue post.
		$this->assertEquals(
			$venue_title,
			$venue_meta['name'],
			'Failed to assert venue title matches the venue meta title.'
		);
	}

	/**
	 * Coverage for get_venue_meta on a hybrid event carrying both a physical
	 * venue term and the online-event sentinel.
	 *
	 * The online state must be derived from the event object across every
	 * assigned term, so `isOnlineEventTerm` is true even when the sentinel is
	 * not the first term in the list.
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta_hybrid_is_online_true(): void {
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );
		Core_Setup::get_instance()->add_online_event_term();

		$this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'hybrid-setup-venue',
				'post_title' => 'Hybrid Setup Venue',
			)
		)->get();

		$event = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		// Attach the physical venue first so the online sentinel is not first.
		wp_set_post_terms( $event->ID, array( '_hybrid-setup-venue' ), Venue::TAXONOMY );
		wp_set_post_terms( $event->ID, array( Venue\Setup::ONLINE_EVENT_TERM_SLUG ), Venue::TAXONOMY, true );
		add_post_meta( $event->ID, 'gatherpress_online_event_link', 'https://example.com/meet' );

		// The link getter only discloses the URL in admin context, so force the
		// admin screen to surface it through get_venue_meta's onlineEventLink key.
		set_current_screen( 'edit.php' );
		$venue_meta = Setup::get_instance()->get_venue_meta( $event->ID, Event::POST_TYPE );
		set_current_screen( 'front' );

		$this->assertTrue(
			$venue_meta['isOnlineEventTerm'],
			'get_venue_meta should report online when the sentinel is present on a hybrid.'
		);
		$this->assertSame(
			'https://example.com/meet',
			$venue_meta['onlineEventLink'],
			'get_venue_meta should surface the online link for a hybrid.'
		);
	}

	/**
	 * Coverage for get_venue_meta method with valid JSON venue information.
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta_with_venue_info_json(): void {
		$venue_title = 'Unit Test Venue With Info';

		$venue = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'unit-test-venue-with-info',
				'post_title' => $venue_title,
			)
		)->get();

		add_post_meta( $venue->ID, 'gatherpress_address', '123 Test Street, Test City, TS 12345' );
		add_post_meta( $venue->ID, 'gatherpress_phone', '555-123-4567' );
		add_post_meta( $venue->ID, 'gatherpress_website', 'https://example.com' );
		add_post_meta( $venue->ID, 'gatherpress_latitude', '40.7128' );
		add_post_meta( $venue->ID, 'gatherpress_longitude', '-74.006' );

		$venue_meta = Setup::get_instance()->get_venue_meta( $venue->ID, Venue::POST_TYPE );

		$this->assertEquals(
			$venue_title,
			$venue_meta['name'],
			'Failed to assert venue title matches.'
		);
		$this->assertEquals(
			'123 Test Street, Test City, TS 12345',
			$venue_meta['address'],
			'Failed to assert full_address matches.'
		);
		$this->assertEquals(
			'555-123-4567',
			$venue_meta['phone'],
			'Failed to assert phone_number matches.'
		);
		$this->assertEquals(
			'https://example.com',
			$venue_meta['website'],
			'Failed to assert website matches.'
		);
		$this->assertEquals(
			'40.7128',
			$venue_meta['latitude'],
			'Failed to assert latitude matches.'
		);
		$this->assertEquals(
			'-74.006',
			$venue_meta['longitude'],
			'Failed to assert longitude matches.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template method.
	 *
	 * Verifies that the venue template content is applied when a venue
	 * is saved with empty content (e.g., created via REST API).
	 *
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template(): void {
		$instance = Setup::get_instance();

		// Create a venue post with empty content (simulating REST API creation).
		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);

		$post = get_post( $post_id );

		// Call the method directly (simulating initial REST insert).
		$instance->maybe_apply_venue_template( $post_id, $post, false );

		// Refresh the post data.
		$updated_post = get_post( $post_id );

		$this->assertNotEmpty(
			$updated_post->post_content,
			'Venue with empty content should have template applied.'
		);

		$this->assertStringContainsString(
			'wp:gatherpress/venue',
			$updated_post->post_content,
			'Template content should contain venue block.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template keeping hooked blocks.
	 *
	 * A block hooked into the venue template pattern is inserted once, by the
	 * pattern registry, and survives into the seeded content.
	 *
	 * @since 0.36.1
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template_keeps_hooked_blocks(): void {
		$instance   = Setup::get_instance();
		$hook_block = static function (
			array $hooked_block_types,
			string $relative_position,
			?string $anchor_block_type,
			$context
		): array {
			if (
				is_array( $context )
				&& 'gatherpress/venue-template' === ( $context['name'] ?? '' )
				&& 'gatherpress/venue' === $anchor_block_type
				&& 'after' === $relative_position
			) {
				$hooked_block_types[] = 'core/separator';
			}

			return $hooked_block_types;
		};

		add_filter( 'hooked_block_types', $hook_block, 10, 4 );

		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);

		$instance->maybe_apply_venue_template( $post_id, get_post( $post_id ), false );

		remove_filter( 'hooked_block_types', $hook_block, 10 );

		$this->assertSame(
			1,
			substr_count( get_post( $post_id )->post_content, '<!-- wp:separator' ),
			'Failed to assert the hooked block is inserted exactly once.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template skipping updates to existing venues.
	 *
	 * When a user intentionally clears the content of an existing venue and saves,
	 * the template must NOT silently re-seed the content.
	 *
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template_skips_updates(): void {
		$instance = Setup::get_instance();

		// Factory creation triggers the save_post hook with $update=false which
		// seeds the template. Reset content directly to simulate the user having
		// cleared an existing venue and re-saved it.
		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '',
			)
		);

		$post = get_post( $post_id );
		$this->assertEmpty(
			$post->post_content,
			'Test setup failure: content should be empty before the update call.'
		);

		// Simulate an update (user saved an existing venue after clearing its content).
		$instance->maybe_apply_venue_template( $post_id, $post, true );

		$updated_post = get_post( $post_id );

		$this->assertEmpty(
			$updated_post->post_content,
			'Updates to an existing venue must not re-seed the template.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template skipping non-empty content.
	 *
	 * Verifies that the template is NOT applied when venue already has content.
	 *
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template_skips_non_empty(): void {
		$instance         = Setup::get_instance();
		$existing_content = '<!-- wp:paragraph --><p>Existing content.</p><!-- /wp:paragraph -->';

		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => $existing_content,
			)
		);

		$post = get_post( $post_id );

		$instance->maybe_apply_venue_template( $post_id, $post, false );

		// Content should remain unchanged.
		$updated_post = get_post( $post_id );

		$this->assertSame(
			$existing_content,
			$updated_post->post_content,
			'Venue with existing content should not be modified.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template skipping draft posts.
	 *
	 * Verifies that the template is NOT applied to draft venues.
	 *
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template_skips_drafts(): void {
		$instance = Setup::get_instance();

		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'draft',
				'post_content' => '',
			)
		);

		$post = get_post( $post_id );

		$instance->maybe_apply_venue_template( $post_id, $post, false );

		// Content should remain empty for drafts.
		$updated_post = get_post( $post_id );

		$this->assertEmpty(
			$updated_post->post_content,
			'Draft venue should not have template applied.'
		);
	}

	/**
	 * Coverage for maybe_apply_venue_template when pattern is not registered.
	 *
	 * Verifies that the method returns early when the venue-template
	 * pattern is not found in the registry.
	 *
	 * @covers ::maybe_apply_venue_template
	 *
	 * @return void
	 */
	public function test_maybe_apply_venue_template_skips_unregistered_pattern(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		// Unregister the venue-template pattern.
		$registry->unregister( 'gatherpress/venue-template' );

		$post_id = $this->factory->post->create(
			array(
				'post_type'    => Venue::POST_TYPE,
				'post_status'  => 'publish',
				'post_content' => '',
			)
		);

		$post = get_post( $post_id );

		$instance->maybe_apply_venue_template( $post_id, $post, false );

		// Content should remain empty when pattern is not registered.
		$updated_post = get_post( $post_id );

		$this->assertEmpty(
			$updated_post->post_content,
			'Venue should not have template applied when pattern is unregistered.'
		);

		// Re-register the pattern for other tests.
		$registry->register(
			'gatherpress/venue-template',
			array(
				'title'    => 'Venue Post Default Content',
				'content'  => '<!-- wp:gatherpress/venue /-->',
				'inserter' => false,
				'source'   => 'plugin',
			)
		);
	}

	/**
	 * Coverage for add_editor_settings method.
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings(): void {
		$instance = Setup::get_instance();

		// Test with an empty settings array.
		$result = $instance->add_editor_settings( array() );

		$this->assertArrayHasKey(
			'gatherpress',
			$result,
			'Failed to assert that the gatherpress key is added to an empty settings array.'
		);
		$this->assertArrayHasKey(
			'config',
			$result['gatherpress'],
			'Failed to assert that config key is present in gatherpress settings.'
		);
		$this->assertArrayHasKey(
			'venuePostTypes',
			$result['gatherpress']['config'],
			'Failed to assert that venuePostTypes is present in gatherpress config.'
		);
		$this->assertIsArray(
			$result['gatherpress']['config']['venuePostTypes'],
			'Failed to assert that venuePostTypes is an array.'
		);
		$this->assertArrayHasKey(
			'onlineEventTermIds',
			$result['gatherpress']['config'],
			'Failed to assert that onlineEventTermIds is present in gatherpress config.'
		);
		$this->assertIsArray(
			$result['gatherpress']['config']['onlineEventTermIds'],
			'Failed to assert that onlineEventTermIds is an array.'
		);

		// Test that existing gatherpress settings are preserved and venuePostTypes is appended.
		$settings = array(
			'gatherpress' => array( 'existingKey' => 'existingValue' ),
		);
		$result   = $instance->add_editor_settings( $settings );

		$this->assertSame(
			'existingValue',
			$result['gatherpress']['existingKey'],
			'Failed to assert that existing gatherpress settings are preserved.'
		);
		$this->assertArrayHasKey(
			'venuePostTypes',
			$result['gatherpress']['config'],
			'Failed to assert that venuePostTypes is added alongside existing gatherpress settings.'
		);
		$this->assertArrayHasKey(
			'onlineEventTermIds',
			$result['gatherpress']['config'],
			'Failed to assert that onlineEventTermIds is added alongside existing settings.'
		);

		// Seed the online-event sentinel term so the term-IDs map populates,
		// exercising the non-null branch of the per-post-type resolver.
		Core_Setup::get_instance()->add_online_event_term();
		$seeded = $instance->add_editor_settings( array() );

		$this->assertIsInt(
			$seeded['gatherpress']['config']['onlineEventTermIds'][ Venue::POST_TYPE ],
			'Failed to assert that the onlineEventTermIds entry is an int for a seeded venue taxonomy.'
		);
	}

	/**
	 * Coverage for get_venue_post_from_term_slug.
	 *
	 * @covers ::get_venue_post_from_term_slug
	 *
	 * @return void
	 */
	public function test_get_venue_post_from_term_slug(): void {
		$venue  = $this->mock->post(
			array(
				'post_type' => Venue::POST_TYPE,
				'post_name' => 'unit-test',
			)
		)->get();
		$result = Setup::get_instance()->get_venue_post_from_term_slug( '_unit-test' );

		$this->assertEquals(
			$venue->ID,
			$result->ID,
			'Failed to assert that IDs match.'
		);
	}

	/**
	 * Coverage for get_venue_post_from_event_post_id.
	 *
	 * @covers ::get_venue_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_venue_post_from_event_post_id(): void {
		$instance = Setup::get_instance();
		$venue    = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'test-venue-for-event',
				'post_title' => 'Test Venue For Event',
			)
		)->get();

		$term_slug = $instance->term_slug_from_post_name( $venue->post_name );
		wp_insert_term(
			'Test Venue For Event',
			Venue::TAXONOMY,
			array( 'slug' => $term_slug )
		);

		$event = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_name' => 'test-event-with-venue',
			)
		)->get();

		wp_set_post_terms( $event->ID, $term_slug, Venue::TAXONOMY );

		$result = Setup::get_instance()->get_venue_post_from_event_post_id( $event->ID );

		$this->assertInstanceOf(
			'WP_Post',
			$result,
			'Should return a WP_Post instance.'
		);
		$this->assertEquals(
			$venue->ID,
			$result->ID,
			'Should return the correct venue post.'
		);
	}

	/**
	 * Coverage for get_venue_post_from_event_post_id when the event has no venue terms.
	 *
	 * @covers ::get_venue_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_venue_post_from_event_post_id_no_terms(): void {
		$event = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_name' => 'test-event-no-venue',
			)
		)->get();

		$result = Setup::get_instance()->get_venue_post_from_event_post_id( $event->ID );

		$this->assertNull(
			$result,
			'Should return null when event has no venue terms.'
		);
	}

	/**
	 * Coverage for get_venue_post_from_event_post_id when an event carries both
	 * `online-event` and a real venue term: the physical venue should win.
	 *
	 * @covers ::get_venue_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_venue_post_from_event_post_id_skips_online_event_sentinel(): void {
		$instance = Setup::get_instance();
		$venue    = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'library-venue',
				'post_title' => 'Library Venue',
			)
		)->get();

		$venue_term_slug = $instance->term_slug_from_post_name( $venue->post_name );

		// Ensure the online-event sentinel exists in the taxonomy.
		if ( ! term_exists( 'online-event', Venue::TAXONOMY ) ) {
			wp_insert_term( 'Online event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}

		$event = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_name' => 'hybrid-event',
			)
		)->get();

		// Attach both terms in a deliberate order that would have tripped the
		// old `$venue_terms[0]` logic when the sentinel came first.
		wp_set_post_terms( $event->ID, array( 'online-event', $venue_term_slug ), Venue::TAXONOMY );

		$result = Setup::get_instance()->get_venue_post_from_event_post_id( $event->ID );

		$this->assertInstanceOf(
			'WP_Post',
			$result,
			'Should skip the online-event sentinel and return the real venue post.'
		);
		$this->assertEquals(
			$venue->ID,
			$result->ID,
			'Should return the library venue, not the online-event sentinel.'
		);
	}

	/**
	 * Coverage for term_slug_from_post_name — pure formatter prepends an underscore.
	 *
	 * @covers ::term_slug_from_post_name
	 *
	 * @return void
	 */
	public function test_term_slug_from_post_name(): void {
		$this->assertSame(
			'_unit-test',
			Setup::get_instance()->term_slug_from_post_name( 'unit-test' ),
			'Failed to assert that term_slug_from_post_name prepends an underscore.'
		);
	}

	/**
	 * Coverage for get_taxonomy.
	 *
	 * @covers ::get_taxonomy
	 *
	 * @return void
	 */
	public function test_get_taxonomy(): void {
		$instance = Setup::get_instance();

		// No argument falls back to the default venue post type.
		$this->assertSame(
			'_' . Venue::POST_TYPE,
			$instance->get_taxonomy(),
			'Failed to assert that get_taxonomy defaults to the built-in venue taxonomy.'
		);

		// Empty string also falls back to the default venue post type.
		$this->assertSame(
			'_' . Venue::POST_TYPE,
			$instance->get_taxonomy( '' ),
			'Failed to assert that get_taxonomy with empty string defaults to the built-in venue taxonomy.'
		);

		// Custom venue post type returns the correctly prefixed taxonomy.
		$this->assertSame(
			'_custom_venue_type',
			$instance->get_taxonomy( 'custom_venue_type' ),
			'Failed to assert that get_taxonomy prepends an underscore for a custom venue post type.'
		);
	}

	/**
	 * Coverage for get_venue_post_type.
	 *
	 * @covers ::get_venue_post_type
	 *
	 * @return void
	 */
	public function test_get_venue_post_type(): void {
		$this->assertSame(
			Venue::POST_TYPE,
			Setup::get_instance()->get_venue_post_type(),
			'Failed to assert that get_venue_post_type returns the default venue post type.'
		);
	}

	/**
	 * Coverage for get_venue_post_type with filter override.
	 *
	 * @covers ::get_venue_post_type
	 *
	 * @return void
	 */
	public function test_get_venue_post_type_with_filter(): void {
		add_filter( 'gatherpress_venue_post_type', fn() => 'custom_venue_type' );

		// Pass a unique event post type to avoid returning a cached result from a prior
		// test run that used the default (empty-string) key.
		$this->assertSame(
			'custom_venue_type',
			Setup::get_instance()->get_venue_post_type( 'test_custom_event_type' ),
			'Failed to assert that get_venue_post_type returns the filtered post type.'
		);

		remove_all_filters( 'gatherpress_venue_post_type' );
	}

	/**
	 * Coverage for get_venue_post_type_map.
	 *
	 * @covers ::get_venue_post_type_map
	 *
	 * @return void
	 */
	public function test_get_venue_post_type_map(): void {
		$map = Setup::get_instance()->get_venue_post_type_map();

		$this->assertIsArray(
			$map,
			'Failed to assert that the venue post type map is an array.'
		);
		$this->assertArrayHasKey(
			Event::POST_TYPE,
			$map,
			'Failed to assert that the map contains the default event post type.'
		);
		$this->assertSame(
			Venue::POST_TYPE,
			$map[ Event::POST_TYPE ],
			'Failed to assert that the default event post type maps to the default venue post type.'
		);
	}

	/**
	 * Coverage for get_localized_post_type_slug.
	 *
	 * @covers ::get_localized_post_type_slug
	 *
	 * @return void
	 */
	public function test_get_localized_post_type_slug(): void {
		$instance = Setup::get_instance();

		$this->assertSame(
			'venue',
			$instance->get_localized_post_type_slug(),
			'Failed to assert English post type slug is "venue".'
		);

		$user_id = $this->factory->user->create();
		update_user_meta( $user_id, 'locale', 'es_ES' );
		switch_to_user_locale( $user_id );

		// @todo This assertion CAN NOT FAIL,
		// until real translations do exist in the wp-env instance.
		// Because WordPress doesn't have any translation files to load,
		// it will return the string in English.
		$this->assertSame(
			'venue',
			$instance->get_localized_post_type_slug(),
			'Failed to assert post type slug is "venue", even the locale is not English anymore.'
		);
		// But at least the restoring of the user locale can be tested, without .po files.
		$this->assertSame(
			'es_ES',
			determine_locale(),
			'Failed to assert locale was reset to Spanish, after switching to ~ and restoring from English.'
		);

		// Restore default locale for following tests.
		switch_to_locale( 'en_US' );

		// This checks that the post type is still registered with the same
		// 'Admin menu and post type singular name' label, used by the method under test.
		$filter = static function ( string $translation, string $text, string $context ): string {
			if ( 'Venue' !== $text || 'Admin menu and post type singular name' !== $context ) {
				return $translation;
			}
			return 'Ünit Tést';
		};

		add_filter( 'gettext_with_context_gatherpress', $filter, 10, 3 );

		$this->assertSame(
			'unit-test',
			$instance->get_localized_post_type_slug(),
			'Failed to assert the post type slug is "unit-test".'
		);

		remove_filter( 'gettext_with_context_gatherpress', $filter );

		// Test restore_previous_locale() path by switching to a different locale first.
		switch_to_locale( 'es_ES' );
		$this->assertSame(
			'venue',
			$instance->get_localized_post_type_slug(),
			'Failed to assert post type slug is "venue" after locale restore.'
		);
		// Verify we're back to Spanish after the method restored the previous locale.
		$this->assertSame(
			'es_ES',
			determine_locale(),
			'Failed to assert locale was restored to Spanish.'
		);

		// Clean up: restore to en_US for other tests.
		restore_previous_locale();
	}

	/**
	 * Coverage for get_localized_post_type_slug with locale restoration.
	 *
	 * Tests that restore_previous_locale() is called when switch_to_locale() succeeds.
	 * This test creates a scenario where the global locale differs from get_locale().
	 *
	 * @covers ::get_localized_post_type_slug
	 *
	 * @return void
	 */
	public function test_get_localized_post_type_slug_restores_locale(): void {
		// Create a scenario where get_locale() returns a different value.
		// than the current global locale by using the locale filter.
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Intentionally overriding locale.
		$locale_filter = static function ( $locale ) {
			return 'de_DE';
		};

		add_filter( 'locale', $locale_filter );

		$slug = Setup::get_instance()->get_localized_post_type_slug();

		$this->assertNotEmpty( $slug, 'Failed to assert slug is not empty.' );

		remove_filter( 'locale', $locale_filter );

		$this->assertSame(
			'en_US',
			determine_locale(),
			'Failed to assert locale was restored after method execution.'
		);
	}

	/**
	 * Coverage for get_venue_meta when the event post has a linked venue.
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta_event_with_linked_venue(): void {
		$instance    = Setup::get_instance();
		$venue_title = 'Linked Venue';
		$venue       = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_name'  => 'linked-venue-for-meta',
				'post_title' => $venue_title,
			)
		)->get();

		// Attach the venue to the event via the taxonomy.
		$term_slug = $instance->term_slug_from_post_name( $venue->post_name );
		$event     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		wp_set_post_terms( $event->ID, $term_slug, Venue::TAXONOMY );

		add_post_meta( $venue->ID, 'gatherpress_address', '1 Library Lane' );
		add_post_meta( $venue->ID, 'gatherpress_phone', '555-1234' );
		add_post_meta( $venue->ID, 'gatherpress_website', 'https://example.test' );
		add_post_meta( $venue->ID, 'gatherpress_latitude', '40.0' );
		add_post_meta( $venue->ID, 'gatherpress_longitude', '-70.0' );

		$venue_meta = $instance->get_venue_meta( $event->ID, Event::POST_TYPE );

		$this->assertSame(
			$venue_title,
			$venue_meta['name'],
			'Expected venue name to come from the linked venue post.'
		);
		$this->assertSame( '1 Library Lane', $venue_meta['address'] );
		$this->assertFalse( $venue_meta['isOnlineEventTerm'] );
	}

	/**
	 * Tests get_venue_meta leaves out a venue a password hides.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta_leaves_out_a_hidden_venue(): void {
		$instance             = Setup::get_instance();
		list( $protected )    = $this->create_event_at_venue( 'secret' );
		list( $open )         = $this->create_event_at_venue( '' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$protected_venue      = $instance->get_venue_post_from_event_post_id( $at_protected );
		$missing_post_id      = $at_protected + 1000;
		$venue_name           = static fn( int $post_id, string $post_type ): ?string
			=> $instance->get_venue_meta( $post_id, $post_type )['name'] ?? null;

		wp_set_current_user( 0 );

		$this->assertNull( $venue_name( $protected, Event::POST_TYPE ), 'A protected event hides it.' );
		$this->assertNull( $venue_name( $at_protected, Event::POST_TYPE ), 'A protected venue stays out.' );
		$this->assertSame( 'Hidden Hall', $venue_name( $open, Event::POST_TYPE ), 'An open venue shows.' );
		$this->assertNull( $venue_name( $protected_venue->ID, Venue::POST_TYPE ), 'A protected venue page hides it.' );
		$this->assertNull( $venue_name( $missing_post_id, Event::POST_TYPE ), 'A missing event has no venue.' );
		$this->assertNull( $venue_name( $missing_post_id, Venue::POST_TYPE ), 'A missing venue has no details.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'Hidden Hall', $venue_name( $protected, Event::POST_TYPE ), 'An Editor sees the venue.' );
	}

	/**
	 * Coverage for get_venue_post_from_event_post_id when all attached terms are
	 * non-`_`-prefixed sentinels (e.g. only `online-event`).
	 *
	 * Exercises the `continue` and the post-loop `return null` fallthrough.
	 *
	 * @covers ::get_venue_post_from_event_post_id
	 *
	 * @return void
	 */
	/**
	 * Coverage for is_venue_term_slug.
	 *
	 * @covers ::is_venue_term_slug
	 *
	 * @return void
	 */
	public function test_is_venue_term_slug(): void {
		$instance = Setup::get_instance();

		$this->assertTrue( $instance->is_venue_term_slug( '_my-venue' ) );
		$this->assertFalse( $instance->is_venue_term_slug( 'online-event' ) );
		$this->assertFalse( $instance->is_venue_term_slug( '' ) );
	}

	/**
	 * Coverage for is_online_event_term_slug predicate.
	 *
	 * @covers ::is_online_event_term_slug
	 *
	 * @return void
	 */
	public function test_is_online_event_term_slug(): void {
		$instance = Setup::get_instance();

		$this->assertTrue(
			$instance->is_online_event_term_slug( Setup::ONLINE_EVENT_TERM_SLUG ),
			'is_online_event_term_slug should match the canonical online-event sentinel slug.'
		);
		$this->assertFalse(
			$instance->is_online_event_term_slug( '_my-venue' ),
			'is_online_event_term_slug should not match shadow-source slugs.'
		);
		$this->assertFalse(
			$instance->is_online_event_term_slug( '' ),
			'is_online_event_term_slug should not match empty input.'
		);
		$this->assertFalse(
			$instance->is_online_event_term_slug( 'Online-Event' ),
			'is_online_event_term_slug should be case-sensitive (matches the seeded lowercase slug).'
		);
	}

	/**
	 * An event is online when it has the online-event term, and only a post type that supports online events.
	 *
	 * @since TBD
	 *
	 * @covers ::has_online_event_term
	 *
	 * @return void
	 */
	public function test_has_online_event_term(): void {
		$instance = Setup::get_instance();
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$slug     = Setup::ONLINE_EVENT_TERM_SLUG;
		$online   = term_exists( $slug, Venue::TAXONOMY )
			?? wp_insert_term( 'Online', Venue::TAXONOMY, array( 'slug' => $slug ) );
		$hall     = wp_insert_term( 'Hall', Venue::TAXONOMY, array( 'slug' => '_hall' ) );

		$this->assertFalse( $instance->has_online_event_term( $event_id ), 'No venue.' );

		wp_set_object_terms( $event_id, array( (int) $hall['term_id'] ), Venue::TAXONOMY );
		$this->assertFalse( $instance->has_online_event_term( get_post( $event_id ) ), 'In person.' );

		wp_set_object_terms( $event_id, array( (int) $online['term_id'] ), Venue::TAXONOMY, true );
		$this->assertTrue( $instance->has_online_event_term( $event_id ), 'Failed to assert the event online.' );

		$post_id = $this->factory()->post->create();

		$this->assertFalse( $instance->has_online_event_term( $post_id ), 'A post without online support.' );
	}

	/**
	 * Coverage for get_online_event_term_id resolver when the term is seeded.
	 *
	 * @covers ::get_online_event_term_id
	 *
	 * @return void
	 */
	public function test_get_online_event_term_id_returns_id_for_post_type(): void {
		$instance = Setup::get_instance();

		// Seed the online-event sentinel in this test's transaction so the
		// resolver returns a real term ID, not null from a rolled-back seed.
		Core_Setup::get_instance()->add_online_event_term();

		$term_id = $instance->get_online_event_term_id( Venue::POST_TYPE );
		$default = $instance->get_online_event_term_id();

		$this->assertIsInt(
			$term_id,
			'get_online_event_term_id should return an int for a seeded venue taxonomy.'
		);
		$this->assertSame(
			$term_id,
			$default,
			'Default venue post type should resolve same sentinel term ID.'
		);
		$this->assertSame(
			Setup::ONLINE_EVENT_TERM_SLUG,
			get_term_by( 'id', $term_id, Venue::TAXONOMY )->slug,
			'Resolved term ID should point at the online-event sentinel.'
		);
	}

	/**
	 * Coverage for get_online_event_term_id resolver when the term is missing.
	 *
	 * @covers ::get_online_event_term_id
	 *
	 * @return void
	 */
	public function test_get_online_event_term_id_returns_null_when_term_missing(): void {
		$instance = Setup::get_instance();
		$existing = get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'slug'       => Setup::ONLINE_EVENT_TERM_SLUG,
			)
		);

		foreach ( $existing as $term ) {
			wp_delete_term( (int) $term->term_id, Venue::TAXONOMY );
		}

		$this->assertNull(
			$instance->get_online_event_term_id( Venue::POST_TYPE ),
			'get_online_event_term_id should return null when the sentinel term is missing.'
		);
	}

	/**
	 * Coverage for taxonomy_for_event_post_type.
	 *
	 * @covers ::taxonomy_for_event_post_type
	 *
	 * @return void
	 */
	public function test_taxonomy_for_event_post_type(): void {
		$this->assertSame(
			Venue::TAXONOMY,
			Setup::get_instance()->taxonomy_for_event_post_type( Event::POST_TYPE ),
			'Expected the default event post type to resolve to the default venue taxonomy.'
		);
	}

	/**
	 * Coverage for get_venue_post_from_event_post_id when all attached terms are
	 * non-`_`-prefixed sentinels (e.g. only `online-event`).
	 *
	 * Exercises the `continue` and the post-loop `return null` fallthrough.
	 *
	 * @covers ::get_venue_post_from_event_post_id
	 *
	 * @return void
	 */
	public function test_get_venue_post_from_event_post_id_only_sentinel_terms(): void {
		$instance = Setup::get_instance();

		if ( ! term_exists( 'online-event', Venue::TAXONOMY ) ) {
			wp_insert_term( 'Online event', Venue::TAXONOMY, array( 'slug' => 'online-event' ) );
		}

		$event = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		// Attach only the online-event sentinel — no `_`-prefixed venue term.
		wp_set_post_terms( $event->ID, array( 'online-event' ), Venue::TAXONOMY );

		$this->assertNull(
			$instance->get_venue_post_from_event_post_id( $event->ID ),
			'Expected null when the only attached term is the non-venue sentinel.'
		);
	}

	/**
	 * Coverage for attach_venue_taxonomy_to_event_types — returns the
	 * gatherpress-venue-supporting event CPTs when the filter is called for
	 * the venue post type, leaves the list unchanged for other shadow
	 * sources.
	 *
	 * @covers ::attach_venue_taxonomy_to_event_types
	 *
	 * @return void
	 */
	public function test_attach_venue_taxonomy_to_event_types(): void {
		$instance = Setup::get_instance();

		// Source is venue — returns gatherpress_event (which has gatherpress-venue support).
		$result = $instance->attach_venue_taxonomy_to_event_types( array(), Venue::POST_TYPE );

		$this->assertContains(
			Event::POST_TYPE,
			$result,
			'Filter callback should return gatherpress_event when source is the venue post type.'
		);

		// Source is something else — passes through unchanged.
		$passthrough = $instance->attach_venue_taxonomy_to_event_types(
			array( 'gatherpress_event' ),
			'unrelated_source'
		);
		$this->assertSame(
			array( 'gatherpress_event' ),
			$passthrough,
			'Filter callback should pass through unchanged for non-venue sources.'
		);
	}

	/**
	 * Creates a published venue and an event at it.
	 *
	 * @param string $password       The event's post password.
	 * @param string $venue_password Optional. The venue's post password.
	 *
	 * @return int[] The event ID and the venue term ID.
	 */
	private function create_event_at_venue( string $password, string $venue_password = '' ): array {
		// Another test in this class unregisters the venue taxonomy.
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$venue_id = $this->factory()->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => 'Hidden Hall',
				'post_password' => $venue_password,
			)
		);
		$event_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_status'   => 'publish',
				'post_password' => $password,
			)
		);

		wp_set_post_terms( $event_id, ( new Venue( $venue_id ) )->get_term_slug(), Venue::TAXONOMY );

		$term_ids = wp_get_object_terms( $event_id, Venue::TAXONOMY, array( 'fields' => 'ids' ) );

		return array( $event_id, (int) $term_ids[0] );
	}

	/**
	 * The REST filters that keep a protected event's venue hidden are wired per event post type.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::register_password_protected_venue_rest_hooks
	 *
	 * @return void
	 */
	public function test_register_password_protected_venue_rest_hooks(): void {
		$instance = Setup::get_instance();

		$instance->register_password_protected_venue_rest_hooks();

		$this->assertSame(
			10,
			has_filter( 'rest_prepare_' . Event::POST_TYPE, array( $instance, 'hide_password_protected_venue' ) ),
			'The venue field filter should be wired on the event post type.'
		);
		$this->assertSame(
			10,
			has_filter(
				'rest_' . Venue::TAXONOMY . '_query',
				array( $instance, 'hide_password_protected_venue_terms' )
			),
			'The venue terms filter should be wired on the venue taxonomy.'
		);
		$this->assertSame(
			10,
			has_filter(
				'rest_' . Venue::TAXONOMY . '_query',
				array( $instance, 'hide_unviewable_venue_terms_from_rest' )
			),
			'The unviewable venue terms filter should be wired on the venue taxonomy.'
		);
	}

	/**
	 * A protected event's venue stays out of its REST record and the venue terms
	 * endpoint until the viewer has the password or can edit the event.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_venue
	 * @covers ::hide_password_protected_venue_terms
	 *
	 * @return void
	 */
	public function test_rest_keeps_a_protected_events_venue_hidden(): void {
		list( $protected, $term_id ) = $this->create_event_at_venue( 'secret' );
		list( $open, $open_term_id ) = $this->create_event_at_venue( '' );

		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		Setup::get_instance()->register_password_protected_venue_rest_hooks();
		wp_set_current_user( 0 );

		$get = static function ( string $route, array $params = array() ): array {
			$request = new WP_REST_Request( 'GET', $route );

			$request->set_query_params( $params );

			return (array) rest_do_request( $request )->get_data();
		};

		$event_route = '/wp/v2/gatherpress_events/';
		$terms_route = '/wp/v2/' . Venue::TAXONOMY;

		$this->assertSame(
			array(),
			$get( $event_route . $protected )[ Venue::TAXONOMY ],
			'The venue should be blank.'
		);
		$this->assertSame(
			array( $term_id ),
			$get( $event_route . $protected, array( 'password' => 'secret' ) )[ Venue::TAXONOMY ],
			'The right password should return the venue.'
		);
		$this->assertSame(
			array( $open_term_id ),
			$get( $event_route . $open )[ Venue::TAXONOMY ],
			'An open event keeps its venue.'
		);
		$this->assertSame(
			array(),
			$get( $terms_route, array( 'post' => $protected ) ),
			'The terms endpoint should list no venue.'
		);
		$this->assertSame(
			array( $term_id ),
			wp_list_pluck(
				$get(
					$terms_route,
					array(
						'post'     => $protected,
						'password' => 'secret',
					)
				),
				'id'
			),
			'The right password should list the venue.'
		);
		$this->assertSame(
			array( $open_term_id ),
			wp_list_pluck( $get( $terms_route, array( 'post' => $open ) ), 'id' ),
			'The terms endpoint should list an open event\'s venue.'
		);
		$this->assertContains(
			$term_id,
			wp_list_pluck( $get( $terms_route ), 'id' ),
			'A terms request without a post should list the venue.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame(
			array( $term_id ),
			wp_list_pluck( $get( $terms_route, array( 'post' => $protected ) ), 'id' ),
			'An Editor should see the venue.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A protected event's venue is blanked under the taxonomy's REST base
	 * when it has one.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_venue
	 *
	 * @return void
	 */
	public function test_hide_password_protected_venue_with_rest_base(): void {
		list( $protected ) = $this->create_event_at_venue( 'secret' );
		$taxonomy          = get_taxonomy( Venue::TAXONOMY );
		$rest_base         = $taxonomy->rest_base;

		$taxonomy->rest_base = 'venues';

		wp_set_current_user( 0 );

		$response = Setup::get_instance()->hide_password_protected_venue(
			new WP_REST_Response( array( 'venues' => array( 1 ) ) ),
			get_post( $protected ),
			new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events/' . $protected )
		);

		$taxonomy->rest_base = $rest_base;

		$this->assertSame( array(), $response->data['venues'], 'The venue should be blank under the REST base.' );
	}

	/**
	 * A response without the venue field is returned unchanged.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_venue
	 *
	 * @return void
	 */
	public function test_hide_password_protected_venue_without_venue_field(): void {
		list( $protected ) = $this->create_event_at_venue( 'secret' );

		wp_set_current_user( 0 );

		$response = Setup::get_instance()->hide_password_protected_venue(
			new WP_REST_Response( array( 'id' => $protected ) ),
			get_post( $protected ),
			new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events/' . $protected )
		);

		$this->assertSame( array( 'id' => $protected ), $response->data, 'The response should be unchanged.' );
	}

	/**
	 * The venue's class is dropped from a protected event's post classes.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_venue_class
	 *
	 * @return void
	 */
	public function test_hide_password_protected_venue_class(): void {
		list( $protected ) = $this->create_event_at_venue( 'secret' );
		list( $open )      = $this->create_event_at_venue( '' );
		$has_venue_class   = static function ( int $post_id ): bool {
			$pattern = '/^' . preg_quote( Venue::TAXONOMY . '-', '/' ) . '/';

			return array() !== preg_grep( $pattern, get_post_class( '', $post_id ) );
		};

		wp_set_current_user( 0 );

		$this->assertFalse( $has_venue_class( $protected ), 'A protected event should not name its venue.' );
		$this->assertTrue( $has_venue_class( $open ), 'An open event keeps its venue class.' );
		$this->assertSame(
			array( 'kept' ),
			Setup::get_instance()->hide_password_protected_venue_class(
				array( 'kept' ),
				array(),
				$this->factory()->post->create( array( 'post_password' => 'secret' ) )
			),
			'A post without venue support is left alone.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( $has_venue_class( $protected ), 'An Editor should see the venue class.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Lists filtered by a venue leave protected events out for viewers who can't edit others' events.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::leave_password_protected_events_out
	 * @covers ::query_filters_by_taxonomy
	 *
	 * @return void
	 */
	public function test_leave_password_protected_events_out(): void {
		list( $protected, $term_id ) = $this->create_event_at_venue( 'secret' );
		$open                        = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$term                        = get_term( $term_id );

		wp_set_post_terms( $open, array( $term_id ), Venue::TAXONOMY );

		$ids      = static function ( array $args ): array {
			return ( new WP_Query(
				array_merge(
					array(
						'post_type'      => Event::POST_TYPE,
						'fields'         => 'ids',
						'posts_per_page' => -1,
					),
					$args
				)
			) )->posts;
		};
		$by_venue = array(
			'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => Venue::TAXONOMY,
					'field'    => 'term_id',
					'terms'    => $term_id,
				),
			),
		);

		wp_set_current_user( 0 );

		$this->assertSame( array( $open ), $ids( $by_venue ), 'A venue tax_query should leave it out.' );
		$this->assertSame(
			array( $open ),
			$ids( array( Venue::TAXONOMY => $term->slug ) ),
			'The venue query var should leave the protected event out.'
		);
		$this->assertContains( $protected, $ids( array() ), 'A list not filtered by venue keeps the protected event.' );

		set_current_screen( 'edit-' . Event::POST_TYPE );
		$this->assertContains( $protected, $ids( $by_venue ), 'Admin screens are left alone.' );
		set_current_screen( 'front' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertContains( $protected, $ids( $by_venue ), 'An Editor should still see the protected event.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A query filters by a venue through its query var, `taxonomy` or a nested tax_query.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::query_filters_by_taxonomy
	 * @covers ::tax_query_names_taxonomy
	 *
	 * @return void
	 */
	public function test_query_filters_by_taxonomy(): void {
		$instance   = Setup::get_instance();
		$taxonomies = array( Venue::TAXONOMY );
		$filters    = static function ( array $vars ) use ( $instance, $taxonomies ): bool {
			$query = new WP_Query();

			foreach ( $vars as $key => $value ) {
				$query->set( $key, $value );
			}

			return Utility::invoke_hidden_method(
				$instance,
				'query_filters_by_taxonomy',
				array( $query, $taxonomies )
			);
		};
		$nested     = array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array( 'taxonomy' => Venue::TAXONOMY ),
			),
		);

		$this->assertTrue( $filters( array( Venue::TAXONOMY => '_hall' ) ), 'The query var names the venue.' );
		$this->assertTrue( $filters( array( 'taxonomy' => Venue::TAXONOMY ) ), 'The taxonomy query var does too.' );
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Not a query, only its vars.
		$this->assertTrue( $filters( array( 'tax_query' => $nested ) ), 'A nested tax_query does too.' );
		$this->assertFalse(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Not a query, only its vars.
			$filters( array( 'tax_query' => array( array( 'taxonomy' => 'category' ) ) ) ),
			'Another taxonomy does not.'
		);
		$this->assertFalse( $filters( array() ), 'An unfiltered query does not.' );
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'tax_query_names_taxonomy', array( $nested, $taxonomies ) ),
			'The nested group names the venue.'
		);
	}

	/**
	 * An event's venue is hidden by the event's password or by the venue's own.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::is_event_venue_hidden
	 * @covers ::is_venue_hidden_by_password
	 * @covers ::hide_password_protected_venue
	 * @covers ::hide_password_protected_venue_class
	 *
	 * @return void
	 */
	public function test_is_event_venue_hidden(): void {
		$instance             = Setup::get_instance();
		list( $protected )    = $this->create_event_at_venue( 'secret' );
		list( $open )         = $this->create_event_at_venue( '' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$without_venue        = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hidden               = static function ( int $post_id ) use ( $instance ): bool {
			return $instance->is_event_venue_hidden( get_post( $post_id ) );
		};

		wp_set_current_user( 0 );

		$this->assertTrue( $hidden( $protected ), 'A protected event hides its venue.' );
		$this->assertTrue( $hidden( $at_protected ), 'A protected venue is hidden from an open event.' );
		$this->assertFalse( $hidden( $open ), 'An open event at an open venue shows it.' );
		$this->assertFalse( $hidden( $without_venue ), 'An event without a venue has nothing to hide.' );

		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		Setup::get_instance()->register_password_protected_venue_rest_hooks();

		$this->assertSame(
			array(),
			rest_do_request( '/wp/v2/gatherpress_events/' . $at_protected )->get_data()[ Venue::TAXONOMY ],
			'The REST record of an open event leaves a protected venue out.'
		);
		$this->assertSame(
			array(),
			preg_grep( '/^' . preg_quote( Venue::TAXONOMY . '-', '/' ) . '/', get_post_class( '', $at_protected ) ),
			'The post classes leave a protected venue out.'
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the venue's password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$with_cookie = $hidden( $at_protected );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertFalse( $with_cookie, 'The venue password shows it.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $hidden( $at_protected ), 'An Editor sees it.' );

		// An Author who edits their own event at someone else's protected venue
		// keeps the venue, or the editor would drop it on the next save.
		$author = $this->factory()->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $at_protected,
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );

		$this->assertFalse( $hidden( $at_protected ), 'The event\'s Author sees it.' );
		$this->assertNotEmpty(
			rest_do_request( '/wp/v2/gatherpress_events/' . $at_protected )->get_data()[ Venue::TAXONOMY ],
			'The event\'s Author gets the venue in REST.'
		);
		$this->assertTrue(
			$instance->is_venue_hidden_by_password( get_post( $at_protected ) ),
			'The venue\'s own password still hides its details from the event\'s Author.'
		);
		$this->assertFalse(
			$instance->is_venue_hidden_by_password( get_post( $open ) ),
			'An open venue hides nothing.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A Post Terms block for the venue taxonomy prints nothing for a protected
	 * event until the viewer has its password.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::hide_password_protected_venue_post_terms
	 *
	 * @return void
	 */
	public function test_hide_password_protected_venue_post_terms(): void {
		list( $protected )    = $this->create_event_at_venue( 'secret' );
		list( $open )         = $this->create_event_at_venue( '' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$render               = static function ( int $post_id, string $taxonomy = Venue::TAXONOMY ): string {
			return ( new WP_Block(
				array(
					'blockName'    => 'core/post-terms',
					'attrs'        => array( 'term' => $taxonomy ),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
				array(
					'postId'   => $post_id,
					'postType' => Event::POST_TYPE,
				)
			) )->render();
		};

		wp_set_current_user( 0 );

		$this->assertSame( '', $render( $protected ), 'A protected event\'s venue should not be printed.' );
		$this->assertStringContainsString( 'Hidden Hall', $render( $open ), 'An open event\'s venue is printed.' );
		$this->assertSame( '', $render( $at_protected ), 'A protected venue should not be printed on an open event.' );
		$this->assertSame(
			'Topics',
			Setup::get_instance()->hide_password_protected_venue_post_terms(
				'Topics',
				array( 'attrs' => array( 'term' => 'gatherpress_topic' ) ),
				new WP_Block( array( 'blockName' => 'core/post-terms' ), array( 'postId' => $protected ) )
			),
			'Another taxonomy is left alone.'
		);
		$this->assertSame(
			'Venue',
			Setup::get_instance()->hide_password_protected_venue_post_terms(
				'Venue',
				array( 'attrs' => array( 'term' => Venue::TAXONOMY ) ),
				new WP_Block( array( 'blockName' => 'core/post-terms' ) )
			),
			'A block without a post in context is left alone.'
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$result = $render( $protected );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Hidden Hall', $result, 'The password shows the venue.' );

		// The event's own Author sees the venue it is saved with.
		$author = $this->factory()->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $at_protected,
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );

		$this->assertStringContainsString( 'Hidden Hall', $render( $at_protected ), 'The Author sees the venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Moves the venue of an event out of public view, or back.
	 *
	 * The venue keeps its shadow term, so the event stays attached to it, as
	 * when a site unpublishes a venue its events still use.
	 *
	 * @since TBD
	 *
	 * @param int    $event_id The event post ID.
	 * @param string $status   The venue's new status: draft, pending, private, future, trash or publish.
	 *
	 * @return int The venue post ID.
	 */
	private function set_venue_status( int $event_id, string $status ): int {
		$venue_id = Setup::get_instance()->get_venue_post_from_event_post_id( $event_id )->ID;
		$user_id  = get_current_user_id();

		if ( 'trash' === $status ) {
			wp_trash_post( $venue_id );

			return $venue_id;
		}

		// Core empties the slug of a post moved to pending by someone who can't publish it.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$args = array(
			'ID'          => $venue_id,
			'post_status' => $status,
		);

		// A future date keeps a scheduled venue scheduled; core publishes one dated in the past.
		if ( 'future' === $status ) {
			$args['post_date']     = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
			$args['post_date_gmt'] = $args['post_date'];
		}

		wp_update_post( $args );
		wp_set_current_user( $user_id );

		return $venue_id;
	}

	/**
	 * The statuses that take a venue out of public view.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_unpublished_venue_statuses(): array {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
			'future'  => array( 'future' ),
			'trash'   => array( 'trash' ),
		);
	}

	/**
	 * An event's venue that is not published is hidden from whoever can't open
	 * the venue itself, as in the Venue block.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_unpublished_venue_statuses
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 *
	 * @param string $status The venue's status.
	 *
	 * @return void
	 */
	public function test_is_venue_hidden_from_viewer_for_an_unpublished_venue( string $status ): void {
		$instance       = Setup::get_instance();
		list( $event )  = $this->create_event_at_venue( '' );
		$venue_id       = $this->set_venue_status( $event, $status );
		$hidden         = static fn(): bool => $instance->is_venue_hidden_from_viewer( get_post( $event ) );
		$venue_author   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$event_author   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$subscriber     = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor         = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$resolved_venue = $instance->get_venue_post_from_event_post_id( $event );

		$this->assertSame( $venue_id, $resolved_venue->ID, 'The event stays attached to the venue.' );
		$this->assertSame( $status, $resolved_venue->post_status, 'The venue is out of public view.' );

		wp_update_post(
			array(
				'ID'          => $event,
				'post_author' => $event_author,
			)
		);

		wp_set_current_user( 0 );
		$this->assertTrue( $hidden(), 'A logged-out viewer does not see the venue.' );

		wp_set_current_user( $subscriber );
		$this->assertTrue( $hidden(), 'A Subscriber does not see the venue.' );

		wp_set_current_user( $event_author );
		$this->assertTrue( $hidden(), 'Editing the event does not open the venue.' );

		wp_set_current_user( $editor );
		$this->assertFalse( $hidden(), 'An Editor, who can open the venue, sees it.' );

		wp_update_post(
			array(
				'ID'          => $venue_id,
				'post_author' => $venue_author,
			)
		);

		wp_set_current_user( $venue_author );
		$this->assertFalse( $hidden(), 'The venue\'s own Author sees it.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A published venue is hidden only by a password the viewer hasn't entered,
	 * and an event without a real venue has nothing to hide.
	 *
	 * @since TBD
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 *
	 * @return void
	 */
	public function test_is_venue_hidden_from_viewer_for_a_published_venue(): void {
		$instance             = Setup::get_instance();
		list( $open )         = $this->create_event_at_venue( '' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$without_venue        = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$online               = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hidden               = static fn( int $post_id ): bool
			=> $instance->is_venue_hidden_from_viewer( get_post( $post_id ) );

		$this->assertTrue( ( new Event( $online ) )->set_online( true ), 'The event is online.' );

		wp_set_current_user( 0 );

		$this->assertFalse( $hidden( $open ), 'A published venue without a password shows.' );
		$this->assertTrue( $hidden( $at_protected ), 'A protected venue is hidden.' );
		$this->assertFalse( $hidden( $without_venue ), 'An event without a venue has nothing to hide.' );
		$this->assertFalse( $hidden( $online ), 'The online-event term has no venue post to hide.' );

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the venue's password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$with_cookie = $hidden( $at_protected );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertFalse( $with_cookie, 'The venue password shows it.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertTrue( $hidden( $at_protected ), 'A Subscriber without the password does not see it.' );
		$this->assertFalse( $hidden( $open ), 'A Subscriber sees a published venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * An unpublished venue is hidden from the event's outputs, except for whoever
	 * edits the event, who keeps it in the editor so a save doesn't drop it.
	 *
	 * @since TBD
	 *
	 * @covers ::is_event_venue_hidden
	 * @covers ::hide_password_protected_venue
	 * @covers ::hide_password_protected_venue_class
	 *
	 * @return void
	 */
	public function test_is_event_venue_hidden_for_an_unpublished_venue(): void {
		$instance                  = Setup::get_instance();
		list( $at_draft )          = $this->create_event_at_venue( '' );
		list( $at_private, $term ) = $this->create_event_at_venue( '' );
		$has_venue_class           = static function ( int $post_id ): bool {
			$pattern = '/^' . preg_quote( Venue::TAXONOMY . '-', '/' ) . '/';

			return array() !== preg_grep( $pattern, get_post_class( '', $post_id ) );
		};
		$rest_venue                = static fn( int $post_id ): array
			=> rest_do_request( '/wp/v2/gatherpress_events/' . $post_id )->get_data()[ Venue::TAXONOMY ];
		$hidden                    = static fn( int $post_id ): bool
			=> $instance->is_event_venue_hidden( get_post( $post_id ) );

		$this->set_venue_status( $at_draft, 'draft' );
		$this->set_venue_status( $at_private, 'private' );

		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		$instance->register_password_protected_venue_rest_hooks();

		wp_set_current_user( 0 );

		$this->assertTrue( $hidden( $at_draft ), 'A draft venue is hidden.' );
		$this->assertTrue( $hidden( $at_private ), 'A private venue is hidden.' );
		$this->assertSame( array(), $rest_venue( $at_private ), 'The REST record leaves the private venue out.' );
		$this->assertFalse( $has_venue_class( $at_private ), 'The post classes leave the private venue out.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertTrue( $hidden( $at_private ), 'A Subscriber does not see it.' );

		// An Author who edits their own event at someone else's private venue
		// keeps the venue, or the editor would drop it on the next save.
		$author = $this->factory()->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $at_private,
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );

		$this->assertFalse( $hidden( $at_private ), 'The event\'s Author sees it.' );
		$this->assertSame( array( $term ), $rest_venue( $at_private ), 'The event\'s Author gets the venue in REST.' );
		$this->assertTrue(
			$instance->is_venue_hidden_from_viewer( get_post( $at_private ) ),
			'The venue itself stays hidden from the event\'s Author.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $hidden( $at_draft ), 'An Editor sees a draft venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * The Map block's venue details leave out a venue that is not published for
	 * whoever can't open it, and the password cases behave as before.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_unpublished_venue_statuses
	 *
	 * @covers ::get_venue_meta
	 *
	 * @param string $status The venue's status.
	 *
	 * @return void
	 */
	public function test_get_venue_meta_leaves_out_an_unpublished_venue( string $status ): void {
		$instance      = Setup::get_instance();
		list( $event ) = $this->create_event_at_venue( '' );
		$venue_id      = $instance->get_venue_post_from_event_post_id( $event )->ID;
		$event_author  = $this->factory()->user->create( array( 'role' => 'author' ) );
		$address       = static fn(): ?string
			=> $instance->get_venue_meta( $event, Event::POST_TYPE )['address'] ?? null;

		update_post_meta( $venue_id, 'gatherpress_address', '1 Hidden Lane' );
		wp_update_post(
			array(
				'ID'          => $event,
				'post_author' => $event_author,
			)
		);

		wp_set_current_user( 0 );
		$this->assertSame( '1 Hidden Lane', $address(), 'A published venue gives its address.' );

		$this->set_venue_status( $event, $status );

		$this->assertNull( $address(), 'A logged-out viewer gets no address.' );
		$this->assertArrayNotHasKey(
			'name',
			$instance->get_venue_meta( $event, Event::POST_TYPE ),
			'A logged-out viewer gets no venue name.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertNull( $address(), 'A Subscriber gets no address.' );

		wp_set_current_user( $event_author );
		$this->assertNull( $address(), 'Editing the event does not give the venue\'s address.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '1 Hidden Lane', $address(), 'An Editor, who can open the venue, gets the address.' );

		wp_set_current_user( 0 );
	}

	/**
	 * The Map block's venue details still follow the event's password and the
	 * venue's own password.
	 *
	 * @since TBD
	 *
	 * @covers ::get_venue_meta
	 *
	 * @return void
	 */
	public function test_get_venue_meta_keeps_the_password_cases(): void {
		$instance             = Setup::get_instance();
		list( $protected )    = $this->create_event_at_venue( 'secret' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$event_author         = $this->factory()->user->create( array( 'role' => 'author' ) );
		$venue_name           = static fn( int $post_id ): ?string
			=> $instance->get_venue_meta( $post_id, Event::POST_TYPE )['name'] ?? null;

		wp_update_post(
			array(
				'ID'          => $protected,
				'post_author' => $event_author,
			)
		);
		wp_update_post(
			array(
				'ID'          => $at_protected,
				'post_author' => $event_author,
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNull( $venue_name( $protected ), 'A protected event hides it from a Subscriber.' );
		$this->assertNull( $venue_name( $at_protected ), 'A protected venue hides it from a Subscriber.' );

		wp_set_current_user( $event_author );

		$this->assertSame( 'Hidden Hall', $venue_name( $protected ), 'The event\'s Author sees through its password.' );
		$this->assertNull( $venue_name( $at_protected ), 'The venue password hides it from the event\'s Author.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A Post Terms block for the venue taxonomy prints nothing for an event
	 * whose venue is a draft or private, and other taxonomies still print.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_password_protected_venue_post_terms
	 *
	 * @return void
	 */
	public function test_hide_password_protected_venue_post_terms_for_an_unpublished_venue(): void {
		list( $at_draft )   = $this->create_event_at_venue( '' );
		list( $at_private ) = $this->create_event_at_venue( '' );
		$topic              = $this->factory()->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'name'     => 'Open Topic',
			)
		);
		$render             = static function ( int $post_id, string $taxonomy = Venue::TAXONOMY ): string {
			return ( new WP_Block(
				array(
					'blockName'    => 'core/post-terms',
					'attrs'        => array( 'term' => $taxonomy ),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				),
				array(
					'postId'   => $post_id,
					'postType' => Event::POST_TYPE,
				)
			) )->render();
		};

		wp_set_post_terms( $at_draft, array( $topic ), 'gatherpress_topic' );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'Hidden Hall', $render( $at_draft ), 'A published venue is printed.' );

		$this->set_venue_status( $at_draft, 'draft' );
		$this->set_venue_status( $at_private, 'private' );

		$this->assertSame( '', $render( $at_draft ), 'A draft venue is not printed.' );
		$this->assertSame( '', $render( $at_private ), 'A private venue is not printed.' );
		$this->assertStringContainsString(
			'Open Topic',
			$render( $at_draft, 'gatherpress_topic' ),
			'The event\'s topics are still printed.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', $render( $at_private ), 'A Subscriber does not get a private venue.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertStringContainsString( 'Hidden Hall', $render( $at_private ), 'An Editor gets a private venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Creates a published event at a venue with its own name, then gives the venue a status.
	 *
	 * @since TBD
	 *
	 * @param string $title    The venue's title, which names its term.
	 * @param string $status   The venue's status.
	 * @param string $password The venue's password.
	 *
	 * @return array{0: int, 1: int, 2: int} The event ID, the venue ID and the venue's term ID.
	 */
	private function create_event_at_named_venue(
		string $title,
		string $status = 'publish',
		string $password = ''
	): array {
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		$venue_id  = $this->factory()->post->create(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'post_title'    => $title,
				'post_password' => $password,
			)
		);
		$event_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$term_slug = ( new Venue( $venue_id ) )->get_term_slug();

		wp_set_post_terms( $event_id, $term_slug, Venue::TAXONOMY );

		$term_id = get_term_by( 'slug', $term_slug, Venue::TAXONOMY )->term_id;

		if ( 'publish' !== $status ) {
			$this->set_venue_status( $event_id, $status );
		}

		return array( $event_id, $venue_id, $term_id );
	}

	/**
	 * The venue terms endpoint leaves out the term of a venue that is a draft
	 * or private for whoever can't open the venue, in its list, its totals and
	 * its single-term route, whatever the `include` or `slug` asks for.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_unviewable_venue_terms_from_rest
	 * @covers ::hide_unviewable_venue_term_route
	 * @covers ::register_password_protected_venue_rest_hooks
	 *
	 * @return void
	 */
	public function test_rest_leaves_out_an_unviewable_venue_term(): void {
		list( $at_open, , $open )       = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , $draft_venue, $draft )  = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$online_event                   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$terms_route                    = '/wp/v2/' . Venue::TAXONOMY;
		$get                            = static function ( string $route, array $params = array() ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', $route );

			$request->set_query_params( $params );

			return rest_do_request( $request );
		};
		$ids                            = static fn( array $params = array() ): array => wp_list_pluck(
			$get( $terms_route, array_merge( array( 'per_page' => 100 ), $params ) )->get_data(),
			'id'
		);
		$search                         = static fn( array $params ): array => wp_list_pluck(
			$get( '/wp/v2/search', array_merge( array( 'type' => 'term' ), $params ) )->get_data(),
			'id'
		);

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$online = get_term_by( 'slug', Setup::ONLINE_EVENT_TERM_SLUG, Venue::TAXONOMY )->term_id;

		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		Setup::get_instance()->register_password_protected_venue_rest_hooks();
		// Run alone, the venue taxonomy is off the event type after the first server starts, and `post` needs it.
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		wp_set_current_user( 0 );

		$listed   = $ids();
		$response = $get( $terms_route, array( 'per_page' => 100 ) );

		$this->assertContains( $open, $listed, 'A published venue is listed.' );
		$this->assertContains( $locked, $listed, 'A protected venue keeps its term, as today.' );
		$this->assertContains( $online, $listed, 'The online-event term is listed.' );
		$this->assertNotContains( $draft, $listed, 'A draft venue is not listed.' );
		$this->assertNotContains( $private, $listed, 'A private venue is not listed.' );
		$this->assertSame(
			count( $listed ),
			(int) $response->get_headers()['X-WP-Total'],
			'The total counts only the listed terms.'
		);
		$this->assertSame(
			count( $listed ),
			(int) $get( $terms_route, array( 'per_page' => 1 ) )->get_headers()['X-WP-TotalPages'],
			'The page count counts only the listed terms.'
		);
		$this->assertSame(
			array( $open ),
			$ids( array( 'include' => array( $open, $draft, $private ) ) ),
			'`include` does not bring a hidden venue back.'
		);
		$this->assertSame( array(), $ids( array( 'include' => array( $private ) ) ), 'Nor does `include` alone.' );
		$this->assertSame( array(), $ids( array( 'slug' => get_term( $private )->slug ) ), 'Nor does `slug`.' );
		$this->assertSame( array(), $ids( array( 'search' => 'Private Hall' ) ), 'Nor does `search`.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $private )->get_status(), 'The private term is not found.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $draft )->get_status(), 'The draft term is not found.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $open )->get_status(), 'The published term is found.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $locked )->get_status(), 'The protected term is found.' );
		$this->assertSame( array( $open ), $ids( array( 'post' => $at_open ) ), 'An event\'s own venue is listed.' );
		$this->assertSame( array(), $ids( array( 'post' => $at_private ) ), 'An event at a private venue lists none.' );
		$this->assertContains( $open, $search( array( 'search' => 'Hall' ) ), 'The search finds a published venue.' );
		$this->assertNotContains( $private, $search( array( 'search' => 'Hall' ) ), 'Not a private one.' );
		$this->assertSame( array(), $search( array( 'include' => array( $private ) ) ), 'Not even by its ID.' );
		$this->assertSame(
			array(),
			$search(
				array(
					'include' => array( $private ),
					'post'    => $at_open,
				)
			),
			'A `post` the search does not use does not bring it back.'
		);
		$this->assertSame(
			404,
			$get( strtoupper( $terms_route ) . '/' . $private )->get_status(),
			'An upper-case route, which core matches too, does not find the private term.'
		);
		$this->assertSame(
			200,
			$get( strtoupper( $terms_route ) . '/' . $open )->get_status(),
			'Core does match the upper-case route.'
		);
		$this->assertSame(
			array( $open ),
			$search( array( 'include' => array( $open, $private ) ) ),
			'Asking for both finds only the published one.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNotContains( $private, $ids(), 'A Subscriber does not get the private venue.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $private )->get_status(), 'Nor its term.' );

		$venue_author = $this->factory()->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $draft_venue,
				'post_author' => $venue_author,
			)
		);
		wp_set_current_user( $venue_author );

		$this->assertContains( $draft, $ids(), 'The draft venue\'s own Author gets its term.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$listed = $ids();

		$this->assertContains( $draft, $listed, 'An Editor gets the draft venue.' );
		$this->assertContains( $private, $listed, 'An Editor gets the private venue.' );
		$this->assertSame( array( $private ), $ids( array( 'include' => array( $private ) ) ), 'Editors get it.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $private )->get_status(), 'An Editor gets its term.' );
		$this->assertSame( array( $private ), $search( array( 'include' => array( $private ) ) ), 'And finds it.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Term lists (blocks, the tag cloud, the sitemap) leave out the term of a
	 * venue that is a draft or private for whoever can't open the venue, while
	 * lookups of a given term keep working.
	 *
	 * @since TBD
	 *
	 * @covers ::leave_unviewable_venue_terms_out
	 *
	 * @return void
	 */
	public function test_leave_unviewable_venue_terms_out(): void {
		$instance                       = Setup::get_instance();
		list( , , $open )               = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , , $draft )              = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$names                          = static fn( array $args = array() ): array => get_terms(
			array_merge(
				array(
					'taxonomy'   => Venue::TAXONOMY,
					'hide_empty' => false,
					'fields'     => 'names',
				),
				$args
			)
		);
		$sitemap                        = static fn(): string => implode(
			' ',
			wp_list_pluck( ( new WP_Sitemaps_Taxonomies() )->get_url_list( 1, Venue::TAXONOMY ), 'loc' )
		);

		wp_set_current_user( 0 );

		$listed = $names();
		$cloud  = (string) wp_tag_cloud(
			array(
				'taxonomy' => Venue::TAXONOMY,
				'echo'     => false,
			)
		);

		$this->assertContains( 'Open Hall', $listed, 'A published venue is listed.' );
		$this->assertContains( 'Locked Hall', $listed, 'A protected venue keeps its term, as today.' );
		$this->assertNotContains( 'Draft Hall', $listed, 'A draft venue is not listed.' );
		$this->assertNotContains( 'Private Hall', $listed, 'A private venue is not listed.' );
		$this->assertSame(
			count( $listed ),
			(int) wp_count_terms(
				array(
					'taxonomy'   => Venue::TAXONOMY,
					'hide_empty' => false,
				)
			),
			'The count leaves them out too.'
		);
		$this->assertStringContainsString( 'Open Hall', $cloud, 'The tag cloud names a published venue.' );
		$this->assertStringNotContainsString( 'Private Hall', $cloud, 'The tag cloud does not name a private venue.' );
		$this->assertStringContainsString( get_term( $open )->slug, $sitemap(), 'The sitemap lists an open venue.' );
		$this->assertStringNotContainsString( get_term( $private )->slug, $sitemap(), 'Not a private one.' );
		$this->assertStringNotContainsString( get_term( $draft )->slug, $sitemap(), 'Nor a draft one.' );
		$this->assertSame(
			array( 'Locked Hall' ),
			$names( array( 'exclude' => array( $open ) ) ),
			'An `exclude` of the caller\'s own is kept.'
		);

		// Lookups of a given term are left alone, so saving an event or resolving a venue keeps working.
		$this->assertInstanceOf(
			WP_Term::class,
			get_term_by( 'slug', get_term( $private )->slug, Venue::TAXONOMY ),
			'A lookup by slug still finds it.'
		);
		$this->assertNotEmpty( term_exists( $private, Venue::TAXONOMY ), 'A lookup by ID still finds it.' );
		$this->assertSame(
			array( $private ),
			wp_get_object_terms( $at_private, Venue::TAXONOMY, array( 'fields' => 'ids' ) ),
			'An event\'s own terms still have it.'
		);
		$this->assertSame(
			array( 'Private Hall' ),
			$names( array( 'name' => 'Private Hall' ) ),
			'A lookup by name still finds it.'
		);
		$this->assertSame(
			array( 'taxonomy' => 'category' ),
			$instance->leave_unviewable_venue_terms_out( array( 'taxonomy' => 'category' ), array( 'category' ) ),
			'Another taxonomy is left alone.'
		);
		$this->assertSame(
			array( 'hide_empty' => false ),
			$instance->leave_unviewable_venue_terms_out( array( 'hide_empty' => false ), null ),
			'A query without a taxonomy is left alone.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNotContains( 'Private Hall', $names(), 'A Subscriber does not get the private venue.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertContains( 'Private Hall', $names(), 'An Editor gets the private venue.' );
		$this->assertContains( 'Draft Hall', $names(), 'An Editor gets the draft venue.' );
		$this->assertSame(
			array( 'taxonomy' => Venue::TAXONOMY ),
			$instance->leave_unviewable_venue_terms_out(
				array( 'taxonomy' => Venue::TAXONOMY ),
				array( Venue::TAXONOMY )
			),
			'Nothing is added when no venue is hidden.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The archive of a venue that is a draft or private is a 404 for whoever
	 * can't open the venue, so it neither names the venue nor lists its events.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_unviewable_venue_archive
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_archive(): void {
		list( $at_open, , $open )       = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , , $draft )              = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$topic                          = $this->factory()->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'name'     => 'Open Topic',
			)
		);
		$archive                        = static fn( int $term_id, array $more = array() ): string => add_query_arg(
			array_merge( array( Venue::TAXONOMY => get_term( $term_id )->slug ), $more ),
			home_url( '/' )
		);
		$post_ids                       = static fn(): array => wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );

		wp_set_post_terms( $at_private, array( $topic ), 'gatherpress_topic' );
		wp_set_current_user( 0 );

		$this->go_to( $archive( $open ) );
		$this->assertFalse( is_404(), 'A published venue\'s archive is found.' );
		$this->assertTrue( is_tax( Venue::TAXONOMY ), 'It is the venue archive.' );
		$this->assertContains( $at_open, $post_ids(), 'It lists the event.' );

		$this->go_to( $archive( $locked ) );
		$this->assertFalse( is_404(), 'A protected venue\'s archive is found, as today.' );

		$this->go_to( $archive( $private ) );
		$this->assertTrue( is_404(), 'A private venue\'s archive is not found.' );
		$this->assertFalse( is_tax(), 'It is no longer a term archive.' );
		$this->assertSame( array(), $post_ids(), 'It lists no event.' );
		$this->assertNull( $GLOBALS['post'], 'No event is the current post.' );

		$this->go_to( $archive( $draft ) );
		$this->assertTrue( is_404(), 'A draft venue\'s archive is not found.' );

		$this->go_to( $archive( $private, array( 'gatherpress_topic' => get_term( $topic )->slug ) ) );
		$this->assertTrue( is_404(), 'Filtering by a topic as well does not bring it back.' );

		$this->go_to( add_query_arg( 'gatherpress_topic', get_term( $topic )->slug, home_url( '/' ) ) );
		$this->assertFalse( is_404(), 'The topic archive itself is found.' );

		$this->go_to( $archive( $private ) );
		$this->assertNull( get_queried_object(), 'The hidden term is not left as the queried object.' );
		$this->assertSame( 0, get_queried_object_id(), 'Nor its ID.' );

		$online_event = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$private_slug = get_term( $private )->slug;

		$this->go_to( home_url( '/?' . Venue::TAXONOMY . '=online-event%2B' . $private_slug ) );
		$this->assertTrue( is_404(), 'Naming it after another venue term (AND) does not bring it back.' );

		$this->go_to( home_url( '/?' . Venue::TAXONOMY . '=online-event,' . $private_slug ) );
		$this->assertTrue( is_404(), 'Nor does naming it after another venue term (IN).' );

		$this->go_to(
			add_query_arg(
				array(
					'taxonomy'      => Venue::TAXONOMY,
					'term'          => 'online-event',
					Venue::TAXONOMY => $private_slug,
				),
				home_url( '/' )
			)
		);
		$this->assertTrue( is_404(), 'Nor does a second clause for the venue taxonomy.' );

		$this->assertTrue(
			Setup::get_instance()->hide_unviewable_venue_archive( true, new WP_Query() ),
			'An earlier short-circuit is kept.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->go_to( $archive( $private ) );
		$this->assertTrue( is_404(), 'A Subscriber does not get the private venue\'s archive.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->go_to( $archive( $private ) );
		$this->assertFalse( is_404(), 'An Editor gets the private venue\'s archive.' );
		$this->assertContains( $at_private, $post_ids(), 'With its event.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A venue term is hidden when its venue isn't published and the viewer
	 * can't open the venue; a password or the online-event term doesn't hide it.
	 *
	 * @since TBD
	 *
	 * @covers ::is_venue_term_hidden_from_viewer
	 * @covers ::is_unviewable_venue
	 * @covers ::get_hidden_venue_term_ids
	 * @covers ::get_venue_taxonomies
	 *
	 * @return void
	 */
	public function test_is_venue_term_hidden_from_viewer(): void {
		$instance                      = Setup::get_instance();
		list( , , $open )              = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )            = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , $draft_venue, $draft ) = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( , , $private )           = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$online_event                  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$orphan                        = wp_insert_term( 'Orphan Hall', Venue::TAXONOMY, array( 'slug' => '_orphan' ) );
		$hidden                        = static fn( int $term_id ): bool
			=> $instance->is_venue_term_hidden_from_viewer( get_term( $term_id ) );
		$hidden_ids                    = static fn(): array => Utility::invoke_hidden_method(
			$instance,
			'get_hidden_venue_term_ids',
			array( array( Venue::TAXONOMY ) )
		);

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$online = get_term_by( 'slug', Setup::ONLINE_EVENT_TERM_SLUG, Venue::TAXONOMY )->term_id;

		$this->assertContains( Venue::TAXONOMY, Utility::invoke_hidden_method( $instance, 'get_venue_taxonomies' ) );

		wp_set_current_user( 0 );

		$this->assertFalse( $hidden( $open ), 'A published venue\'s term shows.' );
		$this->assertFalse( $hidden( $locked ), 'A protected venue\'s term shows, as today.' );
		$this->assertTrue( $hidden( $draft ), 'A draft venue\'s term is hidden.' );
		$this->assertTrue( $hidden( $private ), 'A private venue\'s term is hidden.' );
		$this->assertFalse( $hidden( $online ), 'The online-event term shows.' );
		$this->assertTrue( $hidden( $orphan['term_id'] ), 'A venue term that matches no venue is hidden.' );
		$this->assertEqualsCanonicalizing(
			array( $draft, $private, $orphan['term_id'] ),
			$hidden_ids(),
			'All three hidden terms are found.'
		);
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'is_unviewable_venue', array( get_post( $draft_venue ) ) ),
			'A draft venue is out of view.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $hidden( $private ), 'An Editor sees the private venue\'s term.' );
		$this->assertFalse( $hidden( $orphan['term_id'] ), 'And the one that matches no venue.' );
		$this->assertSame( array(), $hidden_ids(), 'Nothing is hidden from an Editor.' );
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_unviewable_venue', array( get_post( $draft_venue ) ) ),
			'An Editor can open the draft venue.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The single-term guard leaves other routes and earlier responses alone.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_unviewable_venue_term_route
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_term_route_leaves_other_requests_alone(): void {
		$instance            = Setup::get_instance();
		$earlier             = new WP_Error( 'earlier', 'Earlier' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$category            = (int) get_option( 'default_category' );
		$terms_controller    = new WP_REST_Terms_Controller( Venue::TAXONOMY );
		$terms_handler       = array( 'callback' => array( $terms_controller, 'get_item' ) );
		$posts_handler       = array( 'callback' => array( new WP_REST_Posts_Controller( 'post' ), 'get_item' ) );
		$request             = static function ( int $id ): WP_REST_Request {
			$request = new WP_REST_Request( 'GET', '/wp/v2/whatever/' . $id );

			$request->set_url_params( array( 'id' => $id ) );

			return $request;
		};

		wp_set_current_user( 0 );

		$this->assertSame(
			$earlier,
			$instance->hide_unviewable_venue_term_route( $earlier, $terms_handler, $request( $private ) ),
			'An earlier response is kept.'
		);
		$this->assertInstanceOf(
			WP_Error::class,
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( $private ) ),
			'A terms handler for a hidden venue term gets an error, whatever the route looks like.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $posts_handler, $request( $private ) ),
			'Another controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route(
				null,
				array( 'callback' => 'rest_send_cors_headers' ),
				$request( $private )
			),
			'A function callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, array(), $request( $private ) ),
			'A handler without a callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, array( 'callback' => array() ), $request( $private ) ),
			'A callback without a controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, new WP_REST_Request( 'GET', '/x' ) ),
			'A terms route without an ID is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( 999999 ) ),
			'A missing term is left to core.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( $category ) ),
			'A term of another taxonomy is left to core.'
		);
	}

	/**
	 * The tax query walk finds a hidden venue term in any clause, nested ones
	 * included, and nowhere else.
	 *
	 * @since TBD
	 *
	 * @covers ::has_hidden_venue_term
	 * @covers ::hide_unviewable_venue_archive
	 *
	 * @return void
	 */
	public function test_has_hidden_venue_term(): void {
		$instance            = Setup::get_instance();
		list( , , $open )    = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$finds               = static fn( array $queries ): bool => Utility::invoke_hidden_method(
			$instance,
			'has_hidden_venue_term',
			array( $queries )
		);
		$clause              = static fn( int $term_id ): array => array(
			'taxonomy' => Venue::TAXONOMY,
			'terms'    => array( $term_id ),
			'field'    => 'term_id',
		);

		wp_set_current_user( 0 );

		$this->assertTrue(
			$finds(
				array(
					'relation' => 'AND',
					array(
						'relation' => 'OR',
						$clause( $open ),
						$clause( $private ),
					),
				)
			),
			'A hidden term in a nested clause is found.'
		);
		$this->assertFalse(
			$finds(
				array(
					'relation' => 'AND',
					array( $clause( $open ) ),
					array(
						'taxonomy' => 'gatherpress_topic',
						'terms'    => array( $private ),
						'field'    => 'term_id',
					),
				)
			),
			'An open term, or a hidden term\'s ID in another taxonomy, is not.'
		);
		$this->assertTrue(
			$finds(
				array(
					array(
						'taxonomy' => Venue::TAXONOMY,
						'terms'    => $private,
					),
				)
			),
			'A clause without a field names its terms by ID, as core reads it.'
		);
		$this->assertFalse(
			$finds( array( array( 'taxonomy' => Venue::TAXONOMY ) ) ),
			'A clause without terms names none.'
		);

		$archive         = new WP_Query();
		$archive->is_tax = true;

		$this->assertNull( $archive->tax_query, 'The query has no tax query.' );
		$this->assertFalse(
			$instance->hide_unviewable_venue_archive( false, $archive ),
			'A term archive without a tax query is left alone.'
		);
		$this->assertFalse(
			$instance->hide_unviewable_venue_archive( false, new WP_Query() ),
			'A query that is not a term archive is left alone.'
		);
	}

	/**
	 * A venue restored from the trash, or renamed while unpublished, stays
	 * hidden: its term keeps matching its slug.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_a_restored_or_renamed_unpublished_venue_stays_hidden(): void {
		$instance                   = Setup::get_instance();
		list( $at_restored, $barn ) = $this->create_event_at_named_venue( 'Restored Barn' );
		list( $at_renamed, $shed )  = $this->create_event_at_named_venue( 'Renamed Shed', 'draft' );
		$hidden                     = static fn( int $event_id ): bool
			=> $instance->is_venue_hidden_from_viewer( get_post( $event_id ) );
		$names                      = static fn(): array => get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		wp_trash_post( $barn );
		wp_untrash_post( $barn );
		wp_update_post(
			array(
				'ID'        => $shed,
				'post_name' => 'moved-shed',
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( 'draft', get_post_status( $barn ), 'Core restores the venue as a draft.' );
		$this->assertTrue( $hidden( $at_restored ), 'The restored venue is hidden.' );
		$this->assertTrue( $instance->is_event_venue_hidden( get_post( $at_restored ) ), 'From its event too.' );
		$this->assertTrue( $hidden( $at_renamed ), 'The renamed draft is hidden.' );
		$this->assertNotContains( 'Restored Barn', $names(), 'The term list leaves out the restored venue.' );
		$this->assertNotContains( 'Renamed Shed', $names(), 'And the renamed draft.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertContains( 'Restored Barn', $names(), 'An Editor still gets the restored venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * An event whose venue term matches no venue hides it from whoever can't
	 * edit others' venues, and the term stays out of term lists.
	 *
	 * @since TBD
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 * @covers ::is_event_venue_hidden
	 * @covers ::has_orphaned_venue_term
	 * @covers ::can_edit_others_venues
	 * @covers ::get_orphaned_venue_term_ids
	 *
	 * @return void
	 */
	public function test_a_venue_term_that_matches_no_venue_is_hidden(): void {
		$instance                 = Setup::get_instance();
		list( $at_open, , $open ) = $this->create_event_at_named_venue( 'Open Hall' );
		$orphan                   = wp_insert_term( 'Old Hall', Venue::TAXONOMY, array( 'slug' => '_hall__trashed' ) );
		$event                    = array(
			'post_type'   => Event::POST_TYPE,
			'post_status' => 'publish',
		);
		$at_orphan                = $this->factory()->post->create( $event );
		$online                   = $this->factory()->post->create( $event );
		$no_venue                 = $this->factory()->post->create( $event );
		$names                    = static fn(): array => get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);

		wp_set_object_terms( $at_orphan, $orphan['term_id'], Venue::TAXONOMY );
		( new Event( $online ) )->set_online( true );

		$this->assertTrue( $instance->has_orphaned_venue_term( $at_orphan ), 'The term matches no venue.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $at_open ), 'A published venue\'s term matches it.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $online ), 'The online-event term is not a venue.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $no_venue ), 'An event without a term has none.' );
		$this->assertSame(
			array( $orphan['term_id'] ),
			Utility::invoke_hidden_method( $instance, 'get_orphaned_venue_term_ids', array( Venue::TAXONOMY ) ),
			'Only that term is found.'
		);

		wp_set_current_user( 0 );

		$this->assertTrue( $instance->is_venue_hidden_from_viewer( get_post( $at_orphan ) ), 'It is hidden.' );
		$this->assertTrue( $instance->is_event_venue_hidden( get_post( $at_orphan ) ), 'From its event too.' );
		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $at_open ) ), 'An open venue shows.' );
		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $online ) ), 'An online event shows.' );
		$this->assertNotContains( 'Old Hall', $names(), 'Term lists leave it out.' );
		$this->assertContains( 'Open Hall', $names(), 'And keep the open venue.' );
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( Venue::POST_TYPE ) ),
			'A logged-out viewer edits no venue.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $at_orphan ) ), 'An Editor sees it.' );
		$this->assertContains( 'Old Hall', $names(), 'In term lists too.' );
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( Venue::POST_TYPE ) ),
			'An Editor edits every venue.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( 'not-a-type' ) ),
			'A post type that does not exist has no venue to edit.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The REST term queries lose the hidden terms whichever arguments they carry.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_unviewable_venue_terms_from_rest
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_terms_from_rest_arguments(): void {
		$instance            = Setup::get_instance();
		list( , , $open )    = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$venue_terms         = array( 'taxonomy' => Venue::TAXONOMY );
		$filter              = static fn( array $args ): array
			=> $instance->hide_unviewable_venue_terms_from_rest( $args );

		wp_set_current_user( 0 );

		$this->assertSame( array(), $filter( array() ), 'A query without a taxonomy is left alone.' );
		$this->assertSame(
			array_merge( $venue_terms, array( 'post' => 1 ) ),
			$filter( array_merge( $venue_terms, array( 'post' => 1 ) ) ),
			'A query for one event\'s terms is left alone.'
		);
		$this->assertSame(
			array( $private ),
			$filter( $venue_terms )['exclude'],
			'A query without exclusions gets the hidden term.'
		);
		$this->assertSame(
			array( $open, $private ),
			$filter( array_merge( $venue_terms, array( 'exclude' => array( $open ) ) ) )['exclude'],
			'A query keeps its own exclusions.'
		);
		$this->assertSame(
			array( $open ),
			$filter( array_merge( $venue_terms, array( 'include' => array( $private, $open ) ) ) )['include'],
			'A hidden term asked for is dropped.'
		);
		$this->assertSame(
			array( 0 ),
			$filter( array_merge( $venue_terms, array( 'include' => array( $private ) ) ) )['include'],
			'Asking only for a hidden term matches none.'
		);
	}

	/**
	 * A venue taxonomy that isn't registered has no hidden terms, and no error.
	 *
	 * @since TBD
	 *
	 * @covers ::get_hidden_venue_term_ids
	 *
	 * @return void
	 */
	public function test_get_hidden_venue_term_ids_without_the_taxonomy(): void {
		$this->factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_name'   => 'private-page',
			)
		);
		wp_set_current_user( 0 );

		$this->assertFalse( taxonomy_exists( '_page' ), 'Pages have no shadow taxonomy.' );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Setup::get_instance(),
				'get_hidden_venue_term_ids',
				array( array( '_page' ) )
			),
			'get_terms() fails for it, so nothing is found.'
		);
	}

	/**
	 * The hidden term IDs are worked out once per viewer and content state,
	 * and a venue without a slug is skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::get_hidden_venue_term_ids
	 *
	 * @return void
	 */
	public function test_get_hidden_venue_term_ids_is_remembered(): void {
		$instance                  = Setup::get_instance();
		list( , $venue, $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$hidden_ids                = static fn(): array => Utility::invoke_hidden_method(
			$instance,
			'get_hidden_venue_term_ids',
			array( array( Venue::TAXONOMY ) )
		);

		$this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Nameless Hall',
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( array( $private ), $hidden_ids(), 'The private venue\'s term is hidden.' );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'get_hidden_venue_term_ids', array( array() ) ),
			'No taxonomy has no hidden term.'
		);

		$queries = $this->count_queries();

		$this->assertSame( array( $private ), $hidden_ids(), 'Asking again gives the same answer.' );
		$this->assertSame( $queries, $this->count_queries(), 'Asking again runs no query.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( array(), $hidden_ids(), 'Another viewer gets their own answer.' );

		wp_set_current_user( 0 );
		wp_update_post(
			array(
				'ID'          => $venue,
				'post_status' => 'publish',
			)
		);

		$this->assertSame( array(), $hidden_ids(), 'Publishing the venue shows its term again.' );
	}

	/**
	 * Counts the database and post queries run so far.
	 *
	 * @since TBD
	 *
	 * @return int The number of SQL queries plus the number of WP_Query runs.
	 */
	private function count_queries(): int {
		global $wpdb;

		return (int) $wpdb->num_queries + did_action( 'pre_get_posts' );
	}
}
