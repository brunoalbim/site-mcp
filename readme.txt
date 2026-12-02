=== Site MCP ===
Contributors: brunoalbim
Tags: mcp, ai, claude, oauth, abilities
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: mcp-adapter
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Servidor MCP com login OAuth 2.1 para conectar o site a assistentes de IA (claude.ai, ChatGPT, Codex, Claude Code).

== Description ==

Conecta o site a assistentes de IA pelo Model Context Protocol. Quem conecta entra com a própria conta do WordPress e aprova o acesso; o assistente usa as permissões desse usuário.

* Ferramentas de conteúdo para posts, páginas e qualquer CPT, sem exclusão.
* Mídia, menus e WooCommerce.
* Configurações globais e ferramentas próprias do site, ativadas pelo tema (docs/integracao-tema.md).
* Usuários, plugins e tema somente em leitura.
* Painel em Configurações › Integração com IA (MCP) para ligar cada ferramenta e tipo de conteúdo, controlar o login OAuth e revogar conexões.
* Login OAuth 2.1 próprio (CIMD, DCR, PKCE, rotação de refresh token).

Requer o plugin oficial MCP Adapter. Documentação completa: https://github.com/brunoalbim/site-mcp

== Installation ==

1. Instale e ative o plugin MCP Adapter.
2. Envie site-mcp.zip em Plugins › Adicionar novo › Enviar plugin e ative.
3. Em Configurações › Integração com IA (MCP), ligue o servidor.
4. No claude.ai: Configurações › Conectores › Adicionar conector personalizado com https://<site>/wp-json/site-mcp/mcp.

== Changelog ==

= 1.1.0 =
* Configurações globais: as ferramentas ler-configuracoes e atualizar-configuracoes só existem quando o tema chama \SiteMcp\Options::register() (em inc/mcp-site/configuracoes-globais.php). Saem os filtros site_mcp_option_name, site_mcp_option_fields e site_mcp_option_sanitize.
* A sanitização pode ser informada direto no register(), sem depender do register_setting() em init.
* Painel: aviso quando nenhum tema ativou as Configurações globais.
* Atualizações: "Verificar novamente" em Painel › Atualizações ignora o cache do release.
* Documentação do contrato de integração com temas em docs/integracao-tema.md.

= 1.0.0 =
* Primeira versão: servidor MCP, ferramentas, painel e OAuth 2.1, extraídos do módulo de tema da skill desenvolvimento-sites-wordpress.
