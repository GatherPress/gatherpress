<?php
/**
 * Records the schedule changes that removed occurrences of a repeating event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Status as Event_Status;

/**
 * Tells when a schedule change removed an occurrence, so an old link to it can say so.
 *
 * Each change to a published series is kept with its time and the rules it
 * replaced, not with a list of the occurrences it removed, since a series
 * without an end loses more than a list can hold. An occurrence the event
 * no longer has was removed by the latest change whose replaced rules made it.
 * `Aliases` records the occurrences a change moved, which aren't removed, and
 * has each change recorded here.
 *
 * @since TBD
 *
 * @phpstan-type Entry array{changed_at: int, from: string|null, through: string|null, rules: array<int, mixed>}
 * @phpstan-type Change array{changed_at: int, from: string, through: string|null, rules: Rule[]}
 */
final class Removals {

	/**
	 * The post meta holding an event's schedule changes, oldest first.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const META_KEY = 'gatherpress_occurrence_removals';

	/**
	 * The most schedule changes kept for an event. Past that, the oldest are forgotten.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const LIMIT = 50;

	/**
	 * Whether an event's schedule changes are recorded.
	 *
	 * A draft's occurrences had no links to keep. But once an event has a
	 * record, its changes as a draft are recorded too, or an occurrence they
	 * remove would seem removed earlier.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True for a published event, or one with a record.
	 */
	public static function applies_to( int $post_id ): bool {
		return in_array( get_post_status( $post_id ), Rules::PUBLISHED_STATUSES, true )
			|| array() !== self::entries( $post_id );
	}

	/**
	 * Keep the rules a schedule change just replaced, with the time of the change.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id  The event post ID.
	 * @param Rule[]          $previous The rules before the change.
	 * @param string|null     $from     The first local date the change applies to, or null for a whole schedule.
	 * @param Occurrence|null $through  The last occurrence `Aliases` compared, or null when it compared them all.
	 *
	 * @return bool False when the change can't be recorded.
	 */
	public static function record( int $post_id, array $previous, ?string $from, ?Occurrence $through ): bool {
		$date = null === $from ? null : Rules::parse_date( $from );
		// A rule that ended before the change lost nothing to it.
		$replaced = array_filter(
			$previous,
			static fn( Rule $rule ): bool => null === $date || null !== $rule->next_date( $date )
		);

		if ( ! $replaced || ! self::applies_to( $post_id ) ) {
			return true;
		}

		$entries   = self::entries( $post_id );
		$entries[] = array(
			'changed_at' => time(),
			'from'       => $from,
			'through'    => $through?->recurrence_id,
			'rules'      => array_values( array_map( static fn( Rule $rule ): array => $rule->to_meta(), $replaced ) ),
		);

		return false !== update_post_meta( $post_id, self::META_KEY, array_slice( $entries, -self::LIMIT ) );
	}

	/**
	 * When a schedule change removed the occurrence a key named.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The occurrence's key, or the date alone for any of that day's occurrences.
	 *
	 * @return int|null The time of the change, or null for an occurrence the event has or that can have moved, or
	 *                  without a record of one.
	 */
	public static function find( Event $event, string $key ): ?int {
		$day     = Permalink::day_of( $key );
		$changes = $day ? self::changes( (int) ( $event->post->ID ?? 0 ) ) : array();

		if ( ! $day || ! $changes ) {
			return null;
		}

		return self::removed_at( $event, $key, $changes )
			?? ( 8 === strlen( $key ) ? self::removed_on( $event, $day, $changes ) : null );
	}

	/**
	 * When one of the changes removed the occurrence with a key.
	 *
	 * @since TBD
	 *
	 * @param Event  $event   The event.
	 * @param string $key     The occurrence's key.
	 * @param array  $changes The schedule changes, latest first.
	 * @phpstan-param Change[] $changes
	 *
	 * @return int|null The time of the change, or null when none did.
	 */
	protected static function removed_at( Event $event, string $key, array $changes ): ?int {
		$post_id = (int) ( $event->post->ID ?? 0 );
		// By the ID the occurrence last had, since it can have moved on its own, or with an earlier change.
		$id = Permalink::owner( $post_id, $key ) ?? $key;
		$id = Aliases::get_instance()->follow( $post_id, $id ) ?? $id;

		// The key first, since an occurrence can have the date another one had moved to before.
		if ( Permalink::find( $event, $key ) || $event->occurrences()->find( $id ) ) {
			return null;
		}

		foreach ( $changes as $change ) {
			if ( substr( $id, 0, 8 ) >= $change['from'] && self::makes( $change['rules'], $id ) ) {
				// Past what `Aliases` compared, one that moved on its day has no alias, so it may not be removed.
				$is_compared = null === $change['through'] || $id <= $change['through'];

				return $is_compared || ! self::has_day( $event, substr( $id, 0, 8 ) ) ? $change['changed_at'] : null;
			}
		}

		return null;
	}

