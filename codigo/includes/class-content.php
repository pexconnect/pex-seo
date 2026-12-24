<?php
/**
 * What visitors read on a page, also when it is not in the post content: page builders keep it in
 * their own data, and shortcodes write it when the page opens. The page itself is never requested,
 * so reading thousands of them does not slow the site down.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Content {

	const BROKEN = 'pex_seo_broken_shortcodes';

	/** Forms, carts and account pages: nothing to read, and some redirect the visitor. */
	const NOT_READ = '/cart|checkout|account|login|register|logout|password|order_tracking|form/i';

	/** Elementor widgets without text of the page. */
	const SILENT = array( 'form', 'login', 'nav-menu', 'mega-menu', 'search', 'search-form', 'spacer', 'divider', 'menu-anchor' );

	/** @var array Last page read, because its title, description, text and links are needed together. */
	private static $last = array( '', '' );

	/** @var string Shortcode being run. */
	private static $running = '';

	/** @var bool */
	private static $guarded = false;

	/**
	 * HTML with the text, headings, links and pictures of a page.
	 *
	 * @param bool $run Also run the shortcodes. Only for the analysis, never while a page is being shown.
	 */
	public static function html( \WP_Post $post, bool $run = false ): string {
		$key = $post->ID . ( $run ? 'r' : '' ) . md5( $post->post_title . $post->post_content );
		if ( self::$last[0] === $key ) {
			return self::$last[1];
		}
		$html = self::elementor( $post );
		$html = '' === $html ? $post->post_content : $html;
		/**
		 * Filters what is read of a page, for plugins and themes that show content they keep elsewhere.
		 *
		 * @param string   $html HTML of the page, without header and footer. May have shortcodes.
		 * @param \WP_Post $post The page.
		 */
		$html = (string) apply_filters( 'pex_seo_content', $html, $post );
		if ( $run ) {
			$html = self::run( $html, $post );
		}
		self::$last = array( $key, $html );
		return $html;
	}

	/** Forgets the last page read. */
	public static function forget() {
		self::$last = array( '', '' );
	}

	/** Replaces the shortcodes with what they show. */
	private static function run( string $html, \WP_Post $post ): string {
		if ( false === strpos( $html, '[' ) || '' !== $post->post_password ) {
			return $html;
		}
		if ( ! self::$guarded ) {
			self::$guarded = true;
			register_shutdown_function( array( self::class, 'note_broken' ) );
		}
		$broken = (array) get_option( self::BROKEN, array() );
		$skip   = static function ( $output, $tag ) use ( $broken ) {
			if ( preg_match( self::NOT_READ, $tag ) || ( $broken[ $tag ] ?? 0 ) > time() - MONTH_IN_SECONDS ) {
				return '';
			}
			self::$running = $tag;
			return $output;
		};
		$before = $GLOBALS['post'] ?? null;
		$level  = ob_get_level();
		add_filter( 'pre_do_shortcode_tag', $skip, 10, 2 );
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- shortcodes ask which page they are on; put back below.
		setup_postdata( $post );
		ob_start();
		try {
			$html = do_shortcode( $html );
		} catch ( \Throwable $e ) {
			unset( $e ); // A shortcode that needs the real page: the rest is still worth reading.
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		self::$running   = '';
		$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $before instanceof \WP_Post ) {
			setup_postdata( $before );
		}
		remove_filter( 'pre_do_shortcode_tag', $skip, 10 );
		return $html;
	}

	/** A shortcode that ended the request is left out from then on, so the analysis can go past that page. */
	public static function note_broken() {
		if ( '' !== self::$running ) {
			$broken                   = (array) get_option( self::BROKEN, array() );
			$broken[ self::$running ] = time();
			update_option( self::BROKEN, $broken, false );
		}
	}

	/** The page as saved by Elementor, or an empty string. */
	private static function elementor( \WP_Post $post, int $depth = 0 ): string {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return ''; // Without Elementor the site shows the post content.
		}
		if ( 'builder' !== get_post_meta( $post->ID, '_elementor_edit_mode', true ) && 'elementor_library' !== $post->post_type ) {
			return '';
		}
		$data = get_post_meta( $post->ID, '_elementor_data', true );
		$data = is_string( $data ) ? json_decode( $data, true ) : $data;
		return is_array( $data ) ? trim( self::elements( $data, $post, $depth ) ) : '';
	}

	private static function elements( array $elements, \WP_Post $post, int $depth ): string {
		$html = '';
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$widget = (string) ( $element['widgetType'] ?? '' );
			if ( ! in_array( $widget, self::SILENT, true ) ) {
				$settings = self::settings( (array) ( $element['settings'] ?? array() ), $post );
				if ( 'template' === $widget && $depth < 3 && ! empty( $settings['template_id'] ) ) {
					$template = get_post( (int) $settings['template_id'] );
					$html    .= $template && 'publish' === $template->post_status ? self::elementor( $template, $depth + 1 ) : '';
				} elseif ( 'shortcode' === $widget ) {
					$html .= "\n" . ( is_string( $settings['shortcode'] ?? '' ) ? $settings['shortcode'] ?? '' : '' ) . "\n";
				} else {
					$html .= self::widget( $settings, $widget );
				}
			}
			$html .= self::elements( (array) ( $element['elements'] ?? array() ), $post, $depth );
		}
		return $html;
	}

	/** Settings with plain values: newer widgets wrap each value, and some come from the page itself. */
	private static function settings( array $settings, \WP_Post $post ): array {
		$settings = self::unwrap( $settings );
		$dynamic  = $settings['__dynamic__'] ?? array();
		unset( $settings['__dynamic__'] );
		foreach ( is_array( $dynamic ) ? $dynamic : array() as $name => $tag ) {
			if ( ! is_string( $tag ) || ! preg_match( '/\bname="([^"]+)"/', $tag, $m ) ) {
				continue;
			}
			$from = preg_match( '/\bsettings="([^"]*)"/', $tag, $s ) ? (array) json_decode( urldecode( $s[1] ), true ) : array();
			$url  = '';
			if ( ! empty( $from['post_id'] ) ) {
				$url = (string) get_permalink( (int) $from['post_id'] );
			} elseif ( ! empty( $from['taxonomy_id'] ) ) {
				$url = get_term_link( (int) $from['taxonomy_id'] );
				$url = is_string( $url ) ? $url : '';
			} elseif ( isset( $from['url'] ) ) {
				$url = is_array( $from['url'] ) ? (string) ( $from['url']['url'] ?? '' ) : (string) $from['url'];
			} elseif ( 'site-url' === $m[1] ) {
				$url = home_url( '/' );
			}
			if ( '' !== $url ) {
				$settings[ $name ] = array( 'url' => $url );
			} elseif ( in_array( $m[1], array( 'post-title', 'page-title' ), true ) ) {
				$settings[ $name ] = $post->post_title;
			} elseif ( 'post-excerpt' === $m[1] ) {
				$settings[ $name ] = $post->post_excerpt;
			}
		}
		return $settings;
	}

	/** @param mixed $value Setting. */
	private static function unwrap( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( isset( $value['$$type'] ) && array_key_exists( 'value', $value ) ) {
			return self::unwrap( $value['value'] );
		}
		if ( isset( $value['destination'] ) ) {
			$value['url'] = $value['destination'];
		}
		return array_map( array( self::class, 'unwrap' ), $value );
	}

	/** Texts, link and pictures of one widget, or of one line of a list inside it. */
	private static function widget( array $settings, string $widget ): string {
		$html = '';
		$url  = '';
		foreach ( $settings as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || '_' === $name[0] ) {
				continue; // Name in the editor's side panel, CSS classes and the like.
			}
			if ( is_string( $value ) ) {
				if ( '' === trim( $value ) || ! preg_match( '/(^|_)(title|text|editor|content|description|heading|caption|html|name|job|answer|question|prefix|suffix)$/', $name ) || ! self::is_text( $value, $name ) ) {
					continue;
				}
				$level = 'title' === $name && 'heading' === substr( $widget, -7 ) ? $settings['header_size'] ?? $settings['tag'] ?? 'h2' : '';
				$level = preg_match( '/(^|_)title$/', $name ) && '' === $level ? $settings['title_size'] ?? $settings['title_tag'] ?? $settings['title_html_tag'] ?? 'h3' : $level;
				if ( '' !== $level ) {
					$tag   = is_string( $level ) && preg_match( '/^h[1-6]$/', $level ) ? $level : 'p';
					$html .= "<$tag>$value</$tag>\n";
				} elseif ( preg_match( '#<(p|div|ul|ol|h[1-6]|table|section|blockquote)\b#i', $value ) || '[' === $value[0] ) {
					$html .= $value . "\n";
				} else {
					$html .= '<p>' . $value . "</p>\n";
				}
			} elseif ( is_array( $value ) ) {
				if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
					if ( false !== strpos( $name, 'link' ) || false !== strpos( $name, 'url' ) ) {
						$url = '' === $url ? $value['url'] : $url;
					} elseif ( preg_match( '/^(image|photo|picture|testimonial_image|graphic_image|bg_image)$/', $name ) ) {
						$html .= self::picture( $value );
					}
				} else {
					// Lists: icon lists, tabs, accordions, galleries, slides, prices.
					foreach ( $value as $item ) {
						if ( is_array( $item ) && isset( $item['url'], $item['id'] ) && preg_match( '/gallery|carousel|slides/', $name . $widget ) ) {
							$html .= self::picture( $item );
						} elseif ( is_array( $item ) ) {
							$html .= self::widget( $item, '' );
						}
					}
				}
			}
		}
		return '' === $url ? $html : $html . '<a href="' . esc_url( $url ) . "\"></a>\n";
	}

	/** Settings such as "content": "middle" have the name of a text, but are choices. */
	private static function is_text( string $value, string $name ): bool {
		return preg_match( '/^(title|text|editor|heading|tab_title|tab_content|item_title|title_text|description_text|button_text|html)$/', $name ) || preg_match( '/[\s<\[]|[^\x00-\x7F]/', trim( $value ) );
	}

	private static function picture( array $image ): string {
		$id = (int) ( $image['id'] ?? 0 );
		$src = is_string( $image['url'] ) ? $image['url'] : '';
		if ( '' === $src || false !== strpos( $src, '/elementor/assets/images/placeholder' ) ) {
			return '';
		}
		// The page shows the alternative text kept in the media library.
		$alt = $image['alt'] ?? '';
		$alt = $id && ! $alt ? trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) : $alt;
		return '<img' . ( $id ? ' class="wp-image-' . $id . '"' : '' ) . ' src="' . esc_url( $src ) . '"' . ( is_string( $alt ) && '' !== $alt ? ' alt="' . esc_attr( $alt ) . '"' : '' ) . ">\n";
	}
}
