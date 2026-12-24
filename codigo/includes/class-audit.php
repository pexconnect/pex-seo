<?php
/**
 * Site audit: a small index of every published page, kept up to date on save.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables.
final class Audit {
	/** Most pages in one request, and the seconds after which it stops earlier. Large sites run on shared servers. */
	const BATCH  = 40;
	const BUDGET = 1.5;
	/** Where an unfinished analysis stopped. */
	const STATE = 'pex_seo_audit';

	/** Not pages themselves, but their links count: menus, headers, footers, Elementor templates. */
	const LINK_SOURCES = array( 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_block', 'elementor_library' );

	/** @var array */
	private static $url_ids = array();

	public static function init() {
		add_action( 'wp_after_insert_post', array( self::class, 'index_post' ), 20 );
		add_action( 'deleted_post', array( self::class, 'forget' ) );
	}

	private static function table( string $name ): string {
		return $GLOBALS['wpdb']->prefix . 'pex_seo_' . $name;
	}

	public static function forget( $post_id ) {
		global $wpdb;
		$wpdb->delete( self::table( 'index' ), array( 'post_id' => $post_id ) );
		$wpdb->delete( self::table( 'links' ), array( 'source_id' => $post_id ) );
	}

	public static function index_post( $post_id ) {
		global $wpdb;
		$post    = get_post( $post_id );
		$is_page = $post && isset( Options::post_types()[ $post->post_type ] );
		if ( ! $post || ( ! $is_page && ! in_array( $post->post_type, self::LINK_SOURCES, true ) ) ) {
			return;
		}
		self::forget( $post->ID );
		Content::forget();
		if ( 'publish' !== $post->post_status ) {
			return;
		}
		/**
		 * Filters whether a page counts in the analysis. For pages that never appear in search,
		 * such as those that a plugin redirects or hides from search engines.
		 *
		 * @param bool     $analyse Whether to analyse it.
		 * @param \WP_Post $post    The page.
		 */
		if ( $is_page && ! apply_filters( 'pex_seo_analyse', true, $post ) ) {
			return;
		}
		$html    = Content::html( $post, true );
		$targets = array();
		foreach ( Analyzer::internal_links( $html ) as $url ) {
			$targets[] = self::$url_ids[ $url ] ?? ( self::$url_ids[ $url ] = url_to_postid( $url ) );
		}
		// Navigation blocks keep the page id in the block, not in an <a> tag.
		if ( preg_match_all( '/<!-- wp:navigation-(?:link|submenu) [^>]*?"id":(\d+)/', $post->post_content, $m ) ) {
			$targets = array_merge( $targets, array_map( 'intval', $m[1] ) );
		}
		$targets = array_diff( array_unique( array_filter( array_map( 'intval', $targets ) ) ), array( $post->ID ) );
		if ( $targets ) {
			$values = array( self::table( 'links' ) );
			foreach ( $targets as $target ) {
				array_push( $values, $post->ID, $target );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- one (%d, %d) for each link.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (source_id, target_id) VALUES ' . implode( ', ', array_fill( 0, count( $targets ), '(%d, %d)' ) ), $values ) );
		}
		if ( ! $is_page ) {
			return;
		}
		$result = Analyzer::for_post( $post, array(), $html );
		$issues = array();
		foreach ( $result['checks'] as $check ) {
			if ( 'good' !== $check['status'] ) {
				$issues[] = $check['id'];
			}
		}
		$product = Products::read( $post );
		if ( $product && null === $product['price'] ) {
			$issues[] = 'product_price';
		}
		$meta = Meta::get( 'post', $post->ID );
		if ( '' === $meta['description'] && '' === Meta::defaults( $post )['description'] ) {
			$issues[] = 'description_auto';
		}
		$wpdb->replace(
			self::table( 'index' ),
			array(
				'post_id'    => $post->ID,
				'score'      => $result['score'],
				'title_hash' => md5( Analyzer::fold( $result['title'] ) ),
				'desc_hash'  => '' === $result['description'] ? '' : md5( Analyzer::fold( $result['description'] ) ),
				'issues'     => implode( ',', $issues ),
				'noindex'    => (int) Meta::post_noindex( $post->ID ),
			)
		);
	}

	/** Published content that the analysis reads, by type. */
	private static function types(): array {
		return array_merge( array_keys( Options::post_types() ), self::LINK_SOURCES );
	}

	/** What there is to analyse, and where the last analysis stopped if it did not finish. */
	public static function status(): array {
		global $wpdb;
		$types = self::types();
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$names = Options::post_types();
		$out   = array();
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only %s.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT post_type t, COUNT(*) n FROM $wpdb->posts WHERE post_status = 'publish' AND post_type IN ($marks) GROUP BY post_type ORDER BY n DESC", $types ) ) as $row ) {
			$label         = $names[ $row->t ] ?? __( 'menus and templates', 'pex-seo' );
			$out[ $label ] = ( $out[ $label ] ?? 0 ) + (int) $row->n;
		}
		arsort( $out );
		return array(
			'after' => (int) get_option( self::STATE, 0 ),
			'types' => $out,
		);
	}

	/** Indexes the next pages after $after and says where to go on from. The results already there stay until replaced. */
	public static function batch( int $after ): array {
		global $wpdb;
		$types = self::types();
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// A request that timed out in the browser may still be running here. The lock ends with the connection.
		$lock = substr( 'pex_seo_' . md5( DB_NAME . self::table( 'index' ) ), 0, 60 );
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) ) ) {
			return array(
				'next' => $after,
				'left' => null,
				'busy' => true,
			);
		}
		$start = microtime( true );
		self::$url_ids = array(); // Pages created earlier in this request may have been missing then.
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only %s.
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_status = 'publish' AND post_type IN ($marks) AND ID > %d ORDER BY ID LIMIT %d", array_merge( $types, array( $after, self::BATCH ) ) ) ) );
		foreach ( array_chunk( $ids, 10 ) as $few ) {
			_prime_post_caches( $few, true, true );
			foreach ( $few as $id ) {
				self::index_post( $id );
				$after = $id;
				if ( microtime( true ) - $start > self::BUDGET ) {
					break 2;
				}
			}
		}
		$left = $ids ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = 'publish' AND post_type IN ($marks) AND ID > %d", array_merge( $types, array( $after ) ) ) ) : 0;
		// phpcs:enable
		if ( $left ) {
			update_option( self::STATE, $after, false );
		} else {
			self::finish( $types, $marks );
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		return array(
			'next' => $left ? $after : 0,
			'left' => $left,
			'busy' => false,
		);
	}

	private static function finish( array $types, string $marks ) {
		global $wpdb;
		// Pages that were deleted, hidden or changed type without WordPress telling us.
		foreach ( array(
			'index' => 'post_id',
			'links' => 'source_id',
		) as $table => $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only %s.
			$wpdb->query( $wpdb->prepare( "DELETE t FROM %i t LEFT JOIN $wpdb->posts p ON p.ID = t.%i AND p.post_status = 'publish' AND p.post_type IN ($marks) WHERE p.ID IS NULL", array_merge( array( self::table( $table ), $col ), $types ) ) );
		}
		delete_option( self::STATE );
		update_option( 'pex_seo_audited', time(), false );
		// One score a day, to show progress. The first one is kept as the starting point.
		$history                       = (array) get_option( 'pex_seo_history', array() );
		$history[ wp_date( 'Y-m-d' ) ] = self::average();
		if ( count( $history ) > 60 ) {
			$history = array_slice( $history, 0, 1, true ) + array_slice( $history, -59, null, true );
		}
		update_option( 'pex_seo_history', $history, false );
	}

	/** Issues that need a whole-site view, as post id => issue ids. */
	private static function site_wide(): array {
		global $wpdb;
		$out = array();
		$add = static function ( array $ids, string $issue ) use ( &$out ) {
			foreach ( $ids as $id ) {
				$out[ (int) $id ][] = $issue;
			}
		};
		$i   = self::table( 'index' );
		foreach ( array(
			'title_hash' => 'title_duplicate',
			'desc_hash'  => 'description_duplicate',
		) as $col => $issue ) {
			$add( $wpdb->get_col( $wpdb->prepare( 'SELECT a.post_id FROM %i a JOIN ( SELECT %i h FROM %i WHERE noindex = 0 AND %i <> "" GROUP BY %i HAVING COUNT(*) > 1 ) b ON a.%i = b.h WHERE a.noindex = 0', $i, $col, $i, $col, $col, $col ) ), $issue );
		}
		$twice = $wpdb->get_col( $wpdb->prepare( "SELECT m.post_id FROM $wpdb->postmeta m JOIN %i i ON i.post_id = m.post_id AND i.noindex = 0 JOIN ( SELECT meta_value v FROM $wpdb->postmeta x JOIN %i y ON y.post_id = x.post_id AND y.noindex = 0 WHERE x.meta_key = %s GROUP BY meta_value HAVING COUNT(*) > 1 ) d ON d.v = m.meta_value WHERE m.meta_key = %s", $i, $i, Meta::PREFIX . 'keyword', Meta::PREFIX . 'keyword' ) );
		$add( $twice, 'keyword_duplicate' );
		$skip   = array_merge( self::menu_ids(), array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ) );
		$listed = self::listed_types();
		$marks  = implode( ',', array_fill( 0, count( $listed ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only %s.
		$orphan = $wpdb->get_col( $wpdb->prepare( "SELECT i.post_id FROM %i i JOIN $wpdb->posts p ON p.ID = i.post_id LEFT JOIN %i l ON l.target_id = i.post_id WHERE l.source_id IS NULL AND i.noindex = 0 AND p.post_type NOT IN ($marks)", array_merge( array( $i, self::table( 'links' ) ), $listed ) ) );
		$add( array_diff( array_map( 'intval', $orphan ), $skip ), 'orphan' );
		return $out;
	}

	/** Labels and importance of every issue. */
	public static function labels(): array {
		return array(
			'product_price'         => array( 'bad', __( 'Product without a price Google can read', 'pex-seo' ) ),
			'title_duplicate'       => array( 'bad', __( 'Same title as another page', 'pex-seo' ) ),
			'description_duplicate' => array( 'warn', __( 'Same description as another page', 'pex-seo' ) ),
			'description'           => array( 'bad', __( 'Description missing or with a poor length', 'pex-seo' ) ),
			'description_auto'      => array( 'warn', __( 'Description taken from the text, not written for search', 'pex-seo' ) ),
			'title_length'          => array( 'warn', __( 'Title too short or too long', 'pex-seo' ) ),
			'orphan'                => array( 'warn', __( 'No page links to it', 'pex-seo' ) ),
			'words'                 => array( 'warn', __( 'Little text', 'pex-seo' ) ),
			'image_alt'             => array( 'warn', __( 'Images without alternative text', 'pex-seo' ) ),
			'keyword_title'         => array( 'bad', __( 'Keyword missing from the title', 'pex-seo' ) ),
			'keyword_duplicate'     => array( 'warn', __( 'Same focus keyword as another page', 'pex-seo' ) ),
			'keyword_intro'         => array( 'warn', __( 'Keyword missing from the first 100 words', 'pex-seo' ) ),
			'keyword'               => array( 'warn', __( 'No focus keyword chosen', 'pex-seo' ) ),
			'headings'              => array( 'warn', __( 'Long text without subheadings', 'pex-seo' ) ),
			'internal_links'        => array( 'warn', __( 'No links to other pages', 'pex-seo' ) ),
		);
	}

	/** Post ids affected by each issue. */
	public static function issue_map(): array {
		global $wpdb;
		$labels = self::labels();
		$extra  = self::site_wide();
		$map    = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, issues FROM %i WHERE noindex = 0', self::table( 'index' ) ) ) as $row ) {
			foreach ( array_unique( array_merge( explode( ',', $row->issues ), $extra[ (int) $row->post_id ] ?? array() ) ) as $issue ) {
				if ( isset( $labels[ $issue ] ) ) {
					$map[ $issue ][] = (int) $row->post_id;
				}
			}
		}
		return $map;
	}

	private static function average(): int {
		global $wpdb;
		return (int) round( (float) $wpdb->get_var( $wpdb->prepare( 'SELECT AVG(score) FROM %i WHERE noindex = 0', self::table( 'index' ) ) ) );
	}

	public static function report(): array {
		global $wpdb;
		$map    = self::issue_map();
		$gains  = Advice::gains();
		$issues = array();
		foreach ( self::labels() as $id => $label ) {
			if ( ! empty( $map[ $id ] ) ) {
				$gain = 0;
				if ( $gains ) {
					// The page with the most to gain comes first.
					usort(
						$map[ $id ],
						static function ( $a, $b ) use ( $gains ) {
							return ( $gains[ $b ] ?? 0 ) <=> ( $gains[ $a ] ?? 0 );
						}
					);
					$gain = array_sum( array_intersect_key( $gains, array_flip( $map[ $id ] ) ) ) * ( Advice::WEIGHT[ $id ] ?? 0 );
				}
				$pages = array();
				foreach ( array_slice( $map[ $id ], 0, 100 ) as $post_id ) {
					$pages[] = array(
						'id'    => $post_id,
						'title' => Template::plain( get_post_field( 'post_title', $post_id ) ),
						'edit'  => (string) get_edit_post_link( $post_id, 'raw' ),
					);
				}
				$issues[] = array(
					'id'     => $id,
					'status' => $label[0],
					'label'  => $label[1],
					'count'  => count( $map[ $id ] ),
					'gain'   => (int) round( $gain ),
					'pages'  => $pages,
				);
			}
		}
		// The most visits to gain first; without Google data, serious problems and then the ones that touch the most pages.
		usort(
			$issues,
			static function ( $a, $b ) {
				return array( -$a['gain'], $a['status'], -$a['count'] ) <=> array( -$b['gain'], $b['status'], -$b['count'] );
			}
		);
		$history = (array) get_option( 'pex_seo_history', array() );
		return array(
			'audited' => (int) get_option( 'pex_seo_audited' ),
			'pages'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE noindex = 0', self::table( 'index' ) ) ),
			'score'   => self::average(),
			'first'   => $history ? (int) reset( $history ) : null,
			'since'   => $history ? (string) array_key_first( $history ) : '',
			'issues'  => $issues,
			'site'    => self::site_checks(),
		);
	}

	/** Content types that the theme lists on its own (blog, categories, archives, shop). */
	private static function listed_types(): array {
		$out = array( 'post', 'product' );
		foreach ( array_keys( Options::post_types() ) as $name ) {
			$type = get_post_type_object( $name );
			if ( $type && $type->has_archive ) {
				$out[] = $name;
			}
		}
		return array_unique( $out );
	}

	/** Ids linked from menus. */
	private static function menu_ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT DISTINCT m.meta_value FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish' JOIN $wpdb->postmeta t ON t.post_id = p.ID AND t.meta_key = '_menu_item_type' AND t.meta_value = 'post_type' WHERE m.meta_key = '_menu_item_object_id'" ) );
	}

	/**
	 * The site as a map: every page, how many clicks it is from the home page and which pages link to it.
	 */
	public static function graph( int $max = 500 ): array {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT i.post_id id, i.score, p.post_title title, p.post_type type FROM %i i JOIN $wpdb->posts p ON p.ID = i.post_id WHERE i.noindex = 0", self::table( 'index' ) ), OBJECT_K );
		$home  = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$next  = array();
		$in    = array();
		$edges = array();
		$first = self::menu_ids();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT source_id s, target_id t FROM %i', self::table( 'links' ) ) ) as $link ) {
			if ( ! isset( $rows[ $link->t ] ) ) {
				continue;
			}
			if ( isset( $rows[ $link->s ] ) ) {
				$next[ (int) $link->s ][] = (int) $link->t;
				$in[ $link->t ]           = ( $in[ $link->t ] ?? 0 ) + 1;
				$edges[]                  = array( (int) $link->s, (int) $link->t );
			} elseif ( in_array( get_post_type( (int) $link->s ), self::LINK_SOURCES, true ) ) {
				$first[] = (int) $link->t; // Headers, footers and menus show on every page.
			}
		}
		$next[ $home ] = array_unique( array_merge( $first, $next[ $home ] ?? array() ) );

		$depth  = array( $home => 0 );
		$parent = array();
		$queue  = array( $home );
		while ( $queue ) {
			$at = array_shift( $queue );
			foreach ( $next[ $at ] ?? array() as $to ) {
				if ( ! isset( $depth[ $to ] ) && isset( $rows[ $to ] ) ) {
					$depth[ $to ]  = $depth[ $at ] + 1;
					$parent[ $to ] = $at;
					$queue[]       = $to;
				}
			}
		}
		$listed = self::listed_types();
		$google = get_option( Google::DATA, array() );
		$nodes  = array();
		foreach ( $rows as $id => $row ) {
			$id      = (int) $id;
			$nodes[] = array(
				'id'     => $id,
				'title'  => Template::plain( $row->title ),
				'score'  => (int) $row->score,
				'links'  => $in[ $id ] ?? 0,
				'clicks' => $google ? ( $google['posts'][ $id ]['clicks'] ?? 0 ) : null,
				'depth'  => $depth[ $id ] ?? null,
				'parent' => $parent[ $id ] ?? null,
				'place'  => isset( $depth[ $id ] ) ? 'route' : ( in_array( $row->type, $listed, true ) ? 'listed' : 'lost' ),
			);
		}
		if ( ! $home ) {
			$nodes[] = array(
				'id'     => 0,
				'title'  => get_bloginfo( 'name' ),
				'score'  => null,
				'links'  => 0,
				'depth'  => 0,
				'parent' => null,
				'place'  => 'route',
			);
		}
		$total = count( $nodes );
		usort(
			$nodes,
			static function ( $a, $b ) {
				return array( $a['depth'] ?? ( 'lost' === $a['place'] ? 50 : 99 ), -$a['links'] ) <=> array( $b['depth'] ?? ( 'lost' === $b['place'] ? 50 : 99 ), -$b['links'] );
			}
		);
		$nodes = array_slice( $nodes, 0, $max );
		$shown = array_flip( array_column( $nodes, 'id' ) );
		return array(
			'home'   => $home,
			'nodes'  => $nodes,
			'edges'  => array_values(
				array_filter(
					$edges,
					static function ( $e ) use ( $shown ) {
						return isset( $shown[ $e[0] ], $shown[ $e[1] ] );
					}
				)
			),
			'hidden' => $total - count( $nodes ),
		);
	}

	private static function site_checks(): array {
		$b   = Options::get( 'business' );
		$out = array();
		$add = static function ( bool $ok, string $good, string $bad, string $status = 'bad' ) use ( &$out ) {
			$out[] = array(
				'status' => $ok ? 'good' : $status,
				'label'  => $ok ? $good : $bad,
			);
		};
		$add( (bool) get_option( 'blog_public' ), __( 'Search engines may index the site.', 'pex-seo' ), __( 'The site is asking search engines to stay away. Change it in Settings, Reading.', 'pex-seo' ) );
		$add( '' !== get_option( 'permalink_structure' ), __( 'Addresses are readable.', 'pex-seo' ), __( 'Addresses use numbers instead of words. Change it in Settings, Permalinks.', 'pex-seo' ) );
		$add( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ), __( 'The site uses HTTPS.', 'pex-seo' ), __( 'The site does not use HTTPS.', 'pex-seo' ) );
		$add( '' !== $b['name'] && ( 'Organization' === $b['type'] || '' !== $b['locality'] ), __( 'The business details are filled in.', 'pex-seo' ), __( 'Fill in the business details in the settings, so Google knows who is behind the site.', 'pex-seo' ), 'warn' );
		if ( '' === conflicting_plugin() ) {
			$add( (bool) Options::get( 'author_redirect' ), __( 'Author pages do not reveal user names.', 'pex-seo' ), __( 'Author pages reveal the user names of the dashboard. Turn on their redirect in the settings.', 'pex-seo' ), 'warn' );
		}
		return $out;
	}

	/** Pages that mention $post without linking to it. */
	public static function link_suggestions( \WP_Post $post, string $phrase = '' ): array {
		global $wpdb;
		$phrase = $phrase ? $phrase : (string) get_post_meta( $post->ID, Meta::PREFIX . 'keyword', true );
		$phrase = $phrase ? $phrase : Template::plain( $post->post_title );
		if ( mb_strlen( $phrase ) < 4 ) {
			return array();
		}
		$types = array_keys( Options::post_types() );
		$marks = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- $marks holds only %s.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title FROM $wpdb->posts p LEFT JOIN %i l ON l.source_id = p.ID AND l.target_id = %d WHERE p.post_status = 'publish' AND p.post_type IN ($marks) AND p.ID <> %d AND l.source_id IS NULL AND p.post_content LIKE %s LIMIT 8", array_merge( array( self::table( 'links' ), $post->ID ), $types, array( $post->ID, '%' . $wpdb->esc_like( $phrase ) . '%' ) ) ) );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( current_user_can( 'edit_post', $row->ID ) ) {
				$out[] = array(
					'title' => Template::plain( $row->post_title ),
					'edit'  => (string) get_edit_post_link( $row->ID, 'raw' ),
				);
			}
		}
		return $out;
	}
}
