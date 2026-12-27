<?php
/**
 * Configuração e carregamento do Site MCP.
 *
 * O plugin registra abilities (Abilities API, WordPress 6.9+) e um servidor
 * MCP próprio em /wp-json/site-mcp/mcp pelo plugin oficial MCP Adapter, com
 * login OAuth 2.1 próprio. O servidor segue o padrão aberto MCP e atende
 * qualquer cliente: claude.ai, ChatGPT, Codex, Claude Code, Cursor e outros.
 *
 * Temas e plugins do site acrescentam ferramentas próprias pela ação
 * site_mcp_define com \SiteMcp\Catalog::define() (ver README.md).
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Configuração do plugin.
 */
final class Config {

	/** Versão mínima do WordPress (Abilities API no core). */
	const MIN_WP = '6.9';

	/** Slug, namespace REST e categoria das abilities. */
	const SLUG = 'site-mcp';

	/** Contrato de integração com temas (docs/integracao-tema.md). */
	const DOCS_URL = 'https://github.com/brunoalbim/site-mcp/blob/main/docs/integracao-tema.md';

	/** @var Config|null */
	private static $instance = null;

	/** @var string */
	public $file;

	/** @var string */
	public $dir;

	/** @var string */
	public $name;

	/** @var string */
	public $version;

	public static function get(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->file    = SITE_MCP_FILE;
		$this->dir     = dirname( SITE_MCP_FILE );
		$data          = get_file_data(
			SITE_MCP_FILE,
			array(
				'name'    => 'Plugin Name',
				'version' => 'Version',
			)
		);
		$this->name    = '' !== $data['name'] ? $data['name'] : 'Site MCP';
		$this->version = '' !== $data['version'] ? $data['version'] : '1.0.0';
	}

	/** Namespace das abilities e da categoria. */
	public function ns(): string {
		return self::SLUG;
	}

	/** Nome completo de uma ability do plugin, ex.: site-mcp/listar-conteudo. */
	public function ability( string $short ): string {
		return self::SLUG . '/' . $short;
	}

	/** Nome de opção, transient ou ação do plugin, ex.: site_mcp_ativo. */
	public function key( string $suffix ): string {
		return 'site_mcp_' . $suffix;
	}

	public function server_id(): string {
		return self::SLUG;
	}

	/** Namespace REST do servidor: /wp-json/site-mcp/mcp. */
	public function route_namespace(): string {
		return self::SLUG;
	}

	public function route(): string {
		return 'mcp';
	}

	public function endpoint_url(): string {
		return rest_url( $this->route_namespace() . '/' . $this->route() );
	}

	public function page_slug(): string {
		return self::SLUG;
	}

	public function page_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $this->page_slug() ), $args ), admin_url( 'options-general.php' ) );
	}

	/** WordPress com a Abilities API (6.9+). */
	public function abilities_supported(): bool {
		return function_exists( 'wp_register_ability' )
			&& version_compare( (string) get_bloginfo( 'version' ), self::MIN_WP, '>=' );
	}

	/** Plugin MCP Adapter ativo. */
	public function adapter_available(): bool {
		return class_exists( '\WP\MCP\Core\McpAdapter' );
	}

	/** Servidor ligado no painel (desligado por padrão). */
	public function is_active(): bool {
		return (bool) get_option( $this->key( 'ativo' ), false );
	}
}

require_once __DIR__ . '/controle.php';
require_once __DIR__ . '/instrucoes.php';
require_once __DIR__ . '/contexto.php';
require_once __DIR__ . '/abilities-instrucoes.php';
require_once __DIR__ . '/abilities-conteudo.php';
require_once __DIR__ . '/abilities-opcoes.php';
require_once __DIR__ . '/abilities-midia-menus.php';
require_once __DIR__ . '/abilities-envio-midia.php';
require_once __DIR__ . '/abilities-menus.php';
require_once __DIR__ . '/abilities-woocommerce.php';
require_once __DIR__ . '/abilities-admin-leitura.php';
require_once __DIR__ . '/servidor.php';
require_once __DIR__ . '/oauth.php';
require_once __DIR__ . '/oauth-autorizacao.php';
require_once __DIR__ . '/painel.php';
require_once __DIR__ . '/atualizador.php';

Catalog::boot();
Guides::boot();
Server::boot();
Upload::boot();
OAuth::boot();
Authorization::boot();
Panel::boot();
Updater::boot();
