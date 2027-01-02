<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Setup.
 *
 * @package GatherPress\Core\Event
 * @since 0.29.0
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Assets;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Admin_List;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Occurrence\Comments as Occurrence_Comments;
use GatherPress\Core\Event\Occurrence\Comments_Admin as Occurrence_Comments_Admin;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Custom_Fields as Occurrence_Custom_Fields;
use GatherPress\Core\Event\Occurrence\Import as Occurrence_Import;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Status as Occurrence_Index_Status;
use GatherPress\Core\Event\Occurrence\Nearby as Nearby_Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Titles as Occurrence_Titles;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Reminder;
use GatherPress\Core\Event\Repeat\Field as Repeat_Field;
use GatherPress\Core\Event\Repeat\Preview as Repeat_Preview;
use GatherPress\Core\Event\Repeat\Rule as Repeat_Rule;
use GatherPress\Core\Event\Repeat\Rules as Repeat_Rules;
use GatherPress\Core\Event\Repeat\Year_Limit as Repeat_Year_Limit;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Event\Setup;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Settings;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Utility as GatherPress_Utility;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionProperty;
use stdClass;
use WP;
use WP_Block;
use WP_Block_Editor_Context;
use WP_Block_Patterns_Registry;
use WP_REST_Request;

/**
 * Class Test_Setup.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Setup
 */
class Test_Setup extends Base {

	/**
	 * Resolve occurrences a test queued for shutdown, so the shared instance is left clean even when an assertion
	 * fails.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Setup::get_instance()->resolve_pending_datetimes();

		parent::tear_down();
	}

	/**
	 * Wires the venue taxonomy back onto the event post types.
	 *
	 * Unregistering the event post type drops it from every taxonomy, and
	 * later test classes need venues to stay attached to events.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function tearDown(): void {
		parent::tearDown();
		Shadow_Source::get_instance()->attach_taxonomies_to_object_types();
	}

	/**
	 * Event\Setup now owns the instantiation of the Event\* sibling
	 * singletons (Admin_List, Query, Rest_Api) so the outer
	 * `Setup::instantiate_classes()` can hand off with a single
	 * `Event\Setup::get_instance()` call. Per-sibling proof-of-construction
	 * via their `setup_hooks()`-registered hooks — catches the case where
	 * a sibling silently drops out of `Event\Setup::instantiate_classes()`.
	 *
	 * @covers ::__construct
	 * @covers ::instantiate_classes
	 *
	 * @return void
	 */
	public function test_instantiate_classes_registers_siblings(): void {
		$siblings  = array(
			Admin_List::class                => array( 'query_vars', 'query_vars' ),
			Occurrence_Comments::class       => array( 'the_comments', 'remember_occurrences' ),
			Occurrence_Comments_Admin::class => array( 'restrict_manage_comments', 'render_filter' ),
			Current_Occurrence::class        => array( 'the_post', 'track_row' ),
			Occurrence_Custom_Fields::class  => array( 'wp_loaded', 'register' ),
			Occurrence_Import::class         => array( 'wp_import_insert_post', 'remember' ),
			Occurrence_Overrides::class      => array( 'clean_post_cache', 'flush' ),
			Occurrence_Titles::class         => array( 'post_updated', 'record' ),
			Meta::class                      => array( 'registered_post_type', 'register' ),
			Occurrence_Index::class          => array( 'gatherpress_event_datetimes_saved', 'rebuild' ),
			Occurrence_Index_Status::class   => array( 'set_object_terms', 'handle_terms_set' ),
			Query::class                     => array( 'pre_get_posts', 'prepare_event_query_before_execution' ),
			Reminder::class                  => array( Reminder::SWEEP_ACTION, 'sweep' ),
			Repeat_Field::class              => array( 'rest_api_init', 'register' ),
			Repeat_Preview::class            => array( 'rest_api_init', 'register' ),
			Rest_Api::class                  => array( 'rest_api_init', 'register_endpoints' ),
			Scheduler::class                 => array( 'transition_post_status', 'handle_transition_post_status' ),
		);
		$originals = array();

		// Plugin boot already built each sibling, so clear them, or the check can't fail.
		foreach ( array_keys( $siblings ) as $class_name ) {
			$property                 = new ReflectionProperty( $class_name, 'instance' );
			$originals[ $class_name ] = $property->getValue();
			$property->setValue( null, null );
		}

		$built = array();

		try {
			Utility::invoke_hidden_method( Setup::get_instance(), 'instantiate_classes' );

			foreach ( $siblings as $class_name => $expected ) {
				list( $hook, $method ) = $expected;
				$built[ $class_name ]  = ( new ReflectionProperty( $class_name, 'instance' ) )->getValue();

				$this->assertNotNull( $built[ $class_name ], sprintf( '%s must be instantiated.', $class_name ) );
				$this->assertSame(
					10,
					has_action( $hook, array( $built[ $class_name ], $method ) ),
					sprintf( '%s must be instantiated so its %s hook registers.', $class_name, $hook )
				);
			}
		} finally {
			// Put back every singleton the plugin booted, even after a failed assertion.
			foreach ( $originals as $class_name => $original ) {
				$replacement = ( new ReflectionProperty( $class_name, 'instance' ) )->getValue();

				if ( $replacement && $replacement !== $original ) {
					$this->remove_hooks_of( $replacement );
				}

				( new ReflectionProperty( $class_name, 'instance' ) )->setValue( null, $original );
			}
		}
	}

	/**
	 * Coverage for setup_hooks.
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
				'name'     => 'init',
				'priority' => 10,
				'callback' => array( $instance, 'register_post_type' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'register_status_taxonomy' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'register_starter_pattern' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'template_redirect',
				'priority' => 10,
				'callback' => array( $instance, 'handle_event_archive_redirect' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'delete_post',
				'priority' => 10,
				'callback' => array( $instance, 'delete_event' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_after_insert_post',
				'priority' => 10,
				'callback' => array( $instance, 'set_datetimes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_the_date',
				'priority' => 10,
				'callback' => array( $instance, 'get_the_event_date' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'the_time',
				'priority' => 10,
				'callback' => array( $instance, 'get_the_event_date' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/post-date',
				'priority' => 10,
				'callback' => array( $instance, 'render_event_post_date_block' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_bindings_source_value',
				'priority' => 10,
				'callback' => array( $instance, 'get_event_modified_date' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'display_post_states',
				'priority' => 10,
				'callback' => array( $instance, 'set_event_archive_labels' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_editor_settings_all',
				'priority' => 10,
				'callback' => array( $instance, 'add_editor_settings' ),
			),
			array(
				'type'     => 'filter',
				'name'     => Assets::CONFIG_FILTER,
				'priority' => 10,
				'callback' => array( $instance, 'add_script_config' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'post_class',
				'priority' => 10,
				'callback' => array( $instance, 'add_status_post_class' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_term',
				'priority' => 10,
				'callback' => array( $instance, 'filter_event_status_term' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Registers the user-facing starter pattern scoped to core/post-content
	 * and every post type declaring `gatherpress-event-date` so the starter
	 * pattern modal surfaces it on new event posts.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'gatherpress/event-with-rsvp' ) ) {
			$registry->unregister( 'gatherpress/event-with-rsvp' );
		}

		$instance->register_starter_pattern();

		$this->assertTrue(
			$registry->is_registered( 'gatherpress/event-with-rsvp' ),
			'Starter pattern should be registered.'
		);

		$pattern = $registry->get_registered( 'gatherpress/event-with-rsvp' );

		$this->assertContains(
			'core/post-content',
			$pattern['blockTypes'],
			'Starter pattern must scope to core/post-content so the chooser modal surfaces it.'
		);
		$this->assertContains(
			Event::POST_TYPE,
			$pattern['postTypes'],
			'Starter pattern must scope to gatherpress_event post type.'
		);
		$this->assertStringContainsString(
			'gatherpress/event-date',
			$pattern['content'],
			'Starter pattern body must seed the event-date block.'
		);
		$this->assertStringContainsString(
			'"patternPicked":true',
			$pattern['content'],
			'Wrapper-div blocks must be flagged pattern-picked so the nested pickers stay suppressed.'
		);

		$registry->unregister( 'gatherpress/event-with-rsvp' );
	}

	/**
	 * Third parties can append their own pattern definitions via the
	 * `gatherpress_event_starter_patterns` filter without having to
	 * call `register_block_pattern()` themselves.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_filter_extends(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'unit-test/extra-event-pattern' ) ) {
			$registry->unregister( 'unit-test/extra-event-pattern' );
		}

		$append_pattern = static function ( array $patterns ): array {
			$patterns[] = array(
				'name'        => 'unit-test/extra-event-pattern',
				'title'       => 'Extra Event Pattern',
				'description' => 'Added through the filter.',
				'content'     => '<!-- wp:paragraph --><p>Extra</p><!-- /wp:paragraph -->',
			);
			return $patterns;
		};

		add_filter( 'gatherpress_event_starter_patterns', $append_pattern );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_event_starter_patterns', $append_pattern );

		$this->assertTrue(
			$registry->is_registered( 'unit-test/extra-event-pattern' ),
			'Patterns appended via the filter must be registered alongside the bundled defaults.'
		);

		$registry->unregister( 'unit-test/extra-event-pattern' );
	}

	/**
	 * A filter-supplied definition carrying its own `postTypes` key
	 * registers against exactly those slugs, while definitions without
	 * one keep the full `gatherpress-event-date` support list.
	 *
	 * @covers ::register_starter_pattern
	 *
	 * @return void
	 */
	public function test_register_starter_pattern_honors_per_pattern_post_types(): void {
		$instance = Setup::get_instance();
		$registry = WP_Block_Patterns_Registry::get_instance();

		if ( $registry->is_registered( 'unit-test/scoped-event-pattern' ) ) {
			$registry->unregister( 'unit-test/scoped-event-pattern' );
		}

		$append_pattern = static function ( array $patterns ): array {
			$patterns[] = array(
				'name'      => 'unit-test/scoped-event-pattern',
				'title'     => 'Scoped Event Pattern',
				'content'   => '<!-- wp:paragraph --><p>Scoped</p><!-- /wp:paragraph -->',
				'postTypes' => array( 'my_custom_event' ),
			);
			return $patterns;
		};

		add_filter( 'gatherpress_event_starter_patterns', $append_pattern );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_event_starter_patterns', $append_pattern );

		$this->assertSame(
			array( 'my_custom_event' ),
			$registry->get_registered( 'unit-test/scoped-event-pattern' )['postTypes'],
			'The per-pattern postTypes key must narrow registration to those slugs only.'
		);
		$this->assertContains(
			Event::POST_TYPE,
			$registry->get_registered( 'gatherpress/event-with-rsvp' )['postTypes'],
			'Definitions without postTypes keep the support-resolved list.'
		);

		$registry->unregister( 'unit-test/scoped-event-pattern' );
	}

