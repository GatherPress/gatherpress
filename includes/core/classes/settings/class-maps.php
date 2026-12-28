<?php
/**
 * Maps settings page for GatherPress.
 *
 * Handles the "Maps" settings page: the mapping platform, its keys and tile
 * layer, the defaults new Map blocks start with, and the cleanup of saved map
 * images. Maps show venues and the posts of Query Loops, so their settings
 * have a page of their own.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Settings;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Map\Options;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue\Map;

/**
 * Class Maps.
 *
 * Handles the "Maps" settings page for GatherPress.
 *
 * @since TBD
 *
 * @phpstan-import-type SettingsSection from Settings
 */
final class Maps extends Base {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Get the slug for the maps settings page.
	 *
	 * @since TBD
	 *
	 * @return string The slug for the maps settings page.
	 */
	protected function get_slug(): string {
		return 'maps_settings';
	}

	/**
	 * Get the name for the maps settings page.
	 *
	 * @since TBD
	 *
	 * @return string The localized name for the maps settings page.
	 */
	protected function get_name(): string {
		return __( 'Maps', 'gatherpress' );
	}

	/**
	 * Get the priority for displaying the maps settings page.
	 *
	 * Right after Venues (priority 1), before RSVP.
	 *
	 * @since TBD
	 *
	 * @return int The priority for displaying the maps settings page.
	 */
	protected function get_priority(): int {
		return 2;
	}

