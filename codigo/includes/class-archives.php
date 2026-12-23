<?php
/**
 * Author, date and attachment pages that add nothing to the site.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Archives {

	public static function init() {
		// Before redirect_canonical, which would turn /?author=1 into an address with the user name.
		add_action( 'template_redirect', array( self::class, 'redirect' ), 1 );
		if ( Options::get( 'author_redirect' ) ) {
			add_filter( 'author_link', array( self::class, 'home' ) );
			add_filter( 'comment_class', array( self::class, 'comment_class' ) );
			add_filter( 'rest_prepare_user', array( self::class, 'rest_user' ), 10, 2 );
		}
	}

	public static function redirect() {
		$to = '';
		if ( ( is_author() && Options::get( 'author_redirect' ) ) || ( is_date() && Options::get( 'date_redirect' ) ) ) {
			$to = home_url( '/' );
		} elseif ( is_attachment() && Options::get( 'attachment_redirect' ) ) {
			$post   = get_queried_object();
			$parent = $post instanceof \WP_Post && $post->post_parent && 'publish' === get_post_status( $post->post_parent ) ? $post->post_parent : 0;
			$to     = $parent ? (string) get_permalink( $parent ) : (string) wp_get_attachment_url( get_queried_object_id() );
		}
		if ( $to ) {
			wp_redirect( $to, 301, 'PEX SEO' ); // phpcs:ignore WordPress.Security.SafeRedirect -- own addresses; media may be on a CDN.
			exit;
		}
	}

	public static function home(): string {
		return home_url( '/' );
	}

	/** Core adds comment-author-{user name} to comments. */
	public static function comment_class( array $classes ): array {
		return array_filter(
			$classes,
			static function ( $name ) {
				return 0 !== strpos( $name, 'comment-author-' );
			}
		);
	}

	/** The public users endpoint lists user names; only people who may list users see them. */
	public static function rest_user( $response, $user ) {
		if ( ! current_user_can( 'list_users' ) && get_current_user_id() !== $user->ID ) {
			$data = $response->get_data();
			unset( $data['slug'] );
			$response->set_data( $data );
		}
		return $response;
	}
}
