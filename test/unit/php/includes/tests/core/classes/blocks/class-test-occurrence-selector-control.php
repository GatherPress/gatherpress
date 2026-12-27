<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Occurrence_Selector_Control.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Occurrence_Selector_Control;
use GatherPress\Tests\Base;
use WP_Block_Supports;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Occurrence_Selector_Control.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Occurrence_Selector_Control
 */
class Test_Occurrence_Selector_Control extends Base {

	/**
	 * A button starts hidden and off, until the script finds it's needed, and scrolls its own way.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render(): void {
		WP_Block_Supports::$block_to_render = array(
			'blockName' => 'gatherpress/occurrence-selector-control',
			'attrs'     => array(),
		);

		$markup = array_map(
			static fn( string $slug ): string => Occurrence_Selector_Control::render(
				array( 'direction' => $slug ),
				'<i>icon</i>'
			),
			array(
				'Previous' => 'previous',
				'Next'     => 'next',
			)
		);

		$default = Occurrence_Selector_Control::render( array(), '<i>icon</i>' );

		WP_Block_Supports::$block_to_render = null;

		$this->assertSame( $markup['Previous'], $default, 'Without a direction, it goes back.' );

		foreach ( $markup as $name => $button ) {
			$slug = strtolower( $name );
			$tags = new WP_HTML_Tag_Processor( $button );

			$this->assertTrue( $tags->next_tag( 'button' ) );
			$this->assertNull( $tags->get_attribute( 'disabled' ), 'It keeps focus at an end.' );
			$this->assertSame( 'true', $tags->get_attribute( 'aria-disabled' ) );
			$this->assertTrue( $tags->get_attribute( 'hidden' ) );
			$this->assertTrue( $tags->has_class( 'gatherpress--is-' . $slug ) );
			$this->assertSame( $name . ' occurrences', $tags->get_attribute( 'aria-label' ) );
			$this->assertSame( 'actions.scrollOccurrences' . $name, $tags->get_attribute( 'data-wp-on--click' ) );
			$this->assertStringEndsWith( '><i>icon</i></button>', $button, 'It holds its inner blocks.' );
			$this->assertSame( '!context.canScroll' . $name, $tags->get_attribute( 'data-wp-bind--aria-disabled' ) );
		}
	}
}
