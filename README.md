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
| Configurações globais (ativadas pelo tema) | `ler-configuracoes`, `atualizar-configuracoes` | `manage_options` |
| Mídia | `listar-midia`, `enviar-midia-por-url` e `preparar-envio-midia` (1.5.0+, começa desligada) | `upload_files` |
| Menus | leitura: `listar-menus`, `ler-menu`, `listar-versoes-menu`; gravação: `salvar-item-menu` e, desligadas no começo (1.5.0+), `criar-menu`, `renomear-menu`, `atribuir-localizacao-menu`, `reordenar-menu` | `edit_theme_options` |
| Menus: exclusão e restauração (1.5.0+, grupo próprio, começam desligadas) | `excluir-item-menu`, `excluir-menu`, `restaurar-menu` | `edit_theme_options` |
| WooCommerce | abilities nativas `woocommerce/*` (produtos e pedidos) | as do WooCommerce |
| Administração (somente leitura) | `listar-usuarios`, `listar-plugins`, `info-tema`, `info-site` e as abilities de leitura `core/*` | `list_users`, `activate_plugins`, `switch_themes`, `manage_options` |
| Instruções para a IA | `ler-instrucoes`, `ler-guia` e `salvar-guia` (começa desligada) | `edit_posts`; `manage_options` para salvar |

- **Qualquer tipo de conteúdo.** Posts, páginas e todo CPT público ou com tela no painel entram sem código extra, e cada tipo pode ser ligado ou desligado no painel. A exposição no MCP não depende de `show_in_rest`.
- **Campos personalizados.** São os campos registrados com `register_post_meta( …, array( 'show_in_rest' => true ) )`, mais os liberados pelo filtro `site_mcp_meta_keys`.
- **Conteúdo nunca é excluído.** Não existe ferramenta que exclua posts, páginas, termos ou mídia. Conteúdo novo é criado como rascunho por padrão, e publicar exige a capability de publicar.
- **Menus com versão.** As únicas exclusões são de itens e menus de navegação, num grupo próprio que começa desligado. Antes de toda alteração num menu, o plugin guarda uma cópia da estrutura (as últimas 10 por menu) e devolve o id dela; `restaurar-menu` aplica a cópia, inclusive de um menu já excluído. Com o WP Site Lang, as localizações por idioma (`primary___en`) aparecem e podem ser atribuídas com `idioma`.
- **Ferramentas que gravam, novas na 1.5.0, começam desligadas.** As de leitura começam ligadas.
- **Usuários, plugins e tema só em leitura.** Não existe ferramenta de escrita nessas áreas. Senhas e tokens nunca são devolvidos, e o e-mail dos usuários só aparece para quem tem `edit_users`.
- **WooCommerce.** As ferramentas que excluem dados começam desligadas.
- **Configurações globais só com o tema.** As duas ferramentas existem apenas quando o tema chama `\SiteMcp\Options::register()` com a option da tela de configurações dele. Sem isso, o painel mostra um aviso.

## Instruções e guias para a IA

Cada site leva para o assistente o próprio contexto, como uma skill do projeto:

- **Instruções gerais**, escritas no painel: do que o site trata, o que a IA pode e o que não pode fazer.
- **Tipos de conteúdo:** o que cada CPT é e para que serve (a `description` do `register_post_type()`, que o painel pode substituir) e as regras de preenchimento.
- **Guias** com nome, quando usar e o texto do assunto. Os de **sistema** vêm com o plugin (fluxo de conteúdo, mídia e menus, e, quando o recurso existe, Configurações globais, WooCommerce e WP Site Lang). Os do **tema** ficam em `inc/mcp-site/guias/*.md`. Os do **painel** são do projeto e continuam se o tema mudar. No mesmo slug, vence o painel, depois o tema e o sistema.

O resumo (até 2.000 caracteres) vai nas *instructions* do servidor, que o claude.ai e o Claude Code leem ao conectar. O conteúdo completo vem por `ler-instrucoes` e `ler-guia`, em qualquer cliente. `salvar-guia` deixa a IA registrar uma regra do projeto a pedido do usuário: começa desligada e só administradores a usam.

Desde a 1.4.0, quem usa o assistente também pode escolher o contexto por conta própria, nos clientes que mostram essas opções (no Claude Code, `@` e `/`):

- **Recursos** para anexar: `site-mcp://instrucoes` e `site-mcp://guias/<slug>`, um por guia ativo.
- **Prompts:** `novo-conteudo` (`tipo`), `revisar-conteudo` (`id`) e `guia` (`slug`).

