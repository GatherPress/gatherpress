<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Map.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use DateTime;
use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Map;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Pages;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Map\Options;
use GatherPress\Core\Settings;
use GatherPress\Core\Venue\Map\Map as Venue_Map;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Core\Venue\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Map.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Map
 */
class Test_Map extends Base {

	/**
	 * A time on the first day of a test's weekly series, once it is asked for.
	 *
	 * @since TBD
	 *
	 * @var int|null
	 */
	private ?int $first_day = null;

	/**
	 * Forgets the random picks a test stored on the singleton, and removes any
	 * static map image a render left behind.
	 *
	 * A render outside a query loop can save a static map image. A leftover
	 * image would count as orphaned for the map cleanup tests in a later
	 * class.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Map::get_instance(), 'selections', array() );
		Utility::set_and_get_hidden_property( Map::get_instance(), 'open_loops', array() );
		Utility::set_and_get_hidden_property( Pages::get_instance(), 'base', null );

		$static_dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . Venue_Map::UPLOADS_SUBDIR;

		foreach ( (array) glob( $static_dir . '/*.png' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $file );
			}
		}

		parent::tear_down();
	}

	/**
	 * Creates a venue with coordinates.
	 *
	 * @param string $latitude  The venue's latitude.
	 * @param string $longitude The venue's longitude.
	 *
	 * @return string Slug of the venue's term.
	 */
	private function make_venue( string $latitude = '52.5', string $longitude = '13.4' ): string {
		$venue = $this->mock->post( array( 'post_type' => 'gatherpress_venue' ) )->get();

		update_post_meta( $venue->ID, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue->ID, 'gatherpress_latitude', $latitude );
		update_post_meta( $venue->ID, 'gatherpress_longitude', $longitude );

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
				'blockName' => 'gatherpress/map',
				'attrs'     => array( 'showQueryLoop' => true ),
			),
			array(
				'query'   => $query,
				'queryId' => 1,
			)
		);
	}

	/**
	 * Renders an interactive Venue Map for a new venue and returns its context
	 * as the view script reads it.
	 *
	 * The browser decodes the attribute's character references before the
	 * script parses the JSON, so this decodes them the same way.
	 *
	 * @since TBD
	 *
	 * @return array{attribute: string, context: array<string, mixed>} The raw attribute and the decoded context.
	 */
	private function render_venue_map_context(): array {
		$venue = $this->mock->post( array( 'post_type' => 'gatherpress_venue' ) )->get();

		update_post_meta( $venue->ID, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue->ID, 'gatherpress_latitude', '52.5' );
		update_post_meta( $venue->ID, 'gatherpress_longitude', '13.4' );

		$this->go_to( get_permalink( $venue->ID ) );

		$html = do_blocks( '<!-- wp:gatherpress/map {"renderMode":"interactive"} /-->' );

		preg_match( '/data-wp-context="([^"]*)"/', $html, $match );

		$attribute = $match[1] ?? '';

		return array(
			'attribute' => $attribute,
			'context'   => (array) json_decode( html_entity_decode( $attribute, ENT_QUOTES | ENT_HTML5 ), true ),
		);
	}

	/**
	 * The map's context reaches the script as the exact strings PHP made.
	 *
	 * A custom attribution saved as `&lt;img …&gt;` must stay that text, not
	 * become a tag when the browser decodes the attribute. The default
	 * attribution, real links built in PHP, still reaches the script as links.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_render_context_keeps_the_attribution_as_made(): void {
		$settings = Settings::get_instance();

		$settings->set(
			'custom_map_tile_attribution',
			sanitize_text_field( 'Tiles &lt;img src=x onerror=alert(1)&gt;' )
		);

		$custom = $this->render_venue_map_context();

		$settings->set( 'custom_map_tile_attribution', '' );

		$this->assertStringNotContainsString(
			'&lt;img',
			$custom['attribute'],
			'Failed to assert the attribute holds no entity for the browser to decode.'
		);
		// The JSON escape of the ampersand: a backslash, then u0026.
		$this->assertStringContainsString(
			chr( 92 ) . 'u0026lt;img',
			$custom['attribute'],
			'Failed to assert the attribute carries the ampersand as a JSON escape.'
		);
		$this->assertSame(
			'Tiles &lt;img src=x onerror=alert(1)&gt;',
			$custom['context']['mapTileAttribution'],
			'Failed to assert the script gets the custom attribution as text.'
		);

		$default = $this->render_venue_map_context();

		$this->assertSame(
			Settings::get_map_tile_attribution(),
			$default['context']['mapTileAttribution'],
			'Failed to assert the script gets the default attribution as PHP made it.'
		);
		$this->assertSame(
			2,
			substr_count( $default['context']['mapTileAttribution'], '<a href=' ),
			'Failed to assert the default attribution still carries its two links.'
		);
	}

	/**
	 * Events at one venue share a marker; events without a public location are left out.
	 *
	 * @covers ::get_markers
	 * @covers ::prime_venues
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_get_markers_groups_by_location_and_skips_unlocated(): void {
		$venue = $this->make_venue();

		$this->make_event( 'One', $venue );
		$this->make_event( 'Two', $venue );
		$this->make_event( 'Secret', $venue, 'password' );
		$this->make_event( 'Nowhere' );

		$markers = Map::get_markers(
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
	 * A marker has the event's title as plain text, and a lone `<` doesn't cut it short.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_gives_plain_text_titles(): void {
		// An administrator's title is saved as typed, with a `<` that isn't encoded.
		kses_remove_filters();

		$this->make_event( 'I <3 <em>Live</em> Q&A', $this->make_venue() );

		$markers = Map::get_markers(
			$this->make_block(
				array(
					'postType' => 'gatherpress_event',
					'perPage'  => 10,
					'inherit'  => false,
				)
			)
		);

		$this->assertCount( 1, $markers );
		$this->assertSame( 'I <3 Live Q&A', $markers[0]['label'] );
		$this->assertSame( 'I <3 Live Q&A', $markers[0]['events'][0]['title'] );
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
		$this->assertCount( 1, Map::get_markers( $block ) );

		$venue_post = get_page_by_path( ltrim( $venue, '_' ), OBJECT, 'gatherpress_venue' );

		wp_update_post(
			array(
				'ID'          => $venue_post->ID,
				'post_status' => 'private',
			)
		);

		$this->assertSame( array(), Map::get_markers( $block ) );
	}

	/**
	 * An inherited Query Loop maps the posts of the main query.
	 *
	 * @covers ::get_markers
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_get_markers_reads_the_main_query_when_inherited(): void {
		$event_id = $this->make_event( 'Main', $this->make_venue() );

		$this->go_to( get_permalink( $event_id ) );

		$markers = Map::get_markers( $this->make_block( array( 'inherit' => true ) ) );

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
			. '<!-- wp:gatherpress/map {"showQueryLoop":true,"renderMode":"static"} /-->'
			. '</div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'gatherpress-map--interactive', $html );
		$this->assertStringContainsString( 'hidden="hidden"', $html );
		$this->assertStringContainsString( 'data-wp-key=', $html );
		$this->assertStringContainsString( 'Mapped Meetup', $html );
		$this->assertTrue( wp_style_is( 'gatherpress-leaflet-style', 'enqueued' ) );
	}

	/**
	 * Without located events the block renders nothing.
	 *
	 * @covers ::get_markers
	 * @covers ::prime_venues
	 *
	 * @return void
	 */
	public function test_render_nothing_without_located_events(): void {
		$this->make_event( 'Nowhere' );

		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query">'
			. '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
			. '</div><!-- /wp:query -->'
		);

		$this->assertStringNotContainsString( 'gatherpress-map', $html );
	}

	/**
	 * Other geotagged posts are mapped too, unless their location is impossible.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::prime_venues
	 *
	 * @return void
	 */
	public function test_get_markers_maps_other_geotagged_posts_with_a_possible_location(): void {
		$located = $this->mock->post( array( 'post_title' => 'Located' ) )->get();
		$pole    = $this->mock->post( array( 'post_title' => 'Pole' ) )->get();
		$beyond  = $this->mock->post( array( 'post_title' => 'Beyond' ) )->get();
		$far_off = $this->mock->post( array( 'post_title' => 'Far off' ) )->get();
		$garbled = $this->mock->post( array( 'post_title' => 'Garbled' ) )->get();

		foreach ( array(
			$located->ID => array( '52.5', '13.4' ),
			$pole->ID    => array( '-90', '13.4' ),
			$beyond->ID  => array( '-91', '13.4' ),
			$far_off->ID => array( '52.5', '200' ),
			$garbled->ID => array( '52.5', 'east' ),
		) as $post_id => list( $latitude, $longitude ) ) {
			update_post_meta( $post_id, 'geo_latitude', $latitude );
			update_post_meta( $post_id, 'geo_longitude', $longitude );
			update_post_meta( $post_id, 'geo_public', 1 );
		}

		$markers = Map::get_markers(
			$this->make_block(
				array(
					'postType' => 'post',
					'perPage'  => 10,
					'inherit'  => false,
				)
			)
		);

		$this->assertEqualsCanonicalizing( array( 'Located', 'Pole' ), wp_list_pluck( $markers, 'label' ) );
	}

	/**
	 * The map follows the loop to its requested page.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_get_markers_reads_the_requested_page(): void {
		$block = $this->make_block(
			array(
				'postType' => 'gatherpress_event',
				'perPage'  => 1,
				'inherit'  => false,
				'orderBy'  => 'title',
				'order'    => 'asc',
			)
		);

		$this->make_event( 'Alpha', $this->make_venue() );
		$this->make_event( 'Bravo', $this->make_venue( '48.8', '2.3' ) );

		$this->set_url_params( array( 'query-1-page' => '2' ) );

		$markers = Map::get_markers( $block );

		$this->assertCount( 1, $markers );
		$this->assertSame( 'Bravo', $markers[0]['label'] );
		$this->assertSame( array( 48.8, 2.3 ), array( $markers[0]['latitude'], $markers[0]['longitude'] ) );
	}

	/**
	 * A random loop's map and list show the same posts, whichever renders first.
	 *
	 * @since TBD
	 *
	 * @covers ::share_random_selection
	 * @covers ::record_list_selection
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_random_loop_shares_its_selection_with_the_map(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 6 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$loop = static fn( string $inner, int $query_id ): string => do_blocks(
			'<!-- wp:query {"queryId":' . $query_id . ',"query":{"postType":"gatherpress_event","perPage":2,'
			. '"inherit":false,"orderBy":"rand"}} -->'
			. '<div class="wp-block-query">' . $inner . '</div><!-- /wp:query -->'
		);
		$map  = '<!-- wp:gatherpress/map {"showQueryLoop":true,"renderMode":"static"} /-->';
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
	 * A map of the loop's posts leaves the current post's venue out of its context.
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
			. '<!-- wp:gatherpress/map {"showQueryLoop":true,"renderMode":"static"} /-->'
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
	 * The venue map on an event's page shows nothing of a venue made private
	 * or a draft to a logged-out viewer.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_render_leaves_out_an_unpublished_venue(): void {
		$venue    = $this->make_venue();
		$host     = $this->make_event( 'Host', $venue );
		$venue_id = get_page_by_path( ltrim( $venue, '_' ), OBJECT, Venue::POST_TYPE )->ID;
		$render   = function () use ( $host ): string {
			$this->go_to( get_permalink( $host ) );
			the_post();

			return do_blocks( '<!-- wp:gatherpress/map {"renderMode":"interactive"} /-->' );
		};
		// A render outside a query loop can fetch map tiles. The test needs no network.
		$no_http = static fn(): WP_Error => new WP_Error( 'http_request_blocked', 'No network in this test.' );

		add_filter( 'pre_http_request', $no_http, 1 );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( '1 Main Street', $render(), 'A published venue is on the map.' );

		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $venue_id,
					'post_status' => $status,
				)
			);

			$this->assertSame( '', trim( $render() ), sprintf( 'A %s venue is not on the map.', $status ) );
		}

		remove_filter( 'pre_http_request', $no_http, 1 );
	}

	/**
	 * A static map links to the venue on the page, not to the link saved with the block.
	 *
	 * @since TBD
	 *
	 * @covers ::get_link
	 *
	 * @return void
	 */
	public function test_static_map_links_to_the_venue_shown(): void {
		$event = $this->make_event( 'Host', $this->make_venue() );
		// Any tile will do for the image. The test needs no network.
		$tile = static fn(): array => array(
			'response' => array( 'code' => 200 ),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A 1 pixel PNG.
			'body'     => base64_decode(
				'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
			),
		);

		add_filter( 'pre_http_request', $tile, 1 );
		$this->go_to( get_permalink( $event ) );
		the_post();

		$html = do_blocks(
			'<!-- wp:gatherpress/map {"renderMode":"static","linkDestination":"openstreetmap",'
			. '"href":"https://www.openstreetmap.org/?mlat=1\u0026mlon=2"} /-->'
		);

		remove_filter( 'pre_http_request', $tile, 1 );

		$venue = Venue_Setup::get_instance()->get_venue_post_from_event_post_id( $event );

		$this->assertStringContainsString(
			sprintf(
				'<a href="https://www.openstreetmap.org/?mlat=%1$s&#038;mlon=%2$s#map=16/%1$s/%2$s">',
				get_post_meta( $venue->ID, 'gatherpress_latitude', true ),
				get_post_meta( $venue->ID, 'gatherpress_longitude', true )
			),
			$html
		);
	}

	/**
	 * Each choice of link gives its own URL.
	 *
	 * @since TBD
	 *
	 * @covers ::get_link
	 *
	 * @return void
	 */
	public function test_get_link(): void {
		$link = static fn( string $destination, string $latitude = '52.5' ): string => Map::get_link(
			array(
				'linkDestination' => $destination,
				'href'            => 'https://example.org/saved',
				'zoom'            => 12,
			),
			$latitude,
			'-13.4'
		);

		$this->assertSame( 'https://www.google.com/maps/?q=52.5,-13.4&z=12', $link( 'google' ) );
		$this->assertSame(
			'https://www.openstreetmap.org/?mlat=52.5&mlon=-13.4#map=12/52.5/-13.4',
			$link( 'openstreetmap' )
		);
		$this->assertSame( 'https://example.org/saved', $link( 'custom' ) );
		$this->assertSame( '', $link( 'none' ) );
		$this->assertSame( '', $link( 'google', '' ), 'A venue without a latitude has no map to link to.' );
		$this->assertSame(
			'',
			Map::get_link( array( 'linkDestination' => 'google' ), '1', '' ),
			'A venue without a longitude has no map to link to.'
		);
		$this->assertSame( '', Map::get_link( array(), '1', '2' ) );
		$this->assertSame( '', Map::get_link( array( 'linkDestination' => 'custom' ), '1', '2' ) );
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
		Map::get_markers( $block );
		wp_cache_flush();

		$queries = array();
		$record  = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;

			return $query;
		};

		add_filter( 'query', $record );
		$markers = Map::get_markers( $block );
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

		$request = new WP_REST_Request( 'POST', '/gatherpress/v1/map/markers' );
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

	/**
	 * The event titles a rendered loop lists, and those each of its maps marks.
	 *
	 * @since TBD
	 *
	 * @param string $html The rendered loop.
	 *
	 * @return array{listed: string[], mapped: array<int, string[]>}
	 */
	private function read_loop( string $html ): array {
		preg_match_all( '/<h2[^>]*>(Event \d+)<\/h2>/', $html, $listed );
		preg_match_all( '/data-wp-context="([^"]*)"/', $html, $contexts );

		$mapped = array();

		foreach ( $contexts[1] as $context ) {
			$markers  = json_decode( html_entity_decode( $context ), true )['markers'] ?? array();
			$mapped[] = wp_list_pluck( $markers[0]['events'] ?? array(), 'title' );
		}

		return array(
			'listed' => $listed[1],
			'mapped' => $mapped,
		);
	}

	/**
	 * An Event Query Loop at random shares its pick too, though it passes the order as a list.
	 *
	 * @since TBD
	 *
	 * @covers ::share_random_selection
	 * @covers ::get_rows
	 * @covers ::is_random
	 *
	 * @return void
	 */
	public function test_random_event_query_loop_shares_its_selection(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 20 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$map  = '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->';
		$list = '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->';

		// Several runs, so matching by chance can't pass the test.
		foreach ( array( 11, 12, 13, 14 ) as $query_id ) {
			$inner = 0 === $query_id % 2 ? $map . $list : $list . $map;
			$loop  = $this->read_loop(
				do_blocks(
					'<!-- wp:query {"queryId":' . $query_id . ',"namespace":"gatherpress-event-query",'
					. '"query":{"postType":"gatherpress_event","perPage":2,"inherit":false,"orderBy":"rand",'
					. '"gatherpress_event_query":"upcoming"}} -->'
					. '<div class="wp-block-query">' . $inner . '</div><!-- /wp:query -->'
				)
			);

			$this->assertCount( 2, $loop['listed'] );
			$this->assertEqualsCanonicalizing( $loop['listed'], $loop['mapped'][0] );
		}
	}

	/**
	 * Two maps in a random loop show the same posts as each other and the list.
	 *
	 * @since TBD
	 *
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_two_maps_in_a_random_loop_show_the_same_posts(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 20 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$map  = '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->';
		$loop = $this->read_loop(
			do_blocks(
				'<!-- wp:query {"queryId":21,"query":{"postType":"gatherpress_event","perPage":2,'
				. '"inherit":false,"orderBy":"rand"}} -->'
				. '<div class="wp-block-query">' . $map . $map
				. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
				. '</div><!-- /wp:query -->'
			)
		);

		$this->assertCount( 2, $loop['mapped'] );
		$this->assertSame( $loop['mapped'][0], $loop['mapped'][1] );
		$this->assertEqualsCanonicalizing( $loop['listed'], $loop['mapped'][0] );
	}

	/**
	 * Loops sharing a query ID keep their own picks.
	 *
	 * @since TBD
	 *
	 * @covers ::selection_key
	 *
	 * @return void
	 */
	public function test_random_loops_sharing_a_query_id_keep_their_own_posts(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 4 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
			$this->mock->post( array( 'post_title' => 'Post ' . $i ) )->get();
		}

		$html = do_blocks(
			'<!-- wp:query {"queryId":0,"query":{"postType":"gatherpress_event","perPage":2,"inherit":false,'
			. '"orderBy":"rand"}} -->'
			. '<div class="wp-block-query"><!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->'
			. '<!-- wp:query {"queryId":0,"query":{"postType":"post","perPage":3,"inherit":false,'
			. '"orderBy":"rand"}} -->'
			. '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
		);

		preg_match_all( '/<h2[^>]*>(Post \d+)<\/h2>/', $html, $posts );

		$this->assertCount( 3, $posts[1], 'The second loop lists its own posts.' );
	}

	/**
	 * The editor's query drops values the loop's query can't take, and caps the page size.
	 *
	 * @since TBD
	 *
	 * @covers ::sanitize_query
	 * @covers ::sanitize_tax_query
	 * @covers ::rest_markers
	 *
	 * @return void
	 */
	public function test_rest_markers_drop_bad_values_and_cap_the_page(): void {
		$this->make_event( 'Mapped', $this->make_venue() );

		$response = $this->request_markers(
			'editor',
			array(
				'query' => array(
					'postType'                => 'gatherpress_event',
					'order'                   => array( 'asc' ),
					'orderBy'                 => array( 'title' ),
					'exclude'                 => '12',
					'gatherpress_event_query' => array( 'upcoming' ),
					'categoryIds'             => '5',
					'taxQuery'                => array( 'category' => 'bad' ),
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );

		$sanitize = static fn( array $query ): array => Utility::invoke_hidden_method(
			Map::get_instance(),
			'sanitize_query',
			array( $query )
		);

		$this->assertSame( array( 'perPage' => Map::MAX_PER_PAGE ), $sanitize( array( 'perPage' => 5000 ) ) );
		$this->assertSame( array( 'perPage' => 1 ), $sanitize( array( 'perPage' => -3 ) ) );

		$this->assertSame(
			array(
				'search'   => 'hall',
				'sticky'   => 'exclude',
				'parents'  => array( 4 ),
				'taxQuery' => array(
					'category' => array( 5 ),
					'include'  => array( 'post_tag' => array( 6 ) ),
					'exclude'  => array( 'post_tag' => array( 7 ) ),
				),
				'perPage'  => 10,
			),
			$sanitize(
				array(
					'search'   => 'hall',
					'sticky'   => 'exclude',
					'parents'  => array( 4 ),
					'taxQuery' => array(
						'category' => array( 5 ),
						'post_tag' => 'bad',
						'include'  => array(
							'post_tag' => array( 6 ),
							'category' => 'bad',
						),
						'exclude'  => array(
							'post_tag' => array( 7 ),
							'category' => 'bad',
						),
					),
					'perPage'  => 10,
				)
			)
		);
		$this->assertSame(
			array( 'perPage' => (int) get_option( 'posts_per_page' ) ),
			$sanitize(
				array(
					'search'      => array( 'hall' ),
					'sticky'      => true,
					'parents'     => 4,
					'categoryIds' => '5',
					'tagIds'      => 6,
					'taxQuery'    => 'bad',
					'offset'      => 3,
				)
			),
			'Values of the wrong type go, and an offset without a page size too.'
		);

		// Without a page size, the site's own is used, within the cap.
		update_option( 'posts_per_page', 500 );

		$this->assertSame(
			array(
				'postType' => 'post',
				'exclude'  => array( 3 ),
				'perPage'  => Map::MAX_PER_PAGE,
			),
			$sanitize(
				array(
					'postType' => 'post',
					'exclude'  => array( 3 ),
				)
			)
		);
	}

	/**
	 * The hooks are set up.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Map::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'query_loop_block_query_vars',
				'priority' => 20,
				'callback' => array( $instance, 'share_random_selection' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'posts_pre_query',
				'priority' => 10,
				'callback' => array( $instance, 'reuse_random_selection' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'the_posts',
				'priority' => 10,
				'callback' => array( $instance, 'record_list_selection' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/query',
				'priority' => 10,
				'callback' => array( $instance, 'forget_random_selection' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_data',
				'priority' => 10,
				'callback' => array( $instance, 'follow_placement' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_data',
				'priority' => 10,
				'callback' => array( $instance, 'open_loop' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'block_type_metadata',
				'priority' => 10,
				'callback' => array( $instance, 'apply_block_attribute_defaults' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'rest_api_init',
				'priority' => 10,
				'callback' => array( $instance, 'register_endpoints' ),
			),
			array(
				'type'     => 'filter',
				'name'     => Assets::CONFIG_FILTER,
				'priority' => 10,
				'callback' => array( $instance, 'add_script_config' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * JavaScript gets the options a map can have, so they aren't stated twice.
	 *
	 * @since TBD
	 *
	 * @covers ::add_script_config
	 *
	 * @return void
	 */
	public function test_add_script_config(): void {
		$this->assertSame(
			array(
				'other'                 => 1,
				'mapDefaultAspectRatio' => Options::DEFAULT_ASPECT_RATIO,
				'mapDefaultHeight'      => Options::DEFAULT_HEIGHT,
				'mapDefaultScale'       => Options::DEFAULT_SCALE,
				'mapDefaultType'        => Options::DEFAULT_MAP_TYPE,
				'mapHeightRange'        => array(
					'min' => Venue_Map::HEIGHT_MIN,
					'max' => Venue_Map::HEIGHT_MAX,
				),
				'mapScaleOptions'       => Options::SCALE_OPTIONS,
				'mapTypes'              => Options::MAP_TYPES,
				'mapWidthRange'         => array(
					'min' => Venue_Map::WIDTH_MIN,
					'max' => Venue_Map::WIDTH_MAX,
				),
				'mapZoomRange'          => array(
					'min' => Options::ZOOM_MIN,
					'max' => Options::ZOOM_MAX,
				),
			),
			Map::get_instance()->add_script_config( array( 'other' => 1 ) )
		);
	}

	/**
	 * A random loop listing each occurrence of repeating events shows the map's exact rows, occurrences included.
	 *
	 * @since TBD
	 *
	 * @covers ::share_random_selection
	 * @covers ::reuse_random_selection
	 * @covers ::record_list_selection
	 * @covers ::selection_of
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_random_loop_of_occurrences_shares_its_rows(): void {
		$venue = $this->make_venue();

		foreach ( array( 'MO', 'TH' ) as $day ) {
			$event_id = $this->factory->post->create(
				array(
					'post_type'   => Event::POST_TYPE,
					'post_title'  => 'Event ' . $day,
					'post_status' => 'draft',
				)
			);

			( new Event( $event_id ) )->rules()->replace(
				array(
					array(
						'starts_on' => gmdate( 'Y-m-d', strtotime( '+7 days' ) ),
						'rrule'     => 'FREQ=WEEKLY;BYDAY=' . $day,
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
				)
			);
			wp_update_post(
				array(
					'ID'          => $event_id,
					'post_status' => 'publish',
				)
			);
			wp_set_object_terms( $event_id, $venue, Venue::TAXONOMY );
		}

		// Built, so the loop can list each occurrence.
		delete_option( Occurrence_Index::SCHEMA_OPTION );
		Occurrence_Index::get_instance()->run_build();

		$this->assertTrue( Occurrence_Index::get_instance()->is_ready() );

		$rows   = array();
		$record = static function ( $posts, $query ) use ( &$rows ) {
			if ( Event::POST_TYPE === $query->get( 'post_type' ) && $posts ) {
				$rows[] = array(
					'list' => '' !== (string) $query->get( Map::LIST_QUERY_VAR ),
					'rows' => array_map(
						static fn( $post ): string => $post->ID . '@'
							. ( $post->gatherpress_occurrence_datetime_start_gmt ?? '' ),
						$posts
					),
				);
			}

			return $posts;
		};

		add_filter( 'posts_results', $record, 20, 2 );

		$html = do_blocks(
			'<!-- wp:query {"queryId":31,"namespace":"gatherpress-event-query","query":{"postType":"gatherpress_event",'
			. '"perPage":4,"inherit":false,"orderBy":"rand","gatherpress_event_query":"upcoming",'
			. '"gatherpress_event_per_occurrence":1}} --><div class="wp-block-query">'
			. '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
		);

		remove_filter( 'posts_results', $record, 20 );

		$map  = array_values( wp_list_filter( $rows, array( 'list' => false ) ) )[0]['rows'];
		$list = array_values( wp_list_filter( $rows, array( 'list' => true ) ) )[0]['rows'];

		$this->assertCount( 4, $map, 'A page of occurrences.' );
		$this->assertStringNotContainsString( '@,', implode( ',', $map ) . ',', 'Each row has its date.' );
		$this->assertSame( $map, $list, 'The list shows the occurrences the map picked.' );
		// Four rows from two events: at least one event shows more than one occurrence.
		$this->assertLessThan( 4, count( array_unique( array_map( 'intval', $map ) ) ) );
		$this->assertSame(
			4,
			substr_count( $html, '<li class="wp-block-post ' ),
			'The list shows the page of occurrences.'
		);
	}

	/**
	 * A random loop's pick lasts while the loop renders: shown again, or with no map, it picks anew.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_random_selection
	 * @covers ::loop_key
	 *
	 * @return void
	 */
	public function test_random_loop_forgets_its_pick_once_rendered(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 20 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$loop = '<!-- wp:query {"queryId":41,"query":{"postType":"gatherpress_event","perPage":2,'
			. '"inherit":false,"orderBy":"rand"}} --><div class="wp-block-query">'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
			. '</div><!-- /wp:query -->';
		$read = $this->read_loop( do_blocks( $loop . $loop ) );

		// Each loop's map shows its own list.
		$this->assertCount( 4, $read['listed'] );
		$this->assertEqualsCanonicalizing( array_slice( $read['listed'], 0, 2 ), $read['mapped'][0] );
		$this->assertEqualsCanonicalizing( array_slice( $read['listed'], 2 ), $read['mapped'][1] );

		// Nothing is kept for the next loop to repeat.
		$this->assertSame( array(), Utility::get_hidden_property( Map::get_instance(), 'selections' ) );

		// A loop without a map, such as one inside another loop's post template, too.
		do_blocks(
			'<!-- wp:query {"queryId":42,"query":{"postType":"gatherpress_event","perPage":2,'
			. '"inherit":false,"orderBy":"rand"}} --><div class="wp-block-query">'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '</div><!-- /wp:query -->'
		);

		$this->assertSame( array(), Utility::get_hidden_property( Map::get_instance(), 'selections' ) );
	}

	/**
	 * Where the block sits decides which map it is, as in the editor, whatever was saved.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_placement
	 *
	 * @return void
	 */
	public function test_follow_placement(): void {
		$this->make_event( 'Mapped Meetup', $this->make_venue() );

		// Written by hand, without the attribute, directly in a Query Loop.
		$html = do_blocks(
			'<!-- wp:query {"queryId":71,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query"><!-- wp:gatherpress/map /--></div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'Mapped Meetup', $html, 'It maps the loop.' );

		$instance = Map::get_instance();
		$parent   = new WP_Block( array( 'blockName' => 'gatherpress/venue' ) );
		$map      = array(
			'blockName' => Map::BLOCK_NAME,
			'attrs'     => array( 'showQueryLoop' => true ),
		);

		$this->assertFalse(
			$instance->follow_placement( $map, $map, $parent )['attrs']['showQueryLoop'],
			'Outside a Query Loop it is the Venue Map.'
		);
		$this->assertFalse( $instance->follow_placement( $map, $map )['attrs']['showQueryLoop'] );
		$this->assertSame(
			array( 'blockName' => 'core/paragraph' ),
			$instance->follow_placement( array( 'blockName' => 'core/paragraph' ), array() ),
			'Other blocks are left alone.'
		);
	}

	/**
	 * The selection filters pass along what they don't handle.
	 *
	 * @since TBD
	 *
	 * @covers ::reuse_random_selection
	 * @covers ::record_list_selection
	 *
	 * @return void
	 */
	public function test_selection_filters_pass_other_values_through(): void {
		$instance = Map::get_instance();
		$query    = new \WP_Query();

		$query->set( Map::LIST_QUERY_VAR, 'unknown:key:1' );

		$this->assertNull( $instance->record_list_selection( null, $query ) );
		$this->assertNull( $instance->reuse_random_selection( null, $query ), 'Nothing picked for this key yet.' );
		$this->assertSame(
			array( 7 ),
			$instance->reuse_random_selection( array( 7 ), $query ),
			'Another filter already answered.'
		);

		// A picked key gives its rows to a list of posts, but not to one asking for IDs.
		$post = $this->mock->post()->get();

		$query->set( Map::LIST_QUERY_VAR, 'picked:key:1' );
		$instance->record_list_selection( array( $post ), $query );

		$this->assertSame( array( $post ), $instance->reuse_random_selection( null, $query ) );

		$query->set( 'fields', 'ids' );

		$this->assertNull( $instance->reuse_random_selection( null, $query ) );
	}

	/**
	 * The editor maps a page of occurrences, as the front end lists them, not a page of events.
	 *
	 * @since TBD
	 *
	 * @covers ::rest_markers
	 *
	 * @return void
	 */
	public function test_rest_markers_map_a_page_of_occurrences(): void {
		$venue  = $this->make_venue();
		$series = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Weekly',
				'post_status' => 'draft',
			)
		);

		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '+1 day' ) ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'publish',
			)
		);
		wp_set_object_terms( $series, $venue, Venue::TAXONOMY );

		$later = $this->make_event( 'Later', $venue );
		$start = new DateTime( '+30 days' );

		( new Event( $later ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'UTC',
			)
		);

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		Occurrence_Index::get_instance()->run_build();

		$query = array(
			'postType'                => 'gatherpress_event',
			'perPage'                 => 2,
			'order'                   => 'asc',
			'orderBy'                 => 'datetime',
			'gatherpress_event_query' => 'upcoming',
		);
		$body  = array(
			'query'     => $query,
			'queryId'   => 51,
			'namespace' => 'gatherpress-event-query',
		);

		// Like the REST request the editor makes, this isn't a page request.
		set_current_screen( 'edit-page' );

		try {
			// The series' first two occurrences fill the page.
			$this->assertSame(
				array( 'Weekly', 'Weekly' ),
				wp_list_pluck( $this->request_markers( 'editor', $body )->get_data()[0]['events'], 'title' )
			);

			// A loop of all events, which doesn't filter by date, lists each event once, as the page does.
			$body['query']['gatherpress_event_query'] = 'all';

			$this->assertEqualsCanonicalizing(
				array( 'Weekly', 'Later' ),
				wp_list_pluck( $this->request_markers( 'editor', $body )->get_data()[0]['events'], 'title' )
			);

			// So does an upcoming loop set to show each event once.
			$body['query']['gatherpress_event_query']          = 'upcoming';
			$body['query']['gatherpress_event_per_occurrence'] = false;

			$this->assertEqualsCanonicalizing(
				array( 'Weekly', 'Later' ),
				wp_list_pluck( $this->request_markers( 'editor', $body )->get_data()[0]['events'], 'title' )
			);
		} finally {
			set_current_screen( 'front' );
		}
	}

	/**
	 * A random loop's sticky post, which WordPress adds to the list, is on the map too.
	 *
	 * @since TBD
	 *
	 * @covers ::record_list_selection
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_random_loop_maps_its_sticky_post(): void {
		$ids = array();

		for ( $i = 1; 30 >= $i; $i++ ) {
			$ids[] = $this->mock->post( array( 'post_title' => 'Post ' . $i ) )->get()->ID;

			update_post_meta( end( $ids ), 'geo_latitude', (string) ( 40 + $i / 10 ) );
			update_post_meta( end( $ids ), 'geo_longitude', '13.4' );
			update_post_meta( end( $ids ), 'geo_public', 1 );
		}

		stick_post( $ids[0] );

		$html = do_blocks(
			'<!-- wp:query {"queryId":61,"query":{"postType":"post","perPage":2,"inherit":false,"orderBy":"rand",'
			. '"sticky":""}} --><div class="wp-block-query">'
			. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
			. '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
			. '</div><!-- /wp:query -->'
		);

		unstick_post( $ids[0] );

		preg_match_all( '/<h2[^>]*>(Post \d+)<\/h2>/', $html, $listed );
		preg_match( '/data-wp-context="([^"]*)"/', $html, $context );

		$mapped = wp_list_pluck( json_decode( html_entity_decode( $context[1] ), true )['markers'], 'label' );

		$this->assertContains( 'Post 1', $listed[1], 'The sticky post is listed first.' );
		$this->assertEqualsCanonicalizing( $listed[1], $mapped );
	}

	/**
	 * Creates a published event that repeats every week from tomorrow, and makes the index list its occurrences.
	 *
	 * @since TBD
	 *
	 * @param string $venue          The event's venue term slug, or ''.
	 * @param string $schedule_venue The schedule's venue term slug, or '' for the event's.
	 *
	 * @return int The event's post ID.
	 */
	private function make_series( string $venue, string $schedule_venue = '' ): int {
		$series = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Weekly',
				'post_status' => 'draft',
			)
		);
		$term   = '' === $schedule_venue ? null : get_term_by( 'slug', $schedule_venue, Venue::TAXONOMY );

		if ( '' !== $venue ) {
			wp_set_object_terms( $series, $venue, Venue::TAXONOMY );
		}

		$this->assertTrue(
			( new Event( $series ) )->rules()->replace(
				array(
					array(
						'starts_on' => gmdate( 'Y-m-d', $this->first_day() ),
						'rrule'     => 'FREQ=WEEKLY',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
						'venue'     => $term->term_id ?? 0,
					),
				)
			)
		);
		wp_update_post(
			array(
				'ID'          => $series,
				'post_status' => 'publish',
			)
		);

		delete_option( Occurrence_Index::SCHEMA_OPTION );
		Occurrence_Index::get_instance()->maybe_install();
		Occurrence_Index::get_instance()->run_build();

		return $series;
	}

	/**
	 * Gives one occurrence of a weekly series a title and a venue of its own.
	 *
	 * @since TBD
	 *
	 * @param int    $series The event's post ID.
	 * @param int    $week   Which occurrence, 0 for the first.
	 * @param string $venue  The venue's term slug.
	 *
	 * @return void
	 */
	private function move_occurrence_to( int $series, int $week, string $venue ): void {
		$override = Overrides::get_instance()->save( $series, $this->occurrence_key( $week ) );

		$this->assertIsInt( $override );
		wp_update_post(
			array(
				'ID'         => $override,
				'post_title' => 'Special',
			)
		);
		wp_set_object_terms( $override, $venue, Venue::TAXONOMY );
	}

	/**
	 * The recurrence ID of an occurrence of a weekly series.
	 *
	 * @since TBD
	 *
	 * @param int $week Which occurrence, 0 for the first.
	 *
	 * @return string The recurrence ID.
	 */
	private function occurrence_key( int $week ): string {
		return gmdate( 'Ymd', $this->first_day() + $week * WEEK_IN_SECONDS ) . 'T190000';
	}

	/**
	 * The first day of a weekly series, the same all through a test, even one that runs past midnight.
	 *
	 * @since TBD
	 *
	 * @return int A time on that day.
	 */
	private function first_day(): int {
		$this->first_day ??= time() + DAY_IN_SECONDS;

		return $this->first_day;
	}

	/**
	 * The markers of an upcoming loop of three rows, a row for each occurrence.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> The markers, by coordinates.
	 */
	private function get_occurrence_markers(): array {
		$body = array(
			'query'     => array(
				'postType'                => 'gatherpress_event',
				'perPage'                 => 3,
				'order'                   => 'asc',
				'orderBy'                 => 'datetime',
				'gatherpress_event_query' => 'upcoming',
			),
			'queryId'   => 71,
			'namespace' => 'gatherpress-event-query',
		);
		$html = do_blocks(
			'<!-- wp:query ' . wp_json_encode(
				array_merge_recursive( $body, array( 'query' => array( 'inherit' => false ) ) )
			) . ' --><div class="wp-block-query"><!-- wp:gatherpress/map {"showQueryLoop":true} /--></div>'
			. '<!-- /wp:query -->'
		);

		preg_match( '/data-wp-context="([^"]*)"/', $html, $context );

		$markers = json_decode( html_entity_decode( $context[1] ?? '' ), true )['markers'] ?? array();

		// The editor's map, which the endpoint gives, is the page's.
		$this->assertEquals( $markers, $this->request_markers( 'editor', $body )->get_data() );

		return array_combine(
			array_map(
				static fn( array $marker ): string => $marker['latitude'] . ',' . $marker['longitude'],
				$markers
			),
			$markers
		);
	}

	/**
	 * Each occurrence is mapped at its own venue or its schedule's, not at the event's, as the list shows it.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::get_entry
	 * @covers ::get_rows
	 *
	 * @return void
	 */
	public function test_get_markers_maps_each_occurrence_at_its_venue(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$series = $this->make_series( $this->make_venue( '10', '20' ), $this->make_venue( '30', '40' ) );

		$this->move_occurrence_to( $series, 1, $this->make_venue( '50', '60' ) );

		$markers = $this->get_occurrence_markers();

		$this->assertSame( array( '30,40', '50,60' ), array_keys( $markers ) );
		$this->assertSame( 'Weekly and 1 more event', $markers['30,40']['label'] );
		$this->assertSame( 'Special', $markers['50,60']['label'] );

		foreach ( array(
			array( $markers['30,40']['events'][0], 0, 'Weekly' ),
			array( $markers['50,60']['events'][0], 1, 'Special' ),
			array( $markers['30,40']['events'][1], 2, 'Weekly' ),
		) as list( $event, $week, $title ) ) {
			$this->assertSame( $title, $event['title'] );
			$this->assertStringContainsStringIgnoringCase( $this->occurrence_key( $week ), $event['url'] );
			$this->assertStringContainsString(
				gmdate( 'F j, Y', strtotime( $this->occurrence_key( $week ) ) ),
				$event['label'],
				'The date tells the occurrences apart.'
			);
		}
	}

	/**
	 * A series without a venue is mapped at its schedule's.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 *
	 * @return void
	 */
	public function test_get_markers_maps_a_series_with_only_a_schedule_venue(): void {
		$this->make_series( '', $this->make_venue( '30', '40' ) );

		$markers = $this->get_occurrence_markers();

		$this->assertSame( array( '30,40' ), array_keys( $markers ) );
		$this->assertCount( 3, $markers['30,40']['events'] );
	}

	/**
	 * An occurrence at a venue that isn't public is left out, and the others stay.
	 *
	 * @since TBD
	 *
	 * @testWith [{"post_status": "private"}]
	 *           [{"post_password": "secret"}]
	 *
	 * @covers ::get_markers
	 * @covers ::get_entry
	 *
	 * @param array<string, string> $change What hides the venue.
	 *
	 * @return void
	 */
	public function test_get_markers_skips_an_occurrence_at_a_hidden_venue( array $change ): void {
		$series = $this->make_series( $this->make_venue( '10', '20' ) );
		$venue  = $this->make_venue( '50', '60' );

		$this->move_occurrence_to( $series, 1, $venue );
		wp_update_post(
			array( 'ID' => get_page_by_path( ltrim( $venue, '_' ), OBJECT, Venue::POST_TYPE )->ID ) + $change
		);

		$markers = $this->get_occurrence_markers();

		$this->assertSame( array( '10,20' ), array_keys( $markers ) );
		$this->assertSame( array( 'Weekly', 'Weekly' ), wp_list_pluck( $markers['10,20']['events'], 'title' ) );
	}

	/**
	 * A series with a password has none of its occurrences on the map.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::get_entry
	 *
	 * @return void
	 */
	public function test_get_markers_skips_the_occurrences_of_a_protected_series(): void {
		$series = $this->make_series( $this->make_venue( '10', '20' ), $this->make_venue( '30', '40' ) );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'secret',
			)
		);

		$this->assertSame( array(), $this->get_occurrence_markers() );
	}

	/**
	 * The entry of a one-off event has no date, as before, and a post without a location has no entry.
	 *
	 * @since TBD
	 *
	 * @covers ::get_entry
	 *
	 * @return void
	 */
	public function test_get_entry(): void {
		$event_id  = $this->make_event( 'Once', $this->make_venue( '10', '20' ) );
		$get_entry = static fn( int $post_id ): ?array => Utility::invoke_hidden_method(
			Map::get_instance(),
			'get_entry',
			array( $post_id )
		);

		Geo_Sync::get_instance()->maybe_refresh( $event_id );

		$this->assertSame(
			array(
				'latitude'  => 10.0,
				'longitude' => 20.0,
				'event'     => array(
					'title' => 'Once',
					'url'   => get_permalink( $event_id ),
				),
			),
			$get_entry( $event_id )
		);
		$this->assertNull( $get_entry( $this->make_event( 'Nowhere' ) ) );

		// A list's row of a one-off event carries its date as an occurrence too.
		$occurrence = ( new Event( $event_id ) )->occurrences()->primary();

		$this->assertNotNull( $occurrence );
		$this->assertArrayNotHasKey(
			'label',
			Current::get_instance()->with(
				$event_id,
				$occurrence,
				static fn(): array => $get_entry( $event_id )['event']
			)
		);
	}

	/**
	 * On an editor's preview of a repeating event, whose own link stays plain, its occurrences on the map have theirs.
	 *
	 * @since TBD
	 *
	 * @covers ::get_markers
	 * @covers ::get_row_entry
	 *
	 * @return void
	 */
	public function test_get_markers_links_occurrences_on_a_preview_of_their_event(): void {
		$series = $this->make_series( $this->make_venue( '10', '20' ) );
		$plain  = get_permalink( $series );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->go_to( add_query_arg( 'preview', 'true', $plain ) );
		Pages::get_instance()->resolve();
		the_post();

		$page = get_post();
		$urls = wp_list_pluck( $this->get_occurrence_markers()['10,20']['events'], 'url' );

		$this->assertCount( 3, $urls );

		foreach ( $urls as $week => $url ) {
			$this->assertStringContainsString( $this->occurrence_key( $week ), $url );
		}

		$this->assertSame( $page, $GLOBALS['post'], 'The page has its own post back.' );
		$this->assertSame( $plain, get_permalink(), 'The page keeps its plain link.' );

		$row = clone $page;

		$this->assertStringContainsString(
			$this->occurrence_key( 0 ),
			Utility::invoke_hidden_method( Map::get_instance(), 'get_row_entry', array( $row ) )['event']['url']
		);
	}

	/**
	 * A row's venue terms are its event's and its occurrence's, so both venues load together.
	 *
	 * @since TBD
	 *
	 * @covers ::get_row_terms
	 *
	 * @return void
	 */
	public function test_get_row_terms(): void {
		$hall    = $this->make_venue();
		$theater = $this->make_venue();
		$series  = $this->make_series( $hall, $theater );
		$slugs   = static fn( WP_Post $row ): array => wp_list_pluck(
			Utility::invoke_hidden_method( Map::get_instance(), 'get_row_terms', array( $row ) ),
			'slug'
		);

		$row = clone get_post( $series );

		foreach ( Current::from_occurrence(
			( new Event( $series ) )->occurrences()->find( $this->occurrence_key( 0 ) )
		) as $field => $value ) {
			$row->{Current::PROPERTY_PREFIX . $field} = $value;
		}

		$this->assertSame( array( $hall, $theater ), $slugs( $row ) );
		$this->assertSame( array(), $slugs( get_post( $this->make_event( 'Nowhere' ) ) ) );
	}

	/**
	 * Without a setting, a loop lists each occurrence where it filters by date, as the page does.
	 *
	 * @since TBD
	 *
	 * @covers ::lists_each_occurrence
	 *
	 * @return void
	 */
	public function test_lists_each_occurrence(): void {
		$lists_each_occurrence = static fn( array $query ): bool => Utility::invoke_hidden_method(
			Map::get_instance(),
			'lists_each_occurrence',
			array( $query )
		);

		$this->assertTrue( $lists_each_occurrence( array() ), 'Upcoming, by default.' );
		$this->assertTrue( $lists_each_occurrence( array( 'gatherpress_event_query' => 'upcoming' ) ) );
		$this->assertTrue( $lists_each_occurrence( array( 'gatherpress_event_query' => 'past' ) ) );
		$this->assertFalse( $lists_each_occurrence( array( 'gatherpress_event_query' => 'all' ) ) );
		$this->assertTrue(
			$lists_each_occurrence(
				array(
					'gatherpress_event_query' => 'all',
					'gatherpress_date_range'  => 'this_month',
				)
			)
		);
		$this->assertTrue(
			$lists_each_occurrence(
				array(
					'gatherpress_event_query' => 'all',
					'gatherpress_date_range'  => 'custom',
					'gatherpress_date_after'  => '2026-01-01',
				)
			)
		);
		$this->assertFalse(
			$lists_each_occurrence(
				array(
					'gatherpress_event_query' => 'all',
					'gatherpress_date_range'  => 'custom',
				)
			),
			'A custom range without occurrences filters nothing.'
		);
	}

	/**
	 * A loop nested in another with the same key leaves the outer loop's pick for its map.
	 *
	 * @since TBD
	 *
	 * @covers ::open_loop
	 * @covers ::forget_random_selection
	 *
	 * @return void
	 */
	public function test_nested_loop_with_the_same_key_keeps_the_outer_pick(): void {
		$venue = $this->make_venue();

		for ( $i = 1; 20 >= $i; $i++ ) {
			$this->make_event( 'Event ' . $i, $venue );
		}

		$attrs = '{"queryId":81,"query":{"postType":"gatherpress_event","perPage":2,"inherit":false,"orderBy":"rand"}}';
		$read  = $this->read_loop(
			do_blocks(
				'<!-- wp:query ' . $attrs . ' --><div class="wp-block-query">'
				. '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
				. '<!-- wp:query ' . $attrs . ' --><div class="wp-block-query">'
				. '<!-- wp:paragraph --><p>Inside</p><!-- /wp:paragraph --></div><!-- /wp:query -->'
				. '<!-- wp:gatherpress/map {"showQueryLoop":true} /-->'
				. '</div><!-- /wp:query -->'
			)
		);

		$this->assertEqualsCanonicalizing( $read['listed'], $read['mapped'][0] );
		// Forgotten at the end.
		$this->assertSame( array(), Utility::get_hidden_property( Map::get_instance(), 'selections' ) );
		$this->assertSame( array(), Utility::get_hidden_property( Map::get_instance(), 'open_loops' ) );
	}

	/**
	 * Finishing one loop forgets only that loop's picks, and only Query Loops are tracked.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_random_selection
	 * @covers ::loop_key
	 * @covers ::open_loop
	 *
	 * @return void
	 */
	public function test_forget_random_selection_keeps_other_loops(): void {
		$instance = Map::get_instance();
		$loop_key = static fn( $query_id, $query ): string => Utility::invoke_hidden_method(
			$instance,
			'loop_key',
			array( $query_id, $query )
		);
		$query    = array( 'postType' => 'post' );

		$this->assertSame( '3:' . md5( (string) wp_json_encode( $query ) ) . ':', $loop_key( 3, $query ) );

		$picked = array(
			'posts'         => array(),
			'found_posts'   => 0,
			'max_num_pages' => 0,
		);

		Utility::set_and_get_hidden_property(
			$instance,
			'selections',
			array(
				$loop_key( 3, $query ) . '1' => $picked,
				$loop_key( 4, $query ) . '1' => $picked,
			)
		);

		$block = new WP_Block(
			array(
				'blockName' => 'core/query',
				'attrs'     => array(
					'queryId' => 3,
					'query'   => $query,
				),
			)
		);

		$instance->open_loop( array(), array(), $block );
		$instance->open_loop( array(), array(), new WP_Block( array( 'blockName' => 'core/group' ) ) );

		$this->assertCount( 1, Utility::get_hidden_property( $instance, 'open_loops' ), 'Only the Query Loop.' );
		$this->assertSame( 'html', $instance->forget_random_selection( 'html', array(), $block ) );
		$this->assertSame(
			array( $loop_key( 4, $query ) . '1' ),
			array_keys( Utility::get_hidden_property( $instance, 'selections' ) )
		);
		$this->assertSame( array(), Utility::get_hidden_property( $instance, 'open_loops' ) );
	}

	/**
	 * Coverage for apply_block_attribute_defaults — overrides the Map
	 * block.json defaults with user-chosen Settings values.
	 *
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_overrides_venue_map(): void {
		$instance = Map::get_instance();
		$settings = Settings::get_instance();

		$settings->set( 'map_render_mode', 'static' );
		$settings->set( 'map_zoom', 12 );
		$settings->set( 'map_height', 450 );
		$settings->set( 'map_scale', 'contain' );
		$settings->set( 'map_type', 'satellite' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'renderMode' => array(
					'type'    => 'string',
					'default' => 'interactive',
				),
				'zoom'       => array(
					'type'    => 'number',
					'default' => 18,
				),
				'height'     => array(
					'type'    => 'number',
					'default' => 300,
				),
				'scale'      => array(
					'type'    => 'string',
					'default' => 'cover',
				),
				'type'       => array(
					'type'    => 'string',
					'default' => 'roadmap',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame( 'static', $result['attributes']['renderMode']['default'] );
		$this->assertSame( 12, $result['attributes']['zoom']['default'] );
		$this->assertSame(
			300,
			$result['attributes']['height']['default'],
			'Height is style-driven (style.dimensions) — the Settings default must not stamp an attribute default.'
		);
		$this->assertSame( 'contain', $result['attributes']['scale']['default'] );
		$this->assertSame( 'satellite', $result['attributes']['type']['default'] );
	}

	/**
	 * A valid aspect ratio from Settings becomes the block attribute default.
	 *
	 * @since   0.36.0
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_uses_a_valid_aspect_ratio(): void {
		$instance = Map::get_instance();

		Settings::get_instance()->set( 'map_aspect_ratio', '16/9' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'aspectRatio' => array(
					'type'    => 'string',
					'default' => '4/3',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame(
			'16/9',
			$result['attributes']['aspectRatio']['default'],
			'Failed to assert a valid aspect ratio reaches the block default.'
		);
	}

	/**
	 * An unparsable aspect ratio falls through to the block.json default.
	 *
	 * @since   0.36.0
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_rejects_an_invalid_aspect_ratio(): void {
		$instance = Map::get_instance();

		Settings::get_instance()->set( 'map_aspect_ratio', 'not-a-ratio' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'aspectRatio' => array(
					'type'    => 'string',
					'default' => '4/3',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame(
			'4/3',
			$result['attributes']['aspectRatio']['default'],
			'Failed to assert an unparsable ratio leaves the block default alone.'
		);
	}

	/**
	 * A scale value outside the allow-list falls through — the block.json
	 * default stays in place. Guards against a stale or hand-edited Settings
	 * row smuggling an unexpected CSS keyword into `object-fit`.
	 *
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_rejects_invalid_scale(): void {
		$instance = Map::get_instance();
		$settings = Settings::get_instance();

		$settings->set( 'map_scale', 'none' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'scale' => array(
					'type'    => 'string',
					'default' => 'cover',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame(
			'cover',
			$result['attributes']['scale']['default'],
			'Block.json default sticks when Settings carries an invalid scale value.'
		);
	}

	/**
	 * Unrelated block metadata passes through untouched.
	 *
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_ignores_other_blocks(): void {
		$instance = Map::get_instance();
		$metadata = array(
			'name'       => 'core/paragraph',
			'attributes' => array(
				'content' => array(
					'type'    => 'string',
					'default' => '',
				),
			),
		);

		$this->assertSame( $metadata, $instance->apply_block_attribute_defaults( $metadata ) );
	}

	/**
	 * Empty / zero settings values (e.g. a never-written row) must leave the
	 * block.json default alone rather than stamping on garbage.
	 *
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_skips_empty_settings(): void {
		$instance = Map::get_instance();
		$settings = Settings::get_instance();

		$settings->set( 'map_render_mode', '' );
		$settings->set( 'map_zoom', 0 );
		$settings->set( 'map_height', '' );
		$settings->set( 'map_type', '' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'renderMode' => array(
					'type'    => 'string',
					'default' => 'interactive',
				),
				'zoom'       => array(
					'type'    => 'number',
					'default' => 18,
				),
				'height'     => array(
					'type'    => 'number',
					'default' => 300,
				),
				'type'       => array(
					'type'    => 'string',
					'default' => 'roadmap',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame( 'interactive', $result['attributes']['renderMode']['default'] );
		$this->assertSame( 18, $result['attributes']['zoom']['default'] );
		$this->assertSame( 300, $result['attributes']['height']['default'] );
		$this->assertSame( 'roadmap', $result['attributes']['type']['default'] );
	}

	/**
	 * Saved settings that are set but invalid leave the block.json defaults alone.
	 *
	 * Empty values read as the settings' defaults, so these are values that
	 * reach the validators as they are.
	 *
	 * @since TBD
	 *
	 * @covers ::apply_block_attribute_defaults
	 *
	 * @return void
	 */
	public function test_apply_block_attribute_defaults_rejects_invalid_settings(): void {
		$instance = Map::get_instance();
		$settings = Settings::get_instance();

		$settings->set( 'map_render_mode', '0' );
		$settings->set( 'map_zoom', Options::ZOOM_MAX + 1 );
		$settings->set( 'map_type', 'none' );

		$metadata = array(
			'name'       => 'gatherpress/map',
			'attributes' => array(
				'renderMode' => array(
					'type'    => 'string',
					'default' => 'static',
				),
				'zoom'       => array(
					'type'    => 'number',
					'default' => 12,
				),
				'type'       => array(
					'type'    => 'string',
					'default' => 'satellite',
				),
			),
		);

		$result = $instance->apply_block_attribute_defaults( $metadata );

		$this->assertSame( 'static', $result['attributes']['renderMode']['default'] );
		$this->assertSame( 12, $result['attributes']['zoom']['default'] );
		$this->assertSame( 'satellite', $result['attributes']['type']['default'] );
	}
}
