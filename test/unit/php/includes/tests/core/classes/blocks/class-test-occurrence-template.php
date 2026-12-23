<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Occurrence_Template.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Occurrence_Template;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Occurrence\Current as Current_Occurrence;
use GatherPress\Core\Event\Occurrence\Pages as Occurrence_Pages;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Block;
use WP_Block_Supports;
use WP_HTML_Tag_Processor;
use WP_Query;

/**
 * Class Test_Occurrence_Template.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Occurrence_Template
 */
class Test_Occurrence_Template extends Base {

	/**
	 * A published event repeating weekly at 19:00 UTC for five weeks, from next week.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $args Post fields.
	 *
	 * @return int The post ID.
	 */
	protected function series( array $args = array() ): int {
		$post_id = $this->factory()->post->create(
			$args + array(
				'post_type'  => Event::POST_TYPE,
				'post_title' => 'Huddle',
			)
		);

		$this->assertTrue(
			( new Event( $post_id ) )->rules()->replace(
				array(
					array(
						'starts_on' => gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ),
						'ends_on'   => gmdate( 'Y-m-d', time() + 5 * WEEK_IN_SECONDS ),
						'rrule'     => 'FREQ=DAILY;INTERVAL=7',
						'times'     => array( '19:00' ),
						'timezone'  => 'UTC',
						'duration'  => 60,
					),
				)
			),
			'The rules are saved.'
		);

