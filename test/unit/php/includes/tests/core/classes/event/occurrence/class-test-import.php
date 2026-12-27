<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Import.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Import;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Import.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Import
 */
class Test_Import extends Base {

	/**
	 * Forget the events an earlier test imported.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Import::get_instance(), 'events', array() );

		parent::tear_down();
	}

	/**
	 * An override as an import creates it.
	 *
	 * @since TBD
	 *
	 * @param int    $series The event post ID.
	 * @param string $slug   The override's slug.
	 *
	 * @return int The override's post ID.
	 */
	protected function override( int $series, string $slug ): int {
		return $this->factory()->post->create(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => Occurrence_Overrides::STATUS,
				'post_parent' => $series,
				'post_name'   => $slug,
				'post_title'  => '',
				'post_date'   => '2026-12-01 10:00:00',
			)
		);
	}

	/**
	 * What the importer is told about a post in the file, having matched one on the site.
	 *
	 * @since TBD
	 *
	 * @param int                  $existing The post the importer matched, or 0.
	 * @param array<string, mixed> $post     The post in the file.
	 *
	 * @return mixed The post it takes the one in the file for, or 0.
	 */
	protected function matched( int $existing, array $post ): mixed {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
		return apply_filters( 'wp_import_existing_post', $existing, $post );
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Import::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'wp_import_posts',
					'priority' => 10,
					'callback' => array( $instance, 'events_first' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_import_post_data_raw',
					'priority' => 10,
					'callback' => array( $instance, 'skip_without_event' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_import_existing_post',
					'priority' => PHP_INT_MAX,
					'callback' => array( $instance, 'match' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_import_post_data_processed',
					'priority' => 10,
					'callback' => array( $instance, 'attach' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'wp_import_insert_post',
					'priority' => 10,
					'callback' => array( $instance, 'remember' ),
				),
			),
			$instance
		);
	}

	/**
	 * Two untitled overrides made in the same second stay two, whether their event is new here or not.
	 *
	 * @since TBD
	 *
	 * @covers ::match
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_match(): void {
		$series  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$first   = $this->override( $series, '20990105t190000' );
		$event   = array(
			'post_id'   => 71,
			'post_type' => Event::POST_TYPE,
		);
		$in_file = static fn( string $slug, int $event_id = 71 ): array => array(
			'post_id'     => 72,
			'post_type'   => Occurrence_Overrides::POST_TYPE,
			'post_name'   => $slug,
			'post_parent' => $event_id,
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
		do_action( 'wp_import_insert_post', $series, 71, array(), $event );

		$this->assertSame( 0, $this->matched( $first, $in_file( '20990112t190000' ) ), 'Another occurrence is new.' );
		$this->assertSame(
			$first,
			$this->matched( 0, $in_file( '20990105t190000' ) ),
			'An occurrence keeps the override it has, whatever its title and date.'
		);

		Utility::set_and_get_hidden_property( Import::get_instance(), 'events', array() );
		$this->assertSame( $series, $this->matched( $series, $event ), 'An event is matched by the importer.' );
		$this->assertSame( 0, $this->matched( $first, $in_file( '20990112t190000' ) ), 'Its overrides follow it.' );

		$other = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->matched( $other, array_merge( $event, array( 'post_id' => 81 ) ) );
		$this->assertSame(
			0,
			$this->matched( $first, $in_file( '20990105t190000', 81 ) ),
			'The same date of another event is new.'
		);
	}

	/**
	 * Overrides are imported after their events, wherever the file has them.
	 *
	 * @since TBD
	 *
	 * @covers ::events_first
	 *
	 * @return void
	 */
	public function test_events_first(): void {
		$post  = static fn( int $id, string $type ): array => array(
			'post_id'   => $id,
			'post_type' => $type,
		);
		$posts = array(
			$post( 3, Occurrence_Overrides::POST_TYPE ),
			$post( 1, 'page' ),
			$post( 4, Occurrence_Overrides::POST_TYPE ),
			$post( 2, 'zz_meetup' ),
		);

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
		$sorted = apply_filters( 'wp_import_posts', $posts );

		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $sorted, 'post_id' ) );
		$this->assertNull( Import::get_instance()->events_first( null ), 'Anything but a list is left alone.' );
	}

	/**
	 * An override whose event isn't in the file is matched only to one of the event with that ID, made at the same
	 * moment, and never to another event's.
	 *
	 * @since TBD
	 *
	 * @covers ::match
	 * @covers ::series_id
	 *
	 * @return void
	 */
	public function test_match_without_its_event(): void {
		$series  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$first   = $this->override( $series, '20990105t190000' );
		$in_file = static fn( int $parent_id, string $slug, string $date = '2026-12-01 10:00:00' ): array => array(
			'post_type'   => Occurrence_Overrides::POST_TYPE,
			'post_name'   => $slug,
			'post_parent' => $parent_id,
			'post_date'   => $date,
			'guid'        => home_url( '/?p=1' ),
		);

		$this->assertSame( $first, $this->matched( $first, $in_file( $series, '20990105t190000' ) ) );
		$this->assertSame( 0, $this->matched( $first, $in_file( $other, '20990105t190000' ) ), 'Another event.' );
		$this->assertSame( 0, $this->matched( $first, $in_file( $series, '20990112t190000' ) ), 'Another occurrence.' );
		$this->assertSame(
			0,
			$this->matched( 0, $in_file( $series, '20990105t190000', '2025-01-01 10:00:00' ) ),
			'The occurrence has been given other changes.'
		);
		$this->assertSame( 0, $this->matched( $first, array( 'post_type' => Occurrence_Overrides::POST_TYPE ) ) );
	}

	/**
	 * An override whose event isn't in the file goes to the event with that ID, if it has the occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::attach
	 * @covers ::series_id
	 *
	 * @return void
	 */
	public function test_attach(): void {
		$instance = Import::get_instance();
		$series   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page     = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$parent   = static function ( int $parent_id, string $slug, string $type = '' ): int {
			$post = array(
				'post_type'   => $type ? $type : Occurrence_Overrides::POST_TYPE,
				'post_name'   => $slug,
				'post_parent' => $parent_id,
				'post_date'   => '2026-12-01 10:00:00',
				'guid'        => home_url( '/?p=1' ),
			);

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
			$postdata = apply_filters( 'wp_import_post_data_processed', array( 'post_parent' => 0 ), $post );

			return $postdata['post_parent'];
		};

		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'timezone'  => 'UTC',
					'times'     => array( '19:00' ),
					'duration'  => 60,
				),
			)
		);

		$this->assertSame( $series, $parent( $series, '20990112t190000' ) );
		$this->assertSame( 0, $parent( $series, '20990113t190000' ), 'The event has no such occurrence.' );
		$this->assertSame( 0, $parent( $page, '20990112t190000' ), 'Not an event.' );
		$this->assertSame( 0, $parent( 0, '20990112t190000' ), 'No event.' );
		$this->assertSame( 0, $parent( $series, '20990112t190000', 'page' ), 'Other posts are left alone.' );
		$this->assertNull( $instance->attach( null, array( 'post_type' => Occurrence_Overrides::POST_TYPE ) ) );

		$instance->remember( $series, 71, array(), array( 'post_type' => Event::POST_TYPE ) );
		$this->assertSame( $series, $parent( 71, '20990112t190000' ), 'The event in the file.' );
	}

	/**
	 * An override made on another site is never taken for one of an event here with the same ID.
	 *
	 * @since TBD
	 *
	 * @covers ::is_from_here
	 * @covers ::series_id
	 *
	 * @return void
	 */
	public function test_is_from_here(): void {
		$series    = $this->factory()->post->create(
			array(
				'post_type' => Event::POST_TYPE,
				'guid'      => 'https://old.example.test/event/huddle/',
			)
		);
		$override  = $this->override( $series, '20990105t190000' );
		$from_here = static fn( array $post ): bool => Utility::invoke_hidden_method(
			Import::get_instance(),
			'is_from_here',
			array( $post, $series )
		);
		$in_file   = array(
			'post_type'   => Occurrence_Overrides::POST_TYPE,
			'post_name'   => '20990105t190000',
			'post_parent' => $series,
			'post_date'   => '2026-12-01 10:00:00',
			'guid'        => 'https://other.example.test/?p=1',
		);

		$this->assertTrue( $from_here( array( 'guid' => home_url( '/event/huddle/20990105T190000/' ) ) ) );
		$this->assertTrue(
			$from_here( array( 'guid' => 'http://OLD.example.test/?p=1' ) ),
			'The site had another address when both were made.'
		);
		$this->assertFalse( $from_here( array( 'guid' => 'https://old.example.test:8080/?p=1' ) ), 'Another port.' );
		$this->assertFalse( $from_here( array( 'guid' => 'not an address' ) ) );
		$this->assertFalse( $from_here( array() ) );

		$this->assertSame( 0, $this->matched( 0, $in_file ), 'Another site.' );
		$in_file['guid'] = home_url( '/?p=1' );
		$this->assertSame( $override, $this->matched( 0, $in_file ), 'This site.' );
	}

	/**
	 * An override that belongs to no event here is left out, and the importer's output says so.
	 *
	 * @since TBD
	 *
	 * @covers ::skip_without_event
	 *
	 * @return void
	 */
	public function test_skip_without_event(): void {
		$instance = Import::get_instance();
		$series   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$post     = array(
			'post_type'   => Occurrence_Overrides::POST_TYPE,
			'post_name'   => '20990105t190000',
			'post_parent' => $series,
			'post_date'   => '2026-12-01 10:00:00',
			'status'      => Occurrence_Overrides::STATUS,
			'guid'        => home_url( '/?p=1' ),
		);
		$page     = array( 'post_type' => 'page' );

		$skipped = '';
		$output  = Utility::buffer_and_return(
			static function () use ( $instance, $post, &$skipped ): void {
				$skipped = $instance->skip_without_event( $post )['status'];
			}
		);

		$this->assertSame( 'auto-draft', $skipped );
		$this->assertStringContainsString( '20990105T190000', $output );

		$this->override( $series, '20990105t190000' );
		$this->expectOutputString( '' );
		$this->assertSame( $post, $instance->skip_without_event( $post ), 'Its event is here.' );
		$this->assertSame( $page, $instance->skip_without_event( $page ) );
		$this->assertNull( $instance->skip_without_event( null ) );
	}

	/**
	 * Only events that were created or matched are remembered.
	 *
	 * @since TBD
	 *
	 * @covers ::match
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_remember(): void {
		$instance = Import::get_instance();
		$page     = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$events   = static fn(): array => Utility::get_hidden_property( $instance, 'events' );

		$instance->remember( new WP_Error( 'failed' ), 71, array(), array( 'post_type' => Event::POST_TYPE ) );
		$instance->remember( $page, 72, array(), array( 'post_type' => 'page' ) );
		$instance->remember( 5, 73, array(), array() );
		$this->matched( 0, array( 'post_type' => Event::POST_TYPE ) );
		$this->matched( $page, array( 'post_type' => Event::POST_TYPE ) );
		$this->assertSame( array(), $events() );

		$instance->remember( 5, 74, array(), array( 'post_type' => Event::POST_TYPE ) );
		$this->assertSame( array( 74 => 5 ), $events() );
	}
}
