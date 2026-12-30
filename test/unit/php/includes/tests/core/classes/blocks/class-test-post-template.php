<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Post_Template.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Blocks\Post_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Query;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;
use WP_Query;

/**
 * Class Test_Post_Template.
 *
 * @since TBD
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Post_Template
 */
class Test_Post_Template extends Base {

	/**
	 * Create an event that repeats on three Wednesdays.
	 *
	 * @since TBD
	 *
	 * @return array{0: int, 1: string[]} The event's post ID, and its recurrence IDs.
	 */
	protected function create_series(): array {
		update_option( Occurrence_Index::SCHEMA_OPTION, Occurrence_Index::SCHEMA_VERSION );

		$first   = new DateTimeImmutable( 'next wednesday', new DateTimeZone( 'UTC' ) );
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $first->format( 'Y-m-d' ),
					'ends_on'   => $first->modify( '+2 weeks' )->format( 'Y-m-d' ),
					'rrule'     => 'FREQ=WEEKLY;BYDAY=WE',
					'times'     => array( '18:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		return array(
			$post_id,
			array_map(
				static fn( int $week ): string => $first->modify( "+{$week} weeks" )->format( 'Ymd' ) . 'T180000',
				range( 0, 2 )
			),
		);
	}

	/**
	 * Render an Event Query of upcoming events.
	 *
	 * @since TBD
	 *
	 * @param bool                 $enhanced Whether the list changes pages without a full page load.
	 * @param array<string, mixed> $query    Query attributes to add.
	 * @param string               $item     The blocks in each item.
	 *
	 * @return string The rendered block.
	 */
	protected function render_list( bool $enhanced, array $query = array(), string $item = '' ): string {
		$attributes = array(
			'queryId'            => 7,
			'namespace'          => 'gatherpress-event-query',
			'enhancedPagination' => $enhanced,
			'query'              => array_merge(
				array(
					'perPage'                 => 10,
					'postType'                => Event::POST_TYPE,
					'gatherpress_event_query' => 'upcoming',
					'order'                   => 'asc',
					'orderBy'                 => 'datetime',
					'inherit'                 => false,
				),
				$query
			),
		);

		return do_blocks(
			sprintf(
				'<!-- wp:query %s --><div class="wp-block-query"><!-- wp:post-template -->%s'
				. '<!-- /wp:post-template --></div><!-- /wp:query -->',
				wp_json_encode( $attributes ),
				'' === $item ? '<!-- wp:post-title /-->' : $item
			)
		);
	}

	/**
	 * The key of each item in a rendered list.
	 *
	 * @since TBD
	 *
	 * @param string $html The rendered block.
	 *
	 * @return array<int, string|null> The keys, null for an item without one.
	 */
	protected function keys( string $html ): array {
		$processor = new WP_HTML_Tag_Processor( $html );
		$keys      = array();

		while ( $processor->next_tag( 'li' ) ) {
			$keys[] = $processor->get_attribute( 'data-wp-key' );
		}

		return $keys;
	}

	/**
	 * What an occurrence of the series adds to its key: its start and recurrence ID, whose times are both in UTC.
	 *
	 * @since TBD
	 *
	 * @param string $recurrence_id The recurrence ID.
	 *
	 * @return string The end of the key.
	 */
	protected function occurrence_key( string $recurrence_id ): string {
		return str_replace( 'T', '', $recurrence_id ) . '-' . $recurrence_id;
	}

	/**
	 * The key of the item of an occurrence of the series.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id       The event's post ID.
	 * @param string $recurrence_id The recurrence ID.
	 *
	 * @return string The key.
	 */
	protected function key( int $post_id, string $recurrence_id ): string {
		return "post-template-item-{$post_id}-" . $this->occurrence_key( $recurrence_id );
	}

	/**
	 * Tests the setup_hooks method.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Post_Template::get_instance();

		$this->assert_hooks(
			array(
				array(
					'type'     => 'filter',
					'name'     => 'post_class',
					'priority' => 10,
					'callback' => array( $instance, 'mark_occurrence' ),
				),
				array(
					'type'     => 'filter',
					'name'     => 'render_block_core/post-template',
					'priority' => 10,
					'callback' => array( $instance, 'key_occurrences' ),
				),
			),
			$instance
		);
	}

	/**
	 * Each occurrence has a key of its own, the same each time the list renders.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_occurrence
	 * @covers ::key_occurrences
	 * @covers ::key_item
	 *
	 * @return void
	 */
	public function test_each_occurrence_has_its_own_key(): void {
		list( $post_id, $recurrence_ids ) = $this->create_series();

		$html     = $this->render_list( true );
		$expected = array_map(
			fn( string $recurrence_id ): string => $this->key( $post_id, $recurrence_id ),
			$recurrence_ids
		);

		$this->assertSame( $expected, $this->keys( $html ) );
		$this->assertStringNotContainsString( Post_Template::MARKER_PREFIX, $html, 'The marker does not stay.' );
		$this->assertSame(
			array_slice( $expected, 1 ),
			$this->keys( $this->render_list( true, array( 'offset' => 1 ) ) ),
			'An occurrence keeps its key wherever it is in the list.'
		);
	}

