<?php
/**
 * CPT de exemplo para testar as tools genéricas de conteúdo.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function () {
		register_post_type(
			'servico',
			array(
				'label'        => 'Serviços',
				'description'  => 'Serviços de manutenção oferecidos pela empresa, um por item, com preço de referência. Aparecem na página Serviços e no rodapé.',
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => true,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail' ),
				'rewrite'      => array( 'slug' => 'servicos' ),
			)
		);
		register_taxonomy( 'area', array( 'servico' ), array( 'label' => 'Áreas', 'show_in_rest' => true, 'hierarchical' => true ) );
		register_post_meta( 'servico', 'preco', array( 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'sanitize_callback' => 'sanitize_text_field' ) );
	}
);
