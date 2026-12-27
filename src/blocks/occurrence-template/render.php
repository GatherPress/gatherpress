<?php
/**
 * Render Occurrence Template block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Occurrence_Template;

// The renderer escapes the markup it builds, and the inner blocks escape their own output.
echo ( new Occurrence_Template( $block ) )->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
