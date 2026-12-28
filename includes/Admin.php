<?php

namespace PortalNFSe;

use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;

final class Admin
{
    private const SLUG = 'portal-nfse-curitiba';
    private const POST = 'portal_nfse_curitiba';
    private const AJAX = 'portal_nfse_acao';
    private static string $file;

    public static function registrar(string $file): void
    {
        self::$file = $file;
        add_action('admin_menu', static function (): void {
            add_menu_page('Portal NFS-e', 'Portal NFS-e', CAPABILITY, self::SLUG, [self::class, 'pagina'], 'dashicons-media-spreadsheet', 58);
        });
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_post_' . self::POST, [self::class, 'post']);
        add_action('wp_ajax_' . self::AJAX, [self::class, 'ajax']);
    }

    public static function assets(string $screen): void
    {
        if ($screen !== 'toplevel_page_' . self::SLUG) {
            return;
        }
        wp_enqueue_style(self::SLUG, plugins_url('assets/admin.css', self::$file), [], VERSION);
        wp_enqueue_script(self::SLUG, plugins_url('assets/admin.js', self::$file), [], VERSION, true);
        wp_localize_script(self::SLUG, 'portalNFSe', [
            'url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce(self::AJAX), 'action' => self::AJAX,
        ]);
        if (self::query('view') === 'acesso') {
            wp_enqueue_media();
            wp_enqueue_script(self::SLUG . '-acesso', plugins_url('assets/acesso-admin.js', self::$file), ['media-editor'], VERSION, true);
        }
    }

    public static function pagina(): void
    {
        self::permissao();
        $view = sanitize_key(self::query('view'));
        $tabs = ['fila' => 'Movimentos', 'importar' => 'Importar planilha', 'marcacao' => 'Marcar para emissão',
            'config' => 'Configurações', 'integracao' => 'API do ERP', 'acesso' => 'Acesso do site'];
        $view = isset($tabs[$view]) ? $view : 'fila';
        $config = Config::atual();
        $message = self::lerMensagem();
        ?>
        <div class="wrap nfse-wrap">
            <header class="nfse-header">
                <div><h1>Portal NFS-e</h1><p>Emissão de notas fiscais de serviço em Curitiba</p></div>
                <div>
                    <?php self::ambienteBadge($config['ambiente']); ?>
                    <a class="button" href="<?php echo esc_url(Contabilidade::url()); ?>">Portal da Contabilidade</a>
                </div>
            </header>
            <nav class="nfse-tabs" aria-label="Áreas do Portal NFS-e">
                <?php foreach ($tabs as $key => $name): ?>
                    <a href="<?php echo esc_url(self::url($key)); ?>" <?php echo $key === $view ? 'aria-current="page"' : ''; ?>><?php echo esc_html($name); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($message): ?>
                <div class="notice <?php echo empty($message['erro']) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($message['texto']); ?></p></div>
            <?php endif; ?>
            <?php if (!in_array($view, ['config', 'acesso'], true) && $config['cnpj'] === ''): ?>
                <div class="notice notice-warning"><p>Cadastre o emissor para começar. <a href="<?php echo esc_url(self::url('config')); ?>">Configurar emissor</a></p></div>
            <?php endif; ?>
            <?php
            match ($view) {
                'config' => self::configuracoes($config),
                'importar' => self::importacao($config, $message['linhas'] ?? []),
                'marcacao' => self::marcacao($config, $message),
                'integracao' => self::integracao(),
                'acesso' => self::acessoSite(),
                default => self::query('movimento') !== '' ? self::detalhe(absint(self::query('movimento')), $config) : self::fila($config),
            };
            ?>
        </div>
        <?php
    }

    private static function acessoSite(): void
    {
        $config = AcessoSite::obter();
        $logo = AcessoSite::logo((int) $config['logo']);
        ?>
        <section class="nfse-card">
            <div class="nfse-card-header">
                <h2>Acesso do site</h2>
                <a class="button" href="<?php echo esc_url(AcessoSite::url(['previa' => '1'])); ?>" target="_blank" rel="noopener">Prévia do login</a>
            </div>
            <?php self::form('acesso'); ?>
                <p><label><input type="checkbox" name="restrito" value="1" <?php checked($config['restrito']); ?>> Restringir o site a usuários conectados</label></p>
                <p class="description">Ao ativar, visitantes são encaminhados para o login. A integração com o ERP usa sua própria autenticação.</p>
                <?php if (get_option('users_can_register')): ?>
                    <p class="description">O cadastro público do WordPress está ativo. Confira quem pode criar contas antes de restringir o site.</p>
                <?php endif; ?>
                <h3>Identidade da tela de login</h3>
                <input type="hidden" name="logo" id="nfse-acesso-logo" value="<?php echo esc_attr($config['logo']); ?>">
                <img id="nfse-acesso-logo-preview" <?php if ($logo): ?>src="<?php echo esc_url($logo); ?>"<?php else: ?>hidden<?php endif; ?> alt="Prévia da logo" style="max-width:180px;max-height:75px;width:auto;height:auto">
                <p>
                    <button type="button" class="button" id="nfse-acesso-logo-escolher">Selecionar logo</button>
                    <button type="button" class="button" id="nfse-acesso-logo-remover" <?php if (!$logo): ?>hidden<?php endif; ?>>Remover logo</button>
                </p>
                <div class="nfse-fields">
                    <?php foreach (['painel' => 'Painel da marca', 'fundo' => 'Fundo do formulário', 'botao' => 'Botão de entrar'] as $campo => $rotulo): ?>
                        <label class="nfse-field"><?php echo esc_html($rotulo); ?>
                            <input type="color" name="<?php echo esc_attr($campo); ?>" value="<?php echo esc_attr($config[$campo]); ?>">
                        </label>
                    <?php endforeach; ?>
                </div>
                <details>
                    <summary>Exceções para integrações de acesso</summary>
                    <p class="description">Informe apenas os caminhos públicos que outro plugin precisa receber, um por linha. Exemplo: <code>/acesso-sso/</code>.</p>
                    <label class="nfse-field">Caminhos públicos
                        <textarea name="excecoes" rows="4" placeholder="/acesso-sso/"><?php echo esc_textarea(implode("\n", $config['excecoes'])); ?></textarea>
                    </label>
                </details>
                <?php submit_button('Salvar acesso do site'); ?>
            </form>
        </section>
        <?php
    }