		return $post_id;
	}

	/**
	 * The key of one of the series' occurrences.
	 *
	 * @since TBD
	 *
	 * @param int $week The occurrence's place, from 1.
	 *
	 * @return string The key.
	 */
	protected function key( int $week ): string {
		return gmdate( 'Ymd', time() + $week * WEEK_IN_SECONDS ) . 'T190000';
	}

	/**
	 * Render the block for an event.
	 *
	 * @since TBD
	 *
	 * @param int                  $post_id    The event.
	 * @param string               $template   The inner blocks.
	 * @param array<string, mixed> $attributes The block's attributes.
	 *
	 * @return string The markup.
	 */
	protected function render( int $post_id, string $template = '', array $attributes = array() ): string {
		return do_blocks(
			sprintf(
				'<!-- wp:gatherpress/occurrence-selector %s --><!-- wp:group --><div class="wp-block-group">'
				. '<!-- wp:gatherpress/occurrence-template -->%s<!-- /wp:gatherpress/occurrence-template -->'
				. '</div><!-- /wp:group --><!-- /wp:gatherpress/occurrence-selector -->',
				wp_json_encode( array( 'postId' => $post_id ) + $attributes ),
				$template
			)
		);
	}

	/**
	 * The links in the markup, with their `aria-current`.
	 *
	 * @since TBD
	 *
	 * @param string $markup The markup.
	 *
	 * @return array<string, string|null> The `aria-current` values, by URL.
	 */
	protected function links( string $markup ): array {
		$tags  = new WP_HTML_Tag_Processor( $markup );
		$links = array();

		while ( $tags->next_tag( 'a' ) ) {
			$links[ $tags->get_attribute( 'href' ) ] = $tags->get_attribute( 'aria-current' );
		}

		return $links;
	}

	/**
	 * Lists each occurrence with a link to its page, and marks the one being viewed.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::render
	 * @covers ::render_occurrence
	 * @covers ::render_template
	 * @covers ::wrap_occurrence
	 *
	 * @return void
	 */
	public function test_render(): void {
		$post_id   = $this->series();
		$permalink = get_permalink( $post_id );
		$expected  = array();

		foreach ( range( 1, 5 ) as $week ) {
			$expected[ Occurrence_Pages::url( $permalink, $this->key( $week ) ) ] = 1 === $week ? 'date' : null;
		}

		$markup = $this->render( $post_id );

		$this->assertSame( $expected, $this->links( $markup ), 'The default template links each occurrence.' );
		$this->assertStringContainsString( 'aria-label="Occurrences"', $markup );
		$this->assertStringContainsString(
			'>' . gmdate( 'M j', time() + WEEK_IN_SECONDS ) . ' @ 7:00 PM</time>',
			$markup
		);
		$this->assertSame( 1, substr_count( $markup, 'gatherpress--is-active' ) );

		$viewed = Current_Occurrence::get_instance()->with(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( $this->key( 3 ) ),
			fn(): string => $this->render( $post_id, '', array( 'numberOfOccurrences' => 3 ) )
		);

		$this->assertSame(
			array(
				Occurrence_Pages::url( $permalink, $this->key( 2 ) ) => null,
				Occurrence_Pages::url( $permalink, $this->key( 3 ) ) => 'date',
				Occurrence_Pages::url( $permalink, $this->key( 4 ) ) => null,
			),
			$this->links( $viewed ),
			'The occurrence being viewed is in the middle.'
		);
	}

	/**
	 * Renders its own blocks once per occurrence, with the event as their context, and puts the page's post back.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 * @covers ::render_occurrence
	 * @covers ::render_template
	 * @covers ::wrap_occurrence
	 *
	 * @return void
	 */
	public function test_render_template(): void {
		$post_id = $this->series();
		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$this->go_to( get_permalink( $page_id ) );
		the_post();

		$markup = $this->render( $post_id, '<!-- wp:post-title /-->', array( 'numberOfOccurrences' => 2 ) );

		$this->assertSame( 2, substr_count( $markup, 'Huddle' ) );
		$this->assertSame( 1, substr_count( $markup, 'aria-current="date"' ) );
		$this->assertMatchesRegularExpression(
			'/<div role="listitem" class="gatherpress--is-active [^"]*" aria-current="date">/',
			$markup,
			'Without a link to the occurrence, its item is marked.'
		);
		$this->assertSame( $page_id, get_the_ID() );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ) );
	}

	/**
	 * Leaves a Query Loop's row as it was, so the blocks after it show the row's content and not the page's.
	 *
	 * @since TBD
	 *
	 * @covers ::render_occurrence
	 * @covers ::set_globals
	 *
	 * @return void
	 */
	public function test_render_in_a_loop(): void {
		$post_id = $this->series( array( 'post_content' => 'The event.' ) );
		$page_id = $this->factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => 'The page.',
			)
		);

		$this->go_to( get_permalink( $page_id ) );
		the_post();

		$query = new WP_Query(
			array(
				'post_type' => Event::POST_TYPE,
				'post__in'  => array( $post_id ),
			)
		);

		$query->the_post();

		$row = get_post();

		$this->assertSame( 'The event.', get_the_content(), 'The loop is on the event.' );
		$this->assertNotSame( '', $this->render( $post_id ) );
		$this->assertSame( 'The event.', get_the_content() );
		$this->assertSame( $row, get_post() );

		wp_reset_postdata();

		$this->assertSame( 'The page.', get_the_content() );
	}

	/**
	 * Links each occurrence to its page on the event's plain URL too, whose own links stay plain.
	 *
	 * @since TBD
	 *
	 * @covers ::render_occurrence
	 *
	 * @return void
	 */
	public function test_render_on_the_plain_url(): void {
		$post_id = $this->series();
		$pages   = Occurrence_Pages::get_instance();
		$plain   = get_permalink( $post_id );

		$this->go_to( $plain );
		the_post();

		$base = Utility::get_hidden_property( $pages, 'base' );

		Utility::set_and_get_hidden_property( $pages, 'base', $GLOBALS['post'] );

		try {
			$links = array_keys( $this->links( $this->render( $post_id, '', array( 'numberOfOccurrences' => 2 ) ) ) );
		} finally {
			Utility::set_and_get_hidden_property( $pages, 'base', $base );
		}

		$this->assertSame(
			array(
				Occurrence_Pages::url( $plain, $this->key( 1 ) ),
				Occurrence_Pages::url( $plain, $this->key( 2 ) ),
			),
			$links
		);
	}

	/**
	 * An all-day occurrence in the default template shows no time, nor the "@" before it.
	 *
	 * @since TBD
	 *
	 * @coversNothing
	 *
	 * @return void
	 */
	public function test_default_template_all_day(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$day     = time() + WEEK_IN_SECONDS;
		$saved   = ( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on'  => gmdate( 'Y-m-d', $day ),
					'ends_on'    => gmdate( 'Y-m-d', $day + DAY_IN_SECONDS ),
					'rrule'      => 'FREQ=DAILY',
					'is_all_day' => true,
					'timezone'   => 'UTC',
					'duration'   => 1440,
				),
			)
		);

		$this->assertTrue( $saved, is_wp_error( $saved ) ? $saved->get_error_message() : '' );
		$this->assertStringContainsString( '>' . gmdate( 'M j', $day ) . '</time>', $this->render( $post_id ) );
	}

	/**
	 * Build the renderer as WordPress does while it renders the block.
	 *
	 * @since TBD
	 *
	 * @param int $post_id The post in the block's context.
	 *
	 * @return Occurrence_Template The renderer.
	 */
	protected function template( int $post_id ): Occurrence_Template {
		$parsed = array(
			'blockName'    => Occurrence_Template::BLOCK_NAME,
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);

		WP_Block_Supports::$block_to_render = $parsed;

		try {
			return new Occurrence_Template( new WP_Block( $parsed, array( 'postId' => $post_id ) ) );
		} finally {
			WP_Block_Supports::$block_to_render = null;
		}
	}

	/**
	 * Marks the link to the occurrence's page, not another link.
	 *
	 * @since TBD
	 *
	 * @covers ::wrap_occurrence
	 *
	 * @return void
	 */
	public function test_wrap_occurrence(): void {
		$template = $this->template( $this->factory()->post->create() );
		$wrap     = static fn( string $markup, bool $active ): string => Utility::invoke_hidden_method(
			$template,
			'wrap_occurrence',
			array( $markup, 'https://example.org/a/', $active )
		);
		$html     = '<a href="https://example.org/b/">B</a><a href="https://example.org/a/">A</a>';

		$this->assertSame(
			'<div class="wp-block-gatherpress-occurrence-template">' . $html . '</div>',
			$wrap( $html, false )
		);
		$this->assertSame(
			array(
				'https://example.org/b/' => null,
				'https://example.org/a/' => 'date',
			),
			$this->links( $wrap( $html, true ) )
		);
		$this->assertSame(
			'<div class="gatherpress--is-active wp-block-gatherpress-occurrence-template" aria-current="date">A</div>',
			$wrap( 'A', true )
		);
	}

	/**
	 * Lists nothing for a post without occurrences, or no post at all, even outside an Occurrence Selector.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 *
	 * @return void
	 */
	public function test_render_nothing(): void {
		$this->assertSame( '', $this->template( $this->factory()->post->create() )->render() );
		$this->assertSame( '', $this->template( 999999 )->render() );
		$this->assertSame(
			5,
			substr_count( $this->template( $this->series() )->render(), '<time' ),
			'The context gives the event.'
		);
	}
}
