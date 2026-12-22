<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Dropdown.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Dropdown;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Dropdown.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Dropdown
 */
class Test_Dropdown extends Base {

	/**
	 * Tests the setup_hooks method.
	 *
	 * Verifies that the appropriate filters are registered during setup,
	 * ensuring the hooks are properly configured for the Dropdown block.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance          = Dropdown::get_instance();
		$render_block_hook = sprintf( 'render_block_%s', Dropdown::BLOCK_NAME );
		$hooks             = array(
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'apply_dropdown_attributes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'apply_select_mode_attributes' ),
			),
			array(
				'type'     => 'filter',
				'name'     => $render_block_hook,
				'priority' => 10,
				'callback' => array( $instance, 'generate_block_styles' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Tests default values for block styles.
	 *
	 * @since 0.33.0
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_defaults(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'dropdownId' => 'test-dropdown',
			),
		);
		$block_content = '<div class="dropdown-content">Test</div>';
		$result        = $instance->generate_block_styles( $block_content, $block );

		$this->assertStringContainsString(
			'#test-dropdown .wp-block-gatherpress-dropdown-item a {',
			$result,
			'Default dropdown styles are not being applied correctly.'
		);
		$this->assertStringContainsString(
			'padding: 8px 8px 8px 8px',
			$result,
			'Default padding is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'color: #000000',
			$result,
			'Default text color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'background-color: #FFFFFF',
			$result,
			'Default background color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'border-top: 1px solid #000000',
			$result,
			'Default border styles are not being applied correctly.'
		);
	}

	/**
	 * Tests hover behavior styles.
	 *
	 * @since 0.33.0
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_hover(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'dropdownId' => 'hover-dropdown',
				'openOn'     => 'hover',
			),
		);
		$block_content = '<div class="dropdown-content">Test</div>';
		$result        = $instance->generate_block_styles( $block_content, $block );

		$this->assertStringContainsString(
			'.wp-block-gatherpress-dropdown:not(.gatherpress--hover-dismissed):hover #hover-dropdown',
			$result,
			'Hover styles are not being applied correctly, or a dismissed menu would still show.'
		);
		$this->assertStringNotContainsString(
			':focus-within',
			$result,
			'Focus should not open a hover dropdown, so its expanded state stays accurate.'
		);
		$this->assertStringContainsString(
			'display: block',
			$result,
			'Display property is not being set correctly on hover.'
		);
	}

	/**
	 * Tests custom attribute values.
	 *
	 * @since 0.33.0
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_custom_attributes(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'dropdownId'           => 'custom-dropdown',
				'itemPadding'          => array(
					'top'    => 10,
					'right'  => 20,
					'bottom' => 10,
					'left'   => 20,
				),
				'itemTextColor'        => '#FF0000',
				'itemBgColor'          => '#CCCCCC',
				'itemHoverTextColor'   => '#00FF00',
				'itemHoverBgColor'     => '#333333',
				'itemDividerColor'     => '#0000FF',
				'itemDividerThickness' => 2,
			),
		);
		$block_content = '<div class="dropdown-content">Test</div>';
		$result        = $instance->generate_block_styles( $block_content, $block );

		$this->assertStringContainsString(
			'padding: 10px 20px 10px 20px',
			$result,
			'Custom padding is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'color: #FF0000',
			$result,
			'Custom text color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'background-color: #CCCCCC',
			$result,
			'Custom background color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'color: #00FF00',
			$result,
			'Custom hover text color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'background-color: #333333',
			$result,
			'Custom hover background color is not being applied correctly.'
		);
		$this->assertStringContainsString(
			'border-top: 2px solid #0000FF',
			$result,
			'Custom border styles are not being applied correctly.'
		);
	}

	/**
	 * Tests missing block attributes.
	 *
	 * @since 0.33.0
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_missing_attributes(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
		);
		$block_content = '<div class="dropdown-content">Test</div>';
		$result        = $instance->generate_block_styles( $block_content, $block );

		$this->assertStringContainsString(
			'<style>',
			$result,
			'Style tag is not being added correctly when attributes are missing.'
		);
		$this->assertStringContainsString(
			'</style>',
			$result,
			'Style closing tag is not being added correctly when attributes are missing.'
		);
		$this->assertStringContainsString(
			$block_content,
			$result,
			'Original block content is not being preserved when attributes are missing.'
		);
	}

	/**
	 * Tests select mode disabled.
	 *
	 * @since 0.33.0
	 * @covers ::apply_select_mode_attributes
	 *
	 * @return void
	 */
	public function test_apply_select_mode_attributes_disabled(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'actAsSelect' => false,
			),
		);
		$block_content = '<div class="wp-block-gatherpress-dropdown"><div class="wp-block-gatherpress-dropdown__menu">
