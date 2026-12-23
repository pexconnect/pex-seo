<?php
/**
 * Search Console: results, opportunities and index status.
 *
 * Uses an OAuth client that belongs to the site owner. Read-only access; tokens are encrypted in the database.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Google {
	const OPTION = 'pex_seo_google';
	const DATA   = 'pex_seo_google_data';
	const SCOPE  = 'https://www.googleapis.com/auth/webmasters.readonly';
	const DAYS   = 28;

	public static function init() {
		add_action( 'admin_post_pex_seo_google_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_pex_seo_google', array( self::class, 'callback' ) );
		add_action( 'pex_seo_google_sync', array( self::class, 'sync' ) );
	}

	// Storage.

	private static function saved(): array {
		return (array) get_option( self::OPTION, array() ) + array(
			'client_id' => '',
			'secret'    => '',
			'refresh'   => '',
			'property'  => '',
			'error'     => '',
		);
	}

	private static function save( array $in ) {
		update_option( self::OPTION, array_merge( self::saved(), $in ), false );
	}

	private static function key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . 'pex-seo-google', true );
	}

	/** Encrypts a secret before it is saved. */
	public static function lock( string $text ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $text, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- encrypted bytes, stored as text.
	}

	public static function unlock( string $text ): string {
		$raw = base64_decode( $text, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$size  = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
		$plain = sodium_crypto_secretbox_open( substr( $raw, $size ), substr( $raw, 0, $size ), self::key() );
		return false === $plain ? '' : $plain;
	}

	// Connection.

	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=pex_seo_google' );
	}

	public static function ready(): bool {
		$s = self::saved();
		return '' !== $s['refresh'] && '' !== $s['property'];
	}

	/** What the screen may know. Never includes the secret or a token. */
	public static function state(): array {
		$s    = self::saved();
		$data = get_option( self::DATA, array() );
		return array(
			'clientId'    => $s['client_id'],
			'hasSecret'   => '' !== $s['secret'],
			'connected'   => '' !== $s['refresh'],
			'property'    => $s['property'],
			'error'       => $s['error'],
			'redirectUri' => self::redirect_uri(),
			'connectUrl'  => wp_nonce_url( admin_url( 'admin-post.php?action=pex_seo_google_connect' ), 'pex_seo_google' ),
			'data'        => $data ? $data : null,
		);
	}

	public static function set_client( string $id, string $secret ) {
		$in = array( 'client_id' => sanitize_text_field( $id ) );
		if ( '' !== trim( $secret ) ) {
			$in['secret'] = self::lock( trim( $secret ) );
		}
		self::save( $in );
	}

	private static function back( string $error = '' ) {
		self::save( array( 'error' => $error ) );
		wp_safe_redirect( admin_url( 'admin.php?page=pex-seo#google' ) );
		exit;
	}

	public static function connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'pex-seo' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'pex_seo_google' );
		$state    = wp_generate_password( 40, false );
		$verifier = wp_generate_password( 64, false );
		set_transient( 'pex_seo_oauth_' . get_current_user_id(), array( $state, $verifier ), 10 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.Security.SafeRedirect -- fixed Google address.
		wp_redirect(
			'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(
				array(
					'client_id'             => self::saved()['client_id'],
					'redirect_uri'          => self::redirect_uri(),
					'response_type'         => 'code',
					'scope'                 => self::SCOPE,
					'access_type'           => 'offline',
					'prompt'                => 'consent',
					'state'                 => $state,
					'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- required by PKCE.
					'code_challenge_method' => 'S256',
				),
				'',
				'&'
			)
		);
		exit;
	}

	public static function callback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot do this.', 'pex-seo' ), '', array( 'response' => 403 ) );
		}
		$name   = 'pex_seo_oauth_' . get_current_user_id();
		$wanted = get_transient( $name );
		delete_transient( $name );
		// phpcs:disable WordPress.Security.NonceVerification -- the state value is the one-time token of this flow.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable
		if ( ! is_array( $wanted ) || ! hash_equals( $wanted[0], $state ) ) {
			self::back( __( 'The connection expired. Try again.', 'pex-seo' ) );
		}
		if ( '' === $code ) {
			self::back( __( 'Google did not give access.', 'pex-seo' ) );
		}
		$token = self::token(
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'code_verifier' => $wanted[1],
			)
		);
		if ( is_wp_error( $token ) || empty( $token['refresh_token'] ) ) {
			self::back( is_wp_error( $token ) ? $token->get_error_message() : __( 'Google did not give access.', 'pex-seo' ) );
		}
		self::save( array( 'refresh' => self::lock( $token['refresh_token'] ) ) );
		self::remember( $token );
		$sites = self::properties();
		if ( ! is_wp_error( $sites ) ) {
			self::save( array( 'property' => self::best_property( $sites ) ) );
		}
		if ( ! wp_next_scheduled( 'pex_seo_google_sync' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'pex_seo_google_sync' );
		}
		self::back();
	}

	public static function disconnect() {
		$refresh = self::unlock( self::saved()['refresh'] );
		if ( $refresh ) {
			wp_remote_post( 'https://oauth2.googleapis.com/revoke', array( 'body' => array( 'token' => $refresh ) ) );
		}
		self::save(
			array(
				'refresh'  => '',
				'property' => '',
				'error'    => '',
			)
		);
		delete_option( self::DATA );
		delete_transient( 'pex_seo_google_token' );
		wp_unschedule_hook( 'pex_seo_google_sync' );
	}

	/** @return array|\WP_Error */
	private static function token( array $body ) {
		$s   = self::saved();
		$res = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 15,
				'body'    => $body + array(
					'client_id'     => $s['client_id'],
					'client_secret' => self::unlock( $s['secret'] ),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $json['access_token'] ) ) {
			return new \WP_Error( 'pex_seo_google', 'Google: ' . sanitize_text_field( $json['error_description'] ?? $json['error'] ?? (string) wp_remote_retrieve_response_code( $res ) ), array( 'status' => 502 ) );
		}
		return $json;
	}

	private static function remember( array $token ) {
		set_transient( 'pex_seo_google_token', self::lock( $token['access_token'] ), max( 60, (int) ( $token['expires_in'] ?? 3600 ) - 120 ) );
	}

	/** @return string|\WP_Error */
	private static function access() {
		$kept = self::unlock( (string) get_transient( 'pex_seo_google_token' ) );
		if ( $kept ) {
			return $kept;
		}
		$refresh = self::unlock( self::saved()['refresh'] );
		if ( ! $refresh ) {
			return new \WP_Error( 'pex_seo_google_off', __( 'Connect to Search Console again.', 'pex-seo' ), array( 'status' => 409 ) );
		}
		$token = self::token(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		self::remember( $token );
		return $token['access_token'];
	}

	/** @return array|\WP_Error */
	private static function call( string $url, ?array $body = null ) {
		$token = self::access();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => null === $body ? 'GET' : 'POST',
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return new \WP_Error( 'pex_seo_google', 'Google: ' . sanitize_text_field( $json['error']['message'] ?? (string) wp_remote_retrieve_response_code( $res ) ), array( 'status' => 502 ) );
		}
		return (array) $json;
	}

	/** @return string[]|\WP_Error */
	public static function properties() {
		$res = self::call( 'https://www.googleapis.com/webmasters/v3/sites' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( $res['siteEntry'] ?? array() as $site ) {
			if ( 'siteUnverifiedUser' !== ( $site['permissionLevel'] ?? '' ) ) {
				$out[] = (string) $site['siteUrl'];
			}
		}
		return $out;
	}

	/** The property that covers this site: the domain first, then the address. */
	public static function best_property( array $sites ): string {
		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$parts = explode( '.', $host );
		while ( count( $parts ) > 1 ) {
			if ( in_array( 'sc-domain:' . implode( '.', $parts ), $sites, true ) ) {
				return 'sc-domain:' . implode( '.', $parts );
			}
			array_shift( $parts );
		}
		$home = home_url( '/' );
		foreach ( $sites as $site ) {
			if ( 0 === strpos( $home, $site ) ) {
				return $site;
			}
		}
		return '';
	}

	/** @return true|\WP_Error */
	public static function set_property( string $property ) {
		$sites = self::properties();
		if ( is_wp_error( $sites ) ) {
			return $sites;
		}
		if ( ! in_array( $property, $sites, true ) ) {
			return new \WP_Error( 'pex_seo_property', __( 'Choose a property from the list.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		self::save( array( 'property' => $property ) );
		delete_option( self::DATA );
		return true;
	}

	// Results.

	/** @return array|\WP_Error */
	private static function query( array $dimensions, string $from, string $to, int $limit ) {
		$body = array(
			'startDate'  => $from,
			'endDate'    => $to,
			'dimensions' => $dimensions,
			'rowLimit'   => $limit,
		);
		// A domain property also covers other subdomains; keep only this site.
		$property = self::saved()['property'];
		if ( 0 === strpos( $property, 'sc-domain:' ) ) {
			$body['dimensionFilterGroups'] = array(
				array(
					'filters' => array(
						array(
							'dimension'  => 'page',
							'operator'   => 'includingRegex',
							'expression' => '^https?://(www\.)?' . preg_quote( preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) . '(/|$)', // phpcs:ignore WordPress.PHP.PregQuoteDelimiter -- RE2 pattern sent to Google.
						),
					),
				),
			);
		}
		$res = self::call( 'https://www.googleapis.com/webmasters/v3/sites/' . rawurlencode( $property ) . '/searchAnalytics/query', $body );
		return is_wp_error( $res ) ? $res : ( $res['rows'] ?? array() );
	}

	private static function numbers( array $row ): array {
		return array(
			'clicks'      => (int) ( $row['clicks'] ?? 0 ),
			'impressions' => (int) ( $row['impressions'] ?? 0 ),
			'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
		);
	}

	private static function total( array $days ): array {
		$sum = array(
			'clicks'      => 0,
			'impressions' => 0,
			'position'    => 0,
		);
		foreach ( $days as $day ) {
			$sum['clicks']      += $day['clicks'];
			$sum['impressions'] += $day['impressions'];
			$sum['position']    += $day['position'] * $day['impressions'];
		}
		$sum['position'] = $sum['impressions'] ? round( $sum['position'] / $sum['impressions'], 1 ) : 0;
		return $sum;
	}

	/**
	 * Fetches the last 28 full days and the 28 before them, and keeps a summary.
	 *
	 * @return true|\WP_Error
	 */
	public static function sync() {
		if ( '' === self::saved()['refresh'] || '' === self::saved()['property'] ) {
			return new \WP_Error( 'pex_seo_google_off', __( 'Choose a property from the list.', 'pex-seo' ), array( 'status' => 409 ) );
		}
		// Search Console works in Pacific time and takes two to three days to close the numbers.
		$day   = new \DateTimeImmutable( '-3 days', new \DateTimeZone( 'America/Los_Angeles' ) );
		$to    = $day->format( 'Y-m-d' );
		$from  = $day->modify( '-' . ( self::DAYS - 1 ) . ' days' )->format( 'Y-m-d' );
		$to0   = $day->modify( '-' . self::DAYS . ' days' )->format( 'Y-m-d' );
		$from0 = $day->modify( '-' . ( 2 * self::DAYS - 1 ) . ' days' )->format( 'Y-m-d' );

		$raw = array();
		foreach ( array(
			'days'     => array( array( 'date' ), $from0, $to, 100 ),
			'pages'    => array( array( 'page' ), $from, $to, 1000 ),
			'pages0'   => array( array( 'page' ), $from0, $to0, 1000 ),
			'queries'  => array( array( 'query' ), $from, $to, 2000 ),
			'queries0' => array( array( 'query' ), $from0, $to0, 2000 ),
			'pairs'    => array( array( 'page', 'query' ), $from, $to, 5000 ),
		) as $name => $args ) {
			$rows = self::query( ...$args );
			if ( is_wp_error( $rows ) ) {
				self::save( array( 'error' => $rows->get_error_message() ) );
				return $rows;
			}
			$raw[ $name ] = $rows;
		}
		self::save( array( 'error' => '' ) );
		update_option( self::DATA, self::summarise( $raw, $from, $to ), false );
		return true;
	}

	/** Totals and best rows of any period against another; null when Google does not answer. */
	public static function period( string $from, string $to, string $from0, string $to0 ): ?array {
		$out = array();
		foreach ( array(
			'now'     => array( array( 'date' ), $from, $to, 100 ),
			'before'  => array( array( 'date' ), $from0, $to0, 100 ),
			'queries' => array( array( 'query' ), $from, $to, 10 ),
			'pages'   => array( array( 'page' ), $from, $to, 5 ),
		) as $name => $args ) {
			$rows = self::query( ...$args );
			if ( is_wp_error( $rows ) ) {
				return null;
			}
			$out[ $name ] = $rows;
		}
		foreach ( array( 'now', 'before' ) as $name ) {
			$out[ $name ] = self::total( array_map( array( self::class, 'numbers' ), $out[ $name ] ) );
		}
		foreach ( $out['queries'] as &$row ) {
			$row = array( 'query' => (string) $row['keys'][0] ) + self::numbers( $row );
		}
		unset( $row );
		foreach ( $out['pages'] as &$row ) {
			$url = (string) $row['keys'][0];
			$id  = trailingslashit( $url ) === home_url( '/' ) ? (int) get_option( 'page_on_front' ) : url_to_postid( $url );
			$row = array(
				'url'   => $url,
				'title' => $id ? Template::plain( (string) get_post_field( 'post_title', $id ) ) : Redirects::normalise( $url ),
			) + self::numbers( $row );
		}
		return $out;
	}

	/** Turns the raw rows into what the screens show. */
	public static function summarise( array $raw, string $from, string $to ): array {
		$days = array();
		foreach ( $raw['days'] as $row ) {
			$days[ $row['keys'][0] ] = self::numbers( $row );
		}
		// A day with no impressions has no row; the chart still needs it.
		$series = array();
		$start  = new \DateTimeImmutable( $from );
		for ( $i = 0; $i < self::DAYS; $i++ ) {
			$now      = $start->modify( sprintf( '%+d days', $i ) )->format( 'Y-m-d' );
			$then     = $start->modify( sprintf( '%+d days', $i - self::DAYS ) )->format( 'Y-m-d' );
			$none     = self::numbers( array() );
			$series[] = array(
				'date'   => $now,
				'now'    => $days[ $now ] ?? $none,
				'before' => $days[ $then ] ?? $none,
			);
		}

		$index = static function ( array $rows ) {
			$out = array();
			foreach ( $rows as $row ) {
				$out[ $row['keys'][0] ] = self::numbers( $row );
			}
			return $out;
		};
		$pages    = $index( $raw['pages'] );
		$pages0   = $index( $raw['pages0'] );
		$queries  = $index( $raw['queries'] );
		$queries0 = $index( $raw['queries0'] );
		$ids      = array();
		$id_of    = static function ( string $url ) use ( &$ids ) {
			$url = strtok( $url, '#' );
			if ( ! isset( $ids[ $url ] ) ) {
				$home        = trailingslashit( $url ) === home_url( '/' );
				$ids[ $url ] = $home && 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : url_to_postid( $url );
			}
			return $ids[ $url ];
		};
		$path  = static function ( string $url ) {
			return Redirects::normalise( $url );
		};

		// Typical click rate of this site by position, so a page is only compared with its own neighbours.
		$rate = array(
			3  => array( 0, 0 ),
			10 => array( 0, 0 ),
		);
		foreach ( $pages as $row ) {
			$group = $row['position'] <= 3.5 ? 3 : 10;
			if ( $row['position'] <= 10.5 ) {
				$rate[ $group ][0] += $row['clicks'];
				$rate[ $group ][1] += $row['impressions'];
			}
		}
		$top    = array();
		$posts  = array();
		$low    = array();
		$losing = array();
		foreach ( $pages as $url => $row ) {
			$id   = $id_of( $url );
			$item = array(
				'id'     => $id,
				'path'   => $path( $url ),
				'title'  => $id ? Template::plain( get_post_field( 'post_title', $id ) ) : '',
				'before' => $pages0[ $url ] ?? null,
			) + $row;
			$top[] = $item;
			if ( $id && ! isset( $posts[ $id ] ) ) {
				$posts[ $id ] = $row + array( 'queries' => array() );
			}
			$group = $row['position'] <= 3.5 ? 3 : 10;
			if ( $row['position'] <= 10.5 && $row['impressions'] >= 100 && $rate[ $group ][0] > 0 && $row['clicks'] / $row['impressions'] < 0.5 * $rate[ $group ][0] / $rate[ $group ][1] ) {
				$low[] = $item + array( 'typical' => round( $rate[ $group ][0] / $rate[ $group ][1], 4 ) );
			}
		}
		foreach ( $pages0 as $url => $before ) {
			$now = $pages[ $url ] ?? self::numbers( array() );
			if ( $before['clicks'] - $now['clicks'] >= 5 && $now['clicks'] <= 0.7 * $before['clicks'] ) {
				$id       = $id_of( $url );
				$losing[] = array(
					'id'     => $id,
					'path'   => $path( $url ),
					'title'  => $id ? Template::plain( get_post_field( 'post_title', $id ) ) : '',
					'before' => $before,
				) + $now;
			}
		}

		$close = array();
		foreach ( $raw['pairs'] as $row ) {
			$n    = self::numbers( $row );
			$id   = $id_of( $row['keys'][0] );
			$pair = array( 'query' => $row['keys'][1] ) + $n;
			if ( $id && isset( $posts[ $id ] ) ) {
				$posts[ $id ]['queries'][] = $pair;
			}
			if ( $n['position'] >= 4 && $n['position'] <= 20 && $n['impressions'] >= 10 ) {
				$close[] = $pair + array(
					'id'    => $id,
					'path'  => $path( $row['keys'][0] ),
					'title' => $id ? Template::plain( get_post_field( 'post_title', $id ) ) : '',
				);
			}
		}
		$by = static function ( string $field ) {
			return static function ( $a, $b ) use ( $field ) {
				return $b[ $field ] <=> $a[ $field ];
			};
		};
		foreach ( $posts as &$post ) {
			usort( $post['queries'], $by( 'impressions' ) );
			$post['queries'] = array_slice( $post['queries'], 0, 10 );
		}
		unset( $post );
		usort( $close, $by( 'impressions' ) );
		usort( $low, $by( 'impressions' ) );
		usort(
			$losing,
			static function ( $a, $b ) {
				return ( $b['before']['clicks'] - $b['clicks'] ) <=> ( $a['before']['clicks'] - $a['clicks'] );
			}
		);

		$top_queries = array();
		foreach ( array_slice( $queries, 0, 100, true ) as $text => $row ) {
			$top_queries[] = array(
				'query'  => (string) $text,
				'before' => $queries0[ $text ] ?? null,
			) + $row;
		}

		return array(
			'synced'   => time(),
			'from'     => $from,
			'to'       => $to,
			'series'   => $series,
			'now'      => self::total( array_column( $series, 'now' ) ),
			'before'   => self::total( array_column( $series, 'before' ) ),
			'pages'    => array_slice( $top, 0, 100 ),
			'queries'  => $top_queries,
			'close'    => array_slice( $close, 0, 50 ),
			'low'      => array_slice( $low, 0, 30 ),
			'losing'   => array_slice( $losing, 0, 30 ),
			'keywords' => self::keywords( $queries, $queries0 ),
			'posts'    => $posts,
		);
	}

	/** Where the focus keywords chosen in the pages stand. */
	private static function keywords( array $queries, array $queries0 ): array {
		global $wpdb;
		$fold = static function ( array $rows ) {
			$out = array();
			foreach ( $rows as $text => $row ) {
				$key = Analyzer::fold( (string) $text );
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = $row;
				}
			}
			return $out;
		};
		$now  = $fold( $queries );
		$old  = $fold( $queries0 );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id id, m.meta_value keyword, p.post_title title FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id AND p.post_status = 'publish' WHERE m.meta_key = %s LIMIT 500", Meta::PREFIX . 'keyword' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( $rows as $row ) {
			$key   = Analyzer::fold( $row->keyword );
			$out[] = array(
				'id'      => (int) $row->id,
				'title'   => Template::plain( $row->title ),
				'keyword' => $row->keyword,
				'now'     => $now[ $key ] ?? null,
				'before'  => $old[ $key ] ?? null,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return ( $a['now']['position'] ?? 999 ) <=> ( $b['now']['position'] ?? 999 );
			}
		);
		return $out;
	}

	public static function for_post( int $id ): ?array {
		$data = get_option( self::DATA, array() );
		if ( ! $data ) {
			return null;
		}
		return ( $data['posts'][ $id ] ?? self::numbers( array() ) + array( 'queries' => array() ) );
	}

	/** Asks Google for the index status of one page. */
	public static function inspect( int $id ) {
		$res = self::call(
			'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect',
			array(
				'inspectionUrl' => get_permalink( $id ),
				'siteUrl'       => self::saved()['property'],
				'languageCode'  => str_replace( '_', '-', get_user_locale() ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$r = $res['inspectionResult']['indexStatusResult'] ?? array();
		return array(
			'verdict'   => sanitize_key( $r['verdict'] ?? '' ),
			'state'     => sanitize_text_field( $r['coverageState'] ?? '' ),
			'crawled'   => sanitize_text_field( $r['lastCrawlTime'] ?? '' ),
			'canonical' => ! empty( $r['googleCanonical'] ) && untrailingslashit( $r['googleCanonical'] ) !== untrailingslashit( (string) get_permalink( $id ) ) ? esc_url_raw( $r['googleCanonical'] ) : '',
			'link'      => esc_url_raw( $res['inspectionResult']['inspectionResultLink'] ?? '' ),
		);
	}
}
