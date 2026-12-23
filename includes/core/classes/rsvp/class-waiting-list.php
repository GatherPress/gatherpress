<?php
/**
 * Fills free spots from the waiting list when an event or one of its occurrences is saved.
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
use GatherPress\Core\Event\Occurrence\Editor as Occurrence_Editor;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Traits\Singleton;
use WP_Post;
use WP_Term;

/**
 * Class Waiting_List.
 *
 * Decides when free spots are filled and for which occurrences, and tries again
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
	 * The scheduled action that processes an event's or an occurrence's waiting list, when a save couldn't.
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
	 * The statuses of an event whose waiting list fills: those that take RSVPs.
	 *
	 * @since TBD
	 * @var string[]
	 */
	private const OPEN_STATUSES = array( 'publish', 'private' );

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
		add_action( 'set_object_terms', array( $this, 'process_on_restore' ), 10, 6 );
		add_action( self::RETRY_ACTION, array( $this, 'process' ), 10, 3 );
	}

	/**
	 * Fill the free spots of an event, or of one of its occurrences, from the waiting list.
	 *
	 * Only a published or private event that hasn't ended fills its waiting list.
	 * Hooked to `wp_after_insert_post`, so an event's save processes every
	 * occurrence with RSVPs, with the capacity the save leaves. When another
	 * request holds the event's RSVP lock, this runs again a minute later,
	 * through `RETRY_ACTION`, up to `MAX_RETRIES` times.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param string|null $recurrence_id Optional. The recurrence ID of the only occurrence to process.
	 * @param int         $retries       Optional. How many times this has been tried again.
	 *
	 * @return void
	 */
	public function process( int $post_id, ?string $recurrence_id = null, int $retries = 0 ): void {
		if ( ! $this->has_open_status( $post_id ) ) {
			return;
		}

		$is_busy   = false;
		$when_busy = static function () use ( &$is_busy ): int {
			$is_busy = true;

			return 0;
		};

		foreach ( $this->occurrences_to_process( $post_id, $recurrence_id ) as $occurrence ) {
			( new Rsvp( $post_id, $occurrence ) )->check_waiting_list( $when_busy );

			// The occurrences share the event's lock, so the rest would wait for it too. The next try processes them.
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
	 * Whether an event, or one of its occurrences, fills its free spots from the waiting list.
	 *
	 * The rule `process()` follows, for an RSVP that frees a spot.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param string|null $recurrence_id Optional. The recurrence ID of the occurrence to check.
	 *
	 * @return bool True for a published or private event, on an occurrence that hasn't ended and isn't canceled.
	 */
	public function can_fill( int $post_id, ?string $recurrence_id = null ): bool {
		return $this->has_open_status( $post_id ) && array() !== $this->occurrences_to_process(
			$post_id,
			$recurrence_id
		);
	}

	/**
	 * Whether an event's post type and status let it take RSVPs.
	 *
	 * Not whether its occurrence has ended, or whether its RSVPs have opened.
	 * A draft, scheduled or trashed event takes none, so publishing it fills
	 * its waiting list instead.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event's post ID.
	 *
	 * @return bool True when it does.
	 */
	public function has_open_status( int $post_id ): bool {
		return post_type_supports( (string) get_post_type( $post_id ), Rsvp::SUPPORT )
			&& in_array( get_post_status( $post_id ), self::OPEN_STATUSES, true );
	}

	/**
	 * Fill an occurrence's free spots from its waiting list once its override is published.
	 *
	 * Hooked to `wp_after_insert_post`, which a REST save fires after it
	 * writes the meta, so the fill reads the capacity the save leaves. A
	 * draft's capacity isn't shown, so the write that saved it filled
	 * nothing, and the editor's Publish sends no capacity it left unchanged.
	 * Only an existing override that changes to the published status,
	 * `inherit`, fills. A new override, or one moved with its occurrence by
	 * `Occurrence_Overrides::carry()`, changes no capacity the occurrence shows, and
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
			&& Occurrence_Overrides::STATUS !== $post_before->post_status
			&& Occurrence_Overrides::STATUS === $post->post_status;
		$series       = $is_published ? Occurrence_Editor::series_of( $post ) : null;

		if ( ! $series ) {
			return;
		}

		// The slug is the recurrence ID in lowercase.
		$this->process( $series->ID, strtoupper( $post->post_name ) );
	}

	/**
	 * Fill the free spots of an event or an occurrence from its waiting list once it's no longer canceled.
	 *
	 * Hooked to `set_object_terms`. Nothing fills while it's canceled, so
	 * spots freed in the meantime are filled here.
	 *
	 * @since TBD
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @param int               $object_id  The event's or the override's post ID.
	 * @param array<int|string> $terms      The terms as they were passed.
	 * @param array<int|string> $tt_ids     The term taxonomy IDs now set.
	 * @param string            $taxonomy   The taxonomy.
	 * @param bool              $append     Whether the terms were added to the ones already set.
	 * @param array<int|string> $old_tt_ids The term taxonomy IDs set before.
	 *
	 * @return void
	 */
	public function process_on_restore(
		int $object_id,
		array $terms,
		array $tt_ids,
		string $taxonomy,
		bool $append,
		array $old_tt_ids
	): void {
		$removed  = array_diff( array_map( 'intval', $old_tt_ids ), array_map( 'intval', $tt_ids ) );
		$canceled = Event::TAXONOMY_STATUS === $taxonomy && $removed
			? get_term_by( 'slug', Event_Status::STATUS_CANCELED, $taxonomy )
			: false;

		if ( ! $canceled instanceof WP_Term || ! in_array( $canceled->term_taxonomy_id, $removed, true ) ) {
			return;
		}

		$post   = get_post( $object_id );
		$series = Occurrence_Editor::series_of( $post );

		if ( ! $post || ! $series ) {
			$this->process( $object_id );
		} elseif ( Occurrence_Overrides::STATUS === $post->post_status ) {
			// The slug is the recurrence ID in lowercase.
			$this->process( $series->ID, strtoupper( $post->post_name ) );
		}
	}

	/**
	 * The occurrences whose waiting lists may fill their free spots.
	 *
	 * An occurrence that has ended or is canceled, or that the schedule no longer
	 * has, keeps its waiting list, as does an event that doesn't repeat.
	 *
	 * @since TBD
	 *
	 * @param int         $post_id       The event's post ID.
	 * @param string|null $recurrence_id The recurrence ID of the only occurrence to check, or null for every occurrence
	 *                                   with RSVPs.
	 *
	 * @return array<string|null> The recurrence IDs, or null for an event whose RSVPs aren't kept per occurrence.
	 */
	private function occurrences_to_process( int $post_id, ?string $recurrence_id ): array {
		$recurrence_ids = null === $recurrence_id
			? Occurrence_Link::get_instance()->occurrences_with_rsvps( $post_id )
			: array( $recurrence_id );

		$occurrences = ( new Event( $post_id ) )->occurrences();
		$now         = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		if ( ! $recurrence_ids ) {
			$occurrence = $occurrences->primary();

			// An event without an occurrence can't have ended.
			return null === $occurrence || ( $occurrence->end > $now && ! $occurrence->is_canceled() )
				? array( null )
				: array();
		}

		$is_open = static function ( string $id ) use ( $occurrences, $now ): bool {
			$occurrence = $occurrences->find( $id );

			return $occurrence && $occurrence->end > $now && ! $occurrence->is_canceled();
		};

		return array_values( array_filter( $recurrence_ids, $is_open ) );
	}
}
