<?php

namespace PortalNFSe;

use LogicException;
use PDO;
use PDOStatement;

PHP_SAPI === 'cli' || exit;
define('ABSPATH', __DIR__);
define('ARRAY_A', 'ARRAY_A');
define('OBJECT_K', 'OBJECT_K');

require dirname(__DIR__) . '/includes/Banco.php';

final class BancoDeTeste
{
    public string $prefix = 'wp_';

    public function __construct(private PDO $pdo) {}

    public function prepare(string $sql, array $args): PDOStatement
    {
        $stmt = $this->pdo->prepare(preg_replace('/%[sd]/', '?', $sql));
        foreach ($args as $i => $arg) {
            $stmt->bindValue($i + 1, $arg, is_int($arg) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt;
    }

    public function esc_like(string $texto): string { return addcslashes($texto, '_%\\'); }
    public function get_var(PDOStatement $stmt): mixed { return $stmt->fetchColumn(); }

    public function get_results(PDOStatement $stmt, string $formato): array
    {
        return $stmt->fetchAll($formato === ARRAY_A ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ | PDO::FETCH_UNIQUE);
    }
}

function conferir(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new LogicException($mensagem);
    }
}

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE wp_portal_nfse_movimentos (
    id INTEGER PRIMARY KEY, ambiente TEXT, referencia TEXT, origem TEXT, estado TEXT,
    competencia TEXT, valor TEXT, dados TEXT, chave TEXT
)');
$wpdb = new BancoDeTeste($pdo);
$insert = $pdo->prepare("INSERT INTO wp_portal_nfse_movimentos VALUES (NULL, ?, ?, 'planilha', ?, ?, '1.00', '{}', ?)");
foreach ([
    ['producao', 'NOVEMBRO', 'emitido', '2026-11-30', 'CHAVE-NOV'],
    ['producao', 'DEZEMBRO-01', 'emitido', '2026-12-01', 'CHAVE-DEZ'],
    ['producao', 'DEZEMBRO-31', 'rejeitado', '2026-12-31', ''],
    ['producao', 'JANEIRO', 'emitido', '2027-01-01', 'CHAVE-JAN'],
    ['homologacao', 'DEZEMBRO-HOM', 'emitido', '2026-12-01', 'CHAVE-HOM'],
] as $movimento) {
    $insert->execute($movimento);
}
for ($i = 0; $i < 25; $i++) {
    $insert->execute(['producao', 'LOTE-' . $i, 'revisao', '2026-12-15', '']);
}

$dezembro = Banco::fila('producao', '', '', 1, '2026-12');
conferir($dezembro['total'] === 27 && $dezembro['pages'] === 2 && count($dezembro['items']) === 25, 'Total ou paginação incorretos.');
conferir(
    (int) $dezembro['counts']['emitido']->total === 1 &&
    (int) $dezembro['counts']['rejeitado']->total === 1 &&
    (int) $dezembro['counts']['revisao']->total === 25,
    'Os contadores devem considerar o mês e o ambiente.'
);
$segunda = Banco::fila('producao', '', '', 2, '2026-12');
conferir(array_column($segunda['items'], 'referencia') === ['DEZEMBRO-31', 'DEZEMBRO-01'], 'Limites do mês ou segunda página incorretos.');
foreach (['CHAVE-DEZ', 'DEZEMBRO-01'] as $busca) {
    $filtrado = Banco::fila('producao', 'emitido', $busca, 1, '2026-12');
    conferir(array_column($filtrado['items'], 'referencia') === ['DEZEMBRO-01'], 'Falha ao combinar filtros.');
}
conferir(Banco::fila('homologacao', '', '', 1, '2026-12')['total'] === 1, 'A homologação deve ser consultada separadamente.');
conferir(Banco::fila('producao', '', '', 1, '2026-10')['total'] === 0, 'Mês vazio deve ter zero resultados.');
conferir(Banco::fila('producao', '', '', 1)['total'] === 29, 'O filtro de competência deve ser opcional.');

echo 'OK competência, virada do ano, ambiente, contadores, paginação e busca' . PHP_EOL;
