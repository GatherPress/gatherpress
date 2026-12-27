<?php
/**
 * Keeps core's comment features from exposing or changing RSVPs.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.37.3
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Comment;
use WP_Error;
use WP_REST_Comments_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Comment_Access.
 *
 * Decides what core's comment features can read or change on an RSVP: the
 * responder's identity, the comment REST route, the right to edit an RSVP,
 * its text, and comment notification emails.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.37.3
 */
final class Comment_Access {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Class constructor.
	 *
	 * @since 0.37.3
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'get_comment', array( $this, 'prepare_rsvp_comment' ) );
		add_filter( 'rest_prepare_comment', array( $this, 'mask_anonymous_rsvp_rest_author' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_rsvp_from_comment_route' ), 10, 3 );
		add_filter( 'map_meta_cap', array( $this, 'require_rsvp_capability_to_edit' ), 10, 4 );
		add_filter( 'comment_notification_recipients', array( $this, 'remove_rsvp_notification_emails' ), 10, 2 );
		add_filter( 'comment_text', array( $this, 'maybe_hide_rsvp_comment_content' ), 10, 2 );
	}

	/**
	 * Get a comment as it is stored, without what `prepare_rsvp_comment()` changes for the viewer.
	 *
	 * For code that acts on an RSVP, such as saving it, finding whose it is or
	 * emailing that person. Most of that runs for the responder or from
	 * WP-Cron, who read an anonymous RSVP without its name and address. Never
	 * show anyone what this returns: read `get_comment()` for that.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The comment ID.
	 *
	 * @return WP_Comment|null The stored comment, or null when there is none.
	 */
	public static function get_stored_comment( int $comment_id ): ?WP_Comment {
		// Unlike get_comment(), this doesn't run the `get_comment` filter.
		$comment = WP_Comment::get_instance( $comment_id );

		return $comment instanceof WP_Comment ? $comment : null;
	}

	/**
	 * Whether an RSVP hides who sent it from others.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $comment The RSVP comment.
	 *
	 * @return bool True for an anonymous RSVP.
	 */
	private static function is_anonymous( WP_Comment $comment ): bool {
		return (bool) get_comment_meta( (int) $comment->comment_ID, Rsvp::ANONYMOUS_META_KEY, true );
	}

	/**
	 * Whether an RSVP is the viewer's own, and they asked to hide their name from others.
	 *
	 * Only a logged-in viewer has an RSVP of their own here: one made by email has no account to compare with.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $comment The RSVP comment.
	 *
	 * @return bool True for the viewer's own anonymous RSVP.
	 */
	public static function is_own_anonymous( WP_Comment $comment ): bool {
		$user_id = get_current_user_id();

		return 0 !== $user_id && (int) $comment->user_id === $user_id && self::is_anonymous( $comment );
	}

	/**
	 * Whether the viewer must not see who sent an RSVP.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment $comment The RSVP comment.
	 *
	 * @return bool True for someone else's anonymous RSVP, unless the viewer manages RSVPs.
	 */
	public static function is_hidden_from_viewer( WP_Comment $comment ): bool {
		return self::is_anonymous( $comment )
			&& ! current_user_can( Rsvp::CAPABILITY )
			&& ! self::is_own_anonymous( $comment );
	}

	/**
	 * Prepare an RSVP comment for whoever is reading it.
	 *
	 * Every reader of a comment goes through `get_comment()`, including the
	 * REST comments route and the core avatar and comment-author blocks, and
	 * most of them read the columns straight off the object rather than through
	 * a display function. Both of the adjustments an RSVP needs therefore
	 * belong here: the responder's identity is withheld when they asked to stay
	 * anonymous, and their profile URL is resolved from their account, since
	 * responses saved through the store leave that column empty.
	 *
	 * @since 0.35.1
	 * @since 0.37.3 Moved from `Rsvp\Query`.
	 * @since TBD    Shows someone their own identity on their anonymous RSVP.
	 *
	 * @param WP_Comment|mixed $comment The comment being read.
	 *
	 * @return WP_Comment|mixed The comment, prepared for the current reader.
	 */
	public function prepare_rsvp_comment( $comment ) {
		// The get_comment filter passes the value straight through and can hand
		// over a non-comment, so narrow it before the helper reads the type.
		if ( ! $comment instanceof WP_Comment || ! Rsvp::is_comment_type( $comment ) ) {
			return $comment;
		}

		$manages_rsvps = current_user_can( Rsvp::CAPABILITY );
		$withhold      = self::is_hidden_from_viewer( $comment );

		// Responses saved before the store stopped writing an address into the
		// display-name column still carry one, and every reader takes the name
		// from there. The equality marks that write, which filled both columns
		// with the same value; a name that only looks like an address belongs
		// to an account registered with one.
		$withhold_address = ! $withhold
			&& ! $manages_rsvps
			&& is_email( $comment->comment_author )
			&& $comment->comment_author === $comment->comment_author_email;

		// Only fill a URL the store never wrote, so a response identified by
		// its URL keeps the one it was saved with.
		$resolve = ! $withhold
			&& '' === $comment->comment_author_url
			&& intval( $comment->user_id );

		if ( ! $withhold && ! $resolve && ! $withhold_address ) {
			return $comment;
		}

		// Adjusted on a clone so the cached comment keeps its own values for
		// readers that are allowed to see them.
		$prepared = clone $comment;

		if ( $withhold ) {
			$prepared->comment_author       = __( 'Anonymous', 'gatherpress' );
			$prepared->comment_author_email = '';
			$prepared->comment_author_url   = '';
		} else {
			// Independent conditions, so a response that matches both gets
			// both. Branching them apart would drop the URL for any responder
			// whose stored name is an address.
			if ( $withhold_address ) {
				$prepared->comment_author = __( 'Attendee', 'gatherpress' );
			}

			if ( $resolve ) {
				$prepared->comment_author_url = (string) get_author_posts_url( (int) $comment->user_id );
			}
		}

		return $prepared;
	}


	/**
	 * Withhold the responder's user ID from the comments REST response.
	 *
	 * The masked comment keeps its real `user_id` because RSVP lookups depend
	 * on it, and those run for the responder themselves. It only needs to be
	 * withheld where it reaches the public, and the `author` field is the one
	 * place that publishes it — left intact it resolves back to the responder
	 * through the users endpoint.
	 *
	 * @since 0.35.1
	 * @since 0.37.3 Moved from `Rsvp\Query`.
	 * @since TBD    Leaves the user ID in for the responder themselves.
	 *
	 * @param WP_REST_Response $response The response object.
	 * @param WP_Comment       $comment  The comment being returned.
	 *
	 * @return WP_REST_Response The response, with the author withheld when required.
	 */
	public function mask_anonymous_rsvp_rest_author( $response, $comment ) {
		$data = $response->get_data();

		// Re-read the responder's own state rather than the masked output, so
		// this does not depend on what the mask above happens to write.
		if (
			isset( $data['author'] )
			&& Rsvp::is_comment_type( $comment )
			&& self::is_hidden_from_viewer( $comment )
		) {
			$data['author'] = 0;
			$response->set_data( $data );
		}

		return $response;
	}


	/**
	 * Answer the core comment route for an RSVP as for a comment that does not exist.
	 *
	 * The comment lists already leave RSVPs out (see
	 * `Query::exclude_rsvp_from_comment_query()`), but the single-comment route only
	 * checks that the event can be read. Whoever does not manage RSVPs and did
	 * not write the RSVP gets the same 404 core gives for an unknown ID, on
	 * read, update and delete alike, so the route reads the same for an RSVP
	 * as for an ID with no comment.
	 *
	 * This runs before the controller's own checks rather than on
	 * `rest_prepare_comment`, so the answer is core's 404 and not a response
	 * built from the comment, and every way into the route goes through it:
	 * a direct request, an embedded link and a batch request.
	 *
	 * @since 0.37.2
	 * @since 0.37.3 Someone who can edit the event but does not manage RSVPs gets the 404 too.
	 * @since 0.37.3 Moved from `Rsvp\Query`.
	 *
	 * @param mixed                $response Result to send to the client; null unless an earlier step set it.
	 * @param array<string, mixed> $handler  Route handler used for the request.
	 * @param WP_REST_Request      $request  Request used to generate the response.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The result unchanged, or the error core returns for an unknown comment ID.
	 */
	public function hide_rsvp_from_comment_route( $response, array $handler, WP_REST_Request $request ) {
		$callback = $handler['callback'] ?? null;

		// Only the comment item handlers, and only when no earlier step has already answered.
		if (
			is_wp_error( $response )
			|| ! is_array( $callback )
			|| ! ( $callback[0] ?? null ) instanceof WP_REST_Comments_Controller
			|| ! in_array( $callback[1] ?? '', array( 'get_item', 'update_item', 'delete_item' ), true )
		) {
			return $response;
		}

		$comment = get_comment( (int) $request['id'] );
		$user_id = get_current_user_id();

		if (
			! $comment instanceof WP_Comment
			|| ! Rsvp::is_comment_type( $comment )
			|| current_user_can( Rsvp::CAPABILITY )
			|| ( 0 !== $user_id && (int) $comment->user_id === $user_id )
		) {
			return $response;
		}

		return new WP_Error(
			'rest_comment_invalid_id',
			__( 'Invalid comment ID.', 'default' ),
			array( 'status' => 404 )
		);
	}


	/**
	 * Require the capability that manages RSVPs to edit an RSVP comment.
	 *
	 * Core lets whoever can edit a post edit its comments, so an event's
	 * author could change the name and address on an RSVP, or move it to
	 * another event, through the comment route or the Edit Comment screen.
	 * Those columns are what identify an RSVP made without an account. The
	 * RSVP blocks and screens do not ask for `edit_comment`, so they work as
	 * before.
	 *
	 * @since 0.37.3
	 *
	 * @param string[] $caps    Primitive capabilities required of the user.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id The user ID.
	 * @param mixed[]  $args    Context for the check, typically starting with an object ID.
	 *
	 * @return string[] The capabilities required.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) -- $user_id is part of core's `map_meta_cap` signature.
	 */
	public function require_rsvp_capability_to_edit( array $caps, string $cap, int $user_id, array $args ): array {
		// Check the capability first, so the comment is looked up for this one only.
		if ( 'edit_comment' === $cap && isset( $args[0] ) && Rsvp::is_comment_type( (int) $args[0] ) ) {
			return array( Rsvp::CAPABILITY );
		}

		return $caps;
	}


	/**
	 * Filters the comment content to hide private notes for non-moderators.
	 *
	 * Checks if the comment is a GatherPress RSVP comment and applies visibility
	 * rules based on user permissions. Returns empty string for non-moderators
	 * to protect private RSVP information.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 Moved from `Rsvp\Setup`.
	 *
	 * @param string          $comment_content Text of the comment.
	 * @param WP_Comment|null $comment        The comment object.
	 *
	 * @return string Filtered comment text.
	 */
	public function maybe_hide_rsvp_comment_content( string $comment_content, ?WP_Comment $comment ): string {
		if ( null === $comment || ! Rsvp::is_comment_type( $comment ) ) {
			return $comment_content;
		}

		if ( ! current_user_can( Rsvp::CAPABILITY ) ) {
			return '';
		}

		return $comment_content;
	}


	/**
	 * Removes email notifications for RSVP comments.
	 *
	 * Prevents WordPress from sending standard comment notification emails for RSVP submissions.
	 * RSVPs should not trigger the same notifications as regular comments since they are
	 * specialized interactions with events rather than commentary. This avoids confusing
	 * event authors with irrelevant comment notifications.
	 *
	 * @todo Implement custom RSVP notification emails for event organizers with relevant
	 *       information about new RSVPs and changes to existing RSVPs.
	 *
	 * @since 0.34.0
	 * @since 0.37.3 Moved from `Rsvp\Setup`.
	 *
	 * @param string[] $emails     Array of email addresses to notify.
	 * @param string   $comment_id The comment ID.
	 *
	 * @return string[] Empty array for RSVP comments, original array otherwise.
	 */
	public function remove_rsvp_notification_emails( array $emails, string $comment_id ): array {
		if ( ! Rsvp::is_comment_type( (int) $comment_id ) ) {
			return $emails;
		}

		return array();
	}
}
