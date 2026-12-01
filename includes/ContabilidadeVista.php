<?php

namespace PortalNFSe;

defined('ABSPATH') || exit;

final class ContabilidadeVista
{
    public static function login(string $url): void
    {
        self::abrir();
        ?>
        <section class="nfse-login">
            <h1>Portal da Contabilidade</h1>
            <p>Entre para consultar e baixar as NFS-e do colégio.</p>
            <?php wp_login_form([
                'redirect' => $url, 'remember' => false,
                'label_username' => 'Usuário ou e-mail', 'label_password' => 'Senha', 'label_log_in' => 'Entrar',
            ]); ?>
            <a href="<?php echo esc_url(wp_lostpassword_url($url)); ?>">Esqueci minha senha</a>
        </section>
        <?php
        self::fechar();
    }

    public static function notas(array $emissor, array $filtros, array $resumo, array $notas, int $pagina, int $paginas): void
    {
        self::abrir();
        ?>
        <header class="nfse-topo">
            <div>
                <p class="nfse-emissor"><?php echo esc_html($emissor['nome']); ?></p>
                <h1>Portal da Contabilidade</h1>
                <p>CNPJ <?php echo esc_html($emissor['cnpj']); ?> <span class="nfse-badge">Produção</span></p>
            </div>
            <a class="nfse-secundario" href="<?php echo esc_url(wp_logout_url(Contabilidade::url())); ?>">Sair</a>
        </header>
        <section class="nfse-painel" aria-label="Filtros e exportação">
            <form method="get" action="<?php echo esc_url(Contabilidade::url()); ?>" class="nfse-filtros">
                <?php Contabilidade::campoRota(); ?>
                <label>Filtrar por
                    <select name="data">
                        <?php self::opcoes(['competencia' => 'Competência', 'emissao' => 'Data de emissão', 'cancelamento' => 'Data de cancelamento'], $filtros['data']); ?>
                    </select>
                </label>
                <label>Mês <input type="month" name="mes" value="<?php echo esc_attr($filtros['mes']); ?>" required></label>
                <label>Situação
                    <select name="situacao">
                        <?php self::opcoes(['todas' => 'Todas', 'vigentes' => 'Vigentes', 'canceladas' => 'Canceladas'], $filtros['situacao']); ?>
                    </select>
                </label>
                <label>Buscar
                    <input type="search" name="busca" placeholder="Referência, nº ou chave" maxlength="100" value="<?php echo esc_attr($filtros['busca']); ?>">
                </label>
                <button type="submit">Aplicar filtros</button>
            </form>
            <?php if ($resumo['total']): ?>
                <form class="nfse-exportar" method="post" action="<?php echo esc_url(Contabilidade::urlFiltrada($filtros)); ?>">
                    <?php Contabilidade::campoDownload(); ?>
                    <button class="nfse-secundario" name="acao" value="csv">Exportar relatório CSV</button>
                    <button class="nfse-secundario" name="acao" value="zip">Baixar XMLs em ZIP</button>
                </form>
            <?php endif; ?>
        </section>
        <dl class="nfse-resumo" aria-label="Resumo do período filtrado">
            <div><dt>Notas encontradas</dt><dd><?php echo esc_html(number_format_i18n((int) $resumo['total'])); ?></dd></div>
            <div><dt>Canceladas</dt><dd><?php echo esc_html(number_format_i18n((int) $resumo['canceladas'])); ?></dd></div>
            <div><dt>Valor das notas vigentes</dt><dd><?php echo esc_html(self::reais($resumo['valor_vigente'])); ?></dd></div>
        </dl>
        <section class="nfse-painel" aria-labelledby="nfse-notas">
            <h2 id="nfse-notas">Notas fiscais</h2>
            <?php if (!$notas): ?>
                <p class="nfse-vazio">Nenhuma nota encontrada para os filtros selecionados.</p>
            <?php else: ?>
                <div class="nfse-tabela" role="region" aria-label="Lista de notas fiscais" tabindex="0">
                    <table>
                        <thead>
                            <tr>
                                <th scope="col">NFS-e / referência</th><th scope="col">Tomador</th>
                                <th scope="col">Competência</th><th scope="col">Emissão</th>
                                <th scope="col">Valor</th><th scope="col">Situação</th><th scope="col">Documentos</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($notas as $nota): ?>
                            <tr>
                                <th scope="row"><?php echo esc_html($nota['numero_nfse']); ?><small><?php echo esc_html($nota['referencia']); ?></small></th>
                                <td><?php echo esc_html(Banco::dados($nota)['tomador_nome'] ?? ''); ?></td>
                                <td class="nfse-curto"><?php echo esc_html(date('d/m/Y', strtotime($nota['competencia'] . ' UTC'))); ?></td>
                                <td class="nfse-curto"><?php echo esc_html(Contabilidade::dataLocal($nota['emitido_em'], 'd/m/Y')); ?></td>
                                <td class="nfse-curto"><?php echo esc_html(self::reais($nota['valor'])); ?></td>
                                <td><?php self::situacao($nota); ?></td>
                                <td><?php self::documentos($nota, $filtros); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($paginas > 1): ?>
                    <nav class="nfse-paginas" aria-label="Páginas de notas fiscais">
                        <?php if ($pagina > 1): ?><a class="nfse-secundario" href="<?php echo esc_url(Contabilidade::urlFiltrada($filtros, ['pg' => $pagina - 1])); ?>">Anterior</a><?php endif; ?>
                        <span>Página <?php echo esc_html($pagina); ?> de <?php echo esc_html($paginas); ?></span>
                        <?php if ($pagina < $paginas): ?><a class="nfse-secundario" href="<?php echo esc_url(Contabilidade::urlFiltrada($filtros, ['pg' => $pagina + 1])); ?>">Próxima</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
        self::fechar();
    }

