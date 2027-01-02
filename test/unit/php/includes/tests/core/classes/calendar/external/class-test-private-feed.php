<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Private_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Cache;
use GatherPress\Core\Calendar\External\Feed_Token;
use GatherPress\Core\Calendar\External\Private_Feed;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP;

/**
 * Class Test_Private_Feed.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Private_Feed
 * @group              endpoints
 */
class Test_Private_Feed extends Base {

	/**
	 * Permalink structure before the test.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private string $permalink_structure = '';

	/**
	 * Remembers the permalink structure.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();

		$this->permalink_structure = (string) $wp_rewrite->permalink_structure;
	}

	/**
	 * Restores the permalink structure and the anonymous user.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rewrite;

		wp_set_current_user( 0 );

		// Forget the last request's owner.
		Private_Feed::get_instance()->authenticate( new WP() );

		if ( $wp_rewrite->permalink_structure !== $this->permalink_structure ) {
			$wp_rewrite->set_permalink_structure( $this->permalink_structure );
			$wp_rewrite->flush_rules();
		}

		parent::tear_down();
	}

	/**
	 * Switches to pretty permalinks with every calendar rule in place.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	private function use_pretty_permalinks(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		Setup::get_instance()->register_endpoints();
		Private_Feed::get_instance()->register_rules();
		$wp_rewrite->flush_rules();
	}

	/**
	 * The user a private feed is built as for the last request.
	 *
	 * @since TBD
	 *
	 * @return int The user ID, or 0 for a logged-out visitor.
	 */
	private function owner(): int {
		return Private_Feed::get_instance()->as_owner( 'get_current_user_id' );
	}

