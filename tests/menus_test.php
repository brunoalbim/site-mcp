<?php
/**
 * Gestão de menus pelo MCP com um WordPress de menus em memória.
 *
 * Uso: php tests/menus_test.php. Imprime "OK" ou a primeira asserção que
 * falhou. Não substitui o teste ponta a ponta em um WordPress real (e2e/).
 */

namespace SiteMcp {
	/** Config mínima: só o que Menus, Catalog e Control usam (a real fica em bootstrap.php). */
	final class Config {
		const SLUG = 'site-mcp';
		public static function get(): self { return new self(); }
		public function key( string $suffix ): string { return 'site_mcp_' . $suffix; }
		public function ability( string $short ): string { return 'site-mcp/' . $short; }
	}
}

namespace {
	define( 'ABSPATH', '/' );

	$GLOBALS['defines'] = array();
	$GLOBALS['opts']    = array();

	class WP_Error {
		public $code; public $message; public $data;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
	class WP_Term {
		public $term_id; public $term_taxonomy_id; public $name; public $slug; public $description = ''; public $parent = 0;
		public function __construct( $id, $name ) { $this->term_id = $id; $this->term_taxonomy_id = $id + 1000; $this->name = $name; $this->slug = strtolower( str_replace( ' ', '-', $name ) ); }
	}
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
	function do_action( $hook, ...$a ) { $GLOBALS['actions'][] = $hook; }
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_html_class( $s ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $s ); }
	function esc_url_raw( $u ) { return preg_match( '#^(https?://|/|\#)#', (string) $u ) ? (string) $u : ''; }
	function wp_slash( $v ) { return $v; }
	function wp_date( $format, $ts = null ) { return gmdate( $format, $ts ?? time() ); }
	function current_user_can( $cap, ...$a ) { return in_array( $cap, $GLOBALS['caps'], true ); }
	function wp_get_current_user() { return new WP_User( 7 ); }
	function clean_post_cache( $id ) { $GLOBALS['flushed'][] = 'post:' . $id; }
	function clean_term_cache( $id, $tax = '' ) { $GLOBALS['flushed'][] = 'term:' . $id; }
	function wp_cache_set_posts_last_changed() {}
	function wp_cache_set_terms_last_changed() {}

	// Conteúdo apontado pelos itens.
	function taxonomy_exists( $t ) { return 'category' === $t; }
	function post_type_exists( $t ) { return in_array( $t, array( 'page', 'post' ), true ); }
	function get_term( $id, $tax = '' ) { return $GLOBALS['terms'][ (int) $id ] ?? null; }
	function get_post( $id ) {
		$id = (int) $id;
		if ( isset( $GLOBALS['items'][ $id ] ) ) {
			return (object) array( 'ID' => $id, 'post_type' => 'nav_menu_item' );
		}
		return $GLOBALS['posts'][ $id ] ?? null;
	}

