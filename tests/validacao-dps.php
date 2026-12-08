<?php

namespace PortalNFSe;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use LogicException;
use RuntimeException;

PHP_SAPI === 'cli' || exit;
define('ABSPATH', __DIR__);
const MUNICIPIO = '4106902';
const VERSION = 'teste';

// Apenas o relógio, as opções do site e o A1 são substituídos. O gerador e os XSDs são os do plugin.
final class Config
{
    public static DateTimeImmutable $data;
    public static array $cert;

    public static function agora(): DateTimeImmutable { return self::$data; }
    public static function certificado(string $cnpj): array { return self::$cert; }
    public static function emissor(string $ambiente, bool $exigirAtivo = true): array
    {
        return ['cnpj' => '12345678000195', 'serie' => '1', 'inicio' => '1',
            'im' => '', 'simples' => '1', 'apuracao' => '', 'especial' => '0'];
    }
}

// Mesmo em um PHP com cURL, uma tentativa de sair para a rede faz o teste falhar.
function curl_init(string $url): never { throw new LogicException('Tentativa de acesso à rede no teste local.'); }

foreach (['Movimento', 'Banco', 'Sefin', 'Emissao'] as $classe) {
    require dirname(__DIR__) . '/includes/' . $classe . '.php';
}

function conferir(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new LogicException($mensagem);
    }
}

function esperarFalha(callable $acao, string ...$trechos): string
{
    try {
        $acao();
    } catch (RuntimeException $erro) {
        foreach ($trechos as $trecho) {
            conferir(str_contains($erro->getMessage(), $trecho), "Faltou '$trecho' no diagnóstico: " . $erro->getMessage());
        }
        return $erro->getMessage();
    }
    throw new LogicException('A validação deveria falhar.');
}

$chave = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$csr = openssl_csr_new(['commonName' => 'Teste local DPS'], $chave);
$certificado = openssl_csr_sign($csr, null, $chave, 1);
conferir(openssl_x509_export($certificado, $pem), 'Falha ao criar certificado de teste.');
Config::$cert = ['pkey' => $chave, 'cert' => $pem];

$base = ['referencia' => 'TESTE-LOCAL', 'competencia' => '2026-11-30', 'tomador_documento' => '12345678909',
    'tomador_nome' => 'Tomador de teste', 'valor' => '30.00', 'descricao' => 'Serviço & revisão', 'codigo_servico' => '080101'];
$emissor = Config::emissor('producao');
$row = ['id' => 42, 'serie' => '7', 'dps_numero' => '42', 'cnpj' => $emissor['cnpj'],
    'dps_id' => Sefin::dpsId($emissor['cnpj'], '7', '42')];
$cenarios = [
    ['producao', '2026-12-01T15:00:00-03:00', '20260209'],
    ['homologacao', '2026-12-01T15:00:00-03:00', '20261124'],
    ['producao', '2026-12-06T23:59:59-03:00', '20260209'],
    ['producao', '2026-12-07T00:00:00-03:00', '20260209'],
    ['homologacao', '2026-12-07T00:00:00-03:00', '20261124'],
    ['producao', '2027-01-01T12:00:00-03:00', '20260209'],
];

