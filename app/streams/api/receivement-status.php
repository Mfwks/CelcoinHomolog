<?php

# GET /pix/v2/receivement/v2/status?transactionId=... — status de recebimento Pix
# (celcoinv2 PixService::consultarRecebimentoPix). SEM tráfego real em log: shape
# INFERIDO do contrato do consumidor (lê response->body ?? response). Grafia do
# path (v2 duplicado) reproduz o literal chamado. Ver HOMOLOGACAO_CELCOIN_V2.md §4.10.

include_once __DIR__ . '/api-stream.php';

use App\Core\Cslabs;

header('Content-Type: application/json');

$txid = trim((string) ($_GET['transactionId'] ?? $_GET['TransactionId'] ?? ''));

if ($txid === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'ERROR',
        'version' => '1.0.0',
        'error' => ['errorCode' => 'CSLAB400', 'message' => 'transactionId é obrigatório.'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    return;
}

$endToEndId = 'E13935893' . date('YmdHi') . substr(md5($txid), 0, 11);

// MED 2.0: sem estado — o id do webhook pix-payment-in MED carrega o sufixo MEDROOT
// (Cslabs::MED_ROOT_ID_SUFFIX). A raiz sai do id SEM o sufixo, que é o e2e do webhook,
// então consulta e webhook devolvem a mesma raiz.
$medRootEndToEndId = null;
if (str_ends_with($txid, Cslabs::MED_ROOT_ID_SUFFIX)) {
    $medRootEndToEndId = Cslabs::medRootEndToEndId(substr($txid, 0, -strlen(Cslabs::MED_ROOT_ID_SUFFIX)));
}

echo json_encode([
    'status' => 'CONFIRMED',
    'version' => '1.0.0',
    'body' => [
        'id' => $txid,
        'amount' => round((crc32($txid) % 100000) / 100, 2),
        'endToEndId' => $endToEndId,
        'transactionType' => 'RECEIVEPIX',
        'paymentType' => 'IMMEDIATE',
        'status' => 'CONFIRMED',
    ] + ($medRootEndToEndId !== null ? ['medRootEndToEndId' => $medRootEndToEndId] : []),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
