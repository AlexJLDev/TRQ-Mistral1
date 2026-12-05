<?php
require_once __DIR__ . '/fit_lib.php';

/* Zepp / Amazfit — interconnexion TRQ ⇄ Zepp Open Platform (devopen.zepp.com).

   Plateforme officielle « Zepp Thirdparty Open Platform » (à ne pas confondre avec
   Zepp OS, le framework des mini-apps de la montre, qui ne sait pas lire les
   séances). Prérequis CÔTÉ ZEPP (portail partenaire, manuel — une seule fois) :
     1. compte développeur + vérification entreprise ;
     2. enregistrement de l'application avec :
          - Authorization Callback URL : <origine>/oauth_zepp.php
          - Data Callback URL         : <origine>/zepp_webhook.php?token=…
     3. demande des permissions de données (Workout / Sleep / Heart Rate / Body…) ;
     4. génération du Client ID + Client Secret → carte « Zepp / Amazfit » des
        Paramètres (chiffrés automatiquement via gcfg_set).

   Modèles de livraison Zepp :
     - SÉANCES  : « ping-pull » → Zepp PING le data callback, TRQ télécharge le
       fichier .FIT (lien à usage unique, 24 h, Bearer obligatoire) → parseur
       fit_lib.php → page d'analyse complète.
     - SANTÉ    : « push » → sommeil / HRV poussés en JSON sur le data callback.
     - HISTORIQUE : backfill asynchrone (30 j max par requête, 50 req/h par app).

   En complément du webhook, TRQ peut TIRER les données en REST (bouton
   « Synchroniser » de la carte) — base https://api-open.zepp.com :
     - GET /users/-/profile             → identité du compte ;
     - GET /users/-/sports              → liste des séances (types « simples » :
       course/marche surtout — le reste arrive par le ping-pull FIT) ;
     - GET /users/-/sleep?interval=daily → nuits de sommeil (stades + score).
   Chaque requête couvre 90 jours maximum (7 j pour la FC minute) ; les plages
   trop longues sont TRONQUÉES silencieusement → on découpe par blocs de 30 j.
   Réponses en liste : {"items": [...]} — un « code » non nul = erreur métier.

   OAuth 2.0 (spécificité Zepp) :
     - page de consentement : https://user.zepp.com/oauth2/index.html#/login ;
     - pour recevoir un refresh token, la requête d'autorisation DOIT porter
       token=["access","refresh"] (littéral JSON, virgule non encodée) — sans lui
       le token d'accès (1 h) est livré SANS refresh : tout meurt dans l'heure ;
     - échange   : POST https://auth.zepp.com/v2/oauth2/access_token (form-urlencoded,
       client_secret requis, pas de PKCE documenté) ;
     - renouvellement : POST https://auth.zepp.com/v2/oauth2/refresh_token avec
       EN PLUS l'en-tête Authorization: Bearer <access_token> (particularité Zepp).

   Clés de configuration :
     - zepp_client_id        (réglage GLOBAL d'application — gcfg, repli settings utilisateur)
     - zepp_client_secret    (idem, chiffré AES-256-GCM via gcfg_set)
     - zepp_webhook_token    (secret dans l'URL du data callback — GLOBAL)
     - zepp_access_token     (par utilisateur, chiffré)
     - zepp_refresh_token    (chiffré)
     - zepp_token_exp        (expiration du token d'accès, timestamp unix)
     - zepp_user_id          (userId Zepp — route les webhooks multi-utilisateurs)
     - zepp_user_display     (pseudo affiché après liaison)
     - zepp_webhook_last     (JSON : dernier événement reçu — diagnostic)
     - zepp_last_sync        (JSON : résultat du dernier pull manuel)
     - zepp_files_imported   (JSON : fichiers FIT déjà téléchargés — liens à usage unique)
*/

/* Endpoints Zepp Open Platform */
const ZEPP_AUTHORIZE_PAGE = 'https://user.zepp.com/oauth2/index.html';
const ZEPP_TOKEN_URL      = 'https://auth.zepp.com/v2/oauth2/access_token';
const ZEPP_REFRESH_URL    = 'https://auth.zepp.com/v2/oauth2/refresh_token';
const ZEPP_API_BASE       = 'https://api-open.zepp.com';

/* ---------------- Identifiants de l'APPLICATION ---------------- */

/** Client ID + Secret de l'app Zepp (réglage global d'abord, repli utilisateur). */
function zepp_client_creds(): array {
    $id = trim((string)gcfg('zepp_client_id', ''));
    $sec = trim((string)gcfg('zepp_client_secret', ''));
    if ($id === '' || $sec === '') {
        try {
            $id2 = trim((string)cfg('zepp_client_id', ''));
            $sec2 = trim((string)cfg('zepp_client_secret', ''));
            if ($id === '') $id = $id2;
            if ($sec === '') $sec = $sec2;
        } catch (Throwable $e) {}
    }
    return [$id, $sec];
}

