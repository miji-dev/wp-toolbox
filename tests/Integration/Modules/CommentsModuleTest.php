<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Modules;

use Miji\Toolbox\Modules\Comments\CommentsModule;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\RedirectException;
use WP_Admin_Bar;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

final class CommentsModuleTest extends WP_UnitTestCase {
	private CommentsModule $module;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->module = new CommentsModule();
		$this->post = self::factory()->post->create(['comment_status' => 'open', 'ping_status' => 'open']);
	}

	public function tear_down(): void {
		// widgets, post types and their supports are global and not restored by the test case
		register_widget('WP_Widget_Recent_Comments');
		unregister_post_type('wptb_book');
		create_initial_post_types();
		parent::tear_down();
	}

	private function enable(bool $on = true): void {
		$this->module->register(new Settings([$this->module], ['comments' => ['disable' => $on]]));
	}

	// --- off: WordPress behaves as usual --------------------------------------------------------

	public function test_off_changes_nothing(): void {
		$this->enable(false);

		$this->assertTrue(comments_open($this->post));
		$this->assertTrue(pings_open($this->post));
		$this->assertTrue(post_type_supports('post', 'comments'));
		$this->assertArrayHasKey('/wp/v2/comments', rest_get_server()->get_routes());
		$this->assertArrayHasKey('pingback.ping', apply_filters('xmlrpc_methods', ['pingback.ping' => 'x']));
		$this->assertSame('open', get_option('default_comment_status'));
		$this->assertTrue(apply_filters('feed_links_show_comments_feed', true));
	}

	// --- on -------------------------------------------------------------------------------------

	public function test_comments_and_pings_are_closed_on_every_post(): void {
		$this->enable();

		$this->assertFalse(comments_open($this->post));
		$this->assertFalse(pings_open($this->post));
	}

	public function test_no_post_type_supports_comments_or_trackbacks(): void {
		register_post_type('wptb_book', ['public' => true, 'supports' => ['title', 'comments', 'trackbacks']]);
		$this->enable();

		$this->module->removePostTypeSupport();

		foreach (['post', 'page', 'attachment', 'wptb_book'] as $type) {
			$this->assertFalse(post_type_supports($type, 'comments'), $type);
			$this->assertFalse(post_type_supports($type, 'trackbacks'), $type);
		}
		$this->assertSame(PHP_INT_MAX, has_action('init', [$this->module, 'removePostTypeSupport']), 'runs after all post types are registered');
	}

	public function test_existing_comments_are_hidden(): void {
		$comment = self::factory()->comment->create_and_get(['comment_post_ID' => $this->post, 'comment_approved' => '1']);
		$this->enable();

		$this->assertSame(0, get_comments_number($this->post));
		$this->assertSame([], apply_filters('comments_array', [$comment], $this->post));
	}

	public function test_new_comments_are_rejected(): void {
		$this->enable();

		$result = wp_handle_comment_submission([
			'comment_post_ID' => $this->post,
			'comment' => 'Buy cheap pills',
			'author' => 'Spammer',
			'email' => 'spam@example.com',
		]);

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertSame('comment_closed', $result->get_error_code());
	}

	public function test_new_posts_are_created_with_comments_closed(): void {
		$this->enable();

		$this->assertSame('closed', get_option('default_comment_status'));
		$this->assertSame('closed', get_option('default_ping_status'));
		$this->assertSame('0', get_option('default_pingback_flag'));
		$this->assertSame('closed', get_post(self::factory()->post->create())->comment_status);
	}

	public function test_comment_rest_routes_are_gone(): void {
		$this->enable();

		$routes = rest_get_server()->get_routes();
		$this->assertArrayNotHasKey('/wp/v2/comments', $routes);
		$this->assertArrayNotHasKey('/wp/v2/comments/(?P<id>[\d]+)', $routes);
		$this->assertArrayHasKey('/wp/v2/posts', $routes);

		wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
		$this->assertSame(404, rest_do_request(new WP_REST_Request('GET', '/wp/v2/comments'))->get_status());
		$request = new WP_REST_Request('POST', '/wp/v2/comments');
		$request->set_body_params(['post' => $this->post, 'content' => 'x']);
		$this->assertSame(404, rest_do_request($request)->get_status());
	}

	public function test_xmlrpc_comment_and_pingback_methods_are_gone(): void {
		$this->enable();

		$methods = apply_filters('xmlrpc_methods', array_fill_keys([
			'pingback.ping', 'pingback.extensions.getPingbacks', 'wp.getComments', 'wp.getComment', 'wp.newComment',
			'wp.editComment', 'wp.deleteComment', 'wp.getCommentCount', 'wp.getCommentStatusList', 'wp.getPosts',
		], 'callback'));

		$this->assertSame(['wp.getPosts'], array_keys($methods));
	}

	public function test_pingback_header_is_removed(): void {
		$this->enable();

		$this->assertSame(['Content-Type' => 'text/html', 'Cache-Control' => 'no-cache'], apply_filters('wp_headers', ['X-Pingback' => 'https://example.org/xmlrpc.php', 'Content-Type' => 'text/html', 'Cache-Control' => 'no-cache']));
	}

	public function test_no_pings_are_sent(): void {
		$this->enable();

		$links = ['https://example.org/own-post/', 'https://other.example/post/'];
		$pung = [];
		do_action_ref_array('pre_ping', [&$links, &$pung, $this->post]);

		$this->assertSame([], $links, 'no pingbacks, not even self-pings');
		$this->assertSame([], apply_filters('get_to_ping', ['https://other.example/trackback/']), 'no trackbacks');
	}

	public function test_comment_feeds_are_404(): void {
		remove_all_actions('template_redirect');
		$this->enable();

		$this->go_to(home_url('/?feed=comments-rss2'));
		$this->assertTrue(is_comment_feed());
		do_action('template_redirect');
		$this->assertTrue(is_404());
		$this->assertFalse(is_feed(), 'otherwise WordPress would still render the feed');

		$this->go_to(get_post_comments_feed_link($this->post));
		$this->module->blockCommentFeeds();
		$this->assertTrue(is_404(), 'per-post comment feed');
	}

	public function test_the_regular_feed_keeps_working(): void {
		$this->enable();

		$this->go_to(home_url('/?feed=rss2'));
		$this->module->blockCommentFeeds();

		$this->assertTrue(is_feed());
		$this->assertFalse(is_404());
	}

	public function test_comment_feed_links_are_not_advertised(): void {
		$this->enable();

		$this->assertFalse(apply_filters('feed_links_show_comments_feed', true));
		$this->assertFalse(apply_filters('feed_links_extra_show_post_comments_feed', true));
	}

	public function test_comment_admin_pages_are_removed_from_the_menu(): void {
		global $menu, $submenu;
		$menu = [[__('Comments'), 'edit_posts', 'edit-comments.php'], [__('Posts'), 'edit_posts', 'edit.php']];
		$submenu = ['options-general.php' => [[__('General'), 'manage_options', 'options-general.php'], [__('Discussion'), 'manage_options', 'options-discussion.php']]];
		remove_all_actions('admin_menu');
		$this->enable();

		do_action('admin_menu');

		$this->assertSame(['edit.php'], array_column(array_values($menu), 2));
		$this->assertSame(['options-general.php'], array_column(array_values($submenu['options-general.php']), 2));
	}

	/**
	 * @dataProvider blockedAdminPages
	 */
	public function test_comment_admin_pages_redirect_to_the_dashboard(string $page): void {
		global $pagenow;
		$pagenow = $page;
		remove_all_actions('admin_init');
		$this->enable();
		add_filter('wp_redirect', static function (string $location): never {
			throw new RedirectException($location);
		});

		try {
			do_action('admin_init');
			$this->fail('no redirect');
		} catch (RedirectException $e) {
			$this->assertSame(admin_url(), $e->location);
		}
	}

	public static function blockedAdminPages(): array {
		return [['edit-comments.php'], ['comment.php'], ['options-discussion.php']];
	}

	public function test_other_admin_pages_are_not_redirected(): void {
		global $pagenow;
		$pagenow = 'edit.php';
		$this->enable();
		add_filter('wp_redirect', static function (string $location): never {
			throw new RedirectException($location);
		});

		$this->module->blockAdminPages();
		$this->assertSame('edit.php', $pagenow);
	}

	public function test_admin_bar_comments_item_is_removed(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		$bar->add_node(['id' => 'comments', 'title' => 'Comments']);
		$bar->add_node(['id' => 'new-content', 'title' => 'New']);
		remove_all_actions('admin_bar_menu');
		$this->enable();

		do_action_ref_array('admin_bar_menu', [&$bar]);

		$this->assertNull($bar->get_node('comments'));
		$this->assertNotNull($bar->get_node('new-content'));
	}

	public function test_comments_column_is_removed_from_post_lists(): void {
		$this->enable();

		foreach (['manage_posts_columns', 'manage_pages_columns', 'manage_media_columns'] as $hook) {
			$this->assertSame(['title' => 'Title', 'date' => 'Date'], apply_filters($hook, ['title' => 'Title', 'comments' => 'Comments', 'date' => 'Date']), $hook);
		}
	}

	public function test_recent_comments_widget_is_unregistered(): void {
		global $wp_widget_factory;
		remove_all_actions('widgets_init');
		$this->enable();

		do_action('widgets_init');

		$this->assertArrayNotHasKey('WP_Widget_Recent_Comments', $wp_widget_factory->widgets);
		$this->assertArrayHasKey('WP_Widget_Recent_Posts', $wp_widget_factory->widgets);
	}

	public function test_comments_are_not_counted(): void {
		self::factory()->comment->create(['comment_post_ID' => $this->post, 'comment_approved' => '1']);
		$this->enable();

		$count = wp_count_comments();

		$this->assertSame([0, 0, 0], [$count->approved, $count->total_comments, $count->all]);
	}

	public function test_comment_blocks_render_nothing(): void {
		self::factory()->comment->create(['comment_post_ID' => $this->post, 'comment_approved' => '1', 'comment_content' => 'visible?']);
		$this->enable();

		$this->assertSame('', do_blocks('<!-- wp:latest-comments /-->'));
		$this->assertSame('', do_blocks('<!-- wp:post-comments-form /-->'));
		$this->assertStringContainsString('Hello', do_blocks('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->'));
		$this->assertStringContainsString('Theirs', do_blocks('<!-- wp:hardcore/comments --><p>Theirs</p><!-- /wp:hardcore/comments -->'), 'another plugin\'s block');
	}

	public function test_comment_blocks_are_removed_from_the_inserter(): void {
		$this->enable();

		do_action('enqueue_block_editor_assets');

		$script = implode("\n", (array) wp_scripts()->get_data(CommentsModule::EDITOR_SCRIPT, 'after'));
		foreach (['core/comments', 'core/latest-comments', 'core/post-comments-form', 'core/comment-template'] as $block) {
			$this->assertStringContainsString('"' . $block . '"', str_replace('\\/', '/', $script), $block);
		}
		$this->assertStringNotContainsString('core/paragraph', $script);
		$this->assertTrue(wp_script_is(CommentsModule::EDITOR_SCRIPT, 'enqueued'));
	}

	public function test_off_by_default(): void {
		// whether a site has comments is decided per project
		$this->assertFalse($this->module->fields()[0]->default);
	}

	// --- notes of the block editor (comments of the type "note", WordPress 6.9+) ------------------------

	/**
	 * @param array<string, mixed> $params
	 */
	private function rest(string $method, string $route, array $params = []): \WP_REST_Response {
		$request = new WP_REST_Request($method, $route);
		foreach ($params as $key => $value) {
			$request->set_param($key, $value);
		}
		return rest_do_request($request);
	}

	private function loginAs(string $role): void {
		wp_set_current_user(self::factory()->user->create(['role' => $role]));
	}

	public function test_editors_can_write_read_change_and_delete_notes(): void {
		$this->enable();
		$this->module->removePostTypeSupport();
		$this->loginAs('editor');

		$created = $this->rest('POST', '/wp/v2/comments', ['post' => $this->post, 'type' => 'note', 'content' => 'Please check', 'status' => 'hold']);
		$this->assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
		$route = '/wp/v2/comments/' . $created->get_data()['id'];

		$list = $this->rest('GET', '/wp/v2/comments', ['post' => $this->post, 'type' => 'note', 'status' => 'all', 'context' => 'edit']);
		$this->assertCount(1, $list->get_data());
		$this->assertSame(200, $this->rest('GET', $route, ['context' => 'edit'])->get_status());
		$this->assertSame(200, $this->rest('POST', $route, ['content' => 'Done'])->get_status());
		$this->assertSame(200, $this->rest('DELETE', $route, ['force' => true])->get_status());
	}

	public function test_authors_without_page_rights_can_write_notes(): void {
		$this->enable();
		$this->module->removePostTypeSupport();
		$this->loginAs('author');
		$own = self::factory()->post->create(['post_author' => get_current_user_id(), 'post_status' => 'draft']);

		$created = $this->rest('POST', '/wp/v2/comments', ['post' => $own, 'type' => 'note', 'content' => 'Please check', 'status' => 'hold']);

		$this->assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
	}

	public function test_regular_comments_stay_unreachable_for_editors(): void {
		$comment = self::factory()->comment->create(['comment_post_ID' => $this->post]);
		$this->enable();
		$this->loginAs('administrator');

		$requests = [
			['GET', '/wp/v2/comments', []],
			['GET', '/wp/v2/comments', ['type' => 'comment']],
			['GET', '/wp/v2/comments', ['type' => ['note', 'comment']]],
			['GET', '/WP/v2/Comments', []],
			['POST', '/wp/v2/comments', ['post' => $this->post, 'content' => 'x']],
			['GET', "/wp/v2/comments/$comment", []],
			['GET', "/wp/v2/comments/$comment", ['type' => 'note']],
			['DELETE', "/wp/v2/comments/$comment", ['type' => 'note', 'force' => true]],
			['GET', '/wp/v2/comments/999999', []],
		];
		foreach ($requests as [$method, $route, $params]) {
			$this->assertSame(404, $this->rest($method, $route, $params)->get_status(), "$method $route " . wp_json_encode($params));
		}
		$this->assertNotNull(get_comment($comment));
	}

	public function test_visitors_and_subscribers_do_not_get_the_comment_routes_at_all(): void {
		$this->enable();
		$this->assertSame(404, $this->rest('GET', '/wp/v2/comments', ['type' => 'note'])->get_status());

		$this->loginAs('subscriber');
		$this->assertSame(404, $this->rest('GET', '/wp/v2/comments', ['type' => 'note'])->get_status());
	}

	public function test_other_routes_are_not_affected_by_the_comment_lock(): void {
		$this->enable();
		$this->loginAs('editor');

		$this->assertSame(200, $this->rest('GET', '/wp/v2/posts')->get_status());
	}

	// --- dashboard --------------------------------------------------------------------------------------

	private function dashboard(string $widget): string {
		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		$this->loginAs('administrator');
		set_current_screen('dashboard');
		do_action('load-index.php');
		ob_start();
		$widget();
		set_current_screen('front');
		return (string) ob_get_clean();
	}

	public function test_off_the_dashboard_shows_comments(): void {
		self::factory()->comment->create(['comment_post_ID' => $this->post, 'comment_content' => 'Old comment']);
		$this->enable(false);

		$this->assertStringContainsString('comment-count', $this->dashboard('wp_dashboard_right_now'));
		$this->assertStringContainsString('Old comment', $this->dashboard('wp_dashboard_site_activity'));
	}

	public function test_the_dashboard_shows_no_comments(): void {
		self::factory()->comment->create(['comment_post_ID' => $this->post, 'comment_content' => 'Old comment']);
		$this->enable();

		$this->assertStringNotContainsString('comment-count', $this->dashboard('wp_dashboard_right_now'));
		$this->assertStringNotContainsString('Old comment', $this->dashboard('wp_dashboard_site_activity'));
	}

	public function test_dashboard_widgets_still_get_other_kinds_of_comments(): void {
		// plugins store e.g. reviews or order notes as comments of their own type
		self::factory()->comment->create(['comment_post_ID' => $this->post, 'comment_type' => 'review']);
		$this->enable();
		do_action('load-index.php');

		$this->assertCount(1, get_comments(['type' => 'review']));
		$this->assertSame([], get_comments([]));
		$this->assertSame(0, get_comments(['count' => true]));
	}

	public function test_comment_feeds_are_blocked_before_wordpress_redirects(): void {
		$this->enable();

		$this->assertSame(0, has_action('template_redirect', [$this->module, 'blockCommentFeeds']), 'before redirect_canonical (10), which would redirect instead of answering 404');
	}
}
