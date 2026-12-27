<?php
/**
 * Tools de menus (1.5.0+: gestão completa).
 *
 * Lê, cria, renomeia e liga menus às localizações do tema, salva e reordena
 * itens e, nas ferramentas que começam desligadas, exclui itens e menus e
 * restaura versões. Não cria localizações: elas vêm do tema
 * (register_nav_menus()) e, com o WP Site Lang, uma cópia por idioma.
 *
 * Proteções:
 * - antes de toda gravação num menu (itens, ordem, nome, exclusão), uma cópia
 *   da estrutura anterior vai para as versões do menu (as últimas 10) e o id da
 *   cópia volta na resposta; restaurar-menu aplica uma delas;
 * - cada ferramenta mexe só no que a chamada cita: salvar-item-menu não
 *   reordena os outros itens, e um item de outro menu é recusado;
 * - reordenar-menu valida a lista inteira antes de gravar (itens do menu, sem
 *   ciclo, sem pai inexistente): com erro, nada muda;
 * - toda gravação limpa o cache do menu e fica no registro do painel.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Funções puras de menus (sem WordPress), testadas em tests/menus_test.php.
 */
final class MenuUtil {

	/**
	 * Árvore a partir da lista plana, com os irmãos na ordem de position.
	 * Item com pai fora da lista fica na raiz.
	 *
	 * @param array[] $items Itens com id, parent e position.
	 * @return array[] Itens da raiz, cada um com children.
	 */
	public static function tree( array $items ): array {
		$by_parent = array();
		$ids       = array();
		foreach ( $items as $item ) {
			$ids[ (int) $item['id'] ] = true;
		}
		foreach ( self::sorted( $items ) as $item ) {
			$parent                 = isset( $ids[ (int) $item['parent'] ] ) && (int) $item['parent'] !== (int) $item['id'] ? (int) $item['parent'] : 0;
			$by_parent[ $parent ][] = $item;
		}
		$build = static function ( int $parent, array $seen ) use ( &$build, $by_parent ): array {
			$out = array();
			foreach ( isset( $by_parent[ $parent ] ) ? $by_parent[ $parent ] : array() as $item ) {
				$id = (int) $item['id'];
				if ( isset( $seen[ $id ] ) ) {
					continue; // Ciclo gravado no banco: o item já está mais acima.
				}
				$item['children'] = $build( $id, $seen + array( $id => true ) );
				$out[]            = $item;
			}
			return $out;
		};
		return $build( 0, array() );
	}

	/**
	 * Ordena por position e, no empate, pela ordem recebida.
	 *
	 * @param array[] $items Itens com position.
	 * @return array[]
	 */
	public static function sorted( array $items ): array {
		$index = 0;
		foreach ( $items as $key => $item ) {
			$items[ $key ]['__i'] = $index++;
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return array( (int) $a['position'], $a['__i'] ) <=> array( (int) $b['position'], $b['__i'] );
			}
		);
		foreach ( $items as $key => $item ) {
			unset( $items[ $key ]['__i'] );
		}
		return $items;
	}

	/**
	 * IDs de todos os descendentes de um item.
	 *
	 * @param array<int, int> $parents ID do item => ID do pai.
	 * @return int[]
	 */
	public static function descendants( array $parents, int $id ): array {
		$out   = array();
		$queue = array( $id );
		while ( $queue ) {
			$current = array_shift( $queue );
			foreach ( $parents as $child => $parent ) {
				if ( (int) $parent === $current && ! in_array( (int) $child, $out, true ) && (int) $child !== $id ) {
					$out[]   = (int) $child;
					$queue[] = (int) $child;
				}
			}
		}
		return $out;
	}

	/**
	 * Valida a lista completa de reordenar-menu e calcula a ordem final.
	 *
	 * @param int[]   $menu_ids Itens que o menu tem hoje.
	 * @param array[] $entries  Lista recebida: item_id, parent, position.
	 * @param int[]   $foreign  Itens citados que são de outro menu.
	 * @return array<int, array{parent: int, menu_order: int}>|array{error: string, message: string}
	 *         Ordem por item (menu_order de 1 a N, em profundidade) ou o erro.
	 */
	public static function plan_order( array $menu_ids, array $entries, array $foreign = array() ): array {
		$menu_ids = array_map( 'intval', $menu_ids );
		$parents  = array();
		$list     = array();
		foreach ( $entries as $entry ) {
			$id = isset( $entry['item_id'] ) ? (int) $entry['item_id'] : 0;
			if ( isset( $parents[ $id ] ) ) {
				/* translators: %d: ID do item. */
				return self::fail( 'mcp_menu_duplicate', sprintf( __( 'O item %d aparece mais de uma vez na lista.', 'site-mcp' ), $id ) );
			}
			if ( ! in_array( $id, $menu_ids, true ) ) {
				return in_array( $id, array_map( 'intval', $foreign ), true )
					/* translators: %d: ID do item. */
					? self::fail( 'mcp_menu_item_other_menu', sprintf( __( 'O item %d é de outro menu.', 'site-mcp' ), $id ) )
					/* translators: %d: ID do item. */
					: self::fail( 'mcp_menu_item_not_found', sprintf( __( 'O item %d não existe neste menu.', 'site-mcp' ), $id ) );
			}
			$parents[ $id ] = isset( $entry['parent'] ) ? (int) $entry['parent'] : 0;
			$list[]         = array(
				'id'       => $id,
				'parent'   => $parents[ $id ],
				'position' => isset( $entry['position'] ) ? (int) $entry['position'] : 0,
			);
		}
		$missing = array_diff( $menu_ids, array_keys( $parents ) );
		if ( $missing ) {
			/* translators: %s: IDs. */
			return self::fail( 'mcp_menu_incomplete', sprintf( __( 'Envie a lista completa do menu: faltam os itens %s.', 'site-mcp' ), implode( ', ', $missing ) ) );
		}
		foreach ( $parents as $id => $parent ) {
			if ( $parent === $id ) {
				/* translators: %d: ID do item. */
				return self::fail( 'mcp_menu_cycle', sprintf( __( 'O item %d não pode ser pai dele mesmo.', 'site-mcp' ), $id ) );
			}
			if ( 0 !== $parent && ! isset( $parents[ $parent ] ) ) {
				/* translators: 1: ID do item, 2: ID do pai. */
				return self::fail( 'mcp_menu_parent', sprintf( __( 'O pai %2$d do item %1$d não está no menu.', 'site-mcp' ), $id, $parent ) );
			}
		}
		foreach ( array_keys( $parents ) as $id ) {
			$seen    = array( $id => true );
			$current = $parents[ $id ];
			while ( 0 !== $current ) {
				if ( isset( $seen[ $current ] ) ) {
					/* translators: %d: ID do item. */
					return self::fail( 'mcp_menu_cycle', sprintf( __( 'A lista forma um ciclo: o item %d acaba sendo descendente dele mesmo.', 'site-mcp' ), $id ) );
				}
				$seen[ $current ] = true;
				$current          = $parents[ $current ];
			}
		}

		$order = array();
		$walk  = static function ( array $nodes ) use ( &$walk, &$order ) {
			foreach ( $nodes as $node ) {
				$order[ (int) $node['id'] ] = array(
					'parent'     => (int) $node['parent'],
					'menu_order' => count( $order ) + 1,
				);
				$walk( $node['children'] );
			}
		};
		$walk( self::tree( $list ) );
		return $order;
	}

	/** @return array{error: string, message: string} */
	private static function fail( string $code, string $message ): array {
		return array(
			'error'   => $code,
			'message' => $message,
		);
	}

	/**
	 * Idioma de uma localização no padrão do WP Site Lang (primary___en).
	 *
	 * @param string[] $languages Slugs dos idiomas.
	 * @return array{base: string, language: string}
	 */
	public static function location_language( string $location, array $languages, string $default, string $separator = '___' ): array {
		$pos = strrpos( $location, $separator );
		if ( false !== $pos ) {
			$lang = substr( $location, $pos + strlen( $separator ) );
			if ( in_array( $lang, $languages, true ) ) {
				return array(
					'base'     => substr( $location, 0, $pos ),
					'language' => $lang,
				);
			}
		}
		return array(
			'base'     => $location,
			'language' => $default,
		);
	}

	/**
	 * Guarda uma versão no início da lista e mantém as últimas $keep.
	 *
	 * @param array $store   seq e versions (a mais nova primeiro).
	 * @param array $version Dados da cópia, sem id.
	 * @return array Lista atualizada; o id da nova cópia fica em versions[0]['id'].
	 */
	public static function push_version( array $store, array $version, int $keep ): array {
		$seq      = ( isset( $store['seq'] ) ? (int) $store['seq'] : 0 ) + 1;
		$versions = isset( $store['versions'] ) && is_array( $store['versions'] ) ? $store['versions'] : array();
		array_unshift( $versions, array( 'id' => $seq ) + $version );
		return array(
			'seq'      => $seq,
			'versions' => array_slice( $versions, 0, $keep ),
		);
	}
}

