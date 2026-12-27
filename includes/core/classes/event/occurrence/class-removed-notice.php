<?php
/**
 * The notice that a bookmarked occurrence of a repeating event is no longer on the schedule.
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
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;

/**
 * Class Removed_Notice.
 *
 * `Pages` redirects an old link to an occurrence that is gone, and names it in
 * the `Pages::REMOVED_ARG` query arg. This says so on the page it leads to, and
 * when a schedule change removed it, as `Removals` has it.
 *
 * @since TBD
 */
final class Removed_Notice {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Whether the notice has been added to this page's content.
	 *
	 * @since TBD
	 * @var bool
	 */
	protected bool $noticed = false;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Add the notice to the event's content.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'the_content', array( $this, 'add_notice' ) );
	}

	/**
	 * Say, above the content, that a bookmarked occurrence is no longer on the schedule.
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
		$key     = Utility::get_http_input( INPUT_GET, Pages::REMOVED_ARG );
		$day     = Permalink::day_of( $key );
		$post_id = get_queried_object_id();

		$is_event = post_type_supports( (string) get_post_type( $post_id ), Event::SUPPORT );

		if (
			$this->noticed || ! $day || ! $is_event || ! is_singular() || get_the_ID() !== $post_id
			|| post_password_required( $post_id )
		) {
			return $content;
		}

		$event   = new Event( $post_id );
		$left    = null !== Pages::get_instance()->left_on( $event, $day );
		$removed = $left && 8 === strlen( $key ) ? null : Removals::find( $event, $key );

		// Without a record of its removal, no notice for a day that still has an occurrence or whose occurrence moved,
		// or that the series never covered, so a crafted link can't claim it was removed.
		if ( null === $removed && ( $left || ! Pages::get_instance()->was_scheduled( $event, $key, $day ) ) ) {
			return $content;
		}

		$this->noticed = true;

		return sprintf(
			'<p class="gatherpress-occurrence-notice" role="status">%s</p>',
			esc_html( $this->text( $post_id, $key, $removed, $left ) )
		) . $content;
	}

	/**
	 * What the notice about a bookmarked occurrence says.
	 *
	 * @since TBD
	 *
	 * @param int      $post_id  The event post ID.
	 * @param string   $key      The occurrence's key.
	 * @param int|null $removed  When a schedule change removed it, or null without a record of one.
	 * @param bool     $has_time Whether to say its time, which tells it from another occurrence on its day.
	 *
	 * @return string The text.
	 */
	protected function text( int $post_id, string $key, ?int $removed, bool $has_time ): string {
		$utc    = new DateTimeZone( 'UTC' );
		$format = (string) get_option( 'date_format' );
		$moment = new DateTimeImmutable( $key, $utc );
		$date   = wp_date(
			$has_time ? $format . ' ' . (string) get_option( 'time_format' ) : $format,
			$moment->getTimestamp(),
			$utc
		);
		$shown  = Current::get_instance()->get( $post_id );
		// Only an occurrence after the removed one's day is its next. The page can show an earlier one, a series' last.
		$is_next = $shown && substr( $shown['datetime_start'], 0, 10 ) > $moment->format( 'Y-m-d' );

		if ( null === $removed ) {
			$message = $is_next
				/* translators: %s: The occurrence's date. */
				? __( '%s is no longer on the schedule. This is the next occurrence.', 'gatherpress' )
				/* translators: %s: The occurrence's date. */
				: __( '%s is no longer on the schedule.', 'gatherpress' );

			return sprintf( $message, $date );
		}

		$message = $is_next
			/* translators: 1: The occurrence's date. 2: The date the schedule changed. */
			? __( '%1$s was removed when the schedule changed on %2$s. This is the next occurrence.', 'gatherpress' )
			/* translators: 1: The occurrence's date. 2: The date the schedule changed. */
			: __( '%1$s was removed when the schedule changed on %2$s.', 'gatherpress' );

		return sprintf( $message, $date, wp_date( $format, $removed ) );
	}
}
