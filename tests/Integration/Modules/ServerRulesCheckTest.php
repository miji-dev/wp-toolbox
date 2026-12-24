<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Modules;

use Miji\Toolbox\Modules\Security\HtaccessFile;
use Miji\Toolbox\Modules\Security\SecurityHeaders;
use Miji\Toolbox\Modules\Security\SecurityModule;
use Miji\Toolbox\Modules\Security\ServerRulesCheck;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\DefaultsOff;
use WP_UnitTestCase;

final class ServerRulesCheckTest extends WP_UnitTestCase {
	private string $file;

	public function set_up(): void {
		parent::set_up();
		$this->file = (string) wp_tempnam('htaccess');
	}

	public function tear_down(): void {
		if (is_file($this->file)) {
			chmod($this->file, 0644);
			unlink($this->file);
		}
		parent::tear_down();
	}

	private function check(bool $headers = true, bool $files = true, bool $apache = true, string $server = 'Apache/2.4'): ServerRulesCheck {
		return new ServerRulesCheck(new HtaccessFile($this->file, $apache), new SecurityHeaders(basic: $headers), $files, $server);
	}

	public function test_good_when_the_rules_are_in_the_file(): void {
		(new HtaccessFile($this->file, apache: true))->sync([...HtaccessFile::headerRules(new SecurityHeaders(basic: true)), ...HtaccessFile::versionFileRules()]);

		$result = $this->check()->result();

		$this->assertSame('good', $result['status']);
		$this->assertSame('wptb_server_rules', $result['test']);
		$this->assertSame(['label' => 'Security', 'color' => 'blue'], $result['badge']);
		$this->assertSame('', $result['actions']);
		$this->assertSame('The web server applies your security settings', $result['label']);
		$this->assertSame('<p>The rules of the wp toolbox plugin are in the .htaccess file.</p>', $result['description']);
	}

