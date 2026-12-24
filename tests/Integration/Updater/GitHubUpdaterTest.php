<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Updater;

use Miji\Toolbox\Tests\Unit\Updater\ReleaseTest;
use Miji\Toolbox\Updater\GitHubUpdater;
use WP_UnitTestCase;

final class GitHubUpdaterTest extends WP_UnitTestCase {
	private const FILE = 'wp-toolbox/wp-toolbox.php';

	/** @var list<string> */
	private array $requested = [];

	/** @var array{0:int,1:string}|\WP_Error */
	private $response;

	private GitHubUpdater $updater;

	public function set_up(): void {
		parent::set_up();
		$this->requested = [];
		$this->response = [200, (string) wp_json_encode(ReleaseTest::apiRelease())];

		add_filter('pre_http_request', function ($pre, $args, $url) {
			if (!str_starts_with($url, 'https://api.github.com/')) {
				return $pre;
			}
			$this->requested[] = $url;
			if ($this->response instanceof \WP_Error) {
				return $this->response;
			}
			return ['headers' => [], 'body' => $this->response[1], 'response' => ['code' => $this->response[0], 'message' => ''], 'cookies' => [], 'filename' => null];
		}, 10, 3);

		$this->updater = new GitHubUpdater(self::FILE, 'miji-dev/wp-toolbox');
		$this->updater->register();
	}

	private function check(string $file = self::FILE): mixed {
		return apply_filters('update_plugins_github.com', false, ['Version' => '4.0.0', 'UpdateURI' => 'https://github.com/miji-dev/wp-toolbox'], $file, []);
	}

	public function test_reports_the_latest_release_for_this_plugin(): void {
		$update = $this->check();

		$this->assertIsArray($update);
		$this->assertSame('4.1.0', $update['version']);
		$this->assertSame('wp-toolbox', $update['slug']);
		$this->assertSame('https://github.com/miji-dev/wp-toolbox/releases/download/v4.1.0/wp-toolbox.zip', $update['package']);
		$this->assertSame('https://github.com/miji-dev/wp-toolbox/releases/tag/v4.1.0', $update['url']);
		$this->assertSame(['https://api.github.com/repos/miji-dev/wp-toolbox/releases/latest'], $this->requested);
	}

	public function test_leaves_other_plugins_alone(): void {
		$this->assertFalse($this->check('other/other.php'));
		$this->assertSame([], $this->requested);
	}

	public function test_keeps_a_previous_filter_result_for_other_plugins(): void {
		$other = ['version' => '9.9'];
		$this->assertSame($other, apply_filters('update_plugins_github.com', $other, [], 'other/other.php', []));
	}

	public function test_caches_the_result(): void {
		$this->check();
		$this->check();

		$this->assertCount(1, $this->requested);
	}

	public function test_failures_are_cached_too_and_report_no_update(): void {
		$this->response = [403, '{"message":"API rate limit exceeded"}'];

		$this->assertFalse($this->check());
		$this->assertFalse($this->check());
		$this->assertCount(1, $this->requested, 'a failing GitHub API is not hammered on every check');
	}

	public function test_network_errors_report_no_update(): void {
		$this->response = new \WP_Error('http_request_failed', 'timeout');

		$this->assertFalse($this->check());
	}

	public function test_invalid_json_reports_no_update(): void {
		$this->response = [200, '<html>not json'];

		$this->assertFalse($this->check());
	}

	public function test_beta_channel_uses_the_newest_release_including_prereleases(): void {
		$updater = new GitHubUpdater(self::FILE, 'miji-dev/wp-toolbox', beta: true);
		$this->response = [200, (string) wp_json_encode([
			ReleaseTest::apiRelease(['tag_name' => 'v4.2.0-beta.1', 'prerelease' => true, 'assets' => [['name' => 'wp-toolbox.zip', 'browser_download_url' => 'https://github.com/miji-dev/wp-toolbox/releases/download/v4.2.0-beta.1/wp-toolbox.zip']]]),
			ReleaseTest::apiRelease(),
		])];

		$update = $updater->check(false, ['Version' => '4.0.0'], self::FILE);

		$this->assertSame('4.2.0-beta.1', $update['version']);
		$this->assertSame(['https://api.github.com/repos/miji-dev/wp-toolbox/releases?per_page=10'], $this->requested);
	}

