<?php

namespace PortalNFSe;

use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class Emissao
{
    private const ESPERA_REENVIO_E0008 = 20;

    public static function validarXml(array $row): void
    {
        if (!in_array($row['estado'], ['revisao', 'rejeitado'], true)) {
            throw new RuntimeException('A validação local está disponível para movimentos em revisão ou rejeitados.');
        }
        $config = Config::emissor($row['ambiente'], false);
        $client = self::cliente($row, $config);
        // Use a mesma identificação da emissão, calculada somente em memória nesta ação.
        $row = array_replace($row, self::novaIdentificacaoDps($row, $config));
        $client->dps($row, $config, Banco::dados($row));
    }

    private static function novaIdentificacaoDps(array $row, array $config): array
    {
        if ($row['dps_id']) {
            return [];
        }
        $numero = (string) ((int) $row['id'] + (int) $config['inicio'] - 1);
        if (strlen($numero) > 15) {
            throw new RuntimeException('O número da DPS excede o limite nacional.');
        }
        return ['serie' => $config['serie'], 'dps_numero' => $numero, 'dps_id' => Sefin::dpsId($row['cnpj'], $config['serie'], $numero)];
    }

    public static function emitir(array $row, bool $reenviar = false): array
    {
        $allowed = $reenviar ? ['verificar'] : ['revisao', 'rejeitado'];
        if (!in_array($row['estado'], $allowed, true)) {
            throw new RuntimeException('O estado atual do movimento não permite essa transmissão.');
        }
        $config = Config::emissor($row['ambiente']);
        $client = self::cliente($row, $config);
        $aguardarHorario = $row['estado'] === 'rejeitado' && Sefin::rejeitouDataEmissao($row['mensagem']);
        $changes = ['estado' => 'enviando', 'mensagem' => null] + self::novaIdentificacaoDps($row, $config);
        $row = Banco::transicao($row, $changes);
        $emTransmissao = !empty($row['xml_dps']) || $reenviar;
        try {
            if ($emTransmissao) {
                $found = self::localizar($client, $row);
                if ($found) {
                    return self::registrarNota($row, $found);
                }
                $emTransmissao = false;
            }
            $xml = $client->dps($row, $config, Banco::dados($row));
            $row = Banco::transicao($row, ['xml_dps' => $xml, 'hash_envio' => hash('sha256', $row['dados'])]);
            if ($aguardarHorario) {
                $agora = Config::agora();
                $ateMeiaNoite = $agora->modify('tomorrow')->getTimestamp() - $agora->getTimestamp();
                $espera = min(self::ESPERA_REENVIO_E0008, $ateMeiaNoite - 1);
                if ($espera > 0) {
                    // A DPS já está assinada com o horário em que foi gerada.
                    sleep($espera);
                }
            }
            $emTransmissao = true;
            $res = $client->enviar($xml);
            if ($res['http'] === 201) {
                return self::registrarNota($row, $res);
            }
            $mensagem = Sefin::mensagem($res);
            if (Sefin::rejeitouDataEmissao($mensagem)) {
                $processamento = Sefin::horarioFiscal($res['dados']['dataHoraProcessamento'] ?? null);
                if ($processamento !== '') {
                    $mensagem .= ' Horário do processamento informado pela SEFIN: ' . $processamento . '.';
                }
            }
            if (in_array($res['http'], [400, 403], true) && (!empty($res['dados']['erros']) || !empty($res['dados']['erro']))) {
                if ($res['http'] === 400) {
                    try {
                        $found = self::localizar($client, $row);
                        if ($found) {
                            return self::registrarNota($row, $found);
                        }
                    } catch (RuntimeException $e) {
                        return self::finalizar($row, 'verificar', $mensagem . ' ' . $e->getMessage());
                    }
                }
                return self::finalizar($row, 'rejeitado', $mensagem);
            }
            return self::finalizar($row, 'verificar', $mensagem . ' Consulte o identificador da DPS antes de reenviar.');
        } catch (Throwable $e) {
            return self::finalizar($row, $emTransmissao ? 'verificar' : 'rejeitado', self::erro($e));
        }
    }

    public static function consultar(array $row): array
    {
        if (!$row['dps_id'] || !self::podeConsultar($row, 'enviando', 'verificar')) {
            throw new RuntimeException('O movimento ainda não pode ser consultado.');
        }
        $client = self::cliente($row, Config::emissor($row['ambiente'], false));
        $row = Banco::transicao($row, ['estado' => 'enviando']);
        try {
            $found = self::localizar($client, $row);
            if ($found) {
                return self::registrarNota($row, $found);
            }
            return self::finalizar($row, 'verificar', 'A SEFIN ainda não localizou a DPS. O reenvio usará o mesmo identificador.');
        } catch (Throwable $e) {
            return self::finalizar($row, 'verificar', self::erro($e));
        }
    }

    public static function podeConsultar(array $row, string $enviando, string $verificar): bool
    {
        return $row['estado'] === $verificar || ($row['estado'] === $enviando &&
            strtotime($row['atualizado_em'] . ' UTC') < time() - 120);
    }

    private static function localizar(Sefin $client, array $row): ?array
    {
        $res = $client->consultarDps($row['dps_id']);
        if ($res['http'] === 404 && $res['dados']) {
            return null;
        }
        if ($res['http'] !== 200 || !self::chaveValida($res['dados']['chaveAcesso'] ?? null)
            || !self::ambienteConfere($row, $res)) {
            throw new RuntimeException('Consulta da DPS inconclusiva. ' . Sefin::mensagem($res));
        }
        $nota = $client->consultarNota($res['dados']['chaveAcesso']);
        if ($nota['http'] !== 200 || ($nota['dados']['chaveAcesso'] ?? null) !== $res['dados']['chaveAcesso']) {
            throw new RuntimeException('DPS localizada, mas o XML da nota não pôde ser recuperado. ' . Sefin::mensagem($nota));
        }
        return $nota;
    }

    private static function registrarNota(array $row, array $res): array
    {
        $payload = $res['dados'];
        $key = $payload['chaveAcesso'] ?? null;
        if (!self::chaveValida($key) || !self::ambienteConfere($row, $res)) {
            throw new RuntimeException('O retorno de autorização não trouxe uma chave ou um ambiente válido.');
        }
        $xml = Sefin::desempacotar($payload['nfseXmlGZipB64'] ?? null);
        $xp = Sefin::xpath($xml);
        $path = '/n:NFSe/n:infNFSe';
        $dps = $path . '/n:DPS/n:infDPS';
        $valor = $xp->evaluate('string(' . $dps . '/n:valores/n:vServPrest/n:vServ)');
        $numero = $xp->evaluate('string(' . $path . '/n:nNFSe)');
        $move = Banco::dados($row);
        $compare = [
            $path . '/@Id' => 'NFS' . $key, $dps . '/@Id' => $row['dps_id'],
            $dps . '/n:tpAmb' => $row['ambiente'] === 'producao' ? '1' : '2',
            $dps . '/n:prest/n:CNPJ' => $row['cnpj'], $dps . '/n:dCompet' => $move['competencia'],
            $dps . '/n:toma/n:' . (strlen($move['tomador_documento']) === 11 ? 'CPF' : 'CNPJ') => $move['tomador_documento'],
            $dps . '/n:serv/n:cServ/n:cTribNac' => $move['codigo_servico'],
            $dps . '/n:serv/n:cServ/n:xDescServ' => Sefin::textoXml($move['descricao']),
        ];
        if ($move['destinatario_documento'] !== '') {
            $tipoDoc = strlen($move['destinatario_documento']) === 11 ? 'CPF' : 'CNPJ';
            $compare[$dps . '/n:indDest | ' . $dps . '/n:IBSCBS/n:indDest'] = '1';
            $compare[$dps . '/n:dest/n:' . $tipoDoc . ' | ' . $dps . '/n:IBSCBS/n:dest/n:' . $tipoDoc] = $move['destinatario_documento'];
        }
        foreach ($compare as $query => $expected) {
            if ($xp->evaluate('string(' . $query . ')') !== $expected) {
                throw new RuntimeException('A nota localizada contém dados diferentes do movimento. Confira a DPS no Emissor Nacional antes de continuar.');
            }
        }
        $valor = str_contains($valor, '.') ? $valor : $valor . '.00';
        if ($valor !== $move['valor'] || !preg_match('/^[0-9]{1,20}$/D', $numero) || $row['hash_envio'] !== hash('sha256', $row['dados'])) {
            throw new RuntimeException('A nota localizada não corresponde à última transmissão registrada neste portal.');
        }
        $sent = Sefin::xpath($row['xml_dps']);
        $digest = 's:Signature/s:SignedInfo/s:Reference/s:DigestValue';
        $originalDigest = $sent->evaluate('string(/n:DPS/' . $digest . ')');
        $receivedDigest = $xp->evaluate('string(' . $path . '/n:DPS/' . $digest . ')');
        if ($receivedDigest !== '' && $originalDigest !== $receivedDigest) {
            throw new RuntimeException('A assinatura da DPS retornada não corresponde à transmissão registrada.');
        }
        return Banco::transicao($row, ['estado' => 'emitido', 'chave' => $key, 'numero_nfse' => $numero, 'xml_nfse' => $xml,
            'emitido_em' => Banco::agora(), 'mensagem' => self::alertas($payload)]);
    }

    public static function cancelar(array $row, mixed $codigo, mixed $motivo): array
    {
        if ($row['estado'] !== 'emitido' || !self::chaveValida($row['chave'])) {
            throw new RuntimeException('Somente notas autorizadas podem ser canceladas.');
        }
        $codigo = Movimento::opcao($codigo, '/^[129]$/D', 'Motivo do cancelamento');
        $motivo = Movimento::texto($motivo, 255, 'Justificativa do cancelamento');
        if (preg_match_all('/./us', $motivo) < 15) {
            throw new RuntimeException('A justificativa de cancelamento precisa de pelo menos 15 caracteres.');
        }
        $client = self::cliente($row, Config::emissor($row['ambiente']));
        $xml = $client->cancelamento($row, $codigo, $motivo);
        $row = Banco::transicao($row, ['estado' => 'cancelando', 'mensagem' => null]);
        try {
            $res = $client->enviarCancelamento($row['chave'], $xml);
            if ($res['http'] === 201) {
                return self::registrarCancelamento($row, $res);
            }
            if (in_array($res['http'], [400, 401, 403], true)) {
                return self::confirmarCancelamento($client, $row, Sefin::mensagem($res));
            }
            return self::finalizar($row, 'verificar_cancelamento', Sefin::mensagem($res));
        } catch (Throwable $e) {
            return self::finalizar($row, 'verificar_cancelamento', self::erro($e));
        }
    }

    public static function consultarCancelamento(array $row): array
    {
        if (!self::chaveValida($row['chave']) || !self::podeConsultar($row, 'cancelando', 'verificar_cancelamento')) {
            throw new RuntimeException('O cancelamento ainda não pode ser consultado.');
        }
        $client = self::cliente($row, Config::emissor($row['ambiente'], false));
        $row = Banco::transicao($row, ['estado' => 'cancelando']);
        try {
            return self::confirmarCancelamento($client, $row, 'A SEFIN não localizou um evento de cancelamento.');
        } catch (Throwable $e) {
            return self::finalizar($row, 'verificar_cancelamento', self::erro($e));
        }
    }

    private static function confirmarCancelamento(Sefin $client, array $row, string $mensagem): array
    {
        $res = $client->consultarCancelamento($row['chave']);
        if ($res['http'] === 200) {
            return self::registrarCancelamento($row, $res);
        }
        if ($res['http'] === 404 && $res['dados']) {
            return self::finalizar($row, 'emitido', $mensagem);
        }
        return self::finalizar($row, 'verificar_cancelamento', $mensagem . ' Consulta: ' . Sefin::mensagem($res));
    }

    private static function registrarCancelamento(array $row, array $res): array
    {
        $xml = Sefin::desempacotar($res['dados']['eventoXmlGZipB64'] ?? null);
        $xp = Sefin::xpath($xml);
        $pedido = '/n:evento/n:infEvento/n:pedRegEvento/n:infPedReg';
        $tpAmb = $row['ambiente'] === 'producao' ? '1' : '2';
        if (!self::ambienteConfere($row, $res) || $xp->evaluate('string(' . $pedido . '/n:chNFSe)') !== $row['chave']
            || $xp->evaluate('string(' . $pedido . '/n:tpAmb)') !== $tpAmb || !$xp->evaluate('boolean(' . $pedido . '/n:e101101)')) {
            throw new RuntimeException('O evento recebido não corresponde ao cancelamento desta nota.');
        }
        return Banco::transicao($row, ['estado' => 'cancelado', 'xml_evento' => $xml, 'cancelado_em' => Banco::agora(), 'mensagem' => null]);
    }

    public static function chaveValida(mixed $key): bool
    {
        return is_string($key) && (bool) preg_match('/^[A-Z0-9]{50}$/D', $key);
    }

    private static function ambienteConfere(array $row, array $res): bool
    {
        return !isset($res['dados']['tipoAmbiente']) || (string) $res['dados']['tipoAmbiente'] === ($row['ambiente'] === 'producao' ? '1' : '2');
    }

    private static function cliente(array $row, array $config): Sefin
    {
        if ($config['cnpj'] !== $row['cnpj']) {
            throw new RuntimeException('O CNPJ do movimento não corresponde ao emissor cadastrado.');
        }
        return new Sefin($row['ambiente'], Config::certificado($row['cnpj']));
    }

    private static function finalizar(array $row, string $status, string $mensagem): array
    {
        return Banco::transicao($row, ['estado' => $status, 'mensagem' => wp_check_invalid_utf8(substr($mensagem, 0, 8000), true)]);
    }

    private static function alertas(array $payload): ?string
    {
        return empty($payload['alertas']) || !is_array($payload['alertas'])
            ? null : Sefin::mensagem(['http' => 201, 'dados' => ['erros' => $payload['alertas']]]);
    }

    private static function erro(Throwable $error): string
    {
        return $error instanceof RuntimeException ? $error->getMessage() : 'Ocorreu uma falha local. Atualize a página e confira o estado do movimento.';
    }
}
