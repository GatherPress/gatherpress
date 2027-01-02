<?php
/**
 * Class handles unit tests for GatherPress\Core\Event\Occurrence\Search.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Event\Occurrence;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Occurrences;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Occurrence\Search;
use GatherPress\Core\Event\Repeat\Rule;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_REST_Request;

/**
 * Class Test_Search.
 *
 * @coversDefaultClass \GatherPress\Core\Event\Occurrence\Search
 */
class Test_Search extends Base {

	/**
	 * The series' first occurrence.
	 *
	 * @since TBD
	 * @var string
	 */
	const FIRST = '20990105T190000';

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
		$this->assertCount( Search::LIMIT, $data['occurrences'], 'Without a search, the next occurrences.' );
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
				Search::occurrences( $request )->get_data()['occurrences'],
				'recurrence_id'
			),
			'The first page of occurrences ends in 2101.'
		);

		$request->set_param( 'search', '2103' );

		$this->assertCount(
			Search::LIMIT,
			Search::occurrences( $request )->get_data()['occurrences']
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
				Search::occurrences( $request )->get_data()['occurrences'],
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
				Search::occurrences( $request )->get_data()['occurrences'],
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
			Search::occurrences( $request )->get_data()['occurrences'],
			'recurrence_id'
		);

		$this->assertCount( Search::LIMIT, $found );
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
				Search::occurrences( $request )->get_data()['occurrences'],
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
				Search::occurrences( $request )->get_data()['occurrences'],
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
				Search::occurrences( $request )->get_data()['occurrences'],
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

			$found = Search::occurrences( $request )->get_data()['occurrences'];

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
					Search::occurrences( $request )->get_data()['occurrences'],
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

		$this->assertGreaterThanOrEqual( $most, Search::SEARCH_PAGES * Occurrences::MAX_OCCURRENCES );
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
		$data = Search::occurrences( $request )->get_data();

		$this->assertCount( 2, $data['occurrences'] );

		$none    = array( 'occurrences' => array() );
		$one_off = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$request->set_param( 'post_id', $one_off );

		$this->assertSame(
			$none,
			Search::occurrences( $request )->get_data(),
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
			Search::occurrences( $request )->get_data(),
			'A series that has ended has none.'
		);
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
		$this->assertSame( 'janvier 5 - 7', Search::normalize( ' Janvier 5 – 7 ' ) );
		$this->assertSame( 'cafe', Search::normalize( 'Café' ) );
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
				new Search(),
				'ascii_dashes',
				array( "2107\u{2013}03\u{2014}04 \u{2212} 1~2\u{00ad}3" )
			)
		);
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
		$instance = new Search();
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

		$this->assertCount( Search::LIMIT, $found );
		$this->assertSame( self::FIRST, $found[0]->recurrence_id );

		$label = Search::normalize( Occurrence_Editor::label( $found[1] ) );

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
			new Search(),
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
				new Search(),
				'in_english',
				array( 'Lundi 4 Février 2107, 3 fevrier' )
			);
		} finally {
			$wp_locale = $english; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( 'Monday 4 February 2107, 3 February', $read );
	}
}
