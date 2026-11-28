<?php
include("../includes/proteger.php");
include("../includes/conexao.php");
$usuarioId = filter_var($_SESSION["usuario_id"] ?? null, FILTER_VALIDATE_INT, [
    "options" => ["min_range" => 1]
]);
if (!is_int($usuarioId)) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function inteiroPositivo($valor): ?int {
    if (!is_string($valor) && !is_int($valor)) {
        return null;
    }
    $numero = filter_var($valor, FILTER_VALIDATE_INT);
    return is_int($numero) && $numero > 0 && $numero <= 2147483647
        ? $numero
        : null;
}

function precoEmCentavos($valor): int {
    $texto = trim((string)$valor);
    if (preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $texto) !== 1) {
        throw new DomainException("O preço de um produto é inválido.");
    }
    $partes = explode(".", $texto, 2);
    $reais = (int)$partes[0];
    $centavos = (int)str_pad($partes[1] ?? "", 2, "0");
    return $reais * 100 + $centavos;
}

function calcularSubtotal(int $quantidade, int $precoCentavos): int {
    $limite = 9999999999; // Valor máximo com duas casas decimais.
    if ($quantidade <= 0 || $quantidade > 2147483647 ||
        ($precoCentavos > 0 && $quantidade > intdiv($limite, $precoCentavos))) {
        throw new DomainException("O valor do item excede o limite permitido.");
    }
    return $quantidade * $precoCentavos;
}

function mensagemVenda(string $texto, string $tipo): void {
    $_SESSION["mensagem_venda"] = $texto;
    $_SESSION["mensagem_venda_tipo"] = $tipo;
}

// Cada conta mantém apenas o seu próprio carrinho.
if ((int)($_SESSION["carrinho_usuario_id"] ?? 0) !== $usuarioId) {
    $_SESSION["carrinho"] = [];
    $_SESSION["carrinho_usuario_id"] = $usuarioId;
} elseif (!isset($_SESSION["carrinho"]) || !is_array($_SESSION["carrinho"])) {
    $_SESSION["carrinho"] = [];
}
if (empty($_SESSION["csrf_vendas"]) || !is_string($_SESSION["csrf_vendas"])) {
    $_SESSION["csrf_vendas"] = bin2hex(random_bytes(32));
}
$csrfVendas = $_SESSION["csrf_vendas"];
$mensagem = (string)($_SESSION["mensagem_venda"] ?? "");
$mensagemTipo = (string)($_SESSION["mensagem_venda_tipo"] ?? "");
unset($_SESSION["mensagem_venda"], $_SESSION["mensagem_venda_tipo"]);

// Todas as alterações ao carrinho e a finalização exigem um pedido válido.
$pedidoValido = true;
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $tokenEnviado = $_POST["csrf_token"] ?? null;
    if (!is_string($tokenEnviado) || !hash_equals($csrfVendas, $tokenEnviado)) {
        $pedidoValido = false;
        http_response_code(403);
        $mensagem = "Pedido inválido. Atualize a página e tente novamente.";
        $mensagemTipo = "erro";
    }
}

