<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Feed_Request.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External;
use GatherPress\Core\Calendar\External\Feed_Request;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;

/**
 * Class Test_Feed_Request.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Feed_Request
 * @group              endpoints
 */
class Test_Feed_Request extends Base {

	/**
	 * Permalink structure before the test.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private string $permalink_structure = '';

	/**
	 * Saves the permalink structure.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->permalink_structure = (string) get_option( 'permalink_structure' );
	}

	/**
	 * Restores the permalink structure.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->set_permalink_structure( $this->permalink_structure );

		parent::tear_down();
	}

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Feed_Request::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'request',
				'priority' => 10,
				'callback' => array( $instance, 'set_venue_feed_post_type' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'post_comments_feed_link',
				'priority' => 10,
				'callback' => array( $instance, 'fix_query_string_feed_link' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'category_feed_link',
				'priority' => 10,
				'callback' => array( $instance, 'fix_query_string_feed_link' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'tag_feed_link',
				'priority' => 10,
				'callback' => array( $instance, 'fix_query_string_feed_link' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'taxonomy_feed_link',
				'priority' => 10,
				'callback' => array( $instance, 'fix_query_string_feed_link' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'taxonomy_feed_link',
				'priority' => 10,
				'callback' => array( $instance, 'name_term_without_query_var' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * A venue's `?feed=ical&p=ID` link gets the venue's post type, and nothing else does.
	 *
	 * @since TBD
	 *
	 * @covers ::set_venue_feed_post_type
	 *
	 * @return void
	 */
	public function test_set_venue_feed_post_type(): void {
		$instance = Feed_Request::get_instance();
		$venue_id = $this->factory->post->create( array( 'post_type' => Venue::POST_TYPE ) );
		$post_id  = $this->factory->post->create();
		$event_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame(
			array(
				'feed'      => 'ical',
				'p'         => (string) $venue_id,
				'post_type' => Venue::POST_TYPE,
			),
			$instance->set_venue_feed_post_type(
				array(
					'feed' => 'ical',
					'p'    => (string) $venue_id,
				)
			),
			'A venue should get its post type.'
		);

		$unchanged = array(
			'a post'              => array(
				'feed' => 'ical',
				'p'    => (string) $post_id,
			),
			'an event'            => array(
				'feed' => 'ical',
				'p'    => (string) $event_id,
			),
			'another feed'        => array(
				'feed' => 'rss2',
				'p'    => (string) $venue_id,
			),
			'a set post type'     => array(
				'feed'      => 'ical',
				'p'         => (string) $venue_id,
				'post_type' => 'page',
			),
			'no post'             => array( 'feed' => 'ical' ),
			'no feed'             => array( 'p' => (string) $venue_id ),
			'a post that is gone' => array(
				'feed' => 'ical',
				'p'    => '999999',
			),
		);

		foreach ( $unchanged as $label => $query_vars ) {
			$this->assertSame(
				$query_vars,
				$instance->set_venue_feed_post_type( $query_vars ),
				sprintf( 'The query of %s should stay as it is.', $label )
			);
		}
	}

	/**
	 * A venue post type that isn't publicly queryable stays out of reach.
	 *
	 * @since TBD
	 *
	 * @covers ::set_venue_feed_post_type
	 *
	 * @return void
	 */
	public function test_set_venue_feed_post_type_leaves_out_a_type_that_is_not_viewable(): void {
		register_post_type(
			'gp_test_venue',
			array(
				'public'             => true,
				'publicly_queryable' => false,
				'supports'           => array( 'title', Shadow_Source::SUPPORT ),
			)
		);
		register_taxonomy( '_gp_test_venue', Event::POST_TYPE, array( 'public' => false ) );

		try {
			$query_vars = array(
				'feed' => 'ical',
				'p'    => (string) $this->factory->post->create( array( 'post_type' => 'gp_test_venue' ) ),
			);

			$this->assertTrue(
				Setup::get_instance()->is_tax_like_type_for_event_supporting_types( 'gp_test_venue' ),
				'The post type should be a venue source.'
			);
			$this->assertSame(
				$query_vars,
				Feed_Request::get_instance()->set_venue_feed_post_type( $query_vars )
			);
		} finally {
			unregister_taxonomy( '_gp_test_venue' );
			unregister_post_type( 'gp_test_venue' );
		}
	}

