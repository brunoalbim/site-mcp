<?php
/**
 * Convivência com o plugin AI oficial (WordPress/ai) e o servidor padrão do MCP Adapter.
 *
 * Uso: php tests/coexistencia_test.php. Imprime "OK" ou a primeira asserção que falhou.
 */

namespace SiteMcp {
	/** Config mínima: só o que Server e Control usam (a real fica em bootstrap.php). */
	final class Config {
		const SLUG = 'site-mcp';
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
	}
}

namespace {
	define( 'ABSPATH', '/' );

	$GLOBALS['opts'] = array();

	class WP_Error {
		public function __construct( ...$a ) {}
	}
	function __( $s, $d = null ) { return $s; }
	function esc_html( $s ) { return $s; }
	function _doing_it_wrong( ...$a ) {}
	function add_action( ...$a ) {}
	function add_filter( ...$a ) {}
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }

	function check( $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
	}

	/** Zera o cache dos interruptores entre cenários. */
	function reset_control( array $tools = array() ): void {
		$GLOBALS['opts'] = array();
		if ( $tools ) {
			$GLOBALS['opts']['site_mcp_ferramentas'] = array( 'tools' => $tools, 'post_types' => array() );
		}
		$r = new ReflectionProperty( '\SiteMcp\Control', 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$r->setAccessible( true );
		}
		$r->setValue( null, null );
	}

	require dirname( __DIR__ ) . '/includes/controle.php';
	require dirname( __DIR__ ) . '/includes/abilities-admin-leitura.php';
	require dirname( __DIR__ ) . '/includes/servidor.php';

	use SiteMcp\Control;
	use SiteMcp\Server;
	use function SiteMcp\core_readonly_abilities;

	// Servidor padrão do MCP Adapter: desligado por padrão, liberado só pelo painel.
	reset_control();
	check( false === Server::filter_default_server( true ), 'default server off by default' );
	$GLOBALS['opts']['site_mcp_servidor_padrao'] = true;
	check( true === Server::filter_default_server( true ), 'default server allowed by panel' );
	check( false === Server::filter_default_server( false ), 'never forces the default server on' );

	// Abilities do Site MCP sempre privadas no servidor padrão, mesmo com override do MCP Access.
	$args = Server::keep_private( array( 'meta' => array( 'mcp' => array( 'public' => true, 'type' => 'tool' ) ) ), 'site-mcp/listar-conteudo' );
	check( false === $args['meta']['mcp']['public'] && 'tool' === $args['meta']['mcp']['type'], 'own ability forced private' );
	$args = Server::keep_private( array( 'label' => 'x' ), 'site-mcp/info-site' );
	check( false === $args['meta']['mcp']['public'], 'own ability without meta forced private' );
	$args = Server::keep_private( array( 'meta' => array( 'mcp' => array( 'public' => true ) ) ), 'core/get-site-info' );
	check( true === $args['meta']['mcp']['public'], 'third-party ability untouched' );
	check( 'x' === Server::keep_private( 'x', 'site-mcp/a' ), 'non-array args untouched' );

	// Auto-inclusão do core: só core/* de leitura; as conhecidas ligadas, as novas desligadas.
	$registered = array(
		'core/get-site-info'               => array( 'annotations' => array( 'readonly' => true ) ),
		'core/get-environment-info'        => array( 'annotations' => array( 'readonly' => true ) ),
		'core/users-query'                 => array( 'annotations' => array( 'readonly' => true ) ),
		'core/content-query'               => array( 'annotations' => array( 'readonly' => true ) ),
		'core-experimental/content-delete' => array( 'annotations' => array( 'readonly' => false, 'destructive' => true ) ),
		'core-experimental/media-query'    => array( 'annotations' => array( 'readonly' => true ) ),
		'core/settings-update'             => array( 'annotations' => array( 'readonly' => false ) ),
		'ai/get-site-info'                 => array( 'annotations' => array( 'readonly' => true ) ),
	);
	$external = core_readonly_abilities( array(), $registered );
	check( array( 'core/get-site-info', 'core/get-environment-info', 'core/users-query', 'core/content-query' ) === array_keys( $external ), 'only stable core read abilities included' );
	check( true === $external['core/get-site-info']['default'] && true === $external['core/get-environment-info']['default'], 'known core abilities default on' );
	check( false === $external['core/users-query']['default'] && false === $external['core/content-query']['default'], 'new core abilities default off' );
	$kept = core_readonly_abilities( array( 'core/users-query' => array( 'group' => 'outras' ) ), $registered );
	check( 'outras' === $kept['core/users-query']['group'], 'explicit external entry not overridden' );

	// Interruptores: default do item vale até haver escolha salva.
	reset_control();
	check( false === Control::is_enabled( 'core/users-query', false, false ), 'new core ability off without choice' );
	check( true === Control::is_enabled( 'core/get-site-info', false, true ), 'known core ability on without choice' );
	check( true === Control::is_enabled( 'site-mcp/listar-conteudo' ), 'own tool on by default' );
	check( false === Control::is_enabled( 'woocommerce/delete-product', true ), 'destructive off by default' );
	check( false === Control::is_enabled( 'x/delete', true, true ), 'destructive stays off even with default on' );
	check( ! Control::has_choice( 'core/users-query' ), 'no saved choice' );
	reset_control( array( 'core/users-query' => true, 'core/get-site-info' => false ) );
	check( true === Control::is_enabled( 'core/users-query', false, false ), 'saved choice wins over default off' );
	check( false === Control::is_enabled( 'core/get-site-info', false, true ), 'saved choice wins over default on' );
	check( Control::has_choice( 'core/users-query' ), 'saved choice detected' );

	echo "OK\n";
}
