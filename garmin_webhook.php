<?php
/* Garmin webhooks push — endpoint appelé PAR GARMIN (server-to-server, SANS session utilisateur).

   Enregistre dans le portail développeur Garmin (chaque endpoint push) :
     <origine>/garmin_webhook.php?token=<garmin_webhook_token>
   (le token est affiché/copiable dans la carte Garmin des Paramètres ; il refait
   le lien entre le push et la bonne base utilisateur — aucun autre secret exposé).

   Répond {"response": "ACKNOWLEDGED"} (format attendu par Garmin), puis importe :
     - ACTIVITY_SUMMARY  → activities (séances détaillées, sport déduit du type)
     - MANUAL_ACTIVITY / MANUALLY_UPDATED_ACTIVITY → activities (séance créée/modifiée manuellement dans Garmin Connect — pas de fichier FIT)
     - DAILY_SUMMARY     → wellness (FC repos…)
     - SLEEP_SUMMARY     → wellness (durée + score de sommeil)
     - HRV_SUMMARY       → wellness (rMSSD nuit)
     - USERMETRICS / BODYCOMPOSITION → wellness (poids)
   Multi-utilisateurs : le payload contient userId → routage vers la bonne base
   (settings.garmin_user_id) ; usage mono-utilisateur : data/app.sqlite.
*/
require_once __DIR__ . '/lib.php';
bootstrap_errors(true);

header('Content-Type: application/json');
while (ob_get_level() > 0) ob_end_clean();