/**
 * Leitura, versões e gravação de menus com o WordPress.
 */
final class Menus {

	/** Cópias guardadas por menu. */
	const VERSIONS = 10;

	/** Separador das localizações por idioma do WP Site Lang. */
	const WPSL_SEPARATOR = '___';

	/**
	 * Menu pelo ID.
	 *
	 * @return WP_Term|WP_Error
	 */
	public static function menu( int $menu_id ) {
		$menu = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		if ( ! $menu instanceof WP_Term ) {
			return Util::error( 'mcp_menu_not_found', __( 'Menu não encontrado.', 'site-mcp' ), 404 );
		}
		return $menu;
	}

	/**
	 * Itens publicados do menu, inclusive os que apontam para conteúdo que sumiu,
	 * em ordem de menu_order.
	 *
	 * @return array<int, array> ID => dados do item.
	 */
	public static function items( WP_Term $menu ): array {
		$posts = get_posts(
			array(
				'post_type'        => 'nav_menu_item',
				'post_status'      => 'publish',
				'numberposts'      => -1,
				'orderby'          => 'menu_order',
				'order'            => 'ASC',
				'suppress_filters' => true,
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy' => 'nav_menu',
						'field'    => 'term_taxonomy_id',
						'terms'    => $menu->term_taxonomy_id,
					),
				),
			)
		);
		$items = array();
		foreach ( $posts as $post ) {
			$item                      = self::item( wp_setup_nav_menu_item( $post ) );
			$items[ (int) $item['id'] ] = $item;
		}
		return $items;
	}

	/**
	 * Dados de um item, no formato das ferramentas.
	 *
	 * @param object $item Item de wp_setup_nav_menu_item().
	 */
	public static function item( $item ): array {
		$classes = isset( $item->classes ) ? array_values( array_filter( array_map( 'strval', (array) $item->classes ) ) ) : array();
		$data    = array(
			'id'         => (int) $item->ID,
			'title'      => (string) $item->title,
			'type'       => (string) $item->type,
			'object'     => (string) $item->object,
			'object_id'  => (int) $item->object_id,
			'url'        => (string) $item->url,
			'parent'     => (int) $item->menu_item_parent,
			'position'   => (int) $item->menu_order,
			'target'     => (string) $item->target,
			'classes'    => $classes,
			'descricao'  => trim( (string) ( isset( $item->post_content ) ? $item->post_content : '' ) ),
			'attr_title' => (string) ( isset( $item->post_excerpt ) ? $item->post_excerpt : '' ),
			'xfn'        => (string) $item->xfn,
			'label'      => (string) ( isset( $item->post_title ) ? $item->post_title : '' ),
		);
		if ( ! empty( $item->_invalid ) ) {
			$data['invalid'] = true;
		}
		return $data;
	}

	/** Item como sai nas respostas: sem o rótulo cru, que só serve às versões. */
	public static function public_item( array $item ): array {
		unset( $item['label'] );
		return $item;
	}

	/**
	 * Árvore pública dos itens.
	 *
	 * @param array<int, array> $items Itens do menu.
	 */
	public static function tree( array $items ): array {
		$clean = static function ( array $nodes ) use ( &$clean ): array {
			$out = array();
			foreach ( $nodes as $node ) {
				$node['children'] = $clean( $node['children'] );
				$out[]            = self::public_item( $node );
			}
			return $out;
		};
		return $clean( MenuUtil::tree( array_values( $items ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Localizações (tema e WP Site Lang)                                  */
	/* ------------------------------------------------------------------ */

	/** @return array{languages: string[], default: string}|null Idiomas do WP Site Lang ativo. */
	public static function wpsl(): ?array {
		if ( ! function_exists( 'wpsl_languages' ) || ! function_exists( 'wpsl_default_language' ) ) {
			return null;
		}
		$languages = array_map( 'strval', array_keys( (array) wpsl_languages() ) );
		return $languages ? array(
			'languages' => $languages,
			'default'   => (string) wpsl_default_language(),
		) : null;
	}

	/** @return array<string, int> Localização => menu. */
	public static function assigned(): array {
		$locations = get_nav_menu_locations();
		return is_array( $locations ) ? array_map( 'intval', $locations ) : array();
	}

	/**
	 * Localizações do tema (e as por idioma do WP Site Lang), com o menu de cada uma.
	 *
	 * @return array[] location, label, menu_id e, com o WP Site Lang, idioma e base.
	 */
	public static function locations(): array {
		$assigned = self::assigned();
		$wpsl     = self::wpsl();
		$out      = array();
		foreach ( (array) get_registered_nav_menus() as $location => $label ) {
			$row = array(
				'location' => (string) $location,
				'label'    => (string) $label,
				'menu_id'  => isset( $assigned[ $location ] ) ? (int) $assigned[ $location ] : 0,
			);
			if ( $wpsl ) {
				$lang          = MenuUtil::location_language( (string) $location, $wpsl['languages'], $wpsl['default'], self::WPSL_SEPARATOR );
				$row['idioma'] = $lang['language'];
				$row['base']   = $lang['base'];
			}
			$out[] = $row;
		}
		return $out;
	}

	/** @return array[] Localizações ligadas ao menu. */
	public static function menu_locations( int $menu_id ): array {
		return array_values(
			array_filter(
				self::locations(),
				static function ( $row ) use ( $menu_id ) {
					return $menu_id > 0 && $menu_id === $row['menu_id'];
				}
			)
		);
	}

	/**
	 * Nome da localização registrada, com o idioma opcional do WP Site Lang.
	 *
	 * @return string|WP_Error
	 */
	public static function resolve_location( string $location, string $language ) {
		$registered = (array) get_registered_nav_menus();
		$name       = $location;
		if ( '' !== $language ) {
			$wpsl = self::wpsl();
			if ( ! $wpsl ) {
				return Util::error( 'mcp_menu_language', __( 'idioma só vale com o plugin WP Site Lang ativo.', 'site-mcp' ) );
			}
			if ( ! in_array( $language, $wpsl['languages'], true ) ) {
				/* translators: 1: idioma, 2: idiomas do site. */
				return Util::error( 'mcp_menu_language', sprintf( __( 'Idioma "%1$s" não cadastrado. Idiomas do site: %2$s.', 'site-mcp' ), $language, implode( ', ', $wpsl['languages'] ) ) );
			}
			$base = MenuUtil::location_language( $location, $wpsl['languages'], $wpsl['default'], self::WPSL_SEPARATOR )['base'];
			$name = $language === $wpsl['default'] ? $base : $base . self::WPSL_SEPARATOR . $language;
		}
		if ( '' === $name || ! isset( $registered[ $name ] ) ) {
			return Util::error(
				'mcp_menu_location',
				/* translators: 1: localização, 2: localizações do tema. */
				sprintf( __( 'A localização "%1$s" não existe no tema. Localizações disponíveis: %2$s.', 'site-mcp' ), $name, $registered ? implode( ', ', array_keys( $registered ) ) : '-' ),
				404
			);
		}
		return $name;
	}

	/* ------------------------------------------------------------------ */
	/* Nomes                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Nome limpo e livre para um menu.
	 *
	 * @param int $except Menu que pode ter o nome (renomear).
	 * @return string|WP_Error
	 */
	public static function free_name( string $name, int $except = 0 ) {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return Util::error( 'mcp_menu_name', __( 'Informe o nome do menu.', 'site-mcp' ) );
		}
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			if ( (int) $menu->term_id !== $except && 0 === strcasecmp( (string) $menu->name, $name ) ) {
				/* translators: 1: nome, 2: ID. */
				return Util::error( 'mcp_menu_exists', sprintf( __( 'Já existe um menu com o nome "%1$s" (ID %2$d).', 'site-mcp' ), $menu->name, $menu->term_id ), 409 );
			}
		}
		return $name;
	}

	/* ------------------------------------------------------------------ */
	/* Versões                                                             */
	/* ------------------------------------------------------------------ */

	private static function versions_key( int $menu_id ): string {
		return Config::get()->key( 'menu_versoes_' . $menu_id );
	}

	/** @return array{seq: int, versions: array[]} */
	private static function store( int $menu_id ): array {
		$store = get_option( self::versions_key( $menu_id ), array() );
		return is_array( $store ) ? $store + array(
			'seq'      => 0,
			'versions' => array(),
		) : array(
			'seq'      => 0,
			'versions' => array(),
		);
	}

	/**
	 * Cópias guardadas de um menu (existente ou excluído), da mais nova para a mais antiga.
	 *
	 * @return array[]
	 */
	public static function versions( int $menu_id ): array {
		$versions = self::store( $menu_id )['versions'];
		return is_array( $versions ) ? array_values( $versions ) : array();
	}

	/** Cópia pelo id. */
	public static function version( int $menu_id, int $version_id ): ?array {
		foreach ( self::versions( $menu_id ) as $version ) {
			if ( (int) $version['id'] === $version_id ) {
				return $version;
			}
		}
		return null;
	}

	/**
	 * Salva a estrutura atual do menu antes de uma gravação.
	 *
	 * @param string $tool    Nome curto da ferramenta que vai gravar.
	 * @param string $summary O que vai mudar.
	 * @return int ID da cópia.
	 */
	public static function snapshot( WP_Term $menu, string $tool, string $summary ): int {
		$user  = wp_get_current_user();
		$items = array();
		foreach ( self::items( $menu ) as $item ) {
			unset( $item['title'] );
			$items[] = $item;
		}
		$store = MenuUtil::push_version(
			self::store( (int) $menu->term_id ),
			array(
				'time'      => time(),
				'user'      => $user && $user->exists() ? $user->user_login : '-',
				'tool'      => $tool,
				'summary'   => mb_substr( $summary, 0, 300 ),
				'name'      => (string) $menu->name,
				'locations' => array_column( self::menu_locations( (int) $menu->term_id ), 'location' ),
				'items'     => $items,
			),
			self::VERSIONS
		);
		update_option( self::versions_key( (int) $menu->term_id ), $store, false );
		return (int) $store['versions'][0]['id'];
	}

	/** Resumo de uma cópia, para listar-versoes-menu. */
	public static function version_summary( array $version ): array {
		return array(
			'version_id' => (int) $version['id'],
			'date'       => wp_date( 'Y-m-d H:i:s', (int) $version['time'] ),
			'user'       => (string) $version['user'],
			'tool'       => (string) $version['tool'],
			'summary'    => (string) $version['summary'],
			'name'       => (string) $version['name'],
			'items'      => count( (array) $version['items'] ),
			'locations'  => (array) $version['locations'],
		);
	}

	/**
	 * Aplica uma cópia ao menu. Itens que ainda existem mantêm o ID; os que
	 * faltam são recriados; os que não estão na cópia saem.
	 *
	 * @return array<int, int>|WP_Error ID antigo => ID atual.
	 */
	public static function apply_version( WP_Term $menu, array $version ) {
		$menu_id = (int) $menu->term_id;
		$current = self::items( $menu );
		$saved   = MenuUtil::sorted( (array) $version['items'] );
		$map     = array();
		$pending = array();
		foreach ( $saved as $item ) {
			$old    = (int) $item['id'];
			$parent = (int) $item['parent'];
			$target = isset( $current[ $old ] ) ? $old : 0;
			$args   = array(
				'menu-item-object-id'   => (int) $item['object_id'],
				'menu-item-object'      => (string) $item['object'],
				'menu-item-type'        => (string) $item['type'],
				'menu-item-title'       => (string) $item['label'],
				'menu-item-url'         => (string) $item['url'],
				'menu-item-description' => (string) $item['descricao'],
				'menu-item-attr-title'  => (string) $item['attr_title'],
				'menu-item-target'      => (string) $item['target'],
				'menu-item-classes'     => implode( ' ', (array) $item['classes'] ),
				'menu-item-xfn'         => (string) $item['xfn'],
				'menu-item-parent-id'   => 0 === $parent ? 0 : ( isset( $map[ $parent ] ) ? $map[ $parent ] : 0 ),
				'menu-item-position'    => max( 1, (int) $item['position'] ),
				'menu-item-status'      => 'publish',
			);
			$result = wp_update_nav_menu_item( $menu_id, $target, wp_slash( $args ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$map[ $old ] = (int) $result;
			if ( 0 !== $parent && ! isset( $map[ $parent ] ) ) {
				$pending[ (int) $result ] = $parent;
			}
		}
		foreach ( $pending as $id => $parent ) {
			update_post_meta( $id, '_menu_item_menu_item_parent', (string) ( isset( $map[ $parent ] ) ? $map[ $parent ] : 0 ) );
		}
		foreach ( array_keys( $current ) as $id ) {
			if ( ! in_array( (int) $id, $map, true ) ) {
				wp_delete_post( (int) $id, true );
			}
		}
		return $map;
	}

	/**
	 * Restaura uma cópia. Menu excluído volta como menu novo, com as versões e
	 * as localizações que estiverem livres.
	 *
	 * @return array|WP_Error
	 */
	public static function restore( int $menu_id, int $version_id ) {
		$version = self::version( $menu_id, $version_id );
		if ( ! $version ) {
			/* translators: 1: versão, 2: menu. */
			return Util::error( 'mcp_menu_version_not_found', sprintf( __( 'A versão %1$d do menu %2$d não existe. Veja as versões com listar-versoes-menu.', 'site-mcp' ), $version_id, $menu_id ), 404 );
		}
		$menu     = self::menu( $menu_id );
		$warnings = array();
		$backup   = 0;
		$located  = array();
		if ( is_wp_error( $menu ) ) {
			$name = self::free_name( (string) $version['name'] );
			if ( is_wp_error( $name ) ) {
				/* translators: %s: nome. */
				$name       = self::free_name( sprintf( __( '%s (restaurado)', 'site-mcp' ), $version['name'] ) );
				$warnings[] = __( 'O nome original já é usado por outro menu: o menu voltou com "(restaurado)" no nome.', 'site-mcp' );
			}
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			$created = wp_create_nav_menu( wp_slash( $name ) );
			if ( is_wp_error( $created ) ) {
				return $created;
			}
			$menu = self::menu( (int) $created );
			if ( is_wp_error( $menu ) ) {
				return $menu;
			}
			$store = self::store( $menu_id );
			update_option( self::versions_key( (int) $menu->term_id ), $store, false );
			delete_option( self::versions_key( $menu_id ) );
		} else {
			/* translators: %d: versão. */
			$backup = self::snapshot( $menu, 'restaurar-menu', sprintf( __( 'antes de restaurar a versão %d', 'site-mcp' ), $version_id ) );
			if ( 0 !== strcmp( (string) $menu->name, (string) $version['name'] ) ) {
				$name = self::free_name( (string) $version['name'], (int) $menu->term_id );
				if ( is_wp_error( $name ) ) {
					$warnings[] = $name->get_error_message() . ' ' . __( 'O nome atual foi mantido.', 'site-mcp' );
				} else {
					$renamed = wp_update_nav_menu_object(
						(int) $menu->term_id,
						wp_slash(
							array(
								'menu-name'   => $name,
								'description' => (string) $menu->description,
								'parent'      => (int) $menu->parent,
							)
						)
					);
					if ( is_wp_error( $renamed ) ) {
						return $renamed;
					}
				}
			}
		}

		$map = self::apply_version( $menu, $version );
		if ( is_wp_error( $map ) ) {
			return $map;
		}

		if ( $menu_id !== (int) $menu->term_id ) {
			$assigned   = self::assigned();
			$registered = (array) get_registered_nav_menus();
			foreach ( (array) $version['locations'] as $location ) {
				$current = isset( $assigned[ $location ] ) ? (int) $assigned[ $location ] : 0;
				if ( ! isset( $registered[ $location ] ) ) {
					continue;
				}
				if ( 0 === $current || ! wp_get_nav_menu_object( $current ) ) {
					$assigned[ $location ] = (int) $menu->term_id;
					$located[]             = $location;
				} else {
					/* translators: 1: localização, 2: menu. */
					$warnings[] = sprintf( __( 'A localização %1$s já mostra o menu %2$d e não foi alterada.', 'site-mcp' ), $location, $current );
				}
			}
			if ( $located ) {
				set_theme_mod( 'nav_menu_locations', $assigned );
			}
		}

		$menu = self::menu( (int) $menu->term_id );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		self::flush( (int) $menu->term_id );
		return array(
			'menu_id'            => (int) $menu->term_id,
			'name'               => (string) $menu->name,
			'restored_version'   => $version_id,
			'version_id'         => $backup,
			'recreated'          => $menu_id !== (int) $menu->term_id,
			'locations'          => array_column( self::menu_locations( (int) $menu->term_id ), 'location' ),
			'locations_assigned' => $located,
			'id_map'             => (object) $map,
			'items'              => self::tree( self::items( $menu ) ),
			'warnings'           => $warnings,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Gravação                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Confere o conteúdo apontado por um item.
	 *
	 * @return array{type: string, object: string, object_id: int}|WP_Error
	 */
	public static function target( string $object, int $object_id ) {
		if ( taxonomy_exists( $object ) ) {
			$term = get_term( $object_id, $object );
			if ( $term && ! is_wp_error( $term ) ) {
				return array(
					'type'      => 'taxonomy',
					'object'    => $object,
					'object_id' => $object_id,
				);
			}
		} elseif ( post_type_exists( $object ) ) {
			$post = get_post( $object_id );
			if ( $post && $post->post_type === $object && 'trash' !== $post->post_status ) {
				return array(
					'type'      => 'post_type',
					'object'    => $object,
					'object_id' => $object_id,
				);
			}
		}
		/* translators: 1: tipo, 2: ID. */
		return Util::error( 'mcp_menu_object', sprintf( __( 'Não existe %1$s com o ID %2$d.', 'site-mcp' ), $object, $object_id ), 404 );
	}

	/**
	 * Item do menu pelo ID, com a mensagem certa quando ele é de outro menu.
	 *
	 * @param array<int, array> $items Itens do menu.
	 * @return array|WP_Error
	 */
	public static function find_item( array $items, int $item_id, WP_Term $menu ) {
		if ( isset( $items[ $item_id ] ) ) {
			return $items[ $item_id ];
		}
		if ( is_nav_menu_item( $item_id ) ) {
			/* translators: 1: item, 2: menu. */
			return Util::error( 'mcp_menu_item_other_menu', sprintf( __( 'O item %1$d é de outro menu, não do menu %2$d.', 'site-mcp' ), $item_id, $menu->term_id ) );
		}
		return Util::error( 'mcp_menu_item_not_found', __( 'Item de menu não encontrado.', 'site-mcp' ), 404 );
	}

	/** Itens citados que estão em outro menu. */
	public static function foreign_items( array $ids, array $items ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $items[ (int) $id ] ) && is_nav_menu_item( (int) $id ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Limpa o cache do menu e avisa os plugins de cache (wp_update_nav_menu).
	 *
	 * @param int[] $item_ids Itens alterados.
	 */
	public static function flush( int $menu_id, array $item_ids = array() ): void {
		foreach ( $item_ids as $id ) {
			clean_post_cache( (int) $id );
		}
		if ( $menu_id > 0 ) {
			clean_term_cache( $menu_id, 'nav_menu' );
		}
		wp_cache_set_posts_last_changed();
		wp_cache_set_terms_last_changed();
		if ( $menu_id > 0 ) {
			/** Ação do core: os plugins de cache limpam as páginas com o menu. */
			do_action( 'wp_update_nav_menu', $menu_id, array() );
		}
	}

	/** Rótulo de um menu para o registro, ex.: menu 12 (Principal). */
	public static function label( WP_Term $menu ): string {
		/* translators: 1: ID, 2: nome. */
		return sprintf( __( 'menu %1$d (%2$s)', 'site-mcp' ), $menu->term_id, $menu->name );
	}
}

/** Propriedades de item aceitas por salvar-item-menu. */
function menu_item_properties(): array {
	return array(
		'menu_id'    => array( 'type' => 'integer' ),
		'item_id'    => array( 'type' => 'integer', 'description' => 'Item a alterar; omita para criar.' ),
		'title'      => array( 'type' => 'string' ),
		'object'     => array( 'type' => 'string', 'description' => 'Tipo de conteúdo ou taxonomia, ex.: page, post, category.' ),
		'object_id'  => array( 'type' => 'integer' ),
		'url'        => array( 'type' => 'string', 'description' => 'URL para item personalizado.' ),
		'parent'     => array( 'type' => 'integer', 'description' => 'ID do item pai (0 para a raiz).' ),
		'position'   => array( 'type' => 'integer', 'description' => 'Ordem no menu (menu_order). Não mexe nos outros itens: para reorganizar vários, use reordenar-menu.' ),
		'target'     => array( 'type' => 'string', 'enum' => array( '', '_blank' ) ),
		'classes'    => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => 'Classes CSS do item; lista vazia remove.',
		),
		'descricao'  => array( 'type' => 'string', 'description' => 'Descrição do item (alguns temas mostram).' ),
		'attr_title' => array( 'type' => 'string', 'description' => 'Atributo title do link.' ),
		'xfn'        => array( 'type' => 'string', 'description' => 'Relação do link (rel), ex.: nofollow.' ),
	);
}

/** Schema de entrada só com o menu. */
function menu_id_schema( string $description = '' ): array {
	return Util::schema( array( 'menu_id' => array( 'type' => 'integer', 'description' => '' !== $description ? $description : 'ID do menu (ver listar-menus).' ) ), array( 'menu_id' ) );
}

add_action(
	'site_mcp_define',
	static function () {
		$can = static function () {
			return current_user_can( 'edit_theme_options' );
		};

		Catalog::define(
			'listar-menus',
			array(
				'label'        => __( 'Listar menus', 'site-mcp' ),
				'description'  => __( 'Lista as localizações de menu do tema (com o idioma, quando o WP Site Lang está ativo), o menu atribuído a cada uma e os itens de cada menu.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => $can,
				'execute'      => static function () {
					$menus = array();
					foreach ( wp_get_nav_menus() as $menu ) {
						$items   = wp_get_nav_menu_items( $menu->term_id );
						$menus[] = array(
							'id'    => (int) $menu->term_id,
							'name'  => $menu->name,
							'items' => is_array( $items ) ? array_map( array( MediaMenus::class, 'menu_item' ), $items ) : array(),
						);
					}
					return array(
						'locations' => Menus::locations(),
						'menus'     => $menus,
					);
				},
			)
		);

		Catalog::define(
			'ler-menu',
			array(
				'label'        => __( 'Ler menu', 'site-mcp' ),
				'description'  => __( 'Lê um menu em árvore: cada item com id, título, tipo (post_type, taxonomy ou custom), object, object_id, url, parent, position, target, classes, descrição, attr_title, xfn e os subitens em children, mais as localizações onde o menu aparece. Informe menu_id ou a localização.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'menu_id'  => array( 'type' => 'integer', 'description' => 'ID do menu (ver listar-menus).' ),
						'location' => array( 'type' => 'string', 'description' => 'Ou a localização do tema, ex.: primary.' ),
						'idioma'   => array( 'type' => 'string', 'description' => 'Com location e o WP Site Lang: o menu da localização naquele idioma, ex.: en.' ),
					)
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input   = (array) $input;
					$menu_id = isset( $input['menu_id'] ) ? (int) $input['menu_id'] : 0;
					if ( ! $menu_id && '' !== Util::str( $input, 'location' ) ) {
						$location = Menus::resolve_location( Util::str( $input, 'location' ), Util::str( $input, 'idioma' ) );
						if ( is_wp_error( $location ) ) {
							return $location;
						}
						$assigned = Menus::assigned();
						$menu_id  = isset( $assigned[ $location ] ) ? (int) $assigned[ $location ] : 0;
						if ( ! $menu_id ) {
							/* translators: %s: localização. */
							return Util::error( 'mcp_menu_not_found', sprintf( __( 'Nenhum menu ligado à localização %s.', 'site-mcp' ), $location ), 404 );
						}
					}
					if ( ! $menu_id ) {
						return Util::error( 'mcp_menu_not_found', __( 'Informe menu_id ou location.', 'site-mcp' ) );
					}
					$menu = Menus::menu( $menu_id );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$items = Menus::items( $menu );
					return array(
						'id'        => (int) $menu->term_id,
						'name'      => (string) $menu->name,
						'slug'      => (string) $menu->slug,
						'count'     => count( $items ),
						'locations' => Menus::menu_locations( (int) $menu->term_id ),
						'items'     => Menus::tree( $items ),
					);
				},
			)
		);

		Catalog::define(
			'listar-versoes-menu',
			array(
				'label'        => __( 'Listar versões de menu', 'site-mcp' ),
				'description'  => __( 'Lista as cópias que o site guardou de um menu antes de cada alteração feita pelo MCP (as últimas 10), da mais nova para a mais antiga, inclusive de um menu já excluído. Use o version_id em restaurar-menu.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => menu_id_schema(),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$menu_id  = (int) $input['menu_id'];
					$menu     = Menus::menu( $menu_id );
					$versions = Menus::versions( $menu_id );
					if ( is_wp_error( $menu ) && ! $versions ) {
						return $menu;
					}
					return array(
						'menu_id'  => $menu_id,
						'exists'   => ! is_wp_error( $menu ),
						'name'     => is_wp_error( $menu ) ? (string) $versions[0]['name'] : (string) $menu->name,
						'versions' => array_map( array( Menus::class, 'version_summary' ), $versions ),
					);
				},
			)
		);

		Catalog::define(
			'salvar-item-menu',
			array(
				'label'        => __( 'Salvar item de menu', 'site-mcp' ),
				'description'  => __( 'Adiciona um item a um menu existente ou altera um item dele (sem item_id, cria). Aponte para conteúdo (object e object_id) ou para uma URL personalizada. Envie só os campos que mudam: os demais, inclusive a ordem dos outros itens, ficam como estão. Guarda uma versão do menu antes e devolve o version_id.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'input_schema' => Util::schema( menu_item_properties(), array( 'menu_id' ) ),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$menu  = Menus::menu( (int) $input['menu_id'] );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$items   = Menus::items( $menu );
					$item_id = isset( $input['item_id'] ) ? (int) $input['item_id'] : 0;
					$args    = array( 'menu-item-status' => 'publish' );
					if ( $item_id ) {
						$current = Menus::find_item( $items, $item_id, $menu );
						if ( is_wp_error( $current ) ) {
							return $current;
						}
						$args = array_merge(
							$args,
							array(
								'menu-item-title'       => $current['label'],
								'menu-item-url'         => $current['url'],
								'menu-item-type'        => $current['type'],
								'menu-item-object'      => $current['object'],
								'menu-item-object-id'   => $current['object_id'],
								'menu-item-parent-id'   => $current['parent'],
								'menu-item-position'    => $current['position'],
								'menu-item-target'      => $current['target'],
								'menu-item-classes'     => implode( ' ', $current['classes'] ),
								'menu-item-description' => $current['descricao'],
								'menu-item-attr-title'  => $current['attr_title'],
								'menu-item-xfn'         => $current['xfn'],
							)
						);
					}
					if ( isset( $input['object'], $input['object_id'] ) ) {
						$target = Menus::target( (string) $input['object'], (int) $input['object_id'] );
						if ( is_wp_error( $target ) ) {
							return $target;
						}
						$args['menu-item-object']    = $target['object'];
						$args['menu-item-object-id'] = $target['object_id'];
						$args['menu-item-type']      = $target['type'];
						$args['menu-item-url']       = '';
					} elseif ( isset( $input['url'] ) ) {
						$url = esc_url_raw( (string) $input['url'] );
						if ( '' === $url ) {
							return Util::error( 'mcp_menu_item_target', __( 'URL inválida para o item.', 'site-mcp' ) );
						}
						$args['menu-item-type']      = 'custom';
						$args['menu-item-object']    = 'custom';
						$args['menu-item-object-id'] = 0;
						$args['menu-item-url']       = $url;
					} elseif ( ! $item_id ) {
						return Util::error( 'mcp_menu_item_target', __( 'Informe object e object_id ou url.', 'site-mcp' ) );
					}
					if ( isset( $input['parent'] ) ) {
						$parent = (int) $input['parent'];
						if ( 0 !== $parent && ! isset( $items[ $parent ] ) ) {
							/* translators: %d: ID do item pai. */
							return Util::error( 'mcp_menu_parent', sprintf( __( 'O pai %d não é um item deste menu.', 'site-mcp' ), $parent ) );
						}
						if ( $item_id && ( $parent === $item_id || in_array( $parent, MenuUtil::descendants( array_column( $items, 'parent', 'id' ), $item_id ), true ) ) ) {
							return Util::error( 'mcp_menu_cycle', __( 'Um item não pode ficar dentro dele mesmo nem de um subitem dele.', 'site-mcp' ) );
						}
						$args['menu-item-parent-id'] = $parent;
					}
					if ( $item_id && 'custom' === $args['menu-item-type'] && '' === $args['menu-item-title'] ) {
						$args['menu-item-title'] = $current['title']; // Item de conteúdo virou link: mantém o texto que aparecia.
					}
					$map = array(
						'title'      => 'menu-item-title',
						'target'     => 'menu-item-target',
						'descricao'  => 'menu-item-description',
						'attr_title' => 'menu-item-attr-title',
						'xfn'        => 'menu-item-xfn',
					);
					foreach ( $map as $key => $field ) {
						if ( isset( $input[ $key ] ) ) {
							$args[ $field ] = is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : '';
						}
					}
					if ( isset( $input['position'] ) ) {
						$args['menu-item-position'] = (int) $input['position']; // 0: fim do menu, como no WordPress.
					}
					if ( isset( $input['classes'] ) ) {
						$args['menu-item-classes'] = implode( ' ', array_filter( array_map( 'sanitize_html_class', array_map( 'strval', (array) $input['classes'] ) ) ) );
					}

					$version = Menus::snapshot(
						$menu,
						'salvar-item-menu',
						/* translators: %d: ID do item. */
						$item_id ? sprintf( __( 'antes de alterar o item %d', 'site-mcp' ), $item_id ) : __( 'antes de criar um item', 'site-mcp' )
					);
					$result  = wp_update_nav_menu_item( (int) $menu->term_id, $item_id, wp_slash( $args ) );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					Menus::flush( (int) $menu->term_id, array( (int) $result ) );
					/* translators: 1: menu, 2: criado ou alterado, 3: ID do item. */
					Control::log_tool( 'salvar-item-menu', sprintf( __( '%1$s, item %3$d %2$s', 'site-mcp' ), Menus::label( $menu ), $item_id ? __( 'alterado', 'site-mcp' ) : __( 'criado', 'site-mcp' ), (int) $result ) );
					$saved = wp_setup_nav_menu_item( get_post( (int) $result ) );
					return array_merge(
						MediaMenus::menu_item( $saved ),
						Menus::public_item( Menus::item( $saved ) ),
						array(
							'menu_id'    => (int) $menu->term_id,
							'version_id' => $version,
						)
					);
				},
			)
		);

		Catalog::define(
			'criar-menu',
			array(
				'label'        => __( 'Criar menu', 'site-mcp' ),
				'description'  => __( 'Cria um menu vazio com o nome informado. Recusa nome já usado por outro menu. Depois, adicione itens com salvar-item-menu e ligue o menu a uma localização com atribuir-localizacao-menu.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'default'      => false,
				'input_schema' => Util::schema( array( 'name' => array( 'type' => 'string', 'maxLength' => 200, 'description' => 'Nome do menu.' ) ), array( 'name' ) ),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$name = Menus::free_name( Util::str( (array) $input, 'name' ) );
					if ( is_wp_error( $name ) ) {
						return $name;
					}
					$menu_id = wp_create_nav_menu( wp_slash( $name ) );
					if ( is_wp_error( $menu_id ) ) {
						return $menu_id;
					}
					$menu = Menus::menu( (int) $menu_id );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					Menus::flush( (int) $menu->term_id );
					Control::log_tool( 'criar-menu', Menus::label( $menu ) );
					return array(
						'id'   => (int) $menu->term_id,
						'name' => (string) $menu->name,
						'slug' => (string) $menu->slug,
					);
				},
			)
		);

		Catalog::define(
			'renomear-menu',
			array(
				'label'        => __( 'Renomear menu', 'site-mcp' ),
				'description'  => __( 'Troca o nome de um menu. Recusa nome já usado por outro menu. Guarda uma versão antes e devolve o version_id.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'default'      => false,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'menu_id' => array( 'type' => 'integer' ),
						'name'    => array( 'type' => 'string', 'maxLength' => 200, 'description' => 'Nome novo.' ),
					),
					array( 'menu_id', 'name' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$menu  = Menus::menu( (int) $input['menu_id'] );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$name = Menus::free_name( Util::str( $input, 'name' ), (int) $menu->term_id );
					if ( is_wp_error( $name ) ) {
						return $name;
					}
					$before  = (string) $menu->name;
					/* translators: %s: nome novo. */
					$version = Menus::snapshot( $menu, 'renomear-menu', sprintf( __( 'antes de renomear para "%s"', 'site-mcp' ), $name ) );
					$result  = wp_update_nav_menu_object(
						(int) $menu->term_id,
						wp_slash(
							array(
								'menu-name'   => $name,
								'description' => (string) $menu->description,
								'parent'      => (int) $menu->parent,
							)
						)
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					Menus::flush( (int) $menu->term_id );
					/* translators: 1: menu, 2: nome anterior. */
					Control::log_tool( 'renomear-menu', sprintf( __( '%1$s, antes "%2$s"', 'site-mcp' ), Menus::label( Menus::menu( (int) $menu->term_id ) ), $before ) );
					return array(
						'id'         => (int) $menu->term_id,
						'name'       => $name,
						'previous'   => $before,
						'version_id' => $version,
					);
				},
			)
		);

		Catalog::define(
			'atribuir-localizacao-menu',
			array(
				'label'        => __( 'Atribuir localização de menu', 'site-mcp' ),
				'description'  => __( 'Liga um menu a uma localização do tema (ex.: primary) ou desliga a localização com menu_id 0. Com o WP Site Lang, idioma escolhe a localização daquele idioma. Recusa localização que o tema não tem. Devolve o menu que estava antes, para desfazer.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'default'      => false,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'location' => array( 'type' => 'string', 'description' => 'Localização do tema (ver listar-menus).' ),
						'menu_id'  => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Menu a mostrar; 0 deixa a localização sem menu.' ),
						'idioma'   => array( 'type' => 'string', 'description' => 'Com o WP Site Lang: idioma da localização, ex.: en.' ),
					),
					array( 'location', 'menu_id' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input    = (array) $input;
					$location = Menus::resolve_location( Util::str( $input, 'location' ), Util::str( $input, 'idioma' ) );
					if ( is_wp_error( $location ) ) {
						return $location;
					}
					$menu_id = (int) $input['menu_id'];
					$menu    = null;
					if ( $menu_id ) {
						$menu = Menus::menu( $menu_id );
						if ( is_wp_error( $menu ) ) {
							return $menu;
						}
					}
					$assigned              = Menus::assigned();
					$previous              = isset( $assigned[ $location ] ) ? (int) $assigned[ $location ] : 0;
					$assigned[ $location ] = $menu_id;
					set_theme_mod( 'nav_menu_locations', $assigned );
					Menus::flush( $menu_id );
					if ( $previous && $previous !== $menu_id ) {
						Menus::flush( $previous );
					}
					Control::log_tool(
						'atribuir-localizacao-menu',
						$menu
							/* translators: 1: localização, 2: menu, 3: menu anterior. */
							? sprintf( __( 'localização %1$s: %2$s (antes: %3$d)', 'site-mcp' ), $location, Menus::label( $menu ), $previous )
							/* translators: 1: localização, 2: menu anterior. */
							: sprintf( __( 'localização %1$s sem menu (antes: %2$d)', 'site-mcp' ), $location, $previous )
					);
					$row = array();
					foreach ( Menus::locations() as $candidate ) {
						if ( $candidate['location'] === $location ) {
							$row = $candidate;
						}
					}
					return array_merge( $row, array( 'previous_menu_id' => $previous ) );
				},
			)
		);

		Catalog::define(
			'reordenar-menu',
			array(
				'label'        => __( 'Reordenar menu', 'site-mcp' ),
				'description'  => __( 'Reorganiza um menu inteiro de uma vez: envie todos os itens do menu com item_id, parent (0 para a raiz) e position (a ordem entre os irmãos). Valida tudo antes de gravar (itens deste menu, sem ciclo, sem pai inexistente); com qualquer erro, nada muda. Guarda uma versão antes e devolve o version_id.', 'site-mcp' ),
				'group'        => 'midia-menus',
				'default'      => false,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'menu_id' => array( 'type' => 'integer' ),
						'items'   => array(
							'type'        => 'array',
							'minItems'    => 1,
							'description' => 'Lista completa dos itens do menu (ver ler-menu).',
							'items'       => array(
								'type'                 => 'object',
								'properties'           => array(
									'item_id'  => array( 'type' => 'integer' ),
									'parent'   => array( 'type' => 'integer', 'minimum' => 0 ),
									'position' => array( 'type' => 'integer' ),
								),
								'required'             => array( 'item_id', 'parent', 'position' ),
								'additionalProperties' => false,
							),
						),
					),
					array( 'menu_id', 'items' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$menu  = Menus::menu( (int) $input['menu_id'] );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$items   = Menus::items( $menu );
					$entries = is_array( $input['items'] ) ? array_map(
						static function ( $entry ) {
							return (array) $entry;
						},
						$input['items']
					) : array();
					$plan    = MenuUtil::plan_order( array_keys( $items ), $entries, Menus::foreign_items( array_column( $entries, 'item_id' ), $items ) );
					if ( isset( $plan['error'] ) ) {
						return Util::error( (string) $plan['error'], (string) $plan['message'] );
					}
					$changed = array();
					foreach ( $plan as $id => $row ) {
						if ( $items[ $id ]['parent'] !== $row['parent'] || $items[ $id ]['position'] !== $row['menu_order'] ) {
							$changed[ $id ] = $row;
						}
					}
					if ( ! $changed ) {
						return array(
							'menu_id'    => (int) $menu->term_id,
							'changed'    => 0,
							'version_id' => 0,
							'items'      => Menus::tree( $items ),
						);
					}
					$version = Menus::snapshot( $menu, 'reordenar-menu', __( 'antes de reordenar o menu', 'site-mcp' ) );
					foreach ( $changed as $id => $row ) {
						update_post_meta( $id, '_menu_item_menu_item_parent', (string) $row['parent'] );
						$saved = wp_update_post(
							array(
								'ID'         => $id,
								'menu_order' => $row['menu_order'],
							),
							true
						);
						if ( is_wp_error( $saved ) ) {
							$back = Menus::version( (int) $menu->term_id, $version );
							if ( $back ) {
								Menus::apply_version( $menu, $back );
							}
							Menus::flush( (int) $menu->term_id, array_keys( $items ) );
							return Util::error( 'mcp_menu_reorder_failed', __( 'Não foi possível gravar a nova ordem; o menu voltou como estava.', 'site-mcp' ), 500 );
						}
					}
					Menus::flush( (int) $menu->term_id, array_keys( $changed ) );
					/* translators: 1: menu, 2: quantidade. */
					Control::log_tool( 'reordenar-menu', sprintf( __( '%1$s, %2$d itens mudaram de lugar', 'site-mcp' ), Menus::label( $menu ), count( $changed ) ) );
					return array(
						'menu_id'    => (int) $menu->term_id,
						'changed'    => count( $changed ),
						'version_id' => $version,
						'items'      => Menus::tree( Menus::items( $menu ) ),
					);
				},
			)
		);

		Catalog::define(
			'excluir-item-menu',
			array(
				'label'        => __( 'Excluir item de menu', 'site-mcp' ),
				'description'  => __( 'Exclui um item de um menu. Se ele tiver subitens, informe filhos: "subir" (os subitens sobem um nível e ficam no lugar dele) ou "excluir" (sai o item com todos os subitens); sem essa escolha, a exclusão é recusada. Guarda uma versão antes e devolve o version_id, para restaurar-menu.', 'site-mcp' ),
				'group'        => 'menus-exclusao',
				'destructive'  => true,
				'input_schema' => Util::schema(
					array(
						'menu_id' => array( 'type' => 'integer' ),
						'item_id' => array( 'type' => 'integer' ),
						'filhos'  => array(
							'type'        => 'string',
							'enum'        => array( 'subir', 'excluir' ),
							'description' => 'Obrigatório se o item tiver subitens: subir ou excluir.',
						),
					),
					array( 'menu_id', 'item_id' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$menu  = Menus::menu( (int) $input['menu_id'] );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$items = Menus::items( $menu );
					$item  = Menus::find_item( $items, (int) $input['item_id'], $menu );
					if ( is_wp_error( $item ) ) {
						return $item;
					}
					$parents     = array_column( $items, 'parent', 'id' );
					$children    = array_keys( $parents, $item['id'], true );
					$descendants = MenuUtil::descendants( $parents, $item['id'] );
					$choice      = Util::str( $input, 'filhos' );
					if ( $children && ! in_array( $choice, array( 'subir', 'excluir' ), true ) ) {
						return Util::error(
							'mcp_menu_item_children',
							/* translators: 1: item, 2: quantidade. */
							sprintf( __( 'O item %1$d tem %2$d subitens. Envie filhos "subir" para os subitens subirem um nível ou "excluir" para sair o item com todos os subitens.', 'site-mcp' ), $item['id'], count( $descendants ) )
						);
					}
					/* translators: %d: ID do item. */
					$version = Menus::snapshot( $menu, 'excluir-item-menu', sprintf( __( 'antes de excluir o item %d', 'site-mcp' ), $item['id'] ) );
					$deleted = array( $item['id'] );
					$moved   = array();
					if ( $children && 'subir' === $choice ) {
						foreach ( $children as $child ) {
							update_post_meta( (int) $child, '_menu_item_menu_item_parent', (string) $item['parent'] );
							$moved[] = (int) $child;
						}
					} elseif ( $children ) {
						$deleted = array_merge( $deleted, $descendants );
					}
					foreach ( array_reverse( $deleted ) as $id ) {
						wp_delete_post( (int) $id, true );
					}
					Menus::flush( (int) $menu->term_id, array_merge( $deleted, $moved ) );
					Control::log_tool(
						'excluir-item-menu',
						/* translators: 1: menu, 2: itens excluídos. */
						sprintf( __( '%1$s, itens excluídos: %2$s', 'site-mcp' ), Menus::label( $menu ), implode( ', ', $deleted ) )
						/* translators: %s: itens que subiram um nível. */
						. ( $moved ? ' ' . sprintf( __( '(subiram: %s)', 'site-mcp' ), implode( ', ', $moved ) ) : '' )
					);
					return array(
						'menu_id'    => (int) $menu->term_id,
						'deleted'    => $deleted,
						'moved_up'   => $moved,
						'version_id' => $version,
						'items'      => Menus::tree( Menus::items( $menu ) ),
					);
				},
			)
		);

		Catalog::define(
			'excluir-menu',
			array(
				'label'        => __( 'Excluir menu', 'site-mcp' ),
				'description'  => __( 'Exclui um menu e os itens dele. Recusa se o menu estiver ligado a alguma localização do tema, a menos que venha force true (a localização fica sem menu). Guarda uma versão antes e devolve o version_id: restaurar-menu recria o menu a partir dela.', 'site-mcp' ),
				'group'        => 'menus-exclusao',
				'destructive'  => true,
				'input_schema' => Util::schema(
					array(
						'menu_id' => array( 'type' => 'integer' ),
						'force'   => array( 'type' => 'boolean', 'description' => 'Exclui mesmo ligado a localizações.' ),
					),
					array( 'menu_id' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$menu  = Menus::menu( (int) $input['menu_id'] );
					if ( is_wp_error( $menu ) ) {
						return $menu;
					}
					$menu_id   = (int) $menu->term_id;
					$locations = array_column( Menus::menu_locations( $menu_id ), 'location' );
					if ( $locations && empty( $input['force'] ) ) {
						return Util::error(
							'mcp_menu_in_use',
							/* translators: %s: localizações. */
							sprintf( __( 'O menu está ligado às localizações %s. Troque o menu dessas localizações com atribuir-localizacao-menu ou envie force true para excluir mesmo assim.', 'site-mcp' ), implode( ', ', $locations ) ),
							409
						);
					}
					$label   = Menus::label( $menu );
					$version = Menus::snapshot( $menu, 'excluir-menu', __( 'antes de excluir o menu', 'site-mcp' ) );
					$items   = array_keys( Menus::items( $menu ) );
					$result  = wp_delete_nav_menu( $menu_id );
					if ( is_wp_error( $result ) || ! $result ) {
						return is_wp_error( $result ) ? $result : Util::error( 'mcp_menu_delete_failed', __( 'Não foi possível excluir o menu.', 'site-mcp' ), 500 );
					}
					$assigned = Menus::assigned();
					$cleared  = false;
					foreach ( $assigned as $location => $id ) {
						if ( $id === $menu_id ) {
							$assigned[ $location ] = 0;
							$cleared               = true;
						}
					}
					if ( $cleared ) {
						set_theme_mod( 'nav_menu_locations', $assigned );
					}
					Menus::flush( 0, $items );
					do_action( 'wp_update_nav_menu', $menu_id, array() );
					/* translators: 1: menu, 2: versão. */
					Control::log_tool( 'excluir-menu', sprintf( __( '%1$s excluído (versão %2$d)', 'site-mcp' ), $label, $version ) );
					return array(
						'deleted'           => $menu_id,
						'name'              => (string) $menu->name,
						'locations_cleared' => $locations,
						'version_id'        => $version,
						'next_step'         => __( 'Para desfazer, chame restaurar-menu com este menu_id e o version_id.', 'site-mcp' ),
					);
				},
			)
		);

		Catalog::define(
			'restaurar-menu',
			array(
				'label'        => __( 'Restaurar menu', 'site-mcp' ),
				'description'  => __( 'Volta um menu para uma versão guardada (ver listar-versoes-menu): nome, itens, ordem e subitens como estavam. Itens criados depois da versão saem. Antes, guarda a estrutura atual como nova versão. Um menu excluído volta como menu novo, nas localizações que estiverem livres.', 'site-mcp' ),
				'group'        => 'menus-exclusao',
				'destructive'  => true,
				'input_schema' => Util::schema(
					array(
						'menu_id'    => array( 'type' => 'integer', 'description' => 'ID do menu, mesmo que já excluído.' ),
						'version_id' => array( 'type' => 'integer', 'description' => 'Versão a aplicar (ver listar-versoes-menu).' ),
					),
					array( 'menu_id', 'version_id' )
				),
				'permission'   => $can,
				'execute'      => static function ( $input ) {
					$input  = (array) $input;
					$result = Menus::restore( (int) $input['menu_id'], (int) $input['version_id'] );
					if ( ! is_wp_error( $result ) ) {
						Control::log_tool(
							'restaurar-menu',
							/* translators: 1: menu, 2: versão, 3: menu original. */
							sprintf( __( 'menu %1$d voltou à versão %2$d do menu %3$d', 'site-mcp' ), $result['menu_id'], $result['restored_version'], (int) $input['menu_id'] )
						);
					}
					return $result;
				},
			)
		);
	}
);