	// Menus e localizações.
	function wp_get_nav_menu_object( $id ) { return $GLOBALS['menus'][ (int) $id ] ?? false; }
	function wp_get_nav_menus() { return array_values( $GLOBALS['menus'] ); }
	function get_registered_nav_menus() { return $GLOBALS['registered']; }
	function get_nav_menu_locations() { return $GLOBALS['mods']['nav_menu_locations'] ?? array(); }
	function set_theme_mod( $k, $v ) { $GLOBALS['mods'][ $k ] = $v; }
	function wp_get_nav_menu_items( $id ) {
		return array_map( 'wp_setup_nav_menu_item', get_posts( array( 'tax_query' => array( array( 'terms' => $GLOBALS['menus'][ (int) $id ]->term_taxonomy_id ) ) ) ) );
	}
	function is_nav_menu_item( $id ) { return isset( $GLOBALS['items'][ (int) $id ] ); }
	function wp_create_nav_menu( $name ) {
		$id                       = $GLOBALS['next_menu']++;
		$GLOBALS['menus'][ $id ] = new WP_Term( $id, $name );
		return $id;
	}
	function wp_update_nav_menu_object( $id, $data ) { $GLOBALS['menus'][ $id ]->name = $data['menu-name']; return $id; }
	function wp_delete_nav_menu( $id ) {
		foreach ( $GLOBALS['items'] as $item_id => $item ) {
			if ( $item['menu'] === (int) $id ) {
				unset( $GLOBALS['items'][ $item_id ] );
			}
		}
		unset( $GLOBALS['menus'][ (int) $id ] );
		return true;
	}
	function get_posts( $args ) {
		$ttid = $args['tax_query'][0]['terms'];
		$out  = array();
		foreach ( $GLOBALS['items'] as $id => $item ) {
			if ( isset( $GLOBALS['menus'][ $item['menu'] ] ) && $GLOBALS['menus'][ $item['menu'] ]->term_taxonomy_id === $ttid ) {
				$out[] = $id;
			}
		}
		usort( $out, static function ( $a, $b ) { return $GLOBALS['items'][ $a ]['order'] <=> $GLOBALS['items'][ $b ]['order']; } );
		return array_map( static function ( $id ) { return (object) array( 'ID' => $id ); }, $out );
	}
	function wp_setup_nav_menu_item( $post ) {
		$i      = $GLOBALS['items'][ $post->ID ];
		$object = 'post_type' === $i['type'] ? ( $GLOBALS['posts'][ $i['object_id'] ] ?? null ) : ( 'taxonomy' === $i['type'] ? ( $GLOBALS['terms'][ $i['object_id'] ] ?? null ) : null );
		$title  = '' !== $i['label'] ? $i['label'] : ( $object ? ( $object->post_title ?? $object->name ) : '' );
		$item   = (object) array(
			'ID'               => $post->ID,
			'db_id'            => $post->ID,
			'post_title'       => $i['label'],
			'post_content'     => $i['description'],
			'post_excerpt'     => $i['attr_title'],
			'menu_order'       => $i['order'],
			'type'             => $i['type'],
			'object'           => $i['object'],
			'object_id'        => $i['object_id'],
			'menu_item_parent' => (string) $i['parent'],
			'url'              => 'custom' === $i['type'] ? $i['url'] : 'https://site.test/' . $i['object'] . '/' . $i['object_id'],
			'title'            => $title,
			'target'           => $i['target'],
			'classes'          => $i['classes'],
			'xfn'              => $i['xfn'],
		);
		if ( 'custom' !== $i['type'] && ! $object ) {
			$item->_invalid = true;
		}
		return $item;
	}
	/** Como o core: grava o item inteiro com os argumentos recebidos (o que faltar volta ao padrão). */
	function wp_update_nav_menu_item( $menu_id = 0, $item_id = 0, $data = array() ) {
		if ( $item_id && ! isset( $GLOBALS['items'][ $item_id ] ) ) {
			return new WP_Error( 'update_nav_menu_item_failed' );
		}
		if ( ! isset( $GLOBALS['menus'][ $menu_id ] ) ) {
			return new WP_Error( 'invalid_menu_id' );
		}
		$d = array_merge(
			array( 'menu-item-object-id' => 0, 'menu-item-object' => '', 'menu-item-parent-id' => 0, 'menu-item-position' => 0, 'menu-item-type' => 'custom', 'menu-item-title' => '', 'menu-item-url' => '', 'menu-item-description' => '', 'menu-item-attr-title' => '', 'menu-item-target' => '', 'menu-item-classes' => '', 'menu-item-xfn' => '' ),
			$data
		);
		$id  = $item_id ? $item_id : $GLOBALS['next_item']++;
		$pos = (int) $d['menu-item-position'];
		if ( 0 === $pos ) {
			$pos = 1;
			foreach ( $GLOBALS['items'] as $other ) {
				if ( $other['menu'] === $menu_id ) {
					$pos = max( $pos, $other['order'] + 1 );
				}
			}
		}
		$custom                  = 'custom' === $d['menu-item-type'];
		$GLOBALS['items'][ $id ] = array(
			'menu'        => $menu_id,
			'label'       => (string) $d['menu-item-title'],
			'type'        => $d['menu-item-type'],
			'object'      => $custom ? 'custom' : $d['menu-item-object'],
			'object_id'   => $custom ? $id : (int) $d['menu-item-object-id'],
			'url'         => $custom ? $d['menu-item-url'] : '',
			'parent'      => (int) $d['menu-item-parent-id'] === $id ? 0 : (int) $d['menu-item-parent-id'],
			'order'       => $pos,
			'target'      => $d['menu-item-target'],
			'classes'     => array_map( 'sanitize_html_class', explode( ' ', $d['menu-item-classes'] ) ),
			'description' => $d['menu-item-description'],
			'attr_title'  => $d['menu-item-attr-title'],
			'xfn'         => $d['menu-item-xfn'],
		);
		$GLOBALS['writes']++;
		return $id;
	}
	function wp_delete_post( $id, $force = false ) { unset( $GLOBALS['items'][ (int) $id ] ); $GLOBALS['writes']++; return true; }
	function update_post_meta( $id, $key, $value ) {
		if ( '_menu_item_menu_item_parent' === $key ) {
			$GLOBALS['items'][ (int) $id ]['parent'] = (int) $value;
		}
		$GLOBALS['writes']++;
		return true;
	}
	function wp_update_post( $post, $wp_error = false ) {
		if ( isset( $post['menu_order'] ) ) {
			$GLOBALS['items'][ (int) $post['ID'] ]['order'] = (int) $post['menu_order'];
		}
		$GLOBALS['writes']++;
		return (int) $post['ID'];
	}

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
	require dirname( __DIR__ ) . '/includes/abilities-midia-menus.php';
	require dirname( __DIR__ ) . '/includes/abilities-menus.php';

