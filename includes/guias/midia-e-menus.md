---
nome: Mídia e menus
descricao: Como pôr imagens, áudios e arquivos na biblioteca (inclusive os gerados pela IA, sem endereço público) e como criar, organizar e restaurar os menus do site. Use ao enviar ou trocar mídia, anexar arquivos ou alterar a navegação.
---
# Mídia e menus

Algumas ferramentas deste guia começam desligadas no painel. Se uma delas não aparecer na sua lista, diga ao usuário que um administrador pode ligá-la em Configurações › Integração com IA (MCP) › Ferramentas.

## Mídia

- Antes de enviar, procure na biblioteca com `listar-midia`: o arquivo pode já existir.
- Use só arquivos que o usuário forneceu, autorizou ou pediu para você gerar. Não baixe imagens de outros sites sem a permissão dele.
- Sempre envie `title` e, em imagens, `alt` descritivo no idioma do site (o que a imagem mostra, sem "imagem de").
- Para usar como imagem destacada, envie o ID da mídia em `featured_image_id` de `criar-conteudo` ou `atualizar-conteudo`. Áudios e outros arquivos vão no campo do post que pede a mídia (veja os campos em `listar-tipos-de-conteudo`).

### Arquivo gerado por você (capa, ilustração, narração)

Use `preparar-envio-midia`. Não mande o arquivo em base64 na conversa e não procure um endereço público para ele.

1. Calcule o tamanho exato em bytes e o sha256 do arquivo (ex.: `stat -c %s capa.webp` e `sha256sum capa.webp`).
2. Chame `preparar-envio-midia` com `file_name` (nome simples com uma única extensão, ex.: `capa-do-post.webp`), `mime`, `size_bytes`, `sha256` e, se fizer sentido, `title`, `alt`, `caption` e `post_id`.
3. Rode o `command` devolvido em até 10 minutos, trocando o nome pelo caminho do arquivo se ele estiver em outra pasta. É um `curl -X PUT` com o arquivo cru.
4. A resposta do envio traz `id`, `source_url`, `mime` e `size`. Use o `id` no conteúdo.

Regras do envio:

- O endereço aceita um único envio. Se der erro (tamanho, tipo, sha256 ou prazo), prepare outro; não repita o mesmo endereço.
- O arquivo precisa ter o nome, o tipo, o tamanho e o sha256 declarados, e o conteúdo é conferido: não renomeie um arquivo para outro tipo.
- Os tipos aceitos estão no `mime` da ferramenta (padrão: WebP, PNG, JPEG e MP3). SVG, HTML, PHP e ZIP nunca entram.
- Há um teto de tamanho e um limite de envios por hora, definidos no painel. A mensagem de erro diz o limite.
- O envio nunca substitui um arquivo da biblioteca: com o mesmo nome, entra outro arquivo.

### Arquivo que já tem endereço público

`enviar-midia-por-url` baixa de uma URL pública `https`. Prefira `preparar-envio-midia` para arquivos que você gerou.

## Menus

### Antes de mudar

- Veja as localizações, os menus e os itens com `listar-menus`, e um menu em árvore com `ler-menu` (por `menu_id` ou pela localização).
- Mude só o que o usuário pediu. Não reorganize, renomeie nem exclua itens que ele não citou: menus aparecem em todas as páginas.
- Toda alteração feita pelo MCP guarda antes uma versão do menu (as últimas 10) e devolve o `version_id`. Informe esse número ao usuário ao terminar.

### Ferramentas

- `criar-menu`: cria um menu vazio. O nome não pode repetir o de outro menu.
- `salvar-item-menu`: sem `item_id` cria um item; com `item_id`, altera só os campos enviados (título, destino, `parent`, `position`, `target`, `classes`, `descricao`, `attr_title`, `xfn`). Prefira apontar para o conteúdo (`object` e `object_id`, ex.: `page` e o ID da página, ou `category` e o ID do termo) em vez de URL fixa, para o link acompanhar mudanças de endereço. Não muda a ordem dos outros itens.
- `reordenar-menu`: para mover ou aninhar vários itens de uma vez. Leia o menu com `ler-menu` e envie todos os itens, cada um com `item_id`, `parent` (0 para a raiz) e `position` (a ordem entre os irmãos). Se a lista tiver item de outro menu, ciclo ou pai inexistente, nada muda.
- `renomear-menu`: troca o nome.
- `atribuir-localizacao-menu`: liga um menu a uma localização do tema (`menu_id` 0 deixa a localização vazia). A resposta traz `previous_menu_id`, para desfazer.
- `excluir-item-menu`: exclui um item. Se ele tiver subitens, pergunte ao usuário e envie `filhos`: `subir` (os subitens sobem um nível) ou `excluir` (sai o item com todos os subitens).
- `excluir-menu`: exclui um menu. Se ele estiver numa localização, a ferramenta recusa; troque o menu da localização antes ou, só com a confirmação do usuário, envie `force: true`.
- `listar-versoes-menu` e `restaurar-menu`: para desfazer, veja as versões e aplique uma. A restauração também guarda a versão atual antes e não mexe nas localizações. Um menu excluído volta como menu novo, com outro `menu_id`, e é religado só às localizações que estiverem vazias (`locations_assigned`; as ocupadas aparecem em `warnings`). Itens que tinham saído voltam com IDs novos, informados em `id_map`.

Confirme com o usuário antes de excluir item ou menu e antes de restaurar uma versão.

### Sites em mais de um idioma (WP Site Lang)

- Cada localização tem uma cópia por idioma, ex.: `primary` (idioma principal) e `primary___en`. `listar-menus` mostra o `idioma` de cada localização.
- Para ligar o menu de um idioma, use `atribuir-localizacao-menu` com `location` e `idioma` (ex.: `primary` e `en`). Sem menu próprio, o idioma usa o menu principal, com os links trocados pelas traduções.
- Um menu em outro idioma é um menu à parte: crie com `criar-menu` (ex.: "Principal (English)") e aponte os itens para as páginas traduzidas.

Os nomes de ferramenta deste guia são curtos: no cliente MCP aparecem com o prefixo `site-mcp-` (ex.: `site-mcp-ler-menu`).
