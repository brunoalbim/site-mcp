<?php
/**
 * Catálogo de tools e controle de ativação pelo painel.
 *
 * Toda tool do plugin (e as do site) passa por Catalog::define(): o catálogo registra a
 * ability somente com o servidor ligado e a tool ativa no painel, e envolve o
 * permission_callback com a mesma checagem (segunda barreira). Abilities de
 * terceiros (core, WooCommerce, plugins) entram no servidor por
 * Catalog::external() ou pelo filtro site_mcp_abilities e também
 * respeitam os interruptores do painel.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Catálogo das tools expostas pelo servidor MCP do site.
 */
final class Catalog {

	/** @var array<string, array> Tools definidas no catálogo, por nome curto. */
	private static $tools = array();

	/** @var array<string, array> Abilities de terceiros, por nome completo. */
	private static $external = array();

	/**
	 * Rótulos dos grupos exibidos no painel.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'instrucoes'     => __( 'Instruções para a IA', 'site-mcp' ),
			'conteudo'       => __( 'Conteúdo', 'site-mcp' ),
			'configuracoes'  => __( 'Configurações globais', 'site-mcp' ),
			'midia-menus'    => __( 'Mídia e menus', 'site-mcp' ),
			'menus-exclusao' => __( 'Menus: exclusão e restauração', 'site-mcp' ),
			'woocommerce'    => __( 'WooCommerce', 'site-mcp' ),
			'admin'          => __( 'Administração (somente leitura)', 'site-mcp' ),
			'site'           => __( 'Ferramentas do site', 'site-mcp' ),
			'outras'         => __( 'Outras abilities', 'site-mcp' ),
		);
	}

	/**
	 * Define uma tool (do plugin, do tema ou de outro plugin do site).
	 *
	 * @param string $short Nome curto (letras minúsculas, números e hífen), ex.: consultar-agenda.
	 * @param array  $spec  label, description, group, readonly, destructive, idempotent,
	 *                      input_schema, output_schema, permission (callable), execute (callable)
	 *                      e, opcionalmente, default (1.3.0+): false faz a tool começar
	 *                      desligada no painel até o admin ligar.
	 */
	public static function define( string $short, array $spec ): void {
		if ( ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $short ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Nome de tool inválido: {$short}" ), '1.0.0' );
			return;
		}
		if ( empty( $spec['permission'] ) || ! is_callable( $spec['permission'] ) || empty( $spec['execute'] ) || ! is_callable( $spec['execute'] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "A tool {$short} precisa de permission e execute." ), '1.0.0' );
			return;
		}
		self::$tools[ $short ] = array_merge(
			array(
				'label'         => $short,
				'description'   => $short,
				'group'         => 'site',
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'default'       => null,
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema' => array( 'type' => 'object' ),
			),
			$spec
		);
	}

	/**
	 * Inclui no servidor uma ability registrada por terceiros (core, WooCommerce, plugin).
	 *
	 * @param string $name Nome completo, ex.: core/get-site-info.
	 * @param array  $spec group e, opcionalmente, label, description, readonly, destructive
	 *                     e default (estado inicial no painel antes de uma escolha salva).
	 */
	public static function external( string $name, array $spec = array() ): void {
		self::$external[ $name ] = array_merge( array( 'group' => 'outras' ), $spec );
	}

	/** @var bool */
	private static $loaded = false;

	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'load' ), 1 );
		if ( ! Config::get()->abilities_supported() ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Carrega as definições depois de init (traduções e tipos de conteúdo prontos).
	 *
	 * Tools do plugin e do site (tema, outros plugins) são definidas no action site_mcp_define:
	 *
	 *     add_action( 'site_mcp_define', function () {
	 *         \SiteMcp\Catalog::define( 'consultar-agenda', array( ... ) );
	 *     } );
	 */
	public static function load(): void {
		if ( self::$loaded || ! did_action( 'init' ) ) {
			return;
		}
		self::$loaded = true;
		do_action( 'site_mcp_define' );
	}

	public static function register_category(): void {
		if ( ! Config::get()->is_active() ) {
			return;
		}
		$config = Config::get();
		wp_register_ability_category(
			$config->ns(),
			array(
				'label'       => $config->name,
				/* translators: %s: nome do site. */
				'description' => sprintf( __( 'Ferramentas do site %s expostas pelo Site MCP.', 'site-mcp' ), get_bloginfo( 'name' ) ),
			)
		);
	}

	public static function register_abilities(): void {
		$config = Config::get();
		if ( ! $config->is_active() ) {
			return;
		}
		self::load();
		foreach ( self::$tools as $short => $spec ) {
			$name = $config->ability( $short );
			$destructive = ! empty( $spec['destructive'] );
			$default     = isset( $spec['default'] ) ? (bool) $spec['default'] : null;
			if ( ! Control::is_enabled( $name, $destructive, $default ) ) {
				continue;
			}
			$permission = $spec['permission'];
			wp_register_ability(
				$name,
				array(
					'label'               => $spec['label'],
					'description'         => $spec['description'],
					'category'            => $config->ns(),
					'input_schema'        => $spec['input_schema'],
					'output_schema'       => $spec['output_schema'],
					'execute_callback'    => $spec['execute'],
					'permission_callback' => static function ( $input = null ) use ( $name, $permission, $destructive, $default ) {
						if ( ! Config::get()->is_active() || ! Control::is_enabled( $name, $destructive, $default ) ) {
							return new WP_Error( 'mcp_tool_disabled', __( 'Esta ferramenta está desativada no painel do site.', 'site-mcp' ), array( 'status' => 403 ) );
						}
						return call_user_func( $permission, is_array( $input ) ? $input : array() );
					},
					'meta'                => array(
						'annotations'  => array(
							'readonly'    => (bool) $spec['readonly'],
							'destructive' => (bool) $spec['destructive'],
							'idempotent'  => (bool) $spec['idempotent'],
						),
						'show_in_rest' => false,
						'mcp'          => array(
							'public' => false,
							'type'   => 'tool',
						),
					),
				)
			);
		}
	}

	/**
	 * Todas as tools conhecidas (tema + terceiros), por nome completo, para o painel e o servidor.
	 *
	 * @return array<string, array> label, description, group, readonly, destructive, default, source.
	 */
	public static function all(): array {
		self::load();
		$config = Config::get();
		$items  = array();
		foreach ( self::$tools as $short => $spec ) {
			$items[ $config->ability( $short ) ] = array(
				'label'       => $spec['label'],
				'description' => $spec['description'],
				'group'       => isset( self::groups()[ $spec['group'] ] ) ? $spec['group'] : 'site',
				'readonly'    => (bool) $spec['readonly'],
				'destructive' => (bool) $spec['destructive'],
				'default'     => isset( $spec['default'] ) ? (bool) $spec['default'] : null,
				'source'      => 'site-mcp',
			);
		}

		/**
		 * Abilities de terceiros incluídas no servidor do Site MCP.
		 *
		 * @param array<string, array> $external Nome completo => group, label, description, readonly, destructive.
		 */
		$external = (array) apply_filters( 'site_mcp_external_abilities', self::$external );
		foreach ( $external as $name => $spec ) {
			$name = (string) $name;
			if ( isset( $items[ $name ] ) ) {
				continue;
			}
			$items[ $name ] = self::describe_external( $name, (array) $spec );
		}

		/**
		 * Nomes extras de abilities para o servidor (ferramentas do site, plugins).
		 *
		 * @param string[] $names Nomes completos.
		 */
		$extra = (array) apply_filters( 'site_mcp_abilities', array() );
		foreach ( $extra as $name ) {
			$name = (string) $name;
			if ( '' !== $name && ! isset( $items[ $name ] ) ) {
				$items[ $name ] = self::describe_external( $name, array( 'group' => 'outras' ) );
			}
		}

		return $items;
	}

	/**
	 * Nomes das abilities que o servidor expõe agora: conhecidas, registradas e ativas no painel.
	 *
	 * @return string[]
	 */
	public static function server_abilities(): array {
		$names = array();
		foreach ( self::all() as $name => $item ) {
			if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
				continue;
			}
			if ( ! Control::is_enabled( $name, $item['destructive'], $item['default'] ) ) {
				continue;
			}
			if ( 'admin' === $item['group'] && ! $item['readonly'] ) {
				continue; // Administração é sempre somente leitura.
			}
			$names[] = $name;
		}
		return $names;
	}

	private static function describe_external( string $name, array $spec ): array {
		$ability     = ( function_exists( 'wp_get_ability' ) && wp_has_ability( $name ) ) ? wp_get_ability( $name ) : null;
		$meta        = $ability ? (array) $ability->get_meta() : array();
		$annotations = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
		$group       = isset( $spec['group'] ) && isset( self::groups()[ $spec['group'] ] ) ? $spec['group'] : 'outras';
		return array(
			'label'       => isset( $spec['label'] ) ? (string) $spec['label'] : ( $ability ? $ability->get_label() : $name ),
			'description' => isset( $spec['description'] ) ? (string) $spec['description'] : ( $ability ? $ability->get_description() : '' ),
			'group'       => $group,
			'readonly'    => isset( $spec['readonly'] ) ? (bool) $spec['readonly'] : ! empty( $annotations['readonly'] ),
			'destructive' => isset( $spec['destructive'] ) ? (bool) $spec['destructive'] : ( ! empty( $annotations['destructive'] ) || false !== strpos( $name, 'delete' ) ),
			'default'     => isset( $spec['default'] ) ? (bool) $spec['default'] : null,
			'source'      => $ability ? 'externa' : 'ausente',
		);
	}
}

