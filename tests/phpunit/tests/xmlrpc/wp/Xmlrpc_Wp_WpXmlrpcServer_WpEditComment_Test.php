<?php

/**
 * @group xmlrpc
 */
class Xmlrpc_Wp_WpXmlrpcServer_WpEditComment_Test extends WP_XMLRPC_UnitTestCase {

	public function test_author_can_edit_own_comment() {
		$author_id = $this->make_user_by_role( 'author' );
		$post_id   = self::factory()->post->create(
			array(
				'post_title'  => 'Post test by author',
				'post_author' => $author_id,
			)
		);

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'    => $post_id,
				'comment_author'     => 'Commenter 1',
				'comment_author_url' => 'http://example.com/1/',
				'comment_approved'   => 1,
			)
		);

		$result = $this->myxmlrpcserver->wp_editComment(
			array(
				1,
				'author',
				'author',
				$comment_id,
				array(
					'status' => 'hold',
				),
			)
		);
		$this->assertNotIXRError( $result );
		$this->assertTrue( $result );
	}

	public function test_author_cannot_edit_others_comment() {
		$this->make_user_by_role( 'author' );
		$editor_id = $this->make_user_by_role( 'editor' );
		$post_id   = self::factory()->post->create(
			array(
				'post_title'  => 'Post test by editor',
				'post_author' => $editor_id,
			)
		);

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'    => $post_id,
				'comment_author'     => 'Commenter 2',
				'comment_author_url' => 'http://example.com/2/',
				'comment_approved'   => 0,
			)
		);

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'author', 'author', $comment_id, array( 'status' => 'hold' ) ) );
		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( __( 'Sorry, you are not allowed to moderate or edit this comment.' ), $result->message );
	}

	public function test_trash_comment() {
		$this->make_user_by_role( 'administrator' );
		$post_id = self::factory()->post->create();

		$comment_data = array(
			'comment_post_ID'      => $post_id,
			'comment_author'       => 'Test commenter',
			'comment_author_url'   => 'http://example.com/',
			'comment_author_email' => 'example@example.com',
			'comment_content'      => 'Comment content',
			'comment_approved'     => '1',
		);
		$comment_id   = wp_insert_comment( $comment_data );

		$this->assertSame( '1', get_comment( $comment_id )->comment_approved );

		$this->myxmlrpcserver->wp_editComment(
			array(
				1,
				'administrator',
				'administrator',
				$comment_id,
				array(
					'status' => 'trash',
				),
			)
		);

		$this->assertSame( 'trash', get_comment( $comment_id )->comment_approved );
	}

	/**
	 * Reactions are immutable, whoever asks: XML-RPC needs no nonce, so it
	 * must not be the one writer that lets a reaction be rewritten.
	 *
	 * @ticket 66635
	 */
	public function test_cannot_edit_reaction(): void {
		$contributor_id = $this->make_user_by_role( 'contributor' );
		$admin_id       = $this->make_user_by_role( 'administrator' );
		$draft_id       = self::factory()->post->create(
			array(
				'post_author' => $contributor_id,
				'post_status' => 'draft',
			)
		);
		$note_id        = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $draft_id,
				'comment_type'     => 'note',
				'comment_approved' => 0,
				'user_id'          => $admin_id,
				'comment_content'  => 'Editorial note',
			)
		);
		$reaction_id    = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $draft_id,
				'comment_type'     => 'reaction',
				'comment_parent'   => $note_id,
				'comment_approved' => 1,
				'user_id'          => $admin_id,
				'comment_content'  => '2764',
			)
		);

		$result = $this->myxmlrpcserver->wp_editComment(
			array(
				1,
				'contributor',
				'contributor',
				$reaction_id,
				array(
					'content' => 'rewritten',
					'author'  => 'Forged',
				),
			)
		);

		$this->assertIXRError( $result );

		$reaction = get_comment( $reaction_id );
		$this->assertInstanceOf( WP_Comment::class, $reaction );
		$this->assertSame( '2764', $reaction->comment_content );
		$this->assertSame( $admin_id, (int) $reaction->user_id );
	}

	/**
	 * Creates a subscriber whose login and password are both `$login`.
	 *
	 * @param string   $login        User login and password.
	 * @param string[] $capabilities Capabilities to grant.
	 * @return int The new user ID.
	 */
	private function make_user_with_caps( string $login, array $capabilities ): int {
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

		return $user->ID;
	}

	/**
	 * Creates a review with the given status and author.
	 *
	 * @param string $status      Comment status ('0' or '1').
	 * @param int    $user_id     Comment author.
	 * @param string $post_status Optional. Status of the review's post. Default 'publish'.
	 * @return int The new comment ID.
	 */
	private function make_review( string $status, int $user_id, string $post_status = 'publish' ): int {
		register_comment_type( 'review', array( 'capability_type' => 'review' ) );

		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create( array( 'post_status' => $post_status ) ),
				'comment_type'     => 'review',
				'comment_approved' => $status,
				'user_id'          => $user_id,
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
	 * Editing your own comment of an independent type does not allow moderating it.
	 *
	 * @ticket 66734
	 */
	public function test_review_author_cannot_approve_own_review(): void {
		$user_id    = $this->make_user_with_caps( 'reviewer', array( 'edit_reviews' ) );
		$comment_id = $this->make_review( '0', $user_id );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'reviewer', 'reviewer', $comment_id, array( 'status' => 'approve' ) ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '0', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Sending the current status along with an edit is not a status change.
	 *
	 * @ticket 66734
	 */
	public function test_review_author_can_edit_own_review_with_unchanged_status(): void {
		$user_id    = $this->make_user_with_caps( 'reviewer', array( 'edit_reviews' ) );
		$comment_id = $this->make_review( '0', $user_id );

		$result = $this->myxmlrpcserver->wp_editComment(
			array(
				1,
				'reviewer',
				'reviewer',
				$comment_id,
				array(
					'content' => 'Edited review.',
					'status'  => 'hold',
				),
			)
		);

		$this->assertNotIXRError( $result );
		$this->assertSame( 'Edited review.', $this->get_existing_comment( $comment_id )->comment_content );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_moderator_can_approve_review(): void {
		$this->make_user_with_caps( 'reviewer', array( 'edit_others_reviews', 'moderate_reviews' ) );
		$comment_id = $this->make_review( '0', self::factory()->user->create() );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'reviewer', 'reviewer', $comment_id, array( 'status' => 'approve' ) ) );

		$this->assertNotIXRError( $result );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Trashing is a delete, so moderating is not enough.
	 *
	 * @ticket 66734
	 */
	public function test_review_moderator_cannot_trash_review_without_delete_capability(): void {
		$this->make_user_with_caps( 'reviewer', array( 'edit_others_reviews', 'moderate_reviews' ) );
		$comment_id = $this->make_review( '1', self::factory()->user->create() );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'reviewer', 'reviewer', $comment_id, array( 'status' => 'trash' ) ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_editor_and_deleter_can_trash_review(): void {
		$this->make_user_with_caps( 'reviewer', array( 'edit_others_reviews', 'delete_others_reviews' ) );
		$comment_id = $this->make_review( '1', self::factory()->user->create() );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'reviewer', 'reviewer', $comment_id, array( 'status' => 'trash' ) ) );

		$this->assertNotIXRError( $result );
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * A type's own capabilities do not reach a comment on a post the user cannot read.
	 *
	 * @ticket 66734
	 *
	 * @dataProvider data_review_status_changes
	 *
	 * @param string $status New status.
	 */
	public function test_review_moderator_cannot_change_status_on_unreadable_post( string $status ): void {
		$this->make_user_with_caps( 'reviewer', array( 'edit_others_reviews', 'moderate_reviews', 'delete_others_reviews' ) );
		$comment_id = $this->make_review( '0', self::factory()->user->create(), 'private' );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'reviewer', 'reviewer', $comment_id, array( 'status' => $status ) ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '0', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Data provider for review status changes.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_review_status_changes(): array {
		return array(
			'approve' => array( 'approve' ),
			'trash'   => array( 'trash' ),
		);
	}

	/**
	 * A type that overrides only moderation is moderated by its own primitive,
	 * even by users who can edit the parent post.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_cannot_approve_comment_of_type_overriding_moderation(): void {
		register_comment_type( 'flag', array( 'capabilities' => array( 'moderate_comments' => 'moderate_flags' ) ) );
		$author_id  = $this->make_user_by_role( 'author' );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create( array( 'post_author' => $author_id ) ),
				'comment_type'     => 'flag',
				'comment_approved' => '0',
			)
		);

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'author', 'author', $comment_id, array( 'status' => 'approve' ) ) );

		$this->assertIXRError( $result );
		$this->assertSame( 403, $result->code );
		$this->assertSame( '0', $this->get_existing_comment( $comment_id )->comment_approved );

		// The failed call left the author as the current user.
		wp_get_current_user()->add_cap( 'moderate_flags' );

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'author', 'author', $comment_id, array( 'status' => 'approve' ) ) );

		$this->assertNotIXRError( $result );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * The default model is unchanged: editing the parent post implies moderating.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_can_approve_default_comment_on_own_post(): void {
		$author_id  = $this->make_user_by_role( 'author' );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create( array( 'post_author' => $author_id ) ),
				'comment_approved' => '0',
			)
		);

		$result = $this->myxmlrpcserver->wp_editComment( array( 1, 'author', 'author', $comment_id, array( 'status' => 'approve' ) ) );

		$this->assertNotIXRError( $result );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}
}
