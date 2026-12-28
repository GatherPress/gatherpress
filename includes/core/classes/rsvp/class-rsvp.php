<?php
/**
 * Manages RSVP related functionality for events.
 *
 * This class is responsible for handling all operations related to RSVPs for events, including
 * retrieving RSVP information, saving RSVPs, checking attending limits, and more.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.27.0
 */

namespace GatherPress\Core\Rsvp;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Schedule_Notifier;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Response\Collection;
use GatherPress\Core\Rsvp\Response\Serializer;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Response\Data;
use GatherPress\Core\Rsvp\Response\Identity;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Intent;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Settings;
use GatherPress\Core\Settings\Roles;
use WP_Comment;
use WP_Post;

/**
 * Class Rsvp.
 *
 * Manages RSVP functionality for events, including response status tracking and limits.
 *
 * @since 0.34.0
 *
 * @phpstan-type RsvpRecord array{
 *     name: string,
 *     photo: string|null,
 *     profile: string|null,
 *     status: string,
 *     guests: int,
 *     anonymous: bool,
 *     timestamp: string,
 *     provider: string,
 *     identifier: int|string,
 *     role: string,
 *     comment_id: int,
 *     post_id: int,
 *     user_id: int,
 *     commentId: int,
 *     postId: int,
 *     userId: int
 * }
 * @phpstan-type RsvpSaveDefault array{
 *     comment_id: int,
 *     post_id: int,
 *     user_id: int,
 *     timestamp: string,
 *     status: string,
 *     guests: int,
 *     anonymous: int
 * }
 * @phpstan-type RsvpResponseGroup array{records: array<int, RsvpRecord>, count: int}
 */
final class Rsvp {

	/**
	 * Capability required to manage RSVPs.
	 *
	 * @since 0.34.0
	 * @var string
	 */
	public const CAPABILITY = 'moderate_comments';

	/**
	 * Comment type for RSVPs.
	 *
	 * @since 0.34.0
	 * @var string $COMMENT_TYPE
	 */
	public const COMMENT_TYPE = 'gatherpress_rsvp';

	/**
	 * Post type support that lets a post type take RSVPs.
	 *
	 * @since 0.36.0
	 * @var string
	 */
	public const SUPPORT = 'gatherpress-rsvp';

	/**
	 * The event meta key for how long before it starts an event, or each of its occurrences, opens for RSVPs.
	 *
	 * A value `Window_Offset` reads, such as `2*168` for 2 weeks. Empty or unset is open once published.
	 *
	 * @since TBD
	 * @var string
	 */
	public const OPENS_BEFORE_META = 'gatherpress_rsvp_opens_before';

	/**
	 * The event meta key for how long before it starts an event, or each of its occurrences, closes for RSVPs.
	 *
	 * A value `Window_Offset` reads, such as `2*24` for 2 days. 0 of any unit is when the event starts. Empty or
	 * unset is when it ends.
	 *
	 * @since TBD
	 * @var string
	 */
	public const CLOSES_BEFORE_META = 'gatherpress_rsvp_closes_before';

	/**
	 * Comment meta key flagging a response as anonymous.
	 *
	 * @since 0.35.1
	 * @var string
	 */
	public const ANONYMOUS_META_KEY = 'gatherpress_rsvp_anonymous';

	/**
	 * Default response for calling the save function.
	 *
	 * Public so code that saves through `locked()` can answer the same way
	 * when a lock is not granted.
	 *
	 * @since 0.35.0
	 * @since TBD    Public.
	 *
	 * @var RsvpSaveDefault
	 */
	public const DEFAULT_SAVE_RESPONSE = array(
		'comment_id' => 0,
		'post_id'    => 0,
		'user_id'    => 0,
		'timestamp'  => '0000-00-00 00:00:00',
		'status'     => 'no_status',
		'guests'     => 0,
		'anonymous'  => 0,
	);

	/**
	 * The maximum limit for attendees for this Event (including guests).
	 *
	 * @since 0.34.0
	 * @var int Represents the maximum number of attendees allowed for an event.
	 */
	protected int $capacity;

	/**
	 * The event post object associated with this RSVP instance.
	 *
	 * @since 0.34.0
	 * @var WP_Post|null Null when the instance wraps an invalid post ID.
	 */
	protected readonly ?WP_Post $post;

	/**
	 * Storage for RSVP Responses for this event.
	 *
	 * @var Storage
	 */
	protected readonly Storage $storage;

	/**
	 * Lock that serializes capacity changes for this event.
	 *
	 * @since 0.37.0
	 *
	 * @var Lock
	 */
	protected readonly Lock $lock;

	/**
	 * List of all RSVP providers.
	 *
	 * @var Provider[]
	 */
	protected readonly array $providers;

	/**
	 * The occurrence of a repeating event these RSVPs are for, or null for an event not kept per occurrence.
	 *
	 * @since TBD
	 *
	 * @var string|null
	 */
	protected readonly ?string $recurrence_id;

	/**
	 * Whether an organizer makes these RSVPs, so neither the RSVP window nor a moderator's removal holds them back.
	 *
	 * @since TBD
	 *
	 * @var bool
	 */
	private bool $is_organizer = false;

	/**
	 * Whether a save may only change an RSVP that exists, not add one.
	 *
	 * @since TBD
	 *
	 * @var bool
	 */
	private bool $is_change_only = false;

	/**
	 * Whether a removal saved through these RSVPs keeps the person from RSVPing again.
	 *
	 * @since TBD
	 *
	 * @var bool
	 */
	private bool $blocks = false;

	/**
	 * The occurrence itself, looked up on first use. False until then.
	 *
	 * @since TBD
	 *
	 * @var Occurrence|null|false
	 */
	private Occurrence|null|false $occurrence = false;

	/**
	 * Request based cache for whether the attending limit is reached.
	 *
	 * @var boolean
	 */
	protected $attending_limit_reached = false;

	/**
	 *
	 * Rsvp Constructor.
	 *
	 * Initializes an RSVP instance for a specific event.
	 *
	 * For a repeating event, the RSVPs are one occurrence's: the one asked for, or
	 * else the occurrence being shown, which is an occurrence page's or a list row's, or
	 * the event's first occurrence.
	 *
	 * @since 0.34.0
	 * @since TBD    Takes the occurrence of a repeating event.
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string|null $recurrence_id The occurrence's recurrence ID, for a repeating event.
	 */
	public function __construct( int $post_id, ?string $recurrence_id = null ) {
		$this->recurrence_id = Occurrence_Link::get_instance()->resolve( $post_id, $recurrence_id );
		$this->post          = get_post( $post_id );
		$this->storage       = new Storage( $post_id, $this->recurrence_id );
		$this->lock          = new Lock( $post_id );
		$this->capacity      = (int) $this->occurrence_meta( 'gatherpress_capacity' );
		$this->providers     = Provider_Registry::get_instance()->get_all();
	}

