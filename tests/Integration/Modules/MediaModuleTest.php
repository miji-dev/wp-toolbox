<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Modules;

use Miji\Toolbox\Modules\Media\MediaModule;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\DefaultsOff;
use WP_UnitTestCase;

final class MediaModuleTest extends WP_UnitTestCase {
	private MediaModule $module;
	/** @var list<string> */
	private array $files = [];

	public function set_up(): void {
		parent::set_up();
		$this->module = new MediaModule();
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	public function tear_down(): void {
		foreach ($this->files as $file) {
			@unlink($file);
		}
		parent::tear_down();
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function enable(array $values): void {
		$this->module->register(new Settings([$this->module], ['media' => DefaultsOff::with('media', $values)]));
	}

	/**
	 * Uploads through WordPress' own sideload handler (same checks as the media library).
	 *
	 * @return array<string, mixed>
	 */
	private function upload(string $name, string $content): array {
		$tmp = wp_tempnam($name);
		file_put_contents($tmp, $content);
		$file = ['name' => $name, 'tmp_name' => $tmp, 'type' => '', 'size' => strlen($content), 'error' => 0];
		$result = wp_handle_sideload($file, ['test_form' => false]);
		if (isset($result['file'])) {
			$this->files[] = $result['file'];
		}
		return $result;
	}

	public function test_off_changes_nothing(): void {
		$this->enable([]);

		// WordPress' own result: the case and the plain "o"/"U" stay
		$this->assertSame('Grose-Ubersicht.JPG', sanitize_file_name('Größe Übersicht.JPG'));
		$this->assertSame('Отчёт.pdf', sanitize_file_name('Отчёт.pdf'));
		$this->assertFalse(has_filter('intermediate_image_sizes_advanced'));
	}

	// --- file names -------------------------------------------------------------------------------------------

	public function test_uploaded_file_names_are_cleaned(): void {
		wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
		$this->enable(['clean_filenames' => true]);

		$this->assertSame('groesse-uebersicht-1.jpg', sanitize_file_name('Größe Übersicht (1).JPG'));
		$this->assertSame('strasse.pdf', sanitize_file_name('Straße.pdf'));

		$result = $this->upload('Mein Foto Ä.PNG', (string) file_get_contents(DIR_TESTDATA . '/images/test-image.png'));
		$this->assertSame('mein-foto-ae.png', basename($result['file']));
	}

	public function test_names_without_a_raw_name_are_still_cleaned(): void {
		$this->enable(['clean_filenames' => true]);

		// other plugins apply the filter with only the name, or with an empty raw name
		$this->assertSame('mein-bild.jpg', apply_filters('sanitize_file_name', 'Mein Bild.JPG'));
		$this->assertSame('mein-bild.jpg', apply_filters('sanitize_file_name', 'Mein Bild.JPG', ''));
	}

	public function test_names_changed_by_other_plugins_are_cleaned_too(): void {
		$this->enable(['clean_filenames' => true]);
		// added after the module, so only its priority puts it in front of the cleaning
		add_filter('sanitize_file_name', static fn (string $name): string => 'Büro ' . $name, 19);

		$this->assertSame('buero-bild.jpg', sanitize_file_name('Bild.jpg'));
	}

	public function test_cleaning_keeps_working_after_another_filter_failed(): void {
		$this->enable(['clean_filenames' => true]);
		$failing = static function (): never {
			throw new \RuntimeException('broken plugin');
		};
		// runs after the cleaner, so it first fails inside the cleaner's own run of core's sanitizer
		add_filter('sanitize_file_name', $failing, 21);
		try {
			sanitize_file_name('Größe.jpg');
			$this->fail('no exception');
		} catch (\RuntimeException) {
			remove_filter('sanitize_file_name', $failing, 21);
		}

		$this->assertSame('groesse.jpg', sanitize_file_name('Größe.jpg'));
	}

	public function test_cores_double_extension_guard_is_kept(): void {
		// WordPress renames "shell.php.jpg" so servers that execute any ".php." file don't run it
		$this->enable(['clean_filenames' => true]);

		$this->assertSame('shell.php_.jpg', sanitize_file_name('Shell.php.jpg'));
	}

	public function test_names_in_other_scripts_stay_recognizable(): void {
		if (!class_exists(\Transliterator::class)) {
			$this->markTestSkipped('intl extension not available');
		}
		wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
		$this->enable(['clean_filenames' => true]);

		$this->assertSame('otchet-za-iyun.pdf', sanitize_file_name('Отчёт за июнь.pdf'));
		$this->assertSame('otchet.pdf', apply_filters('sanitize_file_name', 'Отчёт.pdf'));

		$result = $this->upload('Москва.PNG', (string) file_get_contents(DIR_TESTDATA . '/images/test-image.png'));
		$this->assertSame('moskva.png', basename($result['file']));
	}

	public function test_transliteration_does_not_bypass_the_double_extension_guard(): void {
		// next to another script, full-width letters are transliterated too and become a plain "php"
		$this->enable(['clean_filenames' => true]);

		$this->assertSame('otchet.php_.jpg', sanitize_file_name('отчёт.ｐｈｐ.jpg'));
		$this->assertSame('otchet.php_.jpg', apply_filters('sanitize_file_name', 'отчёт.ｐｈｐ.jpg'));
		foreach (['отчёт.ｐｈｐ', 'отчёт.ｐｈｐ.', 'отчёт.ｐｈｐ.jpg '] as $name) {
			$this->assertStringNotContainsString('.php', sanitize_file_name($name));
		}
	}

	public function test_svgs_are_not_allowed_by_this_plugin(): void {
		// SVG uploads are Elementor's job ("Enable Unfiltered File Uploads", sanitized)
		wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
		$this->enable(['clean_filenames' => true]);

		$this->assertArrayNotHasKey('svg', get_allowed_mime_types());
	}

	// --- image sizes -------------------------------------------------------------------------------------------

	public function test_selected_image_sizes_are_not_generated(): void {
		$this->enable(['disable_image_sizes' => ['medium_large', '1536x1536']]);

		$sizes = apply_filters('intermediate_image_sizes_advanced', array_fill_keys(['thumbnail', 'medium', 'medium_large', 'large', '1536x1536'], []), [], 0);

		$this->assertSame(['thumbnail', 'medium', 'large'], array_keys($sizes));
	}

	public function test_size_options_list_the_registered_sizes(): void {
		add_image_size('wptb_hero', 1600, 600, true);
		$options = $this->module->fields()[1]->options();
		remove_image_size('wptb_hero');

		$this->assertArrayHasKey('thumbnail', $options);
		$this->assertArrayHasKey('2048x2048', $options);
		$this->assertStringContainsString('1600 × 600', $options['wptb_hero']);
	}
}
