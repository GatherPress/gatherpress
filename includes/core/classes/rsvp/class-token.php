<?php
/**
 * Manages RSVP token functionality for event comments.
 *
 * This class handles the creation, validation, and management of secure tokens
 * associated with RSVP comments. Tokens are used for email verification and
 * allowing anonymous users to modify their RSVP status via email links.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.33.0
 */

namespace GatherPress\Core\Rsvp;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Utility;
use WP_Comment;
use WP_Post;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Handles RSVP token operations for event comments.
 *
 * The Token class provides secure token generation and validation for RSVP comments.
 * It enables email-based RSVP management for both logged-in and anonymous users.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.34.0
 *
 * @phpstan-type CookieOptions array{
 *     expires: int,
 *     path: string,
 *     domain: string,
 *     secure: bool,
 *     httponly: bool,
 *     samesite: 'Lax'
 * }
 */
final class Token {

	/**
	 * The RSVP token's name.
	 *
	 * The magic-link URL and the comment meta key add the `gatherpress_`
	 * prefix with `Utility::prefix_key()`.
	 *
	 * @since 0.34.0
	 * @var string
	 */
	const NAME = 'rsvp_token';

	/**
	 * The length of the generated token.
	 *
	 * @since 0.34.0
	 * @var int
	 */
	const TOKEN_LENGTH = 32;

	/**
	 * The meta key prefix for storing tokens.
	 *
	 * @since 0.34.0
	 * @var string
	 */
	const META_KEY_PREFIX = '_';

	/**
	 * Comment meta that marks an RSVP a moderator unapproved.
	 *
	 * An unapproved RSVP has the same comment status as one nobody confirmed
	 * yet, so this is what tells the two apart.
	 *
	 * @since 0.37.3
	 * @var string
	 */
	const UNAPPROVED_META_KEY = '_gatherpress_rsvp_unapproved';

	/**
	 * Prefix of the session cookie that holds an event's token.
	 *
	 * Each event gets its own cookie, named with the event's post ID.
	 *
	 * @since 0.37.0
	 * @var string
	 */
	const COOKIE_PREFIX = 'gatherpress_rsvp_token_';

	/**
	 * The comment object associated with this token.
	 *
	 * @since 0.34.0
	 * @var WP_Comment|null
	 */
	private ?WP_Comment $comment = null;

	/**
	 * The cached token string.
	 *
	 * @since 0.34.0
	 * @var string
	 */
	private string $token = '';

	/**
	 * Class constructor.
	 *
	 * Initializes the token object with a comment ID and validates that it's an RSVP comment.
	 *
	 * @since 0.34.0
	 *
	 * @param int $comment_id The ID of the RSVP comment.
	 */
	public function __construct( int $comment_id ) {
		if ( ! Rsvp::is_comment_type( $comment_id ) ) {
			return;
		}

		$this->comment = get_comment( $comment_id );
	}

	/**
	 * Retrieves the token string for this RSVP comment.
	 *
	 * Returns the cached token if available, otherwise retrieves it from comment meta.
	 *
	 * @since 0.34.0
	 *
	 * @return string The token string, or empty string if no token exists.
	 */
	public function get_token(): string {
		if ( $this->token ) {
			return $this->token;
		}

		// Reject if there's no comment to read from, or if the token was issued
		// more than 24 hours ago. The cached token guard above makes this only
		// fire once per request anyway.
		if ( ! $this->comment
			|| ( strtotime( 'now' ) - $this->get_issued_time() ) >= HOUR_IN_SECONDS * 24
		) {
			return '';
		}

		$this->token = (string) get_comment_meta(
			(int) $this->comment->comment_ID,
			$this->get_meta_key(),
			true
		);

		return $this->token;
	}

