<?php
/**
 * Embeds the occurrence of a repeating event whose URL was pasted.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use WP_HTML_Tag_Processor;
use WP_Post;

/**
 * Class Embed.
 *
 * WordPress turns an embedded URL into a post ID, then builds the embed's
 * link, frame and title from the post alone, which for a repeating event
 * loses the occurrence. So the event shows the URL's occurrence while that's built, for
 * another site's request and for an embed on this site alike. The frame's title
 * names the occurrence's date, so the frames of two occurrences don't share one.
 *
 * @since TBD
 */
final class Embed {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The embeds being built, with the occurrence each event showed before. The last one was started inside the others.
	 *
	 * @since TBD
	 *
	 * @var list<array{post_id: int, previous: array<string, mixed>|null}>
	 */
	protected array $building = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the hooks at the start and end of building an embed.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// Last, so it's for the post other callbacks settled on.
		add_filter( 'oembed_request_post_id', array( $this, 'show_occurrence' ), PHP_INT_MAX, 2 );
		// Last, so the occurrence is still shown to every callback that adds to the response.
		add_filter( 'oembed_response_data', array( $this, 'restore' ), PHP_INT_MAX, 2 );
		add_filter( 'embed_html', array( $this, 'name_date' ), 10, 2 );
		add_filter( 'embed_oembed_html', array( $this, 'refresh_title' ), 10, 2 );
	}

	/**
	 * Show the occurrence an embedded URL names while its embed is built.
	 *
	 * Hooked to `oembed_request_post_id`. An occurrence the event no longer has
	 * shows the one its page redirects to. The event's plain URL shows no
	 * occurrence, whatever the page embedding it does, so its link stays plain and
	 * goes to the next occurrence. A password-protected event's stays plain too,
	 * so the embed doesn't reveal its schedule.
	 *
	 * @since TBD
	 *
	 * @param mixed $post_id The post ID, or 0 for none.
	 * @param mixed $url     The embedded URL.
	 *
	 * @return mixed The post ID, or 0 for an occurrence that has no page.
	 */
	public function show_occurrence( mixed $post_id, mixed $url ): mixed {
		// A callback adding to an embed can build another inside it. Otherwise, any still listed never finished.
		while ( $this->building && ! doing_filter( 'oembed_response_data' ) ) {
			$this->end();
		}

		$post = $post_id ? get_post( (int) $post_id ) : null;

		// Core builds nothing for a post that isn't viewable or embeddable, so the occurrence would never be put back.
		if (
			! $post
			|| ! is_string( $url )
			|| '' !== $post->post_password
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
			|| ! get_post_meta( $post->ID, Rules::META_KEY, false )
			|| ! is_post_publicly_viewable( $post )
			|| ! is_post_embeddable( $post )
		) {
			return $post_id;
		}

		$key        = Pages::key_in( $url, $post );
		$occurrence = '' === $key ? null : Pages::get_instance()->leads_to( new Event( $post->ID ), $key );

		if ( '' !== $key && ! $occurrence ) {
			return 0;
		}

		$this->building[] = array(
			'post_id'  => $post->ID,
			'previous' => Current::get_instance()->replace(
				$post->ID,
				$occurrence ? Current::from_occurrence( $occurrence ) : array()
			),
		);

		return $post_id;
	}

	/**
	 * Put back the occurrence the event showed, once its embed is built.
	 *
	 * Hooked to `oembed_response_data`.
	 *
	 * @since TBD
	 *
	 * @param mixed   $data The response data.
	 * @param WP_Post $post The embedded post.
	 *
	 * @return mixed The data, unchanged.
	 */
	public function restore( mixed $data, WP_Post $post ): mixed {
		$ended = $this->is_building( $post->ID ) ? null : $post->ID;

		// Its own, after any built inside it that never finished.
		while ( $ended !== $post->ID ) {
			$ended = $this->end();
		}

		return $data;
	}

	/**
	 * Name the date of the occurrence an embed shows in its frame's title.
	 *
	 * Hooked to `embed_html`, which the code to copy from an embed's sharing dialog
	 * goes through too. The frame's URL says which occurrence it shows. The event's
	 * plain URL names none, since the one it shows changes, so its title stays. So
	 * does a password-protected event's, which would reveal its schedule.
	 *
	 * @since TBD
	 *
	 * @param mixed   $html The embed's HTML.
	 * @param WP_Post $post The embedded post.
	 *
	 * @return mixed The HTML, with the date in the frame's title when its URL names an occurrence.
	 */
	public function name_date( mixed $html, WP_Post $post ): mixed {
		if (
			! is_string( $html )
			|| '' !== $post->post_password
			|| ! post_type_supports( $post->post_type, Event::SUPPORT )
		) {
			return $html;
		}

		$tags       = new WP_HTML_Tag_Processor( $html );
		$url        = $tags->next_tag( array( 'tag_name' => 'iframe' ) ) ? $tags->get_attribute( 'src' ) : null;
		$key        = is_string( $url ) ? Pages::key_in( $url, $post ) : '';
		$event      = new Event( $post->ID );
		$occurrence = '' === $key ? null : Pages::get_instance()->leads_to( $event, $key );
		$date       = $occurrence ? $this->date_of( $event, $occurrence ) : '';

		if ( '' === $date ) {
			return $html;
		}

		$title = sprintf(
			/* translators: 1: Event title, 2: The occurrence's date, 3: Site name. */
			__( '&#8220;%1$s, %2$s&#8221; &#8212; %3$s', 'gatherpress' ),
			// The occurrence's own title, which isn't shown yet when the embed comes from the cache.
			Current::get_instance()->with( $post->ID, $occurrence, static fn(): string => get_the_title( $post ) ),
			$date,
			get_bloginfo( 'name' )
		);

		// Titles come with HTML entities, and the tag processor encodes the text it is given.
		$tags->set_attribute( 'title', html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return $tags->get_updated_html();
	}

	/**
	 * Name the date an occurrence has now in the title of an embed's frame that WordPress kept.
	 *
	 * Hooked to `embed_oembed_html`. WordPress reuses the embeds in a post until the
	 * post is saved, while an occurrence can move, or another can move to its day.
	 *
	 * @since TBD
	 *
	 * @param mixed $html The embed's HTML.
	 * @param mixed $url  The embedded URL.
	 *
	 * @return mixed The HTML, with the title brought up to date for an occurrence of an event on this site.
	 */
	public function refresh_title( mixed $html, mixed $url ): mixed {
		// Finding the post takes a query, so only for a URL that can name an occurrence.
		$post_id = is_string( $url ) && 1 === preg_match( '/' . Pages::KEY_PATTERN . '/i', $url )
			? url_to_postid( $url )
			: 0;
		$post    = $post_id ? get_post( $post_id ) : null;

		return $post && is_post_publicly_viewable( $post ) ? $this->name_date( $html, $post ) : $html;
	}

	/**
	 * An occurrence's date, with its time when the event has another occurrence that day.
	 *
	 * In the event's timezone and the site's formats, not those the viewer set, as
	 * `Occurrence::label()` has them: WordPress keeps an embed and shows it to everyone.
	 *
	 * @since TBD
	 *
	 * @param Event      $event      The event.
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return string The date, such as "January 8, 2027" or "January 8, 2027 7:00 pm", or empty when the format is.
	 */
	protected function date_of( Event $event, Occurrence $occurrence ): string {
		$settings = Settings::get_instance();
		$day      = $occurrence->start->setTime( 0, 0 );
		/** This filter is documented in includes/core/classes/event/class-event.php */
		$format = (string) apply_filters( 'gatherpress_date_format', $settings->get( 'date_format' ) );

		if (
			! $occurrence->is_all_day
			&& count( $event->occurrences()->starting_in( $day, $day->modify( '+1 day' ) ) ) > 1
		) {
			/** This filter is documented in includes/core/classes/event/class-event.php */
			$format .= ' ' . (string) apply_filters( 'gatherpress_time_format', $settings->get( 'time_format' ) );
		}

		$start = $occurrence->start;

		return trim( (string) wp_date( $format, $start->getTimestamp(), $start->getTimezone() ) );
	}

	/**
	 * Whether an event's embed is being built.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return bool True while its embed is built.
	 */
	public function is_building( int $post_id ): bool {
		return in_array( $post_id, array_column( $this->building, 'post_id' ), true );
	}

	/**
	 * Put back the occurrence of the event whose embed was started last.
	 *
	 * @since TBD
	 *
	 * @return int The event's post ID, or 0 when no embed is being built.
	 */
	protected function end(): int {
		$last = array_pop( $this->building );

		if ( $last ) {
			Current::get_instance()->replace( $last['post_id'], $last['previous'] );
		}

		return $last['post_id'] ?? 0;
	}
}
