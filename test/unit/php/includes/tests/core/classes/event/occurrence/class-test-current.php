<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Current.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence;
use GatherPress\Core\Event\Query;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionProperty;
use RuntimeException;
use WeakMap;
use WP_Post;
use WP_Query;

/**
 * Class Test_Current.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Current
 */
class Test_Current extends Base {

	/**
	 * An occurrence as the index gives it.
	 *
	 * @since TBD
	 *
	 * @param string $key The occurrence's recurrence ID.
	 *
	 * @return array<string, string> The occurrence.
	 */
	protected function occurrence( string $key = '20261218T190000' ): array {
		return array(
			'recurrence_id'      => $key,
			'datetime_start'     => '2026-12-18 19:00:00',
			'datetime_start_gmt' => '2026-12-19 00:00:00',
			'datetime_end'       => '2026-12-18 20:30:00',
			'datetime_end_gmt'   => '2026-12-19 01:30:00',
			'timezone'           => 'America/New_York',
		);
	}

	/**
	 * A post carrying a joined row's occurrence.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id    The post ID.
	 * @param array<string, string> $occurrence The occurrence.
	 *
	 * @return WP_Post The post.
	 */
	protected function row( int $post_id, array $occurrence ): WP_Post {
		$post = get_post( $post_id );

		foreach ( $occurrence as $field => $value ) {
			$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		return $post;
	}

	/**
	 * Restore the global post, and clear the occurrences the shared instance holds, after each test.
	 *
	 * WordPress doesn't reset a singleton between tests, so a test that
	 * fails before its own cleanup would leave an occurrence for later tests.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $GLOBALS['post'] );

		$instance = Current_Occurrence::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'current', array() );
		Utility::set_and_get_hidden_property( $instance, 'rows', new WeakMap() );

		parent::tear_down();
	}

	/**
	 * After a list of each occurrence, the event's post has no row's occurrence.
	 *
	 * WP_Query doesn't cache posts whose fields a filter changed, and primes the cache from the posts
	 * table instead, so a row's occurrence never reaches `get_post()`.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_post_after_a_list_of_each_occurrence(): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => ( new DateTimeImmutable( 'tomorrow' ) )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY',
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
		clean_post_cache( $post_id );

		$dates = new WP_Query(
			array(
				'post_type'                 => Event::POST_TYPE,
				'post__in'                  => array( $post_id ),
				Query::EVENT_QUERY_PARAM    => 'upcoming',
				Query::PER_OCCURRENCE_PARAM => true,
				'posts_per_page'            => 2,
			)
		);

		$this->assertNotNull( Current_Occurrence::from_post( $dates->posts[0] ), 'The rows carry their occurrences.' );
		$this->assertNull(
			Current_Occurrence::from_post( get_post( $post_id ) ),
			'The event itself has no row occurrence.'
		);
	}

	/**
	 * A row's occurrence reads from its properties, and a row missing one has none.
	 *
	 * @since TBD
	 *
	 * @covers ::from_post
	 *
	 * @return void
	 */
	public function test_from_post(): void {
		$post_id = $this->factory()->post->create();

		$row = $this->row( $post_id, $this->occurrence() );

		$this->assertSame( $this->occurrence(), Current_Occurrence::from_post( $row ) );
		$this->assertNull( Current_Occurrence::from_post( get_post( $post_id ) ), 'A plain post has no occurrence.' );

		$partial = $this->row( $post_id, $this->occurrence() );

		$partial->{Current_Occurrence::PROPERTY_PREFIX . 'timezone'} = '';

		$this->assertNull( Current_Occurrence::from_post( $partial ), 'A row missing a field has no occurrence.' );
	}

	/**
	 * The occurrence comes from the global post when it is that event's row, and a set occurrence wins.
	 *
	 * @since TBD
	 *
	 * @covers ::get
	 * @covers ::set
	 * @covers ::clear
	 *
	 * @return void
	 */
	public function test_get(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create();
		$other   = $this->factory()->post->create();

		$this->assertNull( $current->get( $post_id ), 'No loop, no occurrence.' );

		$row = $this->row( $post_id, $this->occurrence() );

		// A loop row carrying its occurrence, which `go_to()` can't produce.
		$GLOBALS['post'] = $row; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( $this->occurrence(), $current->get( $post_id ), 'The loop row is that event.' );
		$this->assertNull( $current->get( $other ), 'Another event reads its own occurrences.' );

		$set = $this->occurrence( '20261225T190000' );

		$current->set( $post_id, $set );

		$this->assertSame( $set, $current->get( $post_id ), 'An occurrence set directly wins.' );

		$current->clear( $post_id );

		$this->assertSame( $this->occurrence(), $current->get( $post_id ) );
	}

	/**
	 * The occurrence in the shape Event::get_datetime() returns, with the timezone filtered.
	 *
	 * @since TBD
	 *
	 * @covers ::get_datetime
	 *
	 * @return void
	 */
	public function test_get_datetime(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create();

		$this->assertNull( $current->get_datetime( null ) );
		$this->assertNull( $current->get_datetime( get_post( $post_id ) ) );

		$current->set( $post_id, $this->occurrence() );

		$timezone = static fn(): string => 'Europe/Paris';

		add_filter( 'gatherpress_timezone', $timezone );

		$this->assertSame(
			array(
				'datetime_start'     => '2026-12-18 19:00:00',
				'datetime_start_gmt' => '2026-12-19 00:00:00',
				'datetime_end'       => '2026-12-18 20:30:00',
				'datetime_end_gmt'   => '2026-12-19 01:30:00',
				'timezone'           => 'Europe/Paris',
			),
			$current->get_datetime( get_post( $post_id ) )
		);

		remove_filter( 'gatherpress_timezone', $timezone );
		$current->clear( $post_id );
	}

	/**
	 * An all-day occurrence has a key without a time.
	 *
	 * @since TBD
	 *
	 * @covers ::is_all_day
	 *
	 * @return void
	 */
	public function test_is_all_day(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create();

		$this->assertNull( $current->is_all_day( null ) );
		$this->assertNull( $current->is_all_day( get_post( $post_id ) ), 'No occurrence, no answer.' );

		$current->set( $post_id, $this->occurrence() );
		$this->assertFalse( $current->is_all_day( get_post( $post_id ) ) );

		$current->set( $post_id, $this->occurrence( '20261218' ) );
		$this->assertTrue( $current->is_all_day( get_post( $post_id ) ) );

		$current->clear( $post_id );
	}

	/**
	 * An event reads the current occurrence, while its saved dates stay readable.
	 *
	 * @since TBD
	 *
	 * @covers \GatherPress\Core\Event\Event::get_datetime
	 * @covers \GatherPress\Core\Event\Event::get_saved_datetime
	 * @covers \GatherPress\Core\Event\Event::is_all_day
	 *
	 * @return void
	 */
	public function test_event_reads_the_current_occurrence(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event   = new Event( $post_id );

		$event->save_datetimes(
			array(
				'datetime_start' => '2026-12-11 19:00:00',
				'datetime_end'   => '2026-12-11 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);
		Current_Occurrence::get_instance()->set( $post_id, $this->occurrence( '20261218' ) );

		$this->assertSame( '2026-12-18 19:00:00', $event->get_datetime()['datetime_start'] );
		$this->assertSame( '2026-12-11 19:00:00', $event->get_saved_datetime()['datetime_start'] );
		$this->assertTrue( $event->is_all_day(), 'An all-day occurrence makes the event read as all day.' );

		Current_Occurrence::get_instance()->clear( $post_id );

		$this->assertSame( '2026-12-11 19:00:00', $event->get_datetime()['datetime_start'] );
		$this->assertFalse( $event->is_all_day() );
		$this->assertFalse( ( new Event( 0 ) )->is_all_day(), 'Not an event, not all day.' );
		$this->assertSame(
			'',
			( new Event( 0 ) )->get_saved_datetime()['datetime_start'],
			'Not an event, no occurrences.'
		);
	}

	/**
	 * A loop's row stays current for its event after a nested loop resets the global post, until the loop ends.
	 *
	 * @since TBD
	 *
	 * @covers ::track_row
	 * @covers ::replace
	 * @covers ::get
	 * @covers ::untrack
	 * @covers ::get
	 *
	 * @return void
	 */
	public function test_nested_loop_keeps_the_outer_row(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other   = $this->factory()->post->create();
		$date    = $this->occurrence( '20261225T190000' );

		// A real query, so its fields are `all` and the loop keeps the row it's given.
		$outer = new WP_Query(
			array(
				'post_type' => Event::POST_TYPE,
				'p'         => $post_id,
			)
		);

		$outer->posts      = array( $this->row( $post_id, $date ) );
		$outer->post_count = 1;
		$outer->the_post();

		$inner = new WP_Query( array( 'p' => $other ) );

		while ( $inner->have_posts() ) {
			$inner->the_post();
		}

		wp_reset_postdata();

		$this->assertNotSame( $post_id, get_the_ID(), 'The nested loop moved the global post away.' );
		$this->assertSame( $date, $current->get( $post_id ), 'The outer row is still current.' );
		$this->assertSame(
			$date['datetime_start'],
			( new Event( $post_id ) )->get_datetime()['datetime_start'],
			'A block after the nested loop shows the row.'
		);

		$this->assertFalse( $outer->have_posts() );
		$this->assertNull( $current->get( $post_id ), 'Once the loop ends, the saved dates.' );
	}

	/**
	 * Only a query's own current post with an occurrence is followed.
	 *
	 * @since TBD
	 *
	 * @covers ::track_row
	 *
	 * @return void
	 */
	public function test_track_row(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$query   = new WP_Query();
		$row     = $this->row( $post_id, $this->occurrence() );

		$query->post = $row;
		$current->track_row( $row, $query );

		$this->assertSame( $this->occurrence(), $current->get( $post_id ) );

		$previous = $current->replace( $post_id, array() );

		$this->assertNull( $current->get( $post_id ), 'The saved dates, set directly, hide the running row.' );
		$this->assertSame( array(), $current->replace( $post_id, $previous ), 'Replacing returns the saved state.' );
		$this->assertSame( $this->occurrence(), $current->get( $post_id ), 'Then the row is back.' );

		$current->track_row( get_post( $this->factory()->post->create() ), $query );

		$this->assertNull( $current->get( $post_id ), 'Another post set up through the query.' );

		$current->track_row( $row, $query );
		$query->post = get_post( $post_id );
		$current->track_row( $query->post, $query );

		$this->assertNull( $current->get( $post_id ), 'A row without an occurrence.' );
	}

	/**
	 * An occurrence gives its fields, and a callback runs with it as the event's current occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::from_occurrence
	 * @covers ::with
	 * @covers ::with_fields
	 *
	 * @return void
	 */
	public function test_with_an_occurrence(): void {
		$current    = Current_Occurrence::get_instance();
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$timezone   = new DateTimeZone( 'America/New_York' );
		$occurrence = new Occurrence(
			$post_id,
			'20261218T190000',
			new DateTimeImmutable( '2026-12-18 19:00:00', $timezone ),
			new DateTimeImmutable( '2026-12-18 20:30:00', $timezone )
		);
		$set        = $this->occurrence( '20261225T190000' );

		$this->assertSame( $this->occurrence(), Current_Occurrence::from_occurrence( $occurrence ) );

		$current->set( $post_id, $set );

		$this->assertSame(
			$this->occurrence(),
			$current->with( $post_id, $occurrence, static fn() => $current->get( $post_id ) )
		);
		$this->assertSame( $set, $current->get( $post_id ), 'The occurrence set before is put back.' );
		$this->assertSame( 'as is', $current->with( $post_id, null, static fn(): string => 'as is' ) );
		$this->assertNull(
			$current->with_fields( $post_id, array(), static fn() => $current->get( $post_id ) ),
			'Empty fields show the event itself.'
		);
		$this->assertSame( $set, $current->with_fields( $post_id, null, static fn() => $current->get( $post_id ) ) );

		$thrown = null;

		try {
			$current->with(
				$post_id,
				$occurrence,
				static function (): void {
					throw new RuntimeException( 'Failed.' );
				}
			);
		} catch ( RuntimeException $exception ) {
			$thrown = $exception;
		}

		$this->assertInstanceOf( RuntimeException::class, $thrown, 'The exception reaches the caller.' );
		$this->assertSame( $set, $current->get( $post_id ), 'The occurrence set before is put back after it.' );

		$current->clear( $post_id );
		$current->with( $post_id, $occurrence, static fn() => null );

		$this->assertNull( $current->get( $post_id ), 'With none set before, none is left.' );

		$thrown = null;

		try {
			$current->with(
				$post_id,
				$occurrence,
				static function (): void {
					throw new RuntimeException( 'Failed.' );
				}
			);
		} catch ( RuntimeException $exception ) {
			$thrown = $exception;
		}

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertNull( $current->get( $post_id ), 'Nor after a callback that throws.' );
	}

	/**
	 * Writing an event's dates reads its saved all-day flag, not the current occurrence's.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_writes_read_the_saved_all_day_flag(): void {
		$current = Current_Occurrence::get_instance();
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$event   = new Event( $post_id );

		// An all-day occurrence is current, as while a calendar entry renders.
		$current->set( $post_id, $this->occurrence( '20261218' ) );
		$this->assertTrue( $event->is_all_day() );

		// Occurrences that stay ahead of today, since a published event refuses changes to past occurrences.
		$timezone = new DateTimeZone( 'America/New_York' );
		$start    = ( new DateTimeImmutable( '+7 days', $timezone ) )->format( 'Y-m-d' );
		$change   = ( new DateTimeImmutable( '+30 days', $timezone ) )->format( 'Y-m-d' );

		$event->save_datetimes(
			array(
				'datetime_start' => $start . ' 19:00:00',
				'datetime_end'   => $start . ' 20:30:00',
				'timezone'       => 'America/New_York',
			)
		);
		$current->clear( $post_id );

		$this->assertSame( $start . ' 19:00:00', ( new Event( $post_id ) )->get_saved_datetime()['datetime_start'] );

		$current->set( $post_id, $this->occurrence( '20261218' ) );
		$event->rules()->change_from( $change, array() );
		$current->clear( $post_id );

		$rules = ( new Event( $post_id ) )->rules()->all();

		$this->assertNotEmpty( $rules, 'The saved date became a rule.' );
		$this->assertFalse( $rules[0]->is_all_day, 'A timed rule, as saved.' );
	}

	/**
	 * On a series' own page, an Event Date block after a nested loop in a later row shows that row's occurrence.
	 *
	 * The nested loop's `wp_reset_postdata()` puts back the page's post, the
	 * same event without an occurrence. A Query Loop block's render puts the row
	 * back after it, and a loop run outside a block leaves the page's post.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_nested_loops
	 *
	 * @covers ::get
	 *
	 * @param callable $nested Renders the nested loop, given the page it lists.
	 *
	 * @return void
	 */
	public function test_event_date_after_a_nested_loop_on_the_series_page( callable $nested ): void {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );
		$page = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$post_id  = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);
		$timezone = new DateTimeZone( 'America/New_York' );
		$first    = new DateTimeImmutable( 'tomorrow', $timezone );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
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

		// As on the series' own page, where the main query's post is the series.
		$this->go_to( get_permalink( $post_id ) );

		$format = (string) get_option( 'date_format' );
		$dates  = new WP_Query(
			array(
				'post_type'                 => Event::POST_TYPE,
				'post__in'                  => array( $post_id ),
				Query::EVENT_QUERY_PARAM    => 'upcoming',
				Query::PER_OCCURRENCE_PARAM => true,
				'orderby'                   => 'datetime',
				'order'                     => 'ASC',
				'posts_per_page'            => 2,
			)
		);

		$dates->the_post();
		$dates->the_post();

		// The second row renders a nested loop, then the event's date.
		$render = $nested( $page ) . do_blocks( '<!-- wp:gatherpress/event-date /-->' );

		$this->assertStringContainsString( get_the_title( $page ), $render, 'The nested loop ran.' );
		$this->assertSame( $post_id, get_the_ID(), 'The global post is the event again.' );

		$second = $first->modify( '+7 days' )->format( $format );

		$this->assertStringContainsString( $second, $render, 'The second occurrence.' );
		$this->assertStringNotContainsString( $first->format( $format ), $render, 'Not the first.' );

		$this->assertFalse( $dates->have_posts() );
	}

	/**
	 * Data provider for the nested loop test.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<int, callable>>
	 */
	public function data_nested_loops(): array {
		return array(
			'a Query Loop block'     => array(
				static function (): string {
					return do_blocks(
						'<!-- wp:query {"query":{"postType":"page","perPage":1,"inherit":false}} -->'
						. '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /-->'
						. '<!-- /wp:post-template --></div><!-- /wp:query -->'
					);
				},
			),
			'a loop outside a block' => array(
				static function ( int $page ): string {
					$titles = '';
					$query  = new WP_Query(
						array(
							'post_type' => 'page',
							'p'         => $page,
						)
					);

					while ( $query->have_posts() ) {
						$query->the_post();
						$titles .= get_the_title();
					}

					wp_reset_postdata();

					return $titles;
				},
			),
		);
	}

	/**
	 * A recurrence ID without a time is an all-day occurrence's.
	 *
	 * @since TBD
	 *
	 * @covers ::is_all_day_recurrence_id
	 *
	 * @return void
	 */
	public function test_is_all_day_recurrence_id(): void {
		$this->assertTrue( Current_Occurrence::is_all_day_recurrence_id( '20261218' ) );
		$this->assertFalse( Current_Occurrence::is_all_day_recurrence_id( '20261218T190000' ) );
	}

	/**
	 * Building the class hooks it to each loop's posts and end.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$property = new ReflectionProperty( Current_Occurrence::class, 'instance' );
		$original = $property->getValue();

		// Plugin boot already built it, so clear it, or the constructor doesn't run.
		$property->setValue( null, null );

		try {
			$instance = Current_Occurrence::get_instance();

			$this->assertSame( 10, has_action( 'the_post', array( $instance, 'track_row' ) ) );
			$this->assertSame( 10, has_action( 'loop_end', array( $instance, 'untrack' ) ) );
		} finally {
			// The plugin's own instance, which its hooks call, stays in place for later tests.
			$property->setValue( null, $original );
		}
	}
}
