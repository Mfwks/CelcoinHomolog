<?php

# Smoke: cenário por palavra-chave na CHAVE PIX e em identificador numérico pontuado.
#
# Chave com forma de identificador (EVP, CPF, CNPJ, telefone) casa só por palavra
# inteira — e, se for numérica com pontuação, pelos dígitos, por igualdade. Uma EVP
# real (32 hex) contém "404"/"500" em ~1 de cada 70 chaves; antes disso a consulta
# DICT falhava em homolog sem ninguém ter pedido cenário (pedido da B-QA, 10/12/2026,
# mesma classe do A-04). E-mail e texto livre seguem por substring (§2).

define('TMP', __DIR__ . '/tmp_smoke/');
if (!is_dir(TMP)) {
    mkdir(TMP, 0775, true);
}
$dbFile = TMP . 'cslabs/cslabs.sqlite';
if (is_file($dbFile)) {
    @unlink($dbFile);
    @unlink($dbFile . '-wal');
    @unlink($dbFile . '-shm');
}

spl_autoload_register(function ($class) {
    if (strpos($class, 'App\\') !== 0) {
        return;
    }
    $file = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

defined('SITE') or define('SITE', 'https://cslabs.mfwks.com');
defined('BASE') or define('BASE', '/');
defined('DEV') or define('DEV', false);

require __DIR__ . '/../app/functions.php';

$_SERVER['REQUEST_URI'] = '/smoke/pix-key-scenario';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

use App\Core\Cslabs;

$falhas = 0;
$ok = function (bool $cond, string $msg) use (&$falhas) {
    echo ($cond ? 'ok: ' : 'FAIL: ') . $msg . "\n";
    $falhas += $cond ? 0 : 1;
};

$cenarioDict = function (string $key): string {
    $r = Cslabs::pixDictResponse($key);
    return isset($r['error']) || (($r['status'] ?? null) === 'ERROR') ? ('erro:' . json_encode($r['error'] ?? $r)) : 'success';
};

# ── 1. Chaves com forma de identificador: NUNCA viram cenário por acaso ───────
foreach ([
    '3fa85f64-5717-4562-b404-2c963f66afa6' => 'EVP com "404" dentro de um grupo',
    'a1b2c3d4-0500-4e5f-8a9b-0c1d2e3f4a5b' => 'EVP com grupo "0500"',
    '0123456789abcdef4040abcdef500123'     => 'EVP sem hífen com 404 e 500',
    '+5511999990404'                       => 'telefone terminado em 0404',
    '40412345678'                          => 'CPF começado em 404',
    '404.123.456-78'                       => 'CPF formatado começado em 404 (o ponto não é delimitador)',
    '12.345.500/0001-99'                   => 'CNPJ formatado com grupo 500',
] as $chave => $rotulo) {
    $ok(Cslabs::pixKeyIsIdentifier($chave), "forma de identificador: $chave ($rotulo)");
    $ok($cenarioDict($chave) === 'success', "DICT $chave → sucesso — deu " . $cenarioDict($chave));
    $ok(Cslabs::scenarioFromPayload(['key' => $chave, 'amount' => 10], ['key', 'amount']) === 'success',
        "scenarioFromPayload(key=$chave) → success");
}

# ── 2. E-mail e texto livre: convenção da §2 intacta (substring) ──────────────
foreach ([
    'erro@pix.com'        => 'OUTROCODIGO',
    'fraude@pix.com'      => 'CPD0013',
    '404@pix.com'         => 'CPD0007',
    'chave-inexistente'   => 'CPD0007',
    'bloqueado@pix.com'   => 'CPD0014',
    'naoencontrado'       => 'CPD0007',
] as $chave => $codigo) {
    $ok(!Cslabs::pixKeyIsIdentifier($chave), "texto livre: $chave");
    $ok(str_contains($cenarioDict($chave), $codigo), "DICT $chave → $codigo — deu " . $cenarioDict($chave));
}

# ── 3. Quem DIGITA 404 como chave continua pedindo not_found ──────────────────
$ok(str_contains($cenarioDict('404'), 'CPD0007'), 'DICT "404" → CPD0007 (valor curto não tem forma de identificador)');

# ── 4. documentNumber formatado (identificador) também não morde ─────────────
$ok(Cslabs::scenarioFromValue('404.123.456-78', '', true) === '', 'identificador 404.123.456-78 → sem cenário');
$ok(Cslabs::scenarioFromValue('404', '', true) === 'not_found', 'identificador "404" → not_found (igualdade)');
$ok(Cslabs::scenarioFromValue('qa-teste-blocked-1', '', true) === 'blocked', 'identificador qa-teste-blocked-1 → blocked (palavra inteira)');

echo "\n" . ($falhas === 0 ? 'pix_key_scenario_smoke: OK' : "pix_key_scenario_smoke: $falhas falha(s)") . "\n";
exit($falhas === 0 ? 0 : 1);
