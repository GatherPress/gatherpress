<?php
/**
 * The date of each comment on the Comments screen.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Utility;

/**
 * Class Comment_Dates_Admin.
 *
 * Adds an Event date column to the Comments screen, and a date filter once
 * it's showing one repeating event's comments, as the RSVPs screen has.
 *
 * @since TBD
 */
final class Comment_Dates_Admin {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * The column's name.
	 *
	 * @since TBD
	 * @var string
	 */
	const COLUMN = 'gatherpress_event_date';

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Register the Comments screen's hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_filter( 'manage_edit-comments_columns', array( $this, 'add_column' ) );
		add_action( 'manage_comments_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'restrict_manage_comments', array( $this, 'render_filter' ) );
		add_filter( 'comments_list_table_query_args', array( $this, 'filter_query' ) );
	}

	/**
	 * Add the Event date column, on a site that has a repeating event.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $columns The columns.
	 *
	 * @return array<string, string> The columns.
	 */
	public function add_column( array $columns ): array {
		$repeating = get_posts(
			array(
				'post_type'      => get_post_types_by_support( Event::SUPPORT ),
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One row, on one admin screen.
				'meta_key'       => Rules::META_KEY,
			)
		);

		if ( $repeating ) {
			$columns[ self::COLUMN ] = __( 'Event date', 'gatherpress' );
		}

		return $columns;
	}

	/**
	 * Print a comment's date.
	 *
	 * @since TBD
	 *
	 * @param string     $column     The column.
	 * @param int|string $comment_id The comment ID.
	 *
	 * @return void
	 */
	public function render_column( string $column, int|string $comment_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$date    = Comment_Dates::get_instance()->date_of( (int) $comment_id );
		$post_id = (int) ( get_comment( (int) $comment_id )->comment_post_ID ?? 0 );

		echo null === $date ? '-' : esc_html( Occurrence_Link::get_instance()->date_label( $post_id, $date ) );
	}

	/**
	 * Print the date filter, when the screen shows one repeating event's comments.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function render_filter(): void {
		$post_id = (int) Utility::get_http_input( INPUT_GET, 'p' );
		$dates   = Comment_Dates::get_instance()->dates_with_comments( $post_id );
		$chosen  = $this->chosen_date( $post_id );

		if ( ! $dates ) {
			return;
		}

		printf(
			'<label class="screen-reader-text" for="gatherpress-comment-date">%s</label>'
				. '<select id="gatherpress-comment-date" name="%s"><option value="">%s</option>',
			esc_html__( 'Filter by event date', 'gatherpress' ),
			esc_attr( Occurrence_Link::QUERY_VAR ),
			esc_html__( 'All event dates', 'gatherpress' )
		);

		foreach ( $dates as $date ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $date ),
				selected( $chosen, $date, false ),
				esc_html( Occurrence_Link::get_instance()->date_label( $post_id, $date ) )
			);
		}

		echo '</select>';
	}

	/**
	 * Narrow the Comments screen to the chosen date.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $args The query args.
	 *
	 * @return array<string, mixed> The args.
	 */
	public function filter_query( array $args ): array {
		$date = $this->chosen_date( (int) ( $args['post_id'] ?? 0 ) );

		if ( '' !== $date ) {
			$args[ Occurrence_Link::QUERY_VAR ] = $date;
		}

		return $args;
	}

	/**
	 * The date the screen is filtered to.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The event the screen shows the comments of.
	 *
	 * @return string The recurrence ID, or an empty string for every date.
	 */
	protected function chosen_date( int $post_id ): string {
		$date = Utility::get_http_input( INPUT_GET, Occurrence_Link::QUERY_VAR );

		if ( '' === $date || ! $post_id ) {
			return '';
		}

		$date = Occurrence_Link::get_instance()->current_id( $post_id, $date );

		return in_array( $date, Comment_Dates::get_instance()->dates_with_comments( $post_id ), true ) ? $date : '';
	}
}
