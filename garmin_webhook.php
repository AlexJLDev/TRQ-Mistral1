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
/* Garde fatale autonome (avant tout require) : un crash de lib.php (parse error, version PHP
du serveur trop ancienne) ne doit pas rester invisible — journalisé dans data/garmin_webhook_fatal.log
même si bootstrap_errors() n'a jamais pu démarrer. */
register_shutdown_function(function (): void {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        @file_put_contents(__DIR__ . '/data/garmin_webhook_fatal.log', date('c') . ' ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line'] . "\n", FILE_APPEND);
    }
});
require_once __DIR__ . '/lib.php';
bootstrap_errors(true);

header('Content-Type: application/json');
while (ob_get_level() > 0) ob_end_clean();

function garmin_wh_fail(int $code, string $msg): void {
    /* Tout rejet est journalisé (config globale) : visible dans « Dernière réception » de la carte Garmin. */
    try { gcfg_set('garmin_webhook_last', json_encode(['when' => time(), 'error' => 'HTTP ' . $code . ' — ' . $msg], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
    garmin_wh_ring('rejet HTTP ' . $code, ['msg' => $msg]);
    garmin_file_log('rejet HTTP ' . $code, ['msg' => $msg]);
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

/* UserId Garmin en attente d'attribution (install multi-comptes : plusieurs comptes Garmin connectés,
   le webhook ne peut pas deviner à quel compte TRQ lier le push). Affiché dans la carte Garmin avec
   bouton « Attribuer » — le claim stocke garmin_user_id et le prochain push (retry horaire) s'importe. */
function garmin_wh_pending_uid(string $uid): void {
    try {
        $l = json_decode((string)gcfg('garmin_pending_uids', '[]'), true) ?: [];
        $l = array_values(array_filter($l, fn($x) => ($x['uid'] ?? '') !== $uid));
        array_unshift($l, ['uid' => $uid, 'when' => time()]);
        gcfg_set('garmin_pending_uids', json_encode(array_slice($l, 0, 10), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {}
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
            'ip'      => (string)($_SERVER['REMOTE_ADDR'] ?? '?') . (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) ? ' (xff ' . (string)$_SERVER['HTTP_X_FORWARDED_FOR'] . ')' : ''),
        ], $extra));
        gcfg_set('garmin_webhook_log', json_encode(array_slice($log, 0, 20), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {}
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    /* Auto-test navigateur : ouvrir l'URL du webhook (token inclus) sans POST.
       "version":3 prouve que le code déployé est à jour ; php/build montrant version PHP
       et date du fichier serveur, un déploiement non fait ou un fatal se voit immédiatement. */
    $pingTok = trim((string)($_GET['token'] ?? ''));
    $gtokPing = trim((string)gcfg('garmin_webhook_token', ''));
    $valid = $gtokPing !== '' && $pingTok !== '' && hash_equals($gtokPing, $pingTok);
    if (!$valid) { try { $valid = garmin_db_for_webhook_token($pingTok) !== null; } catch (Throwable $e) {} }
    http_response_code($valid ? 200 : 403);
    garmin_wh_ring('auto-test GET', ['msg' => $valid ? 'token valide' : 'token invalide']);
    garmin_file_log('auto-test GET', ['msg' => $valid ? 'token valide' : 'token invalide']);
    echo json_encode(['ok' => $valid, 'token' => $valid ? 'valide' : 'invalide', 'endpoint' => 'garmin_webhook', 'version' => 3, 'php' => PHP_VERSION, 'build' => date('d/m H:i', (int)@filemtime(__FILE__))]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') garmin_wh_fail(405, 'POST requis.');
$raw = (string)file_get_contents('php://input');
if (trim($raw) === '') garmin_wh_fail(400, 'Corps vide.');

/* IMPORTANT : aucun cfg()/db() ici — pas de session.
   Authentification, par ordre de priorité (doc Activity API 2.1 §3-4 : les push Garmin officiels
   n'ont NI token NI signature — auth = URL déclarée + plages IP Garmin) :
     1. jeton GLOBAL d'application dans l'URL (app_cfg d'auth.sqlite) : base résolue via userId du payload ;
     2. jeton PAR UTILISATEUR (installations existantes) : scanné comme avant ;
     3. push sans token ni signature : accepté si JSON valide avec userId (IP source journalisée). */
function garmin_wh_user_id(array $j): string {
    $guserId = (string)($j['userId'] ?? '');
    /* Le userId est placé DANS chaque résumé, pas à la racine du push — et les types de résumés
       évoluent côté Garmin (stressDetails, epochs, dailies…) : on scanne GÉNÉRIQUEMENT toutes les
       listes du payload au lieu d'une liste figée de clés. */
    if ($guserId === '') {
        foreach ($j as $v) {
            if (is_array($v) && isset($v[0]) && is_array($v[0]) && !empty($v[0]['userId'])) { $guserId = (string)$v[0]['userId']; break; }
        }
    }
    if ($guserId === '' && isset($j[0]) && is_array($j[0])) $guserId = (string)($j[0]['userId'] ?? '');
    return $guserId;
}

/* Notification de DÉRÉGISTRATION (doc §8.2 : items {userId, deregisterTimeInSeconds} SANS callbackURL —
   c'est le payload sans userId détectable avant ajout de la liste « deregistrations » au scan) :
   l'utilisateur a révoqué l'app côté Garmin → on déconnecte le compte TRQ correspondant
   (suppression des réglages garmin_% : tokens, userId, journal…) et on ACK 200. */
function garmin_wh_is_dereg(array $j): bool {
    return !empty($j['deregistrations']) && is_array($j['deregistrations']);
}

function garmin_wh_handle_dereg(array $j): void {
    $uids = [];
    foreach ($j['deregistrations'] as $d) {
        $u = is_array($d) ? trim((string)($d['userId'] ?? '')) : '';
        if ($u !== '') $uids[] = $u;
    }
    foreach ($uids ?: [''] as $u) {
        $db = $u === '' ? null : garmin_find_db($u);
        try {
            if ($db) $db->exec("DELETE FROM settings WHERE k LIKE 'garmin_%'");
        } catch (Throwable $e) {}
        garmin_wh_ring('dérégistration Garmin — ' . ($db ? 'compte TRQ déconnecté' : 'aucun compte TRQ lié'), ['uid' => $u === '' ? '?' : substr($u, 0, 8) . '…']);
        garmin_file_log('dérégistration Garmin', ['uid' => $u === '' ? '?' : substr($u, 0, 8) . '…', 'msg' => $db ? 'compte TRQ déconnecté' : 'aucun compte TRQ lié'], $db);
    }
    echo json_encode(['response' => 'ACKNOWLEDGED', 'deregistration' => true]);
    exit;
}

/* Filet de sécurité : JSON valide mais aucun type connu (ni userId, ni callbackURL, ni liste connue).
   ACK 200 : un non-200 serait retenté chaque heure pendant 7 j (doc §8) pour un payload
   qu'on ne saura de toute façon jamais traiter. */
function garmin_wh_ack_unknown(array $j): void {
    garmin_wh_ring('type de payload non reconnu — ACK', ['msg' => 'clés : ' . implode(', ', array_slice(array_keys($j), 0, 8))]);
    garmin_file_log('type de payload non reconnu — ACK', ['msg' => 'clés : ' . implode(', ', array_slice(array_keys($j), 0, 8))]);
    echo json_encode(['response' => 'ACKNOWLEDGED', 'unknown' => true]);
    exit;
}

/* Un ping (doc §8.2) contient des callbackURL — exposée à garmin_find_db_or_adopt pour la sonde
   d'appariement (rappel avec le Bearer de chaque base ; seule la bonne obtient 200). */
$j0 = json_decode($raw, true);
$GLOBALS['garmin_wh_probe_url'] = '';
if (is_array($j0)) {
    foreach ($j0 as $v) {
        if (is_array($v) && !empty($v[0]['callbackURL'])) { $GLOBALS['garmin_wh_probe_url'] = (string)$v[0]['callbackURL']; break; }
    }
}
$isPing = is_array($j0) && garmin_payload_is_ping($j0);

/* Résumés contenus dans un push direct (summaryId et/ou horodatage de départ) — exposés à
   garmin_probe_push_owner : retrouvés via l'API pull dans les données d'un seul compte connecté →
   appariement déterministe sans backfill. Scan GÉNÉRIQUE de toutes les listes du payload, avec ou
   sans summaryId (les types wellness récents s'en passent) : la clé d'origine sert à interroger le
   bon endpoint pull, l'horodatage (startTimeInSeconds, summaryStartTimeInSeconds ou calendarDate)
   au matching par donnée. */
$GLOBALS['garmin_wh_push_summaries'] = [];
if (is_array($j0)) {
    foreach ($j0 as $pk => $v) {
        if (!is_array($v)) continue;
        foreach ($v as $it) {
            if (!is_array($it)) continue;
            $sid = (string)($it['summaryId'] ?? '');
            $start = (int)($it['startTimeInSeconds']
                ?? ($it['summary']['startTimeInSeconds'] ?? 0)
                ?: (int)($it['summaryStartTimeInSeconds']
                    ?? ($it['summary']['summaryStartTimeInSeconds'] ?? 0)
                    ?: (isset($it['calendarDate']) ? (int)strtotime((string)$it['calendarDate'] . ' 12:00:00') : 0)));
            if ($sid === '' && $start === 0) continue;
            $GLOBALS['garmin_wh_push_summaries'][] = ['sid' => $sid, 'start' => $start, 'key' => (string)$pk];
        }
    }
}

$tok = trim((string)($_GET['token'] ?? ''));
$pdo = null;
$gtok = trim((string)gcfg('garmin_webhook_token', ''));
if ($gtok !== '' && $tok !== '' && hash_equals($gtok, $tok)) {
    $j = $j0;
    if (is_array($j)) {
        if (garmin_wh_is_dereg($j)) garmin_wh_handle_dereg($j);
        $guserId = garmin_wh_user_id($j);
        if ($guserId === '') garmin_wh_ack_unknown($j);
    } else {
        garmin_wh_fail(400, 'Payload JSON invalide.');
    }
    $pdo = garmin_find_db_or_adopt($guserId);
    if (!$pdo) {
        garmin_wh_pending_uid($guserId);
        if ($isPing) { garmin_wh_ring('ping ACK — attribution en cours', ['msg' => (string)($GLOBALS['garmin_adopt_err'] ?? ''), 'uid' => substr($guserId, 0, 8) . '…']); garmin_file_log('ping ACK — attribution en cours', ['uid' => substr($guserId, 0, 8) . '…', 'msg' => (string)($GLOBALS['garmin_adopt_err'] ?? '')]); echo json_encode(['response' => 'ACKNOWLEDGED', 'pending' => true]); exit; }
        garmin_wh_fail(403, 'Aucun compte TRQ lié à cet utilisateur Garmin (' . substr($guserId, 0, 8) . '…) — ' . (string)($GLOBALS['garmin_adopt_err'] ?? 'compte Garmin non trouvé'));
    }
} else {
    $pdo = garmin_db_for_webhook_token($tok);
    if (!$pdo) {
        /* Push officiel du portail Activity API 2.1 (doc §3-4) : PAS de token (le portail strip les
           paramètres de l'URL) et PAS de signature — auth = URL déclarée + plages IP Garmin.
           On accepte le push si JSON valide avec userId ; l'IP source est journalisée. */
        $j = $j0;
        if (is_array($j)) {
            if (garmin_wh_is_dereg($j)) garmin_wh_handle_dereg($j);
            $guserId = garmin_wh_user_id($j);
            if ($guserId === '') garmin_wh_ack_unknown($j);
        } else {
            garmin_wh_fail(400, 'Payload JSON invalide.');
        }
        garmin_wh_ring('push sans token/signature — accepté (userId ' . substr($guserId, 0, 8) . '…)', ['body' => mb_substr($raw, 0, 400)]);
        garmin_file_log('push sans token/signature — accepté', ['uid' => substr($guserId, 0, 8) . '…', 'body' => mb_substr($raw, 0, 300)]);
        $pdo = garmin_find_db_or_adopt($guserId);
        if (!$pdo) {
            garmin_wh_pending_uid($guserId);
            /* Ping : TOUJOURS ACK 200 (doc §8 — un ping non-200 est retenté chaque heure pendant 7 j).
               L'appariement se fera au push suivant (backfill déclenché côté garmin_find_db_or_adopt). */
            if ($isPing) { garmin_wh_ring('ping ACK — attribution en cours', ['msg' => (string)($GLOBALS['garmin_adopt_err'] ?? ''), 'uid' => substr($guserId, 0, 8) . '…']); garmin_file_log('ping ACK — attribution en cours', ['uid' => substr($guserId, 0, 8) . '…', 'msg' => (string)($GLOBALS['garmin_adopt_err'] ?? '')], $pdo); echo json_encode(['response' => 'ACKNOWLEDGED', 'pending' => true]); exit; }
            garmin_wh_fail(403, 'Aucun compte TRQ lié à cet utilisateur Garmin (' . substr($guserId, 0, 8) . '…) — ' . (string)($GLOBALS['garmin_adopt_err'] ?? 'compte Garmin non trouvé'));
        }
    }
}

/* Contrôle additionnel : client-id exposé par Garmin dans les en-têtes du push (réglage global) */
$cid = trim((string)($_SERVER['HTTP_GARMIN_CLIENT_ID'] ?? ''));
try {
    $myCid = garmin_client_creds()[0];
    if ($myCid !== '' && $cid !== '' && !hash_equals($myCid, $cid)) garmin_wh_fail(403, 'Client Garmin inconnu.');
} catch (Throwable $e) {}

try {
    /* Les pushs Garmin (résumé + ping FIT) arrivent souvent en parallèle sur la même base SQLite :
       en cas de « database is locked » (exception ou erreur remontée dans res.errors), on retente —
       le résumé est un upsert idempotent et le FIT est en cache, un retry est sans risque. */
    $whRes = null;
    for ($whTry = 0; $whTry < 3; $whTry++) {
        try {
            $whRes = garmin_webhook_process($pdo, $raw);
        } catch (Throwable $e) {
            if ($whTry === 2 || !str_contains($e->getMessage(), 'database is locked')) throw $e;
            garmin_file_log('base verrouillée — nouvelle tentative du push', ['essai' => $whTry + 2], $pdo);
            sleep(2);
            continue;
        }
        $whLocked = array_filter((array)($whRes['errors'] ?? []), fn($x) => str_contains((string)$x, 'database is locked'));
        if (!$whLocked || $whTry === 2) break;
        garmin_file_log('base verrouillée — nouvelle tentative du push', ['essai' => $whTry + 2], $pdo);
        sleep(2);
    }
    garmin_wh_ring('push traité', ['res' => $whRes, 'body' => mb_substr($raw, 0, 300)]);
    garmin_file_log('push traité', ['res' => $whRes, 'body' => mb_substr($raw, 0, 300)], $pdo);
} catch (Throwable $e) {
    /* ACK quand même : si Garmin ne reçoit pas d'ack, il redirigera le payload en boucle.
       L'erreur est journalisée dans garmin_webhook_last pour la carte Paramètres. */
    try { garmin_cfg_set($pdo, 'garmin_webhook_last', json_encode(['when' => time(), 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e2) {}
    garmin_wh_ring('erreur traitement', ['msg' => $e->getMessage(), 'body' => mb_substr($raw, 0, 300)]);
    garmin_file_log('erreur traitement', ['msg' => $e->getMessage(), 'body' => mb_substr($raw, 0, 300)], $pdo);
    echo GARMIN_WEBHOOK_ACK;
    exit;
}
echo GARMIN_WEBHOOK_ACK;