	/**
	 * Approves the RSVP comment.
	 *
	 * Changes the comment status from pending to approved, typically used
	 * when a user clicks a verification link in their email.
	 *
	 * No-ops when the comment is already approved. The token URL is sticky
	 * — the user's browser keeps `?gatherpress_rsvp_token=…` on reload and
	 * on every subsequent click inside the event page — so `init` would
	 * otherwise re-run `wp_set_comment_status()` on each request. WordPress
	 * only fires `wp_transition_comment_status` on actual status changes,
	 * but third-party listeners on that hook (e.g. ActivityPub) can crash
	 * on marginal inputs, and there's no reason to give them a repeat
	 * opportunity once the comment is already approved.
	 *
	 * After a successful status flip we invalidate two layers of cache so
	 * the page rendered in the same request — and on any subsequent
	 * anonymous visit to the canonical event URL — reflects the new RSVP:
	 *
	 *   1. The `Cache` entry (a per-event transient) — the per-event
	 *      response cache that `Rsvp::responses()` reads. Without this,
	 *      the rsvp / rsvp-response blocks still pull the pre-approval
	 *      list on the very same page render that follows token
	 *      redemption (see #1626).
	 *   2. `clean_post_cache()` — bumps WP's lastpostmodified and fires
	 *      the `clean_post_cache` action that page-cache plugins
	 *      (WP Rocket, W3TC, etc.) listen to for purging the canonical
	 *      permalink's cached HTML. Without this, anonymous visitors
	 *      hitting the cached event page after someone redeems a token
	 *      keep seeing the stale rendered RSVP list.
	 *
	 * @since 0.34.0
	 *
	 * @return void
	 */
	public function approve_comment(): void {
		if ( ! $this->comment ) {
			return;
		}

		if ( '1' === (string) $this->comment->comment_approved ) {
			return;
		}

		wp_set_comment_status( (int) $this->comment->comment_ID, 'approve' );

		$post_id = (int) $this->comment->comment_post_ID;

		if ( $post_id ) {
			( new Cache( $post_id ) )->delete();
			clean_post_cache( $post_id );
		}
	}

	/**
	 * Whether a moderator took this RSVP off the list.
	 *
	 * True for an RSVP marked as spam, trashed, or moved to unapproved by a
	 * moderator. A link or a session must not bring one back; only a moderator
	 * approving it again does.
	 *
	 * @since 0.37.3
	 *
	 * @return bool True when the RSVP was moderated, or there is no RSVP.
	 */
	public function is_moderated(): bool {
		return ! $this->comment
			|| ! in_array(
				(string) $this->comment->comment_approved,
				array( '0', '1', ...Schedule_Change::RECORDS ),
				true
			)
			|| '' !== (string) get_comment_meta( (int) $this->comment->comment_ID, self::UNAPPROVED_META_KEY, true );
	}

	/**
	 * Gets the meta key for storing the token.
	 *
	 * @since 0.34.0
	 *
	 * @return string The formatted meta key.
	 */
	private function get_meta_key(): string {
		return sprintf( '%s%s', self::META_KEY_PREFIX, Utility::prefix_key( self::NAME ) );
	}

	/**
	 * Gets the meta key for when the token was issued.
	 *
	 * @since 0.37.0
	 *
	 * @return string The meta key.
	 */
	private function get_issued_meta_key(): string {
		return sprintf( '%s_issued', $this->get_meta_key() );
	}

	/**
	 * Gets when the token was issued, which starts its 24 hours.
	 *
	 * The token is issued when the confirmation email goes out. Until then,
	 * and for tokens issued before this was stored, the RSVP's own date is
	 * used.
	 *
	 * @since 0.37.0
	 *
	 * @return int Unix timestamp, or 0 without a comment.
	 */
	public function get_issued_time(): int {
		if ( ! $this->comment ) {
			return 0;
		}

		$issued = (int) get_comment_meta( (int) $this->comment->comment_ID, $this->get_issued_meta_key(), true );

		return $issued ? $issued : (int) strtotime( $this->comment->comment_date );
	}

	/**
	 * Generates a new secure token for this RSVP comment.
	 *
	 * Creates a secure random token and saves it to comment meta.
	 *
	 * @since 0.34.0
	 *
	 * @return self Returns the current instance for method chaining.
	 */
	public function generate_token(): self {
		if ( ! $this->comment ) {
			return $this;
		}

		$this->token = $this->create_secure_token();
		$this->save_token_to_meta();

		return $this;
	}

	/**
	 * Creates a secure random token.
	 *
	 * @since 0.34.0
	 *
	 * @return string The generated token.
	 */
	private function create_secure_token(): string {
		return wp_generate_password( self::TOKEN_LENGTH, false );
	}

	/**
	 * Saves the current token, and when it was issued, to comment meta.
	 *
	 * @since 0.34.0
	 * @since 0.37.0 Also saves when the token was issued.
	 *
	 * @return void
	 */
	private function save_token_to_meta(): void {
		// Without a comment there is no meta row to write the token to.
		if ( ! $this->comment ) {
			return;
		}

		update_comment_meta(
			(int) $this->comment->comment_ID,
			$this->get_meta_key(),
			$this->token
		);
		update_comment_meta( (int) $this->comment->comment_ID, $this->get_issued_meta_key(), time() );
	}

	/**
	 * Retrieves the comment object associated with this token.
	 *
	 * @since 0.34.0
	 *
	 * @return WP_Comment|null The comment object, or null if not set.
	 */
	public function get_comment(): ?WP_Comment {
		return $this->comment;
	}

