<?php
/**
 * Class handles unit tests for GatherPress\Core\Rsvp\Token.
 *
 * @package GatherPress\Core\Rsvp
 * @since 0.33.0
 */

namespace GatherPress\Tests\Core\Rsvp;

use GatherPress\Core\Event;
use GatherPress\Core\Rsvp\Cache;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Schedule_Change;
use GatherPress\Core\Rsvp\Token;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;
use WP_Comment;
use WP_Post;

/**
 * Class Test_Token.
 *
 * @coversDefaultClass \GatherPress\Core\Rsvp\Token
 */
class Test_Token extends Base {

	/**
	 * Coverage for __construct method with invalid comment ID.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct_with_invalid_comment_id(): void {
		$token = new Token( 0 );
		$this->assertNull( $token->get_comment() );

		$token = new Token( -1 );
		$this->assertNull( $token->get_comment() );
	}

	/**
	 * Coverage for __construct method with non-existent comment.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct_with_non_existent_comment(): void {
		$token = new Token( 999999 );
		$this->assertNull( $token->get_comment() );
	}

	/**
	 * Coverage for __construct method with invalid comment type.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct_with_invalid_comment_type(): void {
		$post_id    = $this->factory->post->create();
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'comment',
			)
		);

		$token = new Token( $comment_id );
		$this->assertNull( $token->get_comment() );
	}

	/**
	 * Coverage for __construct method with valid RSVP comment.
	 *
	 * @covers ::__construct
	 *
	 * @return void
	 */
	public function test___construct_with_valid_rsvp_comment(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post->ID,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
			)
		);

		$token = new Token( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $token->get_comment() );
		$this->assertEquals( $comment_id, $token->get_comment()->comment_ID );
	}

	/**
	 * Coverage for get_token method when no token exists.
	 *
	 * @covers ::get_token
	 * @covers ::get_meta_key
	 *
	 * @return void
	 */
	public function test_get_token_when_no_token_exists(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$this->assertEmpty( $token->get_token() );
	}

	/**
	 * Coverage for get_token method when token exists.
	 *
	 * @covers ::get_token
	 * @covers ::get_meta_key
	 *
	 * @return void
	 */
	public function test_get_token_when_token_exists(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$expected_token = 'test-token-123';
		update_comment_meta( $comment_id, '_gatherpress_rsvp_token', $expected_token );

		$token = new Token( $comment_id );
		$this->assertEquals( $expected_token, $token->get_token() );
	}

	/**
	 * Coverage for get_token method when token exists and is more than 24 hours old
	 *
	 * @covers ::get_token
	 * @covers ::get_meta_key
	 *
	 * @return void
	 */
	public function test_get_token_when_token_is_more_than_a_day_old(): void {
		global $wpdb;

		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$rsvp_token = 'test-token-123';
		update_comment_meta( $comment_id, '_gatherpress_rsvp_token', $rsvp_token );

		// Update comment time to an older date so that the difference between now and the date is moe than 24 hours.
		$new_date = '2023-12-25 10:00:00';
		wp_update_comment(
			array(
				'comment_ID'       => $comment_id,
				'comment_date'     => $new_date,
				'comment_date_gmt' => $new_date,
			)
		);

		$token = new Token( $comment_id );
		$this->assertEmpty( $token->get_token() );
	}

	/**
	 * Coverage for get_token method caching.
	 *
	 * @covers ::get_token
	 *
	 * @return void
	 */
	public function test_get_token_caching(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$expected_token = 'cached-token-456';
		update_comment_meta( $comment_id, '_gatherpress_rsvp_token', $expected_token );

		$token = new Token( $comment_id );

		// First call should retrieve from meta.
		$this->assertEquals( $expected_token, $token->get_token() );

		// Change the meta value.
		update_comment_meta( $comment_id, '_gatherpress_rsvp_token', 'different-token' );

		// Second call should return cached value.
		$this->assertEquals( $expected_token, $token->get_token() );
	}

	/**
	 * Coverage for get_token method with no comment.
	 *
	 * @covers ::get_token
	 *
	 * @return void
	 */
	public function test_get_token_with_no_comment(): void {
		$token = new Token( 0 );
		$this->assertEmpty( $token->get_token() );
	}

	/**
	 * Coverage for generate_token method.
	 *
	 * @covers ::generate_token
	 * @covers ::create_secure_token
	 * @covers ::save_token_to_meta
	 *
	 * @return void
	 */
	public function test_generate_token(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token  = new Token( $comment_id );
		$result = $token->generate_token();

		// Should return self for method chaining.
		$this->assertSame( $token, $result );

		// Should generate a token of correct length.
		$generated_token = $token->get_token();
		$this->assertNotEmpty( $generated_token );
		$this->assertEquals( Token::TOKEN_LENGTH, strlen( $generated_token ) );

		// Should save to comment meta.
		$meta_token = get_comment_meta( $comment_id, '_gatherpress_rsvp_token', true );
		$this->assertEquals( $generated_token, $meta_token );

		// Should save when it was issued.
		$this->assertEqualsWithDelta(
			time(),
			(int) get_comment_meta( $comment_id, '_gatherpress_rsvp_token_issued', true ),
			5
		);
	}

	/**
	 * Coverage for get_issued_time, and the 24 hours counting from it.
	 *
	 * @covers ::get_issued_time
	 * @covers ::get_issued_meta_key
	 * @covers ::get_token
	 *
	 * @return void
	 */
	public function test_get_issued_time(): void {
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $this->factory->post->create( array( 'post_type' => Event::POST_TYPE ) ),
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_date'     => '2023-12-25 10:00:00',
				'comment_date_gmt' => '2023-12-25 10:00:00',
			)
		);

		$this->assertSame( 0, ( new Token( 0 ) )->get_issued_time(), 'Without a comment there is no issue time.' );
		$this->assertSame(
			strtotime( '2023-12-25 10:00:00' ),
			( new Token( $comment_id ) )->get_issued_time(),
			'Before a token is issued, the RSVP date is used.'
		);

		( new Token( $comment_id ) )->generate_token();

		$this->assertNotEmpty(
			( new Token( $comment_id ) )->get_token(),
			'A token issued now is good for 24 hours, however old the RSVP.'
		);

		update_comment_meta( $comment_id, '_gatherpress_rsvp_token_issued', time() - DAY_IN_SECONDS );

		$this->assertSame( time() - DAY_IN_SECONDS, ( new Token( $comment_id ) )->get_issued_time() );
		$this->assertSame( '', ( new Token( $comment_id ) )->get_token(), 'A token issued 24 hours ago has expired.' );
	}

	/**
	 * Coverage for generate_token method with no comment.
	 *
	 * @covers ::generate_token
	 *
	 * @return void
	 */
	public function test_generate_token_with_no_comment(): void {
		$token  = new Token( 0 );
		$result = $token->generate_token();

		// Should return self for method chaining.
		$this->assertSame( $token, $result );

		// Should not generate a token.
		$this->assertEmpty( $token->get_token() );
	}

	/**
	 * Coverage for approve_comment method.
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post->ID,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '0',
			)
		);

		$token = new Token( $comment_id );
		$token->approve_comment();

		$comment = get_comment( $comment_id );
		$this->assertEquals( '1', $comment->comment_approved );
	}

	/**
	 * Coverage for approve_comment method with no comment.
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment_with_no_comment(): void {
		$token = new Token( 0 );

		// Should not throw an error.
		$token->approve_comment();
		$this->assertTrue( true );
	}

	/**
	 * Calling approve_comment() on an already-approved comment must not
	 * fire wp_transition_comment_status again — the token URL sticks in
	 * the browser and revisits would otherwise re-run the transition on
	 * every request.
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment_skips_already_approved_comment(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post->ID,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '1',
			)
		);

		$transition_count = 0;
		$spy              = static function () use ( &$transition_count ) {
			++$transition_count;
		};
		add_action( 'wp_transition_comment_status', $spy );

		$token = new Token( $comment_id );
		$token->approve_comment();

		remove_action( 'wp_transition_comment_status', $spy );

		$this->assertSame(
			0,
			$transition_count,
			'wp_transition_comment_status must not re-fire for already-approved comments.'
		);
	}

	/**
	 * After flipping a comment from pending to approved, approve_comment()
	 * must invalidate the GatherPress per-event RSVP cache. Without this,
	 * the rsvp / rsvp-response blocks still render the pre-approval list
	 * on the very same request that redeems the token (see #1626).
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment_invalidates_gatherpress_rsvp_cache(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post->ID,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '0',
			)
		);

		// Seed the per-event cache so we can confirm it gets deleted.
		( new Cache( $post->ID ) )->set( array( 'all' => array( 'count' => 1 ) ) );
		$this->assertNotNull( ( new Cache( $post->ID ) )->get() );

		$token = new Token( $comment_id );
		$token->approve_comment();

		$this->assertNull(
			( new Cache( $post->ID ) )->get(),
			'Per-event RSVP cache must be deleted after a successful token redemption.'
		);
	}

	/**
	 * After flipping a comment from pending to approved, approve_comment()
	 * must call `clean_post_cache()` so page-cache plugins listening on
	 * that action purge the canonical event permalink — and so WP's own
	 * post cache reflects the new RSVP for subsequent reads.
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment_calls_clean_post_cache(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post->ID,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '0',
			)
		);

		$purged_ids = array();
		$spy        = static function ( $purged_post_id ) use ( &$purged_ids ): void {
			$purged_ids[] = (int) $purged_post_id;
		};
		add_action( 'clean_post_cache', $spy );

		$token = new Token( $comment_id );
		$token->approve_comment();

		remove_action( 'clean_post_cache', $spy );

		$this->assertContains(
			(int) $post->ID,
			$purged_ids,
			'clean_post_cache must fire for the event post when a token approves an RSVP.'
		);
	}

	/**
	 * The already-approved fast path must NOT re-invalidate caches. Token
	 * URLs are sticky; the user revisits the same URL on every reload, so
	 * a hot path that re-purges caches on every visit would defeat the
	 * purpose of caching entirely.
	 *
	 * @covers ::approve_comment
	 *
	 * @return void
	 */
	public function test_approve_comment_skips_cache_invalidation_when_already_approved(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'  => $post->ID,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => '1',
			)
		);

		$fresh = array( 'all' => array( 'count' => 3 ) );
		( new Cache( $post->ID ) )->set( $fresh );

		$purged_ids = array();
		$spy        = static function ( $purged_post_id ) use ( &$purged_ids ): void {
			$purged_ids[] = (int) $purged_post_id;
		};
		add_action( 'clean_post_cache', $spy );

		$token = new Token( $comment_id );
		$token->approve_comment();

		remove_action( 'clean_post_cache', $spy );

		$this->assertSame(
			$fresh,
			( new Cache( $post->ID ) )->get(),
			'Per-event RSVP cache must NOT be invalidated when the comment was already approved.'
		);
		$this->assertNotContains(
			(int) $post->ID,
			$purged_ids,
			'clean_post_cache must NOT fire when the comment was already approved.'
		);
	}

	/**
	 * Coverage for get_comment method.
	 *
	 * @covers ::get_comment
	 *
	 * @return void
	 */
	public function test_get_comment(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token   = new Token( $comment_id );
		$comment = $token->get_comment();

		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertEquals( $comment_id, $comment->comment_ID );
	}

	/**
	 * Coverage for get_post method.
	 *
	 * @covers ::get_post
	 *
	 * @return void
	 */
	public function test_get_post(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token          = new Token( $comment_id );
		$retrieved_post = $token->get_post();

		$this->assertInstanceOf( WP_Post::class, $retrieved_post );
		$this->assertEquals( $post->ID, $retrieved_post->ID );
		$this->assertEquals( Event::POST_TYPE, $retrieved_post->post_type );
	}

	/**
	 * Coverage for get_post method with no comment.
	 *
	 * @covers ::get_post
	 *
	 * @return void
	 */
	public function test_get_post_with_no_comment(): void {
		$token = new Token( 0 );
		$this->assertNull( $token->get_post() );
	}

	/**
	 * Coverage for get_post method with invalid post type.
	 *
	 * @covers ::get_post
	 *
	 * @return void
	 */
	public function test_get_post_with_invalid_post_type(): void {
		$post = $this->factory->post->create( array( 'post_type' => 'post' ) );

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$this->assertNull( $token->get_post() );
	}

	/**
	 * Coverage for get_email method.
	 *
	 * @covers ::get_email
	 *
	 * @return void
	 */
	public function test_get_email(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$email      = 'test@example.com';
		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post->ID,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => $email,
			)
		);

		$token = new Token( $comment_id );
		$this->assertEquals( $email, $token->get_email() );

		// The attendee, whom the token is for, can't read the address off their own anonymous RSVP.
		update_comment_meta( $comment_id, Rsvp::ANONYMOUS_META_KEY, 1 );

		$token = new Token( $comment_id );
		$this->assertSame( '', $token->get_comment()->comment_author_email, 'The comment hides the address.' );
		$this->assertSame( $email, $token->get_email(), 'The token still says whose RSVP it is.' );
	}

	/**
	 * Coverage for get_email method with no comment.
	 *
	 * @covers ::get_email
	 *
	 * @return void
	 */
	public function test_get_email_with_no_comment(): void {
		$token = new Token( 0 );
		$this->assertEmpty( $token->get_email() );
	}

	/**
	 * Coverage for is_valid method.
	 *
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_is_valid(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();
		$generated_token = $token->get_token();

		// Valid token.
		$this->assertTrue( $token->is_valid( $generated_token ) );

		// Invalid token.
		$this->assertFalse( $token->is_valid( 'invalid-token' ) );

		// Empty token.
		$this->assertFalse( $token->is_valid( '' ) );
	}

	/**
	 * Coverage for generate_url method.
	 *
	 * @covers ::generate_url
	 * @covers ::has_required_url_components
	 * @covers ::format_token_value
	 *
	 * @return void
	 */
	public function test_generate_url(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();

		$url = $token->generate_url();
		$this->assertNotEmpty( $url );

		// Check that URL contains the token parameter.
		$this->assertStringContainsString( 'gatherpress_rsvp_token=', $url );

		// Check that URL contains the comment ID and token.
		$expected_token_value = sprintf( '%d_%s', $comment_id, $token->get_token() );
		$this->assertStringContainsString( $expected_token_value, $url );

		// Check that URL contains the event permalink.
		$this->assertStringContainsString( get_permalink( $post ), $url );
	}

	/**
	 * Coverage for generate_url method with no token.
	 *
	 * @covers ::generate_url
	 * @covers ::has_required_url_components
	 *
	 * @return void
	 */
	public function test_generate_url_with_no_token(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$this->assertEmpty( $token->generate_url() );
	}

	/**
	 * Coverage for generate_url method with no comment.
	 *
	 * @covers ::generate_url
	 * @covers ::has_required_url_components
	 *
	 * @return void
	 */
	public function test_generate_url_with_no_comment(): void {
		$token = new Token( 0 );
		$this->assertEmpty( $token->generate_url() );
	}

	/**
	 * Coverage for generate_url method when permalink is unavailable.
	 *
	 * @covers ::generate_url
	 *
	 * @return void
	 */
	public function test_generate_url_with_no_permalink(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();

		// Filter get_permalink to return false.
		$filter = static function () {
			return false;
		};
		add_filter( 'post_type_link', $filter );

		$this->assertFalse( get_permalink( $post ) );
		$this->assertEmpty( $token->generate_url() );

		remove_filter( 'post_type_link', $filter );
	}

	/**
	 * Coverage for class constants.
	 *
	 * @return void
	 */
	public function test_constants(): void {
		$this->assertEquals( 'rsvp_token', Token::NAME );
		$this->assertEquals( 32, Token::TOKEN_LENGTH );
		$this->assertEquals( '_', Token::META_KEY_PREFIX );
		$this->assertEquals( 'gatherpress_rsvp_token_', Token::COOKIE_PREFIX );
	}

	/**
	 * Coverage for get_meta_key method.
	 *
	 * @covers ::get_meta_key
	 *
	 * @return void
	 */
	public function test_get_meta_key(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token    = new Token( $comment_id );
		$meta_key = Utility::invoke_hidden_method( $token, 'get_meta_key' );

		$this->assertEquals( '_gatherpress_rsvp_token', $meta_key );
	}

	/**
	 * Coverage for create_secure_token method.
	 *
	 * @covers ::create_secure_token
	 *
	 * @return void
	 */
	public function test_create_secure_token(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token        = new Token( $comment_id );
		$secure_token = Utility::invoke_hidden_method( $token, 'create_secure_token' );

		$this->assertIsString( $secure_token );
		$this->assertEquals( Token::TOKEN_LENGTH, strlen( $secure_token ) );

		// Generate another token to ensure they're different.
		$another_token = Utility::invoke_hidden_method( $token, 'create_secure_token' );
		$this->assertNotEquals( $secure_token, $another_token );
	}

	/**
	 * Coverage for format_token_value method.
	 *
	 * @covers ::format_token_value
	 *
	 * @return void
	 */
	public function test_format_token_value(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token      = new Token( $comment_id );
		$test_token = 'test-token-123';

		$formatted_value = Utility::invoke_hidden_method(
			$token,
			'format_token_value',
			array( $comment_id, $test_token )
		);

		$expected = sprintf( '%d_%s', $comment_id, $test_token );
		$this->assertEquals( $expected, $formatted_value );
	}

	/**
	 * Coverage for has_required_url_components method.
	 *
	 * @covers ::has_required_url_components
	 *
	 * @return void
	 */
	public function test_has_required_url_components(): void {
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment = $this->factory->comment->create_and_get(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token_instance = new Token( $comment->comment_ID );

		// All valid components.
		$result = Utility::invoke_hidden_method(
			$token_instance,
			'has_required_url_components',
			array( $post, $comment, 'valid-token' )
		);
		$this->assertTrue( $result );

		// Null post.
		$result = Utility::invoke_hidden_method(
			$token_instance,
			'has_required_url_components',
			array( null, $comment, 'valid-token' )
		);
		$this->assertFalse( $result );

		// Null comment.
		$result = Utility::invoke_hidden_method(
			$token_instance,
			'has_required_url_components',
			array( $post, null, 'valid-token' )
		);
		$this->assertFalse( $result );

		// Empty token.
		$result = Utility::invoke_hidden_method(
			$token_instance,
			'has_required_url_components',
			array( $post, $comment, '' )
		);
		$this->assertFalse( $result );
	}

	/**
	 * Coverage for parse_token_string static method.
	 *
	 * @covers ::parse_token_string
	 *
	 * @return void
	 */
	public function test_parse_token_string(): void {
		// Valid token string.
		$result = Token::parse_token_string( '123_test-token-abc' );
		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'comment_id', $result );
		$this->assertArrayHasKey( 'token', $result );
		$this->assertEquals( 123, $result['comment_id'] );
		$this->assertEquals( 'test-token-abc', $result['token'] );

		// Token with underscore in token part.
		$result = Token::parse_token_string( '456_token_with_underscores' );
		$this->assertEquals( 456, $result['comment_id'] );
		$this->assertEquals( 'token_with_underscores', $result['token'] );

		// Empty string.
		$result = Token::parse_token_string( '' );
		$this->assertIsArray( $result );
		$this->assertEmpty( $result );

		// Null string.
		$result = Token::parse_token_string( null );
		$this->assertIsArray( $result );
		$this->assertEmpty( $result );

		// Invalid format - no underscore.
		$result = Token::parse_token_string( 'invalid-token' );
		$this->assertEmpty( $result );

		// Invalid format - no comment ID.
		$result = Token::parse_token_string( '_token-only' );
		$this->assertEmpty( $result );

		// Invalid format - non-numeric comment ID.
		$result = Token::parse_token_string( 'abc_token' );
		$this->assertEmpty( $result );

		// Invalid format - just underscore.
		$result = Token::parse_token_string( '_' );
		$this->assertEmpty( $result );

		// Zero comment ID (technically valid format but invalid ID).
		$result = Token::parse_token_string( '0_token' );
		$this->assertEquals( 0, $result['comment_id'] );
		$this->assertEquals( 'token', $result['token'] );
	}

	/**
	 * Coverage for from_token_string static factory method.
	 *
	 * @covers ::from_token_string
	 * @covers ::parse_token_string
	 * @covers ::is_valid
	 *
	 * @return void
	 */
	public function test_from_token_string(): void {
		// Create a valid RSVP comment with token.
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID'      => $post->ID,
				'comment_type'         => Rsvp::COMMENT_TYPE,
				'comment_author_email' => 'test@example.com',
			)
		);

		// Generate token for this comment.
		$token = new Token( $comment_id );
		$token->generate_token();
		$generated_token = $token->get_token();

		// Test valid token string.
		$token_string = sprintf( '%d_%s', $comment_id, $generated_token );
		$result       = Token::from_token_string( $token_string );

		$this->assertInstanceOf( Token::class, $result );
		$this->assertNotNull( $result->get_comment() );
		$this->assertEquals( $comment_id, $result->get_comment()->comment_ID );
		$this->assertEquals( 'test@example.com', $result->get_email() );

		// Test invalid token for same comment.
		$invalid_token_string = sprintf( '%d_%s', $comment_id, 'invalid-token' );
		$result               = Token::from_token_string( $invalid_token_string );
		$this->assertNull( $result );

		// Test empty string.
		$result = Token::from_token_string( '' );
		$this->assertNull( $result );

		// Test null string.
		$result = Token::from_token_string( null );
		$this->assertNull( $result );

		// Test malformed token string.
		$result = Token::from_token_string( 'not-a-valid-token' );
		$this->assertNull( $result );

		// Test non-existent comment ID.
		$result = Token::from_token_string( '999999_some-token' );
		$this->assertNull( $result );

		// Test with non-RSVP comment.
		$regular_comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => 'comment',
			)
		);
		$result             = Token::from_token_string( sprintf( '%d_token', $regular_comment_id ) );
		$this->assertNull( $result );
	}

	/**
	 * Test that from_token_string returns null for zero comment ID.
	 *
	 * @covers ::from_token_string
	 *
	 * @return void
	 */
	public function test_from_token_string_with_zero_comment_id(): void {
		$result = Token::from_token_string( '0_some-token' );
		$this->assertNull( $result );
	}

	/**
	 * Test integration between parse_token_string and from_token_string.
	 *
	 * @covers ::from_token_string
	 * @covers ::parse_token_string
	 *
	 * @return void
	 */
	public function test_static_methods_integration(): void {
		// Create valid RSVP.
		$post = $this->mock->post(
			array(
				'post_type' => Event::POST_TYPE,
			)
		)->get();

		$comment_id = $this->factory->comment->create(
			array(
				'comment_post_ID' => $post->ID,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$token = new Token( $comment_id );
		$token->generate_token();

		// Get the URL which includes the formatted token.
		$url = $token->generate_url();
		$this->assertNotEmpty( $url );

		// Extract token from URL.
		$parsed_url = wp_parse_url( $url );
		parse_str( $parsed_url['query'], $query_args );
		$token_string = $query_args['gatherpress_rsvp_token'];

		// Parse should return valid array.
		$parsed = Token::parse_token_string( $token_string );
		$this->assertNotEmpty( $parsed );
		$this->assertEquals( $comment_id, $parsed['comment_id'] );

		// from_token_string should return valid instance.
		$new_instance = Token::from_token_string( $token_string );
		$this->assertInstanceOf( Token::class, $new_instance );
		$this->assertEquals( $comment_id, $new_instance->get_comment()->comment_ID );
	}

	/**
	 * Tests from_url_parameter static factory method.
	 *
	 * Verifies that the method correctly creates an instance from mocked GET parameters.
	 *
	 * @since 0.34.0
	 * @covers ::from_url_parameter
	 *
	 * @return void
	 */
	public function test_from_url_parameter(): void {
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ),
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$instance = new Token( $comment_id );
		$instance->generate_token();
		$token        = $instance->get_token();
		$token_string = sprintf( '%d_%s', $comment_id, $token );

		// Set up mock data using pre_ filter.
		add_filter(
			'gatherpress_pre_get_http_input',
			function ( $pre_value, $type, $var_name ) use ( $token_string ) {
				if ( INPUT_GET === $type && 'gatherpress_rsvp_token' === $var_name ) {
					return $token_string;
				}
				return null;
			},
			10,
			3
		);

		// Test successful creation from URL parameter.
		$result = Token::from_url_parameter();
		$this->assertInstanceOf( Token::class, $result );
		$this->assertEquals( $comment_id, $result->get_comment()->comment_ID );

		// Test with no token parameter.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
		add_filter(
			'gatherpress_pre_get_http_input',
			static function () {
				return null;
			}
		);

		$result = Token::from_url_parameter();
		$this->assertNull( $result );

		// Clean up filters.
		remove_all_filters( 'gatherpress_pre_get_http_input' );
	}

	/**
	 * Coverage for from_cookie, which only accepts a token for its own event.
	 *
	 * @covers ::from_cookie
	 * @covers ::get_cookie_name
	 *
	 * @return void
	 */
	public function test_from_cookie(): void {
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$other_id   = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$token      = ( new Token( $comment_id ) )->generate_token();

		$this->assertNull( Token::from_cookie( $post_id ), 'No cookie means no token.' );

		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );
		$this->set_rsvp_session_cookie( $other_id, $token->get_token_string() );

		$this->assertSame( $comment_id, (int) Token::from_cookie( $post_id )->get_comment()->comment_ID );
		$this->assertNull(
			Token::from_cookie( $other_id ),
			'A token in another event\'s cookie must not vouch for that event.'
		);
		$this->assertSame( 'gatherpress_rsvp_token_' . $post_id, Token::get_cookie_name( $post_id ) );
	}

	/**
	 * A session only counts for an event its holder can view.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::from_cookie
	 * @covers ::admits_session
	 * @covers ::can_authorize_change
	 * @dataProvider data_events_closed_to_sessions
	 *
	 * @param array<string, string>|null $fields The post fields that close the event, or null to trash it.
	 *
	 * @return void
	 */
	public function test_from_cookie_needs_a_viewable_event( ?array $fields ): void {
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->set_rsvp_session_cookie( $post_id, ( new Token( $comment_id ) )->generate_token()->get_token_string() );

		$this->assertNotNull( Token::from_cookie( $post_id ), 'Failed to assert a published event takes the session.' );

		if ( null === $fields ) {
			wp_trash_post( $post_id );
		} else {
			wp_update_post( array_merge( array( 'ID' => $post_id ), $fields ) );
		}

		clean_post_cache( $post_id );

		$this->assertFalse( Token::admits_session( $post_id ), 'Failed to assert the event is closed to sessions.' );
		$this->assertNull( Token::from_cookie( $post_id ), 'Failed to assert the session no longer counts.' );

		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertFalse(
			Token::can_authorize_change( $post_id ),
			'Failed to assert the session may not change the RSVP.'
		);
	}

	/**
	 * Ways an event stops being one anyone can view.
	 *
	 * @since 0.37.4
	 *
	 * @return array<string, array{0: array<string, string>|null}>
	 */
	public static function data_events_closed_to_sessions(): array {
		return array(
			'draft'    => array( array( 'post_status' => 'draft' ) ),
			'pending'  => array( array( 'post_status' => 'pending' ) ),
			'private'  => array( array( 'post_status' => 'private' ) ),
			'password' => array( array( 'post_password' => 'secret' ) ),
			'trash'    => array( null ),
		);
	}

	/**
	 * An event that isn't published or private takes no session, even from a user who may read it.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::admits_session
	 * @dataProvider data_unpublished_statuses
	 *
	 * @param string $status The event's status.
	 *
	 * @return void
	 */
	public function test_admits_session_refuses_an_unpublished_event_to_an_editor( string $status ): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'trash' === $status ? 'publish' : $status,
				'post_date'   => 'future' === $status ? '2099-01-01 00:00:00' : current_time( 'mysql' ),
			)
		);

		if ( 'trash' === $status ) {
			wp_trash_post( $post_id );
		}

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( $status, get_post_status( $post_id ), 'Failed to set up the status.' );
		$this->assertTrue( Event::can_read_rsvps( $post_id ), 'The editor may read the event.' );
		$this->assertFalse( Token::admits_session( $post_id ), 'Failed to assert the session is refused.' );

		wp_set_current_user( 0 );
	}

	/**
	 * Statuses that never take a session.
	 *
	 * @since 0.37.4
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_unpublished_statuses(): array {
		return array(
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'future'  => array( 'future' ),
			'trash'   => array( 'trash' ),
		);
	}

	/**
	 * A private event takes the session only from a logged-in user who may read it.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::admits_session
	 *
	 * @return void
	 */
	public function test_admits_session_on_a_private_event(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'private',
			)
		);

		$this->assertFalse( Token::admits_session( $post_id ), 'Logged out.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertFalse( Token::admits_session( $post_id ), 'A user who may not read private events.' );

		wp_set_current_user( $this->factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertTrue( Token::admits_session( $post_id ), 'A user who may read the event.' );

		wp_set_current_user( 0 );
	}

	/**
	 * A password-protected event takes the session once the viewer has entered the password.
	 *
	 * @since 0.37.4
	 *
	 * @covers ::admits_session
	 *
	 * @return void
	 */
	public function test_admits_session_after_the_password(): void {
		$post_id = $this->factory()->post->create(
			array(
				'post_type'     => Event::POST_TYPE,
				'post_password' => 'secret',
			)
		);

		$this->assertFalse( Token::admits_session( $post_id ) );

		add_filter( 'post_password_required', '__return_false' );

		$entered = Token::admits_session( $post_id );

		remove_filter( 'post_password_required', '__return_false' );

		$this->assertTrue( $entered );
	}

	/**
	 * Real methods and origins, and whether each may use a magic-link session.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function data_session_requests(): array {
		return array(
			'link on any site'        => array( 'GET', '', false ),
			'GET with the own origin' => array( 'GET', 'own', false ),
			'PUT'                     => array( 'PUT', 'own', false ),
			'no method'               => array( '', '', false ),
			'POST from another site'  => array( 'POST', 'https://elsewhere.example', false ),
			'POST from the site'      => array( 'POST', 'own', true ),
			'POST with no origin'     => array( 'POST', '', true ),
		);
	}

	/**
	 * Tests that only the site's own POST may change an RSVP with a session cookie.
	 *
	 * @since 0.37.3
	 * @covers ::can_authorize_change
	 *
	 * @dataProvider data_session_requests
	 *
	 * @param string $method  The real HTTP method.
	 * @param string $origin  The `Origin` header, or `own` for the site's origin.
	 * @param bool   $allowed Whether the session may be used.
	 *
	 * @return void
	 */
	public function test_can_authorize_change( string $method, string $origin, bool $allowed ): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$saved   = ( new Rsvp( $post_id ) )->save( 'test@example.com', 'attending' );
		$token   = ( new Token( $saved['comment_id'] ) )->generate_token();
		$origin  = 'own' === $origin ? untrailingslashit( home_url() ) : $origin;
		$check   = static fn(): bool => Token::can_authorize_change( $post_id );

		$this->assertFalse(
			$this->with_request_method( $method, $check, $origin ),
			'Without a session cookie nothing is authorized.'
		);

		$this->set_rsvp_session_cookie( $post_id, $token->get_token_string() );

		$this->assertSame( $allowed, $this->with_request_method( $method, $check, $origin ) );
	}

	/**
	 * Coverage for has_session_cookie.
	 *
	 * @covers ::has_session_cookie
	 *
	 * @return void
	 */
	public function test_has_session_cookie(): void {
		$this->assertFalse( Token::has_session_cookie() );

		$_COOKIE['gatherpress_rsvp_token_123'] = '1_token';

		$this->assertTrue( Token::has_session_cookie() );

		unset( $_COOKIE['gatherpress_rsvp_token_123'] );
	}

	/**
	 * Coverage for get_cookie_options.
	 *
	 * @covers ::get_cookie_options
	 *
	 * @return void
	 */
	public function test_get_cookie_options(): void {
		$options = Token::get_cookie_options();

		$this->assertSame( 0, $options['expires'], 'A session cookie has no expiry.' );
		$this->assertSame( COOKIEPATH, $options['path'] );
		$this->assertSame( COOKIE_DOMAIN ? COOKIE_DOMAIN : '', $options['domain'] );
		$this->assertSame( is_ssl(), $options['secure'] );
		$this->assertTrue( $options['httponly'] );
		$this->assertSame( 'Lax', $options['samesite'] );
	}

	/**
	 * Coverage for from_cookie ending the session of an RSVP that is no longer approved.
	 *
	 * @since 0.37.3
	 * @covers ::from_cookie
	 * @dataProvider data_statuses_that_end_a_session
	 *
	 * @param string $status The status a moderator gives the RSVP.
	 *
	 * @return void
	 */
	public function test_from_cookie_needs_an_approved_rsvp( string $status ): void {
		$post_id    = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);

		$this->set_rsvp_session_cookie( $post_id, ( new Token( $comment_id ) )->generate_token()->get_token_string() );

		$this->assertNotNull( Token::from_cookie( $post_id ), 'Failed to assert an approved RSVP has a session.' );

		wp_set_comment_status( $comment_id, $status );

		$this->assertNull( Token::from_cookie( $post_id ), 'Failed to assert the session ended.' );

		wp_set_comment_status( $comment_id, 'approve' );

		$this->assertNotNull(
			Token::from_cookie( $post_id ),
			'Failed to assert the session works again once a moderator approves the RSVP.'
		);

		$this->set_comment_status( $comment_id, Schedule_Change::MOVED );

		$this->assertNotNull( Token::from_cookie( $post_id ), 'A schedule change does not end the session.' );
		$this->assertFalse( ( new Token( $comment_id ) )->is_moderated(), 'Nor is it a moderator.' );
	}

	/**
	 * Statuses a moderator can give an approved RSVP.
	 *
	 * @since 0.37.3
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_statuses_that_end_a_session(): array {
		return array(
			'unapproved' => array( 'hold' ),
			'spam'       => array( 'spam' ),
			'trash'      => array( 'trash' ),
		);
	}

	/**
	 * Coverage for is_moderated.
	 *
	 * @since 0.37.3
	 * @covers ::is_moderated
	 *
	 * @return void
	 */
	public function test_is_moderated(): void {
		$post_id = $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) );
		$make    = fn( int|string $approved ): int => $this->factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => $approved,
			)
		);
		$held    = $make( 1 );

		wp_set_comment_status( $held, 'hold' );

		$this->assertTrue( ( new Token( 0 ) )->is_moderated(), 'Failed to assert no RSVP counts as moderated.' );
		$this->assertFalse( ( new Token( $make( 0 ) ) )->is_moderated(), 'Failed to assert a waiting RSVP is not.' );
		$this->assertFalse( ( new Token( $make( 1 ) ) )->is_moderated(), 'Failed to assert an approved RSVP is not.' );
		$this->assertTrue( ( new Token( $make( 'spam' ) ) )->is_moderated(), 'Failed to assert spam is.' );
		$this->assertTrue( ( new Token( $make( 'trash' ) ) )->is_moderated(), 'Failed to assert trash is.' );
		$this->assertTrue( ( new Token( $held ) )->is_moderated(), 'Failed to assert an unapproved RSVP is.' );
	}

	/**
	 * Coverage for get_token_string.
	 *
	 * @covers ::get_token_string
	 *
	 * @return void
	 */
	public function test_get_token_string(): void {
		$comment_id = $this->factory()->comment->create(
			array(
				'comment_post_ID' => $this->factory()->post->create( array( 'post_type' => Event::POST_TYPE ) ),
				'comment_type'    => Rsvp::COMMENT_TYPE,
			)
		);
		$token      = new Token( $comment_id );

		$this->assertSame( '', $token->get_token_string(), 'Without a token there is nothing to carry.' );
		$this->assertSame( '', ( new Token( 0 ) )->get_token_string(), 'Without a comment there is nothing to carry.' );

		$token->generate_token();

		$this->assertSame( sprintf( '%d_%s', $comment_id, $token->get_token() ), $token->get_token_string() );
	}

	/**
	 * Coverage for save_token_to_meta with no comment.
	 *
	 * @since 0.36.0
	 * @covers ::save_token_to_meta
	 *
	 * @return void
	 */
	public function test_save_token_to_meta_without_comment(): void {
		$token = new Token( 0 );

		$this->assertNull(
			$token->get_comment(),
			'A token built from an invalid comment ID holds no comment.'
		);

		Utility::invoke_hidden_method( $token, 'save_token_to_meta' );

		$this->assertSame(
			'',
			$token->get_token(),
			'Without a comment there is no meta row to write the token to.'
		);
	}
}
