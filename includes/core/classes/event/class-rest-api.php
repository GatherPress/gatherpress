<?php
/**
 * Handles the registration of Event REST API endpoints.
 *
 * This file contains the Rest_Api class, which is responsible for registering and managing
 * various Event REST API endpoints within the GatherPress plugin.
 *
 * @package GatherPress\Core\Event
 * @since 0.27.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Exception;
use GatherPress\Core\Blocks\Rsvp as Rsvp_Block;
use GatherPress\Core\Blocks\Rsvp_Form;
use GatherPress\Core\Blocks\Rsvp_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Setup;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WP_Error;
use WP_HTTP_Response;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Rest_Api.
 *
 * Responsible for registering and managing various REST API endpoints used
 * by the GatherPress plugin. It provides methods for defining routes,
 * handling requests, and delivering responses via the WordPress REST API
 * infrastructure.
 *
 * @since 0.34.0
 *
 * @phpstan-type RouteDefinition array{route: string, args: array<string, mixed>}
 */
final class Rest_Api {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.34.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
		add_action( 'rest_api_init', array( $this, 'register_status_field' ) );
		add_filter( sprintf( 'rest_prepare_%s', Event::POST_TYPE ), array( $this, 'prepare_event_data' ), 10, 2 );
		add_filter( 'rest_post_dispatch', array( $this, 'redirect_rsvp_form_submission' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'refuse_jsonp' ), 10, 3 );
	}

	/**
	 * Refuses a JSONP request to any GatherPress route.
	 *
	 * No GatherPress script reads an answer as JSONP. JSONP lets a
	 * `<script>` tag on another origin read an answer that was made with the
	 * visitor's login cookie, so it is refused for the whole namespace,
	 * including routes added later.
	 *
	 * @since 0.37.3
	 *
	 * @param mixed           $result  The response an earlier filter gave, or null.
	 * @param WP_REST_Server  $server  The REST server.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's rest_pre_dispatch hook signature.
	 *
	 * @return mixed The earlier result, an error for a JSONP request to a GatherPress route, or null.
	 */
	public function refuse_jsonp( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		$namespace = sprintf( '/%s', GATHERPRESS_REST_NAMESPACE );
		$route     = $request->get_route();

		if (
			null !== $result
			|| null === $request->get_param( '_jsonp' )
			|| ( $namespace !== $route && ! str_starts_with( $route, $namespace . '/' ) )
		) {
			return $result;
		}

		return new WP_Error(
			'gatherpress_rest_jsonp_disabled',
			__( 'GatherPress routes do not answer as JSONP.', 'gatherpress' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Sends an RSVP posted without JavaScript back to the page it came from.
	 *
	 * The RSVP block's no-JavaScript form (see
	 * `Blocks\Rsvp::submit_rsvp_without_javascript()`) posts to the RSVP
	 * route with a `gatherpress_redirect` URL. Rather than the JSON a script
	 * reads, the browser gets a 303 to that URL. A failed RSVP adds
	 * `Blocks\Rsvp::ERROR_QUERY_ARG`, so the block can say so. That
	 * includes a stale nonce, which WordPress rejects before the route's
	 * callback runs, so this runs on `rest_post_dispatch`, after every
	 * outcome. A URL on another host is ignored.
	 *
	 * @since 0.37.0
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
			$redirect = add_query_arg( Rsvp_Block::ERROR_QUERY_ARG, (int) $request->get_param( 'post_id' ), $redirect );
		}

		$response->set_status( 303 );
		$response->header( 'Location', $redirect );

		return $response;
	}

	/**
	 * Registers the event status as a REST field on every post type that supports events.
	 *
	 * The status lives in the _gatherpress_event_status taxonomy so events can
	 * be filtered by it, but a taxonomy reaches the block editor as an array of
	 * term ids. This field keeps the editor's contract a plain slug, so the
	 * status panel stays a SelectControl and the taxonomy stays an
	 * implementation detail with a single write path through Event\Status::set().
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function register_status_field(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			register_rest_field(
				$post_type,
				'gatherpress_status',
				array(
					'get_callback'    => static function ( array $post ): string {
						return ( new Event_Status( (int) $post['id'] ) )->get();
					},
					'update_callback' => static function ( $value, WP_Post $post ) {
						if ( ! current_user_can( 'edit_post', $post->ID ) ) {
							return new WP_Error(
								'gatherpress_status_forbidden',
								__( 'Sorry, you are not allowed to set the status of this event.', 'gatherpress' ),
								array( 'status' => rest_authorization_required_code() )
							);
						}

						if ( ! ( new Event_Status( $post->ID ) )->set( sanitize_key( (string) $value ) ) ) {
							return new WP_Error(
								'gatherpress_status_not_saved',
								__( 'The status of this event could not be saved.', 'gatherpress' ),
								array( 'status' => 500 )
							);
						}

						return true;
					},
					'schema'          => array(
						'description' => __( 'The operational status of the event.', 'gatherpress' ),
						'type'        => 'string',
						'enum'        => Event_Status::slugs( $post_type ),
						'context'     => array( 'view', 'edit' ),
					),
				)
			);
		}
	}

	/**
	 * Registers REST API endpoints for GatherPress events.
	 *
	 * Registers various REST API endpoints for interacting with GatherPress events.
	 * The registered routes include endpoints for event creation, retrieval, updating, and deletion.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function register_endpoints(): void {
		// All event routes.
		$routes = $this->get_event_routes();

		foreach ( $routes as $route ) {
			register_rest_route(
				sprintf( '%s/event', GATHERPRESS_REST_NAMESPACE ),
				sprintf( '/%s', $route['route'] ),
				$route['args']
			);
		}
	}

	/**
	 * Get the event routes.
	 *
	 * Retrieves an array of REST API routes for GatherPress events.
	 *
	 * @since 0.34.0
	 *
	 * @return array<int, RouteDefinition> An array of route definitions for GatherPress events.
	 */
	protected function get_event_routes(): array {
		return array(
			$this->email_route(),
			$this->rsvp_route(),
			$this->rsvp_form_route(),
			$this->rsvp_status_html_route(),
			$this->rsvp_responses_route(),
			$this->nonce_route(),
		);
	}

	/**
	 * Define the REST route for sending event-related emails.
	 *
	 * This method sets up the REST route for sending emails related to an event.
	 *
	 * @since 0.34.0
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function email_route(): array {
		return array(
			'route' => 'email',
			'args'  => array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'email' ),
				'permission_callback' => static function ( WP_REST_Request $request ): bool {
					// Per-post check: only users who can edit *this* event may
					// send emails about it. Mirrors the meta auth_callback
					// model so a non-owner Author can't blast emails about
					// someone else's event via this route.
					$post_id = (int) $request['post_id'];

					if ( ! current_user_can( Event::edit_capability(), $post_id ) ) {
						return false;
					}

					$send = (array) $request['send'];

					return empty( $send['all'] )
						|| self::can_email_all_users( (string) get_post_type( $post_id ) );
				},
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'message' => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'subject' => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'send'    => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'send' ),
					),
				),
			),
		);
	}

	/**
	 * Whether the current user can email every user on the site about an event.
	 *
	 * Emailing all users reaches far beyond the event's own attendees, so it
	 * takes the post type's `edit_others_posts`, as Editors and Administrators
	 * have, on top of the right to edit the event.
	 *
	 * @since 0.36.1
	 *
	 * @param string $post_type The event's post type.
	 *
	 * @return bool Whether the current user can email all users.
	 */
	public static function can_email_all_users( string $post_type ): bool {
		$post_type_object = get_post_type_object( $post_type );

		return null !== $post_type_object && current_user_can( $post_type_object->cap->edit_others_posts );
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
	protected function can_manage_rsvp( int $post_id, int $user_id, Rsvp $rsvp ): bool {
		return current_user_can( Event::edit_capability(), $post_id )
			&& (
				null !== $rsvp->get( $user_id )
				|| self::can_email_all_users( (string) get_post_type( $post_id ) )
			);
	}

	/**
	 * Whether a request may read the nonce.
	 *
	 * Only the site's own origin may, and never as JSONP. Core honors
	 * `?_method=POST` on a GET, so a `<script>` tag on another origin of the
	 * same site can reach a POST route, and a `<script>` request carries no
	 * `Origin` header. `_jsonp` is the only way such a page reads the answer.
	 *
	 * @since 0.37.2
	 *
	 * @param WP_REST_Request $request The REST API request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool True when the request may read the nonce.
	 */
	public static function can_read_nonce( WP_REST_Request $request ): bool {
		return null === $request->get_param( '_jsonp' ) && Utility::is_same_origin_request();
	}

	/**
	 * Define REST API route for generating nonce.
	 *
	 * Creates an endpoint that generates a fresh nonce for authenticated REST
	 * API requests. The nonce is for the site's own pages, so the endpoint
	 * only answers requests from the site's origin.
	 *
	 * @since 0.34.0
	 * @since 0.37.2 Answers POST only, so no cache stores a visitor's nonce, and never as JSONP.
	 *
	 * @return RouteDefinition Route configuration array.
	 */
	protected function nonce_route(): array {
		return array(
			'route' => 'nonce',
			'args'  => array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function () {
					// The site's own pages need no CORS headers to read the nonce.
					remove_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );

					// A nonce belongs to one visitor, so no cache may keep it. The
					// script asks once per page and keeps the answer in memory.
					nocache_headers();

					// Ensure proper user authentication for nonce generation.
					Utility::ensure_user_authentication();

					$response = array(
						'nonce' => wp_create_nonce( 'wp_rest' ),
					);

					return new WP_REST_Response( $response );
				},
				'permission_callback' => array( self::class, 'can_read_nonce' ),
			),
		);
	}

	/**
	 * Define the REST route for updating event RSVP status.
	 *
	 * This method sets up the REST route for updating the RSVP status of an event.
	 *
	 * @since 0.34.0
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
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'status'  => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'rsvp_status' ),
					),
					// The attendee manager sends it with a removal that keeps the member from RSVPing again.
					'block'   => array(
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
	 * @since 0.34.0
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
							return is_email( $param );
						},
					),
					'gatherpress_form_schema_id'       => array(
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
	 * @since 0.34.0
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
	 * @since 0.34.0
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
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
				),
			),
		);
	}

	/**
	 * Permission callback gating read access to an event's RSVP roster.
	 *
	 * Mirrors the visibility of the event page itself: a published roster is
	 * public (subject to any password gate), while other statuses require read
	 * access to the specific event. Editors keep access in every state.
	 *
	 * @since 0.35.1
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
	 * @since 0.35.1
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
	 * @since 0.37.2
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
	 * Send an event email notification to members.
	 *
	 * This method allows sending an email notification about a specific event to members.
	 * It checks the user's capability to edit posts before initiating the email sending process.
	 * If the user doesn't have the required capability, the method returns a response with 'success' set to false.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_REST_Request $request Contains data from the request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response indicating the success of the email scheduling process.
	 */
	public function email( WP_REST_Request $request ): WP_REST_Response {
		$params   = $request->get_params();
		$response = array(
			'success' => Email::get_instance()->send_emails(
				intval( $params['post_id'] ),
				$params['send'],
				$params['message'] ?? '',
				$params['subject'] ?? ''
			),
		);

		return new WP_REST_Response( $response );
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
	 * @since 0.34.0
	 * @since 0.37.2 Sends the roster without IDs, times or identity details to whoever cannot edit the event.
	 * @since 0.37.4    With `block`, from someone who moderates RSVPs, an organizer's removal keeps the member from
	 *               RSVPing again.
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
		$params          = $request->get_params();
		$success         = false;
		$current_user_id = get_current_user_id();
		$blog_id         = get_current_blog_id();
		$user_id         = isset( $params['user_id'] ) ? intval( $params['user_id'] ) : $current_user_id;
		$post_id         = intval( $params['post_id'] );
		$status          = sanitize_key( $params['status'] );
		$guests          = intval( $params['guests'] ?? $params['gatherpress_rsvp_guests'] ?? 0 );
		$anonymous       = intval( $params['anonymous'] ?? $params['gatherpress_rsvp_anonymous'] ?? 0 );
		$event           = new Event( $post_id );
		$rsvp            = new Rsvp( $post_id );

		// If managing user is adding someone to an event.
		$is_managing_other = false;
		if (
			$current_user_id &&
			$user_id &&
			$current_user_id !== $user_id
		) {
			if ( $this->can_manage_rsvp( $post_id, $user_id, $rsvp ) ) {
				$is_managing_other = true;
				$this->manage_as_organizer( $rsvp, (bool) ( $params['block'] ?? false ) );
			} else {
				$user_id = 0;
			}
		} else {
			$user_id = $current_user_id;
		}

		// Auto-join the current blog when the RSVP target is not yet a member.
		// A user RSVPing *themselves* joins as a subscriber (the open-RSVP
		// across-network flow). Enrolling *another* user is a higher-privilege
		// action: `edit_post` lets an editor manage attendees, but adding users
		// to a site is gated by `promote_users` in WordPress, so require that
		// capability here and confirm the target is a real user before creating
		// any membership.
		if (
			intval( $user_id )
			&& ! ( new Event_Status( $post_id ) )->is_canceled()
			&& ! is_user_member_of_blog( $user_id )
			&& ( ! $is_managing_other || ( current_user_can( 'promote_users' ) && get_userdata( $user_id ) ) )
		) {
			add_user_to_blog( $blog_id, $user_id, 'subscriber' );
		}

		$user_identifier = $user_id;

		// The session cookie speaks for the visitor's own RSVP, never for an
		// attendee an organizer is managing.
		$rsvp_token = $is_managing_other ? null : Token::from_cookie( $post_id );

		if ( $rsvp_token ) {
			$user_identifier = $rsvp_token->get_email();
		}

		// A magic-link token supplies an email address; every other path supplies a user ID,
		// so each identifier is checked against the one thing it can be.
		if (
			$this->is_valid_rsvp_identifier( $user_identifier )
			&& ! ( new Event_Status( $post_id ) )->is_canceled()
			&& ! $event->has_event_past()
		) {
			if ( 'attending' !== $status ) {
				$guests = 0;
			}

			$user_record = $rsvp->save( $user_identifier, $status, $anonymous, $guests );
			$status      = $user_record['status'];
			$guests      = $user_record['guests'];

			if ( in_array( $status, Status::values(), true ) ) {
				$success = true;
			}
		}

		// A magic-link token arrives in the body, not the URL, so pass its email along.
		$token_email = is_string( $user_identifier ) ? $user_identifier : null;

		// A token authorizes the RSVP change, not the roster: a caller who cannot
		// read the attendee list gets the counts the block needs, as on the RSVP form route.
		$responses = Event::can_read_rsvps( $post_id )
			? $this->roster_for_viewer( $rsvp->responses(), $post_id )
			: $this->rsvp_response_counts( $rsvp->responses() );

		$response = array(
			'event_id'    => $post_id,
			'success'     => $success,
			'status'      => $status,
			'guests'      => $guests,
			'anonymous'   => $anonymous,
			'responses'   => $responses,
			'online_link' => $event->maybe_get_online_event_link( $token_email ),
		);

		return new WP_REST_Response( $response );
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
	 * @since 0.34.0
	 * @since 0.37.2 Sends the roster without IDs, times or identity details to whoever cannot edit the event.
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

		$status     = $params['status'];
		$block_data = json_decode( $params['block_data'], true );
		$rsvp       = new Rsvp( $post_id );
		$responses  = $rsvp->responses();
		$content    = '';
		// @todo set this up...
		$args = array(
			'limit_enabled' => (bool) $params['limit_enabled'],
			'limit'         => (int) $params['limit'],
		);

		if ( ! empty( $responses[ $status ] ) ) {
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
	 * @since 0.34.0
	 * @since 0.37.2 The success body leaves out `comment_id`.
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
			'gatherpress_form_schema_id'       => $request->get_param( 'gatherpress_form_schema_id' ),
		);

		// Add custom fields to data.
		foreach ( $params as $key => $value ) {
			if ( str_starts_with( $key, 'gatherpress_custom_' ) ) {
				$data[ $key ] = $value;
			}
		}

		// Also include custom fields defined in form schema.
		$form_schema_id = $data['gatherpress_form_schema_id'] ?? '';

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
		// event is not viewable, its password hasn't been entered, open RSVP is
		// disabled, the submission did not come from an RSVP Form shown for the
		// event, or the event has already passed. The password check is the
		// one wp-comments-post.php makes, which process_rsvp() skips.
		$event     = new Event( $data['post_id'] );
		$rsvp      = new Rsvp( $data['post_id'] );
		$signature = $request->get_param( Rsvp_Form::SIGNATURE_FIELD );
		$signature = is_string( $signature ) ? $signature : '';
		$bail      = null;

		if ( ! Event::is_viewable( $data['post_id'] ) ) {
			$bail = array( __( 'Event not found.', 'gatherpress' ), 404 );
		} elseif ( post_password_required( $data['post_id'] ) ) {
			$bail = array( __( 'Enter the event password to RSVP.', 'gatherpress' ), 403 );
		} elseif ( ! $rsvp->is_enabled() ) {
			$bail = array( __( 'RSVP is disabled for this event.', 'gatherpress' ), 403 );
		} elseif (
			! $rsvp->allows_open_rsvp()
			|| ! Rsvp_Form::accepts_submission( (int) $data['post_id'], $signature )
		) {
			$bail = array( __( 'Open RSVP is disabled for this event.', 'gatherpress' ), 403 );
		} elseif ( ( new Event_Status( (int) $data['post_id'] ) )->is_canceled() ) {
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
	 * @since 0.34.0
	 * @since 0.37.2 Sends the roster without IDs, times or identity details to whoever cannot edit the event.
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

		if ( post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			$success   = true;
			$rsvp      = new Rsvp( $post_id );
			$responses = $this->roster_for_viewer( $rsvp->responses(), $post_id );
		}

		$response = array(
			'success' => $success,
			'data'    => $responses,
		);

		return new WP_REST_Response( $response );
	}


	/**
	 * Prepare event data for the response.
	 *
	 * This method prepares and enhances the event data for the response object.
	 * It retrieves additional meta information, such as the online event link, based on specific conditions.
	 * The enhanced data is then added to the response.
	 *
	 * @since 0.34.0
	 * @since 0.35.4 Added the `$post` parameter.
	 *
	 * @param WP_REST_Response $response The response object containing event data.
	 * @param WP_Post|null     $post     The event the response was prepared for.
	 *
	 * @return WP_REST_Response The response object with enhanced event data.
	 */
	public function prepare_event_data( WP_REST_Response $response, ?WP_Post $post = null ): WP_REST_Response {
		// Core hands the filter the post itself, so the event is known even when
		// another plugin filters `id` out of the response body. The body is the
		// fallback for a direct caller: bail rather than emit an undefined-key
		// notice and construct Event( 0 ), which would silently do nothing.
		$post_id = $post instanceof WP_Post ? $post->ID : (int) ( $response->data['id'] ?? 0 );

		if ( ! $post_id ) {
			return $response;
		}

		$event = new Event( $post_id );

		// Retrieve the online event link only if:
		// - The user is attending the event.
		// - The event is in the future.
		// - The code is not in an admin context.
		$online_event_link = $event->maybe_get_online_event_link();

		$response->data['meta']['online_event_link'] = $online_event_link;

		// The link's own meta key is registered with `show_in_rest`, and core
		// hands a registered value to everyone who can read the post, since
		// `auth_callback` gates writes rather than reads. Give that key the
		// same answer, so a viewer gets the link on the terms the event sets
		// while the editor still loads what it has to save.
		if (
			array_key_exists( 'gatherpress_online_event_link', $response->data['meta'] ?? array() )
			&& ! current_user_can( Event::edit_capability(), $post_id )
		) {
			$response->data['meta']['gatherpress_online_event_link'] = $online_event_link;
		}

		return $response;
	}

	/**
	 * Determines if a given RSVP user identifier is valid.
	 *
	 * A magic-link token supplies an email address; every other path supplies a user ID,
	 * so each identifier is checked against the one thing it can be.
	 *
	 * @since 0.37.0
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
}
