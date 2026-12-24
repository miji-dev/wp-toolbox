<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Security;

/**
 * The plugin's Apache/LiteSpeed rules in .htaccess, in one marked block.
 *
 * Headers sent from PHP never reach pages that a page cache (e.g. WP-Optimize) serves without running WordPress,
 * nor static files, and static files like readme.html never run PHP at all: only the server can handle them.
 */
final class HtaccessFile {
	public const MARKER = 'wp-toolbox';
	private const COMMENT = '# Added by the wp toolbox plugin (Settings → Toolbox → Security). Changes here are overwritten.';

	private const EMBED_ENV = 'WPTB_EMBED';
	private const PROXY_HTTPS_ENV = 'WPTB_HTTPS';

	/**
	 * @param string|null $path .htaccess file (default: the site's root)
	 * @param bool|null $apache whether the server reads .htaccess (default: WordPress' detection)
	 */
	public function __construct(private readonly ?string $path = null, private readonly ?bool $apache = null) {
	}

	/**
	 * The security headers.
	 *
	 * Each header is removed from both of Apache's header tables and set once: PHP's own copy sits in one table or
	 * the other depending on how PHP runs (module or FastCGI), and a doubled X-Frame-Options is ignored by browsers.
	 * Without mod_headers the block does nothing.
	 *
	 * WordPress' preview cards (/some-post/embed/) are made to be framed by other sites: no X-Frame-Options there.
	 *
	 * HSTS is only for HTTPS: Apache sets the variable HTTPS itself, a proxy in front of it names the visitor's protocol
	 * in X-Forwarded-Proto. PHP may know better (wp-config.php), so its copy is only removed where Apache sets one.
	 *
	 * @return list<string>
	 */
	public static function headerRules(SecurityHeaders $headers): array {
		$variables = [];
		if ($headers->basic) {
			$variables[] = "\tSetEnvIf Request_URI \"/embed/?$\" " . self::EMBED_ENV;
			// the permalink rewrite to index.php is a new request in which the variable gets this prefix
			$variables[] = "\tSetEnvIf REDIRECT_" . self::EMBED_ENV . ' 1 ' . self::EMBED_ENV;
		}
		if ($headers->hsts) {
			$variables[] = "\tSetEnvIf X-Forwarded-Proto \"^https$\" " . self::PROXY_HTTPS_ENV;
		}

		$rules = [];
		foreach ($headers->values() as $name => $value) {
			if ($name === SecurityHeaders::HSTS) {
				foreach (['HTTPS', self::PROXY_HTTPS_ENV] as $https) {
					$rules[] = "\tHeader unset $name env=$https";
					$rules[] = "\tHeader always set $name \"$value\" env=$https";
				}
				continue;
			}
			$condition = $name === SecurityHeaders::FRAME_OPTIONS ? ' env=!' . self::EMBED_ENV : '';
			$rules[] = "\tHeader unset $name";
			$rules[] = "\tHeader always set $name \"$value\"$condition";
		}
		if ($headers->basic) {
			$rules[] = "\tHeader unset X-Powered-By";
			$rules[] = "\tHeader always unset X-Powered-By";
		}

		return [
			...self::ifModule('mod_setenvif.c', $variables),
			...self::ifModule('mod_headers.c', $rules),
		];
	}

	/**
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private static function ifModule(string $module, array $lines): array {
		return $lines === [] ? [] : ["<IfModule $module>", ...$lines, '</IfModule>'];
	}

	/**
	 * readme.html (German packages add liesmich.html) and license.txt name the WordPress version; core updates put them back, so deleting them is no fix.
	 *
	 * A rewrite rule rather than an access rule: WordPress' permalinks already need the override rewrite rules use,
	 * access rules need AuthConfig, which a host may not allow (every request would then fail with 500). The pattern
	 * is relative to the folder of the .htaccess, so files of the same name in plugins are not affected.
	 *
	 * @return list<string>
	 */
	public static function versionFileRules(): array {
		return [
			'<IfModule mod_rewrite.c>',
			"\tRewriteEngine On",
			"\tRewriteRule ^(readme\\.html|liesmich\\.html|license\\.txt)$ - [NC,R=404,L]",
			'</IfModule>',
		];
	}

