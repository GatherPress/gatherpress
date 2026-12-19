<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat_Preview.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Repeat_Preview;
use GatherPress\Core\Event\Rule;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Repeat_Preview.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat_Preview
 */
class Test_Repeat_Preview extends Base {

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
	 * The class's hooks, and its route.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_register(): void {
		$instance = Repeat_Preview::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'rest_api_init',
					'priority' => 10,
					'callback' => array( $instance, 'register' ),
				),
			),
			$instance
		);

		$this->assertArrayHasKey( '/gatherpress/v1/event/repeat-preview', rest_get_server()->get_routes() );
	}

	/**
	 * Only someone who can edit the event may ask, and only about an event.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_permission_and_args(): void {
		$post_id = $this->series();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->preview( $post_id, array( 'pattern' => $this->weekly() ) )->get_status() );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			400,
			$this->preview( $this->factory()->post->create(), array( 'pattern' => null ) )->get_status(),
			'Not an event.'
		);
	}

	/**
	 * A value a save would refuse gives the save's error.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 *
	 * @return void
	 */
	public function test_refused_change(): void {
		$response = $this->preview( $this->series(), array( 'from' => '2099-01-01' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
	}

	/**
	 * A value the field's schema refuses, as a save would, isn't previewed.
	 *
	 * @since TBD
	 *
	 * @covers ::register
	 *
	 * @return void
	 */
	public function test_value_checked_against_the_schema(): void {
		$post_id = $this->series();

		foreach ( array( 0, Rule::MAX_INTERVAL + 1 ) as $interval ) {
			$response = $this->preview(
				$post_id,
				array( 'pattern' => array_merge( $this->weekly(), array( 'interval' => $interval ) ) ),
				$this->meta()
			);

			$this->assertSame( 400, $response->get_status(), "Interval {$interval}." );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}
	}

	/**
	 * Sending the saved schedule back changes no dates.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 * @covers ::next_rules
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_unchanged_schedule(): void {
		$data = $this->preview_data( $this->series(), array( 'pattern' => $this->weekly() ), $this->meta() );

		foreach ( array( 'removed', 'moved', 'added' ) as $group ) {
			$this->assertSame( 0, $data[ $group ]['total'] );
			$this->assertSame( array(), $data[ $group ]['dates'] );
		}

		$this->assertNull( $data['through'] );
	}

	/**
	 * A new time moves every date, with its RSVPs, to the same day's new time.
	 *
	 * @since TBD
	 *
	 * @covers ::preview
	 * @covers ::next_rules
	 * @covers ::changes
	 * @covers ::gone
	 * @covers ::rsvp_counts
	 * @covers ::moved_group
	 * @covers ::entry
	 * @covers ::by_id
	 * @covers \GatherPress\Core\Event\Date_Aliases::compare
	 *
	 * @return void
	 */
	public function test_new_time_moves_dates(): void {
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
		$this->assertGreaterThan( Repeat_Preview::SHOWN, $moved['total'] );
		// The first few, and every one with RSVPs past them.
		$this->assertCount( Repeat_Preview::SHOWN + 1, $moved['dates'] );
		$this->assertSame( '20990601T190000', $moved['dates'][ Repeat_Preview::SHOWN ]['from']['id'] );
		$this->assertSame( 1, $moved['dates'][ Repeat_Preview::SHOWN ]['from']['rsvps'] );
		$this->assertSame( '20990601T200000', $moved['dates'][ Repeat_Preview::SHOWN ]['to']['id'] );
		$this->assertSame( '20990105T190000', $moved['dates'][0]['from']['id'] );
		$this->assertSame( 0, $moved['dates'][0]['from']['rsvps'], 'Listed among dates with RSVPs, but has none.' );
		$this->assertSame( '20990105T200000', $moved['dates'][0]['to']['id'] );
		$this->assertSame( 2, $moved['dates'][1]['from']['rsvps'] );
		$this->assertSame( '20990112T200000', $moved['dates'][1]['to']['id'] );
		$this->assertNotSame( '', $moved['dates'][1]['to']['label'] );
		// The series goes on past the dates compared, so the preview says how far it compared.
		$this->assertIsString( $data['through'] );
	}

	/**
	 * A series whose dates all fit in the comparison is compared in full.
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
	 * A removed date with RSVPs past the dates compared is still listed, and a kept one isn't.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 * @covers ::rsvp_counts
	 *
	 * @return void
	 */
	public function test_removed_beyond_the_dates_compared(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '21050105T190000' );
		$this->orphan_rsvp( $post_id, '21050106T190000' );

		$ended   = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-01-25' ) ) ),
			$this->meta()
		);
		$removed = array_column( $ended['removed']['dates'], 'rsvps', 'id' );

		$this->assertIsString( $ended['through'] );
		$this->assertSame( 1, $removed['21050105T190000'] ?? null );
		$this->assertArrayNotHasKey( '21050106T190000', $removed, 'Not a date of the series.' );
		$this->assertSame( count( $ended['removed']['dates'] ), Repeat_Preview::SHOWN + 1 );

		$kept = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'WE' ) ) ) ),
			$this->meta()
		);

		$this->assertSame( 0, $kept['removed']['total'], 'Every Monday stays.' );
	}

	/**
	 * A removed date with RSVPs is listed when the series' dates are further apart than the comparison looks.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_removed_beyond_sparse_dates(): void {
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

		$this->assertIsString( $data['through'], 'The next date, in 2105, is past the dates compared.' );
		$this->assertSame( array( '21050105T190000' => 1 ), array_column( $data['removed']['dates'], 'rsvps', 'id' ) );
	}

	/**
	 * A started series whose next date is past the comparison still has that date's RSVPs listed when it stops.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::removed_beyond
	 *
	 * @return void
	 */
	public function test_removed_beyond_without_dates_compared(): void {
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

		$this->assertIsString( $data['through'], 'The next date, in seven years, is past the dates compared.' );
		$this->assertSame( array( $next => 1 ), array_column( $data['removed']['dates'], 'rsvps', 'id' ) );
	}

	/**
	 * The removed dates past those compared, called directly, since xdebug misses it when `changes()` calls it.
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
		$beyond  = static fn( ?Occurrence $last, callable $gone, array $map = array() ): array => array_keys(
			Utility::invoke_hidden_method(
				Repeat_Preview::get_instance(),
				'removed_beyond',
				array( $post_id, $last, $gone, $map )
			)
		);
		$all     = static fn(): bool => true;

		$this->assertSame( array(), $beyond( null, $all ), 'Every date was compared.' );
		$this->assertSame(
			array( '21050112T190000' ),
			$beyond( $through, $all ),
			'Only the dates past the last one compared.'
		);
		$this->assertSame(
			array( '21050105T190000', '21050112T190000' ),
			$beyond( $earlier, $all ),
			'Not the orphaned RSVP\'s date, which the series lacks.'
		);
		$this->assertSame( array(), $beyond( $earlier, static fn(): bool => false ), 'Kept dates aren\'t removed.' );
		$this->assertSame(
			array( '21050105T190000' ),
			$beyond( $earlier, $all, array( '21050112T190000' => '21050113T190000' ) ),
			'A moved date isn\'t removed.'
		);
	}

	/**
	 * An earlier end removes the later dates, and lists every one with RSVPs past the first few.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 * @covers ::rsvp_counts
	 *
	 * @return void
	 */
	public function test_earlier_end_removes_dates(): void {
		$post_id = $this->series();

		$this->rsvp( $post_id, '20990601T190000' );

		$data    = $this->preview_data(
			$post_id,
			array( 'pattern' => array_merge( $this->weekly(), array( 'ends_on' => '2099-01-25' ) ) ),
			$this->meta()
		);
		$removed = $data['removed'];

		$this->assertSame( 0, $data['moved']['total'], 'With no dates added, nothing moves.' );
		$this->assertSame( 0, $data['added']['total'] );
		$this->assertCount( Repeat_Preview::SHOWN + 1, $removed['dates'] );
		$this->assertSame( '20990126T190000', $removed['dates'][0]['id'] );
		$this->assertSame( 0, $removed['dates'][0]['rsvps'] );
		$this->assertSame( '20990601T190000', $removed['dates'][ Repeat_Preview::SHOWN ]['id'] );
		$this->assertSame( 1, $removed['dates'][ Repeat_Preview::SHOWN ]['rsvps'] );
	}

	/**
	 * An all-day series' dates, whose IDs are numbers, are removed the same way.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 * @covers ::rsvp_counts
	 *
	 * @return void
	 */
	public function test_all_day_dates(): void {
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

		$this->assertSame( '20990119', $data['removed']['dates'][0]['id'] );
		$this->assertSame( 1, $data['removed']['dates'][0]['rsvps'] );
	}

	/**
	 * A second weekday adds dates, and a one-off event's own date isn't added when it starts repeating.
	 *
	 * @since TBD
	 *
	 * @covers ::changes
	 * @covers ::group
	 *
	 * @return void
	 */
	public function test_added_dates(): void {
		$data = $this->preview_data(
			$this->series(),
			array( 'pattern' => array_merge( $this->weekly(), array( 'weekdays' => array( 'MO', 'TH' ) ) ) ),
			$this->meta()
		);

		$this->assertSame( 0, $data['removed']['total'] );
		$this->assertSame( 0, $data['moved']['total'] );
		$this->assertSame( '20990108T190000', $data['added']['dates'][0]['id'] );
		$this->assertCount( Repeat_Preview::SHOWN, $data['added']['dates'] );

		$one_off = $this->one_off();
		$data    = $this->preview_data( $one_off, array( 'pattern' => $this->weekly() ), $this->meta() );

		$this->assertSame( '20990112T190000', $data['added']['dates'][0]['id'], 'Its own date is already there.' );
	}

	/**
	 * Stopping an unstarted series keeps only the event's own date.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 * @covers ::gone
	 *
	 * @return void
	 */
	public function test_stop_keeps_own_date(): void {
		$data = $this->preview_data( $this->series(), array( 'pattern' => null ), $this->meta() );

		$this->assertSame( '20990112T190000', $data['removed']['dates'][0]['id'], 'The first date stays.' );
		$this->assertSame( 0, $data['moved']['total'] );
		$this->assertSame( 0, $data['added']['total'] );
	}

	/**
	 * Without a valid date to keep, every date is gone once a series stops.
	 *
	 * @since TBD
	 *
	 * @covers ::gone
	 *
	 * @return void
	 */
	public function test_gone_without_a_date(): void {
		$request = new WP_REST_Request();

		$request->set_param( 'meta', array( 'gatherpress_datetime' => '{"dateTimeStart":"soon"}' ) );

		$gone  = Utility::invoke_hidden_method( Repeat_Preview::get_instance(), 'gone', array( 0, array(), $request ) );
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( '2099-01-05 19:00:00', $utc );

		$this->assertTrue( $gone( new Occurrence( 0, '20990105T190000', $start, $start ) ) );
	}

	/**
	 * Rows a change can't leave are an error.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 *
	 * @return void
	 */
	public function test_next_rules_refusal(): void {
		$result = Utility::invoke_hidden_method(
			Repeat_Preview::get_instance(),
			'next_rules',
			array(
				$this->series(),
				array(
					'action' => 'change',
					'from'   => '2099-02-01',
					'rows'   => array( 'not a rule' ),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_invalid_rule', $result->get_error_code() );
	}

	/**
	 * A started series changes from tomorrow: a new time moves the dates from then on, and a stop removes them.
	 *
	 * @since TBD
	 *
	 * @covers ::next_rules
	 * @covers ::changes
	 * @covers \GatherPress\Core\Event\Rules::rows_after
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
		$this->assertStringEndsWith( 'T200000', $moved['moved']['dates'][0]['to']['id'] );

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
	 * Ask the route.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $value   The `gatherpress_repeat` value.
	 * @param array<string, mixed> $meta    The event's dates, if any.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function preview( int $post_id, array $value, array $meta = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/repeat-preview' );
		$body    = array(
			'post_id'            => $post_id,
			'gatherpress_repeat' => $value,
		);

		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $meta ? $body + array( 'meta' => $meta ) : $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Ask the route, expecting the dates.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $value   The `gatherpress_repeat` value.
	 * @param array<string, mixed> $meta    The event's dates, if any.
	 *
	 * @return array<string, mixed> The response's data.
	 */
	protected function preview_data( int $post_id, array $value, array $meta = array() ): array {
		$response = $this->preview( $post_id, $value, $meta );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * The editor's dates for January 5, 2099 in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $start The start time.
	 * @param string $end   The end time.
	 *
	 * @return array<string, mixed> The meta.
	 */
	protected function meta( string $start = '19:00:00', string $end = '20:00:00' ): array {
		return array(
			'gatherpress_datetime' => (string) wp_json_encode(
				array(
					'dateTimeStart' => "2099-01-05 {$start}",
					'dateTimeEnd'   => "2099-01-05 {$end}",
					'timezone'      => 'UTC',
				)
			),
		);
	}

	/**
	 * A weekly pattern on Mondays, as the editor sends it.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The pattern.
	 */
	protected function weekly(): array {
		return array(
			'frequency'       => 'WEEKLY',
			'interval'        => 1,
			'weekdays'        => array( 'MO' ),
			'month_day'       => null,
			'ordinal_weekday' => null,
			'ends_on'         => null,
		);
	}

	/**
	 * A published weekly series on Mondays at 19:00 UTC from January 5, 2099, saved as the editor saves it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields of its rule to change.
	 *
	 * @return int The post ID.
	 */
	protected function series( array $changes = array() ): int {
		$post_id = $this->one_off();

		( new Event( $post_id ) )->rules()->replace(
			array(
				array_merge(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
					$changes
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
	 * A draft one-off event on January 5, 2099 at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function one_off(): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		update_post_meta( $post_id, 'gatherpress_datetime', $this->meta()['gatherpress_datetime'] );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 20:00:00',
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * An RSVP linked to a date the series doesn't have.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $date    The date's recurrence ID.
	 *
	 * @return void
	 */
	protected function orphan_rsvp( int $post_id, string $date ): void {
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
			)
		);

		$this->assertTrue( Occurrence_Link::get_instance()->link( $comment_id, $post_id, $date ) );
	}

	/**
	 * An attending RSVP to one date, from a new user.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $date    The date's recurrence ID.
	 *
	 * @return void
	 */
	protected function rsvp( int $post_id, string $date ): void {
		$user_id = $this->factory()->user->create();
		$saved   = ( new Rsvp( $post_id, $date ) )->save( $user_id, 'attending' );

		$this->assertSame( 'attending', $saved['status'] );
	}
}
