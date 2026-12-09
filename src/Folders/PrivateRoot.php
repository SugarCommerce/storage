<?php
/**
 * Private Root
 *
 * @package     SugarCommerce\Storage
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Folders;

use SugarCommerce\Storage\Utils\Runtime;

/**
 * Where a private folder goes: outside the web root, when the site has
 * somewhere it can write there.
 *
 * A folder under uploads is refused by its `.htaccess` on Apache and
 * LiteSpeed and by nothing at all on nginx until somebody adds a rule. A
 * folder the web server has no address for needs no rule: there is no URL
 * to refuse. So a folder registered `private` is kept in one directory
 * beside the web root -- `wp-private`, next to the folder WordPress is
 * served from -- and only where that cannot be (a host that allows nothing
 * above the web root, `open_basedir`, a directory the server cannot write)
 * does it stay under uploads, guarded as every other folder is, and Site
 * Health says so and how to fix it.
 *
 * Where it goes, in order:
 *
 * 1. The `SUGARCOMMERCE_PRIVATE_DIR` constant, from wp-config.php.
 * 2. `wp-private` beside the web root: the directory WordPress is served
 *    from (ABSPATH, less the path in its address for a WordPress in a
 *    subdirectory of its site), one level up.
 * 3. The `private_dir` filter, given either, has the last word.
 *
 * Whatever is asked for is used only when it is outside the web root and
 * writable. Worked out the same way on every request -- a page, cron,
 * WP-CLI -- so all of them find the same files.
 *
 * @since 1.0.0
 */
final class PrivateRoot {

	/**
	 * The constant a site sets in wp-config.php: an absolute directory.
	 *
	 * @var string
	 */
	public const string CONSTANT = 'SUGARCOMMERCE_PRIVATE_DIR';

	/**
	 * The directory made beside the web root.
	 *
	 * @var string
	 */
	public const string DIRECTORY = 'wp-private';

	/**
	 * The directory private folders are kept in, or '' when the site has
	 * none it can use and they stay under uploads.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function base(): string {
		$wanted = self::wanted();

		return self::usable( $wanted ) ? $wanted : '';
	}

	/**
	 * The directory asked for, usable or not: the constant, or beside the
	 * web root, then the filter.
	 *
	 * @return string An absolute path without a trailing slash, or ''.
	 * @since 1.0.0
	 */
	public static function wanted(): string {
		$dir = defined( self::CONSTANT ) ? (string) constant( self::CONSTANT ) : '';

		if ( '' === trim( $dir ) ) {
			$dir = self::beside_web_root();
		}

		/**
		 * Filters the directory private folders are kept in.
		 *
		 * @param string $dir An absolute path outside the web root, or ''
		 *                    to keep them under uploads.
		 */
		$dir = trim( (string) apply_filters( Runtime::hook( 'private_dir' ), $dir ) );

		return '' === $dir ? '' : untrailingslashit( wp_normalize_path( $dir ) );
	}

	/**
	 * `wp-private` one level above the web root.
	 *
	 * @return string '' when the web root is the top of the disk.
	 * @since 1.0.0
	 */
	public static function beside_web_root(): string {
		$root   = self::web_root();
		$parent = untrailingslashit( wp_normalize_path( dirname( $root ) ) );

		return '' === $parent || $parent === $root ? '' : $parent . '/' . self::DIRECTORY;
	}

	/**
	 * The directory the site is served from.
	 *
	 * ABSPATH, less the path in the WordPress address: a WordPress in
	 * `/wp/` of its site is a directory under the web root, not the root.
	 * Read from the address rather than the request's DOCUMENT_ROOT, which
	 * cron and WP-CLI do not have, so every request agrees.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function web_root(): string {
		$root = untrailingslashit( wp_normalize_path( ABSPATH ) );
		$path = trim( (string) wp_parse_url( site_url(), PHP_URL_PATH ), '/' );

		if ( '' !== $path && str_ends_with( $root, '/' . $path ) ) {
			$root = substr( $root, 0, -strlen( $path ) - 1 );
		}

		return $root;
	}

	/**
	 * Whether a directory can keep private files: absolute, outside the web
	 * root and uploads, and writable (or able to be made).
	 *
	 * @param string $dir The directory.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function usable( string $dir ): bool {
		if ( '' === $dir || ! path_is_absolute( $dir ) || str_contains( $dir, '..' ) ) {
			return false;
		}

		foreach ( [ self::web_root(), untrailingslashit( wp_normalize_path( (string) wp_upload_dir()['basedir'] ) ) ] as $public ) {
			if ( '' !== $public && self::inside( $dir, $public ) ) {
				return false;
			}
		}

		if ( ! self::reachable( $dir ) ) {
			return false;
		}

		if ( is_dir( $dir ) ) {
			return wp_is_writable( $dir );
		}

		$parent = dirname( $dir );

		return self::reachable( $parent ) && is_dir( $parent ) && wp_is_writable( $parent );
	}

	/**
	 * Where a folder is on disk: in the private directory, or under uploads
	 * when there is none.
	 *
	 * A folder already under uploads -- kept there before the site had a
	 * private directory it could use -- is moved across, files and all,
	 * the first time it is asked for; if it cannot be moved it stays where
	 * its files are.
	 *
	 * @param Folder $folder The folder.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function locate( Folder $folder ): string {
		$public = untrailingslashit( (string) wp_upload_dir()['basedir'] ) . '/' . $folder->relative();
		$base   = self::base();

		if ( '' === $base ) {
			return $public;
		}

		$private = $base . '/' . $folder->relative();

		if ( is_dir( $private ) || ! is_dir( $public ) ) {
			return $private;
		}

		return self::move( $public, $private ) ? $private : $public;
	}

	/**
	 * Move a directory, on one disk.
	 *
	 * @param string $from Where it is.
	 * @param string $to   Where it goes; not there yet.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function move( string $from, string $to ): bool {
		if ( ! wp_mkdir_p( dirname( $to ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- a directory moved whole, atomically; across disks it fails, and the files stay where they are.
		return @rename( $from, $to ) && is_dir( $to );
	}

	/**
	 * Whether a path is a directory or inside it.
	 *
	 * @param string $path      The path.
	 * @param string $directory The directory.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function inside( string $path, string $directory ): bool {
		return $path === $directory || str_starts_with( $path . '/', $directory . '/' );
	}

	/**
	 * Whether PHP may look at a path at all: inside `open_basedir`, where
	 * one is set. Outside it, even is_dir() warns.
	 *
	 * @param string $path The path.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function reachable( string $path ): bool {
		$allowed = (string) ini_get( 'open_basedir' );

		if ( '' === $allowed ) {
			return true;
		}

		foreach ( explode( PATH_SEPARATOR, $allowed ) as $base ) {
			$base = untrailingslashit( wp_normalize_path( $base ) );

			if ( '' !== $base && self::inside( $path, $base ) ) {
				return true;
			}
		}

		return false;
	}
}
