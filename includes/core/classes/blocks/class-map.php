<?php
/**
 * The Map block: a venue on a map, or, as the Query Loop Map, the posts of a Query Loop.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Assets;
use GatherPress\Core\Calendar\Query_Builder;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current;
use GatherPress\Core\Event\Query;
use GatherPress\Core\Event\Repeat\Rules;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Map\Options;
use GatherPress\Core\Settings;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Venue\Map\Map as Venue_Map;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Core\Venue\Venue;
use WP_Block;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Term;

/**
 * Class Map.
 *
 * @since TBD
 */
final class Map {

	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Constant representing the Block Name.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const BLOCK_NAME = 'gatherpress/map';

	/**
	 * Query var that marks a Query Loop's list query, so its posts can be read back.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	const LIST_QUERY_VAR = 'gatherpress_map_list';

	/**
	 * The most posts the editor's markers endpoint maps at once.
	 *
	 * @since TBD
	 *
	 * @var int
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * What a randomly ordered loop picked, by loop and page: the rows and how many pages there are.
	 *
	 * The rows are the query's own, so an event listed once for each occurrence keeps
	 * the dates that were picked.
	 *
	 * @since TBD
	 *
	 * @var array<string, array{posts: WP_Post[], found_posts: int, max_num_pages: int}>
	 */
	private array $selections = array();

	/**
	 * The Query Loops rendering now, by object ID, with the start of their keys.
	 *
	 * A loop nested in another can share its key, so a pick is forgotten only
	 * once no loop with that key is still rendering.
	 *
	 * @since TBD
	 *
	 * @var array<int, string>
	 */
	private array $open_loops = array();

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 */
	protected function __construct() {
		$this->setup_hooks();
	}

	/**
	 * Set up hooks.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		// After Event_Query's filter at 10, which sets the loop's own query vars.
		add_filter( 'query_loop_block_query_vars', array( $this, 'share_random_selection' ), 20, 3 );
		add_filter( 'posts_pre_query', array( $this, 'reuse_random_selection' ), 10, 2 );
		// The posts as listed, after WP_Query adds sticky posts.
		add_filter( 'the_posts', array( $this, 'record_list_selection' ), 10, 2 );
		add_filter( 'render_block_core/query', array( $this, 'forget_random_selection' ), 10, 3 );
		add_filter( 'render_block_data', array( $this, 'follow_placement' ), 10, 3 );
		add_filter( 'render_block_data', array( $this, 'open_loop' ), 10, 3 );
		add_filter( 'block_type_metadata', array( $this, 'apply_block_attribute_defaults' ) );
		add_action( 'rest_api_init', array( $this, 'register_endpoints' ) );
		add_filter( Assets::CONFIG_FILTER, array( $this, 'add_script_config' ) );
	}

	/**
	 * Send the options a map can have, with their defaults and limits, to JavaScript.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $data The values sent so far.
	 *
	 * @return array<string, mixed> The values, with these.
	 */
	public function add_script_config( array $data ): array {
		$data['mapDefaultAspectRatio'] = Options::DEFAULT_ASPECT_RATIO;
		$data['mapDefaultHeight']      = Options::DEFAULT_HEIGHT;
		$data['mapDefaultScale']       = Options::DEFAULT_SCALE;
		$data['mapDefaultType']        = Options::DEFAULT_MAP_TYPE;
		$data['mapHeightRange']        = array(
			'min' => Venue_Map::HEIGHT_MIN,
			'max' => Venue_Map::HEIGHT_MAX,
		);
		$data['mapScaleOptions']       = Options::SCALE_OPTIONS;
		$data['mapTypes']              = Options::MAP_TYPES;
		$data['mapWidthRange']         = array(
			'min' => Venue_Map::WIDTH_MIN,
			'max' => Venue_Map::WIDTH_MAX,
		);
		$data['mapZoomRange']          = array(
			'min' => Options::ZOOM_MIN,
			'max' => Options::ZOOM_MAX,
		);

		return $data;
	}

