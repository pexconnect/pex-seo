<?php
/**
 * Structured data and breadcrumbs.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public static function output() {
		if ( is_404() || is_search() ) {
			return;
		}
		$graph = apply_filters( 'pex_seo_schema_graph', array_merge( self::graph(), self::extra() ) );
		$json  = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array_values( $graph ),
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
		);
		if ( $json ) {
			echo '<script type="application/ld+json">' . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with < > & hex-encoded.
		}
	}

	/** The structured data written by hand for this page. */
	private static function extra(): array {
		$post = Frontend::current_post();
		$term = get_queried_object();
		$json = $post ? Meta::get( 'post', $post->ID )['schema'] : ( $term instanceof \WP_Term ? Meta::get( 'term', $term->term_id )['schema'] : '' );
		$data = $json ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) ) {
			return array();
		}
		$nodes = isset( $data['@graph'] ) ? $data['@graph'] : ( isset( $data['@type'] ) ? array( $data ) : $data );
		$out   = array();
		foreach ( (array) $nodes as $node ) {
			if ( is_array( $node ) && isset( $node['@type'] ) ) {
				unset( $node['@context'] );
				$vars  = $vars ?? self::vars( $post, $term );
				$out[] = self::fill( $node, $vars );
			}
		}
		return $out;
	}

	/** What the {variables} in structured data stand for on this page. */
	private static function vars( ?\WP_Post $post, $term ): array {
		$d    = Frontend::data();
		$b    = Options::get( 'business' );
		$vars = array(
			'seo_title'       => $d['title'],
			'seo_description' => $d['description'],
			'url'             => $d['canonical'],
			'image'           => $d['image'],
			'published'       => $post ? (string) get_the_date( 'c', $post ) : '',
			'modified'        => $post ? (string) get_the_modified_date( 'c', $post ) : '',
			'site'            => get_bloginfo( 'name' ),
			'tagline'         => get_bloginfo( 'description' ),
			'sep'             => Options::get( 'separator' ),
			'year'            => wp_date( 'Y' ),
			'business'        => $b['name'] ? $b['name'] : get_bloginfo( 'name' ),
			'business_url'    => home_url( '/' ),
			'business_logo'   => $b['logo'],
		);
		return $vars + ( $post ? Template::post_vars( $post ) : ( $term instanceof \WP_Term ? Template::term_vars( $term ) : array() ) );
	}

	/** Replaces only the known variables: other text between braces may belong to schema.org. */
	private static function fill( array $node, array $vars ): array {
		$list = isset( $node[0] );
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$node[ $key ] = self::fill( $value, $vars );
			} elseif ( is_string( $value ) && false !== strpos( $value, '{' ) ) {
				$text = trim(
					preg_replace_callback(
						'/\{([a-z_]+)\}/',
						static function ( $m ) use ( $vars ) {
							return isset( $vars[ $m[1] ] ) ? Template::plain( (string) $vars[ $m[1] ] ) : $m[0];
						},
						$value
					)
				);
				if ( '' === $text ) {
					unset( $node[ $key ] );
				} else {
					$node[ $key ] = $text;
				}
			}
		}
		return $list ? array_values( $node ) : $node;
	}

	private static function graph(): array {
		$d    = Frontend::data();
		$b    = Options::get( 'business' );
		$home = home_url( '/' );
		$lang = get_bloginfo( 'language' );

		$org = array(
			'@type'      => $b['type'],
			'@id'        => $home . '#organization',
			'name'       => $b['name'] ? $b['name'] : get_bloginfo( 'name' ),
			'url'        => $home,
			'telephone'  => $b['phone'],
			'email'      => $b['email'],
			'priceRange' => 'Organization' === $b['type'] ? '' : $b['price_range'],
			'sameAs'     => $b['profiles'] ? explode( "\n", $b['profiles'] ) : array(),
		);
		$logo = $b['logo'] ? $b['logo'] : (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' );
		if ( $logo ) {
			$org['logo']  = $logo;
			$org['image'] = $logo;
		}
		$address = array_filter(
			array(
				'streetAddress'   => $b['street'],
				'addressLocality' => $b['locality'],
				'postalCode'      => $b['postal_code'],
				'addressCountry'  => $b['country'],
			)
		);
		if ( $address ) {
			$org['address'] = array( '@type' => 'PostalAddress' ) + $address;
		}
		if ( 'Organization' !== $b['type'] ) {
			if ( '' !== $b['latitude'] && '' !== $b['longitude'] ) {
				$org['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $b['latitude'],
					'longitude' => (float) $b['longitude'],
				);
			}
			// One line per rule, in the schema.org format: "Mo-Fr 09:00-18:00".
			$org['openingHours'] = array_values( array_filter( array_map( 'trim', explode( "\n", $b['hours'] ) ) ) );
		}
		$graph = array(
			array_filter( $org ),
			array(
				'@type'      => 'WebSite',
				'@id'        => $home . '#website',
				'url'        => $home,
				'name'       => get_bloginfo( 'name' ),
				'inLanguage' => $lang,
				'publisher'  => array( '@id' => $home . '#organization' ),
			),
		);
		$url   = $d['canonical'];
		if ( ! $url ) {
			return $graph;
		}
		$post = Frontend::current_post();
		$page = array(
			'@type'       => $post ? 'WebPage' : 'CollectionPage',
			'@id'         => $url . '#webpage',
			'url'         => $url,
			'name'        => $d['title'],
			'description' => $d['description'],
			'inLanguage'  => $lang,
			'isPartOf'    => array( '@id' => $home . '#website' ),
		);
		if ( is_front_page() ) {
			$page['@type'] = 'WebPage';
			$page['about'] = array( '@id' => $home . '#organization' );
		}
		if ( $post ) {
			$page['datePublished'] = get_the_date( 'c', $post );
			$page['dateModified']  = get_the_modified_date( 'c', $post );
		}
		$crumbs = self::trail();
		if ( count( $crumbs ) > 1 ) {
			$items = array();
			foreach ( $crumbs as $i => $crumb ) {
				$items[] = array_filter(
					array(
						'@type'    => 'ListItem',
						'position' => $i + 1,
						'name'     => $crumb[0],
						'item'     => $crumb[1],
					)
				);
			}
			$page['breadcrumb'] = array( '@id' => $url . '#breadcrumb' );
			$graph[]            = array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $url . '#breadcrumb',
				'itemListElement' => $items,
			);
		}
		$product = $post && is_singular() ? Products::schema( $post ) : null;
		if ( $product ) {
			$graph[]            = $product;
			$page['mainEntity'] = array( '@id' => $product['@id'] );
		}
		$graph[] = array_filter( $page );
		if ( $post && is_singular( 'post' ) ) {
			$graph[] = array_filter(
				array(
					'@type'            => 'BlogPosting',
					'@id'              => $url . '#article',
					'headline'         => Template::plain( $post->post_title ),
					'description'      => $d['description'],
					'image'            => $d['image'],
					'datePublished'    => get_the_date( 'c', $post ),
					'dateModified'     => get_the_modified_date( 'c', $post ),
					'author'           => array_filter(
						array(
							'@type' => 'Person',
							'name'  => get_the_author_meta( 'display_name', (int) $post->post_author ),
							'url'   => Options::get( 'author_redirect' ) ? '' : get_author_posts_url( (int) $post->post_author ),
						)
					),
					'publisher'        => array( '@id' => $home . '#organization' ),
					'mainEntityOfPage' => array( '@id' => $url . '#webpage' ),
					'inLanguage'       => $lang,
				)
			);
		}
		return $graph;
	}

	/** List of [ name, url ] from the home page to the current one. */
	public static function trail(): array {
		$trail = array( array( __( 'Home', 'pex-seo' ), home_url( '/' ) ) );
		if ( is_front_page() ) {
			return $trail;
		}
		$obj  = get_queried_object();
		$post = Frontend::current_post();
		if ( $post ) {
			$type = get_post_type_object( $post->post_type );
			if ( 'post' === $post->post_type || 'product' === $post->post_type ) {
				$tax   = 'post' === $post->post_type ? 'category' : 'product_cat';
				$terms = get_the_terms( $post, $tax );
				if ( is_array( $terms ) ) {
					$trail = array_merge( $trail, self::term_trail( $terms[0] ) );
				}
			} elseif ( $type && $type->has_archive ) {
				$trail[] = array( $type->labels->name, (string) get_post_type_archive_link( $post->post_type ) );
			}
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $id ) {
				$trail[] = array( Template::plain( get_the_title( $id ) ), (string) get_permalink( $id ) );
			}
			$trail[] = array( Template::plain( $post->post_title ), (string) get_permalink( $post ) );
		} elseif ( $obj instanceof \WP_Term ) {
			$trail = array_merge( $trail, self::term_trail( $obj ) );
		} elseif ( $obj instanceof \WP_Post_Type ) {
			$trail[] = array( $obj->labels->name, (string) get_post_type_archive_link( $obj->name ) );
		} elseif ( $obj instanceof \WP_User ) {
			$trail[] = array( $obj->display_name, get_author_posts_url( $obj->ID ) );
		}
		return $trail;
	}

	private static function term_trail( \WP_Term $term ): array {
		$out = array();
		foreach ( array_merge( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ), array( $term->term_id ) ) as $id ) {
			$t    = get_term( $id, $term->taxonomy );
			$link = $t instanceof \WP_Term ? get_term_link( $t ) : '';
			if ( $link && ! is_wp_error( $link ) ) {
				$out[] = array( $t->name, $link );
			}
		}
		return $out;
	}

	public static function breadcrumbs_html(): string {
		$trail = self::trail();
		$last  = count( $trail ) - 1;
		if ( $last < 1 ) {
			return '';
		}
		$parts = array();
		foreach ( $trail as $i => $crumb ) {
			$parts[] = $i === $last
				? '<span aria-current="page">' . esc_html( $crumb[0] ) . '</span>'
				: '<a href="' . esc_url( $crumb[1] ) . '">' . esc_html( $crumb[0] ) . '</a>';
		}
		return '<nav class="pex-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumbs', 'pex-seo' ) . '">' . implode( ' <span aria-hidden="true">›</span> ', $parts ) . '</nav>';
	}
}
