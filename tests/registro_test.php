<?php
/**
 * Registro das gravações feitas pelas ferramentas antigas de conteúdo, termos e
 * mídia por URL (1.5.1+), e o limite do registro, com stubs em memória.
 *
 * Uso: php tests/registro_test.php. Imprime "OK" ou a primeira asserção que falhou.
 */

namespace SiteMcp {
	/** Config mínima: só o que Catalog e Control usam (a real fica em bootstrap.php). */
	final class Config {
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
		public function ability( string $short ): string { return 'site-mcp/' . $short; }
	}
	/** Só a constante que Content usa (a classe real fica em instrucoes.php). */
	final class Guides {
		const POST_TYPE = 'site_mcp_guia';
	}
}

namespace {
	define( 'ABSPATH', sys_get_temp_dir() . '/site-mcp-registro-' . getmypid() . '/' );
	if ( ! is_dir( ABSPATH . 'wp-admin/includes' ) ) {
		mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
	}
	foreach ( array( 'file', 'media', 'image' ) as $file ) {
		touch( ABSPATH . "wp-admin/includes/{$file}.php" );
	}

	$GLOBALS['opts']        = array();
	$GLOBALS['defines']     = array();
	$GLOBALS['user']        = 7;
	$GLOBALS['posts']       = array();
	$GLOBALS['meta']        = array();
	$GLOBALS['terms']       = array();
	$GLOBALS['attachments'] = array();

	class WP_Error {
		public $code; public $message;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
	class WP_Post {
		public $ID = 0; public $post_type = 'post'; public $post_title = ''; public $post_status = 'draft';
		public $post_name = ''; public $post_date = ''; public $post_modified = ''; public $post_author = 0;
		public $post_content = ''; public $post_excerpt = ''; public $post_parent = 0; public $menu_order = 0;
	}
	class WP_Post_Type {
		public $name; public $public = true; public $show_ui = true; public $cap;
		public function __construct( $name ) { $this->name = $name; $this->cap = (object) array( 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ); }
	}
	class WP_Query {}
	class WP_User {
		public $ID; public $user_login;
		public function __construct( $id ) { $this->ID = $id; $this->user_login = 'editor' . $id; }
		public function exists() { return $this->ID > 0; }
	}

	function check( $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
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
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function wp_get_current_user() { return new WP_User( (int) $GLOBALS['user'] ); }
	function get_current_user_id() { return (int) $GLOBALS['user']; }
	function current_user_can( ...$a ) { return true; }
	function wp_slash( $v ) { return $v; }
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_file_name( $s ) { return strtolower( preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $s ) ); }
	function wp_kses_post( $s ) { return (string) $s; }
	function wp_basename( $path ) { return basename( (string) $path ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function esc_url_raw( $url, $protocols = null ) { return 0 === strpos( (string) $url, 'https://' ) ? (string) $url : ''; }
	function wp_http_validate_url( $url ) { return $url; }
	function wp_delete_file( $file ) {}

	// Tipos, taxonomias e campos.
	function get_post_types( $args = array(), $output = 'names' ) { return array( 'post' => new WP_Post_Type( 'post' ), 'page' => new WP_Post_Type( 'page' ) ); }
	function get_post_type_object( $name ) { return in_array( $name, array( 'post', 'page' ), true ) ? new WP_Post_Type( $name ) : null; }
	function get_object_taxonomies( $type, $output = 'names' ) { return 'post' === $type ? array( 'category' => (object) array( 'show_ui' => true ) ) : array(); }
	function get_taxonomy( $name ) { return 'category' === $name ? (object) array( 'cap' => (object) array( 'assign_terms' => 'edit_posts', 'edit_terms' => 'manage_categories' ) ) : false; }
	function get_registered_meta_keys( $type, $sub = '' ) { return 'post' === $sub ? array( '_audio' => array( 'show_in_rest' => true, 'single' => true, 'type' => 'string' ) ) : array(); }

	// Posts em memória.
	function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
	function wp_insert_post( $arr, $wp_error = false ) {
		$post              = new WP_Post();
		$post->ID          = 10 + count( $GLOBALS['posts'] );
		$post->post_type   = $arr['post_type'];
		$post->post_title  = $arr['post_title'] ?? '';
		$post->post_status = $arr['post_status'] ?? 'draft';
		$GLOBALS['posts'][ $post->ID ] = $post;
		return $post->ID;
	}
	function wp_update_post( $arr, $wp_error = false ) {
		if ( isset( $arr['post_title'] ) && 'falha' === $arr['post_title'] ) {
			return new WP_Error( 'db_update_error', 'Falha' );
		}
		$post = $GLOBALS['posts'][ (int) $arr['ID'] ];
		foreach ( array( 'post_title', 'post_status', 'post_excerpt' ) as $field ) {
			if ( isset( $arr[ $field ] ) ) {
				$post->$field = $arr[ $field ];
			}
		}
		return $post->ID;
	}
	function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function get_post_meta( $id, $key = '', $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
	function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); return true; }
	function add_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $id ][ $key ] = $value; return true; }
	function wp_set_object_terms( $id, $terms, $taxonomy ) { return $terms; }
	function get_the_terms( $post, $taxonomy ) { return false; }
	function get_the_title( $post ) { return $post->post_title; }
	function get_the_author_meta( $field, $id ) { return 'Editor'; }
	function get_permalink( $post ) { return 'https://site.test/?p=' . $post->ID; }
	function get_page_template_slug( $post ) { return ''; }
	function get_edit_post_link( $id, $context = '' ) { return 'https://site.test/wp-admin/post.php?post=' . $id; }
	function get_post_thumbnail_id( $post ) { return 0; }
	function set_post_thumbnail( $post, $id ) { return true; }
	function delete_post_thumbnail( $post ) { return true; }
	function wp_attachment_is_image( $id ) { return false; }