	/**
	 * Override the Map block's attribute defaults with user-chosen values
	 * from Settings → Maps.
	 *
	 * Runs once per block registration. Because Gutenberg only consults the
	 * defaults when an attribute isn't present on a saved block, this affects
	 * newly inserted blocks and preserves explicit customizations on existing
	 * ones — changing the setting won't retroactively rewrite old content.
	 *
	 * @since 0.34.0
	 * @since TBD Moved from `Venue\Map\Map`.
	 *
	 * @param array<string, mixed> $metadata Parsed `block.json` metadata for the block being registered.
	 *
	 * @return array<string, mixed> The metadata array, potentially with updated attribute defaults.
	 */
	public function apply_block_attribute_defaults( array $metadata ): array {
		if ( self::BLOCK_NAME !== ( $metadata['name'] ?? '' ) ) {
			return $metadata;
		}

		$settings = Settings::get_instance();

		// Height is absent on purpose: it lives in the block's
		// `style.dimensions` (core dimensions support), which has no
		// attribute default to stamp — the Settings value reaches rendering
		// through the dimension-resolution paths instead (render.php and
		// the editor's getFromSettings channel). Width has no default at
		// all: the block always fills its container.
		$defaults = array(
			'renderMode'  => (string) $settings->get( 'map_render_mode' ),
			'zoom'        => (int) $settings->get( 'map_zoom' ),
			'aspectRatio' => (string) $settings->get( 'map_aspect_ratio' ),
			'scale'       => (string) $settings->get( 'map_scale' ),
			'type'        => (string) $settings->get( 'map_type' ),
		);

		// Per-attribute validators so a never-written Settings row (empty
		// strings, zero ints) or a value that's since become invalid (e.g.
		// an out-of-range zoom left over from before the clamp was added)
		// falls through to the block.json default rather than stamping on
		// garbage. A blanket `'' === $v || 0 === $v` guard was too loose —
		// it would have accepted e.g. `renderMode = '0'`. All closures are
		// static because none of them capture `$this`.
		$validators = array(
			'renderMode'  => static function ( $value ): bool {
				return in_array( $value, array( 'interactive', 'static' ), true );
			},
			'zoom'        => static function ( $value ): bool {
				return is_int( $value )
					&& $value >= Options::ZOOM_MIN
					&& $value <= Options::ZOOM_MAX;
			},
			'aspectRatio' => static function ( $value ): bool {
				return is_string( $value )
					&& null !== Options::parse_aspect_ratio( $value );
			},
			'scale'       => static function ( $value ): bool {
				return in_array( $value, Options::SCALE_OPTIONS, true );
			},
			'type'        => static function ( $value ): bool {
				return in_array( $value, Options::MAP_TYPES, true );
			},
		);

		// Iterate $validators (the authoritative list) rather than $defaults,
		// so adding a new key to $defaults without a matching validator just
		// falls through instead of triggering an undefined-offset warning.
		// The reverse case (validator without default) is guarded by the
		// static shape of $defaults above — PHPStan treats the array literal
		// as a fixed key set.
		foreach ( $validators as $attr => $validator ) {
			if ( ! $validator( $defaults[ $attr ] ) ) {
				continue;
			}

			if ( isset( $metadata['attributes'][ $attr ] ) ) {
				$metadata['attributes'][ $attr ]['default'] = $defaults[ $attr ];
			}
		}

		return $metadata;
	}

