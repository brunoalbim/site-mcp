<?php
/**
 * Instruções e guias para a IA (1.3.0+) com stubs mínimos do WordPress.
 *
 * Uso: php tests/instrucoes_test.php. Imprime "OK" ou a primeira asserção que falhou.
 */

namespace SiteMcp {
	/** Config mínima: só o que Catalog, Control e Guides usam (a real fica em bootstrap.php). */
	final class Config {
		const SLUG = 'site-mcp';
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
		public function ability( string $short ): string { return self::SLUG . '/' . $short; }
	}
}

namespace {
	define( 'ABSPATH', '/' );

	$GLOBALS['opts'] = array();

	class WP_Error {
		public $code;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
		public function get_error_code() { return $this->code; }
	}
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function __( $s, $d = null ) { return $s; }
	function esc_html( $s ) { return $s; }
	function _doing_it_wrong( ...$a ) {}
	function add_action( ...$a ) {}
	function add_filter( ...$a ) {}
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_get_current_user() { return null; }
	function did_action( $a ) { return 0; }

	function check( $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
	}

	function set_static( string $class, string $prop, $value ): void {
		$r = new ReflectionProperty( $class, $prop );
		if ( PHP_VERSION_ID < 80100 ) {
			$r->setAccessible( true );
		}
		$r->setValue( null, $value );
	}

	function guide( string $slug, string $origin, array $extra = array() ): array {
		return array_merge(
			array(
				'slug'        => $slug,
				'title'       => $slug,
				'description' => 'Quando usar ' . $slug,
				'post_types'  => array(),
				'requires'    => '',
				'body'        => 'Corpo de ' . $slug,
				'origin'      => $origin,
				'enabled'     => true,
				'editable'    => 'painel' === $origin,
			),
			$extra
		);
	}

	require dirname( __DIR__ ) . '/includes/controle.php';
	require dirname( __DIR__ ) . '/includes/instrucoes.php';

	use SiteMcp\Catalog;
	use SiteMcp\Control;
	use SiteMcp\Guides;
	use SiteMcp\Instructions;

	// Frontmatter: nome, descricao, tipos e corpo.
	$g = Guides::parse( "---\nnome: Serviços\ndescricao: \"Como cadastrar serviços.\"\ntipos: [servico, Depoimento]\n---\n\n# Serviços\n\nTexto.\n", 'servicos' );
	check( is_array( $g ), 'valid guide parses' );
	check( 'Serviços' === $g['title'], 'title from nome' );
	check( 'Como cadastrar serviços.' === $g['description'], 'description without quotes' );
	check( array( 'servico', 'depoimento' ) === $g['post_types'], 'tipos as list, lowercase' );
	check( "# Serviços\n\nTexto." === $g['body'], 'body trimmed, frontmatter removed' );

	// CRLF e BOM não atrapalham.
	check( is_array( Guides::parse( "\xEF\xBB\xBF---\r\ndescricao: x\r\n---\r\ncorpo", 'crlf' ) ), 'CRLF and BOM accepted' );

	// Inválidos: sem descrição, sem corpo, slug ruim.
	check( null === Guides::parse( "---\nnome: X\n---\ncorpo", 'sem-descricao' ), 'description required' );
	check( null === Guides::parse( "---\ndescricao: x\n---\n", 'sem-corpo' ), 'body required' );
	check( null === Guides::parse( "---\ndescricao: x\n---\ncorpo", 'Slug_Ruim' ), 'slug validated' );
	check( null === Guides::parse( 'sem frontmatter', 'solto' ), 'no frontmatter means no description' );

	// Guias de sistema que vêm com o plugin são válidos.
	$files = glob( dirname( __DIR__ ) . '/includes/guias/*.md' );
	check( count( $files ) >= 5, 'system guides bundled' );
	foreach ( $files as $file ) {
		check( is_array( Guides::parse( file_get_contents( $file ), basename( $file, '.md' ) ) ), 'system guide valid: ' . basename( $file ) );
	}

