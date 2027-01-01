<?php
/**
 * Integration tests for the note and reaction capability models.
 *
 * @group restapi
 * @group comment
 * @group capabilities
 * @group notes
 *
 * @covers ::create_initial_comment_types
 * @covers WP_REST_Comments_Controller::check_edit_permission
 * @covers WP_REST_Comments_Controller::check_delete_permission
 */
class Tests_REST_Note_Capabilities extends WP_Test_REST_TestCase {

	/**
	 * Post the notes are attached to, written by the author user.
	 *
	 * @var int
	 */
	protected static int $post_id;

	/**
	 * Post written by the administrator, which the author cannot edit.
	 *
	 * @var int
	 */
	protected static int $admin_post_id;

	/**
	 * @var int
	 */
	protected static int $admin_id;

	/**
	 * @var int
	 */
	protected static int $editor_id;

	/**
	 * @var int
	 */
	protected static int $author_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		self::$admin_id      = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor_id     = $factory->user->create( array( 'role' => 'editor' ) );
		self::$author_id     = $factory->user->create( array( 'role' => 'author' ) );
		self::$post_id       = $factory->post->create( array( 'post_author' => self::$author_id ) );
		self::$admin_post_id = $factory->post->create( array( 'post_author' => self::$admin_id ) );
	}

	/**
	 * Creates an open note.
	 *
	 * @param int      $user_id Note author.
	 * @param int|null $post_id Optional. Post to attach the note to. Default null (the author's post).
	 * @return int The new comment ID.
	 */
	private function make_note( int $user_id, ?int $post_id = null ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => $post_id ?? self::$post_id,
				'comment_type'     => 'note',
				'comment_approved' => '0',
				'user_id'          => $user_id,
			)
		);
	}

	/**
	 * Creates a reaction to a new open note on the author's post.
	 *
	 * @param int $user_id Reaction author.
	 * @return int The new comment ID.
	 */
	private function make_reaction( int $user_id ): int {
		return self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'reaction',
				'comment_parent'   => $this->make_note( self::$author_id ),
				'comment_approved' => '1',
				'comment_content'  => '2764',
				'user_id'          => $user_id,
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
	 * A note stored with a mixed-case type still takes edit access to its post,
	 * since map_meta_cap() looks the type up case-insensitively.
	 *
	 * @ticket 66734
	 *
	 * @covers ::map_meta_cap
	 */
	public function test_mixed_case_note_type_still_requires_edit_access_to_the_post(): void {
		$comment_id = self::factory()->comment->create(
			array(
				'comment_post_ID' => self::$admin_post_id,
				'comment_type'    => 'Note',
				'user_id'         => self::$author_id,
			)
		);

		$this->assertFalse( user_can( self::$author_id, 'edit_comment', $comment_id ), 'Editing should need edit access to the post.' );
		$this->assertFalse( user_can( self::$author_id, 'delete_comment', $comment_id ), 'Deleting should need edit access to the post.' );
	}

	/**
	 * @ticket 66734
	 */
	public function test_author_can_update_and_delete_own_note_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$note_id = $this->make_note( self::$author_id );

		$this->assertSame( 200, $this->dispatch_update( $note_id )->get_status() );
		$this->assertSame( 200, $this->dispatch_delete( $note_id )->get_status() );
	}

	/**
	 * An author cannot change another user's note, even on their own post.
	 *
	 * @ticket 66734
	 */
	public function test_author_cannot_update_another_users_note_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_update( $this->make_note( self::$admin_id ) );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
	}

	/**
	 * @ticket 66734
	 */
	public function test_author_cannot_delete_another_users_note_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_delete( $this->make_note( self::$admin_id ) );

		$this->assertErrorResponse( 'rest_cannot_delete', $response, 403 );
	}

	/**
	 * @ticket 66734
	 */
	public function test_editor_can_update_and_delete_another_users_note(): void {
		wp_set_current_user( self::$editor_id );

		$note_id = $this->make_note( self::$author_id );

		$this->assertSame( 200, $this->dispatch_update( $note_id )->get_status() );
		$this->assertSame( 200, $this->dispatch_delete( $note_id )->get_status() );
	}

	/**
	 * Owning a note is not enough: the user must still be able to edit its post.
	 *
	 * @ticket 66734
	 */
	public function test_author_cannot_change_own_note_on_a_post_they_cannot_edit(): void {
		wp_set_current_user( self::$author_id );

		$note_id = $this->make_note( self::$author_id, self::$admin_post_id );

		// The requirement lives in map_meta_cap(), so every caller gets it, not only REST.
		$this->assertFalse( user_can( self::$author_id, 'edit_comment', $note_id ) );
		$this->assertFalse( user_can( self::$author_id, 'edit_wp_note', $note_id ) );
		$this->assertFalse( user_can( self::$author_id, 'delete_comment', $note_id ) );

		$this->assertErrorResponse( 'rest_cannot_edit', $this->dispatch_update( $note_id ), 403 );
		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $note_id ), 403 );
	}

	/**
	 * Resolving a thread stays open to anyone who can edit the post.
	 *
	 * @ticket 66734
	 */
	public function test_author_can_resolve_and_reopen_another_users_note_on_own_post(): void {
		wp_set_current_user( self::$author_id );

		$note_id = $this->make_note( self::$admin_id );

		foreach ( array( 'approved', 'hold' ) as $status ) {
			$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $note_id );
			$request->set_param( 'status', $status );

			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), "Setting the status to {$status} should be allowed." );
			$data = $response->get_data();
			$this->assertIsArray( $data );
			$this->assertSame( $status, $data['status'] );
		}
	}

	/**
	 * A status change cannot carry an edit, or trash the note, on someone else's note.
	 *
	 * @ticket 66734
	 *
	 * @testWith [{"status": "approved", "content": "Rewritten"}]
	 *           [{"status": "trash"}]
	 *
	 * @param array<string, string> $params Request parameters.
	 */
	public function test_author_cannot_use_a_status_change_to_alter_another_users_note( array $params ): void {
		wp_set_current_user( self::$author_id );

		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $this->make_note( self::$admin_id ) );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$this->assertErrorResponse( 'rest_cannot_edit', rest_get_server()->dispatch( $request ), 403 );
	}

	/**
	 * Dispatches a REST request to change a comment's status.
	 *
	 * @param int                  $comment_id Comment to update.
	 * @param string               $status     New status.
	 * @param array<string, mixed> $params     Optional. Extra request parameters. Default empty array.
	 * @return WP_REST_Response
	 */
	private function dispatch_status( int $comment_id, string $status, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $comment_id );
		$request->set_param( 'status', $status );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Resolving someone else's note must not rewrite its author data or re-filter its content.
	 *
	 * @ticket 66734
	 */
	public function test_resolving_another_users_note_changes_only_its_status(): void {
		$content = 'Admin <iframe src="https://example.org/"></iframe> text';
		$note_id = self::factory()->comment->create(
			array(
				'comment_post_ID'   => self::$post_id,
				'comment_type'      => 'note',
				'comment_approved'  => '0',
				'comment_content'   => $content,
				'comment_author_IP' => '192.0.2.1',
				'comment_agent'     => 'AdminUA',
				'user_id'           => self::$admin_id,
			)
		);

		$server = $_SERVER;

		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
		$_SERVER['HTTP_USER_AGENT'] = 'AuthorUA';

		$edit_comment = new MockAction();
		add_action( 'edit_comment', array( $edit_comment, 'action' ) );

		wp_set_current_user( self::$author_id );
		$response = $this->dispatch_status( $note_id, 'approved' );

		$_SERVER = $server;

		$this->assertSame( 200, $response->get_status() );

		$note = get_comment( $note_id );
		$this->assertInstanceOf( WP_Comment::class, $note );
		$this->assertSame( '1', $note->comment_approved );
		$this->assertSame( '192.0.2.1', $note->comment_author_IP );
		$this->assertSame( 'AdminUA', $note->comment_agent );
		$this->assertSame( $content, $note->comment_content );
		$this->assertSame( 0, $edit_comment->get_call_count(), 'A status change should not go through wp_update_comment().' );
	}

	/**
	 * Re-sending the current status succeeds without changing anything.
	 *
	 * @ticket 66734
	 */
	public function test_resolving_an_already_resolved_note_succeeds(): void {
		$note_id = $this->make_note( self::$admin_id );
		wp_set_comment_status( $note_id, 'approve' );

		wp_set_current_user( self::$author_id );

		$this->assertSame( 200, $this->dispatch_status( $note_id, 'approved' )->get_status() );
		$this->assertSame( '1', get_comment( $note_id )->comment_approved ?? null );
	}

	/**
	 * Someone who cannot edit or delete a note cannot undo its owner's trashing or spamming of it.
	 *
	 * @ticket 66734
	 *
	 * @testWith ["trash"]
	 *           ["spam"]
	 *
	 * @param string $status Status the note owner moved the note to.
	 */
	public function test_resolution_exception_does_not_restore_a_removed_note( string $status ): void {
		$note_id = $this->make_note( self::$admin_id );
		wp_set_comment_status( $note_id, $status );

		wp_set_current_user( self::$author_id );

		$this->assertErrorResponse( 'rest_cannot_edit', $this->dispatch_status( $note_id, 'hold' ), 403 );
		$this->assertSame( $status, get_comment( $note_id )->comment_approved ?? null );
	}

	/**
	 * Only a status, and parameters that shape the response, pass the resolution exception.
	 *
	 * @ticket 66734
	 */
	public function test_resolution_exception_rejects_parameters_outside_its_allow_list(): void {
		$written = null;

		register_rest_field(
			'comment',
			'plugin_field',
			array(
				'update_callback' => static function ( $value ) use ( &$written ): bool {
					$written = $value;
					return true;
				},
			)
		);

		wp_set_current_user( self::$author_id );
		$note_id  = $this->make_note( self::$admin_id );
		$response = $this->dispatch_status( $note_id, 'approved', array( 'plugin_field' => 'written' ) );

		/** @var array<string, array<string, mixed>> $wp_rest_additional_fields */
		global $wp_rest_additional_fields;
		unset( $wp_rest_additional_fields['comment']['plugin_field'] );

		$this->assertErrorResponse( 'rest_cannot_edit', $response, 403 );
		$this->assertNull( $written );
		$this->assertSame( '0', get_comment( $note_id )->comment_approved ?? null );
	}

	/**
	 * `unapproved` is not a status update_item() can set.
	 *
	 * @ticket 66734
	 */
	public function test_resolution_exception_rejects_unapproved(): void {
		wp_set_current_user( self::$author_id );

		$this->assertErrorResponse( 'rest_cannot_edit', $this->dispatch_status( $this->make_note( self::$admin_id ), 'unapproved' ), 403 );
	}

	/**
	 * @ticket 66734
	 */
	public function test_resolution_exception_accepts_response_parameters(): void {
		wp_set_current_user( self::$author_id );

		$response = $this->dispatch_status(
			$this->make_note( self::$admin_id ),
			'approved',
			array(
				'context' => 'edit',
				'_locale' => 'user',
				'_fields' => 'id,status',
			)
		);

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Plain permalinks put `rest_route` in the query string, and cookie clients may send `_wpnonce` there.
	 *
	 * @ticket 66734
	 */
	public function test_resolution_exception_ignores_transport_query_parameters(): void {
		wp_set_current_user( self::$author_id );

		$note_id = $this->make_note( self::$admin_id );
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments/' . $note_id );
		$request->set_query_params(
			array(
				'rest_route' => '/wp/v2/comments/' . $note_id,
				'_wpnonce'   => wp_create_nonce( 'wp_rest' ),
			)
		);
		$request->set_body_params( array( 'status' => 'approved' ) );

		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( '1', get_comment( $note_id )->comment_approved ?? null );
	}

	/**
	 * Only a thread is resolved or reopened, so the exception does not cover replies.
	 *
	 * @ticket 66734
	 */
	public function test_resolution_exception_does_not_apply_to_replies(): void {
		$reply_id = self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::$post_id,
				'comment_type'     => 'note',
				'comment_parent'   => $this->make_note( self::$author_id ),
				'comment_approved' => '0',
				'user_id'          => self::$admin_id,
			)
		);

		wp_set_current_user( self::$author_id );

		$this->assertErrorResponse( 'rest_cannot_edit', $this->dispatch_status( $reply_id, 'approved' ), 403 );
		$this->assertSame( '0', get_comment( $reply_id )->comment_approved ?? null );
	}

	/**
	 * A user who can edit the note resolves it through the regular update path, so its hooks still fire.
	 *
	 * @ticket 66734
	 */
	public function test_resolving_own_note_goes_through_the_regular_update_path(): void {
		$preprocess = new MockAction();
		add_filter( 'rest_preprocess_comment', array( $preprocess, 'filter' ) );

		wp_set_current_user( self::$author_id );
		$note_id = $this->make_note( self::$author_id );

		$this->assertSame( 200, $this->dispatch_status( $note_id, 'approved' )->get_status() );
		$this->assertSame( '1', get_comment( $note_id )->comment_approved ?? null );
		$this->assertSame( 1, $preprocess->get_call_count() );
	}

	/**
	 * Notes on a post type with its own capability type are judged by that type's primitives.
	 *
	 * @ticket 66734
	 */
	public function test_notes_on_a_page_use_the_page_primitives(): void {
		$caps = array(
			'read'                 => true,
			'edit_pages'           => true,
			'edit_published_pages' => true,
		);
		add_role( 'wptests_page_author', 'Page author', $caps );
		add_role( 'wptests_page_editor', 'Page editor', $caps + array( 'edit_others_pages' => true ) );

		$page_author = self::factory()->user->create( array( 'role' => 'wptests_page_author' ) );
		$page_editor = self::factory()->user->create( array( 'role' => 'wptests_page_editor' ) );
		$page_id     = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_author' => $page_author,
			)
		);

		$own_note    = $this->make_note( $page_author, $page_id );
		$editor_note = $this->make_note( $page_editor, $page_id );

		$this->assertTrue( user_can( $page_author, 'edit_comment', $own_note ), 'The note author should edit their own note without edit_posts.' );
		$this->assertTrue( user_can( $page_author, 'delete_comment', $own_note ), 'The note author should delete their own note without edit_posts.' );
		$this->assertFalse( user_can( $page_author, 'edit_comment', $editor_note ), 'Editing another user\'s note should take edit_others_pages.' );
		$this->assertTrue( user_can( $page_editor, 'edit_comment', $own_note ), 'edit_others_pages should cover another user\'s note.' );
		$this->assertTrue( user_can( $page_editor, 'delete_comment', $own_note ), 'edit_others_pages should cover deleting another user\'s note.' );

		remove_role( 'wptests_page_author' );
		remove_role( 'wptests_page_editor' );
	}

	/**
	 * @ticket 66734
	 */
	public function test_reactor_can_delete_own_reaction(): void {
		$reaction_id = $this->make_reaction( self::$author_id );

		$this->assertTrue( user_can( self::$author_id, 'delete_comment', $reaction_id ) );

		wp_set_current_user( self::$author_id );
		$this->assertSame( 200, $this->dispatch_delete( $reaction_id )->get_status() );
	}

	/**
	 * Comment moderators can remove someone else's reaction, for example an orphaned or abusive one.
	 *
	 * @ticket 66734
	 */
	public function test_moderator_can_delete_another_users_reaction(): void {
		$reaction_id = $this->make_reaction( self::$author_id );

		$this->assertTrue( user_can( self::$admin_id, 'delete_comment', $reaction_id ), 'An administrator should be able to remove the reaction.' );
		$this->assertTrue( user_can( self::$editor_id, 'delete_comment', $reaction_id ), 'An editor should be able to remove the reaction.' );

		wp_set_current_user( self::$editor_id );
		$this->assertSame( 200, $this->dispatch_delete( $reaction_id )->get_status() );
	}

	/**
	 * Editing the post is not enough to remove someone else's reaction on it.
	 *
	 * @ticket 66734
	 */
	public function test_post_author_without_moderate_comments_cannot_delete_reaction(): void {
		$reaction_id = $this->make_reaction( self::$editor_id );

		$this->assertFalse( user_can( self::$author_id, 'delete_comment', $reaction_id ) );

		wp_set_current_user( self::$author_id );
		$this->assertErrorResponse( 'rest_cannot_delete', $this->dispatch_delete( $reaction_id ), 403 );
		$this->assertNotNull( get_comment( $reaction_id ) );
	}

	/**
	 * Moderating comments does not reach a reaction on a post the moderator cannot edit.
	 *
	 * @ticket 66734
	 */
	public function test_moderator_cannot_delete_reaction_on_post_they_cannot_edit(): void {
		$reaction_id = $this->make_reaction( self::$editor_id );
		$moderator   = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$moderator->add_cap( 'moderate_comments' );

		$this->assertFalse( user_can( $moderator->ID, 'delete_comment', $reaction_id ) );
	}

	/**
	 * Callers that check `edit_comment`, such as wp-admin, admin-ajax and XML-RPC, are held to the same rule.
	 *
	 * @ticket 66734
	 */
	public function test_only_the_reactor_can_edit_a_reaction(): void {
		$reaction_id = $this->make_reaction( self::$editor_id );

		$this->assertTrue( user_can( self::$editor_id, 'edit_comment', $reaction_id ), 'The reactor should keep edit_comment.' );
		$this->assertFalse( user_can( self::$author_id, 'edit_comment', $reaction_id ), 'The post author should not get edit_comment.' );
		$this->assertFalse( user_can( self::$admin_id, 'edit_comment', $reaction_id ), 'An administrator should not get edit_comment.' );
	}

	/**
	 * Mention emails go to everyone who can read the note, not only those who can change it.
	 *
	 * @ticket 66734
	 *
	 * @covers ::wp_notify_note_mentions
	 * @covers ::_wp_user_can_edit_note_post
	 */
	public function test_mentioned_user_who_can_edit_the_post_is_notified(): void {
		$coauthor = self::factory()->user->create_and_get( array( 'role' => 'author' ) );

		// Let a second author edit the post, as a co-author plugin would.
		$grant_edit_post = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $coauthor ): array {
			if ( 'edit_post' === $cap && $user_id === $coauthor->ID && isset( $args[0] ) && is_numeric( $args[0] ) && self::$post_id === (int) $args[0] ) {
				return array( 'edit_posts' );
			}
			return $caps;
		};
		add_filter( 'map_meta_cap', $grant_edit_post, 10, 4 );

		$sent_to = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, array $atts ) use ( &$sent_to ): bool {
				$sent_to = array_merge( $sent_to, (array) $atts['to'] );
				return true;
			},
			10,
			2
		);

		$note = get_comment(
			self::factory()->comment->create(
				array(
					'comment_post_ID' => self::$post_id,
					'comment_type'    => 'note',
					'comment_content' => sprintf( 'Ping <span class="wp-note-mention user-%d">@Coauthor</span>', $coauthor->ID ),
					'user_id'         => self::$admin_id,
				)
			)
		);
		$this->assertInstanceOf( WP_Comment::class, $note );

		// The co-author can read the note but not change it.
		$this->assertFalse( user_can( $coauthor->ID, 'edit_comment', $note->comment_ID ) );

		wp_notify_note_mentions( $note );

		$this->assertContains( $coauthor->user_email, $sent_to );
	}

	/**
	 * A note without a post is judged as an orphan, not against the global post.
	 *
	 * @ticket 66734
	 *
	 * @covers ::map_meta_cap
	 * @covers ::_wp_user_can_edit_note_post
	 */
	public function test_orphaned_note_ignores_the_global_post(): void {
		$note_id = $this->make_note( self::$author_id, 0 );
		$note    = get_comment( $note_id );
		$this->assertInstanceOf( WP_Comment::class, $note );

		// A global post the author cannot edit must not decide access to the orphan.
		$GLOBALS['post'] = get_post( self::$admin_post_id );

		$can_edit = user_can( self::$author_id, 'edit_comment', $note_id );
		$can_post = _wp_user_can_edit_note_post( self::$author_id, $note );

		unset( $GLOBALS['post'] );

		$this->assertTrue( $can_edit, 'An orphaned note should fall back to edit_posts.' );
		$this->assertTrue( $can_post, 'An orphaned note should fall back to edit_posts.' );
	}

	/**
	 * @ticket 66734
	 */
	public function test_note_and_reaction_declare_their_own_meta_capabilities(): void {
		$note     = get_comment_type_object( 'note' );
		$reaction = get_comment_type_object( 'reaction' );

		$this->assertInstanceOf( WP_Comment_Type::class, $note );
		$this->assertInstanceOf( WP_Comment_Type::class, $reaction );

		$this->assertSame( 'edit_wp_note', $note->cap->edit_comment );
		$this->assertSame( 'delete_wp_note', $note->cap->delete_comment );
		$this->assertSame( 'delete_wp_reaction', $reaction->cap->delete_comment );
		$this->assertSame( 'edit_wp_reaction', $reaction->cap->edit_comment );

		// Moderation stays on the default model for both.
		$this->assertSame( 'moderate_comment', $note->cap->moderate_comment );
		$this->assertSame( 'moderate_comment', $reaction->cap->moderate_comment );
	}
}
