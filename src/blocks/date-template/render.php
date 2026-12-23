<?php
/**
 * Render Date Template block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Date_Template;

// The renderer escapes the markup it builds, and the inner blocks escape their own output.
echo ( new Date_Template( $block ) )->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
