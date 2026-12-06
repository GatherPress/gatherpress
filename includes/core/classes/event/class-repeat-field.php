<?php
/**
 * The REST field the editor reads and writes an event's repeating schedule through.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Traits\Singleton;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Class Repeat_Field.
 *
 * Adds `gatherpress_repeat` to every event post type's REST responses, so
 * the editor reads the schedule with the post and saves it with the Save
 * button. It shows one schedule at a time: the rule that applies now, a
 * change scheduled for a later date, and whether the series has ended.
 *
 * A save is planned on `rest_pre_insert_{post_type}`, before anything is
 * saved, so a schedule that can't be written fails the request and leaves
 * the post as it was. The same plan is carried out once the post and its
 * dates are saved, through the `Rules` methods, which keep a published
 * schedule's past:
 *
 * - An event that wasn't both published and started before the request
 *   gets its rules replaced, so a first publish keeps the dates entered.
 * - A started, published event changes from tomorrow or a later date. A
 *   change to an unchanged pattern continues the current rule's cycle, so
 *   extending or clearing its end keeps every other week aligned.
 * - An unchanged pattern writes nothing, and one that only brings the end
 *   date earlier ends the current rule there.
 * - A change already scheduled for a later date is kept unless the request
 *   sets `scheduled` to null.
 *
 * Two saves at once write in turn, and the later one wins.
 *
 * @since TBD
 */
final class Repeat_Field {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The REST field name.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIELD = 'gatherpress_repeat';

	/**
	 * Plans made before a request saved anything, by request.
	 *
	 * @since TBD
	 * @var array<int, array<string, mixed>>
	 */
	protected array $plans = array();

