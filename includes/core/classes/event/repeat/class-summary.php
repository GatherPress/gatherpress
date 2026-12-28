<?php
/**
 * How a repeating event repeats, as a sentence.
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
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Status;

/**
 * Class Summary.
 *
 * A repeat rule's summary, as a sentence such as "Every 2 weeks on Monday and
 * Friday, until March 1, 2027." The strings match the editor's, in
 * `src/helpers/repeat.js`, so they share translations, and the string helpers
 * stay static like the editor's.
 *
 * @since TBD
 */
final class Summary {

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Rule $rule A repeating rule.
	 */
	public function __construct( public readonly Rule $rule ) {
	}

	/**
	 * The summary for an event: of the rule of the date it shows, or the one running today.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return self|null The summary, or null for an event that doesn't repeat.
	 */
	public static function for_event( Event $event ): ?self {
		$rule = self::rule_for( $event );

		return $rule ? new self( $rule ) : null;
	}

	/**
	 * The sentence.
	 *
	 * @since TBD
	 *
	 * @return string Such as "Every week on Monday." or "Every month on day 5, until March 1, 2027."
	 */
	public function sentence(): string {
		if ( null === $this->rule->ends_on ) {
			/* translators: %s: How often an event repeats, such as "Every week on Monday". */
			return sprintf( __( '%s.', 'gatherpress' ), $this->phrase() );
		}

		$format = (string) get_option( 'date_format' );

		return sprintf(
			/* translators: 1: How often an event repeats, such as "Every week on Monday". 2: A date. */
			__( '%1$s, until %2$s.', 'gatherpress' ),
			$this->phrase(),
			wp_date( $format, $this->rule->ends_on->getTimestamp(), new DateTimeZone( 'UTC' ) )
		);
	}

	/**
	 * How often the rule repeats, as the sentence's start.
	 *
	 * @since TBD
	 *
	 * @return string Such as "Every 2 weeks on Monday and Friday".
	 */
	public function phrase(): string {
		$count = $this->rule->interval;

		return match ( $this->rule->frequency ) {
			'WEEKLY'  => $this->weekly_phrase(),
			'MONTHLY' => $this->monthly_phrase(),
			'DAILY'   => 1 === $count
				? __( 'Every day', 'gatherpress' )
				/* translators: %d: A number of days. */
				: sprintf( _n( 'Every %d day', 'Every %d days', $count, 'gatherpress' ), $count ),
			default   => 1 === $count
				? __( 'Every year', 'gatherpress' )
				/* translators: %d: A number of years. */
				: sprintf( _n( 'Every %d year', 'Every %d years', $count, 'gatherpress' ), $count ),
		};
	}

