<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Calendar_Entries.
 *
 * @package GatherPress\Core
 * @since 0.37.0
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Calendar_Entries;
use GatherPress\Core\Calendar\Time_Grid;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Index as Occurrence_Index;
use GatherPress\Core\Event\Occurrence\Overrides as Occurrence_Overrides;
use GatherPress\Core\Event\Occurrence\Status as Occurrence_Status;
use GatherPress\Core\Event\Status;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block;

/**
 * Class Test_Calendar_Entries.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Calendar_Entries
 */
class Test_Calendar_Entries extends Base {

	/**
	 * Span data of day 2 of a 3-day event.
	 *
	 * @var array<string, mixed>
	 */
	const MIDDLE_DAY = array(
		'span'       => 'middle',
		'day_index'  => 2,
		'total_days' => 3,
		'slot'       => 1,
		'row_span'   => 2,
	);

	/**
	 * Clear the render state of the entries class.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$instance = Calendar_Entries::get_instance();

		Utility::set_and_get_hidden_property( $instance, 'current_post_id', 0 );
		Utility::set_and_get_hidden_property( $instance, 'current_span_data', array() );
		Utility::set_and_get_hidden_property( $instance, 'current_shows_post_title', false );
		Utility::set_and_get_hidden_property( $instance, 'modal_depth', 0 );
		Utility::set_and_get_hidden_property( $instance, 'render_depth', 0 );
		parent::tearDown();
	}

	/**
	 * The constructor hooks nothing: render.php calls render(), and the entry filters are added only
	 * while an entry renders.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test_constructor_registers_no_hooks(): void {
		$instance = Calendar_Entries::get_instance();

		Utility::invoke_hidden_method( $instance, '__construct' );

		$this->assertFalse( has_filter( 'the_title', array( $instance, 'filter_empty_title' ) ) );
	}

	/**
	 * Create an event.
	 *
	 * @param string $title Event title.
	 *
	 * @return int Event post ID.
	 */
	private function create_event( string $title = 'Calendar Entries Test Event' ): int {
		$post = $this->mock->post(
			array(
				'post_title' => $title,
				'post_type'  => Event::POST_TYPE,
			)
		)->get();

		( new Event( $post->ID ) )->save_datetimes(
			array(
				'datetime_start' => '2026-10-14 10:00:00',
				'datetime_end'   => '2026-10-16 12:00:00',
				'timezone'       => 'UTC',
			)
		);

		return $post->ID;
	}

	/**
	 * Render an entries block with the given template and day posts.
	 *
	 * @param string               $template  Block markup of the entry template.
	 * @param array<mixed>         $day_posts Day posts, as the week block passes them.
	 * @param array<string, mixed> $attrs     Entries block attributes.
	 * @param array<string, mixed> $context   More block context.
	 *
	 * @return string Rendered HTML.
	 */
	private function render_entries(
		string $template,
		array $day_posts,
		array $attrs = array(),
		array $context = array()
	): string {
		$markup = sprintf(
			'<!-- wp:gatherpress/calendar-entries %s -->%s<!-- /wp:gatherpress/calendar-entries -->',
			empty( $attrs ) ? '' : wp_json_encode( $attrs ),
			$template
		);

		$block          = new WP_Block( parse_blocks( $markup )[0] );
		$block->context = array_merge( array( 'gatherpress/dayPosts' => $day_posts ), $context );

		return Calendar_Entries::get_instance()->render( $block->attributes, $block );
	}

