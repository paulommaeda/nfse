<?php

namespace PortalNFSe;

use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined('ABSPATH') || exit;

final class AcessoSite
{
    private const OPTION = 'portal_nfse_acesso_site';
    private const SLUG = 'entrar-nfse';
    private const ROTA = 'portal_nfse_login';
    private const CORES = ['painel' => '#193d38', 'botao' => '#087862', 'fundo' => '#ffffff'];

    public static function registrar(): void
    {
        add_action('init', [self::class, 'rota']);
        add_filter('query_vars', static fn(array $vars): array => [...$vars, self::ROTA]);
        add_action('template_redirect', [self::class, 'protegerPagina'], 30);
        add_filter('template_include', [self::class, 'templateLogin'], 99);
        add_filter('rest_pre_dispatch', [self::class, 'protegerRest'], 20, 3);
        add_filter('wp_sitemaps_enabled', static fn(bool $ativo): bool => $ativo && !self::restringirVisitante());
    }

    public static function rota(): void
    {
        add_rewrite_rule('^' . self::SLUG . '/?$', 'index.php?' . self::ROTA . '=1', 'top');
        if (!get_option('portal_nfse_acesso_rota')) {
            flush_rewrite_rules(false);
            update_option('portal_nfse_acesso_rota', '1', false);
        }
    }

    public static function obter(): array
    {
        return wp_parse_args(get_option(self::OPTION, []), ['restrito' => false, 'logo' => 0, 'excecoes' => []] + self::CORES);
    }

    public static function salvar(array $entrada): void
    {
        $logo = absint(self::texto($entrada, 'logo'));
        if ($logo && !wp_attachment_is_image($logo)) {
            throw new RuntimeException('Selecione uma imagem válida na biblioteca de mídia.');
        }
        $dados = ['restrito' => self::texto($entrada, 'restrito') === '1', 'logo' => $logo];
        foreach (self::CORES as $campo => $padrao) {
            $cor = sanitize_hex_color(self::texto($entrada, $campo));
            if (!$cor || strlen($cor) !== 7) {
                throw new RuntimeException('Selecione cores válidas para a tela de login.');
            }
            $dados[$campo] = $cor;
        }
        $excecoes = [];
        foreach (preg_split('/\R/', self::texto($entrada, 'excecoes')) ?: [] as $linha) {
            $linha = trim($linha);
            if ($linha === '') {
                continue;
            }
            if (!preg_match('~^/[a-zA-Z0-9_./%-]+$~D', $linha) || str_contains($linha, '//') || str_contains($linha, '..')) {
                throw new RuntimeException('Use caminhos internos, um por linha, como /acesso-sso/.');
            }
            $excecoes[] = rtrim($linha, '/');
        }
        $dados['excecoes'] = array_values(array_unique($excecoes));
        update_option(self::OPTION, $dados, false);
    }

    public static function url(array $args = []): string
    {
        $args = array_map('rawurlencode', $args);
        return get_option('permalink_structure')
            ? add_query_arg($args, home_url('/' . self::SLUG . '/'))
            : add_query_arg([self::ROTA => '1'] + $args, home_url('/'));
    }

    private static function rotaLogin(): bool
    {
        return get_query_var(self::ROTA) === '1';
    }

    private static function restringirVisitante(): bool
    {
        return !is_user_logged_in() && (bool) self::obter()['restrito'];
    }

