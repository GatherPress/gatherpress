<?php
/**
 * The "FormField" class handles the functionality of the FormField block,
 * ensuring proper behavior and rendering of individual form fields.
 *
 * This class is responsible for processing block attributes and dynamically
 * rendering form fields with appropriate styles and validation attributes.
 *
 * @package GatherPress\Core
 * @since 0.33.0
 */

namespace GatherPress\Core\Blocks;

use GatherPress\Core\Utility;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class responsible for managing the "FormField" block and its functionality,
 * including dynamic rendering and attribute processing.
 *
 * ## Public API
 *
 * This class is a supported entry point for rendering a single form field,
 * and is not limited to the block editor. Nothing about it requires a block
 * context: hand it an attributes array and it returns markup. Companion
 * plugins that build their own forms are expected to use it.
 *
 * ```php
 * $field = new Form_Field(
 *     array(
 *         'fieldType' => 'email',
 *         'fieldName' => 'contact',
 *         'label'     => 'Backup email',
 *         'required'  => true,
 *     )
 * );
 *
 * echo $field->get_html();
 * ```
 *
 * `get_html()` returns the markup and `render()` echoes it. Everything the
 * templates need is derived from the attributes, so a partial array is fine.
 *
 * ## Rendering a field from a stored RSVP form schema
 *
 * A schema field is not an attributes array. It uses the schema's own key
 * names, and its `options` is a flat list of values where this class expects
 * `radioOptions` as label/value pairs. Map it:
 *
 * ```php
 * $attributes = array(
 *     'fieldName'    => $field['name'],
 *     'fieldType'    => $field['type'],
 *     'label'        => $field['label'] ?? '',
 *     'placeholder'  => $field['placeholder'] ?? '',
 *     'required'     => ! empty( $field['required'] ),
 *     'inputId'      => $field['input_id'] ?? '',
 *     'radioOptions' => array_map(
 *         static fn ( string $value ): array => array(
 *             'label' => $value,
 *             'value' => $value,
 *         ),
 *         $field['options'] ?? array()
 *     ),
 * );
 * ```
 *
 * The schema's `validation` and `max_length` are validation rules rather than
 * render input, so they have no attribute here. See
 * [the RSVP docs](../../../../docs/developer/rsvp/README.md) for the schema.
 *
 * ## Accepted attributes
 *
 * Keys are camelCase, matching the block's own attributes, and every one is
 * optional. Anything absent falls back to the default below.
 *
 * | Key | Default | Notes |
 * |---|---|---|
 * | `fieldType` | `text` | One of the supported types, listed under the table |
 * | `fieldName` | `''` | The input's `name`, and the key an RSVP answer is stored under |
 * | `fieldValue` | `''` | Initial value |
 * | `inputId` | generated | Supply one for deterministic markup; otherwise a random id is generated |
 * | `label` | `''` | Visible label |
 * | `placeholder` | `''` | Placeholder text |
 * | `required` | `false` | Adds the `required` attribute. Server-side enforcement is the caller's job |
 * | `requiredText` | `(required)` | Suffix shown beside the label |
 * | `helpText` | `''` | Description, wired up with `aria-describedby` |
 * | `prefillCurrentUser` | `false` | Fills text and email fields from the logged-in user |
 * | `autocomplete` | derived | Explicit value, else derived from the field name and type |
 * | `minValue`, `maxValue` | `null` | Numeric bounds |
 * | `radioOptions` | `array()` | Options for `select` and `radio` |
 * | `textareaRows` | `4` | Rows for `textarea` |
 * | `inlineLayout` | `false` | Lays the label beside the input |
 * | `fieldWidth` | `100` | Percentage width |
 *
 * Supported field types: `text`, `email`, `tel`, `url`, `number`,
 * `textarea`, `checkbox`, `radio`, `select`, `hidden`. Each renders from
 * its own template, falling back to the shared default. Any other value is
 * treated as `text`.
 *
 * Presentation keys follow the same pattern: `labelTextColor`,
 * `fieldTextColor`, `fieldBackgroundColor`, `borderColor`,
 * `optionTextColor`, `requiredTextColor`, `labelFontSize`,
 * `labelLineHeight`, `optionFontSize`, `optionLineHeight`,
 * `inputFontSize`, `inputLineHeight`, `inputPadding`,
 * `inputBorderWidth`, `inputBorderRadius`.
 *
 * ## Compatibility
 *
 * The constructor's attribute array, `get_html()` and `render()` are treated
 * as a stable surface: accepted keys keep their meaning, and new ones are
 * added with defaults that preserve current output. The class stays `final`,
 * so extend it by composing rather than subclassing.
 *
 * @since 0.33.0
 */
