# IconFlow

Sistema web de gestão de estoque, clientes e vendas para pequenos negócios. Ao registrar uma venda, o IconFlow atualiza o saldo dos produtos e vincula a compra ao histórico do cliente. O painel indica quais produtos estão com saldo igual ou inferior ao mínimo definido no cadastro.

Trabalho de Conclusão de Curso de Patrick Oliveira da Silva, desenvolvido no curso de Engenharia de Software da UNIGRAN.

[Acessar o sistema](https://iconflow.top/login.php) · [Ler o TCC em PDF](docs/IconFlow_TCC_II.pdf) · [Versão em Word](docs/IconFlow_TCC_II.docx)

![Tela de produtos com saldos em estoque e filtros de consulta](docs/produtos-e-estoque.png)

## Execução local no Windows

O projeto utiliza PHP 8.1 ou superior com `mysqli` e `mysqlnd`, além de MySQL ou MariaDB com suporte a InnoDB e `utf8mb4`. O exemplo considera o XAMPP instalado em `C:\xampp`.

1. No PowerShell, clone o repositório e entre na pasta do projeto.

   ```powershell
   git clone https://github.com/patrick-silv/ICONFLOW-TCC.git
   cd ICONFLOW-TCC
   ```

   Também é possível [baixar o projeto em ZIP](https://github.com/patrick-silv/ICONFLOW-TCC/archive/refs/heads/main.zip), extrair os arquivos e abrir o PowerShell na pasta que contém este README.

2. Inicie **Apache** e **MySQL** no painel do XAMPP. No [phpMyAdmin](http://localhost/phpmyadmin/), crie o banco local.

   ```sql
   CREATE DATABASE estoque CHARACTER SET utf8mb4;
   ```

3. Selecione o banco e, na aba **Importar**, carregue [IconFlow_estrutura.sql](db/IconFlow_estrutura.sql). A configuração padrão usa o banco `estoque` em `127.0.0.1`, com usuário `root` e senha vazia. Se esse banco já contiver dados, crie outro e informe o nome em `$env:ICONFLOW_DB_NAME` no PowerShell. Os demais parâmetros estão na [documentação da conexão](docs/DOCUMENTACAO_TCC.md#conexão-local).

4. Na mesma janela do PowerShell, inicie o servidor PHP.

   ```powershell
   & "C:\xampp\php\php.exe" -S 127.0.0.1:8000 -t estoque
   ```

5. Abra o [IconFlow local](http://127.0.0.1:8000/login.php). No primeiro acesso, selecione **Cadastre-se** para criar uma conta. Para encerrar o servidor, pressione **Ctrl+C** no PowerShell.

## Documentação técnica

A [documentação técnica](docs/DOCUMENTACAO_TCC.md) descreve o registro das vendas, as relações entre as tabelas e o roteiro de demonstração do alerta de reposição.
