=== Site MCP ===
Contributors: brunoalbim
Tags: mcp, ai, claude, oauth, abilities
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: mcp-adapter
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Servidor MCP com login OAuth 2.1 para conectar o site a assistentes de IA (claude.ai, ChatGPT, Codex, Claude Code).

== Description ==

Conecta o site a assistentes de IA pelo Model Context Protocol. Quem conecta entra com a própria conta do WordPress e aprova o acesso; o assistente usa as permissões desse usuário.

* Ferramentas de conteúdo para posts, páginas e qualquer CPT, sem exclusão.
* Mídia, menus e WooCommerce.
* Configurações globais e ferramentas próprias do site, ativadas pelo tema (docs/integracao-tema.md).
* Usuários, plugins e tema somente em leitura.
* Instruções e guias para a IA: do que o site trata, o que pode e o que não pode, o que é cada tipo de conteúdo e guias no formato de skill (sistema, tema e painel).
* As instruções e os guias também como recursos para anexar à conversa e como prompts prontos, nos assistentes que mostram essas opções.
* Painel em Configurações › Integração com IA (MCP) para ligar cada ferramenta e tipo de conteúdo, controlar o login OAuth e revogar conexões.
* Login OAuth 2.1 próprio (CIMD, DCR, PKCE, rotação de refresh token).
* Convive com o plugin AI oficial: desliga o servidor padrão do MCP Adapter e mantém um único servidor MCP no site.

Requer o plugin oficial MCP Adapter. Documentação completa: https://github.com/brunoalbim/site-mcp

== Installation ==

1. Instale e ative o plugin MCP Adapter.
2. Envie site-mcp.zip em Plugins › Adicionar novo › Enviar plugin e ative.
3. Em Configurações › Integração com IA (MCP), ligue o servidor.
4. No claude.ai: Configurações › Conectores › Adicionar conector personalizado com https://<site>/wp-json/site-mcp/mcp.

== Changelog ==

= 1.4.1 =
* Arquivo LICENSE com o texto da GPL v2, a licença do plugin, no repositório e no ZIP. Nada muda no funcionamento.

= 1.4.0 =
* Recursos MCP: as instruções do site (site-mcp://instrucoes) e cada guia ativo (site-mcp://guias/<identificador>) podem ser anexados à conversa nos assistentes que mostram recursos.
* Prompts MCP: novo-conteudo (cria como rascunho, com as regras e os guias do tipo), revisar-conteudo (confere um conteúdo contra as regras, sem alterar) e guia (carrega um guia).
* Recursos e prompts seguem os interruptores das ferramentas que usam: com Ler guia desligada, os guias somem também daqui. Pedem o MCP Adapter 0.5.0 ou superior; em versões anteriores, o resto do plugin funciona como antes.
* Painel em abas nativas do WordPress: Geral, Instruções, Guias, Ferramentas, Conexões e Registro. As ferramentas ficam divididas por grupo, com quantas estão ligadas em cada um. Cada tela grava só a parte dela.

= 1.3.0 =
* Instruções para a IA: nova seção no painel com as instruções gerais do site (sobre o site, o que a IA pode e o que não pode fazer), a descrição e as regras de preenchimento de cada tipo de conteúdo e os guias.
* Guias no formato de skill: nome, quando usar e texto lido sob demanda. Vêm do sistema (fluxo de conteúdo, mídia e menus e, quando o recurso existe, Configurações globais, WooCommerce e WP Site Lang), do tema (\SiteMcp\Guides::directory(), arquivos .md em inc/mcp-site/guias/) e do painel (com revisões). No mesmo slug vence o painel, depois o tema e o sistema.
* As instructions do servidor (initialize) passam a levar o resumo das instruções e o índice dos guias, até 2.000 caracteres. O claude.ai e o Claude Code leem esse texto ao conectar.
* Ferramentas novas: ler-instrucoes e ler-guia (leitura) e salvar-guia (começa desligada; manage_options; não altera guias do sistema nem do tema).
* listar-tipos-de-conteudo devolve a description de cada tipo, as regras do painel e os guias que se aplicam.
* Catalog::define() aceita a chave opcional default: false faz a ferramenta começar desligada no painel.

= 1.2.0 =
* Convivência com o plugin AI oficial (WordPress/ai): o servidor padrão do MCP Adapter (/wp-json/mcp/mcp-adapter-default-server) fica desligado enquanto o Site MCP estiver ativo. É uma segunda porta, só com senha de aplicativo e sem os interruptores do painel, que com o experimento Custom Abilities expõe abilities que excluem conteúdo, mídia e termos. Pode ser liberado no painel.
* As abilities do Site MCP ficam sempre fora do servidor padrão, mesmo que o experimento MCP Access tente expô-las.
* Abilities de leitura core/* que surgirem (WordPress 7.2, plugin AI) entram no painel desligadas; core/get-site-info e core/get-environment-info continuam ligadas. core-experimental/* nunca entra sozinha.
* Painel: status do servidor padrão e do plugin AI oficial, com aviso quando MCP Access ou Custom Abilities estão ligados.
* site_mcp_external_abilities aceita a chave opcional default (estado inicial no painel).

= 1.1.0 =
* Configurações globais: as ferramentas ler-configuracoes e atualizar-configuracoes só existem quando o tema chama \SiteMcp\Options::register() (em inc/mcp-site/configuracoes-globais.php). Saem os filtros site_mcp_option_name, site_mcp_option_fields e site_mcp_option_sanitize.
* A sanitização pode ser informada direto no register(), sem depender do register_setting() em init.
* Painel: aviso quando nenhum tema ativou as Configurações globais.
* Atualizações: "Verificar novamente" em Painel › Atualizações ignora o cache do release.
* Documentação do contrato de integração com temas em docs/integracao-tema.md.

= 1.0.0 =
* Primeira versão: servidor MCP, ferramentas, painel e OAuth 2.1, extraídos do módulo de tema da skill desenvolvimento-sites-wordpress.