    private static function configuracoes(array $config): void
    {
        $cert = Config::certificadoInfo();
        ?>
        <div class="nfse-settings">
            <section class="nfse-card">
                <h2>Prestador de serviços</h2>
                <p>Município emissor e local da prestação configurados para Curitiba (IBGE 4106902).</p>
                <?php self::form('config'); ?>
                    <div class="nfse-fields">
                        <?php self::campo('cnpj', 'CNPJ', $config['cnpj'], true, 30); ?>
                        <?php self::campo('nome', 'Razão social', $config['nome'], true); ?>
                        <?php self::campo('im', 'Inscrição municipal sem pontuação', $config['im'], false, 15); ?>
                        <?php self::campo('serie', 'Série própria da DPS (1 a 49999)', $config['serie'], true, 5); ?>
                        <?php self::campo('inicio', 'Número inicial de referência da DPS', $config['inicio'], true, 15); ?>
                        <?php self::select('simples', 'Opção pelo Simples Nacional', $config['simples'], ['' => 'Selecione', 1 => 'Não optante', 2 => 'MEI', 3 => 'ME/EPP optante'], true); ?>
                        <?php self::select('apuracao', 'Apuração para ME/EPP optante', $config['apuracao'], ['' => 'Selecione quando aplicável', 1 => 'Federais e ISS pelo Simples', 2 => 'Federais pelo Simples e ISS fora do Simples', 3 => 'Federais e ISS fora do Simples']); ?>
                        <?php self::select('especial', 'Regime especial', $config['especial'], [0 => 'Nenhum', 1 => 'Ato cooperado', 2 => 'Estimativa', 3 => 'Microempresa municipal', 4 => 'Notário ou registrador', 5 => 'Profissional autônomo', 6 => 'Sociedade de profissionais', 9 => 'Outros']); ?>
                        <?php self::select('ambiente', 'Ambiente ativo', $config['ambiente'], ['homologacao' => 'Homologação', 'producao' => 'Produção']); ?>
                    </div>
                    <p class="description">Reserve uma série exclusiva para esta integração. O número atribuído a cada movimento é o ID da fila somado ao número inicial menos um. A sequência pode ter intervalos.</p>
                    <p><label><input type="checkbox" name="producao" value="1" <?php checked($config['producao']); ?>> Autorizar operações fiscais no ambiente de produção</label></p>
                    <?php submit_button('Salvar emissor'); ?>
                </form>
            </section>
            <section class="nfse-card">
                <h2>Certificado digital A1</h2>
                <?php if ($cert && $cert['cnpj'] === $config['cnpj']): ?>
                    <p>Certificado cadastrado para <strong><?php echo esc_html($cert['cnpj']); ?></strong>. Validade até <?php echo esc_html(wp_date('d/m/Y H:i', (int) $cert['expira'], Config::agora()->getTimezone())); ?>.</p>
                <?php else: ?>
                    <p>Cadastre o A1 do emissor para assinar os documentos e autenticar a comunicação com a SEFIN.</p>
                <?php endif; ?>
                <?php self::form('certificado', 0, true); ?>
                    <div class="nfse-fields">
                        <label class="nfse-field">Arquivo PFX/P12 <input type="file" name="certificado" accept=".pfx,.p12" required></label>
                        <label class="nfse-field">Senha do certificado <input type="password" name="senha" autocomplete="new-password"></label>
                    </div>
                    <?php submit_button($cert ? 'Substituir certificado' : 'Salvar certificado'); ?>
                </form>
                <?php if ($cert && $cert['cnpj'] === $config['cnpj']): ?>
                    <?php self::form('testar'); ?><button class="button">Testar conexão com a SEFIN</button></form>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    private static function importacao(array $config, array $linhas): void
    {
        ?>
        <section class="nfse-card">
            <h2>Enviar movimentos fiscais</h2>
            <p>Os movimentos entram em revisão no ambiente ativo. Arquivos XLSX ou CSV de até 5 MB e 500 movimentos por envio.</p>
            <p><a class="button" href="<?php echo esc_url(plugins_url('assets/modelo-movimentos-nfse.xlsx', self::$file)); ?>" download>Baixar modelo Excel</a>
                <a class="button" href="<?php echo esc_url(plugins_url('assets/modelo-movimentos-nfse.csv', self::$file)); ?>" download>Baixar modelo CSV</a></p>
            <?php self::form('importar', 0, true); ?>
                <label class="nfse-field">Planilha de movimentos <input type="file" name="planilha" accept=".xlsx,.csv" required></label>
                <input type="hidden" name="ambiente" value="<?php echo esc_attr($config['ambiente']); ?>">
                <?php submit_button('Importar para revisão', 'primary', 'submit', true, $config['cnpj'] ? [] : ['disabled' => 'disabled']); ?>
            </form>
        </section>
        <?php self::resultadoImportacao($linhas, 'Resultado da importação');
    }

    private static function marcacao(array $config, array $message): void
    {
        $filtros = $message['filtros'] ?? [];
        $env = $filtros['ambiente'] ?? self::query('ambiente');
        $env = in_array($env, ['producao', 'homologacao'], true) ? $env : $config['ambiente'];
        $mes = $filtros['competencia'] ?? self::periodoFila()['competencia'] ?? Config::agora()->format('Y-m');
        ?>
        <section class="nfse-card">
            <h2>Marcar movimentos para emissão</h2>
            <p>Envie a planilha de conciliação ou um arquivo com a coluna <strong>Referência</strong>. O portal procura as referências entre os movimentos existentes do ambiente e da competência selecionados.</p>
            <p>A marcação prepara a fila. Para transmitir, use <strong>Emitir selecionados</strong> em Movimentos.</p>
            <?php self::form('marcacao', 0, true); ?>
                <div class="nfse-fields">
                    <?php self::select('ambiente', 'Ambiente', $env, ['homologacao' => 'Homologação', 'producao' => 'Produção'], true); ?>
                    <label class="nfse-field">Competência
                        <input type="month" name="competencia" value="<?php echo esc_attr($mes); ?>" placeholder="AAAA-MM" pattern="20[0-9]{2}-(0[1-9]|1[0-2])" required>
                    </label>
                    <label class="nfse-field nfse-wide">Planilha de referências <input type="file" name="planilha" accept=".xlsx,.csv" required></label>
                </div>
                <?php submit_button('Importar e marcar', 'primary', 'submit', true, $config['cnpj'] ? [] : ['disabled' => 'disabled']); ?>
            </form>
            <?php if ($filtros): ?>
                <a class="button" href="<?php echo esc_url(self::url('fila', $filtros + ['a_emitir' => '1'])); ?>">Ver movimentos a emitir</a>
            <?php endif; ?>
        </section>
        <?php self::resultadoImportacao($message['linhas'] ?? [], 'Resultado da marcação');
    }

    private static function resultadoImportacao(array $linhas, string $titulo): void
    {
        ?>
        <?php if ($linhas): ?>
            <section class="nfse-card">
                <h2><?php echo esc_html($titulo); ?></h2>
                <div class="nfse-overflow"><table class="widefat striped">
                    <thead><tr><th>Linha</th><th>Referência</th><th>Resultado</th></tr></thead>
                    <tbody><?php foreach ($linhas as $item): ?>
                        <tr><td><?php echo esc_html($item['linha']); ?></td><td>
                            <?php if (!empty($item['id'])): ?><a href="<?php echo esc_url(self::url('fila', ['movimento' => $item['id']])); ?>"><?php echo esc_html($item['ref']); ?></a>
                            <?php else: echo esc_html($item['ref']); endif; ?>
                        </td><td><?php echo esc_html($item['mensagem']); ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            </section>
        <?php endif; ?>
        <?php
    }

    private static function integracao(): void
    {
        $base = rest_url(Api::NAMESPACE . '/');
        ?>
        <section class="nfse-card">
            <h2>Conexão do ERP</h2>
            <p>Use HTTPS e envie a chave no cabeçalho <code>X-NFSE-Token</code>. O ERP pode enviar movimentos, consultar o status pela referência e baixar o XML.</p>
            <label class="nfse-field">URL base <input class="large-text" type="text" readonly value="<?php echo esc_attr($base); ?>"></label>
            <p><?php echo Config::temToken() ? 'Há uma chave ativa. Ao gerar outra, a anterior perde o acesso imediatamente.' : 'Gere uma chave para habilitar a API. Ela aparece uma única vez.'; ?></p>
            <button class="button button-primary" type="button" id="nfse-token" data-active="<?php echo Config::temToken() ? '1' : '0'; ?>"><?php echo Config::temToken() ? 'Gerar nova chave' : 'Gerar chave de integração'; ?></button>
            <p id="nfse-token-status" aria-live="polite"></p>
            <label class="nfse-field" id="nfse-token-value" hidden>Copie e salve a chave no ERP <input class="large-text" readonly type="text" autocomplete="off"></label>
            <p><a href="<?php echo esc_url(plugins_url('API-ERP.md', self::$file)); ?>" download>Baixar documentação da API</a></p>
        </section>
        <section class="nfse-card">
            <h2>Rotas disponíveis</h2>
            <div class="nfse-overflow"><table class="widefat striped">
                <thead><tr><th>Rota</th><th>Uso</th></tr></thead>
                <tbody>
                    <tr><td><code>GET /conexao</code></td><td>Confere a chave e o ambiente ativo.</td></tr>
                    <tr><td><code>POST /movimentos</code></td><td>Inclui até 500 movimentos na revisão.</td></tr>
                    <tr><td><code>GET /movimentos/{referencia}?ambiente=homologacao</code></td><td>Consulta status, número e chave.</td></tr>
                    <tr><td><code>GET /movimentos/{referencia}/xml?ambiente=homologacao</code></td><td>Retorna o XML em base64.</td></tr>
                </tbody>
            </table></div>
        </section>
        <?php
    }

    private static function fila(array $config): void
    {
        $selected = self::query('ambiente');
        $env = in_array($selected, ['homologacao', 'producao'], true) ? $selected : $config['ambiente'];
        $status = sanitize_key(self::query('estado'));
        $search = sanitize_text_field(self::query('busca'));
        $contexto = self::contextoFila();
        $aEmitir = isset($contexto['a_emitir']);
        $data = Banco::fila($env, $status, substr($search, 0, 150), max(1, absint(self::query('pagina'))),
            $contexto['competencia'] ?? '', $aEmitir ? $config['cnpj'] : null);
        $canEmit = $env === $config['ambiente'] && ($env === 'homologacao' || $config['producao']);
        ?>
        <div class="nfse-counters">
            <?php foreach (['revisao' => 'Em revisão', 'emitido' => 'Emitidos', 'rejeitado' => 'Rejeitados', 'verificar' => 'Consultar SEFIN'] as $key => $label): ?>
                <a href="<?php echo esc_url(self::url('fila', ['ambiente' => $env, 'estado' => $key] + $contexto)); ?>">
                    <span><?php echo esc_html($label); ?></span><strong><?php echo esc_html(number_format_i18n((int) ($data['counts'][$key]->total ?? 0))); ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
        <section class="nfse-card">
            <div class="nfse-card-header">
                <h2>Fila de movimentos</h2>
                <div class="nfse-actions">
                    <a class="button" href="<?php echo esc_url(self::url('marcacao', ['ambiente' => $env] + self::periodoFila())); ?>">Marcar para emissão</a>
                    <a class="button button-primary" href="<?php echo esc_url(self::url('importar')); ?>">Importar planilha</a>
                </div>
            </div>
            <form method="get" class="nfse-filters">
                <input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>">
                <?php self::select('ambiente', 'Ambiente', $env, ['homologacao' => 'Homologação', 'producao' => 'Produção']); ?>
                <?php self::select('estado', 'Status', $status, ['' => 'Todos os status'] + Banco::STATUS); ?>
                <label class="nfse-field">Competência
                    <input type="month" name="competencia" value="<?php echo esc_attr($contexto['competencia'] ?? ''); ?>" placeholder="AAAA-MM" pattern="20[0-9]{2}-(0[1-9]|1[0-2])">
                </label>
                <?php self::campo('busca', 'Referência ou chave de acesso', $search, false, 100, 'search'); ?>
                <div class="nfse-filter-actions">
                    <label><input type="checkbox" name="a_emitir" value="1" <?php checked($aEmitir); ?>> A emitir</label>
                    <button class="button">Filtrar</button>
                </div>
            </form>
            <?php if (!$data['items']): ?>
                <p class="nfse-empty">Nenhum movimento para os filtros selecionados.</p>
            <?php else: ?>
                <div id="nfse-batch" data-ambiente="<?php echo esc_attr($env); ?>">
                    <?php if ($canEmit): ?>
                        <div class="nfse-batch-tools"><button class="button" type="button" id="nfse-batch-send" disabled>Emitir selecionados</button><p id="nfse-batch-status" aria-live="polite"></p></div>
                    <?php endif; ?>
                    <div class="nfse-overflow"><table class="widefat striped">
                        <thead><tr>
                            <?php if ($canEmit): ?><th class="nfse-checkbox"><input type="checkbox" id="nfse-check-all" aria-label="Selecionar todos os movimentos desta página"></th><?php endif; ?>
                            <th>Referência / Tomador</th><th>Competência</th><th>Valor</th><th>Origem</th><th>Status</th><th></th>
                        </tr></thead><tbody>
                        <?php foreach ($data['items'] as $row): $move = Banco::dados($row); $url = self::url('fila', ['movimento' => $row['id']] + $contexto); ?>
                            <tr data-row="<?php echo esc_attr($row['id']); ?>">
                                <?php if ($canEmit): ?><td><?php if (in_array($row['estado'], ['revisao', 'rejeitado'], true)): ?>
                                    <input class="nfse-check" type="checkbox" value="<?php echo esc_attr($row['id']); ?>" aria-label="<?php echo esc_attr('Selecionar ' . $row['referencia']); ?>">
                                <?php endif; ?></td><?php endif; ?>
                                <td><a class="nfse-ref" href="<?php echo esc_url($url); ?>"><?php echo esc_html($row['referencia']); ?></a><small><?php echo esc_html($move['tomador_nome']); ?></small></td>
                                <td><?php echo esc_html(self::dataExibida($row['competencia'])); ?></td><td><?php echo esc_html(self::valorExibido($row['valor'])); ?></td>
                                <td><?php echo $row['origem'] === 'api' ? 'API' : 'Planilha'; ?></td>
                                <td><?php self::statusBadge($row['estado']); ?></td><td><a href="<?php echo esc_url($url); ?>">Abrir</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </div>
                <?php if ($data['pages'] > 1): ?>
                    <p class="nfse-pagination">
                        <?php $args = ['ambiente' => $env, 'estado' => $status, 'busca' => $search] + $contexto; ?>
                        <?php if ($data['page'] > 1): ?><a class="button" href="<?php echo esc_url(self::url('fila', $args + ['pagina' => $data['page'] - 1])); ?>">Anterior</a><?php endif; ?>
                        <span>Página <?php echo esc_html($data['page']); ?> de <?php echo esc_html($data['pages']); ?></span>
                        <?php if ($data['page'] < $data['pages']): ?><a class="button" href="<?php echo esc_url(self::url('fila', $args + ['pagina' => $data['page'] + 1])); ?>">Próxima</a><?php endif; ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function detalhe(int $id, array $config): void
    {
        $row = Banco::buscar($id);
        if (!$row) {
            echo '<p>Movimento não encontrado.</p>';
            return;
        }
        $move = Banco::dados($row);
        $env = $row['ambiente'];
        $canEmit = $env === $config['ambiente'] && ($env === 'homologacao' || $config['producao']);
        ?>
        <p><a href="<?php echo esc_url(self::url('fila', ['ambiente' => $env] + self::contextoFila())); ?>">← Voltar aos movimentos</a></p>
        <div class="nfse-detail">
            <section class="nfse-card">
                <div class="nfse-card-header"><h2><?php echo esc_html($row['referencia']); ?></h2><?php self::statusBadge($row['estado']); ?></div>
                <dl class="nfse-summary">
                    <div><dt>Tomador</dt><dd><?php echo esc_html($move['tomador_nome']); ?></dd></div>
                    <div><dt>CPF/CNPJ</dt><dd><?php echo esc_html($move['tomador_documento']); ?></dd></div>
                    <?php if ($move['destinatario_documento'] !== ''): ?>
                        <div><dt>Destinatário</dt><dd><?php echo esc_html($move['destinatario_nome']); ?></dd></div>
                        <div><dt>CPF/CNPJ do destinatário</dt><dd><?php echo esc_html($move['destinatario_documento']); ?></dd></div>
                    <?php endif; ?>
                    <div><dt>Competência</dt><dd><?php echo esc_html(self::dataExibida($row['competencia'])); ?></dd></div>
                    <div><dt>Valor</dt><dd><?php echo esc_html(self::valorExibido($row['valor'])); ?></dd></div>
                    <div><dt>Ambiente</dt><dd><?php self::ambienteBadge($env); ?></dd></div>
                    <div><dt>CNPJ emissor</dt><dd><?php echo esc_html($row['cnpj']); ?></dd></div>
                    <div><dt>Código nacional</dt><dd><?php echo esc_html($move['codigo_servico']); ?></dd></div>
                    <div><dt>Origem</dt><dd><?php echo $row['origem'] === 'api' ? 'API' : 'Planilha'; ?></dd></div>
                    <?php if ($row['dps_id']): ?><div class="nfse-wide"><dt>Identificador da DPS</dt><dd><code><?php echo esc_html($row['dps_id']); ?></code></dd></div><?php endif; ?>
                    <?php if ($row['chave']): ?><div class="nfse-wide"><dt>NFS-e nº <?php echo esc_html($row['numero_nfse']); ?> · Chave de acesso</dt><dd><code><?php echo esc_html($row['chave']); ?></code></dd></div><?php endif; ?>
                    <div class="nfse-wide"><dt>Descrição</dt><dd><?php echo esc_html($move['descricao']); ?></dd></div>
                </dl>
                <?php if ($row['mensagem']): ?><p class="nfse-feedback"><?php echo esc_html($row['mensagem']); ?></p><?php endif; ?>
                <?php if (!empty($row['marcado_para_emissao']) && in_array($row['estado'], Banco::ESTADOS_EMISSAO, true)): ?>
                    <p><span class="nfse-badge">Marcado para emissão</span></p>
                <?php endif; ?>
                <?php if (Sefin::rejeitouDataEmissao($row['mensagem'])): ?>
                    <?php $horarioDps = Sefin::horarioDps($row['xml_dps']); ?>
                    <div class="nfse-feedback">
                        <?php if ($horarioDps !== ''): ?>
                            <p>Horário de emissão enviado na DPS (<code>dhEmi</code>) <code><?php echo esc_html($horarioDps); ?></code></p>
                        <?php endif; ?>
                        <?php if ($row['estado'] === 'rejeitado'): ?>
                            <p>Use <strong>Emitir NFS-e</strong> neste movimento para tentar novamente com a mesma DPS. O reenvio aguarda até 20 segundos antes de transmitir. Se o E0008 persistir, peça à hospedagem para verificar a sincronização do relógio do servidor.</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <div class="nfse-actions">
                    <?php if (!empty($row['marcado_para_emissao']) && in_array($row['estado'], Banco::ESTADOS_EMISSAO, true)): ?>
                        <?php self::form('desmarcar', $id); ?>
                            <?php foreach (self::contextoFila() as $campo => $valor): ?>
                                <input type="hidden" name="<?php echo esc_attr($campo); ?>" value="<?php echo esc_attr($valor); ?>">
                            <?php endforeach; ?>
                            <button class="button">Retirar marcação</button>
                        </form>
                    <?php endif; ?>
                    <?php if (in_array($row['estado'], ['revisao', 'rejeitado'], true)): ?>
                        <?php self::form('validar_xml', $id); ?><button class="button">Validar XML sem emitir</button></form>
                    <?php endif; ?>
                    <?php if ($canEmit && in_array($row['estado'], ['revisao', 'rejeitado', 'verificar'], true)): ?>
                        <?php self::form($row['estado'] === 'verificar' ? 'reenviar' : 'emitir', $id, false, $env); ?>
                            <button class="button button-primary"><?php echo $row['estado'] === 'verificar' ? 'Reconsultar e reenviar mesma DPS' : 'Emitir NFS-e'; ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if (Emissao::podeConsultar($row, 'enviando', 'verificar')): ?>
                        <?php self::form('consultar', $id); ?><button class="button">Consultar SEFIN</button></form>
                    <?php endif; ?>
                    <?php if (Emissao::podeConsultar($row, 'cancelando', 'verificar_cancelamento')): ?>
                        <?php self::form('consultar_cancelamento', $id); ?><button class="button">Consultar cancelamento</button></form>
                    <?php endif; ?>
                    <?php foreach (['xml_nfse' => 'Baixar XML da NFS-e', 'xml_evento' => 'Baixar evento de cancelamento'] as $key => $label): if ($row[$key]): ?>
                        <?php self::form($key, $id); ?><button class="button"><?php echo esc_html($label); ?></button></form>
                    <?php endif; endforeach; ?>
                    <?php if ($row['chave'] && $env === 'producao'): ?>
                        <a class="button" href="<?php echo esc_url('https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=' . rawurlencode($row['chave'])); ?>" target="_blank" rel="noopener noreferrer">Consulta pública e DANFSe</a>
                    <?php endif; ?>
                </div>
            </section>
            <?php if ($canEmit && $row['estado'] === 'emitido'): ?>
                <section class="nfse-card"><details><summary>Cancelar esta NFS-e</summary>
                    <?php self::form('cancelar', $id, false, $env); ?>
                        <?php self::select('codigo', 'Motivo', '', ['' => 'Selecione', 1 => 'Erro na emissão', 2 => 'Serviço não prestado', 9 => 'Outros'], true); ?>
                        <label class="nfse-field">Justificativa <textarea name="motivo" required minlength="15" maxlength="255" rows="3"></textarea></label>
                        <?php submit_button('Solicitar cancelamento', 'secondary'); ?>
                    </form>
                </details></section>
            <?php endif; ?>
            <?php self::dadosMovimento($row, $move); ?>
        </div>
        <?php
    }

    private static function dadosMovimento(array $row, array $move): void
    {
        $editable = in_array($row['estado'], ['revisao', 'rejeitado'], true);
        ?>
        <section class="nfse-card"><details <?php echo $editable ? 'open' : ''; ?>>
            <summary><?php echo $editable ? 'Conferir e editar dados fiscais' : 'Dados fiscais do movimento'; ?></summary>
            <?php if ($editable && Config::atual()['simples'] === '3'): ?>
                <p class="description">Para ME/EPP, informe o <strong>Total aproximado do Simples (%)</strong> para a competência do movimento. Se os totais foram apurados por esfera, preencha juntos os campos federal, estadual e municipal.</p>
            <?php endif; ?>
            <?php if ($editable): self::form('editar', (int) $row['id']); ?>
                <input type="hidden" name="revisao" value="<?php echo esc_attr($row['revisao']); ?>">
            <?php endif; ?>
            <div class="nfse-fields">
                <?php foreach (Movimento::CAMPOS as $key => $label): if ($key === 'referencia') { continue; } ?>
                    <?php if ($key === 'destinatario_documento'): ?>
                        <div class="nfse-wide"><h3>Destinatário do serviço</h3><p class="description">Para identificar o aluno, informe seu CPF e nome. Preencha os demais campos conforme o cadastro.</p></div>
                    <?php endif; ?>
                    <?php if ($key === 'descricao'): ?>
                        <label class="nfse-field nfse-wide"><?php echo esc_html($label); ?><textarea name="mov[descricao]" rows="3" maxlength="2000" required <?php echo !$editable ? 'readonly' : ''; ?>><?php echo esc_textarea($move[$key]); ?></textarea></label>
                    <?php else:
                        self::campo('mov[' . $key . ']', $label, $move[$key], in_array($key, Movimento::OBRIGATORIOS, true), Movimento::LIMITES[$key] ?? 150, 'text', !$editable);
                    endif; ?>
                <?php endforeach; ?>
            </div>
            <?php if ($editable): submit_button('Salvar dados do movimento'); ?></form><?php endif; ?>
        </details></section>
        <?php
    }

    public static function post(): void
    {
        self::permissao();
        $op = sanitize_key((string) self::param('op'));
        check_admin_referer(self::POST . '_' . $op);
        $id = absint(self::param('id'));
        $view = match ($op) {
            'config', 'certificado', 'testar' => 'config',
            'importar', 'marcacao', 'acesso' => $op,
            default => 'fila',
        };
        try {
            $message = match ($op) {
                'config' => self::salvarConfig(), 'certificado' => self::salvarCertificado(),
                'testar' => self::testar(), 'importar' => self::processarImportacao(),
                'marcacao' => self::processarMarcacao(),
                'acesso' => self::salvarAcesso(),
                default => self::acaoMovimento($op, $id),
            };
        } catch (Throwable $e) {
            $message = ['erro' => true, 'texto' => self::erro($e)];
        }
        $args = $id ? ['movimento' => $id] : [];
        if ($op === 'desmarcar') {
            $mes = self::param('competencia');
            if (self::mesValido($mes)) {
                $args['competencia'] = $mes;
            }
            if (self::param('a_emitir') === '1') {
                $args['a_emitir'] = '1';
            }
        }
        $token = bin2hex(random_bytes(8));
        set_transient('portal_nfse_msg_' . get_current_user_id() . '_' . $token, $message, 5 * MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url($view, $args + ['aviso' => $token]));
        exit;
    }

    public static function ajax(): void
    {
        if (!current_user_can(CAPABILITY) || !check_ajax_referer(self::AJAX, 'nonce', false)) {
            wp_send_json_error(['mensagem' => 'Sessão inválida. Recarregue o painel.'], 403);
        }
        try {
            $op = self::param('op');
            if ($op === 'token') {
                if (!is_ssl()) {
                    throw new RuntimeException('A geração da chave requer acesso HTTPS ao painel.');
                }
                wp_send_json_success(['token' => Config::novoToken()]);
            }
            if ($op !== 'emitir') {
                throw new RuntimeException('Operação indisponível.');
            }
            $row = self::registro(absint(self::param('id')));
            if (self::param('ambiente') !== $row['ambiente']) {
                throw new RuntimeException('Ambiente da fila alterado. Atualize a página.');
            }
            $row = Emissao::emitir($row);
            wp_send_json_success(['estado' => $row['estado'], 'label' => Banco::STATUS[$row['estado']], 'mensagem' => $row['mensagem']]);
        } catch (Throwable $e) {
            wp_send_json_error(['mensagem' => self::erro($e)], 400);
        }
    }

    private static function acaoMovimento(string $op, int $id): array
    {
        $row = self::registro($id);
        if (in_array($op, ['emitir', 'reenviar', 'cancelar'], true) && self::param('ambiente') !== $row['ambiente']) {
            throw new RuntimeException('Confirme o ambiente do movimento e tente novamente.');
        }
        if ($op === 'validar_xml') {
            Emissao::validarXml($row);
            $ambiente = $row['ambiente'] === 'producao' ? 'produção' : 'homologação';
            return ['texto' => "O XML dos dados salvos passou na validação local de $ambiente."];
        }
        if ($op === 'desmarcar') {
            if (!empty($row['marcado_para_emissao']) && !Banco::atualizarMarcacao($row, false)) {
                throw new RuntimeException('A marcação mudou. Atualize a página antes de tentar novamente.');
            }
            return ['texto' => 'Movimento retirado da seleção para emissão.'];
        }
        if ($op === 'editar') {
            if ((string) self::param('revisao') !== (string) $row['revisao']) {
                throw new RuntimeException('O movimento foi atualizado por outra operação. Confira os dados atuais.');
            }
            $input = self::param('mov');
            if (!is_array($input)) {
                throw new RuntimeException('Dados do movimento inválidos.');
            }
            Banco::editar($row, Movimento::validar(['referencia' => $row['referencia']] + $input));
            return ['texto' => 'Dados do movimento salvos.'];
        }
        if (in_array($op, ['xml_nfse', 'xml_evento'], true)) {
            self::download($row, $op);
        }
        $row = match ($op) {
            'emitir' => Emissao::emitir($row), 'reenviar' => Emissao::emitir($row, true),
            'consultar' => Emissao::consultar($row), 'cancelar' => Emissao::cancelar($row, self::param('codigo'), self::param('motivo')),
            'consultar_cancelamento' => Emissao::consultarCancelamento($row),
            default => throw new RuntimeException('Operação indisponível.'),
        };
        return ['texto' => Banco::STATUS[$row['estado']] . ($row['mensagem'] ? ' · ' . $row['mensagem'] : ''),
            'erro' => $op === 'cancelar' ? $row['estado'] !== 'cancelado' : !in_array($row['estado'], ['emitido', 'cancelado'], true)];
    }

    private static function salvarConfig(): array
    {
        Config::salvar(wp_unslash($_POST));
        return ['texto' => 'Configurações do emissor salvas.'];
    }

    private static function salvarAcesso(): array
    {
        AcessoSite::salvar(wp_unslash($_POST));
        return ['texto' => 'Configurações de acesso salvas.'];
    }

    private static function salvarCertificado(): array
    {
        if (!is_ssl()) {
            throw new RuntimeException('Envie o certificado somente pelo painel em HTTPS.');
        }
        $file = self::arquivo('certificado');
        if (!in_array(strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)), ['pfx', 'p12'], true) || $file['size'] > 1024 * 1024) {
            throw new RuntimeException('Envie um certificado A1 PFX ou P12 de até 1 MB.');
        }
        $senha = self::param('senha');
        $bytes = file_get_contents($file['tmp_name']);
        if (!is_string($senha) || !is_string($bytes)) {
            throw new RuntimeException('Certificado ou senha inválidos.');
        }
        Config::salvarCertificado($bytes, $senha);
        return ['texto' => 'Certificado A1 salvo.'];
    }

