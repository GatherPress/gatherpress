<?php
/**
 * Venues settings page for GatherPress.
 *
 * This class handles the "Venues" settings page in GatherPress, providing
 * options for configuring the venue-related behavior of the plugin (mapping
 * platform today; future: static-map caching TTL, provider overrides, etc.).
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Core\Settings;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Geocoding;
use GatherPress\Core\Map\Options;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue\Map;
use GatherPress\Core\Venue\Setup;
use GatherPress\Core\Venue;

/**
 * Class Venues.
 *
 * Handles the "Venues" settings page for GatherPress.
 *
 * @since 0.34.0
 *
 * @phpstan-import-type SettingsSection from Settings
 */
final class Venues extends Base {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Get the slug for the venues settings page.
	 *
	 * @since 0.34.0
	 *
	 * @return string The slug for the venues settings page.
	 */
	protected function get_slug(): string {
		return 'venues_settings';
	}

	/**
	 * Get the name for the venues settings page.
	 *
	 * @since 0.34.0
	 *
	 * @return string The localized name for the venues settings page.
	 */
	protected function get_name(): string {
		// Read the registered plural label so the settings sub-menu
		// reflects whatever the site has filtered the post type's
		// labels to (#1612).
		return Utility::post_type_label( 'name', Venue::POST_TYPE );
	}

	/**
	 * Get the priority for displaying the venues settings page.
	 *
	 * Priority 1 places Venues immediately after Events (PHP_INT_MIN) and
	 * before Rsvp (priority 2), so the tabs flow content → venue →
	 * RSVP rather than relying on class-setup.php registration order.
	 *
	 * @since 0.34.0
	 *
	 * @return int The priority for displaying the venues settings page.
	 */
	protected function get_priority(): int {
		return 1;
	}

	/**
	 * Get sections and options for the Venues settings page.
	 *
	 * @since 0.34.0
	 *
	 * @return array<string, SettingsSection> An array of sections and options for the Venues settings page.
	 */
	protected function get_sections(): array {
		return array(
			'maps'      => array(
				'name'        => __( 'Maps', 'gatherpress' ),
				'description' => __(
					'Configure the mapping platform and defaults applied to new venue map blocks.',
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
					'venue_map_type'              => array(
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
					'venue_map_render_mode'       => array(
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
					'venue_map_zoom'              => array(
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
					'venue_map_height'            => array(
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
					'venue_map_aspect_ratio'      => array(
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
					'venue_map_scale'             => array(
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
			'geocoding' => array(
				'name'        => __( 'Geocoding', 'gatherpress' ),
				'description' => __(
					'Configure the address lookup service used for venue autocomplete and geocoding.',
					'gatherpress'
				),
				'options'     => array(
					'geocoding_provider_url'   => array(
						'labels'      => array(
							'name' => __( 'Geocoding API URL', 'gatherpress' ),
						),
						'description' => __(
							// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full guidance sentence.
							'Base URL of a Photon-API-compatible geocoding service (a self-hosted Photon instance or compatible drop-in). Leave empty to use the public Photon service.',
							// phpcs:enable Generic.Files.LineLength.TooLong
							'gatherpress'
						),
						'field'       => array(
							'label'   => __( 'Geocoding API URL:', 'gatherpress' ),
							'type'    => 'text',
							'size'    => 'regular',
							'options' => array(
								'default' => Geocoding::PHOTON_API_URL,
							),
						),
					),
					'geocoding_country_filter' => array(
						'labels'      => array(
							'name' => __( 'Country Code Filter', 'gatherpress' ),
						),
						'description' => __(
							// phpcs:disable Generic.Files.LineLength.TooLong -- One translator string for the full guidance sentence.
							'Optional. Comma-separated ISO 3166-1 alpha-2 country codes (e.g. "us,ca") to restrict geocoding results to. Leave empty for no restriction.',
							// phpcs:enable Generic.Files.LineLength.TooLong
							'gatherpress'
						),
						'field'       => array(
							'label' => __( 'Country codes:', 'gatherpress' ),
							'type'  => 'text',
							'size'  => 'regular',
						),
					),
				),
			),
			'urls'      => array(
				'name'        => __( 'Permalinks', 'gatherpress' ),
				'description' => __( 'Change permalink bases.', 'gatherpress' ),
				'options'     => array(
					'venues_url' => array(
						'labels' => array(
							'name' => Utility::post_type_label( 'name', Venue::POST_TYPE ),
						),
						'field'  => array(
							'type'    => 'text',
							'rewrite' => true,
							'label'   => sprintf(
								/* translators: %s: Plural post type label, e.g. "Venues". */
								__( 'Permalink base of %s.', 'gatherpress' ),
								Utility::post_type_label( 'name', Venue::POST_TYPE )
							),
							'options' => array(
								'default' => Setup::get_instance()->get_localized_post_type_slug(),
							),
							'preview' => array(
								'template' => 'url-rewrite-preview',
								'suffix'   => sprintf(
									/* translators: %s: Singular post type label, e.g. "Venue". */
									_x( 'sample-%s', 'URL permalink structure example for Venues.', 'gatherpress' ),
									sanitize_title( Utility::post_type_label( 'singular_name', Venue::POST_TYPE ) )
								),
							),
						),
					),
				),
			),
		);
	}
}
