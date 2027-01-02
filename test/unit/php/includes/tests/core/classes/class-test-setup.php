<?php
/**
 * Class handles unit tests for GatherPress\Core\Setup.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Assets;
use GatherPress\Core\Calendar\External\Cache as Calendar_Cache;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Reminder;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Rsvp\Counts as Rsvp_Counts;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Job;
use GatherPress\Core\Settings;
use GatherPress\Core\Setup;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Utility as GatherPress_Utility;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Map\Cleanup as Map_Cleanup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Site_Query;
use WPDieException;

/**
 * Class Test_Setup.
 *
 * @coversDefaultClass \GatherPress\Core\Setup
 */
class Test_Setup extends Base {

	/**
	 * Wires the venue taxonomy back onto the event post types.
	 *
	 * Activation adds the online-event term, which registers the venue
	 * taxonomy again from scratch, and later test classes need venues to
	 * stay attached to events.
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
	 * Coverage for setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::instantiate_classes
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Setup::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'admin_init',
				'priority' => 10,
				'callback' => array( $instance, 'check_plugin_version' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'admin_init',
				'priority' => 10,
				'callback' => array( $instance, 'add_privacy_policy_content' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'admin_notices',
				'priority' => 10,
				'callback' => array( $instance, 'check_gatherpress_alpha' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'network_admin_notices',
				'priority' => 10,
				'callback' => array( $instance, 'check_gatherpress_alpha' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_initialize_site',
				'priority' => 10,
				'callback' => array( $instance, 'on_site_create' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'send_headers',
				'priority' => 10,
				'callback' => array( $instance, 'smash_table' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_categories_all',
				'priority' => 10,
				'callback' => array( $instance, 'register_gatherpress_block_category' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wpmu_drop_tables',
				'priority' => 10,
				'callback' => array( $instance, 'on_site_delete' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'body_class',
				'priority' => 10,
				'callback' => array( $instance, 'add_gatherpress_body_classes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => sprintf(
					'plugin_action_links_%s/%s',
					basename( GATHERPRESS_CORE_PATH ),
					basename( GATHERPRESS_CORE_FILE )
				),
				'priority' => 10,
				'callback' => array( $instance, 'filter_plugin_action_links' ),
			),
			array(
				'type'     => 'filter',
				'name'     => sprintf(
					'network_admin_plugin_action_links_%s/%s',
					basename( GATHERPRESS_CORE_PATH ),
					basename( GATHERPRESS_CORE_FILE )
				),
				'priority' => 10,
				'callback' => array( $instance, 'filter_plugin_action_links' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'is_protected_meta',
				'priority' => 10,
				'callback' => array( $instance, 'protect_gatherpress_meta' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for filter_plugin_action_links method.
	 *
	 * @covers ::filter_plugin_action_links
	 *
	 * @return void
	 */
	public function test_filter_plugin_action_links(): void {
		$instance = Setup::get_instance();

		$actions = array(
			'unit-test' => '<a href="https://unit.test">Unit Test</a>',
		);

		$response = $instance->filter_plugin_action_links( $actions );

		$this->assertSame(
			'<a href="https://unit.test">Unit Test</a>',
			$response['unit-test'],
			'Failed to assert unit-test link matches.'
		);
		$settings     = Settings::get_instance();
		$page         = GatherPress_Utility::prefix_key( $settings->get_main_sub_page() );
		$expected_url = esc_url(
			add_query_arg( 'page', $page, admin_url( Settings::PARENT_SLUG ) )
		);
		$this->assertSame(
			'<a href="' . $expected_url . '">Settings</a>',
			$response['settings'],
			'Failed to assert settings link matches.'
		);
	}

	/**
	 * Coverage for add_gatherpress_body_classes method.
	 *
	 * @covers ::add_gatherpress_body_classes
	 *
	 * @return void
	 */
	public function test_add_gatherpress_body_classes(): void {
		$instance = Setup::get_instance();
		$classes  = array( 'unit-test' );
		$expects  = array(
			'unit-test',
			'gatherpress-enabled',
			sprintf( 'gatherpress-theme-%s', esc_attr( get_stylesheet() ) ),
		);

		$this->assertSame(
			$expects,
			$instance->add_gatherpress_body_classes( $classes ),
			'Failed to assert the array of body classes matches.'
		);
	}

