<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Occurrences.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Permalink;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionClass;

/**
 * Class Test_Occurrences.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Occurrences
 */
class Test_Occurrences extends Base {

	use Move_Fixture;

	/**
	 * Clear the filters a test added.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_all_filters( 'gatherpress_event_occurrences' );
		remove_all_filters( 'gatherpress_event_occurrence_by_recurrence_id' );
		remove_all_filters( 'gatherpress_event_occurrence_primary' );

		parent::tear_down();
	}

	/**
	 * An event with occurrences, 8:00 PM to 10:00 PM on December 11, 2026 in New York.
	 *
	 * @since TBD
	 *
	 * @param bool $all_day Whether the event lasts all day.
	 *
	 * @return int The event post ID.
	 */
	protected function event( bool $all_day = false ): int {
		$post_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		if ( $all_day ) {
			update_post_meta( $post_id, 'gatherpress_is_all_day', 1 );
		}

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2026-12-11 20:00:00',
				'datetime_end'   => '2026-12-11 22:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		return $post_id;
	}

	/**
	 * An event's occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return Occurrences The occurrences.
	 */
	protected function occurrences( int $post_id ): Occurrences {
		return ( new Event( $post_id ) )->occurrences();
	}

	/**
	 * An event's occurrences in December 2026.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return Occurrence[] The occurrences.
	 */
	protected function december( int $post_id ): array {
		return $this->occurrences( $post_id )->in_range( $this->utc( '2026-12-01' ), $this->utc( '2027-01-01' ) );
	}

