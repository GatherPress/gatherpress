<?php
/**
 * The REST API controller for a repeating event's date overrides.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use stdClass;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_REST_Posts_Controller;
use WP_REST_Request;

/**
 * Serves occurrence overrides over REST only to those who can edit their event.
 *
 * Core reads a published override as its event, through its `inherit`
 * status, and checks a password on the override, which has none. So the
 * default controller would give anyone who can read the event an occurrence's own
 * content, including a password-protected event's, and its own meta, such
 * as an online link only attendees see. Only the occurrence's editor reads
 * overrides over REST.
 *
 * Publishing an override takes the right to publish its event's post type,
 * which a companion plugin's event post type may name differently from posts.
 *
 * @since TBD
 */
final class Rest_Controller extends WP_REST_Posts_Controller {

	/**
	 * The event of the override being saved.
	 *
	 * Core checks a sent status without saying which post it is for.
	 *
	 * @since TBD
	 *
	 * @var WP_Post|null
	 */
	private ?WP_Post $series = null;

	/**
	 * Whether the current user can read an override: only when they can edit it.
	 *
	 * `Editor::map_meta_cap()` maps editing an override to editing its event.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The override.
	 *
	 * @return bool Whether the current user can edit the override.
	 */
	public function check_read_permission( $post ): bool {
		return current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Prepare an override for saving, noting its event for the status check.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The prepared override, or an error.
	 */
	protected function prepare_item_for_database( $request ): stdClass|WP_Error {
		$this->series = Editor::series_of( get_post( (int) $request['id'] ) );

		return parent::prepare_item_for_database( $request );
	}

	/**
	 * Check a sent status against what the user may do with the override's event.
	 *
	 * @since TBD
	 *
	 * @param string       $post_status The status.
	 * @param WP_Post_Type $post_type   The override post type.
	 *
	 * @return string|WP_Error The status, or an error.
	 */
	protected function handle_status_param( $post_status, $post_type ): string|WP_Error {
		$series_type = $this->series ? get_post_type_object( $this->series->post_type ) : null;

		return parent::handle_status_param( $post_status, $series_type ?? $post_type );
	}

	/**
	 * Offer publishing to whoever can publish the override's event.
	 *
	 * The block editor shows "Submit for Review" without this link.
	 *
	 * @since TBD
	 *
	 * @param WP_Post         $post    The override.
	 * @param WP_REST_Request $request The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string[] The link relations the user has.
	 */
	protected function get_available_actions( $post, $request ): array {
		$rels   = parent::get_available_actions( $post, $request );
		$series = Editor::series_of( $post );
		$type   = $series ? get_post_type_object( $series->post_type ) : null;

		if ( $type
			&& 'edit' === $request['context']
			&& current_user_can( $type->cap->publish_posts )
		) {
			$rels[] = 'https://api.w.org/action-publish';
		}

		return $rels;
	}
}
