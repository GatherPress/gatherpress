<?php
/**
 * Class handles unit tests for the Venue Detail block.
 *
 * @package GatherPress\Core\Blocks
 * @since 0.37.3
 */

namespace GatherPress\Tests\Core\Blocks;

use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use WP_Query;

/**
 * Class Test_Venue_Detail.
 *
 * The block renders from `render.php`, which has no class to cover.
 *
 * @coversNothing
 */
class Test_Venue_Detail extends Base {

	/**
	 * The address every venue in these tests has.
	 *
	 * @since 0.37.3
	 * @var string
	 */
	private const ADDRESS = '123 Main St, Springfield';

	/**
	 * Create a venue with an address.
	 *
	 * @since 0.37.3
	 *
	 * @param array<string, mixed> $post_args Arguments for the venue post.
	 *
	 * @return int The venue post ID.
	 */
	private function make_venue( array $post_args = array() ): int {
		$venue_id = $this->factory->post->create(
			array_merge( array( 'post_type' => Venue::POST_TYPE ), $post_args )
		);

		add_post_meta( $venue_id, 'gatherpress_address', self::ADDRESS );

		return $venue_id;
	}

	/**
	 * Render the block for a venue with no Venue block around it, the way a
	 * Query Loop of venues does.
	 *
	 * @since 0.37.3
	 *
	 * @param int $venue_id The venue post ID.
	 *
	 * @return string The rendered block.
	 */
	private function render_in_a_loop( int $venue_id ): string {
		$query = new WP_Query(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => array( 'publish', 'private' ),
				'post__in'    => array( $venue_id ),
			)
		);

		// The loop has to reach the venue, or the block would have no post to read.
		$this->assertTrue( $query->have_posts(), 'Failed to assert the loop holds the venue.' );

		$query->the_post();

		$rendered = do_blocks( '<!-- wp:gatherpress/venue-detail {"fieldType":"address"} /-->' );

		wp_reset_postdata();

		return $rendered;
	}

	/**
	 * Render the block inside a Venue block that has the venue selected.
	 *
	 * @since 0.37.3
	 *
	 * @param int $venue_id The venue post ID.
	 *
	 * @return string The rendered block.
	 */
	private function render_in_a_venue_block( int $venue_id ): string {
		return do_blocks(
			sprintf(
				'<!-- wp:gatherpress/venue {"selectedPostId":%d} -->'
				. '<!-- wp:gatherpress/venue-detail {"fieldType":"address"} /-->'
				. '<!-- /wp:gatherpress/venue -->',
				$venue_id
			)
		);
	}

	/**
	 * A published venue's detail renders for anyone, in a loop and in a Venue block.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function test_renders_for_a_published_venue(): void {
		$venue_id = $this->make_venue();

		wp_set_current_user( 0 );

		$this->assertStringContainsString(
			self::ADDRESS,
			$this->render_in_a_loop( $venue_id ),
			'Failed to assert a published venue renders its address in a loop.'
		);
		$this->assertStringContainsString(
			self::ADDRESS,
			$this->render_in_a_venue_block( $venue_id ),
			'Failed to assert a published venue renders its address in a Venue block.'
		);
	}

	/**
	 * A password-protected venue's detail renders nothing until the password
	 * is entered, wherever the block is placed.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function test_renders_nothing_for_a_protected_venue(): void {
		$venue_id = $this->make_venue( array( 'post_password' => 'secret' ) );

		wp_set_current_user( 0 );

		$this->assertSame(
			'',
			trim( $this->render_in_a_loop( $venue_id ) ),
			'Failed to assert a protected venue renders nothing in a loop.'
		);
		$this->assertStringNotContainsString(
			self::ADDRESS,
			$this->render_in_a_venue_block( $venue_id ),
			'Failed to assert a protected venue renders no address in a Venue block.'
		);
	}

	/**
	 * A private venue's detail renders nothing for a logged-out viewer, and
	 * renders for a user who can read the venue.
	 *
	 * @since 0.37.3
	 *
	 * @return void
	 */
	public function test_follows_venue_visibility(): void {
		$venue_id = $this->make_venue( array( 'post_status' => 'private' ) );

		wp_set_current_user( 0 );
		$anonymous = $this->render_in_a_loop( $venue_id );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$viewer = $this->render_in_a_loop( $venue_id );

		wp_set_current_user( 0 );

		$this->assertSame(
			'',
			trim( $anonymous ),
			'Failed to assert a private venue renders nothing for a logged-out viewer.'
		);
		$this->assertStringContainsString(
			self::ADDRESS,
			$viewer,
			'Failed to assert a private venue renders its address for a user who can read it.'
		);
	}
}
