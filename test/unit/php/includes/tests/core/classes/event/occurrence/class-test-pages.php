<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Pages.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\External\Setup as Calendar_Setup;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Occurrence\Aliases as Occurrence_Aliases;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Move;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Removed_Notice;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP;
use WP_Query;

/**
 * Class Test_Pages.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Pages
 */
class Test_Pages extends Base {

	/**
	 * The last redirect, as URL and status.
	 *
	 * @since TBD
	 * @var array{0: string, 1: int}|null
	 */
	protected ?array $redirected = null;

	/**
	 * The `Current_Occurrence` occurrences and `Removed_Notice` state each test found, put back after it.
	 *
	 * @since TBD
	 *
	 * @var array{current: mixed, noticed: mixed}
	 */
	protected array $found = array(
		'current' => array(),
		'noticed' => false,
	);

	/**
	 * Capture redirects instead of sending them, and reset the notice and current occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->redirected = null;
		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ), 10, 2 );
		$this->found = array(
			'current' => Utility::get_hidden_property( Current_Occurrence::get_instance(), 'current' ),
			'noticed' => Utility::get_hidden_property( Removed_Notice::get_instance(), 'noticed' ),
		);
		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Put back the singleton state the test found.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', $this->found['current'] );
		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', $this->found['noticed'] );

		parent::tear_down();
	}

	/**
	 * Record a redirect and stop it.
	 *
	 * @since TBD
	 *
	 * @param string $location The URL.
	 * @param int    $status   The status.
	 *
	 * @return bool False, so no header is sent.
	 */
	public function capture_redirect( string $location, int $status ): bool {
		$this->redirected = array( $location, $status );

		return false;
	}

