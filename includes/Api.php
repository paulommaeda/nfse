<?php

namespace PortalNFSe;

use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

final class Api
{
    public const NAMESPACE = 'portal-nfse/v1';
    private const REF = '(?P<referencia>[A-Za-z0-9][A-Za-z0-9._:\-]{0,99})';

    public static function rotas(): void
    {
        $routes = [
            '/conexao' => ['GET', 'conexao'],
            '/movimentos' => ['POST', 'receber'],
            '/movimentos/' . self::REF => ['GET', 'consultar'],
            '/movimentos/' . self::REF . '/xml' => ['GET', 'xml'],
        ];
        foreach ($routes as $route => [$method, $callback]) {
            register_rest_route(self::NAMESPACE, $route, [
                'methods' => $method, 'callback' => [self::class, $callback], 'permission_callback' => [self::class, 'autorizar'],
            ]);
        }
    }

    public static function autorizar(WP_REST_Request $request): bool|WP_Error
    {
        if (!is_ssl()) {
            return new WP_Error('nfse_https', 'A integração requer HTTPS.', ['status' => 403]);
        }
        if (!Config::tokenValido((string) $request->get_header('X-NFSE-Token'))) {
            return new WP_Error('nfse_credencial', 'Chave de integração ausente ou inválida.', ['status' => 401]);
        }
        return true;
    }

    public static function conexao(): WP_REST_Response
    {
        $config = Config::atual();
        return self::resposta(['versao' => VERSION, 'ambiente_ativo' => $config['ambiente'], 'cnpj' => $config['cnpj'], 'municipio_ibge' => MUNICIPIO]);
    }

    public static function receber(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (strlen($request->get_body()) > Planilha::MAX_BYTES) {
            return new WP_Error('nfse_tamanho', 'O JSON pode ter até 5 MB.', ['status' => 413]);
        }
        $input = $request->get_json_params();
        if (!is_array($input) || array_diff_key($input, ['ambiente' => true, 'movimentos' => true]) || !is_array($input['movimentos'] ?? null)
            || !array_is_list($input['movimentos']) || count($input['movimentos']) < 1 || count($input['movimentos']) > Planilha::MAX_LINHAS) {
            return new WP_Error('nfse_formato', 'Envie um objeto JSON com ambiente e de 1 a 500 itens no array movimentos.', ['status' => 400]);
        }
        try {
            $ambiente = Config::ambiente($input['ambiente'] ?? '');
            $cnpj = Config::emissor($ambiente)['cnpj'];
        } catch (RuntimeException $e) {
            return new WP_Error('nfse_configuracao', $e->getMessage(), ['status' => 409]);
        }

        $resultados = [];
        $resumo = ['criado' => 0, 'ja_existia' => 0, 'conflito' => 0, 'invalido' => 0, 'falha' => 0];
        foreach ($input['movimentos'] as $i => $item) {
            $result = ['item' => $i + 1];
            if (is_array($item) && is_string($item['referencia'] ?? null)) {
                $result['referencia'] = wp_check_invalid_utf8(substr($item['referencia'], 0, 100));
            }
            try {
                if (!is_array($item) || array_is_list($item)) {
                    throw new RuntimeException('O item precisa ser um objeto JSON.');
                }
                $data = Movimento::validar($item);
            } catch (RuntimeException $e) {
                $resultados[] = $result + ['resultado' => 'invalido', 'mensagem' => $e->getMessage()];
                $resumo['invalido']++;
                continue;
            }
            try {
                $saved = Banco::importar($data, $ambiente, $cnpj, 'api');
                $resumo[$saved['resultado']]++;
                $resultados[] = $result + ['resultado' => $saved['resultado'], 'movimento' => self::status($saved['movimento'])];
            } catch (RuntimeException $e) {
                $resultados[] = $result + ['resultado' => 'falha', 'mensagem' => $e->getMessage()];
                $resumo['falha']++;
            }
        }
        return self::resposta(['ambiente' => $ambiente, 'resumo' => $resumo, 'resultados' => $resultados]);
    }

    public static function consultar(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = self::movimento($request);
        return is_wp_error($row) ? $row : self::resposta(self::status($row));
    }

    public static function xml(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = self::movimento($request);
        if (is_wp_error($row)) {
            return $row;
        }
        $evento = $request->get_param('tipo') === 'cancelamento';
        $xml = $row[$evento ? 'xml_evento' : 'xml_nfse'];
        if (!$xml) {
            return new WP_Error('nfse_xml', 'XML ainda indisponível para o movimento.', ['status' => 404]);
        }
        return self::resposta(['chave_acesso' => $row['chave'], 'tipo' => $evento ? 'cancelamento' : 'nfse',
            'nome' => ($evento ? 'cancelamento-' : 'nfse-') . $row['chave'] . '.xml', 'conteudo_base64' => base64_encode($xml)]);
    }

    private static function movimento(WP_REST_Request $request): array|WP_Error
    {
        $params = $request->get_url_params();
        $query = $request->get_query_params();
        try {
            $ambiente = Config::ambiente($query['ambiente'] ?? '');
        } catch (RuntimeException $e) {
            return new WP_Error('nfse_ambiente', $e->getMessage(), ['status' => 400]);
        }
        $row = Banco::referencia($ambiente, Config::atual()['cnpj'], $params['referencia']);
        return $row ?? new WP_Error('nfse_movimento', 'Movimento não encontrado.', ['status' => 404]);
    }

    private static function status(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'referencia' => $row['referencia'], 'cnpj_emissor' => $row['cnpj'],
            'ambiente' => $row['ambiente'], 'estado' => $row['estado'], 'origem' => $row['origem'],
            'competencia' => $row['competencia'], 'valor' => $row['valor'], 'id_dps' => $row['dps_id'],
            'numero_nfse' => $row['numero_nfse'], 'chave_acesso' => $row['chave'], 'mensagem' => $row['mensagem'],
            'xml_disponivel' => !empty($row['xml_nfse']), 'evento_cancelamento_disponivel' => !empty($row['xml_evento']),
            'atualizado_em' => str_replace(' ', 'T', $row['atualizado_em']) . 'Z',
        ];
    }

    private static function resposta(array $body): WP_REST_Response
    {
        return new WP_REST_Response($body, 200, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
