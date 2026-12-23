<?php
/**
 * Abilities, so AI assistants connected to WordPress can work on SEO with the user's own permissions.
 *
 * @package PexSeo
 */

namespace PexSeo;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		add_action(
			'wp_abilities_api_categories_init',
			static function () {
				wp_register_ability_category(
					'pex-seo',
					array(
						'label'       => 'PEX SEO',
						'description' => __( 'Read and improve the SEO of this site.', 'pex-seo' ),
					)
				);
			}
		);
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
	}

	public static function register() {
		$id    = array(
			'type'        => 'integer',
			'description' => 'Post ID.',
		);
		$admin = static function () {
			return current_user_can( 'manage_options' );
		};
		$edit  = static function ( $input ) {
			return ! empty( $input['id'] ) && current_user_can( 'edit_post', (int) $input['id'] );
		};
		$read  = static function ( $input ) {
			$post = get_post( (int) $input['id'] );
			if ( ! $post || ! isset( Options::post_types()[ $post->post_type ] ) ) {
				return new \WP_Error( 'pex_seo_not_found', __( 'Page not found.', 'pex-seo' ) );
			}
			return array(
				'fields'   => Meta::get( 'post', $post->ID ),
				'analysis' => Analyzer::for_post( $post ),
			);
		};

		self::add( 'audit-report', __( 'Get the SEO audit', 'pex-seo' ), __( 'Returns the average score, the problems found and the pages each one affects.', 'pex-seo' ), null, $admin, array( Audit::class, 'report' ), true );
		self::add( 'get-page-seo', __( 'Get the SEO of a page', 'pex-seo' ), __( 'Returns the SEO fields, the final title and description, the score and the checks of a page.', 'pex-seo' ), self::schema( array( 'id' => $id ), array( 'id' ) ), $edit, $read, true );

		$props = array( 'id' => $id );
		foreach ( Meta::FIELDS as $field ) {
			$props[ $field ] = array( 'type' => in_array( $field, array( 'noindex', 'nofollow' ), true ) ? 'boolean' : 'string' );
		}
		self::add(
			'update-page-seo',
			__( 'Update the SEO of a page', 'pex-seo' ),
			__( 'Changes only the fields sent. The changes are live at once. An empty text goes back to the automatic value.', 'pex-seo' ),
			self::schema( $props, array( 'id' ) ),
			$edit,
			static function ( $input ) use ( $read ) {
				$found = $read( $input );
				if ( is_wp_error( $found ) ) {
					return $found;
				}
				Meta::set( 'post', (int) $input['id'], $input );
				Audit::index_post( (int) $input['id'] );
				return $read( $input );
			},
			false
		);
		self::add(
			'create-redirect',
			__( 'Create a redirect', 'pex-seo' ),
			__( 'Sends visitors from an old address of this site to a new one. Replaces a redirect with the same old address.', 'pex-seo' ),
			self::schema(
				array(
					'source' => array( 'type' => 'string' ),
					'target' => array( 'type' => 'string' ),
					'code'   => array(
						'type' => 'integer',
						'enum' => Redirects::CODES,
					),
				),
				array( 'source', 'target' )
			),
			$admin,
			static function ( $input ) {
				$saved = Redirects::save( $input['source'], $input['target'], (int) ( $input['code'] ?? 301 ) );
				return is_wp_error( $saved ) ? $saved : array( 'saved' => true );
			},
			false
		);
	}

	private static function schema( array $properties, array $required ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}

	private static function add( string $name, string $label, string $description, ?array $input, callable $permission, callable $run, bool $readonly ) {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => 'pex-seo',
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => $permission,
			'execute_callback'    => $run,
			'meta'                => array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => false,
					'idempotent'  => true,
				),
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = $input;
		}
		wp_register_ability( 'pex-seo/' . $name, $args );
	}
}
