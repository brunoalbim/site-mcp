<?php
/**
 * Módulo de Configurações globais (Options) com stubs mínimos do WordPress.
 *
 * Uso: php tests/options_test.php. Imprime "OK" ou a primeira asserção que falhou.
 */

namespace SiteMcp {
	/** Config mínima para o registro (a real fica em bootstrap.php). */
	final class Config {
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
		public function ability( string $short ): string { return 'site-mcp/' . $short; }
	}
}

namespace {
	define( 'ABSPATH', '/' );

	$GLOBALS['opts']     = array();
	$GLOBALS['wrong']    = 0;
	$GLOBALS['can']      = true;
	$GLOBALS['settings'] = array();

	class WP_Error {
		public $code;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
		public function get_error_code() { return $this->code; }
	}
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function __( $s, $d = null ) { return $s; }
	function esc_html( $s ) { return $s; }
	function _doing_it_wrong( ...$a ) { $GLOBALS['wrong']++; }
	function add_action( ...$a ) {}
	function add_filter( ...$a ) {}
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function current_user_can( $cap ) { return $GLOBALS['can']; }
	class WP_User {
		public $user_login = 'admin';
		public function exists() { return true; }
	}
	function wp_get_current_user() { return new WP_User(); }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function get_registered_settings() { return $GLOBALS['settings']; }

	function check( $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
	}

	function sanitize_upper( $values ) {
		$clean = array();
		foreach ( (array) $values as $k => $v ) {
			$clean[ $k ] = is_string( $v ) ? strtoupper( $v ) : $v;
		}
		return $clean;
	}

	/** Isola cada cenário: zera o estado estático das classes. */
	function reset_state(): void {
		foreach ( array( '\SiteMcp\Options' => array( 'name' => '', 'fields' => array(), 'sanitize' => null ), '\SiteMcp\Catalog' => array( 'tools' => array() ) ) as $class => $props ) {
			foreach ( $props as $prop => $value ) {
				$r = new ReflectionProperty( $class, $prop );
				if ( PHP_VERSION_ID < 80100 ) {
					$r->setAccessible( true );
				}
				$r->setValue( null, $value );
			}
		}
		$GLOBALS['opts']     = array();
		$GLOBALS['wrong']    = 0;
		$GLOBALS['can']      = true;
		$GLOBALS['settings'] = array();
	}

	function tools(): array {
		$r = new ReflectionProperty( '\SiteMcp\Catalog', 'tools' );
		if ( PHP_VERSION_ID < 80100 ) {
			$r->setAccessible( true );
		}
		return $r->getValue();
	}

	require dirname( __DIR__ ) . '/includes/controle.php';
	require dirname( __DIR__ ) . '/includes/abilities-opcoes.php';

	use SiteMcp\Options;

	// Sem register(): nenhuma ferramenta de Configurações globais.
	reset_state();
	check( ! Options::is_registered(), 'not registered by default' );
	check( ! isset( tools()['ler-configuracoes'] ) && ! isset( tools()['atualizar-configuracoes'] ), 'no tools without register' );

	// Com register(): as duas ferramentas existem.
	$fields = array(
		'telefone'  => array( 'label' => 'Telefone', 'type' => 'tel' ),
		'email'     => 'E-mail',
		'api_token' => array( 'label' => 'Token' ),
	);
	check( Options::register( 'tema_options', array( 'fields' => $fields, 'sanitize' => 'sanitize_upper' ) ), 'register returns true' );
	check( Options::is_registered() && 'tema_options' === Options::name(), 'registered name' );
	check( isset( tools()['ler-configuracoes'], tools()['atualizar-configuracoes'] ), 'both tools defined' );
	check( 'configuracoes' === tools()['ler-configuracoes']['group'], 'group configuracoes' );
	check( ! isset( Options::fields()['api_token'] ), 'secret field dropped from fields' );
	check( 'E-mail' === Options::fields()['email']['label'], 'string field becomes label' );

	// Segunda chamada ignorada.
	check( ! Options::register( 'outra_option' ), 'second register returns false' );
	check( 'tema_options' === Options::name() && 1 === $GLOBALS['wrong'], 'second register ignored with notice' );

	// Permissão: manage_options.
	$perm = tools()['ler-configuracoes']['permission'];
	check( true === call_user_func( $perm, array() ), 'admin allowed' );
	$GLOBALS['can'] = false;
	check( false === call_user_func( $perm, array() ), 'non-admin denied' );
	$GLOBALS['can'] = true;

