<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Feed_Token.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Feed_Token;
use GatherPress\Core\Utility;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility as Test_Utility;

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
			array(
				'type'     => 'action',
				'name'     => 'user_profile_update_errors',
				'priority' => 10,
				'callback' => array( $instance, 'add_profile_errors' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The token is calculated, stable, and changes with the version and the salt.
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
		$token    = $instance->get_token( $user_id );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $token, 'The token should be 32 hex digits.' );
		$key = wp_salt( 'auth' ) . get_site_option( Feed_Token::SECRET_OPTION );

		$this->assertSame(
			substr( hash_hmac( 'sha256', $user_id . '|0', $key ), 0, 32 ),
			$token,
			'The token should be the HMAC of the user ID and version 0, keyed by the salt and the secret.'
		);
		$this->assertSame( $token, $instance->get_token( $user_id ), 'The token should be the same between calls.' );
		$this->assertSame(
			'',
			(string) get_user_meta( $user_id, Feed_Token::VERSION_META, true ),
			'Getting the token should write nothing.'
		);
		$this->assertNotSame(
			$token,
			$instance->get_token( $this->factory->user->create() ),
			'Another user should get another token.'
		);
		$this->assertSame( '', $instance->get_token( PHP_INT_MAX ), 'A missing user should get no token.' );

		$new = $instance->regenerate( $user_id );

		$this->assertSame(
			1,
			(int) get_user_meta( $user_id, Feed_Token::VERSION_META, true ),
			'The version should go up.'
		);
		$this->assertNotSame( $token, $new, 'A new version should give a new token.' );
		$this->assertSame( $new, $instance->get_token( $user_id ), 'The new token should be kept.' );

		$salt = static function ( string $salt ): string {
			return $salt . 'changed';
		};

		add_filter( 'salt', $salt );
		$salted = $instance->get_token( $user_id );
		remove_filter( 'salt', $salt );

		$this->assertNotSame( $new, $salted, 'Changing the salts should change the token.' );
	}

	/**
	 * Replacing the token moves the version forward, and a stale read can't move it back.
	 *
	 * @since TBD
	 *
	 * @covers ::regenerate
	 *
	 * @return void
	 */
	public function test_regenerate(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();

		$first  = $instance->regenerate( $user_id );
		$second = $instance->regenerate( $user_id );
		$third  = $instance->regenerate( $user_id );

		$this->assertSame(
			3,
			(int) get_user_meta( $user_id, Feed_Token::VERSION_META, true ),
			'Each call should add one.'
		);
		$this->assertCount(
			3,
			array_unique( array( $first, $second, $third ) ),
			'Each call should give a new token.'
		);

		// A request that read version 1 before the last two replacements finishes now.
		$reads = 0;
		$stale = static function ( $value, $object_id, $meta_key ) use ( $user_id, &$reads ) {
			$is_version = $user_id === $object_id && Feed_Token::VERSION_META === $meta_key;

			return $is_version && 0 === $reads++ ? array( '1' ) : $value;
		};

		add_filter( 'get_user_metadata', $stale, 10, 3 );
		$result = $instance->regenerate( $user_id );
		remove_filter( 'get_user_metadata', $stale );

		$this->assertSame(
			3,
			(int) get_user_meta( $user_id, Feed_Token::VERSION_META, true ),
			'A stale request should not set the version back.'
		);
		$this->assertSame( $third, $result, 'A stale request should return the token that won.' );
		$this->assertSame( $third, $instance->get_token( $user_id ), 'The latest token should stay.' );
	}

	/**
	 * A new secret, as after an uninstall, ends every address, so a replaced one can't come back.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token
	 * @covers ::get_secret
	 *
	 * @return void
	 */
	public function test_get_token_uses_the_secret(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();
		$leaked   = $instance->get_key( $user_id );

		$this->assertNotSame(
			'',
			(string) get_site_option( Feed_Token::SECRET_OPTION ),
			'A secret should be created on first use.'
		);

		// The user replaces the leaked address, then the plugin is uninstalled and installed again.
		$instance->regenerate( $user_id );
		delete_user_meta( $user_id, Feed_Token::VERSION_META );
		delete_site_option( Feed_Token::SECRET_OPTION );

		$this->assertNotSame( $leaked, $instance->get_key( $user_id ), 'The leaked address should stay dead.' );
		$this->assertSame( 0, $instance->get_user_id_by_key( $leaked ), 'The leaked address should lead nowhere.' );
	}

	/**
	 * A secret stored by another request after this one read a miss is kept, not overwritten.
	 *
	 * @since TBD
	 *
	 * @covers ::get_secret
	 * @covers ::add_secret
	 *
	 * @return void
	 */
	public function test_add_secret_keeps_the_first(): void {
		$this->assert_secret_kept();
	}

	/**
	 * On a network, a secret stored by another request is kept, and this request reads it.
	 *
	 * @since TBD
	 *
	 * @group multisite
	 *
	 * @covers ::get_secret
	 * @covers ::add_secret
	 *
	 * @return void
	 */
	public function test_add_secret_keeps_the_first_on_a_network(): void {
		$this->assert_secret_kept();

		delete_site_option( Feed_Token::SECRET_OPTION );

		Test_Utility::invoke_hidden_method( Feed_Token::get_instance(), 'add_secret', array( 'only' ) );

		$this->assertSame( 'only', get_site_option( Feed_Token::SECRET_OPTION ), 'A missing secret should be stored.' );

		// Without the lock, as when another request holds it too long, nothing is stored.
		delete_site_option( Feed_Token::SECRET_OPTION );

		$no_lock = static function ( string $query ): string {
			return str_contains( $query, 'GET_LOCK' ) ? 'SELECT 0' : $query;
		};

		add_filter( 'query', $no_lock );
		Test_Utility::invoke_hidden_method( Feed_Token::get_instance(), 'add_secret', array( 'unlocked' ) );
		remove_filter( 'query', $no_lock );

		$this->assertFalse( get_site_option( Feed_Token::SECRET_OPTION ), 'Without the lock, nothing is stored.' );
	}

	/**
	 * Without a stored secret no address is issued, since one signed without
	 * it would stop working once a secret is stored.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token
	 * @covers ::get_key
	 * @covers ::regenerate
	 * @covers ::not_replaced
	 *
	 * @return void
	 */
	public function test_no_token_without_a_secret(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();
		$unstored = static function (): string {
			return '';
		};

		add_filter( 'pre_site_option_' . Feed_Token::SECRET_OPTION, $unstored );

		$this->assertSame( '', $instance->get_token( $user_id ), 'No token should be issued.' );
		$this->assertSame( '', $instance->get_key( $user_id ), 'No address should be issued.' );
		$this->assertInstanceOf( \WP_Error::class, $instance->regenerate( $user_id ), 'Replacing should be an error.' );

		remove_filter( 'pre_site_option_' . Feed_Token::SECRET_OPTION, $unstored );
	}

	/**
	 * Store a secret behind a request that read a miss, then let that request add its own.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	private function assert_secret_kept(): void {
		global $wpdb;

		delete_site_option( Feed_Token::SECRET_OPTION );

		// This request reads a miss, which caches the secret as not stored.
		$this->assertFalse( get_site_option( Feed_Token::SECRET_OPTION ) );

		// Another request stores its secret meanwhile, behind this request's cache.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery
		if ( is_multisite() ) {
			$wpdb->insert(
				$wpdb->sitemeta,
				array(
					'site_id'    => get_current_network_id(),
					'meta_key'   => Feed_Token::SECRET_OPTION,
					'meta_value' => 'first',
				)
			);
		} else {
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => Feed_Token::SECRET_OPTION,
					'option_value' => 'first',
					'autoload'     => 'off',
				)
			);
		}
		// phpcs:enable

		Test_Utility::invoke_hidden_method( Feed_Token::get_instance(), 'add_secret', array( 'second' ) );

		$this->assertSame( 'first', get_site_option( Feed_Token::SECRET_OPTION ), 'This request reads the first.' );

		wp_cache_flush();

		$this->assertSame( 'first', get_site_option( Feed_Token::SECRET_OPTION ), 'The first should stay stored.' );

		if ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows.
			$rows = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s",
					get_current_network_id(),
					Feed_Token::SECRET_OPTION
				)
			);

			$this->assertSame( 1, $rows, 'The network should hold one secret.' );
		}
	}

	/**
	 * Two first replacements at once can each add a row; the highest one counts.
	 *
	 * @since TBD
	 *
	 * @covers ::regenerate
	 * @covers ::get_token
	 * @covers ::get_version
	 *
	 * @return void
	 */
	public function test_regenerate_with_overlapping_first_rotations(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create();
		$original = $instance->get_token( $user_id );

		// Overlapping first replacements left a stale row, in whatever order the rows landed.
		add_user_meta( $user_id, Feed_Token::VERSION_META, 1 );
		add_user_meta( $user_id, Feed_Token::VERSION_META, 2 );

		$current = $instance->get_token( $user_id );

		$this->assertNotSame( $original, $current, 'The first token should stay replaced.' );

		$next = $instance->regenerate( $user_id );

		$this->assertContains(
			'3',
			get_user_meta( $user_id, Feed_Token::VERSION_META, false ),
			'A replacement should move on from the highest version.'
		);
		$this->assertSame( $next, $instance->get_token( $user_id ), 'The new token should be current.' );
		$this->assertNotContains( $next, array( $original, $current ), 'No earlier token should come back.' );
	}

	/**
	 * A version that couldn't be saved is reported, and the profile screen shows it.
	 *
	 * @since TBD
	 *
	 * @covers ::regenerate
	 * @covers ::save_profile_fields
	 * @covers ::add_profile_errors
	 *
	 * @return void
	 */
	public function test_regenerate_reports_a_failed_write(): void {
		$instance = Feed_Token::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$token    = $instance->get_token( $user_id );
		$refuse   = static function ( $check, $object_id, $meta_key ) {
			return Feed_Token::VERSION_META === $meta_key ? false : $check;
		};

		add_filter( 'add_user_metadata', $refuse, 10, 3 );

		$result = $instance->regenerate( $user_id );

		$this->assertInstanceOf( \WP_Error::class, $result, 'A failed write should be an error.' );
		$this->assertSame( 'gatherpress_calendar_token_not_replaced', $result->get_error_code() );
		$this->assertSame( $token, $instance->get_token( $user_id ), 'The token should stay as it was.' );

		wp_set_current_user( $user_id );
		add_filter(
			'gatherpress_pre_get_http_input',
			static function ( $pre_value, $type, $var_name ) use ( $user_id ) {
				$input = array(
					'_wpnonce'                   => wp_create_nonce( 'update-user_' . $user_id ),
					Feed_Token::REGENERATE_FIELD => '1',
				);

				return INPUT_POST === $type ? ( $input[ $var_name ] ?? null ) : $pre_value;
			},
			10,
			3
		);

		$instance->save_profile_fields( $user_id );

		$other = new \WP_Error();
		$instance->add_profile_errors( $other, true, (object) array( 'ID' => $user_id + 1 ) );

		$this->assertFalse( $other->has_errors(), 'Another user\'s save should not get the error.' );

		$skipped = new \WP_Error();
		$instance->add_profile_errors( $skipped, false, (object) array( 'ID' => $user_id ) );
		$instance->add_profile_errors( $skipped, true, (object) array() );
		$instance->add_profile_errors( $skipped );

		$this->assertFalse( $skipped->has_errors(), 'A new user, or a user without an ID, should not get the error.' );

		$errors = new \WP_Error();
		$instance->add_profile_errors( $errors, true, (object) array( 'ID' => $user_id ) );

		$this->assertSame(
			array( 'gatherpress_calendar_token_not_replaced' ),
			$errors->get_error_codes(),
			'The update should still get the pending error.'
		);

		$errors = new \WP_Error();
		$instance->add_profile_errors( $errors, true, (object) array( 'ID' => $user_id ) );

		$this->assertFalse( $errors->has_errors(), 'The error should be shown once.' );

		remove_filter( 'add_user_metadata', $refuse );

		// A later replacement whose update fails is reported the same way.
		$instance->regenerate( $user_id );

		$refuse_update = static function ( $check, $object_id, $meta_key ) {
			return Feed_Token::VERSION_META === $meta_key ? false : $check;
		};

		add_filter( 'update_user_metadata', $refuse_update, 10, 3 );

		$this->assertInstanceOf(
			\WP_Error::class,
			$instance->regenerate( $user_id ),
			'A failed update should be an error too.'
		);

		remove_filter( 'update_user_metadata', $refuse_update );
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
			'A wrong token finds nobody.'
		);
		$this->assertSame( 0, $instance->get_user_id_by_key( $token ), 'A key without a user ID finds nobody.' );
		$this->assertSame( 0, $instance->get_user_id_by_key( '0-' . $token ), 'User ID 0 finds nobody.' );
		$this->assertSame( 0, $instance->get_user_id_by_key( 'not-a-key' ), 'A malformed key finds nobody.' );
		$this->assertSame(
			0,
			$instance->get_user_id_by_key( sprintf( '%d-%s', PHP_INT_MAX, $token ) ),
			'A missing user finds nobody.'
		);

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
		$this->assertStringContainsString(
			'aria-describedby="gatherpress-regenerate-calendar-token-description"',
			$output,
			'The box should point at its warning.'
		);
		$this->assertStringContainsString(
			'id="gatherpress-regenerate-calendar-token-description"',
			$output,
			'The warning should have the id the box points at.'
		);
		$this->assertSame(
			'',
			(string) get_user_meta( $user_id, Feed_Token::VERSION_META, true ),
			'Showing the box should write nothing.'
		);
		$this->assertSame(
			'',
			Utility::render_template(
				sprintf( '%s/includes/templates/admin/user/calendar-subscription.php', GATHERPRESS_CORE_PATH )
			),
			'The template should render nothing without the field name.'
		);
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

		$input = array( Feed_Token::REGENERATE_FIELD => '1' );
		$instance->save_profile_fields( $user_id );

		$this->assertSame( $token, $instance->get_token( $user_id ), 'A missing nonce should keep the token.' );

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
