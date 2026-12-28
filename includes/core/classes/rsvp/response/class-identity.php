<?php
/**
 * Identity Object.
 *
 * @package GatherPress\Core\Rsvp\Response
 * @since 0.35.0
 */

namespace GatherPress\Core\Rsvp\Response;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use InvalidArgumentException;
use WP_User;

/**
 * Identity of the issuer of an RSVP response.
 *
 * @since 0.35.0
 *
 * @copyright 2025 André Menrath <andre.menrath@posteo.de>
 */
final class Identity {

	/**
	 * Display name of this identity.
	 *
	 * @since 0.35.0
	 *
	 * @var string
	 */
	public string $display_name;

	/**
	 * Constructor of an Identity.
	 *
	 * @since 0.35.0
	 * @throws InvalidArgumentException When trying to construct an invalid Identity (e.g. URL as user ID).
	 *
	 * @param Identity_Type $type  Identity type.
	 * @param string|int    $value Identity value.
	 */
	public function __construct(
		public readonly Identity_Type $type,
		public readonly string|int $value
	) {
		$this->assert_valid();
	}

	/**
	 * The identities this person RSVPs under: an account and its email address.
	 *
	 * @since 0.37.4
	 *
	 * @return Identity[] This identity, or the account's user ID and email address.
	 */
	public function same_person(): array {
		$user = match ( $this->type ) {
			Identity_Type::WP_USER_ID => get_userdata( (int) $this->value ),
			Identity_Type::EMAIL      => get_user_by( 'email', (string) $this->value ),
			default                   => false,
		};

		if ( ! $user instanceof WP_User ) {
			return array( $this );
		}

		return array(
			new self( Identity_Type::WP_USER_ID, $user->ID ),
			new self( Identity_Type::EMAIL, $user->user_email ),
		);
	}

	/**
	 * Validate identity.
	 *
	 * @since 0.35.0
	 * @throws InvalidArgumentException When trying to set an unknown Identity type.
	 *
	 * @return void
	 */
	private function assert_valid(): void {
		switch ( $this->type ) {
			case Identity_Type::EMAIL:
				if ( ! filter_var( $this->value, FILTER_VALIDATE_EMAIL ) ) {
					throw new InvalidArgumentException( 'Invalid email.' );
				}
				break;

			case Identity_Type::URL:
				if ( ! filter_var( $this->value, FILTER_VALIDATE_URL ) ) {
					throw new InvalidArgumentException( 'Invalid URL.' );
				}
				break;

			case Identity_Type::WP_USER_ID:
				if ( ! is_int( $this->value ) ) {
					throw new InvalidArgumentException( 'Invalid ID.' );
				}
				if ( ! get_user_by( 'id', $this->value ) ) {
					throw new InvalidArgumentException( 'User does not exist.' );
				}
				break;

			case Identity_Type::EXTERNAL_ID:
				if ( ! is_int( $this->value ) ) {
					throw new InvalidArgumentException( 'Invalid ID.' );
				}
				break;

			default:
				// Unreachable while the switch handles every Identity_Type case;
				// kept as a guard for future enum additions.
				throw new InvalidArgumentException( 'Invalid Identity_Type' ); // @codeCoverageIgnore
		}
	}
}
