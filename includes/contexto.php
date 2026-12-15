<?php
/**
 * Instruções e guias como resources e prompts MCP (1.4.0+).
 *
 * As ferramentas ler-instrucoes e ler-guia dependem de a IA decidir chamá-las.
 * Aqui quem escolhe é a pessoa, no próprio cliente MCP:
 *
 * - resources, para anexar à conversa: site-mcp://instrucoes e
 *   site-mcp://guias/<slug>, um por guia ativo;
 * - prompts, usados como atalhos: novo-conteudo, revisar-conteudo e guia.
 *
 * O conteúdo é o mesmo das ferramentas e obedece aos mesmos interruptores do
 * painel: com ler-guia desligada, os guias somem também daqui. Nada aqui grava:
 * o prompt devolve texto, e a IA age depois pelas ferramentas, com as permissões
 * do usuário conectado.
 *
 * São objetos do MCP Adapter, não abilities: nunca aparecem em outro servidor.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Resources e prompts do servidor.
 */
final class Context {

	const RESOURCE = '\WP\MCP\Domain\Resources\McpResource';
	const PROMPT   = '\WP\MCP\Domain\Prompts\McpPrompt';

	const URI_INSTRUCTIONS = 'site-mcp://instrucoes';
	const URI_GUIDES       = 'site-mcp://guias/';

	/** O MCP Adapter instalado aceita resources e prompts montados em código? */
	public static function supported(): bool {
		return method_exists( self::RESOURCE, 'fromArray' ) && method_exists( self::PROMPT, 'fromArray' );
	}

	/** Ferramenta ligada no painel, pelo nome curto. */
	private static function tool_on( string $short ): bool {
		return Control::is_enabled( Config::get()->ability( $short ) );
	}

	public static function can_read(): bool {
		return Config::get()->is_active() && current_user_can( 'edit_posts' );
	}

	public static function guide_uri( string $slug ): string {
		return self::URI_GUIDES . $slug;
	}

	/**
	 * Resources expostos agora, em dados simples (painel e testes).
	 *
	 * @return array<string, array{name: string, title: string, description: string}> URI => dados.
	 */
	public static function resource_list(): array {
		$list = array();
		if ( self::tool_on( 'ler-instrucoes' ) ) {
			$list[ self::URI_INSTRUCTIONS ] = array(
				'name'        => 'instrucoes',
				'title'       => __( 'Instruções do site', 'site-mcp' ),
				'description' => __( 'Do que o site trata, o que a IA pode e o que não pode fazer, e o que é cada tipo de conteúdo.', 'site-mcp' ),
			);
		}
		if ( self::tool_on( 'ler-guia' ) ) {
			foreach ( Guides::enabled() as $slug => $guide ) {
				$list[ self::guide_uri( $slug ) ] = array(
					'name'        => $slug,
					'title'       => $guide['title'],
					'description' => $guide['description'],
				);
			}
		}
		return $list;
	}

	/**
	 * Texto em Markdown de um resource.
	 *
	 * @return string|WP_Error
	 */
	public static function read( string $uri ) {
		// O painel pode ter mudado depois de o cliente listar: confere de novo.
		if ( ! isset( self::resource_list()[ $uri ] ) ) {
			return Util::error( 'mcp_resource_not_found', __( 'Recurso não encontrado ou desligado no painel do site.', 'site-mcp' ), 404 );
		}
		if ( self::URI_INSTRUCTIONS === $uri ) {
			return Instructions::markdown();
		}
		return self::guide_text( Guides::get( substr( $uri, strlen( self::URI_GUIDES ) ) ) );
	}

	/** Corpo do guia, com o título só quando o texto não traz o seu. */
	private static function guide_text( array $guide ): string {
		return 0 === strpos( $guide['body'], '# ' ) ? $guide['body'] : '# ' . $guide['title'] . "\n\n" . $guide['body'];
	}