	/**
	 * The `gatherpress_event_starter_patterns` filter passes the array of
	 * post types about to receive the registered patterns as its second
	 * argument, so consumers can vary the returned patterns based on which
	 * event-acting post types are in scope.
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

		add_filter( 'gatherpress_event_starter_patterns', $capture_post_types, 10, 2 );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_event_starter_patterns', $capture_post_types, 10 );

		$this->assertIsArray(
			$captured_pt_arg,
			'Filter must receive the post-type array as its second argument.'
		);
		$this->assertContains(
			Event::POST_TYPE,
			$captured_pt_arg,
			'Post-type array must include every post type declaring gatherpress-event-date support.'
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

		if ( $registry->is_registered( 'gatherpress/event-with-rsvp' ) ) {
			$registry->unregister( 'gatherpress/event-with-rsvp' );
		}

		$inject_garbage = static function ( array $patterns ): array {
			$patterns[] = array( 'title' => 'No name key — must be skipped.' );
			$patterns[] = 'not-an-array — must be skipped.';
			return $patterns;
		};

		add_filter( 'gatherpress_event_starter_patterns', $inject_garbage );

		$instance->register_starter_pattern();

		remove_filter( 'gatherpress_event_starter_patterns', $inject_garbage );

		$this->assertTrue(
			$registry->is_registered( 'gatherpress/event-with-rsvp' ),
			'Bundled pattern should still register when filter entries before/after it are malformed.'
		);

		$registry->unregister( 'gatherpress/event-with-rsvp' );
	}

	/**
	 * Bails before registering when no post type declares
	 * `gatherpress-event-date` support. Without the guard,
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

		if ( $registry->is_registered( 'gatherpress/event-with-rsvp' ) ) {
			$registry->unregister( 'gatherpress/event-with-rsvp' );
		}

		// Strip the support from every post type that currently declares
		// it so `get_post_types_by_support()` returns an empty array.
		$supported = get_post_types_by_support( 'gatherpress-event-date' );
		foreach ( $supported as $post_type ) {
			remove_post_type_support( $post_type, 'gatherpress-event-date' );
		}

		$instance->register_starter_pattern();

		$this->assertFalse(
			$registry->is_registered( 'gatherpress/event-with-rsvp' ),
			'Starter pattern must not be registered when no post type declares the event-date support.'
		);

		// Restore support.
		foreach ( $supported as $post_type ) {
			add_post_type_support( $post_type, 'gatherpress-event-date' );
		}
	}

	/**
	 * Coverage for add_editor_settings method.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_exposes_event_post_types(): void {
		$instance = Setup::get_instance();
		$settings = $instance->add_editor_settings( array() );

		$this->assertContains(
			Event::POST_TYPE,
			$settings['gatherpress']['config']['eventPostTypes'],
			'Failed to assert the event post type is exposed to the editor.'
		);
		$this->assertSame(
			array_values( $settings['gatherpress']['config']['eventPostTypes'] ),
			$settings['gatherpress']['config']['eventPostTypes'],
			'Failed to assert the post type list is a JSON array rather than an object.'
		);
	}

	/**
	 * The editor gets what the Repeat schedule panel shares with the server, so it isn't stated twice.
	 *
	 * @since TBD
	 *
	 * @covers ::add_script_config
	 *
	 * @return void
	 */
	public function test_add_script_config(): void {
		$this->assertSame(
			array(
				'other'                   => 1,
				'occurrenceMaxCount'      => Nearby_Occurrences::MAX_COUNT,
				'repeatField'             => Repeat_Field::FIELD,
				'repeatMaxDuration'       => Repeat_Rule::MAX_DURATION,
				'repeatMaxInterval'       => Repeat_Rule::MAX_INTERVAL,
				'repeatMaxYear'           => Repeat_Year_Limit::MAX_YEAR,
				'repeatPublishedStatuses' => Repeat_Rules::PUBLISHED_STATUSES,
				'repeatWeekdays'          => Repeat_Rules::WEEKDAYS,
			),
			Setup::get_instance()->add_script_config( array( 'other' => 1 ) )
		);
	}

