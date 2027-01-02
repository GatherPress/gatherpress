<?php
/**
 * Test class for Rewrite_Rules.
 *
 * @package GatherPress\Tests\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Rewrite_Rules.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Rewrite_Rules
 */
class Test_Rewrite_Rules extends Base {

	/**
	 * Start each test with no tracked rules.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', array() );
	}

	/**
	 * Put back plain permalinks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Rewrite_Rules::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'wp_loaded',
				'priority' => 10,
				'callback' => array( $instance, 'maybe_flush' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * A tracked rule is kept by its regex, so tracking it again replaces it.
	 *
	 * @since TBD
	 *
	 * @covers ::track
	 *
	 * @return void
	 */
	public function test_track(): void {
		$instance = Rewrite_Rules::get_instance();

		$instance->track( 'a/?$', 'index.php?a=1' );
		$instance->track( 'b/?$', 'index.php?b=1' );
		$instance->track( 'a/?$', 'index.php?a=2' );

		$this->assertSame(
			array(
				'a/?$' => 'index.php?a=2',
				'b/?$' => 'index.php?b=1',
			),
			Utility::get_hidden_property( $instance, 'rules' )
		);
	}

	/**
	 * The saved rules are deleted when GatherPress's rules change, and only then.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_flush
	 *
	 * @return void
	 */
	public function test_maybe_flush(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$instance = Rewrite_Rules::get_instance();

		$instance->track( 'a/?$', 'index.php?a=1' );
		update_option( 'rewrite_rules', array( 'saved' => 'rules' ) );
		delete_option( Rewrite_Rules::HASH_OPTION );
		$instance->maybe_flush();

		$this->assertFalse( get_option( 'rewrite_rules' ), 'Without a stored hash, the saved rules are deleted.' );
		$this->assertSame(
			md5( (string) wp_json_encode( array( 'a/?$' => 'index.php?a=1' ) ) ),
			get_option( Rewrite_Rules::HASH_OPTION ),
			'The new hash is stored.'
		);

		update_option( 'rewrite_rules', array( 'saved' => 'rules' ) );
		$instance->maybe_flush();

		$this->assertSame(
			array( 'saved' => 'rules' ),
			get_option( 'rewrite_rules' ),
			'With the same rules, the saved rules stay.'
		);

		$instance->track( 'a/?$', 'index.php?a=2' );
		$instance->maybe_flush();

		$this->assertFalse( get_option( 'rewrite_rules' ), 'When a rule changes, the saved rules are deleted.' );
	}

	/**
	 * With plain permalinks, switching between admin and the front end writes nothing.
	 *
	 * WordPress fills in a post type's `rewrite` only in admin then, so a post type registered with
	 * `'rewrite' => true` has occurrence rules in admin and none on the front end.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_flush
	 *
	 * @return void
	 */
	public function test_plain_permalinks_are_left_alone(): void {
		$this->set_permalink_structure( '' );

		$writes  = 0;
		$count   = static function () use ( &$writes ): void {
			++$writes;
		};
		$request = static function ( string $screen ): void {
			set_current_screen( $screen );
			// A post type that adds event support without its own rewrite settings, as a companion plugin can.
			register_post_type(
				'gatherpress_rr_pt',
				array(
					'public'   => true,
					'rewrite'  => true,
					'supports' => array( Event::SUPPORT ),
				)
			);
			Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', array() );
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			Rewrite_Rules::get_instance()->maybe_flush();
		};

		try {
			$request( 'front' );

			add_action( 'add_option_' . Rewrite_Rules::HASH_OPTION, $count );
			add_action( 'update_option_' . Rewrite_Rules::HASH_OPTION, $count );
			add_action( 'delete_option_rewrite_rules', $count );

			foreach ( array( 'dashboard', 'front', 'dashboard' ) as $screen ) {
				$request( $screen );
			}
		} finally {
			set_current_screen( 'front' );
			unregister_post_type( 'gatherpress_rr_pt' );
		}

		$this->assertSame( 0, $writes, 'Neither the hash nor the saved rules are written.' );
	}

