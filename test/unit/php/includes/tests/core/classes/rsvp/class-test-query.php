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
				'name'     => 'comments_clauses',
				'priority' => 10,
				'callback' => array( $instance, 'external_key_clauses' ),
			),
			array(
				'type'     => 'action',
				'name'     => 'pre_get_comments',
				'priority' => 10,
				'callback' => array( $instance, 'vary_cache_key_by_external_key' ),
			),
			array(
				'type'     => 'filter',
				'name'     => 'wp_update_comment_data',
				'priority' => 10,
				'callback' => array( $instance, 'keep_external_key' ),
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
	 * Only a query for an external key is narrowed to it, and each key is cached apart.
	 *
	 * @since TBD
	 *
	 * @covers ::external_key_clauses
	 * @covers ::vary_cache_key_by_external_key
	 *
	 * @return void
	 */
	public function test_external_key_narrows_and_varies_the_query(): void {
		$instance = Query::get_instance();
		$query    = new WP_Comment_Query();
		$clauses  = array( 'where' => 'x' );

		$query->query_vars = array( 'cache_domain' => 'mine' );
		$instance->vary_cache_key_by_external_key( $query );

		$this->assertSame( $clauses, $instance->external_key_clauses( $clauses, $query ) );
		$this->assertSame( 'mine', $query->query_vars['cache_domain'] );

		$query->query_vars[ Query::EXTERNAL_KEY_VAR ] = "o'tickets/42";
		$instance->vary_cache_key_by_external_key( $query );

		$this->assertStringEndsWith(
			".comment_agent = 'o\\'tickets/42'",
			$instance->external_key_clauses( $clauses, $query )['where'],
			'The key is escaped.'
		);
		$this->assertSame( "mine:gatherpress_external_o'tickets/42", $query->query_vars['cache_domain'] );
	}

	/**
	 * An update keeps the user agent column only for an RSVP that has a key in it.
	 *
	 * @since TBD
	 *
	 * @covers ::keep_external_key
	 *
	 * @return void
	 */
	public function test_keep_external_key(): void {
		$instance = Query::get_instance();
		$id       = $this->factory->comment->create( array( 'comment_type' => Rsvp::COMMENT_TYPE ) );
		$redacted = array( 'comment_agent' => '' );
		$comment  = array(
			'comment_ID'    => $id,
			'comment_type'  => Rsvp::COMMENT_TYPE,
			'comment_agent' => 'tickets/42',
		);

		$this->assertSame( $redacted, $instance->keep_external_key( $redacted, $comment ), 'No external ID.' );

		add_comment_meta( $id, 'gatherpress_rsvp_external_id', 42 );

		$this->assertSame(
			array( 'comment_agent' => 'tickets/42' ),
			$instance->keep_external_key( $redacted, $comment )
		);
		$this->assertSame(
			$redacted,
			$instance->keep_external_key( $redacted, array_merge( $comment, array( 'comment_type' => 'comment' ) ) ),
			'Not an RSVP.'
		);

		$added = array( 'comment_agent' => 'tickets/43' );

		$this->assertSame(
			$added,
			$instance->keep_external_key( $added, array_merge( $comment, $redacted ) ),
			'An RSVP without a key can get one.'
		);

		$error = new WP_Error( 'stopped' );

		$this->assertSame( $error, $instance->keep_external_key( $error, $comment ) );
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
}