	/**
	 * A weekday as it follows "on" in a repeat schedule, such as "Monday" in "Every week on Monday".
	 *
	 * Each has its own string, apart from the weekday's name, so a translator
	 * can give it the form the sentence needs, and a preposition of its own.
	 *
	 * @since TBD
	 *
	 * @param string $code A weekday code, such as `MO`.
	 *
	 * @return string The weekday, or the code when unknown.
	 */
	public static function on_weekday( string $code ): string {
		$weekdays = array(
			'MO' => _x( 'Monday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'TU' => _x( 'Tuesday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'WE' => _x( 'Wednesday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'TH' => _x( 'Thursday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'FR' => _x( 'Friday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'SA' => _x( 'Saturday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
			'SU' => _x( 'Sunday', 'weekday after "on" in a repeat schedule', 'gatherpress' ),
		);

		return $weekdays[ $code ] ?? $code;
	}

	/**
	 * A weekday's place in its month as it follows "on", such as "the second Friday".
	 *
	 * Each place and weekday has its own string, so a translator can make the
	 * ordinal agree with the weekday and give it a preposition of its own.
	 *
	 * @since TBD
	 *
	 * @param int    $place 1 to 4, or -1 for the last.
	 * @param string $code  A weekday code.
	 *
	 * @return string The phrase, or an empty string for an unknown place.
	 */
	public static function on_ordinal_weekday( int $place, string $code ): string {
		// Places beyond these aren't rule values.
		$phrases = array(
			'1MO'  => _x( 'the first Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1TU'  => _x( 'the first Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1WE'  => _x( 'the first Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1TH'  => _x( 'the first Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1FR'  => _x( 'the first Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1SA'  => _x( 'the first Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'1SU'  => _x( 'the first Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2MO'  => _x( 'the second Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2TU'  => _x( 'the second Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2WE'  => _x( 'the second Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2TH'  => _x( 'the second Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2FR'  => _x( 'the second Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2SA'  => _x( 'the second Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'2SU'  => _x( 'the second Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3MO'  => _x( 'the third Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3TU'  => _x( 'the third Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3WE'  => _x( 'the third Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3TH'  => _x( 'the third Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3FR'  => _x( 'the third Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3SA'  => _x( 'the third Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'3SU'  => _x( 'the third Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4MO'  => _x( 'the fourth Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4TU'  => _x( 'the fourth Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4WE'  => _x( 'the fourth Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4TH'  => _x( 'the fourth Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4FR'  => _x( 'the fourth Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4SA'  => _x( 'the fourth Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'4SU'  => _x( 'the fourth Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1MO' => _x( 'the last Monday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1TU' => _x( 'the last Tuesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1WE' => _x( 'the last Wednesday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1TH' => _x( 'the last Thursday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1FR' => _x( 'the last Friday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1SA' => _x( 'the last Saturday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
			'-1SU' => _x( 'the last Sunday', 'weekday in a month after "on" in a repeat schedule', 'gatherpress' ),
		);

		return $phrases[ $place . $code ] ?? '';
	}

	/**
	 * A list of names joined for a sentence.
	 *
	 * @since TBD
	 *
	 * @param string[] $names The names.
	 *
	 * @return string Such as "Monday, Wednesday and Friday".
	 */
	public static function list_of( array $names ): string {
		if ( count( $names ) <= 1 ) {
			return $names[0] ?? '';
		}

		$last = array_pop( $names );
		$list = array_shift( $names );

		foreach ( $names as $name ) {
			/* translators: 1: The items so far. 2: The next item. A language can join them with "、". */
			$list = sprintf( _x( '%1$s, %2$s', 'list of items', 'gatherpress' ), $list, $name );
		}

		/* translators: 1: A comma-separated list. 2: The last item. */
		return sprintf( __( '%1$s and %2$s', 'gatherpress' ), $list, $last );
	}

	/**
	 * How often a weekly rule repeats.
	 *
	 * @since TBD
	 *
	 * @return string Such as "Every 2 weeks on Monday and Friday".
	 */
	protected function weekly_phrase(): string {
		$count = $this->rule->interval;
		// A rule always has its days, taken from its start date when its RRULE names none.
		$days = self::list_of( array_map( array( self::class, 'on_weekday' ), $this->rule->weekdays ) );

		if ( 1 === $count ) {
			/* translators: %s: Weekdays, each in its form after "on", with any preposition it needs. */
			return sprintf( __( 'Every week on %s', 'gatherpress' ), $days );
		}

		return sprintf(
			/* translators: 1: A number of weeks. 2: Weekdays, each in its form after "on". */
			_n( 'Every %1$d week on %2$s', 'Every %1$d weeks on %2$s', $count, 'gatherpress' ),
			$count,
			$days
		);
	}

	/**
	 * How often a monthly rule repeats.
	 *
	 * @since TBD
	 *
	 * @return string Such as "Every month on the second Friday".
	 */
	protected function monthly_phrase(): string {
		$count   = $this->rule->interval;
		$ordinal = $this->rule->ordinal_weekday;
		$place   = $ordinal ? self::on_ordinal_weekday( (int) $ordinal[0], (string) $ordinal[1] ) : '';

		if ( '' !== $place ) {
			return 1 === $count
				/* translators: %s: A weekday in the month, such as "the second Friday", in its form after "on". */
				? sprintf( __( 'Every month on %s', 'gatherpress' ), $place )
				: sprintf(
					/* translators: 1: A number of months. 2: A weekday in the month, in its form after "on". */
					_n( 'Every %1$d month on %2$s', 'Every %1$d months on %2$s', $count, 'gatherpress' ),
					$count,
					$place
				);
		}

		// Without a weekday's place, a monthly rule has its day of the month.
		return 1 === $count
			/* translators: %d: Day of the month. */
			? sprintf( __( 'Every month on day %d', 'gatherpress' ), (int) $this->rule->month_day )
			: sprintf(
				/* translators: 1: A number of months. 2: Day of the month. */
				_n( 'Every %1$d month on day %2$d', 'Every %1$d months on day %2$d', $count, 'gatherpress' ),
				$count,
				(int) $this->rule->month_day
			);
	}

	/**
	 * The rule to describe for an event.
	 *
	 * On a date's page or row, the rule that produces that date, or none. Otherwise
	 * the first rule with dates from today on, or the last to end.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return Rule|null The rule, or null for an event without a repeating rule.
	 */
	protected static function rule_for( Event $event ): ?Rule {
		$rules = array_values(
			array_filter( $event->rules()->all(), static fn( Rule $rule ): bool => null !== $rule->frequency )
		);

		usort( $rules, static fn( Rule $a, Rule $b ): int => $a->starts_on <=> $b->starts_on );

		$post_id       = $event->post->ID ?? 0;
		$recurrence_id = Current_Occurrence::get_instance()->get( $post_id )['recurrence_id'] ?? null;

		if ( null !== $recurrence_id ) {
			foreach ( $rules as $rule ) {
				// By the whole recurrence ID, since two rules can make dates on one day.
				if ( $rule->find( $recurrence_id, $post_id, Status::STATUS_SCHEDULED ) ) {
					return $rule;
				}
			}

			// A shown date that no repeating rule makes, such as a one-off first date, doesn't repeat.
			return null;
		}

		foreach ( $rules as $rule ) {
			if ( $rule->next_date( self::today( $rule->timezone ) ) ) {
				return $rule;
			}
		}

		return $rules ? end( $rules ) : null;
	}

	/**
	 * Today in a timezone, at midnight UTC.
	 *
	 * @since TBD
	 *
	 * @param DateTimeZone $timezone The timezone.
	 *
	 * @return DateTimeImmutable The date.
	 */
	protected static function today( DateTimeZone $timezone ): DateTimeImmutable {
		$local = ( new DateTimeImmutable( 'now', $timezone ) )->format( 'Y-m-d' );

		return new DateTimeImmutable( $local, new DateTimeZone( 'UTC' ) );
	}
}
