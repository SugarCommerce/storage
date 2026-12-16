<?php
/**
 * Private folders: outside the web root, or under uploads and said so.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Tests\Folders;

use SugarCommerce\Storage\Folders\Folder;
use SugarCommerce\Storage\Folders\Folders;
use SugarCommerce\Storage\Folders\PrivateRoot;
use SugarCommerce\Storage\Folders\SiteHealth;
use SugarCommerce\Storage\Tests\Support\FakeHttp;
use SugarCommerce\Storage\Utils\Runtime;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * An `.htaccess` deny does nothing on nginx. A folder the web server has
 * no address for needs no rule, so a `private` folder is kept outside the
 * web root when the site has somewhere to put it -- and when it has not, it
 * is the guarded uploads folder it always was, and Site Health says so.
 */
final class PrivateTest extends TestCase {

	/**
	 * Uploads, for this test.
	 *
	 * @var string
	 */
	private string $uploads = '';

	/**
	 * A directory outside the web root, for this test.
	 *
	 * @var string
	 */
	private string $private = '';

	protected function setUp(): void {
		wp_test_reset();

		$root          = (string) realpath( sys_get_temp_dir() ) . '/pr-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $root . '/uploads';
		$this->private = $root . '/private';

		$GLOBALS['wp_test_uploads'] = $this->uploads;

		mkdir( $this->uploads, 0o777, true );
	}

