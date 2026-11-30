<?php

namespace PortalNFSe;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

defined('ABSPATH') || exit;

final class Config
{
    private const OPTION = 'portal_nfse_curitiba_config';
    private const CERT = 'portal_nfse_curitiba_cert';
    private const TOKEN = 'portal_nfse_curitiba_token';

    public static function atual(): array
    {
        return wp_parse_args(get_option(self::OPTION, []), [
            'ambiente' => 'homologacao', 'cnpj' => '', 'nome' => '', 'im' => '',
            'serie' => '', 'inicio' => '1', 'simples' => '', 'apuracao' => '', 'especial' => '0',
            'producao' => false,
        ]);
    }

    public static function salvar(array $input): void
    {
        $current = self::atual();
        $cnpj = Movimento::documento($input['cnpj'] ?? '');
        if (strlen($cnpj) !== 14) {
            throw new RuntimeException('Informe o CNPJ do prestador.');
        }
        if ($current['cnpj'] !== '' && $current['cnpj'] !== $cnpj && Banco::temMovimentos()) {
            throw new RuntimeException('O CNPJ já está vinculado a movimentos desta instalação.');
        }
        $ambiente = self::ambiente($input['ambiente'] ?? '');
        $producao = !empty($input['producao']);
        if ($ambiente === 'producao' && !$producao) {
            throw new RuntimeException('Marque a autorização de produção para selecionar esse ambiente.');
        }
        $serie = Movimento::opcao($input['serie'] ?? '', '/^[0-9]{1,5}$/D', 'Série da DPS');
        if ((int) $serie < 1 || (int) $serie > 49999) {
            throw new RuntimeException('Use uma série própria para integração entre 1 e 49999.');
        }
        $inicio = Movimento::opcao($input['inicio'] ?? '', '/^[1-9][0-9]{0,14}$/D', 'Número inicial da DPS');
        if (Banco::temDps() && (int) $inicio < (int) $current['inicio']) {
            throw new RuntimeException('O número inicial da DPS só pode aumentar após a primeira numeração.');
        }
        $simples = Movimento::opcao($input['simples'] ?? '', '/^[123]$/D', 'Opção pelo Simples Nacional');
        $apuracao = $simples === '3'
            ? Movimento::opcao($input['apuracao'] ?? '', '/^[123]$/D', 'Apuração do Simples Nacional')
            : '';
        $im = Movimento::texto($input['im'] ?? '', 15, 'Inscrição municipal', false);
        if ($im !== '' && !preg_match('/^[A-Za-z0-9]+$/D', $im)) {
            throw new RuntimeException('Informe a inscrição municipal sem pontuação.');
        }
        update_option(self::OPTION, [
            'ambiente' => $ambiente, 'producao' => $producao, 'cnpj' => $cnpj,
            'nome' => Movimento::texto($input['nome'] ?? '', 150, 'Razão social'), 'im' => $im,
            'serie' => (string) (int) $serie, 'inicio' => $inicio, 'simples' => $simples,
            'apuracao' => $apuracao,
            'especial' => Movimento::opcao($input['especial'] ?? '', '/^[01234569]$/D', 'Regime especial'),
        ], false);
    }

    public static function ambiente(mixed $value): string
    {
        if (!in_array($value, ['homologacao', 'producao'], true)) {
            throw new RuntimeException('Ambiente inválido. Use homologacao ou producao.');
        }
        return $value;
    }

    public static function emissor(string $ambiente, bool $exigirAtivo = true): array
    {
        self::ambiente($ambiente);
        $config = self::atual();
        if (empty($config['cnpj'])) {
            throw new RuntimeException('Cadastre o emissor em Configurações do Portal NFS-e.');
        }
        if ($exigirAtivo && ($config['ambiente'] !== $ambiente || ($ambiente === 'producao' && !$config['producao']))) {
            throw new RuntimeException('Selecione e habilite este ambiente nas configurações para prosseguir.');
        }
        return $config;
    }

