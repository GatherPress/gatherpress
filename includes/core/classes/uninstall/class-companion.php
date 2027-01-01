<?php
/**
 * Uninstall task that removes a companion plugin's post type.
 *
 * @package GatherPress\Core\Uninstall
 * @since TBD
 */

namespace GatherPress\Core\Uninstall;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Companion.
 *
 * Removes the posts of a post type a companion plugin registered, with their
 * meta, revisions and comments, and the `_<post_type>` terms that shadow
 * them, on every site of a network. A companion calls it from its own
 * `uninstall.php` through `gatherpress_uninstall_companion()`, when the
 * companion is deleted. Its post type isn't registered then, so GatherPress's
 * `delete_post_<post_type>` hook never removes those terms.
 *
 * The companion decides whether its content goes, as it owns the opt-in for
 * it. This task runs whenever it is asked to, but refuses the post types of
 * WordPress and of GatherPress, whose content no companion may remove.
 *
 * @since TBD
 */
final class Companion extends Post_Type {

	/**
	 * The post type this task removes.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private string $post_type;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The companion's post type.
	 */
	public function __construct( string $post_type ) {
		$this->post_type = $post_type;
	}

	/**
	 * Remove the posts and shadow terms of each post type a companion names.
	 *
	 * Every post type is checked first, so one that is refused leaves all of
	 * them in place rather than some.
	 *
	 * @since TBD
	 *
	 * @param string[] $post_types The companion's post types.
	 *
	 * @return bool True when anything was removed, false when nothing was named or a post type was refused.
	 */
	public static function remove( array $post_types ): bool {
		$post_types = array_values( array_unique( $post_types ) );

		if ( array() === $post_types || array() !== array_filter( $post_types, array( self::class, 'is_refused' ) ) ) {
			return false;
		}

		$flush = false;

		foreach ( $post_types as $post_type ) {
			$flush = ( new self( $post_type ) )->run() || $flush;
		}

		// The rows went with SQL, past a persistent object cache, as with GatherPress's own uninstall.
		if ( $flush ) {
			wp_cache_flush();
		}

		return $flush;
	}

	/**
	 * Whether a companion may not remove this post type.
	 *
	 * Refuses a name that isn't a post type name, the post types WordPress
	 * registers, and every post type GatherPress registers or may register.
	 *
	 * @since TBD
	 *
	 * @param mixed $post_type The post type a companion named.
	 *
	 * @return bool True when the post type is refused.
	 */
	public static function is_refused( mixed $post_type ): bool {
		return ! is_string( $post_type )
			|| '' === $post_type
			|| sanitize_key( $post_type ) !== $post_type
			|| 20 < strlen( $post_type )
			|| str_starts_with( $post_type, 'gatherpress' )
			|| ( get_post_type_object( $post_type )->_builtin ?? false );
	}

	/**
	 * The companion decides whether this runs, so it always applies.
	 *
	 * @since TBD
	 *
	 * @return bool Always true.
	 */
	public function applies(): bool {
		return true;
	}

	/**
	 * The post type this task removes.
	 *
	 * @since TBD
	 *
	 * @return string The post type name.
	 */
	protected function post_type(): string {
		return $this->post_type;
	}

	/**
	 * Remove the current site's posts of the post type and their shadow terms.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function uninstall_site(): void {
		$this->remove_posts();

		// The name `Shadow_Source::get_taxonomy()` gives, without loading its hooks during an uninstall.
		Taxonomy_Cleanup::remove( '_' . $this->post_type );
	}
}
