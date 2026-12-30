<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Permalink.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Permalink;
use GatherPress\Core\Event\Occurrence\Aliases;
use GatherPress\Core\Event\Occurrence\Comments;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Pages;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Permalink.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Permalink
 */
class Test_Permalink extends Base {

	use Move_Fixture;

	/**
	 * The occurrence the tests move.
	 *
	 * @since TBD
	 * @var string
	 */
	const SECOND = '20990112T190000';

	/**
	 * The recurrence ID of the occurrence a key names.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The key.
	 *
	 * @return string|null The recurrence ID, or null for none.
	 */
	private function named( int $post_id, string $key ): ?string {
		return ( new Permalink( new Event( $post_id ) ) )->find( $key )?->recurrence_id;
	}

	/**
	 * An occurrence's URL key.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The key.
	 */
	private function key( int $post_id, string $recurrence_id ): string {
		return ( new Permalink( new Event( $post_id ) ) )->key( $recurrence_id );
	}

	/**
	 * The recurrence ID a key names, or the key itself.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The key.
	 *
	 * @return string The recurrence ID.
	 */
	private function id( int $post_id, string $key ): string {
		return ( new Permalink( new Event( $post_id ) ) )->id( $key );
	}

	/**
	 * A moved occurrence's URL key is its new date, and each it had still names it.
	 *
	 * @since TBD
	 *
	 * @covers ::key
	 * @covers ::key_for
	 * @covers ::url
	 * @covers ::find
	 * @covers ::id
	 * @covers ::remember
	 * @covers ::remembered
	 * @covers \GatherPress\Core\Event\Occurrence\Move_Observer::compare
	 *
	 * @return void
	 */
	public function test_key_follows_each_move(): void {
		$post_id = $this->mondays();

		$this->assertSame( self::SECOND, $this->key( $post_id, self::SECOND ), 'It has not moved.' );
		$this->assertSame( self::SECOND, $this->named( $post_id, self::SECOND ) );
		$this->assertNull( $this->named( $post_id, '20990113T190000' ) );

		$this->move( $post_id, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );

		$this->assertSame( '20990113T190000', $this->key( $post_id, self::SECOND ) );
		$this->assertSame( '20990119T190000', $this->key( $post_id, '20990119T190000' ), 'The next one stays.' );
		$this->assertSame(
			Pages::url( 'https://example.org/?p=1', '20990113T190000' ),
			( new Permalink( new Event( $post_id ) ) )->url(
				'https://example.org/?p=1',
				( new Event( $post_id ) )->occurrences()->find( self::SECOND )
			)
		);

		// Again, and then back.
		$this->move( $post_id, self::SECOND, '2099-01-14 18:30:00', '2099-01-14 20:00:00' );
		$this->assertSame( '20990114T183000', $this->key( $post_id, self::SECOND ) );

		foreach ( array( 'moved', 'put back' ) as $state ) {
			foreach ( array( self::SECOND, '20990113T190000', '20990114T183000' ) as $key ) {
				$this->assertSame( self::SECOND, $this->named( $post_id, $key ), "{$key} {$state}" );
				$this->assertSame( self::SECOND, $this->id( $post_id, $key ), "{$key} {$state}" );
			}

			$this->move( $post_id, self::SECOND, null );
		}

		$this->assertSame( self::SECOND, $this->key( $post_id, self::SECOND ) );
		$this->assertSame( '20990115T190000', $this->id( $post_id, '20990115T190000' ), 'It names none.' );
		$this->assertSame( '', $this->id( $post_id, '' ) );
		$this->assertSame( self::SECOND, $this->id( 0, self::SECOND ), 'No event.' );
	}

