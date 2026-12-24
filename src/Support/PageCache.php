<?php

declare(strict_types=1);

namespace Miji\Toolbox\Support;

use Miji\Toolbox\Settings\Settings;
use Throwable;

/**
 * Empties the page cache when the settings change, so visitors don't get pages built with the old settings
 * (e.g. archive pages that were just removed, or pages without the new security headers).
 */
final class PageCache {
	/** Public functions of the cache plugins, for those that have one. */
	private const FUNCTIONS = [
		'wpo_cache_flush', // WP-Optimize
		'rocket_clean_domain', // WP Rocket
		'w3tc_flush_posts', // W3 Total Cache: its page cache only
		'wp_cache_clear_cache', // WP Super Cache
		'wpfc_clear_all_cache', // WP Fastest Cache
		'sg_cachepress_purge_cache', // SiteGround Speed Optimizer
	];

	/** Hooks other cache plugins listen to; without the plugin, firing them does nothing. */
	private const HOOKS = [
		'litespeed_purge_all',
		'cache_enabler_clear_complete_cache',
		'breeze_clear_all_cache',
		'wphb_clear_page_cache', // Hummingbird
	];

	/**
	 * @param list<string> $functions for tests
	 */
	public function __construct(private readonly array $functions = self::FUNCTIONS) {
	}

	public function register(): void {
		add_action('add_option_' . Settings::OPTION, [$this, 'flush']);
		add_action('update_option_' . Settings::OPTION, [$this, 'flush']);
	}

	public function flush(): void {
		foreach ($this->functions as $function) {
			if (function_exists($function)) {
				$this->attempt($function, $function);
			}
		}
		foreach (self::HOOKS as $hook) {
			$this->attempt($hook, static fn () => do_action($hook));
		}
	}

	/**
	 * The settings are already saved: a broken cache plugin must not make that look like a failure.
	 */
	private function attempt(string $name, callable $flush): void {
		try {
			$flush();
		} catch (Throwable $e) {
			wp_trigger_error('', "wp toolbox: emptying the page cache with $name failed: {$e->getMessage()}", E_USER_WARNING);
		}
	}
}
