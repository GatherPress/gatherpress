<?php
/**
 * Render Occurrence Selector Control block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Occurrence_Selector_Control;

// The renderer escapes the markup it builds, and the inner blocks escape their own output.
echo Occurrence_Selector_Control::render( $attributes, $content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
