<?php
/**
 * A page for each date of a repeating event.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;
use WP_Post;

/**
 * Class Date_Pages.
 *
 * Gives each date of a repeating event its own URL: the event's link plus
 * the date's key, such as `/event/weekly-meetup/20261218T190000/`, the form
 * events.wordpress.org already publishes. On that page the event shows that
 * date, and lists and the calendar link each date there.
 *
 * - A date-only URL, `/event/weekly-meetup/20261218/`, goes to that day's date.
 *   When the day has several times, it shows the first and lists them all,
 *   each linking to its own page.
 * - A key the series no longer has, within its dates, redirects: to the same
 *   day's date when only the time moved, or to the next date, with a notice
 *   saying the bookmarked date is no longer on the schedule.
 * - A malformed key, or one outside the series' dates, is a 404.
 * - A date that has ended is `noindex`, so search shows the dates still to come.
 *
 * Nothing is stored for this. Recording why a date was removed, and when,
 * comes with the exceptions table.
 *
 * @since TBD
 */
final class Date_Pages {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Query var holding a date's key.
	 *
	 * @since TBD
	 * @var string
	 */
	const QUERY_VAR = 'gatherpress_occurrence';

	/**
	 * Query arg naming a date that is no longer on the schedule, after a redirect.
	 *
	 * @since TBD
	 * @var string
	 */
	const REMOVED_ARG = 'gatherpress_removed';

	/**
	 * A date key: `Ymd`, or `Ymd\THis`.
	 *
	 * @since TBD
	 * @var string
	 */
	const KEY_PATTERN = '\d{8}(?:T\d{6})?';

	/**
	 * Whether the notice has been added to this page's content.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $noticed = false;

	/**
	 * The repeating event whose plain URL is showing its next date, as the page's queried post.
	 *
	 * @since TBD
	 *
	 * @var WP_Post|null
	 */
	protected ?WP_Post $base = null;

	/**
	 * The dates of the day a date-only URL names, when it has several times.
	 *
	 * @since TBD
	 *
	 * @var Occurrence[]
	 */
	protected array $day_dates = array();

	/**
	 * Whether the list of a day's times has been added to this page's content.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $listed = false;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the routing, link and notice hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Priority 11: the event post types register on init at 10, and the rules read their slugs.
		add_action( 'init', array( $this, 'add_rewrite_rules' ), 11 );
		// Priority 9: before core's redirect_canonical() at 10, whose paging redirect would drop the date's key.
		add_action( 'template_redirect', array( $this, 'resolve' ), 9 );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'post_type_link', array( $this, 'link' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'add_notice' ) );
		add_filter( 'the_content', array( $this, 'add_day_times' ) );
		add_filter( 'wp_robots', array( $this, 'robots' ) );
	}

	/**
	 * Route `/<slug>/<post>/<key>/` to the event, with the key, for every event post type.
	 *
	 * Saved rules that lack one, as after an update, are deleted so WordPress rebuilds them.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function add_rewrite_rules(): void {
		global $wp_rewrite;

		$saved = get_option( 'rewrite_rules' );
		$stale = false;

		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			$object  = get_post_type_object( $post_type );
			$rewrite = is_array( $object?->rewrite ) ? $object->rewrite : array();
			$slug    = (string) ( $rewrite['slug'] ?? '' );

			if ( '' === $slug ) {
				continue;
			}

			// The front or root, unescaped and unanchored like core's own rules, so an
			// `index.php/` prefix still matches a path-info request.
			$prefix = ( $rewrite['with_front'] ?? true ) ? substr( (string) $wp_rewrite->front, 1 ) : $wp_rewrite->root;

			// With a page number after the date, as `wp_link_pages()` links a date's own pages.
			$regex = sprintf(
				'%s%s/([^/]+)/(%s)(?:/([0-9]+))?/?$',
				$prefix,
				preg_quote( $slug, '#' ),
				self::KEY_PATTERN
			);
			$query = sprintf(
				'index.php?post_type=%s&name=$matches[1]&%s=$matches[2]&page=$matches[3]',
				$post_type,
				self::QUERY_VAR
			);

			add_rewrite_rule( $regex, $query, 'top' );

			$stale = $stale || ( is_array( $saved ) && ( $saved[ $regex ] ?? null ) !== $query );
		}

		if ( $stale ) {
			delete_option( 'rewrite_rules' );
		}
	}

	/**
	 * Allow the key as a query var.
	 *
	 * @since TBD
	 *
	 * @param string[] $vars The public query vars.
	 *
	 * @return string[] The vars, with the key's.
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * A date's URL: the event's link with the key.
	 *
	 * @since TBD
	 *
	 * @param string $permalink The event's link.
	 * @param string $key       The date's key.
	 *
	 * @return string The date's URL, as a path segment with pretty permalinks or a query arg without.
	 */
	public static function url( string $permalink, string $key ): string {
		if ( str_contains( $permalink, '?' ) ) {
			return add_query_arg( self::QUERY_VAR, $key, $permalink );
		}

		return user_trailingslashit( trailingslashit( $permalink ) . $key );
	}

