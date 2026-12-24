<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Comments;

use Miji\Toolbox\Module;
use Miji\Toolbox\Settings\Field;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Support\HiddenBlocks;
use Miji\Toolbox\Support\NotFound;
use stdClass;
use WP_Admin_Bar;
use WP_Comment_Query;
use WP_Error;
use WP_REST_Request;

/**
 * Turns comments, pingbacks and trackbacks off everywhere. Existing comments stay in the database.
 */
final class CommentsModule implements Module {
	public const EDITOR_SCRIPT = 'wptb-hide-comment-blocks';

	private const COMMENTS_ROUTE = '#^/wp/v2/comments(?:/(\d+))?(?:/|$)#i';

	private const ADMIN_PAGES = ['edit-comments.php', 'comment.php', 'options-discussion.php'];

	private const XMLRPC_METHODS = [
		'pingback.ping',
		'pingback.extensions.getPingbacks',
		'wp.getComments',
		'wp.getComment',
		'wp.newComment',
		'wp.editComment',
		'wp.deleteComment',
		'wp.getCommentCount',
		'wp.getCommentStatusList',
	];

	public function id(): string {
		return 'comments';
	}

	public function title(): string {
		return __('Comments', 'wptb');
	}

	public function description(): string {
		return __('Comments, pingbacks and trackbacks.', 'wptb');
	}

	public function fields(): array {
		return [
			Field::bool(
				'disable',
				false,
				__('Disable comments and pingbacks completely', 'wptb'),
				what: __('Turns off comments, pingbacks and trackbacks everywhere: on all content types, in the admin, in the block editor, in feeds and in all interfaces. Existing comments are hidden but stay in the database.', 'wptb'),
				how: __('Closes comments and pings for every post type and removes comment support from them, answers "closed" for the discussion defaults, hides existing comments, removes comments from the REST API and the pingback methods from XML-RPC, stops outgoing pings, answers comment feeds with 404, and removes the Comments menu, the Discussion settings page, the toolbar item, the comment columns, the Recent Comments widget, the comment blocks and the comments on the dashboard. The notes editors leave each other in the block editor are not comments and keep working.', 'wptb'),
				why: __('Most business sites never use comments, but WordPress keeps the whole machinery running: open comment forms attract spam, pingbacks can be abused to attack other sites, and the admin shows menus nobody needs.', 'wptb'),
				sideEffects: __('Comment blocks and widgets (including Elementor\'s "Post Comments") show nothing. Posts created while this is on are saved with comments closed and stay closed if you switch it off again; everything else comes back, including existing comments.', 'wptb'),
			),
		];
	}

	public function isAvailable(): bool {
		return true;
	}

	public function register(Settings $settings): void {
		if ($settings->get('comments', 'disable') !== true) {
			return;
		}

		// closed everywhere
		add_action('init', [$this, 'removePostTypeSupport'], PHP_INT_MAX);
		add_filter('comments_open', '__return_false', PHP_INT_MAX);
		add_filter('pings_open', '__return_false', PHP_INT_MAX);
		foreach (['default_comment_status', 'default_ping_status'] as $option) {
			add_filter("pre_option_$option", static fn (): string => 'closed');
		}
		add_filter('pre_option_default_pingback_flag', static fn (): string => '0');

		// existing comments hidden
		add_filter('comments_array', '__return_empty_array', PHP_INT_MAX);
		add_filter('get_comments_number', '__return_zero', PHP_INT_MAX);

		// APIs
		add_filter('rest_endpoints', [$this, 'removeRestRoutes']);
		add_filter('rest_pre_dispatch', [$this, 'allowOnlyNotes'], 10, 3);
		add_filter('xmlrpc_methods', [$this, 'removeXmlrpcMethods']);
		add_filter('wp_headers', [$this, 'removePingbackHeader']);

		// outgoing pings
		add_action('pre_ping', [$this, 'clearPingLinks']);
		add_filter('get_to_ping', '__return_empty_array');

		// feeds
		add_action('template_redirect', [$this, 'blockCommentFeeds'], 0);
		add_filter('feed_links_show_comments_feed', '__return_false');
		add_filter('feed_links_extra_show_post_comments_feed', '__return_false');

		// admin
		add_action('admin_menu', [$this, 'removeAdminPages'], PHP_INT_MAX);
		add_action('admin_init', [$this, 'blockAdminPages']);
		add_action('admin_bar_menu', [$this, 'removeAdminBarItem'], PHP_INT_MAX);
		foreach (['manage_posts_columns', 'manage_pages_columns', 'manage_media_columns'] as $hook) {
			add_filter($hook, [$this, 'removeCommentsColumn']);
		}
		add_action('widgets_init', [$this, 'unregisterWidgets'], PHP_INT_MAX);
		add_filter('wp_count_comments', [$this, 'countNoComments'], PHP_INT_MAX);
		add_action('load-index.php', [$this, 'hideCommentsOnDashboard']);

		// blocks
		$this->blocks()->register();
	}

