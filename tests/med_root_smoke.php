<?php

/*
 * Smoke do medRootEndToEndId (MED 2.0, catálogo Pix 5.13.1).
 *
 * Briefing: current/_ia/_draft/med-root-end-to-end-id-simulador-celcoin.md. Consumidor
 * no app: branch `feat/med-root-end-to-end-id` (PixService::processPixPaymentIn/Out).
 *
 * Funcional (HTTP) porque o campo nasce em quatro streams e o que se defende é a
 * COERÊNCIA entre eles — webhook out, webhook in, GET de pagamento e GET de recebimento
 * têm que devolver a mesma raiz, e nenhum builder enxerga isso.
 *
 * Gatilho: marcador `MED-ROOT` em `description`/`remittanceInformation` do pagamento.
 * Sem marcador a CHAVE não existe (não é null) — é o que mantém as baterias antigas
 * idênticas. A raiz é sempre derivada do endToEndId, nunca informada.
 *
 * ⚠️ Zero `ok` e zero `FAIL` parecem verde: a guarda de "token" e de "webhook achado"
 * existe para o teste abortar vermelho se o setup não rodou.
 */

require __DIR__ . '/http_harness.php';

$host = smoke_serve(8398);
$run = substr(hash('sha256', (string) getmypid() . microtime(true)), 0, 8);

$token = smoke_token($host, 'med-root-' . $run);
smoke_ok($token !== null, 'auth: token emitido');

foreach (['pix-payment-out', 'pix-payment-in'] as $entity) {
    smoke_http($host, 'POST', '/baas/v2/webhook/subscription', [
        'entity' => $entity,
        'webhookUrl' => 'http://127.0.0.1:9/webhook',
    ], $token);
}

// Corpo do webhook agendado cujo body.endToEndId é o informado (o payload fica gravado no despacho).
$webhook = function (string $evento, string $endToEndId): ?array {
    $stmt = smoke_db()->prepare('SELECT data FROM webhook_dispatches WHERE event = :e ORDER BY created_at');
    $stmt->execute([':e' => $evento]);

    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $data) {
        $body = json_decode((string) $data, true)['payload']['body'] ?? [];

        if (($body['endToEndId'] ?? null) === $endToEndId) {
            return $body;
        }
    }

    return null;
};

$pagar = function (array $extra) use ($host, $token): array {
    [, $json, $status] = smoke_http($host, 'POST', '/baas/v2/pix/payment', $extra + [
        'amount' => 41.00,
        'initiationType' => 'DICT',
        'debitParty' => ['account' => '300547189179'],
        'creditParty' => ['key' => 'cab8f3ed-18ae-4cb1-a5a1-1d525a4e86fd'],
    ], $token);

    return [$json, $status];
};

$qrDinamico = function (string $tag) use ($host, $token, $run): string {
    [, $qr] = smoke_http($host, 'POST', '/pix/v1/brcode/dynamic', [
        'key' => 'cab8f3ed-18ae-4cb1-a5a1-1d525a4e86fd',
        'amount' => '41.00',
        'expiration' => 3600,
        'clientRequestId' => 'med-' . $tag . '-' . $run,
        'merchant' => ['city' => 'Sao Pedro', 'name' => 'Loja Teste'],
    ], $token);

    return (string) ($qr['body']['transactionIdentification'] ?? '');
};

# ─── 1. Saída COM marcador ──────────────────────────────────────────────────────
[$out, $outStatus] = $pagar(['clientCode' => 'med-out-' . $run, 'description' => 'MED-ROOT devolucao']);
$e2eOut = (string) ($out['body']['endToEndId'] ?? '');
$rootOut = $out['body']['medRootEndToEndId'] ?? null;

smoke_ok($outStatus < 300 && $e2eOut !== '', 'saída MED: pagamento aceito (o marcador não aciona cenário de erro) — HTTP ' . $outStatus);
smoke_ok(is_string($rootOut) && $rootOut !== '', 'saída MED: resposta traz body.medRootEndToEndId');
smoke_ok($rootOut !== $e2eOut, 'saída MED: raiz DIFERENTE do endToEndId da devolução');
smoke_ok(is_string($rootOut) && preg_match('/^E\d{8}\d{12}[0-9A-Z]{11}$/', $rootOut) === 1, 'saída MED: raiz tem forma de e2e (32 chars)');

[, $st] = smoke_http($host, 'GET', '/baas/v2/pix/payment/status?endToEndId=' . $e2eOut, null, $token);
smoke_ok(($st['body']['medRootEndToEndId'] ?? null) === $rootOut, 'GET payment/status: body.medRootEndToEndId igual ao da resposta');

$whOut = $webhook('pix-payment-out', $e2eOut);
smoke_ok($whOut !== null, 'webhook out: despacho agendado achado');
smoke_ok(($whOut['medRootEndToEndId'] ?? null) === $rootOut, 'webhook pix-payment-out: body.medRootEndToEndId igual à resposta');
smoke_ok(array_key_exists('reason', $whOut ?? []), 'webhook pix-payment-out: campos nulos preservados (reason segue presente)');