	/**
	 * An occurrence in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $datetime The occurrence.
	 *
	 * @return DateTimeImmutable The date.
	 */
	protected function utc( string $datetime ): DateTimeImmutable {
		return new DateTimeImmutable( $datetime, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The key is the local start, or the local date for an all-day occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::recurrence_id
	 *
	 * @return void
	 */
	public function test_recurrence_id(): void {
		$start = new DateTimeImmutable( '2026-12-11 20:00:00', new DateTimeZone( 'America/New_York' ) );

		$this->assertSame( '20261211T200000', Occurrences::recurrence_id( $start ) );
		$this->assertSame( '20261211', Occurrences::recurrence_id( $start, true ) );
	}

	/**
	 * An occurrence's label is its local start, as the occurrence blocks show it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::label
	 *
	 * @return void
	 */
	public function test_label(): void {
		$date = static fn(): string => 'F j, Y';
		$time = static fn(): string => 'g:i a';
		$zone = new DateTimeZone( 'America/New_York' );
		$at   = static fn( string $start, bool $all_day = false ): Occurrence => new Occurrence(
			1,
			'key',
			new DateTimeImmutable( $start, $zone ),
			new DateTimeImmutable( $start . ' +1 hour', $zone ),
			$all_day
		);

		add_filter( 'gatherpress_date_format', $date );
		add_filter( 'gatherpress_time_format', $time );

		$this->assertSame( 'December 11, 2026 7:00 pm', $at( '2026-12-11 19:00' )->label() );
		$this->assertSame( 'December 11, 2026 11:30 pm', $at( '2026-12-11 23:30' )->label(), 'Its own day, not UTC.' );
		$this->assertSame( 'December 11, 2026', $at( '2026-12-11', true )->label(), 'All day.' );

		// A viewer's own timezone and time format, as the occurrence blocks use them.
		$viewer = static fn(): string => 'America/Los_Angeles';
		$hours  = static fn( string $format ): string => str_replace( 'g:i a', 'H:i', $format );

		add_filter( 'gatherpress_timezone', $viewer );
		add_filter( 'gatherpress_datetime_format', $hours );

		$this->assertSame( 'December 11, 2026 20:30', $at( '2026-12-11 23:30' )->label(), "The viewer's." );
		$this->assertSame( 'December 11, 2026', $at( '2026-12-11', true )->label(), "All day keeps the event's day." );

		remove_filter( 'gatherpress_timezone', $viewer );

		// A timezone that isn't one keeps the event's.
		$bogus = static fn(): string => 'Mars/Olympus';

		add_filter( 'gatherpress_timezone', $bogus );
		$this->assertSame( 'December 11, 2026 23:30', $at( '2026-12-11 23:30' )->label() );
		remove_filter( 'gatherpress_timezone', $bogus );
		remove_filter( 'gatherpress_datetime_format', $hours );

		// Formats filtered to nothing leave no label.
		$none = static fn(): string => '';

		add_filter( 'gatherpress_date_format', $none, 20 );
		add_filter( 'gatherpress_time_format', $none, 20 );
		$this->assertSame( '', $at( '2026-12-11 19:00' )->label() );
		remove_filter( 'gatherpress_date_format', $none, 20 );
		remove_filter( 'gatherpress_time_format', $none, 20 );

		remove_filter( 'gatherpress_date_format', $date );
		remove_filter( 'gatherpress_time_format', $time );
	}

	/**
	 * An event without repeat rules is a series of one, in its own timezone.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::__construct
	 * @covers ::post_id
	 * @covers ::single
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::__construct
	 * @covers \GatherPress\Core\Event::occurrences
	 *
	 * @return void
	 */
	public function test_in_range_returns_the_one_occurrence(): void {
		$post_id     = $this->event();
		$occurrences = $this->december( $post_id );

		$this->assertCount( 1, $occurrences );
		$this->assertSame( $post_id, $occurrences[0]->series_post_id );
		$this->assertSame( '20261211T200000', $occurrences[0]->recurrence_id );
		$this->assertSame( '2026-12-11 20:00:00', $occurrences[0]->start->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-12-11 22:00:00', $occurrences[0]->end->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( 'America/New_York', $occurrences[0]->start->getTimezone()->getName() );
		$this->assertFalse( $occurrences[0]->is_all_day );
	}

	/**
	 * An occurrence outside the range is left out, and one still running at the
	 * range's start is kept.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 *
	 * @return void
	 */
	public function test_in_range_respects_the_range(): void {
		$post_id = $this->event();

		$this->assertSame(
			array(),
			$this->occurrences( $post_id )->in_range( $this->utc( '2027-01-01' ), $this->utc( '2027-02-01' ) ),
			'A range after the event is empty.'
		);
		$this->assertSame(
			array(),
			$this->occurrences( $post_id )->in_range( $this->utc( '2026-11-01' ), $this->utc( '2026-12-12 01:00:00' ) ),
			'A range that ends as the event starts is empty.'
		);
		$this->assertCount(
			1,
			$this->occurrences( $post_id )->in_range( $this->utc( '2026-12-12 02:00:00' ), $this->utc( '2026-12-13' ) ),
			'A range that starts while the event runs includes it.'
		);
	}

	/**
	 * The one occurrence is worked out once per instance.
	 *
	 * @since TBD
	 *
	 * @covers ::single
	 *
	 * @return void
	 */
	public function test_single_is_worked_out_once(): void {
		$post_id     = $this->event();
		$occurrences = $this->occurrences( $post_id );

		$this->assertSame( $occurrences->find( '20261211T200000' ), $occurrences->find( '20261211T200000' ) );
	}

	/**
	 * A post that is not an event, or an event without a start, has no occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::single
	 *
	 * @return void
	 */
	public function test_in_range_is_empty_without_occurrences(): void {
		$post    = $this->mock->post( array( 'post_type' => 'post' ) )->get()->ID;
		$no_date = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$from    = $this->utc( '2000-01-01' );
		$to      = $this->utc( '2100-01-01' );

		$this->assertSame( array(), $this->occurrences( $post )->in_range( $from, $to ), 'A post has no occurrences.' );
		$this->assertSame(
			array(),
			$this->occurrences( $no_date )->in_range( $from, $to ),
			'An event without a start has no occurrences.'
		);

		$occurrences = $this->occurrences( $no_date );
		$this->assertNull( $occurrences->find( '20261211T200000' ) );
		$this->assertNull( $occurrences->find( '20261211T200000' ), 'A second lookup reuses the empty result.' );
		$this->assertNull(
			$occurrences->on_day( $this->utc( '2026-12-11' ) ),
			'An event without occurrences has nothing on any day.'
		);
	}

	/**
	 * An event without an end runs no time at all.
	 *
	 * @since TBD
	 *
	 * @covers ::single
	 *
	 * @return void
	 */
	public function test_an_event_without_an_end_ends_as_it_starts(): void {
		$post_id = $this->event();

		delete_post_meta( $post_id, 'gatherpress_datetime_end_gmt' );

		$occurrence = $this->occurrences( $post_id )->find( '20261211T200000' );

		$this->assertEquals( $occurrence->start, $occurrence->end );
	}

	/**
	 * An all-day event's key is its local date.
	 *
	 * @since TBD
	 *
	 * @covers ::single
	 *
	 * @return void
	 */
	public function test_an_all_day_event_is_keyed_by_date(): void {
		$post_id     = $this->event( true );
		$occurrences = $this->december( $post_id );

		$this->assertSame( '20261211', $occurrences[0]->recurrence_id );
		$this->assertTrue( $occurrences[0]->is_all_day );
	}

	/**
	 * The filter can add occurrences, which come back in start order.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 *
	 * @return void
	 */
	public function test_in_range_filter_adds_occurrences_in_start_order(): void {
		$post_id = $this->event();
		$zone    = new DateTimeZone( 'America/New_York' );
		$earlier = new Occurrence(
			$post_id,
			'20261204T200000',
			new DateTimeImmutable( '2026-12-04 20:00:00', $zone ),
			new DateTimeImmutable( '2026-12-04 22:00:00', $zone )
		);

		add_filter(
			'gatherpress_event_occurrences',
			static function ( array $occurrences ) use ( $earlier ): array {
				$occurrences[] = $earlier;

				return $occurrences;
			}
		);

		$keys = array_map(
			static function ( Occurrence $occurrence ): string {
				return $occurrence->recurrence_id;
			},
			$this->december( $post_id )
		);

		$this->assertSame( array( '20261204T200000', '20261211T200000' ), $keys );
	}

	/**
	 * The index holds an occurrence before the horizon, and an event's saved date however far ahead.
	 *
	 * @since TBD
	 *
	 * @covers ::is_indexed
	 *
	 * @return void
	 */
	public function test_is_indexed(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$empty   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$utc     = new DateTimeZone( 'UTC' );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		$dates = $this->occurrences( $post_id );
		$first = $this->utc( '2099-01-05 19:00:00' );

		$this->assertTrue( $dates->is_indexed( new DateTimeImmutable( '+1 month', $utc ) ) );
		$this->assertTrue( $dates->is_indexed( $first ), 'The saved date is indexed past the horizon.' );
		$this->assertFalse( $dates->is_indexed( $first->modify( '+1 day' ) ), 'No later occurrence is.' );
		$this->assertFalse(
			$this->occurrences( $empty )->is_indexed( new DateTimeImmutable( '+2 years', $utc ) ),
			'An event without a saved date has none to hold.'
		);
		$this->assertTrue( $this->occurrences( $empty )->is_indexed( new DateTimeImmutable( '+1 day', $utc ) ) );
	}

	/**
	 * The one occurrence is found by its recurrence ID, and any other finds nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find(): void {
		$post_id = $this->event();

		$found = $this->occurrences( $post_id )->find( '20261211T200000' );

		$this->assertSame( '20261211T200000', $found->recurrence_id );
		$this->assertNull( $this->occurrences( $post_id )->find( '20261212T200000' ), 'Another key finds nothing.' );
	}

	/**
	 * The filter can resolve a key the event's one occurrence does not match, and
	 * anything that is not an occurrence finds nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find_filter(): void {
		$post_id = $this->event();
		$zone    = new DateTimeZone( 'America/New_York' );
		$other   = new Occurrence(
			$post_id,
			'20261218T200000',
			new DateTimeImmutable( '2026-12-18 20:00:00', $zone ),
			new DateTimeImmutable( '2026-12-18 22:00:00', $zone )
		);

		add_filter(
			'gatherpress_event_occurrence_by_recurrence_id',
			static function ( ?Occurrence $occurrence, int $id, string $recurrence_id ) use ( $other ) {
				if ( '20261218T200000' === $recurrence_id ) {
					return $other;
				}

				return '20261225T200000' === $recurrence_id ? 'not an occurrence' : $occurrence;
			},
			10,
			3
		);

		$this->assertSame( $other, $this->occurrences( $post_id )->find( '20261218T200000' ) );
		$this->assertNull( $this->occurrences( $post_id )->find( '20261225T200000' ) );
		$this->assertSame(
			'20261211T200000',
			$this->occurrences( $post_id )->find( '20261211T200000' )->recurrence_id,
			'A recurrence ID the filter does not handle keeps the one occurrence.'
		);
	}

	/**
	 * The filter gets the recurrence ID of an occurrence moved on its own, not its URL key.
	 *
	 * @since TBD
	 *
	 * @covers ::find_all
	 *
	 * @return void
	 */
	public function test_find_filter_gets_the_recurrence_id_of_a_moved_occurrence(): void {
		$post_id = $this->mondays();
		$given   = array();

		$this->move( $post_id, '20990112T190000', '2099-01-13 19:00:00', '2099-01-13 20:00:00' );
		$this->assertSame(
			'20990113T190000',
			( new Permalink( new Event( $post_id ) ) )->key( '20990112T190000' ),
			'The URL key differs from the recurrence ID.'
		);

		add_filter(
			'gatherpress_event_occurrence_by_recurrence_id',
			static function ( ?Occurrence $occurrence, int $id, string $recurrence_id ) use ( &$given ): ?Occurrence {
				$given[] = array( $id, $recurrence_id, $occurrence?->start->format( 'Y-m-d H:i' ) );

				return $occurrence;
			},
			10,
			3
		);

		$found = $this->occurrences( $post_id )->find_all( array( '20990112T190000' ) );

		$this->assertSame( array( array( $post_id, '20990112T190000', '2099-01-13 19:00' ) ), $given );
		$this->assertSame( array( '20990112T190000 2099-01-13 19:00' ), $this->starts( $found ) );
	}

	/**
	 * The one occurrence carries the event's status.
	 *
	 * @since TBD
	 *
	 * @covers ::single
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::is_canceled
	 *
	 * @return void
	 */
	public function test_the_one_occurrence_carries_the_event_status(): void {
		$post_id    = $this->event();
		$occurrence = $this->occurrences( $post_id )->find( '20261211T200000' );

		$this->assertSame( Status::STATUS_SCHEDULED, $occurrence->status );
		$this->assertFalse( $occurrence->is_canceled(), 'A scheduled event is not canceled.' );

		( new Status( $post_id ) )->set( Status::STATUS_CANCELED );

		$canceled = $this->occurrences( $post_id )->find( '20261211T200000' );

		$this->assertSame( Status::STATUS_CANCELED, $canceled->status );
		$this->assertTrue( $canceled->is_canceled(), 'A canceled event has a canceled occurrence.' );
	}

	/**
	 * Without repeat rules, the primary occurrence is the event's one occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::primary
	 *
	 * @return void
	 */
	public function test_primary_is_the_one_occurrence(): void {
		$post_id = $this->event();
		$no_date = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;

		$this->assertSame( '20261211T200000', $this->occurrences( $post_id )->primary()->recurrence_id );
		$this->assertNull( $this->occurrences( $no_date )->primary(), 'An event without a start has none.' );
	}

	/**
	 * The filter can pick another primary occurrence, and anything that is
	 * not an occurrence gives none.
	 *
	 * @since TBD
	 *
	 * @covers ::primary
	 *
	 * @return void
	 */
	public function test_primary_filter(): void {
		$post_id = $this->event();
		$zone    = new DateTimeZone( 'America/New_York' );
		$next    = new Occurrence(
			$post_id,
			'20261218T200000',
			new DateTimeImmutable( '2026-12-18 20:00:00', $zone ),
			new DateTimeImmutable( '2026-12-18 22:00:00', $zone )
		);

		add_filter(
			'gatherpress_event_occurrence_primary',
			static function () use ( $next ): Occurrence {
				return $next;
			}
		);

		$this->assertSame( $next, $this->occurrences( $post_id )->primary() );

		remove_all_filters( 'gatherpress_event_occurrence_primary' );
		add_filter( 'gatherpress_event_occurrence_primary', '__return_false' );

		$this->assertNull( $this->occurrences( $post_id )->primary() );
	}

	/**
	 * The occurrence an occurrence starts on finds it, in the event's timezone.
	 *
	 * @since TBD
	 *
	 * @covers ::on_day
	 *
	 * @return void
	 */
	public function test_on_day(): void {
		$post_id = $this->event();

		// 8:00 PM in New York is already December 12 in UTC.
		$this->assertSame(
			'20261211T200000',
			$this->occurrences( $post_id )->on_day( $this->utc( '2026-12-11' ) )->recurrence_id,
			'The local start date finds the occurrence.'
		);
		$this->assertNull(
			$this->occurrences( $post_id )->on_day( $this->utc( '2026-12-12' ) ),
			'The UTC start date does not.'
		);
		$this->assertSame(
			'20261211',
			$this->occurrences( $this->event( true ) )->on_day( $this->utc( '2026-12-11' ) )->recurrence_id,
			'An all-day occurrence is found by its occurrence.'
		);
	}

	/**
	 * With several occurrences, the first that starts on the occurrence is found.
	 *
	 * @since TBD
	 *
	 * @covers ::on_day
	 *
	 * @return void
	 */
	public function test_on_day_finds_the_first_of_several(): void {
		$post_id = $this->event();
		$zone    = new DateTimeZone( 'America/New_York' );
		$morning = new Occurrence(
			$post_id,
			'20261211T090000',
			new DateTimeImmutable( '2026-12-11 09:00:00', $zone ),
			new DateTimeImmutable( '2026-12-11 10:00:00', $zone )
		);
		$evening = new Occurrence(
			$post_id,
			'20261210T230000',
			new DateTimeImmutable( '2026-12-10 23:00:00', $zone ),
			new DateTimeImmutable( '2026-12-11 01:00:00', $zone )
		);

		add_filter(
			'gatherpress_event_occurrences',
			static function ( array $occurrences ) use ( $morning, $evening ): array {
				$occurrences[] = $morning;
				$occurrences[] = $evening;

				return $occurrences;
			}
		);

		$this->assertSame( $morning, $this->occurrences( $post_id )->on_day( $this->utc( '2026-12-11' ) ) );
	}

	/**
	 * Long occurrences that started earlier don't hide the occurrences that start on a day.
	 *
	 * @since TBD
	 *
	 * @covers ::on_day
	 * @covers ::starting_in
	 *
	 * @return void
	 */
	public function test_on_day_past_long_overlaps(): void {
		$post_id = $this->event();

		// Four a day, each lasting 366 days, so about 1,460 are running on any day.
		$this->add_rule(
			$post_id,
			array(
				'starts_on' => '2025-12-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '06:00', '12:00', '18:00', '20:00' ),
				'duration'  => 366 * 1440,
			)
		);

		$this->assertSame(
			'20261211T060000',
			$this->occurrences( $post_id )->on_day( $this->utc( '2026-12-11' ) )?->recurrence_id
		);
	}

	/**
	 * Keys and local times use the event's timezone, whatever the viewer's preference.
	 *
	 * @since TBD
	 *
	 * @covers ::single
	 * @covers ::find
	 * @covers ::on_day
	 *
	 * @return void
	 */
	public function test_keys_ignore_the_viewer_timezone(): void {
		$post_id = $this->event();
		$viewer  = static fn() => 'UTC';

		add_filter( 'gatherpress_timezone', $viewer );

		try {
			$occurrence = $this->occurrences( $post_id )->find( '20261211T200000' );
			$on_day     = $this->occurrences( $post_id )->on_day( $this->utc( '2026-12-11' ) );
		} finally {
			remove_filter( 'gatherpress_timezone', $viewer );
		}

		$this->assertNotNull( $occurrence, 'The event-local key still finds the occurrence.' );
		$this->assertSame( 'America/New_York', $occurrence->start->getTimezone()->getName() );
		$this->assertSame( '20261211T200000', $on_day->recurrence_id, 'The event-local date still finds it.' );
	}

	/**
	 * A moved occurrence keeps its original key and is found on the day it now starts.
	 *
	 * @since TBD
	 *
	 * @covers ::on_day
	 *
	 * @return void
	 */
	public function test_on_day_finds_a_moved_occurrence_by_its_start(): void {
		$post_id = $this->event();
		$zone    = new DateTimeZone( 'America/New_York' );
		$moved   = new Occurrence(
			$post_id,
			'20261211T200000',
			new DateTimeImmutable( '2026-12-13 20:00:00', $zone ),
			new DateTimeImmutable( '2026-12-13 22:00:00', $zone )
		);

		add_filter( 'gatherpress_event_occurrences', static fn() => array( $moved ) );

		$this->assertSame( $moved, $this->occurrences( $post_id )->on_day( $this->utc( '2026-12-13' ) ) );
		$this->assertNull(
			$this->occurrences( $post_id )->on_day( $this->utc( '2026-12-11' ) ),
			'The original occurrence no longer has it.'
		);
	}

	/**
	 * Add a rule row to an event.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $changes Fields to replace or add.
	 *
	 * @return void
	 */
	protected function add_rule( int $post_id, array $changes = array() ): void {
		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta(
			$post_id,
			Rules::META_KEY,
			array_merge(
				array(
					'starts_on' => '2026-12-11',
					'rrule'     => 'FREQ=MONTHLY;BYDAY=2FR',
					'times'     => array( '20:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 120,
				),
				$changes
			)
		);
	}

	/**
	 * With rules, a range holds every occurrence they produce, merged in start order.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::find
	 * @covers ::compare_start
	 * @covers \GatherPress\Core\Event\Occurrence\Schedule::merge
	 * @covers ::status
	 *
	 * @return void
	 */
	public function test_in_range_with_rules(): void {
		$post_id = $this->event();

		$this->add_rule( $post_id );
		$this->add_rule(
			$post_id,
			array(
				'starts_on' => '2026-12-14',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				'ends_on'   => '2026-12-28',
			)
		);
		// The same occurrences as the first rule: counted once.
		$this->add_rule( $post_id );
		// Same wall-clock key in another timezone: a different occurrence, kept.
		$this->add_rule(
			$post_id,
			array(
				'rrule'    => null,
				'timezone' => 'Europe/Berlin',
			)
		);

		$keys = array_map(
			static fn( Occurrence $o ): string => $o->recurrence_id . ' ' . $o->start->getTimezone()->getName(),
			$this->occurrences( $post_id )->in_range( $this->utc( '2026-12-01' ), $this->utc( '2027-01-15' ) )
		);

		$this->assertSame(
			array(
				'20261211T200000 Europe/Berlin',
				'20261211T200000 America/New_York',
				'20261214T200000 America/New_York',
				'20261221T200000 America/New_York',
				'20261228T200000 America/New_York',
				'20270108T200000 America/New_York',
			),
			$keys
		);
		$first = $this->occurrences( $post_id )->in_range( $this->utc( '2026-12-01' ), $this->utc( '2027-01-15' ) )[0];

		$this->assertSame( 'scheduled', $first->status, 'Each occurrence takes the event status.' );
		$this->assertSame(
			'Europe/Berlin',
			$this->occurrences( $post_id )->find( '20261211T200000' )->start->getTimezone()->getName(),
			'A key two rules share names the earlier occurrence, as primary() would pick.'
		);
	}

	/**
	 * Several occurrences are found at once, without the keys the event doesn't have.
	 *
	 * @since TBD
	 *
	 * @covers ::find_all
	 *
	 * @return void
	 */
	public function test_find_all(): void {
		$post_id = $this->event();
		$keys    = array( '20270111T200000', '20270112T200000', '20270104T200000' );

		$this->assertSame(
			array( '20261211T200000' ),
			array_keys( $this->occurrences( $post_id )->find_all( array( '20261211T200000', $keys[0] ) ) )
		);

		$this->add_rule(
			$post_id,
			array(
				'starts_on' => '2027-01-04',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			)
		);

		$found = $this->occurrences( $post_id )->find_all( $keys );

		$this->assertSame( array( $keys[0], $keys[2] ), array_keys( $found ) );
		$this->assertSame( $keys[0], $found[ $keys[0] ]->recurrence_id );
		$this->assertSame( array(), $this->occurrences( $post_id )->find_all( array() ) );
	}

	/**
	 * With rules, find looks a key up in them, not in the saved dates.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_find_with_rules(): void {
		$post_id = $this->event();

		$this->add_rule(
			$post_id,
			array(
				'starts_on' => '2027-01-04',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			)
		);
		$this->add_rule( $post_id, array( 'starts_on' => '2027-01-08' ) );

		$this->assertSame(
			'20270208T200000',
			$this->occurrences( $post_id )->find( '20270208T200000' )->recurrence_id
		);
		$this->assertSame(
			'20270212T200000',
			$this->occurrences( $post_id )->find( '20270212T200000' )->recurrence_id,
			'A key only the second rule produces.'
		);
		$this->assertNull(
			$this->occurrences( $post_id )->find( '20261211T200000' ),
			'The saved date is not read once the event has rules.'
		);
	}

	/**
	 * With rules, the primary occurrence is the next one, or the last once all have ended.
	 *
	 * @since TBD
	 *
	 * @covers ::primary
	 * @covers ::primary_from_rules
	 * @covers ::rules
	 *
	 * @return void
	 */
	public function test_primary_with_rules(): void {
		$post_id = $this->event();

		$this->add_rule( $post_id, array( 'ends_on' => '2027-03-31' ) );
		$this->add_rule(
			$post_id,
			array(
				'starts_on' => '2027-01-04',
				'ends_on'   => '2027-01-31',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			)
		);

		$occurrences = $this->occurrences( $post_id );
		$at          = static fn( string $moment ): ?string => Utility::invoke_hidden_method(
			$occurrences,
			'primary_from_rules',
			array( new DateTimeImmutable( $moment, new DateTimeZone( 'UTC' ) ) )
		)?->recurrence_id;

		$this->assertSame(
			'20270104T200000',
			$at( '2026-12-20' ),
			'The earliest upcoming occurrence across the rules.'
		);
		$this->assertSame( '20270108T200000', $at( '2027-01-05 12:00' ) );
		$this->assertSame( '20270312T200000', $at( '2027-06-01' ), 'Once every occurrence has ended, the last one.' );
		$this->assertNotNull( $occurrences->primary(), 'The public method looks from now.' );
		$this->assertNull(
			Utility::invoke_hidden_method( $this->occurrences( $this->event() ), 'primary_from_rules' ),
			'Rules that produce no occurrences have no primary occurrence.'
		);
	}

	/**
	 * A range returns at most MAX_OCCURRENCES, and gap-day duplicates count once.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers \GatherPress\Core\Event\Occurrence\Schedule::merge
	 *
	 * @return void
	 */
	public function test_in_range_caps_and_merges(): void {
		$capped = $this->event();

		$this->add_rule(
			$capped,
			array(
				'starts_on' => '2026-01-01',
				'rrule'     => 'FREQ=DAILY',
				'times'     => array( '09:00', '20:00' ),
			)
		);

		$this->assertCount(
			Occurrences::MAX_OCCURRENCES,
			$this->occurrences( $capped )->in_range( $this->utc( '2026-01-01' ), $this->utc( '2028-01-01' ) )
		);

		$gap = $this->event();

		$this->add_rule(
			$gap,
			array(
				'starts_on' => '2026-03-08',
				'rrule'     => null,
				'times'     => array( '02:30', '03:30' ),
			)
		);

		$this->assertCount(
			1,
			$this->occurrences( $gap )->in_range( $this->utc( '2026-03-08' ), $this->utc( '2026-03-09' ) ),
			'Two showtimes on one instant are one occurrence.'
		);
	}

	/**
	 * Reading by start leaves out occurrences that started before the range, with or without rules.
	 *
	 * @since TBD
	 *
	 * @covers ::in_range
	 * @covers ::starting_in
	 * @covers ::collect
	 *
	 * @return void
	 */
	public function test_starting_in(): void {
		$keys = static fn( array $occurrences ): array => array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->recurrence_id,
			$occurrences
		);

		// December 11, 20:00 to 22:00 New York: 01:00 to 03:00 UTC on the 12th.
		$single = $this->occurrences( $this->event() );
		$from   = $this->utc( '2026-12-12 02:00' );
		$to     = $this->utc( '2026-12-13' );

		$this->assertSame( array( '20261211T200000' ), $keys( $single->in_range( $from, $to ) ) );
		$this->assertSame( array(), $keys( $single->starting_in( $from, $to ) ) );
		$this->assertSame(
			array( '20261211T200000' ),
			$keys( $single->starting_in( $this->utc( '2026-12-12' ), $to ) ),
			'One starting in the range.'
		);

		$post_id = $this->event();

		$this->add_rule( $post_id, array( 'duration' => 3 * 1440 ) );

		$series = $this->occurrences( $post_id );
		$from   = $this->utc( '2026-12-13' );
		$to     = $this->utc( '2027-02-01' );

		$this->assertSame( array( '20261211T200000', '20270108T200000' ), $keys( $series->in_range( $from, $to ) ) );
		$this->assertSame( array( '20270108T200000' ), $keys( $series->starting_in( $from, $to ) ) );
		$this->assertSame(
			array( '20270108T200000' ),
			$keys( Utility::invoke_hidden_method( $series, 'collect', array( $from, $to, false ) ) )
		);

		// A plugin's occurrences that started earlier are left out too.
		$earlier = $series->in_range( $this->utc( '2026-12-01' ), $from );
		$early   = static fn( array $occurrences ): array => array_merge( $occurrences, $earlier );

		add_filter( 'gatherpress_event_occurrences', $early );
		$read = $keys( $series->starting_in( $from, $to ) );
		remove_filter( 'gatherpress_event_occurrences', $early );

		$this->assertSame( array( '20270108T200000' ), $read );
	}

	/**
	 * An event's time shows in the viewer's timezone when they set a valid one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrence::viewer_timezone
	 *
	 * @return void
	 */
	public function test_viewer_timezone(): void {
		$zone = new DateTimeZone( 'America/New_York' );

		$this->assertSame( 'America/New_York', Occurrence::viewer_timezone( $zone )->getName() );

		$viewer = 'Europe/London';
		add_filter(
			'gatherpress_timezone',
			static function () use ( &$viewer ): string {
				return $viewer;
			}
		);

		$this->assertSame( 'Europe/London', Occurrence::viewer_timezone( $zone )->getName() );

		$viewer = 'Nowhere/Special';

		$this->assertSame( 'America/New_York', Occurrence::viewer_timezone( $zone )->getName() );
	}

	/**
	 * The short name `GatherPress\Core\Event\Occurrence` is the class, and is loaded along with it.
	 *
	 * Without autoloading, as a type declaration reads it.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_short_name_loads_with_the_class(): void {
		$current = 'GatherPress\\Core\\Event\\Occurrence\\Occurrence';

		$this->assertTrue( class_exists( $current ) );
		$this->assertTrue( class_exists( 'GatherPress\\Core\\Event\\Occurrence', false ) );
		$this->assertSame( $current, ( new ReflectionClass( Occurrence::class ) )->getName() );
	}
}
