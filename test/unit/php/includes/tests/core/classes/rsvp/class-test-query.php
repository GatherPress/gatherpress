<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Query.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.30.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Response\Status;
use GatherPress\Tests\Base;
use WP_Block;
use WP_Comment;
use WP_Comment_Query;
use WP_Error;
use WP_REST_Comments_Controller;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class Test_Query.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Query
 */
class Test_Query extends Base {

	/**
	 * Coverage for __construct and setup_hooks.
	 *
	 * @covers ::__construct
	 * @covers ::setup_hooks
	 *
	 * @return void
	 */
	public function test_setup_hooks(): void {
		$instance = Query::get_instance();
		$hooks    = array(
			array(
				'type'     => 'action',
				'name'     => 'pre_get_comments',
				'priority' => 10,
				'callback' => array( $instance, 'exclude_rsvp_from_comment_query' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'comments_clauses',
				'priority' => 10,
				'callback' => array( $instance, 'taxonomy_query' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'pre_get_comments',
				'priority' => 10,
				'callback' => array( $instance, 'vary_cache_key_by_tax_query' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'get_comment',
				'priority' => 10,
				'callback' => array( $instance, 'prepare_rsvp_comment' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_prepare_comment',
				'priority' => 10,
				'callback' => array( $instance, 'mask_anonymous_rsvp_rest_author' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'rest_request_before_callbacks',
				'priority' => 10,
				'callback' => array( $instance, 'hide_rsvp_from_comment_route' ),
			),
		);

		$this->assert_hooks( $hooks, $instance );
	}

	/**
	 * Coverage for taxonomy_query method.
	 *
	 * @covers ::taxonomy_query
	 *
	 * @return void
	 */
	public function test_taxonomy_query(): void {
		$instance = Query::get_instance();
		$user_id  = $this->factory->user->create();
		$post     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$clauses  = array(
			'join'  => '',
			'where' => '',
		);
		$event    = new Event( $post->ID );

		( new Rsvp( $post->ID ) )->save( $user_id, 'attending' );

		$comment_query = new WP_Comment_Query(
			array(
				'post_id'   => $event->post->ID,
				'user_id'   => $user_id,
				'tax_query' => array( //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => Status::TAXONOMY,
						'terms'    => 'attending',
						'field'    => 'slug',
					),
				),
			)
		);

		$pieces = $instance->taxonomy_query( $clauses, $comment_query );
		$term   = get_term_by( 'slug', 'attending', Status::TAXONOMY );

		$this->assertSame(
			' LEFT JOIN wp_term_relationships ON (wp_comments.comment_ID = wp_term_relationships.object_id)',
			$pieces['join'],
			'Failed to assert that join is the same.'
		);
		$this->assertSame(
			' AND ( wp_term_relationships.term_taxonomy_id IN (' . $term->term_taxonomy_id . ') )',
			preg_replace( '/\s+/', ' ', $pieces['where'] ),
			'Failed to assert where is the same.'
		);
	}

	/**
	 * Coverage for get_rsvp and get_rsvps method.
	 *
	 * @covers ::get_rsvp
	 * @covers ::get_rsvps
	 *
	 * @return void
	 */
	public function test_get_rsvps(): void {
		$instance = Query::get_instance();

		$this->assertNull(
			$instance->get_rsvp( array() ),
			'Failed to assert null.'
		);

		$user_id_1 = $this->factory->user->create();
		$user_id_2 = $this->factory->user->create();
		$event     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$rsvp_1    = wp_insert_comment(
			array(
				'comment_post_ID' => $event->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'user_id'         => $user_id_1,
			)
		);
		$rsvp_2    = wp_insert_comment(
			array(
				'comment_post_ID' => $event->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
				'user_id'         => $user_id_2,
			)
		);

		wp_insert_comment(
			array(
				'comment_post_ID' => $event->ID,
				'comment_content' => 'Test comment 1',
				'user_id'         => $user_id_1,
			)
		);

		wp_insert_comment(
			array(
				'comment_post_ID' => $event->ID,
				'comment_content' => 'Test comment 2',
				'user_id'         => $user_id_2,
			)
		);

		$rsvp = $instance->get_rsvp(
			array(
				'post_id' => $event->ID,
				'user_id' => $user_id_2,
			),
		);

		$this->assertEquals( $rsvp_2, $rsvp->comment_ID );

		$rsvp = $instance->get_rsvp(
			array(
				'post_id' => $event->ID,
				'user_id' => $user_id_1,
			),
		);

		$this->assertEquals( $rsvp_1, (int) $rsvp->comment_ID );

		$this->assertEquals(
			2,
			count(
				$instance->get_rsvps(
					array( 'post_id' => $event->ID ),
				)
			),
			'Failed to assert 2 RSVPs to event.'
		);
	}

	/**
	 * Counts that differ only by response do not share a cached result.
	 *
	 * @covers ::vary_cache_key_by_tax_query
	 *
	 * @return void
	 */
	public function test_get_rsvps_caches_each_tax_query_apart(): void {
		$instance  = Query::get_instance();
		$event     = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$attending = $this->factory->comment->create(
			array(
				'comment_post_ID' => $event->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$waiting   = $this->factory->comment->create(
			array(
				'comment_post_ID' => $event->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		wp_set_object_terms( $attending, Status::ATTENDING->value, Status::TAXONOMY );
		wp_set_object_terms( $waiting, Status::WAITING_LIST->value, Status::TAXONOMY );

		$count = static fn( Status $status ): int => $instance->get_rsvps(
			array(
				'count'     => true,
				'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => Status::TAXONOMY,
						'field'    => 'slug',
						'terms'    => array( $status->value ),
					),
				),
			)
		);

		$this->assertSame( 2, $instance->get_rsvps( array( 'count' => true ) ) );
		$this->assertSame( 1, $count( Status::ATTENDING ) );
		$this->assertSame( 1, $count( Status::WAITING_LIST ) );

		// A response change touches only the terms, not the comment.
		wp_set_object_terms( $waiting, Status::ATTENDING->value, Status::TAXONOMY );

		$this->assertSame( 2, $count( Status::ATTENDING ) );
		$this->assertSame( 0, $count( Status::WAITING_LIST ) );
	}

	/**
	 * The cache domain varies with the tax query and keeps what came before it.
	 *
	 * @covers ::vary_cache_key_by_tax_query
	 *
	 * @return void
	 */
	public function test_vary_cache_key_by_tax_query(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars = array(
			'cache_domain' => 'mine',
			'tax_query'    => array(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		);
		$instance->vary_cache_key_by_tax_query( $query );

		$this->assertSame( 'mine', $query->query_vars['cache_domain'], 'No tax query leaves the domain alone.' );

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$query->query_vars['tax_query'] = array( array( 'taxonomy' => Status::TAXONOMY ) );
		$instance->vary_cache_key_by_tax_query( $query );

		$this->assertStringStartsWith( 'mine:gatherpress_', $query->query_vars['cache_domain'] );
	}

	/**
	 * Seeds one ordinary comment, one pingback, and one RSVP on a post.
	 *
	 * @param int $post_id The post to attach the comments to.
	 *
	 * @return array<string, int> Comment IDs keyed by `comment`, `pingback`, and `rsvp`.
	 */
	protected function seed_comment_mix( int $post_id ): array {
		return array(
			'comment'  => $this->factory->comment->create( array( 'comment_post_ID' => $post_id ) ),
			'pingback' => $this->factory->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_type'    => 'pingback',
				)
			),
			'rsvp'     => $this->factory->comment->create(
				array(
					'comment_post_ID' => $post_id,
					'comment_type'    => Rsvp::COMMENT_TYPE,
				)
			),
		);
	}

	/**
	 * Runs a comment query through the live `pre_get_comments` exclusion and
	 * returns the matching comment IDs in date order.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 *
	 * @return int[] Matching comment IDs.
	 */
	protected function query_comment_ids( array $args ): array {
		Query::get_instance();

		$query = new WP_Comment_Query(
			array_merge(
				array(
					'fields'  => 'ids',
					'orderby' => 'comment_ID',
					'order'   => 'ASC',
				),
				$args
			)
		);

		return array_values( array_map( 'intval', (array) $query->comments ) );
	}

	/**
	 * A `type` array keeps every type the caller named, and the RSVP rows drop
	 * out through `type__not_in`.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_type_array(): void {
		$post_id = $this->factory->post->create();
		$ids     = $this->seed_comment_mix( $post_id );

		$this->assertSame(
			array( $ids['comment'], $ids['pingback'] ),
			$this->query_comment_ids(
				array(
					'post_id' => $post_id,
					'type'    => array( 'comment', Rsvp::COMMENT_TYPE, 'pingback' ),
				)
			),
			'Every type the caller named except the RSVP type should be returned.'
		);
	}

	/**
	 * A `type` naming only the RSVP type returns nothing while the exclusion
	 * is active, rather than every other comment on the post.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_type_string(): void {
		$post_id = $this->factory->post->create();

		$this->seed_comment_mix( $post_id );

		$this->assertSame(
			array(),
			$this->query_comment_ids(
				array(
					'post_id' => $post_id,
					'type'    => Rsvp::COMMENT_TYPE,
				)
			),
			'An RSVP-only allow-list should return no comments while the exclusion is active.'
		);
	}

	/**
	 * With no `type` set, the query var stays empty and the RSVP type lands in
	 * `type__not_in`, so a site whose only stored comment type is the RSVP type
	 * still excludes it (#2282).
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_empty_type(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars['type']         = '';
		$query->query_vars['type__in']     = '';
		$query->query_vars['type__not_in'] = '';

		$instance->exclude_rsvp_from_comment_query( $query );

		$this->assertSame(
			'',
			$query->query_vars['type'],
			'Type should stay empty rather than being rebuilt from the stored comment types.'
		);
		$this->assertSame(
			array( Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'RSVP type should be excluded through type__not_in.'
		);
	}

	/**
	 * A caller asking for `all` still gets every non-RSVP comment and no RSVPs.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_type_all(): void {
		$post_id = $this->factory->post->create();
		$ids     = $this->seed_comment_mix( $post_id );

		$this->assertSame(
			array( $ids['comment'], $ids['pingback'] ),
			$this->query_comment_ids(
				array(
					'post_id' => $post_id,
					'type'    => 'all',
				)
			),
			'Asking for all types should return everything but the RSVP.'
		);
	}

	/**
	 * The RSVP type is appended to whatever `type__not_in` the caller passed,
	 * string or array, without duplicating it.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_merges_into_existing_type_not_in(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars['type']         = '';
		$query->query_vars['type__in']     = '';
		$query->query_vars['type__not_in'] = 'pingback';

		$instance->exclude_rsvp_from_comment_query( $query );

		$this->assertSame(
			array( 'pingback', Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'A string type__not_in should become an array that keeps the caller type.'
		);

		$query = new WP_Comment_Query();

		$query->query_vars['type']         = '';
		$query->query_vars['type__in']     = '';
		$query->query_vars['type__not_in'] = array( 'trackback', Rsvp::COMMENT_TYPE );

		$instance->exclude_rsvp_from_comment_query( $query );

		$this->assertSame(
			array( 'trackback', Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'An RSVP type already in type__not_in should not be duplicated.'
		);
	}

	/**
	 * A query that only sets `type__in` keeps `type` empty, so core's merge of
	 * the two does not widen it to every stored comment type (#1637).
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_keeps_type_in_only_query_narrow(): void {
		Query::get_instance();

		$post_id = $this->factory->post->create();

		$this->factory->comment->create( array( 'comment_post_ID' => $post_id ) );
		$this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$custom_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'custom_type',
			)
		);

		$query = new WP_Comment_Query(
			array(
				'post_id'  => $post_id,
				'type__in' => array( 'custom_type' ),
				'fields'   => 'ids',
			)
		);

		$this->assertSame( '', $query->query_vars['type'], 'Type should not be rebuilt when only type__in is set.' );
		$this->assertSame(
			array( $custom_id ),
			array_map( 'intval', $query->comments ),
			'Only the type__in comment should be returned.'
		);
	}

	/**
	 * Reproduces #2282: with the RSVP type as the only comment type stored, the
	 * comments block's query still comes back empty, and returns only the
	 * ordinary comment once one exists.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_rsvp_is_excluded_when_it_is_the_only_comment_type(): void {
		Query::get_instance();

		$post_id = $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$user_id = $this->factory->user->create();

		( new Rsvp( $post_id ) )->save( $user_id, 'attending' );

		$block          = new WP_Block( array( 'blockName' => 'core/comments' ) );
		$block->context = array( 'postId' => $post_id );

		$query = new WP_Comment_Query( build_comment_query_vars_from_block( $block ) );

		$this->assertContains(
			Rsvp::COMMENT_TYPE,
			$query->query_vars['type__not_in'],
			'The RSVP type should be excluded through type__not_in.'
		);
		$this->assertSame( array(), $query->comments, 'The RSVP should not surface as a comment.' );

		$comment_id = $this->factory->comment->create( array( 'comment_post_ID' => $post_id ) );

		$query = new WP_Comment_Query( build_comment_query_vars_from_block( $block ) );

		// Threaded results are keyed by comment ID, so compare values only.
		$this->assertSame(
			array( $comment_id ),
			array_values(
				array_map( static fn ( WP_Comment $comment ): int => (int) $comment->comment_ID, $query->comments )
			),
			'Only the ordinary comment should be returned.'
		);
	}

	/**
	 * A `type__in` array keeps every type the caller named, and the RSVP rows
	 * drop out through `type__not_in`.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_type_in_array(): void {
		$post_id = $this->factory->post->create();
		$ids     = $this->seed_comment_mix( $post_id );

		$this->assertSame(
			array( $ids['comment'], $ids['pingback'] ),
			$this->query_comment_ids(
				array(
					'post_id'  => $post_id,
					'type__in' => array( 'comment', Rsvp::COMMENT_TYPE, 'pingback' ),
				)
			),
			'Every type the caller named except the RSVP type should be returned.'
		);
	}

	/**
	 * A `type__in` naming only the RSVP type returns nothing while the
	 * exclusion is active, rather than every other comment on the post.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_from_type_in_string(): void {
		$post_id = $this->factory->post->create();

		$this->seed_comment_mix( $post_id );

		$this->assertSame(
			array(),
			$this->query_comment_ids(
				array(
					'post_id'  => $post_id,
					'type__in' => Rsvp::COMMENT_TYPE,
				)
			),
			'An RSVP-only type__in should return no comments while the exclusion is active.'
		);
	}

	/**
	 * `type` and `type__in` are both left as the caller wrote them; only
	 * `type__not_in` changes.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_handles_both_type_vars(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars['type']     = array( 'comment', Rsvp::COMMENT_TYPE );
		$query->query_vars['type__in'] = array( 'pingback', Rsvp::COMMENT_TYPE );

		$instance->exclude_rsvp_from_comment_query( $query );

		$this->assertSame(
			array( 'comment', Rsvp::COMMENT_TYPE ),
			$query->query_vars['type'],
			'Type should be left as the caller set it.'
		);
		$this->assertSame(
			array( 'pingback', Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__in'],
			'Type__in should be left as the caller set it.'
		);
		$this->assertSame(
			array( Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'RSVP type should be excluded through type__not_in.'
		);
	}

	/**
	 * Test the gatherpress_rsvp_comment_query_exclusion filter short-circuits
	 * the exclusion when an integration returns false, so the RSVP type never
	 * reaches `type__not_in` and RSVP rows come back.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_filter_can_short_circuit(): void {
		$post_id = $this->factory->post->create();
		$ids     = $this->seed_comment_mix( $post_id );

		add_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_false' );
		$results = $this->query_comment_ids( array( 'post_id' => $post_id ) );
		remove_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_false' );

		$this->assertSame(
			array( $ids['comment'], $ids['pingback'], $ids['rsvp'] ),
			$results,
			'Opting out through the filter should let the RSVP through.'
		);
	}

	/**
	 * Test the gatherpress_rsvp_comment_query_exclusion filter receives the
	 * live WP_Comment_Query as its second argument, which integrations rely on
	 * to scope the opt-out to specific queries.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_filter_receives_query_argument(): void {
		$instance       = Query::get_instance();
		$query          = new WP_Comment_Query();
		$captured_query = null;

		$query->query_vars['type']     = array( 'comment', Rsvp::COMMENT_TYPE );
		$query->query_vars['type__in'] = '';

		$callback = static function ( bool $exclude, WP_Comment_Query $passed_query ) use ( &$captured_query ): bool {
			$captured_query = $passed_query;
			return $exclude;
		};

		add_filter( 'gatherpress_rsvp_comment_query_exclusion', $callback, 10, 2 );
		$instance->exclude_rsvp_from_comment_query( $query );
		remove_filter( 'gatherpress_rsvp_comment_query_exclusion', $callback, 10 );

		$this->assertSame(
			$query,
			$captured_query,
			'Filter should receive the live WP_Comment_Query as its second argument'
		);
	}

	/**
	 * Test the default value of gatherpress_rsvp_comment_query_exclusion is
	 * true so the exclusion stays in effect for sites that do not hook the
	 * filter, and that an integration explicitly returning true preserves the
	 * existing behavior.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_filter_default_preserves_exclusion(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars['type']     = array( 'comment', Rsvp::COMMENT_TYPE );
		$query->query_vars['type__in'] = '';

		add_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_true' );
		$instance->exclude_rsvp_from_comment_query( $query );
		remove_filter( 'gatherpress_rsvp_comment_query_exclusion', '__return_true' );

		$this->assertSame(
			array( Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'Returning true from the filter should preserve the existing exclusion behavior'
		);
	}

	/**
	 * Test excluding RSVP leaves allow-lists alone when RSVP is not present in them.
	 *
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_exclude_rsvp_no_change_when_not_present(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();

		$query->query_vars['type']     = array( 'comment', 'pingback' );
		$query->query_vars['type__in'] = array( 'custom', 'review' );

		$instance->exclude_rsvp_from_comment_query( $query );

		$this->assertSame(
			array( 'comment', 'pingback' ),
			$query->query_vars['type'],
			'Type array should remain unchanged when RSVP is not present'
		);
		$this->assertSame(
			array( 'custom', 'review' ),
			$query->query_vars['type__in'],
			'Type__in array should remain unchanged when RSVP is not present'
		);
		$this->assertSame(
			array( Rsvp::COMMENT_TYPE ),
			$query->query_vars['type__not_in'],
			'RSVP type should still be excluded through type__not_in'
		);
	}

	/**
	 * `get_rsvps()` honors a caller-provided `post_type` so per-post-type
	 * callers (like the RSVPs admin pages) can narrow results, while still
	 * defaulting to every RSVP-supporting post type (#1849).
	 *
	 * @covers ::get_rsvps
	 *
	 * @return void
	 */
	public function test_get_rsvps_honors_post_type_argument(): void {
		register_post_type(
			'gatherpress_probe',
			array(
				'public'   => true,
				'supports' => array( 'title', 'gatherpress-rsvp' ),
			)
		);

		$instance = Query::get_instance();
		$event    = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();
		$probe_id = $this->factory->post->create(
			array(
				'post_type'   => 'gatherpress_probe',
				'post_status' => 'publish',
			)
		);

		wp_insert_comment(
			array(
				'comment_post_ID' => $event->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		wp_insert_comment(
			array(
				'comment_post_ID' => $probe_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->assertSame(
			1,
			$instance->get_rsvps(
				array(
					'count'     => true,
					'post_type' => 'gatherpress_probe',
				)
			),
			'A provided post_type should narrow results to that post type.'
		);

		$this->assertSame(
			2,
			$instance->get_rsvps( array( 'count' => true ) ),
			'Without a post_type, every RSVP-supporting post type is included.'
		);

		unregister_post_type( 'gatherpress_probe' );
	}

	/**
	 * Test get_rsvps with count parameter returns integer.
	 *
	 * @covers ::get_rsvps
	 *
	 * @return void
	 */
	public function test_get_rsvps_with_count(): void {
		$instance = Query::get_instance();
		$event    = $this->mock->post( array( 'post_type' => Event::POST_TYPE ) )->get();

		// Create multiple RSVPs.
		for ( $i = 0; $i < 3; $i++ ) {
			$this->factory->comment->create(
				array(
					'comment_post_ID' => $event->ID,
					'comment_type'    => Rsvp::COMMENT_TYPE,
				)
			);
		}

		$count = $instance->get_rsvps(
			array(
				'post_id' => $event->ID,
				'count'   => true,
			)
		);

		$this->assertIsInt( $count, 'Count should return an integer' );
		$this->assertEquals( 3, $count, 'Should return count of 3 RSVPs' );
	}

	/**
	 * Test taxonomy_query with empty tax_query.
	 *
	 * @covers ::taxonomy_query
	 *
	 * @return void
	 */
	public function test_taxonomy_query_with_empty_tax_query(): void {
		$instance = Query::get_instance();
		$clauses  = array(
			'join'  => ' ORIGINAL JOIN',
			'where' => ' ORIGINAL WHERE',
		);

		$comment_query = new WP_Comment_Query();

		// No tax_query set.
		$result = $instance->taxonomy_query( $clauses, $comment_query );

		// Clauses should be unchanged.
		$this->assertSame(
			' ORIGINAL JOIN',
			$result['join'],
			'Join should remain unchanged when tax_query is empty'
		);
		$this->assertSame(
			' ORIGINAL WHERE',
			$result['where'],
			'Where should remain unchanged when tax_query is empty'
		);
	}

	/**
	 * Builds an RSVP comment, optionally flagged anonymous.
	 *
	 * @param bool $anonymous Whether the responder asked to stay anonymous.
	 *
	 * @return WP_Comment The RSVP comment.
	 */
	protected function make_rsvp_comment( bool $anonymous ): WP_Comment {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author'       => 'Real Name',
				'comment_author_email' => 'real@example.test',
				'comment_author_url'   => 'https://example.test/real',
			)
		);

		if ( $anonymous ) {
			update_comment_meta( $comment_id, Rsvp::ANONYMOUS_META_KEY, 1 );
		}

		// WP_Comment::get_instance() skips the `get_comment` filter, so this
		// returns the stored comment rather than one the mask already touched.
		return WP_Comment::get_instance( $comment_id );
	}

	/**
	 * An anonymous responder's identity is withheld from a viewer who cannot
	 * edit posts, and the stored comment keeps its real values.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_for_public(): void {
		$instance = Query::get_instance();

		wp_set_current_user( 0 );

		$comment = $this->make_rsvp_comment( true );
		$masked  = $instance->prepare_rsvp_comment( $comment );

		$this->assertSame( __( 'Anonymous', 'gatherpress' ), $masked->comment_author );
		$this->assertSame( '', $masked->comment_author_email );
		$this->assertSame( '', $masked->comment_author_url );
		$this->assertSame(
			'Real Name',
			$comment->comment_author,
			'The mask is applied to a clone, so the original keeps its values.'
		);
	}

	/**
	 * The identity is left alone for anything that is not an anonymous RSVP
	 * being read by an unprivileged viewer.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_leaves_others_alone(): void {
		$instance = Query::get_instance();

		wp_set_current_user( 0 );

		$this->assertNull(
			$instance->prepare_rsvp_comment( null ),
			'A value that is not a comment passes through untouched.'
		);

		$regular = get_comment( $this->factory->comment->create( array( 'comment_author' => 'Real Name' ) ) );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $regular )->comment_author,
			'A comment that is not an RSVP is never masked.'
		);

		$named = $this->make_rsvp_comment( false );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $named )->comment_author,
			'An RSVP that is not anonymous keeps its identity.'
		);

		$anonymous = $this->make_rsvp_comment( true );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			'Real Name',
			$instance->prepare_rsvp_comment( $anonymous )->comment_author,
			'A viewer who can edit posts still sees the responder.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * The REST response withholds the author ID for a masked responder, and
	 * leaves every other response untouched.
	 *
	 * @covers ::mask_anonymous_rsvp_rest_author
	 *
	 * @return void
	 */
	public function test_mask_anonymous_rsvp_rest_author(): void {
		$instance = Query::get_instance();

		wp_set_current_user( 0 );

		$masked = $instance->prepare_rsvp_comment( $this->make_rsvp_comment( true ) );
		$this->assertSame(
			0,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$masked
			)->get_data()['author'],
			'A masked responder has no author ID in the response.'
		);

		$this->assertArrayNotHasKey(
			'author',
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'id' => 1 ) ),
				$masked
			)->get_data(),
			'A response without an author field is left as it is.'
		);

		$this->assertSame(
			7,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$this->make_rsvp_comment( false )
			)->get_data()['author'],
			'An RSVP that is not masked keeps its author ID.'
		);

		$regular = get_comment(
			$this->factory->comment->create(
				array( 'comment_author' => __( 'Anonymous', 'gatherpress' ) )
			)
		);
		$this->assertSame(
			7,
			$instance->mask_anonymous_rsvp_rest_author(
				new WP_REST_Response( array( 'author' => 7 ) ),
				$regular
			)->get_data()['author'],
			'A non-RSVP comment named Anonymous is not treated as masked.'
		);
	}

	/**
	 * Anonymity yields only to the capability that manages RSVPs, so roles that
	 * can write posts without moderating them still see a masked responder.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_pivots_on_rsvp_capability(): void {
		$instance = Query::get_instance();
		$comment  = $this->make_rsvp_comment( true );
		$expected = array(
			'subscriber'    => __( 'Anonymous', 'gatherpress' ),
			'contributor'   => __( 'Anonymous', 'gatherpress' ),
			'author'        => __( 'Anonymous', 'gatherpress' ),
			'editor'        => 'Real Name',
			'administrator' => 'Real Name',
		);

		foreach ( $expected as $role => $author ) {
			wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );

			$this->assertSame(
				$author,
				$instance->prepare_rsvp_comment( $comment )->comment_author,
				sprintf( 'A %s sees the wrong responder.', $role )
			);
		}

		wp_set_current_user( 0 );
	}

	/**
	 * A response saved through the store carries no author URL, so the
	 * responder's profile is resolved from their account -- unless a URL was
	 * already saved with it, or the responder is withheld.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_resolves_author_url(): void {
		$instance = Query::get_instance();
		$user_id  = $this->factory->user->create();

		wp_set_current_user( 0 );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => '',
			)
		);
		$comment    = WP_Comment::get_instance( $comment_id );

		$this->assertSame(
			get_author_posts_url( $user_id ),
			$instance->prepare_rsvp_comment( $comment )->comment_author_url,
			'An empty author URL resolves to the responder profile.'
		);

		$saved_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => 'https://example.test/saved',
			)
		);

		$this->assertSame(
			'https://example.test/saved',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $saved_id ) )->comment_author_url,
			'A URL saved with the response is kept, so a URL identity is never rewritten.'
		);

		$guest_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => 0,
				'comment_author_url' => '',
			)
		);

		$this->assertSame(
			'',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $guest_id ) )->comment_author_url,
			'A response with no account behind it resolves to nothing.'
		);

		$anonymous_id = $this->factory->comment->create(
			array(
				'comment_type'       => Rsvp::COMMENT_TYPE,
				'user_id'            => $user_id,
				'comment_author_url' => '',
			)
		);
		update_comment_meta( $anonymous_id, Rsvp::ANONYMOUS_META_KEY, 1 );

		$this->assertSame(
			'',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $anonymous_id ) )->comment_author_url,
			'A withheld responder is never linked.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			get_author_posts_url( $user_id ),
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $anonymous_id ) )->comment_author_url,
			'A viewer who already sees the responder gets the link too.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * A response saved before the store stopped writing an address into the
	 * display-name column still carries one, so it is withheld on read.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_a_stored_address(): void {
		$instance = Query::get_instance();
		$email    = 'legacy-row@example.test';
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => $email,
					'comment_author_email' => $email,
					'user_id'              => 0,
				)
			)
		);

		wp_set_current_user( 0 );
		$this->assertSame(
			__( 'Attendee', 'gatherpress' ),
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'An address standing in for a name is withheld.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame(
			$email,
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'Whoever manages RSVPs still sees what was saved.'
		);

		wp_set_current_user( 0 );
	}

	/**
	 * An account whose display name is an address keeps it, because that is
	 * what core publishes for anyone who registered with one.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_keeps_a_display_name_that_is_an_address(): void {
		$instance = Query::get_instance();
		$user_id  = $this->factory->user->create(
			array(
				'display_name' => 'login@example.test',
				'user_email'   => 'account@example.test',
			)
		);
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => 'login@example.test',
					'comment_author_email' => 'account@example.test',
					'user_id'              => $user_id,
				)
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame(
			'login@example.test',
			$instance->prepare_rsvp_comment( $comment )->comment_author,
			'A name that merely looks like an address is not the legacy write, so it stands.'
		);
	}

	/**
	 * A response that both carries a stored address and lacks a URL gets both
	 * treatments, because the two conditions are independent.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_withholds_an_address_and_still_resolves_the_url(): void {
		$instance = Query::get_instance();
		$email    = 'both@example.test';
		$user_id  = $this->factory->user->create( array( 'user_email' => $email ) );
		$comment  = WP_Comment::get_instance(
			$this->factory->comment->create(
				array(
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author'       => $email,
					'comment_author_email' => $email,
					'comment_author_url'   => '',
					'user_id'              => $user_id,
				)
			)
		);

		wp_set_current_user( 0 );

		$prepared = $instance->prepare_rsvp_comment( $comment );

		$this->assertSame(
			__( 'Attendee', 'gatherpress' ),
			$prepared->comment_author,
			'The stored address is still withheld.'
		);
		$this->assertSame(
			get_author_posts_url( $user_id ),
			$prepared->comment_author_url,
			'And the link the store never wrote is still resolved.'
		);
	}

	/**
	 * Two columns that match on something other than an address are left
	 * alone, since there is no address to keep back.
	 *
	 * @covers ::prepare_rsvp_comment
	 *
	 * @return void
	 */
	public function test_prepare_rsvp_comment_keeps_matching_columns_that_are_not_an_address(): void {
		global $wpdb;

		$instance   = Query::get_instance();
		$comment_id = $this->factory->comment->create(
			array(
				'comment_type'   => Rsvp::COMMENT_TYPE,
				'comment_author' => 'Bob Smith',
				'user_id'        => 0,
			)
		);

		// Written directly because the comment API sanitizes the address
		// column; only an import or a migration reaches this shape.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->comments,
			array( 'comment_author_email' => 'Bob Smith' ),
			array( 'comment_ID' => $comment_id )
		);
		clean_comment_cache( $comment_id );

		wp_set_current_user( 0 );

		$this->assertSame(
			'Bob Smith',
			$instance->prepare_rsvp_comment( WP_Comment::get_instance( $comment_id ) )->comment_author,
			'Matching columns holding a name rather than an address are not renamed.'
		);
	}

	/**
	 * Make a published event with one approved RSVP from a member.
	 *
	 * @since 0.37.2
	 *
	 * @return array{event: int, member: int, rsvp: int} The event, the member and the RSVP comment IDs.
	 */
	protected function make_approved_member_rsvp(): array {
		$event_id = $this->factory->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$member   = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$rsvp_id  = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $event_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
				'comment_author'   => 'Member Name',
				'user_id'          => $member,
			)
		);

