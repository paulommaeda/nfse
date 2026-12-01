<?php

namespace PortalNFSe;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use WP_User;
use ZipArchive;

defined('ABSPATH') || exit;

final class Contabilidade
{
    private const SLUG = 'contabilidade-nfse';
    private const ROTA = 'portal_nfse_contabilidade';
    private const PERFIL = 'contabilidade_nfse';
    private const PERMISSAO = 'consultar_contabilidade_nfse';
    private const INSTALACAO = 'portal_nfse_contabilidade_instalacao';
    private const POR_PAGINA = 25;
    private const LIMITE_ZIP = 32 * 1024 * 1024;

    public static function registrar(): void
    {
        add_action('init', [self::class, 'registrarRota']);
        add_filter('query_vars', static fn(array $vars): array => array_merge($vars, [self::ROTA]));
        add_action('template_redirect', [self::class, 'processar'], 0);
        add_action('admin_init', [self::class, 'redirecionarPainel']);
        add_filter('login_redirect', [self::class, 'redirecionarLogin'], 10, 3);
        add_filter('show_admin_bar', static fn(bool $show): bool => $show && !self::contaSomenteContabilidade());
    }

    public static function registrarRota(): void
    {
        add_rewrite_rule('^' . self::SLUG . '/?$', 'index.php?' . self::ROTA . '=1', 'top');
        if (get_option(self::INSTALACAO) !== '1') {
            add_role(self::PERFIL, 'Contabilidade NFS-e', ['read' => true, self::PERMISSAO => true]);
            flush_rewrite_rules(false);
            update_option(self::INSTALACAO, '1', false);
        }
    }

    public static function url(array $args = []): string
    {
        if (get_option('permalink_structure')) {
            return add_query_arg($args, home_url('/' . self::SLUG . '/'));
        }
        return add_query_arg([self::ROTA => '1'] + $args, home_url('/'));
    }

    private static function contaSomenteContabilidade(): bool
    {
        return current_user_can(self::PERMISSAO) && !current_user_can(CAPABILITY);
    }

    public static function redirecionarLogin(string $url, string $solicitada, mixed $user): string
    {
        return $user instanceof WP_User && user_can($user, self::PERMISSAO) && !user_can($user, CAPABILITY)
            ? self::url()
            : $url;
    }

    public static function redirecionarPainel(): void
    {
        if (self::contaSomenteContabilidade() && !wp_doing_ajax() && ($GLOBALS['pagenow'] ?? '') !== 'admin-post.php') {
            wp_safe_redirect(self::url());
            exit;
        }
    }