final class Form_Field {

	/**
	 * Processed form field attributes with defaults applied.
	 *
	 * @since 0.33.0
	 *
	 * @var array<string, mixed>
	 */
	private array $attributes;

	/**
	 * Constant representing the Block Name.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/form-field';

	/**
	 * The field types the block can render.
	 *
	 * The `enum` for `fieldType` in the block's block.json lists the same types.
	 *
	 * @since 0.37.3
	 * @var string[]
	 */
	const FIELD_TYPES = array(
		'text',
		'email',
		'tel',
		'url',
		'number',
		'textarea',
		'checkbox',
		'radio',
		'select',
		'hidden',
	);

	/**
	 * CSS property format for color.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const CSS_COLOR = 'color:%s';

	/**
	 * CSS property format for font size.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const CSS_FONT_SIZE = 'font-size:%s';

	/**
	 * CSS property format for line height.
	 *
	 * @since 0.33.0
	 * @var string
	 */
	const CSS_LINE_HEIGHT = 'line-height:%s';

	/**
	 * FormField constructor.
	 *
	 * Initializes a FormField object with the provided block attributes.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $attributes The block attributes array.
	 */
	public function __construct( array $attributes ) {
		$this->attributes = $this->process_attributes( $attributes );

		$this->maybe_prefill_field_value();
		$this->maybe_restore_returned_submission();
	}

	/**
	 * Process raw block attributes into a standardized format.
	 *
	 * Transforms the raw block attributes from the block editor into a
	 * consistent internal format with proper defaults, type casting,
	 * and naming conventions. Generates a unique input ID and applies
	 * fallback values for all attributes.
	 *
	 * @since 0.33.0
	 *
	 * @param array<string, mixed> $raw_attributes Raw attributes from the block editor.
	 *
	 * @return array<string, mixed> Processed attributes with defaults and proper formatting.
	 */
	private function process_attributes( array $raw_attributes ): array {
		return array(
			'field_type'             => $this->get_supported_field_type( $raw_attributes ),
			'field_name'             => $raw_attributes['fieldName'] ?? '',
			'field_value'            => $raw_attributes['fieldValue'] ?? '',
			'label'                  => $raw_attributes['label'] ?? '',
			'placeholder'            => $raw_attributes['placeholder'] ?? '',
			'required'               => (bool) ( $raw_attributes['required'] ?? false ),
			'prefill_current_user'   => (bool) ( $raw_attributes['prefillCurrentUser'] ?? false ),
			'required_text'          => $raw_attributes['requiredText'] ?? __( '(required)', 'gatherpress' ),
			'help_text'              => $raw_attributes['helpText'] ?? '',
			'min_value'              => $raw_attributes['minValue'] ?? null,
			'max_value'              => $raw_attributes['maxValue'] ?? null,
			'radio_options'          => $raw_attributes['radioOptions'] ?? array(),
			'inline_layout'          => (bool) ( $raw_attributes['inlineLayout'] ?? false ),
			'field_width'            => $raw_attributes['fieldWidth'] ?? 100,
			'label_text_color'       => $raw_attributes['labelTextColor'] ?? null,
			'field_text_color'       => $raw_attributes['fieldTextColor'] ?? null,
			'field_background_color' => $raw_attributes['fieldBackgroundColor'] ?? null,
			'border_color'           => $raw_attributes['borderColor'] ?? null,
			'option_text_color'      => $raw_attributes['optionTextColor'] ?? null,
			'required_text_color'    => $raw_attributes['requiredTextColor'] ?? null,
			'label_font_size'        => $raw_attributes['labelFontSize'] ?? null,
			'label_line_height'      => $raw_attributes['labelLineHeight'] ?? 1.5,
			'option_font_size'       => $raw_attributes['optionFontSize'] ?? null,
			'option_line_height'     => $raw_attributes['optionLineHeight'] ?? 1.5,
			'input_font_size'        => $raw_attributes['inputFontSize'] ?? null,
			'input_line_height'      => $raw_attributes['inputLineHeight'] ?? 1.5,
			'input_padding'          => $raw_attributes['inputPadding'] ?? 16,
			'input_border_width'     => $raw_attributes['inputBorderWidth'] ?? 1,
			'input_border_radius'    => $raw_attributes['inputBorderRadius'] ?? 0,
			'autocomplete'           => $this->resolve_autocomplete( $raw_attributes ),
			'textarea_rows'          => $raw_attributes['textareaRows'] ?? 4,
			'input_id'               => $this->get_input_id( $raw_attributes ),
			'error_message'          => '',
			'autofocus'              => false,
		);
	}