	use SiteMcp\MenuUtil;

	foreach ( $GLOBALS['defines'] as $define ) {
		$define();
	}
	$r = new ReflectionProperty( '\SiteMcp\Catalog', 'tools' );
	if ( PHP_VERSION_ID < 80100 ) {
		$r->setAccessible( true );
	}
	$tools = $r->getValue();

	function run( string $tool, array $input = array() ) {
		return call_user_func( $GLOBALS['tools'][ $tool ]['execute'], $input );
	}

	/** Site novo: duas páginas, uma categoria, duas localizações, nenhum menu. */
	function reset_site(): void {
		$GLOBALS['opts']       = array();
		$GLOBALS['caps']       = array( 'edit_theme_options' );
		$GLOBALS['menus']      = array();
		$GLOBALS['items']      = array();
		$GLOBALS['mods']       = array();
		$GLOBALS['registered'] = array( 'primary' => 'Menu principal', 'footer' => 'Rodapé' );
		$GLOBALS['posts']      = array(
			10 => (object) array( 'ID' => 10, 'post_type' => 'page', 'post_title' => 'Sobre', 'post_status' => 'publish' ),
			11 => (object) array( 'ID' => 11, 'post_type' => 'page', 'post_title' => 'Contato', 'post_status' => 'publish' ),
			12 => (object) array( 'ID' => 12, 'post_type' => 'page', 'post_title' => 'Antiga', 'post_status' => 'trash' ),
		);
		$GLOBALS['terms']      = array( 5 => (object) array( 'term_id' => 5, 'name' => 'Notícias' ) );
		$GLOBALS['next_menu']  = 1;
		$GLOBALS['next_item']  = 100;
		$GLOBALS['writes']     = 0;
		$GLOBALS['actions']    = array();
		$GLOBALS['flushed']    = array();
	}

	/** Pai e ordem de cada item, para comparar estados. */
	function shape( int $menu_id ): array {
		$out = array();
		foreach ( $GLOBALS['items'] as $id => $item ) {
			if ( $item['menu'] === $menu_id ) {
				$out[ $id ] = array( $item['parent'], $item['order'] );
			}
		}
		ksort( $out );
		return $out;
	}

	// Ferramentas: nomes, grupos, padrão no painel e schema fechado.
	$read    = array( 'listar-menus', 'ler-menu', 'listar-versoes-menu' );
	$write   = array( 'criar-menu', 'renomear-menu', 'atribuir-localizacao-menu', 'reordenar-menu' );
	$destroy = array( 'excluir-item-menu', 'excluir-menu', 'restaurar-menu' );
	foreach ( array_merge( $read, $write, $destroy, array( 'salvar-item-menu' ) ) as $name ) {
		check( isset( $tools[ $name ] ), "tool {$name} defined" );
		check( false === $tools[ $name ]['input_schema']['additionalProperties'], "{$name} has closed schema" );
	}
	foreach ( $read as $name ) {
		check( $tools[ $name ]['readonly'] && null === $tools[ $name ]['default'] && 'midia-menus' === $tools[ $name ]['group'], "{$name} is read-only and on" );
	}
	foreach ( $write as $name ) {
		check( false === $tools[ $name ]['default'] && 'midia-menus' === $tools[ $name ]['group'], "{$name} starts off" );
	}
	foreach ( $destroy as $name ) {
		check( $tools[ $name ]['destructive'] && 'menus-exclusao' === $tools[ $name ]['group'], "{$name} destructive and in its own group" );
		check( ! \SiteMcp\Control::is_enabled( 'site-mcp/' . $name, true, $tools[ $name ]['default'] ), "{$name} off by default" );
	}
	check( null === $tools['salvar-item-menu']['default'], 'salvar-item-menu keeps its default' );
	check( false === $tools['reordenar-menu']['input_schema']['properties']['items']['items']['additionalProperties'], 'reorder entries closed' );