	/**
	 * Registers the endpoint the editor reads a Query Loop map's markers from.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function register_endpoints(): void {
		register_rest_route(
			GATHERPRESS_REST_NAMESPACE,
			'/map/markers',
			array(
				// POST carries the loop's query as JSON, keeping its types.
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_markers' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'query'     => array(
						'required' => true,
						'type'     => 'object',
					),
					'queryId'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'namespace' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Gets the markers of a Query Loop's first page, for the editor.
	 *
	 * @since TBD
	 *
	 * @param WP_REST_Request $request The request, with the Query Loop's attributes.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return WP_REST_Response The markers.
	 */
	public function rest_markers( WP_REST_Request $request ): WP_REST_Response {
		$query    = self::sanitize_query( (array) $request['query'] );
		$query_id = (int) $request['queryId'];
		$attrs    = array(
			'queryId' => $query_id,
			'query'   => $query,
		);

		if ( '' !== $request['namespace'] ) {
			$attrs['namespace'] = (string) $request['namespace'];
		}

		// There's no main query to inherit here, so the loop's own query is mapped.
		$attrs['query']['inherit'] = false;

		// Unless the loop says, a page lists a repeating event once or for each occurrence
		// on its own, which a REST request doesn't, so the editor's map says which.
		$attrs['query'][ Query::PER_OCCURRENCE_PARAM ] ??= self::lists_each_occurrence( $attrs['query'] );

		// The Event Query Loop sets up its query vars as the loop starts to render.
		Event_Query::get_instance()->pre_render_block(
			null,
			array(
				'blockName'    => 'core/query',
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);

		$block = new WP_Block(
			array(
				'blockName'    => self::BLOCK_NAME,
				'attrs'        => array( 'showQueryLoop' => true ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			),
			array(
				'query'   => $attrs['query'],
				'queryId' => $query_id,
			)
		);

		return new WP_REST_Response( self::get_markers( $block ) );
	}

	/**
	 * Get where a venue's static map image links to.
	 *
	 * A link to a map service is made from the venue shown, not from the link saved
	 * with the block: that one may be another venue's, or from before it moved.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $attributes The block's attributes.
	 * @param string               $latitude   The venue's latitude.
	 * @param string               $longitude  The venue's longitude.
	 *
	 * @return string The URL, or '' for no link.
	 */
	public static function get_link( array $attributes, string $latitude, string $longitude ): string {
		$destination = $attributes['linkDestination'] ?? 'none';

		if ( 'custom' === $destination ) {
			return (string) ( $attributes['href'] ?? '' );
		}

		$format = match ( $destination ) {
			'google'        => 'https://www.google.com/maps/?q=%1$s,%2$s&z=%3$d',
			'openstreetmap' => 'https://www.openstreetmap.org/?mlat=%1$s&mlon=%2$s#map=%3$d/%1$s/%2$s',
			default         => '',
		};

		if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) ) {
			return '';
		}

		return sprintf( $format, $latitude, $longitude, (int) ( $attributes['zoom'] ?? Options::DEFAULT_ZOOM ) );
	}

	/**
	 * Gets the markers for the posts on the current page of the surrounding Query Loop.
	 *
	 * Posts at the same location share one marker, so no pin hides another. Each
	 * listed occurrence of a repeating event is mapped at the venue the list shows for it.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block A block with the Query Loop context.
	 *
	 * @return list<array{latitude: float, longitude: float, label: string, events: list<array<string, string>>}>
	 */
	public static function get_markers( WP_Block $block ): array {
		$markers = array();
		$rows    = self::get_instance()->get_rows( $block );

		self::prime_venues( $rows );

		// An event copies its venue's location lazily, so bring each up to date first.
		foreach ( array_unique( array_column( $rows, 'ID' ) ) as $post_id ) {
			if ( post_type_supports( (string) get_post_type( $post_id ), Venue::ASSIGNMENT_SUPPORT ) ) {
				Geo_Sync::get_instance()->maybe_refresh( $post_id );
			}
		}

		foreach ( $rows as $row ) {
			$entry = self::get_row_entry( $row );

			if ( null === $entry ) {
				continue;
			}

			$key = $entry['latitude'] . ',' . $entry['longitude'];

			$markers[ $key ] ??= array(
				'latitude'  => $entry['latitude'],
				'longitude' => $entry['longitude'],
				'label'     => $entry['event']['title'],
				'events'    => array(),
			);

			$markers[ $key ]['events'][] = $entry['event'];
		}

		// The label names the pin for screen readers, so it says when the pin holds more events.
		foreach ( $markers as $key => $marker ) {
			$more = count( $marker['events'] ) - 1;

			if ( $more ) {
				$markers[ $key ]['label'] = sprintf(
					/* translators: 1: title of an event, 2: number of other events at the same location. */
					_n( '%1$s and %2$s more event', '%1$s and %2$s more events', $more, 'gatherpress' ),
					$marker['label'],
					number_format_i18n( $more )
				);
			}
		}

		return array_values( $markers );
	}

