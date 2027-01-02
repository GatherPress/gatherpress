<?php
/**
 * Per-event calendar URL and iCal data wrapper for GatherPress.
 *
 * This file defines the `External` class, instantiated with an event post ID
 * to expose per-event calendar surfaces: subscribe / download URLs for the
 * four supported calendar services (Google, Yahoo, iCal, Outlook) and the
 * VEVENT iCal string for this event's data.
 *
 * Aggregate / request-scoped concerns (the .ics file response, the
 * `<link rel="alternate">` tags in `<head>`, the post-type-archive and
 * taxonomy-term feeds) live on the sibling `Calendar\Setup` class because
 * they operate on `get_queried_object()` rather than a single specific post.
 *
 * @package GatherPress\Core\Calendar\External
 * @since 0.34.0
 */

namespace GatherPress\Core\Calendar\External;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use Exception;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Core\Event\Status;

/**
 * Per-event calendar wrapper.
 *
 * Mirrors the `Event($id)` / `Venue($id)` instantiation pattern: pass an
 * event post ID and the instance exposes the calendar URLs and iCal string
 * for that event. Site-wide / request-scoped concerns live on
 * `Calendar\Setup`.
 *
 * @since 0.34.0
 */
final class External {

	/**
	 * Epoch the VEVENT `SEQUENCE` counts from, as a Unix timestamp.
	 *
	 * 2020-01-01 00:00:00 UTC. See `get_sequence()` for why the sequence is
	 * measured from an epoch rather than being a raw timestamp.
	 *
	 * @since 0.35.0
	 * @var int
	 */
	private const SEQUENCE_EPOCH = 1577836800;

	/**
	 * Event this Calendar instance wraps.
	 *
	 * @since 0.34.0
	 *
	 * @var Event
	 */
	public readonly Event $event;

	/**
	 * What `get_modified_gmt()` gives while an event's entries are written, or null to work it out.
	 *
	 * @since TBD
	 *
	 * @var string|null
	 */
	private ?string $modified_gmt = null;

	/**
	 * Class constructor.
	 *
	 * @since 0.34.0
	 *
	 * @param int $post_id The event post ID.
	 */
	public function __construct( int $post_id ) {
		$this->event = new Event( $post_id );
	}

	/**
	 * URL to the iCal download endpoint for this event.
	 *
	 * @since 0.34.0
	 *
	 * @return string|false Endpoint URL, or false if the event post can't be resolved.
	 */
	public function get_ical_url(): string|false {
		return $this->get_endpoint_url( Setup::ICAL_SLUG );
	}

	/**
	 * URL to the Outlook iCal download endpoint for this event.
	 *
	 * Outlook consumes the same `.ics` content as iCal but presents the
	 * download with an Outlook-flavored filename, so the endpoint is just a
	 * sibling slug pointing at the same template.
	 *
	 * @since 0.34.0
	 *
	 * @return string|false Endpoint URL, or false if the event post can't be resolved.
	 */
	public function get_outlook_url(): string|false {
		return $this->get_endpoint_url( Setup::OUTLOOK_SLUG );
	}

	/**
	 * URL to the Google Calendar redirect endpoint for this event.
	 *
	 * Resolves to `/event/<slug>/google-calendar/` (subject to permalink
	 * structure). A hit on this URL 302-redirects out to Google Calendar
	 * with the event pre-filled — the off-site destination URL itself is
	 * computed by `get_google_destination_url()`, called from the Redirect
	 * endpoint callback in `Calendar\Setup`.
	 *
	 * Front-end calendar UIs link to this on-site URL rather than the
	 * direct Google URL so themes, the `gatherpress_calendar_external_url` filter,
	 * and any CDN/federation tooling see a stable canonical link.
	 *
	 * @since 0.34.0
	 *
	 * @return string|false Endpoint URL, or false if the event post can't be resolved.
	 */
	public function get_google_url(): string|false {
		return $this->get_endpoint_url( 'google-calendar' );
	}

