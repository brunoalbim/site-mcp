<?php
/**
 * Servidor MCP em /wp-json/site-mcp/mcp, criado pelo plugin MCP Adapter.
 *
 * O servidor lista explicitamente as abilities do catálogo que estão ativas
 * no painel. Abilities do Site MCP não aparecem no servidor padrão do adapter
 * (meta.mcp.public = false, mesmo que outro plugin, como o AI oficial, tente
 * expô-las), para que os interruptores do painel valham em um único lugar.
 *
 * A descrição do servidor vira as instructions do initialize: o resumo das
 * instruções e dos guias para a IA (Instructions::server_text()).
 *
 * O servidor padrão do MCP Adapter (/wp-json/mcp/mcp-adapter-default-server)
 * fica desligado enquanto o Site MCP estiver ativo, salvo escolha contrária no
 * painel: é uma segunda porta, sem OAuth e sem os interruptores do painel, que
 * expõe toda ability pública do site, inclusive as que excluem dados.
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
		add_filter( 'mcp_adapter_create_default_server', array( __CLASS__, 'filter_default_server' ), 100 );
		// Depois do override do MCP Access do plugin AI (prioridade 100).
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'keep_private' ), 1000, 2 );
	}

	/** Servidor padrão do MCP Adapter liberado no painel (desligado por padrão). */
	public static function default_server_allowed(): bool {
		return (bool) get_option( Config::get()->key( 'servidor_padrao' ), false );
	}

	/**
	 * @param mixed $create Valor do filtro mcp_adapter_create_default_server.
	 * @return bool
	 */
	public static function filter_default_server( $create ): bool {
		return (bool) $create && self::default_server_allowed();
	}

	/**
	 * Abilities do Site MCP nunca ficam públicas no servidor padrão.
	 *
	 * @param mixed  $args Argumentos de wp_register_ability().
	 * @param string $name Nome completo da ability.
	 * @return mixed
	 */
	public static function keep_private( $args, $name = '' ) {
		if ( ! is_array( $args ) || 0 !== strpos( (string) $name, Config::SLUG . '/' ) ) {
			return $args;
		}
		$meta          = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();
		$mcp           = isset( $meta['mcp'] ) && is_array( $meta['mcp'] ) ? $meta['mcp'] : array();
		$mcp['public'] = false;
		$meta['mcp']   = $mcp;
		$args['meta']  = $meta;
		return $args;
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
			Instructions::server_text(), // Instructions do initialize (1.3.0+).
			'' !== $config->version ? $config->version : '1.0.0',
			array( ltrim( self::TRANSPORT, '\\' ) ),
			class_exists( self::ERROR_HANDLER ) ? ltrim( self::ERROR_HANDLER, '\\' ) : null,
			class_exists( self::OBSERVABILITY ) ? ltrim( self::OBSERVABILITY, '\\' ) : null,
			Catalog::server_abilities(),
			Context::resources(), // Instruções e guias para anexar (1.4.0+).
			Context::prompts(),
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