	/**
	 * The occurrence of a repeating event these RSVPs are for.
	 *
	 * @since TBD
	 *
	 * @return string|null The recurrence ID, or null for an event whose RSVPs aren't kept per occurrence.
	 */
	public function recurrence_id(): ?string {
		return $this->recurrence_id;
	}

	/**
	 * Whether these RSVPs have an occurrence they can be kept for.
	 *
	 * True for an event not kept per occurrence, or an occurrence only one moment has.
	 * Imported rules can give two moments one ID, and RSVPs to it would
	 * share a roster, so none are read or written for it.
	 *
	 * @since TBD
	 *
	 * @return bool True when the occurrence names one moment.
	 */
	public function has_occurrence(): bool {
		return $this->storage->has_occurrence();
	}

	/**
	 * Checks whether a comment ID or object is an RSVP comment.
	 *
	 * @since 0.36.0
	 *
	 * @param int|WP_Comment $comment Comment ID or comment object.
	 *
	 * @return bool True if the comment exists and has the RSVP comment type, false otherwise.
	 */
	public static function is_comment_type( int|WP_Comment $comment ): bool {
		// Only resolve IDs: passing an object back through get_comment() would
		// re-fire the get_comment filter these callers run from and recurse.
		// get_comment( 0 ) also falls back to the global comment, so guard that.
		if ( ! $comment instanceof WP_Comment ) {
			$comment = $comment > 0 ? get_comment( $comment ) : null;
		}

		return $comment instanceof WP_Comment && self::COMMENT_TYPE === $comment->comment_type;
	}

	/**
	 * Get RSVP information for a user and an event.
	 *
	 * This method retrieves RSVP information for a specific user and event, including the RSVP entry's ID,
	 * associated post ID, user ID, timestamp, RSVP status ('attending', 'not_attending', or 'waiting_list'),
	 * and the number of guests accompanying the user. If no RSVP information is found for the user and event,
	 * default values are provided.
	 *
	 * @since 0.34.0
	 *
	 * @param mixed $identifier The identifier of the RSVP.
	 *
	 * @return RsvpRecord|null An array containing RSVP information.
	 */
	public function get( $identifier ): array|null {
		$identity = $this->resolve_identity( $identifier );

		if ( null === $identity ) {
			return null;
		}

		$provider = $this->resolve_provider( $identity );
		$state    = $this->storage->get( $identity, $provider );

		return $state ? Serializer::to_array( $state ) : null;
	}

	/**
	 * Get RSVP information for a user and an event.
	 *
	 * @since 0.34.0
	 *
	 * @param mixed $identifier The identifier of the RSVP.
	 *
	 * @return State|null An array containing RSVP information.
	 */
	public function find( $identifier ): State|null {
		$identity = $this->resolve_identity( $identifier );

		if ( null === $identity ) {
			return null;
		}

		$provider = $this->resolve_provider( $identity );
		$state    = $this->storage->get( $identity, $provider );

		return $state;
	}

	/**
	 * Writes an explicit enabled value on first save, based on the active RSVP mode.
	 *
	 * Ensures that programmatically created events (e.g. via WP-CLI or imports)
	 * carry predictable meta regardless of which mode was active at creation time:
	 * - `enabled`: writes meta = 1 so switching to a per-event mode later is safe.
	 * - `per_event_enabled`: writes meta = 1 (default-on intent).
	 * - `per_event_disabled`: writes meta = 0 (default-off intent).
	 * - `disabled`: no meta is written.
	 *
	 * @since 0.34.0
	 * @since TBD    Tells unset meta from its registered default.
	 *
	 * @return void
	 */
	public function initialize_enabled(): void {
		$post_id   = $this->post->ID ?? 0;
		$rsvp_mode = Settings::get_instance()->get( 'rsvp_mode' );

		if ( 'disabled' === $rsvp_mode ) {
			return;
		}

		if ( ! post_type_supports( (string) get_post_type( $post_id ), self::SUPPORT ) ) {
			return;
		}

		// Only write if meta has never been explicitly set. Its registered default hides that from get_post_meta().
		if ( metadata_exists( 'post', $post_id, 'gatherpress_enable_rsvp' ) ) {
			return;
		}

		$default_value = ( 'per_event_disabled' === $rsvp_mode ) ? 0 : 1;
		update_post_meta( $post_id, 'gatherpress_enable_rsvp', $default_value );
	}

	/**
	 * Saves a user's RSVP status for an event.
	 *
	 * Allows assigning one of the specified RSVP statuses to a user for an event. The user can be marked
	 * as 'attending', 'not_attending', or placed on a 'waiting_list'. Additionally, users can specify
	 * the number of guests they plan to bring along and whether their RSVP should be considered anonymous.
	 * This method updates the database accordingly to reflect the new RSVP status.
	 *
	 * @since 0.34.0
	 * @since TBD    Takes null for the anonymity, to keep what is saved.
	 *
	 * @param int|string $identifier      Identifier of the person whose RSVP status is being updated.
	 * @param string     $status          The new RSVP status for the user. Acceptable values are 'attending',
	 *                                    'not_attending', or 'waiting_list'.
	 * @param int|null   $anonymous       Optional. Whether the RSVP is to be marked as anonymous.
	 *                                    Accepts 1 for true (anonymous), 0 for false (not anonymous), and null to
	 *                                    keep what the person chose, as saved once the lock is held. Default 0.
	 * @param int        $guests          Optional. The number of guests the user plans to bring along. Default 0.
	 *
	 * @return RsvpRecord|RsvpSaveDefault Associative array containing the event ID ('post_id'),
	 *                                    user ID ('user_id'), RSVP timestamp ('timestamp'), RSVP status ('status'),
	 *                                    number of guests ('guests'), and anonymity flag ('anonymous'). Returns a
	 *                                    default array with 'post_id' and 'user_id' set to 0, 'timestamp' to
	 *                                    '0000-00-00 00:00:00', 'status' to 'no_status', 'guests' to 0, and
	 *                                    'anonymous' to 0 if the post ID or user identifier is not valid, or if the
	 *                                    status is not one of the acceptable values. If the attending limit is
	 *                                    reached, 'status' may be automatically set to 'waiting_list', and 'guests'
	 *                                    to 0, depending on the context.
	 */
	public function save(
		mixed $identifier,
		string $status,
		?int $anonymous = 0,
		int $guests = 0,
	): array {
		$identity = $this->resolve_identity( $identifier );

		if ( null === $identity ) {
			return self::DEFAULT_SAVE_RESPONSE;
		}

		$provider = $this->resolve_provider( $identity );

		// No provider handles this identity type, so there is no response to record.
		if ( null === $provider ) {
			return self::DEFAULT_SAVE_RESPONSE;
		}

		$status = Status::try_from( $status );
		$data   = new Data( $identity, $status, $guests, (bool) $anonymous );
		$intent = new Intent( $data, $provider, null === $anonymous );
		$state  = $this->process( $intent );
		$post   = $this->post;

		if ( null === $state || null === $post ) {
			return self::DEFAULT_SAVE_RESPONSE;
		}

		Cache::delete( $post->ID );

		return Serializer::to_array( $state );
	}

