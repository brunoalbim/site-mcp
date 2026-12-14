---
nome: Mídia e menus
descricao: Como enviar imagens e arquivos para a biblioteca e como mexer nos menus do site. Use ao trocar imagens, anexar arquivos ou alterar a navegação.
---
# Mídia e menus

## Mídia

- Antes de enviar, procure na biblioteca com `listar-midia`: a imagem pode já existir.
- `enviar-midia-por-url` aceita só URL pública `https`. Sempre envie `title` e, em imagens, `alt` descritivo no idioma do site (o que a imagem mostra, sem "imagem de").
- Para usar como imagem destacada, envie o ID retornado em `featured_image_id` de `criar-conteudo` ou `atualizar-conteudo`.
- Use só imagens que o usuário forneceu ou autorizou. Não baixe imagens de outros sites sem a permissão dele.

## Menus

- Veja os menus, as localizações e os itens com `listar-menus` antes de mudar qualquer coisa.
- `salvar-item-menu` sem `item_id` cria um item; com `item_id`, altera. Prefira apontar para o conteúdo (`object` e `object_id`) em vez de URL fixa, para o link acompanhar mudanças de endereço.
- Não reorganize nem renomeie itens que o usuário não citou. Menus aparecem em todas as páginas.
- O MCP não exclui itens de menu: para tirar um item, oriente o usuário a fazer em Aparência › Menus.