	/**
	 * URL to the Yahoo! Calendar redirect endpoint for this event.
	 *
	 * Same redirect pattern as the Google equivalent — see
	 * `get_google_url()`. The destination Yahoo! URL is computed by
	 * `get_yahoo_destination_url()`, called from the Redirect endpoint
	 * callback in `Calendar\Setup`.
	 *
	 * @since 0.34.0
	 *
	 * @return string|false Endpoint URL, or false if the event post can't be resolved.
	 */
	public function get_yahoo_url(): string|false {
		return $this->get_endpoint_url( 'yahoo-calendar' );
	}

	/**
	 * Off-site destination URL for the Google Calendar redirect.
	 *
	 * Opens Google Calendar's event-creation form pre-filled with this
	 * event's title, datetime, location, and description. Called from
	 * `Calendar\Setup::queried_event_google_url()` to produce the 302
	 * target for the `/event/<slug>/google-calendar/` endpoint — front-end
	 * code should use `get_google_url()` (the on-site URL) instead.
	 *
	 * @since 0.34.0
	 *
	 * @return string The Google Calendar add-event URL, or an empty string when the event post can't be resolved.
	 *
	 * @throws Exception If reading event datetime/venue data fails.
	 */
	public function get_google_destination_url(): string {
		$post = $this->event->post;

		if ( ! $post ) {
			return '';
		}

		if ( $this->event->is_all_day() ) {
			$date_start   = $this->event->get_formatted_datetime( 'Ymd', 'start' );
			$end_date_str = $this->event->get_formatted_datetime( 'Y-m-d', 'end' );
			$date_end     = gmdate( 'Ymd', (int) strtotime( $end_date_str . ' +1 day' ) );
			$datetime     = sprintf( '%s/%s', $date_start, $date_end );
		} else {
			$date_start = $this->event->get_formatted_datetime( 'Ymd', 'start', false );
			$time_start = $this->event->get_formatted_datetime( 'His', 'start', false );
			$date_end   = $this->event->get_formatted_datetime( 'Ymd', 'end', false );
			$time_end   = $this->event->get_formatted_datetime( 'His', 'end', false );
			$datetime   = sprintf( '%sT%sZ/%sT%sZ', $date_start, $time_start, $date_end, $time_end );
		}

		$venue       = $this->event->get_public_venue_information();
		$location    = $venue['name'];
		$description = $this->event->get_calendar_description();

		if ( ! empty( $venue['address'] ) ) {
			$location .= sprintf( ', %s', $venue['address'] );
		}

		$params = array(
			'action'   => 'TEMPLATE',
			'text'     => self::decode( sanitize_text_field( $this->get_title() ) ),
			'dates'    => sanitize_text_field( $datetime ),
			'details'  => sanitize_text_field( $description ),
			'location' => self::decode( sanitize_text_field( $location ) ),
			'sprop'    => 'name:',
		);

		return add_query_arg(
			rawurlencode_deep( $params ),
			'https://www.google.com/calendar/event'
		);
	}

