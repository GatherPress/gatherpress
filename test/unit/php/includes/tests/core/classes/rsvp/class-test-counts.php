<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Counts.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Counts;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Setup as Core_Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use RuntimeException;
use WP_Error;

/**
 * Class Test_Counts.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Counts
 */
class Test_Counts extends Base {

	/**
	 * Start each test without counts, or events noted by another test.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Occurrence_Link::get_instance()->maybe_install();
		Counts::get_instance()->invalidate();
		Utility::set_and_get_hidden_property( Counts::get_instance(), 'pending', array() );
	}

	/**
	 * An event.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function event(): int {
		return $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
	}

	/**
	 * An approved RSVP, or another comment.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $args    Optional. Comment args to change.
	 *
	 * @return int The comment ID.
	 */
	protected function rsvp( int $post_id, array $args = array() ): int {
		return (int) $this->factory()->comment->create(
			$args + array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
			)
		);
	}

	/**
	 * An event's stored counts, once a request that changed RSVPs has ended.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, int> The counts by recurrence ID.
	 */
	protected function stored( int $post_id ): array {
		global $wpdb;

		Counts::get_instance()->update_pending();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reading a plugin-owned table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT recurrence_id, approved FROM %i WHERE post_id = %d ORDER BY recurrence_id',
				Counts::table(),
				$post_id
			),
			ARRAY_A
		);

		return array_map( 'intval', array_column( $rows, 'approved', 'recurrence_id' ) );
	}

	/**
	 * Run a callback while the database refuses some queries.
	 *
	 * @since TBD
	 *
	 * @param string   $start    What those queries start with.
	 * @param string   $instead  The query to run instead.
	 * @param callable $callback The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	protected function refusing( string $start, string $instead, callable $callback ): mixed {
		global $wpdb;

		$refuse     = static fn( string $query ): string => str_starts_with( $query, $start ) ? $instead : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $refuse );

		try {
			return $callback();
		} finally {
			remove_filter( 'query', $refuse );
			$wpdb->suppress_errors( $suppressed );
		}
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
		$instance = Counts::get_instance();
		$hooks    = array();

		foreach (
			array(
				array( 'action', 'wp_insert_comment', 'handle_comment' ),
				array( 'action', 'deleted_comment', 'handle_comment' ),
				array( 'action', 'transition_comment_status', 'handle_status_change' ),
				array( 'filter', 'wp_update_comment_data', 'handle_update' ),
				array( 'action', 'trashed_post_comments', 'mark' ),
				array( 'action', 'untrashed_post_comments', 'mark' ),
				array( 'action', 'shutdown', 'update_pending' ),
			) as list( $type, $name, $method )
		) {
			$hooks[] = array(
				'type'     => $type,
				'name'     => $name,
				'priority' => 10,
				'callback' => array( $instance, $method ),
			);
		}

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Filling counts the approved RSVPs of each event and occurrence, and nothing else.
	 *
	 * @since TBD
	 *
	 * @covers ::table
	 * @covers ::is_ready
	 * @covers ::state
	 * @covers ::lock
	 * @covers ::fill
	 * @covers ::create_table
	 * @covers ::events
	 * @covers ::count
	 * @covers ::store
	 * @covers ::select_sql
	 * @covers ::invalidate
	 *
	 * @return void
	 */
	public function test_fill(): void {
		$counts = Counts::get_instance();
		$first  = $this->event();
		$second = $this->event();
		$link   = Occurrence_Link::get_instance();

		$this->rsvp( $first );
		$this->rsvp( $first );
		$this->rsvp( $first, array( 'comment_approved' => 0 ) );
		$this->rsvp( $first, array( 'comment_type' => 'comment' ) );
		$link->link( $this->rsvp( $first ), $first, '20990112T190000' );
		$this->rsvp( $second );

		$this->assertFalse( $counts->is_ready() );
		$this->assertTrue( $counts->fill() );
		$this->assertTrue( $counts->is_ready() );
		$this->assertSame(
			array(
				''                => 2,
				'20990112T190000' => 1,
			),
			$this->stored( $first )
		);
		$this->assertSame( array( '' => 1 ), $this->stored( $second ) );

		// Filled already, so there is nothing to count.
		$this->assertTrue(
			$this->refusing( 'DELETE', 'SELECT * FROM gatherpress_missing_table', array( $counts, 'fill' ) )
		);
		$this->assertTrue( $counts->fill( true ) );
		$this->assertSame( array( '' => 1 ), $this->stored( $second ) );

		// Without occurrences recorded, an event has one count.
		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$this->assertTrue( $counts->fill( true ) );
		$this->assertSame( array( '' => 3 ), $this->stored( $first ) );

		$counts->invalidate();
		$this->assertFalse( $counts->is_ready() );
	}

	/**
	 * Filling finds the events without reading every comment on the site.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 * @covers ::events
	 *
	 * @return void
	 */
	public function test_fill_reads_comments_by_event_only(): void {
		global $wpdb;

		$event   = $this->event();
		$queries = array();
		$record  = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};

		$this->rsvp( $event );

		add_filter( 'query', $record );
		$this->assertTrue( Counts::get_instance()->fill() );
		remove_filter( 'query', $record );

		$reads = array_filter(
			$queries,
			static fn( string $query ): bool => str_contains( $query, "`{$wpdb->comments}`" )
		);

		$this->assertNotEmpty( $reads );

		foreach ( $reads as $query ) {
			$this->assertStringContainsString( 'comment_post_ID IN (', $query );
		}

		$this->assertSame( array( '' => 1 ), $this->stored( $event ) );
	}

	/**
	 * Only posts of the types that take RSVPs are counted.
	 *
	 * @since TBD
	 *
	 * @covers ::events
	 *
	 * @return void
	 */
	public function test_events_are_of_types_with_rsvps(): void {
		$counts = Counts::get_instance();
		$event  = $this->event();
		$post   = $this->factory()->post->create();

		$this->rsvp( $post, array( 'comment_type' => 'comment' ) );

		$events = Utility::invoke_hidden_method( $counts, 'events' );

		$this->assertContains( $event, $events );
		$this->assertNotContains( $post, $events );

		$types = get_post_types_by_support( Rsvp::SUPPORT );

		try {
			foreach ( $types as $type ) {
				remove_post_type_support( $type, Rsvp::SUPPORT );
			}

			$this->assertSame( array(), Utility::invoke_hidden_method( $counts, 'events' ), 'No type takes RSVPs.' );
			$this->assertTrue( $counts->fill() );
		} finally {
			foreach ( $types as $type ) {
				add_post_type_support( $type, Rsvp::SUPPORT );
			}
		}
	}

	/**
	 * An event whose comment count is out of date is still counted.
	 *
	 * @since TBD
	 *
	 * @covers ::events
	 *
	 * @return void
	 */
	public function test_fill_ignores_a_stale_comment_count(): void {
		global $wpdb;

		$event = $this->event();

		$this->rsvp( $event );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress keeps this column current otherwise.
		$wpdb->update( $wpdb->posts, array( 'comment_count' => 0 ), array( 'ID' => $event ) );

		$this->assertTrue( Counts::get_instance()->fill() );
		$this->assertSame( array( '' => 1 ), $this->stored( $event ) );
	}

	/**
	 * Counts are filled again after a day, so one that a stopped request missed doesn't stay wrong.
	 *
	 * @since TBD
	 *
	 * @covers ::is_ready
	 * @covers ::source
	 *
	 * @return void
	 */
	public function test_counts_expire(): void {
		$counts = Counts::get_instance();
		$event  = $this->event();

		$this->assertTrue( $counts->fill() );

		// The request was stopped before it counted the event again.
		$this->rsvp( $event );
		Utility::set_and_get_hidden_property( $counts, 'pending', array() );
		$counts->source();
		$this->assertSame( array(), $this->stored( $event ) );

		update_option( Counts::STATE_OPTION, Counts::READY . ( time() - Counts::LIFETIME ) );
		$this->assertFalse( $counts->is_ready() );
		$counts->source();
		$this->assertTrue( $counts->is_ready() );
		$this->assertSame( array( '' => 1 ), $this->stored( $event ) );
	}

	/**
	 * Counts that couldn't be written, or that a failed count dropped meanwhile, aren't used.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 *
	 * @return void
	 */
	public function test_fill_fails(): void {
		$counts  = Counts::get_instance();
		$missing = 'SELECT * FROM gatherpress_missing_table';
		$insert  = 'INSERT INTO `' . Counts::table() . '`';
		$delete  = 'DELETE FROM `' . Counts::table() . '`';

		$this->rsvp( $this->event() );

		$reads = array( 'SELECT ID FROM', 'SELECT c.comment_post_ID' );

		foreach ( array( $delete, "{$delete} WHERE", $insert, ...$reads ) as $query ) {
			$this->assertFalse( $this->refusing( $query, $missing, array( $counts, 'fill' ) ), $query );
			$this->assertFalse( $counts->is_ready(), $query );
		}

		$this->assertFalse( $this->refusing( 'SELECT GET_LOCK', 'SELECT 0', array( $counts, 'fill' ) ), 'No lock.' );

		// Another request drops the counts while this one fills them.
		$drop = static function ( string $query ) use ( $counts, $insert ): string {
			if ( str_starts_with( $query, $insert ) ) {
				$counts->invalidate();
			}

			return $query;
		};

		add_filter( 'query', $drop );
		$this->assertFalse( $counts->fill() );
		remove_filter( 'query', $drop );
		$this->assertFalse( $counts->is_ready() );
	}

	/**
	 * Queries read the table once it's filled, and the RSVPs when it can't be.
	 *
	 * @since TBD
	 *
	 * @covers ::source
	 *
	 * @return void
	 */
	public function test_source(): void {
		global $wpdb;

		$counts = Counts::get_instance();
		$table  = '`' . Counts::table() . '`';
		$event  = $this->event();

		$this->rsvp( $event );

		$live = $this->refusing(
			'INSERT INTO ' . $table,
			'SELECT * FROM gatherpress_missing_table',
			array( $counts, 'source' )
		);

		$this->assertStringStartsWith( '( SELECT ', $live );
		$this->assertStringContainsString( $wpdb->comments, $live );
		$this->assertSame( $table, $counts->source() );

		// An RSVP changed earlier in the same request is counted before the table is read.
		$this->rsvp( $event );
		$this->assertSame( $table, $counts->source() );
		$this->assertSame( array(), Utility::get_hidden_property( $counts, 'pending' ) );
		$this->assertSame( array( '' => 2 ), $this->stored( $event ) );
	}

	/**
	 * Every way an RSVP changes is counted.
	 *
	 * @since TBD
	 *
	 * @covers ::mark
	 * @covers ::handle_comment
	 * @covers ::handle_status_change
	 * @covers ::handle_update
	 * @covers ::update_pending
	 * @covers ::update
	 * @covers ::count
	 * @covers ::store
	 * @covers ::select_sql
	 * @covers ::in_sql
	 *
	 * @return void
	 */
	public function test_counts_follow_the_rsvps(): void {
		$event = $this->event();
		$other = $this->event();
		$one   = array( '' => 1 );

		$this->rsvp( $other );
		$this->assertTrue( Counts::get_instance()->fill() );

		$rsvp = $this->rsvp( $event );
		$this->assertSame( $one, $this->stored( $event ), 'Added.' );

		foreach ( array( 'hold', 'spam', 'trash' ) as $status ) {
			wp_set_comment_status( $rsvp, $status );
			$this->assertSame( array(), $this->stored( $event ), $status );

			wp_set_comment_status( $rsvp, 'approve' );
			$this->assertSame( $one, $this->stored( $event ), "Approved after {$status}." );
		}

		wp_update_comment(
			array(
				'comment_ID'      => $rsvp,
				'comment_post_ID' => $other,
			)
		);
		$this->assertSame( array(), $this->stored( $event ), 'Moved to another event.' );
		$this->assertSame( array( '' => 2 ), $this->stored( $other ) );

		wp_update_comment(
			array(
				'comment_ID'   => $rsvp,
				'comment_type' => 'comment',
			)
		);
		$this->assertSame( $one, $this->stored( $other ), 'No longer an RSVP.' );

		wp_trash_post( $other );
		$this->assertSame( array(), $this->stored( $other ), 'Its event was trashed.' );

		wp_untrash_post( $other );
		$this->assertSame( $one, $this->stored( $other ), 'Its event was restored.' );

		wp_delete_post( $other, true );
		$this->assertSame( array(), $this->stored( $other ), 'Its event was deleted.' );

		$rsvp = $this->rsvp( $event );
		wp_delete_comment( $rsvp, true );
		$this->assertSame( array(), $this->stored( $event ), 'Deleted.' );
	}

	/**
	 * RSVPs that a schedule change moves to other occurrences, or cancels, are counted.
	 *
	 * @since TBD
	 *
	 * @covers ::mark
	 *
	 * @return void
	 */
	public function test_counts_follow_the_schedule(): void {
		$event = $this->event();
		$link  = Occurrence_Link::get_instance();
		$rsvp  = $this->rsvp( $event );

		$this->assertTrue( Counts::get_instance()->fill() );

		$link->link( $rsvp, $event, '20990112T190000' );
		$this->assertSame( array( '20990112T190000' => 1 ), $this->stored( $event ), 'Linked to an occurrence.' );

		// The event has no rules, so its rows go.
		$this->assertTrue( $link->carry( true, $event, array(), null ) );
		$this->assertSame( array( '' => 1 ), $this->stored( $event ), 'Stopped repeating.' );

		( new Event( $event ) )->rules()->replace(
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
		$link->link( $rsvp, $event, '20990112T190000' );
		$this->stored( $event );
		$this->assertTrue(
			$link->carry( true, $event, array( '20990112T190000' => '20990113T190000' ), '20990105T190000' )
		);
		$this->assertSame( array( '20990113T190000' => 1 ), $this->stored( $event ), 'Carried to another occurrence.' );

		$this->assertTrue(
			Utility::invoke_hidden_method( new Schedule_Change( $event ), 'mark', array( $rsvp, 0 ) )
		);
		$this->assertSame( array(), $this->stored( $event ), 'Canceled.' );
	}

	/**
	 * Comments that aren't RSVPs are ignored, and an update another plugin stops is passed on.
	 *
	 * @since TBD
	 *
	 * @covers ::handle_comment
	 * @covers ::handle_update
	 *
	 * @return void
	 */
	public function test_ignores_other_comments(): void {
		$counts  = Counts::get_instance();
		$event   = $this->event();
		$comment = $this->rsvp( $event, array( 'comment_type' => 'comment' ) );
		$error   = new WP_Error( 'stopped' );

		wp_update_comment(
			array(
				'comment_ID'      => $comment,
				'comment_content' => 'Changed.',
			)
		);
		$this->assertSame( array(), Utility::get_hidden_property( $counts, 'pending' ) );

		$this->assertSame( $error, $counts->handle_update( $error, get_comment( $comment, ARRAY_A ) ) );
		$this->assertSame( array(), Utility::get_hidden_property( $counts, 'pending' ) );
	}

	/**
	 * A site without counts isn't counted, and counts that couldn't be updated are dropped.
	 *
	 * @since TBD
	 *
	 * @covers ::update
	 *
	 * @return void
	 */
	public function test_update_without_counts_or_when_it_fails(): void {
		$counts  = Counts::get_instance();
		$event   = $this->event();
		$locked  = 0;
		$locking = static function ( string $query ) use ( &$locked ): string {
			$locked += (int) str_starts_with( $query, 'SELECT GET_LOCK' );

			return $query;
		};

		$this->rsvp( $event );
		add_filter( 'query', $locking );
		$counts->update_pending();
		remove_filter( 'query', $locking );
		$this->assertSame( 0, $locked, 'Never sorted by RSVPs.' );

		foreach (
			array(
				'INSERT INTO `' . Counts::table() . '`' => 'SELECT * FROM gatherpress_missing_table',
				'DELETE FROM `' . Counts::table() . '`' => 'SELECT * FROM gatherpress_missing_table',
				'SELECT GET_LOCK'                       => 'SELECT 0',
			) as $start => $instead
		) {
			$this->assertTrue( $counts->fill() );
			$this->rsvp( $event );
			$this->refusing( $start, $instead, array( $counts, 'update_pending' ) );
			$this->assertFalse( $counts->is_ready(), $start );
		}
	}

	/**
	 * Counts of a recount that was stopped halfway aren't used, and the next sort fills them again.
	 *
	 * @since TBD
	 *
	 * @covers ::update
	 * @covers ::change_state
	 * @covers ::source
	 *
	 * @return void
	 */
	public function test_update_stopped_halfway(): void {
		$counts = Counts::get_instance();
		$event  = $this->event();
		$stop   = static function ( string $query ): string {
			if ( str_starts_with( $query, 'INSERT INTO `' . Counts::table() . '`' ) ) {
				throw new RuntimeException( 'Stopped.' );
			}

			return $query;
		};

		$this->rsvp( $event );
		$this->assertTrue( $counts->fill() );
		$this->rsvp( $event );
		add_filter( 'query', $stop );

		try {
			$counts->update_pending();
			$this->fail( 'The recount was not stopped.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Stopped.', $exception->getMessage() );
		} finally {
			remove_filter( 'query', $stop );
		}

		$this->assertSame( array(), $this->stored( $event ) );
		$this->assertFalse( $counts->is_ready() );

		// Another change leaves them for the next sort, which counts every event.
		$this->rsvp( $event );
		$counts->update_pending();
		$this->assertFalse( $counts->is_ready() );

		$counts->source();
		$this->assertTrue( $counts->is_ready() );
		$this->assertSame( array( '' => 3 ), $this->stored( $event ) );
	}

	/**
	 * A cached state whose row is gone, as a stopped request can leave behind, doesn't stop a fill.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 *
	 * @return void
	 */
	public function test_fill_with_a_cached_state_without_a_row(): void {
		$counts = Counts::get_instance();

		$counts->invalidate();
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_set( Counts::STATE_OPTION, 'stopped', 'options' );

		$this->assertTrue( $counts->fill() );
		$this->assertTrue( $counts->is_ready() );
	}

	/**
	 * More events than fit in one query are counted in batches, and none are after one that failed.
	 *
	 * @since TBD
	 *
	 * @covers ::update
	 * @covers ::count
	 *
	 * @return void
	 */
	public function test_update_in_batches(): void {
		$counts  = Counts::get_instance();
		$event   = $this->event();
		$deletes = 0;
		$count   = static function ( string $query ) use ( &$deletes ): string {
			$deletes += (int) str_starts_with( $query, 'DELETE FROM `' . Counts::table() . '`' );

			return $query;
		};
		$mark    = static function () use ( $counts, $event ): void {
			// IDs without RSVPs, and the event in the last batch.
			array_map( array( $counts, 'mark' ), range( $event + 1, $event + Counts::BATCH_SIZE ) );
			$counts->mark( $event );
		};

		$this->assertTrue( $counts->fill() );
		$this->rsvp( $event );
		Utility::set_and_get_hidden_property( $counts, 'pending', array() );

		// Before the callback that refuses queries, so it sees them as they were sent.
		add_filter( 'query', $count, 9 );
		$mark();
		$counts->update_pending();
		$this->assertSame( 2, $deletes );
		$this->assertTrue( $counts->is_ready() );
		$this->assertSame( array( '' => 1 ), $this->stored( $event ) );

		$deletes = 0;
		$mark();
		$this->refusing(
			'DELETE FROM `' . Counts::table() . '`',
			'SELECT * FROM gatherpress_missing_table',
			array( $counts, 'update_pending' )
		);
		remove_filter( 'query', $count, 9 );
		$this->assertSame( 1, $deletes );
		$this->assertFalse( $counts->is_ready() );
	}

	/**
	 * Filling the counts drops cached lists, and the table that links RSVPs to occurrences drops the counts.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::create_table
	 *
	 * @return void
	 */
	public function test_fill_drops_cached_lists_and_a_new_link_table_drops_the_counts(): void {
		$counts = Counts::get_instance();

		wp_cache_set( 'last_changed', 'before', 'posts' );
		$this->assertTrue( $counts->fill( true ) );
		$this->assertNotSame( 'before', wp_cache_get( 'last_changed', 'posts' ) );
		$this->assertTrue( $counts->is_ready() );

		Occurrence_Link::get_instance()->create_table();
		$this->assertFalse( $counts->is_ready() );
	}

	/**
	 * A cached list isn't used once the counts change.
	 *
	 * @since TBD
	 *
	 * @covers ::update
	 *
	 * @return void
	 */
	public function test_update_drops_cached_lists(): void {
		$counts = Counts::get_instance();
		$event  = $this->event();

		$this->assertTrue( $counts->fill() );
		$this->rsvp( $event );

		$before = wp_cache_get_last_changed( 'posts' );

		$counts->update_pending();
		$this->assertNotSame( $before, wp_cache_get_last_changed( 'posts' ) );
	}

	/**
	 * An RSVP changed on another site of the network is counted on that site.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::mark
	 * @covers ::update_pending
	 *
	 * @return void
	 */
	public function test_counts_on_another_site(): void {
		$counts  = Counts::get_instance();
		$site_id = $this->factory()->blog->create();

		switch_to_blog( $site_id );
		// The plugin isn't network-active here, so the new site's tables are created as activation would.
		Utility::invoke_hidden_method( Core_Setup::get_instance(), 'create_tables' );
		$this->assertTrue( $counts->fill() );

		$event = $this->event();

		$this->rsvp( $event );
		restore_current_blog();

		$counts->update_pending();
		$this->assertNotSame( $site_id, get_current_blog_id(), 'Back on the first site.' );
		$this->assertFalse( $counts->is_ready(), 'Each site has its own counts.' );

		switch_to_blog( $site_id );
		$this->assertSame( array( '' => 1 ), $this->stored( $event ) );
		restore_current_blog();
	}
}
