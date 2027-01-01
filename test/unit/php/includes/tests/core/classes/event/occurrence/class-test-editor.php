<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Editor.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Settings as Occurrence_Settings;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Core\Rsvp\Lock;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Settings;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionProperty;
use WP_Admin_Bar;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WPDieException;

/**
 * Class Test_Editor.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Editor
 */
class Test_Editor extends Base {

	/**
	 * The series' first occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST = '20990105T190000';

	/**
	 * Where the last redirect went.
	 *
	 * @since TBD
	 * @var string
	 */
	protected string $redirect = '';

	/**
	 * Start each test without an occurrence shown, and catch redirects.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Occurrence_Editor::get_instance(), 'shown', array() );
		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ) );
	}

	/**
	 * Leave no occurrence shown, and no preview cached, for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Occurrence_Editor::get_instance(), 'shown', array() );

		parent::tear_down();
	}

	/**
	 * Note where a redirect goes, and stop it from sending headers.
	 *
	 * @since TBD
	 *
	 * @param string $location The redirect's target.
	 *
	 * @return false So no header is sent.
	 */
	public function capture_redirect( string $location ): bool {
		$this->redirect = $location;

		return false;
	}

	/**
	 * A published event titled "Weekly Huddle", repeating every Monday at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param int  $author     The event's author.
	 * @param bool $is_all_day Whether its occurrences last all day.
	 *
	 * @return int The post ID.
	 */
	protected function series( int $author = 0, bool $is_all_day = false ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'    => Event::POST_TYPE,
				'post_status'  => 'draft',
				'post_title'   => 'Weekly Huddle',
				'post_content' => 'Series content.',
				'post_excerpt' => 'Series excerpt.',
				'post_author'  => $author,
			)
		);
		$rule    = array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
			'timezone'  => 'UTC',
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				$is_all_day
					? array_merge(
						$rule,
						array(
							'is_all_day' => true,
							'duration'   => 1440,
						)
					)
					: array_merge(
						$rule,
						array(
							'times'    => array( '19:00' ),
							'duration' => 60,
						)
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
	 * An occurrence's override.
	 *
	 * @since TBD
	 *
	 * @param int    $series        The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 * @param string $status        The override's status.
	 *
	 * @return int The override's post ID.
	 */
	protected function override(
		int $series,
		string $recurrence_id = self::FIRST,
		string $status = Occurrence_Overrides::STATUS
	): int {
		$override_id = Occurrence_Overrides::get_instance()->save( $series, $recurrence_id, $status );

		$this->assertIsInt( $override_id );

		return $override_id;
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
		$instance = Occurrence_Editor::get_instance();
		$type     = Occurrence_Overrides::POST_TYPE;
		$hooks    = array(
			array( 'action', 'admin_post_' . Occurrence_Editor::ACTION, 10, array( $instance, 'open' ) ),
			array( 'action', 'load-edit.php', 10, array( $instance, 'leave_list' ) ),
			array( 'action', 'admin_bar_menu', 81, array( $instance, 'admin_bar' ) ),
			array( 'filter', 'map_meta_cap', 10, array( $instance, 'map_meta_cap' ) ),
			array( 'action', 'rest_api_init', 10, array( $instance, 'register_rest_field' ) ),
			array( 'filter', "rest_prepare_{$type}", 10, array( $instance, 'prefill' ) ),
			array( 'filter', 'rest_prepare_autosave', 10, array( $instance, 'prefill' ) ),
			array( 'filter', "rest_{$type}_trashable", 10, '__return_false' ),
			array( 'filter', 'is_post_type_viewable', 10, array( $instance, 'viewable' ) ),
			array( 'filter', 'post_type_link', 10, array( $instance, 'occurrence_link' ) ),
			array( 'action', 'pre_get_posts', 10, array( $instance, 'keep_series_saved' ) ),
			array( 'filter', "rest_pre_insert_{$type}", 10, array( $instance, 'keep_changes' ) ),
			array( 'filter', "rest_pre_insert_{$type}", 11, array( $instance, 'complete_autosave' ) ),
			array( 'action', "rest_after_insert_{$type}", 10, array( $instance, 'keep_thumbnail_change' ) ),
			array( 'action', "rest_after_insert_{$type}", 10, array( $instance, 'keep_term_changes' ) ),
			array( 'action', 'init', 10, array( $instance, 'register_meta' ) ),
			array( 'action', 'enqueue_block_editor_assets', 10, array( $instance, 'hide_add_new' ) ),
		);

		$this->assert_hooks(
			array_map(
				static fn( array $hook ): array => array(
					'type'     => $hook[0],
					'name'     => $hook[1],
					'priority' => $hook[2],
					'callback' => $hook[3],
				),
				$hooks
			),
			$instance
		);
	}

	/**
	 * The link names the event and the occurrence, with a nonce for the action.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 *
	 * @return void
	 */
	public function test_link(): void {
		$link = Occurrence_Editor::link( 12, self::FIRST );

		wp_parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $args );

		$this->assertStringStartsWith( admin_url( 'admin-post.php' ), $link );
		$this->assertSame( Occurrence_Editor::ACTION, $args['action'] );
		$this->assertSame( '12', $args['post'] );
		$this->assertSame( self::FIRST, $args['occurrence'] );
		$this->assertSame( 1, wp_verify_nonce( $args['_wpnonce'], Occurrence_Editor::ACTION ) );
	}

	/**
	 * Opening an occurrence creates its override once and goes to its editor.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();

		$this->set_url_params(
			array(
				'post'       => (string) $series,
				'occurrence' => self::FIRST,
				'_wpnonce'   => wp_create_nonce( Occurrence_Editor::ACTION ),
			)
		);

		Occurrence_Editor::get_instance()->open();

		$override = Occurrence_Overrides::get_instance()->find( $series, self::FIRST );

		$this->assertNotNull( $override );
		$this->assertSame( Occurrence_Overrides::DRAFT, $override->post_status, 'A new override starts as a draft.' );
		$this->assertSame( get_edit_post_link( $override->ID, 'raw' ), $this->redirect );

		// So the next open has to redirect again.
		$this->redirect = '';
		Occurrence_Editor::get_instance()->open();

		$this->assertSame(
			get_edit_post_link( $override->ID, 'raw' ),
			$this->redirect,
			'The same override opens again.'
		);
	}

	/**
	 * The list of occurrences sends the editor's back button to the occurrence's event, and anything else to the
	 * events.
	 *
	 * @since TBD
	 *
	 * @covers ::leave_list
	 *
	 * @return void
	 */
	public function test_leave_list(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series      = $this->series();
		$override_id = $this->override( $series );
		$server      = $_SERVER;
		$events      = admin_url( 'edit.php?post_type=' . Event::POST_TYPE );
		$leave       = function ( string $referer ): string {
			$this->redirect          = '';
			$_SERVER['HTTP_REFERER'] = $referer;
			Occurrence_Editor::get_instance()->leave_list();

			return $this->redirect;
		};

		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?post_type=' . Occurrence_Overrides::POST_TYPE;

		try {
			$this->set_url_params( array( 'post_type' => Event::POST_TYPE ) );
			$editing = admin_url( 'post.php?post=' . $override_id . '&action=edit' );

			$this->assertSame( '', $leave( $editing ), 'Another list.' );

			$this->set_url_params( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );
			$this->assertSame(
				get_edit_post_link( $series, 'raw' ),
				$leave( $editing ),
				"From an occurrence's editor."
			);
			$this->assertSame(
				$events,
				$leave( admin_url( 'post.php?post=' . $series . '&action=edit' ) ),
				'From an event.'
			);
			$this->assertSame( $events, $leave( '' ), 'From nowhere.' );

			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertSame( $events, $leave( $editing ), 'Without the right to edit the event.' );
		} finally {
			$_SERVER = $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
	}

	/**
	 * Opening an occurrence needs a valid nonce.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_needs_a_nonce(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();

		$this->set_url_params(
			array(
				'post'       => (string) $series,
				'occurrence' => self::FIRST,
				'_wpnonce'   => 'nope',
			)
		);

		$this->expectException( WPDieException::class );

		Occurrence_Editor::get_instance()->open();
	}

	/**
	 * Opening an occurrence needs the right to edit the event.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_needs_the_right_to_edit_the_event(): void {
		$series = $this->series();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->set_url_params(
			array(
				'post'       => (string) $series,
				'occurrence' => self::FIRST,
				'_wpnonce'   => wp_create_nonce( Occurrence_Editor::ACTION ),
			)
		);

		try {
			Occurrence_Editor::get_instance()->open();
			$this->fail( 'A subscriber cannot open an occurrence.' );
		} catch ( WPDieException $exception ) {
			$this->assertNull( Occurrence_Overrides::get_instance()->find( $series, self::FIRST ) );
		}
	}

	/**
	 * Opening an occurrence the event doesn't have stops with the reason.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_an_occurrence_the_event_lacks(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();

		$this->set_url_params(
			array(
				'post'       => (string) $series,
				'occurrence' => '20990106T190000',
				'_wpnonce'   => wp_create_nonce( Occurrence_Editor::ACTION ),
			)
		);

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'The event has no such occurrence.' );

		Occurrence_Editor::get_instance()->open();
	}

	/**
	 * A stale link to an occurrence the schedule removed doesn't open its kept override.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_a_removed_occurrence_with_a_kept_override(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();
		$kept   = wp_insert_post(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => Occurrence_Overrides::STATUS,
				'post_parent' => $series,
				'post_name'   => '20990106t190000',
			)
		);

		$this->set_url_params(
			array(
				'post'       => (string) $series,
				'occurrence' => '20990106T190000',
				'_wpnonce'   => wp_create_nonce( Occurrence_Editor::ACTION ),
			)
		);

		try {
			Occurrence_Editor::get_instance()->open();
			$this->fail( 'Failed to assert the removed occurrence is refused.' );
		} catch ( WPDieException $exception ) {
			$this->assertSame( 'The event has no such occurrence.', $exception->getMessage() );
		}

		$this->assertSame( '', (string) $this->redirect, 'Nothing opens.' );
		$this->assertSame(
			$kept,
			Occurrence_Overrides::get_instance()->find( $series, '20990106T190000' )->ID,
			'Kept.'
		);
	}

	/**
	 * The admin bar links to the occurrence's editor on an occurrence's page, for someone who can edit the event.
	 *
	 * @since TBD
	 *
	 * @covers ::admin_bar
	 *
	 * @return void
	 */
	public function test_admin_bar(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

		$series = $this->series();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->go_to( get_permalink( $series ) );
		Occurrence_Pages::get_instance()->resolve();

		$admin_bar = new WP_Admin_Bar();
		Occurrence_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull( $admin_bar->get_node( 'gatherpress-edit-occurrence' ), 'Not on the plain URL.' );

		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, self::FIRST, get_permalink( $series ) ) );
		Occurrence_Pages::get_instance()->resolve();

		Occurrence_Editor::get_instance()->admin_bar( $admin_bar );

		$node = $admin_bar->get_node( 'gatherpress-edit-occurrence' );

		$this->assertNotNull( $node );
		$this->assertSame( 'Edit Occurrence', $node->title );
		$this->assertSame( Occurrence_Editor::link( $series, self::FIRST ), $node->href );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$admin_bar = new WP_Admin_Bar();
		Occurrence_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull(
			$admin_bar->get_node( 'gatherpress-edit-occurrence' ),
			'Not for someone who cannot edit the event.'
		);

		$this->go_to( home_url( '/' ) );

		$admin_bar = new WP_Admin_Bar();
		Occurrence_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull( $admin_bar->get_node( 'gatherpress-edit-occurrence' ), 'Not off an event.' );
	}

	/**
	 * Whoever can edit an event can edit, view and remove its occurrences' overrides.
	 *
	 * @since TBD
	 *
	 * @covers ::map_meta_cap
	 *
	 * @return void
	 */
	public function test_map_meta_cap(): void {
		$author      = $this->factory()->user->create( array( 'role' => 'author' ) );
		$other       = $this->factory()->user->create( array( 'role' => 'author' ) );
		$editor      = $this->factory()->user->create( array( 'role' => 'editor' ) );
		$subscriber  = $this->factory()->user->create( array( 'role' => 'subscriber' ) );
		$series      = $this->series( $author );
		$override_id = $this->override( $series );

		$this->assertTrue( user_can( $author, 'edit_post', $override_id ) );
		$this->assertTrue( user_can( $author, 'delete_post', $override_id ) );
		$this->assertTrue( user_can( $author, 'read_post', $override_id ) );
		$this->assertTrue( user_can( $editor, 'read_post', $override_id ) );
		$this->assertFalse( user_can( $other, 'edit_post', $override_id ), 'Another author cannot edit the event.' );
		$this->assertFalse( user_can( $other, 'delete_post', $override_id ) );
		$this->assertTrue( user_can( $subscriber, 'read_post', $series ), 'Anyone logged in reads a published event.' );
		$this->assertFalse(
			user_can( $subscriber, 'read_post', $override_id ),
			'Reading the event is not enough to read its override.'
		);
		$this->assertFalse( user_can( $other, 'read_post', $override_id ) );

		$instance = Occurrence_Editor::get_instance();

		$this->assertSame(
			array( 'edit_posts' ),
			$instance->map_meta_cap( array( 'edit_posts' ), 'edit_posts', $author, array() ),
			'A capability that is not about one post is left alone.'
		);
		$this->assertSame(
			array( 'custom' ),
			$instance->map_meta_cap( array( 'custom' ), 'edit_post', $author, array( $series ) ),
			'The event itself is left alone.'
		);

		$orphan = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );

		$this->assertSame(
			array( 'custom' ),
			$instance->map_meta_cap( array( 'custom' ), 'edit_post', $author, array( $orphan ) ),
			'An override without an event is left alone.'
		);
	}

	/**
	 * A check naming no override takes the right to edit an event post type's posts.
	 *
	 * @since TBD
	 *
	 * @covers ::event_type_caps
	 *
	 * @return void
	 */
	public function test_event_type_caps(): void {
		$author     = $this->factory()->user->create( array( 'role' => 'author' ) );
		$subscriber = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		foreach ( array( $author, $subscriber ) as $user_id ) {
			$this->assertSame(
				array( 'edit_posts' ),
				Utility::invoke_hidden_method(
					Occurrence_Editor::get_instance(),
					'event_type_caps',
					array( 'edit_posts', $user_id, array( 'custom' ) )
				)
			);
		}

		$type_caps = get_post_type_object( Occurrence_Overrides::POST_TYPE )->cap;

		$this->assertTrue( user_can( $author, $type_caps->edit_posts ) );
		$this->assertFalse( user_can( $subscriber, $type_caps->edit_posts ) );
		$this->assertFalse( user_can( $author, $type_caps->edit_others_posts ) );
	}

	/**
	 * A post type that declares event support but isn't registered is skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::event_type_caps
	 *
	 * @return void
	 */
	public function test_event_type_caps_skips_unregistered_post_types(): void {
		$subscriber = $this->factory()->user->create( array( 'role' => 'subscriber' ) );

		add_post_type_support( 'unregistered_event', Event::SUPPORT );

		$caps = Utility::invoke_hidden_method(
			Occurrence_Editor::get_instance(),
			'event_type_caps',
			array( 'edit_posts', $subscriber, array( 'custom' ) )
		);

		remove_post_type_support( 'unregistered_event', Event::SUPPORT );

		$this->assertSame( array( 'edit_posts' ), $caps );
	}

	/**
	 * Core's terms endpoints list an override's venue and topics only for whoever can edit its event.
	 *
	 * A draft override's terms aren't public yet, and neither are those of an
	 * occurrence of a password-protected event, whose override has no password.
	 *
	 * @since TBD
	 *
	 * @covers ::map_meta_cap
	 *
	 * @dataProvider data_override_terms_endpoints
	 *
	 * @param string $status   The override's status.
	 * @param string $password The event's password, if any.
	 *
	 * @return void
	 */
	public function test_terms_endpoints_need_the_right_to_edit_the_event( string $status, string $password ): void {
		$author      = $this->factory()->user->create( array( 'role' => 'author' ) );
		$series      = $this->series( $author );
		$override_id = $this->override( $series, self::FIRST, $status );
		$hall        = wp_insert_term( 'Secret Hall', Venue::TAXONOMY, array( 'slug' => '_secret-hall' ) );
		$topic       = wp_insert_term( 'Secret Topic', Topic::TAXONOMY );
		$terms       = array(
			Venue::TAXONOMY => $hall['term_id'],
			Topic::TAXONOMY => $topic['term_id'],
		);

		Occurrence_Overrides::get_instance()->register_taxonomies();
		rest_get_server();
		// rest_api_init only fires for the first server a run creates.
		Venue_Setup::get_instance()->register_password_protected_venue_rest_hooks();
		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => $password,
			)
		);

		foreach ( $terms as $taxonomy => $term_id ) {
			wp_set_object_terms( $override_id, array( $term_id ), $taxonomy );
		}

		$get = static function ( string $taxonomy ) use ( $override_id ): WP_REST_Response {
			$rest_base = get_taxonomy( $taxonomy )->rest_base;
			$request   = new WP_REST_Request(
				'GET',
				'/wp/v2/' . ( is_string( $rest_base ) && '' !== $rest_base ? $rest_base : $taxonomy )
			);

			$request->set_query_params( array( 'post' => $override_id ) );

			return rest_do_request( $request );
		};

		foreach ( $terms as $taxonomy => $term_id ) {
			wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

			$response = $get( $taxonomy );

			$this->assertSame( 403, $response->get_status(), $taxonomy . ' is refused to a Subscriber.' );
			$this->assertStringNotContainsString(
				'Secret',
				(string) wp_json_encode( $response->get_data() ),
				$taxonomy . ' names no term to a Subscriber.'
			);

			wp_set_current_user( 0 );

			$this->assertSame( 401, $get( $taxonomy )->get_status(), $taxonomy . ' is refused when logged out.' );

			wp_set_current_user( $author );

			$this->assertSame(
				array( $term_id ),
				wp_list_pluck( (array) $get( $taxonomy )->get_data(), 'id' ),
				$taxonomy . ' is listed for the event\'s author.'
			);
		}
	}

	/**
	 * Overrides whose terms the public shouldn't read.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{string, string}> The override's status and the event's password.
	 */
	public function data_override_terms_endpoints(): array {
		return array(
			'a draft override'                 => array( Occurrence_Overrides::DRAFT, '' ),
			'an override of a protected event' => array( Occurrence_Overrides::STATUS, 'secret' ),
		);
	}

	/**
	 * The REST field is registered on overrides for the edit context.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rest_field
	 *
	 * @return void
	 */
	public function test_register_rest_field(): void {
		global $wp_rest_additional_fields;

		Occurrence_Editor::get_instance()->register_rest_field();

		$field = $wp_rest_additional_fields[ Occurrence_Overrides::POST_TYPE ][ Occurrence_Editor::REST_FIELD ] ?? null;

		$this->assertIsArray( $field );
		$this->assertSame( array( Occurrence_Editor::get_instance(), 'describe' ), $field['get_callback'] );
		$this->assertSame( array( 'edit' ), $field['schema']['context'] );
		$this->assertTrue( $field['schema']['readonly'] );
	}

	/**
	 * An override describes its occurrence and event, with the event's title as saved.
	 *
	 * @since TBD
	 *
	 * @covers ::describe
	 *
	 * @return void
	 */
	public function test_describe(): void {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );

		$series      = $this->series();
		$override_id = $this->override( $series );

		update_post_meta( $series, Occurrence_Editor::THUMBNAIL_KEY, 42 );

		$described  = Occurrence_Editor::get_instance()->describe( array( 'id' => $override_id ) );
		$occurrence = ( new Event( $series ) )->occurrences()->find( self::FIRST );
		$date       = Current_Occurrence::from_occurrence( $occurrence );

		$this->assertSame(
			array(
				'id'             => $series,
				'post_type'      => Event::POST_TYPE,
				'title'          => 'Weekly Huddle',
				'singular_name'  => 'Event',
				'status'         => 'scheduled',
				'featured_media' => 42,
				'edit_link'      => (string) get_edit_post_link( $series, 'raw' ),
				'recurrence_id'  => self::FIRST,
				'date'           => '2099-01-05 19:00',
				'url'            => Occurrence_Pages::url( (string) get_permalink( $series ), self::FIRST ),
				'occurrence'     => array(
					'recurrence_id' => self::FIRST,
					'start'         => $date['datetime_start'],
					'end'           => $date['datetime_end'],
					'is_all_day'    => false,
					'timezone'      => $date['timezone'],
				),
				'scheduled'      => array(
					'start'   => $date['datetime_start'],
					'end'     => $date['datetime_end'],
					'date'    => '2099-01-05 19:00',
					'seconds' => 3600,
				),
				'notifies'       => true,
			),
			$described
		);

		wp_update_post(
			array(
				'ID'            => $series,
				'post_title'    => "Tom & Jerry's Night",
				'post_password' => 'secret',
			)
		);

		$this->assertSame(
			get_post( $series )->post_title,
			Occurrence_Editor::get_instance()->describe( array( 'id' => $override_id ) )['title'],
			'Failed to assert the title is sent as saved, without "Protected:" or curly quotes.'
		);

		$labels                = get_post_type_object( Event::POST_TYPE )->labels;
		$singular              = $labels->singular_name;
		$labels->singular_name = 'Happening';

		try {
			$this->assertSame(
				'Happening',
				Occurrence_Editor::get_instance()->describe( array( 'id' => $override_id ) )['singular_name'],
				'Failed to assert the occurrence names its event\'s post type as the site calls it.'
			);
		} finally {
			$labels->singular_name = $singular;
		}

		$all_day = $this->series( 0, true );
		$day_id  = $this->override( $all_day, '20990105' );

		$day = Occurrence_Editor::get_instance()->describe( array( 'id' => $day_id ) );

		$this->assertSame( '2099-01-05', $day['date'], 'An all-day occurrence shows without a time.' );
		$this->assertTrue( $day['occurrence']['is_all_day'] );

		// As a schedule change renames an override, which no other save can.
		Utility::set_and_get_hidden_property( Occurrence_Overrides::get_instance(), 'carrying', true );
		wp_update_post(
			array(
				'ID'        => $override_id,
				'post_name' => '20990106t190000',
			)
		);
		Utility::set_and_get_hidden_property( Occurrence_Overrides::get_instance(), 'carrying', false );
		$this->assertNull(
			Occurrence_Editor::get_instance()->describe( array( 'id' => $override_id ) ),
			'Null when the event no longer has the occurrence.'
		);
		$this->assertNull( Occurrence_Editor::get_instance()->describe( array() ), 'Null without an override.' );

		$orphan = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );

		$this->assertNull(
			Occurrence_Editor::get_instance()->describe( array( 'id' => $orphan ) ),
			'Null for an override without an event.'
		);
	}

	/**
	 * The event editor's occurrence search offers a repeating event's next occurrences, or those matching a search.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Rest_Api::occurrences_route
	 * @covers ::occurrences
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_occurrences(): void {
		$author = $this->factory()->user->create( array( 'role' => 'author' ) );
		$series = $this->series( $author );

		$this->override( $series, '20990112T190000' );
		$this->override( $series, '20990119T190000', Occurrence_Overrides::DRAFT );
		wp_set_current_user( $author );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( Occurrence_Editor::LIMIT, $data['occurrences'], 'Without a search, the next occurrences.' );
		$this->assertSame(
			array(
				'recurrence_id' => self::FIRST,
				'date'          => 'January 5, 2099 7:00 pm',
				'url'           => Occurrence_Pages::url( (string) get_permalink( $series ), self::FIRST ),
				'edit_link'     => Occurrence_Editor::link( $series, self::FIRST ),
				'override'      => null,
				'status_label'  => null,
			),
			$data['occurrences'][0]
		);
		$this->assertSame(
			'publish',
			$data['occurrences'][1]['override'],
			'The second occurrence has published changes.'
		);
		$this->assertSame( 'draft', $data['occurrences'][2]['override'], 'The third has a draft.' );

		$request->set_param( 'search', ' FEBRUARY 2' );

		$this->assertSame(
			array( '20990202T190000', '20990223T190000', '21000222T190000' ),
			array_slice(
				array_column( rest_do_request( $request )->get_data()['occurrences'], 'recurrence_id' ),
				0,
				3
			),
			'A search matches anywhere in the occurrence, ignoring case, in occurrence order.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'Only for someone who can edit the event.' );
	}

	/**
	 * A search finds occurrences past the first page of occurrences a range returns, up to the pages it reads.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_occurrences_searches_later_pages(): void {
		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );
		$request->set_param( 'search', 'March 3, 2103' );

		$this->assertSame(
			array( '21030303T190000' ),
			array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			),
			'The first page of occurrences ends in 2101.'
		);

		$request->set_param( 'search', '2103' );

		$this->assertCount(
			Occurrence_Editor::LIMIT,
			Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences']
		);

		// Four times a day passes 10,000 occurrences in 2105.
		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '09:00', '12:00', '15:00', '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$request->set_param( 'search', 'March 3, 2107' );

		$this->assertSame(
			array( '21070303T090000', '21070303T120000', '21070303T150000', '21070303T190000' ),
			array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			),
			'A search reaches the end of the ten years for an occurrence with several times a day.'
		);
	}

	/**
	 * A search keeps both occurrences that start at the same moment where a page of occurrences ends.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_occurrences_keeps_occurrences_tied_at_a_page_end(): void {
		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// With the weekday first, a search for the day's date and time isn't read as a day.
		update_option( 'date_format', 'D, F j, Y' );
		update_option( 'time_format', 'g:i a' );
		// The first rule's 1,000th occurrence and the second rule's first both start at 23:00 UTC on October 1, 2101.
		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'ends_on'   => '2101-10-01',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '23:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
				array(
					'starts_on' => '2101-10-02',
					'ends_on'   => '2101-10-04',
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '01:00' ),
					'timezone'  => 'Africa/Johannesburg',
					'duration'  => 60,
				),
			)
		);

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );
		$ids = static function ( string $search ) use ( $request ): array {
			$request->set_param( 'search', $search );

			return array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			);
		};

		$this->assertSame(
			array( '21011001T230000' ),
			$ids( 'October 1, 2101 11:00 pm' ),
			"Failed to assert the first rule's last occurrence."
		);
		$this->assertSame(
			array( '21011002T010000', '21011003T010000', '21011004T010000' ),
			$ids( '1:00 am' ),
			"Failed to assert the second rule's occurrences, once each."
		);
	}

	/**
	 * A search naming a day reads from that day, so it finds the day's dates however many come before.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::upcoming_matches
	 * @covers ::searched_day
	 * @covers ::ascii_dashes
	 *
	 * @return void
	 */
	public function test_occurrences_reads_from_a_searched_day(): void {
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );

		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hourly = static fn( string $minute ): array => array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=DAILY',
			'times'     => array_map(
				static fn( int $hour ): string => sprintf( '%02d:%s', $hour, $minute ),
				range( 0, 23 )
			),
			'timezone'  => 'UTC',
			'duration'  => 15,
		);

		// Two rules at their most pass the pages a search reads in 2104.
		( new Event( $series ) )->rules()->replace( array( $hourly( '00' ), $hourly( '30' ) ) );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );
		$request->set_param( 'search', 'March 3, 2107' );

		$found = array_column(
			Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
			'recurrence_id'
		);

		$this->assertCount( Occurrence_Editor::LIMIT, $found );
		$this->assertSame( '21070303T000000', $found[0], 'Failed to assert the search starts at the day it names.' );
		$this->assertSame(
			array( '21070303' ),
			array_unique( array_map( static fn( string $id ): string => substr( $id, 0, 8 ), $found ) ),
			'Failed to assert every occurrence found is on the day searched.'
		);

		$request->set_param( 'search', 'March 3, 2107 9:30 pm' );

		$this->assertSame(
			array( '21070303T213000' ),
			array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			),
			'Failed to assert a search with a time reads from its day.'
		);

		// Dashes of any kind, as the combobox matches them.
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$request->set_param( 'search', "2107\u{2013}03\u{2013}04 01:30" );

		$this->assertSame(
			array( '21070304T013000' ),
			array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			),
			'Failed to assert a search with en dashes reads from its day.'
		);

		update_option( 'time_format', 'g:i a' );

		// A day-first site reads the search the same way, so 04/03 is the fourth of March.
		update_option( 'date_format', 'd/m/Y' );
		$request->set_param( 'search', '04/03/2107 1:30 am' );

		$this->assertSame(
			array( '21070304T013000' ),
			array_column(
				Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			)
		);
	}

	/**
	 * A search naming a day in the site's language reads from that day too.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::searched_day
	 * @covers ::in_english
	 *
	 * @return void
	 */
	public function test_occurrences_reads_from_a_searched_day_in_the_site_language(): void {
		global $wp_locale;

		$english = $wp_locale;
		$french  = clone $wp_locale;

		$french->month          = array_combine(
			array_keys( $english->month ),
			array(
				'janvier',
				'février',
				'mars',
				'avril',
				'mai',
				'juin',
				'juillet',
				'août',
				'septembre',
				'octobre',
				'novembre',
				'décembre',
			)
		);
		$french->month_genitive = $french->month;
		$french->month_abbrev   = array_combine(
			$french->month,
			array( 'Jan', 'Fév', 'Mar', 'Avr', 'Mai', 'Juin', 'Juil', 'Août', 'Sep', 'Oct', 'Nov', 'Déc' )
		);
		$french->weekday        = array( 'dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi' );
		$french->weekday_abbrev = array_combine(
			$french->weekday,
			array( 'dim', 'lun', 'mar', 'mer', 'jeu', 'ven', 'sam' )
		);

		update_option( 'date_format', 'l j F Y' );
		update_option( 'time_format', 'G \\h i' );

		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$hourly = static fn( string $minute ): array => array(
			'starts_on' => '2099-01-05',
			'rrule'     => 'FREQ=DAILY',
			'times'     => array_map(
				static fn( int $hour ): string => sprintf( '%02d:%s', $hour, $minute ),
				range( 0, 23 )
			),
			'timezone'  => 'UTC',
			'duration'  => 15,
		);

		( new Event( $series ) )->rules()->replace( array( $hourly( '00' ), $hourly( '30' ) ) );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );

		$wp_locale = $french; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$request->set_param( 'search', 'Jeudi 3 février 2107 21 h 30' );

			$found = Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'];

			$this->assertSame( array( '21070203T213000' ), array_column( $found, 'recurrence_id' ) );
			$this->assertSame(
				'jeudi 3 février 2107 21 h 30',
				$found[0]['date'],
				'Failed to assert the occurrence shows in French.'
			);

			$request->set_param( 'search', 'jeudi 3 fevrier 2107 21 h 30' );

			$this->assertSame(
				array( '21070203T213000' ),
				array_column(
					Occurrence_Editor::get_instance()->occurrences( $request )->get_data()['occurrences'],
					'recurrence_id'
				),
				'Failed to assert a search without accents reads from its day.'
			);
		} finally {
			$wp_locale = $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * An occurrence search reads enough pages for a rule at its most occurrences to reach the end of the ten years.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_search_pages_cover_a_rule_at_its_most(): void {
		$most = Rule::MAX_TIMES * 366 * 10;

		$this->assertGreaterThanOrEqual( $most, Occurrence_Editor::SEARCH_PAGES * Occurrences::MAX_OCCURRENCES );
	}

	/**
	 * A series with few occurrences left offers those, and an event that doesn't repeat, or has ended, offers none.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_occurrences_ends(): void {
		$series = $this->series();

		( new Event( $series ) )->rules()->stop( '2099-01-19' );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/occurrences' );
		$request->set_param( 'post_id', $series );
		$data = Occurrence_Editor::get_instance()->occurrences( $request )->get_data();

		$this->assertCount( 2, $data['occurrences'] );

		$none    = array( 'occurrences' => array() );
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$request->set_param( 'post_id', $one_off );

		$this->assertSame(
			$none,
			Occurrence_Editor::get_instance()->occurrences( $request )->get_data(),
			'A one-off has no occurrences to list.'
		);

		$ended = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $ended ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-01-27',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$request->set_param( 'post_id', $ended );

		$this->assertSame(
			$none,
			Occurrence_Editor::get_instance()->occurrences( $request )->get_data(),
			'A series that has ended has none.'
		);
	}

	/**
	 * An occurrence shows in the site's formats, without a time when it lasts all day.
	 *
	 * @since TBD
	 *
	 * @covers ::label
	 *
	 * @return void
	 */
	public function test_label(): void {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );

		$timed   = ( new Event( $this->series() ) )->occurrences()->find( self::FIRST );
		$all_day = ( new Event( $this->series( 0, true ) ) )->occurrences()->find( '20990105' );

		$instance = Occurrence_Editor::get_instance();

		$this->assertSame( '2099-01-05 19:00', Utility::invoke_hidden_method( $instance, 'label', array( $timed ) ) );
		$this->assertSame( '2099-01-05', Utility::invoke_hidden_method( $instance, 'label', array( $all_day ) ) );
	}

	/**
	 * Text is compared without accents, case or the kind of dash, as the editor's combobox compares it.
	 *
	 * @since TBD
	 *
	 * @covers ::normalize
	 * @covers ::ascii_dashes
	 *
	 * @return void
	 */
	public function test_normalize(): void {
		$instance = Occurrence_Editor::get_instance();

		$this->assertSame(
			'janvier 5 - 7',
			Utility::invoke_hidden_method( $instance, 'normalize', array( ' Janvier 5 – 7 ' ) )
		);
		$this->assertSame( 'cafe', Utility::invoke_hidden_method( $instance, 'normalize', array( 'Café' ) ) );
	}


	/**
	 * The editor starts from the occurrence's own values, and the event's where it has none.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 *
	 * @return void
	 */
	public function test_prefill(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$request     = new WP_REST_Request( 'GET', '/wp/v2/' . Occurrence_Overrides::POST_TYPE );
		$data        = array(
			'status'         => 'inherit',
			'title'          => array( 'raw' => '' ),
			'content'        => array( 'raw' => '' ),
			'excerpt'        => array( 'raw' => 'Own excerpt.' ),
			'featured_media' => 0,
		);

		update_post_meta( $series, Occurrence_Editor::THUMBNAIL_KEY, 42 );

		$request->set_param( 'context', 'view' );
		$this->assertSame(
			$data,
			$instance->prefill( new WP_REST_Response( $data ), get_post( $override_id ), $request )->get_data(),
			'The view context is left alone.'
		);

		$request->set_param( 'context', 'edit' );
		$this->assertSame(
			array(
				'status'         => 'publish',
				'title'          => array( 'raw' => 'Weekly Huddle' ),
				'content'        => array( 'raw' => 'Series content.' ),
				'excerpt'        => array( 'raw' => 'Own excerpt.' ),
				'featured_media' => 42,
			),
			$instance->prefill( new WP_REST_Response( $data ), get_post( $override_id ), $request )->get_data()
		);

		$draft = $this->override( $series, '20990112T190000', Occurrence_Overrides::DRAFT );

		$this->assertSame(
			'draft',
			$instance->prefill( new WP_REST_Response( $data ), get_post( $draft ), $request )->get_data()['status'],
			'A draft reads as one.'
		);

		$own = array_merge( $data, array( 'featured_media' => 7 ) );

		$kept = $instance->prefill( new WP_REST_Response( $own ), get_post( $override_id ), $request )->get_data();

		$this->assertSame( 7, $kept['featured_media'], "The occurrence's own image is kept." );

		$removed = array_merge( $data, array( 'featured_media' => -1 ) );

		$this->assertSame(
			0,
			$instance->prefill( new WP_REST_Response( $removed ), get_post( $override_id ), $request )
				->get_data()['featured_media'],
			'A removed image stays removed.'
		);

		$request->set_param( 'context', 'view' );
		$this->assertSame(
			0,
			$instance->prefill( new WP_REST_Response( $removed ), get_post( $override_id ), $request )
				->get_data()['featured_media'],
			'How a removed image is stored is not shown in the view context.'
		);

		$request->set_param( 'context', 'edit' );
		$this->assertArrayNotHasKey(
			'featured_media',
			$instance->prefill(
				new WP_REST_Response( array( 'status' => 'inherit' ) ),
				get_post( $override_id ),
				$request
			)->get_data(),
			'An image the request left out is not added.'
		);

		$orphan = get_post( $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) ) );

		$this->assertSame(
			$data,
			$instance->prefill( new WP_REST_Response( $data ), $orphan, $request )->get_data(),
			'An override without an event is left alone.'
		);
	}

	/**
	 * An occurrence can set the event's RSVP settings and online link for itself, with no defaults of its own.
	 *
	 * @since TBD
	 *
	 * @covers ::register_meta
	 *
	 * @return void
	 */
	public function test_register_meta(): void {
		Occurrence_Editor::get_instance()->register_meta();

		$registered = get_registered_meta_keys( 'post', Occurrence_Overrides::POST_TYPE );

		foreach ( array_keys( Meta::get_instance()->get_occurrence_meta() ) as $meta_key ) {
			$this->assertArrayHasKey( $meta_key, $registered );
			$this->assertTrue( $registered[ $meta_key ]['show_in_rest'], $meta_key );
			$this->assertFalse( metadata_exists( 'post', $this->factory()->post->create(), $meta_key ), $meta_key );
		}

		$this->assertArrayNotHasKey( 'default', $registered['gatherpress_capacity'] );
	}

	/**
	 * An occurrence's editor starts from the event's RSVP settings, online link and terms where the occurrence sets
	 * none.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::series_meta
	 * @covers ::taxonomies_of
	 * @covers ::term_ids
	 *
	 * @return void
	 */
	public function test_prefill_meta_and_terms(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$request     = new WP_REST_Request( 'GET', '/wp/v2/' . Occurrence_Overrides::POST_TYPE );
		$hall        = wp_insert_term( 'Hall', Venue::TAXONOMY, array( 'slug' => '_hall' ) );
		$park        = wp_insert_term( 'Park', Venue::TAXONOMY, array( 'slug' => '_park' ) );
		$rest_base   = get_taxonomy( Venue::TAXONOMY )->rest_base;
		$field       = is_string( $rest_base ) && '' !== $rest_base ? $rest_base : Venue::TAXONOMY;
		$data        = array(
			'meta'          => array( 'gatherpress_capacity' => 0 ),
			$field          => array(),
			Topic::TAXONOMY => array(),
		);

		Occurrence_Overrides::get_instance()->register_taxonomies();
		$instance->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 25 );
		update_post_meta( $series, 'gatherpress_online_event_link', 'https://example.org/live' );
		update_post_meta( $series, 'gatherpress_enable_anonymous_rsvp', '1' );
		wp_set_object_terms( $series, array( $hall['term_id'] ), Venue::TAXONOMY );
		$request->set_param( 'context', 'edit' );

		$filled = $instance->prefill( new WP_REST_Response( $data ), get_post( $override_id ), $request )->get_data();

		$this->assertSame( 25, $filled['meta']['gatherpress_capacity'] );
		$this->assertSame( 'https://example.org/live', $filled['meta']['gatherpress_online_event_link'] );
		$this->assertTrue( $filled['meta']['gatherpress_enable_anonymous_rsvp'] );
		$this->assertSame( array( $hall['term_id'] ), $filled[ $field ] );
		$this->assertSame( array(), $filled[ Topic::TAXONOMY ], 'The event has no topics either.' );

		update_post_meta( $override_id, 'gatherpress_capacity', 10 );
		wp_set_object_terms( $override_id, array( $park['term_id'] ), Venue::TAXONOMY );

		$own = $instance->prefill(
			new WP_REST_Response( array_merge( $data, array( $field => array( $park['term_id'] ) ) ) ),
			get_post( $override_id ),
			$request
		)->get_data();

		$this->assertSame(
			0,
			$own['meta']['gatherpress_capacity'],
			"The occurrence's own value, as the REST API sent it, is kept."
		);
		$this->assertSame( array( $park['term_id'] ), $own[ $field ], "The occurrence's own venue is kept." );
	}

	/**
	 * Saving an occurrence marks the RSVP settings and online link set to the event's, whose writes then delete the
	 * occurrence's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_update
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::locked_meta_write
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::reset_meta
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::series_meta
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::typed
	 *
	 * @return void
	 */
	public function test_keep_meta_changes(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );
		$prepared    = (object) array( 'ID' => $override_id );
		$meta        = array(
			'gatherpress_capacity'          => 25,
			'gatherpress_guest_limit'       => 3,
			'gatherpress_online_event_link' => 'https://example.com/live',
			'gatherpress_enable_open_rsvp'  => array( 'not', 'a', 'string' ),
			'unrelated'                     => 'x',
		);

		update_post_meta( $series, 'gatherpress_capacity', 25 );
		update_post_meta( $series, 'gatherpress_online_event_link', $meta['gatherpress_online_event_link'] );
		update_post_meta( $override_id, 'gatherpress_capacity', '10' );
		update_post_meta( $override_id, 'gatherpress_online_event_link', $meta['gatherpress_online_event_link'] );
		$request->set_param( 'meta', $meta );

		$this->assertSame( $prepared, Occurrence_Settings::get_instance()->keep_meta_changes( $prepared, $request ) );
		$this->assertSame( $meta, $request['meta'], 'Failed to assert every value is left to save.' );
		$this->assertSame(
			'10',
			get_post_meta( $override_id, 'gatherpress_capacity', true ),
			'Failed to assert nothing is deleted before the save writes.'
		);
		$this->assertFalse(
			metadata_exists( 'post', $override_id, 'gatherpress_online_event_link' ),
			"Failed to assert a stored value the save won't write again goes now."
		);

		$this->assertTrue( update_post_meta( $override_id, 'gatherpress_capacity', 25 ) );
		$this->assertFalse(
			metadata_exists( 'post', $override_id, 'gatherpress_capacity' ),
			"Failed to assert the write removes the occurrence's capacity."
		);

		update_post_meta( $override_id, 'gatherpress_capacity', 25 );
		$this->assertSame( '25', get_post_meta( $override_id, 'gatherpress_capacity', true ), 'Marked once only.' );

		$orphan  = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );
		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $orphan );

		$request->set_param( 'meta', array( 'gatherpress_capacity' => 0 ) );
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $orphan ), $request );
		update_post_meta( $orphan, 'gatherpress_capacity', 0 );
		$this->assertTrue( metadata_exists( 'post', $orphan, 'gatherpress_capacity' ), 'No event.' );

		$request = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );
		Occurrence_Settings::get_instance()->keep_meta_changes( $prepared, $request );
		$this->assertNull( $request['meta'], 'A save without meta is left alone.' );
	}

	/**
	 * A save an earlier filter refused, such as a scheduled one, leaves the occurrence's settings alone.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 * @covers ::keep_changes
	 * @covers ::refused_status
	 *
	 * @return void
	 */
	public function test_refused_save_keeps_the_occurrence_settings(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series      = $this->series();
		$override_id = $this->override( $series );
		$link        = 'https://example.com/live';
		$error       = new WP_Error( 'gatherpress_occurrence_status', 'Refused.' );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		update_post_meta( $series, 'gatherpress_online_event_link', $link );
		update_post_meta( $override_id, 'gatherpress_online_event_link', $link );
		$request->set_param( 'meta', array( 'gatherpress_online_event_link' => $link ) );

		$this->assertSame( $error, Occurrence_Settings::get_instance()->keep_meta_changes( $error, $request ) );
		$this->assertTrue(
			metadata_exists( 'post', $override_id, 'gatherpress_online_event_link' ),
			'Nothing is deleted.'
		);

		$request->set_param( 'status', 'future' );
		$request->set_param( 'occurrence', '2099-01-01T00:00:00' );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_occurrence_status', $response->as_error()->get_error_code() );
		$this->assertTrue(
			metadata_exists( 'post', $override_id, 'gatherpress_online_event_link' ),
			'A scheduled save through REST deletes nothing.'
		);
		$this->assertSame(
			Occurrence_Overrides::STATUS,
			get_post( $override_id )->post_status,
			'The occurrence keeps its status.'
		);
	}

	/**
	 * A save that fails before a marked write, or whose delete fails, leaves the occurrence's setting as it was.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::forget_resets
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::reset_meta
	 *
	 * @return void
	 */
	public function test_failed_save_keeps_the_occurrences_settings(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );
		$refuse      = static fn( $check, int $object_id ) => $override_id === $object_id ? false : $check;

		update_post_meta( $series, 'gatherpress_capacity', 25 );
		update_post_meta( $override_id, 'gatherpress_capacity', '10' );
		$request->set_param( 'meta', array( 'gatherpress_capacity' => 25 ) );

		// The delete fails, so the write reports it.
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );
		add_filter( 'delete_post_metadata', $refuse, 10, 2 );
		$written = update_post_meta( $override_id, 'gatherpress_capacity', 25 );
		remove_filter( 'delete_post_metadata', $refuse, 10 );

		$this->assertFalse( $written, 'Failed to assert a failed delete fails the write.' );
		$this->assertSame( '10', get_post_meta( $override_id, 'gatherpress_capacity', true ) );

		// The save stops before writing; the next write is the organizer's own.
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );
		Occurrence_Settings::get_instance()->forget_resets( get_post( $override_id ) );

		$this->assertSame( '10', get_post_meta( $override_id, 'gatherpress_capacity', true ) );
		update_post_meta( $override_id, 'gatherpress_capacity', 25 );
		$this->assertSame(
			'25',
			get_post_meta( $override_id, 'gatherpress_capacity', true ),
			"Failed to assert a finished save's marks don't carry over."
		);
	}

	/**
	 * Saving an occurrence removes the terms that are the same as the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_term_changes
	 * @covers ::taxonomies_of
	 * @covers ::term_ids
	 *
	 * @return void
	 */
	public function test_keep_term_changes(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$hall        = wp_insert_term( 'Hall', Venue::TAXONOMY, array( 'slug' => '_hall' ) );
		$park        = wp_insert_term( 'Park', Venue::TAXONOMY, array( 'slug' => '_park' ) );

		Occurrence_Overrides::get_instance()->register_taxonomies();
		wp_set_object_terms( $series, array( $hall['term_id'] ), Venue::TAXONOMY );
		wp_set_object_terms( $override_id, array( $hall['term_id'] ), Venue::TAXONOMY );

		$instance->keep_term_changes( get_post( $override_id ) );

		$this->assertSame( array(), wp_get_object_terms( $override_id, Venue::TAXONOMY, array( 'fields' => 'ids' ) ) );

		wp_set_object_terms( $override_id, array( $park['term_id'] ), Venue::TAXONOMY );
		$instance->keep_term_changes( get_post( $override_id ) );

		$this->assertSame(
			array( $park['term_id'] ),
			array_map( 'intval', wp_get_object_terms( $override_id, Venue::TAXONOMY, array( 'fields' => 'ids' ) ) ),
			"The occurrence's own venue is kept."
		);

		$orphan = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );

		wp_set_object_terms( $orphan, array( $hall['term_id'] ), Venue::TAXONOMY );
		$instance->keep_term_changes( get_post( $orphan ) );
		$this->assertCount(
			1,
			wp_get_object_terms( $orphan, Venue::TAXONOMY, array( 'fields' => 'ids' ) ),
			'An override without an event is left alone.'
		);
	}

	/**
	 * A post's term IDs are none when the lookup fails.
	 *
	 * @since TBD
	 *
	 * @covers ::term_ids
	 *
	 * @return void
	 */
	public function test_term_ids_without_a_taxonomy(): void {
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				Occurrence_Editor::get_instance(),
				'term_ids',
				array( $this->series(), 'gp_no_such_taxonomy' )
			)
		);
	}

	/**
	 * An occurrence's larger capacity moves its waiting list up once written, whatever else the save does.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_update
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::locked_meta_write
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process
	 *
	 * @return void
	 */
	public function test_capacity_write_fills_the_waiting_list(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		$before = ( new Rsvp( $series, self::FIRST ) )->responses();

		update_post_meta( $override_id, 'gatherpress_capacity', 2 );

		$after = ( new Rsvp( $series, self::FIRST ) )->responses();

		$this->assertSame( 1, $before['attending']['count'] );
		$this->assertSame( 1, $before['waiting_list']['count'] );
		$this->assertSame( 2, $after['attending']['count'], 'Failed to assert the waiting attendee moved up.' );
		$this->assertSame( 0, $after['waiting_list']['count'] );
	}

	/**
	 * A larger capacity saved in a draft moves the occurrence's waiting list up once the draft is published.
	 *
	 * Through the REST API, as the editor saves: Save draft sends the
	 * capacity, and Publish sends only the status, since the capacity is
	 * unchanged. Switching to a draft and publishing again moves no one.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process_on_status_change
	 *
	 * @return void
	 */
	public function test_publishing_a_draft_fills_the_waiting_list(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::FIRST, Occurrence_Overrides::DRAFT );
		$route       = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;
		$users       = $this->factory()->user->create_many( 3 );
		$save        = function ( array $params ) use ( $route ): void {
			$request = new WP_REST_Request( 'POST', $route );

			$request->set_body_params( $params );
			$this->assertSame( 200, rest_do_request( $request )->get_status() );
		};
		$attending   = static function () use ( $series ): array {
			$ids = array_column( ( new Rsvp( $series, self::FIRST ) )->responses()['attending']['records'], 'user_id' );

			sort( $ids );

			return $ids;
		};

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Editor::get_instance()->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 1 );
		( new Rsvp( $series, self::FIRST ) )->save( $users[0], 'attending' );
		( new Rsvp( $series, self::FIRST ) )->save( $users[1], 'attending' );

		$save(
			array(
				'status' => 'draft',
				'meta'   => array( 'gatherpress_capacity' => 2 ),
			)
		);

		$this->assertSame( array( $users[0] ), $attending(), "Failed to assert a draft's capacity moves no one up." );

		$save( array( 'status' => 'publish' ) );

		$this->assertSame( Occurrence_Overrides::STATUS, get_post_status( $override_id ) );
		$this->assertSame(
			array( $users[0], $users[1] ),
			$attending(),
			'Failed to assert publishing the draft moves the waiting attendee up.'
		);

		( new Rsvp( $series, self::FIRST ) )->save( $users[2], 'attending' );

		$this->assertSame(
			1,
			( new Rsvp( $series, self::FIRST ) )->responses()['waiting_list']['count'],
			'Failed to assert a new RSVP waits once the occurrence is full.'
		);

		$save( array( 'status' => 'draft' ) );

		$this->assertSame( array( $users[0], $users[1] ), $attending(), 'Failed to assert a draft moves no one down.' );

		$save( array( 'status' => 'publish' ) );

		$this->assertSame(
			array( $users[0], $users[1] ),
			$attending(),
			'Failed to assert publishing again changes no one.'
		);
	}

	/**
	 * Publishing a draft with a new capacity fills the occurrence up to the capacity published, not the draft's.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process_on_status_change
	 *
	 * @return void
	 */
	public function test_publish_fills_to_the_capacity_it_saves(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::FIRST, Occurrence_Overrides::DRAFT );
		$route       = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Editor::get_instance()->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 3 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		foreach (
			array(
				array(
					'status' => 'draft',
					'meta'   => array( 'gatherpress_capacity' => 3 ),
				),
				array(
					'status' => 'publish',
					'meta'   => array( 'gatherpress_capacity' => 2 ),
				),
			) as $params
		) {
			$request = new WP_REST_Request( 'POST', $route );

			$request->set_body_params( $params );
			$this->assertSame( 200, rest_do_request( $request )->get_status() );
		}

		$responses = ( new Rsvp( $series, self::FIRST ) )->responses();

		$this->assertSame( 2, $responses['attending']['count'], "Failed to assert the draft's capacity isn't filled." );
		$this->assertSame( 1, $responses['waiting_list']['count'] );
	}

	/**
	 * Only an override that is published or unpublished fills its occurrence's waiting list, not one created, moved or
	 * kept published.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process_on_status_change
	 *
	 * @return void
	 */
	public function test_process_on_status_change_only_when_it_changes(): void {
		$series  = $this->series();
		$waiting = static fn(): int => ( new Rsvp( $series, self::FIRST ) )->responses()['waiting_list']['count'];

		update_post_meta( $series, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		// The event's own capacity rises without a save of the event, so a spot is free and nothing filled it.
		update_post_meta( $series, 'gatherpress_capacity', 2 );

		$override_id = $this->override( $series );

		$this->assertSame( 1, $waiting(), 'Failed to assert creating a published override fills nothing.' );

		// As Occurrence_Overrides::carry() moves an override, keeping its status.
		Utility::set_and_get_hidden_property( Occurrence_Overrides::get_instance(), 'carrying', true );
		wp_update_post(
			array(
				'ID'        => $override_id,
				'post_name' => strtolower( self::FIRST ),
			)
		);
		Utility::set_and_get_hidden_property( Occurrence_Overrides::get_instance(), 'carrying', false );

		$this->assertSame( 1, $waiting(), 'Failed to assert an override kept published fills nothing.' );

		wp_update_post(
			array(
				'ID'          => $override_id,
				'post_status' => Occurrence_Overrides::DRAFT,
			)
		);

		$this->assertSame( 0, $waiting(), 'Failed to assert switching to a draft fills the free spot.' );

		// Another one waits, and a spot is free again without a save of the event.
		( new Rsvp( $series, self::FIRST ) )->save( $this->factory()->user->create(), 'attending' );
		update_post_meta( $series, 'gatherpress_capacity', 3 );

		$this->assertSame( 1, $waiting() );

		$orphan = $this->factory()->post->create(
			array(
				'post_type'   => Occurrence_Overrides::POST_TYPE,
				'post_status' => Occurrence_Overrides::DRAFT,
			)
		);

		wp_update_post(
			array(
				'ID'          => $orphan,
				'post_status' => Occurrence_Overrides::STATUS,
			)
		);

		$this->assertSame( 1, $waiting(), 'An override without an event is left alone.' );

		wp_update_post(
			array(
				'ID'          => $override_id,
				'post_status' => Occurrence_Overrides::STATUS,
			)
		);

		$this->assertSame( 0, $waiting(), 'Failed to assert publishing the override fills the free spot.' );
	}

	/**
	 * A canceled occurrence that goes ahead again, since its changes become a draft, fills its free spots.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process_on_status_change
	 *
	 * @dataProvider data_unpublishing_a_canceled_occurrence
	 *
	 * @param array<string, string> $params The REST request's parameters.
	 *
	 * @return void
	 */
	public function test_unpublishing_a_canceled_occurrence_fills_the_waiting_list( array $params ): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$users       = $this->factory()->user->create_many( 2 );
		$status      = static fn(): string => ( new Rsvp( $series, self::FIRST ) )->get( $users[1] )['status'];
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Editor::get_instance()->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 1 );
		( new Rsvp( $series, self::FIRST ) )->save( $users[0], 'attending' );
		( new Rsvp( $series, self::FIRST ) )->save( $users[1], 'attending' );
		Occurrence_Status::set( get_post( $override_id ), 'canceled' );
		( new Rsvp( $series, self::FIRST ) )->save( $users[0], 'not_attending' );

		$this->assertSame( 'waiting_list', $status(), 'Nobody is promoted to a canceled occurrence.' );

		$request->set_body_params( $params );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( Occurrence_Overrides::DRAFT, get_post_status( $override_id ) );
		$this->assertSame( 'attending', $status(), 'Failed to assert the draft fills the free spot.' );
	}

	/**
	 * The saves that switch a canceled occurrence to a draft.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{array<string, string>}> The REST request's parameters.
	 */
	public function data_unpublishing_a_canceled_occurrence(): array {
		return array(
			'still canceled in the draft' => array( array( 'status' => 'draft' ) ),
			'no longer canceled'          => array(
				array(
					'status'             => 'draft',
					'gatherpress_status' => '',
				),
			),
		);
	}

	/**
	 * Switching to a draft drops the occurrence's own capacity, so the spots the event's larger one frees are filled.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Rsvp\Waiting_List::process_on_status_change
	 *
	 * @return void
	 */
	public function test_unpublishing_fills_to_the_events_capacity(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );

		update_post_meta( $series, 'gatherpress_capacity', 2 );
		update_post_meta( $override_id, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 3 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		$this->assertSame( 2, ( new Rsvp( $series, self::FIRST ) )->responses()['waiting_list']['count'] );

		wp_update_post(
			array(
				'ID'          => $override_id,
				'post_status' => Occurrence_Overrides::DRAFT,
			)
		);

		$responses = ( new Rsvp( $series, self::FIRST ) )->responses();

		$this->assertSame( 2, $responses['attending']['count'], "Failed to assert the event's capacity is filled." );
		$this->assertSame( 1, $responses['waiting_list']['count'] );
	}

	/**
	 * A REST save that clears an occurrence's capacity deletes it under the lock and fills the spots the event's frees.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_delete
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::locked_meta_write
	 *
	 * @return void
	 */
	public function test_cleared_capacity_deletes_under_the_lock(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Editor::get_instance()->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 2 );
		update_post_meta( $override_id, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		$request->set_body_params( array( 'meta' => array( 'gatherpress_capacity' => null ) ) );

		$locked = $this->record_lock_on( '/^DELETE FROM `?\w*postmeta/' );
		$status = rest_do_request( $request )->get_status();

		$this->assertSame( 200, $status );
		$this->assertSame( array( true ), $locked(), 'Failed to assert the delete holds the lock.' );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'gatherpress_capacity' ) );
		$this->assertSame(
			2,
			( new Rsvp( $series, self::FIRST ) )->responses()['attending']['count'],
			'Failed to assert the waiting attendee moved up.'
		);
		$this->assertTrue(
			Occurrence_Settings::get_instance()->lock_meta_delete( true, $override_id, 'gatherpress_capacity' ),
			'Decided.'
		);
	}

	/**
	 * An occurrence's settings are written while its event's RSVP lock is held, as WordPress was asked to write them.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_add
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_update
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::locked_meta_write
	 *
	 * @return void
	 */
	public function test_lock_meta_add_and_update(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$locked      = $this->record_lock_on( '/^(INSERT INTO|UPDATE) `?\w*postmeta/' );

		$added = add_post_meta( $override_id, 'gatherpress_capacity', 5, true );

		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.com/live' );
		update_post_meta( $series, 'gatherpress_capacity', 9 );
		update_post_meta( $override_id, 'gatherpress_other', 'x' );

		$this->assertSame(
			array( true, true, false, false ),
			$locked(),
			"Failed to assert only the occurrence's settings hold the lock."
		);
		$this->assertIsInt( $added, 'Failed to assert an add returns its meta ID.' );
		$this->assertFalse( add_post_meta( $override_id, 'gatherpress_capacity', 3, true ), 'Unique.' );
		$this->assertFalse(
			update_post_meta( $override_id, 'gatherpress_capacity', 3, 4 ),
			'Failed to assert an update of another previous value changes nothing.'
		);
		$this->assertSame( '5', get_post_meta( $override_id, 'gatherpress_capacity', true ) );
		$settings = Occurrence_Settings::get_instance();

		$this->assertTrue( $settings->lock_meta_add( true, $override_id, 'gatherpress_capacity', 1, false ) );
		$this->assertTrue( $settings->lock_meta_update( true, $override_id, 'gatherpress_capacity', 1 ), 'Decided.' );
	}

	/**
	 * An occurrence's value set to the event's is deleted under the same lock its writes take, an empty one included.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::reset_meta
	 *
	 * @return void
	 */
	public function test_keep_meta_changes_deletes_under_the_lock(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST' );

		update_post_meta( $override_id, 'gatherpress_online_event_link', 'https://example.com/old' );
		$request->set_param( 'meta', array( 'gatherpress_online_event_link' => '' ) );
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );

		$locked = $this->record_lock_on( '/^DELETE FROM `?\w*postmeta/' );

		update_post_meta( $override_id, 'gatherpress_online_event_link', '' );

		$this->assertSame( array( true ), $locked(), 'Failed to assert the delete holds the lock.' );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'gatherpress_online_event_link' ) );
	}

	/**
	 * A reset keeps a value another save wrote while the reset waited for the lock.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::has_only
	 *
	 * @return void
	 */
	public function test_reset_keeps_a_value_saved_meanwhile(): void {
		global $wpdb;

		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST' );
		$written     = false;

		update_post_meta( $series, 'gatherpress_capacity', 25 );
		update_post_meta( $override_id, 'gatherpress_capacity', 25 );
		$request->set_param( 'meta', array( 'gatherpress_capacity' => 25 ) );

		// Another save writes the occurrence's capacity just before this one takes the lock.
		$save_meanwhile = static function ( string $query ) use ( $wpdb, $override_id, &$written ): string {
			if ( ! $written && str_starts_with( $query, 'SELECT GET_LOCK(' ) ) {
				$written = true;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s",
						'10',
						$override_id,
						'gatherpress_capacity'
					)
				);
			}

			return $query;
		};

		add_filter( 'query', $save_meanwhile );
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );
		remove_filter( 'query', $save_meanwhile );
		wp_cache_delete( $override_id, 'post_meta' );

		$this->assertTrue( $written );
		$this->assertSame( '10', get_post_meta( $override_id, 'gatherpress_capacity', true ) );
	}

	/**
	 * While another request holds the lock, an occurrence's setting isn't written or reset unlocked.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_add
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_meta_update
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::locked_meta_write
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 *
	 * @return void
	 */
	public function test_busy_lock_writes_and_resets_nothing(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST' );
		$deny        = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;

		update_post_meta( $override_id, 'gatherpress_online_event_link', '' );
		$request->set_param( 'meta', array( 'gatherpress_online_event_link' => '' ) );

		add_filter( 'query', $deny );
		$written = update_post_meta( $override_id, 'gatherpress_guest_limit', 4 );
		$added   = add_post_meta( $override_id, 'gatherpress_capacity', 4 );
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );
		remove_filter( 'query', $deny );

		$this->assertFalse( $written, 'Failed to assert a busy write fails.' );
		$this->assertFalse( $added, 'Failed to assert a busy add fails.' );
		$this->assertFalse( metadata_exists( 'post', $override_id, 'gatherpress_guest_limit' ) );
		$this->assertTrue(
			metadata_exists( 'post', $override_id, 'gatherpress_online_event_link' ),
			"Failed to assert a busy reset keeps the occurrence's value."
		);
		$this->assertSame(
			array( 'gatherpress_online_event_link' => '' ),
			$request['meta'],
			'Failed to assert the value is left to save as sent.'
		);
	}

	/**
	 * Resetting an occurrence deletes it under the lock and fills the spots it frees, unless the lock is busy.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::lock_reset
	 *
	 * @return void
	 */
	public function test_reset_fills_the_waiting_list(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$route       = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;
		$deny        = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' )
			? 'SELECT 0'
			: $query;

		update_post_meta( $series, 'gatherpress_capacity', 2 );
		update_post_meta( $override_id, 'gatherpress_capacity', 1 );

		foreach ( $this->factory()->user->create_many( 2 ) as $user_id ) {
			( new Rsvp( $series, self::FIRST ) )->save( $user_id, 'attending' );
		}

		$before = ( new Rsvp( $series, self::FIRST ) )->responses();

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'DELETE', $route );
		$request->set_param( 'force', true );

		add_filter( 'query', $deny );
		$busy = rest_do_request( $request )->get_status();
		remove_filter( 'query', $deny );

		$this->assertNotSame( 200, $busy, 'Failed to assert a busy reset fails.' );
		$this->assertNotNull( get_post( $override_id ) );

		$locked = $this->record_lock_on( '/^DELETE FROM `?\w*posts`? /' );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertContains( true, $locked(), 'Failed to assert the delete holds the lock.' );

		$after = ( new Rsvp( $series, self::FIRST ) )->responses();

		$this->assertSame( 1, $before['waiting_list']['count'] );
		$this->assertSame( 2, $after['attending']['count'], 'Failed to assert the waiting attendee moved up.' );
		$this->assertSame( 0, $after['waiting_list']['count'] );

		$page = $this->factory()->post->create_and_get();

		$this->assertNull( Occurrence_Settings::get_instance()->lock_reset( null, $page, true ), 'Not an override.' );
	}

	/**
	 * Through the REST API, a value set to the event's isn't stored for the occurrence, and the occurrence's own one
	 * goes.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_meta_saved_through_rest(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		Occurrence_Editor::get_instance()->register_meta();
		update_post_meta( $series, 'gatherpress_capacity', 25 );
		update_post_meta( $override_id, 'gatherpress_capacity', 10 );

		$request->set_body_params(
			array(
				'meta' => array(
					'gatherpress_capacity'    => 25,
					'gatherpress_guest_limit' => 3,
				),
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertFalse(
			metadata_exists( 'post', $override_id, 'gatherpress_capacity' ),
			"Failed to assert the occurrence follows the event's capacity again."
		);
		$this->assertSame( '3', get_post_meta( $override_id, 'gatherpress_guest_limit', true ) );
	}

	/**
	 * An event that doesn't set RSVP has it as the RSVP mode says, so an occurrence can turn it on.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::series_meta
	 * @covers \GatherPress\Core\Event\Occurrence\Settings::keep_meta_changes
	 *
	 * @return void
	 */
	public function test_series_meta_follows_the_rsvp_mode(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$settings    = Settings::get_instance();
		$mode        = $settings->get( 'rsvp_mode' );
		$read        = static fn(): mixed => Occurrence_Settings::series_meta(
			get_post( $series ),
			'gatherpress_enable_rsvp'
		);

		delete_post_meta( $series, 'gatherpress_enable_rsvp' );

		$settings->set( 'rsvp_mode', 'per_event_disabled' );
		$disabled = $read();
		$request  = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );
		$request->set_param( 'meta', array( 'gatherpress_enable_rsvp' => 1 ) );
		Occurrence_Settings::get_instance()->keep_meta_changes( (object) array( 'ID' => $override_id ), $request );
		$kept = $request['meta']['gatherpress_enable_rsvp'] ?? null;

		$settings->set( 'rsvp_mode', 'per_event_enabled' );
		$enabled = $read();

		update_post_meta( $series, 'gatherpress_enable_rsvp', '0' );
		$set = $read();

		$settings->set( 'rsvp_mode', $mode );

		$this->assertSame( 0, $disabled, 'Off by default in per_event_disabled mode.' );
		$this->assertSame( 1, $kept, 'Turning RSVP on for the occurrence is kept.' );
		$this->assertSame( 1, $enabled, 'On by default in per_event_enabled mode.' );
		$this->assertSame( 0, $set, "The event's own value." );
	}

	/**
	 * A taxonomy is sent under its REST base, or its name without one, and one not in REST is skipped.
	 *
	 * @since TBD
	 *
	 * @covers ::taxonomies_of
	 *
	 * @return void
	 */
	public function test_taxonomies_of(): void {
		register_taxonomy( 'gp_no_rest_base', Event::POST_TYPE, array( 'show_in_rest' => true ) );
		register_taxonomy(
			'gp_rest_base',
			Event::POST_TYPE,
			array(
				'show_in_rest' => true,
				'rest_base'    => 'gp-rest-base',
			)
		);
		register_taxonomy( 'gp_not_in_rest', Event::POST_TYPE, array( 'show_in_rest' => false ) );

		$fields = Utility::invoke_hidden_method(
			Occurrence_Editor::get_instance(),
			'taxonomies_of',
			array( get_post( $this->series() ) )
		);

		unregister_taxonomy( 'gp_no_rest_base' );
		unregister_taxonomy( 'gp_rest_base' );
		unregister_taxonomy( 'gp_not_in_rest' );

		$this->assertSame( 'gp_no_rest_base', $fields['gp_no_rest_base'] );
		$this->assertSame( 'gp-rest-base', $fields['gp_rest_base'] );
		$this->assertArrayNotHasKey( 'gp_not_in_rest', $fields );
	}

	/**
	 * An occurrence's editor hides the Add New button after publishing, and other editors keep it.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_add_new
	 *
	 * @return void
	 */
	public function test_hide_add_new(): void {
		$instance = Occurrence_Editor::get_instance();
		$inline   = static fn(): string => implode( '', (array) wp_styles()->get_data( 'wp-edit-post', 'after' ) );

		wp_register_style( 'wp-edit-post', false, array(), '1' );

		$instance->hide_add_new();
		$this->assertSame( '', $inline(), 'No screen.' );

		set_current_screen( Event::POST_TYPE );
		$instance->hide_add_new();
		$this->assertSame( '', $inline(), "An event's editor keeps the button." );

		set_current_screen( Occurrence_Overrides::POST_TYPE );
		$instance->hide_add_new();
		$this->assertStringContainsString( 'post-new.php', $inline() );

		set_current_screen( 'front' );
	}

	/**
	 * Saving from the editor keeps only what differs from the event, and keeps the override with its occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 * @covers ::refused_status
	 *
	 * @return void
	 */
	public function test_keep_changes(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$prepared    = (object) array(
			'ID'           => $override_id,
			'post_title'   => 'Weekly Huddle',
			'post_content' => 'Guest speaker.',
			'post_status'  => 'publish',
			'post_parent'  => 0,
			'post_name'    => 'other',
		);

		$this->assertEquals(
			(object) array(
				'ID'           => $override_id,
				'post_title'   => '',
				'post_content' => 'Guest speaker.',
				'post_status'  => Occurrence_Overrides::STATUS,
			),
			Occurrence_Editor::get_instance()->keep_changes( $prepared ),
			'Publishing stores the inherit status.'
		);

		foreach ( array( 'future', 'private' ) as $status ) {
			$refused = Occurrence_Editor::get_instance()->keep_changes( (object) array( 'post_status' => $status ) );

			$this->assertInstanceOf( WP_Error::class, $refused, 'A schedule or private visibility is refused.' );
			$this->assertSame( 'gatherpress_occurrence_status', $refused->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $refused->get_error_data() );
		}

		$error = new WP_Error( 'earlier', 'An earlier filter refused it.' );

		$this->assertSame(
			$error,
			Occurrence_Editor::get_instance()->keep_changes( $error ),
			"An earlier filter's error."
		);

		foreach ( array( 'draft', 'pending' ) as $status ) {
			$this->assertSame(
				Occurrence_Overrides::DRAFT,
				Occurrence_Editor::get_instance()->keep_changes(
					(object) array( 'post_status' => $status )
				)->post_status,
				'Any other status stores a draft.'
			);
		}

		$orphan   = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );
		$prepared = (object) array(
			'ID'         => $orphan,
			'post_title' => 'Weekly Huddle',
		);

		$this->assertEquals(
			$prepared,
			Occurrence_Editor::get_instance()->keep_changes( clone $prepared ),
			'An override without an event keeps what was sent.'
		);
	}

	/**
	 * An autosave's response shows a draft occurrence with its event's values, as the editor loads them again from it.
	 *
	 * @since TBD
	 *
	 * @covers ::prefill
	 *
	 * @return void
	 */
	public function test_autosave_response_is_prefilled(): void {
		$series      = $this->series();
		$override_id = $this->override( $series, self::FIRST, Occurrence_Overrides::DRAFT );
		$request     = new WP_REST_Request( 'POST' );

		update_post_meta( $series, 'gatherpress_capacity', 25 );
		$request->set_param( 'context', 'edit' );

		$data = Occurrence_Editor::get_instance()->prefill(
			new WP_REST_Response(
				array(
					'title'   => array( 'raw' => 'Guest night' ),
					'content' => array( 'raw' => '' ),
					'meta'    => array( 'gatherpress_capacity' => 0 ),
				)
			),
			get_post( $override_id ),
			$request
		)->get_data();

		$this->assertSame( 'Guest night', $data['title']['raw'] );
		$this->assertSame( 'Series content.', $data['content']['raw'] );
		$this->assertSame( 25, $data['meta']['gatherpress_capacity'] );
	}

	/**
	 * An autosave holds what the override stores for a field the editor left out.
	 *
	 * @since TBD
	 *
	 * @covers ::complete_autosave
	 *
	 * @return void
	 */
	public function test_complete_autosave(): void {
		$instance    = Occurrence_Editor::get_instance();
		$override_id = $this->override( $this->series() );
		$route       = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;
		$autosave    = new WP_REST_Request( 'POST', $route . '/autosaves' );
		$prepared    = (object) array(
			'ID'         => $override_id,
			'post_title' => 'Guest night',
		);

		wp_update_post(
			array(
				'ID'           => $override_id,
				'post_title'   => 'Old title',
				'post_content' => 'Own content.',
			)
		);

		$this->assertEquals(
			(object) array(
				'ID'           => $override_id,
				'post_title'   => 'Guest night',
				'post_content' => 'Own content.',
				'post_excerpt' => '',
			),
			$instance->complete_autosave( clone $prepared, $autosave )
		);
		$this->assertEquals(
			$prepared,
			$instance->complete_autosave( clone $prepared, new WP_REST_Request( 'POST', $route ) ),
			'Any other save leaves out what was not sent.'
		);

		$error = new WP_Error( 'earlier', 'An earlier filter refused it.' );

		$this->assertSame( $error, $instance->complete_autosave( $error, $autosave ) );

		$orphan = (object) array(
			'ID' => $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) ),
		);

		$this->assertEquals( clone $orphan, $instance->complete_autosave( $orphan, $autosave ), 'No event.' );
	}

	/**
	 * An occurrence can't have a password of its own, whatever its status, and an empty one saves.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 * @covers ::refused_password
	 *
	 * @return void
	 */
	public function test_keep_changes_refuses_a_password(): void {
		$instance = Occurrence_Editor::get_instance();

		foreach ( array( 'publish', 'draft' ) as $status ) {
			$refused = $instance->keep_changes(
				(object) array(
					'post_status'   => $status,
					'post_password' => 'secret',
				)
			);

			$this->assertInstanceOf( WP_Error::class, $refused, "A password is refused for the {$status} status." );
			$this->assertSame( 'gatherpress_occurrence_password', $refused->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $refused->get_error_data() );
			$this->assertStringContainsString( 'password', $refused->get_error_message() );
		}

		$this->assertSame(
			'gatherpress_occurrence_status',
			$instance->keep_changes(
				(object) array(
					'post_status'   => 'private',
					'post_password' => 'secret',
				)
			)->get_error_code(),
			'A refused status is named first.'
		);

		$series      = $this->series();
		$override_id = $this->override( $series );

		$this->assertEquals(
			(object) array(
				'ID'            => $override_id,
				'post_status'   => Occurrence_Overrides::STATUS,
				'post_password' => '',
			),
			$instance->keep_changes(
				(object) array(
					'ID'            => $override_id,
					'post_status'   => 'publish',
					'post_password' => '',
				)
			),
			'An empty password, as the editor sends when switching back to Public, saves.'
		);
	}

	/**
	 * Through the REST API the editor saves with, an occurrence's own password is refused, and a stored one is cleared.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 * @covers ::refused_password
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::drop_password
	 *
	 * @return void
	 */
	public function test_rest_save_refuses_a_password(): void {
		global $wpdb;

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series      = $this->series();
		$override_id = $this->override( $series, self::FIRST, Occurrence_Overrides::DRAFT );
		$save        = static function ( array $params ) use ( $override_id ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}

			return rest_do_request( $request );
		};

		$response = $save(
			array(
				'title'    => 'Guest night',
				'status'   => 'publish',
				'password' => 'secret',
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gatherpress_occurrence_password', $response->as_error()->get_error_code() );
		$this->assertSame( '', get_post( $override_id )->post_password, 'No password is stored.' );
		$this->assertSame(
			Occurrence_Overrides::DRAFT,
			get_post( $override_id )->post_status,
			'The occurrence is not published.'
		);
		$this->assertSame( '', get_post( $override_id )->post_title, 'Nothing of the refused save is stored.' );

		$response = $save(
			array(
				'status'   => 'publish',
				'password' => '',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'An empty password saves.' );
		$this->assertSame( Occurrence_Overrides::STATUS, get_post( $override_id )->post_status );

		// A password stored before occurrences refused one, written directly since no save stores one now.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->posts,
			array( 'post_password' => 'stored' ),
			array( 'ID' => $override_id )
		);
		clean_post_cache( $override_id );

		$this->assertSame( 'stored', get_post( $override_id )->post_password );

		$response = $save( array( 'title' => 'Guest night' ) );

		$this->assertSame( 200, $response->get_status(), 'A save without a password goes through.' );
		$this->assertSame( 'Guest night', get_post( $override_id )->post_title );
		$this->assertSame( '', get_post( $override_id )->post_password, 'The stored password is cleared.' );

		wp_update_post(
			array(
				'ID'            => $series,
				'post_password' => 'event',
			)
		);

		$response = $save(
			array(
				'title'   => 'Members night',
				'content' => 'Members only plan.',
			)
		);

		$this->assertSame( 200, $response->get_status(), 'An occurrence of a protected event saves.' );
		$this->assertSame( 'Members night', get_post( $override_id )->post_title );
		$this->assertSame( '', get_post( $override_id )->post_password );

		// The occurrence's page, as someone without the event's password sees it.
		wp_set_current_user( 0 );
		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, self::FIRST, get_permalink( $series ) ) );
		Occurrence_Pages::get_instance()->resolve();
		the_post();

		$page = get_echo( 'the_content' );

		$this->assertStringContainsString( 'post-password-form', $page, "The page shows the event's password form." );
		$this->assertStringNotContainsString( 'Members only plan.', $page, "The occurrence's content stays hidden." );

		add_filter( 'post_password_required', '__return_false' );
		$this->go_to( add_query_arg( Occurrence_Pages::QUERY_VAR, self::FIRST, get_permalink( $series ) ) );
		Occurrence_Pages::get_instance()->resolve();
		the_post();

		$page = get_echo( 'the_content' );

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertStringContainsString( 'Members only plan.', $page, 'With the password, its content shows.' );
	}

	/**
	 * An autosave sent with an occurrence's own password is refused, and stores none if a save goes ahead anyway.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_changes
	 * @covers ::refused_password
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::drop_password
	 *
	 * @return void
	 */
	public function test_autosave_stores_no_password(): void {
		$user_id = $this->factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$override_id = $this->override( $this->series( $user_id ), self::FIRST, Occurrence_Overrides::DRAFT );
		$request     = new WP_REST_Request(
			'POST',
			'/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id . '/autosaves'
		);

		$request->set_param( 'id', $override_id );
		$request->set_param( 'title', 'Secret night' );
		$request->set_param( 'password', 'secret' );

		// Called directly: the autosave route defines DOING_AUTOSAVE for the rest of the test run.
		$prepared = Utility::invoke_hidden_method(
			get_post_type_object( Occurrence_Overrides::POST_TYPE )->get_rest_controller(),
			'prepare_item_for_database',
			array( $request )
		);

		$this->assertInstanceOf( WP_Error::class, $prepared );
		$this->assertSame( 'gatherpress_occurrence_password', $prepared->get_error_code() );

		// The route still writes an author's draft when preparing fails, so that write must store no password.
		wp_update_post(
			array(
				'ID'            => $override_id,
				'post_title'    => 'Guest night',
				'post_password' => 'secret',
			)
		);

		$this->assertSame( 'Guest night', get_post( $override_id )->post_title );
		$this->assertSame( '', get_post( $override_id )->post_password, 'No password is stored.' );
	}

	/**
	 * A featured image is kept only when it differs from the event's.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_thumbnail_change
	 *
	 * @return void
	 */
	public function test_keep_thumbnail_change(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$instance    = Occurrence_Editor::get_instance();
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE );

		update_post_meta( $series, Occurrence_Editor::THUMBNAIL_KEY, 42 );
		update_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, 42 );
		$instance->keep_thumbnail_change( get_post( $override_id ), $request );

		$this->assertSame( array(), get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, false ) );

		update_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, 7 );
		$instance->keep_thumbnail_change( get_post( $override_id ), $request );

		$this->assertSame( '7', get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, true ) );

		delete_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY );
		$instance->keep_thumbnail_change( get_post( $override_id ), $request );

		$this->assertSame( array(), get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, false ) );

		$request->set_param( 'featured_media', 0 );
		$instance->keep_thumbnail_change( get_post( $override_id ), $request );

		$this->assertSame(
			'-1',
			get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, true ),
			'Removing the image is kept.'
		);

		delete_post_meta( $series, Occurrence_Editor::THUMBNAIL_KEY );
		delete_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY );
		$instance->keep_thumbnail_change( get_post( $override_id ), $request );

		$this->assertSame(
			array(),
			get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, false ),
			'Without an image on the event there is nothing to remove.'
		);
	}

	/**
	 * An occurrence saved without an image stays without one, and takes the event's again when it is picked.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_thumbnail_change
	 * @covers ::prefill
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::meta
	 *
	 * @return void
	 */
	public function test_removed_thumbnail_round_trip(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series      = $this->series();
		$override_id = $this->override( $series );
		$image_id    = $this->factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$request     = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id );

		set_post_thumbnail( $series, $image_id );
		$request->set_param( 'featured_media', 0 );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['featured_media'], 'The editor shows no image.' );

		$occurrence = ( new Event( $series ) )->occurrences()->find( self::FIRST );

		Current_Occurrence::get_instance()->set( $series, Current_Occurrence::from_occurrence( $occurrence ) );

		$this->assertFalse( has_post_thumbnail( $series ), 'The occurrence page shows no image.' );
		$this->assertSame( '', get_post_meta( $series )[ Occurrence_Editor::THUMBNAIL_KEY ][0] );

		Current_Occurrence::get_instance()->set( $series, array() );

		$request->set_param( 'featured_media', $image_id );

		$this->assertSame( $image_id, rest_do_request( $request )->get_data()['featured_media'] );
		$this->assertSame( array(), get_post_meta( $override_id, Occurrence_Editor::THUMBNAIL_KEY, false ) );
	}

	/**
	 * An occurrence shows a published override, and a preview of it shows its draft, but not other occurrences' drafts.
	 *
	 * @since TBD
	 *
	 * @covers ::shown
	 * @covers ::previewing
	 *
	 * @return void
	 */
	public function test_shown(): void {
		$editor    = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$series    = $this->series( $editor );
		$published = get_post( $this->override( $series ) );
		$draft     = get_post( $this->override( $series, '20990112T190000', Occurrence_Overrides::DRAFT ) );
		$instance  = Occurrence_Editor::get_instance();

		$this->assertSame( $published, $instance->shown( $published ) );
		$this->assertNull( $instance->shown( $draft ), 'A draft changes nothing outside a preview.' );

		$other = get_post( $this->override( $series, '20990119T190000', Occurrence_Overrides::DRAFT ) );

		$this->go_to(
			add_query_arg( 'preview', 'true', Occurrence_Pages::url( get_permalink( $series ), '20990112T190000' ) )
		);

		$this->assertNull( $instance->shown( $draft ), 'Nor in a preview by someone who cannot edit it.' );

		Utility::set_and_get_hidden_property( $instance, 'shown', array() );
		wp_set_current_user( $editor );

		$this->assertSame( $draft, $instance->shown( $draft ), 'A preview shows the draft.' );
		$this->assertNull(
			$instance->shown( $other ),
			"Failed to assert another occurrence's draft, as in a list on the page, stays hidden."
		);
		$this->assertSame( $published, $instance->shown( $published ), 'Another occurrence shows its published one.' );

		wp_update_post(
			array(
				'ID'          => $draft->ID,
				'post_status' => Occurrence_Overrides::STATUS,
			)
		);

		$this->assertSame(
			$draft,
			$instance->shown( get_post( $draft->ID ) ),
			'Remembered for the rest of the preview.'
		);
	}

	/**
	 * An occurrence's preview shows its event as saved, not the event's own autosave, while the event's preview still
	 * does.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_series_saved
	 *
	 * @return void
	 */
	public function test_keep_series_saved(): void {
		$editor   = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$series   = $this->series( $editor );
		$override = $this->override( $series, '20990112T190000', Occurrence_Overrides::DRAFT );
		$preview  = function ( int $preview_id, string $url ): string {
			$args = array(
				'preview'       => 'true',
				'preview_id'    => $preview_id,
				'preview_nonce' => wp_create_nonce( 'post_preview_' . $preview_id ),
			);

			// Core's _show_post_preview() reads $_GET, GatherPress reads the request input.
			$_GET = $args;
			$this->set_url_params( $args );
			remove_filter( 'the_preview', '_set_preview' );
			_show_post_preview();
			$this->go_to( add_query_arg( $args, $url ) );

			return $GLOBALS['wp_query']->posts[0]->post_title ?? '';
		};

		wp_set_current_user( $editor );
		_wp_put_post_revision(
			array_merge(
				get_post( $series )->to_array(),
				array(
					'post_title'  => 'Unpublished series',
					'post_author' => $editor,
				)
			),
			true
		);

		$this->assertSame(
			get_the_title( $series ),
			$preview( $override, Occurrence_Pages::url( get_permalink( $series ), '20990112T190000' ) ),
			"Failed to assert an occurrence's preview keeps the event's saved title."
		);
		$this->assertSame(
			'Unpublished series',
			$preview( $series, get_permalink( $series ) ),
			"Failed to assert the event's own preview still shows its autosave."
		);

		$_GET = array();
	}

	/**
	 * A preview request that names no occurrence's override leaves core's preview filter in place.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_series_saved
	 *
	 * @return void
	 */
	public function test_keep_series_saved_without_override(): void {
		$editor   = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$series   = $this->series( $editor );
		$instance = Occurrence_Editor::get_instance();

		wp_set_current_user( $editor );
		$this->go_to( add_query_arg( 'preview', 'true', get_permalink( $series ) ) );

		$query = $GLOBALS['wp_query'];

		$this->assertTrue( $query->is_main_query() && $query->is_preview(), 'Failed to set up a preview.' );

		add_filter( 'the_preview', '_set_preview' );
		$instance->keep_series_saved( $query );

		$this->assertSame(
			10,
			has_filter( 'the_preview', '_set_preview' ),
			'Failed to assert the filter stays without a preview_id.'
		);

		$this->set_url_params( array( 'preview_id' => (string) $series ) );
		$instance->keep_series_saved( $query );

		$this->assertSame(
			10,
			has_filter( 'the_preview', '_set_preview' ),
			'Failed to assert the filter stays when the preview_id is not an override.'
		);
	}

	/**
	 * A preview shows the previewer's autosaved title, content and excerpt, unless the override was saved since.
	 *
	 * @since TBD
	 *
	 * @covers ::with_autosave
	 *
	 * @return void
	 */
	public function test_with_autosave(): void {
		$editor   = $this->factory()->user->create( array( 'role' => 'administrator' ) );
		$override = get_post( $this->override( $this->series( $editor ) ) );
		$instance = Occurrence_Editor::get_instance();

		wp_set_current_user( $editor );

		$this->assertSame( $override, Utility::invoke_hidden_method( $instance, 'with_autosave', array( $override ) ) );

		$autosave = _wp_put_post_revision(
			array_merge(
				$override->to_array(),
				array(
					'post_title'   => 'Unsaved title.',
					'post_content' => 'Unsaved content.',
					'post_excerpt' => 'Unsaved excerpt.',
					'post_author'  => $editor,
				)
			),
			true
		);
		// Autosaved after the override's last save.
		$this->modified(
			$autosave,
			gmdate( 'Y-m-d H:i:s', strtotime( $override->post_modified_gmt . ' UTC' ) + MINUTE_IN_SECONDS )
		);

		$preview = Utility::invoke_hidden_method( $instance, 'with_autosave', array( $override ) );

		$this->assertSame( $override->ID, $preview->ID, 'Still the override, so its terms and meta read as before.' );
		$this->assertSame( 'Unsaved title.', $preview->post_title );
		$this->assertSame( 'Unsaved content.', $preview->post_content );
		$this->assertSame( 'Unsaved excerpt.', $preview->post_excerpt );
		$this->assertSame( '', get_post( $override->ID )->post_title, 'The override itself is unchanged.' );

		// Autosaved, then saved with newer details.
		$this->modified( $autosave, '2000-01-01 00:00:00' );
		wp_update_post(
			array(
				'ID'         => $override->ID,
				'post_title' => 'Saved title.',
			)
		);
		$saved = get_post( $override->ID );

		$this->assertSame(
			$saved,
			Utility::invoke_hidden_method( $instance, 'with_autosave', array( $saved ) ),
			'An autosave from before the last save is out of date.'
		);
	}

	/**
	 * Every kind of dash becomes a hyphen.
	 *
	 * @since TBD
	 *
	 * @covers ::ascii_dashes
	 *
	 * @return void
	 */
	public function test_ascii_dashes(): void {
		$this->assertSame(
			'2107-03-04 - 1-2-3',
			Utility::invoke_hidden_method(
				Occurrence_Editor::get_instance(),
				'ascii_dashes',
				array( "2107\u{2013}03\u{2014}04 \u{2212} 1~2\u{00ad}3" )
			)
		);
	}

	/**
	 * A preview is of an override's occurrence only on that occurrence's page of its event.
	 *
	 * @since TBD
	 *
	 * @covers ::previewing
	 *
	 * @return void
	 */
	public function test_previewing(): void {
		$series    = $this->series();
		$override  = get_post( $this->override( $series ) );
		$other     = get_post( $this->override( $series, '20990112T190000' ) );
		$previewed = static fn( WP_Post $post ): bool => Utility::invoke_hidden_method(
			Occurrence_Editor::get_instance(),
			'previewing',
			array( $post )
		);

		$this->go_to( Occurrence_Pages::url( (string) get_permalink( $series ), self::FIRST ) );

		$this->assertTrue( $previewed( $override ), "Failed to assert the occurrence's own page." );
		$this->assertFalse( $previewed( $other ), "Failed to assert another occurrence's override isn't previewed." );
		$this->assertFalse(
			$previewed( get_post( $this->override( $this->series() ) ) ),
			"Failed to assert the same occurrence of another event isn't previewed."
		);

		$this->go_to( (string) get_permalink( $series ) );

		$this->assertFalse( $previewed( $override ), "Failed to assert the event's own page isn't the occurrence's." );
	}

	/**
	 * Without occurrences to come there are no matches, and otherwise the matches stop at the limit.
	 *
	 * @since TBD
	 *
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_upcoming_matches(): void {
		$instance = Occurrence_Editor::get_instance();
		$matches  = static fn( int $post_id, string $search, ?DateTimeImmutable $day = null ): array =>
			Utility::invoke_hidden_method(
				$instance,
				'upcoming_matches',
				array( new Event( $post_id ), $search, $day )
			);
		$none     = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$ended    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $ended ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2020-01-06',
					'ends_on'   => '2020-01-20',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'timezone'  => 'UTC',
					'times'     => array( '19:00' ),
					'duration'  => 60,
				),
			)
		);

		$this->assertSame( array(), $matches( $none, '' ), 'Failed to assert an event without repeat rules has none.' );
		$this->assertSame( array(), $matches( $ended, '' ), 'Failed to assert an event whose dates ended has none.' );

		$series = $this->series();
		$found  = $matches( $series, '' );

		$this->assertCount( Occurrence_Editor::LIMIT, $found );
		$this->assertSame( self::FIRST, $found[0]->recurrence_id );

		$label = Utility::invoke_hidden_method(
			$instance,
			'normalize',
			array( Utility::invoke_hidden_method( $instance, 'label', array( $found[1] ) ) )
		);

		$this->assertSame(
			array( $found[1]->recurrence_id ),
			wp_list_pluck( $matches( $series, $label ), 'recurrence_id' ),
			'Failed to assert a search keeps only its matches, through to the last page, short of full.'
		);

		$day = new DateTimeImmutable( substr( $found[1]->recurrence_id, 0, 8 ), new DateTimeZone( 'UTC' ) );

		$this->assertSame(
			$found[1]->recurrence_id,
			$matches( $series, '', $day )[0]->recurrence_id,
			'Failed to assert a search naming a day reads from that day.'
		);
	}

	/**
	 * A search starting with a day in the site's date format names it, and anything else names none.
	 *
	 * @since TBD
	 *
	 * @covers ::searched_day
	 *
	 * @return void
	 */
	public function test_searched_day(): void {
		$day = static fn( string $search ): ?DateTimeImmutable => Utility::invoke_hidden_method(
			Occurrence_Editor::get_instance(),
			'searched_day',
			array( $search )
		);

		update_option( 'date_format', 'F j, Y' );

		$this->assertSame( '2107-03-03 00:00:00 UTC', $day( ' March 3, 2107 9:30 pm' )?->format( 'Y-m-d H:i:s T' ) );
		$this->assertNull( $day( '9:30 pm' ), 'Failed to assert a search not starting with a day names none.' );
		$this->assertNull( $day( 'February 30, 2107' ), 'Failed to assert a day that does not exist names none.' );
	}

	/**
	 * Month and weekday names in the site's language, with or without accents, read as English.
	 *
	 * @since TBD
	 *
	 * @covers ::in_english
	 *
	 * @return void
	 */
	public function test_in_english(): void {
		global $wp_locale;

		$english = $wp_locale;
		$french  = clone $wp_locale;

		$french->month          = array_combine(
			array_keys( $english->month ),
			array(
				'janvier',
				'février',
				'mars',
				'avril',
				'mai',
				'juin',
				'juillet',
				'août',
				'septembre',
				'octobre',
				'novembre',
				'décembre',
			)
		);
		$french->month_genitive = $french->month;
		$french->month_abbrev   = array_combine( $french->month, array_values( $english->month_abbrev ) );
		$french->weekday        = array( 'dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi' );
		$french->weekday_abbrev = array_combine( $french->weekday, array_values( $english->weekday_abbrev ) );

		$wp_locale = $french; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$read = Utility::invoke_hidden_method(
				Occurrence_Editor::get_instance(),
				'in_english',
				array( 'Lundi 4 Février 2107, 3 fevrier' )
			);
		} finally {
			$wp_locale = $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( 'Monday 4 February 2107, 3 February', $read );
	}

	/**
	 * Set when a post last changed.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The post ID.
	 * @param string $when    The time, in UTC, as MySQL stores it.
	 *
	 * @return void
	 */
	protected function modified( int $post_id, string $when ): void {
		global $wpdb;

		// wp_update_post() sets the time to now.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->posts,
			array(
				'post_modified'     => $when,
				'post_modified_gmt' => $when,
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * An override's status reads as the editor names it.
	 *
	 * @since TBD
	 *
	 * @covers ::status_of
	 *
	 * @return void
	 */
	public function test_status_of(): void {
		$series   = $this->series();
		$instance = Occurrence_Editor::get_instance();

		$this->assertSame(
			'publish',
			Utility::invoke_hidden_method( $instance, 'status_of', array( get_post( $this->override( $series ) ) ) )
		);
		$this->assertSame(
			'draft',
			Utility::invoke_hidden_method(
				$instance,
				'status_of',
				array( get_post( $this->override( $series, '20990112T190000', Occurrence_Overrides::DRAFT ) ) )
			)
		);
		$this->assertNull( Utility::invoke_hidden_method( $instance, 'status_of', array( null ) ) );
	}

	/**
	 * Overrides are viewable, so the editor offers a preview, and other post types are left alone.
	 *
	 * @since TBD
	 *
	 * @covers ::viewable
	 *
	 * @return void
	 */
	public function test_viewable(): void {
		$this->assertTrue( is_post_type_viewable( Occurrence_Overrides::POST_TYPE ) );
		$this->assertTrue( is_post_type_viewable( 'post' ) );
		$this->assertFalse( is_post_type_viewable( 'wp_block' ) );
	}

	/**
	 * An override links to its occurrence's page, and other posts keep their links.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrence_link
	 *
	 * @return void
	 */
	public function test_occurrence_link(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$post        = $this->factory()->post->create_and_get();
		$instance    = Occurrence_Editor::get_instance();

		$this->assertSame(
			Occurrence_Pages::url( (string) get_permalink( $series ), self::FIRST ),
			get_permalink( $override_id )
		);
		$this->assertSame( 'https://example.org/', $instance->occurrence_link( 'https://example.org/', $post ) );
	}

	/**
	 * An override's event is its parent; anything else has none.
	 *
	 * @since TBD
	 *
	 * @covers ::series_of
	 *
	 * @return void
	 */
	public function test_series_of(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$orphan      = $this->factory()->post->create( array( 'post_type' => Occurrence_Overrides::POST_TYPE ) );
		$instance    = Occurrence_Editor::get_instance();

		$this->assertSame(
			$series,
			Utility::invoke_hidden_method( $instance, 'series_of', array( get_post( $override_id ) ) )->ID
		);
		$this->assertNull( Utility::invoke_hidden_method( $instance, 'series_of', array( get_post( $series ) ) ) );
		$this->assertNull(
			Utility::invoke_hidden_method( $instance, 'series_of', array( get_post( $orphan ) ) ),
			'Not the global post, for an override without an event.'
		);
		$this->assertNull( Utility::invoke_hidden_method( $instance, 'series_of', array( null ) ) );
	}

	/**
	 * Through the REST API, an organizer edits an occurrence and the occurrence keeps only what changed.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_edit_through_rest(): void {
		$author      = $this->factory()->user->create( array( 'role' => 'author' ) );
		$series      = $this->series( $author );
		$override_id = $this->override( $series );
		$route       = '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override_id;

		wp_set_current_user( $author );

		$request = new WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Weekly Huddle', $response->get_data()['title']['raw'] );
		$this->assertSame( self::FIRST, $response->get_data()[ Occurrence_Editor::REST_FIELD ]['recurrence_id'] );

		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params(
			array(
				'title'   => 'Weekly Huddle',
				'content' => 'Guest speaker.',
				'status'  => 'draft',
				'slug'    => 'other',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', get_post( $override_id )->post_title );
		$this->assertSame( 'Guest speaker.', get_post( $override_id )->post_content );
		$this->assertSame( Occurrence_Overrides::DRAFT, get_post( $override_id )->post_status, 'Switched to a draft.' );
		$this->assertSame( strtolower( self::FIRST ), get_post( $override_id )->post_name );

		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( array( 'status' => 'publish' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', $response->get_data()['status'] );
		$this->assertSame( Occurrence_Overrides::STATUS, get_post( $override_id )->post_status, 'Published again.' );
		$this->assertSame(
			Occurrence_Pages::url( (string) get_permalink( $series ), self::FIRST ),
			$response->get_data()['link'],
			"The override links to its occurrence's page."
		);

		$response = rest_do_request( new WP_REST_Request( 'DELETE', $route ) );

		$this->assertSame( 501, $response->get_status(), 'An override is removed, never trashed.' );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE ) );

		$this->assertSame( 403, $response->get_status(), 'An override is not created through the REST API.' );

		$request = new WP_REST_Request( 'DELETE', $route );
		$request->set_param( 'force', true );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( Occurrence_Overrides::get_instance()->find( $series, self::FIRST ) );
	}

	/**
	 * Record, for each query matching a pattern until the test ends, whether an RSVP lock is held.
	 *
	 * @since TBD
	 *
	 * @param string $pattern The queries to record.
	 *
	 * @return callable(): bool[] What was recorded so far, which stops the recording.
	 */
	private function record_lock_on( string $pattern ): callable {
		$held   = new ReflectionProperty( Lock::class, 'held' );
		$locked = array();
		$record = static function ( string $query ) use ( $held, $pattern, &$locked ): string {
			if ( preg_match( $pattern, $query ) ) {
				$locked[] = (bool) $held->getValue();
			}

			return $query;
		};

		add_filter( 'query', $record );

		return static function () use ( $record, &$locked ): array {
			remove_filter( 'query', $record );

			return $locked;
		};
	}

	/**
	 * The editor cancels an occurrence through the REST API, and reads its status and its event's.
	 *
	 * @since TBD
	 *
	 * @covers ::get_status
	 * @covers ::update_status
	 * @covers ::register_rest_field
	 * @covers ::describe
	 * @covers ::occurrences
	 *
	 * @return void
	 */
	public function test_status(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );
		rest_get_server();

		$instance = Occurrence_Editor::get_instance();
		$instance->register_rest_field();

		$series   = $this->series();
		$override = $this->override( $series );
		$request  = new WP_REST_Request( 'POST', '/wp/v2/' . Occurrence_Overrides::POST_TYPE . '/' . $override );

		$this->assertSame( '', $instance->get_status( array( 'id' => $override ) ), 'It follows its event.' );

		$request->set_body_params( array( 'gatherpress_status' => 'canceled' ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'canceled', $response->get_data()['gatherpress_status'] );
		$this->assertSame( 'scheduled', $instance->describe( array( 'id' => $override ) )['status'] );
		$this->assertWPError( $instance->update_status( 'unknown', get_post( $override ) ) );

		$list = new WP_REST_Request( 'GET', '/gatherpress/v1/event/occurrences' );
		$list->set_param( 'post_id', $series );
		$list->set_param( 'search', '' );

		$this->assertSame(
			array( 'Canceled', null ),
			array_slice(
				array_column( $instance->occurrences( $list )->get_data()['occurrences'], 'status_label' ),
				0,
				2
			)
		);

		$request->set_body_params( array( 'gatherpress_status' => 'postponed' ) );
		rest_get_server()->dispatch( $request );

		$this->assertSame(
			'Postponed',
			$instance->occurrences( $list )->get_data()['occurrences'][0]['status_label'],
			'Any status shows, not only a canceled one.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request->set_body_params( array( 'gatherpress_status' => 'scheduled' ) );

		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * An occurrence can be set to a status only its event's post type has, or back to following the event.
	 *
	 * @since TBD
	 *
	 * @covers ::get_status
	 * @covers ::update_status
	 *
	 * @return void
	 */
	public function test_status_of_a_post_type_with_its_own(): void {
		add_filter(
			'gatherpress_event_statuses',
			static fn( array $statuses, string $post_type ): array => Event::POST_TYPE === $post_type
				? array( 'tentative' => array( 'label' => 'Tentative' ) ) + $statuses
				: $statuses,
			10,
			2
		);

		$instance = Occurrence_Editor::get_instance();
		$override = $this->override( $this->series() );

		foreach ( array( '', 'tentative', 'scheduled', '' ) as $status ) {
			$this->assertTrue( $instance->update_status( $status, get_post( $override ) ) );
			$this->assertSame( $status, $instance->get_status( array( 'id' => $override ) ) );
		}
	}
}
