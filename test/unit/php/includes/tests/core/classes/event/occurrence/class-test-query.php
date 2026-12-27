<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Query.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Query as Occurrence_Query;
use GatherPress\Tests\Base;

/**
 * Class Test_Query.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Query
 */
class Test_Query extends Base {

	/**
	 * The occurrence each row shows is picked in one pass over the index, not by a subquery run again for each.
	 *
	 * @since TBD
	 *
	 * @covers ::join_shown_occurrence
	 *
	 * @return void
	 */
	public function test_join_shown_occurrence_has_no_dependent_subquery(): void {
		global $wpdb;

		foreach ( array( 'upcoming', 'past', 'all', 'primary' ) as $type ) {
			$pieces = Occurrence_Query::join_shown_occurrence(
				array(
					'join'    => '',
					'fields'  => $wpdb->posts . '.ID',
					'orderby' => '',
				),
				$type,
				'datetime_end_gmt',
				'2026-06-01 00:00:00',
				'ASC'
			);

			// phpcs:ignore WordPress.DB -- Explaining the clauses under test.
			$plan = $wpdb->get_results( "EXPLAIN SELECT {$pieces['fields']} FROM {$wpdb->posts}{$pieces['join']}" );

			$this->assertNotEmpty( $plan, $type );
			$this->assertNotContains( 'DEPENDENT SUBQUERY', array_column( $plan, 'select_type' ), $type );
		}
	}

	/**
	 * A list other than every event, or one that already has an occurrence joined, gets no primary occurrence.
	 *
	 * One that does sorts by it, newest first when it has no order.
	 *
	 * @since TBD
	 *
	 * @covers ::join_primary_occurrence
	 *
	 * @return void
	 */
	public function test_join_primary_occurrence(): void {
		global $wpdb;

		$pieces = array( 'join' => '' );
		$joined = array( 'join' => ' JOIN x AS `' . Occurrence_Index::SHOWN_ALIAS . '`' );

		$this->assertSame(
			$pieces,
			Occurrence_Query::join_primary_occurrence( $pieces, 'upcoming', true, 'ASC' ),
			'Upcoming.'
		);
		$this->assertSame(
			$joined,
			Occurrence_Query::join_primary_occurrence( $joined, 'all', true, 'ASC' ),
			'Already joined.'
		);
		$this->assertSame(
			$pieces,
			Occurrence_Query::join_primary_occurrence( $pieces, 'all', false, 'ASC' ),
			'No index.'
		);

		$primary = Occurrence_Query::join_primary_occurrence(
			array(
				'join'    => '',
				'fields'  => '',
				'orderby' => esc_sql( Event::table() ) . '.datetime_start_gmt ASC',
			),
			'all',
			true,
			null
		);

		$this->assertSame(
			Occurrence_Index::SHOWN_ALIAS . '.datetime_start_gmt DESC, ' . $wpdb->posts . '.ID DESC',
			$primary['orderby'],
			'An order that is not a string sorts newest first.'
		);
	}
}
