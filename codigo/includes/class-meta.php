<?php
/**
 * Per-page and per-term SEO fields.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Meta {
	const PREFIX = '_pex_seo_';
	const FIELDS = array( 'title', 'description', 'keyword', 'canonical', 'noindex', 'nofollow', 'og_title', 'og_description', 'og_image', 'schema', 'price', 'availability' );

	public static function init() {
		add_action( 'rest_api_init', array( self::class, 'rest_field' ) );
	}

	/** A REST field, so it also works on post types that do not support custom fields. */
	public static function rest_field() {
		$props = array();
		foreach ( self::FIELDS as $field ) {
			$props[ $field ] = array( 'type' => in_array( $field, array( 'noindex', 'nofollow' ), true ) ? 'boolean' : 'string' );
		}
		register_rest_field(
			array_keys( Options::post_types() ),
			'pex_seo',
			array(
				'get_callback'    => static function ( $post ) {
					return Meta::get( 'post', (int) $post['id'] );
				},
				'update_callback' => static function ( $value, $post ) {
					Meta::set( 'post', $post->ID, (array) $value );
					Audit::index_post( $post->ID );
				},
				'schema'          => array(
					'type'       => 'object',
					'context'    => array( 'edit' ),
					'properties' => $props,
				),
			)
		);
	}

	public static function get( string $kind, int $id ): array {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$value         = get_metadata( $kind, $id, self::PREFIX . $field, true );
			$out[ $field ] = in_array( $field, array( 'noindex', 'nofollow' ), true ) ? '1' === $value : (string) $value;
		}
		return $out;
	}

	/**
	 * Values another plugin offers for a post, used while the post's own field is empty.
	 *
	 * @return array{title:string,description:string,keyword:string}
	 */
	public static function defaults( \WP_Post $post ): array {
		$blank = array(
			'title'       => '',
			'description' => '',
			'keyword'     => '',
		);
		$given = apply_filters( 'pex_seo_defaults', $blank, $post );
		if ( ! is_array( $given ) ) {
			return $blank;
		}
		foreach ( $blank as $field => $empty ) {
			$blank[ $field ] = isset( $given[ $field ] ) && is_scalar( $given[ $field ] ) ? sanitize_text_field( (string) $given[ $field ] ) : '';
		}
		return $blank;
	}

	/** Saves the fields present in $in; an empty value deletes the row. */
	public static function set( string $kind, int $id, array $in ) {
		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $in ) ) {
				continue;
			}
			if ( in_array( $field, array( 'noindex', 'nofollow' ), true ) ) {
				$value = rest_sanitize_boolean( $in[ $field ] ) ? '1' : '';
			} elseif ( 'canonical' === $field || 'og_image' === $field ) {
				$value = esc_url_raw( (string) $in[ $field ] );
			} elseif ( 'schema' === $field ) {
				$data  = json_decode( (string) $in[ $field ], true );
				$value = is_array( $data ) && $data ? (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
			} else {
				$value = sanitize_text_field( (string) $in[ $field ] );
			}
			if ( '' === $value ) {
				delete_metadata( $kind, $id, self::PREFIX . $field );
			} else {
				update_metadata( $kind, $id, self::PREFIX . $field, wp_slash( $value ) );
			}
		}
	}

	public static function post_noindex( int $id ): bool {
		$types = Options::get( 'types' );
		return '1' === get_post_meta( $id, self::PREFIX . 'noindex', true ) || ! empty( $types[ get_post_type( $id ) ]['noindex'] );
	}
}
