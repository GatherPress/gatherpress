<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Date_Editor.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Editor;
use GatherPress\Core\Event\Date_Overrides;
use GatherPress\Core\Event\Date_Pages;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrences;
use GatherPress\Core\Event\Rule;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Admin_Bar;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WPDieException;

/**
 * Class Test_Date_Editor.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Date_Editor
 */
class Test_Date_Editor extends Base {

	/**
	 * The series' first date.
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
	 * Start each test without a date shown, and catch redirects.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Date_Editor::get_instance(), 'shown', array() );
		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ) );
	}

	/**
	 * Leave no date shown, and no preview cached, for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Date_Editor::get_instance(), 'shown', array() );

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
	 * @param bool $is_all_day Whether its dates last all day.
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
	 * A date's override.
	 *
	 * @since TBD
	 *
	 * @param int    $series        The event post ID.
	 * @param string $recurrence_id The date's recurrence ID.
	 * @param string $status        The override's status.
	 *
	 * @return int The override's post ID.
	 */
	protected function override(
		int $series,
		string $recurrence_id = self::FIRST,
		string $status = Date_Overrides::STATUS
	): int {
		$override_id = Date_Overrides::get_instance()->save( $series, $recurrence_id, $status );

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
		$instance = Date_Editor::get_instance();
		$type     = Date_Overrides::POST_TYPE;
		$hooks    = array(
			array( 'action', 'admin_post_' . Date_Editor::ACTION, 10, array( $instance, 'open' ) ),
			array( 'action', 'load-post.php', 10, array( $instance, 'name_after_event' ) ),
			array( 'action', 'load-edit.php', 10, array( $instance, 'leave_list' ) ),
			array( 'action', 'admin_bar_menu', 81, array( $instance, 'admin_bar' ) ),
			array( 'filter', 'map_meta_cap', 10, array( $instance, 'map_meta_cap' ) ),
			array( 'action', 'rest_api_init', 10, array( $instance, 'register_rest_field' ) ),
			array( 'filter', "rest_prepare_{$type}", 10, array( $instance, 'prefill' ) ),
			array( 'filter', "rest_{$type}_trashable", 10, '__return_false' ),
			array( 'filter', 'is_post_type_viewable', 10, array( $instance, 'viewable' ) ),
			array( 'filter', 'post_type_link', 10, array( $instance, 'date_link' ) ),
			array( 'action', 'pre_get_posts', 10, array( $instance, 'keep_series_saved' ) ),
			array( 'filter', "rest_pre_insert_{$type}", 10, array( $instance, 'keep_changes' ) ),
			array( 'action', "rest_after_insert_{$type}", 10, array( $instance, 'keep_thumbnail_change' ) ),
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
	 * The link names the event and the date, with a nonce for the action.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 *
	 * @return void
	 */
	public function test_link(): void {
		$link = Date_Editor::link( 12, self::FIRST );

		wp_parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $args );

		$this->assertStringStartsWith( admin_url( 'admin-post.php' ), $link );
		$this->assertSame( Date_Editor::ACTION, $args['action'] );
		$this->assertSame( '12', $args['post'] );
		$this->assertSame( self::FIRST, $args['date'] );
		$this->assertSame( 1, wp_verify_nonce( $args['_wpnonce'], Date_Editor::ACTION ) );
	}

	/**
	 * Opening a date creates its override once and goes to its editor.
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
				'post'     => (string) $series,
				'date'     => self::FIRST,
				'_wpnonce' => wp_create_nonce( Date_Editor::ACTION ),
			)
		);

		Date_Editor::get_instance()->open();

		$override = Date_Overrides::get_instance()->find( $series, self::FIRST );

		$this->assertNotNull( $override );
		$this->assertSame( Date_Overrides::DRAFT, $override->post_status, 'A new override starts as a draft.' );
		$this->assertSame( get_edit_post_link( $override->ID, 'raw' ), $this->redirect );

		// So the next open has to redirect again.
		$this->redirect = '';
		Date_Editor::get_instance()->open();

		$this->assertSame(
			get_edit_post_link( $override->ID, 'raw' ),
			$this->redirect,
			'The same override opens again.'
		);
	}

	/**
	 * The list of dates sends the editor's back button to the date's event, and anything else to the events.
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
			Date_Editor::get_instance()->leave_list();

			return $this->redirect;
		};

		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?post_type=' . Date_Overrides::POST_TYPE;

		try {
			$this->set_url_params( array( 'post_type' => Event::POST_TYPE ) );
			$editing = admin_url( 'post.php?post=' . $override_id . '&action=edit' );

			$this->assertSame( '', $leave( $editing ), 'Another list.' );

			$this->set_url_params( array( 'post_type' => Date_Overrides::POST_TYPE ) );
			$this->assertSame( get_edit_post_link( $series, 'raw' ), $leave( $editing ), "From a date's editor." );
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
	 * The date being edited is named after its event's post type.
	 *
	 * @since TBD
	 *
	 * @covers ::name_after_event
	 *
	 * @return void
	 */
	public function test_name_after_event(): void {
		register_post_type(
			'gp_production',
			array(
				'labels' => array(
					'name'          => 'Productions',
					'singular_name' => 'Production',
				),
			)
		);

		$production = $this->factory()->post->create( array( 'post_type' => 'gp_production' ) );
		$override   = $this->factory()->post->create(
			array(
				'post_type'   => Date_Overrides::POST_TYPE,
				'post_parent' => $production,
			)
		);
		$type       = get_post_type_object( Date_Overrides::POST_TYPE );
		$labels     = $type->labels;

		try {
			$this->set_url_params( array( 'post' => (string) $production ) );
			Date_Editor::get_instance()->name_after_event();

			$this->assertSame( 'Edit Event Date', $type->labels->edit_item, 'Another post leaves the labels alone.' );

			$this->set_url_params( array( 'post' => (string) $override ) );
			Date_Editor::get_instance()->name_after_event();

			$this->assertSame( 'Production Dates', $type->label );
			$this->assertSame( 'Production Date', $type->labels->singular_name );
			$this->assertSame( 'Edit Production Date', $type->labels->edit_item );
			$this->assertSame( 'Production Date updated.', $type->labels->item_updated );
			$this->assertSame( 'Production Date', $type->labels->name_admin_bar );
		} finally {
			$type->labels = $labels;
			$type->label  = $labels->name;
			unregister_post_type( 'gp_production' );
		}
	}

	/**
	 * Opening a date needs a valid nonce.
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
				'post'     => (string) $series,
				'date'     => self::FIRST,
				'_wpnonce' => 'nope',
			)
		);

		$this->expectException( WPDieException::class );

		Date_Editor::get_instance()->open();
	}

	/**
	 * Opening a date needs the right to edit the event.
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
				'post'     => (string) $series,
				'date'     => self::FIRST,
				'_wpnonce' => wp_create_nonce( Date_Editor::ACTION ),
			)
		);

		try {
			Date_Editor::get_instance()->open();
			$this->fail( 'A subscriber cannot open a date.' );
		} catch ( WPDieException $exception ) {
			$this->assertNull( Date_Overrides::get_instance()->find( $series, self::FIRST ) );
		}
	}

	/**
	 * Opening a date the event doesn't have stops with the reason.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_a_date_the_event_lacks(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();

		$this->set_url_params(
			array(
				'post'     => (string) $series,
				'date'     => '20990106T190000',
				'_wpnonce' => wp_create_nonce( Date_Editor::ACTION ),
			)
		);

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'The event has no such date.' );

		Date_Editor::get_instance()->open();
	}

	/**
	 * A stale link to a date the schedule removed doesn't open its kept override.
	 *
	 * @since TBD
	 *
	 * @covers ::open
	 *
	 * @return void
	 */
	public function test_open_a_removed_date_with_a_kept_override(): void {
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$series = $this->series();
		$kept   = wp_insert_post(
			array(
				'post_type'   => Date_Overrides::POST_TYPE,
				'post_status' => Date_Overrides::STATUS,
				'post_parent' => $series,
				'post_name'   => '20990106t190000',
			)
		);

		$this->set_url_params(
			array(
				'post'     => (string) $series,
				'date'     => '20990106T190000',
				'_wpnonce' => wp_create_nonce( Date_Editor::ACTION ),
			)
		);

		try {
			Date_Editor::get_instance()->open();
			$this->fail( 'Failed to assert the removed date is refused.' );
		} catch ( WPDieException $exception ) {
			$this->assertSame( 'The event has no such date.', $exception->getMessage() );
		}

		$this->assertSame( '', (string) $this->redirect, 'Nothing opens.' );
		$this->assertSame( $kept, Date_Overrides::get_instance()->find( $series, '20990106T190000' )->ID, 'Kept.' );
	}

	/**
	 * The admin bar links to the date's editor on a date's page, for someone who can edit the event.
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
		Date_Pages::get_instance()->resolve();

		$admin_bar = new WP_Admin_Bar();
		Date_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull( $admin_bar->get_node( 'gatherpress-edit-date' ), 'Not on the plain URL.' );

		$this->go_to( add_query_arg( Date_Pages::QUERY_VAR, self::FIRST, get_permalink( $series ) ) );
		Date_Pages::get_instance()->resolve();

		Date_Editor::get_instance()->admin_bar( $admin_bar );

		$node = $admin_bar->get_node( 'gatherpress-edit-date' );

		$this->assertNotNull( $node );
		$this->assertSame( 'Edit this date', $node->title );
		$this->assertSame( Date_Editor::link( $series, self::FIRST ), $node->href );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$admin_bar = new WP_Admin_Bar();
		Date_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull(
			$admin_bar->get_node( 'gatherpress-edit-date' ),
			'Not for someone who cannot edit the event.'
		);

		$this->go_to( home_url( '/' ) );

		$admin_bar = new WP_Admin_Bar();
		Date_Editor::get_instance()->admin_bar( $admin_bar );

		$this->assertNull( $admin_bar->get_node( 'gatherpress-edit-date' ), 'Not off an event.' );
	}

	/**
	 * Whoever can edit an event can edit, view and remove its dates' overrides.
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
		$series      = $this->series( $author );
		$override_id = $this->override( $series );

		$this->assertTrue( user_can( $author, 'edit_post', $override_id ) );
		$this->assertTrue( user_can( $author, 'delete_post', $override_id ) );
		$this->assertTrue( user_can( $author, 'read_post', $override_id ) );
		$this->assertFalse( user_can( $other, 'edit_post', $override_id ), 'Another author cannot edit the event.' );
		$this->assertFalse( user_can( $other, 'delete_post', $override_id ) );

		$instance = Date_Editor::get_instance();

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

		$orphan = $this->factory()->post->create( array( 'post_type' => Date_Overrides::POST_TYPE ) );

		$this->assertSame(
			array( 'custom' ),
			$instance->map_meta_cap( array( 'custom' ), 'edit_post', $author, array( $orphan ) ),
			'An override without an event is left alone.'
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

		Date_Editor::get_instance()->register_rest_field();

		$field = $wp_rest_additional_fields[ Date_Overrides::POST_TYPE ][ Date_Editor::REST_FIELD ] ?? null;

		$this->assertIsArray( $field );
		$this->assertSame( array( Date_Editor::get_instance(), 'describe' ), $field['get_callback'] );
		$this->assertSame( array( 'edit' ), $field['schema']['context'] );
		$this->assertTrue( $field['schema']['readonly'] );
	}

	/**
	 * An override describes its date and event, with the event's title as saved.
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
		$described   = Date_Editor::get_instance()->describe( array( 'id' => $override_id ) );

		$this->assertSame(
			array(
				'id'            => $series,
				'title'         => 'Weekly Huddle',
				'singular_name' => 'Event',
				'edit_link'     => (string) get_edit_post_link( $series, 'raw' ),
				'recurrence_id' => self::FIRST,
				'date'          => '2099-01-05 19:00',
				'url'           => Date_Pages::url( (string) get_permalink( $series ), self::FIRST ),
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
			Date_Editor::get_instance()->describe( array( 'id' => $override_id ) )['title'],
			'Failed to assert the title is sent as saved, without "Protected:" or curly quotes.'
		);

		$labels                = get_post_type_object( Event::POST_TYPE )->labels;
		$singular              = $labels->singular_name;
		$labels->singular_name = 'Happening';

		try {
			$this->assertSame(
				'Happening',
				Date_Editor::get_instance()->describe( array( 'id' => $override_id ) )['singular_name'],
				'Failed to assert the date names its event\'s post type as the site calls it.'
			);
		} finally {
			$labels->singular_name = $singular;
		}

		$all_day = $this->series( 0, true );
		$day_id  = $this->override( $all_day, '20990105' );

		$this->assertSame(
			'2099-01-05',
			Date_Editor::get_instance()->describe( array( 'id' => $day_id ) )['date'],
			'An all-day date shows without a time.'
		);

		wp_update_post(
			array(
				'ID'        => $override_id,
				'post_name' => '20990106t190000',
			)
		);
		$this->assertNull(
			Date_Editor::get_instance()->describe( array( 'id' => $override_id ) ),
			'Null when the event no longer has the date.'
		);
		$this->assertNull( Date_Editor::get_instance()->describe( array() ), 'Null without an override.' );

		$orphan = $this->factory()->post->create( array( 'post_type' => Date_Overrides::POST_TYPE ) );

		$this->assertNull(
			Date_Editor::get_instance()->describe( array( 'id' => $orphan ) ),
			'Null for an override without an event.'
		);
	}

	/**
	 * The event editor's date search offers a repeating event's next dates, or those matching a search.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Rest_Api::dates_route
	 * @covers ::dates
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_dates(): void {
		$author = $this->factory()->user->create( array( 'role' => 'author' ) );
		$series = $this->series( $author );

		$this->override( $series, '20990112T190000' );
		$this->override( $series, '20990119T190000', Date_Overrides::DRAFT );
		wp_set_current_user( $author );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( Date_Editor::LIMIT, $data['dates'], 'Without a search, the next dates.' );
		$this->assertSame(
			array(
				'recurrence_id' => self::FIRST,
				'date'          => 'January 5, 2099 7:00 pm',
				'url'           => Date_Pages::url( (string) get_permalink( $series ), self::FIRST ),
				'edit_link'     => Date_Editor::link( $series, self::FIRST ),
				'override'      => null,
			),
			$data['dates'][0]
		);
		$this->assertSame( 'publish', $data['dates'][1]['override'], 'The second date has published changes.' );
		$this->assertSame( 'draft', $data['dates'][2]['override'], 'The third has a draft.' );

		$request->set_param( 'search', ' FEBRUARY 2' );

		$this->assertSame(
			array( '20990202T190000', '20990223T190000', '21000222T190000' ),
			array_slice( array_column( rest_do_request( $request )->get_data()['dates'], 'recurrence_id' ), 0, 3 ),
			'A search matches anywhere in the date, ignoring case, in date order.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'Only for someone who can edit the event.' );
	}

	/**
	 * A search finds dates past the first page of dates a range returns, up to the pages it reads.
	 *
	 * @since TBD
	 *
	 * @covers ::dates
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_dates_searches_later_pages(): void {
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

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );
		$request->set_param( 'search', 'March 3, 2103' );

		$this->assertSame(
			array( '21030303T190000' ),
			array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' ),
			'The first page of dates ends in 2101.'
		);

		$request->set_param( 'search', '2103' );

		$this->assertCount( Date_Editor::LIMIT, Date_Editor::get_instance()->dates( $request )->get_data()['dates'] );

		// Four times a day passes 10,000 dates in 2105.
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
			array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' ),
			'A search reaches the end of the ten years for a date with several times a day.'
		);
	}

	/**
	 * A search keeps both dates that start at the same moment where a page of dates ends.
	 *
	 * @since TBD
	 *
	 * @covers ::dates
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_dates_keeps_dates_tied_at_a_page_end(): void {
		$series = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		// With the weekday first, a search for the day's date and time isn't read as a day.
		update_option( 'date_format', 'D, F j, Y' );
		update_option( 'time_format', 'g:i a' );
		// The first rule's 1,000th date and the second rule's first both start at 23:00 UTC on October 1, 2101.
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

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );
		$ids = static function ( string $search ) use ( $request ): array {
			$request->set_param( 'search', $search );

			return array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' );
		};

		$this->assertSame(
			array( '21011001T230000' ),
			$ids( 'October 1, 2101 11:00 pm' ),
			"Failed to assert the first rule's last date."
		);
		$this->assertSame(
			array( '21011002T010000', '21011003T010000', '21011004T010000' ),
			$ids( '1:00 am' ),
			"Failed to assert the second rule's dates, once each."
		);
	}

	/**
	 * A search naming a day reads from that day, so it finds the day's dates however many come before.
	 *
	 * @since TBD
	 *
	 * @covers ::dates
	 * @covers ::upcoming_matches
	 * @covers ::searched_day
	 * @covers ::ascii_dashes
	 *
	 * @return void
	 */
	public function test_dates_reads_from_a_searched_day(): void {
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

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );
		$request->set_param( 'search', 'March 3, 2107' );

		$found = array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' );

		$this->assertCount( Date_Editor::LIMIT, $found );
		$this->assertSame( '21070303T000000', $found[0], 'Failed to assert the search starts at the day it names.' );
		$this->assertSame(
			array( '21070303' ),
			array_unique( array_map( static fn( string $id ): string => substr( $id, 0, 8 ), $found ) ),
			'Failed to assert every date found is on the day searched.'
		);

		$request->set_param( 'search', 'March 3, 2107 9:30 pm' );

		$this->assertSame(
			array( '21070303T213000' ),
			array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' ),
			'Failed to assert a search with a time reads from its day.'
		);

		// Dashes of any kind, as the combobox matches them.
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$request->set_param( 'search', "2107\u{2013}03\u{2013}04 01:30" );

		$this->assertSame(
			array( '21070304T013000' ),
			array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' ),
			'Failed to assert a search with en dashes reads from its day.'
		);

		update_option( 'time_format', 'g:i a' );

		// A day-first site reads the search the same way, so 04/03 is the fourth of March.
		update_option( 'date_format', 'd/m/Y' );
		$request->set_param( 'search', '04/03/2107 1:30 am' );

		$this->assertSame(
			array( '21070304T013000' ),
			array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' )
		);
	}

