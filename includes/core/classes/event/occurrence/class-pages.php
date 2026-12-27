<?php
/**
 * A page for each occurrence of a repeating event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\External\Setup as Calendar_Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Post;
use WP_Post_Type;
use WP_Query;

/**
 * Class Pages.
 *
 * Gives each occurrence of a repeating event its own URL: the event's link plus
 * the occurrence's key, such as `/event/weekly-meetup/20261218T190000/`, the form
 * events.wordpress.org already publishes. On that page the event shows that
 * occurrence, and lists and the calendar link each occurrence there.
 *
 * - The event's plain URL redirects to its next occurrence's page, or its last once all have ended,
 *   as do its feed, embed and calendar downloads. The sitemap lists that occurrence.
 * - A date-only URL, `/event/weekly-meetup/20261218/`, goes to that day's date, or to where a schedule change
 *   moved it.
 * - A key the series no longer has, within its occurrences, redirects: to the same
 *   day's date when only the time moved, or to the next occurrence, with a notice
 *   saying the bookmarked occurrence is no longer on the schedule.
 * - A calendar link goes to a moved occurrence's own download. A removed occurrence's is a 404.
 * - A malformed key, or one outside the series' occurrences, is a 404.
 * - An occurrence that has ended is `noindex`, so search shows the occurrences still to come, except the
 *   last one of a series that is over, so search still finds the series.
 *
 * `Aliases` records where a schedule change moved an occurrence. Nothing is stored
 * about a removed one, so the notice can't say when or why it was.
 *
 * @since TBD
 */
final class Pages {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Query var holding an occurrence's key.
	 *
	 * @since TBD
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_occurrence';

	/**
	 * Query arg naming an occurrence that is no longer on the schedule, after a redirect.
	 *
	 * @since TBD
	 * @var string
	 */
	const REMOVED_ARG = 'gatherpress_removed';

	/**
	 * An occurrence key: `Ymd`, or `Ymd\THis`.
	 *
	 * @since TBD
	 * @var string
	 */
	const KEY_PATTERN = '\d{8}(?:T\d{6})?';

