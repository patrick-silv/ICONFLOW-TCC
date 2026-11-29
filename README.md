# IconFlow

Sistema web de gestão de estoque, clientes e vendas para pequenos negócios. Ao registrar uma venda, o IconFlow atualiza o saldo dos produtos e vincula a compra ao histórico do cliente. O painel indica quais produtos estão com saldo igual ou inferior ao mínimo definido no cadastro.

Trabalho de Conclusão de Curso de Patrick Oliveira da Silva, desenvolvido no curso de Engenharia de Software da UNIGRAN.

[Acessar o sistema](https://iconflow.top/login.php) · [Ler o TCC em PDF](docs/IconFlow_TCC_II.pdf) · [Versão em Word](docs/IconFlow_TCC_II.docx)

![Tela de produtos com saldos em estoque e filtros de consulta](docs/produtos-e-estoque.png)

## Como usar o IconFlow no seu computador

O passo a passo usa o XAMPP com PHP 8.1 ou superior no Windows. Nessa instalação, os clientes, os produtos e as vendas que você cadastrar ficam no seu computador.

### 1. Baixe o projeto

[Baixe o IconFlow em ZIP](https://github.com/patrick-silv/ICONFLOW-TCC/archive/refs/heads/main.zip). No Explorador de Arquivos, clique com o botão direito no ZIP e escolha **Extrair Tudo**. Abra a pasta extraída até encontrar as pastas `db` e `estoque`. Deixe essa janela aberta. A primeira pasta contém o arquivo que cria as tabelas do banco, e a segunda contém o sistema.

### 2. Prepare o banco de dados

Abra o painel do XAMPP e clique em **Start** ao lado de **Apache** e **MySQL**. Quando os dois estiverem em execução, clique em **Admin** na linha do MySQL. O navegador abrirá o phpMyAdmin, onde você vai preparar o banco que guardará os cadastros e as vendas.

Na aba **Bancos de dados**, crie um banco chamado `estoque`. Clique no nome dele na coluna esquerda e abra a aba **Importar**. Escolha o arquivo `IconFlow_estrutura.sql` da pasta `db` e confirme a importação no fim da página. Ao terminar, você verá seis tabelas no banco, entre elas `clientes`, `produtos` e `vendas`.

<details>
<summary>Já uso um banco chamado estoque ou configurei uma senha no MySQL</summary>

Se o banco já tiver dados de outro projeto, crie um banco com outro nome, por exemplo `estoque_tcc`, e importe o arquivo nele. Na janela do PowerShell que você abrirá na próxima etapa, execute `$env:ICONFLOW_DB_NAME = "estoque_tcc"` antes de iniciar o sistema. Se a sua instalação usa outro usuário ou uma senha, consulte os [parâmetros de conexão](docs/DOCUMENTACAO_TCC.md#conexão-local).

</details>

### 3. Abra o sistema

Volte à janela do Explorador onde aparecem as pastas `db` e `estoque`. Clique na barra de endereço, digite `powershell` e pressione **Enter**. Assim, o terminal já abre na pasta do projeto. Se o XAMPP estiver instalado em `C:\xampp`, copie o comando abaixo e pressione **Enter**. Se você o instalou em outra pasta, ajuste o caminho até `php.exe`.

```powershell
& "C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t estoque
```

Mantenha o terminal aberto e [acesse o IconFlow no navegador](http://127.0.0.1:8000/login.php). Na tela de login, clique em **Cadastre-se** para criar sua conta local. Quando terminar de usar o sistema, volte ao terminal e pressione **Ctrl+C**.

Para acompanhar um exemplo de venda e conferir quando o alerta de reposição aparece, siga o [roteiro de demonstração](docs/DOCUMENTACAO_TCC.md#roteiro-de-demonstração).
