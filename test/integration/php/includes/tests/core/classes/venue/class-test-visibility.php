<?php
/**
 * Class handles unit tests for GatherPress\Core\Venue\Visibility.
 *
 * @package GatherPress\Core
 * @since 0.37.3
 */

namespace GatherPress\Tests\Core\Venue;

use GatherPress\Core\Event;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup;
use GatherPress\Core\Venue\Visibility;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_Query;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Terms_Controller;
use WP_Sitemaps_Taxonomies;
use WP_Term;

/**
 * Class Test_Visibility.
 *
 * @group multisite
 * @coversDefaultClass \GatherPress\Core\Venue\Visibility
 */
class Test_Visibility extends Base {

	/**
	 * Venues and events to test with.
	 */
	use Venue_Status_Fixture;

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Visibility::get_instance();
		$hooks    = array(
			array(
				'type'     => 'filter',
				'name'     => 'get_terms_args',
				'priority' => 10,
				'callback' => array( $instance, 'leave_unviewable_venue_terms_out' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'pre_handle_404',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_archive' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_request_before_callbacks',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_term_route' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_term_search_query',
				'priority' => 10,
				'callback' => array( $instance, 'hide_unviewable_venue_terms_from_rest' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'rest_api_init',
				'priority' => 10,
				'callback' => array( $instance, 'register_rest_hooks' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * The filter that leaves hidden venue terms out is wired on each venue taxonomy's REST query.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::register_rest_hooks
	 *
	 * @return void
	 */
	public function test_register_rest_hooks(): void {
		$instance = Visibility::get_instance();
		$callback = array( $instance, 'hide_unviewable_venue_terms_from_rest' );

		remove_filter( 'rest_' . Venue::TAXONOMY . '_query', $callback );
		$instance->register_rest_hooks();

		$this->assertSame(
			10,
			has_filter( 'rest_' . Venue::TAXONOMY . '_query', $callback ),
			'The unviewable venue terms filter should be wired on the venue taxonomy.'
		);
	}

	/**
	 * An event's venue information is blanked for every viewer while its venue
	 * isn't published, has a password that hides it, or matches no venue.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hides_venue_information
	 *
	 * @return void
	 */
	public function test_hides_venue_information(): void {
		$instance                   = Visibility::get_instance();
		list( $at_open )            = $this->create_event_at_named_venue( 'Open Hall' );
		list( $at_draft )           = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_locked )          = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( $at_orphan, $orphan ) = $this->create_event_at_named_venue( 'Gone Hall' );
		$no_venue                   = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		// A venue whose slug changed without its term leaves the term matching no venue.
		wp_update_post(
			array(
				'ID'        => $orphan,
				'post_name' => 'moved-hall',
			)
		);
		wp_set_post_terms( $at_orphan, '_gone-hall', Venue::TAXONOMY );

		$this->assertFalse( $instance->hides_venue_information( $at_open, true ), 'A published venue shows.' );
		$this->assertTrue( $instance->hides_venue_information( $at_draft, false ), 'A draft venue hides.' );
		$this->assertTrue( $instance->hides_venue_information( $at_locked, true ), 'A password hides when it counts.' );
		$this->assertFalse(
			$instance->hides_venue_information( $at_locked, false ),
			'A password that does not count shows.'
		);
		$this->assertTrue( $instance->hides_venue_information( $at_orphan, false ), 'A term matching no venue hides.' );
		$this->assertFalse(
			$instance->hides_venue_information( $no_venue, true ),
			'An event without a venue has nothing to hide.'
		);
	}

	/**
	 * The venue subsystem's Setup instance is the singleton.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::setup
	 *
	 * @return void
	 */
	public function test_setup(): void {
		$this->assertSame(
			Setup::get_instance(),
			Utility::invoke_hidden_method( Visibility::get_instance(), 'setup' ),
			'It hands back the venue Setup singleton.'
		);
	}

	/**
	 * An event's venue that is not published is hidden from whoever can't open
	 * the venue itself, as in the Venue block.
	 *
	 * @since 0.37.3
	 *
	 * @dataProvider data_unpublished_venue_statuses
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 *
	 * @param string $status The venue's status.
	 *
	 * @return void
	 */
	public function test_is_venue_hidden_from_viewer_for_an_unpublished_venue( string $status ): void {
		$instance       = Visibility::get_instance();
		list( $event )  = $this->create_event_at_venue( '' );
		$venue_id       = $this->set_venue_status( $event, $status );
		$hidden         = static fn(): bool => $instance->is_venue_hidden_from_viewer( get_post( $event ) );
		$venue_author   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$event_author   = $this->factory()->user->create( array( 'role' => 'author' ) );
		$subscriber     = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$editor         = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$resolved_venue = Setup::get_instance()->get_venue_post_from_event_post_id( $event );

		$this->assertSame( $venue_id, $resolved_venue->ID, 'The event stays attached to the venue.' );
		$this->assertSame( $status, $resolved_venue->post_status, 'The venue is out of public view.' );

		wp_update_post(
			array(
				'ID'          => $event,
				'post_author' => $event_author,
			)
		);

		wp_set_current_user( 0 );
		$this->assertTrue( $hidden(), 'A logged-out viewer does not see the venue.' );

		wp_set_current_user( $subscriber );
		$this->assertTrue( $hidden(), 'A Subscriber does not see the venue.' );

		wp_set_current_user( $event_author );
		$this->assertTrue( $hidden(), 'Editing the event does not open the venue.' );

		wp_set_current_user( $editor );
		$this->assertFalse( $hidden(), 'An Editor, who can open the venue, sees it.' );

		wp_update_post(
			array(
				'ID'          => $venue_id,
				'post_author' => $venue_author,
			)
		);

		wp_set_current_user( $venue_author );
		$this->assertFalse( $hidden(), 'The venue\'s own Author sees it.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A published venue is hidden only by a password the viewer hasn't entered,
	 * and an event without a real venue has nothing to hide.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 *
	 * @return void
	 */
	public function test_is_venue_hidden_from_viewer_for_a_published_venue(): void {
		$instance             = Visibility::get_instance();
		list( $open )         = $this->create_event_at_venue( '' );
		list( $at_protected ) = $this->create_event_at_venue( '', 'secret' );
		$without_venue        = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$online               = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hidden               = static fn( int $post_id ): bool
			=> $instance->is_venue_hidden_from_viewer( get_post( $post_id ) );

		$this->assertTrue( ( new Event( $online ) )->set_online( true ), 'The event is online.' );

		wp_set_current_user( 0 );

		$this->assertFalse( $hidden( $open ), 'A published venue without a password shows.' );
		$this->assertTrue( $hidden( $at_protected ), 'A protected venue is hidden.' );
		$this->assertFalse( $hidden( $without_venue ), 'An event without a venue has nothing to hide.' );
		$this->assertFalse( $hidden( $online ), 'The online-event term has no venue post to hide.' );

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the venue's password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$with_cookie = $hidden( $at_protected );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertFalse( $with_cookie, 'The venue password shows it.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertTrue( $hidden( $at_protected ), 'A Subscriber without the password does not see it.' );
		$this->assertFalse( $hidden( $open ), 'A Subscriber sees a published venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * The venue terms endpoint leaves out the term of a venue that is a draft
	 * or private for whoever can't open the venue, in its list, its totals and
	 * its single-term route, whatever the `include` or `slug` asks for.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hide_unviewable_venue_terms_from_rest
	 * @covers ::hide_unviewable_venue_term_route
	 * @covers ::register_rest_hooks
	 *
	 * @return void
	 */
	public function test_rest_leaves_out_an_unviewable_venue_term(): void {
		list( $at_open, , $open )       = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , $draft_venue, $draft )  = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$online_event                   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$terms_route                    = '/wp/v2/' . Venue::TAXONOMY;
		$get                            = static function ( string $route, array $params = array() ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', $route );

			$request->set_query_params( $params );

			return rest_do_request( $request );
		};
		$ids                            = static fn( array $params = array() ): array => wp_list_pluck(
			$get( $terms_route, array_merge( array( 'per_page' => 100 ), $params ) )->get_data(),
			'id'
		);
		$search                         = static fn( array $params ): array => wp_list_pluck(
			$get( '/wp/v2/search', array_merge( array( 'type' => 'term' ), $params ) )->get_data(),
			'id'
		);

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$online = get_term_by( 'slug', Setup::ONLINE_EVENT_TERM_SLUG, Venue::TAXONOMY )->term_id;

		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		Setup::get_instance()->register_password_protected_venue_rest_hooks();
		Visibility::get_instance()->register_rest_hooks();
		// Run alone, the venue taxonomy is off the event type after the first server starts, and `post` needs it.
		register_taxonomy_for_object_type( Venue::TAXONOMY, Event::POST_TYPE );

		wp_set_current_user( 0 );

		$listed   = $ids();
		$response = $get( $terms_route, array( 'per_page' => 100 ) );

		$this->assertContains( $open, $listed, 'A published venue is listed.' );
		$this->assertContains( $locked, $listed, 'A protected venue keeps its term, as today.' );
		$this->assertContains( $online, $listed, 'The online-event term is listed.' );
		$this->assertNotContains( $draft, $listed, 'A draft venue is not listed.' );
		$this->assertNotContains( $private, $listed, 'A private venue is not listed.' );
		$this->assertSame(
			count( $listed ),
			(int) $response->get_headers()['X-WP-Total'],
			'The total counts only the listed terms.'
		);
		$this->assertSame(
			count( $listed ),
			(int) $get( $terms_route, array( 'per_page' => 1 ) )->get_headers()['X-WP-TotalPages'],
			'The page count counts only the listed terms.'
		);
		$this->assertSame(
			array( $open ),
			$ids( array( 'include' => array( $open, $draft, $private ) ) ),
			'`include` does not bring a hidden venue back.'
		);
		$this->assertSame( array(), $ids( array( 'include' => array( $private ) ) ), 'Nor does `include` alone.' );
		$this->assertSame( array(), $ids( array( 'slug' => get_term( $private )->slug ) ), 'Nor does `slug`.' );
		$this->assertSame( array(), $ids( array( 'search' => 'Private Hall' ) ), 'Nor does `search`.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $private )->get_status(), 'The private term is not found.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $draft )->get_status(), 'The draft term is not found.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $open )->get_status(), 'The published term is found.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $locked )->get_status(), 'The protected term is found.' );
		$this->assertSame( array( $open ), $ids( array( 'post' => $at_open ) ), 'An event\'s own venue is listed.' );
		$this->assertSame( array(), $ids( array( 'post' => $at_private ) ), 'An event at a private venue lists none.' );
		$this->assertContains( $open, $search( array( 'search' => 'Hall' ) ), 'The search finds a published venue.' );
		$this->assertNotContains( $private, $search( array( 'search' => 'Hall' ) ), 'Not a private one.' );
		$this->assertSame( array(), $search( array( 'include' => array( $private ) ) ), 'Not even by its ID.' );
		$this->assertSame(
			array(),
			$search(
				array(
					'include' => array( $private ),
					'post'    => $at_open,
				)
			),
			'A `post` the search does not use does not bring it back.'
		);
		$this->assertSame(
			404,
			$get( strtoupper( $terms_route ) . '/' . $private )->get_status(),
			'An upper-case route, which core matches too, does not find the private term.'
		);
		$this->assertSame(
			200,
			$get( strtoupper( $terms_route ) . '/' . $open )->get_status(),
			'Core does match the upper-case route.'
		);
		$this->assertSame(
			array( $open ),
			$search( array( 'include' => array( $open, $private ) ) ),
			'Asking for both finds only the published one.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNotContains( $private, $ids(), 'A Subscriber does not get the private venue.' );
		$this->assertSame( 404, $get( $terms_route . '/' . $private )->get_status(), 'Nor its term.' );

		$venue_author = $this->factory()->user->create( array( 'role' => 'author' ) );

		wp_update_post(
			array(
				'ID'          => $draft_venue,
				'post_author' => $venue_author,
			)
		);
		wp_set_current_user( $venue_author );

		$this->assertContains( $draft, $ids(), 'The draft venue\'s own Author gets its term.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$listed = $ids();

		$this->assertContains( $draft, $listed, 'An Editor gets the draft venue.' );
		$this->assertContains( $private, $listed, 'An Editor gets the private venue.' );
		$this->assertSame( array( $private ), $ids( array( 'include' => array( $private ) ) ), 'Editors get it.' );
		$this->assertSame( 200, $get( $terms_route . '/' . $private )->get_status(), 'An Editor gets its term.' );
		$this->assertSame( array( $private ), $search( array( 'include' => array( $private ) ) ), 'And finds it.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Term lists (blocks, the tag cloud, the sitemap) leave out the term of a
	 * venue that is a draft or private for whoever can't open the venue, while
	 * lookups of a given term keep working.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::leave_unviewable_venue_terms_out
	 *
	 * @return void
	 */
	public function test_leave_unviewable_venue_terms_out(): void {
		$instance                       = Visibility::get_instance();
		list( , , $open )               = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , , $draft )              = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$names                          = static fn( array $args = array() ): array => get_terms(
			array_merge(
				array(
					'taxonomy'   => Venue::TAXONOMY,
					'hide_empty' => false,
					'fields'     => 'names',
				),
				$args
			)
		);
		$sitemap                        = static fn(): string => implode(
			' ',
			wp_list_pluck( ( new WP_Sitemaps_Taxonomies() )->get_url_list( 1, Venue::TAXONOMY ), 'loc' )
		);

		wp_set_current_user( 0 );

		$listed = $names();
		$cloud  = (string) wp_tag_cloud(
			array(
				'taxonomy' => Venue::TAXONOMY,
				'echo'     => false,
			)
		);

		$this->assertContains( 'Open Hall', $listed, 'A published venue is listed.' );
		$this->assertContains( 'Locked Hall', $listed, 'A protected venue keeps its term, as today.' );
		$this->assertNotContains( 'Draft Hall', $listed, 'A draft venue is not listed.' );
		$this->assertNotContains( 'Private Hall', $listed, 'A private venue is not listed.' );
		$this->assertSame(
			count( $listed ),
			(int) wp_count_terms(
				array(
					'taxonomy'   => Venue::TAXONOMY,
					'hide_empty' => false,
				)
			),
			'The count leaves them out too.'
		);
		$this->assertStringContainsString( 'Open Hall', $cloud, 'The tag cloud names a published venue.' );
		$this->assertStringNotContainsString( 'Private Hall', $cloud, 'The tag cloud does not name a private venue.' );
		$this->assertStringContainsString( get_term( $open )->slug, $sitemap(), 'The sitemap lists an open venue.' );
		$this->assertStringNotContainsString( get_term( $private )->slug, $sitemap(), 'Not a private one.' );
		$this->assertStringNotContainsString( get_term( $draft )->slug, $sitemap(), 'Nor a draft one.' );
		$this->assertSame(
			array( 'Locked Hall' ),
			$names( array( 'exclude' => array( $open ) ) ),
			'An `exclude` of the caller\'s own is kept.'
		);

		// Lookups of a given term are left alone, so saving an event or resolving a venue keeps working.
		$this->assertInstanceOf(
			WP_Term::class,
			get_term_by( 'slug', get_term( $private )->slug, Venue::TAXONOMY ),
			'A lookup by slug still finds it.'
		);
		$this->assertNotEmpty( term_exists( $private, Venue::TAXONOMY ), 'A lookup by ID still finds it.' );
		$this->assertSame(
			array( $private ),
			wp_get_object_terms( $at_private, Venue::TAXONOMY, array( 'fields' => 'ids' ) ),
			'An event\'s own terms still have it.'
		);
		$this->assertSame(
			array( 'Private Hall' ),
			$names( array( 'name' => 'Private Hall' ) ),
			'A lookup by name still finds it.'
		);
		$this->assertSame(
			array( 'taxonomy' => 'category' ),
			$instance->leave_unviewable_venue_terms_out( array( 'taxonomy' => 'category' ), array( 'category' ) ),
			'Another taxonomy is left alone.'
		);
		$this->assertSame(
			array( 'hide_empty' => false ),
			$instance->leave_unviewable_venue_terms_out( array( 'hide_empty' => false ), null ),
			'A query without a taxonomy is left alone.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertNotContains( 'Private Hall', $names(), 'A Subscriber does not get the private venue.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertContains( 'Private Hall', $names(), 'An Editor gets the private venue.' );
		$this->assertContains( 'Draft Hall', $names(), 'An Editor gets the draft venue.' );
		$this->assertSame(
			array( 'taxonomy' => Venue::TAXONOMY ),
			$instance->leave_unviewable_venue_terms_out(
				array( 'taxonomy' => Venue::TAXONOMY ),
				array( Venue::TAXONOMY )
			),
			'Nothing is added when no venue is hidden.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The archive of a venue that is a draft or private is a 404 for whoever
	 * can't open the venue, so it neither names the venue nor lists its events.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hide_unviewable_venue_archive
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_archive(): void {
		list( $at_open, , $open )       = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )             = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , , $draft )              = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( $at_private, , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$topic                          = $this->factory()->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'name'     => 'Open Topic',
			)
		);
		$archive                        = static fn( int $term_id, array $more = array() ): string => add_query_arg(
			array_merge( array( Venue::TAXONOMY => get_term( $term_id )->slug ), $more ),
			home_url( '/' )
		);
		$post_ids                       = static fn(): array => wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );

		wp_set_post_terms( $at_private, array( $topic ), 'gatherpress_topic' );
		wp_set_current_user( 0 );

		$this->go_to( $archive( $open ) );
		$this->assertFalse( is_404(), 'A published venue\'s archive is found.' );
		$this->assertTrue( is_tax( Venue::TAXONOMY ), 'It is the venue archive.' );
		$this->assertContains( $at_open, $post_ids(), 'It lists the event.' );

		$this->go_to( $archive( $locked ) );
		$this->assertFalse( is_404(), 'A protected venue\'s archive is found, as today.' );

		$this->go_to( $archive( $private ) );
		$this->assertTrue( is_404(), 'A private venue\'s archive is not found.' );
		$this->assertFalse( is_tax(), 'It is no longer a term archive.' );
		$this->assertSame( array(), $post_ids(), 'It lists no event.' );
		$this->assertNull( $GLOBALS['post'], 'No event is the current post.' );

		$this->go_to( $archive( $draft ) );
		$this->assertTrue( is_404(), 'A draft venue\'s archive is not found.' );

		$this->go_to( $archive( $private, array( 'gatherpress_topic' => get_term( $topic )->slug ) ) );
		$this->assertTrue( is_404(), 'Filtering by a topic as well does not bring it back.' );

		$this->go_to( add_query_arg( 'gatherpress_topic', get_term( $topic )->slug, home_url( '/' ) ) );
		$this->assertFalse( is_404(), 'The topic archive itself is found.' );

		$this->go_to( $archive( $private ) );
		$this->assertNull( get_queried_object(), 'The hidden term is not left as the queried object.' );
		$this->assertSame( 0, get_queried_object_id(), 'Nor its ID.' );

		$online_event = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$private_slug = get_term( $private )->slug;

		$this->go_to( home_url( '/?' . Venue::TAXONOMY . '=online-event%2B' . $private_slug ) );
		$this->assertTrue( is_404(), 'Naming it after another venue term (AND) does not bring it back.' );

		$this->go_to( home_url( '/?' . Venue::TAXONOMY . '=online-event,' . $private_slug ) );
		$this->assertTrue( is_404(), 'Nor does naming it after another venue term (IN).' );

		$this->go_to(
			add_query_arg(
				array(
					'taxonomy'      => Venue::TAXONOMY,
					'term'          => 'online-event',
					Venue::TAXONOMY => $private_slug,
				),
				home_url( '/' )
			)
		);
		$this->assertTrue( is_404(), 'Nor does a second clause for the venue taxonomy.' );

		$this->assertTrue(
			Visibility::get_instance()->hide_unviewable_venue_archive( true, new WP_Query() ),
			'An earlier short-circuit is kept.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->go_to( $archive( $private ) );
		$this->assertTrue( is_404(), 'A Subscriber does not get the private venue\'s archive.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->go_to( $archive( $private ) );
		$this->assertFalse( is_404(), 'An Editor gets the private venue\'s archive.' );
		$this->assertContains( $at_private, $post_ids(), 'With its event.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A venue term is hidden when its venue isn't published and the viewer
	 * can't open the venue; a password or the online-event term doesn't hide it.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::is_venue_term_hidden_from_viewer
	 * @covers ::is_unviewable_venue
	 * @covers ::get_hidden_venue_term_ids
	 * @covers ::get_venue_taxonomies
	 *
	 * @return void
	 */
	public function test_is_venue_term_hidden_from_viewer(): void {
		$instance                      = Visibility::get_instance();
		list( , , $open )              = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $locked )            = $this->create_event_at_named_venue( 'Locked Hall', 'publish', 'secret' );
		list( , $draft_venue, $draft ) = $this->create_event_at_named_venue( 'Draft Hall', 'draft' );
		list( , , $private )           = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$online_event                  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$orphan                        = wp_insert_term( 'Orphan Hall', Venue::TAXONOMY, array( 'slug' => '_orphan' ) );
		$hidden                        = static fn( int $term_id ): bool
			=> $instance->is_venue_term_hidden_from_viewer( get_term( $term_id ) );
		$hidden_ids                    = static fn(): array => Utility::invoke_hidden_method(
			$instance,
			'get_hidden_venue_term_ids',
			array( array( Venue::TAXONOMY ) )
		);

		$this->assertTrue( ( new Event( $online_event ) )->set_online( true ), 'The event is online.' );

		$online = get_term_by( 'slug', Setup::ONLINE_EVENT_TERM_SLUG, Venue::TAXONOMY )->term_id;

		$this->assertContains( Venue::TAXONOMY, Utility::invoke_hidden_method( $instance, 'get_venue_taxonomies' ) );

		wp_set_current_user( 0 );

		$this->assertFalse( $hidden( $open ), 'A published venue\'s term shows.' );
		$this->assertFalse( $hidden( $locked ), 'A protected venue\'s term shows, as today.' );
		$this->assertTrue( $hidden( $draft ), 'A draft venue\'s term is hidden.' );
		$this->assertTrue( $hidden( $private ), 'A private venue\'s term is hidden.' );
		$this->assertFalse( $hidden( $online ), 'The online-event term shows.' );
		$this->assertTrue( $hidden( $orphan['term_id'] ), 'A venue term that matches no venue is hidden.' );
		$this->assertEqualsCanonicalizing(
			array( $draft, $private, $orphan['term_id'] ),
			$hidden_ids(),
			'All three hidden terms are found.'
		);
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'is_unviewable_venue', array( get_post( $draft_venue ) ) ),
			'A draft venue is out of view.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $hidden( $private ), 'An Editor sees the private venue\'s term.' );
		$this->assertFalse( $hidden( $orphan['term_id'] ), 'And the one that matches no venue.' );
		$this->assertSame( array(), $hidden_ids(), 'Nothing is hidden from an Editor.' );
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'is_unviewable_venue', array( get_post( $draft_venue ) ) ),
			'An Editor can open the draft venue.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The single-term guard leaves other routes and earlier responses alone.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hide_unviewable_venue_term_route
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_term_route_leaves_other_requests_alone(): void {
		$instance            = Visibility::get_instance();
		$earlier             = new WP_Error( 'earlier', 'Earlier' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$category            = (int) get_option( 'default_category' );
		$terms_controller    = new WP_REST_Terms_Controller( Venue::TAXONOMY );
		$terms_handler       = array( 'callback' => array( $terms_controller, 'get_item' ) );
		$posts_handler       = array( 'callback' => array( new WP_REST_Posts_Controller( 'post' ), 'get_item' ) );
		$request             = static function ( int $id ): WP_REST_Request {
			$request = new WP_REST_Request( 'GET', '/wp/v2/whatever/' . $id );

			$request->set_url_params( array( 'id' => $id ) );

			return $request;
		};

		wp_set_current_user( 0 );

		$this->assertSame(
			$earlier,
			$instance->hide_unviewable_venue_term_route( $earlier, $terms_handler, $request( $private ) ),
			'An earlier response is kept.'
		);
		$this->assertInstanceOf(
			WP_Error::class,
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( $private ) ),
			'A terms handler for a hidden venue term gets an error, whatever the route looks like.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $posts_handler, $request( $private ) ),
			'Another controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route(
				null,
				array( 'callback' => 'rest_send_cors_headers' ),
				$request( $private )
			),
			'A function callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, array(), $request( $private ) ),
			'A handler without a callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, array( 'callback' => array() ), $request( $private ) ),
			'A callback without a controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, new WP_REST_Request( 'GET', '/x' ) ),
			'A terms route without an ID is left alone.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( 999999 ) ),
			'A missing term is left to core.'
		);
		$this->assertNull(
			$instance->hide_unviewable_venue_term_route( null, $terms_handler, $request( $category ) ),
			'A term of another taxonomy is left to core.'
		);
	}

	/**
	 * The tax query walk finds a hidden venue term in any clause, nested ones
	 * included, and nowhere else.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::has_hidden_venue_term
	 * @covers ::hide_unviewable_venue_archive
	 *
	 * @return void
	 */
	public function test_has_hidden_venue_term(): void {
		$instance            = Visibility::get_instance();
		list( , , $open )    = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$finds               = static fn( array $queries ): bool => Utility::invoke_hidden_method(
			$instance,
			'has_hidden_venue_term',
			array( $queries )
		);
		$clause              = static fn( int $term_id ): array => array(
			'taxonomy' => Venue::TAXONOMY,
			'terms'    => array( $term_id ),
			'field'    => 'term_id',
		);

		wp_set_current_user( 0 );

		$this->assertTrue(
			$finds(
				array(
					'relation' => 'AND',
					array(
						'relation' => 'OR',
						$clause( $open ),
						$clause( $private ),
					),
				)
			),
			'A hidden term in a nested clause is found.'
		);
		$this->assertFalse(
			$finds(
				array(
					'relation' => 'AND',
					array( $clause( $open ) ),
					array(
						'taxonomy' => 'gatherpress_topic',
						'terms'    => array( $private ),
						'field'    => 'term_id',
					),
				)
			),
			'An open term, or a hidden term\'s ID in another taxonomy, is not.'
		);
		$this->assertTrue(
			$finds(
				array(
					array(
						'taxonomy' => Venue::TAXONOMY,
						'terms'    => $private,
					),
				)
			),
			'A clause without a field names its terms by ID, as core reads it.'
		);
		$this->assertFalse(
			$finds( array( array( 'taxonomy' => Venue::TAXONOMY ) ) ),
			'A clause without terms names none.'
		);

		$archive         = new WP_Query();
		$archive->is_tax = true;

		$this->assertNull( $archive->tax_query, 'The query has no tax query.' );
		$this->assertFalse(
			$instance->hide_unviewable_venue_archive( false, $archive ),
			'A term archive without a tax query is left alone.'
		);
		$this->assertFalse(
			$instance->hide_unviewable_venue_archive( false, new WP_Query() ),
			'A query that is not a term archive is left alone.'
		);
	}

	/**
	 * A venue restored from the trash, or renamed while unpublished, stays
	 * hidden: its term keeps matching its slug.
	 *
	 * @since 0.37.3
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_a_restored_or_renamed_unpublished_venue_stays_hidden(): void {
		$instance                   = Visibility::get_instance();
		list( $at_restored, $barn ) = $this->create_event_at_named_venue( 'Restored Barn' );
		list( $at_renamed, $shed )  = $this->create_event_at_named_venue( 'Renamed Shed', 'draft' );
		$hidden                     = static fn( int $event_id ): bool
			=> $instance->is_venue_hidden_from_viewer( get_post( $event_id ) );
		$names                      = static fn(): array => get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		wp_trash_post( $barn );
		wp_untrash_post( $barn );
		wp_update_post(
			array(
				'ID'        => $shed,
				'post_name' => 'moved-shed',
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( 'draft', get_post_status( $barn ), 'Core restores the venue as a draft.' );
		$this->assertTrue( $hidden( $at_restored ), 'The restored venue is hidden.' );
		$this->assertTrue(
			Setup::get_instance()->is_event_venue_hidden( get_post( $at_restored ) ),
			'From its event too.'
		);
		$this->assertTrue( $hidden( $at_renamed ), 'The renamed draft is hidden.' );
		$this->assertNotContains( 'Restored Barn', $names(), 'The term list leaves out the restored venue.' );
		$this->assertNotContains( 'Renamed Shed', $names(), 'And the renamed draft.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertContains( 'Restored Barn', $names(), 'An Editor still gets the restored venue.' );

		wp_set_current_user( 0 );
	}

	/**
	 * An event whose venue term matches no venue hides it from whoever can't
	 * edit others' venues, and the term stays out of term lists.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::is_venue_hidden_from_viewer
	 * @covers \GatherPress\Core\Venue\Setup::is_event_venue_hidden
	 * @covers ::has_orphaned_venue_term
	 * @covers ::can_edit_others_venues
	 * @covers ::get_orphaned_venue_term_ids
	 *
	 * @return void
	 */
	public function test_a_venue_term_that_matches_no_venue_is_hidden(): void {
		$instance                 = Visibility::get_instance();
		list( $at_open, , $open ) = $this->create_event_at_named_venue( 'Open Hall' );
		$orphan                   = wp_insert_term( 'Old Hall', Venue::TAXONOMY, array( 'slug' => '_hall__trashed' ) );
		$event                    = array(
			'post_type'   => Event::POST_TYPE,
			'post_status' => 'publish',
		);
		$at_orphan                = $this->factory()->post->create( $event );
		$online                   = $this->factory()->post->create( $event );
		$no_venue                 = $this->factory()->post->create( $event );
		$names                    = static fn(): array => get_terms(
			array(
				'taxonomy'   => Venue::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);

		wp_set_object_terms( $at_orphan, $orphan['term_id'], Venue::TAXONOMY );
		( new Event( $online ) )->set_online( true );

		$this->assertTrue( $instance->has_orphaned_venue_term( $at_orphan ), 'The term matches no venue.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $at_open ), 'A published venue\'s term matches it.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $online ), 'The online-event term is not a venue.' );
		$this->assertFalse( $instance->has_orphaned_venue_term( $no_venue ), 'An event without a term has none.' );
		$this->assertSame(
			array( $orphan['term_id'] ),
			Utility::invoke_hidden_method( $instance, 'get_orphaned_venue_term_ids', array( Venue::TAXONOMY ) ),
			'Only that term is found.'
		);

		wp_set_current_user( 0 );

		$this->assertTrue( $instance->is_venue_hidden_from_viewer( get_post( $at_orphan ) ), 'It is hidden.' );
		$this->assertTrue(
			Setup::get_instance()->is_event_venue_hidden( get_post( $at_orphan ) ),
			'From its event too.'
		);
		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $at_open ) ), 'An open venue shows.' );
		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $online ) ), 'An online event shows.' );
		$this->assertNotContains( 'Old Hall', $names(), 'Term lists leave it out.' );
		$this->assertContains( 'Open Hall', $names(), 'And keep the open venue.' );
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( Venue::POST_TYPE ) ),
			'A logged-out viewer edits no venue.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( $instance->is_venue_hidden_from_viewer( get_post( $at_orphan ) ), 'An Editor sees it.' );
		$this->assertContains( 'Old Hall', $names(), 'In term lists too.' );
		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( Venue::POST_TYPE ) ),
			'An Editor edits every venue.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'can_edit_others_venues', array( 'not-a-type' ) ),
			'A post type that does not exist has no venue to edit.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The REST term queries lose the hidden terms whichever arguments they carry.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::hide_unviewable_venue_terms_from_rest
	 *
	 * @return void
	 */
	public function test_hide_unviewable_venue_terms_from_rest_arguments(): void {
		$instance            = Visibility::get_instance();
		list( , , $open )    = $this->create_event_at_named_venue( 'Open Hall' );
		list( , , $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$venue_terms         = array( 'taxonomy' => Venue::TAXONOMY );
		$filter              = static fn( array $args ): array
			=> $instance->hide_unviewable_venue_terms_from_rest( $args );

		wp_set_current_user( 0 );

		$this->assertSame( array(), $filter( array() ), 'A query without a taxonomy is left alone.' );
		$this->assertSame(
			array_merge( $venue_terms, array( 'post' => 1 ) ),
			$filter( array_merge( $venue_terms, array( 'post' => 1 ) ) ),
			'A query for one event\'s terms is left alone.'
		);
		$this->assertSame(
			array( $private ),
			$filter( $venue_terms )['exclude'],
			'A query without exclusions gets the hidden term.'
		);
		$this->assertSame(
			array( $open, $private ),
			$filter( array_merge( $venue_terms, array( 'exclude' => array( $open ) ) ) )['exclude'],
			'A query keeps its own exclusions.'
		);
		$this->assertSame(
			array( $open ),
			$filter( array_merge( $venue_terms, array( 'include' => array( $private, $open ) ) ) )['include'],
			'A hidden term asked for is dropped.'
		);
		$this->assertSame(
			array( 0 ),
			$filter( array_merge( $venue_terms, array( 'include' => array( $private ) ) ) )['include'],
			'Asking only for a hidden term matches none.'
		);
	}

	/**
	 * A venue taxonomy that isn't registered has no hidden terms, and no error.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_hidden_venue_term_ids
	 *
	 * @return void
	 */
	public function test_get_hidden_venue_term_ids_without_the_taxonomy(): void {
		$this->factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'private',
				'post_name'   => 'private-page',
			)
		);
		wp_set_current_user( 0 );

		$this->assertFalse( taxonomy_exists( '_page' ), 'Pages have no shadow taxonomy.' );
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Visibility::get_instance(),
				'get_hidden_venue_term_ids',
				array( array( '_page' ) )
			),
			'get_terms() fails for it, so nothing is found.'
		);
	}

	/**
	 * The hidden term IDs are worked out once per viewer and content state,
	 * and a venue without a slug is skipped.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_hidden_venue_term_ids
	 *
	 * @return void
	 */
	public function test_get_hidden_venue_term_ids_is_remembered(): void {
		$instance                  = Visibility::get_instance();
		list( , $venue, $private ) = $this->create_event_at_named_venue( 'Private Hall', 'private' );
		$hidden_ids                = static fn(): array => Utility::invoke_hidden_method(
			$instance,
			'get_hidden_venue_term_ids',
			array( array( Venue::TAXONOMY ) )
		);

		$this->factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Nameless Hall',
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( array( $private ), $hidden_ids(), 'The private venue\'s term is hidden.' );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'get_hidden_venue_term_ids', array( array() ) ),
			'No taxonomy has no hidden term.'
		);

		$queries = $this->count_queries();

		$this->assertSame( array( $private ), $hidden_ids(), 'Asking again gives the same answer.' );
		$this->assertSame( $queries, $this->count_queries(), 'Asking again runs no query.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( array(), $hidden_ids(), 'Another viewer gets their own answer.' );

		wp_set_current_user( 0 );
		wp_update_post(
			array(
				'ID'          => $venue,
				'post_status' => 'publish',
			)
		);

		$this->assertSame( array(), $hidden_ids(), 'Publishing the venue shows its term again.' );
	}

	/**
	 * Counts the database and post queries run so far.
	 *
	 * @since 0.37.3
	 *
	 * @return int The number of SQL queries plus the number of WP_Query runs.
	 */
	private function count_queries(): int {
		global $wpdb;

		return (int) $wpdb->num_queries + did_action( 'pre_get_posts' );
	}
}
