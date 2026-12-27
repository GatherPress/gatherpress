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
		add_filter( 'wp_import_posts', array( $this, 'events_first' ) );
		add_filter( 'wp_import_post_data_raw', array( $this, 'skip_without_event' ) );
		// Last, to see the event other plugins matched.
		add_filter( 'wp_import_existing_post', array( $this, 'match' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_import_post_data_processed', array( $this, 'attach' ), 10, 2 );
		add_action( 'wp_import_insert_post', array( $this, 'remember' ), 10, 4 );
	}

	/**
	 * Import overrides after everything else, so each one's event is known by then.
	 *
	 * Hooked to `wp_import_posts`. An export lists posts in the order the
	 * database finds them, which can put overrides before their events.
	 *
	 * @since TBD
	 *
	 * @param mixed $posts The posts in the file.
	 *
	 * @return mixed The posts, in the same order but for the overrides.
	 */
	public function events_first( mixed $posts ): mixed {
		if ( ! is_array( $posts ) ) {
			return $posts;
		}

		$is_override = static fn( mixed $post ): bool =>
			is_array( $post ) && Overrides::POST_TYPE === ( $post['post_type'] ?? '' );
		$overrides   = array_filter( $posts, $is_override );

		return array_merge( array_diff_key( $posts, $overrides ), $overrides );
	}

	/**
	 * Leave out an override whose event can't be told, since without one nothing can show it.
	 *
	 * Hooked to `wp_import_post_data_raw`. The importer passes over auto-drafts,
	 * which is the only way to have it leave a post out without an error.
	 *
	 * @since TBD
	 *
	 * @param mixed $post The post in the file.
	 *
	 * @return mixed The post, as an auto-draft if it's to be left out.
	 */
	public function skip_without_event( mixed $post ): mixed {
		if (
			! is_array( $post )
			|| Overrides::POST_TYPE !== ( $post['post_type'] ?? '' )
			|| $this->series_id( $post )
		) {
			return $post;
		}

		printf(
			/* translators: %s: The occurrence's date and time, such as 20270111T190000. */
			esc_html__( 'Skipped the changes to occurrence %s: no event on this site matches them.', 'gatherpress' ),
			esc_html( strtoupper( (string) ( $post['post_name'] ?? '' ) ) )
		);
		echo '<br />';

		return array_merge( $post, array( 'status' => 'auto-draft' ) );
	}

	/**
	 * Match an override in the file to the one its occurrence already has.
	 *
	 * Hooked to `wp_import_existing_post`.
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

		return Overrides::get_instance()->find( $this->series_id( $post ), $slug )->ID ?? 0;
	}

	/**
	 * Create an override as a child of its event, also when the event isn't in the file.
	 *
	 * Hooked to `wp_import_post_data_processed`. The importer knows only the
	 * parents it imported, and gives any other post none.
	 *
	 * @since TBD
	 *
	 * @param mixed                $postdata The post as it will be created.
	 * @param array<string, mixed> $post     The post in the file.
	 *
	 * @return mixed The post, with its event as the parent if it's an override.
	 */
	public function attach( mixed $postdata, array $post ): mixed {
		if ( is_array( $postdata ) && Overrides::POST_TYPE === ( $post['post_type'] ?? '' ) ) {
			$postdata['post_parent'] = $this->series_id( $post );
		}

		return $postdata;
	}

	/**
	 * The event here that an override in the file belongs to.
	 *
	 * When the event isn't in the file, it's the event with that ID here, if
	 * the override was made on this site and the event has the occurrence. An
	 * override the occurrence already has must be the one in the file, made at
	 * the same moment.
	 *
	 * An event in the file needs none of that. The site keeps the overrides of
	 * occurrences an event no longer has, so an import does too.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $post The override in the file.
	 *
	 * @return int The event's post ID, or 0 if it can't be told.
	 */
	protected function series_id( array $post ): int {
		$parent_id = (int) ( $post['post_parent'] ?? 0 );
		$slug      = (string) ( $post['post_name'] ?? '' );
		$series_id = $this->events[ $parent_id ] ?? 0;

		if (
			$series_id
			|| ! post_type_supports( (string) get_post_type( $parent_id ), Event::SUPPORT )
			|| ! $this->is_from_here( $post, $parent_id )
		) {
			return $series_id;
		}

		$override = Overrides::get_instance()->find( $parent_id, $slug );
		$is_its   = $override
			? ( $post['post_date'] ?? '' ) === $override->post_date
			: null !== ( new Event( $parent_id ) )->occurrences()->find( strtoupper( $slug ) );

		return $is_its ? $parent_id : 0;
	}

	/**
	 * Whether an override in the file was made on this site.
	 *
	 * Another site's event can have the same ID, and even an occurrence at the
	 * same time. A post's `guid` keeps the address of the site it was made on,
	 * so it has to be this site's, or its event's, which differs once a site
	 * has moved to another domain. Only the host and port are compared, so
	 * sites in directories of one domain aren't told apart.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $post      The override in the file.
	 * @param int                  $series_id The event post ID here.
	 *
	 * @return bool True if its address is this site's or its event's.
	 */
	protected function is_from_here( array $post, int $series_id ): bool {
		$site = static function ( string $url ): string {
			$parts = wp_parse_url( $url );

			return strtolower( ( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? '' ) );
		};
		$from = $site( (string) ( $post['guid'] ?? '' ) );

		return ':' !== $from
			&& in_array( $from, array( $site( home_url() ), $site( (string) get_post( $series_id )?->guid ) ), true );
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
