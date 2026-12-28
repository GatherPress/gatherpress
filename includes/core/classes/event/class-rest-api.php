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

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Nearby as Nearby_Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Fields;
use GatherPress\Core\Event\Occurrence\Row as Occurrence_Row;
use GatherPress\Core\Event\Occurrence\Titles as Occurrence_Titles;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Rest_Api.
 *
 * Responsible for registering and managing the event REST API endpoints used
 * by the GatherPress plugin. It provides methods for defining routes,
 * handling requests, and delivering responses via the WordPress REST API
 * infrastructure. The RSVP routes, which share the `/event` path, belong to
 * `Rsvp\Rest_Api`.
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
	 * @since TBD    Adds the route the email modal reads a repeating event's occurrences from.
	 * @since TBD    Adds the route the event editor searches a repeating event's occurrences to come with.
	 * @since TBD    Adds the routes the admin event list picks a repeating event's date with.
	 * @since TBD    Adds the route the Occurrence Selector block previews a repeating event's occurrences with.
	 * @since TBD    Adds the route the event editor renames a repeating event's past occurrences with.
	 *
	 * @return array<int, RouteDefinition> An array of route definitions for GatherPress events.
	 */
	protected function get_event_routes(): array {
		return array(
			$this->email_route(),
			$this->nonce_route(),
			$this->email_occurrences_route(),
			$this->occurrences_route(),
			Occurrence_Row::get_instance()->occurrences_route(),
			Occurrence_Row::get_instance()->row_route(),
			Nearby_Occurrences::route(),
			Occurrence_Titles::get_instance()->route(),
		);
	}

	/**
	 * Define the REST route for sending event-related emails.
	 *
	 * This method sets up the REST route for sending emails related to an event.
	 *
	 * @since 0.34.0
	 * @since TBD    Takes the occurrence of a repeating event.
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
	 * Define the REST route the email modal reads a repeating event's occurrences with RSVPs from.
	 *
	 * Read when the modal opens, so an occurrence that got RSVPs, or rules that
	 * changed, since the editor loaded are offered as they are now.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function email_occurrences_route(): array {
		return array(
			'route' => 'email-occurrences',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'email_occurrences' ),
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
	 * Define the REST route the event editor searches a repeating event's occurrences to come with.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	protected function occurrences_route(): array {
		return array(
			'route' => 'occurrences',
			'args'  => array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( Occurrence_Editor::get_instance(), 'occurrences' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
				),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'search'  => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			),
		);
	}

	/**
	 * A repeating event's occurrences with RSVPs, as the email modal offers them.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The occurrences as `value` and `label` options, or none for an event not kept per
	 *                          occurrence.
	 */
	public function email_occurrences( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( Occurrence_Link::get_instance()->occurrence_options( (int) $request['post_id'] ) );
	}

	/**
	 * The `recurrence_id` arg the email route takes: an occurrence of a repeating event with RSVPs.
	 *
	 * Unlike the RSVP routes, an occurrence the schedule no longer has is accepted
	 * while it has RSVPs, so its attendees can be told. An occurrence a schedule
	 * change moved is named by its old ID too. Only a requester who may edit
	 * the event has the occurrence checked, so no one else learns its occurrences.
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

				return in_array(
					$link->current_id( $post_id, $value ),
					$link->occurrences_with_rsvps( $post_id ),
					true
				);
			},
		);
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
	 * @since TBD    Accepts `change`, and sends to one occurrence of a repeating event, which RSVP recipients need.
	 *
	 * @param WP_REST_Request $request Contains data from the request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The response indicating the success of the email scheduling process, or an
	 *                                   error for a change message with no change to send, or for RSVP recipients
	 *                                   of a repeating event without an occurrence.
	 */
	public function email( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$params = $request->get_params();

		// The server picks a change message's recipients. A recurrence ID says the change is to that occurrence,
		// whose override holds it. Without an override there is no change, which `send()` refuses.
		if ( ! empty( $params['change'] ) ) {
			$post_id = intval( $params['post_id'] );
			$key     = (string) ( $params['recurrence_id'] ?? '' );
			$result  = Change::get_instance()->send(
				'' === $key
					? $post_id
					: (int) Occurrence_Overrides::get_instance()->find(
						$post_id,
						// A schedule change since the message was opened can have moved the occurrence.
						Occurrence_Link::get_instance()->current_id( $post_id, $key )
					)?->ID,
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

		// Each occurrence of a repeating event has its own RSVPs, so an email to them is about one occurrence.
		if (
			$to_rsvp
			&& empty( $params['recurrence_id'] )
			&& Occurrence_Link::get_instance()->applies_to( intval( $params['post_id'] ) )
		) {
			return new WP_Error(
				'gatherpress_email_needs_occurrence',
				__( 'Choose an occurrence to email its RSVPs.', 'gatherpress' ),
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
	 * Prepare event data for the response.
	 *
	 * This method prepares and enhances the event data for the response object.
	 * It retrieves additional meta information, such as the online event link, based on specific conditions.
	 * The enhanced data is then added to the response. `Meta::register_online_event_meta()` hooks it for each post
	 * type with an online event link.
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

		// The link's own meta key is registered with `show_in_rest`, and core
		// hands a registered value to everyone who can read the post, since
		// `auth_callback` gates writes rather than reads. Give that key the
		// same answer, so a viewer gets the link on the terms the event sets
		// while the editor still loads what it has to save. A plugin can
		// register the key under another name in the REST API, even
		// `online_event_link`, so its value is read before that one is set.
		$name   = Rest_Fields::rest_names(
			(string) get_post_type( $post_id ),
			array( 'gatherpress_online_event_link' )
		)[0];
		$stored = $response->data['meta'][ $name ] ?? null;

		$response->data['meta']['online_event_link'] = $online_event_link;

		if ( null !== $stored ) {
			$response->data['meta'][ $name ] = current_user_can( Event::edit_capability(), $post_id )
				? $stored
				: $online_event_link;
		}

		return $response;
	}
}
