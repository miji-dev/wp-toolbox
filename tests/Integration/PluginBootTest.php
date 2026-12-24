<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration;

use Miji\Toolbox\Admin\MultisiteNotice;
use Miji\Toolbox\Plugin;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Support\PageCache;
use Miji\Toolbox\Tests\Support\IsolatesSettingsRegistration;
use WP_UnitTestCase;

final class PluginBootTest extends WP_UnitTestCase {
	use IsolatesSettingsRegistration;

	private const FILE = WP_PLUGIN_DIR . '/wp-toolbox/wp-toolbox.php';

	public function set_up(): void {
		parent::set_up();
		$this->isolateSettingsRegistration();
	}

	public function tear_down(): void {
		$this->restoreSettingsRegistration();
		parent::tear_down();
	}

	public function test_in_a_network_only_the_notice_is_added(): void {
		$before = $this->countHooks();

		Plugin::boot(self::FILE, true);

		$added = array_diff_assoc($this->countHooks(), $before);
		$this->assertSame(['all_admin_notices'], array_keys($added));
		$this->assertStringContainsString('multisite', $this->notices('administrator'));
	}

	public function test_on_a_single_site_everything_starts_without_the_notice(): void {
		remove_shortcode('wptb-yt');
		$before = $this->countHooks();

		Plugin::boot(self::FILE, false);

		$added = array_diff_assoc($this->countHooks(), $before);
		$this->assertArrayNotHasKey('all_admin_notices', $added);
		$expected = ['admin_menu', 'rest_api_init', 'update_option_wptb_settings', 'wp_loaded', 'admin_notices', 'update_plugins_github.com'];
		foreach ($expected as $hook) {
			$this->assertArrayHasKey($hook, $added);
		}
		$this->assertTrue(shortcode_exists('wptb-yt'));
	}

	public function test_on_a_single_site_the_settings_from_wp_config_are_locked(): void {
		remove_all_actions('init');

		Plugin::boot(self::FILE, false);

		$settings = array_values(array_filter(
			array_map(static fn (array $callback) => is_array($callback['function']) ? $callback['function'][0] : null, $GLOBALS['wp_filter']['init']->callbacks[10]),
			static fn ($object): bool => $object instanceof Settings,
		));
		$this->assertCount(1, $settings);
		$this->assertTrue($settings[0]->isLocked('head', 'remove_generator'));
		$this->assertFalse($settings[0]->isLocked('comments', 'disable'));
	}

	public function test_on_a_single_site_saving_empties_the_page_cache(): void {
		remove_all_actions('update_option_' . Settings::OPTION);

		Plugin::boot(self::FILE, false);

		$objects = array_map(static fn (array $callback) => is_array($callback['function']) ? $callback['function'][0] : null, $GLOBALS['wp_filter']['update_option_' . Settings::OPTION]->callbacks[10]);
		$this->assertCount(1, array_filter($objects, static fn ($object): bool => $object instanceof PageCache));
	}

	public function test_on_a_single_site_prereleases_are_not_offered_unless_asked_for(): void {
		remove_all_filters('plugins_api');
		$asked = [];
		add_filter('pre_http_request', static function () {
			return new \WP_Error('blocked');
		});
		foreach (['stable', 'beta'] as $channel) {
			add_filter("pre_site_transient_wptb_update_$channel", static function ($value) use (&$asked, $channel) {
				$asked[$channel] = true;
				return $value;
			});
		}

		Plugin::boot(self::FILE, false);
		apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'wp-toolbox']);

		$this->assertSame(['stable'], array_keys($asked));
	}

	public function test_translations_are_read_from_the_plugin_folder(): void {
		$registry = $GLOBALS['wp_textdomain_registry'];
		$GLOBALS['wp_textdomain_registry'] = $this->createMock(\WP_Textdomain_Registry::class);
		$GLOBALS['wp_textdomain_registry']->expects($this->once())->method('set_custom_path')
			->with('wptb', WP_PLUGIN_DIR . '/wp-toolbox/languages');

		try {
			Plugin::boot(self::FILE, true);
		} finally {
			$GLOBALS['wp_textdomain_registry'] = $registry;
		}
	}

	public function test_the_notice_is_an_error_that_says_what_to_do(): void {
		(new MultisiteNotice())->register();

		$html = $this->notices('administrator');

		$this->assertStringStartsWith('<div class="notice notice-error"><p>', $html);
		$this->assertStringEndsWith('</p></div>', $html);
		$this->assertStringContainsString('wp toolbox does not run in a multisite network', $html);
		$this->assertStringContainsString('Deactivate', $html);
	}

	public function test_users_who_cannot_deactivate_plugins_see_nothing(): void {
		(new MultisiteNotice())->register();

		$this->assertSame('', $this->notices('editor'));
	}

	private function notices(string $role): string {
		wp_set_current_user(self::factory()->user->create(['role' => $role]));
		ob_start();
		do_action('all_admin_notices');

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, int> number of callbacks per hook
	 */
	private function countHooks(): array {
		return array_map(static fn ($hook) => array_sum(array_map('count', $hook->callbacks)), $GLOBALS['wp_filter']);
	}
}
