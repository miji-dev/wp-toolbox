<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Modules;

use Miji\Toolbox\Modules\Security\HtaccessFile;
use Miji\Toolbox\Modules\Security\SecurityHeaders;
use Miji\Toolbox\Modules\Security\SecurityModule;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\DefaultsOff;
use WP_REST_Request;
use WP_REST_Response;
use WP_Sitemaps_Provider;
use WP_UnitTestCase;

final class SecurityModuleTest extends WP_UnitTestCase {
	private SecurityModule $module;
	private string $htaccess;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->htaccess = (string) wp_tempnam('htaccess');
		$this->module = new SecurityModule(new HtaccessFile($this->htaccess, apache: true));
		$this->admin = self::factory()->user->create(['role' => 'administrator']);
	}

	public function tear_down(): void {
		@unlink($this->htaccess);
		parent::tear_down();
	}

	/**
	 * @param array<string, bool> $values
	 */
	private function enable(array $values): void {
		$this->module->register(new Settings([$this->module], ['security' => DefaultsOff::with('security', $values)]));
	}

	public function test_off_changes_nothing(): void {
		$this->enable([]);
		$this->module->syncHtaccessFile();

		$this->assertTrue(apply_filters('xmlrpc_enabled', true));
		$this->assertTrue(user_can($this->admin, 'edit_plugins'));
		$this->assertSame([], apply_filters('wp_headers', []));
		$this->assertStringNotContainsString('wp-toolbox', (string) file_get_contents($this->htaccess));
		$this->assertSame(200, $this->anonymous('GET', '/wp/v2/users')->get_status());
	}

	public function test_new_fields_are_on_by_default(): void {
		$defaults = array_column(array_map(static fn ($f): array => ['key' => $f->key, 'default' => $f->default], $this->module->fields()), 'default', 'key');

		$this->assertTrue($defaults['block_user_enumeration']);
		$this->assertTrue($defaults['block_version_files']);
	}

	// --- user enumeration ------------------------------------------------------------------------------

	private function anonymous(string $method, string $route): WP_REST_Response {
		wp_set_current_user(0);
		return rest_do_request(new WP_REST_Request($method, $route));
	}

	private function publishedAuthor(): int {
		$author = self::factory()->user->create(['role' => 'author', 'user_login' => 'secret-login', 'user_nicename' => 'secret-login']);
		self::factory()->post->create(['post_author' => $author, 'post_status' => 'publish']);
		return $author;
	}

	public function test_off_anonymous_visitors_see_the_authors_like_in_core(): void {
		$author = $this->publishedAuthor();
		$this->enable([]);

		$list = $this->anonymous('GET', '/wp/v2/users');
		$single = $this->anonymous('GET', "/wp/v2/users/$author");

		$this->assertSame(200, $list->get_status());
		$this->assertContains('secret-login', array_column((array) $list->get_data(), 'slug'));
		$this->assertSame(200, $single->get_status());
	}

	public function test_anonymous_visitors_get_no_user_list_and_no_single_user(): void {
		$author = $this->publishedAuthor();
		$this->enable(['block_user_enumeration' => true]);

		foreach (['/wp/v2/users', '/wp/v2/users/', "/wp/v2/users/$author", '/wp/v2/USERS', "/WP/V2/Users/$author"] as $route) {
			$response = $this->anonymous('GET', $route);
			$this->assertSame(401, $response->get_status(), $route);
			$this->assertStringNotContainsString('secret-login', (string) wp_json_encode($response->get_data()), $route);
		}
	}

	public function test_other_routes_stay_open_to_visitors(): void {
		$this->publishedAuthor();
		$this->enable(['block_user_enumeration' => true]);

		$this->assertSame(200, $this->anonymous('GET', '/wp/v2/posts')->get_status());
		$this->assertSame(404, $this->anonymous('GET', '/wp/v2/users-settings')->get_status(), 'a route that merely starts with the same letters is not caught');
	}

	public function test_embedded_authors_of_posts_are_not_shown_to_visitors(): void {
		$this->publishedAuthor();
		$this->enable(['block_user_enumeration' => true]);

		$request = new WP_REST_Request('GET', '/wp/v2/posts');
		wp_set_current_user(0);
		$data = rest_get_server()->response_to_data(rest_do_request($request), true);

		$this->assertStringNotContainsString('secret-login', (string) wp_json_encode($data));
	}

	public function test_logged_in_editors_keep_the_author_list_of_the_block_editor(): void {
		$author = $this->publishedAuthor();
		$this->enable(['block_user_enumeration' => true]);
		// editors may not list_users: the block editor's author dropdown still asks for the authors (core-data uses
		// who=authors, which WP_User_Query reports as deprecated)
		$this->setExpectedDeprecated('WP_User_Query');
		wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

		$request = new WP_REST_Request('GET', '/wp/v2/users');
		$request->set_param('who', 'authors');
		$response = rest_do_request($request);

		$this->assertSame(200, $response->get_status());
		$this->assertContains($author, array_column((array) $response->get_data(), 'id'));
		$this->assertSame(200, rest_do_request(new WP_REST_Request('GET', "/wp/v2/users/$author"))->get_status());
	}

	public function test_oembed_data_names_the_site_instead_of_the_author(): void {
		$this->set_permalink_structure('/%postname%/');
		$post = get_post(self::factory()->post->create(['post_author' => $this->publishedAuthor(), 'post_status' => 'publish']));
		$this->assertNotNull($post);

		$this->enable([]);
		$core = (array) get_oembed_response_data($post, 600);
		$this->assertStringContainsString('secret-login', (string) $core['author_url'], 'core links the author archive');

		$this->enable(['block_user_enumeration' => true]);
		$data = (array) get_oembed_response_data($post, 600);

		$this->assertSame(get_bloginfo('name'), $data['author_name']);
		$this->assertSame(home_url(), $data['author_url']);
	}

	public function test_users_sitemap_is_dropped(): void {
		$provider = $this->createMock(WP_Sitemaps_Provider::class);

		$this->enable([]);
		$this->assertSame($provider, apply_filters('wp_sitemaps_add_provider', $provider, 'users'));

		$this->enable(['block_user_enumeration' => true]);
		$this->assertFalse(apply_filters('wp_sitemaps_add_provider', $provider, 'users'));
		$this->assertSame($provider, apply_filters('wp_sitemaps_add_provider', $provider, 'posts'));
	}

	// --- XML-RPC -------------------------------------------------------------------------------------

	public function test_xmlrpc_is_disabled_completely(): void {
		$this->enable(['disable_xmlrpc' => true]);

		$this->assertFalse(apply_filters('xmlrpc_enabled', true));
		$this->assertSame([], apply_filters('xmlrpc_methods', ['system.multicall' => 'x', 'pingback.ping' => 'y', 'demo.sayHello' => 'z']));
		$this->assertSame(['Content-Type' => 'text/html', 'Vary' => 'Cookie'], apply_filters('wp_headers', ['X-Pingback' => 'x', 'Content-Type' => 'text/html', 'Vary' => 'Cookie']));
		$this->assertSame(1, has_action('init', [$this->module, 'blockXmlrpcRequest']), 'xmlrpc.php requests are answered with 403 right after boot (init 0)');
	}

	public function test_xmlrpc_requests_get_a_plain_403_page(): void {
		// at init the XML-RPC server doesn't exist yet, so WordPress' XML-RPC die handler would print nothing (200)
		$this->enable(['disable_xmlrpc' => true]);

		$this->assertSame('_default_wp_die_handler', apply_filters('wp_die_xmlrpc_handler', '_xmlrpc_wp_die_handler'));
	}

	// --- file editor ------------------------------------------------------------------------------------

	public function test_file_editors_are_removed_for_everyone(): void {
		$this->enable(['disable_file_editor' => true]);

		foreach (['edit_plugins', 'edit_themes', 'edit_files'] as $cap) {
			$this->assertFalse(user_can($this->admin, $cap), $cap);
		}
		$this->assertTrue(user_can($this->admin, 'install_plugins'), 'installing and updating plugins stays possible');
		$this->assertTrue(user_can($this->admin, 'update_themes'));
	}

	// --- headers -------------------------------------------------------------------------------------------

	public function test_security_headers_are_sent_from_php(): void {
		$this->enable(['security_headers' => true]);

		$headers = apply_filters('wp_headers', ['Content-Type' => 'text/html']);

		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
		$this->assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
		$this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
		$this->assertArrayNotHasKey('Content-Security-Policy', $headers, 'never set: it could replace a site\'s real policy');
		$this->assertNotFalse(has_action('send_headers', [$this->module, 'removePoweredByHeader']));
	}

	public function test_our_values_replace_other_values_like_the_server_rules_do(): void {
		$this->enable(['security_headers' => true]);

		$headers = apply_filters('wp_headers', ['X-Frame-Options' => 'ALLOW-FROM x', 'Content-Security-Policy' => "default-src 'self'"]);

		$this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
		$this->assertSame("default-src 'self'", $headers['Content-Security-Policy'], 'other headers are untouched');
	}

	public function test_server_rules_are_written_in_the_admin_and_after_saving(): void {
		$this->enable(['security_headers' => true]);

		$this->module->syncHtaccessFile();
		$this->assertStringContainsString('# BEGIN wp-toolbox', (string) file_get_contents($this->htaccess));

		foreach (['admin_init', 'add_option_' . Settings::OPTION, 'update_option_' . Settings::OPTION] as $hook) {
			$this->assertNotFalse(has_action($hook, [$this->module, 'syncHtaccessFile']), $hook);
		}
	}

	public function test_version_files_are_blocked_by_server_rules(): void {
		$this->enable(['block_version_files' => true]);

		$this->module->syncHtaccessFile();

		$content = (string) file_get_contents($this->htaccess);
		$this->assertStringContainsString('RewriteRule ^(readme\\.html|liesmich\\.html|license\\.txt)$ - [NC,R=404,L]', $content);
		$this->assertStringNotContainsString('Header', $content, 'the security headers stay off');
	}

	public function test_both_rule_sets_share_the_block(): void {
		$this->enable(['security_headers' => true, 'block_version_files' => true]);

		$this->module->syncHtaccessFile();

		$content = (string) file_get_contents($this->htaccess);
		$this->assertStringContainsString('Header always set X-Frame-Options', $content);
		$this->assertStringContainsString('RewriteRule ^(readme', $content);
	}

	public function test_server_rules_are_removed_when_switched_off(): void {
		(new HtaccessFile($this->htaccess, apache: true))->sync(HtaccessFile::headerRules(new SecurityHeaders(basic: true)));
		$this->enable([]);

		$this->module->syncHtaccessFile();

		$this->assertStringNotContainsString('wp-toolbox', (string) file_get_contents($this->htaccess));
	}

	public function test_permissions_policy_is_sent_on_its_own(): void {
		$this->enable(['permissions_policy' => true]);

		// a frame rule of the site itself stays, also in embeds
		$this->go_to(get_post_embed_url(self::factory()->post->create()));
		$this->assertSame(
			['X-Frame-Options' => 'DENY', 'Permissions-Policy' => 'camera=(), geolocation=(), microphone=()'],
			apply_filters('wp_headers', ['X-Frame-Options' => 'DENY', 'Permissions-Policy' => 'camera=*']),
		);
		$this->assertFalse(has_action('send_headers', [$this->module, 'removePoweredByHeader']));

		$this->module->syncHtaccessFile();
		$content = (string) file_get_contents($this->htaccess);
		$this->assertStringContainsString('Header always set Permissions-Policy', $content);
		$this->assertStringNotContainsString('X-Frame-Options', $content);
	}

	/**
	 * @dataProvider hstsSites
	 */
	public function test_hsts_needs_a_site_address_and_a_request_with_https(bool $on, string $home, bool $request, bool $sent, bool $rules): void {
		$before = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = $request ? 'on' : 'off';
		update_option('home', $home);
		try {
			$this->enable(['hsts' => $on]);

			$this->assertSame($sent ? ['Strict-Transport-Security' => 'max-age=31536000'] : [], apply_filters('wp_headers', []));
			$this->module->syncHtaccessFile();
			$this->assertSame($rules, str_contains((string) file_get_contents($this->htaccess), 'Strict-Transport-Security'));
		} finally {
			if ($before === null) {
				unset($_SERVER['HTTPS']);
			} else {
				$_SERVER['HTTPS'] = $before;
			}
		}
	}

	/**
	 * @return array<string, array{bool, string, bool, bool, bool}>
	 */
	public static function hstsSites(): array {
		return [
			'HTTPS site, HTTPS request' => [true, 'https://example.org', true, true, true],
			'off, HTTPS site, HTTPS request' => [false, 'https://example.org', true, false, false],
			'HTTPS site, HTTP request' => [true, 'https://example.org', false, false, true],
			'HTTP site, HTTPS request' => [true, 'http://example.org', true, false, false],
			'HTTP site, HTTP request' => [true, 'http://example.org', false, false, false],
		];
	}

	public function test_hsts_and_permissions_policy_are_off_by_default(): void {
		$settings = new Settings([$this->module], []);

		$this->assertFalse($settings->get('security', 'hsts'));
		$this->assertFalse($settings->get('security', 'permissions_policy'));
	}

	// --- ?author=N -------------------------------------------------------------------------------------

	private function requestAuthorById(string $query, bool $blocked = true): void {
		$this->set_permalink_structure('/%postname%/');
		$this->enable(['block_user_enumeration' => $blocked]);
		$this->go_to(home_url('/' . $query));
		$this->module->blockAuthorLookup();
	}

	public function test_off_looking_up_an_author_by_number_works_like_in_core(): void {
		$author = $this->publishedAuthor();

		$this->requestAuthorById("?author=$author", false);

		$this->assertFalse(has_action('template_redirect', [$this->module, 'blockAuthorLookup']));
	}

	public function test_visitors_cannot_turn_a_user_number_into_a_login_name(): void {
		$author = $this->publishedAuthor();

		$this->requestAuthorById("?author=$author");

		$this->assertTrue(is_404());
		$this->assertSame(0, has_action('template_redirect', [$this->module, 'blockAuthorLookup']), 'before redirect_canonical (10), which redirects to /author/<login>/');
		$this->assertFalse(apply_filters('redirect_canonical', 'https://example.org/author/secret-login/', ''));
	}

	public function test_unknown_user_numbers_get_the_same_answer(): void {
		$this->requestAuthorById('?author=999999');

		$this->assertTrue(is_404());
	}

	public function test_lists_and_feeds_of_user_numbers_are_blocked_too(): void {
		$author = $this->publishedAuthor();

		foreach (["?author=$author,999", "?author=$author&feed=rss2"] as $query) {
			$this->requestAuthorById($query);
			$this->assertTrue(is_404(), $query);
			$this->assertFalse(is_feed(), $query);
		}
	}

	public function test_logged_in_users_may_look_up_an_author_by_number(): void {
		$author = $this->publishedAuthor();
		wp_set_current_user($this->admin);

		$this->requestAuthorById("?author=$author");

		$this->assertTrue(is_author());
	}

	public function test_author_archives_and_other_pages_are_not_affected(): void {
		$this->publishedAuthor();

		$this->requestAuthorById('author/secret-login/');
		$this->assertTrue(is_author());
		$this->assertFalse(is_404());

		$this->requestAuthorById('');
		$this->assertFalse(is_404());
	}

	public function test_author_links_keep_working_with_plain_permalinks(): void {
		// there ?author=N is the regular address of the author archive
		$author = $this->publishedAuthor();
		$this->set_permalink_structure('');
		$this->enable(['block_user_enumeration' => true]);

		$this->go_to(get_author_posts_url($author));
		$this->module->blockAuthorLookup();

		$this->assertTrue(is_author());
	}

	// --- embeds ----------------------------------------------------------------------------------------

	public function test_embeds_of_posts_may_be_framed_by_other_sites(): void {
		$this->enable(['security_headers' => true]);
		$post = self::factory()->post->create();

		$this->go_to(get_post_embed_url($post));
		$embed = apply_filters('wp_headers', []);
		$this->go_to(get_permalink($post));
		$page = apply_filters('wp_headers', []);

		$this->assertArrayNotHasKey('X-Frame-Options', $embed);
		$this->assertSame('nosniff', $embed['X-Content-Type-Options'], 'the other headers stay');
		$this->assertSame('SAMEORIGIN', $page['X-Frame-Options']);
	}
}
