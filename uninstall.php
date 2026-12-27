<?php
/**
 * Remove os dados do Site MCP ao excluir o plugin.
 *
 * Apaga estado, ferramentas, registro, configurações do OAuth, clientes,
 * conexões autorizadas, caches, instruções para a IA, os guias escritos no
 * painel (CPT site_mcp_guia, com as revisões), os envios de mídia pendentes
 * e as versões guardadas dos menus (todos em options site_mcp_*). Não toca em conteúdo, mídia ou opções do
 * tema: as ferramentas só os editavam.
 *
 * @package SiteMcp
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

wp_clear_scheduled_hook( 'site_mcp_diario' );

// Options site_mcp_* (estado, ferramentas, registro, OAuth, clientes, conexões).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'site_mcp_' ) . '%', $wpdb->esc_like( '_transient_site_mcp_' ) . '%', $wpdb->esc_like( '_transient_timeout_site_mcp_' ) . '%' ) );
foreach ( (array) $names as $name ) {
	delete_option( $name );
}
delete_site_transient( 'site_mcp_release' );

// Guias escritos no painel; wp_delete_post() leva junto revisões e metadados.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$guides = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'site_mcp_guia' ) );
foreach ( (array) $guides as $guide_id ) {
	wp_delete_post( (int) $guide_id, true );
}