function garmin_wh_fail(int $code, string $msg): void {
    /* Tout rejet est journalisé (config globale) : visible dans « Dernière réception » de la carte Garmin. */
    try { gcfg_set('garmin_webhook_last', json_encode(['when' => time(), 'error' => 'HTTP ' . $code . ' — ' . $msg], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
    garmin_wh_ring('rejet HTTP ' . $code, ['msg' => $msg]);
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

/* Journal brut des 20 derniers appels du webhook (tout push, tout rejet, auto-test) —
   consultable dans la carte Garmin (bloc admin) : montre si Garmin pousse réellement et ce qu'il envoie. */
function garmin_wh_ring(string $outcome, array $extra = []): void {
    try {
        $log = json_decode((string)gcfg('garmin_webhook_log', '[]'), true) ?: [];
        array_unshift($log, array_merge([
            'when'    => time(),
            'outcome' => $outcome,
            'sig'     => trim((string)($_SERVER['HTTP_X_GARMIN_SIGNATURE'] ?? '')) !== '' ? 'oui' : 'non',
            'tok'     => trim((string)($_GET['token'] ?? '')) !== '' ? 'oui' : 'non',
        ], $extra));
        gcfg_set('garmin_webhook_log', json_encode(array_slice($log, 0, 20), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {}
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Auto-test navigateur : ouvrir l'URL du webhook (token inclus) sans POST.
       "version":2 prouve aussi que le code déployé est à jour. */
    $pingTok = trim((string)($_GET['token'] ?? ''));
    $gtokPing = trim((string)gcfg('garmin_webhook_token', ''));
    $valid = $gtokPing !== '' && $pingTok !== '' && hash_equals($gtokPing, $pingTok);
    if (!$valid) { try { $valid = garmin_db_for_webhook_token($pingTok) !== null; } catch (Throwable $e) {} }
    http_response_code($valid ? 200 : 403);
    garmin_wh_ring('auto-test GET', ['msg' => $valid ? 'token valide' : 'token invalide']);
    echo json_encode(['ok' => $valid, 'token' => $valid ? 'valide' : 'invalide', 'endpoint' => 'garmin_webhook', 'version' => 2]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') garmin_wh_fail(405, 'POST requis.');
$raw = (string)file_get_contents('php://input');
if (trim($raw) === '') garmin_wh_fail(400, 'Corps vide.');

/* IMPORTANT : aucun cfg()/db() ici — pas de session.
   Authentification, par ordre de priorité :
     1. signature officielle des push Garmin : HMAC-SHA1 du corps avec le client_secret
        (en-tête X-Garmin-Signature) — c'est LA méthode du portail, qui SUPPRIME le ?token= de l'URL
        enregistrée (les paramètres de requête ne survivent pas à la sauvegarde) ;
     2. jeton GLOBAL d'application dans l'URL (app_cfg d'auth.sqlite) : base résolue via userId du payload ;
     3. jeton PAR UTILISATEUR (installations existantes) : scanné comme avant. */
function garmin_wh_user_id(array $j): string {
    $guserId = (string)($j['userId'] ?? '');
    /* Activity API 2.1 : le userId est placé DANS chaque résumé, pas à la racine du push
       (ex. {"activityFiles":[{"userId":…,…}]}) — on le cherche donc aussi dans les listes connues. */
    if ($guserId === '') {
        foreach (['activities', 'activityFiles', 'activityDetails', 'moveIQActivities', 'manualActivities', 'manuallyUpdatedActivities', 'dailies', 'sleeps', 'hrvs', 'hrv', 'usermetrics', 'bodyComps', 'pulseox', 'epochs'] as $lk) {
            if (!empty($j[$lk][0]['userId'])) { $guserId = (string)$j[$lk][0]['userId']; break; }
        }
    }
    if ($guserId === '' && isset($j[0]) && is_array($j[0])) $guserId = (string)($j[0]['userId'] ?? '');
    return $guserId;
}

$tok = trim((string)($_GET['token'] ?? ''));
$pdo = null;
$gtok = trim((string)gcfg('garmin_webhook_token', ''));
if ($gtok !== '' && $tok !== '' && hash_equals($gtok, $tok)) {
    $j = json_decode($raw, true);
    $guserId = is_array($j) ? garmin_wh_user_id($j) : '';
    if ($guserId === '') garmin_wh_fail(400, 'Payload sans userId (racine ni résumés).');
    $pdo = garmin_find_db_or_adopt($guserId);
    if (!$pdo) garmin_wh_fail(403, 'Aucun compte TRQ lié à cet utilisateur Garmin.');
} else {
    $pdo = garmin_db_for_webhook_token($tok);
    if (!$pdo) {
        /* Push officiel du portail : pas de token dans l'URL → signature HMAC-SHA1 du corps (client_secret). */
        $sig = trim((string)($_SERVER['HTTP_X_GARMIN_SIGNATURE'] ?? ''));
        $secret = '';
        try { [, $secret] = garmin_client_creds(); } catch (Throwable $e) {}
        $expected = $secret !== '' ? base64_encode(hash_hmac('sha1', $raw, $secret, true)) : '';
        $got = preg_replace('~^HMAC-SHA1\s*~i', '', $sig);
        if ($expected === '' || $got === null || !hash_equals($expected, trim($got))) {
            garmin_wh_fail(403, $sig !== '' ? 'Signature Garmin invalide.' : 'Token de webhook invalide (et aucune signature Garmin — push non authentifié).');
        }
        $j = json_decode($raw, true);
        $guserId = is_array($j) ? garmin_wh_user_id($j) : '';
        if ($guserId === '') garmin_wh_fail(400, 'Payload sans userId (racine ni résumés).');
        $pdo = garmin_find_db_or_adopt($guserId);
        if (!$pdo) garmin_wh_fail(403, 'Aucun compte TRQ lié à cet utilisateur Garmin.');
    }
}

/* Contrôle additionnel : client-id exposé par Garmin dans les en-têtes du push (réglage global) */
$cid = trim((string)($_SERVER['HTTP_GARMIN_CLIENT_ID'] ?? ''));
try {
    $myCid = garmin_client_creds()[0];
    if ($myCid !== '' && $cid !== '' && !hash_equals($myCid, $cid)) garmin_wh_fail(403, 'Client Garmin inconnu.');
} catch (Throwable $e) {}

try {
    $whRes = garmin_webhook_process($pdo, $raw);
    garmin_wh_ring('push traité', ['res' => $whRes, 'body' => mb_substr($raw, 0, 300)]);
} catch (Throwable $e) {
    /* ACK quand même : si Garmin ne reçoit pas d'ack, il redirigera le payload en boucle.
       L'erreur est journalisée dans garmin_webhook_last pour la carte Paramètres. */
    try { garmin_cfg_set($pdo, 'garmin_webhook_last', json_encode(['when' => time(), 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e2) {}
    garmin_wh_ring('erreur traitement', ['msg' => $e->getMessage(), 'body' => mb_substr($raw, 0, 300)]);
    echo GARMIN_WEBHOOK_ACK;
    exit;
}
echo GARMIN_WEBHOOK_ACK;
