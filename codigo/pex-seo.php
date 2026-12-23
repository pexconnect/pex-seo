<?php
/**
 * Plugin Name:       PEX SEO
 * Description:       Titles, descriptions, schema, sitemaps, redirects, site audit and AI assistance in one light plugin. Imports from Rank Math and Yoast.
 * Version:           0.7.0
 * Requires at least: 6.8
 * Requires PHP:      7.4
 * Author:            Portugal Explorer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pex-seo
 * Domain Path:       /languages
 * Update URI:        https://github.com/pexconnect/pex-seo
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.7.0';
define( 'PEX_SEO_FILE', __FILE__ );
define( 'PEX_SEO_DIR', plugin_dir_path( __FILE__ ) );
define( 'PEX_SEO_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		$file = PEX_SEO_DIR . 'includes/class-' . strtolower( substr( $class_name, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

/**
 * Name of another active SEO plugin, or an empty string.
 *
 * While one is active, PEX SEO prints nothing on the public site, so tags are never duplicated.
 */
function conflicting_plugin(): string {
	$known = array(
		'RANK_MATH_VERSION'         => 'Rank Math',
		'WPSEO_VERSION'             => 'Yoast SEO',
		'AIOSEO_VERSION'            => 'All in One SEO',
		'SEOPRESS_VERSION'          => 'SEOPress',
		'THE_SEO_FRAMEWORK_VERSION' => 'The SEO Framework',
		'SLIM_SEO_VER'              => 'Slim SEO',
	);
	foreach ( $known as $constant => $name ) {
		if ( defined( $constant ) ) {
			return $name;
		}
	}
	return '';
}

register_activation_hook( __FILE__, array( Install::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Install::class, 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		Install::maybe_upgrade();
		Meta::init();
		Audit::init();
		Google::init();
		Report::init();
		Sites::init();
		if ( class_exists( Updates::class ) ) {
			Updates::init();
		}
		Rest::init();
		Abilities::init();
		if ( is_admin() ) {
			Admin::init();
		}
		if ( '' === conflicting_plugin() ) {
			Frontend::init();
			Archives::init();
			Images::init();
			Products::init();
			Llms::init();
			Sitemap::init();
			Redirects::init();
			Indexnow::init();
		}
	},
	20
);
