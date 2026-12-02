<?php
/**
 * Endpoint de autorização OAuth: login do WordPress e tela de consentimento.
 *
 * Roda dentro do wp-login.php (ação própria), então usa o login, o 2FA e as
 * proteções que o site já tem. Antes de qualquer redirecionamento confere
 * client_id e redirect_uri; com eles inválidos mostra o erro na tela e nunca
 * redireciona. O código só é emitido depois de o usuário aprovar.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Login e consentimento.
 */
final class Authorization {

	public static function action(): string {
		return Config::SLUG . '-autorizar';
	}

	public static function boot(): void {
		add_action( 'login_form_' . self::action(), array( __CLASS__, 'handle' ) );
	}

	/** @return array<string, string> */
	private static function params(): array {
		$params = array();
		foreach ( OAuth::AUTHORIZE_PARAM as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- parâmetros OAuth; o POST de consentimento confere nonce.
			$value = isset( $_REQUEST[ $name ] ) && is_string( $_REQUEST[ $name ] ) ? (string) wp_unslash( $_REQUEST[ $name ] ) : '';
			if ( '' !== $value ) {
				$params[ $name ] = $value;
			}
		}
		return $params;
	}

	private static function self_url( array $params ): string {
		return add_query_arg( array_map( 'rawurlencode', array( 'action' => self::action() ) + $params ), site_url( 'wp-login.php', 'login' ) );
	}