    public static function agora(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo'));
    }

    public static function certificadoInfo(): array
    {
        $cert = get_option(self::CERT, []);
        return is_array($cert) ? array_intersect_key($cert, array_flip(['cnpj', 'expira'])) : [];
    }

    public static function salvarCertificado(string $bytes, string $senha): void
    {
        $config = self::emissor(self::atual()['ambiente']);
        if (!function_exists('openssl_pkcs12_read') || !function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('O servidor precisa das extensões OpenSSL e Sodium para armazenar o certificado.');
        }
        $parts = [];
        if (!@openssl_pkcs12_read($bytes, $parts, $senha)) {
            throw new RuntimeException('Não foi possível abrir o certificado A1. Confira a senha e o formato PFX/P12.');
        }
        $details = openssl_x509_parse($parts['cert']);
        $privateKey = openssl_pkey_get_private($parts['pkey']);
        $key = $privateKey ? openssl_pkey_get_details($privateKey) : false;
        if (!$details || !$key || $key['type'] !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException('O certificado A1 precisa conter uma chave RSA utilizável.');
        }
        $cn = $details['subject']['CN'] ?? '';
        if (is_string($cn) && preg_match('/:\s*([A-Z0-9]{14})\s*$/Di', $cn, $m) && strtoupper($m[1]) !== $config['cnpj']) {
            throw new RuntimeException('O CNPJ do certificado não confere com o emissor cadastrado.');
        }
        if (($details['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($details['validTo_time_t'] ?? 0) <= time()) {
            throw new RuntimeException('O certificado está fora do período de validade.');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload = wp_json_encode($parts);
        if (!is_string($payload)) {
            throw new RuntimeException('Não foi possível preparar o certificado.');
        }
        update_option(self::CERT, [
            'cnpj' => $config['cnpj'], 'expira' => $details['validTo_time_t'],
            'dados' => base64_encode($nonce . sodium_crypto_secretbox($payload, $nonce, self::chave())),
        ], false);
    }

    public static function certificado(string $cnpj): array
    {
        $saved = get_option(self::CERT, []);
        if (empty($saved['dados']) || $saved['cnpj'] !== $cnpj || $saved['expira'] <= time()) {
            throw new RuntimeException('Instale um certificado A1 válido para o CNPJ do movimento.');
        }
        if (!function_exists('sodium_crypto_secretbox_open')) {
            throw new RuntimeException('A extensão Sodium está indisponível.');
        }
        $blob = base64_decode($saved['dados'], true);
        if (!$blob || strlen($blob) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Certificado inválido. Importe o arquivo A1 novamente.');
        }
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $payload = sodium_crypto_secretbox_open(substr($blob, $n), substr($blob, 0, $n), self::chave());
        $parts = $payload === false ? null : json_decode($payload, true);
        if (empty($parts['pkey']) || empty($parts['cert'])) {
            throw new RuntimeException('Certificado indisponível. Importe o arquivo A1 novamente.');
        }
        return $parts;
    }

    private static function chave(): string
    {
        return hash_hmac('sha256', 'portal-nfse-curitiba-cert-v1', wp_salt('auth'), true);
    }

    public static function novoToken(): string
    {
        $token = bin2hex(random_bytes(32));
        update_option(self::TOKEN, hash('sha256', $token), false);
        if (!self::tokenValido($token)) {
            throw new RuntimeException('Não foi possível salvar a chave de integração.');
        }
        return $token;
    }

    public static function temToken(): bool
    {
        return (bool) get_option(self::TOKEN, false);
    }

    public static function tokenValido(string $token): bool
    {
        $hash = get_option(self::TOKEN, '');
        return is_string($hash) && $hash !== '' && preg_match('/^[a-f0-9]{64}$/D', $token)
            && hash_equals($hash, hash('sha256', $token));
    }
}
