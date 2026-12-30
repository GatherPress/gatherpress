<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Rsvp\Window_Date.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks\Rsvp;

use GatherPress\Core\Blocks\Rsvp\Window_Date;
use GatherPress\Core\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Window;
use GatherPress\Core\Settings;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Window_Date.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Rsvp\Window_Date
 */
class Test_Window_Date extends Base {

	/**
	 * The RSVP window of an event on January 5, 2099 at 7pm in New York.
	 *
	 * @since TBD
	 *
	 * @param string $opens_before When it opens for RSVPs.
	 *
	 * @return Window The event's RSVP window.
	 */
	private function create_window( string $opens_before ): Window {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => '2099-01-05 19:00:00',
				'datetime_end'   => '2099-01-05 21:00:00',
				'timezone'       => 'America/New_York',
			)
		);
		update_post_meta( $post_id, Rsvp::OPENS_BEFORE_META, $opens_before );

		return ( new Rsvp( $post_id ) )->window();
	}

	/**
	 * Formats in text become the date, and everything else stays.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 * @covers ::replace
	 *
	 * @return void
	 */
	public function test_fill(): void {
		$window = $this->create_window( '30*24' );

		$this->assertSame(
			'<p>Opens <b>December 6, 2098</b>, a 6th. [More info] &amp; [date]</p>',
			( new Window_Date( $window ) )
				->fill( '<p>Opens <b>[F j, Y g:i a]</b>, a [jS]. [More info] &amp; [date]</p>' )
		);

		$untouched = '<a href="?a[Y]=1" title="[Y]">Go</a><script>a[Y] = 1;</script><style>[Y]{}</style>';

		$this->assertSame( $untouched, ( new Window_Date( $window ) )->fill( $untouched ) );
		$this->assertSame( '<p>Soon</p>', ( new Window_Date( $window ) )->fill( '<p>Soon</p>' ) );
		$this->assertSame( '<p>[Y]</p>', ( new Window_Date( $this->create_window( '' ) ) )->fill( '<p>[Y]</p>' ) );
	}

	/**
	 * A time of day gets a tooltip with the viewer's own, and a date alone doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::fill
	 * @covers ::replace
	 *
	 * @return void
	 */
	public function test_fill_with_viewer_time(): void {
		$settings = Settings::get_instance();
		$window   = $this->create_window( '2*1' );

		$settings->set( 'show_viewer_timezone', true );
		$output = ( new Window_Date( $window ) )->fill( '<p>On [F j] at [g:i a].</p>' );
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
			Utility::invoke_hidden_method( new Window_Date( $this->create_window( '' ) ), 'is_format', array( $text ) )
		);
	}

	/**
	 * In a form, only what shows before RSVPs open is filled in.
	 *
	 * @since TBD
	 *
	 * @covers ::fill_notices
	 * @covers ::replace
	 * @covers ::track_notice
	 *
	 * @return void
	 */
	public function test_fill_notices(): void {
		$window = $this->create_window( '30*24' );
		$notice = '<div data-gatherpress-rsvp-form-visibility="{&quot;whenNotOpenYet&quot;:&quot;show&quot;}">';
		$other  = '<div data-gatherpress-rsvp-form-visibility="{&quot;onSuccess&quot;:&quot;show&quot;}">';

		$this->assertSame(
			"<p>[Y/N]</p>{$notice}<div>2098<br></div><p>2098</p></div>{$other}[Y]</div><label>[no]</label>",
			( new Window_Date( $window ) )->fill_notices(
				"<p>[Y/N]</p>{$notice}<div>[Y]<br></div><p>[Y]</p></div>{$other}[Y]</div><label>[no]</label>"
			)
		);
	}

	/**
	 * Follows a notice from its first tag to the one that closes it.
	 *
	 * @since TBD
	 *
	 * @covers ::track_notice
	 *
	 * @return void
	 */
	public function test_track_notice(): void {
		$tag         = new WP_HTML_Tag_Processor(
			'<b></b><p data-gatherpress-rsvp-form-visibility="{&quot;whenNotOpenYet&quot;:&quot;show&quot;}">'
				. 'a<p></p><br></p>'
		);
		$window_date = new Window_Date( $this->create_window( '' ) );
		$notice      = array();
		$depths      = array();

		while ( $tag->next_token() ) {
			$notice   = Utility::invoke_hidden_method(
				$window_date,
				'track_notice',
				array( $tag, $notice, 'whenNotOpenYet' )
			);
			$depths[] = count( $notice );
		}

		$this->assertSame( array( 0, 0, 1, 1, 2, 1, 1, 0 ), $depths );
	}
}
