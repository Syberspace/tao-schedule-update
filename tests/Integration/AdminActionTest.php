<?php
use PHPUnit\Framework\Attributes\DataProvider;

final class AdminRedirect extends RuntimeException {}

final class AdminActionTest extends ScheduledUpdateTestCase {
	private const CREATE = 'workflow_copy_to_publish';
	private const PUBLISH = 'workflow_publish_now';

	private function request( string $action, int $id ): void {
		$_REQUEST = [ 'post' => (string) $id, 'n' => wp_create_nonce( $action . $id ) ];
	}

	private function redirect( callable $action ): string {
		// Interrupt before WordPress sends headers and the handler exits PHP.
		$this->hook( 'wp_redirect', static function ( $url, $status ) {
			throw new AdminRedirect( $url, $status );
		}, 2 );
		try {
			$action();
			self::fail( 'Expected a redirect' );
		} catch ( AdminRedirect $redirect ) {
			self::assertSame( 302, $redirect->getCode() );
			return $redirect->getMessage();
		}
	}

	public function test_create_redirects_to_new_copy_editor(): void {
		$this->request( self::CREATE, $this->original );
		$this->hook( 'TAO_ScheduleUpdate\create_publishing_post', function ( $id ) use ( &$created ) {
			$this->trackPost( $id );
			$created = $id;
		} );

		$url = $this->redirect( TAO_ScheduleUpdate::admin_action_workflow_copy_to_publish(...) );
		self::assertIsInt( $created );
		self::assertSame( admin_url( 'post.php?action=edit&post=' . $created ), $url );
		self::assertSame( 'tao_sc_publish', get_post_status( $created ) );
	}

	public function test_publish_redirects_to_original_post_type_list(): void {
		$this->request( self::PUBLISH, $this->copy );
		$url = $this->redirect( TAO_ScheduleUpdate::admin_action_workflow_publish_now(...) );
		self::assertSame( admin_url( 'edit.php?post_type=post' ), $url );
		self::assertNull( get_post( $this->copy ) );
	}

	public static function invalidRequests(): iterable {
		foreach ( [ self::CREATE, self::PUBLISH ] as $action ) {
			foreach ( [ 'missing nonce', 'malformed nonce', 'missing ID', 'malformed ID', 'wrong scope', 'expired' ] as $case ) {
				yield "$action $case" => [ $action, $case ];
			}
		}
	}

	#[DataProvider( 'invalidRequests' )]
	public function test_invalid_request_is_rejected_before_writes( string $action, string $case ): void {
		$id = self::CREATE === $action ? $this->original : $this->copy;
		$post = [ 'post' => (string) $id ];
		$nonce = [ 'n' => wp_create_nonce( $action . $id ) ];
		$_REQUEST = match ( $case ) {
			'missing nonce' => $post,
			'malformed nonce' => $post + [ 'n' => [] ],
			'missing ID' => $nonce,
			'malformed ID' => $nonce + [ 'post' => [] ],
			'wrong scope' => $post + [ 'n' => wp_create_nonce( $action . ( $id + 1 ) ) ],
			'expired' => $post + $nonce,
		};
		if ( 'expired' === $case ) {
			$this->hook( 'nonce_life', static fn() => 60 );
		}
		$this->captureExit( [ TAO_ScheduleUpdate::class, 'admin_action_' . $action ], 403 );
		self::assertSame( 'Original', get_the_title( $this->original ) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_valid_nonces_cannot_override_contributor_permissions(): void {
		wp_set_current_user( $this->contributor() );
		$this->request( self::CREATE, $this->original );
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_copy_to_publish(...) );
		$this->request( self::PUBLISH, $this->copy );
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_publish_now(...) );
		self::assertNotNull( get_post( $this->copy ) );
	}

	public function test_author_cannot_replace_another_users_post_even_when_owning_the_copy(): void {
		$author = $this->contributor();
		wp_update_user( [ 'ID' => $author, 'role' => 'author' ] );
		wp_update_post( [ 'ID' => $this->copy, 'post_author' => $author, 'post_title' => 'Blocked' ] );
		wp_set_current_user( $author );
		self::assertTrue( current_user_can( 'publish_posts' ) );
		self::assertFalse( current_user_can( 'edit_post', $this->original ) );
		foreach ( [ $this->original, $this->copy ] as $id ) {
			self::assertSame( [], TAO_ScheduleUpdate::page_row_actions( [], get_post( $id ) ) );
		}
		$this->request( self::CREATE, $this->original );
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_copy_to_publish(...) );
		$this->request( self::PUBLISH, $this->copy );
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_publish_now(...) );
		$this->fillScheduleForm();
		$this->save();
		self::assertFalse( $this->nextEvent() );

		wp_set_current_user( 0 );
		$this->hook( 'wp_doing_cron', static fn() => true );
		update_post_meta( $this->copy, self::DATE, time() - 1 );
		do_action_ref_array( 'tao_publish_post', [ 'ID' => $this->copy ] );
		self::assertSame( 'Original', get_the_title( $this->original ) );
		self::assertSame( 'tao_sc_publish', get_post_status( $this->copy ) );
	}

	public function test_insert_failure_leaves_original_unchanged(): void {
		$this->request( self::CREATE, $this->original );
		$this->hook( 'wp_insert_post_empty_content', static fn() => true );
		$this->captureExit( TAO_ScheduleUpdate::admin_action_workflow_copy_to_publish(...) );
		self::assertSame( 'publish', get_post_status( $this->original ) );
	}
}
