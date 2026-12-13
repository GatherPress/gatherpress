<?php
/**
 * Keeps map settings saved under their old names working for one release.
 *
 * The map defaults moved to the Maps settings page, and their keys changed
 * from `venue_map_*` to `map_*`. The GatherPress Alpha migration renames the
 * saved values; until it runs, a site's values are read from the old keys.
 *
 * Remove in 0.39.0.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Legacy;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Settings;
use GatherPress\Core\Settings\Network;
use GatherPress\Core\Traits\Singleton;

/**
 * Class Map_Settings.
 *
 * @since TBD
 * @deprecated TBD Use the `map_*` settings. Remove in 0.39.0.
 */
final class Map_Settings {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The old setting keys, by their new ones.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	const RENAMED = array(
		'map_render_mode'  => 'venue_map_render_mode',
		'map_zoom'         => 'venue_map_zoom',
		'map_height'       => 'venue_map_height',
		'map_aspect_ratio' => 'venue_map_aspect_ratio',
		'map_scale'        => 'venue_map_scale',
		'map_type'         => 'venue_map_type',
	);

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'option_' . Settings::OPTION_NAME, array( $this, 'read_old_keys' ) );
		add_filter( 'site_option_' . Settings::OPTION_NAME, array( $this, 'read_old_keys' ) );
		add_filter( 'site_option_' . Network::OPTION_NAME, array( $this, 'inherit_new_keys' ) );
		add_filter( 'pre_update_option_' . Settings::OPTION_NAME, array( $this, 'drop_old_keys' ) );
		add_filter( 'pre_update_site_option_' . Settings::OPTION_NAME, array( $this, 'drop_old_keys' ) );
	}

	/**
	 * Renames the old keys in a set of settings, as in an imported export.
	 *
	 * A new key that's present wins, even empty, as an empty height means
	 * Auto. The old keys are dropped.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $settings The settings.
	 *
	 * @return array<string, mixed> The settings under their new keys.
	 */
	public static function rename_old_keys( array $settings ): array {
		foreach ( self::RENAMED as $new => $old ) {
			if ( ! array_key_exists( $old, $settings ) ) {
				continue;
			}

			if ( ! array_key_exists( $new, $settings ) ) {
				$settings[ $new ] = $settings[ $old ];
			}

			unset( $settings[ $old ] );
		}

		return $settings;
	}

	/**
	 * Gives a setting saved only under its old key to its new key.
	 *
	 * A value saved under the new key wins, so the setting reads as it was set
	 * last on the Maps page.
	 *
	 * @since TBD
	 *
	 * @param mixed $settings The saved settings.
	 *
	 * @return mixed The settings, with old values under their new keys.
	 */
	public function read_old_keys( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		foreach ( self::RENAMED as $new => $old ) {
			$has_new = isset( $settings[ $new ] ) && '' !== $settings[ $new ];

			if ( ! $has_new && isset( $settings[ $old ] ) ) {
				$settings[ $new ] = $settings[ $old ];
			}
		}

		return $settings;
	}

	/**
	 * Drops the old keys from settings being saved.
	 *
	 * The settings are saved from a read that already gave the old values to
	 * their new keys, so a new key left out because it was reset to its
	 * default stays reset instead of reading the old value again.
	 *
	 * @since TBD
	 *
	 * @param mixed $settings The settings being saved.
	 *
	 * @return mixed The settings, without the old keys.
	 */
	public function drop_old_keys( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		foreach ( self::RENAMED as $old ) {
			unset( $settings[ $old ] );
		}

		return $settings;
	}

	/**
	 * Makes a network that lets sites inherit a setting under its old key let them inherit its new key too.
	 *
	 * @since TBD
	 *
	 * @param mixed $config The network inheritance config.
	 *
	 * @return mixed The config, with the new keys of inherited old ones.
	 */
	public function inherit_new_keys( $config ) {
		if ( ! is_array( $config ) || ! isset( $config['inherited'] ) || ! is_array( $config['inherited'] ) ) {
			return $config;
		}

		foreach ( self::RENAMED as $new => $old ) {
			if ( in_array( $old, $config['inherited'], true ) && ! in_array( $new, $config['inherited'], true ) ) {
				$config['inherited'][] = $new;
			}
		}

		return $config;
	}
}
