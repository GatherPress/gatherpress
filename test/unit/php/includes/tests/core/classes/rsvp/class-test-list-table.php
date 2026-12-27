<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\List_Table.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Check_In_Controls;
use GatherPress\Core\Rsvp\Flag\Check_In;
use GatherPress\Core\Rsvp\Flag\Check_In_Registry;
use GatherPress\Core\Rsvp\Flag\No_Show;
use GatherPress\Core\Rsvp\List_Table;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Identity_Type;
use GatherPress\Core\Rsvp\Response\Provider\Base as Provider;
use GatherPress\Core\Rsvp\Response\Provider_Registry;
use GatherPress\Core\Rsvp\Response\State;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Setup;
use GatherPress\Core\Rsvp\Storage;
use GatherPress\Tests\Base;
use GatherPress\Tests\Core\Rsvp\Flag\Test_Checked_In_Online;
use PMC\Unit_Test\Utility;
use WP_Error;
use WP_Screen;

/**
 * Class Test_List_Table.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\List_Table
 */
class Test_List_Table extends Base {

	/**
	 * The RSVP list table instance.
	 *
	 * @var List_Table
	 */
	private $list_table;

	/**
	 * Test event ID.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Test RSVP data.
	 *
	 * @var array
	 */
	private $rsvp;

	/**
	 * Set up test environment.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->list_table = new List_Table();

		// Create a test event.
		$this->event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Test Event',
				'post_name'   => 'test-event',
				'post_status' => 'publish',
			)
		);

		// Ensure permalinks are set up.
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		$wp_rewrite->flush_rules();

		// Create a test RSVP.
		$rsvp = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $this->event_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->rsvp                = (array) $rsvp;
		$this->rsvp['event_title'] = get_the_title( $this->event_id );
	}

	/**
	 * Tests the constructor.
	 *
	 * @covers ::__construct
	 * @return void
	 */
	public function test_construct(): void {
		$list_table = new List_Table();

		$this->assertInstanceOf(
			List_Table::class,
			$list_table,
			'Failed to assert instance is List_Table.'
		);
	}

