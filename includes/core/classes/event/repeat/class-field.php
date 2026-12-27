<?php
/**
 * The REST field the editor reads and writes an event's repeating schedule through.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Schedule_Change_Choice;
use GatherPress\Core\Traits\Singleton;
use stdClass;
use WeakMap;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Class Field.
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
 *   occurrence earlier ends the current rule there.
 * - A change already scheduled for a later date is kept unless the request
 *   sets `scheduled` to null.
 * - RSVPs to an occurrence the save removes stay with it unless `rsvps`
 *   says to move or cancel them, which happens once the rules are written.
 *
 * A schedule the editor can't show as one pattern, such as three live
 * rules, is refused, since a save could only drop the rules it can't
 * show. Two saves at once write in turn, and one planned on rules another
 * save has since changed is refused.
 *
 * @since TBD
 */
final class Field {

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
	 * Plans made before a request saved anything, by request, so a request that fails before its write leaves none.
	 *
	 * @since TBD
	 * @var WeakMap<WP_REST_Request<array<string, mixed>>, array<string, mixed>>
	 */
	protected WeakMap $plans;

	/**
	 * Works out what a save does with the schedule.
	 *
	 * @since TBD
	 * @var Planner
	 */
	protected Planner $planner;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->plans   = new WeakMap();
		$this->planner = new Planner();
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
	 * @return array<string, mixed>|null The schedule, or null for a post whose occurrences are hidden by a password.
	 */
	public function get_value( array $data, string $field, WP_REST_Request $request ): ?array {
		$post = get_post( (int) ( $data['id'] ?? 0 ) );

		if ( ! $post instanceof WP_Post || Event::is_hidden_by_password( $post, $request ) ) {
			return null;
		}

		$event    = new Event( $post->ID );
		$schedule = $this->describe_schedule( $event );

		// For organizers only: how many people had RSVPs, and the schedules the event no longer has, aren't for
		// anyone who can read the event.
		$can_edit = current_user_can( Event::edit_capability(), $post->ID );
		$change   = $can_edit ? new Schedule_Change( $post->ID ) : null;

		$schedule['pattern']            = $this->with_venue( $schedule['pattern'], $event, $can_edit );
		$schedule['scheduled']          = $this->with_venue( $schedule['scheduled'], $event, $can_edit );
		$schedule['earlier']            = $can_edit ? $this->describe_earlier( $event ) : array();
		$schedule['unfinished_rsvps']   = $change?->unfinished() ?? 0;
		$schedule['unsent_rsvp_emails'] = $change?->unsent() ?? 0;
		$schedule['finishing_rsvps']    = $change?->carries_on() ?? false;

		return $schedule;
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
	 * @param stdClass|WP_Error $prepared_post The post about to be saved, or an error an earlier filter returned.
	 * @param WP_REST_Request   $request       The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return stdClass|WP_Error The post unchanged, or why the schedule was refused.
	 */
	public function validate( stdClass|WP_Error $prepared_post, WP_REST_Request $request ): stdClass|WP_Error {
		// An autosave doesn't save the field, and its controller doesn't check this filter's errors.
		$skip    = is_wp_error( $prepared_post ) || str_contains( $request->get_route(), '/autosaves' );
		$post_id = $skip ? 0 : (int) ( $prepared_post->ID ?? 0 );

		if ( ! $skip ) {
			$this->follow_moved_dates( $post_id, $request );
		}

		if ( $skip || ! $request->has_param( self::FIELD ) ) {
			return $prepared_post;
		}

		$plan = $this->planner->plan( $post_id, $request );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$this->plans[ $request ] = $plan;

		return $prepared_post;
	}

	/**
	 * Carry out the save's plan once the post and its dates are saved.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param mixed           $value   The field's value. The schedule is read from the plan.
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
		$plan = $this->plans[ $request ] ?? $this->planner->plan( $post->ID, $request );

		unset( $this->plans[ $request ] );

		$choices = is_array( $value ) ? (array) ( $value['rsvps'] ?? array() ) : array();

		return is_wp_error( $plan ) ? $plan : $this->apply( $post->ID, $plan, $choices );
	}

	/**
	 * Send an unstarted event's saved pattern with a save that changes its dates or all-day flag without the field.
	 *
	 * The rules start on the event's first occurrence, at its time, so a save that
	 * moves the dates or turns all day on or off, from the Event Date block
	 * or any other client, replans them from the saved pattern. A started
	 * series' first occurrence is fixed, and a schedule the field can't show is
	 * left for its own client. So is one whose rules have all ended, since
	 * its end would come before a later date.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id The event's post ID, or 0.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return void
	 */
	protected function follow_moved_dates( int $post_id, WP_REST_Request $request ): void {
		$meta    = $request->get_param( 'meta' );
		$changed = is_array( $meta )
			&& ( isset( $meta['gatherpress_datetime'] ) || isset( $meta['gatherpress_is_all_day'] ) );
		$event   = $changed && $post_id && ! $request->has_param( self::FIELD ) ? new Event( $post_id ) : null;
		$current = $event ? ( $this->planner->grouped( $event )['live'][0] ?? null ) : null;

		if ( $event && $current && ! $event->rules()->is_under_way() && $this->planner->is_showable( $event ) ) {
			$request->set_param( self::FIELD, array( 'pattern' => $this->describe( $current ) ) );
		}
	}

	/**
	 * The field's schema.
	 *
	 * The preview route checks its value against it too, so a value a save
	 * would refuse isn't previewed.
	 *
	 * @since TBD
	 *
	 * @return array<string, mixed> The schema.
	 */
	public function schema(): array {
		return array(
			'description' => __( 'The event\'s repeating schedule.', 'gatherpress' ),
			'type'        => array( 'object', 'null' ),
			'context'     => array( 'view', 'edit' ),
			'properties'  => array(
				'pattern'            => array(
					'description' => __( 'The rule that applies today, or null to stop repeating.', 'gatherpress' ),
					'type'        => array( 'object', 'null' ),
					'properties'  => $this->pattern_schema(),
				),
				'scheduled'          => array(
					'description' => __(
						'A change starting later. Left out of a save or sent back, it is kept; only null removes it.',
						'gatherpress'
					),
					'type'        => array( 'object', 'null' ),
				),
				'from'               => array(
					'description' => __( 'The first date a change to a started event applies.', 'gatherpress' ),
					'type'        => array( 'string', 'null' ),
				),
				'rsvps'              => Schedule_Change_Choice::schema(),
				'ended'              => array(
					'description' => __( 'Whether every rule has ended.', 'gatherpress' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'continues'          => array(
					'description' => __(
						'Whether the pattern carries on from the rule before it, unchanged.',
						'gatherpress'
					),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'showable'           => array(
					'description' => __( 'Whether one pattern can show the schedule.', 'gatherpress' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'earlier'            => array(
					'description' => __(
						'The schedules before the pattern, the newest first, for event editors.',
						'gatherpress'
					),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => $this->earlier_schema(),
					),
					'readonly'    => true,
				),
				'unfinished_rsvps'   => array(
					'description' => __(
						'How many RSVPs to removed occurrences are still to be moved or canceled, for event editors.',
						'gatherpress'
					),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'unsent_rsvp_emails' => array(
					'description' => __(
						'How many RSVPs were moved or canceled without an email about it yet, for event editors.',
						'gatherpress'
					),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'finishing_rsvps'    => array(
					'description' => __(
						'Whether those RSVPs are being moved or canceled in the background, for event editors.',
						'gatherpress'
					),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'last_end'           => array(
					'description' => __(
						'When the series\' last occurrence ends, in UTC, or null when it has no end.',
						'gatherpress'
					),
					'type'        => array( 'string', 'null' ),
					'format'      => 'date-time',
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
			'venue'           => array(
				'description' => __(
					'The slug of the venue term the rule\'s occurrences are at, or empty for the event\'s venue.',
					'gatherpress'
				),
				'type'        => 'string',
			),
			'venue_name'      => array(
				'description' => __( 'The name of the rule\'s venue, or empty without one.', 'gatherpress' ),
				'type'        => 'string',
				'readonly'    => true,
			),
		);
	}

	/**
	 * The schema of an earlier schedule's keys: a pattern's, and those only a read has.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<string, mixed>> The keys' schemas.
	 */
	protected function earlier_schema(): array {
		return array_merge(
			$this->pattern_schema(),
			array(
				'starts_on'  => array(
					'description' => __( 'The first date of the schedule\'s pattern.', 'gatherpress' ),
					'type'        => 'string',
				),
				'ends_on'    => array(
					'description' => __( 'The last date of the schedule\'s pattern.', 'gatherpress' ),
					'type'        => array( 'string', 'null' ),
				),
				'is_all_day' => array( 'type' => 'boolean' ),
				'timezone'   => array( 'type' => 'string' ),
				'showable'   => array(
					'description' => __(
						'Whether the schedule has one time of day, in the event\'s timezone.',
						'gatherpress'
					),
					'type'        => 'boolean',
				),
			)
		);
	}

	/**
	 * Describe an event's rules as one current schedule.
	 *
	 * Tomorrow is the first occurrence an edit can change, so a rule with no occurrences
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
	 *     continues: bool, showable: bool, last_end: string|null} The schedule.
	 */
	protected function describe_schedule( Event $event ): array {
		$groups    = $this->planner->grouped( $event );
		$current   = $groups['live'][0] ?? null;
		$scheduled = $groups['live'][1] ?? null;
		$last      = $groups['ended'] ? end( $groups['ended'] ) : null;
		$pattern   = $this->describe( $current ?? $last );

		// The series' end, not the day before a scheduled change, which the current rule's end can only mark.
		if ( $current && $pattern ) {
			$pattern['ends_on'] = $this->planner->series_end( $current, $scheduled );
		}

		return array(
			'pattern'   => $pattern,
			'scheduled' => $this->describe( $scheduled ),
			'ended'     => null === $current && null !== $last,
			'continues' => $this->planner->carries_on( $last ? $last : null, $current ),
			'showable'  => $this->planner->is_showable( $event ),
			'last_end'  => $this->last_end( $event ),
		);
	}

	/**
	 * Describe the schedules an event had before its current one, the newest first.
	 *
	 * Each has a pattern's fields, from the first date of its pattern to the
	 * last one, rather than to the day before the change that ended it. An
	 * occurrence moved or canceled on its own doesn't change them. `showable`
	 * is whether its time is one the editor can show.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return array<int, array<string, mixed>> The schedules.
	 */
	protected function describe_earlier( Event $event ): array {
		$earlier = array();

		foreach ( ( new History( $this->planner ) )->earlier( $event ) as $rules ) {
			$last = $rules[ count( $rules ) - 1 ];
			// A rule of one occurrence has no end.
			$ends = $last->previous_date( $last->ends_on ?? $last->starts_on );

			$earlier[] = array_merge(
				(array) $this->with_venue( $this->describe( $last ), $event, true ),
				array(
					'starts_on' => $rules[0]->starts_on->format( Rule::DATE_FORMAT ),
					'ends_on'   => $ends?->format( Rule::DATE_FORMAT ),
					'showable'  => $this->planner->shows_rule( $last, $event ),
				)
			);
		}

		return $earlier;
	}

	/**
	 * When an event's last occurrence ends, from its rules.
	 *
	 * The rules work out the last occurrence themselves, so an end date that isn't
	 * one of the pattern's days, an all-day length in calendar days, and a
	 * scheduled change all count as they do on the site.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return string|null The end, as an RFC 3339 date-time in UTC, or null when a rule never ends or none has
	 *                     occurrences.
	 */
	protected function last_end( Event $event ): ?string {
		$occurrences = $event->occurrences();
		// Those that moved can end after every rule does.
		$after = array_map(
			static fn( Occurrence $occurrence ): DateTimeImmutable => $occurrence->end->modify( '+1 second' ),
			array_values( $occurrences->moved() )
		);

		foreach ( $event->rules()->all() as $rule ) {
			if ( null === $rule->ends_on ) {
				return null;
			}

			// Past the end date by more than an occurrence can last there, so its last occurrence has ended.
			$margin  = $rule->duration + 2 * DAY_IN_SECONDS / MINUTE_IN_SECONDS;
			$after[] = $rule->ends_on->modify( sprintf( '+%d minutes', $margin ) );
		}

		$ends = array_map(
			static fn( Occurrence $occurrence ): DateTimeImmutable => $occurrence->end,
			$after ? $occurrences->last_ended( max( $after ) ) : array()
		);

		return $ends ? max( $ends )->setTimezone( new DateTimeZone( 'UTC' ) )->format( DATE_ATOM ) : null;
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
			'venue'           => $rule->venue,
		);
	}

	/**
	 * A described rule with its venue's name, or without its venue for anyone who can't edit the event.
	 *
	 * The venue can be a draft or have a password, which hides it from viewers.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed>|null $fields   The rule's fields, from `describe()`.
	 * @param Event                     $event    The event.
	 * @param bool                      $can_edit Whether the current user can edit the event.
	 *
	 * @return array<string, mixed>|null The fields, or null without a rule.
	 */
	protected function with_venue( ?array $fields, Event $event, bool $can_edit ): ?array {
		if ( null === $fields ) {
			return null;
		}

		$slug = $can_edit ? (string) $fields['venue'] : '';
		$term = Venues::get_instance()->term( (int) ( $event->post->ID ?? 0 ), $slug );

		return array_merge(
			$fields,
			array(
				'venue'      => $slug,
				'venue_name' => $term ? html_entity_decode( $term->name, ENT_QUOTES ) : '',
			)
		);
	}

	/**
	 * Carry out a plan.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID.
	 * @param array<string, mixed> $plan    The plan.
	 * @param array<string, mixed> $choices What happens to the RSVPs of occurrences it removes.
	 *
	 * @return bool|WP_Error True once written, or why it couldn't be.
	 */
	protected function apply( int $post_id, array $plan, array $choices = array() ): bool|WP_Error {
		$rules  = ( new Event( $post_id ) )->rules();
		$venues = Venues::get_instance()->planned( $post_id, $plan['rows'] ?? array() );

		// A venue renamed since the schedule was checked. The client has its old name, so it reloads.
		if ( null === $venues ) {
			return $this->changed();
		}

		// A save that changes no rules writes nothing another save could undo. Any other is checked and
		// written under the rules lock, so no other save changes the rules in between.
		$result = 'none' === $plan['action']
			? $rules->keep_saved_dates()
			: $rules->locked(
				fn(): bool|WP_Error => ( new Schedule_Change( $post_id ) )->follow(
					fn(): bool|WP_Error => $this->write_plan( $rules, $plan ),
					$choices
				)
			);

		if ( true === $result ) {
			Venues::get_instance()->follow_planned( $post_id, $venues );
		}

		return is_wp_error( $result ) ? $this->with_status( $result ) : $result;
	}

	/**
	 * The error for a schedule another save has changed since this one was planned.
	 *
	 * @since TBD
	 *
	 * @return WP_Error The error.
	 */
	protected function changed(): WP_Error {
		return new WP_Error(
			'gatherpress_repeat_changed',
			__( 'Another save changed this schedule. Reload the event and try again.', 'gatherpress' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * An error from writing the rules, with the HTTP status REST should send.
	 *
	 * The post is already saved by then. A busy lock or a refusal over past
	 * occurrences is a conflict the client can resolve by reloading, a failed or
	 * lost write is the server's, and any other refusal is the request's.
	 *
	 * @since TBD
	 *
	 * @param WP_Error $error The error.
	 *
	 * @return WP_Error The error, with a status if it had none.
	 */
	protected function with_status( WP_Error $error ): WP_Error {
		$code      = $error->get_error_code();
		$conflicts = array(
			'gatherpress_rules_busy',
			'gatherpress_rules_past_occurrences',
			'gatherpress_rules_past_change',
		);
		$failures  = array( 'gatherpress_rules_not_saved', 'gatherpress_rules_lost' );
		$data      = $error->get_error_data();

		if ( ! isset( $data['status'] ) ) {
			$status = in_array( $code, $failures, true ) ? 500 : 400;

			$error->add_data( array( 'status' => in_array( $code, $conflicts, true ) ? 409 : $status ) );
		}

		return $error;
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
			return $this->changed();
		}

		return match ( $plan['action'] ) {
			'stop'   => $rules->stop( $plan['from'], $seed ),
			'change' => $rules->change_from( $plan['from'], $plan['rows'], $seed ),
			default  => $rules->replace( $plan['rows'], (bool) ( $plan['before_publish'] ?? false ) ),
		};
	}
}