    public static function protegerPagina(): void
    {
        if (!self::restringirVisitante() || self::rotaLogin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        $uri = wp_unslash(self::texto($_SERVER, 'REQUEST_URI'));
        $path = self::caminho($uri);
        if (in_array($path, self::obter()['excecoes'], true) || !apply_filters('portal_nfse_restringir_pagina', true, $path)) {
            return;
        }
        self::semCache();
        if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)
            && wp_safe_redirect(self::url(['destino' => self::destino($uri)]))) {
            exit;
        }
        wp_die('Entre no site para continuar.', 'Acesso restrito', ['response' => 401]);
    }

    public static function protegerRest(mixed $resultado, WP_REST_Server $servidor, WP_REST_Request $pedido): mixed
    {
        if (is_wp_error($resultado) || !self::restringirVisitante()) {
            return $resultado;
        }
        $conteudo = (bool) preg_match('~^/(?:wp/v2|oembed/1\.0)(?:/|$)~', $pedido->get_route());
        if (!apply_filters('portal_nfse_restringir_rota_rest', $conteudo, $pedido)) {
            return $resultado;
        }
        self::semCache();
        return new WP_Error('portal_nfse_site_restrito', 'Entre no site para consultar o conteúdo.', ['status' => 401]);
    }

    public static function templateLogin(string $template): string
    {
        return self::rotaLogin() ? __DIR__ . '/views/acesso-site.php' : $template;
    }

    public static function login(string $destino = ''): void
    {
        self::semCache();
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: no-referrer');
        status_header(200);
        header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
        $destino = self::destino($destino ?: wp_unslash(self::texto($_GET, 'destino')));
        $previa = current_user_can(CAPABILITY) && self::texto($_GET, 'previa') === '1';
        $config = self::obter();
        $titulo = Config::atual()['nome'] ?: get_bloginfo('name');
        $logo = self::logo((int) $config['logo']);
        $estilo = self::estilo($config);
        $css = plugins_url('assets/acesso-site.css', dirname(__DIR__) . '/portal-nfse-curitiba.php');
        include __DIR__ . '/views/login.php';
    }

    public static function logo(int $id): string
    {
        return $id > 0 ? (string) wp_get_attachment_image_url($id, 'medium') : '';
    }

    private static function estilo(array $config): string
    {
        $cores = [];
        foreach (self::CORES as $campo => $padrao) {
            $cor = sanitize_hex_color($config[$campo]);
            $cor = $cor && strlen($cor) === 7 ? $cor : $padrao;
            $cores[] = '--nfse-' . $campo . ':' . $cor;
            $cores[] = '--nfse-' . $campo . '-texto:' . self::contraste($cor);
        }
        return implode(';', $cores);
    }

    private static function contraste(string $cor): string
    {
        [$r, $g, $b] = array_map(static function (string $canal): float {
            $nivel = hexdec($canal) / 255;
            return $nivel <= 0.04045 ? $nivel / 12.92 : (($nivel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($cor, 1), 2));
        return ($r * 0.2126 + $g * 0.7152 + $b * 0.0722) > 0.179 ? '#000000' : '#ffffff';
    }

    private static function caminho(string $uri): string
    {
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        return rtrim($path, '/');
    }

    private static function destino(string $url): string
    {
        $home = home_url('/');
        if ($url === '' || str_contains($url, '\\')) {
            return $home;
        }
        $safe = wp_validate_redirect($url, $home);
        $host = wp_parse_url($safe, PHP_URL_HOST);
        if (($host !== null && ($host !== wp_parse_url($home, PHP_URL_HOST)
                || wp_parse_url($safe, PHP_URL_PORT) !== wp_parse_url($home, PHP_URL_PORT)))
            || ($host === null && !str_starts_with($safe, '/'))
            || self::caminho($safe) === '/' . self::SLUG
            || str_contains((string) wp_parse_url($safe, PHP_URL_QUERY), self::ROTA . '=')) {
            return $home;
        }
        return $safe;
    }

    private static function texto(array $origem, string $campo): string
    {
        return is_string($origem[$campo] ?? null) ? $origem[$campo] : '';
    }

    private static function semCache(): void
    {
        nocache_headers();
        header('Cache-Control: private, no-store, max-age=0');
    }

    public static function rodape(): void
    {
        ?>
        <footer class="nfse-assinatura">
            <a href="https://paulomaeda.com" target="_blank" rel="noopener noreferrer">Desenvolvido por Paulo Maeda</a>
            <span aria-hidden="true">·</span> <span>Versão <?php echo esc_html(VERSION); ?></span>
        </footer>
        <?php
    }
}