	/**
	 * Retrieves the event post object associated with this token.
	 *
	 * @since 0.34.0
	 *
	 * @return WP_Post|null The event post object, or null if not set.
	 */
	public function get_post(): ?WP_Post {
		$comment = $this->get_comment();

		if ( ! $comment ) {
			return null;
		}

		$post = get_post( (int) $comment->comment_post_ID );

		if ( ! $post || ! post_type_supports( (string) get_post_type( $post ), Rsvp::SUPPORT ) ) {
			return null;
		}

		return $post;
	}

	/**
	 * Retrieves the email address from the RSVP comment.
	 *
	 * The address says whose RSVP the token is for, so it is read as stored:
	 * `get_comment()` leaves it out of an anonymous RSVP.
	 *
	 * @since 0.34.0
	 * @since TBD    Returns the address of an anonymous RSVP too.
	 *
	 * @return string The comment author's email address, or empty string if not available.
	 */
	public function get_email(): string {
		$stored = Comment_Access::get_stored_comment( (int) $this->comment?->comment_ID );

		return (string) $stored?->comment_author_email;
	}

	/**
	 * Validates a token against the stored token for this comment.
	 *
	 * @since 0.34.0
	 *
	 * @param string $token The token to validate.
	 *
	 * @return bool True if the token is valid, false otherwise.
	 */
	public function is_valid( string $token ): bool {
		return ! empty( $token ) && hash_equals( $this->get_token(), $token );
	}

	/**
	 * Creates a Token instance from a token string.
	 *
	 * Parses the token string and validates it against the stored token.
	 * Returns null if the token string is invalid or doesn't match.
	 *
	 * @since 0.34.0
	 *
	 * @param string|null $token_string Token in format "commentId_token".
	 *
	 * @return self|null Instance if valid, null otherwise.
	 */
	public static function from_token_string( ?string $token_string ): ?self {
		$parts = self::parse_token_string( $token_string );

		if ( empty( $parts ) ) {
			return null;
		}

		$instance = new self( $parts['comment_id'] );

		// Validate the token matches.
		if ( ! $instance->is_valid( $parts['token'] ) ) {
			return null;
		}

		return $instance;
	}

	/**
	 * Parse token string into component parts.
	 *
	 * Splits a token string in the format "commentId_token" into its
	 * component parts for validation and instantiation.
	 *
	 * @since 0.34.0
	 *
	 * @param string|null $token_string Raw token string in format "commentId_token".
	 *
	 * @return array{comment_id: int, token: string}|array{} Array with 'comment_id' and 'token' keys, or empty
	 *                                                        array if invalid.
	 */
	public static function parse_token_string( ?string $token_string ): array {
		if ( empty( $token_string ) ) {
			return array();
		}

		$parts = explode( '_', $token_string, 2 );

		if ( 2 !== count( $parts ) || ! is_numeric( $parts[0] ) ) {
			return array();
		}

		return array(
			'comment_id' => (int) $parts[0],
			'token'      => $parts[1],
		);
	}

	/**
	 * Creates a Token instance from a URL parameter.
	 *
	 * Retrieves the token from GET request and attempts to create
	 * a valid instance. Useful for handling magic link clicks.
	 *
	 * @since 0.34.0
	 *
	 * @return self|null Instance if valid token found, null otherwise.
	 */
	public static function from_url_parameter(): ?self {
		$token_param = Utility::get_http_input( INPUT_GET, Utility::prefix_key( self::NAME ) );

		return self::from_token_string( $token_param );
	}

	/**
	 * Creates a Token instance from an event's session cookie.
	 *
	 * Clicking the magic link moves the token from the URL into this cookie,
	 * so the RSVP block and REST requests read it from here.
	 *
	 * The session lasts only while the RSVP is approved. The cookie is set
	 * once the RSVP is confirmed, so one that is no longer approved was taken
	 * off the list by a moderator. One a schedule change moved or canceled still
	 * says whose session it is. It also lasts only while the viewer can see
	 * the event (see `admits_session()`).
	 *
	 * @since 0.37.0
	 * @since 0.37.3 Returns nothing once the RSVP is no longer approved.
	 * @since 0.37.4 Returns nothing for an event the viewer can't see: a draft or trashed one, a private one they
	 *               may not read, or one whose password they haven't entered.
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return self|null Instance if the cookie holds a valid token for this event, null otherwise.
	 */
	public static function from_cookie( int $post_id ): ?self {
		$token = self::from_token_string(
			Utility::get_http_input( INPUT_COOKIE, self::get_cookie_name( $post_id ) )
		);

		// A cookie only vouches for the event it was set for.
		return $token?->get_post()?->ID === $post_id
			&& in_array( $token->get_comment()?->comment_approved, array( '1', ...Schedule_Change::RECORDS ), true )
			&& self::admits_session( $post_id )
			? $token
			: null;
	}

