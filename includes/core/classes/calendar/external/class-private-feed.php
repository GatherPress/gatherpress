<?php
/**
 * Token-protected calendar feed for private events.
 *
 * This file defines the `Private_Feed` class, which gives every user a secret
 * calendar subscription URL. Calendar apps cannot log in, so the token in the
 * URL stands in for the login: the feed on a token URL is built as the token's
 * owner, and lists the private events that user can read.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Core\Traits\Singleton;
use WP;

/**
 * Serves the sitewide iCal feed at a secret, per-user URL.
 *
 * The URL, modeled on Google Calendar's private address, is
 * `/private/<user_id>-<token>/feed/ical`. Its rewrite rule maps onto the same
 * query vars as the public sitewide feed, so the existing endpoint, template
 * and cache handle the request. The only addition is the user: the feed is
 * built as the token's owner, while the rest of the request runs logged out.
 * An unknown token gets a 404. The token itself is kept by `Feed_Token`.
 *
 * @since TBD
 */
final class Private_Feed {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Query var carrying the key (user ID and token) from the rewrite rule.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_calendar_token';

	/**
	 * URL segment that introduces the key.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const PATH = 'private';

	/**
	 * The key's owner for this request, or 0 when it isn't a valid private feed request.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	private int $owner = 0;

	/**
	 * The request's `If-None-Match`, held back from core's own check until the feed runs.
	 *
	 * @since TBD
	 *
	 * @var string|null
	 */
	private ?string $if_none_match = null;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// After every post type is registered, like the public endpoints.
		add_action( 'init', array( $this, 'register_rules' ), PHP_INT_MAX );
		add_filter( 'query_vars', array( $this, 'allow_query_vars' ) );
		add_action( 'parse_request', array( $this, 'authenticate' ) );
		add_action( 'send_headers', array( $this, 'restore_if_none_match' ) );
	}

	/**
	 * The rewrite rule's regular expression.
	 *
	 * It starts with the rewrite root, `index.php/` with index permalinks, as
	 * core's own rules do, so it matches whether or not the server sets
	 * `PATH_INFO`.
	 *
	 * @since TBD
	 *
	 * @return string The regex for `private/<user_id>-<token>/feed/ical`.
	 */
	public function get_rule(): string {
		global $wp_rewrite;

		return sprintf(
			'%s%s/([0-9]+-[0-9a-f]{%d})/feed/(%s)/?$',
			$wp_rewrite->root,
			self::PATH,
			Feed_Token::TOKEN_LENGTH,
			Setup::ICAL_SLUG
		);
	}

	/**
	 * Register the rewrite rule for the private feed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rules(): void {
		if ( empty( get_post_types_by_support( Event::SUPPORT ) ) ) {
			return;
		}

		$regex = $this->get_rule();
		$query = add_query_arg(
			array(
				'feed'           => '$matches[2]',
				Setup::QUERY_VAR => '$matches[2]',
				self::QUERY_VAR  => '$matches[1]',
			),
			'index.php'
		);

		add_rewrite_rule( $regex, $query, 'top' );
		Rewrite_Rules::get_instance()->track( $regex, $query );
	}

	/**
	 * Allow the key query var.
	 *
	 * @since TBD
	 *
	 * @param string[] $public_query_vars Allowed query var names.
	 *
	 * @return string[] The query var names, with the key's added.
	 */
	public function allow_query_vars( array $public_query_vars ): array {
		$public_query_vars[] = self::QUERY_VAR;

		return $public_query_vars;
	}

	/**
	 * Whether the current request is for a private feed URL, valid or not.
	 *
	 * Used to keep these URLs out of search engines.
	 *
	 * @since TBD
	 *
	 * @return bool True when WordPress matched the private feed rule.
	 */
	public function is_private_request(): bool {
		global $wp;

		return $wp instanceof WP && $this->get_rule() === (string) $wp->matched_rule;
	}

	/**
	 * Check a private feed request's key, and note its owner for the feed.
	 *
	 * Fires on `parse_request`, after WordPress matched the URL. It logs nobody
	 * in: the rest of the request, including every plugin's `wp` and
	 * `template_redirect` handlers, runs as a logged-out visitor, and only the
	 * feed itself is built as the owner, through `as_owner()`. So the key can
	 * read the feed and nothing else:
	 *
	 * - The key counts only when the private feed rule matched. A key in the
	 *   query string of any other URL is dropped. On the private feed URL a
	 *   missing or emptied key gets a 404, never the public feed.
	 * - Only GET and HEAD are served, since calendar apps send nothing else.
	 *   Other methods get a 404.
	 * - `WP::send_headers()` answers feeds from the site stamp, which doesn't
	 *   follow the owner's access, and exits with a 304 before the feed runs.
	 *   Its ETag can even reach a client, from a HEAD request. So both
	 *   validators are taken out of its way: `If-Modified-Since` is dropped,
	 *   and `If-None-Match` is held back and put back on `send_headers`, for
	 *   the feed to check against the hash of its body.
	 * - The resolved query must still be the sitewide iCal feed, and must not
	 *   carry any query var that changes what WordPress loads. WordPress lets
	 *   query string values replace the ones from the rule, so `?page_id=` or an
	 *   emptied `feed` could otherwise turn the request into another page, read
	 *   as the key's owner. Such a request gets a 404. Query vars that other
	 *   plugins add, such as a language, are left alone.
	 *
	 * Don't widen these checks without keeping the owner limited to the feed.
	 *
	 * @since TBD
	 *
	 * @param WP $wp Current WordPress environment instance.
	 *
	 * @return void
	 */
	public function authenticate( WP $wp ): void {
		$key                 = (string) ( $wp->query_vars[ self::QUERY_VAR ] ?? '' );
		$this->owner         = 0;
		$this->if_none_match = null;

		unset( $wp->query_vars[ self::QUERY_VAR ] );

		if ( $this->get_rule() !== (string) $wp->matched_rule ) {
			return;
		}

		$method  = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) );
		$user_id = in_array( $method, array( 'GET', 'HEAD' ), true ) && $this->is_feed_query( $wp->query_vars )
			? Feed_Token::get_instance()->get_user_id_by_key( $key )
			: 0;

		if ( 0 === $user_id ) {
			$wp->query_vars = array( 'error' => '404' );

			return;
		}

		$this->owner = $user_id;

		if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
			$this->if_none_match = sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) );
		}

		unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['HTTP_IF_NONE_MATCH'] );
	}

	/**
	 * Put back the `If-None-Match` held back from core's check, for the feed.
	 *
	 * Fires on `send_headers`, after core's conditional GET and before the
	 * feed template.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function restore_if_none_match(): void {
		if ( null === $this->if_none_match ) {
			return;
		}

		$_SERVER['HTTP_IF_NONE_MATCH'] = $this->if_none_match;
		$this->if_none_match           = null;
	}

	/**
	 * Run a callback as the private feed's owner, and switch back after.
	 *
	 * The events query, the feed cache and its headers decide what to list
	 * from the current user, so the feed is built inside this. Outside a valid
	 * private feed request the callback runs as the current user.
	 *
	 * @since TBD
	 *
	 * @param callable $callback What to run.
	 *
	 * @return mixed The callback's return value.
	 */
	public function as_owner( callable $callback ): mixed {
		if ( 0 === $this->owner ) {
			return $callback();
		}

		$previous = get_current_user_id();

		wp_set_current_user( $this->owner );

		try {
			return $callback();
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Whether resolved query vars are the sitewide iCal feed and nothing else.
	 *
	 * `feed` and the calendar query var must both be `ical`. Every other query
	 * var WordPress core knows, and every post type's query var, is refused,
	 * because those change what is loaded. Query vars that only plugins know,
	 * such as `lang` from a translation plugin, pass.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query_vars Query vars from `WP::parse_request()`.
	 *
	 * @return bool True when the query is the sitewide iCal feed.
	 */
	public function is_feed_query( array $query_vars ): bool {
		if (
			Setup::ICAL_SLUG !== ( $query_vars['feed'] ?? '' ) ||
			Setup::ICAL_SLUG !== ( $query_vars[ Setup::QUERY_VAR ] ?? '' )
		) {
			return false;
		}

		unset( $query_vars['feed'], $query_vars[ Setup::QUERY_VAR ] );

		return array() === array_intersect_key( $query_vars, array_flip( $this->get_refused_query_vars() ) );
	}

	/**
	 * Query vars a private feed request may not carry.
	 *
	 * WordPress core's own public and private query vars, as a fresh `WP`
	 * object lists them before plugins add theirs, and the query var of every
	 * post type and taxonomy that has one.
	 *
	 * @since TBD
	 *
	 * @return string[] The query var names.
	 */
	public function get_refused_query_vars(): array {
		$core = new WP();
		$vars = array_merge(
			$core->public_query_vars,
			$core->private_query_vars,
			wp_list_pluck( get_post_types( array(), 'objects' ), 'query_var' ),
			wp_list_pluck( get_taxonomies( array(), 'objects' ), 'query_var' )
		);

		return array_values( array_unique( array_filter( $vars, 'is_string' ) ) );
	}

	/**
	 * A user's private subscription URL for every event they can read.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The URL, or an empty string without pretty permalinks or for a user that doesn't exist.
	 */
	public function get_feed_url( int $user_id ): string {
		global $wp_rewrite;

		if ( $user_id <= 0 || ! get_option( 'permalink_structure' ) ) {
			return '';
		}

		$key = Feed_Token::get_instance()->get_key( $user_id );

		if ( '' === $key ) {
			return '';
		}

		// The root is `index.php/` with index permalinks, as in `get_feed_link()`.
		return home_url(
			user_trailingslashit( sprintf( '%s%s/%s/feed/%s', $wp_rewrite->root, self::PATH, $key, Setup::ICAL_SLUG ) )
		);
	}
}
