<?php
/**
 * The titles a repeating event had before, which its past occurrences keep.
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
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Event\Rest_Api;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Validate;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Titles.
 *
 * Renaming a repeating event doesn't rename its past, as a schedule change
 * doesn't move it. The post has the new title, and the old one is kept in the
 * event's meta with the moment it was replaced, so an occurrence that had ended
 * by then still shows it. Nothing is stored for each occurrence. An organizer
 * who meant to rename the past too, such as after a typo, removes the title the
 * last rename left.
 *
 * @since TBD
 *
 * @phpstan-import-type RouteDefinition from Rest_Api
 * @phpstan-type Earlier_Title array{title: string, until: string}
 */
final class Titles {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The post meta holding an event's earlier titles, one row for each, the oldest first.
	 *
	 * Each has the `title` as the post had it, and `until`, when it was
	 * replaced, in GMT. Without a leading underscore, so writing it also
	 * refreshes the calendar feeds.
	 *
	 * @since TBD
	 * @var string
	 */
	const META_KEY = 'gatherpress_earlier_title';

	/**
	 * REST field on an event with the title its last rename left on past occurrences, and when.
	 *
	 * @since TBD
	 * @var string
	 */
	const REST_FIELD = 'gatherpress_kept_title';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register what notes a rename, and the field that tells the editor about it.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'post_updated', array( $this, 'record' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_rest_field' ) );
	}

	/**
	 * Keep a repeating event's title for its past occurrences when it is renamed.
	 *
	 * Hooked to `post_updated`, so it covers every save, such as Quick Edit or
	 * WP-CLI. A title no occurrence ended under isn't kept, so several renames
	 * in a row keep only the first, and taking a rename back leaves nothing.
	 * Nor is one once every occurrence has ended, since a rename can then only
	 * be meant for them, and the event shows its last one.
	 *
	 * @since TBD
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $after   The post as saved.
	 * @param WP_Post $before  The post before the save.
	 *
	 * @return void
	 */
	public function record( int $post_id, WP_Post $after, WP_Post $before ): void {
		if (
			$before->post_title === $after->post_title
			|| ! post_type_supports( $after->post_type, Event::SUPPORT )
			|| ! in_array( $before->post_status, Rules::PUBLISHED_STATUSES, true )
		) {
			return;
		}

		$now    = new DateTimeImmutable( '@' . time() );
		$latest = self::latest( $post_id );

		if ( self::has_ended_since( $post_id, $latest['until'] ?? '', $now ) ) {
			$primary = ( new Event( $post_id ) )->occurrences()->primary();

			// An event without a title has none to keep.
			if ( '' !== $before->post_title && $primary && $primary->end >= $now ) {
				add_post_meta(
					$post_id,
					self::META_KEY,
					wp_slash(
						array(
							'title' => $before->post_title,
							'until' => $now->format( Event::DATETIME_FORMAT ),
						)
					)
				);
			}
		} elseif ( $latest && $latest['title'] === $after->post_title ) {
			self::remove( $post_id, $latest );
		}
	}

	/**
	 * The title an event had when an occurrence ended, if it was renamed since.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event post ID.
	 * @param string $end_gmt When the occurrence ends, as `Y-m-d H:i:s` in GMT.
	 *
	 * @return string The title as the post had it, or an empty string when the occurrence has the event's.
	 */
	public static function at( int $post_id, string $end_gmt ): string {
		foreach ( self::all( $post_id ) as $earlier ) {
			if ( $end_gmt < $earlier['until'] ) {
				return $earlier['title'];
			}
		}

		return '';
	}

	/**
	 * The event an override belongs to as its occurrence follows it, with the title it had when the occurrence ended.
	 *
	 * @since TBD
	 *
	 * @param WP_Post|null $override The override, if any.
	 *
	 * @return WP_Post|null The event, a copy of it with the earlier title, or null when the post isn't an override or
	 *                      has no event.
	 */
	public static function series_of( ?WP_Post $override ): ?WP_Post {
		$series     = Editor::series_of( $override );
		$occurrence = $series && self::all( $series->ID ) ? Occurrences::of_override( $override ) : null;
		$title      = $occurrence
			? self::at( $occurrence->series_post_id, Current::from_occurrence( $occurrence )['datetime_end_gmt'] )
			: '';

		if ( $series && '' !== $title ) {
			$series             = clone $series;
			$series->post_title = $title;
		}

		return $series;
	}

	/**
	 * The title an event's last rename left on its past occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, string>|null The title, or null when an occurrence has ended since, or no rename left one.
	 * @phpstan-return Earlier_Title|null
	 */
	public static function kept( int $post_id ): ?array {
		$latest = self::latest( $post_id );

		return $latest && ! self::has_ended_since( $post_id, $latest['until'], new DateTimeImmutable( '@' . time() ) )
			? $latest
			: null;
	}

