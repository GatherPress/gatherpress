<?php
/**
 * Gives a list row the values its occurrence sets, in the REST API.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Event\Occurrence;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Event\Meta;
use GatherPress\Core\Event\Repeat\Venues;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WP_Post;
use WP_REST_Post_Meta_Fields;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

/**
 * Class Rest_Fields.
 *
 * Builds the values an occurrence sets for itself, for an event's list row in the
 * REST API, and the event's own values for the editor's record of it,
 * hiding what the event's own response hides.
 *
 * @since TBD
 */
final class Rest_Fields {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * What an occurrence sets for itself, for the editor's list of each occurrence.
	 *
	 * The editor's blocks read the event, so a list row only shows its occurrence's
	 * title, content, excerpt, featured image, terms or meta when they come
	 * with the row. Only what the override sets is included: a field it leaves
	 * to the series is left out, except for a title its event had before, which a
	 * past occurrence still has. So is what the event's own response hides
	 * from the viewer: the content and excerpt behind the event's password,
	 * the venue behind its password or the venue's, and terms of taxonomies
	 * that aren't in the REST API. The occurrence's title is left out behind the
	 * event's password too, as `Overrides::title()` does.
	 *
	 * @since TBD
	 *
	 * @param WP_Post              $post    The event, carrying the occurrence of its list row.
	 * @param WP_REST_Request|null $request The request, whose `password` param can unlock a protected event.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return array<string, mixed> The occurrence's own values: `title`, `content`, `excerpt`, `featured_media`,
	 *                              `terms` and `meta`.
	 * @phpstan-return array{
	 *     title?: string,
	 *     content?: string,
	 *     excerpt?: string,
	 *     featured_media?: int,
	 *     terms?: array<string, int[]>,
	 *     meta?: array<string, mixed>
	 * }
	 */
	public function rest_fields( WP_Post $post, ?WP_REST_Request $request = null ): array {
		$overrides = Overrides::get_instance();
		$override  = $overrides->current( $post );
		// Also for a past occurrence without an override, which still has the title its event had then.
		$title  = Event::is_hidden_by_password( $post, $request ) ? '' : $overrides->own_title( $post );
		$fields = '' === $title ? array() : array( 'title' => $title );

		$current    = Current::get_instance();
		$occurrence = Current::from_post( $post ) ?? $current->get( $post->ID ) ?? array();
		$previous   = $current->replace( $post->ID, $occurrence );
		$global     = $GLOBALS['post'] ?? null;

		// As the row's occurrence shows on its page, so its venue, blocks and meta are the occurrence's.
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$fields += $override ? $this->occurrence_rest_fields( $post, $override, $request ) : array();
			$venue   = $this->rule_venue( $post, $occurrence, $override, $request );

			if ( $venue ) {
				$fields['terms'] = array_merge( $fields['terms'] ?? array(), $venue );
			}

			return $fields;
		} finally {
			$current->replace( $post->ID, $previous );
			$GLOBALS['post'] = $global; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * The event's own fields, for a list row that carries one of its occurrences.
	 *
	 * The editor keeps one record for each event, which a list row's response
	 * fills and its blocks edit, so the record holds the event's own values
	 * and a row's occurrence brings its own in `override`.
	 *
	 * @since TBD
	 *
	 * @param WP_Post         $post    The event, carrying the occurrence of its list row.
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array<string, mixed> The event's title, content, excerpt, featured image, meta, status and
	 *                              terms, by response field.
	 */
	public function own_rest_fields( WP_Post $post, WP_REST_Request $request ): array {
		$controller = get_post_type_object( $post->post_type )?->get_rest_controller();

		if ( ! $controller ) {
			return array();
		}

		$event = clone $post;

		foreach ( Current::FIELDS as $field ) {
			unset( $event->{Current::PROPERTY_PREFIX . $field} );
		}

		$keys = array( 'title', 'content', 'excerpt', 'featured_media', 'meta', 'gatherpress_status' );

		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			$base   = $taxonomy->rest_base;
			$keys[] = is_string( $base ) && '' !== $base ? $base : $taxonomy->name;
		}

		$current  = Current::get_instance();
		$previous = $current->replace( $post->ID, array() );
		$global   = $GLOBALS['post'] ?? null;

		try {
			$response = $controller->prepare_item_for_response( $event, $request );
		} finally {
			$current->replace( $post->ID, $previous );
			$GLOBALS['post'] = $global; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$data = $response instanceof WP_REST_Response ? (array) $response->get_data() : array();

		return array_filter(
			$data,
			static fn( $key ): bool => in_array( $key, $keys, true ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * What an occurrence sets for itself, read while its list row's occurrence is the event's.
	 *
	 * @since TBD
	 *
	 * @param WP_Post              $post     The event, carrying the occurrence of its list row.
	 * @param WP_Post              $override The occurrence's override.
	 * @param WP_REST_Request|null $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return array<string, mixed> The occurrence's own values, as `rest_fields()` gives them.
	 */
	protected function occurrence_rest_fields( WP_Post $post, WP_Post $override, ?WP_REST_Request $request ): array {
		$hidden = Event::is_hidden_by_password( $post, $request );
		$raw    = Overrides::raw_meta( $override->ID );
		$fields = array_filter(
			array(
				'title'          => $hidden ? '' : $override->post_title,
				'content'        => $hidden ? '' : self::rest_content( $override ),
				'excerpt'        => $hidden ? '' : self::rest_excerpt( $post, $override ),
				'featured_media' => (int) ( $raw[ Editor::THUMBNAIL_KEY ][0] ?? 0 ),
			),
			// As the front end does, so a title of "0" is still the occurrence's own.
			static fn( $value ): bool => '' !== $value && 0 !== $value
		);
		$terms = array();
		$venue = $this->is_venue_hidden( $post, $override, $request )
			? Venue_Setup::get_instance()->taxonomy_for_event_post_type( $post->post_type )
			: '';

		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->show_in_rest || $venue === $taxonomy->name ) {
				continue;
			}

			$ids = wp_get_object_terms( $override->ID, $taxonomy->name, array( 'fields' => 'ids' ) );

			if ( is_array( $ids ) && $ids ) {
				$terms[ $taxonomy->name ] = array_map( 'intval', $ids );
			}
		}

		if ( $terms ) {
			$fields['terms'] = $terms;
		}

		$meta = self::rest_meta( $post, $override, $request );

		if ( $meta ) {
			$fields['meta'] = $meta;
		}

		return $fields;
	}

	/**
	 * The venue terms an occurrence has from its repeat rule, for a list row whose occurrence sets none itself.
	 *
	 * @since TBD
	 *
	 * @param WP_Post               $post       The event, carrying the occurrence of its list row.
	 * @param array<string, string> $occurrence The row's occurrence.
	 * @param WP_Post|null          $override   The occurrence's override, if any.
	 * @param WP_REST_Request|null  $request    The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return array<string, int[]> The term IDs by taxonomy, or empty when the rule sets no venue or it's hidden.
	 */
	protected function rule_venue(
		WP_Post $post,
		array $occurrence,
		?WP_Post $override,
		?WP_REST_Request $request
	): array {
		$setup    = Venue_Setup::get_instance();
		$venues   = Venues::get_instance();
		$taxonomy = $setup->taxonomy_for_event_post_type( $post->post_type );
		$id       = $occurrence['recurrence_id'] ?? '';
		$own      = $override ? get_the_terms( $override, $taxonomy ) : false;

		if ( $own || '' === $venues->venue_of( $post->ID, $id ) || $setup->is_event_venue_hidden( $post, $request ) ) {
			return array();
		}

		return array(
			$taxonomy => array_map(
				static fn( WP_Term $term ): int => $term->term_id,
				$venues->terms_of( $post->ID, $id )
			),
		);
	}

	/**
	 * Whether a list row's venue terms are hidden from the viewer.
	 *
	 * As for the event's own venue, and also when any venue the occurrence sets has
	 * a password, since an occurrence can be given more than one.
	 *
	 * @since TBD
	 *
	 * @param WP_Post              $post     The event, carrying the occurrence of its list row.
	 * @param WP_Post              $override The occurrence's override.
	 * @param WP_REST_Request|null $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return bool True when the row leaves its venue terms out.
	 */
	protected function is_venue_hidden( WP_Post $post, WP_Post $override, ?WP_REST_Request $request ): bool {
		$setup = Venue_Setup::get_instance();

		if ( $setup->is_event_venue_hidden( $post, $request ) ) {
			return true;
		}

		if ( current_user_can( Event::edit_capability(), $post->ID ) ) {
			return false;
		}

		$terms = wp_get_object_terms( $override->ID, $setup->taxonomy_for_event_post_type( $post->post_type ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$venue = $setup->get_venue_post_from_term_slug( $term->slug, $post->post_type );

			if ( $venue && Venue::is_hidden_by_password( $venue ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An occurrence's own content as a list row shows it: its first page, rendered.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $override The occurrence's override.
	 *
	 * @return string The rendered content, or an empty string when the occurrence leaves it to the series.
	 */
	protected static function rest_content( WP_Post $override ): string {
		if ( '' === $override->post_content ) {
			return '';
		}

		// As the Content block renders it.
		$content = str_replace( ']]>', ']]&gt;', Overrides::paginate( $override->post_content )[0] );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return (string) apply_filters( 'the_content', $content );
	}

	/**
	 * The excerpt an occurrence shows where the series' wouldn't do.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $post     The event, carrying the occurrence of its list row.
	 * @param WP_Post $override The occurrence's override.
	 *
	 * @return string The occurrence's own excerpt, one made from its own content when neither it nor the series
	 *                has one, or an empty string to show the series' excerpt.
	 */
	protected static function rest_excerpt( WP_Post $post, WP_Post $override ): string {
		if ( '' !== $override->post_excerpt || '' === $override->post_content || '' !== $post->post_excerpt ) {
			return $override->post_excerpt;
		}

		// The longest the Excerpt block makes one, so the editor cuts it to the block's own length.
		$length = static fn(): int => Overrides::EXCERPT_LENGTH;

		add_filter( 'excerpt_length', $length, PHP_INT_MAX );

		try {
			// Made from the occurrence's content, which `content()` gives for the row's post.
			return wp_trim_excerpt( '', $post );
		} finally {
			remove_filter( 'excerpt_length', $length, PHP_INT_MAX );
		}
	}

	/**
	 * An occurrence's own meta in the REST API, as the event's response would show each value.
	 *
	 * Only the keys the override sets, the event type has in the REST API for
	 * the request's context and a password can't hide. The online event link
	 * is only given to someone who can edit the event, or who may see it on
	 * the occurrence's page, under whatever name it has in the REST API.
	 *
	 * @since TBD
	 *
	 * @param WP_Post              $post     The event, carrying the occurrence of its list row.
	 * @param WP_Post              $override The occurrence's override.
	 * @param WP_REST_Request|null $request  The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|null $request
	 *
	 * @return array<string, mixed> The occurrence's own values by meta key.
	 */
	protected static function rest_meta( WP_Post $post, WP_Post $override, ?WP_REST_Request $request ): array {
		$own = array_filter(
			array_diff_key( Overrides::raw_meta( $override->ID ), array_flip( Meta::PASSWORD_PROTECTED_META ) ),
			static fn( string $key ): bool => Overrides::overridable( $key ),
			ARRAY_FILTER_USE_KEY
		);

		if ( ! $own ) {
			return array();
		}

		$fields = new WP_REST_Post_Meta_Fields( $post->post_type );
		// Read through the event, which shows the occurrence, so each value is prepared as the event's is.
		$shown   = (array) $fields->get_value( $post->ID, $request ?? new WP_REST_Request() );
		$schema  = $fields->get_field_schema()['properties'] ?? array();
		$context = (string) ( $request['context'] ?? '' );
		$context = '' === $context ? 'view' : $context;

		// The occurrence's link on the terms `Rest_Api::prepare_event_data()` sets for the event's.
		if (
			isset( $own['gatherpress_online_event_link'] )
			&& ! current_user_can( Event::edit_capability(), $post->ID )
		) {
			$link           = self::rest_names( $post->post_type, array( 'gatherpress_online_event_link' ) )[0];
			$shown[ $link ] = ( new Event( $post->ID ) )->maybe_get_online_event_link();
		}

		// As the REST API gives the event's own meta: only the keys registered for this context.
		$names = array_filter(
			self::rest_names( $post->post_type, array_keys( $own ) ),
			static fn( string $name ): bool => in_array(
				$context,
				(array) ( $schema[ $name ]['context'] ?? array( 'view', 'edit' ) ),
				true
			)
		);

		return array_intersect_key( $shown, array_flip( $names ) );
	}

	/**
	 * The names meta keys have in the REST API, which registering one can change with `show_in_rest.name`.
	 *
	 * @since TBD
	 *
	 * @param string   $post_type The post type.
	 * @param string[] $keys      The meta keys.
	 *
	 * @return string[] Each key's name in the REST API.
	 */
	public static function rest_names( string $post_type, array $keys ): array {
		$registered = array_merge( get_registered_meta_keys( 'post' ), get_registered_meta_keys( 'post', $post_type ) );

		return array_map(
			static function ( string $key ) use ( $registered ): string {
				$name = $registered[ $key ]['show_in_rest']['name'] ?? '';

				return is_string( $name ) && '' !== $name ? $name : $key;
			},
			$keys
		);
	}
}