	/**
	 * Works out what a save does with the schedule.
	 *
	 * @since TBD
	 * @var Repeat_Planner
	 */
	protected Repeat_Planner $planner;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->planner = new Repeat_Planner();
		$this->setup_hooks();
	}

	/**
	 * Register the field once REST starts.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register' ) );
	}

	/**
	 * Add the field and its check to every event post type.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD,
				array(
					'get_callback'    => array( $this, 'get_value' ),
					'update_callback' => array( $this, 'update_value' ),
					'schema'          => $this->schema(),
				)
			);
			add_filter( "rest_pre_insert_{$post_type}", array( $this, 'validate' ), 10, 2 );
		}
	}

	/**
	 * The event's schedule, as the editor shows it.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param array<string, mixed> $data    The post's REST data.
	 * @param string               $field   The field name. Required by the callback's signature.
	 * @param WP_REST_Request      $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed>|null The schedule, or null for a post whose dates are hidden by a password.
	 */
	public function get_value( array $data, string $field, WP_REST_Request $request ): ?array {
		$post = get_post( (int) ( $data['id'] ?? 0 ) );

		if ( ! $post instanceof WP_Post || Event::is_hidden_by_password( $post, $request ) ) {
			return null;
		}

		return $this->describe_schedule( new Event( $post->ID ) );
	}

	/**
	 * Plan a save's schedule before anything is saved, refusing one that can't be written.
	 *
	 * Hooked to `rest_pre_insert_{post_type}`. A `Rules` method can still
	 * refuse after the post is saved, such as when the database fails a
	 * write, and then the post is saved without the schedule change.
	 *
	 * @since TBD
	 *
	 * @param stdClass        $prepared_post The post about to be saved.
	 * @param WP_REST_Request $request       The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The post unchanged, or why the schedule was refused.
	 */
	public function validate( stdClass $prepared_post, WP_REST_Request $request ): stdClass|WP_Error {
		// An autosave doesn't save the field, and its controller doesn't check this filter's errors.
		if ( ! $request->has_param( self::FIELD ) || str_contains( $request->get_route(), '/autosaves' ) ) {
			return $prepared_post;
		}

		$plan = $this->planner->plan( (int) ( $prepared_post->ID ?? 0 ), $request );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$this->plans[ spl_object_id( $request ) ] = $plan;

		return $prepared_post;
	}

	/**
	 * Carry out the save's plan once the post and its dates are saved.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param mixed           $value   The field's value. Read from the plan.
	 * @param WP_Post         $post    The saved post.
	 * @param string          $field   The field name. Required by the callback's signature.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return bool|WP_Error True once written, or why it couldn't be.
	 */
	public function update_value(
		mixed $value,
		WP_Post $post,
		string $field,
		WP_REST_Request $request
	): bool|WP_Error {
		$key  = spl_object_id( $request );
		$plan = $this->plans[ $key ] ?? $this->planner->plan( $post->ID, $request );

		unset( $this->plans[ $key ] );

		return is_wp_error( $plan ) ? $plan : $this->apply( $post->ID, $plan );
	}

	/**
	 * The field's schema.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The schema.
	 */
	protected function schema(): array {
		return array(
			'description' => __( 'The event\'s repeating schedule.', 'gatherpress' ),
			'type'        => array( 'object', 'null' ),
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'pattern'   => array(
					'description' => __( 'The rule that applies today, or null to stop repeating.', 'gatherpress' ),
					'type'        => array( 'object', 'null' ),
					'properties'  => $this->pattern_schema(),
				),
				'scheduled' => array(
					'description' => __(
						'A change starting later. Left out of a save or sent back, it is kept; only null removes it.',
						'gatherpress'
					),
					'type'        => array( 'object', 'null' ),
				),
				'from'      => array(
					'description' => __( 'The first date a change to a started event applies.', 'gatherpress' ),
					'type'        => array( 'string', 'null' ),
				),
				'ended'     => array(
					'description' => __( 'Whether every rule has ended.', 'gatherpress' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'showable'  => array(
					'description' => __( 'Whether one pattern can show the schedule.', 'gatherpress' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
			),
		);
	}

	/**
	 * The schema of a pattern's keys, so WordPress refuses a bad value.
	 *
	 * A read's other keys and nulls stay valid, so sending back what was read works.
	 * Names aren't listed, since a lowercase one is accepted and the rule checks them.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> The keys' schemas.
	 */
	protected function pattern_schema(): array {
		return array(
			'frequency'       => array( 'type' => array( 'string', 'null' ) ),
			'interval'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => Rule::MAX_INTERVAL,
			),
			'weekdays'        => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'uniqueItems' => true,
			),
			'month_day'       => array(
				'type'    => array( 'integer', 'null' ),
				'minimum' => 1,
				'maximum' => 31,
			),
			'ordinal_weekday' => array(
				'type'     => array( 'array', 'null' ),
				'items'    => array( 'type' => array( 'integer', 'string' ) ),
				'minItems' => 2,
				'maxItems' => 2,
			),
			// No maxItems: `Rule` refuses too many times against the filtered limit, which a site may raise.
			'times'           => array(
				'type'  => 'array',
				'items' => array(
					'type'    => 'string',
					'pattern' => '^([01]\\d|2[0-3]):[0-5]\\d$',
				),
			),
			'duration'        => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => Rule::MAX_DURATION,
			),
			'ends_on'         => array(
				'type'    => array( 'string', 'null' ),
				'pattern' => '^\\d{4}-\\d{2}-\\d{2}$',
			),
		);
	}

	/**
	 * Describe an event's rules as one current schedule.
	 *
	 * Tomorrow is the first date an edit can change, so a rule with no dates
	 * from tomorrow on is history. Of the rest, in start order, the first is
	 * the pattern and a second is a scheduled change. When every rule is
	 * history, the last is the pattern and the series is marked ended.
	 * Anything the editor can't show as one pattern is marked not showable.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return array{pattern: array<string, mixed>|null, scheduled: array<string, mixed>|null, ended: bool,
	 *     showable: bool} The schedule.
	 */
	protected function describe_schedule( Event $event ): array {
		$groups    = $this->planner->grouped( $event );
		$current   = $groups['live'][0] ?? null;
		$scheduled = $groups['live'][1] ?? null;
		$last      = $groups['ended'] ? end( $groups['ended'] ) : null;
		// A scheduled change follows the current rule; two rules running at once can't show as one pattern.
		$follows  = null === $scheduled || ( null !== $current?->ends_on && $current->ends_on < $scheduled->starts_on );
		$showable = count( $groups['live'] ) <= 2 && $follows;

		foreach ( $groups['live'] as $rule ) {
			$showable = $showable && $this->is_showable( $rule, $event );
		}

		return array(
			'pattern'   => $this->describe( $current ?? $last ),
			'scheduled' => $this->describe( $scheduled ),
			'ended'     => null === $current && null !== $last,
			'showable'  => $showable,
		);
	}

	/**
	 * Whether the editor can show a rule: one time of day, in the event's timezone.
	 *
	 * @since TBD
	 *
	 * @param Rule  $rule  The rule.
	 * @param Event $event The event.
	 *
	 * @return bool True if the editor can show it.
	 */
	protected function is_showable( Rule $rule, Event $event ): bool {
		return count( $rule->times ) <= 1
			&& $rule->timezone->getName() === $this->planner->event_timezone( $event )->getName();
	}

	/**
	 * A rule's fields, as the editor reads them.
	 *
	 * @since TBD
	 *
	 * @param Rule|null $rule The rule.
	 *
	 * @return array<string, mixed>|null The fields, or null without a rule.
	 */
	protected function describe( ?Rule $rule ): ?array {
		if ( null === $rule ) {
			return null;
		}

		return array(
			'starts_on'       => $rule->starts_on->format( Rule::DATE_FORMAT ),
			'ends_on'         => $rule->ends_on?->format( Rule::DATE_FORMAT ),
			'frequency'       => $rule->frequency,
			'interval'        => $rule->interval,
			'weekdays'        => $rule->weekdays,
			'month_day'       => $rule->month_day,
			'ordinal_weekday' => $rule->ordinal_weekday,
			'times'           => $rule->times,
			'duration'        => $rule->duration,
			'is_all_day'      => $rule->is_all_day,
			'timezone'        => $rule->timezone->getName(),
		);
	}

	/**
	 * Carry out a plan.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID.
	 * @param array<string, mixed> $plan    The plan.
	 *
	 * @return bool|WP_Error True once written, or why it couldn't be.
	 */
	protected function apply( int $post_id, array $plan ): bool|WP_Error {
		$rules = ( new Event( $post_id ) )->rules();

		// A save that changes no rules writes nothing another save could undo.
		if ( 'none' === $plan['action'] ) {
			return $rules->keep_saved_dates();
		}

		// Under the rules lock, so no other save changes the rules between the check and the write.
		return $rules->locked( fn(): bool|WP_Error => $this->write_plan( $rules, $plan ) );
	}

	/**
	 * Write a plan's rules, unless another save has changed the rules it was built on.
	 *
	 * @since TBD
	 *
	 * @param Rules                $rules The event's rules.
	 * @param array<string, mixed> $plan  The plan.
	 *
	 * @return bool|WP_Error True once written, or why it couldn't be.
	 */
	protected function write_plan( Rules $rules, array $plan ): bool|WP_Error {
		$seed = $plan['seed'] ?? null;

		// A plan built on rules another save has changed since would undo that save, so the client reloads.
		if ( isset( $plan['rules'] ) && $plan['rules'] !== $this->planner->rows_of( $rules->all() ) ) {
			return new WP_Error(
				'gatherpress_repeat_changed',
				__( 'Another save changed this schedule. Reload the event and try again.', 'gatherpress' ),
				array( 'status' => 409 )
			);
		}

		return match ( $plan['action'] ) {
			'stop'   => $rules->stop( $plan['from'], $seed ),
			'change' => $rules->change_from( $plan['from'], $plan['rows'], $seed ),
			default  => $rules->replace( $plan['rows'], (bool) ( $plan['before_publish'] ?? false ) ),
		};
	}
}
