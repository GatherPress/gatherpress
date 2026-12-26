<?php
/**
 * Per-user tokens for the private calendar feed.
 *
 * This file defines the `Feed_Token` class, which calculates, replaces and
 * checks the secret token in each user's private calendar feed address.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Error;
use WP_User;

/**
 * Calculates, replaces and checks private calendar feed tokens.
 *
 * The address carries a key made of the user ID and the token, such as
 * `12-<token>`. The ID finds the user with a cached primary-key read, and the
 * token proves the address was given out by the site.
 *
 * The token is not stored. It is an HMAC of the user ID and a version number,
 * keyed with the site's `auth` salt, so showing an address never writes
 * anything and no working token sits in the database. Replacing the address
 * raises the version, kept in user meta. Changing the site's security salts
 * replaces every address, the same way it logs everyone out.
 *
 * User meta and the salts are shared across a multisite network, so one
 * address works on every site of the network the user belongs to. That is
 * intended: each site's feed still lists only the events the user can read
 * on that site.
 *
 * @since TBD
 */
final class Feed_Token {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * User meta key holding the token version, raised to replace the address.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const VERSION_META = 'gatherpress_calendar_token_version';

	/**
	 * Network option holding a random secret the tokens are signed with.
	 *
	 * The version alone is no secret, so without this an uninstall that
	 * drops the versions would bring every replaced address back.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const SECRET_OPTION = 'gatherpress_calendar_token_secret';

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
	 * Why a user's token couldn't be replaced on this profile save, by user ID.
	 *
	 * @since TBD
	 *
	 * @var array<int, WP_Error>
	 */
	private array $save_errors = array();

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
		// Priority 11 so the box comes after the GatherPress profile fields from
		// `User`, which is set up after the calendar classes.
		add_action( 'show_user_profile', array( $this, 'profile_fields' ), 11 );
		add_action( 'edit_user_profile', array( $this, 'profile_fields' ), 11 );
		add_action( 'personal_options_update', array( $this, 'save_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile_fields' ) );
		add_action( 'user_profile_update_errors', array( $this, 'add_profile_errors' ), 10, 3 );
	}

	/**
	 * A user's token, calculated from their ID and token version.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The token, or an empty string for a user that doesn't exist or
	 *                when the secret couldn't be stored, since a token signed without
	 *                it would stop working once the secret is stored.
	 */
	public function get_token( int $user_id ): string {
		$secret = get_userdata( $user_id ) instanceof WP_User ? $this->get_secret() : '';

		if ( '' === $secret ) {
			return '';
		}

		$version = $this->get_version( $user_id );
		$hash    = hash_hmac( 'sha256', sprintf( '%d|%d', $user_id, $version ), wp_salt( 'auth' ) . $secret );

		return substr( $hash, 0, self::TOKEN_LENGTH );
	}

	/**
	 * Give a user a new token, which ends every subscription made with the old one.
	 *
	 * The version only moves forward: when two requests replace the token at
	 * once, one of them wins and both return its token.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string|WP_Error The new token, or an error when the version or the secret couldn't be saved.
	 */
	public function regenerate( int $user_id ): string|WP_Error {
		$current = $this->get_version( $user_id );

		if ( 0 === $current ) {
			$saved = add_user_meta( $user_id, self::VERSION_META, 1, true );
		} else {
			// Only from the version read here, so a slower request that read an
			// older version can't set it back and bring a replaced token back.
			$saved = update_user_meta( $user_id, self::VERSION_META, $current + 1, (string) $current );
		}

		if ( false === $saved ) {
			// Another request may have replaced the token first: read what it saved.
			wp_cache_delete( $user_id, 'user_meta' );

			if ( $this->get_version( $user_id ) <= $current ) {
				return $this->not_replaced();
			}
		}

		$token = $this->get_token( $user_id );

		return '' === $token ? $this->not_replaced() : $token;
	}

	/**
	 * The key that goes in a user's address: the user ID, a hyphen and the token.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The key, or an empty string for a user that doesn't exist.
	 */
	public function get_key( int $user_id ): string {
		$token = $this->get_token( $user_id );

		return '' === $token ? '' : sprintf( '%d-%s', $user_id, $token );
	}

	/**
	 * Find the user a key from an address belongs to.
	 *
	 * @since TBD
	 *
	 * @param string $key The key from the URL.
	 *
	 * @return int The user ID, or 0 when the key is malformed or its token is wrong.
	 */
	public function get_user_id_by_key( string $key ): int {
		$pattern = sprintf( '/^([1-9][0-9]*)-([0-9a-f]{%d})$/', self::TOKEN_LENGTH );

		if ( 1 !== preg_match( $pattern, $key, $matches ) ) {
			return 0;
		}

		$user_id = (int) $matches[1];
		$token   = $this->get_token( $user_id );

		if ( '' === $token || ! hash_equals( $token, $matches[2] ) ) {
			return 0;
		}

		return $user_id;
	}

	/**
	 * Show the box that replaces the address on the profile screen.
	 *
	 * The address itself is given out on the site, through the
	 * `#gatherpress-calendar-subscribe-private-url` placeholder.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function profile_fields(): void {
		Utility::render_template(
			sprintf( '%s/includes/templates/admin/user/calendar-subscription.php', GATHERPRESS_CORE_PATH ),
			array(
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

		$result = $this->regenerate( $user_id );

		if ( $result instanceof WP_Error ) {
			$this->save_errors[ $user_id ] = $result;
		}
	}

	/**
	 * Show why the token couldn't be replaced among the profile screen's errors.
	 *
	 * Fires on `user_profile_update_errors`, which runs after the profile
	 * update actions that replace the token.
	 *
	 * @since TBD
	 *
	 * @param WP_Error    $errors The profile screen's errors.
	 * @param bool        $update Whether an existing user is being updated.
	 * @param object|null $user   The user being saved.
	 *
	 * @return void
	 */
	public function add_profile_errors( WP_Error $errors, bool $update = false, ?object $user = null ): void {
		$user_id = (int) ( $user->ID ?? 0 );

		if ( ! $update || ! isset( $this->save_errors[ $user_id ] ) ) {
			return;
		}

		$errors->merge_from( $this->save_errors[ $user_id ] );

		unset( $this->save_errors[ $user_id ] );
	}

	/**
	 * The error for a token that couldn't be replaced.
	 *
	 * @since TBD
	 *
	 * @return WP_Error The error.
	 */
	private function not_replaced(): WP_Error {
		return new WP_Error(
			'gatherpress_calendar_token_not_replaced',
			__( 'The calendar subscription address could not be replaced. Please try again.', 'gatherpress' )
		);
	}

	/**
	 * The random secret the tokens are signed with, created on first use.
	 *
	 * It is network-wide, like the user meta that holds the versions, so one
	 * address still works on every site the user belongs to.
	 *
	 * @since TBD
	 *
	 * @return string The secret.
	 */
	private function get_secret(): string {
		$secret = (string) get_site_option( self::SECRET_OPTION, '' );

		if ( '' === $secret ) {
			$this->add_secret( wp_generate_password( 64, true, true ) );

			$secret = (string) get_site_option( self::SECRET_OPTION, '' );
		}

		return $secret;
	}

	/**
	 * Store a secret unless one is already stored, then forget the cached one.
	 *
	 * `add_option()` overwrites a row it believes is missing, and the network
	 * table has no unique key, so two first uses at once could each keep a
	 * secret of their own. On a single site, the options table's unique key
	 * makes the insert keep the first secret. On a network, a database lock
	 * makes the check and the insert one step, and without the lock nothing
	 * is stored: no address is issued then, and a later request tries again.
	 * The cache is then cleared so this request reads the stored secret, as
	 * every later request will.
	 *
	 * @since TBD
	 *
	 * @global \wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param string $secret The secret to store.
	 *
	 * @return void
	 */
	private function add_secret( string $secret ): void {
		global $wpdb;

		if ( is_multisite() ) {
			$network_id = get_current_network_id();
			// Locks are server-wide and their names at most 64 characters. md5() only shortens the name.
			$lock = 'gatherpress_' . md5( // NOSONAR.
				$wpdb->dbname . $wpdb->base_prefix . $network_id . self::SECRET_OPTION
			);

			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- A locked insert; the cache is cleared below.
			$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) );

			if ( ! $locked ) {
				return;
			}

			$stored = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT meta_id FROM %i WHERE site_id = %d AND meta_key = %s LIMIT 1',
					$wpdb->sitemeta,
					$network_id,
					self::SECRET_OPTION
				)
			);

			if ( null === $stored ) {
				$wpdb->insert(
					$wpdb->sitemeta,
					array(
						'site_id'    => $network_id,
						'meta_key'   => self::SECRET_OPTION,
						'meta_value' => $secret,
					)
				);
			}

			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			// phpcs:enable

			wp_cache_delete( $network_id . ':' . self::SECRET_OPTION, 'site-options' );
			wp_cache_delete( $network_id . ':notoptions', 'site-options' );

			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A guarded insert; the cache is cleared below.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$wpdb->options,
				self::SECRET_OPTION,
				$secret
			)
		);

		wp_cache_delete( self::SECRET_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * A user's token version, 0 before the token is first replaced.
	 *
	 * The highest stored value counts. Two first replacements at once can each
	 * add a row, since WordPress can't add one atomically, and a stale row must
	 * never bring back a replaced token.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return int The version.
	 */
	private function get_version( int $user_id ): int {
		$versions = array_map( 'intval', (array) get_user_meta( $user_id, self::VERSION_META, false ) );

		return $versions ? max( $versions ) : 0;
	}
}
