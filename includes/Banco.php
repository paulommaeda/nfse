<?php

namespace PortalNFSe;

use DateTimeImmutable;
use RuntimeException;

defined('ABSPATH') || exit;

final class Banco
{
    public const STATUS = [
        'revisao' => 'Em revisão', 'enviando' => 'Transmitindo', 'verificar' => 'Consultar SEFIN',
        'rejeitado' => 'Rejeitado', 'emitido' => 'Emitido', 'cancelando' => 'Cancelando',
        'verificar_cancelamento' => 'Consultar cancelamento', 'cancelado' => 'Cancelado',
    ];
    private const DB_VERSION = '2';
    public const ESTADOS_EMISSAO = ['revisao', 'rejeitado'];

    private static function tabela(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'portal_nfse_movimentos';
    }

    public static function instalar(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::tabela();
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            ambiente varchar(12) NOT NULL,
            cnpj varchar(14) NOT NULL,
            referencia varchar(100) NOT NULL,
            ref_hash char(64) NOT NULL,
            import_hash char(64) NOT NULL,
            origem varchar(8) NOT NULL,
            estado varchar(28) NOT NULL,
            marcado_para_emissao tinyint unsigned NOT NULL DEFAULT 0,
            dados longtext NOT NULL,
            competencia date NOT NULL,
            valor decimal(17,2) NOT NULL,
            dps_id varchar(45) DEFAULT NULL,
            serie varchar(5) DEFAULT NULL,
            dps_numero varchar(15) DEFAULT NULL,
            hash_envio char(64) DEFAULT NULL,
            chave varchar(50) DEFAULT NULL,
            numero_nfse varchar(20) DEFAULT NULL,
            xml_dps longtext,
            xml_nfse longtext,
            xml_evento longtext,
            mensagem text,
            criado_em datetime NOT NULL,
            atualizado_em datetime NOT NULL,
            emitido_em datetime DEFAULT NULL,
            cancelado_em datetime DEFAULT NULL,
            operador bigint unsigned NOT NULL DEFAULT 0,
            revisao bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY movimento (ambiente,cnpj,ref_hash),
            UNIQUE KEY dps (ambiente,dps_id),
            KEY fila (ambiente,estado,id)
        ) $collate;");
        $previous = $wpdb->suppress_errors(true);
        try {
            $pronto = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table
                && $wpdb->query("SELECT marcado_para_emissao FROM $table LIMIT 0") !== false;
        } finally {
            $wpdb->suppress_errors($previous);
        }
        if ($pronto) {
            update_option('portal_nfse_curitiba_db', self::DB_VERSION, false);
        }
    }

    public static function atualizar(): void
    {
        if (get_option('portal_nfse_curitiba_db') !== self::DB_VERSION) {
            self::instalar();
        }
    }

    public static function temMovimentos(): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var('SELECT id FROM ' . self::tabela() . ' LIMIT 1');
    }

    public static function temDps(): bool
    {
        global $wpdb;
        return (bool) $wpdb->get_var('SELECT id FROM ' . self::tabela() . ' WHERE dps_id IS NOT NULL LIMIT 1');
    }

    public static function buscar(int $id): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::tabela() . ' WHERE id = %d', $id), ARRAY_A);
    }

    public static function referencia(string $ambiente, string $cnpj, string $ref): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::tabela() . ' WHERE ambiente = %s AND cnpj = %s AND ref_hash = %s',
            $ambiente, $cnpj, hash('sha256', strtolower($ref))), ARRAY_A);
    }

    public static function movimentosParaMarcacao(string $ambiente, string $cnpj, array $referencias): array
    {
        if (!$referencias) {
            return [];
        }
        global $wpdb;
        $hashes = array_map(static fn(string $ref): string => hash('sha256', strtolower($ref)), $referencias);
        $in = implode(', ', array_fill(0, count($hashes), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, referencia, competencia, estado, revisao, marcado_para_emissao FROM ' . self::tabela()
            . " WHERE ambiente = %s AND cnpj = %s AND ref_hash IN ($in)",
            array_merge([$ambiente, $cnpj], $hashes)
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException('Não foi possível consultar os movimentos para marcação.');
        }
        $result = [];
        foreach ($rows as $row) {
            $result[strtolower($row['referencia'])] = $row;
        }
        return $result;
    }

    public static function atualizarMarcacao(array $row, bool $marcar): bool
    {
        global $wpdb;
        return $wpdb->update(self::tabela(), ['marcado_para_emissao' => (int) $marcar], [
            'id' => (int) $row['id'], 'estado' => $row['estado'], 'revisao' => (int) $row['revisao'],
            'marcado_para_emissao' => (int) !$marcar,
        ]) === 1;
    }

    public static function importar(array $data, string $ambiente, string $cnpj, string $origem): array
    {
        global $wpdb;
        $json = self::json($data);
        $hash = self::hash($data);
        $refHash = hash('sha256', strtolower($data['referencia']));
        $previous = $wpdb->suppress_errors(true);
        try {
            $ok = $wpdb->insert(self::tabela(), [
                'ambiente' => $ambiente, 'cnpj' => $cnpj, 'referencia' => $data['referencia'],
                'ref_hash' => $refHash, 'import_hash' => $hash, 'origem' => $origem, 'estado' => 'revisao',
                'dados' => $json, 'competencia' => $data['competencia'], 'valor' => $data['valor'],
                'criado_em' => self::agora(), 'atualizado_em' => self::agora(), 'operador' => get_current_user_id(),
            ]);
            $id = (int) $wpdb->insert_id;
        } finally {
            $wpdb->suppress_errors($previous);
        }
        if ($ok) {
            $row = self::buscar($id);
            if ($row) {
                return ['resultado' => 'criado', 'movimento' => $row];
            }
        }
        $row = self::referencia($ambiente, $cnpj, $data['referencia']);
        if (!$row) {
            throw new RuntimeException('Não foi possível gravar o movimento. Confira a instalação do plugin.');
        }
        if ($row['import_hash'] !== $hash && self::hash(self::dados($row)) !== $hash) {
            return ['resultado' => 'conflito', 'movimento' => $row];
        }
        return ['resultado' => 'ja_existia', 'movimento' => $row];
    }

    public static function editar(array $row, array $data): void
    {
        if (!in_array($row['estado'], ['revisao', 'rejeitado'], true) || $data['referencia'] !== $row['referencia']) {
            throw new RuntimeException('O movimento precisa estar em revisão ou rejeitado para ser editado.');
        }
        $changes = [
            'dados' => self::json($data), 'competencia' => $data['competencia'], 'valor' => $data['valor'],
            'estado' => 'revisao', 'mensagem' => null,
        ];
        if ($data['competencia'] !== $row['competencia']) {
            $changes['marcado_para_emissao'] = 0;
        }
        self::transicao($row, $changes);
    }

    public static function transicao(array $row, array $changes): array
    {
        global $wpdb;
        $revision = (int) $row['revisao'];
        $where = ['id' => (int) $row['id'], 'estado' => $row['estado'], 'revisao' => $revision];
        $ok = $wpdb->update(self::tabela(), $changes + ['atualizado_em' => self::agora(), 'operador' => get_current_user_id(), 'revisao' => $revision + 1], $where);
        if ($ok !== 1) {
            throw new RuntimeException('O movimento mudou ou a gravação falhou. Atualize a página e consulte o estado atual.');
        }
        $fresh = self::buscar((int) $row['id']);
        if (!$fresh || (int) $fresh['revisao'] !== $revision + 1) {
            throw new RuntimeException('O movimento mudou. Atualize a página antes de continuar.');
        }
        return $fresh;
    }

    public static function fila(string $ambiente, string $estado, string $search, int $page, string $competencia = '', ?string $cnpjMarcado = null): array
    {
        global $wpdb;
        $table = self::tabela();
        $escopo = ' WHERE ambiente = %s';
        $argsEscopo = [$ambiente];
        if ($competencia !== '') {
            $inicio = new DateTimeImmutable($competencia . '-01');
            $escopo .= ' AND competencia >= %s AND competencia < %s';
            array_push($argsEscopo, $inicio->format('Y-m-d'), $inicio->modify('first day of next month')->format('Y-m-d'));
        }
        if ($cnpjMarcado !== null) {
            $escopo .= ' AND cnpj = %s AND marcado_para_emissao = 1 AND estado IN (%s, %s)';
            array_push($argsEscopo, $cnpjMarcado, ...self::ESTADOS_EMISSAO);
        }
        $where = $escopo;
        $args = $argsEscopo;
        if (isset(self::STATUS[$estado])) {
            $where .= ' AND estado = %s';
            $args[] = $estado;
        }
        if ($search !== '') {
            $term = '%' . $wpdb->esc_like($search) . '%';
            $where .= ' AND (referencia LIKE %s OR chave LIKE %s)';
            array_push($args, $term, $term);
        }
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table" . $where, $args));
        $pages = max(1, (int) ceil($total / 25));
        $page = max(1, min($page, $pages));
        $items = $wpdb->get_results($wpdb->prepare("SELECT id, referencia, origem, estado, competencia, valor, dados, chave FROM $table"
            . $where . ' ORDER BY id DESC LIMIT 25 OFFSET %d', array_merge($args, [($page - 1) * 25])), ARRAY_A);
        $counts = $wpdb->get_results($wpdb->prepare("SELECT estado, COUNT(*) AS total FROM $table" . $escopo . ' GROUP BY estado', $argsEscopo), OBJECT_K);
        return ['items' => $items ?: [], 'total' => $total, 'page' => $page, 'pages' => $pages, 'counts' => $counts ?: []];
    }

    private const COLUNAS_CONTABILIDADE = 'id, referencia, estado, competencia, valor, dados, chave, numero_nfse, emitido_em, cancelado_em';

    public static function resumoContabilidade(string $cnpj, array $filtros): array
    {
        global $wpdb;
        [$where, $args] = self::filtroContabilidade($cnpj, $filtros);
        return $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS total, COUNT(CASE WHEN estado = \'cancelado\' THEN 1 END) AS canceladas, '
            . 'COALESCE(SUM(CASE WHEN estado <> \'cancelado\' THEN valor ELSE 0 END), 0) AS valor_vigente FROM '
            . self::tabela() . $where, $args
        ), ARRAY_A) ?? ['total' => 0, 'canceladas' => 0, 'valor_vigente' => '0.00'];
    }

    public static function notasContabilidade(string $cnpj, array $filtros, int $offset, int $limite): array
    {
        global $wpdb;
        [$where, $args] = self::filtroContabilidade($cnpj, $filtros);
        return $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::COLUNAS_CONTABILIDADE . ', (xml_nfse IS NOT NULL AND xml_nfse <> \'\') AS tem_xml, '
            . '(xml_evento IS NOT NULL AND xml_evento <> \'\') AS tem_evento FROM ' . self::tabela()
            . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', array_merge($args, [$limite, $offset])
        ), ARRAY_A) ?: [];
    }

    public static function exportarContabilidade(string $cnpj, array $filtros, bool $xml): \Generator
    {
        global $wpdb;
        [$where, $args] = self::filtroContabilidade($cnpj, $filtros);
        $colunas = $xml ? 'id, chave, xml_nfse, xml_evento' : self::COLUNAS_CONTABILIDADE;
        $ultimoId = 0;
        do {
            $lote = $wpdb->get_results($wpdb->prepare(
                "SELECT $colunas FROM " . self::tabela() . $where . ' AND id > %d ORDER BY id LIMIT 50',
                array_merge($args, [$ultimoId])
            ), ARRAY_A);
            if (!is_array($lote)) {
                throw new RuntimeException('Não foi possível consultar as notas para a exportação.');
            }
            foreach ($lote as $row) {
                $ultimoId = (int) $row['id'];
                yield $row;
            }
        } while (count($lote) === 50);
    }

    public static function xmlContabilidade(string $cnpj, int $id): ?array
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT chave, xml_nfse, xml_evento FROM ' . self::tabela() . self::escopoContabilidade() . ' AND id = %d',
            $cnpj, $id
        ), ARRAY_A);
    }

    private static function escopoContabilidade(): string
    {
        return " WHERE ambiente = 'producao' AND cnpj = %s AND chave <> '' AND emitido_em IS NOT NULL"
            . " AND estado IN ('emitido', 'cancelado', 'cancelando', 'verificar_cancelamento')";
    }

    private static function filtroContabilidade(string $cnpj, array $filtros): array
    {
        global $wpdb;
        $coluna = match ($filtros['data']) {
            'emissao' => 'emitido_em',
            'cancelamento' => 'cancelado_em',
            default => 'competencia',
        };
        $where = self::escopoContabilidade() . " AND $coluna >= %s AND $coluna < %s";
        $args = [$cnpj, $filtros['inicio'], $filtros['fim']];
        if ($filtros['situacao'] === 'vigentes') {
            $where .= " AND estado <> 'cancelado'";
        } elseif ($filtros['situacao'] === 'canceladas') {
            $where .= " AND estado = 'cancelado'";
        }
        if ($filtros['busca'] !== '') {
            $term = '%' . $wpdb->esc_like($filtros['busca']) . '%';
            $where .= ' AND (referencia LIKE %s OR numero_nfse LIKE %s OR chave LIKE %s)';
            array_push($args, $term, $term, $term);
        }
        return [$where, $args];
    }

    public static function dados(array $row): array
    {
        return json_decode($row['dados'], true, 16, JSON_THROW_ON_ERROR) + array_fill_keys(array_keys(Movimento::CAMPOS_DESTINATARIO), '');
    }

    public static function agora(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function hash(array $data): string
    {
        $data['referencia'] = strtolower($data['referencia']);
        foreach (Movimento::CAMPOS_DESTINATARIO as $key => $label) {
            if (($data[$key] ?? '') === '') {
                unset($data[$key]);
            }
        }
        return hash('sha256', self::json($data));
    }
}
