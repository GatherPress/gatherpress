<?php
/**
 * Plans what a save of the repeat field does with an event's schedule.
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
use GatherPress\Core\Utility;
use GatherPress\Core\Validate;
use WP_Error;
use WP_REST_Request;

/**
 * Class Planner.
 *
 * Works out, before anything is saved, what a request's `gatherpress_repeat`
 * value does with the event's rules: nothing, a replacement, a change from
 * a date, or a stop. `Field` carries the plan out after the save.
 *
 * @since TBD
 */
final class Planner {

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
	public function plan( int $post_id, WP_REST_Request $request ): array|WP_Error {
		$value   = $request->get_param( Field::FIELD );
		$pattern = is_array( $value ) ? ( $value['pattern'] ?? null ) : null;
		$dates   = $this->request_dates( $post_id, $request );

		// Only `{ "pattern": null }` stops repeating; a value without the key is malformed.
		$malformed = ! is_array( $value ) || ! array_key_exists( 'pattern', $value );

		if ( $malformed || ( null !== $pattern && ! is_array( $pattern ) ) ) {
			return $this->error( __( 'The repeating schedule is not in the expected form.', 'gatherpress' ) );
		}

		// A pattern needs the event's dates; stopping doesn't.
		if ( null === $dates && null !== $pattern ) {
			return $this->error(
				__( 'The event needs a valid date and timezone before it can repeat.', 'gatherpress' )
			);
		}

		// A save could only drop the rules a schedule the editor can't show has beyond its pattern.
		if ( $post_id && ! $this->is_showable( new Event( $post_id ) ) ) {
			return $this->error(
				__(
					"This event's schedule has more rules than this form can show, so it can't be changed here.",
					'gatherpress'
				)
			);
		}

		if ( ! Venues::get_instance()->is_allowed( $post_id, (int) ( $pattern['venue'] ?? 0 ) ) ) {
			return $this->error(
				__( "The new schedule's venue doesn't exist. Choose another venue.", 'gatherpress' )
			);
		}

		if ( is_array( $pattern ) ) {
			$pattern          = array_merge( $pattern, array( 'week_start' => $this->week_start( $post_id ) ) );
			$value['pattern'] = $this->restored_end( $post_id, $pattern, $value );
		}

		$dates ??= array();

		// The state before the request decides, so an event's first publish, which nobody has seen yet,
		// replaces its rules with the dates entered.
		$started = $post_id && ( new Event( $post_id ) )->rules()->is_under_way();
		$plan    = $started
			? $this->plan_change( new Event( $post_id ), $value, $dates )
			: $this->plan_replace( $post_id, $value, $dates );

		// The rules the plan was built on, so a save that changed them in between isn't undone.
		// Without a post, `Event` would read the global one.
		$rules = $post_id ? ( new Event( $post_id ) )->rules()->all() : array();

		return is_wp_error( $plan ) ? $plan : $plan + array( 'rules' => $this->rows_of( $rules ) );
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
	public function grouped( Event $event ): array {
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
	 * Whether the editor can show the event's schedule as one pattern.
	 *
	 * At most two live rules, the second following the first, each with
	 * one time of day in the event's timezone.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return bool True if it can.
	 */
	public function is_showable( Event $event ): bool {
		$live      = $this->grouped( $event )['live'];
		$current   = $live[0] ?? null;
		$scheduled = $live[1] ?? null;

		// A scheduled change follows the current rule; two rules running at once can't show as one pattern.
		$showable = count( $live ) <= 2
			&& ( null === $scheduled || ( null !== $current?->ends_on && $current->ends_on < $scheduled->starts_on ) );

		foreach ( $live as $rule ) {
			$showable = $showable && $this->shows_rule( $rule, $event );
		}

		return $showable;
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
	public function rows_of( array $rules ): array {
		return array_map( fn( Rule $rule ): array => $this->without_change_id( $rule->to_meta() ), $rules );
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
	public function event_timezone( Event $event ): DateTimeZone {
		return new DateTimeZone( Utility::normalize_timezone_string( $event->get_timezone() ) );
	}

	/**
	 * The series' end, for a current rule followed by a scheduled change.
	 *
	 * A change from a date ends the current rule the day before it, and the
	 * new rule starts on its pattern's first date from then on. When the
	 * scheduled change's pattern, counted from the day after the current
	 * rule ends, first falls where it starts, that end only marks the change,
	 * so the series ends where the scheduled change does. An end the author
	 * set earlier, leaving dates of the change's pattern before it starts, is
	 * the current rule's own.
	 *
	 * @since TBD
	 *
	 * @param Rule      $current   The rule that applies now.
	 * @param Rule|null $scheduled The scheduled change, if any.
	 *
	 * @return string|null The end, as `Y-m-d`, or null for none.
	 */
	public function series_end( Rule $current, ?Rule $scheduled ): ?string {
		$ends = $current->ends_on;

		if ( null === $ends || null === $scheduled ) {
			return $ends?->format( Rule::DATE_FORMAT );
		}

		// Counted every period, as a change counts its first date, from a start the day before.
		$meta  = $scheduled->to_meta();
		$probe = Rule::from_meta(
			array_merge(
				$meta,
				array(
					'starts_on' => $ends->format( Rule::DATE_FORMAT ),
					'ends_on'   => null,
					'rrule'     => preg_replace( '/;INTERVAL=\d+/', '', (string) $meta['rrule'] ),
				)
			)
		);
		$first = $probe?->next_date( $ends->modify( '+1 day' ) )?->format( Rule::DATE_FORMAT );
		$marks = $scheduled->starts_on->format( Rule::DATE_FORMAT ) === $first;

		return $marks ? $scheduled->ends_on?->format( Rule::DATE_FORMAT ) : $ends->format( Rule::DATE_FORMAT );
	}

	/**
	 * Whether a rule carries on the one before it, with the same pattern and no occurrence left out between them.
	 *
	 * A save that changes only when a schedule ends, or cancels a scheduled
	 * change, splits the rule under way in two. To an organizer it is one
	 * schedule, which started when the first of them did.
	 *
	 * @since TBD
	 *
	 * @param Rule|null $before The rule before it, if any.
	 * @param Rule|null $rule   The rule, if any.
	 *
	 * @return bool True if it does.
	 */
	public function carries_on( ?Rule $before, ?Rule $rule ): bool {
		if ( null === $rule || null === $before?->ends_on ) {
			return false;
		}

		$meta = $this->without_change_id( $before->to_meta() );
		$open = Rule::from_meta( array_merge( $meta, array( 'ends_on' => null ) ) );
		$next = $open?->next_date( $before->ends_on->modify( '+1 day' ) )?->format( Rule::DATE_FORMAT );

		return $this->same_pattern( $meta, $this->without_change_id( $rule->to_meta() ) )
			&& $rule->starts_on->format( Rule::DATE_FORMAT ) === $next;
	}

	/**
	 * A pattern whose end only marked where a scheduled change the request removes began, given the series' end.
	 *
	 * While a change is scheduled, the current rule ends the day before the
	 * change date. Canceling the change gives the series back the end it had,
	 * not that day, so a series without an end keeps going.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event's post ID, or 0.
	 * @param array<string, mixed> $pattern The pattern.
	 * @param array<string, mixed> $value   The field's value.
	 *
	 * @return array<string, mixed> The pattern.
	 */
	protected function restored_end( int $post_id, array $pattern, array $value ): array {
		$dropping = array_key_exists( 'scheduled', $value ) && null === $value['scheduled'];
		$live     = $dropping && $post_id ? $this->grouped( new Event( $post_id ) )['live'] : array();
		$current  = $live[0] ?? null;
		$pending  = $live[1] ?? null;

		// The current rule's own end, as a read from before the series end was reported gives it.
		$own_end = $current?->ends_on?->format( Rule::DATE_FORMAT );

		if ( $current && $pending && ( $pattern['ends_on'] ?? null ) === $own_end ) {
			$pattern['ends_on'] = $this->series_end( $current, $pending );
		}

		return $pattern;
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
	public function shows_rule( Rule $rule, Event $event ): bool {
		return count( $rule->times ) <= 1
			&& $rule->timezone->getName() === $this->event_timezone( $event )->getName();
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
			$saved   = $post_id ? ( new Event( $post_id ) )->get_saved_datetime()['datetime_start'] : '';

			// A day the pattern took from the first date moves with it.
			if ( '' !== $saved ) {
				$before  = new DateTimeImmutable( $saved, $dates['start']->getTimezone() );
				$pattern = Pattern::follow_start( $pattern, $before, $dates['start'] );
			}

			$row = $this->valid_row( $this->row( $pattern, $dates, $dates['start']->format( Rule::DATE_FORMAT ) ) );

			if ( is_wp_error( $row ) ) {
				return $row;
			}

			$rows = $this->with_pending( $post_id, $row, $value );
		}

		$rules     = $post_id ? ( new Event( $post_id ) )->rules() : null;
		$unchanged = $rules && $this->rows_of( $rules->all() ) === $rows;
		$refusal   = $rules && ! $unchanged ? $rules->refusal_for( $rows ) : null;

		// The writer's own check, so a refusal comes before the post is saved.
		if ( $refusal ) {
			return $this->error( $refusal->get_error_message() );
		}

		// An event this save publishes was decided before the save. One already published is checked again
		// when its rules are written, in case it starts in between.
		return array(
			'action'         => $unchanged ? 'none' : 'replace',
			'rows'           => $rows,
			'before_publish' => ! $post_id
				|| ! in_array( get_post_status( $post_id ), Rules::PUBLISHED_STATUSES, true ),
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
		// A stop can come without the event's dates, so it takes the event's own timezone.
		$timezone = $dates['timezone'] ?? $this->event_timezone( $event )->getName();
		$from     = $this->change_date( $value['from'] ?? null, $timezone );

		if ( is_wp_error( $from ) ) {
			return $from;
		}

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
		$saved = $event->get_saved_datetime()['datetime_start'];

		// A yearly change keeps the series' anniversary, its saved first date, whatever start the request sends.
		$zone            = $this->event_timezone( $event );
		$dates['anchor'] = '' === $saved ? $dates['start'] : new DateTimeImmutable( $saved, $zone );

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

		// A rule's dates stop at the latest year, so stopping it after that would change nothing.
		if ( self::is_too_late( $draft['ends_on'] ) ) {
			return $this->too_late();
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
		// A changed schedule's first date is the change date's, not the series' first date.
		$too_early = __(
			"The end date is before the changed schedule's first date. Choose a later end date.",
			'gatherpress'
		);
		$candidate = $this->valid_row( $this->row( $pattern, $dates, $from->format( Rule::DATE_FORMAT ) ), $too_early );

		if ( is_wp_error( $candidate ) ) {
			return $candidate;
		}

		if ( ! Pattern::names_its_days( $pattern ) ) {
			return $this->error( __( 'Choose which days the new schedule repeats on.', 'gatherpress' ) );
		}

		// Another venue alone doesn't restart the cycle, so every other week stays the same weeks.
		$same  = $current && $this->same_pattern(
			array_diff_key( $this->without_change_id( $current->to_meta() ), array( 'venue' => '' ) ),
			array_diff_key( $candidate, array( 'venue' => '' ) )
		);
		$first = $same
			? Rule::from_meta( array_merge( $current->to_meta(), array( 'ends_on' => null ) ) )?->next_date( $from )
			: $this->first_date( $pattern, $dates, $from );

		return null === $first
			? $this->error(
				__(
					'The repeating schedule has no occurrences on or after the change date.',
					'gatherpress'
				)
			)
			: $this->valid_row( $this->row( $pattern, $dates, $first->format( Rule::DATE_FORMAT ) ), $too_early );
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
			'rrule'      => Pattern::rrule( $pattern ),
			'is_all_day' => $dates['is_all_day'],
			'times'      => $dates['is_all_day'] ? array() : ( $pattern['times'] ?? $times ),
			'timezone'   => $dates['timezone'],
			'duration'   => $pattern['duration'] ?? $dates['duration'],
			'venue'      => (int) ( $pattern['venue'] ?? 0 ),
		);
	}

	/**
	 * A row in canonical form, or why it isn't a valid rule.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row       The row.
	 * @param string|null          $too_early What to say when the row ends before it starts, if not the default.
	 *
	 * @return array<string, mixed>|WP_Error The canonical row, without a change ID, or the error.
	 */
	protected function valid_row( array $row, ?string $too_early = null ): array|WP_Error {
		$rule        = Rule::from_meta( $row );
		$early       = null !== ( $row['ends_on'] ?? null ) && (string) $row['ends_on'] < (string) $row['starts_on'];
		$too_early ??= __( 'The end date is before the first date. Choose a later end date.', 'gatherpress' );
		$late        = self::is_too_late( $row['starts_on'] ) || self::is_too_late( $row['ends_on'] ?? null );

		if ( null === $rule ) {
			// A date past the latest year is named first, since moving it is what fixes the rule.
			return match ( true ) {
				$late   => $this->too_late(),
				$early  => $this->error( $too_early ),
				default => $this->error( __( 'The repeating schedule is not valid.', 'gatherpress' ) ),
			};
		}

		return $this->without_change_id( $rule->to_meta() );
	}

	/**
	 * Whether a rule date is past the latest year a rule's dates can be in.
	 *
	 * Dates compare as strings, since `Y-m-d` sorts in date order.
	 *
	 * @since TBD
	 *
	 * @param mixed $date The date, as `Y-m-d`, or null.
	 *
	 * @return bool True when it is past `Rule::MAX_YEAR`.
	 */
	protected static function is_too_late( mixed $date ): bool {
		return is_string( $date ) && $date > Rule::MAX_YEAR . '-12-31';
	}

	/**
	 * The error for a date past the latest year a rule's dates can be in.
	 *
	 * @since TBD
	 *
	 * @return WP_Error The error, with a 400 status.
	 */
	protected function too_late(): WP_Error {
		return $this->error(
			sprintf(
				/* translators: %d: A year. */
				__( 'A repeating event\'s dates can\'t be after the year %d. Choose an earlier date.', 'gatherpress' ),
				Rule::MAX_YEAR
			)
		);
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
	public function request_dates( int $post_id, WP_REST_Request $request ): ?array {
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

		// Without a post, `Event` would read the global one.
		$event = $post_id ? new Event( $post_id ) : null;
		$dates = $event?->get_saved_datetime();

		return array(
			'start'    => $dates['datetime_start'] ?? '',
			'end'      => $dates['datetime_end'] ?? '',
			'timezone' => $event?->get_timezone() ?? '',
		);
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
