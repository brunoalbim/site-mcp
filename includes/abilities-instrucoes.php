<?php
/**
 * Tools de instruções e guias para a IA (1.3.0+).
 *
 * ler-instrucoes e ler-guia entregam, em qualquer cliente MCP, o mesmo
 * contexto que as instructions do servidor resumem. salvar-guia deixa a IA
 * registrar um guia do painel a pedido do usuário; começa desligada e só
 * administradores a usam.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		Catalog::define(
			'ler-instrucoes',
			array(
				'label'        => __( 'Ler instruções do site', 'site-mcp' ),
				'description'  => __( 'Instruções do site para a IA: do que o site trata, o que pode e o que não pode ser feito, o que é cada tipo de conteúdo, as regras de preenchimento e a lista de guias. Chame antes de criar ou alterar conteúdo; com post_type, traz só o que vale para aquele tipo.', 'site-mcp' ),
				'group'        => 'instrucoes',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'post_type' => array(
							'type'        => 'string',
							'description' => 'Opcional: só as regras e os guias deste tipo de conteúdo (ver listar-tipos-de-conteudo).',
						),
					)
				),
				'permission'   => static function () {
					return current_user_can( 'edit_posts' );
				},
				'execute'      => static function ( $input = array() ) {
					return Instructions::full( Util::str( is_array( $input ) ? $input : array(), 'post_type' ) );
				},
			)
		);

		Catalog::define(
			'ler-guia',
			array(
				'label'        => __( 'Ler guia', 'site-mcp' ),
				'description'  => __( 'Lê o texto completo de um guia do site (passo a passo e regras de um assunto). Os guias disponíveis e quando usar cada um estão em ler-instrucoes.', 'site-mcp' ),
				'group'        => 'instrucoes',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'guia' => array(
							'type'        => 'string',
							'description' => 'Identificador do guia (slug), ex.: fluxo-de-conteudo.',
						),
					),
					array( 'guia' )
				),
				'permission'   => static function () {
					return current_user_can( 'edit_posts' );
				},
				'execute'      => static function ( $input ) {
					$slug  = Util::str( is_array( $input ) ? $input : array(), 'guia' );
					$guide = Guides::get( $slug );
					if ( ! $guide ) {
						/* translators: %s: slug. */
						return Util::error( 'mcp_guide_not_found', sprintf( __( 'Guia "%s" não encontrado ou desligado. Veja a lista em ler-instrucoes.', 'site-mcp' ), $slug ), 404 );
					}
					return array(
						'slug'        => $guide['slug'],
						'title'       => $guide['title'],
						'description' => $guide['description'],
						'post_types'  => $guide['post_types'],
						'origin'      => $guide['origin'],
						'conteudo'    => $guide['body'],
					);
				},
			)
		);

		Catalog::define(
			'salvar-guia',
			array(
				'label'        => __( 'Salvar guia', 'site-mcp' ),
				'description'  => __( 'Cria ou atualiza um guia do painel com regras do projeto, quando o usuário pedir para registrar uma instrução. Não altera guias do sistema nem do tema. Envie só os campos que mudam ao atualizar. A versão anterior fica nas revisões do guia.', 'site-mcp' ),
				'group'        => 'instrucoes',
				'readonly'     => false,
				'idempotent'   => true,
				'default'      => false,
				'input_schema' => Util::schema(
					array(
						'guia'      => array(
							'type'        => 'string',
							'description' => 'Identificador (slug): letras minúsculas, números e hífen, ex.: atendimento-whatsapp.',
						),
						'nome'      => array(
							'type'        => 'string',
							'description' => 'Título do guia (obrigatório ao criar).',
						),
						'descricao' => array(
							'type'        => 'string',
							'description' => 'Uma frase dizendo em que pedidos abrir o guia (obrigatória ao criar, até 300 caracteres).',
						),
						'tipos'     => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Opcional: tipos de conteúdo a que o guia se aplica. Vazio: o site todo.',
						),
						'conteudo'  => array(
							'type'        => 'string',
							'description' => 'Texto do guia em texto puro ou Markdown (obrigatório ao criar).',
						),
					),
					array( 'guia' )
				),
				'permission'   => static function () {
					return current_user_can( 'manage_options' );
				},
				'execute'      => static function ( $input ) {
					return Guides::save_panel( is_array( $input ) ? $input : array() );
				},
			)
		);
	}
);