[$replay] = $pagar(['clientCode' => 'med-out-' . $run, 'description' => 'MED-ROOT devolucao']);
smoke_ok(($replay['body']['endToEndId'] ?? null) === $e2eOut, 'replay: mesmo endToEndId');
smoke_ok(($replay['body']['medRootEndToEndId'] ?? null) === $rootOut, 'replay: herda a MESMA raiz do state');

# ─── 2. Saída SEM marcador: a chave não pode aparecer ──────────────────────────
[$plain] = $pagar(['clientCode' => 'plain-out-' . $run, 'description' => 'pagamento comum']);
$e2ePlain = (string) ($plain['body']['endToEndId'] ?? '');
smoke_ok($e2ePlain !== '', 'saída comum: pagamento aceito');
smoke_ok(!array_key_exists('medRootEndToEndId', $plain['body'] ?? []), 'saída comum: resposta SEM a chave medRootEndToEndId');

[, $stPlain] = smoke_http($host, 'GET', '/baas/v2/pix/payment/status?endToEndId=' . $e2ePlain, null, $token);
smoke_ok(!array_key_exists('medRootEndToEndId', $stPlain['body'] ?? []), 'saída comum: GET payment/status SEM a chave');

$whPlain = $webhook('pix-payment-out', $e2ePlain);
smoke_ok($whPlain !== null && !array_key_exists('medRootEndToEndId', $whPlain), 'saída comum: webhook out SEM a chave');

# ─── 3. Entrada COM marcador (QR dinâmico pago com marcador em remittanceInformation) ──
$tx = $qrDinamico('in');
smoke_ok($tx !== '', 'entrada MED: QR dinâmico criado');
[$pagoIn] = $pagar([
    'clientCode' => 'med-in-' . $run,
    'initiationType' => 'DYNAMIC_QRCODE',
    'transactionIdentification' => $tx,
    'remittanceInformation' => 'MED-ROOT',
]);
$e2eIn = (string) ($pagoIn['body']['endToEndId'] ?? '');
$rootIn = $pagoIn['body']['medRootEndToEndId'] ?? null;
$whIn = $webhook('pix-payment-in', $e2eIn);

smoke_ok($whIn !== null, 'webhook in: despacho agendado achado');
smoke_ok(is_string($whIn['medRootEndToEndId'] ?? null), 'webhook pix-payment-in: traz body.medRootEndToEndId');
smoke_ok(($whIn['medRootEndToEndId'] ?? null) !== ($whIn['endToEndId'] ?? null), 'webhook pix-payment-in: raiz DIFERENTE do endToEndId da devolução');
smoke_ok(($whIn['medRootEndToEndId'] ?? null) === $rootIn, 'webhook in e saída derivam a MESMA raiz do mesmo endToEndId');
smoke_ok(str_ends_with((string) ($whIn['id'] ?? ''), 'MEDROOT'), 'webhook pix-payment-in: id leva o sufixo MEDROOT (gatilho do GET de recebimento)');

# GET de recebimento: sem estado, só o sufixo. Tem que bater com o webhook.
[, $rec] = smoke_http($host, 'GET', '/pix/v2/receivement/v2/status?transactionId=' . rawurlencode((string) ($whIn['id'] ?? '')), null, $token);
smoke_ok(($rec['body']['medRootEndToEndId'] ?? null) === ($whIn['medRootEndToEndId'] ?? 'x'), 'GET receivement: raiz igual à do webhook');
smoke_ok(($rec['body']['medRootEndToEndId'] ?? null) !== ($rec['body']['endToEndId'] ?? null), 'GET receivement: raiz DIFERENTE do endToEndId do próprio GET');

# ─── 4. Entrada SEM marcador ───────────────────────────────────────────────────
$tx2 = $qrDinamico('in-plain');
[$pagoPlain] = $pagar([
    'clientCode' => 'plain-in-' . $run,
    'initiationType' => 'DYNAMIC_QRCODE',
    'transactionIdentification' => $tx2,
    'remittanceInformation' => 'pagamento do ciclo',
]);
$whInPlain = $webhook('pix-payment-in', (string) ($pagoPlain['body']['endToEndId'] ?? ''));
smoke_ok($whInPlain !== null, 'entrada comum: webhook in achado');
smoke_ok(!array_key_exists('medRootEndToEndId', $whInPlain ?? []), 'entrada comum: webhook in SEM a chave');
smoke_ok(!str_ends_with((string) ($whInPlain['id'] ?? ''), 'MEDROOT'), 'entrada comum: id SEM sufixo');

[, $recPlain] = smoke_http($host, 'GET', '/pix/v2/receivement/v2/status?transactionId=' . rawurlencode((string) ($whInPlain['id'] ?? 'x')), null, $token);
smoke_ok(isset($recPlain['body']['endToEndId']) && !array_key_exists('medRootEndToEndId', $recPlain['body']), 'entrada comum: GET receivement SEM a chave');

smoke_finish('med_root_smoke');
