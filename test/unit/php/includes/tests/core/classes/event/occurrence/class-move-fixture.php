<?php
/**
 * A repeating event whose occurrences tests move on their own.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides;
use WP_Post;

/**
 * Trait Move_Fixture.
 *
 * @since TBD
 */
trait Move_Fixture {

	/**
	 * A published event repeating every Monday from 7:00 pm to 8:00 pm UTC, from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $row Optional. Changes to its rule.
	 *
	 * @return int The post ID.
	 */
	protected function mondays( array $row = array() ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Weekly Huddle',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array_merge(
					array(
						'starts_on' => '2099-01-05',
						'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
					$row
				),
			)
		);

		return $post_id;
	}

	/**
	 * Move an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event post ID.
	 * @param string      $recurrence_id The occurrence's recurrence ID.
	 * @param string|null $start         The new local start, or null to put it back.
	 * @param string      $end           The new local end.
	 *
	 * @return WP_Post Its override.
	 */
	protected function move( int $post_id, string $recurrence_id, ?string $start, string $end = '' ): WP_Post {
		$override_id = Overrides::get_instance()->save( $post_id, $recurrence_id );

		$this->assertIsInt( $override_id );
		$this->assertTrue(
			( new Move( get_post( $override_id ) ) )->set(
				null === $start ? null : array(
					'start' => $start,
					'end'   => $end,
				)
			),
			'The occurrence moved.'
		);

		return get_post( $override_id );
	}

	/**
	 * Give an occurrence dates without the checks of a move, as an import can.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param string $start         The local start.
	 * @param string $end           The local end.
	 *
	 * @return WP_Post Its override.
	 */
	protected function import_dates( int $post_id, string $recurrence_id, string $start, string $end ): WP_Post {
		$override = get_post( Overrides::get_instance()->save( $post_id, $recurrence_id ) );

		update_post_meta(
			$override->ID,
			Move::META_KEY,
			array(
				'start' => $start,
				'end'   => $end,
			)
		);

		return $override;
	}

	/**
	 * Each occurrence's recurrence ID and local start, in the order given.
	 *
	 * @since TBD
	 *
	 * @param array<Occurrence|null> $occurrences The occurrences.
	 *
	 * @return array<int, string> Such as `20990105T190000 2099-01-06 19:00`.
	 */
	protected function starts( array $occurrences ): array {
		return array_map(
			static fn( ?Occurrence $occurrence ): string => $occurrence
				? $occurrence->recurrence_id . ' ' . $occurrence->start->format( 'Y-m-d H:i' )
				: '',
			array_values( $occurrences )
		);
	}
}
