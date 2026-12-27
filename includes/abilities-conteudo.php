<?php
/**
 * Tools de conteúdo: posts, páginas e qualquer tipo de conteúdo (CPT).
 *
 * As tools são genéricas por tipo: todo CPT público ou com tela no painel entra
 * automaticamente, sem código extra, e pode ser desligado no painel. A
 * exposição no MCP não depende de show_in_rest. Não há tool de exclusão: o
 * status trash não é aceito.
 *
 * @package SiteMcp
 */

namespace SiteMcp;

use WP_Error;
use WP_Post;
use WP_Post_Type;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Regras de tipos de conteúdo, taxonomias e campos expostos.
 */
final class Content {

	const STATUSES = array( 'draft', 'pending', 'publish', 'future', 'private' );

	/** Tipos internos do WordPress e do WooCommerce (produtos e pedidos têm tools próprias). */
	private static function excluded(): array {
		return array(
			'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache',
			'user_request', 'wp_block', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation',
			'wp_font_family', 'wp_font_face', 'product', 'product_variation', Guides::POST_TYPE,
		);
	}

	/**
	 * Tipos disponíveis para o MCP (antes dos interruptores do painel).
	 *
	 * @return string[]
	 */
	public static function available(): array {
		$names = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			if ( in_array( $name, self::excluded(), true ) || 0 === strpos( $name, 'shop_' ) || 0 === strpos( $name, 'wp_' ) ) {
				continue;
			}
			if ( $object->public || $object->show_ui ) {
				$names[] = $name;
			}
		}

