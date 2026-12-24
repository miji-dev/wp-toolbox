<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Security;

use Closure;
use Miji\Toolbox\Module;
use Miji\Toolbox\Settings\Field;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Support\NotFound;
use WP;
use WP_Error;
use WP_REST_Request;
use WP_Sitemaps_Provider;

/**
 * Closes attack surface that WordPress leaves open by default.
 *
 * Login protection (brute force, generic login errors, application passwords) is left to Wordfence, which does all
 * of that by default. Hiding login names is done here too, since a site may run without Wordfence.
 */
final class SecurityModule implements Module {
	private const FILE_EDIT_CAPS = ['edit_themes', 'edit_plugins', 'edit_files'];

	// core matches routes case-insensitively, so /wp/v2/USERS reaches the same endpoint
	private const USERS_ROUTE = '#^/wp/v2/users(?:/|$)#i';

	/** @var Closure(): list<string> */
	private Closure $htaccessRules;

	private SecurityHeaders $headers;
	private bool $needsVersionFileRules = false;

	public function __construct(private readonly ?HtaccessFile $htaccessFile = null) {
		$this->htaccessRules = static fn (): array => [];
		$this->headers = new SecurityHeaders();
	}

	public function id(): string {
		return 'security';
	}

	public function title(): string {
		return __('Security', 'wptb');
	}

	public function description(): string {
		return __('Closes doors WordPress leaves open by default. Login protection (login errors, brute force) is best left to Wordfence, which does it by default.', 'wptb');
	}

	public function fields(): array {
		return [
			Field::bool(
				'disable_xmlrpc',
				true,
				__('Disable XML-RPC', 'wptb'),
				what: __('Switches off the old XML-RPC interface (xmlrpc.php) completely.', 'wptb'),
				how: __('Answers every request to xmlrpc.php with 403 "forbidden" right after WordPress has loaded, disables all XML-RPC methods, and removes the X-Pingback header that advertises the interface.', 'wptb'),
				why: __('XML-RPC predates the REST API and is hardly used anymore, but it is a favourite target: attackers use it to try hundreds of passwords in a single request and to misuse sites for attacks on others.', 'wptb'),
				sideEffects: __('Tools that still use XML-RPC stop working with this site, e.g. Jetpack and some older publishing apps.', 'wptb'),
			),
			Field::bool(
				'disable_file_editor',
				true,
				__('Disable the theme and plugin file editor', 'wptb'),
				what: __('Removes the code editors under Appearance → Theme File Editor and Tools → Plugin File Editor for everyone, including administrators. Installing and updating plugins and themes keeps working.', 'wptb'),
				how: __('Denies the edit_themes, edit_plugins and edit_files capabilities to all users, which is what WordPress\' DISALLOW_FILE_EDIT constant does, but switchable.', 'wptb'),
				why: __('Anyone who gets into an admin account could use the editor to run their own code on the server. Editing live code is also an easy way to break a site.', 'wptb'),
				sideEffects: __('Changes to a child theme (e.g. Hello Elementor\'s functions.php) have to be made via FTP or a deployment instead.', 'wptb'),
			),
			Field::bool(
				'security_headers',
				true,
				__('Send security headers', 'wptb'),
				what: __('Tells browsers to be stricter with your site: other sites may not show your pages in a frame, file types are not guessed, and only your domain (not the full address) is passed on when visitors follow a link to another site. The header that reveals the PHP version is removed.', 'wptb'),
				how: __('Sends X-Frame-Options: SAMEORIGIN, X-Content-Type-Options: nosniff and Referrer-Policy: strict-origin-when-cross-origin, and removes X-Powered-By. On Apache and LiteSpeed servers the same rules are also written to .htaccess (in a block marked "wp-toolbox", removed again when you switch this off or deactivate the plugin), so they also reach pages served from a page cache like WP-Optimize, and static files.', 'wptb'),
				why: __('These headers protect visitors against clickjacking (your page invisibly framed by another site) and content sniffing attacks, and give other sites less information about your visitors.', 'wptb'),
				sideEffects: __('Other websites can no longer show your pages in an iframe, except for WordPress\' own preview cards of your posts (embeds); the Elementor editor is not affected (it frames pages of the same site). These values replace values for the same headers set by the server or other plugins.', 'wptb'),
			),
			Field::bool(
				'permissions_policy',
				false,
				__('Block camera, microphone and location', 'wptb'),
				what: __('Browsers no longer let your pages use the camera, the microphone or the location of visitors, and don\'t even ask for permission.', 'wptb'),
				how: __('Sends Permissions-Policy: camera=(), geolocation=(), microphone=(). On Apache and LiteSpeed servers the rule is also written to .htaccess, like the other security headers.', 'wptb'),
				why: __('Hardly any website needs these. If a harmful script gets into a page, e.g. through a plugin or an embedded service, it can\'t get at them either.', 'wptb'),
				sideEffects: __('Leave this off if your site has a map or store finder that shows visitors where they are, or embeds video calls or voice recordings: these stop working. The value replaces a Permissions-Policy header set by the server or other plugins.', 'wptb'),
			),
			Field::bool(
				'hsts',
				false,
				__('Always use HTTPS (HSTS)', 'wptb'),
				what: __('Browsers that have visited your site once open it only with HTTPS from then on, for one year after the last visit, even if someone types or links to the http:// address.', 'wptb'),
				how: __('Sends Strict-Transport-Security: max-age=31536000 on HTTPS requests, but only if the site address under Settings → General starts with https://. Subdomains are not included. On Apache and LiteSpeed servers the rule is also written to .htaccess, like the other security headers.', 'wptb'),
				why: __('Without it, the first request often still goes out unencrypted before the site redirects to HTTPS. In an open Wi-Fi network, for example, an attacker can intercept that moment.', 'wptb'),
				sideEffects: __('Only switch this on if HTTPS works permanently. If the certificate expires or you go back to http://, returning visitors can no longer open the site and can\'t skip the browser\'s warning. Switching this off doesn\'t help them: browsers remember it for up to one year.', 'wptb'),
			),
			Field::bool(
				'block_user_enumeration',
				true,
				__('Hide login names from visitors', 'wptb'),
				what: __('Visitors who are not logged in can no longer look up the site\'s users and their login names. Logged-in users, the block editor and the Elementor editor see the users as before.', 'wptb'),
				how: __('Answers the REST API\'s user routes (/wp-json/wp/v2/users and /wp-json/wp/v2/users/<id>) with 401 "not logged in" for visitors, names the site instead of the author in embeds of your posts on other sites (oEmbed), leaves the users out of the XML sitemap, and answers example.com/?author=1 with "not found" instead of redirecting to the author archive, whose address contains the login name. The author archives themselves are removed under Blog features → Remove archive pages.', 'wptb'),
				why: __('Out of the box, anyone can fetch the list of everyone who has published something, with their login names. That gives attackers half of every login, which they then try with common passwords.', 'wptb'),
				sideEffects: __('Apps and services that read the user list without logging in (rare) no longer see it.', 'wptb'),
			),
			Field::bool(
				'block_version_files',
				true,
				__('Block readme.html and license.txt', 'wptb'),
				what: __('The files readme.html (in German installations also liesmich.html) and license.txt in the WordPress folder answer "not found". They help attackers find out which WordPress version the site runs and pick known weaknesses.', 'wptb'),
				how: __('Writes a rewrite rule to .htaccess (in the block marked "wp-toolbox", removed again when you switch this off or deactivate the plugin). Only works on Apache and LiteSpeed servers; on nginx the rule has to go into the server configuration (Tools → Site Health shows it).', 'wptb'),
				why: __('WordPress puts these files back with every update, so deleting them helps only until the next one.', 'wptb'),
			),
		];
	}