<div class="wp-block-gatherpress-dropdown-item"><a href="#">Item 1</a></div></div></div>';
		$result        = $instance->apply_select_mode_attributes( $block_content, $block );

		$this->assertStringNotContainsString(
			'data-dropdown-mode="select"',
			$result,
			'Select mode attribute should not be added when actAsSelect is false.'
		);
	}

	/**
	 * Tests select mode enabled.
	 *
	 * @since 0.33.0
	 * @covers ::apply_select_mode_attributes
	 *
	 * @return void
	 */
	public function test_apply_select_mode_attributes_enabled(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'actAsSelect'   => true,
				'selectedIndex' => 0,
			),
		);
		$block_content = '<div class="wp-block-gatherpress-dropdown"><div class="wp-block-gatherpress-dropdown__menu">
<div class="wp-block-gatherpress-dropdown-item"><a href="#">Item 1</a></div></div></div>';
		$result        = $instance->apply_select_mode_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'data-dropdown-mode="select"',
			$result,
			'Select mode attribute should be added when actAsSelect is true.'
		);
		$this->assertStringContainsString(
			'gatherpress--is-disabled',
			$result,
			'Disabled class should be added to selected item.'
		);
		$this->assertStringContainsString(
			'data-wp-interactive="gatherpress"',
			$result,
			'Interactive attribute should be added for select mode items.'
		);
		$this->assertStringContainsString(
			'data-wp-on--click="actions.linkHandler"',
			$result,
			'Click handler attribute should be added for select mode items.'
		);
		$this->assertStringContainsString(
			'aria-disabled="true"',
			$result,
			'Aria-disabled attribute should be added to selected item.'
		);
		$this->assertStringContainsString(
			'tabindex="-1"',
			$result,
			'Tabindex should be set to -1 for selected item.'
		);
	}

	/**
	 * Tests select mode with multiple items.
	 *
	 * @since 0.33.0
	 * @covers ::apply_select_mode_attributes
	 *
	 * @return void
	 */
	public function test_apply_select_mode_attributes_multiple_items(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'actAsSelect'   => true,
				'selectedIndex' => 1,
			),
		);
		$block_content = '<div class="wp-block-gatherpress-dropdown"><div class="wp-block-gatherpress-dropdown__menu">
<div class="wp-block-gatherpress-dropdown-item"><a href="#">Item 1</a></div>
<div class="wp-block-gatherpress-dropdown-item"><a href="#">Item 2</a></div></div></div>';
		$result        = $instance->apply_select_mode_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'data-dropdown-mode="select"',
			$result,
			'Select mode attribute should be added when actAsSelect is enabled.'
		);
		$this->assertStringContainsString(
			'gatherpress--is-disabled',
			$result,
			'Disabled class should be added to selected dropdown item.'
		);
		$this->assertStringNotContainsString(
			'<a href="#">Item 1</a>',
			$result,
			'Original link markup should be transformed for select mode items.'
		);
		$this->assertStringContainsString(
			'href="#"',
			$result,
			'Hash href should be added to select mode links.'
		);
	}

	/**
	 * Tests select mode with existing class on anchor.
	 *
	 * @since 0.33.0
	 * @covers ::apply_select_mode_attributes
	 *
	 * @return void
	 */
	public function test_apply_select_mode_attributes_with_existing_class(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'actAsSelect'   => true,
				'selectedIndex' => 0,
			),
		);
		$block_content = '<div class="wp-block-gatherpress-dropdown"><div class="wp-block-gatherpress-dropdown__menu">
