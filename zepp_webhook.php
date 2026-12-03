<?php
/* Zepp data callback — endpoint appelé PAR ZEPP (server-to-server, SANS session utilisateur).

   Enregistre dans le portail Zepp comme « Data Callback URL » de l'application :
     <origine>/zepp_webhook.php?token=<zepp_webhook_token>
   (le token est affiché/copiable dans la carte Zepp des Paramètres ; il refait
   le lien entre l'événement et la bonne base utilisateur).

   Deux modèles de livraison Zepp sur CE endpoint :
     - SÉANCES (« ping-pull ») : Zepp annonce une séance finie → TRQ télécharge
       le .FIT depuis l'URL de l'événement (Bearer obligatoire, lien à usage
       unique) → fit_lib.php → analyse complète.
     - SANTÉ (« push ») : sommeil / HRV / poids poussés en JSON → wellness.

   Corps : tableau JSON dont les éléments sont des JSON sérialisés en chaînes
   (double décodage — particularité Zepp). Les webhooks des nouveaux partenaires
   ne sont PAS signés ; l'authentification = secret dans l'URL (comme chez Garmin).
   Zepp attend une réponse 2xx en moins de 30 s → on ACK d'abord, l'import est
   rapide mais un échec ne doit jamais provoquer de boucle de redelivery bloquante.
*/
require_once __DIR__ . '/lib.php';
bootstrap_errors(true);

header('Content-Type: application/json');
while (ob_get_level() > 0) ob_end_clean();

function zepp_wh_fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') zepp_wh_fail(405, 'POST requis.');
$raw = (string)file_get_contents('php://input');
if (trim($raw) === '') zepp_wh_fail(400, 'Corps vide.');

/* IMPORTANT : aucun cfg()/db() ici — pas de session.
   Authentification = token secret dans l'URL. Deux cas :
     - jeton GLOBAL d'application (app_cfg d'auth.sqlite) : la base utilisateur est
       résolue via le userId du payload (routage multi-utilisateurs) ;
     - jeton PAR UTILISATEUR (installations existantes) : scanné comme avant. */
$tok = trim((string)($_GET['token'] ?? ''));
$pdo = null;
$ztok = trim((string)gcfg('zepp_webhook_token', ''));
if ($ztok !== '' && $tok !== '' && hash_equals($ztok, $tok)) {
    /* userId Zepp dans le payload (le champ exact peut varier selon l'événement) */
    $zuserId = '';
    $events = zepp_webhook_events($raw);
    foreach ($events as $ev) {
        $zuserId = zepp_str($ev, ['userId', 'user_id', 'zeppUserId']);
        if ($zuserId !== '') break;
    }
    $pdo = $zuserId !== '' ? zepp_find_db($zuserId) : null;
    if (!$pdo) {
        /* mono-utilisateur : la première base liée à Zepp fait l'affaire */
        $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
        $mono = data_dir() . '/app.sqlite';
        if (is_file($mono)) $paths[] = $mono;
        foreach (array_slice($paths, 0, 200) as $p) {
            $cand = zepp_open_db($p);
            if (!$cand) continue;
            if (trim((string)zepp_cfg_get($cand, 'zepp_refresh_token', '')) !== '') { $pdo = $cand; break; }
        }
    }
    if (!$pdo) zepp_wh_fail(403, 'Aucun compte TRQ lié à Zepp.');
} else {
    $pdo = zepp_db_for_webhook_token($tok);
    if (!$pdo) zepp_wh_fail(403, 'Token de webhook invalide.');
}

try {
    $res = zepp_webhook_process($pdo, $raw);
    echo json_encode(['ok' => true, 'res' => $res]);
} catch (Throwable $e) {
    /* ACK quand même : si Zepp ne reçoit pas de 2xx, il relivrera l'événement en boucle.
       L'erreur est journalisée dans zepp_webhook_last pour la carte Paramètres. */
    try { zepp_cfg_set($pdo, 'zepp_webhook_last', json_encode(['when' => time(), 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e2) {}
    echo json_encode(['ok' => true]);
}