	/**
	 * Creates an upcoming event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args Post arguments.
	 *
	 * @return int The event post ID.
	 */
	private function create_upcoming_event( array $args ): int {
		$post_id = $this->factory->post->create( array_merge( array( 'post_type' => Event::POST_TYPE ), $args ) );

		( new Event( $post_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week 2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		return $post_id;
	}

	/**
	 * Builds a WP instance as it stands after a rule matched.
	 *
	 * @since TBD
	 *
	 * @param string               $matched_rule The matched rule.
	 * @param string               $key          Key query var.
	 * @param array<string, mixed> $extra        Optional. More query vars, as from the query string.
	 *
	 * @return WP The request.
	 */
	private function get_request( string $matched_rule, string $key, array $extra = array() ): WP {
		$wp               = new WP();
		$wp->matched_rule = $matched_rule;
		$wp->query_vars   = array_merge(
			array(
				'feed'                  => 'ical',
				Setup::QUERY_VAR        => 'ical',
				Private_Feed::QUERY_VAR => $key,
			),
			$extra
		);
		// A null in $extra leaves that query var out.
		$wp->query_vars = array_filter(
			$wp->query_vars,
			static function ( $value ): bool {
				return null !== $value;
			}
		);

		return $wp;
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
		$instance = Private_Feed::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => PHP_INT_MAX,
				'callback' => array( $instance, 'register_rules' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'query_vars',
				'priority' => 10,
				'callback' => array( $instance, 'allow_query_vars' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'parse_request',
				'priority' => 10,
				'callback' => array( $instance, 'authenticate' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'send_headers',
				'priority' => 10,
				'callback' => array( $instance, 'restore_if_none_match' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The rule for the private feed is registered, and tracked so a change to it rebuilds the saved rules.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rules
	 * @covers ::get_rule
	 *
	 * @return void
	 */
	public function test_register_rules(): void {
		global $wp_rewrite;

		$tracker = Rewrite_Rules::get_instance();

		Utility::set_and_get_hidden_property( $tracker, 'rules', array() );
		$this->use_pretty_permalinks();

		$rules = $wp_rewrite->wp_rewrite_rules();

		$this->assertSame(
			'private/([0-9]+-[0-9a-f]{32})/feed/(ical)/?$',
			Private_Feed::get_instance()->get_rule(),
			'Failed to assert the private feed rule.'
		);
		$this->assertSame(
			'index.php?feed=$matches[2]&' . Setup::QUERY_VAR . '=$matches[2]&gatherpress_calendar_token=$matches[1]',
			$rules[ Private_Feed::get_instance()->get_rule() ] ?? '',
			'Failed to assert that the private feed rule is registered.'
		);
		$this->assertArrayHasKey(
			Private_Feed::get_instance()->get_rule(),
			Utility::get_hidden_property( $tracker, 'rules' ),
			'Failed to assert that the private feed rule is tracked.'
		);
	}

	/**
	 * Without event post types there is nothing to register.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rules
	 *
	 * @return void
	 */
	public function test_register_rules_without_event_types(): void {
		global $wp_rewrite;

		$rule        = Private_Feed::get_instance()->get_rule();
		$event_types = get_post_types_by_support( Event::SUPPORT );

		unset( $wp_rewrite->extra_rules_top[ $rule ] );

		foreach ( $event_types as $post_type ) {
			remove_post_type_support( $post_type, Event::SUPPORT );
		}

		Private_Feed::get_instance()->register_rules();

		foreach ( $event_types as $post_type ) {
			add_post_type_support( $post_type, Event::SUPPORT );
		}

		$this->assertArrayNotHasKey( $rule, $wp_rewrite->extra_rules_top, 'No event post types should mean no rule.' );
	}

	/**
	 * Coverage for allow_query_vars method.
	 *
	 * @covers ::allow_query_vars
	 *
	 * @return void
	 */
	public function test_allow_query_vars(): void {
		$this->assertSame(
			array( 'foo', Private_Feed::QUERY_VAR ),
			Private_Feed::get_instance()->allow_query_vars( array( 'foo' ) ),
			'Failed to assert that the key query var is allowed.'
		);
	}

	/**
	 * Coverage for is_private_request method.
	 *
	 * @covers ::is_private_request
	 *
	 * @return void
	 */
	public function test_is_private_request(): void {
		global $wp;

		$instance = Private_Feed::get_instance();
		$original = $wp;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = $this->get_request( $instance->get_rule(), '' );
		$this->assertTrue( $instance->is_private_request(), 'The private feed rule is a private request.' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp = $this->get_request( '([^/]+)(?:/([0-9]+))?/?$', '' );
		$this->assertFalse( $instance->is_private_request(), 'Another rule is not a private request.' );

		$wp = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertFalse( $instance->is_private_request(), 'No request is not a private request.' );

		$wp = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * A private feed URL builds its feed as the key's owner, and logs nobody in.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 * @covers ::as_owner
	 *
	 * @return void
	 */
	public function test_authenticate_sets_the_user(): void {
		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();
		$wp       = $this->get_request( $instance->get_rule(), Feed_Token::get_instance()->get_key( $user_id ) );

		$instance->authenticate( $wp );

		$this->assertSame( 0, get_current_user_id(), 'The request should stay logged out.' );
		$this->assertSame( $user_id, $this->owner(), 'The feed should be built as the key owner.' );
		$this->assertSame( 0, get_current_user_id(), 'The user should switch back after the feed.' );
		$this->assertArrayNotHasKey( Private_Feed::QUERY_VAR, $wp->query_vars, 'The key should leave the query.' );
		$this->assertSame( 'ical', $wp->query_vars['feed'], 'The feed query should stay as it was.' );
	}

	/**
	 * A key in the query string of any other URL logs nobody in.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_ignores_other_rules(): void {
		$user_id = $this->factory->user->create();
		$wp      = $this->get_request( '([^/]+)(?:/([0-9]+))?/?$', Feed_Token::get_instance()->get_key( $user_id ) );

		Private_Feed::get_instance()->authenticate( $wp );

		$this->assertSame( 0, $this->owner(), 'A key on another URL should have no owner.' );
		$this->assertArrayNotHasKey( Private_Feed::QUERY_VAR, $wp->query_vars, 'The key should leave the query.' );
	}

	/**
	 * An unknown key gets a 404.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_unknown_key(): void {
		$instance = Private_Feed::get_instance();
		$wp       = $this->get_request( $instance->get_rule(), '1-' . str_repeat( 'a', 32 ) );

		$instance->authenticate( $wp );

		$this->assertSame( 0, $this->owner(), 'An unknown key should have no owner.' );
		$this->assertSame( array( 'error' => '404' ), $wp->query_vars, 'An unknown key should give a 404.' );
	}

	/**
	 * The private feed URL with an emptied or missing key gives a 404, not the public feed.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_rejects_an_empty_key(): void {
		$instance = Private_Feed::get_instance();
		$keys     = array(
			'an emptied key' => '',
			'no key'         => null,
		);

		foreach ( $keys as $label => $key ) {
			$wp = $this->get_request( $instance->get_rule(), '', array( Private_Feed::QUERY_VAR => $key ) );

			$instance->authenticate( $wp );

			$this->assertSame( 0, $this->owner(), sprintf( 'A request with %s should have no owner.', $label ) );
			$this->assertSame(
				array( 'error' => '404' ),
				$wp->query_vars,
				sprintf( 'A request with %s should give a 404.', $label )
			);
		}

		$wp = $this->get_request( 'another/rule/?$', '', array( Private_Feed::QUERY_VAR => null ) );

		$instance->authenticate( $wp );

		$this->assertSame(
			array(
				'feed'           => 'ical',
				Setup::QUERY_VAR => 'ical',
			),
			$wp->query_vars,
			'Another URL without a key should be left alone.'
		);
	}

	/**
	 * Query string values that change what the request loads log nobody in.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 * @covers ::is_feed_query
	 * @covers ::get_refused_query_vars
	 *
	 * @return void
	 */
	public function test_authenticate_rejects_a_changed_query(): void {
		register_post_type( 'gp_test_type', array( 'query_var' => 'gp_test_type' ) );
		register_taxonomy( 'gp_test_tax', 'post', array( 'query_var' => 'gp_test_tax' ) );

		$changes_for_types = array(
			'a post type query var' => array( 'gp_test_type' => 'hello' ),
			'a taxonomy query var'  => array( 'gp_test_tax' => 'hello' ),
		);

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$key      = Feed_Token::get_instance()->get_key( $user_id );
		$changes  = array(
			'another page'        => array( 'page_id' => '123' ),
			'a post'              => array( 'p' => '123' ),
			'a page name'         => array( 'pagename' => 'members' ),
			'a preview'           => array( 'preview' => 'true' ),
			'a post type'         => array( 'post_type' => 'page' ),
			'a category'          => array( 'cat' => '1' ),
			'a page query'        => array( 'page' => 'about' ),
			'an emptied feed'     => array( 'feed' => '' ),
			'an emptied calendar' => array( Setup::QUERY_VAR => '' ),
			'no calendar'         => array( Setup::QUERY_VAR => null ),
			'another calendar'    => array( Setup::QUERY_VAR => 'rss2' ),
			'another feed'        => array( 'feed' => 'rss2' ),
		) + $changes_for_types;

		foreach ( $changes as $label => $extra ) {
			$wp = $this->get_request( $instance->get_rule(), $key, $extra );

			$instance->authenticate( $wp );

			$this->assertSame( 0, $this->owner(), sprintf( 'A query with %s should have no owner.', $label ) );
			$this->assertSame(
				array( 'error' => '404' ),
				$wp->query_vars,
				sprintf( 'A query with %s should give a 404.', $label )
			);
		}

		unregister_post_type( 'gp_test_type' );
		unregister_taxonomy( 'gp_test_tax' );
	}

	/**
	 * Query vars that only plugins add, such as a language, don't block the feed.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 * @covers ::is_feed_query
	 *
	 * @return void
	 */
	public function test_authenticate_allows_plugin_query_vars(): void {
		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$wp       = $this->get_request(
			$instance->get_rule(),
			Feed_Token::get_instance()->get_key( $user_id ),
			array( 'lang' => 'hi' )
		);

		$instance->authenticate( $wp );

		$this->assertSame( $user_id, $this->owner(), 'A plugin query var should not stop the feed.' );
		$this->assertSame( 'hi', $wp->query_vars['lang'], 'The plugin query var should stay.' );
	}

	/**
	 * Core and post type query vars are refused; plugin ones are not.
	 *
	 * @since TBD
	 *
	 * @covers ::get_refused_query_vars
	 *
	 * @return void
	 */
	public function test_get_refused_query_vars(): void {
		register_post_type( 'gp_test_type', array( 'query_var' => 'gp_test_type' ) );
		register_taxonomy( 'gp_test_tax', 'post', array( 'query_var' => 'gp_test_tax' ) );

		$refused = Private_Feed::get_instance()->get_refused_query_vars();

		$expected = array(
			'page_id',
			'p',
			'pagename',
			'preview',
			'post_type',
			'posts_per_page',
			'gp_test_type',
			'gp_test_tax',
		);

		foreach ( $expected as $var ) {
			$this->assertContains( $var, $refused, sprintf( '%s should be refused.', $var ) );
		}

		$this->assertNotContains( 'lang', $refused, 'A plugin query var should pass.' );
		$this->assertNotContains( Private_Feed::QUERY_VAR, $refused, 'The key query var is not core.' );

		unregister_post_type( 'gp_test_type' );
		unregister_taxonomy( 'gp_test_tax' );
	}

	/**
	 * Without a key, the request is left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_without_key(): void {
		$wp             = new WP();
		$wp->query_vars = array( 'feed' => 'ical' );

		Private_Feed::get_instance()->authenticate( $wp );

		$this->assertSame( array( 'feed' => 'ical' ), $wp->query_vars, 'The query should be untouched.' );
		$this->assertSame( 0, $this->owner(), 'There should be no owner.' );
	}

	/**
	 * Only GET and HEAD are served on a private feed URL.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_refuses_other_methods(): void {
		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$key      = Feed_Token::get_instance()->get_key( $user_id );
		$method   = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		foreach ( array( 'POST', 'PUT', 'DELETE', 'PATCH' ) as $refused ) {
			$_SERVER['REQUEST_METHOD'] = $refused;
			$wp                        = $this->get_request( $instance->get_rule(), $key );

			$instance->authenticate( $wp );

			$this->assertSame( 0, $this->owner(), sprintf( 'A %s request should have no owner.', $refused ) );
			$this->assertSame(
				array( 'error' => '404' ),
				$wp->query_vars,
				sprintf( 'A %s request should give a 404.', $refused )
			);
		}

		foreach ( array( 'GET', 'HEAD', 'get' ) as $allowed ) {
			$_SERVER['REQUEST_METHOD'] = $allowed;

			$instance->authenticate( $this->get_request( $instance->get_rule(), $key ) );

			$this->assertSame( $user_id, $this->owner(), sprintf( 'A %s request should be served.', $allowed ) );
		}

		if ( null === $method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}
	}

	/**
	 * Outside a private feed request a callback runs as the current user, and
	 * an exception still switches back.
	 *
	 * @since TBD
	 *
	 * @covers ::as_owner
	 *
	 * @return void
	 */
	public function test_as_owner(): void {
		$instance = Private_Feed::get_instance();
		$editor   = $this->factory->user->create( array( 'role' => 'editor' ) );
		$owner    = $this->factory->user->create();

		wp_set_current_user( $editor );

		$this->assertSame( $editor, $this->owner(), 'Without a private feed request the current user should stay.' );

		$key = Feed_Token::get_instance()->get_key( $owner );

		$instance->authenticate( $this->get_request( $instance->get_rule(), $key ) );

		try {
			$instance->as_owner(
				static function (): void {
					throw new \RuntimeException( 'Failed.' );
				}
			);
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Failed.', $exception->getMessage() );
		}

		$this->assertSame( $editor, get_current_user_id(), 'An exception should still switch back.' );
	}

	/**
	 * The private feed lists the private events its owner can read, and the
	 * public feed still does not.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 * @covers ::get_feed_url
	 *
	 * @return void
	 */
	public function test_private_feed_lists_private_events(): void {
		$this->use_pretty_permalinks();

		$this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_title'  => 'Private Board Meeting',
			)
		);

		$admin = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$this->go_to( Private_Feed::get_instance()->get_feed_url( $admin ) );

		$this->assertSame( 0, get_current_user_id(), 'The private feed request should stay logged out.' );
		$this->assertTrue( is_feed( Setup::ICAL_SLUG ), 'The private feed should be an iCal feed.' );
		$this->assertTrue( Private_Feed::get_instance()->is_private_request(), 'The request should be private.' );
		$this->assertStringContainsString(
			'Private Board Meeting',
			Private_Feed::get_instance()->as_owner( array( Setup::get_instance(), 'get_ics_body' ) ),
			'The owner\'s private feed should list the private event.'
		);

		wp_set_current_user( 0 );
		$this->go_to( home_url( '/feed/ical/' ) );

		$this->assertStringNotContainsString(
			'Private Board Meeting',
			Setup::get_instance()->get_ics_body(),
			'The public feed should not list the private event.'
		);
	}

	/**
	 * The response a private feed URL sends is built as its owner, and only
	 * its entity tag can confirm the client's copy, since the owner's access
	 * can change without the calendar stamp moving.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Calendar\External\Setup::prepare_ics_response
	 * @covers \GatherPress\Core\Calendar\External\Setup::is_not_modified
	 *
	 * @return void
	 */
	public function test_private_feed_response(): void {
		$this->use_pretty_permalinks();

		$this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_title'  => 'Private Board Meeting',
			)
		);

		$admin  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$setup  = Setup::get_instance();
		$future = gmdate( 'D, d M Y H:i:s', strtotime( '+1 year' ) ) . ' GMT';

		$this->go_to( Private_Feed::get_instance()->get_feed_url( $admin ) );

		ob_start();
		list( $body, $not_modified ) = $setup->prepare_ics_response();
		ob_end_clean();

		$this->assertStringContainsString( 'Private Board Meeting', $body, 'The private event should be listed.' );
		$this->assertFalse( $not_modified, 'A client without a copy should get the feed.' );
		$this->assertSame( 0, get_current_user_id(), 'The request should be logged out again after the response.' );

		try {
			$_SERVER['HTTP_IF_NONE_MATCH'] = $setup->get_etag( $body );

			$this->assertTrue( $setup->prepare_ics_response()[1], 'A client holding this body should get a 304.' );

			unset( $_SERVER['HTTP_IF_NONE_MATCH'] );
			$_SERVER['HTTP_IF_MODIFIED_SINCE'] = $future;

			$this->assertFalse(
				$setup->prepare_ics_response()[1],
				'An occurrence alone should not confirm a private feed.'
			);

			// Core's own occurrence check would exit during go_to(), so the header waits until after.
			unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			$this->go_to( home_url( '/feed/ical/' ) );
			$_SERVER['HTTP_IF_MODIFIED_SINCE'] = $future;

			$this->assertTrue(
				$setup->prepare_ics_response()[1],
				'An occurrence should still confirm the public feed.'
			);
		} finally {
			unset( $_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			header_remove();
		}
	}

	/**
	 * An occurrence alone never gets a private feed a 304 from core, even a future one
	 * sent before WordPress handles the request.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_private_feed_drops_if_modified_since(): void {
		$this->use_pretty_permalinks();

		$instance = Private_Feed::get_instance();
		$admin    = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$future   = gmdate( 'D, d M Y H:i:s', strtotime( '+1 year' ) ) . ' GMT';

		// Core's occurrence check would answer 304 and exit, so a header that reaches it fails the test instead.
		$guard = static function ( array $headers ): array {
			if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
				throw new \RuntimeException( 'If-Modified-Since reached WP::send_headers().' );
			}

			return $headers;
		};

		add_filter( 'wp_headers', $guard );

		try {
			$_SERVER['HTTP_IF_MODIFIED_SINCE'] = $future;

			$this->go_to( $instance->get_feed_url( $admin ) );

			$this->assertSame( $admin, $this->owner(), 'The private feed should be served.' );
			$this->assertFalse(
				Setup::get_instance()->prepare_ics_response()[1],
				'An occurrence alone should not give a 304.'
			);
		} finally {
			remove_filter( 'wp_headers', $guard );
			unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			header_remove();
		}

		// Any other request keeps the header.
		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = $future;

		$instance->authenticate( $this->get_request( 'another/rule/?$', '' ) );

		$this->assertArrayHasKey( 'HTTP_IF_MODIFIED_SINCE', $_SERVER, 'Another URL should keep its header.' );

		unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
	}

	/**
	 * Core's own ETag, which a HEAD request hands out, never gets a private
	 * feed a 304 from core; the feed checks `If-None-Match` against its body.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 * @covers ::restore_if_none_match
	 *
	 * @return void
	 */
	public function test_private_feed_holds_back_if_none_match(): void {
		$this->use_pretty_permalinks();

		$instance  = Private_Feed::get_instance();
		$admin     = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$stamp     = mysql2date( 'D, d M Y H:i:s', Cache::get_instance()->get_last_modified(), false ) . ' GMT';
		$core_etag = '"' . md5( $stamp ) . '"';
		$at_core   = array();

		// Core's check would answer 304 and exit, so record what reaches it instead.
		$guard = static function ( array $headers ) use ( &$at_core ): array {
			$validators = array( 'HTTP_IF_NONE_MATCH', 'HTTP_IF_MODIFIED_SINCE' );
			$at_core    = array_intersect_key( $_SERVER, array_flip( $validators ) );

			if ( $at_core ) {
				throw new \RuntimeException( 'A validator reached WP::send_headers().' );
			}

			return $headers;
		};

		add_filter( 'wp_headers', $guard );

		// The test bootstrap removes every send_headers action, so the restore is hooked back here.
		add_action( 'send_headers', array( $instance, 'restore_if_none_match' ) );

		try {
			$_SERVER['HTTP_IF_NONE_MATCH'] = $core_etag;

			$this->go_to( $instance->get_feed_url( $admin ) );

			$this->assertSame( array(), $at_core, 'No validator should reach core.' );
			$this->assertSame(
				$core_etag,
				$_SERVER['HTTP_IF_NONE_MATCH'] ?? null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				'The feed should get If-None-Match back.'
			);
			list( $body, $not_modified ) = Setup::get_instance()->prepare_ics_response();

			$this->assertFalse( $not_modified, 'Core\'s ETag is not the body\'s, so the feed should be sent.' );

			// The body's own ETag goes through the same hold-back and gets the 304.
			$_SERVER['HTTP_IF_NONE_MATCH'] = Setup::get_instance()->get_etag( $body );

			$this->go_to( $instance->get_feed_url( $admin ) );

			$this->assertSame( array(), $at_core, 'No validator should reach core.' );
			$this->assertTrue( Setup::get_instance()->prepare_ics_response()[1], 'The body\'s ETag should get a 304.' );
		} finally {
			remove_filter( 'wp_headers', $guard );
			remove_action( 'send_headers', array( $instance, 'restore_if_none_match' ) );
			unset( $_SERVER['HTTP_IF_NONE_MATCH'] );
			header_remove();
		}

		// Nothing held back means nothing to put back.
		$instance->restore_if_none_match();

		$this->assertArrayNotHasKey( 'HTTP_IF_NONE_MATCH', $_SERVER, 'Nothing should be put back twice.' );
	}

	/**
	 * Query string values can't turn a private feed URL into another page.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_private_feed_url_cannot_load_another_page(): void {
		$this->use_pretty_permalinks();

		$admin   = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$page_id = $this->factory->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
			)
		);
		$url     = add_query_arg(
			array(
				'feed'           => '',
				Setup::QUERY_VAR => '',
				'page_id'        => $page_id,
				'preview'        => 'true',
			),
			Private_Feed::get_instance()->get_feed_url( $admin )
		);

		$this->go_to( $url );

		$this->assertSame( 0, $this->owner(), 'The changed request should have no owner.' );
		$this->assertTrue( is_404(), 'The changed request should give a 404.' );
		$this->assertNotSame( $page_id, get_queried_object_id(), 'The private page should not load.' );
	}

	/**
	 * A Subscriber's private feed does not list events they cannot read.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_private_feed_respects_capabilities(): void {
		$this->use_pretty_permalinks();

		$this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_title'  => 'Private Board Meeting',
			)
		);

		$subscriber = $this->factory->user->create( array( 'role' => 'subscriber' ) );

		$this->go_to( Private_Feed::get_instance()->get_feed_url( $subscriber ) );

		$this->assertSame( $subscriber, $this->owner(), 'The private feed should be built as its owner.' );
		$this->assertSame(
			'private',
			Private_Feed::get_instance()->as_owner( array( Cache::get_instance(), 'get_cacheability' ) ),
			'A private feed should never be cached as public, even when it lists only public events.'
		);
		$this->assertStringNotContainsString(
			'Private Board Meeting',
			Private_Feed::get_instance()->as_owner( array( Setup::get_instance(), 'get_ics_body' ) ),
			'A Subscriber should not see a private event they cannot read.'
		);
	}

	/**
	 * Coverage for get_feed_url method.
	 *
	 * @covers ::get_feed_url
	 *
	 * @return void
	 */
	public function test_get_feed_url(): void {
		global $wp_rewrite;

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();

		$wp_rewrite->set_permalink_structure( '' );

		$this->assertSame( '', $instance->get_feed_url( $user_id ), 'Plain permalinks have no private feed URL.' );

		$this->use_pretty_permalinks();

		$this->assertSame(
			home_url( sprintf( '/private/%s/feed/ical/', Feed_Token::get_instance()->get_key( $user_id ) ) ),
			$instance->get_feed_url( $user_id ),
			'Failed to assert the private feed URL.'
		);
		$this->assertSame( '', $instance->get_feed_url( 0 ), 'A logged-out visitor has no private feed URL.' );

		$wp_rewrite->set_permalink_structure( '/index.php/%postname%/' );
		$instance->register_rules();
		$wp_rewrite->flush_rules();

		$this->assertSame(
			home_url( sprintf( '/index.php/private/%s/feed/ical/', Feed_Token::get_instance()->get_key( $user_id ) ) ),
			$instance->get_feed_url( $user_id ),
			'With index permalinks the URL should start with index.php, like core feed links.'
		);

		// Without PATH_INFO, as on many servers.
		$this->go_to( $instance->get_feed_url( $user_id ) );

		$this->assertTrue( $instance->is_private_request(), 'The index permalink URL should reach the private feed.' );
		$this->assertSame( $user_id, $this->owner(), 'The index permalink URL should be built as its owner.' );
		$this->assertSame( '', $instance->get_feed_url( PHP_INT_MAX ), 'A missing user has no private feed URL.' );
	}
}
