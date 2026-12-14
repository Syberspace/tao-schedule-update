<?php
final class EditorTest extends WordPressTestCase {
	public function test_meta_box_displays_local_schedule_and_clear_control(): void {
		global $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes;
		$stamp = $this->schedule();
		$previous = [ $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes ];
		$wp_scripts = $wp_styles = null;
		ob_start();
		try {
			set_current_screen( 'post' );
			$post = get_post( $this->copy );
			do_action( 'add_meta_boxes', 'post', $post );
			self::assertTrue( wp_script_is( 'tao_sc_publish-datepicker.js' ) );
			ob_clean();
			TAO_ScheduleUpdate::create_meta_box( $post );
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
			[ $current_screen, $wp_scripts, $wp_styles, $wp_meta_boxes ] = $previous;
		}

		self::assertStringContainsString( 'tao-clear-date', $html );
		self::assertStringContainsString( 'America/New_York', $html );
		self::assertStringContainsString( gmdate( 'd.m.Y', $stamp ), $html );
	}

	public function test_fractional_offset_west_of_utc(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', -3.5 );
		self::assertStringContainsString( 'UTC-0330', TAO_ScheduleUpdate::get_pubdate( time() ) );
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
