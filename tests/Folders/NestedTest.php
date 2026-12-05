<?php
/**
 * Folders kept under one guarded root.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Tests\Folders;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Storage\Files\Path;
use SugarCommerce\Storage\Folders\Folder;
use SugarCommerce\Storage\Folders\Folders;
use SugarCommerce\Storage\Folders\Rules;

/**
 * A plugin with several private folders puts them under one root: the
 * root has the .htaccess and the one nginx location, and each folder
 * inside it has index files of its own.
 */
final class NestedTest extends TestCase {

	/**
	 * Where uploads are pretended to be.
	 *
	 * @var string
	 */
	private string $uploads = '';

	/**
	 * A clean uploads directory and registry per test.
	 */
	protected function setUp(): void {
		wp_test_reset();
		Folders::forget();

		$this->uploads              = (string) realpath( sys_get_temp_dir() ) . '/pf-' . bin2hex( random_bytes( 4 ) );
		$GLOBALS['wp_test_uploads'] = $this->uploads;

		mkdir( $this->uploads, 0o777, true );
	}

	/**
	 * Take it away again.
	 */
	protected function tearDown(): void {
		Folders::forget();
		$this->remove( $this->uploads );
	}

	/**
	 * Remove a directory and everything in it.
	 *
	 * @param string $path The directory.
	 *
	 * @return void
	 */
	private function remove( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		foreach ( (array) scandir( $path ) as $entry ) {
			if ( in_array( $entry, [ '.', '..' ], true ) ) {
				continue;
			}

			$child = $path . '/' . $entry;

			is_dir( $child ) ? $this->remove( $child ) : unlink( $child );
		}

		rmdir( $path );
	}

	/**
	 * The root and one folder inside it.
	 *
	 * @return array{0: Folder, 1: Folder}
	 */
	private function pair(): array {
		$root  = Folders::register( 'shop_private', [
			'path' => 'shop/private',
			'dated' => false,
		] );
		$files = Folders::register( 'shop_files', [
			'path' => 'shop/private/files',
			'within' => 'shop_private',
		] );

		$this->assertInstanceOf( Folder::class, $root );
		$this->assertInstanceOf( Folder::class, $files );

		return [ $root, $files ];
	}

	/**
	 * A folder is where its path says, not where its identifier would be.
	 */
	public function test_a_path_places_the_folder(): void {
		[ $root, $files ] = $this->pair();

		$this->assertSame( 'shop/private', $root->relative() );
		$this->assertSame( $this->uploads . '/shop/private/files', $files->path() );
		$this->assertStringEndsWith( '/uploads/shop/private/files', $files->url() );
		$this->assertMatchesRegularExpression( '#/shop/private/files/\d{4}/\d{2}$#', $files->path( true ) );
	}

	/**
	 * Without a path, a folder is its identifier, directly under uploads --
	 * as every folder was before there were paths.
	 */
	public function test_without_a_path_the_identifier_is_the_directory(): void {
		$folder = Folders::register( 'loginactivity_sugarcommerce_exports' );

		$this->assertSame( 'loginactivity_sugarcommerce_exports', $folder?->relative() );
		$this->assertSame( $this->uploads . '/loginactivity_sugarcommerce_exports', $folder?->path() );
	}

	/**
	 * A path cannot lead out of uploads.
	 */
	public function test_a_path_cannot_escape_uploads(): void {
		foreach ( [ '../../etc', '/shop/../../private', '..\\..\\windows', "shop/\0/x" ] as $given ) {
			$folder = Folders::register( 'escape', [ 'path' => $given ] );

			$this->assertStringStartsWith( $this->uploads . '/', (string) $folder?->path(), $given );
			$this->assertStringNotContainsString( '..', (string) $folder?->path(), $given );
		}

		$this->assertSame( 'shop/private', Path::directories( '/shop//private/' ) );
		$this->assertSame( '', Path::directories( '../..' ) );
	}

	/**
	 * Only the root gets the .htaccess; the folder inside it gets index
	 * files, and the root is guarded first.
	 */
	public function test_the_root_is_guarded_once(): void {
		[ $root, $files ] = $this->pair();

		$this->assertTrue( $files->protect() );

		$this->assertFileExists( $root->path() . '/.htaccess' );
		$this->assertFileExists( $root->path() . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $root->path() . '/.htaccess' ) );

		$this->assertFileExists( $files->path() . '/index.php' );
		$this->assertFileDoesNotExist( $files->path() . '/.htaccess' );

		$this->assertTrue( $files->has_guard_files() );
	}

	/**
	 * A folder inside a root whose .htaccess has gone is not guarded.
	 */
	public function test_the_roots_htaccess_is_what_counts(): void {
		[ $root, $files ] = $this->pair();

		$files->protect();
		unlink( $root->path() . '/.htaccess' );

		$this->assertFalse( $files->has_guard_files() );
	}

	/**
	 * Every folder inside the root has the root's rules: one location.
	 */
	public function test_nginx_is_given_one_location(): void {
		[ $root, $files ] = $this->pair();

		$rules = $files->rules_for_server( false );

		$this->assertSame( $root->rules_for_server( false ), $rules );
		$this->assertStringContainsString( 'location ^~ /wp-content/uploads/shop/private/ {', $rules );
		$this->assertStringNotContainsString( '/files/', $rules );
	}

	/**
	 * The internal location is an alias of uploads, because what Delivery
	 * puts after it is the whole path below uploads.
	 */
	public function test_the_internal_location_aliases_uploads(): void {
		[ , $files ] = $this->pair();

		$rules = $files->rules_for_server();

		$this->assertStringContainsString( 'location ' . Rules::internal_location() . ' {', $rules );
		$this->assertStringContainsString( 'alias ' . $this->uploads . '/;', $rules );
	}

	/**
	 * An upload for the folder lands at its path.
	 */
	public function test_an_upload_lands_at_the_path(): void {
		$folder  = Folders::register(
			'shop_files',
			[
				'path'       => 'shop/private/files',
				'upload_for' => static fn(): bool => true,
			]
		);
		$uploads = $folder?->filter_upload_dir(
			[
				'basedir' => $this->uploads,
				'baseurl' => 'https://example.test/u',
				'subdir'  => '/2026/08',
				'path'    => 'x',
				'url'     => 'y',
			]
		);

		$this->assertMatchesRegularExpression( '#^/shop/private/files/\d{4}/\d{2}$#', (string) ( $uploads['subdir'] ?? '' ) );
		$this->assertStringStartsWith( $this->uploads . '/shop/private/files/', (string) ( $uploads['path'] ?? '' ) );
	}

	/**
	 * A folder `within` one that is not registered stands on its own.
	 */
	public function test_an_unknown_root_is_no_root(): void {
		$folder = Folders::register( 'orphan', [ 'within' => 'nothing' ] );

		$this->assertNull( $folder?->parent() );

		$folder?->protect();

		$this->assertFileExists( (string) $folder?->path() . '/.htaccess' );
	}
}
