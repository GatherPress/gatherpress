<?php
/**
 * Handles the registration of RSVP REST API endpoints.
 *
 * This file contains the Rest_Api class, which registers the routes the RSVP
 * blocks call and handles their requests.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Blocks\Rsvp as Rsvp_Block;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Blocks\Rsvp_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Rest_Api as Event_Rest_Api;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Serializer;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WeakMap;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Rest_Api.
 *
 * Registers the REST API routes the RSVP blocks call, and handles their
 * requests: saving an RSVP, submitting the RSVP form, and reading an
 * event's responses as data or as rendered markup. The routes sit under
 * `/event`, next to the ones `Event\Rest_Api` registers.
 *
 * @since TBD
 *
 * @phpstan-type RouteDefinition array{route: string, args: array<string, mixed>}
 * @phpstan-import-type RsvpRecord from Rsvp
 * @phpstan-import-type RsvpSaveDefault from Rsvp
 */
final class Rest_Api {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The occurrences events showed before each request picked its own, by request.
	 *
	 * @since TBD
	 *
	 * @var WeakMap<WP_REST_Request<array<string, mixed>>, array<int, array{0: int, 1: array<string, string>|null}>>
	 */
	protected WeakMap $shown_occurrences;

	/**
	 * Comment meta key that keeps the order of the last save of an RSVP, by page.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	public const SAVE_ORDER_META_KEY = 'gatherpress_rsvp_save_order';

	/**
	 * The response's code when an RSVP asks to be anonymous and the event doesn't allow it.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	public const ANONYMOUS_NOT_ALLOWED = 'anonymous_not_allowed';

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->shown_occurrences = new WeakMap();
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'redirect_rsvp_form_submission' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_shown_occurrences' ), 10, 3 );
	}

	/**
	 * Sends an RSVP posted without JavaScript back to the page it came from.
	 *
	 * The RSVP block's no-JavaScript form (see
	 * `Blocks\Rsvp::submit_rsvp_without_javascript()`) posts to the RSVP
	 * route with a `gatherpress_redirect` URL. Rather than the JSON a script
	 * reads, the browser gets a 303 to that URL. A failed RSVP adds
	 * `Blocks\Rsvp::ERROR_QUERY_ARG`, so the block can say so, and why when
	 * the event doesn't allow the anonymous RSVP asked for. That
	 * includes a stale nonce, which WordPress rejects before the route's
	 * callback runs, so this runs on `rest_post_dispatch`, after every
	 * outcome. A URL on another host is ignored.
	 *
	 * @since TBD
	 *
	 * @param WP_HTTP_Response $response The response to send.
	 * @param WP_REST_Server   $server   The REST server.
	 * @param WP_REST_Request  $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's rest_post_dispatch hook signature.
	 *
	 * @return WP_HTTP_Response The response, as a redirect for a no-JavaScript RSVP.
	 */
	public function redirect_rsvp_form_submission(
		WP_HTTP_Response $response,
		WP_REST_Server $server,
		WP_REST_Request $request
	): WP_HTTP_Response {
		$redirect = sprintf( '/%s/event/rsvp', GATHERPRESS_REST_NAMESPACE ) === $request->get_route()
			? wp_validate_redirect( (string) $request->get_param( 'gatherpress_redirect' ), '' )
			: '';

		if ( '' === $redirect ) {
			return $response;
		}

		$data = $response->get_data();

		if ( 400 <= $response->get_status() || ! is_array( $data ) || empty( $data['success'] ) ) {
			$error = (string) (int) $request->get_param( 'post_id' );

			if ( is_array( $data ) && self::ANONYMOUS_NOT_ALLOWED === ( $data['code'] ?? '' ) ) {
				$error .= Rsvp_Block::ANONYMOUS_ERROR_SUFFIX;
			}

			$redirect = add_query_arg( Rsvp_Block::ERROR_QUERY_ARG, $error, $redirect );
		}

		$response->set_status( 303 );
		$response->header( 'Location', $redirect );

		return $response;
	}

	/**
	 * Registers the REST API endpoints for RSVPs.
	 *
	 * The routes keep their paths under `/event`, where the RSVP blocks call them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_endpoints(): void {
		foreach ( $this->get_rsvp_routes() as $route ) {
			register_rest_route(
				sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ),
				sprintf( '/%s', $route['route'] ),
				$route['args']
			);
		}
	}

	/**
	 * Get the RSVP routes.
	 *
	 * @since TBD
	 *
	 * @return array<int, RouteDefinition> An array of route definitions for RSVPs.
	 */
	protected function get_rsvp_routes(): array {
		return array(
			$this->rsvp_route(),
			$this->rsvp_form_route(),
			$this->rsvp_status_html_route(),
			$this->rsvp_responses_route(),
			$this->repeat_rsvps_retry_route(),
		);
	}

