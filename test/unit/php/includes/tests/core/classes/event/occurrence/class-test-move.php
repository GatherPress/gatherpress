<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Move.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Index;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Move_Observer;
use GatherPress\Core\Event\Occurrence\Move_Field;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_REST_Request;

/**
 * Class Test_Move.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Move
 */
class Test_Move extends Base {

	use Move_Fixture;

	/**
	 * The second Monday, and the day after it.
	 *
	 * @since TBD
	 * @var string
	 */
	const SECOND = '20990112T190000';

	/**
	 * A moved occurrence keeps its recurrence ID and has its new dates, and goes back to the schedule's.
	 *
	 * @since TBD
	 *
	 * @covers ::own
	 * @covers ::of_occurrences
	 * @covers ::apply
	 * @covers ::set
	 * @covers ::store
	 * @covers ::scheduled
	 * @covers ::is_same
	 * @covers ::validate
	 * @covers ::is_datetime
	 * @covers \GatherPress\Core\Event\Occurrence::with_dates
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::find
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::moved
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::scheduled
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::schedule
	 *
	 * @return void
	 */
	public function test_move_and_back(): void {
		$series      = $this->mondays();
		$occurrences = ( new Event( $series ) )->occurrences();
		$override    = $this->move( $series, self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:30:00' );
		$moved       = $occurrences->find( self::SECOND );

		$this->assertSame( self::SECOND, $moved->recurrence_id );
		$this->assertSame( '2099-01-13 18:00', $moved->start->format( 'Y-m-d H:i' ) );
		$this->assertSame( '2099-01-13 19:30', $moved->end->format( 'Y-m-d H:i' ) );
		$this->assertSame( array( '20990112t190000' ), array_keys( $occurrences->moved() ) );
		$this->assertSame( '2099-01-12', $occurrences->scheduled( self::SECOND )->start->format( 'Y-m-d' ) );

		$this->move( $series, self::SECOND, '2099-01-12 19:00:00', '2099-01-12 20:00:00' );
		$this->assertFalse( metadata_exists( 'post', $override->ID, Move::META_KEY ), 'The scheduled dates.' );

		$this->move( $series, self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:30:00' );
		$this->move( $series, self::SECOND, null );
		$this->assertSame( '2099-01-12', $occurrences->find( self::SECOND )->start->format( 'Y-m-d' ) );
		$this->assertSame( array(), $occurrences->moved() );
	}

	/**
	 * Dates an occurrence can't have aren't stored.
	 *
	 * @since TBD
	 *
	 * @covers ::set
	 * @covers ::store
	 * @covers ::validate
	 * @covers ::is_datetime
	 * @covers ::scheduled
	 *
	 * @return void
	 */
	public function test_set_refuses(): void {
		$series   = $this->mondays();
		$override = $this->move( $series, self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:00:00' );
		$stored   = Move::own( $override );
		$refused  = array(
			'Ends as it starts'  => array( '2099-01-13 18:00:00', '2099-01-13 18:00:00' ),
			'Ends before'        => array( '2099-01-13 18:00:00', '2099-01-12 19:00:00' ),
			'Over a year'        => array( '2099-01-13 18:00:00', '2100-01-20 18:00:00' ),
			'A day that isn\'t'  => array( '2099-02-30 18:00:00', '2099-03-05 18:00:00' ),
			'An end that isn\'t' => array( '2099-02-20 18:00:00', 'tomorrow' ),
			'Not text'           => array( 5, array() ),
		);

		foreach ( $refused as $reason => $dates ) {
			$this->assertFalse(
				Move::set( $override, array_combine( array( 'start', 'end' ), $dates ) ),
				$reason
			);
		}

		$this->assertFalse( Move::set( $override, array( 'start' => '2099-01-13 18:00:00' ) ), 'No end.' );
		$this->assertFalse( Move::set( get_post( $series ), null ), 'Not an override.' );
		$this->assertSame( $stored, Move::own( $override ) );
	}

	/**
	 * Saving the dates it has writes nothing, and a refused write says so.
	 *
	 * @since TBD
	 *
	 * @covers ::set
	 * @covers ::store
	 *
	 * @return void
	 */
	public function test_set_unchanged_or_failed(): void {
		$override = $this->move( $this->mondays(), self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:00:00' );
		$writes   = did_action( 'post_updated' );

		$this->assertTrue( Move::set( $override, Move::own( $override ) ) );
		$this->assertSame( $writes, did_action( 'post_updated' ) );

		add_filter( 'delete_post_metadata', '__return_false' );
		$this->assertFalse( Move::set( $override, null ) );

		// The write never came, so nothing compared what was noted for it.
		Utility::set_and_get_hidden_property( Move_Observer::get_instance(), 'before', array() );
	}

	/**
	 * Meta that isn't dates moves nothing.
	 *
	 * @since TBD
	 *
	 * @covers ::own
	 *
	 * @return void
	 */
	public function test_own_ignores_invalid_meta(): void {
		$override = $this->move( $this->mondays(), self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:00:00' );

		$this->assertNull( Move::own( null ) );

		foreach (
			array(
				'text',
				array(),
				array( 'start' => '2099-01-13 18:00:00' ),
				array(
					'start' => '2099-01-13 18:00:00',
					'end'   => '2099-01-13 17:00:00',
				),
			) as $meta
		) {
			update_post_meta( $override->ID, Move::META_KEY, $meta );
			$this->assertNull( Move::own( $override ) );
		}
	}

	/**
	 * An all-day occurrence lasts the whole of the days it moved to.
	 *
	 * @since TBD
	 *
	 * @covers ::apply
	 * @covers ::set
	 * @covers ::store
	 *
	 * @return void
	 */
	public function test_all_day(): void {
		$series = $this->mondays(
			array(
				'is_all_day' => true,
				'times'      => array(),
				'duration'   => 1440,
			)
		);

		$this->assertNotNull( ( new Event( $series ) )->occurrences()->find( '20990112' ), 'It is all day.' );
		$this->move( $series, '20990112', '2099-01-13 08:00:00', '2099-01-14 09:00:00' );

		$moved = ( new Event( $series ) )->occurrences()->find( '20990112' );

		$this->assertTrue( $moved->is_all_day );
		$this->assertSame( '2099-01-13 00:00:00', $moved->start->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2099-01-14 23:59:59', $moved->end->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * A draft moves nothing until it is published.
	 *
	 * @since TBD
	 *
	 * @covers ::of_occurrences
	 *
	 * @return void
	 */
	public function test_draft(): void {
		$series   = $this->mondays();
		$override = $this->move( $series, self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:00:00' );
		$start    = static fn(): string => ( new Event( $series ) )->occurrences()->find( self::SECOND )
			->start->format( 'Y-m-d' );

		wp_update_post(
			array(
				'ID'          => $override->ID,
				'post_status' => Overrides::DRAFT,
			)
		);
		$this->assertSame( '2099-01-12', $start() );

		wp_update_post(
			array(
				'ID'          => $override->ID,
				'post_status' => Overrides::STATUS,
			)
		);
		$this->assertSame( '2099-01-13', $start() );
	}

	/**
	 * What picks occurrences by date goes by the dates they have.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::first_start
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::last_ended
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active_from
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::primary_from_rules
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::is_indexed
	 *
	 * @return void
	 */
	public function test_occurrences_by_date(): void {
		$series      = $this->mondays( array( 'ends_on' => '2099-01-19' ) );
		$occurrences = ( new Event( $series ) )->occurrences();

		$this->assertSame( '2099-01-05', $occurrences->first_start()->format( 'Y-m-d' ) );
		$this->move( $series, '20990105T190000', '2099-01-20 19:00:00', '2099-01-20 20:00:00' );

		$this->assertSame( self::SECOND, $occurrences->primary()->recurrence_id );
		$this->assertSame( '2099-01-12', $occurrences->first_start()->format( 'Y-m-d' ) );
		$this->assertTrue( $occurrences->is_indexed( $occurrences->first_start() ) );
		$this->assertFalse( $occurrences->is_indexed( $occurrences->find( '20990105T190000' )->start ) );

		$from = $occurrences->find( '20990119T190000' )->end->modify( '+1 minute' );

		$this->assertSame( '20990105T190000', $occurrences->next_active_from( $from )->recurrence_id );
		$this->assertNull( $occurrences->next_active_from( $from->modify( '+2 days' ) ) );
		$this->assertSame(
			array( '20990119T190000 2099-01-19 19:00', '20990105T190000 2099-01-20 19:00' ),
			$this->starts( $occurrences->last_ended( $from->modify( '+2 days' ) ) )
		);
		$this->assertSame(
			'20990105T190000',
			Utility::invoke_hidden_method( $occurrences, 'primary_from_rules', array( $from->modify( '+2 days' ) ) )
				->recurrence_id,
			'The latest once all have ended.'
		);
		$this->assertNull( ( new Event( 0 ) )->occurrences()->first_start() );
	}

	/**
	 * In a canceled series, the occurrence that is still on is the next one, where it moved to.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::next_active
	 *
	 * @return void
	 */
	public function test_kept_in_a_canceled_series(): void {
		$series   = $this->mondays();
		$override = $this->move( $series, self::SECOND, '2099-02-13 18:00:00', '2099-02-13 19:00:00' );

		( new Status( $series ) )->set( Status::STATUS_CANCELED );
		\GatherPress\Core\Event\Occurrence\Status::set( $override, Status::STATUS_SCHEDULED );

		$primary = ( new Event( $series ) )->occurrences()->primary();

		$this->assertSame( self::SECOND, $primary->recurrence_id );
		$this->assertSame( '2099-02-13', $primary->start->format( 'Y-m-d' ) );
	}

	/**
	 * A later occurrence that moved to before the shown one counts as an earlier change to its calendar entry.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::latest_change
	 *
	 * @return void
	 */
	public function test_latest_change_goes_by_date(): void {
		$series = $this->mondays();
		$latest = static function ( string $recurrence_id ) use ( $series ): string {
			$occurrence = ( new Event( $series ) )->occurrences()->find( $recurrence_id );

			Current::get_instance()->set( $series, Current::from_occurrence( $occurrence ) );
			$change = Overrides::get_instance()->latest_change( get_post( $series ) );
			Current::get_instance()->set( $series, array() );

			return $change;
		};

		$moved = $this->move( $series, '20990119T190000', '2099-01-07 19:00:00', '2099-01-07 20:00:00' );

		$this->assertSame( '', $latest( '20990105T190000' ) );
		$this->assertSame( $moved->post_modified_gmt, $latest( self::SECOND ) );
		$this->assertSame( $moved->post_modified_gmt, $latest( '20990119T190000' ) );
	}

	/**
	 * The REST field's hook.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::__construct
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::setup_hooks
	 *
	 * @return void
	 */
	public function test_field_hooks(): void {
		$instance = Move_Field::get_instance();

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
	}

	/**
	 * The field is on overrides only, for someone editing one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::register
	 *
	 * @return void
	 */
	public function test_field_registers(): void {
		global $wp_rest_additional_fields;

		// Called directly, since an earlier test can have started the REST server already.
		unset( $wp_rest_additional_fields[ Overrides::POST_TYPE ][ Move_Field::FIELD ] );
		Move_Field::get_instance()->register();

		$field = $wp_rest_additional_fields[ Overrides::POST_TYPE ][ Move_Field::FIELD ];

		$this->assertSame( array( 'edit' ), $field['schema']['context'] );
		$this->assertSame( array( 'start', 'end' ), array_keys( $field['schema']['properties'] ) );
	}

	/**
	 * The editor reads and saves the dates, and gets an error for ones an occurrence can't have.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::get
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::update
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::register
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::describe
	 *
	 * @return void
	 */
	public function test_rest(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$override = Overrides::get_instance()->save( $this->mondays(), self::SECOND );
		$save     = static function ( mixed $dates ) use ( $override ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/' . Overrides::POST_TYPE . '/' . $override );

			$request->set_param( 'context', 'edit' );
			$request->set_param( 'gatherpress_dates', $dates );

			return rest_do_request( $request );
		};
		$dates    = array(
			'start' => '2099-01-13 18:00:00',
			'end'   => '2099-01-13 19:00:00',
		);
		$data     = $save( $dates )->get_data();

		$this->assertSame( $dates, $data['gatherpress_dates'] );
		$this->assertSame( '2099-01-13 18:00:00', $data['gatherpress_series']['occurrence']['start'] );
		$this->assertSame( '2099-01-12 19:00:00', $data['gatherpress_series']['scheduled']['start'] );
		$this->assertSame( '2099-01-12 20:00:00', $data['gatherpress_series']['scheduled']['end'] );

		$backwards = array(
			'start' => $dates['end'],
			'end'   => $dates['start'],
		);

		$this->assertSame( 400, $save( $backwards )->get_status() );
		$this->assertSame( 400, $save( array( 'start' => 'soon' ) )->get_status() );
		$this->assertSame( $dates, Move::own( get_post( $override ) ), 'A refused save changes nothing.' );

		$this->assertSame(
			400,
			$save(
				array(
					'start' => '',
					'end'   => $dates['end'],
				)
			)->get_status(),
			'No start.'
		);

		$scheduled = array(
			'start' => '',
			'end'   => '',
		);

		$this->assertSame( $scheduled, $save( $scheduled )->get_data()['gatherpress_dates'] );
		$this->assertNull( Move::own( get_post( $override ) ) );
	}

	/**
	 * A null, or an empty object, puts the occurrence back without a warning.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Field::update
	 *
	 * @return void
	 */
	public function test_field_without_dates(): void {
		$override = $this->move( $this->mondays(), self::SECOND, '2099-01-13 18:00:00', '2099-01-13 19:00:00' );

		$this->assertTrue( Move_Field::get_instance()->update( array(), $override ) );
		$this->assertNull( Move::own( $override ) );
	}

	/**
	 * An occurrence moved into the past loses its index row when a schedule change removes it.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Index::place_moved
	 *
	 * @return void
	 */
	public function test_removed_after_moving_to_the_past(): void {
		global $wpdb;

		$day    = static fn( string $offset ): string => gmdate( 'Y-m-d', strtotime( $offset ) );
		$series = $this->mondays(
			array(
				'starts_on' => $day( '-28 days' ),
				'rrule'     => 'FREQ=WEEKLY',
			)
		);
		$key    = gmdate( 'Ymd', strtotime( '+14 days' ) ) . 'T190000';
		$past   = $day( '-3 days' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the index table.
		$rows = static fn(): int => (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE post_id = %d AND recurrence_id = %s',
				Index::table(),
				$series,
				$key
			)
		);

		$this->move( $series, $key, "{$past} 19:00:00", "{$past} 20:00:00" );
		$this->assertSame( 1, $rows() );

		$this->assertTrue( ( new Event( $series ) )->rules()->stop( $day( '+10 days' ) ) );
		Index::get_instance()->rebuild( $series );
		$this->assertNull( ( new Event( $series ) )->occurrences()->find( $key ) );
		$this->assertSame( 0, $rows() );
	}

	/**
	 * A move isn't stored when the schedule dropped the occurrence while the save waited for the event's lock.
	 *
	 * @since TBD
	 *
	 * @covers ::set
	 * @covers ::store
	 *
	 * @return void
	 */
	public function test_set_after_the_schedule_dropped_it(): void {
		$post_id  = $this->mondays();
		$override = get_post( Overrides::get_instance()->save( $post_id, '20990119T190000' ) );
		$dropped  = false;
		$drop     = static function ( string $query ) use ( $post_id, &$dropped ): string {
			if ( ! $dropped && str_contains( $query, 'GET_LOCK' ) ) {
				$dropped = true;
				( new Event( $post_id ) )->rules()->replace(
					array(
						array(
							'starts_on' => '2099-01-05',
							'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
							'times'     => array( '19:00' ),
							'timezone'  => 'UTC',
							'duration'  => 60,
							'ends_on'   => '2099-01-12',
						),
					)
				);
			}

			return $query;
		};

		add_filter( 'query', $drop );
		$stored = Move::set(
			$override,
			array(
				'start' => '2099-01-20 19:00:00',
				'end'   => '2099-01-20 20:00:00',
			)
		);
		remove_filter( 'query', $drop );

		$this->assertTrue( $dropped );
		$this->assertFalse( $stored );
		$this->assertNull( Move::own( get_post( $override->ID ) ) );
	}
}