	/**
	 * When the changes removed the last of a day's timed occurrences.
	 *
	 * @since TBD
	 *
	 * @param Event             $event   The event.
	 * @param DateTimeImmutable $day     The day, at midnight UTC.
	 * @param array             $changes The schedule changes, latest first.
	 * @phpstan-param Change[] $changes
	 *
	 * @return int|null The time of the latest such change, or null when none did.
	 */
	protected static function removed_on( Event $event, DateTimeImmutable $day, array $changes ): ?int {
		$ids = array();

		foreach ( array_merge( ...array_column( $changes, 'rules' ) ) as $rule ) {
			// A day's local dates start within a day either side of it in UTC.
			$occurrences = $rule->starting(
				$day->modify( '-1 day' ),
				$day->modify( '+2 days' ),
				0,
				Event_Status::STATUS_SCHEDULED
			);

			// Each once, as many changes can have replaced rules that made it.
			foreach ( $occurrences as $occurrence ) {
				$ids[ $occurrence->recurrence_id ] = $occurrence->recurrence_id;
			}
		}

		$found = array();

		foreach ( $ids as $id ) {
			if ( str_starts_with( $id, $day->format( 'Ymd' ) . 'T' ) ) {
				$found[] = self::removed_at( $event, $id, $changes );
			}
		}

		$found = array_filter( $found );

		return $found ? max( $found ) : null;
	}

	/**
	 * Whether the event's schedule still has an occurrence on a day.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $day   The day, as `Ymd`.
	 *
	 * @return bool True when it does.
	 */
	protected static function has_day( Event $event, string $day ): bool {
		$date        = Permalink::day_of( $day );
		$occurrences = $date
			? $event->occurrences()->starting_in( $date->modify( '-1 day' ), $date->modify( '+2 days' ) )
			: array();

		foreach ( $occurrences as $occurrence ) {
			if ( str_starts_with( $occurrence->recurrence_id, $day ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether rules make an occurrence.
	 *
	 * @since TBD
	 *
	 * @param Rule[] $rules The rules.
	 * @param string $id    The occurrence's recurrence ID.
	 *
	 * @return bool True when one does.
	 */
	protected static function makes( array $rules, string $id ): bool {
		foreach ( $rules as $rule ) {
			if ( $rule->find( $id, 0, Event_Status::STATUS_SCHEDULED ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An event's recorded schedule changes, latest first, with their rules read once for a whole lookup.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array The changes, each with `from` as `Ymd`, or empty for a whole schedule.
	 * @phpstan-return list<Change>
	 */
	protected static function changes( int $post_id ): array {
		return array_map(
			static fn( array $entry ): array => array(
				'changed_at' => $entry['changed_at'],
				'from'       => str_replace( '-', '', (string) $entry['from'] ),
				'through'    => $entry['through'],
				'rules'      => array_values(
					array_filter( array_map( array( Rule::class, 'from_meta' ), $entry['rules'] ) )
				),
			),
			array_reverse( self::entries( $post_id ) )
		);
	}

	/**
	 * An event's recorded schedule changes as stored, oldest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array The changes, without any that isn't one, since meta can be written by an import.
	 * @phpstan-return list<Entry>
	 */
	protected static function entries( int $post_id ): array {
		$entries = get_post_meta( $post_id, self::META_KEY, true );

		return array_values(
			array_filter(
				is_array( $entries ) ? $entries : array(),
				static fn( mixed $entry ): bool => is_array( $entry )
					&& is_int( $entry['changed_at'] ?? null )
					&& array_key_exists( 'from', $entry )
					&& ( null === $entry['from'] || is_string( $entry['from'] ) )
					&& array_key_exists( 'through', $entry )
					&& ( null === $entry['through'] || is_string( $entry['through'] ) )
					&& is_array( $entry['rules'] ?? null )
			)
		);
	}
}
