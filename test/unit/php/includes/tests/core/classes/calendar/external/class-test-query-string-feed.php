<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Query_String_Feed.
 *
 * @package GatherPress\Core\Calendar\External
 * @since TBD
 */

namespace GatherPress\Tests\Core\Calendar\External;

use GatherPress\Core\Calendar\External;
use GatherPress\Core\Calendar\External\Query_String_Feed;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;

/**
 * Class Test_Query_String_Feed.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Query_String_Feed
 * @group              endpoints
 */
class Test_Query_String_Feed extends Base {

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
		$instance = Query_String_Feed::get_instance();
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
		$instance = Query_String_Feed::get_instance();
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
	 * A path core appends to a query string permalink becomes a `feed` query arg.
	 *
	 * @since TBD
	 *
	 * @covers ::fix_query_string_feed_link
	 *
	 * @return void
	 */
	public function test_fix_query_string_feed_link(): void {
		$instance = Query_String_Feed::get_instance();

		$this->assertSame(
			'http://example.org/?my_venue=slug&feed=ical',
			$instance->fix_query_string_feed_link( 'http://example.org/?my_venue=slug/feed/ical/' ),
			'A trailing slash should be dropped with the path.'
		);
		$this->assertSame(
			'http://example.org/?my_venue=slug&feed=ical',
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
	 * A post type archive or venue registered without rewrites reaches its endpoint with pretty permalinks.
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

		try {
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
			);

			$this->assertStringContainsString( 'gp_test_venue=town-hall&feed=ical', (string) $cases['venue'][1] );

			foreach ( $cases as $label => list( $endpoint, $link ) ) {
				$this->assert_feed_link_activates( $endpoint, (string) $link, $label );
			}
		} finally {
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
