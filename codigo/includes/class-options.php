<?php
/**
 * Settings.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Options {

	/** Business types offered in the settings; all exist on schema.org. */
	const BUSINESS_TYPES = array( 'Organization', 'LocalBusiness', 'TravelAgency', 'TouristInformationCenter', 'LodgingBusiness', 'Hotel', 'VacationRental', 'Restaurant', 'CafeOrCoffeeShop', 'BarOrPub', 'Winery', 'Store', 'BeautySalon', 'HairSalon', 'HealthClub', 'ProfessionalService', 'RealEstateAgent', 'AutoRental', 'EventVenue' );

	public static function defaults(): array {
		return array(
			'separator'        => '-',
			'home_title'       => '{site} {sep} {tagline}',
			'home_description' => '{tagline}',
			'types'            => array(),
			'taxonomies'       => array(),
			'noindex_author'   => true,
			'noindex_date'     => true,
			'author_redirect'  => false,
			'title_fit'        => false,
			'date_redirect'    => false,
			'attachment_redirect' => true,
			'og_image'         => '',
			'business'         => array(
				'type'        => 'Organization',
				'name'        => '',
				'logo'        => '',
				'phone'       => '',
				'email'       => '',
				'street'      => '',
				'locality'    => '',
				'postal_code' => '',
				'country'     => '',
				'price_range' => '',
				'latitude'    => '',
				'longitude'   => '',
				'hours'       => '',
				'profiles'    => '',
			),
			'products'         => array(
				'type'          => '',
				'price_field'   => '',
				'stock_field'   => '',
				'sku_field'     => '',
				'stock_default' => 'InStock',
				'currency'      => 'EUR',
				'brand'         => '',
				'feed'          => false,
			),
			'report'           => array(
				'enabled'  => false,
				'to'       => '',
				'brand'    => '',
				'logo'     => '',
				'color'    => '#0f4c57',
				'intro'    => '',
				'steps'    => true,
				'alerts'   => false,
				'alert_to' => '',
			),
			'sitemap_exclude'  => '',
			'sitemap_exclude_terms' => '',
			'google_verify'    => '',
			'bing_verify'      => '',
			'pinterest_verify' => '',
			'yandex_verify'    => '',
			'auto_redirect'    => true,
			'log_404'          => true,
			'block_ai'         => false,
			'llms_txt'         => false,
			'fill_alt'         => true,
			'indexnow'         => false,
			'indexnow_key'     => '',
			'delete_data'      => false,
		);
	}

	public static function all(): array {
		$saved = get_option( 'pex_seo', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array_merge( self::defaults(), array_intersect_key( $saved, self::defaults() ) );

		$out['business'] = array_merge( self::defaults()['business'], (array) $out['business'] );
		$out['products'] = array_merge( self::defaults()['products'], (array) $out['products'] );
		$out['report']   = array_merge( self::defaults()['report'], (array) $out['report'] );
		foreach ( self::post_types() as $name => $label ) {
			$out['types'][ $name ] = array_merge(
				array(
					'title'       => '{title} {sep} {site}',
					'description' => '{excerpt}',
					'noindex'     => false,
				),
				(array) ( $out['types'][ $name ] ?? array() )
			);
		}
		foreach ( self::taxonomies() as $name => $label ) {
			$out['taxonomies'][ $name ] = array_merge(
				array(
					'title'       => '{term} {sep} {site}',
					'description' => '{term_description}',
					'noindex'     => false,
				),
				(array) ( $out['taxonomies'][ $name ] ?? array() )
			);
		}
		return $out;
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/** Merges a partial, untrusted array into the saved settings. */
	public static function update( array $in ): array {
		$cur = self::all();
		foreach ( self::defaults() as $key => $default ) {
			if ( ! array_key_exists( $key, $in ) ) {
				continue;
			}
			$value = $in[ $key ];
			if ( 'types' === $key || 'taxonomies' === $key ) {
				foreach ( (array) $value as $name => $row ) {
					if ( isset( $cur[ $key ][ $name ] ) && is_array( $row ) ) {
						$cur[ $key ][ $name ] = array(
							'title'       => sanitize_text_field( $row['title'] ?? $cur[ $key ][ $name ]['title'] ),
							'description' => sanitize_text_field( $row['description'] ?? $cur[ $key ][ $name ]['description'] ),
							'noindex'     => ! empty( $row['noindex'] ),
						);
					}
				}
			} elseif ( 'business' === $key ) {
				foreach ( array_intersect_key( (array) $value, $default ) as $k => $v ) {
					$v = (string) $v;
					if ( 'logo' === $k ) {
						$v = esc_url_raw( $v );
					} elseif ( 'email' === $k ) {
						$v = sanitize_email( $v );
					} elseif ( 'profiles' === $k ) {
						$v = implode( "\n", array_filter( array_map( 'esc_url_raw', preg_split( '/\s+/', $v ) ) ) );
					} elseif ( 'hours' === $k ) {
						$v = sanitize_textarea_field( $v );
					} elseif ( 'latitude' === $k || 'longitude' === $k ) {
						$v = is_numeric( str_replace( ',', '.', $v ) ) ? str_replace( ',', '.', trim( $v ) ) : '';
					} elseif ( 'type' === $k ) {
						$v = in_array( $v, self::BUSINESS_TYPES, true ) ? $v : 'Organization';
					} else {
						$v = sanitize_text_field( $v );
					}
					$cur['business'][ $k ] = $v;
				}
			} elseif ( 'products' === $key ) {
				foreach ( array_intersect_key( (array) $value, $default ) as $k => $v ) {
					if ( 'feed' === $k ) {
						$v = (bool) $v;
					} elseif ( 'currency' === $k ) {
						$v = preg_match( '/^[A-Za-z]{3}$/', (string) $v ) ? strtoupper( $v ) : 'EUR';
					} elseif ( 'stock_default' === $k ) {
						$v = in_array( $v, Products::STATES, true ) ? $v : '';
					} else {
						$v = sanitize_text_field( (string) $v );
					}
					$cur['products'][ $k ] = $v;
				}
			} elseif ( 'report' === $key ) {
				foreach ( array_intersect_key( (array) $value, $default ) as $k => $v ) {
					if ( is_bool( $default[ $k ] ) ) {
						$v = (bool) $v;
					} elseif ( 'color' === $k ) {
						$v = sanitize_hex_color( (string) $v );
						$v = $v && 7 === strlen( $v ) ? $v : $default['color'];
					} elseif ( 'logo' === $k ) {
						$v = esc_url_raw( (string) $v );
					} elseif ( 'intro' === $k ) {
						$v = sanitize_textarea_field( (string) $v );
					} elseif ( 'to' === $k || 'alert_to' === $k ) {
						$v = implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) $v ) ) ) );
					} else {
						$v = sanitize_text_field( (string) $v );
					}
					if ( 'enabled' === $k && $v && ! $cur['report']['enabled'] ) {
						Report::turned_on();
					}
					$cur['report'][ $k ] = $v;
				}
			} elseif ( is_bool( $default ) ) {
				$cur[ $key ] = (bool) $value;
			} elseif ( 'sitemap_exclude' === $key || 'sitemap_exclude_terms' === $key ) {
				$cur[ $key ] = implode( ', ', array_filter( wp_parse_id_list( (string) $value ) ) );
			} elseif ( 'og_image' === $key ) {
				$cur[ $key ] = esc_url_raw( (string) $value );
			} elseif ( 'indexnow_key' !== $key ) {
				$cur[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		if ( $cur['indexnow'] && '' === $cur['indexnow_key'] ) {
			$cur['indexnow_key'] = strtolower( wp_generate_password( 32, false ) );
		}
		update_option( 'pex_seo', $cur );
		return self::all();
	}

	/** Building blocks of themes and page builders: public for technical reasons, but not pages of the site. */
	const INTERNAL = array( 'attachment', 'elementor_library', 'e-landing-page', 'e-floating-buttons', 'elementor-hf', 'elementor-thhf', 'jet-engine', 'jet-engine-booking', 'jet-theme-core', 'jet-popup', 'jet-menu', 'jet-woo-builder', 'jet-smart-filters', 'jet-form-builder', 'ae_global_templates', 'oceanwp_library', 'astra-advanced-hook', 'fl-builder-template', 'et_pb_layout', 'bricks_template', 'ct_template', 'gp_elements', 'blocks' );

	public static function is_internal( string $type ): bool {
		return in_array( $type, self::INTERNAL, true );
	}

	public static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( is_post_type_viewable( $type ) && ! self::is_internal( $type->name ) ) {
				$out[ $type->name ] = $type->labels->name;
			}
		}
		return $out;
	}

	public static function taxonomies(): array {
		$out = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( is_taxonomy_viewable( $tax ) && 'post_format' !== $tax->name && 'product_shipping_class' !== $tax->name ) {
				$out[ $tax->name ] = $tax->labels->name;
			}
		}
		return $out;
	}
}