	/**
	 * Entries without posts render nothing, except in a time grid.
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_without_posts(): void {
		$this->assertSame( '', $this->render_entries( '', array() ) );

		$output = $this->render_entries(
			'',
			array(),
			array(),
			array( 'gatherpress/timeGridConfig' => new Time_Grid( true ) )
		);

		$this->assertStringContainsString( 'gatherpress--has-time-grid', $output );
		$this->assertStringEndsWith( '></div>', $output, 'Failed to assert an empty time grid column.' );
	}

	/**
	 * A repeating event's date past the occurrence index's horizon renders without links, and one within it keeps them.
	 *
	 * @since TBD
	 *
	 * @covers ::render_entry
	 * @covers ::filter_projected_block
	 * @covers ::render_entry_template
	 *
	 * @return void
	 */
	public function test_render_entry_past_the_horizon(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Repeating Calendar Event',
			)
		)->get()->ID;
		$horizon  = Occurrence_Index::get_instance()->horizon();
		$date     = static fn( string $modify ): array => Current_Occurrence::from_occurrence(
			( new Event( $event_id ) )->occurrences()->starting_in(
				$horizon->modify( $modify ),
				$horizon->modify( $modify . ' +7 days' )
			)[0]
		);

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '-7 days' ) ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
				),
			)
		);

		$template = '<!-- wp:post-title {"isLink":true,"linkTarget":"_blank","rel":"nofollow"} /-->';
		$entry    = static fn( array $occurrence ): array => array(
			array(
				'id'         => $event_id,
				'occurrence' => $occurrence,
			),
		);
		$within   = $this->render_entries( $template, $entry( $date( '-2 months' ) ) );
		$past     = $this->render_entries( $template, $entry( $date( '+2 months' ) ) );

		$this->assertStringContainsString( 'href=', $within );
		$this->assertStringNotContainsString( 'gatherpress--is-projected', $within );

		$this->assertStringContainsString( 'gatherpress--is-projected', $past );
		$this->assertStringContainsString( 'Repeating Calendar Event', $past, 'The entry still names the event.' );
		$this->assertStringNotContainsString( '<a', $past, 'Without its link.' );
		$this->assertStringNotContainsString( 'href=', $past );
		$this->assertStringNotContainsString( 'target=', $past );
		$this->assertStringNotContainsString( 'rel=', $past );

		$modal  = '<!-- wp:gatherpress/modal-manager --><div class="wp-block-gatherpress-modal-manager">'
			. '<!-- wp:post-title {"isLink":true,"className":"gatherpress-modal--trigger-open"} /-->'
			. '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/modal-content --><div class="wp-block-gatherpress-modal-content">'
			. '<!-- wp:paragraph --><p>In the modal</p><!-- /wp:paragraph -->'
			. '</div><!-- /wp:gatherpress/modal-content --></div><!-- /wp:gatherpress/modal -->'
			. '</div><!-- /wp:gatherpress/modal-manager -->';
		$within = $this->render_entries( $modal, $entry( $date( '-2 months' ) ) );
		$past   = $this->render_entries( $modal, $entry( $date( '+2 months' ) ) );

		$link = get_permalink( $event_id );

		$this->assertStringContainsString( 'In the modal', $within );
		$this->assertStringContainsString( 'actions.openModal', $within );
		$this->assertStringContainsString( $link, $within );

		$this->assertStringContainsString(
			'In the modal',
			$past,
			'An occurrence past the horizon still has its modal.'
		);
		$this->assertStringContainsString( 'actions.openModal', $past, 'And its title still opens it.' );
		$this->assertStringContainsString( 'tabindex="0"', $past, 'From the keyboard too.' );
		$this->assertStringNotContainsString( $link, $past, 'Nothing in it leads to the event.' );

		// A synced pattern brings its trigger in only as it renders.
		$pattern_id = $this->factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => $modal,
			)
		);
		$pattern    = sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id );
		$past       = $this->render_entries( $pattern, $entry( $date( '+2 months' ) ) );

		$this->assertStringContainsString( 'In the modal', $past );
		$this->assertStringContainsString( 'tabindex="0"', $past, 'A trigger from a synced pattern is wired too.' );
		$this->assertStringNotContainsString( $link, $past );
		$this->assertFalse( Utility::get_hidden_property( Calendar_Entries::get_instance(), 'current_is_projected' ) );
		$this->assertFalse(
			has_filter( 'render_block', array( Calendar_Entries::get_instance(), 'filter_projected_block' ) )
		);
	}

	/**
	 * An entry works out once whether it is projected, for its wrapper and the blocks of its template alike.
	 *
	 * @since TBD
	 *
	 * @covers ::render_entry
	 * @covers ::render_entry_inner_content
	 * @covers ::render_entry_template
	 *
	 * @return void
	 */
	public function test_projected_entry_is_worked_out_once(): void {
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Repeating Calendar Event',
			)
		)->get()->ID;

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '-7 days' ) ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
				),
			)
		);

		$horizon    = Occurrence_Index::get_instance()->horizon();
		$occurrence = Current_Occurrence::from_occurrence(
			( new Event( $event_id ) )->occurrences()->starting_in(
				$horizon->modify( '+2 months' ),
				$horizon->modify( '+2 months +7 days' )
			)[0]
		);
		$calls      = 0;
		$count      = static function ( int $months ) use ( &$calls ): int {
			++$calls;

			return $months;
		};

		// Reading the horizon stands in for asking whether the entry is projected: past the horizon, each ask reads
		// it once. A bare paragraph keeps the template's blocks from reading it too.
		add_filter( 'gatherpress_event_occurrence_index_horizon', $count );

		$output = $this->render_entries(
			'<!-- wp:paragraph --><p>Entry</p><!-- /wp:paragraph -->',
			array(
				array(
					'id'         => $event_id,
					'occurrence' => $occurrence,
				),
			)
		);

		remove_filter( 'gatherpress_event_occurrence_index_horizon', $count );

		$this->assertStringContainsString( 'gatherpress--is-projected', $output );
		$this->assertSame( 1, $calls, 'The entry asks the occurrence index for its horizon only once.' );
	}

	/**
	 * An entry of a calendar inside an entry has its own projected state, and the outer entry gets its own back.
	 *
	 * @since TBD
	 *
	 * @dataProvider data_nested_entry_projected_states
	 *
	 * @covers ::render_entry
	 * @covers ::render_entry_template
	 * @covers ::filter_projected_block
	 *
	 * @param bool $outer_is_projected Whether the outer entry is past the horizon.
	 *
	 * @return void
	 */
	public function test_nested_entry_keeps_its_own_projected_state( bool $outer_is_projected ): void {
		$instance = Calendar_Entries::get_instance();
		$event_id = $this->mock->post(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Repeating Calendar Event',
			)
		)->get()->ID;

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', strtotime( '-7 days' ) ),
					'rrule'     => 'FREQ=WEEKLY',
					'times'     => array( '19:00' ),
					'timezone'  => 'America/New_York',
					'duration'  => 90,
				),
			)
		);

		$horizon   = Occurrence_Index::get_instance()->horizon();
		$projected = array(
			array(
				'id'         => $event_id,
				'occurrence' => Current_Occurrence::from_occurrence(
					( new Event( $event_id ) )->occurrences()->starting_in(
						$horizon->modify( '+2 months' ),
						$horizon->modify( '+2 months +7 days' )
					)[0]
				),
			),
		);
		$plain     = array( array( 'id' => $this->create_event( 'Single Event' ) ) );
		$outer     = $outer_is_projected ? $projected : $plain;
		$inner     = $outer_is_projected ? $plain : $projected;
		$seen      = array();
		$record    = static function ( string $content ) use ( &$seen, $instance ): string {
			$seen[] = Utility::get_hidden_property( $instance, 'current_is_projected' );

			return $content;
		};
		$nest      = function ( string $content, array $block ) use ( $inner ): string {
			if ( 'nested-here' !== ( $block['attrs']['className'] ?? '' ) ) {
				return $content;
			}

			return $content . $this->render_entries( '<!-- wp:post-title /-->', $inner );
		};

		add_filter( 'render_block_core/post-title', $record );
		add_filter( 'render_block_core/paragraph', $nest, 10, 2 );

		$output = $this->render_entries(
			'<!-- wp:post-title /-->'
				. '<!-- wp:paragraph {"className":"nested-here"} --><p class="nested-here">Nested</p>'
				. '<!-- /wp:paragraph -->'
				. '<!-- wp:post-title /-->',
			$outer
		);

		remove_filter( 'render_block_core/post-title', $record );
		remove_filter( 'render_block_core/paragraph', $nest );

		$this->assertSame(
			array( $outer_is_projected, ! $outer_is_projected, $outer_is_projected ),
			$seen,
			'The nested entry has its own state, and the outer entry has its own before and after it.'
		);
		$this->assertSame(
			1,
			substr_count( $output, 'gatherpress--is-projected' ),
			'Only the projected entry says so.'
		);
		$this->assertFalse( Utility::get_hidden_property( $instance, 'current_is_projected' ) );
	}

	/**
	 * Whether the outer entry is projected, with the nested entry the other way.
	 *
	 * @since TBD
	 *
	 * @return array<string, array<int, bool>>
	 */
	public function data_nested_entry_projected_states(): array {
		return array(
			'projected outer entry, indexed nested entry' => array( true ),
			'indexed outer entry, projected nested entry' => array( false ),
		);
	}

	/**
	 * Only an entry that is a note has its blocks changed.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_projected_block
	 *
	 * @return void
	 */
	public function test_filter_projected_block(): void {
		$instance = Calendar_Entries::get_instance();
		$trigger  = array( 'attrs' => array( 'className' => 'gatherpress-modal--trigger-open' ) );
		$html     = '<a href="/event/">Title</a>';

		$this->assertSame( $html, $instance->filter_projected_block( $html, $trigger ) );

		Utility::set_and_get_hidden_property( $instance, 'current_is_projected', true );

		$this->assertSame( '<a >Title</a>', $instance->filter_projected_block( $html, $trigger ) );

		Utility::set_and_get_hidden_property( $instance, 'current_is_projected', false );
	}

	/**
	 * Each post of the day renders the template once, with its span data.
	 *
	 * @covers ::render
	 * @covers ::render_entry
	 * @covers ::render_entry_inner_content
	 * @covers ::render_entry_template
	 * @covers ::render_template
	 * @covers ::get_block_attributes
	 * @covers ::get_int
	 * @covers ::build_span_classes
	 * @covers ::build_entry_data_attributes
	 * @covers ::build_entry_style_attribute
	 * @covers ::build_timed_event_style
	 * @covers ::build_entry_iapi_directives
	 * @covers ::filter_entry_context
	 *
	 * @return void
	 */
	public function test_render_entries(): void {
		$post_id  = $this->mock->post( array( 'post_title' => 'Plain Calendar Post' ) )->get()->ID;
		$event_id = $this->create_event();
		$output   = $this->render_entries(
			'<!-- wp:post-title /-->',
			array(
				$post_id,
				array_merge(
					self::MIDDLE_DAY,
					array(
						'id'           => $event_id,
						'is_continued' => true,
						'is_continues' => true,
					)
				),
				array( 'id' => PHP_INT_MAX ),
				'not an entry',
			),
			array( 'style' => array( 'spacing' => array( 'blockGap' => '6px' ) ) )
		);

		$this->assertStringContainsString( 'style="gap: 6px"', $output );
		$this->assertSame(
			2,
			substr_count( $output, 'gatherpress-calendar__entry' ),
			'Failed to assert missing posts are skipped.'
		);
		$this->assertStringContainsString( 'Plain Calendar Post', $output );
		$this->assertStringContainsString( 'Calendar Entries Test Event', $output );
		$this->assertStringContainsString( 'gatherpress--is-span-middle', $output );
		$this->assertStringContainsString( 'gatherpress--is-multi-day', $output );
		$this->assertStringContainsString( 'gatherpress--is-span-continued', $output );
		$this->assertStringContainsString( 'gatherpress--is-span-continues', $output );
		$this->assertStringContainsString( 'gatherpress--has-multi-col-span', $output );
		$this->assertStringContainsString(
			'data-span="middle" data-day-index="2" data-total-days="3" data-slot="1" data-row-span="2"',
			$output
		);
		$this->assertStringContainsString(
			'style="--gatherpress-calendar-entry-slot: 1; --gatherpress-calendar-row-span: 2;"',
			$output
		);
		$this->assertStringContainsString( 'data-wp-interactive="gatherpress/calendar"', $output );
		$this->assertStringContainsString( 'data-wp-context="{&quot;eventId&quot;:' . $event_id . '}"', $output );
		$this->assertStringContainsString(
			'data-row-span="1"',
			$output,
			'Failed to assert a plain post spans one column.'
		);
	}

	/**
	 * Timed and all-day entries get their classes and placement.
	 *
	 * @covers ::render_entry
	 * @covers ::build_span_classes
	 * @covers ::build_timed_event_style
	 *
	 * @return void
	 */
	public function test_render_timed_and_all_day_entries(): void {
		$event_id = $this->create_event();
		$output   = $this->render_entries(
			'<!-- wp:post-title /-->',
			array(
				array(
					'id'             => $event_id,
					'span'           => 'single',
					'is_timed'       => true,
					'time_row_start' => 9,
					'time_row_end'   => 13,
					'overlap_total'  => 2,
					'overlap_index'  => 1,
				),
			)
		);

		$this->assertStringContainsString( 'gatherpress--is-timed-event', $output );
		$this->assertStringContainsString(
			'--gatherpress-event-time-row-start: 9; --gatherpress-event-time-row-end: 13; '
				. '--gatherpress-overlap-total: 2; --gatherpress-overlap-index: 1;',
			$output
		);

		$output = $this->render_entries(
			'<!-- wp:post-title /-->',
			array(
				array(
					'id'         => $event_id,
					'is_all_day' => true,
					'is_timed'   => true,
				),
			)
		);

		$this->assertStringContainsString( 'gatherpress--is-all-day', $output );
		$this->assertStringContainsString(
			'gatherpress--is-multi-day',
			$output,
			'Failed to assert all-day events are ribbons.'
		);
		$this->assertStringNotContainsString(
			'gatherpress--is-timed-event',
			$output,
			'Failed to assert a timed entry needs its rows.'
		);
	}

	/**
	 * The color, border, shadow and spacing attributes style each entry.
	 *
	 * @covers ::get_entry_styles_and_classes
	 * @covers ::extract_color_styles
	 * @covers ::resolve_color_value
	 * @covers ::extract_border_styles
	 * @covers ::extract_shadow_style
	 * @covers ::extract_spacing_styles
	 * @covers ::get_style_array
	 *
	 * @return void
	 */
	public function test_entry_styles(): void {
		$post_id = $this->mock->post()->get()->ID;
		$output  = $this->render_entries(
			'<!-- wp:post-title /-->',
			array( $post_id ),
			array(
				'textColor'       => 'vivid-red',
				'backgroundColor' => 'pale-pink',
				'borderColor'     => 'black',
				'style'           => array(
					'border'   => array( 'width' => '2px' ),
					'shadow'   => 'natural',
					'spacing'  => array( 'padding' => array( 'top' => '4px' ) ),
					'elements' => array( 'link' => array( 'color' => array( 'text' => '#000000' ) ) ),
				),
			)
		);

		$this->assertStringContainsString( 'has-link-color', $output );
		$this->assertStringContainsString( 'var(--wp--preset--color--vivid-red)', $output );
		$this->assertStringContainsString( 'var(--wp--preset--color--pale-pink)', $output );
		$this->assertStringContainsString( 'has-black-border-color', $output );
		$this->assertStringContainsString( 'border-width:2px', $output );
		$this->assertStringContainsString( 'var(--wp--preset--shadow--natural)', $output );
		$this->assertStringContainsString( 'padding-top:4px', $output );
		$this->assertStringContainsString(
			'--gatherpress-calendar-dot-color:var(--wp--preset--color--vivid-red);',
			$output,
			'Failed to assert the dot color follows the text color.'
		);

		$output = $this->render_entries(
			'<!-- wp:post-title /-->',
			array( $post_id ),
			array(
				'gradient' => 'cool-to-warm',
				'shadow'   => '1px 1px #333333',
				'style'    => array( 'color' => array( 'text' => '#123456' ) ),
			)
		);

		$this->assertStringContainsString( 'color:#123456', $output );
		$this->assertStringContainsString( 'var(--wp--preset--gradient--cool-to-warm)', $output );
		$this->assertStringContainsString( '1px 1px #333333', $output, 'Failed to assert a shadow value is kept.' );

		$output = $this->render_entries(
			'<!-- wp:post-title /-->',
			array( $post_id ),
			array( 'style' => array( 'shadow' => 'var:preset|shadow|deep' ) )
		);

		$this->assertStringContainsString( 'var(--wp--preset--shadow--deep)', $output );
		$this->assertStringNotContainsString( '--gatherpress-calendar-dot-color', $output );
	}

	/**
	 * A multi-day entry tells screen readers its day in the Post Title, but not inside the modal.
	 *
	 * @covers ::filter_post_title_span
	 * @covers ::get_span_text
	 * @covers ::insert_screen_reader_text
	 * @covers ::track_modal_depth_pre
	 * @covers ::track_modal_depth_post
	 * @covers ::is_modal_block
	 *
	 * @return void
	 */
	public function test_post_title_span_text(): void {
		$event_id = $this->create_event( 'Retreat' );
		$entry    = array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) );
		$modal    = '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/modal-content --><div class="wp-block-gatherpress-modal-content">'
			. '<!-- wp:post-title /--></div><!-- /wp:gatherpress/modal-content --></div><!-- /wp:gatherpress/modal -->';

		$output = $this->render_entries( '<!-- wp:post-title {"isLink":true} /-->' . $modal, array( $entry ) );

		$this->assertStringContainsString(
			'<span class="gatherpress--screen-reader-text">, day 2 of 3</span></a>',
			$output,
			'Failed to assert the day is part of the link name.'
		);
		$this->assertSame(
			1,
			substr_count( $output, ', day 2 of 3' ),
			'Failed to assert the modal title does not change.'
		);

		$output = $this->render_entries( '<!-- wp:post-title /-->', array( $entry ) );

		$this->assertMatchesRegularExpression(
			'#Retreat<span class="gatherpress--screen-reader-text">, day 2 of 3</span></h[1-6]>#',
			$output,
			'Failed to assert the day goes inside a title without a link.'
		);

		$output = $this->render_entries( '<!-- wp:post-title {"isLink":true} /-->', array( $event_id ) );

		$this->assertStringNotContainsString( ', day ', $output, 'Failed to assert a one-day entry has no day text.' );
	}

	/**
	 * A template without a Post Title keeps the Event Date link of a multi-day event, as in 0.5.0.
	 *
	 * @covers ::render_entry_template
	 * @covers ::template_shows_post_title
	 * @covers ::filter_event_date_link
	 * @covers ::add_title_to_event_link
	 *
	 * @return void
	 */
	public function test_event_date_link_is_kept_without_post_title(): void {
		$event_id = $this->create_event( 'Retreat' );
		$template = '<!-- wp:gatherpress/event-date {"isLink":true} /-->'
			. '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:post-title /--></div><!-- /wp:gatherpress/modal -->';
		$output   = $this->render_entries(
			$template,
			array( array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) ) )
		);

		$this->assertStringContainsString(
			'wp-block-gatherpress-event-date',
			$output,
			'Failed to assert the trigger stays.'
		);
		$this->assertStringContainsString(
			'<span class="gatherpress--screen-reader-text">, Retreat, day 2 of 3</span></a>',
			$output,
			'Failed to assert the hidden title and day in the Event Date link.'
		);
	}

	/**
	 * With a Post Title as the trigger, a multi-day ribbon hides its Event Date outside the modal.
	 *
	 * @covers ::render_entry_template
	 * @covers ::template_shows_post_title
	 * @covers ::filter_multiday_event_date
	 * @covers ::is_current_entry_multi_day
	 *
	 * @return void
	 */
	public function test_multi_day_event_date_hides_outside_modal(): void {
		$event_id = $this->create_event( 'Retreat' );
		$template = '<!-- wp:post-title {"isLink":true} /--><!-- wp:gatherpress/event-date /-->';

		$output = $this->render_entries(
			$template,
			array( array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) ) )
		);
		$this->assertStringNotContainsString( 'wp-block-gatherpress-event-date', $output );

		$output = $this->render_entries( $template, array( $event_id ) );
		$this->assertStringContainsString(
			'wp-block-gatherpress-event-date',
			$output,
			'Failed to assert a one-day event keeps its date.'
		);

		$modal  = '<!-- wp:post-title /--><!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/event-date /--></div><!-- /wp:gatherpress/modal -->';
		$output = $this->render_entries( $modal, array( array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) ) ) );

		$this->assertStringContainsString(
			'wp-block-gatherpress-event-date',
			$output,
			'Failed to assert the modal keeps the date.'
		);

		$nested = '<!-- wp:group --><div class="wp-block-group"><!-- wp:post-title /--></div><!-- /wp:group -->'
			. '<!-- wp:gatherpress/event-date /-->';
		$output = $this->render_entries(
			$nested,
			array( array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) ) )
		);

		$this->assertStringNotContainsString(
			'wp-block-gatherpress-event-date',
			$output,
			'Failed to assert a Post Title in a Group is also a trigger.'
		);
		$this->assertTrue(
			Utility::invoke_hidden_method(
				Calendar_Entries::get_instance(),
				'template_shows_post_title',
				array( array( 'not a block', array( 'blockName' => 'core/post-title' ) ) )
			)
		);
	}

	/**
	 * A calendar inside an entry template leaves the filters and the modal depth of the outer entry.
	 *
	 * The outer entry has a nested calendar and an Event Date in its modal, and a Post Title after
	 * the modal. Both come after the nested calendar has rendered its own entries.
	 *
	 * @covers ::render_entry_template
	 * @covers ::add_entry_filters
	 * @covers ::remove_entry_filters
	 *
	 * @return void
	 */
	public function test_nested_calendar_keeps_outer_entry_state(): void {
		$instance = Calendar_Entries::get_instance();

		$event_id = $this->create_event( 'Retreat' );
		$template = '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/modal-content --><div class="wp-block-gatherpress-modal-content">'
			. Test_Calendar::get_calendar_markup()
			. '<!-- wp:gatherpress/event-date /-->'
			. '</div><!-- /wp:gatherpress/modal-content --></div><!-- /wp:gatherpress/modal -->'
			. '<!-- wp:post-title /-->';
		$entry    = array(
			'id'         => $event_id,
			'span'       => 'middle',
			'day_index'  => 7,
			'total_days' => 9,
		);
		$output   = $this->render_entries( $template, array( $entry ) );

		$this->assertStringContainsString(
			', day 2 of 3',
			$output,
			'Failed to assert the nested calendar renders its own entries.'
		);
		$this->assertMatchesRegularExpression(
			'#Retreat<span class="gatherpress--screen-reader-text">, day 7 of 9</span></h[1-6]>#',
			$output,
			'Failed to assert the outer Post Title keeps its filter after the nested calendar.'
		);
		$this->assertStringContainsString(
			'wp-block-gatherpress-event-date',
			$output,
			'Failed to assert the outer modal keeps its date after the nested calendar.'
		);
		$this->assertSame( 0, Utility::get_hidden_property( $instance, 'render_depth' ) );
		$this->assertSame( 0, Utility::get_hidden_property( $instance, 'modal_depth' ) );
		$this->assertFalse(
			has_filter( 'the_title', array( $instance, 'filter_empty_title' ) ),
			'Failed to assert the filters are removed after the outer entry.'
		);
	}

	/**
	 * A day cell hides the repeat sentence, unless the block sets it; the modal keeps it.
	 *
	 * @since TBD
	 *
	 * @covers ::hide_entry_repeat
	 * @covers ::add_entry_filters
	 * @covers ::remove_entry_filters
	 *
	 * @return void
	 */
	public function test_cell_hides_the_repeat_sentence(): void {
		$instance = Calendar_Entries::get_instance();
		// An occurrence the occurrence index holds: one past its horizon is a note, without a modal.
		$day      = gmdate( 'Y-m-d', strtotime( 'next monday' ) );
		$event_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'draft',
			)
		);

		( new Event( $event_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => $day,
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);

		// The Event Date block reads its event from the global post, as on a page with a calendar.
		$GLOBALS['post'] = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$entry  = array(
			array(
				'id'         => $event_id,
				'occurrence' => array(
					'recurrence_id'      => str_replace( '-', '', $day ) . 'T190000',
					'datetime_start'     => $day . ' 19:00:00',
					'datetime_start_gmt' => $day . ' 19:00:00',
					'datetime_end'       => $day . ' 20:00:00',
					'datetime_end_gmt'   => $day . ' 20:00:00',
					'timezone'           => 'UTC',
				),
			),
		);
		$repeat = 'gatherpress-event-date__repeat';
		$modal  = '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/modal-content --><div class="wp-block-gatherpress-modal-content">'
			. '<!-- wp:gatherpress/event-date /-->'
			. '</div><!-- /wp:gatherpress/modal-content --></div><!-- /wp:gatherpress/modal -->';

		$this->assertStringNotContainsString(
			$repeat,
			$this->render_entries( '<!-- wp:gatherpress/event-date /-->', $entry ),
			'A cell.'
		);
		$this->assertStringContainsString(
			$repeat,
			$this->render_entries( '<!-- wp:gatherpress/event-date {"showRepeat":true} /-->', $entry ),
			'A cell that sets it.'
		);
		$this->assertStringContainsString( $repeat, $this->render_entries( $modal, $entry ), 'The modal.' );
		$this->assertFalse( has_filter( 'render_block_data', array( $instance, 'hide_entry_repeat' ) ) );

		$other = array(
			'blockName' => 'core/paragraph',
			'attrs'     => array(),
		);

		$this->assertSame( $other, $instance->hide_entry_repeat( $other ), 'Other blocks.' );
	}

	/**
	 * A callback that throws while an entry renders leaves no filters and no entry state behind.
	 *
	 * @covers ::render_entry_template
	 *
	 * @return void
	 */
	public function test_throwing_callback_restores_state(): void {
		$instance = Calendar_Entries::get_instance();

		$event_id = $this->create_event( 'Retreat' );
		$callback = static function () {
			throw new \RuntimeException( 'Calendar entry test' );
		};

		add_action( 'gatherpress_calendar_entry_render', $callback );

		try {
			$this->render_entries( '<!-- wp:post-title /-->', array( $event_id ) );
			$this->fail( 'Failed to assert the exception reaches the caller.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Calendar entry test', $exception->getMessage() );
		} finally {
			remove_action( 'gatherpress_calendar_entry_render', $callback );
		}

		$this->assertSame( 0, Utility::get_hidden_property( $instance, 'render_depth' ) );
		$this->assertSame( 0, Utility::get_hidden_property( $instance, 'current_post_id' ) );
		$this->assertFalse(
			has_filter( 'the_title', array( $instance, 'filter_empty_title' ) ),
			'Failed to assert the filters are removed.'
		);
	}

	/**
	 * In the modal, the Event Date link gets the hidden title but not the day, as the Post Title does.
	 *
	 * @covers ::add_title_to_event_link
	 *
	 * @return void
	 */
	public function test_modal_event_date_link_has_no_span_text(): void {
		$event_id = $this->create_event( 'Retreat' );
		$template = '<!-- wp:gatherpress/event-date {"isLink":true} /-->'
			. '<!-- wp:gatherpress/modal --><div class="wp-block-gatherpress-modal">'
			. '<!-- wp:gatherpress/modal-content --><div class="wp-block-gatherpress-modal-content">'
			. '<!-- wp:gatherpress/event-date {"isLink":true} /-->'
			. '</div><!-- /wp:gatherpress/modal-content --></div><!-- /wp:gatherpress/modal -->';
		$output   = $this->render_entries(
			$template,
			array( array_merge( self::MIDDLE_DAY, array( 'id' => $event_id ) ) )
		);

		$this->assertSame(
			1,
			substr_count( $output, ', Retreat, day 2 of 3</span></a>' ),
			'Failed to assert only the trigger link gets the day.'
		);
		$this->assertSame(
			1,
			substr_count( $output, ', Retreat</span></a>' ),
			'Failed to assert the modal link gets the title without the day.'
		);
	}

	/**
	 * Entries read their day posts and template safely.
	 *
	 * @covers ::render
	 * @covers ::render_entry_inner_content
	 * @covers ::get_entry_styles_and_classes
	 * @covers ::extract_shadow_style
	 *
	 * @return void
	 */
	public function test_render_with_missing_context_and_template(): void {
		$instance = Calendar_Entries::get_instance();

		$block          = new WP_Block( array( 'blockName' => Calendar_Entries::BLOCK_NAME ) );
		$block->context = array( 'gatherpress/timeGridConfig' => new Time_Grid( true ) );

		$this->assertStringContainsString( 'gatherpress--has-time-grid', $instance->render( array(), $block ) );

		$block->context = array( 'gatherpress/dayPosts' => array( $this->mock->post()->get()->ID ) );
		$output         = $instance->render( array(), $block );

		$this->assertStringContainsString(
			'gatherpress-calendar__entry',
			$output,
			'Failed to assert an entry without a template.'
		);
		$this->assertStringNotContainsString( 'box-shadow', $output );
	}

	/**
	 * An untitled post gets a placeholder title, and the global post is restored.
	 *
	 * @covers ::filter_empty_title
	 * @covers ::render_entry_inner_content
	 *
	 * @return void
	 */
	public function test_empty_title_and_global_post(): void {
		$instance = Calendar_Entries::get_instance();

		$untitled        = $this->mock->post( array( 'post_title' => '' ) )->get();
		$page_post       = $this->mock->post( array( 'post_title' => 'The Page' ) )->get();
		$GLOBALS['post'] = $page_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$output = $this->render_entries( '<!-- wp:post-title {"isLink":true} /-->', array( $untitled->ID ) );

		$this->assertStringContainsString( '(no title)', $output );
		$this->assertSame( $page_post, $GLOBALS['post'], 'Failed to assert the page post is restored.' );

		unset( $GLOBALS['post'] );

		Utility::set_and_get_hidden_property( $instance, 'current_post_id', $untitled->ID );

		$this->assertSame( 'Other', $instance->filter_empty_title( 'Other', $page_post->ID ) );
		$this->assertSame( 'Kept', $instance->filter_empty_title( 'Kept', $untitled->ID ) );
		$this->assertSame( '(no title)', $instance->filter_empty_title( null, $untitled->ID ) );
		$this->assertSame( '(no title)', $instance->filter_empty_title( '<em></em>', $untitled->ID ) );
	}

	/**
	 * A title that starts with a `<` is not replaced by the placeholder.
	 *
	 * @since TBD
	 *
	 * @covers ::filter_empty_title
	 *
	 * @return void
	 */
	public function test_title_that_starts_with_a_less_than_is_kept(): void {
		// As an administrator saves it. Others' titles are stored with the `<` encoded.
		kses_remove_filters();

		$post_id = $this->mock->post( array( 'post_title' => '<3 WordPress' ) )->get()->ID;
		$output  = $this->render_entries( '<!-- wp:post-title {"isLink":true} /-->', array( $post_id ) );

		$this->assertStringContainsString( '3 WordPress</a>', $output );
		$this->assertStringNotContainsString( '(no title)', $output );
	}

	/**
	 * The calendar fires an action before each entry renders.
	 *
	 * @covers ::render_entry_template
	 *
	 * @return void
	 */
	public function test_entry_render_action(): void {
		$post_id  = $this->mock->post()->get()->ID;
		$received = array();
		$callback = static function ( ...$args ) use ( &$received ) {
			$received = $args;
		};

		add_action( 'gatherpress_calendar_entry_render', $callback, 10, 4 );
		$this->render_entries( '<!-- wp:post-title /-->', array( array( 'id' => $post_id ) ) );
		remove_action( 'gatherpress_calendar_entry_render', $callback );

		$this->assertSame( $post_id, $received[0] );
		$this->assertSame( 'post', $received[1] );
		$this->assertSame( 'core/post-title', $received[2][0]['blockName'] );
		$this->assertSame( array( 'id' => $post_id ), $received[3] );
	}

	/**
	 * An entry without a template renders an empty entry.
	 *
	 * @covers ::render_template
	 *
	 * @return void
	 */
	public function test_render_without_template(): void {
		$post_id = $this->mock->post()->get()->ID;
		$output  = $this->render_entries( '', array( $post_id ) );

		$this->assertStringContainsString( 'gatherpress-calendar__entry', $output );
		$this->assertMatchesRegularExpression( '#data-wp-on--focusout="actions.unfocusEvent"[^>]*></div>#', $output );
	}

	/**
	 * The filters leave other content alone.
	 *
	 * @covers ::filter_event_date_link
	 * @covers ::add_title_to_event_link
	 * @covers ::filter_post_title_span
	 * @covers ::filter_multiday_event_date
	 * @covers ::track_modal_depth_pre
	 * @covers ::track_modal_depth_post
	 * @covers ::filter_entry_context
	 *
	 * @return void
	 */
	public function test_filters_leave_other_content(): void {
		$instance = Calendar_Entries::get_instance();

		$titled   = $this->mock->post( array( 'post_title' => 'Titled' ) )->get()->ID;
		$untitled = $this->mock->post( array( 'post_title' => '' ) )->get()->ID;

		Utility::set_and_get_hidden_property( $instance, 'current_post_id', $untitled );

		$this->assertSame( '10:00', $instance->filter_event_date_link( '10:00', array() ) );
		$this->assertSame( '<a>10:00</a>', $instance->filter_event_date_link( '<a>10:00</a>', array() ) );
		$this->assertSame(
			'<a>10:00<span class="gatherpress--screen-reader-text">, Titled</span></a>',
			$instance->filter_event_date_link(
				'<a>10:00</a>',
				array( 'attrs' => array( 'postId' => $titled ) )
			),
			'Failed to assert a postId attribute names its own event.'
		);

		Utility::set_and_get_hidden_property( $instance, 'current_post_id', PHP_INT_MAX );
		$this->assertSame( '<a>10:00</a>', $instance->filter_event_date_link( '<a>10:00</a>', array() ) );

		Utility::set_and_get_hidden_property( $instance, 'current_span_data', self::MIDDLE_DAY );
		$this->assertSame( 'Plain title', $instance->filter_post_title_span( 'Plain title' ) );
		$this->assertSame(
			'<div>date</div>',
			$instance->filter_multiday_event_date( '<div>date</div>' ),
			'Failed to assert the date stays when the template shows no Post Title.'
		);

		Utility::set_and_get_hidden_property( $instance, 'current_shows_post_title', true );
		$this->assertSame( '', $instance->filter_multiday_event_date( '<div>date</div>' ) );
		$this->assertSame(
			'<a>10:00</a>',
			$instance->filter_event_date_link(
				'<a>10:00</a>',
				array( 'attrs' => array( 'postId' => $titled ) )
			),
			'Failed to assert no hidden title when the template shows the Post Title.'
		);

		$instance->track_modal_depth_pre( null, array( 'blockName' => 'gatherpress/modal' ) );
		$this->assertSame( '<div>date</div>', $instance->filter_multiday_event_date( '<div>date</div>' ) );
		$this->assertSame(
			'x',
			$instance->track_modal_depth_post( 'x', array( 'blockName' => 'core/paragraph' ) )
		);
		$this->assertSame( 1, Utility::get_hidden_property( $instance, 'modal_depth' ) );
		$instance->track_modal_depth_post( '', array( 'blockName' => 'gatherpress/modal' ) );
		$instance->track_modal_depth_post( '', array( 'blockName' => 'gatherpress/modal' ) );
		$this->assertSame( 0, Utility::get_hidden_property( $instance, 'modal_depth' ) );

		$context = $instance->filter_entry_context( array() );
		$this->assertSame( 1, $context['gatherpress/eventSlot'] );
		$this->assertSame( 'middle', $context['gatherpress/eventSpan'] );

		Utility::set_and_get_hidden_property( $instance, 'current_span_data', array() );
		$this->assertSame(
			array(
				'postType' => '',
				'postId'   => PHP_INT_MAX,
			),
			$instance->filter_entry_context( array() )
		);
	}

	/**
	 * An entry for one occurrence of a repeating event renders that occurrence, and leaves nothing behind.
	 *
	 * @since TBD
	 *
	 * @covers ::render_entry_inner_content
	 *
	 * @return void
	 */
	public function test_entry_renders_its_occurrence(): void {
		$post_id    = $this->create_event();
		$occurrence = array(
			'recurrence_id'      => '20261021T100000',
			'datetime_start'     => '2026-10-21 10:00:00',
			'datetime_start_gmt' => '2026-10-21 10:00:00',
			'datetime_end'       => '2026-10-21 12:00:00',
			'datetime_end_gmt'   => '2026-10-21 12:00:00',
			'timezone'           => 'UTC',
		);
		$seen       = '';
		$callback   = static function ( int $id ) use ( &$seen ): void {
			$seen = ( new Event( $id ) )->get_datetime()['datetime_start'];
		};

		add_action( 'gatherpress_calendar_entry_render', $callback );
		$output = $this->render_entries(
			'<!-- wp:post-title /--><!-- wp:gatherpress/event-date /-->',
			array(
				array(
					'id'         => $post_id,
					'occurrence' => $occurrence,
				),
			)
		);
		remove_action( 'gatherpress_calendar_entry_render', $callback );

		$this->assertSame( '2026-10-21 10:00:00', $seen, 'The entry renders its own occurrence.' );
		$this->assertStringContainsString( 'datetime="2026-10-21T10:00:00', $output, 'Event Date shows it.' );
		$this->assertStringNotContainsString( '2026-10-14', $output, 'Not the saved first occurrence.' );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'The occurrence is cleared after.' );
	}

	/**
	 * An entry's wrapper has the status of its own occurrence, not its event's.
	 *
	 * @since TBD
	 *
	 * @covers ::render_entry
	 *
	 * @return void
	 */
	public function test_entry_has_the_status_of_its_occurrence(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => '2099-01-05',
					'rrule'     => 'FREQ=WEEKLY;BYDAY=MO',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		$override = get_post( Occurrence_Overrides::get_instance()->save( $post_id, '20990112T190000' ) );
		$render   = fn( string $key ): string => $this->render_entries(
			'<!-- wp:post-title /-->',
			array(
				array(
					'id'         => $post_id,
					'occurrence' => Current_Occurrence::from_occurrence(
						( new Event( $post_id ) )->occurrences()->find( $key )
					),
				),
			)
		);

		Occurrence_Status::set( $override, 'canceled' );

		$this->assertStringContainsString( 'gatherpress-event-status--is-struck', $render( '20990112T190000' ) );
		$this->assertStringNotContainsString( 'gatherpress-event-status--is-struck', $render( '20990119T190000' ) );

		( new Status( $post_id ) )->set( 'canceled' );
		Occurrence_Status::set( $override, 'scheduled' );

		$this->assertStringNotContainsString( 'gatherpress-event-status--is-struck', $render( '20990112T190000' ) );
		$this->assertStringContainsString( 'gatherpress-event-status--is-struck', $render( '20990119T190000' ) );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ), 'The occurrence is cleared after.' );
	}

	/**
	 * An entry inside another entry of the same event puts the outer occurrence back, even when it throws.
	 *
	 * @since TBD
	 *
	 * @covers ::render_entry_inner_content
	 * @covers \GatherPress\Core\Event\Occurrence\Current::replace
	 *
	 * @return void
	 */
	public function test_entry_restores_the_outer_occurrence(): void {
		$post_id    = $this->create_event();
		$outer      = array(
			'recurrence_id'      => '20261014T100000',
			'datetime_start'     => '2026-10-14 10:00:00',
			'datetime_start_gmt' => '2026-10-14 10:00:00',
			'datetime_end'       => '2026-10-14 12:00:00',
			'datetime_end_gmt'   => '2026-10-14 12:00:00',
			'timezone'           => 'UTC',
		);
		$inner      = array_merge(
			$outer,
			array(
				'recurrence_id'  => '20261021T100000',
				'datetime_start' => '2026-10-21 10:00:00',
			)
		);
		$day_posts  = array(
			array(
				'id'         => $post_id,
				'occurrence' => $inner,
			),
		);
		$occurrence = Current_Occurrence::get_instance();

		$previous = $occurrence->replace( $post_id, $outer );

		// Finally: the shared instance keeps its state across tests, so a failed assertion mustn't leave an occurrence.
		try {
			$this->render_entries( '<!-- wp:post-title /-->', $day_posts );

			$this->assertSame( $outer, $occurrence->get( $post_id ), 'The outer entry keeps its occurrence.' );

			$throw = static function (): void {
				throw new \RuntimeException( 'The entry failed.' );
			};

			add_action( 'gatherpress_calendar_entry_render', $throw );

			try {
				$this->render_entries( '<!-- wp:post-title /-->', $day_posts );
			} catch ( \RuntimeException $failed ) {
				unset( $failed );
			}

			remove_action( 'gatherpress_calendar_entry_render', $throw );

			$this->assertSame( $outer, $occurrence->get( $post_id ), 'A failed entry leaves no occurrence behind.' );

			$inside = 'unset';
			$saved  = static function ( int $id ) use ( $occurrence, &$inside ): void {
				$inside = $occurrence->get( $id );
			};

			// A loop over the event's occurrences is running too, on another occurrence.
			$loop = new \WP_Query();
			$row  = get_post( $post_id );

			foreach ( $inner as $field => $value ) {
				$row->{Current_Occurrence::PROPERTY_PREFIX . $field} = $value;
			}

			$loop->post = $row;
			$occurrence->track_row( $row, $loop );

			add_action( 'gatherpress_calendar_entry_render', $saved );
			$this->render_entries(
				'<!-- wp:post-title /-->',
				array(
					array(
						'id'         => $post_id,
						'occurrence' => null,
					),
				)
			);
			remove_action( 'gatherpress_calendar_entry_render', $saved );

			$occurrence->untrack( $loop );

			$this->assertNull(
				$inside,
				'An entry without an occurrence shows the saved dates, not the outer occurrence or row.'
			);
			$this->assertSame( $outer, $occurrence->get( $post_id ), 'Then the outer occurrence is back.' );
			$this->assertSame(
				$outer,
				$occurrence->replace( $post_id, null ),
				'Replacing returns the occurrence before.'
			);
			$this->assertNull( $occurrence->replace( $post_id, null ) );
		} finally {
			$occurrence->replace( $post_id, $previous );
		}
	}

	/**
	 * An occurrence of a repeating event is keyed by its occurrence as well, so hovering it highlights only that
	 * occurrence.
	 *
	 * @since TBD
	 *
	 * @covers ::build_entry_iapi_directives
	 *
	 * @return void
	 */
	public function test_entry_key_includes_its_occurrence(): void {
		$instance = Calendar_Entries::get_instance();
		$keyed    = Utility::invoke_hidden_method(
			$instance,
			'build_entry_iapi_directives',
			array( 7, array( 'occurrence' => array( 'recurrence_id' => '20261218T190000' ) ) )
		);

		$this->assertStringContainsString( esc_attr( '"eventId":"7:20261218T190000"' ), $keyed );
		$this->assertStringContainsString(
			esc_attr( '"eventId":7' ),
			Utility::invoke_hidden_method( $instance, 'build_entry_iapi_directives', array( 7, array() ) ),
			'A one-off event keeps its ID.'
		);
	}
}
