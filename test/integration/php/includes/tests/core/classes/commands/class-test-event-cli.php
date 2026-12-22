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
	 * An RSVP from the command line goes to the date asked for, and a date the event lacks is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::rsvp
	 *
	 * @return void
	 */
	public function test_rsvp_to_a_date(): void {
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();

		$cli_event = new Event_Cli();
		$user      = $this->mock->user()->get();
		$post_id   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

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
				'event_id' => $post_id,
				'user_id'  => $user->ID,
				'date'     => $date,
			),
		);

		Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '20990112T190000' ) );

		$this->assertSame(
			'attending',
			( new Rsvp( $post_id, '20990112T190000' ) )->get( $user->ID )['status'],
			'Saved to the date asked for.'
		);
		$this->assertNull( ( new Rsvp( $post_id, '20990105T190000' ) )->get( $user->ID ), 'Not the first date.' );

		$output = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '20990113T190000' ) );

		$this->assertSame(
			sprintf( 'Error: Event ID "%d" has no date "20990113T190000".', $post_id ),
			trim( $output )
		);
		$output = Utility::buffer_and_return( array( $cli_event, 'rsvp' ), $rsvp( '0' ) );

		$this->assertSame( sprintf( 'Error: Event ID "%d" has no date "0".', $post_id ), trim( $output ) );

		// A date on an event that doesn't repeat is refused, and nothing is saved.
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$output  = Utility::buffer_and_return(
			array( $cli_event, 'rsvp' ),
			array(
				array(),
				array(
					'event_id' => $one_off,
					'user_id'  => $user->ID,
					'date'     => '20990112T190000',
				),
			)
		);

		$this->assertSame(
			sprintf( 'Error: Event ID "%d" has no date "20990112T190000".', $one_off ),
			trim( $output )
		);
		$this->assertNull( ( new Rsvp( $one_off ) )->get( $user->ID ) );

		// A save that fails, here as the date link can't be written, is reported.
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
}
