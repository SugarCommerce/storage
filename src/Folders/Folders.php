<?php
/**
 * Folders
 *
 * @package     SugarCommerce\Storage
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Folders;

/**
 * The registered folders, the hooks they share, and the calls a download
 * endpoint makes.
 *
 * Static methods rather than the global functions this used to define:
 * every plugin bundles its own prefixed copy, and a global function only one
 * of them can declare would be whichever copy loaded first.
 *
 *     Folders::register( 'downloads', [
 *         'public_extensions' => [ 'jpg', 'png' ],
 *         'upload_for'        => [ 'product' ],
 *     ] );
 *
 *     Folders::deliver( 'downloads', $order->file_path, [ 'filename' => $name ] );
 *
 * @since 1.0.0
 */
final class Folders {

	/**
	 * The folders, by identifier.
	 *
	 * @var array<string, Folder>
	 */
	private static array $folders = [];

	/**
	 * Whether the shared hooks are attached.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Register a folder.
	 *
	 * @param string               $id     Its identifier: its directory name too,
	 *                                     unless `path` gives one.
	 * @param array<string, mixed> $config Its configuration: `path` for where
	 *                                     it is under uploads, `within` for
	 *                                     the folder whose guard covers it.
	 *
	 * @return Folder|null Null when the identifier is not one.
	 * @since 1.0.0
	 */
	public static function register( string $id, array $config = [] ): ?Folder {
		$folder = new Folder( $id, $config );

		if ( '' === $folder->id() ) {
			return null;
		}

		self::hook();

		self::$folders[ $folder->id() ] = $folder;

		if ( [] !== (array) $folder->get( 'upload_for', [] ) ) {
			add_filter( 'upload_dir', [ $folder, 'filter_upload_dir' ] );
		}

		return $folder;
	}

	/**
	 * Attach the hooks every folder shares, once.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private static function hook(): void {
		if ( self::$hooked ) {
			return;
		}

		self::$hooked = true;

		add_action( 'admin_init', [ __CLASS__, 'protect_all' ] );
		add_filter( 'site_status_tests', [ SiteHealth::class, 'tests' ] );
	}

	/**
	 * Write the guard files for every folder that asked.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public static function protect_all(): void {
		foreach ( self::$folders as $folder ) {
			if ( $folder->get( 'auto_protect', true ) ) {
				$folder->protect();
			}
		}
	}

	/**
	 * A registered folder.
	 *
	 * @param string $id Its identifier.
	 *
	 * @return Folder|null
	 * @since 1.0.0
	 */
	public static function get( string $id ): ?Folder {
		return self::$folders[ sanitize_key( $id ) ] ?? null;
	}

	/**
	 * Every registered folder.
	 *
	 * @return array<string, Folder>
	 * @since 1.0.0
	 */
	public static function all(): array {
		return self::$folders;
	}

	/**
	 * Forget one, or all of them.
	 *
	 * @param string $id Its identifier, or empty for all.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public static function forget( string $id = '' ): void {
		if ( '' === $id ) {
			self::$folders = [];

			return;
		}

		unset( self::$folders[ sanitize_key( $id ) ] );
	}

	/**
	 * Send a file out of a protected folder.
	 *
	 * The path is resolved inside the folder, so a value that came from a
	 * request cannot be made to point at wp-config.php. Whether *this person*
	 * may have the file is the caller's question and this does not ask it.
	 *
	 * Exits when it finds the file. Returns false when it does not, so a
	 * caller can say something better than a 404.
	 *
	 * @param string               $id       The folder's identifier.
	 * @param string               $relative Where the file is inside it.
	 * @param array<string, mixed> $options  As Delivery::send() takes them.
	 *
	 * @return false
	 * @since 1.0.0
	 */
	public static function deliver( string $id, string $relative, array $options = [] ): bool {
		$folder = self::get( $id );
		$path   = $folder?->file( $relative );

		if ( null === $folder || null === $path ) {
			return false;
		}

		// Outside the web root the server has no address for it: X-Sendfile
		// would need a rule of its own, so PHP reads it.
		Delivery::send( $path, $folder->is_outside_web_root() ? [ 'server' => false ] + $options : $options );
	}

	/**
	 * Whether the server actually refuses files in a folder.
	 *
	 * Asked over HTTP against a file written for the purpose, and cached for
	 * an hour. Checking that an .htaccess exists tells you an .htaccess
	 * exists. False for a folder that is not registered.
	 *
	 * @param string $id    The folder's identifier.
	 * @param bool   $force Ask again rather than using the cached answer.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function is_protected( string $id, bool $force = false ): bool {
		return (bool) self::get( $id )?->is_protected( $force );
	}

	/**
	 * The configuration a server needs that cannot be configured from PHP.
	 *
	 * nginx has no per-directory file, so an .htaccess achieves nothing
	 * there. This is the text to give whoever administers the server.
	 *
	 * @param string $id The folder's identifier.
	 *
	 * @return string '' for a folder that is not registered.
	 * @since 1.0.0
	 */
	public static function server_rules( string $id ): string {
		return self::get( $id )?->rules_for_server() ?? '';
	}
}
