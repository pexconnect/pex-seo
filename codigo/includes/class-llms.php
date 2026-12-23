<?php
/**
 * Optional /llms.txt, a plain list of the site's main pages for AI tools that ask for one.
 *
 * Google does not use it, so it is off by default.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Llms {

	public static function init() {
		if ( Options::get( 'llms_txt' ) ) {
			add_action( 'template_redirect', array( self::class, 'serve' ), 0 );
		}
	}

	public static function serve() {
		if ( '/llms.txt' !== Redirects::path() || ! get_option( 'blog_public' ) ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		$out = '# ' . Template::plain( get_bloginfo( 'name' ) ) . "\n\n> " . Template::plain( get_bloginfo( 'description' ) ) . "\n";
		foreach ( Options::post_types() as $type => $label ) {
			if ( Options::get( 'types' )[ $type ]['noindex'] ) {
				continue;
			}
			$posts = get_posts(
				array(
					'post_type'    => $type,
					'numberposts'  => 50,
					'has_password' => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_query'   => array(
						array(
							'key'     => Meta::PREFIX . 'noindex',
							'compare' => 'NOT EXISTS',
						),
					),
				)
			);
			$out  .= $posts ? "\n## " . Template::plain( $label ) . "\n\n" : '';
			foreach ( $posts as $post ) {
				$text = Template::for_post( $post )['description'];
				$out .= '- [' . Template::plain( $post->post_title ) . '](' . get_permalink( $post ) . ')' . ( $text ? ': ' . $text : '' ) . "\n";
			}
		}
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text response, tags stripped.
		exit;
	}
}
