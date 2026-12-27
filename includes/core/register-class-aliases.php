<?php
/**
 * Registers class aliases mapping prior fully-qualified class names to their current locations.
 *
 * When a class moves into a subnamespace as part of an internal reorganization, this shim
 * keeps the prior fully-qualified name resolvable so downstream consumers (other plugins,
 * theme code, and existing call sites within this plugin) do not need to update their
 * `use` statements or fully-qualified references in lockstep with the move.
 *
 * Aliases resolve lazily via an autoloader: the underlying class file is only loaded when
 * the prior name is actually referenced.
 *
 * @package GatherPress\Core
 * @since 0.34.0
 * @since TBD Maps the map classes that moved from `Venue\Map` to `Map`, with a deprecation notice.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

spl_autoload_register(
	static function ( string $class_string ): void {
		// Map of short and prior fully-qualified class names to their current fully-qualified class names.
		$aliases = array(
			'GatherPress\\Core\\Calendar\\External' => 'GatherPress\\Core\\Calendar\\External\\External',
			'GatherPress\\Core\\Event'              => 'GatherPress\\Core\\Event\\Event',
			'GatherPress\\Core\\Event\\Occurrence'  => 'GatherPress\\Core\\Event\\Occurrence\\Occurrence',
			'GatherPress\\Core\\Rsvp'               => 'GatherPress\\Core\\Rsvp\\Rsvp',
			'GatherPress\\Core\\Venue'              => 'GatherPress\\Core\\Venue\\Venue',
			'GatherPress\\Core\\Venue\\Map'         => 'GatherPress\\Core\\Venue\\Map\\Map',
		);

		// Map classes that moved from Venue\Map to Map in 0.38.0, as they don't
		// depend on venues. Remove in 0.39.0.
		$deprecated = array(
			'GatherPress\\Core\\Venue\\Map\\Carto'         => 'GatherPress\\Core\\Map\\Carto',
			'GatherPress\\Core\\Venue\\Map\\Dimensions'    => 'GatherPress\\Core\\Map\\Dimensions',
			'GatherPress\\Core\\Venue\\Map\\Manager'       => 'GatherPress\\Core\\Map\\Manager',
			'GatherPress\\Core\\Venue\\Map\\Provider\\Base' => 'GatherPress\\Core\\Map\\Provider\\Base',
			'GatherPress\\Core\\Venue\\Map\\Provider\\Google' => 'GatherPress\\Core\\Map\\Provider\\Google',
			'GatherPress\\Core\\Venue\\Map\\Provider\\OSM' => 'GatherPress\\Core\\Map\\Provider\\OSM',
		);

		// Class names are case-insensitive, and the autoloader found these by
		// lowercased path before they moved, so match them in any case.
		$by_lowercase = array_change_key_case( $deprecated );
		$lowercase    = strtolower( $class_string );

		if ( isset( $by_lowercase[ $lowercase ] ) ) {
			$current = $by_lowercase[ $lowercase ];

			_deprecated_class( (string) array_search( $current, $deprecated, true ), '0.38.0', $current );
			class_alias( $current, $class_string );

			return;
		}

		if ( ! isset( $aliases[ $class_string ] ) ) {
			return;
		}

		class_alias( $aliases[ $class_string ], $class_string );
	}
);
