<?php
/**
 * Render the Map block, as the Venue Map or the Query Loop Map.
 *
 * Emits the pre-rendered static map as the baseline (no JavaScript required).
 * When `renderMode === 'interactive'` the wrapper also carries Interactivity
 * API directives (`data-wp-init`) and a `data-wp-context` payload the view
 * script module reads to swap the `<img>` for a live Leaflet or Google map —
 * on initial load and again whenever a client-side region swap (Query Loop
 * enhanced pagination) inserts the block (#2009). When the venue has no
 * coordinates yet — e.g. a brand new venue that hasn't been geocoded — a
 * short placeholder surfaces the "map coming soon" state in place of the
 * image.
 *
 * With `showQueryLoop`, set when the block sits directly in a Query Loop,
 * the map plots the loop's posts instead. That mode is interactive only: the
 * post template below it is the list for people without JavaScript.
 *
 * The wrapper sizing model: width always comes from the container (and
 * the block's alignment) — never from a stored value.
 *
 *   - `style.dimensions.height`: CSS value written by core's dimensions
 *     support (serialization is skipped, so this template owns the
 *     output). An absent height falls back to the site-wide default
 *     from Settings → Maps; unset there too means the aspect ratio
 *     shapes the wrapper as its container width changes. Values in
 *     non-px units apply as CSS only — the static PNG treats them as
 *     auto. (Content saved before 0.35.0 carried numeric width/height
 *     attributes; the GatherPress Alpha migration rewrites those.)
 *   - `aspectRatio`: CSS-style string (e.g. "16/9"). Shapes the wrapper
 *     when no explicit height is set, and derives the static PNG's
 *     width from its height on the server.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Map as Map_Block;
use GatherPress\Core\Map\Dimensions;
use GatherPress\Core\Map\Options;
use GatherPress\Core\Settings;
use GatherPress\Core\Venue\Map;
use GatherPress\Core\Venue\Setup;

if ( ! isset( $attributes ) || ! is_array( $attributes ) ) {
	return;
}

$gatherpress_is_query = ! empty( $attributes['showQueryLoop'] ) && isset( $block->context['query'] );
$gatherpress_markers  = $gatherpress_is_query ? Map_Block::get_markers( $block ) : array();

$gatherpress_post_id     = (int) get_the_ID();
$gatherpress_post_type   = (string) get_post_type();
$gatherpress_venue_setup = Setup::get_instance();

// A map of the loop's posts shows only their markers, which leave out what
// isn't public. The current post's venue isn't shown, so it isn't read either.
$gatherpress_venue_meta = $gatherpress_is_query
	? array()
	: $gatherpress_venue_setup->get_venue_meta( $gatherpress_post_id, $gatherpress_post_type );

$gatherpress_address = (string) ( $gatherpress_venue_meta['address'] ?? '' );

if ( $gatherpress_is_query ? ! $gatherpress_markers : '' === $gatherpress_address ) {
	return;
}

$gatherpress_render_mode = ! $gatherpress_is_query
	&& 'static' === ( $attributes['renderMode'] ?? Options::DEFAULT_RENDER_MODE )
	? 'static'
	: 'interactive';
$gatherpress_zoom        = (int) ( $attributes['zoom'] ?? Options::DEFAULT_ZOOM );
$gatherpress_ratio       = (string) ( $attributes['aspectRatio'] ?? Options::DEFAULT_ASPECT_RATIO );

// The height value as authored (style.dimensions CSS string), falling
// back to the site-wide default from Settings → Maps (a pixel integer;
// '' or 0 means unset). Null = auto — the ratio shapes the wrapper. The
// px projection feeds the static-map pipeline (0 = auto; non-px units
// land as CSS only). Width is never stored: the PNG derives its width
// from height × ratio, and the wrapper takes its width from the
// container.
$gatherpress_default_height = (int) Settings::get_instance()->get( 'map_height' );
$gatherpress_height_value   = Dimensions::get_dimension_value( $attributes, 'height' )
	?? ( 0 < $gatherpress_default_height ? $gatherpress_default_height : null );
$gatherpress_raw_height     = Dimensions::parse_px_dimension( $gatherpress_height_value );

// Allow-list for the `scale` block attribute. Anything outside this set
// (a hand-edited block attr, a filter that mutates the value, a migration
// miss) falls back to `cover` so the inline style stays safe and
// predictable.
$gatherpress_scale_candidate = (string) ( $attributes['scale'] ?? Options::DEFAULT_SCALE );
$gatherpress_scale           = in_array( $gatherpress_scale_candidate, Options::SCALE_OPTIONS, true )
	? $gatherpress_scale_candidate
	: Options::DEFAULT_SCALE;

$gatherpress_map_type = (string) ( $attributes['type'] ?? Options::DEFAULT_MAP_TYPE );

$gatherpress_static_map_descriptor = $gatherpress_is_query ? null : Map::get_instance()->get_descriptor_for_post(
	$gatherpress_post_id,
	$gatherpress_post_type,
	$gatherpress_zoom,
	0,
	$gatherpress_raw_height,
	$gatherpress_ratio,
	$gatherpress_map_type
);

$gatherpress_static_map_url    = null !== $gatherpress_static_map_descriptor
	? $gatherpress_static_map_descriptor['url']
	: '';
$gatherpress_static_map_url_2x = null !== $gatherpress_static_map_descriptor
	? $gatherpress_static_map_descriptor['url_2x']
	: '';

// Hydration data sits on the outer wrapper so view.js can replace the
// wrapper's children with a live Leaflet map (the `<img>` inside is a void
// element that React can't mount into directly).
$gatherpress_wrapper_attr_args = array(
	'class'            => sprintf( 'gatherpress-map gatherpress-map--%s', $gatherpress_render_mode ),
	'data-render-mode' => $gatherpress_render_mode,
);

// Sizing rules (mirroring `wrapperStyle` in edit.js): the wrapper always
// spans its container — an explicit height stamps inline (and wins over
// the ratio); no height → CSS `aspect-ratio` shapes the wrapper as its
// container width changes. Static <img> inside uses object-fit: cover
// so the raster stays crisp at any size.
//
// The height value passes through safecss_filter_attr() because core's
// dimensions support stores raw CSS strings and
// get_block_wrapper_attributes() doesn't sanitize individual values —
// without the filter an editor-role attacker with edit_posts could
// smuggle extra declarations in via a hand-edited attribute. A rejected
// value degrades to auto (the aspect-ratio arm below picks it up).
$gatherpress_styles         = array();
$gatherpress_has_height_css = false;

if ( null !== $gatherpress_height_value ) {
	$gatherpress_height_declaration = safecss_filter_attr(
		'height:' . Dimensions::to_css_dimension( $gatherpress_height_value )
	);

	if ( '' !== $gatherpress_height_declaration ) {
		$gatherpress_styles[]       = $gatherpress_height_declaration;
		$gatherpress_has_height_css = true;
	}
}

if ( ! $gatherpress_has_height_css ) {
	// The `aspectRatio` block attr lands directly in an inline style.
	// get_block_wrapper_attributes() doesn't sanitize individual CSS
	// values, so an editor-role attacker with edit_posts could otherwise
	// stamp a payload like `1/1;background:url(...)`. Accept only the
	// narrow `N/N` or `N:N` form the block ever emits; anything else
	// falls back to the server default. The pattern is shared with the
	// REST validator so the two can never drift apart.
	$gatherpress_ratio_candidate = '' !== $gatherpress_ratio
		? $gatherpress_ratio
		: Options::DEFAULT_ASPECT_RATIO;
	$gatherpress_ratio_is_valid  = (bool) preg_match(
		Options::ASPECT_RATIO_PATTERN,
		$gatherpress_ratio_candidate
	);
	$gatherpress_styles[]        = sprintf(
		'aspect-ratio:%s',
		$gatherpress_ratio_is_valid ? $gatherpress_ratio_candidate : Options::DEFAULT_ASPECT_RATIO
	);
}

if ( ! empty( $gatherpress_styles ) ) {
	$gatherpress_wrapper_attr_args['style'] = implode( ';', $gatherpress_styles ) . ';';
}

if ( 'interactive' === $gatherpress_render_mode ) {
	$gatherpress_map_platform = (string) Settings::get_instance()->get( 'map_platform' );

	// Leaflet's stylesheet and marker images cannot ride the view script
	// module -- webpack's async CSS chunk loading does not work under ESM
	// module output -- so the styles ship as their own build entry, enqueued
	// here whenever an interactive Leaflet map renders.
	//
	// `!== 'google'` rather than `=== 'osm'` on purpose: this must match the
	// view module's own branch (google mounts Google Maps, everything else
	// mounts Leaflet), so the stylesheet ships exactly when the Leaflet path
	// runs. Checking for 'osm' would desync the two on an unset or unexpected
	// platform value -- Leaflet would still mount, just unstyled.
	// Query events fall back to Leaflet when Google has no working API key,
	// because the keyless embed can only show one pin.
	if ( $gatherpress_is_query || 'google' !== $gatherpress_map_platform ) {
		$gatherpress_leaflet_asset = Assets::get_instance()->get_asset_data( 'leaflet_style' );

		wp_enqueue_style(
			'gatherpress-leaflet-style',
			GATHERPRESS_CORE_URL . 'build/leaflet_style.css',
			array(),
			$gatherpress_leaflet_asset['version'] ?? GATHERPRESS_VERSION
		);
	}

	// Leaflet makes the marker a focusable button and names it "Marker" unless
	// told otherwise. Name it after the venue, and fall back to the address
	// (never empty here) for a venue without a title. Leaflet writes the value
	// as plain text, so decode the entities get_the_title() adds.
	$gatherpress_marker_label = trim(
		html_entity_decode(
			wp_strip_all_tags( (string) ( $gatherpress_venue_meta['name'] ?? '' ) ),
			ENT_QUOTES,
			'UTF-8'
		)
	);

	if ( '' === $gatherpress_marker_label ) {
		$gatherpress_marker_label = $gatherpress_address;
	}

	// Everything the view script module needs travels in the context payload:
	// script modules cannot import @wordpress/i18n or read the block editor's
	// config, so the tile settings and translated strings are resolved here,
	// server-side.
	$gatherpress_block_context = array(
		'address'            => $gatherpress_address,
		'markerLabel'        => $gatherpress_marker_label,
		'latitude'           => (string) ( $gatherpress_venue_meta['latitude'] ?? '' ),
		'longitude'          => (string) ( $gatherpress_venue_meta['longitude'] ?? '' ),
		'mapZoomLevel'       => $attributes['zoom'] ?? Options::DEFAULT_ZOOM,
		'mapType'            => $attributes['type'] ?? Options::DEFAULT_MAP_TYPE,
		'mapPlatform'        => $gatherpress_map_platform,
		'pluginUrl'          => GATHERPRESS_CORE_URL,
		'googleMapsApiKey'   => (string) Settings::get_instance()->get( 'google_maps_api_key' ),
		'mapTileUrl'         => Settings::get_map_tile_url(),
		'mapTileAttribution' => Settings::get_map_tile_attribution(),
		'i18n'               => array(
			'gestureTouch'     => __( 'Use two fingers to move the map', 'gatherpress' ),
			'gestureScroll'    => __( 'Use ctrl + scroll to zoom the map', 'gatherpress' ),
			'gestureScrollMac' => __( 'Use ⌘ + scroll to zoom the map', 'gatherpress' ),
			'tileError'        => __( 'Map could not be loaded. Please try again later.', 'gatherpress' ),
			/* translators: %s: full address of the venue. */
			'mapLabel'         => sprintf( __( 'Map of %s', 'gatherpress' ), $gatherpress_address ),
		),
	);

	if ( $gatherpress_is_query ) {
		// The markers take the place of the one venue.
		unset(
			$gatherpress_block_context['address'],
			$gatherpress_block_context['markerLabel'],
			$gatherpress_block_context['latitude'],
			$gatherpress_block_context['longitude']
		);

		$gatherpress_block_context['markers']          = $gatherpress_markers;
		$gatherpress_block_context['i18n']['mapLabel'] = __( 'Map of the listed posts', 'gatherpress' );

		// Hidden until the script runs, so there is no empty box without it. The key
		// remounts the map when pagination changes which events it shows. md5() only shortens it.
		$gatherpress_wrapper_attr_args['hidden']      = 'hidden';
		$gatherpress_wrapper_attr_args['data-wp-key'] = md5( (string) wp_json_encode( $gatherpress_markers ) ); // NOSONAR.
	}

	$gatherpress_wrapper_attr_args['data-wp-interactive'] = 'gatherpress/map';
	$gatherpress_wrapper_attr_args['data-wp-init']        = 'callbacks.init';
	// The JSON_HEX_* flags leave no character reference in the attribute for the
	// browser to decode, so the script gets each string exactly as PHP made it.
	// Without them, a custom attribution saved as `&lt;img …&gt;` reached
	// Leaflet's attribution control as a tag.
	$gatherpress_wrapper_attr_args['data-wp-context'] = (string) wp_json_encode(
		$gatherpress_block_context,
		JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
	);
}

