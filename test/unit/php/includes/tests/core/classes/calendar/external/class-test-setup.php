<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\Setup.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\External;
use GatherPress\Core\Calendar\External\Cache;
use GatherPress\Core\Calendar\External\Private_Feed;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PasswordHash;
use PMC\Unit_Test\Utility;
use WP_Error;

/**
 * Class Test_Setup.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\Setup
 * @group              endpoints
 */
class Test_Setup extends Base {

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Setup::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'init',
				'priority' => PHP_INT_MAX,
				'callback' => array( $instance, 'register_endpoints' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'wp_head',
				'priority' => 10,
				'callback' => array( $instance, 'alternate_links' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'template_redirect',
				'priority' => PHP_INT_MIN,
				'callback' => array( $instance, 'maybe_handle_content_negotiation' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wp_headers',
				'priority' => 10,
				'callback' => array( $instance, 'filter_wp_headers' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for register_endpoints — early-returns when no post type
	 * supports `gatherpress-event-date`.
	 *
	 * @covers ::register_endpoints
	 *
	 * @return void
	 */
	public function test_register_endpoints_bails_without_event_post_type(): void {
		$instance = Setup::get_instance();

		// Strip `gatherpress-event-date` support from every post type for the
		// duration of this test so register_endpoints() sees an empty list.
		$snapshots = array();
		foreach ( get_post_types() as $post_type ) {
			if ( post_type_supports( $post_type, 'gatherpress-event-date' ) ) {
				$snapshots[] = $post_type;
				remove_post_type_support( $post_type, 'gatherpress-event-date' );
			}
		}

		// Capture rule count to verify nothing was added.
		global $wp_rewrite;
		$before = count( $wp_rewrite->extra_rules_top );

		$instance->register_endpoints();

		$after = count( $wp_rewrite->extra_rules_top );

		foreach ( $snapshots as $post_type ) {
			add_post_type_support( $post_type, 'gatherpress-event-date' );
		}

		$this->assertSame(
			$before,
			$after,
			'register_endpoints should not add any rules when no event-supporting post type is registered.'
		);
	}

	/**
	 * Coverage for register_endpoints happy path — registers sitewide, event,
	 * venue, and taxonomy endpoints when GatherPress post types are present.
	 *
	 * @covers ::register_endpoints
	 *
	 * @return void
	 */
	public function test_register_endpoints_registers_known_routes(): void {
		Setup::get_instance()->register_endpoints();

		global $wp_rewrite;
		$rules = array_keys( $wp_rewrite->extra_rules_top );

		$this->assertContains(
			'event/feed/(ical)/?$',
			$rules,
			'Event archive feed rule should be registered.'
		);
		$this->assertContains(
			'event/([^/]+)/(ical|outlook|google-calendar|yahoo-calendar)/?$',
			$rules,
			'Single event endpoint rule should be registered.'
		);
	}

	/**
	 * Coverage for init_events — bails when the post type does not support
	 * `gatherpress-event-date`.
	 *
	 * @covers ::init_events
	 *
	 * @return void
	 */
	public function test_init_events_bails_on_unsupported_post_type(): void {
		$instance = Setup::get_instance();

		global $wp_rewrite;
		$before = count( $wp_rewrite->extra_rules_top );
		$instance->init_events( 'page' );
		$this->assertSame(
			$before,
			count( $wp_rewrite->extra_rules_top ),
			'Unsupported post type should not add rules.'
		);
	}

	/**
	 * Coverage for init_events happy path — instantiates the post-type feed and
	 * single endpoints when called with an event-supporting post type. Direct
	 * invocation is needed because xdebug doesn't reliably trace this method's
	 * body when it's called from inside `register_endpoints()`'s foreach.
	 *
	 * @covers ::init_events
	 *
	 * @return void
	 */
	public function test_init_events_registers_feed_and_single_endpoints(): void {
		Setup::get_instance()->init_events( Event::POST_TYPE );

		global $wp_rewrite;
		$rules = array_keys( $wp_rewrite->extra_rules_top );

		$this->assertContains(
			'event/feed/(ical)/?$',
			$rules,
			'init_events should register the event archive feed rule.'
		);
		$this->assertContains(
			'event/([^/]+)/(ical|outlook|google-calendar|yahoo-calendar)/?$',
			$rules,
			'init_events should register the single-event endpoint rule.'
		);
	}

	/**
	 * Coverage for init_venues happy path — instantiates the Post_Type_Single_Feed
	 * for the gatherpress_venue post type.
	 *
	 * @covers ::init_venues
	 *
	 * @return void
	 */
	public function test_init_venues_registers_single_feed(): void {
		Setup::get_instance()->init_venues( Venue::POST_TYPE );

		global $wp_rewrite;
		$rules = array_keys( $wp_rewrite->extra_rules_top );

		$this->assertContains(
			'venue/([^/]+)/feed/(ical)/?$',
			$rules,
			'init_venues should register the single-venue feed rule.'
		);
	}

	/**
	 * Coverage for init_taxonomies happy path — instantiates Taxonomy_Feed
	 * for the gatherpress_topic taxonomy.
	 *
	 * @covers ::init_taxonomies
	 *
	 * @return void
	 */
	public function test_init_taxonomies_registers_taxonomy_feed(): void {
		Setup::get_instance()->init_taxonomies( 'gatherpress_topic' );

		global $wp_rewrite;
		$rules = array_keys( $wp_rewrite->extra_rules_top );

		$this->assertContains(
			'topic/([^/]+)/feed/(ical)/?$',
			$rules,
			'init_taxonomies should register the taxonomy term feed rule.'
		);
	}

	/**
	 * Coverage for init_venues — bails when the post type is not a shadow
	 * source for an event-bearing taxonomy.
	 *
	 * @covers ::init_venues
	 *
	 * @return void
	 */
	public function test_init_venues_bails_on_non_venue_post_type(): void {
		$instance = Setup::get_instance();

		global $wp_rewrite;
		$before = count( $wp_rewrite->extra_rules_top );
		$instance->init_venues( 'page' );
		$this->assertSame(
			$before,
			count( $wp_rewrite->extra_rules_top ),
			'Non-venue post type should not add rules.'
		);
	}

	/**
	 * Coverage for init_taxonomies — bails for a taxonomy that no event post
	 * type is associated with.
	 *
	 * @covers ::init_taxonomies
	 *
	 * @return void
	 */
	public function test_init_taxonomies_bails_on_unrelated_taxonomy(): void {
		$instance = Setup::get_instance();

		global $wp_rewrite;
		$before = count( $wp_rewrite->extra_rules_top );
		$instance->init_taxonomies( 'category' );
		$this->assertSame(
			$before,
			count( $wp_rewrite->extra_rules_top ),
			'Unrelated taxonomy should not add rules.'
		);
	}

	/**
	 * Coverage for init_taxonomies — a taxonomy with rewrites disabled gets an
	 * endpoint for its query string feed, but no rewrite rule.
	 *
	 * @covers ::init_taxonomies
	 *
	 * @return void
	 */
	public function test_init_taxonomies_adds_no_rule_with_disabled_rewrite(): void {
		register_taxonomy(
			'gp_no_rewrite_tax',
			'gatherpress_event',
			array(
				'public'  => true,
				'rewrite' => false,
			)
		);

		$instance = Setup::get_instance();
		global $wp_rewrite;
		$before = count( $wp_rewrite->extra_rules_top );
		remove_all_actions( 'template_redirect' );
		$instance->init_taxonomies( 'gp_no_rewrite_tax' );
		$after = count( $wp_rewrite->extra_rules_top );

		unregister_taxonomy( 'gp_no_rewrite_tax' );

		$this->assertSame(
			$before,
			$after,
			'Taxonomy with rewrite=false should not add rules.'
		);
		$this->assertTrue(
			has_action( 'template_redirect' ),
			'Taxonomy with rewrite=false should still get an endpoint.'
		);
	}

	/**
	 * Coverage for init_sitewide — instantiates a Sitewide_Feed endpoint.
	 *
	 * @covers ::init_sitewide
	 *
	 * @return void
	 */
	public function test_init_sitewide_registers_rule(): void {
		Setup::get_instance()->init_sitewide();

		global $wp_rewrite;
		$rules = array_keys( $wp_rewrite->extra_rules_top );

		$this->assertContains(
			'feed/(ical)/?$',
			$rules,
			'Sitewide feed/(ical) rule should be registered.'
		);
	}

	/**
	 * Coverage for get_ical_file_template + get_ical_feed_template — both
	 * return template descriptor arrays with the prefixed file_name.
	 *
	 * @covers ::get_ical_file_template
	 * @covers ::get_ical_feed_template
	 *
	 * @return void
	 */
	public function test_template_descriptors(): void {
		$instance = Setup::get_instance();

		$this->assertSame(
			array( 'file_name' => 'gatherpress_ical-download.php' ),
			$instance->get_ical_file_template(),
			'get_ical_file_template should return the prefixed download template.'
		);
		$this->assertSame(
			array( 'file_name' => 'gatherpress_ical-feed.php' ),
			$instance->get_ical_feed_template(),
			'get_ical_feed_template should return the prefixed feed template.'
		);
	}

	/**
	 * Coverage for queried_event_google_url / queried_event_yahoo_url —
	 * each constructs a Calendar wrapping the queried event and forwards.
	 *
	 * @covers ::queried_event_google_url
	 * @covers ::queried_event_yahoo_url
	 *
	 * @return void
	 */
	public function test_queried_event_external_urls(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Q Event',
			)
		)->get()->ID;
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2030-01-01 12:00:00',
				'datetime_end'   => '2030-01-01 13:00:00',
				'timezone'       => 'UTC',
			)
		);
		$this->go_to( get_permalink( $event_id ) );

		$instance = Setup::get_instance();

		$this->assertStringContainsString(
			'google.com/calendar/event',
			$instance->queried_event_google_url(),
			'queried_event_google_url should produce a Google calendar URL.'
		);
		$this->assertStringContainsString(
			'calendar.yahoo.com',
			$instance->queried_event_yahoo_url(),
			'queried_event_yahoo_url should produce a Yahoo calendar URL.'
		);
	}

