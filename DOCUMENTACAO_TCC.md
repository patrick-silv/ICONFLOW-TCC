# Documentação técnica do IconFlow

O IconFlow foi desenvolvido no TCC de Engenharia de Software para reunir, em uma aplicação web, o controle de estoque, o cadastro de clientes e o registro de vendas de pequenos negócios. O problema tratado é a inconsistência entre o estoque e o histórico comercial quando essas operações são registradas separadamente.

## Arquitetura

O navegador acessa páginas PHP que renderizam HTML e executam as regras de negócio. CSS e JavaScript compõem a interface. A aplicação usa `mysqli` para consultar o banco relacional. Os arquivos `includes/conexao.php` e `includes/proteger.php` centralizam, respectivamente, a conexão e a verificação de acesso às páginas internas.

```mermaid
flowchart LR
    navegador["Navegador"]
    php["Páginas PHP"]
    banco["Banco relacional"]
    navegador -->|"Requisição HTTP"| php
    php -->|"Resposta HTML"| navegador
    php -->|"SQL via mysqli"| banco
```

## Operações da aplicação

| Área | Operação principal | Regra |
|---|---|---|
| Conta | Cadastrar-se, entrar e sair | O login associa a sessão à conta autenticada. |
| Produtos | Cadastrar, editar, inativar e reativar | Cada produto tem SKU, saldo e estoque mínimo. |
| Clientes | Cadastrar, editar e consultar históricos | As vendas permanecem vinculadas ao cliente cadastrado. |
| Estoque | Registrar entrada, saída ou baixa por venda | A movimentação registra a alteração. Uma saída manual exige saldo suficiente. |
| Vendas | Montar o carrinho e finalizar a operação | A confirmação registra os itens, atualiza os saldos e cria as movimentações em uma transação. |
| Painel | Consultar indicadores e reposição | O alerta inclui produtos ativos com saldo igual ou inferior ao mínimo. |

As listagens de produtos, clientes, vendas e movimentações retornam até 50 registros por página. A exportação é processada separadamente das consultas paginadas. A inspeção do código confirmou a validação de tokens CSRF em fluxos de cadastro, edição de produtos e clientes, carrinho e finalização da venda.

## Banco de dados

O [script SQL](../db/IconFlow_estrutura.sql) define as tabelas `usuarios`, `clientes`, `produtos`, `vendas`, `itens_venda` e `movimentacoes`. Uma venda referencia um cliente. Seus itens referenciam a venda e o produto, e cada movimentação referencia o produto correspondente. A aplicação usa `usuario_id` para associar registros à conta. A unicidade de SKU no esquema é global.

## Finalização de uma venda

```mermaid
sequenceDiagram
    actor O as Operador
    participant P as Páginas PHP
    participant B as Banco relacional
    O->>P: Confirmar venda
    P->>B: Iniciar transação e conferir cliente e saldos
    alt Dados válidos e gravação concluída
        P->>B: Gravar venda e itens, baixar estoque e registrar movimentos
        P->>B: Confirmar transação
        P-->>O: Informar sucesso e esvaziar carrinho
    else Validação ou gravação falha durante a transação
        P->>B: Solicitar reversão
        P-->>O: Informar erro
    end
```

## Validação documentada

A verificação da versão publicada registrada no TCC abrangeu acesso à conta, painel, histórico de compras e inclusão e remoção de um item do carrinho. A análise do código identificou a paginação, os controles de formulário e as operações da transação de venda. O roteiro a seguir descreve a validação de ponta a ponta prevista para a defesa. Avaliação formal com operadores e medição de desempenho sob carga ficam para trabalhos futuros.

## Roteiro de demonstração

| Etapa | Ação | Resultado esperado |
|---|---|---|
| Cadastro inicial | Criar produto fictício com saldo 2 e mínimo 1 e cadastrar cliente de teste. | Produto ativo com duas unidades e cliente disponível para seleção. |
| Venda | Selecionar o cliente, adicionar uma unidade e finalizar. | Venda registrada e saldo reduzido a uma unidade. |
| Rastreabilidade | Abrir Vendas realizadas, Movimentações e o histórico do cliente. | O mesmo registro aparece nas três consultas. |
| Reposição | Abrir o painel e consultar os alertas. | O produto aparece com saldo igual ao mínimo. |
| Saldo insuficiente | Tentar colocar duas unidades no carrinho, com apenas uma disponível. | O sistema recusa a quantidade e o saldo permanece em uma unidade. |