	/**
	 * Prompts expostos agora. Cada um depende das ferramentas que usa.
	 *
	 * @return array<string, array{title: string, description: string, arguments: array[], handler: callable}>
	 */
	public static function prompt_list(): array {
		$list = array();
		$read = self::tool_on( 'ler-instrucoes' );
		if ( $read && self::tool_on( 'criar-conteudo' ) ) {
			$list['novo-conteudo'] = array(
				'title'       => __( 'Novo conteúdo', 'site-mcp' ),
				'description' => __( 'Cria um conteúdo com as regras do site e do tipo escolhido, como rascunho para aprovação.', 'site-mcp' ),
				'arguments'   => array(
					array(
						'name'        => 'tipo',
						/* translators: %s: tipos de conteúdo. */
						'description' => sprintf( __( 'Tipo de conteúdo: %s.', 'site-mcp' ), implode( ', ', Content::allowed() ) ),
						'required'    => true,
					),
				),
				'handler'     => array( __CLASS__, 'prompt_new' ),
			);
		}
		if ( $read && self::tool_on( 'ler-conteudo' ) ) {
			$list['revisar-conteudo'] = array(
				'title'       => __( 'Revisar conteúdo', 'site-mcp' ),
				'description' => __( 'Confere um conteúdo existente contra as regras do site e lista o que ajustar, sem alterar nada.', 'site-mcp' ),
				'arguments'   => array(
					array(
						'name'        => 'id',
						'description' => __( 'ID do conteúdo no WordPress.', 'site-mcp' ),
						'required'    => true,
					),
				),
				'handler'     => array( __CLASS__, 'prompt_review' ),
			);
		}
		$guides = self::tool_on( 'ler-guia' ) ? Guides::enabled() : array();
		if ( $guides ) {
			$list['guia'] = array(
				'title'       => __( 'Abrir guia', 'site-mcp' ),
				'description' => __( 'Carrega um guia do site na conversa.', 'site-mcp' ),
				'arguments'   => array(
					array(
						'name'        => 'slug',
						/* translators: %s: identificadores dos guias. */
						'description' => sprintf( __( 'Identificador do guia: %s.', 'site-mcp' ), implode( ', ', array_keys( $guides ) ) ),
						'required'    => true,
					),
				),
				'handler'     => array( __CLASS__, 'prompt_guide' ),
			);
		}
		return $list;
	}

	/**
	 * @param array $args tipo.
	 * @return array|WP_Error
	 */
	public static function prompt_new( array $args ) {
		$type   = sanitize_key( Util::str( $args, 'tipo' ) );
		$object = Content::type( $type );
		if ( is_wp_error( $object ) ) {
			/* translators: 1: tipo informado, 2: tipos disponíveis. */
			return Util::error( 'mcp_post_type_not_allowed', sprintf( __( 'O tipo de conteúdo "%1$s" não está disponível. Use um destes: %2$s.', 'site-mcp' ), $type, implode( ', ', Content::allowed() ) ), 404 );
		}
		if ( ! current_user_can( $object->cap->edit_posts ) ) {
			/* translators: %s: tipo de conteúdo. */
			return Util::error( 'mcp_forbidden', sprintf( __( 'Seu usuário não pode criar conteúdo do tipo "%s".', 'site-mcp' ), $type ), 403 );
		}
		$parts = array(
			/* translators: 1: rótulo do tipo, 2: nome do tipo, 3: nome do site. */
			sprintf( __( 'Quero criar um conteúdo do tipo %1$s (%2$s) no site %3$s.', 'site-mcp' ), $object->labels->singular_name, $type, get_bloginfo( 'name' ) ),
			'1. ' . __( 'Siga as instruções do site abaixo.', 'site-mcp' ) . "\n"
			. '2. ' . __( 'Se eu ainda não disse o assunto ou faltar algum dado, pergunte antes de escrever. Não invente informações.', 'site-mcp' ) . "\n"
			/* translators: %s: nome da ferramenta. */
			. '3. ' . sprintf( __( 'Crie com %s, como rascunho (status draft).', 'site-mcp' ), Instructions::tool_name( 'criar-conteudo' ) ) . "\n"
			. '4. ' . __( 'Mostre o resultado e espere minha aprovação antes de publicar.', 'site-mcp' ),
			Instructions::markdown( $type ),
		);
		return self::message( array_merge( $parts, self::scoped_guides( $type ) ) );
	}

