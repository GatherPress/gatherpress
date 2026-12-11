<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Venue_Map.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use DateTime;
use GatherPress\Core\Blocks\Venue_Map;
use GatherPress\Core\Event;
use GatherPress\Core\Venue\Venue;
use GatherPress\Tests\Base;
use WP_Block;

/**
 * Class Test_Venue_Map.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Venue_Map
 */
class Test_Venue_Map extends Base {

	/**
	 * Creates a venue with coordinates.
	 *
	 * @return string Slug of the venue's term.
	 */
	private function make_venue(): string {
		$venue = $this->mock->post( array( 'post_type' => 'gatherpress_venue' ) )->get();

		update_post_meta( $venue->ID, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue->ID, 'gatherpress_latitude', '52.5' );
		update_post_meta( $venue->ID, 'gatherpress_longitude', '13.4' );

		return '_' . $venue->post_name;
	}

	/**
	 * Creates an upcoming event, at a venue when given one.
	 *
	 * @param string $title    Event title.
	 * @param string $venue    Venue term slug, or ''.
	 * @param string $password Post password.
	 *
	 * @return int Event post ID.
	 */
	private function make_event( string $title, string $venue = '', string $password = '' ): int {
		$post  = $this->mock->post(
			array(
				'post_type'     => 'gatherpress_event',
				'post_title'    => $title,
				'post_password' => $password,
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

		if ( '' !== $venue ) {
			wp_set_object_terms( $post->ID, $venue, Venue::TAXONOMY );
		}

		return $post->ID;
	}

	/**
	 * Builds a Venue Map block with a Query Loop context.
	 *
	 * @param array<string, mixed> $query Query context.
	 *
	 * @return WP_Block
	 */
	private function make_block( array $query ): WP_Block {
		return new WP_Block(
			array(
				'blockName' => 'gatherpress/venue-map',
				'attrs'     => array( 'showQueryEvents' => true ),
			),
			array(
				'query'   => $query,
				'queryId' => 1,
			)
		);
	}

	/**
	 * Events at one venue share a marker; events without a public location are left out.
	 *
	 * @covers ::get_markers
	 * @covers ::get_post_ids
	 *
	 * @return void
	 */
	public function test_get_markers_groups_by_location_and_skips_unlocated(): void {
		$venue = $this->make_venue();

		$this->make_event( 'One', $venue );
		$this->make_event( 'Two', $venue );
		$this->make_event( 'Secret', $venue, 'password' );
		$this->make_event( 'Nowhere' );

		$markers = Venue_Map::get_markers(
			$this->make_block(
				array(
					'postType' => 'gatherpress_event',
					'perPage'  => 10,
					'inherit'  => false,
				)
			)
		);

		$this->assertCount( 1, $markers );
		$this->assertSame( 52.5, $markers[0]['latitude'] );
		$this->assertEqualsCanonicalizing( array( 'One', 'Two' ), wp_list_pluck( $markers[0]['events'], 'title' ) );
		$this->assertSame( $markers[0]['events'][0]['title'] . ' and 1 more event', $markers[0]['label'] );
	}

	/**
	 * A venue made private takes its events off the map.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_drops_events_of_a_venue_made_private(): void {
		$venue = $this->make_venue();
		$block = $this->make_block(
			array(
				'postType' => 'gatherpress_event',
				'perPage'  => 10,
				'inherit'  => false,
			)
		);

		$this->make_event( 'One', $venue );
		$this->assertCount( 1, Venue_Map::get_markers( $block ) );

		$venue_post = get_page_by_path( ltrim( $venue, '_' ), OBJECT, 'gatherpress_venue' );

		wp_update_post(
			array(
				'ID'          => $venue_post->ID,
				'post_status' => 'private',
			)
		);

		$this->assertSame( array(), Venue_Map::get_markers( $block ) );
	}

	/**
	 * An inherited Query Loop maps the posts of the main query.
	 *
	 * @covers ::get_markers
	 * @covers ::get_post_ids
	 *
	 * @return void
	 */
	public function test_get_markers_reads_the_main_query_when_inherited(): void {
		$event_id = $this->make_event( 'Main', $this->make_venue() );

		$this->go_to( get_permalink( $event_id ) );

		$markers = Venue_Map::get_markers( $this->make_block( array( 'inherit' => true ) ) );

		$this->assertSame( 'Main', $markers[0]['label'] );
	}

	/**
	 * Directly in a Query Loop the block renders a hidden map with the markers.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_render_in_query_loop(): void {
		$this->make_event( 'Mapped Meetup', $this->make_venue() );

		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query">'
			. '<!-- wp:gatherpress/venue-map {"showQueryEvents":true,"renderMode":"static"} /-->'
			. '</div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'gatherpress-venue-map--interactive', $html );
		$this->assertStringContainsString( 'hidden="hidden"', $html );
		$this->assertStringContainsString( 'data-wp-key=', $html );
		$this->assertStringContainsString( 'Mapped Meetup', $html );
		$this->assertTrue( wp_style_is( 'gatherpress-leaflet-style', 'enqueued' ) );
	}

	/**
	 * Without located events the block renders nothing.
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_render_nothing_without_located_events(): void {
		$this->make_event( 'Nowhere' );

		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query">'
			. '<!-- wp:gatherpress/venue-map {"showQueryEvents":true} /-->'
			. '</div><!-- /wp:query -->'
		);

		$this->assertStringNotContainsString( 'gatherpress-venue-map', $html );
	}
}
