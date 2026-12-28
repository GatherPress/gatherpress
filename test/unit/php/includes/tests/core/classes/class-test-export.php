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
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Transfer;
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
	 * The hook for `wp export` is only added while WP-CLI runs.
	 *
	 * @since TBD
	 *
	 * @covers ::setup_cli_hook
	 *
	 * @return void
	 */
	public function test_setup_cli_hook(): void {
		$instance = Export::get_instance();
		$wp_cli   = new class() {

			/**
			 * The hooks added.
			 *
			 * @var array<string, callable>
			 */
			public static array $hooks = array();

			/**
			 * Add a hook, as WP-CLI does.
			 *
			 * @param string   $name     The hook.
			 * @param callable $callback The callback.
			 *
			 * @return void
			 */
			public static function add_hook( string $name, callable $callback ): void {
				self::$hooks[ $name ] = $callback;
			}
		};

		Utility::invoke_hidden_method( $instance, 'setup_cli_hook', array( array( $wp_cli::class, 'missing' ) ) );
		$this->assertSame( array(), $wp_cli::$hooks );

		Utility::invoke_hidden_method( $instance, 'setup_cli_hook', array( array( $wp_cli::class, 'add_hook' ) ) );
		$this->assertSame( array( 'before_invoke:export' => array( $instance, 'export_cli' ) ), $wp_cli::$hooks );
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
		$abandoned  = Export::TEMPORARY_PREFIX . ( time() - DAY_IN_SECONDS - 1 ) . '_abandoned:key';
		$running    = Export::TEMPORARY_PREFIX . ( time() - HOUR_IN_SECONDS ) . '_running:key';

		add_comment_meta( $comment_id, $abandoned, '20270104T190000' );
		add_comment_meta( $comment_id, $running, '20270104T190000' );
		add_comment_meta( $comment_id, Transfer::OCCURRENCE_META_KEY, '20270104T190000' );

		$instance->export();

		$this->assertSame(
			array( $running, Transfer::OCCURRENCE_META_KEY ),
			array_keys( get_comment_meta( $comment_id ) ),
			'Only the meta of an export that ended long ago should be removed.'
		);

		$event = get_post( $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$instance->prepare( $event );

		$key = Utility::get_hidden_property( $instance, 'prefix' );

		$instance->export();
		$instance->prepare( $event );

		$this->assertStringStartsWith( Export::TEMPORARY_PREFIX, $key );
		$this->assertNotSame(
			$key,
			Utility::get_hidden_property( $instance, 'prefix' ),
			'Two exports in the same second should not share a key.'
		);

		$this->assertSame(
			10,
			has_action( 'shutdown', array( $instance, 'remove_temporary_meta' ) ),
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
		wp_set_object_terms( $event['rsvp'], Status::ATTENDING->value, Status::TAXONOMY );

		return $event;
	}

	/**
	 * The temporary comment meta in the database, with the keys it stands for.
	 *
	 * @since TBD
	 *
	 * @return array<int, array<string, string>> The values by key, by comment ID.
	 */
	private function temporary_meta(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT comment_id, meta_key, meta_value FROM %i WHERE meta_key LIKE %s ORDER BY comment_id, meta_id',
				$wpdb->commentmeta,
				$wpdb->esc_like( Export::TEMPORARY_PREFIX ) . '%'
			)
		);
		$meta = array();

		foreach ( $rows as $row ) {
			$meta[ (int) $row->comment_id ][ explode( ':', $row->meta_key )[1] ?? '' ] = $row->meta_value;
		}

		return $meta;
	}

	/**
	 * An event's comments have what WordPress leaves out as meta only while the event is exported.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare
	 * @covers ::remove_temporary_meta
	 * @covers ::remove_meta
	 *
	 * @return void
	 */
	public function test_prepare_comment_meta(): void {
		$instance = Export::get_instance();
		$event    = $this->create_repeating_event();
		$empty    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$instance->export();
		$instance->prepare( get_post( $event['post_id'] ) );

		$this->assertSame(
			array(
				$event['rsvp']     => array(
					Transfer::OCCURRENCE_META_KEY => '20270111T190000',
					Status::TAXONOMY              => 'attending',
				),
				$event['ordinary'] => array( Transfer::OCCURRENCE_META_KEY => '20270118T190000' ),
			),
			$this->temporary_meta()
		);

		$instance->prepare( get_post( $empty ) );
		$this->assertSame( array(), $this->temporary_meta(), 'The next event should remove it.' );

		$instance->prepare( get_post( $event['post_id'] ) );
		$instance->remove_temporary_meta();
		$this->assertSame( array(), $this->temporary_meta(), 'Nothing should stay after the last event.' );
	}

	/**
	 * An event `wp export` is about to write gets what WordPress leaves out, without saving anything.
	 *
	 * @since TBD
	 *
	 * @covers ::export_cli
	 * @covers ::complete
	 *
	 * @return void
	 */
	public function test_complete(): void {
		$instance  = Export::get_instance();
		$event     = $this->create_repeating_event();
		$row       = static fn( ?string $key, string $value ): object => (object) array(
			'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);
		$temporary = $row( Export::TEMPORARY_PREFIX . '1_other:key', 'value' );
		$item      = static fn( int $post_id ): object => (object) array(
			'ID'       => $post_id,
			'meta'     => array( $row( 'kept', 'value' ), $row( Export::POST_META, '1' ), $temporary ),
			'comments' => array(
				(object) array(
					'comment_ID' => (string) $event['rsvp'],
					'meta'       => array(
						$temporary,
						$row( '_gatherpress_rsvp_token', 'secret' ),
						$row( null, 'kept' ),
					),
				),
				(object) array( 'comment_ID' => (string) $event['unlinked'] ),
			),
		);
		$pairs     = static fn( array $meta ): array => array_map(
			static fn( object $row ): array => array( $row->meta_key, $row->meta_value ),
			$meta
		);
		$previous  = $GLOBALS['post'] ?? null;

		( new Event( $event['post_id'] ) )->save_datetimes(
			array(
				'datetime_start' => '2027-01-04 19:00:00',
				'datetime_end'   => '2027-01-04 20:00:00',
				'timezone'       => 'UTC',
			)
		);
		add_filter(
			'gatherpress_pseudo_post_metas',
			static fn( array $metas ): array => $metas + array( 'import_only' => array() )
		);

		$instance->export_cli();
		$this->assertSame( 10, has_action( 'the_post', array( $instance, 'complete' ) ) );

		$complete = static function ( object $post ) use ( $instance ): object {
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WP-CLI does.

			$instance->complete();

			return $post;
		};

		try {
			$post = $complete( $item( $event['post_id'] ) );

			$this->assertSame(
				array(
					array( 'kept', 'value' ),
					array( 'gatherpress_datetimes', $instance->datetimes_callback( get_post( $event['post_id'] ) ) ),
				),
				$pairs( $post->meta )
			);
			$this->assertSame(
				array(
					array( null, 'kept' ),
					array( Transfer::OCCURRENCE_META_KEY, '20270111T190000' ),
					array( Status::TAXONOMY, 'attending' ),
				),
				$pairs( $post->comments[0]->meta )
			);
			$this->assertSame( array(), $post->comments[1]->meta );
			$this->assertSame( array(), $this->temporary_meta(), 'Nothing should be saved.' );

			$not_event = $this->factory()->post->create();

			$this->assertEquals( $item( $not_event ), $complete( $item( $not_event ) ), 'Only events are changed.' );

			$unread = (object) array( 'ID' => $event['post_id'] );

			$this->assertEquals( $unread, $complete( clone $unread ), 'Its meta and comments are not read yet.' );
		} finally {
			$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * A WP-CLI that reads each comment's meta as it writes it gets the same.
	 *
	 * @since TBD
	 *
	 * @covers ::complete_query
	 *
	 * @return void
	 */
	public function test_complete_query(): void {
		global $wpdb;

		$instance = Export::get_instance();
		$rsvp     = $this->create_repeating_event()['rsvp'];
		$query    = "SELECT * FROM $wpdb->commentmeta WHERE comment_id = $rsvp";
		$read     = static fn( string $query ): array => array_map(
			static fn( object $row ): array => array( (int) $row->comment_id, $row->meta_key, $row->meta_value ),
			$wpdb->get_results( $query ) // phpcs:ignore WordPress.DB -- As WP-CLI does.
		);
		$row      = static fn( string $key, string $value ): object => (object) array(
			'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);

		add_comment_meta( $rsvp, 'kept', '100%' );
		add_comment_meta( $rsvp, '_gatherpress_rsvp_token', 'secret' );
		add_comment_meta( $rsvp, Export::TEMPORARY_PREFIX . '1_other:key', 'value' );
		$instance->export_cli();
		$this->assertSame( 10, has_filter( 'query', array( $instance, 'complete_query' ) ) );

		Utility::set_and_get_hidden_property( $instance, 'rows', array() );
		$this->assertCount( 3, $read( $query ), 'No event is being written.' );

		Utility::set_and_get_hidden_property(
			$instance,
			'rows',
			array( $rsvp => array( $row( Transfer::ACCOUNT_META_KEY, "o'b%s@example.test" ), $row( 'second', '2' ) ) )
		);
		$this->assertSame(
			array(
				array( $rsvp, 'kept', '100%' ),
				array( $rsvp, Transfer::ACCOUNT_META_KEY, "o'b%s@example.test" ),
				array( $rsvp, 'second', '2' ),
			),
			$read( $query )
		);
		$this->assertCount( 3, $read( $query . ' ORDER BY meta_id' ), 'Any other query is left as it was.' );

		$other = "SELECT * FROM $wpdb->comments WHERE comment_id = $rsvp";

		$this->assertSame( $other, $instance->complete_query( $other ) );
		$this->assertNull( $instance->complete_query( null ) );
		Utility::set_and_get_hidden_property( $instance, 'rows', array() );
	}

	/**
	 * An RSVP is exported as stored, unless the viewer must not see who sent it.
	 *
	 * @since TBD
	 *
	 * @covers ::read_stored
	 *
	 * @return void
	 */
	public function test_read_stored(): void {
		$instance = Export::get_instance();
		$user_id  = $this->factory()->user->create();
		$rsvp     = $this->create_repeating_event()['rsvp'];

		wp_update_comment(
			array(
				'comment_ID'         => $rsvp,
				'user_id'            => $user_id,
				'comment_author'     => 'Ann',
				'comment_author_url' => '',
			)
		);
		$this->assertNotSame( '', get_comment( $rsvp )->comment_author_url, 'It is shown with a profile here.' );

		$instance->export();
		$this->assertSame( '', get_comment( $rsvp )->comment_author_url );
		$this->assertNull( $instance->read_stored( null ) );

		add_comment_meta( $rsvp, Rsvp::ANONYMOUS_META_KEY, 1 );
		$this->assertSame( 'Anonymous', get_comment( $rsvp )->comment_author );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'Ann', get_comment( $rsvp )->comment_author );

		$comment = get_comment( $this->factory()->comment->create() );
		$this->assertSame( $comment, $instance->read_stored( $comment ), 'Other comments are left as they are.' );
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
		$previous = Utility::get_hidden_property( $instance, 'prefix' );
		$other    = Export::TEMPORARY_PREFIX . time() . '_other:' . Transfer::OCCURRENCE_META_KEY;
		$name     = static function ( mixed $skip, ?string $meta_key ) use ( $instance ): array {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$meta = (object) array( 'meta_key' => $meta_key );

			return array( $instance->name_comment_meta( $skip, $meta_key, $meta ), $meta->meta_key );
		};

		Utility::set_and_get_hidden_property( $instance, 'prefix', '' );
		$this->assertSame( array( true, $other ), $name( false, $other ), 'No export is running.' );
		Utility::set_and_get_hidden_property( $instance, 'prefix', $previous );

		$instance->prepare( get_post( $this->create_repeating_event()['post_id'] ) );

		$own = Utility::get_hidden_property( $instance, 'prefix' ) . Transfer::OCCURRENCE_META_KEY;

		$this->assertSame( array( false, Transfer::OCCURRENCE_META_KEY ), $name( false, $own ) );
		$this->assertSame( array( true, $other ), $name( false, $other ), 'Another export\'s meta is left out.' );
		$this->assertSame( array( false, 'other' ), $name( false, 'other' ), 'Other meta is left as it was.' );
		$this->assertSame( array( true, 'other' ), $name( true, 'other' ), 'It can still be skipped.' );
		$this->assertTrue( $name( false, '_gatherpress_rsvp_token' )[0], 'A token stays on the site.' );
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
		$instance->export();
		$instance->prepare( $post );

		$this->assertSame(
			Utility::get_hidden_property( $instance, 'prefix' ),
			get_post_meta( $post->ID, Export::POST_META, true ),
			'Failed to assert the post meta "gatherpress_extend_export" was saved.'
		);

		$instance->remove_temporary_meta();

		$this->assertEmpty(
			get_post_meta( $post->ID, Export::POST_META, true ),
			'Failed to assert an export that stops early leaves no marker.'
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
		$instance = Export::get_instance();

		$post_id  = $this->mock->post()->get()->post_id;
		$meta_key = '';
		$meta     = (object) array(
			'post_id'    => $post_id,
			'meta_value' => 'temp-unit-test', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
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
		Utility::set_and_get_hidden_property( $instance, 'prefix', 'temp-unit-test' );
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
	 * An event's dates are written once, by the export that marked it, when several run at once.
	 *
	 * @since TBD
	 *
	 * @covers ::extend
	 *
	 * @return void
	 */
	public function test_extend_overlapping(): void {
		$instance  = Export::get_instance();
		$post_id   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$running   = Export::TEMPORARY_PREFIX . time() . '_running:';
		$abandoned = Export::TEMPORARY_PREFIX . ( time() - 2 * DAY_IN_SECONDS ) . '_abandoned:';
		$rendered  = 0;

		add_filter(
			'gatherpress_pseudo_post_metas',
			static function ( array $metas ) use ( &$rendered ): array {
				++$rendered;

				return $metas;
			}
		);

		$instance->export();
		$instance->prepare( get_post( $post_id ) );

		// The last is a marker from before they had a value of their own.
		foreach ( array( $running, $abandoned, '1' ) as $value ) {
			add_post_meta( $post_id, Export::POST_META, $value );
		}

		foreach ( get_post_meta( $post_id, Export::POST_META, false ) as $value ) {
			$meta = (object) array(
				'post_id'    => (string) $post_id,
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			);

			ob_start();
			$this->assertTrue( $instance->extend( false, Export::POST_META, $meta ), 'No marker is exported.' );
			ob_end_clean();
		}

		$this->assertSame( 1, $rendered );
		$this->assertSame(
			array( $running ),
			get_post_meta( $post_id, Export::POST_META, false ),
			'Only the marker of an export that may still run should stay.'
		);
	}

	/**
	 * Each event's temporary meta has a key of its own, so that of a long export is never old enough to be removed.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare
	 *
	 * @return void
	 */
	public function test_prepare_long_export(): void {
		$instance = Export::get_instance();
		$event    = $this->create_repeating_event();

		$instance->export();

		// As if the export reached the event before this one two days ago.
		Utility::set_and_get_hidden_property(
			$instance,
			'prefix',
			Export::TEMPORARY_PREFIX . ( time() - 2 * DAY_IN_SECONDS ) . '_long:'
		);
		$instance->prepare( get_post( $event['post_id'] ) );

		// What another export does when it starts.
		Utility::invoke_hidden_method( $instance, 'remove_abandoned_meta' );

		$this->assertArrayHasKey( $event['rsvp'], $this->temporary_meta() );
	}

	/**
	 * Only temporary meta that starts with the prefix, and is old enough, is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::remove_meta
	 * @covers ::remove_abandoned_meta
	 *
	 * @return void
	 */
	public function test_remove_meta(): void {
		$instance = Export::get_instance();
		$rsvp     = $this->create_repeating_event()['rsvp'];
		$old      = Export::TEMPORARY_PREFIX . ( time() - 2 * DAY_IN_SECONDS ) . '_old:key';
		$new      = Export::TEMPORARY_PREFIX . time() . '_new:key';

		foreach ( array( $old, $new, 'other' ) as $meta_key ) {
			add_comment_meta( $rsvp, $meta_key, 'value' );
		}

		Utility::invoke_hidden_method( $instance, 'remove_abandoned_meta' );
		$this->assertFalse( metadata_exists( 'comment', $rsvp, $old ) );
		$this->assertTrue( metadata_exists( 'comment', $rsvp, $new ) );

		Utility::invoke_hidden_method( $instance, 'remove_meta', array( $new ) );
		$this->assertFalse( metadata_exists( 'comment', $rsvp, $new ) );
		$this->assertTrue( metadata_exists( 'comment', $rsvp, 'other' ) );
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
		$running   = Export::TEMPORARY_PREFIX . time() . '_running:key';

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
				'#<wp:meta_key><!\[CDATA\[' . Transfer::OCCURRENCE_META_KEY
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
		$this->assertStringNotContainsString( Export::TEMPORARY_PREFIX, $output, 'No temporary key is exported.' );

		$export->remove_temporary_meta();

		$this->assertSame(
			'20270201T190000',
			get_comment_meta( $repeating['rsvp'], $running, true ),
			'The meta of an export that is still running should stay.'
		);
		$this->assertCount( 1, $this->temporary_meta(), 'This export\'s own meta should be gone.' );
		$this->assertStringContainsString( '<wp:meta_key><![CDATA[' . Status::TAXONOMY . ']]></wp:meta_key>', $output );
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