	/**
	 * Tests the editor learns whether the current user can email every user.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_exposes_can_email_all_users(): void {
		$instance = Setup::get_instance();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->go_to( get_permalink( $event_id ) );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$settings = $instance->add_editor_settings( array() );
		$this->assertFalse(
			$settings['gatherpress']['config']['canEmailAllUsers'],
			'Failed to assert an author cannot email every user.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$settings = $instance->add_editor_settings( array() );
		$this->assertTrue(
			$settings['gatherpress']['config']['canEmailAllUsers'],
			'Failed to assert an editor can email every user.'
		);
	}

	/**
	 * Tests the editor learns whether the current user can moderate RSVPs.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_exposes_can_moderate_rsvps(): void {
		$instance = Setup::get_instance();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$this->assertFalse(
			$instance->add_editor_settings( array() )['gatherpress']['config']['canModerateRsvps'],
			'Failed to assert an author cannot moderate RSVPs.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue(
			$instance->add_editor_settings( array() )['gatherpress']['config']['canModerateRsvps'],
			'Failed to assert an editor can moderate RSVPs.'
		);
	}

	/**
	 * Coverage for add_editor_settings method preserving existing settings.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_preserves_existing_config(): void {
		$instance = Setup::get_instance();
		$settings = $instance->add_editor_settings(
			array(
				'unrelated'   => 'kept',
				'gatherpress' => array(
					'config' => array( 'venuePostTypes' => array( 'gatherpress_venue' ) ),
				),
			)
		);

		$this->assertSame(
			'kept',
			$settings['unrelated'],
			'Failed to assert unrelated editor settings survive.'
		);
		$this->assertSame(
			array( 'gatherpress_venue' ),
			$settings['gatherpress']['config']['venuePostTypes'],
			'Failed to assert a sibling config key survives.'
		);
	}

	/**
	 * Coverage for register_status_taxonomy method.
	 *
	 * @covers ::register_status_taxonomy
	 *
	 * @return void
	 */
	public function test_register_status_taxonomy(): void {
		$instance = Setup::get_instance();

		unregister_taxonomy( Event::TAXONOMY_STATUS );

		$this->assertFalse(
			taxonomy_exists( Event::TAXONOMY_STATUS ),
			'Failed to assert the status taxonomy is unregistered to begin with.'
		);

		$instance->register_status_taxonomy();

		$this->assertTrue(
			taxonomy_exists( Event::TAXONOMY_STATUS ),
			'Failed to assert the status taxonomy is registered.'
		);

		$taxonomy = get_taxonomy( Event::TAXONOMY_STATUS );

		$this->assertFalse(
			$taxonomy->public,
			'Failed to assert the status taxonomy is not public.'
		);
		$this->assertFalse(
			$taxonomy->publicly_queryable,
			'Failed to assert the status taxonomy has no archive.'
		);
		$this->assertFalse(
			$taxonomy->show_in_rest,
			'Failed to assert the status is written only through its REST field.'
		);
		$this->assertFalse(
			$taxonomy->show_ui,
			'Failed to assert the vocabulary is not editable in the admin.'
		);
		$this->assertSame(
			'Scheduled',
			$taxonomy->default_term['name'],
			'Failed to assert the default term is named after the default status.'
		);
		$this->assertSame(
			'scheduled',
			$taxonomy->default_term['slug'],
			'Failed to assert the default term is the default status.'
		);
		$this->assertContains(
			Event::POST_TYPE,
			$taxonomy->object_type,
			'Failed to assert the status taxonomy applies to events.'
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

		unregister_post_type( Event::POST_TYPE );

		$this->assertFalse( post_type_exists( Event::POST_TYPE ), 'Failed to assert that post type does not exist.' );

		$instance->register_post_type();

		$this->assertTrue( post_type_exists( Event::POST_TYPE ), 'Failed to assert that post type exists.' );
		$this->assertFalse(
			get_post_type_object( Event::POST_TYPE )->randomable,
			'Failed to assert events are kept out of the random redirect.'
		);
	}

	/**
	 * Coverage for get_localized_post_type_slug method.
	 *
	 * @covers ::get_localized_post_type_slug
	 *
	 * @return void
	 */
	public function test_get_localized_post_type_slug(): void {

		$this->assertSame(
			'event',
			Setup::get_localized_post_type_slug(),
			'Failed to assert English post type slug is "event".'
		);

		$user_id = $this->factory->user->create();
		update_user_meta( $user_id, 'locale', 'es_ES' );
		switch_to_user_locale( $user_id );

		// @todo This assertion CAN NOT FAIL,
		// until real translations do exist in the wp-env instance.
		// Because WordPress doesn't have any translation files to load,
		// it will return the string in English.
		$this->assertSame(
			'event',
			Setup::get_localized_post_type_slug(),
			'Failed to assert post type slug is "event", even the locale is not English anymore.'
		);
		// But at least the restoring of the user locale can be tested, without .po files.
		$this->assertSame(
			'es_ES',
			determine_locale(),
			'Failed to assert locale was reset to Spanish, after switching to ~ and restoring from English.'
		);

		// Restore default locale for following tests.
		switch_to_locale( 'en_US' );

		// This also checks that the post type is still registered with the same 'Post Type Singular Name' label,
		// which is used by the method under test and the test itself.
		$filter = static function ( string $translation, string $text, string $context ): string {
			if ( 'Event' !== $text || 'Admin menu and post type singular name' !== $context ) {
				return $translation;
			}
			return 'Ünit Tést';
		};

		/**
		 * Instead of loading additional languages into the unit test suite,
		 * we just filter the translated value, to mock different languages.
		 *
		 * Filters text with its translation based on context information for a domain.
		 *
		 * @param string $translation Translated text.
		 * @param string $text        Text to translate.
		 * @param string $context     Context information for the translators.
		 *
		 * @return string Translated text.
		 */
		add_filter( 'gettext_with_context_gatherpress', $filter, 10, 3 );

		$this->assertSame(
			'unit-test',
			Setup::get_localized_post_type_slug(),
			'Failed to assert the post type slug is "unit-test".'
		);

		remove_filter( 'gettext_with_context_gatherpress', $filter );
	}


	/**
	 * A started series keeps its saved dates on its first occurrence, whatever a request sends.
	 *
	 * @since TBD
	 *
	 * @covers ::set_datetimes
	 * @covers \GatherPress\Core\Event\Repeat\Rules::has_started
	 *
	 * @return void
	 */
	public function test_set_datetimes_keeps_a_started_series(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$rules   = ( new Event( $post_id ) )->rules();

		$rules->replace(
			array(
				array(
					'starts_on' => '2020-01-06',
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertFalse( $rules->has_started(), 'A draft has not started.' );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			'{"dateTimeStart":"2099-01-05 19:00:00","dateTimeEnd":"2099-01-05 20:00:00","timezone":"UTC"}'
		);
		Setup::get_instance()->set_datetimes( $post_id );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->has_started() );
		$this->assertSame( '2020-01-06 19:00:00', get_post_meta( $post_id, 'gatherpress_datetime_start', true ) );
		$json = (string) get_post_meta( $post_id, 'gatherpress_datetime', true );

		$this->assertStringContainsString( '2020-01-06 19:00:00', $json );
	}

	/**
	 * Coverage for set_datetimes method.
	 *
	 * @covers ::set_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post()->get()->ID;

		$instance->set_datetimes( $post_id );
		$this->assertEmpty(
			get_post_meta( 'gatherpress_datetime_start' ),
			'Failed to assert that datetime start meta is empty.'
		);

		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// An event with no stored datetime gets the default filled in rather
		// than no row at all, which would leave it invisible to every
		// upcoming / past query (#2054). The decision happens at shutdown so
		// meta arriving after the insert wins over the default (#2116).
		$instance->set_datetimes( $post_id );
		$instance->resolve_pending_datetimes();
		$this->assertNotEmpty(
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Failed to assert that a missing datetime falls back to the default.'
		);

		$post_id = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_datetime' => '{"dateTimeStart":"2019-09-18 18:00:00",
					"dateTimeEnd":"2019-09-18 20:00:00","timezone":"America/New_York"}',
				),
			)
		)->get()->ID;

		$instance->set_datetimes( $post_id );
		$this->assertSame(
			'2019-09-18 18:00:00',
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Failed to assert that datetime start is expected value.'
		);
		$this->assertSame(
			'2019-09-18 22:00:00',
			get_post_meta( $post_id, 'gatherpress_datetime_start_gmt', true ),
			'Failed to assert that datetime start gmt is expected value.'
		);
		$this->assertSame(
			'2019-09-18 20:00:00',
			get_post_meta( $post_id, 'gatherpress_datetime_end', true ),
			'Failed to assert that datetime end is expected value.'
		);
		$this->assertSame(
			'2019-09-19 00:00:00',
			get_post_meta( $post_id, 'gatherpress_datetime_end_gmt', true ),
			'Failed to assert that datetime end gmt is expected value.'
		);
		$this->assertSame(
			'America/New_York',
			get_post_meta( $post_id, 'gatherpress_timezone', true ),
			'Failed to assert that timezone is expected value.'
		);
	}

	/**
	 * Coverage for delete_event method with non-event post.
	 *
	 * @covers ::delete_event
	 *
	 * @return void
	 */
	public function test_delete_event_non_event_post(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post()->get()->ID;

		// Should return early for non-event posts.
		$instance->delete_event( $post_id );
		$this->assertTrue( true, 'delete_event executed without error for non-event post.' );
	}

	/**
	 * Coverage for delete_event method with event post.
	 *
	 * @covers ::delete_event
	 *
	 * @return void
	 */
	public function test_delete_event(): void {
		global $wpdb;

		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Create event with datetime to populate custom table.
		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Verify record exists in custom table.
		$table = Event::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $table, $post_id ) );
		$this->assertGreaterThan( 0, $count, 'Event record should exist in custom table.' );

		// Delete event.
		$instance->delete_event( $post_id );

		// Verify record was deleted from custom table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $table, $post_id ) );
		$this->assertEquals( 0, $count, 'Event record should be deleted from custom table.' );
	}

