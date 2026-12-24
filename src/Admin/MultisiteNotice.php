<?php

declare(strict_types=1);

namespace Miji\Toolbox\Admin;

/**
 * Shown instead of starting the plugin in a multisite network: settings, .htaccess rules and updates are made for one site.
 */
final class MultisiteNotice {
	public function register(): void {
		// not admin_notices: that one is missing in the network admin, where plugins of a network are managed
		add_action('all_admin_notices', [$this, 'render']);
	}

	public function render(): void {
		if (!current_user_can('activate_plugins')) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__('wp toolbox does not run in a multisite network, only on single sites. None of its features are active here. Deactivate the plugin to hide this notice.', 'wptb'),
		);
	}
}
