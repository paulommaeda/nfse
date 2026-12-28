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
require dirname(__DIR__) . '/includes/Movimento.php';
require dirname(__DIR__) . '/includes/Planilha.php';
require dirname(__DIR__) . '/includes/Marcacao.php';

function remove_accents(string $value): string { return strtr($value, ['ê' => 'e', 'Ê' => 'E']); }
function wp_check_invalid_utf8(string $value, bool $strip): string { return $value; }

final class BancoDeTeste
{
    public string $prefix = 'wp_';
    public string $last_error = '';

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

    public function update(string $table, array $data, array $where): int
    {
        $fields = implode(' = ?, ', array_keys($data)) . ' = ?';
        $conditions = implode(' = ? AND ', array_keys($where)) . ' = ?';
        $stmt = $this->pdo->prepare("UPDATE $table SET $fields WHERE $conditions");
        $stmt->execute([...array_values($data), ...array_values($where)]);
        return $stmt->rowCount();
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

$cnpj = '12345678000195';
$pdo->exec("ALTER TABLE wp_portal_nfse_movimentos ADD COLUMN cnpj TEXT NOT NULL DEFAULT '$cnpj'");
$pdo->exec("ALTER TABLE wp_portal_nfse_movimentos ADD COLUMN marcado_para_emissao INTEGER NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE wp_portal_nfse_movimentos ADD COLUMN revisao INTEGER NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE wp_portal_nfse_movimentos ADD COLUMN ref_hash TEXT");
$atualizarHash = $pdo->prepare('UPDATE wp_portal_nfse_movimentos SET ref_hash = ? WHERE referencia = ?');
foreach (['LOTE-0', 'LOTE-1', 'DEZEMBRO-31', 'DEZEMBRO-01', 'DEZEMBRO-HOM', 'JANEIRO'] as $ref) {
    $atualizarHash->execute([hash('sha256', strtolower($ref)), $ref]);
}
$pdo->exec("UPDATE wp_portal_nfse_movimentos SET cnpj = '98765432000195' WHERE referencia = 'LOTE-1'");
$arquivo = tempnam(sys_get_temp_dir(), 'nfse-');
try {
    file_put_contents($arquivo, "\xEF\xBB\xBFReferência;Competência;Aluno\n"
        . "LOTE-0;12/2026;Aluno fictício\n"
        . "lote-0;2026-12;Repetido\n"
        . "DEZEMBRO-31;;Outro aluno fictício\n"
        . "DEZEMBRO-01;2026-12;Emitido\n"
        . "DEZEMBRO-HOM;2026-12;Homologação\n"
        . "LOTE-1;2026-12;Outro CNPJ\n"
        . "JANEIRO;2026-12;Outra competência no movimento\n"
        . "LOTE-2;2026-11;Outra competência na planilha\n"
        . "SEM-REGISTRO;2026-12;Ausente\n"
        . ";2026-12;Sem referência\n");
    $dados = Planilha::carregar($arquivo, 'marcacao.csv', marcacao: true);
    $res = Marcacao::importar($dados, 'producao', $cnpj, '2026-12');
    conferir(
        $res['contagem'] === ['marcado' => 2, 'ja_marcado' => 0, 'ignorado' => 2, 'pendencia' => 6],
        'Importação e classificação da tabela incorretas.'
    );
    conferir(array_keys($res['linhas']) === range(2, 11), 'As linhas devem manter a numeração da planilha.');
    $reimportado = Marcacao::importar($dados, 'producao', $cnpj, '2026-12');
    conferir($reimportado['contagem']['ja_marcado'] === 2 && $reimportado['contagem']['marcado'] === 0, 'A importação precisa ser idempotente.');
} finally {
    unlink($arquivo);
}

$marcados = Banco::fila('producao', '', '', 1, '2026-12', $cnpj);
conferir(array_column($marcados['items'], 'referencia') === ['LOTE-0', 'DEZEMBRO-31'], 'O filtro deve listar só as duas referências marcadas.');
conferir(Banco::fila('producao', 'rejeitado', '', 1, '2026-12', $cnpj)['total'] === 1, 'A marcação deve combinar com o status.');
$pdo->exec("UPDATE wp_portal_nfse_movimentos SET estado = 'emitido' WHERE referencia = 'LOTE-0'");
conferir(Banco::fila('producao', '', '', 1, '2026-12', $cnpj)['total'] === 1, 'Um movimento emitido deve sair da seleção.');
$pdo->exec("UPDATE wp_portal_nfse_movimentos SET revisao = 1 WHERE referencia = 'DEZEMBRO-31'");
$encontrados = Banco::movimentosParaMarcacao('producao', $cnpj, ['DEZEMBRO-31']);
$row = $encontrados['dezembro-31'];
$pdo->exec("UPDATE wp_portal_nfse_movimentos SET revisao = 2 WHERE referencia = 'DEZEMBRO-31'");
conferir(!Banco::atualizarMarcacao($row, false), 'Uma revisão antiga não deve afetar a linha alterada.');
$row['revisao'] = 2;
conferir(Banco::atualizarMarcacao($row, false), 'Deve ser possível retirar a marcação do movimento.');
conferir(Banco::fila('producao', '', '', 1, '2026-12', $cnpj)['total'] === 0, 'A fila de marcações deve ficar vazia.');
echo 'OK importação de marcações, competência, CNPJ, ambiente, duplicados, status e retirada' . PHP_EOL;

if (class_exists(\ZipArchive::class) && function_exists('simplexml_load_string')) {
    $xlsx = tempnam(sys_get_temp_dir(), 'nfse-xlsx-');
    $zip = new \ZipArchive();
    conferir($zip->open($xlsx, \ZipArchive::OVERWRITE) === true, 'Não foi possível montar o XLSX de teste.');
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $zip->addFromString('xl/workbook.xml', "<x:workbook xmlns:x=\"$main\" xmlns:r=\"$office\"><x:sheets>"
        . '<x:sheet name="Selecionar no portal" sheetId="1" r:id="r1"/>'
        . '<x:sheet name="Conferência" sheetId="2" r:id="r2"/></x:sheets></x:workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', "<Relationships xmlns=\"$package\">"
        . "<Relationship Id=\"r1\" Type=\"$office/worksheet\" Target=\"/xl/worksheets/sheet1.xml\"/>"
        . "<Relationship Id=\"r2\" Type=\"$office/worksheet\" Target=\"/xl/worksheets/sheet2.xml\"/></Relationships>");
    $sheet = "<x:worksheet xmlns:x=\"$main\"><x:sheetData>"
        . '<x:row r="1"><x:c r="A1" t="inlineStr"><x:is><x:t>Referência</x:t></x:is></x:c>'
        . '<x:c r="B1" t="inlineStr"><x:is><x:t>Competência</x:t></x:is></x:c>'
        . '<x:c r="C1" t="inlineStr"><x:is><x:t>Aluno</x:t></x:is></x:c></x:row>'
        . '<x:row r="2"><x:c r="A2" t="inlineStr"><x:is><x:t>LOTE-0</x:t></x:is></x:c>'
        . '<x:c r="B2"><x:v>46357</x:v></x:c><x:c r="C2" t="inlineStr"><x:is><x:t>Exemplo</x:t></x:is></x:c>'
        . '</x:row></x:sheetData></x:worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->addFromString('xl/worksheets/sheet2.xml', str_replace('LOTE-0', 'OUTRA-ABA', $sheet));
    $zip->close();
    try {
        $marcacoes = Planilha::carregar($xlsx, 'conciliacao.xlsx', marcacao: true);
        conferir($marcacoes === [2 => ['referencia' => 'LOTE-0', 'competencia' => '2026-12-01']], 'Leitura do XLSX com namespaces ou data serial incorreta.');
    } finally {
        unlink($xlsx);
    }
    echo 'OK primeira aba do XLSX, cabeçalho acentuado, data do Excel e colunas extras' . PHP_EOL;
}
