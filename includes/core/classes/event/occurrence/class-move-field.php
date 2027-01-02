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
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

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
		// After Editor::keep_changes() at 10, which gives the status that is stored.
		add_filter( sprintf( 'rest_pre_insert_%s', Overrides::POST_TYPE ), array( $this, 'refuse_dates' ), 11, 2 );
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
		$override = get_post( (int) $data['id'] );
		$dates    = $override ? ( new Move( $override ) )->own() : null;

		return $dates ?? array(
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
		$dates = self::sent( $value );

		if ( ( new Move( $override ) )->set( $dates ) ) {
			return true;
		}

		// `refuse_dates()` found nothing wrong, so another save got in between, or still holds the event's lock.
		return self::problem( $override, $dates ) ?? new WP_Error(
			'gatherpress_dates_not_saved',
			__( 'The date of this occurrence could not be saved. Please try again.', 'gatherpress' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Refuse a save with dates the occurrence can't have, before any of it is stored.
	 *
	 * Hooked to `rest_pre_insert_gatherpress_override`. The REST API saves the
	 * title and content first, and `update()` runs only after that. A draft is checked
	 * again once it is published, since another occurrence can have moved there meanwhile.
	 * An autosave never stores dates, and core takes an error from here for an empty one.
	 *
	 * @since TBD
	 *
	 * @param stdClass|WP_Error $prepared_post The override as the request would save it, or an earlier filter's error.
	 * @param WP_REST_Request   $request       The request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The override to save, or why it can't be saved.
	 */
	public function refuse_dates(
		stdClass|WP_Error $prepared_post,
		WP_REST_Request $request
	): stdClass|WP_Error {
		$override = is_wp_error( $prepared_post ) || str_ends_with( $request->get_route(), '/autosaves' )
			? null
			: get_post( (int) ( $prepared_post->ID ?? 0 ) );
		$value    = $request->get_param( self::FIELD );
		$error    = null;

		if ( $override && is_array( $value ) ) {
			$error = self::problem( $override, self::sent( $value ) );
		} elseif ( $override && Overrides::STATUS === ( $prepared_post->post_status ?? '' ) ) {
			$move  = new Move( $override );
			$error = self::taken( $move->taken_by( $move->own() ) );
		}

		return $error ?? $prepared_post;
	}

	/**
	 * The dates a request sent.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $value The field's value.
	 * @phpstan-param array{start?: string, end?: string} $value
	 *
	 * @return array<string, string>|null The local `start` and `end`, or null for the schedule's.
	 * @phpstan-return array{start: string, end: string}|null
	 */
	private static function sent( array $value ): ?array {
		$dates = array(
			'start' => $value['start'] ?? '',
			'end'   => $value['end'] ?? '',
		);

		return array_filter( $dates ) ? $dates : null;
	}

	/**
	 * Why an override's occurrence can't have some dates.
	 *
	 * @since TBD
	 *
	 * @param WP_Post                    $override The override.
	 * @param array<string, string>|null $dates    The local `start` and `end`, or null for the schedule's.
	 * @phpstan-param array{start: string, end: string}|null $dates
	 *
	 * @return WP_Error|null The error, or null when it can.
	 */
	private static function problem( WP_Post $override, ?array $dates ): ?WP_Error {
		$move = new Move( $override );

		return $move->to( $dates )
			? self::taken( $move->taken_by( $dates ) )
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

	/**
	 * The error for a start another occurrence has.
	 *
	 * @since TBD
	 *
	 * @param Occurrence|null $other The other occurrence, if any.
	 *
	 * @return WP_Error|null The error, or null without another occurrence.
	 */
	private static function taken( ?Occurrence $other ): ?WP_Error {
		return $other ? new WP_Error(
			'gatherpress_dates_taken',
			sprintf(
				/* translators: %s: The date and time of an occurrence of the event. */
				__( 'This event already has an occurrence on %s. Choose another date or time.', 'gatherpress' ),
				Editor::label( $other )
			),
			array( 'status' => 400 )
		) : null;
	}
}