	// Termos.
	function wp_insert_term( $name, $taxonomy, $args = array() ) {
		$id                       = 5 + count( $GLOBALS['terms'] );
		$GLOBALS['terms'][ $id ] = (object) array( 'term_id' => $id, 'name' => $name, 'slug' => strtolower( $name ) );
		return array( 'term_id' => $id, 'term_taxonomy_id' => $id );
	}
	function get_term( $id, $taxonomy = '' ) { return $GLOBALS['terms'][ (int) $id ]; }

	// Mídia por URL.
	function download_url( $url, $timeout = 300 ) { return tempnam( sys_get_temp_dir(), 'mcp' ); }
	function media_handle_sideload( $file, $post_id = 0, $desc = null ) {
		$id                              = 100 + count( $GLOBALS['attachments'] );
		$GLOBALS['attachments'][ $id ] = '/uploads/2026/12/' . $file['name'];
		$post                            = new WP_Post();
		$post->ID                        = $id;
		$post->post_type                 = 'attachment';
		$GLOBALS['posts'][ $id ]         = $post;
		return $id;
	}
	function get_attached_file( $id ) { return $GLOBALS['attachments'][ (int) $id ] ?? ''; }
	function wp_get_attachment_metadata( $id ) { return array(); }
	function get_post_mime_type( $id ) { return 'image/jpeg'; }
	function wp_get_attachment_url( $id ) { return 'https://site.test/wp-content' . ( $GLOBALS['attachments'][ (int) $id ] ?? '' ); }

	require dirname( __DIR__ ) . '/includes/controle.php';
	require dirname( __DIR__ ) . '/includes/abilities-conteudo.php';
	require dirname( __DIR__ ) . '/includes/abilities-midia-menus.php';

	use SiteMcp\Content;
	use SiteMcp\Control;

	foreach ( $GLOBALS['defines'] as $define ) {
		$define();
	}
	$r = new ReflectionProperty( '\SiteMcp\Catalog', 'tools' );
	if ( PHP_VERSION_ID < 80100 ) {
		$r->setAccessible( true );
	}
	$GLOBALS['tools'] = $r->getValue();

	function run( string $tool, array $input ) {
		return call_user_func( $GLOBALS['tools'][ $tool ]['execute'], $input );
	}

	/** Entradas do registro, da mais nova para a mais antiga. */
	function entries(): array {
		return Control::get_log();
	}

	// Texto dos campos enviados.
	check( 'title, meta._audio, terms.category' === Content::log_fields( array( 'id' => 1, 'title' => 'x', 'meta' => array( '_audio' => 'a' ), 'terms' => array( 'category' => array( 2 ) ) ) ), 'fields with meta and terms' );
	check( 'status draft → publish' === Content::log_fields( array( 'status' => 'publish' ), 'draft', 'publish' ), 'status transition' );
	check( 'status' === Content::log_fields( array( 'status' => 'draft' ), 'draft', 'draft' ), 'unchanged status is just the field' );
	check( '-' === Content::log_fields( array( 'id' => 3 ) ), 'no fields' );

