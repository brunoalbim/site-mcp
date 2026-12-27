<?php
/**
 * Página Configurações › Integração com IA (MCP).
 *
 * Uma aba por assunto (nav-tab nativa, ?tab= na URL, sem JavaScript): geral
 * (interruptor e requisitos), instruções, guias, ferramentas, conexões (como
 * conectar, conexões autorizadas e login OAuth) e registro das alterações.
 * Nenhuma credencial é gravada pelo módulo: cada cliente usa uma senha de
 * aplicativo do WordPress criada pelo próprio usuário.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

/**
 * Painel administrativo do servidor MCP.
 */
final class Panel {

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::action( 'ativar' ), array( __CLASS__, 'handle_toggle' ) );
		add_action( 'admin_post_' . self::action( 'ferramentas' ), array( __CLASS__, 'handle_tools' ) );
		add_action( 'admin_post_' . self::action( 'envio_midia' ), array( __CLASS__, 'handle_upload_settings' ) );
		add_action( 'admin_post_' . self::action( 'instrucoes' ), array( __CLASS__, 'handle_instructions' ) );
		add_action( 'admin_post_' . self::action( 'oauth' ), array( __CLASS__, 'handle_oauth' ) );
		add_action( 'admin_post_' . self::action( 'servidor_padrao' ), array( __CLASS__, 'handle_default_server' ) );
		add_action( 'admin_post_' . self::action( 'revogar' ), array( __CLASS__, 'handle_revoke' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'handle_profile' ) );
	}

	private static function action( string $name ): string {
		return Config::get()->key( $name );
	}

	/**
	 * Abas da página, na ordem de exibição.
	 *
	 * @return array<string, string> Chave em ?tab= => rótulo. A primeira é a padrão.
	 */
	private static function tabs(): array {
		return array(
			'geral'       => __( 'Geral', 'site-mcp' ),
			'instrucoes'  => __( 'Instruções', 'site-mcp' ),
			'guias'       => __( 'Guias', 'site-mcp' ),
			'ferramentas' => __( 'Ferramentas', 'site-mcp' ),
			'conexoes'    => __( 'Conexões', 'site-mcp' ),
			'registro'    => __( 'Registro', 'site-mcp' ),
		);
	}

	private static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só escolhe a aba.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return isset( self::tabs()[ $tab ] ) ? $tab : 'geral';
	}

	private static function tab_url( string $tab, array $args = array() ): string {
		return Config::get()->page_url( 'geral' === $tab ? $args : array_merge( array( 'tab' => $tab ), $args ) );
	}

	/** Volta para a aba de onde o formulário foi enviado, com o aviso de salvo. */
	private static function back( string $tab, array $args = array() ): void {
		wp_safe_redirect( self::tab_url( $tab, array_merge( $args, array( 'atualizado' => 1 ) ) ) );
		exit;
	}

	public static function menu(): void {
		add_options_page(
			__( 'Integração com IA (MCP)', 'site-mcp' ),
			__( 'Integração com IA (MCP)', 'site-mcp' ),
			'manage_options',
			Config::get()->page_slug(),
			array( __CLASS__, 'render' )
		);
	}

	/** Aviso quando o servidor está ligado e falta requisito. */
	public static function notice(): void {
		$config = Config::get();
		if ( ! current_user_can( 'manage_options' ) || ! $config->is_active() ) {
			return;
		}
		$problems = array();
		if ( ! $config->abilities_supported() ) {
			/* translators: %s: versão mínima. */
			$problems[] = sprintf( __( 'o WordPress precisa estar na versão %s ou superior', 'site-mcp' ), Config::MIN_WP );
		}
		if ( ! $config->adapter_available() ) {
			$problems[] = __( 'o plugin MCP Adapter precisa estar instalado e ativo', 'site-mcp' );
		}
		if ( ! $problems ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			/* translators: %s: lista de requisitos. */
			esc_html( sprintf( __( 'Integração com IA (MCP): o servidor está ligado, mas %s.', 'site-mcp' ), implode( '; ', $problems ) ) ),
			esc_url( $config->page_url() ),
			esc_html__( 'Ver detalhes', 'site-mcp' )
		);
	}

	public static function handle_toggle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'ativar' ) );
		$on = ! empty( $_POST['ativo'] );
		update_option( Config::get()->key( 'ativo' ), $on, false );
		Control::log( $on ? 'Servidor MCP ligado' : 'Servidor MCP desligado' );
		self::back( 'geral' );
	}

	public static function handle_default_server(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'servidor_padrao' ) );
		$on = ! empty( $_POST['servidor_padrao'] );
		update_option( Config::get()->key( 'servidor_padrao' ), $on, false );
		Control::log( $on ? 'Servidor padrão do MCP Adapter liberado' : 'Servidor padrão do MCP Adapter desligado' );
		self::back( 'geral' );
	}

	/**
	 * Plugin AI oficial (WordPress/ai) e os experimentos que mexem no MCP.
	 *
	 * @return array{active: bool, version: string, mcp_access: bool, custom_abilities: bool}
	 */
	public static function official_ai_plugin(): array {
		$active = defined( 'WPAI_VERSION' );
		$flag   = static function ( string $id ) use ( $active ): bool {
			if ( ! $active ) {
				return false;
			}
			$option = "wpai_feature_{$id}_enabled";
			return (bool) apply_filters( $option, (bool) get_option( $option, false ) );
		};
		return array(
			'active'           => $active,
			'version'          => $active ? (string) constant( 'WPAI_VERSION' ) : '',
			'mcp_access'       => $flag( 'mcp-adapter' ),
			'custom_abilities' => $flag( 'custom-abilities' ),
		);
	}

	public static function handle_tools(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'ferramentas' ) );
		$group = isset( $_POST['grupo'] ) ? sanitize_key( wp_unslash( $_POST['grupo'] ) ) : '';
		$tools = array();
		$types = array();
		if ( 'tipos' === $group ) {
			$checked = isset( $_POST['post_types'] ) ? array_map( 'sanitize_key', array_keys( (array) wp_unslash( $_POST['post_types'] ) ) ) : array();
			foreach ( Content::available() as $post_type ) {
				$types[ $post_type ] = in_array( $post_type, $checked, true );
			}
		} else {
			$checked = isset( $_POST['tools'] ) ? array_map( 'sanitize_text_field', array_keys( (array) wp_unslash( $_POST['tools'] ) ) ) : array();
			foreach ( Catalog::all() as $name => $item ) {
				if ( $group !== $item['group'] || self::locked( $item ) ) {
					continue; // Só o grupo enviado muda; campos bloqueados não mudam de estado.
				}
				$tools[ $name ] = in_array( $name, $checked, true );
			}
		}
		Control::save( $tools, $types );
		self::back( 'ferramentas', array( 'grupo' => $group ) );
	}

	/** Envio de mídia por endereço temporário: tipos, tamanho e limite por hora (1.5.0+). */
	public static function handle_upload_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'envio_midia' ) );
		$types = isset( $_POST['tipos_envio'] ) ? array_map( 'sanitize_text_field', array_keys( (array) wp_unslash( $_POST['tipos_envio'] ) ) ) : array();
		Upload::save_settings(
			$types,
			isset( $_POST['max_mb'] ) ? absint( $_POST['max_mb'] ) : Upload::DEFAULT_MAX_MB,
			isset( $_POST['por_hora'] ) ? absint( $_POST['por_hora'] ) : Upload::DEFAULT_PER_HOUR
		);
		self::back( 'ferramentas', array( 'grupo' => 'midia-menus' ) );
	}

	public static function handle_instructions(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'instrucoes' ) );
		// Cada aba grava só a parte dela; o resto fica como está.
		if ( isset( $_POST['secao'] ) && 'guias' === $_POST['secao'] ) {
			$checked  = isset( $_POST['guias'] ) ? array_map( 'sanitize_key', array_keys( (array) wp_unslash( $_POST['guias'] ) ) ) : array();
			$switches = array();
			foreach ( array_keys( Guides::all() ) as $slug ) {
				$switches[ $slug ] = in_array( (string) $slug, $checked, true );
			}
			Instructions::save( null, null, $switches );
			self::back( 'guias' );
		}

		$general = array();
		foreach ( array_keys( Instructions::fields() ) as $key ) {
			$general[ $key ] = isset( $_POST['geral'][ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST['geral'][ $key ] ) ) : '';
		}
		$posted = isset( $_POST['tipos'] ) && is_array( $_POST['tipos'] ) ? wp_unslash( $_POST['tipos'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Instructions::save() limpa cada campo.
		$types  = array();
		foreach ( Content::available() as $post_type ) {
			if ( isset( $posted[ $post_type ] ) && is_array( $posted[ $post_type ] ) ) {
				$types[ $post_type ] = array(
					'descricao'  => isset( $posted[ $post_type ]['descricao'] ) ? sanitize_textarea_field( $posted[ $post_type ]['descricao'] ) : '',
					'instrucoes' => isset( $posted[ $post_type ]['instrucoes'] ) ? sanitize_textarea_field( $posted[ $post_type ]['instrucoes'] ) : '',
				);
			}
		}
		Instructions::save( $general, $types, null );
		self::back( 'instrucoes' );
	}

	public static function handle_oauth(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'oauth' ) );
		$hosts = isset( $_POST['hosts'] ) ? preg_split( '/[\s,]+/', sanitize_textarea_field( wp_unslash( $_POST['hosts'] ) ) ) : array();
		OAuth::save_settings( ! empty( $_POST['enabled'] ), (array) $hosts );
		Control::log( ! empty( $_POST['enabled'] ) ? 'Login OAuth ligado; domínios: ' . implode( ', ', OAuth::settings()['hosts'] ) : 'Login OAuth desligado' );
		self::back( 'conexoes' );
	}

	public static function handle_revoke(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'site-mcp' ), 403 );
		}
		check_admin_referer( self::action( 'revogar' ) );
		$id     = isset( $_POST['grant'] ) ? sanitize_key( wp_unslash( $_POST['grant'] ) ) : '';
		$grants = OAuth::grants();
		foreach ( $grants as $grant_id => $grant ) {
			if ( 'todas' === $id || $grant_id === $id ) {
				OAuth::revoke_grant( $grant_id );
				Control::log( sprintf( 'Conexão revogada: %s (%s)', $grant['client_name'], (string) get_the_author_meta( 'user_login', (int) $grant['user_id'] ) ) );
			}
		}
		self::back( 'conexoes' );
	}

	/** Perfil: cada usuário vê e revoga as próprias conexões de IA. */
	public static function render_profile( $user ): void {
		if ( ! OAuth::is_enabled() || ! user_can( $user, 'edit_posts' ) ) {
			return;
		}
		$mine = array_filter(
			OAuth::grants(),
			static function ( $grant ) use ( $user ) {
				return (int) $grant['user_id'] === (int) $user->ID;
			}
		);
		echo '<h2>' . esc_html__( 'Conexões com assistentes de IA', 'site-mcp' ) . '</h2>';
		if ( ! $mine ) {
			echo '<p>' . esc_html__( 'Nenhum assistente de IA conectado com seu usuário.', 'site-mcp' ) . '</p>';
			return;
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $mine as $id => $grant ) {
			printf(
				'<tr><th scope="row">%s</th><td>%s<br><label><input type="checkbox" name="site_mcp_revogar[]" value="%s"> %s</label></td></tr>',
				esc_html( $grant['client_name'] ),
				/* translators: 1: domínio, 2: data. */
				esc_html( sprintf( __( 'Retorno: %1$s · último uso: %2$s', 'site-mcp' ), $grant['redirect'], wp_date( 'd/m/Y H:i', (int) $grant['last_used'] ) ) ),
				esc_attr( $id ),
				esc_html__( 'Revogar ao salvar o perfil', 'site-mcp' )
			);
		}
		echo '</tbody></table>';
	}

	public static function handle_profile( int $user_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- o formulário do perfil já confere o nonce update-user_{id}.
		$ids = isset( $_POST['site_mcp_revogar'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['site_mcp_revogar'] ) ) : array();
		if ( ! $ids || get_current_user_id() !== $user_id ) {
			return;
		}
		foreach ( OAuth::grants() as $id => $grant ) {
			if ( in_array( $id, $ids, true ) && (int) $grant['user_id'] === $user_id ) {
				OAuth::revoke_grant( $id );
			}
		}
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$current = self::current_tab();
		echo '<div class="wrap site-mcp">';
		echo '<h1>' . esc_html__( 'Integração com IA (MCP)', 'site-mcp' ) . '</h1>';
		if ( isset( $_GET['atualizado'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Alterações salvas.', 'site-mcp' ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Seções da integração com IA', 'site-mcp' ) . '">';
		foreach ( self::tabs() as $tab => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::tab_url( $tab ) ),
				$tab === $current ? ' nav-tab-active' : '',
				$tab === $current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		switch ( $current ) {
			case 'instrucoes':
				self::render_instructions();
				break;
			case 'guias':
				self::render_guides();
				break;
			case 'ferramentas':
				self::render_tools();
				break;
			case 'conexoes':
				self::render_connect();
				self::render_grants();
				self::render_oauth();
				break;
			case 'registro':
				self::render_log();
				break;
			default:
				self::render_status();
		}
		echo '</div>';
	}

	/** Abertura de um formulário do painel, com nonce. */
	private static function form( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::action( $action ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::action( $action ) ) . '">';
	}

	private static function row( string $label, bool $ok, string $detail ): void {
		printf(
			'<tr><th scope="row" style="width:16em">%s</th><td><span class="dashicons %s" aria-hidden="true"></span> <span class="screen-reader-text">%s</span> %s</td></tr>',
			esc_html( $label ),
			$ok ? 'dashicons-yes-alt' : 'dashicons-warning',
			$ok ? esc_html__( 'Certo:', 'site-mcp' ) : esc_html__( 'Atenção:', 'site-mcp' ),
			wp_kses_post( $detail )
		);
	}

	private static function render_status(): void {
		$config = Config::get();
		echo '<h2>' . esc_html__( 'Servidor MCP', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'Este site oferece um servidor MCP (Model Context Protocol), o padrão aberto que assistentes de IA usam para acessar ferramentas. O mesmo servidor atende Codex, Claude, Cursor, Gemini CLI e outros clientes compatíveis. Cada ferramenta respeita as permissões do usuário do WordPress usado na conexão.', 'site-mcp' ) . '</p>';
		self::form( 'ativar' );
		if ( $config->is_active() ) {
			echo '<p><strong>' . esc_html__( 'Servidor MCP ligado.', 'site-mcp' ) . '</strong> ';
			submit_button( __( 'Desligar servidor MCP', 'site-mcp' ), 'secondary', 'submit', false );
		} else {
			echo '<input type="hidden" name="ativo" value="1">';
			echo '<p><strong>' . esc_html__( 'Servidor MCP desligado.', 'site-mcp' ) . '</strong> ';
			submit_button( __( 'Ligar servidor MCP', 'site-mcp' ), 'primary', 'submit', false );
		}
		echo '</p></form>';

		echo '<h2>' . esc_html__( 'Status', 'site-mcp' ) . '</h2><table class="widefat striped" role="presentation"><tbody>';
		self::row(
			__( 'WordPress', 'site-mcp' ),
			$config->abilities_supported(),
			/* translators: 1: versão atual, 2: versão mínima. */
			esc_html( sprintf( __( 'Versão %1$s (mínimo %2$s, com a Abilities API).', 'site-mcp' ), get_bloginfo( 'version' ), Config::MIN_WP ) )
		);
		self::row(
			__( 'Plugin MCP Adapter', 'site-mcp' ),
			$config->adapter_available(),
			$config->adapter_available()
				? esc_html__( 'Ativo.', 'site-mcp' )
				: sprintf(
					/* translators: %s: link do plugin. */
					__( 'Não encontrado. Instale e ative o plugin oficial %s.', 'site-mcp' ),
					'<a href="https://wordpress.org/plugins/mcp-adapter/" target="_blank" rel="noopener">MCP Adapter</a>'
				)
		);
		self::row(
			__( 'HTTPS', 'site-mcp' ),
			is_ssl() || 0 === strpos( home_url(), 'https://' ),
			esc_html__( 'Obrigatório em produção: a senha de aplicativo trafega no cabeçalho de cada requisição.', 'site-mcp' )
		);
		self::row(
			__( 'Links permanentes', 'site-mcp' ),
			OAuth::permalinks_ok(),
			OAuth::permalinks_ok()
				? esc_html__( 'Amigáveis: o endpoint não depende de ?rest_route=.', 'site-mcp' )
				: sprintf(
					/* translators: %s: link das configurações. */
					__( 'Use links permanentes amigáveis em %s; com links simples os conectores web não encontram o servidor.', 'site-mcp' ),
					'<a href="' . esc_url( admin_url( 'options-permalink.php' ) ) . '">' . esc_html__( 'Configurações › Links permanentes', 'site-mcp' ) . '</a>'
				)
		);
		self::row(
			__( 'Login OAuth', 'site-mcp' ),
			OAuth::is_enabled() && OAuth::transport_ok(),
			OAuth::is_enabled()
				? esc_html__( 'Ligado: claude.ai, ChatGPT, Claude Code e Codex conectam com o login do WordPress.', 'site-mcp' ) . ( OAuth::transport_ok() ? '' : ' ' . esc_html__( 'O site precisa de HTTPS.', 'site-mcp' ) )
				: esc_html__( 'Desligado (ou servidor desligado).', 'site-mcp' )
		);
		self::row(
			__( 'Senhas de aplicativo', 'site-mcp' ),
			function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
			esc_html__( 'Necessárias para conectar clientes de terminal e desktop (Usuários › Perfil › Senhas de aplicativo).', 'site-mcp' )
		);
		self::row(
			__( 'Endpoint', 'site-mcp' ),
			$config->is_active(),
			'<code>' . esc_html( $config->endpoint_url() ) . '</code>'
		);
		$default_on = Server::default_server_allowed();
		self::row(
			__( 'Servidor padrão do MCP Adapter', 'site-mcp' ),
			! $default_on,
			$default_on
				? esc_html__( 'Liberado: há uma segunda porta, sem os interruptores deste painel. Veja abaixo.', 'site-mcp' )
				: esc_html__( 'Desligado (recomendado).', 'site-mcp' )
		);
		$ai = self::official_ai_plugin();
		if ( $ai['active'] ) {
			$experiments = array();
			if ( $ai['mcp_access'] ) {
				$experiments[] = 'MCP Access';
			}
			if ( $ai['custom_abilities'] ) {
				$experiments[] = 'Custom Abilities';
			}
			self::row(
				__( 'Plugin AI oficial', 'site-mcp' ),
				! $experiments,
				esc_html(
					$experiments
						/* translators: 1: versão, 2: experimentos ligados. */
						? sprintf( __( 'Versão %1$s com experimentos de MCP ligados: %2$s. Eles atuam no servidor padrão do MCP Adapter, não neste servidor; com o servidor padrão desligado, não têm efeito pelo MCP. Custom Abilities registra abilities experimentais que criam, alteram e excluem conteúdo, mídia e termos: não as libere aqui.', 'site-mcp' ), $ai['version'], implode( ', ', $experiments ) )
						/* translators: %s: versão. */
						: sprintf( __( 'Versão %s ativa, sem os experimentos MCP Access e Custom Abilities. Convive com o Site MCP.', 'site-mcp' ), $ai['version'] )
				)
			);
		}
		if ( '' !== Server::$error ) {
			self::row( __( 'Erro do servidor', 'site-mcp' ), false, esc_html( Server::$error ) );
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Servidor padrão do MCP Adapter', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html(
			$default_on
				? __( 'Liberado: /wp-json/mcp/mcp-adapter-default-server também atende, só com senha de aplicativo, sem os interruptores deste painel e com toda ability pública do site, inclusive as que excluem dados.', 'site-mcp' )
				: __( 'Desligado (recomendado): o único servidor MCP do site é o endpoint acima. Libere só se outra integração precisar dele.', 'site-mcp' )
		) . '</p>';
		self::form( 'servidor_padrao' );
		echo $default_on ? '<p>' : '<input type="hidden" name="servidor_padrao" value="1"><p>';
		submit_button( $default_on ? __( 'Desligar servidor padrão', 'site-mcp' ) : __( 'Liberar servidor padrão', 'site-mcp' ), 'secondary', 'submit', false );
		echo '</p></form>';
	}

	private static function render_instructions(): void {
		$general = Instructions::general();
		echo '<h2>' . esc_html__( 'Instruções para a IA', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'O contexto do site que o assistente recebe ao conectar: do que o site trata, o que pode e o que não pode fazer, e o que é cada tipo de conteúdo. O claude.ai e o Claude Code leem o resumo sozinhos; nos demais clientes, a IA lê pela ferramenta ler-instrucoes. Escreva em texto puro. Quem conecta com um usuário Editor ou superior vê este texto: não coloque senhas nem dados pessoais.', 'site-mcp' ) . '</p>';

		self::form( 'instrucoes' );
		$hints = array(
			'sobre'    => __( 'Ex.: Site institucional da Clínica X, de fisioterapia em Goiânia. Público: pacientes adultos. Tom de voz: acolhedor, sem jargão.', 'site-mcp' ),
			'pode'     => __( 'Ex.: Criar e editar posts do blog como rascunho; atualizar horários e telefones nas Configurações globais.', 'site-mcp' ),
			'nao_pode' => __( 'Ex.: Publicar sem aprovação; prometer resultados de tratamento; mudar preços; alterar a página de Política de Privacidade.', 'site-mcp' ),
		);
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( Instructions::fields() as $key => $label ) {
			printf(
				'<tr><th scope="row"><label for="mcp-geral-%1$s">%2$s</label></th><td><textarea id="mcp-geral-%1$s" name="geral[%1$s]" rows="4" class="large-text" maxlength="%3$d">%4$s</textarea><p class="description">%5$s</p></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				(int) Instructions::MAX_FIELD,
				esc_textarea( $general[ $key ] ),
				esc_html( $hints[ $key ] )
			);
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Tipos de conteúdo', 'site-mcp' ) . '</h3>';
		echo '<p>' . esc_html__( 'O que é cada tipo e como preencher. A descrição vem do tema (argumento description do register_post_type); escreva aqui para substituí-la.', 'site-mcp' ) . '</p>';
		echo '<table class="widefat fixed striped"><thead><tr><th scope="col" style="width:20%">' . esc_html__( 'Tipo', 'site-mcp' ) . '</th><th>' . esc_html__( 'O que é e para que serve', 'site-mcp' ) . '</th><th>' . esc_html__( 'Regras de preenchimento', 'site-mcp' ) . '</th></tr></thead><tbody>';
		$overrides = Instructions::type_overrides();
		foreach ( Content::available() as $post_type ) {
			$object   = get_post_type_object( $post_type );
			$native   = $object && is_string( $object->description ) ? trim( $object->description ) : '';
			$override = isset( $overrides[ $post_type ] ) ? $overrides[ $post_type ] : array(
				'descricao'  => '',
				'instrucoes' => '',
			);
			printf(
				'<tr><td><strong>%1$s</strong><br><code>%2$s</code></td><td><textarea name="tipos[%2$s][descricao]" rows="3" class="large-text" placeholder="%3$s" aria-label="%4$s">%5$s</textarea>%6$s</td><td><textarea name="tipos[%2$s][instrucoes]" rows="3" class="large-text" aria-label="%7$s" placeholder="%8$s">%9$s</textarea></td></tr>',
				esc_html( $object ? $object->label : $post_type ),
				esc_attr( $post_type ),
				esc_attr( '' !== $native ? $native : __( 'Sem descrição no tema.', 'site-mcp' ) ),
				/* translators: %s: tipo de conteúdo. */
				esc_attr( sprintf( __( 'Descrição de %s', 'site-mcp' ), $post_type ) ),
				esc_textarea( $override['descricao'] ),
				'' !== $native ? '<p class="description">' . esc_html__( 'Do tema:', 'site-mcp' ) . ' ' . esc_html( $native ) . '</p>' : '',
				/* translators: %s: tipo de conteúdo. */
				esc_attr( sprintf( __( 'Regras de %s', 'site-mcp' ), $post_type ) ),
				esc_attr__( 'Ex.: Título com o nome do serviço; resumo com até 160 caracteres; sempre com imagem destacada.', 'site-mcp' ),
				esc_textarea( $override['instrucoes'] )
			);
		}
		echo '</tbody></table>';

		$preview = Instructions::server_text();
		submit_button( __( 'Salvar instruções', 'site-mcp' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Prévia do que a IA recebe ao conectar', 'site-mcp' ) . '</h2>';
		printf(
			'<p class="description">%s</p>',
			/* translators: 1: caracteres usados, 2: limite. */
			esc_html( sprintf( __( '%1$d de %2$d caracteres. O que passar do limite é cortado: a IA lê o restante pela ferramenta ler-instrucoes. Salve para atualizar a prévia.', 'site-mcp' ), mb_strlen( $preview ), Instructions::LIMIT ) )
		);
		printf( '<textarea class="large-text code" rows="14" readonly aria-label="%s">%s</textarea>', esc_attr__( 'Prévia do que a IA recebe ao conectar', 'site-mcp' ), esc_textarea( $preview ) );
	}

	private static function render_guides(): void {
		$guides  = Guides::all();
		$origins = array(
			'sistema' => __( 'Sistema', 'site-mcp' ),
			'plugin'  => __( 'Plugin', 'site-mcp' ),
			'tema'    => __( 'Tema', 'site-mcp' ),
			'painel'  => __( 'Painel', 'site-mcp' ),
		);
		echo '<h2>' . esc_html__( 'Guias', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'Textos no formato de skill: a IA vê o nome e quando usar cada um, e abre o texto completo pela ferramenta ler-guia quando o pedido for sobre aquele assunto. Os de sistema vêm com este plugin e os de tema vêm do código do tema; os do painel são do projeto e continuam se o tema mudar.', 'site-mcp' ) . '</p>';
		printf(
			'<p><a class="button" href="%1$s">%2$s</a> <a href="%3$s">%4$s</a></p>',
			esc_url( admin_url( 'post-new.php?post_type=' . Guides::POST_TYPE ) ),
			esc_html__( 'Novo guia', 'site-mcp' ),
			esc_url( admin_url( 'edit.php?post_type=' . Guides::POST_TYPE ) ),
			esc_html__( 'Ver guias do painel (inclusive rascunhos e lixeira)', 'site-mcp' )
		);
		if ( $guides ) {
			self::form( 'instrucoes' );
			echo '<input type="hidden" name="secao" value="guias">';
			echo '<table class="widefat striped"><thead><tr><th style="width:3em">' . esc_html__( 'Ativo', 'site-mcp' ) . '</th><th>' . esc_html__( 'Guia', 'site-mcp' ) . '</th><th>' . esc_html__( 'Origem', 'site-mcp' ) . '</th><th>' . esc_html__( 'Quando usar', 'site-mcp' ) . '</th></tr></thead><tbody>';
			foreach ( $guides as $slug => $guide ) {
				$id     = 'mcp-guia-' . $slug;
				$action = $guide['editable']
					? ' <a href="' . esc_url( (string) get_edit_post_link( $guide['id'], 'raw' ) ) . '">' . esc_html__( 'Editar', 'site-mcp' ) . '</a>'
					: '<details><summary>' . esc_html__( 'Ver texto', 'site-mcp' ) . '</summary><pre style="white-space:pre-wrap;max-height:20em;overflow:auto">' . esc_html( $guide['body'] ) . '</pre></details>';
				printf(
					'<tr><td><input type="checkbox" id="%1$s" name="guias[%2$s]" value="1" %3$s></td><td><label for="%1$s"><strong>%4$s</strong></label><br><code>%2$s</code>%5$s</td><td>%6$s%7$s</td><td>%8$s%9$s</td></tr>',
					esc_attr( $id ),
					esc_attr( $slug ),
					checked( $guide['enabled'], true, false ),
					esc_html( $guide['title'] ),
					$action, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape acima.
					esc_html( $origins[ $guide['origin'] ] ),
					/* translators: %s: origem substituída. */
					isset( $guide['replaces'] ) ? '<br><em>' . esc_html( sprintf( __( 'substitui o do %s', 'site-mcp' ), strtolower( $origins[ $guide['replaces'] ] ) ) ) . '</em>' : '',
					esc_html( $guide['description'] ),
					$guide['post_types'] ? '<br><em>' . esc_html( implode( ', ', $guide['post_types'] ) ) . '</em>' : ''
				);
			}
			echo '</tbody></table>';
			submit_button( __( 'Salvar guias', 'site-mcp' ) );
			echo '</form>';
		}

		self::render_context();
	}

	/** Recursos e prompts que a pessoa usa no próprio cliente de IA (1.4.0+). */
	private static function render_context(): void {
		echo '<h2>' . esc_html__( 'Usar na conversa', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'A IA abre os guias sozinha quando o pedido combina com eles. Quem preferir garantir pode escolher no próprio assistente: anexar um recurso ou começar por um prompt pronto. No Claude Code, digite @ para os recursos e / para os prompts; em outros assistentes, procure no menu de anexos do conector. Nem todo assistente mostra essas opções. As ferramentas continuam valendo em todos.', 'site-mcp' ) . '</p>';
		if ( Config::get()->adapter_available() && ! Context::supported() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Atualize o plugin MCP Adapter (0.5.0 ou superior) para oferecer recursos e prompts.', 'site-mcp' ) . '</p></div>';
			return;
		}
		$prompts   = Context::prompt_list();
		$resources = Context::resource_list();
		if ( ! $prompts && ! $resources ) {
			echo '<p>' . esc_html__( 'Nada disponível: ligue Ler instruções do site e Ler guia na aba Ferramentas.', 'site-mcp' ) . '</p>';
			return;
		}
		if ( $prompts ) {
			echo '<h3>' . esc_html__( 'Prompts', 'site-mcp' ) . '</h3>';
			echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Prompt', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'O que faz', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'O que informar', 'site-mcp' ) . '</th></tr></thead><tbody>';
			foreach ( $prompts as $name => $prompt ) {
				printf(
					'<tr><td><strong>%s</strong><br><code>%s</code></td><td>%s</td><td>%s</td></tr>',
					esc_html( $prompt['title'] ),
					esc_html( $name ),
					esc_html( $prompt['description'] ),
					esc_html( implode( ' ', array_column( $prompt['arguments'], 'description' ) ) )
				);
			}
			echo '</tbody></table>';
		}
		if ( $resources ) {
			echo '<h3>' . esc_html__( 'Recursos', 'site-mcp' ) . '</h3><p>';
			printf(
				/* translators: 1: endereço das instruções, 2: endereço dos guias. */
				esc_html__( 'As instruções do site ficam em %1$s e cada guia ativo em %2$s.', 'site-mcp' ),
				'<code>' . esc_html( Context::URI_INSTRUCTIONS ) . '</code>',
				'<code>' . esc_html( Context::guide_uri( __( 'identificador-do-guia', 'site-mcp' ) ) ) . '</code>'
			);
			echo '</p>';
		}
	}

	private static function render_tools(): void {
		$config = Config::get();
		echo '<h2>' . esc_html__( 'Ferramentas', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'Escolha o que os assistentes de IA podem usar. Ferramentas desligadas somem da lista do servidor e são recusadas se chamadas diretamente. Usuários, plugins e tema têm apenas ferramentas de leitura. Ferramentas que excluem dados começam desligadas, assim como abilities de leitura do core que surgirem em atualizações do WordPress ou de outros plugins.', 'site-mcp' ) . '</p>';
		if ( ! $config->abilities_supported() ) {
			echo '<p>' . esc_html__( 'Disponível a partir do WordPress 6.9.', 'site-mcp' ) . '</p>';
			return;
		}

		$grouped = array();
		foreach ( Catalog::all() as $name => $item ) {
			$grouped[ $item['group'] ][ $name ] = $item;
		}
		$views = array();
		foreach ( Catalog::groups() as $group => $label ) {
			if ( ! empty( $grouped[ $group ] ) || 'configuracoes' === $group ) {
				$items           = isset( $grouped[ $group ] ) ? $grouped[ $group ] : array();
				$views[ $group ] = array( $label, count( array_filter( array_keys( $items ), static function ( $name ) use ( $items ) {
					return self::tool_enabled( $name, $items[ $name ] );
				} ) ), count( $items ) );
			}
		}
		$views['tipos'] = array( __( 'Tipos de conteúdo', 'site-mcp' ), count( Content::allowed() ), count( Content::available() ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só escolhe o grupo.
		$current = isset( $_GET['grupo'] ) && is_string( $_GET['grupo'] ) ? sanitize_key( wp_unslash( $_GET['grupo'] ) ) : '';
		$current = isset( $views[ $current ] ) ? $current : (string) key( $views );
		$links   = array();
		foreach ( $views as $group => $view ) {
			$links[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( self::tab_url( 'ferramentas', array( 'grupo' => $group ) ) ),
				$group === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $view[0] ),
				/* translators: 1: ligadas, 2: total. */
				esc_html( sprintf( __( '%1$d de %2$d', 'site-mcp' ), $view[1], $view[2] ) )
			);
		}
		echo '<ul class="subsubsub">' . implode( ' |</li>', $links ) . '</li></ul><div class="clear"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- montado com escape acima.

		if ( 'tipos' === $current ) {
			self::render_post_types();
			return;
		}
		if ( 'configuracoes' === $current ) {
			self::render_options_notice();
		}
		if ( 'menus-exclusao' === $current ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Estas ferramentas excluem itens e menus ou trocam um menu inteiro por uma versão anterior, e começam desligadas. Antes de cada alteração, o site guarda uma cópia do menu (as últimas 10), que restaurar-menu aplica de volta.', 'site-mcp' ) . '</p></div>';
		}
		if ( empty( $grouped[ $current ] ) ) {
			return;
		}

		self::form( 'ferramentas' );
		echo '<input type="hidden" name="grupo" value="' . esc_attr( $current ) . '">';
		echo '<table class="widefat striped"><thead><tr><th scope="col" style="width:3em">' . esc_html__( 'Ativa', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Ferramenta', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Tipo', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Descrição', 'site-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( $grouped[ $current ] as $name => $item ) {
			$is_new = false === $item['default'] && ! Control::has_choice( $name );
			$kind   = $item['readonly'] ? __( 'Leitura', 'site-mcp' ) : ( $item['destructive'] ? __( 'Exclui dados', 'site-mcp' ) : __( 'Altera dados', 'site-mcp' ) );
			printf(
				'<tr><td><input type="checkbox" id="%1$s" name="tools[%2$s]" value="1" %3$s %4$s></td><td><label for="%1$s"><strong>%5$s</strong></label><br><code>%2$s</code>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
				esc_attr( 'mcp-tool-' . md5( $name ) ),
				esc_attr( $name ),
				checked( self::tool_enabled( $name, $item ), true, false ),
				disabled( self::locked( $item ), true, false ),
				esc_html( $item['label'] ),
				( 'ausente' === $item['source'] ? ' <em>' . esc_html__( '(não registrada neste site)', 'site-mcp' ) . '</em>' : '' )
				. ( $is_new ? ' <em>' . esc_html__( '(nova: começa desligada)', 'site-mcp' ) . '</em>' : '' ),
				esc_html( $kind ),
				esc_html( $item['description'] )
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Salvar ferramentas', 'site-mcp' ) );
		echo '</form>';

		if ( 'midia-menus' === $current ) {
			self::render_upload_settings();
		}
	}

	/** Configuração de preparar-envio-midia, abaixo das ferramentas de mídia e menus (1.5.0+). */
	private static function render_upload_settings(): void {
		$settings = Upload::settings();
		echo '<h2>' . esc_html__( 'Envio de mídia por endereço temporário', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'A ferramenta Preparar envio de mídia devolve um endereço https de uso único, válido por 10 minutos, para a IA enviar um arquivo que ela gerou (capa, narração). O arquivo precisa ter o nome, o tipo, o tamanho e o sha256 declarados, e entra na biblioteca com nome único, sem substituir nada. SVG, HTML, PHP e ZIP nunca são aceitos.', 'site-mcp' ) . '</p>';
		self::form( 'envio_midia' );
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Tipos aceitos', 'site-mcp' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Tipos aceitos', 'site-mcp' ) . '</legend>';
		foreach ( Upload::TYPES as $mime => $extensions ) {
			printf(
				'<label style="display:inline-block;min-width:14em"><input type="checkbox" name="tipos_envio[%1$s]" value="1" %2$s> <code>%1$s</code> (.%3$s)</label> ',
				esc_attr( $mime ),
				checked( in_array( $mime, $settings['types'], true ), true, false ),
				esc_html( implode( ', .', $extensions ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Padrão: image/webp, image/png, image/jpeg e audio/mpeg. O conteúdo real de cada arquivo é conferido.', 'site-mcp' ) . '</p></fieldset></td></tr>';
		printf(
			'<tr><th scope="row"><label for="mcp-envio-max">%1$s</label></th><td><input type="number" id="mcp-envio-max" name="max_mb" min="1" max="%2$d" value="%3$d" class="small-text"> MB<p class="description">%4$s</p></td></tr>',
			esc_html__( 'Tamanho máximo por arquivo', 'site-mcp' ),
			(int) Upload::MAX_MB_LIMIT,
			(int) $settings['max_mb'],
			esc_html__( 'Padrão: 20 MB.', 'site-mcp' )
		);
		printf(
			'<tr><th scope="row"><label for="mcp-envio-hora">%1$s</label></th><td><input type="number" id="mcp-envio-hora" name="por_hora" min="1" max="%2$d" value="%3$d" class="small-text"><p class="description">%4$s</p></td></tr>',
			esc_html__( 'Envios por hora, por usuário', 'site-mcp' ),
			(int) Upload::PER_HOUR_LIMIT,
			(int) $settings['per_hour'],
			esc_html__( 'Cada endereço preparado conta um envio. Padrão: 30.', 'site-mcp' )
		);
		echo '</tbody></table>';
		submit_button( __( 'Salvar envio de mídia', 'site-mcp' ) );
		echo '</form>';
	}

	/** Interruptor que o painel não muda: escrita de administração ou ability ausente. */
	private static function locked( array $item ): bool {
		return ( 'admin' === $item['group'] && ! $item['readonly'] ) || 'ausente' === $item['source'];
	}

	private static function tool_enabled( string $name, array $item ): bool {
		return ! ( 'admin' === $item['group'] && ! $item['readonly'] ) && Control::is_enabled( $name, $item['destructive'], $item['default'] );
	}

	/** Como o tema liga as ferramentas de Configurações globais, enquanto nenhum ligou. */
	private static function render_options_notice(): void {
		if ( ! Options::is_registered() ) {
			printf(
				'<div class="notice notice-info inline"><p><strong>%1$s</strong> %2$s</p><pre style="white-space:pre-wrap">%3$s</pre><p><a href="%4$s" target="_blank" rel="noopener">%5$s</a></p></div>',
				esc_html__( 'Nenhum tema ativou as ferramentas de Configurações globais.', 'site-mcp' ),
				esc_html__( 'Elas aparecem aqui quando o tema chama \SiteMcp\Options::register() com a option da sua tela de configurações, normalmente em inc/mcp-site/configuracoes-globais.php:', 'site-mcp' ),
				esc_html( "add_action( 'site_mcp_define', static function () {\n\tif ( method_exists( '\\SiteMcp\\Options', 'register' ) ) {\n\t\t\\SiteMcp\\Options::register( 'meu_tema_options', array(\n\t\t\t'fields'   => meu_tema_option_fields(),\n\t\t\t'sanitize' => 'meu_tema_sanitize_options',\n\t\t) );\n\t}\n} );" ),
				esc_url( Config::DOCS_URL ),
				esc_html__( 'Contrato de integração com temas', 'site-mcp' )
			);
		}
	}

	private static function render_post_types(): void {
		echo '<p>' . esc_html__( 'Posts, páginas e CPTs que as ferramentas de conteúdo podem ler e editar. Independe da exposição na REST API.', 'site-mcp' ) . '</p>';
		self::form( 'ferramentas' );
		echo '<input type="hidden" name="grupo" value="tipos">';
		echo '<table class="widefat striped"><thead><tr><th scope="col" style="width:3em">' . esc_html__( 'Ativo', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Tipo de conteúdo', 'site-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( Content::available() as $post_type ) {
			$object = get_post_type_object( $post_type );
			printf(
				'<tr><td><input type="checkbox" id="mcp-tipo-%1$s" name="post_types[%1$s]" value="1" %2$s></td><td><label for="mcp-tipo-%1$s"><strong>%3$s</strong></label> <code>%1$s</code></td></tr>',
				esc_attr( $post_type ),
				checked( Control::post_type_enabled( $post_type ), true, false ),
				esc_html( $object ? $object->label : $post_type )
			);
		}
		echo '</tbody></table>';
		submit_button( __( 'Salvar tipos de conteúdo', 'site-mcp' ) );
		echo '</form>';
	}

	private static function guide( string $title, string $html, bool $open = false ): void {
		printf( '<details%s style="margin:1em 0"><summary><strong>%s</strong></summary><div style="padding:.5em 1em">%s</div></details>', $open ? ' open' : '', esc_html( $title ), $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html montado com escape.
	}

	private static function code( string $text ): string {
		return '<pre style="white-space:pre-wrap;background:#f6f7f7;padding:1em;overflow:auto">' . esc_html( $text ) . '</pre>';
	}

	private static function render_oauth(): void {
		$settings = OAuth::settings();
		echo '<h2>' . esc_html__( 'Login OAuth', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'Com o login OAuth, quem conecta um assistente de IA entra com a própria conta do WordPress e aprova o acesso. O assistente recebe um token com as permissões desse usuário; nenhuma senha é copiada. Os domínios abaixo são os únicos para onde o site devolve o login (localhost é sempre aceito, para Claude Code e Codex).', 'site-mcp' ) . '</p>';
		self::form( 'oauth' );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="enabled" value="1" %s> %s</label></td></tr>',
			esc_html__( 'Login OAuth', 'site-mcp' ),
			checked( $settings['enabled'], true, false ),
			esc_html__( 'Permitir conexão por login (claude.ai, ChatGPT, Claude Code, Codex)', 'site-mcp' )
		);
		printf(
			'<tr><th scope="row"><label for="mcp-hosts">%s</label></th><td><textarea id="mcp-hosts" name="hosts" rows="4" class="large-text code">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Domínios de retorno permitidos', 'site-mcp' ),
			esc_textarea( implode( "\n", $settings['hosts'] ) ),
			esc_html__( 'Um por linha; *.dominio.com aceita subdomínios. Padrão: claude.ai, claude.com, chatgpt.com, chat.openai.com.', 'site-mcp' )
		);
		echo '</tbody></table>';
		submit_button( __( 'Salvar login OAuth', 'site-mcp' ) );
		echo '</form>';
	}

	private static function render_grants(): void {
		$grants = OAuth::grants();
		echo '<h2>' . esc_html__( 'Conexões autorizadas', 'site-mcp' ) . '</h2>';
		if ( ! $grants ) {
			echo '<p>' . esc_html__( 'Nenhuma conexão ativa.', 'site-mcp' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Usuário', 'site-mcp' ) . '</th><th>' . esc_html__( 'Aplicativo', 'site-mcp' ) . '</th><th>' . esc_html__( 'Retorno', 'site-mcp' ) . '</th><th>' . esc_html__( 'Autorizada em', 'site-mcp' ) . '</th><th>' . esc_html__( 'Último uso', 'site-mcp' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $grants as $id => $grant ) {
			echo '<tr>';
			printf(
				'<td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>',
				esc_html( (string) get_the_author_meta( 'user_login', (int) $grant['user_id'] ) ),
				esc_html( $grant['client_name'] ),
				esc_html( $grant['redirect'] ),
				esc_html( wp_date( 'd/m/Y H:i', (int) $grant['created'] ) ),
				esc_html( wp_date( 'd/m/Y H:i', (int) $grant['last_used'] ) )
			);
			echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( self::action( 'revogar' ) );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::action( 'revogar' ) ) . '"><input type="hidden" name="grant" value="' . esc_attr( $id ) . '">';
			submit_button( __( 'Revogar', 'site-mcp' ), 'small', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px">';
		wp_nonce_field( self::action( 'revogar' ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::action( 'revogar' ) ) . '"><input type="hidden" name="grant" value="todas">';
		submit_button( __( 'Revogar todas as conexões', 'site-mcp' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function render_connect(): void {
		$config   = Config::get();
		$endpoint = $config->endpoint_url();
		$name     = $config->ns();
		$env      = 'SITE_MCP_AUTH';
		$oauth    = OAuth::is_enabled();

		echo '<h2>' . esc_html__( 'Como conectar um assistente de IA', 'site-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'URL do servidor MCP, igual para todos os clientes:', 'site-mcp' ) . '</p>' . self::code( $endpoint ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- code() escapa.
		echo '<p>' . esc_html__( 'Quem conecta precisa de um usuário do WordPress que edite conteúdo (Editor ou superior; Gerente de loja com WooCommerce). Use Administrador apenas para Configurações globais e ferramentas de administração.', 'site-mcp' ) . '</p>';

		self::guide(
			__( '1. claude.ai (web, desktop e celular)', 'site-mcp' ),
			'<ol>'
			. '<li>' . esc_html__( 'No Claude, abra Configurações › Conectores e clique em Adicionar conector personalizado.', 'site-mcp' ) . '</li>'
			. '<li>' . esc_html__( 'Dê um nome (ex.: o nome do site) e cole a URL do servidor MCP acima. Deixe as configurações avançadas (Client ID e Secret) em branco.', 'site-mcp' ) . '</li>'
			. '<li>' . esc_html__( 'Clique em Conectar. Abre a tela de login deste site: entre com seu usuário e clique em Permitir acesso.', 'site-mcp' ) . '</li>'
			. '<li>' . esc_html__( 'De volta ao Claude, ative o conector na conversa. Em planos Team e Enterprise, um proprietário da organização adiciona o conector e cada pessoa faz o próprio login.', 'site-mcp' ) . '</li>'
			. '</ol>'
			. ( $oauth ? '' : '<p><strong>' . esc_html__( 'Ligue o login OAuth abaixo para usar o claude.ai.', 'site-mcp' ) . '</strong></p>' ),
			true
		);

		self::guide(
			__( '2. ChatGPT (conectores)', 'site-mcp' ),
			'<p>' . esc_html__( 'Em Configurações › Conectores (modo desenvolvedor), crie um conector com a URL do servidor MCP e autenticação OAuth. O login e a aprovação são iguais aos do claude.ai.', 'site-mcp' ) . '</p>'
		);

		self::guide(
			__( '3. Claude Code', 'site-mcp' ),
			self::code( "claude mcp add --transport http {$name} {$endpoint}" )
			. '<p>' . esc_html__( 'Depois, no Claude Code, rode /mcp, escolha o servidor e faça o login no navegador.', 'site-mcp' ) . '</p>'
		);

		self::guide(
			__( '4. Codex (CLI e extensão da IDE)', 'site-mcp' ),
			'<p>' . esc_html__( 'Em ~/.codex/config.toml (ou .codex/config.toml do projeto):', 'site-mcp' ) . '</p>'
			. self::code( "[mcp_servers.{$name}]\nurl = \"{$endpoint}\"" )
			. '<p>' . esc_html__( 'Depois faça o login no navegador e confira:', 'site-mcp' ) . '</p>'
			. self::code( "codex mcp login {$name}\ncodex mcp list" )
		);

		self::guide(
			__( '5. Sem login no navegador: senha de aplicativo', 'site-mcp' ),
			'<p>' . esc_html__( 'Para clientes sem OAuth, automações ou servidores: crie um usuário dedicado e, no perfil dele, uma senha de aplicativo por cliente (Usuários › Perfil › Senhas de aplicativo). Copie a senha na hora; nunca a grave em arquivos do tema ou do repositório.', 'site-mcp' ) . '</p>'
			. '<p>' . esc_html__( 'Cabeçalho para qualquer cliente MCP por HTTP:', 'site-mcp' ) . '</p>'
			. self::code( "Authorization: Basic <base64 de usuario:senha-de-aplicativo>\n\nprintf 'usuario:xxxx xxxx xxxx xxxx xxxx xxxx' | base64" )
			. '<p>' . esc_html__( 'Codex com variável de ambiente (fora do arquivo de configuração):', 'site-mcp' ) . '</p>'
			. self::code( "[mcp_servers.{$name}]\nurl = \"{$endpoint}\"\nenv_http_headers = { \"Authorization\" = \"{$env}\" }" )
			. '<p>' . esc_html__( 'Claude Desktop, Cursor, Gemini CLI e outros pelo JSON mcpServers:', 'site-mcp' ) . '</p>'
			. self::code(
				wp_json_encode(
					array(
						'mcpServers' => array(
							$name => array(
								'command' => 'npx',
								'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
								'env'     => array(
									'WP_API_URL'      => $endpoint,
									'WP_API_USERNAME' => 'usuario',
									'WP_API_PASSWORD' => 'senha-de-aplicativo',
								),
							),
						),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				)
			)
		);
	}

	private static function render_log(): void {
		$log = Control::get_log();
		echo '<h2>' . esc_html__( 'Registro de alterações', 'site-mcp' ) . '</h2>';
		/* translators: %d: quantidade. */
		echo '<p>' . esc_html( sprintf( __( 'As últimas %d alterações: mudanças de configuração desta integração e gravações feitas pelas ferramentas do MCP (entradas que começam com MCP).', 'site-mcp' ), Control::LOG_LIMIT ) ) . '</p>';
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'Nenhuma alteração registrada.', 'site-mcp' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Data', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Usuário', 'site-mcp' ) . '</th><th scope="col">' . esc_html__( 'Alteração', 'site-mcp' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $entry ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( wp_date( 'd/m/Y H:i', (int) $entry['time'] ) ),
				esc_html( (string) $entry['user'] ),
				esc_html( (string) $entry['summary'] )
			);
		}
		echo '</tbody></table>';
	}
}