	/**
	 * Link a repeating event's row, or its date page, to the date it shows.
	 *
	 * Hooked to `post_type_link`. Lists and the calendar call
	 * `get_permalink()` on each row, so each date links to its own page. An
	 * event without rules keeps its plain link.
	 *
	 * @since TBD
	 *
	 * @param string  $link The event's link.
	 * @param WP_Post $post The post.
	 *
	 * @return string The link, with the current date's key when there is one.
	 */
	public function link( string $link, WP_Post $post ): string {
		$occurrence = Current_Occurrence::get_instance()->get( $post->ID );
		$repeats    = $occurrence
			&& ! $this->is_plain_page( $post->ID )
			&& ! post_password_required( $post )
			&& get_post_meta( $post->ID, Rules::META_KEY, false );

		return $repeats ? self::url( $link, $occurrence['recurrence_id'] ) : $link;
	}

	/**
	 * Show a repeating event's next date on its plain URL.
	 *
	 * The plain URL is the one the sitemap lists and people share, so it stays
	 * a page of its own rather than redirecting, with its own links. It shows
	 * the series' next date, or its last once all have ended, instead of its
	 * first, which for a running series has passed.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The event.
	 *
	 * @return void
	 */
	protected function show_next( WP_Post $post ): void {
		$next = get_post_meta( $post->ID, Rules::META_KEY, false )
			? ( new Event( $post->ID ) )->occurrences()->primary()
			: null;

		if ( null === $next ) {
			return;
		}

		$this->base = $post;

		foreach ( Current_Occurrence::from_occurrence( $next ) as $field => $value ) {
			$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}
	}

	/**
	 * Whether a repeating event's plain URL is the page being shown, outside a loop of other rows.
	 *
	 * The plain URL shows the next date, but its links stay its own, so its
	 * feeds, calendar links, pages and canonical are the plain URL's. A list
	 * of the event's dates on the page still links each date to its page.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True on the plain URL, with the page's own post current.
	 */
	protected function is_plain_page( int $post_id ): bool {
		return null !== $this->base
			&& $this->base->ID === $post_id
			&& ( $GLOBALS['post'] ?? null ) === $this->base;
	}

	/**
	 * Show the date a URL names, or send the visitor where that date went.
	 *
	 * Hooked to `template_redirect`. A repeating event's plain URL shows its next date.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function resolve(): void {
		$key             = (string) get_query_var( self::QUERY_VAR );
		$post            = is_singular() ? get_queried_object() : null;
		$this->base      = null;
		$this->day_dates = array();

		// A protected event's date URLs all show the password form, so they don't reveal its schedule.
		if (
			! $post instanceof WP_Post
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
			|| post_password_required( $post )
		) {
			return;
		}

		if ( '' === $key ) {
			$this->show_next( $post );

			return;
		}

		$event      = new Event( $post->ID );
		$day        = $this->day_of( $key );
		$occurrence = $day ? $event->occurrences()->find( $key ) : null;
		// A date-only URL for a day with several times shows the first and lists them all.
		$day_dates = $day && ! $occurrence && 8 === strlen( $key ) ? $this->all_on( $event, $day ) : array();

		if ( count( $day_dates ) > 1 ) {
			$this->day_dates = $day_dates;
			$occurrence      = $day_dates[0];
		}

		// The page's post carries the date as a joined row does, so a loop's own rows still show theirs.
		if ( $occurrence ) {
			foreach ( Current_Occurrence::from_occurrence( $occurrence ) as $field => $value ) {
				$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			return;
		}

		$this->send_elsewhere( $event, $key );
	}

	/**
	 * Redirect a key the series doesn't have, or answer with a 404.
	 *
	 * @since TBD
	 *
	 * @param Event  $event The event.
	 * @param string $key   The key from the URL.
	 *
	 * @return void
	 */
	protected function send_elsewhere( Event $event, string $key ): void {
		$day       = $this->day_of( $key );
		$permalink = (string) get_permalink( $event->post->ID ?? 0 );
		$carried   = Date_Aliases::get_instance()->follow( (int) ( $event->post->ID ?? 0 ), $key );
		$carried   = null !== $carried && null !== $event->occurrences()->find( $carried ) ? $carried : null;
		$same_day  = $day ? $this->first_on( $event, $day ) : null;
		// The same occurrence, which a schedule change gave a new date or time, or else the
		// same day's date: only the time moved, or the URL named just the day.
		$moved = $carried ?? $same_day?->recurrence_id;

		if ( null !== $moved ) {
			$this->redirect( self::url( $permalink, $moved ), 302 );

			return;
		}

		if ( ! $day || ! $this->within_dates( $event, $day ) ) {
			$this->not_found();

			return;
		}

		$next   = $this->next_after( $event, $day );
		$target = $next ? self::url( $permalink, $next->recurrence_id ) : $permalink;

		$this->redirect( add_query_arg( self::REMOVED_ARG, $key, $target ), 302 );
	}

