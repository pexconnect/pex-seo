<?php
/**
 * Alternative text for images.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Images {

	public static function init() {
		if ( Options::get( 'fill_alt' ) ) {
			add_filter( 'wp_content_img_tag', array( self::class, 'fill' ), 10, 3 );
		}
	}

	/** Uses the media library's alternative text on images placed before it was written. */
	public static function fill( $html, $context, $attachment_id ) {
		$tags = new \WP_HTML_Tag_Processor( $html );
		if ( $attachment_id && $tags->next_tag( 'img' ) && null === $tags->get_attribute( 'alt' ) ) {
			$alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
			if ( '' !== $alt ) {
				$tags->set_attribute( 'alt', $alt );
				return $tags->get_updated_html();
			}
		}
		return $html;
	}

	/** Images in the media library with no alternative text. */
	public static function missing( int $page ): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif' ),
				'posts_per_page' => 20,
				'paged'          => max( 1, $page ),
				// phpcs:ignore WordPress.DB.SlowDBQuery -- admin screen, paginated.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => '_wp_attachment_image_alt',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'   => '_wp_attachment_image_alt',
						'value' => '',
					),
				),
			)
		);
		$rows  = array();
		foreach ( $query->posts as $post ) {
			$rows[] = array(
				'id'    => $post->ID,
				'name'  => Template::plain( $post->post_title ),
				'thumb' => (string) wp_get_attachment_image_url( $post->ID, 'thumbnail' ),
				'used'  => $post->post_parent ? Template::plain( get_the_title( $post->post_parent ) ) : '',
			);
		}
		return array(
			'rows'  => $rows,
			'total' => (int) $query->found_posts,
		);
	}
}