	/**
	 * Off-site destination URL for the Yahoo! Calendar redirect.
	 *
	 * Opens Yahoo! Calendar's event-creation form pre-filled with this
	 * event's title, start and end time, location, and description.
	 * Called from `Calendar\Setup::queried_event_yahoo_url()` to produce
	 * the 302 target for the `/event/<slug>/yahoo-calendar/` endpoint —
	 * front-end code should use `get_yahoo_url()` (the on-site URL) instead.
	 *
	 * @since 0.34.0
	 *
	 * @return string The Yahoo! Calendar add-event URL, or an empty string when the event post can't be resolved.
	 *
	 * @throws Exception If reading event datetime/venue data fails.
	 */
	public function get_yahoo_destination_url(): string {
		$post = $this->event->post;

		if ( ! $post ) {
			return '';
		}

		if ( $this->event->is_all_day() ) {
			// `dur=allday` is the only thing that switches Yahoo's all-day
			// toggle on, and it is ignored the moment `et` is present, so a
			// span cannot be flagged all day at all. A single day sends the
			// flag and no end. A span goes out as the timed stretch it is
			// stored as, midnight to 23:59:59 in the event's own zone: that
			// opens showing the first and last days and covers them all, which
			// a bare end date does not, since the composer reads it as
			// midnight and drops the last day. (Verified in the composer.)
			if ( $this->event->is_same_date() ) {
				$timing = array(
					'st'  => $this->event->get_formatted_datetime( 'Ymd', 'start' ),
					'dur' => 'allday',
				);
			} else {
				$timing = array(
					'st' => $this->event->get_formatted_datetime( 'Ymd\THis', 'start' ),
					'et' => $this->event->get_formatted_datetime( 'Ymd\THis', 'end' ),
				);
			}
		} else {
			// Yahoo has no timezone parameter and does not honor a trailing
			// Z: whatever it is handed is shown verbatim as local wall-clock
			// time. So the event's own local time goes out, right for anyone
			// in its zone and the closest available for anyone else. The end
			// is sent rather than a duration: `dur` is an `hhmm` field that
			// tops out at 99 hours, and Yahoo ignores it once `et` is present.
			$timing = array(
				'st' => $this->event->get_formatted_datetime( 'Ymd\THis', 'start' ),
				'et' => $this->event->get_formatted_datetime( 'Ymd\THis', 'end' ),
			);
		}

		$venue       = $this->event->get_public_venue_information();
		$location    = $venue['name'];
		$description = $this->event->get_calendar_description();

		if ( ! empty( $venue['address'] ) ) {
			$location .= sprintf( ', %s', $venue['address'] );
		}

		$params = array_merge(
			array(
				'v'     => '60',
				'view'  => 'd',
				'type'  => '20',
				'title' => self::decode( sanitize_text_field( $this->get_title() ) ),
			),
			array_map( 'sanitize_text_field', $timing ),
			array(
				'desc'   => sanitize_text_field( $description ),
				'in_loc' => self::decode( sanitize_text_field( $location ) ),
			)
		);

		return add_query_arg(
			rawurlencode_deep( $params ),
			'https://calendar.yahoo.com/'
		);
	}

	/**
	 * VEVENT iCal string for this event.
	 *
	 * Builds the `BEGIN:VEVENT` ... `END:VEVENT` block representing this
	 * event. The caller is responsible for wrapping one or more of these
	 * in a `BEGIN:VCALENDAR` envelope (see `Calendar\Setup::get_ical_wrap()`).
	 *
	 * A repeating event gives a block for each of its rules and times of day,
	 * and for each occurrence with changes of its own. While one of its
	 * occurrences is shown, it gives that occurrence's block alone.
	 *
	 * @since 0.34.0
	 * @since TBD    Gives a repeating event with its rules, and an occurrence with its `RECURRENCE-ID`.
	 *
	 * @return string The VEVENT blocks, or an empty string when the event post can't be resolved.
	 *
	 * @throws Exception If reading event data fails.
	 */
	public function get_ical_event_string(): string {
		$post = $this->event->post;

		if ( ! $post ) {
			return '';
		}

		$repeating = new Repeating_Vevents( $this );
		$shown     = Current_Occurrence::get_instance()->get( $post->ID );
		$uid       = 'gatherpress_' . $post->ID;
		$vevent    = '';

		// Read once for all of the entries, since it looks at every occurrence's changes.
		$this->modified_gmt = null;
		$this->modified_gmt = $this->get_modified_gmt();

		if ( $repeating->exists() ) {
			$vevent = $shown ? $repeating->get_occurrence_vevent( $shown ) : $repeating->get_vevents();
			// Only for an occurrence no rule makes, as another plugin can supply. It must not replace the series.
			$uid .= $shown ? '_' . $shown['recurrence_id'] : '';
		}

		$vevent = '' === $vevent ? $this->get_vevent( $this->get_date_lines(), $uid ) : $vevent;

		$this->modified_gmt = null;

		return $vevent;
	}