		return array(
			'event'  => $event_id,
			'member' => $member,
			'rsvp'   => $rsvp_id,
		);
	}

	/**
	 * Send a request through the REST server.
	 *
	 * @since 0.37.2
	 *
	 * @param string               $method The HTTP method.
	 * @param string               $route  The route.
	 * @param array<string, mixed> $query  Query parameters.
	 *
	 * @return WP_REST_Response The response.
	 */
	protected function rest( string $method, string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	/**
	 * The comment route answers for an RSVP as it does for a comment ID that
	 * does not exist, unless the caller manages RSVPs, can edit the comment,
	 * or wrote the RSVP.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_answers_for_an_rsvp_as_for_a_missing_comment(): void {
		$ids     = $this->make_approved_member_rsvp();
		$route   = '/wp/v2/comments/' . $ids['rsvp'];
		$missing = $this->rest( 'GET', '/wp/v2/comments/' . ( $ids['rsvp'] + 1000 ) );

		$this->assertSame( 404, $missing->get_status(), 'A comment ID that does not exist gets a 404.' );

		wp_set_current_user( 0 );
		$this->assertSame( 404, $this->rest( 'GET', $route )->get_status(), 'Logged out.' );
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'GET', $route )->get_data(),
			'Logged out: the same body as a comment ID that does not exist.'
		);
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'GET', $route, array( 'context' => 'embed' ) )->get_data(),
			'Logged out, embed context: the same body as a comment ID that does not exist.'
		);
		$this->assertSame(
			array( $missing->get_status(), $missing->get_data() ),
			array( $this->rest( 'DELETE', $route )->get_status(), $this->rest( 'DELETE', $route )->get_data() ),
			'Logged out, delete: the same answer as a comment ID that does not exist.'
		);
		$this->assertSame(
			$missing->get_data(),
			$this->rest( 'POST', $route )->get_data(),
			'Logged out, update: the same body as a comment ID that does not exist.'
		);

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame(
			array( 404, $missing->get_data() ),
			array( $this->rest( 'GET', $route )->get_status(), $this->rest( 'GET', $route )->get_data() ),
			'A member who did not write the RSVP: the same answer as a comment ID that does not exist.'
		);

		wp_set_current_user( $ids['member'] );
		$own = $this->rest( 'GET', $route );
		$this->assertSame( 200, $own->get_status(), 'The member who wrote the RSVP reads it.' );
		$this->assertSame( $ids['rsvp'], $own->get_data()['id'] );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'An editor reads the RSVP.' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'An administrator reads the RSVP.' );

		// The author of the event can edit its comments without managing RSVPs.
		$author = $this->factory->user->create( array( 'role' => 'author' ) );
		wp_update_post(
			array(
				'ID'          => $ids['event'],
				'post_author' => $author,
			)
		);
		wp_set_current_user( $author );
		$this->assertFalse( current_user_can( Rsvp::CAPABILITY ), 'An author does not manage RSVPs.' );
		$this->assertSame( 200, $this->rest( 'GET', $route )->get_status(), 'The author of the event reads the RSVP.' );
	}

	/**
	 * An RSVP sent without a site account has no owner on the comment route,
	 * so a visitor, whose user ID is also 0, does not read it as theirs.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_hides_an_rsvp_without_an_account(): void {
		$ids     = $this->make_approved_member_rsvp();
		$rsvp_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $ids['event'],
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_approved'     => 1,
				'comment_author'       => 'Email Name',
				'comment_author_email' => 'email@example.test',
				'user_id'              => 0,
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame( 404, $this->rest( 'GET', '/wp/v2/comments/' . $rsvp_id )->get_status() );
	}

	/**
	 * The member who sent an anonymous RSVP still reads it on the comment
	 * route, with the author withheld as for anyone else.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_answers_the_owner_of_an_anonymous_rsvp(): void {
		$ids = $this->make_approved_member_rsvp();

		add_comment_meta( $ids['rsvp'], Rsvp::ANONYMOUS_META_KEY, 1 );
		wp_set_current_user( $ids['member'] );

		$response = $this->rest( 'GET', '/wp/v2/comments/' . $ids['rsvp'] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $ids['rsvp'], $response->get_data()['id'] );
		$this->assertSame( 0, $response->get_data()['author'], 'The author is withheld.' );
	}

	/**
	 * A comment that is not an RSVP reads as it always has.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_comment_route_leaves_other_comments_alone(): void {
		$post_id    = $this->factory->post->create( array( 'post_status' => 'publish' ) );
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_approved' => 1,
			)
		);

		wp_set_current_user( 0 );

		$this->assertSame(
			200,
			$this->rest( 'GET', '/wp/v2/comments/' . $comment_id )->get_status(),
			'An approved comment still reads for a visitor.'
		);
	}

	/**
	 * The check leaves alone a request it does not apply to, and an error an
	 * earlier step already returned.
	 *
	 * @since 0.37.2
	 * @covers ::hide_rsvp_from_comment_route
	 *
	 * @return void
	 */
	public function test_hide_rsvp_from_comment_route_passes_other_requests_through(): void {
		$instance = Query::get_instance();
		$ids      = $this->make_approved_member_rsvp();
		$request  = new WP_REST_Request( 'GET', '/wp/v2/comments/' . $ids['rsvp'] );
		$request->set_url_params( array( 'id' => $ids['rsvp'] ) );
		$comments = new WP_REST_Comments_Controller();
		$error    = new WP_Error( 'earlier', 'Earlier error.' );

		wp_set_current_user( 0 );

		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => 'strlen' ), $request ),
			'A handler that is not a callback array is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array(), $request ),
			'A handler with no callback is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => array() ), $request ),
			'A callback array with no object is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route( null, array( 'callback' => array( $comments ) ), $request ),
			'A callback array with no method is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( new WP_REST_Posts_Controller( 'post' ), 'get_item' ) ),
				$request
			),
			'A handler from another controller is left alone.'
		);
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( $comments, 'get_items' ) ),
				$request
			),
			'The comment list is left to the query, which already leaves RSVPs out.'
		);
		$this->assertSame(
			$error,
			$instance->hide_rsvp_from_comment_route(
				$error,
				array( 'callback' => array( $comments, 'get_item' ) ),
				$request
			),
			'An error from an earlier step is kept.'
		);

		$hidden = $instance->hide_rsvp_from_comment_route(
			null,
			array( 'callback' => array( $comments, 'get_item' ) ),
			$request
		);

		$this->assertInstanceOf( WP_Error::class, $hidden );
		$this->assertSame( 'rest_comment_invalid_id', $hidden->get_error_code() );
		$this->assertSame( array( 'status' => 404 ), $hidden->get_error_data() );

		$request->set_url_params( array( 'id' => $ids['rsvp'] + 1000 ) );
		$this->assertNull(
			$instance->hide_rsvp_from_comment_route(
				null,
				array( 'callback' => array( $comments, 'get_item' ) ),
				$request
			),
			'A comment ID that does not exist is left for core to answer.'
		);
	}

	/**
	 * The comment list does not return RSVPs to a visitor, whichever way the
	 * request names them.
	 *
	 * @since 0.37.2
	 * @covers ::exclude_rsvp_from_comment_query
	 *
	 * @return void
	 */
	public function test_comment_list_does_not_return_rsvps(): void {
		$ids = $this->make_approved_member_rsvp();

		wp_set_current_user( 0 );

		$this->assertSame(
			array(),
			$this->rest( 'GET', '/wp/v2/comments', array( 'post' => $ids['event'] ) )->get_data(),
			'Listed by event.'
		);
		$this->assertSame(
			array(),
			$this->rest( 'GET', '/wp/v2/comments', array( 'include' => array( $ids['rsvp'] ) ) )->get_data(),
			'Listed by ID.'
		);
		$this->assertSame(
			401,
			$this->rest( 'GET', '/wp/v2/comments', array( 'type' => Rsvp::COMMENT_TYPE ) )->get_status(),
			'Core does not let a visitor list comments by type.'
		);

		// Roles that can write posts may list by type; the list is still empty.
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame(
			array(),
			$this->rest(
				'GET',
				'/wp/v2/comments',
				array(
					'type' => Rsvp::COMMENT_TYPE,
					'post' => $ids['event'],
				)
			)->get_data(),
			'Listed by type.'
		);
	}
}
