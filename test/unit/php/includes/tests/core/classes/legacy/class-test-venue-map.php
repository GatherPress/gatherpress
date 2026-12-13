<?php
/**
 * Class handles unit tests for GatherPress\Core\Legacy\Venue_Map.
 *
 * Remove in 0.39.0, with the class it tests.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Legacy;

use DateTime;
use GatherPress\Core\Blocks\Map;
use GatherPress\Core\Event;
use GatherPress\Core\Legacy\Venue_Map;
use GatherPress\Core\Venue\Venue;
use GatherPress\Tests\Base;
use WP_Block;
use WP_Block_Type_Registry;

/**
 * Class Test_Venue_Map.
 *
 * @coversDefaultClass \GatherPress\Core\Legacy\Venue_Map
 */
class Test_Venue_Map extends Base {

	/**
	 * The hooks are set up.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Venue_Map::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => 12,
				'callback' => array( $instance, 'register_block' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_gatherpress/map',
				'priority' => 10,
				'callback' => array( $instance, 'add_old_classes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_gatherpress/venue-map',
				'priority' => 10,
				'callback' => array( $instance, 'add_old_classes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_data',
				'priority' => 10,
				'callback' => array( $instance, 'follow_placement' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The old name is a copy of the Map block that the inserter doesn't offer.
	 *
	 * @since TBD
	 *
	 * @covers ::register_block
	 *
	 * @return void
	 */
	public function test_register_block(): void {
		$registry = WP_Block_Type_Registry::get_instance();
		$map      = $registry->get_registered( Map::BLOCK_NAME );
		$original = $registry->get_registered( Venue_Map::BLOCK_NAME );

		try {
			// Registered again from scratch, as on init.
			$registry->unregister( Venue_Map::BLOCK_NAME );
			Venue_Map::get_instance()->register_block();

			$old = $registry->get_registered( Venue_Map::BLOCK_NAME );

			$this->assertNotNull( $old );
			$this->assertSame( $map->attributes, $old->attributes );
			$this->assertSame( $map->parent, $old->parent );
			$this->assertSame( $map->get_uses_context(), $old->get_uses_context() );
			$this->assertSame( $map->render_callback, $old->render_callback );
			$this->assertSame( $map->editor_script_handles, $old->editor_script_handles );
			$this->assertSame( $map->view_script_module_ids, $old->view_script_module_ids );
			$this->assertFalse( $old->supports['inserter'] );

			// Registered once, and not at all without the Map block.
			Venue_Map::get_instance()->register_block();

			$this->assertSame( $old, $registry->get_registered( Venue_Map::BLOCK_NAME ) );

			$registry->unregister( Venue_Map::BLOCK_NAME );
			$registry->unregister( Map::BLOCK_NAME );
			Venue_Map::get_instance()->register_block();

			$this->assertFalse( $registry->is_registered( Venue_Map::BLOCK_NAME ) );
		} finally {
			foreach ( array( $map, $original ) as $block_type ) {
				if ( $registry->is_registered( $block_type->name ) ) {
					$registry->unregister( $block_type->name );
				}

				$registry->register( $block_type );
			}
		}
	}

	/**
	 * Old markup still renders the map, with the Map block's classes and the old ones.
	 *
	 * @since TBD
	 *
	 * @covers ::add_old_classes
	 *
	 * @return void
	 */
	public function test_old_block_renders_with_both_class_names(): void {
		$venue = $this->mock->post( array( 'post_type' => 'gatherpress_venue' ) )->get();
		$event = $this->mock->post( array( 'post_type' => 'gatherpress_event' ) )->get();
		$start = new DateTime( 'tomorrow' );

		update_post_meta( $venue->ID, 'gatherpress_address', '1 Main Street' );
		update_post_meta( $venue->ID, 'gatherpress_latitude', '52.5' );
		update_post_meta( $venue->ID, 'gatherpress_longitude', '13.4' );
		( new Event( $event->ID ) )->save_datetimes(
			array(
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'America/New_York',
			)
		);
		wp_set_object_terms( $event->ID, '_' . $venue->post_name, Venue::TAXONOMY );

		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"gatherpress_event","perPage":5,"inherit":false}} -->'
			. '<div class="wp-block-query"><!-- wp:gatherpress/venue-map {"showQueryEvents":true} /--></div>'
			. '<!-- /wp:query -->'
		);

		$class_names = array(
			'wp-block-gatherpress-venue-map',
			'wp-block-gatherpress-map',
			'gatherpress-map',
			'gatherpress-venue-map',
			'gatherpress-map--interactive',
			'gatherpress-venue-map--interactive',
		);

		foreach ( $class_names as $class_name ) {
			$pattern = '/class="[^"]*\b' . preg_quote( $class_name, '/' ) . '(?=[\s"])/';

			$this->assertMatchesRegularExpression( $pattern, $html, $class_name );
		}
	}

	/**
	 * Each of the Map block's class names gets its old name too, and other classes are left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::add_old_classes
	 *
	 * @return void
	 */
	public function test_add_old_classes(): void {
		$html = Venue_Map::get_instance()->add_old_classes(
			'<div class="wp-block-gatherpress-map gatherpress-map gatherpress-map--static alignwide">'
			. '<img class="gatherpress-map__image" /><small class="gatherpress-mapping"></small></div>'
		);

		$this->assertSame(
			'<div class="wp-block-gatherpress-map gatherpress-map gatherpress-map--static alignwide'
			. ' wp-block-gatherpress-venue-map gatherpress-venue-map gatherpress-venue-map--static">'
			. '<img class="gatherpress-map__image gatherpress-venue-map__image" />'
			. '<small class="gatherpress-mapping"></small></div>',
			$html
		);
		$this->assertSame( '', Venue_Map::get_instance()->add_old_classes( '' ) );
		// Another filter may hand over null.
		$this->assertSame( '', Venue_Map::get_instance()->add_old_classes( null ) );
	}

	/**
	 * The old block follows its place as the Map block does, and keeps its name.
	 *
	 * @since TBD
	 *
	 * @covers ::follow_placement
	 *
	 * @return void
	 */
	public function test_follow_placement(): void {
		$instance = Venue_Map::get_instance();
		$query    = new WP_Block( array( 'blockName' => 'core/query' ) );
		$old      = array(
			'blockName' => Venue_Map::BLOCK_NAME,
			'attrs'     => array(),
		);

		$placed = $instance->follow_placement( $old, $old, $query );

		$this->assertSame( Venue_Map::BLOCK_NAME, $placed['blockName'] );
		$this->assertTrue( $placed['attrs']['showQueryEvents'] );
		$this->assertFalse( $instance->follow_placement( $old, $old )['attrs']['showQueryEvents'] );
		$this->assertSame(
			array( 'blockName' => 'core/paragraph' ),
			$instance->follow_placement( array( 'blockName' => 'core/paragraph' ), array() )
		);
	}
}