foreach ($cenarios as [$ambiente, $data, $esquema]) {
    Config::$data = new DateTimeImmutable($data);
    $client = new Sefin($ambiente, Config::$cert);
    foreach (['', '012345678'] as $nbs) {
        $dados = Movimento::validar($base + ['nbs' => $nbs]);
        $xml = $client->dps($row, $emissor, $dados);
        $doc = new DOMDocument();
        conferir($doc->loadXML($xml, LIBXML_NONET), 'XML serializado inválido.');
        $xsd = dirname(__DIR__) . "/schemas/$esquema/DPS_v1.01.xsd";
        conferir($doc->schemaValidate($xsd), "XML final incompatível com $esquema.");
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', Sefin::NS);
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $serv = '/n:DPS/n:infDPS/n:serv/n:cServ';
        $tags = [];
        foreach ($xp->query($serv . '/*') as $campo) {
            $tags[] = $campo->localName;
        }
        $ordem = $esquema === '20260209' ? ['cTribNac', 'xDescServ', 'cNBS'] : ['cTribNac', 'cNBS', 'xDescServ'];
        conferir($tags === ($nbs === '' ? ['cTribNac', 'xDescServ'] : $ordem), "Ordem inválida em $ambiente em $data.");
        conferir($xp->evaluate("string($serv/n:cNBS)") === $nbs, 'O valor do NBS mudou.');
        conferir($xp->evaluate("string($serv/n:xDescServ)") === $base['descricao'], 'A descrição mudou.');
        $tpAmb = $ambiente === 'producao' ? '1' : '2';
        conferir($xp->evaluate('string(/n:DPS/n:infDPS/n:tpAmb)') === $tpAmb, 'Ambiente incorreto na DPS.');
        conferir($xp->evaluate('string(/n:DPS/n:infDPS/n:dCompet)') === $base['competencia'], 'A competência não pode acompanhar a data de emissão.');
        conferir($xp->evaluate('string(/n:DPS/n:infDPS/n:dhEmi)') === $data, 'O relógio de emissão mudou.');
        $inf = $xp->query('/n:DPS/n:infDPS')->item(0);
        $digest = base64_encode(hash('sha1', $inf->C14N(), true));
        conferir($xp->evaluate('string(//s:DigestValue)') === $digest, 'O digest não corresponde ao XML final.');
        $signed = $xp->query('//s:SignedInfo')->item(0);
        $assinatura = base64_decode($xp->evaluate('string(//s:SignatureValue)'), true);
        conferir(openssl_verify($signed->C14N(), $assinatura, $pem, OPENSSL_ALGO_SHA1) === 1, 'Assinatura inválida.');
    }
    $destino = (new \ReflectionMethod(Sefin::class, 'perfil'))->invoke($client);
    $baseEsperada = $ambiente === 'producao' ? 'https://sefin.nfse.gov.br/SefinNacional' : 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional';
    conferir($destino['base'] === $baseEsperada && $destino['xsd'] === $esquema, 'Endereço e leiaute precisam usar o mesmo perfil.');
    $evento = new DOMDocument();
    conferir($evento->loadXML($client->cancelamento($row + ['chave' => str_repeat('1', 50)], '1', 'Cancelamento fictício para teste.'), LIBXML_NONET), 'XML de cancelamento inválido.');
    conferir($evento->schemaValidate(dirname(__DIR__) . "/schemas/$esquema/pedRegEvento_v1.01.xsd"), 'Cancelamento incompatível com o XSD do endereço.');
    echo "OK $ambiente em $data com e sem NBS, e cancelamento ($esquema)" . PHP_EOL;
}

Config::$data = new DateTimeImmutable('2026-12-01T15:00:00-03:00');
$completo = Movimento::validar($base + ['codigo_municipal' => '001', 'nbs' => '012345678',
    'destinatario_documento' => '52998224725', 'destinatario_nome' => 'Aluno de teste',
    'ibscbs_operacao' => '100301', 'ibscbs_cst' => '000', 'ibscbs_classificacao' => '000001', 'ibscbs_consumo_pessoal' => '0']);
foreach (['producao', 'homologacao'] as $ambiente) {
    $client = new Sefin($ambiente, Config::$cert);
    $xp = Sefin::xpath($client->dps($row, $emissor, $completo));
    $inf = '/n:DPS/n:infDPS';
    $dest = $ambiente === 'producao' ? "$inf/n:IBSCBS/n:dest" : "$inf/n:dest";
    conferir($xp->evaluate("string($dest/n:CPF)") === $completo['destinatario_documento'], 'Destinatário em posição incorreta.');
    conferir($xp->evaluate("string($inf/n:serv/n:cServ/n:cTribMun)") === '001', 'O código municipal mudou.');
}
echo 'OK destinatário separado, IBS/CBS e código municipal nos dois esquemas' . PHP_EOL;

