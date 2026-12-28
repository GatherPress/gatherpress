<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Admin_List.
 *
 * @package GatherPress\Core\Event
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Event;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Admin_List;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Setup as Event_Setup;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Counts as Rsvp_Counts;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Topic;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use stdClass;
use WP_Query;

/**
 * Class Test_Admin_List.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Admin_List
 */
class Test_Admin_List extends Base {

	/**
	 * Coverage for setup_hooks method.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Admin_List::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'pre_get_posts',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rsvp_sorting' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'query_vars',
				'priority' => 10,
				'callback' => array( $instance, 'query_vars' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'disable_months_dropdown',
				'priority' => 10,
				'callback' => array( $instance, 'disable_months_dropdown' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'restrict_manage_posts',
				'priority' => 10,
				'callback' => array( $instance, 'render_date_filters' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'restrict_manage_posts',
				'priority' => 10,
				'callback' => array( $instance, 'render_taxonomy_filters' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'registered_post_type',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_register_post_type_hooks' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for maybe_register_post_type_hooks method.
	 *
	 * @covers ::maybe_register_post_type_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_post_type_hooks(): void {
		$instance = Admin_List::get_instance();
		$test_pt  = 'test_event_admin';

		// Register a temporary post type with gatherpress-event-date support.
		register_post_type(
			$test_pt,
			array(
				'label'    => 'Test Events',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// Call the method directly (normally fired via the registered_post_type action).
		$instance->maybe_register_post_type_hooks( $test_pt );

		// Verify per-post-type hooks were registered for the test post type.
		$this->assertNotFalse(
			has_filter( sprintf( 'manage_edit-%s_sortable_columns', $test_pt ), array( $instance, 'sortable_columns' ) ), // phpcs:ignore Generic.Files.LineLength.TooLong
			'Should register sortable_columns filter for event post type.'
		);
		$this->assertNotFalse(
			has_filter( sprintf( 'views_edit-%s', $test_pt ), array( $instance, 'views_edit' ) ),
			'Should register views_edit filter for event post type.'
		);
		$this->assertNotFalse(
			has_action( sprintf( 'manage_%s_posts_custom_column', $test_pt ), array( $instance, 'custom_columns' ) ),
			'Should register custom_columns action for event post type.'
		);
		$this->assertNotFalse(
			has_filter( sprintf( 'manage_%s_posts_columns', $test_pt ), array( $instance, 'set_custom_columns' ) ),
			'Should register set_custom_columns filter for event post type.'
		);
		$this->assertNotFalse(
			has_filter( sprintf( 'manage_%s_posts_columns', $test_pt ), array( $instance, 'remove_comments_column' ) ),
			'Should register remove_comments_column filter for event post type.'
		);

		// Clean up the temporary post type.
		unregister_post_type( $test_pt );
	}

	/**
	 * Bails when the post type does not declare gatherpress-event-date support.
	 *
	 * @covers ::maybe_register_post_type_hooks
	 *
	 * @return void
	 */
	public function test_maybe_register_post_type_hooks_skips_unsupported_post_type(): void {
		$instance = Admin_List::get_instance();

		// Standard 'post' does not declare gatherpress-event-date support.
		$instance->maybe_register_post_type_hooks( 'post' );

		$this->assertFalse(
			has_filter( 'manage_edit-post_sortable_columns', array( $instance, 'sortable_columns' ) ),
			'Should not register event-admin hooks for post types without gatherpress-event-date support.'
		);
	}

	/**
	 * Coverage for sortable_columns method.
	 *
	 * @covers ::sortable_columns
	 *
	 * @return void
	 */
	public function test_sortable_columns(): void {
		$instance = Admin_List::get_instance();
		$default  = array( 'unit' => 'test' );
		$expects  = array(
			'unit'     => 'test',
			'datetime' => 'datetime',
			'rsvps'    => 'rsvps',
		);

		$this->assertSame(
			$expects,
			$instance->sortable_columns( $default ),
			'Failed to assert correct sortable columns.'
		);
	}

	/**
	 * Coverage for views_edit method when no screen is available.
	 *
	 * Exercises the ! $screen early return, which can occur in multisite contexts
	 * where get_current_screen() returns null before any screen is set.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_no_screen(): void {
		$instance = Admin_List::get_instance();

		// Ensure no screen is set so get_current_screen() returns null.
		unset( $GLOBALS['current_screen'] );

		$view_links = array( 'all' => '<a href="#">All</a>' );
		$result     = $instance->views_edit( $view_links );

		$this->assertSame( $view_links, $result, 'Should return view_links unchanged when no screen.' );
	}

	/**
	 * Coverage for views_edit method with no events.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_adds_links(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		$view_links = array(
			'all'     => '<a href="#">All</a>',
			'publish' => '<a href="#">Published</a>',
			'draft'   => '<a href="#">Draft</a>',
		);

		$result = $instance->views_edit( $view_links );

		set_current_screen( 'front' );

		// Should have original links plus upcoming and past.
		$this->assertArrayHasKey( 'upcoming', $result, 'Should have upcoming link.' );
		$this->assertArrayHasKey( 'past', $result, 'Should have past link.' );
		$this->assertArrayHasKey( 'all', $result, 'Should preserve all link.' );
		$this->assertArrayHasKey( 'publish', $result, 'Should preserve publish link.' );
		$this->assertArrayHasKey( 'draft', $result, 'Should preserve draft link.' );

		// Verify count spans are present.
		$this->assertStringContainsString(
			'<span class="count">',
			$result['upcoming'],
			'Upcoming link should contain count span.'
		);
		$this->assertStringContainsString(
			'<span class="count">',
			$result['past'],
			'Past link should contain count span.'
		);

		// Verify links contain proper query args.
		$this->assertStringContainsString(
			'gatherpress_event_query=upcoming',
			$result['upcoming'],
			'Upcoming link should have correct query arg.'
		);
		$this->assertStringContainsString(
			'gatherpress_event_query=past',
			$result['past'],
			'Past link should have correct query arg.'
		);

		// Verify sort order: upcoming should be asc, past should be desc.
		$this->assertStringContainsString(
			'order=asc',
			$result['upcoming'],
			'Upcoming link should sort ascending.'
		);
		$this->assertStringContainsString(
			'order=desc',
			$result['past'],
			'Past link should sort descending.'
		);

		// Verify the labels.
		$this->assertStringContainsString( 'Upcoming', $result['upcoming'], 'Should contain Upcoming label.' );
		$this->assertStringContainsString( 'Past', $result['past'], 'Should contain Past label.' );
	}

	/**
	 * Coverage for views_edit method link placement.
	 *
	 * Upcoming and Past should be inserted after the first link (All).
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_placement(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		$view_links = array(
			'all'     => '<a href="#">All</a>',
			'publish' => '<a href="#">Published</a>',
		);

		$result = $instance->views_edit( $view_links );
		$keys   = array_keys( $result );

		$this->assertEquals( 'all', $keys[0], 'First link should be all.' );
		$this->assertEquals( 'upcoming', $keys[1], 'Second link should be upcoming.' );
		$this->assertEquals( 'past', $keys[2], 'Third link should be past.' );
		$this->assertEquals( 'publish', $keys[3], 'Fourth link should be publish.' );

		set_current_screen( 'front' );
	}

	/**
	 * Coverage for views_edit method with active upcoming view.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_active_upcoming(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Simulate an active upcoming view via GET parameter.
		$this->set_url_params( array( 'gatherpress_event_query' => 'upcoming' ) );

		// WordPress marks "All" as current by default.
		$view_links = array(
			'all' => '<a href="#" class="current" aria-current="page">All</a>',
		);

		$result = $instance->views_edit( $view_links );

		$this->assertStringContainsString(
			'class="current"',
			$result['upcoming'],
			'Active upcoming link should have current class.'
		);
		$this->assertStringContainsString(
			'aria-current="page"',
			$result['upcoming'],
			'Active upcoming link should have aria-current attribute.'
		);

		// Past should not be marked as current.
		$this->assertStringNotContainsString(
			'class="current"',
			$result['past'],
			'Past link should not have current class.'
		);

		// "All" should have its current class removed.
		$this->assertStringNotContainsString(
			'class="current"',
			$result['all'],
			'All link should not have current class when filter is active.'
		);

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Coverage for views_edit method with active past view.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_active_past(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Simulate an active past view via GET parameter.
		$this->set_url_params( array( 'gatherpress_event_query' => 'past' ) );

		$view_links = array(
			'all' => '<a href="#">All</a>',
		);

		$result = $instance->views_edit( $view_links );

		$this->assertStringContainsString(
			'class="current"',
			$result['past'],
			'Active past link should have current class.'
		);

		// Upcoming should not be marked as current.
		$this->assertStringNotContainsString(
			'class="current"',
			$result['upcoming'],
			'Upcoming link should not have current class.'
		);

		// Clean up.
		set_current_screen( 'front' );
	}

	/**
	 * Coverage for views_edit method with no active event query filter.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_no_active_filter(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Ensure no event query filter is set.

		// WordPress marks "All" as current by default.
		$view_links = array(
			'all' => '<a href="#" class="current" aria-current="page">All</a>',
		);

		$result = $instance->views_edit( $view_links );

		// Neither Upcoming nor Past should be marked as current.
		$this->assertStringNotContainsString(
			'class="current"',
			$result['upcoming'],
			'Upcoming link should not have current class without filter.'
		);
		$this->assertStringNotContainsString(
			'class="current"',
			$result['past'],
			'Past link should not have current class without filter.'
		);

		// "All" should keep its current class.
		$this->assertStringContainsString(
			'class="current"',
			$result['all'],
			'All link should keep current class when no filter is active.'
		);

		set_current_screen( 'front' );
	}

	/**
	 * Coverage for views_edit adding current class to "All" when WordPress omits it.
	 *
	 * When extra $_GET params are present, WordPress core's
	 * `is_base_request()` returns false and the "All" view link loses its
	 * `current` class — `views_edit()` defensively re-adds it.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_all_gets_current_when_missing(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Ensure no event query filter is set.

		// Simulate WordPress not adding current class because extra $_GET
		// params break is_base_request().
		$view_links = array(
			'all' => '<a href="#">All</a>',
		);

		$result = $instance->views_edit( $view_links );

		// "All" should get the current class added by views_edit.
		$this->assertStringContainsString(
			'class="current"',
			$result['all'],
			'All link should get current class when no filter is active.'
		);
		$this->assertStringContainsString(
			'aria-current="page"',
			$result['all'],
			'All link should get aria-current when no filter is active.'
		);

		set_current_screen( 'front' );
	}

	/**
	 * `views_edit()` must not stamp "current" on "All" when WordPress
	 * core has already marked another built-in view (Published, Draft,
	 * Trash) as current. Without the guard, both "All" and the actual
	 * status filter would render bold simultaneously.
	 *
	 * @covers ::views_edit
	 *
	 * @return void
	 */
	public function test_views_edit_does_not_mark_all_when_status_filter_is_current(): void {
		$instance = Admin_List::get_instance();

		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Simulate WordPress's view-link output when the user is on the
		// Published filter: "All" is plain, "publish" carries `current`.
		$view_links = array(
			'all'     => '<a href="#all">All</a>',
			'publish' => '<a href="#publish" class="current" aria-current="page">Published</a>',
		);

		$result = $instance->views_edit( $view_links );

		$this->assertStringNotContainsString(
			'class="current"',
			$result['all'],
			'All link must stay un-marked when another status filter is current.'
		);
		$this->assertStringContainsString(
			'class="current"',
			$result['publish'],
			'Published link should retain its current class.'
		);

		set_current_screen( 'front' );
	}

