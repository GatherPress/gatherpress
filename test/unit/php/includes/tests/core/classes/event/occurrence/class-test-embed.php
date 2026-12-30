<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Embed.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Embed as Occurrence_Embed;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;
use WP_REST_Request;

/**
 * Class Test_Embed.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Embed
 */
class Test_Embed extends Base {

	/**
	 * Route pretty occurrence URLs, and forget the shown occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();

		$this->forget();
		$this->set_permalink_structure( '/%postname%/' );
		get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
		Occurrence_Pages::get_instance()->add_rewrite_rules();
		$wp_rewrite->flush_rules( false );
	}

	/**
	 * Leave the singletons and permalinks as other tests expect them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->forget();
		$GLOBALS['wp_rewrite']->remove_permastruct( Event::POST_TYPE );
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * Forget the shown occurrences, the page's event and the embed being built.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function forget(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Occurrence_Embed::get_instance(), 'building', array() );
		Utility::set_and_get_hidden_property( Occurrence_Pages::get_instance(), 'base', null );
	}

	/**
	 * A published event repeating every Monday at 19:00 from January 5, 2099, until February 9.
	 *
	 * @since TBD
	 *
	 * @param string   $slug  The event's slug.
	 * @param string[] $times The times of day it repeats at, or none for all day.
	 * @param string   $zone  The event's timezone.
	 *
	 * @return int The post ID.
	 */
	protected function series(
		string $slug = 'embed-dates',
		array $times = array( '19:00' ),
		string $zone = 'UTC'
	): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_name'   => $slug,
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on'  => '2099-01-05',
					'ends_on'    => '2099-02-09',
					'rrule'      => 'FREQ=WEEKLY;BYDAY=MO',
					'times'      => $times,
					'is_all_day' => ! $times,
					'timezone'   => $zone,
					'duration'   => $times ? 60 : 1440,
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
	 * The link and frame URLs another site gets for a URL.
	 *
	 * @since TBD
	 *
	 * @param string $url The embedded URL.
	 *
	 * @return array{string, string}|int The link and the frame, or the error's status.
	 */
	protected function embedded( string $url ): array|int {
		$request = new WP_REST_Request( 'GET', '/oembed/1.0/embed' );

		$request->set_query_params( array( 'url' => $url ) );

		$response = rest_do_request( $request );

		return 200 === $response->get_status()
			? $this->urls_in( $response->get_data()['html'] )
			: $response->get_status();
	}

	/**
	 * The link and frame URLs in an embed.
	 *
	 * @since TBD
	 *
	 * @param string $html The embed.
	 *
	 * @return array{string, string} The URLs, without the frame's secret.
	 */
	protected function urls_in( string $html ): array {
		preg_match( '/<a href="([^"]+)"/', $html, $link );
		preg_match( '/<iframe[^>]* src="([^"]+)"/', $html, $frame );

		return array(
			html_entity_decode( $link[1] ?? '' ),
			explode( '#', html_entity_decode( $frame[1] ?? '' ) )[0],
		);
	}