	/**
	 * Writes the block with these rules, or removes it when there are none; only if it differs from what's there.
	 *
	 * @param list<string> $rules
	 */
	public function sync(array $rules): void {
		if (!$this->isSupported()) {
			return;
		}
		if ($rules === []) {
			$this->remove();
			return;
		}

		$file = $this->file();
		$content = is_file($file) ? self::read($file) : '';
		if ($content === null) {
			return;
		}
		if (self::contains($content, $rules)) {
			return;
		}
		$current = self::currentBlock($content);
		$block = self::block($rules);
		$updated = $current !== null
			? str_replace($current, (preg_match('/^\r?\n/', $current) ? "\n" : '') . $block . "\n", $content)
			: ($content === '' ? '' : rtrim($content, "\r\n") . "\n\n") . $block . "\n";
		$this->replace($file, $updated);
	}

	/**
	 * Whether the file has the block with exactly these rules.
	 *
	 * @param list<string> $rules
	 */
	public function has(array $rules): bool {
		$file = $this->file();
		$content = is_file($file) ? self::read($file) : null;
		return $content !== null && self::contains($content, $rules);
	}

	/**
	 * @param list<string> $rules
	 */
	private static function contains(string $content, array $rules): bool {
		$current = self::currentBlock($content);
		return $current !== null && self::normalize($current) === self::block($rules);
	}

	private static function currentBlock(string $content): ?string {
		return preg_match(self::pattern(), $content, $m) === 1 ? $m[0] : null;
	}

	/**
	 * Removes the block including its markers (on deactivation and uninstall too), leaving the rest untouched.
	 */
	public function remove(): void {
		$file = $this->file();
		if (!is_file($file)) {
			return;
		}
		$content = self::read($file);
		if ($content === null) {
			return;
		}
		$cleaned = preg_replace(self::pattern(), '', $content, -1, $count);
		if ($count > 0 && is_string($cleaned)) {
			$this->replace($file, $cleaned);
		}
	}

	/**
	 * Null when the file can't be read: it must then be left alone, not treated as empty and overwritten.
	 */
	private static function read(string $file): ?string {
		$content = is_readable($file) ? file_get_contents($file) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions -- local file next to WordPress
		return $content === false ? null : $content;
	}

	/**
	 * The block as written: markers, a fixed comment (not translated, so a language switch changes nothing), rules.
	 *
	 * @param list<string> $rules
	 */
	public static function block(array $rules): string {
		return implode("\n", ['# BEGIN ' . self::MARKER, self::COMMENT, ...$rules, '# END ' . self::MARKER]);
	}

	/**
	 * The block with its trailing line break and the blank line before it (also as written by earlier versions with
	 * insert_with_markers(), whose comment is translated).
	 */
	private static function pattern(): string {
		$marker = preg_quote(self::MARKER, '/');
		return "/(?:^|(?<=\\n))(?:\\r?\\n)?# BEGIN $marker\\r?\\n.*?# END $marker(?:\\r?\\n|$)/s";
	}

	private static function normalize(string $text): string {
		return trim(str_replace("\r\n", "\n", $text), "\n");
	}

	/**
	 * Writes the whole file next to it and renames it into place: Apache reads either the old or the new file,
	 * never a half-written one (which would answer requests with a server error while it lasts).
	 */
	private function replace(string $file, string $content): void {
		$dir = dirname($file);
		if (is_file($file) ? !wp_is_writable($file) : !wp_is_writable($dir)) {
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- local file next to WordPress, like insert_with_markers()
		if (is_link($file)) {
			file_put_contents($file, $content, LOCK_EX);
			return;
		}
		// ".ht…" files are never served by Apache
		$temp = $dir . '/.htaccess.wptb-' . wp_generate_password(8, false);
		if (file_put_contents($temp, $content) === false) {
			return;
		}
		$perms = is_file($file) ? fileperms($file) : false;
		chmod($temp, $perms !== false ? $perms & 0777 : 0644);
		if (!rename($temp, $file)) {
			wp_delete_file($temp);
		}
		// phpcs:enable
	}

	private function file(): string {
		if ($this->path !== null) {
			return $this->path;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		return get_home_path() . '.htaccess';
	}

	/**
	 * Whether the server reads .htaccess at all.
	 */
	public function isSupported(): bool {
		// set by WordPress for Apache and LiteSpeed
		global $is_apache;
		return $this->apache ?? (bool) $is_apache;
	}
}
