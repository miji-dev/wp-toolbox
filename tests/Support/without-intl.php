<?php
/**
 * Lets a test run the file name cleaner as on a server without PHP's intl extension: unqualified calls inside the
 * namespace find this function first. It only answers differently while $GLOBALS['wptb_without_intl'] is set.
 */

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Media;

function class_exists(string $name): bool {
	return empty($GLOBALS['wptb_without_intl']) && \class_exists($name);
}