Os dois seguem os interruptores das ferramentas correspondentes e pedem o MCP Adapter 0.5.0 ou superior. Detalhes na [seção 7 do contrato](docs/integracao-tema.md#7-instruções-e-guias-para-a-ia-130).

## Painel: Configurações › Integração com IA (MCP)

Uma aba por assunto, com os componentes nativos do WordPress:

- **Geral:** liga e desliga o servidor e mostra o status de WordPress, MCP Adapter, HTTPS, links permanentes, senhas de aplicativo, endpoint, servidor padrão do MCP Adapter e plugin AI oficial.
- **Instruções:** instruções gerais, descrição e regras por tipo de conteúdo e a prévia do que a IA recebe ao conectar.
- **Guias:** ligar, desligar, criar e editar guias, e os prompts e recursos disponíveis.
- **Ferramentas:** um interruptor por ferramenta, separadas por grupo, e por tipo de conteúdo. Uma ferramenta desligada sai do servidor e é recusada se for chamada diretamente.
- **Conexões:**
  - como conectar cada assistente;
  - conexões autorizadas, com revogação por conexão ou de todas de uma vez. Cada usuário também revoga as próprias conexões no perfil;
  - login OAuth: ligar ou desligar, e a lista de domínios de retorno permitidos. O padrão é `claude.ai`, `claude.com`, `chatgpt.com` e `chat.openai.com`; `localhost` é sempre aceito.
- **Registro** das alterações: mudanças de configuração e cada gravação feita pelas ferramentas do plugin (usuário, data, ferramenta e objeto; nas Configurações globais, o valor de antes e o de depois), nas últimas 500 entradas. Endereços de mídia entram só com o domínio, e campos secretos nunca aparecem.

Na aba Ferramentas, o grupo **Mídia e menus** também tem a configuração do envio por endereço temporário: tipos aceitos (lista fechada; padrão WebP, PNG, JPEG e MP3), tamanho máximo (padrão 20 MB) e envios por hora por usuário (padrão 30).

## Envio de mídia por endereço temporário (1.5.0+)

Para arquivos que a IA gera e que não têm endereço público, como capa e narração de um post, sem passar o arquivo em base64 pela conversa:

1. `preparar-envio-midia` (login do MCP e `upload_files`) recebe `file_name`, `mime`, `size_bytes` e, opcionais, `sha256`, `title`, `alt`, `caption` e `post_id`. Devolve `upload_url`, `expires_at` e o comando pronto:

   ```bash
   curl -X PUT --data-binary @capa.webp -H "Content-Type: image/webp" "https://<site>/wp-json/site-mcp/v1/upload/<token>"
   ```

2. `PUT /wp-json/site-mcp/v1/upload/<token>` recebe o arquivo cru e responde `201` com `{id, source_url, mime, size}`.

Proteções: token de 32 bytes aleatórios guardado só como hash, válido por 10 minutos e apagado no primeiro PUT (com sucesso ou erro); preso ao usuário e ao nome, tipo, tamanho e sha256 declarados; tipo conferido pelo conteúdo real (assinatura, `finfo` e `wp_check_filetype_and_ext`); SVG, HTML, PHP, ZIP e extensão dupla recusados; teto de tamanho e limite por hora; nome único do WordPress, sem substituir mídia; só HTTPS (ou ambiente `local`). O endpoint não usa cookie nem login: a autorização é o token. Com o servidor desligado ou a ferramenta desligada no painel, endereços pendentes param de valer.

## Convivência com o plugin AI oficial e o MCP Adapter

O plugin oficial **[AI](https://github.com/WordPress/ai)** (WordPress/ai) traz recursos de IA para dentro do painel e do editor (título, resumo, texto alternativo, imagens, AI Workspace), com chave de API de um provedor. Ele não substitui o Site MCP: não tem login OAuth, então o claude.ai web não conecta, e sua parte de MCP são experimentos sobre o **servidor padrão** do MCP Adapter. Os dois podem ficar ativos juntos.

- **Um único servidor MCP.** Enquanto o Site MCP está ativo, o servidor padrão do MCP Adapter (`/wp-json/mcp/mcp-adapter-default-server`) fica desligado. Ele só aceita senha de aplicativo, não passa pelos interruptores do painel e, com o experimento **Custom Abilities** do plugin AI, expõe abilities experimentais que excluem conteúdo, mídia e termos. Para religá-lo, use **Liberar servidor padrão do MCP Adapter** no painel.
- **As ferramentas do Site MCP nunca ficam públicas no servidor padrão**, mesmo que o experimento **MCP Access** tente expô-las.
- **Abilities novas do core entram desligadas.** O Site MCP inclui as abilities de leitura `core/*`. `core/get-site-info` e `core/get-environment-info` começam ligadas; as que surgirem depois (como `core/content-query`, `core/users-query` e `core/settings-get` do WordPress 7.2 ou do plugin AI) aparecem no painel desligadas até alguém ligar. `core-experimental/*` nunca entra sozinha.
- **Recomendação:** instale o plugin AI só se o cliente quiser os recursos de IA no editor, e não ligue MCP Access nem Custom Abilities. O painel mostra o plugin AI no Status e avisa quando esses experimentos estão ligados.

## OAuth 2.1

Implementa a [especificação de autorização do MCP](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization):

- **Descoberta:** o endpoint responde 401 com `WWW-Authenticate: Bearer resource_metadata="…/wp-json/site-mcp/oauth/protected-resource"`. Os metadados RFC 9728 e RFC 8414 também ficam em `/.well-known/` com sufixo e em rota REST.
- **Registro do cliente:** por CIMD (identidade publicada do Claude) e por DCR (RFC 7591).
- **Login e consentimento:** no `wp-login.php` do site, que mantém o 2FA e as proteções existentes.
- **Código e token:** PKCE S256 obrigatório; `resource` (RFC 8707) preso ao endpoint; access token de 1 hora e refresh de 30 dias com rotação e detecção de reuso.
- **Revogação:** RFC 7009.
- **Escopo do token:** só autentica em `/wp-json/site-mcp/mcp`.
- **Armazenamento:** tokens e segredos ficam apenas como hash sha256.

## Integração com temas

**Contrato completo: [docs/integracao-tema.md](docs/integracao-tema.md)** (contrato v2, Site MCP 1.1.0+). Ele é a fonte de verdade para temas e para a skill `desenvolvimento-sites-wordpress`, que mantém um espelho em `references/servidor-mcp-tema.md`.

Resumo:

- **O plugin entrega as ferramentas nativas.** Conteúdo de qualquer CPT pelo parâmetro `post_type`, termos, mídia, menus, WooCommerce e administração só leitura, sem código no tema.
- **O tema soma as ferramentas dele** em `inc/mcp-site/`, um arquivo por ferramenta, dentro do action `site_mcp_define`.
- **Configurações globais:** `inc/mcp-site/configuracoes-globais.php` chama `\SiteMcp\Options::register( 'meu_tema_options', array( 'fields' => …, 'sanitize' => … ) )`. As regras de segurança ficam no plugin.
- **Ferramentas próprias:** `\SiteMcp\Catalog::define( 'consultar-agenda', array( … ) )`, sempre protegidas por `class_exists( '\SiteMcp\Catalog' )`.
- **Instruções e guias (1.3.0+):** `description` em todo CPT e guias técnicos em `inc/mcp-site/guias/*.md`, carregados por `\SiteMcp\Guides::directory()`.

## Desenvolvimento

- Testes: `sh tests/run.sh` checa a sintaxe de todos os arquivos e roda todos os `tests/*_test.php` com todos os avisos ligados; reprova se um teste falhar ou imprimir `Deprecated`, `Warning` ou `Notice`. O CI roda em PHP 7.4 (piso do plugin), 8.2 (piso padrão dos temas) e 8.5 (PHP mais novo), e o ambiente `e2e/` usa PHP 8.5.
- **Release:** subir a `Version:` em `site-mcp.php` e enviar para a `main`. O workflow cria a tag `vX.Y.Z` e o release com `site-mcp.zip`.
- **Ambiente ponta a ponta:** `e2e/` tem um Docker Compose com WordPress, MariaDB, MCP Adapter, este plugin e um tema de teste com uma ferramenta própria, um CPT com descrição e um guia do tema. Roda no Coolify com o build pack Docker Compose, `docker_compose_location` `/e2e/docker-compose.yml`. Para rodar localmente:

```bash
docker compose --project-directory . -f e2e/docker-compose.yml up --build
```

## Licença

GPL-2.0-or-later. O texto está em [LICENSE](LICENSE), que também vai no ZIP do plugin.