	/**
	 * Coverage for get_the_event_date method when event date should be used.
	 *
	 * @covers ::get_the_event_date
	 *
	 * @return void
	 */
	public function test_get_the_event_date_use_event_date(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Set setting to use event date.
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '1',
			)
		);

		// Set global post.
		$this->go_to( get_permalink( $post_id ) );

		$post   = get_post( $post_id );
		$result = $instance->get_the_event_date( 'June 15, 2025', '', $post );

		$this->assertStringContainsString( 'June', $result, 'Should return event date.' );
	}

	/**
	 * Coverage for get_the_event_date with ISO 8601 format for Post Date block compatibility.
	 *
	 * @covers ::get_the_event_date
	 *
	 * @return void
	 */
	public function test_get_the_event_date_iso_format(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Set setting to use event date.
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '1',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		$post   = get_post( $post_id );
		$result = $instance->get_the_event_date( '2025-06-15T10:00:00-04:00', 'c', $post );

		// Should return ISO 8601 formatted event start datetime.
		$this->assertStringContainsString( '2025-06-15', $result, 'Should return ISO 8601 formatted event date.' );
		$this->assertStringContainsString( 'T', $result, 'Should contain time separator for ISO 8601 format.' );
	}

	/**
	 * Coverage for get_the_event_date method when post date should be used.
	 *
	 * @covers ::get_the_event_date
	 *
	 * @return void
	 */
	public function test_get_the_event_date_use_post_date(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Set setting to use post date.
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '0',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		$post          = get_post( $post_id );
		$original_date = 'June 15, 2025';
		$result        = $instance->get_the_event_date( $original_date, '', $post );

		$this->assertSame( $original_date, $result, 'Should return original post date.' );
	}

	/**
	 * Coverage for get_the_event_date method for non-event post.
	 *
	 * @covers ::get_the_event_date
	 *
	 * @return void
	 */
	public function test_get_the_event_date_non_event(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post()->get()->ID;

		$this->go_to( get_permalink( $post_id ) );

		$post          = get_post( $post_id );
		$original_date = 'June 15, 2025';
		$result        = $instance->get_the_event_date( $original_date, '', $post );

		$this->assertSame( $original_date, $result, 'Should return original date for non-event posts.' );
	}

	/**
	 * Coverage for render_event_post_date_block method with event post and setting enabled.
	 *
	 * @covers ::render_event_post_date_block
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_with_event(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// Set setting to use event date.
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '1',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		// phpcs:ignore Generic.Files.LineLength.TooLong -- Block HTML fixture.
		$block_content = '<div class="wp-block-post-date"><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block         = array(
			'blockName' => 'core/post-date',
			'attrs'     => array(),
		);
		$wp_block      = new WP_Block(
			$block,
			array( 'postId' => $post_id )
		);

		$result = $instance->render_event_post_date_block( $block_content, $block, $wp_block );

		$this->assertStringContainsString( 'June', $result, 'Should contain event date month.' );
		$this->assertStringContainsString(
			'2025-06-15',
			$result,
			'Should contain ISO event date in datetime attribute.'
		);
	}

	/**
	 * A Date block showing when an event was last modified, or a date picked by hand, keeps that date.
	 *
	 * @since TBD
	 *
	 * @covers ::render_event_post_date_block
	 * @covers ::is_publish_date
	 *
	 * @dataProvider data_modified_date_attributes
	 * @dataProvider data_other_date_attributes
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_keeps_other_dates( array $attributes ): void {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_option( 'gatherpress_settings', array( 'use_event_date_for_publish' => '1' ) );

		$content = '<div><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block   = array(
			'blockName' => 'core/post-date',
			'attrs'     => $attributes,
		);

		$this->assertSame(
			$content,
			Setup::get_instance()->render_event_post_date_block(
				$content,
				$block,
				new WP_Block( $block, array( 'postId' => $post_id ) )
			)
		);
	}

	/**
	 * Dates a Date block can show that are neither its post's publish date nor its modified date.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<int, array<string, mixed>>> The attributes.
	 */
	public static function data_other_date_attributes(): array {
		return array(
			'picked by hand'      => array( array( 'datetime' => '2025-05-01T12:00:00' ) ),
			'from another source' => array(
				array(
					'metadata' => array(
						'bindings' => array(
							'datetime' => array(
								'source' => 'core/post-meta',
								'args'   => array( 'key' => 'deadline' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Tells a publish date from the other dates a Date block can show.
	 *
	 * @since TBD
	 *
	 * @covers ::is_publish_date
	 *
	 * @return void
	 */
	public function test_is_publish_date(): void {
		$setup    = Setup::get_instance();
		$is_shown = static fn( array $attributes ): bool => Utility::invoke_hidden_method(
			$setup,
			'is_publish_date',
			array( $attributes )
		);
		$bound    = array(
			'metadata' => array(
				'bindings' => array(
					'datetime' => array(
						'source' => 'core/post-data',
						'args'   => array( 'field' => 'date' ),
					),
				),
			),
		);

		$this->assertTrue( $is_shown( $bound ), 'A Post Date block shows the publish date.' );
		$this->assertTrue(
			$is_shown( array_merge( $bound, array( 'datetime' => '2025-05-01T12:00:00' ) ) ),
			'The binding replaces a date saved with it.'
		);

		$bound['metadata']['bindings']['datetime']['args'] = array( 'key' => 'date' );

		$this->assertTrue( $is_shown( $bound ), 'So does one an older Gutenberg plugin saved.' );

		$bound['metadata']['bindings']['datetime']['args'] = array();

		$this->assertFalse( $is_shown( $bound ), 'A binding without a field shows no publish date.' );
		$this->assertTrue( $is_shown( array() ), 'A block from before WordPress 6.9 shows the publish date.' );
		$this->assertTrue( $is_shown( array( 'displayType' => 'date' ) ), 'So does one that says so.' );

		foreach ( array_merge( self::data_modified_date_attributes(), self::data_other_date_attributes() ) as $data ) {
			$this->assertFalse( $is_shown( $data[0] ) );
		}
	}

	/**
	 * The page shows when an event was last modified, if it was after publishing, whenever the event is.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_modified_date
	 *
	 * @dataProvider data_event_modified_date
	 *
	 * @param string $event_day The day of the event.
	 * @param string $modified  When the event was last modified.
	 * @param string $setting   Whether the site shows event dates instead of publish dates.
	 * @param string $status    The event's status.
	 * @param string $expected  The date shown, or '' for none.
	 *
	 * @return void
	 */
	public function test_get_event_modified_date(
		string $event_day,
		string $modified,
		string $setting,
		string $status,
		string $expected
	): void {
		global $wpdb;

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $status,
				'post_date'   => '2025-03-01 09:00:00',
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $event_day . ' 10:00:00',
				'datetime_end'   => $event_day . ' 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_option( 'gatherpress_settings', array( 'use_event_date_for_publish' => $setting ) );

		// WordPress sets the modified date itself when it saves a post.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_modified'     => $modified,
				'post_modified_gmt' => $modified,
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );

		foreach ( self::data_modified_date_attributes() as $attributes ) {
			$block = new WP_Block(
				array(
					'blockName'    => 'core/post-date',
					'attrs'        => $attributes[0],
					'innerHTML'    => '',
					'innerContent' => array(),
					'innerBlocks'  => array(),
				),
				array(
					'postId'   => $post_id,
					'postType' => Event::POST_TYPE,
				)
			);

			$this->assertSame( $expected, wp_strip_all_tags( $block->render() ) );
		}
	}

	/**
	 * Events, and the modified date a page shows for them.
	 *
	 * @since TBD
	 *
	 * @return array<string, string[]> The event's day, its modified date, the setting, its status and the date shown.
	 */
	public static function data_event_modified_date(): array {
		return array(
			'an upcoming event'        => array( '2099-06-15', '2025-04-02 09:00:00', '1', 'publish', 'April 2, 2025' ),
			'a past event'             => array( '2025-02-15', '2025-04-02 09:00:00', '1', 'publish', 'April 2, 2025' ),
			'one that has not changed' => array( '2025-02-15', '2025-03-01 09:00:00', '1', 'publish', '' ),
			'without the setting'      => array( '2099-06-15', '2025-04-02 09:00:00', '0', 'publish', 'April 2, 2025' ),
			'a private event'          => array( '2099-06-15', '2025-04-02 09:00:00', '1', 'private', '' ),
		);
	}

	/**
	 * Other bound values stay as they are.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_modified_date
	 *
	 * @return void
	 */
	public function test_get_event_modified_date_leaves_other_values(): void {
		update_option( 'gatherpress_settings', array( 'use_event_date_for_publish' => '1' ) );

		$setup    = Setup::get_instance();
		$modified = array( 'field' => 'modified' );
		$block_of = static fn( array $context ): WP_Block => new WP_Block(
			array( 'blockName' => 'core/post-date' ),
			$context
		);
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event    = $block_of( array( 'postId' => $event_id ) );
		$date     = array( 'field' => 'date' );
		$no_post  = $block_of( array() );
		$post     = $block_of( array( 'postId' => $this->factory()->post->create() ) );

		$this->assertSame( 'x', $setup->get_event_modified_date( 'x', 'core/post-meta', $modified, $event ) );
		$this->assertSame( 'x', $setup->get_event_modified_date( 'x', 'core/post-data', $date, $event ) );
		$this->assertSame( 'x', $setup->get_event_modified_date( 'x', 'core/post-data', array(), $event ) );
		$this->assertSame( 'x', $setup->get_event_modified_date( 'x', 'core/post-data', $modified, $post ) );
		$this->assertSame( 'x', $setup->get_event_modified_date( 'x', 'core/post-data', $modified, $no_post ) );
	}

	/**
	 * How a Date block says it shows the modified date.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<int, array<string, mixed>>> The attributes.
	 */
	public static function data_modified_date_attributes(): array {
		return array(
			'its display type' => array( array( 'displayType' => 'modified' ) ),
			'its binding'      => array(
				array(
					'metadata' => array(
						'bindings' => array(
							'datetime' => array(
								'source' => 'core/post-data',
								'args'   => array( 'field' => 'modified' ),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Coverage for render_event_post_date_block method with a date that starts with a digit.
	 *
	 * @covers ::render_event_post_date_block
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_with_numeric_date_format(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '1',
				'date_format'                => 'd/m/Y',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		// phpcs:ignore Generic.Files.LineLength.TooLong -- Block HTML fixture.
		$block_content = '<div class="wp-block-post-date"><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block         = array(
			'blockName' => 'core/post-date',
			'attrs'     => array(),
		);
		$wp_block      = new WP_Block(
			$block,
			array( 'postId' => $post_id )
		);

		$result = $instance->render_event_post_date_block( $block_content, $block, $wp_block );

		$this->assertStringContainsString(
			'>15/06/2025',
			$result,
			'Should keep the leading digit of the event date.'
		);
	}

	/**
	 * Coverage for render_event_post_date_block method with setting disabled.
	 *
	 * @covers ::render_event_post_date_block
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_setting_disabled(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Set setting to use post date (disabled).
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '0',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		// phpcs:ignore Generic.Files.LineLength.TooLong -- Block HTML fixture.
		$block_content = '<div class="wp-block-post-date"><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block         = array(
			'blockName' => 'core/post-date',
			'attrs'     => array(),
		);
		$wp_block      = new WP_Block(
			$block,
			array( 'postId' => $post_id )
		);

		$result = $instance->render_event_post_date_block( $block_content, $block, $wp_block );

		$this->assertSame( $block_content, $result, 'Should return original block content when setting is disabled.' );
	}

	/**
	 * Coverage for render_event_post_date_block method with non-event post.
	 *
	 * @covers ::render_event_post_date_block
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_non_event(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post()->get()->ID;

		$this->go_to( get_permalink( $post_id ) );

		// phpcs:ignore Generic.Files.LineLength.TooLong -- Block HTML fixture.
		$block_content = '<div class="wp-block-post-date"><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block         = array(
			'blockName' => 'core/post-date',
			'attrs'     => array(),
		);
		$wp_block      = new WP_Block(
			$block,
			array( 'postId' => $post_id )
		);

		$result = $instance->render_event_post_date_block( $block_content, $block, $wp_block );

		$this->assertSame( $block_content, $result, 'Should return original block content for non-event posts.' );
	}

	/**
	 * Coverage for render_event_post_date_block with event that has no datetime.
	 *
	 * @covers ::render_event_post_date_block
	 *
	 * @return void
	 */
	public function test_render_event_post_date_block_empty_datetime(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Save empty/zero datetimes to trigger the em dash display.
		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '0000-00-00 00:00:00',
				'datetime_end'   => '0000-00-00 00:00:00',
				'timezone'       => 'UTC',
			)
		);

		// Set setting to use event date.
		update_option(
			'gatherpress_settings',
			array(
				'use_event_date_for_publish' => '1',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		// phpcs:ignore Generic.Files.LineLength.TooLong -- Block HTML fixture.
		$block_content = '<div class="wp-block-post-date"><time datetime="2025-03-26T12:00:00+00:00">March 26, 2025</time></div>';
		$block         = array(
			'blockName' => 'core/post-date',
			'attrs'     => array(),
		);
		$wp_block      = new WP_Block(
			$block,
			array( 'postId' => $post_id )
		);

		$result = $instance->render_event_post_date_block( $block_content, $block, $wp_block );

		$this->assertSame(
			$block_content,
			$result,
			'Should return original block content when event datetime is empty.'
		);

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Coverage for set_event_archive_labels method with no pages set.
	 *
	 * @covers ::set_event_archive_labels
	 *
	 * @return void
	 */
	public function test_set_event_archive_labels_no_pages(): void {
		$instance = Setup::get_instance();

		delete_option( 'gatherpress_settings' );

		$post        = $this->mock->post()->get();
		$post_states = array( 'publish' => 'Published' );

		$result = $instance->set_event_archive_labels( $post_states, $post );

		$this->assertEquals( $post_states, $result, 'Should return unchanged post states when no pages set.' );
	}

	/**
	 * Coverage for set_event_archive_labels method with empty pages.
	 *
	 * @covers ::set_event_archive_labels
	 *
	 * @return void
	 */
	public function test_set_event_archive_labels_empty_pages(): void {
		$instance = Setup::get_instance();

		update_option(
			'gatherpress_settings',
			array(
				'pages' => '',
			)
		);

		$post        = $this->mock->post()->get();
		$post_states = array( 'publish' => 'Published' );

		$result = $instance->set_event_archive_labels( $post_states, $post );

		$this->assertEquals( $post_states, $result, 'Should return unchanged post states when pages empty.' );
	}

	/**
	 * Coverage for set_event_archive_labels method with upcoming events page.
	 *
	 * @covers ::set_event_archive_labels
	 *
	 * @return void
	 */
	public function test_set_event_archive_labels_upcoming_events(): void {
		$instance = Setup::get_instance();

		$page_id = $this->mock->post( array( 'post_type' => 'page' ) )->get()->ID;

		update_option(
			'gatherpress_settings',
			array(
				'upcoming_events' => wp_json_encode(
					array(
						(object) array(
							'id'    => $page_id,
							'value' => 'Upcoming Events',
						),
					)
				),
			)
		);

		$post        = get_post( $page_id );
		$post_states = array();

		$result = $instance->set_event_archive_labels( $post_states, $post );

		$this->assertArrayHasKey( 'gatherpress_upcoming_events', $result, 'Should have upcoming events label.' );
		$this->assertStringContainsString(
			'GatherPress',
			$result['gatherpress_upcoming_events'],
			'Label should contain GatherPress.'
		);
	}

	/**
	 * Coverage for set_event_archive_labels method with past events page.
	 *
	 * @covers ::set_event_archive_labels
	 *
	 * @return void
	 */
	public function test_set_event_archive_labels_past_events(): void {
		$instance = Setup::get_instance();

		$page_id = $this->mock->post( array( 'post_type' => 'page' ) )->get()->ID;

		update_option(
			'gatherpress_settings',
			array(
				'past_events' => wp_json_encode(
					array(
						(object) array(
							'id'    => $page_id,
							'value' => 'Past Events',
						),
					)
				),
			)
		);

		$post        = get_post( $page_id );
		$post_states = array();

		$result = $instance->set_event_archive_labels( $post_states, $post );

		$this->assertArrayHasKey( 'gatherpress_past_events', $result, 'Should have past events label.' );
		$this->assertStringContainsString(
			'GatherPress',
			$result['gatherpress_past_events'],
			'Label should contain GatherPress.'
		);
	}

	/**
	 * An event created without a stored datetime gets the editor's default
	 * seeded server side, so it lands in the events table rather than being
	 * invisible to every upcoming / past query (#2054).
	 *
	 * @covers ::set_datetimes
	 * @covers ::get_default_datetime
	 *
	 * @return void
	 */
	public function test_set_datetimes_seeds_the_default_when_meta_is_absent(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		Setup::get_instance()->resolve_pending_datetimes();

		$this->assertEmpty(
			get_post_meta( $post_id, 'gatherpress_datetime', true ),
			'Failed to assert the seed leaves the editor-owned meta alone.'
		);

		$start = (string) get_post_meta( $post_id, 'gatherpress_datetime_start', true );
		$end   = (string) get_post_meta( $post_id, 'gatherpress_datetime_end', true );

		$this->assertNotEmpty(
			$start,
			'Failed to assert the events table was populated from the default.'
		);
		$this->assertSame(
			'18:00:00',
			gmdate( 'H:i:s', (int) strtotime( $start ) ),
			'Failed to assert the default starts at 18:00, matching the editor.'
		);
		$this->assertSame(
			2 * HOUR_IN_SECONDS,
			strtotime( $end ) - strtotime( $start ),
			'Failed to assert the default runs for two hours, matching the editor.'
		);
	}

	/**
	 * The seeded default is stable across saves.
	 *
	 * Recomputing it each time would walk the event's date forward a day on
	 * every save, which is why the seed only applies when nothing is stored.
	 *
	 * @covers ::set_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes_default_does_not_drift_across_saves(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$instance->resolve_pending_datetimes();

		$first = get_post_meta( $post_id, 'gatherpress_datetime_start', true );

		$instance->set_datetimes( $post_id );
		$instance->resolve_pending_datetimes();
		$second = get_post_meta( $post_id, 'gatherpress_datetime_start', true );

		$this->assertSame(
			$first,
			$second,
			'Failed to assert that re-saving leaves the seeded default unchanged.'
		);
	}

	/**
	 * A duplicated event keeps the source event's date.
	 *
	 * Duplicate and import tooling inserts the post first and copies meta
	 * afterwards with add_post_meta(), which appends rather than replaces.
	 * Seeding a default during the insert therefore left a row in front of
	 * the copied one, and every single-value read returned the seed instead
	 * of the real date (#2116).
	 *
	 * @covers ::set_datetimes
	 * @covers ::resolve_pending_datetimes
	 * @covers ::write_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes_keeps_a_duplicated_events_date(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// The insert fires set_datetimes with no meta present, exactly as it
		// does for the duplicate's wp_insert_post() call.
		$this->assertEmpty(
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Failed to assert the insert left no seeded row to collide with.'
		);

		// The duplicate's meta copy lands next.
		add_post_meta( $post_id, 'gatherpress_datetime_start', '2020-05-11 15:00:00' );
		add_post_meta( $post_id, 'gatherpress_datetime_end', '2020-05-11 17:00:00' );
		add_post_meta( $post_id, 'gatherpress_timezone', 'America/New_York' );

		$instance->resolve_pending_datetimes();

		$this->assertSame(
			array( '2020-05-11 15:00:00' ),
			get_post_meta( $post_id, 'gatherpress_datetime_start', false ),
			'Failed to assert the copied date is the only stored value.'
		);
		$this->assertSame(
			'2020-05-11 15:00:00',
			( new Event( $post_id ) )->get_datetime()['datetime_start'],
			'Failed to assert the events table took the copied date, not a default.'
		);
	}

	/**
	 * A datetime blob arriving after the insert wins over the default.
	 *
	 * The REST controller writes meta once wp_insert_post() has returned, so
	 * the blob is absent while `set_datetimes()` runs and present by the time
	 * the deferred resolution reads it.
	 *
	 * @covers ::set_datetimes
	 * @covers ::resolve_pending_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes_prefers_a_late_arriving_blob(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			'{"dateTimeStart":"2021-03-04 09:00:00","dateTimeEnd":"2021-03-04 10:00:00","timezone":"America/New_York"}'
		);

		$instance->resolve_pending_datetimes();

		$this->assertSame(
			'2021-03-04 09:00:00',
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Failed to assert the late blob was used instead of the default.'
		);
	}

	/**
	 * The stored blob wins when resolving a payload.
	 *
	 * Invoked directly: xdebug does not trace these branches through the
	 * shutdown run, since they reach a protected method in the same class.
	 *
	 * @covers ::resolve_datetime_payload
	 *
	 * @return void
	 */
	public function test_resolve_datetime_payload_prefers_the_stored_blob(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			'{"dateTimeStart":"2022-06-07 08:00:00","dateTimeEnd":"2022-06-07 09:00:00","timezone":"UTC"}'
		);

		$this->assertSame(
			'2022-06-07 08:00:00',
			Utility::invoke_hidden_method(
				Setup::get_instance(),
				'resolve_datetime_payload',
				array( $post_id )
			)['dateTimeStart'],
			'Failed to assert the stored blob was preferred.'
		);
	}

	/**
	 * Saved datetime meta that is not a date leaves the event to its defaults.
	 *
	 * The meta is JSON text, so it can hold a number, a list or a timezone
	 * PHP does not know. Each save still finishes.
	 *
	 * @covers ::set_datetimes
	 * @covers ::decode_datetime_payload
	 * @covers \GatherPress\Core\Event\Event::save_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes_with_saved_data_that_is_not_a_date(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$values = array(
			'5',
			'"2099-01-05 19:00:00"',
			'{"dateTimeStart":["2099-01-05"],"dateTimeEnd":{"a":1},"timezone":["UTC"]}',
		);

		foreach ( $values as $value ) {
			update_post_meta( $post_id, 'gatherpress_datetime', wp_slash( $value ) );
			Setup::get_instance()->set_datetimes( $post_id );
		}

		update_post_meta(
			$post_id,
			'gatherpress_datetime',
			'{"dateTimeStart":"2099-01-05 19:00:00","dateTimeEnd":"2099-01-05 20:00:00","timezone":"Mars/Olympus"}'
		);
		Setup::get_instance()->set_datetimes( $post_id );

		$saved = ( new Event( $post_id ) )->get_saved_datetime();

		$this->assertSame(
			'2099-01-05 19:00:00',
			$saved['datetime_start'],
			'Failed to assert the date is saved with an unknown timezone.'
		);
		$this->assertSame(
			GatherPress_Utility::normalize_timezone_string( wp_timezone_string() ),
			$saved['timezone'],
			'Failed to assert an unknown timezone falls back to the site\'s.'
		);
	}

	/**
	 * A stored blob that is not a JSON object reads as an empty payload.
	 *
	 * @covers ::resolve_datetime_payload
	 * @covers ::decode_datetime_payload
	 *
	 * @return void
	 */
	public function test_resolve_datetime_payload_with_a_blob_that_is_not_an_object(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		update_post_meta( $post_id, 'gatherpress_datetime', '5' );

		$this->assertSame(
			array(
				'dateTimeStart' => '',
				'dateTimeEnd'   => '',
				'timezone'      => '',
			),
			Utility::invoke_hidden_method(
				Setup::get_instance(),
				'resolve_datetime_payload',
				array( $post_id )
			),
			'Failed to assert a number reads as an empty payload.'
		);
	}

	/**
	 * Individual meta keys are rebuilt into a payload when no blob exists.
	 *
	 * @covers ::resolve_datetime_payload
	 *
	 * @return void
	 */
	public function test_resolve_datetime_payload_rebuilds_from_individual_keys(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		update_post_meta( $post_id, 'gatherpress_datetime_start', '2023-07-08 10:00:00' );
		update_post_meta( $post_id, 'gatherpress_datetime_end', '2023-07-08 12:00:00' );
		update_post_meta( $post_id, 'gatherpress_timezone', 'America/New_York' );

		$this->assertSame(
			array(
				'dateTimeStart' => '2023-07-08 10:00:00',
				'dateTimeEnd'   => '2023-07-08 12:00:00',
				'timezone'      => 'America/New_York',
			),
			Utility::invoke_hidden_method(
				Setup::get_instance(),
				'resolve_datetime_payload',
				array( $post_id )
			),
			'Failed to assert the payload was rebuilt from the individual keys.'
		);
	}

	/**
	 * The editor's default is used when nothing at all is stored.
	 *
	 * @covers ::resolve_datetime_payload
	 * @covers ::get_default_datetime
	 *
	 * @return void
	 */
	public function test_resolve_datetime_payload_falls_back_to_the_default(): void {
		$post_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		$payload = Utility::invoke_hidden_method(
			Setup::get_instance(),
			'resolve_datetime_payload',
			array( $post_id )
		);

		$this->assertSame(
			'18:00:00',
			gmdate( 'H:i:s', (int) strtotime( $payload['dateTimeStart'] ) ),
			'Failed to assert the default starts at 18:00, matching the editor.'
		);
		$this->assertSame(
			2 * HOUR_IN_SECONDS,
			strtotime( $payload['dateTimeEnd'] ) - strtotime( $payload['dateTimeStart'] ),
			'Failed to assert the default runs for two hours, matching the editor.'
		);
	}

	/**
	 * A post deleted before shutdown is skipped rather than resurrected.
	 *
	 * @covers ::resolve_pending_datetimes
	 *
	 * @return void
	 */
	public function test_resolve_pending_datetimes_skips_deleted_posts(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		wp_delete_post( $post_id, true );

		$instance->resolve_pending_datetimes();

		$this->assertEmpty(
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Failed to assert a deleted post gained no datetime meta.'
		);
	}


	/**
	 * Coverage for set_datetimes method with non-event post.
	 *
	 * @covers ::set_datetimes
	 *
	 * @return void
	 */
	public function test_set_datetimes_non_event_post(): void {
		$instance = Setup::get_instance();
		$post_id  = $this->mock->post()->get()->ID;

		// Should return early for non-event posts.
		$instance->set_datetimes( $post_id );

		$this->assertEmpty(
			get_post_meta( $post_id, 'gatherpress_datetime_start', true ),
			'Should not set datetime meta for non-event posts.'
		);
	}

	/**
	 * Tests that restore_previous_locale() is called in get_localized_post_type_slug().
	 *
	 * Covers: restore_previous_locale when locale is switched.
	 *
	 * @covers ::get_localized_post_type_slug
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

		// Now get_locale() will return 'de_DE', triggering switch and restore.
		$slug = Setup::get_localized_post_type_slug();

		// If no error occurs, restore_previous_locale was called correctly.
		$this->assertIsString( $slug, 'Should return a string slug' );

		remove_filter( 'locale', $locale_filter );
	}


	/**
	 * Tests handle_event_archive_redirect returns early when not on post type archive.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_not_archive(): void {
		$instance = Setup::get_instance();

		// Create an event and go to its single page.
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$this->go_to( get_permalink( $post_id ) );

		// This should return early without setting 404.
		$instance->handle_event_archive_redirect();

		$this->assertFalse( is_404(), 'Should not be 404 when on single event page.' );
	}

	/**
	 * Tests handle_event_archive_redirect returns early when post_type is an array.
	 *
	 * Exercises the is_string($post_type) guard, which prevents a PHP "Array to
	 * string conversion" warning when `get_query_var( 'post_type' )` returns an
	 * array on a multi-post-type archive query.
	 *
	 * @since 0.35.4
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_array_post_type(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', array( Event::POST_TYPE, 'post' ) );

		$instance->handle_event_archive_redirect();

		$this->assertFalse( $wp_query->is_404(), 'Should not 404 for an array post_type.' );
		$this->assertEmpty(
			$wp_query->get( Query::EVENT_QUERY_PARAM ),
			'Should return early before the archive mode fallback runs.'
		);
	}

	/**
	 * Tests handle_event_archive_redirect serves page when page exists with same slug.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_with_page(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Get the rewrite slug from settings.
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		// Create a page with the same slug as the events rewrite slug.
		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_name'   => $rewrite_slug,
				'post_title'  => 'Events Page',
				'post_status' => 'publish',
			)
		);

		$this->assertIsInt( $page_id, 'Page should be created successfully.' );

		// Mock being on the post type archive by setting WP_Query properties directly.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$instance->handle_event_archive_redirect();

		// Verify the query was modified to serve the page.
		$this->assertTrue( $wp_query->is_page, 'Should be a page query.' );
		$this->assertTrue( $wp_query->is_singular, 'Should be a singular query.' );
		$this->assertFalse( $wp_query->is_post_type_archive, 'Should not be a post type archive.' );
		$this->assertFalse( $wp_query->is_archive, 'Should not be an archive.' );
		$this->assertSame( $page_id, $wp_query->queried_object_id, 'Queried object should be the page.' );

		// Clean up.
		wp_delete_post( $page_id, true );
	}

	/**
	 * Tests handle_event_archive_redirect sets 404 when no page exists
	 * AND the archive mode is `none`.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_no_page_404(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Get the rewrite slug from settings.
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		// Make sure no page exists with this slug.
		$existing_page = get_page_by_path( $rewrite_slug );
		if ( $existing_page ) {
			wp_delete_post( $existing_page->ID, true );
		}

		// Force the archive mode to `none` so the no-page branch 404s
		// instead of serving the upcoming archive (the new default).
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'none' ) );

		// Mock being on the post type archive by setting WP_Query properties directly.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		// Call the method.
		$instance->handle_event_archive_redirect();

		delete_option( Settings::OPTION_NAME );

		// Verify 404 was set.
		$this->assertTrue(
			$wp_query->is_404(),
			'Should be 404 when no page exists with the same slug and mode is none.'
		);
	}

	/**
	 * Tests handle_event_archive_redirect does not redirect to draft page.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_draft_page_404(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Get the rewrite slug from settings.
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		// Create a draft page with the same slug.
		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_name'   => $rewrite_slug,
				'post_title'  => 'Events Page Draft',
				'post_status' => 'draft',
			)
		);

		$this->assertIsInt( $page_id, 'Page should be created successfully.' );

		// Force `none` so the draft (= no published page) falls through
		// to 404 instead of the upcoming archive (the new default).
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'none' ) );

		// Mock being on the post type archive by setting WP_Query properties directly.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		// Call the method.
		$instance->handle_event_archive_redirect();

		delete_option( Settings::OPTION_NAME );

		// Verify 404 was set (draft page should not trigger redirect).
		$this->assertTrue( $wp_query->is_404(), 'Should be 404 when page exists but is not published.' );

		// Clean up.
		wp_delete_post( $page_id, true );
	}

	/**
	 * Tests handle_event_archive_redirect rewrites the main query as the
	 * upcoming events archive when no page exists at the slug and the
	 * archive mode is `upcoming` (the default).
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_upcoming_mode(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Make sure no page exists at the events slug so we exercise
		// the no-page → mode-fallback branch.
		$settings      = Settings::get_instance();
		$rewrite_slug  = $settings->get( 'events_url' );
		$existing_page = get_page_by_path( $rewrite_slug );
		if ( $existing_page ) {
			wp_delete_post( $existing_page->ID, true );
		}

		// Default mode is `upcoming`; set explicitly for clarity.
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'upcoming' ) );

		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$instance->handle_event_archive_redirect();

		delete_option( Settings::OPTION_NAME );

		$this->assertFalse( $wp_query->is_404(), 'Upcoming mode must not 404.' );
		$this->assertTrue( $wp_query->is_post_type_archive, 'Must remain a post type archive.' );
		$this->assertSame(
			'upcoming',
			$wp_query->get( Query::EVENT_QUERY_PARAM ),
			'Upcoming mode must set the event query param so the upcoming-events ordering kicks in.'
		);
	}

	/**
	 * Tests handle_event_archive_redirect rewrites the main query as the
	 * past events archive when the mode is `past`.
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_past_mode(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		$settings      = Settings::get_instance();
		$rewrite_slug  = $settings->get( 'events_url' );
		$existing_page = get_page_by_path( $rewrite_slug );
		if ( $existing_page ) {
			wp_delete_post( $existing_page->ID, true );
		}

		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'past' ) );

		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$instance->handle_event_archive_redirect();

		delete_option( Settings::OPTION_NAME );

		$this->assertFalse( $wp_query->is_404(), 'Past mode must not 404.' );
		$this->assertTrue( $wp_query->is_post_type_archive, 'Must remain a post type archive.' );
		$this->assertSame(
			'past',
			$wp_query->get( Query::EVENT_QUERY_PARAM ),
			'Past mode must set the event query param so the past-events ordering kicks in.'
		);
	}

	/**
	 * Tests `gatherpress_event_archive_mode` filter overrides the stored
	 * setting at runtime.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @covers ::get_event_archive_mode
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_filter_override(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		$settings      = Settings::get_instance();
		$rewrite_slug  = $settings->get( 'events_url' );
		$existing_page = get_page_by_path( $rewrite_slug );
		if ( $existing_page ) {
			wp_delete_post( $existing_page->ID, true );
		}

		// Stored setting is `upcoming` but the filter forces `none`.
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'upcoming' ) );

		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Filter signature requires the param even though we override it.
		$force_none = static fn( string $mode ): string => 'none';
		add_filter( 'gatherpress_event_archive_mode', $force_none );

		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$instance->handle_event_archive_redirect();

		remove_filter( 'gatherpress_event_archive_mode', $force_none );
		delete_option( Settings::OPTION_NAME );

		$this->assertTrue( $wp_query->is_404(), 'Filter must override the stored setting and force a 404.' );
	}

	/**
	 * Tests `get_event_archive_mode()` falls back to `upcoming` when the
	 * stored setting (or a filter) returns a value outside the valid set.
	 *
	 * @covers ::get_event_archive_mode
	 *
	 * @return void
	 */
	public function test_get_event_archive_mode_invalid_value_falls_back_to_upcoming(): void {
		$instance = Setup::get_instance();

		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'garbage' ) );

		$this->assertSame(
			'upcoming',
			$instance->get_event_archive_mode(),
			'Stored garbage must coerce back to `upcoming` so resolution never breaks.'
		);

		// And when the filter returns garbage, same fallback.
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'past' ) );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Filter signature requires the param even though we override it.
		$return_garbage = static fn( string $mode ): string => 'garbage';
		add_filter( 'gatherpress_event_archive_mode', $return_garbage );

		$this->assertSame(
			'upcoming',
			$instance->get_event_archive_mode(),
			'Filter-returned garbage must also coerce back to `upcoming`.'
		);

		remove_filter( 'gatherpress_event_archive_mode', $return_garbage );
		delete_option( Settings::OPTION_NAME );
	}

	/**
	 * `get_event_archive_mode()` defaults to `upcoming` for every
	 * event-supporting post type and ignores the events-only Event
	 * Archive setting when resolving for a non-event post type (#1611).
	 *
	 * @covers ::get_event_archive_mode
	 *
	 * @return void
	 */
	public function test_get_event_archive_mode_defaults_to_upcoming_for_non_event_post_type(): void {
		$instance = Setup::get_instance();

		register_post_type(
			'shindig',
			array(
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// The events setting must not bleed into other post types.
		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'past' ) );

		$this->assertSame(
			'upcoming',
			$instance->get_event_archive_mode( 'shindig' ),
			'Non-event post types must default to `upcoming` and ignore the events setting.'
		);

		delete_option( Settings::OPTION_NAME );
		unregister_post_type( 'shindig' );
	}

	/**
	 * `get_event_archive_mode()` passes the queried post type to the
	 * `gatherpress_event_archive_mode` filter so site builders can pin
	 * a non-event post type to a different mode than the upcoming
	 * default (#1611). The same filter works for `gatherpress_event`.
	 *
	 * @covers ::get_event_archive_mode
	 *
	 * @return void
	 */
	public function test_get_event_archive_mode_filter_receives_post_type(): void {
		$instance = Setup::get_instance();

		register_post_type(
			'shindig',
			array(
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$received_post_type = null;
		$pin_past           = static function ( string $mode, string $post_type ) use ( &$received_post_type ) {
			$received_post_type = $post_type;
			return ( 'shindig' === $post_type ) ? 'past' : $mode;
		};
		add_filter( 'gatherpress_event_archive_mode', $pin_past, 10, 2 );

		$this->assertSame(
			'past',
			$instance->get_event_archive_mode( 'shindig' ),
			'Filter must be able to override the default for a non-event post type.'
		);
		$this->assertSame(
			'shindig',
			$received_post_type,
			'Filter must receive the queried post type as its second argument.'
		);

		remove_filter( 'gatherpress_event_archive_mode', $pin_past, 10 );
		unregister_post_type( 'shindig' );
	}

	/**
	 * `handle_event_archive_redirect()` routes the bare archive of a
	 * non-event event-supporting post type through the same mode
	 * resolver as `gatherpress_event`. With the default `upcoming`
	 * mode, the archive is re-queried with the upcoming temporal
	 * filter applied (#1611).
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_non_event_post_type_defaults_to_upcoming(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		register_post_type(
			'shindig',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// Mock being on the bare post-type archive of `shindig`.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', 'shindig' );

		$instance->handle_event_archive_redirect();

		$this->assertFalse(
			$wp_query->is_404(),
			'Non-event archives must not 404 by default.'
		);
		$this->assertSame(
			'upcoming',
			$wp_query->get( Query::EVENT_QUERY_PARAM ),
			'Non-event archives default to the upcoming temporal filter.'
		);

		unregister_post_type( 'shindig' );
	}

	/**
	 * `fall_back_to_archive_mode()` 404s for any post type when the
	 * resolved mode is `none` — that's an explicit admin or filter
	 * opt-out and applies the same way to every event-supporting post
	 * type (#1611).
	 *
	 * @covers ::fall_back_to_archive_mode
	 *
	 * @return void
	 */
	public function test_fall_back_to_archive_mode_404s_when_filter_pins_none_for_non_event(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		register_post_type(
			'shindig',
			array(
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$pin_none = static fn(): string => 'none';
		add_filter( 'gatherpress_event_archive_mode', $pin_none );

		Utility::invoke_hidden_method(
			$instance,
			'fall_back_to_archive_mode',
			array( $wp_query, 'shindig' )
		);

		remove_filter( 'gatherpress_event_archive_mode', $pin_none );
		unregister_post_type( 'shindig' );

		$this->assertTrue(
			$wp_query->is_404(),
			'A filter pinning `none` opts the archive out and 404s, regardless of post type.'
		);
	}

	/**
	 * Tests handle_event_archive_redirect does not interfere with feed requests.
	 *
	 * @covers ::handle_event_archive_redirect
	 * @return void
	 */
	public function test_handle_event_archive_redirect_feed_not_affected(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Mock being on the post type archive feed.
		$wp_query->is_post_type_archive = true;
		$wp_query->is_feed              = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		// Call the method.
		$instance->handle_event_archive_redirect();

		// Verify the archive state was not changed (feeds should pass through).
		$this->assertTrue( $wp_query->is_post_type_archive, 'Should still be a post type archive.' );
		$this->assertFalse( $wp_query->is_404(), 'Should not be 404 for feed requests.' );
	}

	/**
	 * Tests handle_event_archive_redirect skips when event-query already assigned archive.
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_skips_event_query_param(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Mock being on post type archive with EVENT_QUERY_PARAM set.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );
		$wp_query->set( Query::EVENT_QUERY_PARAM, 'past' );

		$instance->handle_event_archive_redirect();

		// Should return early — archive state preserved, no 404.
		$this->assertTrue( $wp_query->is_post_type_archive, 'Should still be a post type archive.' );
		$this->assertFalse( $wp_query->is_404(), 'Should not be 404 when event-query param is set.' );
	}

	/**
	 * Tests handle_event_archive_redirect converts to archive when page is designated.
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_designated_archive_page(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		// Get the rewrite slug from settings.
		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		// Create a page with the same slug as the events rewrite slug.
		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_name'   => $rewrite_slug,
				'post_title'  => 'Past Events',
				'post_status' => 'publish',
			)
		);

		// Designate it as the past events archive.
		$json = wp_json_encode(
			array(
				array(
					'id'    => $page_id,
					'slug'  => $rewrite_slug,
					'value' => 'Past Events',
				),
			)
		);

		update_option( 'gatherpress_settings', array( 'past_events' => $json ) );

		// Mock being on the post type archive.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$instance->handle_event_archive_redirect();

		// Verify it was converted to an event archive.
		$this->assertTrue( $wp_query->is_archive, 'Should be an archive.' );
		$this->assertTrue( $wp_query->is_post_type_archive, 'Should be a post type archive.' );
		$this->assertFalse( $wp_query->is_page, 'Should not be a page.' );
		$this->assertSame(
			'past',
			$wp_query->get( Query::EVENT_QUERY_PARAM ),
			'Should have event query param set to past.'
		);
		$this->assertSame(
			$page_id,
			$wp_query->queried_object_id,
			'Should preserve page as queried object.'
		);

		// Verify archive title is set via the filter method.
		$this->assertSame(
			'Past Events',
			$instance->filter_archive_title(),
			'Archive title should be the page title.'
		);

		// Verify the query re-executed with the correct post type.
		$this->assertSame(
			Event::POST_TYPE,
			$wp_query->get( 'post_type' ),
			'Query should target the event post type.'
		);

		// Clean up.
		wp_delete_post( $page_id, true );
		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Tests handle_event_archive_redirect preserves pagination for archive pages.
	 *
	 * @covers ::handle_event_archive_redirect
	 *
	 * @return void
	 */
	public function test_handle_event_archive_redirect_preserves_pagination(): void {
		global $wp_query;

		$instance = Setup::get_instance();

		$settings     = Settings::get_instance();
		$rewrite_slug = $settings->get( 'events_url' );

		$page_id = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_name'   => $rewrite_slug,
				'post_title'  => 'Past Events',
				'post_status' => 'publish',
			)
		);

		$json = wp_json_encode(
			array(
				array(
					'id'    => $page_id,
					'slug'  => $rewrite_slug,
					'value' => 'Past Events',
				),
			)
		);

		update_option( 'gatherpress_settings', array( 'past_events' => $json ) );

		// Mock being on page 2 of the post type archive.
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );
		set_query_var( 'paged', 2 );

		$instance->handle_event_archive_redirect();

		// Verify pagination is preserved in the re-query.
		$this->assertSame(
			2,
			(int) $wp_query->get( 'paged' ),
			'Pagination should be preserved after archive redirect.'
		);

		// Clean up.
		set_query_var( 'paged', 0 );
		wp_delete_post( $page_id, true );
		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Tests filter_archive_title returns the stored archive title.
	 *
	 * @covers ::filter_archive_title
	 *
	 * @return void
	 */
	public function test_filter_archive_title(): void {
		$instance = Setup::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'archive_title', 'Test Title' );

		$this->assertSame(
			'Test Title',
			$instance->filter_archive_title(),
			'Archive title should return the stored value.'
		);

		// Clean up.
		Utility::set_and_get_hidden_property( $instance, 'archive_title', '' );
	}

	/**
	 * Direct-invoke coverage for `fall_back_to_archive_mode` (extracted from
	 * `handle_event_archive_redirect`) — happy path: an `upcoming`/`past`
	 * mode setting rewrites the query as the matching event archive.
	 *
	 * Reflection-invoked because xdebug doesn't reliably trace lines inside
	 * same-class protected helpers called from the parent dispatch.
	 *
	 * @covers ::fall_back_to_archive_mode
	 *
	 * @return void
	 */
	public function test_fall_back_to_archive_mode_sets_query_for_upcoming(): void {
		$instance = Setup::get_instance();

		update_option( Settings::OPTION_NAME, array( 'event_archive' => 'upcoming' ) );

		$wp_query = new \WP_Query();

		Utility::invoke_hidden_method(
			$instance,
			'fall_back_to_archive_mode',
			array( $wp_query, Event::POST_TYPE )
		);

		delete_option( Settings::OPTION_NAME );

		$this->assertTrue( $wp_query->is_archive );
		$this->assertTrue( $wp_query->is_post_type_archive );
		$this->assertFalse( $wp_query->is_page );
		$this->assertFalse( $wp_query->is_singular );
		$this->assertSame( 'upcoming', $wp_query->get( Query::EVENT_QUERY_PARAM ) );
	}

	/**
	 * Direct-invoke coverage for `fall_back_to_archive_mode` 404 branch:
	 * when the configured mode is neither `upcoming` nor `past`, the helper
	 * sets the global query to a 404.
	 *
	 * @covers ::fall_back_to_archive_mode
	 *
	 * @return void
	 */
	public function test_fall_back_to_archive_mode_sets_404_when_no_mode(): void {
		$instance = Setup::get_instance();

		// `none` is a valid archive mode that means "no archive" — neither
		// upcoming nor past — so it lands on the 404 arm.
		$mode_filter = static function (): string {
			return 'none';
		};
		add_filter( 'gatherpress_event_archive_mode', $mode_filter );

		$wp_query = new \WP_Query();

		Utility::invoke_hidden_method(
			$instance,
			'fall_back_to_archive_mode',
			array( $wp_query, Event::POST_TYPE )
		);

		remove_filter( 'gatherpress_event_archive_mode', $mode_filter );

		$this->assertTrue( $wp_query->is_404() );
	}

	/**
	 * The editor is told which post types are events.
	 *
	 * Applies the real filter rather than asserting the callback is hooked,
	 * because several classes add to the same config array and one assigning
	 * over it rather than merging would leave this key registered but absent.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_reaches_the_editor(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, not ours.
		$settings = apply_filters( 'block_editor_settings_all', array(), new WP_Block_Editor_Context() );

		$this->assertContains(
			Event::POST_TYPE,
			$settings['gatherpress']['config']['eventPostTypes'],
			'Failed to assert the event post type reaches the editor settings.'
		);
	}

	/**
	 * Tests adding status classes to post_class for events.
	 *
	 * @covers ::add_status_post_class
	 *
	 * @return void
	 */
	public function test_add_status_post_class(): void {
		$setup = Setup::get_instance();

		// Non-event post should remain unchanged.
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );
		$classes = $setup->add_status_post_class( array( 'hentry' ), array(), $post_id );
		$this->assertSame( array( 'hentry' ), $classes );

		// Scheduled event gets the scheduled status class.
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$classes  = $setup->add_status_post_class( array( 'hentry' ), array(), $event_id );
		$this->assertContains( 'gatherpress-event-status--is-scheduled', $classes );
		$this->assertNotContains( 'gatherpress-event-status--is-struck', $classes );

		// Cancelled event gets the status class.
		( new Status( $event_id ) )->set( 'canceled' );
		$classes = $setup->add_status_post_class( array( 'hentry' ), array(), $event_id );
		$this->assertContains( 'gatherpress-event-status--is-canceled', $classes );
		$this->assertContains( 'gatherpress-event-status--is-struck', $classes );
	}

	/**
	 * Tests filter_event_status_term translates status term names dynamically.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::filter_event_status_term
	 *
	 * @return void
	 */
	public function test_filter_event_status_term(): void {
		$instance = Setup::get_instance();

		// Non-status taxonomy should remain untouched.
		$tag_term = (object) array(
			'term_id' => 123,
			'name'    => 'Old Tag',
			'slug'    => 'old-tag',
		);
		$result   = $instance->filter_event_status_term( $tag_term, 'post_tag' );
		$this->assertSame( 'Old Tag', $result->name );

		// Non-WP_Term should remain untouched.
		$null_result = $instance->filter_event_status_term( null, Event::TAXONOMY_STATUS );
		$this->assertNull( $null_result );

		// Status taxonomy term with known status should update label.
		$term       = new \WP_Term(
			(object) array(
				'term_id'  => 456,
				'name'     => 'canceled',
				'slug'     => 'canceled',
				'taxonomy' => Event::TAXONOMY_STATUS,
			)
		);
		$translated = $instance->filter_event_status_term( $term, Event::TAXONOMY_STATUS );
		$this->assertSame( 'Canceled', $translated->name );

		// Status taxonomy term with unknown status falls back to the default status label.
		$unknown_term = new \WP_Term(
			(object) array(
				'term_id'  => 789,
				'name'     => 'Unknown',
				'slug'     => 'unknown-status',
				'taxonomy' => Event::TAXONOMY_STATUS,
			)
		);
		$unchanged    = $instance->filter_event_status_term( $unknown_term, Event::TAXONOMY_STATUS );
		$this->assertSame( 'Scheduled', $unchanged->name );
	}

	/**
	 * One occurrence's editor offers its event's statuses.
	 *
	 * @since TBD
	 *
	 * @covers ::add_editor_settings
	 *
	 * @return void
	 */
	public function test_add_editor_settings_offers_a_date_its_events_statuses(): void {
		$series   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$override = $this->factory()->post->create(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_parent' => $series,
			)
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- An override has no page to go to.
		$GLOBALS['post'] = get_post( $override );

		$settings = Setup::get_instance()->add_editor_settings( array() );

		// Offered only to a post type that supports online events, which an override's own doesn't.
		$this->assertArrayHasKey( 'moved-online', $settings['gatherpress']['config']['eventStatuses'] );
	}
}
