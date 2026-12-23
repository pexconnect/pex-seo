<?php
/**
 * REST routes used by the admin screens.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Rest {
	const NS = 'pex-seo/v1';

	public static function init() {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes() {
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};
		$post  = static function ( $r ) {
			return current_user_can( 'edit_post', (int) $r['id'] );
		};
		$add   = static function ( string $route, string $method, callable $run, callable $can, array $args = array() ) {
			register_rest_route(
				self::NS,
				$route,
				array(
					'methods'             => $method,
					'callback'            => $run,
					'permission_callback' => $can,
					'args'                => $args,
				)
			);
		};

		$add( '/report', 'GET', array( Audit::class, 'report' ), $admin );
		$add(
			'/graph',
			'GET',
			static function () {
				return Audit::graph();
			},
			$admin
		);
		$add( '/post/(?P<id>\d+)', 'GET', array( self::class, 'get_post' ), $post );
		$add( '/audit', 'GET', array( Audit::class, 'status' ), $admin );
		$add(
			'/audit',
			'POST',
			static function ( $r ) {
				return Audit::batch( (int) $r['after'] );
			},
			$admin
		);
		$add( '/settings', 'GET', array( Options::class, 'all' ), $admin );
		$add(
			'/settings',
			'POST',
			static function ( $r ) {
				return Options::update( (array) $r->get_json_params() );
			},
			$admin
		);
		$add( '/pages', 'GET', array( self::class, 'pages' ), $admin );
		$add( '/post/(?P<id>\d+)', 'POST', array( self::class, 'save_post' ), $post );
		$add( '/post/(?P<id>\d+)/analysis', 'POST', array( self::class, 'analysis' ), $post );
		$add(
			'/post/(?P<id>\d+)/ai',
			'POST',
			static function ( $r ) {
				$content = $r['content'];
				return Ai::suggest( get_post( (int) $r['id'] ), sanitize_text_field( (string) $r['keyword'] ), is_string( $content ) ? $content : null );
			},
			$post
		);

		$redirects = static function () {
			return array(
				'redirects' => Redirects::all(),
				'missing'   => Redirects::not_found(),
			);
		};
		$add( '/redirects', 'GET', $redirects, $admin );
		$add(
			'/redirects',
			'POST',
			static function ( $r ) use ( $redirects ) {
				$saved = Redirects::save( (string) $r['source'], (string) $r['target'], (int) $r['code'], (bool) $r['regex'] );
				return is_wp_error( $saved ) ? $saved : $redirects();
			},
			$admin
		);
		$add(
			'/redirects/active',
			'POST',
			static function ( $r ) use ( $redirects ) {
				Redirects::activate( (array) $r['ids'], (bool) $r['active'] );
				return $redirects();
			},
			$admin
		);
		$add(
			'/redirects/import',
			'POST',
			static function ( $r ) use ( $redirects ) {
				$rows = Redirects::import( (string) $r['text'], ! $r['off'], (bool) $r['dry'] );
				return array( 'rows' => $rows ) + $redirects();
			},
			$admin
		);
		$add(
			'/redirects/(?P<id>\d+)',
			'DELETE',
			static function ( $r ) use ( $redirects ) {
				Redirects::delete( (int) $r['id'] );
				return $redirects();
			},
			$admin
		);
		$add(
			'/missing',
			'DELETE',
			static function () use ( $redirects ) {
				Redirects::clear_404();
				return $redirects();
			},
			$admin
		);
		$add(
			'/products',
			'GET',
			static function ( $r ) {
				return Products::screen( (string) $r['type'] );
			},
			$admin
		);
		$add(
			'/products/availability',
			'POST',
			static function ( $r ) {
				return Products::set_availability( (array) $r['ids'], (string) $r['availability'] );
			},
			$admin
		);
		$add( '/google', 'GET', array( Google::class, 'state' ), $admin );
		$google = static function ( $done = true ) {
			return is_wp_error( $done ) ? $done : Google::state();
		};
		$add(
			'/google',
			'POST',
			static function ( $r ) use ( $google ) {
				Google::set_client( (string) $r['clientId'], (string) $r['secret'] );
				return $google();
			},
			$admin
		);
		$add(
			'/google',
			'DELETE',
			static function () use ( $google ) {
				Google::disconnect();
				return $google();
			},
			$admin
		);
		$add( '/google/properties', 'GET', array( Google::class, 'properties' ), $admin );
		$add(
			'/google/property',
			'POST',
			static function ( $r ) use ( $google ) {
				return $google( Google::set_property( (string) $r['property'] ) );
			},
			$admin
		);
		$add(
			'/google/sync',
			'POST',
			static function () use ( $google ) {
				return $google( Google::sync() );
			},
			$admin
		);
		$add(
			'/post/(?P<id>\d+)/inspect',
			'POST',
			static function ( $r ) {
				return Google::inspect( (int) $r['id'] );
			},
			$admin
		);
		$add(
			'/google/advice',
			'POST',
			static function ( $r ) {
				$out = array();
				foreach ( array_slice( (array) $r['rows'], 0, 10 ) as $row ) {
					$post  = get_post( (int) ( $row['id'] ?? 0 ) );
					$out[] = $post && isset( Options::post_types()[ $post->post_type ] ) ? Advice::for_query( $post, sanitize_text_field( (string) ( $row['query'] ?? '' ) ) ) : array();
				}
				return $out;
			},
			$admin
		);
		$add( '/reports', 'GET', array( Report::class, 'state' ), $admin );
		$add(
			'/reports/preview',
			'GET',
			array( Report::class, 'preview' ),
			$admin
		);
		$add(
			'/reports/test',
			'POST',
			static function () {
				$me = wp_get_current_user()->user_email;
				return Report::send( array( $me ), '' ) ? array( 'to' => $me ) : new \WP_Error( 'pex_seo_mail', __( 'The site could not send the email. Check how this site sends email.', 'pex-seo' ), array( 'status' => 502 ) );
			},
			$admin
		);
		// The only route for another site: each request must carry a valid signature.
		$add( Sites::ROUTE, 'GET', array( Sites::class, 'answer' ), array( Sites::class, 'allowed' ) );
		$add( '/network', 'GET', array( Sites::class, 'state' ), $admin );
		$add(
			'/network',
			'POST',
			static function ( $r ) {
				Sites::set_panel( (bool) $r['panel'] );
				return Sites::state();
			},
			$admin
		);
		$add(
			'/network/code',
			'POST',
			static function () {
				return array( 'code' => Sites::create_code() ) + Sites::state();
			},
			$admin
		);
		$add(
			'/network/code',
			'DELETE',
			static function () {
				Sites::revoke();
				return Sites::state();
			},
			$admin
		);
		$add( '/network/sites', 'GET', array( Sites::class, 'sites' ), $admin );
		$add(
			'/network/sites',
			'POST',
			static function ( $r ) {
				$done = Sites::add( is_string( $r['code'] ) ? $r['code'] : '' );
				return is_wp_error( $done ) ? $done : Sites::sites();
			},
			$admin
		);
		$add(
			'/network/sites/(?P<key>[0-9a-f]{12})',
			'POST',
			static function ( $r ) {
				Sites::refresh( $r['key'] );
				return Sites::sites();
			},
			$admin
		);
		$add(
			'/network/sites/(?P<key>[0-9a-f]{12})',
			'DELETE',
			static function ( $r ) {
				Sites::remove( $r['key'] );
				return Sites::sites();
			},
			$admin
		);
		$media = static function ( $r ) {
			return 'attachment' === get_post_type( (int) $r['id'] ) && current_user_can( 'edit_post', (int) $r['id'] );
		};
		$add(
			'/images',
			'GET',
			static function ( $r ) {
				return Images::missing( (int) $r['page'] );
			},
			$admin
		);
		$add(
			'/images/(?P<id>\d+)',
			'POST',
			static function ( $r ) {
				update_post_meta( (int) $r['id'], '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $r['alt'] ) ) );
				return array( 'saved' => true );
			},
			$media
		);
		$add(
			'/images/(?P<id>\d+)/ai',
			'POST',
			static function ( $r ) {
				$alt = Ai::describe_image( (int) $r['id'] );
				return is_wp_error( $alt ) ? $alt : array( 'alt' => $alt );
			},
			$media
		);
		$add( '/import', 'GET', array( Importer::class, 'sources' ), $admin );
		$add(
			'/import',
			'POST',
			static function ( $r ) {
				return Importer::run( $r['from'], (bool) $r['dry'] );
			},
			$admin,
			array(
				'from' => array(
					'required' => true,
					'type'     => 'string',
					'enum'     => array( 'rankmath', 'yoast' ),
				),
				'dry'  => array(
					'type'    => 'boolean',
					'default' => true,
				),
			)
		);
	}

	private static function row( \WP_Post $post ): array {
		$meta   = Meta::get( 'post', $post->ID );
		$result = Analyzer::for_post( $post, $meta );
		return array(
			'id'       => $post->ID,
			'name'     => Template::plain( $post->post_title ),
			'type'     => Options::post_types()[ $post->post_type ],
			'url'      => get_permalink( $post ),
			'edit'     => (string) get_edit_post_link( $post->ID, 'raw' ),
			'meta'     => $meta,
			'rendered' => array(
				'title'       => $result['title'],
				'description' => $result['description'],
			),
			'score'    => $result['score'],
			'google'   => Google::for_post( $post->ID ),
		);
	}

	public static function pages( \WP_REST_Request $r ) {
		$types = array_keys( Options::post_types() );
		$issue = sanitize_key( (string) $r['issue'] );
		$only  = '' === $issue ? array() : ( Audit::issue_map()[ $issue ] ?? array( 0 ) );
		$query = new \WP_Query(
			array(
				'post__in'       => $only,
				'post_type'      => in_array( $r['type'], $types, true ) ? $r['type'] : $types,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'paged'          => max( 1, (int) $r['page'] ),
				's'              => sanitize_text_field( (string) $r['search'] ),
				'orderby'        => array(
					'post_type'  => 'ASC',
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
			)
		);
		return array(
			'rows'  => array_map( array( self::class, 'row' ), $query->posts ),
			'pages' => (int) $query->max_num_pages,
		);
	}

	public static function get_post( \WP_REST_Request $r ) {
		$post = get_post( (int) $r['id'] );
		if ( ! $post || ! isset( Options::post_types()[ $post->post_type ] ) ) {
			return new \WP_Error( 'pex_seo_not_found', __( 'Page not found.', 'pex-seo' ), array( 'status' => 404 ) );
		}
		return self::row( $post );
	}

	public static function save_post( \WP_REST_Request $r ) {
		$found = self::get_post( $r );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$post = get_post( (int) $r['id'] );
		Meta::set( 'post', $post->ID, (array) $r->get_json_params() );
		Audit::index_post( $post->ID );
		return self::row( $post );
	}

	/** Checks unsaved text from the editor. */
	public static function analysis( \WP_REST_Request $r ) {
		$post = clone get_post( (int) $r['id'] );
		if ( is_string( $r['name'] ) ) {
			$post->post_title = sanitize_text_field( $r['name'] );
		}
		if ( is_string( $r['excerpt'] ) ) {
			$post->post_excerpt = $r['excerpt'];
		}
		if ( is_string( $r['content'] ) ) {
			$post->post_content = $r['content'];
		}
		$meta = array_map( 'strval', array_intersect_key( (array) $r['meta'], array_flip( Meta::FIELDS ) ) );
		return Analyzer::for_post( $post, $meta ) + array(
			'product'     => Products::read( $post, $meta ),
			'url'         => (string) get_permalink( $post->ID ),
			'suggestions' => 'publish' === $post->post_status ? Audit::link_suggestions( $post ) : array(),
		);
	}
}
