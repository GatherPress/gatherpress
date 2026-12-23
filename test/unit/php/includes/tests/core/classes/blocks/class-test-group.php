<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Group.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Assets;
use GatherPress\Core\Blocks\Group;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Group.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Group
 */
class Test_Group extends Base {

	/**
	 * A Scrollable layout.
	 *
	 * @since TBD
	 * @var array<string, mixed>
	 */
	const LAYOUT = array(
		'type'            => 'flex',
		'flexWrap'        => 'nowrap',
		Group::LAYOUT_KEY => true,
	);

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Group::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/group',
				'priority' => 10,
				'callback' => array( $instance, 'render_scrollable' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'render_block_core/group',
				'priority' => 10,
				'callback' => array( $instance, 'render_occurrence_list' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * A Scrollable Group gets its class and style, and takes focus only when nothing in it does.
	 *
	 * @since TBD
	 *
	 * @covers ::render_scrollable
	 *
	 * @return void
	 */
	public function test_render_scrollable(): void {
		$group = Group::get_instance();
		$block = array( 'attrs' => array( 'layout' => self::LAYOUT ) );

		Assets::get_instance()->register_block_assets();
		wp_dequeue_style( 'gatherpress-utility-style' );

		$this->assertSame( '<div><p>A</p></div>', $group->render_scrollable( '<div><p>A</p></div>', array() ) );
		$this->assertSame( '', $group->render_scrollable( '', $block ) );
		$this->assertFalse( wp_style_is( 'gatherpress-utility-style' ) );
		$this->assertSame(
			'<div class="gatherpress--is-scrollable"><p><a href="#">A</a></p></div>',
			$group->render_scrollable( '<div><p><a href="#">A</a></p></div>', $block )
		);

		$markup = $group->render_scrollable( '<div class="a"><p>A</p></div>', $block );

		$this->assertStringContainsString( 'class="a gatherpress--is-scrollable"', $markup );
		$this->assertStringContainsString( 'tabindex="0"', $markup );
		$this->assertTrue( wp_style_is( 'gatherpress-utility-style' ) );
	}

	/**
	 * A Group that only holds an Occurrence Template is a list, and any other isn't.
	 *
	 * @since TBD
	 *
	 * @covers ::render_occurrence_list
	 *
	 * @return void
	 */
	public function test_render_occurrence_list(): void {
		$group    = Group::get_instance();
		$template = array( 'blockName' => 'gatherpress/occurrence-template' );
		$other    = array( 'blockName' => 'core/paragraph' );
		$html     = '<div><div class="wp-block-gatherpress-occurrence-template"><p>A</p></div></div>';

		$this->assertSame(
			'<div role="list"><div role="listitem" class="wp-block-gatherpress-occurrence-template">'
				. '<p>A</p></div></div>',
			$group->render_occurrence_list( $html, array( 'innerBlocks' => array( $template ) ) )
		);
		$this->assertSame(
			$html,
			$group->render_occurrence_list( $html, array( 'innerBlocks' => array( $template, $other ) ) )
		);
		$this->assertSame( $html, $group->render_occurrence_list( $html, array() ) );
		$this->assertSame( '', $group->render_occurrence_list( '', array( 'innerBlocks' => array( $template ) ) ) );
		$this->assertSame(
			'<div></div>',
			$group->render_occurrence_list( '<div></div>', array( 'innerBlocks' => array( $template ) ) ),
			'Without occurrences, there is no list.'
		);
	}

	/**
	 * Finds a tag that takes focus anywhere in the markup.
	 *
	 * @since TBD
	 *
	 * @covers ::has_focusable
	 *
	 * @return void
	 */
	public function test_has_focusable(): void {
		$check = static fn( string $markup ): bool => Utility::invoke_hidden_static_method(
			Group::class,
			'has_focusable',
			array( $markup )
		);

		$this->assertTrue( $check( '<div><p><button>A</button></p></div>' ) );
		$this->assertTrue( $check( '<a href="#">A</a>' ) );
		$this->assertTrue( $check( '<input type="text">' ) );
		$this->assertFalse( $check( '<div><p>A</p></div>' ) );
		$this->assertFalse( $check( '<button disabled>A</button>' ) );
		$this->assertFalse( $check( '<a>A</a>' ) );
		$this->assertTrue( $check( '<input>' ) );
		$this->assertFalse( $check( '<input type="hidden">' ) );
		$this->assertFalse( $check( '<input type="HIDDEN">' ) );
	}

	/**
	 * Only a row that doesn't wrap scrolls.
	 *
	 * @since TBD
	 *
	 * @covers ::is_scrollable
	 *
	 * @return void
	 */
	public function test_is_scrollable(): void {
		$check = static fn( mixed $layout ): bool => Utility::invoke_hidden_static_method(
			Group::class,
			'is_scrollable',
			array( $layout )
		);

		$this->assertTrue( $check( self::LAYOUT ) );
		$this->assertFalse( $check( null ) );
		$this->assertFalse( $check( array() ) );
		$this->assertFalse( $check( array( Group::LAYOUT_KEY => true ) ) );
		$this->assertFalse(
			$check(
				array(
					Group::LAYOUT_KEY => true,
					'type'            => 'flex',
				)
			)
		);
		$this->assertFalse( $check( array( 'type' => 'grid' ) + self::LAYOUT ) );
		$this->assertFalse( $check( array( 'flexWrap' => 'wrap' ) + self::LAYOUT ) );
		$this->assertFalse( $check( array( 'orientation' => 'vertical' ) + self::LAYOUT ) );
	}
}
