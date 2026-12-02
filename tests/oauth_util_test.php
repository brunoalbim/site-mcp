<?php
/**
 * Funções de segurança do OAuth (OAuthUtil), sem WordPress.
 *
 * Uso: php tests/oauth_util_test.php. Imprime "OK" ou a primeira asserção que falhou.
 */

define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
require dirname( __DIR__ ) . '/includes/oauth.php';

use SiteMcp\OAuthUtil as U;

function check( $ok, string $message ): void {
	if ( ! $ok ) {
		echo "FAIL: {$message}\n";
		exit( 1 );
	}
}

$verifier  = 'dBjftJeZ4CVP-mJ92K9qBMFpuzcy4vXrYDK-ROfFs4x';
$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
check( U::pkce_valid( $verifier, $challenge ), 'PKCE S256 valid' );
check( ! U::pkce_valid( $verifier . 'x', $challenge ), 'PKCE wrong verifier' );
check( ! U::pkce_valid( 'short', $challenge ), 'PKCE short verifier' );
check( ! U::pkce_valid( $verifier, '' ), 'PKCE empty challenge' );

check( U::redirect_scheme_ok( 'https://claude.ai/api/mcp/auth_callback' ), 'https redirect' );
check( ! U::redirect_scheme_ok( 'http://evil.com/cb' ), 'http non-loopback redirect' );
check( U::redirect_scheme_ok( 'http://localhost:3118/callback' ), 'loopback http redirect' );
check( ! U::redirect_scheme_ok( 'https://claude.ai/cb#frag' ), 'fragment rejected' );
check( ! U::redirect_scheme_ok( 'javascript:alert(1)' ), 'javascript rejected' );

check( U::redirect_matches( 'https://claude.ai/api/mcp/auth_callback', array( 'https://claude.ai/api/mcp/auth_callback' ) ), 'exact match' );
check( ! U::redirect_matches( 'https://claude.ai/api/mcp/auth_callback/x', array( 'https://claude.ai/api/mcp/auth_callback' ) ), 'path suffix rejected' );
check( U::redirect_matches( 'http://localhost:51234/callback', array( 'http://localhost/callback' ) ), 'loopback port ignored' );
check( U::redirect_matches( 'http://127.0.0.1:51234/callback', array( 'http://127.0.0.1/callback' ) ), 'loopback ip port ignored' );
check( ! U::redirect_matches( 'http://localhost:51234/other', array( 'http://localhost/callback' ) ), 'loopback path must match' );
check( ! U::redirect_matches( 'https://localhost.evil.com/callback', array( 'http://localhost/callback' ) ), 'fake localhost rejected' );

check( U::host_allowed( 'https://claude.ai/api/mcp/auth_callback', array( 'claude.ai' ) ), 'allowed host' );
check( ! U::host_allowed( 'https://evilclaude.ai/cb', array( 'claude.ai' ) ), 'suffix host rejected' );
check( ! U::host_allowed( 'https://claude.ai.evil.com/cb', array( 'claude.ai' ) ), 'prefix host rejected' );
check( U::host_allowed( 'https://a.example.com/cb', array( '*.example.com' ) ), 'wildcard subdomain' );
check( ! U::host_allowed( 'https://example.com.evil.net/cb', array( '*.example.com' ) ), 'wildcard suffix attack rejected' );
check( U::host_allowed( 'http://localhost:9/cb', array() ), 'loopback always allowed' );

check( 'https://site.com/wp-json/site-mcp/mcp' === U::normalize_resource( 'HTTPS://Site.COM:443/wp-json/site-mcp/mcp/' ), 'resource normalized' );
check( 'https://site.com/wp-json/site-mcp/mcp' === U::normalize_resource( 'https://site.com/wp-json/site-mcp/mcp?x=1#y' ), 'query and fragment dropped' );
check( 'https://site.com:8443/mcp' === U::normalize_resource( 'https://site.com:8443/mcp' ), 'custom port kept' );
check( '' === U::normalize_resource( 'not a url' ), 'invalid resource' );

check( array( str_repeat( 'a', 24 ), str_repeat( 'B', 43 ) ) === U::split_token( str_repeat( 'a', 24 ) . '.' . str_repeat( 'B', 43 ) ), 'token split' );
check( null === U::split_token( 'x.y' ), 'malformed token' );
check( null === U::split_token( str_repeat( 'a', 24 ) . '.' . str_repeat( 'B', 43 ) . ' ' ), 'token with trailing space' );
check( array( 'mcp' ) === U::scopes( '' ), 'default scope' );
$scopes = U::scopes( 'offline_access admin mcp' );
sort( $scopes );
check( array( 'mcp', 'offline_access' ) === $scopes, 'unknown scopes dropped' );
check( 43 === strlen( U::random_secret() ), 'secret length' );

echo "OK\n";
