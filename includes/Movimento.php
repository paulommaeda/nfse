<?php

namespace PortalNFSe;

use RuntimeException;

defined('ABSPATH') || exit;

final class Movimento
{
    public const OBRIGATORIOS = ['referencia', 'competencia', 'tomador_documento', 'tomador_nome', 'valor', 'descricao', 'codigo_servico'];
    public const CAMPOS_DESTINATARIO = [
        'destinatario_documento' => 'CPF/CNPJ do destinatário', 'destinatario_nome' => 'Nome do destinatário',
        'destinatario_municipio' => 'Código IBGE do endereço do destinatário', 'destinatario_cep' => 'CEP do destinatário',
        'destinatario_logradouro' => 'Logradouro do destinatário', 'destinatario_numero' => 'Número do endereço do destinatário',
        'destinatario_bairro' => 'Bairro do destinatário', 'destinatario_complemento' => 'Complemento do destinatário',
        'destinatario_telefone' => 'Telefone do destinatário (com DDD)', 'destinatario_email' => 'E-mail do destinatário',
    ];
    public const LIMITES = [
        'descricao' => 2000, 'tomador_logradouro' => 255, 'tomador_numero' => 60, 'tomador_bairro' => 60,
        'tomador_complemento' => 156, 'tomador_email' => 80, 'destinatario_logradouro' => 255,
        'destinatario_numero' => 60, 'destinatario_bairro' => 60, 'destinatario_complemento' => 156,
        'destinatario_email' => 80,
    ];
    public const CAMPOS = [
        'referencia' => 'Referência externa', 'competencia' => 'Data de competência',
        'tomador_documento' => 'CPF/CNPJ do tomador', 'tomador_nome' => 'Nome do tomador',
        'valor' => 'Valor do serviço', 'descricao' => 'Descrição do serviço', 'codigo_servico' => 'Código nacional do serviço',
        'codigo_municipal' => 'Código tributário municipal', 'nbs' => 'Código NBS', 'tomador_email' => 'E-mail do tomador',
        'tomador_municipio' => 'Código IBGE do endereço', 'tomador_cep' => 'CEP', 'tomador_logradouro' => 'Logradouro',
        'tomador_numero' => 'Número', 'tomador_bairro' => 'Bairro', 'tomador_complemento' => 'Complemento',
        'iss_tributacao' => 'Tributação ISS (1 tributável, 2 imunidade, 4 não incidência)',
        'iss_imunidade' => 'Tipo de imunidade do ISS (0 a 5)', 'iss_retencao' => 'Retenção ISS (1 não, 2 pelo tomador)',
        'iss_aliquota' => 'Alíquota do ISS (%)', 'retencao_inss' => 'INSS retido', 'retencao_irrf' => 'IRRF retido',
        'retencao_csll' => 'CSLL retida', 'tributos_simples' => 'Total aproximado do Simples (%)',
        'tributos_federais' => 'Total aproximado federal (%)', 'tributos_estaduais' => 'Total aproximado estadual (%)',
        'tributos_municipais' => 'Total aproximado municipal (%)', 'ibscbs_operacao' => 'Indicador da operação IBS/CBS',
        'ibscbs_cst' => 'CST de IBS/CBS', 'ibscbs_classificacao' => 'Classificação tributária IBS/CBS',
        'ibscbs_consumo_pessoal' => 'Uso ou consumo pessoal IBS/CBS (0 não, 1 sim)',
    ] + self::CAMPOS_DESTINATARIO;

