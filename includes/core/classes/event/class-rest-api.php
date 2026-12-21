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
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Form;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Setup;
use GatherPress\Core\Rsvp\Response\Serializer;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WeakMap;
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
 * @phpstan-import-type RsvpRecord from Rsvp
 * @phpstan-import-type RsvpSaveDefault from Rsvp
 */
final class Rest_Api {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The dates events showed before each request picked its own, by request.
	 *
	 * @since TBD
	 *
	 * @var WeakMap<WP_REST_Request<array<string, mixed>>, array<int, array{0: int, 1: array<string, string>|null}>>
	 */
	protected WeakMap $shown_dates;

	/**
	 * Comment meta key that keeps the order of the last save of an RSVP, by page.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	public const SAVE_ORDER_META_KEY = 'gatherpress_rsvp_save_order';

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.34.0
	 */
	protected function __construct() {
		$this->shown_dates = new WeakMap();
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.34.0
	 * @since TBD    Restores the dates RSVP requests showed.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
		add_action( 'rest_api_init', array( $this, 'register_status_field' ) );
		add_filter( sprintf( 'rest_prepare_%s', Event::POST_TYPE ), array( $this, 'prepare_event_data' ), 10, 2 );
		add_filter( 'rest_post_dispatch', array( $this, 'redirect_rsvp_form_submission' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_shown_dates' ), 10, 3 );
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
	 * @since TBD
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
	 * @since TBD    Adds the route the email modal reads a repeating event's dates from.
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
			$this->email_dates_route(),
		);
	}

	/**
	 * Define the REST route for sending event-related emails.
	 *
	 * This method sets up the REST route for sending emails related to an event.
	 *
	 * @since 0.34.0
	 * @since TBD    Takes the date of a repeating event.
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
					'post_id'       => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'message'       => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
					'subject'       => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'send'          => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'send' ),
					),
					'change'        => array(
						'required'          => false,
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'change_token'  => array(
						'required' => false,
						'type'     => 'string',
					),
					'recurrence_id' => self::email_recurrence_id_arg(),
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
	 * @since TBD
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
	 * @since TBD    Answers POST only, so no cache stores a visitor's nonce, and never as JSONP.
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
	 * @since TBD    Takes the date of a repeating event.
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
	 * @since TBD    Takes the date of a repeating event.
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
	 * @since 0.34.0
	 * @since TBD    Takes the date of a repeating event.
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
	 * @since 0.34.0
	 * @since TBD    Takes the date of a repeating event.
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
	 * Define the REST route the email modal reads a repeating event's dates with RSVPs from.
	 *
	 * Read when the modal opens, so a date that got RSVPs, or rules that
	 * changed, since the editor loaded are offered as they are now.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function email_dates_route(): array {
		return array(
			'route' => 'email-dates',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'email_dates' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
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
	 * A repeating event's dates with RSVPs, as the email modal offers them.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The dates as `value` and `label` options, or none for an event not kept per date.
	 */
	public function email_dates( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( Occurrence_Link::get_instance()->date_options( (int) $request['post_id'] ) );
	}

	/**
	 * The `recurrence_id` arg the email route takes: a date of a repeating event with RSVPs.
	 *
	 * Unlike the RSVP routes, a date the schedule no longer has is accepted
	 * while it has RSVPs, so its attendees can be told. A date a schedule
	 * change moved is named by its old ID too. Only a requester who may edit
	 * the event has the date checked, so no one else learns its dates.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The arg's definition.
	 */
	protected static function email_recurrence_id_arg(): array {
		return array(
			'required'          => false,
			'type'              => 'string',
			'validate_callback' => static function ( $value, WP_REST_Request $request ): bool {
				$post_id = (int) $request->get_param( 'post_id' );
				$link    = Occurrence_Link::get_instance();

				if ( ! is_string( $value ) || ! current_user_can( Event::edit_capability(), $post_id ) ) {
					return is_string( $value );
				}

				return in_array( $link->current_id( $post_id, $value ), $link->dates_with_rsvps( $post_id ), true );
			},
		);
	}

	/**
	 * The `recurrence_id` arg the RSVP routes take: the date of a repeating event.
	 *
	 * A date the event doesn't have fails validation, so the request is
	 * refused rather than saved for another date. So does any date for an
	 * event whose RSVPs aren't kept per date, as one that stopped repeating
	 * since the page was loaded, since only a repeating event's page sends one.
	 *
	 * WordPress validates args before it checks permission, so the date is
	 * only checked for a requester who may use the event's RSVPs: one who
	 * can read them, or who holds a magic link for the event. Anyone else
	 * is refused the same way whatever the date, rather than learning
	 * which dates a private or draft event has.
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

				// Without access the request is refused anyway, and the date must not tell it anything.
				if ( ! Event::can_read_rsvps( $post_id ) && ! Token::from_cookie( $post_id ) ) {
					return true;
				}

				// An occurrence's old ID, from a page left open across a schedule change, still names it.
				return $link->applies_to( $post_id )
					&& $link->has_date( $post_id, $link->current_id( $post_id, $value ) );
			},
		);
	}

	/**
	 * Make the date a request names the one its event shows, for a repeating event.
	 *
	 * Whether the event has passed is then that date's. Without a date the
	 * event shows its usual one, its first. The date was validated with the
	 * request's other args, and is returned, so the request's RSVPs are read
	 * and written for it, and refused if it went away since.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event post ID.
	 * @param WP_REST_Request $request The request.
	 * @param string          $param   The request param holding the date.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return string|null The date asked for, or null without one.
	 */
	protected function show_requested_date(
		int $post_id,
		WP_REST_Request $request,
		string $param = 'recurrence_id'
	): ?string {
		$date = $request->get_param( $param );
		$link = Occurrence_Link::get_instance();

		if ( ! is_string( $date ) ) {
			return null;
		}

		// Returned even for an event that stopped repeating after validation, so storage refuses it.
		if ( ! $link->applies_to( $post_id ) ) {
			return $date;
		}

		$shown                         = $this->shown_dates[ $request ] ?? array();
		$previous                      = Current_Occurrence::get_instance()->replace( $post_id, null );
		$shown[]                       = array( $post_id, $previous );
		$this->shown_dates[ $request ] = $shown;

		$link->show( $post_id, $date );

		return $date;
	}

	/**
	 * Put back the dates events showed before a request picked its own.
	 *
	 * Hooked to `rest_request_after_callbacks`, which runs after each request
	 * a batch or `rest_do_request()` dispatches, whatever the outcome, so a
	 * later request without a date doesn't read this one's. Only the request
	 * that ends puts back its own, so one dispatched inside another, such as
	 * from a comment hook, leaves the outer request's date.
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
	public function restore_shown_dates( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		foreach ( array_reverse( $this->shown_dates[ $request ] ?? array() ) as list( $post_id, $previous ) ) {
			Current_Occurrence::get_instance()->replace( $post_id, $previous );
		}

		unset( $this->shown_dates[ $request ] );

		return $response;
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
	 * With `change`, the message is about the change the last save detected.
	 * `Event\Change::send()` decides who gets it and refuses when there is no
	 * such change, so the request cannot skip the opt-in on its own.
	 *
	 * @since 0.34.0
	 * @since TBD    Accepts `change`, and sends to one date of a repeating event, which RSVP recipients need.
	 *
	 * @param WP_REST_Request $request Contains data from the request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The response indicating the success of the email scheduling process, or an
	 *                                   error for a change message with no change to send, or for RSVP recipients
	 *                                   of a repeating event without a date.
	 */
	public function email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$params = $request->get_params();

		// The server picks a change message's recipients, every date's included, so it needs no date.
		if ( ! empty( $params['change'] ) ) {
			$result = Change::get_instance()->send(
				intval( $params['post_id'] ),
				! empty( $params['send']['not_attending'] ),
				$params['message'] ?? '',
				$params['subject'] ?? '',
				isset( $params['change_token'] ) ? (string) $params['change_token'] : null
			);

			return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'success' => $result ) );
		}

		$send    = (array) $params['send'];
		$to_rsvp = array() !== array_filter(
			array_intersect_key( $send, array_flip( array( 'attending', 'waiting_list', 'not_attending' ) ) )
		);

		// Each date of a repeating event has its own RSVPs, so an email to them is about one date.
		if (
			$to_rsvp
			&& empty( $params['recurrence_id'] )
			&& Occurrence_Link::get_instance()->applies_to( intval( $params['post_id'] ) )
		) {
			return new WP_Error(
				'gatherpress_email_needs_date',
				__( 'Choose a date to email its RSVPs.', 'gatherpress' ),
				array( 'status' => 400 )
			);
		}

		$response = array(
			'success' => Email::get_instance()->send_emails(
				intval( $params['post_id'] ),
				$params['send'],
				$params['message'] ?? '',
				$params['subject'] ?? '',
				$params['recurrence_id'] ?? null
			),
		);

		return new WP_REST_Response( $response );
	}

	/**
	 * Update the RSVP status for a user to an event.
	 *
	 * This method handles the update of the RSVP status for a user to an event, including handling guest count.
	 * It checks the user's permissions and the event's status to ensure a valid update. If the update is successful,
	 * it returns relevant information, including the updated status, guest count, and responses.
	 *
	 * @since 0.34.0
	 * @since TBD    Saves the RSVP for the requested date of a repeating event, and names that date in the response.
	 * @since TBD    Sends the roster without IDs, times or identity details to whoever cannot edit the event.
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
		$date            = $this->show_requested_date( $post_id, $request );
		$event           = new Event( $post_id );
		$rsvp            = new Rsvp( $post_id, $date );

		// If managing user is adding someone to an event.
		$is_managing_other = false;
		if (
			$current_user_id &&
			$user_id &&
			$current_user_id !== $user_id
		) {
			if ( $this->can_manage_rsvp( $post_id, $user_id, $rsvp ) ) {
				$is_managing_other = true;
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

			$requested   = $status;
			$user_record = $this->save_in_order( $rsvp, $user_identifier, $params, $status, $anonymous, $guests );
			$status      = $user_record['status'];
			$guests      = $user_record['guests'];
			$anonymous   = (int) $user_record['anonymous'];

			// The save follows a date a schedule change moved meanwhile, so the response reads that date's RSVPs.
			if ( null !== $date ) {
				$rsvp = new Rsvp( $post_id, Occurrence_Link::get_instance()->current_id( $post_id, $date ) );
			}

			// A failed save and a removal both return the default record, which names no event,
			// so a removal succeeded when the person no longer has an RSVP.
			$removed = Status::NO_STATUS->value === $requested
				&& $rsvp->has_date()
				&& null === $rsvp->get( $user_identifier );
			$saved   = 0 !== (int) $user_record['post_id'] || $removed;
			$success = in_array( $status, Status::values(), true ) && $saved;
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

		return new WP_REST_Response( $this->with_date_label( $response, $event, $post_id, $date ) );
	}

	/**
	 * Name the date an RSVP was saved for, so the announcement can say it.
	 *
	 * Two dates of one repeating event can share a page. The label is the
	 * saved occurrence's start, read from the occurrence rather than its key,
	 * since a moved occurrence can keep its key, and a schedule change during
	 * the request can move the RSVP to another key.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $response The RSVP response.
	 * @param Event                $event    The event.
	 * @param int                  $post_id  The event post ID.
	 * @param string|null          $date     The date asked for, or null for an event whose RSVPs aren't kept per date.
	 *
	 * @return array<string, mixed> The response, with `date_label` after a save for a date: the start, or null when
	 *                              no occurrence has the key or the label is empty.
	 */
	protected function with_date_label( array $response, Event $event, int $post_id, ?string $date ): array {
		if ( null === $date || true !== $response['success'] ) {
			return $response;
		}

		$key   = Occurrence_Link::get_instance()->current_id( $post_id, $date );
		$label = (string) $event->occurrences()->find( $key )?->label();

		$response['date_label'] = '' === $label ? null : $label;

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
	 * @since 0.34.0
	 * @since TBD    Renders the requested date's RSVPs of a repeating event.
	 * @since TBD    Sends the roster without IDs, times or identity details to whoever cannot edit the event.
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

		$date       = $this->show_requested_date( $post_id, $request );
		$status     = $params['status'];
		$block_data = json_decode( $params['block_data'], true );
		$rsvp       = new Rsvp( $post_id, $date );
		$responses  = $rsvp->responses();
		$content    = '';
		// @todo set this up...
		$args = array(
			'limit_enabled' => (bool) ( $params['limit_enabled'] ?? false ),
			'limit'         => (int) ( $params['limit'] ?? 0 ),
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
	 * @since TBD    Saves the RSVP for the requested date of a repeating event. The success body leaves out
	 *               `comment_id`.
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

		$date = $this->show_requested_date( (int) $data['post_id'], $request, Occurrence_Link::FORM_FIELD );

		// Pre-flight: bail with a structured error before processing if the
		// event is not viewable, its password hasn't been entered, the date
		// asked for went away, open RSVP is disabled, the submission did not
		// come from an RSVP Form shown for the event, or the event is canceled
		// or has already passed. The password check is the one
		// wp-comments-post.php makes, which process_rsvp() skips.
		$event     = new Event( $data['post_id'] );
		$rsvp      = new Rsvp( $data['post_id'], $date );
		$signature = $request->get_param( Rsvp_Form::SIGNATURE_FIELD );
		$signature = is_string( $signature ) ? $signature : '';
		$bail      = null;

		if ( ! Event::is_viewable( $data['post_id'] ) ) {
			$bail = array( __( 'Event not found.', 'gatherpress' ), 404 );
		} elseif ( post_password_required( $data['post_id'] ) ) {
			$bail = array( __( 'Enter the event password to RSVP.', 'gatherpress' ), 403 );
		} elseif ( ! $rsvp->has_date() ) {
			$bail = array(
				__( 'That date is no longer on the schedule. Reload to choose another.', 'gatherpress' ),
				409,
			);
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
	 * @since TBD    Returns the requested date's RSVPs of a repeating event.
	 * @since TBD    Sends the roster without IDs, times or identity details to whoever cannot edit the event.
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

		$date = $this->show_requested_date( $post_id, $request );

		if ( post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			$success   = true;
			$rsvp      = new Rsvp( $post_id, $date );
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
	 * Saves the RSVP unless a newer save from the same page is already stored.
	 *
	 * Saves from the RSVP block send the page they come from and their order on
	 * that page. A save can reach the server before an earlier one, such as a
	 * guest count sent as the page is left, or a status change right after a guest
	 * count, so the earlier one must not overwrite it (#2641). Saves from another
	 * page or device are never ignored, and a save without an order always goes
	 * through. The order is stored before the save, so a newer save that comes in
	 * meanwhile sees it.
	 *
	 * @since TBD
	 *
	 * @param Rsvp                 $rsvp       The event's RSVP object.
	 * @param string|int           $identifier The user ID or email address.
	 * @param array<string, mixed> $params     The request parameters.
	 * @param string               $status     The RSVP status.
	 * @param int                  $anonymous  Whether the RSVP is anonymous.
	 * @param int                  $guests     The number of guests.
	 *
	 * @return RsvpRecord|RsvpSaveDefault The saved RSVP, or the stored one when this save is older.
	 */
	private function save_in_order(
		Rsvp $rsvp,
		string|int $identifier,
		array $params,
		string $status,
		int $anonymous,
		int $guests
	): array {
		$page  = sanitize_text_field( (string) ( $params['save_page'] ?? '' ) );
		$order = absint( $params['save_order'] ?? 0 );
		$state = ( '' !== $page && $order ) ? $rsvp->find( $identifier ) : null;

		if ( null === $state ) {
			return $rsvp->save( $identifier, $status, $anonymous, $guests );
		}

		$comment_id = (int) $state->comment->comment_ID;
		$stored     = get_comment_meta( $comment_id, self::SAVE_ORDER_META_KEY, true );
		$orders     = is_array( $stored ) ? $stored : array();

		if ( $order <= (int) ( $orders[ $page ] ?? 0 ) ) {
			return Serializer::to_array( $state );
		}

		// Keeps the pages that saved last, so a save from one tab does not drop another tab's order.
		unset( $orders[ $page ] );
		$orders[ $page ] = $order;

		update_comment_meta( $comment_id, self::SAVE_ORDER_META_KEY, array_slice( $orders, -5, null, true ) );

		return $rsvp->save( $identifier, $status, $anonymous, $guests );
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
