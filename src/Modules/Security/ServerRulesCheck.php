<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Security;

/**
 * Check under Tools → Site Health: do the settings that need rules in the web server have them?
 *
 * On nginx, or when .htaccess can't be written, these settings would otherwise be on without (full) effect and
 * nobody would notice. The check shows the rules to add by hand.
 */
final class ServerRulesCheck {
	public const ID = 'wptb_server_rules';

	public function __construct(
		private readonly HtaccessFile $htaccess,
		private readonly SecurityHeaders $headers,
		private readonly bool $versionFiles,
		private readonly string $server,
	) {
	}

	/**
	 * In the format Site Health expects.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function result(): array {
		$rules = $this->htaccessRules();
		$good = $this->htaccess->isSupported() && $this->htaccess->has($rules);

		return [
			'label' => $good
				? __('The web server applies your security settings', 'wptb')
				: __('Some security settings need rules in the web server', 'wptb'),
			'status' => $good ? 'good' : 'recommended',
			'badge' => ['label' => __('Security', 'wptb'), 'color' => 'blue'],
			'description' => $good
				? self::paragraph(__('The rules of the wp toolbox plugin are in the .htaccess file.', 'wptb'))
				: $this->problem($rules),
			'actions' => '',
			'test' => self::ID,
		];
	}

	/**
	 * nginx counterpart of HtaccessFile::headerRules(). PHP's own copy of each header is hidden, since browsers
	 * ignore a doubled X-Frame-Options; nginx doesn't send a header with an empty value (embeds, HSTS without HTTPS).
	 *
	 * @return list<string>
	 */
	public static function nginxHeaderRules(SecurityHeaders $headers): array {
		$maps = [];
		$rules = [];
		foreach ($headers->values() as $name => $value) {
			$sent = "\"$value\"";
			if ($name === SecurityHeaders::FRAME_OPTIONS) {
				$sent = '$wptb_frame_options';
				$maps = ["map \$request_uri $sent {", "\tdefault \"$value\";", "\t\"~/embed/?(\\?|$)\" \"\";", '}'];
			}
			if ($name === SecurityHeaders::HSTS) {
				$sent = '$wptb_hsts';
				$maps = [...$maps, "map \"\$https \$http_x_forwarded_proto\" $sent {", "\tdefault \"\";", "\t\"~^on |^ https$\" \"$value\";", '}'];
			}
			$rules[] = "fastcgi_hide_header $name;";
			$rules[] = "add_header $name $sent always;";
		}
		if ($headers->basic) {
			$rules[] = 'fastcgi_hide_header X-Powered-By;';
		}
		return [...($maps === [] ? [] : ['# http block', ...$maps, '']), '# server block', ...$rules];
	}

	/**
	 * nginx counterpart of HtaccessFile::versionFileRules(). nginx matches the whole path, so a site in a subfolder
	 * needs it in the pattern.
	 *
	 * @return list<string>
	 */
	public static function nginxVersionFileRules(): array {
		$folder = trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
		$prefix = $folder === '' ? '' : preg_quote($folder) . '/';
		return [
			'# server block, before other "location ~" rules',
			"location ~* ^/$prefix(readme\\.html|liesmich\\.html|license\\.txt)$ { return 404; }",
		];
	}

	/**
	 * @return list<string>
	 */
	private function htaccessRules(): array {
		return [
			...HtaccessFile::headerRules($this->headers),
			...($this->versionFiles ? HtaccessFile::versionFileRules() : []),
		];
	}

	/**
	 * @param list<string> $rules
	 */
	private function problem(array $rules): string {
		$items = '';
		$settings = [
			[$this->headers->basic, __('Send security headers', 'wptb')],
			[$this->headers->permissions, __('Block camera, microphone and location', 'wptb')],
			[$this->headers->hsts, __('Always use HTTPS (HSTS)', 'wptb')],
		];
		foreach ($settings as [$on, $label]) {
			if ($on) {
				$items .= self::item($label, __('Pages from a page cache and static files are sent without these headers.', 'wptb'));
			}
		}
		if ($this->versionFiles) {
			$items .= self::item(
				__('Block readme.html and license.txt', 'wptb'),
				__('The files can still be opened.', 'wptb'),
			);
		}
		$text = self::paragraph(__('These settings of the wp toolbox plugin are on, but don\'t work fully on this server:', 'wptb')) . "<ul>$items</ul>";

		if ($this->htaccess->isSupported()) {
			return $text
				. self::paragraph(__('The plugin could not write its rules to the .htaccess file. Make the file readable and writable for WordPress, or add these lines to it yourself:', 'wptb'))
				. self::code([HtaccessFile::block($rules)]);
		}
		if (stripos($this->server, 'nginx') !== false) {
			return $text
				. self::paragraph(__('nginx doesn\'t read .htaccess files. Ask your host to add these rules to the server configuration. This check can\'t see that configuration, so it stays here afterwards; you can then ignore it.', 'wptb'))
				. ($this->headers->values() !== [] ? self::code(self::nginxHeaderRules($this->headers)) : '')
				. ($this->versionFiles ? self::code(self::nginxVersionFileRules()) : '');
		}
		return $text . self::paragraph(__('This server doesn\'t read .htaccess files. Ask your host to set the headers and block the files in the server configuration.', 'wptb'));
	}

	private static function item(string $setting, string $effect): string {
		return '<li><strong>' . esc_html($setting) . '</strong>: ' . esc_html($effect) . '</li>';
	}

	private static function paragraph(string $text): string {
		return '<p>' . esc_html($text) . '</p>';
	}

	/**
	 * @param list<string> $lines
	 */
	private static function code(array $lines): string {
		return '<pre><code>' . esc_html(implode("\n", $lines)) . '</code></pre>';
	}
}
