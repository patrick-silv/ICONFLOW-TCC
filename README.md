# IconFlow

O IconFlow é um sistema web que reúne o controle de estoque, o cadastro de clientes e o registro de vendas de pequenos negócios. Ao concluir uma venda, o sistema desconta do estoque as quantidades vendidas e registra a compra no histórico do cliente. Quando o saldo de um produto atinge o mínimo definido no cadastro ou fica abaixo dele, o painel indica a necessidade de reposição.

Patrick Oliveira da Silva desenvolveu o IconFlow como Trabalho de Conclusão de Curso em Engenharia de Software na UNIGRAN.

[Acessar o sistema](https://iconflow.top/login.php) · [Assistir à defesa do TCC](https://drive.google.com/file/d/1_e-SWJVFD__RdXEvYV5BYCcwvf6B92qz/view?usp=sharing) · [Baixar o TCC final em PDF](https://github.com/patrick-silv/ICONFLOW-TCC/raw/refs/heads/main/docs/IconFlow_TCC_II.pdf) · [Consultar a documentação de apoio](docs/DOCUMENTACAO_TCC.md)

![Tela de produtos do IconFlow com as colunas de estoque atual, estoque mínimo e preço unitário](docs/produtos-e-estoque.png)

## Como usar o IconFlow no seu computador

As instruções a seguir permitem executar o sistema no Windows com o XAMPP e o PHP 8.1 ou superior. Nessa instalação, os cadastros e as vendas ficam no banco de dados do seu computador.

### 1. Baixe o projeto

Com o Git instalado, abra o PowerShell na pasta em que deseja guardar o projeto. Execute os comandos abaixo, um por vez. O primeiro baixa os arquivos do GitHub. O segundo abre a pasta do projeto no terminal.

```powershell
git clone https://github.com/patrick-silv/ICONFLOW-TCC.git
cd ICONFLOW-TCC
```

Mantenha essa janela aberta para a etapa 3. Na pasta do projeto, `db` contém o arquivo que cria as tabelas do banco de dados e `estoque` contém a aplicação PHP.

<details>
<summary>Como baixar o projeto sem o Git</summary>

[Baixe o projeto em ZIP](https://github.com/patrick-silv/ICONFLOW-TCC/archive/refs/heads/main.zip). No Explorador de Arquivos, clique com o botão direito no arquivo e escolha **Extrair Tudo**. Abra a pasta extraída até encontrar as pastas `db` e `estoque` lado a lado. Nessa janela, digite `powershell` na barra de endereço e pressione **Enter** para abrir o terminal no local correto.

</details>

### 2. Crie o banco de dados

No painel do XAMPP, clique em **Start** nas linhas **Apache** e **MySQL**. Quando os dois serviços estiverem em execução, clique em **Admin** na linha do MySQL para abrir o phpMyAdmin no navegador.

1. Clique em **Novo**, no menu à esquerda, e crie um banco chamado `estoque`. Se esse nome já estiver em uso, crie um banco vazio com outro nome, como `estoque_tcc`.
2. Selecione o banco que acabou de criar e abra a aba **Importar**. Clique em **Escolher arquivo** e selecione `IconFlow_estrutura.sql`, que está na pasta `db` do projeto.
3. Clique em **Importar** no fim da página. Depois da confirmação, abra a aba **Estrutura** e confira se aparecem as seis tabelas: `clientes`, `itens_venda`, `movimentacoes`, `produtos`, `usuarios` e `vendas`.

<details>
<summary>Se você usou outro nome de banco ou configurou uma senha no MySQL</summary>

Por padrão, o IconFlow se conecta ao banco `estoque` em `127.0.0.1`, com o usuário `root` e senha vazia. Se você criou o banco com o nome `estoque_tcc`, execute o comando abaixo na mesma janela do PowerShell em que iniciará o sistema. Se escolheu outro nome, substitua `estoque_tcc` pelo nome utilizado.

```powershell
$env:ICONFLOW_DB_NAME = "estoque_tcc"
```

Para ajustar o usuário, a senha ou o endereço do servidor, consulte os [parâmetros de conexão](docs/DOCUMENTACAO_TCC.md#conexão-local).

</details>

### 3. Inicie o sistema e acesse sua conta local

Volte ao PowerShell aberto na pasta do projeto. O comando abaixo inicia o servidor PHP na porta 8000 e usa a pasta `estoque` para servir as páginas do IconFlow. O exemplo considera o XAMPP instalado em `C:\xampp`. Se a instalação estiver em outro local, ajuste o caminho de `php.exe`.

```powershell
& "C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t .\estoque
```

Quando o terminal indicar que o servidor iniciou, [abra o IconFlow no navegador](http://127.0.0.1:8000/login.php). No primeiro acesso, clique em **Cadastre-se**. Depois, entre com o e-mail e a senha que você cadastrou. Mantenha o PowerShell aberto enquanto usa o sistema. Para encerrar, pressione **Ctrl+C** no terminal.

Para observar o alerta de reposição, cadastre um produto com duas unidades e estoque mínimo de uma. Ao vender uma unidade, o saldo atinge o mínimo e o produto passa a aparecer no alerta. O [roteiro de demonstração](docs/DOCUMENTACAO_TCC.md#roteiro-de-demonstração) indica onde conferir a venda, a movimentação de estoque e o histórico do cliente.
