<?php
/**
 * Copies data from Rank Math and Yoast. Never changes or deletes the originals.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-off reads across the whole site.
final class Importer {

	const MAP = array(
		'rankmath' => array(
			'title'          => 'rank_math_title',
			'description'    => 'rank_math_description',
			'keyword'        => 'rank_math_focus_keyword',
			'canonical'      => 'rank_math_canonical_url',
			'og_title'       => 'rank_math_facebook_title',
			'og_description' => 'rank_math_facebook_description',
			'og_image'       => 'rank_math_facebook_image',
			'robots'         => 'rank_math_robots',
		),
		'yoast'    => array(
			'title'          => '_yoast_wpseo_title',
			'description'    => '_yoast_wpseo_metadesc',
			'keyword'        => '_yoast_wpseo_focuskw',
			'canonical'      => '_yoast_wpseo_canonical',
			'og_title'       => '_yoast_wpseo_opengraph-title',
			'og_description' => '_yoast_wpseo_opengraph-description',
			'og_image'       => '_yoast_wpseo_opengraph-image',
			'noindex'        => '_yoast_wpseo_meta-robots-noindex',
			'nofollow'       => '_yoast_wpseo_meta-robots-nofollow',
		),
	);

	const VARS = array(
		'title'                => '{title}',
		'sitename'             => '{site}',
		'sitedesc'             => '{tagline}',
		'sep'                  => '{sep}',
		'excerpt'              => '{excerpt}',
		'excerpt_only'         => '{excerpt}',
		'seo_description'      => '{excerpt}',
		'term'                 => '{term}',
		'term_title'           => '{term}',
		'term_description'     => '{term_description}',
		'category'             => '{category}',
		'primary_category'     => '{category}',
		'wc_shortdesc'         => '{excerpt}',
		'name'                 => '{author}',
		'post_author'          => '{author}',
		'focuskw'              => '{keyword}',
		'parent_title'         => '{parent}',
		'pt_single'            => '{type}',
		'pt_plural'            => '{types}',
		'org_name'             => '{business}',
		'pagenumber'           => '',
		'pagetotal'            => '',
		'date'                 => '{date}',
		'currentyear'          => '{year}',
		'page'                 => '',
		'category_description' => '{term_description}',
	);

	/** Variables that only make sense in structured data. Schema::fill() resolves them on each visit. */
	const SCHEMA_VARS = array(
		'seo_title'       => '{seo_title}',
		'seo_description' => '{seo_description}',
		'url'             => '{url}',
		'post_thumbnail'  => '{image}',
		'date'            => '{published}',
		'modified'        => '{modified}',
		'org_url'         => '{business_url}',
		'org_logo'        => '{business_logo}',
	);

	/** @var array */
	private static $stats;

	/** @var bool */
	private static $dry;

	public static function sources(): array {
		global $wpdb;
		$out = array();
		foreach ( array(
			'rankmath' => array( 'Rank Math', 'rank\_math\_%' ),
			'yoast'    => array( 'Yoast SEO', '\_yoast\_wpseo\_%' ),
		) as $id => $row ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM $wpdb->postmeta WHERE meta_key LIKE %s LIMIT 1", $row[1] ) ) || get_option( 'rankmath' === $id ? 'rank-math-options-titles' : 'wpseo_titles' ) ) {
				$out[] = array(
					'id'   => $id,
					'name' => $row[0],
				);
			}
		}
		return $out;
	}

	/** With $dry, counts what would be copied and writes nothing. */
	public static function run( string $from, bool $dry ): array {
		self::$dry   = $dry;
		self::$stats = array(
			'posts'     => 0,
			'terms'     => 0,
			'redirects' => 0,
			'settings'  => 0,
			'kept'      => 0,
			'skipped'   => array(),
			'schemas'   => 0,
			'notes'     => array(),
		);
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore
		}
		self::metas( $from, 'post' );
		if ( 'rankmath' === $from ) {
			self::metas( $from, 'term' );
			self::rankmath_settings();
			self::rankmath_redirects();
			self::rankmath_notes();
			self::rankmath_schemas( 'post' );
			self::rankmath_schemas( 'term' );
		} else {
			self::yoast_terms();
			self::yoast_settings();
			self::yoast_redirects();
		}
		return self::$stats;
	}

	/** Translates %variables%; returns null when one has no equivalent, so the automatic text is used instead. */
	public static function convert( string $text, array $vars = self::VARS ): ?string {
		$unknown = false;
		$out     = preg_replace_callback(
			'/%%?([a-z_]+)(?:\([^)]*\))?%%?/i',
			static function ( $m ) use ( &$unknown, $vars ) {
				$key = strtolower( $m[1] );
				if ( ! array_key_exists( $key, $vars ) ) {
					$unknown = true;
					return '';
				}
				return $vars[ $key ];
			},
			$text
		);
		return $unknown ? null : trim( $out );
	}

	private static function metas( string $from, string $kind ) {
		global $wpdb;
		$map   = self::MAP[ $from ];
		$table = 'post' === $kind ? $wpdb->postmeta : $wpdb->termmeta;
		$col   = $kind . '_id';
		$marks = implode( ',', array_fill( 0, count( $map ), '%s' ) );
		$last  = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- names are fixed above.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT $col FROM $table WHERE meta_key IN ($marks) AND $col > %d ORDER BY $col LIMIT 200", array_merge( array_values( $map ), array( $last ) ) ) );
			foreach ( $ids as $id ) {
				$last = (int) $id;
				if ( 'post' === $kind && ! isset( Options::post_types()[ get_post_type( $last ) ] ) ) {
					continue;
				}
				$values = array();
				foreach ( $map as $field => $key ) {
					$values[ $field ] = get_metadata( $kind, $last, $key, true );
				}
				self::store( $kind, $last, $values );
			}
		} while ( count( $ids ) === 200 );
	}

	private static function store( string $kind, int $id, array $values ) {
		if ( isset( $values['robots'] ) ) {
			$robots             = (array) $values['robots'];
			$values['noindex']  = in_array( 'noindex', $robots, true ) ? '1' : '';
			$values['nofollow'] = in_array( 'nofollow', $robots, true ) ? '1' : '';
		}
		unset( $values['robots'] );
		// Yoast stores "2" for "index, even if the type is not".
		foreach ( array( 'noindex', 'nofollow' ) as $flag ) {
			$values[ $flag ] = '1' === (string) ( $values[ $flag ] ?? '' ) ? '1' : '';
		}
		$current = Meta::get( $kind, $id );
		$new     = array();
		foreach ( $values as $field => $value ) {
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( 'keyword' === $field ) {
				$value = trim( explode( ',', $value )[0] );
			} elseif ( in_array( $field, array( 'title', 'description', 'og_title', 'og_description' ), true ) ) {
				$converted = self::convert( $value );
				if ( null === $converted ) {
					self::$stats['skipped'][] = ( 'post' === $kind ? get_the_title( $id ) : get_term_field( 'name', $id ) ) . ': ' . $value;
					continue;
				}
				$value = $converted;
			}
			if ( $current[ $field ] ) {
				++self::$stats['kept']; // Never overwrites what was already written here.
			} else {
				$new[ $field ] = $value;
			}
		}
		if ( $new ) {
			++self::$stats[ 'post' === $kind ? 'posts' : 'terms' ];
			if ( ! self::$dry ) {
				Meta::set( $kind, $id, $new );
			}
		}
	}

	/** Fills in only the settings that still have their original value. */
	/** Structured data made by hand. What PEX SEO already writes by itself is left out, so nothing shows twice. */
	private static function rankmath_schemas( string $kind ) {
		global $wpdb;
		$table = 'post' === $kind ? $wpdb->postmeta : $wpdb->termmeta;
		$shop  = Products::type();
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- names are fixed above.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key LIKE %s', $kind . '_id', $table, 'rank\_math\_schema\_%' ) );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$type = 'post' === $kind ? (string) get_post_type( $id ) : '';
			if ( 'post' === $kind && ! isset( Options::post_types()[ $type ] ) ) {
				continue;
			}
			$name  = (string) ( 'post' === $kind ? get_the_title( $id ) : get_term_field( 'name', $id ) );
			$nodes = array();
			foreach ( get_metadata( $kind, $id ) as $key => $rows ) {
				if ( 0 !== strpos( $key, 'rank_math_schema_' ) ) {
					continue;
				}
				foreach ( $rows as $row ) {
					$node = maybe_unserialize( $row );
					$what = is_array( $node ) ? implode( ', ', array_filter( (array) ( $node['@type'] ?? '' ), 'is_string' ) ) : '';
					if ( '' === $what || ( 'post' === $type && preg_match( '/^(Article|BlogPosting|NewsArticle)$/', $what ) ) || ( '' !== $shop && $shop === $type && false !== strpos( $what, 'Product' ) ) ) {
						continue;
					}
					$bad  = '';
					$node = self::schema_node( $node, $bad );
					if ( '' !== $bad ) {
						self::$stats['skipped'][] = $name . ': ' . $what . ' (' . $bad . ')';
					} elseif ( count( $node ) > 1 ) {
						$nodes[] = $node;
					}
				}
			}
			if ( ! $nodes ) {
				continue;
			}
			if ( '' !== Meta::get( $kind, $id )['schema'] ) {
				++self::$stats['kept'];
				continue;
			}
			++self::$stats['schemas'];
			if ( ! self::$dry ) {
				Meta::set( $kind, $id, array( 'schema' => (string) wp_json_encode( 1 === count( $nodes ) ? $nodes[0] : $nodes ) ) );
			}
		}
	}

	/** One node with its variables translated. $bad gets the first variable that has no equivalent. */
	private static function schema_node( array $node, string &$bad ): array {
		$out = array();
		foreach ( $node as $key => $value ) {
			if ( in_array( $key, array( 'metadata', 'isPrimary', 'isCustom' ), true ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = self::schema_node( $value, $bad );
				if ( array( '@type' ) === array_keys( $value ) ) {
					continue;
				}
			} elseif ( is_string( $value ) && false !== strpos( $value, '%' ) && ! filter_var( $value, FILTER_VALIDATE_URL ) && preg_match( '/%[a-z_]+(\([^)]*\))?%/i', $value ) ) {
				$text = self::convert( $value, self::SCHEMA_VARS + self::VARS );
				if ( null === $text && '' === $bad ) {
					$bad = $value;
				}
				$value = (string) $text;
			}
			if ( '' !== $value && array() !== $value && null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		// A list stays a list after an empty item is left out.
		return array_filter( array_keys( $node ), 'is_string' ) ? $out : array_values( $out );
	}

	private static function settings( array $in ) {
		$now  = Options::all();
		$base = Options::defaults();
		$new  = array();
		foreach ( $in as $key => $value ) {
			if ( null === $value || '' === $value || array() === $value ) {
				continue;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $name => $row ) {
					$start = 'business' === $key ? $base['business'][ $name ] : array(
						'title'       => 'types' === $key ? '{title} {sep} {site}' : '{term} {sep} {site}',
						'description' => 'types' === $key ? '{excerpt}' : '{term_description}',
						'noindex'     => false,
					);
					if ( $now[ $key ][ $name ] === $start ) {
						$new[ $key ][ $name ] = $row;
					} elseif ( ( is_array( $row ) ? array_merge( $start, $row ) : $row ) !== $now[ $key ][ $name ] ) {
						++self::$stats['kept'];
					}
				}
			} elseif ( $now[ $key ] === $base[ $key ] ) {
				$new[ $key ] = $value;
			} elseif ( $now[ $key ] !== $value ) {
				++self::$stats['kept'];
			}
		}
		self::$stats['settings'] += count( $new );
		if ( ! self::$dry && $new ) {
			Options::update( $new );
		}
	}

	/** Things the other plugin does for the site that would stop when it is deactivated. */
	private static function rankmath_notes() {
		global $wpdb;
		$g    = (array) get_option( 'rank-math-options-general', array() );
		$on   = static function ( string $key ) use ( $g ) {
			return in_array( $g[ $key ] ?? '', array( 'on', true, 1, '1' ), true );
		};
		$note = static function ( string $text ) {
			self::$stats['notes'][] = $text;
		};
		if ( $on( 'strip_category_base' ) ) {
			$note( __( 'Rank Math removes "category" from the addresses of the categories. Those addresses would change. Do not deactivate it yet.', 'pex-seo' ) );
		}
		if ( class_exists( 'WooCommerce' ) && ( $on( 'wc_remove_product_base' ) || $on( 'wc_remove_category_base' ) || $on( 'wc_remove_category_parent_slugs' ) ) ) {
			$note( __( 'Rank Math shortens the addresses of the shop. Those addresses would change. Do not deactivate it yet.', 'pex-seo' ) );
		}
		if ( ! empty( $g['robots_txt_content'] ) ) {
			$note( __( 'There are robots.txt rules written in Rank Math. They are not copied.', 'pex-seo' ) );
		}
		if ( ! empty( $g['custom_webmaster_tags'] ) || ! empty( $g['baidu_verify'] ) ) {
			$note( __( 'There are verification codes besides Google, Bing, Pinterest and Yandex. They are not copied.', 'pex-seo' ) );
		}
		if ( $on( 'nofollow_external_links' ) || $on( 'new_window_external_links' ) ) {
			$note( __( 'Rank Math changes the external links automatically. That stops when it is deactivated.', 'pex-seo' ) );
		}
		$used = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT p.ID) FROM $wpdb->posts p LEFT JOIN $wpdb->postmeta m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE p.post_status = 'publish' AND ( p.post_content REGEXP '\\\\[rank_math_(contact_info|html_sitemap|rich_snippet|review_snippet)' OR m.meta_value REGEXP '\\\\[rank_math_(contact_info|html_sitemap|rich_snippet|review_snippet)' )" );
		if ( $used ) {
			/* translators: %d: number of pages. */
			$note( sprintf( __( 'Pages that use Rank Math shortcodes with no equivalent here: %d.', 'pex-seo' ), $used ) );
		}
	}

	private static function template( array $o, string $key ): ?string {
		return isset( $o[ $key ] ) && is_string( $o[ $key ] ) && '' !== $o[ $key ] ? self::convert( $o[ $key ] ) : null;
	}

	private static function rows( array $names, callable $row ): array {
		$out = array();
		foreach ( array_keys( $names ) as $name ) {
			$found = array_filter(
				$row( $name ),
				static function ( $v ) {
					return null !== $v && '' !== $v;
				}
			);
			if ( $found ) {
				$out[ $name ] = $found + array( 'noindex' => false );
			}
		}
		return $out;
	}

	/** Turns a list of { day, time } into lines such as "Mo,Tu 09:00-18:00". */
	private static function hours( array $rows ): string {
		$days = array();
		foreach ( $rows as $row ) {
			if ( ! empty( $row['day'] ) && ! empty( $row['time'] ) ) {
				$days[ trim( $row['time'] ) ][] = substr( $row['day'], 0, 2 );
			}
		}
		// What Rank Math fills in by itself: every day, 9 to 5. Nobody chose it, so it is not copied.
		if ( array( '09:00-17:00' ) === array_keys( $days ) && 7 === count( $days['09:00-17:00'] ) ) {
			return '';
		}
		$lines = array();
		foreach ( $days as $time => $names ) {
			$lines[] = implode( ',', $names ) . ' ' . $time;
		}
		return implode( "\n", $lines );
	}

	private static function rankmath_settings() {
		$o = get_option( 'rank-math-options-titles' );
		if ( ! is_array( $o ) ) {
			return;
		}
		$rows     = static function ( string $prefix ) use ( $o ) {
			return static function ( $name ) use ( $o, $prefix ) {
				$k = $prefix . $name . '_';
				return array(
					'title'       => self::template( $o, $k . 'title' ),
					'description' => self::template( $o, $k . 'description' ),
					'noindex'     => 'on' === ( $o[ $k . 'custom_robots' ] ?? '' ) && in_array( 'noindex', (array) ( $o[ $k . 'robots' ] ?? array() ), true ) ? true : null,
				);
			};
		};
		$address  = (array) ( $o['local_address'] ?? array() );
		$profiles = array_filter( array_merge( array( $o['social_url_facebook'] ?? '' ), preg_split( '/\s+/', (string) ( $o['social_additional_profiles'] ?? '' ) ) ) );
		$g        = (array) get_option( 'rank-math-options-general', array() );
		$map      = (array) get_option( 'rank-math-options-sitemap', array() );
		$phones   = (array) ( $o['phone_numbers'] ?? array() );
		$first    = reset( $phones );
		$geo      = explode( ',', (string) ( $o['geo'] ?? '' ) );
		// When the home page is a page, both plugins use the template of pages there.
		$static = 'page' === get_option( 'show_on_front' );
		self::settings(
			array(
				'separator'        => html_entity_decode( (string) ( $o['title_separator'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
				'home_title'       => self::template( $o, $static ? 'pt_page_title' : 'homepage_title' ) ?? ( $static ? '{title} {sep} {site}' : null ),
				'home_description' => self::template( $o, $static ? 'pt_page_description' : 'homepage_description' ),
				'og_image'         => $o['open_graph_image'] ?? '',
				'noindex_author'   => isset( $o['author_robots'] ) ? 'on' === ( $o['disable_author_archives'] ?? '' ) || ( 'on' === ( $o['author_custom_robots'] ?? '' ) && in_array( 'noindex', (array) $o['author_robots'], true ) ) : null,
				'author_redirect'  => 'on' === ( $o['disable_author_archives'] ?? '' ) ? true : null,
				'date_redirect'    => 'on' === ( $o['disable_date_archives'] ?? '' ) ? true : null,
				'llms_txt'         => in_array( 'llms-txt', (array) get_option( 'rank_math_modules', array() ), true ) ? true : null,
				'google_verify'    => (string) ( ! empty( $g['google_verify'] ) ? $g['google_verify'] : get_transient( 'rank_math_google_site_verification' ) ),
				'bing_verify'      => (string) ( $g['bing_verify'] ?? '' ),
				'pinterest_verify' => (string) ( $g['pinterest_verify'] ?? '' ),
				'sitemap_exclude'  => implode( ', ', array_filter( wp_parse_id_list( $map['exclude_posts'] ?? '' ) ) ),
				'sitemap_exclude_terms' => implode( ', ', array_filter( wp_parse_id_list( $map['exclude_terms'] ?? '' ) ) ),
				'yandex_verify'    => (string) ( $g['yandex_verify'] ?? '' ),
				'types'            => self::rows( Options::post_types(), $rows( 'pt_' ) ),
				'taxonomies'       => self::rows( Options::taxonomies(), $rows( 'tax_' ) ),
				'business'         => array_filter(
					array(
						'type'        => in_array( $o['local_business_type'] ?? '', Options::BUSINESS_TYPES, true ) ? $o['local_business_type'] : '',
						'name'        => $o['knowledgegraph_name'] ?? '',
						'logo'        => $o['knowledgegraph_logo'] ?? '',
						'phone'       => is_array( $first ) ? (string) ( $first['number'] ?? '' ) : '',
						'email'       => $o['email'] ?? '',
						'street'      => $address['streetAddress'] ?? '',
						'locality'    => $address['addressLocality'] ?? '',
						'postal_code' => $address['postalCode'] ?? '',
						'country'     => $address['addressCountry'] ?? '',
						'price_range' => $o['price_range'] ?? '',
						'latitude'    => trim( $geo[0] ),
						'longitude'   => trim( $geo[1] ?? '' ),
						'hours'       => self::hours( (array) ( $o['opening_hours'] ?? array() ) ),
						'profiles'    => implode( "\n", $profiles ),
					)
				),
			)
		);
	}

	private static function rankmath_redirects() {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return;
		}
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT sources, url_to, header_code FROM %i WHERE status = 'active'", $table ) ) as $row ) {
			$sources = @unserialize( $row->sources, array( 'allowed_classes' => false ) ); // phpcs:ignore
			foreach ( is_array( $sources ) ? $sources : array() as $source ) {
				$pattern = (string) ( $source['pattern'] ?? '' );
				$quoted  = preg_quote( trim( $pattern, '/' ), '#' );
				$rules   = array(
					'contains' => $quoted,
					'start'    => '^/' . $quoted,
					'end'      => $quoted . '$',
					'regex'    => $pattern,
				);
				$type    = $source['comparison'] ?? 'exact';
				self::redirect( $rules[ $type ] ?? $pattern, (string) $row->url_to, (int) $row->header_code, isset( $rules[ $type ] ) );
			}
		}
	}

	private static function redirect( string $source, string $target, int $code, bool $regex ) {
		if ( '' === $source ) {
			return;
		}
		if ( 451 === $code ) {
			$code = 410;
		}
		if ( Redirects::exists( $source, $regex ) ) {
			++self::$stats['kept'];
			return;
		}
		if ( ! self::$dry ) {
			$saved = Redirects::save( $source, $target, $code, $regex );
			if ( is_wp_error( $saved ) ) {
				self::$stats['skipped'][] = $source . ': ' . $saved->get_error_message();
				return;
			}
		}
		++self::$stats['redirects'];
	}

	private static function yoast_terms() {
		$map = array(
			'title'          => 'wpseo_title',
			'description'    => 'wpseo_desc',
			'keyword'        => 'wpseo_focuskw',
			'canonical'      => 'wpseo_canonical',
			'og_title'       => 'wpseo_opengraph-title',
			'og_description' => 'wpseo_opengraph-description',
			'og_image'       => 'wpseo_opengraph-image',
		);
		foreach ( (array) get_option( 'wpseo_taxonomy_meta', array() ) as $terms ) {
			foreach ( is_array( $terms ) ? $terms : array() as $id => $row ) {
				if ( ! is_array( $row ) || ! term_exists( (int) $id ) ) {
					continue;
				}
				$values = array( 'noindex' => 'noindex' === ( $row['wpseo_noindex'] ?? '' ) ? '1' : '' );
				foreach ( $map as $field => $key ) {
					$values[ $field ] = $row[ $key ] ?? '';
				}
				self::store( 'term', (int) $id, $values );
			}
		}
	}

	private static function yoast_settings() {
		$o = get_option( 'wpseo_titles' );
		if ( ! is_array( $o ) ) {
			return;
		}
		$w          = (array) get_option( 'wpseo', array() );
		$social     = (array) get_option( 'wpseo_social', array() );
		$separators = array(
			'sc-dash'   => '-',
			'sc-ndash'  => '–',
			'sc-mdash'  => '—',
			'sc-middot' => '·',
			'sc-bull'   => '•',
			'sc-star'   => '*',
			'sc-pipe'   => '|',
			'sc-tilde'  => '~',
			'sc-laquo'  => '«',
			'sc-raquo'  => '»',
		);
		$rows       = static function ( string $prefix ) use ( $o ) {
			return static function ( $name ) use ( $o, $prefix ) {
				return array(
					'title'       => self::template( $o, 'title-' . $prefix . $name ),
					'description' => self::template( $o, 'metadesc-' . $prefix . $name ),
					'noindex'     => ! empty( $o[ 'noindex-' . $prefix . $name ] ) ? true : null,
				);
			};
		};
		// When the home page is a page, both plugins use the template of pages there.
		$static = 'page' === get_option( 'show_on_front' );
		self::settings(
			array(
				'separator'        => $separators[ $o['separator'] ?? '' ] ?? '',
				'home_title'       => self::template( $o, $static ? 'title-page' : 'title-home-wpseo' ) ?? ( $static ? '{title} {sep} {site}' : null ),
				'home_description' => self::template( $o, $static ? 'metadesc-page' : 'metadesc-home-wpseo' ),
				'og_image'         => $social['og_default_image'] ?? '',
				'author_redirect'  => ! empty( $o['disable-author'] ) ? true : null,
				'date_redirect'    => ! empty( $o['disable-date'] ) ? true : null,
				'google_verify'    => (string) ( $w['googleverify'] ?? '' ),
				'bing_verify'      => (string) ( $w['msverify'] ?? '' ),
				'pinterest_verify' => (string) ( $social['pinterestverify'] ?? '' ),
				'yandex_verify'    => (string) ( $w['yandexverify'] ?? '' ),
				'types'            => self::rows( Options::post_types(), $rows( '' ) ),
				'taxonomies'       => self::rows( Options::taxonomies(), $rows( 'tax-' ) ),
				'business'         => array_filter(
					array(
						'name'     => $o['company_name'] ?? '',
						'logo'     => $o['company_logo'] ?? '',
						'profiles' => implode( "\n", array_filter( array_merge( array( $social['facebook_site'] ?? '' ), (array) ( $social['other_social_urls'] ?? array() ) ) ) ),
					)
				),
			)
		);
	}

	private static function yoast_redirects() {
		foreach ( (array) get_option( 'wpseo-premium-redirects-base', array() ) as $row ) {
			if ( is_array( $row ) && ! empty( $row['origin'] ) ) {
				self::redirect( (string) $row['origin'], (string) ( $row['url'] ?? '' ), (int) ( $row['type'] ?? 301 ), 'regex' === ( $row['format'] ?? 'plain' ) );
			}
		}
	}
}
