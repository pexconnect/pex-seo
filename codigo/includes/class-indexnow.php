<?php
/**
 * Optional IndexNow notifications (Bing, Yandex and others; Google does not use it).
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Indexnow {

	public static function init() {
		if ( ! Options::get( 'indexnow' ) ) {
			return;
		}
		add_action( 'template_redirect', array( self::class, 'key_file' ), 0 );
		add_action( 'transition_post_status', array( self::class, 'changed' ), 10, 3 );
		add_action( 'pex_seo_indexnow', array( self::class, 'send' ) );
	}

	public static function key_file() {
		$key = Options::get( 'indexnow_key' );
		if ( '/' . $key . '.txt' === Redirects::path() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( $key );
			exit;
		}
	}

	public static function changed( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || ! isset( Options::post_types()[ $post->post_type ] ) || Meta::post_noindex( $post->ID ) || ! get_option( 'blog_public' ) ) {
			return;
		}
		// Delayed, so several saves in a row send one notification.
		if ( ! wp_next_scheduled( 'pex_seo_indexnow', array( $post->ID ) ) ) {
			wp_schedule_single_event( time() + 120, 'pex_seo_indexnow', array( $post->ID ) );
		}
	}

	public static function send( $post_id ) {
		if ( 'publish' !== get_post_status( $post_id ) || Meta::post_noindex( (int) $post_id ) ) {
			return;
		}
		$key = Options::get( 'indexnow_key' );
		wp_remote_post(
			'https://api.indexnow.org/indexnow',
			array(
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => wp_json_encode(
					array(
						'host'        => wp_parse_url( home_url(), PHP_URL_HOST ),
						'key'         => $key,
						'keyLocation' => home_url( '/' . $key . '.txt' ),
						'urlList'     => array( get_permalink( $post_id ) ),
					)
				),
			)
		);
	}
}
