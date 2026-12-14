<?php
final class EditorTest extends ScheduledUpdateTestCase {
	public function test_meta_box_displays_local_schedule_and_clear_control(): void {
		global $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes;
		$stamp = $this->schedule();
		$previous = [ $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes ];
		$wp_scripts = $wp_styles = null;
		try {
			set_current_screen( 'post' );
			$wasBlockEditor = $current_screen->is_block_editor();
			$current_screen->is_block_editor( false );
			$post = get_post( $this->copy );
			self::assertSame( '', $this->renderHtml( static fn() => do_action( 'add_meta_boxes', 'post', $post ) ) );
			self::assertTrue( wp_style_is( 'jquery-ui-blitzer' ) );
			$css = implode( '', wp_styles()->get_data( 'jquery-ui-blitzer', 'after' ) );
			self::assertStringContainsString( '#submitpost .misc-pub-curtime', $css );
			self::assertDoesNotMatchRegularExpression( '/#(misc-publishing-actions|minor-publishing-actions|preview-action)\b/', $css );
			self::assertTrue( wp_script_is( 'tao_sc_publish-datepicker.js' ) );
			$html = $this->renderHtml( static fn() => TAO_ScheduleUpdate::create_meta_box( $post ) );
		} finally {
			$current_screen->is_block_editor( $wasBlockEditor );
			[ $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes ] = $previous;
		}

		self::assertStringContainsString( 'tao-clear-date', $html );
		self::assertStringContainsString( 'America/New_York', $html );
		self::assertStringContainsString( gmdate( 'd.m.Y', $stamp ), $html );
	}

	public function test_authenticated_ajax_uses_offset_at_publication(): void {
		$this->schedule();
		$_REQUEST = [
			'postid' => (string) $this->copy,
			'_ajax_nonce' => wp_create_nonce( 'load_pubdate' ),
		];

		$output = $this->captureExit( TAO_ScheduleUpdate::load_pubdate(...) );
		self::assertStringContainsString( 'UTC-0400', $output );
	}
}