	/**
	 * Name of this event's download, without its extension.
	 *
	 * @since TBD
	 *
	 * @return string The event's slug, after the date it shows. The download of a whole series has no one date.
	 */
	public function get_filename(): string {
		$post = $this->event->post;
		$slug = $post->post_name ?? '';

		return $post && $this->event->rules()->all() && ! Current_Occurrence::get_instance()->get( $post->ID )
			? $slug
			: $this->event->get_datetime_start( 'Y-m-d' ) . '_' . $slug;
	}

	/**
	 * The start and end lines of this event's VEVENT.
	 *
	 * @since TBD
	 *
	 * @return string[] The content lines.
	 *
	 * @throws Exception If reading event data fails.
	 */
	private function get_date_lines(): array {
		if ( $this->event->is_all_day() ) {
			$date_start   = $this->event->get_formatted_datetime( 'Ymd', 'start' );
			$end_date_str = $this->event->get_formatted_datetime( 'Y-m-d', 'end' );
			$date_end     = gmdate( 'Ymd', (int) strtotime( $end_date_str . ' +1 day' ) );

			return array(
				sprintf( 'DTSTART;VALUE=DATE:%s', sanitize_text_field( $date_start ) ),
				sprintf( 'DTEND;VALUE=DATE:%s', sanitize_text_field( $date_end ) ),
			);
		}

		$date_start     = $this->event->get_formatted_datetime( 'Ymd', 'start', false );
		$time_start     = $this->event->get_formatted_datetime( 'His', 'start', false );
		$date_end       = $this->event->get_formatted_datetime( 'Ymd', 'end', false );
		$time_end       = $this->event->get_formatted_datetime( 'His', 'end', false );
		$datetime_start = sprintf( '%sT%sZ', $date_start, $time_start );
		$datetime_end   = sprintf( '%sT%sZ', $date_end, $time_end );

		return array(
			sprintf( 'DTSTART:%s', sanitize_text_field( $datetime_start ) ),
			sprintf( 'DTEND:%s', sanitize_text_field( $datetime_end ) ),
		);
	}