	/**
	 * A date's key is the first occurrence's that had it, by its schedule or by moving there.
	 *
	 * @since TBD
	 *
	 * @covers ::key
	 * @covers ::find
	 * @covers ::remember
	 *
	 * @return void
	 */
	public function test_taken_keys(): void {
		$post_id = $this->mondays();
		$third   = '20990119T190000';

		$this->import_dates( $post_id, self::SECOND, '2099-01-19 19:00:00', '2099-01-19 20:00:00' );

		$this->assertSame( self::SECOND, $this->key( $post_id, self::SECOND ) );
		$this->assertSame( $third, $this->named( $post_id, $third ) );
		$this->assertSame( '', get_post_meta( $post_id, Permalink::META_KEY, true ), 'Not its key to keep.' );

		$this->move( $post_id, self::SECOND, '2099-01-21 19:00:00', '2099-01-21 20:00:00' );
		$this->import_dates( $post_id, $third, '2099-01-21 19:00:00', '2099-01-21 21:00:00' );

		$this->assertSame( '20990121T190000', $this->key( $post_id, self::SECOND ), 'The first to move there.' );
		$this->assertSame( $third, $this->key( $post_id, $third ) );

		$this->move( $post_id, self::SECOND, '2099-01-22 19:00:00', '2099-01-22 20:00:00' );

		$this->assertSame( self::SECOND, $this->named( $post_id, '20990121T190000' ), 'Its old link stays its own.' );
		$this->assertSame( $third, $this->key( $post_id, $third ) );
	}

