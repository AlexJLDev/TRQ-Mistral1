<?php
require_once __DIR__ . '/fit_lib.php';

/* Garmin Connect — interconnexion TRQ ⇄ Garmin (Connect Developer Program, accès Starter).

   Programme réouvert le 21 octobre 2026. Accès Starter = OAuth 2.0 + PKCE,
   livraison PUSH uniquement (pas de pull, pas d'historique) :

     1. SANTÉ / ACTIVITÉS (Health + Activity API)  → Garmin POUSSE les données
        vers les URLs de rappel (webhooks) enregistrées dans le portail
        développeur → endpoint TRQ : garmin_webhook.php (ACK + import).
        Les séances arrivent en 3 flux complémentaires : résumé (ACTIVITY_SUMMARY),
        échantillons 1 Hz (activityDetails) et fichier complet .FIT/.TCX/.GPX
        (activityFiles, callbackURL téléchargeable 24 h UNE fois → parseur
        fit_lib.php → page d'analyse complète comme intervals.icu).
     2. ENTRAÎNEMENTS (Training API)            → TRQ PUSSE les séances
        structurées vers le calendrier Garmin Connect ; la montre les récupère
        à la synchro suivante (POST /workoutportal/workout/v2
        + planification à une date).

   Activation (une seule fois, dans le portail développeur Garmin) :
     - Clé app : renseigner garmin_client_id + garmin_client_secret (carte Garmin
       des Paramètres — chiffrés automatiquement via cfg_set).
     - URL de rappel OAuth : <origine>/oauth_garmin.php
     - URLs de rappel webhooks (tous les endpoints push) : <origine>/garmin_webhook.php?token=<garmin_webhook_token>
       (le token est affiché dans la carte Garmin des Paramètres et généré
       automatiquement à la première ouverture de la carte).

   Clés de configuration :
     - garmin_client_id        (public — réglage GLOBAL d'application, table app_cfg d'auth.sqlite,
                               repli sur settings utilisateur pour les installations existantes)
     - garmin_client_secret    (idem global, chiffré AES-256-GCM automatiquement via gcfg_set)
     - garmin_access_token     (par utilisateur, chiffré)
     - garmin_refresh_token    (chiffré)
     - garmin_token_exp        (expiration du token, timestamp unix)
     - garmin_user_id          (userId Garmin — sert à router les webhooks multi-utilisateurs)
     - garmin_user_display     (identifiant affiché après liaison)
     - garmin_permissions      (JSON : droits accordés par l'utilisateur côté Garmin)
     - garmin_webhook_token    (secret dans l'URL du webhook — réglage GLOBAL d'application :
                               Garmin pousse tous les utilisateurs vers la même URL)
     - garmin_webhook_last     (JSON : dernier webhook reçu — diagnostic)
     - garmin_pushed           (JSON : {id séance planifiée => {gid, date, name, ts}})
     - garmin_last_push        (JSON : dernière requête/réponse Training API — diagnostic)
*/

/* Endpoints Garmin (programme réouvert 21/10/2026 — OAuth 2.0 PKCE) */
const GARMIN_SSO_AUTHORIZE = 'https://connect.garmin.com/oauth2Confirm';
const GARMIN_SSO_TOKEN     = 'https://connectapi.garmin.com/di-oauth2-service/oauth/token';
const GARMIN_API_BASE      = 'https://apis.garmin.com';
const GARMIN_WEBHOOK_ACK   = '{"response": "ACKNOWLEDGED"}';

/** Identifiants OAuth de l'APPLICATION (délivrés une seule fois sur le portail développeur Garmin) :
    réglage global d'abord (gcfg, partagé par tous les comptes). AUTO-MIGRATION : tant que le
    global est vide, les clés saisies dans une base utilisateur (installations antérieures) sont
    promues en global à la première utilisation — y compris déclenchée par un NOUVEAU compte
    (scan des bases, comme pour le webhook). Écriture idempotente, aucune re-saisie nécessaire. */
function garmin_client_creds(): array {
    $id = trim((string)gcfg('garmin_client_id', ''));
    $sec = trim((string)gcfg('garmin_client_secret', ''));
    if ($id === '' || $sec === '') {
        try {                                                            // 1) cfg du compte courant (peut échouer hors session)
            $uid = trim((string)cfg('garmin_client_id', ''));
            $usec = trim((string)cfg('garmin_client_secret', ''));
            if ($id === '' && $uid !== '') { $id = $uid; gcfg_set('garmin_client_id', $uid); }
            if ($sec === '' && $usec !== '') { $sec = $usec; gcfg_set('garmin_client_secret', $usec); }
        } catch (Throwable $e) {}
        if ($id === '' || $sec === '') {
            garmin_migrate_app_creds();                                  // 2) scan des bases (autre compte)
            $id = trim((string)gcfg('garmin_client_id', ''));
            $sec = trim((string)gcfg('garmin_client_secret', ''));
        }
    }
    return [$id, $sec];
}

/** Cherche les clés Garmin dans les bases utilisateurs (installation antérieure : clés dans le
    cfg d'un compte) et les promeut en réglage global. Appelé seulement tant que le global est vide. */
function garmin_migrate_app_creds(): void {
    $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
    $mono = data_dir() . '/app.sqlite';
    if (is_file($mono)) $paths[] = $mono;
    foreach (array_slice($paths, 0, 100) as $p) {
        $pdo = garmin_open_db($p);
        if (!$pdo) continue;
        try {
            $id = trim((string)$pdo->query("SELECT v FROM settings WHERE k='garmin_client_id'")->fetchColumn());
            if ($id === '') continue;
            $sec = trim((string)$pdo->query("SELECT v FROM settings WHERE k='garmin_client_secret'")->fetchColumn());
            if ($sec === '') continue;
            $plain = dec_secret($sec);                                   // tolérant : '' si illisible
            if ($plain === '') continue;                                 // ne pas propager une valeur corrompue
            gcfg_set('garmin_client_id', $id);
            gcfg_set('garmin_client_secret', $plain);
            return;
        } catch (Throwable $e) {}
    }
}

/**
 * Générateur PKCE : crée le code_verifier et rend la paire.
 * Copies : ① session PHP ② copie durable en base (garmin_pkce, 15 min) —
 * nécessaire car require_login() ferme la session et que le cookie de session
 * peut être perdu/régénéré pendant le passage chez Garmin (le callback arrive
 * alors avec une session neuve et un code_verifier vide → erreur Garmin
 * « code_verifier must be provided »).
 */
