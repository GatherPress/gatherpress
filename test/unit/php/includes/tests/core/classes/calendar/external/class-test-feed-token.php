<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Feed_Token.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Feed_Token;
use GatherPress\Tests\Base;

/**
 * Class Test_Feed_Token.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Feed_Token
 * @group              endpoints
 */
class Test_Feed_Token extends Base {

	/**
	 * Logs out after each test.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Coverage for setup_hooks method.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Feed_Token::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'show_user_profile',
				'priority' => 11,
				'callback' => array( $instance, 'profile_fields' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'edit_user_profile',
				'priority' => 11,
				'callback' => array( $instance, 'profile_fields' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'personal_options_update',
				'priority' => 10,
				'callback' => array( $instance, 'save_profile_fields' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'edit_user_profile_update',
				'priority' => 10,
				'callback' => array( $instance, 'save_profile_fields' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for is_well_formed method.
	 *
	 * @covers ::is_well_formed
	 *
	 * @return void
	 */
	public function test_is_well_formed(): void {
		$instance = Feed_Token::get_instance();

		$this->assertTrue( $instance->is_well_formed( str_repeat( 'aB3', 10 ) . 'xy' ), 'Failed on a valid token.' );
		$this->assertFalse( $instance->is_well_formed( str_repeat( 'a', 31 ) ), 'Failed on a short token.' );
		$this->assertFalse( $instance->is_well_formed( str_repeat( 'a', 31 ) . '-' ), 'Failed on a symbol.' );
		$this->assertFalse( $instance->is_well_formed( '' ), 'Failed on an empty string.' );
	}

	/**
	 * A token is created on first use, kept, and only made on request.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token
	 * @covers ::regenerate
	 *
	 * @return void
	 */
	public function test_get_token(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();

		$this->assertSame( '', $instance->get_token( $user_id, false ), 'A new user should have no token yet.' );

		$token = $instance->get_token( $user_id );

		$this->assertTrue( $instance->is_well_formed( $token ), 'The token should be 32 letters and digits.' );
		$this->assertSame( $token, $instance->get_token( $user_id ), 'The token should be kept between calls.' );
		$this->assertSame( '', $instance->get_token( PHP_INT_MAX ), 'A missing user should get no token.' );
	}

	/**
	 * Coverage for get_key method.
	 *
	 * @covers ::get_key
	 *
	 * @return void
	 */
	public function test_get_key(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();

		$this->assertSame(
			sprintf( '%d-%s', $user_id, $instance->get_token( $user_id ) ),
			$instance->get_key( $user_id ),
			'The key should be the user ID, a hyphen and the token.'
		);
		$this->assertSame( '', $instance->get_key( PHP_INT_MAX ), 'A missing user should get no key.' );
	}

	/**
	 * A key leads to its user; anything else leads nowhere.
	 *
	 * @since TBD
	 *
	 * @covers ::get_user_id_by_key
	 * @covers ::regenerate
	 *
	 * @return void
	 */
	public function test_get_user_id_by_key(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();
		$other    = $this->factory->user->create();
		$key      = $instance->get_key( $user_id );
		$token    = $instance->get_token( $user_id );

		$this->assertSame( $user_id, $instance->get_user_id_by_key( $key ), 'The key should find its user.' );
		$this->assertSame(
			0,
			$instance->get_user_id_by_key( sprintf( '%d-%s', $user_id, strtoupper( $token ) ) ),
			'The token is case sensitive.'
		);
		$this->assertSame(
			0,
			$instance->get_user_id_by_key( sprintf( '%d-%s', $other, $token ) ),
			'A token only works with its own user ID.'
		);
		$this->assertSame(
			0,
			$instance->get_user_id_by_key( sprintf( '%d-%s', $other, str_repeat( 'a', 32 ) ) ),
			'A user without a token finds nobody.'
		);
		$this->assertSame( 0, $instance->get_user_id_by_key( $token ), 'A key without a user ID finds nobody.' );
		$this->assertSame( 0, $instance->get_user_id_by_key( '0-' . $token ), 'User ID 0 finds nobody.' );
		$this->assertSame( 0, $instance->get_user_id_by_key( 'not-a-key' ), 'A malformed key finds nobody.' );

		$instance->regenerate( $user_id );

		$this->assertSame( 0, $instance->get_user_id_by_key( $key ), 'The old key should stop working.' );
		$this->assertSame(
			$user_id,
			$instance->get_user_id_by_key( $instance->get_key( $user_id ) ),
			'The new key should work.'
		);
	}

	/**
	 * The profile shows the replace box, and never the address.
	 *
	 * @since TBD
	 *
	 * @covers ::profile_fields
	 *
	 * @return void
	 */
	public function test_profile_fields(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		ob_start();
		Feed_Token::get_instance()->profile_fields();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( Feed_Token::REGENERATE_FIELD, $output, 'The replace box should show.' );
		$this->assertStringNotContainsString( '/private/', $output, 'The address should not show.' );
		$this->assertSame( '', Feed_Token::get_instance()->get_token( $user_id, false ), 'No token should be made.' );
	}

	/**
	 * Saving the profile replaces the token only when asked, with a valid nonce.
	 *
	 * @since TBD
	 *
	 * @covers ::save_profile_fields
	 *
	 * @return void
	 */
	public function test_save_profile_fields(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$token    = $instance->get_token( $user_id );
		$input    = array();

		wp_set_current_user( $user_id );

		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( &$input ) {
				return INPUT_POST === $type ? ( $input[ $var_name ] ?? null ) : $pre_value;
			},
			10,
			3
		);

		$input = array( '_wpnonce' => wp_create_nonce( 'update-user_' . $user_id ) );
		$instance->save_profile_fields( $user_id );

		$this->assertSame( $token, $instance->get_token( $user_id ), 'An unticked box should keep the token.' );

		$input = array(
			'_wpnonce'                   => 'invalid',
			Feed_Token::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $user_id );

		$this->assertSame( $token, $instance->get_token( $user_id ), 'An invalid nonce should keep the token.' );

		$input = array(
			'_wpnonce'                   => wp_create_nonce( 'update-user_' . $user_id ),
			Feed_Token::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $user_id );

		$this->assertNotSame( $token, $instance->get_token( $user_id ), 'A ticked box should replace the token.' );

		$other = $this->factory->user->create();
		$token = $instance->get_token( $other );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$input = array(
			'_wpnonce'                   => wp_create_nonce( 'update-user_' . $other ),
			Feed_Token::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $other );

		$this->assertSame(
			$token,
			$instance->get_token( $other ),
			'Someone who cannot edit the user should not replace it.'
		);
	}
}
