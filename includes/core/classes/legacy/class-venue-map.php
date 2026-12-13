<?php
/**
 * Keeps content made before the Map block was renamed working for one release.
 *
 * The Venue Map block became the Map block (`gatherpress/map`), and its CSS
 * classes changed from `gatherpress-venue-map*` to `gatherpress-map*`. The
 * GatherPress Alpha migration renames saved blocks; this class covers what
 * it can't reach, such as theme templates and theme CSS.
 *
 * Remove in 0.39.0, with `src/blocks/map/legacy.js` and the
 * `--gatherpress--venue-map--*` fallbacks in `src/leaflet-style.scss`.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Legacy;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Map;
use GatherPress\Core\Traits\Singleton;
use WP_Block;
use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;

/**
 * Class Venue_Map.
 *
 * @since TBD
 * @deprecated TBD Use the Map block. Remove in 0.39.0.
 */
final class Venue_Map {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The block's old name.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/venue-map';

	/**
	 * The old class names, by the new ones they stand next to.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	const CLASS_PREFIXES = array(
		'wp-block-gatherpress-map' => 'wp-block-gatherpress-venue-map',
		'gatherpress-map'          => 'gatherpress-venue-map',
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
		// After Blocks\Setup registers the Map block at 11, which this copies.
		add_action( 'init', array( $this, 'register_block' ), 12 );
		add_filter( 'render_block_' . Map::BLOCK_NAME, array( $this, 'add_old_classes' ) );
		add_filter( 'render_block_' . self::BLOCK_NAME, array( $this, 'add_old_classes' ) );
		add_filter( 'render_block_data', array( $this, 'follow_placement' ), 10, 3 );
	}

	/**
	 * Registers the old block name as a copy of the Map block, hidden from the inserter.
	 *
	 * The editor turns it into the Map block when it's opened.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_block(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		$map      = $registry->get_registered( Map::BLOCK_NAME );

		if ( null === $map || $registry->is_registered( self::BLOCK_NAME ) ) {
			return;
		}

		// Everything the Map block has, under the old name and kept out of the inserter.
		$args = get_object_vars( $map );

		unset( $args['name'] );
		$args['supports']     = array_merge( (array) $args['supports'], array( 'inserter' => false ) );
		$args['uses_context'] = $map->get_uses_context();

		register_block_type( self::BLOCK_NAME, $args );
	}

	/**
	 * Makes the old block follow its place as the Map block does.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $parsed_block The block being rendered.
	 * @param array<string, mixed> $source_block The block as parsed.
	 * @param WP_Block|null        $parent_block The block it sits in, if any.
	 *
	 * @return array<string, mixed> The block.
	 */
	public function follow_placement(
		array $parsed_block,
		array $source_block,
		?WP_Block $parent_block = null
	): array {
		if ( self::BLOCK_NAME !== ( $parsed_block['blockName'] ?? null ) ) {
			return $parsed_block;
		}

		$parsed_block['blockName'] = Map::BLOCK_NAME;

		$parsed_block = Map::get_instance()->follow_placement( $parsed_block, $source_block, $parent_block );

		$parsed_block['blockName'] = self::BLOCK_NAME;

		return $parsed_block;
	}

	/**
	 * Adds the old class names next to the new ones, so theme CSS written for them still applies.
	 *
	 * The old block's wrapper also gets the Map block's class, which the block's own styles use.
	 *
	 * @since TBD
	 *
	 * @param string|mixed $block_content The rendered block.
	 *
	 * @return string The block, with the old class names added.
	 */
	public function add_old_classes( $block_content ): string {
		$tags = new WP_HTML_Tag_Processor( (string) $block_content );

		while ( $tags->next_tag() ) {
			$classes = $tags->get_attribute( 'class' );
			$classes = is_string( $classes ) ? preg_split( '/\s+/', trim( $classes ) ) : false;

			foreach ( $classes ? $classes : array() as $class_name ) {
				if ( 'wp-block-gatherpress-venue-map' === $class_name ) {
					$tags->add_class( 'wp-block-gatherpress-map' );
				}

				foreach ( self::CLASS_PREFIXES as $new => $old ) {
					$suffix = substr( $class_name, strlen( $new ) );

					// The class itself, or one of its elements (__) or modifiers (--).
					$is_match = str_starts_with( $class_name, $new )
						&& in_array( substr( $suffix, 0, 1 ), array( '', '_', '-' ), true );

					if ( $is_match ) {
						$tags->add_class( $old . $suffix );
						break;
					}
				}
			}
		}

		return $tags->get_updated_html();
	}
}