	public function test_an_outdated_block_is_a_problem(): void {
		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));

		$this->assertSame('recommended', $this->check()->result()['status']);
	}

	public function test_missing_rules_on_apache_come_with_the_lines_to_paste(): void {
		$result = $this->check()->result();

		$this->assertSame('recommended', $result['status']);
		$this->assertStringContainsString('.htaccess', $result['description']);
		$this->assertStringNotContainsString('location ~*', $result['description']);
		$this->assertSame(1, preg_match('#<pre><code>(.*)</code></pre>#s', $result['description'], $m));

		// pasted as shown, the check is satisfied
		file_put_contents($this->file, "# other rules\n\n" . html_entity_decode($m[1], ENT_QUOTES) . "\n");
		$this->assertSame('good', $this->check()->result()['status']);
	}

	private const INTRO = '<p>These settings of the wp toolbox plugin are on, but don&#039;t work fully on this server:</p>';
	private const HEADERS_ITEM = '<li><strong>Send security headers</strong>: Pages from a page cache and static files are sent without these headers.</li>';
	private const FILES_ITEM = '<li><strong>Block readme.html and license.txt</strong>: The files can still be opened.</li>';

	public function test_the_description_explains_the_problem_before_the_rules(): void {
		$both = self::INTRO . '<ul>' . self::HEADERS_ITEM . self::FILES_ITEM . '</ul>';

		$apache = $this->check()->result();
		$this->assertSame('Some security settings need rules in the web server', $apache['label']);
		$this->assertStringStartsWith($both . '<p>The plugin could not write its rules to the .htaccess file. Make the file readable and writable for WordPress, or add these lines to it yourself:</p><pre><code># BEGIN wp-toolbox', $apache['description']);

		$this->assertSame(
			$both . '<p>nginx doesn&#039;t read .htaccess files. Ask your host to add these rules to the server configuration. This check can&#039;t see that configuration, so it stays here afterwards; you can then ignore it.</p>'
				. '<pre><code>' . esc_html(implode("\n", ServerRulesCheck::nginxHeaderRules(new SecurityHeaders(basic: true)))) . '</code></pre>'
				. '<pre><code>' . esc_html(implode("\n", ServerRulesCheck::nginxVersionFileRules())) . '</code></pre>',
			$this->check(apache: false, server: 'NGINX/1.27')->result()['description'],
		);

		$this->assertSame(
			$both . '<p>This server doesn&#039;t read .htaccess files. Ask your host to set the headers and block the files in the server configuration.</p>',
			$this->check(apache: false, server: 'Caddy')->result()['description'],
		);
	}

	public function test_an_unreadable_file_is_a_problem(): void {
		(new HtaccessFile($this->file, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		chmod($this->file, 0000);
		if (is_readable($this->file)) {
			$this->markTestSkipped('root can read every file');
		}

		$this->assertSame('recommended', $this->check(files: false)->result()['status']);
	}

	public function test_a_missing_file_is_a_problem(): void {
		unlink($this->file);

		$this->assertSame('recommended', $this->check()->result()['status']);
	}

	public function test_nginx_gets_nginx_rules_even_with_a_leftover_htaccess(): void {
		(new HtaccessFile($this->file, apache: true))->sync([...HtaccessFile::headerRules(new SecurityHeaders(basic: true)), ...HtaccessFile::versionFileRules()]);

		$result = $this->check(apache: false, server: 'nginx/1.27')->result();

		$this->assertSame('recommended', $result['status']);
		$code = html_entity_decode($result['description'], ENT_QUOTES);
		$this->assertStringContainsString('location ~* ^/(readme\.html|liesmich\.html|license\.txt)$ { return 404; }', $code);
		$this->assertStringContainsString('add_header X-Content-Type-Options "nosniff" always;', $code);
		$this->assertStringNotContainsString('RewriteRule', $code);
	}

	public function test_other_servers_get_an_explanation_without_foreign_rules(): void {
		$result = $this->check(apache: false, server: 'Caddy')->result();

		$this->assertSame('recommended', $result['status']);
		$this->assertStringNotContainsString('<pre>', $result['description']);
	}

	public function test_only_settings_that_are_on_are_named(): void {
		$headers = $this->check(files: false, apache: false, server: 'nginx')->result()['description'];
		$files = $this->check(headers: false, apache: false, server: 'nginx')->result()['description'];

		$this->assertStringContainsString('Send security headers', $headers);
		$this->assertStringNotContainsString('readme', $headers);
		$this->assertStringContainsString('Block readme.html and license.txt', $files);
		$this->assertStringNotContainsString('add_header', $files);
		$this->assertStringNotContainsString('Send security headers', $files);
	}

	public function test_nginx_header_rules_send_each_header_once_and_leave_embeds_framable(): void {
		$this->assertSame([
			'# http block',
			'map $request_uri $wptb_frame_options {',
			"\tdefault \"SAMEORIGIN\";",
			"\t\"~/embed/?(\\?|$)\" \"\";",
			'}',
			'',
			'# server block',
			'fastcgi_hide_header X-Frame-Options;',
			'add_header X-Frame-Options $wptb_frame_options always;',
			'fastcgi_hide_header X-Content-Type-Options;',
			'add_header X-Content-Type-Options "nosniff" always;',
			'fastcgi_hide_header Referrer-Policy;',
			'add_header Referrer-Policy "strict-origin-when-cross-origin" always;',
			'fastcgi_hide_header X-Powered-By;',
		], ServerRulesCheck::nginxHeaderRules(new SecurityHeaders(basic: true)));
	}

	public function test_nginx_permission_rules_need_no_http_block(): void {
		$this->assertSame([
			'# server block',
			'fastcgi_hide_header Permissions-Policy;',
			'add_header Permissions-Policy "camera=(), geolocation=(), microphone=()" always;',
		], ServerRulesCheck::nginxHeaderRules(new SecurityHeaders(permissions: true)));
	}

	public function test_nginx_hsts_rules_only_apply_to_https_directly_or_behind_a_proxy(): void {
		$this->assertSame([
			'# http block',
			'map "$https $http_x_forwarded_proto" $wptb_hsts {',
			"\tdefault \"\";",
			"\t\"~^on |^ https$\" \"max-age=31536000\";",
			'}',
			'',
			'# server block',
			'fastcgi_hide_header Strict-Transport-Security;',
			'add_header Strict-Transport-Security $wptb_hsts always;',
		], ServerRulesCheck::nginxHeaderRules(new SecurityHeaders(hsts: true)));
	}

	public function test_nginx_rules_of_all_header_settings_share_the_blocks(): void {
		$rules = ServerRulesCheck::nginxHeaderRules(new SecurityHeaders(basic: true, permissions: true, hsts: true));

		$this->assertCount(1, array_keys($rules, '# http block', true));
		$this->assertCount(1, array_keys($rules, '# server block', true));
		$this->assertCount(2, preg_grep('/^map /', $rules));
		$this->assertCount(5, preg_grep('/^add_header /', $rules));
	}

	public function test_every_header_setting_is_named_on_its_own(): void {
		$effect = '</strong>: Pages from a page cache and static files are sent without these headers.</li>';
		$items = [
			'<li><strong>Send security headers' . $effect => new SecurityHeaders(basic: true),
			'<li><strong>Block camera, microphone and location' . $effect => new SecurityHeaders(permissions: true),
			'<li><strong>Always use HTTPS (HSTS)' . $effect => new SecurityHeaders(hsts: true),
		];
		foreach ($items as $item => $headers) {
			$check = new ServerRulesCheck(new HtaccessFile($this->file, false), $headers, false, 'Caddy');
			$this->assertStringStartsWith(self::INTRO . "<ul>$item</ul>", $check->result()['description']);
		}
		$all = new ServerRulesCheck(new HtaccessFile($this->file, false), new SecurityHeaders(true, true, true), false, 'Caddy');
		$this->assertStringContainsString('<ul>' . implode('', array_keys($items)) . '</ul>', $all->result()['description']);
	}

	public function test_nginx_file_rule_respects_a_site_in_a_subfolder(): void {
		add_filter('home_url', static fn (): string => 'https://example.org/my.blog/');

		$this->assertSame(
			['# server block, before other "location ~" rules', 'location ~* ^/my\.blog/(readme\.html|liesmich\.html|license\.txt)$ { return 404; }'],
			ServerRulesCheck::nginxVersionFileRules(),
		);
	}

	// --- registration ----------------------------------------------------------------------------------

	/**
	 * @param array<string, bool> $values
	 * @return array<string, mixed>
	 */
	private function directTests(array $values, ?string $server): array {
		$before = $_SERVER['SERVER_SOFTWARE'] ?? null;
		$_SERVER['SERVER_SOFTWARE'] = $server;
		if ($server === null) {
			unset($_SERVER['SERVER_SOFTWARE']);
		}
		try {
			$module = new SecurityModule(new HtaccessFile($this->file, apache: true));
			$module->register(new Settings([$module], ['security' => DefaultsOff::with('security', $values)]));
			$filtered = $module->addSiteHealthTest(['direct' => ['core' => ['label' => 'x']], 'async' => []]);
			$this->assertNotFalse(has_filter('site_status_tests', [$module, 'addSiteHealthTest']));
			$this->assertSame([], $filtered['async']);
			return $filtered['direct'];
		} finally {
			if ($before === null) {
				unset($_SERVER['SERVER_SOFTWARE']);
			} else {
				$_SERVER['SERVER_SOFTWARE'] = $before;
			}
		}
	}

	public function test_site_health_runs_the_check_while_a_setting_needs_it(): void {
		foreach (['security_headers', 'block_version_files'] as $key) {
			$tests = $this->directTests([$key => true], 'Apache');

			$this->assertSame(['core', 'wptb_server_rules'], array_keys($tests));
			$this->assertSame('Server rules for the security settings', $tests['wptb_server_rules']['label']);
			$this->assertSame('recommended', $tests['wptb_server_rules']['test']()['status']);

			(new HtaccessFile($this->file, apache: true))->sync($key === 'security_headers' ? HtaccessFile::headerRules(new SecurityHeaders(basic: true)) : HtaccessFile::versionFileRules());
			$this->assertSame('good', $tests['wptb_server_rules']['test']()['status']);
		}
	}

	public function test_off_adds_no_check(): void {
		$this->assertSame(['core'], array_keys($this->directTests([], 'Apache')));
	}

	public function test_no_check_when_the_server_is_unknown_like_on_the_command_line(): void {
		$this->assertSame(['core'], array_keys($this->directTests(['security_headers' => true], '')));
		$this->assertSame(['core'], array_keys($this->directTests(['security_headers' => true], null)));
	}
}