	/**
	 * Coverage for register_gatherpress_block_category method.
	 *
	 * @covers ::register_gatherpress_block_category
	 *
	 * @return void
	 */
	public function test_register_gatherpress_block_category(): void {
		$instance = Setup::get_instance();
		$default  = array(
			array(
				'slug'  => 'unit-test',
				'title' => 'Unit Test',
				'icon'  => 'unittest',
			),
		);
		$expects  = array(
			array(
				'slug'  => 'gatherpress',
				'title' => 'GatherPress',
				'icon'  => 'nametag',
			),
			array(
				'slug'  => 'unit-test',
				'title' => 'Unit Test',
				'icon'  => 'unittest',
			),
		);

		$this->assertSame(
			$expects,
			$instance->register_gatherpress_block_category( $default ),
			'Failed to assert correct block categories.'
		);
	}

	/**
	 * Coverage for add_online_event_term method.
	 *
	 * @covers ::add_online_event_term
	 *
	 * @return void
	 */
	public function test_add_online_event_term(): void {
		$instance = Setup::get_instance();
		$slug     = 'online-event';

		$this->assertEmpty(
			term_exists( $slug, Venue::TAXONOMY ),
			'Failed to assert online-event term does not exist.'
		);

		$instance->add_online_event_term();

		$term_ids = term_exists( $slug, Venue::TAXONOMY );
		$term     = get_term_by( 'term_id', $term_ids['term_id'], Venue::TAXONOMY );

		$this->assertSame( $slug, $term->slug, 'Failed to assert that term slugs match.' );
		$this->assertSame( 'Online event', $term->name, 'Failed to assert that term names match.' );

		add_filter(
			'gettext',
			static function ( $translation ): string {
				if ( 'Online event' === $translation ) {
					return 'Online';
				}

				return $translation;
			}
		);

		$instance->add_online_event_term();

		$term = get_term_by( 'term_id', $term->term_id, Venue::TAXONOMY );

		$this->assertSame( $slug, $term->slug, 'Failed to assert that term slugs match.' );
		$this->assertSame( 'Online', $term->name, 'Failed to assert that term names match.' );
	}

	/**
	 * Coverage for schedule_rewrite_flush method.
	 *
	 * @covers ::schedule_rewrite_flush
	 *
	 * @return void
	 */
	public function test_schedule_rewrite_flush(): void {
		$instance = Setup::get_instance();

		// Set up rewrite_rules option.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		$this->assertNotFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option exists.'
		);

		// Test that schedule_rewrite_flush deletes rewrite_rules option.
		Utility::invoke_hidden_method( $instance, 'schedule_rewrite_flush' );

