# Documentação técnica do IconFlow

## Operação do sistema

| Módulo | Ações do operador |
|---|---|
| Produtos | Cadastrar e editar produtos, definir o estoque mínimo, inativar cadastros e reativá-los. |
| Clientes | Cadastrar e editar clientes, consultar compras anteriores e controlar quais cadastros estão disponíveis para novas vendas. |
| Estoque | Registrar entradas e saídas manuais e consultar baixas geradas pelas vendas. |
| Vendas | Selecionar um cliente, montar o carrinho, conferir quantidades e finalizar a compra. |
| Painel | Consultar indicadores comerciais e identificar produtos ativos cujo saldo atingiu ou ficou abaixo do mínimo. |

## Finalização da venda

![Fluxo da venda com validação, gravação e reversão em caso de falha](fluxo-da-venda.png)

O [módulo de vendas](../estoque/pages/vendas.php) inicia a transação e bloqueia os registros do cliente e dos produtos consultados. Confere se os cadastros estão ativos e se há saldo para as quantidades do carrinho. Depois de gravar a venda e seus itens, atualizar o estoque e registrar as movimentações, confirma a transação e esvazia o carrinho. Se ocorrer uma falha durante a transação, o módulo solicita a reversão e apresenta uma mensagem ao operador.

## Relações entre os registros

Uma venda pertence a um cliente. Cada item identifica a venda, o produto, a quantidade e o preço unitário aplicado. Cada movimentação referencia um produto. Na baixa por venda, o código registra o identificador da venda na observação do movimento. O [esquema SQL](../db/IconFlow_estrutura.sql) define as chaves estrangeiras. A aplicação usa o campo `usuario_id` para delimitar os registros de cada conta.

## Conexão local

A [configuração da conexão](../estoque/includes/conexao.php) lê as variáveis abaixo no ambiente do PHP.

| Variável | Valor padrão local |
|---|---|
| `ICONFLOW_DB_HOST` | `127.0.0.1` |
| `ICONFLOW_DB_USER` | `root` |
| `ICONFLOW_DB_PASSWORD` | Senha vazia |
| `ICONFLOW_DB_NAME` | `estoque` |

Com Apache ou XAMPP, defina `estoque/` como raiz pública. Os arquivos de documentação e o script SQL ficam fora dessa pasta.

## Verificação registrada no TCC

Na versão publicada, a verificação abrangeu o acesso à conta, a consulta ao painel e ao histórico de compras, além da inclusão e remoção de um item do carrinho. A finalização da venda foi examinada no código. A seção 7.1 do TCC também documenta a validação de tokens CSRF nos fluxos analisados e o limite de 50 registros por página nas listagens de produtos, clientes, vendas e movimentações. A avaliação formal com operadores e a medição do tempo de resposta sob carga ficaram como trabalhos futuros.

## Roteiro de demonstração

| Etapa | Ação | Resultado esperado |
|---|---|---|
| Preparação | Cadastrar um cliente de teste e um produto com saldo 2 e mínimo 1. | O cliente e o produto ficam disponíveis para a venda. |
| Venda | Selecionar o cliente, adicionar uma unidade do produto e finalizar a venda. | A venda é registrada e o saldo passa para 1. |
| Consulta | Abrir as vendas realizadas, o histórico do cliente e as movimentações do produto. | As consultas mostram, respectivamente, a venda, a compra do cliente e a baixa de uma unidade. |
| Reposição | Abrir o painel. | O alerta inclui o produto, pois seu saldo é igual ao mínimo. |
| Saldo insuficiente | Tentar adicionar duas unidades do mesmo produto a um novo carrinho. | O sistema recusa a quantidade solicitada. |
