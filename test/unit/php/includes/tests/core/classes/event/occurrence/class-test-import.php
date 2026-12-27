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
					'name'     => 'wp_import_existing_post',
					'priority' => PHP_INT_MAX,
					'callback' => array( $instance, 'match' ),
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
	 * An override whose event isn't in the file is matched by the importer, but only to one with the same key.
	 *
	 * @since TBD
	 *
	 * @covers ::match
	 *
	 * @return void
	 */
	public function test_match_without_its_event(): void {
		$series  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$first   = $this->override( $series, '20990105t190000' );
		$in_file = static fn( string $slug ): array => array(
			'post_type' => Occurrence_Overrides::POST_TYPE,
			'post_name' => $slug,
		);

		$this->assertSame( $first, $this->matched( $first, $in_file( '20990105t190000' ) ) );
		$this->assertSame( 0, $this->matched( $first, $in_file( '20990112t190000' ) ) );
		$this->assertSame( 0, $this->matched( 0, $in_file( '20990105t190000' ) ) );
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
