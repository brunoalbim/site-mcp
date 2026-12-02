<?php
/**
 * WooCommerce: inclui no servidor as abilities nativas do WooCommerce.
 *
 * O WooCommerce registra abilities de produtos e pedidos (woocommerce/*) a
 * partir da 10.9. O Site MCP não reescreve essas tools: só as expõe no servidor,
 * sujeitas aos interruptores do painel. Tools que excluem dados (nome com
 * "delete" ou anotação destructive) começam desligadas. Necessidades da loja
 * que o WooCommerce não cobre viram ferramentas do site em inc/mcp-site/.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

add_filter(
	'site_mcp_external_abilities',
	static function ( array $external ): array {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wp_get_abilities' ) ) {
			return $external;
		}
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( 0 === strpos( $name, 'woocommerce/' ) && ! isset( $external[ $name ] ) ) {
				$external[ $name ] = array( 'group' => 'woocommerce' );
			}
		}
		return $external;
	}
);
