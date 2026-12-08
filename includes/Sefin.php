<?php

namespace PortalNFSe;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

defined('ABSPATH') || exit;

final class Sefin
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';
    private const DSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    private const MAX_RESPONSE = 10 * 1024 * 1024;
    // O leiaute acompanha o endereço da API, não o calendário de implantação.
    // Produção 1.01 permanece na NT004 durante a convivência com os novos endpoints.
    private const PERFIS = [
        'producao' => [
            'base' => 'https://sefin.nfse.gov.br/SefinNacional',
            'xsd' => '20260209',
            'nt009' => false,
            'tpAmb' => '1',
        ],
        'homologacao' => [
            'base' => 'https://sefin.producaorestrita.nfse.gov.br/SefinNacional',
            'xsd' => '20261124',
            'nt009' => true,
            'tpAmb' => '2',
        ],
    ];

    private function perfil(): array
    {
        return self::PERFIS[$this->ambiente] ?? throw new RuntimeException('Ambiente da SEFIN inválido.');
    }

    public function __construct(private string $ambiente, private array $cert) {}

    public static function dpsId(string $cnpj, string $serie, string $numero): string
    {
        return 'DPS' . MUNICIPIO . '2' . $cnpj . str_pad($serie, 5, '0', STR_PAD_LEFT) . str_pad($numero, 15, '0', STR_PAD_LEFT);
    }

    public function dps(array $row, array $emissor, array $movimento): string
    {
        $agora = Config::agora();
        $perfil = $this->perfil();
        $nt009 = $perfil['nt009'];
        $destinatarioSeparado = $movimento['destinatario_documento'] !== '';
        if (!$nt009 && $destinatarioSeparado && $movimento['ibscbs_operacao'] === '') {
            throw new RuntimeException('Para identificar um destinatário separado neste leiaute, preencha os quatro campos de IBS/CBS no movimento.');
        }
        $xml = $this->documento('DPS');
        $inf = self::el($xml->documentElement, 'infDPS');
        $inf->setAttribute('Id', $row['dps_id']);
        self::campos($inf, [
            'tpAmb' => $this->codigoAmbiente(), 'dhEmi' => $agora->format('Y-m-d\TH:i:sP'),
            'verAplic' => 'PortalNFSe-' . VERSION, 'serie' => $row['serie'], 'nDPS' => $row['dps_numero'],
            'dCompet' => $movimento['competencia'], 'tpEmit' => '1', 'finNFSe' => $nt009 ? '0' : '', 'cLocEmi' => MUNICIPIO,
        ]);
        $prest = self::el($inf, 'prest');
        self::campos($prest, ['CNPJ' => $row['cnpj'], 'IM' => $emissor['im']]);
        self::campos(self::el($prest, 'regTrib'), [
            'opSimpNac' => $emissor['simples'], 'regApTribSN' => $emissor['apuracao'], 'regEspTrib' => $emissor['especial'],
        ]);

        self::pessoa($inf, 'toma', $movimento, 'tomador');
        if ($nt009) {
            self::el($inf, 'indDest', $destinatarioSeparado ? '1' : '0');
            if ($destinatarioSeparado) {
                self::pessoa($inf, 'dest', $movimento, 'destinatario');
            }
        }

        $serv = self::el($inf, 'serv');
        self::el(self::el($serv, 'locPrest'), 'cLocPrestacao', MUNICIPIO);
        $cServ = self::el($serv, 'cServ');
        self::campos($cServ, [
            'cTribNac' => $movimento['codigo_servico'], 'cTribMun' => $movimento['codigo_municipal'],
        ]);
        // TCCServ é uma sequência. A NT 009 moveu a descrição para depois do NBS.
        $descricao = $movimento['descricao'];
        $nbs = $movimento['nbs'];
        self::campos($cServ, $nt009
            ? ['cNBS' => $nbs, 'xDescServ' => $descricao]
            : ['xDescServ' => $descricao, 'cNBS' => $nbs]);
        self::tributos($inf, $movimento, $emissor);
        if ($movimento['ibscbs_operacao'] !== '') {
            self::ibscbs($inf, $movimento, $nt009);
        }
        $this->assinar($inf);
        return $this->validar($xml, $perfil['xsd'], 'DPS_v1.01.xsd');
    }

    private static function pessoa(DOMElement $parent, string $tag, array $movimento, string $prefixo): void
    {
        $pessoa = self::el($parent, $tag);
        $doc = $movimento[$prefixo . '_documento'];
        self::campos($pessoa, [strlen($doc) === 11 ? 'CPF' : 'CNPJ' => $doc, 'xNome' => $movimento[$prefixo . '_nome']]);
        if ($movimento[$prefixo . '_cep'] !== '') {
            $end = self::el($pessoa, 'end');
            self::campos(self::el($end, 'endNac'), ['cMun' => $movimento[$prefixo . '_municipio'], 'CEP' => $movimento[$prefixo . '_cep']]);
            self::campos($end, ['xLgr' => $movimento[$prefixo . '_logradouro'], 'nro' => $movimento[$prefixo . '_numero'],
                'xCpl' => $movimento[$prefixo . '_complemento'], 'xBairro' => $movimento[$prefixo . '_bairro']]);
        }
        self::campos($pessoa, ['fone' => $movimento[$prefixo . '_telefone'] ?? '', 'email' => $movimento[$prefixo . '_email']]);
    }

    private static function tributos(DOMElement $inf, array $move, array $emissor): void
    {
        $valores = self::el($inf, 'valores');
        self::el(self::el($valores, 'vServPrest'), 'vServ', $move['valor']);
        $trib = self::el($valores, 'trib');
        self::campos(self::el($trib, 'tribMun'), [
            'tribISSQN' => $move['iss_tributacao'], 'tpImunidade' => $move['iss_imunidade'],
            'tpRetISSQN' => $move['iss_retencao'], 'pAliq' => $move['iss_aliquota'],
        ]);
        $federais = array_filter(['vRetCP' => $move['retencao_inss'], 'vRetIRRF' => $move['retencao_irrf'], 'vRetCSLL' => $move['retencao_csll']], 'strlen');
        if ($federais) {
            self::campos(self::el($trib, 'tribFed'), $federais);
        }
        $total = self::el($trib, 'totTrib');
        if ($move['tributos_simples'] !== '') {
            if ($emissor['simples'] !== '3') {
                throw new RuntimeException('O total aproximado do Simples é aplicável ao emissor ME/EPP optante.');
            }
            self::el($total, 'pTotTribSN', $move['tributos_simples']);
        } elseif ($move['tributos_federais'] !== '') {
            self::campos(self::el($total, 'pTotTrib'), [
                'pTotTribFed' => $move['tributos_federais'], 'pTotTribEst' => $move['tributos_estaduais'], 'pTotTribMun' => $move['tributos_municipais'],
            ]);
        } elseif ($emissor['simples'] === '3') {
            throw new RuntimeException('Para ME/EPP, preencha Total aproximado do Simples (%) ou os três totais aproximados (federal, estadual e municipal) nos dados do movimento.');
        } else {
            self::el($total, 'indTotTrib', '0');
        }
    }

    private static function ibscbs(DOMElement $inf, array $move, bool $nt009): void
    {
        $group = self::el($inf, 'IBSCBS');
        self::campos($group, [
            'finNFSe' => $nt009 ? '' : '0', 'indFinal' => $move['ibscbs_consumo_pessoal'],
            'cIndOp' => $move['ibscbs_operacao'],
        ]);
        if (!$nt009) {
            $destinatarioSeparado = $move['destinatario_documento'] !== '';
            self::el($group, 'indDest', $destinatarioSeparado ? '1' : '0');
            if ($destinatarioSeparado) {
                self::pessoa($group, 'dest', $move, 'destinatario');
            }
        }
        $trib = self::el(self::el($group, 'valores'), 'trib');
        if (!$nt009) {
            $trib = self::el($trib, 'gIBSCBS');
        }
        self::campos($trib, ['CST' => $move['ibscbs_cst'], 'cClassTrib' => $move['ibscbs_classificacao']]);
    }

    public function cancelamento(array $row, string $codigo, string $motivo): string
    {
        $xml = $this->documento('pedRegEvento');
        $inf = self::el($xml->documentElement, 'infPedReg');
        $inf->setAttribute('Id', 'PRE' . $row['chave'] . '101101');
        self::campos($inf, [
            'tpAmb' => $this->codigoAmbiente(), 'verAplic' => 'PortalNFSe-' . VERSION,
            'dhEvento' => Config::agora()->format('Y-m-d\TH:i:sP'), 'CNPJAutor' => $row['cnpj'], 'chNFSe' => $row['chave'],
        ]);
        self::campos(self::el($inf, 'e101101'), ['xDesc' => 'Cancelamento de NFS-e', 'cMotivo' => $codigo, 'xMotivo' => $motivo]);
        $this->assinar($inf);
        return $this->validar($xml, $this->perfil()['xsd'], 'pedRegEvento_v1.01.xsd');
    }

    private function codigoAmbiente(): string
    {
        return $this->perfil()['tpAmb'];
    }

    private function documento(string $root): DOMDocument
    {
        if (!class_exists(DOMDocument::class) || !function_exists('openssl_sign')) {
            throw new RuntimeException('A emissão requer as extensões DOM e OpenSSL no servidor.');
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->appendChild($doc->createElementNS(self::NS, $root));
        $root->setAttribute('versao', '1.01');
        return $doc;
    }

    private static function campos(DOMElement $parent, array $campos): void
    {
        foreach ($campos as $key => $value) {
            if ($value !== '') {
                self::el($parent, $key, $value);
            }
        }
    }

    private static function el(DOMElement $parent, string $tag, ?string $value = null, string $ns = self::NS): DOMElement
    {
        $doc = $parent->ownerDocument;
        $node = $parent->appendChild($doc->createElementNS($ns, $tag));
        if ($value !== null) {
            $node->appendChild($doc->createTextNode(self::textoXml($value)));
        }
        return $node;
    }

    public static function textoXml(string $value): string
    {
        return preg_replace('/[\r\n\t]+/u', ' ', $value);
    }

    private function assinar(DOMElement $inf): void
    {
        $digest = base64_encode(hash('sha1', $inf->C14N(), true));
        $ns = self::DSIG;
        $signature = self::el($inf->parentNode, 'Signature', null, $ns);
        $signed = self::el($signature, 'SignedInfo', null, $ns);
        self::el($signed, 'CanonicalizationMethod', null, $ns)->setAttribute('Algorithm', self::C14N);
        self::el($signed, 'SignatureMethod', null, $ns)->setAttribute('Algorithm', $ns . 'rsa-sha1');
        $ref = self::el($signed, 'Reference', null, $ns);
        $ref->setAttribute('URI', '#' . $inf->getAttribute('Id'));
        $transforms = self::el($ref, 'Transforms', null, $ns);
        self::el($transforms, 'Transform', null, $ns)->setAttribute('Algorithm', $ns . 'enveloped-signature');
        self::el($transforms, 'Transform', null, $ns)->setAttribute('Algorithm', self::C14N);
        self::el($ref, 'DigestMethod', null, $ns)->setAttribute('Algorithm', $ns . 'sha1');
        self::el($ref, 'DigestValue', $digest, $ns);
        if (!@openssl_sign($signed->C14N(), $bytes, $this->cert['pkey'], OPENSSL_ALGO_SHA1)) {
            throw new RuntimeException('O servidor não conseguiu produzir a assinatura XML exigida pelo Emissor Nacional.');
        }
        self::el($signature, 'SignatureValue', base64_encode($bytes), $ns);
        $cert = preg_replace('/-----[^\r\n]+-----|\s+/', '', $this->cert['cert']);
        $x509 = self::el(self::el($signature, 'KeyInfo', null, $ns), 'X509Data', null, $ns);
        self::el($x509, 'X509Certificate', $cert, $ns);
    }

    private function validar(DOMDocument $doc, string $schema, string $name): string
    {
        $path = dirname(__DIR__) . '/schemas/' . $schema . '/' . $name;
        $contexto = ($this->ambiente === 'producao' ? 'produção' : 'homologação') . ' · ' . $schema . '/' . $name;
        if (!is_readable($path)) {
            throw new RuntimeException("Esquema XSD indisponível ($contexto). Confira os arquivos do plugin.");
        }
        $modoAnterior = libxml_use_internal_errors(true);
        $inicio = count(libxml_get_errors());
        try {
            if (!@$doc->schemaValidate($path)) {
                $erros = array_slice(libxml_get_errors(), $inicio);
                throw new RuntimeException(self::erroXsd($contexto, $erros));
            }
        } finally {
            // O buffer é compartilhado com o WordPress. Preserve erros que já estavam nele.
            if ($inicio === 0) {
                libxml_clear_errors();
            }
            libxml_use_internal_errors($modoAnterior);
        }
        $xml = $doc->saveXML($doc->documentElement);
        if (!is_string($xml)) {
            throw new RuntimeException('Não foi possível gerar o XML fiscal.');
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . $xml;
    }

    private static function erroXsd(string $contexto, array $erros): string
    {
        foreach ($erros as $erro) {
            // A mensagem bruta do libxml pode conter dados do tomador ou material do certificado.
            if (preg_match("/^Element '\\{([^}]+)\\}([A-Za-z_][A-Za-z0-9_.-]*)'/", $erro->message, $campo)
                && in_array($campo[1], [self::NS, self::DSIG], true)) {
                $orientacao = $erro->code === 1871 ? 'Confira a ordem e os campos obrigatórios do grupo.' : 'Confira o formato e os limites do campo.';
                return "Falha na validação local do XML ($contexto). Campo {$campo[2]} (libxml {$erro->code}). $orientacao";
            }
        }
        $codigo = $erros ? ' (libxml ' . $erros[0]->code . ')' : '';
        return "Não foi possível concluir a validação local do XML ($contexto)$codigo. Confira os arquivos XSD do plugin.";
    }

    public function enviar(string $xml): array
    {
        return $this->request('POST', '/nfse', ['dpsXmlGZipB64' => self::empacotar($xml)]);
    }

    public function enviarCancelamento(string $key, string $xml): array
    {
        return $this->request('POST', '/nfse/' . $key . '/eventos', ['pedidoRegistroEventoXmlGZipB64' => self::empacotar($xml)]);
    }

    public function consultarDps(string $id): array
    {
        // O prefixo pertence ao atributo Id do XML. A rota recebe as 42 posições seguintes.
        $idConsulta = str_starts_with($id, 'DPS') ? substr($id, 3) : $id;
        return $this->request('GET', '/dps/' . $idConsulta);
    }

    public function consultarNota(string $key): array
    {
        return $this->request('GET', '/nfse/' . $key);
    }

    public function consultarCancelamento(string $key): array
    {
        return $this->request('GET', '/nfse/' . $key . '/eventos/101101/1');
    }

    private static function empacotar(string $xml): string
    {
        if (!function_exists('gzencode') || ($bytes = gzencode($xml)) === false) {
            throw new RuntimeException('A emissão requer o suporte PHP a GZip.');
        }
        return base64_encode($bytes);
    }

    public static function desempacotar(mixed $payload): string
    {
        if (!is_string($payload) || !function_exists('gzdecode')) {
            throw new RuntimeException('A SEFIN não devolveu um documento XML válido.');
        }
        $gzip = base64_decode($payload, true);
        $xml = $gzip === false ? false : @gzdecode($gzip, self::MAX_RESPONSE);
        if ($xml === false || $xml === '' || str_contains($xml, "\0") || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $xml)) {
            throw new RuntimeException('Não foi possível ler o XML devolvido pela SEFIN.');
        }
        return $xml;
    }

    public static function xpath(string $xml): DOMXPath
    {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('A SEFIN devolveu um XML que não pôde ser interpretado.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', self::NS);
        $xp->registerNamespace('s', self::DSIG);
        return $xp;
    }

    public static function rejeitouDataEmissao(?string $mensagem): bool
    {
        return $mensagem !== null && str_starts_with($mensagem, 'SEFIN HTTP 400 · ') &&
            preg_match('/\bE0008\b/', $mensagem) === 1;
    }

    public static function horarioDps(?string $xml): string
    {
        if ($xml === null || $xml === '') {
            return '';
        }
        try {
            $xp = self::xpath($xml);
            return self::horarioFiscal($xp->evaluate('string(/n:DPS/n:infDPS/n:dhEmi)'));
        } catch (RuntimeException $e) {
            return '';
        }
    }

    public static function horarioFiscal(mixed $valor): string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $valor)
            ? $valor : '';
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('A comunicação com a SEFIN requer a extensão cURL.');
        }
        $base = $this->perfil()['base'];
        $file = tmpfile();
        if (!$file) {
            throw new RuntimeException('Não foi possível preparar a autenticação TLS no servidor.');
        }
        try {
            $bundle = implode("\n", array_merge([$this->cert['cert']], $this->cert['extracerts'] ?? [], [$this->cert['pkey']]));
            if (fwrite($file, $bundle) !== strlen($bundle) || !fflush($file)) {
                throw new RuntimeException('Não foi possível preparar o certificado para a conexão TLS.');
            }
            $uri = stream_get_meta_data($file)['uri'];
            $curl = curl_init($base . $path);
            $body = '';
            $args = [
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 16,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_SSLCERT => $uri, CURLOPT_SSLKEY => $uri, CURLOPT_SSLCERTTYPE => 'PEM', CURLOPT_SSLKEYTYPE => 'PEM',
                CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ];
            if ($payload !== null) {
                $args[CURLOPT_POSTFIELDS] = wp_json_encode($payload, JSON_UNESCAPED_SLASHES);
            }
            if (!curl_setopt_array($curl, $args) || curl_exec($curl) === false) {
                throw new RuntimeException('A comunicação com a SEFIN falhou (cURL ' . curl_errno($curl) . ').');
            }
            return ['http' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'dados' => json_decode($body, true, 32) ?: []];
        } finally {
            fclose($file);
        }
    }

    public static function mensagem(array $res): string
    {
        $details = [];
        $errors = $res['dados']['erros'] ?? (isset($res['dados']['erro']) ? [$res['dados']['erro']] : []);
        foreach (is_array($errors) ? array_slice($errors, 0, 8) : [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $fields = array_change_key_case($entry, CASE_LOWER);
            $msg = array_filter(array_intersect_key($fields, array_flip(['codigo', 'mensagem', 'descricao', 'complemento'])),
                static fn($value) => is_string($value) && trim($value) !== '');
            if ($msg) {
                $details[] = implode(' ', $msg);
            }
        }
        return 'SEFIN HTTP ' . $res['http'] . ($details ? ' · ' . implode(' | ', $details) : ' · Sem detalhe fiscal no retorno.');
    }
}