<div class="wp-block-gatherpress-dropdown-item"><a class="my-custom-class" href="#">Item 1</a></div></div></div>';
		$result        = $instance->apply_select_mode_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'data-dropdown-mode="select"',
			$result,
			'Select mode attribute should be added when actAsSelect is true.'
		);
		$this->assertStringContainsString(
			'my-custom-class gatherpress--is-disabled',
			$result,
			'Disabled class should be appended to existing class.'
		);
		$this->assertStringContainsString(
			'aria-disabled="true"',
			$result,
			'Aria-disabled attribute should be added to selected item.'
		);
	}

	/**
	 * Tests click interactions.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_click(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'openOn'     => 'click',
				'dropdownId' => 'test-dropdown',
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Click</a></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'aria-controls="test-dropdown"',
			$result,
			'Click trigger should control dropdown by ID'
		);
		$this->assertStringContainsString(
			'data-wp-on--click="actions.toggleDropdown"',
			$result,
			'Click trigger should have toggle action'
		);
		$this->assertStringContainsString(
			'data-wp-on--keydown="actions.activateOnSpace"',
			$result,
			'Click trigger should activate on Space to honor its role="button" keyboard contract'
		);
		$this->assertStringContainsString(
			'aria-expanded="false"',
			$result,
			'Click trigger should have initial expanded state'
		);
		$this->assertStringNotContainsString(
			'data-wp-on-document--keydown',
			$result,
			'Only a hover trigger needs Escape to hide a menu shown by hover'
		);
		$this->assertStringNotContainsString(
			'syncHoverExpanded',
			$result,
			'A click dropdown has no hover state to follow'
		);
	}

	/**
	 * Tests hover interactions.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_hover(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'openOn'     => 'hover',
				'dropdownId' => 'hover-dropdown',
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Hover</a></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'aria-controls="hover-dropdown"',
			$result,
			'Hover trigger should control dropdown by ID'
		);
		$this->assertStringContainsString(
			'aria-expanded="false"',
			$result,
			'Hover trigger should have initial expanded state'
		);
		$this->assertStringContainsString(
			'data-wp-on--click="actions.toggleDropdown"',
			$result,
			'Hover trigger should toggle on Enter and click'
		);
		$this->assertStringContainsString(
			'data-wp-on--keydown="actions.activateOnSpace"',
			$result,
			'Hover trigger should toggle on Space'
		);
		$this->assertStringContainsString(
			'data-wp-on-document--keydown="actions.dismissHoverOnEscape"',
			$result,
			'Escape should hide a menu shown by hover'
		);
		$this->assertStringContainsString(
			'<div data-wp-interactive="gatherpress" data-wp-on--mouseenter="actions.syncHoverExpanded"'
				. ' data-wp-on--mouseleave="actions.syncHoverExpanded">',
			$result,
			'The block should keep the trigger expanded state in step with hover'
		);
	}

	/**
	 * Tests custom styles.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_custom_styles(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'labelTextColor'          => '#FF0000',
				'dropdownBorderThickness' => 2,
				'dropdownBorderColor'     => '#0000FF',
				'dropdownBorderRadius'    => 4,
				'dropdownZIndex'          => 20,
				'dropdownWidth'           => 300,
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Styled</a>
<div class="wp-block-gatherpress-dropdown__menu"></div></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'color: #FF0000',
			$result,
			'Label color should be applied'
		);
		$this->assertStringContainsString(
			'border: 2px solid #0000FF',
			$result,
			'Border styles should be applied'
		);
		$this->assertStringContainsString(
			'border-radius: 4px',
			$result,
			'Border radius should be applied'
		);
		$this->assertStringContainsString(
			'z-index: 20',
			$result,
			'Z-index should be applied'
		);
		$this->assertStringContainsString(
			'width: 300px',
			$result,
			'Width should be applied'
		);
	}

	/**
	 * Tests default attributes.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_defaults(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Default</a>
<div class="wp-block-gatherpress-dropdown__menu"></div></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'border: 1px solid #000000',
			$result,
			'Default border styles should be applied'
		);
		$this->assertStringContainsString(
			'border-radius: 8px',
			$result,
			'Default border radius should be applied'
		);
		$this->assertStringContainsString(
			'z-index: 1001',
			$result,
			'Default z-index should be applied'
		);
		$this->assertStringContainsString(
			'width: 240px',
			$result,
			'Default width should be applied'
		);
	}

	/**
	 * Tests that the panel is a plain disclosure panel, not a landmark.
	 *
	 * The trigger names the panel through `aria-controls`. An unnamed
	 * `role="region"` is no landmark, so the panel gets no role, and the
	 * trigger gets no menu semantics.
	 *
	 * @since 0.37.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_panel_is_disclosure(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'openOn'     => 'click',
				'dropdownId' => 'test-dropdown',
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Add to calendar</a>'
			. '<div class="wp-block-gatherpress-dropdown__menu"></div></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'id="test-dropdown"',
			$result,
			'The panel should keep the ID the trigger points to.'
		);
		$this->assertStringNotContainsString(
			'role="region"',
			$result,
			'The panel should not be an unnamed region.'
		);
		$this->assertStringNotContainsString(
			'aria-haspopup',
			$result,
			'The trigger should not announce a menu.'
		);
	}

	/**
	 * Tests apply_select_mode_attributes with invalid HTML.
	 *
	 * @since 0.33.0
	 * @covers ::apply_select_mode_attributes
	 *
	 * @return void
	 */
	public function test_apply_select_mode_attributes_invalid_html(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'actAsSelect' => true,
			),
		);
		$block_content = '';
		$result        = $instance->apply_select_mode_attributes( $block_content, $block );

		$this->assertSame(
			'',
			$result,
			'Empty HTML should be returned unchanged.'
		);
	}

	/**
	 * Tests apply_dropdown_attributes with no trigger element.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_no_trigger(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'labelTextColor' => '#FF0000',
			),
		);
		$block_content = '<div><div class="wp-block-gatherpress-dropdown__menu"></div></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringNotContainsString(
			'color: #FF0000',
			$result,
			'Label color should not be applied when trigger is missing.'
		);
	}

	/**
	 * Tests apply_dropdown_attributes with no menu element.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_no_menu(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'dropdownBorderColor' => '#FF0000',
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger">Click</a></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringNotContainsString(
			'border: 1px solid #FF0000',
			$result,
			'Menu styles should not be applied when menu is missing.'
		);
	}

	/**
	 * Tests apply_dropdown_attributes with existing label styles.
	 *
	 * @since 0.33.0
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_apply_dropdown_attributes_merge_existing_styles(): void {
		$instance      = Dropdown::get_instance();
		$block         = array(
			'blockName' => 'gatherpress/dropdown',
			'attrs'     => array(
				'labelTextColor' => '#FF0000',
			),
		);
		$block_content = '<div><a class="wp-block-gatherpress-dropdown__trigger" style="font-size: 16px;">Click</a>
<div class="wp-block-gatherpress-dropdown__menu" style="display: none;"></div></div>';
		$result        = $instance->apply_dropdown_attributes( $block_content, $block );

		$this->assertStringContainsString(
			'font-size: 16px;',
			$result,
			'Existing trigger styles should be preserved.'
		);
		$this->assertStringContainsString(
			'color: #FF0000',
			$result,
			'New label color should be added.'
		);
		$this->assertStringContainsString(
			'display: none;',
			$result,
			'Existing menu styles should be preserved.'
		);
		$this->assertStringContainsString(
			'border:',
			$result,
			'New menu styles should be added.'
		);
	}

	/**
	 * Color settings and the color each should give, with `#123456` as the default.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function data_colors(): array {
		$colors = array(
			'#abc',
			'#AABBCC',
			'#aabbcc80',
			'transparent',
			'currentColor',
			'rgb(1, 2, 3)',
			'rgba(1,2,3,0.5)',
			'hsl(120deg 50% 50% / 50%)',
			'oklch(0.7 0.1 200)',
			'var(--wp--preset--color--accent-1)',
			'var(--wp--preset--color--accent, #fff)',
			'color-mix(in srgb, var(--wp--preset--color--base) 20%, transparent)',
		);
		$data   = array();

		foreach ( $colors as $color ) {
			$data[ $color ] = array( $color, $color );
		}

		$invalid = array(
			'empty'                  => '',
			'not text'               => array( '#abc' ),
			'second declaration'     => 'red; outline: 1px solid red',
			'closes the rule'        => 'red;} .probe { outline: 1px solid red',
			'declaration in a color' => 'rgb(1, 2, 3); outline: 1px solid red',
			'open parenthesis'       => 'rgb(1, 2, 3',
			'extra parenthesis'      => 'rgb(1, 2, 3))',
			'second group'           => 'rgb(1, 2, 3)(4)',
			'text after the color'   => 'rgb(1, 2, 3) red',
			'unclosed comment'       => 'red /*',
			'comment'                => 'rgb(1, 2, 3 /* )',
			'other function'         => 'url(probe.png)',
			'url in a fallback'      => 'var(--x, URL(probe.png))',
			'trailing line break'    => "#aabbcc\n",
		);

		foreach ( $invalid as $name => $color ) {
			$data[ $name ] = array( $color, '#123456' );
		}

		return $data;
	}

	/**
	 * Tests that only a color is taken from a color setting.
	 *
	 * @since 0.37.3
	 * @covers ::get_color
	 *
	 * @dataProvider data_colors
	 *
	 * @param mixed  $color    The saved setting.
	 * @param string $expected The expected color.
	 *
	 * @return void
	 */
	public function test_get_color( mixed $color, string $expected ): void {
		$this->assertSame(
			$expected,
			Utility::invoke_hidden_method(
				Dropdown::get_instance(),
				'get_color',
				array( array( 'itemTextColor' => $color ), 'itemTextColor', '#123456' )
			)
		);
	}

	/**
	 * Tests that a missing color setting gives the default.
	 *
	 * @since 0.37.3
	 * @covers ::get_color
	 *
	 * @return void
	 */
	public function test_get_color_missing(): void {
		$this->assertSame(
			'#123456',
			Utility::invoke_hidden_method(
				Dropdown::get_instance(),
				'get_color',
				array( array(), 'itemTextColor', '#123456' )
			)
		);
	}

	/**
	 * Tests that the ID keeps only letters, digits, hyphens and underscores.
	 *
	 * @since 0.37.3
	 * @covers ::get_dropdown_id
	 *
	 * @return void
	 */
	public function test_get_dropdown_id(): void {
		$instance = Dropdown::get_instance();
		$ids      = array(
			array( array( 'dropdownId' => 'dropdown-1a_B' ), 'dropdown-1a_B' ),
			array( array( 'dropdownId' => 'menu { } .probe' ), 'menuprobe' ),
			array( array( 'dropdownId' => array( 'menu' ) ), '' ),
			array( array(), '' ),
		);

		foreach ( $ids as list( $attributes, $expected ) ) {
			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method( $instance, 'get_dropdown_id', array( $attributes ) )
			);
		}
	}

	/**
	 * Item padding settings and the padding each should give.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, int>}>
	 */
	public function data_item_padding(): array {
		$default = array(
			'top'    => 8,
			'right'  => 8,
			'bottom' => 8,
			'left'   => 8,
		);

		return array(
			'missing'               => array( array(), $default ),
			'text'                  => array( array( 'itemPadding' => '8px' ), $default ),
			'number'                => array( array( 'itemPadding' => 4 ), $default ),
			'every side'            => array(
				array(
					'itemPadding' => array(
						'top'    => 1,
						'right'  => '2px',
						'bottom' => 3.5,
						'left'   => '4',
					),
				),
				array(
					'top'    => 1,
					'right'  => 2,
					'bottom' => 3,
					'left'   => 4,
				),
			),
			'missing and odd sides' => array(
				array(
					'itemPadding' => array(
						'top'   => 4,
						'right' => array( 5 ),
						'left'  => null,
					),
				),
				array(
					'top'    => 4,
					'right'  => 0,
					'bottom' => 0,
					'left'   => 0,
				),
			),
		);
	}

	/**
	 * Tests that the item padding is a whole number of pixels for each side.
	 *
	 * @since 0.37.3
	 * @covers ::get_item_padding
	 *
	 * @dataProvider data_item_padding
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 * @param array<string, int>   $expected   The expected padding.
	 *
	 * @return void
	 */
	public function test_get_item_padding( array $attributes, array $expected ): void {
		$this->assertSame(
			$expected,
			Utility::invoke_hidden_method( Dropdown::get_instance(), 'get_item_padding', array( $attributes ) )
		);
	}

	/**
	 * Tests that a whole number of pixels is read from numbers and text only.
	 *
	 * @since 0.37.3
	 * @covers ::to_pixels
	 *
	 * @return void
	 */
	public function test_to_pixels(): void {
		$instance = Dropdown::get_instance();
		$values   = array(
			array( 4, 4 ),
			array( -3.5, -3 ),
			array( '2.9px', 2 ),
			array( '1e3', 1000 ),
			array( ' 4px', 4 ),
			array( '1e999', 0 ),
			array( 'abc', 0 ),
			array( null, 0 ),
			array( array( 3 ), 0 ),
			array( true, 0 ),
		);

		foreach ( $values as list( $value, $expected ) ) {
			$this->assertSame(
				$expected,
				Utility::invoke_hidden_method( $instance, 'to_pixels', array( $value ) )
			);
		}
	}

	/**
	 * Tests that the divider thickness is read the same way as the padding.
	 *
	 * @since 0.37.3
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_divider_thickness(): void {
		$instance = Dropdown::get_instance();
		$cases    = array(
			array( array(), 1 ),
			array( array( 'itemDividerThickness' => null ), 1 ),
			array( array( 'itemDividerThickness' => '2.9px' ), 2 ),
			array( array( 'itemDividerThickness' => array( 3 ) ), 0 ),
		);

		foreach ( $cases as list( $attributes, $pixels ) ) {
			$result = $instance->generate_block_styles(
				'<div></div>',
				array(
					'blockName' => Dropdown::BLOCK_NAME,
					'attrs'     => $attributes,
				)
			);

			$this->assertStringContainsString( sprintf( 'border-top: %dpx solid', $pixels ), $result );
		}
	}

	/**
	 * Tests that item padding saved as text renders the default padding.
	 *
	 * @since 0.37.3
	 * @covers ::generate_block_styles
	 *
	 * @return void
	 */
	public function test_generate_block_styles_with_text_item_padding(): void {
		$result = Dropdown::get_instance()->generate_block_styles(
			'<div></div>',
			array(
				'blockName' => Dropdown::BLOCK_NAME,
				'attrs'     => array(
					'dropdownId'  => 'menu',
					'itemPadding' => '8px',
				),
			)
		);

		$this->assertStringContainsString( 'padding: 8px 8px 8px 8px;', $result );
	}

	/**
	 * Tests that no setting can add a CSS rule or declaration to the page.
	 *
	 * @since 0.37.3
	 * @covers ::generate_block_styles
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_settings_cannot_add_css(): void {
		$instance = Dropdown::get_instance();
		$value    = 'red;} .probe { outline: 1px solid red';
		$block    = array(
			'blockName' => Dropdown::BLOCK_NAME,
			'attrs'     => array(
				'openOn'              => 'hover',
				'dropdownId'          => 'menu {} .probe',
				'labelTextColor'      => $value,
				'dropdownBorderColor' => $value,
				'itemTextColor'       => $value,
				'itemBgColor'         => $value,
				'itemHoverTextColor'  => $value,
				'itemHoverBgColor'    => $value,
				'itemDividerColor'    => $value,
			),
		);
		$content  = '<div class="wp-block-gatherpress-dropdown">' .
			'<a class="wp-block-gatherpress-dropdown__trigger">Menu</a>' .
			'<div class="wp-block-gatherpress-dropdown__menu"></div></div>';

		$result = $instance->apply_dropdown_attributes( $content, $block );
		$result = $instance->generate_block_styles( $result, $block );

		$this->assertStringNotContainsString( 'outline', $result, 'No setting should add a declaration.' );
		$this->assertStringNotContainsString( '.probe', $result, 'No setting should add a selector.' );
		$this->assertStringContainsString( '#menuprobe .wp-block-gatherpress-dropdown-item a {', $result );
		$this->assertStringContainsString( ':hover #menuprobe {', $result );
		$this->assertStringContainsString( 'aria-controls="menuprobe"', $result );
		$this->assertStringContainsString( 'id="menuprobe"', $result );
	}

	/**
	 * Tests that a saved block shows the Label Text Color picked in the editor.
	 *
	 * @since 0.37.3
	 * @covers ::apply_dropdown_attributes
	 *
	 * @return void
	 */
	public function test_label_text_color_of_a_saved_block(): void {
		$result = do_blocks(
			'<!-- wp:gatherpress/dropdown {"dropdownId":"menu","labelTextColor":"#AB1234"} -->' .
			'<div class="wp-block-gatherpress-dropdown">' .
			'<a href="#" class="wp-block-gatherpress-dropdown__trigger">Menu</a>' .
			'<div class="wp-block-gatherpress-dropdown__menu"></div></div>' .
			'<!-- /wp:gatherpress/dropdown -->'
		);

		$this->assertMatchesRegularExpression(
			'/<a [^>]*style="color: #AB1234;"[^>]*>Menu<\/a>/',
			$result,
			'The label should have the color picked in the editor.'
		);
	}
}
