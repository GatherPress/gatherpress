<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Schedule_Change_Targets and Schedule_Change_Choice.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Rsvp\Schedule_Change_Choice as Choice;
use GatherPress\Core\Rsvp\Schedule_Change_Targets as Targets;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Event\Repeat\Repeat_Preview_Fixture;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Schedule_Change_Targets.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Schedule_Change_Targets
 */
class Test_Schedule_Change_Targets extends Base {

	/**
	 * The series the tests need.
	 */
	use Repeat_Preview_Fixture;

	/**
	 * A rule at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on The first date.
	 * @param string $rrule     The recurrence rule.
	 *
	 * @return Rule The rule.
	 */
	protected function rule( string $starts_on, string $rrule ): Rule {
		$rule = Rule::from_meta(
			array(
				'starts_on' => $starts_on,
				'rrule'     => $rrule,
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			)
		);

		$this->assertInstanceOf( Rule::class, $rule );

		return $rule;
	}

	/**
	 * The next occurrence and the same month's nearest, on either side, for a removed one.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::find
	 * @covers ::next
	 * @covers ::same_month
	 * @covers ::open_between
	 *
	 * @return void
	 */
	public function test_find(): void {
		$this->extend_index_horizon();

		$post_id = $this->series();
		$removed = ( new Event( $post_id ) )->occurrences()->find( '20990119T190000' );
		// Every three weeks: January 5 and 26, February 16 and so on.
		$rules   = array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;INTERVAL=3' ) );
		$targets = new Targets( $post_id, $rules );

		$this->assertSame( '20990126T190000', $targets->find( Choice::NEXT, $removed )?->recurrence_id );
		$this->assertSame( '20990126T190000', $targets->find( Choice::SAME_MONTH, $removed )?->recurrence_id );
		$this->assertNull( $targets->find( Choice::KEEP, $removed ) );
		$this->assertNull( $targets->find( Choice::CANCEL, $removed ) );

		// Canceling the nearest one leaves the others.
		$override = get_post( Occurrence_Overrides::get_instance()->save( $post_id, '20990126T190000' ) );

		$this->assertTrue( Occurrence_Status::set( $override, 'canceled' ) );
		$targets = new Targets( $post_id, $rules );

		$this->assertSame( '20990216T190000', $targets->find( Choice::NEXT, $removed )?->recurrence_id );
		$this->assertSame( '20990105T190000', $targets->find( Choice::SAME_MONTH, $removed )?->recurrence_id );

		$targets = new Targets( $post_id, array( $this->rule( '2099-02-03', 'FREQ=MONTHLY' ) ) );

		$this->assertNull( $targets->find( Choice::SAME_MONTH, $removed ), 'January has none.' );
	}

