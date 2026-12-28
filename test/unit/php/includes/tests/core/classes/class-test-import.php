<?php
/**
 * Class handles unit tests for GatherPress\Core\Import.
 *
 * @package GatherPress\Core
 * @since 0.30.0
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Import;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Transfer;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Import.
 *
 * @coversDefaultClass \GatherPress\Core\Import
 * @group migrate
 */
class Test_Import extends Base {

	/**
	 * Coverage for setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Import::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'wp_import_post_data_raw',
				'priority' => 10,
				'callback' => array( $instance, 'prepare' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'gatherpress_import',
				'priority' => 10,
				'callback' => array( $instance, 'extend' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_import_insert_post',
				'priority' => 10,
				'callback' => array( $instance, 'note_created' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wp_import_post_meta',
				'priority' => 10,
				'callback' => array( $instance, 'keep_meta' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for setup_hooks with WXR_Importer class present.
	 *
	 * Tests that when the WXR_Importer class exists, the correct hook name is used.
	 *
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks_with_wxr_importer(): void {
		// Mock the WXR_Importer class.
		if ( ! class_exists( 'WXR_Importer' ) ) {
			// Create a mock class using eval for testing purposes.
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Required for mocking WXR_Importer class in tests.
			eval( 'class WXR_Importer {}' );
		}

		// Create a new instance to trigger setup_hooks with WXR_Importer present.
		$reflection = new \ReflectionClass( Import::class );
		$instance   = $reflection->newInstanceWithoutConstructor();

		// Call setup_hooks via reflection.
		$method = new \ReflectionMethod( Import::class, 'setup_hooks' );
		$method->setAccessible( true );
		$method->invoke( $instance );

		/*
		 * Tests: $hook_name = 'wxr_importer.pre_process.post'.
		 */
		$this->assertNotFalse(
			has_filter( 'wxr_importer.pre_process.post', array( $instance, 'prepare' ) ),
			'Should use wxr_importer.pre_process.post hook when WXR_Importer class exists.'
		);
	}

	/**
	 * Coverage for prepare.
	 *
	 * @covers ::prepare
	 *
	 * @return void
	 */
	public function test_prepare(): void {
		$instance = Import::get_instance();

		$post_data_raw = array();
		$instance->prepare( $post_data_raw );

		$this->assertFinite(
			0,
			did_action( 'gatherpress_import' ),
			'Failed to assert that the import was not prepared for non-validating post data.'
		);

		$post_data_raw = array( 'post_type' => Event::POST_TYPE );
		$instance->prepare( $post_data_raw );

		$this->assertFinite(
			1,
			did_action( 'gatherpress_import' ),
			'Failed to assert that the import was prepared for valid post data.'
		);
	}

	/**
	 * Coverage for validate.
	 *
	 * @covers ::validate
	 *
	 * @return void
	 */
	public function test_validate(): void {
		$instance = Import::get_instance();

		$post_data_raw = array();
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'validate', array( $post_data_raw ) ),
			'Failed to assert that validation fails for non-validating post data.'
		);

		$post_data_raw = array( 'post_type' => Event::POST_TYPE );
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'validate', array( $post_data_raw ) ),
			'Failed to assert that validation passes for valid post data.'
		);

		$post_data_raw = array( 'post_type' => 'post' );
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'validate', array( $post_data_raw ) ),
			'Failed to assert that validation fails for a post type without event-date support.'
		);

		$post_type = 'gp_import_custom';
		register_post_type( $post_type, array( 'supports' => array( 'title', Event::SUPPORT ) ) );

		$post_data_raw = array( 'post_type' => $post_type );
		$valid         = Utility::invoke_hidden_method( $instance, 'validate', array( $post_data_raw ) );

		unregister_post_type( $post_type );

		$this->assertTrue(
			$valid,
			'Failed to assert that validation passes for a custom post type with event-date support.'
		);
	}

	/**
	 * Coverage for extend.
	 *
	 * @covers ::extend
	 *
	 * @return void
	 */
	public function test_extend(): void {
		$instance = Import::get_instance();

		$this->assertFalse(
			has_filter( 'add_post_metadata', array( $instance, 'run' ) ),
			'Failed to assert that the "add_post_metadata" filter is not already added.'
		);

		$instance->extend();

		$this->assertSame(
			10,
			has_filter( 'add_post_metadata', array( $instance, 'run' ) ),
			'Failed to assert that the "add_post_metadata" filter was added.'
		);

		$this->assertSame(
			10,
			has_filter( 'add_comment_metadata', array( $instance, 'restore_comment' ) ),
			'Failed to assert that the "add_comment_metadata" filter was added.'
		);
	}

	/**
	 * Meta saved after the import is left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::extend
	 * @covers ::finish
	 *
	 * @return void
	 */
	public function test_finish(): void {
		$instance = Import::get_instance();

		$instance->extend();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- As the importer does.
		do_action( 'import_end' );

		$this->assertFalse( has_filter( 'add_post_metadata', array( $instance, 'run' ) ) );
		$this->assertFalse( has_filter( 'add_comment_metadata', array( $instance, 'restore_comment' ) ) );
	}

	/**
	 * A token in the file can't be used to change the imported RSVP.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_comment
	 *
	 * @return void
	 */
	public function test_restore_comment_token(): void {
		$comment_id = (int) $this->factory()->comment->create();

		Import::get_instance()->extend();
		add_comment_meta( $comment_id, '_gatherpress_rsvp_token', 'known' );
		add_comment_meta( $comment_id, 'other', 'value' );

		$this->assertSame( array( 'other' ), array_keys( get_comment_meta( $comment_id ) ) );
	}

	/**
	 * An event, occurrence or venue that is on the site already keeps its own dates and settings.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_meta
	 * @covers ::note_created
	 *
	 * @dataProvider data_keep_meta
	 *
	 * @param string   $post_type The post type.
	 * @param string[] $expected  The keys to add to a post that is here already.
	 *
	 * @return void
	 */
	public function test_keep_meta( string $post_type, array $expected ): void {
		$post_id  = $this->factory()->post->create( array( 'post_type' => $post_type ) );
		$keys     = array(
			'gatherpress_datetimes',
			'gatherpress_rule',
			'_gatherpress_private',
			'geo_latitude',
			'_thumbnail_id',
			'other',
		);
		$postmeta = array_map(
			static fn( string $key ): array => array(
				'key'   => $key,
				'value' => '1',
			),
			$keys
		);
		$kept     = static fn(): array => array_column(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- As the importer does.
			apply_filters( 'wp_import_post_meta', $postmeta, $post_id, array() ),
			'key'
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- As the importer does.
		do_action( 'wp_import_insert_post', $post_id, 1, array(), array() );

		$this->assertSame( $keys, $kept(), 'A post the import created gets everything.' );
		$this->assertSame( $expected, $kept(), 'In a second file, it is here already.' );
	}

	/**
	 * Data provider for test_keep_meta.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, string[]}>
	 */
	public function data_keep_meta(): array {
		$all = array(
			'gatherpress_datetimes',
			'gatherpress_rule',
			'_gatherpress_private',
			'geo_latitude',
			'_thumbnail_id',
			'other',
		);

		return array(
			'event'      => array( Event::POST_TYPE, array( '_thumbnail_id', 'other' ) ),
			'venue'      => array( Venue::POST_TYPE, array( '_thumbnail_id', 'other' ) ),
			'occurrence' => array( Overrides::POST_TYPE, array( 'geo_latitude', '_thumbnail_id', 'other' ) ),
			'post'       => array( 'post', $all ),
		);
	}

	/**
	 * Meta that isn't a list is passed on, and a post that couldn't be created isn't remembered.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_meta
	 * @covers ::note_created
	 *
	 * @return void
	 */
	public function test_keep_meta_unexpected(): void {
		$instance = Import::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$created  = Utility::get_hidden_property( $instance, 'created' );

		$instance->note_created( new WP_Error( 'failed' ) );

		$this->assertSame( $created, Utility::get_hidden_property( $instance, 'created' ) );
		$this->assertNull( $instance->keep_meta( null, $post_id ) );
	}

	/**
	 * An occurrence's setting is stored once, though GatherPress itself writes it while holding a lock.
	 *
	 * @since TBD
	 *
	 * @covers ::run
	 *
	 * @return void
	 */
	public function test_run_keeps_occurrence_setting_once(): void {
		$event_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$override_id = $this->factory()->post->create(
			array(
				'post_type'   => Overrides::POST_TYPE,
				'post_parent' => $event_id,
				'post_name'   => '20270111t190000',
			)
		);

		Import::get_instance()->extend();
		add_post_meta( $override_id, 'gatherpress_capacity', 7 );

		$this->assertCount( 1, get_post_meta( $override_id, 'gatherpress_capacity', false ) );
	}

	/**
	 * An imported comment is linked to its occurrence, which it keeps once the event's rules are imported.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_comment
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore_occurrence
	 *
	 * @return void
	 */
	public function test_restore_occurrence(): void {
		$link       = Occurrence_Link::get_instance();
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$link->maybe_install();
		Import::get_instance()->extend();

		add_comment_meta( $comment_id, Transfer::OCCURRENCE_META_KEY, '20270111T190000' );
		add_comment_meta( $comment_id, 'other', 'value' );

		$this->assertSame(
			array(),
			get_comment_meta( $comment_id, Transfer::OCCURRENCE_META_KEY, false ),
			'The occurrence should not be saved as comment meta.'
		);
		$this->assertSame( 'value', get_comment_meta( $comment_id, 'other', true ), 'Other meta should be saved.' );

		// The importer adds the event's dates and rules after its comments.
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2027-01-04 19:00:00',
				'datetime_end'   => '2027-01-04 20:00:00',
				'timezone'       => 'UTC',
			)
		);
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			array(
				'starts_on' => '2027-01-04',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			)
		);

		$this->assertSame( '20270104T190000', $link->first_occurrence( $post_id ) );
		$this->assertSame(
			'20270111T190000',
			$link->occurrence_of( $comment_id ),
			'The RSVP should be for its own occurrence, not the first.'
		);
	}

	/**
	 * Values that aren't an occurrence, and comments that aren't on an event, get no link.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_comment
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore_occurrence
	 *
	 * @dataProvider data_restore_occurrence_refused
	 *
	 * @param string $post_type The commented post's type.
	 * @param mixed  $value     The value in the file.
	 *
	 * @return void
	 */
	public function test_restore_occurrence_refused( string $post_type, mixed $value ): void {
		$link       = Occurrence_Link::get_instance();
		$post_id    = $this->factory()->post->create( array( 'post_type' => $post_type ) );
		$comment_id = (int) $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		$link->maybe_install();

		$this->assertFalse(
			Import::get_instance()->restore_comment( null, $comment_id, Transfer::OCCURRENCE_META_KEY, $value ),
			'The value should not be saved as comment meta.'
		);
		$this->assertSame( array(), $link->linked_occurrences( array( $comment_id ) ), 'There should be no link.' );
	}

	/**
	 * A comment that doesn't exist gets no link, and its occurrence isn't saved.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_comment
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore_occurrence
	 *
	 * @return void
	 */
	public function test_restore_occurrence_missing(): void {
		$link       = Occurrence_Link::get_instance();
		$comment_id = (int) $this->factory()->comment->create();

		wp_delete_comment( $comment_id, true );
		$link->maybe_install();

		$this->assertFalse(
			Import::get_instance()->restore_comment(
				null,
				$comment_id,
				Transfer::OCCURRENCE_META_KEY,
				'20270111T190000'
			)
		);
		$this->assertSame( array(), $link->linked_occurrences( array( $comment_id ) ) );
	}

	/**
	 * A comment keeps its occurrence as meta when the link can't be saved.
	 *
	 * @since TBD
	 *
	 * @covers ::restore_comment
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore
	 * @covers \GatherPress\Core\Rsvp\Transfer::restore_occurrence
	 *
	 * @dataProvider data_restore_occurrence_failed
	 *
	 * @param bool $is_ready Whether the links' table exists.
	 *
	 * @return void
	 */
	public function test_restore_occurrence_failed( bool $is_ready ): void {
		global $wpdb;

		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = (int) $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$refuse     = static fn( string $query ): string => str_starts_with( $query, 'REPLACE INTO' )
			? 'REPLACE INTO gatherpress_no_such_table VALUES (1)'
			: $query;

		Occurrence_Link::get_instance()->maybe_install();
		Import::get_instance()->extend();

		if ( $is_ready ) {
			add_filter( 'query', $refuse );
		} else {
			delete_option( Occurrence_Link::SCHEMA_OPTION );
		}

		$suppressed = $wpdb->suppress_errors();

		add_comment_meta( $comment_id, Transfer::OCCURRENCE_META_KEY, '20270111T190000' );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $refuse );

		$this->assertSame(
			'20270111T190000',
			get_comment_meta( $comment_id, Transfer::OCCURRENCE_META_KEY, true )
		);
	}

	/**
	 * Data provider for test_restore_occurrence_failed.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{bool}>
	 */
	public static function data_restore_occurrence_failed(): array {
		return array(
			'the write fails'        => array( true ),
			'the table is not there' => array( false ),
		);
	}

	/**
	 * Data provider for test_restore_occurrence_refused.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, mixed}>
	 */
	public static function data_restore_occurrence_refused(): array {
		return array(
			'not a date'      => array( Event::POST_TYPE, 'tomorrow' ),
			'a trailing line' => array( Event::POST_TYPE, "20270111T190000\n" ),
			'not a string'    => array( Event::POST_TYPE, array( '20270111T190000' ) ),
			'not on an event' => array( 'post', '20270111T190000' ),
		);
	}

	/**
	 * Coverage for run.
	 *
	 * @covers ::run
	 *
	 * @return void
	 */
	public function test_run(): void {
		$instance = Import::get_instance();

		// Defined for readability,
		// parameters are unrelated to the method under test.
		$check      = true;
		$object_id  = 0;
		$meta_value = 'data';
		$unique     = true;

		foreach ( array( null, false, 42 ) as $answer ) {
			$this->assertSame(
				$answer,
				$instance->run( $answer, $object_id, 'unit-test', $meta_value ),
				'Failed to assert that the import leaves the answer for other post_meta keys as it was.'
			);
		}

		$this->assertFalse(
			$instance->run( $check, $object_id, 'gatherpress_datetimes', $meta_value, $unique ),
			'Failed to assert that the import would run for existing, valid post_meta keys.'
		);
	}

	/**
	 * Coverage for run method when import_callback is not set or not callable.
	 *
	 * Tests that the method returns `$check` when a pseudopostmeta entry
	 * exists but has no import_callback or a non-callable callback.
	 *
	 * @covers ::run
	 *
	 * @return void
	 */
	public function test_run_with_no_import_callback(): void {
		$instance = Import::get_instance();

		// Add a filter to add a pseudopostmeta without import_callback.
		$filter = static function ( $pseudopostmetas ) {
			$pseudopostmetas['test_meta_no_callback'] = array(
				'export_callback' => '__return_empty_string',
			);
			return $pseudopostmetas;
		};
		add_filter( 'gatherpress_pseudo_post_metas', $filter );

		// Defined for readability.
		$check      = true;
		$object_id  = 123;
		$meta_value = 'test_data';
		$unique     = true;

		// Tests: return $check; (when import_callback is not set).
		$result = $instance->run( $check, $object_id, 'test_meta_no_callback', $meta_value, $unique );

		$this->assertTrue(
			$result,
			'Should return $check when import_callback is not set.'
		);

		remove_filter( 'gatherpress_pseudo_post_metas', $filter );

		// Test with non-callable import_callback.
		$filter_noncallable = static function ( $pseudopostmetas ) {
			$pseudopostmetas['test_meta_noncallable'] = array(
				'import_callback' => 'this_function_does_not_exist',
			);
			return $pseudopostmetas;
		};
		add_filter( 'gatherpress_pseudo_post_metas', $filter_noncallable );

		// Tests: return $check; (when import_callback is not callable).
		$result = $instance->run( $check, $object_id, 'test_meta_noncallable', $meta_value, $unique );

		$this->assertTrue(
			$result,
			'Should return $check when import_callback is not callable.'
		);

		remove_filter( 'gatherpress_pseudo_post_metas', $filter_noncallable );
	}

	/**
	 * Coverage for datetimes_callback.
	 *
	 * @covers ::datetimes_callback
	 *
	 * @return void
	 */
	public function test_datetimes_callback(): void {
		$instance = Import::get_instance();

		$post  = $this->mock->post(
			array(
				'post_title'   => 'Unit Test Event',
				'post_type'    => 'gatherpress_event',
				'post_content' => 'Unit Test description.',
			)
		)->get();
		$event = new Event( $post->ID );

		$instance->datetimes_callback( $post->ID, 0 );
		$this->assertSame(
			array(
				'datetime_start'     => '',
				'datetime_start_gmt' => '',
				'datetime_end'       => '',
				'datetime_end_gmt'   => '',
				'timezone'           => '+00:00',
			),
			$event->get_datetime()
		);

		$meta_data_value = array(
			'post_id'        => $post->ID,
			'datetime_start' => '2020-05-11 15:00:00',
			'datetime_end'   => '2020-05-12 17:00:00',
			'timezone'       => 'America/New_York',
		);
		$instance->datetimes_callback( $post->ID, $meta_data_value );

		// Create new Event instance to get fresh data after datetime save.
		$event = new Event( $post->ID );

		$expect = array(
			'datetime_start'     => '2020-05-11 15:00:00',
			'datetime_start_gmt' => '2020-05-11 19:00:00',
			'datetime_end'       => '2020-05-12 17:00:00',
			'datetime_end_gmt'   => '2020-05-12 21:00:00',
			'timezone'           => 'America/New_York',
		);

		$this->assertSame(
			$expect,
			$event->get_datetime()
		);
	}
}
