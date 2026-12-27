<?php
/**
 * Owns the event post-meta surface.
 *
 * Registers the read-only datetime / timezone meta on any post type that
 * declares `gatherpress-event-date` support, the read-only Geodata
 * standard (`geo_*`) meta on any post type that declares `gatherpress-venue`
 * (assignment) support, the RSVP settings on any post type that declares
 * `gatherpress-rsvp` support, and the online event link on any post type
 * that declares `gatherpress-online-event` support. Also owns the REST
 * readonly-strip filter that pairs with the `__return_false` auth
 * callbacks.
 *
 * Sibling singleton to `Event\Setup` — `Setup` keeps post-type
 * registration and date-formatting filters; `Meta` keeps everything
 * that touches `register_post_meta()`.
 *
 * @package GatherPress\Core\Event
 * @since 0.34.0
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Window_Offset;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Core\Venue\Visibility as Venue_Visibility;
use stdClass;
use WP_Block;
use WP_Post;
use WP_REST_Meta_Fields;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Meta.
 *
 * Singleton owning event post-meta registration. Hooks
 * `registered_post_type` so any post type that declares an event
 * support, including companion-plugin types, picks up that support's
 * meta in the same shape as the built-in event post type.
 *
 * @since 0.34.0
 */
final class Meta {

