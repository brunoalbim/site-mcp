<?php
/**
 * Tools das Configurações globais do site (Options Page do tema ou de um plugin).
 *
 * Contrato com o módulo de opções (tema ou plugin), que informa o nome da option:
 *
 *     add_filter( 'site_mcp_option_name', function () {
 *         return 'meu_tema_options';
 *     } );
 *
 * Opcionalmente, rótulos e tipos dos campos pelo filtro
 * site_mcp_option_fields (chave => label, type). A gravação passa pelo
 * sanitize_callback de register_setting(), que precisa ser registrado no hook
 * init (requisições REST não disparam admin_init), ou pelo callable do filtro
 * site_mcp_option_sanitize; sem nenhum dos dois, a tool recusa gravar.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Acesso às Configurações globais.
 */
final class Options {

	public static function name(): string {
		return (string) apply_filters( 'site_mcp_option_name', '' );
	}

	/** Campos com cara de segredo nunca são lidos nem gravados pelo MCP. */
	public static function is_secret( string $key ): bool {
		return (bool) preg_match( '/pass|secret|token|api_?key|private|senha/i', $key );
	}

	/**
	 * Rótulos e tipos conhecidos dos campos.
	 *
	 * @return array<string, array>
	 */
	public static function fields(): array {
		return (array) apply_filters( 'site_mcp_option_fields', array() );
	}

	/**
	 * Sanitização da option: a do register_setting() ou a do filtro
	 * site_mcp_option_sanitize. Requisições REST não disparam
	 * admin_init, então o setting precisa ser registrado em init.
	 *
	 * @return callable|null
	 */
	public static function sanitizer() {
		$settings = function_exists( 'get_registered_settings' ) ? get_registered_settings() : array();
		$callback = $settings[ self::name() ]['sanitize_callback'] ?? null;
		$callback = apply_filters( 'site_mcp_option_sanitize', $callback );
		return is_callable( $callback ) ? $callback : null;
	}

	/**
	 * Valores atuais sem segredos.
	 *
	 * @return array<string, mixed>
	 */
	public static function values(): array {
		$values = get_option( self::name(), array() );
		$values = is_array( $values ) ? $values : array();
		foreach ( self::fields() as $key => $field ) {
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
}

add_action(
	'site_mcp_define',
	static function () {
		Catalog::define(
			'ler-configuracoes',
			array(
				'label'        => __( 'Ler Configurações globais', 'site-mcp' ),
				'description'  => __( 'Lê as Configurações globais do site: contatos, redes sociais, links legais, CTAs e demais dados usados no layout.', 'site-mcp' ),
				'group'        => 'configuracoes',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					if ( '' === Options::name() ) {
						return Util::error( 'mcp_options_unavailable', __( 'Nenhum tema ou plugin informou a option das Configurações globais (filtro site_mcp_option_name).', 'site-mcp' ), 404 );
					}
					return current_user_can( 'manage_options' );
				},
				'execute'      => static function () {
					return array(
						'values' => Options::values(),
						'fields' => Options::fields(),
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
				'permission'   => static function () {
					if ( '' === Options::name() ) {
						return Util::error( 'mcp_options_unavailable', __( 'Nenhum tema ou plugin informou a option das Configurações globais (filtro site_mcp_option_name).', 'site-mcp' ), 404 );
					}
					return current_user_can( 'manage_options' );
				},
				'execute'      => static function ( $input ) {
					$name    = Options::name();
					$current = get_option( $name, array() );
					$current = is_array( $current ) ? $current : array();
					$known   = array_unique( array_merge( array_keys( $current ), array_keys( Options::fields() ) ) );
					$changes = (array) ( $input['values'] ?? array() );
					foreach ( $changes as $key => $value ) {
						$key = (string) $key;
						if ( ! in_array( $key, $known, true ) || Options::is_secret( $key ) ) {
							/* translators: %s: chave do campo. */
							return Util::error( 'mcp_unknown_option', sprintf( __( 'O campo "%s" não existe nas Configurações globais.', 'site-mcp' ), $key ) );
						}
						if ( ! is_scalar( $value ) && null !== $value ) {
							/* translators: %s: chave do campo. */
							return Util::error( 'mcp_invalid_option', sprintf( __( 'O campo "%s" aceita apenas texto, número ou booleano.', 'site-mcp' ), $key ) );
						}
						$current[ $key ] = $value;
					}
					$sanitize = Options::sanitizer();
					if ( ! $sanitize ) {
						return Util::error( 'mcp_options_unsanitized', __( 'A sanitização das Configurações globais não está registrada nesta requisição: chame register_setting() no hook init (não só em admin_init) ou informe o filtro site_mcp_option_sanitize.', 'site-mcp' ), 500 );
					}
					update_option( $name, call_user_func( $sanitize, $current ) );
					return array( 'values' => Options::values() );
				},
			)
		);
	}
);