	/**
	 * Whether the notice has been added to this page's content.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $noticed = false;

	/**
	 * The repeating event whose plain URL is showing one of its occurrences, as the page's queried post.
	 *
	 * @since TBD
	 *
	 * @var WP_Post|null
	 */
	protected ?WP_Post $base = null;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the routing, link and notice hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Priority 11: the event post types register on init at 10, and the rules read their slugs.
		add_action( 'init', array( $this, 'add_rewrite_rules' ), 11 );
		// Priority 9: before core's redirect_canonical() at 10, whose paging redirect would drop the occurrence's key.
		add_action( 'template_redirect', array( $this, 'resolve' ), 9 );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'request', array( $this, 'split_key' ) );
		add_action( 'pre_get_posts', array( $this, 'find_by_path' ) );
		add_filter( 'redirect_canonical', array( $this, 'keep_split_url' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'link' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'add_notice' ) );
		add_filter( 'wp_robots', array( $this, 'robots' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'sitemap_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'sitemap_entry' ), 10, 2 );
	}

	/**
	 * Route `/<slug>/<post>/<key>/` to the event, with the key, for every event post type.
	 *
	 * Saved rules that lack one, as after an update, are deleted so WordPress rebuilds them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function add_rewrite_rules(): void {
		$saved = get_option( 'rewrite_rules' );
		$stale = false;

		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$object = get_post_type_object( $post_type );

			foreach ( $object ? $this->rules( $object ) : array() as $regex => $query ) {
				add_rewrite_rule( $regex, $query, 'top' );

				$stale = $stale || ( is_array( $saved ) && ( $saved[ $regex ] ?? null ) !== $query );
			}
		}

		if ( $stale ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * The rewrite rules for the occurrences of one event post type.
	 *
	 * With what WordPress adds to a post's link: a page number, as
	 * `wp_link_pages()` links an occurrence's own pages, a comment page, the comments
	 * feed, or the embed.
	 *
	 * @since TBD
	 *
	 * @param WP_Post_Type $type The event post type.
	 *
	 * @return array<string, string> The queries, by regex. Empty for a post type without pretty links.
	 */
	protected function rules( WP_Post_Type $type ): array {
		global $wp_rewrite;

		$rewrite = is_array( $type->rewrite ) ? $type->rewrite : array();
		$slug    = (string) ( $rewrite['slug'] ?? '' );

		if ( '' === $slug ) {
			return array();
		}

		// The front or root, unescaped and unanchored like core's own rules, so an
		// `index.php/` prefix still matches a path-info request.
		$prefix = ( $rewrite['with_front'] ?? true ) ? substr( (string) $wp_rewrite->front, 1 ) : $wp_rewrite->root;

		list( $path, $named ) = self::post_route( $type );

		$base = sprintf( '%s%s/%s/(%s)', $prefix, preg_quote( $slug, '#' ), $path, self::KEY_PATTERN );
		$date = sprintf( 'index.php?%s=$matches[1]&%s=$matches[2]', $named, self::QUERY_VAR );
		// Every registered feed, as core's own rules have, including those a plugin adds.
		$feeds = implode( '|', $wp_rewrite->feeds );

		return array(
			$base . '(?:/([0-9]+))?/?$' => $date . '&page=$matches[3]',
			sprintf( '%s/%s-([0-9]+)/?$', $base, $wp_rewrite->comments_pagination_base ) =>
				$date . '&cpage=$matches[3]',
			sprintf( '%s/(?:%s/)?(%s)/?$', $base, $wp_rewrite->feed_base, $feeds ) =>
				$date . '&feed=$matches[3]',
			$base . '/embed/?$'         => $date . '&embed=true',
		);
	}

	/**
	 * How a rewrite rule finds a post of a type.
	 *
	 * A hierarchical type's nested posts have their parents' slugs in their
	 * link. Without a query var of its own, `find_by_path()` finds the post.
	 * Shared with the calendar's rules for an occurrence's downloads.
	 *
	 * @since TBD
	 *
	 * @param WP_Post_Type $type The post type.
	 *
	 * @return array{string, string} The regex group for the post's path, and the query up to its value.
	 */
	public static function post_route( WP_Post_Type $type ): array {
		// Not a flat type's own query var, which it can rename or turn off.
		return match ( true ) {
			! $type->hierarchical => array( '([^/]+)', sprintf( 'post_type=%s&name', $type->name ) ),
			(bool) $type->query_var => array( '(.+?)', (string) $type->query_var ),
			default => array( '(.+?)', sprintf( 'post_type=%s&name', $type->name ) ),
		};
	}

	/**
	 * Allow the key as a query var.
	 *
	 * @since TBD
	 *
	 * @param string[] $vars The public query vars.
	 *
	 * @return string[] The vars, with the key's.
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Find the post of a hierarchical type that has no query var, by its path.
	 *
	 * Hooked to `pre_get_posts`, for an occurrence's page and the calendar links,
	 * whose rules give the path as `name`, and for `url_to_postid()`, which looks
	 * up their URLs with a query of its own. Core gives the path as `pagename`,
	 * but then `WP::parse_request()` can skip the rule unless a page has the path,
	 * and `WP_Query` takes that page for the post. By `name` alone, a post could
	 * be mistaken for another one with the same slug and a different parent.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query, which finds nothing when no post has the path.
	 *
	 * @return void
	 */
	public function find_by_path( WP_Query $query ): void {
		$vars = $query->query_vars;
		$path = $vars['name'] ?? '';
		$name = $vars['post_type'] ?? '';
		$type = is_string( $name ) ? get_post_type_object( $name ) : null;

		if (
			( ! isset( $vars[ self::QUERY_VAR ] ) && ! isset( $vars[ Calendar_Setup::QUERY_VAR ] ) )
			|| ! is_string( $path )
			|| '' === $path
			// Already found, when the same query runs again.
			|| ! empty( $vars['post__in'] )
			|| ! $type?->hierarchical
			|| $type->query_var
		) {
			return;
		}

		// The type as a list, since core also looks for attachments otherwise.
		$post = get_page_by_path( $path, OBJECT, array( $type->name ) );

		// Without a post, the path stays the name, or WordPress would guess a redirect to one with the same last slug.
		$query->set( 'name', $post instanceof WP_Post ? $post->post_name : $path );
		$query->set( 'post__in', array( $post instanceof WP_Post ? $post->ID : 0 ) );
	}

	/**
	 * Take what WordPress added to an occurrence's URL back out of the key.
	 *
	 * Hooked to `request`. On a site with pretty permalinks, WordPress adds a
	 * slash, comment page, feed, embed or page number to the end of any post's
	 * link. For an event type without pretty links, that's the end of the key's
	 * query arg: `gatherpress_occurrence=20270111T190000/comment-page-2/`.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $vars The request's query vars.
	 *
	 * @return array<int|string, mixed> The vars, with the added ones as their own. Unchanged for an unknown ending.
	 */
	public function split_key( array $vars ): array {
		global $wp_rewrite;

		$key    = $vars[ self::QUERY_VAR ] ?? '';
		$match  = array();
		$ending = sprintf(
			'(?:%s-(?<cpage>[0-9]+)|(?:%s/)?(?<feed>%s)|(?<embed>embed)|(?<page>[0-9]+))',
			preg_quote( $wp_rewrite->comments_pagination_base, '#' ),
			preg_quote( $wp_rewrite->feed_base, '#' ),
			implode( '|', array_map( 'preg_quote', $wp_rewrite->feeds ) )
		);

		if (
			! is_string( $key )
			|| 1 !== preg_match( sprintf( '#^(?<key>%s)/(?:%s/?)?$#', self::KEY_PATTERN, $ending ), $key, $match )
		) {
			return $vars;
		}

		$vars[ self::QUERY_VAR ] = $match['key'];

		$added = array_intersect_key( $match, array_flip( array( 'cpage', 'feed', 'embed', 'page' ) ) );

		return array_merge( $vars, array_filter( $added, static fn( string $value ): bool => '' !== $value ) );
	}

	/**
	 * Keep a request on a URL that `split_key()` read an ending from.
	 *
	 * Hooked to `redirect_canonical`. Core would move the ending to the path,
	 * where the front page's own comment pages can answer it, and redirect
	 * again without end.
	 *
	 * @since TBD
	 *
	 * @param mixed  $redirect_url  The URL to redirect to, or false for none.
	 * @param string $requested_url The requested URL.
	 *
	 * @return mixed The URL, or false for an occurrence's URL with an ending.
	 */
	public function keep_split_url( mixed $redirect_url, string $requested_url ): mixed {
		$args = array();

		wp_parse_str( (string) wp_parse_url( $requested_url, PHP_URL_QUERY ), $args );

		return $this->split_key( $args ) === $args ? $redirect_url : false;
	}

	/**
	 * An occurrence's URL: the event's link with the key.
	 *
	 * @since TBD
	 *
	 * @param string $permalink The event's link.
	 * @param string $key       The occurrence's key.
	 *
	 * @return string The occurrence's URL, as a path segment with pretty permalinks or a query arg without.
	 */
	public static function url( string $permalink, string $key ): string {
		if ( str_contains( $permalink, '?' ) ) {
			return add_query_arg( self::QUERY_VAR, $key, $permalink );
		}

		return user_trailingslashit( trailingslashit( $permalink ) . $key );
	}

	/**
	 * The occurrence key in an event's URL, in its path or its query.
	 *
	 * Right after the event's own slug, which can itself look like an occurrence, as
	 * can the same slug earlier in the path, so the last match counts.
	 * WordPress finds an event whatever the letter case of its slug in the URL.
	 *
	 * @since TBD
	 *
	 * @param string  $url  A URL of the event.
	 * @param WP_Post $post The event.
	 *
	 * @return string The key, or an empty string for a URL that names no occurrence.
	 */
	public static function key_in( string $url, WP_Post $post ): string {
		$args  = array();
		$match = array();
		$slug  = preg_quote( rawurldecode( $post->post_name ), '#' );
		$path  = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		preg_match( '#^.*/' . $slug . '/(' . self::KEY_PATTERN . ')(?:/|$)#iu', $path, $match );

		$args = self::get_instance()->split_key( $args );
		$key  = $args[ self::QUERY_VAR ] ?? $match[1] ?? '';

		return is_string( $key ) ? $key : '';
	}

	/**
	 * The occurrence a key's page shows or redirects to.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The occurrence's key.
	 *
	 * @return Occurrence|null The occurrence, or null for a key whose page isn't found or an event without occurrences.
	 */
	public function leads_to( Event $event, string $key ): ?Occurrence {
		$day = $this->day_of( $key );

		if ( ! $day ) {
			return null;
		}

		return $event->occurrences()->find( $key )
			?? $this->moved_to( $event, $key )
			?? ( $this->within_dates( $event, $day ) ? $this->after_removed( $event, $day ) : null );
	}

	/**
	 * The occurrence of an event that the request's URL names.
	 *
	 * For code that runs before `resolve()` has set the page's occurrence, such as
	 * content negotiation. A key the event doesn't have gives null, as does a
	 * URL without one.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return Occurrence|null The occurrence, or null if the URL names none of the event's.
	 */
	public function requested( int $post_id ): ?Occurrence {
		$key = (string) get_query_var( self::QUERY_VAR );

		return '' === $key ? null : ( new Event( $post_id ) )->occurrences()->find( $key );
	}

	/**
	 * Whether the request's URL names an occurrence its event doesn't have, which `resolve()` redirects or answers with
	 * a 404.
	 *
	 * Such as a date-only URL, or an occurrence the schedule moved. False for a
	 * protected event, whatever the occurrence, so the answer doesn't reveal its
	 * schedule.
	 *
	 * @since TBD
	 *
	 * @return bool True when the page is an event's and the URL's occurrence isn't one of the event's.
	 */
	public function is_unknown_occurrence(): bool {
		$post = is_singular() ? get_queried_object() : null;

		return $post instanceof WP_Post
			&& '' !== (string) get_query_var( self::QUERY_VAR )
			&& post_type_supports( $post->post_type, Event::SUPPORT )
			&& ! post_password_required( $post )
			&& null === $this->requested( $post->ID );
	}

	/**
	 * Link a repeating event's row, or its occurrence page, to the occurrence it shows.
	 *
	 * Hooked to `post_type_link`. Lists and the calendar call
	 * `get_permalink()` on each row, so each occurrence links to its own page. An
	 * event without rules keeps its plain link.
	 *
	 * @since TBD
	 *
	 * @param string  $link The event's link.
	 * @param WP_Post $post The post.
	 *
	 * @return string The link, with the current occurrence's key when there is one.
	 */
	public function link( string $link, WP_Post $post ): string {
		$occurrence = Current::get_instance()->get( $post->ID );
		$repeats    = $occurrence
			&& ! $this->is_plain_page( $post->ID )
			&& ! post_password_required( $post )
			&& get_post_meta( $post->ID, Rules::META_KEY, false );

		return $repeats ? self::url( $link, $occurrence['recurrence_id'] ) : $link;
	}

	/**
	 * Send a repeating event's plain URL to its next occurrence's page, or show an occurrence on it.
	 *
	 * The series isn't an event itself, but holds what its occurrences share, so
	 * the plain URL, the one people share, goes to its next occurrence, or its last
	 * once all have ended. A request that has to stay
	 * on the plain URL, such as a preview, shows that occurrence there, instead of
	 * the series' first, which for a running series has passed.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event.
	 *
	 * @return void
	 */
	protected function show_next( WP_Post $post ): void {
		$next = get_post_meta( $post->ID, Rules::META_KEY, false )
			? ( new Event( $post->ID ) )->occurrences()->primary()
			: null;

		if ( null === $next ) {
			return;
		}

		if ( $this->can_redirect( $post ) ) {
			// Not a 301, which browsers keep, since the next occurrence changes as occurrences pass.
			$this->redirect( $this->next_url( $post, $next ), 302 );

			return;
		}

		$this->base = $post;

		foreach ( Current::from_occurrence( $next ) as $field => $value ) {
			$post->{Current::PROPERTY_PREFIX . $field} = $value;
		}
	}

	/**
	 * Whether a request for a repeating event's plain URL can go to an occurrence's.
	 *
	 * Not an editor's preview, which shows unsaved changes to the series. Anyone
	 * can add the preview arg to a URL, so others are redirected. A form sent to
	 * the URL would lose its fields. An ActivityPub server asks the plain URL
	 * for the post it was sent, whose ID there can't change with each occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event.
	 *
	 * @return bool True when the request can be redirected.
	 */
	protected function can_redirect( WP_Post $post ): bool {
		$method = Utility::get_server_input( 'REQUEST_METHOD' );
		$accept = Utility::get_server_input( 'HTTP_ACCEPT' );

		return ! ( is_preview() && current_user_can( 'edit_post', $post->ID ) )
			&& in_array( $method, array( '', 'GET', 'HEAD' ), true )
			&& 1 !== preg_match( '#application/(?:activity|ld)\+json#i', $accept );
	}

	/**
	 * The URL of the occurrence a request is redirected to, with the request's endpoint and query args.
	 *
	 * For a request to the event's plain URL, or to where the occurrence used to be.
	 *
	 * The args can matter to the page, such as an RSVP's token or the result
	 * of a form, or to analytics.
	 *
	 * @since TBD
	 *
	 * @param WP_Post    $post The event.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The URL.
	 */
	protected function next_url( WP_Post $post, Occurrence $occurrence ): string {
		$url  = self::url( (string) get_permalink( $post ), $occurrence->recurrence_id );
		$args = array();
		$own  = array();

		wp_parse_str( (string) wp_parse_url( Utility::get_current_url(), PHP_URL_QUERY ), $args );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $own );

		// The args that name the event and occurrence, which the URL has its own of.
		$named = array( 'p', 'post_type', 'name', self::QUERY_VAR );
		$type  = get_post_type_object( $post->post_type );
		$named = array_merge( $named, array( (string) $type?->query_var ) );

		$vars   = $this->path_vars( $args );
		$suffix = $this->endpoint( $vars );

		if ( str_contains( $url, '?' ) ) {
			// A link can have args with pretty permalinks too, such as a language, and no path fits after those.
			$args += $vars;
		} elseif ( '' !== $suffix ) {
			$url = user_trailingslashit( trailingslashit( $url ) . $suffix );
		}

		$args = array_diff_key( $args, array_flip( $named ), $own );
		// Not add_query_arg(), which leaves the args' names unencoded.
		$query = http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );

		return '' === $query ? $url : $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $query;
	}

	/**
	 * The query vars the request's path gave: a calendar download, feed, embed, or page number.
	 *
	 * One named by a query arg, as they all are without pretty permalinks,
	 * isn't in the path. It stays an arg, which the occurrence's URL takes too.
	 *
	 * @since TBD
	 *
	 * @param array<int|string, mixed> $args The request's query args.
	 *
	 * @return array<string, string> The values, by query var, without the empty ones.
	 */
	protected function path_vars( array $args ): array {
		$vars = array();

		foreach ( array( Calendar_Setup::QUERY_VAR, 'feed', 'embed', 'cpage', 'page' ) as $var ) {
			$vars[ $var ] = isset( $args[ $var ] ) ? '' : (string) get_query_var( $var );
		}

		return array_filter( $vars );
	}

	/**
	 * The path WordPress and the calendar links give those query vars, after an event's link.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $vars The query vars, from `path_vars()`.
	 *
	 * @return string The path, such as `ical` or `comment-page-2`, or empty for the page itself.
	 */
	protected function endpoint( array $vars ): string {
		global $wp_rewrite;

		$feed = $vars['feed'] ?? '';
		$type = in_array( $feed, array( 'feed', get_default_feed() ), true ) ? '' : '/' . $feed;

		return match ( true ) {
			isset( $vars[ Calendar_Setup::QUERY_VAR ] ) => rawurlencode( $vars[ Calendar_Setup::QUERY_VAR ] ),
			'' !== $feed                                => $wp_rewrite->feed_base . $type,
			isset( $vars['embed'] )                     => 'embed',
			isset( $vars['cpage'] )                     => $wp_rewrite->comments_pagination_base . '-' . $vars['cpage'],
			default                                     => $vars['page'] ?? '',
		};
	}

	/**
	 * Load the meta and terms of a sitemap page's events together.
	 *
	 * Hooked to `wp_sitemaps_posts_query_args`. Core skips them, but
	 * `sitemap_entry()` reads each event's rules and status, which would
	 * otherwise be queries for every event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args      The query args.
	 * @param string               $post_type The post type.
	 *
	 * @return array<string, mixed> The args, with the caches on for an event post type.
	 */
	public function sitemap_query_args( array $args, string $post_type ): array {
		if ( post_type_supports( $post_type, Event::SUPPORT ) ) {
			$args['update_post_meta_cache'] = true;
			$args['update_post_term_cache'] = true;
		}

		return $args;
	}

	/**
	 * List a repeating event in the sitemap at the occurrence its plain URL goes to.
	 *
	 * Hooked to `wp_sitemaps_posts_entry`. Search engines want the URL a page
	 * is at, not one that redirects.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $entry The sitemap entry.
	 * @param WP_Post              $post  The post.
	 *
	 * @return array<string, mixed> The entry, at the occurrence's URL for a repeating event.
	 */
	public function sitemap_entry( array $entry, WP_Post $post ): array {
		$repeats    = post_type_supports( $post->post_type, Event::SUPPORT )
			&& '' === $post->post_password
			&& get_post_meta( $post->ID, Rules::META_KEY, false );
		$occurrence = $repeats ? ( new Event( $post->ID ) )->occurrences()->primary() : null;

		if ( $occurrence ) {
			$entry['loc'] = self::url( (string) get_permalink( $post ), $occurrence->recurrence_id );
		}

		return $entry;
	}

	/**
	 * Whether a repeating event's plain URL is the page being shown, outside a loop of other rows.
	 *
	 * When the plain URL shows an occurrence rather than redirecting to it, its links
	 * stay its own, so its pages and canonical are the plain URL's. A list of
	 * the event's occurrences on the page still links each occurrence to its page, and so
	 * does an embed of one.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True on the plain URL, with the page's own post current.
	 */
	protected function is_plain_page( int $post_id ): bool {
		return null !== $this->base
			&& $this->base->ID === $post_id
			&& ! Embed::get_instance()->is_building( $post_id )
			&& ( $GLOBALS['post'] ?? null ) === $this->base;
	}

	/**
	 * Show the occurrence a URL names, or send the visitor where that occurrence went.
	 *
	 * Hooked to `template_redirect`. A repeating event's plain URL goes to its next occurrence.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function resolve(): void {
		$key        = (string) get_query_var( self::QUERY_VAR );
		$post       = is_singular() ? get_queried_object() : null;
		$this->base = null;

		// A protected event's date URLs all show the password form, so they don't reveal its schedule.
		if (
			! $post instanceof WP_Post
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
			|| post_password_required( $post )
		) {
			return;
		}

		if ( '' === $key ) {
			$this->show_next( $post );

			return;
		}

		$event      = new Event( $post->ID );
		$valid      = null !== $this->day_of( $key );
		$occurrence = $valid ? Move::shown( $event, $key ) : null;

		// The page's post carries the occurrence as a joined row does, so a loop's own rows still show theirs.
		if ( $occurrence ) {
			foreach ( Current::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current::PROPERTY_PREFIX . $field} = $value;
			}

			return;
		}

		$this->send_elsewhere( $post, $event, $key );
	}

	/**
	 * Redirect a key the series doesn't have, or answer with a 404.
	 *
	 * A moved occurrence's calendar links go to its new ones. Other calendar
	 * links are a 404, since a download can't say it's for a different
	 * occurrence. So one with a time only follows a recorded move, not the day.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post  The event's post.
	 * @param Event   $event The event.
	 * @param string  $key   The key from the URL.
	 *
	 * @return void
	 */
	protected function send_elsewhere( WP_Post $post, Event $event, string $key ): void {
		$day      = $this->day_of( $key );
		$calendar = $this->is_calendar_request();
		$moved    = $calendar && 8 !== strlen( $key )
			? $this->carried_to( $event, $key )
			: $this->moved_to( $event, $key );

		if ( $moved ) {
			$this->redirect( $this->next_url( $post, $moved ), 302 );

			return;
		}

		if ( $calendar || ! $day || ! $this->within_dates( $event, $day ) ) {
			$this->not_found();

			return;
		}

		$permalink = (string) get_permalink( $post );
		$next      = $this->after_removed( $event, $day );
		$target    = $next ? self::url( $permalink, $next->recurrence_id ) : $permalink;

		$this->redirect( add_query_arg( self::REMOVED_ARG, $key, $target ), 302 );
	}

	/**
	 * Whether the request is for a calendar download, by its URL or its `Accept` header.
	 *
	 * @since TBD
	 *
	 * @return bool True for a calendar endpoint, or a client that prefers `text/calendar`.
	 */
	protected function is_calendar_request(): bool {
		return ! empty( get_query_var( Calendar_Setup::QUERY_VAR ) )
			|| Calendar_Setup::get_instance()->is_calendar_negotiated();
	}

	/**
	 * The occurrence a schedule change gave a key's occurrence as its new date or time.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The occurrence's old key.
	 *
	 * @return Occurrence|null The occurrence, or null without a recorded move or when it's gone since.
	 */
	protected function carried_to( Event $event, string $key ): ?Occurrence {
		$carried = Aliases::get_instance()->follow( (int) ( $event->post->ID ?? 0 ), $key );

		return null === $carried ? null : $event->occurrences()->find( $carried );
	}

	/**
	 * The occurrence a schedule change moved from a day to another one.
	 *
	 * The first of several that moved to the same day, as a date-only URL goes to a day's first.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $day   The day it was on, as `Ymd`.
	 *
	 * @return Occurrence|null The occurrence, or null when none is left that moved, or they moved to different days.
	 */
	protected function carried_from( Event $event, string $day ): ?Occurrence {
		$occurrences = array_filter(
			array_map(
				array( $event->occurrences(), 'find' ),
				Aliases::get_instance()->follow_day( (int) ( $event->post->ID ?? 0 ), $day )
			)
		);
		$days        = array_map(
			static fn( Occurrence $occurrence ): string => $occurrence->start->format( 'Ymd' ),
			$occurrences
		);

		usort( $occurrences, array( Occurrences::class, 'compare_start' ) );

		return 1 === count( array_unique( $days ) ) ? $occurrences[0] : null;
	}

	/**
	 * The occurrence a key the series doesn't have became.
	 *
	 * The same occurrence, which a schedule change gave a new date or time,
	 * or else the same day's date: only the time moved, or the URL named just
	 * the day. For a day without one, the occurrence that moved from it, on
	 * its own or with a schedule change.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The occurrence's key.
	 *
	 * @return Occurrence|null The occurrence, or null if it's gone.
	 */
	protected function moved_to( Event $event, string $key ): ?Occurrence {
		$day = $this->day_of( $key );

		return $this->carried_to( $event, $key )
			?? ( $day ? $this->first_on( $event, $day ) : null )
			?? ( $day && 8 === strlen( $key ) ? $event->occurrences()->moved_from( $day ) : null )
			?? ( 8 === strlen( $key ) ? $this->carried_from( $event, $key ) : null );
	}

	/**
	 * The occurrence to show for a removed one: the next after it, or else where the event's plain URL goes.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The removed occurrence's day, at midnight UTC.
	 *
	 * @return Occurrence|null The occurrence, or null for an event without any.
	 */
	protected function after_removed( Event $event, DateTimeImmutable $day ): ?Occurrence {
		return $this->next_after( $event, $day ) ?? $event->occurrences()->primary();
	}

	/**
	 * Say, above the content, that a bookmarked occurrence is no longer on the schedule.
	 *
	 * Hooked to `the_content`. Only on the event a redirect landed on, once.
	 *
	 * @since TBD
	 *
	 * @param string $content The content.
	 *
	 * @return string The content, with the notice first when one is due.
	 */
	public function add_notice( string $content ): string {
		$removed = Utility::get_http_input( INPUT_GET, self::REMOVED_ARG );
		$day     = $this->day_of( $removed );
		$post_id = get_queried_object_id();

		$is_event = post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT );

		// A day that still has an occurrence, or whose occurrence moved, gets no notice, so a crafted link can't
		// claim it was removed.
		if (
			$this->noticed || ! $day || ! $is_event || ! is_singular() || get_the_ID() !== $post_id
			|| post_password_required( $post_id ) || $this->first_on( new Event( $post_id ), $day )
			|| ( new Event( $post_id ) )->occurrences()->moved_from( $day )
		) {
			return $content;
		}

		$this->noticed = true;
		$format        = (string) get_option( 'date_format' );
		$date          = wp_date( $format, $day->getTimestamp(), new DateTimeZone( 'UTC' ) );
		$shown         = Current::get_instance()->get( $post_id );
		// Only an occurrence after the removed one is its next. The page can show an earlier one, a series' last.
		$message = $shown && substr( $shown['datetime_start'], 0, 10 ) > $day->format( 'Y-m-d' )
			/* translators: %s: The occurrence's date. */
			? __( '%s is no longer on the schedule. This is the next occurrence.', 'gatherpress' )
			/* translators: %s: The occurrence's date. */
			: __( '%s is no longer on the schedule.', 'gatherpress' );

		return sprintf(
			'<p class="gatherpress-occurrence-notice" role="status">%s</p>',
			esc_html( sprintf( $message, $date ) )
		) . $content;
	}

	/**
	 * Keep an occurrence page out of search once its occurrence has ended.
	 *
	 * Hooked to `wp_robots`. The page still loads, and its links are still followed.
	 * The last occurrence of a series that is over stays in search, since the
	 * series' plain URL goes there.
	 *
	 * @since TBD
	 *
	 * @param array<string, bool|string> $robots The robots directives.
	 *
	 * @return array<string, bool|string> The directives, with `noindex` for an occurrence that has ended.
	 */
	public function robots( array $robots ): array {
		$post       = is_singular() ? get_queried_object() : null;
		$occurrence = $post instanceof WP_Post ? Current::from_post( $post ) : null;

		// An occurrence that has ended is the series' primary one only when every occurrence has.
		if (
			$post instanceof WP_Post
			&& $occurrence
			&& $occurrence['datetime_end_gmt'] < current_time( 'mysql', true )
			&& ( new Event( $post->ID ) )->occurrences()->primary()?->recurrence_id !== $occurrence['recurrence_id']
		) {
			$robots['noindex'] = true;
		}

		return $robots;
	}

	/**
	 * The local day a key names.
	 *
	 * @since TBD
	 *
	 * @param string $key A key, `Ymd` or `Ymd\THis`.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null for a malformed key or time.
	 */
	protected function day_of( string $key ): ?DateTimeImmutable {
		$utc    = new DateTimeZone( 'UTC' );
		$format = 8 === strlen( $key ) ? '!Ymd' : '!Ymd\THis';
		$moment = 1 === preg_match( '/^' . self::KEY_PATTERN . '$/', $key )
			? DateTimeImmutable::createFromFormat( $format, $key, $utc )
			: false;

		// A day or time that isn't one, such as T996099, rolls over, so it doesn't read back the same.
		if ( ! $moment || $moment->format( substr( $format, 1 ) ) !== $key ) {
			return null;
		}

		return $moment->setTime( 0, 0 );
	}

	/**
	 * The event's first occurrence on a local day.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return Occurrence|null The occurrence, or null if the day has none.
	 */
	protected function first_on( Event $event, DateTimeImmutable $day ): ?Occurrence {
		// A day's local dates start within a day either side of it in UTC.
		$candidates = $event->occurrences()->starting_in( $day->modify( '-1 day' ), $day->modify( '+2 days' ) );

		foreach ( $candidates as $occurrence ) {
			if ( $occurrence->start->format( 'Ymd' ) === $day->format( 'Ymd' ) ) {
				return $occurrence;
			}
		}

		return null;
	}

	/**
	 * The event's first occurrence after a local day.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return Occurrence|null The occurrence, or null if the series has none later.
	 */
	protected function next_after( Event $event, DateTimeImmutable $day ): ?Occurrence {
		$post_id = $event->post->ID ?? 0;
		$moved   = $event->occurrences()->moved();
		$found   = array_filter(
			$moved,
			static fn( Occurrence $occurrence ): bool => $occurrence->start->format( 'Ymd' ) > $day->format( 'Ymd' )
		);

		foreach ( $event->rules()->all() as $rule ) {
			$late = $this->first_of( $rule, $rule->next_date( $day->modify( '+1 day' ) ), $post_id );

			while ( $late && isset( $moved[ strtolower( $late->recurrence_id ) ] ) ) {
				$late = $rule->next_occurrence(
					$late->end->modify( '+1 second' ),
					$post_id,
					Event_Status::STATUS_SCHEDULED
				);
			}

			$found[] = $late;
		}

		return Schedule::merge( array_filter( $found ) )[0] ?? null;
	}

	/**
	 * A rule's first occurrence on an occurrence.
	 *
	 * @since TBD
	 *
	 * @param Rule                   $rule    The rule.
	 * @param DateTimeImmutable|null $date    The occurrence, or null when the rule has no more.
	 * @param int                    $post_id The event post ID.
	 *
	 * @return Occurrence|null The occurrence, or null without an occurrence.
	 */
	protected function first_of( Rule $rule, ?DateTimeImmutable $date, int $post_id ): ?Occurrence {
		if ( ! $date ) {
			return null;
		}

		// By start from the local day, so a long occurrence before it isn't picked. Two days, as a clock change can
		// move the day's date past midnight.
		$from        = new DateTimeImmutable( $date->format( 'Y-m-d' ), $rule->timezone );
		$occurrences = $rule->starting(
			$from,
			$from->modify( '+2 days' ),
			$post_id,
			Event_Status::STATUS_SCHEDULED,
			1
		);

		return $occurrences[0] ?? null;
	}

	/**
	 * Whether a local day falls within a repeating event's occurrences, from its first to its last.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return bool True between the first rule's start and the last rule's end, or with no end.
	 */
	protected function within_dates( Event $event, DateTimeImmutable $day ): bool {
		$rules  = $event->rules()->all();
		$starts = array_map( static fn( Rule $rule ): DateTimeImmutable => $rule->starts_on, $rules );
		$ends   = array_map( static fn( Rule $rule ): ?DateTimeImmutable => $rule->ends_on, $rules );

		// A gap between rules is still within the series, so the series' own bounds count.
		$after  = $starts && min( $starts ) <= $day;
		$before = in_array( null, $ends, true ) || ( $ends && $day <= max( $ends ) );

		return $after && $before;
	}

	/**
	 * Redirect and stop.
	 *
	 * @since TBD
	 *
	 * @param string $url    The URL.
	 * @param int    $status The HTTP status.
	 *
	 * @return void
	 */
	protected function redirect( string $url, int $status ): void {
		wp_safe_redirect( $url, $status );
		Utility::safe_exit();
	}

	/**
	 * Answer with the 404 page.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function not_found(): void {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();

		// WordPress would otherwise find the event by its slug, and redirect to it.
		add_filter( 'redirect_canonical', '__return_false' );
	}
}
