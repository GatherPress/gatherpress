<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Waiting_List.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Waiting_List;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Waiting_List.
 *
 * Publishing and unpublishing an occurrence's override is tested with the occurrence's editor, in Test_Editor.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Waiting_List
 */
class Test_Waiting_List extends Base {

	/**
	 * Start with no current occurrences, no links and no cached responses.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Link::table() ) );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Leave no current occurrences behind for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * Forget the current occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function forget_shown_occurrences(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * A published event repeating every week at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on The first occurrence.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $starts_on = '2099-01-05' ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $starts_on,
					'rrule'     => 'FREQ=WEEKLY',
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
	 * A published event that doesn't repeat, lasting an hour from the given time.
	 *
	 * @since TBD
	 *
	 * @param string $start When it starts, relative to now.
	 *
	 * @return int The post ID.
	 */
	protected function single( string $start ): int {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start   = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * A user.
	 *
	 * @since TBD
	 *
	 * @return int The user ID.
	 */
	protected function user(): int {
		return (int) $this->factory()->user->create();
	}

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Waiting_List::get_instance();
		$hooks    = array(
			array( 'wp_after_insert_post', 'process' ),
			array( 'wp_after_insert_post', 'process_on_status_change' ),
			array( 'set_object_terms', 'process_on_restore' ),
			array( Waiting_List::RETRY_ACTION, 'process' ),
		);

		$this->assert_hooks(
			array_map(
				static fn( array $hook ): array => array(
					'type'     => 'action',
					'name'     => $hook[0],
					'priority' => 10,
					'callback' => array( $instance, $hook[1] ),
				),
				$hooks
			),
			$instance
		);
	}

