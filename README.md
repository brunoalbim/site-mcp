# Site MCP

Plugin WordPress que conecta o site a assistentes de IA pelo **MCP** (Model Context Protocol), com **login OAuth 2.1 próprio**. O cliente principal é o **claude.ai** (web, desktop e celular). O mesmo servidor atende ChatGPT, Claude Code, Codex, Cursor, Gemini CLI e qualquer cliente MCP.

Quem conecta entra com a própria conta do WordPress e aprova o acesso. O assistente recebe um token com as permissões desse usuário, sem copiar senha nenhuma.

## Requisitos

- WordPress 6.9+ (Abilities API no core) e PHP 7.4+.
- Plugin oficial **[MCP Adapter](https://wordpress.org/plugins/mcp-adapter/)** ativo. Ele cuida do protocolo; o Site MCP registra as ferramentas, o servidor e o OAuth.
- HTTPS e links permanentes amigáveis. Para o claude.ai, o site precisa ser público na porta 443 e alcançável pela faixa de saída da Anthropic (`160.79.104.0/21`). WAF e proteção anti-bot não podem bloquear `/wp-json/site-mcp/*` nem o `wp-login.php`.

## Instalação

1. Instale e ative o **MCP Adapter**.
2. Baixe `site-mcp.zip` do [último release](https://github.com/brunoalbim/site-mcp/releases/latest) e envie em Plugins › Adicionar novo › Enviar plugin.
3. Em **Configurações › Integração com IA (MCP)**, clique em **Ligar servidor MCP**. O servidor vem desligado.

As atualizações chegam pelo fluxo normal do WordPress (Painel › Atualizações e atualizações automáticas). O plugin consulta os releases públicos deste repositório.

## Conectar

URL do servidor, igual para todos os clientes: `https://<site>/wp-json/site-mcp/mcp`.

| Cliente | Como conectar |
|---|---|
| **claude.ai** | Configurações › Conectores › Adicionar conector personalizado, com o nome e a URL acima. Deixe as configurações avançadas em branco e clique em **Conectar**; entre no WordPress e clique em **Permitir acesso**. Em Team e Enterprise, um proprietário adiciona o conector e cada pessoa faz o próprio login. |
| ChatGPT | Conectores (modo desenvolvedor), com a URL e autenticação OAuth. |
| Claude Code | `claude mcp add --transport http site-mcp <url>`; depois `/mcp` para fazer o login no navegador. |
| Codex (CLI e IDE) | `[mcp_servers.site-mcp]` com `url = "<url>"` em `~/.codex/config.toml`; depois `codex mcp login site-mcp`. |
| Sem OAuth | Usuário dedicado e uma senha de aplicativo por cliente: `Authorization: Basic <base64 de usuario:senha>`, ou a ponte `npx -y @automattic/mcp-wordpress-remote@latest` com `WP_API_URL`, `WP_API_USERNAME` e `WP_API_PASSWORD`. |

Quem conecta precisa editar conteúdo: Editor para conteúdo, Gerente de loja com WooCommerce, e Administrador só para as Configurações globais e as ferramentas de administração.

## Ferramentas

| Grupo | Ferramentas | Capability |
|---|---|---|
| Conteúdo | `listar-tipos-de-conteudo`, `listar-conteudo`, `ler-conteudo`, `criar-conteudo`, `atualizar-conteudo`, `listar-termos`, `criar-termo` | do próprio tipo e `edit_post` por ID |
| Configurações globais | `ler-configuracoes`, `atualizar-configuracoes` | `manage_options` |
| Mídia e menus | `listar-midia`, `enviar-midia-por-url`, `listar-menus`, `salvar-item-menu` | `upload_files`, `edit_theme_options` |
| WooCommerce | abilities nativas `woocommerce/*` (produtos e pedidos) | as do WooCommerce |
| Administração (somente leitura) | `listar-usuarios`, `listar-plugins`, `info-tema`, `info-site` e as abilities de leitura `core/*` | `list_users`, `activate_plugins`, `switch_themes`, `manage_options` |

- **Qualquer tipo de conteúdo.** Posts, páginas e todo CPT público ou com tela no painel entram sem código extra, e cada tipo pode ser ligado ou desligado no painel. A exposição no MCP não depende de `show_in_rest`.
- **Campos personalizados.** São os campos registrados com `register_post_meta( …, array( 'show_in_rest' => true ) )`, mais os liberados pelo filtro `site_mcp_meta_keys`.
- **Nada é excluído.** Não existe ferramenta de exclusão. Conteúdo novo é criado como rascunho por padrão, e publicar exige a capability de publicar.
- **Usuários, plugins e tema só em leitura.** Não existe ferramenta de escrita nessas áreas. Senhas e tokens nunca são devolvidos, e o e-mail dos usuários só aparece para quem tem `edit_users`.
- **WooCommerce.** As ferramentas que excluem dados começam desligadas.

## Painel: Configurações › Integração com IA (MCP)

- **Status:** WordPress, MCP Adapter, HTTPS, links permanentes, senhas de aplicativo e endpoint.
- **Ferramentas:** um interruptor por ferramenta e por tipo de conteúdo. Uma ferramenta desligada sai do servidor e é recusada se for chamada diretamente.
- **Login OAuth:** ligar ou desligar, e a lista de domínios de retorno permitidos. O padrão é `claude.ai`, `claude.com`, `chatgpt.com` e `chat.openai.com`; `localhost` é sempre aceito.
- **Conexões autorizadas:** com revogação por conexão ou de todas de uma vez. Cada usuário também revoga as próprias conexões no perfil.
- **Guias de conexão e registro das alterações.**

## OAuth 2.1

Implementa a [especificação de autorização do MCP](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization):

- **Descoberta:** o endpoint responde 401 com `WWW-Authenticate: Bearer resource_metadata="…/wp-json/site-mcp/oauth/protected-resource"`. Os metadados RFC 9728 e RFC 8414 também ficam em `/.well-known/` com sufixo e em rota REST.
- **Registro do cliente:** por CIMD (identidade publicada do Claude) e por DCR (RFC 7591).
- **Login e consentimento:** no `wp-login.php` do site, que mantém o 2FA e as proteções existentes.
- **Código e token:** PKCE S256 obrigatório; `resource` (RFC 8707) preso ao endpoint; access token de 1 hora e refresh de 30 dias com rotação e detecção de reuso.
- **Revogação:** RFC 7009.
- **Escopo do token:** só autentica em `/wp-json/site-mcp/mcp`.
- **Armazenamento:** tokens e segredos ficam apenas como hash sha256.

## Ferramentas do próprio site (temas e plugins)

Um tema ou plugin acrescenta ferramentas sem depender do Site MCP:

```php
add_action( 'site_mcp_define', static function () {
	if ( ! class_exists( '\SiteMcp\Catalog' ) ) {
		return;
	}
	\SiteMcp\Catalog::define( 'consultar-agenda', array(
		'label'        => 'Consultar agenda',
		'description'  => 'Lista os eventos entre duas datas.',
		'group'        => 'site',
		'readonly'     => true,
		'input_schema' => \SiteMcp\Util::schema(
			array( 'inicio' => array( 'type' => 'string' ), 'fim' => array( 'type' => 'string' ) ),
			array( 'inicio', 'fim' )
		),
		'permission'   => static function ( array $input ) { return current_user_can( 'edit_posts' ); },
		'execute'      => static function ( $input ) { return array( 'eventos' => array() ); },
	) );
} );
```

Use sempre uma capability real em `permission` e as anotações `readonly`, `destructive` e `idempotent` corretas. Ferramentas `destructive` começam desligadas no painel.

### Filtros

| Filtro | Uso |
|---|---|
| `site_mcp_option_name` | Nome da option das Configurações globais (array). |
| `site_mcp_option_fields` | Rótulos e tipos dos campos dessa option. |
| `site_mcp_option_sanitize` | Sanitização, quando o `register_setting()` não está registrado em `init`. Requisições REST não disparam `admin_init`. |
| `site_mcp_post_types` | Tipos de conteúdo disponíveis. |
| `site_mcp_meta_keys` | Campos personalizados expostos por tipo. |
| `site_mcp_abilities` | Nomes de abilities de plugins incluídas no servidor. |
| `site_mcp_external_abilities` | Abilities de terceiros, com grupo e rótulo. |

## Desenvolvimento

- Testes: `php tests/oauth_util_test.php` e `php tests/oauth_flow_test.php`. O CI roda em PHP 7.4 e 8.3.
- **Release:** subir a `Version:` em `site-mcp.php` e enviar para a `main`. O workflow cria a tag `vX.Y.Z` e o release com `site-mcp.zip`.
- **Ambiente ponta a ponta:** `e2e/` tem um Docker Compose com WordPress, MariaDB, MCP Adapter, este plugin e um tema de teste com uma ferramenta própria. Roda no Coolify com o build pack Docker Compose, `docker_compose_location` `/e2e/docker-compose.yml`. Para rodar localmente:

```bash
docker compose --project-directory . -f e2e/docker-compose.yml up --build
```

## Licença

GPL-2.0-or-later.
