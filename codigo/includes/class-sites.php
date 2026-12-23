<?php
/**
 * One screen for several sites. Each site decides whether another site may read its numbers.
 *
 * The connection is read-only: the panel asks, the site answers with totals, and nothing can be changed from outside.
 * Every request is signed with a secret that never travels again after the connection code is pasted.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Sites {
	const OPTION = 'pex_seo_network';
	const EVENT  = 'pex_seo_network_sync';
	const ROUTE  = '/network/summary';
	const PREFIX = 'pexseo1_';
	/** Seconds that the clocks of two servers may differ. */
	const DRIFT = 300;
	const BATCH = 10;

	public static function init() {
		add_action( self::EVENT, array( self::class, 'sync' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	public static function schedule() {
		$is = wp_next_scheduled( self::EVENT );
		if ( self::saved()['panel'] && ! $is ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::EVENT );
		} elseif ( ! self::saved()['panel'] && $is ) {
			wp_unschedule_hook( self::EVENT );
		}
	}

	private static function saved(): array {
		return (array) get_option( self::OPTION, array() ) + array(
			'panel' => false,
			'share' => array(),
			'sites' => array(),
		);
	}

	private static function save( array $in ) {
		update_option( self::OPTION, $in + self::saved(), false );
	}

	public static function is_panel(): bool {
		return (bool) self::saved()['panel'];
	}

	public static function set_panel( bool $on ) {
		self::save( array( 'panel' => $on ) );
		self::schedule();
	}

	// The site that is read.

	/** What the settings screen may know. Never includes a secret. */
	public static function state(): array {
		$s = self::saved();
		return array(
			'panel'   => (bool) $s['panel'],
			'shared'  => (bool) $s['share'],
			'created' => $s['share']['created'] ?? 0,
			'read'    => $s['share']['read'] ?? 0,
		);
	}

	/** Makes a new connection code. The one before it stops working. */
	public static function create_code(): string {
		$id     = bin2hex( random_bytes( 8 ) );
		$secret = bin2hex( random_bytes( 32 ) );
		self::save(
			array(
				'share' => array(
					'id'      => $id,
					'secret'  => Google::lock( $secret ),
					'created' => time(),
					'read'    => 0,
				),
			)
		);
		$json = (string) wp_json_encode(
			array(
				'url'    => rest_url( Rest::NS . self::ROUTE ),
				'id'     => $id,
				'secret' => $secret,
			)
		);
		return self::PREFIX . rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- makes the code easy to copy.
	}

	public static function revoke() {
		self::save( array( 'share' => array() ) );
	}

	private static function sign( string $secret, string $id, string $time, string $nonce ): string {
		return hash_hmac( 'sha256', implode( "\n", array( self::ROUTE, $id, $time, $nonce ) ), $secret );
	}

	/** @return true|\WP_Error */
	public static function allowed( \WP_REST_Request $r ) {
		$share = self::saved()['share'];
		$in    = array();
		foreach ( array( 'id', 'time', 'nonce', 'signature' ) as $name ) {
			$in[ $name ] = is_string( $r[ $name ] ) ? $r[ $name ] : '';
		}
		$secret = $share ? Google::unlock( $share['secret'] ) : '';
		if ( '' === $secret || ! hash_equals( $share['id'], $in['id'] ) || ! hash_equals( self::sign( $secret, $in['id'], $in['time'], $in['nonce'] ), $in['signature'] ) ) {
			return new \WP_Error( 'pex_seo_network_denied', __( 'The connection code is not valid.', 'pex-seo' ), array( 'status' => 401 ) );
		}
		if ( abs( time() - (int) $in['time'] ) > self::DRIFT ) {
			return new \WP_Error( 'pex_seo_network_clock', __( 'The clocks of the two servers do not match.', 'pex-seo' ), array( 'status' => 401 ) );
		}
		// Each signed request works once.
		$used = 'pex_seo_used_' . md5( $in['nonce'] );
		if ( get_transient( $used ) ) {
			return new \WP_Error( 'pex_seo_network_denied', __( 'The connection code is not valid.', 'pex-seo' ), array( 'status' => 401 ) );
		}
		set_transient( $used, 1, 2 * self::DRIFT );
		return true;
	}

	/** Answers the panel. */
	public static function answer(): \WP_REST_Response {
		$share = self::saved()['share'];
		self::save( array( 'share' => array( 'read' => time() ) + $share ) );
		return new \WP_REST_Response( self::summary(), 200, array( 'Cache-Control' => 'no-store' ) );
	}

	/** Totals only: no searches, no people and no text from the site. */
	public static function summary(): array {
		$report = Audit::report();
		$google = get_option( Google::DATA, array() );
		$then   = null;
		foreach ( (array) get_option( 'pex_seo_history', array() ) as $day => $score ) {
			if ( null === $then || $day <= wp_date( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ) ) {
				$then = (int) $score;
			}
		}
		$missing = 0;
		foreach ( Redirects::not_found() as $row ) {
			$missing += strtotime( $row['last_hit'] . ' UTC' ) > time() - 28 * DAY_IN_SECONDS ? 1 : 0;
		}
		$issues = array();
		foreach ( array_slice( $report['issues'], 0, 5 ) as $issue ) {
			$issues[] = array(
				'id'    => $issue['id'],
				'count' => $issue['count'],
				'gain'  => $issue['gain'],
			);
		}
		return array(
			'name'    => get_bloginfo( 'name' ),
			'url'     => home_url( '/' ),
			'admin'   => admin_url( 'admin.php?page=pex-seo' ),
			'version' => VERSION,
			'audited' => $report['audited'],
			'pages'   => $report['pages'],
			'score'   => $report['audited'] ? $report['score'] : null,
			'then'    => $then,
			'google'  => $google ? array(
				'now'    => $google['now'],
				'before' => $google['before'],
			) : null,
			'missing' => $missing,
			'hidden'  => ! get_option( 'blog_public' ),
			'issues'  => $issues,
		);
	}

	// The panel.

	/** Nothing that another site sends is trusted: only known fields, as numbers or plain text. */
	private static function clean( array $in, string $host ): array {
		$int     = static function ( $value, int $max = 1000000000 ): int {
			return is_numeric( $value ) ? (int) max( 0, min( $max, $value ) ) : 0;
		};
		$numbers = static function ( $row ) use ( $int ): array {
			$row = is_array( $row ) ? $row : array();
			return array(
				'clicks'      => $int( $row['clicks'] ?? 0 ),
				'impressions' => $int( $row['impressions'] ?? 0 ),
				'position'    => is_numeric( $row['position'] ?? null ) ? round( max( 0, min( 1000, (float) $row['position'] ) ), 1 ) : 0,
			);
		};
		$link    = static function ( $value ) use ( $host ): string {
			$url = is_string( $value ) ? esc_url_raw( $value, array( 'http', 'https' ) ) : '';
			return $url && wp_parse_url( $url, PHP_URL_HOST ) === $host ? $url : '';
		};
		$labels  = Audit::labels();
		$issues  = array();
		foreach ( array_slice( is_array( $in['issues'] ?? null ) ? $in['issues'] : array(), 0, 5 ) as $issue ) {
			$id = is_array( $issue ) && is_string( $issue['id'] ?? null ) ? $issue['id'] : '';
			if ( isset( $labels[ $id ] ) ) {
				$issues[] = array(
					'id'     => $id,
					'status' => $labels[ $id ][0],
					'label'  => $labels[ $id ][1],
					'count'  => $int( $issue['count'] ?? 0 ),
					'gain'   => $int( $issue['gain'] ?? 0 ),
				);
			}
		}
		$google = is_array( $in['google'] ?? null ) ? $in['google'] : null;
		$name   = is_string( $in['name'] ?? null ) ? mb_substr( Template::plain( $in['name'] ), 0, 80 ) : '';
		return array(
			'name'    => '' !== $name ? $name : $host,
			'url'     => $link( $in['url'] ?? '' ),
			'admin'   => $link( $in['admin'] ?? '' ),
			'version' => is_string( $in['version'] ?? null ) ? substr( preg_replace( '/[^0-9.]/', '', $in['version'] ), 0, 12 ) : '',
			'audited' => $int( $in['audited'] ?? 0, 9999999999 ),
			'pages'   => $int( $in['pages'] ?? 0 ),
			'score'   => is_numeric( $in['score'] ?? null ) ? $int( $in['score'], 100 ) : null,
			'then'    => is_numeric( $in['then'] ?? null ) ? $int( $in['then'], 100 ) : null,
			'google'  => $google ? array(
				'now'    => $numbers( $google['now'] ?? null ),
				'before' => $numbers( $google['before'] ?? null ),
			) : null,
			'missing' => $int( $in['missing'] ?? 0 ),
			'hidden'  => ! empty( $in['hidden'] ),
			'issues'  => $issues,
		);
	}

	/** @return array|\WP_Error The address, id and secret in a connection code. */
	private static function decode( string $code ) {
		$code = preg_replace( '/\s+/', '', $code );
		$in   = 0 === strpos( $code, self::PREFIX ) ? json_decode( (string) base64_decode( strtr( substr( $code, strlen( self::PREFIX ) ), '-_', '+/' ), true ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! is_array( $in ) || ! is_string( $in['url'] ?? null ) || ! preg_match( '/^[0-9a-f]{16}$/', (string) ( $in['id'] ?? '' ) ) || ! preg_match( '/^[0-9a-f]{64}$/', (string) ( $in['secret'] ?? '' ) ) ) {
			return new \WP_Error( 'pex_seo_code', __( 'This is not a complete connection code. Copy it again from the other site.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		$url = esc_url_raw( $in['url'], array( 'http', 'https' ) );
		$at  = wp_parse_url( $url );
		if ( empty( $at['host'] ) || false === strpos( rawurldecode( $url ), Rest::NS . self::ROUTE ) ) {
			return new \WP_Error( 'pex_seo_code', __( 'This is not a complete connection code. Copy it again from the other site.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		if ( 'https' !== $at['scheme'] && 'localhost' !== $at['host'] ) {
			return new \WP_Error( 'pex_seo_https', __( 'The other site needs HTTPS to be connected.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		return array(
			'url'    => $url,
			'host'   => $at['host'],
			'id'     => $in['id'],
			'secret' => $in['secret'],
		);
	}

	/** @return array|\WP_Error Clean numbers from one site. */
	private static function fetch( string $url, string $id, string $secret ) {
		$error = null;
		for ( $try = 0; $try < 2; $try++ ) {
			$time  = (string) time();
			$nonce = bin2hex( random_bytes( 16 ) );
			$res   = wp_safe_remote_get(
				add_query_arg(
					array(
						'id'        => $id,
						'time'      => $time,
						'nonce'     => $nonce,
						'signature' => self::sign( $secret, $id, $time, $nonce ),
					),
					$url
				),
				array(
					'timeout'             => 12,
					'redirection'         => 0,
					'limit_response_size' => 100 * KB_IN_BYTES,
					'user-agent'          => 'PEX SEO/' . VERSION,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			if ( is_wp_error( $res ) ) {
				/* translators: %s: error message. */
				$error = new \WP_Error( 'pex_seo_site', sprintf( __( 'The site did not answer: %s', 'pex-seo' ), $res->get_error_message() ), array( 'status' => 502 ) );
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 === $code && is_array( $body ) && isset( $body['version'], $body['pages'] ) ) {
				return self::clean( $body, (string) wp_parse_url( $url, PHP_URL_HOST ) );
			}
			$reason = is_array( $body ) && is_string( $body['code'] ?? null ) ? $body['code'] : '';
			if ( 'pex_seo_network_denied' === $reason ) {
				return new \WP_Error( 'pex_seo_site', __( 'The connection was turned off on that site. Create a new code there.', 'pex-seo' ), array( 'status' => 502 ) );
			}
			if ( 'pex_seo_network_clock' === $reason ) {
				return new \WP_Error( 'pex_seo_site', __( 'The clocks of the two servers do not match. Ask the hosting company to check them.', 'pex-seo' ), array( 'status' => 502 ) );
			}
			if ( 'rest_no_route' === $reason ) {
				return new \WP_Error( 'pex_seo_site', __( 'PEX SEO is off or out of date on that site.', 'pex-seo' ), array( 'status' => 502 ) );
			}
			if ( $code >= 300 && $code < 400 ) {
				return new \WP_Error( 'pex_seo_site', __( 'The address of that site changed. Create a new code there.', 'pex-seo' ), array( 'status' => 502 ) );
			}
			/* translators: %d: HTTP status code. */
			$error = new \WP_Error( 'pex_seo_site', sprintf( __( 'Something on that site blocked the connection (answer %d). It is usually a security plugin or the protection of the hosting company.', 'pex-seo' ), $code ), array( 'status' => 502 ) );
		}
		return $error;
	}

	/** @return true|\WP_Error */
	public static function add( string $code ) {
		$in = self::decode( $code );
		if ( is_wp_error( $in ) ) {
			return $in;
		}
		if ( rest_url( Rest::NS . self::ROUTE ) === $in['url'] ) {
			return new \WP_Error( 'pex_seo_code', __( 'This code is from this site, which is already on the panel.', 'pex-seo' ), array( 'status' => 400 ) );
		}
		$data = self::fetch( $in['url'], $in['id'], $in['secret'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$sites = self::saved()['sites'];
		// A new code for a site that is already here replaces the old one.
		$sites[ substr( md5( $in['url'] ), 0, 12 ) ] = array(
			'url'    => $in['url'],
			'host'   => $in['host'],
			'id'     => $in['id'],
			'secret' => Google::lock( $in['secret'] ),
			'tried'  => time(),
			'ok'     => time(),
			'error'  => '',
			'data'   => $data,
		);
		self::save( array( 'sites' => $sites ) );
		return true;
	}

	public static function remove( string $key ) {
		$sites = self::saved()['sites'];
		unset( $sites[ $key ] );
		self::save( array( 'sites' => $sites ) );
	}

	public static function refresh( string $key ) {
		$site = self::saved()['sites'][ $key ] ?? null;
		if ( ! $site ) {
			return;
		}
		$secret = Google::unlock( $site['secret'] );
		$data   = '' === $secret ? new \WP_Error( 'pex_seo_site', __( 'The security keys of this WordPress changed. Connect the site again with a new code.', 'pex-seo' ) ) : self::fetch( $site['url'], $site['id'], $secret );
		// Read again: another request may have saved a different site while this one waited.
		$sites = self::saved()['sites'];
		if ( ! isset( $sites[ $key ] ) ) {
			return;
		}
		$sites[ $key ]['tried'] = time();
		if ( is_wp_error( $data ) ) {
			$sites[ $key ]['error'] = $data->get_error_message();
		} else {
			$sites[ $key ] = array(
				'ok'    => time(),
				'error' => '',
				'data'  => $data,
			) + $sites[ $key ];
		}
		self::save( array( 'sites' => $sites ) );
	}

	/** Daily, a few sites at a time so that a slow one does not hold the rest. */
	public static function sync() {
		if ( ! self::is_panel() ) {
			return;
		}
		$old = array();
		foreach ( self::saved()['sites'] as $key => $site ) {
			if ( $site['tried'] < time() - 12 * HOUR_IN_SECONDS ) {
				$old[ $key ] = $site['tried'];
			}
		}
		asort( $old );
		if ( count( $old ) > self::BATCH ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::EVENT );
		}
		foreach ( array_slice( array_keys( $old ), 0, self::BATCH ) as $key ) {
			self::refresh( (string) $key );
		}
	}

	/** Every site for the panel, this one included. Never includes a secret. */
	public static function sites(): array {
		$out = array(
			array(
				'key'   => '',
				'host'  => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'ok'    => time(),
				'error' => '',
			) + self::clean( self::summary(), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
		);
		foreach ( self::saved()['sites'] as $key => $site ) {
			$out[] = array(
				'key'   => (string) $key,
				'host'  => $site['host'],
				'ok'    => $site['ok'],
				'error' => $site['error'],
			) + $site['data'];
		}
		return $out;
	}
}
