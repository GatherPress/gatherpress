<?php
/**
 * Class handles unit tests for GatherPress\Core\Blocks\Occurrence_Selector.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Event;
use GatherPress\Tests\Base;

/**
 * Class Test_Occurrence_Selector.
 *
 * @coversDefaultClass \GatherPress\Core\Blocks\Occurrence_Selector
 */
class Test_Occurrence_Selector extends Base {

	/**
	 * Render a block holding a paragraph.
	 *
	 * @since TBD
	 *
	 * @param int    $post_id The event.
	 * @param string $content The inner blocks.
	 *
	 * @return string The markup.
	 */
	protected function render(
		int $post_id,
		string $content = '<!-- wp:paragraph --><p>More</p><!-- /wp:paragraph -->'
	): string {
		return do_blocks(
			sprintf(
				'<!-- wp:gatherpress/occurrence-selector {"postId":%d} -->%s'
				. '<!-- /wp:gatherpress/occurrence-selector -->',
				$post_id,
				$content
			)
		);
	}

	/**
	 * A published event repeating daily for two days, from tomorrow.
	 *
	 * @since TBD
	 *
	 * @param array<string, string> $args Post fields.
	 *
	 * @return int The post ID.
	 */
	protected function series( array $args = array() ): int {
		$post_id = $this->factory()->post->create( $args + array( 'post_type' => Event::POST_TYPE ) );

		( new Event( $post_id ) )->rules()->replace(
			array(
				array(
					'starts_on' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
					'ends_on'   => gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ),
					'rrule'     => 'FREQ=DAILY',
					'times'     => array( '19:00' ),
					'timezone'  => 'UTC',
					'duration'  => 60,
				),
			)
		);

		return $post_id;
	}

	/**
	 * Wraps its blocks in a labeled landmark that the view script starts from.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::render
	 * @covers ::get_active_occurrence
	 *
	 * @return void
	 */
	public function test_render(): void {
		$markup = $this->render( $this->series() );

		$this->assertStringStartsWith(
			'<nav class="wp-block-gatherpress-occurrence-selector" aria-label="Occurrences"',
			$markup
		);
		$this->assertStringContainsString( 'data-wp-init="callbacks.initOccurrenceSelector"', $markup );
		$this->assertStringContainsString( '<p class="wp-block-paragraph">More</p>', $markup );
	}

	/**
	 * Shows nothing for an event that doesn't repeat, a post that isn't an event, or an event the viewer can't see.
	 *
	 * @since TBD
	 *
	 * @covers ::render
	 * @covers ::get_active_occurrence
	 *
	 * @return void
	 */
	public function test_render_nothing(): void {
		$single = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );

		$this->assertSame( '', $this->render( $this->series(), '' ), 'No pattern was picked.' );
		$this->assertSame( '', $this->render( $single ) );
		$this->assertSame( '', $this->render( $this->factory()->post->create() ) );
		$this->assertSame( '', $this->render( 999999 ) );
		$this->assertSame( '', $this->render( $this->series( array( 'post_status' => 'draft' ) ) ) );
		$this->assertSame( '', $this->render( $this->series( array( 'post_password' => 'secret' ) ) ) );
	}
}
