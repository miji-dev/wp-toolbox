<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Security;

/**
 * The security headers that the settings ask for: one source for PHP, .htaccess and the nginx rules.
 */
final class SecurityHeaders {
	public const HSTS = 'Strict-Transport-Security';
	public const FRAME_OPTIONS = 'X-Frame-Options';

	private const BASIC = [
		self::FRAME_OPTIONS => 'SAMEORIGIN',
		'X-Content-Type-Options' => 'nosniff',
		'Referrer-Policy' => 'strict-origin-when-cross-origin',
	];
	private const PERMISSIONS = ['Permissions-Policy' => 'camera=(), geolocation=(), microphone=()'];
	// one year; without includeSubDomains, since subdomains may be other sites without HTTPS
	private const HTTPS_ONLY = [self::HSTS => 'max-age=31536000'];

	public function __construct(
		public readonly bool $basic = false,
		public readonly bool $permissions = false,
		public readonly bool $hsts = false,
	) {
	}

	/**
	 * @return array<string, string>
	 */
	public function values(): array {
		return [
			...($this->basic ? self::BASIC : []),
			...($this->permissions ? self::PERMISSIONS : []),
			...($this->hsts ? self::HTTPS_ONLY : []),
		];
	}
}