	/**
	 * Get the field type from the raw attributes, if it is a supported one.
	 *
	 * Block attributes come from post content, so the value can be anything.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $raw_attributes Raw block attributes.
	 *
	 * @return string One of `FIELD_TYPES`, or `text` for any other value.
	 */
	private function get_supported_field_type( array $raw_attributes ): string {
		$field_type = $raw_attributes['fieldType'] ?? 'text';

		return in_array( $field_type, self::FIELD_TYPES, true ) ? $field_type : 'text';
	}

	/**
	 * Resolve the autocomplete token for the field.
	 *
	 * WCAG 1.3.5 (Identify Input Purpose) requires the specific token —
	 * `email`, `url`, `tel` — rather than the generic `on`. An empty (or
	 * absent) value means "infer from the field type": block.json defaults
	 * the attribute to an empty string, and because the serializer never
	 * persists an attribute equal to its default, content saved under the
	 * earlier `on` default also arrives empty and gains inference
	 * retroactively. Any stored token — including `on`, which the editor
	 * control offers — is an author choice and wins. Types without an
	 * unambiguous token fall back to `on`.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $raw_attributes Raw block attributes.
	 *
	 * @return string The autocomplete token for the rendered input.
	 */
	private function resolve_autocomplete( array $raw_attributes ): string {
		$autocomplete = (string) ( $raw_attributes['autocomplete'] ?? '' );

		if ( '' !== $autocomplete ) {
			return $autocomplete;
		}

		// `match` rather than a switch: this only produces a value, and the
		// subject is a string on both sides so the `===` comparison is
		// equivalent. The `default` arm covers the types without a token.
		return match ( $this->get_supported_field_type( $raw_attributes ) ) {
			'email' => 'email',
			'url'   => 'url',
			'tel'   => 'tel',
			default => 'on',
		};
	}

	/**
	 * Generate a unique input ID for the form field.
	 *
	 * Creates a unique identifier for the input element using
	 * a random number to ensure uniqueness across multiple
	 * form fields on the same page.
	 *
	 * A caller that needs the markup to be deterministic, to cache a
	 * fragment or to wire up its own `<label for>`, supplies `inputId`
	 * instead. It is used as given, and the templates escape it.
	 *
	 * @since 0.33.0
	 * @since 0.36.0 Accepts a caller-supplied `inputId`.
	 *
	 * @param array<string, mixed> $raw_attributes The attributes passed to the constructor.
	 *
	 * @return string The supplied input ID, or a generated one (e.g. 'gatherpress_123456789').
	 */
	private function get_input_id( array $raw_attributes ): string {
		$input_id = trim( (string) ( $raw_attributes['inputId'] ?? '' ) );

		return '' !== $input_id ? $input_id : sprintf( 'gatherpress_%s', wp_rand() );
	}