// Adiciona um produto, considerando também as unidades já existentes no carrinho.
if ($_SERVER["REQUEST_METHOD"] === "POST" && $pedidoValido && isset($_POST["adicionar_item"])) {
    $produtoId = inteiroPositivo($_POST["produto_id"] ?? null);
    $quantidade = inteiroPositivo($_POST["quantidade"] ?? null);
    if ($produtoId === null) {
        $mensagem = "Selecione um produto válido.";
        $mensagemTipo = "erro";
    } elseif ($quantidade === null) {
        $mensagem = "Informe uma quantidade inteira válida.";
        $mensagemTipo = "erro";
    } else {
        try {
            $stmtProduto = $conn->prepare("
                SELECT id, nome, sku, quantidade, preco, ativo
                FROM produtos
                WHERE id = ? AND usuario_id = ? AND ativo = 1
                LIMIT 1
            ");
            $stmtProduto->bind_param("ii", $produtoId, $usuarioId);
            $stmtProduto->execute();
            $produto = $stmtProduto->get_result()->fetch_assoc();
            $stmtProduto->close();
            if (!$produto) {
                throw new DomainException("Produto não encontrado ou inativo.");
            }
            $quantidadeNoCarrinho = 0;
            foreach ($_SESSION["carrinho"] as $item) {
                if ((int)($item["produto_id"] ?? 0) === $produtoId) {
                    $quantidadeItem = inteiroPositivo($item["quantidade"] ?? null);
                    if ($quantidadeItem === null || $quantidadeItem > 2147483647 - $quantidadeNoCarrinho) {
                        throw new DomainException("A quantidade no carrinho é inválida.");
                    }
                    $quantidadeNoCarrinho += $quantidadeItem;
                }
            }
            $estoqueDisponivel = (int)$produto["quantidade"];
            if ($quantidade > $estoqueDisponivel ||
                $quantidadeNoCarrinho > $estoqueDisponivel - $quantidade) {
                throw new DomainException("Estoque insuficiente para a quantidade total no carrinho.");
            }
            $precoCentavos = precoEmCentavos($produto["preco"]);
            $subtotalCentavos = calcularSubtotal($quantidade, $precoCentavos);
            $_SESSION["carrinho"][] = [
                "produto_id" => (int)$produto["id"],
                "nome" => $produto["nome"],
                "sku" => $produto["sku"],
                "quantidade" => $quantidade,
                "preco_unitario" => $precoCentavos / 100,
                "subtotal" => $subtotalCentavos / 100
            ];
            mensagemVenda("Produto adicionado ao carrinho.", "sucesso");
            header("Location: vendas.php");
            exit;
        } catch (DomainException $erro) {
            $mensagem = $erro->getMessage();
            $mensagemTipo = "erro";
        } catch (Throwable $erro) {
            error_log("IconFlow - adicionar produto à venda: " . $erro->getMessage());
            $mensagem = "Não foi possível adicionar o produto. Tente novamente.";
            $mensagemTipo = "erro";
        }
    }
}

// A remoção passa a ser feita por POST, sem alterar a estrutura do carrinho.
if ($_SERVER["REQUEST_METHOD"] === "POST" && $pedidoValido && isset($_POST["remover_item"])) {
    $indice = filter_var($_POST["indice"] ?? null, FILTER_VALIDATE_INT);
    if (is_int($indice) && $indice >= 0 && isset($_SESSION["carrinho"][$indice])) {
        unset($_SESSION["carrinho"][$indice]);
        $_SESSION["carrinho"] = array_values($_SESSION["carrinho"]);
        mensagemVenda("Produto removido do carrinho.", "sucesso");
    } else {
        mensagemVenda("Item do carrinho não encontrado.", "erro");
    }
    header("Location: vendas.php");
    exit;
}

// A venda só é concluída depois de validar e bloquear todo o estoque necessário.
if ($_SERVER["REQUEST_METHOD"] === "POST" && $pedidoValido && isset($_POST["finalizar_venda"])) {
    $clienteId = inteiroPositivo($_POST["cliente_id"] ?? null);
    if ($clienteId === null) {
        $mensagem = "Selecione um cliente válido.";
        $mensagemTipo = "erro";
    } elseif (count($_SESSION["carrinho"]) === 0) {
        $mensagem = "Adicione pelo menos um produto ao carrinho antes de finalizar.";
        $mensagemTipo = "erro";
    } else {
        $transacaoIniciada = false;
        try {
            $itensVenda = [];
            $quantidadesPorProduto = [];
            $totalCentavos = 0;
            foreach ($_SESSION["carrinho"] as $item) {
                $produtoId = inteiroPositivo($item["produto_id"] ?? null);
                $quantidade = inteiroPositivo($item["quantidade"] ?? null);
                if ($produtoId === null || $quantidade === null) {
                    throw new DomainException("O carrinho contém um produto inválido.");
                }
                $precoCentavos = precoEmCentavos($item["preco_unitario"] ?? null);
                $subtotalCentavos = calcularSubtotal($quantidade, $precoCentavos);
                if ($totalCentavos > 9999999999 - $subtotalCentavos) {
                    throw new DomainException("O total da venda excede o limite permitido.");
                }
                $totalCentavos += $subtotalCentavos;
                $quantidadeAnterior = $quantidadesPorProduto[$produtoId] ?? 0;
                if ($quantidade > 2147483647 - $quantidadeAnterior) {
                    throw new DomainException("A quantidade total de um produto é inválida.");
                }
                $quantidadesPorProduto[$produtoId] = $quantidadeAnterior + $quantidade;
                $itensVenda[] = [
                    "produto_id" => $produtoId,
                    "quantidade" => $quantidade,
                    "preco_unitario" => $precoCentavos / 100,
                    "subtotal" => $subtotalCentavos / 100
                ];
            }
            // A ordem fixa dos bloqueios reduz o risco de deadlocks.
            ksort($quantidadesPorProduto, SORT_NUMERIC);
            $conn->begin_transaction();
            $transacaoIniciada = true;
            $stmtCliente = $conn->prepare("
                SELECT id FROM clientes
                WHERE id = ? AND usuario_id = ? AND ativo = 1
                LIMIT 1 FOR UPDATE
            ");
            $stmtCliente->bind_param("ii", $clienteId, $usuarioId);
            $stmtCliente->execute();
            $clienteExiste = $stmtCliente->get_result()->fetch_assoc();
            $stmtCliente->close();
            if (!$clienteExiste) {
                throw new DomainException("Cliente não encontrado ou inativo.");
            }
            $stmtEstoque = $conn->prepare("
                SELECT quantidade, ativo FROM produtos
                WHERE id = ? AND usuario_id = ? FOR UPDATE
            ");
            foreach ($quantidadesPorProduto as $produtoId => $quantidadeNecessaria) {
                $stmtEstoque->bind_param("ii", $produtoId, $usuarioId);
                $stmtEstoque->execute();
                $produtoAtual = $stmtEstoque->get_result()->fetch_assoc();
                if (!$produtoAtual || (int)$produtoAtual["ativo"] !== 1) {
                    throw new DomainException("Um produto do carrinho não está disponível.");
                }
                if ((int)$produtoAtual["quantidade"] < $quantidadeNecessaria) {
                    throw new DomainException("Estoque insuficiente para um dos produtos do carrinho.");
                }
            }
            $stmtEstoque->close();
            $total = $totalCentavos / 100;
            $stmtVenda = $conn->prepare("
                INSERT INTO vendas (usuario_id, cliente_id, total) VALUES (?, ?, ?)
            ");
            $stmtVenda->bind_param("iid", $usuarioId, $clienteId, $total);
            $stmtVenda->execute();
            $vendaId = $conn->insert_id;
            $stmtVenda->close();
            $stmtItem = $conn->prepare("
                INSERT INTO itens_venda
                    (usuario_id, venda_id, produto_id, quantidade, preco_unitario, subtotal)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stmtBaixa = $conn->prepare("
                UPDATE produtos SET quantidade = quantidade - ?
                WHERE id = ? AND usuario_id = ? AND ativo = 1 AND quantidade >= ?
            ");
            $stmtMovimentacao = $conn->prepare("
                INSERT INTO movimentacoes (usuario_id, produto_id, tipo, quantidade, observacao)
                VALUES (?, ?, ?, ?, ?)
            ");
            $tipoMovimentacao = "VENDA";
            $observacao = "Venda " . $vendaId;
            foreach ($itensVenda as $item) {
                $produtoId = $item["produto_id"];
                $quantidade = $item["quantidade"];
                $precoUnitario = $item["preco_unitario"];
                $subtotal = $item["subtotal"];
                $stmtItem->bind_param("iiiidd", $usuarioId, $vendaId, $produtoId, $quantidade, $precoUnitario, $subtotal);
                $stmtItem->execute();
                $stmtBaixa->bind_param("iiii", $quantidade, $produtoId, $usuarioId, $quantidade);
                $stmtBaixa->execute();
                if ($stmtBaixa->affected_rows !== 1) {
                    throw new DomainException("Estoque insuficiente para concluir a venda.");
                }
                $stmtMovimentacao->bind_param("iisis", $usuarioId, $produtoId, $tipoMovimentacao, $quantidade, $observacao);
                $stmtMovimentacao->execute();
            }
            $stmtItem->close();
            $stmtBaixa->close();
            $stmtMovimentacao->close();
            $conn->commit();
            $transacaoIniciada = false;
            $_SESSION["carrinho"] = [];
            mensagemVenda("Venda finalizada com sucesso.", "sucesso");
            header("Location: vendas.php");
            exit;
        } catch (Throwable $erroVenda) {
            if ($transacaoIniciada) {
                try {
                    $conn->rollback();
                } catch (Throwable $erroRollback) {
                    error_log("IconFlow - falha no rollback da venda: " . $erroRollback->getMessage());
                }
            }
            if ($erroVenda instanceof DomainException) {
                $mensagem = $erroVenda->getMessage();
            } else {
                error_log("IconFlow - finalização de venda: " . $erroVenda->getMessage());
                $mensagem = "Não foi possível finalizar a venda. Tente novamente.";
            }
            $mensagemTipo = "erro";
        }
    }
}
$stmtClientes = $conn->prepare("
    SELECT id, nome, telefone
    FROM clientes
    WHERE usuario_id = ? AND ativo = 1
    ORDER BY nome ASC
");
$stmtClientes->bind_param("i", $usuarioId);
$stmtClientes->execute();
$clientes = $stmtClientes->get_result();
$stmtClientes->close();
$stmtProdutos = $conn->prepare("
    SELECT id, nome, sku, quantidade, preco
    FROM produtos
    WHERE usuario_id = ? AND ativo = 1
    ORDER BY nome ASC
");
$stmtProdutos->bind_param("i", $usuarioId);
$stmtProdutos->execute();
$produtos = $stmtProdutos->get_result();
$stmtProdutos->close();

// O total é recalculado a partir das quantidades e dos preços unitários.
$totalCarrinhoCentavos = 0;
$carrinhoValido = true;
foreach ($_SESSION["carrinho"] as $indice => $item) {
    try {
        $quantidade = inteiroPositivo($item["quantidade"] ?? null);
        if ($quantidade === null) {
            throw new DomainException("Quantidade inválida.");
        }
        $precoCentavos = precoEmCentavos($item["preco_unitario"] ?? null);
        $subtotalCentavos = calcularSubtotal($quantidade, $precoCentavos);
        if ($totalCarrinhoCentavos > 9999999999 - $subtotalCentavos) {
            throw new DomainException("Total inválido.");
        }
        $totalCarrinhoCentavos += $subtotalCentavos;
        $_SESSION["carrinho"][$indice]["subtotal"] = $subtotalCentavos / 100;
    } catch (DomainException $erro) {
        $carrinhoValido = false;
    }
}
if (!$carrinhoValido && $mensagem === "") {
    $mensagem = "O carrinho contém valores inválidos. Remova os itens e adicione-os novamente.";
    $mensagemTipo = "erro";
}
$totalCarrinho = $totalCarrinhoCentavos / 100;
$totalItensCarrinho = count($_SESSION["carrinho"]);

$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
preg_match('/^./u', trim($nomeUsuario), $letrasNome);
$primeiraLetra = $letrasNome[0] ?? "U";
$inicialUsuario = function_exists("mb_strtoupper")
    ? mb_strtoupper($primeiraLetra, "UTF-8")
    : strtr(strtoupper($primeiraLetra), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
        "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
    ]);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Registrar Venda | IconFlow</title>
<style>
:root {
    --fundo:#0f172a;
    --menu:#08111f;
    --superficie:#162033;
    --superficie-2:#111c2f;
    --campo:#0c1c31;
    --borda:#334155;
    --azul:#2563eb;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --texto:#cbd5e1;
    --texto-fraco:#94a3b8;
    --verde:#22c55e;
    --vermelho:#ef4444;
}

* {
    margin:0;
    padding:0;
    box-sizing:border-box;
}

html {
    color-scheme:dark;
    scrollbar-width:none;
    -ms-overflow-style:none;
}
html::-webkit-scrollbar,
body::-webkit-scrollbar {
    width:0;
    height:0;
    display:none;
}

body {
    min-height:100vh;
    overflow-y:auto;
    font-family:Arial, Helvetica, sans-serif;
    background:var(--fundo);
    color:var(--branco);
}

a {
    color:inherit;
    text-decoration:none;
}
button,
input,
select {
    font:inherit;
}

button {
    cursor:pointer;
}

svg {
    display:block;
}
/* =========================
   ESTRUTURA PRINCIPAL
========================= */
.layout {
    min-height:100vh;
    display:flex;
}

.sidebar {
    position:fixed;
    inset:0 auto 0 0;
    width:250px;
    height:100vh;
    padding:28px 18px;
    overflow-y:auto;
    scrollbar-width:none;
    background:var(--menu);
    border-right:1px solid var(--borda);
}

.sidebar::-webkit-scrollbar {
    display:none;
}

.marca {
    padding:3px 10px 30px;
}

.logo {
    width:190px;
    max-width:100%;
    height:auto;
    display:block;
}

.negocio {
    margin-bottom:32px;
    padding:17px 14px;
    border:1px solid var(--borda);
    border-radius:12px;
    background:var(--superficie);
}

.negocio strong {
    display:block;
    margin-bottom:6px;
    font-size:15px;
}

.negocio span {
    color:var(--texto-fraco);
    font-size:11px;
}
/* =========================
   MENU LATERAL
========================= */
.menu-titulo {
    margin:0 14px 12px;
    color:var(--texto-fraco);
    font-size:11px;
    font-weight:bold;
    letter-spacing:1.8px;
}

.menu {
    display:flex;
    flex-direction:column;
    gap:6px;
}

.menu a {
    min-height:52px;
    display:flex;
    align-items:center;
    gap:13px;
    padding:0 14px;
    border:1px solid transparent;
    border-radius:11px;
    color:#a9c8e3;
    font-size:15px;
    transition:.2s;
}
.menu a:hover,
.menu a.ativo {
    border-color:rgba(56,189,248,.25);
    background:rgba(56,189,248,.08);
    color:var(--azul-claro);
}

.menu a.ativo {
    border-left:3px solid var(--azul-claro);
}

.menu svg {
    width:20px;
    height:20px;
    flex:0 0 auto;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.acesso-rapido {
    margin-top:32px;
}

.sair {
    margin-top:30px;
}

.sair a:hover {
    border-color:rgba(239,68,68,.25);
    background:rgba(239,68,68,.08);
    color:#fca5a5;
}
/* =========================
   ÁREA PRINCIPAL
========================= */
.area {
    width:calc(100% - 250px);
    margin-left:250px;
}

.barra-superior {
    height:86px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 30px;
    border-bottom:1px solid var(--borda);
    background:rgba(17,28,47,.96);
}

.breadcrumb {
    display:flex;
    align-items:center;
    gap:13px;
    color:#7ea8d0;
    font-size:13px;
}

.breadcrumb strong {
    color:var(--branco);
    font-weight:normal;
}

.avatar {
    width:38px;
    height:38px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #345176;
    border-radius:50%;
    background:#20395a;
    font-size:13px;
}

.conteudo {
    width:100%;
    max-width:1400px;
    margin:auto;
    padding:36px 30px;
}
/* =========================
   CABEÇALHO
========================= */
.cabecalho {
    margin-bottom:28px;
}

.eyebrow {
    margin-bottom:12px;
    color:#76a6d7;
    font-size:11px;
    font-weight:bold;
    letter-spacing:2px;
}

.cabecalho-linha {
    display:flex;
    align-items:flex-end;
    justify-content:space-between;
    gap:20px;
}

.cabecalho h1 {
    margin-bottom:9px;
    font-size:35px;
}

.cabecalho p {
    color:var(--texto-fraco);
    line-height:1.6;
}
/* =========================
   BOTÕES
========================= */
.btn {
    min-height:46px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:0 16px;
    border:1px solid transparent;
    border-radius:9px;
    color:white;
    font-weight:bold;
    cursor:pointer;
    transition:.2s;
}

.btn:hover {
    transform:translateY(-1px);
    filter:brightness(1.06);
}

.btn svg {
    width:17px;
    height:17px;
    fill:none;
    stroke:currentColor;
    stroke-width:2;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.btn-principal {
    background:linear-gradient(135deg,var(--azul),var(--azul-claro));
}

.btn-secundario {
    border-color:#36516f;
    background:#16253b;
    color:#d5e7fa;
}

.btn-remover {
    min-height:35px;
    padding:0 11px;
    border-color:rgba(239,68,68,.25);
    background:rgba(239,68,68,.08);
    color:#fca5a5;
    font-size:11px;
}

.btn-remover:hover {
    background:rgba(239,68,68,.15);
}

.btn:disabled {
    opacity:.45;
    cursor:not-allowed;
    transform:none;
    filter:none;
}
/* =========================
   MENSAGENS
========================= */
.mensagem {
    margin-bottom:22px;
    padding:14px 16px;
    border:1px solid;
    border-radius:10px;
    font-size:13px;
    font-weight:bold;
}

.sucesso {
    border-color:rgba(34,197,94,.3);
    background:rgba(34,197,94,.1);
    color:#86efac;
}

.erro {
    border-color:rgba(239,68,68,.3);
    background:rgba(239,68,68,.1);
    color:#fca5a5;
}
/* =========================
   CARDS
========================= */
.card {
    margin-bottom:22px;
    border:1px solid var(--borda);
    border-radius:15px;
    background:var(--superficie);
    overflow:hidden;
}

.card-topo {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    padding:20px 22px;
    border-bottom:1px solid var(--borda);
}

.card-titulo {
    display:flex;
    align-items:center;
    gap:12px;
}

.card-icone {
    width:40px;
    height:40px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #365b7d;
    border-radius:10px;
    background:#1e3855;
    color:#8fc5f3;
}

.card-icone svg {
    width:19px;
    height:19px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.card-titulo h2 {
    margin-bottom:4px;
    font-size:17px;
}

.card-titulo p {
    color:var(--texto-fraco);
    font-size:11px;
}

.card-conteudo {
    padding:22px;
}
/* =========================
   FORMULÁRIO DE PRODUTO
========================= */
.grid-produto {
    display:grid;
    grid-template-columns:minmax(0,2fr) 250px auto;
    gap:13px;
    align-items:end;
}

.campo label {
    display:block;
    margin-bottom:8px;
    color:#abc8e3;
    font-size:11px;
    font-weight:bold;
}

.controle {
    width:100%;
    height:50px;
    padding:0 13px;
    border:1px solid #315475;
    border-radius:9px;
    outline:none;
    background:var(--campo);
    color:var(--branco);
}

.controle::placeholder {
    color:#64748b;
}

.controle:focus {
    border-color:var(--azul-claro);
    box-shadow:0 0 0 3px rgba(56,189,248,.08);
}

.produto-detalhes {
    display:none;
    grid-template-columns:repeat(3,1fr);
    gap:10px;
    margin-top:16px;
}

.produto-detalhes.ativo {
    display:grid;
}

.detalhe {
    padding:12px 14px;
    border:1px solid rgba(51,65,85,.85);
    border-radius:9px;
    background:rgba(12,28,49,.6);
}

.detalhe span {
    display:block;
    margin-bottom:5px;
    color:var(--texto-fraco);
    font-size:9px;
    letter-spacing:.6px;
    text-transform:uppercase;
}

.detalhe strong {
    color:#dce8f5;
    font-size:12px;
}
/* =========================
   CARRINHO
========================= */
.carrinho-contador {
    min-width:29px;
    height:29px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid rgba(56,189,248,.2);
    border-radius:999px;
    background:rgba(56,189,248,.07);
    color:var(--azul-claro);
    font-size:11px;
    font-weight:bold;
}

.table-wrap {
    overflow-x:auto;
    scrollbar-width:none;
    border:1px solid var(--borda);
    border-radius:10px;
}

.table-wrap::-webkit-scrollbar {
    display:none;
}

table {
    width:100%;
    min-width:820px;
    border-collapse:collapse;
}

thead th {
    padding:12px 14px;
    border-bottom:1px solid var(--borda);
    background:#0a1323;
    color:#9ebbd6;
    font-size:10px;
    text-align:left;
}

tbody td {
    padding:13px 14px;
    border-bottom:1px solid rgba(51,65,85,.7);
    color:#dce8f5;
    font-size:12px;
}

tbody tr:last-child td {
    border-bottom:none;
}

tbody tr:hover td {
    background:rgba(56,189,248,.025);
}

.produto-nome {
    color:var(--branco);
    font-weight:bold;
}

.sku {
    color:#84b7e2;
    font-family:monospace;
    font-size:11px;
}

.valor {
    white-space:nowrap;
}

.subtotal {
    color:#93c5fd;
    font-weight:bold;
}

.total-area {
    display:flex;
    align-items:center;
    justify-content:flex-end;
    gap:14px;
    margin-top:17px;
}

.total-area span {
    color:var(--texto-fraco);
    font-size:11px;
    letter-spacing:.5px;
}

.total-area strong {
    color:var(--azul-claro);
    font-size:24px;
}

.vazio {
    padding:45px 20px;
    border:1px dashed #334155;
    border-radius:10px;
    background:rgba(12,28,49,.35);
    text-align:center;
}

.vazio svg {
    width:31px;
    height:31px;
    margin:0 auto 12px;
    fill:none;
    stroke:#587796;
    stroke-width:1.5;
}

.vazio strong {
    display:block;
    margin-bottom:5px;
    color:#a9c8e3;
    font-size:13px;
}

.vazio span {
    color:var(--texto-fraco);
    font-size:11px;
}
/* =========================
   FINALIZAR VENDA
========================= */
.finalizar-grid {
    display:grid;
    grid-template-columns:minmax(0,1fr) auto;
    gap:13px;
    align-items:end;
}

.resumo-final {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    margin-top:18px;
    padding:15px 16px;
    border:1px solid rgba(56,189,248,.14);
    border-radius:10px;
    background:rgba(56,189,248,.035);
}

.resumo-final span {
    color:var(--texto-fraco);
    font-size:11px;
}

.resumo-final strong {
    color:var(--azul-claro);
    font-size:19px;
}

.rodape {
    margin-top:24px;
    color:#64748b;
    font-size:11px;
}
/* =========================
   RESPONSIVIDADE
========================= */
@media(max-width:1100px) {
    .grid-produto {
        grid-template-columns:1fr 200px;
    }
    .grid-produto .acao-adicionar {
        grid-column:1 / -1;
    }
    .grid-produto .acao-adicionar .btn {
        width:100%;
    }
}

@media(max-width:850px) {
    .layout {
        display:block;
    }
    .sidebar {
        position:static;
        width:100%;
        height:auto;
    }
    .area {
        width:100%;
        margin-left:0;
    }
    .menu {
        display:grid;
        grid-template-columns:repeat(2,1fr);
    }
}

@media(max-width:650px) {
    .conteudo {
        padding:25px 16px;
    }
    .cabecalho-linha {
        flex-direction:column;
        align-items:flex-start;
    }
    .grid-produto,
    .finalizar-grid,
    .produto-detalhes,
    .menu {
        grid-template-columns:1fr;
    }
    .grid-produto .acao-adicionar {
        grid-column:auto;
    }
    .finalizar-grid .btn,
    .grid-produto .btn {
        width:100%;
    }
    .resumo-final {
        align-items:flex-start;
        flex-direction:column;
    }
    .logo {
        width:160px;
    }
}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
    <div class="marca">
        <img
            src="../img/logo-iconflow.png"
            alt="IconFlow - Gestão Integrada"
            class="logo"
        >
    </div>
    <div class="negocio">
        <strong>Meu negócio</strong>
        <span>Estoque · Clientes · Vendas</span>
    </div>
    <div class="menu-titulo">PRINCIPAL</div>
    <nav class="menu">
        <a href="../index.php">
            <svg viewBox="0 0 24 24">
                <rect x="3" y="3" width="7" height="7" rx="1"/>
                <rect x="14" y="3" width="7" height="7" rx="1"/>
                <rect x="3" y="14" width="7" height="7" rx="1"/>
                <rect x="14" y="14" width="7" height="7" rx="1"/>
            </svg>
            Visão geral
        </a>
        <a href="produtos.php">
            <svg viewBox="0 0 24 24">
                <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                <path d="M3 8v8l9 5 9-5V8"/>
                <path d="M12 13v8"/>
            </svg>
            Produtos
        </a>
        <a href="clientes.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="7" r="4"/>
                <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                <path d="M17 11a4 4 0 0 1 5 4v6"/>
            </svg>
            Clientes
        </a>
        <a href="vendas.php" class="ativo">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="20" r="1"/>
                <circle cx="19" cy="20" r="1"/>
                <path d="M3 4h2l2.5 11h11l2-7H7"/>
            </svg>
            Nova venda
        </a>
        <a href="lista_vendas.php">
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                <path d="M9 8h6M9 12h6"/>
            </svg>
            Vendas realizadas
        </a>
        <a href="movimentacoes.php">
            <svg viewBox="0 0 24 24">
                <path d="M20 7H5"/>
                <path d="m16 3 4 4-4 4"/>
                <path d="M4 17h15"/>
                <path d="m8 13-4 4 4 4"/>
            </svg>
            Movimentações
        </a>
    </nav>
    <div class="acesso-rapido">
        <div class="menu-titulo">ACESSO RÁPIDO</div>
        <nav class="menu">
            <a href="cadastrar_produto.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo produto
            </a>
            <a href="cadastrar_cliente.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo cliente
            </a>
        </nav>
    </div>
    <div class="sair">
        <nav class="menu">
            <a href="../logout.php">
                <svg viewBox="0 0 24 24">
                    <path d="M10 17l5-5-5-5"/>
                    <path d="M15 12H3"/>
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
                </svg>
                Sair
            </a>
        </nav>
    </div>
</aside>
<div class="area">
<header class="barra-superior">
    <div class="breadcrumb">
        <span>Workspace</span>
        <span>/</span>
        <strong>Nova venda</strong>
    </div>
    <div
        class="avatar"
        title="<?php echo e($nomeUsuario); ?>"
    >
        <?php echo e($inicialUsuario); ?>
    </div>
</header>
<main class="conteudo">
<section class="cabecalho">
    <div class="eyebrow">GESTÃO DE VENDAS</div>
    <div class="cabecalho-linha">
        <div>
            <h1>Registrar venda</h1>
            <p>
                Adicione os produtos ao carrinho,
                selecione o cliente e conclua a venda.
            </p>
        </div>
        <a
            href="lista_vendas.php"
            class="btn btn-secundario"
        >
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                <path d="M9 8h6M9 12h6"/>
            </svg>
            Vendas realizadas
        </a>
    </div>
</section>
<?php if ($mensagem !== ""): ?>
    <div class="mensagem <?php echo e($mensagemTipo); ?>">
        <?php echo e($mensagem); ?>
    </div>
<?php endif; ?>
<section class="card">
    <div class="card-topo">
        <div class="card-titulo">
            <div class="card-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14"/>
                    <path d="M5 12h14"/>
                </svg>
            </div>
            <div>
                <h2>Adicionar produto</h2>
                <p>
                    Selecione um produto disponível e informe a quantidade.
                </p>
            </div>
        </div>
    </div>
    <div class="card-conteudo">
        <form
            method="POST"
            class="grid-produto"
        >
            <input type="hidden" name="csrf_token" value="<?php echo e($csrfVendas); ?>">
            <div class="campo">
                <label for="produto_id">Produto</label>
                <select
                    class="controle"
                    id="produto_id"
                    name="produto_id"
                    required
                >
                    <option value="">
                        Selecione um produto
                    </option>
                    <?php while ($produto = $produtos->fetch_assoc()): ?>
                        <option
                            value="<?php echo (int)$produto["id"]; ?>"
                            data-sku="<?php echo e($produto["sku"]); ?>"
                            data-estoque="<?php echo (int)$produto["quantidade"]; ?>"
                            data-preco="<?php echo e(number_format($produto["preco"], 2, ",", ".")); ?>"
                        >
                            <?php echo e($produto["nome"]); ?>
                            ·
                            <?php echo e($produto["sku"]); ?>
                            · Estoque:
                            <?php echo (int)$produto["quantidade"]; ?>
                            · R$
                            <?php echo number_format($produto["preco"], 2, ",", "."); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="campo">
                <label for="quantidade">Quantidade</label>
                <input
                    class="controle"
                    type="number"
                    id="quantidade"
                    name="quantidade"
                    min="1"
                    value="1"
                    required
                >
            </div>
            <div class="acao-adicionar">
                <button
                    class="btn btn-principal"
                    type="submit"
                    name="adicionar_item"
                >
                    <svg viewBox="0 0 24 24">
                        <path d="M12 5v14"/>
                        <path d="M5 12h14"/>
                    </svg>
                    Adicionar ao carrinho
                </button>
            </div>
        </form>
        <div
            class="produto-detalhes"
            id="produtoDetalhes"
        >
            <div class="detalhe">
                <span>SKU</span>
                <strong id="detalheSku">—</strong>
            </div>
            <div class="detalhe">
                <span>Estoque disponível</span>
                <strong id="detalheEstoque">—</strong>
            </div>
            <div class="detalhe">
                <span>Preço</span>
                <strong id="detalhePreco">—</strong>
            </div>
        </div>
    </div>
</section>
<section class="card">
    <div class="card-topo">
        <div class="card-titulo">
            <div class="card-icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="20" r="1"/>
                    <circle cx="19" cy="20" r="1"/>
                    <path d="M3 4h2l2.5 11h11l2-7H7"/>
                </svg>
            </div>
            <div>
                <h2>Carrinho</h2>
                <p>Produtos que serão incluídos nesta venda.</p>
            </div>
        </div>
        <div class="carrinho-contador">
            <?php echo $totalItensCarrinho; ?>
        </div>
    </div>
    <div class="card-conteudo">
        <?php if ($totalItensCarrinho > 0): ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Produto</th>
                            <th>SKU</th>
                            <th>Quantidade</th>
                            <th>Preço unitário</th>
                            <th>Subtotal</th>
                            <th>Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($_SESSION["carrinho"] as $indice => $item): ?>
                        <tr>
                            <td>
                                <span class="produto-nome">
                                    <?php echo e($item["nome"]); ?>
                                </span>
                            </td>
                            <td>
                                <span class="sku">
                                    <?php echo e($item["sku"]); ?>
                                </span>
                            </td>
                            <td>
                                <?php echo (int)$item["quantidade"]; ?>
                            </td>
                            <td class="valor">
                                R$ <?php echo number_format(
                                    $item["preco_unitario"],
                                    2,
                                    ",",
                                    "."
                                ); ?>
                            </td>
                            <td class="valor subtotal">
                                R$ <?php echo number_format(
                                    $item["subtotal"],
                                    2,
                                    ",",
                                    "."
                                ); ?>
                            </td>
                            <td>
                                <form method="POST" action="vendas.php">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfVendas); ?>">
                                    <input type="hidden" name="indice" value="<?php echo (int)$indice; ?>">
                                    <button type="submit" name="remover_item" class="btn btn-remover">Remover</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="total-area">
                <span>TOTAL DA VENDA</span>
                <strong>
                    R$ <?php echo number_format(
                        $totalCarrinho,
                        2,
                        ",",
                        "."
                    ); ?>
                </strong>
            </div>
        <?php else: ?>
            <div class="vazio">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="20" r="1"/>
                    <circle cx="19" cy="20" r="1"/>
                    <path d="M3 4h2l2.5 11h11l2-7H7"/>
                </svg>
                <strong>Carrinho vazio</strong>
                <span>
                    Selecione um produto acima para iniciar a venda.
                </span>
            </div>
        <?php endif; ?>
    </div>
</section>
<section class="card">
    <div class="card-topo">
        <div class="card-titulo">
            <div class="card-icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                </svg>
            </div>
            <div>
                <h2>Finalizar venda</h2>
                <p>Escolha o cliente responsável pela compra.</p>
            </div>
        </div>
    </div>
    <div class="card-conteudo">
        <form
            method="POST"
            class="finalizar-grid"
        >
            <input type="hidden" name="csrf_token" value="<?php echo e($csrfVendas); ?>">
            <div class="campo">
                <label for="cliente_id">Cliente</label>
                <select
                    class="controle"
                    id="cliente_id"
                    name="cliente_id"
                    required
                >
                    <option value="">
                        Selecione um cliente
                    </option>
                    <?php while ($cliente = $clientes->fetch_assoc()): ?>
                        <option
                            value="<?php echo (int)$cliente["id"]; ?>"
                        >
                            <?php echo e($cliente["nome"]); ?>
                            <?php if (trim((string)$cliente["telefone"]) !== ""): ?>
                                · <?php echo e($cliente["telefone"]); ?>
                            <?php endif; ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div>
                <button
                    class="btn btn-principal"
                    type="submit"
                    name="finalizar_venda"
                    <?php echo ($totalItensCarrinho === 0 || !$carrinhoValido) ? "disabled" : ""; ?>
                >
                    Finalizar venda
                </button>
            </div>
        </form>
        <div class="resumo-final">
            <span>
                <?php if ($totalItensCarrinho === 0): ?>
                    Adicione produtos ao carrinho para liberar a finalização da venda.
                <?php else: ?>
                    <?php echo $totalItensCarrinho; ?> item(ns) no carrinho
                <?php endif; ?>
            </span>
            <strong>
                R$ <?php echo number_format(
                    $totalCarrinho,
                    2,
                    ",",
                    "."
                ); ?>
            </strong>
        </div>
    </div>
</section>
<footer class="rodape">
    IconFlow · Registro e controle de vendas
</footer>
</main>
</div>
</div>
<script>
const produtoSelect = document.getElementById("produto_id");
const produtoDetalhes = document.getElementById("produtoDetalhes");
const detalheSku = document.getElementById("detalheSku");
const detalheEstoque = document.getElementById("detalheEstoque");
const detalhePreco = document.getElementById("detalhePreco");
function atualizarDetalhesProduto() {
    const opcao = produtoSelect.options[produtoSelect.selectedIndex];
    if (!opcao || !opcao.value) {
        produtoDetalhes.classList.remove("ativo");
        detalheSku.textContent = "—";
        detalheEstoque.textContent = "—";
        detalhePreco.textContent = "—";
        return;
    }
    detalheSku.textContent = opcao.dataset.sku || "—";
    detalheEstoque.textContent =
        (opcao.dataset.estoque || "0") +
        " unidades";
    detalhePreco.textContent =
        "R$ " +
        (opcao.dataset.preco || "0,00");
    produtoDetalhes.classList.add("ativo");
}
produtoSelect.addEventListener(
    "change",
    atualizarDetalhesProduto
);
atualizarDetalhesProduto();
</script>
</body>
</html>
