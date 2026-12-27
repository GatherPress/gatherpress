<?php
/**
 * What happens to the RSVPs of an occurrence a schedule change removes.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Enum Schedule_Change_Choice.
 *
 * The organizer picks one for the whole change, and can pick another for a
 * single occurrence.
 *
 * @since TBD
 */
enum Schedule_Change_Choice: string {

	/**
	 * The choices, as a save sends them.
	 *
	 * @since TBD
	 */
	case KEEP       = 'keep';
	case NEXT       = 'next';
	case SAME_MONTH = 'same_month';
	case CANCEL     = 'cancel';

	/**
	 * The schema of the choices a save sends.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The schema.
	 */
	public static function schema(): array {
		$choice = array(
			'type' => 'string',
			'enum' => array_column( self::cases(), 'value' ),
		);

		return array(
			'description' => __(
				'What happens to the RSVPs of occurrences the change removes. Left out, they stay as they are.',
				'gatherpress'
			),
			'type'        => array( 'object', 'null' ),
			'properties'  => array(
				'default'     => $choice,
				'occurrences' => array(
					'description'          => __( 'Choices for single occurrences, by recurrence ID.', 'gatherpress' ),
					'type'                 => 'object',
					'additionalProperties' => $choice,
				),
			),
		);
	}

	/**
	 * The choice for one occurrence.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $choices       The choices, as `schema()` describes them.
	 * @param string               $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return self The occurrence's own choice, or else the default, or else to keep its RSVPs.
	 */
	public static function for_occurrence( array $choices, string $recurrence_id ): self {
		// Recurrence IDs match in any case, as in URLs.
		$owns   = array_change_key_case( (array) ( $choices['occurrences'] ?? array() ) );
		$own    = $owns[ strtolower( $recurrence_id ) ] ?? null;
		$choice = $own ?? $choices['default'] ?? null;

		return self::tryFrom( is_string( $choice ) ? $choice : '' ) ?? self::KEEP;
	}
}
