<?php

namespace PortalNFSe;

use LogicException;
use RuntimeException;

define('ABSPATH', __DIR__);

final class WP_Error
{
    public function __construct(public string $codigo, public string $mensagem, public array $dados) {}
}

final class WP_REST_Server {}

final class WP_REST_Request
{
    public function __construct(private string $rota) {}
    public function get_route(): string { return $this->rota; }
}

class_alias(WP_Error::class, 'WP_Error');
class_alias(WP_REST_Server::class, 'WP_REST_Server');
class_alias(WP_REST_Request::class, 'WP_REST_Request');

function get_option(string $chave, mixed $padrao = false): mixed { return $GLOBALS['opcoes'][$chave] ?? $padrao; }
function update_option(string $chave, mixed $valor, bool $autoload): void { $GLOBALS['opcoes'][$chave] = $valor; }
function wp_parse_args(array $dados, array $padroes): array { return $dados + $padroes; }
function absint(string $valor): int { return abs((int) $valor); }
function wp_attachment_is_image(int $id): bool { return $id === 4; }
function sanitize_hex_color(string $cor): ?string { return preg_match('/^#[0-9A-Fa-f]{3}(?:[0-9A-Fa-f]{3})?$/D', $cor) ? $cor : null; }
function is_user_logged_in(): bool { return $GLOBALS['conectado']; }
function is_wp_error(mixed $valor): bool { return $valor instanceof WP_Error; }
function apply_filters(string $gancho, mixed $valor, mixed $arg): mixed { return $valor; }
function nocache_headers(): void {}
function wp_doing_ajax(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function get_query_var(string $chave): string { return ''; }
function wp_unslash(string $valor): string { return $valor; }
function wp_parse_url(string $url, int $parte): mixed { return parse_url($url, $parte); }
function wp_validate_redirect(string $url, string $fallback): string { return $url; }
function home_url(string $caminho): string { return 'https://nfse.example.test/gestao' . $caminho; }
function add_query_arg(array $args, string $url): string { return $args ? $url . '?' . urldecode(http_build_query($args)) : $url; }
function wp_safe_redirect(string $url): bool { throw new RuntimeException($url, 302); }
function wp_die(string $mensagem, string $titulo, array $args): never { throw new RuntimeException($mensagem, $args['response']); }

require dirname(__DIR__) . '/includes/AcessoSite.php';

function conferir(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new LogicException($mensagem);
    }
}

$GLOBALS['opcoes'] = ['permalink_structure' => '/%postname%/'];
$GLOBALS['conectado'] = false;
$servidor = new WP_REST_Server();
$conteudo = new WP_REST_Request('/wp/v2/posts');
$erp = new WP_REST_Request('/portal-nfse/v1/movimentos');
$preexistente = new WP_Error('outro_plugin', '', []);
$_SERVER['REQUEST_URI'] = '/gestao/documentos/?estado=emitido&mes=12';
$_SERVER['REQUEST_METHOD'] = 'GET';

conferir(!AcessoSite::obter()['restrito'], 'O padrão deve manter o site público.');
AcessoSite::protegerPagina();
conferir(AcessoSite::protegerRest(null, $servidor, $conteudo) === null, 'REST público com a opção desligada.');

$config = [
    'restrito' => '1', 'logo' => '4', 'painel' => '#193d38', 'botao' => '#087862', 'fundo' => '#ffffff',
    'excecoes' => "/acesso-sso/\n/acesso-sso\n/retorno/",
];
AcessoSite::salvar($config);
conferir(AcessoSite::obter()['excecoes'] === ['/acesso-sso', '/retorno'], 'Normalize caminhos exatos.');
$bloqueio = AcessoSite::protegerRest(null, $servidor, $conteudo);
conferir($bloqueio instanceof WP_Error && $bloqueio->dados['status'] === 401, 'REST de conteúdo exige login.');
conferir(AcessoSite::protegerRest(null, $servidor, $erp) === null, 'O ERP conserva a própria autorização.');
conferir(AcessoSite::protegerRest($preexistente, $servidor, $conteudo) === $preexistente, 'Preserve decisões de outros plugins.');

try {
    AcessoSite::protegerPagina();
    throw new LogicException('A página pública deveria redirecionar.');
} catch (RuntimeException $erro) {
    conferir($erro->getCode() === 302, 'A página deveria redirecionar.');
    conferir(str_contains($erro->getMessage(), '/entrar-nfse/?destino=%2Fgestao%2Fdocumentos%2F%3Festado%3Demitido%26mes%3D12'), 'Preserve a página original e os parâmetros.');
}
$_SERVER['REQUEST_URI'] = '/gestao/acesso-sso/?codigo=abc';
AcessoSite::protegerPagina();
$_SERVER['REQUEST_URI'] = '/gestao/acesso-sso-extra/';
$_SERVER['REQUEST_METHOD'] = 'POST';
try {
    AcessoSite::protegerPagina();
    throw new LogicException('A exceção é exata e não pode liberar outro caminho.');
} catch (RuntimeException $erro) {
    conferir($erro->getCode() === 401, 'Um POST protegido não deve ser redirecionado.');
}
$GLOBALS['conectado'] = true;
AcessoSite::protegerPagina();
conferir(AcessoSite::protegerRest(null, $servidor, $conteudo) === null, 'Usuário conectado deve passar.');
$GLOBALS['opcoes']['permalink_structure'] = '';
conferir(str_ends_with(AcessoSite::url(), '/gestao/?portal_nfse_login=1'), 'Suporte a links permanentes simples.');

try {
    AcessoSite::salvar(['excecoes' => '//externo.test'] + $config);
    throw new LogicException('Uma exceção externa não pode ser gravada.');
} catch (RuntimeException $erro) {
    conferir(AcessoSite::obter()['restrito'], 'Uma configuração inválida não deve sobrescrever a anterior.');
}
unset($config['restrito']);
AcessoSite::salvar($config);
conferir(!AcessoSite::obter()['restrito'], 'A opção deve poder ser desligada.');
echo "Acesso restrito validado.\n";
