<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Removals.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Aliases;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Permalink;
use GatherPress\Core\Event\Occurrence\Removals;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Removals.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Removals
 */
class Test_Removals extends Base {

	/**
	 * A weekly rule row on Mondays at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields to change.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function row( array $changes = array() ): array {
		return array_merge(
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=WEEKLY',
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
			$changes
		);
	}

	/**
	 * A published series of one rule.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $changes Fields of the rule to change.
	 *
	 * @return int The post ID.
	 */
	private function series( array $changes = array() ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array( $this->row( $changes ) ) ) );
		$this->set_status( $post_id, 'publish' );

		return $post_id;
	}

	/**
	 * Give an event a status.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $status  The status.
	 *
	 * @return void
	 */
	private function set_status( int $post_id, string $status ): void {
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
	}

	/**
	 * Change a series' schedule from a date, and date the change's record.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id    The event post ID.
	 * @param string               $from       The change date, which the new rule starts on.
	 * @param array<string, mixed> $changes    Fields of the new rule.
	 * @param int                  $changed_at The time to give the record.
	 *
	 * @return void
	 */
	private function change( int $post_id, string $from, array $changes, int $changed_at ): void {
		$row = $this->row( array_merge( array( 'starts_on' => $from ), $changes ) );

		$this->assertTrue( ( new Event( $post_id ) )->rules()->change_from( $from, array( $row ) ) );

		$entries = get_post_meta( $post_id, Removals::META_KEY, true );

		if ( $entries ) {
			$entries[ count( $entries ) - 1 ]['changed_at'] = $changed_at;
			update_post_meta( $post_id, Removals::META_KEY, $entries );
		}
	}

	/**
	 * When a series' occurrence was removed.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The occurrence's key.
	 *
	 * @return int|null The time of the change, or null.
	 */
	private function removed( int $post_id, string $key ): ?int {
		return Removals::find( new Event( $post_id ), $key );
	}

	/**
	 * Each removed occurrence was removed by the latest change that lost it, whatever dates the changes apply from.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::find
	 * @covers ::removed_at
	 * @covers ::makes
	 * @covers ::changes
	 * @covers ::entries
	 *
	 * @return void
	 */
	public function test_find_the_change_that_removed_it(): void {
		$post_id = $this->series();

		$this->assertNull( $this->removed( $post_id, '20990126T190000' ), 'Nothing has changed.' );

		// Every other week from February 2, so the 9th goes. Then every four weeks from January 19, so the 26th goes.
		$this->change( $post_id, '2099-02-02', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ), 100 );
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4' ), 200 );

		$this->assertSame( 100, $this->removed( $post_id, '20990209T190000' ) );
		$this->assertSame( 200, $this->removed( $post_id, '20990126T190000' ), 'The first change kept it.' );
		$this->assertSame( 200, $this->removed( $post_id, '20990202T190000' ) );
		$this->assertSame( 100, $this->removed( $post_id, '21981008T190000' ), 'However far ahead.' );
		$this->assertNull( $this->removed( $post_id, '20990112T190000' ), 'Before both changes.' );
		$this->assertNull( $this->removed( $post_id, '20990216T190000' ), 'Still on the schedule.' );
		$this->assertNull( $this->removed( $post_id, '20990127T190000' ), 'Never on it.' );
		$this->assertNull( $this->removed( $post_id, 'soon' ) );

		// One that comes back isn't removed, until another change removes it.
		$this->change( $post_id, '2099-01-19', array(), 300 );
		$this->assertNull( $this->removed( $post_id, '20990126T190000' ) );

		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4' ), 400 );
		$this->assertSame( 400, $this->removed( $post_id, '20990126T190000' ) );
	}

	/**
	 * An occurrence that moved, with the schedule or on its own, was removed when its last date was.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 * @covers \GatherPress\Core\Event\Occurrence\Permalink::owner
	 *
	 * @return void
	 */
	public function test_find_a_moved_occurrence(): void {
		$post_id = $this->series();

		$this->change( $post_id, '2099-01-19', array( 'times' => array( '18:00' ) ), 100 );
		$this->assertNull( $this->removed( $post_id, '20990126T190000' ), 'It moved.' );

		$override = Occurrence_Overrides::get_instance()->save(
			$post_id,
			'20990209T180000',
			Occurrence_Overrides::STATUS
		);
		$moved    = Move::set(
			get_post( $override ),
			array(
				'start' => '2099-02-11 18:00:00',
				'end'   => '2099-02-11 19:00:00',
			)
		);

		$this->assertTrue( $moved );
		$this->assertNull( $this->removed( $post_id, '20990211T180000' ), 'It moved on its own.' );

		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'rrule' => 'FREQ=WEEKLY;INTERVAL=4',
				'times' => array( '18:00' ),
			),
			200
		);

		foreach ( array( '20990126T190000', '20990126T180000', '20990209T190000', '20990211T180000' ) as $key ) {
			$this->assertSame( 200, $this->removed( $post_id, $key ), $key );
		}
	}

	/**
	 * One of a day's occurrences was removed whatever happens to the others, then or later.
	 *
	 * @since TBD
	 *
	 * @covers ::removed_at
	 *
	 * @return void
	 */
	public function test_find_one_of_a_day(): void {
		$both    = array( 'times' => array( '14:00', '19:00' ) );
		$post_id = $this->series( $both );

		$this->change( $post_id, '2099-01-19', array( 'times' => array( '14:00' ) ), 100 );
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '15:00' ) ), 200 );

		$this->assertSame( 100, $this->removed( $post_id, '20990126T190000' ), 'Not undone by the later change.' );
		$this->assertNull( $this->removed( $post_id, '20990126T140000' ), 'It moved.' );

		$post_id = $this->series( $both );

		// The matinee, nearer to 15:00, is the one that moves.
		$this->change( $post_id, '2099-01-19', array( 'times' => array( '15:00' ) ), 100 );

		$this->assertNull( $this->removed( $post_id, '20990126T140000' ), 'It moved.' );
		$this->assertSame( 100, $this->removed( $post_id, '20990126T190000' ), 'Removed as the other moved.' );
	}

	/**
	 * Past the occurrences compared, one is only called removed when its day has none left, since it can have moved.
	 *
	 * @since TBD
	 *
	 * @covers ::removed_at
	 * @covers ::has_day
	 *
	 * @return void
	 */
	public function test_find_past_the_compared_occurrences(): void {
		$post_id = $this->series();
		$far     = '21980108T190000';

		$this->change( $post_id, '2099-01-19', array( 'times' => array( '20:00' ) ), 100 );

		$entries = get_post_meta( $post_id, Removals::META_KEY, true );

		$this->assertLessThan( $far, $entries[0]['through'] );
		$this->assertNull( $this->removed( $post_id, $far ), 'It has a new time.' );

		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'times'   => array( '20:00' ),
				'ends_on' => '2099-03-02',
			),
			200
		);
		$this->assertSame( 200, $this->removed( $post_id, '21980108T200000' ) );

		$has_day = static fn( string $day ): bool => Utility::invoke_hidden_method(
			new Removals(),
			'has_day',
			array( new Event( $post_id ), $day )
		);

		$this->assertTrue( $has_day( '20990126' ) );
		$this->assertFalse( $has_day( '20990127' ) );
		$this->assertFalse( $has_day( 'soon' ) );
	}

	/**
	 * An occurrence that has the date another one had moved to isn't removed with that one.
	 *
	 * @since TBD
	 *
	 * @covers ::removed_at
	 *
	 * @return void
	 */
	public function test_find_a_date_another_had(): void {
		$post_id = $this->series();

		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ), 100 );
		// January 26, removed, had moved to February 2, which the schedule has.
		update_post_meta( $post_id, Permalink::META_KEY, array( '20990202T190000' => '20990126T190000' ) );

		$this->assertSame( 100, $this->removed( $post_id, '20990126T190000' ) );
		$this->assertNull( $this->removed( $post_id, '20990202T190000' ) );
	}

	/**
	 * A date alone names any of the day's occurrences, or the day's all-day one.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 * @covers ::removed_on
	 *
	 * @return void
	 */
	public function test_find_by_date(): void {
		$post_id = $this->series( array( 'times' => array( '14:00', '19:00' ) ) );

		// The matinee of the 26th goes first, then the evening.
		$this->change( $post_id, '2099-01-19', array(), 100 );
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ), 200 );

		$this->assertSame( 100, $this->removed( $post_id, '20990126T140000' ) );
		$this->assertSame( 200, $this->removed( $post_id, '20990126' ), 'When the last of them went.' );
		$this->assertNull( $this->removed( $post_id, '20990127' ), 'A day without any.' );

		$changes = Utility::invoke_hidden_method( new Removals(), 'changes', array( $post_id ) );
		$on      = static fn( string $date ): ?int => Utility::invoke_hidden_method(
			new Removals(),
			'removed_on',
			array( new Event( $post_id ), new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ), $changes )
		);

		$this->assertSame( 200, $on( '2099-01-26' ) );
		$this->assertNull( $on( '2099-01-27' ) );

		$all_day = array(
			'is_all_day' => true,
			'times'      => array(),
			'duration'   => 1440,
		);
		$post_id = $this->series( $all_day );

		$this->change( $post_id, '2099-01-19', $all_day + array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ), 100 );
		$this->assertSame( 100, $this->removed( $post_id, '20990126' ) );
	}

	/**
	 * A change to a draft is recorded only once the event has a record.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::applies_to
	 *
	 * @return void
	 */
	public function test_record_drafts(): void {
		$post_id = $this->series();

		$this->set_status( $post_id, 'draft' );
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ), 100 );
		$this->assertSame( '', get_post_meta( $post_id, Removals::META_KEY, true ) );

		$this->set_status( $post_id, 'publish' );
		$this->change( $post_id, '2099-03-02', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4' ), 200 );
		$this->set_status( $post_id, 'draft' );
		$this->change( $post_id, '2099-01-19', array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=4' ), 300 );

		$this->assertSame( 300, $this->removed( $post_id, '20990202T190000' ) );

		// A move is recorded as one too, so it isn't taken for a removal.
		$this->change(
			$post_id,
			'2099-01-19',
			array(
				'rrule' => 'FREQ=WEEKLY;INTERVAL=4',
				'times' => array( '18:00' ),
			),
			400
		);
		$this->assertNull( $this->removed( $post_id, '20990216T190000' ) );
		$this->assertSame( '20990216T180000', Aliases::get_instance()->follow( $post_id, '20990216T190000' ) );
	}

	/**
	 * Rules that ended before a change aren't kept, nor a change that replaced none, and the oldest are forgotten.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::applies_to
	 *
	 * @return void
	 */
	public function test_record_what_was_replaced(): void {
		$post_id = $this->series();
		$ended   = Rule::from_meta( $this->row( array( 'ends_on' => '2099-01-12' ) ) );
		$current = Rule::from_meta( $this->row( array( 'starts_on' => '2099-01-19' ) ) );

		$this->assertTrue( Removals::record( $post_id, array(), null, null ), 'It starts to repeat.' );
		$this->assertTrue( Removals::record( $post_id, array( $ended ), '2099-01-19', null ) );
		$this->assertSame( '', get_post_meta( $post_id, Removals::META_KEY, true ) );

		$this->assertTrue( Removals::record( $post_id, array( $ended, $current ), '2099-01-19', null ) );

		$entries = get_post_meta( $post_id, Removals::META_KEY, true );

		$this->assertCount( 1, $entries );
		$this->assertSame( '2099-01-19', $entries[0]['from'] );
		$this->assertSame( array( $current->to_meta() ), $entries[0]['rules'] );
		$this->assertEqualsWithDelta( time(), $entries[0]['changed_at'], 5 );

		// A change of the whole schedule replaces every rule.
		$this->assertTrue( Removals::record( $post_id, array( $ended, $current ), null, null ) );
		$this->assertCount( 2, get_post_meta( $post_id, Removals::META_KEY, true )[1]['rules'] );

		update_post_meta( $post_id, Removals::META_KEY, array_fill( 0, Removals::LIMIT, $entries[0] ) );
		Removals::record( $post_id, array( $current ), '2099-02-02', null );

		$entries = get_post_meta( $post_id, Removals::META_KEY, true );

		$this->assertCount( Removals::LIMIT, $entries );
		$this->assertSame( '2099-02-02', end( $entries )['from'] );
	}

	/**
	 * A change that already failed isn't recorded, and one that can't be recorded is undone.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::applies_to
	 *
	 * @return void
	 */
	public function test_record_failures(): void {
		$post_id = $this->series();
		$rules   = ( new Event( $post_id ) )->rules()->all();
		$error   = new WP_Error( 'no' );
		$aliases = Aliases::get_instance();

		$this->assertFalse( $aliases->carry( false, $post_id, $rules, null ) );
		$this->assertSame( $error, $aliases->carry( $error, $post_id, $rules, null ) );
		$this->assertSame( '', get_post_meta( $post_id, Removals::META_KEY, true ) );

		$refuse = static fn( mixed $check, int $id, string $key ): mixed =>
			Removals::META_KEY === $key ? false : $check;

		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		$changed = ( new Event( $post_id ) )->rules()->change_from(
			'2099-01-19',
			array(
				$this->row(
					array(
						'starts_on' => '2099-01-19',
						'rrule'     => 'FREQ=WEEKLY;INTERVAL=2',
					)
				),
			)
		);
		remove_filter( 'update_post_metadata', $refuse );

		$this->assertSame( 'gatherpress_rules_not_carried', $changed->get_error_code() );
		$this->assertNotNull( ( new Event( $post_id ) )->occurrences()->find( '20990126T190000' ) );
	}

	/**
	 * Meta that isn't a record, as an import can leave, is passed over.
	 *
	 * @since TBD
	 *
	 * @covers ::entries
	 * @covers ::removed_at
	 * @covers ::makes
	 * @covers ::changes
	 *
	 * @return void
	 */
	public function test_unreadable_records(): void {
		$post_id = $this->series( array( 'rrule' => 'FREQ=WEEKLY;INTERVAL=2' ) );
		$rules   = array( $this->row() );
		$valid   = array(
			'changed_at' => 100,
			'from'       => null,
			'through'    => null,
			'rules'      => array( 'rule', $this->row() ),
		);

		update_post_meta( $post_id, Removals::META_KEY, 'text' );
		$this->assertNull( $this->removed( $post_id, '20990112T190000' ) );

		update_post_meta(
			$post_id,
			Removals::META_KEY,
			array(
				$valid,
				'text',
				array_merge( $valid, array( 'changed_at' => 'today' ) ),
				array_merge( $valid, array( 'from' => 5 ) ),
				array_merge( $valid, array( 'through' => 5 ) ),
				array_merge( $valid, array( 'rules' => 'rules' ) ),
				array(
					'changed_at' => 200,
					'rules'      => $rules,
				),
			)
		);
		$this->assertSame( 100, $this->removed( $post_id, '20990112T190000' ) );

		$makes = static fn( string $id ): bool => Utility::invoke_hidden_method(
			new Removals(),
			'makes',
			array( array( Rule::from_meta( $rules[0] ) ), $id )
		);

		$this->assertTrue( $makes( '20990112T190000' ) );
		$this->assertFalse( $makes( '20990113T190000' ) );
	}
}
