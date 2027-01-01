<?php

/**
 * @group admin
 * @group comment
 *
 * @covers ::edit_comment
 */
class Admin_Includes_Comment_EditComment_Test extends WP_UnitTestCase {

	/**
	 * Admin user ID.
	 */
	public static int $admin_id;

	/**
	 * Post ID to add comments to.
	 */
	public static int $post_id;

	/**
	 * Another post ID, to test cross-post re-parenting.
	 */
	public static int $other_post_id;

	/**
	 * Create the user and posts for the tests.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin_id      = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$post_id       = $factory->post->create();
		self::$other_post_id = $factory->post->create();
	}

	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::$admin_id );
	}

	public function tear_down() {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Calls edit_comment() with a comment ID and a new parent, as submitted from the Edit Comment screen.
	 *
	 * @param int         $comment_id     Comment ID.
	 * @param int         $comment_parent New parent comment ID.
	 * @param string|null $comment_status Optional. New comment status.
	 * @return int|WP_Error The edit_comment() return value.
	 */
	private function update_comment_parent( $comment_id, $comment_parent, $comment_status = null ) {
		$_POST = array(
			'comment_ID'     => $comment_id,
			'comment_parent' => $comment_parent,
		);

		if ( null !== $comment_status ) {
			$_POST['comment_status'] = $comment_status;
		}

		return edit_comment();
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_update_comment_parent() {
		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertSame( 1, $result );
		$this->assertSame( (string) $parent_id, get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65688
	 */
	public function test_should_reject_unapproved_parent_for_approved_comment() {
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => '0',
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65688
	 */
	public function test_should_reject_unapproved_parent_when_comment_is_approved_in_same_update() {
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => '0',
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => '0',
			)
		);

		$result = $this->update_comment_parent( $comment_id, $parent_id, '1' );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65688
	 */
	public function test_should_allow_unapproved_parent_when_comment_is_unapproved_in_same_update() {
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => '0',
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id, '0' );

		$this->assertSame( 1, $result );
		$this->assertSame( '0', get_comment( $comment_id )->comment_approved );
		$this->assertSame( (string) $parent_id, get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_allow_clearing_comment_parent() {
		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $parent_id,
			)
		);

		$result = $this->update_comment_parent( $comment_id, 0 );

		$this->assertSame( 1, $result );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_parent_on_a_different_post() {
		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$other_post_id ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_nonexistent_parent() {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $comment_id + 1000 );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_comment_as_its_own_parent() {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $comment_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_child_as_parent() {
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$child_id   = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $comment_id,
			)
		);

		$result = $this->update_comment_parent( $comment_id, $child_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_descendant_as_parent() {
		$comment_id    = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$child_id      = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $comment_id,
			)
		);
		$grandchild_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $child_id,
			)
		);

		$result = $this->update_comment_parent( $comment_id, $grandchild_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_allow_resubmitting_unchanged_parent() {
		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $parent_id,
			)
		);

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertNotWPError( $result );
		$this->assertSame( (string) $parent_id, get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_new_parent_when_comment_threading_is_disabled() {
		update_option( 'thread_comments', 0 );

		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_allow_clearing_parent_when_comment_threading_is_disabled() {
		update_option( 'thread_comments', 0 );

		$parent_id  = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $parent_id,
			)
		);

		$result = $this->update_comment_parent( $comment_id, 0 );

		$this->assertSame( 1, $result );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_parent_at_maximum_threading_depth() {
		update_option( 'thread_comments_depth', 2 );

		$top_id     = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$child_id   = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $top_id,
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $child_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_parent_when_replies_would_exceed_maximum_threading_depth() {
		update_option( 'thread_comments_depth', 3 );

		$top_id     = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$mid_id     = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $top_id,
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $comment_id,
			)
		);

		// The comment itself would be at depth 3, but its reply would end up at depth 4.
		$result = $this->update_comment_parent( $comment_id, $mid_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_allow_moving_comment_with_replies_within_maximum_threading_depth() {
		update_option( 'thread_comments_depth', 3 );

		$top_id     = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );
		self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_parent'  => $comment_id,
			)
		);

		// The comment ends up at depth 2 and its reply at depth 3, the maximum.
		$result = $this->update_comment_parent( $comment_id, $top_id );

		$this->assertSame( 1, $result );
		$this->assertSame( (string) $top_id, get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 */
	public function test_should_reject_parent_of_a_different_comment_type() {
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$post_id,
				'comment_type'    => 'pingback',
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * @ticket 65570
	 *
	 * @dataProvider data_should_reject_spam_or_trashed_parent
	 *
	 * @param string $comment_approved The parent's comment_approved value.
	 */
	public function test_should_reject_spam_or_trashed_parent( $comment_approved ) {
		$parent_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => $comment_approved,
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::$post_id ) );

		$result = $this->update_comment_parent( $comment_id, $parent_id );

		$this->assertWPError( $result );
		$this->assertSame( 'comment_parent_invalid', $result->get_error_code() );
		$this->assertSame( '0', get_comment( $comment_id )->comment_parent );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public static function data_should_reject_spam_or_trashed_parent() {
		return array(
			'a spam parent'    => array( 'spam' ),
			'a trashed parent' => array( 'trash' ),
		);
	}

	/**
	 * Creates a held review by a subscriber holding the given capabilities, and logs them in.
	 *
	 * @param string[] $caps Capabilities to grant.
	 * @return int The review ID.
	 */
	private function make_own_held_review( array $caps ): int {
		register_comment_type( 'review', array( 'capability_type' => 'review' ) );

		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		foreach ( $caps as $cap ) {
			$user->add_cap( $cap );
		}
		wp_set_current_user( $user->ID );

		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'review',
				'comment_approved' => '0',
				'comment_content'  => 'Original',
				'user_id'          => $user->ID,
			)
		);
	}

	/**
	 * Calls edit_comment() with new content and extra fields.
	 *
	 * @param int                  $comment_id Comment ID.
	 * @param array<string, mixed> $fields     Extra fields to post.
	 * @return int|WP_Error The edit_comment() return value.
	 */
	private function edit_comment_with( int $comment_id, array $fields ) {
		$_POST = array_merge(
			array(
				'comment_ID' => $comment_id,
				'content'    => 'Edited',
			),
			$fields
		);

		try {
			return edit_comment();
		} finally {
			unregister_comment_type( 'review' );
		}
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function data_status_fields(): array {
		return array(
			'comment_status approve'   => array( 'comment_status', '1' ),
			'comment_status spam'      => array( 'comment_status', 'spam' ),
			'comment_status trash'     => array( 'comment_status', 'trash' ),
			'comment_approved approve' => array( 'comment_approved', '1' ),
			'comment_approved word'    => array( 'comment_approved', 'approve' ),
		);
	}

	/**
	 * A user who can edit but not moderate a comment type keeps the edit but not the status change.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_status_fields
	 *
	 * @param string $field  Posted field name.
	 * @param string $status Posted status.
	 */
	public function test_edit_primitive_cannot_change_status_of_own_review( string $field, string $status ): void {
		$comment_id = $this->make_own_held_review( array( 'edit_reviews' ) );

		$result = $this->edit_comment_with( $comment_id, array( $field => $status ) );

		$this->assertSame( 1, $result );

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( 'Edited', $comment->comment_content, 'The edit should be saved.' );
		$this->assertSame( '0', $comment->comment_approved, 'The status should not change.' );
	}

	/**
	 * Posting the current status needs no moderation capability.
	 *
	 * @ticket 35214
	 */
	public function test_edit_primitive_can_save_own_review_with_unchanged_status(): void {
		$comment_id = $this->make_own_held_review( array( 'edit_reviews' ) );

		$result = $this->edit_comment_with( $comment_id, array( 'comment_status' => '0' ) );

		$this->assertSame( 1, $result );

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( 'Edited', $comment->comment_content );
	}

	/**
	 * A type moderator can change the status while editing.
	 *
	 * @ticket 35214
	 */
	public function test_type_moderator_can_change_status_of_review(): void {
		$comment_id = $this->make_own_held_review( array( 'edit_reviews', 'moderate_reviews' ) );

		$result = $this->edit_comment_with( $comment_id, array( 'comment_status' => '1' ) );

		$this->assertSame( 1, $result );

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( '1', $comment->comment_approved );
	}

	/**
	 * Default comments keep the edit_comment check for status changes.
	 *
	 * @ticket 35214
	 */
	public function test_post_editor_can_change_status_of_default_comment(): void {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_approved' => '0',
			)
		);

		$result = $this->edit_comment_with( $comment_id, array( 'comment_status' => '1' ) );

		$this->assertSame( 1, $result );

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( '1', $comment->comment_approved );
	}
}