	/**
	 * Whether the request may change an RSVP with an event's session cookie.
	 *
	 * The cookie has no nonce beside it, and browsers send it when a link on
	 * another site is followed, so only a POST from the site's own pages may
	 * use it. Any route that changes something for a session needs this check;
	 * `from_cookie()` alone only says who the attendee is.
	 *
	 * @since 0.37.3
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True when the session may be used.
	 */
	public static function can_authorize_change( int $post_id ): bool {
		// Read the real method, not the `_method` override core honors.
		return 'POST' === strtoupper( Utility::get_server_input( 'REQUEST_METHOD' ) )
			&& Utility::is_same_origin_request()
			&& null !== self::from_cookie( $post_id );
	}

	/**
	 * Whether a magic-link session may act on an event.
	 *
	 * A session may only act on an event the browser holding it can view: a
	 * published one, once any password is entered, or a private one the
	 * logged-in user may read. A draft or trashed event never takes changes
	 * or shows its online link to a session.
	 *
	 * @since 0.37.4
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True when a session may act on the event.
	 */
	public static function admits_session( int $post_id ): bool {
		return in_array( get_post_status( $post_id ), array( 'publish', 'private' ), true )
			&& Event::can_read_rsvps( $post_id );
	}

	/**
	 * Check whether the request carries a session cookie for any event.
	 *
	 * @since 0.37.0
	 *
	 * @return bool True when at least one event's session cookie is present.
	 */
	public static function has_session_cookie(): bool {
		// Cookie names carry the event ID, so this lists them all instead of
		// reading one name through Utility::get_http_input().
		return (bool) array_filter(
			array_keys( $_COOKIE ),
			static fn( $name ): bool => str_starts_with( (string) $name, self::COOKIE_PREFIX )
		);
	}

	/**
	 * Get the name of an event's session cookie.
	 *
	 * @since 0.37.0
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return string The cookie name.
	 */
	public static function get_cookie_name( int $post_id ): string {
		return self::COOKIE_PREFIX . $post_id;
	}

	/**
	 * Get the options for the session cookie.
	 *
	 * The cookie has no expiry, so the browser drops it when it closes. It is
	 * hidden from scripts and only sent on same-site requests and top-level
	 * links.
	 *
	 * @since 0.37.0
	 *
	 * @return CookieOptions The options for `setcookie()`.
	 */
	public static function get_cookie_options(): array {
		return array(
			'expires'  => 0,
			'path'     => COOKIEPATH,
			'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}

	/**
	 * Get the token with its comment ID, the way the URL and cookie carry it.
	 *
	 * @since 0.37.0
	 *
	 * @return string The `{comment_id}_{token}` string, or empty without a comment or token.
	 */
	public function get_token_string(): string {
		$token = $this->get_token();

		if ( ! $this->comment || '' === $token ) {
			return '';
		}

		return $this->format_token_value( (int) $this->comment->comment_ID, $token );
	}

	/**
	 * Generates the confirmation URL with the event URL and token parameter.
	 *
	 * @since 0.34.0
	 *
	 * @return string The confirmation URL, or empty string if post not found.
	 */
	public function generate_url(): string {
		$post    = $this->get_post();
		$comment = $this->get_comment();
		$token   = $this->get_token();

		if ( ! $this->has_required_url_components( $post, $comment, $token ) ) {
			return '';
		}

		// The RSVP's own occurrence's page, for a repeating event.
		$event_url = Occurrence_Link::get_instance()->with_occurrence_of(
			(int) $comment->comment_ID,
			static fn(): string => (string) get_permalink( $post )
		);

		if ( ! $event_url ) {
			return '';
		}

		$token_value = $this->format_token_value( (int) $comment->comment_ID, $token );

		return add_query_arg( Utility::prefix_key( self::NAME ), $token_value, $event_url );
	}

	/**
	 * Checks if all required components for URL generation are available.
	 *
	 * @since 0.34.0
	 *
	 * @param WP_Post|null    $post The post object.
	 * @param WP_Comment|null $comment The comment object.
	 * @param string          $token The token string.
	 *
	 * @phpstan-assert-if-true !null $post
	 * @phpstan-assert-if-true !null $comment
	 *
	 * @return bool True if all components are available, false otherwise.
	 */
	private function has_required_url_components( ?WP_Post $post, ?WP_Comment $comment, string $token ): bool {
		return $post instanceof WP_Post && $comment instanceof WP_Comment && ! empty( $token );
	}

	/**
	 * Formats the token value for URL inclusion.
	 *
	 * @since 0.34.0
	 *
	 * @param int    $comment_id The comment ID.
	 * @param string $token The token string.
	 *
	 * @return string The formatted token value.
	 */
	private function format_token_value( int $comment_id, string $token ): string {
		return sprintf( '%d_%s', $comment_id, $token );
	}
}