	/**
	 * Past the horizon only the series' first occurrence takes RSVPs, and a schedule can have none.
	 *
	 * @since TBD
	 *
	 * @covers ::open_between
	 *
	 * @return void
	 */
	public function test_past_the_horizon(): void {
		$post_id = $this->series();
		$removed = ( new Event( $post_id ) )->occurrences()->find( '20990119T190000' );
		$later   = new Targets( $post_id, array( $this->rule( '2099-01-27', 'FREQ=WEEKLY' ) ) );
		$before  = new Targets( $post_id, array( $this->rule( '2099-01-06', 'FREQ=WEEKLY' ) ) );
		$none    = new Targets( $post_id, array() );

		$this->assertSame( '20990127T190000', $later->find( Choice::NEXT, $removed )?->recurrence_id );
		$this->assertSame( '20990127T190000', $later->find( Choice::SAME_MONTH, $removed )?->recurrence_id );
		$this->assertNull( $before->find( Choice::NEXT, $removed ) );
		$this->assertSame( '20990106T190000', $before->find( Choice::SAME_MONTH, $removed )?->recurrence_id );
		$this->assertNull( $none->find( Choice::NEXT, $removed ) );

		$from = $removed->start->modify( '-1 month' );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $later, 'open_between', array( $from, $removed->start ) ),
			'The first occurrence is after the range.'
		);
	}

	/**
	 * Occurrences with RSVPs turned off are passed over.
	 *
	 * @since TBD
	 *
	 * @covers ::takes_rsvps
	 *
	 * @return void
	 */
	public function test_takes_rsvps(): void {
		$this->extend_index_horizon();

		$post_id = $this->series();
		$events  = ( new Event( $post_id ) )->occurrences();
		$takes   = static fn( string $id ): bool => Utility::invoke_hidden_method(
			new Targets( $post_id, array() ),
			'takes_rsvps',
			array( $events->find( $id ) )
		);

		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		$modes = array(
			'enabled'            => true,
			'disabled'           => false,
			'per_event_enabled'  => true,
			'per_event_disabled' => false,
		);

		foreach ( $modes as $mode => $expected ) {
			Settings::get_instance()->set( 'rsvp_mode', $mode );
			$this->assertSame( $expected, $takes( '20990126T190000' ), $mode );
		}

		$override = Occurrence_Overrides::get_instance()->save( $post_id, '20990126T190000' );

		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '1' );
		update_post_meta( $override, 'gatherpress_enable_rsvp', '0' );

		$this->assertFalse( $takes( '20990126T190000' ), 'Its own setting.' );
		$this->assertTrue( $takes( '20990119T190000' ), 'The event\'s setting.' );

		$targets = new Targets( $post_id, array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;INTERVAL=3' ) ) );
		$found   = $targets->find( Choice::NEXT, $events->find( '20990119T190000' ) );

		$this->assertSame( '20990216T190000', $found?->recurrence_id );
	}

	/**
	 * The search goes on past many occurrences without RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::next
	 *
	 * @return void
	 */
	public function test_next_searches_to_the_horizon(): void {
		$this->extend_index_horizon();
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );

		$post_id = $this->series( array( 'rrule' => 'FREQ=DAILY' ) );

		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '0' );

		$rules    = ( new Event( $post_id ) )->rules()->all();
		$removed  = ( new Event( $post_id ) )->occurrences()->find( '20990106T190000' );
		$override = Occurrence_Overrides::get_instance()->save( $post_id, '20990601T190000' );

		$this->assertNull( ( new Targets( $post_id, $rules ) )->find( Choice::SAME_MONTH, $removed ) );

		update_post_meta( $override, 'gatherpress_enable_rsvp', '1' );

		$found = ( new Targets( $post_id, $rules ) )->find( Choice::NEXT, $removed );

		$this->assertSame( '20990601T190000', $found?->recurrence_id );
	}

	/**
	 * A change not saved yet reads an override on the occurrence it would move to.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::carried
	 * @covers ::is_canceled
	 *
	 * @return void
	 */
	public function test_moved_overrides(): void {
		$this->extend_index_horizon();

		$post_id  = $this->series();
		$removed  = ( new Event( $post_id ) )->occurrences()->find( '20990112T190000' );
		$rules    = array( $this->rule( '2099-01-07', 'FREQ=WEEKLY' ) );
		$override = Occurrence_Overrides::get_instance()->save( $post_id, '20990119T190000' );
		$next     = static fn( array $moved ): ?string => ( new Targets( $post_id, $rules, $moved ) )
			->find( Choice::NEXT, $removed )?->recurrence_id;

		Occurrence_Status::set( get_post( $override ), 'canceled' );

		$this->assertSame( '20990114T190000', $next( array() ) );
		$this->assertSame( '20990121T190000', $next( array( '20990119T190000' => '20990114T190000' ) ) );

		// A draft that moves there takes the canceled one's place, and has no say itself.
		$draft = Occurrence_Overrides::get_instance()->save( $post_id, '20990126T190000' );

		$this->assertTrue(
			Occurrence_Overrides::get_instance()->carry(
				true,
				$post_id,
				array( '20990119T190000' => '20990114T190000' )
			)
		);
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( '20990121T190000', $next( array() ) );
		$this->assertSame( '20990114T190000', $next( array( '20990126T190000' => '20990114T190000' ) ) );
	}

	/**
	 * An occurrence's own choice comes first, then the default, then keeping its RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Choice::for_occurrence
	 * @covers \GatherPress\Core\Rsvp\Schedule_Change_Choice::schema
	 *
	 * @return void
	 */
	public function test_choice(): void {
		$choices = array(
			'default'     => 'next',
			'occurrences' => array( 'A' => 'cancel' ),
		);

		$this->assertSame( Choice::CANCEL, Choice::for_occurrence( $choices, 'A' ) );
		$this->assertSame( Choice::NEXT, Choice::for_occurrence( $choices, 'B' ) );
		$this->assertSame( Choice::CANCEL, Choice::for_occurrence( $choices, 'a' ) );
		// An all-day ID is a number, so PHP makes it an integer key.
		$this->assertSame(
			Choice::NEXT,
			Choice::for_occurrence( array( 'occurrences' => array( '20990112' => 'next' ) ), '20990112' )
		);
		$this->assertSame( Choice::KEEP, Choice::for_occurrence( array(), 'A' ) );
		$this->assertSame( Choice::KEEP, Choice::for_occurrence( array( 'default' => 1 ), 'A' ) );

		$schema = Choice::schema();

		$this->assertTrue( rest_validate_value_from_schema( $choices, $schema ) );
		$this->assertTrue( rest_validate_value_from_schema( null, $schema ) );
		$this->assertWPError( rest_validate_value_from_schema( array( 'default' => 'other' ), $schema ) );
		$this->assertWPError(
			rest_validate_value_from_schema( array( 'occurrences' => array( 'A' => 'other' ) ), $schema )
		);
	}

	/**
	 * An occurrence moved on its own is offered at its own date, before and after a change carries it.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::open_between
	 *
	 * @return void
	 */
	public function test_occurrence_moved_on_its_own(): void {
		$this->extend_index_horizon();

		$post_id  = $this->series();
		$removed  = ( new Event( $post_id ) )->occurrences()->find( '20990112T190000' );
		$override = Occurrence_Overrides::get_instance()->save( $post_id, '20990119T190000' );
		$dates    = array(
			'start' => '2099-01-29 19:00:00',
			'end'   => '2099-01-29 20:00:00',
		);

		$this->assertTrue( ( new Move( get_post( $override ) ) )->set( $dates ) );

		$mondays    = new Targets( $post_id, array( $this->rule( '2099-01-19', 'FREQ=WEEKLY' ) ) );
		$wednesdays = new Targets(
			$post_id,
			array( $this->rule( '2099-01-21', 'FREQ=WEEKLY' ) ),
			array( '20990119T190000' => '20990121T190000' )
		);

		$this->assertSame( '20990126T190000', $mondays->find( Choice::NEXT, $removed )?->recurrence_id );
		$this->assertSame( '20990128T190000', $wednesdays->find( Choice::NEXT, $removed )?->recurrence_id );
	}
}
