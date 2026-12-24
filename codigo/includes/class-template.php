<?php
/**
 * Resolves {variables} in titles and descriptions.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Template {

	public static function render( string $template, array $vars = array() ): string {
		$name  = Options::get( 'business' )['name'];
		$vars += array(
			'site'    => get_bloginfo( 'name' ),
			'tagline' => get_bloginfo( 'description' ),
			'sep'     => Options::get( 'separator' ),
			'year'    => wp_date( 'Y' ),
			'business' => $name ? $name : get_bloginfo( 'name' ),
			'page'    => '',
		);
		$out   = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $m ) use ( $vars ) {
				return (string) ( $vars[ $m[1] ] ?? '' );
			},
			$template
		);
		$out = self::plain( $out );
		// An empty variable must not leave a separator dangling or doubled.
		$sep = preg_quote( $vars['sep'], '/' );
		if ( '' !== $sep ) {
			$out = preg_replace( '/(\s' . $sep . ')(\s+' . $sep . ')+(?=\s|$)/u', '$1', $out );
			$out = preg_replace( '/^\s*' . $sep . '\s+|\s+' . $sep . '\s*$/u', '', $out );
		}
		return trim( $out );
	}

	public static function post_vars( \WP_Post $post ): array {
		$terms = get_the_terms( $post, 'product' === $post->post_type ? 'product_cat' : 'category' );
		$type  = get_post_type_object( $post->post_type );
		return array(
			'title'    => $post->post_title,
			'excerpt'  => self::excerpt( $post ),
			'category' => is_array( $terms ) ? $terms[0]->name : '',
			'author'   => get_the_author_meta( 'display_name', (int) $post->post_author ),
			'date'     => get_the_date( '', $post ),
			'keyword'  => (string) get_post_meta( $post->ID, Meta::PREFIX . 'keyword', true ),
			'parent'   => $post->post_parent ? get_post_field( 'post_title', $post->post_parent ) : '',
			'type'     => $type ? $type->labels->singular_name : '',
			'types'    => $type ? $type->labels->name : '',
		);
	}

	public static function term_vars( \WP_Term $term ): array {
		return array(
			'term'             => $term->name,
			'term_description' => self::clip( $term->description, 155 ),
		);
	}

	public static function excerpt( \WP_Post $post ): string {
		if ( '' !== $post->post_password ) {
			return '';
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			return self::clip( self::without_urls( $post->post_excerpt ), 155 );
		}
		return self::clip( self::prose( Content::html( $post ) ), 155 );
	}

	/** Addresses written out in the text, such as the video of an embed block, say nothing in a description. */
	private static function without_urls( string $html ): string {
		return preg_replace( '#(^|[\s>(])https?://[^\s<]+#i', '$1', $html ) ?? $html;
	}

	/** The running text of a page. Page builders also save menus, buttons and forms in the content. */
	private static function prose( string $html ): string {
		$html = self::without_urls( strip_shortcodes( $html ) );
		$html = preg_replace( '#<(script|style|nav|form|button|select|svg|footer)\b[^>]*>.*?</\1>#is', ' ', $html ) ?? $html;
		$good = '';
		if ( preg_match_all( '#<p\b[^>]*>(.*?)</p>#is', wpautop( $html ), $m ) ) {
			foreach ( $m[1] as $p ) {
				// A menu is all links; a paragraph has words of its own.
				$own = self::plain( preg_replace( '#<a\b[^>]*>.*?</a>#is', ' ', $p ) ?? $p );
				if ( mb_strlen( $own ) >= 40 ) {
					$good .= ' ' . $p;
				}
			}
		}
		if ( '' !== $good ) {
			return $good;
		}
		// Some pages have the whole text formatted as headings. The long ones are sentences.
		if ( preg_match_all( '#<h([1-6])\b[^>]*>(.*?)</h\1>#is', $html, $m ) ) {
			foreach ( $m[2] as $h ) {
				$good .= mb_strlen( self::plain( $h ) ) >= 80 ? ' ' . $h : '';
			}
			if ( '' !== $good ) {
				return $good;
			}
		}
		// Short texts: leave out menu entries, and headings, which read badly when glued to what follows them.
		$html = preg_replace( '#<li\b[^>]*>\s*(<a\b[^>]*>((?!</a>).)*</a>\s*)+(?=</li>|<ul\b|<ol\b)#is', '<li>', $html ) ?? $html;
		return preg_replace( '#<h([1-6])\b[^>]*>.*?</h\1>#is', ' ', $html ) ?? $html;
	}

	/** Featured image, or the first real picture in the content. */
	public static function image( \WP_Post $post ): string {
		if ( has_post_thumbnail( $post ) ) {
			return (string) get_the_post_thumbnail_url( $post, 'full' );
		}
		if ( '' !== $post->post_password ) {
			return '';
		}
		$tags = new \WP_HTML_Tag_Processor( $post->post_content );
		while ( $tags->next_tag( 'img' ) ) {
			$src   = (string) $tags->get_attribute( 'src' );
			$width = (int) $tags->get_attribute( 'width' );
			if ( preg_match( '/wp-image-(\d+)/', (string) $tags->get_attribute( 'class' ), $m ) && wp_attachment_is_image( (int) $m[1] ) ) {
				$src = (string) wp_get_attachment_image_url( (int) $m[1], 'full' );
			}
			if ( ( ! $width || $width >= 200 ) && self::is_picture( $src ) ) {
				return self::absolute( $src );
			}
		}
		// Elementor keeps some pictures, such as backgrounds, only in its own data.
		$data = get_post_meta( $post->ID, '_elementor_data', true );
		if ( is_string( $data ) && preg_match_all( '#"url":"([^"]+)"#', $data, $m ) ) {
			foreach ( $m[1] as $src ) {
				$src = str_replace( '\\/', '/', $src );
				if ( self::is_picture( $src ) && false === strpos( $src, 'placeholder' ) ) {
					return self::absolute( $src );
				}
			}
		}
		return '';
	}

	private static function is_picture( string $src ): bool {
		return 1 === preg_match( '/\.(jpe?g|png|webp|avif)(\?|$)/i', $src ) && 0 !== strpos( $src, 'data:' );
	}

	private static function absolute( string $src ): string {
		return '/' === $src[0] && '//' !== substr( $src, 0, 2 ) ? \WP_Http::make_absolute_url( $src, home_url( '/' ) ) : set_url_scheme( $src );
	}

	/** Text only: no blocks, shortcodes, styles, tags or repeated spaces. */
	public static function plain( string $html ): string {
		$html = strip_shortcodes( $html );
		$html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html ) ?? $html;
		$html = preg_replace( '/<!--.*?-->/s', ' ', $html ) ?? $html;
		$html = preg_replace( '#</?(p|div|h[1-6]|li|br|td|tr|section)\b[^>]*>#i', ' ', $html ) ?? $html;
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) ?? $text );
	}

	/** Cuts at a word boundary. */
	public static function clip( string $html, int $max ): string {
		$text = self::plain( $html );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max - 1 );
		$cut = preg_replace( '/\s+\S*$/u', '', $cut ) ?? $cut;
		return rtrim( $cut, ' ,.;:-' ) . '…';
	}

	/** Final title and description of a post, as search engines get them. */
	public static function for_post( \WP_Post $post, array $meta = array() ): array {
		$meta += Meta::get( 'post', $post->ID );
		$type  = Options::get( 'types' )[ $post->post_type ] ?? array(
			'title'       => '{title} {sep} {site}',
			'description' => '{excerpt}',
		);
		$front = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID;
		if ( $front ) {
			$type = array(
				'title'       => Options::get( 'home_title' ),
				'description' => Options::get( 'home_description' ),
			);
		}
		$vars  = self::post_vars( $post );
		$auto  = Meta::defaults( $post );
		$title = '' !== $meta['title'] ? $meta['title'] : ( '' !== $auto['title'] ? $auto['title'] : $type['title'] );
		$desc  = '' !== $meta['description'] ? $meta['description'] : ( '' !== $auto['description'] ? $auto['description'] : $type['description'] );
		$out   = self::render( $title, $vars );
		// Too long for a search result: the name of the site is the first thing to go.
		if ( Options::get( 'title_fit' ) && mb_strlen( $out ) > 60 && false !== strpos( $title, '{site}' ) ) {
			$short = self::render( $title, array( 'site' => '' ) + $vars );
			$out   = '' !== $short ? $short : $out;
		}
		return array(
			'title'       => $out,
			'description' => self::render( $desc, $vars ),
		);
	}
}
