<?php
/**
 * Ferramenta própria do site (exemplo): resumo dos serviços com preço.
 *
 * Mostra como um tema acrescenta tools ao Site MCP sem depender dele: a
 * definição só roda se o plugin estiver ativo.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! class_exists( '\SiteMcp\Catalog' ) ) {
			return;
		}
		\SiteMcp\Catalog::define(
			'resumo-servicos',
			array(
				'label'        => 'Resumo dos serviços',
				'description'  => 'Lista os serviços publicados com o preço cadastrado, ordenados pelo título.',
				'group'        => 'site',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => \SiteMcp\Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'edit_posts' );
				},
				'execute'      => static function () {
					$items = array();
					foreach ( get_posts( array( 'post_type' => 'servico', 'post_status' => 'publish', 'numberposts' => 100, 'orderby' => 'title', 'order' => 'ASC' ) ) as $post ) {
						$items[] = array(
							'id'    => $post->ID,
							'title' => get_the_title( $post ),
							'preco' => (string) get_post_meta( $post->ID, 'preco', true ),
						);
					}
					return array( 'servicos' => $items );
				},
			)
		);
	}
);
