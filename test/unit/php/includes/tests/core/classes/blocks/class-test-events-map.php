<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Events_Map.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use DateTime;
use GatherPress\Core\Blocks\Events_Map;
use GatherPress\Core\Event;
use GatherPress\Tests\Base;

/**
 * Class Test_Events_Map.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Events_Map
 */
class Test_Events_Map extends Base {

	/**
	 * Creates an upcoming event with a location.
	 *
	 * @param string     $title  Event title.
	 * @param string|int $lat    Latitude.
	 * @param string|int $lng    Longitude.
	 * @param int        $is_public Value of geo_public.
	 *
	 * @return int Event post ID.
	 */
	private function make_event( string $title, $lat, $lng, int $is_public = 1 ): int {
		$post  = $this->mock->post(
			array(
				'post_type'  => 'gatherpress_event',
				'post_title' => $title,
			)
		)->get();
		$start = new DateTime( 'tomorrow' );

		( new Event( $post->ID ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		update_post_meta( $post->ID, 'geo_latitude', (string) $lat );
		update_post_meta( $post->ID, 'geo_longitude', (string) $lng );
		update_post_meta( $post->ID, 'geo_public', $is_public );

		return $post->ID;
	}

	/**
	 * Coordinates parse only when both are numeric and in range.
	 *
	 * @covers ::parse_coordinates
	 *
	 * @return void
	 */
	public function test_parse_coordinates(): void {
		$this->assertSame( array( 52.5, 13.4 ), Events_Map::parse_coordinates( '52.5', '13.4' ) );
		$this->assertNull( Events_Map::parse_coordinates( '', '13.4' ) );
		$this->assertNull( Events_Map::parse_coordinates( '52.5', 'abc' ) );
		$this->assertNull( Events_Map::parse_coordinates( '91', '13.4' ) );
		$this->assertNull( Events_Map::parse_coordinates( '52.5', '181' ) );
	}

	/**
	 * Events without a public location are left out.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_skips_private_and_unlocated(): void {
		$this->make_event( 'Public', 52.5, 13.4 );
		$this->make_event( 'Private', 52.5, 13.4, 0 );
		$this->make_event( 'Nowhere', '', '' );

		$markers = Events_Map::get_markers( array() );

		$this->assertCount( 1, $markers );
		$this->assertSame( 'Public', $markers[0]['title'] );
		$this->assertArrayNotHasKey( 'distance', $markers[0] );
	}

	/**
	 * A default location sorts the nearest event first and the number limits the list.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_sorts_by_distance_and_limits(): void {
		$this->make_event( 'Paris', 48.8566, 2.3522 );
		$this->make_event( 'Potsdam', 52.3906, 13.0645 );
		$this->make_event( 'Rome', 41.9028, 12.4964 );

		$markers = Events_Map::get_markers(
			array(
				'latitude'       => '52.52',
				'longitude'      => '13.405',
				'numberOfEvents' => 2,
			)
		);

		$this->assertSame( array( 'Potsdam', 'Paris' ), wp_list_pluck( $markers, 'title' ) );
	}

	/**
	 * The number is clamped to at least one.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_clamps_number(): void {
		$this->make_event( 'One', 52.5, 13.4 );
		$this->make_event( 'Two', 52.6, 13.5 );

		$this->assertCount( 1, Events_Map::get_markers( array( 'numberOfEvents' => 0 ) ) );
	}

	/**
	 * The block renders a list of the events and the map context.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_render_outputs_list_and_context(): void {
		$this->make_event( 'Potsdam Meetup', 52.3906, 13.0645 );

		$html = do_blocks(
			'<!-- wp:gatherpress/events-map {"latitude":"52.52","longitude":"13.405","height":5000} /-->'
		);

		$this->assertStringContainsString( 'gatherpress-events-map__list', $html );
		$this->assertStringContainsString( 'Potsdam Meetup', $html );
		$this->assertStringContainsString( 'data-wp-interactive="gatherpress/events-map"', $html );
		$this->assertStringContainsString( '&quot;height&quot;:1000', $html );
		$this->assertTrue( wp_style_is( 'gatherpress-leaflet-style', 'enqueued' ) );
	}

	/**
	 * Without events with a location the block renders nothing.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_render_outputs_nothing_without_events(): void {
		$this->assertSame( '', trim( do_blocks( '<!-- wp:gatherpress/events-map /-->' ) ) );
	}
}
