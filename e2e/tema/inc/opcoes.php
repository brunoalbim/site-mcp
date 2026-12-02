<?php
/**
 * Configurações globais mínimas, expostas ao MCP pelo filtro site_mcp_option_name.
 *
 * @package McpTeste
 */

defined( 'ABSPATH' ) || exit;

function mcp_teste_option_fields(): array {
	return array(
		'email'         => array( 'label' => 'E-mail', 'type' => 'email' ),
		'telefone'      => array( 'label' => 'Telefone', 'type' => 'tel' ),
		'instagram_url' => array( 'label' => 'Instagram (link)', 'type' => 'url' ),
		'cta_texto'     => array( 'label' => 'Texto do CTA', 'type' => 'text' ),
	);
}

function mcp_teste_sanitize_options( $values ): array {
	$values = is_array( $values ) ? $values : array();
	$clean  = array();
	foreach ( mcp_teste_option_fields() as $key => $field ) {
		$value = $values[ $key ] ?? '';
		if ( 'email' === $field['type'] ) {
			$clean[ $key ] = sanitize_email( $value );
		} elseif ( 'url' === $field['type'] ) {
			$clean[ $key ] = esc_url_raw( $value );
		} else {
			$clean[ $key ] = sanitize_text_field( $value );
		}
	}
	return $clean;
}

// Em init (não só admin_init): o MCP grava pela REST API e precisa da sanitização registrada.
add_action(
	'init',
	static function () {
		register_setting( 'mcp_teste', 'mcp_teste_options', array( 'type' => 'array', 'sanitize_callback' => 'mcp_teste_sanitize_options', 'default' => array() ) );
	}
);

add_action(
	'admin_menu',
	static function () {
		add_options_page(
			'Configurações globais',
			'Configurações globais',
			'manage_options',
			'mcp-teste-opcoes',
			static function () {
				$values = get_option( 'mcp_teste_options', array() );
				echo '<div class="wrap"><h1>Configurações globais</h1><form method="post" action="options.php">';
				settings_fields( 'mcp_teste' );
				echo '<table class="form-table">';
				foreach ( mcp_teste_option_fields() as $key => $field ) {
					printf(
						'<tr><th><label for="%1$s">%2$s</label></th><td><input class="regular-text" id="%1$s" name="mcp_teste_options[%1$s]" value="%3$s"></td></tr>',
						esc_attr( $key ),
						esc_html( $field['label'] ),
						esc_attr( $values[ $key ] ?? '' )
					);
				}
				echo '</table>';
				submit_button();
				echo '</form></div>';
			}
		);
	}
);

add_action(
	'after_switch_theme',
	static function () {
		add_option( 'mcp_teste_options', array_fill_keys( array_keys( mcp_teste_option_fields() ), '' ) );
	}
);

// Contrato com o servidor MCP: nome da option e rótulos dos campos.
add_filter( 'site_mcp_option_name', static function () { return 'mcp_teste_options'; } );
add_filter( 'site_mcp_option_fields', 'mcp_teste_option_fields' );