	protected function tearDown(): void {
		$this->remove( dirname( $this->uploads ) );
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

		chmod( $path, 0o777 );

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
	 * Point the private directory somewhere.
	 *
	 * @param string $dir The directory, or '' for none.
	 *
	 * @return void
	 */
	private function private_dir( string $dir ): void {
		$GLOBALS['wp_test_hooks'][ Runtime::hook( 'private_dir' ) ] = [ static fn(): string => $dir ];
	}

	/**
	 * A folder registered private.
	 *
	 * @return Folder
	 */
	private function folder(): Folder {
		$folder = Folders::register(
			'certificates',
			[
				'path'    => 'shop/certificates-abc',
				'dated'   => false,
				'private' => true,
				'label'   => 'Certificates',
			]
		);

		$this->assertInstanceOf( Folder::class, $folder );

		return $folder;
	}

	/**
	 * A file to store.
	 *
	 * @return string
	 */
	private function upload(): string {
		$file = dirname( $this->uploads ) . '/upload-' . bin2hex( random_bytes( 3 ) );
		file_put_contents( $file, '%PDF-1.4 a certificate' );

		return $file;
	}

	/* ---------------------------------------------------------------------
	 * Where it goes
	 * ------------------------------------------------------------------ */

	/**
	 * Unasked, `wp-private` one level above the directory the site is served
	 * from -- which, for a WordPress in a subdirectory of its site, is above
	 * ABSPATH's parent.
	 */
	public function test_by_default_it_is_beside_the_web_root(): void {
		$abspath = untrailingslashit( wp_normalize_path( ABSPATH ) );

		$this->assertSame( $abspath, PrivateRoot::web_root() );
		$this->assertSame( dirname( $abspath ) . '/wp-private', PrivateRoot::beside_web_root() );
		$this->assertSame( dirname( $abspath ) . '/wp-private', PrivateRoot::wanted() );

		// WordPress at /site/ of its address: the web root is one up.
		$GLOBALS['wp_test_home_url'] = 'https://example.test/' . basename( $abspath );

		$this->assertSame( dirname( $abspath ), PrivateRoot::web_root() );
		$this->assertSame( dirname( $abspath, 2 ) . '/wp-private', PrivateRoot::beside_web_root() );
	}

	/**
	 * Two sites beside each other -- a shop and its staging copy -- find the
	 * same `wp-private`, and each keeps to its own directory in it.
	 */
	public function test_sites_beside_each_other_do_not_share_a_folder(): void {
		$abspath = untrailingslashit( wp_normalize_path( ABSPATH ) );

		$this->assertSame( dirname( $abspath ) . '/wp-private/site/shop/certificates-abc', $this->folder()->path() );
		$this->assertTrue( $this->folder()->is_outside_web_root() );

		// A copy at /site/ of the shop's own address has the shop's web root.
		$GLOBALS['wp_test_home_url'] = 'https://example.test/' . basename( $abspath );

		$this->assertSame(
			dirname( $abspath, 2 ) . '/wp-private/' . basename( dirname( $abspath ) ) . '-site/shop/certificates-abc',
			$this->folder()->path()
		);
	}

	/**
	 * Every site of a network has the same web root and the same constant.
	 */
	public function test_sites_of_a_network_do_not_share_a_folder(): void {
		$this->private_dir( $this->private );

		$GLOBALS['wp_test_blog_id'] = 1;
		$this->assertSame( $this->private . '/shop/certificates-abc', $this->folder()->path() );

		$GLOBALS['wp_test_blog_id'] = 2;
		$this->assertSame( $this->private . '/sites/2/shop/certificates-abc', $this->folder()->path() );
	}

	/**
	 * A site served from inside another's web root: one level up has an
	 * address on that other site, so it goes above both.
	 */
	public function test_it_is_never_in_another_sites_web_root(): void {
		$abspath = untrailingslashit( wp_normalize_path( ABSPATH ) );
		$main    = dirname( $abspath );
		$index   = $main . '/index.php';

		file_put_contents( $index, '<?php // The main site.' );

		try {
			$this->assertSame( dirname( $main ) . '/wp-private', PrivateRoot::beside_web_root() );
			$this->assertSame( dirname( $main ) . '/wp-private/' . basename( $main ) . '-site/shop/certificates-abc', $this->folder()->path() );
		} finally {
			unlink( $index );
		}
	}

	/**
	 * Somewhere writable outside the web root: the folder is there, and
	 * nothing about it needs asking over HTTP or a server rule.
	 */
	public function test_a_private_folder_is_kept_outside_the_web_root(): void {
		$this->private_dir( $this->private );

		$folder = $this->folder();
		$stored = $folder->import( $this->upload(), 'cert.pdf' );

		$this->assertSame( 'cert.pdf', $stored );
		$this->assertSame( $this->private . '/shop/certificates-abc', $folder->path() );
		$this->assertFileExists( $this->private . '/shop/certificates-abc/cert.pdf' );
		$this->assertDirectoryDoesNotExist( $this->uploads . '/shop' );
		$this->assertSame( $this->private . '/shop/certificates-abc/cert.pdf', $folder->file( 'cert.pdf' ) );
		$this->assertNull( $folder->file( '../../../uploads' ), 'Still resolved inside the folder.' );

		$this->assertTrue( $folder->is_outside_web_root() );
		$this->assertTrue( $folder->is_protected( true ) );
		$this->assertFalse( $folder->is_public( true ) );
		$this->assertSame( [], FakeHttp::requests(), 'Nothing to ask the site: it has no address for the folder.' );
		$this->assertSame( '', $folder->rules_for_server() );
		$this->assertFalse( Folders::deliver( 'certificates', '../../etc/passwd' ) );
	}

	/**
	 * Asked for somewhere inside the web root or uploads, somewhere relative,
	 * or somewhere the server cannot write: none of them, and the folder is
	 * the guarded uploads folder.
	 */
	public function test_somewhere_unusable_falls_back_to_uploads(): void {
		mkdir( $this->private, 0o555 );

		foreach ( [ ABSPATH . 'private', $this->uploads . '/private', 'relative/private', $this->private . '/../x', $this->private . '/inner', '' ] as $dir ) {
			$this->private_dir( $dir );

			$this->assertSame( '', PrivateRoot::base(), sprintf( '%s was taken.', $dir ) );

			$folder = $this->folder();

			$this->assertSame( $this->uploads . '/shop/certificates-abc', $folder->path() );
			$this->assertFalse( $folder->is_outside_web_root() );
			$this->assertStringContainsString( 'deny all;', $folder->rules_for_server() );

			Folders::forget();
		}
	}

	/**
	 * Files kept under uploads before the site had a private directory move
	 * across, whole, the first time the folder is asked for.
	 */
	public function test_files_under_uploads_move_across_when_it_can(): void {
		$this->private_dir( '' );

		$folder = $this->folder();
		$stored = $folder->import( $this->upload(), 'cert.pdf' );
		$folder->protect();

		$this->assertFileExists( $this->uploads . '/shop/certificates-abc/cert.pdf' );

		$this->private_dir( $this->private );

		$this->assertSame( $this->private . '/shop/certificates-abc/cert.pdf', $folder->file( $stored ) );
		$this->assertFileExists( $this->private . '/shop/certificates-abc/.htaccess' );
		$this->assertDirectoryDoesNotExist( $this->uploads . '/shop/certificates-abc' );
	}

	/**
	 * Run by root, where everything looks writable, nothing is moved: the
	 * site could not follow.
	 */
	public function test_files_are_only_moved_by_whoever_owns_them(): void {
		$this->private_dir( '' );

		$folder = $this->folder();
		$stored = $folder->import( $this->upload(), 'cert.pdf' );

		$this->private_dir( $this->private );

		$GLOBALS['wp_test_euid'] = 0;
		$this->assertSame( $this->uploads . '/shop/certificates-abc/cert.pdf', $folder->file( $stored ) );

		$GLOBALS['wp_test_euid'] = null;
		$this->assertSame( $this->private . '/shop/certificates-abc/cert.pdf', $folder->file( $stored ) );
	}

	/**
	 * Set in wp-config.php, the constant is where they go.
	 */
	#[RunInSeparateProcess]
	public function test_the_constant_names_the_directory(): void {
		define( PrivateRoot::CONSTANT, $this->private . '/' );

		$this->assertSame( $this->private, PrivateRoot::wanted() );
		$this->assertSame( $this->private, PrivateRoot::base() );
		$this->assertSame( $this->private . '/shop/certificates-abc', $this->folder()->path() );
	}

	/* ---------------------------------------------------------------------
	 * Site Health
	 * ------------------------------------------------------------------ */

	/**
	 * One check, only for a site with a private folder; good when they are
	 * outside the web root, a recommendation with the fix when they are not,
	 * critical when the server handed one of their files over.
	 */
	public function test_site_health_says_where_they_are_and_how_to_fix_it(): void {
		Folders::register( 'downloads' );
		$this->assertSame( [], SiteHealth::tests( [] ) );

		$this->private_dir( $this->private );
		$this->folder();

		$tests = SiteHealth::tests( [] );
		$this->assertArrayHasKey( Runtime::hook( 'private_folders' ), $tests['direct'] );
		$this->assertSame( 'good', SiteHealth::result()['status'] );

		$this->private_dir( '' );
		FakeHttp::queue( 403, 'Forbidden' );

		$fallback = SiteHealth::result();
		$this->assertSame( 'recommended', $fallback['status'] );
		$this->assertStringContainsString( 'kept in the uploads folder instead: Certificates.', $fallback['description'] );
		$this->assertStringContainsString( PrivateRoot::CONSTANT, $fallback['description'] );

		// The server hands a file in there straight over.
		$folder = Folders::get( 'certificates' );
		$folder->protect();
		FakeHttp::respond_with(
			static fn( string $url ): array => FakeHttp::response(
				200,
				(string) file_get_contents( str_replace( 'https://example.test/wp-content/uploads', $GLOBALS['wp_test_uploads'], $url ) )
			)
		);
		$this->assertTrue( $folder->is_public( true ) );

		$exposed = SiteHealth::result();
		$this->assertSame( 'critical', $exposed['status'] );
		$this->assertStringContainsString( 'can be downloaded', $exposed['label'] );
	}
}