	/**
	 * Prefill the field value from the logged-in user.
	 *
	 * Applies only when the block's prefill toggle is on and a user is
	 * logged in: text fields receive the user's display name, email
	 * fields the account email address — trumping any authored default
	 * value. Logged-out visitors fall back to the authored default (or
	 * an empty field). Prefilling the email with the account address
	 * also makes the account-linked RSVP path the default —
	 * `Rsvp\Form::prepare_comment_data()` associates a submission with
	 * the current user only when the submitted email matches their
	 * account email.
	 *
	 * @since 0.35.0
	 *
	 * @return void
	 */
	private function maybe_prefill_field_value(): void {
		if (
			empty( $this->attributes['prefill_current_user'] )
			|| ! is_user_logged_in()
		) {
			return;
		}

		$user = wp_get_current_user();

		if ( 'email' === $this->attributes['field_type'] ) {
			$this->attributes['field_value'] = $user->user_email;
		} elseif ( 'text' === $this->attributes['field_type'] ) {
			$this->attributes['field_value'] = $user->display_name;
		}
	}

	/**
	 * Puts back what a rejected submission left for this field.
	 *
	 * When an RSVP Form comes back after its submission was rejected without
	 * JavaScript, the field shows what was typed in place of its default,
	 * and its error, if any. A hidden field keeps its own value.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	private function maybe_restore_returned_submission(): void {
		if ( 'hidden' === $this->get_field_type() ) {
			return;
		}

		$returned = Rsvp_Form::get_instance()->get_returned_field( (string) $this->attributes['field_name'] );

		if ( null !== $returned['value'] ) {
			$this->attributes['field_value'] = $returned['value'];
		}

		$this->attributes['error_message'] = $returned['error'];
		$this->attributes['autofocus']     = $returned['autofocus'];
	}

	/**
	 * Add a CSS style to the styles array if the attribute exists.
	 *
	 * Checks if the specified attribute key exists and has a value,
	 * then formats it using the provided format string and adds it
	 * to the styles array. Handles both numeric and string values.
	 *
	 * @since 0.33.0
	 *
	 * @param string[] $styles   Reference to the styles array to modify.
	 * @param string   $attr_key The attribute key to check in the attributes array.
	 * @param string   $format   The sprintf format string for the CSS property (e.g., 'color:%s').
	 *
	 * @return void
	 */
	private function add_style( array &$styles, string $attr_key, string $format ): void {
		if ( ! empty( $this->attributes[ $attr_key ] ) ) {
			$styles[] = sprintf( $format, esc_attr( $this->attributes[ $attr_key ] ) );
		}
	}

	/**
	 * Compile an array of CSS styles into a formatted style attribute string.
	 *
	 * Takes an array of CSS style declarations and formats them into
	 * a properly escaped HTML style attribute string.
	 *
	 * @since 0.33.0
	 *
	 * @param string[] $styles Array of CSS style declarations (e.g., ['color:red', 'font-size:16px']).
	 *
	 * @return string Formatted style attribute string or empty string if no styles.
	 */
	private function compile_styles( array $styles ): string {
		return ! empty( $styles ) ? sprintf( ' style="%s"', esc_attr( implode( ';', $styles ) ) ) : '';
	}

	/**
	 * Get the field type for the current form field.
	 *
	 * Returns the field type from the processed attributes with
	 * a fallback to 'text' if not specified.
	 *
	 * @since 0.33.0
	 *
	 * @return string The field type (e.g., 'text', 'email', 'checkbox', 'radio').
	 */
	public function get_field_type(): string {
		return $this->attributes['field_type'] ?? 'text';
	}