    public static function validar(array $data): array
    {
        if (array_diff_key($data, self::CAMPOS)) {
            throw new RuntimeException('Campo desconhecido no movimento. Confira o modelo ou o contrato da API.');
        }
        $out = [];
        foreach (self::CAMPOS as $campo => $label) {
            $out[$campo] = self::texto($data[$campo] ?? '', self::LIMITES[$campo] ?? 150, $label, in_array($campo, self::OBRIGATORIOS, true));
        }
        $out['referencia'] = self::referencia($out['referencia']);
        $out['competencia'] = self::data($out['competencia']);
        $out['tomador_documento'] = self::documento($out['tomador_documento']);
        $out['valor'] = self::decimal($out['valor'], 15, 'Valor do serviço');
        if ($out['valor'] === '0.00') {
            throw new RuntimeException('O valor do serviço precisa ser maior que zero.');
        }
        $out['codigo_servico'] = self::opcao(str_replace('.', '', $out['codigo_servico']), '/^[0-9]{6}$/D', 'Código nacional do serviço (6 dígitos)');
        $out['codigo_municipal'] = self::opcao($out['codigo_municipal'], '/^[0-9]{3}$/D', 'Código tributário municipal (3 dígitos)', false);
        $out['nbs'] = self::opcao(str_replace('.', '', $out['nbs']), '/^[0-9]{9}$/D', 'Código NBS (9 dígitos)', false);
        if ($out['tomador_email'] !== '' && !is_email($out['tomador_email'])) {
            throw new RuntimeException('E-mail do tomador inválido.');
        }
        self::validarEndereco($out, 'tomador');
        self::validarDestinatario($out);
        $out['iss_tributacao'] = self::opcao($out['iss_tributacao'] ?: '1', '/^[124]$/D', 'Tributação ISS');
        $out['iss_retencao'] = self::opcao($out['iss_retencao'] ?: '1', '/^[12]$/D', 'Retenção ISS');
        $out['iss_imunidade'] = self::opcao($out['iss_imunidade'], '/^[0-5]$/D', 'Tipo de imunidade do ISS', $out['iss_tributacao'] === '2');
        if ($out['iss_tributacao'] !== '1' && ($out['iss_retencao'] !== '1' || $out['iss_aliquota'] !== '')) {
            throw new RuntimeException('Imunidade e não incidência exigem ISS sem retenção e sem alíquota informada.');
        }
        if ($out['iss_tributacao'] !== '2' && $out['iss_imunidade'] !== '') {
            throw new RuntimeException('Preencha o tipo de imunidade somente para ISS imune.');
        }
        foreach (['iss_aliquota' => 1, 'retencao_inss' => 15, 'retencao_irrf' => 15, 'retencao_csll' => 15,
            'tributos_simples' => 2, 'tributos_federais' => 3, 'tributos_estaduais' => 3, 'tributos_municipais' => 3] as $field => $digits) {
            if ($out[$field] !== '') {
                $out[$field] = self::decimal($out[$field], $digits, self::CAMPOS[$field]);
                if ($digits < 15 && (float) $out[$field] > 100) {
                    throw new RuntimeException(self::CAMPOS[$field] . ' deve ser de até 100%.');
                }
            }
        }
        $percentuais = array_filter(array_intersect_key($out, array_flip(['tributos_federais', 'tributos_estaduais', 'tributos_municipais'])), 'strlen');
        if ($percentuais && (count($percentuais) !== 3 || $out['tributos_simples'] !== '')) {
            throw new RuntimeException('Preencha os três totais aproximados ou apenas o total do Simples.');
        }
        $ibscbs = ['ibscbs_operacao' => 6, 'ibscbs_cst' => 3, 'ibscbs_classificacao' => 6];
        $temIbscbs = (bool) array_filter(array_intersect_key($out, $ibscbs + ['ibscbs_consumo_pessoal' => 1]), 'strlen');
        if ($temIbscbs) {
            foreach ($ibscbs as $field => $size) {
                $out[$field] = self::opcao($out[$field], '/^[0-9]{' . $size . '}$/D', self::CAMPOS[$field]);
            }
            $out['ibscbs_consumo_pessoal'] = self::opcao($out['ibscbs_consumo_pessoal'], '/^[01]$/D', self::CAMPOS['ibscbs_consumo_pessoal']);
        }
        return $out;
    }

    private static function validarDestinatario(array &$data): void
    {
        if (!array_filter(array_intersect_key($data, self::CAMPOS_DESTINATARIO), 'strlen')) {
            return;
        }
        if ($data['destinatario_documento'] === '' || $data['destinatario_nome'] === '') {
            throw new RuntimeException('Preencha o CPF/CNPJ e o nome do destinatário.');
        }
        $data['destinatario_documento'] = self::documento($data['destinatario_documento']);
        if ($data['destinatario_documento'] === $data['tomador_documento']) {
            throw new RuntimeException('Identifique o destinatário pelo seu próprio CPF/CNPJ. Quando for o mesmo tomador, deixe os campos do destinatário em branco.');
        }
        if ($data['destinatario_email'] !== '' && !is_email($data['destinatario_email'])) {
            throw new RuntimeException('E-mail do destinatário inválido.');
        }
        $phone = str_replace([' ', '(', ')', '+', '-', '.'], '', $data['destinatario_telefone']);
        $data['destinatario_telefone'] = self::opcao($phone, '/^[0-9]{6,20}$/D', 'Telefone do destinatário', $data['destinatario_telefone'] !== '');
        self::validarEndereco($data, 'destinatario');
    }