	/**
	 * Process an RSVP request.
	 *
	 * The intent passes through the event's business rules before it is
	 * saved, so the stored response can differ from the one requested. The
	 * guest count is capped at the event's guest limit, an attending request
	 * moves to the waiting list once the event is full. A request to be
	 * anonymous is refused, and nothing is saved, when the event does not allow
	 * anonymous RSVPs, since saving it would publish a name the responder wanted
	 * hidden. Someone who is anonymous already stays anonymous there. An intent
	 * that keeps the anonymity takes the one saved once the lock is held, and
	 * is never refused for it.
	 *
	 * An RSVP to an occurrence of a repeating event first waits out any schedule
	 * change, taking the schedule's lock before the RSVP lock, the order of
	 * every path that takes both, and then takes its occurrence as the change left
	 * it. So a change can't move the occurrence between the RSVP's check and its save.
	 *
	 * @since 0.35.0
	 * @since TBD    Waits out a schedule change for an occurrence of a repeating event, and follows its occurrence.
	 * @since TBD    Asks whether RSVP is enabled once the lock is held.
	 * @since TBD    Refuses an anonymous RSVP the event does not allow, rather than saving it with the name.
	 *
	 * @param Intent $intent The RSVP response/intent to save.
	 *
	 * @return State|null
	 */
	public function process( Intent $intent ): State|null {
		$post_id = $this->post->ID ?? 0;

		// Without a valid event there is nothing to respond to.
		if ( 1 > $post_id ) {
			return null;
		}

		// RSVP disabled for the event or occurrence gives no response, asked of the occurrence as a schedule change
		// left it. The count the business rules read must not change before the save.
		$state = $this->locked(
			static fn( self $rsvp ): ?State => $rsvp->is_enabled() ? $rsvp->process_locked( $intent ) : null
		);

		return $state instanceof State ? $state : null;
	}

	/**
	 * Run a callback while holding the locks a save to these RSVPs takes.
	 *
	 * For an occurrence of a repeating event that is the schedule's lock and then
	 * the RSVP lock, the order every path that takes both uses; otherwise the
	 * RSVP lock. A save inside the callback takes them again without waiting,
	 * since a lock is re-entrant. So work that has to go together with a
	 * save, such as deciding whether to make it, can't interleave with
	 * another save to the event.
	 *
	 * The callback is handed the RSVPs to work with. For an occurrence that is a
	 * fresh object for the occurrence as a schedule change left it, since the
	 * change can move it while this waits for the lock.
	 *
	 * @since TBD
	 *
	 * @template T
	 *
	 * @param callable(self): T $callback The code to run, given the RSVPs to work with.
	 *
	 * @return T|null The callback's return value, or null when a lock is not granted.
	 */
	public function locked( callable $callback ): mixed {
		if ( null === $this->recurrence_id ) {
			return $this->lock->run( fn(): mixed => $callback( $this ) );
		}

		$post_id = (int) ( $this->post->ID ?? 0 );

		return ( new Lock( $post_id, 'rules' ) )->run(
			function () use ( $callback, $post_id ): mixed {
				// Read from the database, not this request's meta cache, which can predate a change.
				wp_cache_delete( $post_id, 'post_meta' );

				$recurrence_id = Occurrence_Link::get_instance()->current_id( $post_id, (string) $this->recurrence_id );
				$rsvp          = new self( $post_id, $recurrence_id );

				$rsvp->is_organizer   = $this->is_organizer;
				$rsvp->is_change_only = $this->is_change_only;
				$rsvp->blocks         = $this->blocks;

				return $rsvp->lock->run( fn(): mixed => $callback( $rsvp ) );
			}
		);
	}

	/**
	 * Process an RSVP request while holding the event's lock.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the capacity again once the lock is held.
	 * @since TBD    Protected, so it can be called on the RSVPs `locked()` hands over.
	 * @since TBD    Refuses a new response before RSVPs open and after they close.
	 * @since TBD    Moves the waiting list up after a removal too, when `Waiting_List::can_fill()` allows it.
	 * @since TBD    Refuses an anonymous response the event does not allow.
	 * @since TBD    Reads the current response past this request's cache, and keeps its anonymity when asked to.
	 * @since TBD    Leaves an attendee who changes their RSVP out of the email that its removed occurrence is back.
	 * @since TBD    Refuses someone whose RSVP a moderator took off the list, unless an organizer makes the save.
	 *               An organizer's save brings that RSVP back, and a blocking removal sends the RSVP to the trash.
	 *
	 * @param Intent $intent The RSVP response/intent to save.
	 *
	 * @return State|null
	 */
	protected function process_locked( Intent $intent ): ?State {
		$post_id = $this->post->ID ?? 0;

		// The capacity as saved now, not as read before waiting for the lock.
		$this->capacity = $this->fresh_capacity();

		// The current/prior response, also as saved now, so a name its owner hid meanwhile stays hidden.
		$current_response = $this->get_current_response( $intent );

		// Only an organizer brings back someone a moderator took off the list.
		if ( false === $current_response ) {
			return null;
		}

		$intent = $intent->settle_anonymity( $current_response );

		// Read once, so RSVPs that close meanwhile don't take the guests of a response let in.
		$window_state = $this->holding_state();

		$anonymity = new Anonymity( $this );

		// Before RSVPs open, and once they close, only someone who already has a place can change it.
		// Someone who asked to be anonymous must not have their name published instead, and an RSVP removed
		// meanwhile isn't added again by someone who may only change it.
		if (
			( $this->is_change_only && null === $current_response )
			|| ( '' !== $window_state && ! $this->has_place( $current_response ) )
			|| ( $intent->data->anonymous && $anonymity->is_refused( $current_response, $intent->data->status ) )
		) {
			return null;
		}

		// Apply business logic for RSVP requests.
		$intent = $this->constrain_rsvp_intent( $intent, $current_response, $window_state );

		// Persist RSVP comment: Create new RSVP-comment, Update existing one, or delete on invalid status.
		$state = $this->storage->save(
			$intent,
			$current_response ? (int) $current_response->comment->comment_ID : null,
			$this->blocks
		);

		// Here rather than in `Storage`, since a promotion off the waiting list isn't the attendee's own change.
		if ( $current_response && ! $this->is_organizer && $state instanceof State ) {
			Schedule_Notifier::get_instance()->forget_returned( (int) $state->comment->comment_ID );
		}

		// The next request to take the lock counts from the saved responses.
		Cache::delete( $post_id );

		// False when the save failed. A removal answers true, and frees its place like any other change.
		// A draft or an ended event keeps its waiting list, so no one is told they are attending it.
		if (
			false !== $state
			&& ! $this->attending_limit_reached
			&& Waiting_List::get_instance()->can_fill( $post_id, $this->recurrence_id )
		) {
			$this->check_waiting_list();
		}

		return is_bool( $state ) ? null : $state;
	}

