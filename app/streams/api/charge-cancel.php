<?php

include_once __DIR__ . '/api-stream.php';

use App\Core\Cslabs;

header('Content-Type: application/json');

$txid = (string) ($web->args->txid ?? '');
$body = Cslabs::requestBody();
$body = is_array($body) ? $body : [];

// Recusa (armada pelo gatilho de teste, ou natural: já paga / já cancelada)
// sai antes de qualquer mutação — o registro fica como estava e nenhum webhook
// é agendado. Mesma regra da rota V1; ver Cslabs::chargeCancelRefusal.
$recusa = Cslabs::chargeCancelRefusal($txid, 'v2');

if ($recusa !== null) {
    http_response_code($recusa['http']);
    echo json_encode($recusa['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return;
}

// Resposta, mutação do registro e webhook — nessa ordem — vivem em
// Cslabs::applyChargeCancellation, compartilhado com a rota V1 por externalId.
$response = Cslabs::applyChargeCancellation($txid, (string) ($body['reason'] ?? ''));

if (($response['status'] ?? null) === 'ERROR') {
    http_response_code(422);
}

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
