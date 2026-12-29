<?php
/**
 * Test class for Rewrite_Rules.
 *
 * @package GatherPress\Tests\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core;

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
	 * The rules the singleton had tracked before the test, put back afterwards.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	protected array $tracked = array();

	/**
	 * Start each test with no tracked rules.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->tracked = Utility::get_hidden_property( Rewrite_Rules::get_instance(), 'rules' );
		Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', array() );
	}

	/**
	 * Put back the rules the singleton had tracked.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Rewrite_Rules::get_instance(), 'rules', $this->tracked );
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

		add_filter( 'rewrite_rules_array', $prefix );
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