	/**
	 * An event save leaves the waiting list of an occurrence that has ended.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_ended_occurrences_keep_their_waiting_list(): void {
		$series = $this->series( '2020-01-06' );

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		( new Rsvp( $series, '20200113T190000' ) )->save( $this->user(), 'attending' );

		$waiting = ( new Rsvp( $series, '20200113T190000' ) )->save( $this->user(), 'attending' );

		$this->assertSame( 'waiting_list', $waiting['status'] );

		update_post_meta( $series, 'gatherpress_capacity', 0 );
		$this->forget_shown_occurrences();
		Waiting_List::get_instance()->process( $series );

		$this->assertTrue( is_object_in_term( $waiting['comment_id'], Status::TAXONOMY, 'waiting_list' ) );
	}

	/**
	 * Saving an event moves no one up on its first occurrence once that has ended.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_event_save_leaves_an_ended_first_occurrence(): void {
		$series = $this->series( '2020-01-06' );

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		( new Rsvp( $series, '20200106T190000' ) )->save( $this->user(), 'attending' );

		$waiting = ( new Rsvp( $series, '20200106T190000' ) )->save( $this->user(), 'attending' );

		$this->assertSame( 'waiting_list', $waiting['status'] );

		update_post_meta( $series, 'gatherpress_capacity', 2 );
		$this->forget_shown_occurrences();
		wp_update_post(
			array(
				'ID'         => $series,
				'post_title' => 'Renamed',
			)
		);

		$this->assertTrue( is_object_in_term( $waiting['comment_id'], Status::TAXONOMY, 'waiting_list' ) );
	}

	/**
	 * An occurrence's freed spots are filled only while it is to come, and tried again later when the lock is busy.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_one_occurrence_tries_again_when_busy(): void {
		$series = $this->series();
		$first  = '20990105T190000';
		$page   = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$deny   = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;
		$ended  = '20990112T190000';
		$queued = static fn( int $post_id, string $date ): bool => (bool) wp_next_scheduled(
			Waiting_List::RETRY_ACTION,
			array( $post_id, $date, 1 )
		);
		// One occurrence of the event that has already ended.
		$past = static fn( ?Occurrence $occurrence, int $post_id, string $key ): ?Occurrence => $ended === $key
			? new Occurrence(
				$post_id,
				$key,
				new DateTimeImmutable( '-2 hours', new DateTimeZone( 'UTC' ) ),
				new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) )
			)
			: $occurrence;

		add_filter( 'gatherpress_event_occurrence_by_key', $past, 10, 3 );
		add_filter( 'query', $deny );

		foreach (
			array(
				array( $series, $first ),
				array( $series, '20990106T190000' ),
				array( $series, $ended ),
				array( $page, $first ),
			) as list( $post_id, $date )
		) {
			Waiting_List::get_instance()->process( $post_id, $date );
		}

		remove_filter( 'query', $deny );
		remove_filter( 'gatherpress_event_occurrence_by_key', $past, 10 );

		$this->assertTrue( $queued( $series, $first ), 'Failed to assert a busy fill is tried again.' );
		$this->assertFalse(
			$queued( $series, '20990106T190000' ),
			'An unscheduled occurrence keeps its waiting list.'
		);
		$this->assertFalse(
			$queued( $series, $ended ),
			'Failed to assert an ended occurrence keeps its waiting list.'
		);
		$this->assertFalse( $queued( $page, $first ), 'Not an event that takes RSVPs.' );

		wp_unschedule_hook( Waiting_List::RETRY_ACTION );
	}

	/**
	 * An event save that can't have the lock tries once for all its occurrences, and fills them all later.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_event_save_tries_again_when_busy(): void {
		$series  = $this->series();
		$single  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rosters = array(
			array( $series, '20990105T190000' ),
			array( $series, '20990112T190000' ),
			array( $single, null ),
		);
		$tries   = 0;
		$deny    = static function ( string $query ) use ( &$tries ): string {
			if ( ! str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
				return $query;
			}

			++$tries;

			return 'SELECT 0';
		};
		$waiting = static fn(): array => array_map(
			static fn( array $roster ): int => ( new Rsvp( ...$roster ) )->responses()['waiting_list']['count'],
			$rosters
		);

		update_post_meta( $series, 'gatherpress_capacity', 1 );
		update_post_meta( $single, 'gatherpress_capacity', 1 );

		foreach ( $rosters as $roster ) {
			( new Rsvp( ...$roster ) )->save( $this->user(), 'attending' );
			( new Rsvp( ...$roster ) )->save( $this->user(), 'attending' );
		}

		$this->assertSame( array( 1, 1, 1 ), $waiting() );

		update_post_meta( $series, 'gatherpress_capacity', 2 );
		update_post_meta( $single, 'gatherpress_capacity', 2 );
		add_filter( 'query', $deny );
		Waiting_List::get_instance()->process( $series );

		$this->assertSame( 1, $tries, 'Failed to assert the occurrences after a busy one do not wait too.' );

		Waiting_List::get_instance()->process( $single );
		remove_filter( 'query', $deny );

		$this->assertSame( array( 1, 1, 1 ), $waiting(), 'Failed to assert a busy event moves no one.' );

		foreach ( array( $series, $single ) as $post_id ) {
			$this->assertNotFalse(
				wp_next_scheduled( Waiting_List::RETRY_ACTION, array( $post_id, null, 1 ) ),
				'Failed to assert a busy event is tried again.'
			);

			// As cron runs it.
			do_action( 'gatherpress_process_waiting_list', $post_id, null, 1 );
		}

		$this->assertSame( array( 0, 0, 0 ), $waiting(), 'Failed to assert the next try fills every occurrence.' );

		wp_unschedule_hook( Waiting_List::RETRY_ACTION );
	}

	/**
	 * A retry that finds the lock busy again is tried again, five times at most.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_retries_stop(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$deny    = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;
		$queued  = static fn( int $retries ): bool => (bool) wp_next_scheduled(
			Waiting_List::RETRY_ACTION,
			array( $post_id, null, $retries )
		);

		add_filter( 'query', $deny );
		Waiting_List::get_instance()->process( $post_id, null, 4 );
		Waiting_List::get_instance()->process( $post_id, null, 5 );
		remove_filter( 'query', $deny );

		$this->assertTrue( $queued( 5 ), 'Failed to assert the fourth retry is tried again.' );
		$this->assertFalse( $queued( 6 ), 'Failed to assert the fifth retry is not tried again.' );

		wp_unschedule_hook( Waiting_List::RETRY_ACTION );
	}

	/**
	 * Only an event that takes RSVPs fills its waiting list: not a draft or trashed one, but a private one does.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_closed_events_keep_their_waiting_list(): void {
		$post_id = $this->single( '+1 day' );
		$status  = static fn( string $status ): int => wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
		$waiting = static fn(): int => ( new Rsvp( $post_id ) )->responses()['waiting_list']['count'];

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );
		( new Rsvp( $post_id ) )->save( $this->user(), 'attending' );
		( new Rsvp( $post_id ) )->save( $this->user(), 'attending' );
		$status( 'draft' );
		update_post_meta( $post_id, 'gatherpress_capacity', 2 );
		Waiting_List::get_instance()->process( $post_id );

		$this->assertSame( 1, $waiting(), 'Failed to assert a draft keeps its waiting list.' );

		wp_trash_post( $post_id );

		$this->assertSame( 1, $waiting(), 'Failed to assert trashing the event moves no one up.' );

		wp_untrash_post( $post_id );
		$status( 'private' );

		$this->assertSame( 0, $waiting(), 'Failed to assert a private event fills.' );
	}

	/**
	 * Saving an event that doesn't repeat moves no one up once it has ended.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_ended_event_keeps_its_waiting_list(): void {
		$post_id = $this->single( '-1 day' );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );
		( new Rsvp( $post_id ) )->save( $this->user(), 'attending' );

		$waiting = ( new Rsvp( $post_id ) )->save( $this->user(), 'attending' );

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => 'Renamed',
			)
		);

		$this->assertSame( 'waiting_list', $waiting['status'] );
		$this->assertTrue( is_object_in_term( $waiting['comment_id'], Status::TAXONOMY, 'waiting_list' ) );
	}

	/**
	 * Someone leaving a draft or an ended event moves no one up, whether removed or not attending.
	 *
	 * @since TBD
	 *
	 * @covers ::can_fill
	 * @covers \GatherPress\Core\Rsvp\Rsvp::process_locked
	 *
	 * @dataProvider data_leaving_statuses
	 *
	 * @param string $leaving The status that frees the place.
	 *
	 * @return void
	 */
	public function test_leaving_a_closed_event_moves_no_one_up( string $leaving ): void {
		$draft    = $this->single( '+1 day' );
		$ended    = $this->single( '-1 day' );
		$private  = $this->single( '+1 day' );
		$promoted = array();

		add_action(
			'gatherpress_rsvp_waiting_list_promoted',
			static function ( int $post_id ) use ( &$promoted ): void {
				$promoted[] = $post_id;
			}
		);

		foreach ( array( $draft, $ended, $private ) as $post_id ) {
			$attendee = $this->user();

			update_post_meta( $post_id, 'gatherpress_capacity', 1 );
			( new Rsvp( $post_id ) )->save( $attendee, 'attending' );
			( new Rsvp( $post_id ) )->save( $this->user(), 'attending' );

			if ( $ended !== $post_id ) {
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => $draft === $post_id ? 'draft' : 'private',
					)
				);
			}