	/**
	 * Gets a row's entry as the list shows the row, so an occurrence has its own venue, title and link.
	 *
	 * The row is the global post meanwhile, as in the list. Otherwise, on a preview of a
	 * repeating event, its occurrences would link to the page's own plain URL.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $row The row.
	 *
	 * @return array{latitude: float, longitude: float, event: array<string, string>}|null The entry, or null for a
	 *                                                                                     row that isn't mapped.
	 */
	private static function get_row_entry( WP_Post $row ): ?array {
		$global = $GLOBALS['post'] ?? null;

		$GLOBALS['post'] = $row; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			return Current::get_instance()->with_fields(
				$row->ID,
				Current::from_post( $row ),
				static fn(): ?array => self::get_entry( $row->ID )
			);
		} finally {
			$GLOBALS['post'] = $global; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Gets where a post, or its current occurrence, is, and what the map says of it.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array{latitude: float, longitude: float, event: array<string, string>}|null The entry, or null for a
	 *                                                                                     post that isn't mapped.
	 */
	private static function get_entry( int $post_id ): ?array {
		$location  = Geo_Sync::get_instance()->get_shown_location( $post_id );
		$latitude  = $location['geo_latitude'];
		$longitude = $location['geo_longitude'];

		// geo_public is 0 when the event or its venue is not public. Other posts may be
		// geotagged by another tool, so a locked post and an impossible location are
		// skipped on their own too.
		if ( post_password_required( $post_id )
			|| ! is_numeric( $latitude )
			|| ! is_numeric( $longitude )
			|| 90 < abs( (float) $latitude )
			|| 180 < abs( (float) $longitude )
			|| 1 !== $location['geo_public']
		) {
			return null;
		}

		// A lone `<`, as in `I <3 WordPress`, is encoded first, or everything after it would be stripped as a tag.
		$title = wp_strip_all_tags( wp_pre_kses_less_than( get_the_title( $post_id ) ) );
		$event = array(
			'title' => html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ),
			'url'   => (string) get_permalink( $post_id ),
		);

		// The occurrences of a repeating event mostly share a title, so the date tells them apart.
		if ( Current::get_instance()->get( $post_id ) && get_post_meta( $post_id, Rules::META_KEY, false ) ) {
			$event['label'] = sprintf(
				/* translators: 1: title of an event, 2: date and time of one of its occurrences. */
				__( '%1$s – %2$s', 'gatherpress' ),
				$event['title'],
				( new Event( $post_id ) )->get_display_datetime( 'start' )
			);
		}

		return array(
			'latitude'  => (float) $latitude,
			'longitude' => (float) $longitude,
			'event'     => $event,
		);
	}

	/**
	 * Marks a randomly ordered loop's list, so it can share what the loop picked.
	 *
	 * Random order picks again on every query, so the map and the list would
	 * show different posts. Whichever query runs first picks, and the others
	 * show the same rows. The loop's pagination queries are left as they are.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query The query vars for the block.
	 * @param WP_Block             $block The block the query is for.
	 * @param int                  $page  The loop's page.
	 *
	 * @return array<string, mixed> The query vars.
	 */
	public function share_random_selection( array $query, WP_Block $block, int $page = 1 ): array {
		if ( self::is_random( $query ) && 'core/post-template' === $block->name ) {
			$query[ self::LIST_QUERY_VAR ] = self::selection_key( $block, $page );
		}

		return $query;
	}

	/**
	 * Gives a randomly ordered loop's list the rows the loop already picked.
	 *
	 * @since TBD
	 *
	 * @param WP_Post[]|int[]|null $posts The posts, or null to run the query.
	 * @param WP_Query             $query The query.
	 *
	 * @return WP_Post[]|int[]|null The picked rows, or the posts unchanged.
	 */
	public function reuse_random_selection( $posts, WP_Query $query ) {
		$key = $query->get( self::LIST_QUERY_VAR );

		// A list asking for IDs or other fields gets its own rows.
		$fields = (string) $query->get( 'fields' );

		$is_picked = null === $posts
			&& is_string( $key )
			&& isset( $this->selections[ $key ] )
			&& in_array( $fields, array( '', 'all' ), true );

		if ( ! $is_picked ) {
			return $posts;
		}

		$query->found_posts   = $this->selections[ $key ]['found_posts'];
		$query->max_num_pages = $this->selections[ $key ]['max_num_pages'];

		return $this->selections[ $key ]['posts'];
	}