printf(
	'<div %s>',
	get_block_wrapper_attributes( $gatherpress_wrapper_attr_args ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already escaped by core.
);

if ( '' !== $gatherpress_static_map_url ) {
	/* translators: %s: full address of the venue. */
	$gatherpress_alt    = sprintf( __( 'Map of %s', 'gatherpress' ), $gatherpress_address );
	$gatherpress_href   = Map_Block::get_link(
		$attributes,
		(string) ( $gatherpress_venue_meta['latitude'] ?? '' ),
		(string) ( $gatherpress_venue_meta['longitude'] ?? '' )
	);
	$gatherpress_target = (string) ( $attributes['linkTarget'] ?? '' );
	$gatherpress_rel    = (string) ( $attributes['rel'] ?? '' );

	if ( '_blank' === $gatherpress_target ) {
		// Auto-append the safety `noopener noreferrer` tokens so a user
		// only has to think about semantic rel values (nofollow, sponsored).
		$gatherpress_existing_rel = preg_split( '/\s+/', trim( $gatherpress_rel ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( array( 'noopener', 'noreferrer' ) as $gatherpress_safety_token ) {
			if ( ! in_array( $gatherpress_safety_token, $gatherpress_existing_rel, true ) ) {
				$gatherpress_existing_rel[] = $gatherpress_safety_token;
			}
		}
		$gatherpress_rel = implode( ' ', $gatherpress_existing_rel );
	}

	if ( '' !== $gatherpress_href ) {
		printf(
			'<a href="%s"%s%s>',
			esc_url( $gatherpress_href ),
			'_blank' === $gatherpress_target ? ' target="_blank"' : '',
			'' !== $gatherpress_rel ? sprintf( ' rel="%s"', esc_attr( $gatherpress_rel ) ) : ''
		);
	}

	// Emit `srcset` only when the retina variant is actually present —
	// pre-retina descriptors and sites that filtered the 2× off keep the
	// existing plain `src` output so the browser doesn't try to resolve
	// an empty 2× URL.
	if ( '' !== $gatherpress_static_map_url_2x ) {
		printf(
			'<img class="gatherpress-map__image" src="%1$s" srcset="%1$s 1x, %2$s 2x" alt="%3$s" loading="lazy" style="object-fit:%4$s;" />',
			esc_url( $gatherpress_static_map_url ),
			esc_url( $gatherpress_static_map_url_2x ),
			esc_attr( $gatherpress_alt ),
			esc_attr( $gatherpress_scale )
		);
	} else {
		printf(
			'<img class="gatherpress-map__image" src="%s" alt="%s" loading="lazy" style="object-fit:%s;" />',
			esc_url( $gatherpress_static_map_url ),
			esc_attr( $gatherpress_alt ),
			esc_attr( $gatherpress_scale )
		);
	}

	if ( '' !== $gatherpress_href ) {
		echo '</a>';
	}

	// CartoDB + OpenStreetMap attribution is required whenever the static
	// image is on display. Leaflet ships its own attribution control, so when
	// the interactive map hydrates it replaces this caption entirely.
	printf(
		'<small class="gatherpress-map__attribution">%s</small>',
		wp_kses(
			Settings::get_map_tile_attribution(),
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		)
	);
} elseif ( ! $gatherpress_is_query ) {
	printf(
		'<div class="gatherpress-map__placeholder">%s</div>',
		esc_html__( 'Map is being prepared, check back in a moment.', 'gatherpress' )
	);
}

echo '</div>';