/**
 * Interruptores do painel: tools e tipos de conteúdo.
 */
final class Control {

	/** Entradas guardadas no registro (configurações e gravações das ferramentas do MCP; 100 até a 1.5.0). */
	const LOG_LIMIT = 500;

	/** @var array|null */
	private static $cache = null;

	private static function data(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( Config::get()->key( 'ferramentas' ), array() );
			self::$cache = array(
				'tools'      => isset( $stored['tools'] ) && is_array( $stored['tools'] ) ? $stored['tools'] : array(),
				'post_types' => isset( $stored['post_types'] ) && is_array( $stored['post_types'] ) ? $stored['post_types'] : array(),
			);
		}
		return self::$cache;
	}

	/**
	 * Tool ativa? Sem escolha salva, vale o default do item; sem default, tools que
	 * excluem ou destroem dados começam desligadas e as demais ligadas.
	 *
	 * @param string    $name        Nome completo.
	 * @param bool      $destructive Exclui ou destrói dados.
	 * @param bool|null $default     Estado inicial declarado (null: pela regra acima).
	 */
	public static function is_enabled( string $name, bool $destructive = false, $default = null ): bool {
		$data = self::data();
		if ( array_key_exists( $name, $data['tools'] ) ) {
			return (bool) $data['tools'][ $name ];
		}
		if ( null !== $default ) {
			return (bool) $default && ! $destructive;
		}
		return ! $destructive;
	}

	/** Já existe escolha salva no painel para a tool? */
	public static function has_choice( string $name ): bool {
		return array_key_exists( $name, self::data()['tools'] );
	}

	public static function post_type_enabled( string $post_type ): bool {
		$data = self::data();
		if ( array_key_exists( $post_type, $data['post_types'] ) ) {
			return (bool) $data['post_types'][ $post_type ];
		}
		return true;
	}

	/**
	 * Salva os interruptores enviados e registra quem alterou. O painel grava um
	 * grupo por vez: o que não vem aqui continua como está.
	 *
	 * @param array<string, bool> $tools      Nome completo => ativo.
	 * @param array<string, bool> $post_types Tipo de conteúdo => ativo.
	 */
	public static function save( array $tools, array $post_types ): void {
		$before = self::data();
		$data   = array(
			'tools'      => array_merge( $before['tools'], array_map( 'boolval', $tools ) ),
			'post_types' => array_merge( $before['post_types'], array_map( 'boolval', $post_types ) ),
		);
		update_option( Config::get()->key( 'ferramentas' ), $data, false );
		self::$cache = $data;

		$changes = array();
		foreach ( array( 'tools', 'post_types' ) as $section ) {
			foreach ( $data[ $section ] as $name => $on ) {
				$was = array_key_exists( $name, $before[ $section ] ) ? (bool) $before[ $section ][ $name ] : null;
				if ( $was !== $on ) {
					$changes[] = ( $on ? '+' : '-' ) . $name;
				}
			}
		}
		if ( $changes ) {
			self::log( implode( ', ', $changes ) );
		}
	}

	public static function log( string $summary ): void {
		$user = wp_get_current_user();
		$log  = get_option( Config::get()->key( 'registro' ), array() );
		$log  = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'user'    => $user && $user->exists() ? $user->user_login : '-',
				'summary' => mb_substr( $summary, 0, 500 ),
			)
		);
		update_option( Config::get()->key( 'registro' ), array_slice( $log, 0, self::LOG_LIMIT ), false );
	}

	/**
	 * Registra uma gravação feita por uma ferramenta: o usuário e a data entram
	 * sozinhos; aqui vão a ferramenta e o objeto afetado (1.5.0+).
	 *
	 * @param string $short  Nome curto da ferramenta, ex.: criar-menu.
	 * @param string $object O que mudou, ex.: menu 12 (Principal).
	 */
	public static function log_tool( string $short, string $object ): void {
		self::log( 'MCP ' . Config::get()->ability( $short ) . ': ' . $object );
	}

	public static function get_log(): array {
		$log = get_option( Config::get()->key( 'registro' ), array() );
		return is_array( $log ) ? $log : array();
	}
}

/**
 * Utilitários compartilhados pelas abilities.
 */
final class Util {

	public static function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Inteiro de um argumento, com limites. */
	public static function int( array $input, string $key, int $default, int $min = 1, int $max = 100 ): int {
		$value = isset( $input[ $key ] ) ? (int) $input[ $key ] : $default;
		return max( $min, min( $max, $value ) );
	}

	public static function str( array $input, string $key, string $default = '' ): string {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : $default;
	}

	/** Schema de entrada de objeto com default vazio, para tools sem argumento obrigatório. */
	public static function schema( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}
}