	/**
	 * Records the rows a randomly ordered loop's list picked, for the loop's maps and other lists.
	 *
	 * @since TBD
	 *
	 * @param WP_Post[]|mixed $posts The posts found.
	 * @param WP_Query        $query The query.
	 *
	 * @return WP_Post[]|mixed The posts, unchanged.
	 */
	public function record_list_selection( $posts, WP_Query $query ) {
		$key = $query->get( self::LIST_QUERY_VAR );

		if ( is_array( $posts ) && is_string( $key ) && '' !== $key ) {
			$this->selections[ $key ] ??= self::selection_of( $posts, $query );
		}

		return $posts;
	}

	/**
	 * Forgets what a randomly ordered loop picked once the loop has rendered.
	 *
	 * The map and the list of one loop share a pick; another loop, even the same
	 * one shown again, picks its own.
	 *
	 * @since TBD
	 *
	 * @param string|mixed         $block_content The rendered Query Loop.
	 * @param array<string, mixed> $parsed_block The parsed Query Loop.
	 * @param WP_Block             $block         The Query Loop.
	 *
	 * @return string|mixed The Query Loop, unchanged.
	 */
	public function forget_random_selection( $block_content, array $parsed_block, WP_Block $block ) {
		unset( $parsed_block, $this->open_loops[ spl_object_id( $block ) ] );

		$prefix = self::loop_key( $block->attributes['queryId'] ?? '', $block->attributes['query'] ?? array() );

		// An outer loop with the same key is still rendering, and keeps its pick.
		if ( in_array( $prefix, $this->open_loops, true ) ) {
			return $block_content;
		}

		foreach ( array_keys( $this->selections ) as $key ) {
			if ( str_starts_with( $key, $prefix ) ) {
				unset( $this->selections[ $key ] );
			}
		}

		return $block_content;
	}

	/**
	 * Notes a Query Loop as rendering when the first of its blocks renders.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $parsed_block The block being rendered.
	 * @param array<string, mixed> $source_block The block as parsed.
	 * @param WP_Block|null        $parent_block The block it sits in, if any.
	 *
	 * @return array<string, mixed> The block, unchanged.
	 */
	public function open_loop( array $parsed_block, array $source_block, ?WP_Block $parent_block = null ): array {
		unset( $source_block );

		if ( $parent_block instanceof WP_Block && 'core/query' === $parent_block->name ) {
			$this->open_loops[ spl_object_id( $parent_block ) ] ??= self::loop_key(
				$parent_block->attributes['queryId'] ?? '',
				$parent_block->attributes['query'] ?? array()
			);
		}

		return $parsed_block;
	}

	/**
	 * Makes a Map block placed directly in a Query Loop the Query Loop Map, and any other the Venue Map.
	 *
	 * The editor sets `showQueryLoop` from where the block sits, without
	 * saving it, so markup written by hand renders as the editor shows it.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $parsed_block The block being rendered.
	 * @param array<string, mixed> $source_block The block as parsed.
	 * @param WP_Block|null        $parent_block The block it sits in, if any.
	 *
	 * @return array<string, mixed> The block, with `showQueryLoop` following its place.
	 */
	public function follow_placement(
		array $parsed_block,
		array $source_block,
		?WP_Block $parent_block = null
	): array {
		unset( $source_block );

		if ( self::BLOCK_NAME === ( $parsed_block['blockName'] ?? null ) ) {
			$parsed_block['attrs']['showQueryLoop'] = $parent_block instanceof WP_Block
				&& 'core/query' === $parent_block->name;
		}

		return $parsed_block;
	}