	/**
	 * Promote pending RSVPs from the waiting list to attending up to the attendance limit.
	 *
	 * @since 0.34.0
	 * @since TBD    Takes what to run when another request holds the lock.
	 * @since TBD    Moves no one up unless the event is published or private.
	 *
	 * @param callable|null $when_busy Optional. Runs instead when the lock can't be had, such as to try again later.
	 *
	 * @return int Number of RSVPs promoted from the waiting list.
	 */
	public function check_waiting_list( ?callable $when_busy = null ): int {
		// The free spots must not change while they are filled.
		return (int) $this->lock->run( fn(): int => $this->promote_waiting_list(), $when_busy );
	}

	/**
	 * Promote pending RSVPs from the waiting list while holding the event's lock.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the RSVPs again once the lock is held.
	 *
	 * @return int Number of RSVPs promoted from the waiting list.
	 */
	private function promote_waiting_list(): int {
		// Another request may have changed the capacity since this one read it.
		$this->capacity = $this->fresh_capacity();

		// Someone waiting may have left or changed their guests meanwhile.
		$this->storage->forget_cached();

		$states    = $this->storage->all();
		$responses = new Collection( $states );
		$post_id   = $this->post instanceof WP_Post ? $this->post->ID : 0;

		// Quit if no one is waiting, or if the event was unpublished or canceled while this waited for the lock.
		if ( ! $responses->has_waiting_list() || ! $this->fresh_has_open_status() || $this->fresh_is_canceled() ) {
			return 0;
		}

		$waiting_list = $responses->waiting_list();

		// Without an attendance limit, everyone waiting fits.
		$remaining_spots = 0 === $this->capacity ? PHP_INT_MAX : $this->capacity - $this->count_attendees();

		// No free spots left.
		if ( $remaining_spots <= 0 ) {
			return 0;
		}

		// If there is room, promote as many as possible. Promotion is keyed
		// by comment ID via the storage, so Open RSVP attendees (userId 0)
		// promote correctly — the identifier resolution develop needed for
		// #1771 does not apply to this design.
		$promoted_count = 0;

		// Walk the queue itself rather than counting off free spots: the two are
		// different quantities, and indexing the list by the spot count either
		// ran off the end of a short queue or stopped before a long one had
		// filled the room.
		foreach ( $waiting_list as $state ) {
			if ( $remaining_spots <= 0 ) {
				break;
			}

			// A party larger than the free spots keeps its place for the next opening.
			if ( $state->get_attendee_count() > $remaining_spots ) {
				continue;
			}

			// Null when a moderator took the RSVP off the list meanwhile, so its spot goes to the next in line.
			$state = $this->storage->promote( $state );

			if ( $state instanceof State ) {
				++$promoted_count;
				$remaining_spots -= $state->get_attendee_count();

				/**
				 * Fires after an RSVP moves off the waiting list to attending.
				 *
				 * Lets a site act on the freed spot, for example to tell the
				 * attendee. GatherPress queues a confirmation email here.
				 *
				 * @since 0.37.0
				 *
				 * @param int   $post_id Event post ID.
				 * @param State $state   The promoted RSVP.
				 */
				do_action( 'gatherpress_rsvp_waiting_list_promoted', $post_id, $state );
			}
		}

		Cache::delete( $post_id );

		return $promoted_count;
	}

	/**
	 * Moves an approved, attending RSVP to the waiting list when it puts the event over capacity.
	 *
	 * An RSVP that waits for approval does not count toward capacity, so the
	 * event may have filled up by the time it is approved. A pending RSVP is
	 * left alone until then.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the capacity under the lock only, so one set while the approval waits counts.
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return bool True when the RSVP moved to the waiting list.
	 */
	public function enforce_capacity( int $comment_id ): bool {
		if ( '1' !== (string) get_comment( $comment_id )?->comment_approved ) {
			return false;
		}

		// Two approvals at once must not both read a count that includes the other.
		return (bool) $this->lock->run(
			fn(): bool => $this->enforce_capacity_locked( $comment_id ),
			// Without a limit, nothing waits.
			fn(): bool => 0 !== $this->fresh_capacity() && $this->fall_back_to_waiting_list( $comment_id )
		);
	}

	/**
	 * Moves an attending RSVP to the waiting list when its capacity check cannot run, then fills any free spot.
	 *
	 * A draft fills its spots once it is published instead. An ended event still
	 * fills them here, since nothing does later. The first in line moves up,
	 * who may not be the RSVP moved here.
	 *
	 * @since 0.37.0
	 * @since TBD    Leaves the spots of a draft for when it is published.
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return bool True when the RSVP moved to the waiting list.
	 */
	private function fall_back_to_waiting_list( int $comment_id ): bool {
		$moved = $this->move_to_waiting_list( $comment_id );

		// Another request may have left a spot open at the same time.
		if ( Waiting_List::get_instance()->has_open_status( $this->post->ID ?? 0 ) ) {
			$this->check_waiting_list();
		}

		return $moved;
	}

