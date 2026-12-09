<?php
/**
 * Administração somente leitura: usuários, plugins, tema e ambiente.
 *
 * Regra do módulo: não existe tool de escrita para usuários, plugins ou tema.
 * O painel não consegue ligar uma que não está no código, e o gate
 * foundation.mcp.readonly_admin reprova chamadas de escrita nessas áreas.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		Catalog::define(
			'listar-usuarios',
			array(
				'label'        => __( 'Listar usuários', 'site-mcp' ),
				'description'  => __( 'Somente leitura. Lista usuários com nome de exibição, login, papéis e data de cadastro. O e-mail só aparece para quem pode editar usuários. Nunca devolve senhas ou tokens.', 'site-mcp' ),
				'group'        => 'admin',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'role'     => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
					)
				),
				'permission'   => static function () {
					return current_user_can( 'list_users' );
				},
				'execute'      => static function ( $input ) {
					$input      = (array) $input;
					$show_email = current_user_can( 'edit_users' );
					$search     = Util::str( $input, 'search' );
					$query      = new \WP_User_Query(
						array(
							'role'        => Util::str( $input, 'role' ),
							'search'      => '' !== $search ? '*' . $search . '*' : '',
							'number'      => Util::int( $input, 'per_page', 50, 1, 100 ),
							'paged'       => Util::int( $input, 'page', 1, 1, 10000 ),
							'count_total' => true,
						)
					);
					$items      = array();
					foreach ( $query->get_results() as $user ) {
						$item = array(
							'id'           => (int) $user->ID,
							'login'        => $user->user_login,
							'display_name' => $user->display_name,
							'roles'        => array_values( (array) $user->roles ),
							'registered'   => $user->user_registered,
						);
						if ( $show_email ) {
							$item['email'] = $user->user_email;
						}
						$items[] = $item;
					}
					return array(
						'items' => $items,
						'total' => (int) $query->get_total(),
					);
				},
			)
		);

		Catalog::define(
			'listar-plugins',
			array(
				'label'        => __( 'Listar plugins', 'site-mcp' ),
				'description'  => __( 'Somente leitura. Lista plugins instalados com versão, status (ativo ou inativo) e atualização disponível.', 'site-mcp' ),
				'group'        => 'admin',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'activate_plugins' );
				},
				'execute'      => static function () {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
					$updates = get_site_transient( 'update_plugins' );
					$items   = array();
					foreach ( get_plugins() as $file => $plugin ) {
						$update  = isset( $updates->response[ $file ]->new_version ) ? (string) $updates->response[ $file ]->new_version : '';
						$items[] = array(
							'file'             => $file,
							'name'             => $plugin['Name'],
							'version'          => $plugin['Version'],
							'active'           => is_plugin_active( $file ),
							'update_available' => $update,
						);
					}
					return array( 'items' => $items );
				},
			)
		);

		Catalog::define(
			'info-tema',
			array(
				'label'        => __( 'Informações do tema', 'site-mcp' ),
				'description'  => __( 'Somente leitura. Tema ativo, versão, tema pai e temas instalados com atualização disponível.', 'site-mcp' ),
				'group'        => 'admin',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'switch_themes' );
				},
				'execute'      => static function () {
					$active  = wp_get_theme();
					$updates = get_site_transient( 'update_themes' );
					$themes  = array();
					foreach ( wp_get_themes() as $slug => $theme ) {
						$themes[] = array(
							'slug'             => $slug,
							'name'             => $theme->get( 'Name' ),
							'version'          => $theme->get( 'Version' ),
							'active'           => $slug === $active->get_stylesheet(),
							'update_available' => isset( $updates->response[ $slug ]['new_version'] ) ? (string) $updates->response[ $slug ]['new_version'] : '',
						);
					}
					return array(
						'active' => array(
							'slug'    => $active->get_stylesheet(),
							'name'    => $active->get( 'Name' ),
							'version' => $active->get( 'Version' ),
							'parent'  => $active->parent() ? $active->parent()->get_stylesheet() : '',
						),
						'themes' => $themes,
					);
				},
			)
		);

		Catalog::define(
			'info-site',
			array(
				'label'        => __( 'Informações do site', 'site-mcp' ),
				'description'  => __( 'Somente leitura. Versões do WordPress, PHP e WooCommerce, idioma, fuso horário, estrutura de links permanentes e páginas inicial e de posts.', 'site-mcp' ),
				'group'        => 'admin',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'manage_options' );
				},
				'execute'      => static function () {
					return array(
						'name'           => get_bloginfo( 'name' ),
						'url'            => home_url( '/' ),
						'wordpress'      => get_bloginfo( 'version' ),
						'php'            => PHP_VERSION,
						'woocommerce'    => defined( 'WC_VERSION' ) ? WC_VERSION : '',
						'language'       => get_locale(),
						'timezone'       => wp_timezone_string(),
						'permalinks'     => (string) get_option( 'permalink_structure' ),
						'show_on_front'  => (string) get_option( 'show_on_front' ),
						'page_on_front'  => (int) get_option( 'page_on_front' ),
						'page_for_posts' => (int) get_option( 'page_for_posts' ),
					);
				},
			)
		);
	}
);

/**
 * Abilities somente leitura do core incluídas no servidor.
 *
 * Só o prefixo estável core/ entra; core-experimental/* (escritas do pacote
 * wordpress/abilities e do plugin AI oficial) nunca entra sozinha. As duas
 * conhecidas começam ligadas; qualquer outra core/* que surgir (WordPress 7.2,
 * plugin AI) aparece no painel desligada até o administrador decidir.
 *
 * @param array<string, array> $external Abilities de terceiros já incluídas.
 * @param array<string, array> $names_meta Nome completo => meta de cada ability registrada no site.
 * @return array<string, array>
 */
function core_readonly_abilities( array $external, array $names_meta ): array {
	$known = array( 'core/get-site-info', 'core/get-environment-info' );
	foreach ( $names_meta as $name => $meta ) {
		$name = (string) $name;
		if ( 0 !== strpos( $name, 'core/' ) || empty( $meta['annotations']['readonly'] ) || isset( $external[ $name ] ) ) {
			continue;
		}
		$external[ $name ] = array(
			'group'    => 'admin',
			'readonly' => true,
			'default'  => in_array( $name, $known, true ),
		);
	}
	return $external;
}

add_filter(
	'site_mcp_external_abilities',
	static function ( array $external ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $external;
		}
		$names_meta = array();
		foreach ( wp_get_abilities() as $ability ) {
			$names_meta[ $ability->get_name() ] = (array) $ability->get_meta();
		}
		return core_readonly_abilities( $external, $names_meta );
	}
);
