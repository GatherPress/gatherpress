<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Comments.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Comments as Occurrence_Comments;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Comment_Query;
use WP_Query;
use WP_REST_Request;

/**
 * Class Test_Comments.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Comments
 */
class Test_Comments extends Base {

	/**
	 * The series' first three occurrences.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST  = '20990105T190000';
	const SECOND = '20990112T190000';
	const THIRD  = '20990119T190000';

	/**
	 * Reset what the singletons remember, and the table's rows.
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
		$this->forget();
	}

	/**
	 * Leave the singletons as other tests expect them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->forget();
		$GLOBALS['wp_rewrite']->remove_permastruct( Event::POST_TYPE );
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * Forget the shown occurrences, looked-up URLs and comment occurrences.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function forget(): void {
		Utility::set_and_get_hidden_property( Current_Occurrence::get_instance(), 'current', array() );
		Utility::set_and_get_hidden_property( Occurrence_Comments::get_instance(), 'urls', array() );
		Utility::set_and_get_hidden_property( Occurrence_Comments::get_instance(), 'dates', array() );
		Utility::set_and_get_hidden_property( Occurrence_Comments::get_instance(), 'unread', array() );
	}

	/**
	 * The rule rows for every Monday at a time from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param string $time The start time.
	 *
	 * @return array<int, array<string, mixed>> The rows.
	 */
	protected function rules( string $time = '19:00' ): array {
		return array(
			array(
				'starts_on' => '2099-01-05',
				'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
				'times'     => array( $time ),
				'timezone'  => 'UTC',
				'duration'  => 60,
			),
		);
	}

