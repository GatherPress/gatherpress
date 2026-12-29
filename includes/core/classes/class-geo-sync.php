<?php
/**
 * Geodata standard (`geo_*`) logic for venues and events. Venues derive
 * geo_* from their own fields on save; events refresh lazily from their
 * venue on view, since a venue can have ~1,000 linked events, and only
 * recheck whether their location is public on save. A past event takes its
 * venue's location only once. The venue and event `Meta` classes own the
 * hookups.
 *
 * @package GatherPress\Core
 * @since 0.36.0
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Repeat\Venues as Rule_Venues;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WP_Post;
use WP_REST_Response;
use WP_Term;

/**
 * Class Geo_Sync.
 *
 * @since 0.36.0
 */
final class Geo_Sync {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The Geodata standard meta keys, shared by the venue and event bands.
	 *
	 * @since 0.36.0
	 *
	 * @var string[]
	 */
	const FIELDS = array( 'geo_latitude', 'geo_longitude', 'geo_address', 'geo_public' );

	/**
	 * Venue meta keeping the locations a venue cleared from its events when it
	 * stopped being public, keyed by event post ID, until it is public again.
	 *
	 * @since 0.36.1
	 *
	 * @var string
	 */
	const CLEARED_COPIES_META_KEY = '_gatherpress_geo_cleared_copies';

	/**
	 * Registers the read-only Geodata standard meta for a post type.
	 *
	 * @since 0.36.0
	 *
	 * @param string $post_type The post type to register against.
	 *
	 * @return void
	 */
	public static function register_meta( string $post_type ): void {
		$string_args = array(
			'auth_callback'     => '__return_false',
			'sanitize_callback' => 'sanitize_text_field',
			'show_in_rest'      => true,
			'single'            => true,
			'type'              => 'string',
			'default'           => '',
		);

		register_post_meta( $post_type, 'geo_latitude', $string_args );
		register_post_meta( $post_type, 'geo_longitude', $string_args );
		register_post_meta( $post_type, 'geo_address', $string_args );

		register_post_meta(
			$post_type,
			'geo_public',
			array(
				'auth_callback'     => '__return_false',
				'sanitize_callback' => 'absint',
				'show_in_rest'      => true,
				'single'            => true,
				'type'              => 'integer',
				'default'           => 0,
			)
		);
	}

	/**
	 * Builds the `geo_*` values from venue information.
	 *
	 * @since 0.36.0
	 *
	 * @param array<string, mixed> $information Venue information; an empty array clears the location.
	 * @param bool                 $is_public   Whether the location may be shown publicly.
	 *
	 * @return array<string, string|int> The values keyed by meta key.
	 */
	public static function build_values( array $information, bool $is_public ): array {
		return array(
			'geo_latitude'  => (string) ( $information['latitude'] ?? '' ),
			'geo_longitude' => (string) ( $information['longitude'] ?? '' ),
			'geo_address'   => (string) ( $information['address'] ?? '' ),
			'geo_public'    => $is_public ? 1 : 0,
		);
	}

	/**
	 * Writes `geo_*` values to a post, skipping keys that are already current.
	 *
	 * @since 0.36.0
	 *
	 * @param int                       $post_id The post ID.
	 * @param array<string, string|int> $values  Values from {@see self::build_values()}.
	 *
	 * @return bool Whether any value changed.
	 */
	public static function write( int $post_id, array $values ): bool {
		$changed = false;

		foreach ( $values as $key => $value ) {
			$current = get_post_meta( $post_id, $key, true );
			// get_post_meta() always returns a string, so cast geo_public to int.
			$current = 'geo_public' === $key ? (int) $current : (string) $current;

			// A missing key reads as ''/0, so check existence too or a 0/'' value is never stored.
			if ( $current !== $value || ! metadata_exists( 'post', $post_id, $key ) ) {
				update_post_meta( $post_id, $key, $value );
				$changed = true;
			}
		}

		return $changed;
	}