		/**
		 * Tipos de conteúdo que o Site MCP pode expor.
		 *
		 * @param string[] $names Nomes dos tipos.
		 */
		return array_values( array_unique( (array) apply_filters( 'site_mcp_post_types', $names ) ) );
	}

	/**
	 * Tipos expostos agora: disponíveis e ligados no painel.
	 *
	 * @return string[]
	 */
	public static function allowed(): array {
		return array_values( array_filter( self::available(), array( Control::class, 'post_type_enabled' ) ) );
	}

	/**
	 * @return WP_Post_Type|WP_Error
	 */
	public static function type( string $post_type ) {
		$object = get_post_type_object( $post_type );
		if ( ! $object || ! in_array( $post_type, self::allowed(), true ) ) {
			/* translators: %s: tipo de conteúdo. */
			return Util::error( 'mcp_post_type_not_allowed', sprintf( __( 'O tipo de conteúdo "%s" não está disponível no MCP.', 'site-mcp' ), $post_type ), 404 );
		}
		return $object;
	}

	/**
	 * @return WP_Post|WP_Error
	 */
	public static function post( int $id ) {
		$post = get_post( $id );
		if ( ! $post || 'trash' === $post->post_status || is_wp_error( self::type( $post->post_type ) ) ) {
			return Util::error( 'mcp_post_not_found', __( 'Conteúdo não encontrado ou fora dos tipos disponíveis.', 'site-mcp' ), 404 );
		}
		return $post;
	}

	/**
	 * Taxonomias de um tipo de conteúdo com tela no painel.
	 *
	 * @return string[]
	 */
	public static function taxonomies( string $post_type ): array {
		$names = array();
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $name => $taxonomy ) {
			if ( $taxonomy->show_ui && 'post_format' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** Taxonomia ligada a pelo menos um tipo exposto. */
	public static function taxonomy_allowed( string $taxonomy ): bool {
		foreach ( self::allowed() as $post_type ) {
			if ( in_array( $taxonomy, self::taxonomies( $post_type ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Campos personalizados expostos de um tipo: meta registrada com show_in_rest
	 * ou liberada pelo filtro site_mcp_meta_keys.
	 *
	 * @return array<string, array> Chave => type, description, single.
	 */
	public static function meta_fields( string $post_type ): array {
		$registered = array_merge( get_registered_meta_keys( 'post', '' ), get_registered_meta_keys( 'post', $post_type ) );
		$fields     = array();
		foreach ( $registered as $key => $args ) {
			if ( ! empty( $args['show_in_rest'] ) ) {
				$fields[ $key ] = array(
					'type'        => isset( $args['type'] ) ? (string) $args['type'] : 'string',
					'description' => isset( $args['description'] ) ? (string) $args['description'] : '',
					'single'      => ! empty( $args['single'] ),
				);
			}
		}

		/**
		 * Campos personalizados que as tools de conteúdo leem e gravam.
		 *
		 * @param array<string, array> $fields    Chave => type, description, single.
		 * @param string               $post_type Tipo de conteúdo.
		 */
		return (array) apply_filters( 'site_mcp_meta_keys', $fields, $post_type );
	}

	public static function summary( WP_Post $post ): array {
		return array(
			'id'       => $post->ID,
			'type'     => $post->post_type,
			'title'    => get_the_title( $post ),
			'status'   => $post->post_status,
			'slug'     => $post->post_name,
			'date'     => $post->post_date,
			'modified' => $post->post_modified,
			'author'   => get_the_author_meta( 'display_name', (int) $post->post_author ),
			'link'     => get_permalink( $post ),
		);
	}

	public static function full( WP_Post $post ): array {
		$data                   = self::summary( $post );
		$data['content']        = $post->post_content;
		$data['excerpt']        = $post->post_excerpt;
		$data['parent']         = (int) $post->post_parent;
		$data['menu_order']     = (int) $post->menu_order;
		$data['template']       = (string) get_page_template_slug( $post );
		$data['edit_link']      = get_edit_post_link( $post->ID, 'raw' );
		$thumbnail              = (int) get_post_thumbnail_id( $post );
		$data['featured_image'] = $thumbnail ? array(
			'id'  => $thumbnail,
			'url' => wp_get_attachment_url( $thumbnail ),
		) : null;

		$data['terms'] = array();
		foreach ( self::taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = get_the_terms( $post, $taxonomy );
			$data['terms'][ $taxonomy ] = is_array( $terms ) ? array_map(
				static function ( $term ) {
					return array(
						'id'   => $term->term_id,
						'name' => $term->name,
						'slug' => $term->slug,
					);
				},
				$terms
			) : array();
		}

		$data['meta'] = array();
		foreach ( self::meta_fields( $post->post_type ) as $key => $field ) {
			$data['meta'][ $key ] = get_post_meta( $post->ID, $key, ! empty( $field['single'] ) );
		}
		return $data;
	}

	/**
	 * Como o item aparece no registro, ex.: page 12 (Sobre) (1.5.1+).
	 */
	public static function log_label( WP_Post $post ): string {
		$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
		$title = '' !== $title ? mb_substr( $title, 0, 80 ) : __( 'sem título', 'site-mcp' );
		return sprintf( '%1$s %2$d (%3$s)', $post->post_type, $post->ID, $title );
	}

	/**
	 * Campos enviados numa gravação, para o registro: title, status draft → publish,
	 * meta._preco, terms.category (1.5.1+).
	 *
	 * @param array  $input  Entrada da ferramenta.
	 * @param string $before Status antes da gravação ('' ao criar).
	 * @param string $after  Status depois da gravação.
	 */
	public static function log_fields( array $input, string $before = '', string $after = '' ): string {
		$fields = array();
		foreach ( $input as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, array( 'id', 'post_type' ), true ) ) {
				continue;
			}
			if ( in_array( $key, array( 'meta', 'terms' ), true ) && is_array( $value ) ) {
				foreach ( array_keys( $value ) as $sub ) {
					$fields[] = $key . '.' . $sub;
				}
				continue;
			}
			if ( 'status' === $key && '' !== $before && $before !== $after ) {
				$fields[] = sprintf( 'status %1$s → %2$s', $before, $after );
				continue;
			}
			$fields[] = $key;
		}
		return $fields ? implode( ', ', $fields ) : '-';
	}

	/**
	 * Permissão para gravar com um status.
	 *
	 * @return true|WP_Error
	 */
	public static function can_use_status( WP_Post_Type $type, string $status ) {
		if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) {
			return Util::error( 'mcp_cannot_publish', __( 'Seu usuário não pode publicar este tipo de conteúdo; salve como rascunho ou pendente.', 'site-mcp' ), 403 );
		}
		return true;
	}

	/**
	 * Monta os campos de wp_insert_post/wp_update_post a partir da entrada.
	 */
	public static function postarr( array $input ): array {
		$map = array(
			'title'      => 'post_title',
			'content'    => 'post_content',
			'excerpt'    => 'post_excerpt',
			'status'     => 'post_status',
			'slug'       => 'post_name',
			'date'       => 'post_date',
			'parent'     => 'post_parent',
			'menu_order' => 'menu_order',
		);
		$postarr = array();
		foreach ( $map as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$postarr[ $field ] = $input[ $key ];
			}
		}
		if ( isset( $input['template'] ) ) {
			$postarr['page_template'] = (string) $input['template'];
		}
		return $postarr;
	}

	/**
	 * Aplica imagem destacada, termos e campos personalizados.
	 *
	 * @return true|WP_Error
	 */
	public static function apply_extras( int $post_id, string $post_type, array $input ) {
		if ( array_key_exists( 'featured_image_id', $input ) ) {
			$image = (int) $input['featured_image_id'];
			if ( 0 === $image ) {
				delete_post_thumbnail( $post_id );
			} elseif ( wp_attachment_is_image( $image ) ) {
				set_post_thumbnail( $post_id, $image );
			} else {
				return Util::error( 'mcp_invalid_image', __( 'featured_image_id não é uma imagem da biblioteca de mídia.', 'site-mcp' ) );
			}
		}

		if ( isset( $input['terms'] ) && is_array( $input['terms'] ) ) {
			$allowed = self::taxonomies( $post_type );
			foreach ( $input['terms'] as $taxonomy => $terms ) {
				$taxonomy = (string) $taxonomy;
				$object   = get_taxonomy( $taxonomy );
				if ( ! $object || ! in_array( $taxonomy, $allowed, true ) ) {
					/* translators: %s: taxonomia. */
					return Util::error( 'mcp_invalid_taxonomy', sprintf( __( 'A taxonomia "%s" não pertence a este tipo de conteúdo.', 'site-mcp' ), $taxonomy ) );
				}
				if ( ! current_user_can( $object->cap->assign_terms ) ) {
					return Util::error( 'mcp_cannot_assign_terms', __( 'Seu usuário não pode atribuir termos desta taxonomia.', 'site-mcp' ), 403 );
				}
				$values = array_map(
					static function ( $value ) {
						return is_numeric( $value ) ? (int) $value : (string) $value;
					},
					(array) $terms
				);
				$result = wp_set_object_terms( $post_id, $values, $taxonomy );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}

		if ( isset( $input['meta'] ) && is_array( $input['meta'] ) ) {
			$fields = self::meta_fields( $post_type );
			foreach ( $input['meta'] as $key => $value ) {
				$key = (string) $key;
				if ( ! isset( $fields[ $key ] ) ) {
					/* translators: %s: chave do campo. */
					return Util::error( 'mcp_invalid_meta', sprintf( __( 'O campo "%s" não está exposto para este tipo de conteúdo.', 'site-mcp' ), $key ) );
				}
				if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
					return Util::error( 'mcp_cannot_edit_meta', __( 'Seu usuário não pode editar este campo.', 'site-mcp' ), 403 );
				}
				if ( empty( $fields[ $key ]['single'] ) && is_array( $value ) ) {
					delete_post_meta( $post_id, $key );
					foreach ( $value as $item ) {
						add_post_meta( $post_id, $key, wp_slash( $item ) );
					}
				} else {
					update_post_meta( $post_id, $key, wp_slash( $value ) );
				}
			}
		}
		return true;
	}

	/** Propriedades de entrada comuns a criar e atualizar. */
	public static function write_properties(): array {
		return array(
			'title'             => array( 'type' => 'string', 'description' => 'Título.' ),
			'content'           => array( 'type' => 'string', 'description' => 'Conteúdo em HTML ou marcação de blocos do editor.' ),
			'excerpt'           => array( 'type' => 'string', 'description' => 'Resumo.' ),
			'status'            => array(
				'type'        => 'string',
				'enum'        => self::STATUSES,
				'description' => 'Status. Padrão ao criar: draft. publish, future e private exigem permissão de publicar.',
			),
			'date'              => array( 'type' => 'string', 'description' => 'Data local Y-m-d H:i:s (obrigatória para status future).' ),
			'slug'              => array( 'type' => 'string' ),
			'parent'            => array( 'type' => 'integer', 'description' => 'ID do pai (tipos hierárquicos).' ),
			'menu_order'        => array( 'type' => 'integer' ),
			'template'          => array( 'type' => 'string', 'description' => 'Slug do template de página, quando aplicável.' ),
			'featured_image_id' => array( 'type' => 'integer', 'description' => 'ID da imagem destacada; 0 remove.' ),
			'terms'             => array(
				'type'                 => 'object',
				'description'          => 'Taxonomia => lista de IDs ou nomes. Substitui os termos da taxonomia informada.',
				'additionalProperties' => array( 'type' => 'array' ),
			),
			'meta'              => array(
				'type'        => 'object',
				'description' => 'Campos personalizados expostos (ver listar-tipos-de-conteudo).',
			),
		);
	}
}

add_action(
	'site_mcp_define',
	static function () {
		Catalog::define(
			'listar-tipos-de-conteudo',
			array(
				'label'        => __( 'Listar tipos de conteúdo', 'site-mcp' ),
				'description'  => __( 'Lista os tipos de conteúdo disponíveis (posts, páginas e CPTs), com o que cada um é (description), as regras de preenchimento do site (instrucoes), os guias que se aplicam, as taxonomias e os campos personalizados editáveis. Use antes de criar ou editar conteúdo.', 'site-mcp' ),
				'group'        => 'conteudo',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array() ),
				'permission'   => static function () {
					return current_user_can( 'edit_posts' );
				},
				'execute'      => static function () {
					$types = array();
					foreach ( Content::allowed() as $name ) {
						$object = get_post_type_object( $name );
						if ( ! $object || ! current_user_can( $object->cap->edit_posts ) ) {
							continue;
						}
						$taxonomies = array();
						foreach ( Content::taxonomies( $name ) as $taxonomy ) {
							$taxonomies[] = array(
								'name'         => $taxonomy,
								'label'        => get_taxonomy( $taxonomy )->label,
								'hierarchical' => (bool) get_taxonomy( $taxonomy )->hierarchical,
							);
						}
						$info    = Instructions::type_info( $name );
						$types[] = array(
							'name'         => $name,
							'label'        => $object->label,
							'description'  => $info['description'],
							'instrucoes'   => $info['instrucoes'],
							'guias'        => $info['guias'],
							'hierarchical' => (bool) $object->hierarchical,
							'can_publish'  => current_user_can( $object->cap->publish_posts ),
							'supports'     => array_keys( get_all_post_type_supports( $name ) ),
							'taxonomies'   => $taxonomies,
							'meta'         => Content::meta_fields( $name ),
						);
					}
					return array( 'types' => $types );
				},
			)
		);

		Catalog::define(
			'listar-conteudo',
			array(
				'label'        => __( 'Listar conteúdo', 'site-mcp' ),
				'description'  => __( 'Lista posts, páginas ou itens de um CPT, com busca, filtro por status e por termo, e paginação.', 'site-mcp' ),
				'group'        => 'conteudo',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'post_type' => array( 'type' => 'string', 'description' => 'Tipo de conteúdo. Padrão: post.' ),
						'status'    => array( 'type' => 'string', 'enum' => array_merge( array( 'any' ), Content::STATUSES ), 'description' => 'Padrão: any.' ),
						'search'    => array( 'type' => 'string' ),
						'taxonomy'  => array( 'type' => 'string', 'description' => 'Filtrar por taxonomia (use com term).' ),
						'term'      => array( 'type' => 'string', 'description' => 'Slug do termo.' ),
						'orderby'   => array( 'type' => 'string', 'enum' => array( 'date', 'modified', 'title', 'menu_order' ) ),
						'order'     => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
						'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
						'page'      => array( 'type' => 'integer', 'minimum' => 1 ),
					)
				),
				'permission'   => static function ( array $input ) {
					$type = Content::type( Util::str( $input, 'post_type', 'post' ) );
					return is_wp_error( $type ) ? $type : current_user_can( $type->cap->edit_posts );
				},
				'execute'      => static function ( $input ) {
					$input     = (array) $input;
					$post_type = Util::str( $input, 'post_type', 'post' );
					$status    = Util::str( $input, 'status', 'any' );
					$args      = array(
						'post_type'           => $post_type,
						'post_status'         => 'any' === $status ? array_values( array_diff( Content::STATUSES, array() ) ) : $status,
						's'                   => Util::str( $input, 'search' ),
						'orderby'             => Util::str( $input, 'orderby', 'date' ),
						'order'               => strtoupper( Util::str( $input, 'order', 'desc' ) ),
						'posts_per_page'      => Util::int( $input, 'per_page', 20, 1, 50 ),
						'paged'               => Util::int( $input, 'page', 1, 1, 10000 ),
						'ignore_sticky_posts' => true,
						'no_found_rows'       => false,
					);
					$taxonomy  = Util::str( $input, 'taxonomy' );
					if ( '' !== $taxonomy ) {
						if ( ! in_array( $taxonomy, Content::taxonomies( $post_type ), true ) ) {
							return Util::error( 'mcp_invalid_taxonomy', __( 'Taxonomia inválida para este tipo de conteúdo.', 'site-mcp' ) );
						}
						$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
							array(
								'taxonomy' => $taxonomy,
								'field'    => 'slug',
								'terms'    => Util::str( $input, 'term' ),
							),
						);
					}
					$query = new WP_Query( $args );
					return array(
						'items'       => array_map( array( Content::class, 'summary' ), $query->posts ),
						'total'       => (int) $query->found_posts,
						'total_pages' => (int) $query->max_num_pages,
					);
				},
			)
		);

		Catalog::define(
			'ler-conteudo',
			array(
				'label'        => __( 'Ler conteúdo', 'site-mcp' ),
				'description'  => __( 'Lê um post, página ou item de CPT pelo ID: conteúdo, resumo, status, imagem destacada, termos e campos personalizados expostos.', 'site-mcp' ),
				'group'        => 'conteudo',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema( array( 'id' => array( 'type' => 'integer' ) ), array( 'id' ) ),
				'permission'   => static function ( array $input ) {
					$post = Content::post( (int) ( $input['id'] ?? 0 ) );
					return is_wp_error( $post ) ? $post : current_user_can( 'edit_post', $post->ID );
				},
				'execute'      => static function ( $input ) {
					$post = Content::post( (int) $input['id'] );
					return is_wp_error( $post ) ? $post : Content::full( $post );
				},
			)
		);

		Catalog::define(
			'criar-conteudo',
			array(
				'label'        => __( 'Criar conteúdo', 'site-mcp' ),
				'description'  => __( 'Cria um post, página ou item de CPT. Salva como rascunho, a menos que outro status seja pedido e o usuário possa publicar. Antes, leia as regras do tipo em ler-instrucoes (com post_type).', 'site-mcp' ),
				'group'        => 'conteudo',
				'input_schema' => Util::schema(
					array_merge(
						array( 'post_type' => array( 'type' => 'string', 'description' => 'Tipo de conteúdo (ver listar-tipos-de-conteudo).' ) ),
						Content::write_properties()
					),
					array( 'post_type', 'title' )
				),
				'permission'   => static function ( array $input ) {
					$type = Content::type( Util::str( $input, 'post_type' ) );
					if ( is_wp_error( $type ) ) {
						return $type;
					}
					if ( ! current_user_can( $type->cap->create_posts ) ) {
						return false;
					}
					return Content::can_use_status( $type, Util::str( $input, 'status', 'draft' ) );
				},
				'execute'      => static function ( $input ) {
					$input                  = (array) $input;
					$postarr                = Content::postarr( $input );
					$postarr['post_type']   = $input['post_type'];
					$postarr['post_status'] = $postarr['post_status'] ?? 'draft';
					$postarr['post_author'] = get_current_user_id();
					$post_id                = wp_insert_post( wp_slash( $postarr ), true );
					if ( is_wp_error( $post_id ) ) {
						return $post_id;
					}
					$extras  = Content::apply_extras( (int) $post_id, (string) $input['post_type'], $input );
					$created = get_post( $post_id );
					/* translators: 1: item, 2: status, 3: campos enviados. */
					$entry = sprintf( __( '%1$s criado com status %2$s; campos: %3$s', 'site-mcp' ), Content::log_label( $created ), $created->post_status, Content::log_fields( $input ) );
					if ( is_wp_error( $extras ) ) {
						/* translators: %s: código do erro. */
						$entry .= sprintf( __( ' (erro depois de criar: %s)', 'site-mcp' ), $extras->get_error_code() );
					}
					Control::log_tool( 'criar-conteudo', $entry );
					if ( is_wp_error( $extras ) ) {
						return $extras;
					}
					return Content::full( $created );
				},
			)
		);

		Catalog::define(
			'atualizar-conteudo',
			array(
				'label'        => __( 'Atualizar conteúdo', 'site-mcp' ),
				'description'  => __( 'Atualiza campos de um post, página ou item de CPT existente. Envie só os campos que mudam. Não exclui conteúdo. Antes, leia as regras do tipo em ler-instrucoes (com post_type).', 'site-mcp' ),
				'group'        => 'conteudo',
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array_merge( array( 'id' => array( 'type' => 'integer' ) ), Content::write_properties() ),
					array( 'id' )
				),
				'permission'   => static function ( array $input ) {
					$post = Content::post( (int) ( $input['id'] ?? 0 ) );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					if ( ! current_user_can( 'edit_post', $post->ID ) ) {
						return false;
					}
					if ( isset( $input['status'] ) && $input['status'] !== $post->post_status ) {
						return Content::can_use_status( get_post_type_object( $post->post_type ), (string) $input['status'] );
					}
					return true;
				},
				'execute'      => static function ( $input ) {
					$input = (array) $input;
					$post  = Content::post( (int) $input['id'] );
					if ( is_wp_error( $post ) ) {
						return $post;
					}
					$before  = $post->post_status;
					$postarr = Content::postarr( $input );
					if ( $postarr ) {
						$postarr['ID'] = $post->ID;
						$result        = wp_update_post( wp_slash( $postarr ), true );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
					$extras  = Content::apply_extras( $post->ID, $post->post_type, $input );
					$updated = get_post( $post->ID );
					$entry   = Content::log_label( $updated ) . ': ' . Content::log_fields( $input, $before, $updated->post_status );
					if ( is_wp_error( $extras ) ) {
						/* translators: %s: código do erro. */
						$entry .= sprintf( __( ' (erro nos campos: %s)', 'site-mcp' ), $extras->get_error_code() );
					}
					Control::log_tool( 'atualizar-conteudo', $entry );
					if ( is_wp_error( $extras ) ) {
						return $extras;
					}
					return Content::full( $updated );
				},
			)
		);

		Catalog::define(
			'listar-termos',
			array(
				'label'        => __( 'Listar termos', 'site-mcp' ),
				'description'  => __( 'Lista categorias, tags ou termos de uma taxonomia dos tipos de conteúdo disponíveis.', 'site-mcp' ),
				'group'        => 'conteudo',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => Util::schema(
					array(
						'taxonomy' => array( 'type' => 'string' ),
						'search'   => array( 'type' => 'string' ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					array( 'taxonomy' )
				),
				'permission'   => static function ( array $input ) {
					$taxonomy = Util::str( $input, 'taxonomy' );
					if ( ! Content::taxonomy_allowed( $taxonomy ) ) {
						return Util::error( 'mcp_invalid_taxonomy', __( 'Taxonomia indisponível no MCP.', 'site-mcp' ), 404 );
					}
					return current_user_can( get_taxonomy( $taxonomy )->cap->assign_terms );
				},
				'execute'      => static function ( $input ) {
					$input    = (array) $input;
					$per_page = Util::int( $input, 'per_page', 50, 1, 100 );
					$terms    = get_terms(
						array(
							'taxonomy'   => (string) $input['taxonomy'],
							'hide_empty' => false,
							'search'     => Util::str( $input, 'search' ),
							'number'     => $per_page,
							'offset'     => ( Util::int( $input, 'page', 1, 1, 10000 ) - 1 ) * $per_page,
						)
					);
					if ( is_wp_error( $terms ) ) {
						return $terms;
					}
					return array(
						'items' => array_map(
							static function ( $term ) {
								return array(
									'id'          => $term->term_id,
									'name'        => $term->name,
									'slug'        => $term->slug,
									'parent'      => $term->parent,
									'count'       => $term->count,
									'description' => $term->description,
								);
							},
							$terms
						),
					);
				},
			)
		);

		Catalog::define(
			'criar-termo',
			array(
				'label'        => __( 'Criar termo', 'site-mcp' ),
				'description'  => __( 'Cria uma categoria, tag ou termo em uma taxonomia disponível.', 'site-mcp' ),
				'group'        => 'conteudo',
				'input_schema' => Util::schema(
					array(
						'taxonomy'    => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'slug'        => array( 'type' => 'string' ),
						'parent'      => array( 'type' => 'integer' ),
						'description' => array( 'type' => 'string' ),
					),
					array( 'taxonomy', 'name' )
				),
				'permission'   => static function ( array $input ) {
					$taxonomy = Util::str( $input, 'taxonomy' );
					if ( ! Content::taxonomy_allowed( $taxonomy ) ) {
						return Util::error( 'mcp_invalid_taxonomy', __( 'Taxonomia indisponível no MCP.', 'site-mcp' ), 404 );
					}
					return current_user_can( get_taxonomy( $taxonomy )->cap->edit_terms );
				},
				'execute'      => static function ( $input ) {
					$input  = (array) $input;
					$result = wp_insert_term(
						wp_slash( (string) $input['name'] ),
						(string) $input['taxonomy'],
						array(
							'slug'        => Util::str( $input, 'slug' ),
							'parent'      => isset( $input['parent'] ) ? (int) $input['parent'] : 0,
							'description' => wp_slash( Util::str( $input, 'description' ) ),
						)
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$term = get_term( $result['term_id'], (string) $input['taxonomy'] );
					/* translators: 1: taxonomia, 2: ID do termo, 3: nome. */
					Control::log_tool( 'criar-termo', sprintf( __( '%1$s %2$d (%3$s) criado', 'site-mcp' ), (string) $input['taxonomy'], (int) $term->term_id, mb_substr( (string) $term->name, 0, 80 ) ) );
					return array(
						'id'   => $term->term_id,
						'name' => $term->name,
						'slug' => $term->slug,
					);
				},
			)
		);
	}
);
