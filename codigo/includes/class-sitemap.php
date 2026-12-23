<?php
/**
 * Refines the sitemap WordPress already generates.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Sitemap {

	public static function init() {
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'exclude' ) );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( self::class, 'exclude' ) );
		add_filter(
			'wp_sitemaps_post_types',
			static function ( $types ) {
				$allowed = array_filter(
					Options::get( 'types' ),
					static function ( $row ) {
						return empty( $row['noindex'] );
					}
				);
				return array_intersect_key( $types, $allowed );
			}
		);
		add_filter(
			'wp_sitemaps_taxonomies',
			static function ( $taxonomies ) {
				$allowed = array_filter(
					Options::get( 'taxonomies' ),
					static function ( $row ) {
						return empty( $row['noindex'] );
					}
				);
				return array_intersect_key( $taxonomies, $allowed );
			}
		);
		add_filter(
			'wp_sitemaps_add_provider',
			static function ( $provider, $name ) {
				return 'users' === $name && ( Options::get( 'noindex_author' ) || Options::get( 'author_redirect' ) ) ? false : $provider;
			},
			10,
			2
		);
		add_action( 'template_redirect', array( self::class, 'legacy' ), 0 );
		add_action( 'wp_loaded', array( self::class, 'repair' ) );
	}

	/** Other SEO plugins leave their own sitemap addresses behind, and WordPress's would give a 404 until someone saves the permalinks. */
	public static function repair() {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules || get_transient( 'pex_seo_repaired' ) || ! wp_sitemaps_get_server()->sitemaps_enabled() ) {
			return;
		}
		foreach ( array_keys( $rules ) as $rule ) {
			if ( false !== strpos( $rule, 'sitemap' ) && preg_match( "#^$rule#", 'wp-sitemap.xml' ) ) {
				if ( '^wp-sitemap\.xml$' === $rule ) {
					return;
				}
				break;
			}
		}
		set_transient( 'pex_seo_repaired', 1, HOUR_IN_SECONDS );
		flush_rewrite_rules( false );
	}

	public static function exclude( array $args ): array {
		$args['meta_query']   = $args['meta_query'] ?? array(); // phpcs:ignore WordPress.DB.SlowDBQuery
		$args['meta_query'][] = array(
			'key'     => Meta::PREFIX . 'noindex',
			'compare' => 'NOT EXISTS',
		);
		return $args;
	}

	/** Sitemap addresses used by other SEO plugins, which search engines may still have on file. */
	public static function legacy() {
		if ( is_404() && preg_match( '#^/(sitemap_index|[a-z0-9_-]+-sitemap\d*)\.xml$#', Redirects::path() ) ) {
			wp_safe_redirect( home_url( '/wp-sitemap.xml' ), 301, 'PEX SEO' );
			exit;
		}
	}
}
