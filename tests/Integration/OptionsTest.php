<?php
use PHPUnit\Framework\Attributes\DataProvider;

final class OptionsTest extends WordPressTestCase {
	public function test_settings_discard_invalid_and_unrecognized_values(): void {
		$input = [ 'tsu_visible' => [], 'tsu_nodate' => 'bogus', 'extra' => 'bad', 'tsu_preserve_author' => [], 'tsu_preserve_date' => 'invalid' ];
		self::assertSame( [ 'tsu_nodate' => 'nothing' ], TAO_ScheduleUpdate_Options::sanitize( $input ) );
	}

	public static function preferences(): iterable {
		foreach ( [ 'nothing', 'publish' ] as $policy ) {
			$base = [ 'tsu_nodate' => $policy ];
			foreach ( [ 'on', 'off' ] as $value ) {
				yield "$policy preserve $value" => [ $base + [ 'tsu_preserve_author' => $value, 'tsu_preserve_date' => 'on' === $value ? 'off' : 'on' ] ];
			}
			yield "$policy default" => [ $base ];
			yield "$policy visible" => [ $base + [ 'tsu_visible' => 'on' ] ];
			yield "$policy recursive" => [ $base + [ 'tsu_recursive' => 'on' ] ];
			yield "$policy both" => [ $base + [ 'tsu_visible' => 'on', 'tsu_recursive' => 'on' ] ];
		}
	}

	#[DataProvider( 'preferences' )]
	public function test_registered_settings_round_trip( array $expected ): void {
		global $wp_settings_sections, $wp_settings_fields, $title;
		$before = [ $wp_settings_sections, $wp_settings_fields, $title ];
		$title = '<em>Schedule</em>';
		try {
			TAO_ScheduleUpdate_Options::init();
			$setting = get_registered_settings()['tsu_options'];
			self::assertSame( 'tao_schedule_update', $setting['group'] );
			$policy = $expected['tsu_nodate'];
			update_option( 'tsu_options', $expected + [ 'extra' => '<script>' ] );
			TAO_ScheduleUpdate_Options::load_options();
			self::assertSame( $expected, get_option( 'tsu_options' ) );
			self::assertSame( $policy, TAO_ScheduleUpdate_Options::get( 'tsu_nodate' ) );

			$html = $this->renderHtml( TAO_ScheduleUpdate_Options::options_page_html(...) );
			self::assertStringContainsString( '&lt;em&gt;Schedule&lt;/em&gt;', $html );
			self::assertStringContainsString( 'name="_wpnonce"', $html );
			self::assertMatchesRegularExpression( '/value="' . $policy . '"\s+selected=/', $html );
			foreach ( [ 'tsu_preserve_author', 'tsu_preserve_date' ] as $key ) {
				self::assertStringContainsString( 'name="tsu_options[' . $key . ']" value="off"', $html );
				self::assertSame( 1, preg_match( '/<input id="' . $key . '"[^>]*>/', $html, $match ) );
				self::assertSame( 'on' === ( $expected[ $key ] ?? 'on' ), str_contains( $match[0], 'checked=' ) );
			}
			foreach ( [ 'tsu_visible', 'tsu_recursive' ] as $name ) {
				self::assertSame( 1, preg_match( '/<input id="' . $name . '"[^>]*>/', $html, $match ) );
				self::assertSame( isset( $expected[ $name ] ), str_contains( $match[0], 'checked=' ) );
			}
		} finally {
			unregister_setting( 'tao_schedule_update', 'tsu_options' );
			[ $wp_settings_sections, $wp_settings_fields, $title ] = $before;
		}
	}

	public function test_menu_requires_manage_options(): void {
		global $submenu, $_registered_pages, $_parent_pages, $admin_page_hooks;
		$before = [ $submenu, $_registered_pages, $_parent_pages, $admin_page_hooks ];
		$admin_page_hooks['options-general.php'] = 'settings';
		$hook = get_plugin_page_hookname( 'tsu', 'options-general.php' );
		$render = [ TAO_ScheduleUpdate_Options::class, 'options_page_html' ];
		try {
			TAO_ScheduleUpdate_Options::options_page();
			self::assertNotFalse( has_action( $hook, $render ) );
			$item = end( $submenu['options-general.php'] );
			self::assertSame( 'manage_options', $item[1] );
			self::assertSame( 'tsu', $item[2] );
			wp_set_current_user( $this->contributor() );
			self::assertSame( '', $this->renderHtml( $render ) );
		} finally {
			remove_action( $hook, $render );
			[ $submenu, $_registered_pages, $_parent_pages, $admin_page_hooks ] = $before;
		}
	}

	public function test_missing_preferences_and_unsafe_field_names(): void {
		delete_option( 'tsu_options' );
		TAO_ScheduleUpdate_Options::load_options();
		self::assertSame( 'on', TAO_ScheduleUpdate_Options::get( 'tsu_preserve_author' ) );
		self::assertSame( 'on', TAO_ScheduleUpdate_Options::get( 'tsu_preserve_date' ) );
		self::assertNull( TAO_ScheduleUpdate_Options::get( 'tsu_visible' ) );
		self::assertSame( [ 'tsu_nodate' => 'nothing' ], TAO_ScheduleUpdate_Options::sanitize( null ) );
		$html = $this->renderHtml( static fn() => TAO_ScheduleUpdate_Options::field_visible_cb( [ 'label_for' => '"><script>' ] ) );
		self::assertStringContainsString( '&quot;&gt;&lt;script&gt;', $html );
	}
}
