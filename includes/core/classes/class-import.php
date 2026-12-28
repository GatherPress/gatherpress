<?php
/**
 * Class responsible for importing content using WordPress' native import tool(s).
 *
 * @package GatherPress\Core
 * @since 0.30.0
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Rsvp\Transfer;
use GatherPress\Core\Traits\Singleton;

/**
 * Class Import.
 *
 * The Import class handles the importing of content using WordPress' native import tool.
 * This class will provide effective filtering and support validation of the import-objects
 * based on their post type and meta data.
 *
 * Successfully identified GatherPress data will be saved into custom DB tables.
 *
 * @since 0.30.0
 */
final class Import extends Migrate {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Posts the import created and hasn't added the meta of yet, by post ID.
	 *
	 * @since TBD
	 * @var array<int, true>
	 */
	protected array $created = array();

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.30.0
	 */
	public function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.30.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		if ( class_exists( 'WXR_Importer' ) ) {
			/**
			 * Setup for WordPress Importer (v2).
			 *
			 * @see https://github.com/humanmade/WordPress-Importer
			 */
			$hook_name = 'wxr_importer.pre_process.post';
		} else {
			/**
			 * Setup for default WordPress Importer.
			 *
			 * @see https://github.com/WordPress/wordpress-importer/issues/42
			 */
			$hook_name = 'wp_import_post_data_raw';
		}

		add_filter( $hook_name, array( $this, 'prepare' ) );
		add_action( 'gatherpress_import', array( $this, 'extend' ) );

