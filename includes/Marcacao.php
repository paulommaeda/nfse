<?php

namespace PortalNFSe;

use RuntimeException;

defined('ABSPATH') || exit;

final class Marcacao
{
    public static function importar(array $registros, string $ambiente, string $cnpj, string $mes): array
    {
        $referencias = [];
        $vistos = [];
        $linhas = [];
        $contagem = ['marcado' => 0, 'ja_marcado' => 0, 'ignorado' => 0, 'pendencia' => 0];
        foreach ($registros as $linha => $registro) {
            $ref = is_array($registro) ? $registro['referencia'] ?? '' : '';
            try {
                if ($registro instanceof RuntimeException) {
                    throw $registro;
                }
                $ref = Movimento::referencia($ref);
                $competencia = $registro['competencia'] ?? '';
                if ($competencia !== '' && self::mesDaPlanilha($competencia) !== $mes) {
                    throw new RuntimeException('A competência da planilha difere do mês selecionado.');
                }
                $chave = strtolower($ref);
                if (isset($vistos[$chave])) {
                    $linhas[$linha] = self::linha($linha, $ref, 'Referência repetida no arquivo.');
                    $contagem['ignorado']++;
                    continue;
                }
                $vistos[$chave] = true;
                $referencias[$linha] = $ref;
            } catch (RuntimeException $e) {
                $linhas[$linha] = self::linha($linha, $ref, $e->getMessage());
                $contagem['pendencia']++;
            }
        }

        $movimentos = Banco::movimentosParaMarcacao($ambiente, $cnpj, array_values($referencias));
        foreach ($referencias as $linha => $ref) {
            $row = $movimentos[strtolower($ref)] ?? null;
            [$resultado, $mensagem] = self::marcar($row, $mes);
            $contagem[$resultado]++;
            $linhas[$linha] = self::linha($linha, $ref, $mensagem, $row['id'] ?? null);
        }
        ksort($linhas);

        return ['contagem' => $contagem, 'linhas' => $linhas];
    }

    private static function marcar(?array $row, string $mes): array
    {
        if (!$row) {
            return ['pendencia', 'Referência não encontrada para o emissor neste ambiente.'];
        }
        if (substr($row['competencia'], 0, 7) !== $mes) {
            return ['pendencia', 'O movimento está cadastrado em outra competência.'];
        }
        if (!in_array($row['estado'], Banco::ESTADOS_EMISSAO, true)) {
            return ['ignorado', 'Status atual do movimento: ' . (Banco::STATUS[$row['estado']] ?? $row['estado']) . '.'];
        }
        if ($row['marcado_para_emissao']) {
            return ['ja_marcado', 'Já estava marcado para emissão.'];
        }
        if (!Banco::atualizarMarcacao($row, true)) {
            return ['pendencia', 'A marcação não foi gravada. Confira o estado do movimento e tente novamente.'];
        }
        return ['marcado', 'Marcado para emissão.'];
    }

    private static function mesDaPlanilha(string $competencia): string
    {
        if (preg_match('/^(20[0-9]{2})-(0[1-9]|1[0-2])$/D', $competencia)) {
            return $competencia;
        }
        if (preg_match('~^(0[1-9]|1[0-2])/(20[0-9]{2})$~D', $competencia, $partes)) {
            return $partes[2] . '-' . $partes[1];
        }
        return substr(Movimento::data($competencia), 0, 7);
    }

    private static function linha(int $linha, string $ref, string $mensagem, mixed $id = null): array
    {
        return ['linha' => $linha, 'ref' => wp_check_invalid_utf8(substr($ref, 0, 100), true), 'mensagem' => $mensagem, 'id' => $id];
    }
}
