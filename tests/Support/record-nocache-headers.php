<?php
/**
 * Records that a response was marked as not cacheable: nocache_headers() does nothing once headers are sent, which
 * they always are under PHPUnit. Unqualified calls inside the namespace find this function first.
 */

declare(strict_types=1);

namespace Miji\Toolbox\Support;

function nocache_headers(): void {
	$GLOBALS['wptb_nocache_headers'] = ($GLOBALS['wptb_nocache_headers'] ?? 0) + 1;
	\nocache_headers();
}
