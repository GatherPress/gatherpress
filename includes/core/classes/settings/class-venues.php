<?php
/**
 * Venues settings page for GatherPress.
 *
 * This class handles the "Venues" settings page in GatherPress, providing
 * options for configuring the venue-related behavior of the plugin: address
 * lookup and permalinks. Map settings are on the Maps page.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 */

namespace GatherPress\Core\Settings;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Geocoding;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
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
	 * before Maps (priority 2) and RSVP (priority 3), so the tabs flow
	 * content → venue → maps → RSVP rather than relying on class-setup.php
	 * registration order.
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
	 * @since TBD The map settings moved to the Maps page.
	 *
	 * @return array<string, SettingsSection> An array of sections and options for the Venues settings page.
	 */
	protected function get_sections(): array {
		return array(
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
