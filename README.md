# IconFlow

**Desenvolvimento de um sistema web para gestão de estoque, clientes e vendas para pequenos negócios**  
Patrick Oliveira da Silva · Engenharia de Software · UNIGRAN

[Acessar o projeto publicado](https://iconflow.top/login.php) · [Ler o TCC em PDF](docs/IconFlow_TCC_II.pdf) · [Baixar a versão em Word](docs/IconFlow_TCC_II.docx) · [Consultar a documentação técnica](docs/DOCUMENTACAO_TCC.md)

O IconFlow permite cadastrar clientes e produtos, registrar vendas e acompanhar o estoque. Ao finalizar uma venda, o sistema grava os itens vendidos, atualiza os saldos e registra as movimentações em uma única transação. O operador pode consultar a compra no histórico do cliente e identificar, no painel, os produtos que atingiram o estoque mínimo.

![Produtos e estoque no IconFlow, com indicadores, filtros e ações por produto](docs/produtos-e-estoque.png)

## Como acessar o sistema pela internet

1. Clique em [Acessar o projeto publicado](https://iconflow.top/login.php) para abrir a tela de login.
2. No primeiro acesso, selecione **Cadastre-se**, preencha o formulário e confirme o cadastro. Se já tiver uma conta, use o e-mail e a senha cadastrados.
3. Entre no sistema. No painel, use o menu para acessar **Produtos**, **Clientes** e **Nova venda**. O roteiro de demonstração ao final desta página pode ser feito com registros fictícios.

Para ler o trabalho, abra o [TCC em PDF](docs/IconFlow_TCC_II.pdf). O acesso ao documento é público.

## Executar localmente

As instruções a seguir permitem executar uma cópia independente no Windows. Os cadastros criados nessa cópia ficam no banco local.

### 1. Preparar o ambiente

Tenha o Git instalado para usar o comando de clonagem. Para a aplicação, utilize PHP 8.1 ou superior com `mysqli` e `mysqlnd`, além de MariaDB ou MySQL com suporte a InnoDB e `utf8mb4`. Nos passos abaixo, o exemplo usa o XAMPP instalado em `C:\xampp`.

### 2. Baixar o projeto no Windows

No menu **Iniciar**, pesquise **PowerShell** e abra **Windows PowerShell**. Cole os comandos abaixo, pressionando **Enter** ao final de cada linha:

```powershell
git clone https://github.com/patrick-silv/ICONFLOW-TCC.git
cd ICONFLOW-TCC
```

A pasta `ICONFLOW-TCC` será criada no diretório em que o primeiro comando foi executado. Para vê-la no Explorador de Arquivos, digite `explorer .` depois do comando `cd`. Dentro dela estarão as pastas `estoque`, `db` e `docs`.

**Alternativa sem Git:** baixe o [projeto em ZIP](https://github.com/patrick-silv/ICONFLOW-TCC/archive/refs/heads/main.zip), clique em **Extrair Tudo** e abra a pasta que contém o README. Clique na barra de endereço do Explorador, digite `powershell` e pressione **Enter**. O terminal será aberto nessa pasta.

### 3. Criar o banco e importar as tabelas

1. Abra o painel de controle do XAMPP e inicie **Apache** e **MySQL**.
2. No navegador, abra [phpMyAdmin local](http://localhost/phpmyadmin/). Na aba **SQL**, execute:

   ```sql
   CREATE DATABASE estoque CHARACTER SET utf8mb4;
   ```

3. Selecione o banco **estoque** na coluna esquerda, abra **Importar** e escolha o arquivo `db\IconFlow_estrutura.sql` da pasta do projeto.
4. Confirme a importação. Confira se aparecem as seis tabelas: `usuarios`, `clientes`, `produtos`, `vendas`, `itens_venda` e `movimentacoes`.

O script prepara um banco vazio para a demonstração. Se já existir um banco chamado `estoque` com outros dados, crie um banco com outro nome, importe o script nele e configure esse nome no passo seguinte.

### 4. Conferir a conexão

A configuração local padrão usa o endereço `127.0.0.1`, o usuário `root`, senha vazia e o banco `estoque`. Se sua instalação usar esses valores, avance para o passo 5. Para valores diferentes, ajuste apenas as variáveis necessárias na mesma janela do PowerShell. Por exemplo, para usar outro banco:

```powershell
$env:ICONFLOW_DB_NAME = "estoque_tcc"
```

Os nomes das quatro variáveis estão na [tabela de configuração da conexão](docs/DOCUMENTACAO_TCC.md#conexão-local).

### 5. Iniciar o sistema e entrar

Na janela do PowerShell aberta na pasta do projeto, execute:

```powershell
& "C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t estoque
```

Se o PHP já estiver disponível no terminal, também é possível executar `php -S 127.0.0.1:8000 -t estoque`. Mantenha a janela aberta enquanto usa o sistema.

Abra [o IconFlow local](http://127.0.0.1:8000/login.php), selecione **Cadastre-se**, crie uma conta de teste e entre com ela. Para encerrar o servidor, volte ao PowerShell e pressione **Ctrl + C**.

## Demonstração para a banca

Cadastre um produto com duas unidades e estoque mínimo de uma unidade. Cadastre um cliente de teste e registre a venda de uma unidade para ele. Confira o saldo do produto, o histórico do cliente, a movimentação da venda e o alerta de reposição. Os [resultados esperados](docs/DOCUMENTACAO_TCC.md#roteiro-de-demonstração) permitem acompanhar cada etapa.

O [código da aplicação](estoque/), o [esquema do banco](db/) e a [documentação do projeto](docs/) estão organizados em pastas próprias.