	/**
	 * Occurrences that share a recurrence ID, as imported rules in two time zones can give them, are marked apart.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_occurrence
	 *
	 * @return void
	 */
	public function test_occurrences_with_one_recurrence_id_are_marked_apart(): void {
		$post   = $this->factory()->post->create_and_get();
		$fields = array(
			'recurrence_id'      => '20270106T180000',
			'datetime_start'     => '2027-01-06 18:00:00',
			'datetime_start_gmt' => '2027-01-06 18:00:00',
			'datetime_end'       => '2027-01-06 19:00:00',
			'datetime_end_gmt'   => '2027-01-06 19:00:00',
			'timezone'           => 'UTC',
		);

		foreach ( $fields as $field => $value ) {
			$post->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
		}

		$other = clone $post;

		$other->{Current_Occurrence::PROPERTY_PREFIX . 'datetime_start_gmt'} = '2027-01-06 20:00:00';

		$instance = Post_Template::get_instance();
		$marked   = array();

		foreach ( array( $post, $other ) as $row ) {
			// A loop's row, which only an import can give the ID of another.
			$GLOBALS['post'] = $row; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$marked[]        = $instance->mark_occurrence( array(), array( Post_Template::ITEM_CLASS ) );
		}

		unset( $GLOBALS['post'] );

		$this->assertSame(
			array(
				array( Post_Template::MARKER_PREFIX . '20270106180000-20270106T180000' ),
				array( Post_Template::MARKER_PREFIX . '20270106200000-20270106T180000' ),
			),
			$marked
		);
	}

	/**
	 * A list inside an item doesn't take the item's key, or change its own.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_occurrence
	 * @covers ::key_occurrences
	 *
	 * @return void
	 */
	public function test_nested_list_keeps_its_own_keys(): void {
		list( $post_id, $recurrence_ids ) = $this->create_series();

		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );
		$nested  = sprintf(
			'<!-- wp:query %s --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /-->'
			. '<!-- /wp:post-template --></div><!-- /wp:query -->',
			wp_json_encode(
				array(
					'queryId'            => 8,
					'enhancedPagination' => true,
					'query'              => array(
						'perPage'  => 1,
						'postType' => 'page',
						'inherit'  => false,
					),
				)
			)
		);
		$keys    = array();

		foreach ( $recurrence_ids as $recurrence_id ) {
			$keys[] = $this->key( $post_id, $recurrence_id );
			$keys[] = "post-template-item-{$page_id}";
		}

