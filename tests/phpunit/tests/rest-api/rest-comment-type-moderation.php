<?php
/**
 * Integration tests for per-comment-type moderation in the REST comments controller.
 *
 * Exercises the `check_edit_permission()` gate end to end: a comment type with an
 * independent capability model is moderated through its own primitives, while the
 * default capability model behaves exactly as before.
 *
 * @group restapi
 * @group comment
 * @group capabilities
 *
 * @covers WP_REST_Comments_Controller::check_edit_permission
 * @covers WP_REST_Comments_Controller::check_read_permission
 * @covers WP_REST_Comments_Controller::get_item_permissions_check
 */
class Tests_REST_Comment_Type_Moderation extends WP_Test_REST_TestCase {

	/**
	 * Post the comments are attached to.
	 *
	 * @var int
	 */
	protected static int $post_id;

	/**
	 * Administrator user ID (moderate_comments plus edit_posts).
	 *
	 * @var int
	 */
	protected static int $admin_id;

	/**
	 * User with the global `moderate_comments` primitive only.
	 *
	 * @var int
	 */
	protected static int $global_moderator_id;

	/**
	 * User with the `review` type's `moderate_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_moderator_id;

	/**
	 * User with the `review` type's `edit_others_reviews` primitive only.
	 *
	 * @var int
	 */
	protected static int $review_editor_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$post_id  = $factory->post->create();
		self::$admin_id = $factory->user->create( array( 'role' => 'administrator' ) );

