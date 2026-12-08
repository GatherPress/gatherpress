<?php
/**
 * Unit tests for GatherPress\Core\Venue\Map\Provider\OSM.
 *
 * Covers the OSM-specific compositing pipeline: tile fetching,
 * render-time tile-budget short-circuiting, marker stamping, the Web
 * Mercator pixel projection, and the filterable tile URL template.
 *
 * @package GatherPress\Core\Venue\Map\Provider
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Venue\Map\Provider;

use ErrorException;
use GatherPress\Core\Settings;
use GatherPress\Core\Venue\Map;
use GatherPress\Core\Venue\Map\Carto;
use GatherPress\Core\Venue\Map\Provider\OSM;
use GatherPress\Tests\Base;
use GdImage;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_OSM.
 *
 * @coversDefaultClass \GatherPress\Core\Venue\Map\Provider\OSM
 */
class Test_OSM extends Base {

	/**
	 * Minimal valid 1×1 PNG used as a stand-in for every tile fetch.
	 * Keeping the payload tiny means tests stay fast and any code path
	 * that accidentally hits the real network shows up as a timeout.
	 *
	 * @var string
	 */
	private $tile_png;

	/**
	 * Installs the HTTP short-circuit on every test so no network is touched.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$png  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42m';
		$png .= 'NkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixed, trusted PNG payload for the tile-fetch stub.
		$this->tile_png = base64_decode( $png );

		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );
	}

	/**
	 * Removes the filter on tear-down.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );

		parent::tearDown();
	}

	/**
	 * Short-circuit every HTTP request by returning the canned tile response.
	 *
	 * @param mixed  $preempt Default false.
	 * @param array  $args    HTTP args (unused).
	 * @param string $url     Request URL (unused).
	 *
	 * @return array
	 */
	public function short_circuit_tile_requests( $preempt, $args, $url ): array {
		unset( $args, $url );

		return array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => $this->tile_png,
			'headers'  => array(),
		);
	}

	/**
	 * Slug must be `osm` — it's the value persisted in `map_platform`,
	 * filename slugs, and post-meta keys, so changing it would silently
	 * orphan every existing PNG and stored descriptor on every site.
	 *
	 * @covers ::get_slug
	 *
	 * @return void
	 */
	public function test_get_slug_returns_osm(): void {
		$this->assertSame( 'osm', ( new OSM() )->get_slug() );
	}

	/**
	 * Label is human-facing, lives in the Settings dropdown.
	 *
	 * @covers ::get_label
	 *
	 * @return void
	 */
	public function test_get_label_returns_translatable_string(): void {
		$this->assertSame( 'OpenStreetMap', ( new OSM() )->get_label() );
	}

	/**
	 * OSM must surface the CartoDB + OpenStreetMap attribution — the
	 * tile licenses require it, and the front end pulls this string into
	 * the static-map markup. Verifying both providers appear catches
	 * accidental partial-rewrite regressions.
	 *
	 * @covers ::attribution_html
	 *
	 * @return void
	 */
	public function test_attribution_html_includes_required_providers(): void {
		$html = ( new OSM() )->attribution_html();

		$this->assertStringContainsString( 'OpenStreetMap', $html );
		$this->assertStringContainsString( 'CARTO', $html );
		$this->assertStringContainsString( 'openstreetmap.org/copyright', $html );
	}

	/**
	 * `fetch_tile()` substitutes `{z}/{x}/{y}` and returns the response
	 * body on a 200.
	 *
	 * @covers ::fetch_tile
	 *
	 * @return void
	 */
	public function test_fetch_tile_returns_body_on_success(): void {
		$bytes = ( new OSM() )->fetch_tile( 12, 34, 56, 'https://example.test/{z}/{x}/{y}.png' );

		$this->assertSame( $this->tile_png, $bytes );
	}

	/**
	 * A CARTO tile request names the site as its referer, so a key
	 * restricted to the site's domain is accepted. Another host is not told.
	 *
	 * @since 0.36.2
	 *
	 * @covers ::fetch_tile
	 *
	 * @return void
	 */
	public function test_fetch_tile_sends_the_site_as_referer_to_carto(): void {
		$requests = array();
		$capture  = static function ( $preempt, $args, $url ) use ( &$requests ) {
			$requests[ $url ] = $args['headers']['Referer'] ?? null;

			return $preempt;
		};

		add_filter( 'pre_http_request', $capture, 9, 3 );

		( new OSM() )->fetch_tile( 1, 2, 3, 'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png?key=abc123' );
		( new OSM() )->fetch_tile( 1, 2, 3, 'https://example.test/{z}/{x}/{y}.png' );

		remove_filter( 'pre_http_request', $capture, 9 );

		$this->assertSame(
			home_url( '/' ),
			$requests['https://a.basemaps.cartocdn.com/light_all/1/2/3.png?key=abc123'],
			'Failed to assert a CARTO tile request names the site as its referer.'
		);
		$this->assertNull(
			$requests['https://example.test/1/2/3.png'],
			'Failed to assert another tile host is not sent a referer.'
		);
	}

	/**
	 * `fetch_tile()` returns null when the response code is non-200 — a
	 * blank patch in the composite is preferable to aborting the whole
	 * render.
	 *
	 * @covers ::fetch_tile
	 *
	 * @return void
	 */
	public function test_fetch_tile_returns_null_for_non_200(): void {
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );

		$callback = function () {
			return array(
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'body'     => '',
				'headers'  => array(),
			);
		};

		add_filter( 'pre_http_request', $callback );

		$bytes = ( new OSM() )->fetch_tile( 1, 2, 3, 'https://example.test/{z}/{x}/{y}.png' );

		remove_filter( 'pre_http_request', $callback );

		$this->assertNull( $bytes );
	}

	/**
	 * `fetch_tile()` returns null when the HTTP layer surfaces a WP_Error
	 * (DNS failure, timeout, etc.).
	 *
	 * @covers ::fetch_tile
	 *
	 * @return void
	 */
	public function test_fetch_tile_returns_null_on_wp_error(): void {
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );

		$callback = function () {
			return new WP_Error( 'http_request_failed', 'boom' );
		};

		add_filter( 'pre_http_request', $callback );

		$bytes = ( new OSM() )->fetch_tile( 1, 2, 3, 'https://example.test/{z}/{x}/{y}.png' );

		remove_filter( 'pre_http_request', $callback );

		$this->assertNull( $bytes );
	}

	/**
	 * `fetch_tile()` returns null when a 200 response has an empty body —
	 * the caller treats both shapes the same (skip the tile).
	 *
	 * @covers ::fetch_tile
	 *
	 * @return void
	 */
	public function test_fetch_tile_returns_null_for_empty_body(): void {
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );

		$callback = function () {
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => '',
				'headers'  => array(),
			);
		};

		add_filter( 'pre_http_request', $callback );

		$bytes = ( new OSM() )->fetch_tile( 1, 2, 3, 'https://example.test/{z}/{x}/{y}.png' );

		remove_filter( 'pre_http_request', $callback );

		$this->assertNull( $bytes );
	}

	/**
	 * `stamp_marker()` must paint pixels at the given coordinates —
	 * sampling the canvas before/after proves the marker actually got
	 * drawn rather than silently no-op'ing.
	 *
	 * @covers ::stamp_marker
	 *
	 * @return void
	 */
	public function test_stamp_marker_draws_at_coordinates(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$canvas = imagecreatetruecolor( 64, 64 );
		$bg     = imagecolorallocate( $canvas, 238, 238, 238 );
		imagefilledrectangle( $canvas, 0, 0, 63, 63, $bg );

		$before = imagecolorat( $canvas, 32, 32 );

		( new OSM() )->stamp_marker( $canvas, 32, 32, 1.0 );

		$after = imagecolorat( $canvas, 32, 32 );

		$this->assertNotSame( $before, $after );
	}

	/**
	 * The marker is drawn with the filtered colors, at 1x and at 2x.
	 *
	 * @since TBD
	 *
	 * @covers ::stamp_marker
	 *
	 * @return void
	 */
	public function test_stamp_marker_uses_filtered_colors(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$callback = static fn(): array => array(
			'fill'   => '#0000ff',
			'center' => '#0f0',
		);

		add_filter( 'gatherpress_static_map_marker_colors', $callback );

		$osm = new OSM();

		// Body sits between the center dot and the outline: 5px out at 1x, 10px at 2x.
		$offsets = array(
			1 => 5,
			2 => 10,
		);

		foreach ( $offsets as $scale => $offset ) {
			$canvas = imagecreatetruecolor( 64, 64 );

			$osm->stamp_marker( $canvas, 32, 32, (float) $scale );

			$this->assertSame(
				0x0000ff,
				imagecolorat( $canvas, 32 + $offset, 32 ),
				"Failed to assert the body is filtered at {$scale}x."
			);
			$this->assertSame(
				0x00ff00,
				imagecolorat( $canvas, 32, 32 ),
				"Failed to assert the center is filtered at {$scale}x."
			);
		}

		remove_filter( 'gatherpress_static_map_marker_colors', $callback );
	}

	/**
	 * Marker colors default, and a filtered color is kept only when it is
	 * a valid hex color.
	 *
	 * @since TBD
	 *
	 * @covers ::get_marker_colors
	 *
	 * @return void
	 */
	public function test_get_marker_colors(): void {
		$osm = new OSM();

		$this->assertSame( OSM::DEFAULT_MARKER_COLORS, $osm->get_marker_colors() );

		$callback = static fn(): array => array(
			'border'  => '#ABCDEF',
			'fill'    => 'red',
			'outline' => 123,
			'center'  => '#ABC',
		);

		add_filter( 'gatherpress_static_map_marker_colors', $callback );

		$this->assertSame(
			array(
				'border'  => '#abcdef',
				'fill'    => '#dc3545',
				'outline' => '#1e1e1e',
				'center'  => '#aabbcc',
			),
			$osm->get_marker_colors(),
			'Failed to assert invalid colors keep their default and short colors expand.'
		);

		remove_filter( 'gatherpress_static_map_marker_colors', $callback );
		add_filter( 'gatherpress_static_map_marker_colors', '__return_false' );

		$this->assertSame(
			OSM::DEFAULT_MARKER_COLORS,
			$osm->get_marker_colors(),
			'Failed to assert a value that is not an array keeps the defaults.'
		);

		remove_filter( 'gatherpress_static_map_marker_colors', '__return_false' );

		$object = static fn(): object => (object) array( 'fill' => '#0000ff' );

		add_filter( 'gatherpress_static_map_marker_colors', $object );

		$this->assertSame(
			OSM::DEFAULT_MARKER_COLORS,
			$osm->get_marker_colors(),
			'Failed to assert an object keeps the defaults.'
		);

		remove_filter( 'gatherpress_static_map_marker_colors', $object );
	}

	/**
	 * Filtered marker colors are checked, with the defaults as fallback.
	 *
	 * @since TBD
	 *
	 * @covers ::normalize_marker_colors
	 *
	 * @return void
	 */
	public function test_normalize_marker_colors(): void {
		$osm = new OSM();

		$this->assertSame(
			OSM::DEFAULT_MARKER_COLORS,
			Utility::invoke_hidden_method( $osm, 'normalize_marker_colors', array( 'oops' ) ),
			'Failed to assert a value that is not an array keeps the defaults.'
		);
		$this->assertSame(
			array(
				'border'  => '#aabbcc',
				'fill'    => '#0000ff',
				'outline' => '#1e1e1e',
				'center'  => '#ffffff',
			),
			Utility::invoke_hidden_method(
				$osm,
				'normalize_marker_colors',
				array(
					array(
						'border'  => '#ABC',
						'fill'    => '#0000FF',
						'outline' => 'red',
					),
				)
			),
			'Failed to assert colors are expanded, lowercased and checked.'
		);
	}

	/**
	 * A six-digit hex color allocates its RGB color.
	 *
	 * @since TBD
	 *
	 * @covers ::allocate_hex_color
	 *
	 * @return void
	 */
	public function test_allocate_hex_color(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$canvas = imagecreatetruecolor( 1, 1 );
		$osm    = new OSM();

		$color = Utility::invoke_hidden_method( $osm, 'allocate_hex_color', array( $canvas, '#dc3545' ) );

		$this->assertSame( 0xdc3545, $color );
	}

	/**
	 * Web Mercator projection: longitude 0 maps to the equator-meridian
	 * intersection, which sits exactly at the canvas mid-point at any
	 * zoom. zoom=2 → 4 tiles wide → 512 world pixels at TILE_SIZE 256.
	 *
	 * @covers ::lng_to_world_pixel
	 *
	 * @return void
	 */
	public function test_lng_to_world_pixel_matches_mercator(): void {
		$pixel = Utility::invoke_hidden_method( new OSM(), 'lng_to_world_pixel', array( 0.0, 2 ) );

		$this->assertEqualsWithDelta( 512.0, $pixel, 0.0001 );
	}

	/**
	 * Latitude 0 sits at the equator — half-way down the world raster on
	 * any zoom. zoom=2 → 1024 world pixels tall → equator at 512.
	 *
	 * @covers ::lat_to_world_pixel
	 *
	 * @return void
	 */
	public function test_lat_to_world_pixel_matches_mercator(): void {
		$pixel = Utility::invoke_hidden_method( new OSM(), 'lat_to_world_pixel', array( 0.0, 2 ) );

		$this->assertEqualsWithDelta( 512.0, $pixel, 0.0001 );
	}

	/**
	 * `gatherpress_static_map_tile_url` is the public hook for repointing
	 * at a different XYZ provider; verifying the value flows through the
	 * filter is what makes that hook a real contract.
	 *
	 * @covers ::get_tile_url_template
	 *
	 * @return void
	 */
	public function test_get_tile_url_template_is_filterable(): void {
		$override = 'https://tiles.example.test/{z}/{x}/{y}.png';

		add_filter(
			'gatherpress_static_map_tile_url',
			function () use ( $override ) {
				return $override;
			}
		);

		$template = Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' );

		remove_all_filters( 'gatherpress_static_map_tile_url' );

		$this->assertSame( $override, $template );
	}

	/**
	 * `render()` returns a finished, correctly-sized GdImage when the
	 * tile fetch succeeds. End-to-end smoke for the public contract.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_returns_canvas_at_requested_dimensions(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$canvas = ( new OSM() )->render( 40.7128, -74.0060, 12, 320, 240 );

		$this->assertInstanceOf( GdImage::class, $canvas );
		$this->assertSame( 320, imagesx( $canvas ) );
		$this->assertSame( 240, imagesy( $canvas ) );
	}

	/**
	 * `render()` for retina (density 2) doubles the canvas pixels —
	 * 320×240 logical = 640×480 actual.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_returns_doubled_canvas_for_retina_density(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$canvas = ( new OSM() )->render( 40.7128, -74.0060, 10, 320, 240, 2 );

		$this->assertInstanceOf( GdImage::class, $canvas );
		$this->assertSame( 640, imagesx( $canvas ) );
		$this->assertSame( 480, imagesy( $canvas ) );
	}

	/**
	 * Unsupported density values coerce back to 1× — `density=3` would
	 * paint at 3× canvas using only 2× tiles, which is just a wasteful
	 * upscale. Keep the canvas at 1× instead.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_coerces_unsupported_density_to_one(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$canvas = ( new OSM() )->render( 40.7128, -74.0060, 10, 320, 240, 3 );

		$this->assertInstanceOf( GdImage::class, $canvas );
		$this->assertSame( 320, imagesx( $canvas ) );
		$this->assertSame( 240, imagesy( $canvas ) );
	}

	/**
	 * When the requested zoom plus retina bump exceeds Map::ZOOM_MAX, the
	 * render is skipped (returns null) — orchestrator treats that as
	 * "no retina at this combo" without erroring.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_returns_null_when_retina_zoom_exceeds_max(): void {
		$canvas = ( new OSM() )->render( 40.7128, -74.0060, Map::ZOOM_MAX, 320, 240, 2 );

		$this->assertNull( $canvas );
	}

	/**
	 * CARTO serves raster tiles up to zoom 18, so a CARTO map above that
	 * renders from zoom 18 tiles, and its retina variant is skipped.
	 *
	 * @since 0.36.2
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_caps_carto_zoom(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$zooms  = array();
		$record = function ( $preempt, $args, $url ) use ( &$zooms ) {
			$zooms[] = (int) explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) )[2];

			return $this->short_circuit_tile_requests( $preempt, $args, $url );
		};

		add_filter( 'pre_http_request', $record, 9, 3 );

		$this->assertInstanceOf( GdImage::class, ( new OSM() )->render( 40.7128, -74.0060, 20, 320, 240 ) );
		$this->assertSame(
			array( Carto::ZOOM_MAX ),
			array_values( array_unique( $zooms ) ),
			'Failed to assert zoom 18 tiles.'
		);
		$this->assertNull(
			( new OSM() )->render( 40.7128, -74.0060, Carto::ZOOM_MAX, 320, 240, 2 ),
			'Failed to assert the retina variant past zoom 18 is skipped.'
		);

		remove_filter( 'pre_http_request', $record, 9 );
	}

	/**
	 * A tile server other than CARTO is not held to CARTO's zoom limit.
	 *
	 * @since 0.36.2
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_does_not_cap_other_tile_servers(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$zooms  = array();
		$record = function ( $preempt, $args, $url ) use ( &$zooms ) {
			$zooms[] = (int) explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) )[1];

			return $this->short_circuit_tile_requests( $preempt, $args, $url );
		};
		$tiles  = static fn(): string => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

		add_filter( 'pre_http_request', $record, 9, 3 );
		add_filter( 'gatherpress_static_map_tile_url', $tiles );

		$this->assertInstanceOf( GdImage::class, ( new OSM() )->render( 40.7128, -74.0060, 19, 320, 240 ) );
		$this->assertSame( array( 19 ), array_values( array_unique( $zooms ) ), 'Failed to assert zoom 19 tiles.' );

		remove_filter( 'pre_http_request', $record, 9 );
		remove_filter( 'gatherpress_static_map_tile_url', $tiles );
	}

	/**
	 * When the wall-clock budget is exhausted between iterations, the
	 * render loop breaks out with no tiles fetched, so there is no map to
	 * return and renders pause. Filter-driven so we don't have to wait
	 * COMPOSITE_TIME_BUDGET seconds.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_aborts_when_time_budget_exhausted(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$fetches = 0;
		$counter = function () use ( &$fetches ) {
			++$fetches;
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => $this->tile_png,
				'headers'  => array(),
			);
		};
		// Negative budget puts the deadline in the past from the first
		// iteration, forcing `break 2` before any fetch runs.
		$budget = static fn() => -1;
		$tiles  = Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' );
		$paused = OSM::TILES_FAILED_TRANSIENT . md5( $tiles . '|15' );

		delete_transient( $paused );
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		add_filter( 'pre_http_request', $counter, 10 );
		add_filter( 'gatherpress_static_map_composite_time_budget', $budget );

		$canvas = ( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 );
		$pause  = get_transient( $paused );

		delete_transient( $paused );

		remove_filter( 'gatherpress_static_map_composite_time_budget', $budget );
		remove_filter( 'pre_http_request', $counter, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		$this->assertNull( $canvas );
		$this->assertSame( 0, $fetches, 'No tiles should be fetched when the deadline is already in the past.' );
		$this->assertSame( 1, (int) $pause, 'Failed to assert a render with no tiles pauses renders.' );
	}

	/**
	 * A failed tile fetch (HTTP error → fetch_tile returns null) is
	 * skipped and the loop continues — the canvas still comes back, just
	 * with a gray patch where the tile would have gone.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_continues_past_failed_tile_fetch(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$fetches = 0;
		$fail    = function ( $preempt, $args, $url ) use ( &$fetches ) {
			// Only the first tile fails.
			return 1 === ++$fetches
				? new WP_Error( 'boom', 'tile fetch failed' )
				: $this->short_circuit_tile_requests( $preempt, $args, $url );
		};

		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		add_filter( 'pre_http_request', $fail, 10, 3 );

		$canvas = ( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 );

		remove_filter( 'pre_http_request', $fail, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		$this->assertInstanceOf(
			GdImage::class,
			$canvas,
			'Failed fetch should leave the canvas intact rather than nulling the result.'
		);
	}

	/**
	 * A response body that isn't a valid PNG is skipped — `imagecreate-
	 * fromstring()` returns false and the loop moves on without aborting
	 * the whole composite.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_continues_past_invalid_png_body(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$fetches = 0;
		$garbage = function ( $preempt, $args, $url ) use ( &$fetches ) {
			$response = $this->short_circuit_tile_requests( $preempt, $args, $url );

			// Only the first tile is not a PNG.
			if ( 1 === ++$fetches ) {
				$response['body'] = 'not a png';
			}

			return $response;
		};

		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		add_filter( 'pre_http_request', $garbage, 10, 3 );

		$canvas = ( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 );

		remove_filter( 'pre_http_request', $garbage, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		$this->assertInstanceOf( GdImage::class, $canvas );
	}

	/**
	 * A render that gets no tiles returns null, so the gray background is
	 * not saved, and renders pause before asking the tile host again.
	 *
	 * @since 0.36.2
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_returns_null_and_pauses_when_no_tile_loads(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$fetches = 0;
		$fail    = static function () use ( &$fetches ) {
			++$fetches;

			return new WP_Error( 'boom', 'tile fetch failed' );
		};

		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		add_filter( 'pre_http_request', $fail, 10 );

		$this->assertNull(
			( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 ),
			'Failed to assert a map with no tiles is not returned.'
		);
		$tiles  = Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' );
		$paused = OSM::TILES_FAILED_TRANSIENT . md5( $tiles . '|15' );

		$this->assertSame( 1, (int) get_transient( $paused ), 'Failed to assert renders pause.' );

		$fetches = 0;

		$count = function ( $preempt, $args, $url ) use ( &$fetches ) {
			++$fetches;

			return $this->short_circuit_tile_requests( $preempt, $args, $url );
		};

		remove_filter( 'pre_http_request', $fail, 10 );
		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		add_filter( 'pre_http_request', $count, 10, 3 );

		$this->assertNull(
			( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 ),
			'Failed to assert a render during the pause returns nothing.'
		);
		$this->assertSame( 0, $fetches, 'Failed to assert no tile is requested during the pause.' );
		$this->assertInstanceOf(
			GdImage::class,
			( new OSM() )->render( 37.3318, -122.0312, 16, 512, 256 ),
			'Failed to assert another tile zoom does not wait for the pause.'
		);

		remove_filter( 'pre_http_request', $count, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		Settings::get_instance()->set( 'carto_api_key', 'corrected' );

		$this->assertInstanceOf(
			GdImage::class,
			( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 ),
			'Failed to assert a new tile URL does not wait for the pause.'
		);

		Settings::get_instance()->set( 'carto_api_key', '' );
		delete_transient( $paused );

		$this->assertInstanceOf(
			GdImage::class,
			( new OSM() )->render( 37.3318, -122.0312, 15, 512, 256 ),
			'Failed to assert renders resume after the pause.'
		);
	}

	/**
	 * The cache source is the tile URL with a hash of the key, so
	 * a new key renders saved maps again, and the key's value stays out
	 * of the hash.
	 *
	 * @since 0.36.2
	 *
	 * @covers ::get_cache_source
	 *
	 * @return void
	 */
	public function test_get_cache_source(): void {
		$settings = Settings::get_instance();
		$osm      = new OSM();

		$this->assertSame( 'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png', $osm->get_cache_source() );

		$settings->set( 'carto_api_key', 'abc123' );

		$first = $osm->get_cache_source();

		$this->assertSame(
			'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png?key=' . md5( 'abc123' ),
			$first,
			'Failed to assert the key is noted as a hash.'
		);
		$this->assertStringNotContainsString( 'abc123', $first );

		$settings->set( 'carto_api_key', 'different-key' );

		$this->assertNotSame( $first, $osm->get_cache_source(), 'Failed to assert a new key changes the source.' );

		$settings->set( 'carto_api_key', '' );
	}

	/**
	 * Marker colors are part of the cache source only when they differ
	 * from the default, so saved maps with the default marker keep their hash.
	 *
	 * @since TBD
	 *
	 * @covers ::get_cache_source
	 *
	 * @return void
	 */
	public function test_get_cache_source_includes_changed_marker_colors(): void {
		$osm     = new OSM();
		$default = $osm->get_cache_source();

		$this->assertStringNotContainsString( '|marker=', $default );

		$short = static fn(): array => array( 'border' => '#FFF' );

		add_filter( 'gatherpress_static_map_marker_colors', $short );

		$this->assertSame(
			$default,
			$osm->get_cache_source(),
			'Failed to assert a short default color keeps the source.'
		);

		remove_filter( 'gatherpress_static_map_marker_colors', $short );

		$callback = static fn(): array => array( 'fill' => '#0000ff' );

		add_filter( 'gatherpress_static_map_marker_colors', $callback );

		$this->assertSame( $default . '|marker=#ffffff,#0000ff,#1e1e1e,#ffffff', $osm->get_cache_source() );

		remove_filter( 'gatherpress_static_map_marker_colors', $callback );
	}

	/**
	 * `decode_tile()` returns a GdImage when the bytes parse cleanly —
	 * happy path. Use `fetch_tile`'s short-circuit stub to source real
	 * PNG bytes so this isn't a tautology against a hand-crafted blob.
	 *
	 * @covers ::decode_tile
	 *
	 * @return void
	 */
	public function test_decode_tile_returns_image_for_valid_bytes(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$image = Utility::invoke_hidden_method(
			new OSM(),
			'decode_tile',
			array( $this->tile_png )
		);

		$this->assertInstanceOf( GdImage::class, $image );
		unset( $image );
	}

	/**
	 * `decode_tile()` returns `false` when the decode throws.
	 *
	 * `imagecreatefromstring()` itself only emits an E_WARNING for
	 * malformed bytes on most PHP builds, not a throw — and PHPUnit's
	 * `convertWarningsToExceptions` setting isn't reliably active in the
	 * wp-env test runner. To exercise the catch branch deterministically
	 * we install our own error handler for the duration of the call,
	 * which rethrows any warning as an `ErrorException` (a `Throwable`).
	 * That's exactly the shape `decode_tile()` defends against in
	 * production when WordPress core or another plugin sets up an
	 * equivalent handler.
	 *
	 * @covers ::decode_tile
	 *
	 * @return void
	 */
	public function test_decode_tile_returns_false_when_bytes_throw(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test setup, restored in finally below.
		set_error_handler(
			static function ( int $errno, string $errstr ): bool {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only handler; the exception is caught immediately by decode_tile().
				throw new ErrorException( $errstr, 0, $errno );
			},
			// Only GD's warning, not a deprecation such as PHP 8.5's for `setAccessible()` in the test helper.
			E_WARNING
		);

		try {
			$result = Utility::invoke_hidden_method(
				new OSM(),
				'decode_tile',
				array( '' )
			);
		} finally {
			restore_error_handler();
		}

		$this->assertFalse( $result );
	}

	/**
	 * `paint_tile()` happy path: fetch returns valid PNG bytes, decode
	 * yields a GdImage, and the tile gets stamped onto the canvas.
	 * Direct-invokes the private helper because xdebug doesn't always trace
	 * inside same-class private methods called from a tight render loop —
	 * see the previous gap reports against `current_screen_post_type` and
	 * the same shape here.
	 *
	 * @covers ::paint_tile
	 *
	 * @return void
	 */
	public function test_paint_tile_stamps_tile_onto_canvas(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		$tile = imagecreatetruecolor( 256, 256 );
		$red  = (int) imagecolorallocate( $tile, 255, 0, 0 );
		imagefilledrectangle( $tile, 0, 0, 255, 255, $red );
		ob_start();
		imagepng( $tile );
		$body = (string) ob_get_clean();

		$canvas = imagecreatetruecolor( 256, 256 );
		$gray   = (int) imagecolorallocate( $canvas, 238, 238, 238 );
		imagefilledrectangle( $canvas, 0, 0, 255, 255, $gray );

		$this->assertNotSame( $red, imagecolorat( $canvas, 0, 0 ), 'Failed to assert the canvas starts gray.' );

		$serve = static fn(): array => array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => $body,
			'headers'  => array(),
		);

		add_filter( 'pre_http_request', $serve, 11 );

		$painted = Utility::invoke_hidden_method(
			new OSM(),
			'paint_tile',
			array( $canvas, 0, 0, 1, 0, 0, 'https://example.test/{z}/{x}/{y}.png' )
		);

		remove_filter( 'pre_http_request', $serve, 11 );

		$this->assertTrue( $painted, 'Failed to assert a painted tile is reported.' );
		$this->assertSame( $red, imagecolorat( $canvas, 0, 0 ), 'Failed to assert the tile is copied.' );

		unset( $canvas );
	}

	/**
	 * `paint_tile()` reports false when fetch_tile yields null (HTTP
	 * error path). The canvas is untouched.
	 *
	 * @covers ::paint_tile
	 *
	 * @return void
	 */
	public function test_paint_tile_skips_when_fetch_returns_null(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		$fail = static function () {
			return new WP_Error( 'boom', 'tile fetch failed' );
		};
		add_filter( 'pre_http_request', $fail, 10 );

		$canvas = imagecreatetruecolor( 256, 256 );

		$painted = Utility::invoke_hidden_method(
			new OSM(),
			'paint_tile',
			array( $canvas, 0, 0, 1, 0, 0, 'https://example.test/{z}/{x}/{y}.png' )
		);

		remove_filter( 'pre_http_request', $fail, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		$this->assertFalse( $painted, 'Failed to assert a tile that did not load is reported.' );
		unset( $canvas );
	}

	/**
	 * `paint_tile()` reports false when decode_tile yields false (the
	 * fetched bytes aren't a valid PNG).
	 *
	 * @covers ::paint_tile
	 *
	 * @return void
	 */
	public function test_paint_tile_skips_when_decode_returns_false(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			$this->markTestSkipped( 'GD extension is not available.' );
		}

		remove_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10 );
		$garbage = static function () {
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => 'not a png',
				'headers'  => array(),
			);
		};
		add_filter( 'pre_http_request', $garbage, 10 );

		$canvas = imagecreatetruecolor( 256, 256 );

		$painted = Utility::invoke_hidden_method(
			new OSM(),
			'paint_tile',
			array( $canvas, 0, 0, 1, 0, 0, 'https://example.test/{z}/{x}/{y}.png' )
		);

		remove_filter( 'pre_http_request', $garbage, 10 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit_tile_requests' ), 10, 3 );

		$this->assertFalse( $painted, 'Failed to assert a tile that did not decode is reported.' );
		unset( $canvas );
	}

	/**
	 * A canvas needs at least one pixel on each axis, so a zero or negative
	 * dimension is unrenderable and comes back as null before GD is touched.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_returns_null_for_non_positive_dimensions(): void {
		$provider = new OSM();

		$this->assertNull(
			$provider->render( 40.7128, -74.0060, 12, 0, 240 ),
			'A zero width is unrenderable.'
		);

		$this->assertNull(
			$provider->render( 40.7128, -74.0060, 12, 320, -1 ),
			'A negative height is unrenderable.'
		);
	}

	/**
	 * The compositor's tile URL carries the CARTO key.
	 *
	 * Covers the call site rather than the helper, so dropping the wrapper
	 * call is caught.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_tile_url_template
	 *
	 * @return void
	 */
	public function test_get_tile_url_template_carries_the_key(): void {
		$settings = Settings::get_instance();

		$settings->set( 'carto_api_key', 'abc123' );

		$this->assertSame(
			'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png?key=abc123',
			Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' ),
			'Failed to assert the compositor tile URL carries the key.'
		);

		$settings->set( 'carto_api_key', '' );
	}

	/**
	 * The custom_map_tile_url setting (#1267) is used as the default, but a filter still wins.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_tile_url_template
	 *
	 * @return void
	 */
	public function test_get_tile_url_template_uses_custom_setting(): void {
		$settings = Settings::get_instance();

		$settings->set( 'custom_map_tile_url', 'https://custom.example.test/{z}/{x}/{y}.png' );

		$this->assertSame(
			'https://custom.example.test/{z}/{x}/{y}.png',
			Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' ),
			'Failed to assert the custom tile URL setting is used.'
		);

		add_filter(
			'gatherpress_static_map_tile_url',
			static function (): string {
				return 'https://filtered.example.test/{z}/{x}/{y}.png';
			}
		);

		$this->assertSame(
			'https://filtered.example.test/{z}/{x}/{y}.png',
			Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' ),
			'Failed to assert the filter still overrides the custom tile URL setting.'
		);

		remove_all_filters( 'gatherpress_static_map_tile_url' );
		$settings->set( 'custom_map_tile_url', '' );
	}

	/**
	 * A custom tile URL's `{s}` placeholder resolves to a fixed subdomain.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_tile_url_template
	 *
	 * @return void
	 */
	public function test_get_tile_url_template_resolves_subdomain_placeholder(): void {
		$settings = Settings::get_instance();

		$settings->set( 'custom_map_tile_url', 'https://{s}.tile.example.test/{z}/{x}/{y}.png' );

		$this->assertSame(
			'https://a.tile.example.test/{z}/{x}/{y}.png',
			Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' ),
			'Failed to assert the {s} placeholder resolves to a fixed subdomain.'
		);

		$settings->set( 'custom_map_tile_url', '' );
	}

	/**
	 * A custom tile URL is never keyed, even when it resolves to a CARTO host.
	 *
	 * The settings UI documents the CARTO key as "ignored when a custom tile
	 * layer URL is set above" — that has to hold regardless of which host the
	 * custom URL happens to point at.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_tile_url_template
	 *
	 * @return void
	 */
	public function test_get_tile_url_template_custom_setting_on_a_carto_host_is_not_keyed(): void {
		$settings = Settings::get_instance();

		$settings->set( 'carto_api_key', 'abc123' );
		$settings->set( 'custom_map_tile_url', 'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png' );

		$this->assertSame(
			'https://a.basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png',
			Utility::invoke_hidden_method( new OSM(), 'get_tile_url_template' ),
			'Failed to assert a custom URL on a CARTO host is left unkeyed.'
		);

		$settings->set( 'carto_api_key', '' );
		$settings->set( 'custom_map_tile_url', '' );
	}
}