	/**
	 * Meta keys that give away a password-protected event's date and place.
	 *
	 * @since 0.36.1
	 * @var string[]
	 */
	const PASSWORD_PROTECTED_META = array(
		'gatherpress_datetime',
		'gatherpress_datetime_start',
		'gatherpress_datetime_start_gmt',
		'gatherpress_datetime_end',
		'gatherpress_datetime_end_gmt',
		'gatherpress_timezone',
		Rules::META_KEY,
		'geo_latitude',
		'geo_longitude',
		'geo_address',
	);

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Class constructor.
	 *
	 * @since 0.34.0
	 */
	public function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for event meta registration.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'registered_post_type', array( $this, 'register' ) );
		add_action( 'template_redirect', array( Geo_Sync::get_instance(), 'maybe_refresh_on_view' ) );
		add_action( 'wp_after_insert_post', array( Geo_Sync::get_instance(), 'on_event_saved' ), 10, 2 );
		add_filter( 'add_post_metadata', array( Rules::class, 'guard_write' ), 10, 3 );
		add_filter( 'update_post_metadata', array( Rules::class, 'guard_write' ), 10, 3 );
		add_filter( 'delete_post_metadata', array( Rules::class, 'guard_delete' ), 10, 5 );
		add_filter( 'block_bindings_source_value', array( $this, 'guard_online_event_link_binding' ), 10, 4 );
	}

	/**
	 * Registers event meta for any post type that declares the
	 * relevant supports:
	 *
	 * - `gatherpress-event-date` gets the datetime / timezone meta + the
	 *   REST readonly-strip filter.
	 * - `gatherpress-venue` gets the read-only Geodata meta.
	 * - `gatherpress-rsvp` gets the RSVP settings.
	 * - `gatherpress-online-event` gets the online event link + the REST
	 *   filter that withholds it from people who aren't attending.
	 *
	 * @since 0.34.0
	 * @since TBD    Registers the RSVP settings and online event link by support, not only for the built-in event.
	 *
	 * @param string $post_type The post type that was just registered.
	 *
	 * @return void
	 */
	public function register( string $post_type ): void {
		if ( post_type_supports( $post_type, Event::SUPPORT ) ) {
			$this->register_event_date_meta( $post_type );
		}

		if ( post_type_supports( $post_type, Venue::ASSIGNMENT_SUPPORT ) ) {
			$this->register_venue_geo_meta( $post_type );
		}

		if ( post_type_supports( $post_type, Rsvp::SUPPORT ) ) {
			$this->register_rsvp_meta( $post_type );
		}

		if ( post_type_supports( $post_type, Venue::ONLINE_SUPPORT ) ) {
			$this->register_online_event_meta( $post_type );
		}
	}

	/**
	 * Registers datetime meta + the read-only REST filter for a post
	 * type that declares `gatherpress-event-date` support.
	 *
	 * @since 0.34.0
	 *
	 * @param string $post_type The post type to register against.
	 *
	 * @return void
	 */
	protected function register_event_date_meta( string $post_type ): void {
		// `WP_REST_Posts_Controller` only attaches the `meta` field to a post
		// type's REST schema when the post type declares `custom-fields`
		// support — without it, `register_post_meta()` quietly registers the
		// keys but the editor's autosave / publish PUT silently strips them
		// and the Event Date block renders the em-dash placeholder on the
		// frontend. Force the support on so companion plugins don't have to
		// know about this WordPress requirement.
		add_post_type_support( $post_type, 'custom-fields' );

		$event_date_meta = array(
			'gatherpress_datetime'           => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
			),
			'gatherpress_datetime_start'     => array(
				'auth_callback'     => '__return_false', // Read-only: derived from gatherpress_datetime.
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
			),
			'gatherpress_datetime_start_gmt' => array(
				'auth_callback'     => '__return_false', // Read-only: derived from gatherpress_datetime.
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
			),
			'gatherpress_datetime_end'       => array(
				'auth_callback'     => '__return_false', // Read-only: derived from gatherpress_datetime.
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
			),
			'gatherpress_datetime_end_gmt'   => array(
				'auth_callback'     => '__return_false', // Read-only: derived from gatherpress_datetime.
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
			),
			'gatherpress_timezone'           => array(
				'auth_callback'     => '__return_false', // Read-only: derived from gatherpress_datetime.
				'sanitize_callback' => 'sanitize_text_field',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
			),
			'gatherpress_is_all_day'         => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'boolean',
				'default'           => false,
			),
			// Whether this event overrides where its timezone is shown:
			// 'always', 'never', or an empty string to leave it to the block
			// and the site setting.
			'gatherpress_show_timezone'      => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'sanitize_key',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
				'default'           => '',
			),
		);

		// One row per repeat rule. Read-only until rules have a write API that
		// keeps a schedule's past intact.
		$event_date_meta[ Rules::META_KEY ] = array(
			'auth_callback'     => '__return_false',
			'sanitize_callback' => array( Venues::class, 'sanitize' ),
			'single'            => false,
			'type'              => 'object',
			'show_in_rest'      => array(
				'prepare_callback' => array( $this, 'prepare_rule' ),
				'schema'           => array(
					'type'                 => 'object',
					// WordPress defaults meta objects to no extra keys, which would turn
					// a row with a key added later into null. The venue isn't listed, since
					// `hide_rule_venues()` keeps it from anyone who can't edit the event.
					'additionalProperties' => true,
					'properties'           => array(
						'change_id'  => array( 'type' => 'string' ),
						'starts_on'  => array( 'type' => 'string' ),
						'ends_on'    => array( 'type' => array( 'string', 'null' ) ),
						'rrule'      => array( 'type' => array( 'string', 'null' ) ),
						'is_all_day' => array( 'type' => 'boolean' ),
						'times'      => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'timezone'   => array( 'type' => 'string' ),
						'duration'   => array( 'type' => 'integer' ),
					),
				),
			),
		);

		// Registered only for its sanitizer, which an import needs.
		$event_date_meta[ Venues::META_KEY ] = array(
			'auth_callback'     => '__return_false',
			'sanitize_callback' => array( Venues::class, 'sanitize' ),
			'single'            => false,
			'type'              => 'integer',
		);

		foreach ( $event_date_meta as $meta_key => $args ) {
			register_post_meta( $post_type, $meta_key, $args );
		}

		// Filter read-only datetime meta from REST requests for this post type.
		add_filter(
			sprintf( 'rest_pre_insert_%s', $post_type ),
			array( $this, 'filter_readonly_meta' ),
			10,
			2
		);

		// Priority 20 runs after Geo_Sync::maybe_refresh_on_rest() (10), which
		// writes refreshed geo_* values back into the response.
		add_filter(
			sprintf( 'rest_prepare_%s', $post_type ),
			array( $this, 'hide_password_protected_meta' ),
			20,
			3
		);
		add_filter( sprintf( 'rest_prepare_%s', $post_type ), array( $this, 'hide_rule_venues' ), 10, 2 );
	}

	/**
	 * Registers the Geodata standard meta (`geo_*`) as read-only.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type to register against.
	 *
	 * @return void
	 */
	protected function register_venue_geo_meta( string $post_type ): void {
		add_post_type_support( $post_type, 'custom-fields' );

		Geo_Sync::register_meta( $post_type );

		add_filter(
			sprintf( 'rest_pre_insert_%s', $post_type ),
			array( $this, 'filter_readonly_meta' ),
			10,
			2
		);
		add_filter(
			sprintf( 'rest_prepare_%s', $post_type ),
			array( Geo_Sync::get_instance(), 'maybe_refresh_on_rest' ),
			10,
			2
		);
	}

	/**
	 * Registers the RSVP settings (RSVP toggles, guest limit, capacity and
	 * RSVP window) for a post type that declares `gatherpress-rsvp` support.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The post type to register against.
	 *
	 * @return void
	 */
	protected function register_rsvp_meta( string $post_type ): void {
		// The REST API only has a post type's meta when it supports custom fields.
		add_post_type_support( $post_type, 'custom-fields' );

		foreach ( $this->get_rsvp_meta() as $meta_key => $args ) {
			register_post_meta( $post_type, $meta_key, $args );
		}

		// A repeating event's settings for all its occurrences, so one occurrence's editor doesn't offer them as
		// overrides.
		foreach (
			array(
				Rsvp::OPENS_BEFORE_META  => 1,
				Rsvp::CLOSES_BEFORE_META => 0,
			) as $meta_key => $minimum
		) {
			register_post_meta(
				$post_type,
				$meta_key,
				array(
					'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
					// WordPress passes the meta key and more after the value.
					'sanitize_callback' => static fn( mixed $value ): string => Window_Offset::sanitize(
						$value,
						$minimum
					),
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'string',
					'default'           => '',
				)
			);
		}
	}

	/**
	 * Registers the online event link for a post type that declares
	 * `gatherpress-online-event` support.
	 *
	 * The REST API gives registered meta to everyone who can read the post,
	 * so the filter that keeps the link for attendees is added with it.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The post type to register against.
	 *
	 * @return void
	 */
	protected function register_online_event_meta( string $post_type ): void {
		// The REST API only has a post type's meta when it supports custom fields.
		add_post_type_support( $post_type, 'custom-fields' );

		foreach ( $this->get_online_event_meta() as $meta_key => $args ) {
			register_post_meta( $post_type, $meta_key, $args );
		}

		add_filter(
			sprintf( 'rest_prepare_%s', $post_type ),
			array( Rest_Api::get_instance(), 'prepare_event_data' ),
			10,
			2
		);
	}

	/**
	 * The event settings one occurrence of a repeating event can set for itself, with their registration args.
	 *
	 * `Occurrence_Editor::register_meta()` registers them for overrides.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> Registration args, keyed by meta key.
	 */
	public function get_occurrence_meta(): array {
		return array_merge( $this->get_rsvp_meta(), $this->get_online_event_meta() );
	}

	/**
	 * The online event link's registration args.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> Registration args, keyed by meta key.
	 */
	protected function get_online_event_meta(): array {
		return array(
			'gatherpress_online_event_link' => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'sanitize_url',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'string',
				'default'           => '',
			),
		);
	}

	/**
	 * The RSVP settings an event and each of its occurrences can set, with their registration args.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> Registration args, keyed by meta key.
	 */
	protected function get_rsvp_meta(): array {
		// Always register gatherpress_enable_rsvp so it can be written in all modes.
		// Missing meta follows the RSVP mode, as `Rsvp::is_enabled()` reads it, until its default is written at
		// shutdown.
		return array(
			'gatherpress_enable_rsvp'           => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'integer',
				'default'           => 'per_event_disabled' === Settings::get_instance()->get( 'rsvp_mode' ) ? 0 : 1,
			),
			'gatherpress_guest_limit'           => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'integer',
				'default'           => (int) Settings::get_instance()->get( 'guest_limit' ),
			),
			'gatherpress_enable_anonymous_rsvp' => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'rest_sanitize_boolean',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'boolean',
				'default'           => (bool) Settings::get_instance()->get( 'enable_anonymous_rsvp' ),
			),
			// Always register so it can be written regardless of open RSVP mode.
			// Stored as integer (1 = enabled, 0 = disabled); an unset meta (empty string) is treated as enabled.
			'gatherpress_enable_open_rsvp'      => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'integer',
				'default'           => 1,
			),
			'gatherpress_capacity'              => array(
				'auth_callback'     => array( Utility::class, 'can_edit_post_meta' ),
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'integer',
				'default'           => (int) Settings::get_instance()->get( 'capacity' ),
			),
		);
	}

	/**
	 * Filter out read-only meta fields from REST API requests.
	 *
	 * This prevents the "Publishing failed. Sorry, you are not allowed to edit
	 * the gatherpress_datetime_start custom field." error that occurs when the
	 * block editor tries to save derived meta fields that have auth_callback
	 * set to __return_false.
	 *
	 * The derived datetime fields are populated programmatically via the
	 * `Event\Setup::set_datetimes()` method when gatherpress_datetime is saved,
	 * so any values sent via REST API should be silently discarded. The
	 * venue-geo fields are populated lazily at view time by
	 * {@see Geo_Sync}, never through the REST write path.
	 *
	 * @since 0.34.0
	 * @since 0.36.0 Also strips the read-only venue-geo fields.
	 *
	 * @param stdClass        $prepared_post An object representing a single post prepared for inserting or updating.
	 * @param WP_REST_Request $request       Request object.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass The prepared post object.
	 */
	public function filter_readonly_meta( stdClass $prepared_post, WP_REST_Request $request ): stdClass {
		$readonly_keys = array_merge(
			array(
				'gatherpress_datetime_start',
				'gatherpress_datetime_start_gmt',
				'gatherpress_datetime_end',
				'gatherpress_datetime_end_gmt',
				'gatherpress_timezone',
				Rules::META_KEY,
			),
			Geo_Sync::FIELDS
		);

		$meta = $request->get_param( 'meta' );

		if ( is_array( $meta ) ) {
			foreach ( $readonly_keys as $key ) {
				unset( $meta[ $key ] );
			}

			$request->set_param( 'meta', $meta );
		}

		return $prepared_post;
	}

	/**
	 * Blanks a password-protected event's date and place in a REST response.
	 *
	 * Core hides only a protected post's content and excerpt, but the event's
	 * date meta and the venue geo fields copied onto it are `show_in_rest`.
	 * They stay behind the password the way core keeps the content: whoever
	 * can edit the event, or sends the password as a cookie or as the REST
	 * `password` argument, sees them. An open event at a password-protected
	 * venue, or at a venue that isn't published, keeps the location copied
	 * from that venue hidden from whoever can't see the venue, even its own
	 * editor, where an earlier copy is still stored (a past event isn't
	 * refreshed).
	 *
	 * @since 0.36.1
	 * @since 0.37.3 A venue that isn't published hides the copied location too.
	 *
	 * @param WP_REST_Response $response The response for the event.
	 * @param WP_Post          $post     The event the response was prepared for.
	 * @param WP_REST_Request  $request  The request the response answers.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response, with the date and place blank for a viewer who can't see them.
	 */
	public function hide_password_protected_meta(
		WP_REST_Response $response,
		WP_Post $post,
		WP_REST_Request $request
	): WP_REST_Response {
		$keys = array();

		if ( Event::is_hidden_by_password( $post, $request ) ) {
			$keys = self::PASSWORD_PROTECTED_META;
		} elseif ( Venue_Visibility::get_instance()->is_venue_hidden_from_viewer( $post ) ) {
			$keys = array_diff( Geo_Sync::FIELDS, array( 'geo_public' ) );
		}

		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $response->data['meta'] ?? array() ) ) {
				// The rule key holds a list of rows, so it hides as an empty list.
				$response->data['meta'][ $key ] = Rules::META_KEY === $key ? array() : '';
			}
		}

		return $response;
	}

	/**
	 * Leaves the venues of an event's repeat rules out of a REST response for anyone who can't edit the event.
	 *
	 * A venue can be a draft or have a password, and its term has its name.
	 * The `gatherpress_repeat` field leaves them out the same way.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Response $response The response for the event.
	 * @param WP_Post          $post     The event the response was prepared for.
	 *
	 * @return WP_REST_Response The response, whose rules have no venues for a viewer who can't edit the event.
	 */
	public function hide_rule_venues( WP_REST_Response $response, WP_Post $post ): WP_REST_Response {
		$rules = $response->data['meta'][ Rules::META_KEY ] ?? null;

		if ( is_array( $rules ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			$response->data['meta'][ Rules::META_KEY ] = array_map(
				static fn( mixed $row ): mixed => is_array( $row )
					? array_diff_key( $row, array( 'venue' => '' ) )
					: $row,
				$rules
			);
		}

		return $response;
	}

	/**
	 * Prepares one rule row for a REST response.
	 *
	 * A row that reads as a rule is shown in canonical form, so a stored value
	 * the rule accepts, such as a numeric change ID, doesn't fail the schema.
	 * Keys the schema doesn't list are kept.
	 *
	 * @since TBD
	 *
	 * @param mixed                $value   The stored row.
	 * @param WP_REST_Request      $request The request.
	 * @param array<string, mixed> $args    The meta key's REST arguments.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return mixed The row, or null if it doesn't fit the schema.
	 */
	public function prepare_rule( mixed $value, WP_REST_Request $request, array $args ): mixed {
		$rule  = Rule::from_meta( $value );
		$value = $rule ? array_merge( (array) $value, $rule->to_meta() ) : $value;

		return WP_REST_Meta_Fields::prepare_value( $value, $request, $args );
	}

	/**
	 * Gives a block bound to the online event link the link on the event's terms.
	 *
	 * Core's post meta binding hands a stored value to every viewer of the post.
	 * The link is for people who are attending, until the event has passed, so
	 * anyone who can't edit the event gets what the Online Event block would
	 * show them. A value core has already withheld is left alone, and a link
	 * withheld here is `null` too, so the block keeps its own content.
	 *
	 * @since 0.37.3
	 *
	 * @param mixed                $value          The value core read for the binding.
	 * @param string               $source_name    The binding source's name.
	 * @param array<string, mixed> $source_args    The binding's arguments.
	 * @param WP_Block             $block_instance The bound block.
	 *
	 * @return mixed The value, the link this viewer may see, or null to withhold it.
	 */
	public function guard_online_event_link_binding(
		mixed $value,
		string $source_name,
		array $source_args,
		WP_Block $block_instance
	): mixed {
		$post_id = (int) ( $block_instance->context['postId'] ?? 0 );

		// Another source or key, a value core withheld, or a viewer who can edit the event.
		if (
			'core/post-meta' !== $source_name
			|| 'gatherpress_online_event_link' !== ( $source_args['key'] ?? '' )
			|| null === $value
			|| ( $post_id > 0 && current_user_can( Event::edit_capability(), $post_id ) )
		) {
			return $value;
		}

		// Without an event there is nothing to judge by, and a post ID of 0 would
		// fall back to the global post. In admin, which also answers admin-ajax
		// requests from people without an account, the event skips its attendance
		// check, so the link is withheld there.
		if ( $post_id <= 0 || is_admin() ) {
			return null;
		}

		$link = ( new Event( $post_id ) )->maybe_get_online_event_link();

		return '' === $link ? null : $link;
	}
}
