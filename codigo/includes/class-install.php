<?php
/**
 * Database tables.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Install {
	const DB = '3';

	public static function activate() {
		self::tables();
		if ( ! get_option( 'pex_seo' ) ) {
			add_option( 'pex_seo', array() );
		}
	}

	public static function deactivate() {
		wp_unschedule_hook( 'pex_seo_indexnow' );
		wp_unschedule_hook( 'pex_seo_google_sync' );
		wp_unschedule_hook( Report::EVENT );
		wp_unschedule_hook( Sites::EVENT );
	}

	public static function maybe_upgrade() {
		$from = get_option( 'pex_seo_db' );
		if ( self::DB !== $from ) {
			if ( '1' === $from ) {
				// Version 0.1.1 copied the opening hours that Rank Math fills in by itself.
				$saved = (array) get_option( 'pex_seo', array() );
				if ( 'Mo,Tu,We,Th,Fr,Sa,Su 09:00-17:00' === ( $saved['business']['hours'] ?? '' ) ) {
					$saved['business']['hours'] = '';
				}
				// It also left out these choices made in Rank Math.
				$titles  = (array) get_option( 'rank-math-options-titles', array() );
				$general = (array) get_option( 'rank-math-options-general', array() );
				if ( $saved && 'on' === ( $titles['disable_author_archives'] ?? '' ) ) {
					$saved += array( 'author_redirect' => true );
				}
				if ( $saved && ! empty( $general['google_verify'] ) && empty( $saved['google_verify'] ) ) {
					$saved['google_verify'] = sanitize_text_field( $general['google_verify'] );
				}
				if ( $saved ) {
					update_option( 'pex_seo', $saved );
				}
			}
			self::tables();
		}
	}

	private static function tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'pex_seo_';
		dbDelta(
			"CREATE TABLE {$p}redirects (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  hash char(32) NOT NULL,
  source text NOT NULL,
  target text NOT NULL,
  code smallint(5) unsigned NOT NULL DEFAULT 301,
  is_regex tinyint(1) NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY hash (hash)
) $c;
CREATE TABLE {$p}404 (
  hash char(32) NOT NULL,
  path text NOT NULL,
  referrer text NOT NULL,
  hits bigint(20) unsigned NOT NULL DEFAULT 1,
  last_hit datetime NOT NULL,
  PRIMARY KEY  (hash),
  KEY last_hit (last_hit)
) $c;
CREATE TABLE {$p}index (
  post_id bigint(20) unsigned NOT NULL,
  score tinyint(3) unsigned NOT NULL DEFAULT 0,
  title_hash char(32) NOT NULL DEFAULT '',
  desc_hash char(32) NOT NULL DEFAULT '',
  issues text NOT NULL,
  noindex tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id),
  KEY title_hash (title_hash),
  KEY desc_hash (desc_hash)
) $c;
CREATE TABLE {$p}links (
  source_id bigint(20) unsigned NOT NULL,
  target_id bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (source_id,target_id),
  KEY target_id (target_id)
) $c;"
		);
		update_option( 'pex_seo_db', self::DB );
	}
}
