<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Support;

use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Support\PageCache;
use RuntimeException;
use WP_UnitTestCase;

final class PageCacheTest extends WP_UnitTestCase {
	/** @var list<string> */
	private array $flushed = [];

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once dirname(__DIR__, 2) . '/fixtures/page-cache-functions.php';
	}

	public function set_up(): void {
		parent::set_up();
		// the plugin itself is loaded by the bootstrap and listens too
		remove_all_actions('add_option_' . Settings::OPTION);
		remove_all_actions('update_option_' . Settings::OPTION);
		$this->flushed = [];
		add_action('wptb_test_flushed', function (string $name): void {
			$this->flushed[] = $name;
		});
	}

	public function test_page_cache_is_emptied_when_the_settings_change(): void {
		(new PageCache(['wpo_cache_flush']))->register();

		update_option(Settings::OPTION, ['comments' => ['disable' => true]]);
		$this->assertCount(1, $this->flushed, 'first save');

		update_option(Settings::OPTION, ['comments' => ['disable' => false]]);
		$this->assertCount(2, $this->flushed, 'changed');

		update_option(Settings::OPTION, ['comments' => ['disable' => false]]);
		$this->assertCount(2, $this->flushed, 'unchanged: WordPress doesn\'t save, nothing to flush');
	}

	public function test_calls_the_function_of_every_supported_plugin(): void {
		(new PageCache())->flush();

		$this->assertEqualsCanonicalizing([
			'wpo_cache_flush',
			'rocket_clean_domain',
			'w3tc_flush_posts',
			'wp_cache_clear_cache',
			'wpfc_clear_all_cache',
			'sg_cachepress_purge_cache',
		], $this->flushed);
	}

	/**
	 * @dataProvider hooks
	 */
	public function test_fires_the_hook_of_plugins_without_a_function(string $hook): void {
		$arguments = [];
		add_action($hook, static function (mixed ...$args) use (&$arguments): void {
			$arguments[] = $args;
		});

		(new PageCache([]))->flush();

		// WordPress passes '' when there is no argument: no post ID or site, so everything is emptied
		$this->assertSame([['']], $arguments);
	}

	public static function hooks(): array {
		return [
			'LiteSpeed Cache' => ['litespeed_purge_all'],
			'Cache Enabler' => ['cache_enabler_clear_complete_cache'],
			'Breeze' => ['breeze_clear_all_cache'],
			'Hummingbird' => ['wphb_clear_page_cache'],
		];
	}

	public function test_missing_plugins_are_skipped(): void {
		(new PageCache(['wptb_no_such_function', 'wpo_cache_flush']))->flush();

		$this->assertSame(['wpo_cache_flush'], $this->flushed);
	}

	public function test_a_failing_cache_plugin_stops_neither_saving_nor_the_others(): void {
		$warnings = [];
		$fail = static function (): never {
			throw new RuntimeException('disk full');
		};
		add_action('wptb_test_flushed', $fail);
		add_action('litespeed_purge_all', $fail);
		$last = did_action('wphb_clear_page_cache');
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- to read the warnings
		set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return true;
		}, E_USER_WARNING);
		try {
			(new PageCache(['wpo_cache_flush', 'w3tc_flush_posts']))->register();
			update_option(Settings::OPTION, ['comments' => ['disable' => true]]);
		} finally {
			restore_error_handler();
		}

		$this->assertTrue(get_option(Settings::OPTION)['comments']['disable']);
		$this->assertSame(['wpo_cache_flush', 'w3tc_flush_posts'], $this->flushed);
		$this->assertSame($last + 1, did_action('wphb_clear_page_cache'));
		$this->assertCount(3, $warnings);
		$this->assertStringContainsString('wpo_cache_flush', $warnings[0]);
		$this->assertStringContainsString('disk full', $warnings[0]);
		$this->assertStringContainsString('litespeed_purge_all', $warnings[2]);
	}
}
