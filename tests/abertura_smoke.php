<?php

# Vários processos abrindo ao mesmo tempo um banco que ainda não existe: nenhum pode falhar.

if (isset($argv[1])) {
    [, $dir, $hora] = $argv;
    define('TMP', $dir);
    require dirname(__DIR__) . '/app/Core/Db.php';
    while (microtime(true) < (float) $hora);
    $pdo = App\Core\Db::pdo();
    $pdo->query('SELECT count(*) FROM entities')->fetchAll();
    echo $pdo->query('PRAGMA journal_mode')->fetchColumn();
    exit;
}

require __DIR__ . '/http_harness.php';

$base = __DIR__ . '/tmp_smoke/abertura_' . getmypid() . '/';
mkdir($base, 0775, true);
register_shutdown_function(static function () use ($base): void {
    exec('rm -rf ' . escapeshellarg($base));
});

$erros = [];

for ($rodada = 1; $rodada <= 12; $rodada++) {
    $dir = "{$base}r{$rodada}/";
    $hora = sprintf('%.3F', microtime(true) + 0.4);
    $procs = [];

    for ($n = 0; $n < 12; $n++) {
        $p = proc_open(['php', '-d', 'display_errors=stderr', '-d', 'log_errors=0', __FILE__, $dir, $hora], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $canos);
        $procs[] = [$p, $canos];
    }

    foreach ($procs as [$p, $canos]) {
        $saida = stream_get_contents($canos[1]) . stream_get_contents($canos[2]);
        proc_close($p);

        if ($saida !== 'wal') {
            $erros[] = $saida;
        }
    }
}

smoke_ok($erros === [], '12 bancos novos, 12 processos em cada: ' . count($erros) . ' falha(s)' . ($erros ? ': ' . substr($erros[0], 0, 300) : ''));

smoke_finish('abertura');
