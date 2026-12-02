<?php
/**
 * Fluxo OAuth do Site MCP com stubs mínimos do WordPress.
 *
 * Uso: php tests/oauth_flow_test.php. Imprime "OK" ou a primeira asserção que
 * falhou. Não substitui o teste ponta a ponta em um WordPress real (e2e/).
 */

namespace {
	define( 'ABSPATH', '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	$GLOBALS['opts'] = array();
	$GLOBALS['now']  = 0;

	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
	function get_transient( $k ) { return get_option( '_t_' . $k ); }
	function set_transient( $k, $v, $e = 0 ) { return update_option( '_t_' . $k, $v ); }
	function delete_transient( $k ) { return delete_option( '_t_' . $k ); }
	function add_action( ...$a ) {}
	function add_filter( ...$a ) {}
	function do_action( ...$a ) {}
	function apply_filters( $tag, $value, ...$a ) { return $value; }
	function wp_next_scheduled( ...$a ) { return true; }
	function get_file_data( $file, $headers ) { return array( 'name' => 'Site MCP', 'version' => '1.0.0' ); }
	function plugin_basename( $file ) { return 'site-mcp/site-mcp.php'; }
	function register_deactivation_hook( ...$a ) {}
	function get_site_transient( $k ) { return get_option( '_st_' . $k ); }
	function set_site_transient( $k, $v, $e = 0 ) { return update_option( '_st_' . $k, $v ); }
	function delete_site_transient( $k ) { return delete_option( '_st_' . $k ); }
	function rest_url( $path = '' ) { return 'https://site.test/wp-json/' . ltrim( $path, '/' ); }
	function rest_get_url_prefix() { return 'wp-json'; }
	function home_url( $p = '' ) { return 'https://site.test' . $p; }
	function site_url( $p = '', $s = null ) { return 'https://site.test/' . ltrim( $p, '/' ); }
	function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
	function get_bloginfo( $k = '' ) { return 'version' === $k ? '6.9' : 'Site Teste'; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
	function __( $s, $d = null ) { return $s; }
	function wp_unslash( $v ) { return $v; }
	function esc_url_raw( $u ) { return $u; }
	function is_ssl() { return true; }
	function wp_get_environment_type() { return 'production'; }
	function wp_http_validate_url( $u ) { return $u; }
	function wp_safe_remote_get( ...$a ) { return new WP_Error(); }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function user_can( $user, $cap ) { return 7 === (int) ( is_object( $user ) ? $user->ID : $user ); }
	function get_userdata( $id ) { return 7 === (int) $id ? (object) array( 'ID' => 7 ) : false; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }

	class WP_Error {}
	class WP_REST_Response {
		public $data; public $status; public $headers = array();
		public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
		public function header( $k, $v ) { $this->headers[ $k ] = $v; }
		public function get_status() { return $this->status; }
		public function get_data() { return $this->data; }
	}
	class WP_REST_Request {
		public $params; public $json; public $route;
		public function __construct( array $params = array(), $json = null, $route = '' ) { $this->params = $params; $this->json = $json; $this->route = $route; }
		public function get_param( $k ) { return $this->params[ $k ] ?? null; }
		public function get_json_params() { return $this->json; }
		public function get_body_params() { return $this->params; }
		public function get_route() { return $this->route; }
	}

	require dirname( __DIR__ ) . '/site-mcp.php';
}

namespace SiteMcp {

	function check( bool $ok, string $message ): void {
		if ( ! $ok ) {
			echo "FAIL: {$message}\n";
			exit( 1 );
		}
	}

	function token( array $params ): \WP_REST_Response {
		return OAuth::rest_token( new \WP_REST_Request( $params ) );
	}

	function auth_as( string $token, string $path = '' ): int {
		$_SERVER['REQUEST_URI']        = '' !== $path ? $path : '/wp-json/' . Config::get()->ns() . '/mcp';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		return (int) OAuth::authenticate( false );
	}

	$config = Config::get();
	update_option( $config->key( 'ativo' ), true );
	check( OAuth::is_enabled(), 'OAuth enabled by default when the server is on' );

	$resource = OAuth::resource();
	check( 'https://site.test/wp-json/site-mcp/mcp' === $resource, 'resource is /wp-json/site-mcp/mcp' );
	check( 'site-mcp-autorizar' === Authorization::action(), 'login action is site-mcp-autorizar' );
	$meta = OAuth::server_metadata();
	check( array( 'S256' ) === $meta['code_challenge_methods_supported'], 'PKCE S256 advertised' );
	check( true === $meta['client_id_metadata_document_supported'], 'CIMD advertised' );
	check( in_array( 'none', $meta['token_endpoint_auth_methods_supported'], true ), 'public clients advertised' );
	check( ! in_array( 'client_secret_basic', $meta['token_endpoint_auth_methods_supported'], true ), 'no client_secret_basic' );
	check( OAuth::protected_resource_metadata()['resource'] === $config->endpoint_url(), 'PRM resource equals the endpoint exactly' );

	// DCR.
	$callback = 'https://claude.ai/api/mcp/auth_callback';
	$reg      = OAuth::rest_register( new \WP_REST_Request( array(), array( 'client_name' => 'Claude', 'redirect_uris' => array( $callback ) ) ) );
	check( 201 === $reg->get_status(), 'DCR returns 201' );
	$client_id = $reg->get_data()['client_id'];
	$bad       = OAuth::rest_register( new \WP_REST_Request( array(), array( 'redirect_uris' => array( 'https://evil.example/cb' ) ) ) );
	check( 400 === $bad->get_status(), 'DCR rejects hosts outside the allowlist' );
	check( null === OAuth::validate_client_redirect( $client_id, $callback ), 'registered redirect accepted' );
	check( null !== OAuth::validate_client_redirect( $client_id, 'https://claude.ai/other' ), 'unregistered redirect rejected' );
	check( null !== OAuth::validate_client_redirect( 'mcp_unknown', $callback ), 'unknown client rejected' );

	$verifier  = OAuthUtil::random_secret();
	$challenge = OAuthUtil::base64url( hash( 'sha256', $verifier, true ) );
	$code_data = array( 'client_id' => $client_id, 'redirect_uri' => $callback, 'code_challenge' => $challenge, 'scope' => array( 'mcp' ), 'user_id' => 7 );

	// Wrong verifier consumes the code (single use).
	$code = OAuth::issue_code( $code_data );
	$res  = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier . 'x' ) );
	check( 'invalid_grant' === $res->get_data()['error'], 'wrong PKCE verifier rejected' );
	$res = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier ) );
	check( 'invalid_grant' === $res->get_data()['error'], 'code is single use' );

	$code = OAuth::issue_code( $code_data );
	$res  = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier, 'resource' => 'https://other.test/mcp' ) );
	check( 'invalid_target' === $res->get_data()['error'], 'foreign resource rejected' );

	$code = OAuth::issue_code( $code_data );
	$res  = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier, 'resource' => $config->endpoint_url() . '/' ) );
	check( 200 === $res->get_status(), 'code exchanged: ' . json_encode( $res->get_data() ) );
	check( 'no-store' === $res->headers['Cache-Control'], 'token response is no-store' );
	$tokens = $res->get_data();
	check( 'Bearer' === $tokens['token_type'] && 3600 === $tokens['expires_in'], 'Bearer token with expiry' );

	// Bearer on the MCP route only.
	check( 7 === auth_as( $tokens['access_token'] ), 'access token authenticates the MCP route' );
	check( 0 === auth_as( $tokens['access_token'], '/wp-json/wp/v2/users' ), 'token is ignored outside the MCP route' );
	check( 0 === auth_as( $tokens['access_token'] . 'x' ), 'tampered token rejected' );
	check( 0 === auth_as( $tokens['refresh_token'] ), 'refresh token is not an access token' );

	// 401 challenge.
	auth_as( 'bad' );
	$challenge_response = OAuth::challenge( new \WP_REST_Response( null, 401 ), null, new \WP_REST_Request( array(), null, '/' . $config->ns() . '/mcp' ) );
	check( false !== strpos( $challenge_response->headers['WWW-Authenticate'] ?? '', 'resource_metadata="' . OAuth::resource_metadata_url() . '"' ), '401 carries resource_metadata' );
	$other = OAuth::challenge( new \WP_REST_Response( null, 401 ), null, new \WP_REST_Request( array(), null, '/wp/v2/posts' ) );
	check( empty( $other->headers ), 'other routes are untouched' );

	// Refresh rotation.
	$res = token( array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'refresh_token' => $tokens['refresh_token'] ) );
	check( 200 === $res->get_status(), 'refresh works' );
	$rotated = $res->get_data();
	check( $rotated['refresh_token'] !== $tokens['refresh_token'], 'refresh token rotated' );
	check( 0 === auth_as( $tokens['access_token'] ), 'old access token invalid after refresh' );
	check( 7 === auth_as( $rotated['access_token'] ), 'new access token valid' );
	$res = token( array( 'grant_type' => 'refresh_token', 'client_id' => 'mcp_other', 'refresh_token' => $rotated['refresh_token'] ) );
	check( 'invalid_client' === $res->get_data()['error'], 'refresh bound to the client' );

	// Reuse of the previous refresh token: tolerated right after rotation, revoked later.
	$res = token( array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'refresh_token' => $tokens['refresh_token'] ) );
	check( 200 === $res->get_status(), 'previous refresh tolerated inside the grace window' );
	$latest = $res->get_data();
	list( $grant_id ) = OAuthUtil::split_token( $latest['refresh_token'] );
	$grant               = OAuth::grant( $grant_id );
	$grant['rotated_at'] = time() - 600;
	update_option( $config->key( 'grant_' . $grant_id ), $grant );
	$res = token( array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'refresh_token' => $rotated['refresh_token'] ) );
	check( 'invalid_grant' === $res->get_data()['error'], 'late reuse of an old refresh token is rejected' );
	check( null === OAuth::grant( $grant_id ), 'late reuse revokes the connection' );
	check( 0 === auth_as( $latest['access_token'] ), 'revoked connection no longer authenticates' );

	// Revocation endpoint.
	$code = OAuth::issue_code( $code_data );
	$res  = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier ) );
	$fresh = $res->get_data();
	check( 7 === auth_as( $fresh['access_token'] ), 'second connection works' );
	OAuth::rest_revoke( new \WP_REST_Request( array( 'token' => $fresh['refresh_token'], 'client_id' => $client_id ) ) );
	check( 0 === auth_as( $fresh['access_token'] ), 'revoke endpoint ends the connection' );

	// Disabled OAuth or server: no Bearer authentication.
	$code = OAuth::issue_code( $code_data );
	$res  = token( array( 'grant_type' => 'authorization_code', 'client_id' => $client_id, 'code' => $code, 'redirect_uri' => $callback, 'code_verifier' => $verifier ) );
	$last = $res->get_data();
	OAuth::save_settings( false, array( 'claude.ai' ) );
	check( 0 === auth_as( $last['access_token'] ), 'OAuth off stops Bearer authentication' );
	OAuth::save_settings( true, array( 'claude.ai', 'bad host!', '*.example.com' ) );
	check( array( 'claude.ai', '*.example.com' ) === OAuth::settings()['hosts'], 'host list is sanitized' );
	update_option( $config->key( 'ativo' ), false );
	check( 0 === auth_as( $last['access_token'] ), 'server off stops Bearer authentication' );

	echo "OK\n";
}
