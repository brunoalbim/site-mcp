<?php
/**
 * Tema de teste do Site MCP: integra Configurações globais, CPT e uma ferramenta própria.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/inc/opcoes.php';
require_once __DIR__ . '/inc/cpt.php';

// Ferramentas e guias do site para o Site MCP (Configurações globais, próprias e inc/mcp-site/guias/).
foreach ( glob( __DIR__ . '/inc/mcp-site/*.php' ) as $mcp_teste_file ) {
	require_once $mcp_teste_file;
}

add_action(
	'after_setup_theme',
	static function () {
		add_theme_support( 'title-tag' );
		add_theme_support( 'post-thumbnails' );
		register_nav_menus( array( 'primary' => __( 'Menu principal', 'mcp-teste' ) ) );
	}
);
