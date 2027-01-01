<?php
/**
 * Integration tests for per-comment-type deletion in the REST comments controller.
 *
 * @group restapi
 * @group comment
 * @group capabilities
 *
 * @covers WP_REST_Comments_Controller::check_delete_permission
 * @covers WP_REST_Comments_Controller::delete_item_permissions_check
 * @covers WP_REST_Comments_Controller::update_item_permissions_check
 * @covers WP_REST_Comments_Controller::delete_item
 */
class Tests_REST_Comment_Type_Delete extends WP_Test_REST_TestCase {

	/**
	 * Post the comments are attached to, written by the author user.
	 *
	 * @var int
	 */
	protected static int $post_id;

	/**
	 * Author of the shared post: can edit it, but has no `moderate_comments`.
	 *
	 * @var int
	 */
	protected static int $author_id;

	/**
	 * User with the `review` type's `delete_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_author_id;

	/**
	 * User with the `review` type's `delete_others_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_deleter_id;

	/**
	 * User with the `review` type's `edit_others_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_editor_id;

	/**
	 * User with the `review` type's `moderate_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_moderator_id;

	/**
	 * User with the `review` type's `moderate_reviews` and `delete_others_reviews` primitives.
	 *
	 * @var int
	 */
	protected static int $review_moderator_deleter_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$author_id = $factory->user->create( array( 'role' => 'author' ) );
		self::$post_id   = $factory->post->create( array( 'post_author' => self::$author_id ) );

		self::$review_author_id    = self::create_user_with_cap( $factory, 'delete_reviews' );
		self::$review_deleter_id   = self::create_user_with_cap( $factory, 'delete_others_reviews' );
		self::$review_editor_id    = self::create_user_with_cap( $factory, 'edit_others_reviews' );
		self::$review_moderator_id = self::create_user_with_cap( $factory, 'moderate_reviews' );

