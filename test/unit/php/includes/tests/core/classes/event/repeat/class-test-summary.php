<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Summary.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Summary as Repeat_Summary;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Summary.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Summary
 */
class Test_Summary extends Base {

	/**
	 * Reset the current dates.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		update_option( 'date_format', 'F j, Y' );
	}

	/**
	 * Clear the date the tests set on the singleton.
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
	 * A rule from an RRULE.
	 *
	 * @since TBD
	 *
	 * @param string|null $rrule   The RRULE, or null for a single date.
	 * @param string|null $ends_on The last date, if any.
	 *
	 * @return Rule The rule.
	 */
	protected function rule( ?string $rrule, ?string $ends_on = null ): Rule {
		return Rule::from_meta(
			array(
				'starts_on' => '2026-11-30',
				'ends_on'   => $ends_on,
				'rrule'     => $rrule,
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			)
		);
	}

	/**
	 * An event's sentence, or an empty string when it has no summary.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return string The sentence.
	 */
	protected function sentence( Event $event ): string {
		return Repeat_Summary::for_event( $event )?->sentence() ?? '';
	}

	/**
	 * Each frequency and form reads as a sentence.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::sentence
	 * @covers ::phrase
	 * @covers ::weekly_phrase
	 * @covers ::monthly_phrase
	 * @covers ::on_ordinal_weekday
	 * @covers ::on_weekday
	 * @covers ::list_of
	 *
	 * @return void
	 */
	public function test_of_rule(): void {
		$cases = array(
			'FREQ=DAILY'                           => 'Every day.',
			'FREQ=DAILY;INTERVAL=3'                => 'Every 3 days.',
			'FREQ=WEEKLY;BYDAY=MO'                 => 'Every week on Monday.',
			'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR'   => 'Every 2 weeks on Monday and Friday.',
			'FREQ=WEEKLY;BYDAY=MO,WE,FR'           => 'Every week on Monday, Wednesday and Friday.',
			'FREQ=MONTHLY;BYMONTHDAY=5'            => 'Every month on day 5.',
			'FREQ=MONTHLY;INTERVAL=2;BYMONTHDAY=5' => 'Every 2 months on day 5.',
			'FREQ=MONTHLY;BYDAY=1FR'               => 'Every month on the first Friday.',
			'FREQ=MONTHLY;BYDAY=2FR'               => 'Every month on the second Friday.',
			'FREQ=MONTHLY;BYDAY=3FR'               => 'Every month on the third Friday.',
			'FREQ=MONTHLY;BYDAY=4FR'               => 'Every month on the fourth Friday.',
			'FREQ=MONTHLY;INTERVAL=3;BYDAY=-1TH'   => 'Every 3 months on the last Thursday.',
			'FREQ=WEEKLY;BYDAY=TU,TH,SA,SU'        => 'Every week on Tuesday, Thursday, Saturday and Sunday.',
			'FREQ=MONTHLY;BYDAY=2MO'               => 'Every month on the second Monday.',
			'FREQ=MONTHLY;BYDAY=2TU'               => 'Every month on the second Tuesday.',
			'FREQ=MONTHLY;BYDAY=2WE'               => 'Every month on the second Wednesday.',
			'FREQ=MONTHLY;BYDAY=2TH'               => 'Every month on the second Thursday.',
			'FREQ=MONTHLY;BYDAY=2SA'               => 'Every month on the second Saturday.',
			'FREQ=MONTHLY;BYDAY=2SU'               => 'Every month on the second Sunday.',
			'FREQ=YEARLY'                          => 'Every year.',
			'FREQ=YEARLY;INTERVAL=2'               => 'Every 2 years.',
		);

		foreach ( $cases as $rrule => $sentence ) {
			$this->assertSame( $sentence, ( new Repeat_Summary( $this->rule( $rrule ) ) )->sentence(), $rrule );
		}

		$this->assertSame(
			'Every week on Monday, until March 1, 2027.',
			( new Repeat_Summary( $this->rule( 'FREQ=WEEKLY;BYDAY=MO', '2027-03-01' ) ) )->sentence()
		);
	}

	/**
	 * Unknown places and codes fall back.
	 *
	 * @since TBD
	 *
	 * @covers ::on_ordinal_weekday
	 * @covers ::on_weekday
	 * @covers ::list_of
	 *
	 * @return void
	 */
	public function test_fallbacks(): void {
		$this->assertSame( '', Repeat_Summary::on_ordinal_weekday( 5, 'MO' ) );
		$this->assertSame( 'XX', Repeat_Summary::on_weekday( 'XX' ) );
		$this->assertSame( '', Repeat_Summary::list_of( array() ) );
		$this->assertSame( 'Sunday', Repeat_Summary::list_of( array( 'Sunday' ) ) );
	}

