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
- **Testes antes do push:** `sh tests/run.sh` (sintaxe de todos os arquivos e todos os `tests/*_test.php`; reprova em falha ou em `Deprecated`, `Warning` ou `Notice`). Teste novo segue o nome `tests/<assunto>_test.php` e entra sozinho. O CI roda em PHP 7.4, 8.2 e 8.5; sem o PHP de uma delas na máquina, rode por Docker (`php:<versão>-cli`). Código e testes não usam recurso obsoleto na versão mais nova nem recurso que não exista no piso 7.4.
- **Painel:** componentes e classes nativos do WordPress (`nav-tab-wrapper` com `?tab=`, `subsubsub`, `form-table`, `widefat striped`, `notice`, `button`), sem JavaScript nem folha de estilo própria. Assunto novo entra na aba correspondente de `Panel::tabs()`, e cada formulário grava só o que está na tela.
- **Segurança:**
  - um único servidor MCP no site: o servidor padrão do MCP Adapter fica desligado salvo escolha no painel, e as abilities do Site MCP nunca ficam públicas nele;
  - recursos e prompts (`includes/contexto.php`) só leem, seguem os interruptores das ferramentas que usam e nunca levam texto de posts;
  - abilities de terceiros novas (`core/*` incluídas) entram no painel desligadas; `core-experimental/*` nunca entra sozinha;
  - nenhuma ferramenta que exclua conteúdo, termos ou mídia, nem de escrita em usuários, plugins ou tema. A exceção são os menus de navegação (1.5.0+): `excluir-item-menu`, `excluir-menu` e `restaurar-menu` ficam num grupo próprio, começam desligadas e guardam uma versão do menu antes de gravar;
  - ferramenta nova que grava começa desligada (`default => false`);
  - toda ferramenta do plugin que grava registra cada gravação com `Control::log_tool()` (usuário e data entram sozinhos; a mensagem diz a ferramenta e o objeto), sem segredo nem endereço completo de arquivo;
  - envio de arquivo só por `preparar-envio-midia`: token de uso único guardado como hash, tipos da lista fechada `Upload::TYPES` e conteúdo conferido;
  - tokens só como hash;
  - nenhuma credencial no repositório.
