<?php
/**
 * Guias do tema para a IA (Site MCP 1.3.0+): arquivos .md de inc/mcp-site/guias/.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! method_exists( '\SiteMcp\Guides', 'directory' ) ) {
			return; // Site MCP ausente ou anterior à 1.3.0.
		}
		\SiteMcp\Guides::directory( __DIR__ . '/guias' );
	}
);