	/**
	 * An event describes the rule of the date it shows, or the one running today, or its last.
	 *
	 * @since TBD
	 *
	 * @covers ::for_event
	 * @covers ::rule_for
	 * @covers ::today
	 *
	 * @return void
	 */
	public function test_for_event(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$event   = new Event( $post_id );
		$base    = array(
			'times'    => array( '19:00' ),
			'timezone' => 'UTC',
			'duration' => 60,
		);

		$this->assertSame( '', $this->sentence( $event ), 'No rules.' );

		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-03-30',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				),
				$base + array(
					'starts_on' => '2020-04-02',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
				),
			)
		);

		$this->assertSame( 'Every week on Thursday.', $this->sentence( $event ), 'The rule running today.' );

		Current_Occurrence::get_instance()->set(
			$post_id,
			array(
				'recurrence_id'      => '20200113T190000',
				'datetime_start'     => '2020-01-13 19:00:00',
				'datetime_start_gmt' => '2020-01-13 19:00:00',
				'datetime_end'       => '2020-01-13 20:00:00',
				'datetime_end_gmt'   => '2020-01-13 20:00:00',
				'timezone'           => 'UTC',
			)
		);

		$this->assertSame(
			'Every week on Monday, until March 30, 2020.',
			$this->sentence( $event ),
			"The shown date's rule."
		);

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-03-30',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				),
			)
		);

		$this->assertSame(
			'Every week on Monday, until March 30, 2020.',
			$this->sentence( $event ),
			'The last rule, once every rule has ended.'
		);

		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-01-06',
					'rrule'     => null,
				),
			)
		);

		$this->assertSame( '', $this->sentence( $event ), 'A single date.' );
		// A one-off date, then a weekly rule from a later date.
		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-01-02',
					'rrule'     => null,
				),
				$base + array(
					'starts_on' => '2020-04-02',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
				),
			)
		);
		Current_Occurrence::get_instance()->set(
			$post_id,
			array(
				'recurrence_id'      => '20200102T190000',
				'datetime_start'     => '2020-01-02 19:00:00',
				'datetime_start_gmt' => '2020-01-02 19:00:00',
				'datetime_end'       => '2020-01-02 20:00:00',
				'datetime_end_gmt'   => '2020-01-02 20:00:00',
				'timezone'           => 'UTC',
			)
		);

		$this->assertSame( '', $this->sentence( $event ), 'The one-off date that came first.' );

		// A shown date after an earlier rule ends is the later rule's.
		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-03-30',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				),
				$base + array(
					'starts_on' => '2020-04-06',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				),
			)
		);
		Current_Occurrence::get_instance()->set(
			$post_id,
			array(
				'recurrence_id'      => '20200413T190000',
				'datetime_start'     => '2020-04-13 19:00:00',
				'datetime_start_gmt' => '2020-04-13 19:00:00',
				'datetime_end'       => '2020-04-13 20:00:00',
				'datetime_end_gmt'   => '2020-04-13 20:00:00',
				'timezone'           => 'UTC',
			)
		);

		$this->assertSame( 'Every week on Monday.', $this->sentence( $event ), 'After the earlier rule.' );

		// Ended rules saved out of order: the last to end, not the last saved.
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		$event->rules()->replace(
			array(
				$base + array(
					'starts_on' => '2020-04-02',
					'ends_on'   => '2020-06-25',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=TH',
				),
				$base + array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-03-30',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				),
			)
		);

		$this->assertSame(
			'Every week on Thursday, until June 25, 2020.',
			$this->sentence( $event ),
			'Out of order.'
		);

		// Two rules with dates on one day: each date is its own rule's.
		$event->rules()->replace(
			array(
				array(
					'starts_on' => '2020-01-06',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '10:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
				array(
					'starts_on' => '2020-01-06',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$by_key = array(
			'20200113T100000' => 'Every week on Monday.',
			'20200113T180000' => 'Every day.',
		);

		foreach ( $by_key as $key => $sentence ) {
			Current_Occurrence::get_instance()->set( $post_id, array( 'recurrence_id' => $key ) );

			$this->assertSame( $sentence, $this->sentence( $event ), $key );
		}
	}
}
