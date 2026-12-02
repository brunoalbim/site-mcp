<?php
/**
 * Servidor MCP em /wp-json/site-mcp/mcp, criado pelo plugin MCP Adapter.
 *
 * O servidor lista explicitamente as abilities do catálogo que estão ativas
 * no painel. Abilities do Site MCP não aparecem no servidor padrão do adapter
 * (meta.mcp.public = false), para que os interruptores do painel valham em
 * um único lugar.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Registro do servidor MCP.
 */
final class Server {

	const TRANSPORT     = '\WP\MCP\Transport\HttpTransport';
	const ERROR_HANDLER = '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler';
	const OBSERVABILITY = '\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler';

	/** @var string Último erro ao criar o servidor, exibido no painel. */
	public static $error = '';

	public static function boot(): void {
		add_action( 'mcp_adapter_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * @param object $adapter Instância de \WP\MCP\Core\McpAdapter.
	 */
	public static function register( $adapter ): void {
		$config = Config::get();
		if ( ! $config->is_active() || ! $config->abilities_supported() || ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}
		if ( ! class_exists( self::TRANSPORT ) ) {
			self::$error = 'MCP Adapter sem HttpTransport.';
			return;
		}

		$result = $adapter->create_server(
			$config->server_id(),
			$config->route_namespace(),
			$config->route(),
			/* translators: %s: nome do site. */
			sprintf( __( '%s (MCP)', 'site-mcp' ), get_bloginfo( 'name' ) ?: $config->name ),
			/* translators: %s: nome do site. */
			sprintf( __( 'Ferramentas para gerenciar o conteúdo e as configurações do site %s.', 'site-mcp' ), get_bloginfo( 'name' ) ),
			'' !== $config->version ? $config->version : '1.0.0',
			array( ltrim( self::TRANSPORT, '\\' ) ),
			class_exists( self::ERROR_HANDLER ) ? ltrim( self::ERROR_HANDLER, '\\' ) : null,
			class_exists( self::OBSERVABILITY ) ? ltrim( self::OBSERVABILITY, '\\' ) : null,
			Catalog::server_abilities(),
			array(),
			array(),
			array( __CLASS__, 'transport_permission' )
		);

		if ( is_wp_error( $result ) ) {
			self::$error = $result->get_error_message();
		}
	}

	/**
	 * Acesso ao endpoint: usuário autenticado que edita conteúdo. Cada tool
	 * ainda confere a própria capability.
	 *
	 * @return bool
	 */
	public static function transport_permission() {
		return Config::get()->is_active() && is_user_logged_in() && current_user_can( 'edit_posts' );
	}
}
