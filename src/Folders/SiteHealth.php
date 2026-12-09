<?php
/**
 * Private Folders in Site Health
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
 * One Site Health check for the folders registered `private`: whether they
 * are outside the web root, and when they are not, why that matters and
 * how to fix it.
 *
 * A private folder that had to stay under uploads still works -- its
 * `.htaccess` refuses it on Apache and LiteSpeed -- so this is a
 * recommendation, not a fault. It turns critical only when the site was
 * asked for a file in there and handed it over.
 *
 * @since 1.0.0
 */
final class SiteHealth {

	/**
	 * Add the check, when a folder is registered `private`.
	 *
	 * @param array<string, mixed> $tests Site Health's tests.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function tests( mixed $tests ): array {
		$tests = is_array( $tests ) ? $tests : [];

		if ( [] === self::folders() ) {
			return $tests;
		}

		$tests['direct'][ Runtime::hook( 'private_folders' ) ] = [
			'label' => __( 'Private files are kept outside the web root', 'sugarcommerce' ),
			'test'  => [ self::class, 'result' ],
		];

		return $tests;
	}

	/**
	 * The check's answer.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function result(): array {
		$inside  = array_filter( self::folders(), static fn( Folder $folder ): bool => ! $folder->is_outside_web_root() );
		$exposed = array_filter( $inside, static fn( Folder $folder ): bool => $folder->is_public() );
		$result  = [
			'label'       => __( 'Private files are kept outside the web root', 'sugarcommerce' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Security', 'sugarcommerce' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'Files nobody should download by address are kept in a folder the web server has no address for.', 'sugarcommerce' ) . '</p>',
			'actions'     => '',
			'test'        => Runtime::hook( 'private_folders' ),
		];

		if ( [] === $inside ) {
			return $result;
		}

		$names = implode( ', ', array_map( static fn( Folder $folder ): string => '' !== (string) $folder->get( 'label', '' ) ? (string) $folder->get( 'label' ) : $folder->id(), $inside ) );
		$where = PrivateRoot::wanted();

		$result['status']         = [] === $exposed ? 'recommended' : 'critical';
		$result['badge']['color'] = [] === $exposed ? 'orange' : 'red';
		$result['label']          = [] === $exposed
			? __( 'Private files are kept in the uploads folder', 'sugarcommerce' )
			: __( 'Private files in the uploads folder can be downloaded', 'sugarcommerce' );
		$result['description']    = sprintf(
			'<p>%1$s</p><p>%2$s</p><p>%3$s</p>',
			esc_html(
				sprintf(
					/* translators: %s: what the folders hold, such as "Tax exemption certificates". */
					__( 'This site has nowhere outside the web root it can write to, so these are kept in the uploads folder instead: %s.', 'sugarcommerce' ),
					$names
				)
			),
			[] === $exposed
				? esc_html__( 'They are guarded by .htaccess rules, which Apache and LiteSpeed obey. On nginx those rules do nothing unless the server has a rule of its own.', 'sugarcommerce' )
				: esc_html__( 'The web server handed over a test file from there when asked, so anyone with an address can download them.', 'sugarcommerce' ),
			esc_html(
				'' !== $where
					? sprintf(
						/* translators: 1: a directory, 2: the constant's name. */
						__( 'To fix this, let the web server write to %1$s, or define %2$s in wp-config.php as a directory outside the web root it can write to. Files already stored move there on their own.', 'sugarcommerce' ),
						$where,
						PrivateRoot::CONSTANT
					)
					: sprintf(
						/* translators: %s: the constant's name. */
						__( 'To fix this, define %s in wp-config.php as a directory outside the web root the web server can write to. Files already stored move there on their own.', 'sugarcommerce' ),
						PrivateRoot::CONSTANT
					)
			)
		);

		return $result;
	}

	/**
	 * The registered folders that asked to be private.
	 *
	 * @return array<string, Folder>
	 * @since 1.0.0
	 */
	private static function folders(): array {
		return array_filter( Folders::all(), static fn( Folder $folder ): bool => (bool) $folder->get( 'private', false ) );
	}
}
