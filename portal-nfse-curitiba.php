<?php
/**
 * Plugin Name: Portal NFS-e Curitiba
 * Description: Importação de movimentos fiscais, emissão nacional de NFS-e e integração REST com ERP.
 * Version: 1.2.5
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Update URI: https://github.com/paulommaeda/nfse
 * Author: Portal NFS-e Curitiba
 * Text Domain: portal-nfse-curitiba
 */

namespace PortalNFSe;

defined('ABSPATH') || exit;

const VERSION = '1.2.5';
const MUNICIPIO = '4106902';
const CAPABILITY = 'manage_options';

foreach (['Config', 'Movimento', 'Planilha', 'Banco', 'Marcacao', 'Sefin', 'Emissao', 'Api', 'Admin', 'Atualizacao', 'AcessoSite', 'Contabilidade', 'ContabilidadeVista'] as $class) {
    require_once __DIR__ . '/includes/' . $class . '.php';
}

register_activation_hook(__FILE__, [Banco::class, 'instalar']);
add_action('plugins_loaded', [Banco::class, 'atualizar']);
add_action('rest_api_init', [Api::class, 'rotas']);
Admin::registrar(__FILE__);
Atualizacao::registrar(__FILE__);
Contabilidade::registrar();
AcessoSite::registrar();
