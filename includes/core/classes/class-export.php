<?php
/**
 * Class responsible for exporting content using WordPress' native export tool.
 *
 * @package GatherPress\Core
 * @since 0.30.0
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Comment_Access;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Core\Rsvp\Transfer;
use GatherPress\Core\Traits\Singleton;
use stdClass;
use WP_Comment;
use WP_Post;

/**
 * Class Export.
 *
 * The Export class handles the exporting of content using WordPress' native export tool.
 * This class will enhance overall export management, provide effective filtering
 * and support validation of the export-objects based on their post type and meta data.
 *
 * @since 0.30.0
 */
final class Export extends Migrate {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The post_meta name for GatherPress temporary entry,
	 * to hook into WordPress export.
	 *
	 * @since 0.30.0
	 * @var string $POST_META
	 */
	const POST_META = 'gatherpress_extend_export';

	/**
	 * Start of every temporary meta key.
	 *
	 * The time the export reached the event, a random part and the key it stands for follow.
	 *
	 * @since TBD
	 * @var string
	 */
	const TEMPORARY_PREFIX = '_gatherpress_exporting_';

	/**
	 * Start of this export's temporary meta keys for the current event, which no other export has.
	 *
	 * @since TBD
	 * @var string
	 */
	protected string $prefix = '';

	/**
	 * What `wp export` still has to write for the current event's comments, by comment ID.
	 *
	 * @since TBD
	 * @var array<int, stdClass[]>
	 */
	protected array $rows = array();

	/**
	 * Class constructor.
	 *
	 * This method initializes the object and sets up necessary hooks.
	 *
	 * @since 0.30.0
	 */
	public function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @since 0.30.0
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		/**
		 * Fires at the beginning of an export, before any headers are sent.
		 */
		add_action( 'export_wp', array( $this, 'export' ) );

