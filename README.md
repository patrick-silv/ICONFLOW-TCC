# IconFlow

**Desenvolvimento de um sistema web para gestão de estoque, clientes e vendas para pequenos negócios**  
Patrick Oliveira da Silva · Engenharia de Software · UNIGRAN

[Acessar o IconFlow na ValueHost](https://iconflow.top/login.php) · [Ler o TCC em PDF](docs/IconFlow_TCC_II.pdf) · [Baixar a versão em Word](docs/IconFlow_TCC_II.docx) · [Consultar a documentação técnica](docs/DOCUMENTACAO_TCC.md)

O IconFlow permite cadastrar clientes e produtos, registrar vendas e acompanhar o estoque. Ao finalizar uma venda, o sistema grava os itens vendidos, atualiza os saldos e registra as movimentações em uma única transação. O operador pode consultar a compra no histórico do cliente e identificar, no painel, os produtos que atingiram o estoque mínimo.

![Produtos e estoque no IconFlow, com indicadores, filtros e ações por produto](docs/produtos-e-estoque.png)

## Executar localmente

O projeto utiliza PHP 8.1 ou superior, com `mysqli` e `mysqlnd`, e um banco MariaDB ou MySQL com InnoDB e `utf8mb4`.

1. Baixe o repositório e abra a pasta do projeto.

   ```sh
   git clone https://github.com/patrick-silv/ICONFLOW-TCC.git
   cd ICONFLOW-TCC
   ```

2. Crie o banco `estoque` com a codificação `utf8mb4` e importe [o esquema SQL](db/IconFlow_estrutura.sql).
3. Ajuste a conexão conforme o seu ambiente. Os valores locais estão na [documentação técnica](docs/DOCUMENTACAO_TCC.md#conexão-local).
4. Na raiz do projeto, inicie o servidor.

   ```sh
   php -S 127.0.0.1:8000 -t estoque
   ```

5. Abra a [página de login](http://127.0.0.1:8000/login.php) e selecione **Cadastre-se** para criar a primeira conta.

## Demonstração para a banca

Cadastre um produto com duas unidades e estoque mínimo de uma unidade. Cadastre um cliente de teste e registre a venda de uma unidade para ele. Confira o saldo do produto, o histórico do cliente, a movimentação da venda e o alerta de reposição. Os [resultados esperados](docs/DOCUMENTACAO_TCC.md#roteiro-de-demonstração) permitem acompanhar cada etapa.

O [código da aplicação](estoque/), o [esquema do banco](db/) e a [documentação do projeto](docs/) estão organizados em pastas próprias.