    private static function testar(): array
    {
        $env = Config::atual()['ambiente'];
        $cfg = Config::emissor($env);
        $sef = new Sefin($env, Config::certificado($cfg['cnpj']));
        $res = $sef->consultarDps(Sefin::dpsId($cfg['cnpj'], $cfg['serie'], '999999999999999'));
        if (!in_array($res['http'], [200, 404], true) || !$res['dados']) {
            throw new RuntimeException('Não foi possível confirmar a conexão. ' . Sefin::mensagem($res));
        }
        return ['texto' => 'A SEFIN respondeu à consulta autenticada no ambiente selecionado.'];
    }

    private static function processarImportacao(): array
    {
        $env = Config::ambiente(self::param('ambiente'));
        $config = Config::emissor($env);
        $file = self::arquivo('planilha');
        $records = Planilha::carregar($file['tmp_name'], $file['name']);
        $summary = ['criado' => 0, 'ja_existia' => 0, 'conflito' => 0, 'erro' => 0];
        $labels = ['criado' => 'Enviado para revisão.', 'ja_existia' => 'Já estava na fila.', 'conflito' => 'A referência já existe com dados diferentes.'];
        $results = [];
        foreach ($records as $line => $record) {
            $result = ['linha' => $line, 'ref' => is_array($record) ? substr($record['referencia'] ?? '', 0, 100) : ''];
            try {
                if ($record instanceof RuntimeException) {
                    throw $record;
                }
                $saved = Banco::importar(Movimento::validar($record), $env, $config['cnpj'], 'planilha');
                $summary[$saved['resultado']]++;
                $results[] = $result + ['id' => $saved['movimento']['id'], 'mensagem' => $labels[$saved['resultado']]];
            } catch (RuntimeException $e) {
                $summary['erro']++;
                $results[] = $result + ['mensagem' => $e->getMessage()];
            }
        }
        return ['erro' => $summary['erro'] + $summary['conflito'] > 0, 'linhas' => $results, 'texto' => sprintf(
            '%d na fila de revisão, %d já existentes, %d conflitos e %d linhas com erro.',
            $summary['criado'], $summary['ja_existia'], $summary['conflito'], $summary['erro'])];
    }