	/**
	 * Whether a post's location may be shown publicly.
	 *
	 * Only a published post without a password qualifies. Draft, pending,
	 * scheduled, private and password-protected posts keep their location
	 * but mark it not public.
	 *
	 * @since 0.36.0
	 * @since 0.36.1 A password-protected post is not public.
	 *
	 * @param WP_Post|null $post The post, or null when there is none.
	 *
	 * @phpstan-assert-if-true =WP_Post $post
	 *
	 * @return bool Whether the post is published without a password.
	 */
	private static function is_public( ?WP_Post $post ): bool {
		return $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Whether an event's location may be shown publicly.
	 *
	 * An event with no venue has no location to hide, so only its own status
	 * counts.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Post|null $event      The event post.
	 * @param WP_Post|null $venue_post The event's venue post, or null when it has none.
	 *
	 * @return bool Whether the event, and its venue if it has one, are public.
	 */
	private static function is_event_public( ?WP_Post $event, ?WP_Post $venue_post ): bool {
		return self::is_public( $event ) && ( null === $venue_post || self::is_public( $venue_post ) );
	}

	/**
	 * Derives geo_* meta from a saved venue's own fields.
	 *
	 * A venue that isn't public also clears the location its events copied.
	 *
	 * @since 0.36.0
	 * @since 0.36.1 Clears the copies on its events when the venue isn't public.
	 *
	 * @param int     $post_id Post ID that just saved.
	 * @param WP_Post $post    Post object.
	 *
	 * @return void
	 */
	public function on_venue_saved( int $post_id, WP_Post $post ): void {
		if (
			wp_is_post_revision( $post_id )
			|| wp_is_post_autosave( $post_id )
			|| ! post_type_supports( $post->post_type, Venue::SUPPORT )
		) {
			return;
		}

		$information = ( new Venue( $post_id ) )->get_information();
		$is_public   = self::is_public( $post );

		self::write( $post_id, self::build_values( $information, $is_public ) );

		// A venue that isn't public takes back the location its events copied,
		// past ones included, since maybe_refresh() never clears those, and
		// gives it back once it is public again.
		if ( $is_public ) {
			$this->restore_event_copies( $post );
		} else {
			$this->clear_event_copies( $post );
		}
	}

	/**
	 * Clears the location every event copied from a venue.
	 *
	 * Writes what maybe_refresh() would for an event at a venue that isn't
	 * public: no location, and not public. The locations it clears are kept
	 * on the venue (`CLEARED_COPIES_META_KEY`) for `restore_event_copies()`,
	 * since a past event's location records where it happened. Only the first
	 * copy is kept: saving the venue again while it isn't public finds the
	 * events already blank.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Post $venue The venue post.
	 *
	 * @return void
	 */
	private function clear_event_copies( WP_Post $venue ): void {
		$shadow_source = Shadow_Source::get_instance();
		$taxonomy      = $shadow_source->get_taxonomy( $venue->post_type );
		$term          = get_term_by(
			'slug',
			$shadow_source->term_slug_from_post_name( $venue->post_name ),
			$taxonomy
		);

		// A venue that was never published has no term, so no event points at it.
		if ( ! $term instanceof WP_Term ) {
			return;
		}

		// A draft can share a public venue's slug, whose term and events those are.
		// When neither venue is public, the location goes whichever owns the term.
		$owner = $shadow_source->get_post_from_term_slug( $term->slug, $venue->post_type );

		if ( $owner?->ID !== $venue->ID && self::is_public( $owner ) ) {
			return;
		}

		$event_ids = get_objects_in_term( $term->term_id, $taxonomy );
		$event_ids = array_map( 'intval', is_array( $event_ids ) ? $event_ids : array() );
		// An event with the term only for a repeat rule has a copy of its own venue's location.
		$event_ids = array_values( array_diff( $event_ids, Rule_Venues::only_carrying( array( $term->term_id ) ) ) );

		// One query for every event's meta, rather than one per event in write().
		update_meta_cache( 'post', $event_ids );

		$cleared = get_post_meta( $venue->ID, self::CLEARED_COPIES_META_KEY, true );
		$cleared = is_array( $cleared ) ? $cleared : array();

		foreach ( $event_ids as $event_id ) {
			$location = array(
				'latitude'  => (string) get_post_meta( $event_id, 'geo_latitude', true ),
				'longitude' => (string) get_post_meta( $event_id, 'geo_longitude', true ),
				'address'   => (string) get_post_meta( $event_id, 'geo_address', true ),
			);

			if ( ! isset( $cleared[ $event_id ] ) && '' !== implode( '', $location ) ) {
				$cleared[ $event_id ] = $location;
			}

			self::write( $event_id, self::build_values( array(), false ) );
		}

		if ( array() !== $cleared ) {
			update_post_meta( $venue->ID, self::CLEARED_COPIES_META_KEY, $cleared );
		}
	}

	/**
	 * Gives events back the location a venue cleared from them.
	 *
	 * Each event at the venue gets the exact location it had, not the
	 * venue's current one, so a past event keeps the place it happened even
	 * if the venue's address changed in the meantime. Whether it is public
	 * follows the event's own status. An event that has since been deleted or
	 * moved to another venue is left as it is.
	 *
	 * @since 0.36.1
	 *
	 * @param WP_Post $venue The venue post, now public.
	 *
	 * @return void
	 */
	private function restore_event_copies( WP_Post $venue ): void {
		$cleared = get_post_meta( $venue->ID, self::CLEARED_COPIES_META_KEY, true );

		if ( ! is_array( $cleared ) ) {
			return;
		}

		$shadow_source = Shadow_Source::get_instance();
		$taxonomy      = $shadow_source->get_taxonomy( $venue->post_type );
		$term_slug     = $shadow_source->term_slug_from_post_name( $venue->post_name );

		foreach ( $cleared as $event_id => $location ) {
			$event = get_post( (int) $event_id );

			if ( $event instanceof WP_Post && has_term( $term_slug, $taxonomy, $event ) ) {
				self::write( $event->ID, self::build_values( (array) $location, self::is_public( $event ) ) );
			}
		}

		delete_post_meta( $venue->ID, self::CLEARED_COPIES_META_KEY );
	}

	/**
	 * Marks a saved event's location public or not, past events included.
	 *
	 * The sync on view leaves alone a past event that has a location, so this
	 * is what catches one that gets a password or is unpublished.
	 * Only `geo_public` changes, so a past event keeps the location it copied.
	 *
	 * @since 0.36.1
	 *
	 * @param int     $post_id Post ID that just saved.
	 * @param WP_Post $post    Post object.
	 *
	 * @return void
	 */
	public function on_event_saved( int $post_id, WP_Post $post ): void {
		if ( ! post_type_supports( $post->post_type, Venue::ASSIGNMENT_SUPPORT ) ) {
			return;
		}

		$venue_post = Venue_Setup::get_instance()->get_venue_post_from_event_post_id( $post_id );

		self::write( $post_id, array( 'geo_public' => self::is_event_public( $post, $venue_post ) ? 1 : 0 ) );
	}

	/**
	 * Refreshes the queried event's geo meta before a single front-end
	 * view renders.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function maybe_refresh_on_view(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post_type = get_post_type();

		if ( ! $post_type || ! post_type_supports( $post_type, Venue::ASSIGNMENT_SUPPORT ) ) {
			return;
		}

		$this->maybe_refresh( get_queried_object_id() );
	}

	/**
	 * Refreshes the event's geo meta and patches the in-flight response —
	 * `rest_prepare_` fires after `meta` is already serialized, so
	 * persisting alone wouldn't show up until the next request.
	 *
	 * @since 0.36.0
	 *
	 * @param WP_REST_Response $response The response object.
	 * @param WP_Post          $post     The post being returned.
	 *
	 * @return WP_REST_Response
	 */
	public function maybe_refresh_on_rest( WP_REST_Response $response, WP_Post $post ): WP_REST_Response {
		$fresh = $this->maybe_refresh( $post->ID );

		if ( null !== $fresh && isset( $response->data['meta'] ) && is_array( $response->data['meta'] ) ) {
			foreach ( $fresh as $key => $value ) {
				$response->data['meta'][ $key ] = $value;
			}
		}

		return $response;
	}

	/**
	 * Refreshes one event's geo_* meta from its venue if stale.
	 *
	 * A past event is only filled when it has no location yet, such as an
	 * imported one, and its venue is public and has coordinates.
	 *
	 * @since 0.36.0
	 * @since TBD A past event without a location gets its venue's once.
	 *
	 * @param int $event_id The event post ID.
	 *
	 * @return array<string, string|int>|null The fresh values when a
	 *                                        refresh happened; null when
	 *                                        skipped or already current.
	 */
	public function maybe_refresh( int $event_id ): ?array {
		$event      = new Event( $event_id );
		$has_passed = $event->has_event_past();

		// has_event_past() reads only a series' first occurrence, so a series with occurrences
		// still to come counts as upcoming and its venue's location keeps following.
		if ( $has_passed ) {
			$primary    = $event->occurrences()->primary();
			$has_passed = null === $primary || $primary->end->getTimestamp() < time();
		}

		// A location stored on a past event records where it happened.
		if (
			$has_passed
			&& '' !== get_post_meta( $event_id, 'geo_latitude', true )
				. get_post_meta( $event_id, 'geo_longitude', true )
				. get_post_meta( $event_id, 'geo_address', true )
		) {
			return null;
		}

		$venue_post  = $this->get_own_venue( $event_id );
		$information = self::get_public_information( $venue_post );

		// A past event is filled only once, so wait for coordinates, which
		// geocoding adds after the venue is saved.
		if (
			$has_passed
			&& ( empty( $information ) || '' === $information['latitude'] || '' === $information['longitude'] )
		) {
			return null;
		}

		$desired = self::build_values( $information, self::is_event_public( get_post( $event_id ), $venue_post ) );

		return self::write( $event_id, $desired ) ? $desired : null;
	}

	/**
	 * Gets the location a post shows now: its own, or that of its current occurrence's venue.
	 *
	 * A post's own location is the one stored on it, which for a past event
	 * records where it happened. An occurrence held at another venue than its
	 * event's isn't stored anywhere, so it is read from that venue.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<string, string|int> The values keyed by meta key, as `build_values()` gives them.
	 */
	public function get_shown_location( int $post_id ): array {
		// Another post, geotagged by its author, has no venue to look up, which would take a query for each.
		$has_venue = post_type_supports( (string) get_post_type( $post_id ), Venue::ASSIGNMENT_SUPPORT );
		$shown     = $has_venue ? Venue_Setup::get_instance()->get_venue_post_from_event_post_id( $post_id ) : null;

		if ( $has_venue && $this->get_own_venue( $post_id )?->ID !== $shown?->ID ) {
			return self::build_values(
				self::get_public_information( $shown ),
				self::is_event_public( get_post( $post_id ), $shown )
			);
		}

		return Current::get_instance()->with_fields(
			$post_id,
			array(),
			static fn(): array => self::build_values(
				array(
					'latitude'  => get_post_meta( $post_id, 'geo_latitude', true ),
					'longitude' => get_post_meta( $post_id, 'geo_longitude', true ),
					'address'   => get_post_meta( $post_id, 'geo_address', true ),
				),
				1 === (int) get_post_meta( $post_id, 'geo_public', true )
			)
		);
	}

	/**
	 * Gets the event's own venue, not the one of an occurrence being shown.
	 *
	 * @since TBD
	 *
	 * @param int $event_id The event post ID.
	 *
	 * @return WP_Post|null The venue post, or null when the event has none.
	 */
	private function get_own_venue( int $event_id ): ?WP_Post {
		return Current::get_instance()->with_fields(
			$event_id,
			array(),
			static fn(): ?WP_Post => Venue_Setup::get_instance()->get_venue_post_from_event_post_id( $event_id )
		);
	}

	/**
	 * Gets a venue's information, if anyone may see it.
	 *
	 * Only a published venue without a password shares its location, so a
	 * draft, private or protected venue's address never leaks through an event.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $venue_post The venue post, or null when there is none.
	 *
	 * @return array<string, mixed> The information, or an empty array.
	 */
	private static function get_public_information( ?WP_Post $venue_post ): array {
		return self::is_public( $venue_post ) ? ( new Venue( $venue_post->ID ) )->get_information() : array();
	}
}
