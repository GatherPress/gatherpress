<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Cache.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Cache;
use GatherPress\Core\Calendar\External\Private_Feed;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP;

/**
 * Class Test_Cache.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Cache
 * @group              endpoints
 */
class Test_Cache extends Base {

	/**
	 * Coverage for __construct.
	 *
	 * The instance is built during plugin bootstrap, so the constructor only
	 * runs inside a test once the stored instance is cleared.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_construct_builds_the_instance(): void {
		$reflection = new \ReflectionClass( Cache::class );
		$property   = $reflection->getProperty( 'instance' );

		$property->setAccessible( true );
		$property->setValue( null, null );

		$this->assertInstanceOf(
			Cache::class,
			Cache::get_instance(),
			'Failed to assert that the constructor returns a Cache instance.'
		);
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Cache::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'save_post',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_post' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_post',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_post' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'updated_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_meta' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'added_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_meta' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'deleted_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_meta' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'set_object_terms',
				'priority' => 10,
				'callback' => array( $instance, 'mark_changed_for_terms' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'pre_get_lastpostmodified',
				'priority' => 10,
				'callback' => array( $instance, 'filter_last_post_modified' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Core's feed headers use the calendar stamp on an iCal feed request, so a
	 * changed private event isn't answered with a 304 before the feed runs.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_last_post_modified
	 *
	 * @return void
	 */
	public function test_filter_last_post_modified(): void {
		global $wp;

		$instance = Cache::get_instance();
		$original = $wp;
		$stamp    = $instance->get_last_modified();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp             = new WP();
		$wp->query_vars = array(
			'feed'           => Setup::ICAL_SLUG,
			Setup::QUERY_VAR => Setup::ICAL_SLUG,
		);

		$this->assertSame( $stamp, get_lastpostmodified( 'GMT' ), 'An iCal feed request should get the stamp.' );
		$this->assertSame( $stamp, $instance->filter_last_post_modified( false, 'gmt' ) );
		$this->assertFalse( $instance->filter_last_post_modified( false, 'server' ), 'Only core\'s GMT lookup.' );

		$wp->query_vars = array( 'feed' => Setup::ICAL_SLUG );

		$this->assertSame(
			$stamp,
			$instance->filter_last_post_modified( false, 'gmt' ),
			'?feed=ical alone gets the stamp.'
		);

		$wp->query_vars = array( 'feed' => 'rss2' );

		$this->assertFalse( $instance->filter_last_post_modified( false, 'gmt' ), 'Another feed is left alone.' );

		$wp->query_vars = array(
			'feed'           => Setup::ICAL_SLUG,
			Setup::QUERY_VAR => 'rss2',
		);

		$this->assertSame(
			'x',
			$instance->filter_last_post_modified( 'x', 'gmt' ),
			'An iCal feed with another calendar is left alone.'
		);

		$this->assertSame( 'x', $instance->filter_last_post_modified( 'x', 'gmt' ), 'A value from elsewhere stays.' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = null;

		$this->assertFalse( $instance->filter_last_post_modified( false, 'gmt' ), 'No request should be left alone.' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = $original;
	}

	/**
	 * Only an iCal feed scope that an endpoint serves gets the stamp, so another one isn't answered with a 304.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_last_post_modified
	 *
	 * @return void
	 */
	public function test_filter_last_post_modified_for_feed_scopes(): void {
		$this->set_permalink_structure( '' );

		$instance = Cache::get_instance();
		$stamp    = $instance->get_last_modified();
		$cat_id   = $this->factory->category->create();
		$term_id  = $this->factory->term->create( array( 'taxonomy' => Topic::TAXONOMY ) );

		// Term feed links come HTML-escaped (&amp;) with plain permalinks, and go_to() needs a raw URL.
		$this->go_to( html_entity_decode( get_term_feed_link( $cat_id, 'category', Setup::ICAL_SLUG ) ) );
		$this->assertFalse( $instance->filter_last_post_modified( false, 'gmt' ), 'A category feed is left alone.' );

		$this->go_to( get_search_feed_link( 'a', Setup::ICAL_SLUG ) );
		$this->assertFalse( $instance->filter_last_post_modified( false, 'gmt' ), 'A search feed is left alone.' );

		$this->go_to( home_url( '/?feed=ical&p=' . $this->factory->post->create() ) );
		$this->assertFalse( $instance->filter_last_post_modified( false, 'gmt' ), 'A post\'s feed is left alone.' );

		$this->go_to( html_entity_decode( get_term_feed_link( $term_id, Topic::TAXONOMY, Setup::ICAL_SLUG ) ) );
		$this->assertSame(
			$stamp,
			$instance->filter_last_post_modified( false, 'gmt' ),
			'A topic feed gets the stamp.'
		);

		$this->go_to( get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ) );
		$this->assertSame(
			$stamp,
			$instance->filter_last_post_modified( false, 'gmt' ),
			'The event archive feed gets the stamp.'
		);
	}

	/**
	 * After a private event changes, a request with only `If-Modified-Since`
	 * from before the change gets no 304 from core.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_last_post_modified
	 *
	 * @return void
	 */
	public function test_private_change_is_not_answered_by_core_with_a_304(): void {
		global $wp, $wpdb;

		$original = $wp;
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
			)
		);