	/**
	 * Get the CSS styles for input elements.
	 *
	 * Builds CSS styles for form input elements based on field type.
	 * Text-based fields (text, email, tel, url, number, textarea) receive
	 * full styling including fonts, padding, and colors. All input
	 * types receive border styling.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted CSS style attribute string or empty string if no styles.
	 */
	public function get_input_styles(): string {
		$field_type = $this->get_field_type();
		$styles     = array();

		$non_text_based_fields = array( 'checkbox', 'radio', 'hidden' );

		// Text-based input styles.
		if ( ! in_array( $field_type, $non_text_based_fields, true ) ) {
			$this->add_style( $styles, 'input_font_size', self::CSS_FONT_SIZE );
			$this->add_style( $styles, 'input_line_height', self::CSS_LINE_HEIGHT );
			$this->add_style( $styles, 'input_padding', 'padding:%dpx' );
			$this->add_style( $styles, 'input_border_radius', 'border-radius:%dpx' );
			$this->add_style( $styles, 'field_text_color', self::CSS_COLOR );
			$this->add_style( $styles, 'field_background_color', 'background-color:%s' );

			// Match editor JS fallback: use transparent when no background color is set
			// to prevent browser default white input background.
			if ( empty( $this->attributes['field_background_color'] ) ) {
				$styles[] = 'background-color:transparent';
			}

			// Match editor JS fallback: inherit text color when none is set.
			if ( empty( $this->attributes['field_text_color'] ) ) {
				$styles[] = 'color:inherit';
			}

			$this->add_style( $styles, 'field_width', 'width:%s%%' );
			$this->add_style( $styles, 'input_border_width', 'border-width:%dpx' );
			$this->add_style( $styles, 'border_color', 'border-color:%s' );
		}

		return $this->compile_styles( $styles );
	}

	/**
	 * Get the CSS styles for field labels.
	 *
	 * Builds CSS styles for field labels including font size,
	 * line height, and text color. Applied to all field types
	 * that display labels.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted CSS style attribute string or empty string if no styles.
	 */
	public function get_label_styles(): string {
		$styles = array();

		$this->add_style( $styles, 'label_text_color', self::CSS_COLOR );

		return $this->compile_styles( $styles );
	}

	/**
	 * Get the CSS styles for label wrapper elements.
	 *
	 * Builds CSS styles for label wrapper containers including font size
	 * and line height. Applied to wrapper elements that contain both
	 * the label and required text.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted CSS style attribute string or empty string if no styles.
	 */
	public function get_label_wrapper_styles(): string {
		$styles = array();

		$this->add_style( $styles, 'label_font_size', self::CSS_FONT_SIZE );
		$this->add_style( $styles, 'label_line_height', self::CSS_LINE_HEIGHT );

		return $this->compile_styles( $styles );
	}

	/**
	 * Get the CSS styles for required field indicator text.
	 *
	 * Builds CSS styles for the required field indicator text,
	 * typically displayed next to the field label.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted CSS style attribute string or empty string if no styles.
	 */
	public function get_required_styles(): string {
		$styles = array();

		$this->add_style( $styles, 'required_text_color', self::CSS_COLOR );

		return $this->compile_styles( $styles );
	}

	/**
	 * Get the CSS styles for radio button option labels.
	 *
	 * Builds CSS styles for radio button option labels including
	 * font size, line height, and text color. Only used for radio field types.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted CSS style attribute string or empty string if no styles.
	 */
	public function get_option_styles(): string {
		$styles = array();

		$this->add_style( $styles, 'option_font_size', self::CSS_FONT_SIZE );
		$this->add_style( $styles, 'option_line_height', self::CSS_LINE_HEIGHT );
		$this->add_style( $styles, 'option_text_color', self::CSS_COLOR );

		return $this->compile_styles( $styles );
	}

