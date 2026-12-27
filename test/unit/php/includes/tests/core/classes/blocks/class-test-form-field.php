<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Form_Field.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Form_Field;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Form_Field.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Form_Field
 */
class Test_Form_Field extends Base {

	/**
	 * Clears any returned submission a test left on the RSVP Form block.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->clear_returned_form();
		parent::tearDown();
	}

	/**
	 * Tests the constructor and attribute processing.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::process_attributes
	 * @covers ::get_input_id
	 *
	 * @return void
	 */
	public function test_constructor_with_defaults(): void {
		$form_field = new Form_Field( array() );

		$this->assertSame(
			'text',
			$form_field->get_field_type(),
			'Failed to assert default field type is text.'
		);
	}

	/**
	 * Tests the constructor with custom attributes.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::process_attributes
	 * @covers ::get_input_id
	 *
	 * @return void
	 */
	public function test_constructor_with_custom_attributes(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'   => 'email',
				'fieldName'   => 'user_email',
				'placeholder' => 'Enter your email',
				'required'    => true,
			)
		);

		$this->assertSame(
			'email',
			$form_field->get_field_type(),
			'Failed to assert field type is email.'
		);
	}

	/**
	 * Tests get_field_type method.
	 *
	 * @since 0.33.0
	 * @covers ::get_field_type
	 *
	 * @return void
	 */
	public function test_get_field_type(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'number',
			)
		);

		$this->assertSame(
			'number',
			$form_field->get_field_type(),
			'Failed to assert field type is number.'
		);
	}

	/**
	 * Tests get_input_styles for text-based fields.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_input_styles_text_field(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'            => 'text',
				'inputFontSize'        => '16px',
				'fieldTextColor'       => '#333',
				'fieldBackgroundColor' => '#fff',
			)
		);

		$styles = $form_field->get_input_styles();

		$this->assertStringContainsString(
			'font-size:16px',
			$styles,
			'Failed to assert input styles contain font-size.'
		);
		$this->assertStringContainsString(
			'color:#333',
			$styles,
			'Failed to assert input styles contain color.'
		);
		$this->assertStringContainsString(
			'background-color:#fff',
			$styles,
			'Failed to assert input styles contain background-color.'
		);
	}

	/**
	 * Tests get_input_styles for checkbox field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_input_styles_checkbox_field(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'      => 'checkbox',
				'inputFontSize'  => '16px',
				'fieldTextColor' => '#333',
			)
		);

		$styles = $form_field->get_input_styles();

		$this->assertEmpty(
			$styles,
			'Failed to assert checkbox field has no input styles.'
		);
	}

	/**
	 * Tests get_input_styles for radio field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_input_styles_radio_field(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'      => 'radio',
				'inputFontSize'  => '16px',
				'fieldTextColor' => '#333',
			)
		);

		$styles = $form_field->get_input_styles();

		$this->assertEmpty(
			$styles,
			'Failed to assert radio field has no input styles.'
		);
	}

	/**
	 * Tests get_input_styles for hidden field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_input_styles_hidden_field(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'hidden',
			)
		);

		$styles = $form_field->get_input_styles();

		$this->assertEmpty(
			$styles,
			'Failed to assert hidden field has no input styles.'
		);
	}

	/**
	 * Tests get_label_styles method.
	 *
	 * @since 0.33.0
	 * @covers ::get_label_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_label_styles(): void {
		$form_field = new Form_Field(
			array(
				'labelTextColor' => '#000',
			)
		);

		$styles = $form_field->get_label_styles();

		$this->assertStringContainsString(
			'color:#000',
			$styles,
			'Failed to assert label styles contain color.'
		);
	}

	/**
	 * Tests get_label_wrapper_styles method.
	 *
	 * @since 0.33.0
	 * @covers ::get_label_wrapper_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_label_wrapper_styles(): void {
		$form_field = new Form_Field(
			array(
				'labelFontSize'   => '14px',
				'labelLineHeight' => 1.5,
			)
		);

		$styles = $form_field->get_label_wrapper_styles();

		$this->assertStringContainsString(
			'font-size:14px',
			$styles,
			'Failed to assert label wrapper styles contain font-size.'
		);
		$this->assertStringContainsString(
			'line-height:1.5',
			$styles,
			'Failed to assert label wrapper styles contain line-height.'
		);
	}

	/**
	 * Tests get_required_styles method.
	 *
	 * @since 0.33.0
	 * @covers ::get_required_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_required_styles(): void {
		$form_field = new Form_Field(
			array(
				'requiredTextColor' => '#f00',
			)
		);

		$styles = $form_field->get_required_styles();

		$this->assertStringContainsString(
			'color:#f00',
			$styles,
			'Failed to assert required styles contain color.'
		);
	}

	/**
	 * Tests get_option_styles method.
	 *
	 * @since 0.33.0
	 * @covers ::get_option_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_option_styles(): void {
		$form_field = new Form_Field(
			array(
				'optionFontSize'   => '12px',
				'optionLineHeight' => 1.4,
				'optionTextColor'  => '#555',
			)
		);

		$styles = $form_field->get_option_styles();

		$this->assertStringContainsString(
			'font-size:12px',
			$styles,
			'Failed to assert option styles contain font-size.'
		);
		$this->assertStringContainsString(
			'line-height:1.4',
			$styles,
			'Failed to assert option styles contain line-height.'
		);
		$this->assertStringContainsString(
			'color:#555',
			$styles,
			'Failed to assert option styles contain color.'
		);
	}

	/**
	 * Tests get_wrapper_classes for text field.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_classes
	 *
	 * @return void
	 */
	public function test_get_wrapper_classes_text_field(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
			)
		);

		$classes = $form_field->get_wrapper_classes();

		$this->assertContains(
			'gatherpress-form-field--text',
			$classes,
			'Failed to assert wrapper classes contain field type class.'
		);
	}

	/**
	 * Tests get_wrapper_classes with inline layout.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_classes
	 *
	 * @return void
	 */
	public function test_get_wrapper_classes_inline_layout(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'text',
				'inlineLayout' => true,
			)
		);

		$classes = $form_field->get_wrapper_classes();

		$this->assertContains(
			'gatherpress-inline-layout',
			$classes,
			'Failed to assert wrapper classes contain inline layout class.'
		);
	}

	/**
	 * Tests get_wrapper_classes without custom className.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_classes
	 *
	 * @return void
	 */
	public function test_get_wrapper_classes_without_custom_class(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
			)
		);

		$classes = $form_field->get_wrapper_classes();

		$this->assertContains(
			'gatherpress-form-field--text',
			$classes,
			'Failed to assert wrapper classes contain field type class.'
		);
		$this->assertCount(
			1,
			$classes,
			'Failed to assert wrapper classes only contain field type class.'
		);
	}

	/**
	 * Tests get_wrapper_classes for checkbox field without inline layout.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_classes
	 *
	 * @return void
	 */
	public function test_get_wrapper_classes_checkbox_no_inline(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'checkbox',
				'inlineLayout' => true,
			)
		);

		$classes = $form_field->get_wrapper_classes();

		$this->assertNotContains(
			'gatherpress-inline-layout',
			$classes,
			'Failed to assert checkbox field does not have inline layout class.'
		);
	}

	/**
	 * Tests get_wrapper_classes for textarea field without inline layout.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_classes
	 *
	 * @return void
	 */
	public function test_get_wrapper_classes_textarea_no_inline(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'textarea',
				'inlineLayout' => true,
			)
		);

		$classes = $form_field->get_wrapper_classes();

		$this->assertNotContains(
			'gatherpress-inline-layout',
			$classes,
			'Failed to assert textarea field does not have inline layout class.'
		);
	}

	/**
	 * Tests get_wrapper_attributes method.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_attributes
	 *
	 * @return void
	 */
	public function test_get_wrapper_attributes(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'email',
			)
		);

		$attributes = $form_field->get_wrapper_attributes();

		$this->assertStringContainsString(
			'gatherpress-form-field--email',
			$attributes,
			'Failed to assert wrapper attributes contain field type class.'
		);
	}

	/**
	 * Tests get_wrapper_attributes contains basic structure.
	 *
	 * @since 0.33.0
	 * @covers ::get_wrapper_attributes
	 *
	 * @return void
	 */
	public function test_get_wrapper_attributes_basic_structure(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
			)
		);

		$attributes = $form_field->get_wrapper_attributes();

		$this->assertIsString(
			$attributes,
			'Failed to assert wrapper attributes is a string.'
		);
		$this->assertNotEmpty(
			$attributes,
			'Failed to assert wrapper attributes is not empty.'
		);
	}

	/**
	 * Tests get_input_attributes for checkbox field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_checkbox(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'checkbox',
				'fieldName' => 'accept_terms',
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'type="checkbox"',
			$attributes,
			'Failed to assert checkbox attributes contain type.'
		);
		$this->assertStringContainsString(
			'name="accept_terms"',
			$attributes,
			'Failed to assert checkbox attributes contain name.'
		);
		$this->assertStringContainsString(
			'value="1"',
			$attributes,
			'Failed to assert checkbox attributes contain value.'
		);
	}

	/**
	 * Tests get_input_attributes for radio field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_radio(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'radio',
				'fieldName' => 'choice',
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'type="radio"',
			$attributes,
			'Failed to assert radio attributes contain type.'
		);
		$this->assertStringContainsString(
			'name="choice"',
			$attributes,
			'Failed to assert radio attributes contain name.'
		);
	}

	/**
	 * Tests autocomplete token inference from the field type.
	 *
	 * Empty or absent means "infer": email/url/tel derive their specific
	 * token and other types fall back to the generic `on`. Any stored
	 * token — including `on`, which the editor control offers — is an
	 * author choice and wins over inference.
	 *
	 * @since 0.36.0
	 * @covers ::resolve_autocomplete
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_resolve_autocomplete_infers_token_from_field_type(): void {
		$email_field = new Form_Field( array( 'fieldType' => 'email' ) );
		$this->assertStringContainsString(
			'autocomplete="email"',
			$email_field->get_input_attributes(),
			'Failed to assert email fields infer the email token.'
		);

		$url_field = new Form_Field( array( 'fieldType' => 'url' ) );
		$this->assertStringContainsString(
			'autocomplete="url"',
			$url_field->get_input_attributes(),
			'Failed to assert url fields infer the url token.'
		);

		$tel_field = new Form_Field( array( 'fieldType' => 'tel' ) );
		$this->assertStringContainsString(
			'autocomplete="tel"',
			$tel_field->get_input_attributes(),
			'Failed to assert tel fields infer the tel token.'
		);

		$stored_on = new Form_Field(
			array(
				'fieldType'    => 'tel',
				'autocomplete' => 'on',
			)
		);
		$this->assertStringContainsString(
			'autocomplete="on"',
			$stored_on->get_input_attributes(),
			'Failed to assert a stored "on" is an explicit author choice and wins over inference.'
		);

		$explicit = new Form_Field(
			array(
				'fieldType'    => 'text',
				'autocomplete' => 'name',
			)
		);
		$this->assertStringContainsString(
			'autocomplete="name"',
			$explicit->get_input_attributes(),
			'Failed to assert an explicit token wins over inference.'
		);

		$text_field = new Form_Field( array( 'fieldType' => 'text' ) );
		$this->assertStringContainsString(
			'autocomplete="on"',
			$text_field->get_input_attributes(),
			'Failed to assert types without an unambiguous token keep "on".'
		);
	}

	/**
	 * Tests the aria-describedby association for rendered help text.
	 *
	 * @since 0.36.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_help_text_describedby(): void {
		$with_help  = new Form_Field(
			array(
				'fieldType' => 'text',
				'helpText'  => 'Shown on your badge.',
			)
		);
		$attributes = $with_help->get_input_attributes();
		$this->assertMatchesRegularExpression(
			'/aria-describedby="gatherpress_\d+-help"/',
			$attributes,
			'Failed to assert help text wires aria-describedby to the help element id.'
		);

		$without_help = new Form_Field( array( 'fieldType' => 'text' ) );
		$this->assertStringNotContainsString(
			'aria-describedby',
			$without_help->get_input_attributes(),
			'Failed to assert fields without help text carry no dangling reference.'
		);

		$radio_with_help = new Form_Field(
			array(
				'fieldType' => 'radio',
				'helpText'  => 'Choose one option.',
			)
		);
		$this->assertStringNotContainsString(
			'aria-describedby',
			$radio_with_help->get_input_attributes(),
			'Failed to assert radio inputs leave the association to the fieldset.'
		);
	}

	/**
	 * Tests get_input_attributes for select field.
	 *
	 * @since 0.36.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_select(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'select',
				'fieldName' => 'choice',
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'name="choice"',
			$attributes,
			'Failed to assert select attributes contain name.'
		);
		$this->assertStringNotContainsString(
			' type=',
			' ' . $attributes,
			'Failed to assert select attributes do not contain an input type.'
		);
	}

	/**
	 * Tests get_input_attributes for textarea field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_textarea(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'textarea',
				'fieldName'    => 'message',
				'placeholder'  => 'Enter message',
				'textareaRows' => 5,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'name="message"',
			$attributes,
			'Failed to assert textarea attributes contain name.'
		);
		$this->assertStringContainsString(
			'placeholder="Enter message"',
			$attributes,
			'Failed to assert textarea attributes contain placeholder.'
		);
		$this->assertStringContainsString(
			'rows="5"',
			$attributes,
			'Failed to assert textarea attributes contain rows.'
		);
	}

	/**
	 * Tests get_input_attributes for textarea with min and max length.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_textarea_min_max(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'textarea',
				'fieldName' => 'message',
				'minValue'  => 10,
				'maxValue'  => 500,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'minlength="10"',
			$attributes,
			'Failed to assert textarea attributes contain minlength.'
		);
		$this->assertStringContainsString(
			'maxlength="500"',
			$attributes,
			'Failed to assert textarea attributes contain maxlength.'
		);
	}

	/**
	 * Tests get_input_attributes for hidden field.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_hidden(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'  => 'hidden',
				'fieldName'  => 'token',
				'fieldValue' => 'abc123',
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'type="hidden"',
			$attributes,
			'Failed to assert hidden attributes contain type.'
		);
		$this->assertStringContainsString(
			'name="token"',
			$attributes,
			'Failed to assert hidden attributes contain name.'
		);
		$this->assertStringContainsString(
			'value="abc123"',
			$attributes,
			'Failed to assert hidden attributes contain value.'
		);
	}

	/**
	 * Tests get_input_attributes for number field with min and max.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_number_min_max(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'number',
				'fieldName' => 'quantity',
				'minValue'  => 1,
				'maxValue'  => 100,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'type="number"',
			$attributes,
			'Failed to assert number attributes contain type.'
		);
		$this->assertStringContainsString(
			'min="1"',
			$attributes,
			'Failed to assert number attributes contain min.'
		);
		$this->assertStringContainsString(
			'max="100"',
			$attributes,
			'Failed to assert number attributes contain max.'
		);
	}

	/**
	 * Tests get_input_attributes for text field with minlength and maxlength.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_text_min_max(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
				'fieldName' => 'username',
				'minValue'  => 3,
				'maxValue'  => 20,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'minlength="3"',
			$attributes,
			'Failed to assert text attributes contain minlength.'
		);
		$this->assertStringContainsString(
			'maxlength="20"',
			$attributes,
			'Failed to assert text attributes contain maxlength.'
		);
	}

	/**
	 * Tests get_input_attributes with required attribute.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_required(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
				'fieldName' => 'name',
				'required'  => true,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringContainsString(
			'required="required"',
			$attributes,
			'Failed to assert attributes contain required.'
		);
	}

	/**
	 * Tests get_input_attributes for hidden field without required.
	 *
	 * @since 0.33.0
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_get_input_attributes_hidden_no_required(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'  => 'hidden',
				'fieldName'  => 'token',
				'fieldValue' => 'abc123',
				'required'   => true,
			)
		);

		$attributes = $form_field->get_input_attributes();

		$this->assertStringNotContainsString(
			'required',
			$attributes,
			'Failed to assert hidden field does not have required attribute.'
		);
	}

	/**
	 * The template each supported field type renders with.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{string, string}> The field type and its template file.
	 */
	public function data_supported_field_types(): array {
		return array(
			'text'     => array( 'text', 'default.php' ),
			'email'    => array( 'email', 'default.php' ),
			'tel'      => array( 'tel', 'default.php' ),
			'url'      => array( 'url', 'default.php' ),
			'number'   => array( 'number', 'default.php' ),
			'textarea' => array( 'textarea', 'textarea.php' ),
			'checkbox' => array( 'checkbox', 'checkbox.php' ),
			'radio'    => array( 'radio', 'radio.php' ),
			'select'   => array( 'select', 'select.php' ),
			'hidden'   => array( 'hidden', 'hidden.php' ),
		);
	}

	/**
	 * Each supported field type keeps its type and renders with its own template.
	 *
	 * @since 0.37.3
	 *
	 * @dataProvider data_supported_field_types
	 *
	 * @covers ::get_supported_field_type
	 * @covers ::get_template_path
	 * @covers ::process_attributes
	 *
	 * @param string $field_type The field type.
	 * @param string $template   The template file it renders with.
	 *
	 * @return void
	 */
	public function test_supported_field_type_uses_its_template( string $field_type, string $template ): void {
		$form_field = new Form_Field( array( 'fieldType' => $field_type ) );

		$this->assertSame( $field_type, $form_field->get_field_type(), 'Failed to assert the type is kept.' );
		$this->assertSame(
			GATHERPRESS_CORE_PATH . '/includes/templates/blocks/form-field/' . $template,
			$form_field->get_template_path(),
			'Failed to assert the type renders with its own template.'
		);
		$this->assertFileExists( $form_field->get_template_path(), 'Failed to assert the template exists.' );
	}

	/**
	 * Values that are not a supported field type.
	 *
	 * The first two name template files that exist, so a path built from the
	 * value would load them.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{mixed}> The `fieldType` attribute.
	 */
	public function data_unsupported_field_types(): array {
		return array(
			'a template that is not a type' => array( 'default' ),
			'a path'                        => array( '../event-date' ),
			'an unknown type'               => array( 'unknown' ),
			'another letter case'           => array( 'Radio' ),
			'an empty string'               => array( '' ),
			'null'                          => array( null ),
			'a number'                      => array( 0 ),
			'true'                          => array( true ),
			'an array'                      => array( array( 'radio' ) ),
		);
	}

	/**
	 * An unsupported field type becomes a text field.
	 *
	 * @since 0.37.3
	 *
	 * @dataProvider data_unsupported_field_types
	 *
	 * @covers ::get_supported_field_type
	 * @covers ::get_template_path
	 * @covers ::process_attributes
	 * @covers ::resolve_autocomplete
	 *
	 * @param mixed $field_type The `fieldType` attribute.
	 *
	 * @return void
	 */
	public function test_unsupported_field_type_becomes_text( $field_type ): void {
		$form_field = new Form_Field( array( 'fieldType' => $field_type ) );

		$this->assertSame( 'text', $form_field->get_field_type(), 'Failed to assert the type becomes text.' );
		$this->assertSame(
			GATHERPRESS_CORE_PATH . '/includes/templates/blocks/form-field/default.php',
			$form_field->get_template_path(),
			'Failed to assert the default template is used.'
		);
		$this->assertStringContainsString(
			' type="text"',
			$form_field->get_html(),
			'Failed to assert a text input is rendered.'
		);
	}

	/**
	 * Checks a field type on its own, with and without the attribute.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_supported_field_type
	 *
	 * @return void
	 */
	public function test_get_supported_field_type(): void {
		$form_field = new Form_Field( array() );

		$this->assertSame(
			'select',
			Utility::invoke_hidden_method(
				$form_field,
				'get_supported_field_type',
				array( array( 'fieldType' => 'select' ) )
			),
			'Failed to assert a supported type is returned.'
		);
		$this->assertSame(
			'text',
			Utility::invoke_hidden_method(
				$form_field,
				'get_supported_field_type',
				array( array( 'fieldType' => 'unknown' ) )
			),
			'Failed to assert an unsupported type becomes text.'
		);
		$this->assertSame(
			'text',
			Utility::invoke_hidden_method( $form_field, 'get_supported_field_type', array( array() ) ),
			'Failed to assert a missing type becomes text.'
		);
	}

	/**
	 * The block accepts the same field types as the class that renders it.
	 *
	 * @since 0.37.3
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_block_json_lists_the_supported_field_types(): void {
		$block = wp_json_file_decode(
			GATHERPRESS_CORE_PATH . '/src/blocks/form-field/block.json',
			array( 'associative' => true )
		);

		$this->assertSame(
			Form_Field::FIELD_TYPES,
			$block['attributes']['fieldType']['enum'] ?? array(),
			'Failed to assert block.json lists the supported field types.'
		);
	}

	/**
	 * Tests get_template_path for existing field type.
	 *
	 * @since 0.33.0
	 * @covers ::get_template_path
	 *
	 * @return void
	 */
	public function test_get_template_path_existing(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'radio',
			)
		);

		$template_path = $form_field->get_template_path();

		$this->assertStringContainsString(
			'radio.php',
			$template_path,
			'Failed to assert template path contains radio.php.'
		);
		$this->assertFileExists(
			$template_path,
			'Failed to assert radio template file exists.'
		);
	}

	/**
	 * Tests get_template_path for select field type.
	 *
	 * @since 0.36.0
	 * @covers ::get_template_path
	 *
	 * @return void
	 */
	public function test_get_template_path_select(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'select',
			)
		);

		$template_path = $form_field->get_template_path();

		$this->assertStringContainsString(
			'select.php',
			$template_path,
			'Failed to assert template path contains select.php.'
		);
		$this->assertFileExists(
			$template_path,
			'Failed to assert select template file exists.'
		);
	}

	/**
	 * Tests get_template_path falls back to default for non-existing field type.
	 *
	 * @since 0.33.0
	 * @covers ::get_template_path
	 *
	 * @return void
	 */
	public function test_get_template_path_default_fallback(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'email',
			)
		);

		$template_path = $form_field->get_template_path();

		$this->assertStringContainsString(
			'default.php',
			$template_path,
			'Failed to assert template path falls back to default.php.'
		);
		$this->assertFileExists(
			$template_path,
			'Failed to assert default template file exists.'
		);
	}

	/**
	 * Tests get_html returns the markup that render echoes.
	 *
	 * The pair has to agree, since render() is the block path and get_html()
	 * is what a consumer composing markup calls.
	 *
	 * @since 0.36.0
	 * @covers ::get_html
	 * @covers ::render
	 * @covers ::get_template_variables
	 *
	 * @return void
	 */
	public function test_get_html_matches_render(): void {
		$attributes = array(
			'fieldType' => 'email',
			'fieldName' => 'contact',
			'label'     => 'Backup email',
			'required'  => true,
			'inputId'   => 'gatherpress_fixed_id',
		);

		$html = ( new Form_Field( $attributes ) )->get_html();

		ob_start();
		( new Form_Field( $attributes ) )->render();
		$echoed = ob_get_clean();

		$this->assertNotEmpty( $html, 'get_html() should return the rendered markup.' );
		$this->assertSame( $echoed, $html, 'render() should echo exactly what get_html() returns.' );
		$this->assertStringContainsString( 'name="contact"', $html );
		$this->assertStringContainsString( 'type="email"', $html );
	}

	/**
	 * Tests a caller-supplied input id is used as given.
	 *
	 * Without one the id is random, which is fine for a single render and
	 * useless for deterministic markup.
	 *
	 * @since 0.36.0
	 * @covers ::get_input_id
	 * @covers ::process_attributes
	 *
	 * @return void
	 */
	public function test_supplied_input_id_is_used(): void {
		$attributes = array(
			'fieldType' => 'text',
			'fieldName' => 'dietary',
			'label'     => 'Dietary needs',
			'inputId'   => 'my_plugin_dietary',
		);

		$first  = ( new Form_Field( $attributes ) )->get_html();
		$second = ( new Form_Field( $attributes ) )->get_html();

		$this->assertStringContainsString( 'id="my_plugin_dietary"', $first );
		$this->assertStringContainsString( 'for="my_plugin_dietary"', $first );
		$this->assertSame( $first, $second, 'A supplied id should make the markup deterministic.' );
	}

	/**
	 * Tests an id is generated when the caller supplies none.
	 *
	 * @since 0.36.0
	 * @covers ::get_input_id
	 *
	 * @return void
	 */
	public function test_input_id_is_generated_when_absent(): void {
		$attributes = array(
			'fieldType' => 'text',
			'fieldName' => 'dietary',
			'label'     => 'Dietary needs',
		);

		$first  = ( new Form_Field( $attributes ) )->get_html();
		$second = ( new Form_Field( array_merge( $attributes, array( 'inputId' => '   ' ) ) ) )->get_html();

		$this->assertMatchesRegularExpression(
			'/id="gatherpress_\d+"/',
			$first,
			'An absent id should be generated.'
		);
		$this->assertMatchesRegularExpression(
			'/id="gatherpress_\d+"/',
			$second,
			'A blank id should be treated as absent.'
		);
	}

	/**
	 * Tests get_html works from a partial attributes array.
	 *
	 * Every key is optional, which is what lets a consumer outside the
	 * editor hand over only what it knows.
	 *
	 * @since 0.36.0
	 * @covers ::get_html
	 *
	 * @return void
	 */
	public function test_get_html_with_minimal_attributes(): void {
		$html = ( new Form_Field( array( 'fieldName' => 'note' ) ) )->get_html();

		$this->assertStringContainsString( 'name="note"', $html, 'The field name should survive.' );
		$this->assertStringContainsString( 'type="text"', $html, 'The type should default to text.' );
	}

	/**
	 * Tests render method.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_select(): void {
			$form_field = new Form_Field(
				array(
					'fieldType'    => 'select',
					'fieldName'    => 'choice',
					'fieldValue'   => 'large',
					'label'        => 'Size',
					'radioOptions' => array(
						array(
							'label' => 'Small',
							'value' => 'small',
						),
						array(
							'label' => 'Large',
							'value' => 'large',
						),
					),
				)
			);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringContainsString( '<select', $output );
		$this->assertStringContainsString( 'name="choice"', $output );
		$this->assertStringContainsString( '<option value="small"', $output );
		$this->assertStringContainsString( '<option value="large"', $output );
		$this->assertStringContainsString(
			'value="large" selected=\'selected\'',
			$output
		);
		$this->assertStringNotContainsString( '<input', $output );
	}

	/**
	 * Renders a select with an option valued '0' to confirm the template
	 * preserves the '0' string instead of falling back to the label.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_select_preserves_zero_value(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'select',
				'fieldName'    => 'guests',
				'fieldValue'   => '0',
				'label'        => 'Guests',
				'radioOptions' => array(
					array(
						'label' => 'None',
						'value' => '0',
					),
				),
			)
		);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'<option value="0"',
			$output,
			"Option with value '0' must render with value '0', not fall back to its label."
		);
		$this->assertStringContainsString(
			'value="0" selected=\'selected\'',
			$output,
			"Stored option valued '0' must render selected so it survives as the stored field value."
		);
		$this->assertStringNotContainsString(
			'<option value="None"',
			$output,
			"Template must not collapse option valued '0' to its label, or schema validation rejects valid submissions."
		);
	}

	/**
	 * Renders a required select with no stored value to confirm the disabled
	 * placeholder option is emitted so the required attribute can actually fire.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_select_required_empty_emits_placeholder(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'select',
				'fieldName'    => 'choice',
				'required'     => true,
				'label'        => 'Size',
				'radioOptions' => array(
					array(
						'label' => 'Small',
						'value' => 'small',
					),
				),
			)
		);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'required="required"',
			$output,
			'Required select must still emit the required attribute.'
		);
		$this->assertStringContainsString(
			'<option value="" disabled selected>',
			$output,
			'Required select with no stored value must emit a disabled, selected '
			. 'placeholder option so the control starts empty and required can fire.'
		);
		$this->assertStringContainsString(
			'Select an option',
			$output,
			'Placeholder option must carry the visible prompt copy.'
		);
	}

	/**
	 * Renders a required select with a chosen value to confirm the placeholder
	 * is absent so the chosen option stays the visible default.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_select_required_with_value_skips_placeholder(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'select',
				'fieldName'    => 'choice',
				'required'     => true,
				'fieldValue'   => 'small',
				'label'        => 'Size',
				'radioOptions' => array(
					array(
						'label' => 'Small',
						'value' => 'small',
					),
				),
			)
		);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringNotContainsString(
			'value="" disabled',
			$output,
			'Required select with a chosen value must not emit the empty placeholder.'
		);
		$this->assertStringContainsString(
			'<option value="small"',
			$output,
			'Chosen option must still render even when the placeholder is omitted.'
		);
		$this->assertStringContainsString(
			'value="small" selected=\'selected\'',
			$output,
			'Chosen option must render selected so the stored value survives.'
		);
	}

	/**
	 * Renders a radio with an option valued '0' to confirm the template
	 * preserves the '0' string instead of falling back to the label.
	 *
	 * @since 0.36.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_radio_preserves_zero_value(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'    => 'radio',
				'fieldName'    => 'guests',
				'fieldValue'   => '0',
				'label'        => 'Guests',
				'radioOptions' => array(
					array(
						'label' => 'None',
						'value' => '0',
					),
				),
			)
		);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'value="0"',
			$output,
			"Radio option with value '0' must render with value '0', not fall back to its label."
		);
		$this->assertStringContainsString(
			"checked='checked'",
			$output,
			"Stored radio option valued '0' must render checked so it survives as the stored field value."
		);
		$this->assertStringNotContainsString(
			'value="None"',
			$output,
			"Radio template must not collapse option valued '0' to its label."
		);
	}

	/**
	 * Tests render method.
	 *
	 * @since 0.33.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render(): void {
		$form_field = new Form_Field(
			array(
				'fieldType'   => 'text',
				'fieldName'   => 'test_field',
				'label'       => 'Test Label',
				'placeholder' => 'Enter text',
			)
		);

		ob_start();
		$form_field->render();
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'name="test_field"',
			$output,
			'Failed to assert render output contains field name.'
		);
		$this->assertStringContainsString(
			'Test Label',
			$output,
			'Failed to assert render output contains label.'
		);
	}

	/**
	 * Tests that className is NOT preserved through process_attributes.
	 *
	 * This test proves that the className checking code at lines 310-312 and 338-339
	 * is dead code because process_attributes() does not preserve className.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::process_attributes
	 * @covers ::get_wrapper_classes
	 * @covers ::get_wrapper_attributes
	 *
	 * @return void
	 */
	public function test_className_not_preserved_in_attributes(): void {
		// Create form field with className in raw attributes.
		$form_field = new Form_Field(
			array(
				'fieldName' => 'test_field',
				'className' => 'my-custom-class another-class',
			)
		);

		// Use reflection to access processed attributes.
		$reflection = new \ReflectionClass( $form_field );
		$property   = $reflection->getProperty( 'attributes' );
		$property->setAccessible( true );
		$processed_attrs = $property->getValue( $form_field );

		// Verify className is NOT in processed attributes.
		$this->assertArrayNotHasKey(
			'className',
			$processed_attrs,
			'className should NOT be preserved in processed attributes'
		);

		// Verify wrapper classes do NOT include custom className.
		$method = $reflection->getMethod( 'get_wrapper_classes' );
		$method->setAccessible( true );
		$wrapper_classes = $method->invoke( $form_field );

		$this->assertNotContains(
			'my-custom-class',
			$wrapper_classes,
			'Custom className should NOT be in wrapper classes'
		);
		$this->assertNotContains(
			'another-class',
			$wrapper_classes,
			'Custom className should NOT be in wrapper classes'
		);
	}

	/**
	 * Tests that data-* attributes are NOT preserved through process_attributes.
	 *
	 * This test proves that the data-* attribute checking code at lines 345-348
	 * is dead code because process_attributes() does not preserve data-* attributes.
	 *
	 * @since 0.33.0
	 * @covers ::__construct
	 * @covers ::process_attributes
	 * @covers ::get_wrapper_attributes
	 *
	 * @return void
	 */
	public function test_data_attributes_not_preserved(): void {
		// Create form field with data-* attributes.
		$form_field = new Form_Field(
			array(
				'fieldName'      => 'test_field',
				'data-custom'    => 'custom-value',
				'data-test-attr' => 'test-value',
			)
		);

		// Use reflection to access processed attributes.
		$reflection = new \ReflectionClass( $form_field );
		$property   = $reflection->getProperty( 'attributes' );
		$property->setAccessible( true );
		$processed_attrs = $property->getValue( $form_field );

		// Verify data-* attributes are NOT in processed attributes.
		$this->assertArrayNotHasKey(
			'data-custom',
			$processed_attrs,
			'data-custom should NOT be preserved in processed attributes'
		);
		$this->assertArrayNotHasKey(
			'data-test-attr',
			$processed_attrs,
			'data-test-attr should NOT be preserved in processed attributes'
		);

		// Verify wrapper attributes do NOT include data-* attributes.
		$wrapper_attrs = $form_field->get_wrapper_attributes();

		$this->assertStringNotContainsString(
			'data-custom',
			$wrapper_attrs,
			'data-custom should NOT be in wrapper attributes'
		);
		$this->assertStringNotContainsString(
			'data-test-attr',
			$wrapper_attrs,
			'data-test-attr should NOT be in wrapper attributes'
		);
	}

	/**
	 * Coverage for wp_kses_post allowing standard post and tooltip HTML.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_wp_kses_post_allows_post_and_tooltip_tags(): void {
		$allowed_html = wp_kses_allowed_html( 'post' );

		// Verify standard post HTML tags are allowed.
		$this->assertArrayHasKey(
			'strong',
			$allowed_html,
			'Should allow strong tag from post HTML.'
		);
		$this->assertArrayHasKey(
			'em',
			$allowed_html,
			'Should allow em tag from post HTML.'
		);
		$this->assertArrayHasKey(
			'a',
			$allowed_html,
			'Should allow anchor tag from post HTML.'
		);

		// Verify span with data-* attributes is allowed (for tooltips).
		$this->assertArrayHasKey(
			'span',
			$allowed_html,
			'Should allow span tag.'
		);
		$this->assertArrayHasKey(
			'data-*',
			$allowed_html['span'],
			'Should allow data-* attributes on span for tooltips.'
		);
	}

	/**
	 * Coverage for labels with standard HTML being properly escaped.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_label_allows_standard_html_formatting(): void {
		// Test that standard formatting HTML is preserved.
		$label_with_formatting = '<strong>Required</strong> field with <em>emphasis</em>';
		$escaped_label         = wp_kses_post( $label_with_formatting );

		$this->assertStringContainsString(
			'<strong>Required</strong>',
			$escaped_label,
			'Strong tags should be preserved in label.'
		);
		$this->assertStringContainsString(
			'<em>emphasis</em>',
			$escaped_label,
			'Em tags should be preserved in label.'
		);
	}

	/**
	 * Coverage for labels with tooltip markup being properly escaped.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_label_allows_tooltip_markup(): void {
		// Test that tooltip markup is preserved.
		$label_with_tooltip = 'Field <span class="gatherpress-tooltip" '
			. 'data-gatherpress-tooltip="Help text">with tooltip</span>';
		$escaped_label      = wp_kses_post( $label_with_tooltip );

		$this->assertStringContainsString(
			'gatherpress-tooltip',
			$escaped_label,
			'Tooltip class should be preserved in label.'
		);
		$this->assertStringContainsString(
			'data-gatherpress-tooltip="Help text"',
			$escaped_label,
			'Tooltip data attribute should be preserved in label.'
		);
	}

	/**
	 * Coverage for labels with dangerous HTML being stripped.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_label_strips_dangerous_html(): void {
		// Test that dangerous HTML tags are stripped.
		$label_with_script = 'Field <script>alert("xss")</script>';
		$escaped_label     = wp_kses_post( $label_with_script );

		$this->assertStringNotContainsString(
			'<script>',
			$escaped_label,
			'Script tags should be stripped from label.'
		);

		// Test that onclick handlers are stripped from allowed tags.
		$label_with_onclick = 'Field <span onclick="alert(1)">text</span>';
		$escaped_onclick    = wp_kses_post( $label_with_onclick );

		$this->assertStringNotContainsString(
			'onclick',
			$escaped_onclick,
			'Onclick handlers should be stripped from span tags.'
		);
	}

	/**
	 * Tests get_input_styles fallback values for text fields without colors.
	 *
	 * @since 0.34.0
	 * @covers ::get_input_styles
	 * @covers ::add_style
	 * @covers ::compile_styles
	 *
	 * @return void
	 */
	public function test_get_input_styles_text_field_no_colors(): void {
		$form_field = new Form_Field(
			array(
				'fieldType' => 'text',
			)
		);

		$styles = $form_field->get_input_styles();

		$this->assertStringContainsString(
			'background-color:transparent',
			$styles,
			'Failed to assert fallback transparent background for text field without background color.'
		);
		$this->assertStringContainsString(
			'color:inherit',
			$styles,
			'Failed to assert fallback inherit color for text field without text color.'
		);
	}

	/**
	 * Create a user with a known display name and email and log them in.
	 *
	 * @return int The user ID.
	 */
	protected function login_prefill_user(): int {
		$user_id = $this->factory->user->create(
			array(
				'display_name' => 'Jane Attendee',
				'user_email'   => 'jane@example.test',
			)
		);

		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * With the prefill toggle on, a logged-in user's display name fills an
	 * empty text field and their account email fills an empty email field.
	 *
	 * @since 0.35.0
	 * @covers ::__construct
	 * @covers ::maybe_prefill_field_value
	 *
	 * @return void
	 */
	public function test_prefill_fills_text_and_email_for_logged_in_user(): void {
		$this->login_prefill_user();

		$text_field = new Form_Field(
			array(
				'fieldType'          => 'text',
				'fieldName'          => 'author',
				'prefillCurrentUser' => true,
			)
		);

		$this->assertStringContainsString(
			'value="Jane Attendee"',
			$text_field->get_input_attributes(),
			'A prefill-enabled text field should carry the display name.'
		);

		$email_field = new Form_Field(
			array(
				'fieldType'          => 'email',
				'fieldName'          => 'email',
				'prefillCurrentUser' => true,
			)
		);

		$this->assertStringContainsString(
			'value="jane@example.test"',
			$email_field->get_input_attributes(),
			'A prefill-enabled email field should carry the account email.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Logged-out visitors get the authored default value even when the
	 * toggle is on, and logged-in users get the default when the toggle
	 * is off.
	 *
	 * @since 0.35.0
	 * @covers ::maybe_prefill_field_value
	 *
	 * @return void
	 */
	public function test_prefill_skips_logged_out_visitors_and_disabled_toggle(): void {
		wp_set_current_user( 0 );

		$logged_out = new Form_Field(
			array(
				'fieldType'          => 'email',
				'fieldName'          => 'email',
				'fieldValue'         => 'default@example.test',
				'prefillCurrentUser' => true,
			)
		);

		$this->assertStringContainsString(
			'value="default@example.test"',
			$logged_out->get_input_attributes(),
			'A logged-out visitor should see the authored default value.'
		);

		$this->login_prefill_user();

		$toggle_off = new Form_Field(
			array(
				'fieldType'  => 'email',
				'fieldName'  => 'email',
				'fieldValue' => 'default@example.test',
			)
		);

		$this->assertStringContainsString(
			'value="default@example.test"',
			$toggle_off->get_input_attributes(),
			'Without the toggle, a logged-in user still sees the default value.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * For a logged-in user the prefill trumps an authored default value,
	 * and field types other than text/email are never prefilled.
	 *
	 * @since 0.35.0
	 * @covers ::maybe_prefill_field_value
	 *
	 * @return void
	 */
	public function test_prefill_trumps_authored_value_and_skips_other_types(): void {
		$this->login_prefill_user();

		$authored = new Form_Field(
			array(
				'fieldType'          => 'text',
				'fieldName'          => 'author',
				'fieldValue'         => 'Authored Name',
				'prefillCurrentUser' => true,
			)
		);

		$this->assertStringContainsString(
			'value="Jane Attendee"',
			$authored->get_input_attributes(),
			'For a logged-in user, the prefill overrides the authored default value.'
		);

		$url_field = new Form_Field(
			array(
				'fieldType'          => 'url',
				'fieldName'          => 'website',
				'prefillCurrentUser' => true,
			)
		);

		$this->assertStringContainsString(
			'value=""',
			$url_field->get_input_attributes(),
			'Field types other than text and email are never prefilled.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * Puts the RSVP Form block in the middle of rendering a returned submission.
	 *
	 * @since 0.37.0
	 *
	 * @param array<string, string> $errors Error messages keyed by field name.
	 * @param array<string, string> $values Submitted values keyed by field name.
	 *
	 * @return void
	 */
	private function set_returned_form( array $errors, array $values ): void {
		$instance = Rsvp_Form::get_instance();

		Utility::set_and_get_hidden_property(
			$instance,
			'returned_form',
			array(
				'token'          => 'abcdefghijABCDEFGHIJ',
				'post_id'        => 1,
				'form_schema_id' => 'form_0',
				'errors'         => $errors,
				'form_error'     => '',
				'values'         => $values,
			)
		);
		Utility::set_and_get_hidden_property( $instance, 'shown_errors', array() );
		Utility::set_and_get_hidden_property( $instance, 'autofocus_claimed', false );
	}

	/**
	 * Clears the returned submission the RSVP Form block was rendering.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function clear_returned_form(): void {
		Utility::set_and_get_hidden_property( Rsvp_Form::get_instance(), 'returned_form', null );
	}

	/**
	 * Tests a field takes its value and error from a returned submission.
	 *
	 * @since 0.37.0
	 * @covers ::maybe_restore_returned_submission
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_returned_submission_marks_an_invalid_field(): void {
		$this->set_returned_form(
			array( 'dietary' => 'Dietary needs is required.' ),
			array( 'dietary' => 'None' )
		);

		$form_field = new Form_Field(
			array(
				'fieldType'  => 'text',
				'fieldName'  => 'dietary',
				'fieldValue' => 'Default',
				'helpText'   => 'Tell us about allergies.',
				'inputId'    => 'dietary-input',
			)
		);
		$attributes = $form_field->get_input_attributes();
		$html       = $form_field->get_html();

		$this->assertStringContainsString(
			'value="None"',
			$attributes,
			'The submitted value should replace the default.'
		);
		$this->assertStringContainsString( 'aria-invalid="true"', $attributes );
		$this->assertStringContainsString(
			'aria-describedby="dietary-input-help dietary-input-error"',
			$attributes,
			'The error should join the help text in the description.'
		);
		$this->assertStringContainsString(
			'autofocus="autofocus"',
			$attributes,
			'The first invalid field should take the focus.'
		);
		$this->assertMatchesRegularExpression(
			'/<p class="gatherpress-field-error" id="dietary-input-error">'
				. '\s*Dietary needs is required.\s*<\/p>\s*<\/div>$/',
			trim( $html ),
			'The error should close the field.'
		);

		$second = new Form_Field(
			array(
				'fieldType' => 'text',
				'fieldName' => 'dietary',
				'inputId'   => 'dietary-again',
			)
		);

		$this->assertStringNotContainsString(
			'autofocus',
			$second->get_input_attributes(),
			'Only one field should take the focus.'
		);
		$this->assertStringContainsString(
			'aria-describedby="dietary-again-error"',
			$second->get_input_attributes(),
			'Without help text the error is the whole description.'
		);
	}

	/**
	 * Tests a field the submission has no value for keeps its default, and a hidden field its own value.
	 *
	 * @since 0.37.0
	 * @covers ::maybe_restore_returned_submission
	 *
	 * @return void
	 */
	public function test_returned_submission_keeps_unsubmitted_and_hidden_values(): void {
		$this->set_returned_form(
			array( 'source' => 'Source is invalid.' ),
			array(
				'contact' => 'backup@example.com',
				'source'  => 'tampered',
			)
		);

		$valid = new Form_Field(
			array(
				'fieldType' => 'email',
				'fieldName' => 'contact',
			)
		);

		$this->assertStringContainsString( 'value="backup@example.com"', $valid->get_input_attributes() );
		$this->assertStringNotContainsString(
			'aria-invalid',
			$valid->get_input_attributes(),
			'A valid field is not marked.'
		);
		$this->assertStringNotContainsString( 'gatherpress-field-error', $valid->get_html() );

		$unsubmitted = new Form_Field(
			array(
				'fieldType'  => 'text',
				'fieldName'  => 'nickname',
				'fieldValue' => 'Default',
			)
		);

		$this->assertStringContainsString(
			'value="Default"',
			$unsubmitted->get_input_attributes(),
			'A field the submission lacks keeps its default.'
		);

		$hidden = new Form_Field(
			array(
				'fieldType'  => 'hidden',
				'fieldName'  => 'source',
				'fieldValue' => 'newsletter',
			)
		);

		$this->assertStringContainsString(
			'value="newsletter"',
			$hidden->get_html(),
			'A hidden field keeps its own value.'
		);
		$this->assertStringNotContainsString(
			'aria-invalid',
			$hidden->get_html(),
			'A hidden field has nothing to correct.'
		);
	}

	/**
	 * Data provider for test_returned_submission_renders_the_error.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public function data_returned_submission_renders_the_error(): array {
		$options = array(
			array(
				'label' => 'Small',
				'value' => 'small',
			),
			array(
				'label' => 'Large',
				'value' => 'large',
			),
		);

		return array(
			'textarea' => array(
				array( 'fieldType' => 'textarea' ),
				'/<textarea[^>]*>large<\/textarea>/',
			),
			'select'   => array(
				array(
					'fieldType'    => 'select',
					'radioOptions' => $options,
				),
				'/<option value="large" selected=\'selected\'/',
			),
			'checkbox' => array(
				array( 'fieldType' => 'checkbox' ),
				'/<input[^>]*name="answer"[^>]*checked=\'checked\'/',
			),
		);
	}

	/**
	 * Tests each field template closes with a returned error.
	 *
	 * @since 0.37.0
	 * @dataProvider data_returned_submission_renders_the_error
	 * @covers ::maybe_restore_returned_submission
	 * @covers ::get_input_attributes
	 *
	 * @param array<string, mixed> $attributes The field's block attributes.
	 * @param string               $restored   Pattern matching the submitted value restored.
	 *
	 * @return void
	 */
	public function test_returned_submission_renders_the_error( array $attributes, string $restored ): void {
		$this->set_returned_form( array( 'answer' => 'Answer is required.' ), array( 'answer' => 'large' ) );

		$html = ( new Form_Field(
			array_merge(
				$attributes,
				array(
					'fieldName' => 'answer',
					'inputId'   => 'answer-input',
				)
			)
		) )->get_html();

		$this->assertMatchesRegularExpression( $restored, $html, 'The submitted value should be restored.' );
		$this->assertMatchesRegularExpression(
			'/aria-invalid="true"[^>]*aria-describedby="answer-input-error"/',
			$html
		);
		$this->assertMatchesRegularExpression(
			'/<p class="gatherpress-field-error" id="answer-input-error">\s*Answer is required.\s*<\/p>\s*<\/div>$/',
			trim( $html )
		);
	}

	/**
	 * Tests a textarea holds exactly its value, so a returned answer is not padded.
	 *
	 * @since 0.37.0
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_textarea_holds_only_its_value(): void {
		$this->set_returned_form( array(), array( 'notes' => "Line one\nLine two" ) );

		$html = ( new Form_Field(
			array(
				'fieldType' => 'textarea',
				'fieldName' => 'notes',
			)
		) )->get_html();

		$this->assertMatchesRegularExpression( "/<textarea[^>]*>Line one\nLine two<\\/textarea>/", $html );

		$this->clear_returned_form();

		$html = ( new Form_Field( array( 'fieldType' => 'textarea' ) ) )->get_html();

		$this->assertMatchesRegularExpression(
			'/<textarea[^>]*><\\/textarea>/',
			$html,
			'An empty textarea should be empty, so its placeholder shows.'
		);
	}

	/**
	 * Tests a radio group carries a returned error on its fieldset, and focuses its first option.
	 *
	 * @since 0.37.0
	 * @covers ::maybe_restore_returned_submission
	 * @covers ::get_input_attributes
	 *
	 * @return void
	 */
	public function test_returned_submission_marks_a_radio_group(): void {
		$attributes = array(
			'fieldType'    => 'radio',
			'fieldName'    => 'size',
			'inputId'      => 'size-input',
			'radioOptions' => array(
				array(
					'label' => 'Small',
					'value' => 'small',
				),
				array(
					'label' => 'Large',
					'value' => 'large',
				),
			),
		);

		$this->set_returned_form( array( 'size' => 'Size is required.' ), array( 'size' => 'large' ) );

		$form_field = new Form_Field( array_merge( $attributes, array( 'helpText' => 'Pick one.' ) ) );
		$html       = $form_field->get_html();

		$this->assertStringNotContainsString(
			'aria-invalid',
			$form_field->get_input_attributes(),
			'The options leave the error to the fieldset.'
		);
		$this->assertMatchesRegularExpression(
			'/<fieldset class="gatherpress-fieldset"\s+'
				. 'aria-describedby="size-input-help size-input-error"\s+aria-invalid="true"\s*>/',
			$html
		);
		$this->assertSame( 1, substr_count( $html, 'autofocus' ), 'Only the first option should take the focus.' );
		$this->assertMatchesRegularExpression( '/id="size-input-0"[^>]*autofocus/', $html );
		$this->assertMatchesRegularExpression(
			'/value="large"\s+checked=\'checked\'/',
			$html,
			'The submitted option should stay chosen.'
		);
		$this->assertMatchesRegularExpression(
			'/<\/fieldset>\s*<p class="gatherpress-field-error" id="size-input-error">'
				. '\s*Size is required.\s*<\/p>\s*<\/div>$/',
			trim( $html )
		);

		$this->set_returned_form( array( 'other' => 'Required.' ), array() );

		$html = ( new Form_Field( $attributes ) )->get_html();

		$this->assertStringNotContainsString(
			'aria-describedby',
			$html,
			'Without help text or an error nothing describes the group.'
		);
		$this->assertStringNotContainsString( 'aria-invalid', $html );
		$this->assertStringNotContainsString( 'autofocus', $html );
	}

	/**
	 * Shows an option label's tooltip in a radio group, and only its text in a select.
	 *
	 * @since TBD
	 *
	 * @covers ::get_html
	 *
	 * @return void
	 */
	public function test_option_labels_show_no_html(): void {
		$tooltip    = '<span class="gatherpress-tooltip" data-gatherpress-tooltip="No meat">menu</span>';
		$attributes = array(
			'fieldName'    => 'food',
			'label'        => 'Food',
			'radioOptions' => array(
				array(
					'label' => 'Vegan ' . $tooltip . '<script>alert( 1 );</script>',
					'value' => 'vegan',
				),
				array(
					'label' => 'Fish &amp; chips',
					'value' => 'fish',
				),
			),
		);

		$radio  = ( new Form_Field( array_merge( $attributes, array( 'fieldType' => 'radio' ) ) ) )->get_html();
		$select = ( new Form_Field( array_merge( $attributes, array( 'fieldType' => 'select' ) ) ) )->get_html();

		$this->assertStringContainsString( 'Vegan ' . $tooltip, $radio );
		$this->assertStringNotContainsString( '<script', $radio );
		$this->assertStringContainsString( 'Fish &amp; chips', $radio );

		$this->assertMatchesRegularExpression( '/<option value="vegan">\s*Vegan menu\s*<\/option>/', $select );
		$this->assertStringContainsString( 'Fish &amp; chips', $select );
	}
}
