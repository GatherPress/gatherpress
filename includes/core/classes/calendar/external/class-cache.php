<?php
/**
 * Caching for the iCalendar responses.
 *
 * Calendar clients subscribe to ICS feeds and poll them on their own schedule:
 * Outlook every 15 to 60 minutes, Apple Calendar as often as every 5 minutes,
 * Google Calendar daily. Every one of those hits rebuilt the whole payload,
 * event by event, to return bytes that had usually not changed. This file
 * defines the `Cache` class, which holds the rendered bodies and the timestamp
 * the responses are validated against.
 *
 * Bodies are stored as transients rather than in the object cache directly, so
 * the win does not depend on the site having a persistent backend: with one,
 * transients are object cache entries anyway; without one, they persist in the
 * options table instead of evaporating at the end of the request.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.36.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use WP;
use WP_Post;
use WP_Post_Type;

/**
 * Caching for the iCalendar responses.
 *
 * Entries are namespaced by version stamp rather than deleted. Every cache key
 * carries the timestamp of the last calendar-relevant change, so a change is
 * one option write and every previous key becomes unreachable from that moment,
 * with no need to know which feeds a given event appeared in. The old entries
 * are not removed: they are stranded until their expiry passes, at which point
 * WordPress's own expired-transient cleanup collects them. That trade buys
 * O(1) invalidation on backends that handle delete-by-pattern badly.
 *
 * `Last-Modified` reports the same stamp in whole seconds, since an HTTP date has
 * no smaller unit. A client that checks only by date can miss the second of two
 * changes in one second, until the next change. The ETag has no such limit.
 *
 * @since 0.36.0
 */
final class Cache {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Transient name prefix for rendered calendar payloads.
	 *
	 * @since 0.36.0
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'gatherpress_calendar_';

	/**
	 * Option holding the GMT timestamp of the last calendar-relevant change.
	 *
	 * Has microseconds, so two changes in one second are two versions. A value
	 * from before it did has whole seconds, and works until the next change.
	 *
	 * @since 0.36.0
	 *
	 * @var string
	 */
	const LAST_MODIFIED_OPTION = 'gatherpress_calendar_last_modified';

