<?php
/**
 * Deleting a folder and everything in it, without leaving it.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Tests\Folders;

use SugarCommerce\Storage\Folders\Remove;
use SugarCommerce\Storage\Utils\Runtime;
use PHPUnit\Framework\TestCase;

/**
 * The uninstall loop every plugin writes, with its refusals.
 */
final class RemoveTest extends TestCase {

	/**
	 * A scratch directory for this test, resolved.
	 *
	 * @var string
	 */
	private string $root = '';

	/**
	 * Uploads, inside the scratch directory.
	 *
	 * @var string
	 */
	private string $uploads = '';

	protected function setUp(): void {
		wp_test_reset();

		$this->root    = (string) realpath( sys_get_temp_dir() ) . '/rm-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';

		mkdir( $this->uploads, 0o777, true );

		$GLOBALS['wp_test_uploads'] = $this->uploads;

		// The private directory, somewhere of its own.
		$private = $this->root . '/private';
		$GLOBALS['wp_test_hooks'][ Runtime::hook( 'private_dir' ) ] = [ static fn(): string => $private ];
	}

	protected function tearDown(): void {
		$this->scrub( $this->root );
	}

	/**
	 * A folder, its files and its subfolders go; what is beside it stays.
	 */
	public function test_a_folder_and_everything_in_it_goes(): void {
		$folder = $this->uploads . '/my-plugin';

		mkdir( $folder . '/a/b', 0o777, true );
		file_put_contents( $folder . '/one.txt', '1' );
		file_put_contents( $folder . '/a/two.txt', '2' );
		file_put_contents( $folder . '/a/b/.hidden', '3' );
		file_put_contents( $this->uploads . '/kept.txt', 'kept' );

		$this->assertTrue( Remove::tree( $folder, $this->uploads ) );
		$this->assertDirectoryDoesNotExist( $folder );
		$this->assertFileExists( $this->uploads . '/kept.txt' );
		$this->assertDirectoryExists( $this->uploads );
	}

	/**
	 * A trailing slash and `..` that stays inside are the same folder.
	 */
	public function test_the_path_is_resolved_first(): void {
		mkdir( $this->uploads . '/my-plugin/sub', 0o777, true );

		$this->assertTrue( Remove::tree( $this->uploads . '/my-plugin/sub/../', $this->uploads ) );
		$this->assertDirectoryDoesNotExist( $this->uploads . '/my-plugin' );
	}

	/**
	 * A folder that is not there is already gone.
	 */
	public function test_a_missing_folder_is_gone_already(): void {
		$this->assertTrue( Remove::tree( $this->uploads . '/never-made', $this->uploads ) );
	}

	/**
	 * A symlink in the tree is deleted, never followed: what it points at
	 * is somebody else's.
	 */
	public function test_a_link_inside_is_not_followed(): void {
		$outside = $this->root . '/outside';
		$folder  = $this->uploads . '/my-plugin';

		mkdir( $outside );
		mkdir( $folder );
		file_put_contents( $outside . '/precious.txt', 'keep me' );
		symlink( $outside, $folder . '/to-dir' );
		symlink( $outside . '/precious.txt', $folder . '/to-file' );

		$this->assertTrue( Remove::tree( $folder, $this->uploads ) );
		$this->assertDirectoryDoesNotExist( $folder );
		$this->assertFileExists( $outside . '/precious.txt' );
	}

	/**
	 * A folder that is itself a symlink is refused, so the link cannot
	 * lead the delete somewhere else.
	 */
	public function test_a_folder_that_is_a_link_is_refused(): void {
		$inside = $this->uploads . '/real';

		mkdir( $inside );
		file_put_contents( $inside . '/file.txt', 'x' );
		symlink( $inside, $this->uploads . '/link' );

		$this->assertFalse( Remove::tree( $this->uploads . '/link', $this->uploads ) );
		$this->assertFalse( Remove::tree( $this->uploads . '/link/', $this->uploads ) );
		$this->assertFileExists( $inside . '/file.txt' );
	}

	/**
	 * Outside the root -- by `..` or plainly -- is refused, as is the root
	 * itself.
	 */
	public function test_outside_the_root_is_refused(): void {
		$root    = $this->uploads . '/my-plugin';
		$outside = $this->uploads . '/other-plugin';

		mkdir( $root );
		mkdir( $outside );

		$this->assertFalse( Remove::tree( $outside, $root ) );
		$this->assertFalse( Remove::tree( $root . '/../other-plugin', $root ) );
		$this->assertFalse( Remove::tree( $root, $root ), 'The root itself.' );
		$this->assertFalse( Remove::tree( $root . '/', $root ), 'The root, with a slash.' );
		$this->assertDirectoryExists( $outside );
		$this->assertDirectoryExists( $root );
	}

	/**
	 * The site's own folders are refused whatever the root, and so is a
	 * folder that holds one.
	 */
	public function test_the_sites_folders_are_refused(): void {
		mkdir( $this->root . '/private', 0o777, true );

		if ( ! is_dir( WP_CONTENT_DIR ) ) {
			mkdir( WP_CONTENT_DIR, 0o777, true );
		}

		$this->assertFalse( Remove::tree( $this->uploads, $this->root ), 'Uploads.' );
		$this->assertFalse( Remove::tree( $this->root . '/private', $this->root ), 'The private directory.' );
		$this->assertFalse( Remove::tree( '/', '/' ), 'The filesystem root.' );
		$this->assertFalse( Remove::tree( rtrim( ABSPATH, '/' ), dirname( ABSPATH ) ), 'ABSPATH.' );
		$this->assertFalse( Remove::tree( WP_CONTENT_DIR, ABSPATH ), 'WP_CONTENT_DIR.' );
		$this->assertFalse( Remove::tree( dirname( ABSPATH ), dirname( ABSPATH, 2 ) ), 'A folder that holds ABSPATH.' );

		$this->assertDirectoryExists( $this->uploads );
		$this->assertDirectoryExists( $this->root . '/private' );
		$this->assertDirectoryExists( ABSPATH );
		$this->assertDirectoryExists( WP_CONTENT_DIR );
	}

	/**
	 * A file is not a folder, and nothing given is nothing done.
	 */
	public function test_nonsense_is_refused(): void {
		file_put_contents( $this->uploads . '/file.txt', 'x' );

		$this->assertFalse( Remove::tree( $this->uploads . '/file.txt', $this->uploads ) );
		$this->assertFileExists( $this->uploads . '/file.txt' );

		$this->assertFalse( Remove::tree( '', $this->uploads ) );
		$this->assertFalse( Remove::tree( $this->uploads . '/x', '' ) );
		$this->assertFalse( Remove::tree( $this->uploads . "/x\0", $this->uploads ) );
		$this->assertFalse( Remove::tree( $this->uploads . '/x', $this->root . '/no-such-root' ) );
	}

	/**
	 * Delete what a test left, links included.
	 *
	 * @param string $path The directory.
	 *
	 * @return void
	 */
	private function scrub( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );

			return;
		}

		if ( ! is_dir( $path ) ) {
			return;
		}

		foreach ( (array) scandir( $path ) as $entry ) {
			if ( ! in_array( $entry, [ '.', '..' ], true ) ) {
				$this->scrub( $path . '/' . $entry );
			}
		}

		rmdir( $path );
	}
}
