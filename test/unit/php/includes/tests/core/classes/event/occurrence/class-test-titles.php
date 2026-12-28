<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Titles.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Blocks\Event_Query;
use GatherPress\Core\Calendar\External\External;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Editor;
use GatherPress\Core\Event\Occurrence\Overrides;
use GatherPress\Core\Event\Occurrence\Rest_Fields;
use GatherPress\Core\Event\Occurrence\Titles;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Titles.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Titles
 */
class Test_Titles extends Base {

	/**
	 * The series' first occurrence, long past.
	 *
	 * @since TBD
	 * @var string
	 */
	const PAST = '20200106T190000';

	/**
	 * An occurrence of the series still to come.
	 *
	 * @since TBD
	 * @var string
	 */
	const FUTURE = '20990105T190000';

	/**
	 * Start each test without an occurrence shown.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * Leave no occurrence shown for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );

		parent::tear_down();
	}

	/**
	 * An event titled "Book Club", repeating every Monday from 19:00 to 20:00 UTC.
	 *
	 * @since TBD
	 *
	 * @param string $starts_on The first Monday.
	 * @param string $status    The post status.
	 * @param string $until     The last date it repeats until, or an empty string for never.
	 *
	 * @return int The post ID.
	 */
	protected function series(
		string $starts_on = '2020-01-06',
		string $status = 'publish',
		string $until = ''
	): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
				'post_title'  => 'Book Club',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $starts_on,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
					'ends_on'   => '' === $until ? null : $until,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);

		return $post_id;
	}

	/**
	 * Rename an event.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $title   The new title.
	 *
	 * @return void
	 */
	protected function rename( int $post_id, string $title ): void {
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => wp_slash( $title ),
			)
		);
	}

	/**
	 * Keep a title as if the event was renamed at another moment.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $title   The title the event had.
	 * @param string $until   When it was replaced, in GMT.
	 *
	 * @return void
	 */
	protected function keep( int $post_id, string $title, string $until ): void {
		add_post_meta( $post_id, Titles::META_KEY, compact( 'title', 'until' ) );
	}

	/**
	 * The titles an event keeps, the oldest first.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return string[] The titles.
	 */
	protected function titles( int $post_id ): array {
		return array_column( get_post_meta( $post_id, Titles::META_KEY, false ), 'title' );
	}

	/**
	 * A copy of a series carrying one of its occurrences, as a list row of each occurrence does.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return WP_Post The row.
	 */
	protected function row( int $post_id, string $recurrence_id ): WP_Post {
		$post       = clone get_post( $post_id );
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
			$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		return $post;
	}

	/**
	 * What a callback gives while the series shows an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id       The event post ID.
	 * @param string   $recurrence_id The occurrence's recurrence ID.
	 * @param callable $callback      The callback.
	 *
	 * @return mixed What it returns.
	 */
	protected function showing( int $post_id, string $recurrence_id, callable $callback ): mixed {
		$occurrence = ( new Event( $post_id ) )->occurrences()->find( $recurrence_id );

		$this->assertNotNull( $occurrence, 'The series has the occurrence.' );

		return Current_Occurrence::get_instance()->with( $post_id, $occurrence, $callback );
	}

	/**
	 * The title an occurrence shows.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event post ID.
	 * @param string $recurrence_id The occurrence's recurrence ID.
	 *
	 * @return string The title.
	 */
	protected function title_of( int $post_id, string $recurrence_id ): string {
		return $this->showing( $post_id, $recurrence_id, static fn(): string => get_the_title( $post_id ) );
	}

	/**
	 * Coverage for setup_hooks.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Titles::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'post_updated',
					'priority' => 10,
					'callback' => array( $instance, 'record' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'rest_api_init',
					'priority' => 10,
					'callback' => array( $instance, 'register_rest_field' ),
				),
			),
			$instance
		);
	}

	/**
	 * A rename leaves past occurrences with the old title, wherever they show, and gives later ones the new.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::at
	 * @covers ::all
	 * @covers ::latest
	 * @covers ::has_ended_since
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::own_title
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::shown_occurrence
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::title
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::single_title
	 *
	 * @return void
	 */
	public function test_rename_keeps_past_titles(): void {
		$post_id = $this->series();

		// A title with a backslash, which WordPress expects slashed, is kept as it was.
		$this->rename( $post_id, 'Books \ Tea' );
		$this->assertSame( 'Book Club', $this->title_of( $post_id, self::PAST ) );
		$this->assertSame( 'Books \ Tea', $this->title_of( $post_id, self::FUTURE ) );
		$this->assertSame( 'Books \ Tea', get_the_title( $post_id ), 'The event itself has its new title.' );
		$this->assertSame(
			'Book Club',
			$this->showing(
				$post_id,
				self::PAST,
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter.
				static fn(): string => apply_filters( 'single_post_title', 'Books \ Tea', get_post( $post_id ) )
			),
			'The document title.'
		);
		$this->assertStringContainsString(
			'SUMMARY:Book Club',
			$this->showing(
				$post_id,
				self::PAST,
				static fn(): string => ( new External( $post_id ) )->get_ical_event_string()
			),
			'The calendar entry.'
		);

		// Later, once occurrences have ended under the second title.
		delete_post_meta( $post_id, Titles::META_KEY );
		$this->keep( $post_id, 'Book Club', '2020-02-01 00:00:00' );
		$this->rename( $post_id, 'Crime Club' );
		$this->assertSame( array( 'Book Club', 'Books \ Tea' ), $this->titles( $post_id ) );
		$this->assertSame( 'Book Club', $this->title_of( $post_id, self::PAST ) );
		$this->assertSame( 'Books \ Tea', $this->title_of( $post_id, '20200203T190000' ) );
		$this->assertSame( 'Crime Club', $this->title_of( $post_id, self::FUTURE ) );
	}

	/**
	 * An occurrence under way at the rename, or ending at that moment, hasn't ended, so it gets the new title.
	 *
	 * @since TBD
	 *
	 * @covers ::at
	 *
	 * @return void
	 */
	public function test_at(): void {
		$post_id = $this->series();

		// What an import could bring, before the title so that it would be found first.
		add_post_meta( $post_id, Titles::META_KEY, array( 'until' => '2099-01-01 00:00:00' ) );
		add_post_meta(
			$post_id,
			Titles::META_KEY,
			array(
				'title' => 42,
				'until' => '2099-01-01 00:00:00',
			)
		);
		add_post_meta( $post_id, Titles::META_KEY, 'Nonsense' );
		add_post_meta( $post_id, Titles::META_KEY, array( 'title' => 'No moment' ) );

		$this->keep( $post_id, 'Book Club', '2020-01-06 20:00:00' );

		$this->assertSame( 'Book Club', Titles::at( $post_id, '2020-01-06 19:59:59' ) );
		$this->assertSame( '', Titles::at( $post_id, '2020-01-06 20:00:00' ) );
		$this->assertSame( '', Titles::at( $this->series(), '2020-01-06 20:00:00' ), 'An event never renamed.' );
	}

	/**
	 * Renames in a row keep one title, and one taken back leaves none.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::kept
	 * @covers ::remove
	 *
	 * @return void
	 */
	public function test_renames_in_a_row(): void {
		$post_id = $this->series();

		$this->assertNull( Titles::kept( $post_id ) );
		$this->rename( $post_id, 'Mystery Raeders' );
		$this->rename( $post_id, 'Mystery Readers' );
		$this->assertSame( array( 'Book Club' ), $this->titles( $post_id ), 'No occurrence had the typo.' );
		$this->assertSame( 'Book Club', Titles::kept( $post_id )['title'] );

		$this->rename( $post_id, 'Book Club' );
		$this->assertSame( array(), $this->titles( $post_id ) );
		$this->assertNull( Titles::kept( $post_id ) );

		$this->keep( $post_id, 'Reading Circle', '2020-02-01 00:00:00' );
		$this->assertNull( Titles::kept( $post_id ), 'Occurrences have ended since that rename.' );
	}

	/**
	 * Once every occurrence has ended, a rename gives them the new title, except those with one from before.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 *
	 * @return void
	 */
	public function test_rename_of_an_ended_series(): void {
		$post_id = $this->series( '2020-01-06', 'publish', '2020-01-27' );

		$this->keep( $post_id, 'Reading Circle', '2020-01-10 00:00:00' );
		$this->rename( $post_id, 'Mystery Readers' );

		$this->assertSame( array( 'Reading Circle' ), $this->titles( $post_id ) );
		$this->assertSame( 'Reading Circle', $this->title_of( $post_id, self::PAST ) );
		$this->assertSame( 'Mystery Readers', $this->title_of( $post_id, '20200127T190000' ) );
	}

	/**
	 * An event that no longer repeats has its own title, and nothing to ask about.
	 *
	 * @since TBD
	 *
	 * @covers ::all
	 * @covers ::at
	 * @covers ::kept
	 *
	 * @return void
	 */
	public function test_event_that_stopped_repeating(): void {
		$post_id = $this->series();

		$this->rename( $post_id, 'Mystery Readers' );
		$this->assertSame( 'Book Club', Titles::at( $post_id, '2020-01-06 20:00:00' ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertTrue( ( new Event( $post_id ) )->rules()->replace( array() ) );

		$this->assertSame( '', Titles::at( $post_id, '2020-01-06 20:00:00' ) );
		$this->assertNull( Titles::kept( $post_id ) );
	}

	/**
	 * Only a rename of a repeating event people may have seen, with an occurrence that ended, keeps a title.
	 *
	 * @since TBD
	 *
	 * @covers ::record
	 * @covers ::has_ended_since
	 *
	 * @return void
	 */
	public function test_record_leaves_other_saves_alone(): void {
		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$page   = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$same   = $this->series();

		( new Event( $single ) )->save_datetimes(
			array(
				'datetime_start' => '2020-01-06 19:00:00',
				'datetime_end'   => '2020-01-06 20:00:00',
				'timezone'       => 'UTC',
			)
		);
		wp_update_post(
			array(
				'ID'           => $same,
				'post_content' => 'Bring a pen.',
			)
		);

		$this->assertSame( array(), $this->titles( $same ), 'A save with the same title.' );

		foreach (
			array(
				'a draft'                           => $this->series( '2020-01-06', 'draft' ),
				'a series with no occurrence ended' => $this->series( '2099-01-05' ),
				'an event that does not repeat'     => $single,
				'a post that is not an event'       => $page,
			) as $label => $post_id
		) {
			$this->rename( $post_id, 'Renamed' );
			$this->assertSame( array(), $this->titles( $post_id ), $label );
		}

		$private = $this->series( '2020-01-06', 'private' );

		$this->rename( $private, 'Renamed' );
		$this->assertSame( array( 'Book Club' ), $this->titles( $private ), 'A private event.' );

		$untitled = $this->series();

		wp_update_post(
			array(
				'ID'           => $untitled,
				'post_title'   => '',
				'post_content' => 'No title.',
			)
		);
		delete_post_meta( $untitled, Titles::META_KEY );
		$this->rename( $untitled, 'Renamed' );
		$this->assertSame( array(), $this->titles( $untitled ), 'An event without a title.' );
	}

	/**
	 * An occurrence's own title wins, one moved to a later date is no longer past, and a password hides the old title.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::own_title
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::title
	 * @covers \GatherPress\Core\Event\Occurrence\Overrides::single_title
	 *
	 * @return void
	 */
	public function test_own_title(): void {
		$post_id   = $this->series();
		$overrides = Overrides::get_instance();
		$own       = $overrides->save( $post_id, '20200113T190000' );
		$moved     = $overrides->save( $post_id, '20200120T190000' );

		$this->rename( $post_id, 'Mystery Readers' );
		$this->rename( $own, 'Guest Author' );
		update_post_meta(
			$moved,
			'_gatherpress_occurrence_dates',
			array(
				'start' => '2099-01-06 19:00:00',
				'end'   => '2099-01-06 20:00:00',
			)
		);

		$this->assertSame( 'Guest Author', $this->title_of( $post_id, '20200113T190000' ) );
		$this->assertSame( 'Mystery Readers', $this->title_of( $post_id, '20200120T190000' ) );
		$this->assertSame( 'Book Club', $overrides->own_title( $this->row( $post_id, self::PAST ) ), 'A list row.' );
		$this->assertSame( '', $overrides->own_title( $this->row( $post_id, self::FUTURE ) ) );
		$this->assertSame( '', $overrides->own_title( $post_id ), 'No occurrence shown.' );
		$this->assertSame( 'Kept', $overrides->title( 'Kept', null ), 'A caller without a post ID.' );

		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);

		$this->assertStringContainsString( 'Mystery Readers', $this->title_of( $post_id, self::PAST ) );
		$this->assertSame(
			'Mystery Readers',
			$this->showing(
				$post_id,
				self::PAST,
				static fn(): string => $overrides->single_title( 'Mystery Readers', get_post( $post_id ) )
			)
		);
	}

	/**
	 * A past occurrence's editor starts from the title it shows, and saves only another one.
	 *
	 * @since TBD
	 *
	 * @covers ::series_of
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::prefill
	 * @covers \GatherPress\Core\Event\Occurrence\Editor::keep_changes
	 *
	 * @return void
	 */
	public function test_series_of(): void {
		$post_id  = $this->series();
		$past     = Overrides::get_instance()->save( $post_id, self::PAST );
		$future   = Overrides::get_instance()->save( $post_id, self::FUTURE );
		$editor   = Editor::get_instance();
		$request  = new WP_REST_Request();
		$response = static fn(): WP_REST_Response => new WP_REST_Response( array( 'title' => array( 'raw' => '' ) ) );
		$save     = static fn( int $id, string $title ): string => $editor->keep_changes(
			(object) array(
				'ID'         => $id,
				'post_title' => $title,
			)
		)->post_title;

		$request->set_param( 'context', 'edit' );
		$this->assertEquals( get_post( $post_id ), Titles::series_of( get_post( $past ) ), 'An event never renamed.' );

		$this->rename( $post_id, 'Mystery Readers' );

		$this->assertSame(
			'Book Club',
			$editor->prefill( $response(), get_post( $past ), $request )->get_data()['title']['raw']
		);
		$this->assertSame(
			'Mystery Readers',
			$editor->prefill( $response(), get_post( $future ), $request )->get_data()['title']['raw']
		);
		$this->assertSame( '', $save( $past, 'Book Club' ), 'It keeps the title it had.' );
		$this->assertSame( 'Mystery Readers', $save( $past, 'Mystery Readers' ), 'It can take the new one.' );
		$this->assertSame( '', $save( $future, 'Mystery Readers' ), 'It follows the event.' );
		$this->assertSame( 'Mystery Readers', get_post( $post_id )->post_title, 'The event itself is unchanged.' );
		$this->assertNull( Titles::series_of( get_post( $post_id ) ), 'A post that is not an override.' );
		$this->assertNull( Titles::series_of( null ) );
	}

	/**
	 * The editor's list rows show a past occurrence's title, while the event's record keeps its own.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::rest_fields
	 * @covers \GatherPress\Core\Event\Occurrence\Rest_Fields::occurrence_rest_fields
	 * @covers \GatherPress\Core\Blocks\Event_Query::rest_prepare_occurrence
	 *
	 * @return void
	 */
	public function test_list_rows(): void {
		$post_id = $this->series();
		$fields  = Rest_Fields::get_instance();
		$with    = Overrides::get_instance()->save( $post_id, '20200113T190000' );

		$this->rename( $post_id, 'Mystery Readers' );
		wp_update_post(
			array(
				'ID'           => $with,
				'post_excerpt' => 'Own excerpt.',
			)
		);

		$this->assertSame(
			array( 'title' => 'Book Club' ),
			$fields->rest_fields( $this->row( $post_id, self::PAST ) )
		);
		$this->assertSame( array(), $fields->rest_fields( $this->row( $post_id, self::FUTURE ) ) );

		$row = $fields->rest_fields( $this->row( $post_id, '20200113T190000' ) );

		$this->assertSame( 'Book Club', $row['title'], 'An occurrence with other values of its own.' );
		$this->assertSame( 'Own excerpt.', $row['excerpt'] );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wp/v2/gatherpress_events' );

		$request->set_param( 'context', 'edit' );
		$request->set_param( '_fields', 'id,title' );

		$data = Event_Query::get_instance()->rest_prepare_occurrence(
			new WP_REST_Response( array( 'title' => array( 'rendered' => 'Book Club' ) ) ),
			$this->row( $post_id, self::PAST ),
			$request
		)->get_data();

		$this->assertSame( 'Mystery Readers', $data['title']['rendered'] );

		wp_set_current_user( 0 );
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_password' => 'secret',
			)
		);
		$this->assertSame(
			array(),
			$fields->rest_fields( $this->row( $post_id, self::PAST ) ),
			'Behind a password.'
		);
	}

	/**
	 * The editor is told which title a rename left, and nobody else is.
	 *
	 * @since TBD
	 *
	 * @covers ::register_rest_field
	 * @covers ::get_value
	 *
	 * @return void
	 */
	public function test_rest_field(): void {
		global $wp_rest_additional_fields;

		$post_id = $this->series();
		$path    = '/wp/v2/gatherpress_events/' . $post_id;

		// Another test may have started REST already, so the field is taken out and registered here.
		unset( $wp_rest_additional_fields[ Event::POST_TYPE ][ Titles::REST_FIELD ] );
		Titles::get_instance()->register_rest_field();
		$this->assertArrayHasKey( Titles::REST_FIELD, $wp_rest_additional_fields[ Event::POST_TYPE ] );

		$this->assertArrayNotHasKey(
			Titles::REST_FIELD,
			rest_do_request( new WP_REST_Request( 'GET', $path ) )->get_data()
		);
		$this->rename( $post_id, 'Mystery Readers' );
		$this->assertNull( Titles::get_instance()->get_value( array( 'id' => $post_id ) ) );
		$this->assertNull( Titles::get_instance()->get_value( array() ) );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', $path );

		$request->set_param( 'title', 'Crime Club' );
		$this->assertSame(
			get_post_meta( $post_id, Titles::META_KEY, true ),
			rest_do_request( $request )->get_data()[ Titles::REST_FIELD ]
		);
	}

	/**
	 * Renaming the past replaces the title the last rename left, and no earlier one.
	 *
	 * @since TBD
	 *
	 * @covers ::route
	 * @covers ::rename_past
	 * @covers ::remove
	 *
	 * @return void
	 */
	public function test_rename_past(): void {
		$post_id = $this->series();
		$send    = static function ( string $title, string $until ) use ( $post_id ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/gatherpress/v1/event/rename-past-occurrences' );

			$request->set_param( 'post_id', $post_id );
			$request->set_param( 'title', $title );
			$request->set_param( 'until', $until );

			return rest_do_request( $request );
		};

		$this->keep( $post_id, 'Reading Circle', '2020-01-10 00:00:00' );
		$this->rename( $post_id, 'Mystery Readers' );

		$until = Titles::kept( $post_id )['until'];

		$this->assertSame(
			401,
			$send( 'Book Club', $until )->get_status(),
			'Only for someone who can edit the event.'
		);

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An older modified date, which saving would replace.
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		$refuse = static fn( mixed $check, int $id, string $key ): mixed => Titles::META_KEY === $key ? false : $check;

		add_filter( 'delete_post_metadata', $refuse, 10, 3 );
		$this->assertSame( 500, $send( 'Book Club', $until )->get_status(), 'The database refused.' );
		remove_filter( 'delete_post_metadata', $refuse );

		$this->assertSame(
			409,
			$send( 'Book Club', '2020-01-10 00:00:00' )->get_status(),
			'An earlier time the event had this title.'
		);
		$this->assertSame( 409, $send( 'Reading Circle', $until )->get_status(), 'Another title at that time.' );

		$sent = $send( 'Book Club', $until );

		$this->assertSame( 200, $sent->get_status() );
		$this->assertSame( array( 'title' => 'Mystery Readers' ), $sent->get_data() );
		$this->assertSame( 'Reading Circle', $this->title_of( $post_id, self::PAST ) );
		$this->assertSame( 'Mystery Readers', $this->title_of( $post_id, '20200113T190000' ) );
		$this->assertGreaterThan( '2020-01-01 00:00:00', get_post( $post_id )->post_modified_gmt );

		$this->assertSame( 409, $send( 'Book Club', $until )->get_status(), 'The same request again.' );
		$this->assertSame( 'Reading Circle', $this->title_of( $post_id, self::PAST ) );

		delete_post_meta( $post_id, Titles::META_KEY );
		$this->assertSame( 409, $send( 'Book Club', $until )->get_status(), 'An event that keeps no title.' );
	}
}