	/**
	 * A published event repeating every Monday at 19:00 UTC from January 5, 2099.
	 *
	 * @since TBD
	 *
	 * @param string $post_type The post type.
	 *
	 * @return int The post ID.
	 */
	protected function series( string $post_type = Event::POST_TYPE ): int {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'draft',
				'post_name'   => 'comment-dates-' . wp_rand(),
			)
		);

		( new Event( $post_id ) )->rules()->replace( $this->rules() );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return $post_id;
	}

	/**
	 * Insert a comment on an event.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $data    More comment data.
	 *
	 * @return int The comment ID.
	 */
	protected function comment( int $post_id, array $data = array() ): int {
		return (int) wp_insert_comment(
			array_merge(
				array(
					'comment_post_ID'  => $post_id,
					'comment_content'  => 'Hello.',
					'comment_author'   => 'Ada',
					'comment_approved' => 1,
				),
				$data
			)
		);
	}

	/**
	 * Insert a comment while an event shows an occurrence.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param string               $date    The occurrence.
	 * @param array<string, mixed> $data    More comment data.
	 *
	 * @return int The comment ID.
	 */
	protected function comment_on( int $post_id, string $date, array $data = array() ): int {
		return Occurrence_Link::get_instance()->with_occurrence(
			$post_id,
			$date,
			fn(): int => $this->comment( $post_id, $data )
		);
	}

	/**
	 * A comment left without a row, as from before comments had occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return int The comment ID.
	 */
	protected function legacy( int $post_id ): int {
		$comment_id = $this->comment( $post_id );

		Occurrence_Link::get_instance()->unlink( $comment_id );
		clean_comment_cache( $comment_id );

		return $comment_id;
	}

	/**
	 * The IDs of an event's comments.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id The event post ID.
	 * @param array<string, mixed> $args    More query args.
	 *
	 * @return int[] The comment IDs, in order.
	 */
	protected function found( int $post_id, array $args = array() ): array {
		$ids = array_map(
			'intval',
			get_comments(
				array_merge(
					array(
						'post_id' => $post_id,
						'fields'  => 'ids',
					),
					$args
				)
			)
		);

		sort( $ids );

		return $ids;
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
		$instance = Occurrence_Comments::get_instance();
		$hooks    = array(
			array( 'filter', 'url_to_postid', 10, 'remember_url' ),
			array( 'filter', 'comment_id_fields', 10, 'add_form_field' ),
			array( 'filter', 'duplicate_comment_id', 10, 'check_duplicate' ),
			array( 'action', 'wp_insert_comment', PHP_INT_MIN, 'link_new_comment' ),
			array( 'action', 'pre_get_comments', 9, 'scope_query' ),
			array( 'filter', 'the_comments', 10, 'remember_occurrences' ),
			array( 'filter', 'get_comments_number', 10, 'count' ),
			array( 'filter', 'get_comment_link', 10, 'comment_link' ),
			array( 'filter', 'comment_feed_join', 10, 'feed_join' ),
			array( 'filter', 'comment_feed_where', 10, 'feed_where' ),
			array( 'filter', 'rest_comment_collection_params', 10, 'add_rest_param' ),
			array( 'filter', 'rest_comment_query', 10, 'scope_rest_query' ),
			array( 'action', 'clean_comment_cache', 10, 'forget_occurrence' ),
			array( 'filter', 'gatherpress_event_occurrences_carry_result', 11, 'forget_occurrences' ),
		);

		$this->assert_hooks(
			array_map(
				static fn( array $hook ): array => array(
					'type'     => $hook[0],
					'name'     => $hook[1],
					'priority' => $hook[2],
					'callback' => array( $instance, $hook[3] ),
				),
				$hooks
			),
			$instance
		);
	}

	/**
	 * A comment goes to the occurrence shown, a reply to its parent's, and one with neither to the next occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::link_new_comment
	 * @covers ::occurrence_for
	 * @covers ::occurrence_of
	 * @covers ::shown
	 * @covers ::is_rsvp
	 * @covers ::is_editorial
	 *
	 * @return void
	 */
	public function test_new_comment(): void {
		$dates   = Occurrence_Comments::get_instance();
		$series  = $this->series();
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$second  = $this->comment_on( $series, self::SECOND );
		$like    = $this->comment_on( $series, self::THIRD, array( 'comment_type' => 'like' ) );
		$reply   = $this->comment( $series, array( 'comment_parent' => $second ) );
		$foreign = $this->comment( $series, array( 'comment_parent' => $this->comment( $one_off ) ) );
		$note    = $this->comment_on( $series, self::SECOND, array( 'comment_type' => 'note' ) );
		$rsvp    = $this->comment_on( $series, self::SECOND, array( 'comment_type' => Rsvp::COMMENT_TYPE ) );

		$this->assertSame( self::SECOND, $dates->occurrence_of( $second ) );
		$this->assertSame( self::THIRD, $dates->occurrence_of( $like ), 'Any type.' );
		$this->assertSame( self::SECOND, $dates->occurrence_of( $reply ) );
		$this->assertSame(
			self::FIRST,
			$dates->occurrence_of( $foreign ),
			'The next occurrence, not a parent elsewhere.'
		);
		$this->assertNull( $dates->occurrence_of( $note ) );
		$this->assertNull( $dates->occurrence_of( $this->comment( $one_off ) ) );
		$this->assertNull( $dates->occurrence_of( 0 ), 'No comment.' );
		$this->assertSame(
			self::FIRST,
			Occurrence_Link::get_instance()->linked_occurrence( $rsvp, $series ),
			'An RSVP is left to its own class.'
		);
	}

	/**
	 * Without an occurrence to go by, a running series' comment goes to its next occurrence, and an old one stays on
	 * its first.
	 *
	 * @since TBD
	 *
	 * @covers ::link_new_comment
	 * @covers ::occurrence_for
	 *
	 * @return void
	 */
	public function test_new_comment_on_running_series(): void {
		$series = $this->series();
		$rules  = $this->rules();

		$rules[0]['starts_on'] = '2020-01-06';
		( new Event( $series ) )->rules()->replace( $rules );

		$next = ( new Event( $series ) )->occurrences()->primary()->recurrence_id;

		$this->assertGreaterThan( '2020-01-06', $next );
		$this->assertSame( $next, Occurrence_Comments::get_instance()->occurrence_of( $this->comment( $series ) ) );
		$this->assertSame(
			'20200106T190000',
			Occurrence_Comments::get_instance()->occurrence_of( $this->legacy( $series ) )
		);
	}

	/**
	 * Imported comments get no row.
	 *
	 * @since TBD
	 *
	 * @covers ::link_new_comment
	 *
	 * @return void
	 */
	public function test_import(): void {
		$series = $this->series();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
		do_action( 'import_start' );
		$imported = $this->comment_on( $series, self::SECOND );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The importer's hook.
		do_action( 'import_end' );

		$this->assertSame( self::FIRST, Occurrence_Comments::get_instance()->occurrence_of( $imported ) );
		$this->assertSame(
			self::SECOND,
			Occurrence_Comments::get_instance()->occurrence_of( $this->comment_on( $series, self::SECOND ) ),
			'After it.'
		);
	}

	/**
	 * The occurrence a form was posted with comes first, unless the event doesn't have it.
	 *
	 * @since TBD
	 *
	 * @covers ::add_form_field
	 * @covers ::posted_occurrence
	 * @covers ::occurrence_for
	 *
	 * @return void
	 */
	public function test_form(): void {
		$dates  = Occurrence_Comments::get_instance();
		$series = $this->series();

		$this->assertStringNotContainsString( Occurrence_Link::FORM_FIELD, get_comment_id_fields( $series ) );

		$fields = Occurrence_Link::get_instance()->with_occurrence(
			$series,
			self::SECOND,
			static fn(): string => get_comment_id_fields( $series )
		);

		$this->assertStringContainsString( 'name="gatherpress_recurrence_id" value="' . self::SECOND . '"', $fields );

		$this->set_post_params(
			array(
				'comment_post_ID'           => (string) $series,
				Occurrence_Link::FORM_FIELD => self::SECOND,
			)
		);

		$this->assertSame( self::SECOND, $dates->occurrence_of( $this->comment_on( $series, self::THIRD ) ) );
		$this->assertSame(
			self::THIRD,
			$dates->occurrence_of( $this->comment_on( $this->series(), self::THIRD ) ),
			'Posted for another event.'
		);

		remove_all_filters( 'gatherpress_pre_get_http_input' );
		$this->set_post_params(
			array(
				'comment_post_ID'           => (string) $series,
				Occurrence_Link::FORM_FIELD => '20990113T190000',
			)
		);

		$this->assertSame(
			self::THIRD,
			$dates->occurrence_of( $this->comment_on( $series, self::THIRD ) ),
			'An occurrence the event does not have.'
		);
	}

	/**
	 * A comment about an occurrence's URL goes to that occurrence, as a pingback, webmention or fediverse reply is.
	 *
	 * @since TBD
	 *
	 * @covers ::remember_url
	 * @covers ::looked_up_occurrence
	 *
	 * @return void
	 */
	public function test_looked_up_url(): void {
		global $wp_rewrite;

		$dates = Occurrence_Comments::get_instance();

		$this->set_permalink_structure( '/%postname%/' );
		get_post_type_object( Event::POST_TYPE )->add_rewrite_rules();
		Occurrence_Pages::get_instance()->add_rewrite_rules();
		$wp_rewrite->flush_rules( false );

		$series = $this->series();
		$plain  = get_permalink( $series );
		$other  = get_permalink( $this->factory()->post->create() );

		$this->assertSame( $series, url_to_postid( $plain . self::SECOND . '/' ) );
		url_to_postid( $other );
		$this->assertSame( self::SECOND, $dates->occurrence_of( $this->comment( $series ) ), 'In the path.' );
		$this->assertSame( self::FIRST, $dates->occurrence_of( $this->comment( $series ) ), 'Used once.' );

		url_to_postid( $plain . '?' . Occurrence_Pages::QUERY_VAR . '=' . self::THIRD );
		$this->assertSame( self::THIRD, $dates->occurrence_of( $this->comment( $series ) ), 'In the query.' );

		url_to_postid( $plain . '?' . Occurrence_Pages::QUERY_VAR . '[]=' . self::THIRD );
		$this->assertSame( self::FIRST, $dates->occurrence_of( $this->comment( $series ) ), 'Not a string.' );

		url_to_postid( $plain . self::SECOND . '/' );
		url_to_postid( $plain );
		$this->assertSame(
			self::FIRST,
			$dates->occurrence_of( $this->comment( $series ) ),
			'The last URL names none.'
		);

		foreach ( range( 1, Occurrence_Comments::MAX_URLS + 5 ) as $number ) {
			url_to_postid( $other . '?n=' . $number );
		}

		$this->assertCount( Occurrence_Comments::MAX_URLS, Utility::get_hidden_property( $dates, 'urls' ) );
		$this->assertNull( $dates->remember_url( null ) );
		$this->assertCount( Occurrence_Comments::MAX_URLS, Utility::get_hidden_property( $dates, 'urls' ) );
	}

	/**
	 * The same comment is allowed on two occurrences, but not twice on one.
	 *
	 * @since TBD
	 *
	 * @covers ::check_duplicate
	 *
	 * @return void
	 */
	public function test_duplicates(): void {
		$dates  = Occurrence_Comments::get_instance();
		$series = $this->series();
		$first  = $this->comment_on( $series, self::SECOND, array( 'comment_author_email' => 'ada@example.org' ) );
		$data   = array(
			'comment_post_ID'      => $series,
			'comment_content'      => 'Hello.',
			'comment_author'       => 'Ada',
			'comment_author_email' => 'ada@example.org',
		);
		$on     = function ( string $date, array $changes = array() ) use ( $series, $first, $data ): mixed {
			return Occurrence_Link::get_instance()->with_occurrence(
				$series,
				$date,
				static fn(): mixed => Occurrence_Comments::get_instance()->check_duplicate(
					$first,
					array_merge( $data, $changes )
				)
			);
		};

		$this->assertSame( $first, $on( self::SECOND ) );
		$this->assertSame( $first, $on( self::SECOND, array( 'comment_author' => 'Ada L' ) ), 'By email.' );
		$this->assertSame( 0, $on( self::THIRD ) );
		$this->assertSame( 0, $on( self::SECOND, array( 'comment_content' => 'Bye.' ) ) );
		$this->assertSame(
			0,
			$on(
				self::SECOND,
				array(
					'comment_author'       => 'Bo',
					'comment_author_email' => '',
				)
			)
		);

		$this->assertSame( $first, $on( self::THIRD, array( 'comment_parent' => 5 ) ), 'A reply.' );
		$this->assertSame( $first, $on( self::THIRD, array( 'comment_type' => Rsvp::COMMENT_TYPE ) ), 'An RSVP.' );
		$this->assertNull( $dates->check_duplicate( null, $data ), 'None to begin with.' );
		$this->assertSame( 7, $dates->check_duplicate( 7, array() ), 'Not a repeating event.' );

		wp_trash_comment( $first );
		$this->assertSame( 0, $on( self::SECOND ), 'In the trash.' );
	}

	/**
	 * While an event shows an occurrence, comment queries and counts on it are that occurrence's.
	 *
	 * @since TBD
	 *
	 * @covers ::scope_query
	 * @covers ::count
	 *
	 * @return void
	 */
	public function test_scope_and_count(): void {
		$link   = Occurrence_Link::get_instance();
		$series = $this->series();
		$legacy = $this->legacy( $series );
		$second = $this->comment_on( $series, self::SECOND );
		$note   = $this->comment( $series, array( 'comment_type' => 'note' ) );

		$this->assertSame(
			array( $legacy, $second ),
			$this->found( $series ),
			'Every occurrence outside an occurrence.'
		);
		$this->assertSame( 2, (int) get_comments_number( $series ) );

		$link->show( $series, self::FIRST );
		$this->assertSame( array( $legacy ), $this->found( $series ), 'Without a row, the first occurrence.' );

		$link->show( $series, self::SECOND );
		$this->assertSame( array( $second ), $this->found( $series ) );
		$this->assertSame( 1, (int) get_comments_number( $series ) );
		$this->assertSame(
			array( $legacy, $second ),
			$this->found( $series, array( Occurrence_Link::QUERY_VAR => '' ) ),
			'Every occurrence, asked for.'
		);
		$this->assertSame(
			array( $note ),
			$this->found( $series, array( 'type' => 'note' ) ),
			'Notes have no occurrence.'
		);

		$link->show( $series, self::THIRD );
		$this->assertSame( array(), $this->found( $series ) );
		$this->assertSame( 0, (int) get_comments_number( $series ) );

		$query             = new WP_Comment_Query();
		$query->query_vars = array(
			'post_id'  => $series,
			'type__in' => array( Rsvp::COMMENT_TYPE ),
		);
		Occurrence_Comments::get_instance()->scope_query( $query );
		$this->assertArrayNotHasKey( Occurrence_Link::QUERY_VAR, $query->query_vars, 'RSVP queries name their own.' );
	}

	/**
	 * An event type without RSVPs is counted per occurrence too.
	 *
	 * @since TBD
	 *
	 * @covers ::count
	 * @covers ::link_new_comment
	 *
	 * @return void
	 */
	public function test_count_without_rsvps(): void {
		register_post_type(
			'gp_talk',
			array(
				'public'   => true,
				'supports' => array( 'title', 'comments', Event::SUPPORT ),
			)
		);

		$series = $this->series( 'gp_talk' );

		$this->comment_on( $series, self::FIRST );
		$this->comment_on( $series, self::SECOND );
		$this->comment_on( $series, self::SECOND );

		$all = (int) get_comments_number( $series );

		Occurrence_Link::get_instance()->show( $series, self::SECOND );

		$one = (int) get_comments_number( $series );

		unregister_post_type( 'gp_talk' );

		$this->assertSame( array( 3, 2 ), array( $all, $one ) );
	}

	/**
	 * A date-scoped query remembers its comments' occurrences until something changes them.
	 *
	 * @since TBD
	 *
	 * @covers ::remember_occurrences
	 * @covers ::forget_occurrence
	 * @covers ::forget_occurrences
	 * @covers ::occurrence_of
	 *
	 * @return void
	 */
	public function test_remembered_occurrences(): void {
		global $wpdb;

		$dates  = Occurrence_Comments::get_instance();
		$series = $this->series();
		$second = $this->comment_on( $series, self::SECOND );
		$args   = array(
			'post_id'                  => $series,
			Occurrence_Link::QUERY_VAR => self::SECOND,
		);

		get_comments( $args );
		$queries = $wpdb->num_queries;
		$this->assertSame( self::SECOND, $dates->occurrence_of( $second ) );
		$this->assertSame( $queries, $wpdb->num_queries, 'Remembered.' );

		Occurrence_Link::get_instance()->link( $second, $series, self::THIRD );
		$this->assertSame( self::THIRD, $dates->occurrence_of( $second ), 'Forgotten once linked elsewhere.' );

		$query             = new WP_Comment_Query();
		$query->query_vars = $args;

		$this->assertSame( array( 5 ), $dates->remember_occurrences( array( 5 ), $query ), 'Not a comment.' );
		$query->query_vars = array();
		$dates->remember_occurrences( array( get_comment( $second ) ), $query );
		$this->assertSame( self::THIRD, $dates->occurrence_of( $second ), 'A query without an occurrence.' );

		$this->assertTrue( $dates->forget_occurrences( true ) );
		$this->assertSame( array(), Utility::get_hidden_property( $dates, 'dates' ) );
	}

	/**
	 * A list of comments from any occurrences reads their occurrences in one query, however long it is.
	 *
	 * @since TBD
	 *
	 * @covers ::remember_occurrences
	 * @covers ::read_occurrences
	 * @covers ::occurrence_of
	 * @covers ::forget_occurrence
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::linked_occurrences
	 *
	 * @return void
	 */
	public function test_listed_occurrences_are_read_together(): void {
		global $wpdb;

		$dates   = Occurrence_Comments::get_instance();
		$series  = $this->series();
		$other   = $this->series();
		$plain   = $this->comment( $this->factory()->post->create() );
		$legacy  = $this->legacy( $series );
		$third   = $this->comment_on( $other, self::THIRD );
		$note    = $this->comment( $series, array( 'comment_type' => 'note' ) );
		$seconds = array();

		for ( $i = 0; $i < 10; $i++ ) {
			$seconds[] = $this->comment_on(
				$series,
				self::SECOND,
				array( 'comment_date_gmt' => sprintf( '2026-01-01 00:00:%02d', $i ) )
			);
		}

		$read = static function ( array $ids ) use ( $dates, $wpdb ): array {
			wp_cache_flush();
			get_comments( array( 'comment__in' => $ids ) );

			$queries = $wpdb->num_queries;
			$found   = array_map( array( $dates, 'occurrence_of' ), $ids );

			return array( $found, $wpdb->num_queries - $queries );
		};

		list( , $few ) = $read( array( $legacy, $seconds[0] ) );
		$this->forget();
		list( $found, $many ) = $read( array( $legacy, ...$seconds ) );

		$this->assertSame( array( self::FIRST, ...array_fill( 0, 10, self::SECOND ) ), $found );
		$this->assertSame( $few, $many, 'No more queries for a longer list.' );

		$this->forget();
		$this->assertSame(
			$few,
			$read( array( ...array_reverse( $seconds ), $legacy ) )[1],
			'Nor when read in the other order.'
		);

		$this->forget();
		$this->assertSame(
			array( self::THIRD, null, self::FIRST ),
			$read( array( $third, $plain, $legacy ) )[0],
			'Across events, with one that does not repeat.'
		);

		$this->forget();
		$this->assertSame( array( null ), $read( array( $plain ) )[0], 'No repeating event at all.' );

		$this->forget();
		get_comments(
			array(
				'comment__in' => array( $note, $third ),
				'type__in'    => array( 'note', 'comment' ),
			)
		);
		$this->assertSame(
			array( get_current_blog_id() => array( $third => $other ) ),
			Utility::get_hidden_property( $dates, 'unread' ),
			'Notes have no occurrence.'
		);

		wp_delete_comment( $third, true );
		$this->assertNull( $dates->occurrence_of( $third ), 'Deleted since it was listed.' );
	}

	/**
	 * A comment's link is on its occurrence's page, and counts pages within that occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::comment_link
	 *
	 * @return void
	 */
	public function test_comment_link(): void {
		$this->set_permalink_structure( '' );

		$link   = Occurrence_Link::get_instance();
		$series = $this->series();

		update_option( 'page_comments', 1 );
		update_option( 'comments_per_page', 1 );
		update_option( 'default_comments_page', 'oldest' );

		$this->comment_on( $series, self::FIRST, array( 'comment_date' => '2026-01-01 00:00:00' ) );
		$this->comment_on( $series, self::FIRST, array( 'comment_date' => '2026-01-02 00:00:00' ) );

		$second = $this->comment_on( $series, self::SECOND, array( 'comment_date' => '2026-01-03 00:00:00' ) );
		$page   = $link->with_occurrence( $series, self::SECOND, static fn(): string => get_permalink( $series ) );
		$url    = $page . '#comment-' . $second;

		$this->assertStringContainsString( self::SECOND, $page );
		$this->assertSame( $url, get_comment_link( $second ), 'The first page of its occurrence.' );

		$link->show( $series, self::FIRST );
		$this->assertSame( $url, get_comment_link( $second ), 'From another occurrence.' );
		$link->show( $series, self::SECOND );
		$this->assertSame( $url, get_comment_link( $second ), 'From its own.' );
		$this->forget();

		$rsvp  = $this->comment( $series, array( 'comment_type' => Rsvp::COMMENT_TYPE ) );
		$plain = $this->comment( $this->factory()->post->create() );

		$this->assertStringNotContainsString( Occurrence_Pages::QUERY_VAR, get_comment_link( $rsvp ) );
		$this->assertStringNotContainsString( Occurrence_Pages::QUERY_VAR, get_comment_link( $plain ) );
	}

	/**
	 * A comment's link opens its occurrence for an event type without pretty links, on a site that has them.
	 *
	 * @since TBD
	 *
	 * @covers ::comment_link
	 * @covers \GatherPress\Core\Event\Occurrence\Pages::split_key
	 *
	 * @return void
	 */
	public function test_comment_link_without_pretty_links(): void {
		register_post_type(
			'gp_plain_event',
			array(
				'public'   => true,
				'rewrite'  => false,
				'supports' => array( 'title', 'comments', Event::SUPPORT ),
			)
		);
		$this->set_permalink_structure( '/%postname%/' );
		// Core skips the redirect on a site with a port in its URL, as a test site can have.
		add_filter( 'option_home', static fn(): string => 'http://example.org', 11 );

		$series = $this->series( 'gp_plain_event' );

		update_option( 'comments_per_page', 1 );
		update_option( 'default_comments_page', 'oldest' );

		$this->comment_on( $series, self::SECOND, array( 'comment_date' => '2026-01-01 00:00:00' ) );

		$second = $this->comment_on( $series, self::SECOND, array( 'comment_date' => '2026-01-02 00:00:00' ) );

		foreach ( array( 0, 2 ) as $page ) {
			update_option( 'page_comments', $page ? 1 : 0 );
			$this->forget();
			$this->go_to( get_comment_link( $second ) );

			$this->assertSame( $series, get_queried_object_id() );
			$this->assertSame( self::SECOND, get_query_var( Occurrence_Pages::QUERY_VAR ) );
			$this->assertSame( $page, (int) get_query_var( 'cpage' ) );
			$this->assertNull( redirect_canonical( get_comment_link( $second ), false ), 'No redirect.' );
		}

		unregister_post_type( 'gp_plain_event' );
	}

	/**
	 * An occurrence's comments feed has only its comments.
	 *
	 * @since TBD
	 *
	 * @covers ::feed_join
	 * @covers ::feed_where
	 * @covers ::feed_scope
	 *
	 * @return void
	 */
	public function test_feed(): void {
		$series = $this->series();
		$first  = $this->comment_on( $series, self::FIRST );
		$second = $this->comment_on( $series, self::SECOND );
		$feed   = static function ( array $vars ) use ( $series ): array {
			$query = new WP_Query(
				array_merge(
					array(
						'p'         => $series,
						'post_type' => Event::POST_TYPE,
						'feed'      => 'rss2',
					),
					$vars
				)
			);
			$ids   = array_map( 'intval', wp_list_pluck( $query->comments, 'comment_ID' ) );

			sort( $ids );

			return $ids;
		};

		$this->assertSame( array( $first, $second ), $feed( array( 'withcomments' => 1 ) ), 'The series.' );
		$this->assertSame(
			array( $second ),
			$feed(
				array(
					'withcomments'              => 1,
					Occurrence_Pages::QUERY_VAR => self::SECOND,
				)
			)
		);

		$list = new WP_Query();
		$list->set( Occurrence_Pages::QUERY_VAR, self::SECOND );
		$this->assertSame( 'x', Occurrence_Comments::get_instance()->feed_where( 'x', $list ), 'Not one event.' );
	}

	/**
	 * REST can list one occurrence's comments.
	 *
	 * @since TBD
	 *
	 * @covers ::add_rest_param
	 * @covers ::scope_rest_query
	 *
	 * @return void
	 */
	public function test_rest(): void {
		$series = $this->series();
		$first  = $this->comment_on( $series, self::FIRST );
		$second = $this->comment_on( $series, self::SECOND );
		$list   = static function ( array $params ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
			$request->set_query_params( $params );
			$ids = array_column( (array) rest_do_request( $request )->get_data(), 'id' );
			sort( $ids );
			return $ids;
		};

		$this->assertSame( array( $first, $second ), $list( array( 'post' => array( $series ) ) ) );
		$this->assertSame(
			array( $second ),
			$list(
				array(
					'post'                     => array( $series ),
					Occurrence_Link::QUERY_VAR => self::SECOND,
				)
			)
		);
		$this->assertSame(
			array( $first, $second ),
			$list(
				array(
					'post'                     => array( $series, $this->factory()->post->create() ),
					Occurrence_Link::QUERY_VAR => self::SECOND,
				)
			),
			'An occurrence belongs to one event.'
		);
	}

	/**
	 * A schedule change takes comments along, and one that stops repeating keeps them all.
	 *
	 * @since TBD
	 *
	 * @covers ::forget_occurrences
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::carry
	 * @covers \GatherPress\Core\Rsvp\Occurrence_Link::pin_unlinked
	 *
	 * @return void
	 */
	public function test_schedule_change(): void {
		$dates  = Occurrence_Comments::get_instance();
		$series = $this->series();
		$legacy = $this->legacy( $series );
		$second = $this->comment_on( $series, self::SECOND );

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( $this->rules( '20:00' ) ) );
		$this->assertSame( '20990105T200000', $dates->occurrence_of( $legacy ) );
		$this->assertSame( '20990112T200000', $dates->occurrence_of( $second ) );

		$rules                 = $this->rules( '20:00' );
		$rules[0]['starts_on'] = '2099-01-12';
		$this->assertTrue( ( new Event( $series ) )->rules()->replace( $rules ) );
		$this->assertSame(
			'20990105T200000',
			$dates->occurrence_of( $legacy ),
			'Kept with its occurrence, not the new first.'
		);

		$this->assertTrue( ( new Event( $series ) )->rules()->replace( array() ) );
		$this->assertNull( $dates->occurrence_of( $second ) );
		$this->assertSame( array( $legacy, $second ), $this->found( $series ) );
	}

	/**
	 * The occurrences with comments leave out RSVPs and notes.
	 *
	 * @since TBD
	 *
	 * @covers ::occurrences_with_comments
	 *
	 * @return void
	 */
	public function test_occurrences_with_comments(): void {
		$dates  = Occurrence_Comments::get_instance();
		$series = $this->series();
		$rsvp   = $this->comment( $series, array( 'comment_type' => Rsvp::COMMENT_TYPE ) );

		Occurrence_Link::get_instance()->link( $rsvp, $series, self::THIRD );
		$this->comment_on( $series, self::SECOND );

		$this->assertSame( array( self::FIRST, self::SECOND ), $dates->occurrences_with_comments( $series ) );
		$this->assertSame( array(), $dates->occurrences_with_comments( $this->factory()->post->create() ) );
	}
}
