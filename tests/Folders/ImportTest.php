<?php
/**
 * Putting a file on this disk into a protected folder.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Tests\Folders;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Storage\Folders\Folder;
use SugarCommerce\Storage\Folders\Folders;
use SugarCommerce\Storage\Files\Inspector;
use WP_Error;

/**
 * A file fetched from an address or named by a command goes into the folder
 * under its own name -- cleaned, never over another, never an executable --
 * and the path that comes back is one the folder resolves.
 */
final class ImportTest extends TestCase {

	/**
	 * Where uploads are pretended to be.
	 *
	 * @var string
	 */
	private string $uploads = '';

	/**
	 * A clean uploads directory, and a scratch one for sources.
	 */
	protected function setUp(): void {
		wp_test_reset();

		$this->uploads              = (string) realpath( sys_get_temp_dir() ) . '/pi-' . bin2hex( random_bytes( 4 ) );
		$GLOBALS['wp_test_uploads'] = $this->uploads;

		mkdir( $this->uploads . '/src', 0o777, true );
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
	 */
	private function remove( string $path ): void {
		foreach ( is_dir( $path ) ? (array) scandir( $path ) : [] as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				is_dir( $path . '/' . $entry ) ? $this->remove( $path . '/' . $entry ) : unlink( $path . '/' . $entry );
			}
		}

		if ( is_dir( $path ) ) {
			rmdir( $path );
		}
	}

	/**
	 * A source file with some bytes in it.
	 *
	 * @param string $bytes What it holds.
	 *
	 * @return string Its path.
	 */
	private function source( string $bytes = "PK\x03\x04zip" ): string {
		$path = $this->uploads . '/src/tmp-' . bin2hex( random_bytes( 3 ) ) . '.tmp';

		file_put_contents( $path, $bytes );

		return $path;
	}

	/**
	 * A registered folder.
	 *
	 * @param array<string, mixed> $config Overrides.
	 *
	 * @return Folder
	 */
	private function folder( array $config = [] ): Folder {
		$folder = Folders::register( 'downloads', $config );

		$this->assertInstanceOf( Folder::class, $folder );

		return $folder;
	}

	/**
	 * Moved in under the name it is to be known by, in this month's
	 * directory, and found again by the path that comes back.
	 */
	public function test_a_file_is_moved_in_under_its_own_name(): void {
		$folder = $this->folder();
		$source = $this->source();

		$stored = $folder->import( $source, 'Drum Kit.zip' );

		$this->assertIsString( $stored );
		$this->assertMatchesRegularExpression( '#^\d{4}/\d{2}/Drum-Kit\.zip$#', $stored );
		$this->assertFileDoesNotExist( $source );
		$this->assertSame( "PK\x03\x04zip", file_get_contents( (string) $folder->file( $stored ) ) );
	}

	/**
	 * A source somebody still needs is copied, not moved.
	 */
	public function test_a_copy_leaves_the_source(): void {
		$source = $this->source();
		$stored = $this->folder( [ 'dated' => false ] )->import( $source, 'kit.zip', true );

		$this->assertSame( 'kit.zip', $stored );
		$this->assertFileExists( $source );
	}

	/**
	 * Nothing already there is written over.
	 */
	public function test_a_name_taken_is_numbered(): void {
		$folder = $this->folder( [ 'dated' => false ] );

		$this->assertSame( 'kit.zip', $folder->import( $this->source( 'one' ), 'kit.zip' ) );
		$this->assertSame( 'kit-1.zip', $folder->import( $this->source( 'two' ), 'kit.zip' ) );
		$this->assertSame( 'kit-2.zip', $folder->import( $this->source( 'three' ), 'kit.zip' ) );
		$this->assertSame( 'one', file_get_contents( (string) $folder->file( 'kit.zip' ) ) );
	}

	/**
	 * A name is one segment: a path in it is not followed out.
	 */
	public function test_a_path_in_the_name_is_not_followed(): void {
		$folder = $this->folder( [ 'dated' => false ] );
		$stored = $folder->import( $this->source(), '../../../secret-notes.zip' );

		$this->assertSame( 'secret-notes.zip', $stored );
		$this->assertNotNull( $folder->file( (string) $stored ) );
	}

	/**
	 * An executable's extension anywhere in the name is refused, and
	 * nothing is written.
	 *
	 * @return void
	 */
	public function test_an_executable_name_is_refused(): void {
		$folder = $this->folder( [ 'dated' => false ] );
		$source = $this->source();

		foreach ( [ 'setup.exe', 'invoice.pdf.exe', 'shell.php' ] as $name ) {
			$refused = $folder->import( $source, $name );

			$this->assertInstanceOf( WP_Error::class, $refused, $name );
			$this->assertSame( 'storage_import_refused', $refused->get_error_code() );
		}

		$this->assertFileExists( $source );
		$this->assertFalse( is_dir( $folder->path() ) && count( (array) scandir( $folder->path() ) ) > 2 );
	}

	/**
	 * A source that is not there is said, not stored.
	 */
	public function test_a_missing_source_is_refused(): void {
		$refused = $this->folder()->import( $this->uploads . '/nothing.zip', 'kit.zip' );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'storage_import_missing', $refused->get_error_code() );
	}

	/**
	 * A file on this disk is inspected by its bytes, under the name it is
	 * to have: an executable called a WAV is blocked, a zip is a zip.
	 */
	public function test_a_file_on_disk_is_inspected(): void {
		$inspector = new Inspector();

		$this->assertSame( 'blocked', $inspector->scan_file( $this->source( "MZ\x90\x00binary" ), 'Master.wav' )->state );
		$this->assertSame( 'ok', $inspector->scan_file( $this->source( "%PDF-1.7\n" ), 'manual.pdf' )->state );
		$this->assertSame( 'flagged', $inspector->scan_file( $this->source( "%PDF-1.7\n" ), 'loop.wav' )->state );
		$this->assertSame( 'blocked', $inspector->scan_file( $this->uploads . '/nothing', 'kit.zip' )->state );
	}
}
