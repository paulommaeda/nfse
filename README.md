# Portal NFS-e Curitiba

Plugin WordPress independente para importar movimentos em XLSX ou CSV, emitir NFS-e pelo Emissor Nacional e integrar a fila fiscal com um ERP.

- [Baixar plugin 1.0.2](https://raw.githubusercontent.com/paulommaeda/nfse/main/dist/portal-nfse-curitiba-1.0.2.zip)
- [Instalação, homologação e escopo](LEIA-ME.md)
- [Contrato da API do ERP](API-ERP.md)

Instale o ZIP em **Plugins → Adicionar plugin → Enviar plugin**. Após ativar, cadastre o emissor e o certificado A1 no menu **Portal NFS-e**. O ambiente inicial é a homologação.

O WordPress consulta `update.json` do repositório. Para instalar próximas versões sem intervenção manual, clique em **Ativar atualizações automáticas** na linha do plugin.

## Publicar uma versão

Atualize o cabeçalho `Version` e a constante `VERSION` em `portal-nfse-curitiba.php`. Execute `python3 tools/build-release.py` na raiz do repositório. O comando gera `update.json` e um ZIP versionado em `dist/`, com o diretório interno `portal-nfse-curitiba/`. Publique o código, o manifesto e o novo ZIP no mesmo commit na branch `main`.