		$user = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'moderate_comments' );
		self::$global_moderator_id = $user->ID;

		$user = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'moderate_reviews' );
		self::$review_moderator_id = $user->ID;

		$user = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'edit_others_reviews' );
		self::$review_editor_id = $user->ID;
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
	 * @param int    $post_id      Optional. Post to attach the comment to; 0 for an
	 *                             orphaned comment. Default null (the shared post).
	 * @return int The new comment ID.
	 */
	private function make_comment( string $comment_type, ?int $post_id = null ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => null === $post_id ? self::$post_id : $post_id,
				'comment_type'     => $comment_type,
				'comment_approved' => '1',
			)
		);
	}

	/**
	 * Dispatches a REST request to update a comment's content.
	 *
	 * @param int $comment_id Comment to update.
	 * @return WP_REST_Response
	 */
	private function dispatch_update( int $comment_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'content', 'Updated content' );

		return rest_get_server()->dispatch( $request );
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
	 * Dispatches a REST request to read a single comment.
	 *
	 * @param int    $comment_id Comment to read.
	 * @param string $context    Optional. Request context. Default 'view'.
	 * @return WP_REST_Response
	 */
	private function dispatch_get( int $comment_id, string $context = 'view' ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'context', $context );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Gets the comment IDs in a collection response.
	 *
	 * @param WP_REST_Response $response Collection response.
	 * @return array<mixed> The comment IDs.
	 */
	private function get_response_ids( WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return wp_list_pluck( $data, 'id' );
	}

	/**
	 * Gets the stored parent of a comment, failing the test if the comment is missing.
	 *
	 * @param int $comment_id Comment to look up.
	 * @return string The parent comment ID, as a numeric string.
	 */
	private function get_comment_parent_id( int $comment_id ): string {
		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );

		return $comment->comment_parent;
	}

	/*
	 * Independent capability model.
	 */

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_can_update_review_comment(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_update( $this->make_comment( 'review' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Deleting a type with its own delete capabilities needs its delete primitive.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_delete_review_comment(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review' ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * The type's `edit_others_reviews` primitive grants editing through the
	 * `edit_comment` fallback in `check_edit_permission()`, but not status changes.
	 *
	 * @ticket 35214
	 */
	public function test_review_editor_can_update_review_comment(): void {
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_update( $this->make_comment( 'review' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A global `moderate_comments` moderator has no power over an independent type.
	 *
	 * @ticket 35214
	 */
	public function test_global_moderator_cannot_update_review_comment(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_update( $this->make_comment( 'review' ) );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_cannot_delete_review_comment(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_delete( $this->make_comment( 'review' ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * A review moderator has no power over a default-model comment.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_update_default_comment(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_update( $this->make_comment( 'comment' ) );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
	}

	/**
	 * Dispatches a REST request to move a comment to another post.
	 *
	 * @param int $comment_id Comment to move.
	 * @param int $post_id    Destination post.
	 * @return WP_REST_Response
	 */
	private function dispatch_move( int $comment_id, int $post_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'post', $post_id );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Only the site-wide `moderate_comments` primitive skips the destination
	 * check, so a type moderator cannot move a comment onto a post they cannot
	 * edit, such as another user's private post.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_move_review_comment_to_uneditable_post(): void {
		$comment_id = $this->make_comment( 'review' );
		$target_id  = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => self::$admin_id,
			)
		);

		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_move( $comment_id, $target_id );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( (string) self::$post_id, $comment->comment_post_ID, 'The comment should stay on its original post.' );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_can_move_review_comment_to_editable_post(): void {
		$moderator = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$moderator->add_cap( 'moderate_reviews' );
		$comment_id = $this->make_comment( 'review' );
		$target_id  = self::factory()->post->create( array( 'post_author' => $moderator->ID ) );

		wp_set_current_user( $moderator->ID );

		$response = $this->dispatch_move( $comment_id, $target_id );

		$this->assertSame( 200, $response->get_status() );
		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( (string) $target_id, $comment->comment_post_ID );
	}

	/*
	 * Default capability model: unchanged from historical behavior.
	 */

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_can_update_default_comment(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_update( $this->make_comment( 'comment' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_can_delete_default_comment(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_delete( $this->make_comment( 'comment' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A site-wide moderator may still move a default comment to any post.
	 *
	 * @ticket 35214
	 */
	public function test_global_moderator_can_move_default_comment_to_another_post(): void {
		$comment_id = $this->make_comment( 'comment' );
		$target_id  = self::factory()->post->create( array( 'post_status' => 'private' ) );

		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_move( $comment_id, $target_id );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The built-in pingback type uses the default model and is unaffected.
	 *
	 * @ticket 35214
	 */
	public function test_global_moderator_can_update_builtin_ping_comment(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_update( $this->make_comment( 'pingback' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * An UNREGISTERED comment type stays fully moderatable by a global moderator.
	 *
	 * This pins the back-compat fallback everything relies on: comments of types
	 * that were never registered (e.g. stored by plugins before registration
	 * existed, or after their plugin is deactivated) resolve to a null type
	 * object and behave exactly like default comments.
	 *
	 * @ticket 35214
	 */
	public function test_global_moderator_retains_control_over_unregistered_type(): void {
		wp_set_current_user( self::$global_moderator_id );

		$webmention_id = $this->make_comment( 'webmention' );

		$response = $this->dispatch_update( $webmention_id );
		$this->assertSame( 200, $response->get_status(), 'A global moderator should be able to update an unregistered-type comment.' );

		$response = $this->dispatch_delete( $webmention_id );
		$this->assertSame( 200, $response->get_status(), 'A global moderator should be able to delete an unregistered-type comment.' );
	}

	/**
	 * A comment stored with the legacy empty string type behaves like a default comment.
	 *
	 * @ticket 35214
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 */
	public function test_global_moderator_can_update_legacy_empty_type_comment(): void {
		global $wpdb;

		$comment_id = $this->make_comment( 'comment' );

		// wp_insert_comment() stores an empty type as 'comment', so write it directly.
		$wpdb->update( $wpdb->comments, array( 'comment_type' => '' ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );

		$comment = get_comment( $comment_id );
		$this->assertInstanceOf( WP_Comment::class, $comment );
		$this->assertSame( '', $comment->comment_type, 'The stored type should be empty.' );

		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_update( $comment_id );

		$this->assertSame( 200, $response->get_status() );
	}

	/*
	 * Single-item edit-context reads (get_item_permissions_check()): the read gate
	 * matches the update/delete gates, whose responses already return edit data.
	 */

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_can_read_review_comment_in_edit_context(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_get( $this->make_comment( 'review' ), 'edit' );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_cannot_read_review_comment_in_edit_context(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_get( $this->make_comment( 'review' ), 'edit' );

		$this->assertErrorResponse( 'rest_forbidden_context', $response, 403 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_can_read_default_comment_in_edit_context(): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_get( $this->make_comment( 'comment' ), 'edit' );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A user who can edit a typed comment can read it in the edit context, which
	 * is what the update response already returns.
	 *
	 * @ticket 35214
	 */
	public function test_review_editor_can_read_review_comment_in_edit_context(): void {
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_get( $this->make_comment( 'review' ), 'edit' );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * On the default model, editing a comment through its post does not grant the
	 * edit context.
	 *
	 * @ticket 35214
	 */
	public function test_post_author_cannot_read_default_comment_in_edit_context(): void {
		$author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $author_id ) );
		$comment_id = $this->make_comment( 'comment', $post_id );

		wp_set_current_user( $author_id );

		$this->assertTrue( current_user_can( 'edit_comment', $comment_id ), 'The post author should be able to edit the comment.' );
		$this->assertErrorResponse( 'rest_forbidden_context', $this->dispatch_get( $comment_id, 'edit' ), 403 );
	}

	/**
	 * A type that only overrides moderation still derives editing from the post,
	 * so the edit context needs its moderation primitive.
	 *
	 * @ticket 35214
	 */
	public function test_post_author_cannot_read_comment_of_type_overriding_only_moderation_in_edit_context(): void {
		register_comment_type( 'flag', array( 'capabilities' => array( 'moderate_comments' => 'moderate_flags' ) ) );

		$author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $author_id ) );
		$comment_id = $this->make_comment( 'flag', $post_id );

		wp_set_current_user( $author_id );

		$this->assertTrue( current_user_can( 'edit_comment', $comment_id ), 'The post author should be able to edit the comment.' );
		$this->assertErrorResponse( 'rest_forbidden_context', $this->dispatch_get( $comment_id, 'edit' ), 403 );
	}

	/*
	 * Orphaned comments (comment_post_ID = 0) through check_read_permission().
	 */

	/**
	 * Reading an orphaned default comment requires passing both the orphan gate
	 * (moderate_comment) and the final edit_comment check, which for orphans
	 * falls back to edit_posts - so administrators pass and bare moderators do
	 * not, exactly as before this change.
	 *
	 * @ticket 35214
	 */
	public function test_admin_can_read_orphaned_default_comment(): void {
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_get( $this->make_comment( 'comment', 0 ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 35214
	 */
	public function test_subscriber_cannot_read_orphaned_default_comment(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->dispatch_get( $this->make_comment( 'comment', 0 ) );

		$this->assertErrorResponse( 'rest_cannot_read', $response, 403 );
	}

	/**
	 * The type's moderation primitive is enough to read an orphaned comment of an
	 * independent type; its edit primitives are not needed.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_can_read_orphaned_review_comment(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_get( $this->make_comment( 'review', 0 ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Even an administrator (global moderate_comments and edit_posts) cannot
	 * read an orphaned comment of an independent type.
	 *
	 * @ticket 35214
	 */
	public function test_admin_cannot_read_orphaned_review_comment(): void {
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_get( $this->make_comment( 'review', 0 ) );

		$this->assertErrorResponse( 'rest_cannot_read', $response, 403 );
	}

	/**
	 * The `?post=0` collection gate stays on the global primitive: a global
	 * moderator gets the list with independent-type orphans filtered out, while
	 * a type moderator is rejected at the gate. This pins the known, documented
	 * divergence until a per-type collection treatment exists.
	 *
	 * @ticket 35214
	 */
	public function test_orphan_collection_gate_uses_global_primitive(): void {
		$default_orphan = $this->make_comment( 'comment', 0 );
		$review_orphan  = $this->make_comment( 'review', 0 );

		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', 0 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$ids = wp_list_pluck( $data, 'id' );
		$this->assertContains( $default_orphan, $ids, 'The default-type orphan should be listed for an administrator.' );

		// The type defaults to 'comment', so request the independent type to reach the per-comment check.
		$request->set_param( 'type', 'review' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'], 'The query should match the independent-type orphan.' );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertNotContains( $review_orphan, wp_list_pluck( $data, 'id' ), 'The independent-type orphan should be filtered out for an administrator.' );

		wp_set_current_user( self::$review_moderator_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', 0 );
		$response = rest_get_server()->dispatch( $request );

		$this->assertErrorResponse( 'rest_cannot_read', $response, 403 );
	}

	/*
	 * Notes and reactions keep trunk behavior: `edit_comment`, not moderation, gates them.
	 */

	/**
	 * Creates a note on the shared post, or a reaction to one, authored by the given user.
	 *
	 * @param string $comment_type Either 'note' or 'reaction'.
	 * @param int    $user_id      Comment author.
	 * @return int The new comment ID.
	 */
	private function make_editorial_comment( string $comment_type, int $user_id ): int {
		$args = array(
			'comment_post_ID'  => self::$post_id,
			'comment_type'     => $comment_type,
			'comment_approved' => '1',
			'user_id'          => $user_id,
		);

		if ( 'reaction' === $comment_type ) {
			// An approved note is a resolved thread, whose reactions are frozen.
			$args['comment_parent'] = self::factory()->comment->create(
				array(
					'comment_post_ID'  => self::$post_id,
					'comment_type'     => 'note',
					'comment_approved' => '0',
					'user_id'          => self::$admin_id,
				)
			);
		}

		return self::factory()->comment->create( $args );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_editorial_comment_types(): array {
		return array(
			'note'     => array( 'note' ),
			'reaction' => array( 'reaction' ),
		);
	}

	/**
	 * A global moderator who cannot edit the post cannot read their own note or
	 * reaction in the edit context.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_editorial_comment_types
	 */
	public function test_global_moderator_cannot_read_editorial_comment_in_edit_context( string $comment_type ): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_get( $this->make_editorial_comment( $comment_type, self::$global_moderator_id ), 'edit' );

		$this->assertErrorResponse( 'rest_forbidden_context', $response, 403 );
	}

	/**
	 * @ticket 35214
	 *
	 * @dataProvider data_editorial_comment_types
	 */
	public function test_post_editor_can_read_editorial_comment_in_edit_context( string $comment_type ): void {
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_get( $this->make_editorial_comment( $comment_type, self::$admin_id ), 'edit' );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * A global moderator who cannot edit the post cannot delete their own note or
	 * reaction.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_editorial_comment_types
	 */
	public function test_global_moderator_cannot_delete_editorial_comment( string $comment_type ): void {
		wp_set_current_user( self::$global_moderator_id );

		$response = $this->dispatch_delete( $this->make_editorial_comment( $comment_type, self::$global_moderator_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * @ticket 35214
	 *
	 * @dataProvider data_editorial_comment_types
	 */
	public function test_post_editor_can_delete_own_editorial_comment( string $comment_type ): void {
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_delete( $this->make_editorial_comment( $comment_type, self::$admin_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/*
	 * Security hardening: status changes, read access, collections and parents.
	 */

	/**
	 * Creates a held comment of the given type.
	 *
	 * @param string $comment_type Comment type slug.
	 * @param int    $user_id      Optional. Comment author. Default 0 (anonymous).
	 * @param int    $post_id      Optional. Post to attach the comment to. Default 0 (the shared post).
	 * @return int The new comment ID.
	 */
	private function make_held_comment( string $comment_type, int $user_id = 0, int $post_id = 0 ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id ? $post_id : self::$post_id,
				'comment_type'     => $comment_type,
				'comment_approved' => '0',
				'user_id'          => $user_id,
			)
		);
	}

	/**
	 * Creates a private post owned by the administrator.
	 *
	 * @return int The new post ID.
	 */
	private function make_private_post(): int {
		return self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => self::$admin_id,
			)
		);
	}

	/**
	 * Creates a subscriber holding the given extra primitive.
	 *
	 * @param string $cap Primitive capability to grant.
	 * @return int The new user ID.
	 */
	private function make_user_with_cap( string $cap ): int {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( $cap );

		return $user->ID;
	}

	/**
	 * Dispatches a REST request that changes a comment's status.
	 *
	 * @param int    $comment_id Comment to update.
	 * @param string $status     New status.
	 * @return WP_REST_Response
	 */
	private function dispatch_status( int $comment_id, string $status ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'status', $status );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Dispatches a REST request that changes a comment's parent.
	 *
	 * @param int $comment_id Comment to update.
	 * @param int $parent_id  New parent comment ID.
	 * @return WP_REST_Response
	 */
	private function dispatch_reparent( int $comment_id, int $parent_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'parent', $parent_id );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The type's own edit primitive lets authors edit their comments, but not
	 * moderate them, or pre-moderation of the type could be bypassed.
	 *
	 * @ticket 35214
	 */
	public function test_review_author_cannot_approve_own_held_review(): void {
		$author_id  = $this->make_user_with_cap( 'edit_reviews' );
		$comment_id = $this->make_held_comment( 'review', $author_id );
		wp_set_current_user( $author_id );

		$response = $this->dispatch_status( $comment_id, 'approved' );

		$this->assertErrorResponse( 'rest_comment_invalid_status', $response, 403 );
		$this->assertSame( 'unapproved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_author_can_edit_own_held_review_content(): void {
		$author_id  = $this->make_user_with_cap( 'edit_reviews' );
		$comment_id = $this->make_held_comment( 'review', $author_id );
		wp_set_current_user( $author_id );

		$response = $this->dispatch_update( $comment_id );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Re-sending the current status is not a status change.
	 *
	 * @ticket 35214
	 */
	public function test_review_author_can_resend_unchanged_status(): void {
		$author_id  = $this->make_user_with_cap( 'edit_reviews' );
		$comment_id = $this->make_held_comment( 'review', $author_id );
		wp_set_current_user( $author_id );

		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'content', 'Updated content' );
		$request->set_param( 'status', 'hold' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'unapproved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_editor_cannot_spam_review(): void {
		$comment_id = $this->make_comment( 'review' );
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_status( $comment_id, 'spam' );

		$this->assertErrorResponse( 'rest_comment_invalid_status', $response, 403 );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * `unspam` and `untrash` restore a stored status, or hold the comment, even
	 * when it is not spam or trash, so they are status changes too.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_restore_statuses
	 */
	public function test_review_editor_cannot_restore_status_of_approved_review( string $status ): void {
		$comment_id = $this->make_comment( 'review' );
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_status( $comment_id, $status );

		$this->assertErrorResponse( 'rest_comment_invalid_status', $response, 403 );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_restore_statuses(): array {
		return array(
			'unspam'  => array( 'unspam' ),
			'untrash' => array( 'untrash' ),
		);
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_can_approve_held_review(): void {
		$comment_id = $this->make_held_comment( 'review' );
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_status( $comment_id, 'approved' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * A bare global `moderate_comments` does not reach an independent type.
	 *
	 * @ticket 35214
	 */
	public function test_admin_without_type_caps_cannot_approve_held_review(): void {
		$comment_id = $this->make_held_comment( 'review' );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_status( $comment_id, 'approved' );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
		$this->assertSame( 'unapproved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * The default model keeps letting a post's editor moderate its comments.
	 *
	 * @ticket 35214
	 */
	public function test_post_author_can_still_approve_default_comment_on_own_post(): void {
		$author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $author_id ) );
		$comment_id = $this->make_held_comment( 'comment', 0, $post_id );
		wp_set_current_user( $author_id );

		$response = $this->dispatch_status( $comment_id, 'approved' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * Without a per-row gate, the collection would return edit-only fields of
	 * comments that the single-item route refuses.
	 *
	 * @ticket 35214
	 */
	public function test_edit_context_collection_omits_review_comments_for_global_moderator(): void {
		$review_id  = $this->make_comment( 'review' );
		$comment_id = $this->make_comment( 'comment' );
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'post', self::$post_id );
		$request->set_param( 'type', 'review' );
		$reviews = rest_get_server()->dispatch( $request );
		$request->set_param( 'type', 'comment' );
		$comments = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $reviews->get_status() );
		$this->assertNotContains( $review_id, $this->get_response_ids( $reviews ), 'The review must not be returned in edit context.' );
		$this->assertContains( $comment_id, $this->get_response_ids( $comments ), 'Default comments must still be returned.' );
	}

	/**
	 * The collection lists the typed comments that the single-item route returns
	 * in the edit context.
	 *
	 * @ticket 35214
	 */
	public function test_edit_context_collection_includes_review_comments_for_review_editor(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$user->add_cap( 'edit_others_reviews' );
		$review_id = $this->make_comment( 'review' );

		wp_set_current_user( $user->ID );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'post', self::$post_id );
		$request->set_param( 'type', 'review' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertContains( $review_id, wp_list_pluck( $data, 'id' ) );
	}

	/**
	 * @ticket 35214
	 */
	public function test_view_context_collection_still_returns_approved_review_comments(): void {
		$review_id = $this->make_comment( 'review' );
		wp_set_current_user( self::$admin_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'type', 'review' );
		$request->set_param( 'post', self::$post_id );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $review_id, $this->get_response_ids( $response ) );
	}

	/**
	 * Moderating a type implies reading its comments on posts the user can read.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_can_read_held_review_in_edit_context(): void {
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_get( $this->make_held_comment( 'review' ), 'edit' );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_read_review_on_private_post(): void {
		$comment_id = $this->make_comment( 'review', $this->make_private_post() );
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_get( $comment_id, 'edit' );

		$this->assertErrorResponse( 'rest_cannot_read', $response, 403 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_editor_cannot_read_review_on_private_post(): void {
		$comment_id = $this->make_comment( 'review', $this->make_private_post() );
		wp_set_current_user( self::$review_editor_id );

		$response = $this->dispatch_get( $comment_id );

		$this->assertErrorResponse( 'rest_cannot_read', $response, 403 );
	}

	/**
	 * A collection without a post filter is only filtered per row.
	 *
	 * @ticket 35214
	 */
	public function test_review_editor_collection_omits_reviews_on_private_posts(): void {
		$private_id = $this->make_comment( 'review', $this->make_private_post() );
		$public_id  = $this->make_comment( 'review' );
		$user_id    = $this->make_user_with_cap( 'edit_others_reviews' );
		$user       = new WP_User( $user_id );
		$user->add_cap( 'edit_posts' );
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'type', 'review' );
		$request->set_param( 'status', 'all' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$ids = $this->get_response_ids( $response );
		$this->assertNotContains( $private_id, $ids, 'Reviews on private posts must not be returned.' );
		$this->assertContains( $public_id, $ids, 'Reviews on public posts must still be returned.' );
	}

	/**
	 * The update response is rendered in edit context, so update must not reach
	 * comments the user cannot read.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_update_review_on_private_post(): void {
		$comment_id = $this->make_comment( 'review', $this->make_private_post() );
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_status( $comment_id, 'hold' );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * Update never reaches a comment that the same user could not read with GET.
	 *
	 * @ticket 35214
	 */
	public function test_review_author_cannot_update_own_review_on_private_post(): void {
		$author_id  = $this->make_user_with_cap( 'edit_reviews' );
		$comment_id = $this->make_held_comment( 'review', $author_id, $this->make_private_post() );
		wp_set_current_user( $author_id );

		$this->assertSame( 403, $this->dispatch_get( $comment_id )->get_status(), 'Read' );
		$this->assertErrorResponse( 'rest_cannot_edit', $this->dispatch_update( $comment_id ), 403 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_reparent_review_to_comment_on_another_post(): void {
		$comment_id = $this->make_comment( 'review' );
		$parent_id  = $this->make_comment( 'comment', $this->make_private_post() );
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_reparent( $comment_id, $parent_id );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
		$this->assertSame( '0', $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_cannot_reparent_comment_to_comment_on_another_post(): void {
		$comment_id = $this->make_comment( 'comment' );
		$parent_id  = $this->make_comment( 'comment', self::factory()->post->create() );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_reparent( $comment_id, $parent_id );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_cannot_reparent_comment_to_missing_comment(): void {
		$comment_id = $this->make_comment( 'comment' );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_reparent( $comment_id, PHP_INT_MAX );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
	}

	/**
	 * @ticket 35214
	 */
	public function test_global_moderator_can_reparent_comment_on_same_post(): void {
		$comment_id = $this->make_comment( 'comment' );
		$parent_id  = $this->make_comment( 'comment' );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_reparent( $comment_id, $parent_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( (string) $parent_id, $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * @ticket 35214
	 */
	public function test_review_moderator_can_detach_review_from_parent(): void {
		$parent_id  = $this->make_comment( 'review' );
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'review',
				'comment_approved' => '1',
				'comment_parent'   => $parent_id,
			)
		);
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_reparent( $comment_id, 0 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '0', $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * A comment cannot be threaded under a note or a reaction, which keeps it
	 * out of editorial threads.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_editorial_parent_types
	 *
	 * @param string $parent_type Comment type of the new parent.
	 */
	public function test_global_moderator_cannot_reparent_comment_under_editorial_comment( string $parent_type ): void {
		$comment_id = $this->make_comment( 'comment' );
		$parent_id  = $this->make_comment( $parent_type );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_reparent( $comment_id, $parent_id );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
		$this->assertSame( '0', $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_editorial_parent_types(): array {
		return array(
			'note'     => array( 'note' ),
			'reaction' => array( 'reaction' ),
		);
	}

	/**
	 * A comment cannot be threaded under a trashed or spam comment.
	 *
	 * @ticket 35214
	 *
	 * @dataProvider data_hidden_parent_statuses
	 *
	 * @param string $status Status of the new parent.
	 */
	public function test_global_moderator_cannot_reparent_comment_under_hidden_comment( string $status ): void {
		$comment_id = $this->make_comment( 'comment' );
		$parent_id  = $this->make_comment( 'comment' );
		wp_set_comment_status( $parent_id, $status );
		wp_set_current_user( self::$admin_id );

		$response = $this->dispatch_reparent( $comment_id, $parent_id );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
		$this->assertSame( '0', $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_hidden_parent_statuses(): array {
		return array(
			'trash' => array( 'trash' ),
			'spam'  => array( 'spam' ),
		);
	}

	/**
	 * A comment cannot be threaded under one of its own replies, which would
	 * leave both unreachable from the top of the thread.
	 *
	 * @ticket 35214
	 */
	public function test_review_moderator_cannot_reparent_review_under_its_own_reply(): void {
		$comment_id = $this->make_comment( 'review' );
		$reply_id   = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'review',
				'comment_approved' => '1',
				'comment_parent'   => $comment_id,
			)
		);
		$nested_id  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'review',
				'comment_approved' => '1',
				'comment_parent'   => $reply_id,
			)
		);
		wp_set_current_user( self::$review_moderator_id );

		$response = $this->dispatch_reparent( $comment_id, $nested_id );

		$this->assertErrorResponse( 'rest_comment_invalid_parent', $response, 400 );
		$this->assertSame( '0', $this->get_comment_parent_id( $comment_id ) );
	}

	/**
	 * Renaming only the edit primitives also separates editing from moderation,
	 * as in map_meta_cap().
	 *
	 * @ticket 35214
	 *
	 * @covers WP_REST_Comments_Controller::update_item_permissions_check
	 */
	public function test_editor_of_type_overriding_only_edit_primitives_cannot_spam(): void {
		register_comment_type(
			'rating',
			array(
				'capabilities' => array(
					'edit_comments'        => 'edit_ratings',
					'edit_others_comments' => 'edit_others_ratings',
				),
			)
		);
		$comment_id = $this->make_comment( 'rating' );
		wp_set_current_user( $this->make_user_with_cap( 'edit_others_ratings' ) );

		$response = $this->dispatch_status( $comment_id, 'spam' );

		$this->assertErrorResponse( 'rest_comment_invalid_status', $response, 403 );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}

	/**
	 * A type overriding only deletion keeps the default edit model, where editing
	 * a comment includes moderating it.
	 *
	 * @ticket 35214
	 *
	 * @covers WP_REST_Comments_Controller::update_item_permissions_check
	 */
	public function test_post_author_can_approve_comment_of_type_overriding_only_delete(): void {
		register_comment_type(
			'flag',
			array(
				'capabilities' => array(
					'delete_comments'        => 'delete_flags',
					'delete_others_comments' => 'delete_others_flags',
				),
			)
		);
		$author_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id    = self::factory()->post->create( array( 'post_author' => $author_id ) );
		$comment_id = $this->make_held_comment( 'flag', 0, $post_id );
		wp_set_current_user( $author_id );

		$response = $this->dispatch_status( $comment_id, 'approved' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'approved', wp_get_comment_status( $comment_id ) );
	}
}
