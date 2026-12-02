<?php
/**
 * Servidor OAuth 2.1 do MCP: conectores web (claude.ai, ChatGPT) e clientes
 * que preferem login no navegador (Claude Code, Codex).
 *
 * Segue a especificação de autorização do MCP:
 * - 401 com WWW-Authenticate: Bearer resource_metadata="…" no endpoint MCP;
 * - Protected Resource Metadata (RFC 9728) e Authorization Server Metadata
 *   (RFC 8414), também nos caminhos /.well-known/ com sufixo;
 * - registro por Client ID Metadata Document (CIMD) e por Dynamic Client
 *   Registration (RFC 7591);
 * - authorization code com PKCE S256 obrigatório, parâmetro resource
 *   (RFC 8707) e token preso ao endpoint do Site MCP;
 * - refresh token com rotação; revogação (RFC 7009).
 *
 * O usuário entra com a própria conta do WordPress e aprova na tela de
 * consentimento (oauth-autorizacao.php); o token herda as permissões dele.
 * Tokens são guardados só como hash (sha256) em options sem autoload.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Funções puras (sem WordPress), testadas em tests/oauth_util_test.php.
 */
final class OAuthUtil {

	public static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	public static function random_secret( int $bytes = 32 ): string {
		return self::base64url( random_bytes( $bytes ) );
	}

	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/** PKCE S256 (RFC 7636): verifier de 43 a 128 caracteres não reservados. */
	public static function pkce_valid( string $verifier, string $challenge ): bool {
		if ( ! preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) || '' === $challenge ) {
			return false;
		}
		return hash_equals( $challenge, self::base64url( hash( 'sha256', $verifier, true ) ) );
	}

	public static function is_loopback_host( string $host ): bool {
		$host = strtolower( trim( $host, '[]' ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/** URI canônica do recurso: esquema e host em minúsculas, sem porta padrão, barra final, query ou fragmento. */
	public static function normalize_resource( string $uri ): string {
		$parts = parse_url( trim( $uri ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$port   = ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) ? 0 : $port;
		$path   = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		return $scheme . '://' . strtolower( $parts['host'] ) . ( $port ? ':' . $port : '' ) . $path;
	}

	/** Redirect URI aceitável: https, ou http só em loopback; sem fragmento e sem credenciais. */
	public static function redirect_scheme_ok( string $uri ): bool {
		$parts = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		return 'https' === $scheme || ( 'http' === $scheme && self::is_loopback_host( $parts['host'] ) );
	}

	/** Host do redirect está na lista permitida (exato ou *.dominio); loopback sempre permitido. */
	public static function host_allowed( string $uri, array $hosts ): bool {
		$host = strtolower( (string) parse_url( $uri, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( '' === $host ) {
			return false;
		}
		if ( self::is_loopback_host( $host ) ) {
			return true;
		}
		foreach ( $hosts as $allowed ) {
			$allowed = strtolower( trim( (string) $allowed ) );
			if ( '' === $allowed ) {
				continue;
			}
			if ( $host === $allowed ) {
				return true;
			}
			if ( 0 === strpos( $allowed, '*.' ) && substr( $host, -strlen( substr( $allowed, 1 ) ) ) === substr( $allowed, 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Comparação exata com os redirect URIs registrados. Em loopback a porta é
	 * ignorada (RFC 8252 §7.3), o resto continua exato.
	 */
	public static function redirect_matches( string $provided, array $registered ): bool {
		foreach ( $registered as $uri ) {
			$uri = (string) $uri;
			if ( hash_equals( $uri, $provided ) ) {
				return true;
			}
			$a = parse_url( $uri ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			$b = parse_url( $provided ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			if ( ! is_array( $a ) || ! is_array( $b ) || empty( $a['host'] ) || empty( $b['host'] ) ) {
				continue;
			}
			if ( self::is_loopback_host( $a['host'] ) && self::is_loopback_host( $b['host'] )
				&& 'http' === strtolower( (string) ( $a['scheme'] ?? '' ) ) && 'http' === strtolower( (string) ( $b['scheme'] ?? '' ) )
				&& ( $a['path'] ?? '' ) === ( $b['path'] ?? '' ) && ( $a['query'] ?? '' ) === ( $b['query'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Separa um token "<id>.<segredo>".
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function split_token( string $token ): ?array {
		if ( ! preg_match( '/^([a-f0-9]{24})\.([A-Za-z0-9_-]{40,})$/', $token, $match ) ) {
			return null;
		}
		return array( $match[1], $match[2] );
	}

	/**
	 * Escopos pedidos que o servidor conhece; vazio vira "mcp".
	 *
	 * @return string[]
	 */
	public static function scopes( string $requested ): array {
		$scopes = array_values( array_intersect( array_unique( preg_split( '/\s+/', trim( $requested ) ) ?: array() ), array( 'mcp', 'offline_access' ) ) );
		if ( ! in_array( 'mcp', $scopes, true ) ) {
			array_unshift( $scopes, 'mcp' );
		}
		return $scopes;
	}
}

/**
 * Servidor de autorização e validação dos tokens Bearer.
 */
final class OAuth {

	const ACCESS_TTL      = HOUR_IN_SECONDS;
	const REFRESH_TTL     = 30 * DAY_IN_SECONDS;
	const CODE_TTL        = 600;
	const REUSE_GRACE     = 120;
	const MAX_CLIENTS     = 200;
	const DEFAULT_HOSTS   = array( 'claude.ai', 'claude.com', 'chatgpt.com', 'chat.openai.com' );
	const SCOPES          = array( 'mcp', 'offline_access' );
	const AUTHORIZE_PARAM = array( 'response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource' );

	/** @var bool|null Requisição trouxe Bearer inválido (para o erro invalid_token). */
	private static $bearer_failed = null;

	public static function boot(): void {
		add_filter( 'determine_current_user', array( __CLASS__, 'authenticate' ), 30 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'challenge' ), 10, 3 );
		add_action( 'init', array( __CLASS__, 'well_known' ), 1 );
		add_action( 'site_mcp_diario', array( __CLASS__, 'cleanup' ) );
		if ( ! wp_next_scheduled( 'site_mcp_diario' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'site_mcp_diario' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Configuração                                                        */
	/* ------------------------------------------------------------------ */

	public static function settings(): array {
		$stored = get_option( Config::get()->key( 'oauth' ), array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled' => array_key_exists( 'enabled', $stored ) ? (bool) $stored['enabled'] : true,
			'hosts'   => isset( $stored['hosts'] ) && is_array( $stored['hosts'] ) ? array_values( array_filter( array_map( 'strval', $stored['hosts'] ) ) ) : self::DEFAULT_HOSTS,
		);
	}

	public static function save_settings( bool $enabled, array $hosts ): void {
		$clean = array();
		foreach ( $hosts as $host ) {
			$host = strtolower( trim( (string) $host ) );
			if ( preg_match( '/^(\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host ) ) {
				$clean[] = $host;
			}
		}
		update_option(
			Config::get()->key( 'oauth' ),
			array(
				'enabled' => $enabled,
				'hosts'   => array_values( array_unique( $clean ) ),
			),
			false
		);
	}

	public static function is_enabled(): bool {
		return Config::get()->is_active() && self::settings()['enabled'];
	}

	/** HTTPS obrigatório, salvo ambiente local. */
	public static function transport_ok(): bool {
		return is_ssl() || 0 === strpos( home_url(), 'https://' ) || 'local' === wp_get_environment_type();
	}

	/** Links permanentes amigáveis: o recurso MCP não pode depender de ?rest_route=. */
	public static function permalinks_ok(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/* ------------------------------------------------------------------ */
	/* URLs e metadados                                                    */
	/* ------------------------------------------------------------------ */

	public static function resource(): string {
		return OAuthUtil::normalize_resource( Config::get()->endpoint_url() );
	}

	public static function issuer(): string {
		return untrailingslashit( rest_url( Config::get()->route_namespace() . '/oauth' ) );
	}

	private static function oauth_url( string $path ): string {
		return rest_url( Config::get()->route_namespace() . '/oauth/' . $path );
	}

	public static function resource_metadata_url(): string {
		return self::oauth_url( 'protected-resource' );
	}

	/** Caminho da URL (sem host), para os /.well-known/ com sufixo. */
	private static function path_of( string $url ): string {
		return rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}

	public static function protected_resource_metadata(): array {
		return array(
			'resource'                 => Config::get()->endpoint_url(),
			'authorization_servers'    => array( self::issuer() ),
			'scopes_supported'         => array( 'mcp' ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => get_bloginfo( 'name' ),
		);
	}

	public static function server_metadata(): array {
		return array(
			'issuer'                                 => self::issuer(),
			'authorization_endpoint'                 => self::oauth_url( 'authorize' ),
			'token_endpoint'                         => self::oauth_url( 'token' ),
			'registration_endpoint'                  => self::oauth_url( 'register' ),
			'revocation_endpoint'                    => self::oauth_url( 'revoke' ),
			'response_types_supported'               => array( 'code' ),
			'response_modes_supported'               => array( 'query' ),
			'grant_types_supported'                  => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'       => array( 'S256' ),
			// client_secret_basic não: o WordPress trataria o Basic como senha de aplicativo.
			'token_endpoint_auth_methods_supported'  => array( 'none', 'client_secret_post' ),
			'revocation_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post' ),
			'scopes_supported'                       => self::SCOPES,
			'client_id_metadata_document_supported'  => true,
			'authorization_response_iss_parameter_supported' => true,
		);
	}

	/**
	 * /.well-known/ com sufixo de caminho, quando o servidor web entrega a
	 * requisição ao WordPress. O endpoint MCP aponta o metadado também pelo
	 * cabeçalho, e o metadado do servidor existe ainda como rota REST.
	 */
	public static function well_known(): void {
		if ( ! self::is_enabled() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = rtrim( (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		if ( false === strpos( $path, '/.well-known/' ) ) {
			return;
		}
		$issuer   = self::path_of( self::issuer() );
		$resource = self::path_of( Config::get()->endpoint_url() );
		$routes   = array(
			'/.well-known/oauth-protected-resource' . $resource  => 'protected_resource_metadata',
			'/.well-known/oauth-authorization-server' . $issuer => 'server_metadata',
			'/.well-known/openid-configuration' . $issuer       => 'server_metadata',
		);
		foreach ( $routes as $route => $method ) {
			if ( $path === $route || substr( $path, -strlen( $route ) ) === $route ) {
				status_header( 200 );
				header( 'Content-Type: application/json; charset=utf-8' );
				header( 'Access-Control-Allow-Origin: *' );
				header( 'Cache-Control: public, max-age=300' );
				echo wp_json_encode( call_user_func( array( __CLASS__, $method ) ), JSON_UNESCAPED_SLASHES );
				exit;
			}
		}
	}

	public static function routes(): void {
		if ( ! self::is_enabled() ) {
			return;
		}
		$ns     = Config::get()->route_namespace();
		$public = '__return_true';
		register_rest_route( $ns, '/oauth/protected-resource', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_resource_metadata' ), 'permission_callback' => $public ) );
		foreach ( array( '/oauth/.well-known/oauth-authorization-server', '/oauth/.well-known/openid-configuration', '/oauth/metadata' ) as $route ) {
			register_rest_route( $ns, $route, array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_server_metadata' ), 'permission_callback' => $public ) );
		}
		register_rest_route( $ns, '/oauth/authorize', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_authorize' ), 'permission_callback' => $public ) );
		register_rest_route( $ns, '/oauth/token', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_token' ), 'permission_callback' => $public ) );
		register_rest_route( $ns, '/oauth/register', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_register' ), 'permission_callback' => $public ) );
		register_rest_route( $ns, '/oauth/revoke', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_revoke' ), 'permission_callback' => $public ) );
	}

	public static function rest_resource_metadata(): WP_REST_Response {
		return self::json( self::protected_resource_metadata(), 200, false );
	}

	public static function rest_server_metadata(): WP_REST_Response {
		return self::json( self::server_metadata(), 200, false );
	}

	private static function json( array $data, int $status = 200, bool $no_store = true ): WP_REST_Response {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', $no_store ? 'no-store' : 'public, max-age=300' );
		if ( $no_store ) {
			$response->header( 'Pragma', 'no-cache' );
		}
		return $response;
	}

	private static function error( string $error, string $description, int $status = 400 ): WP_REST_Response {
		return self::json(
			array(
				'error'             => $error,
				'error_description' => $description,
			),
			$status
		);
	}

	/* ------------------------------------------------------------------ */
	/* Clientes: DCR e CIMD                                                */
	/* ------------------------------------------------------------------ */

	private static function clients(): array {
		$clients = get_option( Config::get()->key( 'oauth_clients' ), array() );
		return is_array( $clients ) ? $clients : array();
	}

	private static function save_clients( array $clients ): void {
		if ( count( $clients ) > self::MAX_CLIENTS ) {
			uasort(
				$clients,
				static function ( $a, $b ) {
					return (int) ( $a['last_used'] ?? $a['created'] ) <=> (int) ( $b['last_used'] ?? $b['created'] );
				}
			);
			$clients = array_slice( $clients, -self::MAX_CLIENTS, null, true );
		}
		update_option( Config::get()->key( 'oauth_clients' ), $clients, false );
	}

	/**
	 * Cliente pelo client_id: registrado por DCR ou documento CIMD (URL https).
	 *
	 * @return array|null name, redirect_uris, secret_hash, source.
	 */
	public static function client( string $client_id ): ?array {
		if ( '' === $client_id ) {
			return null;
		}
		if ( 0 === strpos( $client_id, 'https://' ) ) {
			return self::cimd_client( $client_id );
		}
		$clients = self::clients();
		return isset( $clients[ $client_id ] ) ? $clients[ $client_id ] + array( 'source' => 'dcr' ) : null;
	}

	private static function cimd_client( string $url ): ?array {
		if ( ! wp_http_validate_url( $url ) ) {
			return null;
		}
		$cache_key = Config::get()->key( 'cimd_' . md5( $url ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 3,
				'limit_response_size' => 20480,
				'headers'             => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$doc = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $doc ) || ( $doc['client_id'] ?? '' ) !== $url || empty( $doc['redirect_uris'] ) || ! is_array( $doc['redirect_uris'] ) ) {
			return null;
		}
		$client = array(
			'name'          => sanitize_text_field( (string) ( $doc['client_name'] ?? wp_parse_url( $url, PHP_URL_HOST ) ) ),
			'redirect_uris' => array_values( array_filter( array_map( 'strval', $doc['redirect_uris'] ), array( OAuthUtil::class, 'redirect_scheme_ok' ) ) ),
			'secret_hash'   => '',
			'source'        => 'cimd',
		);
		set_transient( $cache_key, $client, HOUR_IN_SECONDS );
		return $client;
	}

	/** Valida client_id e redirect_uri antes de qualquer redirecionamento. */
	public static function validate_client_redirect( string $client_id, string $redirect_uri ): ?string {
		$client = self::client( $client_id );
		if ( ! $client ) {
			return __( 'Aplicativo desconhecido (client_id inválido).', 'site-mcp' );
		}
		if ( ! OAuthUtil::redirect_scheme_ok( $redirect_uri ) || ! OAuthUtil::redirect_matches( $redirect_uri, $client['redirect_uris'] ) ) {
			return __( 'O endereço de retorno (redirect_uri) não pertence a este aplicativo.', 'site-mcp' );
		}
		if ( ! OAuthUtil::host_allowed( $redirect_uri, self::settings()['hosts'] ) ) {
			/* translators: %s: domínio. */
			return sprintf( __( 'O domínio %s não está na lista de retornos permitidos do painel Integração com IA (MCP).', 'site-mcp' ), (string) wp_parse_url( $redirect_uri, PHP_URL_HOST ) );
		}
		return null;
	}

	public static function rest_register( WP_REST_Request $request ): WP_REST_Response {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$limit = Config::get()->key( 'dcr_' . md5( $ip ) );
		$count = (int) get_transient( $limit );
		if ( $count >= 20 ) {
			return self::error( 'slow_down', __( 'Muitos registros deste endereço; tente mais tarde.', 'site-mcp' ), 429 );
		}
		set_transient( $limit, $count + 1, HOUR_IN_SECONDS );

		$body     = $request->get_json_params();
		$body     = is_array( $body ) ? $body : $request->get_body_params();
		$redirect = isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] ) ? array_values( array_map( 'strval', $body['redirect_uris'] ) ) : array();
		if ( ! $redirect || count( $redirect ) > 10 ) {
			return self::error( 'invalid_redirect_uri', 'redirect_uris is required.' );
		}
		foreach ( $redirect as $uri ) {
			if ( ! OAuthUtil::redirect_scheme_ok( $uri ) ) {
				return self::error( 'invalid_redirect_uri', 'redirect_uris must use https (or http on localhost).' );
			}
			if ( ! OAuthUtil::host_allowed( $uri, self::settings()['hosts'] ) ) {
				return self::error( 'invalid_redirect_uri', 'redirect_uri host is not allowed by this site.' );
			}
		}
		$method = (string) ( $body['token_endpoint_auth_method'] ?? 'none' );
		if ( ! in_array( $method, array( 'none', 'client_secret_post' ), true ) ) {
			return self::error( 'invalid_client_metadata', 'token_endpoint_auth_method must be none or client_secret_post.' );
		}
		$client_id = 'mcp_' . bin2hex( random_bytes( 16 ) );
		$secret    = 'client_secret_post' === $method ? OAuthUtil::random_secret() : '';
		$name      = sanitize_text_field( (string) ( $body['client_name'] ?? '' ) );
		$clients   = self::clients();

		$clients[ $client_id ] = array(
			'name'          => '' !== $name ? mb_substr( $name, 0, 100 ) : (string) wp_parse_url( $redirect[0], PHP_URL_HOST ),
			'redirect_uris' => $redirect,
			'secret_hash'   => '' !== $secret ? OAuthUtil::hash( $secret ) : '',
			'created'       => time(),
		);
		self::save_clients( $clients );

		$data = array(
			'client_id'                  => $client_id,
			'client_id_issued_at'        => time(),
			'client_name'                => $clients[ $client_id ]['name'],
			'redirect_uris'              => $redirect,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $method,
		);
		if ( '' !== $secret ) {
			$data['client_secret']            = $secret;
			$data['client_secret_expires_at'] = 0;
		}
		return self::json( $data, 201 );
	}

	/** Cliente confidencial: confere client_secret (client_secret_post). */
	private static function client_authenticated( array $client, WP_REST_Request $request ): bool {
		if ( empty( $client['secret_hash'] ) ) {
			return true;
		}
		$secret = (string) $request->get_param( 'client_secret' );
		return '' !== $secret && hash_equals( $client['secret_hash'], OAuthUtil::hash( $secret ) );
	}

	/* ------------------------------------------------------------------ */
	/* Autorização                                                         */
	/* ------------------------------------------------------------------ */

	/** Redireciona para a tela de login e consentimento do WordPress. */
	public static function rest_authorize( WP_REST_Request $request ): WP_REST_Response {
		$args = array( 'action' => Authorization::action() );
		foreach ( self::AUTHORIZE_PARAM as $param ) {
			$value = $request->get_param( $param );
			if ( is_string( $value ) && '' !== $value ) {
				$args[ $param ] = rawurlencode( $value );
			}
		}
		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', add_query_arg( $args, site_url( 'wp-login.php', 'login' ) ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/** Cria o código de autorização (uso único, 10 minutos). */
	public static function issue_code( array $data ): string {
		$code = OAuthUtil::random_secret();
		set_transient( Config::get()->key( 'code_' . OAuthUtil::hash( $code ) ), $data + array( 'expires' => time() + self::CODE_TTL ), self::CODE_TTL );
		return $code;
	}

	/* ------------------------------------------------------------------ */
	/* Token                                                               */
	/* ------------------------------------------------------------------ */

	private static function grant_key( string $id ): string {
		return Config::get()->key( 'grant_' . $id );
	}

	public static function grant( string $id ): ?array {
		$grant = get_option( self::grant_key( $id ), null );
		return is_array( $grant ) ? $grant : null;
	}

	private static function save_grant( string $id, array $grant ): void {
		update_option( self::grant_key( $id ), $grant, false );
		$index = self::grant_index();
		if ( ! isset( $index[ $id ] ) ) {
			$index[ $id ] = (int) $grant['user_id'];
			update_option( Config::get()->key( 'grants' ), $index, false );
		}
	}

	/** @return array<string, int> id => user_id */
	public static function grant_index(): array {
		$index = get_option( Config::get()->key( 'grants' ), array() );
		return is_array( $index ) ? $index : array();
	}

	public static function revoke_grant( string $id ): void {
		delete_option( self::grant_key( $id ) );
		$index = self::grant_index();
		unset( $index[ $id ] );
		update_option( Config::get()->key( 'grants' ), $index, false );
	}

	/**
	 * Conexões ativas, para o painel.
	 *
	 * @return array<string, array>
	 */
	public static function grants(): array {
		$grants = array();
		foreach ( array_keys( self::grant_index() ) as $id ) {
			$grant = self::grant( (string) $id );
			if ( $grant ) {
				$grants[ (string) $id ] = $grant;
			} else {
				self::revoke_grant( (string) $id );
			}
		}
		return $grants;
	}

	/** Emite um novo par de tokens para a conexão e devolve a resposta OAuth. */
	private static function issue_tokens( string $id, array $grant ): WP_REST_Response {
		$access  = OAuthUtil::random_secret();
		$refresh = OAuthUtil::random_secret();
		$now     = time();

		$grant['prev_refresh_hash'] = $grant['refresh_hash'] ?? '';
		$grant['rotated_at']        = $now;
		$grant['access_hash']       = OAuthUtil::hash( $access );
		$grant['access_expires']    = $now + self::ACCESS_TTL;
		$grant['refresh_hash']      = OAuthUtil::hash( $refresh );
		$grant['refresh_expires']   = $now + self::REFRESH_TTL;
		self::save_grant( $id, $grant );

		return self::json(
			array(
				'access_token'  => $id . '.' . $access,
				'token_type'    => 'Bearer',
				'expires_in'    => self::ACCESS_TTL,
				'refresh_token' => $id . '.' . $refresh,
				'scope'         => implode( ' ', $grant['scope'] ),
			)
		);
	}

	public static function rest_token( WP_REST_Request $request ): WP_REST_Response {
		$type      = (string) $request->get_param( 'grant_type' );
		$client_id = (string) $request->get_param( 'client_id' );
		$resource  = (string) $request->get_param( 'resource' );
		if ( '' !== $resource && OAuthUtil::normalize_resource( $resource ) !== self::resource() ) {
			return self::error( 'invalid_target', 'The resource does not match this MCP server.' );
		}
		$client = self::client( $client_id );
		if ( ! $client ) {
			return self::error( 'invalid_client', 'Unknown client_id.', 401 );
		}
		if ( ! self::client_authenticated( $client, $request ) ) {
			return self::error( 'invalid_client', 'Client authentication failed.', 401 );
		}

		if ( 'authorization_code' === $type ) {
			$code = (string) $request->get_param( 'code' );
			$key  = Config::get()->key( 'code_' . OAuthUtil::hash( $code ) );
			$data = '' !== $code ? get_transient( $key ) : false;
			delete_transient( $key ); // Uso único.
			if ( ! is_array( $data ) || (int) $data['expires'] < time() ) {
				return self::error( 'invalid_grant', 'Invalid or expired authorization code.' );
			}
			if ( $data['client_id'] !== $client_id || $data['redirect_uri'] !== (string) $request->get_param( 'redirect_uri' ) ) {
				return self::error( 'invalid_grant', 'client_id or redirect_uri does not match the authorization request.' );
			}
			if ( ! OAuthUtil::pkce_valid( (string) $request->get_param( 'code_verifier' ), (string) $data['code_challenge'] ) ) {
				return self::error( 'invalid_grant', 'PKCE verification failed.' );
			}
			$user = get_userdata( (int) $data['user_id'] );
			if ( ! $user || ! user_can( $user, 'edit_posts' ) ) {
				return self::error( 'invalid_grant', 'The user can no longer use this server.' );
			}
			$id = bin2hex( random_bytes( 12 ) );
			return self::issue_tokens(
				$id,
				array(
					'user_id'     => (int) $data['user_id'],
					'client_id'   => $client_id,
					'client_name' => (string) $client['name'],
					'redirect'    => (string) wp_parse_url( $data['redirect_uri'], PHP_URL_HOST ),
					'scope'       => (array) $data['scope'],
					'resource'    => self::resource(),
					'created'     => time(),
					'last_used'   => time(),
				)
			);
		}

		if ( 'refresh_token' === $type ) {
			$parts = OAuthUtil::split_token( (string) $request->get_param( 'refresh_token' ) );
			$grant = $parts ? self::grant( $parts[0] ) : null;
			if ( ! $parts || ! $grant || $grant['client_id'] !== $client_id ) {
				return self::error( 'invalid_grant', 'Invalid refresh token.' );
			}
			$hash = OAuthUtil::hash( $parts[1] );
			if ( hash_equals( (string) $grant['refresh_hash'], $hash ) ) {
				if ( (int) $grant['refresh_expires'] < time() ) {
					self::revoke_grant( $parts[0] );
					return self::error( 'invalid_grant', 'Refresh token expired.' );
				}
			} elseif ( ! empty( $grant['prev_refresh_hash'] ) && hash_equals( (string) $grant['prev_refresh_hash'], $hash ) ) {
				// Repetição do token anterior: tolerada logo após a rotação (resposta perdida); depois, sinal de roubo.
				if ( time() - (int) $grant['rotated_at'] > self::REUSE_GRACE ) {
					self::revoke_grant( $parts[0] );
					return self::error( 'invalid_grant', 'Refresh token reuse detected; the connection was revoked.' );
				}
			} else {
				return self::error( 'invalid_grant', 'Invalid refresh token.' );
			}
			$user = get_userdata( (int) $grant['user_id'] );
			if ( ! $user || ! user_can( $user, 'edit_posts' ) ) {
				self::revoke_grant( $parts[0] );
				return self::error( 'invalid_grant', 'The user can no longer use this server.' );
			}
			return self::issue_tokens( $parts[0], $grant );
		}

		return self::error( 'unsupported_grant_type', 'Use authorization_code or refresh_token.' );
	}

	public static function rest_revoke( WP_REST_Request $request ): WP_REST_Response {
		$parts = OAuthUtil::split_token( (string) $request->get_param( 'token' ) );
		$grant = $parts ? self::grant( $parts[0] ) : null;
		if ( $parts && $grant && $grant['client_id'] === (string) $request->get_param( 'client_id' ) ) {
			$hash = OAuthUtil::hash( $parts[1] );
			if ( hash_equals( (string) $grant['refresh_hash'], $hash ) || hash_equals( (string) $grant['access_hash'], $hash ) ) {
				self::revoke_grant( $parts[0] );
			}
		}
		return self::json( array() ); // RFC 7009: sempre 200.
	}

	/* ------------------------------------------------------------------ */
	/* Recurso: autenticação Bearer e desafio 401                          */
	/* ------------------------------------------------------------------ */

	/** A requisição é para o endpoint MCP do Site MCP? */
	public static function is_mcp_request(): bool {
		$route = '/' . Config::get()->route_namespace() . '/' . Config::get()->route();
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return 0 === strpos( sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ), $route ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$uri = rtrim( $uri, '/' );
		return '' !== $uri && substr( $uri, -strlen( '/' . rest_get_url_prefix() . $route ) ) === '/' . rest_get_url_prefix() . $route;
	}

	private static function bearer(): string {
		$header = '';
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$header = (string) wp_unslash( $_SERVER[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				break;
			}
		}
		if ( '' === $header && function_exists( 'getallheaders' ) ) {
			foreach ( (array) getallheaders() as $name => $value ) {
				if ( 'authorization' === strtolower( (string) $name ) ) {
					$header = (string) $value;
				}
			}
		}
		return preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $match ) ? $match[1] : '';
	}

	/**
	 * determine_current_user: Bearer válido no endpoint MCP vira o usuário que autorizou.
	 *
	 * @param int|false $user_id Usuário já identificado.
	 * @return int|false
	 */
	public static function authenticate( $user_id ) {
		if ( ! empty( $user_id ) || ! self::is_enabled() || ! self::is_mcp_request() ) {
			return $user_id;
		}
		$token = self::bearer();
		if ( '' === $token ) {
			return $user_id;
		}
		self::$bearer_failed = true;
		$parts = OAuthUtil::split_token( $token );
		$grant = $parts ? self::grant( $parts[0] ) : null;
		if ( ! $parts || ! $grant || ! hash_equals( (string) $grant['access_hash'], OAuthUtil::hash( $parts[1] ) ) ) {
			return $user_id;
		}
		if ( (int) $grant['access_expires'] < time() || ( $grant['resource'] ?? '' ) !== self::resource() ) {
			return $user_id;
		}
		self::$bearer_failed = false;
		if ( time() - (int) ( $grant['last_used'] ?? 0 ) > 300 ) {
			$grant['last_used'] = time();
			update_option( self::grant_key( $parts[0] ), $grant, false );
		}
		return (int) $grant['user_id'];
	}

	/**
	 * Acrescenta o desafio WWW-Authenticate ao 401 do endpoint MCP, que é o que
	 * faz o cliente iniciar o login OAuth.
	 *
	 * @param mixed $result  Resposta.
	 * @param mixed $server  Servidor REST.
	 * @param mixed $request Requisição.
	 * @return mixed
	 */
	public static function challenge( $result, $server, $request ) {
		if ( ! self::is_enabled() || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		$route = '/' . Config::get()->route_namespace() . '/' . Config::get()->route();
		if ( 0 !== strpos( $request->get_route(), $route ) || 401 !== $result->get_status() ) {
			return $result;
		}
		$header = sprintf( 'Bearer resource_metadata="%s", scope="mcp"', self::resource_metadata_url() );
		if ( self::$bearer_failed ) {
			$header .= ', error="invalid_token"';
		}
		$result->header( 'WWW-Authenticate', $header );
		return $result;
	}

	/** Limpeza diária: conexões com refresh vencido e clientes DCR sem uso há 90 dias. */
	public static function cleanup(): void {
		foreach ( self::grants() as $id => $grant ) {
			if ( (int) $grant['refresh_expires'] < time() ) {
				self::revoke_grant( $id );
			}
		}
		$used    = array_column( self::grants(), 'client_id' );
		$clients = self::clients();
		foreach ( $clients as $client_id => $client ) {
			if ( ! in_array( $client_id, $used, true ) && (int) $client['created'] < time() - 90 * DAY_IN_SECONDS ) {
				unset( $clients[ $client_id ] );
			}
		}
		update_option( Config::get()->key( 'oauth_clients' ), $clients, false );
	}
}
