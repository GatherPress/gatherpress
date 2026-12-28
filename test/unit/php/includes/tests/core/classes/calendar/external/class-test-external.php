<?php
/**
 * Class handles unit tests for GatherPress\Core\Calendar\External\External.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Tests\Core\Calendar\External;

// Deep import on purpose: test_short_name_resolves_to_current_class asserts
// External::class equals the real FQN, which the alias is not.
use GatherPress\Core\Calendar\External\External;
use GatherPress\Core\Calendar\External\Setup;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use ReflectionClass;
use WP_Post;

/**
 * Class Test_External.
 *
 * @coversDefaultClass \GatherPress\Core\Calendar\External\External
 * @group              endpoints
 */
class Test_External extends Base {

	/**
	 * Asserts that the short name `GatherPress\Core\Calendar\External` resolves to
	 * `GatherPress\Core\Calendar\External\External` through the alias map in
	 * `includes/core/register-class-aliases.php`.
	 *
	 * @since 0.37.0
	 *
	 * @return void
	 */
	public function test_short_name_resolves_to_current_class(): void {
		$alias = 'GatherPress\\Core\\Calendar\\External';

		$this->assertTrue( class_exists( $alias ), 'The short name should resolve via the alias map.' );
		$this->assertSame(
			External::class,
			( new ReflectionClass( $alias ) )->getName(),
			'The short name should resolve to the current class.'
		);
		$this->assertInstanceOf( External::class, new $alias( $this->make_event() ) );
	}

