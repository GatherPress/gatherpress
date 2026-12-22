<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp\Opening_Date.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks\Rsvp;

use GatherPress\Core\Blocks\Rsvp\Opening_Date;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Opening_Date.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp\Opening_Date
 */
class Test_Opening_Date extends Base {

	/**
	 * RSVPs of an event on January 5, 2099 at 7pm in New York.
	 *
	 * @since TBD
	 *
	 * @param string $opens_before When it opens for RSVPs.
	 *
	 * @return Rsvp The event's RSVPs.
	 */
	private function create_rsvp( string $opens_before ): Rsvp {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, $opens_before );

		return new Rsvp( $post_id );
	}

	/**
	 * Formats in text become the date, and everything else stays.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 *
	 * @return void
	 */
	public function test_fill(): void {
		$rsvp = $this->create_rsvp( '30*24' );

		$this->assertSame(
			'<p>Opens <b>December 6, 2098</b>, a 6th. [More info] &amp; [date]</p>',
			Opening_Date::fill( '<p>Opens <b>[F j, Y g:i a]</b>, a [jS]. [More info] &amp; [date]</p>', $rsvp )
		);

		$untouched = '<a href="?a[Y]=1" title="[Y]">Go</a><script>a[Y] = 1;</script><style>[Y]{}</style>';

		$this->assertSame( $untouched, Opening_Date::fill( $untouched, $rsvp ) );
		$this->assertSame( '<p>Soon</p>', Opening_Date::fill( '<p>Soon</p>', $rsvp ) );
		$this->assertSame( '<p>[Y]</p>', Opening_Date::fill( '<p>[Y]</p>', $this->create_rsvp( '' ) ) );
	}

	/**
	 * A time of day gets a tooltip with the viewer's own, and a date alone doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 *
	 * @return void
	 */
	public function test_fill_with_viewer_time(): void {
		$settings = Settings::get_instance();
		$rsvp     = $this->create_rsvp( '2*1' );

		$settings->set( 'show_viewer_timezone', true );
		$output = Opening_Date::fill( '<p>On [F j] at [g:i a].</p>', $rsvp );
		$settings->set( 'show_viewer_timezone', false );

		$this->assertStringStartsWith( '<p>On January 5 at <span data-wp-interactive="gatherpress"', $output );
		$this->assertStringContainsString( '>5:00 pm EST<span class="screen-reader-text', $output );
		$this->assertSame( 1, substr_count( $output, '2099-01-05 22:00:00' ) );
	}

	/**
	 * Formats and the words that could be mistaken for one.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, bool}> The text, and whether it's a format.
	 */
	public static function data_is_format(): array {
		return array(
			'date'            => array( 'F j, Y', true ),
			'date and time'   => array( 'l, M jS g:ia T', true ),
			'escaped letters' => array( 'j \d\e F \d\e Y \a \l\a\s H:i', true ),
			'japanese'        => array( 'Y年n月j日', true ),
			'word'            => array( 'date', false ),
			'shortcode'       => array( 'gallery', false ),
			'not a code'      => array( 'x', false ),
			'number'          => array( '1', false ),
			'country'         => array( 'US', false ),
			'escaped only'    => array( '\Y', false ),
		);
	}

	/**
	 * Tells a date format from words.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_is_format
	 *
	 * @covers ::is_format
	 *
	 * @param string $text     The text inside the brackets.
	 * @param bool   $expected Whether it's a format.
	 *
	 * @return void
	 */
	public function test_is_format( string $text, bool $expected ): void {
		$this->assertSame(
			$expected,
			Utility::invoke_hidden_static_method( Opening_Date::class, 'is_format', array( $text ) )
		);
	}
}
