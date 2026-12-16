<?php
/**
 * Who the process runs as, as the folders ask: `$GLOBALS['wp_test_euid']`
 * when a test says, who it is otherwise.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Folders;

/**
 * PHP's, unless a test says.
 *
 * @return int
 */
function posix_geteuid(): int {
	return $GLOBALS['wp_test_euid'] ?? \posix_geteuid();
}
