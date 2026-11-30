<?php

namespace PortalNFSe;

defined('ABSPATH') || exit;

final class Atualizacao
{
    private const URI = 'https://github.com/paulommaeda/nfse';
    private const RAW = 'https://raw.githubusercontent.com/paulommaeda/nfse/main/';
    private const SLUG = 'portal-nfse-curitiba';
    private static string $plugin;

    public static function registrar(string $file): void
    {
        self::$plugin = plugin_basename($file);
        add_filter('update_plugins_github.com', [self::class, 'verificar'], 10, 3);
        add_filter('plugins_api', [self::class, 'detalhes'], 10, 3);
    }

    public static function verificar(mixed $update, array $pluginData, string $plugin): mixed
    {
        if ($plugin !== self::$plugin || ($pluginData['UpdateURI'] ?? '') !== self::URI) {
            return $update;
        }
        $version = self::versaoRemota();
        if (!$version) {
            return $update;
        }
        return [
            'id' => self::URI, 'slug' => self::SLUG, 'version' => $version,
            'url' => self::URI, 'package' => self::pacote($version), 'requires' => '6.2', 'requires_php' => '8.1',
        ];
    }

    public static function detalhes(mixed $response, string $action, mixed $args): mixed
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) {
            return $response;
        }
        $version = self::versaoRemota() ?: VERSION;
        return (object) [
            'name' => 'Portal NFS-e Curitiba', 'slug' => self::SLUG, 'version' => $version,
            'homepage' => self::URI, 'download_link' => self::pacote($version),
            'requires' => '6.2', 'requires_php' => '8.1',
            'sections' => ['description' => 'Importação de movimentos, emissão nacional de NFS-e e integração REST com ERP.',
                'changelog' => '<p>Veja a versão publicada no <a href="' . esc_url(self::URI) . '">repositório do plugin</a>.</p>'],
        ];
    }

    private static function versaoRemota(): ?string
    {
        $cacheKey = 'portal_nfse_curitiba_release';
        $cached = get_site_transient($cacheKey);
        if (is_string($cached)) {
            return $cached !== '' ? $cached : null;
        }
        $response = wp_safe_remote_get(self::RAW . 'update.json', [
            'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 4096,
            'headers' => ['Accept' => 'application/json'],
        ]);
        $json = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
            ? json_decode(wp_remote_retrieve_body($response), true, 8) : [];
        $version = $json['version'] ?? null;
        if (!is_string($version) || !preg_match('/^[0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5}$/D', $version)) {
            set_site_transient($cacheKey, '', 5 * MINUTE_IN_SECONDS);
            return null;
        }
        set_site_transient($cacheKey, $version, 5 * MINUTE_IN_SECONDS);
        return $version;
    }

    private static function pacote(string $version): string
    {
        return self::RAW . 'dist/' . self::SLUG . '-' . $version . '.zip';
    }
}