	/**
	 * A published series repeating Mondays and Fridays every other week from a Monday in 2026.
	 *
	 * Its occurrences run Nov 30, Dec 4, Dec 14, Dec 18, Dec 28 and so on, at 19:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string|null $ends_on The last occurrence, if any.
	 *
	 * @return int The post ID.
	 */
	protected function series( ?string $ends_on = null ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_name'   => 'biweekly',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2026-11-30',
					'ends_on'   => $ends_on,
					'rrule'     => 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 90,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Visit an occurrence URL of an event, with plain permalinks, and resolve it.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The key in the URL.
	 *
	 * @return void
	 */
	protected function visit( int $post_id, string $key ): void {
		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, $key, get_permalink( $post_id ) ) );
		Occurrence_Pages::get_instance()->resolve();
	}

	/**
	 * The class's hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Occurrence_Pages::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'init',
					'priority' => 11,
					'callback' => array( $instance, 'add_rewrite_rules' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'template_redirect',
					'priority' => 9,
					'callback' => array( $instance, 'resolve' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'query_vars',
					'priority' => 10,
					'callback' => array( $instance, 'add_query_var' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'request',
					'priority' => 10,
					'callback' => array( $instance, 'split_key' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'pre_get_posts',
					'priority' => 10,
					'callback' => array( $instance, 'find_by_path' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'redirect_canonical',
					'priority' => 10,
					'callback' => array( $instance, 'keep_split_url' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'post_type_link',
					'priority' => 10,
					'callback' => array( $instance, 'link' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_robots',
					'priority' => 10,
					'callback' => array( $instance, 'robots' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_sitemaps_posts_query_args',
					'priority' => 10,
					'callback' => array( $instance, 'sitemap_query_args' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'wp_sitemaps_posts_entry',
					'priority' => 10,
					'callback' => array( $instance, 'sitemap_entry' ),
				),
			),
			$instance
		);
	}

	/**
	 * What WordPress adds to the end of an occurrence's query arg becomes its own query var.
	 *
	 * @since TBD
	 *
	 * @covers ::split_key
	 *
	 * @return void
	 */
	public function test_split_key(): void {
		$instance = Occurrence_Pages::get_instance();
		$key      = '20990112T190000';
		$cases    = array(
			$key . '/'                => array(),
			$key . '/comment-page-2/' => array( 'cpage' => '2' ),
			$key . '/comment-page-2'  => array( 'cpage' => '2' ),
			$key . '/feed/'           => array( 'feed' => 'feed' ),
			$key . '/feed/atom/'      => array( 'feed' => 'atom' ),
			$key . '/embed/'          => array( 'embed' => 'embed' ),
			$key . '/3/'              => array( 'page' => '3' ),
		);

		foreach ( $cases as $value => $added ) {
			$this->assertSame(
				array_merge(
					array(
						'name'                      => 'e',
						Occurrence_Pages::QUERY_VAR => $key,
					),
					$added
				),
				$instance->split_key(
					array(
						'name'                      => 'e',
						Occurrence_Pages::QUERY_VAR => $value,
					)
				),
				$value
			);
		}

		$unchanged = array( $key, $key . '/other/', $key . '/3/4/', 'nonsense/3/', '/', array( $key . '/' ) );

		foreach ( $unchanged as $value ) {
			$vars = array( Occurrence_Pages::QUERY_VAR => $value );

			$this->assertSame( $vars, $instance->split_key( $vars ) );
		}

		$this->assertSame( array( 'name' => 'e' ), $instance->split_key( array( 'name' => 'e' ) ) );
	}

	/**
	 * Only an occurrence's URL with an ending is kept from core's redirect.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_split_url
	 *
	 * @return void
	 */
	public function test_keep_split_url(): void {
		$instance = Occurrence_Pages::get_instance();
		$url      = 'https://example.org/?my_event=e&' . Occurrence_Pages::QUERY_VAR . '=20990112T190000';

		$this->assertFalse( $instance->keep_split_url( 'https://example.org/to/', $url . '/comment-page-2/' ) );
		$this->assertFalse( $instance->keep_split_url( 'https://example.org/to/', $url . '%2Ffeed%2F' ) );

		foreach ( array( $url, $url . '/other/', 'https://example.org/feed/' ) as $other ) {
			$this->assertSame(
				'https://example.org/to/',
				$instance->keep_split_url( 'https://example.org/to/', $other )
			);
		}
	}

	/**
	 * A rule routes each event post type's occurrence URLs, and the key is a query var.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rewrite_rules
	 * @covers ::rules
	 * @covers ::add_query_var
	 *
	 * @return void
	 */
	public function test_routing(): void {
		global $wp_rewrite;

		register_post_type(
			'gp_unrouted',
			array(
				'public'   => true,
				'rewrite'  => false,
				'supports' => array( Event::SUPPORT ),
			)
		);

		Occurrence_Pages::get_instance()->add_rewrite_rules();

		$slug  = get_post_type_object( Event::POST_TYPE )->rewrite['slug'];
		$rules = $wp_rewrite->extra_rules_top;

		$this->assertArrayHasKey( $slug . '/([^/]+)/(\d{8}(?:T\d{6})?)(?:/([0-9]+))?/?$', $rules );
		$this->assertStringContainsString( Occurrence_Pages::QUERY_VAR . '=$matches[2]', implode( ' ', $rules ) );
		$this->assertContains(
			Occurrence_Pages::QUERY_VAR,
			Occurrence_Pages::get_instance()->add_query_var( array() )
		);

		$found = array();

		foreach ( array( Event::POST_TYPE, 'gp_unrouted' ) as $post_type ) {
			$type    = get_post_type_object( $post_type );
			$found[] = Utility::invoke_hidden_method( Occurrence_Pages::get_instance(), 'rules', array( $type ) );
		}

		unregister_post_type( 'gp_unrouted' );

		$this->assertCount( 4, $found[0] );
		$this->assertSame( array(), $found[1], 'A post type without pretty links has no rules.' );
	}

	/**
	 * Saved rules without the occurrence rule, as after an update, are deleted so WordPress rebuilds them.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rewrite_rules
	 * @covers ::rules
	 *
	 * @return void
	 */
	public function test_stale_rules_are_rebuilt(): void {
		global $wp_rewrite;

		$this->set_permalink_structure( '/%postname%/' );

		$instance = Occurrence_Pages::get_instance();
		$regex    = get_post_type_object( Event::POST_TYPE )->rewrite['slug']
			. '/([^/]+)/(\d{8}(?:T\d{6})?)(?:/([0-9]+))?/?$';

		$instance->add_rewrite_rules();
		$wp_rewrite->flush_rules( false );
		$instance->add_rewrite_rules();

		$this->assertArrayHasKey( $regex, get_option( 'rewrite_rules' ), 'Saved rules with the occurrence rule stay.' );

		$saved = get_option( 'rewrite_rules' );

		unset( $saved[ $regex ] );
		update_option( 'rewrite_rules', $saved );
		$instance->add_rewrite_rules();

		$this->assertFalse( get_option( 'rewrite_rules' ), 'Saved rules without it are deleted.' );

		$this->set_permalink_structure( '' );
	}

	/**
	 * Occurrence URLs route behind a permalink front and with path-info permalinks, with and without `with_front`.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rewrite_rules
	 * @covers ::rules
	 *
	 * @return void
	 */
	public function test_routing_with_a_front(): void {
		global $wp_rewrite;

		$event = get_post_type_object( Event::POST_TYPE )->rewrite['slug'];
		$cases = array(
			'/blog/%postname%/'      => array(
				"/{$event}/talk/20261214T190000/",
				'/blog/meetup/talk/20261214T190000/',
			),
			'/index.php/%postname%/' => array(
				"/index.php/{$event}/talk/20261214T190000/",
				'/index.php/meetup/talk/20261214T190000/',
			),
		);

		foreach ( $cases as $structure => $paths ) {
			$this->set_permalink_structure( $structure );
			register_post_type(
				'gp_fronted',
				array(
					'public'   => true,
					'rewrite'  => array(
						'slug'       => 'meetup',
						'with_front' => true,
					),
					'supports' => array( Event::SUPPORT ),
				)
			);
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			$wp_rewrite->flush_rules( false );

			foreach ( $paths as $path ) {
				$vars = $this->parse_request( $path );

				$case = $structure . ' ' . $path;

				$this->assertSame( '20261214T190000', $vars[ Occurrence_Pages::QUERY_VAR ] ?? null, $case );
				$this->assertSame( 'talk', $vars['name'] ?? null, $case );
			}

			$vars = $this->parse_request( "{$paths[0]}2/" );

			$this->assertSame(
				'20261214T190000',
				$vars[ Occurrence_Pages::QUERY_VAR ] ?? null,
				'An occurrence\'s second page.'
			);
			$this->assertSame( '2', $vars['page'] ?? null, 'Failed to assert the page number is read.' );

			unregister_post_type( 'gp_fronted' );
		}

		$this->set_permalink_structure( '' );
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
		$wp->parse_request();

		$_SERVER = $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated

		return $wp->query_vars;
	}

	/**
	 * The occurrence a URL names, read before the page resolves.
	 *
	 * @since TBD
	 *
	 * @covers ::requested
	 *
	 * @return void
	 */
	public function test_requested(): void {
		$post_id  = $this->series();
		$instance = Occurrence_Pages::get_instance();

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261218T190000', get_permalink( $post_id ) ) );

		$this->assertSame(
			'20261218T190000',
			$instance->requested( $post_id )?->recurrence_id,
			'An occurrence the series has.'
		);

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261216T190000', get_permalink( $post_id ) ) );

		$this->assertNull( $instance->requested( $post_id ), 'An occurrence the series does not have.' );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertNull( $instance->requested( $post_id ), 'No occurrence in the URL.' );
	}

	/**
	 * Only an event page whose URL has an occurrence the event doesn't have is unknown, and never a protected event's.
	 *
	 * @since TBD
	 *
	 * @covers ::is_unknown_occurrence
	 *
	 * @return void
	 */
	public function test_is_unknown_occurrence(): void {
		$post_id   = $this->series();
		$instance  = Occurrence_Pages::get_instance();
		$permalink = get_permalink( $post_id );
		$missing   = add_query_arg( Occurrence_Pages::QUERY_VAR, '20261218', $permalink );

		$this->go_to( $missing );
		$this->assertTrue( $instance->is_unknown_occurrence(), 'A date-only URL is not an occurrence\'s key.' );

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261218T190000', $permalink ) );
		$this->assertFalse( $instance->is_unknown_occurrence(), 'An occurrence the series has.' );

		$this->go_to( $permalink );
		$this->assertFalse( $instance->is_unknown_occurrence(), 'No occurrence in the URL.' );

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261218', home_url( '/' ) ) );
		$this->assertFalse( $instance->is_unknown_occurrence(), 'Not a single post.' );

		$other = get_permalink( $this->factory()->post->create() );

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261218', $other ) );
		$this->assertFalse( $instance->is_unknown_occurrence(), 'Not an event.' );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);

		$this->go_to( $missing );
		$this->assertFalse(
			$instance->is_unknown_occurrence(),
			'A protected event does not say which occurrences it has.'
		);
	}

	/**
	 * An occurrence's URL is a path segment with pretty permalinks, and a query arg without.
	 *
	 * @since TBD
	 *
	 * @covers ::url
	 *
	 * @return void
	 */
	public function test_url(): void {
		$this->assertSame(
			'https://example.org/event/biweekly/20261214T190000/',
			Occurrence_Pages::url( 'https://example.org/event/biweekly/', '20261214T190000' )
		);
		$this->assertSame(
			'https://example.org/?gatherpress_event=biweekly&gatherpress_occurrence=20261214T190000',
			Occurrence_Pages::url( 'https://example.org/?gatherpress_event=biweekly', '20261214T190000' )
		);
	}

	/**
	 * A repeating event's row links to its occurrence, and an event without rules keeps its link.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 *
	 * @return void
	 */
	public function test_link(): void {
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$instance = Occurrence_Pages::get_instance();
		$date     = array(
			'recurrence_id'      => '20261214T190000',
			'datetime_start'     => '2026-12-14 19:00:00',
			'datetime_start_gmt' => '2026-12-14 19:00:00',
			'datetime_end'       => '2026-12-14 20:30:00',
			'datetime_end_gmt'   => '2026-12-14 20:30:00',
			'timezone'           => 'UTC',
		);

		$this->assertSame( 'https://example.org/e/', $instance->link( 'https://example.org/e/', get_post( $series ) ) );

		Current_Occurrence::get_instance()->set( $series, $date );
		Current_Occurrence::get_instance()->set( $one_off, $date );

		$this->assertSame(
			'https://example.org/e/20261214T190000/',
			$instance->link( 'https://example.org/e/', get_post( $series ) )
		);
		$this->assertSame(
			'https://example.org/o/',
			$instance->link( 'https://example.org/o/', get_post( $one_off ) )
		);
	}

	/**
	 * A password-protected event's links and occurrence URLs don't reveal its occurrences without the password.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 * @covers ::resolve
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::add_notice
	 *
	 * @return void
	 */
	public function test_password_protected(): void {
		$post_id  = $this->series();
		$instance = Occurrence_Pages::get_instance();
		$target   = Occurrence_Pages::url( get_permalink( $post_id ), '20261214T190000' );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);
		$this->visit( $post_id, '20261214' );

		$this->assertNull( $this->redirected, 'No redirect reveals the time.' );
		$this->assertEmpty( Current_Occurrence::get_instance()->get( $post_id ), 'No occurrence is shown.' );

		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261208' ) );
		setup_postdata( get_post( $post_id ) );

		$this->assertSame(
			'<p>Form</p>',
			Removed_Notice::get_instance()->add_notice( '<p>Form</p>' ),
			'No notice tells days apart.'
		);

		wp_reset_postdata();

		Current_Occurrence::get_instance()->set( $post_id, array( 'recurrence_id' => '20261214T190000' ) );

		$this->assertSame(
			'https://example.org/e/',
			$instance->link( 'https://example.org/e/', get_post( $post_id ) )
		);

		add_filter( 'post_password_required', '__return_false' );

		$this->assertSame(
			'https://example.org/e/20261214T190000/',
			$instance->link( 'https://example.org/e/', get_post( $post_id ) ),
			'With the password, the link names the occurrence.'
		);

		$this->visit( $post_id, '20261214' );

		$this->assertSame( array( $target, 302 ), $this->redirected, 'With the password, the URL resolves.' );

		remove_filter( 'post_password_required', '__return_false' );
	}

	/**
	 * An occurrence URL shows that occurrence on the event's page.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 *
	 * @return void
	 */
	public function test_resolve_shows_the_occurrence(): void {
		$post_id = $this->series();

		$this->visit( $post_id, '20261218T190000' );

		$this->assertNull( $this->redirected );
		$this->assertSame(
			'2026-12-18 19:00:00',
			Current_Occurrence::get_instance()->get( $post_id )['datetime_start'] ?? null
		);
		$this->assertSame( '2026-12-18 19:00:00', ( new Event( $post_id ) )->get_datetime()['datetime_start'] );
	}

	/**
	 * A loop of the same series on an occurrence page shows each row's occurrence, then the page's again.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 *
	 * @return void
	 */
	public function test_loop_on_an_occurrence_page(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->series();
		$current = Current_Occurrence::get_instance();

		$this->visit( $post_id, '20261218T190000' );

		$loop = new WP_Query(
			array(
				'post_type'               => Event::POST_TYPE,
				'post__in'                => array( $post_id ),
				'gatherpress_event_query' => 'upcoming',
				'posts_per_page'          => 3,
			)
		);
		$seen = array();

		while ( $loop->have_posts() ) {
			$loop->the_post();
			$seen[] = $current->get( $post_id )['recurrence_id'] ?? null;
		}

		wp_reset_postdata();

		$this->assertCount( 3, array_unique( array_filter( $seen ) ), 'Each row shows its own occurrence.' );
		$this->assertSame( '20261218T190000', $current->get( $post_id )['recurrence_id'] ?? null, 'Then the page\'s.' );
	}

	/**
	 * A date-only URL, or a key whose time moved, goes to that day's date.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::send_elsewhere
	 * @covers \GatherPress\Core\Event\Occurrence\Permalink::day_of
	 * @covers ::first_on
	 * @covers ::redirect
	 *
	 * @return void
	 */
	public function test_resolve_same_day(): void {
		$post_id = $this->series();
		$target  = Occurrence_Pages::url( get_permalink( $post_id ), '20261214T190000' );

		$this->visit( $post_id, '20261214' );
		$this->assertSame( array( $target, 302 ), $this->redirected );

		$this->redirected = null;
		$this->visit( $post_id, '20261214T200000' );
		$this->assertSame( array( $target, 302 ), $this->redirected );
	}

	/**
	 * A published series on Mondays at 19:00 UTC from January 5, 2099, moved to 20:00 from January 12, and then to
	 * Tuesdays from February 2.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function moved_series(): int {
		$post_id = (int) $this->event_with( array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;BYDAY=MO' ) ) )->post->ID;

		$this->change_times( $post_id, '20:00' );
		$this->assertTrue(
			( new Event( $post_id ) )->rules()->change_from(
				'2099-02-02',
				array( $this->rule( '2099-02-03', 'FREQ=WEEKLY;BYDAY=TU', array( 'times' => array( '20:00' ) ) ) )
			)
		);

		return $post_id;
	}

	/**
	 * Change the times of a series on Mondays from January 12, 2099.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id  The event post ID.
	 * @param string ...$times The new times.
	 *
	 * @return void
	 */
	protected function change_times( int $post_id, string ...$times ): void {
		$this->assertTrue(
			( new Event( $post_id ) )->rules()->change_from(
				'2099-01-12',
				array( $this->rule( '2099-01-12', 'FREQ=WEEKLY;BYDAY=MO', array( 'times' => $times ) ) )
			)
		);
	}

	/**
	 * A moved occurrence's calendar links keep their endpoint and query args, with plain permalinks.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::moved_to
	 * @covers ::carried_to
	 * @covers ::carried_from
	 * @covers ::next_url
	 * @covers ::path_vars
	 *
	 * @return void
	 */
	public function test_moved_occurrence_keeps_the_endpoint(): void {
		$post_id = $this->moved_series();
		$plain   = get_permalink( $post_id );
		$moved   = array(
			array( '20990119', '20990119T200000' ),
			array( '20990119T190000', '20990119T200000' ),
			// To another day. The first time it had moved twice.
			array( '20990202', '20990203T200000' ),
			array( '20990202T190000', '20990203T200000' ),
		);

		foreach ( $moved as list( $key, $new_key ) ) {
			$target = Occurrence_Pages::url( $plain, $new_key );

			foreach ( array( 'ical', 'outlook', 'google-calendar', 'yahoo-calendar' ) as $slug ) {
				$args = '&' . Calendar_Setup::QUERY_VAR . '=' . $slug . '&utm_source=mail';

				$this->redirected = null;
				$this->go_to( Occurrence_Pages::url( $plain, $key ) . $args );
				Occurrence_Pages::get_instance()->resolve();

				$this->assertSame( array( $target . $args, 302 ), $this->redirected, "{$key} {$slug}" );
			}
		}

		$carried_from = static fn( string $day ): ?string => Utility::invoke_hidden_method(
			Occurrence_Pages::get_instance(),
			'carried_from',
			array( new Event( $post_id ), $day )
		)?->recurrence_id;

		$this->assertSame( '20990203T200000', $carried_from( '20990202' ) );
		$this->assertNull( $carried_from( '20990204' ), 'Nothing moved from this day.' );
	}

	/**
	 * With pretty permalinks, a moved occurrence's calendar links keep their endpoint, and a removed one's are a 404.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::next_url
	 * @covers ::not_found
	 *
	 * @return void
	 */
	public function test_calendar_links_with_pretty_permalinks(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->moved_series();

		$this->set_permalink_structure( '/%postname%/' );
		// Registered while permalinks were plain, so the event type gets its pretty link now.
		get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
		$instance->add_rewrite_rules();
		Calendar_Setup::get_instance()->init_events( Event::POST_TYPE );
		$GLOBALS['wp_rewrite']->flush_rules( false );

		$plain    = get_permalink( $post_id );
		$requests = array(
			'20990119T190000/ical/',
			'20990119/ical/',
			'20990202/ical/',
			'20990119T190000/outlook/',
			'20990119T190000/google-calendar/',
			'20990119T190000/yahoo-calendar/',
			'20990119T190000/feed/',
			'20990119T190000/',
			'20990120T190000/ical/',
			'20200101T190000/ical/',
		);
		$results  = array();

		foreach ( $requests as $request ) {
			$this->redirected = null;
			$this->go_to( $plain . $request );
			$instance->resolve();

			$found = array( $this->redirected, is_404() );

			if ( is_404() ) {
				$found[] = redirect_canonical( $plain . $request, false );
				remove_filter( 'redirect_canonical', '__return_false' );
				$found[] = redirect_canonical( $plain . $request, false );
			}

			$results[ $request ] = $found;
		}

		$GLOBALS['wp_rewrite']->remove_permastruct( Event::POST_TYPE );
		$this->set_permalink_structure( '' );

		foreach ( $requests as $request ) {
			$new_key  = array(
				'20990119' => '20990119T200000',
				'20990202' => '20990203T200000',
			)[ substr( $request, 0, 8 ) ] ?? null;
			$endpoint = substr( $request, (int) strpos( $request, '/' ) + 1 );
			$expected = $new_key
				? array( array( "{$plain}{$new_key}/{$endpoint}", 302 ), false )
				// WordPress would redirect the 404 to the event without the filter that stops it.
				: array( null, true, null, $plain );

			$this->assertSame( $expected, $results[ $request ], $request );
		}
	}

	/**
	 * A removed occurrence's calendar link is a 404, since the next occurrence's download is a different one.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::not_found
	 *
	 * @return void
	 */
	public function test_removed_occurrence_calendar_link(): void {
		$post_id = $this->series();
		$url     = Occurrence_Pages::url( get_permalink( $post_id ), '20261208T190000' )
			. '&' . Calendar_Setup::QUERY_VAR . '=ical';

		$this->go_to( $url );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertNull( $this->redirected );
		$this->assertTrue( is_404() );

		// An array, which WordPress accepts for a query var, is a 404 too, without a PHP warning.
		$this->go_to( str_replace( '=ical', '[]=ical', $url ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertNull( $this->redirected );
		$this->assertTrue( is_404() );
	}

	/**
	 * A client that prefers `text/calendar` gets a removed occurrence's 404 on its page's URL too.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::is_calendar_request
	 *
	 * @return void
	 */
	public function test_negotiated_calendar_request(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->moved_series();
		$server   = $_SERVER;
		$results  = array();

		foreach ( array( 'text/html', 'text/calendar' ) as $type ) {
			foreach ( array( '20990120T190000', '20990119T190000' ) as $key ) {
				$this->redirected       = null;
				$_SERVER['HTTP_ACCEPT'] = $type;
				$this->visit( $post_id, $key );

				$results[ $type ][ $key ] = array(
					null !== $this->redirected,
					is_404(),
					Utility::invoke_hidden_method( $instance, 'is_calendar_request' ),
				);
			}
		}

		$_SERVER = $server;

		$this->assertSame(
			array(
				'text/html'     => array(
					'20990120T190000' => array( true, false, false ),
					'20990119T190000' => array( true, false, false ),
				),
				'text/calendar' => array(
					'20990120T190000' => array( false, true, true ),
					'20990119T190000' => array( true, false, true ),
				),
			),
			$results
		);
	}

	/**
	 * A calendar link for a time that was removed is a 404, even when its day still has another occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::carried_to
	 *
	 * @return void
	 */
	public function test_calendar_link_with_several_times_a_day(): void {
		$instance = Occurrence_Pages::get_instance();
		$ical     = '&' . Calendar_Setup::QUERY_VAR . '=ical';
		$cases    = array(
			'Both moved.'                     => array(
				array( '19:30', '21:30' ),
				'20990119T193000',
				'20990119T213000',
			),
			'The first was removed.'          => array( array( '21:00' ), null, false ),
			'One moved, and one was removed.' => array( array( '20:00' ), '20990119T200000', null ),
		);

		foreach ( $cases as $case => list( $times, $first, $second ) ) {
			$both    = array( 'times' => array( '19:00', '21:00' ) );
			$event   = $this->event_with( array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;BYDAY=MO', $both ) ) );
			$post_id = (int) $event->post->ID;
			$plain   = get_permalink( $post_id );

			$this->change_times( $post_id, ...$times );

			$expected = array_filter(
				array(
					'20990119T190000' => $first,
					'20990119T210000' => $second,
				),
				static fn( mixed $target ): bool => false !== $target
			);

			foreach ( $expected as $key => $target ) {
				$this->redirected = null;
				$this->go_to( Occurrence_Pages::url( $plain, $key ) . $ical );
				$instance->resolve();

				$this->assertSame(
					$target ? Occurrence_Pages::url( $plain, $target ) . $ical : null,
					$this->redirected[0] ?? null,
					"{$case} {$key}"
				);
				$this->assertSame( ! $target, is_404(), "{$case} {$key}" );
				$this->assertSame(
					$target,
					Utility::invoke_hidden_method(
						$instance,
						'carried_to',
						array( new Event( $post_id ), $key )
					)?->recurrence_id,
					"{$case} {$key}"
				);
			}

			// The page still goes to the day's first occurrence, which says which one it is.
			$this->redirected = null;
			$this->visit( $post_id, '20990119T180000' );

			$day_first = Occurrence_Pages::url( $plain, '20990119T' . str_replace( ':', '', $times[0] ) . '00' );

			$this->assertSame( array( $day_first, 302 ), $this->redirected, $case );

			// So does a calendar link that names just the day.
			$this->redirected = null;
			$this->go_to( Occurrence_Pages::url( $plain, '20990119' ) . $ical );
			$instance->resolve();
			$this->assertSame( array( $day_first . $ical, 302 ), $this->redirected, $case );
		}
	}

	/**
	 * A date-only URL follows the occurrences that moved from its day, when they moved to one day.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::moved_to
	 * @covers ::leads_to
	 * @covers ::carried_to
	 * @covers ::carried_from
	 *
	 * @return void
	 */
	public function test_date_only_url_follows_a_move(): void {
		$instance = Occurrence_Pages::get_instance();
		$ical     = '&' . Calendar_Setup::QUERY_VAR . '=ical';
		$times    = array( 'times' => array( '19:00', '21:00' ) );
		$tuesdays = $this->rule( '2099-01-13', 'FREQ=WEEKLY;BYDAY=TU', $times );
		$event    = $this->event_with( array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;BYDAY=MO', $times ) ) );
		$post_id  = (int) $event->post->ID;
		$plain    = get_permalink( $post_id );
		$follow   = function ( string $key, string $args = '' ) use ( $instance, $plain ): ?string {
			$this->redirected = null;
			$this->go_to( Occurrence_Pages::url( $plain, $key ) . $args );
			$instance->resolve();

			return $this->redirected[0] ?? null;
		};

		$this->assertTrue( $event->rules()->change_from( '2099-01-12', array( $tuesdays ) ) );

		// Set here, so this doesn't rest on how a schedule change pairs its occurrences.
		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				'20990119T210000' => '20990120T210000',
				'20990119T190000' => '20990120T190000',
			)
		);

		// Both moved to Tuesday, so its first, for the page, the download and an embed.
		$first = Occurrence_Pages::url( $plain, '20990120T190000' );

		$this->assertSame( $first, $follow( '20990119' ) );
		$this->assertSame( $first . $ical, $follow( '20990119', $ical ) );
		$this->assertSame(
			'20990120T190000',
			$instance->leads_to( new Event( $post_id ), '20990119' )?->recurrence_id
		);

		// Without the first since, the one that's left. The first's own calendar link has nowhere to go.
		update_post_meta(
			$post_id,
			Occurrence_Aliases::META_KEY,
			array(
				'20990119T190000' => '20990120T180000',
				'20990119T210000' => '20990120T210000',
				'20990126T190000' => '20990127T190000',
				'20990126T210000' => '20990203T210000',
			)
		);

		$this->assertSame( Occurrence_Pages::url( $plain, '20990120T210000' ), $follow( '20990119' ) );
		$this->assertNull( $follow( '20990119T190000', $ical ) );
		$this->assertTrue( is_404() );

		// To different days, so neither.
		$this->assertNull( $follow( '20990126', $ical ) );
		$this->assertTrue( is_404() );
	}

	/**
	 * An occurrence the series no longer has goes to the next occurrence, with the removed key for the notice.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::within_dates
	 * @covers ::next_after
	 *
	 * @return void
	 */
	public function test_resolve_removed_occurrence(): void {
		$post_id = $this->series();

		// December 8 is a Tuesday, between the series' occurrences.
		$this->visit( $post_id, '20261208T190000' );

		$this->assertSame(
			array(
				add_query_arg(
					Occurrence_Pages::REMOVED_ARG,
					'20261208T190000',
					Occurrence_Pages::url( get_permalink( $post_id ), '20261214T190000' )
				),
				302,
			),
			$this->redirected
		);

		$ended = $this->series( '2026-12-20' );

		// After the last occurrence: the last occurrence's page, with the notice.
		$last = Occurrence_Pages::url( get_permalink( $ended ), '20261218T190000' );

		$this->visit( $ended, '20261219T190000' );

		$this->assertSame(
			array( add_query_arg( Occurrence_Pages::REMOVED_ARG, '20261219T190000', $last ), 302 ),
			$this->redirected
		);
	}

	/**
	 * A malformed key, or one outside the series' occurrences, is a 404.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::not_found
	 * @covers \GatherPress\Core\Event\Occurrence\Permalink::day_of
	 *
	 * @return void
	 */
	public function test_resolve_not_found(): void {
		$post_id = $this->series();

		foreach ( array( 'soon', '20261332T190000', '20261214T996099', '20200101T190000' ) as $key ) {
			$this->redirected = null;
			$this->visit( $post_id, $key );

			$this->assertTrue( is_404(), $key . ' is a 404.' );
			$this->assertNull( $this->redirected );
		}

		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->visit( $one_off, '20261214T190000' );
		$this->assertTrue( is_404(), 'An event without rules has no other occurrences.' );

		$daily    = $this->series();
		$tomorrow = gmdate( 'Y-m-d', strtotime( '+1 day' ) );

		$changed = ( new Event( $daily ) )->rules()->change_from(
			$tomorrow,
			array(
				array(
					'starts_on' => $tomorrow,
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '20:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$this->assertTrue( $changed );
		$this->visit( $daily, '99991299T200000' );
		$this->assertTrue( is_404(), 'An occurrence past year 9999.' );
	}

	/**
	 * A page that isn't an event, or has no key, is left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 *
	 * @return void
	 */
	public function test_resolve_ignores_other_pages(): void {
		$page = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, '20261214T190000', get_permalink( $page ) ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertFalse( is_404() );

		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->go_to( get_permalink( $one_off ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertNull( $this->redirected, 'An event without rules keeps its plain URL.' );
	}

	/**
	 * The page a redirect lands on says the bookmarked occurrence is no longer on the schedule, once.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::add_notice
	 * @covers \GatherPress\Core\Event\Occurrence\Permalink::day_of
	 *
	 * @return void
	 */
	public function test_add_notice(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();

		update_option( 'date_format', 'F j, Y' );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261208T190000' ) );
		$this->visit( $post_id, '20261214T190000' );
		setup_postdata( get_post( $post_id ) );

		$content = Removed_Notice::get_instance()->add_notice( '<p>Body</p>' );

		$this->assertStringContainsString(
			'December 8, 2026 is no longer on the schedule. This is the next occurrence.',
			$content
		);
		$this->assertStringEndsWith( '<p>Body</p>', $content );
		$this->assertSame(
			'<p>Again</p>',
			Removed_Notice::get_instance()->add_notice( '<p>Again</p>' ),
			'Once per page.'
		);

		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		$this->go_to( get_permalink( $post_id ) );
		setup_postdata( get_post( $post_id ) );

		$this->assertStringContainsString(
			'December 8, 2026 is no longer on the schedule.</p>',
			Removed_Notice::get_instance()->add_notice( '' ),
			'On the series page, without "next occurrence".'
		);

		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => 'soon' ) );

		$this->assertSame(
			'<p>Body</p>',
			Removed_Notice::get_instance()->add_notice( '<p>Body</p>' ),
			'Not for a malformed key.'
		);

		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261214' ) );

		$this->assertSame(
			'<p>Body</p>',
			Removed_Notice::get_instance()->add_notice( '<p>Body</p>' ),
			'Not for a day that still has an occurrence.'
		);

		// A page that isn't an event gets no notice, whatever its URL says.
		$page = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261208' ) );
		$this->go_to( get_permalink( $page ) );
		setup_postdata( get_post( $page ) );

		$this->assertSame( '<p>Page</p>', Removed_Notice::get_instance()->add_notice( '<p>Page</p>' ) );

		wp_reset_postdata();
	}

	/**
	 * The notice for an occurrence of a series in 2099, on the page its old link leads to.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The occurrence's key.
	 *
	 * @return array{string, string} The URL the link redirects to, and the notice there.
	 */
	private function follow_removed( int $post_id, string $key ): array {
		$instance = Occurrence_Pages::get_instance();

		$this->redirected = null;
		$this->visit( $post_id, $key );
		$this->assertNotNull( $this->redirected, $key );

		list( $url ) = $this->redirected;
		$args        = array();

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => $args[ Occurrence_Pages::REMOVED_ARG ] ?? '' ) );
		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		$this->go_to( $url );
		$instance->resolve();
		// The page's own post, which carries the occurrence.
		setup_postdata( get_queried_object() );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the_post() sets it.
		$GLOBALS['post'] = get_queried_object();

		return array(
			remove_query_arg( Occurrence_Pages::REMOVED_ARG, $url ),
			wp_strip_all_tags( Removed_Notice::get_instance()->add_notice( '' ) ),
		);
	}

	/**
	 * An old link to an occurrence a schedule change removed says when, even past the series' new end.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 * @covers ::leads_to
	 * @covers ::moved_to
	 * @covers ::left_on
	 * @covers ::was_scheduled
	 * @covers ::after_removed
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::add_notice
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::text
	 *
	 * @return void
	 */
	public function test_notice_says_when_the_schedule_changed(): void {
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );

		$weekly  = $this->rule( '2099-01-05', 'FREQ=WEEKLY', array( 'times' => array( '14:00', '19:00' ) ) );
		$post_id = (int) $this->event_with( array( $weekly ) )->post->ID;
		$event   = new Event( $post_id );
		$plain   = (string) get_permalink( $post_id );
		$today   = wp_date( 'F j, Y' );
		$change  = function ( string $from, array $rows ) use ( $post_id ): void {
			$this->assertTrue( ( new Event( $post_id ) )->rules()->change_from( $from, $rows ) );
		};

		// From January 19, only every other week, and only in the evening, until February 2.
		$change(
			'2099-01-19',
			array( $this->rule( '2099-01-19', 'FREQ=WEEKLY;INTERVAL=2', array( 'ends_on' => '2099-02-02' ) ) )
		);

		$this->assertSame(
			array(
				Occurrence_Pages::url( $plain, '20990202T190000' ),
				"January 26, 2099 was removed when the schedule changed on {$today}. This is the next occurrence.",
			),
			$this->follow_removed( $post_id, '20990126T190000' )
		);

		// Another occurrence is still on that day, so the notice names the time.
		$this->assertSame(
			array(
				Occurrence_Pages::url( $plain, '20990119T190000' ),
				"January 19, 2099 2:00 pm was removed when the schedule changed on {$today}.",
			),
			$this->follow_removed( $post_id, '20990119T140000' )
		);

		// Past the series' new end, by its key or its date.
		foreach ( array( '20990209T190000', '20990209' ) as $key ) {
			$this->assertSame(
				array(
					Occurrence_Pages::url( $plain, '20990105T140000' ),
					"February 9, 2099 was removed when the schedule changed on {$today}.",
				),
				$this->follow_removed( $post_id, $key ),
				$key
			);
			$this->assertSame(
				'20990105T140000',
				Occurrence_Pages::get_instance()->leads_to( new Event( $post_id ), $key )?->recurrence_id
			);
		}

		// Its calendar link still is a 404, and so is a day the series never had.
		foreach ( array( '20990209T190000&' . Calendar_Setup::QUERY_VAR . '=ical', '20990210T190000' ) as $key ) {
			$this->redirected = null;
			$this->go_to( Occurrence_Pages::url( $plain, $key ) );
			Occurrence_Pages::get_instance()->resolve();
			$this->assertNull( $this->redirected, $key );
			$this->assertTrue( is_404(), $key );
		}

		// The date alone still goes to that day's occurrence, and a crafted link can't claim it was removed.
		$this->assertSame(
			array( Occurrence_Pages::url( $plain, '20990119T190000' ), '' ),
			$this->follow_removed( $post_id, '20990119' )
		);
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20990119' ) );
		$this->assertSame( '', Removed_Notice::get_instance()->add_notice( '' ) );

		// Without repeating at all, the event's one occurrence is at its plain link.
		$this->assertTrue( $event->rules()->replace( array() ) );
		$this->assertSame(
			array( $plain, "January 12, 2099 was removed when the schedule changed on {$today}." ),
			$this->follow_removed( $post_id, '20990112T190000' )
		);
	}

	/**
	 * An occurrence that has ended is noindex; one still to come, and the series page, are not.
	 *
	 * @since TBD
	 *
	 * @covers ::robots
	 *
	 * @return void
	 */
	public function test_robots(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();
		$given    = array( 'max-image-preview' => 'large' );

		$this->visit( $post_id, '20261130T190000' );

		$this->assertSame( $given + array( 'noindex' => true ), $instance->robots( $given ), 'An ended occurrence.' );

		$this->visit( $post_id, '20350101T190000' );

		$this->assertSame( $given, $instance->robots( $given ), 'An occurrence to come.' );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame( $given, $instance->robots( $given ), 'The series page.' );
	}

	/**
	 * A repeating event's plain URL redirects to its next occurrence's page, with the request's endpoint and query
	 * args.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::show_next
	 * @covers ::next_url
	 * @covers ::endpoint
	 *
	 * @return void
	 */
	public function test_plain_url_redirects_to_the_next_occurrence(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();
		$plain    = get_permalink( $post_id );
		$key      = ( new Event( $post_id ) )->occurrences()->primary()->recurrence_id;
		$target   = Occurrence_Pages::url( $plain, $key );

		$this->go_to( $plain );
		$instance->resolve();

		$this->assertSame( array( $target, 302 ), $this->redirected );

		// An empty occurrence in the URL doesn't replace the next one, which would redirect forever.
		$this->redirected = null;
		$this->go_to( $plain . '&cpage=3&utm_source=a%26b&c%26d=e&' . Occurrence_Pages::QUERY_VAR . '=' );
		$instance->resolve();

		$this->assertSame( array( $target . '&cpage=3&utm_source=a%26b&c%26d=e', 302 ), $this->redirected );

		$this->set_permalink_structure( '/%postname%/' );
		// Registered while permalinks were plain, so the event type gets its pretty link now.
		get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
		$instance->add_rewrite_rules();
		$GLOBALS['wp_rewrite']->flush_rules( false );

		$plain = get_permalink( $post_id );
		$cases = array(
			''                                    => '',
			'?gatherpress_rsvp_token=1_a&b[]=c+d' => '?gatherpress_rsvp_token=1_a&b%5B0%5D=c%20d',
			'?a%26b=1&c%23d=2'                    => '?a%26b=1&c%23d=2',
			'?gatherpress_calendar=junk'          => '?gatherpress_calendar=junk',
			'?page=2&cpage=3'                     => '?page=2&cpage=3',
			'2/?p=1&name=x'                       => '2/',
			'comment-page-3/?a=b'                 => 'comment-page-3/?a=b',
			'feed/'                               => 'feed/',
			'feed/atom/'                          => 'feed/atom/',
			'embed/'                              => 'embed/',
			'ical/'                               => 'ical/',
		);
		$vars  = array(
			'?gatherpress_calendar=junk' => array( Calendar_Setup::QUERY_VAR => 'junk' ),
			'?page=2&cpage=3'            => array(
				'page'  => 2,
				'cpage' => 3,
			),
			'2/?p=1&name=x'              => array( 'page' => 2 ),
			'comment-page-3/?a=b'        => array( 'cpage' => 3 ),
			'feed/'                      => array( 'feed' => 'feed' ),
			'feed/atom/'                 => array( 'feed' => 'atom' ),
			'embed/'                     => array( 'embed' => 'true' ),
			'ical/'                      => array( Calendar_Setup::QUERY_VAR => 'ical' ),
		);

		$results = array();

		foreach ( array_keys( $cases ) as $request ) {
			$this->go_to( $plain );
			$_SERVER['REQUEST_URI'] = wp_parse_url( $plain, PHP_URL_PATH ) . $request;

			foreach ( $vars[ $request ] ?? array() as $var => $value ) {
				set_query_var( $var, $value );
			}

			$instance->resolve();

			$args = array();

			wp_parse_str( (string) wp_parse_url( $request, PHP_URL_QUERY ), $args );

			$results[ $request ] = array(
				$this->redirected,
				Utility::invoke_hidden_method(
					$instance,
					'endpoint',
					array( Utility::invoke_hidden_method( $instance, 'path_vars', array( $args ) ) )
				),
			);
		}

		$GLOBALS['wp_rewrite']->remove_permastruct( Event::POST_TYPE );
		$this->set_permalink_structure( '' );

		foreach ( $cases as $request => $expected ) {
			$path = untrailingslashit( (string) strtok( $expected, '?' ) );
			$path = str_starts_with( $expected, '?' ) ? '' : $path;

			$this->assertSame( array( "{$plain}{$key}/{$expected}", 302 ), $results[ $request ][0], $request );
			$this->assertSame( $path, $results[ $request ][1], $request );
		}
	}

	/**
	 * Requests that have to stay on a repeating event's plain URL aren't redirected, and show its next occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::can_redirect
	 * @covers ::show_next
	 *
	 * @return void
	 */
	public function test_plain_url_keeps_other_requests(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();
		$plain    = get_permalink( $post_id );
		$key      = ( new Event( $post_id ) )->occurrences()->primary()->recurrence_id;
		$server   = $_SERVER;
		$html     = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
		$cases    = array(
			'A page view.'           => array( '', 'GET', $html, true ),
			'A HEAD request.'        => array( '', 'HEAD', '*/*', true ),
			'An editor\'s preview.'  => array( '&preview=true', 'GET', $html, false ),
			'An embed.'              => array( '&embed=true', 'GET', $html, true ),
			'A feed.'                => array( '&feed=rss2', 'GET', $html, true ),
			'A calendar download.'   => array( '&' . Calendar_Setup::QUERY_VAR . '=ical', 'GET', $html, true ),
			'A form.'                => array( '', 'POST', $html, false ),
			'An ActivityPub server.' => array( '', 'GET', 'application/activity+json, text/html;q=0.1', false ),
			'A JSON-LD client.'      => array( '', 'GET', 'application/ld+json; profile="x"', false ),
		);
		$results  = array();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		foreach ( $cases as $case => list( $args, $method, $accept ) ) {
			$this->redirected = null;
			$this->go_to( $plain . $args );
			$_SERVER['REQUEST_METHOD'] = $method;
			$_SERVER['HTTP_ACCEPT']    = $accept;

			$post      = get_queried_object();
			$redirects = Utility::invoke_hidden_method( $instance, 'can_redirect', array( $post ) );

			$instance->resolve();

			$date = Current_Occurrence::from_post( get_queried_object() );

			$results[ $case ] = array( $redirects, null !== $this->redirected, $date['recurrence_id'] ?? null );
		}

		$_SERVER = $server;

		foreach ( $cases as $case => list( , , , $redirects ) ) {
			$this->assertSame( array( $redirects, $redirects, $redirects ? null : $key ), $results[ $case ], $case );
		}

		// Anyone can add the preview arg to a URL, which doesn't make it a preview for them.
		wp_set_current_user( 0 );
		$this->redirected = null;
		$this->go_to( $plain . '&preview=true' );
		$instance->resolve();

		$this->assertSame( array( Occurrence_Pages::url( $plain, $key ) . '&preview=true', 302 ), $this->redirected );
	}

	/**
	 * An occurrence's comment pages, comments feed and embed route to the occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rewrite_rules
	 * @covers ::rules
	 *
	 * @return void
	 */
	public function test_routing_endpoints(): void {
		global $wp_rewrite;

		$feeds = $wp_rewrite->feeds;

		$this->set_permalink_structure( '/%postname%/' );
		// A feed a plugin adds, as add_feed() does.
		$wp_rewrite->feeds[] = 'gp-json';
		Occurrence_Pages::get_instance()->add_rewrite_rules();
		$GLOBALS['wp_rewrite']->flush_rules( false );

		$slug  = get_post_type_object( Event::POST_TYPE )->rewrite['slug'];
		$cases = array(
			'comment-page-2/' => array( 'cpage', '2' ),
			'feed/'           => array( 'feed', 'feed' ),
			'feed/atom/'      => array( 'feed', 'atom' ),
			'feed/gp-json/'   => array( 'feed', 'gp-json' ),
			'embed/'          => array( 'embed', 'true' ),
		);
		$found = array();

		foreach ( array_keys( $cases ) as $path ) {
			$found[ $path ] = $this->parse_request( "/{$slug}/talk/20261214T190000/{$path}" );
		}

		$wp_rewrite->feeds = $feeds;

		$this->set_permalink_structure( '' );

		foreach ( $cases as $path => list( $var, $value ) ) {
			$this->assertSame( '20261214T190000', $found[ $path ][ Occurrence_Pages::QUERY_VAR ] ?? null, $path );
			$this->assertSame( 'talk', $found[ $path ]['name'] ?? null, $path );
			$this->assertSame( $value, $found[ $path ][ $var ] ?? null, $path );
		}
	}

	/**
	 * A nested event of a hierarchical post type goes to its next occurrence's page, which finds it.
	 *
	 * @since TBD
	 *
	 * @covers ::rules
	 * @covers ::post_route
	 * @covers ::show_next
	 *
	 * @return void
	 */
	public function test_nested_event(): void {
		$instance = Occurrence_Pages::get_instance();
		$found    = array();
		$cases    = array(
			'nested' => true,
			'no-var' => false,
		);

		// The nested event's own page, which core routes, needs a structure that doesn't start with a wildcard.
		$this->set_permalink_structure( '/%year%/%postname%/' );

		foreach ( $cases as $slug => $query_var ) {
			register_post_type(
				'gp_nested',
				array(
					'public'       => true,
					'hierarchical' => true,
					'query_var'    => $query_var,
					'rewrite'      => array( 'slug' => $slug ),
					'supports'     => array( 'title', 'page-attributes', Event::SUPPORT ),
				)
			);
			$instance->add_rewrite_rules();
			$GLOBALS['wp_rewrite']->flush_rules( false );

			$parent  = $this->factory()->post->create(
				array(
					'post_type' => 'gp_nested',
					'post_name' => 'parent',
				)
			);
			$post_id = $this->series();

			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_type'   => 'gp_nested',
					'post_parent' => $parent,
					'post_name'   => 'child',
				)
			);

			$this->redirected = null;
			$this->go_to( get_permalink( $post_id ) );
			$instance->resolve();

			$target = $this->redirected[0] ?? '';

			$this->go_to( $target );

			$child = get_queried_object_id();
			$key   = get_query_var( Occurrence_Pages::QUERY_VAR );
			// Embeds and pingbacks look an occurrence's page up by its URL.
			$by_url = url_to_postid( $target );

			// A draft is not found through its path by a logged-out viewer.
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
			$this->go_to( $target );

			$is_hidden = is_404();

			$this->go_to( home_url( "/{$slug}/parent/20261214T190000/" ) );

			$top            = get_queried_object_id();
			$found[ $slug ] = array(
				$target,
				$key,
				$child === $post_id,
				$top === $parent,
				$by_url === $post_id,
				$is_hidden,
			);

			wp_delete_post( $post_id, true );
			wp_delete_post( $parent, true );
			unregister_post_type( 'gp_nested' );
		}

		$this->set_permalink_structure( '' );

		foreach ( $found as $slug => list( $target, $key, $is_child, $is_parent, $has_url, $is_hidden ) ) {
			$this->assertStringEndsWith( "/{$slug}/parent/child/{$key}/", $target );
			$this->assertNotSame( '', $key, $slug );
			$this->assertTrue( $is_child, 'The occurrence\'s page is the event\'s: ' . $slug );
			$this->assertTrue( $has_url, 'The occurrence\'s URL is the event\'s: ' . $slug );
			$this->assertTrue( $is_hidden, 'A draft\'s occurrence is not found: ' . $slug );
			$this->assertTrue( $is_parent, 'A top-level event\'s occurrence still routes: ' . $slug );
		}
	}

	/**
	 * A post of a hierarchical type without a query var is found by its path, for occurrences and calendars only.
	 *
	 * @since TBD
	 *
	 * @covers ::find_by_path
	 *
	 * @return void
	 */
	public function test_find_by_path(): void {
		$instance = Occurrence_Pages::get_instance();
		$types    = array(
			'gp_no_var' => array( true, false ),
			'gp_var'    => array( true, true ),
			'gp_flat'   => array( false, false ),
		);

		foreach ( $types as $type => list( $hierarchical, $query_var ) ) {
			register_post_type(
				$type,
				array(
					'public'       => true,
					'hierarchical' => $hierarchical,
					'query_var'    => $query_var,
				)
			);
		}

		try {
			$parent = $this->factory()->post->create(
				array(
					'post_type' => 'gp_no_var',
					'post_name' => 'parent',
				)
			);
			$child  = $this->factory()->post->create(
				array(
					'post_type'   => 'gp_no_var',
					'post_name'   => 'child',
					'post_parent' => $parent,
				)
			);
			$vars   = array(
				'post_type'                 => 'gp_no_var',
				'name'                      => 'parent/child',
				Occurrence_Pages::QUERY_VAR => '20261214',
			);
			$found  = array(
				'an occurrence'   => array( $vars, 'child', $child ),
				'a calendar link' => array(
					array(
						'post_type'               => 'gp_no_var',
						'name'                    => 'parent',
						Calendar_Setup::QUERY_VAR => 'ical',
					),
					'parent',
					$parent,
				),
				'another parent'  => array( array( 'name' => 'other/child' ) + $vars, 'other/child', 0 ),
				'no parent'       => array( array( 'name' => 'child' ) + $vars, 'child', 0 ),
			);

			foreach ( $found as $label => list( $request, $name, $post_id ) ) {
				$query             = new WP_Query();
				$query->query_vars = $request;

				$instance->find_by_path( $query );

				$this->assertSame( $name, $query->get( 'name' ), $label );
				$this->assertSame( array( $post_id ), $query->get( 'post__in' ), $label );

				// As when a plugin runs the page's query again, whose name is no longer the path.
				$instance->find_by_path( $query );

				$this->assertSame( array( $post_id ), $query->get( 'post__in' ), $label . ', again' );
				$this->assertSame( $post_id, ( new WP_Query( $request ) )->post->ID ?? 0, $label );
			}

			$unchanged = array(
				'another request'   => array_diff_key( $vars, array( Occurrence_Pages::QUERY_VAR => '' ) ),
				'no name'           => array_diff_key( $vars, array( 'name' => '' ) ),
				'an empty name'     => array( 'name' => '' ) + $vars,
				'a list of names'   => array( 'name' => array( 'parent' ) ) + $vars,
				'no type'           => array_diff_key( $vars, array( 'post_type' => '' ) ),
				'a list of types'   => array( 'post_type' => array( 'gp_no_var' ) ) + $vars,
				'an unknown type'   => array( 'post_type' => 'gp_none' ) + $vars,
				'its own query var' => array( 'post_type' => 'gp_var' ) + $vars,
				'a flat type'       => array( 'post_type' => 'gp_flat' ) + $vars,
			);

			foreach ( $unchanged as $label => $request ) {
				$query             = new WP_Query();
				$query->query_vars = $request;

				$instance->find_by_path( $query );

				$this->assertSame( $request, $query->query_vars, $label );
			}
		} finally {
			foreach ( array_keys( $types ) as $type ) {
				unregister_post_type( $type );
			}
		}
	}

	/**
	 * A link with args of its own keeps them once, and takes the request's endpoint as an arg.
	 *
	 * @since TBD
	 *
	 * @covers ::next_url
	 * @covers ::path_vars
	 *
	 * @return void
	 */
	public function test_plain_url_with_its_own_args(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();
		$date     = ( new Event( $post_id ) )->occurrences()->primary();
		$link     = static fn(): string => 'https://example.org/event/biweekly/?lang=en';
		$server   = $_SERVER;

		$this->go_to( get_permalink( $post_id ) );
		add_filter( 'post_type_link', $link );
		set_query_var( 'feed', 'atom' );

		$_SERVER['REQUEST_URI'] = '/event/biweekly/feed/atom/?lang=en&a=b';

		$url = Utility::invoke_hidden_method( $instance, 'next_url', array( get_post( $post_id ), $date ) );

		$_SERVER = $server;
		remove_filter( 'post_type_link', $link );

		$this->assertSame(
			"https://example.org/event/biweekly/?lang=en&gatherpress_occurrence={$date->recurrence_id}&a=b&feed=atom",
			$url
		);
	}

	/**
	 * A sitemap page takes the same number of queries however many repeating events it lists.
	 *
	 * @since TBD
	 *
	 * @covers ::sitemap_query_args
	 *
	 * @return void
	 */
	public function test_sitemap_queries(): void {
		$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		$counts   = array();

		foreach ( array( 1, 4 ) as $total ) {
			$ids = array();

			for ( $i = 0; $i < $total; $i++ ) {
				$ids[] = $this->series();
			}

			wp_cache_flush();
			get_option( 'home' );

			$before = $GLOBALS['wpdb']->num_queries;
			$urls   = $provider->get_url_list( 1, Event::POST_TYPE );

			$counts[] = $GLOBALS['wpdb']->num_queries - $before;

			$this->assertCount( $total, $urls );
			array_map( 'wp_delete_post', $ids, array_fill( 0, $total, true ) );
		}

		$this->assertSame( $counts[0], $counts[1] );

		$given = array( 'a' => 1 );

		$this->assertSame(
			$given,
			Occurrence_Pages::get_instance()->sitemap_query_args( $given, 'page' ),
			'Not an event.'
		);
	}

	/**
	 * A repeating event's plain URL, when it shows an occurrence, keeps its own links, and stays indexed.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::show_next
	 * @covers ::is_plain_page
	 * @covers ::link
	 * @covers ::robots
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::add_notice
	 *
	 * @return void
	 */
	public function test_plain_url_shows_an_occurrence(): void {
		$instance = Occurrence_Pages::get_instance();
		$post_id  = $this->series();
		$plain    = get_permalink( $post_id );
		$next     = ( new Event( $post_id ) )->occurrences()->primary();

		// An editor's preview stays on the plain URL.
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->go_to( add_query_arg( 'preview', 'true', $plain ) );
		$instance->resolve();

		// The main loop's post is the queried one.
		$post = get_queried_object();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the_post() sets it.
		$GLOBALS['post'] = $post;

		$this->assertNotSame( '20261130T190000', $next->recurrence_id, 'The series has started.' );
		$this->assertSame( $next->recurrence_id, Current_Occurrence::from_post( $post )['recurrence_id'] );

		// Its feeds, calendar links, pages and canonical are built from its own link.
		$this->assertSame( $plain, get_permalink( $post_id ), 'Its links stay its own.' );
		$this->assertSame( $plain, wp_get_canonical_url( $post ) );

		// A list of the event's occurrences on the page still links each to its page.
		$row  = clone $post;
		$date = ( new Event( $post_id ) )->occurrences()->find( '20261218T190000' );

		foreach ( Current_Occurrence::from_occurrence( $date ) as $field => $value ) {
			$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A secondary loop's row.
		$GLOBALS['post'] = $row;
		$this->assertStringContainsString( '20261218T190000', get_permalink( $row ), 'A row of a list.' );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Back to the page's.
		$GLOBALS['post'] = $post;

		// A series whose occurrences have all ended goes to its last, which stays indexed, unlike the one before it.
		$ended = $this->series( '2026-12-04' );
		$given = array( 'max-image-preview' => 'large' );
		$last  = Occurrence_Pages::url( get_permalink( $ended ), '20261204T190000' );

		$this->go_to( get_permalink( $ended ) );
		$instance->resolve();

		$this->assertSame( array( $last, 302 ), $this->redirected );

		$this->visit( $ended, '20261130T190000' );
		$this->assertSame( $given + array( 'noindex' => true ), $instance->robots( $given ) );

		$this->visit( $ended, '20261204T190000' );
		$this->assertSame( $given, $instance->robots( $given ) );

		// A removed occurrence after its last redirects there, and the notice doesn't call the earlier occurrence the
		// next.
		update_option( 'date_format', 'F j, Y' );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261207T190000' ) );
		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		setup_postdata( get_queried_object() );

		$this->assertStringContainsString(
			'December 7, 2026 is no longer on the schedule.</p>',
			Removed_Notice::get_instance()->add_notice( '' )
		);
		remove_all_filters( 'gatherpress_pre_get_http_input' );

		// An event without rules shows its own occurrence, as before.
		$one_off = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		$this->go_to( get_permalink( $one_off ) );
		$instance->resolve();

		$this->assertNull( Current_Occurrence::from_post( get_queried_object() ) );
	}

	/**
	 * The sitemap lists a repeating event once, at its next occurrence, and other posts at their own URL.
	 *
	 * @since TBD
	 *
	 * @covers ::sitemap_entry
	 *
	 * @return void
	 */
	public function test_sitemap_lists_the_next_occurrence(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->series();
		$next    = ( new Event( $post_id ) )->occurrences()->primary();
		$urls    = wp_list_pluck(
			wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, Event::POST_TYPE ),
			'loc'
		);

		$this->assertSame( array( Occurrence_Pages::url( get_permalink( $post_id ), $next->recurrence_id ) ), $urls );

		$instance  = Occurrence_Pages::get_instance();
		$entry     = array( 'loc' => 'https://example.org/e/' );
		$one_off   = $this->factory()->post->create_and_get( array( 'post_type' => Event::POST_TYPE ) );
		$page      = $this->factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		$protected = get_post( $post_id );

		$protected->post_password = 'secret';

		$this->assertSame( $entry, $instance->sitemap_entry( $entry, $one_off ), 'An event without rules.' );
		$this->assertSame( $entry, $instance->sitemap_entry( $entry, $page ), 'Not an event.' );
		$this->assertSame( $entry, $instance->sitemap_entry( $entry, $protected ), 'Its schedule is not revealed.' );
	}

	/**
	 * The day helpers: no occurrence on a day, and a day outside the series' occurrences.
	 *
	 * @since TBD
	 *
	 * @covers ::first_on
	 * @covers ::within_dates
	 * @covers ::next_after
	 * @covers ::first_of
	 *
	 * @return void
	 */
	public function test_day_helpers(): void {
		$instance = Occurrence_Pages::get_instance();
		$event    = new Event( $this->series( '2026-12-20' ) );
		$utc      = new DateTimeZone( 'UTC' );
		$tuesday  = new DateTimeImmutable( '2026-12-08', $utc );
		$friday   = new DateTimeImmutable( '2026-12-18', $utc );
		$before   = new DateTimeImmutable( '2026-11-01', $utc );
		$after    = new DateTimeImmutable( '2027-01-01', $utc );

		$this->assertNull( Utility::invoke_hidden_method( $instance, 'first_on', array( $event, $tuesday ) ) );
		$this->assertSame(
			'20261218T190000',
			Utility::invoke_hidden_method( $instance, 'first_on', array( $event, $friday ) )->recurrence_id
		);
		$this->assertTrue( Utility::invoke_hidden_method( $instance, 'within_dates', array( $event, $tuesday ) ) );
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'within_dates', array( $event, $before ) ) );
		$this->assertFalse( Utility::invoke_hidden_method( $instance, 'within_dates', array( $event, $after ) ) );
		$this->assertSame(
			'20261214T190000',
			Utility::invoke_hidden_method( $instance, 'next_after', array( $event, $tuesday ) )->recurrence_id
		);
		$this->assertNull( Utility::invoke_hidden_method( $instance, 'next_after', array( $event, $friday ) ) );
		$this->assertNull(
			Utility::invoke_hidden_method( $instance, 'first_of', array( $event->rules()->all()[0], null, 0 ) )
		);
	}

	/**
	 * Removed occurrences redirect by start, in the rule's timezone, across every rule and the gaps between them.
	 *
	 * @since TBD
	 *
	 * @covers ::first_on
	 * @covers ::next_after
	 * @covers ::first_of
	 * @covers ::within_dates
	 *
	 * @return void
	 */
	public function test_day_helpers_across_rules(): void {
		$instance = Occurrence_Pages::get_instance();
		$utc      = new DateTimeZone( 'UTC' );
		$day      = static fn( string $date ): DateTimeImmutable => new DateTimeImmutable( $date, $utc );
		$next     = static fn( Event $event, string $date ): ?string => Utility::invoke_hidden_method(
			$instance,
			'next_after',
			array( $event, $day( $date ) )
		)?->recurrence_id;

		// Mondays, then Fridays from December 4: the earlier of the two wins either way round.
		$both = $this->event_with(
			array(
				$this->rule( '2026-11-30', 'FREQ=WEEKLY;BYDAY=MO' ),
				$this->rule( '2026-12-04', 'FREQ=WEEKLY;BYDAY=FR' ),
			)
		);

		$this->assertSame( '20261211T190000', $next( $both, '2026-12-08' ), 'The second rule is sooner.' );
		$this->assertSame( '20261214T190000', $next( $both, '2026-12-12' ), 'The first rule is sooner.' );

		// A gap between rules is within the series, and redirects to the next rule.
		$gap = $this->event_with(
			array(
				$this->rule( '2026-11-30', 'FREQ=WEEKLY;BYDAY=MO', array( 'ends_on' => '2026-12-07' ) ),
				$this->rule( '2026-12-14', 'FREQ=WEEKLY;BYDAY=MO', array( 'ends_on' => '2026-12-28' ) ),
			)
		);

		$within = static fn( string $date ): bool => Utility::invoke_hidden_method(
			$instance,
			'within_dates',
			array( $gap, $day( $date ) )
		);

		$this->assertTrue( $within( '2026-12-08' ) );
		$this->assertFalse( $within( '2027-01-04' ) );
		$this->assertSame( '20261214T190000', $next( $gap, '2026-12-08' ) );

		// Five-day occurrences overlap the day searched; the next one to start is picked, not one still running.
		$long = $this->event_with(
			array( $this->rule( '2026-11-30', 'FREQ=WEEKLY;BYDAY=MO,FR', array( 'duration' => 5 * 1440 ) ) )
		);

		$this->assertSame( '20261204T190000', $next( $long, '2026-12-02' ) );

		// The local day in a timezone far ahead of UTC.
		$east = $this->event_with(
			array(
				$this->rule(
					'2026-11-30',
					'FREQ=WEEKLY;BYDAY=MO',
					array(
						'times'    => array( '01:00' ),
						'timezone' => 'Pacific/Kiritimati',
					)
				),
			)
		);

		$this->assertSame( '20261214T010000', $next( $east, '2026-12-08' ) );

		// Dhaka skipped 23:00 to 00:00 on June 19, 2009, so that Friday's 23:45 started June 20 at 00:45.
		$dhaka = $this->event_with(
			array(
				$this->rule(
					'2009-06-12',
					'FREQ=WEEKLY;BYDAY=FR',
					array(
						'times'    => array( '23:45' ),
						'timezone' => 'Asia/Dhaka',
					)
				),
			)
		);

		$this->assertSame( '20090620T004500', $next( $dhaka, '2009-06-18' ), 'Moved past midnight.' );

		// Many long occurrences overlapping a day don't crowd out the one that starts on it.
		$crowded = $this->event_with(
			array(
				$this->rule(
					'2026-01-01',
					'FREQ=DAILY',
					array(
						'times'    => array( '09:00', '13:00', '19:00' ),
						'duration' => 366 * 1440,
					)
				),
			)
		);
		$found   = Utility::invoke_hidden_method( $instance, 'first_on', array( $crowded, $day( '2026-12-14' ) ) );

		$this->assertSame( '20261214T090000', $found?->recurrence_id );
	}

	/**
	 * A repeating event with the given rule rows, published.
	 *
	 * @since TBD
	 *
	 * @param array<int, array<string, mixed>> $rows The rule rows.
	 *
	 * @return Event The event.
	 */
	protected function event_with( array $rows ): Event {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace( $rows );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return new Event( $post_id );
	}

	/**
	 * A rule row at 19:00 UTC for 90 minutes.
	 *
	 * @since TBD
	 *
	 * @param string               $starts_on The first occurrence.
	 * @param string               $rrule     The pattern.
	 * @param array<string, mixed> $changes   Fields to change.
	 *
	 * @return array<string, mixed> The row.
	 */
	protected function rule( string $starts_on, string $rrule, array $changes = array() ): array {
		return array_merge(
			array(
				'starts_on' => $starts_on,
				'ends_on'   => null,
				'rrule'     => $rrule,
				'times'     => array( '19:00' ),
				'timezone'  => 'UTC',
				'duration'  => 90,
			),
			$changes
		);
	}

	/**
	 * A bookmarked occurrence that a schedule change carried over goes to the same occurrence's new page.
	 *
	 * @since TBD
	 *
	 * @covers ::send_elsewhere
	 *
	 * @return void
	 */
	public function test_resolve_carried_occurrence(): void {
		// Every other Monday and Friday from January 5, 2099, so the change stays in the future.
		$post_id = (int) $this->event_with( array( $this->rule( '2099-01-05', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR' ) ) )
			->post->ID;

		// They move to Tuesdays and Saturdays from January 19.
		$changed = ( new Event( $post_id ) )->rules()->change_from(
			'2099-01-19',
			array( $this->rule( '2099-01-20', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=TU,SA' ) )
		);

		$this->assertTrue( $changed );

		// Friday the 23rd is the same occurrence as Saturday the 24th now, not a removed occurrence.
		$this->visit( $post_id, '20990123T190000' );

		$this->assertSame(
			array( Occurrence_Pages::url( get_permalink( $post_id ), '20990124T190000' ), 302 ),
			$this->redirected
		);

		// An alias whose occurrence went away since falls back as any removed occurrence does.
		( new Event( $post_id ) )->rules()->change_from(
			'2099-01-19',
			array( $this->rule( '2099-01-21', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=WE' ) )
		);
		$this->redirected = null;
		$this->visit( $post_id, '20990123T190000' );

		$this->assertNotSame(
			Occurrence_Pages::url( get_permalink( $post_id ), '20990124T190000' ),
			$this->redirected[0] ?? null
		);
	}

	/**
	 * Move one of a series' occurrences.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $key     The occurrence's recurrence ID.
	 * @param string $day     The day it moves to, at the same time.
	 * @param string $status  Optional. The override's status.
	 *
	 * @return void
	 */
	private function move(
		int $post_id,
		string $key,
		string $day,
		string $status = Occurrence_Overrides::STATUS
	): void {
		$override = Occurrence_Overrides::get_instance()->save( $post_id, $key, $status );

		$this->assertTrue(
			Move::set(
				get_post( $override ),
				array(
					'start' => "{$day} 19:00:00",
					'end'   => "{$day} 20:00:00",
				)
			)
		);
	}

	/**
	 * A moved occurrence's URL has its new date, and the days it left and came to lead there.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers \GatherPress\Core\Event\Occurrence\Move::shown
	 * @covers ::moved_to
	 * @covers \GatherPress\Core\Event\Occurrence\Occurrences::moved_from
	 * @covers ::next_after
	 * @covers \GatherPress\Core\Event\Occurrence\Removed_Notice::add_notice
	 *
	 * @return void
	 */
	public function test_moved_occurrence(): void {
		$series   = $this->series( '2026-12-18' );
		$instance = Occurrence_Pages::get_instance();
		$event    = new Event( $series );
		$plain    = (string) get_permalink( $series );
		$key      = '20261214T190000';
		$day      = static fn( string $date ): DateTimeImmutable => new DateTimeImmutable(
			$date,
			new DateTimeZone( 'UTC' )
		);

		$this->move( $series, $key, '2026-12-16' );
		$this->visit( $series, '20261216T190000' );

		$this->assertNull( $this->redirected );
		$this->assertSame(
			'2026-12-16 19:00:00',
			Current_Occurrence::get_instance()->get( $series )['datetime_start']
		);

		foreach ( array( $key, '20261214', '20261216', '20261214T180000' ) as $date ) {
			$this->assertSame( $key, $instance->leads_to( $event, $date )->recurrence_id, $date );
			$this->redirected = null;
			$this->visit( $series, $date );
			$this->assertSame(
				array( Occurrence_Pages::url( $plain, '20261216T190000' ), 302 ),
				$this->redirected,
				$date
			);
		}

		// A calendar link goes to the download at the new URL.
		$ical = '&' . Calendar_Setup::QUERY_VAR . '=ical';
		$this->go_to( Occurrence_Pages::url( $plain, $key ) . $ical );
		$instance->resolve();
		$this->assertSame(
			array( Occurrence_Pages::url( $plain, '20261216T190000' ) . $ical, 302 ),
			$this->redirected
		);

		// A form sent to the old URL would lose its fields.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->redirected          = null;
		$this->visit( $series, $key );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		$this->assertNull( $this->redirected );
		$this->assertSame( $key, Current_Occurrence::get_instance()->get( $series )['recurrence_id'] );

		$next = static fn( string $date ): ?string => Utility::invoke_hidden_method(
			$instance,
			'next_after',
			array( $event, $day( $date ) )
		)?->recurrence_id;

		$this->assertSame( $key, $next( '2026-12-05' ) );
		$this->assertSame( '20261218T190000', $next( '2026-12-16' ), 'Not where it was scheduled.' );
		$this->assertNull( $event->occurrences()->moved_from( $day( '2026-12-18' ) ) );

		$this->go_to( $plain );
		setup_postdata( get_post( $series ) );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261208' ) );
		$this->assertStringContainsString(
			'no longer on the schedule',
			Removed_Notice::get_instance()->add_notice( '' ),
			'One that was.'
		);

		Utility::set_and_get_hidden_property( Removed_Notice::get_instance(), 'noticed', false );
		$this->set_url_params( array( Occurrence_Pages::REMOVED_ARG => '20261214' ) );
		$this->assertSame(
			'<p>Body</p>',
			Removed_Notice::get_instance()->add_notice( '<p>Body</p>' ),
			'It was not removed.'
		);
	}

	/**
	 * An editor's preview shows a draft's date, which the page doesn't until it is published.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Move::shown
	 *
	 * @return void
	 */
	public function test_preview_of_a_move(): void {
		$series = $this->series();
		$key    = '20261214T190000';
		$start  = function ( string $url ) use ( $series ): string {
			$this->go_to( $url );
			Utility::set_and_get_hidden_property( Occurrence_Editor::get_instance(), 'shown', array() );
			Occurrence_Pages::get_instance()->resolve();

			return Current_Occurrence::get_instance()->get( $series )['datetime_start'];
		};
		$url    = add_query_arg( Occurrence_Pages::QUERY_VAR, $key, get_permalink( $series ) );

		$this->move( $series, $key, '2026-12-16', Occurrence_Overrides::DRAFT );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( '2026-12-14 19:00:00', $start( $url ) );
		$this->assertSame( '2026-12-16 19:00:00', $start( add_query_arg( 'preview', 'true', $url ) ) );

		wp_set_current_user( 0 );
		$this->assertSame( '2026-12-14 19:00:00', $start( add_query_arg( 'preview', 'true', $url ) ) );
	}
}