/** URL de rappel OAuth à enregistrer chez Zepp : <origine de l'app>/oauth_zepp.php */
function zepp_redirect_uri(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string)cfg('trust_proxy', '0') === '1';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    return ($https ? 'https' : 'http') . '://' . $host . '/oauth_zepp.php';
}

/** Base d'URL sans le nom de fichier OAuth (pour construire l'URL du data callback). */
function zepp_url_base(): string {
    return (string)preg_replace('~/oauth_zepp\.php$~', '', zepp_redirect_uri());
}

/** URL du data callback à enregistrer dans le portail Zepp (token global inclus, généré au premier affichage). */
function zepp_webhook_uri(): string {
    $tok = trim((string)gcfg('zepp_webhook_token', ''));
    if ($tok === '') {
        try { $tok = trim((string)cfg('zepp_webhook_token', '')); } catch (Throwable $e) {}
        if ($tok === '') $tok = bin2hex(random_bytes(24));
        try { gcfg_set('zepp_webhook_token', $tok); } catch (Throwable $e) {}
    }
    return zepp_url_base() . '/zepp_webhook.php?token=' . $tok;
}

/* ---------------- Statut / OAuth ---------------- */

/** Statut de la connexion Zepp — renouvellement AUTOMATIQUE du token (valable 1 h) si un refresh token existe. */
function zepp_status(): array {
    [$clientId, $secret] = zepp_client_creds();
    $token = trim((string)cfg('zepp_access_token', ''));
    $exp   = (int)cfg('zepp_token_exp', '0');
    $rt    = trim((string)cfg('zepp_refresh_token', ''));
    $note  = '';
    $expReload = $exp;
    if ($token !== '' && $exp !== 0 && $exp <= time() && $rt !== '') {
        try {
            zepp_refresh_token();
            $expReload = (int)cfg('zepp_token_exp', '0');
            $note = 'token renouvelé automatiquement';
        } catch (Throwable $e) {
            $note = $e->getMessage();
        }
    }
    $expired = $expReload !== 0 && $expReload <= time();
    $badRt = $note !== '' && preg_match('/HTTP 4\d\d/', $note) === 1;
    return [
        'configured'   => $clientId !== '' && $secret !== '',
        'connected'    => $token !== '' && (!$expired || ($rt !== '' && !$badRt)),
        'client_id'    => $clientId,
        'expires_at'   => $expReload,
        'token_note'   => $note,
        'linked_at'    => (int)cfg('zepp_linked_at', '0'),
        'display'      => (string)cfg('zepp_user_display', ''),
        'user_id'      => (string)cfg('zepp_user_id', ''),
        'webhook_last' => json_decode((string)cfg('zepp_webhook_last', '[]'), true) ?: [],
        'last_sync'    => json_decode((string)cfg('zepp_last_sync', '[]'), true) ?: [],
    ];
}

/**
 * URL de consentement Zepp. $popup=true → mode pop-up transporté dans le state
 * ('p'… / 'r'…), comme chez Garmin. Le paramètre token=["access","refresh"] — qui
 * débloque le refresh token — est ajouté à part pour garder sa virgule littérale
 * (http_build_query l'encoderait %2C ; la doc montre la forme brute).
 */
function zepp_authorize_url(bool $popup = false): string {
    $q = http_build_query([
        'response_type' => 'code',
        'client_id'     => zepp_client_creds()[0],
        'redirect_uri'  => zepp_redirect_uri(),
        'state'         => ($popup ? 'p' : 'r') . bin2hex(random_bytes(8)),
    ]);
    /* token=["access","refresh"] copié AU CARACTÈRE près de la doc (virgule littérale —
       rawurlencode la donnerait %2C ; c'est ce paramètre qui débloque le refresh token) */
    $q .= '&token=' . str_replace('%2C', ',', rawurlencode('["access","refresh"]'));
    return ZEPP_AUTHORIZE_PAGE . '?' . $q . '#/login';
}

/** Échange le code d'autorisation contre les tokens (callback oauth_zepp.php). */
function zepp_exchange_code(string $code): array {
    $resp = zepp_http(ZEPP_TOKEN_URL, [
        'grant_type'    => 'authorization_code',
        'code'          => $code,
        'client_id'     => zepp_client_creds()[0],
        'client_secret' => zepp_client_creds()[1],
        'redirect_uri'  => zepp_redirect_uri(),
    ]);
    if (empty($resp['access_token'])) throw new RuntimeException('Zepp : réponse OAuth inattendue (' . zepp_http_excerpt($resp) . ').');
    zepp_store_tokens($resp);
    return $resp;
}

