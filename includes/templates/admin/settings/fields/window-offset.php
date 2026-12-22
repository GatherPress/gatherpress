<?php
/**
 * Render a template for an offset field in GatherPress settings.
 *
 * An amount and its unit, such as 2 weeks. They are submitted as one array,
 * which the settings store as one value.
 *
 * @package GatherPress\Core
 * @since TBD
 *
 * @param string $name        The name attribute for the field.
 * @param string $label       The label for the amount.
 * @param string $option      The option name/id for the field.
 * @param string $value       The current value, such as `2*168` for 2 weeks, or empty.
 * @param string $description An optional description for the field.
 * @param bool   $disabled    Optional. Whether the value is inherited and can't change here.
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Window_Offset;

if ( ! isset( $name, $label, $option, $value, $description ) ) {
	return;
}

$gatherpress_offset   = Window_Offset::parse( $value )?->in_offered_unit();
$gatherpress_amount   = $gatherpress_offset->amount ?? '';
$gatherpress_unit     = $gatherpress_offset->unit ?? Window_Offset::default_unit();
$gatherpress_disabled = ! empty( $disabled );
$gatherpress_units    = Window_Offset::units();

// A disabled select isn't submitted, so the hidden input before it carries an inherited unit.
?>
<div class="gatherpress-settings-field">
	<label class="gatherpress-settings-field__label" for="<?php echo esc_attr( $option ); ?>"><?php echo esc_html( $label ); ?></label>
	<input id="<?php echo esc_attr( $option ); ?>" type="number" name="<?php echo esc_attr( $name . '[amount]' ); ?>" class="small-text" value="<?php echo esc_attr( (string) $gatherpress_amount ); ?>" min="1" max="<?php echo esc_attr( (string) Window_Offset::MAX_AMOUNT ); ?>"<?php wp_readonly( $gatherpress_disabled ); ?> />
	<input type="hidden" name="<?php echo esc_attr( $name . '[unit]' ); ?>" value="<?php echo esc_attr( (string) $gatherpress_unit ); ?>" />
	<select name="<?php echo esc_attr( $name . '[unit]' ); ?>" aria-label="<?php esc_attr_e( 'Unit', 'gatherpress' ); ?>"<?php disabled( $gatherpress_disabled ); ?>>
		<?php foreach ( $gatherpress_units as $gatherpress_key => $gatherpress_label ) : ?>
			<option value="<?php echo esc_attr( (string) $gatherpress_key ); ?>" <?php selected( $gatherpress_key, $gatherpress_unit ); ?>><?php echo esc_html( $gatherpress_label ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php if ( ! empty( $description ) ) : ?>
		<p class="description"><?php echo wp_kses_post( $description ); ?></p>
	<?php endif; ?>
</div>
