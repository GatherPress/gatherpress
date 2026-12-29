<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Scheduler.
 *
 * @package GatherPress\Core\Event
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Event;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Setup as Core_Setup;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Event\Occurrence\Move_Fixture;
use PMC\Unit_Test\Utility;
use WP_Post;

/**
 * Class Test_Scheduler.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Scheduler
 */
class Test_Scheduler extends Base {

	use Move_Fixture;

	/**
	 * Tear down after each test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_unschedule_hook( Scheduler::CRON_ACTION );
		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		wp_clear_scheduled_hook( Scheduler::SWEEP_ACTION );
		remove_all_filters( 'gatherpress_event_end_cache_keys' );
		remove_all_filters( 'gatherpress_event_upcoming_tracking_enabled' );
		remove_all_filters( 'gatherpress_event_upcoming_tracking_enabled_' . Event::POST_TYPE );
		delete_option( Scheduler::OPTION_NAME );
		Utility::set_and_get_hidden_property( Scheduler::get_instance(), 'pending', array() );

		parent::tear_down();
	}

	/**
	 * Helper to create a test event post.
	 *
	 * @param array $args Optional post arguments.
	 * @return int Created post ID.
	 */
	protected function create_test_event( array $args = array() ): int {
		$defaults = array(
			'post_type'   => Event::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => 'Test Event',
		);

		return $this->factory()->post->create( array_merge( $defaults, $args ) );
	}

	/**
	 * Test setup_hooks registers expected action hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Scheduler::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'transition_post_status',
				'priority' => 10,
				'callback' => array( $instance, 'handle_transition_post_status' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'added_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_datetime_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'updated_postmeta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_datetime_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'before_delete_post',
				'priority' => 10,
				'callback' => array( $instance, 'handle_before_delete_post' ),
			),
			array(
				'type'     => 'action',
				'name'     => Scheduler::START_CRON_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'handle_start_run' ),
			),
			array(
				'type'     => 'action',
				'name'     => Scheduler::CRON_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'handle_end_run' ),
			),
			array(
				'type'     => 'action',
				'name'     => Scheduler::ENDED_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'invalidate_caches' ),
			),
			array(
				'type'     => 'action',
				'name'     => Scheduler::ENDED_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'handle_ended' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'added_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'updated_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'handle_rule_meta_change' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'shutdown',
				'priority' => 10,
				'callback' => array( $instance, 'sync_pending' ),
			),
			array(
				'type'     => 'action',
				'name'     => Scheduler::SWEEP_ACTION,
				'priority' => 10,
				'callback' => array( $instance, 'sweep_ended_events' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 11,
				'callback' => array( $instance, 'schedule_sweep' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Test schedule_sweep schedules the daily check once, only while tracking is enabled.
	 *
	 * @covers ::schedule_sweep
	 *
	 * @return void
	 */
	public function test_schedule_sweep(): void {
		$instance = Scheduler::get_instance();
		wp_clear_scheduled_hook( Scheduler::SWEEP_ACTION );

		$instance->schedule_sweep();
		$this->assertFalse( wp_next_scheduled( Scheduler::SWEEP_ACTION ), 'Not scheduled while off.' );

		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );

		$instance->schedule_sweep();
		$timestamp = wp_next_scheduled( Scheduler::SWEEP_ACTION );
		$this->assertNotEmpty( $timestamp );

		$instance->schedule_sweep();
		$this->assertSame( $timestamp, wp_next_scheduled( Scheduler::SWEEP_ACTION ), 'The schedule is kept.' );