	/**
	 * Say, above the content, that a bookmarked date is no longer on the schedule.
	 *
	 * Hooked to `the_content`. Only on the event a redirect landed on, once.
	 *
	 * @since TBD
	 *
	 * @param string $content The content.
	 *
	 * @return string The content, with the notice first when one is due.
	 */
	public function add_notice( string $content ): string {
		$removed = Utility::get_http_input( INPUT_GET, self::REMOVED_ARG );
		$day     = $this->day_of( $removed );
		$post_id = get_queried_object_id();

		$is_event = post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT );

		// A day that still has a date gets no notice, so a crafted link can't claim it was removed.
		if (
			$this->noticed || ! $day || ! $is_event || ! is_singular() || get_the_ID() !== $post_id
			|| post_password_required( $post_id ) || $this->first_on( new Event( $post_id ), $day )
		) {
			return $content;
		}

		$this->noticed = true;
		$format        = (string) get_option( 'date_format' );
		$date          = wp_date( $format, $day->getTimestamp(), new DateTimeZone( 'UTC' ) );
		$shown         = Current_Occurrence::get_instance()->get( $post_id );
		// Only a date after the removed one is its next. The plain URL can show an earlier one, a series' last.
		$message = $shown && substr( $shown['datetime_start'], 0, 10 ) > $day->format( 'Y-m-d' )
			/* translators: %s: A date. */
			? __( '%s is no longer on the schedule. This is the next date.', 'gatherpress' )
			/* translators: %s: A date. */
			: __( '%s is no longer on the schedule.', 'gatherpress' );

