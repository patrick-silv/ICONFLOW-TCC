# ICONFLOW: DESENVOLVIMENTO DE UM SISTEMA WEB PARA GESTÃO DE ESTOQUE, CLIENTES E VENDAS PARA PEQUENOS NEGÓCIOS

Trabalho de Conclusão de Curso de **Patrick Oliveira da Silva**, apresentado ao curso de Engenharia de Software do Centro Universitário da Grande Dourados (UNIGRAN).

O IconFlow é uma aplicação web desenvolvida em PHP e MariaDB para integrar o cadastro de clientes, o controle de estoque e o registro de vendas em pequenos negócios. Quando a venda e a saída de estoque são registradas separadamente, o histórico do cliente pode mostrar uma compra enquanto o produto continua disponível para venda. Para tratar esse problema, o IconFlow registra a venda e seus itens, atualiza o saldo dos produtos e grava as movimentações de estoque em uma única transação.

## Documentação do TCC

- [Ler o TCC em PDF](docs/IconFlow_TCC_II.pdf)
- [Baixar a versão editável em Word](docs/IconFlow_TCC_II.docx)
- [Consultar a documentação técnica e o roteiro de demonstração](docs/DOCUMENTACAO_TCC.md)

## Funcionalidades

| Módulo | O que o operador pode fazer |
|---|---|
| Produtos e estoque | Cadastrar e editar produtos, definir o estoque mínimo, consultar saldos e inativar ou reativar cadastros. |
| Clientes | Cadastrar e editar clientes, localizar registros e consultar o histórico de compras de cada cliente. |
| Vendas | Selecionar um cliente, adicionar produtos ao carrinho, conferir as quantidades e finalizar a venda com baixa de estoque. |
| Movimentações | Registrar entradas e saídas manuais e consultar as movimentações geradas pelas vendas. |
| Painel | Acompanhar indicadores comerciais e identificar produtos ativos com saldo igual ou inferior ao estoque mínimo. |

A tela de produtos reúne o saldo atual, o mínimo definido e as ações de movimentação e edição de cada item.

![Tela de produtos e estoque do IconFlow com indicadores, filtros, saldos e ações por produto](docs/produtos-e-estoque.png)

## Estrutura do repositório

| Caminho | Conteúdo |
|---|---|
| [`src/`](src/) | Código-fonte da aplicação PHP, páginas, estilos e imagens. |
| [`db/IconFlow_estrutura.sql`](db/IconFlow_estrutura.sql) | Script SQL de criação da estrutura do banco de dados. |
| [`docs/`](docs/) | TCC em PDF e Word, documentação técnica e imagem da aplicação. |

## Execução local

### 1. Verificar os pré-requisitos

- Git para clonar o repositório.
- PHP 8.1 ou superior com a extensão `mysqli` e suporte a `mysqlnd`.
- MariaDB ou MySQL com suporte a InnoDB e à codificação `utf8mb4`.

### 2. Clonar o repositório

```sh
git clone https://github.com/patrick-silv/ICONFLOW-TCC.git
cd ICONFLOW-TCC
```

### 3. Preparar o banco de dados

1. Abra o phpMyAdmin ou outro cliente SQL.
2. Crie um banco de dados chamado `estoque`, com codificação `utf8mb4`.
3. Selecione o banco `estoque` e importe o arquivo [`db/IconFlow_estrutura.sql`](db/IconFlow_estrutura.sql).

O script cria a estrutura das tabelas. A primeira conta de acesso é cadastrada pela interface da aplicação.

### 4. Configurar a conexão

A aplicação lê as variáveis de ambiente abaixo. Se a instalação local usar outro endereço, usuário, senha ou nome de banco, configure o valor correspondente no ambiente em que o PHP será executado.

| Variável | Finalidade | Valor padrão para execução local |
|---|---|---|
| `ICONFLOW_DB_HOST` | Endereço do servidor do banco | `127.0.0.1` |
| `ICONFLOW_DB_USER` | Usuário do banco | `root` |
| `ICONFLOW_DB_PASSWORD` | Senha do usuário do banco | Vazia |
| `ICONFLOW_DB_NAME` | Nome do banco | `estoque` |

### 5. Iniciar a aplicação

Na raiz do repositório, execute:

```sh
php -S 127.0.0.1:8000 -t src
```

Abra a [página de login local](http://127.0.0.1:8000/login.php), selecione **Cadastre-se** e crie uma conta de teste. Em seguida, entre com essa conta.

Para executar com Apache ou XAMPP, configure `src/` como raiz pública da aplicação e mantenha `db/` fora dessa raiz.

## Roteiro de demonstração

O roteiro permite acompanhar uma venda desde o cadastro do produto até a conferência do histórico do cliente e do alerta de reposição.

| Etapa | Ação | Resultado esperado |
|---|---|---|
| 1. Cadastrar o produto | Cadastre um produto fictício com SKU exclusivo, preço de venda, saldo inicial de **2 unidades** e estoque mínimo de **1 unidade**. | A listagem de produtos mostra saldo 2 e mínimo 1. |
| 2. Cadastrar o cliente | Crie um cliente de teste e selecione-o na tela **Nova venda**. | O cliente aparece vinculado à venda em preparação. |
| 3. Finalizar a venda | Adicione **1 unidade** do produto ao carrinho e confirme a venda. | A venda aparece em **Vendas realizadas** e o saldo do produto passa de 2 para 1. |
| 4. Conferir os registros | Consulte **Movimentações** e abra o histórico de compras do cliente. | A movimentação registra a saída de 1 unidade por venda, e a compra aparece no histórico do cliente. |
| 5. Verificar a reposição | Retorne ao painel **Visão geral**. | O produto aparece no alerta de estoque baixo porque o saldo atual é igual ao mínimo definido. |

O [roteiro técnico completo](docs/DOCUMENTACAO_TCC.md#roteiro-de-demonstração) também descreve a verificação do comportamento esperado quando a quantidade solicitada supera o saldo disponível.