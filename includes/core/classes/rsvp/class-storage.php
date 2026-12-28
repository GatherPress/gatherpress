<?php
/**
 * RSVP Storage.
 *
 * Handles retrieving and saving of RSVP responses as WordPress comments.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use InvalidArgumentException;
use WP_Comment;
use WP_Error;
use WP_Term;

/**
 * Class Storage.
 *
 * Handles querying and manipulation of RSVP comments within the GatherPress plugin.
 *
 * @since 0.35.0
 */
final class Storage {

	/**
	 * Comment meta key that stores an external provider's identifier.
	 *
	 * @since 0.35.0
	 *
	 * @var string
	 */
	private const COMMENT_META_EXTERNAL_ID = 'gatherpress_rsvp_external_id';

	/**
	 * Default comment args applied when inserting a new RSVP comment.
	 *
	 * @since 0.35.0
	 *
	 * @var array<string, string>
	 */
	private const DEFAULT_SAVE_ARGS = array(
		'comment_author'       => '',
		'comment_author_email' => '',
		'comment_author_url'   => '',
		'comment_author_IP'    => '127.0.0.1',
		'comment_content'      => '',
	);

	/**
	 * The RSVP query instance.
	 *
	 * @since 0.35.0
	 *
	 * @var Query
	 */
	protected readonly Query $rsvp_query;

	/**
	 * Whether the occurrence names one moment, once checked.
	 *
	 * @since TBD
	 *
	 * @var bool|null
	 */
	protected ?bool $has_occurrence = null;

	/**
	 * RSVP Storage constructor.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the occurrence of a repeating event its RSVPs are for.
	 *
	 * @param int         $post_id       The event post ID this storage operates on.
	 * @param string|null $recurrence_id The occurrence's recurrence ID, for an event whose RSVPs are kept per
	 *                                   occurrence.
	 */
	public function __construct( protected readonly int $post_id, protected readonly ?string $recurrence_id = null ) {
		$this->rsvp_query = Query::get_instance();
	}

	/**
	 * Get a single RSVP response.
	 *
	 * @since 0.35.0
	 * @since TBD    Reads the RSVP for this occurrence of a repeating event.
	 *
	 * @param Identity      $identity The identity of the RSVP response.
	 * @param Provider|null $provider Optional. The provider that issued the RSVP response. Needed to find an
	 *                                external ID, which another provider can have too.
	 * @param string|array  $approval Optional. The comment status to look for, as `WP_Comment_Query` takes it.
	 *                                Defaults to approved RSVPs only.
	 *
	 * @phpstan-param string|string[] $approval
	 *
	 * @return State|null The hydrated RSVP state, or null when none matches.
	 */
	public function get( Identity $identity, ?Provider $provider = null, string|array $approval = 'approve' ): ?State {
		if ( ! $this->has_occurrence() ) {
			return null;
		}

		$args = array_merge( $this->query_args(), array( 'status' => $approval ) );

		// Add the identity of the RSVP response.
		$args = wp_parse_args( $this->get_identity_query_args( $identity, $provider ), $args );

		$rsvp = $this->rsvp_query->get_rsvp( $args );

		if ( null === $rsvp ) {
			return null;
		}

		// The query already pins the row (a user id or an email is unique
		// per event, and an external ID per event and provider); the provider
		// is passed through so hydration uses it directly instead of
		// re-resolving from the comment.
		return self::hydrate( $rsvp, $identity, $provider );
	}

	/**
	 * Get a single RSVP response as saved now, past what this request cached.
	 *
	 * A request can read an RSVP before it waits for the lock, and another
	 * request can add or change it meanwhile.
	 *
	 * @since TBD
	 *
	 * @param Identity $identity The identity of the RSVP response.
	 * @param Provider $provider The provider that issued the RSVP response.
	 *
	 * @return State|null The hydrated RSVP state, or null when none matches.
	 */
	public function get_fresh( Identity $identity, Provider $provider ): ?State {
		// Without it, the lookup could answer from this request's cache that there is no RSVP.
		wp_cache_set_last_changed( 'comment' );

		$state = $this->get( $identity, $provider );

		if ( null === $state ) {
			return null;
		}

		$this->forget_rsvps( array( (int) $state->comment->comment_ID ) );

		return $this->get( $identity, $provider );
	}

