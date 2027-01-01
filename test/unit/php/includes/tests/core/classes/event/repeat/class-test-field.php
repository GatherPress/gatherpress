<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Repeat\Field.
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
use GatherPress\Core\Event\Repeat\Field as Repeat_Field;
use GatherPress\Core\Event\Repeat\History;
use GatherPress\Core\Event\Repeat\Planner as Repeat_Planner;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Repeat\Timing;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Field.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Repeat\Field
 */
class Test_Field extends Base {

	/**
	 * Log in as an administrator, who can edit events, and add the field's check again.
	 *
	 * The REST server is built once and kept, while hooks are restored after
	 * each test, so `rest_api_init` wouldn't add the check again on its own.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Repeat_Field::get_instance()->register();
	}

	/**
	 * A local date some days from today in New York.
	 *
	 * @since TBD
	 *
	 * @param int $days Days from today, negative for the past.
	 *
	 * @return string The date, as `Y-m-d`.
	 */
	protected function day( int $days ): string {
		$today = new DateTimeImmutable( 'today', new DateTimeZone( 'America/New_York' ) );

		return $today->modify( sprintf( '%+d days', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * The two-letter weekday code of an occurrence.
	 *
	 * @since TBD
	 *
	 * @param string $date The date, as `Y-m-d`.
	 *
	 * @return string The code, such as `MO`.
	 */
	protected function weekday( string $date ): string {
		return strtoupper( substr( gmdate( 'D', (int) strtotime( $date ) ), 0, 2 ) );
	}

	/**
	 * An event's schedule as the field describes it.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, mixed> The schedule.
	 */
	protected function schedule( int $post_id ): array {
		return Utility::invoke_hidden_method(
			Repeat_Field::get_instance(),
			'describe_schedule',
			array( new Event( $post_id ) )
		);
	}

	/**
	 * The editor's `gatherpress_datetime` meta for an occurrence.
	 *
	 * @since TBD
	 *
	 * @param string $date  The local date.
	 * @param string $start The local start time.
	 * @param string $end   The local end time.
	 *
	 * @return string The JSON.
	 */
	protected function datetime_json( string $date, string $start = '19:00:00', string $end = '20:30:00' ): string {
		return (string) wp_json_encode(
			array(
				'dateTimeStart' => "{$date} {$start}",
				'dateTimeEnd'   => "{$date} {$end}",
				'timezone'      => 'America/New_York',
			)
		);
	}

	/**
	 * Create an event with saved dates.
	 *
	 * @since TBD
	 *
	 * @param string $status The post status.
	 * @param int    $days   Days from today of its date.
	 *
	 * @return int The post ID.
	 */
	protected function event( string $status = 'draft', int $days = 7 ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => $status,
			)
		);

		update_post_meta( $post_id, 'gatherpress_datetime', $this->datetime_json( $this->day( $days ) ) );
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $this->day( $days ) . ' 19:00:00',
				'datetime_end'   => $this->day( $days ) . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		return $post_id;
	}

	/**
	 * A published weekly series that started some days ago.
	 *
	 * @since TBD
	 *
	 * @param int $days_ago Days since its first occurrence.
	 *
	 * @return int The post ID.
	 */
	protected function started_series( int $days_ago = 14 ): int {
		$post_id = $this->event();

		( new Event( $post_id ) )->rules()->replace( array( $this->rule_row( $this->day( -$days_ago ) ) ) );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * A weekly rule row.
	 *
	 * @since TBD
	 *
	 * @param string               $starts_on The first occurrence.
	 * @param array<string, mixed> $changes   Fields to replace.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function rule_row( string $starts_on, array $changes = array() ): array {
		return array_merge(
			array(
				'starts_on' => $starts_on,
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'America/New_York',
				'duration'  => 90,
			),
			$changes
		);
	}

	/**
	 * A yearly series' next anniversary from tomorrow.
	 *
	 * @since TBD
	 *
	 * @param string $start The series' first occurrence.
	 *
	 * @return string The date, as `Y-m-d`.
	 */
	protected function next_anniversary( string $start ): string {
		$tomorrow = $this->day( 1 );
		$month    = substr( $start, 5 );

		// A February 29 recurs only in leap years, as RFC 5545 counts it.
		for ( $year = (int) substr( $tomorrow, 0, 4 ); ; $year++ ) {
			$date = sprintf( '%d-%s', $year, $month );

			$real = checkdate( (int) substr( $month, 0, 2 ), (int) substr( $month, 3, 2 ), $year );

			if ( $real && $date >= $tomorrow ) {
				return $date;
			}
		}
	}

	/**
	 * Save an event through REST.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $body    The request body.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function save( int $post_id, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', rest_get_route_for_post( $post_id ) );

		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	/**
	 * An event's rules as start, end, pattern and times.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, string> One line per rule.
	 */
	protected function rules( int $post_id ): array {
		$lines = array();

		foreach ( ( new Event( $post_id ) )->rules()->all() as $rule ) {
			$lines[] = sprintf(
				'%s %s %s %s',
				$rule->starts_on->format( 'Y-m-d' ),
				$rule->ends_on ? $rule->ends_on->format( 'Y-m-d' ) : 'open',
				$rule->rrule() ?? 'one occurrence',
				implode( ',', $rule->times )
			);
		}

		return $lines;
	}

	/**
	 * The field is added to every event post type, with its check.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 * @covers ::register
	 * @covers ::schema
	 *
	 * @return void
	 */
	public function test_register(): void {
		global $wp_rest_additional_fields;

		$instance = Repeat_Field::get_instance();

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

		$instance->register();

		$this->assertArrayHasKey( Repeat_Field::FIELD, $wp_rest_additional_fields[ Event::POST_TYPE ] );
		$this->assertSame(
			10,
			has_filter( 'rest_pre_insert_' . Event::POST_TYPE, array( $instance, 'validate' ) )
		);
	}

	/**
	 * A draft gets a pattern from its own occurrences, and reads it back.
	 *
	 * @since TBD
	 *
	 * @covers ::update_value
	 * @covers ::get_value
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Planner::row
	 * @covers \GatherPress\Core\Event\Repeat\Planner::valid_row
	 * @covers \GatherPress\Core\Event\Repeat\Pattern::rrule
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 * @covers \GatherPress\Core\Event\Repeat\Rules::is_under_way
	 * @covers ::describe_schedule
	 * @covers ::describe
	 * @covers \GatherPress\Core\Event\Repeat\Planner::datetime_payload
	 *
	 * @return void
	 */
	public function test_draft_gets_a_pattern(): void {
		$post_id  = $this->event();
		$date     = $this->day( 10 );
		$response = $this->save(
			$post_id,
			array(
				'meta'              => array(
					'gatherpress_datetime' => $this->datetime_json( $date, '18:00:00', '19:00:00' ),
				),
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'weekly',
						'interval'  => 2,
						'weekdays'  => array( 'MO', 'TH' ),
						'ends_on'   => $this->day( 100 ),
					),
				),
			)
		);
		$schedule = $response->get_data()[ Repeat_Field::FIELD ];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( "{$date} " . $this->day( 100 ) . ' FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,TH 18:00' ),
			$this->rules( $post_id ),
			'The rule starts on the new start date, at its time.'
		);
		$this->assertSame( 60, $schedule['pattern']['duration'] );
		$this->assertSame( array( 'MO', 'TH' ), $schedule['pattern']['weekdays'] );
		$this->assertNull( $schedule['scheduled'] );
		$this->assertFalse( $schedule['ended'] );
		$this->assertTrue( $schedule['showable'] );
	}

	/**
	 * A draft can carry an all-day pattern, and stop repeating.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 * @covers \GatherPress\Core\Event\Repeat\Pattern::rrule
	 *
	 * @return void
	 */
	public function test_draft_all_day_and_stop(): void {
		$post_id = $this->event();
		$date    = $this->day( 10 );

		$this->save(
			$post_id,
			array(
				'meta'              => array(
					'gatherpress_datetime'   => $this->datetime_json( $date, '00:00:00', '23:59:59' ),
					'gatherpress_is_all_day' => true,
				),
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency'       => 'MONTHLY',
						'ordinal_weekday' => array( -1, 'fr' ),
					),
				),
			)
		);

		$rule = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertTrue( $rule->is_all_day );
		$this->assertSame( 1440, $rule->duration );
		$this->assertSame( 'FREQ=MONTHLY;BYDAY=-1FR', $rule->rrule() );

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => null ) ) );

		$this->assertSame( array(), $this->rules( $post_id ), 'Without a pattern, a draft stops repeating.' );
	}

	/**
	 * A new weekly schedule takes the site's week start, and keeps it when the setting changes.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Pattern::rrule
	 * @covers \GatherPress\Core\Event\Repeat\Planner::week_start
	 *
	 * @return void
	 */
	public function test_week_start(): void {
		$post_id = $this->event();
		$body    = array(
			Repeat_Field::FIELD => array(
				'pattern' => array(
					'frequency' => 'WEEKLY',
					'interval'  => 2,
					'weekdays'  => array( 'SU', 'MO' ),
				),
			),
		);

		update_option( 'start_of_week', 0 );
		$this->save( $post_id, $body );

		$rule = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( 'SU', $rule->week_start );
		$this->assertStringEndsWith( ';WKST=SU', $rule->rrule() );

		update_option( 'start_of_week', 1 );
		$this->save( $post_id, $body );

		$field = Repeat_Field::get_instance();
		$after = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( $rule->change_id, $after->change_id, 'Unchanged.' );
		$this->assertSame( 'MO', Utility::invoke_hidden_method( new Repeat_Planner(), 'week_start', array( 0 ) ) );

		update_option( 'start_of_week', 0 );
		$monthly = $this->event();

		$this->save(
			$monthly,
			array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'MONTHLY' ) ) )
		);

		$this->assertSame(
			'SU',
			Utility::invoke_hidden_method( new Repeat_Planner(), 'week_start', array( $monthly ) )
		);
		$this->assertStringNotContainsString( 'WKST', ( new Event( $monthly ) )->rules()->all()[0]->rrule() );

		$not_a_day = static fn(): string => 'not a day';

		add_filter( 'pre_option_start_of_week', $not_a_day );
		$this->assertSame( 'MO', Utility::invoke_hidden_method( new Repeat_Planner(), 'week_start', array( 0 ) ) );
		remove_filter( 'pre_option_start_of_week', $not_a_day );
	}

	/**
	 * Saving the same pattern again changes nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Planner::rows_of
	 * @covers \GatherPress\Core\Event\Repeat\Planner::without_change_id
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_unchanged_pattern_writes_nothing(): void {
		$post_id = $this->event();
		$body    = array(
			Repeat_Field::FIELD => array(
				'pattern' => array(
					'frequency' => 'MONTHLY',
					'month_day' => 11,
				),
			),
		);

		$this->save( $post_id, $body );
		$change_id = ( new Event( $post_id ) )->rules()->all()[0]->change_id;
		$response  = $this->save( $post_id, $body );

		$this->assertSame( 200, $response->get_status(), 'The unchanged save succeeds.' );
		$this->assertSame( $change_id, ( new Event( $post_id ) )->rules()->all()[0]->change_id );
	}

	/**
	 * A started series changes from tomorrow by default, with a new time, and shows the change as scheduled.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_date
	 * @covers \GatherPress\Core\Event\Repeat\Planner::first_date
	 * @covers \GatherPress\Core\Event\Repeat\Planner::today
	 * @covers ::describe_schedule
	 * @covers \GatherPress\Core\Event\Repeat\Planner::grouped
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 *
	 * @return void
	 */
	public function test_started_series_changes_from_tomorrow(): void {
		$post_id  = $this->started_series();
		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'times'     => array( '20:00' ),
						'duration'  => 60,
					),
				),
			)
		);
		$schedule = $response->get_data()[ Repeat_Field::FIELD ];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				sprintf(
					'%s %s FREQ=WEEKLY;BYDAY=%s 19:00',
					$this->day( -14 ),
					$this->day( 0 ),
					$this->weekday( $this->day( -14 ) )
				),
				$this->day( 1 ) . ' open FREQ=DAILY 20:00',
			),
			$this->rules( $post_id ),
			'The current rule ends today and the new one starts tomorrow.'
		);
		$this->assertSame( array( '20:00' ), $schedule['pattern']['times'], 'The rule from tomorrow on.' );
		$this->assertNull( $schedule['scheduled'], 'The rule ending today is history.' );
	}

	/**
	 * A started series moves to another venue from tomorrow, in the same cycle, and only editors are told where.
	 *
	 * @since TBD
	 *
	 * @covers ::with_venue
	 * @covers ::describe
	 * @covers ::get_value
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 * @covers \GatherPress\Core\Event\Repeat\Planner::row
	 *
	 * @return void
	 */
	public function test_started_series_changes_venue(): void {
		$this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Park & Garden',
				'post_name'   => 'park',
			)
		);

		$post_id = $this->event();

		// Eight days ago, so the next occurrence of every other week is in six days, not tomorrow or after eight.
		( new Event( $post_id ) )->rules()->replace(
			array( $this->rule_row( $this->day( -8 ), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) ) )
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$park     = get_term_by( 'slug', '_park', Venue::TAXONOMY )->term_id;
		$pattern  = $this->schedule( $post_id )['pattern'];
		$response = $this->save(
			$post_id,
			array( Repeat_Field::FIELD => array( 'pattern' => array_merge( $pattern, array( 'venue' => $park ) ) ) )
		);
		$value    = $response->get_data()[ Repeat_Field::FIELD ];
		$rules    = ( new Event( $post_id ) )->rules()->all();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $rules );
		$this->assertSame( 0, $rules[0]->venue );
		$this->assertSame( $park, $rules[1]->venue );
		$this->assertSame( $this->day( 6 ), $rules[1]->starts_on->format( 'Y-m-d' ), 'The same weeks.' );

		$shown = $value['scheduled'] ?? $value['pattern'];
		$this->assertSame( $park, $shown['venue'] );
		$this->assertSame( 'Park & Garden', $shown['venue_name'] );

		$again = $this->save( $post_id, array( Repeat_Field::FIELD => $value ) );
		$this->assertSame( 200, $again->get_status() );
		$this->assertEquals( $rules, ( new Event( $post_id ) )->rules()->all(), 'Sent back, nothing changes.' );

		wp_set_current_user( 0 );

		$public = rest_do_request( new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) ) );
		$value  = $public->get_data()[ Repeat_Field::FIELD ];
		$shown  = $value['scheduled'] ?? $value['pattern'];
		$this->assertSame( 0, $shown['venue'], 'The venue can be hidden.' );
		$this->assertSame( '', $shown['venue_name'] );
		$this->assertNull(
			Utility::invoke_hidden_method(
				Repeat_Field::get_instance(),
				'with_venue',
				array( null, new Event( $post_id ), true )
			)
		);
	}

	/**
	 * A schedule with a venue that doesn't exist is refused.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 *
	 * @return void
	 */
	public function test_unknown_venue_is_refused(): void {
		$post_id  = $this->started_series();
		$rules    = $this->rules( $post_id );
		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'venue'     => 999999,
					),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( "venue doesn't exist", $response->as_error()->get_error_message() );
		$this->assertSame( $rules, $this->rules( $post_id ) );
	}

	/**
	 * Every other week from a change date starts on the pattern's first occurrence after it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::first_date
	 *
	 * @return void
	 */
	public function test_change_starts_on_the_first_matching_occurrence(): void {
		$post_id = $this->started_series();
		$from    = new DateTimeImmutable( $this->day( 7 ), new DateTimeZone( 'UTC' ) );
		$weekday = strtoupper( substr( $from->modify( '+2 days' )->format( 'D' ), 0, 2 ) );

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $from->format( 'Y-m-d' ),
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'interval'  => 2,
						'weekdays'  => array( $weekday ),
					),
				),
			)
		);

		$rules = ( new Event( $post_id ) )->rules()->all();

		$this->assertSame( $from->modify( '+2 days' )->format( 'Y-m-d' ), end( $rules )->starts_on->format( 'Y-m-d' ) );
	}

	/**
	 * A change that only moves the end date ends the current rule, and one that changes nothing writes nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Planner::same_pattern
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 * @covers \GatherPress\Core\Event\Repeat\Rules::day_after
	 *
	 * @return void
	 */
	public function test_moving_the_end_date(): void {
		$post_id = $this->started_series();
		$pattern = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
			'times'     => array( '19:00' ),
			'duration'  => 90,
		);

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) ) );
		$this->assertCount( 1, $this->rules( $post_id ), 'The same pattern adds no rule.' );

		$ending = array(
			Repeat_Field::FIELD => array( 'pattern' => $pattern + array( 'ends_on' => $this->day( 30 ) ) ),
		);

		$this->save( $post_id, $ending );

		$this->assertSame( $this->day( 30 ), ( new Event( $post_id ) )->rules()->all()[0]->ends_on->format( 'Y-m-d' ) );
		$this->assertCount( 1, $this->rules( $post_id ), 'Only the end moved.' );

		$this->save( $post_id, $ending );
		$this->assertCount( 1, $this->rules( $post_id ), 'The same end changes nothing.' );
	}

	/**
	 * A started series stops repeating from an occurrence, and then reads as ended once its occurrences are history.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_change
	 * @covers ::describe_schedule
	 *
	 * @return void
	 */
	public function test_started_series_stops(): void {
		$post_id = $this->started_series();

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => null ) ) );

		$rule = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( $this->day( 0 ), $rule->ends_on->format( 'Y-m-d' ), 'It ends today.' );

		$past = $this->event();

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		$ended = $this->rule_row( $this->day( -30 ), array( 'ends_on' => $this->day( -2 ) ) );

		add_post_meta( $past, Rules::META_KEY, $ended );
		remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

		$schedule = $this->schedule( $past );

		$this->assertTrue( $schedule['ended'] );
		$this->assertSame( $this->day( -30 ), $schedule['pattern']['starts_on'], 'The last rule, not none.' );
	}

	/**
	 * Schedules the editor can't show as one pattern are marked so.
	 *
	 * @since TBD
	 *
	 * @covers ::describe_schedule
	 * @covers \GatherPress\Core\Event\Repeat\Planner::is_showable
	 * @covers \GatherPress\Core\Event\Repeat\Planner::event_timezone
	 *
	 * @return void
	 */
	public function test_unshowable_schedules(): void {
		$today      = $this->day( 0 );
		$two_times  = array( $this->rule_row( $today, array( 'times' => array( '09:00', '19:00' ) ) ) );
		$other_zone = array( $this->rule_row( $today, array( 'timezone' => 'Europe/Paris' ) ) );
		$two_today  = array( $this->rule_row( $today ), $this->rule_row( $today ) );
		$two_coming = array( $this->rule_row( $this->day( 5 ) ), $this->rule_row( $this->day( 9 ) ) );
		$cases      = array(
			'No rules'          => array( array(), true ),
			'Two times'         => array( $two_times, false ),
			'Another timezone'  => array( $other_zone, false ),
			'Two apply today'   => array( $two_today, false ),
			'Two still to come' => array( $two_coming, false ),
		);

		foreach ( $cases as $label => list( $rows, $showable ) ) {
			$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

			update_post_meta( $post_id, 'gatherpress_timezone', 'America/New_York' );
			add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

			foreach ( $rows as $row ) {
				add_post_meta( $post_id, Rules::META_KEY, $row );
			}

			remove_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );

			$this->assertSame( $showable, $this->schedule( $post_id )['showable'], $label );
		}
	}


	/**
	 * A save the field can't write is refused before anything is saved.
	 *
	 * @since TBD
	 *
	 * @covers ::validate
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Planner::valid_row
	 * @covers \GatherPress\Core\Event\Repeat\Planner::error
	 *
	 * @return void
	 */
	public function test_refused_before_saving(): void {
		$post_id  = $this->event();
		$response = $this->save(
			$post_id,
			array(
				'status'            => 'publish',
				'title'             => 'Not saved',
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'HOURLY' ) ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
		$this->assertSame( 'draft', get_post_status( $post_id ), 'Nothing was saved.' );
		$this->assertNotSame( 'Not saved', get_the_title( $post_id ) );

		$instance = Repeat_Field::get_instance();
		$post     = new stdClass();

		$post->ID = $post_id;

		$this->assertSame( $post, $instance->validate( $post, new WP_REST_Request() ), 'No field, no check.' );
	}

	/**
	 * Requests the field can't use are refused with a reason.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_date
	 * @covers \GatherPress\Core\Event\Repeat\Planner::first_date
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 *
	 * @return void
	 */
	public function test_refusals(): void {
		$instance = Repeat_Field::get_instance();
		$started  = $this->started_series();
		$plan     = static function ( int $post_id, mixed $value ) use ( $instance ): mixed {
			$request = new WP_REST_Request();

			$request->set_param( Repeat_Field::FIELD, $value );

			return Utility::invoke_hidden_method( new Repeat_Planner(), 'plan', array( $post_id, $request ) );
		};
		$code     = static function ( mixed $result ): string {
			return $result instanceof WP_Error ? $result->get_error_code() : 'none';
		};

		$this->assertSame( 'gatherpress_invalid_repeat', $code( $plan( $started, 'weekly' ) ), 'Not an object.' );
		$this->assertSame( 'gatherpress_invalid_repeat', $code( $plan( $started, array( 'pattern' => 'weekly' ) ) ) );
		$this->assertSame(
			'gatherpress_invalid_repeat',
			$code( $plan( 0, array( 'pattern' => array( 'frequency' => 'DAILY' ) ) ) ),
			'A pattern needs occurrences.'
		);
		$this->assertSame( 'none', $code( $plan( 0, array( 'pattern' => null ) ) ), 'Not repeating needs none.' );
		$this->assertSame(
			'gatherpress_invalid_repeat',
			$code(
				$plan(
					$started,
					array(
						'from'    => $this->day( 0 ),
						'pattern' => null,
					)
				)
			),
			'From today.'
		);
		$this->assertSame(
			'gatherpress_invalid_repeat',
			$code(
				$plan(
					$started,
					array(
						'from'    => 'soon',
						'pattern' => null,
					)
				)
			)
		);
		$this->assertSame(
			'gatherpress_invalid_repeat',
			$code(
				$plan(
					$started,
					array(
						'from'    => $this->day( 5 ),
						'pattern' => array(
							'frequency' => 'WEEKLY',
							'weekdays'  => array( $this->weekday( $this->day( 6 ) ) ),
							'ends_on'   => $this->day( 5 ),
						),
					)
				)
			),
			'A pattern ending on the change date, repeating the day after, has no occurrences.'
		);
		$this->assertSame(
			'The repeating schedule has no occurrences on or after the change date.',
			$plan(
				$started,
				array(
					'from'    => $this->day( 5 ),
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $this->weekday( $this->day( 6 ) ) ),
						'ends_on'   => $this->day( 5 ),
					),
				)
			)->get_error_message()
		);
		$this->assertSame(
			'gatherpress_invalid_repeat',
			$code( $plan( $started, array( 'pattern' => array( 'frequency' => 'HOURLY' ) ) ) ),
			'A change to an invalid pattern.'
		);
	}

	/**
	 * A password-protected event's schedule is hidden, and a missing post has none.
	 *
	 * @since TBD
	 *
	 * @covers ::get_value
	 *
	 * @return void
	 */
	public function test_get_value_edges(): void {
		$instance  = Repeat_Field::get_instance();
		$protected = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		wp_set_current_user( 0 );

		$request = new WP_REST_Request();

		$this->assertNull( $instance->get_value( array( 'id' => $protected ), Repeat_Field::FIELD, $request ) );
		$this->assertNull( $instance->get_value( array( 'id' => PHP_INT_MAX ), Repeat_Field::FIELD, $request ) );
	}

	/**
	 * A started one-off event gets its first pattern from an occurrence on, keeping its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 *
	 * @return void
	 */
	public function test_started_one_off_gets_a_pattern(): void {
		$post_id = $this->event( 'publish', -3 );

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( 'MO' ),
					),
				),
			)
		);

		$rules = $this->rules( $post_id );

		$this->assertCount( 2, $rules );
		$this->assertStringStartsWith(
			$this->day( -3 ) . ' open one occurrence',
			$rules[0],
			'The past occurrence is kept.'
		);

		$schedule = $this->schedule( $post_id );

		$this->assertTrue( $schedule['showable'], 'The kept occurrence is history, not a second rule.' );
		$this->assertSame( array( 'MO' ), $schedule['pattern']['weekdays'] );
	}

	/**
	 * The helpers' edge returns, invoked directly.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::grouped
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers \GatherPress\Core\Event\Repeat\Pattern::rrule
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 *
	 * @return void
	 */
	public function test_helper_edges(): void {
		$instance = Repeat_Field::get_instance();
		$dates    = array(
			'start'      => new DateTimeImmutable( $this->day( 5 ) . ' 19:00', new DateTimeZone( 'America/New_York' ) ),
			'timezone'   => 'America/New_York',
			'is_all_day' => false,
			'first'      => new DateTimeImmutable( $this->day( 5 ) . ' 19:00' ),
			'duration'   => 60,
		);

		$this->assertInstanceOf(
			WP_Error::class,
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'plan_replace',
				array( 0, array( 'pattern' => array( 'frequency' => 'X' ) ), $dates )
			)
		);
		$no_dates = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'request_dates',
			array( 0, new WP_REST_Request() )
		);

		$this->assertNull( $no_dates );
	}

	/**
	 * An event's length counts time by the clock, also on the night the clocks change.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 *
	 * @return void
	 */
	public function test_request_dates_across_a_clock_change(): void {
		foreach ( array(
			'2027-03-13' => '2027-03-14',
			'2027-11-06' => '2027-11-07',
		) as $saturday => $sunday ) {
			$request = new WP_REST_Request();

			$request->set_param(
				'meta',
				array(
					'gatherpress_datetime' => wp_json_encode(
						array(
							'dateTimeStart' => $saturday . ' 22:00:00',
							'dateTimeEnd'   => $sunday . ' 04:00:00',
							'timezone'      => 'America/New_York',
						)
					),
				)
			);

			$this->assertSame( 360, ( new Repeat_Planner() )->request_dates( 0, $request )['duration'], $saturday );
		}
	}

	/**
	 * Saving a schedule again keeps its length when the first end is in the hour the clocks skip.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 * @covers \GatherPress\Core\Event\Repeat\Timing::of_dates
	 *
	 * @return void
	 */
	public function test_saving_again_keeps_a_length_that_ends_in_the_skipped_hour(): void {
		$post_id = $this->event();
		$field   = array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'WEEKLY' ) ) );
		$dates   = static fn( string $end, string $timezone = 'America/New_York' ): array => array(
			'meta' => array(
				'gatherpress_datetime' => wp_json_encode(
					array(
						'dateTimeStart' => '2030-03-09 22:30:00',
						'dateTimeEnd'   => '2030-03-10 ' . $end,
						'timezone'      => $timezone,
					)
				),
			),
		);
		$length  = function ( array $body ) use ( $post_id ): int {
			$this->assertSame( 200, $this->save( $post_id, $body )->get_status() );

			return ( new Event( $post_id ) )->rules()->all()[0]->duration;
		};

		$this->assertSame( 240, $length( $field + $dates( '02:30:00' ) ) );
		$this->assertSame(
			'2030-03-10 03:30:00',
			( new Event( $post_id ) )->get_saved_datetime()['datetime_end'],
			'There is no 2:30 am that night.'
		);

		$this->assertSame( 240, $length( $field ), 'The schedule alone.' );
		$this->assertSame( 240, $length( $field + $dates( '03:30:00' ) ), 'With the dates as the editor has them.' );
		$this->assertSame( 240, $length( $dates( '03:30:00' ) ), 'The dates alone.' );

		// Edited dates give the length.
		$this->assertSame( 360, $length( $field + $dates( '04:30:00' ) ) );
		$this->assertSame( 240, $length( $field + $dates( '02:30:00' ) ) );
		$this->assertSame( 300, $length( $field + $dates( '03:30:00', 'Asia/Tokyo' ) ) );
	}

	/**
	 * A series that first starts in the hour the clocks skip keeps its time on later dates, also when saved again.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Timing::of_dates
	 * @covers \GatherPress\Core\Event\Repeat\Timing::time_of
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 * @covers \GatherPress\Core\Event\Repeat\Planner::row
	 *
	 * @return void
	 */
	public function test_first_start_in_the_skipped_hour_keeps_the_time(): void {
		$post_id = $this->event();
		$field   = array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'WEEKLY' ) ) );
		$dates   = static fn( string $start, string $end ): array => array(
			'meta' => array(
				'gatherpress_datetime' => wp_json_encode(
					array(
						'dateTimeStart' => '2030-03-10 ' . $start,
						'dateTimeEnd'   => '2030-03-10 ' . $end,
						'timezone'      => 'America/New_York',
					)
				),
			),
		);
		$starts  = function ( array $body ) use ( $post_id ): array {
			$this->assertSame( 200, $this->save( $post_id, $body )->get_status() );

			$rule = ( new Event( $post_id ) )->rules()->all()[0];

			return array_map(
				static fn( Occurrence $occurrence ): string =>
					$occurrence->start->format( 'm-d H:i' ) . ' to ' . $occurrence->end->format( 'H:i' ),
				$rule->starting(
					new DateTimeImmutable( '2030-03-10' ),
					new DateTimeImmutable( '2030-03-18' ),
					$post_id,
					'',
					5
				)
			);
		};
		$kept    = array( '03-10 03:30 to 05:30', '03-17 02:30 to 04:30' );

		$this->assertSame( $kept, $starts( $field + $dates( '02:30:00', '04:30:00' ) ) );
		$this->assertSame(
			'2030-03-10 03:30:00',
			( new Event( $post_id ) )->get_saved_datetime()['datetime_start'],
			'There is no 2:30 am that night.'
		);

		$this->assertSame( $kept, $starts( $field ), 'The schedule alone.' );
		$this->assertSame(
			$kept,
			$starts( $field + $dates( '03:30:00', '05:30:00' ) ),
			'With the dates as the editor has them.'
		);
		$this->assertSame( $kept, $starts( $dates( '03:30:00', '05:30:00' ) ), 'The dates alone.' );

		$this->assertSame(
			array( '03-10 03:30 to 06:00', '03-17 02:30 to 05:00' ),
			$starts( $field + $dates( '03:30:00', '06:00:00' ) ),
			'Another end changes only the length.'
		);

		// An edited start gives the time.
		$this->assertSame(
			array( '03-10 03:45 to 05:30', '03-17 03:45 to 05:30' ),
			$starts( $field + $dates( '03:45:00', '05:30:00' ) )
		);

		// Of a rule's times, it is the one that starts then.
		$rule = Rule::from_meta(
			array(
				'starts_on' => '2030-03-10',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=SU',
				'times'     => array( '02:30', '03:00' ),
				'timezone'  => 'America/New_York',
				'duration'  => 60,
			)
		);

		$time = static fn( string $shown ): string => Utility::invoke_hidden_method(
			new Timing( null ),
			'time_of',
			array( $rule, new DateTimeImmutable( '2030-03-10 ' . $shown, $rule->timezone ) )
		);

		$this->assertSame( '02:30', $time( '03:30' ) );
		$this->assertSame( '03:00', $time( '03:00' ) );
	}

	/**
	 * A first start in a skipped hour that ends at midnight keeps its date too, and its weekday when saved again.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Timing::of_dates
	 * @covers \GatherPress\Core\Event\Repeat\Timing::saved_first
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_first_start_moved_past_midnight_keeps_its_date(): void {
		$post_id = $this->event();
		$pattern = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( 'SA' ),
		);
		$field   = array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) );
		$dates   = static fn( string $start, string $end ): array => array(
			'meta' => array(
				'gatherpress_datetime' => wp_json_encode(
					array(
						'dateTimeStart' => $start,
						'dateTimeEnd'   => $end,
						'timezone'      => 'America/Nuuk',
					)
				),
			),
		);
		$check   = function ( array $body, string $message ) use ( $post_id ): void {
			$this->assertSame( 200, $this->save( $post_id, $body )->get_status(), $message );

			$event = new Event( $post_id );
			$rule  = $event->rules()->all()[0]->to_meta();

			$this->assertSame( '2030-03-30', $rule['starts_on'], $message );
			$this->assertSame( array( '23:30' ), $rule['times'], $message );
			$this->assertSame( 'FREQ=WEEKLY;BYDAY=SA', $rule['rrule'], $message );
			$this->assertSame( '2030-03-31 00:30:00', $event->get_saved_datetime()['datetime_start'], $message );
		};

		// Clocks in Nuuk go from 11:00 pm on Saturday, March 30, 2030, to midnight.
		$check( $field + $dates( '2030-03-30 23:30:00', '2030-03-30 23:59:00' ), 'As entered.' );
		$check( $field, 'The schedule alone.' );

		$shown = ( new Event( $post_id ) )->get_saved_datetime();

		$check( $field + $dates( $shown['datetime_start'], $shown['datetime_end'] ), 'With the dates as shown.' );

		// The event shows a Sunday that night, but Sundays the author picks aren't its first date's weekday.
		$pattern['weekdays'] = array( 'SU' );

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) ) );
		$this->assertSame( 'FREQ=WEEKLY;BYDAY=SU', ( new Event( $post_id ) )->rules()->all()[0]->rrule() );

		// Nor for an event that didn't repeat before.
		$once = $this->event();

		$this->save( $once, $dates( '2030-03-30 23:30:00', '2030-03-30 23:59:00' ) );
		$this->save( $once, array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) ) );
		$this->assertSame( 'FREQ=WEEKLY;BYDAY=SU', ( new Event( $once ) )->rules()->all()[0]->rrule() );

		// A timed rule from 11:00 pm shows midnight, where all day starts too, but all day is on the day given.
		$pattern['weekdays'] = array( 'SA' );
		$field               = array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) );

		$this->save( $once, $field + $dates( '2030-03-30 23:00:00', '2030-03-30 23:30:00' ) );

		$all_day = $dates( '2030-03-31 00:00:00', '2030-03-31 23:59:59' );

		$all_day['meta']['gatherpress_is_all_day'] = true;

		$this->save( $once, $field + $all_day );

		$rule = ( new Event( $once ) )->rules()->all()[0]->to_meta();

		$this->assertTrue( $rule['is_all_day'] );
		$this->assertSame( '2030-03-31', $rule['starts_on'] );

		// A started series that changes to yearly keeps the date entered as its anniversary.
		$started = $this->event( 'publish' );

		$this->save( $started, $field + $dates( '2025-03-29 23:30:00', '2025-03-29 23:59:00' ) );
		$this->save( $started, array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'YEARLY' ) ) ) );

		$rules = ( new Event( $started ) )->rules()->all();

		$this->assertCount( 2, $rules );
		$this->assertSame( '03-29', $rules[1]->starts_on->format( 'm-d' ) );

		// An event without dates has no first one.
		$undated = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertNull( ( new Timing( new Event( $undated ) ) )->saved_first() );
		$this->assertNull( ( new Timing( null ) )->saved_first() );
	}

	/**
	 * A started series with an end date can extend or clear it, and keeps its every-other-week cycle.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 *
	 * @return void
	 */
	public function test_extending_and_clearing_the_end(): void {
		$post_id = $this->started_series( 14 );
		$weekday = $this->weekday( $this->day( -14 ) );
		$pattern = array(
			'frequency' => 'WEEKLY',
			'interval'  => 2,
			'weekdays'  => array( $weekday ),
			'times'     => array( '19:00' ),
			'duration'  => 90,
		);

		// Make the series every other week, ending in a month, as a draft, then publish it.
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row(
					$this->day( -14 ),
					array(
						'rrule'   => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=' . $weekday,
						'ends_on' => $this->day( 30 ),
					)
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$extended = array( 'pattern' => $pattern + array( 'ends_on' => $this->day( 60 ) ) );

		$this->save( $post_id, array( Repeat_Field::FIELD => $extended ) );

		$rules = ( new Event( $post_id ) )->rules()->all();
		$last  = end( $rules );
		$gap   = (int) ( new DateTimeImmutable( $this->day( -14 ) ) )->diff( $last->starts_on )->days;

		$this->assertSame( $this->day( 60 ), $last->ends_on->format( 'Y-m-d' ), 'The end is extended.' );
		$this->assertSame( 0, $gap % 14, 'The cycle stays every other week from the first occurrence.' );

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $pattern ) ) );

		$rules = ( new Event( $post_id ) )->rules()->all();

		$this->assertNull( end( $rules )->ends_on, 'The end is cleared.' );
	}

	/**
	 * A first publish with a past start, in one request, replaces the rules from the occurrence entered.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::is_under_way
	 * @covers ::validate
	 * @covers ::update_value
	 *
	 * @return void
	 */
	public function test_first_publish_keeps_the_entered_date(): void {
		$post_id = $this->event( 'draft', 30 );
		$date    = $this->day( -7 );

		$this->save(
			$post_id,
			array(
				'status'            => 'publish',
				'meta'              => array( 'gatherpress_datetime' => $this->datetime_json( $date ) ),
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $this->weekday( $date ) ),
					),
				),
			)
		);

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertStringStartsWith(
			"{$date} open",
			$this->rules( $post_id )[0],
			'It starts on the occurrence entered.'
		);
		$this->assertCount( 1, $this->rules( $post_id ) );
	}

	/**
	 * A yearly change keeps the series' anniversary, and a weekly or monthly change must name its days.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::first_date
	 * @covers \GatherPress\Core\Event\Repeat\Pattern::names_its_days
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 *
	 * @return void
	 */
	public function test_change_days(): void {
		$yearly = array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'YEARLY' ) ) );

		foreach ( array( '2020-06-15', '2024-02-29' ) as $start ) {
			$post_id = $this->event();

			( new Event( $post_id ) )->rules()->replace( array( $this->rule_row( $start ) ) );
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
			$this->save( $post_id, $yearly );

			$rules = ( new Event( $post_id ) )->rules()->all();

			$this->assertSame(
				$this->next_anniversary( $start ),
				end( $rules )->starts_on->format( 'Y-m-d' ),
				$start . ' keeps its anniversary.'
			);
		}

		$post_id = $this->started_series( 14 );

		foreach ( array( 'WEEKLY', 'MONTHLY' ) as $frequency ) {
			$no_days  = array( 'pattern' => array( 'frequency' => $frequency ) );
			$response = $this->save( $post_id, array( Repeat_Field::FIELD => $no_days ) );

			$this->assertSame( 400, $response->get_status(), $frequency . ' without its days.' );
		}
	}

	/**
	 * An event with only its saved dates, as an import leaves it, can be made to repeat.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 * @covers \GatherPress\Core\Event\Repeat\Planner::datetime_payload
	 *
	 * @return void
	 */
	public function test_event_without_the_editor_json(): void {
		$post_id = $this->event();

		delete_post_meta( $post_id, 'gatherpress_datetime' );
		$daily    = array( 'pattern' => array( 'frequency' => 'DAILY' ) );
		$response = $this->save( $post_id, array( Repeat_Field::FIELD => $daily ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringStartsWith( $this->day( 7 ) . ' open FREQ=DAILY 19:00', $this->rules( $post_id )[0] );
	}

	/**
	 * A pattern key with a bad type or range is refused by the schema, and a read's pattern saves back.
	 *
	 * @since TBD
	 *
	 * @covers ::schema
	 * @covers ::pattern_schema
	 *
	 * @return void
	 */
	public function test_pattern_schema(): void {
		$post_id = $this->started_series( 14 );
		$weekly  = array( 'frequency' => 'WEEKLY' );
		$bad     = array(
			'negative interval'   => array( 'interval' => -3 ),
			'zero interval'       => array( 'interval' => 0 ),
			'fractional interval' => array( 'interval' => '2.9' ),
			'text month day'      => array( 'month_day' => '15th' ),
			'array frequency'     => array( 'frequency' => array( 'WEEKLY' ) ),
			'nested ordinal'      => array( 'ordinal_weekday' => array( 1, array( 'TH' ) ) ),
			'bad time'            => array( 'times' => array( '25:00' ) ),
			'negative duration'   => array( 'duration' => -1 ),
			'bad end'             => array( 'ends_on' => 'soon' ),
		);

		foreach ( $bad as $case => $keys ) {
			$response = $this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $keys + $weekly ) ) );

			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] ?? null, $case );
		}

		// WordPress reads a string as a one-item list, so a weekday sent as text is used.
		$thursday = array( 'weekdays' => 'TH' ) + $weekly;

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $thursday ) ) );

		$weekdays = $this->schedule( $post_id )['pattern']['weekdays'] ?? null;

		$this->assertSame( array( 'TH' ), $weekdays, 'A weekday as text.' );

		$request = new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) );

		$request->set_param( 'context', 'edit' );

		$read     = rest_do_request( $request )->get_data()[ Repeat_Field::FIELD ];
		$response = $this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $read['pattern'] ) ) );

		$this->assertSame( 200, $response->get_status(), 'The pattern as read saves back.' );

		$single   = $this->event();
		$response = $this->save(
			$single,
			array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => null ) ) )
		);

		$this->assertNotSame( 'rest_invalid_param', $response->get_data()['code'] ?? null, 'A null frequency passes.' );

		// A site that raises the limit on times of day can save more than the default 24.
		$times = array();

		for ( $minutes = 0; $minutes <= 720; $minutes += 30 ) {
			$times[] = sprintf( '%02d:%02d', intdiv( $minutes, 60 ), $minutes % 60 );
		}

		$more = static fn(): int => 30;

		add_filter( 'gatherpress_event_rule_max_times', $more );

		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'times'     => $times,
					),
				),
			)
		);

		remove_filter( 'gatherpress_event_rule_max_times', $more );

		$this->assertCount( 25, $times );
		$this->assertSame( 200, $response->get_status(), 'More times than the default, under a raised limit.' );
	}

	/**
	 * An invalid timezone in the request is refused, not an error page.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 *
	 * @return void
	 */
	public function test_invalid_timezone(): void {
		$post_id  = $this->event();
		$json     = wp_json_encode(
			array(
				'dateTimeStart' => $this->day( 7 ) . ' 19:00:00',
				'dateTimeEnd'   => $this->day( 7 ) . ' 20:00:00',
				'timezone'      => 'Mars/Olympus_Mons',
			)
		);
		$response = $this->save(
			$post_id,
			array(
				'meta'              => array( 'gatherpress_datetime' => $json ),
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
	}

	/**
	 * An impossible date, in the request or already saved, is refused, not an error page.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::request_dates
	 *
	 * @return void
	 */
	public function test_overflowing_date(): void {
		$post_id = $this->event();
		$repeat  = array( 'pattern' => array( 'frequency' => 'DAILY' ) );
		$message = 'The event needs a valid date and timezone before it can repeat.';
		$json    = $this->datetime_json( '2026-13-45', '10:00:00' );
		$sent    = $this->save(
			$post_id,
			array(
				'meta'              => array( 'gatherpress_datetime' => $json ),
				Repeat_Field::FIELD => $repeat,
			)
		);

		// Saved by a request without the field, which the planner never sees.
		update_post_meta( $post_id, 'gatherpress_datetime', $this->datetime_json( '2027-02-31' ) );

		$saved = $this->save( $post_id, array( Repeat_Field::FIELD => $repeat ) );

		foreach ( array( $sent, $saved ) as $response ) {
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] );
			$this->assertSame( $message, $response->get_data()['message'] );
		}
	}

	/**
	 * A scheduled change is kept through an edit to the current pattern, unless the request drops it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::with_scheduled
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 *
	 * @return void
	 */
	public function test_scheduled_change_is_kept(): void {
		$post_id = $this->started_series( 14 );
		$later   = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( 22 ) ) ),
			'times'     => array( '20:00' ),
		);

		// Schedule a change for 20 days out, whose first occurrence is two days later, so one current occurrence is
		// removed.
		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 20 ),
					'pattern' => $later,
				),
			)
		);

		$scheduled = $this->schedule( $post_id )['scheduled'];

		$this->assertNotNull( $scheduled );

		// Change the current pattern's time from tomorrow, saying nothing about the scheduled change.
		$current = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
			'times'     => array( '18:00' ),
		);

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $current ) ) );

		$after = $this->schedule( $post_id );

		$this->assertSame( array( '18:00' ), $after['pattern']['times'] ?? null, 'Changed from tomorrow.' );
		$this->assertSame( $scheduled['starts_on'], $after['scheduled']['starts_on'] ?? null, 'Kept.' );
		$ends = array_map(
			static fn( Rule $rule ): ?string => $rule->ends_on?->format( 'Y-m-d' ),
			( new Event( $post_id ) )->rules()->all()
		);

		$this->assertContains( $this->day( 19 ), $ends, 'The removed occurrence stays removed.' );
		$this->assertNull( $after['pattern']['ends_on'], 'The read gives the series end.' );

		// Send back what was read, with a new time.
		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern'   => array( 'times' => array( '17:00' ) ) + $current,
					'scheduled' => $after['scheduled'],
				),
			)
		);

		$this->assertSame(
			$scheduled['starts_on'],
			$this->schedule( $post_id )['scheduled']['starts_on'] ?? null,
			'Sending the scheduled change back keeps it.'
		);

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern'   => $current + array( 'duration' => 60 ),
					'scheduled' => null,
				),
			)
		);

		$this->assertNull( $this->schedule( $post_id )['scheduled'], 'Null drops it.' );
	}

	/**
	 * Saving a started series' pattern back, with a scheduled change pending, writes nothing.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 *
	 * @return void
	 */
	public function test_same_pattern_with_a_scheduled_change(): void {
		$post_id = $this->started_series( 14 );
		$current = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
			'times'     => array( '19:00' ),
			'duration'  => 90,
		);

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 20 ),
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $this->weekday( $this->day( 22 ) ) ),
					),
				),
			)
		);

		$before   = $this->rules( $post_id );
		$response = $this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => $current ) ) );

		$this->assertSame( 200, $response->get_status(), 'The unchanged save succeeds.' );
		$this->assertSame( $before, $this->rules( $post_id ), 'No rule is ended or added.' );
	}

	/**
	 * Creating an event through REST with the field saves its rules.
	 *
	 * @since TBD
	 *
	 * @covers ::validate
	 * @covers ::update_value
	 *
	 * @return void
	 */
	public function test_create_with_the_field(): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . get_post_type_object( Event::POST_TYPE )->rest_base );

		$request->set_body_params(
			array(
				'title'             => 'Created',
				'status'            => 'draft',
				'meta'              => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 3 ) ) ),
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ),
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
		$created = $this->rules( $response->get_data()['id'] );

		$this->assertStringStartsWith( $this->day( 3 ) . ' open FREQ=DAILY', $created[0] );
	}

	/**
	 * A change starting no earlier than the scheduled one only keeps the scheduled one,
	 * and the new rule ends with the current one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::with_scheduled
	 *
	 * @return void
	 */
	public function test_with_scheduled_edges(): void {
		$instance  = Repeat_Field::get_instance();
		$scheduled = Rule::from_meta( $this->rule_row( $this->day( 10 ), array( 'change_id' => 'kept' ) ) );
		$row       = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'without_change_id',
			array( $scheduled->to_meta() )
		);
		$later     = array_merge( $row, array( 'starts_on' => $this->day( 12 ) ) );
		$utc       = new \DateTimeZone( 'UTC' );
		$before    = new \DateTimeImmutable( $this->day( 8 ), $utc );
		$after     = new \DateTimeImmutable( $this->day( 12 ), $utc );
		$current   = Rule::from_meta( $this->rule_row( $this->day( -14 ), array( 'ends_on' => $this->day( 6 ) ) ) );
		$earlier   = array_merge( $row, array( 'starts_on' => $this->day( 2 ) ) );
		$tomorrow  = new \DateTimeImmutable( $this->day( 1 ), $utc );

		$this->assertSame(
			array( $row ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'with_scheduled',
				array( $later, $current, $scheduled, $before )
			),
			'Changing from before the scheduled rule, whose start comes first, leaves only it.'
		);
		$this->assertSame(
			array( $later ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'with_scheduled',
				array( $later, null, $scheduled, $after )
			),
			'Changing from after the scheduled rule starts supersedes it.'
		);
		$this->assertSame(
			array( $later ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'with_scheduled',
				array( $later, null, null, $after )
			),
			'Without a scheduled rule, the new one alone.'
		);
		$this->assertSame(
			array( array_merge( $earlier, array( 'ends_on' => $this->day( 6 ) ) ), $row ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'with_scheduled',
				array( $earlier, $current, $scheduled, $tomorrow )
			),
			'The new rule ends with the current one, before the scheduled change\'s occurrence.'
		);
	}

	/**
	 * A draft's rule takes its time and length from the event's occurrences, not from the pattern.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_draft_ignores_pattern_times(): void {
		$post_id = $this->event();

		$this->save(
			$post_id,
			array(
				'meta'              => array(
					'gatherpress_datetime' => $this->datetime_json( $this->day( 7 ), '18:00:00', '18:45:00' ),
				),
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'times'     => array( '09:00' ),
						'duration'  => 120,
					),
				),
			)
		);

		$rule = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( array( '18:00' ), $rule->times );
		$this->assertSame( 45, $rule->duration );
	}

	/**
	 * An autosave carrying the field isn't planned, so a bad value can't stop the preview.
	 *
	 * @since TBD
	 *
	 * @covers ::validate
	 *
	 * @return void
	 */
	public function test_autosave_is_not_planned(): void {
		$post_id = $this->started_series( 14 );
		$post    = new stdClass();
		$request = new WP_REST_Request( 'POST', rest_get_route_for_post( $post_id ) . '/autosaves' );

		$post->ID = $post_id;

		// Valid for the schema, but the planner would refuse it: a weekly change must name its days.
		$request->set_param( Repeat_Field::FIELD, array( 'pattern' => array( 'frequency' => 'WEEKLY' ) ) );

		$before = $this->rules( $post_id );

		// Called directly: the autosave route defines DOING_AUTOSAVE for the rest of the test run.
		$this->assertSame( $post, Repeat_Field::get_instance()->validate( $post, $request ) );

		$plans = Utility::get_hidden_property( Repeat_Field::get_instance(), 'plans' );

		$this->assertFalse( isset( $plans[ $request ] ), 'Nothing is planned for the save.' );
		$this->assertSame( $before, $this->rules( $post_id ), 'The schedule stays.' );
	}

	/**
	 * A value without a pattern is refused, so it can't stop repeating by accident.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 *
	 * @return void
	 */
	public function test_value_needs_its_pattern(): void {
		$post_id = $this->started_series( 14 );
		$before  = $this->rules( $post_id );

		$response = $this->save( $post_id, array( Repeat_Field::FIELD => array( 'from' => $this->day( 3 ) ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $before, $this->rules( $post_id ) );
	}

	/**
	 * Of ended rules saved newest first, the latest to start is shown.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::grouped
	 *
	 * @return void
	 */
	public function test_latest_ended_rule_is_shown(): void {
		$post_id = $this->event();

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( '2020-04-06', array( 'ends_on' => '2020-06-29' ) ),
				$this->rule_row( '2020-01-06', array( 'ends_on' => '2020-03-30' ) ),
			)
		);

		$schedule = $this->schedule( $post_id );

		$this->assertTrue( $schedule['ended'] );
		$this->assertSame( '2020-04-06', $schedule['pattern']['starts_on'] );
	}

	/**
	 * The schedule's last end comes from the rules' real last occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::describe_schedule
	 * @covers ::last_end
	 *
	 * @return void
	 */
	public function test_last_end(): void {
		$cases = array(
			// A Monday-only rule ending on a Sunday ends with the Monday before.
			'end date off the pattern'      => array(
				array(
					$this->rule_row(
						'2026-11-02',
						array(
							'rrule'    => 'FREQ=WEEKLY;BYDAY=MO',
							'duration' => 60,
							'ends_on'  => '2026-12-13',
						)
					),
				),
				'2026-12-08T01:00:00+00:00',
			),
			// A whole calendar day, not 1,440 minutes, across the clocks going back.
			'all day across a clock change' => array(
				array(
					$this->rule_row(
						'2026-10-25',
						array(
							'rrule'      => 'FREQ=DAILY',
							'is_all_day' => true,
							'times'      => array(),
							'duration'   => 1440,
							'ends_on'    => '2026-11-01',
						)
					),
				),
				'2026-11-02T04:59:59+00:00',
			),
			// The scheduled change's own time and length end the series.
			'scheduled change'              => array(
				array(
					$this->rule_row(
						'2026-11-02',
						array(
							'times'    => array( '09:00' ),
							'duration' => 60,
							'ends_on'  => '2026-12-20',
						)
					),
					$this->rule_row(
						'2026-12-21',
						array(
							'duration' => 120,
							'ends_on'  => '2026-12-28',
						)
					),
				),
				'2026-12-29T02:00:00+00:00',
			),
			// An earlier rule that runs longer ends the series.
			'earlier rule ends latest'      => array(
				array(
					$this->rule_row( '2026-11-02', array( 'ends_on' => '2027-01-25' ) ),
					$this->rule_row(
						'2026-11-04',
						array(
							'rrule'   => 'FREQ=WEEKLY;BYDAY=WE',
							'ends_on' => '2026-12-02',
						)
					),
				),
				'2027-01-26T01:30:00+00:00',
			),
			'open ended'                    => array(
				array(
					$this->rule_row( '2026-11-02', array( 'ends_on' => '2026-12-20' ) ),
					$this->rule_row( '2026-12-21' ),
				),
				null,
			),
		);

		foreach ( $cases as $label => list( $rows, $expected ) ) {
			$post_id = $this->event();

			( new Event( $post_id ) )->rules()->replace( $rows );

			$this->assertSame( $expected, $this->schedule( $post_id )['last_end'], $label );
		}

		$this->assertNull( $this->schedule( $this->event() )['last_end'], 'An event without rules has no last end.' );
	}

	/**
	 * A change refused for any rule's timezone, or a saved date that can't become a rule, fails before saving.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::writable
	 *
	 * @return void
	 */
	public function test_change_refused_before_saving(): void {
		$instance = Repeat_Field::get_instance();
		$post_id  = $this->event();
		$far_west = 'Pacific/Pago_Pago';
		$far_east = new DateTimeZone( 'Pacific/Kiritimati' );
		$today    = ( new DateTimeImmutable( 'now', $far_east ) )->format( 'Y-m-d' );
		$plan     = static fn( string $from ): array => array(
			'action' => 'stop',
			'from'   => $from,
		);

		// A series in Pago Pago, which is always a day or more behind Kiritimati.
		( new Event( $post_id ) )->rules()->replace(
			array( $this->rule_row( $this->day( -14 ), array( 'timezone' => $far_west ) ) )
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$changed = ( new Event( $post_id ) )->rules()->change_from(
			$this->day( 3 ),
			array( $this->rule_row( $this->day( 3 ), array( 'timezone' => 'Pacific/Kiritimati' ) ) )
		);
		$zones   = array_map(
			static fn( $rule ): string => $rule->timezone->getName(),
			( new Event( $post_id ) )->rules()->all()
		);

		$this->assertTrue( $changed );
		$this->assertContains( 'Pacific/Kiritimati', $zones, 'The rule in Kiritimati is saved.' );
		$this->assertGreaterThan(
			( new DateTimeImmutable( 'now', new DateTimeZone( $far_west ) ) )->format( 'Y-m-d' ),
			$today,
			"Kiritimati's today is after the event's, so only its rule can refuse it."
		);
		$this->assertInstanceOf(
			WP_Error::class,
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'writable',
				array( new Event( $post_id ), $plan( $today ) )
			),
			"Today, as Kiritimati has it, hasn't fully passed there."
		);

		$later = ( new DateTimeImmutable( 'now', $far_east ) )->modify( '+2 days' )->format( 'Y-m-d' );

		$this->assertSame(
			$plan( $later ) + array( 'seed' => array() ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'writable',
				array( new Event( $post_id ), $plan( $later ) )
			)
		);

		// A started one-off whose saved start has seconds can't become a rule.
		$one_off = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Before',
			)
		);

		( new Event( $one_off ) )->save_datetimes(
			array(
				'datetime_start' => $this->day( -3 ) . ' 19:00:30',
				'datetime_end'   => $this->day( -3 ) . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		$response = $this->save(
			$one_off,
			array(
				'title'             => 'After',
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Before', get_the_title( $one_off ), 'Nothing was saved.' );
	}

	/**
	 * Removing a scheduled change works without changing the current pattern, and a change from after it supersedes it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_pattern_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_or_less
	 * @covers \GatherPress\Core\Event\Repeat\Planner::with_scheduled
	 *
	 * @return void
	 */
	public function test_scheduled_change_removed_or_superseded(): void {
		$post_id = $this->started_series( 14 );
		$weekly  = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
		);
		$daily   = array(
			'frequency' => 'DAILY',
			'times'     => array( '18:00' ),
		);

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 10 ),
					'pattern' => $daily,
				),
			)
		);

		$current = $this->schedule( $post_id )['pattern'];

		$this->assertNotNull( $this->schedule( $post_id )['scheduled'] );

		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern'   => $weekly + array( 'ends_on' => $current['ends_on'] ),
					'scheduled' => null,
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $this->schedule( $post_id )['scheduled'], 'The scheduled change is gone.' );
		$after = $this->schedule( $post_id )['pattern'];

		unset( $current['starts_on'], $after['starts_on'] );

		// The end only marked where the scheduled change began, so the series gets back its own: none.
		$current['ends_on'] = null;

		$this->assertSame( $current, $after, 'The current pattern, times and length stay, and the series goes on.' );

		// A daily change from day 10, then another from day 12, after the first has started.
		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 10 ),
					'pattern' => $daily,
				),
			)
		);

		$this->assertContains(
			$this->day( 10 ) . ' open FREQ=DAILY 18:00',
			$this->rules( $post_id ),
			'The change from day 10 is saved first.'
		);

		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 12 ),
					'pattern' => array( 'times' => array( '17:00' ) ) + $daily,
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $this->day( 12 ) . ' open FREQ=DAILY 17:00', $this->rules( $post_id ) );
		$this->assertContains(
			$this->day( 10 ) . ' ' . $this->day( 11 ) . ' FREQ=DAILY 18:00',
			$this->rules( $post_id ),
			'Days 10 and 11 keep 18:00.'
		);
	}

	/**
	 * Only bringing the end earlier stops the rule, even before its next occurrence, and an end that has passed is
	 * refused.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::shortened
	 *
	 * @return void
	 */
	public function test_end_only_shortening(): void {
		$post_id     = $this->event();
		$fortnightly = array(
			'frequency' => 'WEEKLY',
			'interval'  => 2,
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
		);

		( new Event( $post_id ) )->rules()->replace(
			array( $this->rule_row( $this->day( -14 ), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) ) )
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$ending = static fn( string $ends_on ): array => array(
			Repeat_Field::FIELD => array( 'pattern' => $fortnightly + array( 'ends_on' => $ends_on ) ),
		);
		$past   = $this->save( $post_id, $ending( $this->day( -1 ) ) );

		$this->assertSame( 400, $past->get_status(), 'An end that has passed.' );

		// An end after the latest year a rule can have is refused, where it used to be dropped without a word.
		$before = $this->rules( $post_id );
		$late   = $this->save( $post_id, $ending( '9500-01-01' ) );

		$this->assertSame( 400, $late->get_status(), 'An end after the latest year.' );
		$this->assertSame(
			'A repeating event\'s dates can\'t be after the year 9000. Choose an earlier date.',
			$late->get_data()['message']
		);
		$this->assertSame( $before, $this->rules( $post_id ), 'The rule is unchanged.' );

		// The last day a rule can have is kept as its end, though the rule has no date after it.
		$last = $this->save( $post_id, $ending( '9000-12-31' ) );

		$this->assertSame( 200, $last->get_status() );
		$this->assertStringContainsString( ' 9000-12-31 ', implode( "\n", $this->rules( $post_id ) ) );

		$response = $this->save( $post_id, $ending( $this->day( 1 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( ' ' . $this->day( 1 ) . ' ', implode( "\n", $this->rules( $post_id ) ) );
	}

	/**
	 * A save that changes no rules keeps the saved dates on the series' start, and the rules decide it started.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Rules::is_under_way
	 * @covers \GatherPress\Core\Event\Repeat\Rules::has_past_rules
	 * @covers \GatherPress\Core\Event\Repeat\Rules::keep_saved_dates
	 *
	 * @return void
	 */
	public function test_no_change_keeps_saved_dates(): void {
		$post_id = $this->started_series( 14 );
		$weekly  = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
		);

		$this->save(
			$post_id,
			array(
				'meta'              => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 30 ) ) ),
				Repeat_Field::FIELD => array( 'pattern' => $weekly ),
			)
		);

		$saved = ( new Event( $post_id ) )->get_saved_datetime();

		$this->assertSame( $this->day( -14 ) . ' 19:00:00', $saved['datetime_start'] );

		// Saved dates moved ahead some other way still leave a series with past occurrences.
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $this->day( 30 ) . ' 19:00:00',
				'datetime_end'   => $this->day( 30 ) . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertTrue( ( new Event( $post_id ) )->rules()->is_under_way() );
	}

	/**
	 * Publishing a draft whose saved start has passed saves its schedule with it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Rules::replace
	 *
	 * @return void
	 */
	public function test_first_publish_with_a_past_start(): void {
		$post_id  = $this->event( 'draft', -3 );
		$response = $this->save(
			$post_id,
			array(
				'status'            => 'publish',
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $this->day( -3 ) . ' open FREQ=DAILY 19:00' ), $this->rules( $post_id ) );
	}

	/**
	 * The shortening check and the rule history, called directly for each path.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::shortened
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_pattern_change
	 * @covers \GatherPress\Core\Event\Repeat\Rules::has_past_rules
	 *
	 * @return void
	 */
	public function test_shortening_and_history_helpers(): void {
		$instance = Repeat_Field::get_instance();
		$post_id  = $this->started_series( 14 );
		$event    = new Event( $post_id );
		$current  = $event->rules()->all()[0];
		$from     = new DateTimeImmutable( $this->day( 1 ), new DateTimeZone( 'UTC' ) );
		$request  = new WP_REST_Request();
		$dates    = Utility::invoke_hidden_method( new Repeat_Planner(), 'request_dates', array( $post_id, $request ) );
		$weekly   = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
		);

		$this->assertNull(
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'shortened',
				array( $current, $weekly, $dates, $from )
			),
			'No end, no shortening.'
		);
		$this->assertSame(
			array(
				'action' => 'stop',
				'from'   => $this->day( 4 ),
			),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'plan_pattern_change',
				array( $event, array( 'pattern' => $weekly + array( 'ends_on' => $this->day( 3 ) ) ), $dates, $from )
			)
		);
		$this->assertTrue( Utility::invoke_hidden_method( $event->rules(), 'has_past_rules' ) );

		$draft = $this->event( 'draft', 30 );

		( new Event( $draft ) )->rules()->replace( array( $this->rule_row( $this->day( 30 ) ) ) );

		$started = Utility::invoke_hidden_method( ( new Event( $draft ) )->rules(), 'has_past_rules' );

		$this->assertFalse( $started, 'A draft whose rules start ahead.' );
	}

	/**
	 * Bringing the end earlier with a scheduled change pending keeps it or drops it as asked.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_pattern_change
	 * @covers \GatherPress\Core\Event\Repeat\Planner::shortened
	 *
	 * @return void
	 */
	public function test_shortening_with_a_scheduled_change(): void {
		$fortnightly = array(
			'frequency' => 'WEEKLY',
			'interval'  => 2,
			'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
		);
		$daily       = array(
			'frequency' => 'DAILY',
			'times'     => array( '18:00' ),
		);

		foreach ( array( 'kept', 'cleared' ) as $case ) {
			$post_id = $this->event();

			( new Event( $post_id ) )->rules()->replace(
				array( $this->rule_row( $this->day( -14 ), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) ) )
			);
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
			$setup = $this->save(
				$post_id,
				array(
					Repeat_Field::FIELD => array(
						'from'    => $this->day( 20 ),
						'pattern' => $daily,
					),
				)
			);

			$this->assertSame( 200, $setup->get_status(), $case . ': setup.' );
			$this->assertNotNull( $this->schedule( $post_id )['scheduled'], $case . ': a change is scheduled.' );

			$value = array( 'pattern' => $fortnightly + array( 'ends_on' => $this->day( 1 ) ) );

			if ( 'cleared' === $case ) {
				$value['scheduled'] = null;
			}

			$response = $this->save( $post_id, array( Repeat_Field::FIELD => $value ) );
			$rules    = implode( "\n", $this->rules( $post_id ) );

			$this->assertSame( 200, $response->get_status(), $case );
			$ends = ' ' . $this->day( 1 ) . ' ';
			$kept = str_contains( $rules, 'FREQ=DAILY 18:00' );

			$this->assertStringContainsString( $ends, $rules, $case . ': the current rule ends tomorrow.' );
			$this->assertSame( 'kept' === $case, $kept, $case . ': the scheduled change.' );
		}
	}

	/**
	 * Once a series' first occurrence starts, even earlier today, a REST save can't move its saved dates.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::has_started
	 * @covers \GatherPress\Core\Event\Repeat\Rules::first_occurrence
	 * @covers \GatherPress\Core\Event\Setup::set_datetimes
	 *
	 * @return void
	 */
	public function test_started_first_occurrence_keeps_its_occurrences(): void {
		$now     = new DateTimeImmutable( 'now', new DateTimeZone( 'America/New_York' ) );
		$started = $now->modify( '-1 minute' );
		$post_id = $this->event();
		$later   = $this->event();

		$row = $this->rule_row( $started->format( 'Y-m-d' ), array( 'times' => array( $started->format( 'H:i' ) ) ) );

		( new Event( $post_id ) )->rules()->replace( array( $row ) );
		( new Event( $later ) )->rules()->replace( array( $this->rule_row( $this->day( 1 ) ) ) );

		foreach ( array( $post_id, $later ) as $id ) {
			wp_update_post(
				array(
					'ID'          => $id,
					'post_status' => 'publish',
				)
			);
		}

		$this->assertFalse( ( new Event( $later ) )->rules()->has_started(), 'Its first occurrence is tomorrow.' );
		$this->assertTrue( ( new Event( $post_id ) )->rules()->has_started() );

		$before   = ( new Event( $post_id ) )->get_saved_datetime();
		$response = $this->save(
			$post_id,
			array( 'meta' => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 30 ) ) ) )
		);
		$after    = ( new Event( $post_id ) )->get_saved_datetime();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before['datetime_start'], $after['datetime_start'], 'The start stays.' );
		$this->assertSame( $before['datetime_end'], $after['datetime_end'], 'The end stays.' );
	}

	/**
	 * An event that hasn't started keeps its scheduled change when its schedule is sent back, unless it's set to null.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers \GatherPress\Core\Event\Repeat\Planner::with_pending
	 *
	 * @return void
	 */
	public function test_unstarted_event_keeps_its_scheduled_change(): void {
		$post_id = $this->event( 'publish', 7 );

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 20 ) ) ),
				$this->rule_row( $this->day( 21 ), array( 'rrule' => 'FREQ=DAILY' ) ),
			)
		);

		$before = $this->rules( $post_id );
		$read   = $this->schedule( $post_id );

		$this->assertNotNull( $read['scheduled'] );

		$response = $this->save( $post_id, array( Repeat_Field::FIELD => $read ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->rules( $post_id ), 'Sent back as read, nothing changes.' );

		// A new first occurrence on the scheduled change's own occurrence leaves no room before it, so it isn't kept.
		$row = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'valid_row',
			array( $this->rule_row( $this->day( 21 ) ) )
		);

		$this->assertSame(
			array( $row ),
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'with_pending',
				array( $post_id, $row, array( 'pattern' => array() ) )
			)
		);

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'scheduled' => null ) + $read ) );

		$this->assertCount( 1, $this->rules( $post_id ), 'Set to null, the scheduled change goes.' );
	}

	/**
	 * Replacing a published event's rules is checked again when they're written; a draft this save publishes isn't.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_replacement_on_a_published_event_is_checked_again(): void {
		$instance = Repeat_Field::get_instance();
		$dates    = array(
			'start'      => new DateTimeImmutable( $this->day( 7 ) . ' 19:00', new DateTimeZone( 'America/New_York' ) ),
			'timezone'   => 'America/New_York',
			'is_all_day' => false,
			'first'      => new DateTimeImmutable( $this->day( 7 ) . ' 19:00' ),
			'duration'   => 90,
		);
		$value    = array( 'pattern' => array( 'frequency' => 'DAILY' ) );

		$published = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'plan_replace',
			array( $this->event( 'publish', 7 ), $value, $dates )
		);
		$draft     = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'plan_replace',
			array( $this->event(), $value, $dates )
		);

		$this->assertFalse( $published['before_publish'] );
		$this->assertTrue( $draft['before_publish'] );
	}

	/**
	 * A plan built on rules another save has since changed is refused rather than undoing that save.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers ::apply
	 * @covers ::write_plan
	 * @covers \GatherPress\Core\Event\Repeat\Rules::locked
	 *
	 * @return void
	 */
	public function test_stale_plan_is_refused(): void {
		$post_id = $this->started_series( 14 );
		$result  = Utility::invoke_hidden_method(
			Repeat_Field::get_instance(),
			'apply',
			array(
				$post_id,
				array(
					'action' => 'stop',
					'from'   => $this->day( 5 ),
					'rules'  => array(),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gatherpress_repeat_changed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertCount( 1, $this->rules( $post_id ), 'Nothing is written.' );

		// Another save writes just before this one gets the rules lock, after its plan was made.
		$plan        = array(
			'action' => 'stop',
			'from'   => $this->day( 5 ),
			'rules'  => Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'rows_of',
				array( ( new Event( $post_id ) )->rules()->all() )
			),
		);
		$interleaved = false;
		$other       = function ( string $query ) use ( &$interleaved, $post_id ): string {
			if ( ! $interleaved && str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
				$interleaved = true;

				( new Event( $post_id ) )->rules()->change_from(
					$this->day( 20 ),
					array( $this->rule_row( $this->day( 20 ), array( 'rrule' => 'FREQ=DAILY' ) ) )
				);
			}

			return $query;
		};

		add_filter( 'query', $other );
		$result = Utility::invoke_hidden_method( Repeat_Field::get_instance(), 'apply', array( $post_id, $plan ) );
		remove_filter( 'query', $other );

		$this->assertTrue( $interleaved );
		$this->assertSame( 'gatherpress_repeat_changed', $result->get_error_code(), 'Checked under the lock.' );
		$this->assertContains(
			$this->day( 20 ) . ' open FREQ=DAILY 19:00',
			$this->rules( $post_id ),
			"The other save's change stays."
		);

		// Another request's save, written to the database after this request has the rules in its meta cache.
		global $wpdb;

		$cached = $this->started_series( 14 );
		$plan   = array(
			'action' => 'stop',
			'from'   => $this->day( 5 ),
			'rules'  => Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'rows_of',
				array( ( new Event( $cached ) )->rules()->all() )
			),
		);

		get_post_meta( $cached, Rules::META_KEY, false );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Another request's write, which skips this request's cache.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $cached,
				'meta_key'   => Rules::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => maybe_serialize( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					$this->rule_row(
						$this->day( 20 ),
						array(
							'rrule'     => 'FREQ=DAILY',
							'change_id' => 'other',
						)
					)
				),
			)
		);

		$result = Utility::invoke_hidden_method( Repeat_Field::get_instance(), 'apply', array( $cached, $plan ) );

		$this->assertSame( 'gatherpress_repeat_changed', $result->get_error_code(), 'Read past the meta cache.' );

		// Called directly too, since the lock runs it from a closure that coverage doesn't trace.
		$direct = Utility::invoke_hidden_method(
			Repeat_Field::get_instance(),
			'write_plan',
			array( ( new Event( $cached ) )->rules(), $plan )
		);

		$this->assertSame( 'gatherpress_repeat_changed', $direct->get_error_code() );
	}

	/**
	 * Each action of a plan is written, called directly since the rules lock runs it from a closure.
	 *
	 * @since TBD
	 *
	 * @covers ::write_plan
	 *
	 * @return void
	 */
	public function test_write_plan_actions(): void {
		$instance = Repeat_Field::get_instance();
		$started  = $this->started_series( 14 );
		$rules    = ( new Event( $started ) )->rules();

		$this->assertTrue(
			Utility::invoke_hidden_method(
				$instance,
				'write_plan',
				array(
					$rules,
					array(
						'action' => 'change',
						'from'   => $this->day( 10 ),
						'rows'   => array( $this->rule_row( $this->day( 10 ), array( 'rrule' => 'FREQ=DAILY' ) ) ),
					),
				)
			)
		);
		$this->assertContains( $this->day( 10 ) . ' open FREQ=DAILY 19:00', $this->rules( $started ) );
		$this->assertTrue(
			Utility::invoke_hidden_method(
				$instance,
				'write_plan',
				array(
					( new Event( $started ) )->rules(),
					array(
						'action' => 'stop',
						'from'   => $this->day( 5 ),
					),
				)
			)
		);
		$this->assertCount( 1, $this->rules( $started ), 'Stopped before the change, only the history is left.' );

		$draft = $this->event();

		$this->assertTrue(
			Utility::invoke_hidden_method(
				$instance,
				'write_plan',
				array(
					( new Event( $draft ) )->rules(),
					array(
						'action' => 'replace',
						'rows'   => array( $this->rule_row( $this->day( 7 ) ) ),
					),
				)
			)
		);
		$this->assertCount( 1, $this->rules( $draft ) );
	}

	/**
	 * A plan that writes nothing needs no write checks, and rows the writer would refuse are refused before saving.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::writable
	 * @covers \GatherPress\Core\Event\Repeat\Rules::refusal_for
	 *
	 * @return void
	 */
	public function test_writable_edges(): void {
		$post_id = $this->started_series( 14 );
		$none    = array( 'action' => 'none' );

		$this->assertSame(
			$none,
			Utility::invoke_hidden_method(
				new Repeat_Planner(),
				'writable',
				array( new Event( $post_id ), $none )
			)
		);
		$this->assertInstanceOf(
			WP_Error::class,
			( new Event( $post_id ) )->rules()->refusal_for(
				array( array( 'rrule' => 'NOT A RULE' ) ),
				$this->day( 5 )
			),
			'Rows that aren\'t rules.'
		);
	}

	/**
	 * Shortening compares patterns in canonical form, and refuses an end date that isn't on the calendar.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::shortened
	 * @covers \GatherPress\Core\Event\Repeat\Rules::day_after
	 *
	 * @return void
	 */
	public function test_shortening_canonical_and_invalid_dates(): void {
		$instance = Repeat_Field::get_instance();
		$zone     = new DateTimeZone( 'America/New_York' );
		$current  = Rule::from_meta(
			$this->rule_row( $this->day( -14 ), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO' ) )
		);
		$dates    = array(
			'start'      => new DateTimeImmutable( $this->day( -14 ) . ' 19:00', $zone ),
			'timezone'   => 'America/New_York',
			'is_all_day' => false,
			'first'      => new DateTimeImmutable( $this->day( -14 ) . ' 19:00' ),
			'duration'   => 90,
		);
		$tomorrow = ( new DateTimeImmutable( 'tomorrow', $zone ) )->format( 'Y-m-d' );
		$from     = new DateTimeImmutable( $tomorrow, new DateTimeZone( 'UTC' ) );
		$pattern  = array(
			'frequency' => 'weekly',
			'interval'  => 2,
			'weekdays'  => array( 'mo' ),
		);

		$plan = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'shortened',
			array( $current, $pattern + array( 'ends_on' => $tomorrow ), $dates, $from )
		);

		$this->assertSame( 'stop', $plan['action'], 'Lowercase days are the same pattern.' );

		$invalid = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'shortened',
			array( $current, $pattern + array( 'ends_on' => '2028-02-30' ), $dates, $from )
		);

		$this->assertInstanceOf( WP_Error::class, $invalid, 'February 30th is refused, not rolled into March.' );
	}

	/**
	 * A started one-off kept as a rule keeps its saved all-day flag, not one the same request sends.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::writable
	 * @covers ::apply
	 * @covers \GatherPress\Core\Event\Repeat\Rules::seed_rows
	 * @covers \GatherPress\Core\Event\Repeat\Rules::end_before
	 *
	 * @return void
	 */
	public function test_started_one_off_keeps_its_saved_flag(): void {
		$post_id  = $this->event( 'publish', -3 );
		$response = $this->save(
			$post_id,
			array(
				'meta'              => array( 'gatherpress_is_all_day' => true ),
				Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ),
			)
		);
		$past     = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $past->is_all_day, 'The past occurrence stays timed.' );
		$this->assertSame( array( '19:00' ), $past->times );
	}

	/**
	 * A change that would leave more rules than allowed is refused before the post is saved.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::writable
	 * @covers \GatherPress\Core\Event\Repeat\Rules::refusal_for
	 *
	 * @return void
	 */
	public function test_rule_count_is_checked_before_saving(): void {
		$post_id = $this->started_series( 14 );
		$title   = get_the_title( $post_id );
		$one     = static fn(): int => 1;

		add_filter( 'gatherpress_event_rules_max_count', $one );

		$response = $this->save(
			$post_id,
			array(
				'title'             => 'After',
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $this->weekday( $this->day( -14 ) ) ),
						'times'     => array( '20:00' ),
					),
				),
			)
		);

		remove_filter( 'gatherpress_event_rules_max_count', $one );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $title, get_the_title( $post_id ), 'The title is not saved.' );
	}

	/**
	 * A yearly change repeats on the series' saved first occurrence, not a start the request sends.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::first_date
	 *
	 * @return void
	 */
	public function test_yearly_change_keeps_the_anniversary(): void {
		$zone  = new DateTimeZone( 'America/New_York' );
		$dates = array(
			'start'      => new DateTimeImmutable( '2026-07-20 19:00', $zone ),
			'anchor'     => new DateTimeImmutable( '2026-06-15 19:00', $zone ),
			'timezone'   => 'America/New_York',
			'is_all_day' => false,
			'first'      => new DateTimeImmutable( '2026-07-20 19:00' ),
			'duration'   => 60,
		);
		$first = Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'first_date',
			array(
				array( 'frequency' => 'YEARLY' ),
				$dates,
				new DateTimeImmutable( '2027-01-01', new DateTimeZone( 'UTC' ) ),
			)
		);

		$this->assertSame( '2027-06-15', $first->format( 'Y-m-d' ) );
	}

	/**
	 * The week start comes from the rule being edited, not a scheduled change's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::week_start
	 *
	 * @return void
	 */
	public function test_week_start_follows_the_edited_rule(): void {
		$post_id = $this->event( 'draft', 7 );

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row(
					$this->day( 7 ),
					array(
						'rrule'   => 'FREQ=WEEKLY;INTERVAL=2',
						'ends_on' => $this->day( 20 ),
					)
				),
				$this->rule_row( $this->day( 21 ), array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2;WKST=SU' ) ),
			)
		);

		$this->assertSame(
			'MO',
			Utility::invoke_hidden_method( new Repeat_Planner(), 'week_start', array( $post_id ) )
		);
	}

	/**
	 * A rule that started earlier today makes a published event under way, though its saved start is tomorrow.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::is_under_way
	 *
	 * @return void
	 */
	public function test_rule_started_earlier_today(): void {
		$post_id = $this->event( 'draft', 1 );
		$today   = ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/New_York' ) ) )->format( 'Y-m-d' );

		( new Event( $post_id ) )->rules()->replace(
			array( $this->rule_row( $today, array( 'times' => array( '00:00' ) ) ) )
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $this->day( 1 ) . ' 19:00:00',
				'datetime_end'   => $this->day( 1 ) . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertTrue( ( new Event( $post_id ) )->rules()->is_under_way() );
	}

	/**
	 * A no-change save leaves a busy rules lock alone, since the save holding it syncs the occurrences itself.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::keep_saved_dates
	 *
	 * @return void
	 */
	public function test_keep_saved_dates_leaves_a_busy_lock(): void {
		$post_id = $this->started_series( 14 );
		$moved   = static function () use ( $post_id ): void {
			( new Event( $post_id ) )->save_datetimes(
				array(
					'datetime_start' => gmdate( 'Y-m-d', strtotime( '+30 days' ) ) . ' 19:00:00',
					'datetime_end'   => gmdate( 'Y-m-d', strtotime( '+30 days' ) ) . ' 20:30:00',
					'timezone'       => 'America/New_York',
				)
			);
		};

		$moved();

		$moved_start = ( new Event( $post_id ) )->get_saved_datetime()['datetime_start'];

		// Another request holds the lock: GET_LOCK times out.
		$busy = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;

		add_filter( 'query', $busy );
		$kept = ( new Event( $post_id ) )->rules()->keep_saved_dates();
		remove_filter( 'query', $busy );

		$this->assertTrue( $kept );
		$this->assertSame(
			$moved_start,
			( new Event( $post_id ) )->get_saved_datetime()['datetime_start'],
			'Held elsewhere, the lock is left alone.'
		);

		$this->assertTrue( ( new Event( $post_id ) )->rules()->keep_saved_dates() );
		$this->assertSame(
			$this->day( -14 ) . ' 19:00:00',
			( new Event( $post_id ) )->get_saved_datetime()['datetime_start'],
			'Free, the occurrences move back to the first occurrence.'
		);
	}

	/**
	 * A save to a schedule the field can't show is refused, so it can't drop the rules beyond its pattern.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Planner::is_showable
	 *
	 * @return void
	 */
	public function test_unshowable_schedule_is_refused(): void {
		$post_id = $this->event( 'draft', 7 );

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 13 ) ) ),
				$this->rule_row( $this->day( 14 ), array( 'ends_on' => $this->day( 20 ) ) ),
				$this->rule_row( $this->day( 21 ), array( 'rrule' => 'FREQ=DAILY' ) ),
			)
		);

		$before   = $this->rules( $post_id );
		$response = $this->save(
			$post_id,
			array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ) )
		);

		$this->assertFalse( $this->schedule( $post_id )['showable'] );
		$this->assertSame( 'gatherpress_invalid_repeat', $response->get_data()['code'] ?? null );
		$this->assertSame( $before, $this->rules( $post_id ), 'All three rules stay.' );
	}

	/**
	 * A replacement the writer would refuse is refused before the post is saved.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_replacement_is_checked_before_saving(): void {
		$post_id = $this->event( 'draft', 7 );
		$one     = static fn(): int => 1;

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 20 ) ) ),
				$this->rule_row( $this->day( 21 ), array( 'rrule' => 'FREQ=DAILY' ) ),
			)
		);

		$title = get_the_title( $post_id );

		add_filter( 'gatherpress_event_rules_max_count', $one );

		$response = $this->save(
			$post_id,
			array(
				'title'             => 'After',
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( 'MO', 'TU' ),
						'ends_on'   => $this->day( 20 ),
					),
				),
			)
		);

		remove_filter( 'gatherpress_event_rules_max_count', $one );

		$this->assertSame( 400, $response->get_status(), 'The new rule and the kept scheduled change are two.' );
		$this->assertSame( $title, get_the_title( $post_id ), 'The title is not saved.' );
	}

	/**
	 * An error an earlier filter returned passes through, and write errors get the status REST sends.
	 *
	 * @since TBD
	 *
	 * @covers ::validate
	 * @covers ::with_status
	 *
	 * @return void
	 */
	public function test_errors_and_statuses(): void {
		$instance = Repeat_Field::get_instance();
		$earlier  = new WP_Error( 'earlier', 'From an earlier filter.' );
		$request  = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_events/1' );

		$request->set_param( Repeat_Field::FIELD, array( 'pattern' => null ) );

		$this->assertSame( $earlier, $instance->validate( $earlier, $request ) );

		$status = static fn( string $code, array $data = array() ): int => Utility::invoke_hidden_method(
			$instance,
			'with_status',
			array( new WP_Error( $code, 'Message.', $data ) )
		)->get_error_data()['status'];

		$this->assertSame( 409, $status( 'gatherpress_rules_busy' ) );
		$this->assertSame( 409, $status( 'gatherpress_rules_past_occurrences' ) );
		$this->assertSame( 500, $status( 'gatherpress_rules_lost' ) );
		$this->assertSame( 400, $status( 'gatherpress_rules_too_many' ) );
		$this->assertSame( 418, $status( 'gatherpress_rules_busy', array( 'status' => 418 ) ), 'A status set stays.' );
	}

	/**
	 * A post not created yet reads no other post's occurrences, status or rules, even with a global post set.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 * @covers \GatherPress\Core\Event\Repeat\Planner::datetime_payload
	 *
	 * @return void
	 */
	public function test_new_post_ignores_the_global_post(): void {
		$planner = new Repeat_Planner();
		$request = new WP_REST_Request();
		$global  = $this->started_series( 14 );

		$request->set_param( Repeat_Field::FIELD, array( 'pattern' => null ) );

		// The global post a template or another loop left behind.
		$GLOBALS['post'] = get_post( $global ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$plan    = Utility::invoke_hidden_method( $planner, 'plan', array( 0, $request ) );
			$payload = Utility::invoke_hidden_method( $planner, 'datetime_payload', array( 0, array() ) );
		} finally {
			unset( $GLOBALS['post'] );
		}

		$this->assertSame( array(), $plan['rules'], "Not the global post's rules." );
		$this->assertTrue( $plan['before_publish'], 'Not its status.' );
		$this->assertSame(
			array(
				'start'    => '',
				'end'      => '',
				'timezone' => '',
			),
			$payload,
			'Not its occurrences.'
		);
	}

	/**
	 * Rules read an event's saved dates again, and without a post, the event's own.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Rules::saved_datetime
	 *
	 * @return void
	 */
	public function test_rules_read_saved_dates_again(): void {
		$post_id = $this->event( 'draft', 7 );
		$event   = new Event( $post_id );
		$read    = $event->get_saved_datetime();

		// Another request moves the occurrences, which this event's own copy doesn't see.
		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $this->day( 9 ) . ' 19:00:00',
				'datetime_end'   => $this->day( 9 ) . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertSame( $read, $event->get_saved_datetime() );
		$this->assertSame(
			$this->day( 9 ) . ' 19:00:00',
			Utility::invoke_hidden_method( $event->rules(), 'saved_datetime' )['datetime_start']
		);
		$this->assertIsArray( Utility::invoke_hidden_method( ( new Event( 0 ) )->rules(), 'saved_datetime' ) );
	}

	/**
	 * A save that moves an unstarted event's occurrences without the field moves its rules, and its default day.
	 *
	 * @since TBD
	 *
	 * @covers ::validate
	 * @covers ::follow_moved_dates
	 * @covers \GatherPress\Core\Event\Repeat\Planner::plan_replace
	 *
	 * @return void
	 */
	public function test_moved_dates_move_the_rules(): void {
		$post_id = $this->event( 'draft', 7 );
		$weekday = $this->weekday( $this->day( 7 ) );

		$this->save(
			$post_id,
			array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'WEEKLY' ) ) )
		);

		$this->assertSame( array( $weekday ), $this->schedule( $post_id )['pattern']['weekdays'] );

		// From the Event Date block, which sends the occurrences without the field.
		$response = $this->save(
			$post_id,
			array(
				'meta' => array(
					'gatherpress_datetime' => $this->datetime_json( $this->day( 8 ), '20:00:00', '21:30:00' ),
				),
			)
		);
		$rule     = ( new Event( $post_id ) )->rules()->all()[0];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			$this->day( 8 ),
			$rule->starts_on->format( 'Y-m-d' ),
			'The rule starts on the new occurrence.'
		);
		$this->assertSame( array( '20:00' ), $rule->times, 'At the new time.' );
		$this->assertSame(
			array( $this->weekday( $this->day( 8 ) ) ),
			$this->schedule( $post_id )['pattern']['weekdays'],
			'The day it took from the first occurrence follows it.'
		);

		// A day picked apart from the first occurrence stays.
		$picked = $this->weekday( $this->day( 10 ) );

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $picked ),
					),
				),
			)
		);
		$this->save(
			$post_id,
			array( 'meta' => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 9 ) ) ) )
		);

		$this->assertSame( array( $picked ), $this->schedule( $post_id )['pattern']['weekdays'] );
	}

	/**
	 * A started series, or a schedule the field can't show, isn't replanned when only its occurrences are sent.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_moved_dates
	 *
	 * @return void
	 */
	public function test_moved_dates_leave_started_and_unshowable_schedules(): void {
		$started = $this->started_series( 14 );
		$before  = $this->rules( $started );
		$json    = array( 'meta' => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 3 ) ) ) );

		$this->assertSame( 200, $this->save( $started, $json )->get_status() );
		$this->assertSame( $before, $this->rules( $started ), 'A started series keeps its rules.' );

		$draft = $this->event( 'draft', 7 );

		( new Event( $draft ) )->rules()->replace(
			array(
				$this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 13 ) ) ),
				$this->rule_row( $this->day( 14 ), array( 'ends_on' => $this->day( 20 ) ) ),
				$this->rule_row( $this->day( 21 ), array( 'rrule' => 'FREQ=DAILY' ) ),
			)
		);

		$before = $this->rules( $draft );

		$this->assertSame( 200, $this->save( $draft, $json )->get_status(), 'The save still goes through.' );
		$this->assertSame( $before, $this->rules( $draft ), 'An unshowable schedule is left for its own client.' );
	}

	/**
	 * An end before the first occurrence is refused with a message that names the end date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::valid_row
	 *
	 * @return void
	 */
	public function test_end_before_the_first_date(): void {
		$post_id  = $this->event( 'draft', 7 );
		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'ends_on'   => $this->day( 3 ),
					),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString(
			'end date is before the first date',
			$response->get_data()['message']
		);
	}

	/**
	 * Removing a scheduled change gives back its end only where the pattern's end was the day before it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::restored_end
	 *
	 * @return void
	 */
	public function test_restored_end(): void {
		$post_id = $this->event( 'draft', 7 );
		$planner = new Repeat_Planner();
		$drop    = array( 'scheduled' => null );

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 20 ) ) ),
				$this->rule_row(
					$this->day( 21 ),
					array(
						'rrule'   => 'FREQ=DAILY',
						'ends_on' => $this->day( 40 ),
					)
				),
			)
		);

		$restored = static fn( array $pattern, array $value ): array => Utility::invoke_hidden_method(
			$planner,
			'restored_end',
			array( $post_id, $pattern, $value )
		);

		$this->assertSame(
			$this->day( 40 ),
			$restored( array( 'ends_on' => $this->day( 20 ) ), $drop )['ends_on'],
			"The day before the change gives way to the change's own end."
		);
		$this->assertSame(
			$this->day( 15 ),
			$restored( array( 'ends_on' => $this->day( 15 ) ), $drop )['ends_on'],
			'An end of its own stays.'
		);
		$this->assertSame(
			$this->day( 20 ),
			$restored( array( 'ends_on' => $this->day( 20 ) ), array() )['ends_on'],
			'Kept, the change keeps the end before it.'
		);
	}

	/**
	 * A rule carries on the one before it only with the same pattern, from the next occurrence.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::carries_on
	 * @covers ::describe_schedule
	 *
	 * @return void
	 */
	public function test_carries_on(): void {
		$planner = new Repeat_Planner();
		$rule    = fn( string $starts, ?string $ends, array $changes = array() ): ?Rule => Rule::from_meta(
			$this->rule_row( $starts, array_merge( array( 'ends_on' => $ends ), $changes ) )
		);
		$before  = $rule( $this->day( -14 ), $this->day( 0 ) );

		$this->assertTrue( $planner->carries_on( $before, $rule( $this->day( 7 ), null ) ) );
		$this->assertFalse(
			$planner->carries_on( $before, $rule( $this->day( 14 ), null ) ),
			'An occurrence is left out between them.'
		);
		$this->assertFalse(
			$planner->carries_on( $before, $rule( $this->day( 7 ), null, array( 'times' => array( '20:00' ) ) ) ),
			'Another time.'
		);
		$this->assertFalse( $planner->carries_on( null, $before ), 'Nothing before it.' );
		$this->assertFalse( $planner->carries_on( $before, null ), 'Nothing after it.' );
		$this->assertFalse( $planner->carries_on( $rule( $this->day( -14 ), null ), $before ), 'One without an end.' );

		// Giving the series an end only splits its rule, while a new time is a new schedule.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = $this->started_series();

		$this->assertFalse( $this->schedule( $post_id )['continues'] );

		$pattern = array(
			'frequency' => 'WEEKLY',
			'weekdays'  => array( $this->weekday( $this->day( 0 ) ) ),
			'times'     => array( '19:00' ),
			'duration'  => 90,
			'ends_on'   => $this->day( 70 ),
		);

		( new Event( $post_id ) )->rules()->change_from(
			$this->day( 1 ),
			array( $this->rule_row( $this->day( 7 ), array( 'ends_on' => $this->day( 70 ) ) ) )
		);
		$this->assertTrue( $this->schedule( $post_id )['continues'] );

		$response = $this->save(
			$post_id,
			array( 'gatherpress_repeat' => array( 'pattern' => array( 'times' => array( '20:00' ) ) + $pattern ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $this->schedule( $post_id )['continues'] );
	}

	/**
	 * Each schedule before the current one is listed, the newest first, as a series of its own.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\History::__construct
	 * @covers \GatherPress\Core\Event\Repeat\History::earlier
	 * @covers ::describe_earlier
	 *
	 * @return void
	 */
	public function test_earlier_schedules(): void {
		$one_off = $this->rule_row( '2020-01-01', array( 'rrule' => null ) );
		// Mondays, whose end was then moved from March 2 to March 30: two rules, but one schedule.
		$mondays = $this->rule_row( '2020-02-03', array( 'ends_on' => '2020-03-04' ) );
		$longer  = $this->rule_row( '2020-03-09', array( 'ends_on' => '2020-04-01' ) );
		// Twice a day, which the editor can't show.
		$twice   = $this->rule_row(
			'2020-04-02',
			array(
				'ends_on' => '2020-04-30',
				'times'   => array( '09:00', '19:00' ),
			)
		);
		$current = $this->rule_row( $this->day( -14 ), array( 'ends_on' => $this->day( 0 ) ) );
		// The current schedule's end moved, so the rule before it isn't an earlier schedule.
		$carried = $this->rule_row( $this->day( 7 ) );
		$history = array( $one_off, $mondays, $longer, $twice );
		$last    = array( '2020-04-02', '2020-04-30', false );
		$listed  = array(
			array( '2020-02-03', '2020-03-30', true ),
			array( '2020-01-01', '2020-01-01', true ),
		);
		$cases   = array(
			'No rules'                 => array( array(), array() ),
			'Only a current one'       => array( array( $carried ), array() ),
			'A current one, continued' => array( array( $current, $carried ), array() ),
			'With a history'           => array(
				array_merge( $history, array( $current, $carried ) ),
				array_merge( array( $last ), $listed ),
			),
			'Ended, the last is shown' => array( $history, $listed ),
			'Ended, after a new end'   => array( array( $one_off, $mondays, $longer ), array( $listed[1] ) ),
		);

		foreach ( $cases as $label => list( $rows, $expected ) ) {
			$post_id = $this->event();

			if ( $rows ) {
				$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( $rows ), $label );
			}

			$earlier = Utility::invoke_hidden_method(
				Repeat_Field::get_instance(),
				'describe_earlier',
				array( new Event( $post_id ) )
			);
			$actual  = array_map(
				static fn( array $schedule ): array => array(
					$schedule['starts_on'],
					$schedule['ends_on'],
					$schedule['showable'],
				),
				$earlier
			);

			$this->assertSame( $expected, $actual, $label );
			$this->assertSameSize(
				$expected,
				( new History( new Repeat_Planner() ) )->earlier( new Event( $post_id ) ),
				$label
			);
		}
	}

	/**
	 * The earlier schedules are for those who can edit the event, and a save that sends them back ignores them.
	 *
	 * @since TBD
	 *
	 * @covers ::get_value
	 * @covers ::describe_earlier
	 * @covers ::earlier_schema
	 *
	 * @return void
	 */
	public function test_earlier_schedules_are_for_editors(): void {
		$post_id = $this->started_series();
		$changed = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'pattern' => array(
						'frequency' => 'DAILY',
						'times'     => array( '20:00' ),
					),
				),
			)
		);
		$value   = $changed->get_data()[ Repeat_Field::FIELD ];

		$this->assertSame( 200, $changed->get_status() );
		$this->assertCount( 1, $value['earlier'] );
		$this->assertSame( 'WEEKLY', $value['earlier'][0]['frequency'] );
		$this->assertSame( array( '19:00' ), $value['earlier'][0]['times'] );
		$this->assertSame( $this->day( -14 ), $value['earlier'][0]['starts_on'] );
		$this->assertSame( $this->day( 0 ), $value['earlier'][0]['ends_on'] );

		$instance = Repeat_Field::get_instance();
		$schema   = Utility::invoke_hidden_method( $instance, 'earlier_schema' );

		$this->assertSame( $schema, $instance->schema()['properties']['earlier']['items']['properties'] );
		$this->assertEqualsCanonicalizing(
			array_keys( $value['earlier'][0] ),
			array_keys( $schema ),
			'The schema names every key a schedule has.'
		);

		$rules = $this->rules( $post_id );
		$again = $this->save( $post_id, array( Repeat_Field::FIELD => $value ) );

		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( $rules, $this->rules( $post_id ) );
		$this->assertSame( $value['earlier'], $again->get_data()[ Repeat_Field::FIELD ]['earlier'] );

		wp_set_current_user( 0 );

		$public = rest_do_request( new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) ) );
		$value  = $public->get_data()[ Repeat_Field::FIELD ];

		$this->assertSame( 'DAILY', $value['pattern']['frequency'] );
		$this->assertSame( array(), $value['earlier'] );
	}

	/**
	 * A save takes back every kind of earlier schedule a read gives, and changes nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::earlier_schema
	 * @covers ::describe_earlier
	 *
	 * @return void
	 */
	public function test_earlier_schedules_sent_back(): void {
		$post_id = $this->event();
		$all_day = array(
			'ends_on'    => '2020-07-31',
			'rrule'      => 'FREQ=MONTHLY;BYMONTHDAY=15',
			'is_all_day' => true,
			'times'      => array(),
			'duration'   => 2880,
		);
		$written = ( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row( '2020-01-01', array( 'rrule' => null ) ),
				$this->rule_row(
					'2020-02-14',
					array(
						'ends_on' => '2020-04-30',
						'rrule'   => 'FREQ=MONTHLY;BYDAY=2FR',
					)
				),
				$this->rule_row( '2020-05-15', $all_day ),
				$this->rule_row( $this->day( -14 ) ),
			)
		);

		$this->assertTrue( $written );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$read  = rest_do_request( new WP_REST_Request( 'GET', rest_get_route_for_post( $post_id ) ) );
		$value = $read->get_data()[ Repeat_Field::FIELD ];
		$rules = $this->rules( $post_id );

		$this->assertSame(
			array( 'MONTHLY', 'MONTHLY', null ),
			array_column( $value['earlier'], 'frequency' )
		);

		$saved = $this->save( $post_id, array( Repeat_Field::FIELD => $value ) );

		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( $rules, $this->rules( $post_id ) );
		$this->assertSame( $value['earlier'], $saved->get_data()[ Repeat_Field::FIELD ]['earlier'] );
	}

	/**
	 * The series' end is the scheduled change's when the current pattern has no occurrence between its end and the
	 * change.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::series_end
	 * @covers ::describe_schedule
	 *
	 * @return void
	 */
	public function test_series_end(): void {
		$planner = new Repeat_Planner();
		$monday  = new DateTimeImmutable( 'next monday +7 days', new DateTimeZone( 'UTC' ) );
		$weekly  = static function ( string $starts, ?string $ends, string $rrule = 'FREQ=WEEKLY;BYDAY=MO' ): ?Rule {
			return Rule::from_meta(
				array(
					'starts_on' => $starts,
					'ends_on'   => $ends,
					'rrule'     => $rrule,
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				)
			);
		};
		$day     = static fn( int $days ): string => $monday->modify( "{$days} days" )->format( 'Y-m-d' );

		// Mondays, changed from the Saturday after a Monday: the change's first occurrence is the next Monday.
		$current   = $weekly( $day( -21 ), $day( 4 ) );
		$scheduled = $weekly( $day( 7 ), null, 'FREQ=WEEKLY;BYDAY=MO' );

		$this->assertNull( $planner->series_end( $current, $scheduled ), 'No Monday before the change: its end.' );
		$this->assertSame(
			$day( 70 ),
			$planner->series_end( $current, $weekly( $day( 7 ), $day( 70 ) ) ),
			"The scheduled change's own end."
		);
		$this->assertSame(
			$day( -7 ),
			$planner->series_end( $weekly( $day( -21 ), $day( -7 ) ), $scheduled ),
			'Mondays still before the change: the end the author set.'
		);
		$this->assertSame( $day( 4 ), $planner->series_end( $current, null ), 'Without a change, its own end.' );
		$this->assertNull( $planner->series_end( $weekly( $day( -21 ), null ), $scheduled ) );

		// A started series changed from an occurrence that isn't a pattern occurrence reads as going on.
		$post_id = $this->started_series( 14 );

		$this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 12 ),
					'pattern' => array(
						'frequency' => 'WEEKLY',
						'weekdays'  => array( $this->weekday( $this->day( 15 ) ) ),
						'times'     => array( '20:00' ),
					),
				),
			)
		);

		$schedule = $this->schedule( $post_id );

		$this->assertNotNull( $schedule['scheduled'] );
		$this->assertNull( $schedule['pattern']['ends_on'], 'The current pattern reads as going on.' );
	}

	/**
	 * Turning all day on or off without the field replans an unstarted event; a draft with only ended rules is left.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_moved_dates
	 *
	 * @return void
	 */
	public function test_follow_all_day_and_ended_rules(): void {
		$post_id = $this->event( 'draft', 7 );

		$this->save( $post_id, array( Repeat_Field::FIELD => array( 'pattern' => array( 'frequency' => 'DAILY' ) ) ) );
		$this->save( $post_id, array( 'meta' => array( 'gatherpress_is_all_day' => true ) ) );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->all()[0]->is_all_day, 'The rule is all day now.' );

		// A draft whose only rule has ended, moved to a later date.
		$draft = $this->event( 'draft', -20 );

		( new Event( $draft ) )->rules()->replace(
			array(
				$this->rule_row(
					$this->day( -20 ),
					array(
						'rrule'   => 'FREQ=DAILY',
						'ends_on' => $this->day( -15 ),
					)
				),
			)
		);
		$before   = $this->rules( $draft );
		$response = $this->save(
			$draft,
			array( 'meta' => array( 'gatherpress_datetime' => $this->datetime_json( $this->day( 5 ) ) ) )
		);

		$this->assertSame( 200, $response->get_status(), 'The save goes through.' );
		$this->assertSame(
			$before,
			$this->rules( $draft ),
			'Its end would come before the new occurrence, so it stays.'
		);
	}

	/**
	 * A started change whose end comes before its own first occurrence names the changed schedule, not the series.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::change_row
	 * @covers \GatherPress\Core\Event\Repeat\Planner::valid_row
	 *
	 * @return void
	 */
	public function test_started_change_end_before_its_first_date(): void {
		$post_id  = $this->started_series( 14 );
		$response = $this->save(
			$post_id,
			array(
				Repeat_Field::FIELD => array(
					'from'    => $this->day( 10 ),
					'pattern' => array(
						'frequency' => 'DAILY',
						'times'     => array( '20:00' ),
						'ends_on'   => $this->day( 5 ),
					),
				),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( "changed schedule's first date", $response->get_data()['message'] );
	}

	/**
	 * The editor shows a rule with at most one time of day, in the event's timezone.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Repeat\Planner::shows_rule
	 *
	 * @return void
	 */
	public function test_shows_rule(): void {
		$event    = new Event( $this->event() );
		$timezone = ( new Repeat_Planner() )->event_timezone( $event )->getName();
		$shows    = static fn( array $times, string $timezone ): bool => Utility::invoke_hidden_method(
			new Repeat_Planner(),
			'shows_rule',
			array(
				Rule::from_meta(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
						'times'     => $times,
						'timezone'  => $timezone,
						'duration'  => 60,
					)
				),
				$event,
			)
		);

		$this->assertTrue( $shows( array( '19:00' ), $timezone ), "One time, in the event's timezone." );
		$this->assertFalse( $shows( array( '14:00', '19:00' ), $timezone ), 'Two times.' );
		$this->assertFalse( $shows( array( '19:00' ), 'Asia/Tokyo' ), 'Another timezone.' );
	}

	/**
	 * A schedule whose last occurrence moved ends when that one, or the last of the others, does.
	 *
	 * @since TBD
	 *
	 * @covers ::last_end
	 *
	 * @return void
	 */
	public function test_last_end_of_a_moved_occurrence(): void {
		$post_id = $this->event();

		( new Event( $post_id ) )->rules()->replace(
			array(
				$this->rule_row(
					'2099-01-05',
					array(
						'rrule'    => 'FREQ=WEEKLY;BYDAY=MO',
						'timezone' => 'UTC',
						'times'    => array( '19:00' ),
						'duration' => 60,
						'ends_on'  => '2099-01-19',
					)
				),
			)
		);

		$override = get_post( Overrides::get_instance()->save( $post_id, '20990119T190000' ) );
		$last_end = function ( string $day ) use ( $override, $post_id ): string {
			$this->assertTrue(
				( new Move( $override ) )->set(
					array(
						'start' => "{$day} 19:00:00",
						'end'   => "{$day} 20:00:00",
					)
				)
			);

			return $this->schedule( $post_id )['last_end'];
		};

		$this->assertStringStartsWith( '2099-03-20T20:00', $last_end( '2099-03-20' ) );
		$this->assertStringStartsWith( '2099-01-12T20:00', $last_end( '2099-01-08' ) );
	}
}
