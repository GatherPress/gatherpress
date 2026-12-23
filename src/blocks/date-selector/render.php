<?php
/**
 * Render Date Selector block.
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Date_Selector;

$gatherpress_date_selector = new Date_Selector( $attributes, $block );

// The renderer escapes the markup it builds, and the template's blocks escape their own output.
echo $gatherpress_date_selector->render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