	/**
	 * Only the scopes that have an iCal feed endpoint count as served.
	 *
	 * @since TBD
	 *
	 * @covers ::is_served_scope
	 *
	 * @return void
	 */
	public function test_is_served_scope(): void {
		$this->set_permalink_structure( '' );

		register_post_type(
			'gp_test_book',
			array(
				'public'      => true,
				'has_archive' => true,
			)
		);
		register_taxonomy( 'gp_test_genre', 'gp_test_book', array( 'public' => true ) );

		try {
			$this->go_to( home_url( '/?feed=ical&cat=' . $this->factory->category->create() ) );
			$this->assertFalse(
				Feed_Request::get_instance()->is_served_scope(),
				'A category should not be served when no event post type has categories.'
			);

			$venue_id = $this->factory->post->create( array( 'post_type' => Venue::POST_TYPE ) );
			$draft_id = $this->factory->post->create(
				array(
					'post_type'   => Venue::POST_TYPE,
					'post_status' => 'draft',
				)
			);
			$topic    = $this->factory->term->create_and_get( array( 'taxonomy' => Topic::TAXONOMY ) );
			$genre    = $this->factory->term->create_and_get( array( 'taxonomy' => 'gp_test_genre' ) );
			$cases    = array(
				'the whole site'    => array( '', true ),
				'a venue'           => array( '&p=' . $venue_id, true ),
				'a draft venue'     => array( '&p=' . $draft_id, false ),
				'a post'            => array( '&p=' . $this->factory->post->create(), false ),
				'the event archive' => array( '&post_type=' . Event::POST_TYPE, true ),
				'another archive'   => array( '&post_type=gp_test_book', false ),
				'a topic'           => array( '&' . Topic::TAXONOMY . '=' . $topic->slug, true ),
				'another taxonomy'  => array( '&gp_test_genre=' . $genre->slug, false ),
				'a search'          => array( '&s=a', false ),
			);

			// On an event post type, WordPress's own taxonomies have term feeds like any other.
			register_taxonomy_for_object_type( 'category', Event::POST_TYPE );
			register_taxonomy_for_object_type( 'post_tag', Event::POST_TYPE );

			$cases['an event category'] = array( '&cat=' . $this->factory->category->create(), true );
			$cases['an event tag']      = array( '&tag=' . $this->factory->tag->create_and_get()->slug, true );

			foreach ( $cases as $label => list( $query, $expected ) ) {
				$this->go_to( home_url( '/?feed=ical' . $query ) );

				$this->assertSame(
					$expected,
					Feed_Request::get_instance()->is_served_scope(),
					sprintf( 'Unexpected result for %s.', $label )
				);
			}
		} finally {
			unregister_taxonomy_for_object_type( 'category', Event::POST_TYPE );
			unregister_taxonomy_for_object_type( 'post_tag', Event::POST_TYPE );
			unregister_taxonomy( 'gp_test_genre' );
			unregister_post_type( 'gp_test_book' );
		}
	}

	/**
	 * A path core appends to a query string permalink becomes a `feed` query arg.
	 *
	 * @since TBD
	 *
	 * @covers ::fix_query_string_feed_link
	 *
	 * @return void
	 */
	public function test_fix_query_string_feed_link(): void {
		$instance = Feed_Request::get_instance();

		$this->assertSame(
			'http://example.org/?feed=ical&my_venue=slug',
			$instance->fix_query_string_feed_link( 'http://example.org/?my_venue=slug/feed/ical/' ),
			'A trailing slash should be dropped with the path.'
		);
		$this->assertSame(
			'http://example.org/?feed=ical&my_venue=slug',
			$instance->fix_query_string_feed_link( 'http://example.org/?my_venue=slug/feed/ical' )
		);

		$unchanged = array(
			'a path link'        => 'http://example.org/venue/slug/feed/ical/',
			'another feed'       => 'http://example.org/?my_venue=slug/feed/rss2/',
			'a query string one' => 'http://example.org/?feed=ical&p=3',
		);

		foreach ( $unchanged as $label => $url ) {
			$this->assertSame(
				$url,
				$instance->fix_query_string_feed_link( $url ),
				sprintf( 'The link of %s should stay as it is.', $label )
			);
		}
	}