		// Published posts last changed in 2020, and the client holds the feed from 2021.
		$this->factory->post->create( array( 'post_status' => 'publish' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"UPDATE {$wpdb->posts} SET post_modified_gmt = '2020-06-01 00:00:00', post_date_gmt = '2020-06-01 00:00:00'
			WHERE post_status = 'publish'"
		);
		wp_cache_flush();
		update_option( Cache::LAST_MODIFIED_OPTION, '2021-01-01 00:00:00', false );

		$since = strtotime( '2021-01-01 00:00:00 GMT' );

		// The private edit moves the stamp but no published post.
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Moved',
			)
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp             = new WP();
		$wp->query_vars = array(
			'feed'           => Setup::ICAL_SLUG,
			Setup::QUERY_VAR => Setup::ICAL_SLUG,
		);

		$this->assertGreaterThan(
			$since,
			strtotime( get_lastpostmodified( 'GMT' ) . ' GMT' ),
			'Core should see a change newer than the client copy, so it sends no 304.'
		);

		// Any other request gets core's own value, which only published posts move.
		$wp->query_vars = array( 'feed' => 'rss2' );
		wp_cache_flush();

		$this->assertLessThanOrEqual(
			$since,
			(int) strtotime( (string) get_lastpostmodified( 'GMT' ) . ' GMT' ),
			'Without the stamp core would see no change and send a 304.'
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = $original;
	}

	/**
	 * The version stamp seeds itself once and then holds still, so clients get
	 * a validator that means something.
	 *
	 * @covers ::get_last_modified
	 *
	 * @return void
	 */
	public function test_get_last_modified_is_stable_once_seeded(): void {
		delete_option( Cache::LAST_MODIFIED_OPTION );

		$instance = Cache::get_instance();
		$first    = $instance->get_last_modified();

		$this->assertNotEmpty( $first, 'A first read should seed a timestamp.' );
		$this->assertSame(
			$first,
			$instance->get_last_modified(),
			'Repeat reads should return the same timestamp rather than moving.'
		);
	}

	/**
	 * The stamp seeds itself with microseconds, and one an older version stored in whole seconds still works.
	 *
	 * @since TBD
	 *
	 * @covers ::get_stamp
	 * @covers ::get_last_modified
	 *
	 * @return void
	 */
	public function test_get_stamp(): void {
		$instance = Cache::get_instance();

		delete_option( Cache::LAST_MODIFIED_OPTION );

		$seeded = Utility::invoke_hidden_method( $instance, 'get_stamp' );

		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/', $seeded );
		$this->assertSame( $seeded, get_option( Cache::LAST_MODIFIED_OPTION ), 'The seed should be stored.' );

		update_option( Cache::LAST_MODIFIED_OPTION, '2026-01-02 03:04:05', false );

		$this->assertSame( '2026-01-02 03:04:05', Utility::invoke_hidden_method( $instance, 'get_stamp' ) );
		$this->assertSame( '2026-01-02 03:04:05', $instance->get_last_modified() );
	}

