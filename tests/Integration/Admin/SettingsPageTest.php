<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Admin;

use Miji\Toolbox\Admin\SettingsPage;
use Miji\Toolbox\Settings\Field;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\FakeModule;
use WP_UnitTestCase;

final class SettingsPageTest extends WP_UnitTestCase {
	private const FILE = WP_PLUGIN_DIR . '/wp-toolbox/wp-toolbox.php';

	private SettingsPage $page;

	/** @var array{mixed, mixed} */
	private array $assets;

	private string $pluginDir;

	public function set_up(): void {
		parent::set_up();
		// every test starts with nothing registered or enqueued
		$this->assets = [$GLOBALS['wp_scripts'] ?? null, $GLOBALS['wp_styles'] ?? null];
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles'] = null;
		$this->pluginDir = WP_PLUGIN_DIR . '/wptb-page-' . wp_generate_password(8, false);
		$settings = new Settings([
			new FakeModule('comments', [Field::bool('disable', false, 'Disable comments', 'Turns </script><script>alert(1)</script> off.', 'How.', 'Why.')]),
			new FakeModule('elementor', [Field::bool('open', false, 'Open', 'What.', 'How.', 'Why.')], available: false),
		], ['comments' => ['disable' => true]]);
		$this->page = new SettingsPage($settings, self::FILE);
		$this->page->register();
	}

	public function tear_down(): void {
		[$GLOBALS['wp_scripts'], $GLOBALS['wp_styles']] = $this->assets;
		array_map('unlink', (array) glob($this->pluginDir . '/assets/build/*'));
		foreach (['/assets/build', '/assets', ''] as $dir) {
			if (is_dir($this->pluginDir . $dir)) {
				rmdir($this->pluginDir . $dir);
			}
		}
		unset($GLOBALS['submenu'], $GLOBALS['_wp_submenu_nopriv'], $GLOBALS['_registered_pages'], $GLOBALS['_parent_pages']);
		set_current_screen('front');
		parent::tear_down();
	}

	private function loginAs(string $role): void {
		wp_set_current_user(self::factory()->user->create(['role' => $role]));
	}

	public function test_page_is_under_settings_for_administrators(): void {
		$this->loginAs('administrator');
		set_current_screen('dashboard');

		do_action('admin_menu');

		$this->assertSame(admin_url('options-general.php?page=wp-toolbox'), menu_page_url(SettingsPage::SLUG, false));
	}

	public function test_page_is_not_added_for_other_roles(): void {
		$this->loginAs('editor');
		set_current_screen('dashboard');

		do_action('admin_menu');

		$this->assertSame('', menu_page_url(SettingsPage::SLUG, false));
	}

	/**
	 * Enqueues the page of a plugin whose build folder holds the given files.
	 *
	 * @param array<string, string> $files
	 */
	private function enqueueBuild(array $files): void {
		wp_mkdir_p($this->pluginDir . '/assets/build');
		foreach ($files as $name => $content) {
			file_put_contents($this->pluginDir . '/assets/build/' . $name, $content);
		}
		$settings = new Settings([new FakeModule('mail', [Field::bool('off', false, 'Mail & more', 'What.', 'How.', 'Why.')])]);
		(new SettingsPage($settings, $this->pluginDir . '/plugin.php'))->enqueue('settings_page_wp-toolbox');
	}

	private function buildUrl(string $file): string {
		return plugins_url(basename($this->pluginDir) . '/assets/build/' . $file);
	}

	public function test_the_built_app_is_loaded_with_its_dependencies_version_and_translations(): void {
		$this->enqueueBuild([
			'settings.asset.php' => "<?php return ['dependencies' => ['', 'wp-element', 7, 'wp-i18n'], 'version' => 'abc123'];",
			'settings.css' => '',
		]);

		$script = wp_scripts()->registered[SettingsPage::HANDLE];
		$this->assertTrue(wp_script_is(SettingsPage::HANDLE));
		$this->assertSame($this->buildUrl('settings.js'), $script->src);
		$this->assertSame(['wp-element', 'wp-i18n'], $script->deps, 'broken entries are ignored');
		$this->assertSame('abc123', $script->ver);
		$this->assertSame(1, wp_scripts()->get_data(SettingsPage::HANDLE, 'group'), 'in the footer, after the container');
		$this->assertSame('wptb', $script->textdomain);
		$this->assertSame($this->pluginDir . '/languages', $script->translations_path);

		$style = wp_styles()->registered[SettingsPage::HANDLE];
		$this->assertTrue(wp_style_is(SettingsPage::HANDLE));
		$this->assertSame($this->buildUrl('settings.css'), $style->src);
		$this->assertSame(['wp-components'], $style->deps);
		$this->assertSame('abc123', $style->ver);
		$this->assertSame('replace', wp_styles()->get_data(SettingsPage::HANDLE, 'rtl'));
		$this->assertTrue(wp_script_is('media-editor'), 'media picker');
	}