	/**
	 * With plain permalinks, a taxonomy without a query var links its term's feed, not the whole site's.
	 *
	 * @since TBD
	 *
	 * @covers ::name_term_without_query_var
	 *
	 * @return void
	 */
	public function test_name_term_without_query_var(): void {
		$this->set_permalink_structure( '' );
		register_taxonomy(
			'gp_test_genre',
			Event::POST_TYPE,
			array(
				'query_var' => false,
				'rewrite'   => false,
			)
		);

		try {
			$term_id = $this->factory->term->create(
				array(
					'taxonomy' => 'gp_test_genre',
					'slug'     => 'alpha',
				)
			);
			$link    = (string) get_term_feed_link( $term_id, 'gp_test_genre', Setup::ICAL_SLUG );

			$this->assertSame(
				home_url( '?feed=ical&taxonomy=gp_test_genre&term=alpha' ),
				wp_specialchars_decode( $link )
			);
			$this->assert_feed_link_activates(
				new External\Taxonomy_Feed( array( $this->ical_template() ), Setup::QUERY_VAR, 'gp_test_genre' ),
				$link,
				'term'
			);
			$this->assertStringNotContainsString(
				'taxonomy=',
				(string) get_term_feed_link( $term_id, 'gp_test_genre', 'atom' ),
				'Only the calendar feed link should change.'
			);
		} finally {
			unregister_taxonomy( 'gp_test_genre' );
		}
	}

	/**
	 * A taxonomy is routable with rewrites, or without them unless it is a shadow taxonomy.
	 *
	 * @since TBD
	 *
	 * @covers ::is_routable_taxonomy
	 *
	 * @return void
	 */
	public function test_is_routable_taxonomy(): void {
		$instance = Feed_Request::get_instance();
		$cases    = array(
			'gp_test_with_rewrites' => array( array(), true ),
			'gp_test_no_rewrites'   => array( array( 'rewrite' => false ), true ),
			'_gp_test_shadow'       => array( array( 'rewrite' => false ), false ),
			'_gp_test_shadow_rule'  => array( array(), true ),
		);

		foreach ( $cases as $name => list( $args, $expected ) ) {
			$taxonomy = register_taxonomy( $name, 'post', $args );

			try {
				$this->assertSame(
					$expected,
					$instance->is_routable_taxonomy( $taxonomy ),
					sprintf( 'Unexpected result for %s.', $name )
				);
			} finally {
				unregister_taxonomy( $name );
			}
		}
	}

	/**
	 * With plain permalinks, every feed link WordPress builds reaches its own endpoint.
	 *
	 * @since TBD
	 *
	 * @covers ::set_venue_feed_post_type
	 * @covers \GatherPress\Core\Calendar\External\Endpoint::template_redirect
	 *
	 * @return void
	 */
	public function test_query_string_feed_links_reach_their_endpoint_with_plain_permalinks(): void {
		$this->set_permalink_structure( '' );

		$venue_id = $this->factory->post->create( array( 'post_type' => Venue::POST_TYPE ) );
		$term_id  = $this->factory->term->create( array( 'taxonomy' => Topic::TAXONOMY ) );
		$cases    = array(
			'sitewide'      => array(
				new External\Sitewide_Feed( array( $this->ical_template() ), Setup::QUERY_VAR ),
				get_feed_link( Setup::ICAL_SLUG ),
			),
			'event archive' => array(
				new External\Post_Type_Feed( array( $this->ical_template() ), Setup::QUERY_VAR, Event::POST_TYPE ),
				get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ),
			),
			'venue'         => array(
				new External\Post_Type_Single_Feed(
					array( $this->ical_template() ),
					Setup::QUERY_VAR,
					Venue::POST_TYPE
				),
				get_post_comments_feed_link( $venue_id, Setup::ICAL_SLUG ),
			),
			'topic'         => array(
				new External\Taxonomy_Feed( array( $this->ical_template() ), Setup::QUERY_VAR, Topic::TAXONOMY ),
				get_term_feed_link( $term_id, Topic::TAXONOMY, Setup::ICAL_SLUG ),
			),
		);