	/**
	 * Define the REST route for updating event RSVP status.
	 *
	 * This method sets up the REST route for updating the RSVP status of an event.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function rsvp_route(): array {
		return array(
			'route' => 'rsvp',
			'args'  => array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'update_rsvp' ),
				'permission_callback' => function ( WP_REST_Request $request ): bool {
					if ( Token::can_authorize_change( (int) $request->get_param( 'post_id' ) ) ) {
						return true;
					}

					// Otherwise the caller must be logged in and able to read the event.
					return is_user_logged_in() && $this->can_read_event_rsvps( $request );
				},
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'status'        => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'rsvp_status' ),
					),
					// Only the RSVP block sends these, and its page ID has at most 35 characters.
					'save_page'     => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'save_order'    => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'recurrence_id' => self::recurrence_id_arg(),
					// The attendee manager sends it with a removal that keeps the member from RSVPing again.
					'block'         => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			),
		);
	}

	/**
	 * Define the REST route for handling RSVP form submissions via Ajax.
	 *
	 * This method sets up the REST route for processing RSVP form submissions
	 * dynamically via Ajax while maintaining the same functionality as the
	 * traditional comment-based form submission system.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function rsvp_form_route(): array {
		return array(
			'route' => 'rsvp-form',
			'args'  => array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'handle_rsvp_form_submission' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'comment_post_ID'                  => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'author'                           => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return ! empty( sanitize_text_field( $param ) );
						},
					),
					'email'                            => array(
						'required'          => true,
						'validate_callback' => function ( $param ) {
							// is_email() calls strlen(), which throws on an array such as `email[]=x`.
							return is_string( $param ) && is_email( $param );
						},
					),
					Rsvp_Form::SCHEMA_ID_FIELD         => array(
						'required'          => false,
						'validate_callback' => function ( $param ) {
							return is_string( $param ) && preg_match( '/^(\d+_)*form_\d+$/', $param );
						},
					),
					'gatherpress_event_updates_opt_in' => array(
						'required'          => false,
						'validate_callback' => array( Validate::class, 'boolean' ),
					),
					'gatherpress_rsvp_form_guests'     => array(
						'required'          => false,
						'validate_callback' => array( Validate::class, 'non_negative_number' ),
					),
					'gatherpress_rsvp_form_anonymous'  => array(
						'required'          => false,
						'validate_callback' => array( Validate::class, 'boolean' ),
					),
					Occurrence_Link::FORM_FIELD        => self::recurrence_id_arg( 'comment_post_ID' ),
				),
			),
		);
	}

	/**
	 * Define the REST route for rendering RSVP block HTML.
	 *
	 * This method registers a REST API route for dynamically generating HTML markup
	 * for RSVP blocks based on the provided block data and post ID.
	 * The generated HTML reflects the current RSVP status and can be used
	 * to re-render block content when status changes occur.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function rsvp_status_html_route(): array {
		return array(
			'route' => 'rsvp-status-html',
			'args'  => array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'rsvp_status_html' ),
				'permission_callback' => array( $this, 'can_read_event_rsvps' ),
				'args'                => array(
					'post_id'         => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'status'          => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'rsvp_status' ),
					),
					'block_data'      => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'block_data' ),
					),
					'block_signature' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'block_signature' ),
					),
					'limit_enabled'   => array(
						'required'          => false,
						'validate_callback' => array( Validate::class, 'boolean' ),
					),
					'limit'           => array(
						'required'          => false,
						'validate_callback' => array( Validate::class, 'positive_number' ),
					),
					'recurrence_id'   => self::recurrence_id_arg(),
				),
			),
		);
	}

	/**
	 * Get route configuration for RSVP responses endpoint.
	 *
	 * Defines REST route configuration to fetch RSVP response data for an event post.
	 * Endpoint requires post_id parameter which must validate as an event post type.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition Route configuration with path, methods, callback and arguments.
	 */
	protected function rsvp_responses_route(): array {
		return array(
			'route' => 'rsvp-responses',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rsvp_responses' ),
				'permission_callback' => array( $this, 'can_read_event_rsvps' ),
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'recurrence_id' => self::recurrence_id_arg(),
				),
			),
		);
	}

	/**
	 * Define the REST route that finishes moving and canceling the RSVPs of removed occurrences.
	 *
	 * A schedule change is saved even when some of these RSVPs can't be. The
	 * editor says how many are left, and asks this route to try them again.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function repeat_rsvps_retry_route(): array {
		return array(
			'route' => 'repeat-rsvps-retry',
			'args'  => array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'retry_repeat_rsvps' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request->get_param( 'post_id' )
				),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
				),
			),
		);
	}

	/**
	 * The `recurrence_id` arg the RSVP routes take: the occurrence of a repeating event.
	 *
	 * An occurrence the event doesn't have fails validation, so the request is
	 * refused rather than saved for another occurrence. So does any occurrence for an
	 * event whose RSVPs aren't kept per occurrence, as one that stopped repeating
	 * since the page was loaded, since only a repeating event's page sends one.
	 *
	 * WordPress validates args before it checks permission, so the occurrence is
	 * only checked for a requester who may use the event's RSVPs: one who
	 * can read them, or who holds a magic link for the event. Anyone else
	 * is refused the same way whatever the occurrence, rather than learning
	 * which occurrences a private or draft event has.
	 *
	 * @since TBD
	 *
	 * @param string $post_param The request param holding the event's post ID.
	 *
	 * @return array<string, mixed> The arg's definition.
	 */
	protected static function recurrence_id_arg( string $post_param = 'post_id' ): array {
		return array(
			'required'          => false,
			'type'              => 'string',
			'validate_callback' => static function ( $value, WP_REST_Request $request ) use ( $post_param ): bool {
				if ( ! is_string( $value ) ) {
					return false;
				}

				$post_id = (int) $request->get_param( $post_param );
				$link    = Occurrence_Link::get_instance();

				// Without access the request is refused anyway, and the occurrence must not tell it anything.
				if ( ! Event::can_read_rsvps( $post_id ) && ! Token::from_cookie( $post_id ) ) {
					return true;
				}

				// An occurrence's old ID, from a page left open across a schedule change, still names it.
				return $link->applies_to( $post_id )
					&& $link->has_occurrence( $post_id, $link->current_id( $post_id, $value ) );
			},
		);
	}

	/**
	 * Make the occurrence a request names the one its event shows, for a repeating event.
	 *
	 * Whether the event has passed is then that occurrence's. Without an occurrence the
	 * event shows its usual one, its first. The occurrence was validated with the
	 * request's other args, and is returned, so the request's RSVPs are read
	 * and written for it, and refused if it went away since.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event post ID.
	 * @param WP_REST_Request $request The request.
	 * @param string          $param   The request param holding the occurrence.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string|null The occurrence asked for, or null without one.
	 */
	protected function show_requested_occurrence(
		int $post_id,
		WP_REST_Request $request,
		string $param = 'recurrence_id'
	): ?string {
		$recurrence_id = $request->get_param( $param );
		$link          = Occurrence_Link::get_instance();

		if ( ! is_string( $recurrence_id ) ) {
			return null;
		}

		// Returned even for an event that stopped repeating after validation, so storage refuses it.
		if ( ! $link->applies_to( $post_id ) ) {
			return $recurrence_id;
		}

		$shown                               = $this->shown_occurrences[ $request ] ?? array();
		$previous                            = Current_Occurrence::get_instance()->replace( $post_id, null );
		$shown[]                             = array( $post_id, $previous );
		$this->shown_occurrences[ $request ] = $shown;

		$link->show( $post_id, $recurrence_id );

		return $recurrence_id;
	}

	/**
	 * Put back the occurrences events showed before a request picked its own.
	 *
	 * Hooked to `rest_request_after_callbacks`, which runs after each request
	 * a batch or `rest_do_request()` dispatches, whatever the outcome, so a
	 * later request without an occurrence doesn't read this one's. Only the request
	 * that ends puts back its own, so one dispatched inside another, such as
	 * from a comment hook, leaves the outer request's occurrence.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's rest_request_after_callbacks hook signature.
	 *
	 * @param mixed           $response The request's response.
	 * @param mixed           $handler  The route's handler.
	 * @param WP_REST_Request $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The response, unchanged.
	 */
	public function restore_shown_occurrences( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		foreach ( array_reverse( $this->shown_occurrences[ $request ] ?? array() ) as list( $post_id, $previous ) ) {
			Current_Occurrence::get_instance()->replace( $post_id, $previous );
		}

		unset( $this->shown_occurrences[ $request ] );

		return $response;
	}

	/**
	 * Permission callback gating read access to an event's RSVP roster.
	 *
	 * Mirrors the visibility of the event page itself: a published roster is
	 * public (subject to any password gate), while other statuses require read
	 * access to the specific event. Editors keep access in every state.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request Contains data from the request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool True when the caller may read the event's RSVP responses.
	 */
	public function can_read_event_rsvps( WP_REST_Request $request ): bool {
		return Event::can_read_rsvps( (int) $request->get_param( 'post_id' ) );
	}

	/**
	 * Reduce an RSVP responses payload to per-status counts.
	 *
	 * The public RSVP form endpoint returns totals so the block can refresh
	 * its counts, but the submitter may be anonymous and has no claim on the
	 * attendee records, so the identifying `records` arrays are dropped.
	 *
	 * @since TBD
	 *
	 * @param array<string, array{records: array<int, array<string, mixed>>, count: int}> $responses Full payload from
	 *                                                                                               Rsvp::responses().
	 *
	 * @return array<string, array{count: int}> The same status keys, each carrying only its count.
	 */
	private function rsvp_response_counts( array $responses ): array {
		return array_map(
			static fn( array $group ) => array( 'count' => $group['count'] ),
			$responses
		);
	}

	/**
	 * Fit an RSVP responses payload to the person who asked for it.
	 *
	 * Only someone who manages RSVPs or can edit the event gets every field.
	 * Everyone else, logged in or not, gets each record with what the
	 * attendee list shows: the name, photo, profile link, status, guests and
	 * the anonymous marker. The comment and user IDs, the time of the
	 * response and how the responder was identified are left out, since only
	 * the editor's blocks read them. The counts stay as they are.
	 *
	 * @since TBD
	 *
	 * @param array<string, array{records: array<int, array<string, mixed>>, count: int}> $responses Full payload from
	 *                                                                                               Rsvp::responses().
	 * @param int                                                                         $post_id   The event ID.
	 *
	 * @return array<string, array{records: array<int, array<string, mixed>>, count: int}> The payload to send.
	 */
	private function roster_for_viewer( array $responses, int $post_id ): array {
		if ( current_user_can( Rsvp::CAPABILITY ) || current_user_can( 'edit_post', $post_id ) ) {
			return $responses;
		}

		$left_out = array_flip(
			array( 'comment_id', 'commentId', 'user_id', 'userId', 'timestamp', 'identifier', 'provider' )
		);

		foreach ( $responses as $status => $group ) {
			$responses[ $status ]['records'] = array_map(
				static fn( array $record ): array => array_diff_key( $record, $left_out ),
				$group['records']
			);
		}

		return $responses;
	}

	/**
	 * Lets an organizer save these RSVPs for someone else.
	 *
	 * Only someone who moderates RSVPs can keep a removed member from RSVPing again.
	 *
	 * @since 0.37.4
	 *
	 * @param Rsvp $rsvp  The event's RSVPs.
	 * @param bool $block Whether the request asks for a removal to keep the member from RSVPing again.
	 *
	 * @return void
	 */
	private function manage_as_organizer( Rsvp $rsvp, bool $block ): void {
		$rsvp->as_organizer();

		if ( $block && current_user_can( Rsvp::CAPABILITY ) ) {
			$rsvp->set_blocking();
		}
	}

	/**
	 * Update the RSVP status for a user to an event.
	 *
	 * This method handles the update of the RSVP status for a user to an event, including handling guest count.
	 * It checks the user's permissions and the event's status to ensure a valid update. If the update is successful,
	 * it returns relevant information, including the updated status, guest count, and responses.
	 *
	 * An organizer's removal deletes the RSVP, so the member can RSVP again. With `block`, from someone who
	 * moderates RSVPs, it goes to the trash instead and keeps the member from RSVPing again.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request Contains data from the request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response An instance of WP_REST_Response containing the response data.
	 */
	public function update_rsvp( WP_REST_Request $request ): WP_REST_Response {
		// Prevent caching of RSVP updates.
		nocache_headers();

		// A form posted without JavaScript sends guests and anonymity under the RSVP block's own field names.
		$params        = $request->get_params();
		$success       = false;
		$post_id       = intval( $params['post_id'] );
		$status        = sanitize_key( $params['status'] );
		$guests        = intval( $params['guests'] ?? $params['gatherpress_rsvp_guests'] ?? 0 );
		$asked_hidden  = $params['anonymous'] ?? $params['gatherpress_rsvp_anonymous'] ?? null;
		$anonymous     = intval( $asked_hidden );
		$recurrence_id = $this->show_requested_occurrence( $post_id, $request );
		$event         = new Event( $post_id );
		$rsvp          = new Rsvp( $post_id, $recurrence_id );

		list( $user_id, $is_managing_other ) = $this->rsvp_subject( $params, $post_id, $rsvp );

		// The attendee manager names who it's for, even the organizer, and isn't held to the RSVP window.
		$is_organizer = $user_id
			&& isset( $params['user_id'] )
			&& current_user_can( Event::edit_capability(), $post_id );

		if ( $is_organizer ) {
			$this->manage_as_organizer( $rsvp, (bool) ( $params['block'] ?? false ) );

			// Left out, the save keeps what the attendee chose, which they can change until the save holds the lock.
			$anonymous = null === $asked_hidden ? null : $anonymous;
		}

		$user_identifier = $user_id;

		// The session cookie speaks for the visitor's own RSVP, never for an
		// attendee an organizer is managing, or an account they name.
		$rsvp_token = $is_managing_other || $is_organizer ? null : Token::from_cookie( $post_id );

		if ( $rsvp_token ) {
			$user_identifier = $rsvp_token->get_email();
		}

		$asks_anonymous = (bool) $anonymous;
		$is_refused     = $asks_anonymous
			&& ( new Anonymity( $rsvp ) )->is_refused_for( $user_identifier, $status );
		$refusal        = array();

		if ( ! $is_refused ) {
			$this->maybe_join_site( $user_id, $rsvp, $is_managing_other );
		}

		if ( $this->takes_rsvp( $rsvp, $event, $user_identifier, null !== $rsvp_token ) ) {
			if ( 'attending' !== $status ) {
				$guests = 0;
			}

			if ( $this->may_only_change( $rsvp, $post_id, $is_managing_other, null !== $rsvp_token ) ) {
				$rsvp->only_changing();
			}

			$requested   = $status;
			$user_record = $this->save_in_order( $rsvp, $user_identifier, $params, $status, $anonymous, $guests );
			$status      = $user_record['status'];
			$guests      = $user_record['guests'];
			$anonymous   = (int) $user_record['anonymous'];

			// The save follows an occurrence a schedule change moved meanwhile, so the response reads that occurrence's
			// RSVPs.
			if ( null !== $recurrence_id ) {
				$rsvp = new Rsvp( $post_id, Occurrence_Link::get_instance()->current_id( $post_id, $recurrence_id ) );
			}

			$success = $this->was_saved( $rsvp, $user_identifier, $requested, $user_record );

			// Asked again, since the save reads the setting once it holds the lock.
			if (
				! $success
				&& $asks_anonymous
				&& ( new Anonymity( $rsvp ) )->is_refused_for( $user_identifier, $requested )
			) {
				$refusal = array(
					'code'    => self::ANONYMOUS_NOT_ALLOWED,
					'message' => __(
						// phpcs:ignore Generic.Files.LineLength.TooLong
						'This event doesn’t allow anonymous RSVPs, so your RSVP was not saved. To RSVP with your name, uncheck the anonymous option first.',
						'gatherpress'
					),
				);
			}
		}

		// A magic-link token arrives in the body, not the URL, so pass its email along.
		$token_email = is_string( $user_identifier ) ? $user_identifier : null;

		// A caller who cannot read the attendee list gets only the counts the block needs, as on
		// the RSVP form route. A session already requires read access, so this is a safety net.
		$responses = Event::can_read_rsvps( $post_id )
			? $this->roster_for_viewer( $rsvp->responses(), $post_id )
			: $this->rsvp_response_counts( $rsvp->responses() );

		$response = array(
			'event_id'    => $post_id,
			'success'     => $success,
			'status'      => $status,
			'guests'      => $guests,
			// Still null when an organizer didn't say and nothing was saved.
			'anonymous'   => $anonymous ?? (int) $rsvp->find( $user_identifier )?->data->anonymous,
			'responses'   => $responses,
			'online_link' => $event->maybe_get_online_event_link( $token_email ),
		) + $refusal;

		return new WP_REST_Response( $this->with_occurrence_label( $response, $event, $post_id, $recurrence_id ) );
	}

	/**
	 * Name the occurrence an RSVP was saved for, so the announcement can say it.
	 *
	 * Two occurrences of one repeating event can share a page. The label is the
	 * saved occurrence's start, read from the occurrence rather than its
	 * recurrence ID, since a moved occurrence keeps its ID, and a schedule
	 * change during the request can move the RSVP to another one.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $response The RSVP response.
	 * @param Event                $event    The event.
	 * @param int                  $post_id  The event post ID.
	 * @param string|null          $recurrence_id     The occurrence asked for, or null for an event whose RSVPs aren't
	 *                                                kept per occurrence.
	 *
	 * @return array<string, mixed> The response, with `occurrence_label` after a save for an occurrence: the start, or
	 *                              null when no occurrence has the recurrence ID or the label is empty.
	 */
	protected function with_occurrence_label(
		array $response,
		Event $event,
		int $post_id,
		?string $recurrence_id
	): array {
		if ( null === $recurrence_id || true !== $response['success'] ) {
			return $response;
		}

		$key   = Occurrence_Link::get_instance()->current_id( $post_id, $recurrence_id );
		$label = (string) $event->occurrences()->find( $key )?->label();

		$response['occurrence_label'] = '' === $label ? null : $label;

		return $response;
	}

	/**
	 * Handles rendering RSVP block HTML via a REST API endpoint.
	 *
	 * This method dynamically generates HTML markup for RSVP blocks based on the
	 * provided block data and the responses for a given post ID. It processes the
	 * RSVP responses and renders the corresponding content using the block template.
	 * Each response is wrapped in its own container with data attributes to facilitate
	 * interactivity and styling.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The REST API request object containing parameters:
	 *                                 - post_id (int): The ID of the post associated with the RSVP.
	 *                                 - block_data (string): JSON-encoded block data used to render the RSVP content.
	 *                                 - block_signature (string): Signature emitted alongside block_data.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The REST API response containing:
	 *                          - success (bool): Whether the content was successfully generated.
	 *                          - content (string): The dynamically rendered HTML markup for the RSVP responses.
	 */
	public function rsvp_status_html( WP_REST_Request $request ): WP_REST_Response {
		// Prevent caching for logged-in users or users with an RSVP session.
		if ( is_user_logged_in() || Token::from_cookie( (int) $request->get_param( 'post_id' ) ) ) {
			nocache_headers();
		}

		$rsvp_template = Rsvp_Template::get_instance();
		$params        = $request->get_params();
		$post_id       = intval( $params['post_id'] );

		// Only a template the server emitted for this event is rendered. The
		// block tree is handed back verbatim from the markup Rsvp_Template
		// wrote, and it is that markup, not the request, which decides what
		// gets rendered.
		$emitted = Rsvp_Template::verify_template(
			(string) $params['block_data'],
			$post_id,
			(string) $params['block_signature']
		);

		if ( ! $emitted ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'content' => '',
				),
				403
			);
		}

		$recurrence_id = $this->show_requested_occurrence( $post_id, $request );
		$status        = $params['status'];
		$block_data    = json_decode( $params['block_data'], true );
		$rsvp          = new Rsvp( $post_id, $recurrence_id );
		$responses     = $rsvp->responses();
		$content       = '';
		// @todo set this up...
		$args = array(
			'limit_enabled' => (bool) ( $params['limit_enabled'] ?? false ),
			'limit'         => (int) ( $params['limit'] ?? 0 ),
		);

		if ( ! empty( $responses[ $status ] ) ) {
			// The list can come from the RSVP cache, with none of its comments loaded.
			Query::get_instance()->prime( array_column( $responses[ $status ]['records'], 'comment_id' ) );

			foreach ( $responses[ $status ]['records'] as $key => $record ) {
				$args['index'] = $key;
				$content      .= $rsvp_template->get_block_content( $block_data, $record['comment_id'], $args );
			}
		}

		$success = true;

		$response = array(
			'success'   => $success,
			'content'   => $content,
			'responses' => $this->roster_for_viewer( $responses, $post_id ),
		);

		return new WP_REST_Response( $response );
	}

	/**
	 * Handle RSVP form submission via Ajax.
	 *
	 * This method processes RSVP form submissions received via Ajax,
	 * using the centralized Rsvp\Form class for consistency.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The REST API request object.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response indicating success or failure.
	 */
	public function handle_rsvp_form_submission( WP_REST_Request $request ): WP_REST_Response {
		// Prevent caching of RSVP form submission responses.
		nocache_headers();

		$params = $request->get_params();

		// Prepare data for the RSVP processor.
		$data = array(
			'post_id'                          => intval( $params['comment_post_ID'] ),
			'author'                           => $params['author'] ?? '',
			'email'                            => $params['email'] ?? '',
			'gatherpress_event_updates_opt_in' => $request->get_param( 'gatherpress_event_updates_opt_in' ),
			'gatherpress_rsvp_guests'          => $request->get_param( 'gatherpress_rsvp_form_guests' ),
			'gatherpress_rsvp_anonymous'       => $request->get_param( 'gatherpress_rsvp_form_anonymous' ),
			Rsvp_Form::SCHEMA_ID_FIELD         => $request->get_param( Rsvp_Form::SCHEMA_ID_FIELD ),
		);

		// Add custom fields to data.
		foreach ( $params as $key => $value ) {
			if ( str_starts_with( $key, 'gatherpress_custom_' ) ) {
				$data[ $key ] = $value;
			}
		}

		// Before the schema is read, so an occurrence with its own content reads the fields of its own forms.
		$recurrence_id = $this->show_requested_occurrence(
			(int) $data['post_id'],
			$request,
			Occurrence_Link::FORM_FIELD
		);

		// Also include custom fields defined in form schema.
		$form_schema_id = $data[ Rsvp_Form::SCHEMA_ID_FIELD ] ?? '';

		if ( ! empty( $form_schema_id ) ) {
			// Read the schema through the shared accessor, which type-checks
			// the stored meta. Enumerating it directly meant array_keys()
			// raised a TypeError on a scalar, before process_rsvp() ever got
			// the chance to reject the submission.
			$fields = Rsvp_Form::get_instance()->get_schema_fields(
				(int) $data['post_id'],
				(string) $form_schema_id
			);

			foreach ( array_keys( $fields ) as $field_name ) {
				if ( isset( $params[ $field_name ] ) ) {
					$data[ $field_name ] = $params[ $field_name ];
				}
			}
		}

		// Pre-flight: bail with a structured error before processing if the
		// event is not viewable, its password hasn't been entered, the occurrence
		// asked for went away, open RSVP is disabled, the submission did not
		// come from an RSVP Form shown for the event, or the event is canceled
		// or has already passed. The password check is the one
		// wp-comments-post.php makes, which process_rsvp() skips.
		$event     = new Event( $data['post_id'] );
		$rsvp      = new Rsvp( $data['post_id'], $recurrence_id );
		$signature = $request->get_param( Rsvp_Form::SIGNATURE_FIELD );
		$signature = is_string( $signature ) ? $signature : '';
		$bail      = null;

		// Read once, so RSVPs opening meanwhile can't leave the refusal without a message.
		$window_message = $rsvp->window()->message();

		if ( ! Event::is_viewable( $data['post_id'] ) ) {
			$bail = array( __( 'Event not found.', 'gatherpress' ), 404 );
		} elseif ( post_password_required( $data['post_id'] ) ) {
			$bail = array( __( 'Enter the event password to RSVP.', 'gatherpress' ), 403 );
		} elseif ( ! $rsvp->has_occurrence() ) {
			$bail = array(
				__( 'That occurrence is no longer on the schedule. Reload to choose another.', 'gatherpress' ),
				409,
			);
		} elseif ( ! $rsvp->is_enabled() ) {
			$bail = array( __( 'RSVP is disabled for this event.', 'gatherpress' ), 403 );
		} elseif (
			! $rsvp->allows_open_rsvp()
			|| ! Rsvp_Form::accepts_submission( (int) $data['post_id'], $signature )
		) {
			$bail = array( __( 'Open RSVP is disabled for this event.', 'gatherpress' ), 403 );
		} elseif ( $rsvp->is_canceled() ) {
			$singular = strtolower(
				Utility::post_type_label( 'singular_name', (string) get_post_type( (int) $data['post_id'] ) )
			);
			$bail     = array(
				sprintf(
					/* translators: %1$s: Singular post type label, e.g. "event". */
					__( 'Registration for this %1$s is closed because the %1$s has been canceled.', 'gatherpress' ),
					$singular
				),
				400,
			);
		} elseif ( $event->has_event_past() ) {
			$bail = array( __( 'Registration for this event is now closed.', 'gatherpress' ), 400 );
		} elseif ( '' !== $window_message ) {
			$bail = array( $window_message, 403 );
		}

		if ( null !== $bail ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => $bail[0],
				),
				$bail[1]
			);
		}

		// Process the RSVP using the centralized processor.
		$result = Form::get_instance()->process_rsvp( $data );

		// One trailing return covers both the success and error shapes — the
		// success body carries the response counts, the error body just the
		// message and the upstream error_code. The success body does not name
		// the RSVP, so a repeat submission gets the same answer as a first one.
		if ( $result['success'] ) {
			$response = array(
				'success'   => true,
				'message'   => $result['message'],
				'responses' => $this->rsvp_response_counts( $rsvp->responses() ),
			);
			$status   = 200;
		} else {
			$response = array(
				'success' => false,
				'message' => $result['message'],
			);

			// Custom-field rejections carry one message per failing field so a
			// client can mark the inputs rather than only show the summary.
			if ( ! empty( $result['errors'] ) ) {
				$response['errors'] = $result['errors'];
			}

			$status = $result['error_code'] ?? 500;
		}

		return new WP_REST_Response( $response, $status );
	}

	/**
	 * Handle RSVP responses REST endpoint request.
	 *
	 * Retrieves RSVP response data for a given event post ID. Validates that the post
	 * type declares RSVP support before returning response data.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request REST API request object containing post_id parameter.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response Response containing success status and RSVP data.
	 */
	public function rsvp_responses( WP_REST_Request $request ): WP_REST_Response {
		// Prevent caching for logged-in users or users with an RSVP session.
		if ( is_user_logged_in() || Token::from_cookie( (int) $request->get_param( 'post_id' ) ) ) {
			nocache_headers();
		}

		$params    = $request->get_params();
		$post_id   = intval( $params['post_id'] );
		$success   = false;
		$responses = array();

		$recurrence_id = $this->show_requested_occurrence( $post_id, $request );

		if ( post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			$success   = true;
			$rsvp      = new Rsvp( $post_id, $recurrence_id );
			$responses = $this->roster_for_viewer( $rsvp->responses(), $post_id );
		}

		$response = array(
			'success' => $success,
			'data'    => $responses,
		);

		return new WP_REST_Response( $response );
	}

	/**
	 * Work out who an RSVP request is for, and whether someone else is responding for them.
	 *
	 * A request names another user with `user_id`. Only someone who can
	 * manage this event's RSVPs may respond for another user, as
	 * can_manage_rsvp() decides. Anyone else who names another user gets no
	 * one, so the request saves nothing.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $params  The request parameters.
	 * @param int                  $post_id The event post ID.
	 * @param Rsvp                 $rsvp    The event's RSVPs, for the requested occurrence.
	 *
	 * @return array{0: int, 1: bool} The user the RSVP is for, or 0 for none, and whether the current user is
	 *                                responding for someone else.
	 */
	private function rsvp_subject( array $params, int $post_id, Rsvp $rsvp ): array {
		$current_user_id = get_current_user_id();
		$user_id         = isset( $params['user_id'] ) ? intval( $params['user_id'] ) : $current_user_id;

		if ( ! $current_user_id || ! $user_id || $current_user_id === $user_id ) {
			return array( $current_user_id, false );
		}

		return $this->can_manage_rsvp( $post_id, $user_id, $rsvp )
			? array( $user_id, true )
			: array( 0, false );
	}

	/**
	 * Whether the current user can save an RSVP for another user.
	 *
	 * Only users who can edit *this* event may manage its attendees, so an
	 * Author cannot manage them on an event they don't own. Adding a user who
	 * has not responded also takes the right to email all users, because the
	 * email route sends to whoever is on the event's lists.
	 *
	 * @since 0.37.3
	 *
	 * @param int  $post_id The event's post ID.
	 * @param int  $user_id The user the RSVP is for.
	 * @param Rsvp $rsvp    The event's RSVPs, for the requested date.
	 *
	 * @return bool True when the current user can save the RSVP.
	 */
	private function can_manage_rsvp( int $post_id, int $user_id, Rsvp $rsvp ): bool {
		return current_user_can( Event::edit_capability(), $post_id )
			&& (
				null !== $rsvp->get( $user_id )
				|| Event_Rest_Api::can_email_all_users( (string) get_post_type( $post_id ) )
			);
	}

	/**
	 * Whether an event, or the occurrence asked for, takes an RSVP from the person a request is for.
	 *
	 * A magic-link token supplies an email address; every other path supplies
	 * a user ID, so each identifier is checked against the one thing it can
	 * be. A session proves the holder's email for the event, so it signs them
	 * up only for an occurrence open to guests, and otherwise only changes an RSVP
	 * they already have. A canceled or past event takes none.
	 *
	 * @since TBD
	 *
	 * @param Rsvp       $rsvp        The RSVPs of the event, or of the occurrence asked for.
	 * @param Event      $event       The event.
	 * @param string|int $identifier  The user ID or email address the RSVP is for.
	 * @param bool       $has_session Whether the identifier comes from an RSVP session.
	 *
	 * @return bool True when the RSVP may be saved.
	 */
	private function takes_rsvp(
		Rsvp $rsvp,
		Event $event,
		string|int $identifier,
		bool $has_session
	): bool {
		$is_closed_to_session = $has_session
			&& ! $rsvp->allows_open_rsvp()
			&& null === $rsvp->get( $identifier );

		return $this->is_valid_rsvp_identifier( $identifier )
			&& ! $is_closed_to_session
			&& ! $rsvp->is_canceled()
			&& ! $event->has_event_past();
	}

	/**
	 * Whether a request may change an RSVP that exists, but not add one.
	 *
	 * True for a session where guests can't RSVP, and for someone who manages
	 * the event but may not add other users to it (see `can_manage_rsvp()`).
	 *
	 * @since TBD
	 *
	 * @param Rsvp $rsvp              The RSVPs of the event, or of the occurrence asked for.
	 * @param int  $post_id           The event's post ID.
	 * @param bool $is_managing_other Whether the current user is responding for someone else.
	 * @param bool $has_session       Whether an RSVP session identifies the person.
	 *
	 * @return bool True when it may only change an RSVP.
	 */
	private function may_only_change( Rsvp $rsvp, int $post_id, bool $is_managing_other, bool $has_session ): bool {
		return ( $has_session && ! $rsvp->allows_open_rsvp() )
			|| (
				$is_managing_other
				&& ! Event_Rest_Api::can_email_all_users( (string) get_post_type( $post_id ) )
			);
	}

	/**
	 * Whether a save stored what was asked for.
	 *
	 * A failed save and a removal both return the default record, which names
	 * no event, so a removal succeeded when the person no longer has an RSVP.
	 *
	 * @since TBD
	 *
	 * @param Rsvp                 $rsvp        The RSVPs the save was made to.
	 * @param string|int           $identifier  The user ID or email address.
	 * @param string               $requested   The status the request asked for.
	 * @param array<string, mixed> $user_record The record the save returned.
	 *
	 * @return bool True when the RSVP was saved or removed.
	 */
	private function was_saved( Rsvp $rsvp, string|int $identifier, string $requested, array $user_record ): bool {
		$removed = Status::NO_STATUS->value === $requested
			&& $rsvp->has_occurrence()
			&& null === $rsvp->get( $identifier );

		return in_array( $user_record['status'], Status::values(), true )
			&& ( 0 !== (int) $user_record['post_id'] || $removed );
	}

	/**
	 * Add the person an RSVP is for to the current site, if they aren't a member yet.
	 *
	 * A user RSVPing themselves joins as a subscriber, which is the open
	 * RSVP flow across a network. Enrolling another user is a
	 * higher-privilege action: `edit_post` lets an editor manage attendees,
	 * but adding users to a site is gated by `promote_users` in WordPress, so
	 * that capability is required and the target must be a real user. Nobody
	 * joins for a response that would be refused: a canceled event, an occurrence
	 * that takes no RSVPs, such as one past the occurrence index's horizon, or an
	 * event that isn't open for RSVPs yet or has closed.
	 *
	 * @since TBD
	 *
	 * @param int  $user_id           The user the RSVP is for, or 0 for none.
	 * @param Rsvp $rsvp              The RSVPs of the event, or of the occurrence asked for.
	 * @param bool $is_managing_other Whether the current user is responding for someone else.
	 *
	 * @return void
	 */
	private function maybe_join_site( int $user_id, Rsvp $rsvp, bool $is_managing_other ): void {
		if (
			$user_id
			&& $rsvp->is_enabled()
			&& $rsvp->is_open_to( $user_id )
			&& ! $rsvp->is_canceled()
			&& ! is_user_member_of_blog( $user_id )
			&& ( ! $is_managing_other || ( current_user_can( 'promote_users' ) && get_userdata( $user_id ) ) )
		) {
			add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );
		}
	}

	/**
	 * Saves the RSVP unless a newer save from the same page is already stored.
	 *
	 * Saves from the RSVP block send the page they come from and their order on
	 * that page. A save can reach the server before an earlier one, such as a
	 * guest count sent as the page is left, or a status change right after a guest
	 * count, so the earlier one must not overwrite it (#2641). Saves from another
	 * page or device are never ignored, and a save without an order always goes
	 * through. The order is checked and the save made while holding the locks
	 * the save takes, so no other save to the event comes in between, and the
	 * order is stored only once the save went through: a save that failed can
	 * be sent again, and a save it held up is not taken for an older one.
	 *
	 * @since TBD
	 *
	 * @param Rsvp                 $rsvp       The event's RSVP object.
	 * @param string|int           $identifier The user ID or email address.
	 * @param array<string, mixed> $params     The request parameters.
	 * @param string               $status     The RSVP status.
	 * @param int|null             $anonymous  Whether the RSVP is anonymous, or null to keep what is saved.
	 * @param int                  $guests     The number of guests.
	 *
	 * @return RsvpRecord|RsvpSaveDefault The saved RSVP, or the stored one when this save is older.
	 */
	private function save_in_order(
		Rsvp $rsvp,
		string|int $identifier,
		array $params,
		string $status,
		?int $anonymous,
		int $guests
	): array {
		$page  = sanitize_text_field( (string) ( $params['save_page'] ?? '' ) );
		$order = absint( $params['save_order'] ?? 0 );

		if ( '' === $page || ! $order ) {
			return $rsvp->save( $identifier, $status, $anonymous, $guests );
		}

		// A lock not granted is a save that failed.
		return $rsvp->locked(
			fn( Rsvp $current ): array => $this->save_if_newer(
				$current,
				$identifier,
				$page,
				$order,
				$status,
				$anonymous,
				$guests
			)
		) ?? Rsvp::DEFAULT_SAVE_RESPONSE;
	}

	/**
	 * Saves the RSVP unless a save from the same page with this order or a later one is stored.
	 *
	 * Runs while holding the locks the save takes (see `save_in_order()`).
	 * An event or occurrence that takes no RSVPs is left to refuse the save, so a
	 * repeated order there is refused too rather than answered as saved. The
	 * order is stored on the RSVP the save returned, so a first save, which
	 * creates it, keeps its order as well. A removal returns no RSVP, so it
	 * stores none.
	 *
	 * @since TBD
	 *
	 * @param Rsvp       $rsvp       The event's RSVPs, for an occurrence as a schedule change left it.
	 * @param string|int $identifier The user ID or email address.
	 * @param string     $page       The page the save comes from.
	 * @param int        $order      The save's order on that page.
	 * @param string     $status     The RSVP status.
	 * @param int|null   $anonymous  Whether the RSVP is anonymous, or null to keep what is saved.
	 * @param int        $guests     The number of guests.
	 *
	 * @return RsvpRecord|RsvpSaveDefault The saved RSVP, or the stored one when this save is older.
	 */
	private function save_if_newer(
		Rsvp $rsvp,
		string|int $identifier,
		string $page,
		int $order,
		string $status,
		?int $anonymous,
		int $guests
	): array {
		$state = $rsvp->find( $identifier );

		if (
			$state
			&& $rsvp->is_enabled()
			&& $order <= ( $this->stored_orders( (int) $state->comment->comment_ID )[ $page ] ?? 0 )
		) {
			// Read again now the cache is cleared, so the answer is the RSVP as stored, not as this request cached it.
			return Serializer::to_array( $rsvp->find( $identifier ) ?? $state );
		}

		$saved = $rsvp->save( $identifier, $status, $anonymous, $guests );

		// Stored only for a save that went through, so the page can send a failed one again.
		if ( 0 !== (int) $saved['post_id'] && 0 !== (int) $saved['comment_id'] ) {
			$this->store_order( (int) $saved['comment_id'], $page, $order );
		}

		return $saved;
	}

	/**
	 * The save orders stored on an RSVP, by page, as they are in the database.
	 *
	 * Read past this request's cache: reading the RSVP's other meta, such as
	 * a magic link's token, loads it all before the lock is taken, and
	 * another request can store an order meanwhile.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return array<string, int> The orders, by page.
	 */
	private function stored_orders( int $comment_id ): array {
		wp_cache_delete( $comment_id, 'comment_meta' );

		$stored = get_comment_meta( $comment_id, self::SAVE_ORDER_META_KEY, true );

		return is_array( $stored ) ? array_map( 'intval', $stored ) : array();
	}

	/**
	 * Store a page's save order on an RSVP.
	 *
	 * Read again after the save, since anything the save set off, such as a
	 * hook, may have stored a later order for the page, which is kept. Keeps
	 * the pages that saved last, so a save from one tab does not drop another
	 * tab's order.
	 *
	 * @since TBD
	 *
	 * @param int    $comment_id The RSVP comment ID.
	 * @param string $page       The page the save came from.
	 * @param int    $order      The save's order on that page.
	 *
	 * @return void
	 */
	private function store_order( int $comment_id, string $page, int $order ): void {
		$orders = $this->stored_orders( $comment_id );
		$order  = max( $order, $orders[ $page ] ?? 0 );

		unset( $orders[ $page ] );
		$orders[ $page ] = $order;

		update_comment_meta( $comment_id, self::SAVE_ORDER_META_KEY, array_slice( $orders, -5, null, true ) );
	}

	/**
	 * Determines if a given RSVP user identifier is valid.
	 *
	 * A magic-link token supplies an email address; every other path supplies a user ID,
	 * so each identifier is checked against the one thing it can be.
	 *
	 * @since TBD
	 *
	 * @param string|int|null $identifier The user ID or email address.
	 *
	 * @return bool True if valid, false otherwise.
	 */
	private function is_valid_rsvp_identifier( string|int|null $identifier ): bool {
		if ( ! $identifier ) {
			return false;
		}

		if ( is_string( $identifier ) ) {
			return (bool) is_email( $identifier );
		}

		return is_user_member_of_blog( $identifier );
	}

	/**
	 * Move and cancel the RSVPs still to be changed, and queue the emails still to be sent.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error How many are left, as `unfinished_rsvps` and `unsent_rsvp_emails`, and
	 *                                   whether the job carries on with them, as `finishing_rsvps`, or an error
	 *                                   while another save of the schedule is in progress.
	 */
	public function retry_repeat_rsvps( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		$change  = new Schedule_Change( $post_id );
		$done    = ( new Event( $post_id ) )->rules()->locked(
			static function () use ( $change ): bool {
				$change->finish();

				return true;
			}
		);

		if ( is_wp_error( $done ) ) {
			$done->add_data( array( 'status' => 409 ) );

			return $done;
		}

		return new WP_REST_Response(
			array(
				'unfinished_rsvps'   => $change->unfinished(),
				'unsent_rsvp_emails' => $change->unsent(),
				'finishing_rsvps'    => $change->carries_on(),
			)
		);
	}
}