	/**
	 * @dataProvider unusableAssetFiles
	 */
	public function test_without_usable_build_information_the_default_dependencies_apply(?string $asset, array $deps): void {
		$this->enqueueBuild($asset === null ? [] : ['settings.asset.php' => $asset]);

		$script = wp_scripts()->registered[SettingsPage::HANDLE];
		$this->assertSame($deps, $script->deps);
		$this->assertNull($script->ver);
		$this->assertTrue(wp_style_is('wp-components'), 'styled even without own styles');
		$this->assertFalse(wp_style_is(SettingsPage::HANDLE));
	}

	/**
	 * @return array<string, array{string|null, list<string>}>
	 */
	public static function unusableAssetFiles(): array {
		$default = ['wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n'];
		return [
			'not built' => [null, $default],
			'damaged' => ['<?php return 1;', $default],
			'nothing in it' => ['<?php return [];', $default],
			// wp-i18n: added by wp_set_script_translations()
			'dependencies only' => ["<?php return ['dependencies' => ['wp-element']];", ['wp-element', 'wp-i18n']],
		];
	}

	public function test_the_app_gets_its_data_as_a_script_that_holds_no_markup_characters(): void {
		$this->enqueueBuild([]);

		$inline = trim(implode('', (array) wp_scripts()->get_data(SettingsPage::HANDLE, 'before')));

		$this->assertSame(1, preg_match('/^window\.wptbSettings = (\{.*\});$/s', $inline, $match));
		$this->assertSame('Mail & more', json_decode($match[1], true)['modules'][0]['fields'][0]['label']);
		$this->assertStringNotContainsString('&', $inline);
	}

	public function test_the_menu_entry_opens_the_app(): void {
		$this->loginAs('administrator');
		set_current_screen('dashboard');
		do_action('admin_menu');

		ob_start();
		do_action(get_plugin_page_hookname(SettingsPage::SLUG, 'options-general.php'));

		$this->assertStringContainsString('<div id="wptb-settings"', (string) ob_get_clean());
	}

	public function test_render_prints_the_app_container(): void {
		$this->loginAs('administrator');

		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString('<div id="wptb-settings"', $html);
		$this->assertStringContainsString('<h1>', $html, 'title is visible before the script has loaded');
	}

	public function test_script_and_data_are_only_loaded_on_the_page(): void {
		$this->loginAs('administrator');
		set_current_screen('dashboard');
		do_action('admin_menu');

		$this->page->enqueue('index.php');
		$this->assertFalse(wp_script_is(SettingsPage::HANDLE));

		$hook = get_plugin_page_hookname(SettingsPage::SLUG, 'options-general.php'); // "settings_page_wp-toolbox" in a real admin
		set_current_screen($hook);
		$this->page->enqueue($hook);
		$this->assertTrue(wp_script_is(SettingsPage::HANDLE));
		$this->assertSame(10, has_action('admin_enqueue_scripts', [$this->page, 'enqueue']));
		$this->assertTrue(wp_style_is('wp-components'));
	}

	public function test_data_describes_modules_fields_and_state(): void {
		$data = $this->page->data();

		$this->assertSame('wptb/v1/settings', $data['restPath']);
		$this->assertSame(\Miji\Toolbox\Plugin::VERSION, $data['version']);
		$this->assertSame(['comments'], array_column($data['modules'], 'id'), 'modules that are not available (e.g. Elementor not active) are not shown');
		$this->assertSame('Comments', $data['modules'][0]['title']);
		$this->assertSame('Fake module comments', $data['modules'][0]['description']);
		$this->assertSame('disable', $data['modules'][0]['fields'][0]['key']);
		$this->assertSame(['comments' => ['disable' => true], 'elementor' => ['open' => false]], $data['state']['values']);
		$this->assertSame(['comments' => ['disable']], $data['state']['locked']);
	}

	public function test_an_unavailable_module_does_not_hide_the_ones_after_it(): void {
		$page = new SettingsPage(new Settings([new FakeModule('elementor', [], available: false), new FakeModule('media', [])]), self::FILE);

		$this->assertSame(['media'], array_column($page->data()['modules'], 'id'));
	}

	public function test_inline_data_cannot_close_the_script_tag(): void {
		$this->loginAs('administrator');
		set_current_screen('settings_page_wp-toolbox');
		$this->page->enqueue('settings_page_wp-toolbox');

		$inline = implode('', (array) wp_scripts()->get_data(SettingsPage::HANDLE, 'before'));

		$this->assertStringContainsString('wptbSettings', $inline);
		$this->assertStringNotContainsString('</script>', $inline);
		$this->assertStringNotContainsString('<script>', $inline);
	}

	public function test_plugin_list_links_to_the_page(): void {
		$this->loginAs('administrator');

		$links = apply_filters('plugin_action_links_' . plugin_basename(self::FILE), ['deactivate' => 'x']);

		$this->assertStringContainsString('options-general.php?page=wp-toolbox', (string) reset($links), 'first link');
		$this->assertCount(2, $links);
	}

	public function test_no_settings_link_for_users_who_cannot_open_the_page(): void {
		$this->loginAs('editor');

		$this->assertSame(['deactivate' => 'x'], $this->page->actionLinks(['deactivate' => 'x']));
	}

	public function test_links_broken_by_another_plugin_are_left_alone(): void {
		$this->loginAs('administrator');

		$this->assertNull($this->page->actionLinks(null));
	}
}