		wp_clear_scheduled_hook( Scheduler::SWEEP_ACTION );
	}

	/**
	 * Test handle_transition_post_status ignores unsupported post types and non-publish transitions.
	 *
	 * @covers ::handle_transition_post_status
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_transition_post_status_ignores_unsupported_and_non_publish(): void {
		$instance = Scheduler::get_instance();

		// Unsupported post type.
		$post_id = $this->factory()->post->create( array( 'post_type' => 'post' ) );
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$instance->handle_transition_post_status( 'publish', 'draft', $post );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		// Event post transitioning between draft and pending (neither is publish).
		$event_id = $this->create_test_event( array( 'post_status' => 'draft' ) );
		$event    = get_post( $event_id );
		$this->assertInstanceOf( WP_Post::class, $event );

		$instance->handle_transition_post_status( 'pending', 'draft', $event );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $event_id ) ) );
	}

	/**
	 * Test handle_transition_post_status schedules future events when published.
	 *
	 * @covers ::handle_transition_post_status
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_transition_post_status_publishes_future_event(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event( array( 'post_status' => 'draft' ) );

		// Set future end date.
		$future_end = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		update_post_meta( $post_id, Scheduler::POST_META_KEY, $future_end );

		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$instance->handle_transition_post_status( 'publish', 'draft', $post );

		$this->assertSame(
			strtotime( $future_end ) + 1,
			wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ),
			'The cron runs one second after the end, once the event counts as past.'
		);
	}

	/**
	 * Test handle_transition_post_status does not schedule past events when published.
	 *
	 * @covers ::handle_transition_post_status
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_transition_post_status_does_not_schedule_past_event(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event( array( 'post_status' => 'draft' ) );

		// Set past end date.
		$past_end = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		update_post_meta( $post_id, Scheduler::POST_META_KEY, $past_end );

		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$instance->handle_transition_post_status( 'publish', 'draft', $post );

		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );
	}

	/**
	 * Test handle_transition_post_status clears schedule when unpublishing an event.
	 *
	 * @covers ::handle_transition_post_status
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_transition_post_status_unpublishes_event(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event( array( 'post_status' => 'publish' ) );

		$future_end = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		update_post_meta( $post_id, Scheduler::POST_META_KEY, $future_end );

		$instance->add_scheduled_cron( $post_id );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$instance->handle_transition_post_status( 'draft', 'publish', $post );

		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );
	}

	/**
	 * Test handle_datetime_meta_change schedules future event and unschedules past event.
	 *
	 * @covers ::handle_datetime_meta_change
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_datetime_meta_change(): void {
		$instance = Scheduler::get_instance();

		// Ignores other meta keys.
		$instance->handle_datetime_meta_change( 1, 1, 'some_other_key' );

		// Ignores non-existing or unsupported posts.
		$post_id = $this->factory()->post->create( array( 'post_type' => 'post' ) );
		$instance->handle_datetime_meta_change( 1, $post_id, Scheduler::POST_META_KEY );

		// Ignores non-published events.
		$draft_id = $this->create_test_event( array( 'post_status' => 'draft' ) );
		$instance->handle_datetime_meta_change( 1, $draft_id, Scheduler::POST_META_KEY );

		// Published event with future end date schedules cron.
		$event_id   = $this->create_test_event( array( 'post_status' => 'publish' ) );
		$future_end = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		update_post_meta( $event_id, Scheduler::POST_META_KEY, $future_end );

		$instance->handle_datetime_meta_change( 1, $event_id, Scheduler::POST_META_KEY );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::CRON_ACTION, array( $event_id ) ) );

		// Published event updated with past end date clears schedule.
		$past_end = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		update_post_meta( $event_id, Scheduler::POST_META_KEY, $past_end );

		$instance->handle_datetime_meta_change( 1, $event_id, Scheduler::POST_META_KEY );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $event_id ) ) );
	}

	/**
	 * Test handle_before_delete_post clears scheduled cron and tracking.
	 *
	 * @covers ::handle_before_delete_post
	 * @covers ::is_event
	 *
	 * @return void
	 */
	public function test_handle_before_delete_post(): void {
		$instance = Scheduler::get_instance();

		// Unsupported post type is ignored.
		$post_id = $this->factory()->post->create( array( 'post_type' => 'post' ) );
		$instance->handle_before_delete_post( $post_id );

		// Supported event clears cron.
		$event_id   = $this->create_test_event();
		$future_end = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		update_post_meta( $event_id, Scheduler::POST_META_KEY, $future_end );

		$instance->add_scheduled_cron( $event_id );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::CRON_ACTION, array( $event_id ) ) );

		$instance->handle_before_delete_post( $event_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $event_id ) ) );
	}

	/**
	 * Test add_scheduled_cron validation for invalid or past timestamps.
	 *
	 * @covers ::add_scheduled_cron
	 *
	 * @return void
	 */
	public function test_add_scheduled_cron_validation(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		// Empty end date.
		delete_post_meta( $post_id, Scheduler::POST_META_KEY );
		$instance->add_scheduled_cron( $post_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		// Invalid date string.
		update_post_meta( $post_id, Scheduler::POST_META_KEY, 'not-a-valid-date' );
		$instance->add_scheduled_cron( $post_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		// Past date timestamp.
		update_post_meta( $post_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() - 100 ) );
		$instance->add_scheduled_cron( $post_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		// Future date timestamp schedules cron.
		$future_end = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
		update_post_meta( $post_id, Scheduler::POST_META_KEY, $future_end );
		$instance->add_scheduled_cron( $post_id );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );
	}

	/**
	 * Test clear_scheduled_cron handles scheduled and non-scheduled states.
	 *
	 * @covers ::clear_scheduled_cron
	 *
	 * @return void
	 */
	public function test_clear_scheduled_cron(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		// No scheduled event - no error.
		$instance->clear_scheduled_cron( $post_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		// Scheduled event unscheduled.
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, Scheduler::CRON_ACTION, array( $post_id ) );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );

		$instance->clear_scheduled_cron( $post_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::CRON_ACTION, array( $post_id ) ) );
	}

	/**
	 * Test handle_end_run verifies event is past before firing action.
	 *
	 * @covers ::handle_end_run
	 *
	 * @return void
	 */
	public function test_handle_end_run(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		$fired = false;
		add_action(
			Scheduler::ENDED_ACTION,
			static function ( int $event_id ) use ( &$fired, $post_id ): void {
				if ( $event_id === $post_id ) {
					$fired = true;
				}
			}
		);

		// Event with future end date does not fire action.
		update_post_meta( $post_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$instance->handle_end_run( $post_id );
		$this->assertFalse( $fired );

		// Event with past end date fires action.
		update_post_meta( $post_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$instance->handle_end_run( $post_id );
		$this->assertTrue( $fired );
	}

	/**
	 * Test invalidate_caches deletes cache keys and core post cache.
	 *
	 * @covers ::invalidate_caches
	 *
	 * @return void
	 */
	public function test_invalidate_caches(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		wp_cache_set( "gatherpress_event_{$post_id}", 'cached_data', 'gatherpress' );
		wp_cache_set( 'gatherpress_upcoming_events', array( $post_id ), 'gatherpress' );

		$this->assertSame( 'cached_data', wp_cache_get( "gatherpress_event_{$post_id}", 'gatherpress' ) );

		$instance->invalidate_caches( $post_id );

		$this->assertFalse( wp_cache_get( "gatherpress_event_{$post_id}", 'gatherpress' ) );
		$this->assertFalse( wp_cache_get( 'gatherpress_upcoming_events', 'gatherpress' ) );
	}

	/**
	 * Test invalidate_caches filter handling with custom and invalid keys.
	 *
	 * @covers ::invalidate_caches
	 *
	 * @return void
	 */
	public function test_invalidate_caches_filter_handling(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		// Custom valid and invalid keys.
		wp_cache_set( 'my_custom_cache_key', 'custom_value', 'gatherpress' );

		add_filter(
			'gatherpress_event_end_cache_keys',
			static function (): array {
				return array( 'my_custom_cache_key', '', 123, null );
			}
		);

		$instance->invalidate_caches( $post_id );
		$this->assertFalse( wp_cache_get( 'my_custom_cache_key', 'gatherpress' ) );

		remove_all_filters( 'gatherpress_event_end_cache_keys' );

		// Non-array return falls back to default keys.
		add_filter(
			'gatherpress_event_end_cache_keys',
			static function () {
				return 'invalid_non_array';
			}
		);

		wp_cache_set( "gatherpress_event_{$post_id}", 'cached_fallback', 'gatherpress' );
		$instance->invalidate_caches( $post_id );
		$this->assertFalse( wp_cache_get( "gatherpress_event_{$post_id}", 'gatherpress' ) );
	}

	/**
	 * Test is_tracker_enabled filter options.
	 *
	 * @covers ::is_tracker_enabled
	 * @covers ::any_post_type_enabled
	 *
	 * @return void
	 */
	public function test_is_tracker_enabled_filters(): void {
		$instance = Scheduler::get_instance();

		$this->assertFalse( $instance->is_tracker_enabled( Event::POST_TYPE ) );
		$this->assertFalse( $instance->any_post_type_enabled() );

		// Every post type.
		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );
		$this->assertTrue( $instance->is_tracker_enabled( Event::POST_TYPE ) );
		$this->assertTrue( $instance->any_post_type_enabled() );
		remove_all_filters( 'gatherpress_event_upcoming_tracking_enabled' );

		// One post type, which receives its slug.
		$received = '';
		add_filter(
			'gatherpress_event_upcoming_tracking_enabled_' . Event::POST_TYPE,
			static function ( bool $enabled, string $type ) use ( &$received ): bool {
				$received = $type;

				return true;
			},
			10,
			2
		);
		$this->assertTrue( $instance->is_tracker_enabled( Event::POST_TYPE ) );
		$this->assertSame( Event::POST_TYPE, $received );
		$this->assertFalse( $instance->is_tracker_enabled( 'post' ) );
		remove_all_filters( 'gatherpress_event_upcoming_tracking_enabled_' . Event::POST_TYPE );
	}

	/**
	 * Test add_to_tracking and remove_from_tracking operations.
	 *
	 * @covers ::add_to_tracking
	 * @covers ::remove_from_tracking
	 * @covers ::tracked_post_type
	 * @covers ::set_tracked_ids
	 * @covers ::get_tracked_ids
	 *
	 * @return void
	 */
	public function test_tracking_add_and_remove(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();

		// When tracker disabled, nothing is tracked.
		$instance->add_to_tracking( $post_id );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		$instance->remove_from_tracking( $post_id );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Enable tracker.
		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );

		// Non-existent post ID returns early.
		$instance->add_to_tracking( 9999999 );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		$instance->remove_from_tracking( 9999999 );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Add post to tracking.
		$instance->add_to_tracking( $post_id );
		$this->assertSame( array( $post_id ), $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Adding again does not duplicate ID.
		$instance->add_to_tracking( $post_id );
		$this->assertSame( array( $post_id ), $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Remove from tracking.
		$instance->remove_from_tracking( $post_id );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );
	}

	/**
	 * Test get_tracked_ids sanitizes non-array and invalid entries.
	 *
	 * @covers ::get_tracked_ids
	 * @covers ::get_tracking
	 *
	 * @return void
	 */
	public function test_get_tracked_ids_sanitizes_option_data(): void {
		$instance = Scheduler::get_instance();

		// Non-array option returns empty array.
		update_option( Scheduler::OPTION_NAME, 'not_an_array' );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Non-array post type entry returns empty array.
		update_option( Scheduler::OPTION_NAME, array( Event::POST_TYPE => 'not_an_array' ) );
		$this->assertEmpty( $instance->get_tracked_ids( Event::POST_TYPE ) );

		// Array with strings, zeroes, and non-scalar data.
		update_option( Scheduler::OPTION_NAME, array( Event::POST_TYPE => array( '12', 0, -5, array(), 'abc', 45 ) ) );
		$this->assertSame( array( 12, 45 ), $instance->get_tracked_ids( Event::POST_TYPE ) );
	}

	/**
	 * Test remove_tracked_id removes target ID from option array.
	 *
	 * @covers ::remove_tracked_id
	 * @covers ::set_tracked_ids
	 *
	 * @return void
	 */
	public function test_remove_tracked_id(): void {
		$instance = Scheduler::get_instance();

		update_option(
			Scheduler::OPTION_NAME,
			array(
				Event::POST_TYPE => array( 10, 20, 30 ),
				'other_event'    => array( 20 ),
			),
			false
		);
		$instance->remove_tracked_id( 20, Event::POST_TYPE );

		$this->assertSame(
			array(
				Event::POST_TYPE => array( 10, 30 ),
				'other_event'    => array( 20 ),
			),
			get_option( Scheduler::OPTION_NAME ),
			'Only the given post type changes.'
		);
	}

	/**
	 * Test sweep_ended_events daily cron checks.
	 *
	 * @covers ::sweep_ended_events
	 * @covers ::sweep_tracked_id
	 * @covers ::remove_tracked_id
	 *
	 * @return void
	 */
	public function test_sweep_ended_events(): void {
		$instance = Scheduler::get_instance();

		// When tracker disabled, does nothing.
		$instance->sweep_ended_events();

		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );

		// Create past event and future event.
		$past_id   = $this->create_test_event();
		$future_id = $this->create_test_event();

		update_post_meta( $past_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		update_post_meta( $future_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );

		// Include an invalid/deleted post ID 88888.
		update_option( Scheduler::OPTION_NAME, array( Event::POST_TYPE => array( $past_id, $future_id, 88888 ) ) );

		$ended_posts = array();
		add_action(
			Scheduler::ENDED_ACTION,
			static function ( int $post_id ) use ( &$ended_posts ): void {
				$ended_posts[] = $post_id;
			}
		);

		$instance->sweep_ended_events();

		// Past event fired action.
		$this->assertContains( $past_id, $ended_posts );
		// Future event did not fire action.
		$this->assertNotContains( $future_id, $ended_posts );
		// Deleted post 88888 was removed from tracking.
		$this->assertNotContains( 88888, $instance->get_tracked_ids( Event::POST_TYPE ) );
	}

	/**
	 * Test is_valid_future_event and is_valid_past_event validators.
	 *
	 * @covers ::is_valid_future_event
	 * @covers ::is_valid_past_event
	 * @covers ::is_event
	 *
	 * @return void
	 */
	public function test_event_validators(): void {
		$instance = Scheduler::get_instance();

		// Non-existent post ID.
		$this->assertFalse( $instance->is_valid_future_event( 9999999 ) );
		$this->assertFalse( $instance->is_valid_past_event( 9999999 ) );

		// Non-event post type.
		$standard_post_id = $this->factory()->post->create( array( 'post_type' => 'post' ) );
		$this->assertFalse( $instance->is_valid_future_event( $standard_post_id ) );
		$this->assertFalse( $instance->is_valid_past_event( $standard_post_id ) );

		// Future event.
		$future_id = $this->create_test_event();
		update_post_meta( $future_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$this->assertTrue( $instance->is_valid_future_event( $future_id ) );
		$this->assertFalse( $instance->is_valid_past_event( $future_id ) );

		// Past event.
		$past_id = $this->create_test_event();
		update_post_meta( $past_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$this->assertFalse( $instance->is_valid_future_event( $past_id ) );
		$this->assertTrue( $instance->is_valid_past_event( $past_id ) );
	}

	/**
	 * Test handle_datetime_meta_change schedules the start run when the start changes.
	 *
	 * @covers ::handle_datetime_meta_change
	 * @covers ::sync_event
	 *
	 * @return void
	 */
	public function test_handle_datetime_meta_change_schedules_start(): void {
		$instance = Scheduler::get_instance();
		$event_id = $this->create_test_event();
		$start    = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );

		update_post_meta( $event_id, Scheduler::START_META_KEY, $start );
		$instance->handle_datetime_meta_change( 1, $event_id, Scheduler::START_META_KEY );

		$this->assertSame(
			strtotime( $start ),
			wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) )
		);
	}

	/**
	 * Test add_start_cron schedules the run at the start.
	 *
	 * @covers ::add_start_cron
	 * @covers ::clear_start_cron
	 *
	 * @return void
	 */
	public function test_add_start_cron(): void {
		$instance = Scheduler::get_instance();
		$event_id = $this->create_test_event();
		$start    = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );

		// No start date, nothing scheduled.
		$instance->add_start_cron( $event_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );

		update_post_meta( $event_id, Scheduler::START_META_KEY, $start );

		$instance->add_start_cron( $event_id );
		$this->assertSame(
			strtotime( $start ),
			wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) )
		);

		$instance->clear_start_cron( $event_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );
	}

	/**
	 * Test add_start_cron clears the run once the start has passed.
	 *
	 * @covers ::add_start_cron
	 *
	 * @return void
	 */
	public function test_add_start_cron_clears_when_time_has_passed(): void {
		$instance = Scheduler::get_instance();
		$event_id = $this->create_test_event();

		update_post_meta( $event_id, Scheduler::START_META_KEY, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );

		update_post_meta( $event_id, Scheduler::START_META_KEY, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$instance->add_start_cron( $event_id );

		$this->assertFalse( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );
	}

	/**
	 * Test unpublishing, deleting and trashing an event clear its start run.
	 *
	 * @covers ::sync_event
	 * @covers ::handle_before_delete_post
	 *
	 * @return void
	 */
	public function test_unpublish_and_delete_clear_start_run(): void {
		$instance = Scheduler::get_instance();
		$event_id = $this->create_test_event();

		update_post_meta( $event_id, Scheduler::START_META_KEY, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );

		$post = get_post( $event_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$instance->handle_transition_post_status( 'draft', 'publish', $post );
		$this->assertFalse(
			wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ),
			'Unpublish clears.'
		);

		$instance->add_start_cron( $event_id );
		$this->assertNotEmpty( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ) );

		$instance->handle_before_delete_post( $event_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ), 'Delete clears.' );

		// Trashing runs through transition_post_status like any unpublish.
		$instance->add_start_cron( $event_id );
		wp_trash_post( $event_id );
		$this->assertFalse( wp_next_scheduled( Scheduler::START_CRON_ACTION, array( $event_id ) ), 'Trash clears.' );
	}

	/**
	 * Test handle_start_run fires the starting action only for published upcoming events.
	 *
	 * @covers ::handle_start_run
	 *
	 * @return void
	 */
	public function test_handle_start_run(): void {
		$instance = Scheduler::get_instance();
		$fired    = array();
		$listener = static function ( int $post_id ) use ( &$fired ): void {
			$fired[] = $post_id;
		};

		add_action( Scheduler::STARTING_ACTION, $listener );

		$upcoming = $this->create_test_event();
		$draft    = $this->create_test_event( array( 'post_status' => 'draft' ) );
		$post_id  = $this->factory()->post->create();

		$instance->handle_start_run( $upcoming );
		$instance->handle_start_run( $draft );
		$instance->handle_start_run( $post_id );

		remove_action( Scheduler::STARTING_ACTION, $listener );

		$this->assertSame( array( $upcoming ), $fired );
	}

	/**
	 * A moment in UTC, to the minute as rules store times.
	 *
	 * @since TBD
	 *
	 * @param string $moment The moment, relative to now.
	 *
	 * @return DateTimeImmutable The moment.
	 */
	private function minute( string $moment ): DateTimeImmutable {
		$date = new DateTimeImmutable( $moment, new DateTimeZone( 'UTC' ) );

		return $date->setTime( (int) $date->format( 'G' ), (int) $date->format( 'i' ) );
	}

	/**
	 * A rule for an hour every week, whose second occurrence starts at a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable    $second When the second occurrence starts.
	 * @param array<string, mixed> $row    Optional. Changes to the rule.
	 *
	 * @return array<string, mixed> The rule, as a meta row.
	 */
	private function weekly( DateTimeImmutable $second, array $row = array() ): array {
		$first = $second->modify( '-7 days' );

		return array_merge(
			array(
				'starts_on' => $first->format( 'Y-m-d' ),
				'rrule'     => 'FREQ=WEEKLY;BYDAY=' . strtoupper( substr( $first->format( 'D' ), 0, 2 ) ),
				'times'     => array( $first->format( 'H:i' ) ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
			$row
		);
	}

	/**
	 * A published, tracked weekly series whose second occurrence starts at a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable    $second When the second occurrence starts.
	 * @param array<string, mixed> $row    Optional. Changes to its rule.
	 *
	 * @return int The event post ID.
	 */
	private function series( DateTimeImmutable $second, array $row = array() ): int {
		add_filter( 'gatherpress_event_upcoming_tracking_enabled', '__return_true' );

		// A published event can't be given occurrences in the past.
		$post_id = $this->create_test_event( array( 'post_status' => 'draft' ) );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $this->weekly( $second, $row ) ) ) );
		wp_publish_post( $post_id );

		return $post_id;
	}

	/**
	 * The recurrence ID of an occurrence that starts at a moment.
	 *
	 * @since TBD
	 *
	 * @param DateTimeImmutable $start The start.
	 *
	 * @return string The recurrence ID.
	 */
	private function id( DateTimeImmutable $start ): string {
		return $start->format( 'Ymd\THis' );
	}

	/**
	 * Every scheduled run of a hook for an event.
	 *
	 * @since TBD
	 *
	 * @param string $hook    The WP-Cron hook name.
	 * @param int    $post_id The event post ID.
	 *
	 * @return array<int, array<int, mixed>> The timestamp and recurrence ID of each.
	 */
	private function scheduled( string $hook, int $post_id ): array {
		return array_map(
			static fn( array $run ): array => array( $run['timestamp'], $run['args'][1] ?? '' ),
			Utility::invoke_hidden_method( Scheduler::get_instance(), 'runs', array( $hook, $post_id ) )
		);
	}

	/**
	 * Assert an event's only runs are for the start of one occurrence and the end of one, an hour long.
	 *
	 * @since TBD
	 *
	 * @param int               $post_id The event post ID.
	 * @param DateTimeImmutable $start   When the next occurrence to start does.
	 * @param DateTimeImmutable $ending  When the next occurrence to end starts.
	 *
	 * @return void
	 */
	private function assert_runs( int $post_id, DateTimeImmutable $start, DateTimeImmutable $ending ): void {
		$this->assertSame(
			array( array( $start->getTimestamp(), $this->id( $start ) ) ),
			$this->scheduled( Scheduler::START_CRON_ACTION, $post_id ),
			'The start run.'
		);
		$this->assertSame(
			array( array( $ending->getTimestamp() + HOUR_IN_SECONDS + 1, $this->id( $ending ) ) ),
			$this->scheduled( Scheduler::CRON_ACTION, $post_id ),
			'The end run.'
		);
	}

	/**
	 * What an action fires with while a callback runs.
	 *
	 * @since TBD
	 *
	 * @param string   $action   The action.
	 * @param callable $callback The callback.
	 *
	 * @return array<int, array<int, mixed>> The arguments of each call.
	 */
	private function fired( string $action, callable $callback ): array {
		$fired    = array();
		$listener = static function ( int $post_id, string $recurrence_id ) use ( &$fired ): void {
			$fired[] = array( $post_id, $recurrence_id );
		};

		add_action( $action, $listener, 10, 2 );
		$callback();
		remove_action( $action, $listener );

		return $fired;
	}

	/**
	 * A series published after its first occurrence ended is tracked and scheduled for its next one.
	 *
	 * @since TBD
	 *
	 * @covers ::sync_event
	 * @covers ::add_start_cron
	 * @covers ::add_scheduled_cron
	 * @covers ::schedule_occurrence
	 * @covers ::is_repeating
	 * @covers ::has_ended
	 *
	 * @return void
	 */
	public function test_series_published_after_first_occurrence(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '+2 hours' );
		$post_id  = $this->series( $second );

		$this->assertTrue( $instance->is_valid_future_event( $post_id ) );
		$this->assertFalse( $instance->is_valid_past_event( $post_id ) );
		$this->assertTrue( Utility::invoke_hidden_method( $instance, 'is_repeating', array( $post_id ) ) );
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'has_ended', array( $post_id ) ) );
		$this->assertSame( array( $post_id ), $instance->get_tracked_ids( Event::POST_TYPE ) );
		$this->assert_runs( $post_id, $second, $second );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array(), $this->scheduled( Scheduler::START_CRON_ACTION, $post_id ), 'Unpublished.' );
		$this->assertSame( array(), $this->scheduled( Scheduler::CRON_ACTION, $post_id ), 'Unpublished.' );
		$this->assertSame( array(), $instance->get_tracked_ids( Event::POST_TYPE ), 'Unpublished.' );
	}

	/**
	 * An occurrence's end fires the action for it, and the series goes on with the next one.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_end_run
	 * @covers ::handle_ended
	 * @covers ::ended_since
	 * @covers ::active_ids
	 * @covers ::fire_ended
	 * @covers ::now
	 *
	 * @return void
	 */
	public function test_handle_end_run_for_series(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-90 minutes' );
		$first    = $second->modify( '-7 days' );
		$third    = $second->modify( '+7 days' );
		$post_id  = $this->series( $second );
		$run      = fn( string $recurrence_id ): array => $this->fired(
			Scheduler::ENDED_ACTION,
			static fn() => $instance->handle_end_run( $post_id, $recurrence_id )
		);

		wp_cache_set( 'gatherpress_upcoming_events', array( $post_id ), 'gatherpress' );

		$this->assertSame( array( array( $post_id, $this->id( $second ) ) ), $run( $this->id( $second ) ) );
		$this->assert_runs( $post_id, $third, $third );
		$this->assertSame( array( $post_id ), $instance->get_tracked_ids( Event::POST_TYPE ), 'Still tracked.' );
		$this->assertFalse( wp_cache_get( 'gatherpress_upcoming_events', 'gatherpress' ) );

		$this->assertSame(
			array( array( $post_id, $this->id( $first ) ), array( $post_id, $this->id( $second ) ) ),
			$run( $this->id( $first ) ),
			'A run a week late covers the occurrence that ended meanwhile.'
		);
		$this->assertSame( array(), $run( $this->id( $third ) ), 'One that has not ended.' );
		$this->assertSame( array(), $run( '20200101T000000' ), 'One the event does not have.' );
	}

	/**
	 * A canceled occurrence fires neither action, and the series goes on with the next one.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_start_run
	 * @covers ::handle_end_run
	 * @covers ::active_ids
	 *
	 * @return void
	 */
	public function test_canceled_occurrence_fires_nothing(): void {
		$instance = Scheduler::get_instance();

		foreach (
			array(
				array( '-90 minutes', Scheduler::ENDED_ACTION, 'handle_end_run' ),
				array( '-10 minutes', Scheduler::STARTING_ACTION, 'handle_start_run' ),
			) as list( $moment, $action, $method )
		) {
			$second  = $this->minute( $moment );
			$post_id = $this->series( $second );
			$run     = fn(): array => $this->fired(
				$action,
				fn() => $instance->$method( $post_id, $this->id( $second ) )
			);

			$this->assertCount( 1, $run(), 'Before it is canceled.' );

			$override = get_post( Overrides::get_instance()->save( $post_id, $this->id( $second ) ) );

			$this->assertTrue( Occurrence_Status::set( $override, Status::STATUS_CANCELED ) );
			$this->assertSame( array(), $run() );
			$this->assertCount( 1, $this->scheduled( Scheduler::START_CRON_ACTION, $post_id ), 'The next one.' );
		}
	}

	/**
	 * A series whose last occurrence ended is no longer tracked or scheduled.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_end_run
	 * @covers ::handle_ended
	 * @covers ::sync_event
	 * @covers ::has_ended
	 * @covers ::sweep_tracked_id
	 *
	 * @return void
	 */
	public function test_last_occurrence_ended(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-90 minutes' );
		$post_id  = $this->series( $second, array( 'ends_on' => $second->format( 'Y-m-d' ) ) );
		$running  = $this->series( $second );
		$expected = array( array( $post_id, $this->id( $second ) ) );

		$this->assertTrue( $instance->is_valid_past_event( $post_id ) );
		$this->assertTrue( Utility::invoke_hidden_method( $instance, 'has_ended', array( $post_id ) ) );
		$this->assertSame( array( $running ), $instance->get_tracked_ids( Event::POST_TYPE ), 'Published too late.' );

		foreach (
			array(
				'Its end run.' => fn() => $instance->handle_end_run( $post_id, $this->id( $second ) ),
				'The sweep.'   => static fn() => $instance->sweep_ended_events(),
			) as $message => $run
		) {
			$instance->add_to_tracking( $post_id );

			$this->assertSame( $expected, $this->fired( Scheduler::ENDED_ACTION, $run ), $message );
			$this->assertSame( array( $running ), $instance->get_tracked_ids( Event::POST_TYPE ), $message );
			$this->assertSame( array(), $this->scheduled( Scheduler::START_CRON_ACTION, $post_id ), $message );
			$this->assertSame( array(), $this->scheduled( Scheduler::CRON_ACTION, $post_id ), $message );
		}
	}

	/**
	 * An occurrence's start fires the action for it, and the series goes on with the next one.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_start_run
	 * @covers ::started_since
	 * @covers ::fire_starting
	 *
	 * @return void
	 */
	public function test_handle_start_run_for_series(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-10 minutes' );
		$third    = $second->modify( '+7 days' );
		$post_id  = $this->series( $second );
		$run      = fn( DateTimeImmutable $start ): array => $this->fired(
			Scheduler::STARTING_ACTION,
			fn() => $instance->handle_start_run( $post_id, $this->id( $start ) )
		);
		$expected = array( array( $post_id, $this->id( $second ) ) );

		$this->assertSame( $expected, $run( $second ) );
		$this->assert_runs( $post_id, $third, $second );
		$this->assertSame( $expected, $run( $second->modify( '-7 days' ) ), 'One that has ended does not start.' );
		$this->assertSame( array(), $run( $third ), 'One that has not started.' );
		$this->assertSame( array(), $run( $second->modify( '+1 day' ) ), 'One the event does not have.' );
	}

	/**
	 * The actions fire once with no recurrence ID for an event that doesn't repeat.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_start_run
	 * @covers ::handle_end_run
	 * @covers ::fire_starting
	 * @covers ::fire_ended
	 * @covers ::is_repeating
	 *
	 * @return void
	 */
	public function test_one_off_event_has_no_recurrence_id(): void {
		$instance = Scheduler::get_instance();
		$post_id  = $this->create_test_event();
		$expected = array( array( $post_id, '' ) );

		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'is_repeating', array( $post_id ) ) );
		$this->assertSame(
			$expected,
			$this->fired( Scheduler::STARTING_ACTION, static fn() => $instance->handle_start_run( $post_id ) )
		);

		update_post_meta( $post_id, Scheduler::POST_META_KEY, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$this->assertSame(
			$expected,
			$this->fired( Scheduler::ENDED_ACTION, static fn() => $instance->handle_end_run( $post_id ) )
		);
	}

	/**
	 * Changing a published series' schedule, or removing it, schedules the event again.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_rule_meta_change
	 * @covers ::sync_later
	 * @covers ::sync_pending
	 * @covers ::clear_runs
	 * @covers ::runs
	 *
	 * @return void
	 */
	public function test_rule_change_schedules_again(): void {
		$instance = Scheduler::get_instance();
		$first    = $this->minute( '+3 days' );
		$later    = $this->minute( '+5 days' );
		$post_id  = $this->create_test_event();
		$replace  = fn( array $rows ) => $this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $rows ) );

		$replace( array( $this->weekly( $first->modify( '+7 days' ) ) ) );
		$instance->sync_pending();
		$this->assert_runs( $post_id, $first, $first );

		$replace( array( $this->weekly( $later->modify( '+7 days' ) ) ) );
		$instance->sync_pending();
		$this->assert_runs( $post_id, $later, $later );

		$replace( array() );
		$instance->sync_pending();
		$this->assertSame(
			array( array( $later->getTimestamp(), '' ) ),
			$this->scheduled( Scheduler::START_CRON_ACTION, $post_id ),
			'A one-off event has no recurrence ID.'
		);

		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		$instance->handle_rule_meta_change( 1, $post_id, 'other' );
		$instance->handle_rule_meta_change( 1, 0, Rules::META_KEY );
		$instance->sync_later( $this->factory()->post->create() );
		$instance->sync_pending();
		$this->assertSame( array(), $this->scheduled( Scheduler::START_CRON_ACTION, $post_id ), 'Not noted.' );
	}

	/**
	 * Moving the next occurrence moves its runs, which keep its recurrence ID.
	 *
	 * @since TBD
	 *
	 * @covers ::sync_later
	 * @covers ::sync_pending
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Observer::compare
	 *
	 * @return void
	 */
	public function test_moved_occurrence_schedules_again(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '+2 days' );
		$moved    = $this->minute( '+3 days' );
		$post_id  = $this->series( $second );

		$instance->sync_pending();
		$this->move(
			$post_id,
			$this->id( $second ),
			$moved->format( 'Y-m-d H:i:s' ),
			$moved->modify( '+2 hours' )->format( 'Y-m-d H:i:s' )
		);
		$instance->sync_pending();

		$this->assertSame(
			array( array( $moved->getTimestamp(), $this->id( $second ) ) ),
			$this->scheduled( Scheduler::START_CRON_ACTION, $post_id )
		);
		$this->assertSame(
			array( array( $moved->getTimestamp() + 2 * HOUR_IN_SECONDS + 1, $this->id( $second ) ) ),
			$this->scheduled( Scheduler::CRON_ACTION, $post_id )
		);
	}

	/**
	 * A run that is due but hasn't run yet isn't lost when the series is scheduled again.
	 *
	 * @since TBD
	 *
	 * @covers ::schedule_occurrence
	 *
	 * @return void
	 */
	public function test_due_run_is_kept(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-90 minutes' );
		$post_id  = $this->series( $second );
		$due      = $second->getTimestamp() + HOUR_IN_SECONDS + 1;

		wp_unschedule_hook( Scheduler::CRON_ACTION );
		wp_schedule_single_event( $due, Scheduler::CRON_ACTION, array( $post_id, $this->id( $second ) ) );
		$instance->sync_later( $post_id );
		$instance->sync_pending();

		$this->assertSame(
			array( array( $due, $this->id( $second ) ) ),
			$this->scheduled( Scheduler::CRON_ACTION, $post_id )
		);

		Utility::invoke_hidden_method( $instance, 'clear_runs', array( Scheduler::CRON_ACTION, $post_id ) );
		Utility::invoke_hidden_method(
			$instance,
			'schedule_occurrence',
			array( Scheduler::CRON_ACTION, null, $post_id, 1 )
		);
		$this->assertSame( array(), $this->scheduled( Scheduler::CRON_ACTION, $post_id ), 'No occurrence left.' );
	}

	/**
	 * The sweep schedules a running series whose runs were lost, without firing the action.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_tracked_id
	 *
	 * @return void
	 */
	public function test_sweep_restores_lost_runs(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '+2 hours' );
		$post_id  = $this->series( $second );

		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		wp_unschedule_hook( Scheduler::CRON_ACTION );

		$this->assertSame(
			array(),
			$this->fired( Scheduler::ENDED_ACTION, static fn() => $instance->sweep_ended_events() )
		);
		$this->assert_runs( $post_id, $second, $second );
	}

	/**
	 * The sweep leaves a series' last end to the run WP-Cron still has for it, so it fires once.
	 *
	 * @since TBD
	 *
	 * @covers ::sweep_tracked_id
	 *
	 * @return void
	 */
	public function test_sweep_leaves_a_waiting_run(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-90 minutes' );
		$post_id  = $this->series( $second, array( 'ends_on' => $second->format( 'Y-m-d' ) ) );
		$args     = array( $post_id, $this->id( $second ) );

		$instance->add_to_tracking( $post_id );
		wp_schedule_single_event( time() - 1, Scheduler::CRON_ACTION, $args );

		$this->assertSame(
			array( $args ),
			$this->fired(
				Scheduler::ENDED_ACTION,
				static function () use ( $instance, $args ): void {
					$instance->sweep_ended_events();
					$instance->handle_end_run( ...$args );
				}
			)
		);
	}

	/**
	 * Scheduling a series again after its last occurrence ended keeps the due run, which then clears the rest.
	 *
	 * @since TBD
	 *
	 * @covers ::sync_event
	 * @covers ::has_due_run
	 *
	 * @return void
	 */
	public function test_due_last_run_is_kept(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '-90 minutes' );
		$post_id  = $this->series( $second, array( 'ends_on' => $second->format( 'Y-m-d' ) ) );
		$args     = array( $post_id, $this->id( $second ) );
		$has_due  = static fn(): bool => Utility::invoke_hidden_method(
			$instance,
			'has_due_run',
			array( Scheduler::CRON_ACTION, $post_id )
		);

		$this->assertFalse( $has_due() );

		$due = time() - 1;

		$instance->add_to_tracking( $post_id );
		wp_schedule_single_event( $due, Scheduler::CRON_ACTION, $args );
		$instance->sync_later( $post_id );
		$instance->sync_pending();

		$this->assertTrue( $has_due() );
		$this->assertSame( array( $post_id ), $instance->get_tracked_ids( Event::POST_TYPE ) );

		// WP-Cron unschedules a run before it runs it.
		wp_unschedule_event( $due, Scheduler::CRON_ACTION, $args );
		$this->assertSame(
			array( $args ),
			$this->fired( Scheduler::ENDED_ACTION, static fn() => $instance->handle_end_run( ...$args ) )
		);
		$this->assertSame( array(), $instance->get_tracked_ids( Event::POST_TYPE ) );
	}

	/**
	 * A run that is still listed while it runs doesn't stop the next one from being scheduled.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_start_run
	 * @covers ::handle_end_run
	 *
	 * @return void
	 */
	public function test_listed_run_does_not_hold_back_the_next(): void {
		$instance = Scheduler::get_instance();

		foreach (
			array(
				array( '-90 minutes', Scheduler::CRON_ACTION, 'handle_end_run' ),
				array( '-10 minutes', Scheduler::START_CRON_ACTION, 'handle_start_run' ),
			) as list( $moment, $hook, $method )
		) {
			$second  = $this->minute( $moment );
			$post_id = $this->series( $second );
			$args    = array( $post_id, $this->id( $second ) );

			wp_unschedule_hook( $hook );
			wp_schedule_single_event( time() - 1, $hook, $args );
			$instance->$method( ...$args );

			$this->assertSame(
				array( $this->id( $second->modify( '+7 days' ) ) ),
				array_column( $this->scheduled( $hook, $post_id ), 1 ),
				$method
			);
		}
	}

	/**
	 * A run that is late by more occurrences than one range returns covers them all.
	 *
	 * @since TBD
	 *
	 * @covers ::started_since
	 * @covers ::ended_since
	 *
	 * @return void
	 */
	public function test_very_late_run(): void {
		$instance = Scheduler::get_instance();
		$first    = ( new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) ) )->modify( '-45 days' );
		$times    = array_map( static fn( int $hour ): string => sprintf( '%02d:00', $hour ), range( 0, 23 ) );
		$post_id  = $this->create_test_event( array( 'post_status' => 'draft' ) );
		$row      = array(
			'starts_on' => $first->format( 'Y-m-d' ),
			'rrule'     => 'FREQ=DAILY',
			'times'     => $times,
			'timezone'  => 'UTC',
			'duration'  => 60,
		);

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $row ) ) );

		$args  = array( $post_id, $this->id( $first ) );
		$ended = Utility::invoke_hidden_method( $instance, 'ended_since', $args );

		$this->assertGreaterThanOrEqual( 45 * 24 - 1, count( $ended ) );
		$this->assertSame( $ended, array_values( array_unique( $ended ) ), 'Each one once.' );
		$this->assertSame( $this->id( $first ), $ended[0] );
		$this->assertContains(
			gmdate( 'Ymd\TH0000' ),
			Utility::invoke_hidden_method( $instance, 'started_since', $args ),
			'The one under way.'
		);
	}

	/**
	 * A repeating event's date meta is read at the end of the request, once the schedule is saved.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_datetime_meta_change
	 *
	 * @return void
	 */
	public function test_series_date_meta_waits_for_shutdown(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '+2 hours' );
		$post_id  = $this->series( $second );

		$instance->sync_pending();
		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		wp_unschedule_hook( Scheduler::CRON_ACTION );
		$instance->handle_datetime_meta_change( 1, $post_id, Scheduler::START_META_KEY );
		$this->assertSame( array(), $this->scheduled( Scheduler::START_CRON_ACTION, $post_id ) );

		$instance->sync_pending();
		$this->assert_runs( $post_id, $second, $second );
	}

	/**
	 * A change made inside switch_to_blog() is scheduled on the site it was made on.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::sync_pending
	 *
	 * @return void
	 */
	public function test_sync_pending_on_another_site(): void {
		$instance = Scheduler::get_instance();
		$second   = $this->minute( '+2 hours' );
		$site_id  = $this->factory()->blog->create();

		switch_to_blog( $site_id );
		// The plugin isn't network-active here, so the new site's tables are created as activation would.
		Utility::invoke_hidden_method( Core_Setup::get_instance(), 'create_tables' );
		$post_id = $this->series( $second );
		wp_unschedule_hook( Scheduler::START_CRON_ACTION );
		wp_unschedule_hook( Scheduler::CRON_ACTION );
		restore_current_blog();

		$instance->sync_pending();

		switch_to_blog( $site_id );
		$this->assert_runs( $post_id, $second, $second );
		restore_current_blog();
	}
}
