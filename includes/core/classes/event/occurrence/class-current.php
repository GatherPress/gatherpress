<?php
/**
 * The occurrence each event in a loop stands for.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Traits\Singleton;
use WeakMap;
use WP_Post;
use WP_Query;

/**
 * Class Current.
 *
 * A query that joins the occurrence index returns a repeating event once per
 * occurrence, each row carrying its occurrence. While the loop's global `$post` is that
 * row, the event reads that occurrence instead of its saved one, so the Event
 * Date and Add to Calendar blocks show the row's occurrence. Outside such a loop,
 * an event reads its saved dates as before.
 *
 * Reading the global `$post` means WordPress decides which row is current.
 * A nested loop's `wp_reset_postdata()` puts back the main query's post,
 * not the outer row, so the row of each loop still running is kept too,
 * until its loop ends or its query is gone, and a loop that stops early
 * leaves nothing behind once its query is. The calendar, which renders
 * its entries from plain posts, sets each entry's occurrence directly instead.
 *
 * @since TBD
 */
final class Current {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The date fields each row carries, named as `Event::get_datetime()` names them, plus the recurrence ID.
	 *
	 * @since TBD
	 * @var string[]
	 */
	const FIELDS = array(
		'recurrence_id',
		'datetime_start',
		'datetime_start_gmt',
		'datetime_end',
		'datetime_end_gmt',
		'timezone',
	);

	/**
	 * Prefix of the post properties a joined row's date fields arrive in.
	 *
	 * @since TBD
	 * @var string
	 */
	const PROPERTY_PREFIX = 'gatherpress_occurrence_';

	/**
	 * Occurrences set directly, such as by the calendar, by post ID.
	 *
	 * @since TBD
	 * @var array<int, array<string, string>>
	 */
	protected array $current = array();