	// Usuário sem edit_theme_options.
	reset_site();
	$GLOBALS['caps'] = array( 'edit_posts', 'upload_files' );
	foreach ( array_merge( $read, $write, $destroy, array( 'salvar-item-menu' ) ) as $name ) {
		check( false === call_user_func( $tools[ $name ]['permission'], array() ), "{$name} denied without edit_theme_options" );
	}
	$GLOBALS['caps'] = array( 'edit_theme_options' );
	check( true === call_user_func( $tools['ler-menu']['permission'], array() ), 'allowed with edit_theme_options' );

	// Funções puras: árvore, descendentes, ordem e versões.
	$tree = MenuUtil::tree(
		array(
			array( 'id' => 1, 'parent' => 0, 'position' => 2 ),
			array( 'id' => 2, 'parent' => 0, 'position' => 1 ),
			array( 'id' => 3, 'parent' => 1, 'position' => 1 ),
			array( 'id' => 4, 'parent' => 99, 'position' => 3 ),
		)
	);
	check( array( 2, 1, 4 ) === array_column( $tree, 'id' ) && 3 === $tree[1]['children'][0]['id'], 'tree sorted, orphan at root' );
	check( array( 3, 5 ) === MenuUtil::descendants( array( 1 => 0, 3 => 1, 5 => 3, 6 => 0 ), 1 ), 'descendants' );
	$plan = MenuUtil::plan_order( array( 1, 2, 3 ), array( array( 'item_id' => 3, 'parent' => 0, 'position' => 1 ), array( 'item_id' => 1, 'parent' => 3, 'position' => 1 ), array( 'item_id' => 2, 'parent' => 0, 'position' => 2 ) ) );
	check( array( 3 => array( 'parent' => 0, 'menu_order' => 1 ), 1 => array( 'parent' => 3, 'menu_order' => 2 ), 2 => array( 'parent' => 0, 'menu_order' => 3 ) ) === $plan, 'depth-first order' );
	$cycle = MenuUtil::plan_order( array( 1, 2, 3 ), array( array( 'item_id' => 1, 'parent' => 3, 'position' => 1 ), array( 'item_id' => 2, 'parent' => 1, 'position' => 1 ), array( 'item_id' => 3, 'parent' => 2, 'position' => 1 ) ) );
	check( 'mcp_menu_cycle' === $cycle['error'], 'cycle detected' );
	check( 'mcp_menu_cycle' === MenuUtil::plan_order( array( 1 ), array( array( 'item_id' => 1, 'parent' => 1, 'position' => 1 ) ) )['error'], 'self parent detected' );
	check( 'mcp_menu_parent' === MenuUtil::plan_order( array( 1, 2 ), array( array( 'item_id' => 1, 'parent' => 0, 'position' => 1 ), array( 'item_id' => 2, 'parent' => 9, 'position' => 1 ) ) )['error'], 'missing parent detected' );
	check( 'mcp_menu_incomplete' === MenuUtil::plan_order( array( 1, 2 ), array( array( 'item_id' => 1, 'parent' => 0, 'position' => 1 ) ) )['error'], 'incomplete list detected' );
	check( 'mcp_menu_duplicate' === MenuUtil::plan_order( array( 1 ), array( array( 'item_id' => 1, 'parent' => 0, 'position' => 1 ), array( 'item_id' => 1, 'parent' => 0, 'position' => 2 ) ) )['error'], 'duplicate detected' );
	check( 'mcp_menu_item_other_menu' === MenuUtil::plan_order( array( 1 ), array( array( 'item_id' => 1, 'parent' => 0, 'position' => 1 ), array( 'item_id' => 8, 'parent' => 0, 'position' => 2 ) ), array( 8 ) )['error'], 'foreign item detected' );
	$store = array();
	for ( $i = 0; $i < 12; $i++ ) {
		$store = MenuUtil::push_version( $store, array( 'n' => $i ), 10 );
	}
	check( 10 === count( $store['versions'] ) && 12 === $store['versions'][0]['id'] && 3 === $store['versions'][9]['id'], 'keeps the last 10 versions' );
	check( array( 'base' => 'primary', 'language' => 'en' ) === MenuUtil::location_language( 'primary___en', array( 'pt', 'en' ), 'pt' ), 'language location' );
	check( array( 'base' => 'primary', 'language' => 'pt' ) === MenuUtil::location_language( 'primary', array( 'pt', 'en' ), 'pt' ), 'default language location' );

