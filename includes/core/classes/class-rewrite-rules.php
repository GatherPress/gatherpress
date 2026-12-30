<?php
/**
 * Rebuilds the saved rewrite rules when GatherPress's own rules change.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;

/**
 * Class Rewrite_Rules.
 *
 * GatherPress adds rewrite rules on every request, for the calendar endpoints
 * and the occurrence pages. When those rules change, as after an update or a
 * new event post type, WordPress's saved rules need rebuilding. This class
 * collects the rules, hashes them once per request, and deletes the saved
 * rules only when the hash differs from the one stored last time.
 *
 * Comparing the hash rather than the saved rules themselves means another
 * plugin can rewrite GatherPress's rules before they are saved, such as a
 * language prefix, without the saved rules being deleted on every request.
 *
 * @since TBD
 */
final class Rewrite_Rules {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Option holding the hash of the rules the saved rewrite rules were last built with.
	 *
	 * @since TBD
	 * @var string
	 */
	const HASH_OPTION = 'gatherpress_rewrite_rules_hash';

	/**
	 * The rules added on this request, as regex => query.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	protected array $rules = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// After init, when every rule is added, and before WordPress parses the request with the saved rules.
		add_action( 'wp_loaded', array( $this, 'maybe_flush' ) );
	}

	/**
	 * Record one of GatherPress's rewrite rules, to be checked once all are added.
	 *
	 * @since TBD
	 *
	 * @param string $regex The rule's regular expression.
	 * @param string $query The query it rewrites to.
	 *
	 * @return void
	 */
	public function track( string $regex, string $query ): void {
		$this->rules[ $regex ] = $query;
	}

	/**
	 * Delete the saved rewrite rules, so WordPress rebuilds them, if GatherPress's rules changed.
	 *
	 * Skipped with plain permalinks: WordPress saves no rules then, and fills in a post type's
	 * `rewrite` only in admin, so a post type registered with `'rewrite' => true` has rules in
	 * admin and none on the front end, and the hash would change on every switch between them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function maybe_flush(): void {
		global $wp_rewrite;

		$hash = md5( (string) wp_json_encode( $this->rules ) );

		// Plain permalinks save no rules, and a post type's rules can differ between admin and the front end.
		if ( ! $wp_rewrite->using_permalinks() || get_option( self::HASH_OPTION ) === $hash ) {
			return;
		}

		// Keep the old hash if the saved rules can't be deleted, so the next request tries again.
		if ( false === get_option( 'rewrite_rules' ) || delete_option( 'rewrite_rules' ) ) {
			update_option( self::HASH_OPTION, $hash, true );
		}
	}
}