	/**
	 * A seed that can't be stored still gives a date, and a new cache key each time.
	 *
	 * @since TBD
	 *
	 * @covers ::get_stamp
	 * @covers ::create_stamp
	 *
	 * @return void
	 */
	public function test_get_stamp_when_the_seed_is_not_stored(): void {
		$instance = Cache::get_instance();

		delete_option( Cache::LAST_MODIFIED_OPTION );
		// The new value matches the old one, so WordPress skips the write.
		add_filter( 'pre_update_option_' . Cache::LAST_MODIFIED_OPTION, '__return_false' );

		$created = Utility::invoke_hidden_method( $instance, 'create_stamp' );
		$first   = Utility::invoke_hidden_method( $instance, 'get_stamp' );
		$second  = Utility::invoke_hidden_method( $instance, 'get_stamp' );

		$this->assertFalse( get_option( Cache::LAST_MODIFIED_OPTION ), 'The seed should not be stored.' );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/', $created );
		$this->assertGreaterThan( $created, $first );
		$this->assertGreaterThan( $first, $second );
		$this->assertMatchesRegularExpression(
			'/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/',
			$instance->get_last_modified()
		);
	}

	/**
	 * Marking the calendar changed moves the key namespace, which is what
	 * makes every cached response unreachable at once.
	 *
	 * @covers ::mark_changed
	 * @covers ::get_versioned_key
	 *
	 * @return void
	 */
	public function test_mark_changed_moves_the_versioned_key(): void {
		$instance = Cache::get_instance();
		$before   = $instance->get_versioned_key( 'ics:example' );

		update_option( Cache::LAST_MODIFIED_OPTION, '2030-01-01 00:00:00', false );

		$this->assertNotSame(
			$before,
			$instance->get_versioned_key( 'ics:example' ),
			'A new version stamp should produce a different cache key.'
		);
	}

