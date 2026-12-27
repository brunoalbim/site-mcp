<?php
/**
 * Módulo de Configurações globais: o tema ativa, o plugin executa.
 *
 * As ferramentas ler-configuracoes e atualizar-configuracoes só existem quando
 * o tema (ou um plugin) chama Options::register() dentro de site_mcp_define,
 * normalmente em inc/mcp-site/configuracoes-globais.php:
 *
 *     add_action( 'site_mcp_define', static function () {
 *         if ( ! method_exists( '\SiteMcp\Options', 'register' ) ) {
 *             return;
 *         }
 *         \SiteMcp\Options::register( 'meu_tema_options', array(
 *             'fields'   => meu_tema_option_fields(),
 *             'sanitize' => 'meu_tema_sanitize_options',
 *         ) );
 *     } );
 *
 * Regras de segurança (permissão, chaves conhecidas, valores simples, segredos
 * e sanitização obrigatória) ficam aqui e chegam aos sites pelas atualizações
 * do plugin. Contrato completo: docs/integracao-tema.md.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Configurações globais registradas pelo tema.
 */
final class Options {

	/** @var string Nome da option (array) registrada pelo tema. */
	private static $name = '';

	/** @var array<string, array> Campos conhecidos: chave => label, type, description. */
	private static $fields = array();

	/** @var callable|null Sanitização informada pelo tema. */
	private static $sanitize = null;

	/**
	 * Ativa as ferramentas de Configurações globais para uma option do tipo array.
	 *
	 * Chame uma única vez, dentro do action site_mcp_define.
	 *
	 * @param string $option Nome da option (a mesma do register_setting()).
	 * @param array  $args {
	 *     @type array    $fields   Chave => array( 'label' => …, 'type' => text|email|url|tel|textarea|number|boolean, 'description' => … ).
	 *     @type callable $sanitize Recebe o array completo e devolve o array limpo. Recomendado; sem ele,
	 *                              vale o sanitize_callback do register_setting() registrado em init.
	 * }
	 * @return bool Se as ferramentas foram definidas.
	 */
	public static function register( string $option, array $args = array() ): bool {
		if ( '' !== self::$name ) {
			_doing_it_wrong( __METHOD__, esc_html( 'As Configurações globais já foram registradas com a option ' . self::$name . '.' ), '1.1.0' );
			return false;
		}
		if ( ! preg_match( '/^[a-z0-9_\-]{1,191}$/', $option ) ) {
			_doing_it_wrong( __METHOD__, esc_html( "Nome de option inválido: {$option}" ), '1.1.0' );
			return false;
		}
		if ( isset( $args['sanitize'] ) && ! is_callable( $args['sanitize'] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( 'O argumento sanitize precisa ser um callable.' ), '1.1.0' );
			return false;
		}

		self::$name     = $option;
		self::$fields   = self::normalize_fields( (array) ( $args['fields'] ?? array() ) );
		self::$sanitize = $args['sanitize'] ?? null;
		self::define_tools();
		return true;
	}

	/** Se algum tema ou plugin ativou o módulo nesta requisição. */
	public static function is_registered(): bool {
		return '' !== self::$name;
	}

	public static function name(): string {
		return self::$name;
	}

	/**
	 * Campos conhecidos, sem os que têm cara de segredo.
	 *
	 * @return array<string, array>
	 */
	public static function fields(): array {
		return self::$fields;
	}

	/** Campos com cara de segredo nunca são lidos nem gravados pelo MCP. */
	public static function is_secret( string $key ): bool {
		return (bool) preg_match( '/pass|secret|token|api_?key|private|senha/i', $key );
	}

	/**
	 * Sanitização: a informada no register() ou a do register_setting().
	 *
	 * @return callable|null
	 */
	public static function sanitizer() {
		if ( is_callable( self::$sanitize ) ) {
			return self::$sanitize;
		}
		$settings = function_exists( 'get_registered_settings' ) ? get_registered_settings() : array();
		$callback = $settings[ self::$name ]['sanitize_callback'] ?? null;
		return is_callable( $callback ) ? $callback : null;
	}

