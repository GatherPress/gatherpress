<?php
/**
 * Searches the occurrences of a repeating event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Status as Event_Status;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Search.
 *
 * Finds a repeating event's occurrences to come by their date, as the Repeat
 * schedule panel's search lists them, each with the link that edits it.
 *
 * @since TBD
 */
final class Search {

	/**
	 * How many occurrences the event editor's occurrence search offers at once.
	 *
	 * @since TBD
	 * @var int
	 */
	const LIMIT = 20;

	/**
	 * Most pages of occurrences an occurrence search reads, each of up to `Occurrences::MAX_OCCURRENCES`.
	 *
	 * Enough for a rule at its most, every day at `Rule::MAX_TIMES` times, to
	 * reach the end of the ten years a search covers. Only an event with
	 * several such rules can have more occurrences than that, and a search naming
	 * a day still reaches it, since it reads from that day.
	 *
	 * @since TBD
	 * @var int
	 */
	const SEARCH_PAGES = 90;

	/**
	 * A repeating event's occurrences to come that match a search, each with the link that edits it.
	 *
	 * The callback of the `/event/occurrences` route, which `Rest_Api::get_event_routes()` registers.
	 *
	 * An occurrence matches when its label contains the search, ignoring case,
	 * accents and the kind of dash, as the editor's combobox matches its
	 * options. Without a search, the next occurrences. Occurrences that have ended are
	 * left out, and so is everything for an event that doesn't repeat, which
	 * has no page per occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id` and the `search`.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The `occurrences`, at most `LIMIT`, in occurrence order, each with its `override`
	 *                          status: `publish`, `draft`, or null, and the `status_label` of an event
	 *                          status it sets for itself, such as Postponed, or null.
	 */
	public static function occurrences( WP_REST_Request $request ): WP_REST_Response {
		$series_id   = (int) $request['post_id'];
		$search      = self::normalize( (string) $request['search'] );
		$event       = new Event( $series_id );
		$matches     = self::upcoming_matches( $event, $search, self::searched_day( (string) $request['search'] ) );
		$link        = (string) get_permalink( $series_id );
		$permalink   = new Permalink( $event );
		$overrides   = Overrides::get_instance();
		$statuses    = Status::of_occurrences( $series_id );
		$occurrences = array();

		foreach ( array_slice( $matches, 0, self::LIMIT ) as $occurrence ) {
			$own = $statuses[ strtolower( $occurrence->recurrence_id ) ] ?? null;

			$occurrences[] = array(
				'recurrence_id' => $occurrence->recurrence_id,
				'date'          => Editor::label( $occurrence ),
				'url'           => $permalink->url( $link, $occurrence ),
				'edit_link'     => Editor::link( $series_id, $occurrence->recurrence_id ),
				'override'      => Editor::status_of( $overrides->find( $series_id, $occurrence->recurrence_id ) ),
				'status_label'  => null === $own ? null : Event_Status::label( $own ),
			);
		}

		return new WP_REST_Response( array( 'occurrences' => $occurrences ) );
	}

	/**
	 * A repeating event's occurrences to come that match a search, at most `LIMIT`.
	 *
	 * Occurrences that overlap from now on, those to come and one under way, over
	 * ten years from the next, so a series that starts years ahead still
	 * lists its occurrences. A range returns a page of at most
	 * `Occurrences::MAX_OCCURRENCES`, so a search reads the pages after it
	 * until it has enough, up to `SEARCH_PAGES`. A search naming a day reads
	 * from that day, since no earlier occurrence shows it.
	 *
	 * @since TBD
	 *
	 * @param Event                  $event  The event.
	 * @param string                 $search The normalized search, or empty for the next occurrences.
	 * @param DateTimeImmutable|null $day    The day the search names, at midnight UTC, if it names one.
	 *
	 * @return Occurrence[] The occurrences, in occurrence order.
	 */
	protected static function upcoming_matches( Event $event, string $search, ?DateTimeImmutable $day = null ): array {
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		// The first occurrence not yet ended, or the last occurrence once all have.
		$next = $event->rules()->all() ? $event->occurrences()->primary() : null;

		if ( ! $next || $next->end <= $now ) {
			return array();
		}

		$horizon = $next->start->modify( '+10 years' );
		// An occurrence shows the day it starts in its own timezone, at most this far ahead of UTC.
		$from    = $day ? max( $now, $day->modify( sprintf( '-%d hours', Occurrences::MAX_UTC_OFFSET_HOURS ) ) ) : $now;
		$page    = $event->occurrences()->in_range( $from, $horizon );
		$matches = array();
		$read    = array();

		for ( $pages = 1; ; ++$pages ) {
			foreach ( $page as $occurrence ) {
				$is_new                             = ! isset( $read[ $occurrence->recurrence_id ] );
				$read[ $occurrence->recurrence_id ] = true;

				$is_match = '' === $search || str_contains( self::normalize( Editor::label( $occurrence ) ), $search );

				if ( $is_new && $is_match ) {
					$matches[] = $occurrence;
				}
			}

			$last = end( $page );

			// A page short of full is the last one.
			if (
				self::LIMIT <= count( $matches )
				|| Occurrences::MAX_OCCURRENCES > count( $page )
				|| self::SEARCH_PAGES <= $pages
				|| ! $last instanceof Occurrence
			) {
				return array_slice( $matches, 0, self::LIMIT );
			}

			// From the last start again, as an occurrence sharing it may not have fit on the page.
			$page = $event->occurrences()->starting_in( $last->start, $horizon );
		}
	}

