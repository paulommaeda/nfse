<?php

namespace PortalNFSe;

defined('ABSPATH') || exit;

?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php echo esc_attr(get_bloginfo('charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Entrar | Portal NFS-e</title>
    <link rel="stylesheet" href="<?php echo esc_url(add_query_arg('ver', VERSION, $css)); ?>">
</head>
<body style="<?php echo esc_attr($estilo); ?>">
    <div class="nfse-login-layout">
        <aside class="nfse-login-painel" aria-label="<?php echo esc_attr($titulo); ?>">
            <div>
                <?php if ($logo): ?>
                    <img class="nfse-login-logo" src="<?php echo esc_url($logo); ?>" alt="<?php echo esc_attr($titulo); ?>">
                <?php else: ?>
                    <p class="nfse-login-empresa"><?php echo esc_html($titulo); ?></p>
                <?php endif; ?>
                <h2>Portal NFS-e</h2>
                <p>Acesso ao sistema de notas fiscais de serviço.</p>
            </div>
        </aside>
        <main class="nfse-login-acesso">
            <div class="nfse-login-formulario">
                <h1>Acesse sua conta</h1>
                <?php if (is_user_logged_in() && !$previa): ?>
                    <p>Você já está conectado.</p>
                    <p><a class="nfse-login-botao" href="<?php echo esc_url($destino); ?>">Continuar</a></p>
                <?php else: ?>
                    <?php if ($previa): ?><p class="nfse-login-previa">Prévia do formulário</p><fieldset disabled><?php endif; ?>
                    <?php wp_login_form([
                        'redirect' => $destino,
                        'label_username' => 'E-mail ou usuário', 'label_password' => 'Senha',
                        'label_remember' => 'Manter conectado', 'label_log_in' => 'Entrar',
                        'required_username' => true, 'required_password' => true,
                    ]); ?>
                    <?php if ($previa): ?></fieldset><?php else: ?>
                        <a href="<?php echo esc_url(wp_lostpassword_url(AcessoSite::url(['destino' => $destino]))); ?>">Esqueci minha senha</a>
                    <?php endif; ?>
                <?php endif; ?>
                <?php AcessoSite::rodape(); ?>
            </div>
        </main>
    </div>
</body>
</html>