	/**
	 * Get sections and options for the Maps settings page.
	 *
	 * @since TBD
	 *
	 * @return array<string, SettingsSection> An array of sections and options for the Maps settings page.
	 */
	protected function get_sections(): array {
		return array(
			'maps' => array(
				'name'        => __( 'Maps', 'gatherpress' ),
				'description' => __(
					'Configure the mapping platform and defaults applied to new Map blocks.',
					'gatherpress'
				),
				'options'     => array(
					'map_platform'                => array(
						'labels'      => array(
							'name' => __( 'Mapping Platform', 'gatherpress' ),
						),
						'description' => __(
							'Select the platform you would like to render maps with.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Selected Mapping Platform:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => 'osm',
								'items'   => array(
									'osm'    => __( 'OpenStreetMap', 'gatherpress' ),
									'google' => __( 'Google Maps', 'gatherpress' ),
								),
							),
						),
					),
					'custom_map_tile_url'         => array(
						'labels'      => array(
							'name' => __( 'Custom Tile Layer URL', 'gatherpress' ),
						),
						'description' => __(
							// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full guidance sentence.
							'Optional. XYZ tile URL template (e.g. https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png) for a self-hosted or third-party tile server. Leave empty to use the built-in CARTO tiles.',
							// phpcs:enable Generic.Files.LineLength.TooLong
							'gatherpress'
						),
						'field'       => array(
							'label' => __( 'Tile layer URL:', 'gatherpress' ),
							'type'  => 'text',
							'size'  => 'regular',
						),
						'show_if'     => array(
							'map_platform' => 'osm',
						),
					),
					'custom_map_tile_attribution' => array(
						'labels'      => array(
							'name' => __( 'Custom Attribution', 'gatherpress' ),
						),
						'description' => __(
							// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full guidance sentence.
							'Optional. Plain-text attribution shown alongside the map. Leave empty for the built-in OpenStreetMap/CARTO credit.',
							// phpcs:enable Generic.Files.LineLength.TooLong
							'gatherpress'
						),
						'field'       => array(
							'label' => __( 'Attribution text:', 'gatherpress' ),
							'type'  => 'text',
							'size'  => 'regular',
						),
						'show_if'     => array(
							'map_platform' => 'osm',
						),
					),
					'carto_api_key'               => array(
						'labels'      => array(
							'name' => __( 'CARTO API Key', 'gatherpress' ),
						),
						'description' => wp_kses(
							sprintf(
								// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full key guidance sentence.
								/* translators: %s: link to CARTO's free basemap key request form. */
								__( 'Required for the default tile provider. Without a key, map tiles are watermarked. Free up to 5 million tiles a month. Ignored when a custom tile layer URL is set above. %s.', 'gatherpress' ),
								// phpcs:enable Generic.Files.LineLength.TooLong
								'<a href="https://carto.com/basemaps/apikey/"'
								. ' target="_blank" rel="noopener noreferrer">'
								. __( 'Request a free key', 'gatherpress' ) . '</a>'
							),
							array(
								'a' => array(
									'href'   => array(),
									'target' => array(),
									'rel'    => array(),
								),
							)
						),
						'field'       => array(
							'label' => __( 'CARTO API key:', 'gatherpress' ),
							'type'  => 'text',
							'size'  => 'regular',
						),
						'show_if'     => array(
							'map_platform' => 'osm',
						),
					),
					'google_maps_api_key'         => array(
						'labels'      => array(
							'name' => __( 'Google Maps API Key', 'gatherpress' ),
						),
						'description' => wp_kses(
							sprintf(
								// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full API key guidance sentence.
								/* translators: %s: link to "Get an API key" documentation. */
								__( 'Optional. Referrer-restricted Google Maps key (Maps JavaScript + Embed + Static APIs). Unlocks all map types; without a key, interactive maps show roadmap and satellite views only. %s', 'gatherpress' ),
								// phpcs:enable Generic.Files.LineLength.TooLong
								'<a href="https://developers.google.com/maps/documentation/embed/get-api-key"'
								. ' target="_blank" rel="noopener noreferrer">'
								. esc_html__( 'Get an API key', 'gatherpress' ) . '</a>'
							),
							array(
								'a' => array(
									'href'   => array(),
									'target' => array(),
									'rel'    => array(),
								),
							)
						),
						'field'       => array(
							'label' => __( 'Google Maps API key:', 'gatherpress' ),
							'type'  => 'text',
							'size'  => 'regular',
						),
						'show_if'     => array(
							'map_platform' => 'google',
						),
					),
					'map_type'                    => array(
						'labels'      => array(
							'name' => __( 'Default Map Type', 'gatherpress' ),
						),
						'description' => __(
							'Default map type for new venue map blocks.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Map type for new blocks:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => Options::DEFAULT_MAP_TYPE,
								'items'   => array(
									'roadmap'   => __( 'Roadmap', 'gatherpress' ),
									'satellite' => __( 'Satellite', 'gatherpress' ),
									'hybrid'    => __( 'Hybrid', 'gatherpress' ),
									'terrain'   => __( 'Terrain', 'gatherpress' ),
								),
							),
						),
						'show_if'     => array(
							'map_platform' => 'google',
						),
					),
					'map_render_mode'             => array(
						'labels'      => array(
							'name' => __( 'Default Render Mode', 'gatherpress' ),
						),
						'description' => __(
							'Default rendering mode applied to new venue map blocks.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Render mode for new blocks:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => Options::DEFAULT_RENDER_MODE,
								'items'   => array(
									'interactive' => __( 'Interactive', 'gatherpress' ),
									'static'      => __( 'Static image', 'gatherpress' ),
								),
							),
						),
					),
					'map_zoom'                    => array(
						'labels'      => array(
							'name' => __( 'Default Zoom Level', 'gatherpress' ),
						),
						'description' => __(
							'Default zoom applied to new venue map blocks.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Zoom level for new blocks:', 'gatherpress' ),
							'type'    => 'number',
							'size'    => 'small',
							'options' => array(
								'default' => Options::DEFAULT_ZOOM,
								'min'     => '1',
								'max'     => '20',
							),
						),
					),
					'map_height'                  => array(
						'labels'      => array(
							'name' => __( 'Default Height', 'gatherpress' ),
						),
						'description' => __(
							'Default pixel height for new venue map blocks. Leave empty for auto.',
							'gatherpress'
						),
						'field'       => array(
							'label'       => __( 'Height for new blocks (px):', 'gatherpress' ),
							'type'        => 'number',
							'size'        => 'small',
							'placeholder' => __( 'Auto', 'gatherpress' ),
							'allow_empty' => true,
							'options'     => array(
								'default' => '',
								'min'     => '0',
								'max'     => (string) Map::HEIGHT_MAX,
							),
						),
					),
					'map_aspect_ratio'            => array(
						'labels'      => array(
							'name' => __( 'Default Aspect Ratio', 'gatherpress' ),
						),
						'description' => __(
							'Default aspect ratio for new venue map blocks. Used to derive any auto dimension.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Aspect ratio for new blocks:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => Options::DEFAULT_ASPECT_RATIO,
								'items'   => array(
									'2/1'  => __( '2:1 (landscape)', 'gatherpress' ),
									'16/9' => __( '16:9 (wide)', 'gatherpress' ),
									'3/2'  => __( '3:2 (classic)', 'gatherpress' ),
									'4/3'  => __( '4:3 (standard)', 'gatherpress' ),
									'1/1'  => __( '1:1 (square)', 'gatherpress' ),
								),
							),
						),
					),
					'map_scale'                   => array(
						'labels'      => array(
							'name' => __( 'Default Scale', 'gatherpress' ),
						),
						'description' => __(
							'Default fit for static map images. Interactive maps fill their container automatically.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Scale for new blocks:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => Options::DEFAULT_SCALE,
								'items'   => array(
									'cover'   => __( 'Cover', 'gatherpress' ),
									'contain' => __( 'Contain', 'gatherpress' ),
									'fill'    => __( 'Fill', 'gatherpress' ),
								),
							),
						),
					),
					'static_map_cleanup'          => array(
						'labels'      => array(
							'name' => __( 'Unused Map Image Cleanup', 'gatherpress' ),
						),
						'description' => __(
							'How often to remove saved map images that no venue uses. Maps in use are kept.',
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Remove unused map images:', 'gatherpress' ),
							'type'    => 'select',
							'options' => array(
								'default' => 'weekly',
								'items'   => array(
									'daily'  => __( 'Daily', 'gatherpress' ),
									'weekly' => __( 'Weekly', 'gatherpress' ),
									'never'  => __( 'Never', 'gatherpress' ),
								),
							),
						),
					),
				),
			),
		);
	}
}