	/**
	 * When the saved rules can't be deleted, the hash isn't saved, so the next request tries again.
	 *
	 * The failed delete still marks the option as missing in the options cache, as a persistent
	 * object cache would carry into the next request, so the retry can't go by `get_option()`.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_flush
	 * @covers ::rules_saved
	 *
	 * @return void
	 */
	public function test_a_failed_delete_is_tried_again(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$instance = Rewrite_Rules::get_instance();
		$block    = static function ( string $query ): string {
			return str_starts_with( $query, 'DELETE' ) && str_contains( $query, "'rewrite_rules'" ) ? '' : $query;
		};
		$saved    = static function () use ( $instance ): bool {
			return Utility::invoke_hidden_method( $instance, 'rules_saved' );
		};

		$instance->track( 'a/?$', 'index.php?a=1' );
		update_option( 'rewrite_rules', array( 'saved' => 'rules' ) );
		delete_option( Rewrite_Rules::HASH_OPTION );

		add_filter( 'query', $block );
		$instance->maybe_flush();
		remove_filter( 'query', $block );

		$this->assertFalse( get_option( Rewrite_Rules::HASH_OPTION ), 'The hash is not saved.' );
		$this->assertFalse( get_option( 'rewrite_rules' ), 'The options cache says the saved rules are gone.' );
		$this->assertTrue( $saved(), 'But the database still has them.' );

		$instance->maybe_flush();

		$this->assertFalse( $saved(), 'The next try deletes them from the database.' );
		$this->assertIsString( get_option( Rewrite_Rules::HASH_OPTION ), 'And saves the hash.' );
	}

	/**
	 * When GatherPress's rules change and no rules are saved, the hash is saved.
	 *
	 * @since TBD
	 *
	 * @covers ::maybe_flush
	 * @covers ::rules_saved
	 *
	 * @return void
	 */
	public function test_a_change_with_no_saved_rules_saves_the_hash(): void {
		$this->set_permalink_structure( '/%postname%/' );

		$instance = Rewrite_Rules::get_instance();

		$instance->track( 'a/?$', 'index.php?a=1' );
		delete_option( 'rewrite_rules' );
		delete_option( Rewrite_Rules::HASH_OPTION );
		$instance->maybe_flush();

		$this->assertSame(
			md5( (string) wp_json_encode( array( 'a/?$' => 'index.php?a=1' ) ) ),
			get_option( Rewrite_Rules::HASH_OPTION )
		);
	}

	/**
	 * The database is asked directly whether rules are saved, past the options cache.
	 *
	 * @since TBD
	 *
	 * @covers ::rules_saved
	 *
	 * @return void
	 */
	public function test_rules_saved(): void {
		$instance = Rewrite_Rules::get_instance();

		update_option( 'rewrite_rules', array( 'saved' => 'rules' ) );
		$this->assertTrue( Utility::invoke_hidden_method( $instance, 'rules_saved' ), 'A saved row is found.' );

		delete_option( 'rewrite_rules' );
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'rules_saved' ), 'No row, none found.' );
	}

	/**
	 * A plugin that renames GatherPress's rules before they are saved has them rebuilt once, not on every request.
	 *
	 * @since TBD
	 *
	 * @see https://github.com/GatherPress/gatherpress/issues/3216
	 *
	 * @covers ::maybe_flush
	 *
	 * @return void
	 */
	public function test_renamed_rules_are_not_rebuilt_on_every_request(): void {
		global $wp_rewrite;

		$this->set_permalink_structure( '/%postname%/' );

		$deletes = 0;
		$count   = static function () use ( &$deletes ): void {
			++$deletes;
		};
		$prefix  = static function ( array $rules ): array {
			$renamed = array();

			// Like a language plugin, prefix every rule, so none of GatherPress's is saved as it was added.
			foreach ( $rules as $regex => $query ) {
				$renamed[ 'en/' . $regex ] = $query;
			}

			return $renamed;
		};

		// The renamed rules are saved before the first request, as on a site that already has the other plugin.
		add_filter( 'rewrite_rules_array', $prefix );
		delete_option( 'rewrite_rules' );
		$wp_rewrite->wp_rewrite_rules();

		add_action( 'delete_option_rewrite_rules', $count );
		delete_option( Rewrite_Rules::HASH_OPTION );

		// Three requests: each adds the rules on init, checks them on wp_loaded, and builds any deleted rules.
		for ( $request = 0; $request < 3; $request++ ) {
			Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', array() );
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			Rewrite_Rules::get_instance()->maybe_flush();
			$wp_rewrite->wp_rewrite_rules();
		}

		$this->assertSame( 1, $deletes, 'The saved rules are deleted once, on the first request.' );
		$this->assertIsArray( get_option( 'rewrite_rules' ), 'The renamed rules stay saved.' );
	}
}
