<?php
/**
 * Lets one occurrence of a repeating event set the fields other plugins add to events.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Post;
use WP_REST_Post_Meta_Fields;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Custom_Fields.
 *
 * `Overrides::meta()` reads any meta key an override sets. This gives the
 * occurrence's editor the keys to set: the meta other plugins register for an
 * event post type with `show_in_rest`. A field starts from the event's value,
 * is saved only when the organizer changes it, and follows the event again
 * once it's set back. GatherPress's own settings are in `Settings`.
 *
 * @since TBD
 */
final class Custom_Fields {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * GatherPress's own settings that a repeating event has for all its occurrences.
	 *
	 * Its dates and schedule are in `Overrides::SERIES_META`, and its copy of
	 * its venue's location in `Geo_Sync::FIELDS`.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const EVENT_ONLY = array(
		'gatherpress_show_timezone',
		Rsvp::OPENS_BEFORE_META,
		Rsvp::CLOSES_BEFORE_META,
	);

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the fields, and the editor's reads and saves of them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		$post_type = Overrides::POST_TYPE;

		// Once every plugin has registered its meta on `init`, at whatever priority.
		add_action( 'wp_loaded', array( $this, 'register' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 4 );
		add_filter( "rest_prepare_{$post_type}", array( $this, 'prefill' ), 10, 3 );
		add_filter( 'rest_prepare_autosave', array( $this, 'prefill' ), 10, 3 );
		add_action( "rest_after_insert_{$post_type}", array( $this, 'keep_changes' ), 10, 2 );
	}

	/**
	 * Register each event post type's fields for overrides too.
	 *
	 * Hooked to `wp_loaded`. Without their defaults, so an occurrence that
	 * doesn't set a field has nothing stored and reads the event's. Overrides
	 * don't have revisions, so neither do their fields. A key two event post
	 * types register keeps the first one's arguments, since they share the
	 * override post type, but who may set it is up to the occurrence's own
	 * event, through `map_meta_cap()`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$own    = get_registered_meta_keys( 'post', Overrides::POST_TYPE );
			$fields = array_intersect_key(
				get_registered_meta_keys( 'post', $post_type ),
				self::names( $post_type )
			);

			foreach ( array_diff_key( $fields, $own ) as $meta_key => $args ) {
				unset( $args['default'], $args['revisions_enabled'] );
				register_post_meta( Overrides::POST_TYPE, (string) $meta_key, $args );
			}
		}
	}

	/**
	 * Let someone set an occurrence's field only if they may set its event's.
	 *
	 * Hooked to `map_meta_cap`. A field's own rule on who may set it belongs to
	 * the event's post type, and overrides of every event post type share one.
	 * A key registered for overrides but not for the event's post type keeps
	 * the rule it was registered with.
	 *
	 * @since TBD
	 *
	 * @param string[] $caps    The capabilities required.
	 * @param string   $cap     The capability checked.
	 * @param int      $user_id The user ID.
	 * @param mixed[]  $args    The arguments, the post ID first, then the meta key.
	 *
	 * @return string[] The capabilities the event's field takes, for an override's, or the capabilities.
	 */
	public function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if (
			! isset( $args[0], $args[1] )
			|| ! in_array( $cap, array( 'edit_post_meta', 'add_post_meta', 'delete_post_meta' ), true )
		) {
			return $caps;
		}

		$series   = Editor::series_of( get_post( (int) $args[0] ) );
		$meta_key = (string) $args[1];

		if (
			! $series
			|| (
				registered_meta_key_exists( 'post', $meta_key, Overrides::POST_TYPE )
				&& ! registered_meta_key_exists( 'post', $meta_key, $series->post_type )
			)
		) {
			return $caps;
		}

		return map_meta_cap( $cap, $user_id, $series->ID, $meta_key );
	}

	/**
	 * Start the occurrence's editor from the event's value of each field the occurrence doesn't set.
	 *
	 * Hooked to `rest_prepare_gatherpress_override`, and to `rest_prepare_autosave`,
	 * since a draft's autosave saves the override itself.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Response $response The response.
	 * @param WP_Post          $post     The override.
	 * @param WP_REST_Request  $request  The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The response, with the event's values filled in.
	 */
	public function prefill( WP_REST_Response $response, WP_Post $post, WP_REST_Request $request ): WP_REST_Response {
		$series = 'edit' === $request['context'] ? Editor::series_of( $post ) : null;
		$data   = $response->get_data();

		if ( ! $series || ! is_array( $data['meta'] ?? null ) ) {
			return $response;
		}

		$values = self::values( $series );

		foreach ( self::names( $series->post_type ) as $meta_key => $name ) {
			if (
				array_key_exists( $name, $data['meta'] )
				&& array_key_exists( $name, $values )
				&& ! metadata_exists( 'post', $post->ID, $meta_key )
			) {
				$data['meta'][ $name ] = $values[ $name ];
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Keep only the fields sent that differ from the event's.
	 *
	 * Hooked to `rest_after_insert_gatherpress_override`. A field the organizer
	 * set to the event's value is removed, so the occurrence follows the event
	 * for it.
	 *
	 * @since TBD
	 *
	 * @param WP_Post         $post    The override.
	 * @param WP_REST_Request $request The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return void
	 */
	public function keep_changes( WP_Post $post, WP_REST_Request $request ): void {
		$series = Editor::series_of( $post );
		$sent   = $request['meta'];

		if ( ! $series || ! is_array( $sent ) ) {
			return;
		}

		$theirs = self::values( $series );
		$own    = self::values( $post );

		foreach ( self::names( $series->post_type ) as $meta_key => $name ) {
			if (
				array_key_exists( $name, $sent )
				&& metadata_exists( 'post', $post->ID, $meta_key )
				&& self::comparable( $theirs[ $name ] ?? null ) === self::comparable( $own[ $name ] ?? null )
			) {
				delete_post_meta( $post->ID, $meta_key );
			}
		}
	}

	/**
	 * The fields one occurrence of an event can set, beyond GatherPress's own.
	 *
	 * Includes meta registered for every post type, which overrides have
	 * without being given it.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The event's post type.
	 *
	 * @return array<string, string> Each field's name in the REST API, by meta key.
	 */
	public static function names( string $post_type ): array {
		$registered = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post_type ) );
		$excluded   = array_merge(
			self::EVENT_ONLY,
			Geo_Sync::FIELDS,
			array_keys( Meta::get_instance()->get_occurrence_meta() )
		);
		$keys       = array();

		foreach ( $registered as $meta_key => $args ) {
			$meta_key = (string) $meta_key;

			if (
				! empty( $args['show_in_rest'] )
				&& Overrides::overridable( $meta_key )
				&& ! in_array( $meta_key, $excluded, true )
			) {
				$keys[] = $meta_key;
			}
		}

		return array_combine( $keys, Rest_Fields::rest_names( $post_type, $keys ) );
	}

	/**
	 * A field's value as text that is the same for the same value, whatever order an object's keys are in.
	 *
	 * @since TBD
	 *
	 * @param mixed $value The value, as the REST API shows it.
	 *
	 * @return string The value as JSON.
	 */
	protected static function comparable( mixed $value ): string {
		$sort = static function ( mixed $item ) use ( &$sort ): mixed {
			if ( ! is_array( $item ) ) {
				return $item;
			}

			if ( ! array_is_list( $item ) ) {
				ksort( $item );
			}

			return array_map( $sort, $item );
		};

		// Decoded first, so an object reads as an array too.
		return (string) wp_json_encode( $sort( json_decode( (string) wp_json_encode( $value ), true ) ) );
	}

	/**
	 * A post's registered meta as the REST API shows it, so an event's and an occurrence's values compare alike.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event or the override.
	 *
	 * @return array<string, mixed> The values, by name in the REST API.
	 */
	protected static function values( WP_Post $post ): array {
		$fields  = new WP_REST_Post_Meta_Fields( $post->post_type );
		$request = new WP_REST_Request();

		// As the editor reads them, since a field's `prepare_callback` can give other contexts less.
		$request->set_param( 'context', 'edit' );

		return (array) $fields->get_value( $post->ID, $request );
	}
}