	/**
	 * Get the CSS classes for the block wrapper element.
	 *
	 * Builds an array of CSS classes including the field type class and
	 * conditional layout classes. Inline layout is only applied to
	 * text-based field types.
	 *
	 * @since 0.33.0
	 *
	 * @return string[] Array of CSS class names for the wrapper element.
	 */
	public function get_wrapper_classes(): array {
		$field_type = $this->get_field_type();
		$classes    = array( sprintf( 'gatherpress-form-field--%s', esc_attr( $field_type ) ) );

		// Add inline layout class for text-based fields.
		if (
			! empty( $this->attributes['inline_layout'] ) &&
			! in_array( $field_type, array( 'checkbox', 'radio', 'hidden', 'textarea' ), true )
		) {
			$classes[] = 'gatherpress-inline-layout';
		}

		return $classes;
	}

	/**
	 * Get the wrapper attributes for the block container.
	 *
	 * Generates the HTML attributes for the main block wrapper element
	 * using WordPress's get_block_wrapper_attributes() function with
	 * field-specific CSS classes.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted HTML attributes string for the wrapper element.
	 */
	public function get_wrapper_attributes(): string {
		$classes = $this->get_wrapper_classes();

		// Build wrapper arguments.
		$wrapper_args = array( 'class' => implode( ' ', $classes ) );

		return get_block_wrapper_attributes( $wrapper_args );
	}

	/**
	 * Get the input attributes as a formatted string.
	 *
	 * Builds the appropriate HTML attributes for the input element based on
	 * the field type. Includes common attributes like id, name, type, and
	 * field-specific attributes like min/max values, placeholder, etc.
	 *
	 * @since 0.33.0
	 *
	 * @return string Formatted HTML attributes string (e.g., ' id="field_123" type="text" name="email"').
	 */
	public function get_input_attributes(): string {
		$field_type = $this->get_field_type();
		$attributes = array();

		switch ( $field_type ) {
			case 'checkbox':
				$attributes = array(
					'id'           => $this->attributes['input_id'],
					'type'         => 'checkbox',
					'name'         => $this->attributes['field_name'],
					'value'        => '1',
					'autocomplete' => $this->attributes['autocomplete'],
				);
				break;

			case 'radio':
				$attributes = array(
					'type'         => 'radio',
					'name'         => $this->attributes['field_name'],
					'autocomplete' => $this->attributes['autocomplete'],
				);

				break;

			case 'select':
				$attributes = array(
					'id'           => $this->attributes['input_id'],
					'name'         => $this->attributes['field_name'],
					'autocomplete' => $this->attributes['autocomplete'],
				);

				break;

			case 'textarea':
				$attributes = array(
					'id'           => $this->attributes['input_id'],
					'name'         => $this->attributes['field_name'],
					'placeholder'  => $this->attributes['placeholder'],
					'rows'         => $this->attributes['textarea_rows'],
					'autocomplete' => $this->attributes['autocomplete'],
				);

				if (
					isset( $this->attributes['min_value'] ) &&
					$this->attributes['min_value'] >= 0
				) {
					$attributes['minlength'] = $this->attributes['min_value'];
				}

				if (
					isset( $this->attributes['max_value'] ) &&
					$this->attributes['max_value'] >= 0
				) {
					$attributes['maxlength'] = $this->attributes['max_value'];
				}
				break;

			case 'hidden':
				$attributes = array(
					'type'  => 'hidden',
					'name'  => $this->attributes['field_name'],
					'value' => $this->attributes['field_value'],
				);
				break;

			default:
				$attributes = array(
					'id'           => $this->attributes['input_id'],
					'type'         => $field_type,
					'name'         => $this->attributes['field_name'],
					'placeholder'  => $this->attributes['placeholder'],
					'value'        => $this->attributes['field_value'],
					'autocomplete' => $this->attributes['autocomplete'],
				);

				if ( isset( $this->attributes['min_value'] ) ) {
					$min_attr                = ( 'number' === $field_type ) ? 'min' : 'minlength';
					$attributes[ $min_attr ] = $this->attributes['min_value'];
				}

				if ( isset( $this->attributes['max_value'] ) ) {
					$max_attr                = ( 'number' === $field_type ) ? 'max' : 'maxlength';
					$attributes[ $max_attr ] = $this->attributes['max_value'];
				}
		}

		// Add required attribute for all non-hidden fields.
		if ( 'hidden' !== $field_type && ! empty( $this->attributes['required'] ) ) {
			$attributes['required'] = 'required';
		}

		// Point the input at its rendered help text. Radio groups get the
		// association on their <fieldset> in the template instead, so the
		// help is announced once with the group rather than on every radio.
		if (
			! in_array( $field_type, array( 'hidden', 'radio' ), true ) &&
			'' !== (string) $this->attributes['help_text']
		) {
			$attributes['aria-describedby'] = $this->attributes['input_id'] . '-help';
		}

		// A returned error marks the field the way form-errors.js does. A
		// radio group carries it on its fieldset instead, in the template.
		if ( 'radio' !== $field_type && '' !== $this->attributes['error_message'] ) {
			$attributes['aria-invalid']     = 'true';
			$attributes['aria-describedby'] = trim(
				( $attributes['aria-describedby'] ?? '' ) . ' ' . $this->attributes['input_id'] . '-error'
			);
		}

		if ( 'radio' !== $field_type && $this->attributes['autofocus'] ) {
			$attributes['autofocus'] = 'autofocus';
		}

		// Convert array to string.
		$attrs_string = '';

		foreach ( $attributes as $attr => $value ) {
			$attrs_string .= sprintf( ' %s="%s"', esc_attr( $attr ), esc_attr( $value ) );
		}

		return $attrs_string;
	}