	/**
	 * Get the RSVP a moderator took off the list, for the person an intent is from.
	 *
	 * An RSVP marked as spam, trashed, or moved to unapproved by a moderator,
	 * as `Token::is_moderated()` decides for a magic link. An RSVP nobody
	 * confirmed yet is unapproved too, but has no mark. An account and its email
	 * address count as one person, as on the RSVP form.
	 *
	 * @since 0.37.4
	 *
	 * @param Intent $intent The RSVP response/intent to save.
	 *
	 * @return State|null The moderated RSVP, or null when the person has none.
	 */
	public function get_moderated( Intent $intent ): ?State {
		foreach ( $intent->data->identity->same_person() as $identity ) {
			$state = $this->get( $identity, $intent->provider, array( 'hold', 'spam', 'trash' ) );

			$comment_id = (int) $state?->comment->comment_ID;

			if ( null !== $state && (
				'0' !== (string) $state->comment->comment_approved
				|| '' !== (string) get_comment_meta( $comment_id, Token::UNAPPROVED_META_KEY, true )
			) ) {
				return $state;
			}
		}

		return null;
	}

	/**
	 * Get the person's RSVP that a save changes, as saved now.
	 *
	 * Someone whose RSVP a moderator took off the list is refused, unless an
	 * organizer makes the save. An organizer's save brings that RSVP back
	 * rather than starting a second one, so approving it later can't leave the
	 * person with two. An organizer's removal leaves it where it is.
	 *
	 * @since TBD
	 *
	 * @param Intent $intent       The RSVP response/intent to save.
	 * @param bool   $by_organizer Whether someone who manages the event makes the save.
	 *
	 * @return State|false|null The RSVP, null for none, or false when the save is refused.
	 */
	public function get_for_save( Intent $intent, bool $by_organizer ): State|false|null {
		$current   = $this->get_fresh( $intent->data->identity, $intent->provider );
		$moderated = null === $current ? $this->get_moderated( $intent ) : null;

		if ( null === $moderated ) {
			return $current;
		}

		if ( ! $by_organizer ) {
			return false;
		}

		if ( Status::NO_STATUS === $intent->data->status ) {
			return null;
		}

		return $this->restore( $moderated, $intent->provider ) ?? false;
	}

	/**
	 * Put an RSVP a moderator took off the list back on it.
	 *
	 * Takes it out of the trash or spam the way the comments screens do, then
	 * approves it.
	 *
	 * @since 0.37.4
	 *
	 * @param State    $state    The moderated RSVP.
	 * @param Provider $provider The provider of the save that brings it back.
	 *
	 * @return State|null The approved RSVP, or null when it couldn't be approved.
	 */
	public function restore( State $state, Provider $provider ): ?State {
		$comment_id = (int) $state->comment->comment_ID;

		match ( (string) $state->comment->comment_approved ) {
			'trash' => wp_untrash_comment( $comment_id ),
			'spam'  => wp_unspam_comment( $comment_id ),
			default => null,
		};

		if ( '1' !== (string) get_comment( $comment_id )?->comment_approved ) {
			wp_set_comment_status( $comment_id, 'approve' );
		}

		return $this->get( $state->data->identity, $provider );
	}

	/**
	 * Save or update a single RSVP response.
	 *
	 * A `no_status` intent deletes the stored comment instead of saving it.
	 *
	 * @since 0.35.0
	 * @since 0.37.4 Deletes a removed RSVP outright, unless it goes to the trash, and stores nothing for a removal
	 *               without an RSVP.
	 * @since TBD    Links the RSVP to this occurrence of a repeating event.
	 * @since TBD    Keeps the stored name of an anonymous RSVP.
	 *
	 * @param Intent   $intent     The intent of the RSVP response.
	 * @param int|null $comment_id ID of an existing RSVP comment to update.
	 * @param bool     $to_trash   Optional. Whether a removed RSVP goes to the trash, which keeps the person from
	 *                             RSVPing again (see `get_moderated()`). Default false, which deletes it.
	 *
	 * @return State|bool The saved state, true after a deletion, or false on failure.
	 */
	public function save( Intent $intent, ?int $comment_id, bool $to_trash = false ): State|bool {
		if ( ! $this->has_occurrence() ) {
			return false;
		}

		if ( Status::NO_STATUS === $intent->data->status ) {
			return $this->remove( $comment_id, $to_trash );
		}

		$success  = true;
		$approved = '';

		// A copy, so the names set below don't end up on the caller's identity.
		$identity = clone $intent->data->identity;

		if ( $comment_id ) {
			// As stored, since the save writes it back: get_comment() can hand over a name that hides the responder.
			$existing = Comment_Access::get_stored_comment( $comment_id );

			// The row can be deleted between the lookup and this save.
			if ( null === $existing ) {
				return false;
			}

			$args     = $existing->to_array();
			$approved = (string) $existing->comment_approved;

			if ( $args['comment_author'] ) {
				$identity->display_name = $args['comment_author'];
			}
		} else {
			$args = array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => 1,
				...self::DEFAULT_SAVE_ARGS,
			);
		}

