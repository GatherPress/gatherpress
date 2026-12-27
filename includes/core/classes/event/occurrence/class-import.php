<?php
/**
 * Keeps each occurrence's changes with their own occurrence through an import.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;
use WP_Error;

/**
 * Class Import.
 *
 * The WordPress importer takes a post with the title and date of one the site
 * has for that same post, and adds its meta and terms to it. An override often
 * has no title, so two made in the same second would become one, and one
 * occurrence would get another's changes. An override is its event and its
 * occurrence, so those are what it's matched by.
 *
 * @since TBD
 */
final class Import {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The events imported so far, or already on the site: each one's post ID here, by its ID in the file.
	 *
	 * @since TBD
	 * @var array<int, int>
	 */
	protected array $events = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Follow the importer as it matches and creates posts.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Last, to see the event other plugins matched.
		add_filter( 'wp_import_existing_post', array( $this, 'match' ), PHP_INT_MAX, 2 );
		add_action( 'wp_import_insert_post', array( $this, 'remember' ), 10, 4 );
	}

	/**
	 * Match an override in the file to the one its occurrence already has.
	 *
	 * Hooked to `wp_import_existing_post`. When its event isn't in the file, the
	 * importer's match counts only if it's for an occurrence with the same key.
	 *
	 * @since TBD
	 *
	 * @param mixed                $existing The post the importer matched, or 0 for none.
	 * @param array<string, mixed> $post     The post in the file.
	 *
	 * @return mixed The override's post ID, 0 to create it, or the importer's match for any other post.
	 */
	public function match( mixed $existing, array $post ): mixed {
		$post_type = (string) ( $post['post_type'] ?? '' );
		$slug      = (string) ( $post['post_name'] ?? '' );

		if ( Overrides::POST_TYPE !== $post_type ) {
			if ( $existing && get_post_type( (int) $existing ) === $post_type ) {
				$this->remember( (int) $existing, (int) ( $post['post_id'] ?? 0 ), array(), $post );
			}

			return $existing;
		}

		$series_id = $this->events[ (int) ( $post['post_parent'] ?? 0 ) ] ?? 0;

		if ( $series_id ) {
			return Overrides::get_instance()->find( $series_id, $slug )->ID ?? 0;
		}

		return $existing && get_post_field( 'post_name', (int) $existing ) === $slug ? $existing : 0;
	}

	/**
	 * Remember which event here is which in the file.
	 *
	 * Hooked to `wp_import_insert_post`.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by the importer's wp_import_insert_post signature.
	 *
	 * @param int|WP_Error         $post_id     The post created, or why it wasn't.
	 * @param int                  $original_id The post's ID in the file.
	 * @param array<string, mixed> $postdata    The post as it was created.
	 * @param array<string, mixed> $post        The post in the file.
	 *
	 * @return void
	 */
	public function remember( int|WP_Error $post_id, int $original_id, array $postdata, array $post ): void {
		if ( is_int( $post_id ) && post_type_supports( (string) ( $post['post_type'] ?? '' ), Event::SUPPORT ) ) {
			$this->events[ $original_id ] = $post_id;
		}
	}
}
