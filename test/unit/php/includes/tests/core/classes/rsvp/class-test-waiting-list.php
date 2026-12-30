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
use GatherPress\Core\Rsvp\Response\State;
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
		// Another class's test may have moderated an attendee.
		Utility::set_and_get_hidden_property( Waiting_List::get_instance(), 'freed', array() );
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
		Utility::set_and_get_hidden_property( Waiting_List::get_instance(), 'freed', array() );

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
	 * A published event repeating every week, at 19:00 UTC or all day.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on  The first occurrence.
	 * @param bool   $is_all_day Optional. Whether the occurrences last all day.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $starts_on = '2099-01-05', bool $is_all_day = false ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on'  => $starts_on,
					'rrule'      => 'FREQ=WEEKLY',
					'is_all_day' => $is_all_day,
					'times'      => $is_all_day ? array() : array( '19:00' ),
					'timezone'   => 'UTC',
					'duration'   => $is_all_day ? 1440 : 60,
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
			array( 'wp_after_insert_post', 'process', 10 ),
			array( 'wp_after_insert_post', 'process_on_status_change', 10 ),
			array( 'set_object_terms', 'process_on_restore', 10 ),
			array( 'transition_comment_status', 'note_status_change', 10 ),
			array( 'deleted_comment', 'note_deletion', 9 ),
			array( 'shutdown', 'fill_freed_spots', 0 ),
			array( Waiting_List::RETRY_ACTION, 'process', 10 ),
		);

		$this->assert_hooks(
			array_map(
				static fn( array $hook ): array => array(
					'type'     => 'action',
					'name'     => $hook[0],
					'priority' => $hook[2],
					'callback' => array( $instance, $hook[1] ),
				),
				$hooks
			),
			$instance
		);
	}

	/**
	 * Save attending RSVPs from new accounts, in order.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param int         $count         How many.
	 * @param string|null $recurrence_id Optional. The occurrence they are for.
	 *
	 * @return int[] The RSVPs' comment IDs. Those past the capacity are on the waiting list.
	 */
	protected function attend( int $post_id, int $count, ?string $recurrence_id = null ): array {
		$ids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = (int) ( new Rsvp( $post_id, $recurrence_id ) )->save( $this->user(), 'attending' )['comment_id'];
		}

		return $ids;
	}

	/**
	 * Whether an RSVP is attending.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP's comment ID.
	 *
	 * @return bool True when it is.
	 */
	protected function is_attending( int $comment_id ): bool {
		return true === is_object_in_term( $comment_id, Status::TAXONOMY, 'attending' );
	}

	/**
	 * Taking an attendee off a full event moves the first in line up once the request ends, however it's done.
	 *
	 * @since TBD
	 *
	 * @covers ::note_status_change
	 * @covers ::note_deletion
	 * @covers ::note_freed_spot
	 * @covers ::fill_freed_spots
	 *
	 * @dataProvider data_moderations
	 *
	 * @param callable $moderate Takes the RSVP's comment ID and takes it off the event.
	 *
	 * @return void
	 */
	public function test_moderating_an_attendee_moves_the_first_in_line_up( callable $moderate ): void {
		$post_id = $this->single( '+1 day' );

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		list( $first, $second, $third, $fourth ) = $this->attend( $post_id, 4 );

		$this->assertFalse( $this->is_attending( $third ), 'The event is full.' );

		$moderate( $first );

		$this->assertFalse( $this->is_attending( $third ), 'Nothing moves until the request ends.' );

		Waiting_List::get_instance()->fill_freed_spots();

		$this->assertTrue( $this->is_attending( $second ) );
		$this->assertTrue( $this->is_attending( $third ), 'The first in line gets the spot.' );
		$this->assertFalse( $this->is_attending( $fourth ), 'One spot was freed, not two.' );
	}

	/**
	 * The ways a moderator, or code, takes an RSVP off an event.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{callable}> The change.
	 */
	public function data_moderations(): array {
		return array(
			'unapprove'         => array( static fn( int $id ) => wp_set_comment_status( $id, 'hold' ) ),
			'spam'              => array( static fn( int $id ) => wp_spam_comment( $id ) ),
			'trash'             => array( static fn( int $id ) => wp_trash_comment( $id ) ),
			'delete for good'   => array( static fn( int $id ) => wp_delete_comment( $id, true ) ),
			'update the status' => array(
				static fn( int $id ) => wp_update_comment(
					array(
						'comment_ID'       => $id,
						'comment_approved' => 0,
					)
				),
			),
		);
	}

	/**
	 * An action on several RSVPs moves up only those still in line when it ends.
	 *
	 * @since TBD
	 *
	 * @covers ::note_freed_spot
	 * @covers ::fill_freed_spots
	 *
	 * @return void
	 */
	public function test_a_bulk_action_moves_up_only_who_is_left_in_line(): void {
		$post_id  = $this->single( '+1 day' );
		$promoted = array();

		add_action(
			'gatherpress_rsvp_waiting_list_promoted',
			static function ( int $post_id, State $state ) use ( &$promoted ): void {
				$promoted[] = (int) $state->comment->comment_ID;
			},
			10,
			2
		);
		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		list( $first, $second, $third, $fourth ) = $this->attend( $post_id, 4 );

		// The third is first in line when the first two go, and is then deleted in the same action.
		foreach ( array( $first, $second, $third ) as $comment_id ) {
			wp_delete_comment( $comment_id, true );
		}

		Waiting_List::get_instance()->fill_freed_spots();
		Waiting_List::get_instance()->fill_freed_spots();

		$this->assertSame( array( $fourth ), $promoted, 'Only the one who gets a spot is told, once.' );
	}

	/**
	 * Moderating someone another request has just moved up frees the spot they got.
	 *
	 * @since TBD
	 *
	 * @covers ::note_status_change
	 * @covers ::note_deletion
	 * @covers ::note_freed_spot
	 *
	 * @dataProvider data_moderation
	 *
	 * @param callable $moderate Takes the RSVP off the list, given its comment ID.
	 *
	 * @return void
	 */
	public function test_moderating_someone_just_moved_up_frees_their_spot( callable $moderate ): void {
		$post_id = $this->single( '+1 day' );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		list( , $waiting ) = $this->attend( $post_id, 2 );

		// Read, and cached, before another request moves them up.
		$this->assertFalse( $this->is_attending( $waiting ) );
		get_the_terms( $waiting, Status::TAXONOMY );

		$from = get_term_by( 'slug', 'waiting_list', Status::TAXONOMY )->term_taxonomy_id;
		$to   = get_term_by( 'slug', 'attending', Status::TAXONOMY )->term_taxonomy_id;

		// As late as another request can: a deletion has started, but the RSVP is still there.
		add_filter(
			'query',
			static function ( string $query ) use ( $from, &$to, $waiting ): string {
				global $wpdb;

				if ( $to && preg_match( "/^(UPDATE|DELETE FROM) `{$wpdb->comments}`/", $query ) ) {
					$set = $to;
					$to  = 0;

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->update(
						$wpdb->term_relationships,
						array( 'term_taxonomy_id' => $set ),
						array(
							'object_id'        => $waiting,
							'term_taxonomy_id' => $from,
						)
					);
				}

				return $query;
			}
		);

		$moderate( $waiting );

		$this->assertSame(
			array( get_current_blog_id() => array( $post_id => array( '' => true ) ) ),
			Utility::get_hidden_property( Waiting_List::get_instance(), 'freed' )
		);

		Waiting_List::get_instance()->fill_freed_spots();
	}

	/**
	 * The ways to take an RSVP off the list.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{callable}>
	 */
	public function data_moderation(): array {
		return array(
			'unapproved' => array( static fn( int $id ) => wp_set_comment_status( $id, 'hold' ) ),
			'spam'       => array( static fn( int $id ) => wp_set_comment_status( $id, 'spam' ) ),
			'deleted'    => array( static fn( int $id ) => wp_delete_comment( $id, true ) ),
		);
	}

	/**
	 * An RSVP that held no spot frees none, so its event isn't processed.
	 *
	 * @since TBD
	 *
	 * @covers ::note_status_change
	 * @covers ::note_deletion
	 * @covers ::note_freed_spot
	 *
	 * @return void
	 */
	public function test_an_rsvp_without_a_spot_frees_none(): void {
		$post_id = $this->single( '+1 day' );
		$freed   = static fn(): array => Utility::get_hidden_property( Waiting_List::get_instance(), 'freed' );

		update_post_meta( $post_id, 'gatherpress_capacity', 2 );

		list( $first, $second, $waiting ) = $this->attend( $post_id, 3 );

		wp_set_comment_status( $waiting, 'hold' );
		$this->assertSame( array(), $freed(), 'On the waiting list.' );

		wp_delete_comment( $waiting, true );
		$this->assertSame( array(), $freed(), 'Already unapproved.' );

		wp_delete_comment( $this->factory()->comment->create( array( 'comment_post_ID' => $post_id ) ), true );
		$this->assertSame( array(), $freed(), 'Not an RSVP.' );

		wp_set_comment_status( $first, 'hold' );
		wp_set_comment_status( $first, 'approve' );
		wp_set_comment_status( $second, 'spam' );
		$this->assertSame(
			array( get_current_blog_id() => array( $post_id => array( '' => true ) ) ),
			$freed(),
			'Once for the event, however many spots.'
		);

		Waiting_List::get_instance()->fill_freed_spots();
		$this->assertSame( array(), $freed() );
	}

	/**
	 * A spot freed on one occurrence fills from that occurrence's waiting list only.
	 *
	 * @since TBD
	 *
	 * @covers ::note_freed_spot
	 * @covers ::fill_freed_spots
	 *
	 * @dataProvider data_series
	 *
	 * @param bool   $is_all_day Whether the occurrences last all day, so their IDs are only digits.
	 * @param string $first      The first occurrence's recurrence ID.
	 * @param string $second     The second occurrence's recurrence ID.
	 *
	 * @return void
	 */
	public function test_a_freed_spot_fills_on_its_own_occurrence(
		bool $is_all_day,
		string $first,
		string $second
	): void {
		$series = $this->series( '2099-01-05', $is_all_day );

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		$on_first  = $this->attend( $series, 2, $first );
		$on_second = $this->attend( $series, 2, $second );

		// Deleted, so the occurrence has to be read before the RSVP's link to it goes.
		wp_delete_comment( $on_second[0], true );
		$this->forget_shown_occurrences();
		Waiting_List::get_instance()->fill_freed_spots();

		$this->assertTrue( $this->is_attending( $on_second[1] ) );
		$this->assertTrue( $this->is_attending( $on_first[0] ) );
		$this->assertFalse( $this->is_attending( $on_first[1] ), 'The other occurrence is still full.' );
	}

	/**
	 * Occurrences with a time, and all-day ones.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{bool, string, string}> Whether they last all day, and two recurrence IDs.
	 */
	public function data_series(): array {
		return array(
			'timed'   => array( false, '20990105T190000', '20990112T190000' ),
			'all day' => array( true, '20990105', '20990112' ),
		);
	}

	/**
	 * A draft, ended or canceled event keeps its waiting list when a moderator frees a spot.
	 *
	 * @since TBD
	 *
	 * @covers ::fill_freed_spots
	 *
	 * @return void
	 */
	public function test_moderating_a_closed_event_moves_no_one_up(): void {
		$draft    = $this->single( '+1 day' );
		$ended    = $this->single( '-1 day' );
		$canceled = $this->single( '+1 day' );

		foreach ( array( $draft, $ended, $canceled ) as $post_id ) {
			update_post_meta( $post_id, 'gatherpress_capacity', 1 );

			$rsvps[ $post_id ] = $this->attend( $post_id, 2 );
		}

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		( new Event_Status( $canceled ) )->set( 'canceled' );

		foreach ( $rsvps as list( $attending, $waiting ) ) {
			wp_set_comment_status( $attending, 'hold' );
			Waiting_List::get_instance()->fill_freed_spots();

			$this->assertFalse( $this->is_attending( $waiting ) );
		}
	}

	/**
	 * Deleting an event deletes its RSVPs one by one, and tells no one they got a spot.
	 *
	 * @since TBD
	 *
	 * @covers ::fill_freed_spots
	 *
	 * @return void
	 */
	public function test_deleting_an_event_moves_no_one_up(): void {
		$post_id  = $this->single( '+1 day' );
		$promoted = did_action( 'gatherpress_rsvp_waiting_list_promoted' );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );
		$this->attend( $post_id, 3 );
		wp_delete_post( $post_id, true );
		Waiting_List::get_instance()->fill_freed_spots();

		$this->assertSame( $promoted, did_action( 'gatherpress_rsvp_waiting_list_promoted' ) );
	}

	/**
	 * A spot freed inside switch_to_blog() fills on its own site.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::note_freed_spot
	 * @covers ::fill_freed_spots
	 *
	 * @return void
	 */
	public function test_a_freed_spot_fills_on_its_own_site(): void {
		$site_id = $this->factory()->blog->create();

		switch_to_blog( $site_id );

		// Without a date, so the new site doesn't need the events table.
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		list( $first, $second ) = $this->attend( $post_id, 2 );

		wp_set_comment_status( $first, 'hold' );
		restore_current_blog();

		Waiting_List::get_instance()->fill_freed_spots();

		$this->assertNotSame( $site_id, get_current_blog_id() );

		switch_to_blog( $site_id );

		$is_attending = $this->is_attending( $second );

		restore_current_blog();

		$this->assertTrue( $is_attending );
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
		$past = static fn( ?Occurrence $occurrence, int $post_id, string $wanted ): ?Occurrence => $ended === $wanted
			? new Occurrence(
				$post_id,
				$wanted,
				new DateTimeImmutable( '-2 hours', new DateTimeZone( 'UTC' ) ),
				new DateTimeImmutable( '-1 hour', new DateTimeZone( 'UTC' ) )
			)
			: $occurrence;

		add_filter( 'gatherpress_event_occurrence_by_recurrence_id', $past, 10, 3 );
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
		remove_filter( 'gatherpress_event_occurrence_by_recurrence_id', $past, 10 );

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
			do_action( 'gatherpress_rsvp_waiting_list_process', $post_id, null, 1 );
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
	 * An event another request unpublishes while the fill waits for the lock moves no one up.
	 *
	 * @since TBD
	 *
	 * @covers ::process
	 * @covers \GatherPress\Core\Rsvp\Rsvp::promote_waiting_list
	 * @covers \GatherPress\Core\Rsvp\Rsvp::fresh_has_open_status
	 *
	 * @dataProvider data_statuses_saved_meanwhile
	 *
	 * @param string $status  The status the other request saves.
	 * @param int    $waiting How many are on the waiting list afterwards.
	 *
	 * @return void
	 */
	public function test_reads_the_status_under_the_lock( string $status, int $waiting ): void {
		global $wpdb;

		$rosters  = array(
			'event'      => array( $this->single( '+1 day' ), null ),
			'occurrence' => array( $this->series(), '20990112T190000' ),
		);
		$promoted = 0;

		add_action(
			'gatherpress_rsvp_waiting_list_promoted',
			static function () use ( &$promoted ): void {
				++$promoted;
			}
		);

		foreach ( $rosters as $name => list( $post_id, $recurrence_id ) ) {
			update_post_meta( $post_id, 'gatherpress_capacity', 1 );
			$this->attend( $post_id, 2, $recurrence_id );
			update_post_meta( $post_id, 'gatherpress_capacity', 2 );

			// Saved past this request's cache, once process() has checked the status and asks for the lock.
			$save_status = static function ( string $query ) use ( $wpdb, $post_id, $status ): string {
				if ( str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $post_id ) );
				}

				return $query;
			};

			$promoted = 0;

			add_filter( 'query', $save_status );
			Waiting_List::get_instance()->process( $post_id, $recurrence_id );
			remove_filter( 'query', $save_status );

			$this->assertSame( $status, get_post_status( $post_id ), "Failed to assert the {$name}'s status is read." );
			$this->assertSame(
				$waiting,
				( new Rsvp( $post_id, $recurrence_id ) )->responses()['waiting_list']['count'],
				"Failed to assert who is left on the {$name}'s waiting list."
			);
			$this->assertSame( 1 - $waiting, $promoted, "Failed to assert who the {$name} tells they moved up." );
		}
	}

	/**
	 * Data provider for test_reads_the_status_under_the_lock.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, int}>
	 */
	public function data_statuses_saved_meanwhile(): array {
		return array(
			'a draft keeps its waiting list'         => array( 'draft', 1 ),
			'a trashed event keeps its waiting list' => array( 'trash', 1 ),
			'a private event still fills its spots'  => array( 'private', 0 ),
		);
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
