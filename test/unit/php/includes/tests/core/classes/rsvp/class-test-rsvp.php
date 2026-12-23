<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Rsvp.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.27.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Overrides;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Cache;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
// Deep import on purpose: test_prior_fqn_resolves_to_current_class asserts
// Rsvp::class equals the real FQN, which the BC alias intentionally is not.
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Settings\Roles;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionClass;
use WP_Error;

/**
 * Class Test_Rsvp.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Rsvp
 */
class Test_Rsvp extends Base {

	/**
	 * Clears the roles kept on the singleton, so no later test reads this one's list.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Roles::get_instance(), 'user_roles', array() );

		parent::tear_down();
	}

	/**
	 * RSVPs to one date of a repeating event use that date's own capacity and guest limit,
	 * even where the request hasn't set the date, such as an RSVP's approval.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::date_meta
	 * @covers ::constrain_rsvp_intent
	 *
	 * @return void
	 */
	public function test_reads_the_dates_own_settings(): void {
		$post_id = $this->factory()->post->create(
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
		update_post_meta( $post_id, 'gatherpress_capacity', 50 );
		update_post_meta( $post_id, 'gatherpress_guest_limit', 4 );

		$override_id = Date_Overrides::get_instance()->save( $post_id, '20990112T190000' );

		$this->assertIsInt( $override_id );
		update_post_meta( $override_id, 'gatherpress_capacity', 2 );
		update_post_meta( $override_id, 'gatherpress_guest_limit', 1 );
		Current_Occurrence::get_instance()->clear( $post_id );

		$own   = new Rsvp( $post_id, '20990112T190000' );
		$other = new Rsvp( $post_id, '20990105T190000' );

		$this->assertSame( 2, Utility::get_hidden_property( $own, 'capacity' ), "The date's own capacity." );
		$this->assertSame(
			50,
			Utility::get_hidden_property( $other, 'capacity' ),
			"A date without one has the event's."
		);
		$this->assertSame(
			'1',
			Utility::invoke_hidden_method( $own, 'date_meta', array( 'gatherpress_guest_limit' ) ),
			"The date's own guest limit."
		);
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'No date is left set.' );
	}

	/**
	 * An RSVP is stored anonymous as its date allows, its own setting or its event's.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 * @covers ::constrain_rsvp_intent
	 * @covers ::date_meta
	 *
	 * @return void
	 */
	public function test_anonymous_rsvp_follows_the_dates_setting(): void {
		$this->extend_index_horizon();

		$post_id = $this->repeating_event();
		$own     = Date_Overrides::get_instance()->save( $post_id, '20990112T190000' );
		$saved   = function ( string $recurrence_id ) use ( $post_id ): int {
			$rsvp = new Rsvp( $post_id, $recurrence_id );

			return $rsvp->save( $this->factory()->user->create(), 'attending', 1 )['anonymous'];
		};

		$this->assertIsInt( $own );

		// The event allows it, and the date doesn't.
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '1' );
		update_post_meta( $own, 'gatherpress_enable_anonymous_rsvp', '' );

		$this->assertSame( 0, $saved( '20990112T190000' ), 'Failed to assert the date refuses anonymity.' );
		$this->assertSame( 1, $saved( '20990105T190000' ), "A date without its own setting has the event's." );

		// The date allows it, and the event doesn't.
		update_post_meta( $post_id, 'gatherpress_enable_anonymous_rsvp', '' );
		update_post_meta( $own, 'gatherpress_enable_anonymous_rsvp', '1' );