    private static function situacao(array $nota): void
    {
        $classes = ['emitido' => '', 'cancelado' => 'nfse-cancelada'];
        $label = ['emitido' => 'Emitida', 'cancelado' => 'Cancelada'][$nota['estado']] ?? 'Cancelamento em análise';
        ?>
        <span class="nfse-badge <?php echo esc_attr($classes[$nota['estado']] ?? 'nfse-pendente'); ?>"><?php echo esc_html($label); ?></span>
        <?php if ($nota['cancelado_em']): ?><small><?php echo esc_html(Contabilidade::dataLocal($nota['cancelado_em'], 'd/m/Y')); ?></small><?php endif; ?>
        <?php
    }

    private static function documentos(array $nota, array $filtros): void
    {
        if (!Emissao::chaveValida($nota['chave'])) {
            return;
        }
        $chave = $nota['chave'];
        $danfse = 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=' . rawurlencode($chave);
        ?>
        <div class="nfse-documentos">
            <?php if ($nota['tem_xml'] || $nota['tem_evento']): ?>
                <form method="post" action="<?php echo esc_url(Contabilidade::urlFiltrada($filtros)); ?>">
                    <?php Contabilidade::campoDownload(); ?>
                    <input type="hidden" name="documento" value="<?php echo esc_attr($nota['id']); ?>">
                    <?php if ($nota['tem_xml']): ?><button name="acao" value="nota" aria-label="<?php echo esc_attr('Baixar XML da NFS-e ' . $nota['numero_nfse']); ?>">XML</button><?php endif; ?>
                    <?php if ($nota['tem_evento']): ?><button name="acao" value="evento" aria-label="<?php echo esc_attr('Baixar evento de cancelamento ' . $nota['numero_nfse']); ?>">Evento XML</button><?php endif; ?>
                </form>
            <?php endif; ?>
            <a href="<?php echo esc_url($danfse); ?>" target="_blank" rel="noopener noreferrer">DANFSe</a>
        </div>
        <details class="nfse-chave"><summary>Chave de acesso</summary><code><?php echo esc_html($chave); ?></code></details>
        <?php
    }

    private static function opcoes(array $opcoes, string $atual): void
    {
        foreach ($opcoes as $valor => $rotulo) {
            printf('<option value="%s"%s>%s</option>', esc_attr($valor), selected($atual, $valor, false), esc_html($rotulo));
        }
    }

    private static function reais(string $valor): string
    {
        return 'R$ ' . Contabilidade::decimal($valor, true);
    }

    private static function abrir(): void
    {
        $css = plugins_url('assets/contabilidade.css', dirname(__DIR__) . '/portal-nfse-curitiba.php');
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Portal da Contabilidade | NFS-e</title>
            <link rel="stylesheet" href="<?php echo esc_url(add_query_arg('ver', VERSION, $css)); ?>">
        </head>
        <body><main class="nfse-contabilidade">
        <?php
    }

    private static function fechar(): void
    {
        echo '</main></body></html>';
    }
}