	/**
	 * The table's `plural` and `singular` arguments are untranslated slugs,
	 * because `WP_List_Table` turns them into the table's CSS classes and the
	 * bulk-action nonce: a translated "RSVPs" would lose the
	 * `.wp-list-table.rsvps` admin styles in other languages (#2583).
	 *
	 * @since 0.37.0
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_construct_uses_untranslated_slugs(): void {
		$translate = static function ( string $translation, string $text, string $domain ): string {
			if ( 'gatherpress' === $domain && in_array( $text, array( 'RSVP', 'RSVPs' ), true ) ) {
				return 'Réservations';
			}

			return $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		$args = Utility::get_hidden_property( new List_Table(), '_args' );

		remove_filter( 'gettext', $translate, 10 );

		$this->assertSame( 'rsvps', $args['plural'], 'Failed to assert the plural argument is the rsvps slug.' );
		$this->assertSame( 'rsvp', $args['singular'], 'Failed to assert the singular argument is the rsvp slug.' );
	}

	/**
	 * The table defaults to the event post type and honors a `post_type`
	 * constructor argument (#1849).
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_construct_scopes_post_type(): void {
		$this->assertSame(
			Event::POST_TYPE,
			Utility::get_hidden_property( new List_Table(), 'post_type' ),
			'Table should default to the event post type.'
		);

		$scoped = new List_Table( array( 'post_type' => 'gatherpress_probe' ) );

		$this->assertSame(
			'gatherpress_probe',
			Utility::get_hidden_property( $scoped, 'post_type' ),
			'Table should honor the post_type constructor argument.'
		);
	}

	/**
	 * The table only counts RSVPs belonging to its scoped post type (#1849).
	 *
	 * @covers ::get_rsvp_count
	 *
	 * @return void
	 */
	public function test_get_rsvp_count_only_counts_scoped_post_type(): void {
		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
			)
		);

		$probe_id = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_probe',
				'post_status' => 'publish',
			)
		);

		$this->factory->comment->create(
			array(
				'comment_post_ID' => $probe_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		// One RSVP on the probe post plus the event RSVP from set_up().
		$scoped = new List_Table( array( 'post_type' => 'gatherpress_probe' ) );

		$this->assertSame(
			1,
			Utility::invoke_hidden_method( $scoped, 'get_rsvp_count' ),
			'Scoped table should only count RSVPs of its own post type.'
		);

		$this->assertSame(
			1,
			Utility::invoke_hidden_method( new List_Table(), 'get_rsvp_count' ),
			'Default table should only count event RSVPs.'
		);

		unregister_post_type( 'gatherpress_probe' );
	}

	/**
	 * The event column header uses the scoped post type's singular label (#1849).
	 *
	 * @covers ::get_columns
	 *
	 * @return void
	 */
	public function test_get_columns_uses_scoped_post_type_label(): void {
		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
				'labels'   => array(
					'name'          => 'Probes',
					'singular_name' => 'Probe',
				),
			)
		);

		$scoped = new List_Table( array( 'post_type' => 'gatherpress_probe' ) );

		$this->assertSame(
			'Probe',
			$scoped->get_columns()['event'],
			'Event column header should use the scoped post type singular label.'
		);

		$this->assertSame(
			'Event',
			( new List_Table() )->get_columns()['event'],
			'Event column header should default to the event post type singular label.'
		);

		unregister_post_type( 'gatherpress_probe' );
	}

	/**
	 * Tests get_columns method.
	 *
	 * @covers ::get_columns
	 * @return void
	 */
	public function test_get_columns(): void {
		$columns = $this->list_table->get_columns();

		$this->assertIsArray(
			$columns,
			'Failed to assert get_columns returns an array.'
		);
		$this->assertArrayHasKey(
			'attendee',
			$columns,
			'Failed to assert columns contain attendee.'
		);
		$this->assertArrayHasKey(
			'response',
			$columns,
			'Failed to assert columns contain response.'
		);
		$this->assertArrayHasKey(
			'event',
			$columns,
			'Failed to assert columns contain event.'
		);
		$this->assertArrayHasKey(
			'approved',
			$columns,
			'Failed to assert columns contain approved.'
		);
		$this->assertArrayHasKey(
			'date',
			$columns,
			'Failed to assert columns contain date.'
		);
	}

	/**
	 * Tests get_hideable_columns method.
	 *
	 * @covers ::get_hideable_columns
	 * @return void
	 */
	public function test_get_hideable_columns(): void {
		$hideable = $this->list_table->get_hideable_columns();

		$this->assertIsArray(
			$hideable,
			'Failed to assert get_hideable_columns returns an array.'
		);
		$this->assertArrayNotHasKey(
			'attendee',
			$hideable,
			'Failed to assert attendee column is not hideable.'
		);
	}

	/**
	 * Tests get_hidden_columns method without screen.
	 *
	 * @covers ::get_hidden_columns
	 * @return void
	 */
	public function test_get_hidden_columns_no_screen(): void {
		$hidden = $this->list_table->get_hidden_columns();

		$this->assertIsArray(
			$hidden,
			'Failed to assert get_hidden_columns returns an array.'
		);
	}

	/**
	 * Tests get_hidden_columns method with screen.
	 *
	 * @covers ::get_hidden_columns
	 * @return void
	 */
	public function test_get_hidden_columns_with_screen(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );

		$hidden = $this->list_table->get_hidden_columns();

		$this->assertIsArray(
			$hidden,
			'Failed to assert get_hidden_columns returns an array with screen.'
		);
	}

	/**
	 * Tests column_default method for event column.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_event(): void {
		$event_col = $this->list_table->column_default( $this->rsvp, 'event' );

		$this->assertStringContainsString(
			'Test Event',
			$event_col,
			'Failed to assert event column contains event title.'
		);
	}

	/**
	 * Tests column_default method for approved column.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_approved(): void {
		$this->rsvp['comment_approved'] = '1';
		$approved_col                   = $this->list_table->column_default( $this->rsvp, 'approved' );

		$this->assertStringContainsString(
			'Approved',
			$approved_col,
			'Failed to assert approved column shows Approved status.'
		);

		$this->rsvp['comment_approved'] = '0';
		$approved_col                   = $this->list_table->column_default( $this->rsvp, 'approved' );

		$this->assertStringContainsString(
			'Pending',
			$approved_col,
			'Failed to assert approved column shows Pending status.'
		);

		$this->rsvp['comment_approved'] = 'spam';
		$approved_col                   = $this->list_table->column_default( $this->rsvp, 'approved' );

		$this->assertStringContainsString(
			'Spam',
			$approved_col,
			'Failed to assert approved column shows Spam status.'
		);
	}

	/**
	 * Tests column_default method for date column.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_date(): void {
		$date_col = $this->list_table->column_default( $this->rsvp, 'date' );

		$this->assertNotEmpty(
			$date_col,
			'Failed to assert date column is not empty.'
		);

		$comment_id = (int) $this->rsvp['comment_ID'];

		$this->assertSame(
			sprintf(
				'%1$s at %2$s',
				get_comment_date( 'Y/m/d', $comment_id ),
				get_comment_date( 'g:i a', $comment_id )
			),
			$date_col,
			'Failed to assert date column uses the translatable date and time formats.'
		);
	}

	/**
	 * Tests column_default method for response column with no terms.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_response_no_terms(): void {
		$response_col = $this->list_table->column_default( $this->rsvp, 'response' );

		$this->assertSame(
			'-',
			$response_col,
			'Failed to assert response column shows dash when no terms.'
		);
	}

	/**
	 * Tests column_default method for response column with attending.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_response_attending(): void {
		$row = $this->with_state( $this->make_user_rsvp( Status::ATTENDING ) );

		$this->assertSame(
			'Attending',
			$this->list_table->column_default( $row, 'response' ),
			'Failed to assert response column shows Attending.'
		);
	}

	/**
	 * Tests column_default method for response column with not attending.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_response_not_attending(): void {
		$row = $this->with_state( $this->make_user_rsvp( Status::NOT_ATTENDING ) );

		$this->assertSame(
			'Not Attending',
			$this->list_table->column_default( $row, 'response' ),
			'Failed to assert response column shows Not Attending.'
		);
	}

	/**
	 * An RSVP a schedule change moved or canceled says so in the response column.
	 *
	 * @since TBD
	 *
	 * @covers ::column_default
	 *
	 * @return void
	 */
	public function test_column_default_response_schedule_change(): void {
		$comment_id = $this->make_user_rsvp( Status::ATTENDING );
		$column     = fn(): string => $this->list_table->column_default( $this->with_state( $comment_id ), 'response' );

		wp_delete_object_term_relationships( $comment_id, Status::TAXONOMY );
		$this->assertSame( '-', $column() );

		$this->set_comment_status( $comment_id, Schedule_Change::MOVED );
		$this->assertSame( 'Moved to another occurrence', $column() );

		$this->set_comment_status( $comment_id, Schedule_Change::CANCELED );
		$this->assertSame( 'Canceled with its occurrence', $column() );
	}

	/**
	 * An RSVP a schedule change moved or canceled is listed as a record, which can only be deleted.
	 *
	 * @since TBD
	 *
	 * @covers ::column_attendee
	 * @covers ::process_bulk_action
	 * @covers ::single_row
	 * @covers ::get_rsvps
	 * @covers ::get_views
	 *
	 * @return void
	 */
	public function test_records(): void {
		$comment_id = $this->make_user_rsvp( Status::ATTENDING );

		$this->set_comment_status( $comment_id, Schedule_Change::MOVED );
		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$rows = array_column( Utility::invoke_hidden_method( $this->list_table, 'get_rsvps' ), null, 'comment_ID' );
		$row  = $rows[ $comment_id ];
		$html = $this->list_table->column_attendee( $row );

		$this->assertStringContainsString( 'action=delete', $html );
		$this->assertStringNotContainsString( 'action=approve', $html );
		$this->assertStringNotContainsString( 'action=unapprove', $html );
		$this->assertStringNotContainsString( 'action=spam', $html );

		ob_start();
		$this->list_table->single_row( $row );
		$this->assertStringContainsString( Schedule_Change::MOVED, (string) ob_get_clean() );

		$_REQUEST['gatherpress_rsvp_id'] = array( $comment_id );
		$_REQUEST['action']              = 'approve';

		$this->set_post_params(
			array(
				'_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ),
			)
		);

		$result = $this->list_table->process_bulk_action();

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );

		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( Schedule_Change::MOVED, get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Tests column_default method for response column with waiting list.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_response_waiting_list(): void {
		$row = $this->with_state( $this->make_user_rsvp( Status::WAITING_LIST ) );

		$this->assertSame(
			'Waiting List',
			$this->list_table->column_default( $row, 'response' ),
			'Failed to assert response column shows Waiting List.'
		);
	}

	/**
	 * Tests column_default method for unknown column.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_unknown_column(): void {
		$this->rsvp['custom_column'] = 'custom value';
		$result                      = $this->list_table->column_default( $this->rsvp, 'custom_column' );

		$this->assertSame(
			'custom value',
			$result,
			'Failed to assert unknown column returns item value.'
		);

		$result = $this->list_table->column_default( $this->rsvp, 'nonexistent_column' );

		$this->assertSame(
			'-',
			$result,
			'Failed to assert nonexistent column returns dash.'
		);
	}

	/**
	 * Tests column_cb method.
	 *
	 * @covers ::column_cb
	 * @return void
	 */
	public function test_column_cb(): void {
		$cb_col = $this->list_table->column_cb( $this->rsvp );

		$this->assertStringContainsString(
			'type="checkbox"',
			$cb_col,
			'Failed to assert checkbox column contains checkbox input.'
		);
		$this->assertStringContainsString(
			'gatherpress_rsvp_id[]',
			$cb_col,
			'Failed to assert checkbox has correct name.'
		);
		$this->assertStringContainsString(
			(string) $this->rsvp['comment_ID'],
			$cb_col,
			'Failed to assert checkbox has comment ID as value.'
		);
		$this->assertStringContainsString(
			sprintf( 'for="cb-select-%d"', $this->rsvp['comment_ID'] ),
			$cb_col,
			'Failed to assert label is associated with the checkbox.'
		);
		$this->assertStringContainsString(
			sprintf( 'id="cb-select-%d"', $this->rsvp['comment_ID'] ),
			$cb_col,
			'Failed to assert checkbox carries the id the label points at.'
		);
		$this->assertStringContainsString(
			'screen-reader-text',
			$cb_col,
			'Failed to assert label text is visually hidden.'
		);
		$this->assertStringContainsString(
			sprintf( 'Select %s', $this->rsvp['comment_author'] ),
			$cb_col,
			'Failed to assert label names the attendee the checkbox selects.'
		);
	}

	/**
	 * Tests column_cb labels registered users by their display name.
	 *
	 * @covers ::column_cb
	 * @covers ::get_attendee_name
	 * @return void
	 */
	public function test_column_cb_registered_user(): void {
		$user_id = $this->factory->user->create( array( 'display_name' => 'Registered Attendee' ) );
		$row     = $this->with_state( $this->make_user_rsvp( null, array( 'user_id' => $user_id ) ) );

		$cb_col = $this->list_table->column_cb( $row );

		$this->assertStringContainsString(
			'Select Registered Attendee',
			$cb_col,
			'Failed to assert label uses the registered user\'s display name.'
		);
	}

	/**
	 * Tests column_cb falls back to the submitted author name when the
	 * stored user ID no longer resolves to an account.
	 *
	 * @covers ::column_cb
	 * @covers ::get_attendee_name
	 * @return void
	 */
	public function test_column_cb_stale_user_id(): void {
		$rsvp            = $this->rsvp;
		$rsvp['user_id'] = 999999; // No such user.

		$cb_col = $this->list_table->column_cb( $rsvp );

		$this->assertStringContainsString(
			sprintf( 'Select %s', $this->rsvp['comment_author'] ),
			$cb_col,
			'Failed to assert a stale user ID falls back to the submitted author name.'
		);
	}

	/**
	 * Tests column_cb never renders an empty attendee name.
	 *
	 * @covers ::column_cb
	 * @covers ::get_attendee_name
	 * @return void
	 */
	public function test_column_cb_unknown_attendee(): void {
		$rsvp                   = $this->rsvp;
		$rsvp['comment_author'] = '';
		$rsvp['user_id']        = 0;

		$cb_col = $this->list_table->column_cb( $rsvp );

		$this->assertStringContainsString(
			'Select Unknown',
			$cb_col,
			'Failed to assert an empty name resolution falls back to "Unknown".'
		);
	}

	/**
	 * Tests column_attendee method.
	 *
	 * @covers ::column_attendee
	 * @return void
	 */
	public function test_column_attendee(): void {
		$attendee_col = $this->list_table->column_attendee( $this->rsvp );

		$this->assertStringContainsString(
			$this->rsvp['comment_author'],
			$attendee_col,
			'Failed to assert attendee column contains author name.'
		);
	}

	/**
	 * Tests column_attendee method with user.
	 *
	 * @covers ::column_attendee
	 * @return void
	 */
	public function test_column_attendee_with_user(): void {
		$user_id = $this->factory->user->create(
			array(
				'display_name' => 'Test User',
				'user_email'   => 'test@example.com',
			)
		);

		$row          = $this->with_state( $this->make_user_rsvp( null, array( 'user_id' => $user_id ) ) );
		$attendee_col = $this->list_table->column_attendee( $row );

		$this->assertStringContainsString(
			'Test User',
			$attendee_col,
			'Failed to assert attendee column contains user display name.'
		);

		$this->assertStringContainsString(
			'test@example.com',
			$attendee_col,
			'Failed to assert attendee column shows the account address.'
		);
	}

	/**
	 * Tests column_attendee method with approved RSVP.
	 *
	 * @covers ::column_attendee
	 * @return void
	 */
	public function test_column_attendee_approved(): void {
		$this->rsvp['comment_approved'] = '1';
		$attendee_col                   = $this->list_table->column_attendee( $this->rsvp );

		$this->assertStringContainsString(
			'Unapprove',
			$attendee_col,
			'Failed to assert attendee column contains Unapprove action for approved RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Approve<',
			$attendee_col,
			'Failed to assert attendee column does not contain Approve action for approved RSVP.'
		);
		$this->assertStringNotContainsString(
			'check_in',
			$attendee_col,
			'Failed to assert check-in moved out of the row actions, to the Check-in column.'
		);
	}

	/**
	 * Tests column_attendee method with pending RSVP.
	 *
	 * @covers ::column_attendee
	 * @return void
	 */
	public function test_column_attendee_pending(): void {
		$this->rsvp['comment_approved'] = '0';
		$attendee_col                   = $this->list_table->column_attendee( $this->rsvp );

		$this->assertStringContainsString(
			'>Approve<',
			$attendee_col,
			'Failed to assert attendee column contains Approve action for pending RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Check in<',
			$attendee_col,
			'Failed to assert attendee column does not contain Check in action for pending RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Not Checked In<',
			$attendee_col,
			'Failed to assert attendee column does not contain Not Checked In action for pending RSVP.'
		);
	}

	/**
	 * Tests column_attendee method with spam RSVP.
	 *
	 * @covers ::column_attendee
	 * @return void
	 */
	public function test_column_attendee_spam(): void {
		$this->rsvp['comment_approved'] = 'spam';
		$attendee_col                   = $this->list_table->column_attendee( $this->rsvp );

		$this->assertStringContainsString(
			'Not Spam',
			$attendee_col,
			'Failed to assert attendee column contains Not Spam action for spam RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Spam<',
			$attendee_col,
			'Failed to assert attendee column does not contain Spam action for spam RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Check in<',
			$attendee_col,
			'Failed to assert attendee column does not contain Check in action for spam RSVP.'
		);
		$this->assertStringNotContainsString(
			'>Not Checked In<',
			$attendee_col,
			'Failed to assert attendee column does not contain Not Checked In action for spam RSVP.'
		);
	}

	/**
	 * Tests get_bulk_actions method.
	 *
	 * @covers ::get_bulk_actions
	 * @return void
	 */
	public function test_get_bulk_actions(): void {
		// Set user with capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$actions = $this->list_table->get_bulk_actions();

		$this->assertIsArray(
			$actions,
			'Failed to assert get_bulk_actions returns an array.'
		);
		$this->assertArrayHasKey(
			'approve',
			$actions,
			'Failed to assert bulk actions contain approve.'
		);
		$this->assertArrayHasKey(
			'unapprove',
			$actions,
			'Failed to assert bulk actions contain unapprove.'
		);
		$this->assertArrayHasKey(
			'delete',
			$actions,
			'Failed to assert bulk actions contain delete.'
		);
	}

	/**
	 * Tests get_bulk_actions method without capability.
	 *
	 * @covers ::get_bulk_actions
	 * @return void
	 */
	public function test_get_bulk_actions_no_capability(): void {
		// Set user without capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		$actions = $this->list_table->get_bulk_actions();

		$this->assertEmpty(
			$actions,
			'Failed to assert bulk actions are empty without capability.'
		);
	}

	/**
	 * Tests single_row method.
	 *
	 * @covers ::single_row
	 * @return void
	 */
	public function test_single_row(): void {
		// Set user with capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		$this->list_table->single_row( $this->rsvp );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'<tr',
			$output,
			'Failed to assert single_row outputs tr element.'
		);
		$this->assertStringContainsString(
			'gatherpress-rsvp-' . $this->rsvp['comment_ID'],
			$output,
			'Failed to assert single_row outputs correct ID.'
		);
	}

	/**
	 * Tests single_row method with approved status.
	 *
	 * @covers ::single_row
	 * @return void
	 */
	public function test_single_row_approved(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->rsvp['comment_approved'] = '1';

		ob_start();
		$this->list_table->single_row( $this->rsvp );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'approved',
			$output,
			'Failed to assert single_row includes approved class.'
		);
	}

	/**
	 * Tests single_row method with spam status.
	 *
	 * @covers ::single_row
	 * @return void
	 */
	public function test_single_row_spam(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->rsvp['comment_approved'] = 'spam';

		ob_start();
		$this->list_table->single_row( $this->rsvp );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'spam',
			$output,
			'Failed to assert single_row includes spam class.'
		);
	}

	/**
	 * Tests single_row method with pending/unapproved status.
	 *
	 * @covers ::single_row
	 * @return void
	 */
	public function test_single_row_pending(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->rsvp['comment_approved'] = '0';

		ob_start();
		$this->list_table->single_row( $this->rsvp );
		$output = ob_get_clean();

		$this->assertStringContainsString(
			'unapproved',
			$output,
			'Failed to assert single_row includes unapproved class.'
		);
	}

	/**
	 * Tests single_row method without capability.
	 *
	 * @covers ::single_row
	 * @return void
	 */
	public function test_single_row_no_capability(): void {
		// Set user without capability.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		ob_start();
		$this->list_table->single_row( $this->rsvp );
		$output = ob_get_clean();

		$this->assertEmpty(
			$output,
			'Failed to assert single_row outputs nothing without capability.'
		);
	}

	/**
	 * Tests process_bulk_action method without nonce.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_no_nonce(): void {
		// Should not throw any errors.
		$this->list_table->process_bulk_action();

		$this->assertTrue(
			true,
			'Failed to assert process_bulk_action handles missing nonce gracefully.'
		);
	}

	/**
	 * Tests process_bulk_action with empty rsvp_ids.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_empty_ids(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		// Don't set any rsvp_ids - they'll be empty.

		// Should not throw any errors.
		$this->list_table->process_bulk_action();

		$this->assertTrue(
			true,
			'Failed to assert process_bulk_action handles empty rsvp_ids gracefully.'
		);
	}

	/**
	 * The check-in column shows the state's icon and name. An approved RSVP's
	 * cell is the dropdown's toggle and carries what the dropdown needs; another
	 * shows its state read-only, or a dash without one.
	 *
	 * @covers ::column_default
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::render_cell
	 *
	 * @return void
	 */
	public function test_column_default_checked_in(): void {
		$rsvp_id = (int) $this->rsvp['comment_ID'];

		$this->rsvp['comment_approved'] = '1';

		$cell = $this->list_table->column_default( $this->rsvp, 'checked_in' );

		$this->assertStringContainsString( sprintf( 'data-rsvp-id="%d"', $rsvp_id ), $cell );
		$this->assertStringContainsString( 'data-state="not-recorded"', $cell );
		$this->assertStringContainsString(
			sprintf( 'data-attendee="%s"', esc_attr( $this->rsvp['comment_author'] ) ),
			$cell,
			'Failed to assert the dropdown is named for the attendee.'
		);
		$this->assertStringContainsString(
			'class="components-button is-compact is-tertiary has-text has-icon">' .
			'<span class="dashicon dashicons dashicons-minus" aria-hidden="true"></span>Not recorded</button>',
			$cell,
			'Failed to assert the toggle shows the icon and name, as the dropdown renders it.'
		);
		$this->assertStringContainsString(
			sprintf( 'aria-label="Check-in for %s: Not recorded"', esc_attr( $this->rsvp['comment_author'] ) ),
			$cell,
			'Failed to assert the toggle is named for the attendee.'
		);

		( new No_Show( $rsvp_id ) )->add();

		$this->assertStringContainsString(
			'No-show</button>',
			$this->list_table->column_default( $this->rsvp, 'checked_in' ),
			'Failed to assert the column shows No-show.'
		);

		$this->rsvp['comment_approved'] = '0';

		$cell = $this->list_table->column_default( $this->rsvp, 'checked_in' );

		$this->assertStringContainsString(
			'<span class="dashicon dashicons dashicons-no-alt" aria-hidden="true"></span><span>No-show</span>',
			$cell,
			'Failed to assert a pending RSVP shows its state.'
		);
		$this->assertStringNotContainsString( '<button', $cell, 'Failed to assert a pending RSVP gets no toggle.' );
		$this->assertStringNotContainsString(
			'data-rsvp-id',
			$cell,
			'Failed to assert a pending RSVP gets no dropdown.'
		);

		Check_In_Registry::get_instance()->clear( $rsvp_id );

		$this->assertSame(
			'-',
			$this->list_table->column_default( $this->rsvp, 'checked_in' ),
			'Failed to assert a pending RSVP without a record shows a dash.'
		);
	}

	/**
	 * The check-in bulk actions are offered alongside the moderation ones.
	 *
	 * @covers ::get_bulk_actions
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::get_actions
	 *
	 * @return void
	 */
	public function test_get_bulk_actions_includes_check_in(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$actions = $this->list_table->get_bulk_actions();

		$this->assertSame( 'Check in', $actions['check_in-checked-in'] ?? null );
		$this->assertSame( 'Mark as no-show', $actions['check_in-no-show'] ?? null );
		$this->assertSame( 'Clear check-in', $actions['clear_check_in'] ?? null );
	}

	/**
	 * A check-in state a plugin registers shows in the column, actions and filter.
	 *
	 * @covers ::column_default
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::render_cell
	 * @covers ::get_bulk_actions
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::get_actions
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_a_registered_check_in_state_reaches_the_screen(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$registry   = Check_In_Registry::get_instance();
		$registered = $registry->get_all();
		$rsvp_id    = (int) $this->rsvp['comment_ID'];

		$registry->register( Test_Checked_In_Online::class );

		$this->rsvp['comment_approved'] = '1';

		$this->assertSame(
			'Check in online',
			$this->list_table->get_bulk_actions()['check_in-checked-in-online'] ?? null,
			'Failed to assert the state has a bulk action.'
		);
		$this->assertContains(
			'checked-in-online',
			wp_list_pluck( $registry->get_options(), 'value' ),
			'Failed to assert the filter and dropdown offer the state.'
		);

		Check_In_Controls::apply_action( $rsvp_id, 'check_in-checked-in-online' );

		$this->assertStringContainsString(
			'dashicons-laptoponclickalert1" aria-hidden="true"></span>Checked in online</button>',
			$this->list_table->column_default( $this->rsvp, 'checked_in' ),
			'Failed to assert the column shows the state.'
		);

		$registry->clear( $rsvp_id );
		Utility::set_and_get_hidden_property( $registry, 'states', $registered );
	}

	/**
	 * The check-in bulk actions skip an RSVP that is not approved, as the route does.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_skips_check_in_for_unapproved_rsvps(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$rsvp_id = (int) $this->rsvp['comment_ID'];

		wp_set_comment_status( $rsvp_id, 'hold' );

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );
		$_REQUEST['action']              = 'check_in-no-show';

		$this->list_table->process_bulk_action();

		$this->assertNull(
			Check_In_Registry::get_instance()->get_state( $rsvp_id ),
			'Failed to assert a pending RSVP is not marked as a no-show.'
		);

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );
	}

	/**
	 * The check-in bulk actions set each check-in state.
	 *
	 * @covers ::process_bulk_action
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::get_actions
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_sets_the_check_in_state(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$rsvp_id = (int) $this->rsvp['comment_ID'];

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$expected = array(
			'check_in-checked-in' => 'checked-in',
			'check_in-no-show'    => 'no-show',
			'check_in-unknown'    => 'no-show',
			'clear_check_in'      => null,
		);

		foreach ( $expected as $action => $slug ) {
			$_REQUEST['action'] = $action;

			$this->list_table->process_bulk_action();

			$state = Check_In_Registry::get_instance()->get_state( $rsvp_id );

			$this->assertSame(
				$slug,
				null === $state ? null : $state::SLUG,
				sprintf( 'Failed to assert the %s bulk action sets its state.', $action )
			);
		}

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );
	}

	/**
	 * The bulk form's own nonce, which is core's `bulk-<plural>` nonce, is
	 * accepted. Before #2062 only the comment-type nonce was, and since
	 * `WP_List_Table` emits its nonce under the same `_wpnonce` name, a browser
	 * submit was always rejected and the screen did nothing.
	 *
	 * @covers ::process_bulk_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_accepts_the_core_bulk_nonce(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$rsvp_id = (int) $this->rsvp['comment_ID'];

		wp_set_comment_status( $rsvp_id, 'approve' );

		// Derive the bulk nonce the same way process_bulk_action() does, so the
		// test stays honest if the list table's plural arg ever changes.
		$plural = Utility::get_hidden_property( $this->list_table, '_args' )['plural'];
		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( sprintf( 'bulk-%s', $plural ) ) ) );
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );
		$_REQUEST['action']              = 'unapprove';

		$this->list_table->process_bulk_action();

		$this->assertSame(
			'0',
			get_comment( $rsvp_id )->comment_approved,
			'Failed to assert the core bulk nonce authorizes a bulk action.'
		);

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );
	}

	/**
	 * An unrelated nonce is still refused.
	 *
	 * @covers ::process_bulk_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_refuses_an_unrelated_nonce(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$rsvp_id = (int) $this->rsvp['comment_ID'];

		wp_set_comment_status( $rsvp_id, 'approve' );

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( 'something-else' ) ) );
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );
		$_REQUEST['action']              = 'unapprove';

		$this->list_table->process_bulk_action();

		$this->assertSame(
			'1',
			get_comment( $rsvp_id )->comment_approved,
			'Failed to assert an unrelated nonce is refused.'
		);

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );
	}

	/**
	 * Tests get_views method.
	 *
	 * @covers ::get_views
	 * @covers ::get_current_class_attr
	 * @return void
	 */
	public function test_get_views(): void {
		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );

		$views = $this->list_table->get_views();

		$this->assertIsArray(
			$views,
			'Failed to assert get_views returns an array.'
		);
		$this->assertArrayHasKey(
			'all',
			$views,
			'Failed to assert views contain all.'
		);
	}

	/**
	 * Tests get_current_class_attr method.
	 *
	 * @covers ::get_current_class_attr
	 * @return void
	 */
	public function test_get_current_class_attr(): void {
		// Test when status matches current.
		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_current_class_attr',
			array( 'pending', 'pending' )
		);
		$this->assertEquals( ' class="current" aria-current="page"', $result );

		// Test when status does not match current.
		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_current_class_attr',
			array( 'pending', 'approved' )
		);
		$this->assertEquals( '', $result );

		// Test with 'all' status.
		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_current_class_attr',
			array( 'all', 'all' )
		);
		$this->assertEquals( ' class="current" aria-current="page"', $result );

		// Test with 'mine' status.
		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_current_class_attr',
			array( 'mine', 'spam' )
		);
		$this->assertEquals( '', $result );
	}

	/**
	 * Tests prepare_items method.
	 *
	 * @covers ::prepare_items
	 * @return void
	 */
	public function test_prepare_items(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items.'
		);
	}

	/**
	 * Tests register_column_options method without screen.
	 *
	 * @covers ::register_column_options
	 * @return void
	 */
	public function test_register_column_options_no_screen(): void {
		// Should not throw any errors.
		$this->list_table->register_column_options();

		$this->assertTrue(
			true,
			'Failed to assert register_column_options handles missing screen gracefully.'
		);
	}

	/**
	 * Tests register_column_options method with screen.
	 *
	 * @covers ::register_column_options
	 * @return void
	 */
	public function test_register_column_options_with_screen(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );

		$this->list_table->register_column_options();

		$this->assertTrue(
			true,
			'Failed to assert register_column_options works with screen.'
		);
	}

	/**
	 * Tests get_sortable_columns method.
	 *
	 * @covers ::get_sortable_columns
	 * @return void
	 */
	public function test_get_sortable_columns(): void {
		$sortable = Utility::invoke_hidden_method( $this->list_table, 'get_sortable_columns' );

		$this->assertIsArray(
			$sortable,
			'Failed to assert get_sortable_columns returns an array.'
		);
		$this->assertArrayHasKey(
			'attendee',
			$sortable,
			'Failed to assert sortable columns include attendee.'
		);
		$this->assertArrayHasKey(
			'response',
			$sortable,
			'Failed to assert sortable columns include response.'
		);
		$this->assertArrayHasKey(
			'event',
			$sortable,
			'Failed to assert sortable columns include event.'
		);
		$this->assertArrayHasKey(
			'approved',
			$sortable,
			'Failed to assert sortable columns include approved.'
		);
		$this->assertArrayHasKey(
			'date',
			$sortable,
			'Failed to assert sortable columns include date.'
		);
		$this->assertSame(
			array( 'date', true ),
			$sortable['date'],
			'Failed to assert date is the default sort column.'
		);
	}

	/**
	 * Tests process_bulk_action with approve action.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_approve(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment with pending status.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '0',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'1',
			$comment->comment_approved,
			'Failed to assert RSVP was approved.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with unapprove action.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_unapprove(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment with approved status.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '1',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'unapprove';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'0',
			$comment->comment_approved,
			'Failed to assert RSVP was unapproved.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with spam action.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_spam(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '1',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'spam';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'spam',
			$comment->comment_approved,
			'Failed to assert RSVP was marked as spam.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with unspam action.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_unspam(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment with spam status.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => 'spam',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'unspam';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'1',
			$comment->comment_approved,
			'Failed to assert RSVP was unmarked as spam.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with delete action.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_delete(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '1',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( 'gatherpress_rsvp_action' ) ) );
		$_REQUEST['action']              = 'delete';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertNull(
			$comment,
			'Failed to assert RSVP was deleted.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with single RSVP ID (not array).
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_single_id(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		// Create an RSVP comment.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '0',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = $rsvp_id;

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'1',
			$comment->comment_approved,
			'Failed to assert single RSVP ID was processed.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests process_bulk_action with no capability.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_no_capability(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );

		// Create an RSVP comment.
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '0',
			)
		);

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = array( $rsvp_id );

		$this->list_table->process_bulk_action();

		$comment = get_comment( $rsvp_id );
		$this->assertSame(
			'0',
			$comment->comment_approved,
			'Failed to assert RSVP was not processed without capability.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );
	}

	/**
	 * Tests get_views with post_id filter.
	 *
	 * @covers ::get_views
	 * @return void
	 */
	public function test_get_views_with_post_id(): void {
		$this->set_url_params(
			array(
				'_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ),
				'post_id'  => $this->post_id,
			)
		);

		$views = $this->list_table->get_views();

		$this->assertIsArray(
			$views,
			'Failed to assert get_views returns an array with post_id filter.'
		);
		$this->assertArrayHasKey(
			'all',
			$views,
			'Failed to assert views contain all with post_id filter.'
		);
	}

	/**
	 * Tests get_views with user_id filter.
	 *
	 * @covers ::get_views
	 * @return void
	 */
	public function test_get_views_with_user_id(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$this->set_url_params(
			array(
				'_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ),
				'user_id'  => $user_id,
			)
		);

		$views = $this->list_table->get_views();

		$this->assertIsArray(
			$views,
			'Failed to assert get_views returns an array with user_id filter.'
		);
		$this->assertArrayHasKey(
			'all',
			$views,
			'Failed to assert views contain all with user_id filter.'
		);
	}

	/**
	 * Tests column_default with unknown response.
	 *
	 * @covers ::column_default
	 * @return void
	 */
	public function test_column_default_response_unknown(): void {
		$comment_id = $this->make_user_rsvp();
		$term_id    = wp_insert_term( 'Unknown', Status::TAXONOMY, array( 'slug' => 'unknown_status' ) );

		wp_set_object_terms( $comment_id, $term_id['term_id'], Status::TAXONOMY );

		$this->assertSame(
			'-',
			$this->list_table->column_default( $this->with_state( $comment_id ), 'response' ),
			'Failed to assert unknown response returns dash.'
		);
	}

	/**
	 * Tests get_views with status filter.
	 *
	 * @covers ::get_views
	 * @return void
	 */
	public function test_get_views_with_status_filter(): void {
		$this->set_url_params(
			array(
				'_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ),
				'status'   => 'attending',
			)
		);

		$views = $this->list_table->get_views();

		$this->assertIsArray( $views, 'Failed to assert get_views returns an array with status filter.' );
	}

	/**
	 * Tests process_bulk_action with delete action and invalid nonce.
	 *
	 * @covers ::process_bulk_action
	 * @return void
	 */
	public function test_process_bulk_action_delete_with_invalid_nonce(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( '_wpnonce' => 'invalid_nonce' ) );
		$_REQUEST['gatherpress_rsvp_id'] = array( $this->rsvp['comment_ID'] );
		$_REQUEST['action']              = 'delete';

		$this->list_table->process_bulk_action();

		// Verify comment still exists since nonce was invalid.
		$comment = get_comment( $this->rsvp['comment_ID'] );
		$this->assertNotNull( $comment, 'Failed to assert comment still exists after delete with invalid nonce.' );

		unset( $_REQUEST['gatherpress_rsvp_id'], $_REQUEST['action'] );
	}

	/**
	 * Tests prepare_items with text search.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_text_search(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 's' => 'Test' ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with search.'
		);
	}

	/**
	 * Tests prepare_items with IP address search.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_ip_search(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 's' => '192.168.1.1' ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with IP search.'
		);
	}

	/**
	 * Tests prepare_items with user_id filter.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_user_id_filter(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$this->set_url_params( array( 'user_id' => $user_id ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with user_id filter.'
		);
	}

	/**
	 * Tests prepare_items with post_id filter.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_post_id_filter(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 'post_id' => $this->event_id ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with post_id filter.'
		);
	}

	/**
	 * Tests prepare_items with approved status filter.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_approved_status_filter(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 'status' => 'approved' ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with approved status filter.'
		);
	}

	/**
	 * Tests prepare_items with pending status filter.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_pending_status_filter(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 'status' => 'pending' ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with pending status filter.'
		);
	}

	/**
	 * Tests prepare_items with spam status filter.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_spam_status_filter(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params( array( 'status' => 'spam' ) );

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with spam status filter.'
		);
	}

	/**
	 * Tests prepare_items with custom orderby and order.
	 *
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_prepare_items_with_custom_order(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$this->set_url_params(
			array(
				'orderby' => 'comment_author',
				'order'   => 'ASC',
			)
		);

		$this->list_table->prepare_items();

		$this->assertIsArray(
			$this->list_table->items,
			'Failed to assert items is an array after prepare_items with custom order.'
		);
	}

	/**
	 * Tests get_rsvps with null per_page parameter.
	 *
	 * Covers: Fallback to DEFAULT_PER_PAGE when per_page is null.
	 *
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_get_rsvps_null_per_page(): void {
		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvps',
			array( null, 1 )
		);

		$this->assertIsArray(
			$result,
			'Failed to assert get_rsvps returns an array with null per_page.'
		);
	}

	/**
	 * Tests get_rsvp_count method directly.
	 *
	 * Covers get_rsvp_count method (private method).
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count(): void {
		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer.'
		);
		$this->assertGreaterThanOrEqual(
			0,
			$count,
			'Failed to assert get_rsvp_count returns a non-negative number.'
		);
	}

	/**
	 * Tests get_rsvp_count with user_id filter.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_user_id_filter(): void {
		$user_id = $this->factory->user->create();

		$this->set_url_params( array( 'user_id' => $user_id ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with user_id filter.'
		);
	}

	/**
	 * Tests get_rsvp_count with search parameter.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_search(): void {
		$this->set_url_params( array( 's' => 'test search' ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with search.'
		);
	}

	/**
	 * Tests get_rsvp_count with post_id filter.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_post_id_filter(): void {
		$this->set_url_params( array( 'post_id' => $this->event_id ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with post_id filter.'
		);
	}

	/**
	 * Tests get_rsvp_count with approved status filter.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_approved_status(): void {
		$this->set_url_params( array( 'status' => 'approved' ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with approved status filter.'
		);
	}

	/**
	 * Tests get_rsvp_count with spam status filter.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_spam_status(): void {
		$this->set_url_params( array( 'status' => 'spam' ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with spam status filter.'
		);
	}

	/**
	 * Tests get_rsvp_count with pending status filter.
	 *
	 * Covers: Sets args['status'] to 'hold' for pending status in get_rsvp_count.
	 *
	 * @covers ::get_rsvp_count
	 * @return void
	 */
	public function test_get_rsvp_count_with_pending_status(): void {
		$this->set_url_params( array( 'status' => 'pending' ) );

		$count = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvp_count'
		);

		$this->assertIsInt(
			$count,
			'Failed to assert get_rsvp_count returns an integer with pending status filter.'
		);
	}

	/**
	 * Tests get_views with valid post_id filter.
	 *
	 * Covers: post_id filter handling in get_views.
	 *
	 * @covers ::get_views
	 * @return void
	 */
	public function test_get_views_with_valid_post_id_filter(): void {
		$this->set_url_params(
			array(
				'_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ),
				'post_id'  => $this->event_id,
			)
		);

		$views = $this->list_table->get_views();

		$this->assertIsArray(
			$views,
			'Failed to assert get_views returns an array with valid post_id filter.'
		);

		// Verify that post_id is included in the view URLs.
		$this->assertStringContainsString(
			'post_id=' . $this->event_id,
			$views['all'],
			'Failed to assert all view contains post_id parameter.'
		);
	}

	/**
	 * Tests get_rsvps with pending status filter.
	 *
	 * Covers: Sets args['status'] to 'hold' for pending status.
	 *
	 * @covers ::get_rsvps
	 * @return void
	 */
	public function test_get_rsvps_with_pending_status(): void {
		$this->set_url_params( array( 'status' => 'pending' ) );

		$result = Utility::invoke_hidden_method(
			$this->list_table,
			'get_rsvps',
			array( 10, 1 )
		);

		$this->assertIsArray(
			$result,
			'Failed to assert get_rsvps returns an array with pending status filter.'
		);
	}

	/**
	 * Create an RSVP comment on the test event and return its ID.
	 *
	 * @return int
	 */
	private function make_rsvp_comment(): int {
		return $this->factory->comment->create(
			array(
				'comment_post_ID' => $this->event_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
	}

	/**
	 * The type column renders the label of the state's provider: the stamped term
	 * when it is registered, otherwise the one inferred from the comment's user or
	 * author email. An RSVP that resolves to no provider renders a dash.
	 *
	 * @covers ::column_default
	 *
	 * @return void
	 */
	public function test_column_default_type(): void {
		$user_label  = Provider_Registry::get_instance()->get( 'user' )::get_label();
		$email_label = Provider_Registry::get_instance()->get( 'email' )::get_label();

		// A stamped provider term renders its label.
		$stamped = $this->make_user_rsvp();
		wp_set_object_terms( $stamped, 'user', Provider::TAXONOMY );

		$this->assertSame(
			$user_label,
			$this->list_table->column_default( $this->with_state( $stamped ), 'type' ),
			'A stamped provider term renders its label.'
		);

		// An unregistered term is ignored, and the provider is inferred from the comment.
		wp_set_object_terms( $stamped, 'mystery-provider', Provider::TAXONOMY );

		$this->assertSame(
			$user_label,
			$this->list_table->column_default( $this->with_state( $stamped ), 'type' ),
			'An unregistered provider term falls back to the comment.'
		);

		// No term: a user id infers the user provider.
		$this->assertSame(
			$user_label,
			$this->list_table->column_default( $this->with_state( $this->make_user_rsvp() ), 'type' ),
			'A user id infers the user provider when no term is stamped.'
		);

		// No term: a valid author email infers the email provider (the open/email form stamps none).
		$guest = $this->make_user_rsvp(
			null,
			array(
				'user_id'              => 0,
				'comment_author_email' => 'guest@example.test',
			)
		);

		$this->assertSame(
			$email_label,
			$this->list_table->column_default( $this->with_state( $guest ), 'type' ),
			'A valid author email infers the email provider when no term is stamped.'
		);

		// Nothing to resolve from: no state, so a dash.
		$orphan = $this->make_user_rsvp(
			null,
			array(
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);

		$this->assertSame(
			'-',
			$this->list_table->column_default( $this->with_state( $orphan ), 'type' ),
			'An RSVP without a resolvable provider renders a dash.'
		);

		// A row a filter or a caller built without a state reads the provider from the comment.
		$this->assertSame(
			$user_label,
			$this->list_table->column_default( array( 'comment_ID' => $stamped ), 'type' ),
			'A row without a state still shows its provider.'
		);

		$this->assertSame(
			'-',
			$this->list_table->column_default( array(), 'type' ),
			'A row without a comment renders a dash.'
		);
	}

	/**
	 * A screen passed to the constructor is the one the table binds its column
	 * hooks to, instead of whatever screen the request is currently on.
	 *
	 * @since 0.36.0
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_construct_with_screen(): void {
		$screen_id  = 'gatherpress_event_page_gatherpress_rsvp';
		$list_table = new List_Table( array( 'screen' => $screen_id ) );

		$this->assertSame(
			$screen_id,
			$list_table->screen->id,
			'The table adopts the screen named in the constructor arguments.'
		);
		$this->assertSame(
			0,
			has_filter( sprintf( 'manage_%s_columns', $screen_id ), array( $list_table, 'get_columns' ) ),
			'The column hooks bind to the screen named in the constructor arguments.'
		);
	}

	/**
	 * A stored per-page preference that is not a positive integer would divide
	 * the total by a non-positive number, so it falls back to the default.
	 *
	 * @since 0.36.0
	 * @covers ::prepare_items
	 *
	 * @return void
	 */
	public function test_prepare_items_falls_back_to_default_per_page(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );
		update_user_meta( $user_id, sprintf( '%s_per_page', Rsvp::COMMENT_TYPE ), -5 );

		$this->list_table->prepare_items();

		$this->assertSame(
			List_Table::DEFAULT_PER_PAGE,
			$this->list_table->get_pagination_arg( 'per_page' ),
			'A stored preference below one falls back to the default page size.'
		);
	}

	/**
	 * An RSVP row outlives the post it points at, so a deleted event renders the
	 * stored title as text, or a dash when nothing is left of it.
	 *
	 * @since 0.36.0
	 * @covers ::column_default
	 *
	 * @return void
	 */
	public function test_column_default_event_deleted(): void {
		$item = $this->rsvp;

		wp_delete_post( $this->event_id, true );

		$item['event_title'] = 'Deleted Event';

		$this->assertSame(
			'Deleted Event',
			$this->list_table->column_default( $item, 'event' ),
			'A deleted event renders the stored title without a link.'
		);

		$item['event_title'] = '';

		$this->assertSame(
			'-',
			$this->list_table->column_default( $item, 'event' ),
			'A deleted event with no stored title renders a dash.'
		);
	}

	/**
	 * Core stores comment statuses this table has no label for, and a row can
	 * arrive without the field at all; both render a dash.
	 *
	 * @since 0.36.0
	 * @covers ::column_default
	 *
	 * @return void
	 */
	public function test_column_default_approved_unlabeled_status(): void {
		$item                     = $this->rsvp;
		$item['comment_approved'] = 'trash';

		$this->assertSame(
			'-',
			$this->list_table->column_default( $item, 'approved' ),
			'A status the table has no label for renders a dash.'
		);

		unset( $item['comment_approved'] );

		$this->assertSame(
			'-',
			$this->list_table->column_default( $item, 'approved' ),
			'A row carrying no status at all renders a dash.'
		);
	}

	/**
	 * An unfiltered request reports no event.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_post_id
	 *
	 * @return void
	 */
	public function test_get_filtered_post_id_unfiltered(): void {
		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_post_id' ),
			'Failed to assert an unfiltered request reports no event.'
		);
	}

	/**
	 * The filter control submits the event as `post_id`.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_post_id
	 *
	 * @return void
	 */
	public function test_get_filtered_post_id_reads_post_id(): void {
		$this->set_url_params( array( 'post_id' => (string) $this->event_id ) );

		$this->assertSame(
			$this->event_id,
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_post_id' ),
			'Failed to assert the requested event is read from post_id.'
		);
	}

	/**
	 * An unfiltered request reports no responses.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_responses
	 *
	 * @return void
	 */
	public function test_get_filtered_responses_unfiltered(): void {
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_responses' ),
			'Failed to assert an unfiltered request reports no responses.'
		);
	}

	/**
	 * A response parameter that is not a string is ignored.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_responses
	 *
	 * @return void
	 */
	public function test_get_filtered_responses_ignores_a_non_string(): void {
		// `response[]=attending` arrives as an array, which filter_input() reads as false.
		$this->set_url_params( array( 'response' => false ) );

		$this->assertSame(
			array(),
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_responses' ),
			'Failed to assert an array response parameter is ignored.'
		);
	}

	/**
	 * Several responses arrive as one comma-separated parameter.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_responses
	 *
	 * @return void
	 */
	public function test_get_filtered_responses_reads_a_list(): void {
		$this->set_url_params(
			array(
				'response' => sprintf(
					'%s,%s',
					Status::ATTENDING->value,
					Status::WAITING_LIST->value
				),
			)
		);

		$this->assertSame(
			array( Status::ATTENDING->value, Status::WAITING_LIST->value ),
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_responses' ),
			'Failed to assert every requested response is read.'
		);
	}

	/**
	 * A status the enum does not carry is dropped rather than queried.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_responses
	 *
	 * @return void
	 */
	public function test_get_filtered_responses_drops_unknown_values(): void {
		// Otherwise a hand-edited URL could widen the filter to any term.
		$this->set_url_params( array( 'response' => sprintf( '%s,made-up', Status::ATTENDING->value ) ) );

		$this->assertSame(
			array( Status::ATTENDING->value ),
			Utility::invoke_hidden_method( $this->list_table, 'get_filtered_responses' ),
			'Failed to assert an unknown status is dropped.'
		);
	}

	/**
	 * An unfiltered request leaves the comment query alone.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::add_response_filter
	 *
	 * @return void
	 */
	public function test_add_response_filter_leaves_args_alone(): void {
		$args = array( 'number' => 20 );

		$this->assertSame(
			$args,
			Utility::invoke_hidden_method(
				$this->list_table,
				'add_response_filter',
				array( $args )
			),
			'Failed to assert an unfiltered request adds no taxonomy query.'
		);
	}

	/**
	 * A filtered request narrows the comment query by response term.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::add_response_filter
	 *
	 * @return void
	 */
	public function test_add_response_filter_adds_a_tax_query(): void {
		$this->set_url_params(
			array(
				'response' => sprintf(
					'%s,%s',
					Status::ATTENDING->value,
					Status::WAITING_LIST->value
				),
			)
		);

		$args = Utility::invoke_hidden_method(
			$this->list_table,
			'add_response_filter',
			array( array( 'number' => 20 ) )
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => Status::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array( Status::ATTENDING->value, Status::WAITING_LIST->value ),
				),
			),
			$args['tax_query'],
			'Failed to assert the requested responses become a taxonomy query.'
		);

		$this->assertSame(
			20,
			$args['number'],
			'Failed to assert the existing arguments survive the filter.'
		);
	}

	/**
	 * Each check-in state narrows the comment query, and joins a response
	 * filter rather than replacing it.
	 *
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::filter_query
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::get_filtered
	 *
	 * @return void
	 */
	public function test_check_in_filter_query(): void {
		$args = array( 'number' => 20 );

		$this->assertSame(
			$args,
			Check_In_Controls::filter_query( $args ),
			'Failed to assert an unfiltered request adds no taxonomy query.'
		);

		$_REQUEST['check_in'] = 'unknown';

		$this->assertSame(
			$args,
			Check_In_Controls::filter_query( $args ),
			'Failed to assert an unknown state adds no taxonomy query.'
		);

		$_REQUEST['check_in'] = 'no-show';

		$this->assertSame(
			array(
				array(
					'taxonomy' => '_gatherpress_rsvp_flag',
					'field'    => 'slug',
					'terms'    => 'no-show',
				),
				'relation' => 'AND',
			),
			Check_In_Controls::filter_query( $args )['tax_query'],
			'Failed to assert a flag state matches its flag.'
		);

		$_REQUEST['check_in'] = Check_In_Registry::NOT_RECORDED;
		$this->set_url_params( array( 'response' => Status::ATTENDING->value ) );

		$filtered = Check_In_Controls::filter_query(
			Utility::invoke_hidden_method( $this->list_table, 'add_response_filter', array( $args ) )
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => Status::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array( Status::ATTENDING->value ),
				),
				array(
					'taxonomy' => '_gatherpress_rsvp_flag',
					'field'    => 'slug',
					'terms'    => array( 'checked-in', 'no-show' ),
					'operator' => 'NOT IN',
				),
				'relation' => 'AND',
			),
			$filtered['tax_query'],
			'Failed to assert Not recorded excludes both flags and keeps the response filter.'
		);

		unset( $_REQUEST['check_in'] );
	}

	/**
	 * The check-in filter finds the RSVPs in each state.
	 *
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::filter_query
	 *
	 * @return void
	 */
	public function test_check_in_filter_finds_rsvps(): void {
		$rsvp_ids = array();
		$states   = array( Check_In::SLUG, No_Show::SLUG, Check_In_Registry::NOT_RECORDED );

		foreach ( $states as $state ) {
			$rsvp_ids[ $state ] = $this->factory->comment->create(
				array(
					'comment_post_ID' => $this->event_id,
					'comment_type'    => Rsvp::COMMENT_TYPE,
				)
			);
		}

		( new Check_In( $rsvp_ids[ Check_In::SLUG ] ) )->add();
		( new No_Show( $rsvp_ids[ No_Show::SLUG ] ) )->add();

		foreach ( $states as $state ) {
			$_REQUEST['check_in'] = $state;

			$found = Rsvp\Query::get_instance()->get_rsvps(
				Check_In_Controls::filter_query(
					array(
						'post_id' => $this->event_id,
						'fields'  => 'ids',
					)
				)
			);

			$this->assertContains( $rsvp_ids[ $state ], array_map( 'intval', $found ) );
			$this->assertCount(
				Check_In_Registry::NOT_RECORDED === $state ? 2 : 1,
				$found,
				sprintf( 'Failed to assert the %s filter finds only its RSVPs.', $state )
			);
		}

		unset( $_REQUEST['check_in'] );
	}

	/**
	 * The controls are written out, not left for script to create.
	 *
	 * The row has to be complete on the first paint; a mount point alone
	 * leaves the tablenav short until the footer script runs.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::extra_tablenav
	 * @covers ::render_event_field
	 * @covers ::render_response_toggle
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::render_filter
	 *
	 * @return void
	 */
	public function test_extra_tablenav_writes_the_controls(): void {
		$_REQUEST['check_in'] = 'no-show';

		$output = Utility::buffer_and_return(
			static function (): void {
				Utility::invoke_hidden_method(
					new List_Table(),
					'extra_tablenav',
					array( 'top' )
				);
			}
		);

		$this->assertStringContainsString(
			'id="gatherpress-rsvp-event"',
			$output,
			'Failed to assert the event field is written out.'
		);

		$this->assertStringContainsString(
			'<svg',
			$output,
			'Failed to assert the response toggle is written out.'
		);

		$this->assertStringContainsString(
			'Filter',
			$output,
			'Failed to assert the submit control is written out.'
		);

		$this->assertStringContainsString(
			Status::ATTENDING->value,
			$output,
			'Failed to assert the selectable responses reach the script.'
		);

		$this->assertStringContainsString(
			'class="gatherpress-rsvp-filters__check-in"',
			$output,
			'Failed to assert the check-in field is written out.'
		);

		$this->assertStringContainsString(
			'<option value="no-show" selected=\'selected\'>No-show</option>',
			$output,
			'Failed to assert the requested check-in state is selected.'
		);

		$this->assertStringContainsString(
			'data-check-in="no-show"',
			$output,
			'Failed to assert the requested check-in state reaches the script.'
		);

		unset( $_REQUEST['check_in'] );
	}

	/**
	 * The bottom tablenav renders nothing.
	 *
	 * A second copy carries the same controls and would show beside the first
	 * below 783px, where the stylesheet keeps the top group visible.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::extra_tablenav
	 *
	 * @return void
	 */
	public function test_extra_tablenav_renders_once(): void {
		$list_table = $this->list_table;

		$this->assertSame(
			'',
			Utility::buffer_and_return(
				static function () use ( $list_table ): void {
					Utility::invoke_hidden_method( $list_table, 'extra_tablenav', array( 'bottom' ) );
				}
			),
			'Failed to assert the bottom tablenav renders nothing.'
		);
	}

	/**
	 * The written event field is an empty, labeled text box.
	 *
	 * The selection's title is left to the script, which resolves it along
	 * with everything else it lists rather than costing a query here.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::render_event_field
	 *
	 * @return void
	 */
	public function test_render_event_field_is_written_empty(): void {
		$field = Utility::invoke_hidden_method( $this->list_table, 'render_event_field' );

		$this->assertStringContainsString(
			'id="gatherpress-rsvp-event"',
			$field,
			'Failed to assert the event field is written out.'
		);

		$this->assertStringNotContainsString(
			'value=',
			$field,
			'Failed to assert the field leaves its value to the script.'
		);
	}

	/**
	 * The written toggle announces what it is filtered to.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::render_response_toggle
	 * @covers ::get_response_label
	 *
	 * @return void
	 */
	public function test_render_response_toggle_announces_the_selection(): void {
		$list_table = $this->list_table;
		$toggle     = static fn( array $responses ): string => Utility::invoke_hidden_method(
			$list_table,
			'render_response_toggle',
			array( $responses )
		);

		$this->assertStringContainsString(
			'Filter by response: all',
			$toggle( array() ),
			'Failed to assert an unfiltered toggle reads as unfiltered.'
		);

		$this->assertStringContainsString(
			'Filter by response: Attending',
			$toggle( array( Status::ATTENDING->value ) ),
			'Failed to assert one response is named.'
		);

		$this->assertStringContainsString(
			'Filter by response: 2 selected',
			$toggle( array( Status::ATTENDING->value, Status::WAITING_LIST->value ) ),
			'Failed to assert several responses are counted.'
		);

		$this->assertStringContainsString(
			'aria-label="Filter by response"',
			$toggle( array( 'made-up' ) ),
			'Failed to assert an unknown response still names the control.'
		);
	}

	/**
	 * The mount carries the filters the current request already applied.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::extra_tablenav
	 *
	 * @return void
	 */
	public function test_extra_tablenav_carries_the_current_filters(): void {
		$this->set_url_params(
			array(
				'post_id'  => (string) $this->event_id,
				'response' => Status::ATTENDING->value,
			)
		);

		$list_table = $this->list_table;
		$output     = Utility::buffer_and_return(
			static function () use ( $list_table ): void {
				Utility::invoke_hidden_method( $list_table, 'extra_tablenav', array( 'top' ) );
			}
		);

		$this->assertStringContainsString(
			sprintf( 'data-post-id="%d"', $this->event_id ),
			$output,
			'Failed to assert the filtered event reaches the mount.'
		);

		$this->assertStringContainsString(
			sprintf( 'data-selected="%s"', Status::ATTENDING->value ),
			$output,
			'Failed to assert the filtered responses reach the mount.'
		);
	}

	/**
	 * Switching view keeps the response filter rather than widening the list.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_views
	 *
	 * @return void
	 */
	public function test_get_views_preserves_the_response_filter(): void {
		$this->set_url_params( array( 'response' => Status::ATTENDING->value ) );

		$views = $this->list_table->get_views();

		$this->assertStringContainsString(
			sprintf( 'response=%s', Status::ATTENDING->value ),
			implode( '', $views ),
			'Failed to assert the view links carry the response filter.'
		);
	}

	/**
	 * Switching view keeps the check-in filter, and its counts follow it.
	 *
	 * @covers ::get_views
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::get_filtered
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::filter_query
	 *
	 * @return void
	 */
	public function test_get_views_preserves_the_check_in_filter(): void {
		( new No_Show( (int) $this->rsvp['comment_ID'] ) )->add();

		$_REQUEST['check_in'] = No_Show::SLUG;

		$views = $this->list_table->get_views();

		$this->assertStringContainsString(
			'check_in=no-show',
			$views['all'],
			'Failed to assert the view links carry the check-in filter.'
		);
		$this->assertStringContainsString(
			'<span class="count">(1)</span>',
			$views['all'],
			'Failed to assert the view counts follow the check-in filter.'
		);

		unset( $_REQUEST['check_in'] );
		Check_In_Registry::get_instance()->clear( (int) $this->rsvp['comment_ID'] );
	}

	/**
	 * Filtering by event returns that event's RSVPs and no others.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_rsvps
	 * @covers ::get_rsvp_count
	 *
	 * @return void
	 */
	public function test_post_id_filter_narrows_the_results(): void {
		$other_event = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_title'  => 'Other Event',
				'post_status' => 'publish',
			)
		);

		$this->factory->comment->create(
			array(
				'comment_post_ID' => $other_event,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->set_url_params( array( 'post_id' => (string) $this->event_id ) );

		$rsvps = Utility::invoke_hidden_method( $this->list_table, 'get_rsvps', array( 20, 1 ) );
		$posts = array_unique( array_column( $rsvps, 'comment_post_ID' ) );

		$this->assertSame(
			array( (string) $this->event_id ),
			array_values( $posts ),
			'Failed to assert only the filtered event\'s RSVPs are returned.'
		);

		$this->assertSame(
			count( $rsvps ),
			Utility::invoke_hidden_method( $this->list_table, 'get_rsvp_count' ),
			'Failed to assert the count agrees with the filtered rows.'
		);
	}

	/**
	 * Filtering by response returns those responses and no others.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_rsvps
	 * @covers ::get_rsvp_count
	 *
	 * @return void
	 */
	public function test_response_filter_narrows_the_results(): void {
		$attending = (int) $this->rsvp['comment_ID'];
		$declined  = $this->factory->comment->create(
			array(
				'comment_post_ID' => $this->event_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		wp_set_object_terms( $attending, Status::ATTENDING->value, Status::TAXONOMY );
		wp_set_object_terms( $declined, Status::NOT_ATTENDING->value, Status::TAXONOMY );

		$this->set_url_params( array( 'response' => Status::ATTENDING->value ) );

		$rsvps = Utility::invoke_hidden_method( $this->list_table, 'get_rsvps', array( 20, 1 ) );
		$ids   = array_map( 'intval', array_column( $rsvps, 'comment_ID' ) );

		$this->assertContains(
			$attending,
			$ids,
			'Failed to assert the requested response is returned.'
		);

		$this->assertNotContains(
			$declined,
			$ids,
			'Failed to assert an unrequested response is excluded.'
		);

		$this->assertSame(
			count( $rsvps ),
			Utility::invoke_hidden_method( $this->list_table, 'get_rsvp_count' ),
			'Failed to assert the count agrees with the filtered rows.'
		);
	}

	/**
	 * Two responses widen the result rather than narrowing it to nothing.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_rsvps
	 *
	 * @return void
	 */
	public function test_response_filter_reads_as_or(): void {
		$attending = (int) $this->rsvp['comment_ID'];
		$waiting   = $this->factory->comment->create(
			array(
				'comment_post_ID' => $this->event_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		wp_set_object_terms( $attending, Status::ATTENDING->value, Status::TAXONOMY );
		wp_set_object_terms( $waiting, Status::WAITING_LIST->value, Status::TAXONOMY );

		$this->set_url_params(
			array(
				'response' => sprintf(
					'%s,%s',
					Status::ATTENDING->value,
					Status::WAITING_LIST->value
				),
			)
		);

		$rsvps = Utility::invoke_hidden_method( $this->list_table, 'get_rsvps', array( 20, 1 ) );
		$ids   = array_map( 'intval', array_column( $rsvps, 'comment_ID' ) );

		$this->assertContains( $attending, $ids, 'Failed to assert the first response is returned.' );
		$this->assertContains( $waiting, $ids, 'Failed to assert the second response is returned.' );
	}

	/**
	 * A non-scalar event reads as unfiltered rather than as post 1.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_post_id
	 *
	 * @return void
	 */
	public function test_get_filtered_post_id_ignores_a_non_scalar(): void {
		// `post_id[]=9` would cast to 1 and filter the screen to whichever post
		// holds that ID. filter_input() reads the array as false.
		$this->set_url_params( array( 'post_id' => false ) );

		$this->assertSame(
			0,
			$this->list_table->get_filtered_post_id(),
			'Failed to assert an array event parameter is ignored.'
		);
	}

	/**
	 * A negative event reads as unfiltered.
	 *
	 * @since 0.36.0
	 *
	 * @covers ::get_filtered_post_id
	 *
	 * @return void
	 */
	public function test_get_filtered_post_id_ignores_a_negative(): void {
		$this->set_url_params( array( 'post_id' => '-5' ) );

		$this->assertSame(
			5,
			$this->list_table->get_filtered_post_id(),
			'Failed to assert a negative event parameter is made absolute.'
		);
	}

	/**
	 * Creates RSVPs for the test event with one approval status.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $count    How many RSVPs to create.
	 * @param string $approved The comment_approved value: '1', '0' or 'spam'.
	 *
	 * @return int[] The RSVP comment IDs.
	 */
	private function create_rsvps( int $count, string $approved ): array {
		return $this->factory->comment->create_many(
			$count,
			array(
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_post_ID'  => $this->event_id,
				'comment_approved' => $approved,
			)
		);
	}

	/**
	 * Runs one action as the admin screen would, with the comment-type nonce.
	 *
	 * @since 0.37.0
	 *
	 * @param string $action   The action.
	 * @param int[]  $rsvp_ids The RSVP comment IDs.
	 *
	 * @return array<string, int> What process_bulk_action() returned.
	 */
	private function run_action( string $action, array $rsvp_ids ): array {
		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = $action;
		$_REQUEST['gatherpress_rsvp_id'] = $rsvp_ids;

		$result = $this->list_table->process_bulk_action();

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );

		return $result;
	}

	/**
	 * Each action returns how many RSVPs it covered, under its result arg.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_returns_the_count_of_each_action(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$expected = array(
			'approve'   => array( '0', array( 'approved' => 2 ), '1' ),
			'unapprove' => array( '1', array( 'unapproved' => 2 ), '0' ),
			'spam'      => array( '1', array( 'spammed' => 2 ), 'spam' ),
			'unspam'    => array( 'spam', array( 'unspammed' => 2 ), '1' ),
		);

		foreach ( $expected as $action => list( $before, $result, $after ) ) {
			$rsvp_ids = $this->create_rsvps( 2, $before );

			$this->assertSame(
				$result,
				$this->run_action( $action, $rsvp_ids ),
				sprintf( 'Failed to assert the %s result.', $action )
			);
			$this->assertSame(
				$after,
				get_comment( $rsvp_ids[0] )->comment_approved,
				sprintf( 'Failed to assert the %s action ran.', $action )
			);
		}

		$rsvp_ids = $this->create_rsvps( 2, '1' );

		$this->assertSame(
			array( 'deleted' => 2 ),
			$this->run_action( 'delete', $rsvp_ids ),
			'Failed to assert the delete result.'
		);
		$this->assertNull( get_comment( $rsvp_ids[0] ), 'Failed to assert the delete action ran.' );
	}

	/**
	 * A check-in action counts the RSVPs it updated and the ones it skipped.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_counts_check_ins_and_skipped_rsvps(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$approved = $this->create_rsvps( 2, '1' );
		$pending  = $this->create_rsvps( 1, '0' );

		$this->assertSame(
			array(
				'check_in_updated' => 2,
				'skipped'          => 1,
			),
			$this->run_action( 'check_in-checked-in', array_merge( $approved, $pending ) ),
			'Failed to assert a check-in action counts updated and skipped RSVPs.'
		);
		$this->assertSame(
			'checked-in',
			Check_In_Registry::get_instance()->get_state( $approved[0] )::SLUG,
			'Failed to assert the check-in action ran.'
		);
	}

	/**
	 * Apply_action() says whether it saved the state, failed, or skipped the RSVP.
	 *
	 * @since 0.37.0
	 *
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_apply_action_returns_whether_it_applied(): void {
		$approved = $this->create_rsvps( 2, '1' );
		$deleted  = $this->create_rsvps( 1, '1' )[0];

		wp_delete_comment( $deleted, true );

		$this->assertTrue(
			Check_In_Controls::apply_action( $approved[0], 'check_in-no-show' ),
			'Failed to assert an approved RSVP is checked in.'
		);
		$this->assertNull(
			Check_In_Controls::apply_action( $this->create_rsvps( 1, '0' )[0], 'check_in-no-show' ),
			'Failed to assert a pending RSVP is skipped.'
		);
		$this->assertFalse(
			Check_In_Controls::apply_action( $deleted, 'check_in-no-show' ),
			'Failed to assert a missing RSVP fails.'
		);
		$this->assertFalse(
			Check_In_Controls::apply_action( $approved[1], 'check_in-not-a-state' ),
			'Failed to assert a state that cannot be saved fails.'
		);
	}

	/**
	 * An RSVP the action could not change counts as failed, not as done.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_counts_failed_rsvps(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$approved = $this->create_rsvps( 1, '1' );
		$pending  = $this->create_rsvps( 1, '0' );
		$gone     = $this->create_rsvps( 3, '1' );

		foreach ( $gone as $rsvp_id ) {
			wp_delete_comment( $rsvp_id, true );
		}

		$this->assertSame(
			array(
				'approved' => 2,
				'failed'   => 1,
			),
			$this->run_action( 'approve', array( $approved[0], $pending[0], $gone[0] ) ),
			'Failed to assert an RSVP that already had the status counts, and a missing one fails.'
		);
		$this->assertSame(
			array(
				'deleted' => 0,
				'failed'  => 1,
			),
			$this->run_action( 'delete', array( $gone[1] ) ),
			'Failed to assert a missing RSVP is not counted as deleted.'
		);
		$this->assertSame(
			array(
				'check_in_updated' => 0,
				'skipped'          => 0,
				'failed'           => 1,
			),
			$this->run_action( 'check_in-checked-in', array( $gone[2] ) ),
			'Failed to assert a missing RSVP is not counted as skipped.'
		);
	}

	/**
	 * An approved RSVP whose check-in cannot be saved counts as failed.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 * @covers \GatherPress\Core\Rsvp\Check_In_Controls::apply_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_counts_a_failed_check_in_write(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$approved = $this->create_rsvps( 1, '1' );
		$refuse   = static function (): WP_Error {
			return new WP_Error( 'gatherpress_test_refused', 'Refused.' );
		};

		add_filter( 'pre_insert_term', $refuse );

		$result = $this->run_action( 'check_in-checked-in', array( $approved[0] ) );

		remove_filter( 'pre_insert_term', $refuse );

		$this->assertSame(
			array(
				'check_in_updated' => 0,
				'skipped'          => 0,
				'failed'           => 1,
			),
			$result,
			'Failed to assert a check-in that could not be saved counts as failed.'
		);
		$this->assertNull(
			Check_In_Registry::get_instance()->get_state( $approved[0] ),
			'Failed to assert the RSVP has no check-in state.'
		);
	}

	/**
	 * Failed RSVPs have their own line, and make the notice a warning.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_notice
	 * @covers ::get_result_message
	 *
	 * @return void
	 */
	public function test_get_action_notice_warns_when_an_rsvp_failed(): void {
		$this->set_url_params(
			array(
				'approved' => '2',
				'failed'   => '1',
			)
		);

		$notice = $this->list_table->get_action_notice();

		$this->assertStringContainsString(
			"2 RSVPs approved.<br />\n1 RSVP could not be changed.",
			$notice,
			'Failed to assert the failed message.'
		);
		$this->assertStringContainsString(
			'notice-warning',
			$notice,
			'Failed to assert a failure gives a warning.'
		);
	}

	/**
	 * A request that still carries an action shows no result from an earlier one.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_notice
	 *
	 * @return void
	 */
	public function test_get_action_notice_is_empty_during_an_action_request(): void {
		$this->set_url_params( array( 'approved' => '1' ) );
		$_REQUEST['action'] = 'approve';

		$notice = $this->list_table->get_action_notice();

		unset( $_REQUEST['action'] );

		$this->assertSame( '', $notice, 'Failed to assert a rejected action shows no earlier result.' );
	}

	/**
	 * The row action links leave out the counts of the last action.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_links_drop_the_result_args(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;

		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp'
			. '&approved=1&failed=2&status=pending';

		$attendee_col = $this->list_table->column_attendee( $this->rsvp );

		$_SERVER['REQUEST_URI'] = $request_uri;

		$this->assertStringContainsString(
			'status=pending',
			$attendee_col,
			'Failed to assert the links keep the filters.'
		);
		$this->assertStringNotContainsString(
			'approved=1',
			$attendee_col,
			'Failed to assert the links drop the approved count.'
		);
		$this->assertStringNotContainsString(
			'failed=2',
			$attendee_col,
			'Failed to assert the links drop the failed count.'
		);
	}

	/**
	 * A refused or empty request returns no result, so the screen does not redirect.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::process_bulk_action
	 *
	 * @return void
	 */
	public function test_process_bulk_action_returns_no_result_when_nothing_ran(): void {
		$rsvp_ids = $this->create_rsvps( 1, '0' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			array(),
			$this->run_action( 'approve', $rsvp_ids ),
			'Failed to assert no capability gives no result.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			array(),
			$this->run_action( 'approve', array() ),
			'Failed to assert no RSVPs give no result.'
		);
		$this->assertSame(
			array(),
			$this->run_action( '-1', $rsvp_ids ),
			'Failed to assert no action gives no result.'
		);

		// No nonce at all, as from a hand-typed URL.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = $rsvp_ids;

		$this->assertSame(
			array(),
			$this->list_table->process_bulk_action(),
			'Failed to assert a missing nonce gives no result.'
		);

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );

		$this->assertSame(
			'0',
			get_comment( $rsvp_ids[0] )->comment_approved,
			'Failed to assert nothing ran.'
		);
	}

	/**
	 * Rendering the list no longer runs an action from the URL.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::prepare_items
	 *
	 * @return void
	 */
	public function test_prepare_items_does_not_run_an_action(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$rsvp_ids = $this->create_rsvps( 1, '0' );

		$this->set_url_params( array( '_wpnonce' => wp_create_nonce( Rsvp::COMMENT_TYPE ) ) );
		$_REQUEST['action']              = 'approve';
		$_REQUEST['gatherpress_rsvp_id'] = $rsvp_ids;

		$this->list_table->prepare_items();

		unset( $_REQUEST['action'], $_REQUEST['gatherpress_rsvp_id'] );

		$this->assertSame(
			'0',
			get_comment( $rsvp_ids[0] )->comment_approved,
			'Failed to assert rendering the list does not approve an RSVP.'
		);
	}

	/**
	 * The redirect URL keeps the screen and its filters and drops the action.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_redirect_url
	 *
	 * @return void
	 */
	public function test_get_action_redirect_url_drops_the_action_and_keeps_the_filters(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request_uri = $_SERVER['REQUEST_URI'] ?? null;

		$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=5'
			. '&paged=2&action=approve&action2=-1&gatherpress_rsvp_id%5B0%5D=11&_wpnonce=abc123'
			. '&_wp_http_referer=%2Fwp-admin%2F&deleted=4';

		$this->assertSame(
			'/wp-admin/edit.php?post_type=gatherpress_event&page=gatherpress_rsvp&post_id=5&paged=2&approved=3',
			$this->list_table->get_action_redirect_url( array( 'approved' => 3 ) ),
			'Failed to assert the redirect drops the action, its IDs, its nonce and an old result.'
		);

		unset( $_SERVER['REQUEST_URI'] );

		$this->assertSame(
			'?approved=3',
			$this->list_table->get_action_redirect_url( array( 'approved' => 3 ) ),
			'Failed to assert a missing request URI still carries the result.'
		);

		$_SERVER['REQUEST_URI'] = $request_uri;
	}

	/**
	 * The notice says what each result did, in the singular and the plural.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_notice
	 * @covers ::get_result_message
	 *
	 * @return void
	 */
	public function test_get_action_notice_reports_each_result(): void {
		$expected = array(
			'approved'         => array( '1 RSVP approved.', '2 RSVPs approved.' ),
			'unapproved'       => array( '1 RSVP unapproved.', '2 RSVPs unapproved.' ),
			'spammed'          => array( '1 RSVP marked as spam.', '2 RSVPs marked as spam.' ),
			'unspammed'        => array( '1 RSVP marked as not spam.', '2 RSVPs marked as not spam.' ),
			'deleted'          => array( '1 RSVP permanently deleted.', '2 RSVPs permanently deleted.' ),
			'check_in_updated' => array( 'Check-in updated for 1 RSVP.', 'Check-in updated for 2 RSVPs.' ),
		);

		$this->assertSame(
			array_merge( array_keys( $expected ), array( 'skipped', 'failed' ) ),
			List_Table::RESULT_ARGS,
			'Failed to assert every result arg is tested.'
		);

		foreach ( $expected as $result_arg => $messages ) {
			foreach ( $messages as $index => $message ) {
				remove_all_filters( 'gatherpress_pre_get_http_input' );
				$this->set_url_params( array( $result_arg => (string) ( $index + 1 ) ) );

				$notice = $this->list_table->get_action_notice();

				$this->assertStringContainsString(
					'<div id="moderated" class="notice notice-success is-dismissible"><p>' . $message . '</p></div>',
					$notice,
					sprintf( 'Failed to assert the %s notice.', $result_arg )
				);
			}
		}
	}

	/**
	 * Skipped RSVPs alone give a warning; with a change they join a success.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_notice
	 * @covers ::get_result_message
	 *
	 * @return void
	 */
	public function test_get_action_notice_warns_when_every_rsvp_was_skipped(): void {
		$this->set_url_params( array( 'skipped' => '2' ) );

		$notice = $this->list_table->get_action_notice();

		$this->assertStringContainsString(
			'2 RSVPs skipped, because only an approved RSVP has a check-in.',
			$notice,
			'Failed to assert the skipped message.'
		);
		$this->assertStringContainsString(
			'notice-warning',
			$notice,
			'Failed to assert only skipped RSVPs give a warning.'
		);

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params(
			array(
				'check_in_updated' => '1',
				'skipped'          => '1',
			)
		);

		$notice = $this->list_table->get_action_notice();

		$this->assertStringContainsString(
			"Check-in updated for 1 RSVP.<br />\n1 RSVP skipped, because only an approved RSVP has a check-in.",
			$notice,
			'Failed to assert one line per result.'
		);
		$this->assertStringContainsString(
			'notice-success',
			$notice,
			'Failed to assert a change with skips is a success.'
		);
	}

	/**
	 * No result, or a count that is not a positive number, shows no notice.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_action_notice
	 *
	 * @return void
	 */
	public function test_get_action_notice_is_empty_without_a_result(): void {
		$this->assertSame(
			'',
			$this->list_table->get_action_notice(),
			'Failed to assert no result gives no notice.'
		);

		$this->set_url_params(
			array(
				'approved' => '0',
				'deleted'  => 'abc',
			)
		);

		$this->assertSame(
			'',
			$this->list_table->get_action_notice(),
			'Failed to assert a zero or non-numeric count gives no notice.'
		);
	}

	/**
	 * The events and occurrences of a page of RSVPs load together, however many events the RSVPs are for.
	 *
	 * @since TBD
	 *
	 * @covers ::get_rsvps
	 * @covers ::load_events
	 * @covers ::column_occurrence
	 *
	 * @return void
	 */
	public function test_events_and_occurrences_load_together(): void {
		global $wpdb;

		Occurrence_Link::get_instance()->maybe_install();
		wp_delete_comment( (int) $this->rsvp['comment_ID'], true );

		foreach ( range( 1, 6 ) as $number ) {
			$post_id = $this->factory()->post->create(
				array(
					'post_type'   => Event::POST_TYPE,
					'post_status' => 'draft',
					'post_title'  => "Series {$number}",
				)
			);

			( new Event( $post_id ) )->rules()->replace(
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
			wp_publish_post( $post_id );

			$comment_id = (int) $this->factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_type'    => Rsvp::COMMENT_TYPE,
				)
			);

			Occurrence_Link::get_instance()->link( $comment_id, $post_id, '20990112T190000' );
		}

		$table  = new List_Table();
		$render = static function ( int $per_page ) use ( $table, $wpdb ): array {
			wp_cache_flush();
			wp_load_alloptions();

			$before = $wpdb->num_queries;
			$cells  = array_map(
				static fn( array $item ): string => $table->column_default( $item, 'event' )
					. $table->column_occurrence( $item ),
				Utility::invoke_hidden_method( $table, 'get_rsvps', array( $per_page ) )
			);

			return array( $wpdb->num_queries - $before, $cells );
		};

		list( $few, $cells ) = $render( 2 );
		list( $many, $all )  = $render( 6 );

		$this->assertCount( 2, $cells );
		$this->assertCount( 6, $all );
		$this->assertSame( $few, $many, 'More RSVPs, each for another event, cost no more queries.' );

		foreach ( $all as $cell ) {
			$this->assertMatchesRegularExpression( '/>Series \d<\/a>/', $cell );
			$this->assertStringContainsString( '12', $cell, 'The occurrence of the RSVP, not the first.' );
		}
	}

	/**
	 * A repeating event's RSVPs show their occurrence, and the list narrows to one occurrence when asked.
	 *
	 * @since TBD
	 *
	 * @covers ::column_occurrence
	 * @covers ::get_filtered_recurrence_id
	 * @covers ::add_occurrence_filter
	 * @covers ::get_rsvps
	 * @covers ::get_rsvp_count
	 * @covers ::get_views
	 * @covers ::extra_tablenav
	 * @covers \GatherPress\Core\Rsvp\Setup::render_rsvp_admin_page
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrence_label
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrence_options
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::occurrence_for
	 *
	 * @return void
	 */
	public function test_occurrences_of_a_repeating_event(): void {
		$this->extend_index_horizon();

		Occurrence_Link::get_instance()->maybe_install();
		add_filter( 'gatherpress_date_format', static fn(): string => 'F j, Y' );
		add_filter( 'gatherpress_time_format', static fn(): string => 'g:i a' );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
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
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		$first   = ( new Rsvp( $post_id, '20990105T190000' ) )->save( 'first@example.test', 'attending', 0, 0 );
		$second  = ( new Rsvp( $post_id, '20990112T190000' ) )->save( 'second@example.test', 'attending', 0, 0 );
		$one_off = $this->make_rsvp_comment();
		$table   = new List_Table();

		$this->assertSame(
			'January 12, 2099 7:00 pm',
			$table->column_occurrence(
				array(
					'comment_ID'      => $second['comment_id'],
					'comment_post_ID' => $post_id,
				)
			)
		);
		$this->assertSame( '-', $table->column_occurrence( array( 'comment_ID' => $one_off ) ) );
		$link = Occurrence_Link::get_instance();

		$this->assertSame(
			'January 13, 2099 7:00 pm (removed)',
			$link->occurrence_label( $post_id, '20990113T190000' ),
			'An occurrence the event no longer has reads from its ID.'
		);
		$this->assertSame( 'January 13, 2099 (removed)', $link->occurrence_label( $post_id, '20990113' ), 'All day.' );
		$this->assertSame(
			'20991399T190000',
			$link->occurrence_label( $post_id, '20991399T190000' ),
			'Not an occurrence.'
		);
		$this->assertSame( 'soon', $link->occurrence_label( $post_id, 'soon' ) );

		$this->set_url_params(
			array(
				'post_id'       => (string) $post_id,
				'recurrence_id' => '20990112T190000',
			)
		);

		$this->assertSame( '20990112T190000', $table->get_filtered_recurrence_id() );
		$this->assertSame(
			array( $second['comment_id'] ),
			array_map( 'intval', array_column( Utility::invoke_hidden_method( $table, 'get_rsvps' ), 'comment_ID' ) )
		);
		$this->assertSame( 1, Utility::invoke_hidden_method( $table, 'get_rsvp_count' ) );
		$this->assertStringContainsString( 'recurrence_id=20990112T190000', implode( ' ', $table->get_views() ) );

		$toolbar = Utility::buffer_and_return(
			static fn() => Utility::invoke_hidden_method( $table, 'extra_tablenav', array( 'top' ) )
		);

		$this->assertStringContainsString( 'data-recurrence-id="20990112T190000"', $toolbar );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'administrator' ) ) );

		$page = Utility::buffer_and_return( array( Setup::get_instance(), 'render_rsvp_admin_page' ) );

		$this->assertStringContainsString(
			'<input type="hidden" name="recurrence_id" value="20990112T190000" />',
			$page,
			'Searching keeps the occurrence.'
		);
		$this->assertStringContainsString( esc_attr( '"label":"January 5, 2099 7:00 pm"' ), $toolbar );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params(
			array(
				'post_id'       => (string) $post_id,
				'recurrence_id' => '20990113T190000',
			)
		);

		$this->assertSame( '', $table->get_filtered_recurrence_id(), 'Not one of its dates with RSVPs.' );
		$this->assertCount( 2, Utility::invoke_hidden_method( $table, 'get_rsvps' ), 'Every occurrence.' );
		remove_all_filters( 'gatherpress_pre_get_http_input' );

		// A bookmarked occurrence a schedule change moved is followed to where it went.
		( new Event( $post_id ) )->rules()->change_from(
			'2099-01-12',
			array(
				array(
					'starts_on' => '2099-01-12',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		$this->set_url_params(
			array(
				'post_id'       => (string) $post_id,
				'recurrence_id' => '20990112T190000',
			)
		);

		$this->assertSame( '20990112T180000', $table->get_filtered_recurrence_id(), 'Moved.' );

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params( array( 'post_id' => (string) $post_id ) );
		$this->assertSame( '', $table->get_filtered_recurrence_id(), 'No date asked for.' );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_url_params(
			array(
				'post_id'       => (string) $post_id,
				'recurrence_id' => '20990112T190000',
			)
		);
		$this->assertSame(
			array( $second['comment_id'] ),
			array_map( 'intval', array_column( Utility::invoke_hidden_method( $table, 'get_rsvps' ), 'comment_ID' ) )
		);
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * An RSVP that can't be resolved stays in the list, without a state, so an
	 * admin can still moderate it. The count already includes it.
	 *
	 * @since TBD
	 * @covers ::prepare_items
	 * @covers ::get_rsvps
	 *
	 * @return void
	 */
	public function test_prepare_items_keeps_unresolvable_rsvps(): void {
		set_current_screen( 'gatherpress_event_page_gatherpress_rsvp' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$orphan   = $this->make_user_rsvp(
			null,
			array(
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);
		$resolved = $this->make_user_rsvp( Status::ATTENDING );

		$this->list_table->prepare_items();

		$rows = array();

		foreach ( $this->list_table->items as $row ) {
			$rows[ (int) $row['comment_ID'] ] = $row;
		}

		$this->assertArrayHasKey( $orphan, $rows, 'The unresolvable RSVP is still listed.' );
		$this->assertNull( $rows[ $orphan ]['state'], 'It has no state.' );
		$this->assertSame( '-', $this->list_table->column_default( $rows[ $orphan ], 'response' ) );
		$this->assertSame( '-', $this->list_table->column_default( $rows[ $orphan ], 'type' ) );

		$this->assertInstanceOf( State::class, $rows[ $resolved ]['state'], 'A resolvable RSVP carries its state.' );
		$this->assertSame( 'Attending', $this->list_table->column_default( $rows[ $resolved ], 'response' ) );
	}

	/**
	 * The attendee cell shows the avatar the provider gives, and falls back to
	 * core's avatar for an RSVP without a state.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 * @covers ::get_attendee_name
	 *
	 * @return void
	 */
	public function test_column_attendee_uses_the_provider(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$user_id  = $this->factory->user->create( array( 'display_name' => 'Provider Person' ) );
		$row      = $this->with_state( $this->make_user_rsvp( null, array( 'user_id' => $user_id ) ) );
		$cell     = $this->list_table->column_attendee( $row );
		$provider = $row['state']->provider;

		$expected = (string) $provider->get_avatar_url( $row['state']->data->identity );

		$this->assertStringContainsString(
			'avatar avatar-60 photo',
			$cell,
			'Core renders the avatar at the table size.'
		);

		$this->assertStringContainsString(
			esc_url( add_query_arg( 's', 60, $expected ) ),
			$cell,
			'The avatar source is the provider\'s URL, sized for the table.'
		);

		$cell = $this->list_table->column_attendee( $this->rsvp );

		$this->assertStringContainsString(
			"class='avatar avatar-60 photo avatar-default'",
			$cell,
			'An RSVP without a state keeps core\'s avatar.'
		);
		$this->assertStringNotContainsString( 'user-edit.php', $cell, 'And has no account to link to.' );
	}

	/**
	 * The name links to the account's edit screen only for a viewer who can edit that account.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_links_the_name_by_capability(): void {
		$user_id = $this->factory->user->create( array( 'display_name' => 'Linked Person' ) );
		$row     = $this->with_state( $this->make_user_rsvp( null, array( 'user_id' => $user_id ) ) );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$this->assertStringContainsString(
			'<a href="' . esc_url( admin_url( 'user-edit.php?user_id=' . $user_id ) ) . '">',
			$this->list_table->column_attendee( $row )
		);
		$this->assertMatchesRegularExpression(
			'#<a[^>]* href="[^"]*user-edit\.php\?user_id=' . $user_id . '"[^>]*>\s*<img #',
			$this->list_table->column_attendee( $row ),
			'The avatar links to the account too.'
		);

		// An editor manages RSVPs but can't edit other users.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( current_user_can( Rsvp::CAPABILITY ) );

		$cell = $this->list_table->column_attendee( $row );

		$this->assertStringContainsString( 'Linked Person', $cell );
		$this->assertStringNotContainsString( 'user-edit.php', $cell );
		$this->assertStringNotContainsString(
			esc_url( get_author_posts_url( $user_id ) ),
			$cell,
			'The name does not link to the public author page instead.'
		);
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*>\s*<img #', $cell, 'The avatar is unlinked.' );
	}

	/**
	 * An RSVP whose account was deleted keeps its response, type, name and address.
	 *
	 * @since TBD
	 * @covers ::column_default
	 * @covers ::column_attendee
	 * @covers ::get_attendee_name
	 *
	 * @return void
	 */
	public function test_deleted_account_keeps_its_response_and_type(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$user_id    = $this->factory->user->create();
		$comment_id = $this->make_user_rsvp(
			Status::ATTENDING,
			array(
				'user_id'              => $user_id,
				'comment_author'       => 'Former Member',
				'comment_author_email' => 'former@example.test',
			)
		);

		// Removes the account for good on multisite too, where wp_delete_user() only takes it off the site.
		self::delete_user( $user_id );

		$row  = $this->with_state( $comment_id );
		$cell = $this->list_table->column_attendee( $row );

		$this->assertNull( $row['state'], 'The account is gone, so there is no state.' );
		$this->assertSame( 'Attending', $this->list_table->column_default( $row, 'response' ) );
		$this->assertSame(
			Provider_Registry::get_instance()->get( 'user' )::get_label(),
			$this->list_table->column_default( $row, 'type' )
		);
		$this->assertStringContainsString( 'Former Member', $cell );
		$this->assertStringContainsString( 'mailto:former@example.test', $cell );
	}

	/**
	 * An account whose RSVP has no state links to its edit screen, and an RSVP without an address shows none.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_without_a_state_or_an_address(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$user_id    = $this->factory->user->create();
		$comment_id = $this->make_user_rsvp( null, array( 'user_id' => $user_id ) );

		// The email provider can't identify an RSVP without an address.
		wp_set_object_terms( $comment_id, 'email', Provider::TAXONOMY );

		$row = $this->with_state( $comment_id );

		$this->assertNull( $row['state'] );
		$this->assertStringContainsString(
			esc_url( get_edit_user_link( $user_id ) ),
			$this->list_table->column_attendee( $row )
		);

		$orphan = $this->make_user_rsvp(
			null,
			array(
				'user_id'              => 0,
				'comment_author_email' => '',
			)
		);

		$this->assertStringNotContainsString(
			'mailto:',
			$this->list_table->column_attendee( $this->with_state( $orphan ) )
		);
	}

	/**
	 * An RSVP from an external provider that knows no name shows the submitted name,
	 * linked to the account's edit screen.
	 *
	 * @since TBD
	 * @covers ::column_default
	 * @covers ::column_attendee
	 * @covers ::get_attendee_name
	 *
	 * @return void
	 */
	public function test_external_provider_without_a_name(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}

		$provider = new class() extends Provider {

			/**
			 * The provider slug.
			 *
			 * @return string
			 */
			public static function get_slug(): string {
				return 'list-table-external';
			}

			/**
			 * The identity type.
			 *
			 * @return Identity_Type
			 */
			public static function get_identity_type(): Identity_Type {
				return Identity_Type::EXTERNAL_ID;
			}

			/**
			 * The label.
			 *
			 * @return string
			 */
			public static function get_label(): string {
				return 'External';
			}
		};

		$user_id    = $this->factory->user->create();
		$comment_id = $this->make_user_rsvp(
			Status::ATTENDING,
			array(
				'user_id'        => $user_id,
				'comment_author' => 'Submitted Name',
			)
		);
		update_comment_meta( $comment_id, 'gatherpress_rsvp_external_id', 42 );
		wp_set_object_terms( $comment_id, 'list-table-external', Provider::TAXONOMY );

		$registry  = Provider_Registry::get_instance();
		$providers = $registry->get_all();
		$registry->register( $provider );

		try {
			$row  = $this->with_state( $comment_id );
			$cell = $this->list_table->column_attendee( $row );
			$type = $this->list_table->column_default( $row, 'type' );
		} finally {
			Utility::set_and_get_hidden_property( $registry, 'providers', $providers );
		}

		$this->assertInstanceOf( State::class, $row['state'] );
		$this->assertSame( 42, $row['state']->data->identity->value );
		$this->assertSame( 'External', $type );
		$this->assertSame( 'Attending', $this->list_table->column_default( $row, 'response' ) );
		$this->assertStringContainsString( 'Submitted Name', $cell );
		$this->assertStringContainsString( esc_url( get_edit_user_link( $user_id ) ), $cell );
	}

	/**
	 * The avatar and name of an attendee without an account link to the profile URL the provider gives.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_links_to_the_provider_profile_url(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$cell = $this->render_url_attendee( 'https://social.example.test/@remote' );
		$href = 'href="https://social\.example\.test/@remote"';

		$this->assertMatchesRegularExpression(
			'#<a ' . $href . ' aria-hidden="true" tabindex="-1">\s*<img #',
			$cell,
			'The avatar links to the profile, and only the name link is announced and focusable.'
		);
		$this->assertMatchesRegularExpression(
			'#<a ' . $href . '>\s*Remote Person#',
			$cell,
			'The name links to the profile.'
		);
	}

	/**
	 * A profile URL that isn't a web address leaves the avatar and name unlinked.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_does_not_link_to_other_schemes(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$cell = $this->render_url_attendee( 'javascript://social.example.test/remote' );

		$this->assertStringContainsString( 'Remote Person', $cell );
		$this->assertStringNotContainsString( 'href=""', $cell );
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*>\s*<img #', $cell, 'The avatar is unlinked.' );
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*>\s*Remote Person#', $cell, 'The name is unlinked.' );
	}

	/**
	 * The avatar and name are unlinked when the provider has no profile URL.
	 *
	 * @since TBD
	 * @covers ::column_attendee
	 *
	 * @return void
	 */
	public function test_column_attendee_without_a_profile_url_is_unlinked(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$row  = $this->with_state(
			$this->make_user_rsvp(
				Status::ATTENDING,
				array(
					'user_id'              => 0,
					'comment_author'       => 'Email Person',
					'comment_author_email' => 'email-person@example.test',
				)
			)
		);
		$cell = $this->list_table->column_attendee( $row );

		$this->assertInstanceOf( State::class, $row['state'] );
		$this->assertStringContainsString( 'Email Person', $cell );
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*>\s*<img #', $cell, 'The avatar is unlinked.' );
		$this->assertDoesNotMatchRegularExpression( '#<a[^>]*>\s*Email Person#', $cell, 'The name is unlinked.' );
	}

	/**
	 * Render the attendee cell of an RSVP without an account, from a provider that identifies people by URL.
	 *
	 * @since TBD
	 *
	 * @param string $profile_url The attendee's profile URL.
	 *
	 * @return string The cell's markup.
	 */
	private function render_url_attendee( string $profile_url ): string {
		$provider = new class() extends Provider {

			/**
			 * The provider slug.
			 *
			 * @return string
			 */
			public static function get_slug(): string {
				return 'list-table-url';
			}

			/**
			 * The identity type.
			 *
			 * @return Identity_Type
			 */
			public static function get_identity_type(): Identity_Type {
				return Identity_Type::URL;
			}

			/**
			 * The label.
			 *
			 * @return string
			 */
			public static function get_label(): string {
				return 'Remote';
			}
		};

		$comment_id = $this->make_user_rsvp(
			Status::ATTENDING,
			array(
				'user_id'              => 0,
				'comment_author'       => 'Remote Person',
				'comment_author_email' => '',
				'comment_author_url'   => $profile_url,
			)
		);
		wp_set_object_terms( $comment_id, 'list-table-url', Provider::TAXONOMY );

		$registry  = Provider_Registry::get_instance();
		$providers = $registry->get_all();
		$registry->register( $provider );

		try {
			$row = $this->with_state( $comment_id );

			$this->assertInstanceOf( State::class, $row['state'] );

			return $this->list_table->column_attendee( $row );
		} finally {
			Utility::set_and_get_hidden_property( $registry, 'providers', $providers );
		}
	}

	/**
	 * Create an RSVP that resolves to the user provider.
	 *
	 * The factory comment from set_up() has no user, email or provider term, so
	 * it has no state. This one does.
	 *
	 * @since TBD
	 *
	 * @param Status|null          $status Optional. The response to store.
	 * @param array<string, mixed> $args   Optional. Comment args overriding the defaults.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function make_user_rsvp( ?Status $status = null, array $args = array() ): int {
		$comment_id = $this->factory->comment->create(
			array_merge(
				array(
					'comment_post_ID'  => $this->event_id,
					'comment_type'     => Rsvp::COMMENT_TYPE,
					'comment_approved' => 1,
					'user_id'          => $this->factory->user->create(),
				),
				$args
			)
		);

		if ( $status ) {
			wp_set_object_terms( $comment_id, $status->value, Status::TAXONOMY );
		}

		return $comment_id;
	}

	/**
	 * Build a row the way get_rsvps() does: the comment as an array, with its state.
	 *
	 * Call it after the terms are set, because the state is read when it's built.
	 *
	 * @since TBD
	 *
	 * @param int $comment_id The RSVP comment ID.
	 *
	 * @return array<string, mixed> The row.
	 */
	private function with_state( int $comment_id ): array {
		$comment = get_comment( $comment_id );
		$row     = (array) $comment;

		$row['event_title'] = get_the_title( (int) $comment->comment_post_ID );
		$row['state']       = Storage::hydrate_many( array( $comment ) )[ $comment_id ] ?? null;

		return $row;
	}
}