	// Fluxo completo: criar, adicionar página, categoria e URL, aninhar, reordenar, ligar, renomear.
	reset_site();
	$menu = run( 'criar-menu', array( 'name' => 'Principal' ) );
	check( 1 === $menu['id'] && 'Principal' === $menu['name'], 'menu created' );
	check( 'mcp_menu_exists' === code( run( 'criar-menu', array( 'name' => 'principal' ) ) ), 'duplicate name refused' );
	$about = run( 'salvar-item-menu', array( 'menu_id' => 1, 'object' => 'page', 'object_id' => 10, 'classes' => array( 'destaque', 'x<y' ), 'descricao' => 'Quem somos', 'attr_title' => 'Sobre nós', 'xfn' => 'nofollow' ) );
	check( 'post_type' === $about['type'] && 'Sobre' === $about['title'] && array( 'destaque', 'xy' ) === $about['classes'], 'page item with classes' );
	check( 'Quem somos' === $about['descricao'] && 'Sobre nós' === $about['attr_title'] && 'nofollow' === $about['xfn'] && $about['version_id'] > 0, 'description, attr_title, xfn and version' );
	$news = run( 'salvar-item-menu', array( 'menu_id' => 1, 'object' => 'category', 'object_id' => 5 ) );
	check( 'taxonomy' === $news['type'] && 'Notícias' === $news['title'], 'category item' );
	$blog = run( 'salvar-item-menu', array( 'menu_id' => 1, 'url' => 'https://blog.site.test/', 'title' => 'Blog', 'target' => '_blank' ) );
	check( 'custom' === $blog['type'] && 'https://blog.site.test/' === $blog['url'], 'custom url item' );
	check( 'mcp_menu_object' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'object' => 'page', 'object_id' => 999 ) ) ), 'missing page refused' );
	check( 'mcp_menu_object' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'object' => 'page', 'object_id' => 12 ) ) ), 'trashed page refused' );
	check( 'mcp_menu_item_target' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'title' => 'Sem destino' ) ) ), 'item needs a target' );
	check( 'mcp_menu_parent' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'item_id' => $news['id'], 'parent' => 999 ) ) ), 'unknown parent refused' );

	// Aninhar Notícias em Sobre: só o item citado muda; classes e descrição continuam.
	$before = shape( 1 );
	$nested = run( 'salvar-item-menu', array( 'menu_id' => 1, 'item_id' => $news['id'], 'parent' => $about['id'] ) );
	check( $about['id'] === $nested['parent'], 'item nested' );
	$after = shape( 1 );
	unset( $before[ $news['id'] ], $after[ $news['id'] ] );
	check( $before === $after, 'saving an item never touches the others' );
	run( 'salvar-item-menu', array( 'menu_id' => 1, 'item_id' => $about['id'], 'title' => 'Quem somos' ) );
	$about_now = $GLOBALS['items'][ $about['id'] ];
	check( array( 'destaque', 'xy' ) === $about_now['classes'] && 'Quem somos' === $about_now['description'] && 'nofollow' === $about_now['xfn'], 'update keeps classes, description and xfn' );
	check( 'mcp_menu_cycle' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'item_id' => $about['id'], 'parent' => $news['id'] ) ) ), 'nesting under a child refused' );
	check( in_array( 'wp_update_nav_menu', $GLOBALS['actions'], true ) && in_array( 'term:1', $GLOBALS['flushed'], true ), 'menu cache cleared' );

	// Item de outro menu.
	run( 'criar-menu', array( 'name' => 'Rodapé' ) );
	$other = run( 'salvar-item-menu', array( 'menu_id' => 2, 'object' => 'page', 'object_id' => 11 ) );
	check( 'mcp_menu_item_other_menu' === code( run( 'salvar-item-menu', array( 'menu_id' => 1, 'item_id' => $other['id'], 'title' => 'x' ) ) ), 'save refuses item of another menu' );
	check( 2 === $GLOBALS['items'][ $other['id'] ]['menu'], 'other menu item untouched' );
	check( 'mcp_menu_item_other_menu' === code( run( 'excluir-item-menu', array( 'menu_id' => 1, 'item_id' => $other['id'] ) ) ), 'delete refuses item of another menu' );

	// Reordenar: lista inválida não grava nada.
	$writes = $GLOBALS['writes'];
	$state  = shape( 1 );
	$bad    = array(
		array( 'item_id' => $about['id'], 'parent' => $news['id'], 'position' => 1 ),
		array( 'item_id' => $news['id'], 'parent' => $about['id'], 'position' => 1 ),
		array( 'item_id' => $blog['id'], 'parent' => 0, 'position' => 1 ),
	);
	check( 'mcp_menu_cycle' === code( run( 'reordenar-menu', array( 'menu_id' => 1, 'items' => $bad ) ) ), 'reorder cycle refused' );
	$foreign = array(
		array( 'item_id' => $about['id'], 'parent' => 0, 'position' => 1 ),
		array( 'item_id' => $news['id'], 'parent' => 0, 'position' => 2 ),
		array( 'item_id' => $blog['id'], 'parent' => 0, 'position' => 3 ),
		array( 'item_id' => $other['id'], 'parent' => 0, 'position' => 4 ),
	);
	check( 'mcp_menu_item_other_menu' === code( run( 'reordenar-menu', array( 'menu_id' => 1, 'items' => $foreign ) ) ), 'reorder refuses item of another menu' );
	check( 'mcp_menu_parent' === code( run( 'reordenar-menu', array( 'menu_id' => 1, 'items' => array( array( 'item_id' => $about['id'], 'parent' => 0, 'position' => 1 ), array( 'item_id' => $news['id'], 'parent' => 555, 'position' => 1 ), array( 'item_id' => $blog['id'], 'parent' => 0, 'position' => 2 ) ) ) ) ), 'reorder refuses missing parent' );
	check( 'mcp_menu_incomplete' === code( run( 'reordenar-menu', array( 'menu_id' => 1, 'items' => array( array( 'item_id' => $about['id'], 'parent' => 0, 'position' => 1 ) ) ) ) ), 'reorder needs the full list' );
	check( $writes === $GLOBALS['writes'] && $state === shape( 1 ), 'nothing changes when reorder fails' );

	// Reordenar certo: Blog primeiro, Notícias sobe para a raiz no fim.
	$ok = run(
		'reordenar-menu',
		array(
			'menu_id' => 1,
			'items'   => array(
				array( 'item_id' => $blog['id'], 'parent' => 0, 'position' => 1 ),
				array( 'item_id' => $about['id'], 'parent' => 0, 'position' => 2 ),
				array( 'item_id' => $news['id'], 'parent' => 0, 'position' => 3 ),
			),
		)
	);
	check( array( $blog['id'], $about['id'], $news['id'] ) === array_column( $ok['items'], 'id' ) && $ok['version_id'] > 0, 'reorder applied with version' );
	$expected = array( $blog['id'] => array( 0, 1 ), $about['id'] => array( 0, 2 ), $news['id'] => array( 0, 3 ) );
	ksort( $expected );
	check( $expected === shape( 1 ), 'reorder stored' );

	// Localizações: ligar, localização inexistente, desligar.
	$loc = run( 'atribuir-localizacao-menu', array( 'location' => 'primary', 'menu_id' => 1 ) );
	check( 'primary' === $loc['location'] && 1 === $loc['menu_id'] && 0 === $loc['previous_menu_id'], 'location assigned' );
	check( 'mcp_menu_location' === code( run( 'atribuir-localizacao-menu', array( 'location' => 'sidebar', 'menu_id' => 1 ) ) ), 'unknown location refused' );
	check( 'mcp_menu_language' === code( run( 'atribuir-localizacao-menu', array( 'location' => 'primary', 'menu_id' => 1, 'idioma' => 'en' ) ) ), 'language needs WP Site Lang' );
	check( 'mcp_menu_not_found' === code( run( 'atribuir-localizacao-menu', array( 'location' => 'footer', 'menu_id' => 99 ) ) ), 'unknown menu refused' );
	$read_menu = run( 'ler-menu', array( 'location' => 'primary' ) );
	check( 1 === $read_menu['id'] && array( 'primary' ) === array_column( $read_menu['locations'], 'location' ), 'read menu by location' );
	check( 'Sobre nós' === $read_menu['items'][1]['attr_title'] && ! isset( $read_menu['items'][1]['label'] ), 'read menu fields' );

	// Renomear.
	$renamed = run( 'renomear-menu', array( 'menu_id' => 1, 'name' => 'Navegação' ) );
	check( 'Navegação' === $GLOBALS['menus'][1]->name && 'Principal' === $renamed['previous'] && $renamed['version_id'] > 0, 'menu renamed' );
	check( 'mcp_menu_exists' === code( run( 'renomear-menu', array( 'menu_id' => 1, 'name' => 'Rodapé' ) ) ), 'rename to a used name refused' );

	// Excluir item com filhos: sem escolha recusa; "subir" e "excluir".
	$child = run( 'salvar-item-menu', array( 'menu_id' => 1, 'url' => '/equipe/', 'title' => 'Equipe', 'parent' => $about['id'] ) );
	$grand = run( 'salvar-item-menu', array( 'menu_id' => 1, 'url' => '/equipe/ana/', 'title' => 'Ana', 'parent' => $child['id'] ) );
	check( 'mcp_menu_item_children' === code( run( 'excluir-item-menu', array( 'menu_id' => 1, 'item_id' => $about['id'] ) ) ), 'delete with children needs a choice' );
	check( isset( $GLOBALS['items'][ $about['id'] ] ), 'nothing deleted without the choice' );
	$up = run( 'excluir-item-menu', array( 'menu_id' => 1, 'item_id' => $about['id'], 'filhos' => 'subir' ) );
	check( array( $about['id'] ) === $up['deleted'] && array( $child['id'] ) === $up['moved_up'], 'children moved up' );
	check( 0 === $GLOBALS['items'][ $child['id'] ]['parent'] && $child['id'] === $GLOBALS['items'][ $grand['id'] ]['parent'], 'only direct children change parent' );
	$restore_to = $up['version_id'];
	$sub        = run( 'excluir-item-menu', array( 'menu_id' => 1, 'item_id' => $child['id'], 'filhos' => 'excluir' ) );
	check( array( $child['id'], $grand['id'] ) === $sub['deleted'] && ! isset( $GLOBALS['items'][ $grand['id'] ] ), 'subtree deleted' );
	check( 'ok' === code( run( 'excluir-item-menu', array( 'menu_id' => 1, 'item_id' => $blog['id'] ) ) ), 'leaf deleted without choice' );

	// Restaurar a versão de antes da primeira exclusão.
	$versions = run( 'listar-versoes-menu', array( 'menu_id' => 1 ) );
	check( $versions['exists'] && count( $versions['versions'] ) <= 10 && $versions['versions'][0]['version_id'] > $restore_to, 'versions listed newest first' );
	$restored = run( 'restaurar-menu', array( 'menu_id' => 1, 'version_id' => $restore_to ) );
	check( ! $restored['recreated'] && $restored['version_id'] > 0, 'restore keeps menu and saves a backup' );
	check( array( 'primary' ) === $restored['locations'] && array() === $restored['locations_assigned'], 'restore reports where the menu is, without touching locations' );
	$map = (array) $restored['id_map'];
	check( $news['id'] === $map[ $news['id'] ] && $about['id'] !== $map[ $about['id'] ] && isset( $GLOBALS['items'][ $map[ $about['id'] ] ] ), 'surviving items keep the ID, deleted ones come back' );
	$titles = array();
	foreach ( shape( 1 ) as $id => $row ) {
		$titles[] = wp_setup_nav_menu_item( (object) array( 'ID' => $id ) )->title;
	}
	sort( $titles );
	check( array( 'Ana', 'Blog', 'Equipe', 'Notícias', 'Quem somos' ) === $titles, 'restore brings back the structure' );
	$tree   = run( 'ler-menu', array( 'menu_id' => 1 ) )['items'];
	$about2 = $tree[1];
	check( array( 'Blog', 'Quem somos', 'Notícias' ) === array_column( $tree, 'title' ), 'restore brings back the order' );
	check( 'Equipe' === $about2['children'][0]['title'] && 'Ana' === $about2['children'][0]['children'][0]['title'], 'restore rebuilds nesting' );
	check( array( 'destaque', 'xy' ) === $about2['classes'], 'restore keeps classes' );
	check( 'mcp_menu_version_not_found' === code( run( 'restaurar-menu', array( 'menu_id' => 1, 'version_id' => 9999 ) ) ), 'unknown version refused' );
	check( 10 >= count( menu_versions( 1 ) ), 'never more than 10 versions' );

	// Excluir menu: recusa sem force enquanto ligado; com force, exclui e guarda versão; restaurar recria.
	check( 'mcp_menu_in_use' === code( run( 'excluir-menu', array( 'menu_id' => 1 ) ) ) && isset( $GLOBALS['menus'][1] ), 'delete refused while in a location' );
	$deleted = run( 'excluir-menu', array( 'menu_id' => 1, 'force' => true ) );
	check( ! isset( $GLOBALS['menus'][1] ) && array( 'primary' ) === $deleted['locations_cleared'] && 0 === $GLOBALS['mods']['nav_menu_locations']['primary'], 'forced delete clears location' );
	check( 'ok' === code( run( 'excluir-menu', array( 'menu_id' => 2 ) ) ), 'unassigned menu deleted without force' );
	$back = run( 'restaurar-menu', array( 'menu_id' => 1, 'version_id' => $deleted['version_id'] ) );
	check( $back['recreated'] && 'Navegação' === $back['name'] && array( 'primary' ) === $back['locations'] && array( 'primary' ) === $back['locations_assigned'], 'deleted menu recreated in its free location' );
	check( $back['menu_id'] === $GLOBALS['mods']['nav_menu_locations']['primary'] && 5 === count( shape( $back['menu_id'] ) ), 'recreated menu has items and location' );
	check( count( menu_versions( $back['menu_id'] ) ) > 0 && ! menu_versions( 1 ), 'versions follow the recreated menu' );

	// WP Site Lang: localizações por idioma.
	if ( ! function_exists( 'wpsl_languages' ) ) {
		function wpsl_languages() { return array( 'pt' => array(), 'en' => array() ); }
		function wpsl_default_language() { return 'pt'; }
	}
	$GLOBALS['registered']['primary___en'] = 'Menu principal (English)';
	$en = run( 'atribuir-localizacao-menu', array( 'location' => 'primary', 'menu_id' => $back['menu_id'], 'idioma' => 'en' ) );
	check( 'primary___en' === $en['location'] && 'en' === $en['idioma'] && 'primary' === $en['base'], 'language location assigned' );
	check( 'primary' === run( 'atribuir-localizacao-menu', array( 'location' => 'primary', 'menu_id' => $back['menu_id'], 'idioma' => 'pt' ) )['location'], 'default language is the base location' );
	check( 'mcp_menu_location' === code( run( 'atribuir-localizacao-menu', array( 'location' => 'footer', 'menu_id' => $back['menu_id'], 'idioma' => 'en' ) ) ), 'missing language location refused' );
	check( 'mcp_menu_language' === code( run( 'atribuir-localizacao-menu', array( 'location' => 'primary', 'menu_id' => $back['menu_id'], 'idioma' => 'es' ) ) ), 'unknown language refused' );
	$langs = array_column( run( 'listar-menus' )['locations'], 'idioma', 'location' );
	check( 'en' === $langs['primary___en'] && 'pt' === $langs['primary'], 'locations show the language' );
	check( 'mcp_menu_in_use' === code( run( 'excluir-menu', array( 'menu_id' => $back['menu_id'] ) ) ), 'language location also blocks delete' );

	// Registro: usuário, ferramenta e objeto.
	$log = \SiteMcp\Control::get_log();
	check( 'user7' === $log[0]['user'] && false !== strpos( $log[0]['summary'], 'site-mcp/atribuir-localizacao-menu' ), 'writes logged with user and tool' );

	echo "OK\n";

	function menu_versions( int $menu_id ): array {
		return \SiteMcp\Menus::versions( $menu_id );
	}
}