	/**
	 * One VEVENT block with this event's details, or those of the occurrence it shows.
	 *
	 * @since TBD
	 *
	 * @param string[]                   $date_lines The content lines that say when it is, such as `DTSTART`.
	 * @param string                     $uid        The `UID`.
	 * @param array<string, string>|null $venue      Optional. The venue's public information. Defaults to the event's.
	 *
	 * @return string The block, or an empty string when the event post can't be resolved.
	 *
	 * @throws Exception If reading event data fails.
	 */
	public function get_vevent( array $date_lines, string $uid, ?array $venue = null ): string {
		$post = $this->event->post;

		if ( ! $post ) {
			return '';
		}

		$modified_gmt = strtotime( $this->get_modified_gmt() );

		if ( false === $modified_gmt ) {
			// DTSTAMP is required by RFC 5545, so an unparsable date still needs one.
			$modified_gmt = time();
		}

		$datetime_stamp = sprintf( '%sT%sZ', gmdate( 'Ymd', $modified_gmt ), gmdate( 'His', $modified_gmt ) );
		$last_modified  = $datetime_stamp;
		$sequence       = $this->get_sequence();
		$venue          = $venue ?? $this->event->get_public_venue_information();
		$location       = $venue['name'];
		$description    = $this->event->get_calendar_description();

		if ( ! empty( $venue['address'] ) ) {
			$location .= sprintf( ', %s', $venue['address'] );
		}

		$permalink   = (string) get_permalink( $post );
		$summary     = self::escape_ical_text( self::decode( $this->get_title() ) );
		$description = self::escape_ical_text( $description );
		$location    = self::escape_ical_text( self::decode( $location ) );

		$properties = array(
			sprintf( 'URL:%s', esc_url_raw( $permalink ) ),
			sprintf( 'STATUS:%s', ( new Status( $post->ID ) )->get_ical() ),
			...$date_lines,
			sprintf( 'DTSTAMP:%s', sanitize_text_field( $datetime_stamp ) ),
			sprintf( 'LAST-MODIFIED:%s', sanitize_text_field( $last_modified ) ),
			sprintf( 'SEQUENCE:%d', $sequence ),
			sprintf( 'SUMMARY:%s', $summary ),
			sprintf( 'DESCRIPTION:%s', $description ),
			sprintf( 'LOCATION:%s', $location ),
			'UID:' . $uid,
		);

		/**
		 * Filters the property lines of an event's entry in iCal downloads and feeds.
		 *
		 * Add, change or remove lines, such as a `CATEGORIES` line. Each is a
		 * whole content line without its line break, and is folded afterwards.
		 * Escape text values with `External::escape_ical_text()`. A repeating
		 * event has an entry for each of its rules and times of day, with an
		 * `RRULE` line, and for each occurrence with changes of its own, with a
		 * `RECURRENCE-ID` line. Calendars find an entry again by its `UID`.
		 *
		 * @since TBD
		 *
		 * @param string[] $properties The property lines, without `BEGIN:VEVENT` and `END:VEVENT`.
		 * @param int      $post_id    The event post ID.
		 *
		 * @return string[] The property lines.
		 */
		$properties = (array) apply_filters(
			'gatherpress_calendar_external_vevent_properties',
			$properties,
			$post->ID
		);

		return implode(
			"\r\n",
			array_map(
				static fn( mixed $line ): string => self::fold_ical_line( (string) $line ),
				array( 'BEGIN:VEVENT', ...array_values( $properties ), 'END:VEVENT' )
			)
		);
	}

	/**
	 * Title of this event, or of the occurrence it shows when that occurrence has its own.
	 *
	 * @since TBD
	 *
	 * @return string The unfiltered title, or an empty string when the event post can't be resolved.
	 */
	private function get_title(): string {
		$post = $this->event->post;

		return $post ? Occurrence_Overrides::get_instance()->single_title( $post->post_title, $post ) : '';
	}