	/**
	 * Moves an attending RSVP to the waiting list.
	 *
	 * Also used when the attendee count cannot be checked safely: the waiting
	 * list never overbooks the event, and the next promotion fills any free spot.
	 *
	 * @since 0.37.0
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return bool True when the RSVP moved to the waiting list.
	 */
	private function move_to_waiting_list( int $comment_id ): bool {
		if ( ! is_object_in_term( $comment_id, Status::TAXONOMY, Status::ATTENDING->value ) ) {
			return false;
		}

		wp_set_object_terms( $comment_id, Status::WAITING_LIST->value, Status::TAXONOMY );
		Cache::delete( $this->post->ID ?? 0 );

		return true;
	}

	/**
	 * Moves an attending RSVP to the waiting list while holding the event's lock.
	 *
	 * @since 0.37.0
	 * @since TBD    Reads the capacity and the RSVPs again once the lock is held.
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return bool True when the RSVP moved to the waiting list.
	 */
	private function enforce_capacity_locked( int $comment_id ): bool {
		// The capacity as saved now, not as read before waiting for the lock.
		$this->capacity = $this->fresh_capacity();

		// Without a limit, everyone fits.
		if ( 0 === $this->capacity ) {
			return false;
		}

		$this->storage->forget_cached();

		return is_object_in_term( $comment_id, Status::TAXONOMY, Status::ATTENDING->value )
			&& $this->count_attendees() > $this->capacity
			&& $this->move_to_waiting_list( $comment_id );
	}

