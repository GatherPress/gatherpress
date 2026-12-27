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
		return Permalink::find( new Event( $post_id ), $key )?->recurrence_id;
	}

	/**
	 * A moved occurrence's key is its new date, and each it had still names it.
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

		$this->assertSame( self::SECOND, Permalink::key( $post_id, self::SECOND ), 'It has not moved.' );
		$this->assertSame( self::SECOND, $this->named( $post_id, self::SECOND ) );
		$this->assertNull( $this->named( $post_id, '20990113T190000' ) );

		$this->move( $post_id, self::SECOND, '2099-01-13 19:00:00', '2099-01-13 20:00:00' );

		$this->assertSame( '20990113T190000', Permalink::key( $post_id, self::SECOND ) );
		$this->assertSame( '20990119T190000', Permalink::key( $post_id, '20990119T190000' ), 'The next one stays.' );
		$this->assertSame(
			Pages::url( 'https://example.org/?p=1', '20990113T190000' ),
			Permalink::url(
				'https://example.org/?p=1',
				( new Event( $post_id ) )->occurrences()->find( self::SECOND )
			)
		);

		// Again, without the first kept, and then back.
		delete_post_meta( $post_id, Permalink::META_KEY );
		$this->move( $post_id, self::SECOND, '2099-01-14 18:30:00', '2099-01-14 20:00:00' );
		$this->assertSame( '20990114T183000', Permalink::key( $post_id, self::SECOND ) );

		foreach ( array( 'moved', 'put back' ) as $state ) {
			foreach ( array( self::SECOND, '20990113T190000', '20990114T183000' ) as $key ) {
				$this->assertSame( self::SECOND, $this->named( $post_id, $key ), "{$key} {$state}" );
				$this->assertSame( self::SECOND, Permalink::id( $post_id, $key ), "{$key} {$state}" );
			}

			$this->move( $post_id, self::SECOND, null );
		}

		$this->assertSame( self::SECOND, Permalink::key( $post_id, self::SECOND ) );
		$this->assertSame( '20990115T190000', Permalink::id( $post_id, '20990115T190000' ), 'It names none.' );
		$this->assertSame( '', Permalink::id( $post_id, '' ) );
		$this->assertSame( self::SECOND, Permalink::id( 0, self::SECOND ), 'No event.' );
	}

	/**
	 * An occurrence moved onto another's date keeps its own key, as do two moved to one date.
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

		$this->move( $post_id, self::SECOND, '2099-01-19 19:00:00', '2099-01-19 20:00:00' );

		$this->assertSame( self::SECOND, Permalink::key( $post_id, self::SECOND ) );
		$this->assertSame( $third, $this->named( $post_id, $third ) );
		$this->assertSame( '', get_post_meta( $post_id, Permalink::META_KEY, true ), 'Not its key to keep.' );

		$this->move( $post_id, self::SECOND, '2099-01-21 19:00:00', '2099-01-21 20:00:00' );
		$this->move( $post_id, $third, '2099-01-21 19:00:00', '2099-01-21 21:00:00' );

		$this->assertSame( self::SECOND, Permalink::key( $post_id, self::SECOND ) );
		$this->assertSame( $third, Permalink::key( $post_id, $third ) );
		$this->assertSame( $third, $this->named( $post_id, '20990121T190000' ), 'The last to move there.' );
	}

	/**
	 * An all-day occurrence's key is a day.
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

		$this->assertSame( '20990114', Permalink::key( $post_id, '20990112' ) );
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
	 *
	 * @return void
	 */
	public function test_key_after_a_schedule_change(): void {
		$post_id = $this->mondays();

		$this->move( $post_id, self::SECOND, '2099-01-14 19:00:00', '2099-01-14 20:00:00' );
		$this->move( $post_id, self::SECOND, null );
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
