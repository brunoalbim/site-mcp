<?php
/**
 * Ativa no Site MCP as ferramentas das Configurações globais deste tema.
 *
 * Contrato: docs/integracao-tema.md, seção 4. A tela, os campos e a
 * sanitização ficam em inc/opcoes.php; aqui só a ligação.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! method_exists( '\SiteMcp\Options', 'register' ) ) {
			return; // Site MCP ausente ou anterior à 1.1.0.
		}
		\SiteMcp\Options::register(
			'mcp_teste_options',
			array(
				'fields'   => mcp_teste_option_fields(),
				'sanitize' => 'mcp_teste_sanitize_options',
			)
		);
	}
);