	public function removePostTypeSupport(): void {
		foreach (get_post_types() as $type) {
			remove_post_type_support($type, 'comments');
			remove_post_type_support($type, 'trackbacks');
		}
	}

	/**
	 * Whoever can edit posts keeps the routes for the block editor's notes, see allowOnlyNotes().
	 *
	 * @param array<string, mixed> $endpoints
	 * @return array<string, mixed>
	 */
	public function removeRestRoutes(array $endpoints): array {
		if (self::mayUseNotes()) {
			return $endpoints;
		}
		foreach (array_keys($endpoints) as $route) {
			if ($route === '/wp/v2/comments' || str_starts_with($route, '/wp/v2/comments/')) {
				unset($endpoints[$route]);
			}
		}
		return $endpoints;
	}

	/**
	 * The block editor stores its notes as comments of the type "note" and uses the comment routes for them.
	 * Requests for anything else get the answer of a route that doesn't exist.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function allowOnlyNotes(mixed $result, mixed $server, WP_REST_Request $request): mixed {
		if ($result !== null || preg_match(self::COMMENTS_ROUTE, $request->get_route(), $m) !== 1 || $request->get_method() === 'OPTIONS') {
			return $result;
		}
		$type = isset($m[1]) ? get_comment((int) $m[1])?->comment_type : $request->get_param('type');
		if ($type === 'note' && self::mayUseNotes()) {
			return $result;
		}
		return new WP_Error('rest_no_route', __('No route was found matching the URL and request method.', 'wptb'), ['status' => 404]);
	}

	private static function mayUseNotes(): bool {
		return current_user_can('edit_posts') || current_user_can('edit_pages');
	}

	/**
	 * "At a Glance" lists the number of comments when there are any.
	 */
	public function countNoComments(): stdClass {
		return (object) array_fill_keys(['approved', 'moderated', 'spam', 'trash', 'post-trashed', 'total_comments', 'all'], 0);
	}

	public function hideCommentsOnDashboard(): void {
		add_filter('comments_pre_query', [$this, 'findNoComments'], 10, 2);
	}

	/**
	 * Only queries without a type (like the "Activity" widget's): plugins store other things as comments of their own type.
	 */
	public function findNoComments(mixed $result, WP_Comment_Query $query): mixed {
		$vars = $query->query_vars;
		if ($result !== null || !empty($vars['type']) || !empty($vars['type__in'])) {
			return $result;
		}
		return empty($vars['count']) ? [] : 0;
	}

	/**
	 * @param array<string, mixed> $methods
	 * @return array<string, mixed>
	 */
	public function removeXmlrpcMethods(array $methods): array {
		return array_diff_key($methods, array_flip(self::XMLRPC_METHODS));
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public function removePingbackHeader(array $headers): array {
		unset($headers['X-Pingback']);
		return $headers;
	}

	/**
	 * @param list<string> $links passed by reference by core
	 */
	public function clearPingLinks(array &$links): void {
		$links = [];
	}

	public function blockCommentFeeds(): void {
		if (is_comment_feed()) {
			NotFound::send();
		}
	}

	public function removeAdminPages(): void {
		remove_menu_page('edit-comments.php');
		remove_submenu_page('options-general.php', 'options-discussion.php');
	}

	public function blockAdminPages(): void {
		global $pagenow;
		if (in_array($pagenow, self::ADMIN_PAGES, true)) {
			wp_safe_redirect(admin_url());
			exit;
		}
	}

	public function removeAdminBarItem(WP_Admin_Bar $bar): void {
		$bar->remove_node('comments');
	}

	/**
	 * @param array<string, string> $columns
	 * @return array<string, string>
	 */
	public function removeCommentsColumn(array $columns): array {
		unset($columns['comments']);
		return $columns;
	}

	public function unregisterWidgets(): void {
		unregister_widget('WP_Widget_Recent_Comments');
	}

	public function hideBlocksInEditor(): void {
		$this->blocks()->enqueueEditorScript();
	}

	private function blocks(): HiddenBlocks {
		return new HiddenBlocks(self::EDITOR_SCRIPT, self::isCommentBlock(...));
	}

	public static function isCommentBlock(string $name): bool {
		return (bool) preg_match('#^core/(comment-|comments$|comments-|latest-comments$|post-comments)#', $name);
	}
}
