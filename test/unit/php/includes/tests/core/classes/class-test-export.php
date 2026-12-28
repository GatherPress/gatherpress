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
			has_filter( 'wxr_export_skip_commentmeta', array( $instance, 'name_comment_meta' ) ),
			'Failed to assert that the "wxr_export_skip_commentmeta" filter is not already added.'
		);

		$comment_id = $this->factory()->comment->create();
		$abandoned  = Export::COMMENT_META_PREFIX . ( time() - DAY_IN_SECONDS - 1 ) . '_abandoned';
		$running    = Export::COMMENT_META_PREFIX . ( time() - HOUR_IN_SECONDS ) . '_running';

		add_comment_meta( $comment_id, $abandoned, '20270104T190000' );
		add_comment_meta( $comment_id, $running, '20270104T190000' );
		add_comment_meta( $comment_id, Occurrence_Link::EXPORT_META, '20270104T190000' );

		$instance->export();

		$this->assertSame(
			array( $running, Occurrence_Link::EXPORT_META ),
			array_keys( get_comment_meta( $comment_id ) ),
			'Only the meta of an export that ended long ago should be removed.'
		);

		$key = Utility::get_hidden_property( $instance, 'comment_meta_key' );

		$instance->export();

		$this->assertStringStartsWith( Export::COMMENT_META_PREFIX . time(), $key );
		$this->assertNotSame(
			$key,
			Utility::get_hidden_property( $instance, 'comment_meta_key' ),
			'Two exports in the same second should not share a key.'
		);

		$this->assertSame(
			10,
			has_action( 'shutdown', array( $instance, 'remove_comment_meta' ) ),
			'Failed to assert that the "shutdown" action was added.'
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
			has_filter( 'wxr_export_skip_commentmeta', array( $instance, 'name_comment_meta' ) ),
			'Failed to assert that the "wxr_export_skip_commentmeta" filter was added.'
		);
	}

	/**
	 * Create a weekly event with comments on later occurrences, and an RSVP without a row.
	 *
	 * @since TBD
	 *
	 * @return array{post_id: int, rsvp: int, ordinary: int, spam: int, unlinked: int} The post ID and comment IDs.
	 */
	private function create_repeating_event(): array {
		$link    = Occurrence_Link::get_instance();
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment = fn( array $args ): int => (int) $this->factory()->comment->create(
			array( 'comment_post_ID' => $post_id ) + $args
		);

		$link->maybe_install();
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

		$event = array(
			'post_id'  => $post_id,
			'rsvp'     => $comment( array( 'comment_type' => Rsvp::COMMENT_TYPE ) ),
			'ordinary' => $comment( array() ),
			'spam'     => $comment( array( 'comment_approved' => 'spam' ) ),
			'unlinked' => $comment( array( 'comment_type' => Rsvp::COMMENT_TYPE ) ),
		);

		$link->link( $event['rsvp'], $post_id, '20270111T190000' );
		$link->link( $event['ordinary'], $post_id, '20270118T190000' );
		$link->link( $event['spam'], $post_id, '20270125T190000' );
		$link->unlink( $event['unlinked'] );

		return $event;
	}

	/**
	 * The temporary comment meta in the database, as each comment's occurrence.
	 *
	 * @since TBD
	 *
	 * @return array<int|string, string> The occurrences, by comment ID.
	 */
	private function temporary_comment_meta(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT comment_id, meta_value FROM %i WHERE meta_key LIKE %s ORDER BY comment_id',
				$wpdb->commentmeta,
				$wpdb->esc_like( Export::COMMENT_META_PREFIX ) . '%'
			)
		);

		return array_column( $rows, 'meta_value', 'comment_id' );
	}

	/**
	 * A repeating event's comments have their occurrences as meta only while the event is exported.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare
	 * @covers ::remove_comment_meta
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::add_export_meta
	 *
	 * @return void
	 */
	public function test_prepare_comment_meta(): void {
		$instance = Export::get_instance();
		$event    = $this->create_repeating_event();
		$once     = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment  = (int) $this->factory()->comment->create( array( 'comment_post_ID' => $once ) );

		Occurrence_Link::get_instance()->link( $comment, $once, '20270111T190000' );
		$instance->export();
		$instance->prepare( get_post( $event['post_id'] ) );

		$this->assertSame(
			array(
				$event['rsvp']     => '20270111T190000',
				$event['ordinary'] => '20270118T190000',
			),
			$this->temporary_comment_meta(),
			'Linked comments should have their occurrence, except spam, which is not exported.'
		);

		$instance->prepare( get_post( $once ) );

		$this->assertSame(
			array(),
			$this->temporary_comment_meta(),
			'The next event should remove it, and one that does not repeat should add none.'
		);

		$instance->prepare( get_post( $event['post_id'] ) );
		$instance->remove_comment_meta();

		$this->assertSame( array(), $this->temporary_comment_meta(), 'Nothing should stay after the last event.' );
	}

	/**
	 * Only this export's comment meta gets the name an import reads.
	 *
	 * @since TBD
	 *
	 * @covers ::name_comment_meta
	 *
	 * @return void
	 */
	public function test_name_comment_meta(): void {
		$instance = Export::get_instance();

		$instance->export();

		$own    = Utility::get_hidden_property( $instance, 'comment_meta_key' );
		$others = Export::COMMENT_META_PREFIX . time() . '_other';
		$name   = static function ( mixed $skip, ?string $meta_key ) use ( $instance ): array {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$meta = (object) array( 'meta_key' => $meta_key );

			return array( $instance->name_comment_meta( $skip, $meta_key, $meta ), $meta->meta_key );
		};

		$this->assertSame( array( false, Occurrence_Link::EXPORT_META ), $name( false, $own ) );
		$this->assertSame( array( true, $others ), $name( false, $others ), 'Another export\'s meta is left out.' );
		$this->assertSame( array( false, 'other' ), $name( false, 'other' ), 'Other meta is left as it was.' );
		$this->assertSame( array( true, 'other' ), $name( true, 'other' ), 'It can still be skipped.' );
		$this->assertSame( array( false, null ), $name( false, null ), 'The database allows a key to be null.' );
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
	 * Also exports a repeating event's comments while another export runs, since WordPress's
	 * `export_wp()` declares functions and so can run only once per process.
	 *
	 * @covers ::run
	 * @covers ::render
	 * @covers ::name_comment_meta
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

		$repeating = $this->create_repeating_event();
		$running   = Export::COMMENT_META_PREFIX . time() . '_running';

		add_comment_meta( $repeating['rsvp'], $running, '20270201T190000' );
		add_comment_meta( $repeating['rsvp'], 'other', 'value' );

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

		preg_match_all( '#<wp:comment>.*?</wp:comment>#s', $output, $comments );

		$occurrences = array();

		foreach ( $comments[0] as $comment ) {
			preg_match( '#<wp:comment_id>(\d+)</wp:comment_id>#', $comment, $id );
			preg_match_all(
				'#<wp:meta_key><!\[CDATA\[' . Occurrence_Link::EXPORT_META
					. '\]\]></wp:meta_key>\s*<wp:meta_value><!\[CDATA\[(.*?)\]\]></wp:meta_value>#',
				$comment,
				$values
			);

			$occurrences[ (int) $id[1] ] = $values[1];
		}

		$this->assertSame(
			array(
				$repeating['rsvp']     => array( '20270111T190000' ),
				$repeating['ordinary'] => array( '20270118T190000' ),
				$repeating['unlinked'] => array(),
			),
			$occurrences,
			'Each comment in the file should have its own occurrence, and one without a row none.'
		);
		$this->assertStringContainsString( '<wp:meta_key><![CDATA[other]]></wp:meta_key>', $output );
		$this->assertStringNotContainsString( Export::COMMENT_META_PREFIX, $output, 'No temporary key is exported.' );

		$export->remove_comment_meta();

		$this->assertSame(
			'20270201T190000',
			get_comment_meta( $repeating['rsvp'], $running, true ),
			'The meta of an export that is still running should stay.'
		);
		$this->assertCount( 1, $this->temporary_comment_meta(), 'This export\'s own meta should be gone.' );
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