	public function isAvailable(): bool {
		return true;
	}

	public function register(Settings $settings): void {
		$on = static fn (string $key): bool => $settings->get('security', $key) === true;

		if ($on('disable_xmlrpc')) {
			add_filter('xmlrpc_enabled', '__return_false');
			add_filter('xmlrpc_methods', '__return_empty_array', PHP_INT_MAX);
			add_filter('wp_headers', [$this, 'removePingbackHeader']);
			// the plugin boots on init 0, this runs right after
			add_action('init', [$this, 'blockXmlrpcRequest'], 1);
			// at init the XML-RPC server doesn't exist yet; its die handler would send an empty 200
			add_filter('wp_die_xmlrpc_handler', static fn (): string => '_default_wp_die_handler');
		}

		if ($on('disable_file_editor')) {
			add_filter('map_meta_cap', [$this, 'denyFileEditing'], 10, 2);
		}

		$this->headers = self::wantedHeaders($settings);
		if ($this->headers->values() !== []) {
			add_filter('wp_headers', [$this, 'addSecurityHeaders']);
		}
		if ($this->headers->basic) {
			add_action('send_headers', [$this, 'removePoweredByHeader']);
		}

		if ($on('block_user_enumeration')) {
			add_filter('rest_pre_dispatch', [$this, 'denyUsersRouteToVisitors'], 10, 3);
			add_filter('oembed_response_data', [$this, 'nameSiteInsteadOfAuthor']);
			add_filter('wp_sitemaps_add_provider', [$this, 'dropUsersSitemap'], 10, 2);
			// before redirect_canonical (10), which redirects ?author=1 to /author/<login name>/
			add_action('template_redirect', [$this, 'blockAuthorLookup'], 0);
		}

		// .htaccess is only written from the admin (where file access is expected): on every admin page, so it also
		// happens after an update, and right after the settings were saved
		$this->htaccessRules = static fn (): array => [
			...HtaccessFile::headerRules(self::wantedHeaders($settings)),
			...($on('block_version_files') ? HtaccessFile::versionFileRules() : []),
		];
		add_action('admin_init', [$this, 'syncHtaccessFile']);
		add_action('add_option_' . Settings::OPTION, [$this, 'syncHtaccessFile']);
		add_action('update_option_' . Settings::OPTION, [$this, 'syncHtaccessFile']);

		$this->needsVersionFileRules = $on('block_version_files');
		add_filter('site_status_tests', [$this, 'addSiteHealthTest']);
	}

