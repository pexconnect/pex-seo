<?php
/**
 * Head output on the public site.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Frontend {

	/** @var array|null */
	private static $data;

	public static function init() {
		add_filter( 'pre_get_document_title', array( self::class, 'title' ), 20 );
		add_filter( 'wp_robots', array( self::class, 'robots' ), 20 );
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 20, 2 );
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
		add_action(
			'template_redirect',
			static function () {
				remove_action( 'wp_head', 'rel_canonical' );
			}
		);
		add_shortcode( 'pex_breadcrumbs', array( Schema::class, 'breadcrumbs_html' ) );
		// Pages built with another plugin's breadcrumbs keep working after the change.
		foreach ( array( 'rank_math_breadcrumb', 'wpseo_breadcrumb' ) as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( Schema::class, 'breadcrumbs_html' ) );
			}
		}
	}

	/** The post behind the current view, including the blog page and the WooCommerce shop. */
	public static function current_post(): ?\WP_Post {
		if ( is_singular() ) {
			$post = get_queried_object();
		} elseif ( is_home() && ! is_front_page() ) {
			$post = get_post( (int) get_option( 'page_for_posts' ) );
		} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
			$post = get_post( (int) wc_get_page_id( 'shop' ) );
		} else {
			$post = null;
		}
		return $post instanceof \WP_Post ? $post : null;
	}

	/** Everything the head needs, worked out once per request. */
	public static function data(): array {
		if ( null !== self::$data ) {
			return self::$data;
		}
		$o     = Options::all();
		$d     = array(
			'title'       => '',
			'description' => '',
			'canonical'   => '',
			'noindex'     => false,
			'nofollow'    => false,
			'og_title'    => '',
			'og_desc'     => '',
			'image'       => $o['og_image'],
			'type'        => 'website',
		);
		$paged = max( 1, (int) get_query_var( 'paged' ) );
		$post  = self::current_post();
		$obj   = get_queried_object();
		$meta  = array();

		if ( $post ) {
			$meta = Meta::get( 'post', $post->ID );
			$text = Template::for_post( $post, $meta );

			$d['title']       = $text['title'];
			$d['description'] = $text['description'];
			$d['noindex']     = Meta::post_noindex( $post->ID ) || ( 'attachment' !== $post->post_type && Options::is_internal( $post->post_type ) );
			$d['canonical']   = is_singular() ? (string) wp_get_canonical_url( $post ) : (string) get_permalink( $post );
			$d['type']        = is_singular( 'post' ) ? 'article' : 'website';
			$image            = Template::image( $post );
			if ( $image ) {
				$d['image'] = $image;
			}
		} elseif ( is_front_page() ) {
			$d['title']       = Template::render( $o['home_title'] );
			$d['description'] = Template::render( $o['home_description'] );
			$d['canonical']   = home_url( '/' );
		} elseif ( $obj instanceof \WP_Term ) {
			$meta = Meta::get( 'term', $obj->term_id );
			$tpl  = $o['taxonomies'][ $obj->taxonomy ] ?? array(
				'title'       => '{term} {sep} {site}',
				'description' => '{term_description}',
				'noindex'     => false,
			);
			$vars = Template::term_vars( $obj );
			$link = get_term_link( $obj );

			$d['title']       = Template::render( $meta['title'] ? $meta['title'] : $tpl['title'], $vars );
			$d['description'] = Template::render( $meta['description'] ? $meta['description'] : $tpl['description'], $vars );
			$d['noindex']     = $meta['noindex'] || $tpl['noindex'];
			$d['canonical']   = is_wp_error( $link ) ? '' : $link;
		} elseif ( is_author() && $obj instanceof \WP_User ) {
			$d['title']     = Template::render( '{name} {sep} {site}', array( 'name' => $obj->display_name ) );
			$d['noindex']   = $o['noindex_author'];
			$d['canonical'] = get_author_posts_url( $obj->ID );
		} elseif ( is_post_type_archive() && $obj instanceof \WP_Post_Type ) {
			$d['title']     = Template::render( '{name} {sep} {site}', array( 'name' => $obj->labels->name ) );
			$d['noindex']   = ! empty( $o['types'][ $obj->name ]['noindex'] ) || Options::is_internal( $obj->name );
			$d['canonical'] = (string) get_post_type_archive_link( $obj->name );
		} elseif ( is_date() ) {
			$d['noindex'] = $o['noindex_date'];
		} elseif ( is_search() || is_404() ) {
			$d['noindex'] = true;
		}

		if ( $meta ) {
			$d['nofollow'] = $meta['nofollow'];
			$d['og_title'] = $meta['og_title'];
			$d['og_desc']  = $meta['og_description'];
			if ( $meta['og_image'] ) {
				$d['image'] = $meta['og_image'];
			}
		}
		if ( $paged > 1 && ! is_singular() ) {
			if ( $d['canonical'] ) {
				$d['canonical'] = strtok( get_pagenum_link( $paged, false ), '?' );
			}
			if ( $d['title'] ) {
				/* translators: %d: page number. */
				$d['title'] .= ' ' . $o['separator'] . ' ' . sprintf( __( 'Page %d', 'pex-seo' ), $paged );
			}
		}
		if ( ! empty( $meta['canonical'] ) ) {
			$d['canonical'] = $meta['canonical'];
		}
		self::$data = apply_filters( 'pex_seo_head_data', $d );
		return self::$data;
	}

	public static function title( $title ) {
		if ( is_feed() ) {
			return $title;
		}
		$ours = self::data()['title'];
		return '' !== $ours ? esc_html( $ours ) : $title;
	}

	public static function robots( array $robots ): array {
		if ( is_admin() || ! did_action( 'wp' ) ) {
			return $robots;
		}
		$d = self::data();
		if ( $d['noindex'] ) {
			$robots['noindex'] = true;
			unset( $robots['max-image-preview'] );
		} elseif ( empty( $robots['noindex'] ) ) {
			$robots['max-snippet']       = '-1';
			$robots['max-image-preview'] = 'large';
			$robots['max-video-preview'] = '-1';
		}
		if ( $d['nofollow'] ) {
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	public static function head() {
		$d = self::data();
		$o = Options::all();
		echo "\n<!-- PEX SEO -->\n";
		self::meta( 'name', 'description', $d['description'] );
		if ( $d['canonical'] && ! $d['noindex'] ) {
			echo '<link rel="canonical" href="' . esc_url( $d['canonical'] ) . "\" />\n";
		}
		if ( ! is_404() && ! is_search() ) {
			$title = $d['og_title'] ? $d['og_title'] : ( $d['title'] ? $d['title'] : wp_get_document_title() );
			$desc  = $d['og_desc'] ? $d['og_desc'] : $d['description'];
			self::meta( 'property', 'og:locale', get_locale() );
			self::meta( 'property', 'og:type', $d['type'] );
			self::meta( 'property', 'og:title', $title );
			self::meta( 'property', 'og:description', $desc );
			self::meta( 'property', 'og:url', $d['canonical'], true );
			self::meta( 'property', 'og:site_name', get_bloginfo( 'name' ) );
			self::meta( 'property', 'og:image', $d['image'], true );
			if ( $d['image'] ) {
				// Optional, for plugins that prepare their own sharing image through pex_seo_head_data.
				self::meta( 'property', 'og:image:width', (string) ( $d['image_width'] ?? '' ) );
				self::meta( 'property', 'og:image:height', (string) ( $d['image_height'] ?? '' ) );
				self::meta( 'property', 'og:image:alt', (string) ( $d['image_alt'] ?? '' ) );
			}
			if ( 'article' === $d['type'] ) {
				self::meta( 'property', 'article:published_time', (string) get_the_date( 'c', get_queried_object_id() ) );
				self::meta( 'property', 'article:modified_time', (string) get_the_modified_date( 'c', get_queried_object_id() ) );
			}
			self::meta( 'name', 'twitter:card', $d['image'] ? 'summary_large_image' : 'summary' );
		}
		if ( is_front_page() ) {
			self::meta( 'name', 'google-site-verification', $o['google_verify'] );
			self::meta( 'name', 'msvalidate.01', $o['bing_verify'] );
			self::meta( 'name', 'p:domain_verify', $o['pinterest_verify'] );
			self::meta( 'name', 'yandex-verification', $o['yandex_verify'] );
		}
		Schema::output();
		echo "<!-- / PEX SEO -->\n";
	}

	private static function meta( string $attr, string $name, string $value, bool $url = false ) {
		if ( '' !== $value ) {
			printf( "<meta %s=\"%s\" content=\"%s\" />\n", esc_attr( $attr ), esc_attr( $name ), $url ? esc_url( $value ) : esc_attr( $value ) );
		}
	}

	public static function robots_txt( $txt, $is_public ) {
		if ( $is_public && Options::get( 'block_ai' ) ) {
			// Training crawlers only. Search and assistant crawlers (OAI-SearchBot, Claude-SearchBot, PerplexityBot) stay allowed.
			$txt .= "\n";
			foreach ( array( 'GPTBot', 'ClaudeBot', 'CCBot', 'Google-Extended', 'Applebot-Extended', 'Bytespider', 'meta-externalagent' ) as $bot ) {
				$txt .= "User-agent: $bot\n";
			}
			$txt .= "Disallow: /\n";
		}
		return $txt;
	}
}
