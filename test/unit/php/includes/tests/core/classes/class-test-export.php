<?php
/**
 * Class handles unit tests for GatherPress\Core\Export.
 *
 * @package GatherPress\Core
 * @since 0.30.0
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Export;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Export.
 *
 * @coversDefaultClass \GatherPress\Core\Export
 * @group migrate
 */
class Test_Export extends Base {

	/**
	 * Coverage for setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Export::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'export_wp',
				'priority' => 10,
				'callback' => array( $instance, 'export' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for export.
	 *
	 * @covers ::export
	 *
	 * @return void
	 */
	public function test_export(): void {
		$instance = Export::get_instance();

		$this->assertFalse(
			has_action( 'the_post', array( $instance, 'prepare' ) ),
			'Failed to assert that the "the_post" action is not already added.'
		);
		$this->assertFalse(
			has_filter( 'wxr_export_skip_postmeta', array( $instance, 'extend' ) ),
			'Failed to assert that the "wxr_export_skip_postmeta" filter is not already added.'
		);
		$this->assertFalse(
			has_filter( 'wxr_export_skip_commentmeta', array( $instance, 'remove_comment_meta' ) ),
			'Failed to assert that the "wxr_export_skip_commentmeta" filter is not already added.'
		);

		// Left behind by an export that was interrupted.
		$comment_id = $this->factory()->comment->create();
		add_comment_meta( $comment_id, Occurrence_Link::EXPORT_META, '20270104T190000' );

		$instance->export();

		$this->assertSame(
			array(),
			get_comment_meta( $comment_id, Occurrence_Link::EXPORT_META, false ),
			'Failed to assert that an interrupted export\'s comment meta was removed.'
		);

		$this->assertSame(
			10,
			has_action( 'the_post', array( $instance, 'prepare' ) ),
			'Failed to assert that the "the_post" action was added.'
		);

		$this->assertSame(
			10,
			has_filter( 'wxr_export_skip_postmeta', array( $instance, 'extend' ) ),
			'Failed to assert that the "wxr_export_skip_postmeta" filter was added.'
		);

		$this->assertSame(
			10,
			has_filter( 'wxr_export_skip_commentmeta', array( $instance, 'remove_comment_meta' ) ),
			'Failed to assert that the "wxr_export_skip_commentmeta" filter was added.'
		);
	}

	/**
	 * A repeating event's comments have their occurrences as meta while the event is exported.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare
	 * @covers ::remove_comment_meta
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::add_export_meta
	 *
	 * @return void
	 */
	public function test_comment_occurrences(): void {
		global $wpdb;

		$instance = Export::get_instance();
		$link     = Occurrence_Link::get_instance();
		$post_id  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment  = fn( array $args ): int => (int) $this->factory()->comment->create(
			array( 'comment_post_ID' => $post_id ) + $args
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = static fn(): array => $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE meta_key = %s ORDER BY comment_id',
				$wpdb->commentmeta,
				Occurrence_Link::EXPORT_META
			)
		);

		$link->maybe_install();

		$rsvp     = $comment( array( 'comment_type' => Rsvp::COMMENT_TYPE ) );
		$ordinary = $comment( array() );
		$spam     = $comment( array( 'comment_approved' => 'spam' ) );

		// Without a row, so it's the first occurrence's.
		$comment( array( 'comment_type' => Rsvp::COMMENT_TYPE ) );

		$link->link( $rsvp, $post_id, '20270111T190000' );
		$link->link( $ordinary, $post_id, '20270118T190000' );
		$link->link( $spam, $post_id, '20270118T190000' );

		$instance->prepare( get_post( $post_id ) );
		$this->assertSame( array(), $rows(), 'An event that does not repeat has no occurrences to export.' );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2027-01-04',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$link->unlink( $rsvp );
		$link->link( $rsvp, $post_id, '20270111T190000' );
		$link->link( $ordinary, $post_id, '20270118T190000' );
		$link->link( $spam, $post_id, '20270118T190000' );

		$instance->prepare( get_post( $post_id ) );

		$exported = array_column( $rows(), 'meta_value', 'comment_id' );

		$this->assertSame( '20270111T190000', $exported[ $rsvp ] ?? '', 'An RSVP should have its occurrence.' );
		$this->assertSame( '20270118T190000', $exported[ $ordinary ] ?? '', 'So should any other comment.' );
		$this->assertArrayNotHasKey( $spam, $exported, 'Spam is not exported, so its meta would stay behind.' );