$salvo = $row + ['estado' => 'rejeitado', 'ambiente' => 'producao', 'dados' => json_encode($completo, JSON_THROW_ON_ERROR)];
Emissao::validarXml($salvo);
$antigo = array_diff_key($completo, Movimento::CAMPOS_DESTINATARIO);
$novo = array_replace($salvo, ['estado' => 'revisao', 'dps_id' => null, 'serie' => null, 'dps_numero' => null,
    'dados' => json_encode($antigo, JSON_THROW_ON_ERROR)]);
Emissao::validarXml($novo);
esperarFalha(fn() => Emissao::validarXml(array_replace($salvo, ['estado' => 'verificar'])), 'em revisão ou rejeitados');
esperarFalha(fn() => Emissao::validarXml(array_replace($salvo, ['serie' => 'X'])), 'Campo serie');
echo 'OK validação local de movimento rejeitado e de registro antigo em revisão' . PHP_EOL;

$client = new Sefin('producao', Config::$cert);
$invalido = array_replace($completo, ['nbs' => 'MARCADOR-PRIVADO']);
$validarInvalido = fn() => $client->dps($row, $emissor, $invalido);
foreach ([false, true] as $modoAnterior) {
    libxml_use_internal_errors($modoAnterior);
    if ($modoAnterior) {
        (new DOMDocument())->loadXML('<anterior>');
        $erroAnterior = libxml_get_last_error()->message;
    }
    $msg = esperarFalha($validarInvalido, 'validação local', 'produção', '20260209/DPS_v1.01.xsd', 'Campo cNBS', 'libxml');
    conferir(!str_contains($msg, 'MARCADOR-PRIVADO') && !str_contains($msg, __DIR__), 'O diagnóstico expôs dados.');
    conferir(libxml_use_internal_errors() === $modoAnterior, 'O modo de erros do libxml foi alterado.');
    if ($modoAnterior) {
        conferir(libxml_get_errors()[0]->message === $erroAnterior, 'Um erro anterior do libxml foi apagado.');
    }
    libxml_clear_errors();
}
libxml_use_internal_errors(false);
echo 'OK diagnóstico de campo, privacidade e modo de erros do libxml' . PHP_EOL;

$erroHorario = Sefin::mensagem(['http' => 400, 'dados' => ['erros' => [['Codigo' => 'E0008', 'Descricao' => 'Data de emissão posterior']]]]);
conferir(Sefin::rejeitouDataEmissao($erroHorario), 'O E0008 já salvo precisa ser reconhecido.');
conferir(!Sefin::rejeitouDataEmissao('SEFIN HTTP 400 · E00080 Outro erro'), 'Reconheceu outro código como E0008.');
conferir(!Sefin::rejeitouDataEmissao('SEFIN HTTP 403 · E0008'), 'Reconheceu uma resposta sem a rejeição esperada.');
conferir(Sefin::horarioDps($client->dps($row, $emissor, $completo)) === '2026-12-01T15:00:00-03:00', 'O horário deve vir do XML enviado.');
conferir(Sefin::horarioDps(null) === '' && Sefin::horarioDps('<inválido>') === '', 'XML indisponível tem diagnóstico incorreto.');
$horarioSefin = '2026-12-01T14:59:59.9999999-03:00';
conferir(Sefin::horarioFiscal($horarioSefin) === $horarioSefin, 'O horário da SEFIN deve preservar fuso e frações.');
conferir(Sefin::horarioFiscal(['indisponível']) === '' && Sefin::horarioFiscal('texto do retorno') === '', 'Apenas um horário deve ser exibido.');
echo 'OK reconhecimento do E0008 e horários para diagnóstico' . PHP_EOL;
