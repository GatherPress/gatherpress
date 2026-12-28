<?php
/**
 * Unit tests for the companion uninstall task.
 *
 * @package GatherPress\Core\Uninstall
 * @since TBD
 */

namespace GatherPress\Tests\Core\Uninstall;

use GatherPress\Core\Event;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Uninstall\Companion;
use GatherPress\Core\Venue;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Term;

/**
 * Class Test_Companion.
 *
 * @coversDefaultClass \GatherPress\Core\Uninstall\Companion
 */
class Test_Companion extends Base {

	/**
	 * Registers a companion post type with a shadow taxonomy on events.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		register_post_type(
			'gp_test_play',
			array(
				'public'   => true,
				'supports' => array( 'title', 'revisions', Shadow_Source::SUPPORT ),
			)
		);
		// Shadow_Source registers shadow taxonomies on `init`, which has run by now.
		register_taxonomy( '_gp_test_play', Event::POST_TYPE, array( 'public' => false ) );
	}

	/**
	 * Removes the companion post type and its taxonomy.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unregister_taxonomy( '_gp_test_play' );
		unregister_post_type( 'gp_test_play' );

		parent::tear_down();
	}

	/**
	 * How many rows a table has for a column value.
	 *
	 * @since TBD
	 *
	 * @param string     $table  The table.
	 * @param string     $column The column.
	 * @param int|string $value  The value.
	 *
	 * @return int The number of rows.
	 */
	private function count_rows( string $table, string $column, $value ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying rows were deleted.
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %s', $table, $column, $value )
		);
	}

	/**
	 * The companion's posts go with their meta, revisions, comments and shadow terms, and events stay.
	 *
	 * @since TBD
	 *
	 * @covers ::remove
	 * @covers ::__construct
	 * @covers ::applies
	 * @covers ::post_type
	 * @covers ::uninstall_site
	 *
	 * @return void
	 */
	public function test_remove_takes_the_posts_and_their_shadow_terms(): void {
		global $wpdb;

		$play_id  = self::factory()->post->create(
			array(
				'post_type'   => 'gp_test_play',
				'post_status' => 'publish',
				'post_name'   => 'hamlet',
			)
		);
		$event_id = self::factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$term     = get_term_by( 'slug', '_hamlet', '_gp_test_play' );

		$this->assertInstanceOf( WP_Term::class, $term, 'Publishing the play creates its shadow term.' );

		add_post_meta( $play_id, 'gp_test_cast', 'Ophelia' );
		wp_set_object_terms( $event_id, array( $term->term_id ), '_gp_test_play' );
		wp_update_post(
			array(
				'ID'         => $play_id,
				'post_title' => 'Hamlet, revised',
			)
		);
		self::factory()->comment->create( array( 'comment_post_ID' => $play_id ) );

		$this->assertTrue( Companion::remove( array( 'gp_test_play' ) ) );

		$this->assertSame( 0, $this->count_rows( $wpdb->posts, 'post_type', 'gp_test_play' ), 'The play is removed.' );
		$this->assertSame( 0, $this->count_rows( $wpdb->posts, 'post_parent', $play_id ), 'Its revisions go.' );
		$this->assertSame( 0, $this->count_rows( $wpdb->postmeta, 'post_id', $play_id ), 'Its meta goes.' );
		$this->assertSame( 0, $this->count_rows( $wpdb->comments, 'comment_post_ID', $play_id ), 'Its comments go.' );
		$this->assertSame(
			0,
			$this->count_rows( $wpdb->term_taxonomy, 'taxonomy', '_gp_test_play' ),
			'Its shadow terms go.'
		);
		$this->assertSame( 1, $this->count_rows( $wpdb->posts, 'ID', $event_id ), 'The event stays.' );
		$this->assertSame(
			0,
			$this->count_rows( $wpdb->term_relationships, 'object_id', $event_id ),
			'The event is no longer tagged with the play.'
		);
	}

	/**
	 * Nothing is removed when no post type is named, or when one of them is refused.
	 *
	 * @since TBD
	 *
	 * @covers ::remove
	 *
	 * @return void
	 */
	public function test_remove_does_nothing_when_a_post_type_is_refused(): void {
		global $wpdb;

		$play_id = self::factory()->post->create( array( 'post_type' => 'gp_test_play' ) );
		$post_id = self::factory()->post->create();

		$this->assertFalse( Companion::remove( array() ), 'Nothing to remove.' );
		$this->assertFalse( Companion::remove( array( 'gp_test_play', 'post' ) ), 'A core post type is refused.' );

		$this->assertSame( 1, $this->count_rows( $wpdb->posts, 'ID', $play_id ), 'The play stays with the post.' );
		$this->assertSame( 1, $this->count_rows( $wpdb->posts, 'ID', $post_id ), 'The post stays.' );
	}

	/**
	 * WordPress's and GatherPress's post types, and names that are no post type, are refused.
	 *
	 * @since TBD
	 *
	 * @covers ::is_refused
	 *
	 * @return void
	 */
	public function test_is_refused(): void {
		$cases = array(
			'gp_test_play'                => false,
			'unregistered_type'           => false,
			'post'                        => true,
			'page'                        => true,
			'attachment'                  => true,
			'wp_template'                 => true,
			Event::POST_TYPE              => true,
			Venue::POST_TYPE              => true,
			'gatherpress_future'          => true,
			''                            => true,
			'Has Spaces'                  => true,
			'a_post_type_name_too_longer' => true,
		);

		foreach ( $cases as $post_type => $expected ) {
			$this->assertSame(
				$expected,
				Companion::is_refused( $post_type ),
				sprintf( 'Unexpected result for "%s".', $post_type )
			);
		}

		$this->assertTrue( Companion::is_refused( 42 ), 'A name must be a string.' );
	}

	/**
	 * The task always applies, as the companion owns the opt-in.
	 *
	 * @since TBD
	 *
	 * @covers ::applies
	 * @covers ::post_type
	 *
	 * @return void
	 */
	public function test_applies_and_post_type(): void {
		$task = new Companion( 'gp_test_play' );

		$this->assertTrue( $task->applies() );
		$this->assertSame( 'gp_test_play', Utility::invoke_hidden_method( $task, 'post_type' ) );
	}

	/**
	 * The function a companion calls removes the post types it names.
	 *
	 * @since TBD
	 *
	 * @return void
	 */
	public function test_gatherpress_uninstall_companion(): void {
		global $wpdb;

		require_once GATHERPRESS_CORE_PATH . '/includes/core/companion-uninstall.php';

		self::factory()->post->create( array( 'post_type' => 'gp_test_play' ) );

		$this->assertFalse( gatherpress_uninstall_companion( array() ), 'Nothing named, nothing removed.' );
		$this->assertTrue( gatherpress_uninstall_companion( array( 'post_types' => array( 'gp_test_play' ) ) ) );
		$this->assertSame( 0, $this->count_rows( $wpdb->posts, 'post_type', 'gp_test_play' ) );
	}
}
