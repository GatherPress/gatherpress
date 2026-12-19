<?php
/**
 * Fills free spots from the waiting list when an event or one of its dates is saved.
 *
 * @package GatherPress\Core\Rsvp
 * @since TBD
 */

namespace GatherPress\Core\Rsvp;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Date_Editor;
use GatherPress\Core\Event\Date_Overrides;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Post;

/**
 * Class Waiting_List.
 *
 * Decides when free spots are filled and for which dates, and tries again
 * when the event's RSVP lock is busy. `Rsvp::check_waiting_list()` moves the
 * RSVPs themselves.
 *
 * @since TBD
 */
final class Waiting_List {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The scheduled action that processes an event's or a date's waiting list, when a save couldn't.
	 *
	 * @since TBD
	 * @var string
	 */
	public const RETRY_ACTION = 'gatherpress_process_waiting_list';

	/**
	 * How many times a busy waiting list is tried again, so a site whose database refuses locks doesn't retry forever.
	 *
	 * @since TBD
	 * @var int
	 */
	private const MAX_RETRIES = 5;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the saves that can free spots, and the retry.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'wp_after_insert_post', array( $this, 'process' ) );
		add_action( 'wp_after_insert_post', array( $this, 'process_on_publish' ), 10, 4 );
		add_action( self::RETRY_ACTION, array( $this, 'process' ), 10, 3 );
	}

	/**
	 * Fill the free spots of an event, or of one of its dates, from the waiting list.
	 *
	 * Hooked to `wp_after_insert_post`, so an event's save processes every
	 * date with RSVPs, with the capacity the save leaves. When another
	 * request holds the event's RSVP lock, this runs again a minute later,
	 * through `RETRY_ACTION`, up to `MAX_RETRIES` times.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param string|null $recurrence_id Optional. The recurrence ID of the only date to process.
	 * @param int         $retries       Optional. How many times this has been tried again.
	 *
	 * @return void
	 */
	public function process( int $post_id, ?string $recurrence_id = null, int $retries = 0 ): void {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT ) ) {
			return;
		}

		$is_busy   = false;
		$when_busy = static function () use ( &$is_busy ): int {
			$is_busy = true;

			return 0;
		};

		foreach ( $this->dates_to_process( $post_id, $recurrence_id ) as $date ) {
			( new Rsvp( $post_id, $date ) )->check_waiting_list( $when_busy );

			// The dates share the event's lock, so the rest would wait for it too. The next try processes them.
			if ( $is_busy ) {
				break;
			}
		}

		if ( $is_busy && $retries < self::MAX_RETRIES ) {
			wp_schedule_single_event(
				time() + MINUTE_IN_SECONDS,
				self::RETRY_ACTION,
				array( $post_id, $recurrence_id, $retries + 1 )
			);
		}
	}

	/**
	 * Fill a date's free spots from its waiting list once its override is published.
	 *
	 * Hooked to `wp_after_insert_post`, which a REST save fires after it
	 * writes the meta, so the fill reads the capacity the save leaves. A
	 * draft's capacity isn't shown, so the write that saved it filled
	 * nothing, and the editor's Publish sends no capacity it left unchanged.
	 * Only an existing override that changes to the published status,
	 * `inherit`, fills. A new override, or one moved with its date by
	 * `Date_Overrides::carry()`, changes no capacity the date shows, and
	 * switching to a draft moves no one down.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int          $post_id     The post ID.
	 * @param WP_Post      $post        The post, as saved.
	 * @param bool         $update      Whether an existing post was updated.
	 * @param WP_Post|null $post_before The post before the save, or null for a new one.
	 *
	 * @return void
	 */
	public function process_on_publish( int $post_id, WP_Post $post, bool $update, ?WP_Post $post_before ): void {
		$is_published = $post_before
			&& Date_Overrides::STATUS !== $post_before->post_status
			&& Date_Overrides::STATUS === $post->post_status;
		$series       = $is_published ? Date_Editor::series_of( $post ) : null;

		if ( ! $series ) {
			return;
		}

		// The slug is the recurrence ID in lowercase.
		$this->process( $series->ID, strtoupper( $post->post_name ) );
	}

	/**
	 * The dates whose waiting lists may fill their free spots.
	 *
	 * A date that has ended, or that the schedule no longer has, keeps its waiting list.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param string|null $recurrence_id The recurrence ID of the only date to check, or null for every date with RSVPs.
	 *
	 * @return array<string|null> The recurrence IDs, or only null for an event whose RSVPs aren't kept per date.
	 */
	private function dates_to_process( int $post_id, ?string $recurrence_id ): array {
		$dates = null === $recurrence_id
			? Occurrence_Link::get_instance()->dates_with_rsvps( $post_id )
			: array( $recurrence_id );

		if ( ! $dates ) {
			return array( null );
		}

		$occurrences = ( new Event( $post_id ) )->occurrences();
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		$is_open = static function ( string $date ) use ( $occurrences, $now ): bool {
			$occurrence = $occurrences->find( $date );

			return $occurrence && $occurrence->end > $now;
		};

		return array_values( array_filter( $dates, $is_open ) );
	}
}