	/**
	 * Coverage for views_edit method with event counts displayed.
	 *
	 * @covers ::views_edit
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_views_edit_displays_counts(): void {
		$instance = Admin_List::get_instance();

		// Create a published upcoming event.
		$post_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Reset cached counts after event creation so fresh queries run.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		set_current_screen( 'edit-' . Event::POST_TYPE );

		$view_links = array(
			'all' => '<a href="#">All</a>',
		);

		$result = $instance->views_edit( $view_links );

		set_current_screen( 'front' );

		// Upcoming should show count of 1.
		$this->assertStringContainsString(
			'<span class="count">(1)</span>',
			$result['upcoming'],
			'Upcoming link should show count of 1.'
		);

		// Past should show count of 0.
		$this->assertStringContainsString(
			'<span class="count">(0)</span>',
			$result['past'],
			'Past link should show count of 0.'
		);
	}

	/**
	 * Coverage for get_event_counts method with no events.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_no_events(): void {
		$instance = Admin_List::get_instance();

		// Reset cached counts and invoke the protected method.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		$this->assertArrayHasKey( 'upcoming', $counts, 'Should have upcoming key.' );
		$this->assertArrayHasKey( 'past', $counts, 'Should have past key.' );
		$this->assertSame( 0, $counts['upcoming'], 'Should have 0 upcoming events.' );
		$this->assertSame( 0, $counts['past'], 'Should have 0 past events.' );
	}

	/**
	 * Coverage for get_event_counts method with upcoming events.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_with_upcoming(): void {
		$instance = Admin_List::get_instance();

		// Create a published event in the future.
		$post_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Reset cached counts before querying.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		$this->assertSame( 1, $counts['upcoming'], 'Should have 1 upcoming event.' );
		$this->assertSame( 0, $counts['past'], 'Should have 0 past events.' );
	}

	/**
	 * Coverage for get_event_counts method with past events.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_with_past(): void {
		$instance = Admin_List::get_instance();

		// Create a published event in the past.
		$post_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Reset cached counts before querying.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		$this->assertSame( 0, $counts['upcoming'], 'Should have 0 upcoming events.' );
		$this->assertSame( 1, $counts['past'], 'Should have 1 past event.' );
	}

	/**
	 * Coverage for get_event_counts method with mixed events.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_with_mixed(): void {
		$instance = Admin_List::get_instance();

		// Create a published upcoming event.
		$upcoming_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $upcoming_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Create a published past event.
		$past_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $past_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Create a draft event (should be counted, only trash/auto-draft excluded).
		$draft_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		)->get()->ID;

		$event = new Event( $draft_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+3 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+3 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Reset cached counts before querying.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		$this->assertSame( 2, $counts['upcoming'], 'Should have 2 upcoming events (draft included).' );
		$this->assertSame( 1, $counts['past'], 'Should have 1 past event.' );
	}

	/**
	 * Coverage for get_event_counts method with a currently running event.
	 *
	 * Running events count as upcoming (datetime_end_gmt is still in the
	 * future) and not as past — the buckets pivot on datetime_end_gmt so
	 * a running event lives only in upcoming until it actually ends.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_running_event(): void {
		$instance = Admin_List::get_instance();

		// Create a published event that is currently running.
		$post_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-1 hour' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 hour' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Reset cached counts before querying.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		// Running events count only as upcoming — buckets pivot on datetime_end_gmt.
		$this->assertSame( 1, $counts['upcoming'], 'Running event should count as upcoming.' );
		$this->assertSame( 0, $counts['past'], 'Running event should not count as past.' );
	}

	/**
	 * Events without a date set don't appear in the upcoming/past view counts.
	 *
	 * Events with no row in the `gatherpress_events` table show up only
	 * under the All view — they're neither upcoming nor past, since
	 * there's no datetime to compare against. The counts mirror the
	 * filter in `Query::adjust_admin_event_sorting()`, which uses an
	 * INNER JOIN that drops these rows. Was previously counted as
	 * upcoming via `OR post_id IS NULL`, removed when the admin
	 * defaulted to the All view (see #1610).
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_for_an_event_created_without_dates(): void {
		$instance = Admin_List::get_instance();

		// Reset cached counts.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		// An event created without dates is seeded with the editor's default,
		// which is tomorrow, so it counts as upcoming rather than falling out
		// of both buckets the way a datetime-less event used to (#2054). The
		// seed runs at shutdown so late-arriving meta wins over it (#2116).
		$this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get();

		Event_Setup::get_instance()->resolve_pending_datetimes();

		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );

		$this->assertSame( 1, $counts['upcoming'], 'Event created without dates should count as upcoming.' );
		$this->assertSame( 0, $counts['past'], 'Event created without dates should not count as past.' );
	}

	/**
	 * Coverage for get_event_counts caching to class property.
	 *
	 * Verifies that repeated calls return the cached result without re-querying.
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_caches_result(): void {
		$instance = Admin_List::get_instance();

		// Reset cached counts.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );

		// First call should query the database and cache.
		$counts = Utility::invoke_hidden_method( $instance, 'get_event_counts' );
		$this->assertSame( 0, $counts['upcoming'], 'Should have 0 upcoming events.' );

		// Verify caching: a second call should return the same result without re-querying.
		$counts_second = Utility::invoke_hidden_method( $instance, 'get_event_counts' );
		$this->assertSame( $counts['upcoming'], $counts_second['upcoming'], 'Second call should return the cached value.' ); // phpcs:ignore Generic.Files.LineLength.TooLong

		// Create an event after the first call.
		$post_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 day +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// Second call should return cached result (still 0).
		$counts_cached = Utility::invoke_hidden_method( $instance, 'get_event_counts' );
		$this->assertSame( 0, $counts_cached['upcoming'], 'Cached call should still return 0.' );

		// After resetting the cache, should reflect the new event.
		Utility::set_and_get_hidden_property( $instance, 'event_counts', array() );
		$counts_fresh = Utility::invoke_hidden_method( $instance, 'get_event_counts' );
		$this->assertSame( 1, $counts_fresh['upcoming'], 'Fresh call should return 1 after cache reset.' );
	}

	/**
	 * Coverage for query_vars method.
	 *
	 * @covers ::query_vars
	 *
	 * @return void
	 */
	public function test_query_vars(): void {
		$instance = Admin_List::get_instance();

		$result = $instance->query_vars( array( 'existing_var' ) );

		$this->assertContains(
			'gatherpress_event_query',
			$result,
			'Should add gatherpress_event_query to query vars.'
		);
		$this->assertContains(
			'gatherpress_event_date',
			$result,
			'Should add gatherpress_event_date to query vars.'
		);
		$this->assertContains(
			'existing_var',
			$result,
			'Should preserve existing query vars.'
		);
		$this->assertCount( 3, $result, 'Should have exactly 3 query vars.' );
	}

