<?php
/**
 * The REST field the editor moves an occurrence of a repeating event through.
 *
 * @package GatherPress\Core\Event
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use WP_Error;
use WP_Post;

/**
 * Class Move_Field.
 *
 * @since TBD
 */
final class Move_Field {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * REST field on an override holding the dates its occurrence moved to.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const FIELD = 'gatherpress_dates';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the field with the REST API.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Register the field on overrides.
	 *
	 * Hooked to `rest_api_init`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register(): void {
		$datetime = array(
			'type'     => 'string',
			'pattern'  => '^(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2})?$',
			'required' => true,
		);

		register_rest_field(
			Overrides::POST_TYPE,
			self::FIELD,
			array(
				'get_callback'    => array( $this, 'get' ),
				'update_callback' => array( $this, 'update' ),
				'schema'          => array(
					'description' => __(
						'The local start and end the occurrence moved to, or empty for those of the event\'s schedule.',
						'gatherpress'
					),
					'type'        => 'object',
					'properties'  => array(
						'start' => $datetime,
						'end'   => $datetime,
					),
					'context'     => array( 'edit' ),
				),
			)
		);
	}

	/**
	 * The dates an override sets for its occurrence, for the editor.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The override's REST data.
	 *
	 * @return array<string, string> The local `start` and `end`, both empty when the occurrence has the schedule's.
	 */
	public function get( array $data ): array {
		return Move::own( get_post( (int) $data['id'] ) ) ?? array(
			'start' => '',
			'end'   => '',
		);
	}

	/**
	 * Save the dates the editor sends for an occurrence.
	 *
	 * The REST API has already checked that the user can edit the override. It
	 * can turn a null into an empty array, so missing dates stand for the schedule's,
	 * as empty ones do.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $value    The local `start` and `end`, both empty for the schedule's.
	 * @param WP_Post               $override The override.
	 * @phpstan-param array{start?: string, end?: string} $value
	 *
	 * @return bool|WP_Error True, or why the dates weren't saved.
	 */
	public function update( array $value, WP_Post $override ): bool|WP_Error {
		$dates = array(
			'start' => $value['start'] ?? '',
			'end'   => $value['end'] ?? '',
		);

		return Move::set( $override, array_filter( $dates ) ? $dates : null )
			? true
			: new WP_Error(
				'gatherpress_dates_not_saved',
				__(
					'The date of this occurrence could not be saved. It has to end after it starts.',
					'gatherpress'
				) . ' ' . __(
					'An occurrence can last up to a year, and must still be on the schedule.',
					'gatherpress'
				),
				array( 'status' => 400 )
			);
	}
}
