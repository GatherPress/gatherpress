<?php
/**
 * The options a map can have, with their defaults and limits.
 *
 * Shared by the Map block, its render template, the map settings, and the
 * static map providers, none of which depend on where a map's places come
 * from.
 *
 * @package GatherPress\Core\Map
 * @since TBD
 */

namespace GatherPress\Core\Map;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Options.
 *
 * @since TBD
 */
final class Options {

	/**
	 * Default `renderMode` attribute for the Map block.
	 *
	 * @since TBD
	 * @var string
	 */
	const DEFAULT_RENDER_MODE = 'interactive';

	/**
	 * Default zoom level. Used by the generator and the block.
	 *
	 * @since TBD
	 * @var int
	 */
	const DEFAULT_ZOOM = 16;

	/**
	 * Default height (in pixels). Used by the generator and the block.
	 *
	 * @since TBD
	 * @var int
	 */
	const DEFAULT_HEIGHT = 300;

	/**
	 * Bounds for the zoom level.
	 *
	 * Matches what the block's editor RangeControl exposes. Enforced
	 * server-side as well so a filter override, hand-edited block attribute,
	 * or bad Settings row can't drive the generator to render a useless
	 * world-view (zoom 0) or crash out on a value the tile provider won't
	 * serve (zoom 30).
	 *
	 * @since TBD
	 * @var int
	 */
	const ZOOM_MIN = 1;

	/**
	 * See self::ZOOM_MIN.
	 *
	 * @since TBD
	 * @var int
	 */
	const ZOOM_MAX = 20;

	/**
	 * Default aspect ratio string used when the block's `aspectRatio`
	 * attribute is empty or unparsable. Format matches the CSS
	 * `aspect-ratio` property so the same value can drive the server-side
	 * width derivation and the client-side CSS on the interactive wrapper.
	 *
	 * @since TBD
	 * @var string
	 */
	const DEFAULT_ASPECT_RATIO = '2/1';

	/**
	 * Default `scale` (CSS `object-fit`) applied to the static map image.
	 * `cover` crops the PNG to fill the wrapper without distortion.
	 *
	 * @since TBD
	 * @var string
	 */
	const DEFAULT_SCALE = 'cover';

	/**
	 * Allow-listed values for the `scale` block attribute — mirrors the
	 * three `object-fit` keywords the block's Inspector exposes. Any other
	 * value falls back to `DEFAULT_SCALE` at render time so a hand-edited
	 * block attribute can't smuggle arbitrary CSS into the inline style.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const SCALE_OPTIONS = array( 'cover', 'contain', 'fill' );

	/**
	 * Anchored regex matching a CSS-style aspect-ratio value (e.g. `16/9`
	 * or `4:3`). Used by the REST validators and the render template so
	 * they can never drift apart. Requires at least one non-zero digit on
	 * each side so a degenerate `0/9` / `9/0` — which CSS would treat as
	 * `auto` — can't slip through.
	 *
	 * @since TBD
	 * @var string
	 */
	const ASPECT_RATIO_PATTERN = '#\A\s*[1-9][0-9]*\s*[/:]\s*[1-9][0-9]*\s*\z#';

	/**
	 * Default `type` attribute for the Map block.
	 *
	 * Google Maps–specific (roadmap / satellite / hybrid / terrain). The OSM
	 * provider only renders `roadmap`.
	 *
	 * @since TBD
	 * @var string
	 */
	const DEFAULT_MAP_TYPE = 'roadmap';

	/**
	 * Map types a map can be, from the Google Maps set.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const MAP_TYPES = array( 'roadmap', 'satellite', 'hybrid', 'terrain' );

	/**
	 * Pixel-density multiplier for the retina (2×) static-map variant.
	 *
	 * @since TBD
	 * @var int
	 */
	const RETINA_DENSITY = 2;

	/**
	 * Densities static maps are rendered at. Only power-of-two values give
	 * a whole-number tile-zoom offset for tile-based providers (OSM); other
	 * providers (Google) pass them through to `scale={n}`.
	 *
	 * @since TBD
	 * @var int[]
	 */
	const SUPPORTED_DENSITIES = array( 1, self::RETINA_DENSITY );

	/**
	 * Parse an aspect-ratio string (e.g. "16/9") into its float value.
	 *
	 * Accepts the CSS `aspect-ratio` format with either a slash or a
	 * colon separator. Returns null for unparsable / zero-denominator
	 * input so callers can fall back to the default.
	 *
	 * @since TBD
	 *
	 * @param string $ratio Raw aspect-ratio string.
	 *
	 * @return float|null
	 */
	public static function parse_aspect_ratio( string $ratio ): ?float {
		if ( ! preg_match( '#\A(\d+)\s*[/:]\s*(\d+)\z#', trim( $ratio ), $matches ) ) {
			return null;
		}

		$numerator   = (int) $matches[1];
		$denominator = (int) $matches[2];

		if ( $numerator <= 0 || $denominator <= 0 ) {
			return null;
		}

		return $numerator / $denominator;
	}
}