	/**
	 * Build a published event with datetimes and (optionally) a venue with
	 * a structured address attached.
	 *
	 * @param bool   $with_venue When true, also create and attach a venue with an address.
	 * @param string $title      The event title.
	 *
	 * @return int The event post ID.
	 */
	private function make_event( bool $with_venue = false, string $title = 'Sample Event' ): int {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => $title,
				'post_name'  => 'sample-event',
			)
		)->get()->ID;

		$event = new Event( $event_id );
		$event->save_datetimes(
			array(
				'datetime_start' => '2030-06-15 14:30:00',
				'datetime_end'   => '2030-06-15 16:30:00',
				'timezone'       => 'America/New_York',
			)
		);

		if ( $with_venue ) {
			$venue_id = $this->mock->post(
				array(
					'post_type'  => Venue::POST_TYPE,
					'post_title' => 'Brooklyn Office',
					'post_name'  => 'brooklyn-office',
				)
			)->get()->ID;
			update_post_meta( $venue_id, 'gatherpress_address', '123 Main; Street, Brooklyn' );
			wp_set_post_terms( $event_id, '_brooklyn-office', Venue::TAXONOMY );
		}

		return $event_id;
	}

	/**
	 * Coverage for __construct method — wires an Event instance for the given post.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct(): void {
		$event_id = $this->make_event();
		$instance = new External( $event_id );

		$this->assertInstanceOf(
			Event::class,
			$instance->event,
			'Calendar should compose an Event for the given post id.'
		);
		$this->assertInstanceOf(
			WP_Post::class,
			$instance->event->post,
			'Composed Event should resolve to a real WP_Post.'
		);
		$this->assertSame(
			$event_id,
			$instance->event->post->ID,
			'Composed Event should wrap the requested post id.'
		);
	}

	/**
	 * Coverage for get_ical_url — delegates to the protected endpoint builder
	 * with the iCal slug constant.
	 *
	 * @covers ::get_ical_url
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_ical_url(): void {
		$instance = new External( $this->make_event() );

		$url = $instance->get_ical_url();

		$this->assertIsString( $url );
		$this->assertStringContainsString(
			'gatherpress_calendar=' . Setup::ICAL_SLUG,
			$url,
			'iCal URL should carry the gatherpress_calendar query var with the ical slug.'
		);
	}

	/**
	 * Single-event iCal downloads must not use the feed/ical URL shape.
	 *
	 * With pretty permalinks, the download is …/event/<slug>/ical/. With plain
	 * permalinks, WordPress uses the gatherpress_calendar query arg instead —
	 * never get_post_comments_feed_link() (…/feed/ical/), which is for feeds only.
	 *
	 * @covers ::get_ical_url
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_ical_url_uses_permalink_download_path(): void {
		$event_id = $this->make_event();

		$path_filter = static function () {
			return home_url( '/event/sample-event/' );
		};
		add_filter( 'post_link', $path_filter );
		add_filter( 'post_type_link', $path_filter );

		$pretty_url = ( new External( $event_id ) )->get_ical_url();

		remove_filter( 'post_link', $path_filter );
		remove_filter( 'post_type_link', $path_filter );

		$plain_url = ( new External( $event_id ) )->get_ical_url();

		$this->assertIsString( $pretty_url );
		$this->assertStringContainsString( 'sample-event/ical', $pretty_url );

		$this->assertIsString( $plain_url );
		$this->assertStringContainsString(
			'gatherpress_calendar=' . Setup::ICAL_SLUG,
			$plain_url
		);
	}

	/**
	 * Coverage for get_outlook_url — uses the `outlook` sibling slug pointing
	 * at the same iCal template.
	 *
	 * @covers ::get_outlook_url
	 *
	 * @return void
	 */
	public function test_get_outlook_url(): void {
		$instance = new External( $this->make_event() );

		$url = $instance->get_outlook_url();

		$this->assertIsString( $url );
		$this->assertStringContainsString(
			'gatherpress_calendar=outlook',
			$url,
			'Outlook URL should carry the outlook slug as the calendar query var.'
		);
	}

	/**
	 * Coverage for get_google_url — returns the on-site Google Calendar
	 * redirect endpoint URL for this event (not the off-site Google URL).
	 *
	 * @covers ::get_google_url
	 *
	 * @return void
	 */
	public function test_get_google_url_returns_endpoint_url(): void {
		$event_id = $this->make_event();
		$instance = new External( $event_id );
		$slug     = get_post_field( 'post_name', $event_id );

		$this->assertSame(
			home_url(
				sprintf(
					'/?gatherpress_event=%s&gatherpress_calendar=google-calendar',
					$slug
				)
			),
			$instance->get_google_url(),
			'get_google_url() should resolve to the on-site google-calendar endpoint.'
		);
	}

	/**
	 * Coverage for get_yahoo_url — returns the on-site Yahoo! Calendar
	 * redirect endpoint URL for this event.
	 *
	 * @covers ::get_yahoo_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_url_returns_endpoint_url(): void {
		$event_id = $this->make_event();
		$instance = new External( $event_id );
		$slug     = get_post_field( 'post_name', $event_id );

		$this->assertSame(
			home_url(
				sprintf(
					'/?gatherpress_event=%s&gatherpress_calendar=yahoo-calendar',
					$slug
				)
			),
			$instance->get_yahoo_url(),
			'get_yahoo_url() should resolve to the on-site yahoo-calendar endpoint.'
		);
	}

	/**
	 * Coverage for get_google_destination_url with no venue address — falls
	 * past the `! empty( $venue['address'] )` guard so location is just the
	 * venue name (here empty since no venue is attached).
	 *
	 * @covers ::get_google_destination_url
	 *
	 * @return void
	 */
	public function test_get_google_destination_url_without_venue_address(): void {
		$instance = new External( $this->make_event() );
		$url      = $instance->get_google_destination_url();

		$this->assertStringStartsWith(
			'https://www.google.com/calendar/event?',
			$url,
			'Google destination URL should target the off-site calendar event endpoint.'
		);
		$this->assertStringContainsString(
			'action=TEMPLATE',
			$url,
			'Google destination URL should include the TEMPLATE action param.'
		);
		$this->assertStringContainsString(
			'text=Sample%20Event',
			$url,
			'Google destination URL should include the event title.'
		);
	}

	/**
	 * Coverage for get_google_destination_url with a venue address —
	 * exercises the address-concat branch of the location string.
	 *
	 * @covers ::get_google_destination_url
	 *
	 * @return void
	 */
	public function test_get_google_destination_url_with_venue_address(): void {
		$instance = new External( $this->make_event( true ) );
		$url      = $instance->get_google_destination_url();

		$this->assertStringContainsString(
			'location=' . rawurlencode( 'Brooklyn Office, 123 Main; Street, Brooklyn' ),
			$url,
			'Google destination URL location should concat venue name and address.'
		);
	}

	/**
	 * Returns an empty string from get_google_destination_url when the
	 * underlying Event has no post — a Calendar built from a post type that
	 * does not support `gatherpress-event-date` never resolves one.
	 *
	 * @since 0.36.0
	 * @covers ::get_google_destination_url
	 *
	 * @return void
	 */
	public function test_get_google_destination_url_returns_empty_without_post(): void {
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance = new External( $post->ID );

		$this->assertSame(
			'',
			$instance->get_google_destination_url(),
			'Google destination URL should be empty when the underlying post cannot be resolved as an event.'
		);
	}

	/**
	 * Coverage for get_yahoo_destination_url with no venue address.
	 *
	 * @covers ::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_destination_url_without_venue_address(): void {
		$instance = new External( $this->make_event() );
		$url      = $instance->get_yahoo_destination_url();

		$this->assertStringStartsWith(
			'https://calendar.yahoo.com/?',
			$url,
			'Yahoo destination URL should target the off-site calendar endpoint.'
		);
		$this->assertStringContainsString(
			'title=Sample%20Event',
			$url,
			'Yahoo destination URL should include the event title.'
		);
		// 14:30 New York, sent as New York wall-clock with no Z: Yahoo has no
		// timezone parameter and shows the value verbatim as local time.
		$this->assertStringContainsString(
			'st=20300615T143000',
			$url,
			'Yahoo destination URL should send the start in the event\'s own local time.'
		);
		$this->assertStringContainsString(
			'et=20300615T163000',
			$url,
			'Yahoo destination URL should send the end in the event\'s own local time.'
		);
		$this->assertStringNotContainsString(
			'Z',
			(string) wp_parse_url( $url, PHP_URL_QUERY ),
			'Yahoo destination URL should not carry a Z suffix, which Yahoo does not honor.'
		);
		$this->assertStringNotContainsString(
			'dur=',
			$url,
			'Yahoo destination URL should send an end rather than a duration.'
		);
		$this->assertStringNotContainsString(
			'allday',
			$url,
			'Yahoo destination URL should not mark a timed event as all day.'
		);
	}

	/**
	 * A fractional-hour event no longer falls apart in the Yahoo URL.
	 *
	 * The duration used to be built by padding the float, so ninety minutes
	 * went out as `dur=1.530`. Sending the end instead has no such field.
	 *
	 * @covers ::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_destination_url_with_fractional_hours(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Ninety Minutes',
			)
		)->get()->ID;

		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => '2030-06-15 19:00:00',
				'datetime_end'   => '2030-06-15 20:30:00',
				'timezone'       => 'Asia/Tokyo',
			)
		);

		$url = ( new External( $event_id ) )->get_yahoo_destination_url();

		$this->assertStringContainsString(
			'st=20300615T190000',
			$url,
			'Yahoo destination URL should send Tokyo wall-clock time, not GMT.'
		);
		$this->assertStringContainsString(
			'et=20300615T203000',
			$url,
			'Yahoo destination URL should end ninety minutes later, in the same zone.'
		);
	}

	/**
	 * Coverage for get_yahoo_destination_url with a venue address.
	 *
	 * @covers ::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_destination_url_with_venue_address(): void {
		$instance = new External( $this->make_event( true ) );
		$url      = $instance->get_yahoo_destination_url();

		$this->assertStringContainsString(
			'in_loc=' . rawurlencode( 'Brooklyn Office, 123 Main; Street, Brooklyn' ),
			$url,
			'Yahoo destination URL in_loc should concat venue name and address.'
		);
	}

	/**
	 * Returns an empty string from get_yahoo_destination_url when the
	 * underlying Event has no post.
	 *
	 * @since 0.36.0
	 * @covers ::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_destination_url_returns_empty_without_post(): void {
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance = new External( $post->ID );

		$this->assertSame(
			'',
			$instance->get_yahoo_destination_url(),
			'Yahoo destination URL should be empty when the underlying post cannot be resolved as an event.'
		);
	}

	/**
	 * Coverage for get_ical_event_string — builds a complete VEVENT block,
	 * properly escapes RFC 5545 special chars in LOCATION (comma, semicolon),
	 * and includes all expected lines.
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 * @covers ::escape_ical_text
	 * @covers ::fold_ical_line
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_with_venue_address(): void {
		$instance = new External( $this->make_event( true ) );
		$vevent   = $instance->get_ical_event_string();

		$this->assertStringStartsWith( 'BEGIN:VEVENT', $vevent );
		$this->assertStringEndsWith( 'END:VEVENT', $vevent );
		$this->assertStringContainsString( 'DTSTART:20300615T183000Z', $vevent );
		$this->assertStringContainsString( 'DTEND:20300615T203000Z', $vevent );
		$this->assertStringContainsString( 'SUMMARY:Sample Event', $vevent );

		// Address has a `;` and `,` which RFC 5545 requires escaped as `\;` `\,`.
		$this->assertStringContainsString(
			'LOCATION:Brooklyn Office\\, 123 Main\\; Street\\, Brooklyn',
			$vevent,
			'LOCATION must be RFC 5545-escaped for commas and semicolons.'
		);
	}

	/**
	 * Names show the characters people typed in every calendar, not the entities WordPress stores for them.
	 *
	 * @since TBD
	 *
	 * @covers ::decode
	 * @covers ::get_google_destination_url
	 * @covers ::get_yahoo_destination_url
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_calendar_output_decodes_names(): void {
		$event_id = $this->make_event( true );
		$venue_id = get_page_by_path( 'brooklyn-office', OBJECT, Venue::POST_TYPE )->ID;

		// As for a user without `unfiltered_html`, such as an Author.
		kses_init_filters();
		wp_update_post(
			array(
				'ID'         => $event_id,
				'post_title' => "Q&A: 5 > 3 < 4, and R&amp;D's",
			)
		);
		wp_update_post(
			array(
				'ID'         => $venue_id,
				'post_title' => 'Rock & Roll Hall',
			)
		);
		kses_remove_filters();

		$this->assertStringContainsString( 'Q&amp;A: 5 &gt; 3 &lt; 4', get_post( $event_id )->post_title );

		$instance = new External( $event_id );
		$title    = "Q&A: 5 > 3 < 4, and R&D's";
		$location = 'Rock & Roll Hall, 123 Main; Street, Brooklyn';

		wp_parse_str( (string) wp_parse_url( $instance->get_google_destination_url(), PHP_URL_QUERY ), $google );
		wp_parse_str( (string) wp_parse_url( $instance->get_yahoo_destination_url(), PHP_URL_QUERY ), $yahoo );

		$this->assertSame( array( $title, $location ), array( $google['text'], $google['location'] ) );
		$this->assertSame( array( $title, $location ), array( $yahoo['title'], $yahoo['in_loc'] ) );

		$lines = explode( "\r\n", str_replace( "\r\n ", '', $instance->get_ical_event_string() ) );

		$this->assertContains( "SUMMARY:Q&A: 5 > 3 < 4\\, and R&D's", $lines );
		$this->assertContains( 'LOCATION:Rock & Roll Hall\\, 123 Main\\; Street\\, Brooklyn', $lines );
	}

	/**
	 * A line break written as an entity stays inside its own iCal line, so a title can't add a property.
	 *
	 * @since TBD
	 *
	 * @covers ::decode
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_an_encoded_line_break_adds_no_ical_line(): void {
		$instance = new External( $this->make_event( false, 'Talk&#10;ATTENDEE:x&NewLine;ORGANIZER:y' ) );
		$vevent   = $instance->get_ical_event_string();

		$this->assertStringContainsString( 'SUMMARY:Talk\\nATTENDEE:x\\nORGANIZER:y', $vevent );
		$this->assertSame( 0, preg_match( '/^(ATTENDEE|ORGANIZER)/m', $vevent ) );
	}

	/**
	 * The calendar links and the iCal and Outlook download carry no name or
	 * address of a venue that is a draft or private.
	 *
	 * @since 0.37.3
	 *
	 * @covers ::get_google_destination_url
	 * @covers ::get_yahoo_destination_url
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_calendar_output_leaves_out_an_unpublished_venue(): void {
		$event_id = $this->make_event( true );
		$venue_id = get_page_by_path( 'brooklyn-office', OBJECT, Venue::POST_TYPE )->ID;

		foreach ( array( 'draft', 'private' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $venue_id,
					'post_status' => $status,
				)
			);

			$instance = new External( $event_id );
			$output   = implode(
				"\n",
				array(
					rawurldecode( $instance->get_google_destination_url() ),
					rawurldecode( $instance->get_yahoo_destination_url() ),
					$instance->get_ical_event_string(),
				)
			);

			$this->assertStringContainsString( 'SUMMARY:Sample Event', $output, 'The event is still described.' );
			$this->assertStringNotContainsString( 'Brooklyn', $output, $status . ': the venue is not named.' );
			$this->assertStringNotContainsString( '123 Main', $output, $status . ': the venue has no address.' );
		}
	}

	/**
	 * Coverage for get_ical_event_string: SEQUENCE is post_modified_gmt as seconds
	 * Unix timestamp, and DTSTAMP and LAST-MODIFIED both report that GMT time.
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_sequence_and_last_modified(): void {
		$instance = new External( $this->make_event() );

		$instance->event->post->post_modified_gmt = '2030-01-01 10:00:00';

		$vevent = $instance->get_ical_event_string();

		$this->assertStringContainsString(
			sprintf( 'SEQUENCE:%d', strtotime( '2030-01-01 10:00:00' ) - 1577836800 ),
			$vevent,
			'SEQUENCE should be seconds since the 2020 epoch, taken from post_modified_gmt.'
		);
		$this->assertStringContainsString(
			'LAST-MODIFIED:20300101T100000Z',
			$vevent,
			'LAST-MODIFIED should report post_modified_gmt in UTC form.'
		);
		$this->assertStringContainsString(
			'DTSTAMP:20300101T100000Z',
			$vevent,
			'DTSTAMP shares the post_modified_gmt derivation with LAST-MODIFIED.'
		);

		$instance->event->post->post_modified_gmt = '2030-01-01 11:00:00';

		$this->assertStringContainsString(
			sprintf( 'SEQUENCE:%d', strtotime( '2030-01-01 11:00:00' ) - 1577836800 ),
			$instance->get_ical_event_string(),
			'A later modification should raise the sequence a client can compare against.'
		);
	}

	/**
	 * Regression coverage for DTSTAMP on a non-UTC site: it must derive from
	 * post_modified_gmt, not the site-local post_modified, so it does not drift
	 * by the UTC offset.
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_dtstamp_uses_gmt_on_non_utc_site(): void {
		$original_tz = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'America/New_York' );

		$instance = new External( $this->make_event() );

		// Site-local modification time and its GMT counterpart differ by the offset.
		$instance->event->post->post_modified     = '2030-01-01 05:00:00';
		$instance->event->post->post_modified_gmt = '2030-01-01 10:00:00';

		$vevent = $instance->get_ical_event_string();

		$this->assertStringContainsString(
			'DTSTAMP:20300101T100000Z',
			$vevent,
			'DTSTAMP must come from post_modified_gmt, not the site-local post_modified.'
		);
		$this->assertStringNotContainsString(
			'DTSTAMP:20300101T050000Z',
			$vevent,
			'DTSTAMP must not use the site-local time on a non-UTC site.'
		);

		if ( false === $original_tz ) {
			delete_option( 'timezone_string' );
		} else {
			update_option( 'timezone_string', $original_tz );
		}
	}

	/**
	 * Coverage for get_sequence: the value is post_modified_gmt as epoch-offset
	 * timestamp, so a later modification yields a higher revision.
	 *
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_get_sequence_grows_when_event_is_edited(): void {
		$event_id = $this->make_event();
		$instance = new External( $event_id );

		$instance->event->post->post_modified_gmt = '2030-01-01 11:00:00';

		$this->assertSame(
			strtotime( '2030-01-01 11:00:00' ) - 1577836800,
			Utility::invoke_hidden_method( $instance, 'get_sequence' ),
			'Sequence should be seconds since the 2020 epoch, taken from post_modified_gmt.'
		);

		$instance->event->post->post_modified_gmt = '2030-01-01 12:00:00';

		$this->assertSame(
			strtotime( '2030-01-01 12:00:00' ) - 1577836800,
			Utility::invoke_hidden_method( $instance, 'get_sequence' ),
			'A later modification should raise the sequence.'
		);
	}

	/**
	 * Coverage for the get_sequence guard: an unparsable modification date
	 * yields zero rather than a warning or a negative value.
	 *
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_get_sequence_returns_zero_for_unparsable_date(): void {
		$instance = new External( $this->make_event() );

		$instance->event->post->post_modified_gmt = 'not a date';

		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $instance, 'get_sequence' ),
			'An unparsable modification date should fall back to zero.'
		);
	}

	/**
	 * Coverage for the get_sequence guard when the underlying Event has no
	 * post: there is no post_modified_gmt to derive a revision from.
	 *
	 * @since 0.36.0
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_get_sequence_returns_zero_without_post(): void {
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance = new External( $post->ID );

		$this->assertSame(
			0,
			Utility::invoke_hidden_method( $instance, 'get_sequence' ),
			'Sequence should be zero when the underlying post cannot be resolved as an event.'
		);
	}

	/**
	 * Coverage for get_sequence clamping: a span wider than the RFC 5545
	 * integer ceiling saturates instead of overflowing.
	 *
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_get_sequence_clamps_to_rfc_integer_ceiling(): void {
		$instance = new External( $this->make_event() );

		$instance->event->post->post_modified_gmt = '2100-01-01 00:00:00';

		$this->assertSame(
			2147483647,
			Utility::invoke_hidden_method( $instance, 'get_sequence' ),
			'Sequence should clamp to the RFC 5545 integer maximum.'
		);
	}

	/**
	 * Coverage for get_ical_event_string when no venue is attached — the
	 * empty-address branch leaves location as just the venue name (which is
	 * also empty here).
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_without_venue(): void {
		$instance = new External( $this->make_event() );
		$vevent   = $instance->get_ical_event_string();

		$this->assertStringContainsString( 'SUMMARY:Sample Event', $vevent );
		$this->assertStringContainsString( 'LOCATION:', $vevent );
	}

	/**
	 * Returns an empty string from get_ical_event_string when the underlying
	 * Event has no post, so nothing malformed lands inside a VCALENDAR wrap.
	 *
	 * @since 0.36.0
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_returns_empty_without_post(): void {
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance = new External( $post->ID );

		$this->assertSame(
			'',
			$instance->get_ical_event_string(),
			'VEVENT should be empty when the underlying post cannot be resolved as an event.'
		);
	}

	/**
	 * A post whose post_modified_gmt will not parse still gets the
	 * RFC-required DTSTAMP, stamped at generation time rather than at the
	 * Unix epoch.
	 *
	 * @since 0.36.0
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_stamps_now_for_unparsable_modified_date(): void {
		$instance = new External( $this->make_event() );

		$instance->event->post->post_modified_gmt = '9999-99-99 99:99:99';

		$before = time();
		$vevent = $instance->get_ical_event_string();
		$after  = time();

		$this->assertSame(
			1,
			preg_match( '/DTSTAMP:(\d{8}T\d{6}Z)/', $vevent, $matches ),
			'VEVENT should still carry a DTSTAMP when post_modified_gmt will not parse.'
		);

		$stamp = strtotime( $matches[1] );

		$this->assertGreaterThanOrEqual(
			$before,
			$stamp,
			'DTSTAMP should fall back to the generation time, not the Unix epoch.'
		);
		$this->assertLessThanOrEqual(
			$after,
			$stamp,
			'DTSTAMP should fall back to the generation time, not a future date.'
		);
		$this->assertStringContainsString(
			sprintf( 'LAST-MODIFIED:%s', $matches[1] ),
			$vevent,
			'LAST-MODIFIED should share the fallback stamp with DTSTAMP.'
		);
	}

	/**
	 * A line that already fits in 75 octets is returned as it is.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::fold_ical_line
	 *
	 * @return void
	 */
	public function test_fold_ical_line_keeps_a_line_of_75_octets(): void {
		$line = 'SUMMARY:' . str_repeat( 'a', 67 );

		$this->assertSame( 75, strlen( $line ), 'The fixture should sit exactly on the limit.' );
		$this->assertSame(
			$line,
			External::fold_ical_line( $line ),
			'A line of 75 octets should not be folded.'
		);
	}

	/**
	 * The property name counts towards the first line, and each continuation line spends one
	 * of its 75 octets on the leading space.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::fold_ical_line
	 *
	 * @return void
	 */
	public function test_fold_ical_line_counts_the_name_and_the_leading_space(): void {
		$line   = 'DESCRIPTION:' . str_repeat( 'a', 200 );
		$folded = External::fold_ical_line( $line );

		$this->assertSame(
			array( 75, 75, 64 ),
			array_map( 'strlen', explode( "\r\n", $folded ) ),
			'Every folded line should stay within 75 octets, name and leading space included.'
		);
		$this->assertSame(
			$line,
			str_replace( "\r\n ", '', $folded ),
			'Removing each CRLF and its space should give back the original line.'
		);
	}

	/**
	 * Folding counts octets and never splits a multi-octet UTF-8 character.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::fold_ical_line
	 *
	 * @dataProvider data_fold_ical_line_multibyte
	 *
	 * @param string $line              The content line to fold.
	 * @param int    $first_line_octets The expected length of the first folded line.
	 *
	 * @return void
	 */
	public function test_fold_ical_line_keeps_multibyte_characters_whole( string $line, int $first_line_octets ): void {
		$folded = External::fold_ical_line( $line );
		$lines  = explode( "\r\n", $folded );

		$this->assertSame(
			$first_line_octets,
			strlen( $lines[0] ),
			'The first line should end before the character that would not fit.'
		);

		foreach ( $lines as $folded_line ) {
			$this->assertLessThanOrEqual( 75, strlen( $folded_line ), 'No folded line should exceed 75 octets.' );
			$this->assertTrue(
				mb_check_encoding( $folded_line, 'UTF-8' ),
				'No folded line should end inside a character.'
			);
		}

		$this->assertSame(
			$line,
			str_replace( "\r\n ", '', $folded ),
			'Unfolding should give back the original line.'
		);
	}

	/**
	 * Lines that would be cut inside a two-, three- and four-octet character.
	 *
	 * @since 0.37.0
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function data_fold_ical_line_multibyte(): array {
		return array(
			'two-octet characters'   => array( 'LOCATION:x' . str_repeat( 'é', 60 ), 74 ),
			'three-octet characters' => array( 'LOCATION:x' . str_repeat( '東', 40 ), 73 ),
			'four-octet characters'  => array( 'LOCATION:' . str_repeat( 'x', 63 ) . str_repeat( '😀', 20 ), 72 ),
		);
	}

	/**
	 * Every line of the VEVENT stays within 75 octets, however long or non-Latin the event's text.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 * @covers ::fold_ical_line
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_folds_long_lines(): void {
		$title    = 'Tokyo ' . str_repeat( '東京', 30 ) . ', Japan';
		$instance = new External( $this->make_event( true, $title ) );
		$vevent   = $instance->get_ical_event_string();

		foreach ( explode( "\r\n", $vevent ) as $line ) {
			$this->assertLessThanOrEqual( 75, strlen( $line ), 'No line of the VEVENT should exceed 75 octets.' );
		}

		$this->assertStringContainsString(
			'SUMMARY:Tokyo ' . str_repeat( '東京', 30 ) . '\\, Japan',
			str_replace( "\r\n ", '', $vevent ),
			'Unfolding should give back the whole escaped title.'
		);
	}

	/**
	 * Escaping covers backslash, comma, semicolon, CR, LF per RFC 5545.
	 *
	 * @covers ::escape_ical_text
	 *
	 * @return void
	 */
	public function test_escape_ical_text_escapes_special_chars(): void {
		$escaped = External::escape_ical_text( "a\\b,c;d\re\nf" );

		// addcslashes converts \r and \n to the literal two-char sequences
		// `\r` and `\n` (backslash + letter), not actual CR/LF.
		$this->assertSame(
			'a\\\\b\\,c\\;d\\re\\nf',
			$escaped,
			'All five RFC 5545 special chars should be escaped as literal sequences.'
		);
	}

	/**
	 * Returns false from get_endpoint_url when the underlying Event has no post.
	 *
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_endpoint_url_returns_false_without_post(): void {
		// Make a Calendar whose Event has a null post (non-event ID).
		$post     = $this->mock->post( array( 'post_type' => 'post' ) )->get();
		$instance = new External( $post->ID );

		// The Event's `event` property stays null when the source post isn't
		// of the supported type — get_endpoint_url short-circuits on that.
		$this->assertFalse(
			$instance->get_ical_url(),
			'get_ical_url should return false when the underlying post cannot be resolved as an event.'
		);
	}

	/**
	 * Delegates to get_post_comments_feed_link when the requested slug starts
	 * with `feed/` — covers the early-return branch of get_endpoint_url.
	 *
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_endpoint_url_handles_feed_slug(): void {
		$instance = new External( $this->make_event() );

		$url = Utility::invoke_hidden_method(
			$instance,
			'get_endpoint_url',
			array( 'feed/ical' )
		);

		$this->assertIsString( $url );
		$this->assertStringContainsString(
			'feed=ical',
			$url,
			'feed/ical slug should produce a feed URL with feed=ical.'
		);
	}

	/**
	 * The gatherpress_calendar_external_url filter runs against the resolved URL and
	 * the post object — verifies both the filter contract and that
	 * integrator overrides flow back through the final sanitize_url().
	 *
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_endpoint_url_filter_is_applied(): void {
		$instance      = new External( $this->make_event() );
		$captured_post = null;
		$captured_url  = null;
		$override_url  = 'https://override.example/custom/path';

		$filter = static function ( $url, $post ) use ( &$captured_url, &$captured_post, $override_url ) {
			$captured_url  = $url;
			$captured_post = $post;
			return $override_url;
		};

		add_filter( 'gatherpress_calendar_external_url', $filter, 10, 2 );
		$result = $instance->get_ical_url();
		remove_filter( 'gatherpress_calendar_external_url', $filter, 10 );

		$this->assertSame(
			$override_url,
			$result,
			'Filter return value should be reflected in the final URL.'
		);
		$this->assertInstanceOf(
			WP_Post::class,
			$captured_post,
			'Filter should receive the originating WP_Post as the second argument.'
		);
		$this->assertIsString( $captured_url );
	}

	/**
	 * Coverage for the path-conflict branch of get_endpoint_url — when the
	 * computed endpoint path collides with an existing public post path the
	 * builder falls back to the query-arg form. Cheapest way to materialize a
	 * collision is to create a post whose slug matches what would otherwise
	 * be the resolved endpoint URL.
	 *
	 * @covers ::get_endpoint_url
	 *
	 * @return void
	 */
	public function test_get_endpoint_url_falls_back_on_path_conflict(): void {
		$instance = new External( $this->make_event() );

		// Force the path-style branch: filter get_permalink so the post URL
		// has no `?`. Then make `get_page_by_path()` return a non-null hit so
		// the path_conflict fallback fires.
		$path_filter = static function () {
			return home_url( '/event/sample-event/' );
		};
		add_filter( 'post_link', $path_filter, 10, 1 );
		add_filter( 'post_type_link', $path_filter, 10, 1 );

		// Insert a public page whose post_name matches `ical`, attached at
		// the root, so get_page_by_path('/event/sample-event/ical', ...)
		// hits — the path-conflict branch then routes through add_query_arg.
		$this->mock->post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Conflict',
				'post_name'   => 'event/sample-event/ical',
			)
		)->get();

		$url = $instance->get_ical_url();

		remove_filter( 'post_link', $path_filter, 10 );
		remove_filter( 'post_type_link', $path_filter, 10 );

		$this->assertIsString( $url );
		$this->assertNotEmpty( $url );
	}

	/**
	 * Build an all-day event with local datetimes, specified timezone, and all-day meta.
	 *
	 * @param string $timezone   The timezone string.
	 * @param string $start_date The start date in Y-m-d format.
	 * @param string $end_date   The end date in Y-m-d format.
	 *
	 * @return int The event post ID.
	 */
	private function make_all_day_event(
		string $timezone = 'Asia/Tokyo',
		string $start_date = '2030-06-15',
		string $end_date = '2030-06-15'
	): int {
		$event_id = $this->mock->post(
			array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'All Day Event',
				'post_name'  => 'all-day-event',
			)
		)->get()->ID;

		$event = new Event( $event_id );
		$event->save_datetimes(
			array(
				'datetime_start' => "{$start_date} 00:00:00",
				'datetime_end'   => "{$end_date} 23:59:59",
				'timezone'       => $timezone,
			)
		);
		update_post_meta( $event_id, 'gatherpress_is_all_day', 1 );

		return $event_id;
	}

	/**
	 * Coverage for get_google_destination_url with an all-day event.
	 *
	 * All-day events must serialize as floating dates with exclusive end date (YYYYMMDD/YYYYMMDD)
	 * and no time/UTC offset component.
	 *
	 * @since 0.36.0
	 * @ticket 2225
	 * @covers ::get_google_destination_url
	 *
	 * @return void
	 */
	public function test_get_google_destination_url_with_all_day_event(): void {
		$event_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-15' );
		$instance = new External( $event_id );
		$url      = $instance->get_google_destination_url();

		$this->assertStringContainsString(
			'dates=20300615%2F20300616',
			$url,
			'Google destination URL for a 1-day all-day event should use floating dates with exclusive end date.'
		);

		$multi_day_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-17' );
		$multi_inst   = new External( $multi_day_id );
		$multi_url    = $multi_inst->get_google_destination_url();

		$this->assertStringContainsString(
			'dates=20300615%2F20300618',
			$multi_url,
			'Google destination URL for a multi-day all-day event should use floating dates with exclusive end date.'
		);
	}

	/**
	 * Coverage for get_yahoo_destination_url with an all-day event.
	 *
	 * All-day events serialize start date as YYYYMMDD and duration as whole-day hours (2400 per day).
	 *
	 * @since 0.36.0
	 * @ticket 2225
	 * @covers ::get_yahoo_destination_url
	 *
	 * @return void
	 */
	public function test_get_yahoo_destination_url_with_all_day_event(): void {
		$event_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-15' );
		$instance = new External( $event_id );
		$url      = $instance->get_yahoo_destination_url();

		$this->assertStringContainsString(
			'st=20300615',
			$url,
			'Yahoo destination URL should use Ymd start date for all-day events.'
		);
		$this->assertStringContainsString(
			'dur=allday',
			$url,
			'Yahoo destination URL should mark a one-day event all day with dur.'
		);
		$this->assertStringNotContainsString(
			'et=',
			$url,
			'Yahoo destination URL should send no end date, which would make it ignore dur.'
		);

		$multi_day_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-16' );
		$multi_inst   = new External( $multi_day_id );
		$multi_url    = $multi_inst->get_yahoo_destination_url();

		// A span goes out as the timed stretch it is stored as. Yahoo cannot
		// flag it all day, and a bare end date is read as midnight, which
		// drops the last day; this opens as the 15th through the 16th.
		$this->assertStringContainsString(
			'st=20300615T000000',
			$multi_url,
			'Yahoo destination URL should start a multi-day all-day event at midnight on its first day.'
		);
		$this->assertStringContainsString(
			'et=20300616T235959',
			$multi_url,
			'Yahoo destination URL should end a multi-day all-day event at the end of its last day.'
		);
		$this->assertStringNotContainsString(
			'dur=',
			$multi_url,
			'Yahoo destination URL should send no duration alongside an end date.'
		);
	}

	/**
	 * Coverage for get_ical_event_string with an all-day event.
	 *
	 * Per RFC 5545 §3.6.1, all-day events must use DTSTART;VALUE=DATE and DTEND;VALUE=DATE
	 * with exclusive end date in local time without UTC offset drift.
	 *
	 * @since 0.36.0
	 * @ticket 2225
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 * @covers ::get_date_lines
	 *
	 * @return void
	 */
	public function test_get_ical_event_string_with_all_day_event(): void {
		// Non-UTC timezone (Asia/Tokyo is UTC+9) where GMT start would fall on the previous day.
		$event_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-15' );
		$instance = new External( $event_id );
		$vevent   = $instance->get_ical_event_string();

		$this->assertStringContainsString(
			'DTSTART;VALUE=DATE:20300615',
			$vevent,
			'iCal VEVENT for all-day event must use DTSTART;VALUE=DATE in local date.'
		);
		$this->assertStringContainsString(
			'DTEND;VALUE=DATE:20300616',
			$vevent,
			'iCal VEVENT for all-day event must use DTEND;VALUE=DATE with exclusive end date.'
		);
		$this->assertStringNotContainsString(
			'DTSTART:20300614',
			$vevent,
			'iCal all-day date must not drift to previous day due to GMT offset.'
		);

		// Multi-day all-day event.
		$multi_day_id = $this->make_all_day_event( 'Asia/Tokyo', '2030-06-15', '2030-06-17' );
		$multi_inst   = new External( $multi_day_id );
		$multi_vevent = $multi_inst->get_ical_event_string();

		$this->assertStringContainsString(
			'DTSTART;VALUE=DATE:20300615',
			$multi_vevent
		);
		$this->assertStringContainsString(
			'DTEND;VALUE=DATE:20300618',
			$multi_vevent,
			'Multi-day all-day event must have DTEND on the day after the last day.'
		);
	}

	/**
	 * Regression coverage: cancelling an event must reach calendar clients.
	 *
	 * A client holds an existing VEVENT and ignores a replacement whose
	 * SEQUENCE has not advanced. Statuses live in a taxonomy, and writing a
	 * term does not touch the post row the sequence is derived from, so the
	 * cancellation would otherwise be published under the old revision and
	 * never displace what the subscriber already has.
	 *
	 * @since 0.37.0
	 *
	 * @covers ::get_ical_event_string
	 * @covers ::get_vevent
	 * @covers ::get_sequence
	 *
	 * @return void
	 */
	public function test_ical_event_string_advances_after_a_status_change(): void {
		$event_id = $this->make_event();

		// Backdate the row so the change under test is the only thing that
		// could move the sequence forward. wp_update_post() would stamp the
		// current time over these, which is the very behavior under test.
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2020-06-01 10:00:00',
				'post_modified_gmt' => '2020-06-01 10:00:00',
			),
			array( 'ID' => $event_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		clean_post_cache( $event_id );

		$before = ( new External( $event_id ) )->get_ical_event_string();

		$this->assertStringContainsString(
			'STATUS:CONFIRMED',
			$before,
			'Failed to assert a scheduled event is published as confirmed.'
		);

		( new Status( $event_id ) )->set( 'canceled' );

		$after = ( new External( $event_id ) )->get_ical_event_string();

		$this->assertStringContainsString(
			'STATUS:CANCELLED',
			$after,
			'Failed to assert the cancellation reaches the calendar.'
		);

		preg_match( '/SEQUENCE:(\\d+)/', $before, $was );
		preg_match( '/SEQUENCE:(\\d+)/', $after, $now );

		$this->assertGreaterThan(
			(int) $was[1],
			(int) $now[1],
			'Failed to assert the sequence advances so a client accepts the update.'
		);
	}
}
