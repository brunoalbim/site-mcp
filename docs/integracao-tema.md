# Contrato de integração com temas

**Contrato v2 · Site MCP 1.1.0 ou mais novo**

Este documento é a fonte de verdade de como um tema (ou um plugin do site) se conecta ao Site MCP. A skill `desenvolvimento-sites-wordpress` mantém um espelho em `skills/desenvolvimento-sites-wordpress/references/servidor-mcp-tema.md`, no repositório `brunoalbim/skills-build-websites-ai`. Ao mudar o contrato, siga a seção [Sincronização com a skill](#10-sincronização-com-a-skill).

## Visão geral

| Camada | Responsabilidade |
|---|---|
| WordPress 6.9+ | Abilities API no core. |
| Plugin MCP Adapter | Protocolo MCP (transporte HTTP). |
| **Site MCP** | Servidor `/wp-json/site-mcp/mcp`, login OAuth 2.1, painel e todas as ferramentas genéricas. Também guarda a lógica sensível das Configurações globais. |
| **Tema** | Diz quais ferramentas específicas o site tem: ativa as Configurações globais e define as próprias em `inc/mcp-site/`. |

O tema nunca depende do plugin para funcionar: todo código de integração fica dentro do action `site_mcp_define` e confere se a classe existe. Com o plugin desativado ou ausente, o site segue normal.

Trocar de tema mantém o servidor, as conexões OAuth e as ferramentas genéricas. Somem só as ferramentas que o tema antigo ativava, incluindo as de Configurações globais.

## 1. O que o plugin entrega sem código no tema

| Grupo | Ferramentas (nome curto) | Capability |
|---|---|---|
| Conteúdo | `listar-tipos-de-conteudo`, `listar-conteudo`, `ler-conteudo`, `criar-conteudo`, `atualizar-conteudo`, `listar-termos`, `criar-termo` | a do tipo de conteúdo e `edit_post` por ID |
| Mídia | `listar-midia`, `enviar-midia-por-url` e `preparar-envio-midia` (1.5.0+, começa desligada) | `upload_files` |
| Menus | `listar-menus`, `ler-menu` (1.5.0+), `listar-versoes-menu` (1.5.0+), `salvar-item-menu` e, começando desligadas (1.5.0+), `criar-menu`, `renomear-menu`, `atribuir-localizacao-menu`, `reordenar-menu` | `edit_theme_options` |
| Menus: exclusão e restauração (1.5.0+, começam desligadas) | `excluir-item-menu`, `excluir-menu`, `restaurar-menu` | `edit_theme_options` |
| WooCommerce | abilities nativas `woocommerce/*` | as do WooCommerce |
| Administração (só leitura) | `listar-usuarios`, `listar-plugins`, `info-tema`, `info-site` e as abilities de leitura `core/*` | `list_users`, `activate_plugins`, `switch_themes`, `manage_options` |
| Instruções para a IA (1.3.0+) | `ler-instrucoes`, `ler-guia` e `salvar-guia` (começa desligada) | `edit_posts`; `manage_options` para salvar |

As abilities ficam registradas como `site-mcp/<nome-curto>`. Cada ferramenta pode ser ligada ou desligada em **Configurações › Integração com IA (MCP)**. Não existe ferramenta que exclua conteúdo, termos ou mídia, nem escrita em usuários, plugins ou tema. As únicas exclusões (1.5.0+) são de itens e menus de navegação, com uma versão guardada antes de cada alteração. O tema não precisa fazer nada para as ferramentas de menu: elas usam as localizações de `register_nav_menus()` e, com o WP Site Lang, as cópias por idioma.

## 2. CPTs e taxonomias: nada a fazer no tema

As ferramentas de conteúdo recebem o parâmetro `post_type`. Todo tipo **público ou com tela no painel** (`public` ou `show_ui`) entra sozinho: `servico`, `depoimento`, `case`, `produto` etc. O plugin ignora tipos internos (`wp_*`, `shop_*` e outros do core).

- O tipo **não precisa** de `show_in_rest` para o MCP; a decisão sobre a REST API é independente, por exemplo para integrações externas.
- Cada tipo pode ser ligado ou desligado no painel.
- Taxonomias do tipo saem por `listar-termos` e `criar-termo`.
- O filtro `site_mcp_post_types` (`string[] $names`) acrescenta ou remove tipos, para casos raros.
- Escreva no `description` do `register_post_type()` o que o tipo é e para que serve (1.3.0+). A IA recebe esse texto em `listar-tipos-de-conteudo`, em `ler-instrucoes` e no resumo do servidor; o painel pode substituí-lo. Ver a [seção 7](#7-instruções-e-guias-para-a-ia-130).

## 3. Campos personalizados

As ferramentas de conteúdo leem e gravam os metadados:

- registrados com `register_post_meta( $post_type, $key, array( 'show_in_rest' => true, 'single' => true, 'type' => 'string', … ) )`, que é a forma recomendada: o tipo e a descrição viram o schema que a IA vê;
- ou liberados pelo filtro `site_mcp_meta_keys`, que recebe `array<string, array{type, description, single}> $fields` e `string $post_type`.

Campos de plugins como o ACF só entram se forem registrados assim, ou pelo filtro.

## 4. Módulo de Configurações globais

As ferramentas `ler-configuracoes` e `atualizar-configuracoes` **só existem quando o tema as ativa**. O tema informa a option e os campos; o plugin aplica as regras de segurança.

### 4.1 Arquivo no tema

O arquivo fica em `inc/mcp-site/configuracoes-globais.php`, carregado pelo `functions.php` junto com as demais ferramentas do site:

```php
<?php
/**
 * Ativa no Site MCP as ferramentas das Configurações globais deste tema.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! method_exists( '\SiteMcp\Options', 'register' ) ) {
			return; // Site MCP ausente ou anterior à 1.1.0.
		}
		\SiteMcp\Options::register(
			'meu_tema_options',
			array(
				'fields'   => meu_tema_option_fields(),
				'sanitize' => 'meu_tema_sanitize_options',
			)
		);
	}
);
```

A tela de opções, a lista de campos e a função de sanitização continuam no módulo de opções do tema (por exemplo, `inc/opcoes.php`). O arquivo de `inc/mcp-site/` só faz a ligação.

### 4.2 `\SiteMcp\Options::register( string $option, array $args = array() ): bool`

| Argumento | Tipo | Obrigatório | Descrição |
|---|---|---|---|
| `$option` | string | sim | Nome da option, um array em `wp_options`. Deve ser o mesmo do `register_setting()`. Aceita `a-z`, `0-9`, `_` e `-`. |
| `fields` | array | recomendado | `chave => array( 'label' => …, 'type' => …, 'description' => … )`. Diz à IA o que é cada campo. Os tipos de referência são `text`, `textarea`, `email`, `url`, `tel`, `number` e `boolean`. Uma string sozinha vira o `label`. |
| `sanitize` | callable | recomendado | Recebe o array completo da option e devolve o array limpo. Normalmente é a mesma função do `sanitize_callback` do `register_setting()`. |

- Chame **uma única vez**, dentro de `site_mcp_define`, que roda em `init` com prioridade 1. Uma segunda chamada gera `_doing_it_wrong` e é ignorada.
- O retorno é `true` quando as ferramentas foram definidas, e `false` quando o argumento é inválido ou o módulo já estava registrado.
- **Sem `sanitize`**, o plugin usa o `sanitize_callback` do `register_setting()`, mas só se ele tiver sido registrado no hook `init`. As requisições do MCP passam pela REST API, que não dispara `admin_init`. Sem nenhum dos dois, a gravação é recusada.
- `\SiteMcp\Options::is_registered()` informa se algum tema ou plugin ativou o módulo na requisição atual.

### 4.3 Regras aplicadas pelo plugin

| Regra | Comportamento |
|---|---|
| Permissão | As duas ferramentas exigem `manage_options`, ou seja, um Administrador. Editores não veem nem alteram as configurações. |
| Segredos | Chaves cujo nome contém `pass`, `secret`, `token`, `api_key`/`apikey`, `private` ou `senha` nunca são lidas nem gravadas, mesmo que estejam em `fields`. |
| Leitura | `ler-configuracoes` devolve `values` (os valores atuais sem segredos, com todo campo de `fields` presente, vazio se não existir) e `fields`. |
| Gravação parcial | `atualizar-configuracoes` recebe `values` só com as chaves que mudam e mescla com o que já está salvo. |
| Chaves conhecidas | Só aceita chaves que já existem na option ou que estão em `fields`. Uma chave desconhecida gera o erro `mcp_unknown_option`. |
| Valores simples | Texto, número, booleano ou `null`. Um array ou objeto gera o erro `mcp_invalid_option`. |
| Sanitização obrigatória | O array completo passa pelo `sanitize` antes do `update_option()`. Sem sanitização, a gravação gera o erro `mcp_options_unsanitized` (HTTP 500) e nada é salvo. |
| Painel | O grupo "Configurações globais" aparece no painel só com o módulo registrado. Sem ele, o painel mostra um aviso com este exemplo. |

### 4.4 Exemplo do módulo de opções do tema

```php
function meu_tema_option_fields(): array {
	return array(
		'telefone'      => array( 'label' => 'Telefone', 'type' => 'tel' ),
		'email'         => array( 'label' => 'E-mail de contato', 'type' => 'email' ),
		'instagram_url' => array( 'label' => 'Instagram (link)', 'type' => 'url' ),
		'cta_texto'     => array( 'label' => 'Texto do botão principal', 'type' => 'text' ),
	);
}

function meu_tema_sanitize_options( $values ): array {
	$values = is_array( $values ) ? $values : array();
	$clean  = array();
	foreach ( meu_tema_option_fields() as $key => $field ) {
		$value = $values[ $key ] ?? '';
		switch ( $field['type'] ) {
			case 'email':
				$clean[ $key ] = sanitize_email( $value );
				break;
			case 'url':
				$clean[ $key ] = esc_url_raw( $value );
				break;
			default:
				$clean[ $key ] = sanitize_text_field( $value );
		}
	}
	return $clean;
}

add_action(
	'init',
	static function () {
		register_setting(
			'meu_tema',
			'meu_tema_options',
			array(
				'type'              => 'array',
				'sanitize_callback' => 'meu_tema_sanitize_options',
				'default'           => array(),
			)
		);
	}
);
```

A sanitização precisa devolver **todas** as chaves do tema, porque é ela que define o que fica salvo. O MCP envia o array completo já mesclado.

## 5. Ferramentas próprias do site

Ficam em `inc/mcp-site/`, uma por arquivo, carregadas pelo `functions.php`:

```php
foreach ( glob( __DIR__ . '/inc/mcp-site/*.php' ) as $file ) {
	require_once $file;
}
```

```php
<?php
// inc/mcp-site/consultar-agenda.php
defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! class_exists( '\SiteMcp\Catalog' ) ) {
			return;
		}
		\SiteMcp\Catalog::define(
			'consultar-agenda',
			array(
				'label'        => 'Consultar agenda',
				'description'  => 'Lista os eventos da agenda entre duas datas.',
				'group'        => 'site',
				'readonly'     => true,
				'idempotent'   => true,
				'input_schema' => \SiteMcp\Util::schema(
					array(
						'inicio' => array( 'type' => 'string', 'description' => 'Data Y-m-d.' ),
						'fim'    => array( 'type' => 'string', 'description' => 'Data Y-m-d.' ),
					),
					array( 'inicio', 'fim' )
				),
				'permission'   => static function ( array $input ) {
					return current_user_can( 'edit_posts' );
				},
				'execute'      => static function ( $input ) {
					return array( 'eventos' => array() );
				},
			)
		);
	}
);
```

### `\SiteMcp\Catalog::define( string $short, array $spec ): void`

| Campo | Padrão | Descrição |
|---|---|---|
| `$short` | — | Nome curto: minúsculas, números e hífen (`consultar-agenda`). A ability vira `site-mcp/consultar-agenda`. |
| `label` | o nome | Título no painel e no cliente MCP. |
| `description` | o nome | O que a ferramenta faz. A IA decide o uso por este texto, então seja específico. |
| `group` | `site` | Grupo no painel. Para ferramentas do tema, use `site`. |
| `readonly` | `false` | `true` se só lê. |
| `destructive` | `false` | `true` se apaga ou sobrescreve sem volta. Começa **desligada** no painel. |
| `idempotent` | `false` | `true` se repetir a chamada não muda o resultado. |
| `default` | — | (1.3.0+, opcional) `false` faz a ferramenta começar desligada no painel até o admin ligar, sem marcá-la como destrutiva. |
| `input_schema` | objeto vazio | JSON Schema da entrada. Use `\SiteMcp\Util::schema( $properties, $required )`. |
| `output_schema` | `{type: object}` | JSON Schema da saída (opcional). |
| `permission` | — | **Obrigatório.** Callable que recebe `array $input` e devolve `bool` ou `WP_Error`. Sempre com uma capability real, nunca `__return_true`. |
| `execute` | — | **Obrigatório.** Callable que recebe `$input` e devolve um array ou `WP_Error`. |

Utilitários disponíveis:

- `\SiteMcp\Util::schema( array $properties, array $required = array() )` monta o schema de entrada.
- `\SiteMcp\Util::error( $code, $message, $status = 400 )` cria um `WP_Error` com status HTTP.
- `\SiteMcp\Util::int( $input, $key, $default, $min, $max )` e `\SiteMcp\Util::str( $input, $key, $default )` leem argumentos.

O plugin só registra a ability com o servidor ligado e a ferramenta ativa no painel. O `permission` é envolvido por essa mesma checagem, que funciona como segunda barreira.

**Regras:**

- Nenhuma escrita em usuários, papéis, plugins ou tema.
- Nada de exclusão sem pedido explícito do cliente, e quando houver, com `destructive => true`.
- Nenhuma credencial no código.
- Anotações `readonly`, `destructive` e `idempotent` corretas.

## 6. Abilities de outros plugins

| Filtro | Recebe | Uso |
|---|---|---|
| `site_mcp_abilities` | `string[]` | Nomes completos de abilities já registradas por plugins (`plugin-formularios/listar-envios`), que entram no grupo "Outras abilities". |
| `site_mcp_external_abilities` | `array<string, array{group, label?, description?, readonly?, destructive?, default?}>` | O mesmo, com grupo e rótulos. `default` (1.2.0+, opcional) é o estado inicial no painel antes de uma escolha salva; sem ele, só as que excluem dados começam desligadas. |

Todas respeitam os interruptores do painel.

## 7. Instruções e guias para a IA (1.3.0+)

O servidor leva para o assistente o contexto do site, em três camadas:

| Camada | Onde fica | Quem escreve |
|---|---|---|
| Instruções gerais: do que o site trata, o que a IA pode e o que não pode fazer | Painel (Configurações › Integração com IA (MCP) › aba Instruções) | O cliente ou a agência, no site em produção |
| O que é cada tipo de conteúdo e as regras de preenchimento | `description` do `register_post_type()` (tema) e, por cima, o painel | Tema (descrição) e painel (descrição substituta e regras) |
| Guias no formato de skill: nome, quando usar e o texto do assunto | Sistema (vêm com o plugin), tema ou plugin (arquivos `.md`) e painel | Plugin, tema e admin |

Como a IA recebe:

- As **instructions** do servidor, enviadas no `initialize`, levam um resumo de até 2.000 caracteres: a regra de chamar `ler-instrucoes` antes de criar ou alterar conteúdo, as instruções gerais, o índice dos guias e os tipos com descrição. O claude.ai e o Claude Code leem esse texto sozinhos.
- `ler-instrucoes` (com `post_type` opcional) devolve tudo, e `ler-guia` devolve o texto de um guia. É assim que clientes que ignoram as instructions recebem o mesmo contexto.
- `salvar-guia` cria ou atualiza guias do painel a pedido do usuário. Começa desligada, exige `manage_options` e recusa os slugs de guias de sistema, plugin ou tema.
- **Recursos** (1.4.0+): `site-mcp://instrucoes` e `site-mcp://guias/<slug>`, um por guia ativo, para a pessoa anexar à conversa.
- **Prompts** (1.4.0+): `novo-conteudo` (`tipo`), `revisar-conteudo` (`id`) e `guia` (`slug`). Os dois primeiros levam as instruções do tipo e o texto completo dos guias com aquele tipo em `tipos`; os guias do site todo entram só no índice.

Recursos e prompts não pedem nada do tema: usam a `description` dos CPTs e os guias já registrados. Seguem os interruptores das ferramentas que usam e aparecem só nos clientes que mostram essas opções. Por isso as ferramentas continuam sendo o caminho principal.

### 7.1 Guias do tema

Guias técnicos do projeto (como cadastrar um CPT, regras de uma seção, padrões de texto) ficam versionados com o tema em `inc/mcp-site/guias/<slug>.md`, carregados por um arquivo de integração como os demais. O glob de `*.php` do `functions.php` não carrega os `.md`.

```php
<?php
// inc/mcp-site/guias.php
defined( 'ABSPATH' ) || exit;

add_action(
	'site_mcp_define',
	static function () {
		if ( ! method_exists( '\SiteMcp\Guides', 'directory' ) ) {
			return; // Site MCP ausente ou anterior à 1.3.0.
		}
		\SiteMcp\Guides::directory( __DIR__ . '/guias' );
	}
);
```

```markdown
---
nome: Cadastro de serviços
descricao: Como cadastrar e editar serviços (CPT servico). Use antes de criar ou alterar um serviço.
tipos: servico
---
# Cadastro de serviços

- Título: o nome do serviço…
```

| Campo | Regra |
|---|---|
| Nome do arquivo | É o slug do guia: minúsculas, números e hífen, até 64 caracteres. |
| `descricao` | **Obrigatória.** Uma frase dizendo em que pedidos abrir o guia, até 300 caracteres. Vai para o resumo do servidor. |
| `nome` | Título. Padrão: o slug. |
| `tipos` | Opcional: tipos de conteúdo a que o guia se aplica, separados por vírgula. Sem ele, vale para o site todo. |
| Corpo | Markdown, até 20.000 caracteres. Não pode ficar vazio. |

Arquivo inválido é ignorado e aparece como `_doing_it_wrong`. Pastas registradas de dentro do tema têm origem `tema`, e as de fora, `plugin`. No mesmo slug, vence o painel, depois o tema, o plugin e o sistema: assim o cliente pode substituir um guia do tema sem mexer no código.

### 7.2 O que fica no tema e o que fica no painel

- **Tema:** a `description` de cada CPT e os guias técnicos, que mudam junto com o código.
- **Painel:** as instruções gerais (sobre o site, o que pode e o que não pode), as regras de preenchimento por tipo e os guias do negócio. Ficam no banco e continuam se o tema mudar.

A skill de desenvolvimento propõe o texto das instruções gerais no resumo da entrega, e o admin o cola no painel.

### 7.3 Segurança

- Só administradores escrevem instruções e guias. O texto é puro: nada nele é executado.
- Texto de posts, comentários ou campos nunca entra nas instruções.
- O prompt `revisar-conteudo` leva só o ID: a IA lê o texto do post pela ferramenta, como dado.
- Quem conecta com Editor ou superior lê as instruções: não coloque senhas nem dados pessoais nelas.

## 8. Referência

### Actions e filtros

| Hook | Tipo | Quando |
|---|---|---|
| `site_mcp_define` | action | Em `init`, prioridade 1. É o único lugar para chamar `Catalog::define()`, `Options::register()` e `Guides::directory()`. |
| `site_mcp_post_types` | filtro | Lista de tipos de conteúdo expostos. |
| `site_mcp_meta_keys` | filtro | Campos personalizados por tipo. |
| `site_mcp_abilities` | filtro | Abilities extras, só os nomes. |
| `site_mcp_external_abilities` | filtro | Abilities extras, com metadados. |

### Classes públicas

| Classe | Método | Desde |
|---|---|---|
| `\SiteMcp\Catalog` | `define()` | 1.0.0 |
| `\SiteMcp\Options` | `register()`, `is_registered()` | 1.1.0 |
| `\SiteMcp\Util` | `schema()`, `error()`, `int()`, `str()` | 1.0.0 |
| `\SiteMcp\Guides` | `directory()` | 1.3.0 |

### Endpoint REST

| Rota | Desde | O que faz |
|---|---|---|
| `PUT /wp-json/site-mcp/v1/upload/<token>` | 1.5.0 | Recebe o arquivo do endereço criado por `preparar-envio-midia`. Uso único, 10 minutos, sem cookie nem login. |

As demais classes e métodos são internos e podem mudar sem aviso.

### Removidos na 1.1.0 (contrato v1)

Os filtros `site_mcp_option_name`, `site_mcp_option_fields` e `site_mcp_option_sanitize` foram substituídos por `Options::register()`.

## 9. Checklist do tema

- [ ] Nenhum código do servidor MCP no tema, nem um `inc/servidor-mcp/` antigo.
- [ ] `functions.php` carrega `inc/mcp-site/*.php`.
- [ ] Com tela de Configurações globais:
  - `inc/mcp-site/configuracoes-globais.php` chama `Options::register()` com a mesma option do `register_setting()`;
  - a chamada inclui `fields` e `sanitize`;
  - o `register_setting()` fica em `init`.
- [ ] Cada ferramenta própria:
  - está protegida por `class_exists( '\SiteMcp\Catalog' )`, ou `method_exists` para APIs mais novas;
  - tem `permission` com uma capability real;
  - tem as anotações corretas.
- [ ] Os CPTs que a IA vai editar têm `public` ou `show_ui`, e seus campos personalizados estão em `register_post_meta( … 'show_in_rest' => true )`.
- [ ] Todo CPT tem `description` dizendo o que é e para que serve (1.3.0+).
- [ ] Guias técnicos em `inc/mcp-site/guias/*.md`, com `descricao` no frontmatter, carregados por `Guides::directory()` protegido por `method_exists` (1.3.0+).
- [ ] Nenhuma senha de aplicativo, token ou header `Basic` no repositório.

## 10. Sincronização com a skill

| Lado | Arquivo |
|---|---|
| Plugin (fonte) | `docs/integracao-tema.md`, mais o tema de exemplo em `e2e/tema/` |
| Skill (espelho) | `skills/desenvolvimento-sites-wordpress/references/servidor-mcp-tema.md` e os gates `foundation.mcp.*` em `scripts/wordpress_theme_workflow.py` |

Toda mudança na API pública desta página atualiza este documento. O número do **contrato** no topo diz o que o tema precisa fazer, não o que o plugin oferece.

Quando um tema que segue o contrato atual precisa mudar (remoção, renomeação, assinatura ou comportamento diferente, passo novo obrigatório):

1. Suba o número do contrato no topo, junto com a versão mínima do plugin, e registre o que saiu em "Removidos".
2. Atualize o `e2e/tema/` para usar a API nova.
3. Atualize o espelho na skill: o número do contrato, os exemplos e os gates que conferem o tema.

Quando a mudança só acrescenta algo opcional (método, hook, chave ou ferramenta nova), o número fica. Documente aqui com a versão em que entrou, por exemplo `default` (1.2.0+), e atualize a skill só se ela for usar o recurso novo.

O contrário também vale: se a skill precisar de algo novo do plugin, a mudança começa aqui.
