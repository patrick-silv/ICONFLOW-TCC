<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = filter_var(
    $_SESSION["usuario_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if (!is_int($usuarioId)) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function moeda($valor): string {
    return "R$ " . number_format((float)$valor, 2, ",", ".");
}

function formatarData(?string $valor, string $formato = "d/m/Y H:i"): string {
    if (!$valor) {
        return "Nenhuma";
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);
    return $data ? $data->format($formato) : "Data indisponível";
}

$cliente_id = filter_var($_GET["id"] ?? null, FILTER_VALIDATE_INT);

if (!is_int($cliente_id) || $cliente_id <= 0) {
    header("Location: clientes.php");
    exit;
}

$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = (is_int($paginaInformada) && $paginaInformada > 0) ? $paginaInformada : 1;
$totalPaginas = 1;
$deslocamento = 0;

$resumo = [
    "total_compras" => 0,
    "total_gasto" => 0,
    "ultima_compra" => null
];

$vendas = [];

try {
    // Consulta o cliente antes de apresentar o histórico.
    $stmtCliente = $conn->prepare("
        SELECT id, nome, telefone, email, idade, genero
        FROM clientes
        WHERE id = ? AND usuario_id = ?
        LIMIT 1
    ");

    $stmtCliente->bind_param("ii", $cliente_id, $usuarioId);
    $stmtCliente->execute();
    $cliente = $stmtCliente->get_result()->fetch_assoc();
    $stmtCliente->close();

    if (!$cliente) {
        header("Location: clientes.php");
        exit;
    }

    // Os indicadores abrangem todas as compras do cliente.
    $stmtResumo = $conn->prepare("
        SELECT
            COUNT(*) AS total_compras,
            COALESCE(SUM(total), 0) AS total_gasto,
            MAX(data_venda) AS ultima_compra
        FROM vendas
        WHERE cliente_id = ? AND usuario_id = ?
    ");

    $stmtResumo->bind_param("ii", $cliente_id, $usuarioId);
    $stmtResumo->execute();
    $resumo = $stmtResumo->get_result()->fetch_assoc() ?: $resumo;
    $stmtResumo->close();

    $totalCompras = (int)$resumo["total_compras"];
    $totalPaginas = 1 + intdiv(max(0, $totalCompras - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    // Obtém as vendas da página e os respetivos itens numa só consulta.
    $stmtVendas = $conn->prepare("
        SELECT
            v.id,
            v.data_venda,
            v.total,
            iv.id AS item_id,
            iv.quantidade,
            iv.preco_unitario,
            iv.subtotal,
            p.nome AS produto_nome
        FROM (
            SELECT id, data_venda, total
            FROM vendas
            WHERE cliente_id = ? AND usuario_id = ?
            ORDER BY data_venda DESC, id DESC
            LIMIT ? OFFSET ?
        ) AS v
        LEFT JOIN itens_venda iv ON iv.venda_id = v.id AND iv.usuario_id = ?
        LEFT JOIN produtos p ON p.id = iv.produto_id AND p.usuario_id = ?
        ORDER BY v.data_venda DESC, v.id DESC, iv.id ASC
    ");

    $stmtVendas->bind_param(
        "iiiiii", $cliente_id, $usuarioId, $porPagina, $deslocamento, $usuarioId, $usuarioId
    );
    $stmtVendas->execute();
    $resultado = $stmtVendas->get_result();

    while ($registo = $resultado->fetch_assoc()) {
        $vendaId = (int)$registo["id"];

        if (!isset($vendas[$vendaId])) {
            $vendas[$vendaId] = [
                "id" => $vendaId,
                "data_venda" => $registo["data_venda"],
                "total" => $registo["total"],
                "itens" => []
            ];
        }

        if ($registo["item_id"] !== null) {
            $vendas[$vendaId]["itens"][] = [
                "nome" => $registo["produto_nome"] ?? "Produto indisponível",
                "quantidade" => $registo["quantidade"],
                "preco_unitario" => $registo["preco_unitario"],
                "subtotal" => $registo["subtotal"]
            ];
        }
    }

    $resultado->free();
    $stmtVendas->close();

} catch (Throwable $erro) {
    error_log("IconFlow - histórico do cliente: " . $erro->getMessage());
    http_response_code(500);
    exit("Não foi possível carregar o histórico do cliente. Tente novamente mais tarde.");
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Histórico do Cliente | IconFlow</title>

<style>
body {
    font-family: Arial;
    background: #0f172a;
    margin: 0;
    padding: 20px;
    color: white;
}

.container {
    max-width: 1200px;
    margin: auto;
}

.topo {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
    flex-wrap: wrap;
    gap: 10px;
}

.btn {
    padding: 10px 14px;
    color: white;
    text-decoration: none;
    border-radius: 6px;
    font-weight: bold;
    display: inline-block;
}

.btn-voltar {
    background: #2563eb;
}

.btn-sair {
    background: #dc2626;
    margin-left: 10px;
}

.card {
    background: #1e293b;
    border-radius: 14px;
    padding: 20px;
    margin-bottom: 20px;
}

.cliente-header {
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 20px;
}

.cliente-info p {
    margin: 6px 0;
}

.cliente-id {
    color: #38bdf8;
    font-weight: bold;
}

.cards-resumo {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 20px;
    margin-bottom: 20px;
}

.resumo {
    color: white;
    border-radius: 14px;
    padding: 20px;
}

.azul {
    background: linear-gradient(135deg, #2563eb, #38bdf8);
}

.verde {
    background: linear-gradient(135deg, #15803d, #22c55e);
}

.roxo {
    background: linear-gradient(135deg, #6d28d9, #8b5cf6);
}

.resumo p {
    font-size: 28px;
    font-weight: bold;
    margin: 5px 0 0;
}

.venda-box {
    border: 1px solid #334155;
    border-radius: 12px;
    padding: 18px;
    margin-top: 18px;
    background: #020617;
}

.tabela-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 580px;
    border-collapse: collapse;
    margin-top: 10px;
}

th, td {
    border: 1px solid #334155;
    padding: 10px;
    text-align: left;
}

th {
    background: #020617;
}

.sem-compras {
    text-align: center;
    padding: 50px 20px;
    color: #94a3b8;
}

.paginacao {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 22px;
    color: #94a3b8;
    font-size: 13px;
}

.paginacao a {
    color: white;
    background: #2563eb;
    padding: 10px 14px;
    border-radius: 6px;
    text-decoration: none;
}

.btn:focus-visible,
.paginacao a:focus-visible {
    outline: 2px solid #38bdf8;
    outline-offset: 3px;
}
</style>

</head>
<body>

<div class="container">

<div class="topo">
    <h1>Histórico do Cliente</h1>

    <div>
        <a class="btn btn-voltar" href="clientes.php">Voltar</a>
        <a class="btn btn-sair" href="../logout.php">Sair</a>
    </div>
</div>

<div class="card cliente-header">
    <div class="cliente-info">
        <h2><?php echo e($cliente["nome"]); ?></h2>

        <p>
            <strong>Telefone:</strong>
            <?php echo e($cliente["telefone"]); ?>
        </p>

        <p>
            <strong>Email:</strong>
            <?php echo e($cliente["email"]); ?>
        </p>

        <p>
            <strong>Idade:</strong>
            <?php echo (int)$cliente["idade"]; ?>
        </p>

        <p>
            <strong>Gênero:</strong>
            <?php echo e($cliente["genero"]); ?>
        </p>
    </div>

    <div class="cliente-id">
        Cliente ID: <?php echo (int)$cliente["id"]; ?>
    </div>
</div>

<div class="cards-resumo">
    <div class="resumo azul">
        Quantidade de compras
        <p><?php echo (int)$resumo["total_compras"]; ?></p>
    </div>

    <div class="resumo verde">
        Total gasto
        <p><?php echo moeda($resumo["total_gasto"]); ?></p>
    </div>

    <div class="resumo roxo">
        Última compra
        <p>
            <?php echo e(formatarData($resumo["ultima_compra"], "d/m/Y")); ?>
        </p>
    </div>
</div>

<h2>Vendas realizadas</h2>

<?php if (!$vendas): ?>

    <div class="sem-compras">
        <p>Nenhuma compra registrada</p>
        <small>Este cliente ainda não possui compras no sistema.</small>
    </div>

<?php else: ?>

    <?php foreach ($vendas as $venda): ?>

        <div class="venda-box">

            <h3>Venda #<?php echo (int)$venda["id"]; ?></h3>

            <p>
                <strong>Data:</strong>
                <?php echo e(formatarData($venda["data_venda"])); ?>
                <br>
                <strong>Total:</strong>
                <?php echo moeda($venda["total"]); ?>
            </p>

            <div class="tabela-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Produto</th>
                            <th>Quantidade</th>
                            <th>Preço</th>
                            <th>Subtotal</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$venda["itens"]): ?>

                        <tr>
                            <td colspan="4">
                                Nenhum item encontrado para esta venda.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($venda["itens"] as $item): ?>

                            <tr>
                                <td><?php echo e($item["nome"]); ?></td>
                                <td><?php echo (int)$item["quantidade"]; ?></td>
                                <td><?php echo moeda($item["preco_unitario"]); ?></td>
                                <td><?php echo moeda($item["subtotal"]); ?></td>
                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

        </div>

    <?php endforeach; ?>

<?php endif; ?>

<?php if ($totalPaginas > 1): ?>

    <nav class="paginacao" aria-label="Paginação do histórico de compras">

        <span>
            Página <?php echo $paginaAtual; ?>
            de <?php echo $totalPaginas; ?>
        </span>

        <div>
            <?php if ($paginaAtual > 1): ?>
                <a
                    href="historico_cliente.php?id=<?php echo $cliente_id; ?>&amp;pagina=<?php echo $paginaAtual - 1; ?>"
                    rel="prev"
                >
                    Anterior
                </a>
            <?php endif; ?>

            <?php if ($paginaAtual < $totalPaginas): ?>
                <a
                    href="historico_cliente.php?id=<?php echo $cliente_id; ?>&amp;pagina=<?php echo $paginaAtual + 1; ?>"
                    rel="next"
                >
                    Próxima
                </a>
            <?php endif; ?>
        </div>

    </nav>

<?php endif; ?>

</div>

</body>
</html>
