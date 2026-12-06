<?php
/**
 * Render Events Map block.
 *
 * Emits the list of events as the baseline (no JavaScript required). The view
 * script module adds a Leaflet map above it, with a marker per event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Events_Map;
use GatherPress\Core\Settings;

if ( ! isset( $attributes ) || ! is_array( $attributes ) ) {
	return;
}

$gatherpress_markers = Events_Map::get_markers( $attributes );

if ( empty( $gatherpress_markers ) ) {
	return;
}

$gatherpress_center = Events_Map::parse_coordinates(
	$attributes['latitude'] ?? '',
	$attributes['longitude'] ?? ''
);
$gatherpress_height = max( 200, min( 1000, (int) ( $attributes['height'] ?? 400 ) ) );

// Leaflet's stylesheet cannot ride the view script module, so it ships as its
// own build entry, enqueued here.
$gatherpress_leaflet_asset = Assets::get_instance()->get_asset_data( 'leaflet_style' );

wp_enqueue_style(
	'gatherpress-leaflet-style',
	GATHERPRESS_CORE_URL . 'build/leaflet_style.css',
	array(),
	$gatherpress_leaflet_asset['version'] ?? GATHERPRESS_VERSION
);

$gatherpress_block_context = array(
	'markers'            => array_map(
		static fn( array $marker ): array => array(
			'title'     => $marker['title'],
			'url'       => $marker['url'],
			'latitude'  => $marker['latitude'],
			'longitude' => $marker['longitude'],
		),
		$gatherpress_markers
	),
	'center'             => $gatherpress_center,
	'height'             => $gatherpress_height,
	'pluginUrl'          => GATHERPRESS_CORE_URL,
	'mapTileUrl'         => Settings::get_map_tile_url(),
	'mapTileAttribution' => Settings::get_map_tile_attribution(),
	'i18n'               => array(
		'gestureTouch'     => __( 'Use two fingers to move the map', 'gatherpress' ),
		'gestureScroll'    => __( 'Use ctrl + scroll to zoom the map', 'gatherpress' ),
		'gestureScrollMac' => __( 'Use ⌘ + scroll to zoom the map', 'gatherpress' ),
		'tileError'        => __( 'Map could not be loaded. Please try again later.', 'gatherpress' ),
		'mapLabel'         => __( 'Map of upcoming events', 'gatherpress' ),
	),
);

printf(
	'<div %s>',
	get_block_wrapper_attributes( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already escaped by core.
		array(
			'class'               => 'gatherpress-events-map',
			'data-wp-interactive' => 'gatherpress/events-map',
			'data-wp-init'        => 'callbacks.init',
			'data-wp-context'     => (string) wp_json_encode( $gatherpress_block_context ),
		)
	)
);
?>
	<ol class="gatherpress-events-map__list">
		<?php foreach ( $gatherpress_markers as $gatherpress_marker ) : ?>
			<li>
				<a href="<?php echo esc_url( $gatherpress_marker['url'] ); ?>">
					<?php echo esc_html( $gatherpress_marker['title'] ); ?>
				</a>
			</li>
		<?php endforeach; ?>
	</ol>
</div>