	// Prioridade: painel > tema > plugin > sistema.
	$merged = Guides::merge( array( guide( 'a', 'tema' ), guide( 'a', 'sistema' ), guide( 'b', 'sistema' ), guide( 'b', 'painel' ), guide( 'c', 'plugin' ) ) );
	check( array( 'a', 'b', 'c' ) === array_keys( $merged ), 'merged by slug, sorted' );
	check( 'tema' === $merged['a']['origin'], 'theme beats system regardless of order' );
	check( 'painel' === $merged['b']['origin'] && 'sistema' === $merged['b']['replaces'], 'panel beats system and records it' );

	// Corte das instructions: nunca passa do limite e termina com o aviso.
	$short = Instructions::compose( array( 'Um', ' ', 'Dois' ), 100, ' [cortado]' );
	check( "Um\n\nDois" === $short, 'empty parts dropped, joined by blank line' );
	$long = Instructions::compose( array( str_repeat( 'palavra ', 400 ) ), 200, ' [cortado]' );
	check( mb_strlen( $long ) <= 200, 'never above limit' );
	check( ' [cortado]' === mb_substr( $long, -10 ), 'cut notice at the end' );
	check( 'palavra [cortado]' === mb_substr( $long, -17 ), 'no broken word before the notice' );

	// salvar-guia: só guias do painel; sistema e tema são protegidos.
	set_static( '\SiteMcp\Guides', 'cache', array( 'fluxo-de-conteudo' => guide( 'fluxo-de-conteudo', 'sistema' ), 'servicos' => guide( 'servicos', 'tema' ) ) );
	$r = Guides::save_panel( array( 'guia' => 'fluxo-de-conteudo', 'conteudo' => 'x' ) );
	check( is_wp_error( $r ) && 'mcp_guide_protected' === $r->get_error_code(), 'system guide protected' );
	$r = Guides::save_panel( array( 'guia' => 'servicos', 'conteudo' => 'x' ) );
	check( is_wp_error( $r ) && 'mcp_guide_protected' === $r->get_error_code(), 'theme guide protected' );
	$r = Guides::save_panel( array( 'guia' => 'Nome Ruim' ) );
	check( is_wp_error( $r ) && 'mcp_guide_slug' === $r->get_error_code(), 'invalid slug refused' );
	$r = Guides::save_panel( array( 'guia' => 'novo-guia', 'nome' => 'Novo' ) );
	check( is_wp_error( $r ) && 'mcp_guide_incomplete' === $r->get_error_code(), 'new guide needs nome, descricao and conteudo' );

	// Tool com default false (salvar-guia) começa desligada e liga pelo painel.
	Catalog::define(
		'salvar-guia',
		array(
			'default'    => false,
			'permission' => '__return_true',
			'execute'    => '__return_true',
		)
	);
	function __return_true() { return true; }
	$item = Catalog::all()['site-mcp/salvar-guia'];
	check( false === $item['default'] && ! $item['destructive'], 'default exposed to the panel' );
	check( ! Control::is_enabled( 'site-mcp/salvar-guia', false, false ), 'off without a choice' );
	$GLOBALS['opts']['site_mcp_ferramentas'] = array( 'tools' => array( 'site-mcp/salvar-guia' => true ), 'post_types' => array() );
	set_static( '\SiteMcp\Control', 'cache', null );
	check( Control::is_enabled( 'site-mcp/salvar-guia', false, false ), 'on after the admin turns it on' );

	// Interruptores dos guias gravados pelo painel.
	Instructions::save( array( 'sobre' => "Site da <b>Clínica</b>\r\nGoiânia" ), array( 'servico' => array( 'descricao' => 'Serviços', 'instrucoes' => '' ), 'vazio' => array() ), array( 'woocommerce' => false ) );
	check( "Site da Clínica\nGoiânia" === Instructions::general()['sobre'], 'general text is plain, CRLF normalized' );
	check( array( 'servico' ) === array_keys( Instructions::type_overrides() ), 'empty type rows are not stored' );
	check( array( 'woocommerce' => false ) === Instructions::guide_switches(), 'guide switches stored' );

	echo "OK\n";
}
