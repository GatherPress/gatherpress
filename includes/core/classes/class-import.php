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

use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rsvp\Occurrence_Link;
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
	 * @since 0.30.0
	 * @since TBD    Imports the occurrence each comment on a repeating event is for.
	 *
	 * @return void
	 */
	public function extend(): void {
		add_filter( 'add_post_metadata', array( $this, 'run' ), 10, 4 );
		add_filter( 'add_comment_metadata', array( $this, 'link_comment' ), 10, 4 );
	}

	/**
	 * Link an imported comment to its occurrence, instead of saving that as comment meta.
	 *
	 * The importer adds an event's comments before its repeat rules, so whether the
	 * event has the occurrence can't be checked here. The site keeps the links of
	 * occurrences an event no longer has, so an import does too.
	 *
	 * If the link can't be saved, the comment keeps its occurrence as meta
	 * instead of losing it.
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
	 * @return mixed              False for a comment's occurrence, so it isn't saved as meta. Unchanged for other
	 *                            meta, and for an occurrence that couldn't be linked.
	 */
	public function link_comment( mixed $check, int $comment_id, string $meta_key, mixed $meta_value ): mixed {
		if ( Occurrence_Link::EXPORT_META !== $meta_key ) {
			return $check;
		}

		$post_id = (int) ( get_comment( $comment_id )->comment_post_ID ?? 0 );

		if (
			is_string( $meta_value )
			&& 1 === preg_match( '/^' . Occurrence_Pages::KEY_PATTERN . '$/D', $meta_value )
			&& Validate::event_post_id( $post_id )
		) {
			$link = Occurrence_Link::get_instance();

			return $link->is_ready() && $link->link( $comment_id, $post_id, $meta_value ) ? false : $check;
		}

		return false;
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
	 * @param  null|bool $check      Whether to allow adding metadata for the given type.
	 * @param  int       $object_id  ID of the object metadata is for.
	 * @param  string    $meta_key   Metadata key.
	 * @param  mixed     $meta_value Metadata value. Must be serializable if non-scalar.
	 *
	 * @return null|bool             Returning a non-null value will effectively short-circuit the saving
	 *                               of 'normal' meta data.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 */
	public function run( ?bool $check, int $object_id, string $meta_key, $meta_value ): ?bool {
		$pseudopostmetas = $this->get_pseudopostmetas();

		if ( ! isset( $pseudopostmetas[ $meta_key ] ) ) {
			return null;
		}

		if (
			! isset( $pseudopostmetas[ $meta_key ]['import_callback'] ) ||
			! is_callable( $pseudopostmetas[ $meta_key ]['import_callback'] )
		) {
			return null;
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