		// Add the identity of the RSVP response.
		$args = $this->add_identity_comment_data( $args, $identity );

		$args['comment_author'] = $identity->display_name ?? $intent->provider->get_display_name( $identity );
		$args['comment_type']   = Rsvp::COMMENT_TYPE;

		$args = apply_filters( 'gatherpress_save_rsvp', $args );

		if ( ! $comment_id ) {
			$args       = wp_filter_comment( $args );
			$comment_id = wp_insert_comment( $args );

			// Before the status term, so a `set_object_terms` callback can read the occurrence.
			$linked = ! $comment_id || $this->link_new( $comment_id, $identity, $intent->provider );

			// An RSVP without its occurrence would count toward the first occurrence, and one without its
			// external ID couldn't be found to change it, so it isn't kept.
			if ( ! $linked ) {
				wp_delete_comment( $comment_id, true );
				$comment_id = 0;
			}
		} else {
			$args['comment_ID'] = $comment_id;
			$success            = $this->update_comment( $args, $approved )
				&& $this->link_external_id( $comment_id, $identity, $intent->provider );
		}

		// Insert failure surfaces as a falsy $comment_id; update failure as $success === false.
		if ( ! $comment_id || false === $success ) {
			return false;
		}

		wp_set_object_terms( $comment_id, $intent->data->status->value, Status::TAXONOMY );

		// Stamp the issuing provider so hydration resolves it from the
		// authoritative term instead of inferring from user_id/email —
		// providers with external identities have no fallback to infer
		// from, so without this term their responses could never load.
		wp_set_object_terms( $comment_id, $intent->provider->get_slug(), Provider::TAXONOMY );

		if ( $intent->data->guests ) {
			update_comment_meta( $comment_id, 'gatherpress_rsvp_guests', $intent->data->guests );
		} else {
			delete_comment_meta( $comment_id, 'gatherpress_rsvp_guests' );
		}

		if ( $intent->data->anonymous ) {
			update_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', $intent->data->anonymous );
		} else {
			delete_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous' );
		}

		$comment = get_comment( $comment_id );

		// Report a failed save rather than a successful one.
		if ( ! $comment instanceof WP_Comment ) {
			return false;
		}

		// The state carries the name the viewer may see, rather than the stored one. An RSVP saved
		// without a name gets none, so saving the state again doesn't store "Anonymous".
		if ( ! empty( $args['comment_author'] ) && $comment->comment_author ) {
			$identity->display_name = $comment->comment_author;
		}