		$this->assertSame( $keys, $this->keys( $this->render_list( true, array(), $nested ) ) );
	}

	/**
	 * A list that loads each page in full renders as core renders it, without keys.
	 *
	 * @since TBD
	 *
	 * @covers ::key_occurrences
	 * @covers ::key_item
	 *
	 * @return void
	 */
	public function test_list_with_full_page_loads_renders_as_before(): void {
		$this->create_series();

		$html     = $this->render_list( false );
		$instance = Post_Template::get_instance();

		remove_filter( 'post_class', array( $instance, 'mark_occurrence' ) );
		remove_filter( 'render_block_core/post-template', array( $instance, 'key_occurrences' ) );

		$this->assertSame( array( null, null, null ), $this->keys( $html ) );
		$this->assertSame( $this->render_list( false ), $html );
	}

	/**
	 * A list of each event once keeps core's keys.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_occurrence
	 * @covers ::key_occurrences
	 *
	 * @return void
	 */
	public function test_events_listed_once_keep_their_keys(): void {
		list( $post_id ) = $this->create_series();

		$html = $this->render_list( true, array( Query::PER_OCCURRENCE_PARAM => 0 ) );

		$this->assertSame( array( "post-template-item-{$post_id}" ), $this->keys( $html ) );
		$this->assertStringNotContainsString( Post_Template::MARKER_PREFIX, $html, 'The marker does not stay.' );
	}

	/**
	 * A list that takes the page's query shows each occurrence, whatever it saved for events once.
	 *
	 * The editor leaves the setting saved when a list starts to take the page's
	 * query, which doesn't use it.
	 *
	 * @since TBD
	 *
	 * @covers ::key_occurrences
	 *
	 * @return void
	 */
	public function test_inherited_list_ignores_a_saved_once_setting(): void {
		list( $post_id, $recurrence_ids ) = $this->create_series();

		$this->go_to( add_query_arg( 'post_type', Event::POST_TYPE, home_url( '/' ) ) );
		set_query_var( Query::EVENT_QUERY_PARAM, 'upcoming' );

		$html = $this->render_list(
			true,
			array(
				'inherit'                   => true,
				Query::PER_OCCURRENCE_PARAM => 0,
			)
		);

		$this->assertSame(
			array_map(
				fn( string $recurrence_id ): string => $this->key( $post_id, $recurrence_id ),
				$recurrence_ids
			),
			$this->keys( $html )
		);
	}

	/**
	 * Classes asked for outside a Post Template block, or without a post, get no marker.
	 *
	 * @since TBD
	 *
	 * @covers ::mark_occurrence
	 *
	 * @return void
	 */
	public function test_mark_occurrence_leaves_other_classes_alone(): void {
		list( $post_id, $recurrence_ids ) = $this->create_series();

		$instance = Post_Template::get_instance();
		$item     = array( Post_Template::ITEM_CLASS );

		$this->assertSame( array( 'a' ), $instance->mark_occurrence( array( 'a' ), $item ), 'There is no post.' );

		$list = new WP_Query(
			array(
				'post_type'                 => Event::POST_TYPE,
				'post__in'                  => array( $post_id ),
				Query::EVENT_QUERY_PARAM    => 'upcoming',
				Query::PER_OCCURRENCE_PARAM => true,
				'orderby'                   => 'datetime',
				'order'                     => 'ASC',
				'posts_per_page'            => 1,
			)
		);

		$list->the_post();

		$other  = $instance->mark_occurrence( array( 'a' ), array( 'b' ) );
		$marked = $instance->mark_occurrence( array( 'a' ), $item );

		$marked_by_string = $instance->mark_occurrence( array( 'a' ), Post_Template::ITEM_CLASS );

		wp_reset_postdata();

		$this->assertSame( array( 'a' ), $other, 'The classes are not for an item of the block.' );
		$this->assertSame(
			array( 'a', Post_Template::MARKER_PREFIX . $this->occurrence_key( $recurrence_ids[0] ) ),
			$marked
		);
		$this->assertSame( $marked, $marked_by_string, 'A plugin may pass the class as a string.' );
	}

	/**
	 * An item's occurrence goes on the end of its key, and an item without a key or a marker stays as it is.
	 *
	 * @since TBD
	 *
	 * @covers ::key_item
	 *
	 * @dataProvider data_key_item
	 *
	 * @param string $item       The item.
	 * @param bool   $lists_each Whether the list has an item for each occurrence.
	 * @param string $expected   The item afterwards.
	 *
	 * @return void
	 */
	public function test_key_item( string $item, bool $lists_each, string $expected ): void {
		$processor = new WP_HTML_Tag_Processor( $item );

		$processor->next_tag();
		Utility::invoke_hidden_method( Post_Template::get_instance(), 'key_item', array( $processor, $lists_each ) );

		$this->assertSame( $expected, $processor->get_updated_html() );
	}

	/**
	 * Data provider for `test_key_item`.
	 *
	 * @since TBD
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string}> The items, before and after.
	 */
	public static function data_key_item(): array {
		$marker = Post_Template::MARKER_PREFIX . '20270104T190000';

		return array(
			'marked, with a key'               => array(
				'<li data-wp-key="post-template-item-5" class="wp-block-post ' . $marker . '">',
				true,
				'<li data-wp-key="post-template-item-5-20270104T190000" class="wp-block-post">',
			),
			'marked, without a key'            => array(
				'<li class="wp-block-post ' . $marker . '">',
				true,
				'<li class="wp-block-post">',
			),
			'marked, in a list of events once' => array(
				'<li data-wp-key="post-template-item-5" class="wp-block-post ' . $marker . '">',
				false,
				'<li data-wp-key="post-template-item-5" class="wp-block-post">',
			),
			'not marked'                       => array(
				'<li data-wp-key="post-template-item-5" class="wp-block-post">',
				true,
				'<li data-wp-key="post-template-item-5" class="wp-block-post">',
			),
		);
	}
}
