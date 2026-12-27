<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Removed_Notice.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Occurrence\Occurrence;
use GatherPress\Core\Event\Occurrence\Removed_Notice;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Removed_Notice. `Test_Pages` covers the notice on the pages old links lead to.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Removed_Notice
 */
class Test_Removed_Notice extends Base {

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Removed_Notice::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'the_content',
					'priority' => 10,
					'callback' => array( $instance, 'add_notice' ),
				),
			),
			$instance
		);
	}

	/**
	 * What the notice says with and without a record of the change, and with the time.
	 *
	 * @since TBD
	 *
	 * @covers ::text
	 *
	 * @return void
	 */
	public function test_text(): void {
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		// The day of the change is the site's.
		update_option( 'timezone_string', 'America/New_York' );

		$changed_at = (int) strtotime( '2026-11-09 02:00:00 UTC' );
		$text       = static fn( ?int $removed, bool $has_time = false ): string => Utility::invoke_hidden_method(
			Removed_Notice::get_instance(),
			'text',
			array( 0, '20990126T190000', $removed, $has_time )
		);

		$this->assertSame( 'January 26, 2099 is no longer on the schedule.', $text( null ) );
		$this->assertSame(
			'January 26, 2099 was removed when the schedule changed on November 8, 2026.',
			$text( $changed_at )
		);
		$this->assertSame(
			'January 26, 2099 7:00 pm was removed when the schedule changed on November 8, 2026.',
			$text( $changed_at, true )
		);

		// On the page of a later occurrence, which is the next.
		$start = new DateTimeImmutable( '2099-02-02 19:00:00', new DateTimeZone( 'UTC' ) );
		$later = new Occurrence( 5, '20990202T190000', $start, $start->modify( '+1 hour' ) );
		$next  = static fn( ?int $removed ): string => Current::get_instance()->with(
			5,
			$later,
			static fn(): string => Utility::invoke_hidden_method(
				Removed_Notice::get_instance(),
				'text',
				array( 5, '20990126T190000', $removed, false )
			)
		);

		$this->assertSame(
			'January 26, 2099 is no longer on the schedule. This is the next occurrence.',
			$next( null )
		);
		$this->assertSame(
			'January 26, 2099 was removed when the schedule changed on November 8, 2026. This is the next occurrence.',
			$next( $changed_at )
		);
	}
}