		foreach ( $cases as $label => list( $endpoint, $link ) ) {
			$this->assert_feed_link_activates( $endpoint, (string) $link, $label );
		}
	}

	/**
	 * A post type archive, venue or taxonomy registered without rewrites reaches its endpoint with pretty permalinks.
	 *
	 * @since TBD
	 *
	 * @covers ::set_venue_feed_post_type
	 * @covers ::fix_query_string_feed_link
	 * @covers \GatherPress\Core\Calendar\External\Endpoint::template_redirect
	 *
	 * @return void
	 */
	public function test_query_string_feed_links_reach_their_endpoint_without_rewrites(): void {
		$this->set_permalink_structure( '/%postname%/' );

		register_post_type(
			'gp_test_calendar',
			array(
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => false,
				'supports'    => array( 'title', Event::SUPPORT ),
			)
		);
		register_post_type(
			'gp_test_venue',
			array(
				'public'   => true,
				'rewrite'  => false,
				'supports' => array( 'title', Shadow_Source::SUPPORT ),
			)
		);
		register_taxonomy( '_gp_test_venue', 'gp_test_calendar', array( 'public' => false ) );
		register_taxonomy( 'gp_test_genre', 'gp_test_calendar', array( 'rewrite' => false ) );

		try {
			$term_id  = $this->factory->term->create(
				array(
					'taxonomy' => 'gp_test_genre',
					'slug'     => 'alpha',
				)
			);
			$venue_id = $this->factory->post->create(
				array(
					'post_type' => 'gp_test_venue',
					'post_name' => 'town-hall',
				)
			);
			$cases    = array(
				'event archive' => array(
					new External\Post_Type_Feed(
						array( $this->ical_template() ),
						Setup::QUERY_VAR,
						'gp_test_calendar'
					),
					get_post_type_archive_feed_link( 'gp_test_calendar', Setup::ICAL_SLUG ),
				),
				'venue'         => array(
					new External\Post_Type_Single_Feed(
						array( $this->ical_template() ),
						Setup::QUERY_VAR,
						'gp_test_venue'
					),
					get_post_comments_feed_link( $venue_id, Setup::ICAL_SLUG ),
				),
				'term'          => array(
					new External\Taxonomy_Feed( array( $this->ical_template() ), Setup::QUERY_VAR, 'gp_test_genre' ),
					get_term_feed_link( $term_id, 'gp_test_genre', Setup::ICAL_SLUG ),
				),
			);

			$this->assertStringContainsString( 'feed=ical&gp_test_venue=town-hall', (string) $cases['venue'][1] );
			$this->assertStringContainsString( 'feed=ical&gp_test_genre=alpha', (string) $cases['term'][1] );

			foreach ( $cases as $label => list( $endpoint, $link ) ) {
				$this->assert_feed_link_activates( $endpoint, (string) $link, $label );
				// Only the query string, as core drops the port of the test site's address.
				$this->assertSame(
					wp_parse_url( (string) $link, PHP_URL_QUERY ),
					wp_parse_url( (string) ( redirect_canonical( (string) $link, false ) ?? $link ), PHP_URL_QUERY ),
					sprintf( 'The %s link should open its feed without a redirect.', $label )
				);
			}
		} finally {
			unregister_taxonomy( 'gp_test_genre' );
			unregister_taxonomy( '_gp_test_venue' );
			unregister_post_type( 'gp_test_venue' );
			unregister_post_type( 'gp_test_calendar' );
		}
	}

	/**
	 * Builds an iCal feed template, so a test can tell whether its endpoint activated it.
	 *
	 * @since TBD
	 *
	 * @return External\Template The template.
	 */
	private function ical_template(): External\Template {
		return new External\Template( Setup::ICAL_SLUG, '__return_empty_array' );
	}

	/**
	 * Asserts that a feed link makes the endpoint activate its iCal template.
	 *
	 * @since TBD
	 *
	 * @param External\Endpoint $endpoint The endpoint the link is for.
	 * @param string            $link     The link WordPress generated.
	 * @param string            $label    What the link is for.
	 *
	 * @return void
	 */
	private function assert_feed_link_activates( External\Endpoint $endpoint, string $link, string $label ): void {
		remove_all_actions( 'do_feed_ical' );

		// The links hold `&amp;` where core escapes them.
		$this->go_to( wp_specialchars_decode( $link ) );
		$endpoint->template_redirect();

		$this->assertNotFalse(
			has_action( 'do_feed_ical', array( $endpoint->types[0], 'load_feed_template' ) ),
			sprintf( 'The %s link %s should activate its iCal template.', $label, $link )
		);

		remove_all_actions( 'do_feed_ical' );
	}
}