	public function test_wordpress_offers_the_update(): void {
		$data = ReleaseTest::apiRelease();
		$data['assets'][1]['digest'] = 'sha256:' . str_repeat('0a', 32);
		$this->response = [200, (string) wp_json_encode($data)];
		$plugins = ['wp-toolbox/wp-toolbox.php' => ['Name' => 'wp toolbox', 'Version' => '4.0.0', 'UpdateURI' => 'https://github.com/miji-dev/wp-toolbox']];
		wp_cache_set('plugins', ['' => $plugins], 'plugins');
		delete_site_transient('update_plugins');
		// plugins with an Update URI are left out of the wordpress.org request; answer it offline with "nothing"
		add_filter('pre_http_request', static fn ($pre, $args, $url) => str_contains($url, 'api.wordpress.org')
			? ['headers' => [], 'body' => '{"plugins":[],"translations":[],"no_update":[]}', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]
			: $pre, 10, 3);

		wp_update_plugins();

		$transient = get_site_transient('update_plugins');
		$this->assertArrayHasKey(self::FILE, $transient->response);
		$this->assertSame('4.1.0', $transient->response[self::FILE]->new_version);
		$this->assertSame('https://github.com/miji-dev/wp-toolbox/releases/download/v4.1.0/wp-toolbox.zip', $transient->response[self::FILE]->package);
		$this->assertSame(str_repeat('0a', 32), $transient->response[self::FILE]->sha256, 'WordPress keeps the checksum for the download');
	}

