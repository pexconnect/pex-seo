<?php
/**
 * Monthly report by email, with the agency's brand, and alerts when something goes wrong.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Report {
	const STATE = 'pex_seo_report';
	const EVENT = 'pex_seo_daily';
	/** Search Console closes a month about three days after it ends. */
	const DAY = 4;

	public static function init() {
		add_action( self::EVENT, array( self::class, 'daily' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	public static function schedule() {
		$o      = Options::get( 'report' );
		$wanted = $o['enabled'] || $o['alerts'];
		$is     = wp_next_scheduled( self::EVENT );
		if ( $wanted && ! $is ) {
			$first = new \DateTimeImmutable( 'tomorrow 08:00', wp_timezone() );
			wp_schedule_event( $first->getTimestamp(), 'daily', self::EVENT );
		} elseif ( ! $wanted && $is ) {
			wp_unschedule_hook( self::EVENT );
		}
	}

	private static function saved(): array {
		return (array) get_option( self::STATE, array() ) + array(
			'last'    => '',
			'sent'    => 0,
			'error'   => '',
			'alerts'  => array(),
			'missing' => null,
		);
	}

	private static function save( array $in ) {
		update_option( self::STATE, $in + self::saved(), false );
	}

	private static function previous_month(): string {
		return current_datetime()->modify( 'first day of last month' )->format( 'Y-m' );
	}

	/** Turning the report on never sends the current one by surprise: the first goes out on the next date. */
	public static function turned_on() {
		self::save( array( 'last' => (int) current_datetime()->format( 'j' ) >= self::DAY ? self::previous_month() : '' ) );
	}

	/** @return string[] */
	private static function addresses( string $list ): array {
		return array_values( array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', $list ) ) ) );
	}

	public static function state(): array {
		$s    = self::saved();
		$now  = current_datetime();
		$next = $now->modify( 'first day of this month' )->setTime( 8, 0 )->modify( '+' . ( self::DAY - 1 ) . ' days' );
		if ( self::previous_month() === $s['last'] ) {
			$next = $now->modify( 'first day of next month' )->setTime( 8, 0 )->modify( '+' . ( self::DAY - 1 ) . ' days' );
		} elseif ( $next < $now ) {
			$next = $now->modify( '+1 day' );
		}
		return array(
			'sent'   => $s['sent'],
			'error'  => $s['error'],
			'next'   => $next->format( 'Y-m-d' ),
			'google' => Google::ready(),
			'me'     => wp_get_current_user()->user_email,
		);
	}

	public static function daily() {
		$o = Options::get( 'report' );
		if ( $o['enabled'] && (int) current_datetime()->format( 'j' ) >= self::DAY ) {
			$month = self::previous_month();
			$to    = self::addresses( $o['to'] );
			if ( self::saved()['last'] !== $month && $to ) {
				// Marked before sending: a slow server must not send it twice.
				self::save( array( 'last' => $month ) );
				$sent = self::send( $to, $month );
				self::save( $sent ? array( 'sent' => time(), 'error' => '' ) : array( 'error' => __( 'The site could not send the email. Check how this site sends email.', 'pex-seo' ) ) );
			}
		}
		if ( $o['alerts'] ) {
			self::alerts();
		}
	}

	public static function send( array $to, string $month ): bool {
		$switched = switch_to_locale( get_locale() );
		$data     = self::data( $month );
		$html     = self::html( $data );
		if ( $switched ) {
			restore_previous_locale();
		}
		$done = true;
		// One email each, so that the recipients do not see one another.
		foreach ( $to as $address ) {
			$done = self::mail( $address, $data['subject'], $html ) && $done;
		}
		return $done;
	}

	private static function mail( string $to, string $subject, string $html ): bool {
		$brand = self::brand();
		$name  = static function () use ( $brand ) {
			return $brand;
		};
		add_filter( 'wp_mail_from_name', $name, 99 );
		$sent = wp_mail( $to, $subject, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
		remove_filter( 'wp_mail_from_name', $name, 99 );
		return $sent;
	}

	private static function brand(): string {
		$o = Options::get( 'report' );
		return '' !== $o['brand'] ? $o['brand'] : get_bloginfo( 'name' );
	}

	/** Everything the monthly email says. */
	public static function data( string $month ): array {
		$month  = preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ? $month : self::previous_month();
		$start  = new \DateTimeImmutable( $month . '-01', wp_timezone() );
		$end    = $start->modify( 'last day of this month' );
		$before = $start->modify( 'first day of previous month' );
		/* translators: month and year, as a PHP date format. */
		$name   = wp_date( __( 'F Y', 'pex-seo' ), $start->getTimestamp() );
		$report = Audit::report();
		$old    = null;
		$now    = null;
		foreach ( (array) get_option( 'pex_seo_history', array() ) as $day => $score ) {
			if ( $day < $start->format( 'Y-m-d' ) ) {
				$old = (int) $score;
			}
			if ( $day <= $end->format( 'Y-m-d' ) ) {
				$now = (int) $score;
			}
		}
		$count = static function ( string $field, array $not = array() ) use ( $start, $end ) {
			$query = new \WP_Query(
				array(
					'post_type'      => array_keys( Options::post_types() ),
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'date_query'     => array_merge(
						array(
							array(
								'column'    => $field,
								'after'     => $start->format( 'Y-m-d' ),
								'before'    => $end->format( 'Y-m-d' ) . ' 23:59:59',
								'inclusive' => true,
							),
						),
						$not
					),
				)
			);
			return (int) $query->found_posts;
		};
		return array(
			/* translators: 1: site name, 2: month. */
			'subject'  => sprintf( __( '%1$s in Google: %2$s', 'pex-seo' ), get_bloginfo( 'name' ), $name ),
			'month'    => $name,
			'google'   => Google::ready() ? Google::period( $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ), $before->format( 'Y-m-d' ), $before->modify( 'last day of this month' )->format( 'Y-m-d' ) ) : null,
			'score'    => $now ?? ( $report['audited'] ? $report['score'] : null ),
			'was'      => $old,
			'new'      => $count( 'post_date' ),
			'updated'  => $count( 'post_modified', array( array( 'column' => 'post_date', 'before' => $start->format( 'Y-m-d' ) ) ) ),
			'steps'    => Options::get( 'report' )['steps'] ? array_slice( $report['issues'], 0, 3 ) : array(),
		);
	}

	/** The email in the language of the site, not in the one the person uses in the admin. */
	public static function preview(): array {
		$switched = switch_to_locale( get_locale() );
		$data     = self::data( '' );
		$out      = array(
			'subject' => $data['subject'],
			'html'    => self::html( $data ),
		);
		if ( $switched ) {
			restore_previous_locale();
		}
		return $out;
	}

	private static function change( float $now, float $was, bool $places = false ): string {
		if ( ! $was || ! $now ) {
			return '';
		}
		$diff = $places ? round( $was - $now, 1 ) : round( 100 * ( $now - $was ) / $was );
		if ( ! $diff ) {
			return '<span style="color:#4c6468">' . esc_html__( 'no change', 'pex-seo' ) . '</span>';
		}
		return '<span style="color:' . ( $diff > 0 ? '#17805f' : '#c2151e' ) . '">' . ( $diff > 0 ? '&#9650; ' : '&#9660; ' ) . esc_html( number_format_i18n( abs( $diff ), $places ? 1 : 0 ) . ( $places ? '' : '%' ) ) . '</span>';
	}

	/** Dark or white text, whichever reads better on the brand colour. */
	private static function ink( string $color ): string {
		$c = array_map( 'hexdec', str_split( ltrim( $color, '#' ), 2 ) );
		return ( 0.299 * $c[0] + 0.587 * $c[1] + 0.114 * $c[2] ) > 150 ? '#10292e' : '#ffffff';
	}

	/** Email programs need tables and inline styles. */
	private static function wrap( string $title, string $body ): string {
		$o     = Options::get( 'report' );
		$color = $o['color'];
		$ink   = self::ink( $color );
		$head  = $o['logo'] ? '<img src="' . esc_url( $o['logo'] ) . '" alt="' . esc_attr( self::brand() ) . '" height="40" style="display:block;height:40px;width:auto;border:0">' : '<span style="font-size:18px;font-weight:700;color:' . $ink . '">' . esc_html( self::brand() ) . '</span>';
		return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head><body style="margin:0;background:#edf2f1">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#edf2f1;font-family:Arial,Helvetica,sans-serif;color:#10292e;font-size:15px;line-height:1.5"><tr><td align="center" style="padding:24px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff"><tr><td style="background:' . esc_attr( $color ) . ';padding:28px 32px">' . $head
			. '<h1 style="margin:22px 0 0;font-size:26px;line-height:1.2;color:' . $ink . '">' . esc_html( $title ) . '</h1></td></tr><tr><td style="padding:28px 32px">' . $body . '</td></tr></table>'
			. '<p style="margin:16px 0 0;font-size:12px;color:#4c6468">' . esc_html( self::brand() ) . ' · <a href="' . esc_url( home_url( '/' ) ) . '" style="color:#4c6468">' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a></p></td></tr></table></body></html>';
	}

	private static function heading( string $text ): string {
		return '<h2 style="margin:30px 0 8px;font-size:18px;color:#10292e">' . esc_html( $text ) . '</h2>';
	}

	private static function table( array $head, array $rows ): string {
		$out = '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px"><tr>';
		foreach ( $head as $i => $cell ) {
			$out .= '<th align="' . ( $i ? 'right' : 'left' ) . '" style="padding:6px 0 6px ' . ( $i ? 12 : 0 ) . 'px;border-bottom:1px solid #d3dedc;color:#4c6468;font-weight:600">' . esc_html( $cell ) . '</th>';
		}
		$out .= '</tr>';
		foreach ( $rows as $row ) {
			$out .= '<tr>';
			foreach ( $row as $i => $cell ) {
				$out .= '<td align="' . ( $i ? 'right' : 'left' ) . '" style="padding:8px 0 8px ' . ( $i ? 12 : 0 ) . 'px;border-bottom:1px solid #d3dedc">' . $cell . '</td>'; // Cells arrive escaped.
			}
			$out .= '</tr>';
		}
		return $out . '</table>';
	}

	public static function html( array $d ): string {
		$o    = Options::get( 'report' );
		$body = '' !== $o['intro'] ? '<p style="margin:0 0 20px">' . nl2br( esc_html( $o['intro'] ) ) . '</p>' : '';
		$tile = static function ( string $label, string $value, string $change ) {
			return '<td width="33%" valign="top" style="padding:0 8px 0 0"><div style="font-size:13px;color:#4c6468">' . esc_html( $label ) . '</div><div style="font-size:28px;font-weight:700;line-height:1.3">' . esc_html( $value ) . '</div><div style="font-size:13px;font-weight:600">' . $change . '</div></td>';
		};
		$g    = $d['google'];
		if ( $g ) {
			$body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
				. $tile( __( 'Visits from Google', 'pex-seo' ), number_format_i18n( $g['now']['clicks'] ), self::change( $g['now']['clicks'], $g['before']['clicks'] ) )
				. $tile( __( 'Times seen in Google', 'pex-seo' ), number_format_i18n( $g['now']['impressions'] ), self::change( $g['now']['impressions'], $g['before']['impressions'] ) )
				. $tile( __( 'Average position', 'pex-seo' ), $g['now']['impressions'] ? number_format_i18n( $g['now']['position'], 1 ) : '·', self::change( $g['now']['position'], $g['before']['position'], true ) )
				. '</tr></table><p style="margin:10px 0 0;font-size:13px;color:#4c6468">' . esc_html__( 'Compared with the month before.', 'pex-seo' ) . '</p>';
			if ( $g['queries'] ) {
				$rows = array();
				foreach ( $g['queries'] as $row ) {
					$rows[] = array( esc_html( $row['query'] ), esc_html( number_format_i18n( $row['clicks'] ) ), esc_html( number_format_i18n( $row['position'], 1 ) ) );
				}
				$body .= self::heading( __( 'What people searched for', 'pex-seo' ) ) . self::table( array( __( 'Search', 'pex-seo' ), __( 'Visits', 'pex-seo' ), __( 'Average position', 'pex-seo' ) ), $rows );
			}
			if ( $g['pages'] ) {
				$rows = array();
				foreach ( $g['pages'] as $row ) {
					$rows[] = array( '<a href="' . esc_url( $row['url'] ) . '" style="color:#0f4c57">' . esc_html( $row['title'] ) . '</a>', esc_html( number_format_i18n( $row['clicks'] ) ) );
				}
				$body .= self::heading( __( 'Pages with the most visits', 'pex-seo' ) ) . self::table( array( __( 'Page', 'pex-seo' ), __( 'Visits', 'pex-seo' ) ), $rows );
			}
		}
		$work = array();
		if ( $d['new'] ) {
			/* translators: %d: number of pages. */
			$work[] = sprintf( _n( '%d new page', '%d new pages', $d['new'], 'pex-seo' ), $d['new'] );
		}
		if ( $d['updated'] ) {
			/* translators: %d: number of pages. */
			$work[] = sprintf( _n( '%d page updated', '%d pages updated', $d['updated'], 'pex-seo' ), $d['updated'] );
		}
		if ( null !== $d['score'] ) {
			/* translators: %d: score. */
			$line = sprintf( __( 'Quality of the site: %d out of 100', 'pex-seo' ), $d['score'] );
			if ( null !== $d['was'] && $d['was'] !== $d['score'] ) {
				/* translators: %d: score. */
				$line .= ', ' . sprintf( __( 'was %d', 'pex-seo' ), $d['was'] );
			}
			$work[] = $line;
		}
		if ( $work ) {
			$body .= self::heading( __( 'The site this month', 'pex-seo' ) ) . '<ul style="margin:0;padding:0 0 0 20px"><li style="margin:0 0 6px">' . implode( '</li><li style="margin:0 0 6px">', array_map( 'esc_html', $work ) ) . '</li></ul>';
		}
		if ( $d['steps'] ) {
			$body .= self::heading( __( 'What comes next', 'pex-seo' ) ) . '<ul style="margin:0;padding:0 0 0 20px">';
			foreach ( $d['steps'] as $step ) {
				/* translators: %d: number of pages. */
				$body .= '<li style="margin:0 0 6px">' . esc_html( $step['label'] . ': ' . sprintf( _n( '%d page', '%d pages', $step['count'], 'pex-seo' ), $step['count'] ) ) . '</li>';
			}
			$body .= '</ul>';
		}
		return self::wrap( $d['subject'], $body );
	}

	// Alerts.

	/** @return array[] Alerts that apply now: kind, text and list. */
	private static function problems(): array {
		$out = array();
		if ( ! get_option( 'blog_public' ) ) {
			$out['hidden'] = array( __( 'The site is asking search engines not to show it. Check Settings, Reading.', 'pex-seo' ), array() );
		}
		$google = Google::state();
		if ( $google['connected'] && $google['error'] ) {
			/* translators: %s: error message. */
			$out['google'] = array( sprintf( __( 'The connection to Search Console stopped working: %s', 'pex-seo' ), $google['error'] ), array() );
		}
		$data = $google['data'];
		if ( $data && $data['synced'] > time() - 3 * DAY_IN_SECONDS ) {
			$clicks = array_map(
				static function ( $day ) {
					return $day['now']['clicks'];
				},
				$data['series']
			);
			$week   = array_sum( array_slice( $clicks, -7 ) );
			$usual  = array_sum( array_slice( $clicks, 0, 21 ) ) / 3;
			if ( $usual >= 20 && $week <= 0.7 * $usual ) {
				$pages = array();
				foreach ( array_slice( $data['losing'], 0, 5 ) as $row ) {
					$pages[] = $row['title'] ? $row['title'] : $row['path'];
				}
				/* translators: 1: number of visits, 2: number of visits. */
				$out['clicks'] = array( sprintf( __( 'Visits from Google fell: %1$s in the last 7 days, when a usual week has %2$s.', 'pex-seo' ), number_format_i18n( $week ), number_format_i18n( round( $usual ) ) ), $pages );
			}
		}
		return $out;
	}

	public static function alerts() {
		$s    = self::saved();
		$o    = Options::get( 'report' );
		$to   = self::addresses( $o['alert_to'] );
		$send = array();
		$sent = $s['alerts'];
		$all  = self::problems();
		// The same warning waits two weeks, unless the problem went away and came back.
		$sent = array_intersect_key( $sent, $all );
		foreach ( $all as $kind => $alert ) {
			if ( ( $sent[ $kind ] ?? 0 ) < time() - 14 * DAY_IN_SECONDS ) {
				$send[]        = $alert;
				$sent[ $kind ] = time();
			}
		}
		// Missing pages: only addresses that gained visits since yesterday, each one once.
		$hits = array();
		$new  = array();
		foreach ( Redirects::not_found() as $row ) {
			$known = $s['missing'][ $row['hash'] ] ?? 0;
			if ( is_array( $s['missing'] ) && $known >= 0 && $row['hits'] - $known >= 5 ) {
				$new[]                = $row['path'];
				$hits[ $row['hash'] ] = -1;
			} else {
				$hits[ $row['hash'] ] = $known < 0 ? -1 : (int) $row['hits'];
			}
		}
		if ( $new ) {
			$send[] = array( __( 'People are landing on addresses that do not exist (error 404). Create a redirect for them.', 'pex-seo' ), array_slice( $new, 0, 10 ) );
		}
		if ( $send && $to ) {
			$body = '';
			foreach ( $send as $alert ) {
				$body .= '<p style="margin:0 0 8px;font-weight:600">' . esc_html( $alert[0] ) . '</p>';
				if ( $alert[1] ) {
					$body .= '<ul style="margin:0;padding:0 0 0 20px"><li>' . implode( '</li><li>', array_map( 'esc_html', $alert[1] ) ) . '</li></ul>';
				}
				$body .= '<div style="height:20px"></div>';
			}
			$body .= '<p style="margin:0"><a href="' . esc_url( admin_url( 'admin.php?page=pex-seo' ) ) . '" style="color:#0f4c57">' . esc_html__( 'Open PEX SEO', 'pex-seo' ) . '</a></p>';
			/* translators: %s: site name. */
			$title = sprintf( __( '%s needs your attention', 'pex-seo' ), get_bloginfo( 'name' ) );
			foreach ( $to as $address ) {
				if ( ! self::mail( $address, $title, self::wrap( $title, $body ) ) ) {
					return; // Nothing is marked as sent, so it is tried again tomorrow.
				}
			}
		}
		self::save(
			array(
				'alerts'  => $sent,
				'missing' => $hits,
			)
		);
	}
}