	// Leitura: campos sempre presentes, segredos ocultos.
	$GLOBALS['opts']['tema_options'] = array( 'telefone' => '1', 'api_token' => 'x', 'senha_smtp' => 'y' );
	$read = call_user_func( tools()['ler-configuracoes']['execute'], array() );
	check( array( 'telefone' => '1', 'email' => '' ) === $read['values'], 'read hides secrets and fills fields' );

	// Gravação: mescla parcial e sanitização do register().
	$update = tools()['atualizar-configuracoes']['execute'];
	$saved  = call_user_func( $update, array( 'values' => array( 'email' => 'a@b.c' ) ) );
	check( 'A@B.C' === $saved['values']['email'] && '1' === $saved['values']['telefone'], 'partial update sanitized' );
	check( array_key_exists( 'api_token', $GLOBALS['opts']['tema_options'] ), 'secret kept in storage' );

	// Registro (1.5.1+): campos que mudaram, com o valor de antes e o de depois.
	$log = $GLOBALS['opts']['site_mcp_registro'];
	check( 1 === count( $log ) && 'MCP site-mcp/atualizar-configuracoes: email - → "A@B.C"' === $log[0]['summary'] && 'admin' === $log[0]['user'], 'update logged with before and after' );
	call_user_func( $update, array( 'values' => array( 'email' => 'a@b.c', 'telefone' => '2' ) ) );
	check( 'MCP site-mcp/atualizar-configuracoes: telefone "1" → "2"' === $GLOBALS['opts']['site_mcp_registro'][0]['summary'], 'only changed keys logged' );
	call_user_func( $update, array( 'values' => array( 'telefone' => '2' ) ) );
	check( 2 === count( $GLOBALS['opts']['site_mcp_registro'] ), 'no entry when nothing changed' );
	call_user_func( $update, array( 'values' => array( 'nova' => '1' ) ) );
	check( 2 === count( $GLOBALS['opts']['site_mcp_registro'] ), 'no entry on error' );
	$long = Options::log_changes( array( 'texto' => str_repeat( 'a', 80 ), 'ativo' => false ), array( 'texto' => "linha\nnova", 'ativo' => true ), array( 'texto', 'ativo' ) );
	check( 'texto "' . str_repeat( 'a', 59 ) . '…" → "linha nova"; ativo false → true' === $long, 'long values cut, booleans shown: ' . $long );

	// Chaves desconhecidas, secretas e valores não escalares.
	check( 'mcp_unknown_option' === call_user_func( $update, array( 'values' => array( 'nova' => '1' ) ) )->get_error_code(), 'unknown key rejected' );
	check( 'mcp_unknown_option' === call_user_func( $update, array( 'values' => array( 'api_token' => 'z' ) ) )->get_error_code(), 'secret key rejected' );
	check( 'mcp_invalid_option' === call_user_func( $update, array( 'values' => array( 'email' => array( 'x' ) ) ) )->get_error_code(), 'array value rejected' );

	// Sanitização: register_setting() quando o register() não informa.
	reset_state();
	$GLOBALS['settings'] = array( 'tema_options' => array( 'sanitize_callback' => 'sanitize_upper' ) );
	Options::register( 'tema_options', array( 'fields' => array( 'cta' => 'CTA' ) ) );
	$saved = call_user_func( tools()['atualizar-configuracoes']['execute'], array( 'values' => array( 'cta' => 'fale' ) ) );
	check( 'FALE' === $saved['values']['cta'], 'register_setting sanitizer used' );

	// Sem sanitização: recusa e não grava.
	reset_state();
	Options::register( 'tema_options', array( 'fields' => array( 'cta' => 'CTA' ) ) );
	$result = call_user_func( tools()['atualizar-configuracoes']['execute'], array( 'values' => array( 'cta' => 'fale' ) ) );
	check( is_wp_error( $result ) && 'mcp_options_unsanitized' === $result->get_error_code(), 'unsanitized rejected' );
	check( ! isset( $GLOBALS['opts']['tema_options'] ), 'nothing saved without sanitizer' );

	// Argumentos inválidos.
	reset_state();
	check( ! Options::register( 'Nome Inválido' ) && ! Options::is_registered(), 'invalid option name rejected' );
	check( ! Options::register( 'tema_options', array( 'sanitize' => 'funcao_inexistente' ) ) && ! Options::is_registered(), 'non-callable sanitize rejected' );

	echo "OK\n";
}
