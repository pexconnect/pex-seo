<?php
/**
 * New versions on the updates screen of WordPress, for copies that do not come from WordPress.org.
 *
 * The WordPress.org package is built without this file and without the Update URI header.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Updates {
	const HOME  = 'https://github.com/pexconnect/pex-seo';
	const FILES = 'https://raw.githubusercontent.com/pexconnect/pex-seo/main/';

	public static function init() {
		add_filter( 'update_plugins_github.com', array( self::class, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
	}

	/** The published version, or null when it cannot be read. Sends nothing about this site. */
	private static function latest(): ?array {
		$res = wp_safe_remote_get(
			self::FILES . 'update.json',
			array(
				'timeout'             => 8,
				'redirection'         => 0,
				'limit_response_size' => 100 * KB_IN_BYTES,
				'user-agent'          => 'PEX SEO',
			)
		);
		$in  = 200 === wp_remote_retrieve_response_code( $res ) ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
		if ( ! is_array( $in ) ) {
			return null;
		}
		$number = static function ( string $name ) use ( $in ): string {
			$value = $in[ $name ] ?? '';
			return is_string( $value ) && preg_match( '/^\d+(\.\d+){1,3}$/', $value ) ? $value : '';
		};
		$out    = array(
			'version'  => $number( 'version' ),
			'requires' => $number( 'requires' ),
			'php'      => $number( 'requires_php' ),
			'tested'   => $number( 'tested' ),
			'changes'  => is_array( $in['changes'] ?? null ) ? array_filter( $in['changes'], 'is_string' ) : array(),
		);
		if ( '' === $out['version'] || '' === $out['requires'] || '' === $out['php'] ) {
			return null;
		}
		// The address of the file is never taken from the answer.
		$out['package'] = self::FILES . 'versions/pex-seo-' . $out['version'] . '.zip';
		return $out;
	}

	/**
	 * Tells WordPress which version is published. WordPress compares it with the installed one.
	 *
	 * @param array|false $update Answer of another plugin on the same host.
	 * @param array       $data   Plugin headers.
	 * @param string      $file   Plugin file.
	 * @return array|false
	 */
	public static function check( $update, $data, $file ) {
		if ( plugin_basename( PEX_SEO_FILE ) !== $file ) {
			return $update;
		}
		$new = self::latest();
		return $new ? array(
			'id'           => self::HOME,
			'slug'         => 'pex-seo',
			'version'      => $new['version'],
			'url'          => self::HOME,
			'package'      => $new['package'],
			'tested'       => $new['tested'],
			'requires'     => $new['requires'],
			'requires_php' => $new['php'],
		) : false;
	}

	/** The window with what changed. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || 'pex-seo' !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$new = self::latest();
		if ( ! $new ) {
			return new \WP_Error( 'pex_seo_update', __( 'The list of changes could not be read. Try again later.', 'pex-seo' ) );
		}
		$changes = $new['changes'][ get_user_locale() ] ?? $new['changes']['en_US'] ?? '';
		return (object) array(
			'name'          => 'PEX SEO',
			'slug'          => 'pex-seo',
			'version'       => $new['version'],
			'author'        => 'Portugal Explorer',
			'homepage'      => self::HOME,
			'requires'      => $new['requires'],
			'tested'        => $new['tested'],
			'requires_php'  => $new['php'],
			'download_link' => $new['package'],
			'external'      => true,
			'sections'      => array( 'changelog' => wp_kses_post( $changes ) ),
		);
	}
}
