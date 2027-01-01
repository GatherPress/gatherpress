<?php
/**
 * Lets a companion plugin remove its content with GatherPress's uninstall tasks.
 *
 * A companion loads this file from its own `uninstall.php`, so it works
 * whether GatherPress is active or not:
 *
 * ```php
 * defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
 *
 * $gatherpress = WP_PLUGIN_DIR . '/gatherpress/includes/core/companion-uninstall.php';
 *
 * if ( file_exists( $gatherpress ) ) {
 *     require_once $gatherpress;
 *
 *     gatherpress_uninstall_companion( array( 'post_types' => array( 'production' ) ) );
 * }
 * ```
 *
 * @package GatherPress\Core
 * @since TBD
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

// gatherpress.php defines this when GatherPress is active; nothing has when it isn't.
defined( 'GATHERPRESS_CORE_PATH' ) || define( 'GATHERPRESS_CORE_PATH', dirname( __DIR__, 2 ) );

// @codeCoverageIgnoreStart -- Runs only when GatherPress is inactive, and the unit tests always load it.
if ( ! class_exists( 'GatherPress\Core\Autoloader', false ) ) {
	require_once __DIR__ . '/register-class-aliases.php';
	require_once __DIR__ . '/classes/class-autoloader.php';

	GatherPress\Core\Autoloader::register();
}
// @codeCoverageIgnoreEnd

if ( ! function_exists( 'gatherpress_uninstall_companion' ) ) {
	/**
	 * Removes a companion plugin's posts and their shadow terms.
	 *
	 * Removes each post type's posts, with their meta, revisions and comments,
	 * and its `_<post_type>` terms, on every site of a network. Call it from the
	 * companion's `uninstall.php` only when the site chose to remove the
	 * companion's content, as nothing can bring it back. The post types of
	 * WordPress and of GatherPress are refused, and then nothing is removed.
	 *
	 * @since TBD
	 *
	 * @param array{post_types?: string[]} $args {
	 *     What to remove.
	 *
	 *     @type string[] $post_types The companion's post types.
	 * }
	 *
	 * @return bool True when anything was removed.
	 */
	function gatherpress_uninstall_companion( array $args ): bool {
		return GatherPress\Core\Uninstall\Companion::remove( (array) ( $args['post_types'] ?? array() ) );
	}
}
