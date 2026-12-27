<?php
/**
 * Envio de mídia por endereço temporário (preparar-envio-midia + PUT) com stubs mínimos do WordPress.
 *
 * Uso: php tests/envio_midia_test.php. Imprime "OK" ou a primeira asserção que
 * falhou. A gravação real na biblioteca fica para o teste ponta a ponta (e2e/).
 */

namespace SiteMcp {
	/** Config mínima: só o que Upload, Catalog e Control usam (a real fica em bootstrap.php). */
	final class Config {
		const SLUG = 'site-mcp';
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
		public function ability( string $short ): string { return 'site-mcp/' . $short; }
		public function route_namespace(): string { return 'site-mcp'; }
		public function is_active(): bool { return true; }
	}
}

namespace {
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'ABSPATH', sys_get_temp_dir() . '/site-mcp-envio-' . getmypid() . '/' );

	foreach ( array( 'wp-admin/includes', 'uploads' ) as $dir ) {
		if ( ! is_dir( ABSPATH . $dir ) ) {
			mkdir( ABSPATH . $dir, 0777, true );
		}
	}
	foreach ( array( 'file', 'media', 'image' ) as $file ) {
		file_put_contents( ABSPATH . "wp-admin/includes/{$file}.php", "<?php\n" );
	}

	$GLOBALS['opts']        = array();
	$GLOBALS['transients']  = array();
	$GLOBALS['user']        = 7;
	$GLOBALS['caps']        = array( 7 => array( 'upload_files', 'edit_post' ), 8 => array( 'edit_posts' ) );
	$GLOBALS['env']         = 'production';
	$GLOBALS['rest_base']   = 'https://site.test/wp-json/';
	$GLOBALS['ssl']         = true;
	$GLOBALS['posts']       = array( 50 => (object) array( 'ID' => 50 ) );
	$GLOBALS['attachments'] = array();
	$GLOBALS['meta']        = array();
	$GLOBALS['defines']     = array();

	class WP_Error {
		public $code; public $message; public $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
	class WP_REST_Request {}
	class WP_REST_Response {}
	class WP_User {
		public $ID; public $user_login;
		public function __construct( $id ) { $this->ID = $id; $this->user_login = 'user' . $id; }
		public function exists() { return $this->ID > 0; }
	}

	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function __( $s, $d = null ) { return $s; }
	function esc_html( $s ) { return $s; }
	function _doing_it_wrong( ...$a ) {}
	function add_action( $hook, $callback, ...$a ) {
		if ( 'site_mcp_define' === $hook ) {
			$GLOBALS['defines'][] = $callback;
		}
	}
	function add_filter( ...$a ) {}
	function do_action( ...$a ) {}
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function delete_option( $k ) {
		if ( ! array_key_exists( $k, $GLOBALS['opts'] ) ) {
			return false;
		}
		unset( $GLOBALS['opts'][ $k ] );
		return true;
	}
	function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
	function set_transient( $k, $v, $e = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_file_name( $s ) { return strtolower( preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $s ) ); }
	function wp_kses_post( $s ) { return strip_tags( (string) $s, '<a><strong><em>' ); }
	function wp_unslash( $v ) { return $v; }
	function wp_slash( $v ) { return $v; }
	function get_allowed_mime_types() {
		return array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp3|m4a|m4b' => 'audio/mpeg', 'pdf' => 'application/pdf', 'zip' => 'application/zip' );
	}
	function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
	function get_current_user_id() { return (int) $GLOBALS['user']; }
	function wp_get_current_user() { return new WP_User( (int) $GLOBALS['user'] ); }
	function wp_set_current_user( $id ) { $GLOBALS['user'] = (int) $id; return new WP_User( (int) $id ); }
	function current_user_can( $cap, ...$args ) { return in_array( $cap, $GLOBALS['caps'][ (int) $GLOBALS['user'] ] ?? array(), true ); }
	function user_can( $user, $cap ) { return in_array( $cap, $GLOBALS['caps'][ (int) $user->ID ] ?? array(), true ); }
	function get_userdata( $id ) { return isset( $GLOBALS['caps'][ (int) $id ] ) ? new WP_User( (int) $id ) : false; }
	function rest_url( $path = '' ) { return $GLOBALS['rest_base'] . ltrim( $path, '/' ); }
	function wp_get_environment_type() { return $GLOBALS['env']; }
	function is_ssl() { return $GLOBALS['ssl']; }
	function wp_date( $format, $ts = null ) { return gmdate( $format, $ts ?? time() ); }
	function wp_tempnam( $name = '' ) { return tempnam( sys_get_temp_dir(), 'mcp' ); }
	function wp_delete_file( $file ) { if ( is_file( $file ) ) { unlink( $file ); } }
	/** Como o core: tipo pela extensão do nome, dentro da lista recebida. */
	function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		foreach ( (array) $mimes as $exts => $mime ) {
			if ( in_array( $ext, explode( '|', $exts ), true ) ) {
				return array( 'ext' => $ext, 'type' => $mime, 'proper_filename' => false );
			}
		}
		return array( 'ext' => false, 'type' => false, 'proper_filename' => false );
	}
	/** Como o core: nome único na pasta de uploads, sem substituir arquivo existente. */
	function wp_handle_sideload( &$file, $overrides = false ) {
		$dir  = ABSPATH . 'uploads/';
		$name = $file['name'];
		$i    = 1;
		while ( file_exists( $dir . $name ) ) {
			$name = preg_replace( '/(\.[^.]+)$/', '-' . $i++ . '$1', $file['name'] );
		}
		rename( $file['tmp_name'], $dir . $name );
		return array( 'file' => $dir . $name, 'url' => 'https://site.test/wp-content/uploads/' . $name, 'type' => $file['type'] );
	}
	function wp_insert_attachment( $args, $file, $parent = 0, $wp_error = false ) {
		$id                              = 100 + count( $GLOBALS['attachments'] );
		$GLOBALS['attachments'][ $id ] = array_merge( $args, array( 'file' => $file, 'parent' => $parent ) );
		return $id;
	}
	function wp_generate_attachment_metadata( $id, $file ) { return array( 'file' => basename( $file ) ); }
	function wp_update_attachment_metadata( $id, $data ) { return true; }
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function wp_get_attachment_url( $id ) { return 'https://site.test/wp-content/uploads/' . basename( $GLOBALS['attachments'][ $id ]['file'] ); }

	function check( $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
	}

	function code( $result ): string {
		return is_wp_error( $result ) ? (string) $result->get_error_code() : 'ok';
	}

	require dirname( __DIR__ ) . '/includes/controle.php';
	require dirname( __DIR__ ) . '/includes/oauth.php';
	require dirname( __DIR__ ) . '/includes/abilities-envio-midia.php';

	use SiteMcp\Upload;

	foreach ( $GLOBALS['defines'] as $define ) {
		$define();
	}
	$r = new ReflectionProperty( '\SiteMcp\Catalog', 'tools' );
	if ( PHP_VERSION_ID < 80100 ) {
		$r->setAccessible( true );
	}
	$tool = $r->getValue()['preparar-envio-midia'];

	/** Interruptores do painel (e o cache deles). */
	function set_tools( array $tools ): void {
		$GLOBALS['opts']['site_mcp_ferramentas'] = array( 'tools' => $tools, 'post_types' => array() );
		$r = new ReflectionProperty( '\SiteMcp\Control', 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$r->setAccessible( true );
		}
		$r->setValue( null, null );
	}

	/** Zera opções, interruptores e usuário entre cenários. */
	function reset_state(): void {
		$GLOBALS['opts']       = array();
		$GLOBALS['transients'] = array();
		$GLOBALS['user']       = 7;
		$GLOBALS['env']        = 'production';
		$GLOBALS['rest_base']  = 'https://site.test/wp-json/';
		$GLOBALS['ssl']        = true;
		set_tools( array( 'site-mcp/preparar-envio-midia' => true ) );
	}

	/** Prepara um envio e devolve o token do endereço. */
	function prepare( string $body, array $input = array() ) {
		$result = Upload::prepare(
			array_merge(
				array(
					'file_name'  => 'capa.webp',
					'mime'       => 'image/webp',
					'size_bytes' => strlen( $body ),
					'sha256'     => hash( 'sha256', $body ),
				),
				$input
			)
		);
		return is_wp_error( $result ) ? $result : substr( $result['upload_url'], strrpos( $result['upload_url'], '/' ) + 1 );
	}

	/** Marca o envio pendente como vencido. */
	function expire_all(): void {
		foreach ( $GLOBALS['opts'] as $key => $value ) {
			if ( 0 === strpos( $key, 'site_mcp_envio_' ) && is_array( $value ) && isset( $value['hash'] ) ) {
				$GLOBALS['opts'][ $key ]['expires'] = time() - 1;
			}
		}
	}

	$webp  = base64_decode( 'UklGRiQAAABXRUJQVlA4IBgAAAAwAQCdASoBAAEAAwA0JaQAA3AA/vuUAAA=' );
	$frame = "\xFF\xFB\x90\x64" . str_repeat( "\x00", 413 );
	$mp3   = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat( $frame, 3 );
	$html  = '<!DOCTYPE html><html><body>oi</body></html>';
	$svg   = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';

	// Ferramenta: começa desligada, schema fechado, exige upload_files.
	set_tools( array() );
	check( ! \SiteMcp\Control::is_enabled( 'site-mcp/preparar-envio-midia', false, $tool['default'] ), 'off without a panel choice' );
	check( false === $tool['default'] && 'midia-menus' === $tool['group'], 'tool starts off in midia-menus' );
	check( false === $tool['input_schema']['additionalProperties'], 'closed input schema' );
	check( array( 'file_name', 'mime', 'size_bytes' ) === $tool['input_schema']['required'], 'required fields' );
	check( array( 'image/webp', 'image/png', 'image/jpeg', 'audio/mpeg' ) === $tool['input_schema']['properties']['mime']['enum'], 'default mime list' );
	reset_state();
	check( true === call_user_func( $tool['permission'], array() ), 'user with upload_files allowed' );
	$GLOBALS['user'] = 8;
	check( false === call_user_func( $tool['permission'], array() ), 'user without upload_files denied' );

	// Preparação: token aleatório, guardado só como hash, 10 minutos, comando pronto.
	reset_state();
	$result = Upload::prepare( array( 'file_name' => 'capa.webp', 'mime' => 'image/webp', 'size_bytes' => strlen( $webp ), 'sha256' => strtoupper( hash( 'sha256', $webp ) ), 'title' => 'Capa', 'alt' => 'Mesa com notebook', 'post_id' => 50 ) );
	check( is_array( $result ), 'prepare ok' );
	$token = substr( $result['upload_url'], strrpos( $result['upload_url'], '/' ) + 1 );
	check( 0 === strpos( $result['upload_url'], 'https://site.test/wp-json/site-mcp/v1/upload/' ), 'https upload url' );
	check( (bool) preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ), 'token has 32 random bytes (43 base64url chars)' );
	check( 600 === $result['expires_in'] && abs( strtotime( $result['expires_at'] ) - ( time() + 600 ) ) <= 2, 'valid for 10 minutes' );
	check( 'curl -X PUT --data-binary @\'capa.webp\' -H "Content-Type: image/webp" "' . $result['upload_url'] . '"' === $result['command'], 'ready curl command' );
	$stored = serialize( $GLOBALS['opts'] );
	check( false === strpos( $stored, $token ), 'raw token never stored' );
	check( isset( $GLOBALS['opts'][ 'site_mcp_envio_' . hash( 'sha256', $token ) ] ), 'stored by hash' );
	check( 'user7' === \SiteMcp\Control::get_log()[0]['user'] && false !== strpos( \SiteMcp\Control::get_log()[0]['summary'], 'site-mcp/preparar-envio-midia' ), 'prepare logged with tool' );

	// Envio certo: grava, aplica título, alt e post, e responde id, source_url, mime e size.
	$sent = Upload::receive( $token, 'image/webp', $webp );
	check( is_array( $sent ) && array( 'id', 'source_url', 'mime', 'size' ) === array_keys( $sent ), 'upload response shape' );
	check( 'image/webp' === $sent['mime'] && strlen( $webp ) === $sent['size'], 'upload mime and size' );
	check( 'Capa' === $GLOBALS['attachments'][ $sent['id'] ]['post_title'] && 50 === $GLOBALS['attachments'][ $sent['id'] ]['parent'], 'title and post applied' );
	check( 'Mesa com notebook' === $GLOBALS['meta'][ $sent['id'] ]['_wp_attachment_image_alt'], 'alt applied' );
	check( ! isset( $GLOBALS['opts'][ 'site_mcp_envio_' . hash( 'sha256', $token ) ] ), 'token deleted after use' );
	check( false !== strpos( \SiteMcp\Control::get_log()[0]['summary'], 'mídia ' . $sent['id'] ), 'upload logged' );

	// Token reutilizado.
	check( 'mcp_upload_used' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'reused token refused' );

	// Nunca substitui: mesmo nome vira outro arquivo.
	$again = Upload::receive( prepare( $webp ), 'image/webp', $webp );
	check( is_array( $again ) && $again['source_url'] !== $sent['source_url'], 'same name never overwrites' );

	// Token vencido (e consumido no primeiro PUT).
	reset_state();
	$token = prepare( $webp );
	expire_all();
	check( 'mcp_upload_expired' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'expired token refused' );
	check( 'mcp_upload_used' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'expired token consumed on first PUT' );

	// Token desconhecido ou malformado.
	check( 'mcp_upload_invalid' === code( Upload::receive( str_repeat( 'a', 43 ), 'image/webp', $webp ) ), 'unknown token refused' );
	check( 'mcp_upload_invalid' === code( Upload::receive( '../x', 'image/webp', $webp ) ), 'malformed token refused' );

	// Tamanho diferente do declarado: recusa e o token não vale mais.
	reset_state();
	$token = prepare( $webp );
	check( 'mcp_upload_size' === code( Upload::receive( $token, 'image/webp', $webp . 'x' ) ), 'size mismatch refused' );
	check( 'mcp_upload_used' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'token gone after error' );

	// sha256 diferente.
	$token = prepare( $webp, array( 'sha256' => str_repeat( 'a', 64 ) ) );
	check( 'mcp_upload_sha256' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'sha256 mismatch refused' );
	check( 'mcp_upload_sha256' === code( Upload::prepare( array( 'file_name' => 'a.webp', 'mime' => 'image/webp', 'size_bytes' => 10, 'sha256' => 'xyz' ) ) ), 'invalid sha256 refused' );

	// Content-Type do PUT diferente do declarado.
	$token = prepare( $webp );
	check( 'mcp_upload_content_type' === code( Upload::receive( $token, 'image/png', $webp ) ), 'content type mismatch refused' );
	$token = prepare( $webp );
	check( is_array( Upload::receive( $token, 'image/webp; charset=binary', $webp ) ), 'content type parameters ignored' );

	// Tipos proibidos: SVG, HTML, PHP, ZIP e extensão dupla.
	check( 'mcp_upload_type' === code( prepare( $svg, array( 'file_name' => 'logo.svg', 'mime' => 'image/svg+xml' ) ) ), 'svg mime refused' );
	check( 'mcp_upload_type' === code( prepare( $html, array( 'file_name' => 'pagina.html', 'mime' => 'text/html' ) ) ), 'html mime refused' );
	check( 'mcp_upload_type' === code( prepare( 'PK', array( 'file_name' => 'pacote.zip', 'mime' => 'application/zip' ) ) ), 'zip refused even if WordPress allows it' );
	check( 'mcp_upload_type' === code( prepare( $webp, array( 'file_name' => 'capa.php.webp' ) ) ), 'php double extension refused' );
	check( 'mcp_upload_type' === code( prepare( $webp, array( 'file_name' => 'capa.svg' ) ) ), 'svg extension refused' );
	check( 'mcp_upload_name' === code( prepare( $webp, array( 'file_name' => 'capa.final.webp' ) ) ), 'double extension refused' );
	check( 'mcp_upload_name' === code( prepare( $webp, array( 'file_name' => 'capa.png' ) ) ), 'extension must match mime' );
	check( 'mcp_upload_name' === code( prepare( $webp, array( 'file_name' => '../capa.webp' ) ) ), 'path refused' );
	check( 'mcp_upload_type' === code( prepare( $webp, array( 'mime' => 'application/pdf', 'file_name' => 'a.pdf' ) ) ), 'type outside panel list refused' );
	$token = prepare( $html );
	check( 'mcp_upload_type' === code( Upload::receive( $token, 'image/webp', $html ) ), 'html content declared as webp refused' );
	$token = prepare( $svg );
	check( 'mcp_upload_type' === code( Upload::receive( $token, 'image/webp', $svg ) ), 'svg content declared as webp refused' );
	$token = prepare( $mp3 );
	check( 'mcp_upload_type' === code( Upload::receive( $token, 'image/webp', $mp3 ) ), 'mp3 content declared as webp refused' );

	// MP3 de narração.
	$token = prepare( $mp3, array( 'file_name' => 'narracao.mp3', 'mime' => 'audio/mpeg' ) );
	$audio = Upload::receive( $token, 'audio/mpeg', $mp3 );
	check( is_array( $audio ) && 'audio/mpeg' === $audio['mime'], 'mp3 upload ok' );

	// Usuário sem upload_files no PUT.
	reset_state();
	$token              = prepare( $webp );
	$GLOBALS['caps'][7] = array( 'edit_posts' );
	check( 'mcp_upload_forbidden' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'user without upload_files refused at PUT' );
	$GLOBALS['caps'][7] = array( 'upload_files', 'edit_post' );

	// post_id sem permissão.
	check( 'mcp_upload_post' === code( prepare( $webp, array( 'post_id' => 999 ) ) ), 'unknown post refused' );

	// Teto de tamanho e limite por hora (configuráveis).
	reset_state();
	Upload::save_settings( array( 'image/webp', 'image/svg+xml' ), 1, 2 );
	check( array( 'image/webp' ) === Upload::settings()['types'], 'panel cannot enable svg' );
	check( 'mcp_upload_too_large' === code( prepare( $webp, array( 'size_bytes' => 1048577 ) ) ), 'size above limit refused' );
	check( 'ok' === code( prepare( $webp ) ) && 'ok' === code( prepare( $webp ) ), 'two uploads within limit' );
	check( 'mcp_upload_rate_limit' === code( prepare( $webp ) ), 'third upload in the hour refused' );
	$GLOBALS['user'] = 9;
	$GLOBALS['caps'][9] = array( 'upload_files' );
	check( 'ok' === code( prepare( $webp ) ), 'limit is per user' );
	check( 1 === Upload::save_settings( array(), 0, 0 )['max_mb'], 'limits clamped' );
	$none = prepare( $webp );
	check( 'mcp_upload_type' === code( $none ) && false !== strpos( $none->get_error_message(), 'Nenhum tipo' ), 'no type enabled refused with guidance' );

	// Só HTTPS.
	reset_state();
	$GLOBALS['rest_base'] = 'http://site.test/wp-json/';
	check( 'mcp_upload_https' === code( prepare( $webp ) ), 'http site refused' );
	$GLOBALS['env'] = 'local';
	check( 'ok' === code( prepare( $webp ) ), 'local environment allowed' );
	reset_state();
	$token          = prepare( $webp );
	$GLOBALS['ssl'] = false;
	check( 'mcp_upload_https' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'plain http PUT refused' );

	// Ferramenta desligada no painel: o endereço pendente para de valer.
	reset_state();
	$token = prepare( $webp );
	set_tools( array( 'site-mcp/preparar-envio-midia' => false ) );
	check( 'mcp_tool_disabled' === code( Upload::receive( $token, 'image/webp', $webp ) ), 'disabled tool refuses pending upload' );

	array_map( 'unlink', glob( ABSPATH . 'uploads/*' ) );
	echo "OK\n";
}
