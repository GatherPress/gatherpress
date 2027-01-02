<?php
/**
 * Handles misc. data validation
 *
 * This file contains the Validation class, which is responsible for validating
 * object data.
 *
 * @package GatherPress\Core
 * @since 0.31.0
 */

namespace GatherPress\Core;

use DateTime;
use GatherPress\Core\Blocks\Rsvp_Template;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Validate.
 *
 * The Validate class is responsible for ensuring event/venue/object data is
 * secure and of the correct format.
 *
 * @since 0.31.0
 */
final class Validate {

	/**
	 * Validate RSVP status.
	 *
	 * Validates whether a given parameter is a valid RSVP status.
	 *
	 * @since 0.31.0
	 *
	 * @param string $param An RSVP status to validate.
	 *
	 * @return bool True if the parameter is a valid RSVP status, false otherwise.
	 */
	public static function rsvp_status( $param ): bool {
		return in_array(
			$param,
			array(
				'attending',
				'waiting_list',
				'not_attending',
				'no_status',
			),
			true
		);
	}

	/**
	 * Validate Event Post ID.
	 *
	 * Validates whether a given parameter is a valid Event Post ID.
	 *
	 * @since 0.31.0
	 *
	 * @param int|string $param A Post ID to validate.
	 *
	 * @return bool True if the parameter is a valid Event Post ID, false otherwise.
	 */
	public static function event_post_id( $param ): bool {
		// positive_number() short-circuits first, so the cast only ever runs on a numeric ID.
		return (
			self::positive_number( $param ) &&
			post_type_supports( (string) get_post_type( (int) $param ), Event::SUPPORT )
		);
	}

	/**
	 * Validate a positive numeric value.
	 *
	 * Validates whether the given parameter is a valid numeric value greater than zero.
	 *
	 * @since 0.33.0
	 *
	 * @param int|string $param The value to validate.
	 *
	 * @return bool True if the parameter is a valid positive numeric value, false otherwise.
	 */
	public static function positive_number( $param ): bool {
		return (
			0 < intval( $param ) &&
			is_numeric( $param )
		);
	}

	/**
	 * Validate a non-negative numeric value.
	 *
	 * Validates whether the given parameter is a valid numeric value greater than or equal to zero.
	 *
	 * @since 0.33.0
	 *
	 * @param int|string $param The value to validate.
	 *
	 * @return bool True if the parameter is a valid non-negative numeric value, false otherwise.
	 */
	public static function non_negative_number( $param ): bool {
		return (
			0 <= intval( $param ) &&
			is_numeric( $param )
		);
	}

	/**
	 * Validate a geographic coordinate.
	 *
	 * Accepts any numeric value within ±180 — the union of valid latitude
	 * (-90..90) and longitude (-180..180) ranges. A single validator covers
	 * both axes since the rejection cases that matter (non-numeric strings,
	 * obvious garbage like -9999, NaN-like input) are caught the same way.
	 *
	 * Empty string, null, and other non-numeric input return false; callers
	 * that want to preserve an "unset" sentinel should sanitize separately.
	 *
	 * @since 0.34.0
	 *
	 * @param mixed $param The value to validate.
	 *
	 * @return bool True if the parameter is a numeric value within ±180, false otherwise.
	 */
	public static function coordinate( $param ): bool {
		if ( ! is_numeric( $param ) ) {
			return false;
		}

		$value = (float) $param;

		return -180.0 <= $value && 180.0 >= $value;
	}

	/**
	 * Validates that the value is a boolean or a value that can be safely cast to a boolean.
	 *
	 * This method ensures the value is one of the following:
	 * - Boolean: true or false
	 * - Integer: 1 or 0
	 * - String: '1' or '0'
	 *
	 * @since 0.33.0
	 *
	 * @param mixed $value The value to validate.
	 *
	 * @return bool True if the value is valid, false otherwise.
	 */
	public static function boolean( $value ): bool {
		return is_bool( $value ) || in_array( $value, array( '1', '0', 1, 0 ), true );
	}

