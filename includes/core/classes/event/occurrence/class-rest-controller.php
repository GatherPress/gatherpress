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

use WP_Post;
use WP_REST_Posts_Controller;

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
 * @since TBD
 */
final class Rest_Controller extends WP_REST_Posts_Controller {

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
}
