<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Endpoint.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External\Endpoint;
use GatherPress\Core\Calendar\External\Redirect;
use GatherPress\Core\Calendar\External\Template;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Endpoint.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Endpoint
 * @group              endpoints
 */
class Test_Endpoint extends Base {

	/**
	 * Permalink structure before the test.
	 *
	 * @since 0.37.0
	 *
	 * @var string
	 */
	private string $permalink_structure = '';

	/**
	 * Saves the permalink structure.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wp_rewrite;

		parent::set_up();

		$this->permalink_structure = (string) $wp_rewrite->permalink_structure;
	}

	/**
	 * Unregisters the test objects and restores the permalink structure.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wp_rewrite;

		unregister_post_type( 'gatherpress_front_pt' );
		unregister_taxonomy( 'gatherpress_front_tax' );

		if ( $wp_rewrite->permalink_structure !== $this->permalink_structure ) {
			$wp_rewrite->set_permalink_structure( $this->permalink_structure );
		}

		parent::tear_down();
	}

	/**
	 * Coverage for __construct method.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			$query_var,
			$instance->query_var,
			'Failed to assert that query_var is persisted.'
		);
		$this->assertSame(
			get_post_type_object( $post_type ),
			$instance->type_object,
			'Failed to assert that type_object is persisted.'
		);
		$this->assertSame(
			$callback,
			$instance->validation_callback,
			'Failed to assert that validation_callback is persisted.'
		);
		$this->assertSame(
			$types,
			$instance->types,
			'Failed to assert that endpoint types are persisted.'
		);
		$this->assertSame(
			$reg_ex,
			$instance->reg_ex,
			'Failed to assert that reg_ex is persisted.'
		);
		$this->assertSame(
			'post_type',
			$instance->object_type,
			'Failed to assert that object_type is set by default.'
		);
	}

	/**
	 * Coverage for get_regex_pattern method.
	 *
	 * @covers ::get_regex_pattern
	 *
	 * @return void
	 */
	public function test_get_regex_pattern(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		// Regular expression to match singular event endpoints.
		// Example: 'event/my-sample-event/(custom-endpoint)(/)'.
		$reg_ex   = '%s/([^/]+)/(%s)/?$';
		$instance = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			'event/([^/]+)/(endpoint_template_1|endpoint_template_2|endpoint_redirect_1)/?$',
			Utility::invoke_hidden_method( $instance, 'get_regex_pattern' ),
			'Failed to assert that the generated regex pattern matches.'
		);
	}

	/**
	 * Coverage for get_rewrite_atts method.
	 *
	 * @covers ::get_rewrite_atts
	 *
	 * @return void
	 */
	public function test_get_rewrite_atts(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			array(
				'post_type' => 'gatherpress_event',
				'name'      => '$matches[1]',
				'query_var' => '$matches[2]',
			),
			$instance->get_rewrite_atts(),
			'Failed to assert that rewrite attributes match.'
		);
	}

	/**
	 * The requested post or term is found whatever its type's own query var is.
	 *
	 * @since TBD
	 *
	 * @covers ::get_object_atts
	 *
	 * @return void
	 */
	public function test_get_object_atts(): void {
		$cases = array(
			'a renamed query var'                 => array( 'meetup', false, 'name' ),
			'a disabled query var'                => array( false, false, 'name' ),
			'a hierarchical type'                 => array( 'meetup', true, 'meetup' ),
			'a hierarchical type, var turned off' => array( false, true, 'pagename' ),
		);
		$types = array( new Template( 'ical', static fn(): array => array() ) );

		try {
			foreach ( $cases as $label => list( $query_var, $hierarchical, $expected ) ) {
				register_post_type(
					'gp_renamed',
					array(
						'public'       => true,
						'query_var'    => $query_var,
						'hierarchical' => $hierarchical,
					)
				);

				$this->assertSame(
					array(
						'post_type' => 'gp_renamed',
						$expected   => '$matches[1]',
					),
					Utility::invoke_hidden_method(
						new Endpoint( 'query_var', 'gp_renamed', '__return_true', $types, 'reg_ex' ),
						'get_object_atts'
					),
					sprintf( 'Unexpected attributes for %s.', $label )
				);

				unregister_post_type( 'gp_renamed' );
			}
		} finally {
			unregister_post_type( 'gp_renamed' );
		}

		$this->assertSame(
			array(
				'taxonomy' => 'category',
				'term'     => '$matches[1]',
			),
			Utility::invoke_hidden_method(
				new Endpoint( 'query_var', 'category', '__return_true', $types, 'reg_ex', 'taxonomy' ),
				'get_object_atts'
			),
			'A taxonomy should not use its own query var, which is category_name here.'
		);
	}

	/**
	 * Coverage for maybe_flush_rewrite_rules method.
	 *
	 * @covers ::maybe_flush_rewrite_rules
	 *
	 * @return void
	 */
	public function test_maybe_flush_rewrite_rules(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		// Regular expression to match singular event endpoints.
		// Example: 'event/my-sample-event/(custom-endpoint)(/)'.
		$reg_ex   = '%s/([^/]+)/(%s)/?$';
		$instance = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);
		// Registration is no longer a constructor side effect — call init()
		// explicitly so add_rewrite_rule() runs and the rule is present in
		// the rebuilt rule set after flush_rewrite_rules() below.
		$instance->init();

		// Build the regular expression pattern and target URL for this endpoint.
		$reg_ex_pattern = Utility::invoke_hidden_method( $instance, 'get_regex_pattern' );
		$rewrite_url    = add_query_arg( $instance->get_rewrite_atts(), 'index.php' );

		// First scenario: the rewrite_rules option holds a stale rule for this
		// pattern (or no rule at all). maybe_flush_rewrite_rules() should
		// delete the option so WP rebuilds the rules on the next request — the
		// project moved off the custom `gatherpress_flush_rewrite_rules_flag`
		// in favor of this lighter pattern (see Setup::schedule_rewrite_flush).
		update_option( 'rewrite_rules', array( $reg_ex_pattern => 'stale-target' ) );
		Utility::invoke_hidden_method( $instance, 'maybe_flush_rewrite_rules', array( $reg_ex_pattern, $rewrite_url ) );
		$this->assertFalse(
			get_option( 'rewrite_rules' ),
			'rewrite_rules option should be deleted when the stored rule diverges from the desired target.'
		);

		// Repopulate as if WP had flushed and re-saved.
		flush_rewrite_rules( false );
		$this->assertContains(
			$reg_ex_pattern,
			array_keys( get_option( 'rewrite_rules' ) ),
			'GatherPress rewrite rule should be present after flush.'
		);
		$this->assertSame(
			$rewrite_url,
			get_option( 'rewrite_rules' )[ $reg_ex_pattern ],
			'Stored target should match the freshly generated rewrite_url.'
		);

		// Second scenario: the rewrite_rules option already matches the
		// desired target. maybe_flush_rewrite_rules() should be a no-op.
		Utility::invoke_hidden_method( $instance, 'maybe_flush_rewrite_rules', array( $reg_ex_pattern, $rewrite_url ) );
		$this->assertSame(
			$rewrite_url,
			get_option( 'rewrite_rules' )[ $reg_ex_pattern ] ?? null,
			'rewrite_rules option should be left untouched when the stored rule already matches.'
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
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			array(
				'apples',
				'oranges',
				'query_var',
			),
			$instance->allow_query_vars( array( 'apples', 'oranges' ) ),
			'Failed to assert that merged query variables match.'
		);
	}

	/**
	 * Coverage for has_feed method.
	 *
	 * @covers ::has_feed
	 *
	 * @return void
	 */
	public function test_has_feed(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertEmpty(
			$instance->has_feed(),
			'Failed to assert, endpoint is not for feeds.'
		);

		$types    = array(
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex   = 'reg_ex/feed/';
		$instance = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertEmpty(
			$instance->has_feed(),
			'Failed to assert, endpoint is for feeds, but has no Template type.'
		);

		$types    = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
		);
		$reg_ex   = 'reg_ex/feed/';
		$instance = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			'endpoint_template_1',
			$instance->has_feed(),
			'Failed to assert, that feed template is found.'
		);
	}

	/**
	 * Coverage for is_valid_query method.
	 *
	 * @covers ::is_valid_query
	 *
	 * @return void
	 */
	public function test_is_valid_query(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = '__return_true';
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->mock->wp(
			array(
				'query_vars' => array(
					$query_var => 'endpoint_template_1',
				),
			)
		);

		$this->assertTrue(
			$instance->is_valid_query(),
			'Failed to validate the prepared query.'
		);

		$callback   = '__return_false';
		$instance_2 = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertFalse(
			$instance_2->is_valid_query(),
			'Failed to validate the prepared query.'
		);
		$this->mock->wp()->reset();

		$this->mock->wp(
			array(
				'is_category' => true,
				'query_vars'  => array(
					'cat' => 'category-slug',
				),
			)
		);

		$this->assertFalse(
			$instance->is_valid_query(),
			'Failed to validate the prepared query.'
		);

		$this->mock->wp()->reset();
	}

	/**
	 * A feed endpoint answers `?feed=ical` without its query var, and nothing else does.
	 *
	 * @since TBD
	 *
	 * @covers ::is_valid_query
	 * @covers ::get_requested_slug
	 * @covers ::template_redirect
	 *
	 * @return void
	 */
	public function test_feed_requested_with_a_query_string(): void {
		$cases = array(
			'a feed endpoint'             => array( 'reg_ex/feed/', array( 'feed' => 'ical' ), true ),
			'another feed'                => array( 'reg_ex/feed/', array( 'feed' => 'rss2' ), false ),
			'a single endpoint'           => array( 'reg_ex', array( 'feed' => 'ical' ), false ),
			'a feed endpoint, junk slug'  => array(
				'reg_ex/feed/',
				array(
					'feed'                 => 'ical',
					'gatherpress_calendar' => 'junk',
				),
				false,
			),
			'a feed endpoint, array slug' => array(
				'reg_ex/feed/',
				array(
					'feed'                 => 'ical',
					'gatherpress_calendar' => array( 'x' ),
				),
				false,
			),
		);

		foreach ( $cases as $label => list( $reg_ex, $query_vars, $activates ) ) {
			$template       = $this->getMockBuilder( Template::class )
				->disableOriginalConstructor()
				->onlyMethods( array( 'activate' ) )
				->getMock();
			$template->slug = 'ical';
			$template->expects( $activates ? $this->once() : $this->never() )->method( 'activate' );

			$instance = new Endpoint(
				'gatherpress_calendar',
				'gatherpress_event',
				'__return_true',
				array( $template ),
				$reg_ex
			);

			$this->mock->wp( array( 'query_vars' => $query_vars ) );

			// Only a feed with no slug of its own is valid; junk is valid and finds no type.
			$this->assertSame(
				'junk' === ( $query_vars['gatherpress_calendar'] ?? '' ) || $activates,
				$instance->is_valid_query(),
				sprintf( 'Failed to assert the query of %s.', $label )
			);

			$instance->template_redirect();

			$this->mock->wp()->reset();
		}
	}

	/**
	 * Coverage for get_slugs method.
	 *
	 * @covers ::get_slugs
	 *
	 * @return void
	 */
	public function test_get_slugs(): void {
		$query_var = 'query_var';
		$post_type = 'gatherpress_event';
		$callback  = function () {};
		$types     = array(
			new Template( 'endpoint_template_1', $callback ),
			new Template( 'endpoint_template_2', $callback ),
			new Redirect( 'endpoint_redirect_1', $callback ),
		);
		$reg_ex    = 'reg_ex';
		$instance  = new Endpoint(
			$query_var,
			$post_type,
			$callback,
			$types,
			$reg_ex,
		);

		$this->assertSame(
			array(
				'endpoint_template_1',
				'endpoint_template_2',
				'endpoint_redirect_1',
			),
			Utility::invoke_hidden_method( $instance, 'get_slugs' ),
			'Failed to assert that endpoint slugs match.'
		);

		// With an entity filter, only matching subclass slugs are returned.
		$this->assertSame(
			array( 'endpoint_template_1', 'endpoint_template_2' ),
			array_values( Utility::invoke_hidden_method( $instance, 'get_slugs', array( Template::class ) ) ),
			'Filtering by Template class should return only Template slugs.'
		);
		$this->assertSame(
			array( 'endpoint_redirect_1' ),
			array_values( Utility::invoke_hidden_method( $instance, 'get_slugs', array( Redirect::class ) ) ),
			'Filtering by Redirect class should return only Redirect slugs.'
		);
	}

	/**
	 * Coverage for init method — confirms the public method registers a
	 * rewrite rule, hooks query_vars, and hooks template_redirect.
	 *
	 * @covers ::init
	 *
	 * @return void
	 */
	public function test_init_registers_rule_and_hooks(): void {
		$query_var = 'gatherpress_test_init';
		$callback  = function () {};
		$types     = array( new Template( 'endpoint_template_1', $callback ) );
		$reg_ex    = '%s/([^/]+)/(%s)/?$';

		remove_all_filters( 'query_vars' );
		remove_all_actions( 'template_redirect' );
		delete_option( 'rewrite_rules' );

		$instance = new Endpoint(
			$query_var,
			'gatherpress_event',
			$callback,
			$types,
			$reg_ex,
		);
		// Construction stores the validated args; init() does the actual
		// hook + rewrite-rule registration. Caller-explicit so SonarCloud
		// (php:S1848) doesn't flag "instantiate for side effects".
		$instance->init();

		// Verify the rule, query_vars filter, and template_redirect action all registered globally.
		global $wp_rewrite;
		$pattern = Utility::invoke_hidden_method( $instance, 'get_regex_pattern' );
		$this->assertArrayHasKey(
			$pattern,
			$wp_rewrite->extra_rules_top,
			'init() should add the generated rewrite rule with `top` priority.'
		);

		$this->assertTrue(
			has_filter( 'query_vars', array( $instance, 'allow_query_vars' ) ) > 0,
			'init() should hook allow_query_vars onto query_vars.'
		);
		$this->assertTrue(
			has_action( 'template_redirect', array( $instance, 'template_redirect' ) ) > 0,
			'init() should hook template_redirect.'
		);
	}

	/**
	 * Coverage for is_valid_registration when called before `init` fires.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_bails_before_init(): void {
		global $wp_actions;
		$saved = $wp_actions['init'] ?? 0;
		// Temporarily reset the init counter so is_valid_registration() takes
		// the pre-init bail branch; the real value is restored below.
		$wp_actions['init'] = 0; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Suppress the E_USER_WARNING that wp_trigger_error() raises on the
		// pre-init bail — the warning is expected and the test asserts the
		// registration was skipped.
		$instance = @new Endpoint( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'gatherpress_pre_init',
			'gatherpress_event',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'reg_ex',
		);

		$wp_actions['init'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertEndpointDidNotRegister(
			$instance,
			'Endpoint should not register when init has not fired yet.'
		);
	}

	/**
	 * Coverage for is_valid_registration with an empty types list.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_bails_on_empty_types(): void {
		$instance = @new Endpoint( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'gatherpress_empty_types',
			'gatherpress_event',
			function () {},
			array(),
			'reg_ex',
		);

		$this->assertEndpointDidNotRegister(
			$instance,
			'Empty types array should short-circuit registration.'
		);
	}

	/**
	 * Coverage for is_valid_registration with an unsupported object_type.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_bails_on_unsupported_object_type(): void {
		$instance = @new Endpoint( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'gatherpress_bad_object',
			'gatherpress_event',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'reg_ex',
			'option',
		);

		$this->assertEndpointDidNotRegister(
			$instance,
			'Unsupported object_type should short-circuit registration.'
		);
	}

	/**
	 * Coverage for is_valid_registration with the `sitewide` object_type —
	 * the switch returns true early without resolving a type_object. Direct
	 * invocation since the Sitewide_Feed instance Calendar\Setup creates
	 * during bootstrap runs before the xdebug coverage tracer is active.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_accepts_sitewide(): void {
		// Build a bare Endpoint then drive `is_valid_registration` through
		// reflection with object_type='sitewide'.
		$callback = function () {};
		$endpoint = new Endpoint(
			'gatherpress_sitewide_direct',
			'gatherpress_event',
			$callback,
			array( new Template( 'foo', $callback ) ),
			'reg_ex',
		);
		$result   = Utility::invoke_hidden_method(
			$endpoint,
			'is_valid_registration',
			array( '', array( new Template( 'foo', $callback ) ), 'sitewide' )
		);
		$this->assertTrue(
			$result,
			'is_valid_registration should return true early for the sitewide object_type.'
		);
	}

	/**
	 * Coverage for is_valid_registration with the `taxonomy` object_type.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_resolves_taxonomy(): void {
		$instance = new Endpoint(
			'query_var',
			'gatherpress_topic',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'reg_ex',
			'taxonomy',
		);

		$this->assertSame(
			get_taxonomy( 'gatherpress_topic' ),
			$instance->type_object,
			'Taxonomy object_type should populate type_object via get_taxonomy().'
		);
		$this->assertSame(
			'taxonomy',
			$instance->object_type,
			'object_type should be persisted as taxonomy.'
		);
	}

	/**
	 * Coverage for is_valid_registration when the post type doesn't exist.
	 *
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_is_valid_registration_bails_when_type_object_missing(): void {
		$instance = @new Endpoint( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'gatherpress_missing_pt',
			'unregistered_post_type',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'reg_ex',
		);

		$this->assertEndpointDidNotRegister(
			$instance,
			'Unregistered post type should short-circuit registration.'
		);
	}

	/**
	 * An endpoint whose registration failed is left alone by init, rather than a fatal error.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::is_registered
	 *
	 * @return void
	 */
	public function test_init_skips_a_failed_registration(): void {
		$instance = @new Endpoint( // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'gatherpress_missing_pt',
			'unregistered_post_type',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'reg_ex',
		);

		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'is_registered' ) );
		$this->assertSame( $instance, $instance->init() );
		$this->assertFalse( has_filter( 'query_vars', array( $instance, 'allow_query_vars' ) ) );
		$this->assertFalse( has_action( 'template_redirect', array( $instance, 'template_redirect' ) ) );
	}

	/**
	 * A post type with rewrites disabled gets no rule, but its endpoint still answers as a query arg.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::is_registered
	 * @covers ::has_rewrites
	 * @covers ::is_valid_registration
	 *
	 * @return void
	 */
	public function test_init_without_rewrites(): void {
		global $wp_rewrite;

		register_post_type(
			'no_rewrite_pt',
			array(
				'public'  => true,
				'rewrite' => false,
			)
		);

		$rules    = $wp_rewrite->extra_rules_top;
		$instance = new Endpoint(
			'gatherpress_no_rewrite',
			'no_rewrite_pt',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'%s/([^/]+)/(%s)/?$',
		);

		try {
			$instance->init();

			$this->assertTrue( Utility::invoke_hidden_method( $instance, 'is_registered' ) );
			$this->assertFalse( Utility::invoke_hidden_method( $instance, 'has_rewrites' ) );
			$this->assertSame( $rules, $wp_rewrite->extra_rules_top, 'No rule is added.' );
			$this->assertSame(
				10,
				has_filter( 'query_vars', array( $instance, 'allow_query_vars' ) ),
				'The query var is allowed.'
			);
			$this->assertSame(
				10,
				has_action( 'template_redirect', array( $instance, 'template_redirect' ) ),
				'The endpoint answers requests.'
			);
		} finally {
			unregister_post_type( 'no_rewrite_pt' );

			$wp_rewrite->extra_rules_top = $rules;
		}
	}

	/**
	 * With plain permalinks, core leaves a post type's default `rewrite` as true, so the slug is its name.
	 *
	 * @since TBD
	 *
	 * @covers ::has_rewrites
	 * @covers ::add_rule
	 * @covers ::get_rewrite_slug
	 *
	 * @return void
	 */
	public function test_add_rule_with_default_rewrites_and_plain_permalinks(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '' );
		register_post_type( 'default_rewrite_pt', array( 'public' => true ) );

		$rules    = $wp_rewrite->extra_rules_top;
		$rewrite  = get_post_type_object( 'default_rewrite_pt' )->rewrite;
		$instance = new Endpoint(
			'gatherpress_default_rewrite',
			'default_rewrite_pt',
			function () {},
			array( new Template( 'foo', function () {} ) ),
			'%s/([^/]+)/(%s)/?$',
		);

		try {
			// What WordPress saves with plain permalinks, so there are no rules to outdate.
			update_option( 'rewrite_rules', '' );
			Utility::invoke_hidden_method( $instance, 'add_rule' );

			$added = array_diff_key( $wp_rewrite->extra_rules_top, $rules );

			$this->assertTrue( $rewrite, 'Core leaves the default as it is.' );
			$this->assertTrue( Utility::invoke_hidden_method( $instance, 'has_rewrites' ) );
			$this->assertSame( array( 'default_rewrite_pt/([^/]+)/(foo)/?$' ), array_keys( $added ) );
			$this->assertSame( '', get_option( 'rewrite_rules' ), 'The empty rules are left alone.' );
		} finally {
			unregister_post_type( 'default_rewrite_pt' );

			$wp_rewrite->extra_rules_top = $rules;
		}
	}

	/**
	 * Helper: assert that an Endpoint failed registration by checking the
	 * typed `query_var` property is uninitialized via reflection. Using the
	 * property directly throws "must not be accessed before initialization".
	 *
	 * @param Endpoint $instance The endpoint to inspect.
	 * @param string   $message  Assertion failure message.
	 *
	 * @return void
	 */
	private function assertEndpointDidNotRegister( Endpoint $instance, string $message ): void {
		$reflection = new \ReflectionProperty( $instance, 'query_var' );
		$this->assertFalse(
			$reflection->isInitialized( $instance ),
			$message
		);
	}

	/**
	 * Coverage for template_redirect — activates the matching endpoint type
	 * when the query is valid and the requested slug matches a registered type.
	 *
	 * @covers ::template_redirect
	 *
	 * @return void
	 */
	public function test_template_redirect_activates_matching_type(): void {
		$activated = false;

		$callback       = '__return_true';
		$template       = $this->getMockBuilder( Template::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'activate' ) )
			->getMock();
		$template->slug = 'endpoint_template_1';
		$template->expects( $this->once() )
			->method( 'activate' )
			->willReturnCallback(
				function () use ( &$activated ) {
					$activated = true;
				}
			);

		$instance = new Endpoint(
			'gatherpress_calendar',
			'gatherpress_event',
			$callback,
			array( $template ),
			'reg_ex',
		);

		$this->mock->wp(
			array(
				'query_vars' => array(
					'gatherpress_calendar' => 'endpoint_template_1',
				),
			)
		);

		$instance->template_redirect();

		$this->mock->wp()->reset();

		$this->assertTrue(
			$activated,
			'template_redirect() should call activate() on the matching endpoint type.'
		);
	}

	/**
	 * Coverage for template_redirect — short-circuits when the query is invalid.
	 *
	 * @covers ::template_redirect
	 *
	 * @return void
	 */
	public function test_template_redirect_bails_when_query_invalid(): void {
		$template       = $this->getMockBuilder( Template::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'activate' ) )
			->getMock();
		$template->slug = 'endpoint_template_1';
		$template->expects( $this->never() )->method( 'activate' );

		$instance = new Endpoint(
			'gatherpress_calendar',
			'gatherpress_event',
			'__return_false',
			array( $template ),
			'reg_ex',
		);

		$instance->template_redirect();

		// No assertions beyond the never() expectation above — PHPUnit reports it.
		$this->assertTrue( true, 'Reached end of test without calling activate().' );
	}

	/**
	 * Coverage for template_redirect — bails when the requested slug matches
	 * none of this endpoint's types.
	 *
	 * Every calendar endpoint shares one query var, so a request can pass this
	 * endpoint's validation while carrying another endpoint's slug. For example,
	 * `/event/my-event/outlook/?page=2&feed=x` 404s the singular query,
	 * `set_404()` keeps `is_feed`, and the sitewide feed endpoint (which only
	 * knows `ical`) validates. `?gatherpress_calendar=nope` gets here too.
	 *
	 * @covers ::template_redirect
	 *
	 * @return void
	 */
	public function test_template_redirect_bails_when_slug_unknown(): void {
		$template       = $this->getMockBuilder( Template::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'activate' ) )
			->getMock();
		$template->slug = 'endpoint_template_1';
		$template->expects( $this->never() )->method( 'activate' );

		$instance = new Endpoint(
			'gatherpress_calendar',
			'gatherpress_event',
			'__return_true',
			array( $template ),
			'reg_ex',
		);

		$this->mock->wp(
			array(
				'query_vars' => array(
					'gatherpress_calendar' => 'outlook',
				),
			)
		);

		$instance->template_redirect();

		$this->mock->wp()->reset();

		// No assertions beyond the never() expectation above — PHPUnit reports it.
		$this->assertTrue( true, 'Reached end of test without calling activate().' );
	}

	/**
	 * Coverage for get_rewrite_base when a post type uses the permalink front.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_rewrite_base
	 * @covers ::get_rewrite_slug
	 *
	 * @return void
	 */
	public function test_get_rewrite_base_adds_permalink_front_for_posts(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/blog/%postname%/' );
		register_post_type(
			'gatherpress_front_pt',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'meetup' ),
			)
		);

		$instance = new Endpoint(
			'query_var',
			'gatherpress_front_pt',
			'__return_true',
			array( new Template( 'ical', '__return_empty_array' ) ),
			'%s/([^/]+)/(%s)/?$',
		);
		$pattern  = Utility::invoke_hidden_method( $instance, 'get_regex_pattern' );
		$post_id  = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_front_pt',
				'post_name'   => 'my-event',
				'post_status' => 'publish',
			)
		);

		$this->assertSame(
			'blog/meetup/([^/]+)/(ical)/?$',
			$pattern,
			'Failed to assert that with_front adds the permalink front.'
		);
		$this->assert_pattern_matches_link( $pattern, trailingslashit( (string) get_permalink( $post_id ) ) . 'ical/' );
	}

	/**
	 * Coverage for get_rewrite_base when a taxonomy uses the permalink front.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_get_rewrite_base_adds_permalink_front_for_terms(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/blog/%postname%/' );
		register_taxonomy(
			'gatherpress_front_tax',
			'post',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'group' ),
			)
		);

		$instance = new Endpoint(
			'query_var',
			'gatherpress_front_tax',
			'__return_true',
			array( new Template( 'ical', '__return_empty_array' ) ),
			'%s/([^/]+)/feed/(%s)/?$',
			'taxonomy',
		);
		$pattern  = Utility::invoke_hidden_method( $instance, 'get_regex_pattern' );
		$term_id  = $this->factory->term->create(
			array(
				'taxonomy' => 'gatherpress_front_tax',
				'slug'     => 'book-club',
			)
		);

		$this->assertSame(
			'blog/group/([^/]+)/feed/(ical)/?$',
			$pattern,
			'Failed to assert that with_front adds the permalink front for a taxonomy.'
		);
		$this->assert_pattern_matches_link(
			$pattern,
			(string) get_term_feed_link( $term_id, 'gatherpress_front_tax', 'ical' )
		);
	}

	/**
	 * Coverage for get_rewrite_base without the permalink front.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_get_rewrite_base_uses_root_without_front(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/index.php/blog/%postname%/' );

		$instance = new Endpoint(
			'query_var',
			'gatherpress_event',
			'__return_true',
			array( new Template( 'ical', '__return_empty_array' ) ),
			'%s/([^/]+)/(%s)/?$',
		);

		$this->assertSame(
			'index.php/event/([^/]+)/(ical)/?$',
			Utility::invoke_hidden_method( $instance, 'get_regex_pattern' ),
			'Failed to assert that a post type without with_front starts at the permalink root.'
		);
	}

	/**
	 * Coverage for get_rewrite_base when the rewrite settings lack with_front.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_rewrite_base
	 *
	 * @return void
	 */
	public function test_get_rewrite_base_defaults_to_permalink_front(): void {
		global $wp_rewrite;

		$wp_rewrite->set_permalink_structure( '/blog/%postname%/' );
		register_post_type(
			'gatherpress_front_pt',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'meetup' ),
			)
		);

		$instance = new Endpoint(
			'query_var',
			'gatherpress_front_pt',
			'__return_true',
			array( new Template( 'ical', '__return_empty_array' ) ),
			'%s/([^/]+)/(%s)/?$',
		);

		// Core leaves out the defaults on a front-end request with plain permalinks.
		$instance->type_object->rewrite = array( 'slug' => 'meetup' );

		$this->assertSame(
			'blog/meetup/([^/]+)/(ical)/?$',
			Utility::invoke_hidden_method( $instance, 'get_regex_pattern' ),
			'Failed to assert that a missing with_front defaults to the permalink front.'
		);
	}

	/**
	 * Asserts the pattern matches the path of a link.
	 *
	 * @since 0.37.0
	 *
	 * @param string $pattern The rewrite rule pattern.
	 * @param string $link    The link WordPress generates.
	 *
	 * @return void
	 */
	private function assert_pattern_matches_link( string $pattern, string $link ): void {
		$path = ltrim( (string) wp_parse_url( $link, PHP_URL_PATH ), '/' );

		$this->assertMatchesRegularExpression(
			'#^' . $pattern . '#',
			$path,
			'Failed to assert that the rule matches the link WordPress generates.'
		);
	}
}
