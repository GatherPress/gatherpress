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
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Traits\Singleton;

/**
 * Tells when a schedule change removed an occurrence, so an old link to it can say so.
 *
 * Each change to a published series is kept with its time and the rules it
 * replaced, not with a list of the occurrences it removed, since a series
 * without an end loses more than a list can hold. An occurrence the event
 * no longer has was removed by the latest change whose replaced rules made it.
 * `Aliases` records the occurrences a change moved, which aren't removed.
 *
 * @since TBD
 *
 * @phpstan-type Entry array{changed_at: int, from: string|null, rules: array<int, mixed>}
 */
final class Removals {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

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
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Follow schedule changes.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'gatherpress_event_rules_written', array( $this, 'record' ), 10, 4 );
	}

	/**
	 * Keep the rules a schedule change just replaced, with the time of the change.
	 *
	 * Hooked to `gatherpress_event_rules_written`. Part of the write, so a
	 * change that can't be recorded is undone. A draft's occurrences had no links
	 * to keep. But once an event has a record, its changes as a draft are
	 * recorded too, or an occurrence they remove would seem removed earlier.
	 *
	 * @since TBD
	 *
	 * @param mixed       $carried  True so far, or why something couldn't follow.
	 * @param int         $post_id  The event post ID.
	 * @param Rule[]      $previous The rules before the change.
	 * @param string|null $from     The first local date the change applies to, or null for a whole schedule.
	 *
	 * @return mixed What was given, or false when the change can't be recorded.
	 */
	public function record( mixed $carried, int $post_id, array $previous, ?string $from ): mixed {
		if ( false === $carried || is_wp_error( $carried ) ) {
			return $carried;
		}

		$entries = $this->entries( $post_id );
		$date    = null === $from ? null : Rules::parse_date( $from );
		// A rule that ended before the change lost nothing to it.
		$replaced = array_filter(
			$previous,
			static fn( Rule $rule ): bool => null === $date || null !== $rule->next_date( $date )
		);

		if (
			! $replaced
			|| ( ! $entries && ! in_array( get_post_status( $post_id ), Rules::PUBLISHED_STATUSES, true ) )
		) {
			return $carried;
		}

		$entries[] = array(
			'changed_at' => time(),
			'from'       => $from,
			'rules'      => array_values( array_map( static fn( Rule $rule ): array => $rule->to_meta(), $replaced ) ),
		);

		$saved = update_post_meta( $post_id, self::META_KEY, array_slice( $entries, -self::LIMIT ) );

		return false === $saved ? false : $carried;
	}

	/**
	 * When a schedule change removed the occurrence a key named.
	 *
	 * Not when its day got a new occurrence instead, since that can be the same one at a
	 * new time. `Aliases` doesn't record every such move, such as one years ahead.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The occurrence's key, or the date alone for any of that day's occurrences.
	 *
	 * @return int|null The time of the change, or null for an occurrence the event has or that can have moved, or
	 *                  without a record of one.
	 */
	public function find( Event $event, string $key ): ?int {
		$post_id = (int) ( $event->post->ID ?? 0 );
		$entries = array_reverse( $this->entries( $post_id ) );
		$day     = Permalink::day_of( $key );

		if ( ! $entries || ! $day ) {
			return null;
		}

		// By the ID the occurrence last had, since it can have moved on its own, or with an earlier change.
		$id = Permalink::owner( $post_id, $key ) ?? $key;
		$id = Aliases::get_instance()->follow( $post_id, $id ) ?? $id;

		if ( $event->occurrences()->find( $id ) ) {
			return null;
		}

		foreach ( $entries as $entry ) {
			if ( $this->has( $entry, $id ) ) {
				return $this->gained( $event, $entry, substr( $id, 0, 8 ) ) ? null : $entry['changed_at'];
			}
		}

		return 8 === strlen( $key ) ? $this->find_on( $event, $day, $entries ) : null;
	}

	/**
	 * When a schedule change removed one of a day's timed occurrences.
	 *
	 * @since TBD
	 *
	 * @param Event             $event   The event.
	 * @param DateTimeImmutable $day     The day, at midnight UTC.
	 * @param array             $entries The schedule changes, latest first.
	 * @phpstan-param Entry[] $entries
	 *
	 * @return int|null The time of the latest such change, or null when none did.
	 */
	protected function find_on( Event $event, DateTimeImmutable $day, array $entries ): ?int {
		$found = array();

		foreach ( $entries as $entry ) {
			foreach ( $this->rules( $entry ) as $rule ) {
				// A day's local dates start within a day either side of it in UTC.
				$occurrences = $rule->starting(
					$day->modify( '-1 day' ),
					$day->modify( '+2 days' ),
					(int) ( $event->post->ID ?? 0 ),
					Event_Status::STATUS_SCHEDULED
				);

				foreach ( $occurrences as $occurrence ) {
					$id = $occurrence->recurrence_id;

					// Once each, as many changes can have replaced rules that made it.
					if ( str_starts_with( $id, $day->format( 'Ymd' ) . 'T' ) && ! array_key_exists( $id, $found ) ) {
						$found[ $id ] = $this->find( $event, $id );
					}
				}
			}
		}

		$found = array_filter( $found );

		return $found ? max( $found ) : null;
	}

	/**
	 * Whether a day has an occurrence that the rules a change replaced didn't make.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param array  $entry The schedule change.
	 * @param string $day   The day, as `Ymd`.
	 * @phpstan-param Entry $entry
	 *
	 * @return bool True when it does.
	 */
	protected function gained( Event $event, array $entry, string $day ): bool {
		$date        = new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) );
		$occurrences = $event->occurrences()->starting_in( $date->modify( '-1 day' ), $date->modify( '+2 days' ) );

		foreach ( $occurrences as $occurrence ) {
			$id = $occurrence->recurrence_id;

			if ( str_starts_with( $id, $day ) && ! $this->has( $entry, $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the rules a change replaced made an occurrence, on a day the change applied to.
	 *
	 * @since TBD
	 *
	 * @param array  $entry The schedule change.
	 * @param string $id    The occurrence's recurrence ID.
	 * @phpstan-param Entry $entry
	 *
	 * @return bool True when they did.
	 */
	protected function has( array $entry, string $id ): bool {
		if ( substr( $id, 0, 8 ) < str_replace( '-', '', (string) $entry['from'] ) ) {
			return false;
		}

		foreach ( $this->rules( $entry ) as $rule ) {
			if ( $rule->find( $id, 0, Event_Status::STATUS_SCHEDULED ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The rules a change replaced.
	 *
	 * @since TBD
	 *
	 * @param array $entry The schedule change.
	 * @phpstan-param Entry $entry
	 *
	 * @return Rule[] The rules, without any that can't be read.
	 */
	protected function rules( array $entry ): array {
		return array_filter( array_map( array( Rule::class, 'from_meta' ), $entry['rules'] ) );
	}

	/**
	 * An event's recorded schedule changes, oldest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array The changes, without any that isn't one, since meta can be written by an import.
	 * @phpstan-return list<Entry>
	 */
	protected function entries( int $post_id ): array {
		$entries = get_post_meta( $post_id, self::META_KEY, true );

		return array_values(
			array_filter(
				is_array( $entries ) ? $entries : array(),
				static fn( mixed $entry ): bool => is_array( $entry )
					&& is_int( $entry['changed_at'] ?? null )
					&& ( null === ( $entry['from'] ?? null ) || is_string( $entry['from'] ) )
					&& array_key_exists( 'from', $entry )
					&& is_array( $entry['rules'] ?? null )
			)
		);
	}
}