	/**
	 * Get the template path for the current field type.
	 *
	 * The file name is always one of those written here, never built from the
	 * field type. Types without their own template use default.php.
	 *
	 * @since 0.33.0
	 *
	 * @return string The full path to the template file.
	 */
	public function get_template_path(): string {
		$template = match ( $this->get_field_type() ) {
			'checkbox' => 'checkbox.php',
			'hidden'   => 'hidden.php',
			'radio'    => 'radio.php',
			'select'   => 'select.php',
			'textarea' => 'textarea.php',
			default    => 'default.php',
		};

		return GATHERPRESS_CORE_PATH . '/includes/templates/blocks/form-field/' . $template;
	}

	/**
	 * Get the variables the field's template renders with.
	 *
	 * @since 0.36.0
	 *
	 * @return array<string, mixed> The template variables.
	 */
	private function get_template_variables(): array {
		return array(
			'attributes'           => $this->attributes,
			'wrapper_attributes'   => $this->get_wrapper_attributes(),
			'input_styles'         => $this->get_input_styles(),
			'label_styles'         => $this->get_label_styles(),
			'label_wrapper_styles' => $this->get_label_wrapper_styles(),
			'required_styles'      => $this->get_required_styles(),
			'option_styles'        => $this->get_option_styles(),
			'input_attributes'     => $this->get_input_attributes(),
		);
	}

	/**
	 * Get the form field's rendered HTML.
	 *
	 * The string-returning half of the pair. Use this when composing,
	 * filtering or caching the markup; `render()` echoes the same output for
	 * the block render callback.
	 *
	 * @since 0.36.0
	 *
	 * @return string The rendered field markup.
	 */
	public function get_html(): string {
		return Utility::render_template(
			$this->get_template_path(),
			$this->get_template_variables()
		);
	}

	/**
	 * Renders the form field based on its type and attributes.
	 *
	 * Echoes what `get_html()` returns.
	 *
	 * @since 0.33.0
	 *
	 * @return void
	 */
	public function render(): void {
		Utility::render_template(
			$this->get_template_path(),
			$this->get_template_variables(),
			true
		);
	}
}