function garmin_pkce_pair(): array {
    $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
    try { cfg_set('garmin_pkce', json_encode(['v' => $verifier, 't' => time()], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['garmin_pkce_verifier'] = $verifier;
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    return [$verifier, $challenge];
}
function garmin_pkce_verifier(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $v = (string)($_SESSION['garmin_pkce_verifier'] ?? '');
    if ($v !== '') return $v;
    /* Repli : la copie posée en base au start (valable 15 min). */
    try {
        $rec = json_decode((string)cfg('garmin_pkce', ''), true);
        if (is_array($rec) && !empty($rec['v']) && (time() - (int)($rec['t'] ?? 0)) < 900) return (string)$rec['v'];
    } catch (Throwable $e) {}
    return '';
}

/** URL de rappel OAuth à enregistrer chez Garmin : <origine de l'app>/oauth_garmin.php (gère les installs en sous-dossier, ex. /trq/). */
function garmin_redirect_uri(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string)cfg('trust_proxy', '0') === '1';           // hébergé derrière un proxy (LWS, InfinityFree…)
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');   // '/trq' en MAMP, '' à la racine
    if ($dir === '.' || $dir === '/') $dir = '';
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/oauth_garmin.php';
}

/** Base d'URL sans le nom de fichier OAuth (pour construire l'URL du webhook). */
function garmin_redirect_uri_url_base(): string {
    $u = garmin_redirect_uri();
    return (string)preg_replace('~/oauth_garmin\.php$~', '', $u);
}

/** URL du webhook push à enregistrer dans le portail Garmin (token inclus). */
function garmin_webhook_uri(): string {
    $tok = trim((string)gcfg('garmin_webhook_token', ''));
    if ($tok === '') {
        /* Auto-migration : promeut le jeton utilisateur existant (URL déjà enregistrée dans le
           portail Garmin) au lieu d'en générer un nouveau qui casserait le push. */
        try { $tok = trim((string)cfg('garmin_webhook_token', '')); } catch (Throwable $e) {}
        if ($tok === '') {                                               // jeton posé dans une AUTRE base utilisateur
            $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
            $mono = data_dir() . '/app.sqlite';
            if (is_file($mono)) $paths[] = $mono;
            foreach (array_slice($paths, 0, 100) as $p) {
                $pdo2 = garmin_open_db($p);
                if (!$pdo2) continue;
                try {
                    $t = trim((string)$pdo2->query("SELECT v FROM settings WHERE k='garmin_webhook_token'")->fetchColumn());
                    if ($t !== '') { $tok = $t; break; }
                } catch (Throwable $e) {}
            }
        }
        if ($tok !== '') gcfg_set('garmin_webhook_token', $tok);
    }
    if ($tok === '') { $tok = bin2hex(random_bytes(24)); gcfg_set('garmin_webhook_token', $tok); }
    return garmin_redirect_uri_url_base() . '/garmin_webhook.php?token=' . $tok;
}

/** Statut de la connexion Garmin — token expiré : renouvellement AUTOMATIQUE silencieux (refresh token Garmin, valable ~1 an et renouvelé à chaque échange). La connexion reste valable jusqu'à la déconnexion volontaire. */
function garmin_status(): array {
    [$clientId, $secret] = garmin_client_creds();
    $token = trim((string)cfg('garmin_access_token', ''));
    $exp   = (int)cfg('garmin_token_exp', '0');
    $rt    = trim((string)cfg('garmin_refresh_token', ''));
    $note  = '';
    $expReload = $exp;
    if ($token !== '' && $exp !== 0 && $exp <= time() && $rt !== '') {
        try {
            garmin_refresh_token();
            $expReload = (int)cfg('garmin_token_exp', '0');
            $note = 'token renouvelé automatiquement';
        } catch (Throwable $e) {
            $note = $e->getMessage();
            /* 4xx = refresh token révoqué côté Garmin → déconnexion réelle ;
               autre erreur (réseau, 5xx) = incident passager, on reste connecté. */
        }
    }
    $expired = $expReload !== 0 && $expReload <= time();
    $badRt = $note !== '' && preg_match('/HTTP 4\\d\\d/', $note) === 1;
    return [
        'configured'   => $clientId !== '' && $secret !== '',            // clés développeur en place
        'connected'    => $token !== '' && (!$expired || ($rt !== '' && !$badRt)), // compte lié + token frais ou renouvelable
        'client_id'    => $clientId,
        'expires_at'   => $expReload,
        'token_note'   => $note,
        'linked_at'    => (int)cfg('garmin_linked_at', '0'),
        'display'      => (string)cfg('garmin_user_display', ''),
        'user_id'      => (string)cfg('garmin_user_id', ''),
        'permissions'  => json_decode((string)cfg('garmin_permissions', '[]'), true) ?: [],
        'webhook_last' => json_decode((string)cfg('garmin_webhook_last', '[]'), true) ?: json_decode((string)gcfg('garmin_webhook_last', '[]'), true) ?: [],   // repli global : push rejeté avant routage utilisateur
        'pushed'       => json_decode((string)cfg('garmin_pushed', '{}'), true) ?: [],
    ];
}

/**
 * URL d'autorisation à ouvrir dans le navigateur (start du flux OAuth 2.0 + PKCE).
 * $popup=true → le mode pop-up est transporté via un préfixe du state ('p'…/ 'r'…),
 * ce qui permet au callback de savoir s'il doit fermer la fenêtre (pop-up) ou rediriger.
 */
function garmin_authorize_url(bool $popup = false): string {
    [, $challenge] = garmin_pkce_pair();
    return GARMIN_SSO_AUTHORIZE . '?' . http_build_query([
        'response_type'         => 'code',
        'client_id'             => garmin_client_creds()[0],
        'redirect_uri'          => garmin_redirect_uri(),
        'scope'                 => 'ACTIVITY_EXPORT HEALTH_EXPORT WORKOUT_IMPORT',
        'state'                 => ($popup ? 'p' : 'r') . bin2hex(random_bytes(8)),
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ]);
}

/** Échange le code d'autorisation contre les tokens (callback oauth_garmin.php). */
function garmin_exchange_code(string $code): array {
    $resp = garmin_http(GARMIN_SSO_TOKEN, [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'code_verifier' => garmin_pkce_verifier(),
        'client_id'     => garmin_client_creds()[0],
        'client_secret' => garmin_client_creds()[1],
        'redirect_uri'  => garmin_redirect_uri(),
    ]);
    if (empty($resp['access_token'])) throw new RuntimeException('Garmin : réponse OAuth inattendue (' . garmin_http_excerpt($resp) . ').');
    garmin_store_tokens($resp);
    try { cfg_set('garmin_pkce', ''); } catch (Throwable $e) {}   // le code est à usage unique : purge le verifier
    return $resp;
}

function garmin_store_tokens(array $resp): void {
    cfg_set('garmin_access_token', (string)$resp['access_token']);
    cfg_set('garmin_refresh_token', (string)($resp['refresh_token'] ?? cfg('garmin_refresh_token', '')));
    cfg_set('garmin_token_exp', (string)(time() + (int)($resp['expires_in'] ?? 3600) - 60));
}

/** Rafraîchit le token d'accès (stocke le NOUVEAU refresh token délivré à chaque appel — exigence Garmin). */
function garmin_refresh_token(): void {
    $rt = trim((string)cfg('garmin_refresh_token', ''));
    if ($rt === '') throw new RuntimeException('Garmin : pas de refresh token — reconnectez le compte.');
    $resp = garmin_http(GARMIN_SSO_TOKEN, [
        'grant_type'    => 'refresh_token',
        'refresh_token' => $rt,
        'client_id'     => garmin_client_creds()[0],
        'client_secret' => garmin_client_creds()[1],
    ]);
    if (empty($resp['access_token'])) throw new RuntimeException('Garmin : rafraîchissement du token échoué (' . garmin_http_excerpt($resp) . ').');
    garmin_store_tokens($resp);
}

/** Garantit un token d'accès frais (refresh automatique si proche de l'expiration) — journalise l'erreur si le renouvellement échoue. */
function garmin_access_token(): string {
    $exp = (int)cfg('garmin_token_exp', '0');
    if ($exp !== 0 && $exp < time() + 60) {
        try {
            garmin_refresh_token();
        } catch (Throwable $e) {
            try { cfg_set('garmin_token_last_error', date('d/m H:i') . ' ' . $e->getMessage()); } catch (Throwable $e2) {}
            throw $e;
        }
    }
    return (string)cfg('garmin_access_token', '');
}

/** Appel API authentifié (Bearer) — GET / POST JSON. $path commence par « / ». */
function garmin_api(string $method, string $path, ?array $body = null, int $timeout = 25) {
    $tok = garmin_access_token();
    if ($tok === '') throw new RuntimeException('Garmin : compte non connecté.');
    return garmin_http_raw($method, GARMIN_API_BASE . $path, $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : null, [
        'Authorization: Bearer ' . $tok,
        'Accept: application/json',
        $body !== null ? 'Content-Type: application/json' : '',
    ], $timeout);
}

/** Vérifie les permissions consenties côté Garmin + récupère le userId. */
function garmin_permissions(): array {
    $j = garmin_api('GET', '/wellness-api/rest/user/permissions');
    $uid = (string)($j['userId'] ?? '');
    if ($uid !== '') cfg_set('garmin_user_id', $uid);
    if (isset($j['username'])) cfg_set('garmin_user_display', (string)$j['username']);
    $perms = $j['permissions'] ?? ($j['permission'] ?? []);
    if (is_array($perms)) cfg_set('garmin_permissions', json_encode(array_values($perms), JSON_UNESCAPED_UNICODE));
    return ['user_id' => $uid, 'permissions' => is_array($perms) ? array_values($perms) : [], 'raw' => $j];
}

/** Sonde Training API : teste les chemins candidats et renvoie path → statut ou erreur.
    Diagnostique l'erreur « RouteFailed » (HTTP 500) : chemin inexistant OU Training API non activée pour l'app dans le portail. */
function garmin_probe_training(): array {
    $out = [];
    /* Verdict lisible : 405/404 de test = endpoint PRÉSENT (route active), 401/403 = permission, autre = route inactive. */
    $verdict = function (Throwable $e): string {
        $m = $e->getMessage();
        if (!preg_match('/HTTP (\d{3})/', $m, $mm)) return mb_substr($m, 0, 200);
        $c = (int)$mm[1];
        if ($c === 405) return 'endpoint présent (méthode refusée — attendu en sonde GET)';
        if ($c === 404) return 'endpoint présent (objet de test inexistant — attendu)';
        if ($c === 401 || $c === 403) return 'HTTP ' . $c . ' — permission manquante ou token invalide';
        return 'HTTP ' . $c . ' — route probablement inactive : ' . mb_substr($m, 0, 140);
    };
    foreach ([
        '/training-api/workout',
        '/training-api/workout/v2/1',
    ] as $p) {
        try {
            $r = garmin_api('GET', $p);
            $out[$p] = 'OK ' . mb_substr(json_encode($r, JSON_UNESCAPED_UNICODE), 0, 120);
        } catch (Throwable $e) {
            $out[$p] = $verdict($e) . ' · ' . mb_substr($e->getMessage(), 0, 120);
        }
    }
    /* POST de routage totalement inoffensif : id 0 n'existe pas → 404/400 = route OK, RouteFailed = route morte. */
    try {
        garmin_api('POST', '/training-api/workout/0/schedule', ['calendarDate' => date('Y-m-d')]);
        $out['POST /training-api/workout/0/schedule'] = 'OK (inattendu)';
    } catch (Throwable $e) {
        $out['POST /training-api/workout/0/schedule'] = $verdict($e) . ' · ' . mb_substr($e->getMessage(), 0, 120);
    }
    return $out;
}

/** Pull (backfill) des activités Garmin des $days derniers jours — POST /wellness-api/rest/backfill/activities.
    Récupère AUSSI les activités créées manuellement dans Garmin Connect (même si l'endpoint push « Manual Activities »
    n'est pas activé dans le portail) et mémorise le userId (absent de /user/permissions chez certains comptes). */
function garmin_backfill_activities(int $days = 30): array {
    $days = max(1, min(30, $days));
    $res = ['activities' => 0, 'skipped' => 0, 'errors' => [], 'user_id' => '', 'triggered' => false];
    /* Doc Activity API 2.1 §7 : le backfill est un GET ASYNCHRONE — réponse HTTP 202 SANS corps,
       les données sont ensuite re-poussées via le webhook « comme si elles venaient d'être synchronisées ».
       409 = plage déjà demandée (les données arrivent aussi). */
    try {
        garmin_http_raw('GET', GARMIN_API_BASE . '/wellness-api/rest/backfill/activities?' . http_build_query([
            'summaryStartTimeInSeconds' => time() - $days * 86400,
            'summaryEndTimeInSeconds'   => time(),
        ]), null, ['Authorization: Bearer ' . garmin_access_token(), 'Accept: application/json'], 15);
        $res['triggered'] = true;
    } catch (Throwable $e) {
        $res['triggered'] = strpos($e->getMessage(), 'HTTP 409') !== false;
        if (!$res['triggered']) {
            /* HTTP 412 : permission HISTORICAL_DATA_EXPORT non activée pour l'app côté portail développeur. */
            if (strpos($e->getMessage(), 'HISTORICAL_DATA_EXPORT') !== false)
                $res['errors'][] = "permission HISTORICAL_DATA_EXPORT manquante — active « Historical Data Export » dans le portail développeur Garmin (produits/permissions de ton app), puis redéconnecte/reconnecte le compte";
            else $res['errors'][] = $e->getMessage();
        }
    }
    if ($res['triggered']) {
        try { cfg_set('garmin_backfill_requested_at', (string)time()); } catch (Throwable $e) {}
    }
    return $res;
}

/** Déconnexion : efface toutes les clés Garmin de la base de l'utilisateur. */
function garmin_disconnect(): void {
    db()->prepare('DELETE FROM settings WHERE k LIKE ?')->execute(['garmin_%']);
}

/* ================================================================================
   PUSH SÉANCES STRUCTURÉES — Training API (workout-portal)
   ================================================================================ */

/** TRQ sport → énum sport Training API v2 (RUNNING, CYCLING, LAP_SWIMMING). */
function garmin_sport_map(string $sport, string $tssType = 'power'): string {
    return match ((string)($sport === '' ? 'ride' : $sport)) {
        'run'   => 'RUNNING',
        'swim'  => 'LAP_SWIMMING',
        default => 'CYCLING',
    };
}

/**
 * Convertit une structure TRQ ([{kind, dur (s), lo, hi (%), ramp?, reps?, steps?}])
 * en steps au format OFFICIEL Training API v2 (§3.1) :
 * - étapes : {type: WorkoutStep, stepOrder, intensity, durationType: TIME, durationValue}
 * - répétitions : {type: WorkoutRepeatStep, repeatType: REPEAT_UNTIL_STEPS_CMPLT, repeatValue: N, steps: [...]}
 * - cibles puissance : targetType POWER + targetValueType PERCENT (% FTP) + targetValueLow/High ;
 *   mode FC : consigne en description (le % de la doc vise la FC max, pas la LTHR).
 * stepOrder continue à travers tout, y compris l'intérieur des répétitions (exemple officiel).
 */
function garmin_structure_to_steps(array $struct, string $sport, bool $hrMode = false): array {
    $steps = [];
    $order = 0;
    $push = function (array $blk) use (&$steps, &$order, $hrMode) {
        $order++;
        $dur = max(1, (int)round((float)($blk['dur'] ?? 0)));
        $lo = (float)($blk['lo'] ?? 0);
        $hi = (float)($blk['hi'] ?? 0);
        $kind = (string)($blk['kind'] ?? 'work');
        /* Description lisible sur la montre */
        $pct = ($lo > 0 || $hi > 0) ? ($lo === $hi ? "$lo %" : "$lo → $hi %") : '';
        if ($lo > 0 && $hi > 0 && $hi > $lo && (int)round($dur / 30) > 3) $pct .= ' (progressif)';
        $desc = $pct !== '' ? 'Intensité ' . $pct . ' de la cible' : '';
        $s = [
            'type'         => 'WorkoutStep',
            'stepOrder'    => $order,
            'intensity'    => match ($kind) {
                'warmup'   => 'WARMUP',
                'rest'     => 'RECOVERY',
                'cooldown' => 'COOLDOWN',
                default    => 'ACTIVE',
            },
            'durationType' => 'TIME',
            'durationValue' => $dur,
        ];
        if ($desc !== '') $s['description'] = $desc;
        /* Cible % FTP structurée — uniquement le cœur de séance (warmup/cooldown = rampe libre) */
        if (!$hrMode && !in_array($kind, ['warmup', 'cooldown'], true) && $hi > 0) {
            $s['targetType'] = 'POWER';
            $s['targetValueType'] = 'PERCENT';
            $s['targetValueLow'] = ($lo > 0 ? $lo : $hi);
            if ($hi > $lo) $s['targetValueHigh'] = $hi;
        }
        $steps[] = $s;
    };
    foreach ($struct as $blk) {
        if (!empty($blk['reps']) && (int)$blk['reps'] > 1 && !empty($blk['steps']) && is_array($blk['steps'])) {
            $order++;
            $inner = [];
            foreach ($blk['steps'] as $c) {
                $push($c);
                $inner[] = array_pop($steps);
            }
            $steps[] = [
                'type'         => 'WorkoutRepeatStep',
                'stepOrder'    => $order,
                'repeatType'   => 'REPEAT_UNTIL_STEPS_CMPLT',
                'repeatValue'  => (float)(int)$blk['reps'],
                'steps'        => $inner,
            ];
        } else {
            $push($blk);
        }
    }
    return $steps;
}

/** Structure TRQ → payload Training API v2 officiel (§3.2) : nom, sport énum, segments[0].steps. */
function garmin_build_workout(array $plan): array {
    $struct = json_decode((string)($plan['structure'] ?? ''), true) ?: [];
    if (!$struct) throw new RuntimeException('Garmin : séance sans structure — rien à exporter.');
    $sport = garmin_sport_map((string)($plan['sport'] ?? 'ride'));
    $hrMode = (string)($plan['tss_type'] ?? 'power') === 'hrtss';
    return [
        'workoutName' => trim((string)($plan['title'] ?? 'Séance TRQ')),
        'sport'       => $sport,
        'segments'    => [['segmentOrder' => 1, 'sport' => $sport, 'steps' => garmin_structure_to_steps($struct, $sport, $hrMode)]],
    ];
}

/**
 * Pousse la séance planifiée $planId vers Garmin Connect (Training API v2 officielle :
 * création POST /workoutportal/workout/v2, planification POST /training-api/schedule/).
 * Journalise l'erreur éventuelle dans garmin_last_push (diagnostic dans la carte Paramètres).
 */
function garmin_push_workout(int $planId): array {
    $st = db()->prepare('SELECT * FROM planned_workouts WHERE id=?');
    $st->execute([$planId]);
    $plan = $st->fetch();
    if (!$plan) throw new RuntimeException('Garmin : séance planifiée introuvable.');
    $payload = garmin_build_workout(is_array($plan) ? $plan : []);
    $day = substr((string)$plan['date'], 0, 10);
    $gid = '';
    $sid = '';
    $pushed = json_decode((string)cfg('garmin_pushed', '{}'), true) ?: [];
    $prevGid = (string)($pushed[$planId]['gid'] ?? ($pushed[$planId]['gid'] ?? ''));
    $oldSid = (string)($pushed[$planId]['sid'] ?? '');
    try {
        if ($prevGid !== '') {
            /* Déjà envoyée → MISE À JOUR (PUT, doc §3.5) au lieu d'un doublon. */
            $uid = (int)cfg('garmin_user_id', 0);
            $payload['workoutId'] = (int)$prevGid;
            if ($uid > 0) $payload['ownerId'] = $uid;
            try {
                garmin_api('PUT', '/training-api/workout/v2/' . rawurlencode($prevGid), $payload);
                $gid = $prevGid;
            } catch (Throwable $ue) {
                /* 404 : supprimée côté Garmin → recréation simple. */
                if (stripos($ue->getMessage(), '404') === false && stripos($ue->getMessage(), 'Not Found') === false) throw $ue;
                $prevGid = '';
            }
        }
        if ($prevGid === '') {
            $created = garmin_api('POST', '/workoutportal/workout/v2', $payload);
            $gid = (string)($created['workoutId'] ?? ($created['id'] ?? ''));
            $oldSid = '';   /* nouvelle séance → nouvelle planification */
        }
        if ($gid !== '' && $day !== '') {
            if ($oldSid !== '' && $gid === $prevGid) {
                /* Re-planification au jour courant (doc §4.5) */
                try {
                    garmin_api('PUT', '/training-api/schedule/' . rawurlencode($oldSid), ['scheduleId' => (int)$oldSid, 'workoutId' => (int)$gid, 'date' => $day]);
                    $sid = $oldSid;
                } catch (Throwable $se) {
                    $sch = garmin_api('POST', '/training-api/schedule/', ['workoutId' => (int)$gid, 'date' => $day]);
                    $sid = (string)($sch['scheduleId'] ?? '');
                }
            } else {
                $sch = garmin_api('POST', '/training-api/schedule/', ['workoutId' => (int)$gid, 'date' => $day]);
                $sid = (string)($sch['scheduleId'] ?? '');
            }
        }
        $pushed[$planId] = array_filter(['gid' => $gid, 'sid' => $sid, 'date' => $day, 'name' => (string)$plan['title'], 'ts' => time()], fn ($v) => $v !== '' && $v !== null);
        cfg_set('garmin_pushed', json_encode($pushed, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        cfg_set('garmin_last_push', json_encode(['when' => date('c'), 'ok' => false, 'error' => $e->getMessage(), 'plan' => $planId], JSON_UNESCAPED_UNICODE));
        throw $e;
    }
    return ['gid' => $gid, 'date' => $day, 'name' => (string)$plan['title']];
}

/** Re-planifie une séance DÉJÀ envoyée vers une autre date (PUT schedule si sid connu, sinon création — doc §4.3/4.5). No-op si jamais envoyée. */
function garmin_reschedule_workout(int $planId, string $newDate): void {
    $pushed = json_decode((string)cfg('garmin_pushed', '{}'), true) ?: [];
    $info = $pushed[$planId] ?? [];
    $gid = (string)($info['gid'] ?? '');
    if ($gid === '') return;
    $sid = (string)($info['sid'] ?? '');
    if ($sid !== '') {
        try {
            garmin_api('PUT', '/training-api/schedule/' . rawurlencode($sid), ['scheduleId' => (int)$sid, 'workoutId' => (int)$gid, 'date' => $newDate]);
        } catch (Throwable $e) { $sid = ''; }
    }
    if ($sid === '') {
        $sch = garmin_api('POST', '/training-api/schedule/', ['workoutId' => (int)$gid, 'date' => $newDate]);
        $sid = (string)($sch['scheduleId'] ?? '');
    }
    $pushed[$planId] = array_filter(['gid' => $gid, 'sid' => $sid, 'date' => $newDate, 'name' => (string)($info['name'] ?? ''), 'ts' => time()], fn ($v) => $v !== '' && $v !== null);
    cfg_set('garmin_pushed', json_encode($pushed, JSON_UNESCAPED_UNICODE));
}

/** Retire la séance du calendrier + bibliothèque Garmin (supprimée côté TRQ) — erreurs ignorées (best effort). */
function garmin_delete_workout(int $planId): void {
    $pushed = json_decode((string)cfg('garmin_pushed', '{}'), true) ?: [];
    $info = $pushed[$planId] ?? [];
    $sid = (string)($info['sid'] ?? '');
    $gid = (string)($info['gid'] ?? '');
    try { if ($sid !== '') garmin_api('DELETE', '/training-api/schedule/' . rawurlencode($sid)); } catch (Throwable $e) { /* déjà absente */ }
    try { if ($gid !== '') garmin_api('DELETE', '/training-api/workout/v2/' . rawurlencode($gid)); } catch (Throwable $e) { /* déjà absente */ }
    unset($pushed[$planId]);
    cfg_set('garmin_pushed', json_encode($pushed, JSON_UNESCAPED_UNICODE));
}

/* ================================================================================
   WEBHOOKS PUSH (Health + Activity API) — import des données poussées par Garmin
   ================================================================================ */

/** Ouvre une base SQLite à partir de son chemin (réplique minimale de db() — sans session). */
function garmin_open_db(string $path): ?PDO {
    if (!is_file($path)) return null;
    try {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout=15000');   // pushs Garmin parallèles (résumé + ping FIT)
        $pdo->exec('PRAGMA journal_mode=WAL');
        return $pdo;
    } catch (Throwable $e) { return null; }
}

/** Lit un réglage directement dans la base passée (sans cfg()/session — webhooks). */
function garmin_cfg_get(PDO $pdo, string $k, string $default = ''): string {
    try {
        $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? $default : (string)$v;
    } catch (Throwable $e) { return $default; }
}

/** Écrit un réglage directement dans la base passée (sans cfg()/session — webhooks). */
function garmin_cfg_set(PDO $pdo, string $k, string $v): void {
    $pdo->prepare('INSERT INTO settings(k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}

/** Trouve la base utilisateur possédant ce userId Garmin (multi-utilisateurs). */
function garmin_find_db(string $guserId): ?PDO {
    $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
    $mono = data_dir() . '/app.sqlite';
    if (is_file($mono)) $paths[] = $mono;
    foreach (array_slice($paths, 0, 200) as $p) {
        $pdo = garmin_open_db($p);
        if (!$pdo) continue;
        try {
            $st = $pdo->prepare("SELECT v FROM settings WHERE k='garmin_user_id'");
            $st->execute();
            if ((string)$st->fetchColumn() === $guserId) return $pdo;
        } catch (Throwable $e) {}
        $pdo = null;
    }
    return null;
}

/** Lit un réglage d'une base arbitraire (contexte webhook, sans session), déchiffré si c'est un secret Garmin. */
function garmin_db_setting(PDO $pdo, string $k): string {
    try { $v = trim((string)$pdo->query('SELECT v FROM settings WHERE k = ' . $pdo->quote($k))->fetchColumn()); } catch (Throwable $e) { return ''; }
    if ($v === '') return '';
    try { $d = dec_secret($v); if ($d !== '') return $d; } catch (Throwable $e) {}
    return $v;
}

/** Trace de la résolution auto dans le même journal que le webhook (visible carte Garmin, bloc admin). */
function garmin_diag_log(string $msg): void {
    try {
        $log = json_decode((string)gcfg('garmin_webhook_log', '[]'), true) ?: [];
        array_unshift($log, ['when' => time(), 'outcome' => 'résolution auto', 'sig' => '-', 'tok' => '-', 'ip' => '-', 'msg' => $msg]);
        gcfg_set('garmin_webhook_log', json_encode(array_slice($log, 0, 20), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {}
}

/** Chemin du journal fichier Garmin : à côté de la base passée (data/users/uN.sqlite → data/users/uN.garmin.log
    — un fichier par compte) si on a un PDO, sinon fichier global data/garmin_webhook.log. Ne lance jamais d'exception. */
function garmin_log_path(?PDO $pdo = null): string {
    if ($pdo !== null) {
        try {
            foreach ($pdo->query('PRAGMA database_list') as $r) {
                if (($r['name'] ?? '') === 'main' && !empty($r['file'])) {
                    $info = pathinfo($r['file']);
                    return $info['dirname'] . '/' . $info['filename'] . '.garmin.log';
                }
            }
        } catch (Throwable $e) {}
    }
    return __DIR__ . '/data/garmin_webhook.log';
}

/** Journal fichier persistant (indépendant du ring de 20 entrées de la carte) : une ligne JSON par
    événement (réceptions, pings, erreurs, imports FIT…). Rotation simple : au-delà de 512 Ko on ne
    garde que les 300 dernières lignes. Silencieux en cas d'échec disque. */
function garmin_file_log(string $event, array $ctx = [], ?PDO $pdo = null): void {
    try {
        $f = garmin_log_path($pdo);
        $dir = dirname($f);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if (@filesize($f) > 524288) {
            $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines) && count($lines) > 300) @file_put_contents($f, implode("\n", array_slice($lines, -300)) . "\n", LOCK_EX);
        }
        $e = ['when' => date('d/m H:i:s'), 'event' => $event];
        foreach ($ctx as $k => $v) {
            if ($v === null || $v === '' || $v === []) continue;
            $e[$k] = is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        @file_put_contents($f, json_encode($e, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e2) {}
}

/** Déclenche un backfill (GET asynchrone, doc §7) pour la base passée : Garmin re-poussera les données
    de ce compte via le webhook, ce push résoudra l'userId (garmin_backfill_requested_at = marqueur
    d'attribution). Garde-fou : une demande max toutes les 20 min par base (409 sinon). */
function garmin_resolve_uid_db(PDO $pdo, string $label = ''): string {
    if ($label === '') $label = 'compte';
    try {
        /* D'abord /user/id : l'userId se lit directement avec le token (spec OAuth2 PKCE) — le backfill
           n'est plus nécessaire pour l'appariement (réservé à l'import historique), et on passe avant
           les garde-fous du backfill pour ne pas être throttlé. */
        $uid = garmin_fetch_user_id(garmin_db_setting($pdo, 'garmin_access_token'));
        if ($uid !== '') {
            garmin_cfg_set($pdo, 'garmin_user_id', $uid);
            garmin_diag_log($label . ' : userId ' . substr($uid, 0, 8) . '… récupéré via /user/id — routage direct pour les prochains pushs');
            return $uid;
        }
        $last = (int)garmin_db_setting($pdo, 'garmin_backfill_requested_at');
        if ($last !== 0 && time() - $last < 1200) { garmin_diag_log($label . ' : backfill déjà demandé il y a ' . round((time() - $last) / 60) . ' min — en attente du push Garmin'); return ''; }
        $tried = (int)garmin_db_setting($pdo, 'garmin_backfill_tried_at');
        if ($tried !== 0 && time() - $tried < 900) return '';   // throttle : même échoué, on retente max toutes les 15 min
        $tok = garmin_db_setting($pdo, 'garmin_access_token');
        if ($tok === '') { garmin_diag_log($label . ' : pas de token — backfill impossible'); return ''; }
        try { garmin_cfg_set($pdo, 'garmin_backfill_tried_at', (string)time()); } catch (Throwable $e2) {}
        garmin_http_raw('GET', GARMIN_API_BASE . '/wellness-api/rest/backfill/activities?' . http_build_query([
            'summaryStartTimeInSeconds' => time() - 30 * 86400, 'summaryEndTimeInSeconds' => time(),
        ]), null, ['Authorization: Bearer ' . $tok, 'Accept: application/json'], 15);
        garmin_cfg_set($pdo, 'garmin_backfill_requested_at', (string)time());
        garmin_diag_log($label . ' : backfill 30 j déclenché (asynchrone) — le push Garmin qui va suivre résoudra l\'userId');
        garmin_file_log('backfill 30 j demandé', ['compte' => $label], $pdo);
    } catch (Throwable $e) {
        garmin_diag_log($label . ' : échec backfill — ' . $e->getMessage());
        garmin_file_log('échec backfill', ['compte' => $label, 'msg' => $e->getMessage()], $pdo);
    }
    return '';
}

/** Récupère l'userId Garmin d'un compte via son token (spec OAuth2 PKCE Garmin : GET /wellness-api/rest/user/id
    — c'est le même API User ID que dans les pushs, persistant à travers les tokens). Sans token = contexte
    session (garmin_api utilise le token de l'utilisateur connecté). Résout l'appariement sans push,
    sans backfill et sans permission supplémentaire. */
function garmin_fetch_user_id(string $tok = ''): string {
    try {
        $j = $tok === ''
            ? garmin_api('GET', '/wellness-api/rest/user/id')
            : garmin_http_raw('GET', GARMIN_API_BASE . '/wellness-api/rest/user/id', null, ['Authorization: Bearer ' . $tok, 'Accept: application/json'], 15);
        return is_array($j) ? trim((string)($j['userId'] ?? ($j['apiUserId'] ?? ($j['id'] ?? '')))) : '';
    } catch (Throwable $e) { return ''; }
}

/** Sonde d'appariement par DONNÉES (push direct, doc §4.1 : le push contient les résumés complets
    avec summaryId) : on interroge l'API pull de chaque compte connecté avec SON token (permissions
    standard déjà accordées — pas de backfill ni HISTORICAL_DATA_EXPORT requis). Le summaryId du
    push ne peut apparaître que dans les données du compte Garmin qui les a produites → attribution
    déterministe, même avec plusieurs comptes connectés. Endpoints pull choisis d'après les clés de
    listes réellement présentes dans le push (types Garmin connus ; inconnu → essai du nom, 404 ignoré). */
function garmin_probe_push_owner(string $guserId, array $unknown): ?PDO {
    $items = $GLOBALS['garmin_wh_push_summaries'] ?? [];
    $sids = [];
    $starts = [];      // matching par horodatage quand le type poussé n'a pas de summaryId
    $minStart = 0;
    $keys = [];
    foreach ($items as $it) {
        $keys[$it['key'] ?? ''] = true;
        if (!empty($it['sid'])) $sids[$it['sid']] = true;
        if (!empty($it['start'])) {
            $starts[(int)$it['start']] = true;
            if ($minStart === 0 || $it['start'] < $minStart) $minStart = (int)$it['start'];
        }
    }
    if (!$sids && !$starts) {
        $kl = implode(', ', array_unique(array_filter(array_map(fn ($it) => (string)($it['key'] ?? '?'), $items))));
        garmin_diag_log('sonde données ignorée — aucun summaryId ni horodatage dans le push (clés : ' . ($kl !== '' ? $kl : 'aucune liste') . ')');
        return null;
    }
    /* Clés push → endpoints pull Garmin. TOUS les endpoints pull filtrent par
       uploadStartTimeInSeconds/uploadEndTimeInSeconds (les summaryStartTime* ne valent que pour le
       backfill — sinon Garmin répond 400 « Missing time range parameters », vérifié en prod). */
    $epMap = ['hrvs' => 'hrv', 'hrv' => 'hrv', 'bodyComps' => 'bodycomposition'];
    $eps = [];
    foreach (array_keys($keys) as $k) {
        if ($k === '' || isset($eps[$k])) continue;
        if (isset($epMap[$k])) $eps[$k] = '/wellness-api/rest/' . $epMap[$k];
        else $eps[$k] = '/wellness-api/rest/' . (in_array($k, ['activities', 'activityDetails', 'activityFiles', 'manuallyUpdatedActivities', 'moveIQActivities', 'manualActivities'], true) ? $k : strtolower($k));   // type inconnu : essai best-effort, 404 ignoré
    }
    if (!$eps) $eps['activities'] = '/wellness-api/rest/activities';
    /* Fenêtres pull glissantes : Garmin limite chaque appel à 86 400 s (24 h, « time range exceeds
       the maximum of 86400 seconds ») — on balaye les 3 derniers jours par tranches de ~23,9 h.
       Le moment d'upload des données poussées est inconnu (retry horaire jusqu'à 7 j), d'où le balayage. */
    $span = 86000;
    $windows = [];
    for ($d = 0; $d < 3; $d++) {
        $t = time() - $d * $span;
        $windows[] = ['uploadStartTimeInSeconds' => $t - $span, 'uploadEndTimeInSeconds' => $t];
    }
    foreach ($unknown as $c) {
        $tok = garmin_db_setting($c['pdo'], 'garmin_access_token');
        if ($tok === '') continue;
        $nSeen = 0;
        foreach ($windows as $params) {
            $seen = [];
            $seenStarts = [];
            foreach ($eps as $k => $ep) {
                try {
                    $j = garmin_http_raw('GET', GARMIN_API_BASE . $ep . '?' . http_build_query($params), null, ['Authorization: Bearer ' . $tok, 'Accept: application/json'], 15);
                    foreach ((array)$j as $s) {
                        if (!is_array($s)) continue;
                        $sid = (string)($s['summaryId'] ?? '');
                        if ($sid !== '') $seen[$sid] = true;
                        $st = (int)($s['startTimeInSeconds'] ?? ($s['summary']['startTimeInSeconds'] ?? ($s['summaryStartTimeInSeconds'] ?? 0)));
                        if ($st > 0) $seenStarts[] = $st;
                    }
                } catch (Throwable $e) { garmin_diag_log($c['label'] . ' : sonne données ' . $ep . ' — ' . $e->getMessage()); }
            }
            $nSeen += count($seen);
            if ($hit = array_intersect_key($seen, $sids)) {
                try { garmin_cfg_set($c['pdo'], 'garmin_user_id', $guserId); } catch (Throwable $e) {}
                garmin_diag_log($c['label'] . ' : userId ' . substr($guserId, 0, 8) . '… attribué (sonne données — summaryId ' . array_key_first($hit) . ' trouvé dans ses données)');
                return $c['pdo'];
            }
            /* Fallback sans summaryId : les horodatages de départ des items poussés existent-ils
               (±3 min) dans les données pull de CE compte ? Deux comptes n'ont pas leurs séances
               / nuits / jours qui démarrent à la même seconde. */
            $tHits = 0;
            foreach (array_keys($starts) as $st) {
                foreach ($seenStarts as $ps) { if (abs($ps - $st) <= 180) { $tHits++; break; } }
            }
            if ($tHits > 0 && $tHits === count($starts)) {
                try { garmin_cfg_set($c['pdo'], 'garmin_user_id', $guserId); } catch (Throwable $e) {}
                garmin_diag_log($c['label'] . ' : userId ' . substr($guserId, 0, 8) . '… attribué (sonne données — horodatages ' . $tHits . '/' . count($starts) . ' trouvés dans ses données)');
                return $c['pdo'];
            }
        }
        garmin_diag_log($c['label'] . ' : sonne données — ' . $nSeen . ' résumé(s) pull sur 3 fenêtres 24 h, aucun des ' . max(count($sids), count($starts)) . ' du push');
    }
    return null;
}

/** Comme garmin_find_db, mais si AUCUNE base ne connaît encore ce userId (1er push — œuf/poule :
    /user/permissions ne renvoie plus l'userId dans le programme OAuth 2.0), le routage se fait
    automatiquement : sonde par données (les résumés du push retrouvés dans les données d'un seul
    compte via l'API pull), sonde Bearer sur la callbackURL des pings, adoption si un seul compte
    sans ID, backfill en dernier recours. Aucun choix utilisateur. */
function garmin_find_db_or_adopt(string $guserId): ?PDO {
    $found = garmin_find_db($guserId);
    if ($found) return $found;
    $paths = array_merge(glob(data_dir() . '/users/u*.sqlite') ?: [], is_file(data_dir() . '/app.sqlite') ? [data_dir() . '/app.sqlite'] : []);
    $connected = [];
    foreach (array_slice($paths, 0, 200) as $p) {
        $pdo = garmin_open_db($p);
        if (!$pdo) continue;
        if (garmin_db_setting($pdo, 'garmin_access_token') === '') continue;
        $connected[] = ['pdo' => $pdo, 'label' => basename($p)];
    }
    if (!$connected) { $GLOBALS['garmin_adopt_err'] = 'aucun compte Garmin connecté côté TRQ'; return null; }
    $unknown = [];
    foreach ($connected as $c) {
        try { $cur = trim((string)$c['pdo']->query("SELECT v FROM settings WHERE k='garmin_user_id'")->fetchColumn()); } catch (Throwable $e) { $cur = ''; }
        if ($cur === '') $unknown[] = $c;
    }
    if (count($unknown) === 1) {   // un seul compte Garmin sans ID connu : c'est forcément lui
        try { garmin_cfg_set($unknown[0]['pdo'], 'garmin_user_id', $guserId); } catch (Throwable $e) {}
        garmin_diag_log($unknown[0]['label'] . ' : adoption directe du userId ' . substr($guserId, 0, 8) . '… (unique compte sans ID)');
        return $unknown[0]['pdo'];
    }
    if (count($unknown) > 1) {     // plusieurs comptes sans ID connu : appariement automatique
        /* -1) /user/id : l'userId de chaque compte se lit directement avec son token (spec OAuth2 PKCE)
               → stocké pour toujours + push en cours routé immédiatement si match. */
        foreach ($unknown as $c) {
            $uid = garmin_fetch_user_id(garmin_db_setting($c['pdo'], 'garmin_access_token'));
            if ($uid === '') continue;
            try { garmin_cfg_set($c['pdo'], 'garmin_user_id', $uid); } catch (Throwable $e) {}
            garmin_diag_log($c['label'] . ' : userId ' . substr($uid, 0, 8) . '… récupéré via /user/id');
            if (hash_equals($uid, $guserId)) return $c['pdo'];
        }
        /* 0) Sonde par données : les résumés du push ne peuvent venir que du bon compte — pull API
              standard (activités de chaque compte avec son token), marche pour les push directs
              (nouvelles activités) sans dépendre du backfill/HISTORICAL_DATA_EXPORT. */
        $owner = garmin_probe_push_owner($guserId, $unknown);
        if ($owner) return $owner;
        /* 1) Sonde ping : rappeler la callbackURL du ping avec le Bearer de chaque base — seule la base
              dont le token appartient à CET utilisateur Garmin obtient 200 (les autres 401/403). */
        global $garmin_wh_probe_url;
        if (!empty($garmin_wh_probe_url)) {
            $hits = [];
            foreach (array_slice($unknown, 0, 4) as $c) {
                try {
                    $code = garmin_http_code('GET', $garmin_wh_probe_url, ['Authorization: Bearer ' . garmin_db_setting($c['pdo'], 'garmin_access_token'), 'Accept: application/json'], 10);
                    garmin_diag_log($c['label'] . ' : sonde callback → HTTP ' . $code);
                    if ($code >= 200 && $code < 300) $hits[] = $c;
                } catch (Throwable $e) { garmin_diag_log($c['label'] . ' : sonde callback échouée — ' . $e->getMessage()); }
            }
            if (count($hits) === 1) {
                try { garmin_cfg_set($hits[0]['pdo'], 'garmin_user_id', $guserId); } catch (Throwable $e) {}
                garmin_diag_log($hits[0]['label'] . ' : userId ' . substr($guserId, 0, 8) . '… attribué (sonde callback)');
                return $hits[0]['pdo'];
            }
        }
        /* 2) Backfill demandé récemment pour UNE base → le push en cours concerne ce compte. */
        $recent = null; $recentT = 0;
        foreach ($unknown as $c) {
            $t = (int)garmin_db_setting($c['pdo'], 'garmin_backfill_requested_at');
            if ($t > 0 && time() - $t < 1200 && $t > $recentT) { $recent = $c; $recentT = $t; }
        }
        if ($recent) {
            try { garmin_cfg_set($recent['pdo'], 'garmin_user_id', $guserId); } catch (Throwable $e) {}
            garmin_diag_log($recent['label'] . ' : userId ' . substr($guserId, 0, 8) . '… attribué (backfill demandé il y a ' . max(1, (int)round((time() - $recentT) / 60)) . ' min)');
            return $recent['pdo'];
        }
        /* 3) Sinon : déclencher un backfill sur la base connectée la plus récente — son push de données
              résoudra l'appariement au tour suivant (asynchrone, doc §7). */
        usort($unknown, fn ($a, $b) => (int)garmin_db_setting($b['pdo'], 'garmin_linked_at') <=> (int)garmin_db_setting($a['pdo'], 'garmin_linked_at'));
        garmin_resolve_uid_db($unknown[0]['pdo'], $unknown[0]['label']);
    }
    $GLOBALS['garmin_adopt_err'] = 'plusieurs comptes Garmin connectés côté TRQ — appariement auto en cours (sonde des données puis backfill), le prochain push sera routé ; détail dans le journal ci-dessous';
    return null;
}

/** Répartit une liste de résumés push (activities / dailies / sleeps / hrvs…) dans la base. */
function garmin_ingest(PDO $pdo, array $items, string $type, array &$res): void {
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $sid = (string)($it['summaryId'] ?? '');
        if ($sid === '') continue;
        try {
            if ($type === 'activity' || $type === 'manual' || $type === 'manualupd') garmin_ingest_activity($pdo, $it, $sid, $res);
            elseif ($type === 'files') garmin_ingest_activity_file($pdo, $it, $res);
            elseif ($type === 'details') garmin_ingest_activity_details($pdo, $it, $res);
            else garmin_ingest_wellness($pdo, $it, $type, $res);
        } catch (Throwable $e) { $res['errors'][] = $e->getMessage(); }
    }
}

function garmin_sport_from_type(string $garminType): string {
    $t = strtolower($garminType);
    if (in_array($t, ['running', 'trail_running', 'treadmill_running', 'indoor_running'], true)) return 'run';
    if (in_array($t, ['swimming', 'lap_swimming', 'open_water_swimming'], true)) return 'swim';
    if (in_array($t, ['cycling', 'road_biking', 'mountain_biking', 'indoor_cycling', 'gravel_cycling', 'cyclocross', 'virtual_ride', 'virtual_indoor_cycling', 'bmx', 'commuting'], true)) return 'ride';
    return 'other';
}

function garmin_ingest_activity(PDO $pdo, array $it, string $sid, array &$res): void {
    $start = (int)($it['startTimeInSeconds'] ?? 0);
    if ($start <= 0) return;
    $gsport = (string)($it['activityType'] ?? '');
    /* Le fichier .FIT (push activityFiles, arrivé avant ce résumé) a peut-être déjà créé
       la séance sous g-<activityId> → on met à jour CETTE ligne au lieu d'en créer un doublon g-<summaryId>. */
    $targetId = 'g-' . $sid;
    $aid = (string)($it['activityId'] ?? '');
    if ($aid !== '' && $aid !== $sid) {
        try {
            $q = $pdo->prepare('SELECT id FROM activities WHERE id = ?');
            $q->execute(['g-' . $aid]);
            if ($q->fetchColumn()) {
                if ($sid !== '') $pdo->prepare('DELETE FROM activities WHERE id = ? AND streams IS NULL')->execute(['g-' . $sid]);
                $targetId = 'g-' . $aid;
            }
        } catch (Throwable $e) {}
    }
    /* Anti-doublon : la même sortie est peut-être déjà là, importée d'intervals.icu (plus riche : streams, TSS)
       ou d'un push Garmin précédent → jour + sport + durée proche (±20 % ou ±2 min) = déjà enregistrée, on saute. */
    $gDur = (int)($it['durationInSeconds'] ?? ($it['movingDurationInSeconds'] ?? 0));
    try {
        $chk = $pdo->prepare("SELECT id, duration FROM activities WHERE substr(date,1,10) = ? AND sport = ? AND id <> ?");
        $chk->execute([date('Y-m-d', $start), garmin_sport_from_type($gsport), $targetId]);
        foreach ($chk->fetchAll() as $ex) {
            $ed = (int)$ex['duration'];
            $tol = max(120, (int)round(0.2 * max($gDur, $ed)));
            if ($ed > 0 && $gDur > 0 && abs($ed - $gDur) <= $tol) {
                /* déjà présente → pas d'import, mais la confirmation venant de la source directe
                   (Garmin) marque la provenance : intervals.icu est un tiers (Garmin → ICU → TRQ). */
                try { $pdo->prepare("UPDATE activities SET source = CASE WHEN source = 'manual' THEN source ELSE 'garmin' END WHERE id = ?")->execute([$ex['id']]); } catch (Throwable $e) {}
                $res['skipped']++; return;
            }
        }
    } catch (Throwable $e) {}
    $fields = [
        'id'        => $targetId,
        'date'      => gmdate('Y-m-d\TH:i:s\Z', $start),
        'type'      => $gsport !== '' ? $gsport : 'workout',
        'sport'     => garmin_sport_from_type($gsport),
        'name'      => ((string)($it['activityName'] ?? '') ?: 'Séance Garmin'),
        'duration'  => max(1, (int)($it['durationInSeconds'] ?? ($it['movingDurationInSeconds'] ?? 0))),
        'distance'  => (float)($it['distanceInMeters'] ?? 0),
        'elev'      => (float)($it['elevationGainInMeters'] ?? 0),
        'avg_hr'    => (float)($it['averageHeartRateInBeatsPerMinute'] ?? 0),
        'max_hr'    => (float)($it['maxHeartRateInBeatsPerMinute'] ?? 0),
        'avg_w'     => (float)($it['averageBikePowerInWatts'] ?? ($it['averagePowerInWatts'] ?? 0)),
        'avg_speed' => (float)($it['averageSpeedInMetersPerSecond'] ?? 0),
        'source'    => 'garmin',   /* provenance directe — gagne sur intervals.icu (tiers) en cas de doublon */
        'synced'    => 2,   /* 2 = importé depuis Garmin (webhooks push) */
    ];
    $cols = implode(', ', array_keys($fields));
    $ph = implode(',', array_fill(0, count($fields), '?'));
    $sets = [];
    foreach (array_keys($fields) as $k) if ($k !== 'id') $sets[] = "$k=excluded.$k";
    $st = $pdo->prepare("INSERT INTO activities ($cols) VALUES ($ph) ON CONFLICT(id) DO UPDATE SET " . implode(', ', $sets));
    $st->execute(array_values($fields));
    $res['activities'] = ($res['activities'] ?? 0) + 1;
}

/* ---------------- FICHIERS D'ACTIVITÉ (Activity Files / Activity Details) ----------------
   Doc Garmin Activity API 2.1 §6.4 : le fichier complet (.FIT/.TCX/.GPX — tous les
   capteurs de la montre) est poussé via une notification « activityFiles » contenant
   un callbackURL téléchargeable 24 h UNE seule fois (410 ensuite). On le télécharge,
   on le parse (fit_lib.php) et on alimente la page d'analyse via le pipeline standard
   process_activity()/analyze() (NP, IF, TSS, zones, MMP, tours, W'bal…).
   activityDetails (§6.3) = repli : échantillons 1 Hz JSON (FC, vitesse, puissance…). */

/** Télécharge un fichier d'activité Garmin depuis son callbackURL. La doc dit « token dans l'URL »,
    mais Garmin répondait 400 {"errorMessage":…} sans en-tête d'authentification : on tente d'abord avec
    le Bearer de l'utilisateur (même mécanisme que les endpoints pull), puis en repli sans Authorization.
    Le corps d'erreur est journalisé (la doc : « 400 — see error message in the response body »). */
function garmin_fetch_activity_file(string $url, ?PDO $pdo = null): string {
    $tok = $pdo !== null ? garmin_db_setting($pdo, 'garmin_access_token') : '';
    $attempt = function (array $hdrs, string $label) use ($url, $pdo): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER     => $hdrs,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $bad = $code === 0 || $code >= 400 || (string)$body === '';
        garmin_file_log('téléchargement FIT (' . $label . ')', array_merge(['code_http' => $code,
            'octets' => is_string($body) ? strlen($body) : 0,
            'magie' => is_string($body) ? substr(bin2hex(substr($body, 0, 12)), 0, 24) : ''],
            $bad ? ['reponse' => is_string($body) ? mb_substr($body, 0, 200) : ''] : []), $pdo);
        return [(string)$body, $code];
    };
    [$body, $code] = $attempt($tok !== ''
        ? ['Accept: application/octet-stream, */*', 'Authorization: Bearer ' . $tok]
        : ['Accept: application/octet-stream, */*'], $tok !== '' ? 'avec Bearer' : 'sans auth');
    if ($code >= 400 && $code !== 410 && $tok !== '') {
        /* Repli sans Authorization : le endpoint historique n'accepte peut-être pas le Bearer */
        [$body, $code] = $attempt(['Accept: application/octet-stream, */*'], 'repli sans auth');
    }
    if ($code === 0) throw new RuntimeException('téléchargement impossible (réseau/proxy).');
    if ($code === 410) throw new RuntimeException('déjà téléchargé (410 — un seul accès).');
    if ($code >= 400) {
        $em = '';
        try { $em = (string)(json_decode((string)$body, true)['errorMessage'] ?? ''); } catch (Throwable $e) {}
        throw new RuntimeException('HTTP ' . $code . ($em !== '' ? ' — ' . $em : '') . '.');
    }
    if ((string)$body === '') throw new RuntimeException('fichier vide.');
    return (string)$body;
}

/** D+ depuis un stream altitude (pas de 5 s — même filtre que lap_stats). */
function garmin_elev_gain(array $alt): float {
    $g = 0.0;
    for ($i = 5; $i < count($alt); $i += 5) { $dz = $alt[$i] - $alt[$i - 5]; if ($dz > 0) $g += $dz; }
    return round($g, 1);
}

/** Re-traiter une séance via le pipeline standard (streams déjà stockés) — base imposée : contexte webhook sans session. */
function garmin_analyze_row(PDO $pdo, array $row): void {
    $GLOBALS['TRQ_DB_OVERRIDE'] = $pdo;
    try {
        process_activity($row);
    } finally {
        $GLOBALS['TRQ_DB_OVERRIDE'] = null;
    }
}

/** Attache des streams parsés (FIT/TCX/GPX/échantillons) à la séance, la crée si besoin, puis lance l'analyse complète. */
function garmin_attach_streams(PDO $pdo, array $meta, array $S, array $lapDefs, array &$res, string $sid): void {
    $aid    = (string)($meta['activityId'] ?? '');
    $start  = (int)($meta['startTimeInSeconds'] ?? 0);
    $gsport = (string)($meta['activityType'] ?? '');
    $sport  = garmin_sport_from_type($gsport);
    $name   = ((string)($meta['activityName'] ?? '') ?: 'Séance Garmin');
    $n      = stream_length($S);
    $dist   = !empty($S['distance']) ? (float)end($S['distance']) : 0.0;
    $hrNz   = array_values(array_filter($S['heartrate'] ?? [], fn($x) => $x > 0));
    $spdNz  = array_values(array_filter($S['velocity_smooth'] ?? [], fn($x) => $x > 0));
    $alt    = $S['altitude'] ?? [];
    /* cadence course/nat : le FIT stocke des rpm (un pied / un bras) → pas par minute ×2 */
    if (!empty($meta['_fit']) && in_array($sport, ['run', 'swim'], true) && !empty($S['cadence']))
        $S['cadence'] = array_map(fn($x) => $x > 0 ? $x * 2 : 0, $S['cadence']);

    $row = null;
    try {
        foreach (array_unique(array_filter([$aid !== '' ? 'g-' . $aid : '', $sid !== '' ? 'g-' . str_replace('-file', '', $sid) : ''])) as $cand) {
            $q = $pdo->prepare('SELECT * FROM activities WHERE id = ?');
            $q->execute([$cand]);
            if ($r = $q->fetch()) { $row = $r; break; }
        }
        if (!$row && $start > 0) {
            /* séance déjà connue (intervals.icu, résumé push précédent) : jour + sport + durée proche */
            $chk = $pdo->prepare('SELECT * FROM activities WHERE substr(date,1,10) = ? AND sport = ?');
            $chk->execute([date('Y-m-d', $start), $sport]);
            foreach ($chk->fetchAll() as $ex) {
                if ($ex['streams'] !== null) continue;                      // déjà riche → on ne remplace pas
                $tol = max(120, (int)round(0.25 * max($n, (int)$ex['duration'])));
                if (abs((int)$ex['duration'] - $n) <= $tol) { $row = $ex; break; }
            }
        }
    } catch (Throwable $e) {}

    if ($row && $row['streams'] !== null) {
        $res['skipped'] = ($res['skipped'] ?? 0) + 1;
        garmin_file_log('streams ignorés (déjà présents)', ['seance' => $row['id'], 'points' => $n], $pdo);
        return;
    }

    if (!$row) {
        $row = [
            'id' => 'g-' . ($aid !== '' ? $aid : str_replace('-file', '', $sid)),
            'date' => gmdate('Y-m-d\\TH:i:s\\Z', max(1, $start)),
            'type' => $gsport !== '' ? $gsport : 'workout',
            'sport' => $sport,
            'name' => $name,
            'duration' => $n,
            'distance' => $dist,
            'elev' => garmin_elev_gain($alt),
            'avg_hr' => $hrNz ? round(array_sum($hrNz) / count($hrNz), 0) : 0,
            'max_hr' => $hrNz ? (float)max($hrNz) : 0,
            'avg_speed' => $spdNz ? round(array_sum($spdNz) / count($spdNz), 2) : 0,
        ];
        $cols = 'id, date, type, sport, name, duration, distance, elev, avg_hr, max_hr, avg_speed, avg_w, synced, source';
        $pdo->prepare("INSERT INTO activities ($cols) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,2,'garmin')")
            ->execute([$row['id'], $row['date'], $row['type'], $row['sport'], $row['name'], $row['duration'],
                       $row['distance'], $row['elev'], $row['avg_hr'], $row['max_hr'], $row['avg_speed'], 0]);
        $res['activities'] = ($res['activities'] ?? 0) + 1;
        garmin_file_log('séance créée depuis le FIT', ['seance' => $row['id'], 'nom' => $name, 'sport' => $sport,
            'points' => $n, 'duree_s' => $n, 'distance_m' => round($dist)], $pdo);
    }

    /* tours appareil du fichier si la séance n'en a pas déjà (définitions, pas les stats) */
    if (empty($row['laps']) && $lapDefs) $row['laps'] = json_encode($lapDefs);
    /* les streams sont stockés d'abord : même si l'analyse échoue, les données brutes sont conservées.
       Le fichier .FIT vient directement de la montre : la provenance de la séance devient Garmin
       (même si la ligne avait d'abord été créée par intervals.icu — la source directe gagne). */
    $row['streams'] = gzcompress(json_encode($S), 6);
    /* Le FIT est la source de vérité : si la ligne existait déjà (créée par le push résumé, qui ne
       porte pas toujours le D+), on la met à jour avec le D+ du fichier. */
    $elevG = $alt ? garmin_elev_gain($alt) : (float)($row['elev'] ?? 0);
    $pdo->prepare("UPDATE activities SET streams = ?, elev = CASE WHEN ? > 0 THEN ? ELSE elev END, source = CASE WHEN source = 'manual' THEN source ELSE 'garmin' END WHERE id = ?")
        ->execute([$row['streams'], $elevG, $elevG, $row['id']]);
    try {
        garmin_analyze_row($pdo, $row);            /* NP, IF, TSS, zones, MMP, tours, W'bal… comme une séance ICU */
        $res['files'] = ($res['files'] ?? 0) + 1;
        /* elev_db = valeur relue en base APRÈS l'UPDATE final de process_activity : si dplus != elev_db,
           quelque chose (analyse, synchro ICU…) a réécrasé le D+ après l'attach. */
        $qE = $pdo->prepare('SELECT elev FROM activities WHERE id = ?');
        $qE->execute([$row['id']]);
        $elevDb = $qE->fetchColumn();
        /* Stats altitude : les trous du stream sont des null (comptés par « flux »), seules les
           valeurs réelles comptent pour le D+ — alt:0 valeur = D+ 0 garanti. */
        $altV = array_values(array_filter($S['altitude'] ?? [], fn($x) => $x !== null));
        garmin_file_log('FIT importé', array_merge(['seance' => $row['id'], 'points' => $n,
            'flux' => implode(',', array_map(fn($k, $v) => $k . ':' . count($v), array_keys($S), $S)),
            'tours' => is_array($lapDefs) ? count($lapDefs) : 0,
            'dplus' => $elevG, 'elev_db' => $elevDb],
            $altV ? ['altitude' => count($altV) . ' val, ' . round(min($altV)) . '–' . round(max($altV)) . ' m'] : ['altitude' => 'AUCUNE valeur']), $pdo);
    } catch (Throwable $e) {
        $res['errors'][] = 'Analyse ' . $row['id'] . ' : ' . $e->getMessage();
        garmin_file_log('erreur analyse séance', ['seance' => $row['id'], 'msg' => $e->getMessage()], $pdo);
        $res['files'] = ($res['files'] ?? 0) + 1;
    }
}

/** Cache disque des fichiers d'activité téléchargés (la callbackURL est à usage unique : sans cache,
    un échec d'import après téléchargement perd le fichier définitivement). data/users/garmin_files/. */
function garmin_file_cache(?PDO $pdo, string $sid, string $ftype): string {
    return dirname(garmin_log_path($pdo)) . '/garmin_files/'
        . preg_replace('/[^A-Za-z0-9._-]/', '_', $sid) . '.' . strtolower($ftype === '' ? 'fit' : $ftype);
}

/** Retrouve un fichier FIT en cache disque pour un id d'activité TRQ (g-123 → garmin_files/123*.fit). */
function garmin_cached_fit_for(?PDO $pdo, string $activityId): ?string {
    $dir = dirname(garmin_log_path($pdo)) . '/garmin_files';
    foreach (glob($dir . '/' . preg_replace('/[^A-Za-z0-9._-]/', '_', $activityId) . '*') ?: [] as $f) {
        if (is_file($f) && filesize($f) > 0) return $f;
    }
    return null;
}

/** Push « activityFiles » : téléchargement + parse + import complet du fichier. */
function garmin_ingest_activity_file(PDO $pdo, array $it, array &$res): void {
    $url = trim((string)($it['callbackURL'] ?? ''));
    $sid = (string)($it['summaryId'] ?? '');
    if ($url === '' || $sid === '') return;
    /* callback téléchargeable UNE fois : mémorise les summaryId traités pour ne pas retenter en boucle */
    try { $done = json_decode((string)garmin_cfg_get($pdo, 'garmin_files_imported', '[]'), true) ?: []; } catch (Throwable $e) { $done = []; }
    if (in_array($sid, $done, true)) {
        /* La séance a peut-être été supprimée depuis (ou réimportée sans courbes) : on ne saute le
           fichier que si elle existe TOUJOURS avec des streams. Sinon on réimporte — la callbackURL
           du ping courant est fraîche (Garmin régénère le token) et/ou le binaire est en cache. */
        $aid = (string)($it['activityId'] ?? '');
        $cands = array_values(array_unique(array_filter([$aid !== '' ? 'g-' . $aid : '', 'g-' . str_replace('-file', '', $sid)])));
        $ok = false;
        try {
            $q = $pdo->prepare('SELECT streams FROM activities WHERE id = ?');
            foreach ($cands as $c) { $q->execute([$c]); $st = $q->fetchColumn(); if ($st !== false && $st !== null) { $ok = true; break; } }
        } catch (Throwable $e) {}
        if ($ok) { $res['skipped'] = ($res['skipped'] ?? 0) + 1; garmin_file_log('fichier déjà traité (summaryId connu)', ['summary' => $sid], $pdo); return; }
        garmin_file_log('séance supprimée ou sans courbes — réimport du FIT', ['summary' => $sid], $pdo);
        $done = array_values(array_diff($done, [$sid]));
    }

    $ftype = strtoupper((string)($it['fileType'] ?? 'FIT'));
    $cache = garmin_file_cache($pdo, $sid, $ftype);
    $bin = false;
    if (is_file($cache) && filesize($cache) > 0) {
        $bin = (string)@file_get_contents($cache);
        garmin_file_log('FIT relu depuis le cache disque', ['summary' => $sid, 'octets' => strlen($bin)], $pdo);
    } else {
        garmin_file_log('réception fichier FIT', ['summary' => $sid, 'type' => $ftype], $pdo);
        try { $bin = garmin_fetch_activity_file($url, $pdo); }
        catch (Throwable $e) { $res['errors'][] = 'Fichier ' . $sid . ' : ' . $e->getMessage(); garmin_file_log('échec téléchargement FIT', ['summary' => $sid, 'msg' => $e->getMessage()], $pdo); return; }
        /* sauvegardé AVANT le parse/import : un échec SQL ne doit jamais perdre le binaire */
        try { @mkdir(dirname($cache), 0775, true); @file_put_contents($cache, $bin, LOCK_EX); } catch (Throwable $e) {}
    }

    try {
        [$S, $lapDefs] = match ($ftype) {
            'TCX' => tcx_parse_streams($bin),
            'GPX' => gpx_parse_streams($bin),
            default => fit_parse_streams($bin),
        };
    } catch (Throwable $e) { $res['errors'][] = 'Parse ' . $ftype . ' ' . $sid . ' : ' . $e->getMessage(); garmin_file_log('erreur parse ' . $ftype, ['summary' => $sid, 'msg' => $e->getMessage()], $pdo); return; }
    if (stream_length($S) < 5) { $res['errors'][] = 'Fichier ' . $sid . ' (' . $ftype . ') : aucune donnée exploitable.'; garmin_file_log('fichier sans donnée exploitable', ['summary' => $sid, 'type' => $ftype, 'octets' => strlen($bin)], $pdo); return; }

    $meta = $it;
    $meta['_fit'] = $ftype === 'FIT';
    /* Les pushs Garmin (résumé + ping) arrivent souvent en parallèle : si la base est verrouillée
       malgré le busy_timeout, on retente (le fichier est en cache, un retry ne coûte rien). */
    $lastErr = null;
    for ($try = 0; $try < 3; $try++) {
        try { garmin_attach_streams($pdo, $meta, $S, $lapDefs, $res, $sid); $lastErr = null; break; }
        catch (Throwable $e) {
            $lastErr = $e;
            if (!str_contains($e->getMessage(), 'database is locked') && !str_contains($e->getMessage(), 'database table is locked')) break;
            garmin_file_log('base verrouillée — nouvelle tentative', ['summary' => $sid, 'essai' => $try + 2], $pdo);
            sleep(2);
        }
    }
    if ($lastErr !== null) { $res['errors'][] = 'callback fichier : ' . $lastErr->getMessage(); garmin_file_log('échec import FIT (base verrouillée)', ['summary' => $sid, 'msg' => $lastErr->getMessage(), 'cache' => $cache], $pdo); return; }

    $done[] = $sid;
    if (count($done) > 500) $done = array_slice($done, -500);
    try { garmin_cfg_set($pdo, 'garmin_files_imported', json_encode($done)); } catch (Throwable $e) {}
}

/** Push « activityDetails » (repli) : reconstruction des streams depuis les échantillons JSON 1 Hz. */
function garmin_ingest_activity_details(PDO $pdo, array $it, array &$res): void {
    $samples = $it['samples'] ?? null;
    if (!is_array($samples) || count($samples) < 5) return;      // séance manuelle ou non supportée
    $sum = (array)($it['summary'] ?? []);
    $start = (int)($sum['startTimeInSeconds'] ?? ($samples[0]['startTimeInSeconds'] ?? 0));
    if ($start <= 0) return;
    usort($samples, fn($a, $b) => ((int)($a['startTimeInSeconds'] ?? 0)) <=> ((int)($b['startTimeInSeconds'] ?? 0)));

    $S = [];
    foreach ($samples as $sm) {
        if (!is_array($sm)) continue;
        $i = max(0, (int)($sm['startTimeInSeconds'] ?? $start) - $start);
        if ($i > 90000) continue;
        fit_stream_put($S, 'time', $i, (float)$i);
        fit_stream_put($S, 'heartrate', $i, isset($sm['heartRate']) ? (float)$sm['heartRate'] : null);
        fit_stream_put($S, 'velocity_smooth', $i, isset($sm['speedMetersPerSecond']) ? (float)$sm['speedMetersPerSecond'] : null);
        fit_stream_put($S, 'watts', $i, isset($sm['powerInWatts']) ? (float)$sm['powerInWatts'] : null);
        $cad = $sm['bikeCadenceInRoundsPerMinute'] ?? ($sm['runCadenceInStepsPerMinute'] ?? null);
        fit_stream_put($S, 'cadence', $i, $cad !== null ? (float)$cad : null);
        fit_stream_put($S, 'altitude', $i, isset($sm['elevationInMeters']) ? (float)$sm['elevationInMeters'] : null);
        fit_stream_put($S, 'distance', $i, isset($sm['totalDistanceInMeters']) ? (float)$sm['totalDistanceInMeters'] : null);
        fit_stream_put($S, 'temp', $i, isset($sm['airTemperatureCelcius']) ? (float)$sm['airTemperatureCelcius'] : null);
        fit_stream_put($S, 'lat', $i, isset($sm['latitudeInDegree']) ? (float)$sm['latitudeInDegree'] : null);
        fit_stream_put($S, 'lng', $i, isset($sm['longitudeInDegree']) ? (float)$sm['longitudeInDegree'] : null);
    }
    if (stream_length($S) < 5) return;
    $lapDefs = [];
    $laps = $it['laps'] ?? [];
    if (is_array($laps) && count($laps) >= 2) {
        $unix = [];
        foreach ($laps as $lp) { $st2 = (int)($lp['startTimeInSeconds'] ?? 0); if ($st2 > 0) $unix[] = $st2; }
        $lapDefs = fit_lap_defs($unix, $start, stream_length($S));
    }
    garmin_attach_streams($pdo, ['activityId' => (string)($it['activityId'] ?? ''), 'summaryId' => (string)($it['summaryId'] ?? ''),
                                 'startTimeInSeconds' => $start, 'activityType' => (string)($sum['activityType'] ?? ($it['activityType'] ?? '')),
                                 'activityName' => (string)($sum['activityName'] ?? ($it['activityName'] ?? ''))],
                           $S, $lapDefs, $res, (string)($it['summaryId'] ?? ''));
    $res['details'] = ($res['details'] ?? 0) + 1;
}

/** Met à jour la ligne wellness d'un jour en ne touchant QUE les champs fournis (fusion avec l'existant). */
function garmin_ingest_wellness(PDO $pdo, array $it, string $type, array &$res): void {
    $day = null;
    if (!empty($it['calendarDate'])) $day = substr((string)$it['calendarDate'], 0, 10);
    if ($day === null && !empty($it['sleepStartTimestampInSeconds'])) $day = date('Y-m-d', (int)$it['sleepStartTimestampInSeconds'] + (int)($it['durationInSeconds'] ?? 0));
    if ($day === null && !empty($it['summaryId']) && preg_match('/\d{4}-\d{2}-\d{2}/', (string)$it['summaryId'])) $day = substr((string)$it['summaryId'], 0, 10);
    if ($day === null) return;

    $cur = $pdo->prepare('SELECT hrv, resting_hr, sleep_sec, sleep_score, sleep_quality, weight FROM wellness WHERE date = ?');
    $cur->execute([$day]);
    $row = $cur->fetch() ?: [];

    if ($type === 'daily') {   /* Daily Summary : FC repos, pas, kcal… */
        $rhr = !empty($it['restingHeartRateInBeatsPerMinute']) ? (float)$it['restingHeartRateInBeatsPerMinute'] : (!empty($it['restingHeartRateInBeatsPerMinuteFloat']) ? (float)$it['restingHeartRateInBeatsPerMinuteFloat'] : null);
        if ($rhr !== null) $row['resting_hr'] = $rhr;
    }
    if ($type === 'sleep') {
        $sec = (int)($it['durationInSeconds'] ?? 0) ?: null;
        if ($sec === null) $sec = (int)(($it['awakeSleepDurationInSeconds'] ?? 0) + ($it['deepSleepDurationInSeconds'] ?? 0) + ($it['lightSleepDurationInSeconds'] ?? 0) + ($it['remSleepDurationInSeconds'] ?? 0)) ?: null;
        $score = isset($it['overallSleepScore']['value']) ? (float)$it['overallSleepScore']['value'] : (isset($it['sleepScore']['value']) ? (float)$it['sleepScore']['value'] : null);
        if ($sec) $row['sleep_sec'] = (int)$sec;
        if ($score !== null) $row['sleep_score'] = $score;
    }
    if ($type === 'hrv') {     /* HRV Status : moyenne rMSSD de la nuit */
        $v = $it['hrvSummary']['lastNightAvg'] ?? ($it['lastNightAvg'] ?? null);
        if ($v === null && !empty($it['dailyRmssd']['value'])) $v = (float)$it['dailyRmssd']['value'];
        if ($v !== null) $row['hrv'] = (float)$v;
    }
    if (in_array($type, ['weight', 'usermetrics'], true)) {
        if (!empty($it['weightInGrams'])) $row['weight'] = (float)$it['weightInGrams'] / 1000;
        if (!empty($it['weightInKilograms'])) $row['weight'] = (float)$it['weightInKilograms'];
    }

    $row['date'] = $day;
    $row['synced'] = 1;
    $row['readiness'] = compute_readiness_score(
        isset($row['hrv']) ? (float)$row['hrv'] : null,
        isset($row['resting_hr']) ? (float)$row['resting_hr'] : null,
        isset($row['sleep_sec']) ? (int)$row['sleep_sec'] : null,
        isset($row['sleep_score']) ? (float)$row['sleep_score'] : null,
        null, null);
    $cols = ['date', 'hrv', 'resting_hr', 'sleep_sec', 'sleep_score', 'sleep_quality', 'weight', 'readiness', 'synced'];
    $vals = [];
    foreach ($cols as $c) $vals[] = $row[$c] ?? null;
    $sets = implode(', ', array_map(fn ($c) => "$c = excluded.$c", array_slice($cols, 1)));
    $st = $pdo->prepare('INSERT INTO wellness (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ")
        ON CONFLICT(date) DO UPDATE SET $sets");
    $st->execute($vals);
    $res['wellness']++;
}

/** Trouve la base (mono ou multi-utilisateurs) dont le token webhook correspond — authentification du push Garmin sans session. */
function garmin_db_for_webhook_token(string $tok): ?PDO {
    if ($tok === '') return null;
    $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
    $mono = data_dir() . '/app.sqlite';
    if (is_file($mono)) $paths[] = $mono;
    foreach (array_slice($paths, 0, 200) as $p) {
        $pdo = garmin_open_db($p);
        if (!$pdo) continue;
        try {
            $st = $pdo->prepare("SELECT v FROM settings WHERE k='garmin_webhook_token'");
            $st->execute();
            if ((string)$st->fetchColumn() === $tok) return $pdo;
        } catch (Throwable $e) {}
        $pdo = null;
    }
    return null;
}

/** Traite le corps brut d'un webhook push Garmin — $pdo = base résolue par token (aucun cfg()/session). */
function garmin_webhook_process(PDO $pdo, string $raw): array {
    $j = json_decode($raw, true);
    if (!is_array($j)) return ['ignored' => 'payload non JSON'];

    /* Regrouper par type selon les clés connues du format push Garmin */
    $lists = [
        'activity'    => $j['activities'] ?? null,
        'manual'      => $j['manualActivities'] ?? null,      // activités créées manuellement dans Garmin Connect (§6.6 — pas de fichier FIT)
        'manualupd'   => $j['manuallyUpdatedActivities'] ?? null, // modifications manuelles d'une activité existante
        'files'       => $j['activityFiles'] ?? null,     // fichiers .FIT/.TCX/.GPX complets (callbackURL)
        'details'     => $j['activityDetails'] ?? null,   // échantillons 1 Hz JSON (repli)
        'daily'       => $j['dailies'] ?? null,
        'sleep'       => $j['sleeps'] ?? null,
        'hrv'         => $j['hrvs'] ?? ($j['hrv'] ?? null),
        'usermetrics' => $j['usermetrics'] ?? null,
    ];
    /* Ping/Pull (doc §8) : les items {userId, callbackURL} SANS summaryId sont des notifications —
       les données réelles sont récupérées en rappelant la callbackURL (token de pull inclus dans l'URL). */
    /* Clés = clés internes de $lists (pas les noms bruts Garmin) — sinon tous les pings
       tombaient sur « activity » et un fichier FIT était pullé en JSON (perte du binaire). */
    $pingTypes = ['activity' => 'activity', 'manual' => 'activity', 'manualupd' => 'activity', 'files' => 'files', 'details' => 'details'];
    $pings = [];
    foreach ($lists as $type => $items) {
        if (!is_array($items)) continue;
        foreach ($items as $k => $it) {
            if (is_array($it) && !empty($it['callbackURL'])) {
                /* L'item complet est conservé : pour « files », la callbackURL renvoie le
                   binaire .FIT (doc §6.4) et le parse a besoin de summaryId/fileType/startTime. */
                $pings[] = ['url' => (string)$it['callbackURL'], 'type' => $pingTypes[$type] ?? 'activity', 'it' => $it];
                unset($items[$k]);
            }
        }
        $lists[$type] = array_values($items);
    }
    /* Certains types arrivent en tableau plat avec un champ summaryType */
    if (!array_filter($lists) && isset($j[0]) && is_array($j[0])) {
        $map = ['ACTIVITY_SUMMARY' => 'activity', 'MANUAL_ACTIVITY' => 'activity', 'MANUALLY_UPDATED_ACTIVITY' => 'activity', 'DAILY_SUMMARY' => 'daily', 'SLEEP_SUMMARY' => 'sleep', 'HRV_SUMMARY' => 'hrv', 'USERMETRICS_SUMMARY' => 'usermetrics', 'BODYCOMPOSITION_SUMMARY' => 'usermetrics'];
        foreach ($j as $it) {
            if (!is_array($it)) continue;
            $k = $map[(string)($it['summaryType'] ?? '')] ?? null;
            if ($k === null) continue;
            if (!is_array($lists[$k])) $lists[$k] = [$it]; else $lists[$k][] = $it;
        }
    }
    if (!array_filter($lists) && !$pings) {
        /* Journalisé aussi : un push d'un type inconnu ne doit pas passer inaperçu dans « Dernière réception ».
           Les pings (callbackURL) comptent : un payload activityFiles ne contient QUE des pings —
           l'ignorer ici ferait perdre le fichier FIT sans jamais le télécharger. */
        $ign = ['when' => time(), 'res' => ['ignored' => 'aucun type connu (clés : ' . implode(', ', array_slice(array_keys($j), 0, 8)) . ')']];
        try { garmin_cfg_set($pdo, 'garmin_webhook_last', json_encode($ign, JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
        return ['ignored' => $ign['res']['ignored']];
    }

    $uid = (string)($j['userId'] ?? '');
    /* Activity API 2.1 : userId dans chaque résumé (pas à la racine) — repli sur le 1er item des listes connues */
    if ($uid === '') {
        foreach (['activities', 'activityFiles', 'activityDetails', 'moveIQActivities', 'manualActivities', 'manuallyUpdatedActivities', 'dailies', 'sleeps', 'hrvs', 'hrv', 'usermetrics', 'bodyComps', 'pulseox', 'epochs'] as $lk) {
            if (!empty($j[$lk][0]['userId'])) { $uid = (string)$j[$lk][0]['userId']; break; }
        }
    }
    /* Routage : base résolue par token, sauf si le payload désigne un autre utilisateur Garmin */
    if ($uid !== '') {
        try { $st = $pdo->prepare("SELECT v FROM settings WHERE k='garmin_user_id'"); $st->execute(); $curUid = (string)$st->fetchColumn(); } catch (Throwable $e) { $curUid = ''; }
        if ($curUid !== $uid) {
            if ($curUid === '') { try { garmin_cfg_set($pdo, 'garmin_user_id', $uid); } catch (Throwable $e) {} }   // l'ID Garmin se mémorise au 1er push (utile si /user/permissions indisponible)
            $pdo = garmin_find_db($uid) ?: $pdo;
        }
    }

    $res = ['activities' => 0, 'wellness' => 0, 'files' => 0, 'details' => 0, 'errors' => [], 'types' => [], 'uid' => $uid, 'pulled' => 0, 'pings' => count($pings)];
    foreach ($lists as $type => $items) {
        if (!is_array($items)) continue;
        if ($items) $res['types'][$type] = count($items);          // diagnostic : quels types Garmin a poussés
        garmin_ingest($pdo, $items, $type, $res);
    }
    /* Ping/Pull : rappel de chaque callbackURL (le pull token est DANS l'URL, doc §8.2) puis ingestion
       des résumés renvoyés. Timeout court : Garmin attend un ACK < 30 s.
       Cas particulier « files » (doc §6.4) : la callbackURL renvoie le binaire .FIT/.TCX/.GPX,
       téléchargeable UNE seule fois — jamais en JSON : téléchargement + parse directs, sinon le
       fichier est consommé puis perdu et la séance reste en résumé sans courbes. */
    foreach ($pings as $pg) {
        if ($pg['type'] === 'files') {
            try { garmin_ingest_activity_file($pdo, $pg['it'], $res); } catch (Throwable $e) { $res['errors'][] = 'callback fichier : ' . $e->getMessage(); }
            continue;
        }
        try {
            $data = garmin_http_raw('GET', $pg['url'], null, ['Accept: application/json'], 10);
            $items = array_values(array_filter(is_array($data) ? $data : [], 'is_array'));
            $res['pulled'] += count($items);
            if ($items) {
                $res['types'][$pg['type']] = ($res['types'][$pg['type']] ?? 0) + count($items);
                garmin_ingest($pdo, $items, $pg['type'], $res);
            }
        } catch (Throwable $e) {
            $res['errors'][] = 'callback : ' . $e->getMessage();
        }
    }
    try { garmin_cfg_set($pdo, 'garmin_webhook_last', json_encode(['when' => time(), 'res' => $res], JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
    return $res;
}

/* ---------------- HTTP ---------------- */
function garmin_http_excerpt(array $resp): string {
    foreach (['error_description', 'error', 'message'] as $k) if (!empty($resp[$k])) return (string)$resp[$k];
    return substr(json_encode($resp, JSON_UNESCAPED_UNICODE) ?: '', 0, 120);
}

/** POST form-urlencoded minimal (OAuth). */
function garmin_http(string $url, array $params): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 0) throw new RuntimeException('Garmin : service injoignable (réseau/proxy).');
    $j = json_decode((string)$body, true);
    if (!is_array($j)) return ['_http' => $code, '_raw' => substr((string)$body, 0, 500)];
    if ($code >= 400) return $j + ['_http' => $code];
    return $j;
}

/** HTTP minimal renvoyant le code de statut (sans exception sur 4xx — pour les sondes). */
function garmin_http_code(string $method, string $url, array $headers, int $timeout = 15): int {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_values(array_filter($headers)),
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $code;
}

/** Le payload est un ping (doc §8.2) : items {userId, callbackURL} — les données réelles doivent être
    récupérées en rappelant la callbackURL (Ping/Pull). Scan GÉNÉRIQUE : les types de résumés évoluent
    (stressDetails…) et un ping non reconnu serait rejeté 403 au lieu d'être ACK (retry horaire 7 j). */
function garmin_payload_is_ping(array $j): bool {
    foreach ($j as $v) {
        if (is_array($v) && !empty($v[0]['callbackURL'])) return true;
    }
    return false;
}

/** HTTP générique avec token Bearer — renvoie le JSON décodé, lève une exception avec extrait du corps si erreur. */
function garmin_http_raw(string $method, string $url, ?string $jsonBody, array $headers, int $timeout = 25) {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_values(array_filter($headers)),
    ];
    if ($jsonBody !== null) $opts[CURLOPT_POSTFIELDS] = $jsonBody;
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 0) throw new RuntimeException('Garmin : service injoignable (réseau/proxy).');
    if ($code >= 400) throw new RuntimeException('Garmin (HTTP ' . $code . ') : ' . substr(strip_tags((string)$body), 0, 300));
    $j = json_decode((string)$body, true);
    return is_array($j) ? $j : [];
}