		return sprintf(
			'<p class="gatherpress-date-notice" role="status">%s</p>',
			esc_html( sprintf( $message, $date ) )
		) . $content;
	}

	/**
	 * List a day's times above the content, on a date-only URL for a day with several.
	 *
	 * Hooked to `the_content`. Each time links to its own date page. Only on
	 * the event the URL names, once.
	 *
	 * @since TBD
	 *
	 * @param string $content The content.
	 *
	 * @return string The content, with the list first when the page has one.
	 */
	public function add_day_times( string $content ): string {
		$first   = $this->day_dates[0] ?? null;
		$post_id = get_queried_object_id();

		if ( $this->listed || ! $first || $first->series_post_id !== $post_id || get_the_ID() !== $post_id ) {
			return $content;
		}

		$this->listed = true;

		// The plain link: on a date page `get_permalink()` carries the shown date's key.
		remove_filter( 'post_type_link', array( $this, 'link' ) );
		$base = (string) get_permalink( $post_id );
		add_filter( 'post_type_link', array( $this, 'link' ), 10, 2 );

		$time_format = (string) get_option( 'time_format' );
		$items       = '';

		foreach ( $this->day_dates as $occurrence ) {
			$start  = $occurrence->start;
			$items .= sprintf(
				'<li><a href="%s"%s>%s</a></li>',
				esc_url( self::url( $base, $occurrence->recurrence_id ) ),
				// The page shows the first time.
				$occurrence === $first ? ' aria-current="true"' : '',
				esc_html( (string) wp_date( $time_format, $start->getTimestamp(), $start->getTimezone() ) )
			);
		}

		$day = (string) wp_date(
			(string) get_option( 'date_format' ),
			$first->start->getTimestamp(),
			$first->start->getTimezone()
		);
		/* translators: %s: A date. */
		$label = sprintf( __( 'Times on %s', 'gatherpress' ), $day );

		return sprintf(
			'<nav class="gatherpress-day-times" aria-labelledby="gatherpress-day-times-label">'
				. '<p id="gatherpress-day-times-label">%1$s</p><ul>%2$s</ul></nav>',
			esc_html( $label ),
			$items
		) . $content;
	}

	/**
	 * Keep a date page out of search once its date has ended.
	 *
	 * Hooked to `wp_robots`. The page still loads, and its links are still followed.
	 *
	 * @since TBD
	 *
	 * @param array<string, bool|string> $robots The robots directives.
	 *
	 * @return array<string, bool|string> The directives, with `noindex` for a date that has ended.
	 */
	public function robots( array $robots ): array {
		$post = is_singular() ? get_queried_object() : null;
		$base = $post instanceof WP_Post && $post === $this->base;
		// The plain URL stays indexed, even showing a series' last date, since it names the series.
		$date = $post instanceof WP_Post && ! $base ? Current_Occurrence::from_post( $post ) : null;

		if ( $date && $date['datetime_end_gmt'] < current_time( 'mysql', true ) ) {
			$robots['noindex'] = true;
		}

		return $robots;
	}

	/**
	 * The local day a key names.
	 *
	 * @since TBD
	 *
	 * @param string $key A key, `Ymd` or `Ymd\THis`.
	 *
	 * @return DateTimeImmutable|null The day at midnight UTC, or null for a malformed key or time.
	 */
	protected function day_of( string $key ): ?DateTimeImmutable {
		$utc    = new DateTimeZone( 'UTC' );
		$format = 8 === strlen( $key ) ? '!Ymd' : '!Ymd\THis';
		$moment = 1 === preg_match( '/^' . self::KEY_PATTERN . '$/', $key )
			? DateTimeImmutable::createFromFormat( $format, $key, $utc )
			: false;

		// A day or time that isn't one, such as T996099, rolls over, so it doesn't read back the same.
		if ( ! $moment || $moment->format( substr( $format, 1 ) ) !== $key ) {
			return null;
		}

		return $moment->setTime( 0, 0 );
	}

	/**
	 * The event's first date on a local day.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return Occurrence|null The date, or null if the day has none.
	 */
	protected function first_on( Event $event, DateTimeImmutable $day ): ?Occurrence {
		return $this->all_on( $event, $day )[0] ?? null;
	}

	/**
	 * The event's dates on a local day, in start order.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return Occurrence[] The dates, none if the day has none.
	 */
	protected function all_on( Event $event, DateTimeImmutable $day ): array {
		// A day's local dates start within a day either side of it in UTC.
		$candidates = $event->occurrences()->starting_in( $day->modify( '-1 day' ), $day->modify( '+2 days' ) );

		$ymd = $day->format( 'Ymd' );

		return array_values(
			array_filter(
				$candidates,
				static fn( Occurrence $occurrence ): bool => $occurrence->start->format( 'Ymd' ) === $ymd
			)
		);
	}

	/**
	 * The event's first date after a local day.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return Occurrence|null The date, or null if the series has none later.
	 */
	protected function next_after( Event $event, DateTimeImmutable $day ): ?Occurrence {
		$next = null;

		foreach ( $event->rules()->all() as $rule ) {
			$late = $this->first_of( $rule, $rule->next_date( $day->modify( '+1 day' ) ), $event->post->ID ?? 0 );

			if ( $late && ( ! $next || $late->start < $next->start ) ) {
				$next = $late;
			}
		}

		return $next;
	}

	/**
	 * A rule's first occurrence on a date.
	 *
	 * @since TBD
	 *
	 * @param Rule                   $rule    The rule.
	 * @param DateTimeImmutable|null $date    The date, or null when the rule has no more.
	 * @param int                    $post_id The event post ID.
	 *
	 * @return Occurrence|null The occurrence, or null without a date.
	 */
	protected function first_of( Rule $rule, ?DateTimeImmutable $date, int $post_id ): ?Occurrence {
		if ( ! $date ) {
			return null;
		}

		// By start from the local day, so a long date before it isn't picked. Two days, as a clock change can
		// move the day's date past midnight.
		$from        = new DateTimeImmutable( $date->format( 'Y-m-d' ), $rule->timezone );
		$occurrences = $rule->starting( $from, $from->modify( '+2 days' ), $post_id, Status::STATUS_SCHEDULED, 1 );

		return $occurrences[0] ?? null;
	}

	/**
	 * Whether a local day falls within a repeating event's dates, from its first to its last.
	 *
	 * @since TBD
	 *
	 * @param Event             $event The event.
	 * @param DateTimeImmutable $day   The day, at midnight UTC.
	 *
	 * @return bool True between the first rule's start and the last rule's end, or with no end.
	 */
	protected function within_dates( Event $event, DateTimeImmutable $day ): bool {
		$rules  = $event->rules()->all();
		$starts = array_map( static fn( Rule $rule ): DateTimeImmutable => $rule->starts_on, $rules );
		$ends   = array_map( static fn( Rule $rule ): ?DateTimeImmutable => $rule->ends_on, $rules );

		// A gap between rules is still within the series, so the series' own bounds count.
		$after  = $starts && min( $starts ) <= $day;
		$before = in_array( null, $ends, true ) || ( $ends && $day <= max( $ends ) );

		return $after && $before;
	}

	/**
	 * Redirect and stop.
	 *
	 * @since TBD
	 *
	 * @param string $url    The URL.
	 * @param int    $status The HTTP status.
	 *
	 * @return void
	 */
	protected function redirect( string $url, int $status ): void {
		wp_safe_redirect( $url, $status );
		Utility::safe_exit();
	}

	/**
	 * Answer with the 404 page.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function not_found(): void {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
}
