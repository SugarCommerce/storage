<?php
/**
 * Folder
 *
 * @package     SugarCommerce\Storage
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Folders;

use SugarCommerce\Storage\Files\Filename;
use SugarCommerce\Storage\Files\Path;
use SugarCommerce\Storage\Utils\Runtime;
use WP_Error;

/**
 * A directory under uploads that the web server is told to refuse -- or,
 * registered `private`, one outside the web root ({@see PrivateRoot}),
 * where no address reaches it.
 *
 * Two things it does that are worth stating.
 *
 * **It resolves a file rather than trusting one.** `file( $relative )` puts
 * the candidate through realpath and confirms it is inside this folder, so
 * the ordinary way to serve a download cannot be made to serve wp-config.php.
 * The unsafe call has to be written out in full and says so.
 *
 * **It does not claim to have protected an nginx site.** There is no
 * per-directory configuration file on nginx, so writing an .htaccess there
 * achieves nothing — and reporting success is worse than reporting nothing,
 * because somebody stops looking. `rules_for_server()` hands back the text to
 * paste in, and `is_protected()` asks the site over HTTP rather than checking
 * that a file exists.
 *
 * @since 1.0.0
 */
final class Folder {

	/**
	 * Its identifier: its directory name too, unless `path` says otherwise.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * Where it is under uploads, without slashes at either end.
	 *
	 * @var string
	 */
	private string $relative;

	/**
	 * Its configuration.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * A folder under uploads, with its configuration filled in from the
	 * defaults.
	 *
	 * @param string               $id     Its identifier.
	 * @param array<string, mixed> $config Its configuration.
	 * @since 1.0.0
	 */
	public function __construct( string $id, array $config = [] ) {
		// sanitize_key(), so a folder called '../../..' is a folder called
		// nothing rather than the site root.
		$this->id     = sanitize_key( $id );
		$this->config = array_merge(
			[
				// Extensions the server keeps serving directly. A store that
				// sells images wants the preview public and the full-size
				// file behind the download endpoint.
				'public_extensions' => [],

				// Organise uploads into year/month, as WordPress does.
				'dated'             => true,

				// Write the guard files on admin_init.
				'auto_protect'      => true,

				// Post types whose uploads land here.
				'upload_for'        => [],

				// Where it is under uploads: `shop/private/files`. Empty
				// for a directory named after its identifier, directly
				// under uploads.
				'path'              => '',

				// The identifier of a registered folder this one is
				// inside, whose guard covers it: it is given index files
				// of its own, and that folder's .htaccess and nginx rule
				// do the refusing, once for all of them.
				'within'            => '',

				// Kept outside the web root when the site has somewhere
				// to keep it ({@see PrivateRoot}), for files nobody should
				// have by address at all. Under uploads, guarded, when it
				// has not, and Site Health says so.
				'private'           => false,

				// What the folder holds, in words, for Site Health.
				'label'             => '',
			],
			$config
		);

		$relative       = Path::directories( (string) $this->config['path'] );
		$this->relative = '' !== $relative ? $relative : $this->id;
	}

	/**
	 * Its identifier.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Where it is under uploads: `downloads`, or `shop/private/files`.
	 *
	 * @since 1.5.0
	 *
	 * @return string
	 */
	public function relative(): string {
		return $this->relative;
	}

	/**
	 * The registered folder whose guard covers this one, if it is inside one.
	 *
	 * @since 1.5.0
	 *
	 * @return Folder|null
	 */
	public function parent(): ?Folder {
		$within = (string) $this->config['within'];
		$parent = '' !== $within ? Folders::get( $within ) : null;

		return $parent instanceof self && $parent !== $this ? $parent : null;
	}

	/**
	 * One configuration value.
	 *
	 * @param string $key      The key.
	 * @param mixed  $fallback Returned when it is not set.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		return $this->config[ $key ] ?? $fallback;
	}

	/**
	 * Where it is on disk.
	 *
	 * @param bool $dated Whether to include this month's subdirectory.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function path( bool $dated = false ): string {
		$path = (bool) $this->config['private'] ? PrivateRoot::locate( $this ) : trailingslashit( (string) wp_upload_dir()['basedir'] ) . $this->relative;

		return $dated ? $path . '/' . $this->period() : $path;
	}

	/**
	 * Where it is as a URL.
	 *
	 * Not a URL anything can be fetched from — that is the point of the
	 * folder — but the base a server rule is written against.
	 *
	 * @param bool $dated Whether to include this month's subdirectory.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function url( bool $dated = false ): string {
		$uploads = wp_upload_dir();
		$url     = trailingslashit( (string) $uploads['baseurl'] ) . $this->relative;

		return $dated ? $url . '/' . $this->period() : $url;
	}

	/**
	 * This month, as WordPress writes it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function period(): string {
		return (string) current_time( 'Y/m' );
	}

	/**
	 * Resolve a file inside this folder.
	 *
	 * The only way anything should be turning a request into a path. The
	 * candidate goes through realpath and is confirmed to be inside here,
	 * so `../../../wp-config.php`, a symlink out, a null byte and `phar://`
	 * all come back as null rather than as a file.
	 *
	 * @param string $relative Where the file is, relative to this folder.
	 *
	 * @return string|null The resolved path, or null when it is not in here.
	 * @since 1.0.0
	 */
	public function file( string $relative ): ?string {
		return Path::within( $this->path(), $relative );
	}

