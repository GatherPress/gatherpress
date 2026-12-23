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
use GatherPress\Core\Rsvp\Response\Provider\Email;
use GatherPress\Core\Rsvp\Response\Provider\User;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use InvalidArgumentException;
use WP_Comment;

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
	 * Whether the date names one moment, once checked.
	 *
	 * @since TBD
	 *
	 * @var bool|null
	 */
	protected ?bool $has_date = null;

	/**
	 * RSVP Storage constructor.
	 *
	 * @since 0.35.0
	 * @since TBD    Takes the date of a repeating event its RSVPs are for.
	 *
	 * @param int         $post_id       The event post ID this storage operates on.
	 * @param string|null $recurrence_id The date's recurrence ID, for an event whose RSVPs are kept per date.
	 */
	public function __construct( protected readonly int $post_id, protected readonly ?string $recurrence_id = null ) {
		$this->rsvp_query = Query::get_instance();
	}

	/**
	 * Get a single RSVP response.
	 *
	 * @since 0.35.0
	 * @since TBD    Reads the RSVP for this date of a repeating event.
	 *
	 * @param Identity      $identity The identity of the RSVP response.
	 * @param Provider|null $provider Optional. The provider that issued the RSVP response.
	 *
	 * @return State|null The hydrated RSVP state, or null when none matches.
	 */
	public function get( Identity $identity, ?Provider $provider = null ): ?State {
		if ( ! $this->has_date() ) {
			return null;
		}

		$args = $this->query_args();

		// Add the identity of the RSVP response.
		$args = wp_parse_args( $this->get_identity_query_args( $identity ), $args );

		$rsvp = $this->rsvp_query->get_rsvp( $args );

		if ( null === $rsvp ) {
			return null;
		}

		// The identity already pins the row (a user id or an email is
		// unique per event); the provider is passed through so hydration
		// uses it directly instead of re-resolving from the comment.
		return $this->hydrate( $rsvp, $identity, $provider );
	}

	/**
	 * Save or update a single RSVP response.
	 *
	 * A `no_status` intent deletes the stored comment instead of saving it.
	 *
	 * @since 0.35.0
	 * @since TBD    Links the RSVP to this date of a repeating event.
	 * @since TBD    Keeps the stored name of an anonymous RSVP.
	 *
	 * @param Intent   $intent     The intent of the RSVP response.
	 * @param int|null $comment_id ID of an existing RSVP comment to update.
	 *
	 * @return State|bool The saved state, true after a deletion, or false on failure.
	 */
	public function save( Intent $intent, ?int $comment_id ): State|bool {
		if ( ! $this->has_date() ) {
			return false;
		}

		// If status is 'no_status', remove the record.
		if ( Status::NO_STATUS === $intent->data->status && $comment_id ) {
			return wp_delete_comment( $comment_id );
		}

		$success = true;

		// A copy, so the names set below don't end up on the caller's identity.
		$identity = clone $intent->data->identity;

		if ( $comment_id ) {
			// As stored, since the save writes it back: get_comment() can hand over a name that hides the responder.
			$existing = Comment_Access::get_stored_comment( $comment_id );

			// The row can be deleted between the lookup and this save.
			if ( null === $existing ) {
				return false;
			}

			$args = $existing->to_array();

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

			// Before the status term, so a `set_object_terms` callback can read the date.
			$linked = ! $comment_id || null === $this->recurrence_id
				|| Occurrence_Link::get_instance()->link( $comment_id, $this->post_id, $this->recurrence_id );

			// An RSVP without its date would count toward the first date, so it isn't kept.
			if ( ! $linked ) {
				wp_delete_comment( $comment_id, true );
				$comment_id = 0;
			}
		} else {
			$args['comment_ID'] = $comment_id;
			$success            = wp_update_comment( $args );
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

		return $this->hydrate( $comment, $identity, $intent->provider ) ?? false;
	}

	/**
	 * Get many RSVP responses, optionally narrowed by comment query args.
	 *
	 * Accepts the same arguments as Query::get_rsvps(), but always returns
	 * states, never a count or ids. The event, its date and the approved status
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
		if ( ! $this->has_date() ) {
			return array();
		}

		// States need full comment objects, so a count or an ids-only query makes no sense.
		unset( $args['count'], $args['fields'] );

		// Held RSVPs would bypass the approved status.
		unset( $args['include_unapproved'] );

		// This storage's scope wins over the caller's args.
		$args = array_merge( $args, $this->query_args() );

		$states = array();

		foreach ( $this->rsvp_query->get_rsvps( $args ) as $comment ) {
			$state = $this->hydrate( $comment );

			if ( $state ) {
				$states[] = $state;
			}
		}

		return $states;
	}

	/**
	 * Get all RSVP responses for the post, or for its date.
	 *
	 * @since 0.35.0
	 * @since TBD    Reads only this date's RSVPs of a repeating event.
	 *
	 * @return State[] The hydrated RSVP states.
	 */
	public function all(): array {
		return $this->get_many();
	}

	/**
	 * Whether these RSVPs have a date they can be kept for.
	 *
	 * True for an event not kept per date, or a date only one moment has.
	 * Imported rules can give two moments one ID, and RSVPs to it would
	 * share a roster, so every read and write here refuses it.
	 *
	 * @since TBD
	 *
	 * @return bool True when the date names one moment.
	 */
	public function has_date(): bool {
		$this->has_date ??= null === $this->recurrence_id
			|| Occurrence_Link::get_instance()->has_date( $this->post_id, $this->recurrence_id );

		return $this->has_date;
	}

	/**
	 * Build RSVP states from many comments at once.
	 *
	 * Needs only the comments, not an event. Meta and terms are loaded in bulk, so
	 * the number of queries doesn't grow with the number of comments. Comments
	 * that aren't resolvable RSVPs are skipped.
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

		// One query for the meta of comments not cached yet; none when the comment query primed it.
		update_meta_cache( 'comment', $ids );

		// One query for every status and provider term.
		$slugs     = self::get_term_slugs( $ids );
		$registry  = Provider_Registry::get_instance();
		$providers = array();
		$states    = array();

		foreach ( $rsvps as $id => $comment ) {
			$provider_slug = self::get_provider_slug( $comment, $slugs[ $id ][ Provider::TAXONOMY ] ?? null );

			if ( null === $provider_slug ) {
				continue;
			}

			// Each provider is built once, however many RSVPs use it.
			$provider = $providers[ $provider_slug ] ??= $registry->get( $provider_slug );

			if ( null === $provider ) {
				continue; // @codeCoverageIgnore
			}

			$identity = self::get_identity_from_comment( $comment, $provider::get_identity_type() );

			if ( null === $identity ) {
				continue;
			}

			// All meta of the comment, straight from the cache.
			$meta   = get_comment_meta( $id );
			$status = Status::tryFrom( (string) ( $slugs[ $id ][ Status::TAXONOMY ] ?? '' ) ) ?? Status::NO_STATUS;

			$states[ $id ] = new State(
				new Data(
					$identity,
					$status,
					(int) ( $meta['gatherpress_rsvp_guests'][0] ?? 0 ),
					(bool) ( $meta['gatherpress_rsvp_anonymous'][0] ?? false ),
					$comment->comment_date
				),
				$provider,
				$comment
			);
		}

		return $states;
	}

	/**
	 * The query args for this storage's RSVPs: the event's, and the date's when kept per date.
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
	private function hydrate(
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

		$data = $this->hydrate_data( $comment, $identity );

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
	private function hydrate_data( WP_Comment $comment, Identity $identity ): Data {
		$timestamp  = $comment->comment_date;
		$comment_id = (int) $comment->comment_ID;
		$anonymous  = (bool) get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true );
		$guests     = (int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true );
		$status     = $this->get_status( $comment_id );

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
	 *               Reads who an anonymous RSVP belongs to as stored.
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
			Identity_Type::EXTERNAL_ID => get_comment_meta(
				(int) $comment->comment_ID,
				self::COMMENT_META_EXTERNAL_ID,
				true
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
	 * @since 0.35.0
	 *
	 * @param int $comment_id The comment ID of the RSVP response.
	 *
	 * @return Status The stored status, or Status::NO_STATUS when none is set.
	 */
	private function get_status( int $comment_id ): Status {
		$status = Status::tryFrom( (string) $this->get_value_from_object_terms( $comment_id, Status::TAXONOMY ) );

		if ( null === $status ) {
			$status = Status::NO_STATUS;
		}

		return $status;
	}

	/**
	 * Get a single term slug of a taxonomy for an object.
	 *
	 * @since 0.35.0
	 *
	 * @param int    $id       The object ID.
	 * @param string $taxonomy The taxonomy of the term.
	 *
	 * @return string|null The first term's slug, or null when the object has none.
	 */
	private function get_value_from_object_terms( int $id, string $taxonomy ): ?string {
		$terms = wp_get_object_terms( $id, $taxonomy );

		if ( ! empty( $terms ) && is_array( $terms ) ) {
			return $terms[0]->slug;
		}

		return null;
	}

	/**
	 * Get comment query args for an identity.
	 *
	 * @since 0.35.0
	 *
	 * @param Identity $identity The identity.
	 *
	 * @return array<array<int|string>|int|string> The comment query args.
	 */
	private function get_identity_query_args( Identity $identity ): array {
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
				// External identifiers are matched via comment meta.
				$args['comment_meta'][ self::COMMENT_META_EXTERNAL_ID ] = $identity->value;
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
				// External identifiers are stored as comment meta.
				$args['comment_meta'][ self::COMMENT_META_EXTERNAL_ID ] = $identity->value;
				break;
		}

		return $args;
	}

	/**
	 * Get the status and provider term slugs of many comments in one query.
	 *
	 * @since TBD
	 *
	 * @param int[] $comment_ids The comment IDs.
	 *
	 * @return array<int, array<string, string>> Slugs keyed by comment ID, then taxonomy.
	 */
	private static function get_term_slugs( array $comment_ids ): array {
		/**
		 *  The param all_with_object_id adds the object_id property.
		 *
		 * @var \WP_Error|array<int, \WP_Term&object{object_id: numeric-string|int}> $terms
		 */
		$terms = wp_get_object_terms(
			$comment_ids,
			array( Status::TAXONOMY, Provider::TAXONOMY ),
			array(
				'fields'                 => 'all_with_object_id',
				'update_term_meta_cache' => false, // Nothing here reads term meta.
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$slugs = array();

		foreach ( $terms as $term ) {
			// First term wins, matching get_value_from_object_terms().
			$slugs[ (int) $term->object_id ][ $term->taxonomy ] ??= $term->slug;
		}

		return $slugs;
	}

	/**
	 * Get the slug of the provider behind an RSVP comment.
	 *
	 * Prefers the stored provider term and falls back to the user or email
	 * provider, so RSVPs saved before provider terms existed still resolve.
	 * Resolves the same provider as `Provider_Registry::for_comment()`, from a
	 * term that was already loaded in bulk.
	 *
	 * @since TBD
	 *
	 * @param WP_Comment  $comment   The RSVP comment.
	 * @param string|null $term_slug The comment's provider term slug, if it has one.
	 *
	 * @return string|null The provider slug, or null when none can be resolved.
	 */
	private static function get_provider_slug( WP_Comment $comment, ?string $term_slug ): ?string {
		if ( $term_slug && Provider_Registry::get_instance()->is_registered( $term_slug ) ) {
			return $term_slug;
		}

		if ( $comment->user_id > 0 ) {
			return User::get_slug();
		}

		// As stored, since an anonymous RSVP's address is withheld from most viewers.
		$stored = Comment_Access::get_stored_comment( (int) $comment->comment_ID ) ?? $comment;

		return is_email( $stored->comment_author_email ) ? Email::get_slug() : null;
	}
}
