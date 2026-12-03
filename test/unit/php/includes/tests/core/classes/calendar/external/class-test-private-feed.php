<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Private_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Private_Feed;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Tests\Base;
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
				'name'     => 'show_user_profile',
				'priority' => 20,
				'callback' => array( $instance, 'profile_fields' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'edit_user_profile',
				'priority' => 20,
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
	 * The rules for the sitewide feed and for single events are registered.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rules
	 * @covers ::add_rule
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_register_rules(): void {
		global $wp_rewrite;

		$this->use_pretty_permalinks();

		$rules = $wp_rewrite->wp_rewrite_rules();

		$this->assertSame(
			'index.php?feed=$matches[2]&' . Setup::QUERY_VAR . '=$matches[2]&gatherpress_calendar_token=$matches[1]',
			$rules['private/([A-Za-z0-9]{32})/feed/(ical)/?$'] ?? '',
			'Failed to assert that the sitewide private feed rule is registered.'
		);
		$this->assertSame(
			'index.php?gatherpress_event=$matches[1]&gatherpress_calendar_token=$matches[2]&'
				. Setup::QUERY_VAR . '=$matches[3]',
			$rules['event/([^/]+)/private/([A-Za-z0-9]{32})/(ical)/?$'] ?? '',
			'Failed to assert that the single event private feed rule is registered.'
		);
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
			'Failed to assert that the token query var is allowed.'
		);
	}

	/**
	 * A token is created on first use, kept, and only made on request.
	 *
	 * @since TBD
	 *
	 * @covers ::get_token
	 * @covers ::regenerate_token
	 * @covers ::is_well_formed
	 *
	 * @return void
	 */
	public function test_get_token(): void {
		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();

		$this->assertSame( '', $instance->get_token( $user_id, false ), 'A new user should have no token yet.' );

		$token = $instance->get_token( $user_id );

		$this->assertTrue( $instance->is_well_formed( $token ), 'The token should be 32 letters and digits.' );
		$this->assertSame( $token, $instance->get_token( $user_id ), 'The token should be kept between calls.' );
		$this->assertSame( '', $instance->get_token( PHP_INT_MAX ), 'A missing user should get no token.' );
	}

	/**
	 * Coverage for is_well_formed method.
	 *
	 * @covers ::is_well_formed
	 *
	 * @return void
	 */
	public function test_is_well_formed(): void {
		$instance = Private_Feed::get_instance();

		$this->assertTrue( $instance->is_well_formed( str_repeat( 'aB3', 10 ) . 'xy' ), 'Failed on a valid token.' );
		$this->assertFalse( $instance->is_well_formed( str_repeat( 'a', 31 ) ), 'Failed on a short token.' );
		$this->assertFalse( $instance->is_well_formed( str_repeat( 'a', 31 ) . '-' ), 'Failed on a symbol.' );
		$this->assertFalse( $instance->is_well_formed( '' ), 'Failed on an empty string.' );
	}

	/**
	 * A token leads to its user; anything else leads nowhere.
	 *
	 * @since TBD
	 *
	 * @covers ::get_user_id_by_token
	 * @covers ::regenerate_token
	 *
	 * @return void
	 */
	public function test_get_user_id_by_token(): void {
		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();
		$token    = $instance->get_token( $user_id );

		$this->assertSame( $user_id, $instance->get_user_id_by_token( $token ), 'The token should find its user.' );
		$this->assertSame( 0, $instance->get_user_id_by_token( strtoupper( $token ) ), 'The token is case sensitive.' );
		$this->assertSame( 0, $instance->get_user_id_by_token( 'not-a-token' ), 'A malformed token finds nobody.' );
		$this->assertSame(
			0,
			$instance->get_user_id_by_token( str_repeat( 'a', 32 ) ),
			'An unknown token finds nobody.'
		);

		$new_token = $instance->regenerate_token( $user_id );

		$this->assertNotSame( $token, $new_token, 'Regenerating should give a different token.' );
		$this->assertSame( 0, $instance->get_user_id_by_token( $token ), 'The old token should stop working.' );
		$this->assertSame( $user_id, $instance->get_user_id_by_token( $new_token ), 'The new token should work.' );
	}

	/**
	 * Builds a WP instance as it stands after a rule matched.
	 *
	 * @since TBD
	 *
	 * @param string $matched_rule The matched rule.
	 * @param string $token        Token query var.
	 *
	 * @return WP The request.
	 */
	private function get_request( string $matched_rule, string $token ): WP {
		$wp               = new WP();
		$wp->matched_rule = $matched_rule;
		$wp->query_vars   = array(
			'feed'                  => 'ical',
			Setup::QUERY_VAR        => 'ical',
			Private_Feed::QUERY_VAR => $token,
		);

		return $wp;
	}

	/**
	 * A token URL runs as the token's owner.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_sets_the_user(): void {
		$this->use_pretty_permalinks();

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();
		$wp       = $this->get_request( 'private/([A-Za-z0-9]{32})/feed/(ical)/?$', $instance->get_token( $user_id ) );

		$instance->authenticate( $wp );

		$this->assertSame( $user_id, get_current_user_id(), 'The request should run as the token owner.' );
		$this->assertArrayNotHasKey( Private_Feed::QUERY_VAR, $wp->query_vars, 'The token should leave the query.' );
		$this->assertSame( 'ical', $wp->query_vars['feed'], 'The feed query should stay as it was.' );
	}

	/**
	 * A token in the query string of any other URL logs nobody in.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_ignores_other_rules(): void {
		$this->use_pretty_permalinks();

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();
		$wp       = $this->get_request( '([^/]+)(?:/([0-9]+))?/?$', $instance->get_token( $user_id ) );

		$instance->authenticate( $wp );

		$this->assertSame( 0, get_current_user_id(), 'A token on another URL should log nobody in.' );
		$this->assertArrayNotHasKey( Private_Feed::QUERY_VAR, $wp->query_vars, 'The token should leave the query.' );
	}

	/**
	 * An unknown token gets a 404.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_unknown_token(): void {
		$this->use_pretty_permalinks();

		$wp = $this->get_request( 'private/([A-Za-z0-9]{32})/feed/(ical)/?$', str_repeat( 'a', 32 ) );

		Private_Feed::get_instance()->authenticate( $wp );

		$this->assertSame( 0, get_current_user_id(), 'An unknown token should log nobody in.' );
		$this->assertSame( array( 'error' => '404' ), $wp->query_vars, 'An unknown token should give a 404.' );
	}

	/**
	 * Without a token, the request is left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::authenticate
	 *
	 * @return void
	 */
	public function test_authenticate_without_token(): void {
		$wp             = new WP();
		$wp->query_vars = array( 'feed' => 'ical' );

		Private_Feed::get_instance()->authenticate( $wp );

		$this->assertSame( array( 'feed' => 'ical' ), $wp->query_vars, 'The query should be untouched.' );
		$this->assertSame( 0, get_current_user_id(), 'Nobody should be logged in.' );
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
		$url   = Private_Feed::get_instance()->get_feed_url( $admin );

		$this->go_to( $url );

		$this->assertSame( $admin, get_current_user_id(), 'The private feed should run as its owner.' );
		$this->assertTrue( is_feed( Setup::ICAL_SLUG ), 'The private feed should be an iCal feed.' );
		$this->assertStringContainsString(
			'Private Board Meeting',
			Setup::get_instance()->get_ics_body(),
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

		$this->assertSame( $subscriber, get_current_user_id(), 'The private feed should run as its owner.' );
		$this->assertStringNotContainsString(
			'Private Board Meeting',
			Setup::get_instance()->get_ics_body(),
			'A Subscriber should not see a private event they cannot read.'
		);
	}

	/**
	 * Coverage for get_feed_url method.
	 *
	 * @covers ::get_feed_url
	 * @covers ::get_url_token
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
			home_url( sprintf( '/private/%s/feed/ical/', $instance->get_token( $user_id ) ) ),
			$instance->get_feed_url( $user_id ),
			'Failed to assert the private feed URL.'
		);
	}

	/**
	 * Coverage for get_event_url method.
	 *
	 * @covers ::get_event_url
	 * @covers ::get_url_token
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_get_event_url(): void {
		$this->use_pretty_permalinks();

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$event_id = $this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_name'   => 'board-meeting',
			)
		);
		$url      = $instance->get_event_url( get_post( $event_id ), $user_id );

		$this->assertSame(
			home_url( sprintf( '/event/board-meeting/private/%s/ical/', $instance->get_token( $user_id ) ) ),
			$url,
			'Failed to assert the private event URL.'
		);
		$this->assertSame(
			'',
			$instance->get_event_url( get_post( $this->factory->post->create() ), $user_id ),
			'A post that is not an event has no private event URL.'
		);

		$this->go_to( $url );

		$this->assertSame( $user_id, get_current_user_id(), 'The private event URL should run as its owner.' );
		$this->assertSame( $event_id, get_queried_object_id(), 'The private event URL should query the event.' );
	}

	/**
	 * The profile shows the address only to its owner.
	 *
	 * @since TBD
	 *
	 * @covers ::profile_fields
	 *
	 * @return void
	 */
	public function test_profile_fields(): void {
		$this->use_pretty_permalinks();

		$instance = Private_Feed::get_instance();
		$admin    = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$other    = $this->factory->user->create();

		wp_set_current_user( $admin );

		$output = $this->capture_profile( $admin );

		$this->assertStringContainsString(
			$instance->get_feed_url( $admin ),
			$output,
			'The owner should see the address.'
		);
		$this->assertStringContainsString(
			Private_Feed::REGENERATE_FIELD,
			$output,
			'The owner can replace the address.'
		);

		$output = $this->capture_profile( $other );

		$this->assertStringNotContainsString( '/private/', $output, 'Another user\'s address should stay hidden.' );
		$this->assertSame(
			'',
			$instance->get_token( $other, false ),
			'Viewing another profile should create no token.'
		);
		$this->assertStringContainsString(
			Private_Feed::REGENERATE_FIELD,
			$output,
			'An editor can replace the address.'
		);
	}

	/**
	 * Renders the profile section for a user.
	 *
	 * @since TBD
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string The rendered section.
	 */
	private function capture_profile( int $user_id ): string {
		ob_start();
		Private_Feed::get_instance()->profile_fields( get_userdata( $user_id ) );

		return (string) ob_get_clean();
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
		$instance = Private_Feed::get_instance();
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
			'_wpnonce'                     => 'invalid',
			Private_Feed::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $user_id );

		$this->assertSame( $token, $instance->get_token( $user_id ), 'An invalid nonce should keep the token.' );

		$input = array(
			'_wpnonce'                     => wp_create_nonce( 'update-user_' . $user_id ),
			Private_Feed::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $user_id );

		$this->assertNotSame( $token, $instance->get_token( $user_id ), 'A ticked box should replace the token.' );

		$other = $this->factory->user->create();
		$token = $instance->get_token( $other );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$input = array(
			'_wpnonce'                     => wp_create_nonce( 'update-user_' . $other ),
			Private_Feed::REGENERATE_FIELD => '1',
		);
		$instance->save_profile_fields( $other );

		$this->assertSame(
			$token,
			$instance->get_token( $other ),
			'Someone who cannot edit the user should not replace it.'
		);
	}

	/**
	 * Registers an event-supporting post type for a test.
	 *
	 * @since TBD
	 *
	 * @param string     $post_type Post type name.
	 * @param array|bool $rewrite   Rewrite settings.
	 *
	 * @return void
	 */
	private function register_event_type( string $post_type, $rewrite ): void {
		register_post_type(
			$post_type,
			array(
				'public'   => true,
				'supports' => array( 'title', Event::SUPPORT ),
				'rewrite'  => $rewrite,
			)
		);
	}

	/**
	 * Gives a fresh instance's registered rules for the current post types.
	 *
	 * @since TBD
	 *
	 * @return array<string, string> The rules, keyed by regex.
	 */
	private function get_fresh_rules(): array {
		$reflection = new \ReflectionClass( Private_Feed::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty( 'rules' );

		$property->setAccessible( true );
		$instance->register_rules();

		return $property->getValue( $instance );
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
		$event_types = get_post_types_by_support( Event::SUPPORT );

		foreach ( $event_types as $post_type ) {
			remove_post_type_support( $post_type, Event::SUPPORT );
		}

		$rules = $this->get_fresh_rules();

		foreach ( $event_types as $post_type ) {
			add_post_type_support( $post_type, Event::SUPPORT );
		}

		$this->assertSame( array(), $rules, 'No event post types should mean no rules.' );
	}

	/**
	 * An event type without rewrites gets no single event rule, and one with
	 * `with_front` follows the permalink front.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rules
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_register_rules_rewrite_bases(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/blog/%postname%/' );
		$this->register_event_type( 'gatherpress_pf_none', false );
		$this->register_event_type(
			'gatherpress_pf_front',
			array(
				'slug'       => 'pf-front',
				'with_front' => true,
			)
		);

		$rules = $this->get_fresh_rules();

		unregister_post_type( 'gatherpress_pf_none' );
		unregister_post_type( 'gatherpress_pf_front' );

		$this->assertArrayHasKey(
			'blog/pf-front/([^/]+)/private/([A-Za-z0-9]{32})/(ical)/?$',
			$rules,
			'A with_front post type should get its rule after the permalink front.'
		);
		$this->assertCount(
			0,
			array_filter(
				array_values( $rules ),
				static function ( string $query ): bool {
					return str_contains( $query, 'gatherpress_pf_none=' );
				}
			),
			'A post type without rewrites should get no rule.'
		);
	}

	/**
	 * The event URL is empty without pretty permalinks or rewrites.
	 *
	 * @since TBD
	 *
	 * @covers ::get_event_url
	 *
	 * @return void
	 */
	public function test_get_event_url_without_a_url(): void {
		global $wp_rewrite;

		$instance = Private_Feed::get_instance();
		$user_id  = $this->factory->user->create();
		$event_id = $this->create_upcoming_event( array() );

		$wp_rewrite->set_permalink_structure( '' );

		$this->assertSame(
			'',
			$instance->get_event_url( get_post( $event_id ), $user_id ),
			'Plain permalinks have no private event URL.'
		);

		$this->use_pretty_permalinks();
		$this->register_event_type( 'gatherpress_pf_none', false );

		$post = get_post( $this->factory->post->create( array( 'post_type' => 'gatherpress_pf_none' ) ) );
		$url  = $instance->get_event_url( $post, $user_id );

		unregister_post_type( 'gatherpress_pf_none' );

		$this->assertSame( '', $url, 'An event type without rewrites has no private event URL.' );
	}
}