		self::$review_moderator_deleter_id = self::create_user_with_cap( $factory, 'moderate_reviews' );
		$moderator_deleter                 = new WP_User( self::$review_moderator_deleter_id );
		$moderator_deleter->add_cap( 'delete_others_reviews' );
	}

	/**
	 * Creates a subscriber holding a single extra capability.
	 *
	 * @param WP_UnitTest_Factory $factory    Factory instance.
	 * @param string              $capability Capability to grant.
	 * @return int The new user ID.
	 */
	private static function create_user_with_cap( WP_UnitTest_Factory $factory, string $capability ): int {
		$user = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( $capability );

		return $user->ID;
	}

	public function set_up(): void {
		parent::set_up();

		// A comment type with an independent capability model.
		register_comment_type( 'review', array( 'capability_type' => 'review' ) );
	}

	/**
	 * Creates a comment of the given type on the shared post.
	 *
	 * @param string $comment_type Comment type slug.
	 * @param int    $user_id      Optional. Comment author. Default 0 (anonymous).
	 * @return int The new comment ID.
	 */
	private function make_comment( string $comment_type, int $user_id = 0 ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => $comment_type,
				'comment_approved' => '1',
				'user_id'          => $user_id,
			)
		);
	}

	/**
	 * Dispatches a REST request to force-delete a comment.
	 *
	 * @param int $comment_id Comment to delete.
	 * @return WP_REST_Response
	 */
	private function dispatch_delete( int $comment_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'force', true );

		return rest_get_server()->dispatch( $request );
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
	 * Gets the deleted comment from a force-delete response.
	 *
	 * @param WP_REST_Response $response Delete response.
	 * @return array<mixed> The comment as it was before the deletion.
	 */
	private function get_previous( WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'previous', $data );
		$this->assertIsArray( $data['previous'] );

		return $data['previous'];
	}

	/**
	 * Dispatches a REST request to set a comment's status.
	 *
	 * @param int    $comment_id Comment to update.
	 * @param string $status     New status.
	 * @return WP_REST_Response
	 */
	private function dispatch_status_update( int $comment_id, string $status ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'status', $status );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_author_can_delete_own_review(): void {
		wp_set_current_user( self::$review_author_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$review_author_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_author_cannot_delete_another_users_review(): void {
		wp_set_current_user( self::$review_author_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$author_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_deleter_can_delete_another_users_review(): void {
		wp_set_current_user( self::$review_deleter_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$author_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Being able to edit a comment of an independent type does not allow deleting it.
	 *
	 * @ticket 66734
	 */
	public function test_review_editor_cannot_delete_review(): void {
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$author_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * A type with its own delete capabilities is not deleted by moderating alone,
	 * matching XML-RPC.
	 *
	 * @ticket 66734
	 */
	public function test_review_moderator_cannot_delete_review_without_delete_capability(): void {
		wp_set_current_user( self::$review_moderator_id );

		$comment_id = $this->make_comment( 'review', self::$author_id );

		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $comment_id ), 403 );
		$this->assertErrorResponse( 'rest_cannot_delete', rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/comments/' . $comment_id ) ), 403 );
		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_status_update( $comment_id, 'trash' ), 403 );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_moderator_with_delete_capability_can_delete_review(): void {
		wp_set_current_user( self::$review_moderator_deleter_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$author_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Overriding a delete primitive without the meta capability also drops the
	 * moderation shortcut.
	 *
	 * @ticket 66734
	 */
	public function test_type_overriding_delete_primitive_requires_delete_capability(): void {
		register_comment_type(
			'rating',
			array(
				'capabilities' => array(
					'delete_others_comments' => 'delete_others_ratings',
					'moderate_comments'      => 'moderate_ratings',
				),
			)
		);
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'moderate_ratings' );
		wp_set_current_user( $user->ID );

		$response = $this->dispatch_delete( $this->make_comment( 'rating', self::$author_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * Deletion is decided per action: a type that overrides only moderation keeps
	 * the default delete model, where moderators may delete.
	 *
	 * @ticket 66734
	 */
	public function test_type_overriding_only_moderation_lets_type_moderator_delete(): void {
		register_comment_type( 'flag', array( 'capabilities' => array( 'moderate_comments' => 'moderate_flags' ) ) );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'moderate_flags' );
		wp_set_current_user( $user->ID );

		$response = $this->dispatch_delete( $this->make_comment( 'flag', self::$author_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The default model is unchanged: editing the parent post is enough to delete
	 * a comment on it, without `moderate_comments`.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_can_delete_default_comment_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_delete( $this->make_comment( 'comment' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 66734
	 */
	public function test_type_delete_capability_grants_nothing_on_default_comment(): void {
		wp_set_current_user( self::$review_deleter_id );

		$response = $this->dispatch_delete( $this->make_comment( 'comment' ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * Trashing through an update is a delete, so editing alone is not enough.
	 *
	 * @ticket 66734
	 */
	public function test_review_editor_cannot_trash_review_via_update(): void {
		wp_set_current_user( self::$review_editor_id );

		$comment_id = $this->make_comment( 'review', self::$author_id );
		$response   = $this->dispatch_status_update( $comment_id, 'trash' );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_editor_and_deleter_can_trash_review_via_update(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'edit_others_reviews' );
		$user->add_cap( 'delete_others_reviews' );
		wp_set_current_user( $user->ID );

		$comment_id = $this->make_comment( 'review', self::$author_id );
		$response   = $this->dispatch_status_update( $comment_id, 'trash' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Editing a comment without changing its status is not a delete.
	 *
	 * @ticket 66734
	 */
	public function test_review_editor_can_update_review_content(): void {
		wp_set_current_user( self::$review_editor_id );

		$request = new WP_REST_Request( 'PUT', '/wp/v2/comments/' . $this->make_comment( 'review', self::$author_id ) );
		$request->set_param( 'content', 'Edited review.' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 66734
	 */
	public function test_post_author_can_trash_default_comment_via_update(): void {
		wp_set_current_user( self::$author_id );

		$comment_id = $this->make_comment( 'comment' );
		$response   = $this->dispatch_status_update( $comment_id, 'trash' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * Creates a held review with private author data.
	 *
	 * @param string $post_status Optional. Status of the review's post. Default 'publish'.
	 * @return int The new comment ID.
	 */
	private function make_held_review( string $post_status = 'publish' ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_author' => self::$author_id,
				'post_status' => $post_status,
			)
		);

		return self::factory()->comment->create(
			array(
				'comment_post_ID'      => $post_id,
				'comment_type'         => 'review',
				'comment_approved'     => '0',
				'comment_author_email' => 'secret@example.org',
				'comment_author_IP'    => '203.0.113.9',
				'comment_content'      => 'Private review text.',
			)
		);
	}

	/**
	 * A user who may delete but not read a comment gets only its ID back.
	 *
	 * @ticket 66734
	 */
	public function test_force_delete_response_is_minimal_for_user_who_cannot_read_comment(): void {
		wp_set_current_user( self::$review_deleter_id );

		$comment_id = $this->make_held_review();
		$response   = $this->dispatch_delete( $comment_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'deleted'  => true,
				'previous' => array( 'id' => $comment_id ),
			),
			$response->get_data()
		);
	}

	/**
	 * @ticket 66734
	 */
	public function test_trash_response_is_minimal_for_user_who_cannot_read_comment(): void {
		wp_set_current_user( self::$review_deleter_id );

		$comment_id = $this->make_held_review();
		$request    = new WP_REST_Request( 'DELETE', '/wp/v2/comments/' . $comment_id );
		$response   = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'id'     => $comment_id,
				'status' => 'trash',
			),
			$response->get_data()
		);
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * A user who may delete and read, but not edit, a comment gets the view context.
	 *
	 * @ticket 66734
	 */
	public function test_delete_response_uses_view_context_for_user_who_cannot_edit_comment(): void {
		wp_set_current_user( self::$review_deleter_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review', self::$author_id ) );
		$previous = $this->get_previous( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'author_name', $previous );
		$this->assertArrayNotHasKey( 'author_email', $previous );
		$this->assertArrayNotHasKey( 'author_ip', $previous );
		$this->assertIsArray( $previous['content'] );
		$this->assertArrayNotHasKey( 'raw', $previous['content'] );
	}

	/**
	 * The default model still returns the edit context to anyone who may edit the comment.
	 *
	 * @ticket 66734
	 */
	public function test_delete_response_uses_edit_context_for_post_author_on_default_comment(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_delete( $this->make_comment( 'comment' ) );
		$previous = $this->get_previous( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'author_email', $previous );
		$this->assertIsArray( $previous['content'] );
		$this->assertArrayHasKey( 'raw', $previous['content'] );
	}

	/**
	 * @ticket 66734
	 */
	public function test_delete_response_uses_edit_context_for_review_moderator(): void {
		wp_set_current_user( self::$review_moderator_deleter_id );

		$response = $this->dispatch_delete( $this->make_held_review() );
		$previous = $this->get_previous( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'secret@example.org', $previous['author_email'] );
	}

	/**
	 * Deletion is decided per action: a type that overrides only `edit_comment`
	 * still lets anyone who can edit the parent post delete its comments.
	 *
	 * @ticket 66734
	 */
	public function test_type_overriding_only_edit_comment_lets_post_author_delete(): void {
		register_comment_type(
			'rating',
			array(
				'capabilities' => array(
					'edit_comment'         => 'edit_rating',
					'edit_comments'        => 'edit_ratings',
					'edit_others_comments' => 'edit_others_ratings',
				),
			)
		);
		wp_set_current_user( self::$author_id );

		$comment_id = $this->make_comment( 'rating', self::$review_author_id );

		$update = new WP_REST_Request( 'PUT', '/wp/v2/comments/' . $comment_id );
		$update->set_param( 'content', 'Edited rating.' );

		$this->assertErrorResponse( 'rest_cannot_edit', rest_get_server()->dispatch( $update ), 403 );
		$this->assertSame( 200, $this->dispatch_delete( $comment_id )->get_status() );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_author_can_trash_own_review(): void {
		wp_set_current_user( self::$review_author_id );

		$comment_id = $this->make_comment( 'review', self::$review_author_id );
		$response   = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/comments/' . $comment_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'trash', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_review_editor_cannot_trash_review(): void {
		wp_set_current_user( self::$review_editor_id );

		$comment_id = $this->make_comment( 'review', self::$author_id );
		$response   = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/comments/' . $comment_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
		$this->assertSame( '1', $this->get_existing_comment( $comment_id )->comment_approved );
	}

	/**
	 * @ticket 66734
	 */
	public function test_logged_out_user_cannot_delete_review(): void {
		wp_set_current_user( 0 );

		$response = $this->dispatch_delete( $this->make_comment( 'review' ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 401 );
	}

	/**
	 * Notes keep following the note's post. Another user's note needs more,
	 * see Tests_REST_Note_Capabilities.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_can_delete_own_note_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_delete( $this->make_comment( 'note', self::$author_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A type moderator has no say over notes.
	 *
	 * @ticket 66734
	 */
	public function test_review_moderator_cannot_delete_note(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_delete( $this->make_comment( 'note', self::$author_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * Editing the post is not enough to remove someone else's reaction; the reactor can remove it.
	 *
	 * @ticket 66734
	 */
	public function test_only_reaction_author_can_delete_reaction(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		// An open (unresolved) note thread.
		$note_id     = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'note',
				'comment_approved' => '0',
				'user_id'          => self::$author_id,
			)
		);
		$reaction_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_parent'   => $note_id,
				'comment_type'     => 'reaction',
				'comment_approved' => '1',
				'user_id'          => $editor_id,
			)
		);

		wp_set_current_user( self::$author_id );
		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $reaction_id ), 403 );

		wp_set_current_user( $editor_id );
		$this->assertSame( 200, $this->dispatch_delete( $reaction_id )->get_status() );
	}

	/**
	 * Data provider for users who may delete reviews.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_review_deleters(): array {
		return array(
			'type moderator and deleter' => array( 'review_moderator_deleter_id' ),
			'type deleter'               => array( 'review_deleter_id' ),
		);
	}

	/**
	 * A type's own capabilities do not consult the post, so they do not reach a
	 * comment on a post the user cannot read.
	 *
	 * @ticket 66734
	 *
	 * @dataProvider data_review_deleters
	 *
	 * @param string $user Name of the static property holding the user ID.
	 */
	public function test_review_cannot_be_deleted_on_unreadable_post( string $user ): void {
		$user_id = self::${$user};
		$this->assertIsInt( $user_id );
		wp_set_current_user( $user_id );

		$comment_id = $this->make_held_review( 'private' );

		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $comment_id ), 403 );
		$this->assertInstanceOf( WP_Comment::class, get_comment( $comment_id ) );
	}

	/**
	 * A type that overrides only an edit primitive has its own capabilities too.
	 *
	 * @ticket 66734
	 */
	public function test_type_overriding_edit_primitive_cannot_be_deleted_on_unreadable_post(): void {
		register_comment_type( 'rating', array( 'capabilities' => array( 'edit_others_comments' => 'edit_others_ratings' ) ) );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'moderate_comments' );
		wp_set_current_user( $user->ID );

		$post_id    = self::factory()->post->create(
			array(
				'post_author' => self::$author_id,
				'post_status' => 'private',
			)
		);
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => $post_id,
				'comment_type'    => 'rating',
			)
		);

		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $comment_id ), 403 );
	}

	/**
	 * The default model is unchanged: a moderator can delete a comment on a private post.
	 *
	 * @ticket 66734
	 */
	public function test_editor_can_delete_default_comment_on_private_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$post_id    = self::factory()->post->create(
			array(
				'post_author' => self::$author_id,
				'post_status' => 'private',
			)
		);
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );

		$this->assertSame( 200, $this->dispatch_delete( $comment_id )->get_status() );
	}

	/**
	 * Data provider for review post statuses and whether trashing is advertised.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function data_trash_action_post_statuses(): array {
		return array(
			'readable post'   => array( 'publish', true ),
			'unreadable post' => array( 'private', false ),
		);
	}

	/**
	 * The trash action is only advertised where DELETE would succeed.
	 *
	 * @ticket 66734
	 *
	 * @covers WP_REST_Comments_Controller::get_available_actions
	 *
	 * @dataProvider data_trash_action_post_statuses
	 *
	 * @param string $post_status Status of the review's post.
	 * @param bool   $advertised  Whether the trash action is expected.
	 */
	public function test_trash_action_follows_read_post_gate( string $post_status, bool $advertised ): void {
		wp_set_current_user( self::$review_deleter_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'context', 'edit' );

		$controller = new WP_REST_Comments_Controller();
		$response   = $controller->prepare_item_for_response( $this->get_existing_comment( $this->make_held_review( $post_status ) ), $request );

		$this->assertSame( $advertised, array_key_exists( 'https://api.w.org/action-trash', $response->get_links() ) );
	}
}
