<?php
/**
 * The schedules an event had before its current one.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Repeat;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;

/**
 * Class History.
 *
 * Reads an event's rules as the schedules an organizer gave it, one after
 * another, so the editor can list those before the current one.
 *
 * @since TBD
 */
final class History {

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param Planner $planner Tells which rules have ended, and which carry on the one before.
	 */
	public function __construct( protected readonly Planner $planner ) {}

	/**
	 * The schedules an event had before the one the editor shows as its current one, the newest first.
	 *
	 * Rules that carry on one another are one schedule to an organizer, so
	 * they come together, and those the current schedule carries on belong to
	 * it. Once every rule has ended, the last schedule is the current one.
	 *
	 * @since TBD
	 *
	 * @param Event $event The event.
	 *
	 * @return array<int, non-empty-array<int, Rule>> Each schedule's rules, in start order.
	 */
	public function earlier( Event $event ): array {
		$groups    = $this->planner->grouped( $event );
		$schedules = array();
		$before    = null;

		foreach ( array_merge( $groups['ended'], array_slice( $groups['live'], 0, 1 ) ) as $rule ) {
			// The first rule has none before it to carry on, so it always starts a schedule.
			if ( $this->planner->carries_on( $before, $rule ) ) {
				$schedules[ count( $schedules ) - 1 ][] = $rule;
			} else {
				$schedules[] = array( $rule );
			}

			$before = $rule;
		}

		// The last one is the current schedule.
		return array_reverse( array_slice( $schedules, 0, -1 ) );
	}
}