	/**
	 * Coverage for query_vars method with empty input.
	 *
	 * @covers ::query_vars
	 *
	 * @return void
	 */
	public function test_query_vars_empty_input(): void {
		$instance = Admin_List::get_instance();

		$result = $instance->query_vars( array() );

		$this->assertContains(
			'gatherpress_event_query',
			$result,
			'Should add gatherpress_event_query even with empty input.'
		);
		$this->assertCount( 2, $result, 'Should have exactly 2 query vars.' );
	}

	/**
	 * Coverage for handle_rsvp_sorting method.
	 *
	 * @covers ::handle_rsvp_sorting
	 *
	 * @return void
	 */
	public function test_handle_rsvp_sorting(): void {
		$instance = Admin_List::get_instance();

		// Create a mock query.
		$query = $this->createMock( \WP_Query::class );

		// Test non-admin context (is_admin() returns false by default in tests).
		$query->method( 'is_main_query' )->willReturn( true );
		$query->method( 'get' )->willReturnMap(
			array(
				array( 'post_type', null, Event::POST_TYPE ),
				array( 'orderby', null, 'rsvps' ),
			)
		);

		// Should return early due to non-admin context.
		$instance->handle_rsvp_sorting( $query );

		// Test different post type - should return early.
		$query = $this->createMock( \WP_Query::class );
		$query->method( 'is_main_query' )->willReturn( true );
		$query->method( 'get' )->willReturnMap(
			array(
				array( 'post_type', null, 'post' ),
				array( 'orderby', null, 'rsvps' ),
			)
		);

		$instance->handle_rsvp_sorting( $query );

		// Test non-main query - should return early.
		$query = $this->createMock( \WP_Query::class );
		$query->method( 'is_main_query' )->willReturn( false );
		$query->method( 'get' )->willReturnMap(
			array(
				array( 'post_type', null, Event::POST_TYPE ),
				array( 'orderby', null, 'rsvps' ),
			)
		);

		$instance->handle_rsvp_sorting( $query );

		// Test different orderby - should return early.
		$query = $this->createMock( \WP_Query::class );
		$query->method( 'is_main_query' )->willReturn( true );
		$query->method( 'get' )->willReturnMap(
			array(
				array( 'post_type', null, Event::POST_TYPE ),
				array( 'orderby', null, 'title' ),
			)
		);

		$instance->handle_rsvp_sorting( $query );

		// Since the method primarily adds filters and sets query vars,
		// and we can't easily test is_admin() in unit tests,
		// we'll focus on testing the individual components.
		$this->assertTrue( true ); // Method completed without errors.
	}

