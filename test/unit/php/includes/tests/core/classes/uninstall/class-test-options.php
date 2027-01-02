<?php
/**
 * Unit tests for the option-removal uninstall task.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Uninstall;

use GatherPress\Core\Calendar\External\Cache;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Index_Retries;
use GatherPress\Core\Event\Scheduler;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Core\Settings;
use GatherPress\Core\Settings\Network;
use GatherPress\Core\Uninstall\Options;
use GatherPress\Core\Uninstall\Preferences;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Options.
 *
 * @coversDefaultClass \GatherPress\Core\Uninstall\Options
 */
class Test_Options extends Base {

	/**
	 * Arms and resets the uninstall opt-ins.
	 */
	use Preferences_Fixture;

	/**
	 * Reset the opt-in map between tests.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$this->reset_preferences();
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->reset_preferences();

		parent::tearDown();
	}

	/**
	 * Forget any stored opt-in.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	protected function reset_preferences(): void {
		$this->reset_uninstall_preferences();
	}

	/**
	 * The task stays off until it is opted in to.
	 *
	 * @covers ::applies
	 *
	 * @return void
	 */
	public function test_does_not_apply_by_default(): void {
		$this->assertFalse(
			( new Options() )->applies(),
			'Removing settings must wait for an explicit opt-in.'
		);
	}

	/**
	 * The task applies once its preference is on.
	 *
	 * @covers ::applies
	 *
	 * @return void
	 */
	public function test_applies_when_opted_in(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		$this->assertTrue( ( new Options() )->applies(), 'The opt-in turns the task on.' );
	}

	/**
	 * Settings survive when the task was never opted in to.
	 *
	 * @covers ::applies
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_options_alone_without_opt_in(): void {
		update_option( Settings::OPTION_NAME, array( 'keep' => 'me' ) );

		( new Options() )->run();

		$this->assertSame(
			array( 'keep' => 'me' ),
			get_option( Settings::OPTION_NAME ),
			'A task that was never opted in to must remove nothing.'
		);
	}

	/**
	 * The settings and the version marker go.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_settings_and_version(): void {
		update_option( Settings::OPTION_NAME, array( 'some' => 'value' ) );
		update_option( Options::VERSION_OPTION, '0.36.0' );

		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		( new Options() )->run();

		$this->assertFalse(
			get_option( Settings::OPTION_NAME ),
			'The settings option is removed.'
		);
		$this->assertFalse(
			get_option( Options::VERSION_OPTION ),
			'The version marker is removed.'
		);
	}

	/**
	 * The calendar cache stamp goes with the rest of the options.
	 *
	 * Found by uninstalling a real site: the task deleted the settings and
	 * the version marker and left this one behind, because the list of
	 * option names was written by hand.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_the_calendar_cache_stamp(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		update_option( Cache::LAST_MODIFIED_OPTION, '2026-09-07 12:00:00' );

		( new Options() )->run();

		$this->assertFalse(
			get_option( Cache::LAST_MODIFIED_OPTION ),
			'The calendar last-modified stamp is removed.'
		);
	}

	/**
	 * The tracked upcoming event IDs go with the rest of the options.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_the_tracked_upcoming_events(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		update_option( Scheduler::OPTION_NAME, array( 'gatherpress_event' => array( 1 ) ) );
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		update_option( Occurrence_Index::LOCK_OPTION, '1', false );
		update_option( Occurrence_Index::STALE_OPTION, '1', false );
		update_option( 'gatherpress_occurrence_index_build_cursor', '0', false );
		update_option( 'gatherpress_occurrence_index_extend_state', array( 'after' => 1 ), true );
		Index_Retries::add( 1, false );

		( new Options() )->run();

		$this->assertFalse(
			get_option( Occurrence_Index::SCHEMA_OPTION ),
			'The occurrence index schema option is removed.'
		);
		$this->assertFalse( get_option( Occurrence_Index::LOCK_OPTION ), 'The occurrence index lock is removed.' );
		$this->assertFalse(
			get_option( Occurrence_Index::STALE_OPTION ),
			'The occurrence index stale flag is removed.'
		);
		$this->assertFalse(
			get_option( 'gatherpress_occurrence_index_build_cursor' ),
			'The occurrence index build cursor is removed.'
		);
		$this->assertFalse(
			get_option( 'gatherpress_occurrence_index_extend_state' ),
			'The daily run note is removed.'
		);
		$this->assertFalse( get_option( Index_Retries::OPTION_PREFIX . '1' ), 'The events to retry are removed.' );

		$this->assertFalse(
			get_option( Scheduler::OPTION_NAME ),
			'The tracked upcoming event IDs are removed.'
		);
	}

	/**
	 * The hash of the rules the saved rewrite rules were built with goes with the rest of the options.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_the_rewrite_rules_hash(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		update_option( Rewrite_Rules::HASH_OPTION, 'hash', true );

		( new Options() )->run();

		$this->assertFalse( get_option( Rewrite_Rules::HASH_OPTION ), 'The rewrite rules hash is removed.' );
	}

	/**
	 * The network settings go in the network pass.
	 *
	 * Multisite-only on purpose. On a single site `delete_site_option()`
	 * falls through to `delete_option()` on the same row, so a single-site
	 * run of this test passes whichever of the two the task calls and
	 * proves nothing about the network scope.
	 *
	 * @covers ::uninstall_network
	 * @group multisite
	 *
	 * @return void
	 */
	public function test_removes_the_network_settings(): void {
		update_site_option( Network::OPTION_NAME, array( 'some' => 'value' ) );

		// The network options belong to no single site, so the network's own
		// answer is what governs them.
		$this->arm_uninstall_for_network( Preferences::TASK_OPTIONS );

		( new Options() )->run();

		$this->assertFalse(
			get_site_option( Network::OPTION_NAME ),
			'The network settings option is removed.'
		);
	}

	/**
	 * The choices made on the Uninstall screen go with the settings.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_removes_its_own_opt_ins(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		$this->assertArrayHasKey(
			Preferences::option_key( Preferences::TASK_OPTIONS ),
			(array) get_option( Settings::OPTION_NAME ),
			'Pre-condition: the opt-in is stored with the rest of the settings.'
		);

		( new Options() )->run();

		$this->assertFalse(
			get_option( Settings::OPTION_NAME ),
			'The opt-ins live in the settings, so removing the settings takes them too.'
		);
	}

	/**
	 * Another plugin's options are untouched.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_leaves_other_options_alone(): void {
		$this->arm_uninstall( Preferences::TASK_OPTIONS );

		update_option( 'some_other_plugin_option', 'intact' );

		( new Options() )->run();

		$this->assertSame(
			'intact',
			get_option( 'some_other_plugin_option' ),
			'Only the plugin\'s own options are removed.'
		);

		delete_option( 'some_other_plugin_option' );
	}

	/**
	 * The task names the preference that gates it.
	 *
	 * Invoked directly as well as through `applies()`, because xdebug does
	 * not trace a protected method called from the parent class.
	 *
	 * @covers ::preference
	 *
	 * @return void
	 */
	public function test_preference_names_its_task(): void {
		$this->assertSame(
			Preferences::TASK_OPTIONS,
			Utility::invoke_hidden_method( new Options(), 'preference' ),
			'The task reads the opt-in for options and nothing else.'
		);
	}
}