	public function test_details_popup_shows_the_release_notes_escaped(): void {
		$this->response = [200, (string) wp_json_encode(ReleaseTest::apiRelease(['body' => "## New\n- <script>alert(1)</script> safe"]))];

		$info = apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'wp-toolbox']);

		$this->assertSame('4.1.0', $info->version);
		$this->assertStringNotContainsString('<script>', $info->sections['changelog']);
		$this->assertStringContainsString('&lt;script&gt;', $info->sections['changelog']);
		$this->assertFalse(apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'akismet']));
	}

	public function test_requirements_from_the_release_notes_are_passed_to_wordpress(): void {
		$this->response = [200, (string) wp_json_encode(ReleaseTest::apiRelease(['body' => "Requires PHP: 8.4\nRequires at least: 7.2"]))];

		$update = $this->check();

		$this->assertSame('8.4', $update['requires_php']);
		$this->assertSame('7.2', $update['requires']);
	}

	public function test_details_popup_describes_the_release(): void {
		$this->response = [200, (string) wp_json_encode(ReleaseTest::apiRelease(['body' => "Requires PHP: 8.4\nRequires at least: 7.2"]))];

		$info = apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'wp-toolbox']);

		$this->assertSame('wp toolbox', $info->name);
		$this->assertSame('wp-toolbox', $info->slug);
		$this->assertSame('https://github.com/miji-dev/wp-toolbox', $info->homepage);
		$this->assertSame('8.4', $info->requires_php);
		$this->assertSame('7.2', $info->requires);
		$this->assertSame('2026-10-01T12:00:00Z', $info->last_updated);
		$this->assertSame(self::PACKAGE, $info->download_link);
	}

	public function test_other_plugin_api_requests_are_left_alone(): void {
		$this->assertFalse(apply_filters('plugins_api', false, 'query_plugins', (object) ['slug' => 'wp-toolbox']));
		$this->assertFalse(apply_filters('plugins_api', false, 'plugin_information', ['slug' => 'wp-toolbox']));
		$this->assertSame([], $this->requested);
	}

	public function test_an_error_status_is_not_trusted_even_with_release_data(): void {
		$this->response = [500, (string) wp_json_encode(ReleaseTest::apiRelease())];

		$this->assertFalse($this->check());
	}

	public function test_asks_github_for_its_json_format(): void {
		$headers = [];
		add_filter('pre_http_request', static function ($pre, $args) use (&$headers) {
			$headers = $args['headers'];
			return $pre;
		}, 20, 2);

		$this->check();

		$this->assertSame('application/vnd.github+json', $headers['Accept'] ?? null);
	}

	public function test_asks_github_again_after_an_update_was_installed(): void {
		// core's own reactions to this action would contact wordpress.org
		remove_all_actions('upgrader_process_complete');
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$this->updater->register();
		$this->check();

		do_action('upgrader_process_complete', new \WP_Upgrader(), []);
		$this->check();

		$this->assertCount(2, $this->requested);
	}

	public function test_the_beta_channel_does_not_reuse_the_stable_result(): void {
		$this->check();
		$this->response = [200, (string) wp_json_encode([ReleaseTest::apiRelease()])];

		(new GitHubUpdater(self::FILE, 'miji-dev/wp-toolbox', beta: true))->check(false, [], self::FILE);

		$this->assertCount(2, $this->requested);
	}

	private const PACKAGE = 'https://github.com/miji-dev/wp-toolbox/releases/download/v4.1.0/wp-toolbox.zip';

	/** @var list<string> files the faked download was written to */
	private array $downloaded = [];

	/**
	 * Offers an update as WordPress stores it and answers the download with $content.
	 */
	private function offerDownload(string $content, ?string $sha256, int $status = 200): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$offer = (object) array_filter(['slug' => 'wp-toolbox', 'new_version' => '4.1.0', 'package' => self::PACKAGE, 'sha256' => $sha256]);
		set_site_transient('update_plugins', (object) ['response' => [self::FILE => $offer]]);
		$this->downloaded = [];
		add_filter('pre_http_request', function ($pre, $args, $url) use ($content, $status) {
			if ($url !== self::PACKAGE) {
				return $pre;
			}
			file_put_contents($args['filename'], $content);
			$this->downloaded[] = $args['filename'];
			return ['headers' => [], 'body' => '', 'response' => ['code' => $status, 'message' => 'x'], 'cookies' => [], 'filename' => $args['filename']];
		}, 10, 3);
	}

	private function download(string $package = self::PACKAGE): mixed {
		$upgrader = new \WP_Upgrader(new \Automatic_Upgrader_Skin());
		$upgrader->init();
		return $upgrader->download_package($package);
	}

	public function test_the_offered_update_carries_the_checksum(): void {
		$data = ReleaseTest::apiRelease();
		$data['assets'][1]['digest'] = 'sha256:' . str_repeat('0a', 32);
		$this->response = [200, (string) wp_json_encode($data)];

		$this->assertSame(str_repeat('0a', 32), $this->check()['sha256']);
	}

	public function test_no_checksum_is_offered_when_github_names_none(): void {
		$this->assertArrayNotHasKey('sha256', $this->check());
	}

	public function test_a_package_with_the_right_checksum_is_installed(): void {
		$this->offerDownload('the zip', hash('sha256', 'the zip'));

		$file = $this->download();

		$this->assertIsString($file);
		$this->assertStringEqualsFile($file, 'the zip');
		$this->assertCount(1, $this->downloaded);
		wp_delete_file($file);
	}

	public function test_a_package_with_a_wrong_checksum_is_refused_and_deleted(): void {
		$this->offerDownload('tampered', hash('sha256', 'the zip'));

		$result = $this->download();

		$this->assertWPError($result);
		$this->assertSame('wptb_checksum_mismatch', $result->get_error_code());
		$this->assertCount(1, $this->downloaded);
		$this->assertFileDoesNotExist($this->downloaded[0]);
	}

	public function test_a_failed_download_reports_an_error(): void {
		$this->offerDownload('not found', hash('sha256', 'the zip'), 404);

		$result = $this->download();

		$this->assertWPError($result);
		$this->assertSame('download_failed', $result->get_error_code());
	}

	public function test_the_download_is_announced_on_the_update_screen(): void {
		$this->offerDownload('the zip', hash('sha256', 'the zip'));
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin = new \Automatic_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader($skin);
		$upgrader->init();
		$upgrader->upgrade_strings();

		$file = $upgrader->download_package(self::PACKAGE);

		$this->assertStringContainsString(self::PACKAGE, implode("\n", $skin->get_upgrade_messages()));
		wp_delete_file($file);
	}

	public function test_unexpected_arguments_from_other_code_are_passed_on(): void {
		$this->offerDownload('the zip', hash('sha256', 'the zip'));

		$this->assertFalse(apply_filters('upgrader_pre_download', false, null, new \WP_Upgrader(), []));
		$this->assertFalse(apply_filters('upgrader_pre_download', false, self::PACKAGE, null, []));
		set_site_transient('update_plugins', new \stdClass());
		$this->assertFalse(apply_filters('upgrader_pre_download', false, self::PACKAGE, new \WP_Upgrader(), []));
		$this->assertSame([], $this->downloaded);
	}

	public function test_without_a_checksum_wordpress_downloads_as_usual(): void {
		$this->offerDownload('the zip', null);

		$this->assertFalse(apply_filters('upgrader_pre_download', false, self::PACKAGE, new \WP_Upgrader(), []));
	}

	public function test_other_downloads_are_left_alone(): void {
		$this->offerDownload('the zip', hash('sha256', 'the zip'));
		$upgrader = new \WP_Upgrader();

		$this->assertFalse(apply_filters('upgrader_pre_download', false, 'https://downloads.wordpress.org/plugin/x.zip', $upgrader, []));
		$this->assertSame('/tmp/own.zip', apply_filters('upgrader_pre_download', '/tmp/own.zip', self::PACKAGE, $upgrader, []), 'another plugin already delivered the file');
		delete_site_transient('update_plugins');
		$this->assertFalse(apply_filters('upgrader_pre_download', false, self::PACKAGE, $upgrader, []));
		$this->assertSame([], $this->downloaded);
	}

	public function test_github_is_not_waited_for_longer_than_ten_seconds(): void {
		$timeout = null;
		add_filter('pre_http_request', static function (mixed $pre, array $args) use (&$timeout): mixed {
			$timeout = $args['timeout'];
			return $pre;
		}, 11, 2);

		$this->check();

		$this->assertSame(10, $timeout);
	}

	public function test_the_details_of_this_plugin_win_over_an_earlier_answer(): void {
		// e.g. a plugin that answers for every slug; registered after the updater, so only the priority puts it first
		add_filter('plugins_api', static fn (): object => (object) ['name' => 'someone else'], 19);

		$info = apply_filters('plugins_api', false, 'plugin_information', (object) ['slug' => 'wp-toolbox']);

		$this->assertSame('wp toolbox', $info->name);
	}
}
