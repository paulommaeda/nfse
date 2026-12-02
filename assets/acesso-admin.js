/* global wp */
(() => {
    'use strict';

    const escolher = document.getElementById('nfse-acesso-logo-escolher');
    if (!escolher || !window.wp?.media) {
        return;
    }
    const remover = document.getElementById('nfse-acesso-logo-remover');
    const campo = document.getElementById('nfse-acesso-logo');
    const previa = document.getElementById('nfse-acesso-logo-preview');
    const biblioteca = wp.media({
        title: 'Selecionar logo do login',
        button: { text: 'Usar esta logo' },
        library: { type: 'image' },
        multiple: false,
    });

    biblioteca.on('select', () => {
        const imagem = biblioteca.state().get('selection').first().toJSON();
        campo.value = imagem.id;
        previa.src = imagem.sizes?.medium?.url ?? imagem.url;
        previa.hidden = false;
        remover.hidden = false;
    });
    escolher.addEventListener('click', () => biblioteca.open());
    remover.addEventListener('click', () => {
        campo.value = '0';
        previa.removeAttribute('src');
        previa.hidden = true;
        remover.hidden = true;
        escolher.focus();
    });
})();