		// Version 2 of the importer adds no meta to a post that is here already.
		add_action( 'wp_import_insert_post', array( $this, 'note_created' ) );
		add_filter( 'wp_import_post_meta', array( $this, 'keep_meta' ), 10, 2 );
	}

	/**
	 * Extend WordPress' native Import.
	 *
	 * @see https://github.com/WordPress/wordpress-importer/blob/71bdd41a2aa2c6a0967995ee48021037b39a1097/src/class-wp-import.php#L631
	 *
	 * @param  array<string, mixed> $post_data_raw The result of 'wp_import_post_data_raw'.
	 *
	 * @return array<string, mixed>                Returns the unchanged result of 'wp_import_post_data_raw'.
	 */
	public function prepare( array $post_data_raw ): array {
		if ( $this->validate( $post_data_raw ) ) {
			/**
			 * Fires for every GatherPress data to be imported.
			 *
			 * @since 0.30.0
			 *
			 * @param array $post_data_raw Unprocessesd 'gatherpress_event' post being imported.
			 */
			do_action( 'gatherpress_import', $post_data_raw );
		}

		return $post_data_raw;
	}

	/**
	 * Checks if the currently imported post belongs to an event-supporting post type.
	 *
	 * Mirrors the export side, which marks posts through `Validate::event_post_id()`,
	 * so a companion plugin's event post type round-trips its datetimes too.
	 *
	 * @param  array<string, mixed> $post_data_raw The result of 'wp_import_post_data_raw'.
	 *
	 * @return bool                                True, when the currently imported post's type declares
	 *                                             `gatherpress-event-date` support, false otherwise.
	 */
	protected function validate( array $post_data_raw ): bool {
		return (
			isset( $post_data_raw['post_type'] ) &&
			post_type_supports( (string) $post_data_raw['post_type'], Event::SUPPORT )
		);
	}

	/**
	 * Import all custom data.
	 *
	 * @return void
	 */
	public function extend(): void {
		add_filter( 'add_post_metadata', array( $this, 'run' ), 10, 4 );
		add_filter( 'add_comment_metadata', array( $this, 'restore_comment' ), 10, 4 );
		add_action( 'import_end', array( $this, 'finish' ) );
	}

	/**
	 * Leave meta saved after the import alone, such as by a script that goes on to change an imported event.
	 *
	 * Hooked to `import_end`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function finish(): void {
		remove_filter( 'add_post_metadata', array( $this, 'run' ) );
		remove_filter( 'add_comment_metadata', array( $this, 'restore_comment' ) );
	}

	/**
	 * Remember a post the import created, whose meta is all to come from the file.
	 *
	 * Creating one can already save some meta, so its meta can't tell.
	 *
	 * Hooked to `wp_import_insert_post`.
	 *
	 * @since TBD
	 *
	 * @param mixed $post_id The new post's ID, or a `WP_Error` when it couldn't be created.
	 *
	 * @return void
	 */
	public function note_created( mixed $post_id ): void {
		if ( is_int( $post_id ) ) {
			$this->created[ $post_id ] = true;
		}
	}

	/**
	 * Keep the dates and settings of an event, occurrence or venue that is on the site already.
	 *
	 * The importer leaves the title and content of a post it finds here as they
	 * are, but adds all its meta again. That would store each setting twice and
	 * put back the dates the event had in the file.
	 *
	 * Hooked to `wp_import_post_meta`.
	 *
	 * @since TBD
	 *
	 * @param mixed $postmeta The post's meta in the file, each with a `key` and `value`.
	 * @param int   $post_id  The ID of the post on this site.
	 *
	 * @return mixed The meta to add, without what the post has of its own.
	 */
	public function keep_meta( mixed $postmeta, int $post_id ): mixed {
		$post_type  = (string) get_post_type( $post_id );
		$is_created = isset( $this->created[ $post_id ] );

		// Another file of the same import can have the post again, and then it's here already.
		unset( $this->created[ $post_id ] );

		if (
			$is_created
			|| ! is_array( $postmeta )
			|| ! (
				Overrides::POST_TYPE === $post_type
				|| post_type_supports( $post_type, Event::SUPPORT )
				|| post_type_supports( $post_type, Venue::SUPPORT )
			)
		) {
			return $postmeta;
		}

		$registered = get_registered_meta_keys( 'post', $post_type );

		return array_filter(
			$postmeta,
			static fn( mixed $meta ): bool => ! isset( $registered[ $meta['key'] ?? '' ] )
				&& ! str_starts_with( ltrim( (string) ( $meta['key'] ?? '' ), '_' ), 'gatherpress_' )
		);
	}

	/**
	 * Give an imported comment back its occurrence, account and terms, instead of saving those as comment meta.
	 *
	 * If one can't be saved, the comment keeps it as meta instead of losing it.
	 * A token in the file is ignored, since whoever made the file knows it.
	 *
	 * Hooked to `add_comment_metadata`.
	 *
	 * @since TBD
	 *
	 * @param  mixed  $check      Whether to allow adding metadata for the given type.
	 * @param  int    $comment_id ID of the comment the metadata is for.
	 * @param  string $meta_key   Metadata key.
	 * @param  mixed  $meta_value Metadata value.
	 *
	 * @return mixed              False for those and for a token, so they aren't saved as meta. Unchanged for
	 *                            other meta, and for one that couldn't be saved.
	 */
	public function restore_comment( mixed $check, int $comment_id, string $meta_key, mixed $meta_value ): mixed {
		return Transfer::is_secret( $meta_key )
			|| ( Transfer::is_key( $meta_key ) && Transfer::restore( $comment_id, $meta_key, $meta_value ) )
			? false
			: $check;
	}

	/**
	 * Import data with custom scheme.
	 *
	 * This method is called on every imported post_meta
	 * and allows to work with the data to be imported.
	 *
	 * It checks if the current meta_key is one of GatherPress' pseudopostmetas
	 * and if an import-callback for that key exists.
	 * If both is true, the import callback is provided with all available information and called once per meta_key.
	 *
	 * The normal saving into the 'wp_postmeta' DB table is disabled in such a case.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/add_meta_type_metadata/
	 * @see https://www.ibenic.com/hook-wordpress-metadata/
	 *
	 * @param  mixed  $check      Null to save the metadata, or what another callback short-circuited it with.
	 * @param  int    $object_id  ID of the object metadata is for.
	 * @param  string $meta_key   Metadata key.
	 * @param  mixed  $meta_value Metadata value. Must be serializable if non-scalar.
	 *
	 * @return mixed              False for a pseudopostmeta, which short-circuits the saving of 'normal' meta data.
	 *                            Unchanged for any other key, so a write another callback refused stays refused, and
	 *                            one it did itself isn't done again.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function run( mixed $check, int $object_id, string $meta_key, $meta_value ): mixed {
		$pseudopostmetas = $this->get_pseudopostmetas();

		if ( ! isset( $pseudopostmetas[ $meta_key ] ) ) {
			return $check;
		}

		if (
			! isset( $pseudopostmetas[ $meta_key ]['import_callback'] ) ||
			! is_callable( $pseudopostmetas[ $meta_key ]['import_callback'] )
		) {
			return $check;
		}

		/*
		 * Run import callback,
		 * e.g. Save data into a custom DB table.
		 */
		call_user_func(
			$pseudopostmetas[ $meta_key ]['import_callback'],
			$object_id,
			$meta_value
		);

		/*
		 * Disable saving of 'normal' meta data.
		 */
		return false;
	}


	/**
	 * Save dates, times & timezone for the currently imported 'gatherpress_event' post.
	 *
	 * @param  int   $post_id   ID of the object metadata is for.
	 * @param  mixed $data      Metadata value. Must be serializable if non-scalar.
	 *
	 * @return void
	 */
	public function datetimes_callback( int $post_id, $data ): void {
		$event = new Event( $post_id );

		$event->save_datetimes( (array) maybe_unserialize( $data ) );
	}
}