	/**
	 * Add the kept title to every event post type's REST response, for the editor's notice.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_rest_field(): void {
		foreach ( get_post_types_by_support( Event::SUPPORT ) as $post_type ) {
			register_rest_field(
				$post_type,
				self::REST_FIELD,
				array(
					'get_callback' => array( $this, 'get_value' ),
					'schema'       => array(
						'description' => __(
							'The title the last rename of a repeating event left on its past occurrences.',
							'gatherpress'
						),
						'type'        => array( 'object', 'null' ),
						'context'     => array( 'edit' ),
						'readonly'    => true,
						'properties'  => array(
							'title' => array( 'type' => 'string' ),
							'until' => array( 'type' => 'string' ),
						),
					),
				)
			);
		}
	}

	/**
	 * The REST field's value, for someone who can edit the event.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The post's REST data.
	 *
	 * @return array<string, string>|null The title and when it was replaced, or null without one.
	 * @phpstan-return Earlier_Title|null
	 */
	public function get_value( array $data ): ?array {
		$post_id = (int) ( $data['id'] ?? 0 );

		return current_user_can( Event::edit_capability(), $post_id ) ? self::kept( $post_id ) : null;
	}

	/**
	 * Define the REST route that gives past occurrences the event's title too.
	 *
	 * @since TBD
	 *
	 * @return RouteDefinition The REST route configuration.
	 */
	public function route(): array {
		return array(
			'route' => 'rename-past-occurrences',
			'args'  => array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rename_past' ),
				'permission_callback' => static fn( WP_REST_Request $request ): bool => current_user_can(
					Event::edit_capability(),
					(int) $request['post_id']
				),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'validate_callback' => array( Validate::class, 'event_post_id' ),
					),
					'title'   => array(
						'description' => __( 'The title the past occurrences have now.', 'gatherpress' ),
						'required'    => true,
						'type'        => 'string',
					),
					'until'   => array(
						'description' => __( 'When that title was replaced, in GMT.', 'gatherpress' ),
						'required'    => true,
						'type'        => 'string',
					),
				),
			),
		);
	}

	/**
	 * Give the occurrences the last rename left with the old title the event's title.
	 *
	 * Titles from earlier renames stay, since those occurrences had another
	 * name. The request names the title to replace and when that was replaced,
	 * since an event can have had the same title twice, so one sent twice, or
	 * from an editor left open, doesn't remove another. The response has the
	 * title they have now, which someone else can have changed meanwhile.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the event's `post_id`, and the `title` and `until` to replace.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response|WP_Error The event's `title`, or why nothing was renamed.
	 */
	public function rename_past( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request['post_id'];
		$latest  = self::latest( $post_id );

		if (
			! $latest
			|| $latest['title'] !== $request['title']
			|| $latest['until'] !== $request['until']
		) {
			return new WP_Error(
				'gatherpress_title_changed',
				__( 'The title of the past occurrences has changed since. Reload the page to see it.', 'gatherpress' ),
				array( 'status' => 409 )
			);
		}

		if ( ! self::remove( $post_id, $latest ) ) {
			return new WP_Error(
				'gatherpress_past_not_renamed',
				__( 'The past occurrences couldn\'t be renamed. Try again.', 'gatherpress' ),
				array( 'status' => 500 )
			);
		}

		// Calendar apps ignore an entry that changed unless its sequence, read from this, goes up.
		Move_Observer::mark_modified( $post_id );

		return new WP_REST_Response( array( 'title' => get_post_field( 'post_title', $post_id, 'raw' ) ) );
	}

	/**
	 * A repeating event's earlier titles, the oldest first.
	 *
	 * One that no longer repeats has none, since its past occurrences are gone.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<int, array<string, string>> The titles.
	 * @phpstan-return list<Earlier_Title>
	 */
	private static function all( int $post_id ): array {
		$titles = array_values(
			array_filter(
				(array) get_post_meta( $post_id, self::META_KEY, false ),
				// An import can bring anything.
				static fn( mixed $row ): bool => is_array( $row )
					&& is_string( $row['title'] ?? null )
					&& is_string( $row['until'] ?? null )
			)
		);

		return $titles && ( new Event( $post_id ) )->rules()->all() ? $titles : array();
	}

	/**
	 * The title an event had before its current one.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event post ID.
	 *
	 * @return array<string, string>|null The title, or null without one.
	 * @phpstan-return Earlier_Title|null
	 */
	private static function latest( int $post_id ): ?array {
		$all = self::all( $post_id );

		return $all ? $all[ count( $all ) - 1 ] : null;
	}

	/**
	 * Remove one of an event's earlier titles, so its occurrences have the one that replaced it.
	 *
	 * @since TBD
	 *
	 * @param int                   $post_id The event post ID.
	 * @param array<string, string> $earlier The title.
	 * @phpstan-param Earlier_Title $earlier
	 *
	 * @return bool True if it was removed.
	 */
	private static function remove( int $post_id, array $earlier ): bool {
		return delete_post_meta( $post_id, self::META_KEY, wp_slash( $earlier ) );
	}

	/**
	 * Whether an occurrence of a repeating event ended between two moments.
	 *
	 * @since TBD
	 *
	 * @param int               $post_id The event post ID.
	 * @param string            $since   The first moment, as `Y-m-d H:i:s` in GMT, or an empty string for any time.
	 * @param DateTimeImmutable $now     The second.
	 *
	 * @return bool True if one did. False for an event that doesn't repeat.
	 */
	private static function has_ended_since( int $post_id, string $since, DateTimeImmutable $now ): bool {
		$utc = new DateTimeZone( 'UTC' );

		foreach ( ( new Event( $post_id ) )->occurrences()->last_ended( $now ) as $occurrence ) {
			if ( $occurrence->end->setTimezone( $utc )->format( Event::DATETIME_FORMAT ) >= $since ) {
				return true;
			}
		}

		return false;
	}
}
