<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Post_Type_Single.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External;
use GatherPress\Core\Calendar\External\Post_Type_Single;
use GatherPress\Core\Calendar\External\Redirect;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Calendar\External\Template;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rewrite_Rules;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP;

/**
 * Class Test_Post_Type_Single.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Post_Type_Single
 * @group              endpoints
 */
class Test_Post_Type_Single extends Base {

	/**
	 * Coverage for __construct method.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$query_var = 'gatherpress_ext_calendar';
		$post_type = 'gatherpress_event';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Post_Type_Single( $types, $query_var, $post_type );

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
			array( $instance, 'is_valid' ),
			$instance->validation_callback,
			'Failed to assert that validation_callback points to is_valid.'
		);
		$this->assertSame(
			$types,
			$instance->types,
			'Failed to assert that endpoint types are persisted.'
		);
		$this->assertSame(
			'%s/([^/]+)/(%s)/?$',
			$instance->reg_ex,
			'Failed to assert that reg_ex matches the singular post-type pattern.'
		);
		$this->assertSame(
			'post_type',
			$instance->object_type,
			'Failed to assert that object_type defaults to post_type.'
		);
	}

	/**
	 * Coverage for is_valid method.
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid(): void {
		$query_var = 'gatherpress_ext_calendar';
		$post_type = 'gatherpress_event';
		$types     = array(
			new Template(
				'ical',
				static function () {
					return array( 'file_name' => 'foo.php' );
				}
			),
		);
		$instance  = new Post_Type_Single( $types, $query_var, $post_type );

		// Positive branch: navigate to a singular event permalink.
		$event_id = $this->mock->post(
			array( 'post_type' => $post_type )
		)->get()->ID;
		$this->go_to( get_permalink( $event_id ) );

		$this->assertTrue(
			$instance->is_valid(),
			'Failed to assert that is_valid returns true for a singular event request.'
		);

		// Negative branch: navigate to the home page (not a singular event).
		$this->go_to( home_url( '/' ) );

		$this->assertFalse(
			$instance->is_valid(),
			'Failed to assert that is_valid returns false outside a singular post-type request.'
		);
	}

	/**
	 * A password-protected event's calendar links only work once the viewer
	 * has entered its password.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid_for_a_password_protected_post(): void {
		$instance = new Post_Type_Single(
			array(
				new Template(
					'ical',
					static function () {
						return array( 'file_name' => 'foo.php' );
					}
				),
			),
			'gatherpress_ext_calendar',
			'gatherpress_event'
		);
		$event_id = $this->mock->post(
			array(
				'post_type'     => 'gatherpress_event',
				'post_password' => 'secret',
			)
		)->get()->ID;

		$this->go_to( get_permalink( $event_id ) );

		$this->assertFalse(
			$instance->is_valid(),
			'A viewer without the password should not get the calendar links.'
		);

		add_filter( 'post_password_required', '__return_false' );

		$entered = $instance->is_valid();

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertTrue( $entered, 'A viewer who entered the password should get the calendar links.' );
	}

	/**
	 * The endpoints of a repeating event's occurrence pages route to the event, with the occurrence's URL key.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::add_occurrence_rule
	 *
	 * @return void
	 */
	public function test_init_routes_the_endpoints_of_occurrence_pages(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		$this->set_permalink_structure( '/%postname%/' );

		try {
			$slug     = get_post_type_object( Event::POST_TYPE )->rewrite['slug'];
			$instance = $this->single( Event::POST_TYPE );
			$regex    = $slug . '/([^/]+)/(\d{8}(?:T\d{6})?)/(ical|google-calendar)/?$';
			$query    = sprintf(
				'index.php?post_type=%s&name=$matches[1]&%s=$matches[2]&%s=$matches[3]',
				Event::POST_TYPE,
				Occurrence_Pages::QUERY_VAR,
				Setup::QUERY_VAR
			);

			$this->assertSame( $instance, $instance->init(), 'Failed to assert that init returns the endpoint.' );
			$this->assertSame(
				$query,
				$wp_rewrite->extra_rules_top[ $regex ] ?? null,
				'Failed to assert that the occurrence pages get their endpoints.'
			);

			$wp_rewrite->flush_rules( false );

			$cases = array(
				"/{$slug}/talk/20261218T190000/ical/"    => array( '20261218T190000', 'ical' ),
				"/{$slug}/talk/20261218/google-calendar" => array( '20261218', 'google-calendar' ),
				"/{$slug}/talk/ical/"                    => array( null, 'ical' ),
				"/{$slug}/talk/20261218T190000/"         => array( '20261218T190000', null ),
			);

			foreach ( $cases as $path => list( $key, $endpoint ) ) {
				$vars = $this->parse_request( $path );
				$this->assertSame( 'talk', $vars['name'] ?? null, $path );
				$this->assertSame( Event::POST_TYPE, $vars['post_type'] ?? null, $path );
				$this->assertSame( $key, $vars[ Occurrence_Pages::QUERY_VAR ] ?? null, $path );
				$this->assertSame( $endpoint, $vars[ Setup::QUERY_VAR ] ?? null, $path );
			}
		} finally {
			// Flushing merges the permastructs' rules into the top rules, so put back the ones found.
			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * An event's endpoints find it when its post type renames or turns off its query var, flat or hierarchical.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_endpoints_with_a_custom_query_var(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;
		$cases = array(
			'flat, renamed'            => array( 'meetup', false ),
			'flat, turned off'         => array( false, false ),
			'hierarchical, renamed'    => array( 'meetup', true ),
			'hierarchical, turned off' => array( false, true ),
		);

		$this->set_permalink_structure( '/%postname%/' );

		try {
			foreach ( $cases as $label => list( $query_var, $hierarchical ) ) {
				// Flushing merges the permastructs' rules into the top rules, so each type starts from the ones found.
				$wp_rewrite->extra_rules_top = $rules;

				register_post_type(
					'gp_renamed',
					array(
						'public'       => true,
						'query_var'    => $query_var,
						'hierarchical' => $hierarchical,
						'rewrite'      => array( 'slug' => 'renamed' ),
						'supports'     => array( Event::SUPPORT ),
					)
				);

				$instance = $this->single( 'gp_renamed' )->init();
				$post     = $this->factory->post->create_and_get( array( 'post_type' => 'gp_renamed' ) );

				$wp_rewrite->flush_rules( false );
				$this->go_to( home_url( sprintf( '/renamed/%s/ical/', $post->post_name ) ) );

				$this->assertSame( $post->ID, get_queried_object_id(), $label );
				$this->assertTrue( $instance->is_valid_query(), $label );

				unregister_post_type( 'gp_renamed' );
			}
		} finally {
			unregister_post_type( 'gp_renamed' );

			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * A child event's endpoints, and those of its occurrence pages, find it and not another event or page.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::init
	 *
	 * @return void
	 */
	public function test_endpoints_of_a_child_event(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		// WordPress skips a rule with `pagename` when the structure starts with a wildcard, so both kinds count.
		foreach ( array( '/%postname%/', '/%year%/%postname%/' ) as $structure ) {
			foreach ( array( true, 'meetup', false ) as $query_var ) {
				$label = $structure . ' ' . wp_json_encode( $query_var );

				$this->set_permalink_structure( $structure );

				$wp_rewrite->extra_rules_top = $rules;

				register_post_type(
					'gp_nested',
					array(
						'public'       => true,
						'query_var'    => $query_var,
						'hierarchical' => true,
						'rewrite'      => array(
							'slug'       => 'nested',
							'with_front' => false,
						),
						'supports'     => array( Event::SUPPORT ),
					)
				);

				try {
					$create   = fn( string $slug, int $parent_id = 0, string $type = 'gp_nested' ): int =>
						$this->factory->post->create(
							array(
								'post_type'   => $type,
								'post_name'   => $slug,
								'post_parent' => $parent_id,
							)
						);
					$parent   = $create( 'parent' );
					$other    = $create( 'other' );
					$top      = $create( 'child' );
					$child    = $create( 'child', $parent );
					$cousin   = $create( 'child', $other );
					$deep     = $create( 'grandchild', $child );
					$page     = $create( 'parent', 0, 'page' );
					$instance = $this->single( 'gp_nested' )->init();

					$create( 'child', $page, 'page' );
					Occurrence_Pages::get_instance()->add_rewrite_rules();
					$wp_rewrite->flush_rules( false );

					$cases = array(
						'parent'                  => $parent,
						'child'                   => $top,
						'parent/child'            => $child,
						'other/child'             => $cousin,
						'parent/child/grandchild' => $deep,
					);

					foreach ( $cases as $path => $post_id ) {
						foreach ( array( '', '20261218T190000/' ) as $key ) {
							$url = home_url( "/nested/{$path}/{$key}ical/" );

							$this->go_to( $url );

							$this->assertSame( $post_id, get_queried_object_id(), $label . $url );
							$this->assertTrue( $instance->is_valid_query(), $label . $url );
							$this->assertSame(
								rtrim( $key, '/' ),
								(string) get_query_var( Occurrence_Pages::QUERY_VAR ),
								$label . $url
							);
						}
					}

					foreach ( array( 'missing/child/ical/', 'parent/missing/ical/', 'parent/feed/ical/' ) as $path ) {
						$this->go_to( home_url( '/nested/' . $path ) );

						$this->assertFalse( $instance->is_valid_query(), $label . $path );
					}
				} finally {
					unregister_post_type( 'gp_nested' );

					$wp_rewrite->extra_rules_top = $rules;
					$this->set_permalink_structure( '' );
				}

				foreach ( get_posts( array( 'post_type' => 'page' ) ) as $post ) {
					wp_delete_post( $post->ID, true );
				}

				foreach ( array( $deep, $cousin, $child, $top, $other, $parent ) as $post_id ) {
					wp_delete_post( $post_id, true );
				}
			}
		}
	}

	/**
	 * A child event can't get an endpoint's slug, which would give its page and its parent's endpoint the same URL.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::reserve_slugs
	 *
	 * @return void
	 */
	public function test_reserve_slugs(): void {
		foreach ( array( 'gp_nested', 'gp_other' ) as $type ) {
			register_post_type(
				$type,
				array(
					'public'       => true,
					'hierarchical' => true,
					'supports'     => array( Event::SUPPORT ),
				)
			);
		}

		try {
			$instance = $this->single( 'gp_nested' )->init();
			$parent   = $this->factory->post->create( array( 'post_type' => 'gp_nested' ) );
			$slug     = fn( string $title, int $parent_id = 0 ): string => get_post_field(
				'post_name',
				$this->factory->post->create(
					array(
						'post_type'   => 'gp_nested',
						'post_title'  => $title,
						'post_name'   => '',
						'post_parent' => $parent_id,
					)
				)
			);

			$this->assertSame( 'google-calendar-2', $slug( 'Google Calendar', $parent ), 'A child gets a number.' );
			$this->assertSame( 'google-calendar', $slug( 'Google Calendar' ), 'A top-level event keeps it.' );
			$this->assertSame( 'talk', $slug( 'Talk', $parent ), 'Another slug is kept.' );
			$this->assertFalse(
				$instance->reserve_slugs( false, 'google-calendar', 'gp_other', $parent ),
				'Another post type is left alone.'
			);
			$this->assertTrue(
				$instance->reserve_slugs( true, 'talk', 'gp_nested', $parent ),
				'A slug that is already refused stays so.'
			);
		} finally {
			unregister_post_type( 'gp_nested' );
			unregister_post_type( 'gp_other' );
		}
	}

	/**
	 * Occurrence page endpoints route behind a permalink front and with path-info permalinks.
	 *
	 * @since TBD
	 *
	 * @covers ::add_occurrence_rule
	 *
	 * @return void
	 */
	public function test_occurrence_rule_with_a_front(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;
		$cases = array(
			'/blog/%postname%/'      => '/blog/meetup/talk/20261218T190000/ical/',
			'/index.php/%postname%/' => '/index.php/meetup/talk/20261218T190000/ical/',
		);

		try {
			foreach ( $cases as $structure => $path ) {
				$this->set_permalink_structure( $structure );
				register_post_type(
					'gp_fronted',
					array(
						'public'    => true,
						// The rule should not need the post type's own query var.
						'query_var' => false,
						'rewrite'   => array(
							'slug'       => 'meetup',
							'with_front' => true,
						),
						'supports'  => array( Event::SUPPORT ),
					)
				);
				$this->single( 'gp_fronted' )->init();
				$wp_rewrite->flush_rules( false );

				$vars = $this->parse_request( $path );

				$this->assertSame( 'gp_fronted', $vars['post_type'] ?? null, $structure );
				$this->assertSame( 'talk', $vars['name'] ?? null, $structure );
				$this->assertSame( '20261218T190000', $vars[ Occurrence_Pages::QUERY_VAR ] ?? null, $structure );
				$this->assertSame( 'ical', $vars[ Setup::QUERY_VAR ] ?? null, $structure );

				unregister_post_type( 'gp_fronted' );
			}
		} finally {
			unregister_post_type( 'gp_fronted' );

			// Flushing merges the permastructs' rules into the top rules, so put back the ones found.
			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * The occurrence rule, added directly, since xdebug may not trace a helper called from its own class.
	 *
	 * @since TBD
	 *
	 * @covers ::add_occurrence_rule
	 *
	 * @return void
	 */
	public function test_add_occurrence_rule(): void {
		global $wp_rewrite;

		$rules   = $wp_rewrite->extra_rules_top;
		$slug    = get_post_type_object( Event::POST_TYPE )->rewrite['slug'];
		$tracker = Rewrite_Rules::get_instance();

		$wp_rewrite->extra_rules_top = array();
		Utility::set_and_get_hidden_property( $tracker, 'rules', array() );

		$type = get_post_type_object( Event::POST_TYPE );

		Utility::invoke_hidden_method( $this->single( Event::POST_TYPE ), 'add_occurrence_rule', array( $type ) );

		$added = $wp_rewrite->extra_rules_top;

		$wp_rewrite->extra_rules_top = $rules;

		$this->assertSame(
			array(
				$slug . '/([^/]+)/(\d{8}(?:T\d{6})?)/(ical|google-calendar)/?$' => sprintf(
					'index.php?post_type=%s&name=$matches[1]&%s=$matches[2]&%s=$matches[3]',
					Event::POST_TYPE,
					Occurrence_Pages::QUERY_VAR,
					Setup::QUERY_VAR
				),
			),
			$added
		);
		$this->assertSame(
			$added,
			Utility::get_hidden_property( $tracker, 'rules' ),
			'The rule is tracked, so a change to it rebuilds the saved rules.'
		);
	}

	/**
	 * A nested event's occurrence pages get their endpoints too.
	 *
	 * @since TBD
	 *
	 * @covers ::add_occurrence_rule
	 *
	 * @return void
	 */
	public function test_occurrence_rule_for_a_nested_event(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		$this->set_permalink_structure( '/%postname%/' );
		register_post_type(
			'gp_nested',
			array(
				'public'       => true,
				'hierarchical' => true,
				'rewrite'      => array( 'slug' => 'nested' ),
				'supports'     => array( Event::SUPPORT ),
			)
		);

		try {
			$this->single( 'gp_nested' )->init();
			$wp_rewrite->flush_rules( false );

			$vars = $this->parse_request( '/nested/parent/child/20261218T190000/ical/' );
		} finally {
			unregister_post_type( 'gp_nested' );

			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}

		$this->assertSame( 'parent/child', $vars['gp_nested'] ?? null );
		$this->assertSame( '20261218T190000', $vars[ Occurrence_Pages::QUERY_VAR ] ?? null );
		$this->assertSame( 'ical', $vars[ Setup::QUERY_VAR ] ?? null );
	}

	/**
	 * An event post type with rewrites disabled, or one that isn't registered, gets no rules and no fatal error.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 *
	 * @return void
	 */
	public function test_init_adds_no_rules_without_rewrites(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		register_post_type(
			'gp_unrouted',
			array(
				'public'   => true,
				'rewrite'  => false,
				'supports' => array( Event::SUPPORT ),
			)
		);

		try {
			$unrouted = $this->single( 'gp_unrouted' );
			$missing  = @$this->single( 'gp_missing' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			$this->assertSame( $unrouted, $unrouted->init() );
			$this->assertSame( $missing, $missing->init() );
			$this->assertSame( $rules, $wp_rewrite->extra_rules_top );
		} finally {
			unregister_post_type( 'gp_unrouted' );

			$wp_rewrite->extra_rules_top = $rules;
		}
	}

	/**
	 * An event whose post type has rewrites disabled links to its iCal download with a query arg, which works.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_calendar_link_works_without_rewrites(): void {
		$this->set_permalink_structure( '/%postname%/' );
		register_post_type(
			'gp_unrouted',
			array(
				'public'   => true,
				'rewrite'  => false,
				'supports' => array( Event::SUPPORT ),
			)
		);

		try {
			$instance = $this->single( 'gp_unrouted' );
			$instance->init();

			$post_id = $this->factory()->post->create( array( 'post_type' => 'gp_unrouted' ) );
			$url     = ( new External( $post_id ) )->get_ical_url();

			$this->assertSame(
				add_query_arg( Setup::QUERY_VAR, 'ical', get_permalink( $post_id ) ),
				$url,
				'The link has the endpoint as a query arg.'
			);

			$this->go_to( $url );

			$this->assertSame( $post_id, get_queried_object_id() );
			$this->assertTrue( $instance->is_valid_query(), 'The endpoint answers the link.' );
		} finally {
			unregister_post_type( 'gp_unrouted' );
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * A post type without event dates has no occurrence pages, so it gets no occurrence rule.
	 *
	 * @since TBD
	 *
	 * @covers ::init
	 *
	 * @return void
	 */
	public function test_init_skips_the_date_rule_without_event_dates(): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		register_post_type(
			'gp_dateless',
			array(
				'public'  => true,
				'rewrite' => array( 'slug' => 'dateless' ),
			)
		);

		try {
			$this->single( 'gp_dateless' )->init();

			$this->assertArrayHasKey( 'dateless/([^/]+)/(ical|google-calendar)/?$', $wp_rewrite->extra_rules_top );
			$this->assertArrayNotHasKey(
				'dateless/([^/]+)/(\d{8}(?:T\d{6})?)/(ical|google-calendar)/?$',
				$wp_rewrite->extra_rules_top,
				'Failed to assert that a post type without event dates gets no occurrence rule.'
			);
		} finally {
			unregister_post_type( 'gp_dateless' );

			$wp_rewrite->extra_rules_top = $rules;
		}
	}

	/**
	 * An endpoint with an iCal template and a Google Calendar redirect.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The post type.
	 *
	 * @return Post_Type_Single The endpoint, not yet initialized.
	 */
	protected function single( string $post_type ): Post_Type_Single {
		return new Post_Type_Single(
			array(
				new Template(
					'ical',
					static function () {
						return array( 'file_name' => 'foo.php' );
					}
				),
				new Redirect(
					'google-calendar',
					static function () {
						return 'https://example.org/';
					}
				),
			),
			Setup::QUERY_VAR,
			$post_type
		);
	}

	/**
	 * The query vars WordPress reads from a request path, served as path info when it starts with index.php.
	 *
	 * @since TBD
	 *
	 * @param string $path The requested path.
	 *
	 * @return array<string, mixed> The query vars.
	 */
	protected function parse_request( string $path ): array {
		$server = $_SERVER;

		$_SERVER['REQUEST_URI'] = $path;
		$_SERVER['PHP_SELF']    = '/index.php';

		if ( str_starts_with( $path, '/index.php/' ) ) {
			$_SERVER['PATH_INFO'] = substr( $path, strlen( '/index.php' ) );
		}

		$wp = new WP();

		// A fresh WP has only core's query vars and the `query_vars` filter's, so add the post types'.
		foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
			if ( $post_type->query_var ) {
				$wp->add_query_var( $post_type->query_var );
			}
		}

		$wp->parse_request();

		$_SERVER = $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated

		return $wp->query_vars;
	}
}