	/**
	 * Tests handle_rsvp_sorting with RSVP orderby.
	 *
	 * Covers: RSVP sorting logic.
	 *
	 * @covers ::handle_rsvp_sorting
	 * @covers ::handle_column_sorting
	 * @return void
	 */
	public function test_rsvp_sorting_with_rsvp_orderby(): void {
		global $wp_the_query;

		// Create a WP_Query for events with RSVP sorting.
		$query = new WP_Query(
			array(
				'post_type' => Event::POST_TYPE,
				'orderby'   => 'rsvps',
				'order'     => 'DESC',
			)
		);

		// Set as main query.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary for testing query modifications.
		$wp_the_query = $query;

		// Simulate admin context.
		set_current_screen( 'edit-gatherpress_event' );

		$instance = Admin_List::get_instance();
		$instance->handle_rsvp_sorting( $query );

		// Verify that sorting order was set.
		$this->assertEquals( 'DESC', $query->get( 'rsvp_sort_order' ), 'Should set DESC order' );

		// Verify the filter was added.
		$this->assertNotFalse(
			has_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) ),
			'Should add posts_clauses filter'
		);

		// Clean up.
		remove_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) );
		set_current_screen( 'front' );
	}

	/**
	 * Tests handle_rsvp_sorting with invalid order.
	 *
	 * Covers: Order validation.
	 *
	 * @covers ::handle_rsvp_sorting
	 * @covers ::handle_column_sorting
	 * @return void
	 */
	public function test_rsvp_sorting_with_invalid_order(): void {
		global $wp_the_query;

		// Create a WP_Query for RSVP sorting.
		$query = new WP_Query(
			array(
				'post_type' => Event::POST_TYPE,
				'orderby'   => 'rsvps',
			)
		);

		// Manually set invalid order (bypasses WP_Query's sanitization).
		$query->set( 'order', 'INVALID' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary for testing query modifications.
		$wp_the_query = $query;

		set_current_screen( 'edit-gatherpress_event' );

		$instance = Admin_List::get_instance();
		$instance->handle_rsvp_sorting( $query );

		// Should default to ASC for invalid order.
		$this->assertEquals( 'ASC', $query->get( 'rsvp_sort_order' ), 'Should default to ASC for invalid order' );

		// Clean up.
		remove_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) );
		set_current_screen( 'front' );
	}

	/**
	 * Tests handle_rsvp_sorting early return when post_type is an array.
	 *
	 * Exercises the is_array($post_type) guard in handle_column_sorting(),
	 * which prevents sorting logic from running on multi-post-type queries.
	 *
	 * @covers ::handle_rsvp_sorting
	 * @covers ::handle_column_sorting
	 * @return void
	 */
	public function test_rsvp_sorting_early_return_array_post_type(): void {
		global $wp_the_query;

		// Create a WP_Query with multiple post types (array).
		$query = new WP_Query(
			array(
				'post_type' => array( Event::POST_TYPE, 'post' ),
				'orderby'   => 'rsvps',
			)
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary for testing query modifications.
		$wp_the_query = $query;

		set_current_screen( 'edit-gatherpress_event' );

		$instance = Admin_List::get_instance();
		$instance->handle_rsvp_sorting( $query );

		// Should return early — rsvp_sort_order must not be set.
		$this->assertEmpty( $query->get( 'rsvp_sort_order' ), 'Should not set rsvp_sort_order for array post_type.' );

		set_current_screen( 'front' );
	}

	/**
	 * Tests handle_rsvp_sorting early return when orderby is not 'rsvps'.
	 *
	 * @covers ::handle_rsvp_sorting
	 * @covers ::handle_column_sorting
	 * @return void
	 */
	public function test_rsvp_sorting_early_return_wrong_orderby(): void {
		global $wp_the_query;

		// Create a WP_Query for non-RSVP sorting.
		$query = new WP_Query(
			array(
				'post_type' => Event::POST_TYPE,
				'orderby'   => 'date',
			)
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary for testing query modifications.
		$wp_the_query = $query;

		set_current_screen( 'edit-gatherpress_event' );

		$instance = Admin_List::get_instance();
		$instance->handle_rsvp_sorting( $query );

		// Should not set rsvp_sort_order since orderby is not 'rsvps'.
		$this->assertEmpty( $query->get( 'rsvp_sort_order' ), 'Should not set rsvp_sort_order for non-RSVP orderby' );

		set_current_screen( 'front' );
	}


	/**
	 * Coverage for custom_columns method with datetime column.
	 *
	 * @covers ::custom_columns
	 *
	 * @return void
	 */
	public function test_custom_columns_datetime(): void {
		$instance = Admin_List::get_instance();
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

		ob_start();
		$instance->custom_columns( 'datetime', $post_id );
		$output = ob_get_clean();

		$this->assertNotEmpty( $output, 'Datetime column should produce output.' );
		$this->assertStringContainsString( 'June', $output, 'Datetime output should contain month name.' );
	}


	/**
	 * Coverage for custom_columns method with rsvps column (no RSVPs).
	 *
	 * @covers ::custom_columns
	 *
	 * @return void
	 */
	public function test_custom_columns_rsvps_no_rsvps(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		ob_start();
		$instance->custom_columns( 'rsvps', $post_id );
		$output = ob_get_clean();

		$this->assertStringContainsString( '—', $output, 'RSVPs column should show em dash when no RSVPs.' );
	}

	/**
	 * Coverage for custom_columns method with rsvps column (with approved RSVPs).
	 *
	 * @covers ::custom_columns
	 *
	 * @return void
	 */
	public function test_custom_columns_rsvps_with_approved(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Create approved RSVP.
		$this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
			)
		);

		ob_start();
		$instance->custom_columns( 'rsvps', $post_id );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'gatherpress-rsvp-approved', $output, 'Should show approved RSVP count.' );
		$this->assertStringContainsString( '>1<', $output, 'Should show count of 1.' );
		$this->assertStringContainsString(
			'<span class="screen-reader-text"> approved RSVP</span>',
			$output,
			'Should append the visually hidden accessible-name suffix.'
		);
	}

	/**
	 * Coverage for custom_columns method with rsvps column (with unapproved RSVPs).
	 *
	 * @covers ::custom_columns
	 *
	 * @return void
	 */
	public function test_custom_columns_rsvps_with_unapproved(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Create approved and unapproved RSVPs.
		$this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
			)
		);
		$this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 0,
			)
		);

		ob_start();
		$instance->custom_columns( 'rsvps', $post_id );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'gatherpress-rsvp-pending',
			$output,
			'Should show unapproved RSVP indicator.'
		);
		$this->assertStringContainsString( 'Unapproved RSVPs', $output, 'Should contain title for unapproved.' );
		$this->assertStringContainsString(
			'<span class="screen-reader-text"> unapproved RSVP</span>',
			$output,
			'Should append the visually hidden accessible-name suffix.'
		);
	}

	/**
	 * Coverage for set_custom_columns method.
	 *
	 * @covers ::set_custom_columns
	 *
	 * @return void
	 */
	public function test_set_custom_columns(): void {
		$instance = Admin_List::get_instance();

		// Pin the screen to the event edit screen — production calls go
		// through the `manage_<post_type>_posts_columns` filter, which only
		// fires when that screen is active. Setting it here also exercises
		// the screen-driven `$screen->post_type` branch in
		// `set_custom_columns()`'s venue-taxonomy resolution.
		set_current_screen( 'edit-' . Event::POST_TYPE );

		// Mirror what WP core hands the filter on the events list screen:
		// title + auto-injected taxonomy columns + author + date. Venue
		// taxonomy goes first so the test asserts the venue-first order
		// the production method enforces.
		$default_columns = array(
			'cb'                          => '<input type="checkbox" />',
			'title'                       => 'Title',
			'taxonomy-_gatherpress_venue' => 'Venues',
			'taxonomy-gatherpress_topic'  => 'Topics',
			'author'                      => 'Author',
			'date'                        => 'Date',
		);

		$result = $instance->set_custom_columns( $default_columns );

		set_current_screen( 'front' );

		// Author column is dropped.
		$this->assertArrayNotHasKey( 'author', $result, 'Author column should be removed.' );

		// Custom columns + the auto-injected taxonomy columns survive.
		$this->assertArrayHasKey( 'datetime', $result );
		$this->assertArrayHasKey( 'rsvps', $result );
		$this->assertArrayHasKey( 'taxonomy-_gatherpress_venue', $result );
		$this->assertArrayHasKey( 'taxonomy-gatherpress_topic', $result );

		// Order: cb, title, datetime, rsvps, venue taxonomy, other
		// taxonomies, then trailing built-ins.
		$this->assertSame(
			array(
				'cb',
				'title',
				'datetime',
				'rsvps',
				'taxonomy-_gatherpress_venue',
				'taxonomy-gatherpress_topic',
				'date',
			),
			array_keys( $result ),
			'Sortable custom columns must precede taxonomy columns; venue taxonomy must come first.'
		);
	}

	/**
	 * Coverage for `set_custom_columns()`'s no-screen fallback.
	 *
	 * When `get_current_screen()` returns null (or its `post_type` is
	 * empty) the venue taxonomy resolves through `Event::POST_TYPE`
	 * rather than `$screen->post_type`. Exercises the falsy ternary leg
	 * left uncovered when a screen is set.
	 *
	 * @covers ::set_custom_columns
	 *
	 * @return void
	 */
	public function test_set_custom_columns_falls_back_to_event_post_type_without_screen(): void {
		$instance = Admin_List::get_instance();

		// Ensure no screen is set so the production code falls through
		// to the `Event::POST_TYPE` default.
		unset( $GLOBALS['current_screen'] );

		$default_columns = array(
			'cb'                          => '<input type="checkbox" />',
			'title'                       => 'Title',
			'taxonomy-_gatherpress_venue' => 'Venues',
			'date'                        => 'Date',
		);

		$result = $instance->set_custom_columns( $default_columns );

		$this->assertSame(
			array(
				'cb',
				'title',
				'datetime',
				'rsvps',
				'taxonomy-_gatherpress_venue',
				'date',
			),
			array_keys( $result ),
			'Without a screen, the venue taxonomy still routes through Event::POST_TYPE and lands in the same slot.'
		);
	}

	/**
	 * The `gatherpress_event_datetime_label` filter relabels the
	 * datetime column header without changing the column key, and receives
	 * the screen's post type so consumers can vary the label per post type.
	 *
	 * @covers ::set_custom_columns
	 *
	 * @return void
	 */
	public function test_set_custom_columns_filters_datetime_label(): void {
		$instance        = Admin_List::get_instance();
		$captured_pt_arg = null;

		set_current_screen( 'edit-' . Event::POST_TYPE );

		$relabel = static function ( string $label, string $post_type ) use ( &$captured_pt_arg ): string {
			$captured_pt_arg = $post_type;
			return 'Premiere date';
		};

		add_filter( 'gatherpress_event_datetime_label', $relabel, 10, 2 );

		$result = $instance->set_custom_columns(
			array(
				'cb'    => '<input type="checkbox" />',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);

		remove_filter( 'gatherpress_event_datetime_label', $relabel, 10 );
		set_current_screen( 'front' );

		$this->assertSame(
			'Premiere date',
			$result['datetime'],
			'Datetime column header must reflect the filtered label.'
		);
		$this->assertSame(
			Event::POST_TYPE,
			$captured_pt_arg,
			'Filter must receive the screen post type as its second argument.'
		);
	}

	/**
	 * Coverage for remove_comments_column method.
	 *
	 * @covers ::remove_comments_column
	 *
	 * @return void
	 */
	public function test_remove_comments_column(): void {
		$instance = Admin_List::get_instance();

		// Test with columns that include comments.
		$columns_with_comments = array(
			'cb'       => '<input type="checkbox" />',
			'title'    => 'Title',
			'comments' => 'Comments',
			'date'     => 'Date',
		);

		$result = $instance->remove_comments_column( $columns_with_comments );

		$expected = array(
			'cb'    => '<input type="checkbox" />',
			'title' => 'Title',
			'date'  => 'Date',
		);

		$this->assertEquals(
			$expected,
			$result,
			'Failed to assert that comments column is removed from the columns array.'
		);

		$this->assertArrayNotHasKey(
			'comments',
			$result,
			'Failed to assert that comments key does not exist in result.'
		);

		// Test with columns that do not include comments.
		$columns_without_comments = array(
			'cb'    => '<input type="checkbox" />',
			'title' => 'Title',
			'date'  => 'Date',
		);

		$result = $instance->remove_comments_column( $columns_without_comments );

		$this->assertEquals(
			$columns_without_comments,
			$result,
			'Failed to assert that columns without comments remain unchanged.'
		);

		// Test with empty array.
		$empty_columns = array();
		$result        = $instance->remove_comments_column( $empty_columns );

		$this->assertEquals(
			$empty_columns,
			$result,
			'Failed to assert that empty array remains unchanged.'
		);
	}

	/**
	 * Reproduces gatherpress#1591: a post type that declares
	 * `gatherpress-event-date` support but not `gatherpress-rsvp` must not
	 * advertise the RSVPs sortable column.
	 *
	 * @covers ::sortable_columns
	 *
	 * @return void
	 */
	public function test_sortable_columns_omits_rsvps_for_event_date_only_post_type(): void {
		$instance = Admin_List::get_instance();
		$test_pt  = 'production';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		set_current_screen( 'edit-' . $test_pt );

		$result = $instance->sortable_columns( array( 'unit' => 'test' ) );

		set_current_screen( 'front' );
		unregister_post_type( $test_pt );

		$this->assertSame(
			array(
				'unit'     => 'test',
				'datetime' => 'datetime',
			),
			$result,
			'Event-date-only post types should keep datetime sortable but not rsvps.'
		);
	}

	/**
	 * Reproduces gatherpress#1591: the `set_custom_columns` filter must not
	 * inject the RSVPs column header on post types that lack
	 * `gatherpress-rsvp` support.
	 *
	 * @covers ::set_custom_columns
	 *
	 * @return void
	 */
	public function test_set_custom_columns_omits_rsvps_for_event_date_only_post_type(): void {
		$instance = Admin_List::get_instance();
		$test_pt  = 'production';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		set_current_screen( 'edit-' . $test_pt );

		$default_columns = array(
			'cb'    => '<input type="checkbox" />',
			'title' => 'Title',
			'date'  => 'Date',
		);

		$result = $instance->set_custom_columns( $default_columns );

		set_current_screen( 'front' );
		unregister_post_type( $test_pt );

		$this->assertArrayHasKey(
			'datetime',
			$result,
			'Event-date-only post types still get the datetime column.'
		);
		$this->assertArrayNotHasKey(
			'rsvps',
			$result,
			'Event-date-only post types should not get the RSVPs column.'
		);
	}

	/**
	 * Reproduces gatherpress#1591: `remove_comments_column` strips the comments
	 * column to avoid confusion with RSVP comment counts. Post types without
	 * `gatherpress-rsvp` support have no such conflict and must keep their
	 * standard comments column.
	 *
	 * @covers ::remove_comments_column
	 *
	 * @return void
	 */
	public function test_remove_comments_column_keeps_column_for_event_date_only_post_type(): void {
		$instance = Admin_List::get_instance();
		$test_pt  = 'production';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		set_current_screen( 'edit-' . $test_pt );

		$columns_with_comments = array(
			'cb'       => '<input type="checkbox" />',
			'title'    => 'Title',
			'comments' => 'Comments',
			'date'     => 'Date',
		);

		$result = $instance->remove_comments_column( $columns_with_comments );

		set_current_screen( 'front' );
		unregister_post_type( $test_pt );

		$this->assertSame(
			$columns_with_comments,
			$result,
			'Event-date-only post types must retain their standard comments column.'
		);
	}

	/**
	 * Reproduces gatherpress#1591: `handle_rsvp_sorting` must short-circuit
	 * before registering its clauses filter when the queried post
	 * type lacks `gatherpress-rsvp` support, even if a malicious or stale
	 * `?orderby=rsvps` query var is present.
	 *
	 * @covers ::handle_rsvp_sorting
	 *
	 * @return void
	 */
	public function test_handle_rsvp_sorting_skips_event_date_only_post_type(): void {
		global $wp_the_query;

		$instance = Admin_List::get_instance();
		$test_pt  = 'production';

		register_post_type(
			$test_pt,
			array(
				'label'    => 'Productions',
				'public'   => false,
				'supports' => array( 'title', 'gatherpress-event-date' ),
			)
		);

		// Make sure no leftover filter is present from a prior test.
		remove_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) );

		// Real WP_Query (not a mock) so `$query->get( 'post_type' )` returns the
		// string we registered — a createMock() with willReturnMap() silently
		// returns null when the method's optional `$default` arg defaults aren't
		// matched by the map, which lets the sorting handler bypass the new
		// rsvp-support guard for the wrong reason.
		$query = new WP_Query(
			array(
				'post_type' => $test_pt,
				'orderby'   => 'rsvps',
			)
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Required to satisfy is_main_query() inside handle_column_sorting.
		$wp_the_query = $query;

		set_current_screen( 'edit-' . $test_pt );

		$instance->handle_rsvp_sorting( $query );

		set_current_screen( 'front' );
		unregister_post_type( $test_pt );

		$this->assertEmpty(
			$query->get( 'rsvp_sort_order' ),
			'rsvp_sort_order must not be set for event-date-only post types.'
		);
		$this->assertFalse(
			has_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) ),
			'No RSVP sort filter should be added for event-date-only post types.'
		);
	}

	/**
	 * Coverage for disable_months_dropdown method.
	 *
	 * @covers ::disable_months_dropdown
	 *
	 * @return void
	 */
	public function test_disable_months_dropdown(): void {
		$instance = Admin_List::get_instance();

		$this->assertTrue(
			$instance->disable_months_dropdown( false, Event::POST_TYPE ),
			'Core\'s months dropdown should be removed for event post types.'
		);
		$this->assertFalse(
			$instance->disable_months_dropdown( false, 'post' ),
			'Post types without event date support should keep core\'s dropdown.'
		);
		$this->assertTrue(
			$instance->disable_months_dropdown( true, 'post' ),
			'An earlier filter removing the dropdown should be left alone.'
		);
	}

	/**
	 * Coverage for render_date_filters method.
	 *
	 * @covers ::render_date_filters
	 * @covers ::render_months_dropdown
	 * @covers ::get_event_date_months
	 * @covers ::get_post_date_months
	 * @covers ::get_months_status_clause
	 *
	 * @return void
	 */
	public function test_render_date_filters_renders_both_dropdowns(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => '2025-03-04 10:00:00',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		ob_start();
		$instance->render_date_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'name="gatherpress_event_date"',
			$output,
			'Should render a dropdown submitting the event date parameter.'
		);
		$this->assertStringContainsString(
			'All Event dates',
			$output,
			'Event date dropdown should name the date it filters.'
		);
		$this->assertStringContainsString(
			'<option value="202506"',
			$output,
			'Event date dropdown should offer the month the event starts in.'
		);
		$this->assertStringContainsString(
			'June 2025',
			$output,
			'Event date months should be labeled with month name and year.'
		);
		$this->assertStringContainsString(
			'name="m"',
			$output,
			'Should keep rendering core\'s publish date parameter.'
		);
		$this->assertStringContainsString(
			'All post dates',
			$output,
			'Post date dropdown should say which date it filters.'
		);
		$this->assertStringContainsString(
			'<option value="202503"',
			$output,
			'Publish date dropdown should offer the month the event was published in.'
		);
	}

	/**
	 * Coverage for render_date_filters method with an unsupported post type.
	 *
	 * @covers ::render_date_filters
	 *
	 * @return void
	 */
	public function test_render_date_filters_skips_unsupported_post_type(): void {
		$instance = Admin_List::get_instance();

		$this->mock->post( array( 'post_type' => 'post' ) );

		ob_start();
		$instance->render_date_filters( 'post' );
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Post types without event date support should render no date filters.'
		);
	}

	/**
	 * Coverage for render_date_filters method with an event whose date is unset.
	 *
	 * @covers ::render_date_filters
	 * @covers ::render_months_dropdown
	 * @covers ::get_event_date_months
	 *
	 * @return void
	 */
	public function test_render_date_filters_omits_events_without_a_date(): void {
		$instance = Admin_List::get_instance();

		$this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_date'   => '2025-03-04 10:00:00',
			)
		);

		ob_start();
		$instance->render_date_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertStringNotContainsString(
			'name="gatherpress_event_date"',
			$output,
			'An event with no date gives the event date dropdown nothing to offer.'
		);
		$this->assertStringContainsString(
			'name="m"',
			$output,
			'The publish date dropdown should still render on its own.'
		);
	}

	/**
	 * Coverage for render_date_filters method marking the filtered month.
	 *
	 * @covers ::render_date_filters
	 * @covers ::render_months_dropdown
	 *
	 * @return void
	 */
	public function test_render_date_filters_marks_the_selected_month(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		)->get()->ID;

		$event = new Event( $post_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2025-06-15 10:00:00',
				'datetime_end'   => '2025-06-15 14:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->set_url_params( array( 'gatherpress_event_date' => '202506' ) );

		ob_start();
		$instance->render_date_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression(
			'/<option value="202506" ?selected/',
			$output,
			'The month being filtered on should come back selected.'
		);
	}

	/**
	 * Coverage for render_date_filters method carrying the current view.
	 *
	 * @covers ::render_date_filters
	 *
	 * @return void
	 */
	public function test_render_date_filters_carries_the_current_view(): void {
		$instance = Admin_List::get_instance();

		$this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		ob_start();
		$instance->render_date_filters( Event::POST_TYPE );
		$without_view = ob_get_clean();

		$this->assertStringNotContainsString(
			'name="gatherpress_event_query"',
			$without_view,
			'The All view has no view parameter to carry through the filter form.'
		);

		$this->set_url_params( array( 'gatherpress_event_query' => 'upcoming' ) );

		ob_start();
		$instance->render_date_filters( Event::POST_TYPE );
		$with_view = ob_get_clean();

		$this->assertStringContainsString(
			'<input type="hidden" name="gatherpress_event_query" value="upcoming" />',
			$with_view,
			'Filtering by date from the Upcoming view should stay on the Upcoming view.'
		);
	}

	/**
	 * Coverage for render_months_dropdown method with nothing to offer.
	 *
	 * @covers ::render_months_dropdown
	 *
	 * @return void
	 */
	public function test_render_months_dropdown_renders_nothing_without_months(): void {
		$instance  = Admin_List::get_instance();
		$year_zero = new stdClass();

		$year_zero->year  = '0';
		$year_zero->month = '0';

		ob_start();
		Utility::invoke_hidden_method(
			$instance,
			'render_months_dropdown',
			array( 'm', 'filter-by-date', 'Filter by post date', 'All post dates', array() )
		);
		$empty = ob_get_clean();

		ob_start();
		Utility::invoke_hidden_method(
			$instance,
			'render_months_dropdown',
			array( 'm', 'filter-by-date', 'Filter by post date', 'All post dates', array( $year_zero ) )
		);
		$year_zero_only = ob_get_clean();

		$this->assertEmpty( $empty, 'A bucket with no months should render no dropdown.' );
		$this->assertEmpty(
			$year_zero_only,
			'A bucket holding only rows with no year should render no dropdown.'
		);
	}

	/**
	 * Coverage for get_post_date_months method firing core's filters.
	 *
	 * @covers ::get_post_date_months
	 *
	 * @return void
	 */
	public function test_get_post_date_months_fires_core_filters(): void {
		$instance = Admin_List::get_instance();
		$month    = new stdClass();

		$month->year  = '2019';
		$month->month = '11';

		add_filter(
			'pre_months_dropdown_query',
			static function () use ( $month ): array {
				return array( $month );
			}
		);

		$short_circuited = Utility::invoke_hidden_method(
			$instance,
			'get_post_date_months',
			array( Event::POST_TYPE )
		);

		$this->assertSame(
			array( $month ),
			$short_circuited,
			'A pre_months_dropdown_query short circuit should replace the query.'
		);

		add_filter( 'months_dropdown_results', '__return_empty_array' );

		$filtered = Utility::invoke_hidden_method(
			$instance,
			'get_post_date_months',
			array( Event::POST_TYPE )
		);

		$this->assertSame(
			array(),
			$filtered,
			'months_dropdown_results should still get the last word on the months.'
		);
	}

	/**
	 * Coverage for get_months_status_clause method.
	 *
	 * @covers ::get_months_status_clause
	 *
	 * @return void
	 */
	public function test_get_months_status_clause(): void {
		$instance = Admin_List::get_instance();

		$this->assertSame(
			" AND post_status NOT IN ( 'auto-draft', 'trash' )",
			Utility::invoke_hidden_method( $instance, 'get_months_status_clause' ),
			'Views other than Trash should hide trashed posts and auto-drafts.'
		);

		$this->set_url_params( array( 'post_status' => 'trash' ) );

		$trash = Utility::invoke_hidden_method( $instance, 'get_months_status_clause' );

		$this->assertSame(
			" AND post_status = 'trash'",
			$trash,
			'The Trash view should list the months of trashed posts.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filters method.
	 *
	 * @covers ::render_taxonomy_filters
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filters_renders_the_topic_dropdown(): void {
		$instance = Admin_List::get_instance();

		$this->factory->term->create(
			array(
				'taxonomy' => Topic::TAXONOMY,
				'name'     => 'Accessibility',
				'slug'     => 'accessibility',
			)
		);

		ob_start();
		$instance->render_taxonomy_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			"name='gatherpress_topic'",
			$output,
			'Should render a dropdown submitting the topic taxonomy query var.'
		);
		$this->assertStringContainsString(
			'All Topics',
			$output,
			'Should offer the taxonomy\'s own "all" label.'
		);
		$this->assertStringContainsString(
			'Filter by topic',
			$output,
			'Should label the dropdown for screen readers from the taxonomy.'
		);
		$this->assertStringContainsString(
			'value="accessibility"',
			$output,
			'Terms should submit by slug, which is what the query var resolves.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filters method with an unsupported post type.
	 *
	 * @covers ::render_taxonomy_filters
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filters_skips_unsupported_post_type(): void {
		$instance = Admin_List::get_instance();

		$this->factory->term->create(
			array(
				'taxonomy' => Topic::TAXONOMY,
				'name'     => 'Accessibility',
			)
		);

		ob_start();
		$instance->render_taxonomy_filters( 'post' );
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Post types without event date support should render no taxonomy filters.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filter method marking the filtered term.
	 *
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filter_marks_the_selected_term(): void {
		$instance = Admin_List::get_instance();

		$this->factory->term->create(
			array(
				'taxonomy' => Topic::TAXONOMY,
				'name'     => 'Accessibility',
				'slug'     => 'accessibility',
			)
		);

		$this->set_url_params( array( Topic::TAXONOMY => 'accessibility' ) );

		ob_start();
		$instance->render_taxonomy_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression(
			'/<option class="level-0" value="accessibility" ?selected/',
			$output,
			'The topic being filtered on should come back selected.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filter method with no terms to offer.
	 *
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filter_renders_nothing_without_terms(): void {
		$instance = Admin_List::get_instance();

		ob_start();
		$instance->render_taxonomy_filters( Event::POST_TYPE );
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'A taxonomy with no terms should render no dropdown at all.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filter method with an unattached taxonomy.
	 *
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filter_skips_an_unattached_taxonomy(): void {
		$instance = Admin_List::get_instance();
		$test_pt  = 'test_event_tax';

		register_post_type( $test_pt, array( 'supports' => array( 'title' ) ) );
		add_post_type_support( $test_pt, 'gatherpress-event-date' );

		$this->factory->term->create(
			array(
				'taxonomy' => Topic::TAXONOMY,
				'name'     => 'Accessibility',
			)
		);

		ob_start();
		$instance->render_taxonomy_filters( $test_pt );
		$output = ob_get_clean();

		unregister_post_type( $test_pt );

		$this->assertEmpty(
			$output,
			'A post type the taxonomy is not registered for should get no dropdown.'
		);
	}

	/**
	 * Coverage for the topic filter narrowing the admin list.
	 *
	 * @covers ::render_taxonomy_filters
	 *
	 * @return void
	 */
	public function test_topic_filter_narrows_the_admin_list(): void {
		$term_id = $this->factory->term->create(
			array(
				'taxonomy' => Topic::TAXONOMY,
				'name'     => 'Accessibility',
				'slug'     => 'accessibility',
			)
		);

		$tagged = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$other  = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		wp_set_object_terms( $tagged, array( (int) $term_id ), Topic::TAXONOMY );

		// Creating posts clears the current screen, so the admin list context
		// only holds once the fixtures are in place.
		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$query = new WP_Query(
			array(
				'post_type'      => Event::POST_TYPE,
				Topic::TAXONOMY  => 'accessibility',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);

		$this->assertSame(
			array( $tagged ),
			$query->posts,
			'Filtering by a topic should leave only the events carrying it.'
		);
		$this->assertNotContains(
			$other,
			$query->posts,
			'An event without the topic should drop out of the filtered list.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filter method with an unregistered taxonomy.
	 *
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filter_skips_an_unregistered_taxonomy(): void {
		$instance = Admin_List::get_instance();

		ob_start();
		Utility::invoke_hidden_method(
			$instance,
			'render_taxonomy_filter',
			array( Event::POST_TYPE, 'gatherpress_not_a_taxonomy' )
		);
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'A taxonomy that is not registered should render no dropdown.'
		);
	}

	/**
	 * Coverage for render_taxonomy_filter method labeling a flat taxonomy.
	 *
	 * @covers ::render_taxonomy_filter
	 *
	 * @return void
	 */
	public function test_render_taxonomy_filter_falls_back_to_the_taxonomy_name(): void {
		$instance = Admin_List::get_instance();
		$taxonomy = 'test_event_tag';

		// Non-hierarchical taxonomies get no `filter_by_item` label by default,
		// which is the arm the fallback exists for.
		register_taxonomy(
			$taxonomy,
			Event::POST_TYPE,
			array(
				'labels'       => array(
					'name'      => 'Test Tags',
					'all_items' => 'All Test Tags',
				),
				'hierarchical' => false,
				'public'       => true,
				'query_var'    => true,
			)
		);

		$this->factory->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => 'Flat Term',
			)
		);

		ob_start();
		Utility::invoke_hidden_method(
			$instance,
			'render_taxonomy_filter',
			array( Event::POST_TYPE, $taxonomy )
		);
		$output = ob_get_clean();

		unregister_taxonomy( $taxonomy );

		$this->assertStringContainsString(
			'<label class="screen-reader-text" for="test_event_tag">Test Tags</label>',
			$output,
			'A taxonomy with no filter label should fall back to its plural name.'
		);
		$this->assertStringContainsString(
			'All Test Tags',
			$output,
			'The taxonomy\'s own "all" label should still be used.'
		);
	}

	/**
	 * With the occurrence index built, a running series counts as both upcoming and past.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_counts
	 *
	 * @return void
	 */
	public function test_get_event_counts_reads_the_index(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_type = 'gp_count_test';

		register_post_type( $post_type, array( 'supports' => array( Event::SUPPORT ) ) );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
			)
		);
		$start   = new \DateTimeImmutable( 'today -10 days', new \DateTimeZone( 'UTC' ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '12:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertSame(
			array(
				'upcoming' => 1,
				'past'     => 1,
			),
			Admin_List::get_instance()->get_event_counts( $post_type ),
			'Counted once in each view.'
		);

		unregister_post_type( $post_type );
	}

	/**
	 * A published weekly series that started two weeks ago, with the occurrence index ready.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function running_series(): int {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
			)
		);
		$start   = new \DateTimeImmutable( 'today -14 days', new \DateTimeZone( 'America/New_York' ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Once the occurrence index is built, the month filter offers every month a series has an occurrence in.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_date_months
	 *
	 * @return void
	 */
	public function test_event_date_months_include_later_occurrences_of_a_series(): void {
		$this->running_series();

		$later  = new \DateTimeImmutable( 'first day of +2 months', new \DateTimeZone( 'America/New_York' ) );
		$months = array_map(
			static fn( stdClass $row ): string => sprintf( '%04d%02d', $row->year, $row->month ),
			Utility::invoke_hidden_method(
				Admin_List::get_instance(),
				'get_event_date_months',
				array( Event::POST_TYPE )
			)
		);

		$this->assertContains( $later->format( 'Ym' ), $months );
	}

	/**
	 * A published event repeating every Monday at 19:00 UTC from January 5, 2099, with RSVPs kept per occurrence.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function rsvp_series(): int {
		Occurrence_Link::get_instance()->maybe_install();

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * An RSVP to an event, for an occurrence if given.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id  The event post ID.
	 * @param int         $approved 1 for approved, 0 for pending.
	 * @param string|null $date     The occurrence's recurrence ID, or null for the first occurrence.
	 *
	 * @return int The comment ID.
	 */
	protected function dated_rsvp( int $post_id, int $approved, ?string $date = null ): int {
		$comment_id = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => $approved,
			)
		);

		if ( null !== $date ) {
			Occurrence_Link::get_instance()->link( $comment_id, $post_id, $date );
		}

		return $comment_id;
	}

	/**
	 * The RSVPs column of a repeating event counts the occurrence its row shows, and links to that occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::custom_columns
	 * @covers ::shown_rsvp_occurrence
	 *
	 * @return void
	 */
	public function test_custom_columns_rsvps_counts_the_shown_occurrence(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->rsvp_series();
		$second   = '20990112T190000';

		$this->dated_rsvp( $post_id, 1 );
		$this->dated_rsvp( $post_id, 1, $second );
		$this->dated_rsvp( $post_id, 1, $second );
		$this->dated_rsvp( $post_id, 0, $second );

		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $second );

		$this->assertNotNull( $occurrence );

		try {
			Current_Occurrence::get_instance()->set( $post_id, Current_Occurrence::from_occurrence( $occurrence ) );

			ob_start();
			$instance->custom_columns( 'rsvps', $post_id );
			$shown = ob_get_clean();
		} finally {
			Current_Occurrence::get_instance()->clear( $post_id );
		}

		ob_start();
		$instance->custom_columns( 'rsvps', $post_id );
		$first = ob_get_clean();

		$this->assertStringContainsString(
			'<span class="gatherpress-rsvp-icon">2</span>',
			$shown,
			'The shown occurrence.'
		);
		$this->assertStringContainsString( 'gatherpress-rsvp-pending" title="Unapproved RSVPs">1<', $shown );
		$this->assertSame( 2, substr_count( $shown, 'recurrence_id=' . $second ), 'Both links name the date.' );
		$this->assertStringContainsString(
			'<span class="gatherpress-rsvp-icon">1</span>',
			$first,
			'The first occurrence.'
		);
		$this->assertStringNotContainsString( 'gatherpress-rsvp-pending', $first );
		$this->assertStringContainsString( 'recurrence_id=20990105T190000', $first );
	}

	/**
	 * The RSVPs column of every event a list shows comes from one query, however many events it lists.
	 *
	 * @since TBD
	 *
	 * @covers ::custom_columns
	 * @covers ::count_rsvps
	 * @covers ::load_rsvp_counts
	 *
	 * @return void
	 */
	public function test_custom_columns_rsvps_counts_the_page_in_one_query(): void {
		global $wpdb, $wp_query;

		$instance = Admin_List::get_instance();
		$post_ids = $this->factory()->post->create_many( 4, array( 'post_type' => Event::POST_TYPE ) );
		$series   = $this->rsvp_series();

		foreach ( $post_ids as $at => $post_id ) {
			for ( $made = 0; $made < $at; $made++ ) {
				$this->dated_rsvp( $post_id, 1 );
			}
		}

		$this->dated_rsvp( $series, 1 );
		$this->dated_rsvp( $series, 1, '20990105T190000' );
		$this->dated_rsvp( $series, 1, '20990112T190000' );

		$post_ids[] = $series;

		// The list's own query, which WordPress restores after each test.
		$wp_query = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			array(
				'post_type' => Event::POST_TYPE,
				'post__in'  => $post_ids,
				'orderby'   => 'post__in',
			)
		);

		$counts = array();
		$before = $wpdb->num_queries;

		foreach ( $post_ids as $post_id ) {
			ob_start();
			$instance->custom_columns( 'rsvps', $post_id );
			preg_match( '/gatherpress-rsvp-icon">(\d+)</', (string) ob_get_clean(), $match );

			$counts[] = (int) ( $match[1] ?? 0 );
		}

		$this->assertSame( 1, $wpdb->num_queries - $before, 'One query for the whole page.' );
		$this->assertSame( array( 0, 1, 2, 3, 2 ), $counts, 'The series counts its first occurrence, linked or not.' );

		$this->dated_rsvp( $post_ids[0], 0 );

		$this->assertSame(
			array(
				'approved' => 0,
				'pending'  => 1,
			),
			Utility::invoke_hidden_method( $instance, 'count_rsvps', array( $post_ids[0], null ) ),
			'An RSVP made since is counted.'
		);
	}

	/**
	 * RSVP counts are for one occurrence when given, and every RSVP otherwise.
	 *
	 * @since TBD
	 *
	 * @covers ::count_rsvps
	 * @covers ::load_rsvp_counts
	 *
	 * @return void
	 */
	public function test_count_rsvps(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->rsvp_series();
		$count    = static fn( ?string $recurrence_id ): array => array_values(
			Utility::invoke_hidden_method( $instance, 'count_rsvps', array( $post_id, $recurrence_id ) )
		);

		$this->dated_rsvp( $post_id, 1 );
		$this->dated_rsvp( $post_id, 0, '20990112T190000' );

		$this->assertSame( array( 1, 0 ), $count( '20990105T190000' ), 'The first, with RSVPs without a row.' );
		$this->assertSame( array( 0, 1 ), $count( '20990112T190000' ), 'A later one.' );
		$this->assertSame( array( 0, 0 ), $count( '20990119T190000' ), 'One without RSVPs.' );
		$this->assertSame( array( 1, 1 ), $count( null ), 'Not kept per occurrence.' );
		$this->assertSame( array( 1, 1 ), $count( '' ), 'Without a saved date.' );
		$this->assertEqualsCanonicalizing(
			array( '', '20990112T190000' ),
			array_keys( Utility::invoke_hidden_method( $instance, 'load_rsvp_counts', array( $post_id ) ) ),
			'An event outside the main query is read on its own.'
		);

		// An all-day occurrence's ID is only digits, which PHP makes an integer key.
		$this->dated_rsvp( $post_id, 1, '20990126' );
		$this->assertSame( array( 1, 0 ), $count( '20990126' ), 'All day.' );
	}

	/**
	 * A hierarchical post type's list holds every event as an ID and parent, so its counts are read in batches.
	 *
	 * @since TBD
	 *
	 * @covers ::load_rsvp_counts
	 *
	 * @return void
	 */
	public function test_load_rsvp_counts_in_batches(): void {
		global $wp_query;

		$instance = Admin_List::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$size     = Admin_List::RSVP_COUNT_BATCH_SIZE;
		$ids      = range( $post_id + 1, $post_id + 2 * $size );
		$ids[]    = $post_id;

		$this->dated_rsvp( $post_id, 1 );

		// The shape `fields => id=>parent` gives, which WordPress restores after each test.
		$wp_query->posts = array_map(
			static fn( int $id ): stdClass => (object) array(
				'ID'          => $id,
				'post_parent' => 0,
			),
			$ids
		);

		Utility::invoke_hidden_method( $instance, 'load_rsvp_counts', array( $ids[ $size ] ) );

		$this->assertSame(
			array_slice( $ids, $size, $size ),
			array_keys( Utility::get_hidden_property( $instance, 'rsvp_counts' ) ),
			'Only the batch the event is in.'
		);
		$this->assertSame(
			array( 1 ),
			array_column(
				Utility::invoke_hidden_method( $instance, 'load_rsvp_counts', array( $post_id ) ),
				'approved'
			),
			'The last batch.'
		);
	}

	/**
	 * An event whose RSVPs aren't kept per occurrence shows all of them, with no occurrence in its links.
	 *
	 * @since TBD
	 *
	 * @covers ::shown_rsvp_occurrence
	 *
	 * @return void
	 */
	public function test_shown_rsvp_occurrence_without_occurrences(): void {
		$instance = Admin_List::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertNull( Utility::invoke_hidden_method( $instance, 'shown_rsvp_occurrence', array( $post_id ) ) );
		$this->assertSame(
			'20990105T190000',
			Utility::invoke_hidden_method( $instance, 'shown_rsvp_occurrence', array( $this->rsvp_series() ) ),
			'A series without an occurrence shown: its first.'
		);
	}

	/**
	 * Sorting an upcoming list by RSVPs counts each series' next occurrence only.
	 *
	 * @since TBD
	 *
	 * @covers ::sort_by_rsvps
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_counts_the_shown_occurrence(): void {
		$busy  = $this->rsvp_series();
		$quiet = $this->rsvp_series();

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		Occurrence_Index::get_instance()->rebuild( $busy );
		Occurrence_Index::get_instance()->rebuild( $quiet );

		// The busy series has more RSVPs in all, but all for a later occurrence; its next occurrence has none.
		$this->dated_rsvp( $busy, 1, '20990112T190000' );
		$this->dated_rsvp( $busy, 1, '20990112T190000' );
		$this->dated_rsvp( $quiet, 1 );

		// Its next occurrence had two that a schedule change canceled, before the occurrence came back.
		$this->dated_rsvp( $busy, 1, '20990105T190000' );
		$this->dated_rsvp( $busy, 1, '20990105T190000' );

		$records = Rsvp_Query::get_instance()->get_rsvps(
			array(
				'post_id'                  => $busy,
				Occurrence_Link::QUERY_VAR => '20990105T190000',
			)
		);

		$this->assertCount( 2, $records );

		foreach ( $records as $record ) {
			$this->set_comment_status( (int) $record->comment_ID, Schedule_Change::CANCELED );
		}

		$this->assertSame( array( $quiet, $busy ), $this->sorted( array( $busy, $quiet ) ) );
	}

	/**
	 * The events of the admin list sorted by RSVPs, in order.
	 *
	 * @since TBD
	 *
	 * @param int[]                $post_ids The events to list.
	 * @param array<string, mixed> $args     Optional. Query args. Defaults to the Upcoming view, most RSVPs first.
	 *
	 * @return int[] The post IDs.
	 */
	protected function sorted(
		array $post_ids,
		array $args = array( Query::EVENT_QUERY_PARAM => 'upcoming' )
	): array {
		global $wp_the_query, $wp_query;

		$this->mock->user( true, 'admin' );
		set_current_screen( 'edit-gatherpress_event' );

		$query = new WP_Query();

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- The sort applies to the main query.
		$wp_the_query = $query;
		$wp_query     = $query;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		add_action( 'pre_get_posts', array( Admin_List::get_instance(), 'handle_rsvp_sorting' ) );

		$query->query(
			$args + array(
				'post_type' => Event::POST_TYPE,
				'post__in'  => $post_ids,
				'orderby'   => 'rsvps',
				'order'     => 'DESC',
			)
		);

		set_current_screen( 'front' );

		return array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * Events that don't repeat, each with a number of approved RSVPs.
	 *
	 * @since TBD
	 *
	 * @param int[] $counts How many RSVPs each gets.
	 *
	 * @return int[] The post IDs.
	 */
	protected function events_with_rsvps( array $counts ): array {
		return array_map(
			function ( int $count ): int {
				$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

				for ( $made = 0; $made < $count; $made++ ) {
					$this->dated_rsvp( $post_id, 1 );
				}

				return $post_id;
			},
			$counts
		);
	}

	/**
	 * The sort reads the stored counts, follows later RSVPs, and gives the same order while they can't be stored.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_column_sorting
	 * @covers ::sort_by_rsvps
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_reads_the_stored_counts(): void {
		global $wpdb;

		list( $one, $none, $two, $also_none ) = $this->events_with_rsvps( array( 1, 0, 2, 0 ) );

		$listed = array( $one, $none, $two, $also_none );

		$this->dated_rsvp( $none, 0 );
		$this->assertSame( array( $two, $one, $also_none, $none ), $this->sorted( $listed, array() ) );
		$this->assertStringContainsString( '`' . Rsvp_Counts::table() . '`', $GLOBALS['wp_query']->request );
		$this->assertStringNotContainsString( $wpdb->comments, $GLOBALS['wp_query']->request, 'Reads no RSVPs.' );
		$this->assertSame(
			array( $none, $also_none, $one, $two ),
			$this->sorted( $listed, array( 'order' => 'ASC' ) ),
			'Fewest first. The pending RSVP does not count, and events with the same count are in ID order.'
		);

		$this->dated_rsvp( $one, 1 );
		$this->dated_rsvp( $one, 1 );
		$this->assertSame( array( $one, $two, $also_none, $none ), $this->sorted( $listed, array() ) );

		// Without the table, the order comes from the RSVPs themselves.
		$fail = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . Rsvp_Counts::table() )
			? 'SELECT * FROM gatherpress_missing_table'
			: $query;

		Rsvp_Counts::get_instance()->invalidate();
		wp_cache_set_posts_last_changed();
		add_filter( 'query', $fail );

		$suppressed = $wpdb->suppress_errors( true );
		$order      = $this->sorted( $listed, array() );

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );

		$this->assertSame( array( $one, $two, $also_none, $none ), $order );
		$this->assertStringContainsString( $wpdb->comments, $GLOBALS['wp_query']->request );
	}

	/**
	 * A filter that matches several of an event's topics doesn't count its RSVPs more than once.
	 *
	 * @since TBD
	 *
	 * @covers ::sort_by_rsvps
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_counts_once_with_several_terms(): void {
		list( $two, $three ) = $this->events_with_rsvps( array( 2, 3 ) );

		$topics = $this->factory()->term->create_many( 2, array( 'taxonomy' => Topic::TAXONOMY ) );

		wp_set_object_terms( $two, $topics, Topic::TAXONOMY );
		wp_set_object_terms( $three, $topics[0], Topic::TAXONOMY );

		$this->assertSame(
			array( $three, $two ),
			$this->sorted(
				array( $two, $three ),
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- As the topic filter does.
					'tax_query' => array(
						array(
							'taxonomy' => Topic::TAXONOMY,
							'terms'    => $topics,
						),
					),
				)
			)
		);
	}

	/**
	 * RSVPs without a recorded occurrence count for the first occurrence, also once it was moved to another time.
	 *
	 * @since TBD
	 *
	 * @covers ::sort_by_rsvps
	 * @covers ::shown_rsvps_condition
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_counts_unlinked_rsvps_for_a_moved_first_occurrence(): void {
		global $wpdb;

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$moved = $this->rsvp_series();
		$other = $this->rsvp_series();

		Occurrence_Index::get_instance()->rebuild( $moved );
		Occurrence_Index::get_instance()->rebuild( $other );

		$this->dated_rsvp( $moved, 1 );
		$this->dated_rsvp( $moved, 1 );
		$this->dated_rsvp( $other, 1 );

		// As the index stores a moved occurrence: at its new time, with its ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row of a plugin-owned table.
		$updated = $wpdb->update(
			Occurrence_Index::table(),
			array(
				'datetime_start'     => '2099-01-05 20:00:00',
				'datetime_start_gmt' => '2099-01-05 20:00:00',
				'datetime_end'       => '2099-01-05 21:00:00',
				'datetime_end_gmt'   => '2099-01-05 21:00:00',
			),
			array(
				'post_id'       => $moved,
				'recurrence_id' => '20990105T190000',
			)
		);

		$this->assertSame( 1, $updated );
		$this->assertSame( array( $moved, $other ), $this->sorted( array( $moved, $other ) ) );
	}

	/**
	 * RSVPs without a recorded occurrence count for the first day of an all-day series, whose ID has no time.
	 *
	 * @since TBD
	 *
	 * @covers ::shown_rsvps_condition
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_counts_unlinked_rsvps_of_an_all_day_series(): void {
		global $wpdb;

		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$all_day = $this->rsvp_series();
		$other   = $this->rsvp_series();

		Occurrence_Index::get_instance()->rebuild( $all_day );
		Occurrence_Index::get_instance()->rebuild( $other );

		$this->dated_rsvp( $all_day, 1 );
		$this->dated_rsvp( $all_day, 1 );
		$this->dated_rsvp( $other, 1 );

		// As the index stores an all-day occurrence.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One row of a plugin-owned table.
		$updated = $wpdb->update(
			Occurrence_Index::table(),
			array( 'recurrence_id' => '20990105' ),
			array(
				'post_id'       => $all_day,
				'recurrence_id' => '20990105T190000',
			)
		);

		$this->assertSame( 1, $updated );
		$this->assertSame( array( $all_day, $other ), $this->sorted( array( $all_day, $other ) ) );
	}

	/**
	 * An event that doesn't repeat counts every RSVP, whatever occurrence is still recorded for it.
	 *
	 * @since TBD
	 *
	 * @covers ::shown_rsvps_condition
	 *
	 * @return void
	 */
	public function test_rsvp_sorting_counts_every_rsvp_of_an_event_that_does_not_repeat(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		Occurrence_Link::get_instance()->maybe_install();

		list( $undated, $dated, $one ) = $this->events_with_rsvps( array( 0, 0, 1 ) );

		foreach ( array( $dated, $one ) as $post_id ) {
			( new Event( $post_id ) )->save_datetimes(
				array(
					'datetime_start' => '2099-01-05 19:00:00',
					'datetime_end'   => '2099-01-05 20:00:00',
					'timezone'       => 'UTC',
				)
			);
		}

		for ( $made = 0; $made < 3; $made++ ) {
			$this->dated_rsvp( $dated, 1, '20980106T190000' );
		}

		$this->dated_rsvp( $undated, 1, '20980106T190000' );
		$this->dated_rsvp( $undated, 1, '20980106T190000' );

		$this->assertSame( array( $dated, $undated, $one ), $this->sorted( array( $undated, $dated, $one ), array() ) );
	}

	/**
	 * Only the list's own query is sorted, and RSVPs aren't told apart without occurrences recorded for them.
	 *
	 * @since TBD
	 *
	 * @covers ::sort_by_rsvps
	 * @covers ::shown_rsvps_condition
	 *
	 * @return void
	 */
	public function test_sort_by_rsvps_leaves_other_queries(): void {
		$instance = Admin_List::get_instance();
		$clauses  = array(
			'join'    => ' JOIN x AS `' . Occurrence_Index::SHOWN_ALIAS . '`',
			'orderby' => 'post_date DESC',
		);

		add_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ), 10, 2 );

		$this->assertSame( $clauses, $instance->sort_by_rsvps( $clauses, new WP_Query() ) );
		$this->assertSame(
			10,
			has_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) ),
			'Still waits for the list.'
		);

		remove_filter( 'posts_clauses', array( $instance, 'sort_by_rsvps' ) );

		Occurrence_Link::get_instance()->maybe_install();

		$condition = Utility::invoke_hidden_method( $instance, 'shown_rsvps_condition', array( $clauses['join'] ) );

		$this->assertStringContainsString( 'rsvp_sort_counts.recurrence_id = `', $condition );
		$this->assertSame(
			'',
			Utility::invoke_hidden_method( $instance, 'shown_rsvps_condition', array( '' ) ),
			'No occurrence joined.'
		);

		delete_option( Occurrence_Link::SCHEMA_OPTION );

		$this->assertSame(
			'',
			Utility::invoke_hidden_method( $instance, 'shown_rsvps_condition', array( $clauses['join'] ) ),
			'No RSVP occurrences recorded.'
		);
	}
}
