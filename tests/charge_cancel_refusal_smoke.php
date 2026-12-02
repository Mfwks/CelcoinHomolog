<?php

/*
 * Smoke da recusa de cancelamento de cobrança — C1, C2 e C3 do briefing
 * `sustenance/dev/briefings/2026-12-01-simulador-cenarios-ausentes-normalizadora.md`.
 *
 * O BOL-005 passou a gravar `status=2` só depois do OK da Celcoin, nos dois
 * caminhos (V1 decide pelo código HTTP, V2 pela exceção que o client lança em
 * não-2xx). O ramo que importa é o da RECUSA, e o mock nunca recusava: todo
 * DELETE de cobrança existente era aceito, inclusive de cobrança já paga.
 *
 *   C1 — recusa ARMADA por cobrança, V1 e V2: armar → DELETE recusa → cobrança
 *        viva → `/pagar` liquida. Uso único; desarmável.
 *   C2 — recusa NATURAL: já paga ou já cancelada não se cancela.
 *   C3 — conferência: cobrança emitida pela rota V1 é achada pelo `/pagar`, e o
 *        charge-in sai para a inscrição V1 com `Authorization: Basic …`. Medido
 *        no FIO, por um receptor de verdade — não pelo que ficou gravado.
 *
 * Funcional (HTTP de verdade) porque o que se testa é roteamento por método, o
 * status HTTP (metade do contrato que o app lê) e a entrega do webhook.
 */

require __DIR__ . '/http_harness.php';

$host = smoke_serve(8399);
$run = substr(hash('sha256', (string) getmypid() . microtime(true)), 0, 8);