	/** Volta para o cliente com o resultado (código ou erro). */
	private static function redirect_back( string $redirect_uri, array $args ): void {
		$args['iss'] = OAuth::issuer();
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $args ), $redirect_uri ), 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect_uri validado contra o cliente e a lista de domínios.
		exit;
	}

	private static function fail_back( array $p, string $error, string $description ): void {
		$args = array(
			'error'             => $error,
			'error_description' => $description,
		);
		if ( isset( $p['state'] ) ) {
			$args['state'] = $p['state'];
		}
		self::redirect_back( $p['redirect_uri'], $args );
	}

	public static function handle(): void {
		nocache_headers();
		$p = self::params();

		if ( ! OAuth::is_enabled() ) {
			self::page( __( 'Conexão indisponível', 'site-mcp' ), '<p>' . esc_html__( 'O login OAuth do servidor MCP está desligado neste site.', 'site-mcp' ) . '</p>' );
		}
		$problem = OAuth::validate_client_redirect( $p['client_id'] ?? '', $p['redirect_uri'] ?? '' );
		if ( null !== $problem ) {
			self::page( __( 'Pedido de acesso inválido', 'site-mcp' ), '<p>' . esc_html( $problem ) . '</p>' );
		}

		// Daqui em diante, erros voltam para o cliente.
		if ( ( $p['response_type'] ?? '' ) !== 'code' ) {
			self::fail_back( $p, 'unsupported_response_type', 'Only response_type=code is supported.' );
		}
		if ( empty( $p['code_challenge'] ) || ( $p['code_challenge_method'] ?? '' ) !== 'S256' ) {
			self::fail_back( $p, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
		}
		if ( isset( $p['resource'] ) && OAuthUtil::normalize_resource( $p['resource'] ) !== OAuth::resource() ) {
			self::fail_back( $p, 'invalid_target', 'The resource does not match this MCP server.' );
		}

		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::self_url( $p ) ) );
			exit;
		}

		$user   = wp_get_current_user();
		$client = OAuth::client( $p['client_id'] );
		$host   = (string) wp_parse_url( $p['redirect_uri'], PHP_URL_HOST );
		$nonce  = Config::get()->key( 'autorizar' ) . '|' . md5( $p['client_id'] . '|' . $p['redirect_uri'] . '|' . $p['code_challenge'] );

		if ( ! user_can( $user, 'edit_posts' ) ) {
			self::page(
				__( 'Sem permissão', 'site-mcp' ),
				'<p>' . esc_html__( 'Seu usuário não pode usar o servidor MCP deste site. Entre com uma conta que edite conteúdo (Editor ou superior).', 'site-mcp' ) . '</p>'
				. '<p><a class="button" href="' . esc_url( wp_logout_url( self::self_url( $p ) ) ) . '">' . esc_html__( 'Entrar com outra conta', 'site-mcp' ) . '</a></p>'
			);
		}

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			check_admin_referer( $nonce );
			if ( isset( $_POST['permitir'] ) ) {
				$code = OAuth::issue_code(
					array(
						'client_id'      => $p['client_id'],
						'redirect_uri'   => $p['redirect_uri'],
						'code_challenge' => $p['code_challenge'],
						'scope'          => OAuthUtil::scopes( $p['scope'] ?? '' ),
						'user_id'        => (int) $user->ID,
					)
				);
				Control::log( sprintf( 'Acesso OAuth autorizado: %s (%s) por %s', $client['name'], $host, $user->user_login ) );
				$args = array( 'code' => $code );
				if ( isset( $p['state'] ) ) {
					$args['state'] = $p['state'];
				}
				self::redirect_back( $p['redirect_uri'], $args );
			}
			self::fail_back( $p, 'access_denied', 'The user denied the request.' );
		}

		$roles = array_map(
			static function ( $role ) {
				$names = wp_roles()->get_names();
				return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
			},
			(array) $user->roles
		);
		$body  = '<p>' . sprintf(
			/* translators: 1: aplicativo, 2: site, 3: usuário. */
			esc_html__( '%1$s quer acessar %2$s como %3$s.', 'site-mcp' ),
			'<strong>' . esc_html( $client['name'] ) . '</strong>',
			'<strong>' . esc_html( get_bloginfo( 'name' ) ) . '</strong>',
			'<strong>' . esc_html( $user->display_name ) . '</strong>'
		) . '</p>';
		/* translators: %s: domínio de retorno. */
		$body .= '<p>' . sprintf( esc_html__( 'Depois de aprovar, você volta para: %s', 'site-mcp' ), '<strong>' . esc_html( $host ) . '</strong>' ) . '</p>';
		$body .= '<p>' . sprintf(
			/* translators: %s: papéis do usuário. */
			esc_html__( 'O aplicativo poderá usar as ferramentas ativas em Configurações › Integração com IA (MCP), com as mesmas permissões do seu usuário (%s). Ele não recebe sua senha. Você pode revogar o acesso no seu perfil a qualquer momento.', 'site-mcp' ),
			esc_html( implode( ', ', $roles ) )
		) . '</p>';
		$body .= '<form method="post" action="' . esc_url( self::self_url( $p ) ) . '">';
		$body .= wp_nonce_field( $nonce, '_wpnonce', true, false );
		$body .= '<p class="submit" style="display:flex;gap:8px;justify-content:flex-end">';
		$body .= '<button type="submit" name="negar" value="1" class="button button-large">' . esc_html__( 'Negar', 'site-mcp' ) . '</button>';
		$body .= '<button type="submit" name="permitir" value="1" class="button button-primary button-large">' . esc_html__( 'Permitir acesso', 'site-mcp' ) . '</button>';
		$body .= '</p></form>';
		/* translators: %s: link de troca de conta. */
		$body .= '<p style="margin-top:16px">' . sprintf( esc_html__( 'Não é você? %s', 'site-mcp' ), '<a href="' . esc_url( wp_logout_url( self::self_url( $p ) ) ) . '">' . esc_html__( 'Entrar com outra conta', 'site-mcp' ) . '</a>' ) . '</p>';

		self::page( __( 'Autorizar acesso ao site', 'site-mcp' ), $body );
	}

	/** Página no layout do login do WordPress; encerra a requisição. */
	private static function page( string $title, string $html ): void {
		if ( function_exists( 'login_header' ) ) {
			login_header( $title );
			echo '<div id="login-message" class="message" style="padding:16px 20px">';
			echo '<h1 style="font-size:20px;margin:0 0 12px">' . esc_html( $title ) . '</h1>';
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape acima.
			echo '</div>';
			login_footer();
		} else {
			wp_die( wp_kses_post( $html ), esc_html( $title ) );
		}
		exit;
	}
}
