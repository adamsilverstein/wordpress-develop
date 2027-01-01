<?php

/**
 * @group admin
 * @group comment
 *
 * @covers ::_wp_current_user_can_manage_comment
 */
class Admin_Includes_Comment_WpCurrentUserCanManageComment_Test extends WP_UnitTestCase {

	/**
	 * Author of the post the comments are on.
	 *
	 * @var int
	 */
	private static int $post_author;

	/**
	 * Post the comments are on.
	 *
	 * @var int
	 */
	private static int $post_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$post_author = $factory->user->create( array( 'role' => 'author' ) );
		self::$post_id     = $factory->post->create( array( 'post_author' => self::$post_author ) );
	}

	public function set_up(): void {
		parent::set_up();

		// Independent model for every capability.
		register_comment_type( 'review', array( 'capability_type' => 'review' ) );

		// Own moderation primitive, default edit and delete model.
		register_comment_type(
			'question',
			array(
				'capabilities' => array( 'moderate_comments' => 'moderate_questions' ),
			)
		);

		// Own delete model only, like reactions: nobody removes another user's comment.
		register_comment_type(
			'vote',
			array(
				'capabilities' => array(
					'delete_comment'         => 'delete_vote',
					'delete_comments'        => 'edit_posts',
					'delete_others_comments' => 'do_not_allow',
				),
			)
		);
	}

	/**
	 * Registers a type that overrides only its edit primitives, not the `edit_comment` meta capability.
	 */
	private function register_primitive_only_edit_type(): void {
		register_comment_type(
			'answer',
			array(
				'capabilities' => array(
					'edit_comments'        => 'edit_answers',
					'edit_others_comments' => 'edit_others_answers',
				),
			)
		);
	}

	public function tear_down(): void {
		unregister_comment_type( 'review' );
		unregister_comment_type( 'question' );
		unregister_comment_type( 'vote' );
		unregister_comment_type( 'answer' );

		parent::tear_down();
	}

	/**
	 * Creates a held comment on the shared post.
	 *
	 * @param string $comment_type Comment type.
	 * @param int    $user_id      Comment author ID.
	 * @return WP_Comment The comment.
	 */
	private function make_comment( string $comment_type, int $user_id = 0 ): WP_Comment {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => $comment_type,
				'comment_approved' => '0',
				'user_id'          => $user_id,
			)
		);

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );

		return $comment;
	}

	/**
	 * Creates a subscriber holding the given extra capabilities and logs them in.
	 *
	 * @param string[] $caps Capabilities to grant.
	 * @return int User ID.
	 */
	private function log_in_subscriber_with( array $caps ): int {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );

		foreach ( $caps as $cap ) {
			$user->add_cap( $cap );
		}

		wp_set_current_user( $user->ID );

		return $user->ID;
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_moderation_actions(): array {
		return array(
			'approve'   => array( 'approve' ),
			'unapprove' => array( 'unapprove' ),
			'spam'      => array( 'spam' ),
			'unspam'    => array( 'unspam' ),
		);
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_delete_actions(): array {
		return array(
			'trash'   => array( 'trash' ),
			'untrash' => array( 'untrash' ),
			'delete'  => array( 'delete' ),
		);
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_all_actions(): array {
		return array_merge( $this->data_moderation_actions(), $this->data_delete_actions() );
	}

	/**
	 * Default-model comments keep the `edit_comment` check: the post author passes.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_all_actions
	 */
	public function test_post_author_can_manage_default_comment( string $action ): void {
		$comment = $this->make_comment( 'comment' );
		wp_set_current_user( self::$post_author );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * A bare `moderate_comments` is not enough for default-model comments, as before.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_all_actions
	 */
	public function test_global_moderation_primitive_alone_cannot_manage_default_comment( string $action ): void {
		$comment = $this->make_comment( 'comment' );
		$this->log_in_subscriber_with( array( 'moderate_comments' ) );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The own-edit primitive of an independent type grants neither moderation nor deletion.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_all_actions
	 */
	public function test_own_edit_primitive_cannot_manage_own_review( string $action ): void {
		$user_id = $this->log_in_subscriber_with( array( 'edit_reviews' ) );
		$comment = $this->make_comment( 'review', $user_id );

		$this->assertTrue( current_user_can( 'edit_comment', $comment->comment_ID ), 'The user should be able to edit their own review.' );
		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The type's moderation primitive grants moderation.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_type_moderator_can_moderate_review( string $action ): void {
		$comment = $this->make_comment( 'review' );
		$this->log_in_subscriber_with( array( 'moderate_reviews' ) );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The type's moderation primitive does not grant deletion.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_delete_actions
	 */
	public function test_type_moderator_cannot_delete_review( string $action ): void {
		$comment = $this->make_comment( 'review' );
		$this->log_in_subscriber_with( array( 'moderate_reviews' ) );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The type's own-delete primitive grants deletion of one's own comment only.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_delete_actions
	 */
	public function test_own_delete_primitive_can_delete_own_review_only( string $action ): void {
		$user_id = $this->log_in_subscriber_with( array( 'delete_reviews' ) );
		$own     = $this->make_comment( 'review', $user_id );
		$others  = $this->make_comment( 'review', self::$post_author );

		$this->assertTrue( _wp_current_user_can_manage_comment( $own, $action ), 'Own review.' );
		$this->assertFalse( _wp_current_user_can_manage_comment( $others, $action ), 'Another user\'s review.' );
	}

	/**
	 * The own-delete primitive does not grant moderation.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_own_delete_primitive_cannot_moderate_own_review( string $action ): void {
		$user_id = $this->log_in_subscriber_with( array( 'delete_reviews' ) );
		$comment = $this->make_comment( 'review', $user_id );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * An administrator without the type's capabilities cannot manage an independent type.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_all_actions
	 */
	public function test_administrator_without_type_caps_cannot_manage_review( string $action ): void {
		$comment = $this->make_comment( 'review' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * With a post-based edit model, the post author still moderates, as for default comments.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_all_actions
	 */
	public function test_post_author_can_manage_type_with_own_moderation_primitive( string $action ): void {
		$comment = $this->make_comment( 'question' );
		wp_set_current_user( self::$post_author );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The type's moderation primitive is an alternative to editing the post.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_type_moderator_can_moderate_type_with_own_moderation_primitive( string $action ): void {
		$comment = $this->make_comment( 'question' );
		$this->log_in_subscriber_with( array( 'moderate_questions' ) );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * A type with its own delete model ignores post edit access for deletion.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_delete_actions
	 */
	public function test_post_author_cannot_delete_others_comment_of_type_with_own_delete_model( string $action ): void {
		$voter   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$comment = $this->make_comment( 'vote', $voter );
		wp_set_current_user( self::$post_author );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ), 'The post author should not delete another user\'s vote.' );

		wp_set_current_user( $voter );
		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ), 'The voter should delete their own vote.' );
	}

	/**
	 * Moderation of a type with only its own delete model stays post based.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_post_author_can_moderate_type_with_own_delete_model( string $action ): void {
		$voter   = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$comment = $this->make_comment( 'vote', $voter );
		wp_set_current_user( self::$post_author );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * Unknown actions, such as custom bulk actions, keep the `edit_comment` check.
	 *
	 * @ticket 35214
	 */
	public function test_unknown_action_uses_edit_comment(): void {
		$user_id = $this->log_in_subscriber_with( array( 'edit_reviews' ) );
		$comment = $this->make_comment( 'review', $user_id );

		$this->assertTrue( _wp_current_user_can_manage_comment( $comment, 'custom_bulk_action' ) );

		$this->log_in_subscriber_with( array() );
		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, 'custom_bulk_action' ) );
	}

	/**
	 * Overriding only the edit primitives makes the edit model independent, as in map_meta_cap().
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_post_author_cannot_moderate_type_with_primitive_only_edit_override( string $action ): void {
		$this->register_primitive_only_edit_type();
		$comment = $this->make_comment( 'answer' );
		wp_set_current_user( self::$post_author );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}

	/**
	 * The comment type is matched case-insensitively, as in map_meta_cap().
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_moderation_actions
	 */
	public function test_post_author_cannot_moderate_mixed_case_independent_type( string $action ): void {
		$comment = $this->make_comment( 'Review' );
		wp_set_current_user( self::$post_author );

		$this->assertFalse( _wp_current_user_can_manage_comment( $comment, $action ) );
	}
}
