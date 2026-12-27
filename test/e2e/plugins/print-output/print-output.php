<?php
/**
 * Plugin Name: GatherPress E2E Print Output
 * Description: Prints text while WordPress chooses a page's template, as some themes and plugins do. For tests only.
 *
 * `.wp-env.test.json` maps it into the test site, where it stays inactive until
 * a spec activates it.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Print_Output;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Print text twice, and flush the first.
 *
 * @since TBD
 *
 * @param string $template The template's path.
 *
 * @return string The same path.
 */
function print_output( string $template ): string {
	echo '<!-- flushed by another plugin -->';

	if ( 0 < ob_get_level() ) {
		ob_flush();
	}

	echo '<!-- printed by another plugin -->';

	return $template;
}
// After every other callback, so nothing that runs later can clear the text.
add_filter( 'template_include', __NAMESPACE__ . '\print_output', PHP_INT_MAX );