	/**
	 * The row each running loop is on, by query, for a row a nested loop has reset the global post away from.
	 *
	 * @since TBD
	 * @var WeakMap<WP_Query, WP_Post>
	 */
	protected WeakMap $rows;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->rows = new WeakMap();
		$this->setup_hooks();
	}

	/**
	 * Register the hooks that follow each loop's row.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'the_post', array( $this, 'track_row' ), 10, 2 );
		add_action( 'loop_end', array( $this, 'untrack' ) );
	}

	/**
	 * Note the row a loop moved to, if it carries an occurrence.
	 *
	 * Hooked to `the_post`, which `setup_postdata()` also fires for a post
	 * that isn't the query's own, so only the query's current post counts.
	 *
	 * @since TBD
	 *
	 * @param WP_Post  $post  The post set up.
	 * @param WP_Query $query The query.
	 *
	 * @return void
	 */
	public function track_row( WP_Post $post, WP_Query $query ): void {
		if ( $query->post === $post && null !== self::from_post( $post ) ) {
			$this->rows[ $query ] = $post;
		} else {
			unset( $this->rows[ $query ] );
		}
	}

	/**
	 * Forget a loop's row once the loop ends.
	 *
	 * Hooked to `loop_end`.
	 *
	 * @since TBD
	 *
	 * @param WP_Query $query The query.
	 *
	 * @return void
	 */
	public function untrack( WP_Query $query ): void {
		unset( $this->rows[ $query ] );
	}

	/**
	 * Set an event's current occurrence while something renders it outside a loop.
	 *
	 * Clear it with `clear()` once done.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id    The event's post ID.
	 * @param array<string, string> $occurrence The occurrence, keyed by `FIELDS`.
	 *
	 * @return void
	 */
	public function set( int $post_id, array $occurrence ): void {
		$this->current[ $post_id ] = $occurrence;
	}

	/**
	 * Set or clear an event's current occurrence, returning the one set before.
	 *
	 * For something that renders an event inside something else that may
	 * have set its occurrence, such as a calendar inside an entry template: put the
	 * returned occurrence back afterwards with another call. An empty array sets
	 * the saved dates, even while a loop over the event's occurrences is running.
	 *
	 * @since TBD
	 *
	 * @param int                        $post_id    The event's post ID.
	 * @param array<string, string>|null $occurrence The occurrence, keyed by `FIELDS`, an empty array for the saved
	 *                                               occurrences, or null to clear it.
	 *
	 * @return array<string, string>|null The occurrence set before, or null if none was.
	 */
	public function replace( int $post_id, ?array $occurrence ): ?array {
		$previous = $this->current[ $post_id ] ?? null;

		if ( null === $occurrence ) {
			unset( $this->current[ $post_id ] );
		} else {
			$this->current[ $post_id ] = $occurrence;
		}

		return $previous;
	}

	/**
	 * Run a callback while an event's current occurrence is the given one, then put back what was set before.
	 *
	 * For something that reads an event outside a loop but should show one
	 * of its occurrences, such as an upcoming list showing a series' next occurrence.
	 *
	 * @since TBD
	 *
	 * @param int             $post_id    The event's post ID.
	 * @param Occurrence|null $occurrence The occurrence, or null to run the callback as it is.
	 * @param callable        $callback   The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	public function with( int $post_id, ?Occurrence $occurrence, callable $callback ): mixed {
		return $this->with_fields(
			$post_id,
			$occurrence ? self::from_occurrence( $occurrence ) : null,
			$callback
		);
	}

	/**
	 * Run a callback while an event's current occurrence is the given fields, then put back what was set before.
	 *
	 * Like `with()`, for something that has a loop's row, whose fields
	 * `from_post()` gives, or that reads the event itself whichever
	 * occurrence is being shown.
	 *
	 * @since TBD
	 *
	 * @param int                        $post_id    The event's post ID.
	 * @param array<string, string>|null $occurrence The occurrence, keyed by `FIELDS`, an empty array for the event
	 *                                               itself, or null to run the callback as it is.
	 * @param callable                   $callback   The callback.
	 *
	 * @return mixed What the callback returns.
	 */
	public function with_fields( int $post_id, ?array $occurrence, callable $callback ): mixed {
		if ( null === $occurrence ) {
			return $callback();
		}

		$previous = $this->replace( $post_id, $occurrence );

		try {
			return $callback();
		} finally {
			$this->replace( $post_id, $previous );
		}
	}

	/**
	 * Clear an event's current occurrence.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return void
	 */
	public function clear( int $post_id ): void {
		unset( $this->current[ $post_id ] );
	}

	/**
	 * An event's current occurrence: one set directly, the loop row's when the global post is that event,
	 * or else the row a running loop is on for it.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return array<string, string>|null The occurrence, keyed by `FIELDS`, or null to read the saved dates.
	 */
	public function get( int $post_id ): ?array {
		// An empty occurrence set directly is the saved dates, so no loop row shows through.
		if ( array_key_exists( $post_id, $this->current ) ) {
			return array() === $this->current[ $post_id ] ? null : $this->current[ $post_id ];
		}

		$post = $GLOBALS['post'] ?? null;
		$row  = null;

		if ( $post instanceof WP_Post && $post_id === $post->ID && null !== self::from_post( $post ) ) {
			$row = $post;
		} else {
			// After a nested loop resets the global post, which may be this event without an occurrence, as on its own
			// page: the innermost running loop's row, since loops start in order.
			foreach ( $this->rows as $tracked ) {
				$row = $post_id === $tracked->ID ? $tracked : $row;
			}
		}

		return $row ? self::from_post( $row ) : null;
	}

	/**
	 * The occurrence a joined row carries.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post The row's post.
	 *
	 * @return array<string, string>|null The occurrence, keyed by `FIELDS`, or null if the row has none.
	 */
	public static function from_post( WP_Post $post ): ?array {
		$occurrence = array();

		foreach ( self::FIELDS as $field ) {
			$value = $post->{self::PROPERTY_PREFIX . $field} ?? null;

			if ( ! is_string( $value ) || '' === $value ) {
				return null;
			}

			$occurrence[ $field ] = $value;
		}

		return $occurrence;
	}

	/**
	 * An occurrence, keyed by `FIELDS`, to set as an event's current occurrence.
	 *
	 * @since TBD
	 *
	 * @param Occurrence $occurrence The occurrence.
	 *
	 * @return array<string, string> The occurrence.
	 */
	public static function from_occurrence( Occurrence $occurrence ): array {
		$utc = new DateTimeZone( 'UTC' );

		return array(
			'recurrence_id'      => $occurrence->recurrence_id,
			'datetime_start'     => $occurrence->start->format( Event::DATETIME_FORMAT ),
			'datetime_start_gmt' => $occurrence->start->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
			'datetime_end'       => $occurrence->end->format( Event::DATETIME_FORMAT ),
			'datetime_end_gmt'   => $occurrence->end->setTimezone( $utc )->format( Event::DATETIME_FORMAT ),
			'timezone'           => $occurrence->start->getTimezone()->getName(),
		);
	}

	/**
	 * Whether a recurrence ID is an all-day occurrence's, which it is when it has no time.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The occurrence's recurrence ID, `Ymd` or `Ymd\THis`.
	 *
	 * @return bool True for `Ymd`.
	 */
	public static function is_all_day_recurrence_id( string $recurrence_id ): bool {
		return 8 === strlen( $recurrence_id );
	}

	/**
	 * An event's current occurrence in the shape `Event::get_datetime()` returns.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $post The event's post.
	 *
	 * @return array{datetime_start: string, datetime_start_gmt: string, datetime_end: string,
	 *     datetime_end_gmt: string, timezone: string}|null The occurrence, or null to read the saved dates.
	 */
	public function get_datetime( ?WP_Post $post ): ?array {
		$occurrence = $post ? $this->get( $post->ID ) : null;

		if ( null === $occurrence ) {
			return null;
		}

		return array(
			'datetime_start'     => $occurrence['datetime_start'],
			'datetime_start_gmt' => $occurrence['datetime_start_gmt'],
			'datetime_end'       => $occurrence['datetime_end'],
			'datetime_end_gmt'   => $occurrence['datetime_end_gmt'],
			/** This filter is documented in includes/core/classes/event/class-event.php */
			'timezone'           => (string) apply_filters( 'gatherpress_timezone', $occurrence['timezone'] ),
		);
	}

	/**
	 * Whether an event's current occurrence is all day, which its recurrence ID shows.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $post The event's post.
	 *
	 * @return bool|null True for a recurrence ID without a time, `Ymd`, or null when there is no current occurrence.
	 */
	public function is_all_day( ?WP_Post $post ): ?bool {
		$occurrence = $post ? $this->get( $post->ID ) : null;

		return null === $occurrence ? null : self::is_all_day_recurrence_id( $occurrence['recurrence_id'] );
	}

	/**
	 * The select list of an occurrence's fields from a table of occurrences, named as this class reads them.
	 *
	 * @since TBD
	 *
	 * @param string $table The table or alias holding the occurrence.
	 *
	 * @return string The columns.
	 */
	public static function select_columns( string $table ): string {
		return implode(
			', ',
			array_map(
				static fn( string $field ): string => sprintf(
					'%1$s.%2$s AS %3$s%2$s',
					$table,
					$field,
					self::PROPERTY_PREFIX
				),
				self::FIELDS
			)
		);
	}
}