function zepp_store_tokens(array $resp): void {
    cfg_set('zepp_access_token', (string)$resp['access_token']);
    cfg_set('zepp_refresh_token', (string)($resp['refresh_token'] ?? cfg('zepp_refresh_token', '')));
    cfg_set('zepp_token_exp', (string)(time() + (int)($resp['expires_in'] ?? 3600) - 60));
}

/** Rafraîchit le token d'accès — particularité Zepp : l'appel exige le token (bientôt expiré) en Bearer. */
function zepp_refresh_token(): void {
    $rt = trim((string)cfg('zepp_refresh_token', ''));
    $old = trim((string)cfg('zepp_access_token', ''));
    if ($rt === '') throw new RuntimeException('Zepp : pas de refresh token — reconnectez le compte.');
    $ch = curl_init(ZEPP_REFRESH_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $rt,
            'client_id'     => zepp_client_creds()[0],
            'client_secret' => zepp_client_creds()[1],
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Authorization: Bearer ' . $old],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 0) throw new RuntimeException('Zepp : service injoignable (réseau/proxy).');
    $j = json_decode((string)$body, true);
    if (!is_array($j) || empty($j['access_token'])) throw new RuntimeException('Zepp (HTTP ' . $code . ') : rafraîchissement du token échoué (' . zepp_http_excerpt(is_array($j) ? $j : []) . ').');
    zepp_store_tokens($j);
}

/** Garantit un token d'accès frais (refresh auto si proche de l'expiration). */
function zepp_access_token(): string {
    $exp = (int)cfg('zepp_token_exp', '0');
    if ($exp !== 0 && $exp < time() + 60) zepp_refresh_token();
    return (string)cfg('zepp_access_token', '');
}

/** Appel API authentifié (Bearer) — GET avec query optionnel. Tente un refresh si 401. */
function zepp_api_get(string $path, array $query = [], int $timeout = 25) {
    $tok = zepp_access_token();
    if ($tok === '') throw new RuntimeException('Zepp : compte non connecté.');
    $url = ZEPP_API_BASE . $path . ($query ? '?' . http_build_query($query) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $tok, 'Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 0) throw new RuntimeException('Zepp : service injoignable (réseau/proxy).');
    if ($code === 401) {                       /* token expiré côté Zepp → un refresh puis un seul essai de plus */
        zepp_refresh_token();
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . (string)cfg('zepp_access_token', ''), 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    }
    if ($code >= 400) throw new RuntimeException('Zepp (HTTP ' . $code . ') : ' . substr(strip_tags((string)$body), 0, 300));
    return json_decode((string)$body, true) ?: [];
}

/** Déconnecte le compte Zepp (les clés d'app restent en place). */
function zepp_disconnect(): void {
    foreach (['zepp_access_token', 'zepp_refresh_token', 'zepp_token_exp', 'zepp_user_id', 'zepp_user_display'] as $k) cfg_set($k, '');
}

/* ---------------- Helpers HTTP / lecture défensive des payloads ---------------- */

/** POST form-urlencoded → JSON (échange / refresh OAuth). */
function zepp_http(string $url, array $params): array {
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
    if ($code === 0) throw new RuntimeException('Zepp : service injoignable (réseau/proxy).');
    $j = json_decode((string)$body, true);
    if (!is_array($j)) return ['_http' => $code, '_raw' => substr((string)$body, 0, 500)];
    if ($code >= 400) return $j + ['_http' => $code];
    return $j;
}

function zepp_http_excerpt(array $resp): string {
    unset($resp['access_token'], $resp['refresh_token']);
    return substr(json_encode($resp, JSON_UNESCAPED_UNICODE) ?: '{}', 0, 200);
}

/** Premier champ numérique trouvé (les payloads Zepp varient selon le type de données). */
function zepp_num(array $it, array $keys): ?float {
    foreach ($keys as $k) {
        if (isset($it[$k]) && is_numeric($it[$k])) {
            $v = (float)$it[$k];
            if ($v > 0) return $v;                     /* les « non mesuré » Zepp sont des sentinelles négatives */
        }
    }
    return null;
}

/** Premier champ texte non vide trouvé. */
function zepp_str(array $it, array $keys): string {
    foreach ($keys as $k) {
        if (isset($it[$k]) && is_scalar($it[$k]) && trim((string)$it[$k]) !== '') return trim((string)$it[$k]);
    }
    return '';
}

/** Réponse « liste » Zepp : {"items":[…]} avec un code métier éventuel même en HTTP 200. */
function zepp_items(array $body): array {
    if (isset($body['code']) && (int)$body['code'] !== 0) {
        throw new RuntimeException('Zepp : erreur métier ' . $body['code'] . (isset($body['message']) ? ' — ' . $body['message'] : ''));
    }
    $items = $body['items'] ?? null;
    return is_array($items) ? $items : [];
}

/** Type de séance Zepp (chaîne type OUTDOOR_RUN) → sport TRQ (ride/run/swim/other). */
function zepp_sport_from_type(string $type): string {
    $t = strtoupper(trim($type));
    if (preg_match('/CYCL|RIDE|BIKE|SPIN/', $t)) return 'ride';
    if (preg_match('/RUN|TREADMILL|TRAIL/', $t)) return 'run';
    if (preg_match('/SWIM/', $t)) return 'swim';
    return 'other';
}

/* ---------------- Pull REST : séances + sommeil ---------------- */

/** Re-traite une séance via le pipeline standard (comme une séance ICU) — base imposée : contexte webhook/sync. */
function zepp_analyze_row(PDO $pdo, array $row): void {
    $GLOBALS['TRQ_DB_OVERRIDE'] = $pdo;
    try {
        process_activity($row);
    } finally {
        $GLOBALS['TRQ_DB_OVERRIDE'] = null;
    }
}

/** Anti-doublon : jour + sport + durée proche (±20 % ou ±2 min) = déjà enregistrée (intervals.icu, Garmin, Zepp…). */
function zepp_already_exists(PDO $pdo, string $day, string $sport, int $dur, string $ownId): bool {
    try {
        $chk = $pdo->prepare("SELECT id, duration FROM activities WHERE substr(date,1,10) = ? AND sport = ? AND id <> ?");
        $chk->execute([$day, $sport, $ownId]);
        foreach ($chk->fetchAll() as $ex) {
            $ed = (int)$ex['duration'];
            $tol = max(120, (int)round(0.2 * max($dur, $ed)));
            if ($ed > 0 && $dur > 0 && abs($ed - $dur) <= $tol) return true;
        }
    } catch (Throwable $e) {}
    return false;
}

/** Liste des séances Zepp (/users/-/sports) → activities. Les types non couverts par cette liste arrivent par le webhook FIT. */
function zepp_sync_workouts(int $days = 90, array &$res = []): void {
    $tz = date('e') ?: 'UTC';
    /* troncation silencieuse au-delà de 90 j → blocs de 30 j, du plus récent au plus ancien */
    for ($end = strtotime('today'); $end > strtotime('today') - $days * 86400;) {
        $start = max(strtotime('today') - $days * 86400 + 86400, $end - 29 * 86400);
        $body = zepp_api_get('/users/-/sports', [
            'startDate' => date('Y-m-d', $start),
            'endDate'   => date('Y-m-d', $end),
            'timezone'  => $tz,
        ]);
        foreach (zepp_items($body) as $it) {
            $trackId = zepp_str($it, ['trackId', 'trackid', 'id']);
            $startTs = (int)($it['startTime'] ?? 0);
            if ($trackId === '' || $startTs <= 0) continue;
            $id = 'z-' . $trackId;
            $ztype = zepp_str($it, ['type', 'sportType', 'workoutType']);
            $sport = zepp_sport_from_type($ztype);
            $dur = (int)(zepp_num($it, ['duration', 'runTime', 'sportTime', 'durationInSeconds']) ?? 0);
            if ($dur <= 0) {
                $endTs = (int)($it['endTime'] ?? ($it['finishTime'] ?? 0));
                if ($endTs > $startTs) $dur = $endTs - $startTs;
            }
            if ($dur <= 0) continue;
            $day = date('Y-m-d', $startTs);
            if (zepp_already_exists(db(), $day, $sport, $dur, $id)) { $res['skipped']++; continue; }
            $fields = [
                'id'        => $id,
                'date'      => gmdate('Y-m-d\TH:i:s\Z', $startTs),
                'type'      => $ztype !== '' ? $ztype : 'workout',
                'sport'     => $sport,
                'name'      => zepp_str($it, ['name', 'workoutName', 'title']) ?: 'Séance Zepp',
                'duration'  => $dur,
                'distance'  => (float)(zepp_num($it, ['distance', 'distanceMeters', 'dis']) ?? 0),
                'avg_hr'    => (float)(zepp_num($it, ['averageHeartRate', 'avgHeartRate', 'avgHr', 'avg_heart_rate']) ?? 0),
                'max_hr'    => (float)(zepp_num($it, ['maxHeartRate', 'maxHr', 'max_heart_rate']) ?? 0),
                'avg_speed' => 0.0,
                'source'    => 'zepp',
                'synced'    => 3,                    /* 3 = importé depuis Zepp */
            ];
            $dist = (float)$fields['distance'];
            if ($dist > 0 && $dur > 0) $fields['avg_speed'] = round($dist / $dur, 2);
            $cols = implode(', ', array_keys($fields));
            $ph = implode(',', array_fill(0, count($fields), '?'));
            $sets = [];
            foreach (array_keys($fields) as $k) if ($k !== 'id') $sets[] = "$k=excluded.$k";
            db()->prepare("INSERT INTO activities ($cols) VALUES ($ph) ON CONFLICT(id) DO UPDATE SET " . implode(', ', $sets))
                ->execute(array_values($fields));
            $res['activities']++;
            try {
                $row = db()->prepare('SELECT * FROM activities WHERE id = ?');
                $row->execute([$id]);
                if ($r = $row->fetch()) zepp_analyze_row(db(), $r);
            } catch (Throwable $e) {
                $res['errors'][] = 'Analyse ' . $id . ' : ' . $e->getMessage();
            }
        }
        $end = $start - 86400;
    }
}

/** Nuits de sommeil (/users/-/sleep?interval=daily) → wellness (durée + score). */
function zepp_sync_sleep(int $days = 30, array &$res = []): void {
    $tz = date('e') ?: 'UTC';
    for ($end = strtotime('today'); $end > strtotime('today') - $days * 86400;) {
        $start = max(strtotime('today') - $days * 86400 + 86400, $end - 29 * 86400);
        $body = zepp_api_get('/users/-/sleep', [
            'startDate' => date('Y-m-d', $start),
            'endDate'   => date('Y-m-d', $end),
            'interval'  => 'daily',
            'timezone'  => $tz,
        ]);
        foreach (zepp_items($body) as $it) {
            $startTs = (int)($it['start'] ?? 0);
            $stopTs = (int)($it['stop'] ?? 0);
            if ($startTs <= 0 || $stopTs <= $startTs) continue;
            /* durée endormie Zepp : en lit − éveil si connu, sinon somme des stades, sinon durée totale (jamais 0 fabriqué) */
            $span = $stopTs - $startTs;
            $deep = zepp_num($it, ['deepSleepTime']);      /* minutes */
            $light = zepp_num($it, ['shallowSleepTime']);
            $rem = zepp_num($it, ['remSleepTime', 'rem']);
            $awake = zepp_num($it, ['wakeTime', 'awakeTime']);
            $staged = ($deep !== null ? $deep : 0) + ($light !== null ? $light : 0) + ($rem !== null ? $rem : 0);
            if ($awake !== null) $sec = max(0, $span - (int)round($awake * 60));
            elseif ($staged > 0) $sec = (int)round($staged * 60);
            else $sec = $span;
            $score = zepp_num($it, ['sleepScore', 'score']);
            $day = date('Y-m-d', $stopTs);                 /* la nuit est comptée sur le jour du réveil */
            $cur = db()->prepare('SELECT hrv, resting_hr, sleep_sec, sleep_score, weight FROM wellness WHERE date = ?');
            $cur->execute([$day]);
            $row = $cur->fetch() ?: [];
            if ($sec > 0) $row['sleep_sec'] = $sec;
            if ($score !== null) $row['sleep_score'] = $score;
            $row['date'] = $day;
            $row['synced'] = 1;
            $row['readiness'] = compute_readiness_score(
                isset($row['hrv']) ? (float)$row['hrv'] : null,
                isset($row['resting_hr']) ? (float)$row['resting_hr'] : null,
                isset($row['sleep_sec']) ? (int)$row['sleep_sec'] : null,
                isset($row['sleep_score']) ? (float)$row['sleep_score'] : null,
                null, null);
            $cols = ['date', 'hrv', 'resting_hr', 'sleep_sec', 'sleep_score', 'weight', 'readiness', 'synced'];
            $vals = [];
            foreach ($cols as $c) $vals[] = $row[$c] ?? null;
            $sets = implode(', ', array_map(fn ($c) => "$c = excluded.$c", array_slice($cols, 1)));
            db()->prepare('INSERT INTO wellness (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ")
                ON CONFLICT(date) DO UPDATE SET $sets")->execute($vals);
            $res['wellness']++;
        }
        $end = $start - 86400;
    }
}

/** Synchronisation complète (bouton de la carte) — séances + sommeil. */
function zepp_sync_all(int $days = 90): array {
    $res = ['activities' => 0, 'wellness' => 0, 'skipped' => 0, 'errors' => []];
    zepp_sync_workouts($days, $res);
    zepp_sync_sleep(min($days, 30), $res);
    $res['when'] = time();
    try { cfg_set('zepp_last_sync', json_encode($res, JSON_UNESCAPED_UNICODE)); } catch (Throwable $e) {}
    return $res;
}

/* ---------------- Data callback (webhooks ping-pull + push santé) ---------------- */

/** Corps de webhook Zepp : tableau JSON dont les éléments sont des JSON sérialisés en chaînes (double décodage). */
function zepp_webhook_events(string $raw): array {
    $j = json_decode(trim($raw), true);
    if ($j === null) return [];
    if (!is_array($j)) $j = [$j];
    $out = [];
    foreach ($j as $ev) {
        if (is_string($ev)) {
            $dec = json_decode($ev, true);
            if (is_array($dec)) $out[] = $dec;
        } elseif (is_array($ev)) {
            $out[] = $ev;
        }
    }
    return $out;
}

/** Trouve la base utilisateur possédant ce userId Zepp (multi-utilisateurs). */
function zepp_find_db(string $zuserId): ?PDO {
    if ($zuserId === '') return null;
    $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
    $mono = data_dir() . '/app.sqlite';
    if (is_file($mono)) $paths[] = $mono;
    foreach (array_slice($paths, 0, 200) as $p) {
        $pdo = zepp_open_db($p);
        if (!$pdo) continue;
        try {
            $st = $pdo->prepare("SELECT v FROM settings WHERE k='zepp_user_id'");
            $st->execute();
            if ((string)$st->fetchColumn() === $zuserId) return $pdo;
        } catch (Throwable $e) {}
        $pdo = null;
    }
    return null;
}

/** Trouve la base (mono ou multi) dont le token de data callback correspond — authentification sans session. */
function zepp_db_for_webhook_token(string $tok): ?PDO {
    if ($tok === '') return null;
    $paths = glob(data_dir() . '/users/u*.sqlite') ?: [];
    $mono = data_dir() . '/app.sqlite';
    if (is_file($mono)) $paths[] = $mono;
    foreach (array_slice($paths, 0, 200) as $p) {
        $pdo = zepp_open_db($p);
        if (!$pdo) continue;
        try {
            $st = $pdo->prepare("SELECT v FROM settings WHERE k='zepp_webhook_token'");
            $st->execute();
            if ((string)$st->fetchColumn() === $tok) return $pdo;
        } catch (Throwable $e) {}
        $pdo = null;
    }
    return null;
}

/** PDO SQLite en lecture/écriture hors session (webhooks) — même sémantique que garmin_open_db. */
function zepp_open_db(string $path): ?PDO {
    if (!is_file($path)) return null;
    try {
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA busy_timeout=5000');
        $pdo->exec('PRAGMA journal_mode=WAL');
        return $pdo;
    } catch (Throwable $e) { return null; }
}

/** Lit/écrit un réglage directement dans la base passée (sans cfg()/session — webhooks). */
function zepp_cfg_get(PDO $pdo, string $k, string $default = ''): string {
    try {
        $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? $default : (string)$v;
    } catch (Throwable $e) { return $default; }
}

function zepp_cfg_set(PDO $pdo, string $k, string $v): void {
    try {
        $pdo->prepare('INSERT INTO settings(k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
    } catch (Throwable $e) {}
}

/** Télécharge un fichier .FIT depuis l'URL du ping Zepp (lien à usage unique, 24 h, Bearer requis). */
function zepp_fetch_activity_file(string $url): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER     => ['Accept: application/octet-stream, */*', 'Authorization: Bearer ' . zepp_access_token()],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code === 0) throw new RuntimeException('téléchargement impossible (réseau/proxy).');
    if ($code === 410) throw new RuntimeException('déjà téléchargé (410 — un seul accès).');
    if ($code >= 400) throw new RuntimeException('HTTP ' . $code . '.');
    if ((string)$body === '') throw new RuntimeException('fichier vide.');
    return (string)$body;
}

/** Ping d'activité Zepp : télécharge le .FIT, le parse et l'importe comme chez Garmin (streams + analyse complète). */
function zepp_ingest_activity_file(PDO $pdo, array $ev, array &$res): void {
    /* l'URL du fichier se trouve (selon la version du contrat) dans callbackURL / file.url / fitUrl */
    $url = zepp_str($ev, ['callbackURL', 'fitUrl']);
    if ($url === '' && isset($ev['file'])) $url = zepp_str((array)$ev['file'], ['url', 'callbackURL']);
    if ($url === '') { $res['errors'][] = 'ping sans URL de fichier'; return; }
    $fid = zepp_str($ev, ['summaryId', 'trackId', 'eventId', 'id']);
    if ($fid === '') $fid = md5($url);
    try { $done = json_decode((string)zepp_cfg_get($pdo, 'zepp_files_imported', '[]'), true) ?: []; } catch (Throwable $e) { $done = []; }
    if (in_array($fid, $done, true)) { $res['skipped'] = ($res['skipped'] ?? 0) + 1; return; }
    try {
        $bin = zepp_fetch_activity_file($url);
        [$S, $lapDefs] = fit_parse_streams($bin);
    } catch (Throwable $e) {
        $res['errors'][] = 'FIT ' . substr($fid, 0, 12) . ' : ' . $e->getMessage();
        return;
    }
    $done[] = $fid;
    zepp_cfg_set($pdo, 'zepp_files_imported', json_encode(array_slice($done, -500)));
    /* l'heure de départ vient du ping (le parser FIT ne renvoie que des streams relatifs) */
    zepp_ingest_streams($pdo, $S, (int)($ev['startTime'] ?? ($ev['start_time'] ?? 0)), $fid, $res);
}

/** Import d'une séance depuis des streams parsés : crée/maj la ligne activities, attache les streams, lance l'analyse. */
function zepp_ingest_streams(PDO $pdo, array $S, int $start, string $fid, array &$res): void {
    $n = stream_length($S);
    if ($n <= 0) { $res['errors'][] = 'FIT sans échantillon'; return; }
    $dist = !empty($S['distance']) ? (float)end($S['distance']) : 0.0;
    $hrNz = array_values(array_filter($S['heartrate'] ?? [], fn ($x) => $x > 0));
    $spdNz = array_values(array_filter($S['velocity_smooth'] ?? [], fn ($x) => $x > 0));
    $alt = $S['altitude'] ?? [];
    $sport = 'other';
    $id = 'z-' . $fid;
    $day = $start > 0 ? date('Y-m-d', $start) : '';
    $row = null;
    try {
        $q = $pdo->prepare('SELECT * FROM activities WHERE id = ?');
        $q->execute([$id]);
        if ($r = $q->fetch()) $row = $r;
        if (!$row && $day !== '' && zepp_already_exists($pdo, $day, $sport, $n, $id)) {
            /* déjà connue (intervals.icu, pull /sports, résumé précédent) → on tente de rattacher les streams */
            $chk = $pdo->prepare('SELECT * FROM activities WHERE substr(date,1,10) = ? AND sport = ? AND streams IS NULL');
            $chk->execute([$day, $sport]);
            foreach ($chk->fetchAll() as $ex) {
                $tol = max(120, (int)round(0.25 * max($n, (int)$ex['duration'])));
                if (abs((int)$ex['duration'] - $n) <= $tol) { $row = $ex; break; }
            }
        }
        /* cadence FIT course/nat : le fichier stocke des rpm (un pied / un bras) → pas par minute ×2 */
        if ($row && in_array($row['sport'], ['run', 'swim'], true) && !empty($S['cadence']))
            $S['cadence'] = array_map(fn ($x) => $x > 0 ? $x * 2 : 0, $S['cadence']);
    } catch (Throwable $e) {}
    if ($row && $row['streams'] !== null) { $res['skipped'] = ($res['skipped'] ?? 0) + 1; return; }
    if (!$row) {
        if ($day === '') { $res['errors'][] = 'séance sans date'; return; }
        $row = [
            'id' => $id,
            'date' => gmdate('Y-m-d\TH:i:s\Z', max(1, $start)),
            'type' => 'workout',                        /* le type précis viendra du pull /sports ou d'un résumé ultérieur */
            'sport' => $sport,
            'name' => 'Séance Zepp',
            'duration' => $n,
            'distance' => $dist,
            'elev' => garmin_elev_gain($alt),
            'avg_hr' => $hrNz ? round(array_sum($hrNz) / count($hrNz)) : 0,
            'max_hr' => $hrNz ? (float)max($hrNz) : 0,
            'avg_speed' => $spdNz ? round(array_sum($spdNz) / count($spdNz), 2) : 0,
            'source' => 'zepp',
            'synced' => 3,
        ];
        $cols = implode(', ', array_keys($row));
        $ph = implode(',', array_fill(0, count($row), '?'));
        $pdo->prepare("INSERT INTO activities ($cols) VALUES ($ph)")->execute(array_values($row));
        $res['activities'] = ($res['activities'] ?? 0) + 1;
    }
    $row['streams'] = gzcompress(json_encode($S), 6);
    $pdo->prepare('UPDATE activities SET streams = ? WHERE id = ?')->execute([$row['streams'], $row['id']]);
    try {
        zepp_analyze_row($pdo, $row);              /* NP, IF, TSS, zones, MMP, tours… comme une séance ICU */
        $res['files'] = ($res['files'] ?? 0) + 1;
    } catch (Throwable $e) {
        $res['errors'][] = 'Analyse ' . $row['id'] . ' : ' . $e->getMessage();
    }
}

/** Résumé santé poussé (sommeil / HRV / poids…) → wellness. Formes défensives : le contrat exact varie par métrique. */
function zepp_ingest_wellness(PDO $pdo, array $ev, array &$res): void {
    $day = zepp_str($ev, ['calendarDate', 'date']);
    if ($day === '') {
        $ts = (int)($ev['stop'] ?? ($ev['timestamp'] ?? ($ev['startTime'] ?? 0)));
        if ($ts > 0) $day = date('Y-m-d', $ts);
    }
    if ($day === '') return;
    $day = substr($day, 0, 10);
    $cur = $pdo->prepare('SELECT hrv, resting_hr, sleep_sec, sleep_score, weight FROM wellness WHERE date = ?');
    $cur->execute([$day]);
    $row = $cur->fetch() ?: [];
    if (isset($ev['sleepScore']) || isset($ev['start']) || isset($ev['deepSleepTime'])) {
        $startTs = (int)($ev['start'] ?? 0);
        $stopTs = (int)($ev['stop'] ?? 0);
        if ($startTs > 0 && $stopTs > $startTs) {
            $span = $stopTs - $startTs;
            $deep = zepp_num($ev, ['deepSleepTime']);
            $light = zepp_num($ev, ['shallowSleepTime']);
            $rem = zepp_num($ev, ['remSleepTime', 'rem']);
            $awake = zepp_num($ev, ['wakeTime', 'awakeTime']);
            $staged = ($deep !== null ? $deep : 0) + ($light !== null ? $light : 0) + ($rem !== null ? $rem : 0);
            if ($awake !== null) $sec = max(0, $span - (int)round($awake * 60));
            elseif ($staged > 0) $sec = (int)round($staged * 60);
            else $sec = $span;
            if ($sec > 0) $row['sleep_sec'] = $sec;
        }
        $score = zepp_num($ev, ['sleepScore', 'score']);
        if ($score !== null) $row['sleep_score'] = $score;
    }
    if (!empty($ev['hrv'])) {                       /* HRV Zepp = lastNightAvg, algorithme non défini par la doc */
        $row['hrv'] = (float)$ev['hrv'];
    } elseif (isset($ev['hrvValues']['lastNightAvg'])) {
        $row['hrv'] = (float)$ev['hrvValues']['lastNightAvg'];
    }
    $w = zepp_num($ev, ['weight', 'weightKilograms']);
    if ($w !== null && $w >= 25 && $w <= 500) $row['weight'] = $w;   /* unités /users/-/body non documentées : kg plausible seulement */
    if (empty($row) || (empty($row['sleep_sec']) && empty($row['sleep_score']) && empty($row['hrv']) && empty($row['weight']))) return;
    $row['date'] = $day;
    $row['synced'] = 1;
    $row['readiness'] = compute_readiness_score(
        isset($row['hrv']) ? (float)$row['hrv'] : null,
        isset($row['resting_hr']) ? (float)$row['resting_hr'] : null,
        isset($row['sleep_sec']) ? (int)$row['sleep_sec'] : null,
        isset($row['sleep_score']) ? (float)$row['sleep_score'] : null,
        null, null);
    $cols = ['date', 'hrv', 'resting_hr', 'sleep_sec', 'sleep_score', 'weight', 'readiness', 'synced'];
    $vals = [];
    foreach ($cols as $c) $vals[] = $row[$c] ?? null;
    $sets = implode(', ', array_map(fn ($c) => "$c = excluded.$c", array_slice($cols, 1)));
    $pdo->prepare('INSERT INTO wellness (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ")
        ON CONFLICT(date) DO UPDATE SET $sets")->execute($vals);
    $res['wellness'] = ($res['wellness'] ?? 0) + 1;
}

/** Traite le corps brut d'un data callback Zepp — $pdo = base résolue par token/userId (aucun cfg()/session). */
function zepp_webhook_process(PDO $pdo, string $raw): array {
    $res = ['activities' => 0, 'wellness' => 0, 'files' => 0, 'skipped' => 0, 'errors' => []];
    $events = zepp_webhook_events($raw);
    foreach ($events as $ev) {
        /* ping-pull FIT : un événement qui porte une URL de fichier téléchargeable */
        $hasUrl = zepp_str($ev, ['callbackURL', 'fitUrl']) !== ''
            || (isset($ev['file']) && zepp_str((array)$ev['file'], ['url', 'callbackURL']) !== '');
        if ($hasUrl) {
            try { zepp_ingest_activity_file($pdo, $ev, $res); } catch (Throwable $e) { $res['errors'][] = $e->getMessage(); }
            continue;
        }
        /* sinon : push santé (sommeil, HRV, poids…) — les formes inconnues restent journalisées pour diagnostic */
        try { zepp_ingest_wellness($pdo, $ev, $res); } catch (Throwable $e) { $res['errors'][] = $e->getMessage(); }
    }
    zepp_cfg_set($pdo, 'zepp_webhook_last', json_encode(['when' => time(), 'res' => $res, 'raw' => substr($raw, 0, 2000)], JSON_UNESCAPED_UNICODE));
    return $res;
}