		foreach ( $rows() as $meta ) {
			$this->assertFalse(
				$instance->remove_comment_meta( false, $meta->meta_key, $meta ),
				'The occurrence should be exported.'
			);
		}

		$this->assertSame( array(), $rows(), 'Nothing should stay behind once it is exported.' );

		add_comment_meta( $rsvp, 'other', 'value' );

		$other = (object) array( 'meta_id' => (int) $wpdb->insert_id );

		$this->assertTrue( $instance->remove_comment_meta( true, 'other', $other ), 'Other meta is left as it was.' );
		$this->assertSame( 'value', get_comment_meta( $rsvp, 'other', true ), 'Other meta should not be removed.' );

		delete_post_meta( $post_id, Export::POST_META );
	}

	/**
	 * Coverage for prepare.
	 *
	 * @covers ::prepare
	 *
	 * @return void
	 */
	public function test_prepare(): void {
		$instance = Export::get_instance();
		$post     = $this->mock->post()->get();

		$this->assertEmpty(
			get_post_meta( $post->ID, Export::POST_META, true ),
			'Failed to assert the post meta "gatherpress_extend_export" didn\'t exist yet.'
		);

		// Run method under test with a post.
		$instance->prepare( $post );

		$this->assertEmpty(
			get_post_meta( $post->ID, Export::POST_META, true ),
			'Failed to assert the post meta "gatherpress_extend_export" wasn\'t saved for a regular post.'
		);

		$post = $this->mock->post(
			array(
				'post_title'   => 'Unit Test Event',
				'post_type'    => 'gatherpress_event',
				'post_content' => 'Unit Test description.',
			)
		)->get();

		// Run method under test with a gatherpress_event.
		$instance->prepare( $post );

		$this->assertSame(
			'1',
			get_post_meta( $post->ID, Export::POST_META, true ),
			'Failed to assert the post meta "gatherpress_extend_export" was saved.'
		);

		// Clean up for later tests.
		delete_post_meta( $post->ID, Export::POST_META );
	}

	/**
	 * Coverage for extend.
	 *
	 * @covers ::extend
	 *
	 * @return void
	 */
	public function test_extend(): void {
		$instance = Export::get_instance();

		$post_id  = $this->mock->post()->get()->post_id;
		$meta_key = '';
		$meta     = (object) array(
			'post_id' => $post_id,
		);
		$this->assertTrue(
			$instance->extend( true, $meta_key, $meta ),
			'Failed to assert the method accepts whether to "skip" saving the current post meta, '
			. 'independent from the data to save.'
		);
		$this->assertFalse(
			$instance->extend( false, $meta_key, $meta ),
			'Failed to assert the method accepts whether to "skip" saving the current post meta, '
			. 'independent from the data to save.'
		);

		$skip     = false;
		$meta_key = Export::POST_META;

		$this->assertSame(
			'gatherpress_extend_export',
			$meta_key,
			'Failed to assert the post meta key hasn\'t changed.'
		);

		// Add temporary marker.
		add_post_meta( $post_id, $meta_key, 'temp-unit-test' );

		$this->assertTrue(
			$instance->extend( $skip, $meta_key, $meta ),
			'Failed to assert the method returns true, even with false given, because the "meta_key" matches.'
		);
		$this->assertFalse(
			get_post_meta( $post_id, $meta_key, true ),
			'Failed to assert the temporary marker was deleted from post meta.'
		);
	}

	/**
	 * Coverage for run & render.
	 *
	 * @covers ::run
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_run_and_render(): void {
		$export = Export::get_instance();
		$post   = $this->mock->post(
			array(
				'post_title'   => 'Unit Test Event',
				'post_type'    => 'gatherpress_event',
				'post_content' => 'Unit Test description.',
			)
		)->get();
		$event  = new Event( $post->ID );
		$params = array(
			'datetime_start' => '2020-05-11 15:00:00',
			'datetime_end'   => '2020-05-12 17:00:00',
			'timezone'       => 'America/New_York',
		);
		$event->save_datetimes( $params );

		if ( ! function_exists( 'export_wp' ) ) {
			require_once ABSPATH . 'wp-admin/includes/export.php';
		}

		$output = Utility::buffer_and_return( 'export_wp', array( array( 'content' => 'gatherpress_event' ) ) );

		$this->assertStringContainsString( '<wp:post_name><![CDATA[unit-test-event]]></wp:post_name>', $output );
		$this->assertStringContainsString( '<wp:post_type><![CDATA[gatherpress_event]]></wp:post_type>', $output );

		$this->assertStringContainsString(
			'<wp:meta_key><![CDATA[gatherpress_datetime_start]]></wp:meta_key>',
			$output
		);
		$this->assertStringContainsString( '<wp:meta_value><![CDATA[2020-05-11 15:00:00]]></wp:meta_value>', $output );

		$this->assertStringContainsString( '<wp:meta_key><![CDATA[gatherpress_datetime_end]]></wp:meta_key>', $output );
		$this->assertStringContainsString( '<wp:meta_value><![CDATA[2020-05-12 17:00:00]]></wp:meta_value>', $output );

		$this->assertStringContainsString( '<wp:meta_key><![CDATA[gatherpress_datetimes]]></wp:meta_key>', $output );
		// phpcs:ignore Generic.Files.LineLength.TooLong
		$this->assertStringContainsString( '<wp:meta_value><![CDATA[a:5:{s:14:"datetime_start";s:19:"2020-05-11 15:00:00";s:18:"datetime_start_gmt";s:19:"2020-05-11 19:00:00";s:12:"datetime_end";s:19:"2020-05-12 17:00:00";s:16:"datetime_end_gmt";s:19:"2020-05-12 21:00:00";s:8:"timezone";s:16:"America/New_York";}]]></wp:meta_value>', $output );
	}

	/**
	 * Coverage for datetime_callback method.
	 *
	 * @covers ::datetimes_callback
	 *
	 * @return void
	 */
	public function test_datetime_callback(): void {
		$export = Export::get_instance();
		$post   = $this->mock->post(
			array(
				'post_title'   => 'Unit Test Event',
				'post_type'    => 'gatherpress_event',
				'post_content' => 'Unit Test description.',
			)
		)->get();
		$event  = new Event( $post->ID );

		$event->save_datetimes(
			array(
				'datetime_start' => '2020-05-11 15:00:00',
				'datetime_end'   => '2020-05-11 17:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		// phpcs:ignore Generic.Files.LineLength.TooLong
		$datetimes_data = 'a:5:{s:14:"datetime_start";s:19:"2020-05-11 15:00:00";s:18:"datetime_start_gmt";s:19:"2020-05-11 19:00:00";s:12:"datetime_end";s:19:"2020-05-11 17:00:00";s:16:"datetime_end_gmt";s:19:"2020-05-11 21:00:00";s:8:"timezone";s:16:"America/New_York";}';

		$this->assertSame(
			$datetimes_data,
			$export->datetimes_callback( $post ),
			'Failed to assert that datetimes data matches'
		);

		// A later date of the event is current, as in a loop of each date.
		$previous = Current_Occurrence::get_instance()->replace(
			$post->ID,
			array(
				'recurrence_id'      => '20200518T150000',
				'datetime_start'     => '2020-05-18 15:00:00',
				'datetime_start_gmt' => '2020-05-18 19:00:00',
				'datetime_end'       => '2020-05-18 17:00:00',
				'datetime_end_gmt'   => '2020-05-18 21:00:00',
				'timezone'           => 'America/New_York',
			)
		);

		try {
			$this->assertSame(
				$datetimes_data,
				$export->datetimes_callback( $post ),
				'The saved dates, not the current one.'
			);
		} finally {
			Current_Occurrence::get_instance()->replace( $post->ID, $previous );
		}
	}

	/**
	 * Coverage for render method early return conditions.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_early_return_conditions(): void {
		$export = Export::get_instance();
		$post   = $this->mock->post(
			array(
				'post_title'   => 'Unit Test Event',
				'post_type'    => 'gatherpress_event',
				'post_content' => 'Unit Test description.',
			)
		)->get();

		// Test when export_callback is not set.
		ob_start();
		$export->render( array(), 'test_key', $post );
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Failed to assert that render produces no output when export_callback is not set.'
		);

		// Test when export_callback is not callable.
		ob_start();
		$export->render(
			array(
				'export_callback' => 'nonexistent_function_name',
			),
			'test_key',
			$post
		);
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Failed to assert that render produces no output when export_callback is not callable.'
		);
	}
}
