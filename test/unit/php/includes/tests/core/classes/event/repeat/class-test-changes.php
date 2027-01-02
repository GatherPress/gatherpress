<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Changes.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Repeat;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Changes as Repeat_Changes;
use GatherPress\Core\Event\Repeat\Field as Repeat_Field;
use GatherPress\Core\Event\Repeat\Planner as Repeat_Planner;
use GatherPress\Core\Event\Repeat\Preview as Repeat_Preview;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Query as Rsvp_Query;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_REST_Request;

/**
 * Class Test_Changes.
 *
 * Most of these ask the preview's route, as the editor does, so what is
 * worked out is checked as it is answered.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Changes
 */
class Test_Changes extends Base {

	/**
	 * The series, RSVPs and requests the tests need.
	 */
	use Repeat_Preview_Fixture;

	/**
	 * Log in as an administrator, who can edit events, and add the route again.
	 *
	 * The REST server is built once and kept, while hooks are restored after
	 * each test, so `rest_api_init` wouldn't add the route again on its own.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Repeat_Preview::get_instance()->register();
	}

	/**
	 * Asked directly, a change gives its occurrences, and one a save would refuse gives the save's error.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::get
	 * @covers ::for_plan
	 *
	 * @return void
	 */
	public function test_get(): void {
		$post_id = $this->series();
		$added   = array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'TH' ) ) ) );
		$data    = $this->changes( $post_id, $added, $this->meta() )->get();
		$refused = $this->changes( $post_id, array( 'from' => '2099-01-01' ) )->get();

		$this->assertIsArray( $data );
		$this->assertSame( '20990108T190000', $data['added']['occurrences'][0]['id'] );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'gatherpress_invalid_repeat', $refused->get_error_code() );
	}

	/**
	 * Sending the saved schedule back changes no occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::for_plan
	 * @covers ::next_rules
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_unchanged_schedule(): void {
		$data = $this->preview_data( $this->series(), array( 'pattern' => $this->weekly() ), $this->meta() );

		foreach ( array( 'removed', 'moved', 'added' ) as $group ) {
			$this->assertSame( 0, $data[ $group ]['total'] );
			$this->assertSame( array(), $data[ $group ]['occurrences'] );
		}

		$this->assertNull( $data['through'] );
	}

	/**
	 * A new time moves every occurrence, with its RSVPs, to the same day's new time.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::for_plan
	 * @covers ::next_rules
	 * @covers ::changes
	 * @covers ::gone
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 * @covers ::moved_group
	 * @covers ::entry
	 * @covers ::by_id
	 * @covers \GatherPress\Core\Event\Occurrence\Aliases::compare
	 *
	 * @return void
	 */
	public function test_new_time_moves_occurrences(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990112T190000' );
		$this->rsvp( $post_id, '20990112T190000' );
		$this->rsvp( $post_id, '20990601T190000' );

		$data  = $this->preview_data(
			$post_id,
			array( 'pattern' => $this->weekly() ),
			$this->meta( '20:00:00', '21:00:00' )
		);
		$moved = $data['moved'];

		$this->assertSame( 0, $data['removed']['total'] );
		$this->assertSame( 0, $data['added']['total'] );
		$this->assertGreaterThan( Repeat_Changes::SHOWN, $moved['total'] );
		// The first few, and every one with RSVPs past them.
		$this->assertCount( Repeat_Changes::SHOWN + 1, $moved['occurrences'] );
		$this->assertSame( '20990601T190000', $moved['occurrences'][ Repeat_Changes::SHOWN ]['from']['id'] );
		$this->assertSame( 1, $moved['occurrences'][ Repeat_Changes::SHOWN ]['from']['rsvps'] );
		$this->assertSame( '20990601T200000', $moved['occurrences'][ Repeat_Changes::SHOWN ]['to']['id'] );
		$this->assertSame( '20990105T190000', $moved['occurrences'][0]['from']['id'] );
		$this->assertSame(
			0,
			$moved['occurrences'][0]['from']['rsvps'],
			'Listed among occurrences with RSVPs, but has none.'
		);
		$this->assertSame( '20990105T200000', $moved['occurrences'][0]['to']['id'] );
		$this->assertSame( 2, $moved['occurrences'][1]['from']['rsvps'] );
		$this->assertSame( '20990112T200000', $moved['occurrences'][1]['to']['id'] );
		$this->assertNotSame( '', $moved['occurrences'][1]['to']['label'] );
		// The series goes on past the occurrences compared, so the preview says how far it compared.
		$this->assertIsString( $data['through'] );
	}

	/**
	 * A moved occurrence with RSVPs past the last one shown is still listed, and others past it aren't.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_moved_beyond_with_rsvps(): void {
		$post_id = $this->series();
		$preview = fn(): array => $this->preview_data(
			$post_id,
			array( 'pattern' => $this->weekly() ),
			$this->meta( '20:00:00', '21:00:00' )
		);
		$without = $preview()['moved'];

		$this->rsvp( $post_id, '21000607T190000' );

		$with = $preview()['moved'];
		$last = end( $with['occurrences'] );

		$this->assertSame( $without['total'] + 1, $with['total'] );
		$this->assertSame( '21000607T190000', $last['from']['id'] );
		$this->assertSame( 1, $last['from']['rsvps'] );
		$this->assertSame( '21000607T200000', $last['to']['id'] );

		$this->rsvp( $post_id, '21000614T190000' );

		$latest = Rsvp_Query::get_instance()->get_rsvps(
			array(
				'post_id'                  => $post_id,
				Occurrence_Link::QUERY_VAR => '21000614T190000',
			)
		);

		$this->assertCount( 1, $latest );
		$this->assertTrue( wp_set_comment_status( $latest[0], 'hold' ) );
		$this->assertSame( $without['total'] + 2, $preview()['moved']['total'], 'A pending RSVP counts too.' );

		// The record of an RSVP an earlier change canceled isn't one.
		$this->set_comment_status( (int) $latest[0]->comment_ID, Schedule_Change::CANCELED );
		$this->assertSame( $without['total'] + 1, $preview()['moved']['total'] );
	}

	/**
	 * A series whose occurrences all fit in the comparison is compared in full.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_series_compared_in_full(): void {
		$post_id = $this->series( array( 'ends_on' => '2099-06-01' ) );
		$data    = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-06-01' ) ) ),
			$this->meta( '20:00:00', '21:00:00' )
		);

		$this->assertNull( $data['through'] );
		$this->assertSame( 22, $data['moved']['total'], 'Every Monday from January 5 to June 1.' );
		$this->assertSame( 0, $data['removed']['total'] );
		$this->assertSame( 0, $data['added']['total'] );
	}

	/**
	 * A removed occurrence with RSVPs past the occurrences compared is still listed, and a kept one isn't.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_removed_beyond_the_occurrences_compared(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '21050105T190000' );
		$this->orphan_rsvp( $post_id, '21050106T190000' );

		$ended   = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-01-25' ) ) ),
			$this->meta()
		);
		$removed = array_column( $ended['removed']['occurrences'], 'rsvps', 'id' );

		$this->assertIsString( $ended['through'] );
		$this->assertSame( 1, $removed['21050105T190000'] ?? null );
		$this->assertArrayNotHasKey( '21050106T190000', $removed, 'Not an occurrence of the series.' );
		$this->assertCount( Repeat_Changes::SHOWN + 1, $ended['removed']['occurrences'] );

		$kept = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'WE' ) ) ) ),
			$this->meta()
		);

		$this->assertSame( 0, $kept['removed']['total'], 'Every Monday stays.' );
	}

	/**
	 * A removed occurrence with RSVPs is listed when the series' occurrences are further apart than the comparison
	 * looks.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_removed_beyond_sparse_occurrences(): void {
		$post_id = $this->series( array( 'rrule' => 'FREQ=YEARLY;INTERVAL=6' ) );
		$pattern = array(
			'frequency' => 'YEARLY',
			'interval'  => 6,
			'weekdays'  => array(),
			'ends_on'   => '2101-01-01',
		);

		$this->rsvp( $post_id, '21050105T190000' );

		$data = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), $pattern ) ),
			$this->meta()
		);

		$this->assertIsString( $data['through'], 'The next occurrence, in 2105, is past the occurrences compared.' );
		$this->assertSame(
			array( '21050105T190000' => 1 ),
			array_column( $data['removed']['occurrences'], 'rsvps', 'id' )
		);
	}

	/**
	 * A started series whose next occurrence is past the comparison still has that occurrence's RSVPs listed when it
	 * stops.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_removed_beyond_without_occurrences_compared(): void {
		$today   = new DateTimeImmutable( 'today', new DateTimeZone( 'UTC' ) );
		$start   = $today->modify( '-1 year' );
		$next    = $start->modify( '+8 years' )->format( 'Ymd' ) . 'T190000';
		$post_id = $this->series(
			array(
				'starts_on' => $start->format( 'Y-m-d' ),
				'rrule'     => 'FREQ=YEARLY;INTERVAL=8',
			)
		);

		$this->rsvp( $post_id, $next );

		$data = $this->preview_data(
			$post_id,
			array(
				'pattern' => null,
				'from'    => $today->modify( '+1 day' )->format( 'Y-m-d' ),
			)
		);

		$this->assertIsString(
			$data['through'],
			'The next occurrence, in seven years, is past the occurrences compared.'
		);
		$this->assertSame( array( $next => 1 ), array_column( $data['removed']['occurrences'], 'rsvps', 'id' ) );
	}

	/**
	 * The removed occurrences past those compared, called directly, since xdebug misses it when `changes()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_removed_beyond(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '21050105T190000' );
		$this->rsvp( $post_id, '21050112T190000' );
		$this->orphan_rsvp( $post_id, '21050106T190000' );

		$event   = new Event( $post_id );
		$through = $event->occurrences()->find( '21050105T190000' );
		$earlier = $event->occurrences()->find( '20990105T190000' );
		$changes = $this->changes( $post_id );
		$beyond  = static fn( ?Occurrence $last, callable $gone, array $map = array() ): array => array_keys(
			Utility::invoke_hidden_method( $changes, 'removed_beyond', array( $last, $gone, $map ) )
		);
		$all     = static fn(): bool => true;

		$this->assertSame( array(), $beyond( null, $all ), 'Every occurrence was compared.' );
		$this->assertSame(
			array( '21050112T190000' ),
			$beyond( $through, $all ),
			'Only the occurrences past the last one compared.'
		);
		$this->assertSame(
			array( '21050105T190000', '21050112T190000' ),
			$beyond( $earlier, $all ),
			'Not the orphaned RSVP\'s occurrence, which the series lacks.'
		);
		$this->assertSame(
			array(),
			$beyond( $earlier, static fn(): bool => false ),
			'Kept occurrences aren\'t removed.'
		);
		$this->assertSame(
			array( '21050105T190000' ),
			$beyond( $earlier, $all, array( '21050112T190000' => '21050113T190000' ) ),
			'A moved occurrence isn\'t removed.'
		);
	}

	/**
	 * An earlier end removes the later occurrences, and lists every one with RSVPs past the first few.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_earlier_end_removes_occurrences(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990601T190000' );

		$data    = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-01-25' ) ) ),
			$this->meta()
		);
		$removed = $data['removed'];

		$this->assertSame( 0, $data['moved']['total'], 'With no occurrences added, nothing moves.' );
		$this->assertSame( 0, $data['added']['total'] );
		$this->assertCount( Repeat_Changes::SHOWN + 1, $removed['occurrences'] );
		$this->assertSame( '20990126T190000', $removed['occurrences'][0]['id'] );
		$this->assertSame( 0, $removed['occurrences'][0]['rsvps'] );
		$this->assertSame( '20990601T190000', $removed['occurrences'][ Repeat_Changes::SHOWN ]['id'] );
		$this->assertSame( 1, $removed['occurrences'][ Repeat_Changes::SHOWN ]['rsvps'] );
	}

	/**
	 * An all-day series' occurrences, whose IDs are numbers, are removed the same way.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::count_rsvps
	 *
	 * @return void
	 */
	public function test_all_day_occurrences(): void {
		$post_id = $this->series(
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 1440,
			)
		);

		update_post_meta( $post_id, 'gatherpress_is_all_day', 1 );
		$this->rsvp( $post_id, '20990119' );

		$meta = array_merge( $this->meta( '00:00:00', '23:59:59' ), array( 'gatherpress_is_all_day' => true ) );
		$data = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-01-12' ) ) ),
			$meta
		);

		$this->assertSame( '20990119', $data['removed']['occurrences'][0]['id'] );
		$this->assertSame( 1, $data['removed']['occurrences'][0]['rsvps'] );
	}

	/**
	 * A second weekday adds occurrences, and a one-off event's own occurrence isn't added when it starts repeating.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 *
	 * @return void
	 */
	public function test_added_occurrences(): void {
		$data = $this->preview_data(
			$this->series(),
			array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'TH' ) ) ) ),
			$this->meta()
		);

		$this->assertSame( 0, $data['removed']['total'] );
		$this->assertSame( 0, $data['moved']['total'] );
		$this->assertSame( '20990108T190000', $data['added']['occurrences'][0]['id'] );
		$this->assertCount( Repeat_Changes::SHOWN, $data['added']['occurrences'] );

		$one_off = $this->one_off();
		$data    = $this->preview_data( $one_off, array( 'pattern' => $this->weekly() ), $this->meta() );

		$this->assertSame(
			'20990112T190000',
			$data['added']['occurrences'][0]['id'],
			'Its own occurrence is already there.'
		);
	}

	/**
	 * A date that comes back with RSVPs is added with them, and the occurrence that would move there is removed.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_returning_date_with_rsvps(): void {
		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => 1200 );

		$post_id   = $this->series();
		$thursdays = array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'TH' ) ) ) );
		$preview   = fn(): array => $this->preview_data(
			$post_id,
			$thursdays,
			str_replace( '2099-01-05', '2099-01-08', $this->meta() )
		);

		$this->rsvp( $post_id, '20990112T190000' );

		$free = $preview();

		$this->assertFalse( $free['blocked'] );
		$this->assertSame( 0, $free['removed']['total'] );

		// Kept when an earlier change removed that Thursday.
		$this->orphan_rsvp( $post_id, '20990115T190000' );

		$taken = $preview();

		$this->assertTrue( $taken['blocked'] );
		$this->assertSame( $free['moved']['total'] - 1, $taken['moved']['total'] );
		$this->assertSame( array( '20990112T190000' ), array_column( $taken['removed']['occurrences'], 'id' ) );
		$this->assertSame( array( '20990115T190000' ), array_column( $taken['added']['occurrences'], 'id' ) );
		$this->assertSame( 1, $taken['added']['occurrences'][0]['rsvps'] );
		$this->assertSame(
			'20990115T190000',
			$taken['removed']['occurrences'][0]['targets']['next']['id'],
			'The organizer can still choose to move them there.'
		);
		$this->assertFalse(
			$this->preview_data( $post_id, array( 'pattern' => $this->weekly() ), $this->meta() )['blocked'],
			'Nothing changes.'
		);
	}

	/**
	 * Without knowing which dates have records, the preview gives the error a save would.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers \GatherPress\Core\Event\Repeat\Rules::not_carried
	 *
	 * @return void
	 */
	public function test_unreadable_records(): void {
		$post_id = $this->series();
		$changes = $this->changes(
			$post_id,
			array( 'pattern' => $this->weekly() ),
			$this->meta( '20:00:00', '21:00:00' )
		);
		$break   = static fn( string $query ): string => str_contains( $query, 'DISTINCT l.recurrence_id' )
			? ''
			: $query;

		add_filter( 'query', $break );
		$refused = $changes->get();
		remove_filter( 'query', $break );

		$this->assertWPError( $refused );
		$this->assertSame( 'gatherpress_rules_not_carried', $refused->get_error_code() );
	}

	/**
	 * Stopping an unstarted series keeps only the event's own occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 * @covers ::gone
	 *
	 * @return void
	 */
	public function test_stop_keeps_own_occurrence(): void {
		$data = $this->preview_data( $this->series(), array( 'pattern' => null ), $this->meta() );

		$this->assertSame( '20990112T190000', $data['removed']['occurrences'][0]['id'], 'The first occurrence stays.' );
		$this->assertSame( 0, $data['moved']['total'] );
		$this->assertSame( 0, $data['added']['total'] );
	}

	/**
	 * Without a valid date to keep, every occurrence is gone once a series stops.
	 *
	 * @since TBD
	 *
	 * @covers ::gone
	 *
	 * @return void
	 */
	public function test_gone_without_an_occurrence(): void {
		$changes = $this->changes( 0, array(), array( 'gatherpress_datetime' => '{"dateTimeStart":"soon"}' ) );

		$gone  = Utility::invoke_hidden_method( $changes, 'gone', array( array() ) );
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( '2099-01-05 19:00:00', $utc );

		$this->assertTrue( $gone( new Occurrence( 0, '20990105T190000', $start, $start ) ) );
	}

	/**
	 * Rows a change can't leave are an error.
	 *
	 * @since TBD
	 *
	 * @covers ::for_plan
	 * @covers ::next_rules
	 *
	 * @return void
	 */
	public function test_next_rules_refusal(): void {
		$changes = $this->changes( $this->series() );
		$plan    = array(
			'action' => 'change',
			'from'   => '2099-02-01',
			'rows'   => array( 'not a rule' ),
		);

		foreach (
			array(
				$changes->for_plan( $plan ),
				Utility::invoke_hidden_method( $changes, 'next_rules', array( $plan ) ),
			) as $result
		) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'gatherpress_invalid_rule', $result->get_error_code() );
		}
	}

	/**
	 * A started series changes from tomorrow: a new time moves the occurrences from then on, and a stop removes them.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 * @covers ::changes
	 * @covers \GatherPress\Core\Event\Repeat\Rules::rows_after
	 *
	 * @return void
	 */
	public function test_started_series(): void {
		$zone     = new DateTimeZone( 'America/New_York' );
		$today    = new DateTimeImmutable( 'today', $zone );
		$start    = $today->modify( '-14 days' )->format( 'Y-m-d' );
		$tomorrow = $today->modify( '+1 day' )->format( 'Y-m-d' );
		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$row      = array(
			'starts_on' => $start,
			'rrule'     => 'FREQ=WEEKLY',
			'times'     => array( '19:00' ),
			'timezone'  => 'America/New_York',
			'duration'  => 60,
		);

		( new Event( $post_id ) )->rules()->replace( array( $row ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$pattern = array_merge(
			$this->weekly(),
			array(
				'weekdays' => array( strtoupper( substr( $today->modify( '-14 days' )->format( 'D' ), 0, 2 ) ) ),
				'times'    => array( '20:00' ),
				'duration' => 60,
			)
		);
		$moved   = $this->preview_data(
			$post_id,
			array(
				'pattern' => $pattern,
				'from'    => $tomorrow,
			)
		);

		$this->assertGreaterThan( 0, $moved['moved']['total'] );
		$this->assertSame( 0, $moved['removed']['total'] );
		$this->assertStringEndsWith( 'T200000', $moved['moved']['occurrences'][0]['to']['id'] );

		$stopped = $this->preview_data(
			$post_id,
			array(
				'pattern' => null,
				'from'    => $tomorrow,
			)
		);

		$this->assertGreaterThan( 0, $stopped['removed']['total'] );
		$this->assertSame( 0, $stopped['moved']['total'] );
		$this->assertSame( 0, $stopped['added']['total'] );
	}

	/**
	 * The removed occurrences, called directly, since xdebug misses it when `changes()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::removed
	 *
	 * @return void
	 */
	public function test_removed(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990202T190000' );

		$changes = $this->changes( $post_id );
		$before  = $this->dates( '20990105T190000', '20990112T190000', '20990119T190000', '20990126T190000' );
		$after   = $this->dates( '20990105T190000' );
		$map     = array( '20990112T190000' => '20990113T190000' );
		$removed = static fn( ?Occurrence $through, callable $gone ): array => array_keys(
			Utility::invoke_hidden_method( $changes, 'removed', array( $before, $after, $map, $through, $gone ) )
		);
		$all     = static fn(): bool => true;

		$this->assertSame(
			array( '20990119T190000', '20990126T190000' ),
			$removed( null, $all ),
			'Not the occurrence the new schedule has, nor the one that moved.'
		);
		$this->assertSame(
			array( '20990119T190000', '20990202T190000' ),
			$removed( $before['20990119T190000'], $all ),
			'Past the last occurrence compared, only an occurrence with RSVPs.'
		);
		$this->assertSame( array(), $removed( null, static fn(): bool => false ), 'The new schedule still has them.' );
	}

	/**
	 * The added occurrences, called directly, since xdebug misses it when `changes()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::added
	 *
	 * @return void
	 */
	public function test_added(): void {
		$changes = $this->changes( $this->series() );
		$before  = $this->dates( '20990105T190000' );
		$after   = $this->dates(
			'20990105T190000',
			'20990106T190000',
			'20990112T190000',
			'20990113T190000',
			'20990120T190000'
		);
		$map     = array( '20990107T190000' => '20990113T190000' );
		$added   = static fn( ?Occurrence $through ): array => array_keys(
			Utility::invoke_hidden_method( $changes, 'added', array( $before, $after, $map, $through ) )
		);

		$this->assertSame(
			array( '20990106T190000', '20990120T190000' ),
			$added( null ),
			'Not an occurrence the old schedule has, one the event already has, or one an occurrence moved to.'
		);
		$this->assertSame(
			array( '20990106T190000' ),
			$added( $after['20990113T190000'] ),
			'Nor an occurrence past the last one compared.'
		);
	}

	/**
	 * The moved occurrences and whether an occurrence was compared, called directly, since xdebug misses them from
	 * `changes()`.
	 *
	 * @since TBD
	 *
	 * @covers ::moved
	 * @covers ::within
	 *
	 * @return void
	 */
	public function test_moved_and_within(): void {
		$changes = $this->changes( $this->series() );
		$before  = $this->dates( '20990105T190000', '20990112T190000' );
		$after   = $this->dates( '20990106T190000', '20990112T190000' );
		$moved   = Utility::invoke_hidden_method(
			$changes,
			'moved',
			array( $before, $after, array( '20990105T190000' => '20990106T190000' ) )
		);
		$within  = static fn( Occurrence $date, ?Occurrence $through ): bool => Utility::invoke_hidden_method(
			$changes,
			'within',
			array( $date, $through )
		);

		$this->assertSame( array( array( $before['20990105T190000'], $after['20990106T190000'] ) ), $moved );
		$this->assertTrue( $within( $before['20990112T190000'], null ), 'Every occurrence was compared.' );
		$this->assertTrue( $within( $before['20990105T190000'], $before['20990112T190000'] ) );
		$this->assertTrue( $within( $before['20990112T190000'], $before['20990112T190000'] ) );
		$this->assertFalse( $within( $before['20990112T190000'], $before['20990105T190000'] ) );
	}

	/**
	 * An open-ended series' preview lists its occurrences for 12 months from the first, or as long as the filter says.
	 *
	 * The comparison still reads further, so an occurrence with RSVPs that the change removes past them is listed too.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::shown_through
	 *
	 * @return void
	 */
	public function test_preview_stops_at_the_horizon(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '21010103T190000' );

		$value = array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-03-01' ) ) );
		$data  = $this->preview_data( $post_id, $value, $this->meta() );

		$this->assertSame( 0, $data['moved']['total'] );
		// Mondays from March 2, 2099 to January 4, 2100, and 2101's.
		$this->assertSame( 46, $data['removed']['total'] );
		$this->assertSame( '21010103T190000', end( $data['removed']['occurrences'] )['id'], 'Past the horizon.' );
		$this->assertStringContainsString( 'January 4, 2100', (string) $data['through'] );

		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => 3 );

		$data = $this->preview_data( $post_id, $value, $this->meta() );

		$this->assertSame( 6, $data['removed']['total'], 'Mondays from March 2 to March 30, 2099, and 2101\'s.' );
		$this->assertStringContainsString( 'March 30, 2099', (string) $data['through'] );
	}

	/**
	 * The last occurrence listed, called directly, since xdebug misses it when `changes()` calls it.
	 *
	 * @since TBD
	 *
	 * @covers ::shown_through
	 *
	 * @return void
	 */
	public function test_shown_through(): void {
		$changes = $this->changes( $this->series() );
		$dates   = $this->dates( '20990105T190000', '20991005T190000', '21000104T190000', '21000201T190000' );
		$shown   = static fn( array $listed, ?Occurrence $through ): ?string => Utility::invoke_hidden_method(
			$changes,
			'shown_through',
			array( array_values( $listed ), $through )
		)?->recurrence_id;
		$near    = $this->dates( '20990105T190000', '20991005T190000' );

		$this->assertNull( $shown( array(), null ), 'Nothing compared, and nothing past it.' );
		$this->assertSame( '21000201T190000', $shown( array(), $dates['21000201T190000'] ), 'Nothing to count from.' );
		$this->assertNull( $shown( $near, null ), 'Every occurrence compared is inside the horizon.' );
		$this->assertSame( '20991005T190000', $shown( $dates, $dates['20991005T190000'] ), 'Compared only so far.' );
		$this->assertSame( '21000104T190000', $shown( $dates, null ), 'An occurrence past the horizon.' );
		$this->assertSame( '21000104T190000', $shown( $dates, $dates['21000201T190000'] ), 'Compared past it.' );

		$today = new DateTimeImmutable( 'today 19:00', new DateTimeZone( 'UTC' ) );
		$past  = $this->dates(
			$today->modify( '-6 months' )->format( 'Ymd\THis' ),
			$today->modify( '+9 months' )->format( 'Ymd\THis' ),
			$today->modify( '+13 months' )->format( 'Ymd\THis' )
		);

		$this->assertSame(
			$today->modify( '+9 months' )->format( 'Ymd\THis' ),
			$shown( $past, null ),
			'From now when the first occurrence is earlier, so every occurrence that takes RSVPs is listed.'
		);
	}

	/**
	 * The rules a plan leaves and whether an occurrence is gone, called directly, for the plans a change can make.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 * @covers ::gone
	 *
	 * @return void
	 */
	public function test_next_rules_and_gone(): void {
		$post_id = $this->series();
		$changes = $this->changes( $post_id, array(), $this->meta() );
		$saved   = ( new Event( $post_id ) )->rules()->all();
		$row     = array( 'ends_on' => '2099-01-19' ) + $saved[0]->to_meta();
		$next    = static fn( array $plan ): array => Utility::invoke_hidden_method(
			$changes,
			'next_rules',
			array( $plan )
		);
		$dates   = $this->dates( '20990105T190000', '20990119T190000', '20990126T190000' );

		$this->assertEquals( $saved, $next( array( 'action' => 'none' ) ), 'The saved rules.' );

		$replaced = $next(
			array(
				'action' => 'replace',
				'rows'   => array( $row ),
			)
		);

		$this->assertCount( 1, $replaced );
		$this->assertSame( '2099-01-19', $replaced[0]->ends_on?->format( 'Y-m-d' ) );
		$this->assertSame( array(), $next( array( 'action' => 'replace' ) ), 'A plan without rows leaves none.' );

		// With rules left, an occurrence is gone when none of them has it.
		$gone = Utility::invoke_hidden_method( $changes, 'gone', array( $replaced ) );

		$this->assertFalse( $gone( $dates['20990119T190000'] ) );
		$this->assertTrue( $gone( $dates['20990126T190000'] ) );

		// With none left, only the event's own occurrence, the start the request leaves it with, stays.
		$gone = Utility::invoke_hidden_method( $changes, 'gone', array( array() ) );

		$this->assertFalse( $gone( $dates['20990105T190000'] ) );
		$this->assertTrue( $gone( $dates['20990119T190000'] ) );
	}

	/**
	 * Occurrences by ID keep the first occurrence of each ID, called directly, since the series here have no ID twice.
	 *
	 * @since TBD
	 *
	 * @covers ::by_id
	 *
	 * @return void
	 */
	public function test_by_id(): void {
		$first  = $this->dates( '20990105T190000' )['20990105T190000'];
		$second = $this->dates( '20990105T190000' )['20990105T190000'];
		$other  = $this->dates( '20990112T190000' )['20990112T190000'];
		$by_id  = Utility::invoke_hidden_method(
			$this->changes( $this->series() ),
			'by_id',
			array( array( $first, $second, $other ) )
		);

		$this->assertSame( array( '20990105T190000', '20990112T190000' ), array_keys( $by_id ) );
		$this->assertSame( $first, $by_id['20990105T190000'] );
	}

	/**
	 * Occurrences by ID, each an hour long in UTC.
	 *
	 * @since TBD
	 *
	 * @param string ...$ids The occurrences' IDs, such as `20990105T190000`.
	 *
	 * @return array<string, Occurrence> The occurrences.
	 */
	protected function dates( string ...$ids ): array {
		$dates = array();

		foreach ( $ids as $id ) {
			$start        = new DateTimeImmutable( $id, new DateTimeZone( 'UTC' ) );
			$dates[ $id ] = new Occurrence( 0, $id, $start, $start->modify( '+1 hour' ) );
		}

		return $dates;
	}

	/**
	 * A change says that people are emailed only when someone is going to a date it moves, by its moment too.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::to_tell
	 *
	 * @return void
	 */
	public function test_notifies(): void {
		$post_id  = $this->series();
		$later    = $this->meta( '20:00:00', '21:00:00' );
		$eastern  = array(
			'gatherpress_datetime' => str_replace(
				'UTC',
				'America\/New_York',
				$this->meta()['gatherpress_datetime']
			),
		);
		$notifies = fn( array $meta ): bool
			=> $this->preview_data( $post_id, array( 'pattern' => $this->weekly() ), $meta )['notifies'];

		$this->assertFalse( $notifies( $later ), 'Nobody is going.' );

		$this->rsvp( $post_id, '20990112T190000' );

		$this->assertTrue( $notifies( $later ) );
		$this->assertTrue( $notifies( $eastern ), 'The same date and time, in another timezone.' );
		$this->assertFalse( $notifies( $this->meta() ), 'Nothing changes.' );
	}

	/**
	 * A change that brings a date back says that people are emailed only when someone was told that it's gone.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::returning
	 *
	 * @return void
	 */
	public function test_notifies_of_a_returning_date(): void {
		$post_id  = $this->series();
		$rules    = ( new Event( $post_id ) )->rules();
		$notifies = fn(): bool
			=> $this->preview_data( $post_id, array( 'pattern' => $this->weekly() ), $this->meta() )['notifies'];

		$this->rsvp( $post_id, '20990126T190000' );

		$row = array_merge( $rules->all()[0]->to_meta(), array( 'ends_on' => '2099-01-19' ) );

		$this->assertTrue( $rules->replace( array( $row ) ) );
		$this->assertFalse( $notifies(), 'Nobody was told yet.' );

		$ids = Rsvp_Query::get_instance()->get_rsvps(
			array(
				'post_id' => $post_id,
				'fields'  => 'ids',
			)
		);

		$this->assertCount( 1, $ids );
		update_comment_meta( $ids[0], Schedule_Notifier::REMOVED_META_KEY, array( 'start' => 1 ) );
		$this->assertTrue( $notifies() );

		$returning = fn( array $held ): array => array_values(
			Utility::invoke_hidden_method(
				$this->changes( $post_id ),
				'returning',
				array( $held, $this->next_weekly() )
			)
		);

		$this->assertSame(
			array( '20990126T190000', '21050105T190000' ),
			$returning( array( '20990119T190000', '20990126T190000', '20990127T190000', '21050105T190000' ) ),
			'Not one that was there all along, or that stays gone, but also one years ahead.'
		);
	}

	/**
	 * The rule of a weekly series on Mondays, without an end.
	 *
	 * @since TBD
	 *
	 * @return Rule[] The rule.
	 */
	private function next_weekly(): array {
		return ( new Event( $this->series() ) )->rules()->all();
	}

	/**
	 * An occurrence canceled on its own is left out of those attendees are told about.
	 *
	 * @since TBD
	 *
	 * @covers ::not_canceled
	 *
	 * @return void
	 */
	public function test_not_canceled(): void {
		$post_id = $this->series();
		$ids     = array( '20990112T190000', '20990119T190000' );

		Occurrence_Status::set(
			get_post( Overrides::get_instance()->save( $post_id, $ids[0] ) ),
			Status::STATUS_CANCELED
		);

		$this->assertSame(
			array( $ids[1] ),
			array_values(
				Utility::invoke_hidden_method(
					$this->changes( $post_id ),
					'not_canceled',
					array( array_flip( $ids ) )
				)
			)
		);
	}

	/**
	 * An event's change, as a request describes it.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $value   The `gatherpress_repeat` value.
	 * @param array<string, mixed> $meta    The event's occurrences, if any.
	 *
	 * @return Repeat_Changes The change.
	 */
	protected function changes( int $post_id, array $value = array(), array $meta = array() ): Repeat_Changes {
		$request = new WP_REST_Request();

		$request->set_param( 'post_id', $post_id );
		$request->set_param( Repeat_Field::FIELD, $value );

		if ( $meta ) {
			$request->set_param( 'meta', $meta );
		}

		return new Repeat_Changes( $post_id, $request, new Repeat_Planner() );
	}

	/**
	 * A removed occurrence that people are attending says where their RSVPs could move.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::with_targets
	 *
	 * @return void
	 */
	public function test_removed_occurrences_have_targets(): void {
		$post_id = $this->series();

		add_filter( 'gatherpress_event_occurrence_index_horizon', static fn(): int => 1200 );
		$this->rsvp( $post_id, '20990112T190000' );
		( new Rsvp( $post_id, '20990126T190000' ) )->save( $this->factory()->user->create(), 'not_attending' );

		$value    = array( 'pattern' => array_merge( $this->weekly(), array( 'interval' => 4 ) ) );
		$listed   = $this->preview_data( $post_id, $value, $this->meta() )['removed']['occurrences'];
		$entries  = array_column( $listed, null, 'id' );
		$expected = array(
			'next'       => '20990202T190000',
			'same_month' => '20990105T190000',
		);

		$this->assertSame(
			$expected,
			array_map( static fn( array $target ): string => $target['id'], $entries['20990112T190000']['targets'] )
		);
		$this->assertNotSame( '', $entries['20990112T190000']['targets']['next']['label'] );
		$this->assertSame( 0, $entries['20990112T190000']['kept'] );
		$this->assertArrayNotHasKey( 'targets', $entries['20990119T190000'], 'It has no RSVPs.' );
		$this->assertArrayNotHasKey( 'targets', $entries['20990126T190000'], 'Nobody is attending it.' );

		// Without a schedule, there is nothing to choose.
		$holding = array( '20990112T190000' => 1 );
		$changes = $this->changes( $post_id, $value, $this->meta() );
		$removed = array(
			'20990112T190000' => ( new Event( $post_id ) )->occurrences()->find( '20990112T190000' ),
		);
		$group   = array(
			'total'       => 1,
			'occurrences' => array(
				array_diff_key( $entries['20990112T190000'], array_flip( array( 'targets', 'kept' ) ) ),
			),
		);

		$this->assertSame(
			$group,
			Utility::invoke_hidden_method( $changes, 'with_targets', array( $group, $removed, array(), $holding ) )
		);

		// Nor for one that has passed.
		$rules = ( new Event( $post_id ) )->rules()->all();
		$past  = Rule::from_meta( array_merge( $rules[0]->to_meta(), array( 'starts_on' => '2020-01-06' ) ) );
		$gone  = array( '20990112T190000' => $past->find( '20200113T190000', $post_id, 'scheduled' ) );

		$this->assertSame(
			$group,
			Utility::invoke_hidden_method( $changes, 'with_targets', array( $group, $gone, $rules, $holding ) )
		);

		// An ended schedule leaves nowhere to move to.
		$ended = ( new Event( $post_id ) )->rules()->all()[0]->to_meta();
		$rule  = Rule::from_meta( array_merge( $ended, array( 'ends_on' => '2099-01-05' ) ) );
		$found = Utility::invoke_hidden_method(
			$changes,
			'with_targets',
			array( $group, $removed, array( $rule ), $holding )
		);

		$this->assertNull( $found['occurrences'][0]['targets']['next'] );
	}

	/**
	 * An occurrence moved on its own is listed at its own date, and one that a change carries along isn't moved by it.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::at
	 *
	 * @return void
	 */
	public function test_occurrence_moved_on_its_own(): void {
		$post_id  = $this->series( array( 'ends_on' => '2099-01-26' ) );
		$override = Overrides::get_instance()->save( $post_id, '20990119T190000' );

		$this->rsvp( $post_id, '20990119T190000' );
		$this->assertTrue(
			( new Move( get_post( $override ) ) )->set(
				array(
					'start' => '2099-01-20 18:00:00',
					'end'   => '2099-01-20 19:00:00',
				)
			)
		);

		$until   = static fn( string $ends_on ): array => array( 'ends_on' => $ends_on );
		$pattern = fn( string $ends_on ): array => array(
			'pattern' => array_merge( $this->weekly(), $until( $ends_on ) ),
		);
		$later   = $this->preview_data( $post_id, $pattern( '2099-01-26' ), $this->meta( '20:00:00', '21:00:00' ) );

		$this->assertSame( 3, $later['moved']['total'], 'All but the one with its own date.' );
		$this->assertFalse( $later['notifies'], 'Its attendees\' date stays.' );

		$shorter = $this->preview_data( $post_id, $pattern( '2099-01-18' ), $this->meta() );
		$removed = array_column( $shorter['removed']['occurrences'], 'label', 'id' );

		$this->assertStringContainsString( 'January 20, 2099', $removed['20990119T190000'] );
		$this->assertStringContainsString( 'January 26, 2099', $removed['20990126T190000'] );
		$this->assertTrue( $shorter['notifies'] );
	}

	/**
	 * The preview lists a moved first occurrence that stopping the repeat puts back, and says attendees are emailed.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::put_back
	 *
	 * @return void
	 */
	public function test_stopping_the_repeat_with_a_moved_first_occurrence(): void {
		$post_id = $this->series( array( 'ends_on' => '2099-01-26' ) );
		$first   = (string) ( new Event( $post_id ) )->occurrences()->primary()?->recurrence_id;
		$stop    = array( 'pattern' => null );

		$this->rsvp( $post_id, $first );
		$this->assertFalse( $this->preview_data( $post_id, $stop, $this->meta() )['notifies'] );

		$this->assertTrue(
			( new Move( get_post( Overrides::get_instance()->save( $post_id, $first ) ) ) )->set(
				array(
					'start' => '2099-01-07 18:00:00',
					'end'   => '2099-01-07 19:00:00',
				)
			)
		);

		$preview = $this->preview_data( $post_id, $stop, $this->meta() );

		$this->assertTrue( $preview['notifies'] );
		$this->assertSame( 1, $preview['moved']['total'] );
		$this->assertStringContainsString( 'January 7, 2099', $preview['moved']['occurrences'][0]['from']['label'] );
		$this->assertStringContainsString( 'January 5, 2099', $preview['moved']['occurrences'][0]['to']['label'] );

		// On another date than its first occurrence's, the event isn't left with that one, so it is removed.
		$meta    = $this->meta( '2099-01-08 18:00:00', '2099-01-08 19:00:00' );
		$preview = $this->preview_data( $post_id, $stop, $meta );

		$this->assertSame( 0, $preview['moved']['total'] );
		$this->assertStringContainsString( 'January 7, 2099', $preview['removed']['occurrences'][0]['label'] );
	}
}