	/**
	 * Reads the settings when called: after saving, they already have the new values.
	 */
	public function syncHtaccessFile(): void {
		($this->htaccessFile ?? new HtaccessFile())->sync(($this->htaccessRules)());
	}

	/**
	 * On the command line (e.g. a real cron job) the web server is unknown, so there is nothing to check.
	 *
	 * @param array<string, array<string, mixed>> $tests
	 * @return array<string, array<string, mixed>>
	 */
	public function addSiteHealthTest(array $tests): array {
		$server = isset($_SERVER['SERVER_SOFTWARE']) && is_string($_SERVER['SERVER_SOFTWARE'])
			? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE']))
			: '';
		if ($server === '' || ($this->headers->values() === [] && !$this->needsVersionFileRules)) {
			return $tests;
		}
		$check = new ServerRulesCheck($this->htaccessFile ?? new HtaccessFile(), $this->headers, $this->needsVersionFileRules, $server);
		$tests['direct'][ServerRulesCheck::ID] = [
			'label' => __('Server rules for the security settings', 'wptb'),
			'test' => [$check, 'result'],
		];
		return $tests;
	}

	/**
	 * Only visitors: editors lack list_users but the block editor still lists the authors for them. Runs on embedded
	 * requests too (a post's _embed=author), which go through the same dispatch.
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request
	 */
	public function denyUsersRouteToVisitors(mixed $result, mixed $server, WP_REST_Request $request): mixed {
		if ($result !== null || is_user_logged_in() || preg_match(self::USERS_ROUTE, $request->get_route()) !== 1) {
			return $result;
		}
		return new WP_Error('rest_not_logged_in', __('You are not currently logged in.', 'wptb'), ['status' => 401]);
	}

	/**
	 * What core sends for anything without an author: the author link would contain the login name.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public function nameSiteInsteadOfAuthor(array $data): array {
		$data['author_name'] = get_bloginfo('name');
		$data['author_url'] = home_url();
		return $data;
	}

	public function dropUsersSitemap(WP_Sitemaps_Provider|false $provider, string $name): WP_Sitemaps_Provider|false {
		return $name === 'users' ? false : $provider;
	}

	/**
	 * Counting up ?author=1, 2, 3 … would reveal every author's login name. Unknown numbers get the same answer.
	 * With plain permalinks ?author=N is the regular address of the author archive, so it stays.
	 */
	public function blockAuthorLookup(): void {
		global $wp;
		if ($wp instanceof WP && !empty($wp->query_vars['author']) && !is_user_logged_in() && get_option('permalink_structure') !== '') {
			NotFound::send();
		}
	}

	public function blockXmlrpcRequest(): void {
		if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
			wp_die(esc_html__('XML-RPC services are disabled on this site.', 'wptb'), '', ['response' => 403]);
		}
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
	 * @param list<string> $caps
	 * @return list<string>
	 */
	public function denyFileEditing(array $caps, string $cap): array {
		return in_array($cap, self::FILE_EDIT_CAPS, true) ? ['do_not_allow'] : $caps;
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public function addSecurityHeaders(array $headers): array {
		$ours = $this->headers->values();
		if (!is_ssl()) {
			unset($ours[SecurityHeaders::HSTS]);
		}
		$headers = array_merge($headers, $ours);
		if ($this->headers->basic && is_embed()) {
			// the preview card of a post, made to be shown in a frame on other sites
			unset($headers[SecurityHeaders::FRAME_OPTIONS]);
		}
		return $headers;
	}

	/**
	 * HSTS only for a site whose address has HTTPS: otherwise the site itself leads visitors back to http://, which
	 * their browsers would then refuse. (home_url() is no use here, it takes the scheme of the current request.)
	 */
	private static function wantedHeaders(Settings $settings): SecurityHeaders {
		$home = get_option('home');
		return new SecurityHeaders(
			basic: $settings->get('security', 'security_headers') === true,
			permissions: $settings->get('security', 'permissions_policy') === true,
			hsts: $settings->get('security', 'hsts') === true && is_string($home) && str_starts_with($home, 'https://'),
		);
	}

	public function removePoweredByHeader(): void {
		if (!headers_sent()) {
			header_remove('X-Powered-By');
		}
	}
}
