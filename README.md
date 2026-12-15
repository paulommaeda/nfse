# Portal NFS-e Curitiba

Plugin WordPress independente para importar movimentos em XLSX ou CSV, emitir NFS-e pelo Emissor Nacional e integrar a fila fiscal com um ERP.

- [Baixar plugin 1.2.3](dist/portal-nfse-curitiba-1.2.3.zip?raw=1)
- [Instalação, homologação e escopo](LEIA-ME.md)
- [Contrato da API do ERP](API-ERP.md)
- [Histórico técnico, diagnóstico e testes para continuar o desenvolvimento](MANUTENCAO.md)
- [Instruções para quem alterar o plugin, inclusive outra IA](AGENTS.md)

Instale o ZIP em **Plugins → Adicionar plugin → Enviar plugin**. Após ativar, cadastre o emissor e o certificado A1 no menu **Portal NFS-e**. O ambiente inicial é a homologação.

Para liberar a consulta das notas pelo frontend, crie uma conta individual com o perfil **Contabilidade NFS-e** e compartilhe o endereço exibido no botão **Portal da Contabilidade**. O portal oferece XMLs, eventos de cancelamento, relatório CSV e acesso ao DANFSe no Portal Nacional.

Em **Portal NFS-e → Acesso do site**, ative a restrição para visitantes e personalize o login com a logo e as cores do colégio.

O WordPress consulta `update.json` do repositório. Para instalar próximas versões sem intervenção manual, clique em **Ativar atualizações automáticas** na linha do plugin.

## Publicar uma versão

Registre a alteração em `MANUTENCAO.md`, execute `php tests/validacao-dps.php` e `php tests/acesso-site.php` e atualize o cabeçalho `Version` e a constante `VERSION` em `portal-nfse-curitiba.php`. Execute `python3 tools/build-release.py` na raiz do repositório. O comando gera `update.json` e um ZIP versionado em `dist/`, com o diretório interno `portal-nfse-curitiba/`. Publique o código, o manifesto e o novo ZIP no mesmo commit na branch `main`.

**Atualização de 7/12/2026:** o [Portal Nacional da NFS-e](https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-da-nota-tecnica-009-entram-em-producao-em-07-de-dezembro) adiou a implantação da NT009 em produção de 7 para 8 de dezembro. A data de 7/12 mencionada nos manuais do ZIP era a previsão anterior. A versão 1.2.3 mantém a NT004 no endpoint atual enquanto ele estiver em operação; ela não migra para os novos endpoints da NT009. A validação deste pacote foi local, sem transmissão à SEFIN.
