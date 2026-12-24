<?php
/**
 * Products: price and availability for search engines, from WooCommerce or from any content type.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Products {
	const STATES = array( 'InStock', 'OutOfStock', 'PreOrder', 'BackOrder' );
	const FEED   = '/pex-products.xml';

	public static function init() {
		// The theme may or may not print WooCommerce's own version; with ours on the page, that would be a duplicate.
		add_filter( 'woocommerce_structured_data_product', array( self::class, 'replace_woo' ), 20, 2 );
		add_filter( 'woocommerce_structured_data_breadcrumblist', '__return_empty_array', 20 );
		if ( Options::get( 'products' )['feed'] ) {
			add_action( 'template_redirect', array( self::class, 'feed' ), 0 );
		}
	}

	public static function replace_woo( $markup, $product ) {
		return is_singular( 'product' ) && $product instanceof \WC_Product && self::schema( get_post( $product->get_id() ) ) ? array() : $markup;
	}

	/** The content type that holds the products, or an empty string. */
	public static function type(): string {
		$type = Options::get( 'products' )['type'];
		if ( '' === $type && class_exists( 'WooCommerce' ) ) {
			$type = 'product';
		}
		return isset( Options::post_types()[ $type ] ) ? $type : '';
	}

	/** Reads "19,00 €", "1.234,50", "1,234.50" or "19". Text such as "on request" gives null. */
	public static function parse_price( string $text ): ?float {
		if ( ! preg_match( '/\d[\d.,\s\x{00A0}]*/u', $text, $m ) ) {
			return null;
		}
		$n     = rtrim( preg_replace( '/[\s\x{00A0}]+/u', '', $m[0] ), '.,' );
		$comma = strrpos( $n, ',' );
		$dot   = strrpos( $n, '.' );
		if ( false !== $comma && false !== $dot ) {
			$n = $comma > $dot ? str_replace( array( '.', ',' ), array( '', '.' ), $n ) : str_replace( ',', '', $n );
		} elseif ( false !== $comma || false !== $dot ) {
			$mark = false !== $comma ? ',' : '.';
			// "1.250" is a thousand; "19,5" and "19,00" are decimals.
			$thousands = substr_count( $n, $mark ) > 1 || 3 === strlen( $n ) - strrpos( $n, $mark ) - 1;
			$n         = str_replace( $mark, $thousands ? '' : '.', $n );
		}
		$price = (float) $n;
		return $price > 0 ? round( $price, 2 ) : null;
	}

	public static function parse_stock( string $text, string $otherwise ): string {
		$fold = Analyzer::fold( $text );
		if ( '' === $fold ) {
			return '' !== trim( $text ) && is_numeric( trim( $text ) ) ? 'OutOfStock' : $otherwise;
		}
		if ( is_numeric( trim( $text ) ) ) {
			return (float) $text > 0 ? 'InStock' : 'OutOfStock';
		}
		return preg_match( '/esgotad|indisponiv|sem stock|sold ?out|out ?of ?stock|outofstock|unavailable|^(no|nao|false|off)$/', $fold ) ? 'OutOfStock' : 'InStock';
	}

	private static function field( int $id, string $key ): string {
		$value = '' === $key ? '' : get_post_meta( $id, $key, true );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** What search engines will be told about one product; null when the post is not a product. */
	public static function read( \WP_Post $post, array $meta = array() ): ?array {
		if ( '' === self::type() || self::type() !== $post->post_type ) {
			return null;
		}
		$o     = Options::get( 'products' );
		$meta += Meta::get( 'post', $post->ID );
		$out   = array(
			'price'        => null,
			'currency'     => $o['currency'],
			'availability' => $o['stock_default'],
			'sku'          => '',
			'gtin'         => '',
			'brand'        => $o['brand'],
			'raw'          => '',
			'editable'     => true,
		);
		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				return null;
			}
			$states = array(
				'instock'     => 'InStock',
				'outofstock'  => 'OutOfStock',
				'onbackorder' => 'BackOrder',
			);
			$brands = taxonomy_exists( 'product_brand' ) ? get_the_terms( $post, 'product_brand' ) : false;
			$out    = array(
				'price'        => '' !== $product->get_price() ? round( (float) wc_get_price_to_display( $product ), wc_get_price_decimals() ) : null,
				'currency'     => get_woocommerce_currency(),
				'availability' => $states[ $product->get_stock_status() ] ?? 'InStock',
				'sku'          => (string) $product->get_sku(),
				'gtin'         => method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '',
				'brand'        => is_array( $brands ) ? $brands[0]->name : $o['brand'],
				'raw'          => '',
				'editable'     => false,
			);
			if ( ! $out['price'] ) {
				$out['price'] = null;
			}
			return $out;
		}
		$out['raw']   = self::field( $post->ID, $o['price_field'] );
		$out['price'] = self::parse_price( '' !== $meta['price'] ? $meta['price'] : $out['raw'] );
		$out['sku']   = self::field( $post->ID, $o['sku_field'] );

		$out['availability'] = in_array( $meta['availability'], self::STATES, true ) ? $meta['availability'] : self::parse_stock( self::field( $post->ID, $o['stock_field'] ), $o['stock_default'] );
		return $out;
	}

	private static function offer( array $p, string $url ): array {
		return array_filter(
			array(
				'@type'         => 'Offer',
				'url'           => $url,
				'price'         => number_format( $p['price'], 2, '.', '' ),
				'priceCurrency' => $p['currency'],
				'availability'  => $p['availability'] ? 'https://schema.org/' . $p['availability'] : '',
				'itemCondition' => 'https://schema.org/NewCondition',
				'seller'        => array( '@id' => home_url( '/' ) . '#organization' ),
			)
		);
	}

	/** Structured data; null without a price, because Google rejects a product with no offer. */
	public static function schema( \WP_Post $post ): ?array {
		$p = '' === $post->post_password ? self::read( $post ) : null;
		if ( ! $p || null === $p['price'] ) {
			return null;
		}
		$url  = (string) get_permalink( $post );
		$node = array(
			'@type'       => 'Product',
			'@id'         => $url . '#product',
			'name'        => Template::plain( $post->post_title ),
			'description' => Template::clip( '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : Content::html( $post ), 5000 ),
			'image'       => Template::image( $post ),
			'sku'         => $p['sku'],
			'gtin'        => $p['gtin'],
			'brand'       => $p['brand'] ? array(
				'@type' => 'Brand',
				'name'  => $p['brand'],
			) : null,
			'offers'      => self::offer( $p, $url ),
		);

		$woo = ! $p['editable'] ? wc_get_product( $post->ID ) : null;
		if ( $woo && $woo->get_review_count() && $woo->get_average_rating() > 0 ) {
			$node['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => (string) $woo->get_average_rating(),
				'reviewCount' => (int) $woo->get_review_count(),
			);
		}
		if ( $woo && $woo->is_type( 'variable' ) ) {
			$variants = array();
			foreach ( array_slice( $woo->get_visible_children(), 0, 50 ) as $id ) {
				$v = wc_get_product( $id );
				if ( ! $v || '' === $v->get_price() || (float) $v->get_price() <= 0 ) {
					continue;
				}
				$variants[] = array_filter(
					array(
						'@type'  => 'Product',
						'name'   => Template::plain( $v->get_name() ),
						'sku'    => (string) $v->get_sku(),
						'image'  => $v->get_image_id() ? (string) wp_get_attachment_image_url( (int) $v->get_image_id(), 'full' ) : $node['image'],
						'offers' => self::offer(
							array(
								'price'        => (float) wc_get_price_to_display( $v ),
								'currency'     => $p['currency'],
								'availability' => $v->is_on_backorder() ? 'BackOrder' : ( $v->is_in_stock() ? 'InStock' : 'OutOfStock' ),
							),
							$v->get_permalink()
						),
					)
				);
			}
			if ( $variants ) {
				unset( $node['offers'], $node['gtin'], $node['sku'] );
				$node['@type']          = 'ProductGroup';
				$node['productGroupID'] = $p['sku'] ? $p['sku'] : (string) $post->ID;
				$node['hasVariant']     = $variants;
			}
		}
		return array_filter( $node );
	}

	private static function published( int $limit ): array {
		return '' === self::type() ? array() : get_posts(
			array(
				'post_type'    => self::type(),
				'numberposts'  => $limit,
				'has_password' => false,
			)
		);
	}

	/** Fields that other plugins and themes keep for themselves. */
	const FOREIGN = '/^_?(rank_math|pex_seo|yoast|aioseo|seopress|elementor|edit_|wp_|wpml|icl_|trp_|thumbnail_id|oembed|pingme|encloseme|dp_|menu_item|jet_|jetpack|vc_|wpb_|et_|ast-|astra|site-|theme-|ocean|kad_|kadence|generate_|genesis|fusion|avada|bricks|uag|eael|uael|ekit|hfe|premium_|customize|monsterinsights|exactmetrics|googlesitekit|litespeed|rocket|wpo_|smush|ewww|shortpixel|imagify|autoptimize|cmplz|cookie|gdpr|mc4wp|wpforms|wpcf7|onesignal|publicize|sharing|amp_|amp$|slide_template|rs_|tribe_|pys_|post_views|views$)/i';
	/** Names of pictures, files and looks. */
	const MEDIA = '/galer|gallery|imag|foto|photo|picture|video|icon|banner|slider|thumb|anexo|attachment|ficheiro|colou?r|layout|template|sidebar/i';

	/**
	 * The fields filled in on the products of a type. Those that start with "_" count too: many sites keep the price there.
	 * "useful" marks the ones that could hold a price, a stock state or a reference; the screen can still show the rest.
	 */
	private static function fields( string $type ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_key k, LEFT( m.meta_value, 80 ) v FROM $wpdb->postmeta m JOIN ( SELECT ID FROM $wpdb->posts WHERE post_type = %s AND post_status = 'publish' ORDER BY ID DESC LIMIT 200 ) p ON p.ID = m.post_id WHERE m.meta_value <> '' ORDER BY m.meta_id", $type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$all  = array();
		foreach ( $rows as $row ) {
			$f = &$all[ $row->k ];
			$f = $f ?? array(
				'n'      => 0,
				'fit'    => 0,
				'prices' => 0,
				'sample' => '',
				'priced' => '',
			);
			++$f['n'];
			// Not a value of a product: long texts, stored lists, code, addresses, dates and lists of picture numbers.
			if ( mb_strlen( $row->v ) >= 60 || preg_match( '#^([aOs]:\d+:|[\[{<])|://|^\d{4}-\d\d-\d\d|^\d+(,\d+){2,}$|^\d{3,},\d{3,}$#', $row->v ) ) {
				continue;
			}
			++$f['fit'];
			$f['sample'] = '' === $f['sample'] ? $row->v : $f['sample'];
			// "V131" is a reference, not a price.
			if ( null !== self::parse_price( $row->v ) && ! preg_match( '/\pL\d/u', $row->v ) ) {
				++$f['prices'];
				$f['priced'] = '' === $f['priced'] ? $row->v : $f['priced'];
			}
		}
		unset( $f );
		uasort(
			$all,
			static function ( $a, $b ) {
				return $b['n'] <=> $a['n'];
			}
		);
		$out = array();
		foreach ( array_slice( $all, 0, 200, true ) as $key => $f ) {
			$key    = (string) $key;
			$useful = 2 * $f['fit'] > $f['n'] && ! preg_match( self::FOREIGN, $key ) && ! preg_match( self::MEDIA, $key );
			// How well the name fits: the plain word first, then names that contain it; old and promotional prices never.
			$price = 0;
			if ( $useful && $f['prices'] && ! preg_match( '/antig|old|regular|promo|desconto|discount|sale|custo|cost/iu', $key ) ) {
				$price = preg_match( '/^_?(pre(c|ç)o|price|pvp)$/iu', $key ) ? 2 : (int) preg_match( '/pre(c|ç)o|price|valor|pvp/iu', $key );
			}
			$out[] = array(
				'key'    => $key,
				'sample' => Template::plain( $f['prices'] ? $f['priced'] : $f['sample'] ),
				'useful' => $useful,
				'number' => $f['prices'] > 0,
				'price'  => $price,
				'stock'  => $useful ? (int) preg_match( '/stock|estoque|disponib|esgotad|availab/iu', $key ) : 0,
				'sku'    => $useful ? (int) preg_match( '/^_?(sku|ref|referencia|referência)$/iu', $key ) : 0,
			);
		}
		return $out;
	}

	private static function guess( array $fields, string $kind ): string {
		$best = '';
		$top  = 0;
		foreach ( $fields as $field ) {
			if ( $field[ $kind ] > $top ) {
				$top  = $field[ $kind ];
				$best = $field['key'];
			}
		}
		return $best;
	}

	/** Data for the Products screen. Proposes the type and the fields that are not chosen yet; nothing is saved here. */
	public static function screen( string $type = '' ): array {
		$types = Options::post_types();
		unset( $types['post'], $types['page'] );
		$saved  = Options::get( 'products' );
		$chosen = isset( $types[ $type ] ) ? $type : self::type();
		$fields = $chosen && 'product' !== $chosen ? self::fields( $chosen ) : array();
		if ( '' === $chosen ) {
			foreach ( array_keys( $types ) as $name ) {
				$found = self::fields( $name );
				if ( self::guess( $found, 'price' ) ) {
					$chosen = $name;
					$fields = $found;
					break;
				}
			}
		}
		$same    = $chosen === $saved['type'];
		$suggest = array();
		foreach ( array( 'price', 'stock', 'sku' ) as $kind ) {
			$suggest[ $kind . '_field' ] = $same && '' !== $saved['price_field'] ? $saved[ $kind . '_field' ] : self::guess( $fields, $kind );
		}
		$list = array();
		foreach ( self::published( 200 ) as $post ) {
			$p      = self::read( $post );
			$list[] = array(
				'id'           => $post->ID,
				'title'        => Template::plain( $post->post_title ),
				'image'        => Template::image( $post ),
				'price'        => $p['price'],
				'raw'          => $p['raw'],
				'currency'     => $p['currency'],
				'availability' => $p['availability'],
				'chosen'       => $p['editable'] && '' !== (string) get_post_meta( $post->ID, Meta::PREFIX . 'availability', true ),
			);
		}
		return array(
			'types'    => $types,
			'type'     => $chosen,
			'active'   => self::type(),
			'woo'      => 'product' === $chosen && class_exists( 'WooCommerce' ),
			'suggest'  => $suggest,
			'settings' => Options::get( 'products' ),
			'fields'   => $fields,
			'rows'     => $list,
			'feedUrl'  => home_url( self::FEED ),
		);
	}

	/** Sets the availability of several products; an empty state goes back to the product field. */
	public static function set_availability( array $ids, string $state ): array {
		$state = in_array( $state, self::STATES, true ) ? $state : '';
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( '' !== self::type() && get_post_type( $id ) === self::type() && current_user_can( 'edit_post', $id ) ) {
				Meta::set( 'post', $id, array( 'availability' => $state ) );
			}
		}
		return self::screen();
	}

	/** Product feed for Google Merchant Center. */
	public static function feed() {
		if ( self::FEED !== Redirects::path() || '' === self::type() ) {
			return;
		}
		$states = array(
			'InStock'    => 'in_stock',
			'OutOfStock' => 'out_of_stock',
			'PreOrder'   => 'preorder',
			'BackOrder'  => 'backorder',
		);
		$out    = new \XMLWriter();
		$out->openMemory();
		$out->startDocument( '1.0', 'UTF-8' );
		$out->startElement( 'rss' );
		$out->writeAttribute( 'version', '2.0' );
		$out->writeAttribute( 'xmlns:g', 'http://base.google.com/ns/1.0' );
		$out->startElement( 'channel' );
		$out->writeElement( 'title', get_bloginfo( 'name' ) );
		$out->writeElement( 'link', home_url( '/' ) );
		$out->writeElement( 'description', get_bloginfo( 'description' ) );
		foreach ( self::published( 2000 ) as $post ) {
			$node = Meta::post_noindex( $post->ID ) ? null : self::schema( $post );
			if ( ! $node || empty( $node['image'] ) ) {
				continue;
			}
			$group = 'ProductGroup' === $node['@type'] ? $node['productGroupID'] : '';
			foreach ( $group ? $node['hasVariant'] : array( $node ) as $i => $item ) {
				$row = array(
					'id'                => $group ? ( $item['sku'] ?? $group . '-' . $i ) : ( $item['sku'] ?? (string) $post->ID ),
					'title'             => mb_substr( $item['name'], 0, 150 ),
					'description'       => $node['description'] ?? $item['name'],
					'link'              => $item['offers']['url'],
					'image_link'        => $item['image'],
					'price'             => $item['offers']['price'] . ' ' . $item['offers']['priceCurrency'],
					'availability'      => $states[ str_replace( 'https://schema.org/', '', $item['offers']['availability'] ?? '' ) ] ?? 'in_stock',
					'condition'         => 'new',
					'brand'             => $node['brand']['name'] ?? get_bloginfo( 'name' ),
					'gtin'              => $item['gtin'] ?? '',
					'identifier_exists' => empty( $item['gtin'] ) ? 'no' : '',
					'item_group_id'     => $group,
				);
				$out->startElement( 'item' );
				foreach ( array_filter( $row, 'strlen' ) as $name => $value ) {
					$out->writeElement( 'g:' . $name, $value );
				}
				$out->endElement();
			}
		}
		$out->endDocument();
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $out->outputMemory(); // phpcs:ignore WordPress.Security.EscapeOutput -- XMLWriter escapes every value.
		exit;
	}
}
