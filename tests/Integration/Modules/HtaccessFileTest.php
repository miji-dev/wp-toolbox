<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Modules;

use Miji\Toolbox\Modules\Security\HtaccessFile;
use Miji\Toolbox\Modules\Security\SecurityHeaders;
use WP_UnitTestCase;

final class HtaccessFileTest extends WP_UnitTestCase {
	private const EXISTING = "# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\n</IfModule>\n# END WordPress\n\n# BEGIN WP-Optimize Browser Cache\nExpiresActive On\n# END WP-Optimize Browser Cache\n";

	private string $file;

	public function set_up(): void {
		parent::set_up();
		$this->file = (string) wp_tempnam('htaccess');
		file_put_contents($this->file, self::EXISTING);
	}

	public function tear_down(): void {
		@unlink($this->file);
		parent::tear_down();
	}

	private function content(): string {
		return (string) file_get_contents($this->file);
	}

	public function test_rules_set_each_header_once_whatever_way_php_runs(): void {
		$this->assertSame([
			'<IfModule mod_setenvif.c>',
			"\tSetEnvIf Request_URI \"/embed/?$\" WPTB_EMBED",
			"\tSetEnvIf REDIRECT_WPTB_EMBED 1 WPTB_EMBED",
			'</IfModule>',
			'<IfModule mod_headers.c>',
			"\tHeader unset X-Frame-Options",
			"\tHeader always set X-Frame-Options \"SAMEORIGIN\" env=!WPTB_EMBED",
			"\tHeader unset X-Content-Type-Options",
			"\tHeader always set X-Content-Type-Options \"nosniff\"",
			"\tHeader unset Referrer-Policy",
			"\tHeader always set Referrer-Policy \"strict-origin-when-cross-origin\"",
			"\tHeader unset X-Powered-By",
			"\tHeader always unset X-Powered-By",
			'</IfModule>',
		], HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
	}

	public function test_permission_rules_need_no_embed_exception(): void {
		$this->assertSame([
			'<IfModule mod_headers.c>',
			"\tHeader unset Permissions-Policy",
			"\tHeader always set Permissions-Policy \"camera=(), geolocation=(), microphone=()\"",
			'</IfModule>',
		], HtaccessFile::headerRules(new SecurityHeaders(permissions: true)));
	}

	public function test_hsts_rules_only_apply_to_https_directly_or_behind_a_proxy(): void {
		// a copy sent by PHP is only removed where the server sets its own
		$this->assertSame([
			'<IfModule mod_setenvif.c>',
			"\tSetEnvIf X-Forwarded-Proto \"^https$\" WPTB_HTTPS",
			'</IfModule>',
			'<IfModule mod_headers.c>',
			"\tHeader unset Strict-Transport-Security env=HTTPS",
			"\tHeader always set Strict-Transport-Security \"max-age=31536000\" env=HTTPS",
			"\tHeader unset Strict-Transport-Security env=WPTB_HTTPS",
			"\tHeader always set Strict-Transport-Security \"max-age=31536000\" env=WPTB_HTTPS",
			'</IfModule>',
		], HtaccessFile::headerRules(new SecurityHeaders(hsts: true)));
	}

	public function test_all_header_settings_share_the_rules(): void {
		$rules = HtaccessFile::headerRules(new SecurityHeaders(basic: true, permissions: true, hsts: true));

		foreach (['X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy', 'Permissions-Policy'] as $name) {
			$this->assertCount(1, preg_grep("/always set $name /", $rules), $name);
		}
		$this->assertCount(2, preg_grep('/always set Strict-Transport-Security /', $rules));
		$this->assertCount(1, preg_grep('/<IfModule mod_setenvif/', $rules));
		$this->assertCount(1, preg_grep('/<IfModule mod_headers/', $rules));
		$this->assertCount(3, preg_grep('/SetEnvIf /', $rules));
	}

	public function test_no_headers_need_no_rules(): void {
		$this->assertSame([], HtaccessFile::headerRules(new SecurityHeaders()));
	}

	public function test_version_file_rules_answer_404_for_the_files_in_the_wordpress_folder_only(): void {
		// mod_rewrite, not "Require all denied": WordPress' permalinks already need the override rewrite rules use,
		// while access rules need AuthConfig, which a host may not allow (every request would then fail with 500)
		$this->assertSame([
			'<IfModule mod_rewrite.c>',
			"\tRewriteEngine On",
			"\tRewriteRule ^(readme\\.html|liesmich\\.html|license\\.txt)$ - [NC,R=404,L]",
			'</IfModule>',
		], HtaccessFile::versionFileRules());
	}

	public function test_several_rule_sets_share_one_block(): void {
		(new HtaccessFile($this->file, apache: true))->sync([...HtaccessFile::headerRules(new SecurityHeaders(basic: true)), ...HtaccessFile::versionFileRules()]);

		$this->assertSame(1, substr_count($this->content(), '# BEGIN wp-toolbox'));
		$this->assertStringContainsString("</IfModule>\n<IfModule mod_rewrite.c>\n", $this->content());
	}

	public function test_a_changed_rule_set_rewrites_the_block_in_place(): void {
		$file = new HtaccessFile($this->file, apache: true);
		$file->sync([...HtaccessFile::headerRules(new SecurityHeaders(basic: true)), ...HtaccessFile::versionFileRules()]);

		$file->sync(HtaccessFile::versionFileRules());

		$this->assertSame(1, substr_count($this->content(), '# BEGIN wp-toolbox'));
		$this->assertStringNotContainsString('Header', $this->content());
		$this->assertStringContainsString('RewriteRule ^(readme', $this->content());
		$this->assertStringStartsWith(self::EXISTING, $this->content());
	}

	public function test_block_is_added_next_to_other_blocks_which_stay_untouched(): void {
		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$this->assertStringStartsWith(self::EXISTING, $this->content());
		$this->assertStringContainsString("# BEGIN wp-toolbox\n", $this->content());
		$this->assertStringContainsString("Header always set X-Frame-Options \"SAMEORIGIN\" env=!WPTB_EMBED\n", $this->content());
		$this->assertStringEndsWith("# END wp-toolbox\n", $this->content());
	}

	public function test_syncing_again_changes_nothing(): void {
		$file = new HtaccessFile($this->file, apache: true);
		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		$first = $this->content();
		touch($this->file, time() - 60);
		clearstatcache();
		$mtime = filemtime($this->file);

		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$this->assertSame($first, $this->content());
		clearstatcache();
		$this->assertSame($mtime, filemtime($this->file), 'not rewritten on every admin page');
	}

	public function test_removing_restores_the_original_file(): void {
		$file = new HtaccessFile($this->file, apache: true);
		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$file->sync([]);

		$this->assertSame(self::EXISTING, $this->content());
	}

	public function test_remove_also_works_without_apache_detection(): void {
		// deactivation and uninstall clean up regardless of the server
		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		(new HtaccessFile($this->file, apache: false))->remove();

		$this->assertSame(self::EXISTING, $this->content());
	}

	public function test_nothing_is_written_on_servers_without_htaccess(): void {
		(new HtaccessFile($this->file, apache: false))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$this->assertSame(self::EXISTING, $this->content());
	}

	public function test_a_missing_file_is_created_only_when_needed(): void {
		unlink($this->file);

		(new HtaccessFile($this->file, apache: true))->sync([]);
		$this->assertFileDoesNotExist($this->file);

		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		$this->assertStringContainsString('# BEGIN wp-toolbox', $this->content());
		clearstatcache();
		$this->assertSame(0644, fileperms($this->file) & 0777, 'readable for the web server');
	}

	public function test_a_read_only_file_is_left_alone_without_errors(): void {
		chmod($this->file, 0444);
		try {
			(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
			$this->assertSame(self::EXISTING, $this->content());

			(new HtaccessFile($this->file, apache: true))->remove();
			$this->assertSame(self::EXISTING, $this->content());
		} finally {
			chmod($this->file, 0644);
		}
	}

	public function test_windows_line_endings_are_no_reason_to_rewrite(): void {
		$file = new HtaccessFile($this->file, apache: true);
		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		file_put_contents($this->file, str_replace("\n", "\r\n", $this->content()));
		$before = $this->content();

		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$this->assertSame($before, $this->content());
	}

	public function test_the_site_language_does_not_matter(): void {
		// WordPress' own marker comments are translated; a language switch would rewrite the file
		$file = new HtaccessFile($this->file, apache: true);
		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		$before = $this->content();
		switch_to_locale('de_DE');

		$file->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		restore_previous_locale();
		$this->assertSame($before, $this->content());
		$this->assertStringContainsString('# Added by the wp toolbox plugin', $before);
	}

	public function test_the_file_is_replaced_in_one_step_with_its_permissions(): void {
		// written next to it and renamed: Apache never reads a half-written .htaccess
		chmod($this->file, 0605);

		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		clearstatcache();
		$this->assertSame('0605', substr(sprintf('%o', fileperms($this->file)), -4));
		$this->assertSame([basename($this->file)], array_values(array_filter(scandir(dirname($this->file)) ?: [], fn (string $f): bool => str_starts_with($f, basename($this->file)))), 'no temporary file left behind');
	}

	private static function block(string ...$rules): string {
		return implode("\n", ['# BEGIN wp-toolbox', '# Added by the wp toolbox plugin (Settings → Toolbox → Security). Changes here are overwritten.', ...$rules, '# END wp-toolbox']) . "\n";
	}

	/**
	 * @testWith ["", ""]
	 *           ["# before\n\n", "# after\n"]
	 *           ["", "# after\n"]
	 */
	public function test_rewriting_the_block_keeps_every_other_byte(string $before, string $after): void {
		file_put_contents($this->file, $before . self::block('old') . $after);

		(new HtaccessFile($this->file, apache: true))->sync(['new']);

		$this->assertSame($before . self::block('new') . $after, $this->content());
	}

	public function test_removing_from_a_file_without_the_block_does_not_touch_it(): void {
		touch($this->file, time() - 60);
		clearstatcache();
		$mtime = filemtime($this->file);

		(new HtaccessFile($this->file, apache: true))->remove();

		clearstatcache();
		$this->assertSame($mtime, filemtime($this->file));
	}

	public function test_an_unreadable_file_is_never_overwritten(): void {
		// writable but not readable: treating it as empty would wipe WordPress' and other plugins' rules
		chmod($this->file, 0200);
		try {
			(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
			(new HtaccessFile($this->file, apache: true))->remove();
		} finally {
			chmod($this->file, 0644);
		}

		$this->assertSame(self::EXISTING, $this->content());
	}

	public function test_a_symlinked_file_stays_a_link(): void {
		$link = $this->file . '-link';
		symlink($this->file, $link);
		try {
			(new HtaccessFile($link, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

			clearstatcache();
			$this->assertTrue(is_link($link));
			$this->assertStringContainsString('# BEGIN wp-toolbox', $this->content());
		} finally {
			unlink($link);
		}
	}

	public function test_a_failed_swap_leaves_no_temporary_file(): void {
		// a directory where the file should be: the temporary file is written, renaming it fails
		unlink($this->file);
		mkdir($this->file);
		$temporary = [];
		add_filter('wp_delete_file', static function (string $path) use (&$temporary): string {
			$temporary[] = $path;
			return $path;
		});
		set_error_handler(static fn (): bool => true, E_WARNING);
		try {
			(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
			(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		} finally {
			restore_error_handler();
			rmdir($this->file);
		}

		$this->assertCount(2, $temporary);
		$this->assertNotSame($temporary[0], $temporary[1], 'simultaneous requests must not share one');
		foreach ($temporary as $path) {
			$this->assertSame(dirname($this->file), dirname($path));
			$this->assertStringStartsWith('.htaccess.wptb-', basename($path), 'never served by Apache');
			$this->assertFileDoesNotExist($path);
		}
	}

	public function test_by_default_the_file_in_the_site_root_is_written_where_wordpress_detects_apache(): void {
		global $is_apache;
		$server = $_SERVER['SCRIPT_FILENAME'];
		$detected = $is_apache;
		$root = $this->file . '-site';
		mkdir($root . '/wp/wp-admin', 0777, true);
		// WordPress in its own folder: the site root is above it
		update_option('siteurl', get_option('home') . '/wp');
		$_SERVER['SCRIPT_FILENAME'] = $root . '/wp/wp-admin/options.php';
		try {
			$is_apache = null;
			(new HtaccessFile())->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
			$this->assertFileDoesNotExist($root . '/.htaccess');

			$is_apache = true;
			(new HtaccessFile())->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
			$this->assertStringContainsString('# BEGIN wp-toolbox', (string) file_get_contents($root . '/.htaccess'));
		} finally {
			$is_apache = $detected;
			$_SERVER['SCRIPT_FILENAME'] = $server;
			@unlink($root . '/.htaccess');
			rmdir($root . '/wp/wp-admin');
			rmdir($root . '/wp');
			rmdir($root);
		}
	}
}
