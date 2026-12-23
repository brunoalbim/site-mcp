<?php
/**
 * Plugin Name:       Site MCP
 * Plugin URI:        https://github.com/brunoalbim/site-mcp
 * Description:       Servidor MCP com login OAuth 2.1 para conectar o site a assistentes de IA (claude.ai, ChatGPT, Codex, Claude Code). Ferramentas de conteúdo para posts, páginas e CPTs, Configurações globais, mídia, menus e WooCommerce; administração somente leitura; instruções e guias do site para a IA; painel para ligar cada ferramenta.
 * Version:           1.4.1
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Requires Plugins:  mcp-adapter
 * Author:            Bruno Albim
 * Author URI:        https://github.com/brunoalbim
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       site-mcp
 * Update URI:        https://github.com/brunoalbim/site-mcp
 *
 * @package SiteMcp
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'SITE_MCP_FILE' ) || PHP_VERSION_ID < 70400 ) {
	return;
}

define( 'SITE_MCP_FILE', __FILE__ );

require_once __DIR__ . '/includes/bootstrap.php';
