<?php
/**
 * Class handles unit tests for GatherPress\Core\Commands\Event_Cli.
 *
 * @package GatherPress\Core
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Commands;

use GatherPress\Core\Commands\Event_Cli;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Counts as Rsvp_Counts;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Block.
 *
 * @coversDefaultClass \GatherPress\Core\Commands\Event_Cli
 */
class Test_Event_Cli extends Base {

	/**
	 * Coverage for rsvp.
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp(): void {
		$cli_event  = new Event_Cli();
		$event      = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$user       = $this->mock->user()->get();
		$status     = 'not_attending';
		$assoc_args = array(
			'event_id' => $event->ID,
			'user_id'  => $user->ID,
			'status'   => $status,
		);

		$output  = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), array( array(), $assoc_args ) );
		$expects = sprintf(
			'Success: The RSVP status for Event ID "%1$d" has been successfully set to "%2$s" for User ID "%3$d".',
			$event->ID,
			$status,
			$user->ID,
		);

		$this->assertSame( $expects, $output, 'Failed to assert output matches.' );

		// The event doesn't allow anonymous RSVPs, so it says so rather than saving the name.
		$assoc_args['anonymous'] = 1;

		$output = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), array( array(), $assoc_args ) );

		$this->assertSame(
			sprintf(
				'Error: Event ID "%1$d" does not allow anonymous RSVPs, so the RSVP for User ID "%2$d" was not saved.',
				$event->ID,
				$user->ID
			),
			trim( $output )
		);
	}

	/**
	 * A change without `--anonymous` keeps what the attendee chose.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_keeps_an_attendee_anonymous(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory->user->create();
		$rsvp    = new Rsvp( $post_id );
		$run     = static fn( array $args ): string => Utility::buffer_and_return(
			array( new Event_Cli(), 'rsvp' ),
			array(
				array(),
				$args + array(
					'event_id' => $post_id,
					'user_id'  => $user_id,
				),
			)
		);

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		$rsvp->save( $user_id, 'waiting_list', 1 );

		// WP-CLI runs as nobody.
		wp_set_current_user( 0 );

		$this->assertStringStartsWith( 'Success:', $run( array() ) );
		$this->assertTrue( $rsvp->get( $user_id )['anonymous'] );

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 0 );
		$this->assertStringStartsWith( 'Success:', $run( array() ), 'Also once the event stops allowing it.' );
		$this->assertTrue( $rsvp->get( $user_id )['anonymous'] );
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );

		$run( array( 'anonymous' => '0' ) );
		$this->assertFalse( $rsvp->get( $user_id )['anonymous'], 'Asked for by name.' );
	}

	/**
	 * A change without `--anonymous` keeps the choice an attendee makes just before it is saved.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_keeps_a_choice_made_meanwhile(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory->user->create();
		$rsvp    = new Rsvp( $post_id );
		$run     = static fn(): string => Utility::buffer_and_return(
			array( new Event_Cli(), 'rsvp' ),
			array(
				array(),
				array(
					'event_id' => $post_id,
					'user_id'  => $user_id,
				),
			)
		);

		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 1 );
		wp_set_current_user( 0 );

		$rsvp->save( $user_id, 'waiting_list' );
		$this->assertFalse( $rsvp->get( $user_id )['anonymous'] );
		$this->choose_anonymity_before_lock( $post_id, $user_id, true );
		$this->assertStringStartsWith( 'Success:', $run() );
		$this->assertTrue( $rsvp->get( $user_id )['anonymous'], 'They hid their name meanwhile.' );

		// Also once the event stops allowing it, which would refuse a request to be anonymous.
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', 0 );
		$this->choose_anonymity_before_lock( $post_id, $user_id, false );
		$this->assertStringStartsWith( 'Success:', $run() );
		$this->assertFalse( $rsvp->get( $user_id )['anonymous'], 'They showed their name meanwhile.' );
	}

	/**
	 * Coverage for rsvp against a post type without RSVP support.
	 *
	 * @since 0.36.0
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_without_rsvp_support(): void {
		$cli_event  = new Event_Cli();
		$post       = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$user       = $this->mock->user()->get();
		$assoc_args = array(
			'event_id' => $post->ID,
			'user_id'  => $user->ID,
		);

		$output  = Utility::buffer_and_return(
			array( $cli_event, 'rsvp' ),
			array( array(), $assoc_args )
		);
		$expects = sprintf(
			'Error: Event ID "%d" does not exist or does not support RSVPs.',
			$post->ID
		);

		$this->assertSame(
			$expects,
			trim( $output ),
			'Failed to assert RSVP support error output matches.'
		);
		$this->assertEmpty(
			get_comments( array( 'post_id' => $post->ID ) ),
			'Failed to assert no RSVP was saved.'
		);
	}

	/**
	 * An RSVP from the command line goes to the occurrence asked for, and an occurrence the event lacks is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_to_an_occurrence(): void {
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();

		$cli_event = new Event_Cli();
		$user      = $this->mock->user()->get();
		$post_id   = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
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
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$rsvp = static fn( string $date ): array => array(
			array(),
			array(
				'event_id'   => $post_id,
				'user_id'    => $user->ID,
				'occurrence' => $date,
			),
		);

		Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '20990112T190000' ) );

		$this->assertSame(
			'attending',
			( new Rsvp( $post_id, '20990112T190000' ) )->get( $user->ID )['status'],
			'Saved to the occurrence asked for.'
		);
		$this->assertNull( ( new Rsvp( $post_id, '20990105T190000' ) )->get( $user->ID ), 'Not the first occurrence.' );

		$output = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '20990113T190000' ) );

		$this->assertSame(
			sprintf( 'Error: Event ID "%d" has no occurrence "20990113T190000".', $post_id ),
			trim( $output )
		);
		$output = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '0' ) );

		$this->assertSame( sprintf( 'Error: Event ID "%d" has no occurrence "0".', $post_id ), trim( $output ) );

		// An occurrence on an event that doesn't repeat is refused, and nothing is saved. Someone else's,
		// as the author of a published event is on its list.
		$one_off = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_author' => $this->factory()->user->create(),
			)
		);
		$output  = Utility::buffer_and_return(
			array( $cli_event, 'rsvp' ),
			array(
				array(),
				array(
					'event_id'   => $one_off,
					'user_id'    => $user->ID,
					'occurrence' => '20990112T190000',
				),
			)
		);

		$this->assertSame(
			sprintf( 'Error: Event ID "%d" has no occurrence "20990112T190000".', $one_off ),
			trim( $output )
		);
		$this->assertNull( ( new Rsvp( $one_off ) )->get( $user->ID ) );

		// A save that fails, here as the occurrence link can't be written, is reported.
		$break  = static fn( string $query ): string => str_starts_with( $query, 'REPLACE INTO' ) ? 'NOT SQL' : $query;
		$output = Utility::buffer_and_return(
			static function () use ( $cli_event, $rsvp, $break ): void {
				global $wpdb;

				$suppressed = $wpdb->suppress_errors( true );
				add_filter( 'query', $break );

				try {
					$cli_event->rsvp( ...$rsvp( '20990119T190000' ) );
				} finally {
					remove_filter( 'query', $break );
					$wpdb->suppress_errors( $suppressed );
				}
			}
		);

		$this->assertSame(
			sprintf( 'Error: The RSVP for Event ID "%d" could not be saved for User ID "%d".', $post_id, $user->ID ),
			trim( $output )
		);
	}

	/**
	 * The command line adds someone before RSVPs open and after they close, for one occurrence too.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_outside_the_rsvp_window(): void {
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();

		$users   = $this->factory()->user->create_many( 3 );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$add     = static fn( int $user_id, array $more = array() ): string => Utility::buffer_and_return(
			array( new Event_Cli(), 'rsvp' ),
			array(
				array(),
				array(
					'event_id' => $post_id,
					'user_id'  => $user_id,
				) + $more,
			)
		);

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', time() + 3 * HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', time() + 5 * HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '1*1' );
		$this->assertStringStartsWith( 'Success:', $add( $users[0] ), 'Before RSVPs open.' );

		update_post_meta( $post_id, Rsvp::CLOSES_BEFORE_META, '4*1' );
		$this->assertStringStartsWith( 'Success:', $add( $users[1] ), 'After RSVPs close.' );
		$this->assertSame( 'attending', ( new Rsvp( $post_id ) )->get( $users[0] )['status'] );
		$this->assertSame( 'attending', ( new Rsvp( $post_id ) )->get( $users[1] )['status'] );

		( new Event( $post_id ) )->rules()->replace(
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

		$date = '20990112T190000';

		$this->assertStringStartsWith(
			'Success:',
			$add( $users[2], array( 'occurrence' => $date ) ),
			'For one occurrence.'
		);
		$this->assertSame( 'attending', ( new Rsvp( $post_id, $date ) )->get( $users[2] )['status'] );
	}

	/**
	 * Coverage for recount_rsvps.
	 *
	 * @since TBD
	 *
	 * @covers ::recount_rsvps
	 *
	 * @return void
	 */
	public function test_recount_rsvps(): void {
		global $wpdb;

		$command = array( new Event_Cli(), 'recount_rsvps' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$stored  = static fn(): string => (string) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT approved FROM %i WHERE post_id = %d', Rsvp_Counts::table(), $post_id )
		);

		$this->assertTrue( Rsvp_Counts::get_instance()->fill() );

		// Added in the database, so nothing counts it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$wpdb->comments,
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '1',
				'comment_content'  => '',
				'comment_author'   => '',
			)
		);

		$this->assertSame( '', $stored() );
		$this->assertSame(
			'Success: The RSVPs of every event have been counted again.',
			trim( Utility::buffer_and_return( $command ) )
		);
		$this->assertSame( '1', $stored() );

		$fail = static fn( string $query ): string => str_contains( $query, 'GET_LOCK' ) ? 'SELECT 0' : $query;

		add_filter( 'query', $fail );

		$output = Utility::buffer_and_return( $command );

		remove_filter( 'query', $fail );

		$this->assertSame( 'Error: The RSVPs could not be counted.', trim( $output ) );
	}
}