# ─── Receptor de webhook: grava cada request (header Authorization + corpo) ────
$PORTA_RECEPTOR = 8400;
$dirReceptor = __DIR__ . '/tmp_smoke';
@mkdir($dirReceptor, 0777, true);
$arquivoRecebidos = $dirReceptor . '/receptor-' . $run . '.jsonl';
$scriptReceptor = $dirReceptor . '/receptor-' . $run . '.php';
file_put_contents($scriptReceptor, '<?php
$auth = $_SERVER["HTTP_AUTHORIZATION"] ?? null;
file_put_contents(' . var_export($arquivoRecebidos, true) . ', json_encode([
    "uri" => $_SERVER["REQUEST_URI"] ?? "",
    "auth" => $auth,
    "body" => file_get_contents("php://input"),
]) . "\n", FILE_APPEND | LOCK_EX);
header("Content-Type: application/json");
echo "{\"ok\":true}";
');

$receptor = proc_open(
    'php -S 127.0.0.1:' . $PORTA_RECEPTOR . ' ' . escapeshellarg($scriptReceptor),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipesReceptor
);
register_shutdown_function(function () use ($receptor, $scriptReceptor, $arquivoRecebidos) {
    $st = proc_get_status($receptor);
    if ($st['running'] ?? false) {
        @exec('pkill -P ' . $st['pid'] . ' 2>/dev/null');
        proc_terminate($receptor);
    }
    proc_close($receptor);
    @unlink($scriptReceptor);
    @unlink($arquivoRecebidos);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $PORTA_RECEPTOR, $e1, $e2, 0.2); $i++) {
    usleep(100000);
}
$urlReceptor = 'http://127.0.0.1:' . $PORTA_RECEPTOR . '/webhook';

$recebidos = function () use ($arquivoRecebidos): array {
    if (!is_file($arquivoRecebidos)) {
        return [];
    }
    return array_map(
        fn ($l) => json_decode($l, true),
        array_values(array_filter(explode("\n", (string) file_get_contents($arquivoRecebidos))))
    );
};

# ─── Cliente V1: token, inscrições pela ROTA V1 que o app usa ──────────────────
$V1 = '/api-integration-baas-webservice/v1/charge';
$V2 = '/baas/v2/charge';
$LOGIN = 'qa-h3';
$PWD = 'senha-ficticia-' . $run;

$token = smoke_token($host, 'app-recusa-' . $run);
smoke_ok($token !== null, 'auth: token do client V1');

foreach (['charge-in', 'charge-canceled'] as $entity) {
    // Corpo idêntico ao de Celcoin::cadastrarWebhook (modules/baas/models/Celcoin.php).
    [, , $st] = smoke_http($host, 'POST', '/baas-webhookmanager/v1/webhook/subscription', [
        'entity' => $entity,
        'webhookUrl' => $urlReceptor,
        'auth' => ['type' => 'basic', 'login' => $LOGIN, 'pwd' => $PWD],
    ], $token);
    smoke_ok($st === 200, "inscrição {$entity} pela rota V1 do webhookmanager — deu {$st}");
}

$externalId = fn (int $id): string => str_pad((string) $id, 10, '0', STR_PAD_LEFT);

$emitir = function (string $extId) use ($host, $token, $V1): string {
    [, $json] = smoke_http($host, 'POST', $V1, [
        'amount' => 120.50,
        'externalId' => $extId,
        'key' => 'cobranca@empresa.com',
        'duedate' => date('Y-m-d', strtotime('+10 days')),
        'debtor' => [
            'name' => 'SACADO DE TESTE', 'document' => '12345678901', 'postalCode' => '01001000',
            'publicArea' => 'Rua A', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP',
        ],
        'receiver' => ['document' => '55980519000175', 'account' => '900445566'],
    ], $token);

    return (string) ($json['body']['transactionId'] ?? '');
};

$statusV1 = function (string $extId) use ($host, $token, $V1): ?string {
    [, $json] = smoke_http($host, 'GET', $V1 . '/' . $extId, null, $token);
    return $json['body']['status'] ?? null;
};

$canceladosDe = function (string $txid): int {
    $linhas = smoke_db()->query("SELECT data FROM webhook_dispatches WHERE event = 'charge-canceled'")->fetchAll(PDO::FETCH_COLUMN);
    $n = 0;
    foreach ($linhas as $l) {
        if ((json_decode((string) $l, true)['payload']['body']['transactionId'] ?? null) === $txid) {
            $n++;
        }
    }
    return $n;
};

$base = 70000 + (hexdec(substr($run, 0, 4)) % 9000);

# ─── C1 · V1 · 403 — armar SEM bearer, DELETE recusa, cobrança viva, /pagar ────
$E1 = $externalId($base + 1);
$tx1 = $emitir($E1);
smoke_ok($tx1 !== '', 'C1/V1: cobrança emitida pela rota V1');

[, $arm, $stArm] = smoke_http($host, 'POST', '/cslabs/charge/' . $E1 . '/armar-recusa-cancelamento', ['http' => 403]);
smoke_ok($stArm === 200, 'C1/V1: armar por externalId, SEM bearer (escopo do dono) — deu ' . $stArm);
smoke_ok(($arm['body']['transactionId'] ?? null) === $tx1, 'C1/V1: o gatilho resolve a cobrança certa');
smoke_ok(($arm['body']['recusaArmada']['http'] ?? null) === 403, 'C1/V1: e diz o que armou');

[, $estado] = smoke_http($host, 'GET', '/cslabs/charge/' . $E1 . '/armar-recusa-cancelamento');
smoke_ok(($estado['body']['recusaArmada']['http'] ?? null) === 403, 'C1/V1: GET na rota de controle mostra armada');

[, $getAntes] = smoke_http($host, 'GET', $V1 . '/' . $E1, null, $token);
smoke_ok(!str_contains(json_encode($getAntes), 'recusa'), 'C1/V1: a recusa armada NÃO vaza para o GET do consumidor');

[$raw403, $del403, $stDel403] = smoke_http($host, 'DELETE', $V1 . '/' . $E1, null, $token);
smoke_ok($stDel403 === 403, 'C1/V1: DELETE recusado em 403 — deu ' . $stDel403);
// `cslabs_info` é o metadado que o mock injeta em todo JSON (api-stream.php); fora dele, literal.
smoke_ok(array_diff_key((array) $del403, ['cslabs_info' => 1]) === ['statusCode' => 403, 'message' => 'Forbidden'], 'C1/V1: corpo literal do 403 medido na totalis');
smoke_ok($statusV1($E1) !== 'CANCELLED', 'C1/V1: cobrança continua viva depois da recusa');
smoke_ok($canceladosDe($tx1) === 0, 'C1/V1: recusa não agenda charge-canceled');

[, $estadoPos] = smoke_http($host, 'GET', '/cslabs/charge/' . $E1 . '/armar-recusa-cancelamento');
smoke_ok(array_key_exists('recusaArmada', $estadoPos['body'] ?? []) && $estadoPos['body']['recusaArmada'] === null, 'C1/V1: uso único — depois do DELETE, desarmada');

[, $pago, $stPago] = smoke_http($host, 'POST', $V2 . '/' . $E1 . '/pagar');
smoke_ok($stPago === 200, 'C1/V1 + C3: /pagar acha a cobrança V1 pelo externalId e liquida — deu ' . $stPago);
smoke_ok($statusV1($E1) === 'PAID', 'C1/V1: a cobrança que sobreviveu à recusa foi paga');

# ─── C3 · o charge-in sai para a inscrição V1, com Basic no fio ────────────────
smoke_http($host, 'POST', '/cslabs/webhook/flush', ['entity' => 'charge-in'], $token);
$chargeIn = null;
for ($i = 0; $i < 40 && $chargeIn === null; $i++) {
    foreach ($recebidos() as $r) {
        $b = json_decode((string) ($r['body'] ?? ''), true);
        if (($b['entity'] ?? null) === 'charge-in' && ($b['body']['externalId'] ?? null) === $E1) {
            $chargeIn = $r;
        }
    }
    if ($chargeIn === null) {
        usleep(200000);
    }
}
smoke_ok($chargeIn !== null, 'C3: o charge-in da cobrança V1 CHEGOU no receptor da inscrição V1');
smoke_ok(
    ($chargeIn['auth'] ?? null) === 'Basic ' . base64_encode($LOGIN . ':' . $PWD),
    'C3: com Authorization: Basic base64(login:pwd) da inscrição — veio ' . var_export($chargeIn['auth'] ?? null, true)
);

# ─── C1 · V2 · 400 com código escolhido, armado por transactionId ──────────────
$E2 = $externalId($base + 2);
$tx2 = $emitir($E2);

[, , $stArm2] = smoke_http($host, 'POST', '/cslabs/charge/' . $tx2 . '/armar-recusa-cancelamento', [
    'http' => 400, 'errorCode' => 'CBE999', 'message' => 'Recusa de ensaio',
]);
smoke_ok($stArm2 === 200, 'C1/V2: armar por transactionId');

[, $del400, $stDel400] = smoke_http($host, 'DELETE', $V2 . '/' . $tx2, ['reason' => 'teste'], $token);
smoke_ok($stDel400 === 400, 'C1/V2: DELETE V2 recusado em 400 — deu ' . $stDel400);
smoke_ok(($del400['status'] ?? null) === 'ERROR' && ($del400['error']['errorCode'] ?? null) === 'CBE999', 'C1/V2: envelope de erro com o código armado');
smoke_ok(($del400['error']['message'] ?? null) === 'Recusa de ensaio', 'C1/V2: e a mensagem armada');
smoke_ok($statusV1($E2) !== 'CANCELLED', 'C1/V2: cobrança viva');
smoke_ok($canceladosDe($tx2) === 0, 'C1/V2: nenhum charge-canceled');

[, $delOk, $stDelOk] = smoke_http($host, 'DELETE', $V2 . '/' . $tx2, ['reason' => 'teste'], $token);
smoke_ok($stDelOk === 200 && ($delOk['status'] ?? null) === 'PROCESSING', 'C1/V2: uso único — o DELETE seguinte cancela normalmente');
smoke_ok($statusV1($E2) === 'CANCELLED', 'C1/V2: e agora sim, CANCELLED');
smoke_ok($canceladosDe($tx2) === 1, 'C1/V2: exatamente 1 charge-canceled');

# ─── C1 · 400 sem código → código do MOCK; desarmar sem consumir ───────────────
$E3 = $externalId($base + 3);
$tx3 = $emitir($E3);
[, $get3] = smoke_http($host, 'GET', $V1 . '/' . $E3, null, $token);
$linha3 = (string) ($get3['body']['boleto']['bankLine'] ?? '');

[, , $stArm3] = smoke_http($host, 'POST', '/cslabs/charge/' . rawurlencode($linha3) . '/armar-recusa-cancelamento', ['http' => 400]);
smoke_ok($stArm3 === 200, 'C1: armar pela linha digitável também resolve');

[, $desarm, $stDesarm] = smoke_http($host, 'DELETE', '/cslabs/charge/' . $E3 . '/armar-recusa-cancelamento');
smoke_ok($stDesarm === 200 && ($desarm['body']['estavaArmada'] ?? null) === true, 'C1: DELETE na rota de controle desarma, e diz que estava armada');

[, , $stDel3] = smoke_http($host, 'DELETE', $V1 . '/' . $E3, null, $token);
smoke_ok($stDel3 === 200, 'C1: desarmada, o DELETE V1 cancela — deu ' . $stDel3);

# ─── C1 · validação do gatilho ──────────────────────────────────────────────────
$E4 = $externalId($base + 4);
$tx4 = $emitir($E4);
[, $inval, $stInval] = smoke_http($host, 'POST', '/cslabs/charge/' . $E4 . '/armar-recusa-cancelamento', ['http' => 500]);
smoke_ok($stInval === 422 && ($inval['error']['errorCode'] ?? null) === 'CSLAB422', 'C1: http fora de 400/403 é recusado em 422');
[, $semArm4] = smoke_http($host, 'GET', '/cslabs/charge/' . $E4 . '/armar-recusa-cancelamento');
smoke_ok(array_key_exists('recusaArmada', $semArm4['body'] ?? []) && $semArm4['body']['recusaArmada'] === null, 'C1: e não arma nada');

[, $nf, $stNf] = smoke_http($host, 'POST', '/cslabs/charge/nao-existe-' . $run . '/armar-recusa-cancelamento', ['http' => 403]);
smoke_ok($stNf === 404 && ($nf['error']['errorCode'] ?? null) === 'CIE999', 'C1: cobrança inexistente → 404 CIE999, como o /pagar');

# ─── C2 · recusa natural: já paga, já cancelada ─────────────────────────────────
smoke_http($host, 'POST', $V2 . '/' . $tx4 . '/pagar');
smoke_ok($statusV1($E4) === 'PAID', 'C2: cobrança paga');

[, $pagaV1, $stPagaV1] = smoke_http($host, 'DELETE', $V1 . '/' . $E4, null, $token);
smoke_ok($stPagaV1 === 400 && ($pagaV1['error']['errorCode'] ?? null) === 'CSLAB409', 'C2/V1: DELETE de cobrança PAGA recusado em 400 — deu ' . $stPagaV1);
smoke_ok(($pagaV1['version'] ?? null) === '1.2.0', 'C2/V1: version do erro V1 medido (1.2.0)');

[, $pagaV2, $stPagaV2] = smoke_http($host, 'DELETE', $V2 . '/' . $tx4, [], $token);
smoke_ok($stPagaV2 === 400 && ($pagaV2['error']['errorCode'] ?? null) === 'CSLAB409', 'C2/V2: idem pela rota V2 — deu ' . $stPagaV2);
smoke_ok($statusV1($E4) === 'PAID', 'C2: a cobrança paga continua PAID — não virou CANCELLED');
smoke_ok($canceladosDe($tx4) === 0, 'C2: e nenhum charge-canceled saiu');

[, $jaCanc, $stJaCanc] = smoke_http($host, 'DELETE', $V1 . '/' . $E3, null, $token);
smoke_ok($stJaCanc === 400 && str_contains((string) ($jaCanc['error']['message'] ?? ''), 'já cancelada'), 'C2: DELETE de cobrança JÁ CANCELADA recusado — deu ' . $stJaCanc);
smoke_ok($canceladosDe($tx3) === 1, 'C2: o segundo DELETE não reemite charge-canceled');

smoke_finish('charge_cancel_refusal_smoke');
