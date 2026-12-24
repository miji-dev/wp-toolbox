<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Support;

use Miji\Toolbox\Support\HiddenBlocks;
use WP_UnitTestCase;

final class HiddenBlocksTest extends WP_UnitTestCase {
	private const HANDLE = 'wptb-test-hidden';

	private mixed $scripts;

	public function set_up(): void {
		parent::set_up();
		$this->scripts = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = null;
		// the visible one first: the hidden names must still be a JSON list
		register_block_type('wptb-test/visible');
		register_block_type('wptb-test/hidden');
	}

	public function tear_down(): void {
		unregister_block_type('wptb-test/visible');
		unregister_block_type('wptb-test/hidden');
		$GLOBALS['wp_scripts'] = $this->scripts;
		parent::tear_down();
	}

	public function test_the_editor_unregisters_exactly_the_hidden_blocks_once_wordpress_has_them(): void {
		(new HiddenBlocks(self::HANDLE, static fn (string $name): bool => $name === 'wptb-test/hidden'))->register();

		do_action('enqueue_block_editor_assets');
		$this->assertTrue(wp_script_is(self::HANDLE));
		$html = get_echo(static fn () => wp_scripts()->do_items([self::HANDLE]));

		$this->assertStringContainsString('["wptb-test\\/hidden"].forEach', $html);
		$this->assertContains('wp-blocks', wp_scripts()->done, 'loaded before the inline script');
		$this->assertContains('wp-dom-ready', wp_scripts()->done);
		$this->assertStringNotContainsString('id="' . self::HANDLE . '-js"', $html, 'only inline code, no file');
	}
}