	/**
	 * Each change is a new version, also when several come in one second, and
	 * the date clients see stays in whole seconds.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_changed
	 * @covers ::get_last_modified
	 * @covers ::get_stamp
	 * @covers ::get_versioned_key
	 *
	 * @return void
	 */
	public function test_changes_in_one_second_are_separate_versions(): void {
		$instance = Cache::get_instance();
		$keys     = array();
		$before   = time();

		for ( $i = 0; $i < 5; $i++ ) {
			$instance->mark_changed();

			$keys[] = $instance->get_versioned_key( 'ics:example' );
		}

		$last_modified = $instance->get_last_modified();

		$this->assertCount( 5, array_unique( $keys ), 'Five changes should give five keys.' );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $last_modified );
		$this->assertGreaterThanOrEqual( $before, strtotime( $last_modified . ' GMT' ), 'The time should be GMT.' );
		$this->assertLessThanOrEqual( time(), strtotime( $last_modified . ' GMT' ), 'It should not be in the future.' );
	}

	/**
	 * A feed read between two changes in one second still shows the second change on the next read.
	 *
	 * @since TBD
	 *
	 * @covers ::remember
	 * @covers ::mark_changed_for_post
	 *
	 * @return void
	 */
	public function test_a_feed_read_between_two_changes_is_built_again(): void {
		$instance = Cache::get_instance();
		$titles   = static fn(): string => $instance->remember(
			'ics:between',
			static fn(): string => implode(
				',',
				wp_list_pluck( get_posts( array( 'post_type' => Event::POST_TYPE ) ), 'post_title' )
			)
		);

		foreach ( array( 'First', 'Second' ) as $title ) {
			$this->factory->post->create(
				array(
					'post_type'  => Event::POST_TYPE,
					'post_title' => $title,
				)
			);

			$this->assertStringContainsString( $title, $titles() );
		}
	}

	/**
	 * The payload is stored as a transient, so it survives a site without a
	 * persistent object cache, and its name stays inside the option-name limit.
	 *
	 * @covers ::remember
	 * @covers ::get_versioned_key
	 *
	 * @return void
	 */
	public function test_remember_stores_the_payload_in_a_transient(): void {
		$instance = Cache::get_instance();
		$key      = 'ics:' . str_repeat( 'long-scope-', 40 );
		$renderer = static function (): string {
			return 'BEGIN:VCALENDAR';
		};

		$instance->remember( $key, $renderer );

		$name = $instance->get_versioned_key( $key );

		$this->assertSame(
			'BEGIN:VCALENDAR',
			get_transient( $name ),
			'The rendered payload should be readable back as a transient.'
		);
		$this->assertStringStartsWith(
			Cache::TRANSIENT_PREFIX,
			$name,
			'Transient names should carry the calendar prefix.'
		);
		$this->assertLessThanOrEqual(
			172,
			strlen( $name ),
			'A long scope key must still produce a transient name within the option-name limit.'
		);
	}

	/**
	 * Coverage for remember: renders once, serves the cached copy after.
	 *
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_remember_renders_once_then_serves_the_cache(): void {
		$instance = Cache::get_instance();
		$calls    = 0;
		$renderer = static function () use ( &$calls ): string {
			++$calls;

			return 'BEGIN:VCALENDAR';
		};

		$this->assertSame( 'BEGIN:VCALENDAR', $instance->remember( 'ics:test-a', $renderer ) );
		$this->assertSame( 'BEGIN:VCALENDAR', $instance->remember( 'ics:test-a', $renderer ) );
		$this->assertSame( 1, $calls, 'The renderer should run once for a repeated request.' );
	}

	/**
	 * A stamped calendar rebuilds rather than serving the previous payload.
	 *
	 * @covers ::remember
	 * @covers ::mark_changed
	 *
	 * @return void
	 */
	public function test_remember_rebuilds_after_the_calendar_is_marked_changed(): void {
		$instance = Cache::get_instance();
		$payload  = 'first';
		$renderer = static function () use ( &$payload ): string {
			return $payload;
		};

		$instance->remember( 'ics:test-b', $renderer );

		$payload = 'second';

		update_option( Cache::LAST_MODIFIED_OPTION, '2031-01-01 00:00:00', false );

		$this->assertSame(
			'second',
			$instance->remember( 'ics:test-b', $renderer ),
			'A stamped calendar should rebuild instead of serving the stale payload.'
		);
	}

	/**
	 * Filtering the max age to zero opts out of caching entirely.
	 *
	 * @covers ::get_max_age
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_zero_max_age_disables_caching(): void {
		$instance = Cache::get_instance();
		$calls    = 0;
		$renderer = static function () use ( &$calls ): string {
			++$calls;

			return 'uncached';
		};

		add_filter( 'gatherpress_calendar_external_max_age', '__return_zero' );

		$max_age = $instance->get_max_age();

		$instance->remember( 'ics:test-c', $renderer );
		$instance->remember( 'ics:test-c', $renderer );

		remove_filter( 'gatherpress_calendar_external_max_age', '__return_zero' );

		$this->assertSame( 0, $max_age, 'The filter should be able to disable caching.' );
		$this->assertSame( 2, $calls, 'With caching off the renderer should run every time.' );
	}

	/**
	 * A negative max age is treated as zero rather than passed to the cache.
	 *
	 * @covers ::get_max_age
	 *
	 * @return void
	 */
	public function test_negative_max_age_is_clamped(): void {
		add_filter(
			'gatherpress_calendar_external_max_age',
			static function (): int {
				return -100;
			}
		);

		$max_age = Cache::get_instance()->get_max_age();

		remove_all_filters( 'gatherpress_calendar_external_max_age' );

		$this->assertSame( 0, $max_age, 'A negative max age should clamp to zero.' );
	}

	/**
	 * Saving an event stamps the calendar; saving an unrelated post does not.
	 *
	 * @covers ::mark_changed_for_post
	 * @covers ::is_calendar_post_type
	 *
	 * @return void
	 */
	public function test_mark_changed_for_post_only_fires_for_calendar_post_types(): void {
		$instance = Cache::get_instance();

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_post( $this->mock->post( array( 'post_type' => 'post' ) )->get()->ID );

		$this->assertSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'A regular post should not stamp the calendar.'
		);

		$instance->mark_changed_for_post( $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID );

		$this->assertNotSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'An event should stamp the calendar.'
		);
	}

	/**
	 * An occurrence's own values are part of its event's VEVENT, so saving an occurrence override stamps too.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_changed_for_post
	 * @covers ::is_calendar_post_type
	 *
	 * @return void
	 */
	public function test_mark_changed_for_post_fires_for_occurrence_overrides(): void {
		$instance = Cache::get_instance();

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_post(
			$this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) )
		);

		$this->assertNotSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'An occurrence override should stamp the calendar.'
		);
	}

	/**
	 * A venue is part of a VEVENT's LOCATION, so venue edits stamp too.
	 *
	 * @covers ::mark_changed_for_post
	 * @covers ::is_calendar_post_type
	 *
	 * @return void
	 */
	public function test_mark_changed_for_post_fires_for_venues(): void {
		$instance = Cache::get_instance();

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_post( $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get()->ID );

		$this->assertNotSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'A venue edit should stamp the calendar.'
		);
	}

	/**
	 * GatherPress meta stamps the calendar; unrelated meta does not.
	 *
	 * @covers ::mark_changed_for_meta
	 *
	 * @return void
	 */
	public function test_mark_changed_for_meta_only_fires_for_gatherpress_keys(): void {
		$instance = Cache::get_instance();
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_meta( 1, $event_id, '_edit_lock' );

		$this->assertSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'Unrelated meta should not stamp the calendar.'
		);

		$instance->mark_changed_for_meta( 1, $event_id, 'gatherpress_datetime' );

		$this->assertNotSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'Datetime meta should stamp the calendar.'
		);
	}

	/**
	 * An occurrence's own dates stamp the calendar too, although their key is underscored, and other such keys don't.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_changed_for_meta
	 *
	 * @return void
	 */
	public function test_mark_changed_for_meta_fires_for_occurrence_dates(): void {
		$instance = Cache::get_instance();
		$event_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$override = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );
		$stamped  = static function ( callable $write ) use ( $instance ): bool {
			update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );
			$write();

			return '2029-01-01 00:00:00' !== $instance->get_last_modified();
		};

		$this->assertTrue(
			$stamped( static fn() => add_post_meta( $override, Move::META_KEY, array( 'start' => 'a' ) ) ),
			'Adding the dates of a moved occurrence.'
		);
		$this->assertTrue(
			$stamped( static fn() => update_post_meta( $override, Move::META_KEY, array( 'start' => 'b' ) ) ),
			'Changing them.'
		);
		$this->assertTrue(
			$stamped( static fn() => delete_post_meta( $override, Move::META_KEY ) ),
			'Removing them.'
		);
		$this->assertFalse(
			$stamped( static fn() => update_post_meta( $event_id, Schedule_Change::PENDING_META, array( 'a' ) ) ),
			'Underscored meta that no feed shows.'
		);
	}

	/**
	 * Term changes on an event stamp the calendar, but RSVP status changes,
	 * which travel on the same hook against a comment taxonomy, do not.
	 *
	 * @covers ::mark_changed_for_terms
	 *
	 * @return void
	 */
	public function test_mark_changed_for_terms_ignores_comment_taxonomies(): void {
		$instance = Cache::get_instance();
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_terms( 1, array(), array(), Status::TAXONOMY );

		$this->assertSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'An RSVP status change should not invalidate every calendar feed.'
		);

		$instance->mark_changed_for_terms( $event_id, array(), array(), Venue::TAXONOMY );

		$this->assertNotSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			"A change to an event's venue term should stamp the calendar."
		);
	}

	/**
	 * An unregistered taxonomy is ignored rather than stamping on a guess.
	 *
	 * @covers ::mark_changed_for_terms
	 *
	 * @return void
	 */
	public function test_mark_changed_for_terms_ignores_unknown_taxonomies(): void {
		$instance = Cache::get_instance();

		update_option( Cache::LAST_MODIFIED_OPTION, '2029-01-01 00:00:00', false );

		$instance->mark_changed_for_terms( 1, array(), array(), 'not_a_taxonomy' );

		$this->assertSame(
			'2029-01-01 00:00:00',
			$instance->get_last_modified(),
			'An unknown taxonomy should not stamp the calendar.'
		);
	}

	/**
	 * Viewers who get the same events share a scope; only a viewer whose own
	 * private events set them apart gets one to themselves.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_viewer_scope
	 *
	 * @return void
	 */
	public function test_get_viewer_scope(): void {
		$instance   = Cache::get_instance();
		$author_id  = $this->factory->user->create( array( 'role' => 'author' ) );
		$scope_of   = function ( int $user_id ) use ( $instance ): string {
			wp_set_current_user( $user_id );

			return $instance->get_viewer_scope();
		};
		$subscriber = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( 'public', $scope_of( 0 ), 'An anonymous viewer gets the public scope.' );
		$this->assertSame( 'public', $scope_of( $subscriber ), 'A Subscriber sees no private events.' );
		$this->assertSame( 'public', $scope_of( $author_id ), 'An Author without private events sees public ones.' );
		$this->assertSame(
			'private',
			$scope_of( $this->factory->user->create( array( 'role' => 'editor' ) ) ),
			'An Editor reads every private event.'
		);
		$this->assertSame(
			'private',
			$scope_of( $this->factory->user->create( array( 'role' => 'administrator' ) ) ),
			'An Administrator reads every private event.'
		);

		$this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
				'post_author' => $author_id,
			)
		);

		$this->assertSame(
			sprintf( 'user:%d', $author_id ),
			$scope_of( $author_id ),
			'An Author with a private event of their own gets their own scope.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A viewer who can read the private events of one event post type but not
	 * another sees a set nobody else is known to share.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_viewer_scope
	 *
	 * @return void
	 */
	public function test_get_viewer_scope_with_partial_private_access(): void {
		register_post_type(
			'gatherpress_capped',
			array(
				'public'          => true,
				'capability_type' => 'page',
				'supports'        => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$user = $this->factory->user->create_and_get( array( 'role' => 'subscriber' ) );

		$user->add_cap( 'read_private_posts' );
		wp_set_current_user( $user->ID );

		$scope = Cache::get_instance()->get_viewer_scope();

		unregister_post_type( 'gatherpress_capped' );
		wp_set_current_user( 0 );

		$this->assertSame(
			sprintf( 'user:%d', $user->ID ),
			$scope,
			'Reading private posts but not private pages should give the viewer their own scope.'
		);
	}

	/**
	 * An unpublished queried event's calendar stays out of shared caches,
	 * while its viewers keep their usual scope and so share one cache entry.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_cacheability
	 *
	 * @return void
	 */
	public function test_get_cacheability_for_an_unpublished_queried_event(): void {
		$author_id        = $this->factory->user->create( array( 'role' => 'author' ) );
		$administrator_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$draft_id         = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_author' => $author_id,
			)
		);
		$published_id     = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);
		$view_as          = function ( int $user_id, int $post_id ): Cache {
			wp_set_current_user( $user_id );
			$this->go_to(
				add_query_arg(
					array(
						'p'         => $post_id,
						'post_type' => Event::POST_TYPE,
					),
					home_url( '/' )
				)
			);

			return Cache::get_instance();
		};

		$this->assertSame(
			'private',
			$view_as( $author_id, $draft_id )->get_cacheability(),
			'An Author viewing their own draft event should get a private calendar.'
		);
		$this->assertSame(
			'public',
			$view_as( $author_id, $draft_id )->get_viewer_scope(),
			'The Author should keep the public scope, since the draft does not change who shares its body.'
		);
		$this->assertSame(
			'private',
			$view_as( $administrator_id, $draft_id )->get_cacheability(),
			'An Administrator viewing a draft event should get a private calendar.'
		);
		$this->assertSame(
			'public',
			$view_as( $author_id, $published_id )->get_cacheability(),
			'An Author viewing a published event should get a public calendar.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Only the public calendar may be kept by shared caches; every other
	 * scope goes out as private.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_cacheability
	 *
	 * @return void
	 */
	public function test_get_cacheability(): void {
		$instance         = Cache::get_instance();
		$cacheability_of  = function ( int $user_id ) use ( $instance ): string {
			wp_set_current_user( $user_id );

			return $instance->get_cacheability();
		};
		$author_id        = $this->factory->user->create( array( 'role' => 'author' ) );
		$subscriber_id    = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$administrator_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
				'post_author' => $author_id,
			)
		);

		$this->assertSame( 'public', $cacheability_of( 0 ), 'An anonymous viewer gets a public calendar.' );
		$this->assertSame( 'public', $cacheability_of( $subscriber_id ), 'A Subscriber shares the public calendar.' );
		$this->assertSame(
			'private',
			$cacheability_of( $administrator_id ),
			'An Administrator\'s calendar lists private events, so it is private.'
		);
		$this->assertSame(
			'private',
			$cacheability_of( $author_id ),
			'An Author\'s calendar with their own private event is private.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A private feed's address belongs to one user, so its response is
	 * private even when it lists only public events.
	 *
	 * @since TBD
	 *
	 * @covers ::get_cacheability
	 *
	 * @return void
	 */
	public function test_get_cacheability_for_a_private_feed(): void {
		global $wp;

		$instance = Cache::get_instance();
		$original = $wp;

		$this->assertSame( 'public', $instance->get_cacheability(), 'An anonymous viewer gets a public calendar.' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp               = new WP();
		$wp->matched_rule = Private_Feed::get_instance()->get_rule();

		$this->assertSame( 'private', $instance->get_cacheability(), 'A private feed request is private.' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = $original;
	}

	/**
	 * A password-protected event's calendar stays out of shared caches, even
	 * for a viewer whose scope is public, while an open event's stays public.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_cacheability
	 *
	 * @return void
	 */
	public function test_get_cacheability_for_a_password_protected_event(): void {
		$instance  = Cache::get_instance();
		$open      = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$protected = $this->factory->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		wp_set_current_user( 0 );

		$this->go_to( get_permalink( $protected ) );

		$this->assertSame( 'public', $instance->get_viewer_scope(), 'An anonymous viewer is in the public scope.' );
		$this->assertSame(
			'private',
			$instance->get_cacheability(),
			'A password-protected event\'s calendar should not be kept by shared caches.'
		);

		$this->go_to( get_permalink( $open ) );

		$this->assertSame( 'public', $instance->get_cacheability(), 'An open event\'s calendar stays public.' );
	}

	/**
	 * A preview can show unpublished changes, so shared caches don't keep it.
	 *
	 * @since TBD
	 *
	 * @covers ::get_cacheability
	 *
	 * @return void
	 */
	public function test_get_cacheability_for_a_preview(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->go_to( add_query_arg( 'preview', 'true', get_permalink( $post_id ) ) );

		$this->assertSame( 'private', Cache::get_instance()->get_cacheability() );
	}
}
