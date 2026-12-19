<?php
/**
 * File kinds and labels.
 *
 * @package SugarCommerce\Storage
 */

declare( strict_types=1 );

namespace SugarCommerce\Storage\Tests\Files;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCommerce\Storage\Files\FileType;
use SugarCommerce\Storage\Files\Mime;

#[CoversClass( FileType::class )]
final class FileTypeTest extends TestCase {

	#[DataProvider( 'file_kinds' )]
	public function test_file_kind( string $filename, string $expected ): void {
		$this->assertSame( $expected, FileType::kind( $filename ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function file_kinds(): array {
		return array(
			'jpeg'    => array( 'photo.jpg', 'image' ),
			'mp4'     => array( 'clip.mp4', 'video' ),
			'wav'     => array( 'track.wav', 'audio' ),
			'pdf'     => array( 'invoice.pdf', 'document' ),
			'csv'     => array( 'export.csv', 'sheet' ),
			'keynote' => array( 'deck.key', 'slides' ),
			'zip'     => array( 'bundle.zip', 'archive' ),
			'php'     => array( 'index.php', 'code' ),
			'woff'    => array( 'font.woff2', 'font' ),
			'unknown' => array( 'thing.xyz', 'other' ),
			'none'    => array( 'README', 'other' ),
			'path'    => array( '/a/b/photo.PNG', 'image' ),
			'url'     => array( 'https://x.com/a/photo.jpg?v=2', 'image' ),
		);
	}

	#[DataProvider( 'mime_kinds' )]
	public function test_kind_from_mime( string $mime, string $expected ): void {
		$this->assertSame( $expected, FileType::kind_of_mime( $mime ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function mime_kinds(): array {
		return array(
			'image'   => array( 'image/png', 'image' ),
			'video'   => array( 'video/mp4', 'video' ),
			'audio'   => array( 'audio/wav', 'audio' ),
			'pdf'     => array( 'application/pdf', 'document' ),
			'text'    => array( 'text/plain', 'document' ),
			'zip'     => array( 'application/zip', 'archive' ),
			'excel'   => array( 'application/vnd.ms-excel', 'sheet' ),
			'json'    => array( 'application/json', 'code' ),
			'unknown' => array( 'application/octet-stream', 'other' ),
		);
	}

	public function test_labels_name_the_extension(): void {
		$this->assertSame( 'PDF document', FileType::label( 'invoice.pdf' ) );
		$this->assertSame( 'ZIP archive', FileType::label( 'bundle.zip' ) );
		$this->assertSame( 'File', FileType::label( 'README' ) );
	}

	public function test_extension_extraction(): void {
		$this->assertSame( 'jpg', FileType::extension( 'photo.jpg' ) );
		$this->assertSame( 'jpg', FileType::extension( '/a/b/PHOTO.JPG' ) );
		$this->assertSame( 'jpg', FileType::extension( 'https://x.com/p.jpg?v=1#x' ) );
		$this->assertSame( '', FileType::extension( 'README' ) );
		$this->assertSame( '', FileType::extension( 'archive.verylongextension' ) );
	}

	public function test_pretty_labels(): void {
		$this->assertSame( 'x.com', FileType::pretty( 'https://x.com/' ) );
		$this->assertSame( 'Massive Pack.zip', FileType::pretty( 'Presets/Massive Pack.zip' ) );
		$this->assertSame( '—', FileType::pretty( '' ) );
	}

	/**
	 * The extension is preserved so a filename column does not read like
	 * the title column above it.
	 */
	public function test_pretty_keeps_the_extension_after_stripping_a_prefix(): void {
		$this->assertSame(
			'Future Dance.zip',
			FileType::pretty( 'Presets/Acme Samples - Future Dance.zip', strip: 'Acme Samples' )
		);
	}

	/**
	 * Files people sell that used to read as "other".
	 */
	public function test_creative_formats_have_a_kind(): void {
		foreach ( array( 'Score.mid', 'Score.MIDI', 'Master.alac', 'Loop.oga' ) as $name ) {
			$this->assertSame( 'audio', FileType::kind( $name ), $name );
		}

		foreach ( array( 'Artwork.psd', 'Logo.ai', 'Logo.eps' ) as $name ) {
			$this->assertSame( 'image', FileType::kind( $name ), $name );
		}

		$this->assertSame( 'archive', FileType::kind( 'release.tgz' ) );
	}

	#[DataProvider( 'content_types' )]
	public function test_a_content_type_from_the_name( string $filename, string $mime, string $inline ): void {
		$this->assertSame( $mime, FileType::mime( $filename ) );
		$this->assertSame( $inline, FileType::inline( $filename ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function content_types(): array {
		return array(
			'mp3'            => array( 'Midnight Drive.MP3', 'audio/mpeg', 'audio/mpeg' ),
			'flac plays'     => array( 'a.flac', 'audio/flac', 'audio/flac' ),
			'opus plays'     => array( 'a.opus', 'audio/ogg', 'audio/ogg' ),
			// Safari only, so not offered to everybody else.
			'aiff is safari' => array( 'session.aiff', 'audio/aiff', '' ),
			'midi is not'    => array( 'score.mid', 'audio/midi', '' ),
			'png'            => array( 'poster.png', 'image/png', 'image/png' ),
			// A document that can carry script.
			'svg is not'     => array( 'logo.svg', 'image/svg+xml', '' ),
			'heic is not'    => array( 'photo.heic', 'image/heic', '' ),
			'mov'            => array( 'teaser.mov', 'video/quicktime', 'video/quicktime' ),
			'm4v'            => array( 'teaser.m4v', 'video/mp4', 'video/mp4' ),
			'mkv is not'     => array( 'film.mkv', 'video/x-matroska', '' ),
			'pdf'            => array( 'Licence.pdf', 'application/pdf', 'application/pdf' ),
			'zip'            => array( 'Stems.zip', 'application/zip', '' ),
			'unknown'        => array( 'preset.fxp', 'application/octet-stream', '' ),
			'no extension'   => array( 'mp3', 'application/octet-stream', '' ),
			'a url'          => array( 'https://x.com/a.mp3?sig=1', 'audio/mpeg', 'audio/mpeg' ),
		);
	}

	public function test_everything_inline_has_a_kind_a_browser_shows(): void {
		foreach ( array( 'a.png', 'a.jpg', 'a.webp', 'a.avif', 'a.gif', 'a.mp4', 'a.webm', 'a.mov', 'a.mp3', 'a.wav', 'a.m4a', 'a.aac', 'a.ogg', 'a.oga', 'a.opus', 'a.flac', 'a.pdf' ) as $name ) {
			$this->assertNotSame( '', FileType::inline( $name ), $name );
			$this->assertContains( FileType::kind( $name ), array( 'image', 'video', 'audio', 'document' ), $name );
		}
	}

	public function test_pretty_takes_out_marks_that_reorder_a_name(): void {
		$this->assertSame( 'invoicefdp.exe', FileType::pretty( "invoice\u{202E}fdp.exe" ) );
		$this->assertSame( 'ab.zip', FileType::pretty( "a\u{2066}b\u{200F}\x00.zip" ) );
		$this->assertSame( 'Résumé.pdf', FileType::pretty( 'Résumé.pdf' ) );
	}

	public function test_an_extension_after_a_query_on_another_line_is_not_read(): void {
		$this->assertSame( 'svg', FileType::extension( "x.svg?\nfoo.png" ) );
	}

	/**
	 * `$` also matches just before a final newline. The input is trimmed
	 * first, but a query string or a comma after the newline outlived the
	 * trim, and the newline was then let through.
	 */
	public function test_an_extension_ending_in_a_newline_is_refused(): void {
		$this->assertSame( '', FileType::extension( "report.pdf\n?v=2" ) );
		$this->assertSame( 'pdf', FileType::extension( 'report.pdf?v=2' ) );
	}

	/**
	 * Two lists, two questions -- can every browser preview it, and is it
	 * safe to send inline -- that must never disagree: a preview is only
	 * offered for what Mime would let a browser show.
	 */
	public function test_everything_previewed_is_safe_to_show_inline(): void {
		$extensions = ( new \ReflectionClassConstant( FileType::class, 'INLINE' ) )->getValue();

		$this->assertNotSame( array(), $extensions );

		foreach ( $extensions as $extension ) {
			$type = FileType::inline( 'file.' . $extension );

			$this->assertNotSame( '', $type, $extension );
			$this->assertFalse( Mime::must_download( $type ), $extension );
		}
	}
}
