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

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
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
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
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

		$plan = $this->plan( (int) ( $prepared_post->ID ?? 0 ), $request );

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
		$plan = $this->plans[ $key ] ?? $this->plan( $post->ID, $request );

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
		$groups    = $this->grouped( $event );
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
	 * An event's rules as live ones, in start order, and history, from tomorrow in the event's timezone.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return array{live: Rule[], ended: Rule[]} The rules.
	 */
	protected function grouped( Event $event ): array {
		$tomorrow = $this->today( $this->event_timezone( $event ) )->modify( '+1 day' );
		$live     = array();
		$ended    = array();

		foreach ( $event->rules()->all() as $rule ) {
			if ( null === $rule->next_date( $tomorrow ) ) {
				$ended[] = $rule;
			} else {
				$live[] = $rule;
			}
		}

		$by_start = static fn( Rule $a, Rule $b ): int => $a->starts_on <=> $b->starts_on;

		// Saved order isn't start order, so the last ended rule is the latest to start.
		usort( $live, $by_start );
		usort( $ended, $by_start );

		return array(
			'live'  => $live,
			'ended' => $ended,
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
		return count( $rule->times ) <= 1 && $rule->timezone->getName() === $this->event_timezone( $event )->getName();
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
	 * Work out what a save does with the schedule, without writing anything.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event's post ID, or 0 for a post not created yet.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed>|WP_Error The plan, with its `action`, or why the schedule can't be written.
	 */
	protected function plan( int $post_id, WP_REST_Request $request ): array|WP_Error {
		$value   = $request->get_param( self::FIELD );
		$pattern = is_array( $value ) ? ( $value['pattern'] ?? null ) : null;
		$dates   = $this->request_dates( $post_id, $request );

		// Only `{ "pattern": null }` stops repeating; a value without the key is malformed.
		$malformed = ! is_array( $value ) || ! array_key_exists( 'pattern', $value );

		if ( $malformed || ( null !== $pattern && ! is_array( $pattern ) ) ) {
			return $this->error( __( 'The repeating schedule is not in the expected form.', 'gatherpress' ) );
		}

		if ( null === $dates ) {
			return $this->error(
				__( 'The event needs a valid date and timezone before it can repeat.', 'gatherpress' )
			);
		}

		if ( is_array( $pattern ) ) {
			$pattern          = array_merge( $pattern, array( 'week_start' => $this->week_start( $post_id ) ) );
			$value['pattern'] = $pattern;
		}

		// The state before the request decides, so an event's first publish, which nobody has seen yet,
		// replaces its rules with the dates entered.
		$started = $post_id && ( new Event( $post_id ) )->rules()->is_under_way();
		$plan    = $started
			? $this->plan_change( new Event( $post_id ), $value, $dates )
			: $this->plan_replace( $post_id, $value, $dates );

		// The rules the plan was built on, so a save that changed them in between isn't undone.
		return is_wp_error( $plan )
			? $plan
			: $plan + array( 'rules' => $this->rows_of( ( new Event( $post_id ) )->rules()->all() ) );
	}

	/**
	 * Plan replacing the rules of an event that hasn't started.
	 *
	 * The rule takes its time and length from the event's dates in the
	 * request, ignoring any in the pattern, so it always matches them. A
	 * scheduled change is kept unless the request sets `scheduled` to null.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID, or 0.
	 * @param array<string, mixed> $value   The field's value, with its pattern, or a null one to stop repeating.
	 * @param array<string, mixed> $dates   The event's dates in the request.
	 *
	 * @return array<string, mixed>|WP_Error The plan, or why the pattern is invalid.
	 */
	protected function plan_replace( int $post_id, array $value, array $dates ): array|WP_Error {
		$pattern = $value['pattern'];
		$rows    = array();

		if ( null !== $pattern ) {
			// The event's own dates give the time and length; those in the pattern are only for a change.
			$pattern = array_diff_key( $pattern, array_flip( array( 'times', 'duration' ) ) );
			$row     = $this->valid_row( $this->row( $pattern, $dates, $dates['start']->format( Rule::DATE_FORMAT ) ) );

			if ( is_wp_error( $row ) ) {
				return $row;
			}

			$rows = $this->with_pending( $post_id, $row, $value );
		}

		$unchanged = $post_id && $this->rows_of( ( new Event( $post_id ) )->rules()->all() ) === $rows;

		// An event this save publishes was decided before the save. One already published is checked again
		// when its rules are written, in case it starts in between.
		return array(
			'action'         => $unchanged ? 'none' : 'replace',
			'rows'           => $rows,
			'before_publish' => ! in_array( get_post_status( $post_id ), Rules::PUBLISHED_STATUSES, true ),
		);
	}

	/**
	 * The rows replacing an unstarted event's rules: the new rule, then its scheduled change if it keeps one.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID, or 0.
	 * @param array<string, mixed> $row     The new rule's row.
	 * @param array<string, mixed> $value   The field's value.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function with_pending( int $post_id, array $row, array $value ): array {
		$live     = $post_id ? $this->grouped( new Event( $post_id ) )['live'] : array();
		$dropping = array_key_exists( 'scheduled', $value ) && null === $value['scheduled'];
		$from     = new DateTimeImmutable( (string) $row['starts_on'], new DateTimeZone( 'UTC' ) );

		// A scheduled change from on or before the new first date has no place after it.
		$scheduled = $dropping || ! isset( $live[1] ) || $live[1]->starts_on <= $from ? null : $live[1];

		return $this->with_scheduled( $row, $live[0] ?? null, $scheduled, $from );
	}

	/**
	 * Plan changing the schedule of a published event that has started.
	 *
	 * @since TBD
	 *
	 * @param Event                $event The event.
	 * @param array<string, mixed> $value The field's value.
	 * @param array<string, mixed> $dates The event's dates in the request.
	 *
	 * @return array<string, mixed>|WP_Error The plan, or why the change can't be made.
	 */
	protected function plan_change( Event $event, array $value, array $dates ): array|WP_Error {
		$from  = $this->change_date( $value['from'] ?? null, $dates['timezone'] );
		$saved = $event->get_saved_datetime()['datetime_start'];

		if ( is_wp_error( $from ) ) {
			return $from;
		}

		// A yearly change keeps the series' anniversary, its saved first date, whatever start the request sends.
		$zone            = $this->event_timezone( $event );
		$dates['anchor'] = '' === $saved ? $dates['start'] : new DateTimeImmutable( $saved, $zone );

		$plan = null === $value['pattern']
			? array(
				'action' => 'stop',
				'from'   => $from->format( Rule::DATE_FORMAT ),
			)
			: $this->plan_pattern_change( $event, $value, $dates, $from );

		return is_wp_error( $plan ) ? $plan : $this->writable( $event, $plan );
	}

	/**
	 * Plan changing a started event to a pattern from a date.
	 *
	 * @since TBD
	 *
	 * @param Event                $event The event.
	 * @param array<string, mixed> $value The field's value, with its pattern.
	 * @param array<string, mixed> $dates The event's dates in the request.
	 * @param DateTimeImmutable    $from  The change date.
	 *
	 * @return array<string, mixed>|WP_Error The plan, or why the change can't be made.
	 */
	protected function plan_pattern_change(
		Event $event,
		array $value,
		array $dates,
		DateTimeImmutable $from
	): array|WP_Error {
		$groups    = $this->grouped( $event );
		$current   = $groups['live'][0] ?? null;
		$pending   = $groups['live'][1] ?? null;
		$dropping  = null !== $pending && array_key_exists( 'scheduled', $value ) && null === $value['scheduled'];
		$scheduled = $dropping ? null : $pending;
		$shortened = $this->shortened( $current, $value['pattern'], $dates, $from );

		// Ending earlier also stops a scheduled change, unless the request keeps it.
		if ( is_array( $shortened ) && null !== $scheduled ) {
			$shortened = array(
				'action' => 'change',
				'from'   => $shortened['from'],
				'rows'   => array( $this->without_change_id( $scheduled->to_meta() ) ),
			);
		}

		if ( null !== $shortened ) {
			return $shortened;
		}

		$row = $this->change_row( $value['pattern'], $dates, $from, $current );

		return is_wp_error( $row ) ? $row : $this->change_or_less( $row, $from, $current, $scheduled, $dropping );
	}

	/**
	 * The plan for only bringing the current rule's end earlier, if that's all the pattern does.
	 *
	 * Checked before building a new rule, since the next date may come after
	 * the new end, and a rule can't end before it starts.
	 *
	 * @since TBD
	 *
	 * @param Rule|null            $current The rule that applies today, if any.
	 * @param array<string, mixed> $pattern The pattern.
	 * @param array<string, mixed> $dates   The event's dates in the request.
	 * @param DateTimeImmutable    $from    The change date.
	 *
	 * @return array<string, mixed>|WP_Error|null The stop plan, an error for an end that has passed, or null.
	 */
	protected function shortened(
		?Rule $current,
		array $pattern,
		array $dates,
		DateTimeImmutable $from
	): array|WP_Error|null {
		$draft = $this->row( $pattern, $dates, $from->format( Rule::DATE_FORMAT ) );
		$ends  = $current?->ends_on?->format( Rule::DATE_FORMAT );

		// Compared in canonical form, so `mo` matches `MO`, and without the end, before which the rule may
		// have no date.
		$canon = $this->valid_row( array_merge( $draft, array( 'ends_on' => null ) ) );
		$same  = $current && ! is_wp_error( $canon )
			&& $this->same_pattern( $this->without_change_id( $current->to_meta() ), $canon );

		if ( ! $same || null === $draft['ends_on'] || ( null !== $ends && $draft['ends_on'] >= $ends ) ) {
			return null;
		}

		$stop = $this->day_after( (string) $draft['ends_on'] );

		if ( null === $stop ) {
			return $this->error( __( 'The end date is not a valid date.', 'gatherpress' ) );
		}

		// The rule can end today at the earliest, so it stops from tomorrow.
		return $stop >= $from->format( Rule::DATE_FORMAT )
			? array(
				'action' => 'stop',
				'from'   => $stop,
			)
			: $this->error( __( 'The end date has passed. Choose an end date from today on.', 'gatherpress' ) );
	}

	/**
	 * Refuse a change that `Rules` would refuse after the post is saved.
	 *
	 * The change date must be after today in every rule's timezone, not only
	 * the event's, and an event without rules must have a saved date that can
	 * become its first rule.
	 *
	 * @since TBD
	 *
	 * @param Event                $event The event.
	 * @param array<string, mixed> $plan  The plan.
	 *
	 * @return array<string, mixed>|WP_Error The plan, or why it can't be written.
	 */
	protected function writable( Event $event, array $plan ): array|WP_Error {
		$rules = $event->rules();
		$utc   = new DateTimeZone( 'UTC' );
		$from  = isset( $plan['from'] ) ? new DateTimeImmutable( (string) $plan['from'], $utc ) : null;

		if ( null !== $from && ! $rules->is_after_today( $from, (array) ( $plan['rows'] ?? array() ) ) ) {
			return $this->error(
				__( 'A started event can only change its schedule from tomorrow on, in every timezone.', 'gatherpress' )
			);
		}

		if ( 'none' === $plan['action'] ) {
			return $plan;
		}

		// The saved date as it is before the save, kept as a rule at write time, and the rows the write would
		// leave, checked now so a refusal comes before the post is saved.
		$seed    = $rules->seed_rows();
		$refusal = is_wp_error( $seed )
			? $seed
			: $rules->refusal_for( (array) ( $plan['rows'] ?? array() ), $plan['from'] ?? null, $seed );

		return null === $refusal ? $plan + array( 'seed' => $seed ) : $this->error( $refusal->get_error_message() );
	}

	/**
	 * The plan for a change: nothing, ending the current rule earlier, or a change from a date.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row       The new rule's row.
	 * @param DateTimeImmutable    $from      The change date.
	 * @param Rule|null            $current   The rule that applies today, if any.
	 * @param Rule|null            $scheduled A scheduled change to keep, if any.
	 * @param bool                 $dropping  Whether the request removes a scheduled change.
	 *
	 * @return array<string, mixed> The plan.
	 */
	protected function change_or_less(
		array $row,
		DateTimeImmutable $from,
		?Rule $current,
		?Rule $scheduled,
		bool $dropping = false
	): array {
		$rows = $this->with_scheduled( $row, $current, $scheduled, $from );
		$same = $current && $this->same_pattern( $this->without_change_id( $current->to_meta() ), $row );
		$ends = $current?->ends_on?->format( Rule::DATE_FORMAT );

		// The new rule's end is compared once a kept scheduled change has ended it, so saving the
		// same pattern back writes nothing. Removing a scheduled change is a change even then.
		if ( $same && ! $dropping && $rows[0]['starts_on'] === $row['starts_on'] && $ends === $rows[0]['ends_on'] ) {
			return array( 'action' => 'none' );
		}

		return array(
			'action' => 'change',
			'from'   => $from->format( Rule::DATE_FORMAT ),
			'rows'   => $rows,
		);
	}

	/**
	 * The rows of a change, keeping a scheduled change after the new rule.
	 *
	 * The new rule ends where the current one does, which is the day before
	 * the scheduled change's date, or is left out when it would start later.
	 * A change from after the current rule ends uses the day before the
	 * scheduled one starts.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row       The new rule's row.
	 * @param Rule|null            $current   The current rule, if any.
	 * @param Rule|null            $scheduled The scheduled change to keep, if any.
	 * @param DateTimeImmutable    $from      The change date.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function with_scheduled( array $row, ?Rule $current, ?Rule $scheduled, DateTimeImmutable $from ): array {
		// A scheduled change that starts before the change date is ended there with the current rule.
		if ( null === $scheduled || $scheduled->starts_on < $from ) {
			return array( $row );
		}

		// The scheduled change's date can come before its first date, and the dates between stay removed.
		$ends   = $current?->ends_on?->format( Rule::DATE_FORMAT );
		$before = null !== $ends && $ends >= $from->format( Rule::DATE_FORMAT )
			? $ends
			: $scheduled->starts_on->modify( '-1 day' )->format( Rule::DATE_FORMAT );
		$kept   = $this->without_change_id( $scheduled->to_meta() );

		if ( $row['starts_on'] > $before ) {
			return array( $kept );
		}

		$row['ends_on'] = null === $row['ends_on'] ? $before : min( $row['ends_on'], $before );

		return array( $row, $kept );
	}

	/**
	 * The new rule of a change, starting on its first date on or after the change date.
	 *
	 * An unchanged pattern continues the current rule's cycle. A new weekly
	 * or monthly pattern must name its days, since the change date is no
	 * guide to them, and a yearly one keeps the series' anniversary.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern The pattern.
	 * @param array<string, mixed> $dates   The event's dates in the request.
	 * @param DateTimeImmutable    $from    The change date.
	 * @param Rule|null            $current The rule that applies today, if any.
	 *
	 * @return array<string, mixed>|WP_Error The row, or why the change can't be made.
	 */
	protected function change_row(
		array $pattern,
		array $dates,
		DateTimeImmutable $from,
		?Rule $current
	): array|WP_Error {
		$candidate = $this->valid_row( $this->row( $pattern, $dates, $from->format( Rule::DATE_FORMAT ) ) );

		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}

		if ( ! Repeat_Pattern::names_its_days( $pattern ) ) {
			return $this->error( __( 'Choose which days the new schedule repeats on.', 'gatherpress' ) );
		}

		$same  = $current && $this->same_pattern( $this->without_change_id( $current->to_meta() ), $candidate );
		$first = $same
			? Rule::from_meta( array_merge( $current->to_meta(), array( 'ends_on' => null ) ) )?->next_date( $from )
			: $this->first_date( $pattern, $dates, $from );

		return null === $first
			? $this->error( __( 'The repeating schedule has no dates on or after the change date.', 'gatherpress' ) )
			: $this->valid_row( $this->row( $pattern, $dates, $first->format( Rule::DATE_FORMAT ) ) );
	}

	/**
	 * The pattern's first date on or after the change date.
	 *
	 * The new rule starts there, so its interval counts from that date: every
	 * other Thursday from a Saturday starts on the next Thursday, as an
	 * organizer means it, rather than skipping a week as counting from the
	 * change date's week would. A yearly pattern counts from the series'
	 * first date, so it keeps its anniversary.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern The pattern.
	 * @param array<string, mixed> $dates   The event's dates in the request.
	 * @param DateTimeImmutable    $from    The change date.
	 *
	 * @return DateTimeImmutable|null The date, or null if the pattern has none.
	 */
	protected function first_date( array $pattern, array $dates, DateTimeImmutable $from ): ?DateTimeImmutable {
		$yearly = 'YEARLY' === strtoupper( (string) ( $pattern['frequency'] ?? '' ) );
		// A rule's start always counts as a date, so ask one starting the day before, without the interval.
		$start = $yearly ? ( $dates['anchor'] ?? $dates['start'] ) : $from->modify( '-1 day' );
		$shape = $yearly ? $pattern : array( 'interval' => 1 ) + $pattern;
		$probe = Rule::from_meta( $this->row( $shape, $dates, $start->format( Rule::DATE_FORMAT ) ) );

		return $probe?->next_date( $from );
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
		if ( isset( $plan['rules'] ) && $plan['rules'] !== $this->rows_of( $rules->all() ) ) {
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

	/**
	 * Whether two rows repeat the same way, apart from when they start and end.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $current A row.
	 * @param array<string, mixed> $next    Another row.
	 *
	 * @return bool True if only the dates differ.
	 */
	protected function same_pattern( array $current, array $next ): bool {
		$ignore = array(
			'starts_on' => '',
			'ends_on'   => '',
		);

		return array_diff_key( $current, $ignore ) === array_diff_key( $next, $ignore );
	}

	/**
	 * Rules as rows without change IDs, for comparison.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $rules The rules.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function rows_of( array $rules ): array {
		return array_map( fn( Rule $rule ): array => $this->without_change_id( $rule->to_meta() ), $rules );
	}

	/**
	 * A row without its change ID.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function without_change_id( array $row ): array {
		return array_diff_key( $row, array( 'change_id' => '' ) );
	}

	/**
	 * A rule row from a pattern and the event's dates.
	 *
	 * The time of day and the length come from the pattern when it gives
	 * them, as a schedule change can move them, and from the event's dates
	 * otherwise.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $pattern   The pattern.
	 * @param array<string, mixed> $dates     The event's dates in the request.
	 * @param string               $starts_on The rule's first date.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function row( array $pattern, array $dates, string $starts_on ): array {
		$times = $dates['is_all_day'] ? array() : array( $dates['start']->format( 'H:i' ) );

		return array(
			'starts_on'  => $starts_on,
			'ends_on'    => $pattern['ends_on'] ?? null,
			'rrule'      => Repeat_Pattern::rrule( $pattern ),
			'is_all_day' => $dates['is_all_day'],
			'times'      => $dates['is_all_day'] ? array() : ( $pattern['times'] ?? $times ),
			'timezone'   => $dates['timezone'],
			'duration'   => $pattern['duration'] ?? $dates['duration'],
		);
	}

	/**
	 * A row in canonical form, or why it isn't a valid rule.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return array<string, mixed>|WP_Error The canonical row, without a change ID, or the error.
	 */
	protected function valid_row( array $row ): array|WP_Error {
		$rule = Rule::from_meta( $row );

		if ( null === $rule ) {
			return $this->error( __( 'The repeating schedule is not valid.', 'gatherpress' ) );
		}

		return $this->without_change_id( $rule->to_meta() );
	}

	/**
	 * The weekday a weekly pattern's weeks start on.
	 *
	 * An event's schedule keeps the week start it was first given, so a later
	 * change to the site's setting doesn't move its dates. A new schedule takes
	 * the site's setting.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID, or 0 for a post not created yet.
	 *
	 * @return string `MO` to `SU`.
	 */
	protected function week_start( int $post_id ): string {
		// Without a post, `Event` would read the global one.
		$event   = new Event( $post_id );
		$current = $post_id ? ( $this->grouped( $event )['live'][0] ?? null ) : null;
		$rules   = $post_id ? $event->rules()->all() : array();
		$weekly  = array_filter( $rules, static fn( Rule $rule ): bool => 'WEEKLY' === $rule->frequency );
		$site    = get_option( 'start_of_week', 1 );
		$site    = is_numeric( $site ) ? (int) $site : 1;

		// The rule being edited keeps its own, so sending it back changes nothing.
		if ( $current && 'WEEKLY' === $current->frequency ) {
			return $current->week_start;
		}

		// WordPress counts the week from Sunday, as 0.
		return $weekly ? end( $weekly )->week_start : Rules::WEEKDAYS[ ( $site + 6 ) % 7 ];
	}

	/**
	 * The change date for a started series: the one requested, or tomorrow.
	 *
	 * @since TBD
	 *
	 * @param mixed  $from     The requested date, as `Y-m-d`, if any.
	 * @param string $timezone The event's timezone.
	 *
	 * @return DateTimeImmutable|WP_Error The date at midnight UTC, or why it can't be used.
	 */
	protected function change_date( mixed $from, string $timezone ): DateTimeImmutable|WP_Error {
		$today = $this->today( new DateTimeZone( $timezone ) );
		$date  = null === $from ? $today->modify( '+1 day' ) : null;

		if ( is_string( $from ) ) {
			$date = Rules::parse_date( $from );
		}

		if ( null === $date || $date <= $today ) {
			return $this->error(
				__( 'A schedule change on a started event applies from tomorrow or later.', 'gatherpress' )
			);
		}

		return $date;
	}

	/**
	 * The event's dates as this request leaves them.
	 *
	 * The request's `gatherpress_datetime` meta, or the saved one, or for an
	 * event without it, such as one imported, its saved dates.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event's post ID, or 0.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array{start: DateTimeImmutable, end: DateTimeImmutable, timezone: string, is_all_day: bool,
	 *     duration: int}|null The dates, or null without a valid date and timezone.
	 */
	protected function request_dates( int $post_id, WP_REST_Request $request ): ?array {
		$meta     = $request->get_param( 'meta' );
		$meta     = is_array( $meta ) ? $meta : array();
		$payload  = $this->datetime_payload( $post_id, $meta );
		$timezone = Utility::normalize_timezone_string( $payload['timezone'] );

		$valid = Validate::datetime( $payload['start'] )
			&& Validate::datetime( $payload['end'] )
			&& Validate::timezone( $timezone );

		if ( ! $valid ) {
			return null;
		}

		$zone       = new DateTimeZone( $timezone );
		$start      = new DateTimeImmutable( $payload['start'], $zone );
		$end        = new DateTimeImmutable( $payload['end'], $zone );
		$is_all_day = (bool) ( $meta['gatherpress_is_all_day']
			?? get_post_meta( $post_id, 'gatherpress_is_all_day', true ) );

		return array(
			'start'      => $start,
			'end'        => $end,
			'timezone'   => $timezone,
			'is_all_day' => $is_all_day,
			'duration'   => $is_all_day
				? 1440 * ( (int) $start->diff( $end )->days + 1 )
				: max( 0, intdiv( $end->getTimestamp() - $start->getTimestamp(), 60 ) ),
		);
	}

	/**
	 * The start, end and timezone a request leaves an event with, as strings.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID, or 0.
	 * @param array<string, mixed> $meta    The request's meta.
	 *
	 * @return array{start: string, end: string, timezone: string} The strings, empty when unknown.
	 */
	protected function datetime_payload( int $post_id, array $meta ): array {
		$saved = $post_id ? get_post_meta( $post_id, 'gatherpress_datetime', true ) : '';
		$json  = json_decode( (string) ( $meta['gatherpress_datetime'] ?? $saved ), true );

		if ( is_array( $json ) && ! empty( $json['dateTimeStart'] ) ) {
			return array(
				'start'    => (string) $json['dateTimeStart'],
				'end'      => (string) ( $json['dateTimeEnd'] ?? '' ),
				'timezone' => (string) ( $json['timezone'] ?? wp_timezone_string() ),
			);
		}

		$event = new Event( $post_id );
		$dates = $event->get_saved_datetime();

		return array(
			'start'    => $dates['datetime_start'],
			'end'      => $dates['datetime_end'],
			'timezone' => $event->get_timezone(),
		);
	}

	/**
	 * The event's timezone.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return DateTimeZone The timezone.
	 */
	protected function event_timezone( Event $event ): DateTimeZone {
		return new DateTimeZone( Utility::normalize_timezone_string( $event->get_timezone() ) );
	}

	/**
	 * Today in a timezone, as a rule date at midnight UTC.
	 *
	 * @since TBD
	 *
	 * @param DateTimeZone $timezone The timezone.
	 *
	 * @return DateTimeImmutable Today.
	 */
	protected function today( DateTimeZone $timezone ): DateTimeImmutable {
		$local = ( new DateTimeImmutable( 'now', $timezone ) )->format( Rule::DATE_FORMAT );

		return new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The day after a rule date.
	 *
	 * @since TBD
	 *
	 * @param string $date The date, as `Y-m-d`.
	 *
	 * @return string|null The next day, as `Y-m-d`, or null for a date that isn't on the calendar.
	 */
	protected function day_after( string $date ): ?string {
		// Strictly parsed, so a date like February 30th isn't rolled into March.
		$day = Rules::parse_date( $date );

		return $day ? $day->modify( '+1 day' )->format( Rule::DATE_FORMAT ) : null;
	}

	/**
	 * A schedule error for the editor to show.
	 *
	 * @since TBD
	 *
	 * @param string $message The message.
	 *
	 * @return WP_Error The error, with a 400 status.
	 */
	protected function error( string $message ): WP_Error {
		return new WP_Error( 'gatherpress_invalid_repeat', $message, array( 'status' => 400 ) );
	}
}