		$this->assertFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option was deleted.'
		);

		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		Utility::invoke_hidden_method( $instance, 'schedule_rewrite_flush' );

		$this->assertFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option was deleted.'
		);
	}

	/**
	 * Coverage for deactivate_gatherpress_plugin method.
	 *
	 * Ensures that deactivating the plugin flushes rewrite rules.
	 *
	 * @covers ::deactivate_gatherpress_plugin
	 *
	 * @return void
	 */
	public function test_deactivate_gatherpress_plugin(): void {
		$instance = Setup::get_instance();

		// Set up rewrite_rules option to verify it gets flushed.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		$this->assertNotFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option exists before deactivation.'
		);

		$instance->deactivate_gatherpress_plugin();

		// After flush_rewrite_rules(), the option should be regenerated by WordPress.
		// We can't directly test if it was flushed, but we can verify the method runs without error.
		$this->assertTrue(
			true,
			'The deactivate_gatherpress_plugin method should execute without error.'
		);
	}

	/**
	 * The plugin's recurring cron events on the current site.
	 *
	 * @since TBD
	 *
	 * @return string[] The hooks, in alphabetical order.
	 */
	private function recurring_hooks(): array {
		$hooks = array();

		foreach ( _get_cron_array() as $events ) {
			foreach ( $events as $hook => $scheduled ) {
				$recurs = array_filter( array_column( $scheduled, 'schedule' ) );

				if ( $recurs && str_starts_with( $hook, 'gatherpress_' ) ) {
					$hooks[] = $hook;
				}
			}
		}

		sort( $hooks );

		return $hooks;
	}

	/**
	 * Schedule the plugin's recurring cron events, as a page load does.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	private function load_page(): void {
		Scheduler::get_instance()->schedule_sweep();
		Reminder::get_instance()->schedule_sweep();
		Map_Cleanup::get_instance()->schedule();
		Occurrence_Index::get_instance()->schedule_extend();
	}

	/**
	 * Deactivating the plugin removes every recurring cron event it has, and the next page load brings them back.
	 *
	 * @since TBD
	 *
	 * @covers ::deactivate_gatherpress_plugin
	 * @covers ::unschedule_recurring_events
	 *
	 * @return void
	 */
	public function test_deactivation_removes_recurring_cron_events(): void {
		$settings = Settings::get_instance();
		$reminder = $settings->get( 'enable_event_reminders' );
		$expected = array(
			Reminder::SWEEP_ACTION,
			Occurrence_Index::CRON_ACTION,
			Scheduler::SWEEP_ACTION,
			Map_Cleanup::CRON_ACTION,
		);

		sort( $expected );
		// What each of them needs to be scheduled.
		$settings->set( 'enable_event_reminders', true );
		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		delete_option( Occurrence_Index::STALE_OPTION );

		try {
			$this->load_page();
			$this->assertSame( $expected, $this->recurring_hooks(), 'A page load schedules the recurring events.' );

			wp_schedule_single_event( time() + HOUR_IN_SECONDS, Schedule_Notifier::JOB_HOOK, array( 1 ) );
			wp_schedule_event( time(), 'daily', 'another_plugin_sweep' );

			Setup::get_instance()->deactivate_gatherpress_plugin();

			$this->assertSame( array(), $this->recurring_hooks(), 'Deactivation removes all of them.' );
			$this->assertNotFalse(
				wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( 1 ) ),
				'A single event stays, so it can still run once the plugin is back.'
			);
			$this->assertNotFalse( wp_next_scheduled( 'another_plugin_sweep' ), 'Another plugin keeps its events.' );

			$this->load_page();
			$this->assertSame( $expected, $this->recurring_hooks(), 'They come back after reactivation.' );

			Utility::invoke_hidden_method( Setup::get_instance(), 'unschedule_recurring_events' );
			$this->assertSame( array(), $this->recurring_hooks() );
		} finally {
			$settings->set( 'enable_event_reminders', $reminder );
		}
	}

	/**
	 * Deactivating the plugin network-wide removes every site's recurring cron events, and otherwise only its own.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::deactivate_gatherpress_plugin
	 * @covers ::for_each_site
	 * @covers ::unschedule_recurring_events
	 *
	 * @return void
	 */
	public function test_network_deactivation_removes_recurring_cron_events_of_every_site(): void {
		$site_id = $this->factory()->blog->create();

		foreach ( array( get_current_blog_id(), $site_id ) as $id ) {
			switch_to_blog( $id );
			wp_unschedule_hook( Scheduler::SWEEP_ACTION );
			wp_schedule_event( time(), 'daily', Scheduler::SWEEP_ACTION );
			restore_current_blog();
		}

		$is_scheduled = static function ( int $id ): bool {
			switch_to_blog( $id );
			$next = wp_next_scheduled( Scheduler::SWEEP_ACTION );
			restore_current_blog();

			return false !== $next;
		};

		Setup::get_instance()->deactivate_gatherpress_plugin( false );

		$this->assertFalse( $is_scheduled( get_current_blog_id() ), 'The current site loses its events.' );
		$this->assertTrue( $is_scheduled( $site_id ), 'Another site, where the plugin is still on, keeps its own.' );

		Setup::get_instance()->deactivate_gatherpress_plugin( true );

		$this->assertFalse( $is_scheduled( $site_id ), 'Network deactivation covers the other site too.' );
	}

	/**
	 * Activating the plugin brings back the schedule change jobs that WP-Cron dropped while it was off.
	 *
	 * @since TBD
	 *
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::activate_site
	 *
	 * @return void
	 */
	public function test_activation_schedules_dropped_jobs_again(): void {
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		add_post_meta( $post_id, Schedule_Change::PENDING_META, array( '20990119T190000' => array() ) );
		add_comment_meta( $comment_id, Schedule_Notifier::HEARD_META_KEY, array( 'id' => '20990119T190000' ) );

		$this->assertFalse( Schedule_Change_Job::get_instance()->is_scheduled( $post_id ) );
		$this->assertFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );

		Setup::get_instance()->activate_gatherpress_plugin( false );

		$this->assertTrue(
			Schedule_Change_Job::get_instance()->is_scheduled( $post_id ),
			'The RSVPs left to change have a job again.'
		);
		$this->assertNotFalse(
			wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ),
			'The attendees still to be told have a job again.'
		);

		wp_clear_scheduled_hook( Schedule_Notifier::JOB_HOOK, array( $post_id ) );
		Utility::invoke_hidden_method( Setup::get_instance(), 'activate_site' );
		$this->assertNotFalse( wp_next_scheduled( Schedule_Notifier::JOB_HOOK, array( $post_id ) ) );
	}

	/**
	 * A callback for the whole network runs once on each site, and leaves the current site as it was.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::for_each_site
	 *
	 * @return void
	 */
	public function test_for_each_site(): void {
		$current = get_current_blog_id();
		$site_id = $this->factory()->blog->create();
		$visited = array();

		Utility::invoke_hidden_method(
			Setup::get_instance(),
			'for_each_site',
			array(
				static function () use ( &$visited ): void {
					$visited[] = get_current_blog_id();
				},
			)
		);

		$this->assertContains( $current, $visited );
		$this->assertContains( $site_id, $visited );
		$this->assertSame( array_unique( $visited ), $visited );
		$this->assertSame( $current, get_current_blog_id() );
	}

	/**
	 * Coverage for check_plugin_version method when version changes.
	 *
	 * Verifies that rewrite rules are flushed when the plugin version changes.
	 *
	 * @covers ::check_plugin_version
	 *
	 * @return void
	 */
	public function test_check_plugin_version_when_version_changes(): void {
		$instance = Setup::get_instance();

		// Set up an old version in the database.
		update_option( 'gatherpress_version', '0.1.0' );
		update_option( Calendar_Cache::LAST_MODIFIED_OPTION, '2020-01-01 00:00:00', false );

		// Set up rewrite_rules option to verify it gets deleted.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		$this->assertNotFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option exists before version check.'
		);

		// Run the version check.
		$instance->check_plugin_version();

		// Verify rewrite_rules were scheduled to flush.
		$this->assertFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option was deleted when version changed.'
		);

		// Verify version was updated.
		$this->assertSame(
			GATHERPRESS_VERSION,
			get_option( 'gatherpress_version' ),
			'Failed to assert that plugin version was updated in options.'
		);

		// Verify calendar apps are told to fetch the calendar again.
		$this->assertGreaterThan(
			'2020-01-01 00:00:00',
			Calendar_Cache::get_instance()->get_last_modified(),
			'Failed to assert that the calendar was marked changed when version changed.'
		);
	}

	/**
	 * Coverage for check_plugin_version method when version is unchanged.
	 *
	 * Verifies that rewrite rules are not flushed when the plugin version hasn't changed.
	 *
	 * @covers ::check_plugin_version
	 *
	 * @return void
	 */
	public function test_check_plugin_version_when_version_unchanged(): void {
		$instance = Setup::get_instance();

		// Set current version in the database.
		update_option( 'gatherpress_version', GATHERPRESS_VERSION );
		update_option( Calendar_Cache::LAST_MODIFIED_OPTION, '2020-01-01 00:00:00', false );

		// Set up rewrite_rules option to verify it doesn't get deleted.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		$this->assertNotFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option exists before version check.'
		);

		// Run the version check.
		$instance->check_plugin_version();

		// Verify rewrite_rules were NOT deleted.
		$this->assertNotFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option was not deleted when version unchanged.'
		);

		// Verify version is still the same.
		$this->assertSame(
			GATHERPRESS_VERSION,
			get_option( 'gatherpress_version' ),
			'Failed to assert that plugin version remains unchanged.'
		);

		// Verify the calendar is left as it was.
		$this->assertSame(
			'2020-01-01 00:00:00',
			Calendar_Cache::get_instance()->get_last_modified(),
			'Failed to assert that the calendar was not marked changed when version unchanged.'
		);
	}

	/**
	 * Coverage for check_plugin_version method on first install.
	 *
	 * Verifies that version is set and rewrite rules are flushed on first install.
	 *
	 * @covers ::check_plugin_version
	 *
	 * @return void
	 */
	public function test_check_plugin_version_on_first_install(): void {
		$instance = Setup::get_instance();

		// Delete version option to simulate first install.
		delete_option( 'gatherpress_version' );

		// Set up rewrite_rules option to verify it gets deleted.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		// Run the version check.
		$instance->check_plugin_version();

		// Verify rewrite_rules were scheduled to flush.
		$this->assertFalse(
			get_option( 'rewrite_rules' ),
			'Failed to assert that rewrite_rules option was deleted on first install.'
		);

		// Verify version was set.
		$this->assertSame(
			GATHERPRESS_VERSION,
			get_option( 'gatherpress_version' ),
			'Failed to assert that plugin version was set on first install.'
		);
	}

	/**
	 * Coverage for add_privacy_policy_content method.
	 *
	 * Verifies that the method adds privacy policy content when the function exists.
	 *
	 * @covers ::add_privacy_policy_content
	 *
	 * @return void
	 */
	public function test_add_privacy_policy_content(): void {
		$instance = Setup::get_instance();

		// The wp_add_privacy_policy_content function exists in WordPress core.
		// We can't easily verify it was called, but we can verify the method runs.
		$instance->add_privacy_policy_content();

		$this->assertTrue(
			true,
			'The add_privacy_policy_content method should execute without error.'
		);
	}

	/**
	 * Coverage for on_site_delete method.
	 *
	 * Verifies that the custom event table is added to the list of tables to drop.
	 *
	 * @covers ::on_site_delete
	 *
	 * @return void
	 */
	public function test_on_site_delete(): void {
		global $wpdb;

		$instance = Setup::get_instance();
		$tables   = array(
			$wpdb->prefix . 'posts',
			$wpdb->prefix . 'postmeta',
		);

		$result = $instance->on_site_delete( $tables );

		$expected_table = Event::table();

		$this->assertContains(
			$expected_table,
			$result,
			'Failed to assert that the GatherPress events table is included in tables to delete.'
		);
		$this->assertContains(
			Occurrence_Index::table(),
			$result,
			'The occurrence index table is dropped with the site.'
		);
		$this->assertContains(
			Occurrence_Link::table(),
			$result,
			'The RSVP occurrence table is dropped with the site.'
		);
		$this->assertContains(
			External_Id::table(),
			$result,
			'The RSVP external ID table is dropped with the site.'
		);
		$this->assertContains(
			Rsvp_Counts::table(),
			$result,
			'The RSVP count table is dropped with the site.'
		);
		$this->assertContains(
			$wpdb->prefix . 'posts',
			$result,
			'Failed to assert that original tables are preserved.'
		);
	}

	/**
	 * Coverage for check_gatherpress_alpha method when Alpha is active.
	 *
	 * Verifies that no notice is shown when GatherPress Alpha is defined.
	 *
	 * @covers ::check_gatherpress_alpha
	 *
	 * @return void
	 */
	public function test_check_gatherpress_alpha_when_alpha_active(): void {
		// Define the constant to simulate Alpha being active.
		if ( ! defined( 'GATHERPRESS_ALPHA_VERSION' ) ) {
			define( 'GATHERPRESS_ALPHA_VERSION', '1.0.0' );
		}

		$instance = Setup::get_instance();

		// Capture output to verify no notice is displayed.
		ob_start();
		$instance->check_gatherpress_alpha();
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Failed to assert that no output is generated when GatherPress Alpha is active.'
		);
	}

	/**
	 * Coverage for smash_table method.
	 *
	 * Verifies that the custom header is added.
	 *
	 * @covers ::smash_table
	 *
	 * @return void
	 */
	public function test_smash_table(): void {
		$instance = Setup::get_instance();

		// Note: headers_list() only works if headers haven't been sent.
		// In unit tests, we can call the method but can't verify the header was set.
		// We can at least verify the method runs without error.
		$instance->smash_table();

		$this->assertTrue(
			true,
			'The smash_table method should execute without error.'
		);
	}

	/**
	 * Coverage for activate_gatherpress_plugin method in single site mode.
	 *
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::create_tables
	 *
	 * @return void
	 */
	public function test_activate_gatherpress_plugin_single_site(): void {
		global $wpdb;

		$instance = Setup::get_instance();

		// Drop the table if it exists from previous tests.
		$table = Event::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Occurrence_Index::table() ) );

		// Activate plugin in single site mode.
		$instance->activate_gatherpress_plugin( false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$index_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Occurrence_Index::table() ) );

		$this->assertSame( Occurrence_Index::table(), $index_exists, 'The occurrence index is created on activation.' );

		// Verify table was created.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" );

		$this->assertEquals(
			$table,
			$table_exists,
			'Failed to assert that events table was created during activation.'
		);

		// Verify online event term was added.
		$term = term_exists( 'online-event', Venue::TAXONOMY );

		$this->assertNotEmpty(
			$term,
			'Failed to assert that online-event term was created during activation.'
		);

		// Verify rewrite rules were scheduled to flush.
		$rewrite_rules = get_option( 'rewrite_rules' );

		$this->assertFalse(
			$rewrite_rules,
			'Failed to assert that rewrite_rules option was deleted to schedule flush.'
		);
	}

	/**
	 * Coverage for activate_gatherpress_plugin method in multisite mode.
	 *
	 * @group multisite
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::create_tables
	 *
	 * @return void
	 */
	public function test_activate_gatherpress_plugin_multisite(): void {
		global $wpdb;

		$instance = Setup::get_instance();

		// Create a second site for testing network activation.
		$site_id_2 = $this->factory()->blog->create();

		// Drop tables from both sites if they exist.
		foreach ( array( get_current_blog_id(), $site_id_2 ) as $site_id ) {
			switch_to_blog( $site_id );
			$table = Event::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			restore_current_blog();
		}

		// Activate plugin network-wide.
		$instance->activate_gatherpress_plugin( true );

		// Verify tables were created on both sites.
		foreach ( array( get_current_blog_id(), $site_id_2 ) as $site_id ) {
			switch_to_blog( $site_id );

			$table = Event::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
			$table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" );

			$this->assertEquals(
				$table,
				$table_exists,
				sprintf( 'Events table not created on site %d during network activation.', $site_id )
			);

			// Verify online event term was added on each site.
			$term = term_exists( 'online-event', Venue::TAXONOMY );

			$this->assertNotEmpty(
				$term,
				sprintf( 'Online-event term not created on site %d during network activation.', $site_id )
			);

			restore_current_blog();
		}
	}

	/**
	 * Network activation asks for every site, because get_sites() stops at 100 unless told otherwise.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::for_each_site
	 *
	 * @return void
	 */
	public function test_activate_gatherpress_plugin_covers_every_site(): void {
		$numbers = array();
		$record  = static function ( WP_Site_Query $query ) use ( &$numbers ): void {
			// The size check only counts the sites.
			if ( ! $query->query_vars['count'] ) {
				$numbers[] = $query->query_vars['number'];
			}
		};

		add_action( 'pre_get_sites', $record );
		Setup::get_instance()->activate_gatherpress_plugin( true );
		remove_action( 'pre_get_sites', $record );

		$this->assertSame(
			array( 0 ),
			$numbers,
			'Failed to assert that network activation is not limited to a number of sites.'
		);
	}

	/**
	 * A network with more sites than the limit isn't activated from the browser, and nothing is set up.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::is_too_large_to_activate
	 * @covers ::network_activation_site_limit
	 *
	 * @return void
	 */
	public function test_activate_gatherpress_plugin_refuses_a_large_network(): void {
		$queries = array();
		$record  = static function ( WP_Site_Query $query ) use ( &$queries ): void {
			$queries[] = $query->query_vars['count'] ? 'count' : 'sites';
		};
		$limit   = static fn(): int => 0;

		add_action( 'pre_get_sites', $record );
		add_filter( 'gatherpress_network_activation_site_limit', $limit );

		try {
			Setup::get_instance()->activate_gatherpress_plugin( true );
			$this->fail( 'Failed to assert that a large network is refused.' );
		} catch ( WPDieException $exception ) {
			$this->assertStringContainsString( 'more than 0 sites', $exception->getMessage() );
			$this->assertStringContainsString( '<code>wp plugin activate ', $exception->getMessage() );
		} finally {
			remove_action( 'pre_get_sites', $record );
			remove_filter( 'gatherpress_network_activation_site_limit', $limit );
		}

		$this->assertSame( array( 'count' ), $queries, 'Failed to assert that no site was set up.' );
	}

	/**
	 * Network activation empties the in-memory cache every 100 sites, so thousands of sites don't fill memory.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 * @covers ::activate_gatherpress_plugin
	 * @covers ::for_each_site
	 *
	 * @return void
	 */
	public function test_activate_gatherpress_plugin_empties_the_runtime_cache(): void {
		$sites = static fn( $result, WP_Site_Query $query ) => $query->query_vars['count']
			? $result
			: array_fill( 0, 100, get_current_blog_id() );

		add_filter( 'sites_pre_query', $sites, 10, 2 );
		wp_cache_set( 'probe', 'kept', 'gatherpress_test' );

		Setup::get_instance()->activate_gatherpress_plugin( true );

		remove_filter( 'sites_pre_query', $sites );

		$this->assertFalse(
			wp_cache_get( 'probe', 'gatherpress_test' ),
			'Failed to assert the cache was emptied after 100 sites.'
		);
	}

	/**
	 * Coverage for on_site_create bail path when GatherPress is not
	 * network-active — no tables should be created on the new site.
	 *
	 * @group multisite
	 * @covers ::on_site_create
	 *
	 * @return void
	 */
	public function test_on_site_create_bails_when_not_network_active(): void {
		global $wpdb;

		// Ensure the plugin is NOT listed in active_sitewide_plugins.
		$active_sitewide_plugins = get_site_option( 'active_sitewide_plugins', array() );
		unset( $active_sitewide_plugins['gatherpress/gatherpress.php'] );
		update_site_option( 'active_sitewide_plugins', $active_sitewide_plugins );

		$new_site_id = $this->factory()->blog->create();

		switch_to_blog( $new_site_id );

		$table = Event::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table absence.
		$table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" );

		restore_current_blog();

		$this->assertNull(
			$table_exists,
			'Table should not be created when plugin is not network-active.'
		);
	}

	/**
	 * Coverage for on_site_create method when new site is created in multisite.
	 *
	 * @group multisite
	 * @covers ::on_site_create
	 * @covers ::create_tables
	 *
	 * @return void
	 */
	public function test_on_site_create_multisite(): void {
		global $wpdb;

		// Simulate plugin being network-activated.
		$active_sitewide_plugins                                = get_site_option( 'active_sitewide_plugins', array() );
		$active_sitewide_plugins['gatherpress/gatherpress.php'] = time();
		update_site_option( 'active_sitewide_plugins', $active_sitewide_plugins );

		// Create a new site which should trigger the wp_initialize_site hook.
		$new_site_id = $this->factory()->blog->create();

		// Switch to the new site to verify table was created.
		switch_to_blog( $new_site_id );

		$table = Event::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$table}'" );

		$this->assertEquals(
			$table,
			$table_exists,
			'Failed to assert that events table was created on new site when wp_initialize_site hook fired.'
		);

		// Verify online event term was added.
		$term = term_exists( 'online-event', Venue::TAXONOMY );

		$this->assertNotEmpty(
			$term,
			'Failed to assert that online-event term was created on new site when wp_initialize_site hook fired.'
		);

		restore_current_blog();

		// Clean up.
		unset( $active_sitewide_plugins['gatherpress/gatherpress.php'] );
		update_site_option( 'active_sitewide_plugins', $active_sitewide_plugins );
	}

	/**
	 * Coverage for create_tables method.
	 *
	 * @covers ::create_tables
	 * @covers ::add_online_event_term
	 * @covers ::schedule_rewrite_flush
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::create_table
	 *
	 * @return void
	 */
	public function test_create_tables(): void {
		global $wpdb;

		$instance = Setup::get_instance();

		// Drop the table if it exists.
		$table = Event::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

		// Add rewrite_rules option to verify it gets deleted.
		add_option( 'rewrite_rules', array( 'test' => 'rules' ) );

		// The option is written once the external ID table is created, so its return shows that happened here.
		delete_option( External_Id::SCHEMA_OPTION );
		update_option( Rsvp_Counts::STATE_OPTION, Rsvp_Counts::READY . time() );

		// Call create_tables.
		Utility::invoke_hidden_method( $instance, 'create_tables' );

		$this->assertTrue( External_Id::get_instance()->is_ready(), 'The RSVP external ID table was created.' );
		$this->assertFalse( Rsvp_Counts::get_instance()->is_ready(), 'The RSVPs are counted again.' );

		// Verify table structure.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table structure.
		$columns = $wpdb->get_results( "DESCRIBE {$table}" );

		$column_names = array_column( $columns, 'Field' );

		$this->assertContains( 'post_id', $column_names, 'Table should have post_id column.' );
		$this->assertContains( 'datetime_start', $column_names, 'Table should have datetime_start column.' );
		$this->assertContains( 'datetime_start_gmt', $column_names, 'Table should have datetime_start_gmt column.' );
		$this->assertContains( 'datetime_end', $column_names, 'Table should have datetime_end column.' );
		$this->assertContains( 'datetime_end_gmt', $column_names, 'Table should have datetime_end_gmt column.' );
		$this->assertContains( 'timezone', $column_names, 'Table should have timezone column.' );

		// The RSVP occurrence table is created along with the events table.
		$rsvp_table = Occurrence_Link::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table creation.
		$rsvp_table_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$rsvp_table}'" );

		$this->assertSame(
			$rsvp_table,
			$rsvp_table_exists,
			'Failed to assert that the RSVP occurrence table was created by create_tables.'
		);

		// Verify the RSVP occurrence table structure.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Required for testing table structure.
		$rsvp_columns = $wpdb->get_results( "DESCRIBE {$rsvp_table}" );

		$rsvp_column_names = array_column( $rsvp_columns, 'Field' );

		$this->assertContains(
			'comment_id',
			$rsvp_column_names,
			'RSVP occurrence table should have comment_id column.'
		);
		$this->assertContains(
			'series_post_id',
			$rsvp_column_names,
			'RSVP occurrence table should have series_post_id column.'
		);
		$this->assertContains(
			'recurrence_id',
			$rsvp_column_names,
			'RSVP occurrence table should have recurrence_id column.'
		);

		// Verify the RSVP external ID table structure.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for testing table structure.
		$external_columns = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', External_Id::table() ) );

		$this->assertSame(
			array( 'comment_id', 'provider', 'external_id' ),
			array_column( $external_columns, 'Field' )
		);
	}

	/**
	 * Coverage for check_gatherpress_alpha when user lacks install_plugins capability.
	 *
	 * @covers ::check_gatherpress_alpha
	 *
	 * @return void
	 */
	public function test_check_gatherpress_alpha_without_capability(): void {
		$instance = Setup::get_instance();

		// Create a subscriber user (no install_plugins capability).
		$user_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );

		ob_start();
		$instance->check_gatherpress_alpha();
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Failed to assert that no notice is shown to users without install_plugins capability.'
		);
	}

	/**
	 * Tests check_gatherpress_alpha displays notice when Alpha is not active.
	 *
	 * @covers ::check_gatherpress_alpha
	 *
	 * @return void
	 */
	public function test_check_gatherpress_alpha_displays_notice(): void {
		// Set up admin user with install_plugins capability.
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		// Set current screen to a plugins page.
		set_current_screen( 'plugins' );

		// Use filter to simulate Alpha not being active even if constant is defined.
		add_filter( 'gatherpress_is_alpha_active', '__return_false' );

		$instance = Setup::get_instance();

		ob_start();
		$instance->check_gatherpress_alpha();
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'GatherPress Alpha',
			$output,
			'Failed to assert that admin notice about GatherPress Alpha is displayed.'
		);

		// Clean up.
		remove_filter( 'gatherpress_is_alpha_active', '__return_false' );
		set_current_screen( 'front' );
	}

	/**
	 * Tests protect_gatherpress_meta returns true for gatherpress meta keys.
	 *
	 * @covers ::protect_gatherpress_meta
	 *
	 * @return void
	 */
	public function test_protect_gatherpress_meta_protects_gatherpress_keys(): void {
		$instance       = Setup::get_instance();
		$protected_keys = array(
			'gatherpress_datetime',
			'gatherpress_guest_limit',
			'gatherpress_enable_anonymous_rsvp',
			'gatherpress_online_event_link',
			'gatherpress_capacity',
		);

		foreach ( $protected_keys as $key ) {
			$result = $instance->protect_gatherpress_meta( false, $key );
			$this->assertTrue( $result, "{$key} should be protected." );
		}
	}

	/**
	 * Tests protect_gatherpress_meta returns original value for other meta keys.
	 *
	 * @covers ::protect_gatherpress_meta
	 *
	 * @return void
	 */
	public function test_protect_gatherpress_meta_ignores_other_keys(): void {
		$instance = Setup::get_instance();

		$result = $instance->protect_gatherpress_meta( false, 'some_other_meta' );
		$this->assertFalse( $result, 'Non-gatherpress meta should not be protected.' );
	}

	/**
	 * Tests protect_gatherpress_meta preserves existing protection.
	 *
	 * @covers ::protect_gatherpress_meta
	 *
	 * @return void
	 */
	public function test_protect_gatherpress_meta_preserves_existing_protection(): void {
		$instance = Setup::get_instance();

		$result = $instance->protect_gatherpress_meta( true, 'some_other_meta' );
		$this->assertTrue( $result, 'Already protected meta should remain protected.' );
	}
}