	/**
	 * Turn the HTML entities WordPress stores in a name into the characters they stand for.
	 *
	 * A calendar shows plain text, so `Q&amp;A` would appear as written. Decode
	 * after `sanitize_text_field()`, which encodes a lone `<` again, and before
	 * `escape_ical_text()`, which escapes a line break that was an entity.
	 *
	 * @since TBD
	 *
	 * @param string $text The text, as stored.
	 *
	 * @return string The plain text. Not safe to print in HTML.
	 */
	private static function decode( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * When this event's VEVENT last changed, in GMT.
	 *
	 * The event's own modification time, or that of its occurrences' changes when
	 * those are later.
	 *
	 * @since TBD
	 *
	 * @return string Date and time in `Y-m-d H:i:s`, or an empty string when the event post can't be resolved.
	 */
	private function get_modified_gmt(): string {
		$post = $this->event->post;

		if ( ! $post || null !== $this->modified_gmt ) {
			return (string) $this->modified_gmt;
		}

		$changed = Occurrence_Overrides::get_instance()->latest_change( $post->ID );

		// Both are `Y-m-d H:i:s`, which sorts as text.
		return $changed > $post->post_modified_gmt ? $changed : $post->post_modified_gmt;
	}

	/**
	 * Revision number for this event's VEVENT, per RFC 5545 §3.8.7.4.
	 *
	 * Clients only treat an incoming VEVENT as a revision of one they already
	 * hold when its `SEQUENCE` is higher than the stored value. GatherPress
	 * emits a stable `UID`, so without a sequence an edited event keeps
	 * showing its original date in a subscribed calendar.
	 *
	 * The value is seconds since `SEQUENCE_EPOCH`, read from
	 * `get_modified_gmt()`. That time only moves forward, so the sequence is
	 * strictly monotonic per event, which is the only thing the property
	 * requires. It emits around 2.1e8 today and reaches the RFC's INTEGER
	 * ceiling of 2147483647 in 2088.
	 *
	 * Neither obvious alternative works. The gap between creation and
	 * modification shrinks whenever `post_date_gmt` is corrected forward, and
	 * a sequence that moves backwards is one clients may ignore. A raw
	 * timestamp is monotonic but hits the same ceiling in January 2038; the
	 * epoch is what buys the other sixty years at the same resolution.
	 *
	 * The clamp guards against corrupt data, not ordinary growth. Saturating
	 * it would freeze the event in subscribers' calendars, since every later
	 * revision would repeat the ceiling and be ignored, so it should only ever
	 * catch something like an import writing a year-3000 date. Emitting an
	 * out-of-range INTEGER instead risks clients rejecting the whole VEVENT.
	 *
	 * @since 0.35.0
	 * @since TBD    Counts a change to an occurrence's own values.
	 *
	 * @return int Non-negative revision number for this event.
	 */
	private function get_sequence(): int {
		$modified = strtotime( $this->get_modified_gmt() );

		if ( false === $modified ) {
			return 0;
		}

		// Floor at zero for anything modified before the epoch; clamp at the
		// RFC ceiling for dates far enough out to be data corruption.
		return min( max( 0, $modified - self::SEQUENCE_EPOCH ), 2147483647 );
	}

	/**
	 * Escape iCal text per RFC 5545 §3.3.11.
	 *
	 * Backslashes, commas, semicolons, and newlines have semantic meaning in
	 * TEXT-typed properties (SUMMARY / DESCRIPTION / LOCATION). Backslash
	 * escapes the next character; an unescaped comma separates list values; a
	 * raw semicolon separates parameters; a literal newline breaks the
	 * property record. Calendar clients that strictly conform to the spec
	 * truncate or split values on unescaped occurrences — most user-visible
	 * venue addresses contain at least a comma. Escape before folding, so the
	 * fold counts the escaped octets.
	 *
	 * @since 0.34.0
	 * @since 0.37.0 Public and static, for the calendar envelope.
	 *
	 * @param string $text The raw text to escape.
	 *
	 * @return string The escaped text suitable for a TEXT-typed iCal property.
	 */
	public static function escape_ical_text( string $text ): string {
		return addcslashes( $text, "\\,;\r\n" );
	}

	/**
	 * Build a sanitized endpoint URL for this event with the given slug.
	 *
	 * Inspired by `get_post_embed_url()`. Falls back to a query-string variant
	 * when permalinks are off or a path conflict exists.
	 *
	 * @see https://developer.wordpress.org/reference/functions/get_post_embed_url/
	 *
	 * @since 0.34.0
	 *
	 * @param string      $endpoint_slug The visible suffix appended to the post permalink.
	 * @param string|null $query_var     Optional query var; falls back to `Setup::QUERY_VAR`.
	 *
	 * @return string|false              URL of the event's endpoint, or false when the post can't be resolved.
	 */
	protected function get_endpoint_url( string $endpoint_slug, ?string $query_var = null ): string|false {
		$post = $this->event->post;

		if ( ! $post ) {
			return false;
		}

		$query_var = $query_var ?? Setup::QUERY_VAR;

		if ( str_starts_with( $endpoint_slug, 'feed/' ) ) {
			// Feels weird to use a *_comments_* function here, but it delivers clean results
			// in the form of "domain.tld/event/my-sample-event/feed/ical/".
			return (string) get_post_comments_feed_link(
				$post->ID,
				substr( $endpoint_slug, strlen( 'feed/' ) )
			);
		}

		$post_url = Occurrence_Pages::get_instance()->calendar_base( $post );

		// `get_permalink()` returns a query-string permalink either when the
		// site has no permalink structure at all, or when the rewrite rules
		// haven't been (re)generated for this post type yet — concatenating a
		// slug onto that produces `/?gatherpress_event=foo/ical/`, which is
		// malformed. Treat the presence of `?` in the post URL as the signal
		// to use the query-arg fallback rather than reading the option, since
		// the option can be set while the rewrite rules are still stale.
		if ( str_contains( $post_url, '?' ) ) {
			$endpoint_url = add_query_arg( array( $query_var => $endpoint_slug ), $post_url );
		} else {
			$endpoint_url  = trailingslashit( $post_url ) . user_trailingslashit( $endpoint_slug );
			$path_conflict = get_page_by_path(
				str_replace( home_url(), '', $endpoint_url ),
				OBJECT,
				get_post_types( array( 'public' => true ) )
			);

			if ( $path_conflict ) {
				// Defensive fallback when a real public post collides with the
				// computed endpoint path. Reachable only when a site builder
				// has a page at `event/{slug}/ical` (or similar) — hard to
				// drive through `get_page_by_path()`'s normalization rules in
				// a unit test without leaking the conflict into other tests.
				// phpcs:ignore Squiz.Commenting.InlineComment.InvalidEndChar -- PHPUnit annotation.
				// @codeCoverageIgnoreStart
				$endpoint_url = add_query_arg( array( $query_var => $endpoint_slug ), $post_url );
				// @codeCoverageIgnoreEnd
			}
		}

		/**
		 * Filters the calendar URL for a single event.
		 *
		 * Lets integrators rewrite the calendar URL (iCal / Outlook download,
		 * Google / Yahoo redirect) for an event before it reaches the front
		 * end — useful for routing calendar downloads through a CDN, swapping
		 * the host for a federation-friendly canonical, or appending tracking
		 * params.
		 *
		 * @since 0.34.0
		 * @since 0.37.0 Renamed from `gatherpress_calendar_url`.
		 *
		 * @param string   $endpoint_url The full calendar URL.
		 * @param \WP_Post $post         The corresponding event post.
		 *
		 * @return string                The filtered calendar URL.
		 */
		$endpoint_url = sanitize_url(
			apply_filters(
				'gatherpress_calendar_external_url',
				$endpoint_url,
				$post
			)
		);

		return (string) sanitize_url( $endpoint_url );
	}

	/**
	 * Fold a content line per RFC 5545 §3.1.
	 *
	 * A content line SHOULD NOT be longer than 75 octets, excluding the line
	 * break. A longer line is split by inserting a CRLF immediately followed
	 * by a single space, which a client removes again when it reads the line.
	 *
	 * The limit counts octets, not characters, and the whole line counts, so
	 * the property name and colon take their share of the first line, and each
	 * continuation line spends one octet on its leading space. The line is cut
	 * between UTF-8 characters, so a multi-octet character moves whole to the
	 * next line instead of being split in two.
	 *
	 * @since 0.37.0
	 *
	 * @param string $line The content line, with its value already escaped.
	 *
	 * @return string The line, folded where it is longer than 75 octets.
	 */
	public static function fold_ical_line( string $line ): string {
		$folded = '';
		$limit  = 75;
		$length = strlen( $line );

		while ( $length > $limit ) {
			$cut = $limit;

			// Back up past UTF-8 continuation octets (10xxxxxx), at most three for a four-octet character.
			while ( $cut > $limit - 3 && 0x80 === ( ord( $line[ $cut ] ) & 0xC0 ) ) {
				--$cut;
			}

			$folded .= substr( $line, 0, $cut ) . "\r\n ";
			$line    = substr( $line, $cut );
			$length -= $cut;
			$limit   = 74;
		}

		return $folded . $line;
	}
}
