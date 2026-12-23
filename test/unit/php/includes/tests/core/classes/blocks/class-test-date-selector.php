<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Date_Selector.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Blocks\Date_Selector;
use GatherPress\Core\Event;
use GatherPress\Core\Event\Current_Occurrence;
use GatherPress\Core\Event\Date_Pages;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_HTML_Tag_Processor;

/**
 * Class Test_Date_Selector.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Date_Selector
 */
class Test_Date_Selector extends Base {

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
	 * The key of one of the series' dates.
	 *
	 * @since TBD
	 *
	 * @param int $week The date's place, from 1.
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
				'<!-- wp:gatherpress/date-selector %s -->%s<!-- /wp:gatherpress/date-selector -->',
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
	 * Lists each date with a link to its page, and marks the one being viewed.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::render
	 * @covers ::get_event_post
	 * @covers ::render_control
	 * @covers ::render_date
	 * @covers ::render_template
	 * @covers ::wrap_date
	 *
	 * @return void
	 */
	public function test_render(): void {
		$post_id   = $this->series();
		$permalink = get_permalink( $post_id );
		$expected  = array();

		foreach ( range( 1, 5 ) as $week ) {
			$expected[ Date_Pages::url( $permalink, $this->key( $week ) ) ] = 1 === $week ? 'date' : null;
		}

		$markup = $this->render( $post_id );

		$this->assertSame( $expected, $this->links( $markup ), 'The default template links each date.' );
		$this->assertStringContainsString( 'aria-label="Event dates"', $markup );
		$this->assertStringContainsString( 'aria-label="Previous event dates"', $markup );
		$this->assertStringContainsString( 'aria-label="Next event dates"', $markup );
		$this->assertSame( 1, substr_count( $markup, 'gatherpress--is-active' ) );

		$viewed = Current_Occurrence::get_instance()->with(
			$post_id,
			( new Event( $post_id ) )->occurrences()->find( $this->key( 3 ) ),
			fn(): string => $this->render( $post_id, '', array( 'numberOfDates' => 3 ) )
		);

		$this->assertSame(
			array(
				Date_Pages::url( $permalink, $this->key( 2 ) ) => null,
				Date_Pages::url( $permalink, $this->key( 3 ) ) => 'date',
				Date_Pages::url( $permalink, $this->key( 4 ) ) => null,
			),
			$this->links( $viewed ),
			'The date being viewed is in the middle.'
		);
	}

	/**
	 * Renders its own blocks once per date, with the event as their context, and puts the page's post back.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 * @covers ::render_date
	 * @covers ::render_template
	 * @covers ::wrap_date
	 *
	 * @return void
	 */
	public function test_render_template(): void {
		$post_id = $this->series();
		$page_id = $this->factory()->post->create( array( 'post_type' => 'page' ) );

		$this->go_to( get_permalink( $page_id ) );
		the_post();

		$markup = $this->render( $post_id, '<!-- wp:post-title /-->', array( 'numberOfDates' => 2 ) );

		$this->assertSame( 2, substr_count( $markup, 'Huddle' ) );
		$this->assertSame( 1, substr_count( $markup, 'aria-current="date"' ) );
		$this->assertMatchesRegularExpression(
			'/<li class="[^"]*gatherpress--is-active" aria-current="date">/',
			$markup,
			'Without a link to the date, its item is marked.'
		);
		$this->assertSame( $page_id, get_the_ID() );
		$this->assertNull( Current_Occurrence::get_instance()->get( $post_id ) );
	}

	/**
	 * Links each date to its page on the event's plain URL too, whose own links stay plain.
	 *
	 * @since TBD
	 *
	 * @covers ::render_date
	 *
	 * @return void
	 */
	public function test_render_on_the_plain_url(): void {
		$post_id = $this->series();
		$pages   = Date_Pages::get_instance();
		$plain   = get_permalink( $post_id );

		$this->go_to( $plain );
		the_post();

		$base = Utility::get_hidden_property( $pages, 'base' );

		Utility::set_and_get_hidden_property( $pages, 'base', $GLOBALS['post'] );

		try {
			$links = array_keys( $this->links( $this->render( $post_id, '', array( 'numberOfDates' => 2 ) ) ) );
		} finally {
			Utility::set_and_get_hidden_property( $pages, 'base', $base );
		}

		$this->assertSame(
			array(
				Date_Pages::url( $plain, $this->key( 1 ) ),
				Date_Pages::url( $plain, $this->key( 2 ) ),
			),
			$links
		);
	}

	/**
	 * An all-day date in the default template shows no time, nor the comma before it.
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
	 * Marks the link to the date's page, not another link.
	 *
	 * @since TBD
	 *
	 * @covers ::wrap_date
	 *
	 * @return void
	 */
	public function test_wrap_date(): void {
		$wrap = static fn( string $markup, bool $active ): string => Utility::invoke_hidden_static_method(
			Date_Selector::class,
			'wrap_date',
			array( $markup, 'https://example.org/a/', $active )
		);
		$html = '<a href="https://example.org/b/">B</a><a href="https://example.org/a/">A</a>';

		$this->assertSame( '<li class="gatherpress-date-selector__date">' . $html . '</li>', $wrap( $html, false ) );
		$this->assertSame(
			array(
				'https://example.org/b/' => null,
				'https://example.org/a/' => 'date',
			),
			$this->links( $wrap( $html, true ) )
		);
		$this->assertSame(
			'<li class="gatherpress-date-selector__date gatherpress--is-active" aria-current="date">A</li>',
			$wrap( 'A', true )
		);
	}

	/**
	 * A button starts hidden and disabled, until the script finds it's needed.
	 *
	 * @since TBD
	 *
	 * @covers ::render_control
	 *
	 * @return void
	 */
	public function test_render_control(): void {
		$tags = new WP_HTML_Tag_Processor(
			Utility::invoke_hidden_static_method(
				Date_Selector::class,
				'render_control',
				array( 'next', 'Next', 'Next event dates', '›' )
			)
		);

		$tags->next_tag( 'button' );

		$this->assertTrue( $tags->get_attribute( 'disabled' ) );
		$this->assertTrue( $tags->get_attribute( 'hidden' ) );
		$this->assertSame( 'actions.scrollDatesNext', $tags->get_attribute( 'data-wp-on--click' ) );
		$this->assertSame( '!context.canScrollNext', $tags->get_attribute( 'data-wp-bind--disabled' ) );
	}

	/**
	 * Shows nothing for an event that doesn't repeat, a post that isn't an event, or an event the viewer can't see.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 * @covers ::get_event_post
	 *
	 * @return void
	 */
	public function test_render_nothing(): void {
		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame( '', $this->render( $single ) );
		$this->assertSame( '', $this->render( $this->factory()->post->create() ) );
		$this->assertSame( '', $this->render( 999999 ) );
		$this->assertSame( '', $this->render( $this->series( array( 'post_status' => 'draft' ) ) ) );
		$this->assertSame( '', $this->render( $this->series( array( 'post_password' => 'secret' ) ) ) );
	}
}
