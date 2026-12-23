<?php
/**
 * Admin screens: settings page, editor panel, classic meta box and term fields.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Admin {
	const PAGE = 'pex-seo';

	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor' ) );
		add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
		add_action( 'save_post', array( self::class, 'save_meta_box' ) );
		add_action( 'wp_loaded', array( self::class, 'terms' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PEX_SEO_FILE ), array( self::class, 'action_link' ) );
	}

	public static function action_link( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Open', 'pex-seo' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_menu_page(
			'PEX SEO',
			'PEX SEO',
			'manage_options',
			self::PAGE,
			static function () {
				echo '<div class="wrap pex-wrap"><h1 class="screen-reader-text">PEX SEO</h1><hr class="wp-header-end"><div id="pex-seo-app"></div></div>';
			},
			'dashicons-chart-area',
			58
		);
	}

	/** Only on the plugins screen: explains why nothing shows on the public site yet. */
	public static function notice() {
		$other = conflicting_plugin();
		if ( $other && 'plugins' === get_current_screen()->id && current_user_can( 'manage_options' ) ) {
			/* translators: %s: name of the other SEO plugin. */
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( sprintf( __( 'PEX SEO is in safe mode while %s is active: it changes nothing on the public site. Import your data, then deactivate the other plugin.', 'pex-seo' ), $other ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE . '#import' ) ) . '">' . esc_html__( 'Import', 'pex-seo' ) . '</a></p></div>';
		}
	}

	private static function enqueue( string $name, array $deps ) {
		$ver = VERSION . '.' . filemtime( PEX_SEO_DIR . 'assets/' . $name . '.js' );
		wp_enqueue_script( 'pex-seo-' . $name, PEX_SEO_URL . 'assets/' . $name . '.js', array_merge( array( 'wp-element', 'wp-components', 'wp-api-fetch' ), $deps ), $ver, true );
		wp_enqueue_style( 'pex-seo', PEX_SEO_URL . 'assets/admin.css', array( 'wp-components' ), VERSION . '.' . filemtime( PEX_SEO_DIR . 'assets/admin.css' ) );
	}

	private static function panel() {
		self::enqueue( 'panel', array() );
		wp_localize_script(
			'pex-seo-panel',
			'pexSeo',
			array(
				'ai'         => Ai::available(),
				'connectors' => current_user_can( 'manage_options' ) && file_exists( ABSPATH . 'wp-admin/options-connectors.php' ) ? admin_url( 'options-connectors.php' ) : '',
				'conflict'   => conflicting_plugin(),
				'icon'       => (string) get_site_icon_url( 32 ),
				'site'       => get_bloginfo( 'name' ),
				'i18n'       => I18n::strings(),
			)
		);
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE === $hook ) {
			self::panel();
			self::enqueue( 'admin', array( 'pex-seo-panel' ) );
			wp_localize_script(
				'pex-seo-admin',
				'pexSeoAdmin',
				array(
					'types'         => Options::post_types(),
					'taxonomies'    => Options::taxonomies(),
					'businessTypes' => Options::BUSINESS_TYPES,
					'version'       => VERSION,
					'network'       => Sites::is_panel(),
					'sitemap'       => home_url( '/wp-sitemap.xml' ),
					'issues'        => array_map(
						static function ( $label ) {
							return $label[1];
						},
						Audit::labels()
					),
				)
			);
		} elseif ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && ! get_current_screen()->is_block_editor() && isset( Options::post_types()[ get_current_screen()->post_type ] ) ) {
			self::panel();
			self::enqueue( 'classic', array( 'pex-seo-panel' ) );
		}
	}

	public static function editor() {
		$screen = get_current_screen();
		if ( $screen && 'post' === $screen->base && isset( Options::post_types()[ $screen->post_type ] ) ) {
			self::panel();
			self::enqueue( 'editor', array( 'pex-seo-panel', 'wp-plugins', 'wp-editor', 'wp-data' ) );
		}
	}

	public static function meta_box() {
		add_meta_box(
			'pex-seo',
			'PEX SEO',
			static function ( $post ) {
				wp_nonce_field( 'pex_seo_box', 'pex_seo_nonce' );
				echo '<input type="hidden" id="pex-seo-value" name="pex_seo_value" value="' . esc_attr( (string) wp_json_encode( Meta::get( 'post', $post->ID ) ) ) . '"><div id="pex-seo-box" data-id="' . (int) $post->ID . '"></div>';
			},
			array_keys( Options::post_types() ),
			'normal',
			'high',
			array( '__back_compat_meta_box' => true )
		);
	}

	public static function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['pex_seo_nonce'], $_POST['pex_seo_value'], $_POST['post_ID'] )
			|| (int) $_POST['post_ID'] !== $post_id
			|| ! wp_verify_nonce( sanitize_key( $_POST['pex_seo_nonce'] ), 'pex_seo_box' )
			|| ! current_user_can( 'edit_post', $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE )
		) {
			return;
		}
		$value = json_decode( wp_unslash( $_POST['pex_seo_value'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- every field is sanitised in Meta::set().
		if ( is_array( $value ) ) {
			Meta::set( 'post', $post_id, $value );
		}
	}

	public static function terms() {
		foreach ( array_keys( Options::taxonomies() ) as $tax ) {
			add_action( $tax . '_edit_form_fields', array( self::class, 'term_fields' ), 20 );
			add_action( 'edited_' . $tax, array( self::class, 'save_term' ) );
		}
	}

	public static function term_fields( $term ) {
		$meta   = Meta::get( 'term', $term->term_id );
		$fields = array(
			'title'       => __( 'SEO title', 'pex-seo' ),
			'description' => __( 'SEO description', 'pex-seo' ),
			'canonical'   => __( 'Canonical address', 'pex-seo' ),
			'og_image'    => __( 'Image for social networks (address)', 'pex-seo' ),
		);
		wp_nonce_field( 'pex_seo_term', 'pex_seo_nonce' );
		foreach ( $fields as $name => $label ) {
			$id = 'pex-seo-' . $name;
			echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
			if ( 'description' === $name ) {
				echo '<textarea rows="3" id="' . esc_attr( $id ) . '" name="pex_seo_term[' . esc_attr( $name ) . ']">' . esc_textarea( $meta[ $name ] ) . '</textarea>';
			} else {
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="pex_seo_term[' . esc_attr( $name ) . ']" value="' . esc_attr( $meta[ $name ] ) . '">';
			}
			echo '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Search engines', 'pex-seo' ) . '</th><td><label><input type="checkbox" name="pex_seo_term[noindex]" value="1" ' . checked( $meta['noindex'], true, false ) . '> ' . esc_html__( 'Hide from search engines', 'pex-seo' ) . '</label></td></tr>';
	}

	public static function save_term( $term_id ) {
		if ( ! isset( $_POST['pex_seo_nonce'], $_POST['pex_seo_term'] ) || ! wp_verify_nonce( sanitize_key( $_POST['pex_seo_nonce'] ), 'pex_seo_term' ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		$in = (array) wp_unslash( $_POST['pex_seo_term'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitised in Meta::set().
		Meta::set( 'term', $term_id, $in + array( 'noindex' => '' ) );
	}
}