	/**
	 * Counts the people attending the event, guests included.
	 *
	 * Counted from the comments themselves, so an RSVP that storage can't
	 * hydrate still takes its spot.
	 *
	 * @since 0.37.0
	 * @since TBD    Counts one occurrence's attendees for a repeating event.
	 *
	 * @return int The number of people attending.
	 */
	private function count_attendees(): int {
		$args = array(
			'post_id'   => $this->post->ID ?? 0,
			'status'    => 'approve',
			'fields'    => 'ids',
			'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => Status::TAXONOMY,
					'field'    => 'slug',
					'terms'    => Status::ATTENDING->value,
				),
			),
		);

		if ( null !== $this->recurrence_id ) {
			$args[ Occurrence_Link::QUERY_VAR ] = $this->recurrence_id;
		}

		$attending = Query::get_instance()->get_rsvps( $args );
		$count     = 0;

		foreach ( $attending as $id ) {
			// A negative count saved by an earlier version must not free up spots.
			$count += 1 + max( 0, (int) get_comment_meta( (int) $id, 'gatherpress_rsvp_guests', true ) );
		}

		return $count;
	}

	/**
	 * Determines whether RSVP is enabled for this event.
	 *
	 * A post type that does not declare `gatherpress-rsvp` never has RSVP
	 * enabled, whatever the mode or the meta say. Beyond that: false when the
	 * sitewide mode is `disabled`, true when the mode is `enabled` (every event
	 * has RSVP). In per-event modes (`per_event_enabled` or
	 * `per_event_disabled`), the `gatherpress_enable_rsvp` post meta is
	 * consulted. An unset meta (empty string) falls back to the mode default:
	 * `per_event_enabled` defaults to enabled, `per_event_disabled` defaults
	 * to disabled.
	 *
	 * An occurrence of a repeating event at or past the occurrence index's horizon never
	 * has RSVP enabled, unless it is the series' first. The index holds no
	 * occurrence for it yet, so it opens for RSVPs once the horizon reaches it.
	 *
	 * @since 0.35.0
	 * @since TBD    Tells unset meta from its registered default, and reads an occurrence's own. False for an
	 *               occurrence of a repeating event at or past the occurrence index's horizon, other than the series'
	 *               first.
	 *
	 * @return bool True if RSVP is enabled for this event, false otherwise.
	 */
	public function is_enabled(): bool {
		$post_id   = $this->post->ID ?? 0;
		$rsvp_mode = Settings::get_instance()->get( 'rsvp_mode' );

		// An occurrence past the occurrence index's horizon has no occurrence yet, so there is nothing to respond to.
		if (
			'disabled' === $rsvp_mode
			|| ! post_type_supports( (string) get_post_type( $post_id ), self::SUPPORT )
			|| $this->is_past_horizon()
		) {
			return false;
		}

		if ( ! in_array( $rsvp_mode, array( 'per_event_enabled', 'per_event_disabled' ), true ) ) {
			return true;
		}

		// Unset meta falls back to the mode default. Its registered default would otherwise read as enabled.
		if ( ! $this->occurrence_meta_exists( 'gatherpress_enable_rsvp' ) ) {
			return 'per_event_enabled' === $rsvp_mode;
		}

		return '0' !== (string) $this->occurrence_meta( 'gatherpress_enable_rsvp' );
	}

	/**
	 * Determines whether Open RSVP (email/token, non-logged-in) is enabled for this event.
	 *
	 * Returns false immediately if the sitewide `enable_open_rsvp` setting is off.
	 * When sitewide is on, consults the per-event `gatherpress_enable_open_rsvp` post meta.
	 * An unset meta is treated as enabled (the default).
	 *
	 * @since 0.35.0
	 * @since TBD    Tells unset meta from its registered default, and reads an occurrence's own.
	 *
	 * @return bool True if Open RSVP is enabled for this event, false otherwise.
	 */
	public function allows_open_rsvp(): bool {
		// Sitewide gate: if open RSVP is globally disabled, always return false.
		if ( ! Settings::get_instance()->get( 'enable_open_rsvp' ) ) {
			return false;
		}

		// Not explicitly set defaults to enabled. Its registered default hides that from get_post_meta().
		if ( ! $this->occurrence_meta_exists( 'gatherpress_enable_open_rsvp' ) ) {
			return true;
		}

		// Per-event override; stored as integer (1 = enabled, 0 = disabled).
		return '0' !== (string) $this->occurrence_meta( 'gatherpress_enable_open_rsvp' );
	}

	/**
	 * Check if the attending limit has been reached for an event.
	 *
	 * This method determines whether the maximum response limit for the 'attending' status
	 * has been reached for the event. It checks the current number of 'attending' responses
	 * and compares it to the defined limit. It considers both the current response status
	 * and the number of guests associated with that response.
	 *
	 * @since 0.34.0
	 *
	 * @param State|null $current_response The current response data including status and number of guests.
	 *                                     Expected to have keys 'status' and 'guests', where 'status' is a
	 *                                     string indicating the current response status (e.g., 'attending'),
	 *                                     and 'guests' is an integer representing the number of guests.
	 * @param int        $guests           The number of additional guests to consider in the limit calculation.
	 *                                     Defaults to 0. This is used to adjust the total count based on any new
	 *                                     guests being added as part of the current operation.
	 * @return bool True if the 'attending' limit has been reached, false otherwise.
	 */
	public function attending_limit_reached( ?State $current_response, int $guests = 0 ): bool {
		// Without a limit there is no need to read everyone's responses.
		if ( empty( $this->capacity ) ) {
			return false;
		}

		$responses  = $this->responses();
		$user_count = 1;

		// If the user record was previously attending adjust numbers to figure out new limit.
		if ( $current_response && Status::ATTENDING === $current_response->data->status ) {
			$guests    -= $current_response->data->guests;
			$user_count = 0;
		}

		return (
			! empty( $responses['attending'] ) &&
			intval( $responses['attending']['count'] ) + $user_count + $guests > $this->capacity
		);
	}

	/**
	 * Get all responses for an event.
	 *
	 * This method retrieves and organizes information about responses for the event.
	 * It provides an array with response details grouped by RSVP status ('attending', 'not_attending', 'waiting_list'),
	 * along with counts and additional response data.
	 *
	 * @since 0.34.0
	 * @since TBD    Returns one occurrence's responses for a repeating event.
	 *
	 * @return array<string, RsvpResponseGroup> Response records and counts keyed by 'all' and each RSVP status.
	 */
	public function responses(): array {
		$post_id = $this->post->ID ?? 0;

		// Serialized records vary by capability but the cache key does not, so
		// only the public variant is cached; privileged viewers compute fresh.
		// An unresolved event has no cache key of its own, so it computes fresh too.
		$can_use_cache = 0 < $post_id && ! current_user_can( self::CAPABILITY ) && $this->has_occurrence();

		// Read before the RSVPs, so a value built while they change isn't kept.
		$generation = $can_use_cache ? Cache::generation( $post_id ) : '';

		if ( $can_use_cache ) {
			$cached = Cache::get( $post_id, (string) $this->recurrence_id );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$retval = array(
			'all' => array(
				'records' => array(),
				'count'   => 0,
			),
		);

		$states   = $this->storage->all();
		$statuses = Status::values();

		foreach ( $statuses as $status ) {
			$retval[ $status ] = array(
				'records' => array(),
				'count'   => 0,
			);
		}

		$total_guests = 0;
		$records      = array();

		foreach ( $states as $state ) {
			$records[]     = Serializer::to_array( $state );
			$total_guests += $state->data->guests;
		}

		usort( $records, array( $this, 'sort_by_role' ) );

		$retval['all']['records'] = $records;
		$retval['all']['count']   = count( $records ) + $total_guests;

		foreach ( $statuses as $status ) {
			$status_records = array_values(
				array_filter(
					$records,
					static fn( array $record ) => $record['status'] === $status
				)
			);

			$guest_count = array_sum(
				array_map(
					static fn( array $record ) => (int) $record['guests'],
					$status_records
				)
			);

			$retval[ $status ]['records'] = $status_records;
			$retval[ $status ]['count']   = count( $status_records ) + $guest_count;
		}

		if ( $can_use_cache ) {
			Cache::set( $post_id, $retval, (string) $this->recurrence_id, $generation );
		}

		return $retval;
	}

	/**
	 * Sort responses by their role.
	 *
	 * This method compares two responses based on their user roles and returns
	 * an integer (-1, 0, or 1) to determine their order in the sorted list.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, mixed> $first  The first response to compare in the sort.
	 * @param array<string, mixed> $second The second response to compare in the sort.
	 * @phpstan-param RsvpRecord $first
	 * @phpstan-param RsvpRecord $second
	 *
	 * @return int An integer indicating the sorting order:
	 *             -1 if $first should come before $second,
	 *              0 if they have the same sorting order,
	 *              1 if $first should come after $second.
	 */
	public function sort_by_role( array $first, array $second ): int {
		$roles       = array_values(
			array_map(
				static function ( $role ) {
					return $role['labels']['singular_name'];
				},
				Roles::get_instance()->get_user_roles()
			)
		);
		$roles[]     = __( 'Member', 'gatherpress' );
		$first_role  = array_search( $first['role'], $roles, true );
		$second_role = array_search( $second['role'], $roles, true );

		return ( $first_role > $second_role ) ? 1 : -1;
	}

	/**
	 * Sort responses by their RSVP timestamp.
	 *
	 * This method compares two responses based on their RSVP timestamps and is used to sort responses
	 * from the waiting list, with the earliest timestamp responses appearing first.
	 *
	 * @since 0.34.0
	 *
	 * @param array<string, mixed> $first  First response to compare in the sort.
	 * @param array<string, mixed> $second Second response to compare in the sort.
	 * @phpstan-param RsvpRecord $first
	 * @phpstan-param RsvpRecord $second
	 *
	 * @return int Returns a negative number if the first response's timestamp is earlier,
	 *             a positive number if the second response's timestamp is earlier,
	 *             or 0 if both are equal.
	 */
	public function sort_by_timestamp( array $first, array $second ): int {
		return strtotime( $first['timestamp'] ) <=> strtotime( $second['timestamp'] );
	}

	/**
	 * Applies business rules to a request.
	 *
	 * Caps guests at the guest limit, moves a new attending request to the
	 * waiting list when the event is full, and keeps the anonymity someone
	 * has when the event does not allow anonymous RSVPs.
	 *
	 * @since TBD Checks the capacity with the guests the guest limit allows.
	 * @since TBD Keeps an anonymous attendee anonymous once the event stops allowing it.
	 *
	 * @param Intent $intent            The new RSVP intent.
	 * @param State  $current_response  The prior/current RSVP state.
	 * @param string $window_state      What `holding_state()` gives.
	 *
	 * @return Intent
	 */
	private function constrain_rsvp_intent( Intent $intent, ?State $current_response, string $window_state ): Intent {
		$guest_limit = $this->guest_limit( $current_response, $window_state );

		$guests    = $intent->data->guests;
		$anonymous = $intent->data->anonymous;
		$status    = $intent->data->status;

		if ( $guest_limit < $guests ) {
			$guests = $guest_limit;
		}

		$anonymous = ( new Anonymity( $this ) )->constrain( $anonymous, $current_response );

		// Constrain based on prior/current response.
		$limit_reached = $this->attending_limit_reached( $current_response, $guests );

		$this->attending_limit_reached = $limit_reached;

		if ( $current_response && Status::ATTENDING === $intent->data->status && $limit_reached ) {
			$guests = $current_response->data->guests;
		}

		// A first-time RSVP has no prior response, which counts as "not attending".
		$old_status_is_not_attending = null === $current_response
			|| Status::ATTENDING !== $current_response->data->status;

		$desired_status_is_attending_or_waiting_list =
			in_array( $intent->data->status, array( Status::ATTENDING, Status::WAITING_LIST ), true );

		if (
			$old_status_is_not_attending &&
			$desired_status_is_attending_or_waiting_list &&
			$limit_reached
		) {
			$status = Status::WAITING_LIST;
		}

		if ( Status::WAITING_LIST === $intent->data->status ) {
			$guests = 0;
		}

		return new Intent(
			new Data(
				$intent->data->identity,
				$status,
				$guests,
				$anonymous,
				$intent->data->timestamp
			),
			$intent->provider
		);
	}

	/**
	 * Resolve identity.
	 *
	 * Only legacy functions should use this.
	 *
	 * @param string|int $identifier The Identifier.
	 *
	 * @return Identity|null
	 */
	private function resolve_identity( int|string $identifier ): ?Identity {
		if ( is_string( $identifier ) && is_email( $identifier ) ) {
			return new Identity( Identity_Type::EMAIL, $identifier );
		}

		if ( is_int( $identifier ) && get_user_by( 'id', $identifier ) ) {
			return new Identity( Identity_Type::WP_USER_ID, $identifier );
		}

		return null;
	}

	/**
	 * Resolve provider.
	 *
	 * Only legacy functions should use this.
	 *
	 * @param Identity $identity The identity.
	 *
	 * @return Provider|null
	 */
	private function resolve_provider( Identity $identity ): ?Provider {
		if ( Identity_Type::WP_USER_ID === $identity->type ) {
			return $this->providers['user'];
		}

		if ( Identity_Type::EMAIL === $identity->type ) {
			return $this->providers['email'];
		}

		return null;
	}

	/**
	 * The capacity as saved now, the occurrence's own or the event's, read past any cached meta.
	 *
	 * @since TBD
	 *
	 * @return int The capacity.
	 */
	private function fresh_capacity(): int {
		$post_id = $this->post->ID ?? 0;

		wp_cache_delete( $post_id, 'post_meta' );

		if ( null !== $this->recurrence_id ) {
			wp_cache_delete( $post_id, Occurrence_Overrides::CACHE_GROUP );

			$override = Occurrence_Overrides::get_instance()->find( $post_id, $this->recurrence_id );

			if ( $override ) {
				wp_cache_delete( $override->ID, 'post_meta' );
			}
		}

		return (int) $this->occurrence_meta( 'gatherpress_capacity' );
	}

	/**
	 * Whether the event's status lets it fill its waiting list, as saved now.
	 *
	 * Another request may have switched it to a draft while this one waited
	 * for the lock, so the cached post is not enough.
	 *
	 * @since TBD
	 *
	 * @return bool True for a published or private event that takes RSVPs.
	 */
	private function fresh_has_open_status(): bool {
		// WordPress reads the current post for an ID of 0, so a missing event would get that post's status.
		if ( ! $this->post instanceof WP_Post ) {
			return false;
		}

		wp_cache_delete( $this->post->ID, 'posts' );

		return Waiting_List::get_instance()->has_open_status( $this->post->ID );
	}

	/**
	 * Whether the event is canceled as saved now, on these RSVPs' occurrence, read past any cached status.
	 *
	 * Call it after `fresh_capacity()`, which forgets the cached overrides and their meta.
	 *
	 * @since TBD
	 *
	 * @return bool True when the occurrence or the whole event is canceled.
	 */
	private function fresh_is_canceled(): bool {
		$post_id  = $this->post->ID ?? 0;
		$override = null === $this->recurrence_id
			? null
			: Occurrence_Overrides::get_instance()->find( $post_id, $this->recurrence_id );

		if ( $override ) {
			// Only a published override counts, so its post status is read again too.
			wp_cache_delete( $override->ID, 'posts' );
		}

		foreach ( array_filter( array( $post_id, $override?->ID ) ) as $object_id ) {
			// WordPress caches the query as well as its result, so forgetting the result alone isn't enough.
			$term_ids = wp_get_object_terms(
				$object_id,
				Event::TAXONOMY_STATUS,
				array(
					'fields'        => 'ids',
					'cache_results' => false,
				)
			);

			wp_cache_set( $object_id, $term_ids, Event::TAXONOMY_STATUS . '_relationships' );
		}

		return $this->is_canceled();
	}

	/**
	 * A meta value of the event as its occurrence has it, such as one occurrence's own capacity.
	 *
	 * An occurrence's own values are read through the event's current occurrence, which a
	 * request for these RSVPs may not have set, such as an RSVP's approval.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 *
	 * @return mixed The value for these RSVPs' occurrence, or the event's.
	 */
	public function occurrence_meta( string $meta_key ): mixed {
		$post_id = $this->post->ID ?? 0;

		return $this->on_occurrence( static fn(): mixed => get_post_meta( $post_id, $meta_key, true ) );
	}

	/**
	 * Whether the event as its occurrence has it sets a meta key, the occurrence's own value or the event's.
	 *
	 * @since TBD
	 *
	 * @param string $meta_key The meta key.
	 *
	 * @return bool Whether the key is set for these RSVPs' occurrence.
	 */
	private function occurrence_meta_exists( string $meta_key ): bool {
		$post_id = $this->post->ID ?? 0;

		return (bool) $this->on_occurrence( static fn(): bool => metadata_exists( 'post', $post_id, $meta_key ) );
	}

	/**
	 * Whether the event is canceled, on these RSVPs' occurrence.
	 *
	 * That's the occurrence an RSVP is saved to, which a request for a repeating event may not name.
	 *
	 * @since TBD
	 *
	 * @return bool True when the occurrence or the whole event is canceled.
	 */
	public function is_canceled(): bool {
		$post_id = $this->post->ID ?? 0;

		return (bool) $this->on_occurrence( static fn(): bool => ( new Event_Status( $post_id ) )->is_canceled() );
	}

	/**
	 * Read the event while it shows these RSVPs' occurrence.
	 *
	 * @since TBD
	 *
	 * @param callable $read Reads the event.
	 *
	 * @return mixed What the read gives.
	 */
	private function on_occurrence( callable $read ): mixed {
		$post_id = $this->post->ID ?? 0;

		return Current_Occurrence::get_instance()->with( $post_id, $this->occurrence(), $read );
	}

	/**
	 * These RSVPs' occurrence, looked up once.
	 *
	 * @since TBD
	 *
	 * @return Occurrence|null The occurrence itself, or null for an event whose RSVPs aren't kept per occurrence, or a
	 *                         occurrence its schedule doesn't have.
	 */
	private function occurrence(): ?Occurrence {
		if ( false === $this->occurrence ) {
			$this->occurrence = null === $this->recurrence_id
				? null
				: ( new Event( $this->post->ID ?? 0 ) )->occurrences()->find( $this->recurrence_id );
		}

		return $this->occurrence;
	}

	/**
	 * When the event, or its occurrence, takes RSVPs, as of now.
	 *
	 * @since TBD
	 *
	 * @return Window The window. It's open for an event that sets none, has no start, or has RSVP disabled.
	 */
	public function window(): Window {
		$post_id    = $this->post->ID ?? 0;
		$opens      = Window_Offset::parse( get_post_meta( $post_id, self::OPENS_BEFORE_META, true ) );
		$closes     = Window_Offset::parse( get_post_meta( $post_id, self::CLOSES_BEFORE_META, true ), 0 );
		$occurrence = null;

		if ( ( $opens || $closes ) && $this->is_enabled() ) {
			$occurrence = null === $this->recurrence_id
				? ( new Event( $post_id ) )->occurrences()->primary()
				: $this->occurrence();
		}

		return new Window(
			$post_id,
			$occurrence,
			null !== $this->recurrence_id,
			$opens,
			$closes,
			fn( callable $read ): mixed => $this->on_occurrence( $read )
		);
	}

	/**
	 * Lets these RSVPs be saved outside the window, for someone who manages the event.
	 *
	 * An organizer can add someone before RSVPs open or after they close, and
	 * add back someone a moderator took off the list. The caller checks that
	 * they may.
	 *
	 * @since TBD
	 *
	 * @return self These RSVPs.
	 */
	public function as_organizer(): self {
		$this->is_organizer = true;

		return $this;
	}

	/**
	 * Refuses a save that would add an RSVP, for someone who may only change one.
	 *
	 * Asked once the save holds the lock, since the RSVP can be removed after
	 * the caller checked that it exists.
	 *
	 * @since TBD
	 *
	 * @return self These RSVPs.
	 */
	public function only_changing(): self {
		$this->is_change_only = true;

		return $this;
	}

	/**
	 * Makes a removal keep the person from RSVPing again.
	 *
	 * The removed RSVP goes to the trash, as if a moderator trashed it, so the
	 * person can't RSVP again until a moderator or an organizer lets them
	 * back. Without this, a removal deletes the RSVP and the person can RSVP
	 * again. The caller checks that the current user may moderate RSVPs.
	 *
	 * @since TBD
	 *
	 * @return self These RSVPs.
	 */
	public function set_blocking(): self {
		$this->blocks = true;

		return $this;
	}

	/**
	 * Whether someone can respond now, as far as the RSVP window goes.
	 *
	 * Someone who already has a place can change or cancel it before RSVPs
	 * open, such as when the opening was set after they responded, and after
	 * they close.
	 *
	 * @since TBD
	 *
	 * @param mixed $identifier The user ID or email address.
	 *
	 * @return bool True when RSVPs are open, or the person is attending or on the waiting list.
	 */
	public function is_open_to( mixed $identifier ): bool {
		return '' === $this->holding_state() || $this->has_place( $this->find( $identifier ) );
	}

	/**
	 * How many guests someone can bring now.
	 *
	 * Once RSVPs close, no more than they already bring.
	 *
	 * @since TBD
	 *
	 * @param mixed $identifier The user ID or email address.
	 *
	 * @return int The number of guests.
	 */
	public function guest_limit_for( mixed $identifier ): int {
		$window_state = $this->holding_state();

		return $this->guest_limit(
			Window::CLOSED === $window_state ? $this->find( $identifier ) : null,
			$window_state
		);
	}

	/**
	 * How many guests a response can have.
	 *
	 * @since TBD
	 *
	 * @param State|null $current_response The response as it is now, or null for none.
	 * @param string     $window_state     What `holding_state()` gives.
	 *
	 * @return int The number of guests.
	 */
	private function guest_limit( ?State $current_response, string $window_state ): int {
		$limit = intval( $this->occurrence_meta( 'gatherpress_guest_limit' ) );

		return Window::CLOSED === $window_state
			? min( $limit, $current_response->data->guests ?? 0 )
			: $limit;
	}

	/**
	 * The window's state, when it holds back these RSVPs.
	 *
	 * @since TBD
	 *
	 * @return string A state of `Window`, or empty when RSVPs are open or an organizer makes them.
	 */
	private function holding_state(): string {
		return $this->is_organizer ? '' : $this->window()->state();
	}

	/**
	 * Whether a response holds a place, attending or on the waiting list.
	 *
	 * @since TBD
	 *
	 * @param State|null $response The response, or null for none.
	 *
	 * @return bool True when it holds a place.
	 */
	private function has_place( ?State $response ): bool {
		return in_array( $response?->data->status, array( Status::ATTENDING, Status::WAITING_LIST ), true );
	}

	/**
	 * Get the person's RSVP that a save changes.
	 *
	 * Someone whose RSVP a moderator took off the list is refused, unless an
	 * organizer makes the save. An organizer's save brings that RSVP back
	 * rather than starting a second one, so approving it later can't leave the
	 * person with two. An organizer's removal leaves it where it is.
	 *
	 * @since TBD
	 *
	 * @param Intent $intent The RSVP response/intent to save.
	 *
	 * @return State|false|null The RSVP, null for none, or false when the save is refused.
	 */
	private function get_current_response( Intent $intent ): State|false|null {
		$current   = $this->storage->get_fresh( $intent->data->identity, $intent->provider );
		$moderated = null === $current ? $this->storage->get_moderated( $intent ) : null;

		if ( null === $moderated ) {
			return $current;
		}

		if ( ! $this->is_organizer ) {
			return false;
		}

		if ( Status::NO_STATUS === $intent->data->status ) {
			return null;
		}

		return $this->storage->restore( $moderated, $intent->provider ) ?? false;
	}

	/**
	 * Whether these RSVPs' occurrence is one the occurrence index doesn't reach yet.
	 *
	 * @since TBD
	 *
	 * @return bool True for an occurrence of a repeating event past the horizon, other than the series' first.
	 */
	private function is_past_horizon(): bool {
		$occurrence = $this->occurrence();
		$event      = new Event( $this->post->ID ?? 0 );

		return null !== $occurrence && ! $event->occurrences()->is_indexed( $occurrence->start );
	}
}