	// criar-conteudo: item, status e campos, com o usuário.
	$created = run( 'criar-conteudo', array( 'post_type' => 'post', 'title' => 'Episódio 13', 'status' => 'draft', 'meta' => array( '_audio' => '{"id":9}' ) ) );
	check( 10 === $created['id'], 'post created' );
	$entry = entries()[0];
	check( 'MCP site-mcp/criar-conteudo: post 10 (Episódio 13) criado com status draft; campos: title, status, meta._audio' === $entry['summary'], 'create logged: ' . $entry['summary'] );
	check( 'editor7' === $entry['user'] && abs( time() - $entry['time'] ) < 5, 'create logged with user and time' );

	// Erro depois de criar: o post existe, e o registro diz isso.
	$failed = run( 'criar-conteudo', array( 'post_type' => 'post', 'title' => 'Sem campo', 'meta' => array( '_inexistente' => '1' ) ) );
	check( is_wp_error( $failed ) && isset( $GLOBALS['posts'][11] ), 'post created even when a field fails' );
	check( false !== strpos( entries()[0]['summary'], 'post 11 (Sem campo) criado' ) && false !== strpos( entries()[0]['summary'], '(erro depois de criar: mcp_invalid_meta)' ), 'partial create logged with error' );

	// atualizar-conteudo: campos e mudança de status.
	$count = count( entries() );
	run( 'atualizar-conteudo', array( 'id' => 10, 'title' => 'Episódio 13: novo', 'status' => 'publish' ) );
	check( 'MCP site-mcp/atualizar-conteudo: post 10 (Episódio 13: novo): title, status draft → publish' === entries()[0]['summary'], 'update logged: ' . entries()[0]['summary'] );
	check( $count + 1 === count( entries() ), 'one entry per update' );

	// Falha no wp_update_post: nada gravado, nada registrado.
	$count = count( entries() );
	check( is_wp_error( run( 'atualizar-conteudo', array( 'id' => 10, 'title' => 'falha' ) ) ), 'update error returned' );
	check( $count === count( entries() ), 'failed update not logged' );

	// Erro nos campos depois de atualizar o post.
	run( 'atualizar-conteudo', array( 'id' => 10, 'excerpt' => 'Resumo', 'meta' => array( '_inexistente' => '1' ) ) );
	check( 'MCP site-mcp/atualizar-conteudo: post 10 (Episódio 13: novo): excerpt, meta._inexistente (erro nos campos: mcp_invalid_meta)' === entries()[0]['summary'], 'partial update logged with error' );

	// Título longo e sem título.
	run( 'criar-conteudo', array( 'post_type' => 'page', 'title' => str_repeat( 'á', 120 ) ) );
	check( false !== strpos( entries()[0]['summary'], 'page 12 (' . str_repeat( 'á', 80 ) . ')' ), 'long title cut at 80 characters' );
	run( 'criar-conteudo', array( 'post_type' => 'page', 'title' => '<b></b>' ) );
	check( false !== strpos( entries()[0]['summary'], 'page 13 (sem título)' ), 'empty title labelled' );

	// criar-termo.
	run( 'criar-termo', array( 'taxonomy' => 'category', 'name' => 'Podcast' ) );
	check( 'MCP site-mcp/criar-termo: category 5 (Podcast) criado' === entries()[0]['summary'], 'term logged: ' . entries()[0]['summary'] );

	// enviar-midia-por-url: arquivo e só o domínio de origem.
	$media = run( 'enviar-midia-por-url', array( 'url' => 'https://cdn.example.com/a/capa.jpg?token=SEGREDO', 'post_id' => 10 ) );
	check( 100 === $media['id'], 'media created' );
	$summary = entries()[0]['summary'];
	check( 'MCP site-mcp/enviar-midia-por-url: mídia 100 (capa.jpg) baixada de cdn.example.com, anexada ao conteúdo 10' === $summary, 'media logged: ' . $summary );
	check( false === strpos( $summary, 'SEGREDO' ), 'url query never logged' );

	// Limite do registro: as últimas 500, da mais nova para a mais antiga.
	$GLOBALS['opts'] = array();
	for ( $i = 1; $i <= Control::LOG_LIMIT + 10; $i++ ) {
		Control::log( "entrada {$i}" );
	}
	check( 500 === Control::LOG_LIMIT && 500 === count( entries() ), 'log keeps 500 entries' );
	check( 'entrada 510' === entries()[0]['summary'] && 'entrada 11' === entries()[499]['summary'], 'newest first, oldest dropped' );

	echo "OK\n";
}