	/**
	 * The day a search names, written in the site's date format as the occurrences show it.
	 *
	 * @since TBD
	 *
	 * @param string $search The search, as typed.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null when the search doesn't start with one.
	 */
	protected static function searched_day( string $search ): ?DateTimeImmutable {
		// Anything after the occurrence, such as a time, is allowed.
		$day      = DateTimeImmutable::createFromFormat(
			'!' . get_option( 'date_format' ) . '+',
			self::in_english( self::ascii_dashes( trim( $search ) ) ),
			new DateTimeZone( 'UTC' )
		);
		$problems = DateTimeImmutable::getLastErrors();
		$warnings = $problems ? array_diff( $problems['warnings'], array( 'Trailing data' ) ) : array();

		return $day && ! $warnings && ! ( $problems['error_count'] ?? 0 ) ? $day : null;
	}

	/**
	 * Text with the site language's month and weekday names in English, which PHP's occurrence parser reads.
	 *
	 * The occurrences show them in the site's language, so a search does too.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, in lowercase, with each name in English.
	 */
	protected static function in_english( string $text ): string {
		global $wp_locale;

		$names = array();

		// January 7, 2001 was a Sunday, the first of the locale's weekdays. Months come after, so a month wins
		// a short name it shares with a weekday.
		for ( $weekday = 0; $weekday <= 6; $weekday++ ) {
			$time  = (int) gmmktime( 0, 0, 0, 1, 7 + $weekday, 2001 );
			$local = $wp_locale->get_weekday( $weekday );

			$names[ $local ]                                   = gmdate( 'l', $time );
			$names[ $wp_locale->get_weekday_abbrev( $local ) ] = gmdate( 'D', $time );
		}

		for ( $month = 1; $month <= 12; $month++ ) {
			$time  = (int) gmmktime( 0, 0, 0, $month, 1, 2001 );
			$local = $wp_locale->get_month( $month );

			$names[ $local ] = gmdate( 'F', $time );
			$names[ $wp_locale->month_genitive[ zeroise( $month, 2 ) ] ?? '' ] = gmdate( 'F', $time );
			$names[ $wp_locale->get_month_abbrev( $local ) ]                   = gmdate( 'M', $time );
		}

		$pairs = array();

		// Also without accents, as a search may be typed.
		foreach ( $names as $local => $english ) {
			$local = mb_strtolower( (string) $local );

			if ( '' !== $local ) {
				$pairs[ $local ]                   = $english;
				$pairs[ remove_accents( $local ) ] = $english;
			}
		}

		// The longest name matches first, so a month's name wins over a shorter one it starts with.
		return strtr( mb_strtolower( $text ), $pairs );
	}

	/**
	 * Text as the editor's combobox compares it: without accents, in lowercase, with every dash a hyphen.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, normalized.
	 */
	public static function normalize( string $text ): string {
		return mb_strtolower( remove_accents( self::ascii_dashes( trim( $text ) ) ) );
	}

	/**
	 * Text with every kind of dash as a hyphen, as the editor's combobox matches them.
	 *
	 * @since TBD
	 *
	 * @param string $text The text.
	 *
	 * @return string The text, with hyphens for its dashes.
	 */
	protected static function ascii_dashes( string $text ): string {
		return (string) preg_replace( '/[\x{007e}\x{00ad}\x{2053}\x{207b}\x{208b}\x{2212}\p{Pd}]/u', '-', $text );
	}
}
