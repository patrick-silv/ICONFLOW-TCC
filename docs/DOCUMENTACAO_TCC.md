# Documentação técnica do IconFlow

## Registro de vendas e controle de estoque

Ao finalizar uma venda, o sistema confere se o cliente e os produtos estão ativos e se há estoque suficiente para cada item do carrinho. A venda, os itens, a baixa de estoque e as movimentações são gravados na mesma transação. Os registros do cliente e dos produtos ficam bloqueados durante essa operação. Se uma etapa falhar, o sistema solicita a reversão da transação.

![Etapas da finalização de uma venda](fluxo-da-venda.png)

No histórico do cliente, cada venda reúne os produtos adquiridos, as quantidades e os preços unitários registrados na compra. No histórico de estoque, cada movimentação identifica o produto. Quando a saída decorre de uma venda, o número da venda aparece na observação. Essas relações podem ser consultadas no [esquema do banco](../db/IconFlow_estrutura.sql) e no [código de vendas](../estoque/pages/vendas.php).

## Conexão local

A [configuração da conexão](../estoque/includes/conexao.php) lê as variáveis abaixo no ambiente do PHP.

| Variável | Valor padrão local |
|---|---|
| `ICONFLOW_DB_HOST` | `127.0.0.1` |
| `ICONFLOW_DB_USER` | `root` |
| `ICONFLOW_DB_PASSWORD` | Senha vazia |
| `ICONFLOW_DB_NAME` | `estoque` |

Ao servir a aplicação pelo Apache, defina `estoque/` como raiz pública. Os arquivos de documentação e o script SQL ficam fora dessa pasta.

## Verificação registrada no TCC

A seção 7.1 do [TCC](IconFlow_TCC_II.pdf) descreve as verificações realizadas. Na aplicação publicada, foram verificados o acesso à conta, a consulta ao painel e ao histórico do cliente, além da inclusão e remoção de um item do carrinho. A verificação da finalização da venda foi feita por leitura do código.

## Roteiro de demonstração

| Etapa | Ação | Resultado esperado |
|---|---|---|
| Preparação | Cadastrar um cliente de teste e um produto com saldo 2 e mínimo 1. | O cliente e o produto ficam disponíveis para a venda. |
| Venda | Selecionar o cliente, adicionar uma unidade do produto e finalizar a venda. | A venda é registrada e o saldo passa para 1. |
| Consulta | Abrir as vendas realizadas, o histórico do cliente e as movimentações do produto. | As consultas mostram, respectivamente, a venda, a compra do cliente e a baixa de uma unidade. |
| Reposição | Abrir o painel. | O alerta inclui o produto, pois seu saldo é igual ao mínimo. |
| Saldo insuficiente | Tentar adicionar duas unidades do mesmo produto a um novo carrinho. | O sistema recusa a quantidade solicitada. |
