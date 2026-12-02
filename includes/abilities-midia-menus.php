<?php
/**
 * Tools de mídia e menus.
 *
 * Menus: só lê e altera itens dos menus existentes. Não cria localizações,
 * que vêm do inventário do tema (register_nav_menus()).
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Formatação de mídia e menus.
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
				'description'  => __( 'Baixa um arquivo de uma URL pública https e o adiciona à biblioteca de mídia, com título e texto alternativo.', 'site-mcp' ),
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
					return MediaMenus::attachment( (int) $id );
				},
			)
		);

		Catalog::define(
			'listar-menus',
			array(
				'label'        => __( 'Listar menus', 'site-mcp' ),
				'description'  => __( 'Lista as localizações de menu do tema, o menu atribuído a cada uma e os itens de cada menu.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'edit_theme_options' );
				},
				'execute'      => static function () {
					$assigned  = get_nav_menu_locations();
					$locations = array();
					foreach ( get_registered_nav_menus() as $location => $label ) {
						$locations[] = array(
							'location' => $location,
							'label'    => $label,
							'menu_id'  => isset( $assigned[ $location ] ) ? (int) $assigned[ $location ] : 0,
						);
					}
					$menus = array();
					foreach ( wp_get_nav_menus() as $menu ) {
						$items   = wp_get_nav_menu_items( $menu->term_id );
						$menus[] = array(
							'id'    => (int) $menu->term_id,
							'name'  => $menu->name,
							'items' => is_array( $items ) ? array_map( array( MediaMenus::class, 'menu_item' ), $items ) : array(),
						);
					}
					return array(
						'locations' => $locations,
						'menus'     => $menus,
					);
				},
			)
		);

		Catalog::define(
			'salvar-item-menu',
			array(
				'label'        => __( 'Salvar item de menu', 'site-mcp' ),
				'description'  => __( 'Adiciona um item a um menu existente ou altera um item (sem item_id, cria). Aponte para conteúdo (object e object_id) ou para uma URL personalizada.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'input_schema' => Util::schema(
					array(
						'menu_id'   => array( 'type' => 'integer' ),
						'item_id'   => array( 'type' => 'integer', 'description' => 'Item a alterar; omita para criar.' ),
						'title'     => array( 'type' => 'string' ),
						'object'    => array( 'type' => 'string', 'description' => 'Tipo de conteúdo ou taxonomia, ex.: page, post, category.' ),
						'object_id' => array( 'type' => 'integer' ),
						'url'       => array( 'type' => 'string', 'description' => 'URL para item personalizado.' ),
						'parent'    => array( 'type' => 'integer', 'description' => 'ID do item pai.' ),
						'position'  => array( 'type' => 'integer' ),
						'target'    => array( 'type' => 'string', 'enum' => array( '', '_blank' ) ),
					),
					array( 'menu_id' )
				),
				'permission'   => static function () {
					return current_user_can( 'edit_theme_options' );
				},
				'execute'      => static function ( $input ) {
					$input   = (array) $input;
					$menu_id = (int) $input['menu_id'];
					if ( ! is_nav_menu( $menu_id ) ) {
						return Util::error( 'mcp_menu_not_found', __( 'Menu não encontrado.', 'site-mcp' ), 404 );
					}
					$item_id = isset( $input['item_id'] ) ? (int) $input['item_id'] : 0;
					$args    = array( 'menu-item-status' => 'publish' );
					if ( $item_id ) {
						$current = wp_setup_nav_menu_item( get_post( $item_id ) );
						if ( ! $current || ! isset( $current->db_id ) ) {
							return Util::error( 'mcp_menu_item_not_found', __( 'Item de menu não encontrado.', 'site-mcp' ), 404 );
						}
						$args = array_merge(
							$args,
							array(
								'menu-item-title'     => $current->title,
								'menu-item-url'       => $current->url,
								'menu-item-type'      => $current->type,
								'menu-item-object'    => $current->object,
								'menu-item-object-id' => $current->object_id,
								'menu-item-parent-id' => $current->menu_item_parent,
								'menu-item-position'  => $current->menu_order,
								'menu-item-target'    => $current->target,
							)
						);
					}
					if ( isset( $input['object'], $input['object_id'] ) ) {
						$object                       = (string) $input['object'];
						$args['menu-item-object']     = $object;
						$args['menu-item-object-id']  = (int) $input['object_id'];
						$args['menu-item-type']       = taxonomy_exists( $object ) ? 'taxonomy' : 'post_type';
					} elseif ( isset( $input['url'] ) ) {
						$args['menu-item-type'] = 'custom';
						$args['menu-item-url']  = esc_url_raw( (string) $input['url'] );
					} elseif ( ! $item_id ) {
						return Util::error( 'mcp_menu_item_target', __( 'Informe object e object_id ou url.', 'site-mcp' ) );
					}
					$map = array(
						'title'    => 'menu-item-title',
						'parent'   => 'menu-item-parent-id',
						'position' => 'menu-item-position',
						'target'   => 'menu-item-target',
					);
					foreach ( $map as $key => $field ) {
						if ( isset( $input[ $key ] ) ) {
							$args[ $field ] = $input[ $key ];
						}
					}
					$result = wp_update_nav_menu_item( $menu_id, $item_id, wp_slash( $args ) );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					return MediaMenus::menu_item( wp_setup_nav_menu_item( get_post( $result ) ) );
				},
			)
		);
	}
);