	/**
	 * O texto do conteúdo não entra no prompt: a IA lê pela ferramenta, como dado.
	 *
	 * @param array $args id.
	 * @return array|WP_Error
	 */
	public static function prompt_review( array $args ) {
		$post = Content::post( (int) Util::str( $args, 'id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return Util::error( 'mcp_forbidden', __( 'Seu usuário não pode editar este conteúdo.', 'site-mcp' ), 403 );
		}
		$parts = array(
			/* translators: 1: ID, 2: tipo de conteúdo, 3: nome do site. */
			sprintf( __( 'Revise o conteúdo de ID %1$d (%2$s) do site %3$s.', 'site-mcp' ), $post->ID, $post->post_type, get_bloginfo( 'name' ) ),
			/* translators: %s: nome da ferramenta. */
			'1. ' . sprintf( __( 'Leia com %s.', 'site-mcp' ), Instructions::tool_name( 'ler-conteudo' ) ) . "\n"
			. '2. ' . __( 'Confira contra as instruções do site abaixo: regras de preenchimento, o que não pode, ortografia e campos vazios.', 'site-mcp' ) . "\n"
			. '3. ' . __( 'Liste o que ajustar, com a sugestão de cada texto. Não altere nada antes de eu aprovar.', 'site-mcp' ),
			Instructions::markdown( $post->post_type ),
		);
		return self::message( array_merge( $parts, self::scoped_guides( $post->post_type ) ) );
	}

	/**
	 * @param array $args slug.
	 * @return array|WP_Error
	 */
	public static function prompt_guide( array $args ) {
		$slug  = sanitize_title( Util::str( $args, 'slug' ) );
		$guide = Guides::get( $slug );
		if ( ! $guide ) {
			/* translators: 1: guia informado, 2: guias disponíveis. */
			return Util::error( 'mcp_guide_not_found', sprintf( __( 'Guia "%1$s" não encontrado ou desligado. Use um destes: %2$s.', 'site-mcp' ), $slug, implode( ', ', array_keys( Guides::enabled() ) ) ), 404 );
		}
		return self::message( array( __( 'Siga este guia do site nesta conversa.', 'site-mcp' ), self::guide_text( $guide ) ) );
	}

	/** Texto completo dos guias com escopo no tipo, se a leitura de guias estiver ligada. */
	private static function scoped_guides( string $post_type ): array {
		return self::tool_on( 'ler-guia' ) ? array_map( array( __CLASS__, 'guide_text' ), array_values( Guides::for_post_type( $post_type ) ) ) : array();
	}

	private static function message( array $parts ): array {
		return array(
			'messages' => array(
				array(
					'role'    => 'user',
					'content' => array(
						'type' => 'text',
						'text' => implode( "\n\n", $parts ),
					),
				),
			),
		);
	}

	/**
	 * Resources para create_server(). Vazio se o MCP Adapter for antigo.
	 *
	 * @return object[]
	 */
	public static function resources(): array {
		if ( ! self::supported() ) {
			return array();
		}
		$out = array();
		foreach ( self::resource_list() as $uri => $item ) {
			$out[] = call_user_func(
				array( self::RESOURCE, 'fromArray' ),
				array_merge(
					$item,
					array(
						'uri'        => $uri,
						'mimeType'   => 'text/markdown',
						'permission' => array( __CLASS__, 'can_read' ),
						'handler'    => static function () use ( $uri ) {
							$text = self::read( $uri );
							return is_wp_error( $text ) ? $text : array(
								array(
									'uri'      => $uri,
									'mimeType' => 'text/markdown',
									'text'     => $text,
								),
							);
						},
					)
				)
			);
		}
		return self::valid( $out );
	}

	/**
	 * Prompts para create_server(). Vazio se o MCP Adapter for antigo.
	 *
	 * @return object[]
	 */
	public static function prompts(): array {
		if ( ! self::supported() ) {
			return array();
		}
		$out = array();
		foreach ( self::prompt_list() as $name => $item ) {
			$out[] = call_user_func(
				array( self::PROMPT, 'fromArray' ),
				array_merge(
					$item,
					array(
						'name'       => $name,
						'permission' => array( __CLASS__, 'can_read' ),
					)
				)
			);
		}
		return self::valid( $out );
	}

	/** Tira os itens que o adapter recusou: um guia com problema não derruba o servidor. */
	private static function valid( array $items ): array {
		return array_values(
			array_filter(
				$items,
				static function ( $item ) {
					return is_object( $item ) && ! is_wp_error( $item );
				}
			)
		);
	}
}