		return self::hydrate( $comment, $identity, $intent->provider ) ?? false;
	}

	/**
	 * Save a comment's changes, except for what a moderator does to it meanwhile.
	 *
	 * Moderating an RSVP doesn't take the event's lock, and `wp_update_comment()`
	 * writes the whole comment back, so it would approve one again that was
	 * unapproved or marked as spam after this request read it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args     The comment's data, with its ID.
	 * @param string               $approved The comment status this request read.
	 *
	 * @return bool True when saved, or false when it fails or the comment is gone.
	 */
	private function update_comment( array $args, string $approved ): bool {
		$comment_id  = (int) $args['comment_ID'];
		$keep_status = static function ( mixed $data, array $comment ) use ( $args, $approved, $comment_id ): mixed {
			// Another comment, which a plugin updates while this one is saved.
			if ( $comment_id !== (int) $comment['comment_ID'] ) {
				return $data;
			}

			wp_cache_delete( $comment_id, 'comment' );

			// WordPress can't finish updating a comment that is gone.
			if ( null === Comment_Access::get_stored_comment( $comment_id ) ) {
				return new WP_Error( 'gatherpress_rsvp_deleted' );
			}

			// Unless a `gatherpress_save_rsvp` callback chose another status.
			if ( is_array( $data ) && (string) ( $args['comment_approved'] ?? $approved ) === $approved ) {
				unset( $data['comment_approved'] );
			}

			return $data;
		};

		// Last, so as little time as possible passes before the comment is saved.
		add_filter( 'wp_update_comment_data', $keep_status, PHP_INT_MAX, 2 );

		try {
			return false !== wp_update_comment( $args );
		} finally {
			remove_filter( 'wp_update_comment_data', $keep_status, PHP_INT_MAX );
		}
	}

	/**
	 * Move an RSVP from the waiting list to attending.
	 *
	 * Moderating an RSVP doesn't take the event's lock, so one read as the
	 * promotion started can be unapproved, marked as spam or deleted by now.
	 * This reads it again, and changes only its status: saving the whole
	 * comment would approve it again.
	 *
	 * @since TBD
	 *
	 * @param State $state The RSVP as read from the waiting list.
	 *
	 * @return State|null The promoted RSVP, or null when it is no longer waiting or can't be changed.
	 */
	public function promote( State $state ): ?State {
		$comment_id = (int) $state->comment->comment_ID;

		if (
			null === $this->get_approved( $comment_id )
			|| Status::WAITING_LIST !== self::get_status( $comment_id )
			|| is_wp_error( wp_set_object_terms( $comment_id, Status::ATTENDING->value, Status::TAXONOMY ) )
		) {
			return null;
		}

		// Moderated just before the status changed. From here on, moderating it frees the spot of an attendee.
		$comment = $this->get_approved( $comment_id );

		// WordPress doesn't report a status the database refused.
		if ( null === $comment || Status::ATTENDING !== self::get_status( $comment_id ) ) {
			$this->undo_promotion( $comment_id );

			return null;
		}

		// The identity as read before, since the spot is taken even if the comment's address was just removed.
		return self::hydrate( $comment, $state->data->identity, $state->provider );
	}

	/**
	 * Get an RSVP's comment as saved now, when it is approved.
	 *
	 * @since TBD
	 *
	 * @phpstan-impure
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return WP_Comment|null The comment, or null when it is gone or not approved.
	 */
	private function get_approved( int $comment_id ): ?WP_Comment {
		$this->forget_rsvps( array( $comment_id ) );

		$comment = get_comment( $comment_id );

		return $comment instanceof WP_Comment && '1' === (string) $comment->comment_approved ? $comment : null;
	}

	/**
	 * Take back the spot of an RSVP that was moderated as it moved up, or whose status wasn't saved.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return void
	 */
	private function undo_promotion( int $comment_id ): void {
		if ( null === Comment_Access::get_stored_comment( $comment_id ) ) {
			// Deleting the comment removed its terms before the status was saved.
			wp_delete_object_term_relationships( $comment_id, array( Status::TAXONOMY ) );

			return;
		}

		wp_set_object_terms( $comment_id, Status::WAITING_LIST->value, Status::TAXONOMY );
	}

	/**
	 * Get many RSVP responses, optionally narrowed by comment query args.
	 *
	 * Accepts the same arguments as Query::get_rsvps(), but always returns
	 * states, never a count or ids. The event, its occurrence and the approved status
	 * always apply and can't be overridden, so a caller can't read RSVPs outside
	 * this storage's scope. A `number` limits the comments read, so RSVPs that
	 * can't be hydrated may leave fewer states.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args Optional. Comment query args, as for Query::get_rsvps().
	 *
	 * @return State[] The hydrated RSVP states.
	 */
	public function get_many( array $args = array() ): array {
		if ( ! $this->has_occurrence() ) {
			return array();
		}

		// States need full comment objects, so a count or an ids-only query makes no sense.
		unset( $args['count'], $args['fields'] );

		// Held RSVPs would bypass the approved status.
		unset( $args['include_unapproved'] );

		// This storage's scope wins over the caller's args.
		$args = array_merge( $args, $this->query_args() );

		return array_values( self::hydrate_many( $this->rsvp_query->get_rsvps( $args ) ) );
	}

	/**
	 * Get all RSVP responses for the post, or for its occurrence.
	 *
	 * @since 0.35.0
	 * @since TBD    Reads only this occurrence's RSVPs of a repeating event.
	 *
	 * @return State[] The hydrated RSVP states.
	 */
	public function all(): array {
		return $this->get_many();
	}

	/**
	 * Drop what this request cached about these RSVPs, so they are read as saved now.
	 *
	 * For work that holds the lock: another request can change an RSVP between
	 * the time this one read it and the time it got the lock.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function forget_cached(): void {
		// So the lookups see an RSVP added or removed meanwhile.
		wp_cache_set_last_changed( 'comment' );

		$ids = array_map( 'intval', $this->rsvp_query->get_rsvps( array( 'fields' => 'ids' ) + $this->query_args() ) );

		$this->forget_rsvps( $ids );
	}

	/**
	 * Drop what this request cached about some RSVPs.
	 *
	 * A save writes the whole comment back, so one cached before it was
	 * approved would undo the approval.
	 *
	 * @since TBD
	 *
	 * @param int[] $comment_ids The RSVPs' comment IDs.
	 *
	 * @return void
	 */
	private function forget_rsvps( array $comment_ids ): void {
		wp_cache_delete_multiple( $comment_ids, 'comment' );

		// The anonymity and the guests are meta, and the status is a term.
		wp_cache_delete_multiple( $comment_ids, 'comment_meta' );
		clean_object_term_cache( $comment_ids, 'comment' );
	}

	/**
	 * Whether these RSVPs have an occurrence they can be kept for.
	 *
	 * True for an event not kept per occurrence, or an occurrence only one moment has.
	 * Imported rules can give two moments one ID, and RSVPs to it would
	 * share a roster, so every read and write here refuses it.
	 *
	 * @since TBD
	 *
	 * @return bool True when the occurrence names one moment.
	 */
	public function has_occurrence(): bool {
		$this->has_occurrence ??= null === $this->recurrence_id
			|| Occurrence_Link::get_instance()->has_occurrence( $this->post_id, $this->recurrence_id );

		return $this->has_occurrence;
	}

	/**
	 * Build RSVP states from many comments at once.
	 *
	 * Needs only the comments, not an event. Meta, terms and accounts are loaded
	 * in bulk, so the number of queries doesn't grow with the number of comments.
	 * Comments that aren't resolvable RSVPs are skipped.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $comments The RSVP comments.
	 *
	 * @return array<int, State> The hydrated states, keyed by comment ID.
	 */
	public static function hydrate_many( array $comments ): array {
		$rsvps = array();

		foreach ( $comments as $comment ) {
			if ( $comment instanceof WP_Comment && Rsvp::is_comment_type( $comment ) ) {
				$rsvps[ (int) $comment->comment_ID ] = $comment;
			}
		}

		if ( empty( $rsvps ) ) {
			return array();
		}

		$ids = array_keys( $rsvps );

		// One query each for the meta, the terms and the accounts read below.
		update_meta_cache( 'comment', $ids );
		update_object_term_cache( $ids, 'comment' );
		cache_users( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $rsvps, 'user_id' ) ) ) ) );

		return array_filter( array_map( static fn ( WP_Comment $rsvp ): ?State => self::hydrate( $rsvp ), $rsvps ) );
	}

	/**
	 * The query args for this storage's RSVPs: the event's, and the occurrence's when kept per occurrence.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The args.
	 */
	private function query_args(): array {
		$args = array(
			'post_id' => $this->post_id,
			'status'  => 'approve',
		);

		if ( null !== $this->recurrence_id ) {
			$args[ Occurrence_Link::QUERY_VAR ] = $this->recurrence_id;
		}

		return $args;
	}

	/**
	 * Build an RSVP state from a WP_Comment.
	 *
	 * @since 0.35.0
	 *
	 * @param WP_Comment    $comment  The RSVP comment.
	 * @param Identity|null $identity Optional. The RSVP's identity when already resolved.
	 * @param Provider|null $provider Optional. The RSVP's provider when already resolved.
	 *
	 * @return State|null The hydrated state, or null when the comment is not a resolvable RSVP.
	 */
	private static function hydrate(
		WP_Comment $comment,
		?Identity $identity = null,
		?Provider $provider = null
	): ?State {
		if ( ! Rsvp::is_comment_type( $comment ) ) {
			return null;
		}

		// Resolve provider if not given.
		if ( null === $provider ) {
			$provider = Provider_Registry::get_instance()->for_comment( $comment );

			if ( null === $provider ) {
				return null;
			}
		}

		// Resolve identity if not given.
		if ( null === $identity ) {
			$identity = self::get_identity_from_comment( $comment, $provider::get_identity_type() );

			if ( null === $identity ) {
				return null;
			}
		}

		$data = self::hydrate_data( $comment, $identity );

		return new State( $data, $provider, $comment );
	}

	/**
	 * Get RSVP data from a comment.
	 *
	 * @since 0.35.0
	 *
	 * @param WP_Comment $comment  The RSVP comment.
	 * @param Identity   $identity The RSVP response identity.
	 *
	 * @return Data The RSVP response data.
	 */
	private static function hydrate_data( WP_Comment $comment, Identity $identity ): Data {
		$timestamp  = $comment->comment_date;
		$comment_id = (int) $comment->comment_ID;
		$anonymous  = (bool) get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true );
		$guests     = (int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true );
		$status     = self::get_status( $comment_id );

		return new Data( $identity, $status, $guests, $anonymous, $timestamp );
	}

	/**
	 * Read the identity from a comment based on the declared identity type.
	 *
	 * The address or URL that says whose RSVP it is comes from the stored
	 * comment. Read as the current viewer sees it, an anonymous RSVP has
	 * neither, and the RSVP would drop out of the list, the counts and the
	 * waiting list. The name stays the one this viewer may see.
	 *
	 * @since 0.35.0
	 * @since TBD    Public and static, so the email recipient lists can tell one attendee from another.
	 *               Reads who an anonymous RSVP belongs to as stored, and external IDs as integers.
	 *
	 * @param WP_Comment    $comment       The RSVP comment.
	 * @param Identity_Type $identity_type The identity type to read.
	 *
	 * @return Identity|null The identity, or null when the stored identifier is invalid.
	 */
	public static function get_identity_from_comment(
		WP_Comment $comment,
		Identity_Type $identity_type
	): ?Identity {
		$stored     = Comment_Access::get_stored_comment( (int) $comment->comment_ID ) ?? $comment;
		$identifier = match ( $identity_type ) {
			Identity_Type::WP_USER_ID  => (int) $comment->user_id,
			Identity_Type::EMAIL       => $stored->comment_author_email,
			Identity_Type::URL         => $stored->comment_author_url,
			// Meta reads back as a string. Anything but a whole number becomes '', which isn't a valid ID.
			Identity_Type::EXTERNAL_ID => filter_var(
				get_comment_meta( (int) $comment->comment_ID, self::COMMENT_META_EXTERNAL_ID, true ),
				FILTER_VALIDATE_INT,
				array( 'options' => array( 'default' => '' ) )
			),
		};

		try {
			$identity = new Identity( $identity_type, $identifier );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		// Carry the name the response was saved with. Without it a reader falls
		// back to the provider's display name, which for an email response is
		// the address itself. An RSVP saved without a name gets none here, so
		// a save doesn't store the word an anonymous one is shown with.
		if ( ! empty( $stored->comment_author ) ) {
			$identity->display_name = (string) $comment->comment_author;
		}

		return $identity;
	}

	/**
	 * Get the RSVP status stored for a comment.
	 *
	 * Reads the term cache first, so a list whose terms were loaded together
	 * doesn't query per RSVP.
	 *
	 * @since 0.35.0
	 * @since TBD    Public and static, so a list can show the status of an RSVP that has no state.
	 *
	 * @phpstan-impure
	 *
	 * @param int $comment_id The comment ID of the RSVP response.
	 *
	 * @return Status The stored status, or Status::NO_STATUS when none is set.
	 */
	public static function get_status( int $comment_id ): Status {
		$terms = get_object_term_cache( $comment_id, Status::TAXONOMY );

		if ( false === $terms ) {
			$terms = wp_get_object_terms( $comment_id, Status::TAXONOMY );
		}

		$term = is_array( $terms ) ? ( $terms[0] ?? null ) : null;

		return Status::tryFrom( $term instanceof WP_Term ? $term->slug : '' ) ?? Status::NO_STATUS;
	}

	/**
	 * Get comment query args for an identity.
	 *
	 * @since 0.35.0
	 *
	 * @param Identity      $identity The identity.
	 * @param Provider|null $provider The provider that issued it, if known.
	 *
	 * @return array<string, mixed> The comment query args.
	 */
	private function get_identity_query_args( Identity $identity, ?Provider $provider ): array {
		$args = array();

		switch ( $identity->type ) {
			case Identity_Type::EMAIL:
				$args['author_email'] = $identity->value;
				break;

			case Identity_Type::URL:
				$args['author_url'] = $identity->value;
				break;

			case Identity_Type::WP_USER_ID:
				$args['user_id'] = $identity->value;
				break;

			default:
				// Without a provider this finds no RSVP, since the ID alone doesn't say whose it is.
				$args[ External_Id::QUERY_VAR ] = array(
					'provider' => (string) $provider?->get_slug(),
					'id'       => $identity->value,
				);
				break;
		}

		return $args;
	}

	/**
	 * Add identity fields to comment data for insert or update.
	 *
	 * @since 0.35.0
	 *
	 * @param array<string, mixed> $args     The current comment data args.
	 * @param Identity             $identity The identity.
	 *
	 * @return array<string, mixed> The comment data args including the identity.
	 */
	private function add_identity_comment_data( array $args, Identity $identity ): array {
		switch ( $identity->type ) {
			case Identity_Type::EMAIL:
				$args['comment_author_email'] = $identity->value;
				break;

			case Identity_Type::URL:
				$args['comment_author_url'] = $identity->value;
				break;

			case Identity_Type::WP_USER_ID:
				$args['user_id'] = $identity->value;
				break;

			default:
				// Read from here. `External_Id` has what it's looked up by.
				$args['comment_meta'][ self::COMMENT_META_EXTERNAL_ID ] = $identity->value;
				break;
		}

		return $args;
	}

	/**
	 * Store the occurrence and the external ID a new RSVP is for, when it has them.
	 *
	 * @since TBD
	 *
	 * @param int      $comment_id The new RSVP's comment ID.
	 * @param Identity $identity   The identity.
	 * @param Provider $provider   The provider that issued it.
	 *
	 * @return bool False when either couldn't be stored.
	 */
	private function link_new( int $comment_id, Identity $identity, Provider $provider ): bool {
		$linked = null === $this->recurrence_id
			|| Occurrence_Link::get_instance()->link( $comment_id, $this->post_id, $this->recurrence_id );

		return $linked && $this->link_external_id( $comment_id, $identity, $provider );
	}

	/**
	 * Store what an RSVP with an external ID is looked up by.
	 *
	 * @since TBD
	 *
	 * @param int      $comment_id The RSVP's comment ID.
	 * @param Identity $identity   The identity.
	 * @param Provider $provider   The provider that issued it.
	 *
	 * @return bool False when it couldn't be stored. True for other identities, which need nothing stored.
	 */
	private function link_external_id( int $comment_id, Identity $identity, Provider $provider ): bool {
		return Identity_Type::EXTERNAL_ID !== $identity->type
			|| External_Id::get_instance()->link( $comment_id, $provider->get_slug(), (int) $identity->value );
	}

	/**
	 * Remove an RSVP, for a `no_status` save.
	 *
	 * @since 0.37.4
	 *
	 * @param int|null $comment_id ID of the RSVP comment, or null when the person has none.
	 * @param bool     $to_trash   Whether it goes to the trash, which keeps the person from RSVPing again,
	 *                             rather than being deleted.
	 *
	 * @return bool True when it's gone, or there was nothing to remove.
	 */
	private function remove( ?int $comment_id, bool $to_trash ): bool {
		// Without an RSVP there is nothing to remove, and nothing to store.
		if ( ! $comment_id ) {
			return true;
		}

		return $to_trash ? (bool) wp_trash_comment( $comment_id ) : (bool) wp_delete_comment( $comment_id, true );
	}
}
