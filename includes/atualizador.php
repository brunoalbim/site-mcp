<?php
/**
 * Atualização pelo release público do GitHub, no fluxo nativo do WordPress.
 *
 * O cabeçalho "Update URI: https://github.com/brunoalbim/site-mcp" faz o
 * WordPress perguntar ao filtro update_plugins_github.com. A resposta vem da
 * API pública de releases (sem token), com cache de 12 horas; o pacote é o
 * asset site-mcp.zip do release. Atualizações automáticas e o botão
 * "Atualizar agora" seguem funcionando como em qualquer plugin.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Atualizador do plugin.
 */
final class Updater {

	const REPO  = 'brunoalbim/site-mcp';
	const ASSET = 'site-mcp.zip';
	const TTL   = 12 * HOUR_IN_SECONDS;

	public static function boot(): void {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 4 );
		add_filter( 'plugin_action_links_' . plugin_basename( SITE_MCP_FILE ), array( __CLASS__, 'links' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 2 );
		register_deactivation_hook( SITE_MCP_FILE, array( __CLASS__, 'deactivate' ) );
	}

	/**
	 * @param array|false $update      Atualização encontrada por outro filtro.
	 * @param array       $plugin_data Cabeçalho do plugin.
	 * @param string      $plugin_file Arquivo do plugin.
	 * @param string[]    $locales     Idiomas.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file, $locales ) {
		if ( plugin_basename( SITE_MCP_FILE ) !== $plugin_file ) {
			return $update;
		}
		$release = self::latest();
		if ( ! $release ) {
			return $update;
		}
		return array(
			'id'           => 'https://github.com/' . self::REPO,
			'slug'         => Config::SLUG,
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => $release['package'],
			'requires'     => Config::MIN_WP,
			'requires_php' => '7.4',
		);
	}

	/**
	 * Último release publicado: versão e URL do asset.
	 *
	 * @return array{version:string,package:string}|null
	 */
	public static function latest(): ?array {
		$key    = Config::get()->key( 'release' );
		$cached = get_site_transient( $key );
		// "Verificar novamente" em Painel › Atualizações ignora o cache.
		$forced = is_admin() && ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( is_array( $cached ) && ! $forced ) {
			return $cached['version'] ? $cached : null;
		}
		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		$release = array(
			'version' => '',
			'package' => '',
		);
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$tag  = is_array( $data ) ? ltrim( (string) ( $data['tag_name'] ?? '' ), 'vV' ) : '';
			foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
				if ( self::ASSET === ( $asset['name'] ?? '' ) && preg_match( '/^\d+\.\d+\.\d+$/', $tag ) ) {
					$release = array(
						'version' => $tag,
						'package' => esc_url_raw( (string) $asset['browser_download_url'] ),
					);
				}
			}
		}
		// Falha ou release sem asset: guarda vazio por 1 hora para não consultar a cada página.
		set_site_transient( $key, $release, $release['version'] ? self::TTL : HOUR_IN_SECONDS );
		return $release['version'] ? $release : null;
	}

	/**
	 * Link "Configurações" na lista de plugins.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( Config::get()->page_url() ) . '">' . esc_html__( 'Configurações', 'site-mcp' ) . '</a>' );
		return $links;
	}

	/**
	 * Limpa o cache do release depois de atualizar o plugin.
	 *
	 * @param object $upgrader Upgrader.
	 * @param array  $options  Opções da atualização.
	 */
	public static function flush( $upgrader, $options ): void {
		if ( 'plugin' === ( $options['type'] ?? '' ) ) {
			delete_site_transient( Config::get()->key( 'release' ) );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'site_mcp_diario' );
		delete_site_transient( Config::get()->key( 'release' ) );
	}
}