    public static function processar(): void
    {
        if (get_query_var(self::ROTA) !== '1') {
            return;
        }
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: SAMEORIGIN');
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'POST', 'HEAD'], true)) {
            header('Allow: GET, POST, HEAD');
            self::erro('Método indisponível.', 405);
        }

        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        if (!is_user_logged_in()) {
            if ($post) {
                self::erro('Entre no portal para baixar os documentos.', 403);
            }
            status_header(200);
            ContabilidadeVista::login(self::url());
            exit;
        }
        if (!current_user_can(self::PERMISSAO) && !current_user_can(CAPABILITY)) {
            self::erro('Sua conta ainda não tem acesso ao Portal da Contabilidade.', 403);
        }

        $emissor = Config::atual();
        $cnpj = $emissor['cnpj'];
        if (!is_string($cnpj) || !preg_match('/^[A-Z0-9]{12}[0-9]{2}$/D', $cnpj)) {
            self::erro('O CNPJ do emissor ainda precisa ser configurado.', 503);
        }
        try {
            $filtros = self::filtros($_GET);
        } catch (RuntimeException $e) {
            self::erro($e->getMessage(), 400);
        }

        if ($post) {
            self::download($cnpj, $filtros);
        }
        $resumo = Banco::resumoContabilidade($cnpj, $filtros);
        $paginas = max(1, (int) ceil($resumo['total'] / self::POR_PAGINA));
        $pagina = max(1, min((int) self::entrada($_GET, 'pg'), $paginas));
        $notas = Banco::notasContabilidade($cnpj, $filtros, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA);
        status_header(200);
        ContabilidadeVista::notas($emissor, $filtros, $resumo, $notas, $pagina, $paginas);
        exit;
    }

    private static function entrada(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? wp_unslash($input[$key]) : '';
    }

    private static function filtros(array $query): array
    {
        $mes = self::entrada($query, 'mes') ?: Config::agora()->format('Y-m');
        if (!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $mes)) {
            throw new RuntimeException('Selecione um mês válido.');
        }
        $data = self::entrada($query, 'data') ?: 'competencia';
        $situacao = self::entrada($query, 'situacao') ?: 'todas';
        if (!in_array($data, ['competencia', 'emissao', 'cancelamento'], true)
            || !in_array($situacao, ['todas', 'vigentes', 'canceladas'], true)) {
            throw new RuntimeException('Selecione um período e uma situação válidos.');
        }
        $inicio = new DateTimeImmutable($mes . '-01 00:00:00', Config::agora()->getTimezone());
        $fim = $inicio->modify('first day of next month');
        return [
            'mes' => $mes, 'data' => $data, 'situacao' => $situacao,
            'busca' => wp_check_invalid_utf8(substr(sanitize_text_field(self::entrada($query, 'busca')), 0, 100), true),
            'inicio' => $data === 'competencia' ? $inicio->format('Y-m-d') : $inicio->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'fim' => $data === 'competencia' ? $fim->format('Y-m-d') : $fim->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    public static function urlFiltrada(array $filtros, array $extras = []): string
    {
        return self::url($extras + array_intersect_key($filtros, array_flip(['mes', 'data', 'situacao', 'busca'])));
    }

    public static function campoRota(): void
    {
        if (!get_option('permalink_structure')) {
            printf('<input type="hidden" name="%s" value="1">', esc_attr(self::ROTA));
        }
    }

    private static function download(string $cnpj, array $filtros): never
    {
        $acao = self::entrada($_POST, 'acao');
        $id = self::entrada($_POST, 'documento');
        if (!wp_verify_nonce(self::entrada($_POST, '_wpnonce'), self::ROTA)) {
            self::erro('A sessão expirou. Atualize a página e tente novamente.', 403);
        }
        try {
            match ($acao) {
                'csv' => self::csv($cnpj, $filtros),
                'zip' => self::zip($cnpj, $filtros),
                'nota', 'evento' => self::xml($cnpj, (int) $id, $acao),
                default => self::erro('Download indisponível.', 404),
            };
        } catch (RuntimeException $e) {
            self::erro($e->getMessage(), 422);
        }
        exit;
    }

    public static function campoDownload(): void
    {
        wp_nonce_field(self::ROTA, '_wpnonce', false);
    }

    private static function xml(string $cnpj, int $id, string $tipo): void
    {
        $row = Banco::xmlContabilidade($cnpj, $id);
        $xml = $row[$tipo === 'nota' ? 'xml_nfse' : 'xml_evento'] ?? null;
        if (!$xml || !Emissao::chaveValida($row['chave'] ?? '')) {
            self::erro('Documento indisponível.', 404);
        }
        self::arquivo('application/xml; charset=UTF-8', self::nomeXml($tipo, $row['chave']), strlen($xml));
        echo $xml;
    }

    private static function csv(string $cnpj, array $filtros): void
    {
        $arquivo = tmpfile();
        if ($arquivo === false) {
            throw new RuntimeException('Não foi possível preparar o relatório.');
        }
        try {
            fwrite($arquivo, "\xEF\xBB\xBF");
            self::linhaCsv($arquivo, [
                'referencia', 'numero_nfse', 'chave_acesso', 'cnpj_emissor', 'competencia', 'data_emissao',
                'data_cancelamento', 'tomador', 'valor_servico', 'situacao',
            ]);
            foreach (Banco::exportarContabilidade($cnpj, $filtros, false) as $row) {
                self::linhaCsv($arquivo, [
                    $row['referencia'], $row['numero_nfse'], $row['chave'], $cnpj, $row['competencia'],
                    self::dataLocal($row['emitido_em']), self::dataLocal($row['cancelado_em']),
                    Banco::dados($row)['tomador_nome'] ?? '', self::decimal($row['valor']),
                    Banco::STATUS[$row['estado']],
                ]);
            }
            $tamanho = ftell($arquivo);
            rewind($arquivo);
            self::arquivo('text/csv; charset=UTF-8', 'nfse-' . $filtros['mes'] . '.csv', $tamanho ?: null);
            fpassthru($arquivo);
        } finally {
            fclose($arquivo);
        }
    }

    private static function linhaCsv($arquivo, array $valores): void
    {
        $valores = array_map(static function (mixed $valor): string {
            $texto = (string) $valor;
            return preg_match('/^[\x00-\x20]*[=+@-]|^[\t\r\n]/', $texto) ? "'" . $texto : $texto;
        }, $valores);
        if (fputcsv($arquivo, $valores, ';', '"', '') === false) {
            throw new RuntimeException('Não foi possível gravar o relatório.');
        }
    }

    private static function zip(string $cnpj, array $filtros): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('O servidor precisa da extensão ZIP do PHP para exportar em lote.');
        }
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível preparar o arquivo ZIP.');
        }
        try {
            self::criarZip($path, $cnpj, $filtros);
            $tamanho = filesize($path);
            self::arquivo('application/zip', 'xml-nfse-' . $filtros['mes'] . '.zip', $tamanho ?: null);
            ignore_user_abort(true);
            readfile($path);
        } finally {
            unlink($path);
        }
    }

    private static function criarZip(string $path, string $cnpj, array $filtros): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível abrir o arquivo ZIP.');
        }
        $bytes = 0;
        try {
            foreach (Banco::exportarContabilidade($cnpj, $filtros, true) as $row) {
                if (!Emissao::chaveValida($row['chave'])) {
                    continue;
                }
                foreach (['nota' => 'xml_nfse', 'evento' => 'xml_evento'] as $tipo => $campo) {
                    if (!$row[$campo]) {
                        continue;
                    }
                    $bytes += strlen($row[$campo]);
                    if ($bytes > self::LIMITE_ZIP) {
                        throw new RuntimeException('O lote é grande demais para um único ZIP. Restrinja os filtros ou baixe os XMLs individuais.');
                    }
                    if (!$zip->addFromString(self::nomeXml($tipo, $row['chave']), $row[$campo])) {
                        throw new RuntimeException('Não foi possível adicionar um documento ao ZIP.');
                    }
                }
            }
        } finally {
            $gravado = $zip->close();
        }
        if ($bytes === 0) {
            throw new RuntimeException('Nenhum XML disponível para os filtros selecionados.');
        }
        if (!$gravado) {
            throw new RuntimeException('Não foi possível gravar o arquivo ZIP.');
        }
    }

    private static function nomeXml(string $tipo, string $chave): string
    {
        return ($tipo === 'nota' ? 'nfse-' : 'cancelamento-') . $chave . '.xml';
    }

    public static function dataLocal(?string $data, string $formato = 'Y-m-d H:i:s'): string
    {
        return $data ? (new DateTimeImmutable($data, new DateTimeZone('UTC')))->setTimezone(Config::agora()->getTimezone())->format($formato) : '';
    }

    public static function decimal(string $valor, bool $milhar = false): string
    {
        $partes = explode('.', $valor, 2);
        $inteiro = $partes[0];
        if ($milhar) {
            $inteiro = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $inteiro);
        }
        return $inteiro . ',' . str_pad($partes[1] ?? '', 2, '0');
    }

    private static function arquivo(string $tipo, string $nome, ?int $bytes): void
    {
        status_header(200);
        header('Content-Type: ' . $tipo);
        header('Content-Disposition: attachment; filename="' . $nome . '"');
        if ($bytes !== null) {
            header('Content-Length: ' . $bytes);
        }
    }

    private static function erro(string $mensagem, int $status): never
    {
        wp_die(esc_html($mensagem) . ' <a href="' . esc_url(self::url()) . '">Voltar ao portal</a>', 'Portal da Contabilidade', ['response' => $status]);
        exit;
    }
}