	/**
	 * Put a file that is on this disk into the folder, under a name of its own.
	 *
	 * For a file that arrived some other way than an upload form: fetched
	 * from an address, or copied from a path on the server by a command.
	 * The name is the one the file is to be known by, not the temporary
	 * one it has now -- it is cleaned to one segment, refused when any part
	 * of it is an executable's extension ({@see Filename::refusal()}), and
	 * numbered when the folder already has a file called that, so nothing
	 * is written over. Into this month's directory when the folder is
	 * dated.
	 *
	 * Moved, unless asked to copy: a source somebody else still needs --
	 * a file on the server named by a command -- is copied.
	 *
	 * @since 1.3.0
	 *
	 * @param string $source Where the file is now.
	 * @param string $name   What it is to be called.
	 * @param bool   $copy   Copy it, leaving the source where it is.
	 *
	 * @return string|WP_Error Where it is now, relative to this folder
	 *                         (`2026/12/drums.zip`), or why it is not.
	 */
	public function import( string $source, string $name, bool $copy = false ): string|WP_Error {
		if ( ! is_file( $source ) || ! is_readable( $source ) ) {
			return new WP_Error( 'storage_import_missing', __( 'The file to store could not be read.', 'sugarcommerce' ) );
		}

		$name    = sanitize_file_name( Filename::basename( str_replace( '\\', '/', $name ) ) );
		$refusal = Filename::refusal( $name );

		if ( '' !== $refusal ) {
			return new WP_Error( 'storage_import_refused', $refusal );
		}

		$dated = (bool) $this->config['dated'];

		if ( ! $this->create( $dated ) ) {
			return new WP_Error( 'storage_import_unwritable', __( 'The folder could not be created.', 'sugarcommerce' ) );
		}

		$directory = $this->path( $dated );
		$name      = self::free_name( $directory, $name );
		$target    = $directory . '/' . $name;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- a move on one disk, atomic (WP_Filesystem's is a copy and a delete); a move across disks fails, and is a copy instead.
		$moved = $copy ? copy( $source, $target ) : ( @rename( $source, $target ) || ( copy( $source, $target ) && self::unlink( $source ) ) );

		if ( ! $moved || ! is_file( $target ) ) {
			return new WP_Error( 'storage_import_unwritable', __( 'The file could not be written to the folder.', 'sugarcommerce' ) );
		}

		// What WordPress gives an upload: the directory's permissions,
		// without execute.
		$stat = @stat( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a directory just made is there; no permissions is no chmod.

		if ( is_array( $stat ) ) {
			chmod( $target, $stat['mode'] & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- as wp_handle_upload() does.
		}

		return ( $dated ? $this->period() . '/' : '' ) . $name;
	}

	/**
	 * A name nothing in a directory has yet: `drums.zip`, then `drums-1.zip`.
	 *
	 * @param string $directory The directory.
	 * @param string $name      The name wanted.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function free_name( string $directory, string $name ): string {
		$extension = Filename::extension( $name );
		$stem      = '' === $extension ? $name : substr( $name, 0, -( strlen( $extension ) + 1 ) );
		$candidate = $name;

		for ( $n = 1; file_exists( $directory . '/' . $candidate ); $n++ ) {
			$candidate = $stem . '-' . $n . ( '' === $extension ? '' : '.' . $extension );
		}

		return $candidate;
	}

	/**
	 * Remove a file that has been copied elsewhere.
	 *
	 * @param string $path The file.
	 *
	 * @return bool Always true: the copy is what mattered.
	 * @since 1.0.0
	 */
	private static function unlink( string $path ): bool {
		wp_delete_file( $path );

		return true;
	}

	/**
	 * Make the directory, if it is not there.
	 *
	 * @param bool $dated Whether to make this month's subdirectory too.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function create( bool $dated = false ): bool {
		$path = $this->path( $dated && (bool) $this->config['dated'] );

		return is_dir( $path ) || wp_mkdir_p( $path );
	}

	/**
	 * Write the guard files.
	 *
	 * @param bool $force Rewrite them even if they look current.
	 *
	 * @return bool|WP_Error True when they are there, an error saying why not.
	 * @since 1.0.0
	 */
	public function protect( bool $force = false ): bool|WP_Error {
		return Guard::apply( $this, $force );
	}

	/**
	 * Take them away again. For uninstalling.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function unprotect(): bool {
		return Guard::remove( $this );
	}

	/**
	 * Whether the guard files are there.
	 *
	 * Which is not the same as whether the folder is protected — see
	 * is_protected(), which asks the site.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function has_guard_files(): bool {
		return Guard::present( $this );
	}

	/**
	 * Whether the server actually refuses a file in here.
	 *
	 * Asked over HTTP, against a file written for the purpose, because that
	 * is the only question that matters and the only one with a true answer.
	 * Checking that an .htaccess exists tells you an .htaccess exists.
	 *
	 * The answer is cached: it is a request to the site's own front end, and
	 * making one on every admin page load would be its own problem.
	 *
	 * @param bool $force Ask again rather than using the cached answer.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_protected( bool $force = false ): bool {
		return $this->is_outside_web_root() || 'refused' === $this->exposure( $force );
	}

	/**
	 * Whether it is kept outside the web root, where no address reaches it.
	 *
	 * False for a `private` folder the site had nowhere to put but uploads.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_outside_web_root(): bool {
		$base = (bool) $this->config['private'] ? PrivateRoot::base() : '';

		return '' !== $base && str_starts_with( wp_normalize_path( $this->path() ) . '/', $base . '/' );
	}

	/**
	 * Whether the server hands a file in here to anybody who asks.
	 *
	 * The other side of is_protected(), and not its opposite: a site that
	 * could not be asked -- a loopback request refused, a local name PHP
	 * cannot resolve -- is neither. True only when the bytes came back, so
	 * a warning drawn from it is never a false alarm.
	 *
	 * @since 1.4.0
	 *
	 * @param bool $force Ask again rather than using the cached answer.
	 *
	 * @return bool
	 */
	public function is_public( bool $force = false ): bool {
		return ! $this->is_outside_web_root() && 'public' === $this->exposure( $force );
	}

	/**
	 * What the site did when asked for a file in here, cached for an hour.
	 *
	 * @param bool $force Ask again rather than using the cached answer.
	 *
	 * @return string `refused`, `public` or `unknown`.
	 * @since 1.0.0
	 */
	private function exposure( bool $force ): string {
		$key = Runtime::key( 'exposure_' . $this->id );

		if ( ! $force ) {
			$cached = get_transient( $key );

			if ( in_array( $cached, [ 'refused', 'public', 'unknown' ], true ) ) {
				return $cached;
			}
		}

		$found  = Guard::probe( $this );
		$answer = null === $found ? 'unknown' : ( $found ? 'public' : 'refused' );

		set_transient( $key, $answer, HOUR_IN_SECONDS );

		return $answer;
	}

	/**
	 * The server configuration this folder needs, for a server that cannot
	 * be configured from PHP.
	 *
	 * A folder inside another one has that folder's rules: one location
	 * refuses them all.
	 *
	 * @param bool $internal With the internal location X-Accel-Redirect
	 *                       needs; without it for rules that are one of
	 *                       several folders'.
	 *
	 * @return string '' for a folder outside the web root, which needs none.
	 * @since 1.0.0
	 */
	public function rules_for_server( bool $internal = true ): string {
		if ( $this->is_outside_web_root() ) {
			return '';
		}

		$parent = $this->parent();

		if ( null !== $parent ) {
			return $parent->rules_for_server( $internal );
		}

		return Rules::nginx(
			(string) wp_upload_dir()['basedir'],
			(string) wp_parse_url( $this->url(), PHP_URL_PATH ),
			(array) $this->config['public_extensions'],
			$internal
		);
	}

	/**
	 * Send uploads for the configured post types in here.
	 *
	 * @param array<string, string> $uploads What WordPress was going to do.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public function filter_upload_dir( array $uploads ): array {
		if ( ! $this->wants_this_upload() ) {
			return $uploads;
		}

		$subdir = '/' . $this->relative . ( (bool) $this->config['dated'] ? '/' . $this->period() : '' );

		$uploads['subdir'] = $subdir;
		$uploads['path']   = (string) $uploads['basedir'] . $subdir;
		$uploads['url']    = (string) $uploads['baseurl'] . $subdir;

		return $uploads;
	}

	/**
	 * Whether the upload happening now belongs in here.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private function wants_this_upload(): bool {
		$wanted = $this->config['upload_for'];

		if ( is_callable( $wanted ) ) {
			return (bool) call_user_func( $wanted );
		}

		$wanted = array_filter( (array) $wanted );

		if ( [] === $wanted ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to an integer on this line, which is stricter than any sanitizer; core verified the upload before this filter runs.
		$post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;

		return 0 !== $post_id && in_array( get_post_type( $post_id ), $wanted, true );
	}
}
