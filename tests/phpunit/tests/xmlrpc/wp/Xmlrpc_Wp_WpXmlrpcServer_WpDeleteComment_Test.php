<?php

/**
 * @group xmlrpc
 * @group comment
 * @group capabilities
 *
 * @covers wp_xmlrpc_server::wp_deleteComment
 */
class Xmlrpc_Wp_WpXmlrpcServer_WpDeleteComment_Test extends WP_XMLRPC_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		// A comment type with an independent capability model.
		register_comment_type( 'review', array( 'capability_type' => 'review' ) );
	}

	/**
	 * Creates a subscriber whose login and password are both `$login`.
	 *
	 * @param string   $login        User login and password.
	 * @param string[] $capabilities Capabilities to grant.
	 */
	private function make_user_with_caps( string $login, array $capabilities ): void {
		$user = self::factory()->user->create_and_get(
			array(
				'user_login' => $login,
				'user_pass'  => $login,
				'role'       => 'subscriber',
			)
		);

		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
		}
	}

	/**
	 * Creates an approved comment by another user.
	 *
	 * @param string $comment_type Comment type slug.
	 * @param int    $post_id      Optional. Post to comment on. Default a new post.
	 * @return int The new comment ID.
	 */
	private function make_comment( string $comment_type, int $post_id = 0 ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id ? $post_id : self::factory()->post->create(),
				'comment_type'     => $comment_type,
				'comment_approved' => '1',
				'user_id'          => self::factory()->user->create(),
			)
		);
	}

	/**
	 * Gets a comment, failing the test if it is missing.
	 *
	 * @param int $comment_id Comment to look up.
	 * @return WP_Comment The comment.
	 */
	private function get_existing_comment( int $comment_id ): WP_Comment {
		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );

		return $comment;
	}

	/**
	 * Being able to edit a comment of an independent type does not allow deleting it.
	 *
	 * @ticket 66734
	 */
	public function test_review_editor_cannot_delete_review(): void {
		$this->make_user_with_caps( 'reviewer', array( 'edit_others_reviews' ) );
		$comment_id = $this->make_comment( 'review' );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'reviewer', 'reviewer', $comment_id ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_deleter_can_delete_review(): void {
		$this->make_user_with_caps( 'reviewer', array( 'delete_others_reviews' ) );
		$comment_id = $this->make_comment( 'review' );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'reviewer', 'reviewer', $comment_id ) );

		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * The default model is unchanged: editing the parent post is enough.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_can_delete_default_comment_on_own_post(): void {
		$author_id  = $this->make_user_by_role( 'author' );
		$comment_id = $this->make_comment( 'comment', self::factory()->post->create( array( 'post_author' => $author_id ) ) );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'author', 'author', $comment_id ) );

		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
	}

	/**
	 * @ticket 66734
	 */
	public function test_post_author_cannot_delete_default_comment_on_others_post(): void {
		$this->make_user_by_role( 'author' );
		$comment_id = $this->make_comment( 'comment' );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'author', 'author', $comment_id ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
	}

	/**
	 * A type's own capabilities do not reach a comment on a post the user cannot read.
	 *
	 * @ticket 66734
	 */
	public function test_review_deleter_cannot_delete_review_on_unreadable_post(): void {
		$this->make_user_with_caps( 'reviewer', array( 'delete_others_reviews' ) );
		$comment_id = $this->make_comment( 'review', self::factory()->post->create( array( 'post_status' => 'private' ) ) );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'reviewer', 'reviewer', $comment_id ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Moderating a type with its own delete capabilities does not allow deleting it.
	 *
	 * @ticket 66734
	 */
	public function test_review_moderator_cannot_delete_review(): void {
		$this->make_user_with_caps( 'reviewer', array( 'moderate_reviews' ) );
		$comment_id = $this->make_comment( 'review' );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'reviewer', 'reviewer', $comment_id ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
	}

	/**
	 * The default model is unchanged: an editor deletes a comment on a private post.
	 *
	 * @ticket 66734
	 */
	public function test_editor_can_delete_default_comment_on_private_post(): void {
		$this->make_user_by_role( 'editor' );
		$comment_id = $this->make_comment( 'comment', self::factory()->post->create( array( 'post_status' => 'private' ) ) );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'editor', 'editor', $comment_id ) );

		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
	}

	/**
	 * Creates a reaction to an open note on a post by the given author.
	 *
	 * @param int $post_author Post author.
	 * @param int $reactor     Reaction author.
	 * @return int The new comment ID.
	 */
	private function make_reaction( int $post_author, int $reactor ): int {
		$post_id = self::factory()->post->create( array( 'post_author' => $post_author ) );
		$note_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_type'     => 'note',
				'comment_approved' => '0',
				'user_id'          => $post_author,
			)
		);

		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id,
				'comment_parent'   => $note_id,
				'comment_type'     => 'reaction',
				'comment_approved' => '1',
				'comment_content'  => '2764',
				'user_id'          => $reactor,
			)
		);
	}

	/**
	 * Comment moderators can remove someone else's reaction, as over REST.
	 *
	 * @ticket 66734
	 */
	public function test_moderator_can_delete_another_users_reaction(): void {
		$this->make_user_by_role( 'editor' );
		$author_id   = self::factory()->user->create( array( 'role' => 'author' ) );
		$reaction_id = $this->make_reaction( $author_id, $author_id );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'editor', 'editor', $reaction_id ) );

		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
	}

	/**
	 * Editing the post is not enough to remove someone else's reaction on it.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_cannot_delete_another_users_reaction(): void {
		$author_id = $this->make_user_by_role( 'author' );
		$this->assertIsInt( $author_id );
		$editor_id   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$reaction_id = $this->make_reaction( $author_id, $editor_id );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'author', 'author', $reaction_id ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '1', $this->get_existing_comment( $reaction_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_reactor_can_delete_own_reaction(): void {
		$author_id = $this->make_user_by_role( 'author' );
		$this->assertIsInt( $author_id );
		$reaction_id = $this->make_reaction( $author_id, $author_id );

		$result = $this->myxmlrpcserver->wp_deleteComment( array( 1, 'author', 'author', $reaction_id ) );

		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
	}
}