			( new Rsvp( $post_id ) )->save( $attendee, $leaving );
		}

		$this->assertSame( array( $private ), $promoted, 'Only the open event fills its place.' );

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);

		$this->assertSame( array( $private, $draft ), $promoted, 'Publishing the draft fills its place.' );
	}

	/**
	 * The statuses that free an attendee's place.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string}> The status.
	 */
	public function data_leaving_statuses(): array {
		return array(
			'removed'       => array( 'no_status' ),
			'not attending' => array( 'not_attending' ),
		);
	}

	/**
	 * An event fills its places while it is published or private, on an occurrence that hasn't ended.
	 *
	 * @since TBD
	 *
	 * @covers ::can_fill
	 * @covers ::has_open_status
	 *
	 * @return void
	 */
	public function test_can_fill(): void {
		$instance = Waiting_List::get_instance();
		$series   = $this->series();
		$draft    = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( $instance->can_fill( $this->single( '+1 day' ) ) );
		$this->assertFalse( $instance->can_fill( $this->single( '-1 day' ) ), 'Ended.' );
		$this->assertFalse( $instance->can_fill( $draft ), 'A draft.' );
		$this->assertFalse( $instance->can_fill( $this->factory()->post->create() ), 'Not an event.' );
		$this->assertTrue( $instance->can_fill( $series, '20990112T190000' ) );
		$this->assertFalse( $instance->can_fill( $series, '20990106T190000' ), 'Not on the schedule.' );
		$this->assertTrue( $instance->has_open_status( $series ) );
		$this->assertFalse( $instance->has_open_status( $draft ) );
	}

	/**
	 * Only occurrences on the schedule that haven't ended are processed, and an event that doesn't repeat always is.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_to_process
	 *
	 * @return void
	 */
	public function test_occurrences_to_process(): void {
		$series = $this->series();
		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$dates  = static fn( int $post_id, ?string $date ): array => Utility::invoke_hidden_method(
			Waiting_List::get_instance(),
			'occurrences_to_process',
			array( $post_id, $date )
		);

		$this->assertSame(
			array( null ),
			$dates( $single, null ),
			'Failed to assert an event without an occurrence fills.'
		);
		$this->assertSame( array( null ), $dates( $this->single( '+1 day' ), null ) );
		$this->assertSame( array(), $dates( $this->single( '-1 day' ), null ), 'An ended event keeps its list.' );
		$this->assertSame( array( '20990105T190000' ), $dates( $series, null ) );
		$this->assertSame( array( '20990112T190000' ), $dates( $series, '20990112T190000' ) );
		$this->assertSame( array(), $dates( $series, '20990106T190000' ), 'Not on the schedule.' );
		$this->assertSame( array(), $dates( $this->series( '2020-01-06' ), '20200106T190000' ), 'Ended.' );
	}

	/**
	 * A canceled occurrence or event fills nothing until it's no longer canceled.
	 *
	 * @since TBD
	 *
	 * @covers ::process_on_restore
	 * @covers ::occurrences_to_process
	 * @covers \GatherPress\Core\Event\Occurrence\Status::set
	 *
	 * @return void
	 */
	public function test_canceled_keeps_its_waiting_list_until_restored(): void {
		$instance = Waiting_List::get_instance();
		$series   = $this->series();
		$override = get_post( Occurrence_Overrides::get_instance()->save( $series, '20990112T190000' ) );
		$rsvp     = new Rsvp( $series, '20990112T190000' );
		$status   = static fn(): string => ( new Rsvp( $series, '20990112T190000' ) )
			->get( 'wait@example.test' )['status'];

		$rsvp->save( 'wait@example.test', 'attending' );
		wp_set_object_terms(
			(int) $rsvp->get( 'wait@example.test' )['comment_id'],
			'waiting_list',
			Status::TAXONOMY
		);

		$this->assertSame( 'waiting_list', $status() );

		Occurrence_Status::set( $override, 'canceled' );

		$this->assertFalse( $instance->can_fill( $series, '20990112T190000' ) );
		$this->assertTrue( $instance->can_fill( $series, '20990119T190000' ), 'Another occurrence.' );

		$instance->process( $series );

		$this->assertSame( 'waiting_list', $status(), 'Nobody is promoted to a canceled occurrence.' );

		Occurrence_Status::set( $override, 'scheduled' );

		$this->assertSame( 'attending', $status(), 'Restoring it fills the spot.' );

		( new Event_Status( $series ) )->set( 'canceled' );

		$this->assertTrue( $instance->can_fill( $series, '20990112T190000' ), 'Kept, though the event is canceled.' );
		$this->assertFalse( $instance->can_fill( $series, '20990119T190000' ), 'It follows the event.' );

		$single = $this->single( '+1 day' );

		( new Event_Status( $single ) )->set( 'canceled' );

		$this->assertFalse( $instance->can_fill( $single ), 'A canceled event.' );

		( new Event_Status( $single ) )->set( 'scheduled' );

		$this->assertTrue( $instance->can_fill( $single ) );
	}
}