	/**
	 * Default seconds a client may reuse a calendar response without asking.
	 *
	 * Fifteen minutes matches the shortest polling interval the common clients
	 * use by default, so a subscriber's next poll is usually a conditional
	 * request that costs a 304 rather than a full render.
	 *
	 * @since 0.36.0
	 *
	 * @var int
	 */
	const DEFAULT_MAX_AGE = 15 * MINUTE_IN_SECONDS;

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.36.0
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Everything a VEVENT is built from: the post itself, its datetimes and
		// venue meta, its terms, and its deletion. Each one stamps the calendar
		// rather than reasoning about which feeds it belongs to.
		add_action( 'save_post', array( $this, 'mark_changed_for_post' ) );
		add_action( 'deleted_post', array( $this, 'mark_changed_for_post' ) );
		add_action( 'updated_post_meta', array( $this, 'mark_changed_for_meta' ), 10, 3 );
		add_action( 'added_post_meta', array( $this, 'mark_changed_for_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'mark_changed_for_meta' ), 10, 3 );
		add_action( 'set_object_terms', array( $this, 'mark_changed_for_terms' ), 10, 4 );
		add_filter( 'pre_get_lastpostmodified', array( $this, 'filter_last_post_modified' ), 10, 2 );
	}

	/**
	 * Give core's feed headers the calendar stamp on an iCal feed request.
	 *
	 * The rewrite rules set `feed`, so `WP::send_headers()` answers a request
	 * that sends only `If-Modified-Since` with a 304 when no published post
	 * changed, before the feed template runs. A change to a private event
	 * isn't a published post, so a private feed would keep the old copy.
	 * The stamp moves on every change the feed is built from. A private feed
	 * never reaches this check, since `Private_Feed::authenticate()` takes its
	 * validators out of the way. A `?feed=ical` request counts as well, though
	 * it sets no calendar query var.
	 *
	 * @since TBD
	 *
	 * @param mixed  $last_modified The date, or false to let core look it up.
	 * @param string $timezone      The timezone asked for.
	 *
	 * @return mixed The stamp on a GMT lookup during an iCal feed request, otherwise `$last_modified`.
	 */
	public function filter_last_post_modified( mixed $last_modified, string $timezone ): mixed {
		global $wp;

		$query_vars = $wp instanceof WP ? $wp->query_vars : array();
		// A `?feed=ical` request leaves the calendar query var empty. Only a scope an iCal
		// endpoint serves gets the stamp, so another one still reaches its 404.
		$is_ical = Setup::ICAL_SLUG === ( $query_vars['feed'] ?? '' )
			&& in_array( $query_vars[ Setup::QUERY_VAR ] ?? '', array( '', Setup::ICAL_SLUG ), true )
			&& Feed_Request::get_instance()->is_served_scope();

		return $is_ical && 'gmt' === strtolower( $timezone ) ? $this->get_last_modified() : $last_modified;
	}

	/**
	 * Seconds a client may reuse a calendar response without revalidating.
	 *
	 * @since 0.36.0
	 *
	 * @return int Max age in seconds. Zero disables client caching.
	 */
	public function get_max_age(): int {
		/**
		 * Filters how long calendar responses may be reused by clients and caches.
		 *
		 * Applies to the `Cache-Control` header on ICS responses and to how long
		 * a rendered body is kept server-side, so the two cannot drift.
		 * Return 0 to send `no-cache` and rebuild on every request.
		 *
		 * @since 0.36.0
		 * @since 0.37.0 Renamed from `gatherpress_calendar_max_age`.
		 *
		 * @param int $max_age Seconds a calendar response stays fresh.
		 *
		 * @return int Seconds a calendar response stays fresh.
		 */
		return max( 0, (int) apply_filters( 'gatherpress_calendar_external_max_age', self::DEFAULT_MAX_AGE ) );
	}

	/**
	 * GMT timestamp of the last calendar-relevant change.
	 *
	 * Seeds itself on first read so a site that has never edited an event still
	 * has a stable validator to hand out, rather than one that moves on every
	 * request and defeats the point.
	 *
	 * In whole seconds, since that is all an HTTP date can say.
	 *
	 * @since 0.36.0
	 *
	 * @return string Timestamp in `Y-m-d H:i:s` GMT.
	 */
	public function get_last_modified(): string {
		return substr( $this->get_stamp(), 0, strlen( '0000-00-00 00:00:00' ) );
	}

	/**
	 * Stamp the calendar as changed.
	 *
	 * Cached responses are namespaced by this stamp, so a new value moves every
	 * lookup to a fresh key and strands the old entries until they expire.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function mark_changed(): void {
		update_option( self::LAST_MODIFIED_OPTION, $this->create_stamp(), false );
	}

	/**
	 * A stamp for the current moment.
	 *
	 * @since TBD
	 *
	 * @return string Timestamp in GMT, with microseconds.
	 */
	private function create_stamp(): string {
		return ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s.u' );
	}

	/**
	 * The stamp of the last change, seeded on the first read.
	 *
	 * Returns the seed even when it can't be stored. An empty stamp would give
	 * every request the same cache key, so changes would not show.
	 *
	 * @since TBD
	 *
	 * @return string Timestamp in GMT, with microseconds unless an older version stored it.
	 */
	private function get_stamp(): string {
		$stamp = (string) get_option( self::LAST_MODIFIED_OPTION, '' );

		if ( '' === $stamp ) {
			$stamp = $this->create_stamp();

			update_option( self::LAST_MODIFIED_OPTION, $stamp, false );
		}

		return $stamp;
	}

	/**
	 * Return a cached calendar payload, rendering it on a miss.
	 *
	 * A preview can show an occurrence's unpublished changes, so it is neither
	 * cached nor served from the cache other viewers share.
	 *
	 * @since 0.36.0
	 * @since TBD    Leaves previews out of the cache.
	 *
	 * @param string   $key      Cache key, unique to the request's scope.
	 * @param callable $renderer Builds the payload when the cache misses.
	 *
	 * @return string The rendered payload.
	 */
	public function remember( string $key, callable $renderer ): string {
		$max_age = $this->get_max_age();

		if ( 0 === $max_age || is_preview() ) {
			return (string) $renderer();
		}

		$versioned_key = $this->get_versioned_key( $key );
		$cached        = get_transient( $versioned_key );

		if ( is_string( $cached ) ) {
			return $cached;
		}

		$payload = (string) $renderer();

		set_transient( $versioned_key, $payload, $max_age );

		return $payload;
	}

	/**
	 * Which events the current viewer's calendar lists, as a cache scope.
	 *
	 * The events query sets no post status, so WordPress adds the private
	 * events a logged-in viewer may read: all of them for users who can read
	 * private posts, and only their own for everyone else. Viewers who get
	 * the same events share a scope, so the cache stays shared without one
	 * viewer's events reaching another.
	 *
	 * @since 0.36.1
	 *
	 * @return string `public` for viewers who see no private events, `private`
	 *                for those who see all of them, or `user:{id}` for a viewer
	 *                whose own private events set their calendar apart.
	 */
	public function get_viewer_scope(): string {
		if ( ! is_user_logged_in() ) {
			return 'public';
		}

		$post_types = get_post_types_by_support( Event::SUPPORT );
		$readable   = array_filter(
			$post_types,
			static function ( string $post_type ): bool {
				$post_type_object = get_post_type_object( $post_type );

				return $post_type_object instanceof WP_Post_Type
					&& current_user_can( $post_type_object->cap->read_private_posts );
			}
		);

		if ( count( $readable ) === count( $post_types ) ) {
			return 'private';
		}

		// Without the capability, a viewer still sees their own private events.
		$own_private = get_posts(
			array(
				'post_type'      => $post_types,
				'post_status'    => 'private',
				'author'         => get_current_user_id(),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		return empty( $readable ) && empty( $own_private ) ? 'public' : sprintf( 'user:%d', get_current_user_id() );
	}

	/**
	 * The `Cache-Control` directive for the current viewer's calendar.
	 *
	 * Only the public calendar is the same for every viewer, so shared caches
	 * may keep it and no other. An unpublished or password-protected queried
	 * post's calendar is meant only for viewers allowed to see the post, so
	 * it is private even when the viewer's scope is public. Its cache entry
	 * can still be shared, because those viewers all get the same body. A
	 * private feed's address belongs to one user, so it is always private, and
	 * a preview can show unpublished changes, so it is too.
	 *
	 * @since 0.36.1
	 * @since TBD    A private feed request or a preview is always private.
	 *
	 * @return string `public` for the public scope, `private` for any other,
	 *                for an unpublished or password-protected queried post, or
	 *                for a private feed request or a preview.
	 */
	public function get_cacheability(): string {
		if ( is_preview() || Private_Feed::get_instance()->is_private_request() ) {
			return 'private';
		}

		$queried = get_queried_object();

		if (
			$queried instanceof WP_Post
			&& ( 'publish' !== get_post_status( $queried ) || '' !== $queried->post_password )
		) {
			return 'private';
		}

		return 'public' === $this->get_viewer_scope() ? 'public' : 'private';
	}

	/**
	 * Namespace a cache key with the current calendar version stamp.
	 *
	 * The scope key and the stamp are hashed together rather than concatenated
	 * so the result stays inside the 172-character ceiling on option names, no
	 * matter how long the caller's key grows.
	 *
	 * @since 0.36.0
	 *
	 * @param string $key Scope-specific key.
	 *
	 * @return string Versioned transient name.
	 */
	public function get_versioned_key( string $key ): string {
		return self::TRANSIENT_PREFIX . md5( $this->get_stamp() . ':' . $key ); // NOSONAR.
	}

	/**
	 * Stamp the calendar when an event or venue post changes.
	 *
	 * @since 0.36.0
	 *
	 * @param int|string $post_id The post that changed.
	 *
	 * @return void
	 */
	public function mark_changed_for_post( $post_id ): void {
		if ( $this->is_calendar_post_type( (string) get_post_type( (int) $post_id ) ) ) {
			$this->mark_changed();
		}
	}

	/**
	 * Stamp the calendar when GatherPress meta on a calendar post changes.
	 *
	 * Datetimes and venue details are read while building a VEVENT but are
	 * written without touching the post row, so `save_post` alone would miss
	 * them. An occurrence's own dates are named, since their key is underscored.
	 * Other underscored keys don't stamp, as events have several no feed shows.
	 *
	 * @since 0.36.0
	 * @since TBD    Also for the dates of an occurrence that moved.
	 *
	 * @param int|string $meta_id  Meta row ID (unused; part of the hook signature).
	 * @param int|string $post_id  The post the meta belongs to.
	 * @param string     $meta_key The meta key that changed.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's *_post_meta signature.
	 */
	public function mark_changed_for_meta( $meta_id, $post_id, $meta_key = '' ): void {
		if (
			( str_starts_with( (string) $meta_key, 'gatherpress_' ) || Move::META_KEY === $meta_key )
			&& $this->is_calendar_post_type( (string) get_post_type( (int) $post_id ) )
		) {
			$this->mark_changed();
		}
	}

	/**
	 * Stamp the calendar when a calendar post's terms change.
	 *
	 * Venue association and topics decide which feeds an event appears in, and
	 * term writes do not touch the post row either.
	 *
	 * @since 0.36.0
	 *
	 * @param int|string        $object_id  The object whose terms changed.
	 * @param array<int|string> $terms      Terms set (unused; part of the hook signature).
	 * @param int[]             $tt_ids     Term taxonomy IDs (unused; part of the hook signature).
	 * @param string            $taxonomy   The taxonomy that changed.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) Required by WP's set_object_terms signature.
	 */
	public function mark_changed_for_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '' ): void {
		// Comment taxonomies share this hook: RSVP status changes do not alter
		// a VEVENT, so they must not invalidate every feed on the site.
		$taxonomy_object = get_taxonomy( (string) $taxonomy );

		if ( ! $taxonomy_object || in_array( 'comment', (array) $taxonomy_object->object_type, true ) ) {
			return;
		}

		$this->mark_changed_for_post( $object_id );
	}

	/**
	 * Whether a post type contributes to calendar output.
	 *
	 * @since 0.36.0
	 * @since TBD Includes a repeating event's occurrence overrides.
	 *
	 * @param string $post_type The post type to test.
	 *
	 * @return bool True for event-bearing and venue post types, and occurrence overrides.
	 */
	private function is_calendar_post_type( string $post_type ): bool {
		return post_type_supports( $post_type, Event::SUPPORT )
			|| post_type_supports( $post_type, Venue::SUPPORT )
			// An occurrence's own title, content or venue changes what its event's feeds show.
			|| Occurrence_Overrides::POST_TYPE === $post_type;
	}
}