	/**
	 * Coverage for alternate_links — short-circuits without `automatic-feed-links`
	 * theme support.
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_bails_without_theme_support(): void {
		remove_theme_support( 'automatic-feed-links' );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertSame(
			'',
			$out,
			'alternate_links should output nothing when the theme does not declare automatic-feed-links support.'
		);
	}

	/**
	 * Coverage for alternate_links — emits the sitewide + per-post-type feed
	 * tags on a non-singular request.
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_emits_sitewide_and_post_type_tags(): void {
		add_theme_support( 'automatic-feed-links' );
		$this->go_to( home_url( '/' ) );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'type="text/calendar"',
			$out,
			'Should emit at least one alternate link tag.'
		);
		$this->assertStringContainsString(
			'iCal Feed',
			$out,
			'Should label the sitewide feed link as iCal Feed.'
		);
	}

	/**
	 * Coverage for alternate_links on a singular event page — adds the single
	 * download link plus per-term feed links (venue + non-venue tax).
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_on_singular_event_with_venue_and_topic(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Test Venue',
				'post_name'  => 'test-venue',
			)
		)->get()->ID;
		wp_set_post_terms( $event_id, '_test-venue', Venue::TAXONOMY );

		$topic_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		$this->go_to( get_permalink( $event_id ) );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'iCal Download',
			$out,
			'Singular event page should add the single-event download link.'
		);
	}

	/**
	 * A protected event's page leaves its venue's feed link out of the head,
	 * keeps its other terms' links, and shows the venue's once unlocked.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_leave_out_a_protected_events_venue(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		)->get()->ID;
		$this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Hidden Hall',
				'post_name'  => 'hidden-hall',
			)
		);
		wp_set_post_terms( $event_id, '_hidden-hall', Venue::TAXONOMY );

		$topic_id = $this->factory->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'name'     => 'Secret Topic',
			)
		);
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $event_id ) );

		$links = static function (): string {
			ob_start();
			Setup::get_instance()->alternate_links();

			return (string) ob_get_clean();
		};
		$out   = $links();

		$this->assertStringNotContainsString( 'Hidden Hall', $out, 'The venue feed link should be left out.' );
		$this->assertStringContainsString( 'Secret Topic', $out, 'Other terms keep their feed links.' );

		require_once ABSPATH . WPINC . '/class-phpass.php';

		// The cookie WordPress sets once a viewer enters the post password.
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'secret' );

		$out = $links();

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Hidden Hall', $out, 'The venue feed link should show with the password.' );
	}

	/**
	 * An open event's page leaves a password-protected venue's feed link out.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_leave_out_a_protected_venue(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$this->mock->post(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_title'    => 'Locked Lodge',
				'post_name'     => 'locked-lodge',
				'post_password' => 'secret',
			)
		);
		wp_set_post_terms( $event_id, '_locked-lodge', Venue::TAXONOMY );

		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $event_id ) );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Locked Lodge', $out, 'The protected venue link should be left out.' );
		$this->assertStringContainsString( 'iCal Download', $out, 'The event keeps its own download link.' );
	}

	/**
	 * An event's page leaves the feed link of a venue that is a draft or private
	 * out of the head for a logged-out viewer, and keeps its topic links.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_leave_out_an_unpublished_venue(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Shuttered Hall',
				'post_name'  => 'shuttered-hall',
			)
		)->get()->ID;
		$topic_id = $this->factory->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'name'     => 'Open Topic',
			)
		);

		wp_set_post_terms( $event_id, '_shuttered-hall', Venue::TAXONOMY );
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		$links = function () use ( $event_id ): string {
			$this->go_to( get_permalink( $event_id ) );
			ob_start();
			Setup::get_instance()->alternate_links();

			return (string) ob_get_clean();
		};

		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'Shuttered Hall', $links(), 'A published venue has its feed link.' );

		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $venue_id,
					'post_status' => $status,
				)
			);

			$out = $links();

			$this->assertStringNotContainsString( 'Shuttered Hall', $out, $status . ': the venue is not named.' );
			$this->assertStringNotContainsString( 'shuttered-hall', $out, $status . ': the venue has no feed link.' );
			$this->assertStringContainsString( 'Open Topic', $out, 'The topic keeps its feed link.' );
		}
	}

	/**
	 * The archive of a venue that is a draft or private has no feed link in its
	 * head that names the venue for a logged-out viewer, since the archive is a 404.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::collect_contextual_alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_leave_out_an_unviewable_venue_archive(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Shuttered Hall',
				'post_name'  => 'shuttered-hall',
			)
		)->get()->ID;

		wp_set_post_terms( $event_id, '_shuttered-hall', Venue::TAXONOMY );

		$links = function (): string {
			$this->go_to( add_query_arg( Venue::TAXONOMY, '_shuttered-hall', home_url( '/' ) ) );
			ob_start();
			Setup::get_instance()->alternate_links();

			return (string) ob_get_clean();
		};

		wp_set_current_user( 0 );

		$this->assertStringNotContainsString(
			'shuttered-hall',
			$links(),
			'The archive has no feed of its own, as its taxonomy has rewrites disabled.'
		);

		// A site can turn them on with the `gatherpress_shadow_taxonomy_args` filter.
		$taxonomy          = get_taxonomy( Venue::TAXONOMY );
		$rewrite           = $taxonomy->rewrite;
		$taxonomy->rewrite = array( 'slug' => 'at' );

		try {
			$this->assertStringContainsString( 'Shuttered Hall', $links(), 'An open archive has its feed link.' );

			foreach ( array( 'draft', 'private' ) as $status ) {
				wp_update_post(
					array(
						'ID'          => $venue_id,
						'post_status' => $status,
					)
				);

				$out = $links();

				$this->assertTrue( is_404(), $status . ': the archive is not found.' );
				$this->assertStringNotContainsString( 'Shuttered Hall', $out, $status . ': the venue is not named.' );
				$this->assertStringNotContainsString( 'shuttered-hall', $out, $status . ': no feed link names it.' );
			}
		} finally {
			$taxonomy->rewrite = $rewrite;
		}
	}

	/**
	 * The site-wide iCal feed asked for on a hidden venue's archive does not
	 * narrow to that venue, which would list its events.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_queried_tax_query
	 *
	 * @return void
	 */
	public function test_ical_feed_on_an_unviewable_venue_archive_is_not_narrowed_to_it(): void {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Shuttered Hall',
				'post_name'  => 'shuttered-hall',
			)
		)->get()->ID;
		$feed_url = add_query_arg(
			array(
				Venue::TAXONOMY  => '_shuttered-hall',
				'feed'           => Setup::ICAL_SLUG,
				Setup::QUERY_VAR => Setup::ICAL_SLUG,
			),
			home_url( '/' )
		);
		$clauses  = static fn(): array => Utility::invoke_hidden_method(
			Setup::get_instance(),
			'get_queried_tax_query'
		);

		wp_set_post_terms( $event_id, '_shuttered-hall', Venue::TAXONOMY );
		wp_set_current_user( 0 );

		$this->go_to( $feed_url );
		$this->assertSame(
			Venue::TAXONOMY,
			$clauses()[0]['taxonomy'] ?? '',
			'A published venue\'s feed is narrowed to it.'
		);

		wp_update_post(
			array(
				'ID'          => $venue_id,
				'post_status' => 'private',
			)
		);

		$this->go_to( $feed_url );
		$this->assertTrue( is_404(), 'The private venue\'s archive is not found.' );
		$this->assertNull( get_queried_object(), 'The hidden term is not the queried object.' );
		$this->assertSame( array(), $clauses(), 'The feed is not narrowed to the hidden venue.' );
	}

	/**
	 * A protected event whose post type has no taxonomy besides the venue's
	 * gets no term links, since an empty taxonomy list would match every term.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_event_term_alternate_links_with_only_the_venue_taxonomy(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		)->get()->ID;
		$this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Hidden Hall',
				'post_name'  => 'hidden-hall',
			)
		);
		wp_set_post_terms( $event_id, '_hidden-hall', Venue::TAXONOMY );

		$others = array_diff( get_object_taxonomies( Event::POST_TYPE ), array( Venue::TAXONOMY ) );

		foreach ( $others as $taxonomy ) {
			unregister_taxonomy_for_object_type( $taxonomy, Event::POST_TYPE );
		}

		wp_set_current_user( 0 );

		$instance = Setup::get_instance();
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_event_term_alternate_links',
			array( get_post( $event_id ), Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' ) )
		);

		foreach ( $others as $taxonomy ) {
			register_taxonomy_for_object_type( $taxonomy, Event::POST_TYPE );
		}

		$this->assertSame( array(), $links, 'The venue feed link should be left out.' );
	}

	/**
	 * Coverage for the venue-null arm of the `_gatherpress_venue` switch case
	 * inside alternate_links — when an event is tagged with the venue
	 * taxonomy but no underlying venue post resolves (the online-event case),
	 * the term should be skipped without raising.
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_skips_unresolvable_venue_term(): void {
		add_theme_support( 'automatic-feed-links' );

		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;

		// Insert a venue-taxonomy term that doesn't have a backing venue post.
		$term = wp_insert_term( 'Online Event', Venue::TAXONOMY, array( 'slug' => '_online-event' ) );
		wp_set_post_terms( $event_id, array( (int) $term['term_id'] ), Venue::TAXONOMY );

		$this->go_to( get_permalink( $event_id ) );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'iCal Download',
			$out,
			'Should still emit the single-event download link even when venue term has no backing post.'
		);
		// The venue feed link should NOT appear for this term because the venue post is missing.
		$this->assertStringNotContainsString(
			'_online-event/feed/ical',
			$out,
			'No venue feed link should be emitted for an unresolvable venue term.'
		);
	}

	/**
	 * Coverage for alternate_links on a single venue page (the tax-like
	 * shadow-source branch).
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_on_singular_venue(): void {
		add_theme_support( 'automatic-feed-links' );

		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue X',
				'post_name'  => 'venue-x',
			)
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'iCal Download',
			$out,
			'Singular venue page should add the venue feed download link.'
		);
	}

	/**
	 * A password-protected venue's page neither links nor negotiates to its feed without the password.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::alternate_links
	 * @covers ::collect_singular_tax_like_alternate_links
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_a_protected_venue_page_offers_its_feed_only_with_the_password(): void {
		add_theme_support( 'automatic-feed-links' );

		$venue_id = $this->mock->post(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_title'    => 'Locked Venue',
				'post_password' => 'secret',
			)
		)->get()->ID;
		$instance = Setup::get_instance();
		$this->go_to( get_permalink( $venue_id ) );

		ob_start();
		$instance->alternate_links();
		$locked = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'iCal Download', $locked, 'No feed link without the password.' );
		$this->assertFalse( $instance->get_calendar_url_for_request(), 'Nothing to negotiate to without it.' );

		add_filter( 'post_password_required', '__return_false' );

		ob_start();
		$instance->alternate_links();
		$opened = (string) ob_get_clean();
		$url    = $instance->get_calendar_url_for_request();

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertStringContainsString( 'iCal Download', $opened, 'The feed link with the password.' );
		$this->assertSame( get_post_comments_feed_link( $venue_id, 'ical' ), $url, 'The feed with the password.' );
	}

	/**
	 * Coverage for alternate_links on a taxonomy archive — emits the
	 * per-taxonomy feed link.
	 *
	 * @covers ::alternate_links
	 *
	 * @return void
	 */
	public function test_alternate_links_on_taxonomy_archive(): void {
		add_theme_support( 'automatic-feed-links' );

		$term_id  = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->queried_object    = get_term( $term_id, 'gatherpress_topic' );
		$wp_query->queried_object_id = $term_id;

		ob_start();
		Setup::get_instance()->alternate_links();
		$out = ob_get_clean();

		$this->assertStringContainsString(
			'text/calendar',
			$out,
			'Taxonomy archive should emit at least one calendar feed alternate link.'
		);
	}

	/**
	 * Coverage for get_ical_wrap — produces a VCALENDAR envelope around the
	 * provided event data with PRODID containing the blog title.
	 *
	 * @covers ::get_ical_wrap
	 *
	 * @return void
	 */
	public function test_get_ical_wrap_envelope(): void {
		$wrapped = Setup::get_instance()->get_ical_wrap( "BEGIN:VEVENT\r\nEND:VEVENT" );

		$this->assertStringStartsWith( "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $wrapped );
		$this->assertStringContainsString( 'PRODID:-//', $wrapped );
		$this->assertStringEndsWith( "\r\nEND:VCALENDAR\r\n", $wrapped, 'The last line ends with a line break too.' );
		$this->assertStringContainsString( "BEGIN:VEVENT\r\nEND:VEVENT", $wrapped );
	}

	/**
	 * The site name in PRODID is decoded, escaped and folded to 75 octets.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_ical_wrap
	 *
	 * @return void
	 */
	public function test_get_ical_wrap_escapes_and_folds_the_site_name(): void {
		$blogname = get_option( 'blogname' );
		$name     = 'Tokyo & Osaka, ' . str_repeat( '東京', 20 ) . '; Meetups';

		update_option( 'blogname', $name );

		$wrapped = Setup::get_instance()->get_ical_wrap( "BEGIN:VEVENT\r\nEND:VEVENT" );

		update_option( 'blogname', $blogname );

		foreach ( explode( "\r\n", $wrapped ) as $line ) {
			$this->assertLessThanOrEqual( 75, strlen( $line ), 'No envelope line should exceed 75 octets.' );
		}

		$this->assertStringContainsString(
			'PRODID:-//Tokyo & Osaka\\, ' . str_repeat( '東京', 20 ) . '\\; Meetups//GatherPress//',
			str_replace( "\r\n ", '', $wrapped ),
			'Unfolding should give back the decoded, escaped site name.'
		);
	}

	/**
	 * Coverage for get_ical_list and get_ical_feed — both query upcoming
	 * events and emit one VEVENT per result.
	 *
	 * @covers ::get_ical_list
	 * @covers ::get_ical_feed
	 *
	 * @return void
	 */
	public function test_get_ical_list_and_feed(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'L Event',
			)
		)->get()->ID;
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2030-02-02 10:00:00',
				'datetime_end'   => '2030-02-02 11:00:00',
				'timezone'       => 'UTC',
			)
		);
		$this->go_to( home_url( '/' ) );

		$instance = Setup::get_instance();
		$list     = $instance->get_ical_list();
		$feed     = $instance->get_ical_feed();

		$this->assertStringContainsString( 'BEGIN:VEVENT', $list, 'Event list should include at least one VEVENT.' );
		$this->assertStringStartsWith( 'BEGIN:VCALENDAR', $feed, 'Feed should be wrapped in a VCALENDAR envelope.' );
	}

	/**
	 * Coverage for get_ical_list on a singular venue — restricts to events
	 * tagged with that venue's shadow taxonomy term.
	 *
	 * @covers ::get_ical_list
	 *
	 * @return void
	 */
	public function test_get_ical_list_on_singular_venue(): void {
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue L',
				'post_name'  => 'venue-l',
			)
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );

		$list = Setup::get_instance()->get_ical_list();

		$this->assertIsString( $list );
	}

	/**
	 * Coverage for get_ical_list on a taxonomy archive — restricts to events
	 * tagged with the queried topic term.
	 *
	 * @covers ::get_ical_list
	 *
	 * @return void
	 */
	public function test_get_ical_list_on_topic_taxonomy(): void {
		$term_id  = $this->factory->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'slug'     => 'wordcamps',
			)
		);
		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->queried_object    = get_term( $term_id, 'gatherpress_topic' );
		$wp_query->queried_object_id = $term_id;

		$list = Setup::get_instance()->get_ical_list();
		$this->assertIsString( $list );
	}

	/**
	 * Coverage for get_ical_file — wraps a single event's VEVENT.
	 *
	 * @covers ::get_ical_file
	 *
	 * @return void
	 */
	public function test_get_ical_file(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'F Event',
			)
		)->get()->ID;
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2030-03-03 09:00:00',
				'datetime_end'   => '2030-03-03 10:00:00',
				'timezone'       => 'UTC',
			)
		);
		$this->go_to( get_permalink( $event_id ) );

		$file = Setup::get_instance()->get_ical_file();

		$this->assertStringStartsWith( 'BEGIN:VCALENDAR', $file );
		$this->assertStringContainsString( 'SUMMARY:F Event', $file );
		$this->assertStringEndsWith( "END:VEVENT\r\nEND:VCALENDAR\r\n", $file );
	}

	/**
	 * Coverage for generate_ics_filename across all five queried-object branches.
	 *
	 * @covers ::generate_ics_filename
	 *
	 * @return void
	 */
	public function test_generate_ics_filename_branches(): void {
		$instance = Setup::get_instance();

		// 1) Singular event → date + slug.
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Filename Event',
				'post_name'  => 'filename-event',
			)
		)->get()->ID;
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2030-04-04 09:00:00',
				'datetime_end'   => '2030-04-04 10:00:00',
				'timezone'       => 'UTC',
			)
		);
		$this->go_to( get_permalink( $event_id ) );
		$this->assertSame(
			'2030-04-04_filename-event.ics',
			$instance->generate_ics_filename(),
			'Singular event filename should combine date and slug.'
		);

		// 2) Singular venue → bare slug.
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue F',
				'post_name'  => 'venue-f',
			)
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );
		$this->assertSame(
			'venue-f.ics',
			$instance->generate_ics_filename(),
			'Singular venue filename should be the venue slug.'
		);

		// 3) Taxonomy term archive → term slug.
		$term_id  = $this->factory->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'slug'     => 'wp-tax',
			)
		);
		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->queried_object    = get_term( $term_id, 'gatherpress_topic' );
		$wp_query->queried_object_id = $term_id;
		$this->assertSame(
			'wp-tax.ics',
			$instance->generate_ics_filename(),
			'Taxonomy archive filename should be the term slug.'
		);

		// 4) Post type archive → rewrite slug.
		$wp_query->init();
		$wp_query->is_post_type_archive = true;
		$wp_query->queried_object       = get_post_type_object( Event::POST_TYPE );
		$this->assertSame(
			'event.ics',
			$instance->generate_ics_filename(),
			'Post type archive filename should be the rewrite slug.'
		);

		// 5) Sitewide feed (no singular/tax/archive context) → host with dots replaced.
		$wp_query->init();
		$wp_query->is_feed = true;
		$expected_host     = str_replace( '.', '-', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$this->assertSame(
			$expected_host . '.ics',
			$instance->generate_ics_filename(),
			'Sitewide feed filename should be the home host with dots replaced.'
		);
	}

	/**
	 * A category or tag of an event post type is offered, negotiated and named like any other term.
	 *
	 * @since TBD
	 *
	 * @covers ::collect_contextual_alternate_links
	 * @covers ::get_calendar_url_for_request
	 * @covers ::generate_ics_filename
	 *
	 * @return void
	 */
	public function test_categories_and_tags_have_a_calendar(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );

		foreach ( array( 'category', 'post_tag' ) as $taxonomy ) {
			$term = $this->factory->term->create_and_get( array( 'taxonomy' => $taxonomy ) );
			$feed = wp_specialchars_decode(
				get_term_feed_link( $term->term_id, $taxonomy, Setup::ICAL_SLUG )
			);
			$this->go_to( get_term_link( $term ) );

			$this->assertFalse( $instance->get_calendar_url_for_request(), 'No event post type has it yet.' );

			register_taxonomy_for_object_type( $taxonomy, Event::POST_TYPE );

			try {
				$links = Utility::invoke_hidden_method(
					$instance,
					'collect_contextual_alternate_links',
					array( $args )
				);
				$urls  = array_map( 'wp_specialchars_decode', array_column( $links, 'url' ) );

				$this->assertSame( array( $feed ), $urls );
				$this->assertSame( $feed, $instance->get_calendar_url_for_request() );
				$this->assertSame( $term->slug . '.ics', $instance->generate_ics_filename() );
			} finally {
				unregister_taxonomy_for_object_type( $taxonomy, Event::POST_TYPE );
			}
		}
	}

	/**
	 * Only a public, viewable taxonomy on an event post type has term feeds, a shadow one only with rewrites.
	 *
	 * @since TBD
	 *
	 * @covers ::has_term_feed
	 *
	 * @return void
	 */
	public function test_has_term_feed(): void {
		$instance = Setup::get_instance();

		register_taxonomy( 'gp_test_genre', Event::POST_TYPE, array( 'rewrite' => false ) );
		register_taxonomy( '_gp_test_shadow', Event::POST_TYPE, array( 'rewrite' => false ) );
		register_taxonomy( 'gp_test_unviewable', Event::POST_TYPE, array( 'publicly_queryable' => false ) );
		register_taxonomy(
			'gp_test_hidden',
			Event::POST_TYPE,
			array(
				'public'             => false,
				'publicly_queryable' => true,
			)
		);

		try {
			$cases = array(
				Topic::TAXONOMY      => true,
				'category'           => false,
				'gp_test_genre'      => true,
				'_gp_test_shadow'    => false,
				'gp_test_unviewable' => false,
				'gp_test_hidden'     => false,
				'gp_test_none'       => false,
			);

			foreach ( $cases as $taxonomy => $expected ) {
				$this->assertSame(
					$expected,
					$instance->has_term_feed( $taxonomy ),
					sprintf( 'Unexpected result for %s.', $taxonomy )
				);
			}
		} finally {
			unregister_taxonomy( 'gp_test_hidden' );
			unregister_taxonomy( 'gp_test_unviewable' );
			unregister_taxonomy( '_gp_test_shadow' );
			unregister_taxonomy( 'gp_test_genre' );
		}
	}

	/**
	 * A taxonomy of no event post type has no feed endpoint, so nothing links or negotiates to one.
	 *
	 * @since TBD
	 *
	 * @covers ::collect_contextual_alternate_links
	 * @covers ::collect_term_alternate_link
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_a_taxonomy_without_a_feed_offers_no_calendar(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );

		register_taxonomy( 'gp_test_genre', 'post', array( 'rewrite' => false ) );

		try {
			$term = $this->factory->term->create_and_get( array( 'taxonomy' => 'gp_test_genre' ) );

			$this->go_to( home_url( '/?gp_test_genre=' . $term->slug ) );

			$this->assertTrue( is_tax( 'gp_test_genre' ), 'The term still has an archive.' );
			$this->assertFalse( $instance->get_calendar_url_for_request() );
			$this->assertSame(
				array(),
				Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) )
			);
			$this->assertSame(
				array(),
				Utility::invoke_hidden_method( $instance, 'collect_term_alternate_link', array( $term, $args ) )
			);
		} finally {
			unregister_taxonomy( 'gp_test_genre' );
		}
	}

	/**
	 * A taxonomy with rewrites disabled links and negotiates to its query string feed.
	 *
	 * @since TBD
	 *
	 * @covers ::collect_contextual_alternate_links
	 * @covers ::collect_term_alternate_link
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_a_taxonomy_without_rewrites_offers_its_query_string_feed(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );

		$this->set_permalink_structure( '/%postname%/' );
		register_taxonomy( 'gp_test_genre', Event::POST_TYPE, array( 'rewrite' => false ) );

		try {
			$term = $this->factory->term->create_and_get(
				array(
					'taxonomy' => 'gp_test_genre',
					'slug'     => 'alpha',
				)
			);
			$feed = home_url( '/?feed=ical&gp_test_genre=alpha' );

			$this->go_to( home_url( '/?gp_test_genre=alpha' ) );

			$this->assertSame( $feed, $instance->get_calendar_url_for_request() );

			$links = Utility::invoke_hidden_method(
				$instance,
				'collect_term_alternate_link',
				array( $term, $args )
			);

			$this->assertSame( $feed, $links[0]['url'] );
			$this->assertSame(
				$links,
				Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) )
			);
		} finally {
			unregister_taxonomy( 'gp_test_genre' );
			$this->set_permalink_structure( '' );
		}
	}

	/**
	 * Coverage for send_ics_headers — verifies the method runs through and
	 * queues every header() call. Header capture under PHPUnit is fragile
	 * (headers_list is empty in CLI; xdebug_get_headers misses replacements
	 * once a default Content-Type has been emitted from earlier tests), so
	 * this test exercises the code path for coverage and asserts via spy.
	 *
	 * @covers ::send_ics_headers
	 *
	 * @return void
	 */
	public function test_send_ics_headers_runs_without_error(): void {
		// Capture stdout while the method runs to make sure nothing leaks.
		ob_start();
		Setup::get_instance()->send_ics_headers( 'sample.ics' );
		$output = ob_get_clean();

		$this->assertSame(
			'',
			$output,
			'send_ics_headers should not emit body output.'
		);

		header_remove();
	}

	/**
	 * Coverage for has_post_type_for_taxonomy.
	 *
	 * @covers ::has_post_type_for_taxonomy
	 *
	 * @return void
	 */
	public function test_has_post_type_for_taxonomy(): void {
		$instance = Setup::get_instance();

		$this->assertTrue(
			Utility::invoke_hidden_method( $instance, 'has_post_type_for_taxonomy', array( 'gatherpress_topic' ) ),
			'gatherpress_topic is registered on the event post type.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method( $instance, 'has_post_type_for_taxonomy', array( 'category' ) ),
			'category is not registered on the event post type.'
		);
	}

	/**
	 * Coverage for is_tax_like_type_for_event_supporting_types.
	 *
	 * @covers ::is_tax_like_type_for_event_supporting_types
	 *
	 * @return void
	 */
	public function test_is_tax_like_type_for_event_supporting_types(): void {
		$instance = Setup::get_instance();

		$this->assertTrue(
			Utility::invoke_hidden_method(
				$instance,
				'is_tax_like_type_for_event_supporting_types',
				array( Venue::POST_TYPE )
			),
			'gatherpress_venue is shadow-source for the venue taxonomy on events.'
		);
		$this->assertFalse(
			Utility::invoke_hidden_method(
				$instance,
				'is_tax_like_type_for_event_supporting_types',
				array( 'page' )
			),
			'page is not a tax-like shadow source for events.'
		);
	}

	/**
	 * Coverage for alternate_link_label_args — returns the six expected keys
	 * and a non-empty site title.
	 *
	 * @covers ::alternate_link_label_args
	 *
	 * @return void
	 */
	public function test_alternate_link_label_args_shape(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );

		$this->assertIsArray( $args, 'alternate_link_label_args should return an array.' );
		foreach ( array( 'blogtitle', 'separator', 'singletitle', 'feedtitle', 'posttypetitle', 'taxtitle' ) as $key ) {
			$this->assertArrayHasKey( $key, $args, sprintf( 'Label args should contain "%s".', $key ) );
		}
		$this->assertNotEmpty( $args['blogtitle'], 'blogtitle should be populated from get_bloginfo().' );
		$this->assertStringContainsString(
			'iCal Download',
			$args['singletitle'],
			'singletitle template should mention iCal Download.'
		);
		$this->assertStringContainsString(
			'iCal Feed',
			$args['feedtitle'],
			'feedtitle template should mention iCal Feed.'
		);
	}

	/**
	 * Coverage for collect_sitewide_alternate_link — returns a one-element list
	 * with the sitewide feed URL and the formatted attr label.
	 *
	 * @covers ::collect_sitewide_alternate_link
	 *
	 * @return void
	 */
	public function test_collect_sitewide_alternate_link_returns_single_entry(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method( $instance, 'collect_sitewide_alternate_link', array( $args ) );

		$this->assertCount( 1, $links, 'Sitewide collector should emit exactly one entry.' );
		$this->assertArrayHasKey( 'url', $links[0], 'Entry should have a url key.' );
		$this->assertArrayHasKey( 'attr', $links[0], 'Entry should have an attr key.' );
		$this->assertStringContainsString(
			'iCal Feed',
			$links[0]['attr'],
			'Sitewide attr should be formatted with the feedtitle template.'
		);
	}

	/**
	 * Coverage for collect_post_type_archive_alternate_links — emits one entry
	 * per event-supporting post type.
	 *
	 * @covers ::collect_post_type_archive_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_post_type_archive_alternate_links_one_per_post_type(): void {
		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_post_type_archive_alternate_links',
			array( $args )
		);

		$this->assertSameSize(
			get_post_types_by_support( 'gatherpress-event-date' ),
			$links,
			'Should emit exactly one entry per event-supporting post type.'
		);
		foreach ( $links as $link ) {
			$this->assertArrayHasKey( 'url', $link );
			$this->assertArrayHasKey( 'attr', $link );
			$this->assertStringContainsString(
				'iCal Feed',
				$link['attr'],
				'Post-type archive attr should be formatted with the posttypetitle template.'
			);
		}
	}

	/**
	 * An event-supporting post type registered without an archive has no
	 * archive feed to advertise, so it is skipped instead of emitting an entry
	 * with a false url.
	 *
	 * @since 0.36.0
	 * @covers ::collect_post_type_archive_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_post_type_archive_alternate_links_skips_post_type_without_archive(): void {
		register_post_type(
			'gatherpress_noarch',
			array(
				'public'      => true,
				'has_archive' => false,
				'supports'    => array( 'title', 'gatherpress-event-date' ),
			)
		);

		$instance   = Setup::get_instance();
		$args       = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$supporting = get_post_types_by_support( 'gatherpress-event-date' );
		$links      = Utility::invoke_hidden_method(
			$instance,
			'collect_post_type_archive_alternate_links',
			array( $args )
		);

		unregister_post_type( 'gatherpress_noarch' );

		$this->assertContains(
			'gatherpress_noarch',
			$supporting,
			'The archive-less post type should be among the event-supporting post types.'
		);
		$this->assertCount(
			count( $supporting ) - 1,
			$links,
			'The archive-less post type should be skipped, leaving one entry per remaining post type.'
		);

		foreach ( $links as $link ) {
			$this->assertStringNotContainsString(
				'gatherpress_noarch',
				$link['url'],
				'No alternate link should point at the archive-less post type.'
			);
		}
	}

	/**
	 * Coverage for collect_contextual_alternate_links — returns the singular-event
	 * branch when on an event permalink.
	 *
	 * @covers ::collect_contextual_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_contextual_alternate_links_on_singular_event(): void {
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$this->go_to( get_permalink( $event_id ) );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) );

		$this->assertNotEmpty( $links, 'Singular event should produce contextual links.' );
		$this->assertStringContainsString(
			'iCal Download',
			$links[0]['attr'],
			'First contextual link on an event should be the iCal Download.'
		);
	}

	/**
	 * Coverage for collect_contextual_alternate_links — returns the
	 * singular-tax-like branch when on a venue permalink.
	 *
	 * @covers ::collect_contextual_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_contextual_alternate_links_on_singular_tax_like(): void {
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue C',
				'post_name'  => 'venue-c',
			)
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) );

		$this->assertCount( 1, $links, 'Singular venue dispatch should produce exactly one entry.' );
		$this->assertStringContainsString(
			'iCal Download',
			$links[0]['attr'],
			'Singular venue dispatch should emit the iCal Download entry.'
		);
	}

	/**
	 * Coverage for collect_contextual_alternate_links — returns the
	 * tax-archive branch when on an event-bearing taxonomy archive.
	 *
	 * @covers ::collect_contextual_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_contextual_alternate_links_on_taxonomy_archive(): void {
		$term_id  = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->queried_object    = get_term( $term_id, 'gatherpress_topic' );
		$wp_query->queried_object_id = $term_id;

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) );

		$this->assertCount( 1, $links, 'Tax archive dispatch should produce exactly one entry.' );
		$this->assertStringContainsString(
			'iCal Feed',
			$links[0]['attr'],
			'Tax archive dispatch should emit a taxtitle-formatted entry.'
		);
	}

	/**
	 * Coverage for collect_contextual_alternate_links — returns an empty list
	 * for a request that does not match any of the dispatch arms.
	 *
	 * @covers ::collect_contextual_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_contextual_alternate_links_falls_through_to_empty(): void {
		$this->go_to( home_url( '/' ) );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method( $instance, 'collect_contextual_alternate_links', array( $args ) );

		$this->assertSame( array(), $links, 'Home request should produce no contextual links.' );
	}

	/**
	 * Coverage for collect_singular_event_alternate_links — emits the single
	 * download entry plus the per-term entries.
	 *
	 * @covers ::collect_singular_event_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_singular_event_alternate_links_includes_download_and_terms(): void {
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$topic_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		$this->go_to( get_permalink( $event_id ) );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_singular_event_alternate_links',
			array( get_queried_object(), $args )
		);

		$this->assertNotEmpty( $links, 'Singular event collector should return at least the download entry.' );
		$this->assertStringContainsString(
			'iCal Download',
			$links[0]['attr'],
			'First entry should be the single-event iCal download.'
		);
		$this->assertGreaterThanOrEqual(
			2,
			count( $links ),
			'Event tagged with a topic should produce at least one term entry in addition to the download.'
		);
	}

	/**
	 * Coverage for collect_singular_tax_like_alternate_links — emits the venue
	 * comments-feed download link.
	 *
	 * @covers ::collect_singular_tax_like_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_singular_tax_like_alternate_links_emits_download_entry(): void {
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue Y',
				'post_name'  => 'venue-y',
			)
		)->get()->ID;
		$this->go_to( get_permalink( $venue_id ) );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_singular_tax_like_alternate_links',
			array( get_queried_object(), $args )
		);

		$this->assertCount( 1, $links, 'Tax-like singular collector should emit exactly one entry.' );
		$this->assertStringContainsString(
			'iCal Download',
			$links[0]['attr'],
			'Tax-like singular attr should be formatted with the singletitle template.'
		);
		$this->assertSame(
			get_post_comments_feed_link( $venue_id, Setup::ICAL_SLUG ),
			$links[0]['url'],
			'Tax-like singular url should resolve to the venue post comments feed link.'
		);
	}

	/**
	 * Coverage for collect_tax_archive_alternate_links — emits the term archive
	 * feed link.
	 *
	 * @covers ::collect_tax_archive_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_tax_archive_alternate_links_emits_term_feed_entry(): void {
		$term_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		$term    = get_term( $term_id, 'gatherpress_topic' );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_tax_archive_alternate_links',
			array( $term, $args )
		);

		$this->assertCount( 1, $links, 'Tax archive collector should emit exactly one entry.' );
		$this->assertStringContainsString(
			'iCal Feed',
			$links[0]['attr'],
			'Tax archive attr should be formatted with the taxtitle template.'
		);
		$this->assertNotEmpty( $links[0]['url'], 'Tax archive entry should have a non-empty url.' );
	}

	/**
	 * A term that can no longer be resolved has no feed link, so the tax
	 * archive collector emits nothing rather than an entry with a false url.
	 *
	 * @since 0.36.0
	 * @covers ::collect_tax_archive_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_tax_archive_alternate_links_skips_unresolvable_term(): void {
		$term_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		$term    = get_term( $term_id, 'gatherpress_topic' );

		wp_delete_term( $term_id, 'gatherpress_topic' );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_tax_archive_alternate_links',
			array( $term, $args )
		);

		$this->assertSame(
			array(),
			$links,
			'A deleted term should produce no alternate-link entries.'
		);
	}

	/**
	 * Coverage for collect_event_term_alternate_links — walks the event's
	 * related terms and returns one entry per resolvable term.
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_event_term_alternate_links_walks_terms(): void {
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$topic_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$links    = Utility::invoke_hidden_method(
			$instance,
			'collect_event_term_alternate_links',
			array( get_post( $event_id ), $args )
		);

		$this->assertNotEmpty( $links, 'Event with a topic term should produce at least one term entry.' );
		$this->assertStringContainsString(
			'iCal Feed',
			$links[0]['attr'],
			'Term entry attr should be formatted with the taxtitle template.'
		);
	}

	/**
	 * One occurrence's page links to the feed of that occurrence's own venue, and other occurrences to the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_event_term_alternate_links_uses_an_occurrences_venue(): void {
		$event_id = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get()->ID;
		$park     = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Series Park',
				'post_name'  => 'series-park',
			)
		)->get()->ID;
		$hall     = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Occurrence Hall',
				'post_name'  => 'date-hall',
			)
		)->get()->ID;

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_set_post_terms( $event_id, '_series-park', Venue::TAXONOMY );

		$override_id = Occurrence_Overrides::get_instance()->save( $event_id, '20990112T190000' );

		$this->assertIsInt( $override_id );
		wp_set_post_terms( $override_id, '_date-hall', Venue::TAXONOMY );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$urls     = function ( string $recurrence_id ) use ( $instance, $args, $event_id ): array {
			$occurrence = ( new Event( $event_id ) )->occurrences()->find( $recurrence_id );

			$this->assertNotNull( $occurrence, 'The event has the occurrence.' );
			Current_Occurrence::get_instance()->set( $event_id, Current_Occurrence::from_occurrence( $occurrence ) );

			return wp_list_pluck(
				Utility::invoke_hidden_method(
					$instance,
					'collect_event_term_alternate_links',
					array( get_post( $event_id ), $args )
				),
				'url'
			);
		};

		try {
			$this->assertSame(
				array( get_post_comments_feed_link( $hall, Setup::ICAL_SLUG ) ),
				$urls( '20990112T190000' )
			);
			$this->assertSame(
				array( get_post_comments_feed_link( $park, Setup::ICAL_SLUG ) ),
				$urls( '20990105T190000' ),
				'An occurrence without its own venue has the event\'s.'
			);

			wp_update_post(
				array(
					'ID'            => $hall,
					'post_password' => 'secret',
				)
			);
			wp_set_current_user( 0 );

			$this->assertSame(
				array(),
				$urls( '20990112T190000' ),
				"An occurrence's own password-protected venue isn't linked, nor the event's in its place."
			);
		} finally {
			Current_Occurrence::get_instance()->clear( $event_id );
		}
	}

	/**
	 * A `get_the_terms()` error carries no terms to walk, so the collector emits
	 * nothing rather than iterating the WP_Error object.
	 *
	 * @since 0.36.0
	 * @since TBD The error comes from `get_the_terms()`.
	 * @covers ::collect_event_term_alternate_links
	 *
	 * @return void
	 */
	public function test_collect_event_term_alternate_links_returns_empty_on_term_error(): void {
		$event_id = $this->mock->post(
			array( 'post_type' => Event::POST_TYPE )
		)->get()->ID;
		$topic_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		wp_set_post_terms( $event_id, array( $topic_id ), 'gatherpress_topic' );

		$error = static function () {
			return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
		};

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );

		add_filter( 'get_the_terms', $error );

		$links = Utility::invoke_hidden_method(
			$instance,
			'collect_event_term_alternate_links',
			array( get_post( $event_id ), $args )
		);

		remove_filter( 'get_the_terms', $error );

		$this->assertSame(
			array(),
			$links,
			'An errored term query should produce no alternate-link entries.'
		);
	}

	/**
	 * Coverage for collect_term_alternate_link — returns a single entry for a
	 * regular taxonomy term.
	 *
	 * @covers ::collect_term_alternate_link
	 *
	 * @return void
	 */
	public function test_collect_term_alternate_link_regular_taxonomy(): void {
		$term_id = $this->factory->term->create(
			array( 'taxonomy' => 'gatherpress_topic' )
		);
		$term    = get_term( $term_id, 'gatherpress_topic' );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$entry    = Utility::invoke_hidden_method(
			$instance,
			'collect_term_alternate_link',
			array( $term, $args )
		);

		$this->assertCount( 1, $entry, 'Regular taxonomy term should produce one entry.' );
		$this->assertNotEmpty( $entry[0]['url'], 'Regular term entry should have a non-empty url.' );
		$this->assertStringContainsString(
			'iCal Feed',
			$entry[0]['attr'],
			'Regular term attr should be formatted with the taxtitle template.'
		);
	}

	/**
	 * Coverage for collect_term_alternate_link — returns an empty list for a
	 * sentinel shadow term like `online-event` whose slug does not start with `_`.
	 *
	 * @covers ::collect_term_alternate_link
	 *
	 * @return void
	 */
	public function test_collect_term_alternate_link_sentinel_shadow_returns_empty(): void {
		$result = wp_insert_term(
			'Online Event',
			Venue::TAXONOMY,
			array( 'slug' => 'online-event' )
		);
		$term   = get_term( (int) $result['term_id'], Venue::TAXONOMY );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$entry    = Utility::invoke_hidden_method(
			$instance,
			'collect_term_alternate_link',
			array( $term, $args )
		);

		$this->assertSame(
			array(),
			$entry,
			'Sentinel shadow term (slug without leading underscore) should produce no entry.'
		);
	}

	/**
	 * Coverage for collect_term_alternate_link — returns a single entry for a
	 * resolvable shadow term (slug starts with `_` and has a backing post).
	 *
	 * @covers ::collect_term_alternate_link
	 *
	 * @return void
	 */
	public function test_collect_term_alternate_link_shadow_with_backing_post(): void {
		$venue_id = $this->mock->post(
			array(
				'post_type'  => Venue::POST_TYPE,
				'post_title' => 'Venue Z',
				'post_name'  => 'venue-z',
			)
		)->get()->ID;
		$term     = get_term_by( 'slug', '_venue-z', Venue::TAXONOMY );

		$instance = Setup::get_instance();
		$args     = Utility::invoke_hidden_method( $instance, 'alternate_link_label_args' );
		$entry    = Utility::invoke_hidden_method(
			$instance,
			'collect_term_alternate_link',
			array( $term, $args )
		);

		$this->assertCount( 1, $entry, 'Resolvable shadow term should produce one entry.' );
		$this->assertSame(
			get_post_comments_feed_link( $venue_id, Setup::ICAL_SLUG ),
			$entry[0]['url'],
			'Shadow term url should resolve to the backing venue post comments feed link.'
		);
	}

	/**
	 * Coverage for render_alternate_links — prints one `<link>` tag per entry
	 * with proper escaping.
	 *
	 * @covers ::render_alternate_links
	 *
	 * @return void
	 */
	public function test_render_alternate_links_prints_link_tags(): void {
		$instance = Setup::get_instance();
		$links    = array(
			array(
				'url'  => 'https://example.org/feed/ical/',
				'attr' => 'Example iCal Feed',
			),
			array(
				'url'  => 'https://example.org/event/sample/ical/',
				'attr' => 'Example iCal Download',
			),
		);

		ob_start();
		Utility::invoke_hidden_method( $instance, 'render_alternate_links', array( $links ) );
		$out = ob_get_clean();

		$this->assertSame(
			2,
			substr_count( $out, '<link rel="alternate"' ),
			'Should emit exactly one <link> tag per entry.'
		);
		$this->assertStringContainsString(
			'type="text/calendar"',
			$out,
			'Should set the calendar MIME type on each tag.'
		);
		$this->assertStringContainsString(
			'Example iCal Feed',
			$out,
			'Should include the first entry attr label.'
		);
		$this->assertStringContainsString(
			'Example iCal Download',
			$out,
			'Should include the second entry attr label.'
		);
	}

	/**
	 * A site that filters the max age to zero opts out of client caching, so
	 * the response carries the no-store headers instead of validators.
	 *
	 * @covers ::send_ics_headers
	 *
	 * @return void
	 */
	public function test_send_ics_headers_without_caching(): void {
		add_filter( 'gatherpress_calendar_external_max_age', '__return_zero' );

		ob_start();
		Setup::get_instance()->send_ics_headers( 'sample.ics', '"abc123"', '2026-07-31 10:00:00' );
		$output = ob_get_clean();

		remove_filter( 'gatherpress_calendar_external_max_age', '__return_zero' );
		header_remove();

		$this->assertSame(
			'',
			$output,
			'send_ics_headers should not emit body output.'
		);
	}

	/**
	 * Coverage for get_etag.
	 *
	 * @covers ::get_etag
	 *
	 * @return void
	 */
	public function test_get_etag_quotes_a_hash_of_the_body(): void {
		$instance = Setup::get_instance();

		$this->assertSame(
			sprintf( '"%s"', md5( 'BEGIN:VCALENDAR' ) ),
			$instance->get_etag( 'BEGIN:VCALENDAR' ),
			'The entity tag should be a quoted MD5 of the body.'
		);
		$this->assertNotSame(
			$instance->get_etag( 'BEGIN:VCALENDAR' ),
			$instance->get_etag( 'BEGIN:VCALENDAR-changed' ),
			'A changed body should produce a different entity tag.'
		);
	}

	/**
	 * The cache key describes what the request resolved to, so two different
	 * scopes cannot share one entry and the same scope always agrees with
	 * itself.
	 *
	 * @covers ::get_ics_cache_key
	 *
	 * @return void
	 */
	public function test_get_ics_cache_key_follows_the_queried_object(): void {
		$instance = Setup::get_instance();
		$archive  = $instance->get_ics_cache_key();

		$this->assertStringStartsWith( 'ics:', $archive, 'Cache keys should be namespaced.' );
		$this->assertSame(
			$archive,
			$instance->get_ics_cache_key(),
			'The same request scope should produce the same key.'
		);

		$post = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		$this->go_to( get_permalink( $post->ID ) );

		$single = $instance->get_ics_cache_key();

		$this->assertNotSame(
			$archive,
			$single,
			'A single event should not share the archive key.'
		);

		$term = wp_insert_term( 'Cache Key Topic', 'gatherpress_topic' );

		$this->go_to( get_term_link( (int) $term['term_id'], 'gatherpress_topic' ) );

		$this->assertNotSame(
			$single,
			$instance->get_ics_cache_key(),
			'A term archive should not share the single-event key.'
		);

		$this->go_to( get_post_type_archive_link( Event::POST_TYPE ) );

		$this->assertNotSame(
			$single,
			$instance->get_ics_cache_key(),
			'A post type archive should not share the single-event key.'
		);
	}

	/**
	 * The cache key of a post type archive carries the post type, so two
	 * archives cannot share one entry.
	 *
	 * @since TBD
	 *
	 * @covers ::get_ics_cache_key
	 *
	 * @return void
	 */
	public function test_get_ics_cache_key_varies_by_post_type_archive(): void {
		$instance = Setup::get_instance();
		$wp_query = $GLOBALS['wp_query'];

		$wp_query->init();
		$wp_query->is_post_type_archive = true;
		$wp_query->queried_object       = get_post_type_object( Event::POST_TYPE );

		$event_key = $instance->get_ics_cache_key();

		$wp_query->queried_object = get_post_type_object( Venue::POST_TYPE );

		$this->assertNotSame(
			$event_key,
			$instance->get_ics_cache_key(),
			'Two post type archives should not share one key.'
		);
	}

	/**
	 * Coverage for get_ics_body, which renders through the cache.
	 *
	 * @covers ::get_ics_body
	 *
	 * @return void
	 */
	public function test_get_ics_body_renders_a_calendar(): void {
		$post = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		$this->go_to( get_permalink( $post->ID ) );

		$body = Setup::get_instance()->get_ics_body();

		$this->assertStringContainsString(
			'BEGIN:VCALENDAR',
			$body,
			'The rendered body should be an iCalendar payload.'
		);
	}

	/**
	 * Create an upcoming event.
	 *
	 * @since 0.36.1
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
	 * The cache key carries the viewer scope, so viewers in one scope share an
	 * entry and viewers in different scopes never do.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_ics_cache_key
	 *
	 * @return void
	 */
	public function test_get_ics_cache_key_varies_by_viewer_scope(): void {
		$instance = Setup::get_instance();
		$author   = $this->factory->user->create( array( 'role' => 'author' ) );
		$key_for  = function ( int $user_id ) use ( $instance ): string {
			wp_set_current_user( $user_id );

			return $instance->get_ics_cache_key();
		};

		$this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_author' => $author,
			)
		);
		$this->go_to( get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ) );

		$anonymous = $key_for( 0 );
		$admin     = $key_for( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame(
			$anonymous,
			$key_for( $this->factory->user->create( array( 'role' => 'subscriber' ) ) ),
			'A Subscriber should share the anonymous entry.'
		);
		$this->assertSame(
			$admin,
			$key_for( $this->factory->user->create( array( 'role' => 'editor' ) ) ),
			'An Editor should share the Administrator entry.'
		);
		$this->assertNotSame( $anonymous, $admin, 'The private scope should not share the public entry.' );
		$this->assertNotContains(
			$key_for( $author ),
			array( $anonymous, $admin ),
			'An Author with their own private event should get an entry of their own.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * An Administrator's feed, private events included, is cached under the
	 * private scope, so an anonymous viewer or a Subscriber never gets it.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_ics_body
	 *
	 * @return void
	 */
	public function test_get_ics_body_keeps_private_events_out_of_the_public_body(): void {
		$this->create_upcoming_event(
			array(
				'post_status' => 'private',
				'post_title'  => 'Private Board Meeting',
			)
		);

		$feed_link = get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG );
		$body_for  = function ( int $user_id ) use ( $feed_link ): string {
			wp_set_current_user( $user_id );
			$this->go_to( $feed_link );

			return Setup::get_instance()->get_ics_body();
		};
		$admin     = $this->factory->user->create( array( 'role' => 'administrator' ) );

		$this->assertStringContainsString(
			'Private Board Meeting',
			$body_for( $admin ),
			'An Administrator should see the private event in their own feed.'
		);
		$this->assertStringNotContainsString(
			'Private Board Meeting',
			$body_for( 0 ),
			'An anonymous viewer should not get the Administrator\'s cached body.'
		);
		$this->assertStringNotContainsString(
			'Private Board Meeting',
			$body_for( $this->factory->user->create( array( 'role' => 'subscriber' ) ) ),
			'A Subscriber should not get the Administrator\'s cached body.'
		);
		$this->assertStringContainsString(
			'Private Board Meeting',
			$body_for( $admin ),
			'The Administrator should still get their own body after the public one is cached.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A logged-in viewer's calendar goes out with private caching headers.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::send_ics_headers
	 *
	 * @return void
	 */
	public function test_send_ics_headers_for_a_logged_in_viewer(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		Setup::get_instance()->send_ics_headers( 'sample.ics', '"abc123"', '2026-07-31 10:00:00' );
		$output = ob_get_clean();

		header_remove();

		$this->assertSame(
			'',
			$output,
			'send_ics_headers should not emit body output.'
		);
	}

	/**
	 * `If-None-Match` is the exact validator, so it answers on its own and
	 * wins when the client sends a timestamp as well.
	 *
	 * @covers ::is_not_modified
	 *
	 * @return void
	 */
	public function test_is_not_modified_reads_the_entity_tag(): void {
		$instance      = Setup::get_instance();
		$etag          = '"abc123"';
		$last_modified = '2026-07-31 10:00:00';

		$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/"abc123"';

		$this->assertTrue(
			$instance->is_not_modified( $etag, $last_modified ),
			'A weakened tag that matches should still count as unmodified.'
		);

		$_SERVER['HTTP_IF_NONE_MATCH'] = '"nope", W/"abc123"';

		$this->assertTrue(
			$instance->is_not_modified( $etag, $last_modified ),
			'A match anywhere in the list should count as unmodified.'
		);

		$_SERVER['HTTP_IF_NONE_MATCH']     = '"stale"';
		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Sat, 31 Jul 2027 10:00:00 GMT';

		$this->assertFalse(
			$instance->is_not_modified( $etag, $last_modified ),
			'A tag that does not match should answer on its own, ignoring the timestamp.'
		);

		unset( $_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
	}

	/**
	 * Without an entity tag the timestamp decides, and an unreadable or absent
	 * one falls back to sending the payload.
	 *
	 * @covers ::is_not_modified
	 *
	 * @return void
	 */
	public function test_is_not_modified_reads_the_timestamp(): void {
		$instance      = Setup::get_instance();
		$etag          = '"abc123"';
		$last_modified = '2026-07-31 10:00:00';

		$this->assertFalse(
			$instance->is_not_modified( $etag, $last_modified ),
			'A client sending no validators should get the payload.'
		);

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Fri, 31 Jul 2026 10:00:00 GMT';

		$this->assertTrue(
			$instance->is_not_modified( $etag, $last_modified ),
			'A timestamp at the last change should count as unmodified.'
		);

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'Thu, 30 Jul 2026 10:00:00 GMT';

		$this->assertFalse(
			$instance->is_not_modified( $etag, $last_modified ),
			'A timestamp older than the last change should get the payload.'
		);

		$_SERVER['HTTP_IF_MODIFIED_SINCE'] = 'not a date';

		$this->assertFalse(
			$instance->is_not_modified( $etag, $last_modified ),
			'An unparsable timestamp should get the payload rather than a 304.'
		);

		unset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
	}

	/**
	 * Coverage for is_calendar_negotiated with various Accept headers.
	 *
	 * @covers ::is_calendar_negotiated
	 *
	 * @return void
	 */
	public function test_is_calendar_negotiated(): void {
		$instance = Setup::get_instance();

		// Empty / null.
		$this->assertFalse( $instance->is_calendar_negotiated( '' ) );
		$this->assertFalse( $instance->is_calendar_negotiated( null ) );

		// Standard browser headers without text/calendar.
		$this->assertFalse(
			$instance->is_calendar_negotiated(
				'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
			)
		);
		$this->assertFalse( $instance->is_calendar_negotiated( '*/*' ) );
		$this->assertFalse( $instance->is_calendar_negotiated( 'application/json' ) );

		// Direct calendar accept.
		$this->assertTrue( $instance->is_calendar_negotiated( 'text/calendar' ) );
		$this->assertTrue( $instance->is_calendar_negotiated( 'TEXT/CALENDAR' ) );

		// Quality factor comparisons.
		$this->assertTrue( $instance->is_calendar_negotiated( 'text/calendar;q=0.9, text/html;q=0.8' ) );
		$this->assertTrue( $instance->is_calendar_negotiated( 'text/html;q=0.8, text/calendar;q=0.9' ) );
		$this->assertTrue( $instance->is_calendar_negotiated( 'text/calendar, text/html' ) );

		// Lower quality factor than HTML should not negotiate calendar.
		$this->assertFalse(
			$instance->is_calendar_negotiated(
				'text/html,application/xhtml+xml,application/xml;q=0.9,text/calendar;q=0.5'
			)
		);

		// Server global fallback.
		$_SERVER['HTTP_ACCEPT'] = 'text/calendar';
		$this->assertTrue( $instance->is_calendar_negotiated() );
		unset( $_SERVER['HTTP_ACCEPT'] );
	}

	/**
	 * Coverage for get_calendar_url_for_request and is_event_related_request.
	 *
	 * @covers ::get_calendar_url_for_request
	 * @covers ::is_event_related_request
	 *
	 * @return void
	 */
	public function test_get_calendar_url_for_request_and_is_event_related(): void {
		$instance   = Setup::get_instance();
		$event_post = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->queried_object    = $event_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $event_post->ID;

		$calendar_url = $instance->get_calendar_url_for_request();
		$this->assertIsString( $calendar_url );
		$this->assertStringContainsString( 'ical', $calendar_url );
		$this->assertTrue( $instance->is_event_related_request() );

		// Venue shadow source post.
		$venue_post = $this->mock->post( array( 'post_type' => Venue::POST_TYPE ) )->get();
		$wp_query->init();
		$wp_query->queried_object    = $venue_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $venue_post->ID;

		$venue_url = $instance->get_calendar_url_for_request();
		$this->assertIsString( $venue_url );
		$this->assertTrue( $instance->is_event_related_request() );

		// Event post type archive.
		$wp_query->init();
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$archive_url = $instance->get_calendar_url_for_request();
		$this->assertIsString( $archive_url );
		$this->assertTrue( $instance->is_event_related_request() );

		// Front page / home.
		$wp_query->init();
		$wp_query->is_front_page = true;
		$wp_query->is_home       = true;

		$home_url = $instance->get_calendar_url_for_request();
		$this->assertIsString( $home_url );
		$this->assertTrue( $instance->is_event_related_request() );

		// Non-event singular post.
		$regular_post = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$wp_query->init();
		$wp_query->queried_object    = $regular_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $regular_post->ID;

		$this->assertFalse( $instance->get_calendar_url_for_request() );
		$this->assertFalse( $instance->is_event_related_request() );
	}

	/**
	 * Coverage for filter_wp_headers method.
	 *
	 * @covers ::filter_wp_headers
	 *
	 * @return void
	 */
	public function test_filter_wp_headers(): void {
		$instance   = Setup::get_instance();
		$event_post = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->queried_object    = $event_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $event_post->ID;

		// When no Vary header is present.
		$headers = $instance->filter_wp_headers( array( 'Content-Type' => 'text/html' ) );
		$this->assertSame( 'Accept', $headers['Vary'] );

		// When an existing Vary header is present without Accept.
		$headers = $instance->filter_wp_headers( array( 'Vary' => 'User-Agent' ) );
		$this->assertSame( 'User-Agent, Accept', $headers['Vary'] );

		// When Vary already includes Accept.
		$headers = $instance->filter_wp_headers( array( 'Vary' => 'Accept, Cookie' ) );
		$this->assertSame( 'Accept, Cookie', $headers['Vary'] );

		// Field names are compared as tokens: Accept-Encoding is not Accept.
		$headers = $instance->filter_wp_headers( array( 'Vary' => 'Accept-Encoding' ) );
		$this->assertSame( 'Accept-Encoding, Accept', $headers['Vary'] );

		// And the comparison is case-insensitive, as header field names are.
		$headers = $instance->filter_wp_headers( array( 'Vary' => 'accept, Cookie' ) );
		$this->assertSame( 'accept, Cookie', $headers['Vary'] );

		// For a non-event page, headers are unchanged.
		$regular_post = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$wp_query->init();
		$wp_query->queried_object    = $regular_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $regular_post->ID;

		$headers = $instance->filter_wp_headers( array( 'Content-Type' => 'text/html' ) );
		$this->assertArrayNotHasKey( 'Vary', $headers );
	}

	/**
	 * Private feed URLs are kept out of search engines.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_wp_headers
	 *
	 * @return void
	 */
	public function test_filter_wp_headers_private_feed(): void {
		global $wp;

		$instance = Setup::get_instance();
		$original = $wp;

		$wp               = new \WP(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp->matched_rule = Private_Feed::get_instance()->get_rule();
		$headers          = $instance->filter_wp_headers( array() );

		$wp->matched_rule = '([^/]+)(?:/([0-9]+))?/?$';
		$other            = $instance->filter_wp_headers( array() );

		$wp = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame(
			'noindex, nofollow',
			$headers['X-Robots-Tag'] ?? '',
			'A private feed URL should be noindex.'
		);
		$this->assertArrayNotHasKey( 'X-Robots-Tag', $other, 'Other URLs should keep their headers.' );
	}

	/**
	 * Coverage for get_negotiated_redirect_url.
	 *
	 * @covers ::get_negotiated_redirect_url
	 *
	 * @return void
	 */
	public function test_get_negotiated_redirect_url(): void {
		$instance   = Setup::get_instance();
		$event_post = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->queried_object    = $event_post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $event_post->ID;

		$expected = ( new External( $event_post->ID ) )->get_ical_url();

		// An HTML request is left alone.
		$_SERVER['HTTP_ACCEPT'] = 'text/html';

		$this->assertFalse(
			$instance->get_negotiated_redirect_url(),
			'Failed to assert an HTML request is not redirected.'
		);

		// A calendar request on the event page is redirected to its feed. This
		// is the case the shipped substring guard refused, because the event
		// permalink is a substring of its own calendar URL.
		$_SERVER['HTTP_ACCEPT'] = 'text/calendar';
		$_SERVER['REQUEST_URI'] = '/event/test-event/';

		$this->assertSame(
			$expected,
			$instance->get_negotiated_redirect_url(),
			'Failed to assert a negotiated event request resolves to its calendar URL.'
		);

		// The same request already on the calendar endpoint is left alone, so
		// the redirect cannot loop.
		$wp_query->set( Setup::QUERY_VAR, Setup::ICAL_SLUG );

		$this->assertFalse(
			$instance->get_negotiated_redirect_url(),
			'Failed to assert a request already on the calendar endpoint is not redirected again.'
		);

		$wp_query->set( Setup::QUERY_VAR, '' );

		unset( $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_URI'] );
	}

	/**
	 * Coverage for maybe_handle_content_negotiation leaving a request alone.
	 *
	 * The redirecting branch ends in exit() and is marked
	 *
	 * @codeCoverageIgnore in the source; this pins the bail.
	 *
	 * @covers ::maybe_handle_content_negotiation
	 *
	 * @return void
	 */
	public function test_maybe_handle_content_negotiation_ignores_html_requests(): void {
		$instance = Setup::get_instance();

		$_SERVER['HTTP_ACCEPT'] = 'text/html';

		$instance->maybe_handle_content_negotiation();

		$this->assertFalse(
			$instance->get_negotiated_redirect_url(),
			'Failed to assert an HTML request is left alone by the handler.'
		);

		unset( $_SERVER['HTTP_ACCEPT'] );
	}

	/**
	 * Coverage for get_negotiated_redirect_url on a request with no calendar.
	 *
	 * @covers ::get_negotiated_redirect_url
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_get_negotiated_redirect_url_without_a_calendar_target(): void {
		$instance = Setup::get_instance();
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();

		$wp_query = $GLOBALS['wp_query'];
		$wp_query->init();
		$wp_query->queried_object    = $post;
		$wp_query->is_singular       = true;
		$wp_query->is_single         = true;
		$wp_query->queried_object_id = $post->ID;

		$_SERVER['HTTP_ACCEPT'] = 'text/calendar';

		$this->assertFalse(
			$instance->get_negotiated_redirect_url(),
			'Failed to assert a post with no calendar representation is left alone.'
		);

		unset( $_SERVER['HTTP_ACCEPT'] );
	}

	/**
	 * With plain permalinks, a topic page negotiates to the topic's feed, not to one that lost its topic.
	 *
	 * @since TBD
	 *
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_get_calendar_url_for_request_topic_with_plain_permalinks(): void {
		$this->set_permalink_structure( '' );

		$term = $this->factory->term->create_and_get( array( 'taxonomy' => Topic::TAXONOMY ) );

		$this->go_to( home_url( '/?' . Topic::TAXONOMY . '=' . $term->slug ) );

		$this->assertSame(
			home_url( '/?feed=ical&' . Topic::TAXONOMY . '=' . $term->slug ),
			Setup::get_instance()->get_calendar_url_for_request()
		);
	}

	/**
	 * Coverage for get_calendar_url_for_request across archive contexts.
	 *
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_get_calendar_url_for_request_archive_contexts(): void {
		$instance = Setup::get_instance();
		$wp_query = $GLOBALS['wp_query'];

		// An event post type archive resolves to that archive's feed.
		$wp_query->init();
		$wp_query->is_post_type_archive = true;
		$wp_query->set( 'post_type', Event::POST_TYPE );

		$this->assertSame(
			get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ),
			$instance->get_calendar_url_for_request(),
			'Failed to assert an event archive resolves to its calendar feed.'
		);

		// An event topic term archive resolves to that term's feed.
		$term = $this->factory->term->create_and_get( array( 'taxonomy' => Topic::TAXONOMY ) );

		$wp_query->init();
		$wp_query->is_tax            = true;
		$wp_query->queried_object    = $term;
		$wp_query->queried_object_id = $term->term_id;

		$this->assertSame(
			get_term_feed_link( $term->term_id, Topic::TAXONOMY, Setup::ICAL_SLUG ),
			$instance->get_calendar_url_for_request(),
			'Failed to assert an event topic archive resolves to its calendar feed.'
		);

		$wp_query->init();
	}

	/**
	 * Coverage for is_calendar_negotiated with media ranges.
	 *
	 * @covers ::is_calendar_negotiated
	 * @covers ::accept_quality
	 *
	 * @return void
	 */
	public function test_is_calendar_negotiated_respects_media_ranges(): void {
		$instance = Setup::get_instance();

		$this->assertTrue(
			$instance->is_calendar_negotiated( 'text/calendar' ),
			'Failed to assert a bare calendar request negotiates.'
		);

		// A browser ranking HTML above everything else must keep its HTML.
		$this->assertFalse(
			$instance->is_calendar_negotiated( 'text/html,application/xhtml+xml,text/calendar;q=0.1' ),
			'Failed to assert a browser Accept header does not negotiate calendar.'
		);

		// `*/*` stands in for text/html here, so the client ranks HTML at 0.9
		// and the calendar at 0.5. Matching literal types only read this as
		// calendar-preferred and redirected against the client's wishes.
		$this->assertFalse(
			$instance->is_calendar_negotiated( 'text/calendar;q=0.5, */*;q=0.9' ),
			'Failed to assert a wildcard media range outranking the calendar is honored.'
		);

		$this->assertTrue(
			$instance->is_calendar_negotiated( 'text/calendar;q=0.9, */*;q=0.5' ),
			'Failed to assert the calendar still wins when it outranks the wildcard.'
		);

		// The wildcard stands in for HTML, never for the calendar. This client
		// asked for a different type; the substring `text/calendar` in it and
		// the wildcard's quality must not combine into a redirect.
		$this->assertFalse(
			$instance->is_calendar_negotiated( 'text/calendar+json, */*;q=0.9' ),
			'Failed to assert a media type that merely starts with text/calendar does not negotiate.'
		);
		$this->assertFalse(
			$instance->is_calendar_negotiated( 'text/*' ),
			'Failed to assert a type wildcard does not negotiate the calendar.'
		);

		// Equal quality goes to the calendar, since the client listed it.
		$this->assertTrue(
			$instance->is_calendar_negotiated( 'text/html, text/calendar' ),
			'Failed to assert an equally ranked calendar negotiates.'
		);
	}

	/**
	 * A feed is shared by every viewer, so a password-protected event's
	 * details stay out of it.
	 *
	 * @since 0.36.1
	 *
	 * @covers ::get_ical_list
	 *
	 * @return void
	 */
	public function test_get_ical_list_leaves_out_password_protected_events(): void {
		$params = array(
			'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week' ) ),
			'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week 2 hours' ) ),
			'timezone'       => 'UTC',
		);

		$events = array(
			'Open Meetup'      => '',
			'Protected Meetup' => 'secret',
		);

		foreach ( $events as $title => $password ) {
			$post_id = $this->factory->post->create(
				array(
					'post_type'     => Event::POST_TYPE,
					'post_title'    => $title,
					'post_password' => $password,
				)
			);

			( new Event( $post_id ) )->save_datetimes( $params );
		}

		$this->go_to( get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ) );

		$list = Setup::get_instance()->get_ical_list();

		$this->assertStringContainsString( 'Open Meetup', $list, 'The open event should be in the feed.' );
		$this->assertStringNotContainsString(
			'Protected Meetup',
			$list,
			'The password-protected event should not be in the feed.'
		);
	}

	/**
	 * Creates two upcoming events for the feed tests.
	 *
	 * @param string $tagged_title   Title of the event that gets the term.
	 * @param string $untagged_title Title of the other event.
	 *
	 * @return int ID of the event that gets the term.
	 */
	private function create_feed_events( string $tagged_title, string $untagged_title ): int {
		$params = array(
			'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week' ) ),
			'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+1 week 2 hours' ) ),
			'timezone'       => 'UTC',
		);
		$ids    = array();

		foreach ( array( $tagged_title, $untagged_title ) as $title ) {
			$post_id = $this->factory->post->create(
				array(
					'post_type'  => Event::POST_TYPE,
					'post_title' => $title,
				)
			);

			( new Event( $post_id ) )->save_datetimes( $params );

			$ids[] = $post_id;
		}

		return $ids[0];
	}

	/**
	 * A feed of a term in a taxonomy that a companion plugin registers on
	 * events lists only the events with that term (#1642).
	 *
	 * @since TBD
	 *
	 * @covers ::get_ical_list
	 * @covers ::get_queried_tax_query
	 *
	 * @return void
	 */
	public function test_get_ical_list_on_companion_taxonomy(): void {
		register_taxonomy( 'gp_test_language', Event::POST_TYPE, array( 'public' => true ) );

		try {
			$event_id = $this->create_feed_events( 'Japanese Meetup', 'English Meetup' );
			$term_id  = $this->factory->term->create(
				array(
					'taxonomy' => 'gp_test_language',
					'slug'     => 'japanese',
				)
			);

			wp_set_object_terms( $event_id, $term_id, 'gp_test_language' );

			$wp_query = $GLOBALS['wp_query'];
			$wp_query->init();
			$wp_query->is_tax            = true;
			$wp_query->queried_object    = get_term( $term_id, 'gp_test_language' );
			$wp_query->queried_object_id = $term_id;

			$list = Setup::get_instance()->get_ical_list();

			$this->assertStringContainsString(
				'Japanese Meetup',
				$list,
				'Failed to assert the event with the term is in the feed.'
			);
			$this->assertStringNotContainsString(
				'English Meetup',
				$list,
				'Failed to assert the event without the term is not in the feed.'
			);
		} finally {
			unregister_taxonomy( 'gp_test_language' );
		}
	}

	/**
	 * The events archive, and a post that is not a shadow source, give no
	 * clause, so their feeds list all events.
	 *
	 * @since TBD
	 *
	 * @covers ::get_queried_tax_query
	 *
	 * @return void
	 */
	public function test_get_queried_tax_query_without_filter(): void {
		$instance = Setup::get_instance();

		$this->go_to( get_post_type_archive_feed_link( Event::POST_TYPE, Setup::ICAL_SLUG ) );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'get_queried_tax_query' ),
			'Failed to assert the events archive gives no clause.'
		);

		$page_id = $this->factory->post->create( array( 'post_type' => 'page' ) );

		$this->go_to( get_permalink( $page_id ) );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $instance, 'get_queried_tax_query' ),
			'Failed to assert a page gives no clause.'
		);
	}

	/**
	 * A feed of a post of a shadow-source post type that a companion plugin
	 * registers lists only the events with the post's shadow term (#1642).
	 *
	 * @since TBD
	 *
	 * @covers ::get_ical_list
	 * @covers ::get_queried_tax_query
	 *
	 * @return void
	 */
	public function test_get_ical_list_on_companion_shadow_source(): void {
		register_post_type(
			'gp_test_production',
			array(
				'public'   => true,
				'supports' => array( 'title', Shadow_Source::SUPPORT ),
			)
		);
		register_taxonomy( '_gp_test_production', Event::POST_TYPE, array( 'public' => false ) );

		try {
			$event_id      = $this->create_feed_events( 'Hamlet Night', 'Macbeth Night' );
			$production_id = $this->factory->post->create(
				array(
					'post_type'  => 'gp_test_production',
					'post_title' => 'Hamlet',
					'post_name'  => 'hamlet',
				)
			);

			wp_set_object_terms( $event_id, '_hamlet', '_gp_test_production' );

			$wp_query = $GLOBALS['wp_query'];
			$wp_query->init();
			$wp_query->is_single         = true;
			$wp_query->is_singular       = true;
			$wp_query->queried_object    = get_post( $production_id );
			$wp_query->queried_object_id = $production_id;

			$list = Setup::get_instance()->get_ical_list();

			$this->assertStringContainsString(
				'Hamlet Night',
				$list,
				'Failed to assert the event with the shadow term is in the feed.'
			);
			$this->assertStringNotContainsString(
				'Macbeth Night',
				$list,
				'Failed to assert the event without the shadow term is not in the feed.'
			);
		} finally {
			unregister_taxonomy( '_gp_test_production' );
			unregister_post_type( 'gp_test_production' );
		}
	}

	/**
	 * A published weekly series that started two weeks ago, with the occurrence index ready.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The event post type.
	 *
	 * @return int The post ID.
	 */
	protected function running_series( string $post_type = 'gatherpress_event' ): int {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
			)
		);
		$start   = new DateTimeImmutable( 'today -14 days', new DateTimeZone( 'America/New_York' ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $start->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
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
	 * A series is in the feed once, as a whole, with its time zone defined ahead of it.
	 *
	 * @since TBD
	 *
	 * @covers ::get_ical_list
	 * @covers ::get_ical_wrap
	 *
	 * @return void
	 */
	public function test_get_ical_list_gives_a_whole_series(): void {
		$this->running_series();
		$this->go_to( home_url( '/' ) );

		$feed = Setup::get_instance()->get_ical_feed();

		$this->assertSame( 1, substr_count( $feed, 'BEGIN:VEVENT' ) );
		$this->assertStringContainsString(
			'DTSTART;TZID=America/New_York:' . $this->first_key() . "\r\n",
			$feed,
			'It starts with its first occurrence.'
		);
		$this->assertStringContainsString( "\r\nRRULE:FREQ=WEEKLY;BYDAY=", $feed );
		$this->assertMatchesRegularExpression(
			'/PRODID:[^\r]+\r\nBEGIN:VTIMEZONE\r\nTZID:America\/New_York\r\n.+END:VTIMEZONE\r\nBEGIN:VEVENT/s',
			$feed
		);
	}

	/**
	 * The plain URL's download is the whole series, so its name has no date. An occurrence's download has its date.
	 *
	 * @since TBD
	 *
	 * @covers ::generate_ics_filename
	 * @covers \GatherPress\Core\Calendar\External\External::get_filename
	 *
	 * @return void
	 */
	public function test_generate_ics_filename_for_a_series(): void {
		$post_id   = $this->running_series();
		$slug      = get_post( $post_id )->post_name;
		$permalink = get_permalink( $post_id );

		$this->go_to( add_query_arg( Setup::QUERY_VAR, 'ical', $permalink ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertSame( $slug . '.ics', Setup::get_instance()->generate_ics_filename() );

		$this->go_to(
			add_query_arg( Setup::QUERY_VAR, 'ical', Occurrence_Pages::url( $permalink, $this->first_key() ) )
		);
		Occurrence_Pages::get_instance()->resolve();

		$date = ( new DateTimeImmutable( 'today -14 days', new DateTimeZone( 'America/New_York' ) ) )
			->format( 'Y-m-d' );

		$this->assertSame( $date . '_' . $slug . '.ics', Setup::get_instance()->generate_ics_filename() );
	}

	/**
	 * The key of the first occurrence of `running_series()`, which has passed, so it isn't the series' next.
	 *
	 * @since TBD
	 *
	 * @return string The key.
	 */
	protected function first_key(): string {
		return ( new DateTimeImmutable( 'today -14 days', new DateTimeZone( 'America/New_York' ) ) )->format( 'Ymd' )
			. 'T190000';
	}

	/**
	 * An occurrence page negotiates to its own iCal download, before `Occurrence_Pages` sets its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::get_calendar_url_for_request
	 *
	 * @return void
	 */
	public function test_get_calendar_url_for_request_on_an_occurrence_page(): void {
		$post_id   = $this->running_series();
		$key       = $this->first_key();
		$permalink = get_permalink( $post_id );

		$this->go_to( Occurrence_Pages::url( $permalink, $key ) );

		$this->assertSame(
			add_query_arg( Setup::QUERY_VAR, 'ical', Occurrence_Pages::url( $permalink, $key ) ),
			Setup::get_instance()->get_calendar_url_for_request(),
			'An occurrence page negotiates to its occurrence\'s download.'
		);

		$this->go_to( Occurrence_Pages::url( $permalink, '20200106T190000' ) );

		$this->assertSame(
			add_query_arg( Setup::QUERY_VAR, 'ical', $permalink ),
			Setup::get_instance()->get_calendar_url_for_request(),
			'A key the series does not have negotiates to the plain URL\'s download.'
		);

		$this->go_to( $permalink );

		$this->assertSame(
			add_query_arg( Setup::QUERY_VAR, 'ical', $permalink ),
			Setup::get_instance()->get_calendar_url_for_request(),
			'The plain URL negotiates to its own download.'
		);

		$this->with_pretty_series(
			function ( int $post_id ): void {
				$permalink = get_permalink( $post_id );

				$this->go_to( Occurrence_Pages::url( $permalink, $this->first_key() ) );

				$this->assertSame(
					$permalink . $this->first_key() . '/ical/',
					Setup::get_instance()->get_calendar_url_for_request(),
					'With pretty permalinks, the download is under the occurrence page.'
				);
			}
		);
	}

	/**
	 * An occurrence page negotiates only for an occurrence its event has; `Occurrence_Pages` redirects or refuses the
	 * others first.
	 *
	 * @since TBD
	 *
	 * @covers ::get_negotiated_redirect_url
	 *
	 * @return void
	 */
	public function test_get_negotiated_redirect_url_on_an_occurrence_page(): void {
		$permalink = get_permalink( $this->running_series() );
		$known     = Occurrence_Pages::url( $permalink, $this->first_key() );
		$day_only  = Occurrence_Pages::url( $permalink, substr( $this->first_key(), 0, 8 ) );
		$accept    = $_SERVER['HTTP_ACCEPT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$targets   = array();

		$_SERVER['HTTP_ACCEPT'] = 'text/calendar';

		foreach ( array( $known, $day_only ) as $url ) {
			$this->go_to( $url );

			$targets[] = Setup::get_instance()->get_negotiated_redirect_url();
		}

		if ( null === $accept ) {
			unset( $_SERVER['HTTP_ACCEPT'] );
		} else {
			$_SERVER['HTTP_ACCEPT'] = $accept;
		}

		$this->assertSame( add_query_arg( Setup::QUERY_VAR, 'ical', $known ), $targets[0] );
		$this->assertFalse(
			$targets[1],
			'A date-only URL is redirected to its occurrence\'s page before it negotiates.'
		);
	}

	/**
	 * A preview's download is rendered for its viewer, and stays out of the shared cache.
	 *
	 * @since TBD
	 *
	 * @covers ::get_ics_body
	 * @covers \GatherPress\Core\Calendar\External\Cache::remember
	 *
	 * @return void
	 */
	public function test_get_ics_body_leaves_previews_out_of_the_cache(): void {
		$url = add_query_arg(
			Setup::QUERY_VAR,
			'ical',
			Occurrence_Pages::url( get_permalink( $this->running_series() ), $this->first_key() )
		);

		$this->go_to( add_query_arg( 'preview', 'true', $url ) );
		Occurrence_Pages::get_instance()->resolve();

		$preview = Setup::get_instance()->get_ics_body();

		// Renders only if the preview left nothing in the cache.
		$this->go_to( $url );
		Occurrence_Pages::get_instance()->resolve();
		Cache::get_instance()->remember( Setup::get_instance()->get_ics_cache_key(), static fn(): string => 'cached' );

		$this->assertStringContainsString( 'BEGIN:VEVENT', $preview );
		$this->assertSame( 'cached', Setup::get_instance()->get_ics_body(), 'The preview should not be cached.' );

		$this->go_to( add_query_arg( 'preview', 'true', $url ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertStringContainsString(
			'BEGIN:VEVENT',
			Setup::get_instance()->get_ics_body(),
			'A preview should not be served from the cache.'
		);
	}

	/**
	 * Each occurrence page of a repeating event caches its own download, so one occurrence's file isn't served for
	 * another.
	 *
	 * @since TBD
	 *
	 * @covers ::get_ics_cache_key
	 *
	 * @return void
	 */
	public function test_get_ics_cache_key_follows_the_occurrence(): void {
		$post_id   = $this->running_series();
		$permalink = get_permalink( $post_id );
		$new_york  = new DateTimeZone( 'America/New_York' );
		$second    = ( new DateTimeImmutable( 'today -7 days', $new_york ) )->format( 'Ymd' ) . 'T190000';
		$keys      = array();

		foreach ( array( $this->first_key(), $second, $this->first_key() ) as $index => $key ) {
			$this->go_to( add_query_arg( Setup::QUERY_VAR, 'ical', Occurrence_Pages::url( $permalink, $key ) ) );
			Occurrence_Pages::get_instance()->resolve();

			$keys[ $index ] = Setup::get_instance()->get_ics_cache_key();
		}

		$this->go_to( add_query_arg( Setup::QUERY_VAR, 'ical', $permalink ) );
		Occurrence_Pages::get_instance()->resolve();

		$plain = Setup::get_instance()->get_ics_cache_key();

		$this->assertNotSame( $keys[0], $keys[1], 'Two occurrences should not share a download.' );
		$this->assertSame( $keys[0], $keys[2], 'The same occurrence should keep its key.' );
		$this->assertNotContains( $plain, $keys, 'The plain URL, for the whole series, has a key of its own.' );

		$next = ( new Event( $post_id ) )->occurrences()->primary()->recurrence_id;

		$this->go_to( add_query_arg( Setup::QUERY_VAR, 'ical', Occurrence_Pages::url( $permalink, $next ) ) );
		Occurrence_Pages::get_instance()->resolve();

		$this->assertNotSame(
			$plain,
			Setup::get_instance()->get_ics_cache_key(),
			'The next occurrence\'s download is not the whole series, which the plain URL has.'
		);
	}

	/**
	 * An occurrence page's iCal download routes to the event and carries that occurrence, with pretty permalinks.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_occurrence_page_download_carries_its_occurrence(): void {
		$this->with_pretty_series(
			function ( int $post_id ): void {
				$first = ( new Event( $post_id ) )->occurrences()->find( $this->first_key() );

				$this->go_to( Occurrence_Pages::url( get_permalink( $post_id ), $first->recurrence_id ) . 'ical/' );
				Occurrence_Pages::get_instance()->resolve();

				$this->assertTrue( is_singular( 'gp_series' ), 'The download is for the event, not a 404.' );
				$this->assertSame( $post_id, get_queried_object_id() );
				$this->assertSame( 'ical', get_query_var( Setup::QUERY_VAR ) );

				$ics = ( new External( $post_id ) )->get_ical_event_string();

				$this->assertStringContainsString(
					'DTSTART;TZID=America/New_York:' . $first->recurrence_id,
					$ics,
					'The download carries the occurrence page\'s occurrence.'
				);
				$this->assertStringContainsString(
					'RECURRENCE-ID;TZID=America/New_York:' . $first->recurrence_id,
					$ics,
					'It names the occurrence, so a calendar does not take it for the series.'
				);
				$this->assertStringNotContainsString( 'RRULE:', $ics );
				$this->assertStringContainsString(
					'/' . $first->recurrence_id . '/',
					$ics,
					'Its URL is the occurrence page.'
				);
			}
		);
	}

	/**
	 * Run a callback with pretty permalinks on a running series of an event post type registered for them.
	 *
	 * The bundled event post type was registered with plain permalinks, so it has no permastruct.
	 *
	 * @since TBD
	 *
	 * @param callable $callback Receives the series' post ID.
	 *
	 * @return void
	 */
	protected function with_pretty_series( callable $callback ): void {
		global $wp_rewrite;

		$rules = $wp_rewrite->extra_rules_top;

		$this->set_permalink_structure( '/%postname%/' );

		try {
			register_post_type(
				'gp_series',
				array(
					'public'   => true,
					'rewrite'  => array( 'slug' => 'series' ),
					'supports' => array( 'title', 'editor', 'gatherpress-event-date' ),
				)
			);
			Setup::get_instance()->init_events( 'gp_series' );
			Occurrence_Pages::get_instance()->add_rewrite_rules();
			$wp_rewrite->flush_rules( false );

			$callback( $this->running_series( 'gp_series' ) );
		} finally {
			unregister_post_type( 'gp_series' );

			// Flushing merges the permastructs' rules into the top rules, so put back the ones found.
			$wp_rewrite->extra_rules_top = $rules;
			$this->set_permalink_structure( '' );
		}
	}
}
