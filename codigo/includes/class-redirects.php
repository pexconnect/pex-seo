<?php
/**
 * Redirects and the 404 log.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- own tables.
final class Redirects {
	const CODES   = array( 301, 302, 307, 308, 410 );
	const MAX_404 = 1000;

	/** @var array Permalinks before an update, by post id. */
	private static $before = array();

	public static function init() {
		add_action( 'template_redirect', array( self::class, 'handle' ), 1 );
		add_action( 'template_redirect', array( self::class, 'log' ), 99 );
		if ( Options::get( 'auto_redirect' ) ) {
			add_action( 'pre_post_update', array( self::class, 'remember' ) );
			add_action( 'post_updated', array( self::class, 'moved' ), 20 );
		}
	}

	private static function table( string $name = 'redirects' ): string {
		return $GLOBALS['wpdb']->prefix . 'pex_seo_' . $name;
	}

	/** Path relative to the home URL, decoded, with no trailing slash. Accepts a path or a full URL. */
	public static function normalise( string $url ): string {
		$path = (string) wp_parse_url( trim( $url ), PHP_URL_PATH );
		$base = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path . '/', $base . '/' ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = wp_check_invalid_utf8( rawurldecode( $path ), true );
		return '/' . trim( $path, '/' );
	}

	/** Lookup key: the path, plus the query string when the address has one, such as /?page_id=12. */
	public static function key( string $url ): string {
		$query = (string) wp_parse_url( trim( $url ), PHP_URL_QUERY );
		if ( '' === $query ) {
			return self::normalise( $url );
		}
		$parts = explode( '&', wp_check_invalid_utf8( rawurldecode( $query ), true ) );
		sort( $parts );
		return self::normalise( $url ) . '?' . implode( '&', $parts );
	}

	public static function path(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- normalised and only used as a lookup key.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		return self::normalise( strtok( '/' . ltrim( $uri, '/' ), '?' ) );
	}

	public static function handle() {
		global $wpdb;
		if ( is_admin() || is_preview() ) {
			return;
		}
		$path = self::path();
		// phpcs:ignore WordPress.Security -- the visitor's own query string, read as a lookup key and passed through.
		$query = isset( $_SERVER['QUERY_STRING'] ) ? wp_unslash( $_SERVER['QUERY_STRING'] ) : '';
		$full  = '' === $query ? $path : self::key( $path . '?' . $query );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, source, target, code FROM %i WHERE active = 1 AND hash IN ( %s, %s ) ORDER BY hash = %s DESC LIMIT 1', self::table(), md5( $full ), md5( $path ), md5( $full ) ) );
		$to    = $row ? $row->target : '';
		$exact = $row && $full !== $path && $row->source === $full;
		if ( ! $row ) {
			foreach ( (array) get_option( 'pex_seo_regex', array() ) as $rule ) {
				$pattern = self::pattern( $rule['source'] );
				// Rules are commonly written with or without the leading slash.
				foreach ( array( $path, ltrim( $path, '/' ) ) as $subject ) {
					if ( 1 === @preg_match( $pattern, $subject, $match ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
						$row = (object) $rule;
						// The target replaces the whole address, with $1, $2... filled in from the match.
						$to = preg_replace_callback(
							'/\$(\d{1,2})/',
							static function ( $m ) use ( $match ) {
								return str_replace( '%2F', '/', rawurlencode( $match[ (int) $m[1] ] ?? '' ) );
							},
							$rule['target']
						);
						break 2;
					}
				}
			}
		}
		if ( ! $row ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $row->id ) );
		if ( 410 === (int) $row->code ) {
			status_header( 410 );
			nocache_headers();
			wp_die( esc_html__( 'This page was removed.', 'pex-seo' ), '', array( 'response' => 410 ) );
		}
		$url = self::absolute( $to );
		if ( self::is_internal( $url ) && ( $exact ? self::key( $url ) === $full : self::normalise( $url ) === $path ) ) {
			return; // A rule that points at itself must not loop.
		}
		if ( '' !== $query && ! $exact && false === strpos( $url, '?' ) && false === strpos( $url, '#' ) ) {
			$url .= '?' . $query;
		}
		wp_redirect( esc_url_raw( $url ), (int) $row->code, 'PEX SEO' ); // phpcs:ignore WordPress.Security.SafeRedirect -- targets are set by administrators.
		exit;
	}

	private static function pattern( string $source ): string {
		return '#' . str_replace( '#', '\#', $source ) . '#u';
	}

	private static function absolute( string $target ): string {
		return preg_match( '#^https?://#i', $target ) ? $target : home_url( '/' . ltrim( $target, '/' ) );
	}

	private static function is_internal( string $url ): bool {
		$host = static function ( string $address ) {
			return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) );
		};
		return $host( $url ) === $host( home_url() );
	}

	/**
	 * Creates or replaces a redirect.
	 *
	 * @return true|\WP_Error
	 */
	public static function save( string $source, string $target, int $code = 301, bool $regex = false, bool $active = true, bool $dry = false ) {
		global $wpdb;
		$source = trim( $source );
		$target = trim( $target );
		if ( ! in_array( $code, self::CODES, true ) ) {
			$code = 301;
		}
		if ( '' === $source || ( '' === $target && 410 !== $code ) ) {
			return new \WP_Error( 'pex_seo_empty', __( 'Fill in both addresses.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		if ( $regex ) {
			if ( false === @preg_match( self::pattern( $source ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				return new \WP_Error( 'pex_seo_regex', __( 'That regular expression is not valid.', 'pex-seo' ), array( 'status' => 400 ) );
			}
		} else {
			if ( preg_match( '#^https?://#i', $source ) && ! self::is_internal( $source ) ) {
				return new \WP_Error( 'pex_seo_external', __( 'The old address must belong to this site.', 'pex-seo' ), array( 'status' => 400 ) );
			}
			$source = self::key( $source );
			if ( '/' === $source ) {
				return new \WP_Error( 'pex_seo_home', __( 'The home page cannot be redirected here.', 'pex-seo' ), array( 'status' => 400 ) );
			}
		}
		$target = 410 === $code ? '' : ( preg_match( '#^https?://#i', $target ) || $regex ? sanitize_url( $target ) : '/' . ltrim( sanitize_url( '/' . ltrim( $target, '/' ) ), '/' ) );
		if ( ! $regex && '' !== $target && self::is_internal( self::absolute( $target ) ) && self::key( self::absolute( $target ) ) === $source ) {
			return new \WP_Error( 'pex_seo_loop', __( 'The two addresses are the same.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		if ( $dry ) {
			return true;
		}
		$ok = $wpdb->replace(
			self::table(),
			array(
				'hash'     => md5( ( $regex ? 'regex:' : '' ) . $source ),
				'source'   => $source,
				'target'   => $target,
				'code'     => $code,
				'is_regex' => (int) $regex,
				'active'   => (int) $active,
			)
		);
		if ( ! $ok ) {
			return new \WP_Error( 'pex_seo_db', __( 'The redirect could not be saved.', 'pex-seo' ), array( 'status' => 500 ) );
		}
		if ( ! $regex ) {
			$wpdb->delete( self::table( '404' ), array( 'hash' => md5( $source ) ) );
		}
		self::cache_regex();
		return true;
	}

	public static function exists( string $source, bool $regex = false ): bool {
		global $wpdb;
		$key = $regex ? 'regex:' . $source : self::key( $source );
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE hash = %s', self::table(), md5( $key ) ) );
	}

	/**
	 * Reads a list with one redirect per line: old address, new address and, optionally, the kind.
	 * Columns may be separated by tabs, semicolons, commas, an arrow or spaces.
	 */
	public static function import( string $text, bool $active, bool $dry ): array {
		$out  = array();
		$seen = array();
		foreach ( array_slice( preg_split( '/\R/u', str_replace( "\xEF\xBB\xBF", '', $text ) ), 0, 2000 ) as $i => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$cells = array( $line );
			foreach ( array( "\t", ';', ',' ) as $mark ) {
				if ( false !== strpos( $line, $mark ) ) {
					$cells = str_getcsv( $line, $mark, '"', '' );
					break;
				}
			}
			if ( 1 === count( $cells ) ) {
				$cells = preg_split( '/\s*(?:->|=>|→)\s*|\s+/u', $line );
			}
			$cells  = array_map( 'trim', array_map( 'strval', $cells ) );
			$source = $cells[0];
			$target = $cells[1] ?? '';
			$code   = (int) ( $cells[2] ?? 301 );
			$code   = in_array( $code, self::CODES, true ) ? $code : 301;
			if ( 0 === $i && false === strpos( $source . $target, '/' ) ) {
				continue; // Column names.
			}
			// The old site may have had another domain: only the path reaches this one.
			if ( preg_match( '#^https?://[^/?]+(.*)$#i', $source, $m ) ) {
				$source = '/' . ltrim( $m[1], '/' );
			}
			$row = array(
				'source' => '' === $source ? $line : self::key( $source ),
				'target' => $target,
				'code'   => $code,
				'error'  => '',
				'note'   => '',
				'gone'   => false,
			);
			if ( isset( $seen[ $row['source'] ] ) ) {
				$row['error'] = __( 'This old address is repeated in the list.', 'pex-seo' );
			} else {
				$seen[ $row['source'] ] = true;
				$known                  = self::exists( $source );
				$done                   = self::save( $source, $target, $code, false, $active, $dry );
				if ( is_wp_error( $done ) ) {
					$row['error'] = $done->get_error_message();
				} elseif ( 410 !== $code && ! self::found( $target ) ) {
					$row['gone'] = true;
					$row['note'] = __( 'The new address does not exist on this site yet.', 'pex-seo' );
				} elseif ( $known ) {
					$row['note'] = __( 'Replaces the redirect that already exists.', 'pex-seo' );
				} elseif ( false === strpos( $row['source'], '?' ) && url_to_postid( home_url( $row['source'] ) ) ) {
					$row['note'] = __( 'There is still a page at this address. It will no longer open.', 'pex-seo' );
				}
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Whether an address of this site opens something. Other sites are taken as good. */
	private static function found( string $target ): bool {
		$url = self::absolute( $target );
		if ( ! self::is_internal( $url ) ) {
			return true;
		}
		$path = self::normalise( $url );
		$url  = home_url( $path );
		if ( '/' === $path || url_to_postid( $url ) || is_file( ABSPATH . ltrim( $path, '/' ) ) ) {
			return true;
		}
		foreach ( Options::post_types() as $type => $label ) {
			$archive = get_post_type_archive_link( $type );
			if ( $archive && self::normalise( $archive ) === $path ) {
				return true;
			}
		}
		$terms = get_terms(
			array(
				'taxonomy'   => array_keys( Options::taxonomies() ),
				'slug'       => sanitize_title( basename( $path ) ),
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$link = get_term_link( $term );
			if ( ! is_wp_error( $link ) && self::normalise( $link ) === $path ) {
				return true;
			}
		}
		return false;
	}

	/** Turns redirects on or off without losing them. */
	public static function activate( array $ids, bool $active ) {
		global $wpdb;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$wpdb->update( self::table(), array( 'active' => (int) $active ), array( 'id' => $id ) );
		}
		self::cache_regex();
	}

	public static function delete( int $id ) {
		$GLOBALS['wpdb']->delete( self::table(), array( 'id' => $id ) );
		self::cache_regex();
	}

	/** Regex rules live in an autoloaded option, so requests without a match cost no extra query. */
	private static function cache_regex() {
		global $wpdb;
		update_option( 'pex_seo_regex', $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, target, code FROM %i WHERE is_regex = 1 AND active = 1 ORDER BY id', self::table() ), ARRAY_A ), true );
	}

	public static function all(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, target, code, is_regex, active, hits, last_hit FROM %i ORDER BY id DESC LIMIT 2000', self::table() ), ARRAY_A );
	}

	public static function not_found(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT hash, path, referrer, hits, last_hit FROM %i ORDER BY hits DESC, last_hit DESC LIMIT 200', self::table( '404' ) ), ARRAY_A );
	}

	public static function clear_404() {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', self::table( '404' ) ) );
	}

	/** Counts missing pages. Stores no IP address or browser details. */
	public static function log() {
		global $wpdb;
		if ( ! is_404() || ! Options::get( 'log_404' ) ) {
			return;
		}
		$path = self::path();
		// Vulnerability scanners and asset requests would drown the useful entries.
		if ( strlen( $path ) > 500 || preg_match( '#\.(php\d?|env|git|sql|bak|zip|gz|asp|aspx|jsp|map|js|css|ico)$|/\.|wp-(admin|login|includes|content/plugins)#i', $path ) ) {
			return;
		}
		$ref = esc_url_raw( strtok( (string) wp_get_raw_referer(), '?' ) );
		$now = current_time( 'mysql', true );
		$hit = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s, referrer = IF( %s = "", referrer, %s ) WHERE hash = %s', self::table( '404' ), $now, $ref, $ref, md5( $path ) ) );
		if ( $hit ) {
			return;
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( '404' ) ) ) >= self::MAX_404 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY hits ASC, last_hit ASC LIMIT 100', self::table( '404' ) ) );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i ( hash, path, referrer, last_hit ) VALUES ( %s, %s, %s, %s )', self::table( '404' ), md5( $path ), $path, $ref, $now ) );
	}

	public static function remember( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! isset( Options::post_types()[ $post->post_type ] ) ) {
			return;
		}
		$ids = array( $post->ID );
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$pages = get_pages(
				array(
					'child_of'  => $post->ID,
					'post_type' => $post->post_type,
				)
			);
			$ids   = array_merge( $ids, wp_list_pluck( $pages ? $pages : array(), 'ID' ) );
		}
		self::$before = array();
		foreach ( $ids as $id ) {
			self::$before[ $id ] = get_permalink( $id );
		}
	}

	public static function moved( $post_id ) {
		global $wpdb;
		if ( ! isset( self::$before[ $post_id ] ) ) {
			return;
		}
		$before       = self::$before;
		self::$before = array();
		foreach ( $before as $id => $old ) {
			clean_post_cache( $id );
			$new = get_permalink( $id );
			if ( 'publish' !== get_post_status( $id ) || self::normalise( $old ) === self::normalise( $new ) || false !== strpos( $old, '?' ) ) {
				continue;
			}
			$path = self::normalise( $new );
			// The new address is live again, so nothing may redirect away from it; older rules skip the middle step.
			$wpdb->delete( self::table(), array( 'hash' => md5( $path ) ) );
			$wpdb->update( self::table(), array( 'target' => $path . '/' ), array( 'target' => self::normalise( $old ) . '/' ) );
			self::save( $old, $path . '/' );
		}
	}
}