    private static function processarMarcacao(): array
    {
        $env = Config::ambiente(self::param('ambiente'));
        $config = Config::emissor($env, false);
        $mes = self::param('competencia');
        if (!self::mesValido($mes)) {
            throw new RuntimeException('Selecione a competência para marcar os movimentos.');
        }
        $file = self::arquivo('planilha');
        $registros = Planilha::carregar($file['tmp_name'], $file['name'], marcacao: true);
        $res = Marcacao::importar($registros, $env, $config['cnpj'], $mes);
        $total = $res['contagem'];
        return [
            'erro' => $total['pendencia'] > 0, 'linhas' => $res['linhas'],
            'filtros' => ['ambiente' => $env, 'competencia' => $mes],
            'texto' => sprintf('Marcados para emissão (%d). Já marcados (%d). Ignorados (%d). Pendências (%d).',
                $total['marcado'], $total['ja_marcado'], $total['ignorado'], $total['pendencia']),
        ];
    }

    private static function arquivo(string $campo): array
    {
        $file = $_FILES[$campo] ?? [];
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
            throw new RuntimeException('Não foi possível receber o arquivo. Confira o tamanho permitido pelo WordPress e tente novamente.');
        }
        return $file;
    }

    private static function registro(int $id): array
    {
        $row = Banco::buscar($id);
        if (!$row) {
            throw new RuntimeException('Movimento não encontrado.');
        }
        return $row;
    }

    private static function download(array $row, string $field): never
    {
        if (!$row[$field] || !Emissao::chaveValida($row['chave'])) {
            throw new RuntimeException('XML indisponível.');
        }
        $filename = ($field === 'xml_evento' ? 'cancelamento-' : 'nfse-') . $row['chave'] . '.xml';
        nocache_headers();
        header('Content-Type: application/xml; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        echo $row[$field];
        exit;
    }

    private static function lerMensagem(): array
    {
        $token = self::query('aviso');
        if (!preg_match('/^[a-f0-9]{16}$/D', $token)) {
            return [];
        }
        $key = 'portal_nfse_msg_' . get_current_user_id() . '_' . $token;
        $value = get_transient($key);
        delete_transient($key);
        return is_array($value) ? $value : [];
    }

    private static function permissao(): void
    {
        if (!current_user_can(CAPABILITY)) {
            wp_die('Você não tem acesso ao Portal NFS-e.', '', ['response' => 403]);
        }
    }

    private static function param(string $key): mixed
    {
        return wp_unslash($_POST[$key] ?? '');
    }

    private static function query(string $key): string
    {
        return is_string($_GET[$key] ?? null) ? wp_unslash($_GET[$key]) : '';
    }

    private static function periodoFila(): array
    {
        $mes = self::query('competencia');
        return self::mesValido($mes) ? ['competencia' => $mes] : [];
    }

    private static function mesValido(mixed $mes): bool
    {
        return is_string($mes) && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $mes) === 1;
    }

    private static function contextoFila(): array
    {
        return self::periodoFila() + (self::query('a_emitir') === '1' ? ['a_emitir' => '1'] : []);
    }

    private static function url(string $view, array $args = []): string
    {
        return add_query_arg(['page' => self::SLUG, 'view' => $view] + $args, admin_url('admin.php'));
    }

    private static function form(string $op, int $id = 0, bool $upload = false, string $env = ''): void
    {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" <?php echo $upload ? 'enctype="multipart/form-data"' : ''; ?>
            <?php if ($env !== ''): ?> data-confirm="<?php echo esc_attr($op); ?>" data-env="<?php echo esc_attr($env); ?>"<?php endif; ?>>
            <?php wp_nonce_field(self::POST . '_' . $op); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::POST); ?>">
            <input type="hidden" name="op" value="<?php echo esc_attr($op); ?>">
            <?php if ($id): ?><input type="hidden" name="id" value="<?php echo esc_attr($id); ?>"><?php endif; ?>
            <?php if ($env !== ''): ?><input type="hidden" name="ambiente" value="<?php echo esc_attr($env); ?>"><?php endif; ?>
        <?php
    }

    private static function campo(string $name, string $label, string $value, bool $required = false, int $max = 150, string $type = 'text', bool $readonly = false): void
    {
        ?>
        <label class="nfse-field"><?php echo esc_html($label); ?>
            <input name="<?php echo esc_attr($name); ?>" type="<?php echo esc_attr($type); ?>" value="<?php echo esc_attr($value); ?>" maxlength="<?php echo esc_attr($max); ?>" <?php echo $required ? 'required' : ''; ?> <?php echo $readonly ? 'readonly' : ''; ?>>
        </label>
        <?php
    }

    private static function select(string $name, string $label, string $value, array $choices, bool $required = false): void
    {
        ?>
        <label class="nfse-field"><?php echo esc_html($label); ?>
            <select name="<?php echo esc_attr($name); ?>" <?php echo $required ? 'required' : ''; ?>>
                <?php foreach ($choices as $key => $title): ?><option value="<?php echo esc_attr($key); ?>" <?php selected($value, (string) $key); ?>><?php echo esc_html($title); ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php
    }

    private static function statusBadge(string $status): void
    {
        ?><span class="nfse-badge nfse-<?php echo esc_attr($status); ?>"><?php echo esc_html(Banco::STATUS[$status] ?? $status); ?></span><?php
    }

    private static function ambienteBadge(string $env): void
    {
        ?><span class="nfse-badge nfse-<?php echo esc_attr($env); ?>"><?php echo $env === 'producao' ? 'Produção' : 'Homologação'; ?></span><?php
    }

    private static function dataExibida(string $data): string
    {
        return implode('/', array_reverse(explode('-', $data)));
    }

    private static function valorExibido(string $value): string
    {
        [$whole, $cents] = explode('.', $value);
        return 'R$ ' . preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole) . ',' . $cents;
    }

    private static function erro(Throwable $e): string
    {
        return $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível concluir a operação. Confira os dados e atualize a página.';
    }
}
