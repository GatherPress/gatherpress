<?php
/**
 * Unit tests for the user preference uninstall task.
 *
 * @package GatherPress\Core\Uninstall
 * @since 0.36.0
 */

namespace GatherPress\Tests\Core\Uninstall;

use GatherPress\Core\Calendar\External\Feed_Token;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Uninstall\Preferences;
use GatherPress\Core\Uninstall\Users;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Users.
 *
 * @coversDefaultClass \GatherPress\Core\Uninstall\Users
 */
class Test_Users extends Base {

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

		$this->reset_uninstall_preferences();
	}

	/**
	 * Clean up after each test.
	 *
	 * @since 0.36.0
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$this->reset_uninstall_preferences();

		parent::tearDown();
	}

	/**
	 * Create a user carrying every preference the plugin writes.
	 *
	 * @since 0.36.0
	 *
	 * @return int The user ID.
	 */
	protected function make_user(): int {
		$user_id = (int) self::factory()->user->create();

		foreach ( Users::meta_keys() as $meta_key ) {
			update_user_meta( $user_id, $meta_key, 'stored' );
		}

		update_user_meta( $user_id, 'managegatherpress_rsvpcolumnshidden', array( 'guests' ) );
		update_user_meta( $user_id, 'nickname', 'keep me' );

		return $user_id;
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
			( new Users() )->applies(),
			'Removing what people chose for themselves must wait for an explicit opt-in.'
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
		$this->arm_uninstall( Preferences::TASK_USERS );

		$this->assertTrue( ( new Users() )->applies(), 'The opt-in turns the task on.' );
	}

	/**
	 * The task reports that it writes past the object cache.
	 *
	 * @covers ::invalidates_cache
	 *
	 * @return void
	 */
	public function test_invalidates_cache(): void {
		$this->assertTrue(
			( new Users() )->invalidates_cache(),
			'A task that deletes rows with SQL has to tell the registry to flush.'
		);
	}

	/**
	 * Every key the plugin writes against a user is listed.
	 *
	 * @covers ::meta_keys
	 *
	 * @return void
	 */
	public function test_lists_every_meta_key_the_plugin_writes(): void {
		$this->assertSame(
			array(
				'gatherpress_timezone',
				'gatherpress_time_format',
				'gatherpress_event_updates_opt_in',
				'gatherpress_event_reminders_opt_in',
				sprintf( '%s_per_page', Rsvp::COMMENT_TYPE ),
				Feed_Token::VERSION_META,
			),
			Users::meta_keys(),
			'A key left off this list survives the uninstall with no way to reach it.'
		);
	}

	/**
	 * When the token secret can't be removed, the token versions stay, so a
	 * reinstall can't bring replaced feed addresses back.
	 *
	 * @since TBD
	 *
	 * @covers ::uninstall_network
	 *
	 * @return void
	 */
	public function test_keeps_token_versions_when_the_secret_stays(): void {
		global $wpdb;

		$this->arm_uninstall( Preferences::TASK_USERS );

		$user_id = $this->make_user();
		$stuck   = static function (): string {
			return 'stuck';
		};

		$warnings = array();

		add_filter( 'pre_site_option_' . Feed_Token::SECRET_OPTION, $stuck );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Records the warning the task raises.
		set_error_handler(
			static function ( int $errno, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;

				return true;
			},
			E_USER_WARNING
		);

		try {
			( new Users() )->run();
		} finally {
			restore_error_handler();
			remove_filter( 'pre_site_option_' . Feed_Token::SECRET_OPTION, $stuck );
		}

		// wp_trigger_error() reports only under WP_DEBUG.
		if ( WP_DEBUG ) {
			$this->assertCount( 1, $warnings, 'The kept versions should be reported.' );
			$this->assertStringContainsString( 'token versions were kept', $warnings[0] );
		} else {
			$this->assertSame( array(), $warnings, 'Without WP_DEBUG nothing is raised.' );
		}

		$count = static function ( string $meta_key ) use ( $wpdb, $user_id ): int {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
					$user_id,
					$meta_key
				)
			);
		};

		$this->assertSame( 1, $count( Feed_Token::VERSION_META ), 'The token version should stay.' );
		$this->assertSame( 0, $count( 'gatherpress_timezone' ), 'The other preferences should still go.' );
	}

	/**
	 * On a multi-network install, every network's token secret goes before the
	 * shared token versions do.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::uninstall_network
	 *
	 * @return void
	 */
	public function test_removes_every_networks_secret(): void {
		global $wpdb;

		$user_id = $this->make_user();
		$other   = $this->factory()->network->create();

		update_network_option( get_current_network_id(), Feed_Token::SECRET_OPTION, 'main' );
		update_network_option( $other, Feed_Token::SECRET_OPTION, 'other' );

		Utility::invoke_hidden_method( new Users(), 'uninstall_network' );

		$this->assertFalse( get_network_option( get_current_network_id(), Feed_Token::SECRET_OPTION ) );
		$this->assertFalse(
			get_network_option( $other, Feed_Token::SECRET_OPTION ),
			'Another network\'s secret should go too.'
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows.
		$rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
				$user_id,
				Feed_Token::VERSION_META
			)
		);

		$this->assertSame( 0, $rows, 'With every secret gone, the versions go.' );
	}

	/**
	 * Preferences survive when the task was never opted in to.
	 *
	 * @covers ::applies
	 * @covers ::uninstall_network
	 *
	 * @return void
	 */
	public function test_leaves_preferences_alone_without_opt_in(): void {
		$user_id = $this->make_user();

		( new Users() )->run();

		$this->assertSame(
			'stored',
			get_user_meta( $user_id, 'gatherpress_timezone', true ),
			'A task that was never opted in to must remove nothing.'
		);
	}

	/**
	 * Every plugin key goes, and nothing else does.
	 *
	 * @covers ::uninstall_network
	 *
	 * @return void
	 */
	public function test_removes_the_plugin_keys_only(): void {
		$this->arm_uninstall( Preferences::TASK_USERS );

		$user_id = $this->make_user();

		update_site_option( Feed_Token::SECRET_OPTION, 'stored' );

		( new Users() )->run();

		$this->assertFalse(
			get_site_option( Feed_Token::SECRET_OPTION ),
			'The token secret goes with the versions, so replaced addresses stay dead.'
		);

		// Assert against the rows, not through get_user_meta(): the task
		// deletes with SQL, so the object cache still holds the meta until
		// Setup::run() flushes it at the end of a real uninstall.
		global $wpdb;

		foreach ( Users::meta_keys() as $meta_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
			$rows = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
					$user_id,
					$meta_key
				)
			);

			$this->assertSame( 0, $rows, sprintf( 'The %s preference is removed.', $meta_key ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		$hidden_rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
				$user_id,
				'managegatherpress_rsvpcolumnshidden'
			)
		);

		$this->assertSame(
			0,
			$hidden_rows,
			'The hidden-columns key names a screen that never registers here, so it is matched by shape.'
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying the row survived.
		$other_rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
				$user_id,
				'nickname'
			)
		);

		$this->assertSame( 1, $other_rows, 'Meta that is not the plugin\'s must survive.' );
	}

	/**
	 * The per-site pass does nothing, because the rows are network-wide.
	 *
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_per_site_pass_removes_nothing(): void {
		$user_id = $this->make_user();

		Utility::invoke_hidden_method( new Users(), 'uninstall_site' );

		$this->assertSame(
			'stored',
			get_user_meta( $user_id, 'gatherpress_timezone', true ),
			'usermeta is one shared table, so the work belongs to the network pass.'
		);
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
			Preferences::TASK_USERS,
			Utility::invoke_hidden_method( new Users(), 'preference' ),
			'The task reads the opt-in for user preferences and nothing else.'
		);
	}
}