	/**
	 * A search naming a day in the site's language reads from that day too.
	 *
	 * @since TBD
	 *
	 * @covers ::dates
	 * @covers ::searched_day
	 * @covers ::in_english
	 *
	 * @return void
	 */
	public function test_dates_reads_from_a_searched_day_in_the_site_language(): void {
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

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );

		$wp_locale = $french; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$request->set_param( 'search', 'Jeudi 3 février 2107 21 h 30' );

			$found = Date_Editor::get_instance()->dates( $request )->get_data()['dates'];

			$this->assertSame( array( '21070203T213000' ), array_column( $found, 'recurrence_id' ) );
			$this->assertSame(
				'jeudi 3 février 2107 21 h 30',
				$found[0]['date'],
				'Failed to assert the date shows in French.'
			);

			$request->set_param( 'search', 'jeudi 3 fevrier 2107 21 h 30' );

			$this->assertSame(
				array( '21070203T213000' ),
				array_column( Date_Editor::get_instance()->dates( $request )->get_data()['dates'], 'recurrence_id' ),
				'Failed to assert a search without accents reads from its day.'
			);
		} finally {
			$wp_locale = $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * A date search reads enough pages for a rule at its most dates to reach the end of the ten years.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_search_pages_cover_a_rule_at_its_most(): void {
		$most = Rule::MAX_TIMES * 366 * 10;

		$this->assertGreaterThanOrEqual( $most, Date_Editor::SEARCH_PAGES * Occurrences::MAX_OCCURRENCES );
	}

	/**
	 * A series with few dates left offers those, and an event that doesn't repeat, or has ended, offers none.
	 *
	 * @since TBD
	 *
	 * @covers ::dates
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_dates_ends(): void {
		$series = $this->series();

		( new Event( $series ) )->rules()->stop( '2099-01-19' );

		$request = new WP_REST_Request( 'GET', '/' . GATHERPRESS_REST_NAMESPACE . '/event/dates' );
		$request->set_param( 'post_id', $series );
		$data = Date_Editor::get_instance()->dates( $request )->get_data();

		$this->assertCount( 2, $data['dates'] );

		$none    = array( 'dates' => array() );
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$request->set_param( 'post_id', $one_off );

		$this->assertSame(
			$none,
			Date_Editor::get_instance()->dates( $request )->get_data(),
			'A one-off has no dates to list.'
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
			Date_Editor::get_instance()->dates( $request )->get_data(),
			'A series that has ended has none.'
		);
	}

	/**
	 * A date shows in the site's formats, without a time when it lasts all day.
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

		$instance = Date_Editor::get_instance();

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
		$instance = Date_Editor::get_instance();

		$this->assertSame(
			'janvier 5 - 7',
			Utility::invoke_hidden_method( $instance, 'normalize', array( ' Janvier 5 – 7 ' ) )
		);
		$this->assertSame( 'cafe', Utility::invoke_hidden_method( $instance, 'normalize', array( 'Café' ) ) );
	}


	/**
	 * The editor starts from the date's own values, and the event's where it has none.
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
		$instance    = Date_Editor::get_instance();
		$request     = new WP_REST_Request( 'GET', '/wp/v2/' . Date_Overrides::POST_TYPE );
		$data        = array(
			'status'         => 'inherit',
			'title'          => array( 'raw' => '' ),
			'content'        => array( 'raw' => '' ),
			'excerpt'        => array( 'raw' => 'Own excerpt.' ),
			'featured_media' => 0,
		);

		update_post_meta( $series, Date_Editor::THUMBNAIL_KEY, 42 );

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

		$draft = $this->override( $series, '20990112T190000', Date_Overrides::DRAFT );

		$this->assertSame(
			'draft',
			$instance->prefill( new WP_REST_Response( $data ), get_post( $draft ), $request )->get_data()['status'],
			'A draft reads as one.'
		);

		$own = array_merge( $data, array( 'featured_media' => 7 ) );

		$kept = $instance->prefill( new WP_REST_Response( $own ), get_post( $override_id ), $request )->get_data();

		$this->assertSame( 7, $kept['featured_media'], "The date's own image is kept." );

		$orphan = get_post( $this->factory()->post->create( array( 'post_type' => Date_Overrides::POST_TYPE ) ) );

		$this->assertSame(
			$data,
			$instance->prefill( new WP_REST_Response( $data ), $orphan, $request )->get_data(),
			'An override without an event is left alone.'
		);
	}

	/**
	 * Saving from the editor keeps only what differs from the event, and keeps the override with its date.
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
				'post_status'  => Date_Overrides::STATUS,
			),
			Date_Editor::get_instance()->keep_changes( $prepared ),
			'Publishing stores the inherit status.'
		);

		foreach ( array( 'future', 'private' ) as $status ) {
			$refused = Date_Editor::get_instance()->keep_changes( (object) array( 'post_status' => $status ) );

			$this->assertInstanceOf( WP_Error::class, $refused, 'A schedule or private visibility is refused.' );
			$this->assertSame( 'gatherpress_date_status', $refused->get_error_code() );
			$this->assertSame( array( 'status' => 400 ), $refused->get_error_data() );
		}

		$error = new WP_Error( 'earlier', 'An earlier filter refused it.' );

		$this->assertSame( $error, Date_Editor::get_instance()->keep_changes( $error ), "An earlier filter's error." );

		foreach ( array( 'draft', 'pending' ) as $status ) {
			$this->assertSame(
				Date_Overrides::DRAFT,
				Date_Editor::get_instance()->keep_changes( (object) array( 'post_status' => $status ) )->post_status,
				'Any other status stores a draft.'
			);
		}

		$orphan   = $this->factory()->post->create( array( 'post_type' => Date_Overrides::POST_TYPE ) );
		$prepared = (object) array(
			'ID'         => $orphan,
			'post_title' => 'Weekly Huddle',
		);

		$this->assertEquals(
			$prepared,
			Date_Editor::get_instance()->keep_changes( clone $prepared ),
			'An override without an event keeps what was sent.'
		);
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
		$instance    = Date_Editor::get_instance();

		update_post_meta( $series, Date_Editor::THUMBNAIL_KEY, 42 );
		update_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY, 42 );
		$instance->keep_thumbnail_change( get_post( $override_id ) );

		$this->assertSame( array(), get_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY, false ) );

		update_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY, 7 );
		$instance->keep_thumbnail_change( get_post( $override_id ) );

		$this->assertSame( '7', get_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY, true ) );

		delete_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY );
		$instance->keep_thumbnail_change( get_post( $override_id ) );

		$this->assertSame( array(), get_post_meta( $override_id, Date_Editor::THUMBNAIL_KEY, false ) );
	}

	/**
	 * A date shows a published override, and a preview of it shows its draft, but not other dates' drafts.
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
		$draft     = get_post( $this->override( $series, '20990112T190000', Date_Overrides::DRAFT ) );
		$instance  = Date_Editor::get_instance();

		$this->assertSame( $published, $instance->shown( $published ) );
		$this->assertNull( $instance->shown( $draft ), 'A draft changes nothing outside a preview.' );

		$other = get_post( $this->override( $series, '20990119T190000', Date_Overrides::DRAFT ) );

		$this->go_to(
			add_query_arg( 'preview', 'true', Date_Pages::url( get_permalink( $series ), '20990112T190000' ) )
		);

		$this->assertNull( $instance->shown( $draft ), 'Nor in a preview by someone who cannot edit it.' );

		Utility::set_and_get_hidden_property( $instance, 'shown', array() );
		wp_set_current_user( $editor );

		$this->assertSame( $draft, $instance->shown( $draft ), 'A preview shows the draft.' );
		$this->assertNull(
			$instance->shown( $other ),
			"Failed to assert another date's draft, as in a list on the page, stays hidden."
		);
		$this->assertSame( $published, $instance->shown( $published ), 'Another date shows its published one.' );

		wp_update_post(
			array(
				'ID'          => $draft->ID,
				'post_status' => Date_Overrides::STATUS,
			)
		);

		$this->assertSame(
			$draft,
			$instance->shown( get_post( $draft->ID ) ),
			'Remembered for the rest of the preview.'
		);
	}

	/**
	 * A date's preview shows its event as saved, not the event's own autosave, while the event's preview still does.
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
		$override = $this->override( $series, '20990112T190000', Date_Overrides::DRAFT );
		$preview  = function ( int $preview_id, string $url ): string {
			$args = array(
				'preview'       => 'true',
				'preview_id'    => $preview_id,
				'preview_nonce' => wp_create_nonce( 'post_preview_' . $preview_id ),
			);

			$_GET = $args;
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
			$preview( $override, Date_Pages::url( get_permalink( $series ), '20990112T190000' ) ),
			"Failed to assert a date's preview keeps the event's saved title."
		);
		$this->assertSame(
			'Unpublished series',
			$preview( $series, get_permalink( $series ) ),
			"Failed to assert the event's own preview still shows its autosave."
		);

		$_GET = array();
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
		$instance = Date_Editor::get_instance();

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
				Date_Editor::get_instance(),
				'ascii_dashes',
				array( "2107\u{2013}03\u{2014}04 \u{2212} 1~2\u{00ad}3" )
			)
		);
	}

	/**
	 * A preview is of an override's date only on that date's page of its event.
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
			Date_Editor::get_instance(),
			'previewing',
			array( $post )
		);

		$this->go_to( Date_Pages::url( (string) get_permalink( $series ), self::FIRST ) );

		$this->assertTrue( $previewed( $override ), "Failed to assert the date's own page." );
		$this->assertFalse( $previewed( $other ), "Failed to assert another date's override isn't previewed." );
		$this->assertFalse(
			$previewed( get_post( $this->override( $this->series() ) ) ),
			"Failed to assert the same date of another event isn't previewed."
		);

		$this->go_to( (string) get_permalink( $series ) );

		$this->assertFalse( $previewed( $override ), "Failed to assert the event's own page isn't the date's." );
	}

	/**
	 * Without dates to come there are no matches, and otherwise the matches stop at the limit.
	 *
	 * @since TBD
	 *
	 * @covers ::upcoming_matches
	 *
	 * @return void
	 */
	public function test_upcoming_matches(): void {
		$instance = Date_Editor::get_instance();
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

		$this->assertCount( Date_Editor::LIMIT, $found );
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
			Date_Editor::get_instance(),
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
				Date_Editor::get_instance(),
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
		$instance = Date_Editor::get_instance();

		$this->assertSame(
			'publish',
			Utility::invoke_hidden_method( $instance, 'status_of', array( get_post( $this->override( $series ) ) ) )
		);
		$this->assertSame(
			'draft',
			Utility::invoke_hidden_method(
				$instance,
				'status_of',
				array( get_post( $this->override( $series, '20990112T190000', Date_Overrides::DRAFT ) ) )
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
		$this->assertTrue( is_post_type_viewable( Date_Overrides::POST_TYPE ) );
		$this->assertTrue( is_post_type_viewable( 'post' ) );
		$this->assertFalse( is_post_type_viewable( 'wp_block' ) );
	}

	/**
	 * An override links to its date's page, and other posts keep their links.
	 *
	 * @since TBD
	 *
	 * @covers ::date_link
	 *
	 * @return void
	 */
	public function test_date_link(): void {
		$series      = $this->series();
		$override_id = $this->override( $series );
		$post        = $this->factory()->post->create_and_get();
		$instance    = Date_Editor::get_instance();

		$this->assertSame(
			Date_Pages::url( (string) get_permalink( $series ), self::FIRST ),
			get_permalink( $override_id )
		);
		$this->assertSame( 'https://example.org/', $instance->date_link( 'https://example.org/', $post ) );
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
		$orphan      = $this->factory()->post->create( array( 'post_type' => Date_Overrides::POST_TYPE ) );
		$instance    = Date_Editor::get_instance();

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
	 * Through the REST API, an organizer edits a date and the date keeps only what changed.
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
		$route       = '/wp/v2/' . Date_Overrides::POST_TYPE . '/' . $override_id;

		wp_set_current_user( $author );

		$request = new WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', 'edit' );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Weekly Huddle', $response->get_data()['title']['raw'] );
		$this->assertSame( self::FIRST, $response->get_data()[ Date_Editor::REST_FIELD ]['recurrence_id'] );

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
		$this->assertSame( Date_Overrides::DRAFT, get_post( $override_id )->post_status, 'Switched to a draft.' );
		$this->assertSame( strtolower( self::FIRST ), get_post( $override_id )->post_name );

		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( array( 'status' => 'publish' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', $response->get_data()['status'] );
		$this->assertSame( Date_Overrides::STATUS, get_post( $override_id )->post_status, 'Published again.' );
		$this->assertSame(
			Date_Pages::url( (string) get_permalink( $series ), self::FIRST ),
			$response->get_data()['link'],
			"The override links to its date's page."
		);

		$response = rest_do_request( new WP_REST_Request( 'DELETE', $route ) );

		$this->assertSame( 501, $response->get_status(), 'An override is removed, never trashed.' );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/wp/v2/' . Date_Overrides::POST_TYPE ) );

		$this->assertSame( 403, $response->get_status(), 'An override is not created through the REST API.' );

		$request = new WP_REST_Request( 'DELETE', $route );
		$request->set_param( 'force', true );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( Date_Overrides::get_instance()->find( $series, self::FIRST ) );
	}
}
