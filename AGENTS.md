# AGENTS.md — Site MCP

Plugin WordPress com servidor MCP e OAuth 2.1. Leia o `README.md` para a visão geral e o `docs/integracao-tema.md` para o contrato com os temas.

## Regras

- **Contrato com temas.** A API pública é `Catalog::define`, `Options::register`, `Util`, os hooks `site_mcp_*` e os nomes das ferramentas. Toda mudança nela atualiza `docs/integracao-tema.md` no mesmo commit. O número do contrato no topo diz o que o tema precisa fazer, não o que o plugin oferece:
  - **Sobe o número** quando um tema que segue o contrato atual precisa mudar: remoção ou renomeação de método, hook, parâmetro ou ferramenta, mudança de assinatura ou de comportamento esperado, ou um passo novo obrigatório. No mesmo commit:
    1. suba o número do contrato e a versão mínima do plugin no topo de `docs/integracao-tema.md`, registrando o que saiu em "Removidos";
    2. ajuste o tema de exemplo em `e2e/tema/`;
    3. avise que o espelho na skill (`brunoalbim/skills-build-websites-ai`, `skills/desenvolvimento-sites-wordpress/references/servidor-mcp-tema.md` e os gates `foundation.mcp.*`) precisa da mesma mudança.
  - **Mantém o número** quando a mudança só acrescenta algo opcional, sem quebrar nada nem exigir mudança do tema: método, hook, chave ou ferramenta nova. Documente no `docs/integracao-tema.md` com a versão em que entrou, por exemplo `default` (1.2.0+), e só avise a skill se ela for usar o recurso novo.
- **Versão:** `Version:` em `site-mcp.php`, mais `Stable tag` e changelog em `readme.txt`. O push na `main` com versão nova cria o release `vX.Y.Z` com `site-mcp.zip`, e os sites atualizam pelo admin.
- **Semver:** mudança incompatível no contrato sobe pelo menos o minor enquanto estivermos na 1.x, com a remoção registrada no changelog.
- **Testes antes do push:** `php -l` em todos os arquivos e `php tests/oauth_util_test.php`, `php tests/oauth_flow_test.php`, `php tests/options_test.php`, `php tests/coexistencia_test.php` e `php tests/instrucoes_test.php`.
- **Segurança:**
  - um único servidor MCP no site: o servidor padrão do MCP Adapter fica desligado salvo escolha no painel, e as abilities do Site MCP nunca ficam públicas nele;
  - abilities de terceiros novas (`core/*` incluídas) entram no painel desligadas; `core-experimental/*` nunca entra sozinha;
  - nenhuma ferramenta de exclusão nem de escrita em usuários, plugins ou tema;
  - tokens só como hash;
  - nenhuma credencial no repositório.
