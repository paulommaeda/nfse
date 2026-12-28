<?php

namespace PortalNFSe;

use DateTimeImmutable;
use LogicException;

PHP_SAPI === 'cli' || exit;
define('ABSPATH', __DIR__);

// A transmissão e a espera são simuladas. O fluxo de emissão é o do plugin.
final class Config
{
    public static string $hora = '2026-12-02T15:00:00-03:00';
    public static function agora(): DateTimeImmutable { return new DateTimeImmutable(self::$hora); }
    public static function emissor(string $ambiente): array { return ['cnpj' => '12345678000195']; }
    public static function certificado(string $cnpj): array { return []; }
}

final class Banco
{
    public static function dados(array $row): array { return json_decode($row['dados'], true, flags: JSON_THROW_ON_ERROR); }
    public static function transicao(array $row, array $changes): array { return array_replace($row, $changes); }
}

final class Sefin
{
    public const ERRO = 'SEFIN HTTP 400 · E0008 Rejeição de teste';
    public static array $passos;
    public static int $httpConsulta;
    public function __construct(string $ambiente, array $cert) {}
    public static function rejeitouDataEmissao(?string $mensagem): bool { return $mensagem === self::ERRO; }
    public static function mensagem(array $res): string { return $res['http'] === 400 ? self::ERRO : 'Falha de teste na consulta'; }
    public static function horarioFiscal(string $valor): string { return $valor; }
    public function consultarDps(string $id): array
    {
        self::$passos[] = ['consulta', $id];
        return ['http' => self::$httpConsulta, 'dados' => ['erro' => ['Codigo' => 'teste']]];
    }
    public function dps(array $row, array $config, array $dados): string
    {
        self::$passos[] = ['gera', $row['dps_id'], $row['dps_numero'], $row['serie'], $dados['competencia']];
        return Config::$hora;
    }
    public function enviar(string $xml): array
    {
        self::$passos[] = ['envia', $xml];
        return ['http' => 400, 'dados' => ['erros' => [['Codigo' => 'E0008']],
            'dataHoraProcessamento' => '2026-12-02T14:59:59.1234567-03:00']];
    }
}

function sleep(int $segundos): int { Sefin::$passos[] = ['espera', $segundos]; return 0; }
function wp_check_invalid_utf8(string $mensagem, bool $strip): string { return $mensagem; }

require dirname(__DIR__) . '/includes/Emissao.php';

$row = ['estado' => 'rejeitado', 'ambiente' => 'producao', 'cnpj' => '12345678000195',
    'dps_id' => 'DPS-ficticia', 'dps_numero' => '42', 'serie' => '7', 'dados' => '{"competencia":"2026-11-01"}',
    'mensagem' => Sefin::ERRO, 'xml_dps' => 'XML anterior'];
$consulta = ['consulta', 'DPS-ficticia'];
$gera = ['gera', 'DPS-ficticia', '42', '7', '2026-11-01'];

foreach ([
    ['E0008 anterior', 404, Sefin::ERRO, '15:00:00', [$consulta, $gera, ['espera', 20], ['envia'], $consulta], 'rejeitado'],
    ['outro erro anterior', 404, 'Outra rejeição', '15:00:00', [$consulta, $gera, ['envia'], $consulta], 'rejeitado'],
    ['espera integral antes da meia-noite', 404, Sefin::ERRO, '23:59:39', [$consulta, $gera, ['espera', 20], ['envia'], $consulta], 'rejeitado'],
    ['espera reduzida antes da meia-noite', 404, Sefin::ERRO, '23:59:40', [$consulta, $gera, ['espera', 19], ['envia'], $consulta], 'rejeitado'],
    ['último segundo do dia', 404, Sefin::ERRO, '23:59:59', [$consulta, $gera, ['envia'], $consulta], 'rejeitado'],
    ['consulta inconclusiva', 500, Sefin::ERRO, '15:00:00', [$consulta], 'verificar'],
] as [$cenario, $http, $anterior, $hora, $passos, $estado]) {
    Config::$hora = '2026-12-02T' . $hora . '-03:00';
    Sefin::$passos = [];
    Sefin::$httpConsulta = $http;
    $retorno = Emissao::emitir(array_replace($row, ['mensagem' => $anterior]));
    $passos = array_map(static fn(array $passo): array => $passo === ['envia'] ? ['envia', Config::$hora] : $passo, $passos);
    if (Sefin::$passos !== $passos || $retorno['estado'] !== $estado ||
        ($http === 404 && !str_contains($retorno['mensagem'], '2026-12-02T14:59:59.1234567-03:00'))) {
        throw new LogicException('Fluxo incorreto para ' . $cenario);
    }
    echo 'OK ' . $cenario . PHP_EOL;
}
