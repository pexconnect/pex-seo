<?php
/**
 * On-page checks. One engine for the editor, the audit and the AI abilities.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Analyzer {

	/**
	 * @param array $in title, description, keyword, content (HTML), url, thumbnail (bool).
	 * @return array{score:int,checks:array}
	 */
	public static function run( array $in ): array {
		$html   = (string) $in['content'];
		$text   = Template::plain( $html );
		$words  = $text ? count( preg_split( '/\s+/u', $text ) ) : 0;
		$key    = self::fold( $in['keyword'] ?? '' );
		$checks = array();
		$add    = static function ( string $id, string $status, int $weight, string $label ) use ( &$checks ) {
			$checks[] = compact( 'id', 'status', 'weight', 'label' );
		};

		$len = mb_strlen( $in['title'] );
		if ( $len >= 30 && $len <= 60 ) {
			$add( 'title_length', 'good', 10, __( 'The title has a good length.', 'pex-seo' ) );
		} elseif ( $len > 60 ) {
			/* translators: %d: number of characters. */
			$add( 'title_length', 'warn', 10, sprintf( __( 'The title has %d characters and may be cut in Google. Aim for up to 60.', 'pex-seo' ), $len ) );
		} else {
			/* translators: %d: number of characters. */
			$add( 'title_length', $len ? 'warn' : 'bad', 10, sprintf( __( 'The title has only %d characters. There is room to say more.', 'pex-seo' ), $len ) );
		}

		$len = mb_strlen( $in['description'] );
		if ( 0 === $len ) {
			$add( 'description', 'bad', 10, __( 'There is no description.', 'pex-seo' ) );
		} elseif ( $len < 70 ) {
			$add( 'description', 'warn', 10, __( 'The description is short. Aim for 70 to 160 characters.', 'pex-seo' ) );
		} elseif ( $len > 160 ) {
			$add( 'description', 'warn', 10, __( 'The description is long and may be cut. Aim for 70 to 160 characters.', 'pex-seo' ) );
		} else {
			$add( 'description', 'good', 10, __( 'The description has a good length.', 'pex-seo' ) );
		}

		if ( '' === $key ) {
			$add( 'keyword', 'warn', 10, __( 'Choose a focus keyword to check whether the page answers it.', 'pex-seo' ) );
		} else {
			$has = static function ( string $where ) use ( $key ) {
				return false !== strpos( ' ' . self::fold( $where ) . ' ', ' ' . $key . ' ' );
			};
			$add( 'keyword_title', $has( $in['title'] ) ? 'good' : 'bad', 15, $has( $in['title'] ) ? __( 'The keyword is in the title.', 'pex-seo' ) : __( 'The keyword is missing from the title.', 'pex-seo' ) );
			$add( 'keyword_description', $has( $in['description'] ) ? 'good' : 'warn', 5, $has( $in['description'] ) ? __( 'The keyword is in the description.', 'pex-seo' ) : __( 'The keyword is missing from the description.', 'pex-seo' ) );
			$path = '/' === wp_parse_url( $in['url'], PHP_URL_PATH ) ? $in['title'] : rawurldecode( $in['url'] );
			$add( 'keyword_url', $has( $path ) ? 'good' : 'warn', 5, $has( $path ) ? __( 'The keyword is in the address.', 'pex-seo' ) : __( 'The keyword is missing from the address. On a page that already ranks, do not change the address just for this.', 'pex-seo' ) );
			$start = implode( ' ', array_slice( preg_split( '/\s+/u', $text ), 0, 100 ) );
			$add( 'keyword_intro', $has( $start ) ? 'good' : 'warn', 10, $has( $start ) ? __( 'The keyword appears early in the text.', 'pex-seo' ) : __( 'The keyword does not appear in the first 100 words.', 'pex-seo' ) );
		}

		if ( $words >= 300 ) {
			/* translators: %d: number of words. */
			$add( 'words', 'good', 10, sprintf( __( 'The page has %d words.', 'pex-seo' ), $words ) );
		} else {
			/* translators: %d: number of words. */
			$add( 'words', $words < 50 ? 'bad' : 'warn', 10, sprintf( __( 'The page has only %d words. Check that it answers what people are looking for.', 'pex-seo' ), $words ) );
		}
		if ( $words >= 300 ) {
			$sub = preg_match( '/<h[23]\b/i', $html );
			$add( 'headings', $sub ? 'good' : 'warn', 10, $sub ? __( 'The text is split with subheadings.', 'pex-seo' ) : __( 'Split the text with subheadings.', 'pex-seo' ) );
		}

		$missing = self::images_without_alt( $html );
		if ( $missing ) {
			/* translators: %d: number of images. */
			$add( 'image_alt', 'warn', 10, sprintf( _n( '%d image has no alternative text.', '%d images have no alternative text.', $missing, 'pex-seo' ), $missing ) );
		} elseif ( preg_match( '/<img\b/i', $html ) ) {
			$add( 'image_alt', 'good', 10, __( 'All images have alternative text.', 'pex-seo' ) );
		}

		$internal = count( self::internal_links( $html ) );
		$add( 'internal_links', $internal ? 'good' : 'warn', 10, $internal ? __( 'The page links to other pages of the site.', 'pex-seo' ) : __( 'Add links to other pages of the site.', 'pex-seo' ) );

		$total  = 0;
		$points = 0;
		foreach ( $checks as $check ) {
			$total  += $check['weight'];
			$points += 'good' === $check['status'] ? $check['weight'] : ( 'warn' === $check['status'] ? $check['weight'] / 3 : 0 );
		}
		return array(
			'score'  => $total ? (int) round( 100 * $points / $total ) : 0,
			'checks' => $checks,
		);
	}

	public static function for_post( \WP_Post $post, array $meta = array(), ?string $content = null ): array {
		$meta += Meta::get( 'post', $post->ID );
		$text  = Template::for_post( $post, $meta );
		return $text + self::run(
			$text + array(
				'keyword' => '' !== $meta['keyword'] ? $meta['keyword'] : Meta::defaults( $post )['keyword'],
				'content' => $content ?? Content::html( $post, true ),
				'url'     => (string) get_permalink( $post ),
			)
		);
	}

	/** Lower case, no accents, words separated by one space. */
	public static function fold( string $text ): string {
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( Template::plain( $text ) ) ) ) );
	}

	private static function images_without_alt( string $html ): int {
		$count = 0;
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'img' ) ) {
			// An empty alt="" is the correct way to mark a decorative image.
			if ( null === $tags->get_attribute( 'alt' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/** Absolute URLs of links to this site. */
	public static function internal_links( string $html ): array {
		$home = wp_parse_url( home_url() );
		$host = $home['host'];
		$root = $home['scheme'] . '://' . $host . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$out  = array();
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'a' ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href || '#' === $href[0] ) {
				continue;
			}
			if ( '/' === $href[0] && '//' !== substr( $href, 0, 2 ) ) {
				$href = $root . $href;
			}
			if ( wp_parse_url( $href, PHP_URL_HOST ) === $host ) {
				$out[ strtok( $href, '#' ) ] = true;
			}
		}
		return array_keys( $out );
	}
}
