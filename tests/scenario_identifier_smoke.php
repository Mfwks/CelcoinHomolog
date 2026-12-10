<?php

/*
 * Smoke do match de cenário em campo de IDENTIFICADOR (achado A-04 da B-QA, 10/12/2026).
 *
 * O clientCode que o app gera para a TED é `T` + id: `T00003404` na V2
 * (TedService::generateClientCode) e `T<4 letras do DB_name>-0006404` na V1
 * (Celcoin.php). O `T` tirava o valor da guarda "só dígitos casa por igualdade" e o
 * match voltava a ser por substring: a TED 3404 vinha not_found, as 3500–3509
 * vinham error, e um DB_name começado em "erro" recusava todas as TEDs V1.
 *
 * Regra nova: em identificador (clientCode, clientRequestId, externalId,
 * documentNumber, account, transactionId) a palavra-chave só casa como PALAVRA
 * INTEIRA. Texto livre (description, scenario, chave Pix, nome) segue por substring.
 *
 * Os casos que "continuam acionando" são os que a B-QA usa (LGR-008 V2, casos 9, 10,
 * 12 e 15c) — se algum quebrar, quebra uma bateria dela.
 */

require __DIR__ . '/http_harness.php';

$HANG = 1;

$host = smoke_serve(8401, ['CSLABS_HANG_SECONDS' => (string) $HANG]);
$run = substr(hash('sha256', (string) getmypid() . microtime(true)), 0, 8);
$token = smoke_token($host, 'scenario-identifier-smoke-' . $run);
smoke_ok($token !== null, 'auth: token emitido');

$spb = '/baas-wallet-transactions-webservice/v1/spb/transfer';

$ted = fn (string $clientCode, string $description = 'TED de teste', float $amount = 12.34) => [
    'amount' => $amount,
    'clientCode' => $clientCode,
    'debitParty' => ['account' => '300547189179'],
    'creditParty' => [
        'bank' => '00000000',
        'account' => '987654',
        'branch' => '0001',
        'taxId' => '12345678000199',
        'name' => 'BENEFICIARIO HOMOLOGACAO',
        'accountType' => 'CC',
        'personType' => 'J',
    ],
    'clientFinality' => '10',
    'description' => $description,
];

# ── 1. clientCode gerado pelo app: SUCESSO, por mais que contenha 404/500/erro ──
foreach ([
    'T00003404' => 'V2, id 3404',
    'T00003500' => 'V2, id 3500',
    'T00004404' => 'V2, id 4404',
    'T-0006404' => 'V1 com DB_name vazio, id 6404',
    'Terro-0000001' => 'V1 com DB_name começado em "erro"',
    'Tfail-0005000' => 'V1 com DB_name "fail" e id 5000',
] as $cc => $rotulo) {
    [, $resp, $status] = smoke_http($host, 'POST', $spb, $ted($cc), $token);
    smoke_ok($status === 201, "clientCode $cc ($rotulo): HTTP 201 — deu $status");
    smoke_ok(($resp['status'] ?? null) !== 'ERROR', "clientCode $cc: sem envelope de erro — veio " . json_encode($resp['error'] ?? null));
}

# ── 2. Cenários deliberados que precisam continuar acionando ──────────────────
[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('cc-desc404-' . $run, '404'), $token);
smoke_ok($s === 404, 'description "404" → not_found (HTTP 404) — deu ' . $s);

[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('cc-rej-' . $run, 'TED rejeitado pelo teste'), $token);
smoke_ok($s === 400, 'description com "rejeitado" → failed (HTTP 400, caso 9 da V2) — deu ' . $s);

[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('404'), $token);
smoke_ok($s === 404, 'clientCode igual a "404" → not_found (palavra inteira) — deu ' . $s);

[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('teste-500-' . $run), $token);
smoke_ok($s === 500, 'clientCode "teste-500-…" → error (500 como palavra delimitada por hífen) — deu ' . $s);

[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('cc-cents-' . $run, 'TED de teste', 0.15), $token);
smoke_ok($s === 500, 'magic cents 0,15 → error (HTTP 500) — deu ' . $s);

$t0 = microtime(true);
[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('cc-pendura-' . $run, 'aceita-e-pendura'), $token);
$dt = microtime(true) - $t0;
smoke_ok($s === 201, 'description "aceita-e-pendura" → aceita (HTTP 201, casos 10 e 12 da V2) — deu ' . $s);
smoke_ok($dt >= $HANG, sprintf('description "aceita-e-pendura" → pendura depois de aceitar (%.1fs ≥ %ds)', $dt, $HANG));

# ── 3. Duplicata do mesmo clientCode: CBE100 (caso 15c, base do A-02) ─────────
[, $r, $s] = smoke_http($host, 'POST', $spb, $ted('T00003404'), $token);
smoke_ok(($r['error']['errorCode'] ?? null) === 'CBE100', 'reenvio de T00003404 → CBE100 — veio ' . json_encode($r['error'] ?? $r));

smoke_finish('scenario_identifier_smoke');
