<?php
/**
 * Remove
 *
 * @package     SugarCommerce\Storage
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.1.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Folders;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use SugarCommerce\Storage\Files\Path;
use UnexpectedValueException;

/**
 * Deleting a folder and everything in it, without leaving it.
 *
 * Every plugin that keeps files writes the same uninstall loop -- walk the
 * tree, unlink the files, rmdir the directories -- and it is the most
 * dangerous dozen lines it has. A path built from an empty option is the
 * uploads folder; a symlink in the tree leads into somebody else's files;
 * a `..` that was never cleaned is the site. This is that loop, once, with
 * the refusals written down:
 *
 * - The folder must be inside the root it is given, after `..` and
 *   symlinks are resolved -- and not the root itself.
 * - Never `/`, ABSPATH, WP_CONTENT_DIR, the uploads folder, the private
 *   directory ({@see PrivateRoot}), or any folder one of those is inside.
 * - A symlink is never followed: the link is deleted, what it points at
 *   is not. A folder that is itself a symlink is refused.
 *
 * @since 1.1.0
 */
final class Remove {

	/**
	 * Delete a folder and everything in it.
	 *
	 *     Remove::tree( $uploads . '/my-plugin', $uploads );
	 *     Remove::tree( dirname( $folder->path() ), PrivateRoot::base() );
	 *
	 * @param string $path The folder to delete.
	 * @param string $root The folder it must be inside. It is never deleted
	 *                     itself.
	 *
	 * @return bool True when the folder is gone, or was never there. False
	 *              when it was refused, the root is not a folder, or
	 *              something in it could not be deleted -- then whatever
	 *              could be is gone.
	 * @since 1.1.0
	 */
	public static function tree( string $path, string $root ): bool {
		if ( '' === trim( $path ) || '' === trim( $root ) || str_contains( $path, "\0" ) || str_contains( $root, "\0" ) ) {
			return false;
		}

		// Checked before it is resolved: realpath() would answer with what
		// the link points at, and that is somebody else's folder.
		if ( is_link( rtrim( $path, '/\\' ) ) ) {
			return false;
		}

		// A root that is not there is a mistake in the caller, not a folder
		// already deleted.
		if ( ! is_dir( $root ) ) {
			return false;
		}

		if ( ! file_exists( $path ) ) {
			return true;
		}

		$resolved = self::allowed( $path, $root );

		if ( null === $resolved ) {
			return false;
		}

		return self::empty_folder( $resolved ) && self::rmdir( $resolved );
	}

	/**
	 * The folder resolved, when it may be deleted.
	 *
	 * @param string $path The folder.
	 * @param string $root The folder it must be inside.
	 *
	 * @return string|null Null when it is refused.
	 * @since 1.1.0
	 */
	private static function allowed( string $path, string $root ): ?string {
		$resolved = Path::within( $root, $path );
		$base     = realpath( $root );

		if ( null === $resolved || false === $base || ! is_dir( $resolved ) ) {
			return null;
		}

		// Inside, not the root itself.
		if ( Path::normalize( $base ) === $resolved ) {
			return null;
		}

		foreach ( self::protected_folders() as $kept ) {
			// The folder is one that must stay, or holds one.
			if ( $kept === $resolved || str_starts_with( $kept . '/', rtrim( $resolved, '/' ) . '/' ) ) {
				return null;
			}
		}

		return $resolved;
	}

	/**
	 * The folders never deleted, nor anything that holds them, resolved.
	 *
	 * @return array<int, string>
	 * @since 1.1.0
	 */
	private static function protected_folders(): array {
		$folders = [ '/' ];

		$candidates = [
			defined( 'ABSPATH' ) ? (string) ABSPATH : '',
			defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : '',
			function_exists( 'wp_upload_dir' ) ? (string) ( wp_upload_dir( null, false )['basedir'] ?? '' ) : '',
			PrivateRoot::wanted(),
		];

		foreach ( $candidates as $candidate ) {
			$real = '' === $candidate ? false : realpath( $candidate );

			if ( false !== $real ) {
				$folders[] = Path::normalize( $real );
			}
		}

		return $folders;
	}

	/**
	 * Delete everything in a folder, deepest first, never following a link.
	 *
	 * @param string $path The folder, resolved.
	 *
	 * @return bool Whether everything went.
	 * @since 1.1.0
	 */
	private static function empty_folder( string $path ): bool {
		try {
			// Without FOLLOW_SYMLINKS a linked directory is a leaf: it is
			// listed, never walked into.
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);

			$clean = true;

			foreach ( $items as $item ) {
				$clean = self::delete( $item ) && $clean;
			}

			return $clean;
		} catch ( UnexpectedValueException ) {
			// A folder in the tree that cannot be read.
			return false;
		}
	}

	/**
	 * Delete one entry: a link or a file unlinked, a folder removed.
	 *
	 * @param SplFileInfo $item The entry.
	 *
	 * @return bool Whether it is gone.
	 * @since 1.1.0
	 */
	private static function delete( SplFileInfo $item ): bool {
		$name = $item->getPathname();

		if ( $item->isLink() || ! $item->isDir() ) {
			// unlink() on a link removes the link, never what it points at.
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() runs a filter that may hand back another path; this one has been checked.
			return @unlink( $name ) || ! ( file_exists( $name ) || is_link( $name ) );
		}

		return self::rmdir( $name );
	}

	/**
	 * Remove an empty folder.
	 *
	 * @param string $path The folder.
	 *
	 * @return bool Whether it is gone.
	 * @since 1.1.0
	 */
	private static function rmdir( string $path ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- a folder checked to be inside its root; a failure is the answer, not a warning.
		return @rmdir( $path ) || ! is_dir( $path );
	}
}
