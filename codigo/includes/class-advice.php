<?php
/**
 * What each page can still gain in Google, and what to change to get there.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Advice {
	/** Typical share of clicks by position in the results. Only used to compare pages with each other. */
	const RATE = array( 1 => 0.28, 0.15, 0.1, 0.07, 0.05, 0.04, 0.03, 0.025, 0.02, 0.018 );
	/** How much of that gain each kind of problem can hold back. */
	const WEIGHT = array(
		'title_duplicate'       => 1,
		'description_duplicate' => 0.6,
		'description'           => 0.6,
		'description_auto'      => 0.4,
		'title_length'          => 0.6,
		'keyword_title'         => 1,
		'keyword_duplicate'     => 0.7,
		'keyword_intro'         => 0.5,
		'orphan'                => 0.8,
		'words'                 => 0.8,
		'internal_links'        => 0.3,
		'product_price'         => 0.5,
		'headings'              => 0.3,
	);
	const SMALL_WORDS = array( 'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'nos', 'nas', 'para', 'por', 'com', 'sem', 'que', 'um', 'uma', 'os', 'as', 'ao', 'the', 'of', 'in', 'on', 'for', 'and', 'to', 'with', 'near' );

	private static function rate( float $position ): float {
		$place = max( 1, (int) round( $position ) );
		return self::RATE[ $place ] ?? ( $place <= 20 ? 0.008 : 0.002 );
	}

	/** Extra clicks in 28 days if the page rose two places, given how often it is seen today. */
	public static function gain( array $numbers ): float {
		if ( empty( $numbers['impressions'] ) ) {
			return 0;
		}
		$now  = $numbers['clicks'] / $numbers['impressions'];
		$goal = self::rate( max( 1, $numbers['position'] - 2 ) );
		return max( 0, $numbers['impressions'] * ( $goal - $now ) );
	}

	/** Estimated gain by page, or null when there is no Google data. */
	public static function gains(): ?array {
		$data = get_option( Google::DATA, array() );
		if ( empty( $data['posts'] ) ) {
			return null;
		}
		return array_map( array( self::class, 'gain' ), $data['posts'] );
	}

	private static function words( string $text ): array {
		$out = array();
		foreach ( explode( ' ', Analyzer::fold( $text ) ) as $word ) {
			if ( strlen( $word ) > 1 && ! in_array( $word, self::SMALL_WORDS, true ) ) {
				$out[] = strlen( $word ) > 3 ? rtrim( $word, 's' ) : $word; // Singular and plural count as the same.
			}
		}
		return array_unique( $out );
	}

	/**
	 * Up to four concrete changes for one search on one page, the most useful first.
	 *
	 * @return array[] Each with text and, for links, the pages to link from.
	 */
	public static function for_query( \WP_Post $post, string $query ): array {
		$wanted = self::words( $query );
		if ( ! $wanted ) {
			return array();
		}
		$has  = static function ( string $where ) use ( $wanted ) {
			return ! array_diff( $wanted, self::words( $where ) );
		};
		$page = Template::for_post( $post );
		$html = Content::html( $post, true );
		$text = Template::plain( $html );
		$out  = array();
		$say  = static function ( string $line, array $links = array() ) use ( &$out ) {
			$out[] = array(
				'text'  => $line,
				'links' => $links,
			);
		};

		if ( ! $has( $page['title'] ) ) {
			/* translators: %s: a search. */
			$say( sprintf( __( 'Put "%s" in the SEO title.', 'pex-seo' ), $query ) );
		}
		if ( ! $has( $text ) ) {
			/* translators: %s: a search. */
			$say( sprintf( __( 'The text does not mention "%s". Add a paragraph that answers this search.', 'pex-seo' ), $query ) );
		} else {
			if ( ! $has( implode( ' ', array_slice( preg_split( '/\s+/u', $text ), 0, 100 ) ) ) ) {
				/* translators: %s: a search. */
				$say( sprintf( __( 'Mention "%s" right at the start of the text.', 'pex-seo' ), $query ) );
			}
			preg_match_all( '#<h[1-4]\b[^>]*>(.*?)</h[1-4]>#is', $html, $m );
			if ( ! array_filter( $m[1], $has ) && ! $has( $post->post_title ) ) {
				/* translators: %s: a search. */
				$say( sprintf( __( 'Give "%s" a subheading of its own.', 'pex-seo' ), $query ) );
			}
		}
		$rival = self::rival( $post->ID, $query );
		if ( $rival ) {
			/* translators: 1: page title, 2: page title. */
			$say( sprintf( __( 'The page "%1$s" also appears for this search. Link from it to "%2$s", so Google knows which one to show.', 'pex-seo' ), $rival, Template::plain( $post->post_title ) ) );
		}
		$links = array_slice( Audit::link_suggestions( $post, $query ), 0, 3 );
		if ( $links ) {
			$say( __( 'Link to this page from:', 'pex-seo' ), $links );
		}
		if ( ! $has( $page['description'] ) ) {
			/* translators: %s: a search. */
			$say( sprintf( __( 'Mention "%s" in the SEO description, so people see their search there.', 'pex-seo' ), $query ) );
		}
		if ( ! $out ) {
			$say( __( 'The page already covers this search well. What helps now is more complete information than the other results, and links from other sites.', 'pex-seo' ) );
		}
		return array_slice( $out, 0, 4 );
	}

	/** Title of another page of the site that shows up for the same search. */
	private static function rival( int $id, string $query ): string {
		$data = get_option( Google::DATA, array() );
		foreach ( $data['posts'] ?? array() as $other => $row ) {
			if ( (int) $other !== $id && in_array( $query, array_column( $row['queries'], 'query' ), true ) ) {
				return Template::plain( (string) get_post_field( 'post_title', (int) $other ) );
			}
		}
		return '';
	}
}
