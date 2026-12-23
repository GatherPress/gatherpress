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
use GatherPress\Core\Traits\Singleton;
use WP_Post;

/**
 * Class Embed.
 *
 * WordPress turns an embedded URL into a post ID, then builds the embed's
 * link, frame and title from the post alone, which for a repeating event
 * loses the occurrence. So the event shows the URL's occurrence while that's built, for
 * another site's request and for an embed on this site alike.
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