	/**
	 * An all-day occurrence and one with a time that moved to the same day each have a key of their own.
	 *
	 * @since TBD
	 *
	 * @covers ::key
	 * @covers ::key_for
	 *
	 * @return void
	 */
	public function test_keys_of_mixed_rules(): void {
		$post_id = $this->mondays();
		$rule    = array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			'timezone'  => 'UTC',
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array_merge(
					$rule,
					array(
						'times'    => array( '19:00' ),
						'duration' => 60,
					)
				),
				array_merge(
					$rule,
					array(
						'rrule'      => 'FREQ=WEEKLY;BYDAY=WE',
						'times'      => array(),
						'is_all_day' => true,
						'duration'   => 1440,
					)
				),
			)
		);

		$this->move( $post_id, self::SECOND, '2099-01-15 19:00:00', '2099-01-15 20:00:00' );
		$this->move( $post_id, '20990114', '2099-01-15 00:00:00', '2099-01-15 23:59:59' );

		$this->assertSame( '20990115T190000', $this->key( $post_id, self::SECOND ) );
		$this->assertSame( '20990115', $this->key( $post_id, '20990114' ) );
	}

	/**
	 * A start the clocks skip gives a key that leads to the occurrence, so its page never redirects without end.
	 *
	 * @since TBD
	 *
	 * @covers ::key
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_key_of_a_skipped_hour(): void {
		$post_id = $this->mondays( array( 'timezone' => 'America/New_York' ) );
		$this->move( $post_id, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );

		// As an import can write it. On March 8, 2099 the clocks go from 2:00 to 3:00.
		$this->import_dates( $post_id, self::SECOND, '2099-03-08 02:30:00', '2099-03-08 04:30:00' );

		$this->assertSame( '20990308T033000', $this->key( $post_id, self::SECOND ) );
		$this->assertSame( self::SECOND, $this->named( $post_id, '20990308T033000' ) );
	}

	/**
	 * An all-day occurrence's URL key is a day.
	 *
	 * @since TBD
	 *
	 * @covers ::key
	 * @covers ::key_for
	 * @covers ::find
	 *
	 * @return void
	 */
	public function test_all_day_key(): void {
		$post_id = $this->mondays(
			array(
				'times'      => array(),
				'is_all_day' => true,
				'duration'   => 1440,
			)
		);

		$this->move( $post_id, '20990112', '2099-01-14 00:00:00', '2099-01-14 23:59:59' );

		$this->assertSame( '20990114', $this->key( $post_id, '20990112' ) );
		$this->assertSame( '20990112', $this->named( $post_id, '20990114' ) );

		$this->move( $post_id, '20990112', '2099-01-15 00:00:00', '2099-01-15 23:59:59' );
		$this->assertSame( '20990112', $this->named( $post_id, '20990114' ), 'It was there before.' );
	}

	/**
	 * An earlier key leads to the occurrence after a schedule change gave it a new recurrence ID.
	 *
	 * @since TBD
	 *
	 * @covers ::find
	 * @covers ::carry
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::carry
	 *
	 * @return void
	 */
	public function test_key_after_a_schedule_change(): void {
		$post_id = $this->mondays();

		$this->move( $post_id, self::SECOND, '2099-01-14 19:00:00', '2099-01-14 20:00:00' );
		$this->move( $post_id, self::SECOND, null );
		$this->move( $post_id, '20990119T190000', '2099-01-21 19:00:00', '2099-01-21 20:00:00' );
		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$this->assertSame( '20990112T200000', Aliases::get_instance()->follow( $post_id, self::SECOND ) );
		$this->assertSame( '20990112T200000', $this->named( $post_id, '20990114T190000' ) );
		$this->assertSame( '20990121T190000', $this->key( $post_id, '20990119T200000' ), 'It stays there.' );

		// All day, the moved one's key is a day. The old key still leads to it.
		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on'  => '2099-01-05',
					'rrule'      => 'FREQ=WEEKLY;BYDAY=MO',
					'times'      => array(),
					'timezone'   => 'UTC',
					'is_all_day' => true,
					'duration'   => 1440,
				),
			)
		);

		$this->assertSame( '20990121', $this->key( $post_id, '20990119' ) );
		$this->assertSame( '20990119', $this->named( $post_id, '20990121T190000' ) );
	}

	/**
	 * Meta that isn't a list of keys names no occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::remembered
	 *
	 * @return void
	 */
	public function test_malformed_keys(): void {
		$post_id = $this->mondays();

		foreach ( array( 'text', array( '20990114T190000' => array() ) ) as $value ) {
			update_post_meta( $post_id, Permalink::META_KEY, $value );
			$this->assertNull( $this->named( $post_id, '20990114T190000' ) );
		}
	}

	/**
	 * The URL keys are kept by the event's post ID, and a post that isn't an event has none.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::post_id
	 *
	 * @return void
	 */
	public function test_post_id(): void {
		$post_id = $this->mondays();
		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$id_of   = static fn( int $id ): int => Utility::invoke_hidden_method(
			new Permalink( new Event( $id ) ),
			'post_id'
		);

		$this->assertSame( $post_id, $id_of( $post_id ) );
		$this->assertSame( 0, $id_of( $page_id ) );
	}

	/**
	 * What reads an occurrence from a URL gets the moved one's recurrence ID, and links have its new date.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Comments::feed_scope
	 * @covers \GatherPress\Core\Event\Occurrence\Comments::looked_up_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::occurrence_link
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::requested
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::link
	 *
	 * @return void
	 */
	public function test_urls_of_a_moved_occurrence(): void {
		$post_id  = $this->mondays();
		$plain    = (string) get_permalink( $post_id );
		$override = $this->move( $post_id, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );
		$url      = Pages::url( $plain, '20990113T190000' );

		$this->assertSame( $url, get_permalink( $override ) );
		$this->assertSame(
			$url,
			Current::get_instance()->with(
				$post_id,
				( new Event( $post_id ) )->occurrences()->find( self::SECOND ),
				static fn(): string => (string) get_permalink( $post_id )
			)
		);

		$this->go_to( $url );
		$this->assertSame( self::SECOND, Pages::get_instance()->requested( $post_id )->recurrence_id );
		$comments = Comments::get_instance();
		$scope    = Utility::invoke_hidden_method( $comments, 'feed_scope', array( $GLOBALS['wp_query'] ) );
		$this->assertStringContainsString( self::SECOND, implode( ' ', $scope ) );

		url_to_postid( Pages::url( home_url( '/?p=' . $post_id ), '20990113T190000' ) );
		$this->assertSame(
			self::SECOND,
			Utility::invoke_hidden_method( $comments, 'looked_up_occurrence', array( $post_id ) )
		);
		Utility::set_and_get_hidden_property( $comments, 'urls', array() );
	}
}