    private static function validarEndereco(array &$data, string $prefixo): void
    {
        $campos = array_map(static fn($campo) => $prefixo . '_' . $campo, ['municipio', 'cep', 'logradouro', 'numero', 'bairro']);
        $endereco = array_filter(array_intersect_key($data, array_flip(array_merge($campos, [$prefixo . '_complemento']))), 'strlen');
        if (!$endereco) {
            return;
        }
        foreach ($campos as $field) {
            if ($data[$field] === '') {
                throw new RuntimeException('Complete o endereço. Falta ' . self::CAMPOS[$field] . '.');
            }
        }
        $municipio = $prefixo . '_municipio';
        $cep = $prefixo . '_cep';
        $data[$municipio] = self::opcao($data[$municipio], '/^[1-9][0-9]{6}$/D', self::CAMPOS[$municipio] . ' (7 dígitos)');
        $data[$cep] = self::opcao(str_replace('-', '', $data[$cep]), '/^[0-9]{8}$/D', self::CAMPOS[$cep] . ' (8 dígitos)');
    }

    public static function referencia(string $value): string
    {
        return self::opcao($value, '/^[a-z0-9][a-z0-9._:\-]{0,99}$/iD', 'Referência externa');
    }

    public static function texto(mixed $value, int $max, string $label, bool $required = true): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new RuntimeException($label . ' deve ser texto ou número.');
        }
        $value = trim((string) $value);
        if ($required && $value === '') {
            throw new RuntimeException('Preencha ' . $label . '.');
        }
        if (!preg_match('//u', $value) || preg_match('/[^\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}\t\r\n]/u', $value)) {
            throw new RuntimeException($label . ' tem caracteres inválidos.');
        }
        if (preg_match_all('/./us', $value) > $max) {
            throw new RuntimeException($label . ' deve ter até ' . $max . ' caracteres.');
        }
        return $value;
    }

    public static function opcao(mixed $value, string $pattern, string $label, bool $required = true): string
    {
        $value = self::texto($value, 150, $label, $required);
        if ($value !== '' && !preg_match($pattern, $value)) {
            throw new RuntimeException($label . ' inválido.');
        }
        return $value;
    }

    public static function documento(mixed $value): string
    {
        $doc = strtoupper(str_replace(['.', '/', '-', ' '], '', self::texto($value, 30, 'CPF/CNPJ')));
        if (preg_match('/^[0-9]{11}$/D', $doc) && !preg_match('/^(.)\1+$/D', $doc)) {
            for ($pos = 9; $pos < 11; $pos++) {
                $sum = 0;
                for ($i = 0; $i < $pos; $i++) {
                    $sum += (int) $doc[$i] * ($pos + 1 - $i);
                }
                if ((int) $doc[$pos] !== (($sum * 10) % 11) % 10) {
                    throw new RuntimeException('CPF inválido.');
                }
            }
            return $doc;
        }
        if (preg_match('/^[A-Z0-9]{12}[0-9]{2}$/D', $doc) && !preg_match('/^(.)\1+$/D', $doc)) {
            for ($pos = 12; $pos < 14; $pos++) {
                $sum = 0;
                for ($i = 0; $i < $pos; $i++) {
                    $sum += (ord($doc[$i]) - 48) * (($pos - $i - 1) % 8 + 2);
                }
                $remainder = $sum % 11;
                if ((int) $doc[$pos] !== ($remainder < 2 ? 0 : 11 - $remainder)) {
                    throw new RuntimeException('CNPJ inválido.');
                }
            }
            return $doc;
        }
        throw new RuntimeException('CPF ou CNPJ inválido. Preserve os zeros à esquerda na planilha.');
    }

    public static function data(string $value): string
    {
        if (preg_match('~^(\d{2})/(\d{2})/(\d{4})$~D', $value, $m)) {
            $value = $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        if (!preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/D', $value, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $value > Config::agora()->format('Y-m-d')) {
            throw new RuntimeException('Competência inválida. Use uma data atual ou anterior em DD/MM/AAAA ou AAAA-MM-DD.');
        }
        return $value;
    }

    private static function decimal(string $value, int $digits, string $label): string
    {
        if (preg_match('/^[0-9]{1,3}(?:\.[0-9]{3})+,\d{1,2}$/D', $value)) {
            $value = str_replace('.', '', $value);
        }
        $value = str_replace(',', '.', $value);
        if (!preg_match('/^(\d{1,' . $digits . '})(?:\.(\d{1,2}))?$/D', $value, $m)) {
            throw new RuntimeException($label . ' inválido. Use um número com até duas casas decimais.');
        }
        return ((string) (int) $m[1]) . '.' . str_pad($m[2] ?? '', 2, '0');
    }
}