	/**
	 * The title of the frame in an embed.
	 *
	 * @since TBD
	 *
	 * @param mixed $html The embed.
	 *
	 * @return string The title, as a browser reads it.
	 */
	protected function frame_title( mixed $html ): string {
		$tags = new WP_HTML_Tag_Processor( (string) $html );

		$this->assertTrue( $tags->next_tag( array( 'tag_name' => 'iframe' ) ) );

		return (string) $tags->get_attribute( 'title' );
	}

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Embed::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'oembed_request_post_id',
					'priority' => PHP_INT_MAX,
					'callback' => array( $instance, 'show_occurrence' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'oembed_response_data',
					'priority' => PHP_INT_MAX,
					'callback' => array( $instance, 'restore' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'embed_html',
					'priority' => 10,
					'callback' => array( $instance, 'name_date' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'embed_oembed_html',
					'priority' => 10,
					'callback' => array( $instance, 'refresh_title' ),
				),
			),
			$instance
		);
	}

	/**
	 * An occurrence's URL embeds that occurrence, and one the event no longer has embeds where its page goes.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 * @covers ::restore
	 * @covers ::end
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::leads_to
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::moved_to
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::after_removed
	 *
	 * @return void
	 */
	public function test_embeds_the_pasted_occurrence(): void {
		$series = $this->series();
		$plain  = get_permalink( $series );
		$of     = static fn( string $key ): array => array( $plain . $key . '/', $plain . $key . '/embed/' );

		$this->assertSame( $of( '20990119T190000' ), $this->embedded( $plain . '20990119T190000/' ) );
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ), 'Put back.' );
		$this->assertSame( array( $plain, $plain . 'embed/' ), $this->embedded( $plain ), 'The plain URL stays.' );
		$this->assertSame( $of( '20990119T190000' ), $this->embedded( $plain . '20990119/' ), 'Just its day.' );
		$this->assertSame(
			$of( '20990119T190000' ),
			$this->embedded( str_replace( 'embed-dates', 'Embed-Dates', $plain ) . '20990119T190000/' ),
			'Another letter case.'
		);
		$this->assertSame( $of( '20990126T190000' ), $this->embedded( $plain . '20990120T190000/' ), 'Removed.' );
		$this->assertSame( 404, $this->embedded( $plain . '20980101T190000/' ), 'Never one of its dates.' );
		$this->assertSame( 404, $this->embedded( $plain . '20991399T190000/' ), 'Not a date.' );
	}

	/**
	 * Two occurrences of one event embed in one page, whatever occurrence the page shows.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 * @covers ::restore
	 *
	 * @return void
	 */
	public function test_embeds_within_the_site(): void {
		$series = $this->series();
		$plain  = get_permalink( $series );
		$shown  = Current_Occurrence::from_occurrence(
			( new Event( $series ) )->occurrences()->find( '20990105T190000' )
		);

		Current_Occurrence::get_instance()->set( $series, $shown );

		foreach ( array( '20990119T190000/', '20990126T190000/', '' ) as $path ) {
			$this->assertSame(
				array( $plain . $path, $plain . $path . 'embed/' ),
				$this->urls_in( (string) wp_oembed_get( $plain . $path ) )
			);
			$this->assertSame( $shown, Current_Occurrence::get_instance()->get( $series ) );
		}
	}

	/**
	 * The frame of an occurrence names its date, on this site and another, and the plain URL's doesn't.
	 *
	 * @since TBD
	 *
	 * @covers ::name_date
	 * @covers ::date_of
	 *
	 * @return void
	 */
	public function test_frame_title_names_the_date(): void {
		update_option( 'blogname', 'Books & Co' );

		$series = $this->series();
		$plain  = get_permalink( $series );
		$titles = array(
			'20990119T190000/' => '“Ann’s “Book” & Club, January 19, 2099” — Books & Co',
			'20990126T190000/' => '“Ann’s “Book” & Club, January 26, 2099” — Books & Co',
			''                 => '“Ann’s “Book” & Club” — Books & Co',
		);

		wp_update_post(
			array(
				'ID'         => $series,
				'post_title' => 'Ann\'s "Book" & Club',
			)
		);

		foreach ( $titles as $path => $title ) {
			$request = new WP_REST_Request( 'GET', '/oembed/1.0/embed' );

			$request->set_query_params( array( 'url' => $plain . $path ) );

			$this->assertSame( $title, $this->frame_title( wp_oembed_get( $plain . $path ) ), 'On this site.' );
			$this->assertSame(
				$title,
				$this->frame_title( rest_do_request( $request )->get_data()['html'] ),
				'On another site.'
			);
		}
	}

	/**
	 * The code to copy from the page of an occurrence names its date, unless the event has a password.
	 *
	 * @since TBD
	 *
	 * @covers ::name_date
	 *
	 * @return void
	 */
	public function test_frame_title_of_code_to_copy(): void {
		$series = $this->series();
		$shown  = Current_Occurrence::from_occurrence(
			( new Event( $series ) )->occurrences()->find( '20990119T190000' )
		);

		Current_Occurrence::get_instance()->set( $series, $shown );
		$this->assertStringContainsString(
			', January 19, 2099”',
			$this->frame_title( get_post_embed_html( 600, 400, $series ) )
		);

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);
		$this->assertStringNotContainsString(
			'2099',
			$this->frame_title( get_post_embed_html( 600, 400, $series ) )
		);
	}

	/**
	 * Two occurrences on one day are told apart by their times, and all-day ones have none.
	 *
	 * @since TBD
	 *
	 * @covers ::date_of
	 *
	 * @return void
	 */
	public function test_frame_title_date(): void {
		$instance = Occurrence_Embed::get_instance();
		$cases    = array(
			array( 'once', array( '19:00' ), 'UTC', '20990119T190000', 'January 19, 2099' ),
			array( 'twice', array( '10:00', '19:00' ), 'UTC', '20990119T100000', 'January 19, 2099 10:00 am' ),
			array( 'all-day', array(), 'UTC', '20990119', 'January 19, 2099' ),
			// These are on another day in UTC, or on two.
			array( 'west', array( '19:00' ), 'America/Los_Angeles', '20990119T190000', 'January 19, 2099' ),
			array( 'east', array( '08:00', '20:00' ), 'Asia/Tokyo', '20990119T080000', 'January 19, 2099 8:00 am' ),
		);
		$user_id = $this->factory()->user->create();

		// What this viewer chose isn't in a title that is kept for everyone.
		update_user_meta( $user_id, 'gatherpress_timezone', 'Asia/Tokyo' );
		update_user_meta( $user_id, 'gatherpress_time_format', '24-hour' );
		wp_set_current_user( $user_id );

		foreach ( $cases as list( $slug, $times, $zone, $key, $expected ) ) {
			$event = new Event( $this->series( $slug, $times, $zone ) );

			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method(
					$instance,
					'date_of',
					array( $event, $event->occurrences()->find( $key ) )
				),
				$slug
			);
		}
	}

	/**
	 * An embed WordPress kept names the date its occurrence moved to, and its own title.
	 *
	 * @since TBD
	 *
	 * @covers ::refresh_title
	 * @covers ::name_date
	 *
	 * @return void
	 */
	public function test_refresh_title(): void {
		$instance = Occurrence_Embed::get_instance();
		$series   = $this->series();
		$url      = get_permalink( $series ) . '20990119T190000/';

		// WordPress keeps the embed in the meta of the post it's in.
		$this->go_to( get_permalink( $this->factory()->post->create() ) );
		the_post();
		$kept = $GLOBALS['wp_embed']->autoembed( $url );

		$this->assertStringContainsString( ', January 19, 2099”', $this->frame_title( $kept ) );

		$override = Occurrence_Overrides::get_instance()->save( $series, '20990119T190000' );

		wp_update_post(
			array(
				'ID'          => $override,
				'post_status' => 'publish',
				'post_title'  => 'Author night',
			)
		);
		$this->assertTrue(
			( new Move( get_post( $override ) ) )->set(
				array(
					'start' => '2099-01-21 19:00:00',
					'end'   => '2099-01-21 20:00:00',
				)
			)
		);
		$this->assertStringContainsString(
			'“Author night, January 21, 2099”',
			$this->frame_title( $GLOBALS['wp_embed']->autoembed( $url ) )
		);
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ), 'Put back.' );

		$this->assertSame( $kept, $instance->refresh_title( $kept, null ) );
		$this->assertSame( $kept, $instance->refresh_title( $kept, get_permalink( $series ) ), 'The plain URL.' );
		$this->assertSame( $kept, $instance->refresh_title( $kept, 'https://example.com/20990119T190000/' ) );

		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'private',
			)
		);
		$this->assertSame( $kept, $instance->refresh_title( $kept, $url ), 'Not public anymore.' );
	}

	/**
	 * Without a date format, the title stays as it is.
	 *
	 * @since TBD
	 *
	 * @covers ::name_date
	 *
	 * @return void
	 */
	public function test_frame_title_without_a_date_format(): void {
		$url = get_permalink( $this->series() ) . '20990119T190000/';

		add_filter( 'gatherpress_date_format', '__return_empty_string' );
		$this->assertStringNotContainsString( ', ”', $this->frame_title( wp_oembed_get( $url ) ) );
	}

	/**
	 * HTML without an occurrence's frame, or of another kind of post, stays as it is.
	 *
	 * @since TBD
	 *
	 * @covers ::name_date
	 *
	 * @return void
	 */
	public function test_name_date_skips(): void {
		$instance = Occurrence_Embed::get_instance();
		$series   = get_post( $this->series() );
		$post     = $this->factory()->post->create_and_get();
		$frame    = '<iframe title="Kept" src="%s"></iframe>';
		$dated    = sprintf( $frame, get_permalink( $series ) . '20990119T190000/embed/' );

		$this->assertFalse( $instance->name_date( false, $series ) );
		$this->assertSame( $dated, $instance->name_date( $dated, $post ) );

		foreach (
			array(
				'<p>No frame.</p>',
				'<iframe title="Kept"></iframe>',
				sprintf( $frame, get_permalink( $series ) . 'embed/' ),
				sprintf( $frame, get_permalink( $series ) . '20980101T190000/embed/' ),
			) as $html
		) {
			$this->assertSame( $html, $instance->name_date( $html, $series ) );
		}
	}

	/**
	 * An event previewed at its plain URL can embed one of its occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::is_building
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::is_plain_page
	 *
	 * @return void
	 */
	public function test_embeds_on_its_own_plain_page(): void {
		$series = $this->series();
		$plain  = get_permalink( $series );

		$this->go_to( $plain );
		the_post();
		Utility::set_and_get_hidden_property( Occurrence_Pages::get_instance(), 'base', $GLOBALS['post'] );

		$this->assertSame(
			$plain . '20990119T190000/',
			$this->urls_in( (string) wp_oembed_get( $plain . '20990119T190000/' ) )[0]
		);
		$this->assertFalse( Occurrence_Embed::get_instance()->is_building( $series ) );
	}

	/**
	 * Only a repeating event anyone can see and embed gets an occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 *
	 * @return void
	 */
	public function test_show_occurrence_skips(): void {
		$instance = Occurrence_Embed::get_instance();
		$series   = $this->series();
		$url      = get_permalink( $series ) . '20990119T190000/';
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$post     = $this->factory()->post->create();

		$this->assertSame( 0, $instance->show_occurrence( 0, $url ) );
		$this->assertSame( $series, $instance->show_occurrence( $series, null ) );
		$this->assertSame( $one_off, $instance->show_occurrence( $one_off, $url ) );
		$this->assertSame( $post, $instance->show_occurrence( $post, $url ) );

		foreach ( array( array( 'secret', 'publish' ), array( '', 'draft' ) ) as list( $password, $status ) ) {
			wp_update_post(
				array(
					'ID'            => $series,
					'post_password' => $password,
					'post_status'   => $status,
				)
			);
			$this->assertSame( $series, $instance->show_occurrence( $series, $url ) );
			$this->assertFalse( $instance->is_building( $series ) );
		}

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => '',
				'post_status'   => 'publish',
			)
		);
		add_filter( 'is_post_embeddable', '__return_false' );
		$this->assertSame( $series, $instance->show_occurrence( $series, $url ) );
		$this->assertFalse( $instance->is_building( $series ), 'Not embeddable.' );
		remove_filter( 'is_post_embeddable', '__return_false' );
	}

	/**
	 * An embed that never finished is put back by the next, and another post's response leaves it alone.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 * @covers ::restore
	 * @covers ::end
	 *
	 * @return void
	 */
	public function test_restore(): void {
		$instance = Occurrence_Embed::get_instance();
		$series   = $this->series();
		$other    = $this->factory()->post->create_and_get();

		$instance->show_occurrence( $series, get_permalink( $series ) . '20990119T190000/' );
		$this->assertSame( array( 'x' ), $instance->restore( array( 'x' ), $other ) );
		$this->assertTrue( $instance->is_building( $series ) );

		$instance->show_occurrence( $other->ID, get_permalink( $other ) );
		$this->assertFalse( $instance->is_building( $series ) );
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ) );
	}

	/**
	 * An embed built while another is keeps the outer one's occurrence, and one that never finished is put back.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 * @covers ::restore
	 * @covers ::is_building
	 * @covers ::end
	 *
	 * @return void
	 */
	public function test_nested_embeds(): void {
		$instance = Occurrence_Embed::get_instance();
		$series   = $this->series();
		$plain    = get_permalink( $series );
		$other    = $this->series( 'other-dates' );
		$inner    = array(
			get_permalink( $this->factory()->post->create() ),
			$plain . '20990126T190000/',
			get_permalink( $other ) . '20990126T190000/',
		);
		$nested   = array();
		$nest     = function ( $data ) use ( &$nest, &$nested, $inner, $instance, $other ) {
			remove_filter( 'oembed_response_data', $nest, 5 );

			foreach ( $inner as $url ) {
				$nested[] = $this->urls_in( (string) wp_oembed_get( $url ) )[0];
			}

			// Never finished.
			$instance->show_occurrence( $other, $inner[2] );

			return $data;
		};

		add_filter( 'oembed_response_data', $nest, 5 );

		$this->assertSame(
			array( $plain . '20990119T190000/', $plain . '20990119T190000/embed/' ),
			$this->urls_in( (string) wp_oembed_get( $plain . '20990119T190000/' ) )
		);
		$this->assertSame( $inner, $nested );
		$this->assertFalse( $instance->is_building( $series ) );
		$this->assertFalse( $instance->is_building( $other ) );
		$this->assertNull( Current_Occurrence::get_instance()->get( $series ) );
		$this->assertNull( Current_Occurrence::get_instance()->get( $other ) );
	}

	/**
	 * The key comes right after the event's slug, or from the query.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::key_in
	 *
	 * @return void
	 */
	public function test_key_in(): void {
		$dated = get_post( $this->series( '20990101' ) );
		$kana  = get_post( $this->series( 'イベント' ) );
		$case  = get_post( $this->series( rawurlencode( 'été' ) ) );
		$cases = array(
			array( '', 'https://example.org/event/20990101/', $dated ),
			array( '20990119', 'https://example.org/event/20990101/20990119/embed/', $dated ),
			array( '20990119', 'https://example.org/20990101/20990101/20990119/', $dated ),
			array( '20990101', 'https://example.org/event/20990101/20990101/', $dated ),
			array( '20990119', 'https://example.org/event/イベント/20990119', $kana ),
			array( '20990119', 'https://example.org/event/Été/20990119/', $case ),
			array( '20990119', 'https://example.org/event/' . rawurlencode( 'ÉTÉ' ) . '/20990119/', $case ),
			array( '20990119', 'https://example.org/event/' . rawurlencode( 'イベント' ) . '/20990119/', $kana ),
			array( '20990119', 'https://example.org/?p=1&gatherpress_occurrence=20990119', $kana ),
			array( '20990119', 'https://example.org/?p=1&gatherpress_occurrence=20990119/', $kana ),
			array( '20990119', 'https://example.org/?p=1&gatherpress_occurrence=20990119/embed/', $kana ),
			array( '20990119/other', 'https://example.org/?p=1&gatherpress_occurrence=20990119/other', $kana ),
			array( '', 'https://example.org/?p=1&gatherpress_occurrence[]=20990119', $kana ),
		);

		foreach ( $cases as list( $expected, $url, $post ) ) {
			$this->assertSame( $expected, Occurrence_Pages::key_in( $url, $post ), $url );
		}
	}

	/**
	 * Without pretty permalinks, a URL core can find the event by embeds its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::show_occurrence
	 *
	 * @return void
	 */
	public function test_plain_permalinks(): void {
		$series = $this->series();

		$this->set_permalink_structure( '' );

		$url  = add_query_arg(
			array(
				'p'                         => $series,
				'post_type'                 => Event::POST_TYPE,
				Occurrence_Pages::QUERY_VAR => '20990119T190000',
			),
			home_url( '/' )
		);
		$urls = $this->embedded( $url );

		$this->assertIsArray( $urls );
		$this->assertStringContainsString( Occurrence_Pages::QUERY_VAR . '=20990119T190000', $urls[0] );
		$this->assertStringContainsString( Occurrence_Pages::QUERY_VAR . '=20990119T190000', $urls[1] );
	}
}
