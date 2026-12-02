<?php

# /cslabs/charge/{ref}/armar-recusa-cancelamento — gatilho de teste do mock.
# NÃO existe na Celcoin.
#
#   POST   {"http":403}                          arma a recusa do PRÓXIMO DELETE
#   POST   {"http":400,"errorCode":"…","message":"…"}   idem, com envelope de erro
#   GET                                          mostra se está armada
#   DELETE                                       desarma sem consumir
#
# {ref} é qualquer referência que o `findCharge` resolve: transactionId,
# externalId, linha digitável ou código de barras. O id nasce no app, então
# armar por nome mágico no externalId não serve — daí este gatilho.
#
# A recusa é consumida pelo primeiro DELETE da cobrança, venha pela rota V1
# (`/v1/charge/{externalId}`) ou V2 (`/baas/v2/charge/{txid}`). A cobrança
# continua viva — pagável pelo `/baas/v2/charge/{txid}/pagar`.
#
# Grava no escopo do DONO da cobrança (como o `/pagar`), então pode ser chamado
# sem bearer, do navegador ou por curl.

include_once __DIR__ . '/api-stream.php';

use App\Core\Cslabs;

header('Content-Type: application/json');

$referencia = (string) ($web->args->ref ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$body = Cslabs::requestBody();
$body = is_array($body) ? $body : [];

$resultado = match ($method) {
    'POST', 'PUT' => Cslabs::armChargeCancelRefusal($referencia, $body),
    'DELETE' => Cslabs::disarmChargeCancelRefusal($referencia),
    'GET' => Cslabs::chargeCancelRefusalState($referencia),
    default => [
        'http' => 405,
        'body' => [
            'status' => 'ERROR',
            'version' => '1.0.0',
            'error' => ['errorCode' => 'CSLAB405', 'message' => 'Use POST (armar), GET (consultar) ou DELETE (desarmar).'],
        ],
    ],
};

http_response_code($resultado['http']);
echo json_encode($resultado['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