		$this->assertSame( 1, $saved( '20990112T190000' ), 'Failed to assert the date allows anonymity.' );
		$this->assertSame( 0, $saved( '20990105T190000' ), "A date without its own setting has the event's." );
	}

	/**
	 * Filling the waiting list counts free spots from the capacity saved now, not when the RSVPs were read.
	 *
	 * @since TBD
	 *
	 * @covers ::check_waiting_list
	 * @covers ::promote_waiting_list
	 * @covers ::fresh_capacity
	 *
	 * @return void
	 */
	public function test_waiting_list_reads_the_capacity_under_the_lock(): void {
		$this->extend_index_horizon();

		global $wpdb;

		$post_id = $this->repeating_event();
		$date    = '20990112T190000';
		$own     = Date_Overrides::get_instance()->save( $post_id, $date );

		$this->assertIsInt( $own );
		update_post_meta( $own, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $post_id, $date ) )->save( $user_id, 'attending' );
		}

		$rsvp = new Rsvp( $post_id, $date );

		// Another request raises the date's capacity; this one's cache still says 1.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = '2' WHERE post_id = %d AND meta_key = %s",
				$own,
				'gatherpress_capacity'
			)
		);

		$this->assertSame( 1, $rsvp->check_waiting_list(), 'Failed to assert the raised capacity is read.' );
		$this->assertSame( 2, Utility::get_hidden_property( $rsvp, 'capacity' ) );

		// Without a date, the event's own capacity.
		update_post_meta( $post_id, 'gatherpress_capacity', 7 );

		$this->assertSame(
			7,
			Utility::invoke_hidden_method( new Rsvp( $post_id ), 'fresh_capacity' ),
			"Failed to assert the event's capacity."
		);
		$this->assertSame(
			7,
			Utility::invoke_hidden_method( new Rsvp( $post_id, '20990105T190000' ), 'fresh_capacity' ),
			"Failed to assert a date without its own capacity has the event's."
		);
	}

	/**
	 * An RSVP counts from the capacity saved once it holds the lock, not as read before waiting for it.
	 *
	 * @since TBD
	 *
	 * @covers ::save
	 * @covers ::process_locked
	 * @covers ::fresh_capacity
	 *
	 * @return void
	 */
	public function test_rsvp_reads_the_capacity_once_locked(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 0 );
		( new Rsvp( $post_id ) )->save( $this->factory()->user->create(), 'attending' );

		$rsvp = new Rsvp( $post_id );

		// The organizer sets one seat while this RSVP waits for the lock.
		$this->set_stored_capacity( $post_id, 1 );

		$this->assertSame(
			'waiting_list',
			$rsvp->save( $this->factory()->user->create(), 'attending' )['status'],
			'Failed to assert the capacity saved meanwhile is read.'
		);
	}

	/**
	 * For an event without dates, filling the waiting list counts from the capacity saved now.
	 *
	 * @since TBD
	 *
	 * @covers ::check_waiting_list
	 * @covers ::fresh_capacity
	 *
	 * @return void
	 */
	public function test_one_off_waiting_list_reads_the_capacity_under_the_lock(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $post_id ) )->save( $user_id, 'attending' );
		}

		$rsvp = new Rsvp( $post_id );

		$this->set_stored_capacity( $post_id, 2 );

		$this->assertNull( Utility::get_hidden_property( $rsvp, 'recurrence_id' ), 'An event without dates.' );
		$this->assertSame( 1, $rsvp->check_waiting_list(), 'Failed to assert the raised capacity is read.' );
	}

	/**
	 * Removing an attendee moves the next person up in the same request.
	 *
	 * @since TBD
	 *
	 * @covers ::process_locked
	 *
	 * @return void
	 */
	public function test_removal_moves_the_waiting_list_up(): void {
		list( $post_id, $users ) = $this->create_full_event( 3 );

		$response = ( new Rsvp( $post_id ) )->save( $users[0], 'no_status' );

		$this->assertSame( Rsvp::DEFAULT_SAVE_RESPONSE, $response, 'A removal still answers with no RSVP.' );
		$this->assertNull( ( new Rsvp( $post_id ) )->get( $users[0] ), 'The attendee is removed.' );
		$this->assertSame(
			array( 'attending', 'waiting_list' ),
			$this->get_statuses( $post_id, array( $users[1], $users[2] ) ),
			'Only the first person waiting takes the free place.'
		);
	}

	/**
	 * Removing someone who is waiting frees no place, so no one moves up.
	 *
	 * @since TBD
	 *
	 * @covers ::process_locked
	 *
	 * @return void
	 */
	public function test_removal_from_the_waiting_list_moves_no_one_up(): void {
		list( $post_id, $users ) = $this->create_full_event( 3 );

		( new Rsvp( $post_id ) )->save( $users[1], 'no_status' );

		$this->assertSame(
			array( 'attending', 'waiting_list' ),
			$this->get_statuses( $post_id, array( $users[0], $users[2] ) )
		);
	}

	/**
	 * A save that fails doesn't touch the waiting list.
	 *
	 * @since TBD
	 *
	 * @covers ::process_locked
	 *
	 * @return void
	 */
	public function test_failed_save_leaves_the_waiting_list(): void {
		list( $post_id, $users ) = $this->create_full_event( 2 );

		// A place is free, so a check of the waiting list would fill it.
		$this->set_stored_capacity( $post_id, 2 );
		$fail = static fn(): WP_Error => new WP_Error( 'failed' );
		add_filter( 'wp_update_comment_data', $fail );

		$response = ( new Rsvp( $post_id ) )->save( $users[0], 'not_attending' );

		remove_filter( 'wp_update_comment_data', $fail );

		$this->assertSame( Rsvp::DEFAULT_SAVE_RESPONSE, $response, 'The save failed.' );
		$this->assertSame( array( 'waiting_list' ), $this->get_statuses( $post_id, array( $users[1] ) ) );
	}

	/**
	 * The capacity check counts the guests the guest limit allows, not the guests asked for.
	 *
	 * @since TBD
	 *
	 * @covers ::constrain_rsvp_intent
	 *
	 * @return void
	 */
	public function test_capacity_check_counts_the_allowed_guests(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 3 );
		update_post_meta( $post_id, 'gatherpress_guest_limit', 1 );
		( new Rsvp( $post_id ) )->save( $this->factory()->user->create(), 'attending' );

		$saved = ( new Rsvp( $post_id ) )->save( $this->factory()->user->create(), 'attending', 0, 2 );

		$this->assertSame( 'attending', $saved['status'], 'Failed to assert a party that fits attends.' );
		$this->assertSame( 1, $saved['guests'] );
	}

	/**
	 * A published repeating event every Monday at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @return int The event's post ID.
	 */
	protected function repeating_event(): int {
		$post_id = $this->factory()->post->create(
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

		return $post_id;
	}

	/**
	 * A date of a repeating event past the date index's horizon, other than its first, takes no RSVPs yet.
	 *
	 * @since TBD
	 *
	 * @covers ::is_enabled
	 * @covers ::is_past_horizon
	 * @covers ::occurrence
	 * @covers ::process
	 *
	 * @return void
	 */
	public function test_refuses_a_date_past_the_horizon(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$single  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$user_id = $this->factory()->user->create();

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
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );

		$first = new Rsvp( $post_id, '20990105T190000' );

		$this->assertFalse(
			Utility::invoke_hidden_method( $first, 'is_past_horizon' ),
			'The first date of a series is in the index, however far ahead.'
		);
		$this->assertTrue( $first->is_enabled() );
		$this->assertTrue( ( new Rsvp( $post_id ) )->is_enabled(), 'As it is on the event\'s own page.' );
		$this->assertSame( 'attending', $first->save( $user_id, 'attending' )['status'] );

		$rsvp = new Rsvp( $post_id, '20990112T190000' );

		$this->assertTrue( Utility::invoke_hidden_method( $rsvp, 'is_past_horizon' ) );
		$this->assertFalse( $rsvp->is_enabled(), 'The index holds no occurrence for the date yet.' );
		$this->assertSame( 'no_status', $rsvp->save( $user_id, 'attending' )['status'], 'So nothing is saved.' );
		$this->assertSame( array(), $rsvp->responses()['all']['records'] ?? array() );

		$this->assertNull( Utility::invoke_hidden_method( new Rsvp( $single ), 'occurrence' ) );
		$this->assertFalse(
			Utility::invoke_hidden_method( new Rsvp( $single ), 'is_past_horizon' ),
			'An event whose RSVPs aren\'t kept per date has no horizon to pass.'
		);
		$this->assertTrue( ( new Rsvp( $single ) )->is_enabled() );

		$this->extend_index_horizon();

		$rsvp = new Rsvp( $post_id, '20990112T190000' );

		$this->assertFalse( Utility::invoke_hidden_method( $rsvp, 'is_past_horizon' ) );
		$this->assertTrue( $rsvp->is_enabled(), 'Once the horizon reaches the date, it takes RSVPs.' );
		$this->assertSame( 'attending', $rsvp->save( $user_id, 'attending' )['status'] );
	}

	/**
	 * Whether a date takes RSVPs, and open RSVPs, follows its own settings, set or not.
	 *
	 * @since TBD
	 *
	 * @covers ::is_enabled
	 * @covers ::allows_open_rsvp
	 * @covers ::date_meta_exists
	 * @covers ::on_date
	 *
	 * @return void
	 */
	public function test_reads_the_dates_own_rsvp_switches(): void {
		$this->extend_index_horizon();

		$post_id = $this->factory()->post->create(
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
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		// Seeded on creation; left unset here so the event follows the mode.
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		$override_id = Date_Overrides::get_instance()->save( $post_id, '20990112T190000' );

		$this->assertIsInt( $override_id );
		update_post_meta( $override_id, 'gatherpress_enable_rsvp', 1 );
		update_post_meta( $override_id, 'gatherpress_enable_open_rsvp', 0 );
		Current_Occurrence::get_instance()->clear( $post_id );

		$own   = new Rsvp( $post_id, '20990112T190000' );
		$other = new Rsvp( $post_id, '20990105T190000' );

		$this->assertTrue( $own->is_enabled(), "Failed to assert the date's own RSVPs on, in a default-off mode." );
		$this->assertFalse( $other->is_enabled(), "A date that sets nothing has the mode's default." );
		$this->assertFalse( $own->allows_open_rsvp(), "The date's own open RSVPs off." );
		$this->assertTrue( $other->allows_open_rsvp(), 'Open RSVPs default on.' );

		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 1 );
		update_post_meta( $override_id, 'gatherpress_enable_rsvp', 0 );
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		$this->assertFalse( $own->is_enabled(), "The date's own RSVPs off, though the event's are on." );
		$this->assertTrue( $other->is_enabled() );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'No date is left set.' );
	}

	/**
	 * Asserts that the prior fully-qualified class name `GatherPress\Core\Rsvp` continues
	 * to resolve to the current class `GatherPress\Core\Rsvp\Rsvp` via the alias map in
	 * `includes/core/register-class-aliases.php`. Removing the alias entry would silently
	 * break external consumers (other plugins, theme code) that reference the prior FQN —
	 * this test fails loudly first.
	 *
	 * @return void
	 */
	public function test_prior_fqn_resolves_to_current_class(): void {
		$prior_fqn = 'GatherPress\\Core\\Rsvp';

		$this->assertTrue(
			class_exists( $prior_fqn ),
			'The prior fully-qualified class name should resolve via the alias map.'
		);

		$reflection = new ReflectionClass( $prior_fqn );
		$this->assertSame(
			Rsvp::class,
			$reflection->getName(),
			'The prior FQN should resolve to the current Rsvp class.'
		);

		// Read a class constant through the prior FQN to confirm runtime usability.
		$this->assertSame( Rsvp::COMMENT_TYPE, constant( $prior_fqn . '::COMMENT_TYPE' ) );
	}

	/**
	 * Asserts that the class constants are correctly defined.
	 *
	 * @return void
	 */
	public function test_constants(): void {
		$this->assertSame( 'gatherpress-rsvp', Rsvp::SUPPORT );
	}

	/**
	 * Coverage for get method.
	 *
	 * @covers ::get
	 *
	 * @return void
	 */
	public function test_get(): void {
		$post    = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp    = new Rsvp( $post->ID );
		$user_id = $this->factory->user->create();
		$status  = 'attending';

		$this->assertEmpty( $rsvp->get( 0 ) );
		$this->assertEquals( 0, $rsvp->get( $user_id )['comment_id'] );

		$rsvp->save( $user_id, $status );

		$data = $rsvp->get( $user_id );

		$this->assertSame( $post->ID, intval( $data['post_id'] ) );
		$this->assertSame( $user_id, intval( $data['user_id'] ) );
		$this->assertSame( $status, $data['status'] );
		$this->assertIsInt( strtotime( $data['timestamp'] ) );
		$this->assertNotEmpty( $data['comment_id'] );
	}

	/**
	 * Coverage for save method.
	 *
	 * @covers ::save
	 * @covers ::__construct
	 */
	public function test_save(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp    = new Rsvp( $post_id );
		$user_id = $this->factory->user->create();
		$status  = 'attending';

		$this->assertSame( $status, $rsvp->save( $user_id, $status )['status'], 'Failed to assert user is attending.' );

		$status = 'not_attending';

		$this->assertSame(
			$status,
			$rsvp->save( $user_id, $status )['status'],
			'Failed to assert user is not attending.'
		);

		$this->assertSame(
			'no_status',
			$rsvp->save( 0, $status )['status'],
			'Failed to assert no_status due to invalid user ID.'
		);

		$status = 'invalid_status';

		$this->assertSame(
			'no_status',
			$rsvp->save( $user_id, $status )['status'],
			'Failed to assert no_status due to invalid status.'
		);

		$rsvp = new Rsvp( $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$this->set_capacity( $rsvp, 1 );

		$user_1_id = $this->factory->user->create();
		$user_2_id = $this->factory->user->create();
		$status    = 'attending';

		$this->assertSame(
			'attending',
			$rsvp->save( $user_1_id, $status )['status'],
			'Failed to assert that user 1 is attending.'
		);
		$this->assertSame(
			'waiting_list',
			$rsvp->save( $user_2_id, $status )['status'],
			'Failed to assert that user 2 is on waiting list.'
		);

		$user_1_id = $this->factory->user->create();

		// Enable anonymous RSVP for this test.
		update_post_meta( $post->ID, 'gatherpress_enable_anonymous_rsvp', true );

		// Anonymous not_attending should preserve the record.
		$this->assertSame(
			'waiting_list',
			$rsvp->save( $user_1_id, 'attending', 1 )['status'],
			'Failed to assert that user 1 is on waiting list.'
		);
		$this->assertSame(
			'not_attending',
			$rsvp->save( $user_1_id, 'not_attending', 1 )['status'],
			'Failed to assert that user 1 is not_attending.'
		);

		$user_2_id = $this->factory->user->create();

		$this->assertSame(
			'no_status',
			$rsvp->save( $user_2_id, 'no_status' )['status'],
			'Failed to assert that user 2 is no_status.'
		);

		$limit_post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		update_post_meta( $limit_post_id, 'gatherpress_guest_limit', 2 );

		$rsvp      = new Rsvp( $limit_post_id );
		$user_1_id = $this->factory->user->create();
		$this->assertSame(
			2,
			$rsvp->save( $user_1_id, 'attending', 0, 3 )['guests'],
			'Failed to assert that user 1 can only bring 2 guests at most.'
		);

		// Simulate a failed comment update. Blanking every query via the
		// `query` filter also breaks the reads inside save(), leaving
		// wpdb serving stale rows from the previous statement — fail the
		// write precisely instead.
		$force_failure = static function () {
			return new WP_Error( 'simulated', 'Simulated update failure.' );
		};
		add_filter( 'wp_update_comment_data', $force_failure );

		$result   = $rsvp->save( $user_1_id, 'attending' );
		$expected = array(
			'comment_id' => 0,
			'post_id'    => 0,
			'user_id'    => 0,
			'timestamp'  => '0000-00-00 00:00:00',
			'status'     => 'no_status',
			'guests'     => 0,
			'anonymous'  => 0,
		);

		$this->assertEquals( $expected, $result );

		remove_filter( 'wp_update_comment_data', $force_failure );
	}

	/**
	 * Test check waiting list with no attendees.
	 *
	 * @since  0.34.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_with_no_attendees(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );

		$this->assertEquals(
			0,
			$rsvp->check_waiting_list(),
			'Should return 0 when there are no attendees'
		);
	}

	/**
	 * Test check waiting list with unlimited attendance.
	 *
	 * @since  0.34.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_with_unlimited_attendance(): void {
		$event_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp      = new Rsvp( $event_id );
		$user_1_id = $this->factory->user->create();
		$user_2_id = $this->factory->user->create();
		$user_3_id = $this->factory->user->create();

		$this->set_capacity( $rsvp, 1 );

		// Fill the one spot.
		$rsvp->save( $user_1_id, 'attending' );

		// These should go to waiting list.
		$rsvp->save( $user_2_id, 'attending' );
		$rsvp->save( $user_3_id, 'attending' );

		// Now remove the limit.
		$this->set_capacity( $rsvp, 0 );

		$this->assertEquals(
			2,
			$rsvp->check_waiting_list(),
			'Should move all waiting list members to attending when no limit'
		);
	}

	/**
	 * Test check waiting list when the free spots outnumber the waiting list.
	 *
	 * The promotion loop walked one index per free spot, so a waiting list
	 * shorter than the number of open spots ran off the end of the array.
	 *
	 * @since  0.36.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_with_more_spots_than_waiting(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );
		$user_id  = $this->factory->user->create();

		$this->set_capacity( $rsvp, 10 );

		// Saving runs the promotion sweep itself, which is where the overrun
		// used to raise a TypeError rather than returning.
		$rsvp->save( $user_id, 'waiting_list' );

		$this->assertSame(
			'attending',
			$rsvp->get( $user_id )['status'],
			'The waiting member should have moved to attending'
		);

		$this->assertEquals(
			0,
			$rsvp->check_waiting_list(),
			'Should report nothing left to promote once the queue is empty'
		);
	}

	/**
	 * Test check waiting list fills every free spot.
	 *
	 * The loop compared its index against the shrinking spot count, so it
	 * stopped early and left seats empty with people still waiting.
	 *
	 * @since  0.36.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_fills_every_free_spot(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );
		$user_ids = array();

		$this->set_capacity( $rsvp, 1 );

		// Five people queue up behind a single seat.
		for ( $i = 0; $i < 5; $i++ ) {
			$user_ids[] = $this->factory->user->create();
		}

		foreach ( $user_ids as $user_id ) {
			$rsvp->save( $user_id, 'waiting_list' );
		}

		// Widen the event to three seats, one of which the first promotion took.
		$this->set_capacity( $rsvp, 3 );

		$this->assertEquals(
			2,
			$rsvp->check_waiting_list(),
			'Should fill both remaining spots rather than stopping early'
		);

		$this->assertSame(
			'attending',
			$rsvp->get( $user_ids[2] )['status'],
			'The third in line should have taken the last free spot'
		);

		$this->assertSame(
			'waiting_list',
			$rsvp->get( $user_ids[3] )['status'],
			'The fourth in line should still be waiting'
		);
	}

	/**
	 * Test check waiting list with limited attendance.
	 *
	 * @since  0.34.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_with_limited_attendance(): void {
		$event_id  = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp      = new Rsvp( $event_id );
		$user_1_id = $this->factory->user->create();
		$user_2_id = $this->factory->user->create();

		$this->set_capacity( $rsvp, 1 );

		$rsvp->save( $user_1_id, 'waiting_list' );
		$rsvp->save( $user_2_id, 'waiting_list' );

		$this->assertEquals(
			0,
			$rsvp->check_waiting_list(),
			'Should not move anyone to attending when limit is 1'
		);

		$this->assertSame(
			'attending',
			$rsvp->get( $user_1_id )['status'],
			'First user should have moved to attending'
		);

		$this->assertSame(
			'waiting_list',
			$rsvp->get( $user_2_id )['status'],
			'Second user should remain on waiting list'
		);
	}

	/**
	 * Test that an Open RSVP (email-keyed, userId 0) attendee is promoted off the waiting list.
	 *
	 * Regression for #1771: the promotion loop previously passed the record's
	 * userId straight to save(), which is 0 for non-logged-in Open RSVP
	 * attendees, so save() hit its empty-identifier guard and the promotion
	 * was silently dropped.
	 *
	 * @since  0.34.0
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_promotes_open_rsvp_attendee(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );
		$email    = 'open-rsvp-attendee@example.com';

		$this->set_capacity( $rsvp, 1 );

		// Fill the single spot with a logged-in user, then add an email-keyed
		// Open RSVP attendee who lands on the waiting list.
		$rsvp->save( $this->factory->user->create(), 'attending' );
		$rsvp->save( $email, 'attending' );

		$this->assertSame(
			'waiting_list',
			$rsvp->get( $email )['status'],
			'Open RSVP attendee should start on the waiting list'
		);

		// Open the event up and run the promotion sweep.
		$this->set_capacity( $rsvp, 0 );

		$this->assertSame(
			1,
			$rsvp->check_waiting_list(),
			'Should promote the email-keyed Open RSVP attendee'
		);

		$this->assertSame(
			'attending',
			$rsvp->get( $email )['status'],
			'Open RSVP attendee should be moved to attending'
		);
	}

	/**
	 * Coverage for attending_limit_reached method.
	 *
	 * @covers ::attending_limit_reached
	 *
	 * @return void
	 */
	public function test_attending_limit_reached(): void {
		$rsvp = new Rsvp( $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ) );

		$this->set_capacity( $rsvp, 1 );

		$user_id = $this->factory->user->create();

		$current_response = $rsvp->process(
			new Intent(
				new Data(
					new Identity( Identity_Type::WP_USER_ID, $user_id ),
					Status::WAITING_LIST
				),
				Provider_Registry::get_instance()->get( 'user' ),
			)
		);

		// The free spot promotes the waiting list RSVP, so read it again.
		$current_response = $rsvp->find( $user_id );

		$this->assertSame(
			Status::ATTENDING,
			$current_response->data->status,
			'Failed to assert the RSVP was promoted.'
		);
		$this->assertFalse(
			$rsvp->attending_limit_reached( $current_response ),
			'Failed to assert that limit has not been reached.'
		);

		$rsvp->save( $user_id, 'attending' );

		$current_response = $rsvp->find( $user_id );

		$this->assertTrue(
			$rsvp->attending_limit_reached( $current_response, 1 ),
			'Failed to assert that limit has been reached.'
		);

		$this->set_capacity( $rsvp, 0 );

		$this->assertFalse(
			$rsvp->attending_limit_reached( $current_response, 1 ),
			'Failed to assert that limit has not been reached.'
		);

		$this->set_capacity( $rsvp, 1 );

		$this->assertFalse(
			$rsvp->attending_limit_reached( $current_response ),
			'Failed to assert that limit has not been reached.'
		);
	}

	/**
	 * Listing the attendees builds the settings tree at most once, and still sorts organizers first.
	 *
	 * @since TBD
	 *
	 * @covers ::responses
	 * @covers ::sort_by_role
	 *
	 * @return void
	 */
	public function test_responses_read_the_roles_once(): void {
		$post_id   = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp      = new Rsvp( $post_id );
		$users     = $this->factory->user->create_many( 6 );
		$organizer = array( array( 'id' => $users[4] ) );
		$builds    = 0;

		foreach ( $users as $user_id ) {
			$rsvp->save( $user_id, 'attending' );
		}

		update_option( 'gatherpress_settings', array( 'organizer' => wp_json_encode( $organizer ) ) );
		Utility::set_and_get_hidden_property( Roles::get_instance(), 'user_roles', array() );
		Cache::delete( $post_id );
		add_filter(
			'gatherpress_sub_pages',
			static function ( array $sub_pages ) use ( &$builds ): array {
				++$builds;

				return $sub_pages;
			}
		);

		$records = $rsvp->responses()['attending']['records'];

		$this->assertSame( 1, $builds, 'Failed to assert the settings are read once for the list.' );
		$this->assertCount( 6, $records );
		$this->assertSame( $users[4], $records[0]['user_id'], 'Failed to assert the organizer is first.' );
		$this->assertSame( 'Organizer', $records[0]['role'] );
		$this->assertSame( 'Member', $records[1]['role'] );

		delete_option( 'gatherpress_settings' );
	}

	/**
	 * Coverages for responses method.
	 *
	 * @covers ::responses
	 * @covers ::sort_by_role
	 *
	 * @return void
	 */
	public function test_responses(): void {
		$post      = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp      = new Rsvp( $post->ID );
		$user_id_1 = $this->factory->user->create();
		$user_id_2 = $this->factory->user->create();

		$rsvp->save( $user_id_1, 'attending' );
		$rsvp->save( $user_id_2, 'not_attending' );

		$responses = $rsvp->responses();

		$this->assertEquals( 2, $responses['all']['count'], 'Failed to assert that count is 2.' );
		$this->assertEquals(
			$user_id_1,
			$responses['attending']['records'][0]['user_id'],
			'Failed to assert user ID matches.'
		);
		$this->assertEquals(
			$user_id_2,
			$responses['not_attending']['records'][0]['user_id'],
			'Failed to assert user ID matches.'
		);

		wp_delete_user( $user_id_2 );

		// User will remain while cached until it expires.
		Cache::delete( $post->ID );

		$responses = $rsvp->responses();

		$this->assertEmpty(
			$responses['not_attending']['records'],
			'Failed not_attending responses are empty after $user_id_2 was deleted.'
		);

		$post      = $this->mock->post(
			array(
				'post_type' => 'post',
			)
		)->get();
		$rsvp      = new Rsvp( $post->ID );
		$responses = $rsvp->responses();

		$this->assertEmpty(
			$responses['all']['records'],
			'Failed to assert all responses empty with non-event post type.'
		);
		$this->assertEquals( 0, $responses['all']['count'], 'Failed to assert count is 0 with non-event post type.' );

		$this->mock->user( 'subscriber' );

		$post      = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_enable_anonymous_rsvp' => true,
				),
			)
		)->get();
		$rsvp      = new Rsvp( $post->ID );
		$user_id_3 = $this->factory->user->create();

		$rsvp->save( $user_id_3, 'attending', 1 );

		$responses = $rsvp->responses();

		$this->assertEquals(
			0,
			$responses['all']['records'][0]['id'],
			'Failed to assert user ID matches 0.'
		);
		$this->assertEquals(
			0,
			$responses['attending']['records'][0]['id'],
			'Failed to assert user ID matches 0.'
		);
		$this->assertEmpty(
			$responses['all']['records'][0]['profile'],
			'Failed to assert profile is empty.'
		);
		$this->assertEmpty(
			$responses['attending']['records'][0]['profile'],
			'Failed to assert profile is empty.'
		);
		$this->assertSame(
			'Anonymous',
			$responses['all']['records'][0]['name'],
			'Failed to assert user display name is Anonymous.'
		);
		$this->assertSame(
			'Anonymous',
			$responses['attending']['records'][0]['name'],
			'Failed to assert user display name is Anonymous.'
		);
	}

	/**
	 * Coverage for sort_by_timestamp method.
	 *
	 * @covers ::sort_by_timestamp
	 *
	 * @return void
	 */
	public function test_sort_by_timestamp(): void {
		$post  = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp  = new Rsvp( $post->ID );
		$newer = array( 'timestamp' => '2023-05-11 08:30:00' );
		$older = array( 'timestamp' => '2022-05-11 08:30:00' );

		$this->assertSame(
			-1,
			$rsvp->sort_by_timestamp( $older, $newer ),
			'Failed to assert that it returns a negative number while the first response\'s timestamp is earlier.'
		);

		$this->assertSame(
			1,
			$rsvp->sort_by_timestamp( $newer, $older ),
			'Failed to assert that it returns a positive number while the second response\'s timestamp is earlier.'
		);

		$this->assertSame(
			0,
			$rsvp->sort_by_timestamp( $newer, $newer ),
			'Failed to assert that it returns 0 while both response\'s timestamps are equal.'
		);
	}

	/**
	 * Test get method with email identifier.
	 *
	 * @covers ::get
	 * @covers ::__construct
	 */
	public function test_get_with_email(): void {
		$post  = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp  = new Rsvp( $post->ID );
		$email = 'test@example.com';

		// Get RSVP by email (should return empty before save).
		$data = $rsvp->get( $email );
		$this->assertEquals( 0, $data['comment_id'] );

		// Save RSVP with email.
		$rsvp->save( $email, 'attending' );

		// Get RSVP by email (should return the RSVP).
		$data = $rsvp->get( $email );

		$this->assertSame( $post->ID, intval( $data['post_id'] ) );
		$this->assertSame( 'attending', $data['status'] );
		$this->assertNotEmpty( $data['comment_id'] );
	}

	/**
	 * Test save method returns default data when RSVP is disabled for the event.
	 *
	 * @covers ::save
	 */
	public function test_save_rsvp_disabled(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		// Set rsvp_mode to per_event_enabled so that per-event disabling is respected.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		// Explicitly disable RSVP for this event.
		update_post_meta( $post->ID, 'gatherpress_enable_rsvp', 0 );

		$rsvp    = new Rsvp( $post->ID );
		$user_id = $this->factory->user->create();
		$result  = $rsvp->save( $user_id, 'attending' );

		$this->assertSame( 0, $result['post_id'], 'Should return default data when RSVP is disabled.' );
		$this->assertSame( 'no_status', $result['status'], 'Should return no_status when RSVP is disabled.' );

		// Restore the setting for other tests.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Coverage for is_enabled method.
	 *
	 * @covers ::is_enabled
	 *
	 * @return void
	 */
	public function test_is_enabled(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Returns false when mode is per_event_enabled and meta is '0'.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '0' );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return false when mode is per_event_enabled and meta is 0.'
		);

		// Returns false when mode is per_event_disabled and meta is '0'.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return false when mode is per_event_disabled and meta is 0.'
		);

		// Returns true when mode is per_event_enabled and meta is '1'.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '1' );
		$this->assertTrue(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return true when mode is per_event_enabled and meta is 1.'
		);

		// Returns true when mode is per_event_enabled and meta is '' (never set).
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );
		$this->assertTrue(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return true when mode is per_event_enabled and meta is empty (never set).'
		);

		// Returns false when mode is per_event_disabled and meta is '' (never set).
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return false when mode is per_event_disabled and meta is empty (never set).'
		);

		// Returns true when mode is enabled and meta is '0'.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', '0' );
		$this->assertTrue(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return true when mode is enabled regardless of meta.'
		);

		// Returns false when mode is disabled regardless of meta.
		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return false when mode is disabled regardless of meta.'
		);

		// Restore default setting.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Coverage for is_enabled method on a post type without RSVP support.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::is_enabled
	 *
	 * @return void
	 */
	public function test_is_enabled_without_rsvp_support(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );

		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->is_enabled(),
			'Should return false for a post type that does not support gatherpress-rsvp.'
		);
	}

	/**
	 * Test save method with email identifier.
	 *
	 * @covers ::save
	 * @covers ::__construct
	 */
	public function test_save_with_email(): void {
		$post  = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp  = new Rsvp( $post->ID );
		$email = 'rsvp@example.com';

		$data = $rsvp->save( $email, 'attending', 0, 0 );

		$this->assertSame( $post->ID, intval( $data['post_id'] ) );
		$this->assertSame( 'attending', $data['status'] );
		$this->assertNotEmpty( $data['comment_id'] );

		// Verify email was stored.
		$comment = get_comment( $data['comment_id'] );
		$this->assertEquals( $email, $comment->comment_author_email );
	}

	/**
	 * Test that anonymous RSVP is preserved when changing to not_attending.
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_anonymous_not_deleted_on_not_attending(): void {
		$post  = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
				'post_meta' => array(
					'gatherpress_enable_anonymous_rsvp' => true,
				),
			)
		)->get();
		$rsvp  = new Rsvp( $post->ID );
		$email = 'anonymous@example.com';

		// Save an attending RSVP with anonymous flag.
		$data = $rsvp->save( $email, 'attending', 1 );
		$this->assertSame( 'attending', $data['status'], 'Failed to assert anonymous user is attending.' );

		$comment_id = $data['comment_id'];

		// Change RSVP to not_attending. The record should be preserved.
		$data = $rsvp->save( $email, 'not_attending', 1 );

		$this->assertSame(
			'not_attending',
			$data['status'],
			'Failed to assert anonymous user is not_attending.'
		);
		$this->assertNotEmpty(
			$data['comment_id'],
			'Failed to assert comment was preserved for anonymous user.'
		);

		// Verify the comment still exists.
		$comment = get_comment( $comment_id );
		$this->assertNotNull( $comment, 'Failed to assert comment still exists after not_attending.' );
	}

	/**
	 * Test that save() runs wp_filter_comment so WordPress-native
	 * privacy filters like pre_comment_user_ip and pre_comment_user_agent
	 * are honored on inserted RSVPs.
	 *
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_applies_comment_privacy_filters(): void {
		$post    = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();
		$rsvp    = new Rsvp( $post->ID );
		$user_id = $this->factory->user->create();

		$_SERVER['REMOTE_ADDR']     = '203.0.113.42';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (test browser)';

		$redact_ip    = static function () {
			return '127.0.0.1';
		};
		$redact_agent = static function () {
			return '';
		};
		add_filter( 'pre_comment_user_ip', $redact_ip );
		add_filter( 'pre_comment_user_agent', $redact_agent );

		try {
			$data = $rsvp->save( $user_id, 'attending' );

			$this->assertSame( 'attending', $data['status'] );

			$comment = get_comment( $data['comment_id'] );
			$this->assertSame( '127.0.0.1', $comment->comment_author_IP );
			$this->assertSame( '', $comment->comment_agent );
		} finally {
			remove_filter( 'pre_comment_user_ip', $redact_ip );
			remove_filter( 'pre_comment_user_agent', $redact_agent );
			unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] );
		}
	}

	/**
	 * Test check_waiting_list when not enough people on waiting list.
	 *
	 * @covers ::check_waiting_list
	 * @covers ::responses
	 * @covers ::__construct
	 */
	public function test_check_waiting_list_insufficient_waiting(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		// Set attendance limit.
		update_post_meta( $post->ID, 'gatherpress_enable_attendance_limit', 1 );
		update_post_meta( $post->ID, 'gatherpress_capacity', 3 );

		$rsvp = new Rsvp( $post->ID );

		// Add 3 attending users.
		$user1 = $this->factory->user->create();
		$user2 = $this->factory->user->create();
		$user3 = $this->factory->user->create();

		$rsvp->save( $user1, 'attending' );
		$rsvp->save( $user2, 'attending' );
		$rsvp->save( $user3, 'attending' );

		// Add 1 person to waiting list.
		$user4 = $this->factory->user->create();
		$rsvp->save( $user4, 'waiting_list' );

		// Remove one attending person, creating 2 open spots.
		$rsvp->save( $user1, 'not_attending' );

		// Check waiting list - should only move 1 person (user4) since only 1 on waiting list.
		$rsvp->check_waiting_list();

		// Verify user4 moved to attending.
		$data = $rsvp->get( $user4 );
		$this->assertEquals( 'attending', $data['status'] );

		// Verify only 3 attending (user2, user3, user4).
		$responses = $rsvp->responses();
		$this->assertEquals( 3, $responses['attending']['count'] );
	}

	/**
	 * Coverage for initialize_enabled method.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_writes_meta_in_enabled_mode(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Clear any meta set by the wp_after_insert_post hook during post creation.
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		// Default mode is enabled; calling the method should write 1.
		( new Rsvp( $post_id ) )->initialize_enabled();

		$this->assertSame(
			'1',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Meta should be written as 1 in enabled mode when not previously set.'
		);
	}

	/**
	 * Coverage for initialize_enabled method.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_does_not_overwrite_existing_meta(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Pre-set meta to 0 (RSVP disabled for this event).
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', 0 );

		// Default mode is enabled; method should not overwrite the existing value.
		( new Rsvp( $post_id ) )->initialize_enabled();

		$this->assertSame(
			'0',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Existing meta value should not be overwritten.'
		);
	}

	/**
	 * Coverage for initialize_enabled method.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	/**
	 * Coverage for initialize_enabled method.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_skips_non_rsvp_post_type(): void {
		// Use a standard post type that does not support gatherpress-rsvp.
		$post_id = $this->factory->post->create( array( 'post_type' => 'post' ) );

		( new Rsvp( $post_id ) )->initialize_enabled();

		// Meta should remain unset since the post type is not an RSVP-capable event.
		$this->assertSame(
			'',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Meta should not be written for post types that do not support gatherpress-rsvp.'
		);
	}

	/**
	 * Coverage for initialize_enabled method in per_event_enabled mode.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_writes_meta_in_per_event_enabled_mode(): void {
		// Switch to per_event_enabled mode BEFORE creating the post so the hook does not write meta.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_enabled' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Clear meta set by the wp_after_insert_post hook during post creation.
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		( new Rsvp( $post_id ) )->initialize_enabled();

		// per_event_enabled default is enabled, so meta should be written as 1.
		$this->assertSame(
			'1',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Meta should be written as 1 in per_event_enabled mode when not previously set.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Coverage for initialize_enabled method in per_event_disabled mode.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_writes_meta_in_per_event_disabled_mode(): void {
		// Switch to per_event_disabled mode BEFORE creating the post so the hook does not write meta.
		Settings::get_instance()->set( 'rsvp_mode', 'per_event_disabled' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Clear meta set by the wp_after_insert_post hook during post creation.
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		( new Rsvp( $post_id ) )->initialize_enabled();

		// per_event_disabled default is disabled, so meta should be written as 0.
		$this->assertSame(
			'0',
			get_post_meta( $post_id, 'gatherpress_enable_rsvp', true ),
			'Meta should be written as 0 in per_event_disabled mode when not previously set.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Coverage for initialize_enabled method in disabled mode.
	 *
	 * @covers ::initialize_enabled
	 *
	 * @return void
	 */
	public function test_initialize_enabled_skips_disabled_mode(): void {
		// Switch to disabled mode BEFORE creating the post.
		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Clear any meta that may have been set during post creation.
		delete_post_meta( $post_id, 'gatherpress_enable_rsvp' );

		( new Rsvp( $post_id ) )->initialize_enabled();

		// Disabled mode writes no meta. Its registered default would hide that from get_post_meta().
		$this->assertFalse(
			metadata_exists( 'post', $post_id, 'gatherpress_enable_rsvp' ),
			'Meta should not be written when mode is disabled.'
		);

		// Restore setting.
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
	}

	/**
	 * Coverage for allows_open_rsvp method.
	 *
	 * @covers ::allows_open_rsvp
	 *
	 * @return void
	 */
	public function test_allows_open_rsvp(): void {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// Sitewide disabled returns false regardless of per-event meta.
		Settings::get_instance()->set( 'enable_open_rsvp', false );
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 1 );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->allows_open_rsvp(),
			'Should return false when sitewide enable_open_rsvp is false, even with per-event meta enabled.'
		);

		// Sitewide enabled and meta not set defaults to true.
		Settings::get_instance()->set( 'enable_open_rsvp', true );
		delete_post_meta( $post_id, 'gatherpress_enable_open_rsvp' );
		$this->assertTrue(
			( new Rsvp( $post_id ) )->allows_open_rsvp(),
			'Should return true when sitewide is enabled and per-event meta is not set.'
		);

		// Sitewide enabled and per-event meta explicitly enabled returns true.
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 1 );
		$this->assertTrue(
			( new Rsvp( $post_id ) )->allows_open_rsvp(),
			'Should return true when sitewide is enabled and per-event meta is explicitly enabled.'
		);

		// Sitewide enabled and per-event meta explicitly disabled returns false.
		update_post_meta( $post_id, 'gatherpress_enable_open_rsvp', 0 );
		$this->assertFalse(
			( new Rsvp( $post_id ) )->allows_open_rsvp(),
			'Should return false when sitewide is enabled but per-event meta is explicitly disabled.'
		);

		// Restore the sitewide setting for other tests.
		Settings::get_instance()->set( 'enable_open_rsvp', true );
	}

	/**
	 * Identifier resolution: an unrecognized identifier yields null from
	 * get() and find(); email and user-ID identifiers resolve through
	 * their providers and round-trip a saved response.
	 *
	 * @covers ::get
	 * @covers ::find
	 * @covers ::resolve_identity
	 * @covers ::resolve_provider
	 *
	 * @return void
	 */
	public function test_get_and_find_resolve_identifiers(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );

		$this->assertNull( $rsvp->get( 'not-an-email-or-id' ), 'Unresolvable identifiers yield null.' );
		$this->assertNull( $rsvp->find( 'not-an-email-or-id' ) );
		$this->assertNull( $rsvp->get( 'unknown@example.test' ), 'A valid email with no response yields null.' );

		$user_id = $this->factory->user->create();
		$rsvp->save( $user_id, 'attending' );

		$row = $rsvp->get( $user_id );
		$this->assertSame( 'attending', $row['status'] );

		$state = $rsvp->find( $user_id );
		$this->assertInstanceOf( State::class, $state );
		$this->assertSame( Status::ATTENDING, $state->data->status );
	}

	/**
	 * The save pipeline clamps guests to the event's guest limit and
	 * forces anonymity off unless the event enables anonymous RSVPs.
	 *
	 * @covers ::save
	 * @covers ::process
	 * @covers ::constrain_rsvp_intent
	 *
	 * @return void
	 */
	public function test_save_constrains_guests_and_anonymity(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		update_post_meta( $event_id, 'gatherpress_guest_limit', 3 );

		$rsvp = new Rsvp( $event_id );

		$constrained = $rsvp->save( $this->factory->user->create(), 'attending', 1, 5 );

		$this->assertSame( 'attending', $constrained['status'] );
		$this->assertSame( 3, $constrained['guests'], 'Guests clamp to the event limit.' );
		$this->assertFalse( $constrained['anonymous'], 'Anonymity is off while the event disallows it.' );

		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', true );

		$anonymous = $rsvp->save( $this->factory->user->create(), 'attending', 1 );

		$this->assertTrue( (bool) $anonymous['anonymous'], 'Anonymity persists once the event allows it.' );
	}

	/**
	 * When the attending limit is already reached, a first-time attending
	 * request lands on the waiting list with zero guests — and an explicit
	 * waiting-list request always drops its guests.
	 *
	 * @covers ::process
	 * @covers ::constrain_rsvp_intent
	 *
	 * @return void
	 */
	public function test_save_routes_to_waiting_list_when_limit_reached(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		$first  = ( new Rsvp( $event_id ) )->save( $this->factory->user->create(), 'attending' );
		$second = ( new Rsvp( $event_id ) )->save( $this->factory->user->create(), 'attending', 0, 2 );

		$this->assertSame( 'attending', $first['status'] );
		$this->assertSame( 'waiting_list', $second['status'], 'A full event routes newcomers to the waiting list.' );
		$this->assertSame( 2, $second['guests'], 'Redirected responders keep their party size for later promotion.' );

		$explicit = ( new Rsvp( $event_id ) )->save( $this->factory->user->create(), 'waiting_list', 0, 3 );

		$this->assertSame( 'waiting_list', $explicit['status'] );
		$this->assertSame( 0, $explicit['guests'] );
	}

	/**
	 * An already-attending responder re-saving into a full event keeps
	 * their prior guest count instead of growing it.
	 *
	 * @covers ::constrain_rsvp_intent
	 *
	 * @return void
	 */
	public function test_save_keeps_prior_guests_when_full(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// The limit counts the whole party: responder plus guests. A
		// limit of 4 admits one responder with two guests, and is then
		// exceeded the moment they ask to grow the party.
		update_post_meta( $event_id, 'gatherpress_capacity', 4 );
		update_post_meta( $event_id, 'gatherpress_guest_limit', 5 );

		$user_id = $this->factory->user->create();

		$initial = ( new Rsvp( $event_id ) )->save( $user_id, 'attending', 0, 2 );
		$this->assertSame( 'attending', $initial['status'] );

		$resave = ( new Rsvp( $event_id ) )->save( $user_id, 'attending', 0, 4 );

		$this->assertSame( 'attending', $resave['status'], 'An attending responder stays attending.' );
		$this->assertSame( 2, $resave['guests'], 'A full event freezes the prior guest count.' );
	}

	/**
	 * Freeing a spot promotes the earliest waiting-list responder.
	 *
	 * @covers ::process
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_promotes_on_freed_spot(): void {
		$promotions = array();
		add_action(
			'gatherpress_rsvp_waiting_list_promoted',
			static function ( int $post_id, State $state ) use ( &$promotions ): void {
				$promotions[] = array( $post_id, $state );
			},
			10,
			2
		);

		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );

		$attendee_id = $this->factory->user->create();
		$waiter_id   = $this->factory->user->create();

		( new Rsvp( $event_id ) )->save( $attendee_id, 'attending' );
		( new Rsvp( $event_id ) )->save( $waiter_id, 'attending' );

		$this->assertSame(
			'waiting_list',
			( new Rsvp( $event_id ) )->get( $waiter_id )['status'],
			'The second responder starts on the waiting list.'
		);

		( new Rsvp( $event_id ) )->save( $attendee_id, 'not_attending' );

		$this->assertSame(
			'attending',
			( new Rsvp( $event_id ) )->get( $waiter_id )['status'],
			'Freeing a spot promotes the waiting-list responder.'
		);
		$this->assertCount( 1, $promotions, 'A successful promotion fires one notification action.' );
		$this->assertSame( $event_id, $promotions[0][0] );
		$this->assertInstanceOf( State::class, $promotions[0][1] );
		$this->assertTrue( $promotions[0][1]->is_attending() );
		$this->assertSame( $waiter_id, (int) $promotions[0][1]->data->identity->value );
	}

	/**
	 * A second responses() call within the cache TTL returns the cached
	 * array without rebuilding.
	 *
	 * @covers ::responses
	 *
	 * @return void
	 */
	public function test_responses_returns_cached_array(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		( new Rsvp( $event_id ) )->save( $this->factory->user->create(), 'attending' );

		$rsvp  = new Rsvp( $event_id );
		$first = $rsvp->responses();

		$this->assertSame( 1, $first['attending']['count'] );
		$this->assertArrayHasKey(
			'commentId',
			$first['attending']['records'][0],
			'Records keep the camelCase contract the blocks consume.'
		);
		$this->assertArrayHasKey( 'userId', $first['attending']['records'][0] );
		$this->assertSame( $first, $rsvp->responses(), 'The cached array is served on repeat calls.' );
	}

	/**
	 * A privileged viewer sees unredacted records but never populates the
	 * capability-agnostic cache, so an anonymous caller can only ever read the
	 * redacted public variant.
	 *
	 * @covers ::responses
	 *
	 * @return void
	 */
	public function test_responses_skips_cache_for_privileged_viewers(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', true );

		$user_id = $this->factory->user->create();
		( new Rsvp( $event_id ) )->save( $user_id, 'attending', 1 );

		// A privileged viewer resolves the real identity behind the anonymous
		// RSVP, and must not write that unredacted record to the shared cache.
		$admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		Cache::delete( $event_id );
		$privileged = ( new Rsvp( $event_id ) )->responses();

		$this->assertTrue(
			$privileged['attending']['records'][0]['anonymous'],
			'The RSVP is still flagged anonymous.'
		);
		$this->assertNotSame(
			__( 'Anonymous', 'gatherpress' ),
			$privileged['attending']['records'][0]['name'],
			'A privileged viewer sees the real identity behind an anonymous RSVP.'
		);
		$this->assertNull(
			Cache::get( $event_id ),
			'A privileged viewer must not populate the capability-agnostic cache.'
		);

		// An unprivileged viewer sees the redacted record and does populate the
		// cache, but only ever with that public variant.
		wp_set_current_user( 0 );
		$public = ( new Rsvp( $event_id ) )->responses();

		$this->assertSame(
			__( 'Anonymous', 'gatherpress' ),
			$public['attending']['records'][0]['name'],
			'An anonymous RSVP is redacted for an unprivileged viewer.'
		);

		$cached = Cache::get( $event_id );
		$this->assertIsArray( $cached, 'The public variant is cached for reuse.' );
		$this->assertSame(
			__( 'Anonymous', 'gatherpress' ),
			$cached['attending']['records'][0]['name'],
			'Only the redacted variant is ever stored in the cache.'
		);
	}

	/**
	 * An anonymous RSVP made by email is listed for a visitor without anything that says whose it is.
	 *
	 * @since TBD
	 *
	 * @covers ::responses
	 *
	 * @return void
	 */
	public function test_responses_hide_who_made_an_anonymous_email_rsvp(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$email    = 'ann@example.test';

		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', true );
		wp_set_current_user( 0 );

		$saved = ( new Rsvp( $event_id ) )->save( $email, 'attending', 1 );

		// With a name too, as the RSVP form stores one.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->comments,
			array( 'comment_author' => 'Ann Onymous' ),
			array( 'comment_ID' => $saved['comment_id'] )
		);
		clean_comment_cache( $saved['comment_id'] );
		Cache::delete( $event_id );

		$responses = ( new Rsvp( $event_id ) )->responses();
		$record    = $responses['attending']['records'][0];

		$this->assertSame( 1, $responses['attending']['count'] );
		$this->assertSame( 'Anonymous', $record['name'] );
		$this->assertSame( 0, $record['identifier'] );
		$this->assertSame( 0, $record['user_id'] );

		// What the visitor gets, and what is cached for the next one.
		foreach ( array( $responses, Cache::get( $event_id ) ) as $shown ) {
			$json = (string) wp_json_encode( $shown, JSON_UNESCAPED_SLASHES );

			$this->assertStringContainsString( 'Anonymous', $json );

			foreach ( array( 'Ann Onymous', $email, md5( $email ), hash( 'sha256', $email ) ) as $secret ) {
				$this->assertStringNotContainsString( $secret, $json );
			}
		}
	}

	/**
	 * An anonymous RSVP made by email moves off the waiting list in a visitor's request.
	 *
	 * @since TBD
	 *
	 * @covers ::check_waiting_list
	 *
	 * @return void
	 */
	public function test_check_waiting_list_promotes_an_anonymous_email_rsvp(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );
		$email    = 'ann@example.test';

		update_post_meta( $event_id, 'gatherpress_enable_anonymous_rsvp', true );
		$this->set_capacity( $rsvp, 1 );
		$rsvp->save( $this->factory->user->create(), 'attending' );

		wp_set_current_user( 0 );

		$this->assertSame( 'waiting_list', $rsvp->save( $email, 'attending', 1 )['status'] );

		$this->set_capacity( $rsvp, 2 );

		$this->assertSame( 1, $rsvp->check_waiting_list() );
		$this->assertSame( 'attending', $rsvp->get( $email )['status'] );
	}

	/**
	 * Process refuses invalid events, a removal round-trips to the
	 * default response, and providers only resolve for user and email
	 * identity types.
	 *
	 * @covers ::process
	 * @covers ::save
	 * @covers ::resolve_provider
	 *
	 * @return void
	 */
	public function test_process_degenerate_paths(): void {
		$user_id = $this->factory->user->create();
		$intent  = new Intent(
			new Data( new Identity( Identity_Type::WP_USER_ID, $user_id ), Status::ATTENDING ),
			new User()
		);

		$this->assertNull(
			( new Rsvp( 0 ) )->process( $intent ),
			'An invalid event never processes.'
		);

		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp     = new Rsvp( $event_id );

		$rsvp->save( $user_id, 'attending' );
		$removed = $rsvp->save( $user_id, 'no_status' );

		$this->assertSame(
			'no_status',
			$removed['status'],
			'Removing a response returns the default no_status shape.'
		);
		$this->assertNull( $rsvp->get( $user_id ), 'The response no longer resolves after removal.' );

		$url_identity = new Identity( Identity_Type::URL, 'https://example.test/responder' );

		$this->assertNull(
			Utility::invoke_hidden_method( $rsvp, 'resolve_provider', array( $url_identity ) ),
			'Only user and email identities resolve to core providers.'
		);
	}

	/**
	 * An identity that no registered provider handles records nothing and hands
	 * back the default save response.
	 *
	 * @since 0.36.0
	 * @covers ::save
	 *
	 * @return void
	 */
	public function test_save_returns_default_when_no_provider_handles_identity(): void {
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id  = $this->factory->user->create();
		$registry = Provider_Registry::get_instance();
		$restore  = Utility::get_hidden_property( $registry, 'providers' );

		// Rsvp snapshots the registry when it is constructed, so blanking the
		// user provider first leaves an identity that resolves to no provider.
		Utility::set_and_get_hidden_property(
			$registry,
			'providers',
			array_merge( $restore, array( 'user' => null ) )
		);

		$rsvp = new Rsvp( $event_id );

		Utility::set_and_get_hidden_property( $registry, 'providers', $restore );

		$response = $rsvp->save( $user_id, 'attending' );

		$this->assertSame(
			'no_status',
			$response['status'],
			'An identity without a provider returns the default save response.'
		);
		$this->assertSame(
			0,
			$response['comment_id'],
			'No response is recorded for an identity without a provider.'
		);
		$this->assertNull(
			$rsvp->get( $user_id ),
			'Nothing is stored for an identity without a provider.'
		);
	}

	/**
	 * Tests Rsvp::is_comment_type with different comment types, nonexistent IDs, and comment objects.
	 *
	 * @covers ::is_comment_type
	 *
	 * @return void
	 */
	public function test_is_comment_type(): void {
		$post_id = $this->factory->post->create();

		$rsvp_comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$regular_comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'comment',
			)
		);

		$rsvp_comment = get_comment( $rsvp_comment_id );

		$this->assertTrue( Rsvp::is_comment_type( $rsvp_comment_id ) );
		$this->assertTrue( Rsvp::is_comment_type( $rsvp_comment ) );
		$this->assertFalse( Rsvp::is_comment_type( $regular_comment_id ) );
		$this->assertFalse( Rsvp::is_comment_type( 0 ) );
		$this->assertFalse( Rsvp::is_comment_type( 999999 ) );
		$this->assertFalse( Rsvp::is_comment_type( -1 ) );

		// 0 must not resolve to the global comment even if one is set.
		$GLOBALS['comment'] = $rsvp_comment; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertFalse( Rsvp::is_comment_type( 0 ) );
		unset( $GLOBALS['comment'] );
	}

	/**
	 * Coverage for enforce_capacity.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity(): void {
		$post_id = $this->create_event_with_attendee( 2 );

		$fits = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $fits ),
			'Failed to assert an RSVP within capacity stays attending.'
		);

		$over = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $over ),
			'Failed to assert an RSVP over capacity moves.'
		);
		$this->assertTrue(
			is_object_in_term( $over, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert the RSVP is on the waiting list.'
		);
	}

	/**
	 * An approval counts from the capacity saved once it holds the lock, not as read before waiting for it.
	 *
	 * @since TBD
	 *
	 * @covers ::enforce_capacity
	 * @covers ::enforce_capacity_locked
	 * @covers ::fresh_capacity
	 *
	 * @return void
	 */
	public function test_approval_reads_the_capacity_once_locked(): void {
		$post_id  = $this->create_event_with_attendee( 2 );
		$approved = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		$rsvp     = new Rsvp( $post_id );

		// The organizer lowers the capacity to one seat while this approval waits for the lock.
		$this->set_stored_capacity( $post_id, 1 );

		$this->assertTrue( $rsvp->enforce_capacity( $approved ), 'Failed to assert the lowered capacity is read.' );

		$over = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		$rsvp = new Rsvp( $post_id );

		$this->set_stored_capacity( $post_id, 0 );

		$this->assertFalse( $rsvp->enforce_capacity( $over ), 'Failed to assert an unlimited capacity moves no one.' );

		// Read as unlimited when built, then set to one seat while the approval waits.
		$rsvp = new Rsvp( $post_id );

		$this->assertSame( 0, Utility::get_hidden_property( $rsvp, 'capacity' ) );
		$this->set_stored_capacity( $post_id, 1 );

		$this->assertTrue( $rsvp->enforce_capacity( $over ), 'Failed to assert a limit set meanwhile is read.' );
	}

	/**
	 * Coverage for enforce_capacity counting guests.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_counts_guests(): void {
		$post_id    = $this->create_event_with_attendee( 2 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		update_comment_meta( $comment_id, 'gatherpress_rsvp_guests', 1 );

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert guests count toward capacity.'
		);
	}

	/**
	 * Coverage for enforce_capacity reading fresh responses over a stale cache.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_ignores_stale_cache(): void {
		$post_id = $this->create_event_with_attendee( 1 );

		// Caches the responses before the new RSVP is approved.
		( new Rsvp( $post_id ) )->responses();

		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert the check reads fresh responses.'
		);
	}

	/**
	 * Coverage for enforce_capacity counting an anonymous RSVP for a visitor.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_counts_anonymous_rsvps(): void {
		wp_set_current_user( 0 );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		$anonymous = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		update_comment_meta( $anonymous, Rsvp::ANONYMOUS_META_KEY, 1 );

		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert an anonymous RSVP counts toward capacity.'
		);
	}

	/**
	 * Coverage for enforce_capacity leaving a pending RSVP alone.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_skips_pending_rsvp(): void {
		$post_id    = $this->create_event_with_attendee( 1 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '0' );

		$this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert a pending RSVP is left alone.'
		);
		$this->assertTrue(
			is_object_in_term( $comment_id, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert a pending RSVP stays attending.'
		);
	}

	/**
	 * Coverage for enforce_capacity leaving RSVPs alone when there is nothing to check.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_skips(): void {
		$post_id       = $this->create_event_with_attendee( 1 );
		$not_attending = $this->create_rsvp( $post_id, Status::NOT_ATTENDING, '1' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $not_attending ),
			'Failed to assert a not attending RSVP is left alone.'
		);

		delete_post_meta( $post_id, 'gatherpress_capacity' );

		$attending = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $attending ),
			'Failed to assert an event without a capacity is left alone.'
		);
	}

	/**
	 * Coverage for the helpers that run while holding the event's lock.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity_locked
	 * @covers ::promote_waiting_list
	 * @covers ::process_locked
	 *
	 * @return void
	 */
	public function test_locked_helpers(): void {
		$post_id = $this->create_event_with_attendee( 1 );
		$rsvp    = new Rsvp( $post_id );
		$over    = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertTrue(
			Utility::invoke_hidden_method( $rsvp, 'enforce_capacity_locked', array( $over ) ),
			'Failed to assert the locked check moves an RSVP over capacity.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $rsvp, 'enforce_capacity_locked', array( $over ) ),
			'Failed to assert the locked check leaves a waiting list RSVP alone.'
		);
		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert nobody is promoted on a full event.'
		);

		$user_id = $this->factory->user->create();
		$state   = Utility::invoke_hidden_method(
			$rsvp,
			'process_locked',
			array(
				new Intent(
					new Data( new Identity( Identity_Type::WP_USER_ID, $user_id ), Status::ATTENDING ),
					Provider_Registry::get_instance()->get( 'user' )
				),
			)
		);

		$this->assertSame(
			Status::WAITING_LIST,
			$state->data->status,
			'Failed to assert a new RSVP on a full event goes on the waiting list.'
		);
	}

	/**
	 * Coverage for promote_waiting_list in each case.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::promote_waiting_list
	 *
	 * @return void
	 */
	public function test_promote_waiting_list(): void {
		$post_id = $this->create_event_with_attendee( 2 );
		$rsvp    = new Rsvp( $post_id );

		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert nobody is promoted from an empty waiting list.'
		);

		$first  = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1' );
		$second = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1' );

		$this->assertSame(
			1,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert one RSVP fills the one free spot.'
		);
		$this->assertTrue(
			is_object_in_term( $first, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert the first RSVP on the waiting list is promoted.'
		);

		$this->set_capacity( $rsvp, 0 );

		$this->assertSame(
			1,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert everyone is promoted without a capacity.'
		);
		$this->assertTrue(
			is_object_in_term( $second, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert the rest of the waiting list is promoted.'
		);
	}

	/**
	 * Coverage for process_locked when the save removes the RSVP.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_locked
	 *
	 * @return void
	 */
	public function test_process_locked_without_saved_state(): void {
		$rsvp    = new Rsvp( $this->create_event_with_attendee( 2 ) );
		$user_id = $this->factory->user->create();

		$rsvp->save( $user_id, Status::ATTENDING->value );

		$this->assertNull(
			Utility::invoke_hidden_method(
				$rsvp,
				'process_locked',
				array(
					new Intent(
						new Data( new Identity( Identity_Type::WP_USER_ID, $user_id ), Status::NO_STATUS ),
						Provider_Registry::get_instance()->get( 'user' )
					),
				)
			),
			'Failed to assert no state is returned when the RSVP is removed.'
		);
	}

	/**
	 * Coverage for enforce_capacity when the lock is not granted.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::enforce_capacity
	 * @covers ::move_to_waiting_list
	 * @covers ::fresh_capacity
	 *
	 * @return void
	 */
	public function test_enforce_capacity_without_lock(): void {
		$post_id    = $this->create_event_with_attendee( 5 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		add_filter(
			'query',
			static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' ) ? 'SELECT 0' : $query
		);

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert the RSVP moves when the count cannot be checked.'
		);
		$this->assertTrue(
			is_object_in_term( $comment_id, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert the RSVP waits rather than risk overbooking.'
		);

		$not_attending = $this->create_rsvp( $post_id, Status::NOT_ATTENDING, '1' );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $not_attending ),
			'Failed to assert a not attending RSVP is left alone without the lock.'
		);

		$unlimited = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		update_post_meta( $post_id, 'gatherpress_capacity', 0 );

		$this->assertFalse(
			( new Rsvp( $post_id ) )->enforce_capacity( $unlimited ),
			'Failed to assert an RSVP without a limit stays attending without the lock.'
		);
		$this->assertTrue(
			is_object_in_term( $not_attending, Status::TAXONOMY, Status::NOT_ATTENDING->value ),
			'Failed to assert a not attending RSVP keeps its status.'
		);
	}

	/**
	 * Coverage for the fallback filling a free spot after it runs.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::fall_back_to_waiting_list
	 *
	 * @return void
	 */
	public function test_fall_back_to_waiting_list_fills_free_spot(): void {
		$post_id    = $this->create_event_with_attendee( 5 );
		$comment_id = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		$denied     = false;

		// Only the capacity check's lock is denied; the waiting list check gets one.
		add_filter(
			'query',
			static function ( string $query ) use ( &$denied ): string {
				if ( ! $denied && str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
					$denied = true;

					return 'SELECT 0';
				}

				return $query;
			}
		);

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $comment_id ),
			'Failed to assert the RSVP moved to the waiting list.'
		);
		$this->assertTrue(
			is_object_in_term( $comment_id, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert the waiting list check gives the free spot back.'
		);
	}

	/**
	 * The fallback leaves a draft's free spot until the event is published, and fills an ended event's.
	 *
	 * @since TBD
	 *
	 * @covers ::fall_back_to_waiting_list
	 *
	 * @return void
	 */
	public function test_fall_back_to_waiting_list_keeps_a_drafts_spot(): void {
		$draft  = $this->create_event_with_attendee( 5 );
		$ended  = $this->create_event_with_attendee( 5 );
		$denied = false;

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		( new Event( $ended ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-06 19:00:00',
				'datetime_end'   => '2020-01-06 21:00:00',
				'timezone'       => 'UTC',
			)
		);

		$on_draft = $this->create_rsvp( $draft, Status::ATTENDING, '1' );
		$on_ended = $this->create_rsvp( $ended, Status::ATTENDING, '1' );

		// Only each capacity check's lock is denied; a waiting list check gets one.
		add_filter(
			'query',
			static function ( string $query ) use ( &$denied ): string {
				if ( ! $denied && str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
					$denied = true;

					return 'SELECT 0';
				}

				return $query;
			}
		);

		$this->assertTrue( ( new Rsvp( $draft ) )->enforce_capacity( $on_draft ) );

		$denied = false;

		$this->assertTrue( ( new Rsvp( $ended ) )->enforce_capacity( $on_ended ) );
		$this->assertTrue(
			is_object_in_term( $on_draft, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert no one moves up on a draft.'
		);
		$this->assertTrue(
			is_object_in_term( $on_ended, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert an ended event gives the free spot back.'
		);

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);

		$this->assertTrue(
			is_object_in_term( $on_draft, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert publishing the draft fills the spot.'
		);
	}

	/**
	 * Coverage for count_attendees counting anonymous RSVPs and guests for a visitor.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::count_attendees
	 * @covers ::promote_waiting_list
	 *
	 * @return void
	 */
	public function test_count_attendees_includes_anonymous_rsvps(): void {
		wp_set_current_user( 0 );

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		$anonymous = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );
		update_comment_meta( $anonymous, Rsvp::ANONYMOUS_META_KEY, 1 );
		update_comment_meta( $anonymous, 'gatherpress_rsvp_guests', 1 );

		$waiting = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1', $this->factory->user->create() );
		$rsvp    = new Rsvp( $post_id );

		$this->assertSame(
			2,
			Utility::invoke_hidden_method( $rsvp, 'count_attendees' ),
			'Failed to assert an anonymous RSVP and its guest are counted.'
		);
		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert nobody is promoted into a seat an anonymous RSVP holds.'
		);
		$this->assertTrue(
			is_object_in_term( $waiting, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert the RSVP stays on the waiting list.'
		);
	}

	/**
	 * A negative guest count already in the database does not free up spots.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::count_attendees
	 * @covers ::enforce_capacity
	 * @covers ::promote_waiting_list
	 *
	 * @return void
	 */
	public function test_count_attendees_ignores_negative_guests(): void {
		$post_id  = $this->create_event_with_attendee( 2 );
		$negative = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		update_comment_meta( $negative, 'gatherpress_rsvp_guests', -1000 );

		$waiting = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1', $this->factory->user->create() );
		$rsvp    = new Rsvp( $post_id );

		$this->assertSame(
			2,
			Utility::invoke_hidden_method( $rsvp, 'count_attendees' ),
			'Failed to assert an RSVP with negative guests counts as one person.'
		);
		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $rsvp, 'promote_waiting_list' ),
			'Failed to assert nobody is promoted on a full event.'
		);
		$this->assertTrue(
			is_object_in_term( $waiting, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert the RSVP stays on the waiting list.'
		);

		$late = $this->create_rsvp( $post_id, Status::ATTENDING, '1' );

		$this->assertTrue(
			( new Rsvp( $post_id ) )->enforce_capacity( $late ),
			'Failed to assert a later RSVP moves to the waiting list.'
		);
	}

	/**
	 * Coverage for promote_waiting_list skipping a party that does not fit.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::promote_waiting_list
	 *
	 * @return void
	 */
	public function test_promote_waiting_list_skips_party_that_does_not_fit(): void {
		$post_id = $this->create_event_with_attendee( 2 );
		$party   = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1', $this->factory->user->create() );
		$single  = $this->create_rsvp( $post_id, Status::WAITING_LIST, '1', $this->factory->user->create() );

		update_comment_meta( $party, 'gatherpress_rsvp_guests', 1 );

		$this->assertSame(
			1,
			Utility::invoke_hidden_method( new Rsvp( $post_id ), 'promote_waiting_list' ),
			'Failed to assert only the RSVP that fits is promoted.'
		);
		$this->assertTrue(
			is_object_in_term( $party, Status::TAXONOMY, Status::WAITING_LIST->value ),
			'Failed to assert a party of two does not take the last seat.'
		);
		$this->assertTrue(
			is_object_in_term( $single, Status::TAXONOMY, Status::ATTENDING->value ),
			'Failed to assert the RSVP behind it takes the seat.'
		);
	}

	/**
	 * Creates an event with a capacity and one approved attendee.
	 *
	 * @since 0.37.0
	 *
	 * @param int $capacity The event capacity.
	 *
	 * @return int The event post ID.
	 */
	private function create_event_with_attendee( int $capacity ): int {
		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, 'gatherpress_capacity', $capacity );

		$this->create_rsvp( $post_id, Status::ATTENDING, '1', $this->factory->user->create() );

		return $post_id;
	}

	/**
	 * Creates an RSVP comment.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $post_id  The event post ID.
	 * @param Status $status   The RSVP status.
	 * @param string $approved The comment approval value.
	 * @param int    $user_id  The user ID, or 0 for someone without an account.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function create_rsvp( int $post_id, Status $status, string $approved, int $user_id = 0 ): int {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => $approved,
				'comment_author_email' => 'guest@example.org',
				'user_id'              => $user_id,
			)
		);

		wp_set_object_terms( $comment_id, $status->value, Status::TAXONOMY );

		return $comment_id;
	}

	/**
	 * Set an RSVP's capacity, where it is read both when built and under the lock.
	 *
	 * @since TBD
	 *
	 * @param Rsvp $rsvp     The RSVP.
	 * @param int  $capacity The capacity.
	 *
	 * @return void
	 */
	private function set_capacity( Rsvp $rsvp, int $capacity ): void {
		$post = Utility::get_hidden_property( $rsvp, 'post' );

		Utility::set_and_get_hidden_property( $rsvp, 'capacity', $capacity );
		update_post_meta( $post->ID, 'gatherpress_capacity', $capacity );
	}

	/**
	 * Store an event's capacity behind the meta cache, as another request would.
	 *
	 * @since TBD
	 *
	 * @param int $post_id  The event post ID.
	 * @param int $capacity The capacity.
	 *
	 * @return void
	 */
	private function set_stored_capacity( int $post_id, int $capacity ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %d WHERE post_id = %d AND meta_key = %s",
				$capacity,
				$post_id,
				'gatherpress_capacity'
			)
		);
	}

	/**
	 * A repeating event's date further ahead than its RSVP limit takes no RSVPs until that many days before it.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_at
	 * @covers ::opens_message
	 * @covers ::format_opens_at
	 * @covers ::is_enabled
	 *
	 * @return void
	 */
	public function test_opens_at_limits_how_far_ahead(): void {
		$post_id = $this->factory()->post->create(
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
		Settings::get_instance()->set( 'rsvp_mode', 'enabled' );
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		$date = '20990105T190000';

		$this->assertNull( ( new Rsvp( $post_id, $date ) )->opens_at(), 'No limit is set.' );
		$this->assertSame( '', ( new Rsvp( $post_id, $date ) )->opens_message() );
		$this->assertTrue( ( new Rsvp( $post_id, $date ) )->is_enabled() );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$rsvp = new Rsvp( $post_id, $date );

		$this->assertSame( '2098-12-06 00:00', $rsvp->opens_at()?->format( 'Y-m-d H:i' ), 'The day 30 days before.' );
		$this->assertSame( 'RSVPs for this date open on December 6, 2098.', $rsvp->opens_message() );
		$this->assertTrue( $rsvp->is_enabled(), 'RSVP is still enabled for the date.' );
		$this->assertNotNull(
			( new Rsvp( $post_id ) )->opens_at(),
			'As on the event\'s own page, which shows that date.'
		);

		$this->assertNull(
			( new Rsvp( $post_id, '20990106T190000' ) )->opens_at(),
			'A date the schedule doesn\'t have never opens.'
		);
	}

	/**
	 * An event that doesn't repeat opens for RSVPs its set time before it starts.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_at
	 * @covers ::opens_message
	 * @covers ::format_opens_at
	 *
	 * @return void
	 */
	public function test_opens_at_for_an_event_that_does_not_repeat(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$this->assertNull( ( new Rsvp( $post_id ) )->opens_at(), 'There is no start to count from.' );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$rsvp = new Rsvp( $post_id );

		$this->assertSame( '2098-12-06T00:00:00-05:00', $rsvp->opens_at()?->format( 'c' ), 'In its timezone.' );
		$this->assertSame( 'RSVPs open on December 6, 2098.', $rsvp->opens_message() );
		$this->assertSame( 'Dec 6, 2098', $rsvp->format_opens_at( 'M j, Y g:i a' ), 'RSVPs open with the day.' );
		$this->assertSame( '12:00 am', $rsvp->format_opens_at( 'g:i a' ), 'A time by itself stays.' );

		( new Event_Status( $post_id ) )->set( Event_Status::STATUS_CANCELED );

		$this->assertSame( '', ( new Rsvp( $post_id ) )->opens_message(), 'A canceled event never opens.' );

		Settings::get_instance()->set( 'rsvp_mode', 'disabled' );

		$this->assertNull( ( new Rsvp( $post_id ) )->opens_at(), 'Nor does one with RSVP disabled.' );
	}

	/**
	 * RSVPs open as the opening day begins, whatever time the event starts.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_at
	 *
	 * @return void
	 */
	public function test_opens_at_opens_for_the_whole_day(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$start   = new \DateTimeImmutable( '+7 days', new \DateTimeZone( 'UTC' ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d 23:59:59' ),
				'datetime_end'   => $start->modify( '+1 day' )->format( 'Y-m-d 23:59:59' ),
				'timezone'       => 'UTC',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '7*24' );

		$this->assertNull( ( new Rsvp( $post_id ) )->opens_at(), 'Open all day, 7 days before.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '5*24' );

		$this->assertNotNull( ( new Rsvp( $post_id ) )->opens_at() );
	}

	/**
	 * Before RSVPs open, someone with a place can change or cancel it, and nobody else can respond.
	 *
	 * @since TBD
	 *
	 * @covers ::process_locked
	 * @covers ::is_open_to
	 * @covers ::has_place
	 *
	 * @return void
	 */
	public function test_a_place_can_change_before_rsvps_open(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory()->user->create();
		$other   = $this->factory()->user->create();

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertTrue( ( new Rsvp( $post_id ) )->is_open_to( $other ), 'No limit is set.' );
		( new Rsvp( $post_id ) )->save( $user_id, 'attending' );
		update_post_meta( $post_id, 'gatherpress_guest_limit', 2 );
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		$rsvp = new Rsvp( $post_id );

		$this->assertTrue( $rsvp->is_open_to( $user_id ) );
		$this->assertFalse( $rsvp->is_open_to( $other ) );
		$this->assertSame( 1, $rsvp->responses()['attending']['count'], 'The attendee list stays.' );
		$this->assertSame( 0, $rsvp->save( $other, 'attending' )['comment_id'] );
		$this->assertNull( $rsvp->find( $other ), 'Nothing is saved.' );
		$this->assertSame( 2, $rsvp->save( $user_id, 'attending', 0, 2 )['guests'] );
		$this->assertSame( 'not_attending', $rsvp->save( $user_id, 'not_attending' )['status'] );
		$this->assertFalse( $rsvp->is_open_to( $user_id ), 'A canceled place is given up until RSVPs open.' );
		$this->assertFalse( Utility::invoke_hidden_method( $rsvp, 'has_place', array( null ) ) );
	}

	/**
	 * RSVPs that open hours before say the time too, in the viewer's timezone when they set one.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_at
	 * @covers ::opens_before
	 * @covers ::opens_message
	 * @covers ::format_opens_at
	 * @covers ::shows_timezone
	 *
	 * @return void
	 */
	public function test_opens_message_in_hours(): void {
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		$this->assertNull( Utility::invoke_hidden_method( new Rsvp( $post_id ), 'opens_before' ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*1' );

		$rsvp = new Rsvp( $post_id );

		$this->assertSame( 2, Utility::invoke_hidden_method( $rsvp, 'opens_before' )?->amount );
		$this->assertSame( '2099-01-05T17:00:00-05:00', $rsvp->opens_at()?->format( 'c' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $rsvp, 'shows_timezone' ) );
		$this->assertSame( 'RSVPs open on January 5, 2099 at 5:00 pm EST.', $rsvp->opens_message() );
		$this->assertSame( 'Jan 5 5:00 pm EST', $rsvp->format_opens_at( 'M j g:i a' ) );
		$this->assertSame( '5:00 pm -05:00', $rsvp->format_opens_at( 'g:i a P' ), 'It names its own timezone.' );
		$this->assertSame( 'Jan 5 at 5:00 pm EST', $rsvp->format_opens_at( 'M j \\a\\t g:i a' ) );
		$this->assertSame( 'January 5', $rsvp->format_opens_at( 'F j' ), 'A date alone has no timezone.' );

		update_post_meta( $post_id, 'gatherpress_show_timezone', 'never' );
		$this->assertSame( 'RSVPs open on January 5, 2099 at 5:00 pm.', $rsvp->opens_message() );
		delete_post_meta( $post_id, 'gatherpress_show_timezone' );

		add_filter( 'gatherpress_timezone', static fn(): string => 'Europe/London' );

		$this->assertSame( 'RSVPs open on January 5, 2099 at 10:00 pm GMT.', $rsvp->opens_message() );
	}

	/**
	 * The browser can add its own time under the Event Date block's rules.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_viewer_time
	 *
	 * @return void
	 */
	public function test_opens_viewer_time(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$rsvp    = new Rsvp( $post_id );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);

		Settings::get_instance()->set( 'show_viewer_timezone', true );

		$this->assertSame( array(), $rsvp->opens_viewer_time(), 'RSVPs are open.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*24' );
		$this->assertSame( array(), $rsvp->opens_viewer_time(), 'A whole day has no time.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '2*1' );
		$this->assertSame(
			array(
				'startGmt'      => '2099-01-05 22:00:00',
				'endGmt'        => '',
				'eventTimezone' => 'America/New_York',
				'singleFormat'  => '%s your time',
			),
			$rsvp->opens_viewer_time()
		);

		update_post_meta( $post_id, 'gatherpress_show_timezone', 'never' );
		$this->assertSame( array(), $rsvp->opens_viewer_time(), 'The time has no label.' );
		delete_post_meta( $post_id, 'gatherpress_show_timezone' );

		$user_id = $this->factory()->user->create();
		update_user_meta( $user_id, 'gatherpress_timezone', 'Europe/London' );
		wp_set_current_user( $user_id );
		$this->assertSame( array(), $rsvp->opens_viewer_time(), 'The message is already in their timezone.' );
		wp_set_current_user( 0 );

		Settings::get_instance()->set( 'show_viewer_timezone', false );
		$this->assertSame( array(), $rsvp->opens_viewer_time(), 'The site does not show it.' );
	}

	/**
	 * An opening that isn't an offset is stored as none.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_at
	 *
	 * @return void
	 */
	public function test_opens_before_meta_is_sanitized(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '99999999999999999999*24' );
		$this->assertSame( '999*24', get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, true ) );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, 'soon' );
		$this->assertSame( '', get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, true ) );
	}

	/**
	 * The site's default is stored on an event once, and never over the event's own.
	 *
	 * @since TBD
	 *
	 * @covers ::initialize_opens_before
	 *
	 * @return void
	 */
	public function test_initialize_opens_before(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other   = $this->factory()->post->create();

		( new Rsvp( $post_id ) )->initialize_opens_before();

		$this->assertFalse( metadata_exists( 'post', $post_id, Rsvp::OPENS_BEFORE_META ), 'No default opens at once.' );

		Settings::get_instance()->set( 'rsvp_opens_before', 2 );
		Settings::get_instance()->set( 'rsvp_opens_unit', '168' );
		( new Rsvp( $post_id ) )->initialize_opens_before();
		( new Rsvp( $other ) )->initialize_opens_before();

		$this->assertSame( array( '2*168' ), get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, false ) );
		$this->assertFalse( metadata_exists( 'post', $other, Rsvp::OPENS_BEFORE_META ), 'Only events store it.' );

		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '' );
		( new Rsvp( $post_id ) )->initialize_opens_before();

		$this->assertSame( array( '' ), get_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, false ) );
	}

	/**
	 * A site whose date format shows nothing still refuses RSVPs before they open.
	 *
	 * @since TBD
	 *
	 * @covers ::opens_message
	 *
	 * @return void
	 */
	public function test_opens_message_with_an_empty_date_format(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, '30*24' );

		foreach ( array( '', ' ' ) as $format ) {
			add_filter( 'gatherpress_date_format', static fn(): string => $format );
			$this->assertSame( 'RSVPs open on December 6, 2098.', ( new Rsvp( $post_id ) )->opens_message() );
		}
	}

	/**
	 * Creates an event with one place and an RSVP from each of several users, so all but the first wait.
	 *
	 * @since TBD
	 *
	 * @param int $count The number of users.
	 *
	 * @return array{0: int, 1: int[]} The event's post ID and the user IDs, in the order of their RSVPs.
	 */
	private function create_full_event( int $count ): array {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$users   = $this->factory()->user->create_many( $count );

		update_post_meta( $post_id, 'gatherpress_capacity', 1 );

		foreach ( $users as $user_id ) {
			( new Rsvp( $post_id ) )->save( $user_id, 'attending' );
		}

		return array( $post_id, $users );
	}

	/**
	 * Gets the stored RSVP status of each user.
	 *
	 * @since TBD
	 *
	 * @param int   $post_id The event's post ID.
	 * @param int[] $users   The user IDs.
	 *
	 * @return string[] The statuses, in the same order.
	 */
	private function get_statuses( int $post_id, array $users ): array {
		return array_map(
			static fn( int $user_id ): string => ( new Rsvp( $post_id ) )->get( $user_id )['status'],
			$users
		);
	}
}