		$this->setup_cli_hook( array( 'WP_CLI', 'add_hook' ) );
	}

	/**
	 * Sets up the hook for `wp export`, which has its own exporter and doesn't fire `export_wp`.
	 *
	 * @since TBD
	 *
	 * @param array{string, string} $add_hook WP-CLI's function to add a hook, which only exists while it runs.
	 *
	 * @return void
	 */
	protected function setup_cli_hook( array $add_hook ): void {
		if ( is_callable( $add_hook ) ) {
			call_user_func( $add_hook, 'before_invoke:export', array( $this, 'export_cli' ) );
		}
	}

	/**
	 * Sets up the necessary hooks for the export process.
	 *
	 * @since 0.30.0
	 * @since TBD    Exports the occurrence of each comment, and the response and account of each RSVP.
	 *
	 * @return void
	 */
	public function export(): void {
		$this->remove_temporary_meta();
		$this->remove_abandoned_meta();

		add_action( 'the_post', array( $this, 'prepare' ) );
		add_filter( 'wxr_export_skip_postmeta', array( $this, 'extend' ), 10, 3 );
		add_filter( 'wxr_export_skip_commentmeta', array( $this, 'name_comment_meta' ), 10, 3 );
		// After the RSVP was prepared for the viewer at 10.
		add_filter( 'get_comment', array( $this, 'read_stored' ), 11 );
		add_action( 'shutdown', array( $this, 'remove_temporary_meta' ) );
	}

	/**
	 * Exports an RSVP as it's stored, not as it's shown, such as with the address of a profile on this site.
	 *
	 * Whoever must not see who sent an anonymous RSVP doesn't get that in the file either.
	 *
	 * Hooked to `get_comment`.
	 *
	 * @since TBD
	 *
	 * @param mixed $comment The comment being read.
	 *
	 * @return mixed The comment, as stored if it's an RSVP the viewer may see.
	 */
	public function read_stored( mixed $comment ): mixed {
		if (
			! $comment instanceof WP_Comment
			|| ! Rsvp::is_comment_type( $comment )
			|| Comment_Access::is_hidden_from_viewer( $comment )
		) {
			return $comment;
		}

		return Comment_Access::get_stored_comment( (int) $comment->comment_ID ) ?? $comment;
	}

	/**
	 * Sets up the hook for WP-CLI's `wp export`.
	 *
	 * Hooked to WP-CLI's `before_invoke:export`.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function export_cli(): void {
		add_action( 'the_post', array( $this, 'complete' ) );
		add_filter( 'query', array( $this, 'complete_query' ) );
	}

	/**
	 * Adds what WordPress leaves out of an event that `wp export` is about to write.
	 *
	 * WP-CLI fires `the_post` twice for each post: before it reads the post's
	 * meta and comments, and with those on the global post just before writing
	 * them. Nothing has to be saved for it, unlike for Tools > Export. The
	 * temporary meta of such an export, if one is running, is left out.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function complete(): void {
		// The object WP-CLI writes, which the one `the_post` passes can be a copy of.
		$item       = $GLOBALS['post'] ?? null;
		$this->rows = array();

		if (
			! is_object( $item )
			|| ! isset( $item->ID, $item->meta, $item->comments )
			|| ! Validate::event_post_id( $item->ID )
		) {
			return;
		}

		$is_kept    = static fn( stdClass $meta ): bool => self::POST_META !== $meta->meta_key
			&& ! Transfer::is_secret( (string) $meta->meta_key )
			&& ! str_starts_with( (string) $meta->meta_key, self::TEMPORARY_PREFIX );
		$this->rows = Transfer::rows( (int) $item->ID );
		$post       = get_post( (int) $item->ID );

		$item->meta = array_values( array_filter( $item->meta, $is_kept ) );

		foreach ( $this->get_pseudopostmetas() as $meta_key => $callbacks ) {
			if ( $post instanceof WP_Post && is_callable( $callbacks['export_callback'] ?? null ) ) {
				$item->meta[] = (object) array(
					// phpcs:disable WordPress.DB.SlowDBQuery -- Not a query.
					'meta_key'   => $meta_key,
					'meta_value' => call_user_func( $callbacks['export_callback'], $post ),
					// phpcs:enable WordPress.DB.SlowDBQuery
				);
			}
		}

		foreach ( $item->comments as $comment ) {
			$comment->meta = array(
				...array_filter( $comment->meta ?? array(), $is_kept ),
				...( $this->rows[ (int) $comment->comment_ID ] ?? array() ),
			);
		}
	}

	/**
	 * Adds the same to a comment in a WP-CLI that reads each comment's meta again as it writes it.
	 *
	 * Before version 3.0.3 of its export command, WP-CLI doesn't use what
	 * `complete()` adds to the comments, and has no filter for their meta. The
	 * query it reads that with is the only place left. A newer one never runs it.
	 *
	 * Hooked to `query`.
	 *
	 * @since TBD
	 *
	 * @param mixed $query The database query.
	 *
	 * @return mixed The query, with the rows to add if it's the one for an event's comment.
	 */
	public function complete_query( mixed $query ): mixed {
		global $wpdb;

		if (
			! $this->rows
			|| ! is_string( $query )
			|| 1 !== preg_match( '/^SELECT \* FROM `?(\w+)`? WHERE comment_id = (\d+)$/', $query, $matches )
			|| $wpdb->commentmeta !== $matches[1]
		) {
			return $query;
		}

		$comment_id = (int) $matches[2];
		$selects    = array(
			$wpdb->prepare(
				'SELECT meta_id, comment_id, meta_key, meta_value FROM %i WHERE comment_id = %d
				AND ( meta_key IS NULL OR ( meta_key NOT LIKE %s AND meta_key NOT LIKE %s ) )',
				$wpdb->commentmeta,
				$comment_id,
				$wpdb->esc_like( self::TEMPORARY_PREFIX ) . '%',
				$wpdb->esc_like( Token::META_KEY_PREFIX . Utility::prefix_key( Token::NAME ) ) . '%'
			),
		);

		foreach ( $this->rows[ $comment_id ] ?? array() as $row ) {
			$selects[] = $wpdb->prepare( 'SELECT 0, %d, %s, %s', $comment_id, $row->meta_key, $row->meta_value );
		}

		// WordPress has already done this for the query it's running.
		return $wpdb->remove_placeholder_escape( implode( ' UNION ALL ', $selects ) );
	}

	/**
	 * Saves a temporary marker as postmeta,
	 * which allows to hook into the export process per post later on.
	 *
	 * Called via setup_postdata() at the beginning of each singular post export.
	 *
	 * Fires once the post data has been set up.
	 *
	 * @since 0.30.0
	 * @since TBD    Adds what WordPress leaves out of the event's comments as temporary comment meta.
	 *
	 * @param  WP_Post $post  The Post object (passed by reference).
	 *
	 * @return void
	 */
	public function prepare( WP_Post $post ): void {
		if ( Validate::event_post_id( $post->ID ) ) {
			// The event before this one is in the file by now.
			$this->remove_temporary_meta();

			// Keys only this export has, with the time it reached this event, so a long export's never look abandoned.
			$this->prefix = self::TEMPORARY_PREFIX . time() . '_' . wp_generate_password( 12, false ) . ':';

			// The value says which export the marker is for, as several can run at once.
			add_post_meta( $post->ID, self::POST_META, $this->prefix );
			Transfer::stage( $this->prefix, $post->ID );
		}
	}

	/**
	 * Names this export's temporary comment meta as it's written to the file.
	 *
	 * WordPress has no action for each exported comment, and no filter for one
	 * without meta. So what it leaves out is saved as meta just before the
	 * event's comments are read. The keys belong to this export alone, and
	 * WordPress writes the key this sets on the meta object instead. Meta of
	 * another export that is running is left out, and so are RSVPs' tokens.
	 *
	 * Hooked to `wxr_export_skip_commentmeta`.
	 *
	 * @since TBD
	 *
	 * @param  mixed       $skip     Whether to skip the current comment meta.
	 * @param  string|null $meta_key Current meta key, which the database allows to be null.
	 * @param  object      $meta     Current meta object.
	 * @phpstan-param \stdClass $meta
	 *
	 * @return mixed                 True for a token or another export's temporary meta, otherwise unchanged.
	 */
	public function name_comment_meta( mixed $skip, ?string $meta_key, object $meta ): mixed {
		if ( ! str_starts_with( (string) $meta_key, self::TEMPORARY_PREFIX ) ) {
			return Transfer::is_secret( (string) $meta_key ) ? true : $skip;
		}

		if ( '' === $this->prefix || ! str_starts_with( (string) $meta_key, $this->prefix ) ) {
			return true;
		}

		$meta->meta_key = substr( (string) $meta_key, strlen( $this->prefix ) );

		return $skip;
	}

	/**
	 * Removes this export's temporary meta.
	 *
	 * Runs before the next event's is saved, and on `shutdown`, which also
	 * comes when the browser disconnects or the time limit is reached.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function remove_temporary_meta(): void {
		if ( '' !== $this->prefix ) {
			delete_metadata( 'post', 0, self::POST_META, $this->prefix, true );
			$this->remove_meta( $this->prefix );
		}
	}

	/**
	 * Removes temporary meta of exports that ended without removing it, such as when the server stopped.
	 *
	 * A key says when its export reached the event. One from the last day may still be running, so its meta stays.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function remove_abandoned_meta(): void {
		$this->remove_meta( self::TEMPORARY_PREFIX, time() - DAY_IN_SECONDS );
	}

	/**
	 * Removes comment meta whose key starts with a prefix.
	 *
	 * @since TBD
	 *
	 * @param string $prefix Start of the keys.
	 * @param int    $before Only of events an export reached before this time, or 0 for any.
	 *
	 * @return void
	 */
	protected function remove_meta( string $prefix, int $before = 0 ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WordPress can't look up meta keys by prefix.
		$meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
				$wpdb->commentmeta,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		foreach ( $meta_keys as $meta_key ) {
			if ( ! $before || (int) substr( $meta_key, strlen( self::TEMPORARY_PREFIX ) ) < $before ) {
				delete_metadata( 'comment', 0, $meta_key, '', true );
			}
		}
	}

	/**
	 * Extend WordPress' native Export
	 *
	 * WordPress' native Export can be extended in hacky way using `wxr_export_skip_postmeta`
	 * where GatherPress echos out some pseudo-post-meta fields,
	 * before returning `false` like the default.
	 *
	 * @source https://github.com/WordPress/wordpress-develop/blob/6.5/src/wp-admin/includes/export.php#L655-L677
	 *
	 * Normally this filters whether to selectively skip post meta used for WXR exports.
	 * Returning a truthy value from the filter will skip the current meta object from being exported.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/wxr_export_skip_postmeta/
	 *
	 * But because there is no 'do_action('per-exported-post)',
	 * GatherPress created a post_meta entry as a temporary marker, to be used as an entry-point into
	 * WordPress' native export process, which is used now.
	 *
	 * @since 0.30.0
	 * @since TBD    Leaves out the marker of another export that is running.
	 *
	 * @param  bool   $skip     Whether to skip the current post meta. Default false.
	 * @param  string $meta_key Current meta key.
	 * @param  object $meta     Current meta object.
	 * @phpstan-param object{post_id: int|string, meta_value: string|null} $meta
	 *
	 * @return bool             Whether to skip the current post meta. Default false.
	 */
	public function extend( bool $skip, string $meta_key, object $meta ): bool {
		if ( self::POST_META === $meta_key ) {
			$post_id = (int) $meta->post_id;
			$marker  = (string) $meta->meta_value;

			if ( $marker !== $this->prefix ) {
				// Another export's, which may still be running unless it's from before the last day.
				if ( (int) substr( $marker, strlen( self::TEMPORARY_PREFIX ) ) < time() - DAY_IN_SECONDS ) {
					delete_post_meta( $post_id, self::POST_META, $marker );
				}

				return true;
			}

			/**
			 * The post the temporary marker belongs to.
			 *
			 * @var WP_Post $post The marker is only ever read while its own post is being exported.
			 */
			$post = get_post( $post_id );

			// Echos out xml with pseudo-postmeta.
			$this->run( $post );

			// Deletes temporary marker.
			delete_post_meta( $post_id, self::POST_META, $marker );

			// Prevent 'normal' export processing for that particular postmeta field,
			// because it doesn't exist in real and will trigger an error.
			return true;
		}

		return $skip;
	}

	/**
	 * Exports all custom data.
	 *
	 * Gets all 'pseudopostmetas' and generates WXR-compatible output for each,
	 * the generated xml markup is rendered into the WordPress export file directly.
	 *
	 * An export file like this can be imported into GatherPress using
	 * the native 'WordPress importer' and its potential replacement the 'WordPress importer (v2)'.
	 *
	 * @since 0.30.0
	 *
	 * @param  WP_Post $post Current 'gatherpress_event' post being exported.
	 *
	 * @return void
	 */
	public function run( WP_Post $post ): void {
		$pseudopostmetas = $this->get_pseudopostmetas();

		array_walk(
			$pseudopostmetas,
			array( $this, 'render' ),
			$post
		);
	}

	/**
	 * Render custom post_meta data into xml markup to be used while WordÜress' native export.
	 *
	 * @param  array<string, mixed> $callbacks Associative array with (import & export) callback functions for
	 *                                         the non-existent post_meta entry, named by $key.
	 * @param string               $key       Name of the custom post_meta, that should be exported.
	 * @param  WP_Post              $post      The currently exported 'gatherpress_event' post.
	 *
	 * @return void
	 * @since 0.30.0
	 */
	public function render( array $callbacks, string $key, WP_Post $post ): void {
		if (
			! isset( $callbacks['export_callback'] ) ||
			! is_callable( $callbacks['export_callback'] ) ||
			! function_exists( 'wxr_cdata' )
		) {
			return;
		}

		$value = call_user_func( $callbacks['export_callback'], $post );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- wxr_cdata handles escaping.
		?>
		<wp:postmeta>
			<wp:meta_key><?php echo wxr_cdata( $key ); ?></wp:meta_key>
			<wp:meta_value><?php echo wxr_cdata( $value ); ?></wp:meta_value>
		</wp:postmeta>
		<?php
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Returns dates, times and timezone from the 'wp_gatherpress_events' DB table
	 * as serialized string for the current post being exported.
	 *
	 * @since 0.30.0
	 * @since TBD    Exports the saved dates, not a loop row's date.
	 *
	 * @param  WP_Post $post Current 'gatherpress_event' post being exported.
	 *
	 * @return string        Serialized JSON string with all date, time & timezone data of the current $post.
	 */
	public function datetimes_callback( WP_Post $post ): string {
		// Make sure to not get any user-related data.
		remove_all_filters( 'gatherpress_timezone' );

		$event = new Event( $post->ID );

		return maybe_serialize( $event->get_saved_datetime() );
	}
}
