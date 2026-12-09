# AGENTS.md — Site MCP

Plugin WordPress com servidor MCP e OAuth 2.1. Leia o `README.md` para a visão geral e o `docs/integracao-tema.md` para o contrato com os temas.

## Regras

- **Contrato com temas.** Toda mudança de API pública muda o contrato: `Catalog::define`, `Options::register`, `Util`, os hooks `site_mcp_*` e os nomes das ferramentas. Nesse caso, no mesmo commit:
  1. atualize `docs/integracao-tema.md` e suba o número do contrato no topo;
  2. ajuste o tema de exemplo em `e2e/tema/`;
  3. avise que o espelho na skill (`brunoalbim/skills-build-websites-ai`, `skills/desenvolvimento-sites-wordpress/references/servidor-mcp-tema.md` e os gates `foundation.mcp.*`) precisa da mesma mudança.
- **Versão:** `Version:` em `site-mcp.php`, mais `Stable tag` e changelog em `readme.txt`. O push na `main` com versão nova cria o release `vX.Y.Z` com `site-mcp.zip`, e os sites atualizam pelo admin.
- **Semver:** mudança incompatível no contrato sobe pelo menos o minor enquanto estivermos na 1.x, com a remoção registrada no changelog.
- **Testes antes do push:** `php -l` em todos os arquivos e `php tests/oauth_util_test.php`, `php tests/oauth_flow_test.php`, `php tests/options_test.php` e `php tests/coexistencia_test.php`.
- **Segurança:**
  - um único servidor MCP no site: o servidor padrão do MCP Adapter fica desligado salvo escolha no painel, e as abilities do Site MCP nunca ficam públicas nele;
  - abilities de terceiros novas (`core/*` incluídas) entram no painel desligadas; `core-experimental/*` nunca entra sozinha;
  - nenhuma ferramenta de exclusão nem de escrita em usuários, plugins ou tema;
  - tokens só como hash;
  - nenhuma credencial no repositório.