	/**
	 * Valores atuais sem segredos, com os campos conhecidos sempre presentes.
	 *
	 * @return array<string, mixed>
	 */
	public static function values(): array {
		$values = get_option( self::$name, array() );
		$values = is_array( $values ) ? $values : array();
		foreach ( array_keys( self::$fields ) as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				$values[ $key ] = '';
			}
		}
		foreach ( array_keys( $values ) as $key ) {
			if ( self::is_secret( (string) $key ) ) {
				unset( $values[ $key ] );
			}
		}
		return $values;
	}

	/**
	 * Aplica alterações parciais e grava passando pela sanitização.
	 *
	 * @param array $changes Chave => novo valor.
	 * @return array|\WP_Error Valores salvos ou erro.
	 */
	public static function update( array $changes ) {
		$current = get_option( self::$name, array() );
		$current = is_array( $current ) ? $current : array();
		$known   = array_unique( array_merge( array_keys( $current ), array_keys( self::$fields ) ) );
		foreach ( $changes as $key => $value ) {
			$key = (string) $key;
			if ( ! in_array( $key, $known, true ) || self::is_secret( $key ) ) {
				/* translators: %s: chave do campo. */
				return Util::error( 'mcp_unknown_option', sprintf( __( 'O campo "%s" não existe nas Configurações globais.', 'site-mcp' ), $key ) );
			}
			if ( ! is_scalar( $value ) && null !== $value ) {
				/* translators: %s: chave do campo. */
				return Util::error( 'mcp_invalid_option', sprintf( __( 'O campo "%s" aceita apenas texto, número ou booleano.', 'site-mcp' ), $key ) );
			}
			$current[ $key ] = $value;
		}
		$sanitize = self::sanitizer();
		if ( ! $sanitize ) {
			return Util::error( 'mcp_options_unsanitized', __( 'As Configurações globais não têm sanitização: informe sanitize no Options::register() ou chame register_setting() com sanitize_callback no hook init.', 'site-mcp' ), 500 );
		}
		update_option( self::$name, call_user_func( $sanitize, $current ) );
		return self::values();
	}

	/**
	 * @param array $fields Campos informados pelo tema.
	 * @return array<string, array>
	 */
	private static function normalize_fields( array $fields ): array {
		$clean = array();
		foreach ( $fields as $key => $field ) {
			$key = (string) $key;
			if ( '' === $key || self::is_secret( $key ) ) {
				continue;
			}
			$field         = is_array( $field ) ? $field : array( 'label' => (string) $field );
			$clean[ $key ] = array(
				'label'       => (string) ( $field['label'] ?? $key ),
				'type'        => (string) ( $field['type'] ?? 'text' ),
				'description' => (string) ( $field['description'] ?? '' ),
			);
		}
		return $clean;
	}

	/**
	 * Campos que mudaram, com o valor de antes e o de depois da sanitização,
	 * para o registro: telefone "1" → "2" (1.5.1+). Vazio quando nada mudou.
	 *
	 * @param array    $before Option antes da gravação.
	 * @param array    $after  Option depois da gravação.
	 * @param string[] $keys   Chaves enviadas.
	 */
	public static function log_changes( array $before, array $after, array $keys ): string {
		$parts = array();
		foreach ( $keys as $key ) {
			$old = array_key_exists( $key, $before ) ? $before[ $key ] : null;
			$new = array_key_exists( $key, $after ) ? $after[ $key ] : null;
			if ( $old !== $new ) {
				$parts[] = sprintf( '%1$s %2$s → %3$s', $key, self::log_value( $old ), self::log_value( $new ) );
			}
		}
		return implode( '; ', $parts );
	}

	/** @param mixed $value */
	private static function log_value( $value ): string {
		if ( null === $value ) {
			return '-';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return '"' . ( mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 59 ) . '…' : $text ) . '"';
	}

	/** Permissão comum às duas ferramentas. */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	private static function define_tools(): void {
		Catalog::define(
			'ler-configuracoes',
			array(
				'label'        => __( 'Ler Configurações globais', 'site-mcp' ),
				'description'  => __( 'Lê as Configurações globais do site: contatos, redes sociais, links legais, CTAs e demais dados usados no layout.', 'site-mcp' ),
				'group'        => 'configuracoes',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => array( __CLASS__, 'can_manage' ),
				'execute'      => static function () {
					return array(
						'values' => self::values(),
						'fields' => self::fields(),
					);
				},
			)
		);

		Catalog::define(
			'atualizar-configuracoes',
			array(
				'label'        => __( 'Atualizar Configurações globais', 'site-mcp' ),
				'description'  => __( 'Atualiza campos existentes das Configurações globais. Envie só as chaves que mudam; chaves desconhecidas são recusadas. Os valores passam pela sanitização do tema.', 'site-mcp' ),
				'group'        => 'configuracoes',
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'values' => array(
							'type'        => 'object',
							'description' => 'Chave => novo valor (ver ler-configuracoes).',
						),
					),
					array( 'values' )
				),
				'permission'   => array( __CLASS__, 'can_manage' ),
				'execute'      => static function ( $input ) {
					$changes = (array) ( $input['values'] ?? array() );
					$before  = get_option( self::$name, array() );
					$result  = self::update( $changes );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$entry = self::log_changes( is_array( $before ) ? $before : array(), (array) get_option( self::$name, array() ), array_map( 'strval', array_keys( $changes ) ) );
					if ( '' !== $entry ) {
						Control::log_tool( 'atualizar-configuracoes', $entry );
					}
					return array( 'values' => $result );
				},
			)
		);
	}
}