	/**
	 * Gets the rows the post template of the Query Loop lists.
	 *
	 * A repeating event has a row for each occurrence listed, which carries that occurrence.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block A block with the Query Loop context.
	 *
	 * @return WP_Post[] The rows.
	 */
	private function get_rows( WP_Block $block ): array {
		global $wp_query;

		if ( ! empty( $block->context['query']['inherit'] ) ) {
			$posts = (array) $wp_query->posts;
		} else {
			$page = Query_Builder::get_requested_page( $block->context['queryId'] ?? null );
			$key  = self::selection_key( $block, $page );

			if ( isset( $this->selections[ $key ] ) ) {
				// What a list or another map picked at random.
				$posts = $this->selections[ $key ]['posts'];
			} else {
				$vars  = build_query_vars_from_query_block( $block, $page );
				$query = new WP_Query( $vars );
				$posts = $query->posts;

				if ( self::is_random( $vars ) ) {
					$this->selections[ $key ] = self::selection_of( $posts, $query );
				}
			}
		}

		return array_values( array_filter( $posts, static fn( $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * Loads the venues of the given rows, and their meta, in one query.
	 *
	 * Those of the events themselves, and of the occurrences listed.
	 *
	 * Bringing an event's location up to date reads its venue, so loading them
	 * together leaves one lookup by name per venue instead of three.
	 *
	 * @since TBD
	 *
	 * @param WP_Post[] $rows The rows.
	 *
	 * @return void
	 */
	private static function prime_venues( array $rows ): void {
		$venue_setup = Venue_Setup::get_instance();
		$names       = array();
		$types       = array();

		foreach ( $rows as $row ) {
			if ( ! post_type_supports( $row->post_type, Venue::ASSIGNMENT_SUPPORT ) ) {
				continue;
			}

			foreach ( self::get_row_terms( $row ) as $term ) {
				if ( $venue_setup->is_venue_term_slug( $term->slug ) ) {
					$names[ ltrim( $term->slug, '_' ) ]                            = true;
					$types[ $venue_setup->get_venue_post_type( $row->post_type ) ] = true;
				}
			}
		}

		if ( ! $names ) {
			return;
		}

		// Only fills the post cache, so the result isn't needed.
		( new WP_Query() )->query(
			array(
				'post_type'           => array_keys( $types ),
				'post_name__in'       => array_map( 'strval', array_keys( $names ) ),
				'post_status'         => 'any',
				'posts_per_page'      => count( $names ),
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			)
		);
	}

	/**
	 * Gets the venue terms of a row's event, and of the occurrence it carries.
	 *
	 * @since TBD
	 *
	 * @param WP_Post $row The row.
	 *
	 * @return WP_Term[] The terms, some of them twice when the occurrence shares them.
	 */
	private static function get_row_terms( WP_Post $row ): array {
		$taxonomy = Venue_Setup::get_instance()->taxonomy_for_event_post_type( $row->post_type );
		$terms    = array();

		foreach ( array( array(), Current::from_post( $row ) ) as $occurrence ) {
			$found = Current::get_instance()->with_fields(
				$row->ID,
				$occurrence,
				static fn() => get_the_terms( $row->ID, $taxonomy )
			);
			$terms = array_merge( $terms, is_array( $found ) ? $found : array() );
		}

		return $terms;
	}

	/**
	 * Keeps the editor's Query Loop query to values the loop's own query accepts.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query The Query Loop's query attribute.
	 *
	 * @return array<string, mixed> The query, with values of the wrong type dropped and the page size capped.
	 */
	private static function sanitize_query( array $query ): array {
		$types = array(
			'order'                   => 'is_string',
			'orderBy'                 => 'is_string',
			'postType'                => 'is_string',
			'search'                  => 'is_string',
			'sticky'                  => 'is_string',
			'gatherpress_event_query' => 'is_string',
			'exclude'                 => 'is_array',
			'parents'                 => 'is_array',
			'categoryIds'             => 'is_array',
			'tagIds'                  => 'is_array',
			'taxQuery'                => 'is_array',
		);

		foreach ( $types as $key => $is_type ) {
			if ( isset( $query[ $key ] ) && ! $is_type( $query[ $key ] ) ) {
				unset( $query[ $key ] );
			}
		}

		if ( isset( $query['taxQuery'] ) ) {
			$query['taxQuery'] = self::sanitize_tax_query( $query['taxQuery'] );
		}

		// Core reads the offset only with a page size, which the loop didn't set.
		if ( ! isset( $query['perPage'] ) ) {
			unset( $query['offset'] );
		}

		// Each event's location may be brought up to date, so a page stays small.
		$per_page         = (int) ( $query['perPage'] ?? get_option( 'posts_per_page' ) );
		$query['perPage'] = min( self::MAX_PER_PAGE, max( 1, $per_page ) );

		return $query;
	}

	/**
	 * Keeps the taxonomies of a Query Loop's tax query to those with a list of terms.
	 *
	 * Handles both shapes core reads: terms by taxonomy, and the same under
	 * `include` and `exclude`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $tax_query The tax query.
	 *
	 * @return array<string, mixed> The tax query, without term lists that aren't lists.
	 */
	private static function sanitize_tax_query( array $tax_query ): array {
		foreach ( $tax_query as $key => $terms ) {
			if ( ! is_array( $terms ) ) {
				unset( $tax_query[ $key ] );
			} elseif ( 'include' === $key || 'exclude' === $key ) {
				$tax_query[ $key ] = array_filter( $terms, 'is_array' );
			}
		}

		return $tax_query;
	}

	/**
	 * A query's rows and page counts, to share with the rest of its loop.
	 *
	 * @since TBD
	 *
	 * @param array<int, mixed> $posts The rows.
	 * @param WP_Query          $query The query.
	 *
	 * @return array{posts: WP_Post[], found_posts: int, max_num_pages: int}
	 */
	private static function selection_of( array $posts, WP_Query $query ): array {
		$rows = array_filter( $posts, static fn( $post ): bool => $post instanceof WP_Post );

		return array(
			'posts'         => array_values( $rows ),
			'found_posts'   => (int) $query->found_posts,
			'max_num_pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Whether a page lists each occurrence of a repeating event for a loop that doesn't say.
	 *
	 * It does where it filters by date: upcoming and past loops, and loops with
	 * a date range. Matches `listsEachOccurrence()` in the editor.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $query The Query Loop's query attribute.
	 *
	 * @return bool True for a row per occurrence.
	 */
	private static function lists_each_occurrence( array $query ): bool {
		$type = $query['gatherpress_event_query'] ?? 'upcoming';

		return in_array( $type, array( 'upcoming', 'past' ), true )
			|| array() !== Event_Query::get_instance()->get_date_query( $query );
	}

	/**
	 * Whether query vars order the posts at random.
	 *
	 * The Event Query Loop passes the order as a list, `array( 'rand' )`.
	 *
	 * @since TBD
	 *
	 * @param array<string, mixed> $vars Query vars.
	 *
	 * @return bool
	 */
	private static function is_random( array $vars ): bool {
		$orderby = (array) ( $vars['orderby'] ?? '' );

		return in_array( 'rand', $orderby, true ) || isset( $orderby['rand'] );
	}

	/**
	 * The key a loop's page is known by.
	 *
	 * Loops can share a query ID, as in a template and the content it shows, so
	 * the key includes the loop's query too.
	 *
	 * @since TBD
	 *
	 * @param WP_Block $block A block with the Query Loop context.
	 * @param int      $page  The loop's page.
	 *
	 * @return string The key.
	 */
	private static function selection_key( WP_Block $block, int $page ): string {
		return self::loop_key( $block->context['queryId'] ?? '', $block->context['query'] ?? array() ) . $page;
	}

	/**
	 * The start of the keys of a loop's pages.
	 *
	 * @since TBD
	 *
	 * @param mixed $query_id The loop's query ID.
	 * @param mixed $query    The loop's query.
	 *
	 * @return string The key's start.
	 */
	private static function loop_key( $query_id, $query ): string {
		// md5() here only shortens a key.
		return sprintf( '%s:%s:', (string) $query_id, md5( (string) wp_json_encode( $query ) ) ); // NOSONAR.
	}
}
