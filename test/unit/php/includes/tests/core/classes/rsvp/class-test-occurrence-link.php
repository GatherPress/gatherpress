<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Occurrence_Link.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Comment_Query;
use WP_Error;

/**
 * Class Test_Occurrence_Link.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Occurrence_Link
 */
class Test_Occurrence_Link extends Base {

	/**
	 * Reset the current occurrences and the table's rows.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		global $wpdb;

		parent::set_up();

		Occurrence_Link::get_instance()->maybe_install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Occurrence_Link::table() ) );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
	}

	/**
	 * A published event repeating every Monday at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @return int The post ID.
	 */
	protected function series(): int {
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

		return $post_id;
	}

	/**
	 * An RSVP comment on an event.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return int The comment ID.
	 */
	protected function rsvp( int $post_id ): int {
		return (int) $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
	}

	/**
	 * The IDs an RSVP query on one occurrence finds.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $date    The occurrence's recurrence ID.
	 *
	 * @return int[] The comment IDs.
	 */
	protected function found( int $post_id, string $date ): array {
		$ids = Rsvp\Query::get_instance()->get_rsvps(
			array(
				'post_id'                  => $post_id,
				'fields'                   => 'ids',
				'status'                   => 'all',
				Occurrence_Link::QUERY_VAR => $date,
			)
		);

		return array_map( 'intval', $ids );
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
		$instance = Occurrence_Link::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'action',
					'name'     => 'init',
					'priority' => 10,
					'callback' => array( $instance, 'maybe_install' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'comments_clauses',
					'priority' => 10,
					'callback' => array( $instance, 'scope_clauses' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'pre_get_comments',
					'priority' => 10,
					'callback' => array( $instance, 'vary_cache_key' ),
				),
				array(
					'type'     => 'action',
					'name'     => 'deleted_comment',
					'priority' => 10,
					'callback' => array( $instance, 'unlink' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_occurrences_carry_result',
					'priority' => 10,
					'callback' => array( $instance, 'carry' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'gatherpress_event_rules_refusal',
					'priority' => 10,
					'callback' => array( $instance, 'refuse_merging_occurrences' ),
				),
			),
			$instance
		);
	}

	/**
	 * The table is created once, and only then is it ready.
	 *
	 * @since TBD
	 *
	 * @covers ::table
	 * @covers ::is_ready
	 * @covers ::maybe_install
	 * @covers ::create_table
	 *
	 * @return void
	 */
	public function test_install(): void {
		global $wpdb;

		$instance = Occurrence_Link::get_instance();

		$this->assertSame( $wpdb->prefix . 'gatherpress_occurrence_comments', Occurrence_Link::table() );

		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$this->assertFalse( $instance->is_ready() );

		$instance->maybe_install();
		$this->assertTrue( $instance->is_ready() );

		// A failed create leaves it unready.
		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$break      = static fn( string $query ): string => str_starts_with( $query, 'SHOW' ) ? 'NOT SQL' : $query;
		$suppressed = $wpdb->suppress_errors( true );

		add_filter( 'query', $break );
		$instance->maybe_install();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertFalse( $instance->is_ready() );
		$this->assertNotFalse( get_transient( Occurrence_Link::INSTALL_FAILED_TRANSIENT ) );

		// A failed attempt waits before the next.
		$instance->maybe_install();
		$this->assertFalse( $instance->is_ready(), 'Not tried again yet.' );

		delete_transient( Occurrence_Link::INSTALL_FAILED_TRANSIENT );
		$instance->maybe_install();
		$this->assertTrue( $instance->is_ready() );
	}

	/**
	 * Only repeating events of a post type supporting both RSVPs and event dates keep RSVPs per occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::applies_to
	 *
	 * @return void
	 */
	public function test_applies_to(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		register_post_type(
			'gp_rsvp_only',
			array(
				'public'   => true,
				'supports' => array( Rsvp::SUPPORT ),
			)
		);
		$rsvp_only = $this->factory()->post->create( array( 'post_type' => 'gp_rsvp_only' ) );

		add_filter( 'gatherpress_event_rule_meta_write_allowed', '__return_true' );
		add_post_meta( $rsvp_only, 'gatherpress_rule', array( 'rrule' => 'FREQ=DAILY' ) );

		$this->assertTrue( $instance->applies_to( $series ) );
		$this->assertFalse( $instance->applies_to( $one_off ), 'Not repeating.' );
		$this->assertFalse( $instance->applies_to( $rsvp_only ), 'No event dates.' );

		remove_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );
		$this->assertFalse( $instance->applies_to( $series ), 'No RSVPs.' );
		add_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );

		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$this->assertFalse( $instance->applies_to( $series ), 'No table yet.' );
		$instance->maybe_install();

