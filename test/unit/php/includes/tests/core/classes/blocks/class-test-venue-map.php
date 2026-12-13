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
use WP_REST_Request;
use WP_REST_Response;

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

	/**
	 * Other geotagged posts are mapped too, unless their location is impossible.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_maps_other_geotagged_posts_with_a_possible_location(): void {
		$located = $this->mock->post( array( 'post_title' => 'Located' ) )->get();
		$far_off = $this->mock->post( array( 'post_title' => 'Far off' ) )->get();

		foreach ( array(
			$located->ID => '13.4',
			$far_off->ID => '200',
		) as $post_id => $longitude ) {
			update_post_meta( $post_id, 'geo_latitude', '52.5' );
			update_post_meta( $post_id, 'geo_longitude', $longitude );
			update_post_meta( $post_id, 'geo_public', 1 );
		}

		$markers = Venue_Map::get_markers(
			$this->make_block(
				array(
					'postType' => 'post',
					'perPage'  => 10,
					'inherit'  => false,
				)
			)
		);

		$this->assertSame( array( 'Located' ), wp_list_pluck( $markers, 'label' ) );
	}

	/**
	 * The map follows the loop to its requested page.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::get_post_ids
	 *
	 * @return void
	 */
	public function test_get_markers_reads_the_requested_page(): void {
		$venue = $this->make_venue();
		$block = $this->make_block(
			array(
				'postType' => 'gatherpress_event',
				'perPage'  => 1,
				'inherit'  => false,
				'orderBy'  => 'title',
				'order'    => 'asc',
			)
		);

		$this->make_event( 'Alpha', $venue );
		$this->make_event( 'Bravo', $venue );

		$this->set_url_params( array( 'query-1-page' => '2' ) );

		$markers = Venue_Map::get_markers( $block );

		$this->assertCount( 1, $markers[0]['events'] );
		$this->assertNotSame( 'Alpha', $markers[0]['label'] );
	}

	/**
	 * A random loop's map and list show the same posts, whichever renders first.
	 *
	 * @since TBD
	 *
	 * @covers ::share_random_selection
	 * @covers ::record_list_selection
	 * @covers ::get_post_ids
	 *
	 * @return void
	 */
	public function test_random_loop_shares_its_selection_with_the_map(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 6 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$loop = static fn( string $inner, int $query_id ): string => do_blocks(
			'<!-- wp:query {"queryId":' . $query_id . ',"query":{"postType":"gatherpress_event","perPage":2,"inherit":false,"orderBy":"rand"}} -->'
			. '<div class="wp-block-query">' . $inner . '</div><!-- /wp:query -->'
		);
		$map  = '<!-- wp:gatherpress/venue-map {"showQueryEvents":true,"renderMode":"static"} /-->';
		$list = '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->';

		foreach ( array(
			2 => $map . $list,
			3 => $list . $map,
		) as $query_id => $inner ) {
			$html = $loop( $inner, $query_id );

			preg_match_all( '/<h2[^>]*>(Event \d)<\/h2>/', $html, $listed );
			preg_match( '/data-wp-context="([^"]*)"/', $html, $context );

			$markers = json_decode( html_entity_decode( $context[1] ), true )['markers'];

			$this->assertCount( 2, $listed[1], 'The list shows a page of posts.' );
			$this->assertEqualsCanonicalizing( $listed[1], wp_list_pluck( $markers[0]['events'], 'title' ) );
		}
	}

	/**
	 * A map of the loop's events leaves the current post's venue out of its context.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_render_in_query_loop_leaves_out_the_current_venue(): void {
		$venue = $this->make_venue();
		$host  = $this->make_event( 'Host', $venue );

		$this->go_to( get_permalink( $host ) );
		the_post();

		$html = do_blocks(
			'<!-- wp:query {"queryId":4,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query">'
			. '<!-- wp:gatherpress/venue-map {"showQueryEvents":true,"renderMode":"static"} /-->'
			. '</div><!-- /wp:query -->'
		);

		preg_match( '/data-wp-context="([^"]*)"/', $html, $context );
		$context = json_decode( html_entity_decode( $context[1] ), true );

		$this->assertArrayHasKey( 'markers', $context );
		$this->assertArrayNotHasKey( 'address', $context );
		$this->assertArrayNotHasKey( 'latitude', $context );
		$this->assertStringNotContainsString( '1 Main Street', $html );
	}

	/**
	 * The events' venues and their meta load in one go, not one venue at a time.
	 *
	 * @since TBD
	 *
	 * @covers ::prime_venues
	 *
	 * @return void
	 */
	public function test_get_markers_loads_venues_together(): void {
		$block = $this->make_block(
			array(
				'postType' => 'gatherpress_event',
				'perPage'  => 10,
				'inherit'  => false,
			)
		);

		for ( $i = 1; 4 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $this->make_venue() );
		}

		// The first render stores each event's location; the next one only reads.
		Venue_Map::get_markers( $block );
		wp_cache_flush();

		$queries = array();
		$record  = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};

		add_filter( 'query', $record );
		$markers = Venue_Map::get_markers( $block );
		remove_filter( 'query', $record );

		$one_post = preg_grep( '/WHERE ID = \d+/', $queries );
		$one_meta = preg_grep( '/FROM \S*postmeta WHERE post_id IN \(\d+\)/', $queries );

		$this->assertCount( 4, $markers[0]['events'] );
		$this->assertSame( array(), array_values( $one_post ), 'Venues load one at a time.' );
		$this->assertSame( array(), array_values( $one_meta ), 'Venue meta loads one venue at a time.' );
	}

	/**
	 * Calls the markers endpoint as a user with the given role.
	 *
	 * @since TBD
	 *
	 * @param string               $role The user's role.
	 * @param array<string, mixed> $body The request body.
	 *
	 * @return WP_REST_Response The response.
	 */
	private function request_markers( string $role, array $body ): WP_REST_Response {
		wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/venue-map/markers' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * The editor gets the markers of the loop's events, as the Event Query Loop picks them.
	 *
	 * @since TBD
	 *
	 * @covers ::register_endpoints
	 * @covers ::rest_markers
	 *
	 * @return void
	 */
	public function test_rest_markers_follow_the_event_query_loop(): void {
		$venue = $this->make_venue();
		$past  = $this->make_event( 'Past', $venue );

		$this->make_event( 'Upcoming', $venue );

		$start = new DateTime( '-2 days' );

		( new Event( $past ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);

		$body = array(
			'query'     => array(
				'postType'                => 'gatherpress_event',
				'perPage'                 => 10,
				'gatherpress_event_query' => 'past',
				// The editor has no main query, so an inherited loop maps its own query.
				'inherit'                 => true,
			),
			'queryId'   => 7,
			'namespace' => 'gatherpress-event-query',
		);

		$response = $this->request_markers( 'editor', $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'Past' ), wp_list_pluck( $response->get_data()[0]['events'], 'title' ) );

		$body['query']['gatherpress_event_query'] = 'upcoming';

		$this->assertSame(
			array( 'Upcoming' ),
			wp_list_pluck( $this->request_markers( 'editor', $body )->get_data()[0]['events'], 'title' )
		);
	}

	/**
	 * Only people who can edit posts read the markers this way.
	 *
	 * @since TBD
	 *
	 * @covers ::register_endpoints
	 *
	 * @return void
	 */
	public function test_rest_markers_need_a_user_who_edits_posts(): void {
		$body = array( 'query' => array( 'postType' => 'gatherpress_event' ) );

		$this->assertSame( 403, $this->request_markers( 'subscriber', $body )->get_status() );
		$this->assertSame( 400, $this->request_markers( 'editor', array() )->get_status() );
	}
}
