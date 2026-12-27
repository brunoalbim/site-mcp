<?php
/**
 * Tools de mídia: listar e enviar por URL pública.
 *
 * Arquivos sem endereço público (gerados pela IA) entram por
 * preparar-envio-midia (abilities-envio-midia.php, 1.5.0+). As ferramentas de
 * menu ficam em abilities-menus.php; MediaMenus::menu_item() continua aqui
 * porque listar-menus e salvar-item-menu mantêm o formato de antes.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Formatação de mídia e de itens de menu (formato de listar-menus).
 */
final class MediaMenus {

	public static function attachment( int $id ): array {
		$post = get_post( $id );
		$meta = wp_get_attachment_metadata( $id );
		return array(
			'id'        => $id,
			'title'     => $post ? $post->post_title : '',
			'alt'       => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'caption'   => $post ? $post->post_excerpt : '',
			'mime_type' => (string) get_post_mime_type( $id ),
			'url'       => (string) wp_get_attachment_url( $id ),
			'width'     => isset( $meta['width'] ) ? (int) $meta['width'] : null,
			'height'    => isset( $meta['height'] ) ? (int) $meta['height'] : null,
			'date'      => $post ? $post->post_date : '',
		);
	}

	public static function menu_item( $item ): array {
		return array(
			'id'        => (int) $item->ID,
			'title'     => $item->title,
			'url'       => $item->url,
			'type'      => $item->type,
			'object'    => $item->object,
			'object_id' => (int) $item->object_id,
			'parent'    => (int) $item->menu_item_parent,
			'order'     => (int) $item->menu_order,
			'target'    => $item->target,
		);
	}
}

add_action(
	'site_mcp_define',
	static function () {
		Catalog::define(
			'listar-midia',
			array(
				'label'        => __( 'Listar mídia', 'site-mcp' ),
				'description'  => __( 'Lista arquivos da biblioteca de mídia, com busca e filtro por tipo (image, video, application/pdf).', 'site-mcp' ),
				'group'        => 'midia-menus',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'search'    => array( 'type' => 'string' ),
						'mime_type' => array( 'type' => 'string', 'description' => 'Ex.: image, video, application/pdf.' ),
						'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
						'page'      => array( 'type' => 'integer', 'minimum' => 1 ),
					)
				),
				'permission'   => static function () {
					return current_user_can( 'upload_files' );
				},
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$query = new WP_Query(
						array(
							'post_type'      => 'attachment',
							'post_status'    => 'inherit',
							's'              => Util::str( $input, 'search' ),
							'post_mime_type' => Util::str( $input, 'mime_type' ),
							'posts_per_page' => Util::int( $input, 'per_page', 20, 1, 50 ),
							'paged'          => Util::int( $input, 'page', 1, 1, 10000 ),
							'fields'         => 'ids',
						)
					);
					return array(
						'items' => array_map( array( MediaMenus::class, 'attachment' ), array_map( 'intval', $query->posts ) ),
						'total' => (int) $query->found_posts,
					);
				},
			)
		);

		Catalog::define(
			'enviar-midia-por-url',
			array(
				'label'        => __( 'Enviar mídia por URL', 'site-mcp' ),
				'description'  => __( 'Baixa um arquivo de uma URL pública https e o adiciona à biblioteca de mídia, com título e texto alternativo. Para arquivos gerados pela IA, sem endereço público, use preparar-envio-midia.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'input_schema' => Util::schema(
					array(
						'url'     => array( 'type' => 'string', 'description' => 'URL https do arquivo.' ),
						'title'   => array( 'type' => 'string' ),
						'alt'     => array( 'type' => 'string', 'description' => 'Texto alternativo (imagens).' ),
						'caption' => array( 'type' => 'string' ),
						'post_id' => array( 'type' => 'integer', 'description' => 'Conteúdo ao qual anexar (opcional).' ),
					),
					array( 'url' )
				),
				'permission'   => static function () {
					return current_user_can( 'upload_files' );
				},
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$url   = esc_url_raw( Util::str( $input, 'url' ), array( 'https' ) );
					if ( '' === $url || ! wp_http_validate_url( $url ) ) {
						return Util::error( 'mcp_invalid_url', __( 'Informe uma URL https pública.', 'site-mcp' ) );
					}
					require_once ABSPATH . 'wp-admin/includes/file.php';
					require_once ABSPATH . 'wp-admin/includes/media.php';
					require_once ABSPATH . 'wp-admin/includes/image.php';

					$tmp = download_url( $url, 60 );
					if ( is_wp_error( $tmp ) ) {
						return $tmp;
					}
					$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
					$file = array(
						'name'     => '' !== $name ? $name : 'arquivo',
						'tmp_name' => $tmp,
					);
					$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
					if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
						$post_id = 0;
					}
					$id = media_handle_sideload( $file, $post_id, Util::str( $input, 'title' ) ?: null );
					if ( is_wp_error( $id ) ) {
						wp_delete_file( $tmp );
						return $id;
					}
					if ( '' !== Util::str( $input, 'alt' ) ) {
						update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( Util::str( $input, 'alt' ) ) );
					}
					if ( '' !== Util::str( $input, 'caption' ) ) {
						wp_update_post(
							array(
								'ID'           => $id,
								'post_excerpt' => wp_kses_post( Util::str( $input, 'caption' ) ),
							)
						);
					}
					// Só o domínio de origem: o endereço completo pode levar token de acesso.
					$stored = wp_basename( (string) get_attached_file( (int) $id ) );
					/* translators: 1: ID da mídia, 2: arquivo, 3: domínio de origem. */
					$entry = sprintf( __( 'mídia %1$d (%2$s) baixada de %3$s', 'site-mcp' ), (int) $id, '' !== $stored ? $stored : $file['name'], (string) wp_parse_url( $url, PHP_URL_HOST ) );
					if ( $post_id ) {
						/* translators: %d: ID do conteúdo. */
						$entry .= sprintf( __( ', anexada ao conteúdo %d', 'site-mcp' ), $post_id );
					}
					Control::log_tool( 'enviar-midia-por-url', $entry );
					return MediaMenus::attachment( (int) $id );
				},
			)
		);
	}
);