	/**
	 * Validate recipients for sending emails.
	 *
	 * Validates an array of email recipient options to ensure they are correctly structured.
	 *
	 * @since 0.31.0
	 *
	 * @param mixed $param An array of email recipients.
	 *
	 * @return bool True if the parameter is a valid array of email recipients, false otherwise.
	 */
	public static function send( $param ): bool {
		$expected_params = array( 'all', 'attending', 'waiting_list', 'not_attending' );

		if ( is_array( $param ) ) {
			foreach ( $expected_params as $expected_param ) {
				if (
					! array_key_exists( $expected_param, $param ) ||
					! is_bool( $param[ $expected_param ] )
				) {
					return false;
				}
			}

			return true;
		}

		return false;
	}

	/**
	 * Validate an event list type.
	 *
	 * Validates whether the given event list type parameter is valid (either 'upcoming' or 'past').
	 *
	 * @since 0.31.0
	 *
	 * @param string $param The event list type to validate.
	 *
	 * @return bool True if the parameter is a valid event list type, false otherwise.
	 */
	public static function event_list_type( string $param ): bool {
		return in_array( $param, array( 'upcoming', 'past' ), true );
	}

	/**
	 * Validate a datetime string.
	 *
	 * Validates whether the given datetime string parameter is in the valid 'Y-m-d H:i:s' format.
	 *
	 * @since 0.31.0
	 * @since TBD    Overflowing values, such as month 13 or February 31, are rejected.
	 *
	 * @param string $param The datetime string to validate.
	 *
	 * @return bool True if the parameter is a valid datetime string, false otherwise.
	 */
	public static function datetime( string $param ): bool {
		$datetime = DateTime::createFromFormat( 'Y-m-d H:i:s', $param );
		$errors   = DateTime::getLastErrors();

		// createFromFormat() rolls overflowing values over to the next unit and
		// only records a warning, so a non-false result is not enough on its own.
		return false !== $datetime
			&& ( false === $errors
				|| ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) );
	}

	/**
	 * Validate a date string.
	 *
	 * Validates whether the given value is a day of the calendar in the 'Y-m-d' format.
	 *
	 * @since TBD
	 *
	 * @param mixed $param The value to validate.
	 *
	 * @return bool True if the parameter is a valid date string, false otherwise.
	 */
	public static function date( mixed $param ): bool {
		return is_string( $param )
			&& 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $param, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Validate a timezone identifier.
	 *
	 * Validates whether the given timezone identifier parameter is valid.
	 *
	 * @since 0.31.0
	 *
	 * @param string $param The timezone identifier to validate.
	 *
	 * @return bool True if the parameter is a valid timezone identifier, false otherwise.
	 */
	public static function timezone( string $param ): bool {
		return in_array(
			Utility::maybe_convert_utc_offset( $param ),
			Utility::list_timezone_and_utc_offsets(),
			true
		);
	}

	/**
	 * Validates block data received as a JSON string.
	 *
	 * This method checks if the provided JSON string represents
	 * a valid block structure by ensuring the required properties
	 * (`blockName`, `attrs`, `innerBlocks`) exist and are of the correct types.
	 *
	 * @since 0.33.0
	 * @since TBD    Accepts any type and returns false for one that isn't a string.
	 *
	 * @param mixed $param The JSON string representing block data. Any other
	 *                     type, such as an array sent as `block_data[a]=1`,
	 *                     is invalid.
	 *
	 * @return bool True if the block data is valid, false otherwise.
	 */
	public static function block_data( mixed $param ): bool {
		if ( ! is_string( $param ) ) {
			return false;
		}

		$decoded = json_decode( $param, true );

		// Combined guard: bail when JSON decoded to null, when any of the
		// required top-level keys is missing, or when their types don't match
		// the parsed-block contract (`blockName` string + `attrs` /
		// `innerBlocks` arrays).
		return null !== $decoded
			&& isset( $decoded['blockName'], $decoded['attrs'], $decoded['innerBlocks'] )
			&& Rsvp_Template::BLOCK_NAME === $decoded['blockName']
			&& is_array( $decoded['attrs'] )
			&& is_array( $decoded['innerBlocks'] );
	}

	/**
	 * Validate the shape of a template signature.
	 *
	 * Whether it matches the template is decided by the endpoint; this only
	 * rules out values that could never be one.
	 *
	 * @since 0.35.3
	 *
	 * @param mixed $param The value to validate.
	 *
	 * @return bool True for a 64-character hex string.
	 */
	public static function block_signature( $param ): bool {
		return is_string( $param ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $param );
	}
}
