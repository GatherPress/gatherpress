<?php
/**
 * Per-user tokens for the private calendar feed.
 *
 * This file defines the `Feed_Token` class, which creates, keeps, replaces
 * and checks the secret token in each user's private calendar feed address.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_User;

/**
 * Creates, replaces and checks private calendar feed tokens.
 *
 * The address carries a key made of the user ID and the token, such as
 * `12-<token>`. The ID finds the user with a cached primary-key read, and the
 * token proves the address was given out by the site.
 *
 * The token lives in user meta, which a multisite network shares, so one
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
	 * User meta key holding the token.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const TOKEN_META = 'gatherpress_calendar_subscription_token';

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

		return $this->regenerate( $user_id );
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
	public function regenerate( int $user_id ): string {
		$token = wp_generate_password( self::TOKEN_LENGTH, false, false );

		update_user_meta( $user_id, self::TOKEN_META, $token );

		return $token;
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
		$pattern = sprintf( '/^([1-9][0-9]*)-([A-Za-z0-9]{%d})$/', self::TOKEN_LENGTH );

		if ( 1 !== preg_match( $pattern, $key, $matches ) ) {
			return 0;
		}

		$user_id = (int) $matches[1];
		$token   = $this->get_token( $user_id, false );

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

		$this->regenerate( $user_id );
	}
}