		unregister_post_type( 'gp_rsvp_only' );
	}

	/**
	 * The occurrence asked for if the event has it, else the occurrence being shown, else the first.
	 *
	 * @since TBD
	 *
	 * @covers ::resolve
	 * @covers ::has_occurrence
	 * @covers ::first_occurrence
	 * @covers ::show
	 * @covers ::context
	 *
	 * @return void
	 */
	public function test_resolve(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame(
			'20990112T190000',
			$instance->resolve( $one_off, '20990112T190000' ),
			'Kept as asked, so storage refuses it.'
		);
		$this->assertFalse( $instance->has_occurrence( $one_off, '20990112T190000' ) );
		$this->assertNull( $instance->resolve( $one_off ) );
		$this->assertNull(
			$instance->resolve( $this->factory()->post->create( array( 'post_type' => 'page' ) ), '20990112T190000' ),
			'Without RSVPs.'
		);
		$this->assertSame( array( 'postId' => $one_off ), $instance->context( $one_off ) );
		$this->assertSame( '20990105T190000', $instance->first_occurrence( $series ) );
		$this->assertSame( '', $instance->first_occurrence( $one_off ), 'No saved date.' );

		$this->assertSame( '20990112T190000', $instance->resolve( $series, '20990112T190000' ) );
		$this->assertSame(
			'20990113T190000',
			$instance->resolve( $series, '20990113T190000' ),
			'Not its occurrence: kept as asked, so storage refuses it.'
		);
		$this->assertSame( 'soon', $instance->resolve( $series, 'soon' ), 'Malformed: kept as asked.' );
		$this->assertSame( '20990105T190000', $instance->resolve( $series ) );
		$this->assertFalse( $instance->has_occurrence( $series, '20990113T190000' ) );

		$this->assertFalse( $instance->show( $series, '20990113T190000' ) );
		$this->assertTrue( $instance->show( $series, '20990119T190000' ) );
		$this->assertSame( '20990119T190000', $instance->resolve( $series ), 'The occurrence being shown.' );
		$this->assertSame(
			array(
				'postId'       => $series,
				'recurrenceId' => '20990119T190000',
			),
			$instance->context( $series )
		);
	}

	/**
	 * Linking, finding an RSVP's occurrence, the occurrences with RSVPs, and unlinking.
	 *
	 * @since TBD
	 *
	 * @covers ::link
	 * @covers ::occurrence_of
	 * @covers ::occurrences_with_rsvps
	 * @covers ::unlink
	 * @covers ::link_to_shown_occurrence
	 *
	 * @return void
	 */
	public function test_links(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$linked   = $this->rsvp( $series );
		$legacy   = $this->rsvp( $series );
		$plain    = $this->rsvp( $one_off );

		$this->assertTrue( $instance->link( $linked, $series, '20990112T190000' ) );
		$this->assertSame( '20990112T190000', $instance->occurrence_of( $linked ) );
		$this->assertSame(
			'20990105T190000',
			$instance->occurrence_of( $legacy ),
			'Without a row, the first occurrence.'
		);
		$this->assertNull( $instance->occurrence_of( $plain ) );
		$this->assertSame(
			array( '20990105T190000', '20990112T190000' ),
			$instance->occurrences_with_rsvps( $series )
		);
		$this->assertSame( array(), $instance->occurrences_with_rsvps( $one_off ) );

		$instance->show( $series, '20990119T190000' );
		$instance->link_to_shown_occurrence( $legacy );
		$instance->link_to_shown_occurrence( $plain );

		$this->assertSame( '20990119T190000', $instance->occurrence_of( $legacy ) );
		$this->assertNull( $instance->occurrence_of( $plain ), 'Not linked.' );

		wp_delete_comment( $linked, true );
		$this->assertSame(
			array( '20990105T190000', '20990119T190000' ),
			$instance->occurrences_with_rsvps( $series ),
			'Its row went with it.'
		);

		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$instance->unlink( $legacy );
		$instance->maybe_install();

		$this->assertSame( '20990119T190000', $instance->occurrence_of( $legacy ), 'Not unlinked without a table.' );
	}

	/**
	 * The occurrences of a page of RSVPs come from one query, as `occurrence_of()` gives each.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_of
	 *
	 * @return void
	 */
	public function test_occurrences_of(): void {
		global $wpdb;

		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$linked   = $this->rsvp( $series );
		$legacy   = $this->rsvp( $series );
		$undated  = $this->rsvp( $one_off );

		$instance->link( $linked, $series, '20990112T190000' );

		$comments = array_map( 'get_comment', array( $linked, $legacy, $undated ) );

		get_post_meta( $series );
		get_post_meta( $one_off );

		$before = $wpdb->num_queries;
		$found  = $instance->occurrences_of( array( ...$comments, 'not a comment' ) );

		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertSame(
			array(
				$linked  => '20990112T190000',
				$legacy  => '20990105T190000',
				$undated => null,
			),
			$found
		);

		foreach ( $found as $comment_id => $recurrence_id ) {
			$this->assertSame( $recurrence_id, $instance->occurrence_of( $comment_id ) );
		}

		$before = $wpdb->num_queries;

		$this->assertSame( array( $undated => null ), $instance->occurrences_of( array( $comments[2] ) ) );
		$this->assertSame( array(), $instance->occurrences_of( array() ) );
		$this->assertSame( $before, $wpdb->num_queries, 'Nothing to read without a repeating event.' );
	}

	/**
	 * Any comment on a repeating event has an occurrence, whether or not its post type supports RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::has_occurrences
	 * @covers ::linked_occurrence
	 * @covers ::linked_occurrences
	 *
	 * @return void
	 */
	public function test_linked_occurrences(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$linked   = $this->rsvp( $series );
		$legacy   = $this->rsvp( $series );

		$instance->link( $linked, $series, '20990112T190000' );

		$this->assertSame( '20990112T190000', $instance->linked_occurrence( $linked, $series ) );
		$this->assertSame(
			'20990105T190000',
			$instance->linked_occurrence( $legacy, $series ),
			'The first occurrence.'
		);
		$this->assertSame(
			array( $linked => '20990112T190000' ),
			$instance->linked_occurrences( array( $linked, $legacy ) ),
			'Only those with a row.'
		);

		$this->assertFalse( $instance->has_occurrences( $one_off ) );

		remove_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );
		$without_rsvps = array( $instance->has_occurrences( $series ), $instance->applies_to( $series ) );
		add_post_type_support( Event::POST_TYPE, Rsvp::SUPPORT );

		$this->assertSame( array( true, false ), $without_rsvps );

		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$without_table = $instance->has_occurrences( $series );
		update_option( Occurrence_Link::SCHEMA_OPTION, Occurrence_Link::SCHEMA_VERSION );

		$this->assertFalse( $without_table );
	}

	/**
	 * RSVPs and other comments count, whether or not the event still has their occurrence, but records don't.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_in_use
	 *
	 * @return void
	 */
	public function test_occurrences_in_use(): void {
		$instance = Occurrence_Link::get_instance();
		$post_id  = $this->series();
		$linked   = function ( string $type, string $status, string $recurrence_id ) use ( $instance, $post_id ): void {
			$comment_id = $this->factory()->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_type'    => $type,
				)
			);

			$instance->link( $comment_id, $post_id, $recurrence_id );
			$this->set_comment_status( $comment_id, $status );
		};

		// Without a row, so the first occurrence's.
		$this->rsvp( $post_id );
		$this->assertSame( array(), $instance->occurrences_in_use( $post_id ) );

		$linked( Rsvp::COMMENT_TYPE, '1', '20990120T190000' );
		$linked( Rsvp::COMMENT_TYPE, '1', '20990120T190000' );
		$linked( 'comment', '0', '20990121' );
		$linked( 'note', '1', '20990126T190000' );
		$linked( 'comment', 'spam', '20990122T190000' );
		$linked( 'comment', 'trash', '20990123T190000' );
		$linked( Rsvp::COMMENT_TYPE, Schedule_Change::MOVED, '20990124T190000' );
		$linked( Rsvp::COMMENT_TYPE, Schedule_Change::CANCELED, '20990125T190000' );

		$found = $instance->occurrences_in_use( $post_id );

		sort( $found );
		$this->assertSame( array( '20990120T190000', '20990121' ), $found );
		$this->assertSame( array(), $instance->occurrences_in_use( 0 ), 'Not a repeating event.' );
	}

	/**
	 * A series can't stop repeating while an occurrence after its first has RSVPs.
	 *
	 * @since TBD
	 *
	 * @covers ::refuse_merging_occurrences
	 *
	 * @return void
	 */
	public function test_refuse_merging_occurrences(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$first    = $this->rsvp( $series );
		$later    = $this->rsvp( $series );
		$other    = new WP_Error( 'other' );

		$instance->link( $first, $series, '20990105T190000' );

		$this->assertNull(
			$instance->refuse_merging_occurrences( null, $series, array() ),
			'Only the first occurrence.'
		);

		$instance->link( $later, $series, '20990112T190000' );

		$this->assertSame(
			$other,
			$instance->refuse_merging_occurrences( $other, $series, array() ),
			'Another refusal.'
		);
		$this->assertNull(
			$instance->refuse_merging_occurrences( null, $series, array( array() ) ),
			'Rules are kept.'
		);

		$refusal = ( new Event( $series ) )->rules()->replace( array() );

		$this->assertInstanceOf( WP_Error::class, $refusal );
		$this->assertSame( 'gatherpress_rules_occurrence_rsvps', $refusal->get_error_code() );
		$this->assertNotEmpty( ( new Event( $series ) )->rules()->all(), 'The rules stay.' );

		wp_delete_comment( $later, true );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array() ), 'Once the later RSVP is gone.' );
	}

	/**
	 * Carrying occurrences leaves the rows alone without the table, or for a post type without event dates.
	 *
	 * @since TBD
	 *
	 * @covers ::carry
	 *
	 * @return void
	 */
	public function test_carry_skips(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$rsvp     = $this->rsvp( $series );
		$map      = array( '20990112T190000' => '20990112T200000' );

		$instance->link( $rsvp, $series, '20990112T190000' );

		// Without the table.
		delete_option( Occurrence_Link::SCHEMA_OPTION );
		$this->assertTrue( $instance->carry( true, $series, $map, null ) );
		update_option( Occurrence_Link::SCHEMA_OPTION, Occurrence_Link::SCHEMA_VERSION );

		$this->assertSame( '20990112T190000', $instance->occurrence_of( $rsvp ), 'Not moved without the table.' );

		// For a post type without event dates.
		remove_post_type_support( Event::POST_TYPE, Event::SUPPORT );
		$this->assertTrue( $instance->carry( true, $series, $map, null ) );
		add_post_type_support( Event::POST_TYPE, Event::SUPPORT );

		$this->assertSame( '20990112T190000', $instance->occurrence_of( $rsvp ), 'Not moved without event dates.' );

		$this->assertTrue( $instance->carry( true, $series, $map, null ) );

		$this->assertSame( '20990112T200000', $instance->occurrence_of( $rsvp ), 'Moved otherwise.' );
	}

	/**
	 * A query on one occurrence finds its RSVPs, and the first occurrence also the unlinked ones.
	 *
	 * @since TBD
	 *
	 * @covers ::scope_clauses
	 * @covers ::scope_sql
	 * @covers ::vary_cache_key
	 *
	 * @return void
	 */
	public function test_scope(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$first    = $this->rsvp( $series );
		$second   = $this->rsvp( $series );
		$legacy   = $this->rsvp( $series );

		$instance->link( $first, $series, '20990105T190000' );
		$instance->link( $second, $series, '20990112T190000' );

		$this->assertEqualsCanonicalizing( array( $first, $legacy ), $this->found( $series, '20990105T190000' ) );
		$this->assertSame( array( $second ), $this->found( $series, '20990112T190000' ) );
		$this->assertSame( array(), $this->found( $series, '20990119T190000' ) );

		$query = new WP_Comment_Query();

		$query->query_vars = array( 'post_id' => $series );
		$clauses           = array( 'where' => '' );

		$this->assertSame( $clauses, $instance->scope_clauses( $clauses, $query ), 'No occurrence.' );

		$query->query_vars[ Occurrence_Link::QUERY_VAR ] = '20990112T190000';
		$query->query_vars['cache_domain']               = 'core';
		$instance->vary_cache_key( $query );

		$this->assertSame(
			'core:gatherpress_occurrence_20990112T190000:20990105T190000',
			$query->query_vars['cache_domain']
		);

		// A schedule that moves the first occurrence gives the same occurrence a new key.
		( new Event( $series ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-10',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=SA',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$moved = new WP_Comment_Query();

		$moved->query_vars = array(
			'post_id'                  => $series,
			Occurrence_Link::QUERY_VAR => '20990112T190000',
			'cache_domain'             => 'core',
		);
		$instance->vary_cache_key( $moved );
		$this->assertNotSame( $query->query_vars['cache_domain'], $moved->query_vars['cache_domain'] );

		$plain = new WP_Comment_Query();

		$plain->query_vars = array( 'cache_domain' => 'core' );
		$instance->vary_cache_key( $plain );
		$this->assertSame( 'core', $plain->query_vars['cache_domain'] );
	}

	/**
	 * A comment-form RSVP shows its posted occurrence, and core's duplicate check is turned off for it.
	 *
	 * @since TBD
	 *
	 * @covers ::prepare_form_submission
	 *
	 * @return void
	 */
	public function test_prepare_form_submission(): void {
		$instance = Occurrence_Link::get_instance();
		$series   = $this->series();
		$one_off  = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$instance->prepare_form_submission( $one_off );
		$this->assertFalse( has_filter( 'duplicate_comment_id', '__return_zero' ) );

		$this->set_post_params( array( Occurrence_Link::FORM_FIELD => '20990112T190000' ) );
		$instance->prepare_form_submission( $series );

		$this->assertSame( 10, has_filter( 'duplicate_comment_id', '__return_zero' ) );
		$this->assertSame( '20990112T190000', $instance->resolve( $series ) );

		remove_filter( 'duplicate_comment_id', '__return_zero' );
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		$instance->prepare_form_submission( $series );

		$this->assertSame( '20990105T190000', $instance->resolve( $series ), 'No posted occurrence: the first.' );
		remove_filter( 'duplicate_comment_id', '__return_zero' );
	}
}
