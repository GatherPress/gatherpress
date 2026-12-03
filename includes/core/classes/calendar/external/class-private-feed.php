<?php
/**
 * Token-protected calendar feeds for private events.
 *
 * This file defines the `Private_Feed` class, which gives every user a secret
 * calendar subscription URL. Calendar apps cannot log in, so the token in the
 * URL stands in for the login: a request to a token URL runs as the token's
 * owner, and the feed lists the private events that user can read.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP;
use WP_Post;
use WP_Post_Type;
use WP_User;

/**
 * Serves the iCal feeds at secret, per-user URLs.
 *
 * URL shapes, modelled on Google Calendar's private address:
 *
 * - `/private/<token>/feed/ical` for every event the user can read.
 * - `/event/<slug>/private/<token>/ical` for one event.
 *
 * The rules map onto the same query vars as the public feeds, so the existing
 * endpoints, templates and cache handle the request. The only addition is the
 * user: once WordPress has matched a token rule, the request runs as the
 * token's owner. An unknown token gets a 404.
 *
 * @since TBD
 */
final class Private_Feed {
	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * User meta key holding the subscription token.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const TOKEN_META = 'gatherpress_calendar_subscription_token';

	/**
	 * Query var carrying the token from the rewrite rule.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_calendar_token';

	/**
	 * URL segment that introduces the token.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const PATH = 'private';

	/**
	 * Length of a token, in characters.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const TOKEN_LENGTH = 32;

	/**
	 * Form field that asks for a new token on the profile screen.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const REGENERATE_FIELD = 'gatherpress_regenerate_calendar_token';

	/**
	 * Rewrite rules this class registered, keyed by regex.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	protected array $rules = array();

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

		add_action( 'show_user_profile', array( $this, 'profile_fields' ), 20 );
		add_action( 'edit_user_profile', array( $this, 'profile_fields' ), 20 );
		add_action( 'personal_options_update', array( $this, 'save_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile_fields' ) );
	}

	/**
	 * Register the rewrite rules for the token URLs.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rules(): void {
		$post_types = get_post_types_by_support( Event::SUPPORT );

		if ( empty( $post_types ) ) {
			return;
		}

		$token = sprintf( '([A-Za-z0-9]{%d})', self::TOKEN_LENGTH );
		$ical  = Setup::ICAL_SLUG;

		// Sitewide feed: private/<token>/feed/ical.
		$this->add_rule(
			sprintf( '%s/%s/feed/(%s)/?$', self::PATH, $token, $ical ),
			array(
				'feed'           => '$matches[2]',
				Setup::QUERY_VAR => '$matches[2]',
				self::QUERY_VAR  => '$matches[1]',
			)
		);

		// Single event: event/<slug>/private/<token>/ical.
		foreach ( $post_types as $post_type ) {
			$base = $this->get_rewrite_base( $post_type );

			if ( '' === $base ) {
				continue;
			}

			$this->add_rule(
				sprintf( '%s/([^/]+)/%s/%s/(%s)/?$', $base, self::PATH, $token, $ical ),
				array(
					$post_type       => '$matches[1]',
					self::QUERY_VAR  => '$matches[2]',
					Setup::QUERY_VAR => '$matches[3]',
				)
			);
		}
	}

	/**
	 * Add one rewrite rule, flushing stored rules when it is new or changed.
	 *
	 * @since TBD
	 *
	 * @param string                $regex The rule's regular expression.
	 * @param array<string, string> $atts  Query vars the rule sets.
	 *
	 * @return void
	 */
	protected function add_rule( string $regex, array $atts ): void {
		$query = add_query_arg( $atts, 'index.php' );

		add_rewrite_rule( $regex, $query, 'top' );

		$this->rules[ $regex ] = $query;

		$stored = get_option( 'rewrite_rules' );

		if ( ! isset( $stored[ $regex ] ) || $stored[ $regex ] !== $query ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * The rewrite base of a post type, the way core builds its own rules.
	 *
	 * @since TBD
	 *
	 * @param string $post_type Post type name.
	 *
	 * @return string The rewrite base, or an empty string when the post type has no rewrites.
	 */
	protected function get_rewrite_base( string $post_type ): string {
		global $wp_rewrite;

		$post_type_object = get_post_type_object( $post_type );

		if ( ! $post_type_object instanceof WP_Post_Type || empty( $post_type_object->rewrite['slug'] ) ) {
			return '';
		}

		$prefix = ( $post_type_object->rewrite['with_front'] ?? true )
			? substr( $wp_rewrite->front, 1 )
			: $wp_rewrite->root;

		return $prefix . $post_type_object->rewrite['slug'];
	}

	/**
	 * Allow the token query var.
	 *
	 * @since TBD
	 *
	 * @param string[] $public_query_vars Allowed query var names.
	 *
	 * @return string[] The query var names, with the token's added.
	 */
	public function allow_query_vars( array $public_query_vars ): array {
		$public_query_vars[] = self::QUERY_VAR;

		return $public_query_vars;
	}

	/**
	 * Run a token request as the token's owner.
	 *
	 * Fires on `parse_request`, after WordPress matched the URL and before the
	 * main query runs, so the events query and the feed cache see the user.
	 * The token is honoured only when one of this class' rules matched: a
	 * token in the query string of any other URL is dropped, so it can never
	 * log anyone in on a regular page.
	 *
	 * @since TBD
	 *
	 * @param WP $wp Current WordPress environment instance.
	 *
	 * @return void
	 */
	public function authenticate( WP $wp ): void {
		if ( empty( $wp->query_vars[ self::QUERY_VAR ] ) ) {
			return;
		}

		$token = (string) $wp->query_vars[ self::QUERY_VAR ];

		unset( $wp->query_vars[ self::QUERY_VAR ] );

		if ( ! isset( $this->rules[ (string) $wp->matched_rule ] ) ) {
			return;
		}

		$user_id = $this->get_user_id_by_token( $token );

		if ( 0 === $user_id ) {
			$wp->query_vars = array( 'error' => '404' );

			return;
		}

		wp_set_current_user( $user_id );

		// The address is a secret: keep it out of search engines.
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/**
	 * Find the user a token belongs to.
	 *
	 * @since TBD
	 *
	 * @param string $token The token from the URL.
	 *
	 * @return int The user ID, or 0 when no single user holds the token.
	 */
	public function get_user_id_by_token( string $token ): int {
		if ( ! $this->is_well_formed( $token ) ) {
			return 0;
		}

		$user_ids = get_users(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_key'    => self::TOKEN_META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_value'  => $token,
				'fields'      => 'ID',
				'number'      => 2,
				'count_total' => false,
				'blog_id'     => 0,
			)
		);

		if ( 1 !== count( $user_ids ) ) {
			return 0;
		}

		$user_id = (int) $user_ids[0];

		// The database comparison may ignore case; the token must not.
		if ( ! hash_equals( $this->get_token( $user_id, false ), $token ) ) {
			return 0;
		}

		return $user_id;
	}

	/**
	 * Whether a string has the shape of a token.
	 *
	 * @since TBD
	 *
	 * @param string $token String to check.
	 *
	 * @return bool True for a string of the token length made of letters and digits.
	 */
	public function is_well_formed( string $token ): bool {
		return 1 === preg_match( sprintf( '/^[A-Za-z0-9]{%d}$/', self::TOKEN_LENGTH ), $token );
	}

	/**
	 * A user's token, created the first time it is needed.
	 *
	 * @since TBD
	 *
	 * @param int  $user_id User ID.
	 * @param bool $create  Optional. Create a token when the user has none. Default true.
	 *
	 * @return string The token, or an empty string when there is none.
	 */
	public function get_token( int $user_id, bool $create = true ): string {
		$token = (string) get_user_meta( $user_id, self::TOKEN_META, true );

		if ( $this->is_well_formed( $token ) ) {
			return $token;
		}

		if ( ! $create || ! get_userdata( $user_id ) instanceof WP_User ) {
			return '';
		}

		return $this->regenerate_token( $user_id );
	}

	/**
	 * Give a user a new token, which ends every subscription made with the old one.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The new token.
	 */
	public function regenerate_token( int $user_id ): string {
		$token = wp_generate_password( self::TOKEN_LENGTH, false, false );

		update_user_meta( $user_id, self::TOKEN_META, $token );

		return $token;
	}

	/**
	 * A user's private subscription URL for every event they can read.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The URL, or an empty string without pretty permalinks.
	 */
	public function get_feed_url( int $user_id ): string {
		$token = $this->get_url_token( $user_id );

		if ( '' === $token ) {
			return '';
		}

		return home_url( user_trailingslashit( sprintf( '%s/%s/feed/%s', self::PATH, $token, Setup::ICAL_SLUG ) ) );
	}

	/**
	 * A user's private calendar URL for one event.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $event   The event.
	 * @param int     $user_id User ID.
	 *
	 * @return string The URL, or an empty string without pretty permalinks or for a post that is not an event.
	 */
	public function get_event_url( WP_Post $event, int $user_id ): string {
		if ( ! post_type_supports( $event->post_type, Event::SUPPORT ) ) {
			return '';
		}

		$token = $this->get_url_token( $user_id );

		if ( '' === $token ) {
			return '';
		}

		$base = $this->get_rewrite_base( $event->post_type );

		if ( '' === $base ) {
			return '';
		}

		return home_url(
			user_trailingslashit(
				sprintf( '%s/%s/%s/%s/%s', $base, $event->post_name, self::PATH, $token, Setup::ICAL_SLUG )
			)
		);
	}

	/**
	 * The token to put in a URL, when the site has URLs for it.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The token, or an empty string without pretty permalinks.
	 */
	protected function get_url_token( int $user_id ): string {
		if ( ! get_option( 'permalink_structure' ) ) {
			return '';
		}

		return $this->get_token( $user_id );
	}

	/**
	 * Show the subscription URL on the profile screen.
	 *
	 * The URL is a secret, so only its owner sees it. Someone editing another
	 * user's profile can still issue a new token, which ends that user's
	 * subscriptions.
	 *
	 * @since TBD
	 *
	 * @param WP_User $user The user whose profile is shown.
	 *
	 * @return void
	 */
	public function profile_fields( WP_User $user ): void {
		$is_own = get_current_user_id() === $user->ID;

		Utility::render_template(
			sprintf( '%s/includes/templates/admin/user/calendar-subscription.php', GATHERPRESS_CORE_PATH ),
			array(
				'feed_url'         => $is_own ? $this->get_feed_url( $user->ID ) : '',
				'is_own'           => $is_own,
				'regenerate_field' => self::REGENERATE_FIELD,
			),
			true
		);
	}

	/**
	 * Issue a new token when the profile form asks for one.
	 *
	 * @since TBD
	 *
	 * @param int $user_id The ID of the user being saved.
	 *
	 * @return void
	 */
	public function save_profile_fields( int $user_id ): void {
		$nonce = Utility::get_http_input( INPUT_POST, '_wpnonce' );

		if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'update-user_' . $user_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		if ( '1' !== Utility::get_http_input( INPUT_POST, self::REGENERATE_FIELD ) ) {
			return;
		}

		$this->regenerate_token( $user_id );
	}
}
