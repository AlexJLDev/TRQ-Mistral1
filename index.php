<?php
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/coach_lib.php';     // module coach (liens athlète, snapshots, planification, commentaires)
bootstrap_errors();
$me = require_login();                       // redirige vers login.php si non connecté ; jeton CSRF exigé sur les POST
ob_start('csrf_inject_cb');                  // ajoute le jeton CSRF à tous les <form method="post">

$p = $_GET['p'] ?? 'dashboard';
$pdo = db();

/* ---------- Notifications in-app : génération throttlée (30 min) des alertes/objectifs/records/rappels ---------- */
if ($p !== 'avatar') {
    try { notif_generate(); } catch (Throwable $e) {}
    $notifUnread = notif_unread();
} else {
    $notifUnread = 0;
}
$nNotifs = ($p !== 'avatar') ? notif_latest(40) : [];

/* ---------- Photo de profil servie depuis auth.sqlite ---------- */
if ($p === 'avatar') {
    $st = auth_db()->prepare('SELECT avatar, avatar_mime FROM users WHERE id=?');
    $st->execute([current_uid()]);
    $row = $st->fetch();
    $blob = $row && $row['avatar'] !== null ? (is_resource($row['avatar']) ? stream_get_contents($row['avatar']) : (string)$row['avatar']) : null;
    if ($blob === null || $blob === '') { http_response_code(404); exit; }
    header('Content-Type: ' . ($row['avatar_mime'] ?: 'application/octet-stream'));
    header('Content-Length: ' . strlen($blob));
    header('Cache-Control: private, max-age=86400');
    echo $blob;
    exit;
}

/* ---------- Paramètres POST ---------- */
if ($p === 'settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    /* Photo de profil : mini-formulaire dédié (upload ou suppression) */
    if (array_key_exists('avatar_post', $_POST)) {
        try {
            if (array_key_exists('avatar_remove', $_POST)) {
                auth_db()->prepare('UPDATE users SET avatar=NULL, avatar_mime=NULL, avatar_ts=NULL WHERE id=?')->execute([current_uid()]);
            } else {
                [$blob, $mime] = avatar_process($_FILES['avatar_file'] ?? []);
                auth_db()->prepare('UPDATE users SET avatar=?, avatar_mime=?, avatar_ts=? WHERE id=?')->execute([$blob, $mime, time(), current_uid()]);
            }
            header('Location: ?p=settings&saved=1');
        } catch (RuntimeException $e) {
            header('Location: ?p=settings&err=' . urlencode($e->getMessage()));
        }
        exit;
    }
    /* Sélecteur de langue : mini-formulaire dédié (ne touche pas aux autres réglages) */
    if (array_key_exists('lang', $_POST) && !array_key_exists('api_key', $_POST)) {
        $lang = trim($_POST['lang']);
        if (array_key_exists($lang, trq_langs())) cfg_set('lang', $lang);
        header('Location: ?p=settings&saved=1');
        exit;
    }
    /* Module coach : mini-formulaires dédiés (rôle, invitation, liens) — auth multi-comptes uniquement */
    if (array_key_exists('coach_act', $_POST)) {
        if (coach_enabled()) {
            $meC = current_uid();
            $actC = (string)$_POST['coach_act'];
            try {
                if ($actC === 'role') {
                    $nr = coach_role_toggle($meC);
                    if ($nr === 'admin') $_SESSION['coach_flash_msg'] = ['ok' => false, 'msg' => 'Ton compte est administrateur : il dispose du rôle coach de fait, qui ne peut pas être retiré.'];
                }
                elseif ($actC === 'invite') $_SESSION['coach_flash'] = coach_invite_create($meC);
                elseif ($actC === 'invite_cancel') coach_invite_revoke($meC);
                elseif ($actC === 'accept') coach_accept($meC, (int)($_POST['link_id'] ?? 0));
                elseif ($actC === 'reject') coach_reject($meC, (int)($_POST['link_id'] ?? 0));
                elseif ($actC === 'revoke') coach_revoke($meC, (int)($_POST['coach_id'] ?? 0));
                elseif ($actC === 'join') $_SESSION['coach_flash_msg'] = coach_request_via_code($meC, (string)($_POST['code'] ?? ''));
            } catch (Throwable $e) {
                header('Location: ?p=settings&err=' . urlencode($e->getMessage()));
                exit;
            }
        }
        header('Location: ?p=settings&saved=1');
        exit;
    }
    $prevIcuKey = (string)cfg('api_key', '');
    foreach (['api_key', 'athlete_id', 'ftp', 'lthr', 'max_hr', 'rest_hr', 'base_hrv', 'weight', 'body_fat'] as $k) {
        cfg_set($k, trim($_POST[$k] ?? ''));
    }
    /* Date de première liaison intervals.icu (affichée « connecté depuis ») : première clé non vide enregistrée */
    $newIcuKey = trim((string)($_POST['api_key'] ?? ''));
    if ($newIcuKey !== '' && $newIcuKey !== $prevIcuKey && (string)cfg('icu_linked_at', '0') === '0') {
        cfg_set('icu_linked_at', (string)time());
    }
    /* Identifiants OAuth Garmin : réglages APPLICATION (partagés par tous les comptes, table app_cfg
       d'auth.sqlite) — champs présents uniquement dans le POST quand le bloc est affiché (administrateur) */
    if (!auth_enabled() || is_admin()) {
        if (array_key_exists('garmin_client_id', $_POST)) {
            gcfg_set('garmin_client_id', trim((string)$_POST['garmin_client_id']));
        }
        /* Secret : write-only — on ne l'écrase que si un nouveau (non vide) est saisi */
        if (array_key_exists('garmin_client_secret', $_POST) && trim((string)$_POST['garmin_client_secret']) !== '') {
            gcfg_set('garmin_client_secret', trim((string)$_POST['garmin_client_secret']));
        }
        /* Identifiants OAuth Zepp / Amazfit (Zepp Open Platform — devopen.zepp.com) : mêmes règles */
        if (array_key_exists('zepp_client_id', $_POST)) {
            gcfg_set('zepp_client_id', trim((string)$_POST['zepp_client_id']));
        }
        if (array_key_exists('zepp_client_secret', $_POST) && trim((string)$_POST['zepp_client_secret']) !== '') {
            gcfg_set('zepp_client_secret', trim((string)$_POST['zepp_client_secret']));
        }
    }
    /* SSL : champ présent uniquement dans le POST quand le bloc SSL est affiché (administrateur) */
    if (array_key_exists('ca_bundle', $_POST)) {
        cfg_set('ssl_verify', !empty($_POST['ssl_noverify']) ? '0' : '1');
        cfg_set('ca_bundle', trim($_POST['ca_bundle'] ?? ''));
    }
    if (preg_match('/^(\d+):(\d{2})$/', trim($_POST['run_thr_pace'] ?? ''), $m)) {
        cfg_set('run_thr_pace', (string)($m[1] * 60 + $m[2]));
    }
    /* Profil athlète : niveau + disciplines — calibrent les diagnostics, la forme du jour et les conseils */
    $lv = (string)($_POST['profile_level'] ?? '');
    if (in_array($lv, ['debutant', 'intermediaire', 'confirme', 'elite', 'pro'], true)) cfg_set('profile_level', $lv);
    $sp = array_values(array_intersect((array)($_POST['profile_sports'] ?? []), ['road', 'mtb', 'run', 'tri']));
    cfg_set('profile_sports', implode(',', $sp));
    header('Location: ?p=settings&saved=1');
    exit;
}

/* ---------- Post planification coach (le coach écrit dans le calendrier de l'athlète) ---------- */
if ($p === 'coach_athlete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (coach_enabled() && coach_is_coach()) {
        $cid = current_uid();
        $pid = (int)($_POST['athlete_id'] ?? 0);
        if ($pid > 0 && coach_is_active($cid, $pid)) {
            $act = (string)($_POST['coach_plan_act'] ?? '');
            try {
                if ($act === 'add') {
                    /* séance structurée : structure/profile copiés depuis la bibliothèque du coach (séances en % → portable entre athlètes) */
                    $woId = (int)($_POST['wo_id'] ?? 0); $structure = null; $profile = null; $mode = 'power';
                    if ($woId > 0) {
                        $rw = db()->prepare('SELECT mode, structure, profile FROM workouts WHERE id = ?');
                        $rw->execute([$woId]); $wo = $rw->fetch();
                        if ($wo) { $structure = (string)$wo['structure']; $profile = (string)$wo['profile']; $mode = ($wo['mode'] ?? '') === 'hr' ? 'hr' : 'power'; }
                        else $woId = 0;
                    }
                    $ok = coach_plan_add($cid, $pid, trim((string)($_POST['date'] ?? '')), (string)($_POST['sport'] ?? 'ride'),
                        trim((string)($_POST['title'] ?? '')) ?: t('Séance planifiée'),
                        (int)($_POST['duration_min'] ?? 0) * 60, (float)($_POST['distance_km'] ?? 0) * 1000,
                        isset($_POST['tss']) && trim((string)$_POST['tss']) !== '' ? (float)$_POST['tss'] : null,
                        trim((string)($_POST['notes'] ?? '')), $structure, $profile, $woId ?: null, $mode);
                    header('Location: ?p=coach_athlete&id=' . $pid . ($ok ? '&plan=1' : '&plan=0'));
                    exit;
                } elseif ($act === 'del') {
                    coach_plan_del($cid, $pid, (int)($_POST['plan_id'] ?? 0));
                    header('Location: ?p=coach_athlete&id=' . $pid . '&plan=1');
                    exit;
                }
            } catch (Throwable $e) {
                header('Location: ?p=coach_athlete&id=' . $pid . '&err=' . urlencode($e->getMessage()));
                exit;
            }
        }
    }
    header('Location: ?p=coach');
    exit;
}

/* ---------- Post commentaire coach sur une séance de l'athlète ---------- */
if (($p === 'coach_athlete' || $p === 'coach_activity') && $_SERVER['REQUEST_METHOD'] === 'POST'
    && array_key_exists('coach_cmt_act', $_POST)) {
    if (coach_enabled() && coach_is_coach()) {
        $cid = current_uid();
        $pid = (int)($_POST['athlete_id'] ?? 0);
        $actId = trim((string)($_POST['activity_id'] ?? ''));
        $back = $p === 'coach_athlete' ? '?p=coach_athlete&id=' . $pid : '?p=coach_activity&aid=' . $pid . '&id=' . urlencode($actId);
        try {
            coach_comment_add($cid, $pid, $actId, (string)($_POST['body'] ?? ''));
            header('Location: ' . $back . '&cmt=1');
            exit;
        } catch (Throwable $e) {
            header('Location: ' . $back . '&err=' . urlencode($e->getMessage()));
            exit;
        }
    }
    header('Location: ?p=coach');
    exit;
}

/* ---------- Post Wellness rapide ---------- */
if ($p === 'wellness' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = trim($_POST['date'] ?? date('Y-m-d'));
    $hrv = !empty($_POST['hrv']) ? (float)$_POST['hrv'] : null;
    $rhr = !empty($_POST['resting_hr']) ? (float)$_POST['resting_hr'] : null;
    $sleepH = !empty($_POST['sleep_h']) ? (float)$_POST['sleep_h'] : null;
    $sleepScore = !empty($_POST['sleep_score']) ? (float)$_POST['sleep_score'] : null;
    $weight = !empty($_POST['weight']) ? (float)$_POST['weight'] : null;
    $fatigue = !empty($_POST['fatigue']) ? (int)$_POST['fatigue'] : null;
    $stress = !empty($_POST['stress']) ? (int)$_POST['stress'] : null;
    $soreness = !empty($_POST['soreness']) ? (int)$_POST['soreness'] : null;
    $mood = !empty($_POST['mood']) ? (int)$_POST['mood'] : null;
    $comments = trim($_POST['comments'] ?? '');

    $sleepSec = $sleepH !== null ? (int)round($sleepH * 3600) : null;
    $readiness = compute_readiness_score($hrv, $rhr, $sleepSec, $sleepScore, $fatigue, $stress);

    $ins = $pdo->prepare('INSERT INTO wellness
        (date, hrv, resting_hr, sleep_sec, sleep_score, sleep_quality, weight, fatigue, soreness, stress, mood, readiness, comments, synced)
        VALUES (?,?,?,?,?,4,?,?,?,?,?,?,?,1)
        ON CONFLICT(date) DO UPDATE SET
            hrv=excluded.hrv, resting_hr=excluded.resting_hr, sleep_sec=excluded.sleep_sec,
            sleep_score=excluded.sleep_score, weight=excluded.weight, fatigue=excluded.fatigue,
            soreness=excluded.soreness, stress=excluded.stress, mood=excluded.mood,
            readiness=excluded.readiness, comments=excluded.comments');
    $ins->execute([$d, $hrv, $rhr, $sleepSec, $sleepScore, $weight, $fatigue, $soreness, $stress, $mood, $readiness, $comments]);
    header('Location: ?p=wellness&saved=1');
    exit;
}

/* ---------- Icônes SVG monochromes (remplacent les emojis, suivent la couleur du thème) ---------- */
function ico(string $name, string $cls = 'inline-block size-4 shrink-0 align-[-2px]'): string {
    static $P = [
        'help'        => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/>',
        'bolt'        => '<path d="M13 2 4.5 13.5H11l-1 8.5L18.5 10H12l1-8Z"/>',
        'check'       => '<path d="M20 6 9 17l-5-5"/>',
        'plus'        => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        'bike'        => '<circle cx="18.5" cy="17.5" r="3.5"/><circle cx="5.5" cy="17.5" r="3.5"/><circle cx="15" cy="5" r="1"/><path d="M12 17.5V14l-3-3 4-3 2 3h2"/>',
        'run'         => '<path d="M4 16v-2.38C4 11.5 2.97 10.5 3 8c.03-2.72 1.49-6 4.5-6C9.37 2 10 3.8 10 5.5c0 3.11-2 5.66-2 8.68V16a2 2 0 1 1-4 0Z"/><path d="M20 20v-2.38c0-2.12 1.03-3.12 1-5.62-.03-2.72-1.49-6-4.5-6C14.63 6 14 7.8 14 9.5c0 3.11 2 5.66 2 8.68V20a2 2 0 1 0 4 0Z"/><path d="M16 17h4"/><path d="M4 13h4"/>',
        'swim'        => '<path d="M2 6c.6.5 1.2 1 2.5 1C7 7 7 5 9.5 5c2.6 0 2.4 2 5 2 1.3 0 1.9-.5 2.5-1s1.2-1 2.5-1"/><path d="M2 12c.6.5 1.2 1 2.5 1 2.5 0 2.5-2 5-2 2.6 0 2.4 2 5 2 1.3 0 1.9-.5 2.5-1s1.2-1 2.5-1"/><path d="M2 18c.6.5 1.2 1 2.5 1 2.5 0 2.5-2 5-2 2.6 0 2.4 2 5 2 1.3 0 1.9-.5 2.5-1s1.2-1 2.5-1"/>',
        'tri'         => '<path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/>',
        'umbrella'    => '<path d="M22 12a10.06 10.06 0 0 0-20 0Z"/><path d="M12 12v8a2 2 0 0 0 4 0"/><path d="M12 2v1"/>',
        'cross'       => '<path d="M11 2a2 2 0 0 0-2 2v5H4a2 2 0 0 0-2 2v2a2 2 0 0 0 2 2h5v5a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2v-5h5a2 2 0 0 0 2-2v-2a2 2 0 0 0-2-2h-5V4a2 2 0 0 0-2-2h-2z"/>',
        'moon'        => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'plane'       => '<path d="M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z"/>',
        'thermometer' => '<path d="M14 4v10.54a4 4 0 1 1-4 0V4a2 2 0 0 1 4 0Z"/>',
        'flag'        => '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" x2="4" y1="22" y2="15"/>',
        'pen'         => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
        'folder'      => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
        'folder-open' => '<path d="m6 14 1.5-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.54 6a2 2 0 0 1-1.95 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/>',
        'trash'       => '<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>',
        'calendar'    => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
        'download'    => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
        'upload'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>',
        'watch'       => '<circle cx="12" cy="12" r="6"/><polyline points="12 10 12 12 13 13"/><path d="M16.13 7.66l-.81-4.05a2 2 0 0 0-2-1.61h-2.68a2 2 0 0 0-2 1.61l-.78 4.05"/><path d="M7.88 16.36l.8 4a2 2 0 0 0 2 1.61h2.72a2 2 0 0 0 2-1.61l.81-4"/>',
        'save'        => '<path d="M15.2 3a2 2 0 0 1 1.4.6l3.8 3.8a2 2 0 0 1 .6 1.4V19a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M17 21v-7a1 1 0 0 0-1-1H8a1 1 0 0 0-1 1v7"/><path d="M7 3v4a1 1 0 0 0 1 1h7"/>',
        'repeat'      => '<path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/>',
        'chat'        => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'gear'        => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        'grid'        => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
        'layers'      => '<path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/>',
        'key'         => '<path d="m15.5 7.5 2.3 2.3a1 1 0 0 0 1.4 0l2.1-2.1a1 1 0 0 0 0-1.4L19 4"/><path d="m21 2-9.6 9.6"/><circle cx="7.5" cy="15.5" r="5.5"/>',
        'lock'        => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'plug'        => '<path d="M12 22v-5"/><path d="M9 8V2"/><path d="M15 8V2"/><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8Z"/>',
        'book'        => '<path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1 0-5H20"/>',
        'ruler'       => '<path d="M21.3 15.3a2.4 2.4 0 0 1 0 3.4l-2.6 2.6a2.4 2.4 0 0 1-3.4 0L2.3 8.7a2.41 2.41 0 0 1 0-3.4l2.6-2.6a2.41 2.41 0 0 1 3.4 0Z"/><path d="m14.5 12.5 2-2"/><path d="m11.5 9.5 2-2"/><path d="m8.5 6.5 2-2"/><path d="m17.5 15.5 2-2"/>',
        'chart'       => '<path d="M3 3v18h18"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/>',
        'heart'       => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'pulse'       => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'bell'        => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'alert'       => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        'target'      => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/>',
        'battery'     => '<rect width="16" height="10" x="2" y="7" rx="2" ry="2"/><line x1="22" x2="22" y1="11" y2="13"/>',
        'mountain'    => '<path d="m8 3 4 8 5-5 5 15H2L8 3z"/>',
        'scale'       => '<path d="m16 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"/><path d="m2 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"/><path d="M7 21h10"/><path d="M12 3v18"/><path d="M3 7h2c2 0 5-1 7-2 2 1 5 2 7 2h2"/>',
        'gauge'       => '<path d="m12 14 4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0"/>',
        'refresh'     => '<path d="M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/>',
        'disc'        => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="2"/>',
        'trending-up' => '<polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/>',
        'expand'      => '<polyline points="15 3 21 3 21 9"/><polyline points="9 21 3 21 3 15"/><line x1="21" x2="14" y1="3" y2="10"/><line x1="3" x2="10" y1="21" y2="14"/>',
    ];
    $p = $P[$name] ?? '';
    if ($p === '') return '';
    return '<svg class="' . $cls . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

/* ---------- Notes du calendrier : types prédéfinis ---------- */
$NOTE_TYPES = [
    'off'     => [ico('umbrella'), 'Congé', 'bg-violet-500/15 text-violet-700 dark:text-violet-300 border-violet-500/30'],
    'injury'  => [ico('cross'), 'Blessure', 'bg-red-500/15 text-red-700 dark:text-red-300 border-red-500/30'],
    'rest'    => [ico('moon'), 'Repos', 'bg-sky-500/15 text-sky-700 dark:text-sky-300 border-sky-500/30'],
    'travel'  => [ico('plane'), 'Voyage', 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/30'],
    'sick'    => [ico('thermometer'), 'Maladie', 'bg-pink-500/15 text-pink-700 dark:text-pink-300 border-pink-500/30'],
    'race'    => [ico('flag'), 'Compétition', 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-500/30'],
    'custom'  => [ico('pen'), 'Personnalisée', 'bg-slate-500/15 text-slate-700 dark:text-slate-300 border-slate-500/30'],
];

/* ---------- Post Workout rapide ---------- */
if ($p === 'calendar' && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['note_save'])) {
    $s = (string)($_POST['note_start'] ?? '');
    $e = (string)($_POST['note_end'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) $s = date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $e) || $e < $s) $e = $s;
    $type = (string)($_POST['note_type'] ?? 'custom');
    if (!isset($NOTE_TYPES[$type])) $type = 'custom';
    $label = trim((string)($_POST['note_label'] ?? ''));
    $notes = trim((string)($_POST['note_text'] ?? ''));
    if (mb_strlen($label) > 60) $label = mb_substr($label, 0, 60);
    if (mb_strlen($notes) > 500) $notes = mb_substr($notes, 0, 500);
    if ($type === 'custom' && $label === '') {
        header('Location: ?p=calendar&note=0&m=' . substr($s, 0, 7));
        exit;
    }
    $ins = $pdo->prepare('INSERT INTO calendar_notes (start_date, end_date, type, label, notes, created_at) VALUES (?,?,?,?,?,?)');
    $ins->execute([$s, $e, $type, $label, $notes, time()]);
    header('Location: ?p=calendar&note=1&m=' . substr($s, 0, 7));
    exit;
}
if ($p === 'calendar' && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['note_del'])) {
    $nid = (int)($_POST['note_id'] ?? 0);
    $nm = (string)($_POST['note_m'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $nm)) $nm = date('Y-m');
    if ($nid > 0) $pdo->prepare('DELETE FROM calendar_notes WHERE id = ?')->execute([$nid]);
    header('Location: ?p=calendar&note=1&m=' . $nm);
    exit;
}

/* ---------- Courses / objectifs du calendrier ---------- */
$RACE_SPORTS = ['ride' => ico('bike'), 'run' => ico('run'), 'swim' => ico('swim'), 'triathlon' => ico('tri'), 'other' => ico('bolt')];
$RACE_PRIOS  = ['A' => 'bg-red-500/15 text-red-700 dark:text-red-300 border-red-500/30',
                'B' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-500/30',
                'C' => 'bg-muted text-muted-foreground border-border'];
if ($p === 'calendar' && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['race_save'])) {
    $rd = (string)($_POST['race_date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rd)) $rd = date('Y-m-d');
    $rname = trim((string)($_POST['race_name'] ?? ''));
    if ($rname === '') $rname = 'Course';
    if (mb_strlen($rname) > 80) $rname = mb_substr($rname, 0, 80);
    $rsport = (string)($_POST['race_sport'] ?? 'ride');
    if (!isset($RACE_SPORTS[$rsport])) $rsport = 'ride';
    $rprio = strtoupper(trim((string)($_POST['race_prio'] ?? 'B')));
    if (!isset($RACE_PRIOS[$rprio])) $rprio = 'B';
    $rdist = max(0.0, (float)($_POST['race_dist'] ?? 0));
    $rnotes = trim((string)($_POST['race_notes'] ?? ''));
    if (mb_strlen($rnotes) > 500) $rnotes = mb_substr($rnotes, 0, 500);
    $ins = $pdo->prepare('INSERT INTO races (date, name, sport, priority, distance, notes) VALUES (?,?,?,?,?,?)');
    $ins->execute([$rd, $rname, $rsport, $rprio, $rdist, $rnotes]);
    header('Location: ?p=calendar&race=1&m=' . substr($rd, 0, 7));
    exit;
}
if ($p === 'calendar' && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['race_del'])) {
    $rid = (int)($_POST['race_id'] ?? 0);
    $nm = (string)($_POST['race_m'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $nm)) $nm = date('Y-m');
    if ($rid > 0) $pdo->prepare('DELETE FROM races WHERE id = ?')->execute([$rid]);
    header('Location: ?p=calendar&race=1&m=' . $nm);
    exit;
}
if ($p === 'calendar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = trim($_POST['date'] ?? date('Y-m-d'));
    $sport = trim($_POST['sport'] ?? 'ride');
    $title = trim($_POST['title'] ?? 'Séance planifiée');
    $dur = (int)($_POST['duration_min'] ?? 60) * 60;
    $dist = (float)($_POST['distance_km'] ?? 0) * 1000;
    $tss = !empty($_POST['tss']) ? (float)$_POST['tss'] : 50.0;
    $notes = trim($_POST['notes'] ?? '');
    $isRace = !empty($_POST['is_race']) ? 1 : 0;

    $ins = $pdo->prepare('INSERT INTO planned_workouts (date, sport, title, duration, distance, tss, notes, is_race) VALUES (?,?,?,?,?,?,?,?)');
    $ins->execute([$d, $sport, $title, $dur, $dist, $tss, $notes, $isRace]);
    header("Location: ?p=calendar&saved=1&m=" . substr($d, 0, 7));
    exit;
}

if ($p === 'atp' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    /* Plan annuel (ATP, V2) : phases de périodisation avec cible de TSS hebdo.
       Formulaires standard POST + redirect (même pattern que le calendrier). */
    if (!empty($_POST['atp_generate'])) {
        /* Génération automatique : insère les phases suggérées par atp_suggestion()
           (cycle par course depuis TOUTES les courses à venir, TSS/sem déduits de la
           charge réelle). Les phases auto=1 d'une génération précédente sont REMPLACÉES
           — il suffit de re-cliquer après avoir ajouté une course ; les phases manuelles
           (auto=0) ne sont jamais touchées. */
        $atpYear = (int)($_POST['y'] ?? $_GET['y'] ?? date('Y'));
        if ($atpYear < 2000 || $atpYear > (int)date('Y') + 2) $atpYear = (int)date('Y');
        $sug = atp_suggestion($atpYear);
        if ($sug) {
            $pdo = db();
            $pdo->exec('DELETE FROM atp_phases WHERE auto = 1');
            $ins = $pdo->prepare('INSERT INTO atp_phases (name, start_date, end_date, weekly_tss, auto) VALUES (?,?,?,?,1)');
            foreach ($sug['blocks'] as $b) $ins->execute([$b['name'], $b['start'], $b['end'], $b['weekly_tss']]);
            header('Location: ?p=atp&y=' . $atpYear . '&generated=' . count($sug['blocks']));
        } else {
            header('Location: ?p=atp&y=' . $atpYear . '&nogen=1');
        }
        exit;
    }
    if (!empty($_POST['phase_del'])) {
        db()->prepare('DELETE FROM atp_phases WHERE id = ?')->execute([(int)$_POST['phase_del']]);
    } else {
        $phName = trim($_POST['name'] ?? '');
        $phS = trim($_POST['start_date'] ?? '');
        $phE = trim($_POST['end_date'] ?? '');
        $phW = (float)($_POST['weekly_tss'] ?? 0);
        if ($phName === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $phS) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $phE)) {
            header('Location: ?p=atp&err=1'); exit;
        }
        $phId = (int)($_POST['id'] ?? 0);
        if ($phId > 0) db()->prepare('UPDATE atp_phases SET name=?, start_date=?, end_date=?, weekly_tss=? WHERE id=?')->execute([$phName, $phS, $phE, $phW, $phId]);
        else db()->prepare('INSERT INTO atp_phases (name, start_date, end_date, weekly_tss) VALUES (?,?,?,?)')->execute([$phName, $phS, $phE, $phW]);
    }
    header('Location: ?p=atp&saved=1');
    exit;
}

/* ---------- Helpers d'affichage & Basecoat UI ---------- */
function stat_card(string $label, string $value, string $sub = '', string $iconSvg = ''): void {
    echo '<div class="card p-3 md:p-4 transition-all hover:border-foreground/30 min-w-0">';
    echo '<div class="flex items-center justify-between gap-1">';
    echo '<span class="text-[11px] md:text-xs font-medium text-muted-foreground uppercase tracking-wider truncate">' . h($label) . '</span>';
    if ($iconSvg) echo '<span class="text-muted-foreground/70 shrink-0">' . $iconSvg . '</span>';
    echo '</div>';
    echo '<div class="mt-1.5 md:mt-2 flex items-baseline gap-2">';
    echo '<span class="text-xl md:text-2xl font-bold tracking-tight tabular-nums">' . $value . '</span>';
    echo '</div>';
    if ($sub) echo '<div class="mt-1 text-[11px] md:text-xs text-muted-foreground">' . $sub . '</div>';
    echo '</div>';
}

function tss_badge(?float $tss, ?string $type = 'power'): string {
    if ($tss === null) return '–';
    $label = n($tss);
    $sub = match($type) {
        'rtss' => 'rTSS',
        'hrtss' => 'hrTSS',
        'load' => 'Load',
        default => 'TSS',
    };
    $variant = match($type) {
        'rtss' => 'data-variant="secondary"',
        'hrtss' => 'data-variant="outline"',
        default => '',
    };
    return '<span class="badge" ' . $variant . ' title="' . h($sub) . '">' . $label . ' <span class="text-[10px] opacity-75 font-normal ml-0.5">' . $sub . '</span></span>';
}

/* Badge de provenance d'une séance : Garmin (source directe), intervals.icu (tiers), Zepp.
   La source 'manual' = saisie sans montre, affichée à part (badge « Saisie manuelle »).
   En cas de doublon Garmin + intervals, la provenance directe (Garmin) est conservée : le
   badge reflète d'où viennent réellement les données, pas le dernier import. */
function activity_source_badge(array $a): string {
    $src = trim((string)($a['source'] ?? ''));
    if ($src === 'manual') return '';
    if ($src === '') {
        $sync = (int)($a['synced'] ?? 0);
        if ($sync === 1) return '';   /* 1 = séance de démonstration */
        $src = $sync === 2 ? 'garmin' : ($sync === 3 ? 'zepp' : (str_starts_with((string)($a['id'] ?? ''), 'g-') ? 'garmin' : 'icu'));
    }
    return match($src) {
        'garmin' => '<span class="badge bg-blue-500/15 text-blue-600 dark:text-blue-400 border border-blue-500/25 gap-1" title="Importée directement depuis Garmin Connect (push webhook + fichier FIT)">' . ico('watch') . ' Garmin</span>',
        'zepp'   => '<span class="badge bg-purple-500/15 text-purple-600 dark:text-purple-400 border border-purple-500/25 gap-1" title="Importée depuis Zepp">' . ico('pulse') . ' Zepp</span>',
        'icu'    => '<span class="badge bg-orange-500/15 text-orange-600 dark:text-orange-400 border border-orange-500/25 gap-1" title="Importée depuis intervals.icu (tiers : les données passent d\'abord par ICU)">' . ico('gauge') . ' intervals.icu</span>',
        default  => '',
    };
}

function sport_badge(string $sport, string $type = ''): string {
    return match($sport) {
        'ride' => '<span class="badge bg-sky-500/15 text-sky-600 dark:text-sky-400 border border-sky-500/25 gap-1">' . ico('bike') . ' ' . h($type ?: 'Vélo') . '</span>',
        'run' => '<span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/25 gap-1">' . ico('run') . ' ' . h($type ?: 'Course') . '</span>',
        'swim' => '<span class="badge bg-cyan-500/15 text-cyan-600 dark:text-cyan-400 border border-cyan-500/25 gap-1">' . ico('swim') . ' ' . h($type ?: 'Natation') . '</span>',
        default => '<span class="badge" data-variant="secondary">' . ico('bolt') . ' ' . h($type ?: 'Autre') . '</span>',
    };
}

function alert_sev(string $sev): array {
    [$box, $dot] = match($sev) {
        'bad' => ['border-red-500/30 bg-red-500/5', 'bg-red-500'],
        'warn' => ['border-amber-500/30 bg-amber-500/5', 'bg-amber-500'],
        default => ['border-sky-500/30 bg-sky-500/5', 'bg-sky-500'],
    };
    return ['box' => $box, 'dot' => '<span class="inline-block h-2 w-2 rounded-full ' . $dot . '"></span>'];
}

function render_goals_grid(array $gs): void {
    $gbar = function (float $cur, float $goal, string $color): string {
        $pct = $goal > 0 ? min(100, round($cur / $goal * 100)) : 0;
        return '<div class="h-1.5 w-full rounded-full bg-muted overflow-hidden"><div class="h-full rounded-full ' . $color . '" style="width:' . $pct . '%"></div></div>';
    };
    $gcol = ['ride' => 'bg-sky-500', 'run' => 'bg-emerald-500', 'other' => 'bg-purple-500'];
    foreach ($gs['sports'] as $sp => $s) {
        $ico = $sp === 'ride' ? ico('bike') : ($sp === 'run' ? ico('run') : ico('bolt'));
        echo '<div class="rounded-lg border p-3 space-y-1.5 min-w-0">';
        echo '<p class="text-sm font-medium">' . $ico . ' ' . h($s['label']) . '</p>';
        if ($s['goal_tss'] > 0) {
            echo '<p class="text-xs text-muted-foreground tabular-nums">TSS : <span class="font-medium text-foreground">' . n($s['tss']) . '</span> / ' . n($s['goal_tss']) . '</p>';
            echo $gbar($s['tss'], $s['goal_tss'], $gcol[$sp]);
        }
        if ($s['goal_time'] > 0) {
            echo '<p class="text-xs text-muted-foreground tabular-nums">Temps : <span class="font-medium text-foreground">' . fmt_dur($s['time']) . '</span> / ' . n($s['goal_time'] / 3600, 1) . ' h</p>';
            echo $gbar($s['time'], $s['goal_time'], $gcol[$sp]);
        }
        if ($s['goal_tss'] <= 0 && $s['goal_time'] <= 0) echo '<p class="text-xs text-muted-foreground">Pas d\'objectif pour ce sport</p>';
        echo '</div>';
    }
    echo '<div class="rounded-lg border p-3 space-y-1.5 bg-muted/30 min-w-0">';
    echo '<p class="text-sm font-medium">' . ico('chart') . ' Total</p>';
    echo '<p class="text-xs text-muted-foreground tabular-nums">TSS : <span class="font-medium text-foreground">' . n($gs['total_tss']) . '</span> / ' . n($gs['goal_tss']) . '</p>';
    echo $gbar($gs['total_tss'], $gs['goal_tss'], 'bg-emerald-500');
    echo '<p class="text-xs text-muted-foreground tabular-nums">Temps : <span class="font-medium text-foreground">' . fmt_dur($gs['total_time']) . '</span> / ' . n($gs['goal_time'] / 3600, 1) . ' h</p>';
    echo $gbar($gs['total_time'], $gs['goal_time'], 'bg-emerald-500');
    echo '</div>';
}

function readiness_badge(?float $score): string {
    if ($score === null) return '<span class="badge" data-variant="outline">' . t('Non renseigné') . '</span>';
    if ($score >= 80) return '<span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30">' . t('Optimal (') . round($score) . ')</span>';
    if ($score >= 65) return '<span class="badge bg-sky-500/15 text-sky-600 dark:text-sky-400 border border-sky-500/30">' . t('Bon (') . round($score) . ')</span>';
    if ($score >= 50) return '<span class="badge bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30">' . t('Modéré (') . round($score) . ')</span>';
    return '<span class="badge" data-variant="destructive">' . t('Récup. requise (') . round($score) . ')</span>';
}

function head(string $title, string $active): void {
    global $notifUnread, $nNotifs;             // badge notifs rendu côté serveur (sinon null dans cette fonction)
    if (!headers_sent()) header('Cache-Control: no-store, must-revalidate');   // page HTML jamais servie du cache (sinon vieilles versions après un déploiement)
    $nav = [
        'dashboard' => [t('Tableau de bord'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/></svg>'],
        'activities' => [t('Activités'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>'],
        'calendar' => [t('Calendrier'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect width="18" height="18" x="3" y="4" rx="2" ry="2"/><line x1="16" x2="16" y1="2" y2="6"/><line x1="8" x2="8" y1="2" y2="6"/><line x1="3" x2="21" y1="10" y2="10"/></svg>'],
        'atp' => [t('Plan annuel'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/></svg>'],
        'records' => [t('Records'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>'],
        'power' => [t('Courbes de puissance'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>'],
        'workouts' => [t('Entraînements'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 7h.01M3 12h.01M3 17h.01"/><path d="M8 7h13M8 12h13M8 17h13"/></svg>'],
        'admin' => [t('Administration'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>'],
        'diag' => [t('Diagnostic'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="4 17 10 11 4 5"/><line x1="12" x2="20" y1="19" y2="19"/></svg>'],
        'wellness' => [t('Wellness & Santé'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>'],
        'nutrition' => [t('Nutrition'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg>'],
        'progress' => [t('Progression'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>'],
        'zones' => [t('Zones'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg>'],
        'coach' => [t('Mes athlètes'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="15" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg>'],
        'settings' => [t('Paramètres'), '<svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>'],
    ];
    ?>
<!doctype html>
<html lang="<?= trq_lang() ?>" class="antialiased">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · TRQ</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0f3ab2">
<link rel="apple-touch-icon" href="assets/logo-192.png">
<?= brand_head_tags() ?>
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<script>
if (localStorage.theme === 'dark' || (!localStorage.theme && matchMedia('(prefers-color-scheme: dark)').matches)) {
    document.documentElement.classList.add('dark');
}
</script>
<!-- Assets 100 % locaux (assets/vendor) : aucune dépendance CDN, donc plus de page blanche si le réseau est lent ou bloqué -->
<script>
var bcStyle = localStorage.bcStyle || 'mira';
document.write('<link rel="stylesheet" href="assets/vendor/basecoat-' + bcStyle + '.cdn.min.css">');
</script>
<?= brand_css() ?>
<script>
window.__CSRF = document.querySelector('meta[name=csrf-token]').content;
(function () {                       // jeton CSRF sur tous les fetch() en POST + barre de chargement pendant les requêtes
  const f = window.fetch;
  let pending = 0;
  const bar = () => document.getElementById('topLoader');
  window.__trqTop = function (on) { const b = bar(); if (b) b.classList.toggle('trq-on', !!on); };
  window.fetch = function (u, o) {
    o = o || {};
    if (String(o.method || 'GET').toUpperCase() === 'POST') { const h = new Headers(o.headers || {}); h.set('X-CSRF-Token', window.__CSRF); o.headers = h; }
    pending++; window.__trqTop(true);
    return f.call(this, u, o).finally(() => { pending = Math.max(0, pending - 1); if (!pending) window.__trqTop(false); });
  };
})();
(function () {                       // barre de chargement sur navigations et formulaires
  const show = () => window.__trqTop && window.__trqTop(true);
  document.addEventListener('click', function (e) {
    const a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a || a.target || a.hasAttribute('download') || a.getAttribute('href').charAt(0) === '#'
        || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || a.protocol === 'javascript:') return;
    if (a.host && a.host !== location.host) return;
    show();
  }, true);
  document.addEventListener('submit', show, true);
  document.addEventListener('pjax:send', show);
  window.addEventListener('pageshow', function () { window.__trqTop && window.__trqTop(false); });
})();
</script>
<script src="assets/vendor/tailwind-browser.js"></script>
<style type="text/tailwindcss">
  @custom-variant dark (&:is(html.dark *));
  @theme inline {
    --color-background: var(--background);       --color-foreground: var(--foreground);
    --color-card: var(--card);                   --color-card-foreground: var(--card-foreground);
    --color-popover: var(--popover);             --color-popover-foreground: var(--popover-foreground);
    --color-primary: var(--primary);             --color-primary-foreground: var(--primary-foreground);
    --color-secondary: var(--secondary);         --color-secondary-foreground: var(--secondary-foreground);
    --color-muted: var(--muted);                 --color-muted-foreground: var(--muted-foreground);
    --color-accent: var(--accent);               --color-accent-foreground: var(--accent-foreground);
    --color-destructive: var(--destructive);     --color-border: var(--border);
    --color-input: var(--input);                 --color-ring: var(--ring);
  }
  @layer base { *, ::before, ::after { border-color: var(--border); } }
</style>
<script src="assets/vendor/basecoat-all.min.js" defer></script>
<link rel="stylesheet" href="assets/vendor/leaflet.css">
<script src="assets/vendor/leaflet.js"></script>
<script src="assets/vendor/chart.umd.js"></script>
<script>
// Filet de sécurité : toute erreur JavaScript s'affiche au lieu de laisser un écran vide
(function () {
  function jsShow(txt, bg) {
    var d = document.getElementById('jsErr') || document.body.appendChild(Object.assign(document.createElement('div'), {id: 'jsErr'}));
    d.style.cssText = 'position:fixed;right:12px;bottom:12px;max-width:min(32rem,90vw);z-index:99999;padding:10px 14px;border-radius:10px;background:' + (bg || '#7f1d1d') + ';color:#fff;font:12px/1.4 system-ui';
    d.textContent = txt;
  }
  function jsPage() { return location.pathname.split('/').pop() + location.search; }
  // capture=true : intercepte aussi les échecs de chargement (script/css/img), qui ne remontent pas en bubbling
  window.addEventListener('error', function (e) {
    var t = e.target;
    if (t && t !== window && t.tagName) {
      if (t.tagName === 'IMG' && /tile|osm|openstreetmap|opentopomap|cyclosm/i.test(t.src || '')) return; // tuiles de carte hors ligne : pas d'alerte
      var url = (t.src || t.href || '').split('/').pop() || '(sans url)';
      jsShow('Ressource introuvable : <' + t.tagName.toLowerCase() + '> ' + url + ' — page : ' + jsPage(), '#92400e');
      return;
    }
    var msg = e.message || 'Script error.';
    var loc = e.filename ? ' (' + e.filename.split('/').pop() + ':' + e.lineno + (e.colno ? ':' + e.colno : '') + ')' : '';
    if (msg === 'Script error.') loc += ' — origine masquée (extension navigateur ?)';
    jsShow('Erreur JavaScript : ' + msg + loc + ' — page : ' + jsPage());
  }, true);
  window.addEventListener('unhandledrejection', function (e) {
    var r = e.reason;
    jsShow('Erreur (promesse rejetée) : ' + ((r && (r.stack || r.message)) || String(r)).split('\n')[0] + ' — page : ' + jsPage(), '#92400e');
  });
})();
</script>
<script>
/* Style global des graphiques : moderne, sans grille de fond, courbes lissées, tooltips arrondis */
if (window.Chart) {
  Chart.defaults.scale.grid.display = false;
  Chart.defaults.scale.border.display = false;
  Chart.defaults.elements.line.tension = 0.35;
  Chart.defaults.elements.line.borderWidth = 2;
  Chart.defaults.elements.point.radius = 0;
  Chart.defaults.elements.point.hoverRadius = 4;
  Chart.defaults.plugins.tooltip.cornerRadius = 10;
  Chart.defaults.plugins.tooltip.padding = 10;
  Chart.defaults.plugins.tooltip.boxPadding = 4;
  Chart.defaults.plugins.tooltip.usePointStyle = true;
  Chart.defaults.plugins.tooltip.titleMarginBottom = 8;
}
</script>
<style>
/* Header 100% opaque (évite toute transparence gênante) */
.app-header {
  background-color: #ffffff !important;
  border-bottom: 1px solid #e4e4e7;
}
html.dark .app-header {
  background-color: #09090b !important;
  border-bottom: 1px solid #27272a;
}

/* Basecoat Dialog & Modal Perfection */
dialog.dialog {
  border: 1px solid var(--border);
  border-radius: calc(var(--radius) + 4px);
  background: var(--card);
  color: var(--card-foreground);
  padding: 1.5rem;
  box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4);
  margin: auto;
  max-width: 90vw;
  position: fixed;
  inset: 0;
  z-index: 50;
}
dialog.dialog::backdrop {
  background: rgba(0, 0, 0, 0.7);
  backdrop-filter: blur(6px);
}
dialog.dialog:not([open]) {
  display: none;
}
@keyframes lapflash { from { background: color-mix(in oklab, var(--primary) 25%, transparent); } to { background: transparent; } }
tr.lap-flash { animation: lapflash 1.6s ease-out; }
details.lap-details.lap-flash { animation: lapflash 1.6s ease-out; }
details.lap-details[open] .lap-chev { transform: rotate(180deg); }
.wo-flash { animation: lapflash 1.4s ease-out; }
.wo-step { scroll-margin-top: 6rem; }
/* Leaflet cohabite avec le preflight Tailwind (img { max-width:100% } casse les tuiles) */
.leaflet-container img { max-width: none !important; max-height: none !important; }
.leaflet-container { font: inherit; background: var(--muted); }
.leaflet-container a { color: inherit; }
.map-dark .leaflet-tile-pane { filter: invert(1) hue-rotate(180deg) brightness(.92) contrast(.88) saturate(.75); }
.dark .leaflet-bar a { background: var(--card); color: var(--foreground); border-color: var(--border); }
.dark .leaflet-bar a:hover { background: var(--accent); }
.dark .leaflet-control-attribution { background: color-mix(in oklab, var(--background) 75%, transparent); color: var(--muted-foreground); }
.table-container { border: 1px solid var(--border); border-radius: var(--radius); overflow-x: auto; }

/* Barre de chargement top (navigations + requêtes) */
#topLoader { position: fixed; top: 0; left: 0; right: 0; height: 2px; z-index: 99998; background: transparent; opacity: 0; pointer-events: none; transition: opacity .15s; }
#topLoader::before { content: ''; position: absolute; top: 0; bottom: 0; left: -40%; width: 40%; background: var(--primary); border-radius: 999px; animation: trqTopRun 1.1s ease-in-out infinite; }
#topLoader.trq-on { opacity: 1; }
@keyframes trqTopRun { 0% { left: -40%; } 100% { left: 100%; } }

/* Écran de démarrage (skeleton) — masque le flash de rendu tant que Tailwind JIT n'a pas fini */
#bootSkeleton { position: fixed; inset: 0; z-index: 99997; background: var(--background); overflow: hidden; transition: opacity .25s ease; }
#bootSkeleton.trq-done { opacity: 0; pointer-events: none; }
#bootSkeleton .skeleton { background: var(--muted); }
.trq-pulse { animation: trqPulse 1.6s ease-in-out infinite; }
@keyframes trqPulse { 0%, 100% { opacity: 1; } 50% { opacity: .55; } }

/* Splash d'ouverture — GIF TRQ (fond bleu marque), une seule fois par session (pas à la navigation) */
#bootSplash { position: fixed; inset: 0; z-index: 99999; background: #0f3ab2; display: flex; align-items: center; justify-content: center; transition: opacity .3s ease; }
#bootSplash.trq-done { opacity: 0; pointer-events: none; }
#bootSplash img { width: min(56vmin, 320px); height: auto; }
#bootSplash .trq-splash-fb { display: none; align-items: center; justify-content: center; width: 96px; height: 96px; border-radius: 24px; background: rgba(255, 255, 255, .14); color: #fff; font-size: 26px; font-weight: 800; letter-spacing: .02em; }

/* Navigation mobile : dock flottant en bas (la sidebar reste réservée au desktop) */
#mobileDock, #mobileSheet { display: none; }
@media (max-width: 767.98px) {
  #sidebar, #sidebarToggle { display: none !important; }
  main { padding-bottom: calc(5.5rem + env(safe-area-inset-bottom)); }
  #mobileDock {
    display: flex; align-items: center; gap: .25rem;
    position: fixed; left: 50%; transform: translateX(-50%);
    bottom: calc(.75rem + env(safe-area-inset-bottom));
    z-index: 40; padding: .4rem .55rem;
    background: var(--card); border: 1px solid var(--border); border-radius: 999px;
    box-shadow: 0 8px 30px rgba(0, 0, 0, .16);
  }
  .dock-btn {
    display: flex; align-items: center; justify-content: center;
    width: 2.6rem; height: 2.6rem; border-radius: 999px;
    color: var(--foreground); transition: background .15s; cursor: pointer;
  }
  .dock-btn:hover { background: var(--muted); }
  .dock-btn.is-active { background: var(--primary); color: var(--primary-foreground); }
  .dock-btn svg { width: 18px; height: 18px; }
  .dock-ava {
    width: 2rem; height: 2rem; border-radius: 999px;
    display: flex; align-items: center; justify-content: center;
    background: var(--primary); color: var(--primary-foreground);
    font-size: 11px; font-weight: 600;
  }
  .dock-ava img { width: 100%; height: 100%; border-radius: 999px; object-fit: cover; display: block; }
  #mobileSheet.trq-open { display: block; position: fixed; inset: 0; z-index: 60; }
  body.trq-sheet-open { overflow: hidden; }
  .trq-sheet-bg { position: absolute; inset: 0; background: rgba(0, 0, 0, .5); }
  .trq-sheet-panel {
    position: absolute; left: 0; right: 0; bottom: 0;
    max-height: 78vh; overflow-y: auto;
    background: var(--card); border: 1px solid var(--border); border-bottom: 0;
    border-radius: calc(var(--radius) + 8px) calc(var(--radius) + 8px) 0 0;
    padding: 1rem 1rem calc(1rem + env(safe-area-inset-bottom));
    box-shadow: 0 -8px 30px rgba(0, 0, 0, .2);
    animation: trqSheetUp .2s ease-out;
  }
  .trq-sheet-handle {
    width: 2.5rem; height: .25rem; border-radius: 999px; margin: 0 auto .75rem;
    background: color-mix(in oklab, var(--muted-foreground) 30%, transparent); cursor: pointer;
  }
  .trq-sheet-group { margin-bottom: .875rem; }
  .trq-sheet-group-label {
    font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em;
    color: var(--muted-foreground); margin: 0 0 .375rem .25rem;
  }
  .trq-sheet-item {
    display: flex; align-items: center; gap: .75rem;
    border-radius: calc(var(--radius) - 2px); padding: .625rem .75rem;
    font-size: .875rem; font-weight: 500; color: var(--foreground);
  }
  .trq-sheet-item:hover { background: var(--muted); }
  .trq-sheet-item[aria-current="page"] { background: var(--primary); color: var(--primary-foreground); }
  .trq-sheet-item svg { width: 16px; height: 16px; flex: none; }
  @keyframes trqSheetUp { from { transform: translateY(100%); } to { transform: translateY(0); } }
}
  /* ---------- Plein écran des graphes (analyse) : overlay fixe ; téléphone en portrait = « horizontal virtuel » (rotation CSS, l'utilisateur pivote l'appareil pour lire) ---------- */
  .trq-no-scroll { overflow: hidden !important; }
  .trq-fs-rot { position: fixed; inset: 0; z-index: 100; background: var(--background); overflow: auto; }
  .trq-fs-rot .card { margin: .75rem; box-shadow: none; }
  @media (orientation: portrait) {
    .trq-fs-rot { top: 0; left: 100vw; right: auto; bottom: auto; width: 100vh; height: 100vw; transform: rotate(90deg); transform-origin: top left; }
  }
</style>
</head>
<body>
<div id="bootSplash" aria-hidden="true">
  <img src="assets/trq_loader.gif" alt="" width="800" height="800" decoding="async" fetchpriority="high" onerror="this.remove();var fb=document.getElementById('bootSplashFb');if(fb)fb.style.display='flex';">
  <div id="bootSplashFb" class="trq-splash-fb">TRQ</div>
</div>
<div id="topLoader" aria-hidden="true"></div>
<div id="bootSkeleton" aria-hidden="true">
  <div class="mx-auto w-full max-w-6xl px-4 py-6 space-y-4">
    <div class="flex items-center gap-3">
      <div class="skeleton trq-pulse size-9 rounded-lg"></div>
      <div class="skeleton trq-pulse h-4 w-36 rounded"></div>
      <div class="skeleton trq-pulse h-4 w-20 rounded"></div>
    </div>
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <div class="skeleton trq-pulse h-24 rounded-lg"></div>
      <div class="skeleton trq-pulse h-24 rounded-lg"></div>
      <div class="skeleton trq-pulse h-24 rounded-lg"></div>
      <div class="skeleton trq-pulse h-24 rounded-lg"></div>
    </div>
    <div class="skeleton trq-pulse h-64 rounded-lg"></div>
    <div class="grid gap-3 sm:grid-cols-2">
      <div class="skeleton trq-pulse h-40 rounded-lg"></div>
      <div class="skeleton trq-pulse h-40 rounded-lg"></div>
    </div>
  </div>
</div>
<script>
(function () {
  const sk = document.getElementById('bootSkeleton');
  const sp = document.getElementById('bootSplash');
  let splash = false;
  try { splash = !sessionStorage.getItem('trq_splash'); if (splash) sessionStorage.setItem('trq_splash', '1'); } catch (e) { splash = false; }
  if (sp && !splash) sp.remove();                                                              /* navigation dans la même session : pas de splash */
  if (sk && splash) { sk.classList.add('trq-done'); setTimeout(() => sk.remove(), 350); }      /* à l'ouverture : le splash remplace le skeleton */
  let finished = false;
  const done = () => {
    if (finished) return; finished = true;
    if (sk) { sk.classList.add('trq-done'); setTimeout(() => sk.remove(), 350); }              /* skeleton : navigation ET ouverture */
    if (sp && splash) { sp.classList.add('trq-done'); setTimeout(() => sp.remove(), 400); }    /* splash : ouverture seulement */
  };
  if (splash) {
    const t0 = Date.now(), MIN = 900;                                                          /* l'animation du GIF se voit au minimum 0,9 s */
    window.addEventListener('load', () => setTimeout(done, Math.max(0, MIN - (Date.now() - t0))));
    setTimeout(done, 3500);                                                                    /* filet de sécurité si 'load' traîne */
  } else {
    window.addEventListener('load', done);
    setTimeout(done, 2500);                                                                    /* filet de sécurité si 'load' traîne */
  }
  window.addEventListener('pageshow', function (e) { if (e.persisted) done(); });
})();
</script>
<?php
$groups = [
    t('Analyse')     => ['dashboard', 'activities', 'calendar', 'atp'],
    t('Performance') => ['records', 'power', 'workouts', 'zones', 'progress'],
    t('Santé')       => ['wellness', 'nutrition'],
    t('Compte')      => array_merge(['settings'], (auth_enabled() && is_admin()) ? ['admin'] : [], (!auth_enabled() || is_admin()) ? ['diag'] : []),
];
if (coach_enabled() && coach_is_coach()) $groups[t('Pilotage')] = ['coach'];   // module coach : onglet réservé au rôle coach
?>
<aside id="sidebar" class="sidebar" data-side="left">
  <nav aria-label="Navigation principale">
    <header>
      <a href="?p=dashboard" class="flex items-center gap-3">
        <img src="assets/logo-192.png" alt="TRQ" class="size-8 rounded-lg">
        <span class="grid text-left leading-tight"><span class="font-semibold tracking-tight">TRQ</span><span class="text-xs text-muted-foreground">v0.3 · Training App</span></span>
      </a>
    </header>
    <section class="scrollbar-sm">
      <?php $gi = 0; foreach ($groups as $label => $keys): $gi++; ?>
      <div role="group" aria-labelledby="grp-<?= $gi ?>">
        <h3 id="grp-<?= $gi ?>"><?= h($label) ?></h3>
        <ul>
          <?php foreach ($keys as $k): [$l, $ico] = $nav[$k]; ?>
          <li><a href="?p=<?= $k ?>"<?= $active === $k ? ' aria-current="page"' : '' ?>><?= $ico ?><span><?= $l ?></span></a></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </section>
    <footer>
      <a href="https://trq-training-app.fr/trq-centre-aide.html" target="_blank" rel="noopener"
         class="mb-2 flex items-center gap-2 rounded-md px-2 py-1.5 text-xs text-muted-foreground transition hover:bg-muted hover:text-foreground"
         title="Centre d'aide TRQ">
        <?= ico('help', 'inline-block size-3.5 shrink-0') ?>
        <span>Centre d'aide</span>
      </a>
      <?php $cu = current_user(); $ini = mb_strtoupper(mb_substr(trim((string)($cu['name'] ?? '?')) ?: '?', 0, 1)); $av = avatar_info(); ?>
      <div class="flex items-center gap-2 px-2 py-1">
        <a href="?p=settings" class="flex min-w-0 flex-1 items-center gap-2 -m-1 rounded-md p-1 transition hover:bg-muted" title="Mes paramètres">
          <?php if ($av): ?><img class="size-8 shrink-0 rounded-full object-cover" alt="" src="?p=avatar&v=<?= (int)$av['ts'] ?>"><?php else: ?>
          <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground"><?= h($ini) ?></span><?php endif; ?>
          <div class="min-w-0 flex-1 leading-tight">
            <p class="truncate text-sm font-medium"><?= h($cu['name'] ?? '') ?></p>
            <p class="truncate text-[11px] text-muted-foreground">FTP <?= h(cfg('ftp', '–')) ?> W<?= cfg('weight') ? ' · ' . h(cfg('weight')) . ' kg' : '' ?></p>
          </div>
        </a>
        <?php if (auth_enabled()): ?>
          <form method="post" action="login.php?a=logout">
            <button type="submit" class="btn" data-variant="ghost" data-size="icon-sm" title="Se déconnecter" aria-label="Se déconnecter">
              <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </footer>
  </nav>
</aside>
<?php $GLOBALS['trq_nav'] = [$nav, $groups, $active]; $GLOBALS['trq_user'] = [$cu, $ini] ?? ['', '?']; ?>

<main>
  <header class="sticky top-0 z-20 flex h-14 items-center gap-2 border-b bg-background px-4">
    <button type="button" id="sidebarToggle" class="btn" data-variant="ghost" data-size="icon-sm" aria-label="Afficher ou masquer le menu" onclick="document.getElementById('sidebar').toggle()">
      <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M9 3v18"/></svg>
    </button>
    <span class="hidden text-sm text-muted-foreground sm:inline">TRQ</span>
    <span class="hidden text-sm text-muted-foreground sm:inline">/</span>
    <span class="truncate text-sm font-medium"><?= h($title) ?></span>
    <span class="flex-1"></span>
    <button class="btn gap-2" data-variant="outline" data-size="sm" id="syncBtn">
      <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
      <span class="hidden sm:inline">Synchroniser</span>
    </button>
    <div class="relative" id="notifWrap">
      <button class="btn relative" data-variant="ghost" data-size="icon-sm" id="notifBtn" aria-label="Notifications">
        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
        <span id="notifBadge" class="<?= $notifUnread > 0 ? '' : 'hidden' ?> absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white"><?= $notifUnread > 0 ? $notifUnread : '' ?></span>
      </button>
      <div id="notifPanel" class="hidden absolute right-0 top-full z-40 mt-2 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border bg-popover shadow-lg">
        <div class="flex items-center justify-between border-b px-3 py-2">
          <span class="text-sm font-semibold"><?= h(t('Notifications')) ?></span>
          <span class="flex items-center gap-2">
            <button type="button" id="pushToggle" class="text-xs text-muted-foreground hover:underline" title="Recevoir les notifications sur l’écran de verrouillage (PWA)"><?= ico('bell') ?> Push</button>
            <button type="button" id="notifReadAll" class="text-xs text-muted-foreground hover:underline"><?= h(t('Tout marquer lu')) ?></button>
          </span>
        </div>
        <div id="notifList" class="max-h-80 overflow-y-auto"></div>
      </div>
    </div>
    <button class="btn" data-variant="ghost" data-size="icon-sm" id="themeBtn" aria-label="Basculer thème">
      <svg class="w-4 h-4 dark:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
      <svg class="w-4 h-4 hidden dark:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2m-7.07-14.07 1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32 1.41-1.41"/></svg>
    </button>
  </header>

  <div id="syncBar" class="hidden border-b bg-muted/50">
    <div class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-6 py-2 text-xs">
      <div class="flex items-center gap-2">
        <span class="inline-block size-2 animate-ping rounded-full bg-primary"></span>
        <span id="syncMsg" class="font-medium">Synchronisation en cours…</span>
      </div>
      <span class="text-[11px] text-muted-foreground" id="syncCount"></span>
    </div>
  </div>

  <div class="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
<?php }

function foot(): void { ?>
  <?php global $NOTE_TYPES, $nNotifs, $notifUnread; // rendu dans foot() : les variables top-level ne sont pas en portée dans une fonction ?>
  </div>
</main>

<?php if (!empty($GLOBALS['trq_nav'])): [$trqNav, $trqGroups, $trqActive] = $GLOBALS['trq_nav']; [$trqCu, $trqIni] = $GLOBALS['trq_user'] ?? ['', '?']; ?>
<nav id="mobileDock" aria-label="Navigation mobile">
  <a href="?p=settings" class="dock-btn" title="Mes paramètres">
    <span class="dock-ava"><?php if (!empty($GLOBALS['trq_user'][0]) && avatar_info()): ?><img alt="" src="?p=avatar&v=<?= (int)avatar_info()['ts'] ?>"><?php else: ?><?= h($trqIni) ?><?php endif; ?></span>
  </a>
  <?php foreach (['dashboard', 'activities', 'calendar', 'progress'] as $trqK): [$trqL, $trqIco] = $trqNav[$trqK]; ?>
  <a href="?p=<?= $trqK ?>" class="dock-btn<?= $trqActive === $trqK ? ' is-active' : '' ?>" aria-label="<?= h($trqL) ?>"<?= $trqActive === $trqK ? ' aria-current="page"' : '' ?>><?= $trqIco ?></a>
  <?php endforeach; ?>
  <button type="button" class="dock-btn" aria-label="Toutes les pages" onclick="trqSheet(true)">
    <svg viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
  </button>
</nav>

<div id="mobileSheet" role="dialog" aria-modal="true" aria-label="Toutes les pages">
  <div class="trq-sheet-bg" onclick="trqSheet(false)"></div>
  <div class="trq-sheet-panel">
    <div class="trq-sheet-handle" onclick="trqSheet(false)"></div>
    <?php foreach ($trqGroups as $trqLabel => $trqKeys): ?>
    <div class="trq-sheet-group">
      <h3 class="trq-sheet-group-label"><?= h($trqLabel) ?></h3>
      <ul>
        <?php foreach ($trqKeys as $trqK): [$trqL, $trqIco] = $trqNav[$trqK]; ?>
        <li><a href="?p=<?= $trqK ?>" class="trq-sheet-item"<?= $trqActive === $trqK ? ' aria-current="page"' : '' ?>><?= $trqIco ?><span><?= $trqL ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <?php endforeach; ?>
    <div class="trq-sheet-group">
      <h3 class="trq-sheet-group-label">Aide</h3>
      <ul>
        <li><a href="https://trq-training-app.fr/trq-centre-aide.html" target="_blank" rel="noopener" class="trq-sheet-item"><?= ico('help') ?><span>Centre d'aide</span></a></li>
      </ul>
    </div>
    <?php if (auth_enabled()): ?>
    <form method="post" action="login.php?a=logout" class="mt-4 border-t pt-3">
      <button type="submit" class="btn w-full" data-variant="outline">Se déconnecter</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<script>
function trqSheet(open) {
  document.getElementById('mobileSheet').classList.toggle('trq-open', !!open);
  document.body.classList.toggle('trq-sheet-open', !!open);
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') trqSheet(false); });
</script>
<?php endif; ?>

<!-- Modales Universelles (Positionnées à la racine du document) -->

<!-- Modal Enregistrer Wellness -->
<dialog class="dialog" id="modal-wellness"
        onpointerdown="this.dataset.backdropPress = event.target === this"
        onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
  <div class="sm:max-w-md w-full">
    <header class="flex items-center justify-between pb-3 border-b mb-4">
      <div>
        <h3 class="text-base font-semibold">Enregistrer le Wellness du jour</h3>
        <p class="text-xs text-muted-foreground">Mesure matinale de santé & récupération</p>
      </div>
      <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
    </header>
    <section>
      <form method="post" action="?p=wellness" class="space-y-4">
        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium">Date</label>
            <input class="input text-sm" type="date" name="date" id="well-date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="field">
            <label class="text-xs font-medium">Poids (kg)</label>
            <input class="input text-sm" type="number" step="0.1" name="weight" placeholder="68.5" value="<?= cfg('weight') ?>">
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium">HRV rMSSD (ms)</label>
            <input class="input text-sm" type="number" step="0.1" name="hrv" placeholder="65">
          </div>
          <div class="field">
            <label class="text-xs font-medium">FC au repos (bpm)</label>
            <input class="input text-sm" type="number" name="resting_hr" placeholder="48">
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium">Sommeil (heures)</label>
            <input class="input text-sm" type="number" step="0.1" name="sleep_h" placeholder="7.5">
          </div>
          <div class="field">
            <label class="text-xs font-medium">Score Sommeil (0-100)</label>
            <input class="input text-sm" type="number" name="sleep_score" placeholder="85">
          </div>
        </div>

        <div class="grid grid-cols-3 gap-2">
          <div class="field">
            <label class="text-xs font-medium">Fatigue (1-5)</label>
            <select class="select text-xs" name="fatigue">
              <option value="1">1 (Frais)</option>
              <option value="2" selected>2 (Normal)</option>
              <option value="3">3 (Modérée)</option>
              <option value="4">4 (Élevée)</option>
              <option value="5">5 (Épuisé)</option>
            </select>
          </div>
          <div class="field">
            <label class="text-xs font-medium">Stress (1-5)</label>
            <select class="select text-xs" name="stress">
              <option value="1">1 (Zen)</option>
              <option value="2" selected>2 (Faible)</option>
              <option value="3">3 (Moyen)</option>
              <option value="4">4 (Élevé)</option>
            </select>
          </div>
          <div class="field">
            <label class="text-xs font-medium">Courbatures</label>
            <select class="select text-xs" name="soreness">
              <option value="1" selected>1 (Aucune)</option>
              <option value="2">2 (Légères)</option>
              <option value="3">3 (Moyennes)</option>
              <option value="4">4 (Fortes)</option>
            </select>
          </div>
        </div>

        <div class="field">
          <label class="text-xs font-medium">Sensations / Notes</label>
          <input class="input text-sm" type="text" name="comments" placeholder="Bonne nuit, jambes légères…">
        </div>

        <footer class="flex items-center justify-end gap-2 pt-2 border-t">
          <button class="btn" data-variant="outline" type="button" onclick="this.closest('dialog').close()">Annuler</button>
          <button class="btn" type="submit">Enregistrer</button>
        </footer>
      </form>
    </section>
  </div>
</dialog>

<!-- Modal Planifier séance / Ajouter Workout -->
<dialog class="dialog" id="modal-workout"
        onpointerdown="this.dataset.backdropPress = event.target === this"
        onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
  <div class="sm:max-w-md w-full">
    <header class="flex items-center justify-between pb-3 border-b mb-4">
      <div>
        <h3 class="text-base font-semibold">Planifier ou consigner une séance</h3>
        <p class="text-xs text-muted-foreground">Calendrier d'entraînement</p>
      </div>
      <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
    </header>
    <section>
      <form method="post" action="?p=calendar" class="space-y-4">
        <div class="field">
          <label class="text-xs font-medium">Titre de la séance</label>
          <input class="input text-sm" type="text" name="title" placeholder="Ex: Intervalles VO2max 5x4min" required>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium">Date</label>
            <input class="input text-sm" type="date" name="date" id="plan-date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="field">
            <label class="text-xs font-medium">Discipline</label>
            <select class="select text-sm" name="sport">
              <option value="ride">Vélo</option>
              <option value="run">Course à pied</option>
              <option value="swim">Natation</option>
              <option value="other">Renforcement / Autre</option>
            </select>
          </div>
        </div>

        <div class="grid grid-cols-3 gap-3">
          <div class="field">
            <label class="text-xs font-medium">Durée (min)</label>
            <input class="input text-sm" type="number" name="duration_min" value="60" required>
          </div>
          <div class="field">
            <label class="text-xs font-medium">Distance (km)</label>
            <input class="input text-sm" type="number" step="0.1" name="distance_km" placeholder="30">
          </div>
          <div class="field">
            <label class="text-xs font-medium">TSS prévu</label>
            <input class="input text-sm" type="number" step="1" name="tss" value="60">
          </div>
        </div>

        <div class="field">
          <label class="text-xs font-medium">Description / Notes & Consignes</label>
          <textarea class="textarea text-sm" name="notes" rows="2" placeholder="Cibles de puissance, fractionné, RPE…"></textarea>
        </div>

        <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-border/60 bg-muted/40 px-3 py-2 text-sm">
          <input type="checkbox" name="is_race" value="1" class="size-4 accent-red-500">
          <span class="inline-flex items-center gap-1.5 font-medium"><?= ico('flag') ?> <?= t('C’est une course (compétition)') ?></span>
        </label>

        <footer class="flex items-center justify-end gap-2 pt-2 border-t">
          <button class="btn" data-variant="outline" type="button" onclick="this.closest('dialog').close()">Annuler</button>
          <button class="btn" type="submit">Ajouter au calendrier</button>
        </footer>
      </form>
    </section>
  </div>
</dialog>

<!-- Modal Note calendrier -->
<dialog class="dialog" id="modal-note"
        onpointerdown="this.dataset.backdropPress = event.target === this"
        onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
  <div class="sm:max-w-md w-full">
    <header class="flex items-center justify-between pb-3 border-b mb-4">
      <div>
        <h3 class="text-base font-semibold"><?= t('Ajouter une note au calendrier') ?></h3>
        <p class="text-xs text-muted-foreground"><?= t('Congé, blessure, repos…') ?></p>
      </div>
      <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
    </header>
    <section>
      <form method="post" action="?p=calendar" class="space-y-4">
        <input type="hidden" name="note_save" value="1">
        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium"><?= t('Du') ?></label>
            <input class="input text-sm" type="date" name="note_start" id="note-start" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="field">
            <label class="text-xs font-medium"><?= t('Au') ?></label>
            <input class="input text-sm" type="date" name="note_end" id="note-end" value="<?= date('Y-m-d') ?>" required>
          </div>
        </div>
        <div class="field">
          <label class="text-xs font-medium"><?= t('Type') ?></label>
          <select class="select text-sm" name="note_type" onchange="document.getElementById('noteLabelWrap').classList.toggle('hidden', this.value !== 'custom')">
            <?php foreach ($NOTE_TYPES as $nKey => $nT): ?>
              <option value="<?= h($nKey) ?>"><?= $nT[0] ?> <?= h(t($nT[1])) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field hidden" id="noteLabelWrap">
          <label class="text-xs font-medium"><?= t('Libellé personnalisé') ?></label>
          <input class="input text-sm" type="text" name="note_label" maxlength="60" placeholder="<?= h(t('Ex : stage, vacances, examen…')) ?>">
        </div>
        <div class="field">
          <label class="text-xs font-medium"><?= t('Détail (facultatif)') ?></label>
          <textarea class="textarea text-sm" name="note_text" rows="2" maxlength="500" placeholder="<?= h(t('Précisions…')) ?>"></textarea>
        </div>
        <footer class="flex items-center justify-end gap-2 pt-2 border-t">
          <button class="btn" data-variant="outline" type="button" onclick="this.closest('dialog').close()"><?= t('Annuler') ?></button>
          <button class="btn" type="submit"><?= t('Ajouter au calendrier') ?></button>
        </footer>
      </form>
    </section>
  </div>
</dialog>

<dialog class="dialog" id="modal-race"
        onpointerdown="this.dataset.backdropPress = event.target === this"
        onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
  <div class="sm:max-w-md w-full">
    <header class="flex items-center justify-between pb-3 border-b mb-4">
      <div>
        <h3 class="text-base font-semibold"><?= t('Ajouter une course / un objectif') ?></h3>
        <p class="text-xs text-muted-foreground"><?= t('Compétition, objectif A-B-C, échéance…') ?></p>
      </div>
      <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
    </header>
    <section>
      <form method="post" action="?p=calendar" class="space-y-4">
        <input type="hidden" name="race_save" value="1">
        <div class="field">
          <label class="text-xs font-medium"><?= t('Nom de la course') ?></label>
          <input class="input text-sm" type="text" name="race_name" maxlength="80" placeholder="<?= h(t('Ex : Semi de Lyon, Gran Fondo…')) ?>" required>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium"><?= t('Date') ?></label>
            <input class="input text-sm" type="date" name="race_date" id="race-date" value="<?= date('Y-m-d') ?>" required>
          </div>
          <div class="field">
            <label class="text-xs font-medium"><?= t('Objectif') ?></label>
            <select class="select text-sm" name="race_prio">
              <option value="A"><?= t('A — objectif principal') ?></option>
              <option value="B" selected><?= t('B — important') ?></option>
              <option value="C"><?= t('C — préparation') ?></option>
            </select>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div class="field">
            <label class="text-xs font-medium"><?= t('Type de sport') ?></label>
            <select class="select text-sm" name="race_sport">
              <option value="ride"><?= t('Vélo') ?></option>
              <option value="run"><?= t('Course à pied') ?></option>
              <option value="swim"><?= t('Natation') ?></option>
              <option value="triathlon"><?= t('Triathlon') ?></option>
              <option value="other"><?= t('Autre') ?></option>
            </select>
          </div>
          <div class="field">
            <label class="text-xs font-medium"><?= t('Distance (km, facultatif)') ?></label>
            <input class="input text-sm" type="number" name="race_dist" min="0" step="0.1" placeholder="21.1">
          </div>
        </div>
        <div class="field">
          <label class="text-xs font-medium"><?= t('Détail (facultatif)') ?></label>
          <textarea class="textarea text-sm" name="race_notes" rows="2" maxlength="500" placeholder="<?= h(t('Objectif chrono, parc, remarques…')) ?>"></textarea>
        </div>
        <footer class="flex items-center justify-end gap-2 pt-2 border-t">
          <button class="btn" data-variant="outline" type="button" onclick="this.closest('dialog').close()"><?= t('Annuler') ?></button>
          <button class="btn" type="submit"><?= t('Ajouter au calendrier') ?></button>
        </footer>
      </form>
    </section>
  </div>
</dialog>

<script>
function openWorkoutModal(dateStr = '') {
    if (dateStr) {
        const inp = document.getElementById('plan-date');
        if (inp) inp.value = dateStr;
    }
    const d = document.getElementById('modal-workout');
    if (d) d.showModal();
}

function openNoteModal(dateStr = '') {
    const s = document.getElementById('note-start'), e = document.getElementById('note-end');
    if (dateStr && s) { s.value = dateStr; if (e) e.value = dateStr; }
    const d = document.getElementById('modal-note');
    if (d) d.showModal();
}

function openRaceModal(dateStr = '') {
    const inp = document.getElementById('race-date');
    if (dateStr && inp) inp.value = dateStr;
    const d = document.getElementById('modal-race');
    if (d) d.showModal();
}

function openWellnessModal(dateStr = '') {
    if (dateStr) {
        const inp = document.getElementById('well-date');
        if (inp) inp.value = dateStr;
    }
    const d = document.getElementById('modal-wellness');
    if (d) d.showModal();
}

var styleSel = document.getElementById('styleSel');
if (styleSel) {
    styleSel.value = localStorage.bcStyle || 'mira';
    styleSel.onchange = e => { localStorage.bcStyle = e.target.value; location.reload(); };
}
document.getElementById('themeBtn').onclick = () => {
    const isDark = document.documentElement.classList.toggle('dark');
    localStorage.theme = isDark ? 'dark' : 'light';
    location.reload();
};

/* ---------- Notifications in-app : cloche, panneau, badge, toasts ---------- */
var NOTIF0 = <?= json_encode($nNotifs, JSON_UNESCAPED_UNICODE) ?>;
var NOTIF_NS = {
    items: (NOTIF0) ? NOTIF0 : [],
    maxSeen: 0,
    lvlCol: {good: 'bg-emerald-500', info: 'bg-sky-500', warn: 'bg-amber-500', crit: 'bg-red-500'},
    fmtAgo(ts) {
        const en = document.documentElement.lang === 'en';
        let d = Math.max(0, Math.floor(Date.now() / 1000) - ts);
        if (d < 60) return en ? 'just now' : 'à l’instant';
        if (d < 3600) { const m = Math.floor(d / 60); return en ? m + ' min ago' : 'il y a ' + m + ' min'; }
        if (d < 86400) { const h = Math.floor(d / 3600); return en ? h + 'h ago' : 'il y a ' + h + ' h'; }
        const j = Math.floor(d / 86400); return en ? j + (j > 1 ? ' days ago' : ' day ago') : 'il y a ' + j + ' j';
    },
    render(list) {
        this.items = list;
        const box = document.getElementById('notifList');
        if (!box) return;
        if (!list.length) { box.innerHTML = '<p class="px-3 py-6 text-center text-xs text-muted-foreground">' + (document.documentElement.lang === 'en' ? 'No notifications' : 'Aucune notification') + '</p>'; }
        else {
            box.innerHTML = '';
            for (const n of list) {
                const col = this.lvlCol[n.level] || this.lvlCol.info;
                const el = document.createElement('button');
                el.type = 'button';
                el.className = 'block w-full border-b px-3 py-2.5 text-left last:border-b-0 hover:bg-muted/60 ' + (n.read_at ? 'opacity-55' : '');
                el.dataset.nid = n.id;
                el.innerHTML = '<span class="flex items-start gap-2">'
                    + '<span class="mt-1 inline-block size-2 shrink-0 rounded-full ' + col + '"></span>'
                    + '<span class="min-w-0 flex-1">'
                    + '<span class="flex items-baseline justify-between gap-2"><span class="truncate text-xs font-semibold">' + this.esc(n.title) + '</span>'
                    + '<span class="shrink-0 text-[10px] text-muted-foreground">' + this.fmtAgo(+n.ts) + '</span></span>'
                    + (n.body ? '<span class="mt-0.5 block text-[11px] leading-snug text-muted-foreground">' + this.esc(n.body) + '</span>' : '')
                    + '</span></span>';
                el.onclick = () => this.open(n);
                box.appendChild(el);
            }
        }
    },
    esc(s) { const d = document.createElement('span'); d.textContent = (s ?? '') + ''; return d.innerHTML; },
    badge(count) {
        const b = document.getElementById('notifBadge');
        if (!b) return;
        if (count > 0) { b.classList.remove('hidden'); b.textContent = count; }
        else b.classList.add('hidden');
    },
    async refresh(announce) {
        try {
            const j = await call('notif_list');
            this.badge(j.unread);
            const fresh = (j.items || []).filter(n => !n.read_at && n.id > this.maxSeen);
            this.render(j.items || []);
            const top = (j.items || [])[0];
            if (top) this.maxSeen = Math.max(this.maxSeen, top.id);
            if (announce) for (const n of fresh.slice(0, 3)) this.toast(n);
        } catch (e) {}
    },
    async open(n) {
        try { if (!n.read_at) { await call('notif_read', {id: n.id}); this.badge(this.badgeCount() - 1); } } catch (e) {}
        document.getElementById('notifPanel').classList.add('hidden');
        if (n.link) location.href = n.link;
        else this.refresh(false);
    },
    badgeCount() { const b = document.getElementById('notifBadge'); if (!b || b.classList.contains('hidden')) return 0; return +b.textContent || 0; },
    toast(n) {
        let host = document.getElementById('trqToasts');
        if (!host) {
            host = document.createElement('div');
            host.id = 'trqToasts';
            host.className = 'fixed bottom-4 right-4 z-50 flex w-72 flex-col gap-2';
            document.body.appendChild(host);
        }
        const col = this.lvlCol[n.level] || this.lvlCol.info;
        const t = document.createElement('div');
        t.className = 'rounded-lg border bg-popover px-3 py-2 shadow-lg';
        t.innerHTML = '<span class="flex items-start gap-2"><span class="mt-1 inline-block size-2 shrink-0 rounded-full ' + col + '"></span>'
            + '<span class="min-w-0 flex-1"><span class="block text-xs font-semibold">' + this.esc(n.title) + '</span>'
            + (n.body ? '<span class="mt-0.5 block text-[11px] leading-snug text-muted-foreground">' + this.esc(n.body) + '</span>' : '')
            + '</span></span>';
        t.onclick = () => { t.remove(); if (n.link) location.href = n.link; };
        host.appendChild(t);
        setTimeout(() => t.remove(), 6000);
    }
};
var notifBtn = document.getElementById('notifBtn');
var notifPanel = document.getElementById('notifPanel');
if (notifBtn && notifPanel) {
    notifBtn.onclick = (e) => { e.stopPropagation(); notifPanel.classList.toggle('hidden'); if (!notifPanel.classList.contains('hidden')) NOTIF_NS.refresh(false); };
    document.addEventListener('click', (e) => { if (!notifPanel.classList.contains('hidden') && !notifPanel.contains(e.target) && e.target !== notifBtn) notifPanel.classList.add('hidden'); });
}
var notifReadAll = document.getElementById('notifReadAll');
if (notifReadAll) notifReadAll.onclick = async (e) => { e.stopPropagation(); try { const j = await call('notif_read_all'); NOTIF_NS.badge(j.unread); NOTIF_NS.refresh(false); } catch (err) {} };
NOTIF_NS.badge(<?= (int)$notifUnread ?>);
NOTIF_NS.render(NOTIF0 || []);
{ const top = (NOTIF0 || [])[0]; if (top) NOTIF_NS.maxSeen = top.id; }
NOTIF_NS.refresh(false);                                   // recalcul immédiat du badge à l'ouverture
setInterval(() => NOTIF_NS.refresh(true), 60000);

/* ---------- Push Web (PWA) : abonnement, état, désabonnement ---------- */
var PUSH_NS = {
  b64ToU8(b64) {
    const pad = '='.repeat((4 - (b64.length % 4)) % 4);
    const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    const out = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  },
  supported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window; },
  standalone() { return (matchMedia('(display-mode: standalone)').matches || navigator.standalone === true); },
  async state() {
    const b = document.getElementById('pushToggle');
    if (!b) return;
    if (!this.supported()) { b.textContent = 'Push (non dispo)'; b.disabled = true; return; }
    try {
      const reg = await navigator.serviceWorker.getRegistration();
      const sub = reg && await reg.pushManager.getSubscription();
      b.textContent = sub ? 'Push activé' : 'Push';
    } catch (e) { b.textContent = 'Push'; }
  },
  async enable() {
    if (!this.supported()) { alert('Les notifications push ne sont pas prises en charge par ce navigateur.'); return; }
    const iOS = /iPhone|iPad|iPod/.test(navigator.userAgent);
    if (iOS && !this.standalone()) {
      alert('Sur iPhone/iPad, les notifications exigent que TRQ soit installé :\n1) bouton Partager → « Sur l\'écran d\'accueil »\n2) ouvrez TRQ depuis la nouvelle icône\n3) revenez ici et activez le push.');
      return;
    }
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') { alert(iOS ? 'Autorisation refusée — réactivez-la dans Réglages iOS → Notifications → TRQ.' : 'Autorisation de notification refusée.'); return; }
    const reg = await navigator.serviceWorker.register('sw.js');
    await navigator.serviceWorker.ready;
    try {
      const k = await call('push_key');
      let sub = await reg.pushManager.getSubscription();
      if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: this.b64ToU8(k.pub) });
      const j = sub.toJSON();
      await call('push_subscribe', { endpoint: j.endpoint, keys: JSON.stringify(j.keys || {}) });
    } catch (e) { alert('Abonnement push impossible : ' + e.message); }
    this.state();
  },
  async disable() {
    try {
      const reg = await navigator.serviceWorker.getRegistration();
      const sub = reg && await reg.pushManager.getSubscription();
      if (sub) { try { await call('push_unsubscribe', { endpoint: sub.endpoint }); } catch (e) {} await sub.unsubscribe(); }
    } catch (e) {}
    this.state();
  },
  async toggle() {
    const reg = await navigator.serviceWorker.getRegistration();
    const sub = reg && await reg.pushManager.getSubscription();
    if (sub) await this.disable(); else await this.enable();
  }
};
var pushToggle = document.getElementById('pushToggle');
if (pushToggle) pushToggle.addEventListener('click', (e) => { e.stopPropagation(); PUSH_NS.toggle(); });
PUSH_NS.state();
if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => { navigator.serviceWorker.register('sw.js').catch(() => {}); });
}

async function pushPlanned(id) {
  try { await call('plan_push', {id}); location.reload(); } catch (e) { alert(e.message); }
}
async function deletePlanned(id) {
  if (!confirm('Supprimer cette séance planifiée ?')) return;
  try { await call('plan_delete', {id}); location.reload(); } catch (e) { alert(e.message); }
}
async function call(action, extra = {}) {
  const r = await fetch('sync.php', {method: 'POST', body: new URLSearchParams({action, ...extra})});
  let txt = '';
  try { txt = await r.text(); } catch (e) {}
  let j;
  try { j = JSON.parse(txt); } catch (e) {
    const frag = txt.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200);
    throw new Error('Réponse invalide du serveur (HTTP ' + r.status + ')' + (frag ? ' : ' + frag : ' — réponse vide'));
  }
  if (j.login) { location.href = 'login.php'; throw new Error(j.error); }
  if (!j.ok) throw new Error(j.error);
  return j;
}

async function runSync(days = 365, recompute = false) {
    const bar = document.getElementById('syncBar');
    const msg = document.getElementById('syncMsg');
    const count = document.getElementById('syncCount');
    bar.classList.remove('hidden');

    try {
        let total, j;
        if (recompute) {
            msg.textContent = 'Réinitialisation des calculs locaux…';
            j = await call('recompute');
        } else {
            msg.textContent = 'Récupération des séances (intervals.icu)…';
            j = await call('list', {days});
            try { await call('sync_wellness', {days: 90}); } catch(e){}
        }
        total = j.remaining || 1;
        let stall = 0, last = total;
        while (j.remaining > 0) {
            msg.textContent = `Traitement des flux & analyse : ${total - j.remaining} / ${total}`;
            count.textContent = Math.round(((total - j.remaining) / total) * 100) + '%';
            await new Promise(r => setTimeout(r, 350));
            j = await call('process');
            stall = j.remaining < last ? 0 : stall + 1;
            last = j.remaining;
            if (stall >= 5) {
                let detail = '';
                try {
                    const s = await call('stuck');
                    if (s.stuck && s.stuck.length) detail = ' — séances concernées : ' + s.stuck.map(x => (x.name || x.id) + ' (' + x.d + ')').join(', ');
                } catch (e2) {}
                throw new Error('des séances résistent au traitement (rate-limit intervals.icu ou données manquantes)' + detail + ' — réessaie plus tard ou resynchronise la séance concernée depuis son détail');
            }
        }
        const tail = !recompute && j.created ? ` — ${j.created} nouvelle${j.created > 1 ? 's' : ''} séance${j.created > 1 ? 's' : ''}` : '';
        msg.textContent = 'Synchronisation terminée avec succès !' + tail;
        setTimeout(() => location.reload(), 600);
    } catch (e) {
        msg.textContent = 'Erreur : ' + e.message;
    }
}
document.getElementById('syncBtn').onclick = () => runSync(365);

// Configuration palette moderne Chart.js
var isDarkTheme = document.documentElement.classList.contains('dark');
Chart.defaults.color = isDarkTheme ? '#94a3b8' : '#64748b';
Chart.defaults.borderColor = isDarkTheme ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.06)';
Chart.defaults.font.family = 'ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
</script>
</body>
</html>
<?php }

function empty_state(): void { ?>
    <div class="card p-8 text-center max-w-xl mx-auto my-12 border-dashed">
      <div class="inline-flex items-center justify-center w-12 h-12 rounded-full bg-primary/10 text-primary mb-4 text-2xl">
        <?= ico('bolt', 'size-6') ?>
      </div>
      <h3 class="text-xl font-bold tracking-tight">Aucune activité enregistrée</h3>
      <p class="text-sm text-muted-foreground mt-2 mb-6">
        Vous pouvez synchroniser votre compte intervals.icu ou générer un jeu de données de démonstration complet pour tester immédiatement toutes les fonctionnalités (intervalles, métriques avancées, wellness, calendrier).
      </p>
      <div class="flex items-center justify-center gap-3 flex-wrap">
        <button class="btn" onclick="call('seed_demo').then(()=>location.reload())">
          Générer données de démo
        </button>
        <a href="?p=settings" class="btn" data-variant="outline">
          Configurer clé API
        </a>
      </div>
    </div>
<?php }

$ftp = (float)cfg('ftp', 250);
$weight = (float)cfg('weight', 0);
$count = (int)$pdo->query('SELECT COUNT(*) FROM activities')->fetchColumn();

/* ========================================================
   TABLEAU DE BORD (DASHBOARD)
   ======================================================== */
if ($p === 'dashboard') {
    head(t('Tableau de bord'), 'dashboard');
    if (!$count) { empty_state(); foot(); exit; }

    $sport = in_array($_GET['sport'] ?? '', ['ride', 'run'], true) ? $_GET['sport'] : null;
    $pm = pmc($sport);
    $cur = end($pm) ?: ['ctl' => 0, 'atl' => 0, 'tsb' => 0, 'tss' => 0];
    $keys = array_keys($pm);
    $prev = count($keys) >= 8 ? $pm[$keys[count($keys) - 8]] : $cur;
    $slice = array_slice($pm, -180, null, true);

    $since = date('Y-m-d', strtotime('-7 days'));
    $w7 = $pdo->prepare('SELECT SUM(duration) d, SUM(tss) t, SUM(distance) km FROM activities WHERE date>=?' . ($sport ? ' AND sport=?' : ''));
    $w7->execute($sport ? [$since, $sport] : [$since]);
    $w7 = $w7->fetch();

    $tsb = $cur['tsb'];
    $state = match(true) {
        $tsb > 25 => ['Désentraînement', 'data-variant="outline"'],
        $tsb > 5 => ['Frais (Pic de forme)', 'class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30"'],
        $tsb > -10 => ['Zone Neutre', 'data-variant="secondary"'],
        $tsb > -30 => ['Zone Optimale (Charge)', 'class="badge bg-sky-500/15 text-sky-600 dark:text-sky-400 border border-sky-500/30"'],
        default => ['Risque Surtension', 'data-variant="destructive"'],
    };

    $wk = $pdo->query("SELECT strftime('%Y-W%W', date) w, sport, SUM(tss) t FROM activities WHERE date >= date('now','-84 days') GROUP BY w, sport ORDER BY w")->fetchAll();
    $weeks = [];
    foreach ($wk as $r) {
        $weeks[$r['w']][$r['sport']] = round((float)$r['t']);
    }

    $zt = array_fill(0, 7, 0);
    foreach ($pdo->query("SELECT zones FROM activities WHERE sport='ride' AND zones IS NOT NULL AND date >= date('now','-42 days')") as $r) {
        foreach (json_decode($r['zones'], true) as $i => $s) $zt[$i] += $s;
    }

    $best = [];
    foreach ($pdo->query("SELECT mmp FROM activities WHERE sport='ride' AND mmp IS NOT NULL AND date >= date('now','-90 days')") as $r) {
        foreach (json_decode($r['mmp'], true) as $d => $v) $best[$d] = max($best[$d] ?? 0, (float)$v);
    }

    $todayWell = $pdo->query("SELECT * FROM wellness ORDER BY date DESC LIMIT 1")->fetch();
    $recentActs = $pdo->query("SELECT " . ACT_COLS . " FROM activities ORDER BY date DESC LIMIT 5")->fetchAll();
    ?>
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Tableau de bord de performance</h1>
        <p class="text-sm text-muted-foreground">Charge d'entraînement PMC, fatigue, fraîcheur et profil de performance</p>
      </div>
      <div class="flex items-center gap-1.5 bg-muted p-1 rounded-lg">
        <?php foreach ([null => 'Tous', 'ride' => 'Vélo', 'run' => 'Course'] as $k => $l): ?>
          <a href="?p=dashboard<?= $k ? "&sport=$k" : '' ?>" class="btn text-xs <?= $sport === $k ? 'bg-background shadow-xs font-semibold' : '' ?>" data-variant="ghost" data-size="sm">
            <?= $l ?>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  
    <!-- KPIs : 3 cartes métriques avec sparkline (Forme bleu app · Fatigue rouge rosé · Fraîcheur orange) -->

    <div class="grid grid-cols-3 gap-2 sm:gap-4">
      <?php
      $icoCtl = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/></svg>';
      $icoAtl = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>';
      $icoTsb = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.7 7.7a2.5 2.5 0 1 1 1.8 4.3H2V9.6a4.6 4.6 0 0 1 7-3.9l1.4.9a2.5 2.5 0 0 0 2-.4z"/><path d="M2 12h13.5a2.5 2.5 0 0 1 0 5H12"/></svg>';
      $chip = fn($svg, string $bg, string $fg) => '<span class="hidden sm:inline-flex items-center justify-center size-6 rounded-md shrink-0 ' . $bg . ' ' . $fg . '">' . $svg . '</span>';
      $dCtl = $cur['ctl'] - $prev['ctl']; $dAtl = $cur['atl'] - $prev['atl']; $dTsb = $tsb - $prev['tsb'];
      $tr = fn($d) => '<span class="inline-flex items-center gap-0.5 sm:gap-1 text-[9px] sm:text-[11px] font-semibold ' . ($d >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-500 dark:text-rose-400') . '">' . ($d >= 0 ? '▲ +' : '▼ −') . n(abs($d), 1) . '<span class="font-normal text-muted-foreground">7j</span></span>';
      $spark = fn(string $id) => '<div class="mt-1 h-6 sm:mt-2 sm:h-10 -mx-1"><canvas id="' . $id . '" aria-hidden="true"></canvas></div>';
      ?>
      <div class="card p-2.5 sm:p-4">
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-[9px] sm:text-[11px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap overflow-hidden text-ellipsis">Forme <span class="hidden sm:inline">(CTL)</span></p>
            <p class="mt-0.5 sm:mt-1 text-base sm:text-2xl font-bold tabular-nums text-[#0f3ab2] dark:text-[#6b8cf0]"><?= n($cur['ctl'], 1) ?></p>
            <p class="mt-0.5"><?= $tr($dCtl) ?></p>
          </div>
          <?= $chip($icoCtl, 'bg-[#0f3ab2]/10', 'text-[#0f3ab2] dark:text-[#6b8cf0]') ?>
        </div>
        <?= $spark('sparkCtl') ?>
      </div>
      <div class="card p-2.5 sm:p-4">
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-[9px] sm:text-[11px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap overflow-hidden text-ellipsis">Fatigue <span class="hidden sm:inline">(ATL)</span></p>
            <p class="mt-0.5 sm:mt-1 text-base sm:text-2xl font-bold tabular-nums text-rose-600 dark:text-rose-400"><?= n($cur['atl'], 1) ?></p>
            <p class="mt-0.5"><?= $tr($dAtl) ?></p>
          </div>
          <?= $chip($icoAtl, 'bg-rose-500/10', 'text-rose-600 dark:text-rose-400') ?>
        </div>
        <?= $spark('sparkAtl') ?>
      </div>
      <div class="card p-2.5 sm:p-4">
        <div class="flex items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="text-[9px] sm:text-[11px] font-semibold uppercase tracking-wider text-muted-foreground whitespace-nowrap overflow-hidden text-ellipsis">Fraîcheur <span class="hidden sm:inline">(TSB)</span></p>
            <p class="mt-0.5 sm:mt-1 text-base sm:text-2xl font-bold tabular-nums text-amber-600 dark:text-amber-400"><?= n($tsb, 1) ?></p>
            <p class="mt-0.5"><?= '<span ' . $state[1] . '>' . $state[0] . '</span>' ?></p>
          </div>
          <?= $chip($icoTsb, 'bg-amber-500/10', 'text-amber-600 dark:text-amber-400') ?>
        </div>
        <?= $spark('sparkTsb') ?>
      </div>
    </div>


    
    <?php $dashAlerts = progress_alerts(); ?>
    <div class="table-container">
<table class="table">
    
  <tbody>
    <tr>
      <td class="font-medium">7 derniers jours</td>
      <td><?php echo n($w7['t']) ?> TSS</td>
    </tr>
    <tr>
      <td class="font-medium">FTP réglé</td>
      <td><?php echo n($ftp) ?> W</td>
    </tr>
    <tr>
      <?php 
      if ($todayWell) {
         
        echo  '<td class="font-medium">Wellness & HRV</td>';
       echo  '<td>'.(!empty($todayWell['hrv']) ? round($todayWell['hrv']) . ' ms' : '–'). '<span style="margin-left:10px" >'.readiness_badge($todayWell['readiness'] ?? null).' </span></td>';

      } else {
         
       echo '<td class="font-medium">Wellness</td>';
     echo  '<td> - <button onclick="openWellnessModal()" class="underline text-xs">Enregistrer</button></span></td>';
        
      }
      ?>
    </tr>
    <?php foreach (($dashAlerts ?? []) as $al): $alSev = alert_sev((string)$al['sev']); ?>
    <tr>
      <td class="font-medium"><?= $alSev['dot'] ?> <?= h($al['title']) ?></td>
      <td class="text-muted-foreground"><?= h($al['msg']) ?> <a class="whitespace-nowrap font-medium text-primary hover:underline" href="?p=progress">Progression →</a></td>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table>
</div>

    <?php /* Hero « forme du jour » : score /100 (60 % TSB + 40 % readiness) dans une jauge
       circulaire SVG + message du matin. Insights automatiques juste en dessous.
       Tout est calculé à l'affichage depuis le PMC et le Wellness — rien à synchroniser. */
    if (!empty($pm)):
        $fs = fitness_score($cur ?: end($pm), $todayWell ?: null);
        $fsColor = ['emerald' => '#10b981', 'sky' => '#0ea5e9', 'amber' => '#f59e0b', 'red' => '#ef4444'][$fs['cls']] ?? '#0ea5e9';
        $fsCirc = round(2 * M_PI * 54, 1);
        $fsOff = round($fsCirc * (1 - $fs['score'] / 100), 1);
        $fsMsg = morning_message($fs, $todayWell ?: null, $pm);
        $fsInsights = auto_insights();
        $fsIcoTone = ['good' => 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400',
                      'warn' => 'bg-amber-500/15 text-amber-600 dark:text-amber-400',
                      'info' => 'bg-sky-500/15 text-sky-600 dark:text-sky-400'];
    ?>
    <div class="card p-4 sm:p-5">
      <div class="flex flex-col items-center gap-5 sm:flex-row">
        <div class="relative shrink-0" style="width:132px;height:132px">
          <svg viewBox="0 0 120 120" width="132" height="132" role="img" aria-label="Score de forme <?= $fs['score'] ?> sur 100">
            <circle cx="60" cy="60" r="54" fill="none" stroke="currentColor" class="text-muted" stroke-width="10"/>
            <circle cx="60" cy="60" r="54" fill="none" stroke="<?= $fsColor ?>" stroke-width="10" stroke-linecap="round"
                    stroke-dasharray="<?= $fsCirc ?>" stroke-dashoffset="<?= $fsOff ?>" transform="rotate(-90 60 60)"/>
          </svg>
          <div class="absolute inset-0 flex flex-col items-center justify-center">
            <span class="text-3xl font-bold tabular-nums leading-none"><?= $fs['score'] ?></span>
            <span class="mt-1 text-[10px] font-semibold uppercase tracking-wider" style="color:<?= $fsColor ?>"><?= h($fs['label']) ?></span>
          </div>
        </div>
        <div class="min-w-0 flex-1 text-center sm:text-left">
          <h3 class="flex items-center justify-center gap-2 text-base font-semibold sm:justify-start"><?= ico('gauge', 'inline-block size-4 text-muted-foreground') ?> Score de forme</h3>
          <p class="mt-1.5 text-sm leading-relaxed text-muted-foreground"><?= h($fsMsg) ?></p>
          <p class="mt-1 text-[11px] text-muted-foreground">
            <?= $fs['mix'] ? '60 % fraîcheur (TSB ' . n($fs['tsb'], 1) . ') · 40 % readiness' : 'Fraîcheur (TSB ' . n($fs['tsb'], 1) . ') seule — enregistre ton Wellness pour affiner le score' ?>
          </p>
          <?php /* Récit « Ta forme du jour » (form_narrative) intégré à la card — l'ancienne
             card séparée est supprimée : le score et sa lecture vont ensemble. */
          $fsForm = form_narrative($sport); if ($fsForm): ?>
          <div class="mt-2 border-t pt-2 text-left">
            <p class="text-sm leading-snug">
              <span class="mr-1.5 inline-block size-2 rounded-full align-middle" style="background:<?= ['#10b981', 'var(--primary)', '#f59e0b'][$fsForm['level']] ?? 'var(--primary)' ?>"></span>
              <span class="text-xs font-medium text-muted-foreground">Ta forme du jour<?= $sport ? ' — ' . ($sport === 'ride' ? 'vélo' : 'course') : '' ?> :</span>
              <?= h($fsForm['main']) ?>
            </p>
            <details class="mt-1">
              <summary class="cursor-pointer list-none text-[11px] font-medium text-muted-foreground hover:text-foreground">En savoir plus ▾</summary>
              <p class="mt-1.5 rounded-lg bg-muted/50 px-3 py-2 text-xs leading-relaxed text-muted-foreground"><?= h($fsForm['simple']) ?></p>
              <p class="mt-1 text-[10px] text-muted-foreground">Lecture automatique de tes indicateurs PMC (forme, fatigue, fraîcheur), de ta charge sur 7 jours et de ta récupération (HRV, sommeil) — indicatif, pas un diagnostic médical.</p>
            </details>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($fsInsights): ?>
    <div class="card">
      <header class="flex items-center gap-2 border-b p-4">
        <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-sky-500/15 text-sky-600 dark:text-sky-400"><?= ico('trending-up', 'size-4') ?></span>
        <div>
          <h3 class="text-base font-semibold leading-tight">Insights automatiques</h3>
          <p class="text-xs text-muted-foreground">Observations calculées sur ton historique (charge, fraîcheur, récup, pédalage)</p>
        </div>
      </header>
      <section class="space-y-2 p-4">
        <?php foreach ($fsInsights as $fi):
            $fiTone = $fsIcoTone[$fi['tone']] ?? $fsIcoTone['info'];
            $fiText = $fi['text'];
        ?>
        <div class="flex items-start gap-3 rounded-lg border p-3">
          <span class="flex size-7 shrink-0 items-center justify-center rounded-md <?= $fiTone ?>"><?= ico($fi['ico'], 'size-4') ?></span>
          <p class="text-sm leading-relaxed"><?= h($fiText) ?></p>
        </div>
        <?php endforeach; ?>
      </section>
    </div>
    <?php endif; ?>
    <?php endif; /* fin hero score de forme */ ?>

    <?php /* Séance du jour — séance(s) réalisée(s) ce jour ; si une séance structurée planifiée est appariée, son graphe est affiché comme au calendrier */
    $todayActs = [];
    try {
        $tq = $pdo->prepare('SELECT ' . ACT_COLS . ' FROM activities WHERE substr(date,1,10) = date(\'now\')' . ($sport ? ' AND sport=?' : '') . ' ORDER BY date, id');
        $tq->execute($sport ? [$sport] : []);
        $todayActs = $tq->fetchAll();
    } catch (Throwable $e) {}
    if ($todayActs):
    ?>
    <div class="card" id="todaySessionCard">
      <header class="p-4 border-b flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-3 min-w-0">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-emerald-500/15 text-lg"><?= ico('check', 'size-5') ?></span>
          <div class="min-w-0">
            <h3 class="text-base font-semibold leading-tight">Séance du jour</h3>
            <p class="text-xs text-muted-foreground"><?= count($todayActs) === 1 ? 'Séance réalisée aujourd\'hui' : count($todayActs) . ' séances réalisées aujourd\'hui' ?> · <?= h(date('d/m')) ?></p>
          </div>
        </div>
        <span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30">Réalisée</span>
      </header>
      <section class="p-4 space-y-3">
        <?php foreach ($todayActs as $ta):
            $tdPlan = null;
            try { $tdPlan = plan_pair_for_activity($ta); } catch (Throwable $e) {}
            $tdProf = ($tdPlan && !empty($tdPlan['profile'])) ? (json_decode((string)$tdPlan['profile'], true) ?: []) : [];
        ?>
        <div class="flex flex-col gap-3 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between">
          <div class="min-w-0">
            <h4 class="truncate text-sm font-semibold"><?= h(trim((string)($ta['name'] ?? '')) !== '' ? (string)$ta['name'] : 'Séance') ?></h4>
            <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
              <?= sport_badge((string)($ta['sport'] ?? ''), (string)($ta['type'] ?? '')) ?>
              <?php if (!empty($ta['duration'])): ?><span class="tabular-nums">⏱ <?= fmt_dur((int)$ta['duration']) ?></span><?php endif; ?>
              <?php if (!empty($ta['distance'])): ?><span class="tabular-nums"><?= ico('ruler') ?> <?= n((float)$ta['distance'] / 1000, 1) ?> km</span><?php endif; ?>
              <?php if ((float)($ta['tss'] ?? 0) > 0): ?><span class="tabular-nums font-medium text-foreground"><?= ico('bolt') ?> <?= n((float)$ta['tss']) ?> TSS</span><?php endif; ?>
            </div>
          </div>
          <div class="flex items-center gap-3 shrink-0">
            <?php if ($tdProf): ?><div class="hidden sm:block"><?= workout_mini_svg($tdProf, ($tdPlan['tss_type'] ?? '') === 'hrtss' ? 'hr' : 'power', 160, 26) ?></div><?php endif; ?>
            <a class="btn" data-variant="outline" data-size="sm" href="?p=activity&id=<?= urlencode((string)$ta['id']) ?>">Voir la séance</a>
          </div>
        </div>
        <?php endforeach; ?>
      </section>
    </div>
    <?php endif; ?>

  <!--  <div class="grid grid-cols-2 md:grid-cols-3 gap-4">
      <?php
      stat_card('7 derniers jours', n($w7['t']) . ' TSS', fmt_dur((int)$w7['d']) . ' · ' . n($w7['km'] / 1000) . ' km');
      stat_card('FTP réglé', n($ftp) . ' W', $weight ? n($ftp / $weight, 2) . ' W/kg' : 'Poids non défini');
      if ($todayWell) {
          stat_card('Wellness & HRV', (!empty($todayWell['hrv']) ? round($todayWell['hrv']) . ' ms' : '–'), readiness_badge($todayWell['readiness'] ?? null));
      } else {
          stat_card('Wellness', '–', '<button onclick="openWellnessModal()" class="underline text-xs">Enregistrer</button>');
      }
      ?>
    </div>-->

    <?php /* Mon prochain entraînement (style TrainingPeaks) — une séance déjà réalisée (rattachée à une sortie, lien manuel ou appariement du jour) est sautée */
    $nextPlan = null;
    try {
        $npCands = $pdo->query("SELECT * FROM planned_workouts WHERE completed=0 AND substr(date,1,10) >= date('now','-7 days') ORDER BY substr(date,1,10), id")->fetchAll();
        if ($npCands) {
            $npReserved = plan_reserved_ids();
            $npManual = [];
            foreach ($pdo->query("SELECT activity_id FROM planned_workouts WHERE activity_id IS NOT NULL AND activity_id <> ''")->fetchAll(PDO::FETCH_COLUMN) as $mid) {
                $ms = $pdo->prepare('SELECT ' . ACT_COLS . ' FROM activities WHERE id=?'); $ms->execute([$mid]); if ($mr = $ms->fetch()) $npManual[$mid] = $mr;
            }
            $npToday = date('Y-m-d');
            $npByDay = [];
            foreach ($npCands as $npc) $npByDay[substr((string)$npc['date'], 0, 10)][] = $npc;
            foreach ($npByDay as $nd => $nps) {
                $ns = $pdo->prepare('SELECT ' . ACT_COLS . ' FROM activities WHERE substr(date,1,10) = ?');
                $ns->execute([$nd]);
                $npPairs = plan_pair_day($nps, $ns->fetchAll(), $npManual, $npReserved);
                foreach ($nps as $npc) {
                    if (isset($npPairs[$npc['id']])) continue;                      /* déjà réalisée — appariée à une sortie */
                    if (substr((string)$npc['date'], 0, 10) < $npToday) continue;   /* passée non réalisée — ignorée */
                    $nextPlan = $npc;
                    break 2;
                }
            }
        }
    } catch (Throwable $e) {}
    if ($nextPlan):
        $npDay  = substr((string)$nextPlan['date'], 0, 10);
        $npDays = (int)floor((strtotime($npDay) - strtotime(date('Y-m-d'))) / 86400);
        $npWhen = $npDays <= 0 ? ucfirst(t('aujourd\'hui')) : ($npDays === 1 ? ucfirst(t('demain')) : sprintf(t('dans %d jours'), $npDays));
        $npStruct = $nextPlan['structure'] ? (json_decode((string)$nextPlan['structure'], true) ?: []) : [];
        $npText = '';
        if ($npStruct) {
            $npText = trim((string)($nextPlan['icu_text'] ?? ''));
            if ($npText === '') $npText = coach_plan_text((string)$nextPlan['structure'], ($nextPlan['tss_type'] ?? '') === 'hrtss' ? 'hr' : 'power');
        }
        /* profil visuel de la séance : aplatissement du JSON structure en segments (réps × steps développés) */
        $npSegs = [];
        $npTotal = 0;
        $npKindLbl = ['warmup' => 'Échauffement', 'work' => 'Effort', 'rest' => 'Récupération', 'cooldown' => 'Retour au calme', 'steady' => 'Palier'];
        $npUnit = ($nextPlan['tss_type'] ?? '') === 'hrtss' ? '% LTHR' : '% FTP';
        if ($npStruct) {
            $npFlat = null;
            $npFlat = function (array $blocks) use (&$npFlat, &$npSegs, &$npTotal): void {
                foreach ($blocks as $b) {
                    $b = (array)$b;
                    if (isset($b['steps']) && is_array($b['steps'])) {
                        for ($i = 0; $i < max(1, (int)($b['reps'] ?? 1)); $i++) $npFlat(array_map(fn($s) => (array)$s, $b['steps']));
                        continue;
                    }
                    $dur = max(1, (int)($b['dur'] ?? 60));
                    $lo = (float)($b['lo'] ?? 100);
                    $hi = (float)($b['hi'] ?? $lo);
                    /* rampe : subdivision en tranches interpolées → la pente se voit (escalier fin) */
                    if (!empty($b['ramp']) && abs($hi - $lo) > 0.5 && $dur >= 8) {
                        $nSlices = min(14, max(4, (int)round($dur / 30)));
                        for ($r = 0; $r < $nSlices; $r++) {
                            $lo2 = $lo + ($hi - $lo) * ($r / $nSlices);
                            $hi2 = $lo + ($hi - $lo) * (($r + 1) / $nSlices);
                            $npSegs[] = ['dur' => $dur / $nSlices, 'lo' => $lo2, 'hi' => $hi2, 'kind' => (string)($b['kind'] ?? 'work'), 'ramp' => true];
                        }
                        $npTotal += $dur;
                        continue;
                    }
                    $npSegs[] = ['dur' => $dur, 'lo' => min($lo, $hi), 'hi' => max($lo, $hi), 'kind' => (string)($b['kind'] ?? 'work')];
                    $npTotal += $dur;
                }
            };
            $npFlat($npStruct);
        }
        $npCol = fn(float $p): string => $p < 55 ? '#64748b' : ($p < 75 ? '#10b981' : ($p < 90 ? '#0ea5e9' : ($p < 105 ? '#f59e0b' : '#ef4444')));
    ?>
    <div class="card" id="nextPlanCard">
      <header class="p-4 border-b flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-3 min-w-0">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-sky-500/15 text-lg">⏭</span>
          <div class="min-w-0">
            <h3 class="truncate text-base font-semibold leading-tight"><?= $npStruct ? ico('grid') . ' ' : ico('pen') . ' ' ?><?= h((string)$nextPlan['title']) ?></h3>
            <p class="text-xs text-muted-foreground">Mon prochain entraînement · <?= $npWhen ?> · <?= h(date('d/m', strtotime($npDay))) ?></p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <?php if ($nextPlan['tss'] !== null && (float)$nextPlan['tss'] > 0): ?><span class="badge"><?= n((float)$nextPlan['tss']) ?> TSS</span><?php endif; ?>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=calendar">Voir au calendrier</a>
        </div>
      </header>
      <section class="p-4 space-y-3">
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm">
          <?= sport_badge((string)$nextPlan['sport']) ?>
          <?php if (!empty($nextPlan['duration'])): ?><span class="tabular-nums">⏱ <?= fmt_dur((int)$nextPlan['duration']) ?></span><?php endif; ?>
          <?php if (!empty($nextPlan['distance'])): ?><span class="tabular-nums"><?= ico('ruler') ?> <?= n((float)$nextPlan['distance'] / 1000) ?> km</span><?php endif; ?>
          <?php if ($npStruct): ?><span class="text-muted-foreground"><?= ($nextPlan['tss_type'] ?? '') === 'hrtss' ? 'cibles en % LTHR' : 'cibles en % FTP' ?></span><?php endif; ?>
        </div>
        <?php if ($npStruct && $npTotal > 0): ?>
        <div class="space-y-2">
          <div class="flex items-end gap-[2px] h-28 sm:h-36 w-full rounded-lg border bg-muted/30 p-2">
            <?php foreach ($npSegs as $s): $npC1 = $npCol($s['lo']); $npC2 = $npCol($s['hi']); ?>
            <div class="min-w-[3px] rounded-t-[3px]"
                 style="width:<?= round($s['dur'] / $npTotal * 100, 3) ?>%;height:<?= max(10, min(100, $s['hi'])) ?>%;background:linear-gradient(to top, <?= $npC1 ?>, <?= $npC2 ?>)"
                 title="<?= h(($npKindLbl[$s['kind']] ?? $s['kind']) . ' — ' . fmt_dur((int)$s['dur']) . ' @ ' . (!empty($s['ramp']) ? round($s['lo']) . '→' . round($s['hi']) : (abs($s['hi'] - $s['lo']) < 0.5 ? round($s['lo']) : round($s['lo']) . '–' . round($s['hi']))) . ' ' . $npUnit) ?>"></div>
            <?php endforeach; ?>
          </div>
          <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-muted-foreground">
            <span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:#64748b"></span>&lt; 55 <?= $npUnit ?> — récup.</span>
            <span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:#10b981"></span>55–75 — endurance</span>
            <span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:#0ea5e9"></span>75–90 — tempo</span>
            <span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:#f59e0b"></span>90–105 — seuil</span>
            <span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:#ef4444"></span>&gt; 105 — PMA</span>
          </div>
        </div>
        <details class="rounded-lg border p-3">
          <summary class="cursor-pointer text-sm font-medium"><?= ico('grid') ?> Séance structurée — <?= count($npStruct) ?> bloc(s) · détail des intervalles</summary>
          <pre class="mt-2 whitespace-pre-wrap text-xs leading-relaxed text-muted-foreground"><?= h($npText) ?></pre>
          <a class="btn mt-3" data-variant="outline" data-size="sm" href="?p=workouts&plan=<?= (int)$nextPlan['id'] ?>">Ouvrir dans le builder</a>
        </details>
        <?php endif; ?>
        <?php if (trim((string)($nextPlan['notes'] ?? '')) !== ''): ?>
        <p class="rounded-lg bg-muted/50 px-3 py-2 text-xs leading-relaxed text-muted-foreground"><?= ico('chat') ?> <?= h((string)$nextPlan['notes']) ?></p>
        <?php endif; ?>
      </section>
    </div>
    <?php endif; ?>

    <?php $gs = progress_goal_status(); ?>
    <?php if ($gs['goals_set']): ?>
    <div class="card" id="goalsCard">
      <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div>
          <h3 class="text-base font-semibold">Objectifs de la semaine</h3>
          <p class="text-xs text-muted-foreground">Réalisation depuis lundi — cibles modifiables dans <a class="hover:underline" href="?p=progress">Progression</a></p>
        </div>
        <span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30"><?= n($gs['total_tss']) ?> / <?= n($gs['goal_tss']) ?> TSS</span>
      </header>
      <section class="p-4 grid grid-cols-2 md:grid-cols-4 gap-3">
        <?php render_goals_grid($gs); ?>
      </section>
    </div>
    <?php endif; ?>


    

    <!-- PMC Chart -->
    <div class="card" id="pmcCard">
      <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div>
          <h3 class="text-base font-semibold">Évolution de la forme <span class="text-xs font-normal text-muted-foreground">· PMC Coggan</span></h3>
          <p class="text-xs text-muted-foreground">Forme <span class="text-[#0f3ab2] dark:text-[#6b8cf0] font-medium">CTL</span> (42 j), fatigue <span class="text-rose-600 dark:text-rose-400 font-medium">ATL</span> (7 j), charge quotidienne, et fraîcheur <span class="text-amber-600 dark:text-amber-400 font-medium">TSB</span> par zones de Coggan</p>
        </div>
        <div class="flex items-center gap-1 flex-wrap sm:flex-nowrap" id="pmcRange" role="group" aria-label="Période">
          <button type="button" class="btn" data-size="sm" data-variant="outline" data-days="90">3 mois</button>
          <button type="button" class="btn" data-size="sm" data-variant="outline" data-days="180">6 mois</button>
          <button type="button" class="btn" data-size="sm" data-variant="outline" data-days="365">1 an</button>
          <button type="button" class="btn" data-size="sm" data-variant="outline" data-days="0">Tout</button>
          <button type="button" class="btn" data-size="sm" data-variant="outline" onclick="runSync(4000)" title="<?= h(t('Synchroniser tout l\'historique intervals.icu (long la première fois)')) ?>"><?= h(t('Historique complet')) ?></button>
          <button type="button" class="px-2 py-0.5 rounded-md border hover:bg-muted font-semibold" title="Plein écran (tourner le téléphone pour lire)" onclick="trqFsToggle('pmcCard')"><?= ico('expand') ?></button>
        </div>
      </header>
      <section class="p-4">
        <div class="h-72 w-full"><canvas id="pmc"></canvas></div>
        <div class="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-muted-foreground" id="pmcLegend">
          <span class="inline-flex items-center gap-1.5"><span class="inline-block h-0.5 w-4 rounded" style="background:var(--pmc-ctl)"></span> CTL (forme)</span>
          <span class="inline-flex items-center gap-1.5"><span class="inline-block h-0.5 w-4 rounded" style="background:var(--pmc-atl)"></span> ATL (fatigue)</span>
          <span class="inline-flex items-center gap-1.5"><span class="inline-block h-2.5 w-4 rounded-sm" style="background:var(--pmc-bar)"></span> Charge</span>
        </div>
        <div class="mt-3 h-44 w-full border-t pt-3"><canvas id="tsb"></canvas></div>
      </section>
    </div>


    <div class="grid lg:grid-cols-2 gap-6">
      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">TSS hebdomadaire différencié</h3>
          <p class="text-xs text-muted-foreground">Répartition de la charge par sport (12 dernières semaines)</p>
        </header>
        <section class="p-4">
          <div class="h-64"><canvas id="weekly"></canvas></div>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Temps par zone de puissance (Vélo)</h3>
          <p class="text-xs text-muted-foreground">Distribution aérobie / anaérobie Coggan (42 derniers jours)</p>
        </header>
        <section class="p-4">
          <div class="h-64"><canvas id="zones"></canvas></div>
        </section>
      </div>
    </div>

    <div class="grid gap-6 items-start lg:grid-cols-5">
      <div class="card min-w-0 lg:col-span-2">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Profil de puissance (90j)</h3>
          <p class="text-xs text-muted-foreground">Records de puissance MMP par durée</p>
        </header>
        <section class="p-0">
          <div class="table-container border-0 rounded-none">
            <table class="table">
              <thead>
                <tr><th>Durée</th><th>Watts</th><th>W/kg</th></tr>
              </thead>
              <tbody>
                <?php foreach ([5 => 'Pmax 5s', 60 => '1 min', 300 => '5 min VO2', 1200 => '20 min', 3600 => '1 heure'] as $d => $lbl): ?>
                  <tr>
                    <td class="font-medium text-xs"><?= $lbl ?></td>
                    <td class="tabular-nums font-semibold"><?= isset($best[$d]) ? n($best[$d]) . ' W' : '–' ?></td>
                    <td class="tabular-nums text-muted-foreground"><?= isset($best[$d]) && $weight ? n($best[$d] / $weight, 2) : '–' ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
      <div class="min-w-0 space-y-6 lg:col-span-3">
    <?php /* Prochaines courses/objectifs — les 10 à venir, avec compte à rebours J-N sur la prochaine */
    $races = [];
    try { $races = $pdo->query("SELECT * FROM races WHERE date >= date('now') ORDER BY date ASC, priority ASC LIMIT 10")->fetchAll(); } catch (Throwable $e) {}
    if ($races):
        $rIco = fn($s) => ['ride' => ico('bike'), 'run' => ico('run'), 'swim' => ico('swim'), 'triathlon' => ico('tri'), 'other' => ico('bolt')][(string)$s] ?? ico('bolt');
        $rPrioCls = fn($p) => ['A' => 'bg-red-500/15 text-red-600 dark:text-red-400 border-red-500/30',
                               'B' => 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border-amber-500/30',
                               'C' => 'bg-muted text-muted-foreground border-border'][(string)$p] ?? 'bg-muted text-muted-foreground border-border';
        $rJ = fn(string $d): int => (int)floor((strtotime($d . ' 00:00:00') - strtotime(date('Y-m-d 00:00:00'))) / 86400);
        $rJLbl = fn(int $j) => $j <= 0 ? 'Aujourd’hui' : ($j === 1 ? 'Demain' : 'J-' . $j);
        $rJCls = fn(int $j) => $j <= 0 ? 'bg-red-500 text-white' : ($j <= 7 ? 'bg-amber-500/20 text-amber-700 dark:text-amber-300' : 'bg-muted text-muted-foreground');
        $rNext = $races[0]; $rNextJ = $rJ($rNext['date']);
    ?>

    <div class="card" id="racesCard">
      <header class="p-4 border-b flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-3 min-w-0">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-red-500/15 text-lg"><?= ico('flag', 'size-5') ?></span>
          <div class="min-w-0">
            <h3 class="text-base font-semibold leading-tight">Prochaines courses</h3>
            <p class="text-xs text-muted-foreground"><?= count($races) === 1 ? '1 course à venir' : count($races) . ' courses à venir' ?></p>
          </div>
        </div>
        <a class="btn" data-variant="outline" data-size="sm" href="?p=calendar">Voir le calendrier</a>
      </header>
      <section class="p-0">
        <div class="table-container border-0 rounded-none">
          <table class="table">
            <thead>
              <tr>
                <th></th>
                <th>Nom</th>
                <th>Date</th>
                <th>Objectif</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($races as $ri => $rr): $rj = $rJ($rr['date']); $isNext = $ri === 0; ?>
              <tr>
                <td class="font-medium"><?= $rj <= 1 ? ico('flag') : 'J' ?><?= $rj <= 1 ? '' : '-' . $rj ?></td>
                <td class="font-medium"><?= $rIco($rr['sport']) ?> <?= h((string)$rr['name']) ?></td>
                <td><?= h(date('d/m/Y', strtotime((string)$rr['date']))) ?><?= $isNext ? ' · ' . h($rJLbl($rj)) : '' ?></td>
                <td><span class="rounded-full border px-2 py-0.5 text-[11px] font-black <?= $rPrioCls($rr['priority']) ?>" title="<?= $rr['priority'] === 'A' ? 'Objectif principal' : ($rr['priority'] === 'B' ? 'Important' : 'Préparation') ?>"><?= h($rr['priority']) ?></span></td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </section>
    </div>
    <?php endif; ?>

      <div class="card">
        <header class="p-4 border-b flex items-center justify-between">
          <div>
            <h3 class="text-base font-semibold">Séances récentes</h3>
            <p class="text-xs text-muted-foreground">Dernières activités analysées</p>
          </div>
          <a href="?p=activities" class="text-xs text-primary font-medium hover:underline">Voir tout →</a>
        </header>
        <section class="p-0">
          <div class="table-container border-0 rounded-none">
            <table class="table">
              <thead>
                <tr><th>Date</th><th>Séance</th><th>Durée</th><th>TSS</th><th>NP / Allure</th></tr>
              </thead>
              <tbody>
                <?php foreach ($recentActs as $r): ?>
                  <tr>
                    <td class="text-xs whitespace-nowrap text-muted-foreground"><?= h(substr($r['date'], 0, 10)) ?></td>
                    <td>
                      <a href="?p=activity&id=<?= h($r['id']) ?>" class="font-medium hover:underline">
                        <?= h($r['name'] ?: $r['type']) ?>
                      </a>
                      <div class="mt-0.5"><?= sport_badge($r['sport'], $r['type']) ?></div>
                    </td>
                    <td class="text-xs tabular-nums"><?= fmt_dur((int)$r['duration']) ?></td>
                    <td><?= tss_badge($r['tss'] !== null ? (float)$r['tss'] : null, $r['tss_type'] ?? 'power') ?></td>
                    <td class="text-xs tabular-nums font-medium">
                      <?= $r['sport'] === 'run' ? pace($r['avg_speed'] ? (float)$r['avg_speed'] : null) . ' /km' : ($r['np'] ? n($r['np']) . ' W' : '–') ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
      </div>
    </div>

    <script>
    // ===== PMC Coggan : CTL / ATL / charge + panneau TSB à zones =====
    const PM_ALL = <?= json_encode($pm) ?>;
    const PM_KEYS = Object.keys(PM_ALL);
    (function () {
        const card = document.getElementById('pmcCard');
        if (!card) return;
        if (!PM_KEYS.length) { card.querySelector('section').innerHTML = '<p class="py-12 text-center text-sm text-muted-foreground">Pas encore de données de charge.</p>'; return; }
        const dark = document.documentElement.classList.contains('dark');
        /* Couleurs de la référence : forme (CTL) = bleu de l'app · fatigue (ATL) = rouge rosé · fraîcheur (TSB) = orange */
        const C = dark
            ? {ctl: '#6b8cf0', atl: '#fb7185', tsb: '#f59e0b', bar: 'rgba(61,98,224,.35)', grid: 'rgba(148,163,184,.13)', txt: '#7b8aa0'}
            : {ctl: '#0f3ab2', atl: '#e11d48', tsb: '#d97706', bar: 'rgba(15,58,178,.22)', grid: 'rgba(100,116,139,.20)', txt: '#64748b'};
        card.style.setProperty('--pmc-ctl', C.ctl); card.style.setProperty('--pmc-atl', C.atl); card.style.setProperty('--pmc-bar', C.bar);
        /* Sparklines des 3 cartes métriques (30 derniers jours, couleurs de référence) */
        if (PM_KEYS.length) {
            const SPARKS = [
                ['sparkCtl', 'ctl', C.ctl, dark ? 'rgba(61,98,224,.18)' : 'rgba(15,58,178,.12)'],
                ['sparkAtl', 'atl', C.atl, dark ? 'rgba(251,113,133,.18)' : 'rgba(225,29,72,.12)'],
                ['sparkTsb', 'tsb', C.tsb, dark ? 'rgba(245,158,11,.18)' : 'rgba(217,119,6,.12)'],
            ];
            for (const [id, key, col, fill] of SPARKS) {
                const cv = document.getElementById(id); if (!cv) continue;
                const data = PM_KEYS.slice(-30).map(k => PM_ALL[k][key]);
                new Chart(cv, {type: 'line', data: {labels: data.map((_, i) => i), datasets: [{data, borderColor: col, backgroundColor: fill, fill: true, borderWidth: 2, pointRadius: 0, tension: 0.35}]},
                    options: {responsive: true, maintainAspectRatio: false, animation: false,
                        plugins: {legend: {display: false}, tooltip: {enabled: false}},
                        scales: {x: {display: false}, y: {display: false}}}});
            }
        }
        const ZONES = [   // seuils TSB de Coggan
            {label: 'Transition', from: 25, to: Infinity, color: dark ? '#38bdf8' : '#0284c7'},
            {label: 'Frais', from: 5, to: 25, color: dark ? '#4ade80' : '#16a34a'},
            {label: 'Zone grise', from: -10, to: 5, color: dark ? '#94a3b8' : '#64748b'},
            {label: 'Optimal', from: -30, to: -10, color: dark ? '#f59e0b' : '#d97706'},
            {label: 'Risque élevé', from: -Infinity, to: -30, color: dark ? '#ef4444' : '#dc2626'},
        ];
        const zoneOf = v => ZONES.find(z => v >= z.from && v < z.to) || ZONES[2];
        const fmtDate = k => new Date(k + 'T12:00:00').toLocaleDateString('fr-FR', {weekday: 'short', day: 'numeric', month: 'long', year: 'numeric'});
        const AXIS_W = 44;
        let days = parseInt(localStorage.pmcRange ?? '365'); if (![0, 90, 180, 365].includes(days)) days = 365;
        let top = null, bot = null;

        const bandsPlugin = {   // bandes colorées des zones + libellés à droite
            id: 'tsbBands',
            beforeDatasetsDraw(chart) {
                const {ctx, chartArea: a, scales: {y}} = chart; ctx.save();
                ZONES.forEach(z => {
                    const y1 = y.getPixelForValue(Math.min(z.to, y.max)), y2 = y.getPixelForValue(Math.max(z.from, y.min));
                    if (!(y2 > y1)) return;
                    ctx.fillStyle = z.color + (dark ? '1f' : '1a'); ctx.fillRect(a.left, y1, a.right - a.left, y2 - y1);
                    ctx.font = '600 10px Geist, ui-sans-serif, system-ui, sans-serif'; ctx.textAlign = 'right'; ctx.textBaseline = 'middle';
                    ctx.lineJoin = 'round'; ctx.lineWidth = 3; ctx.strokeStyle = dark ? 'rgba(17,17,19,.9)' : 'rgba(255,255,255,.92)'; ctx.strokeText(z.label, a.right - 6, (y1 + y2) / 2);   // halo de lisibilité
                    ctx.fillStyle = z.color; ctx.fillText(z.label, a.right - 6, (y1 + y2) / 2);
                });
                ctx.restore();
            }
        };
        const crossPlugin = {   // repère vertical au survol (les deux panneaux)
            id: 'pmcCross',
            afterDatasetsDraw(chart) {
                const act = chart.tooltip && chart.tooltip.getActiveElements ? chart.tooltip.getActiveElements() : [];
                if (!act.length) return;
                const x = act[0].element.x, a = chart.chartArea, ctx = chart.ctx;
                ctx.save(); ctx.strokeStyle = dark ? 'rgba(226,232,240,.35)' : 'rgba(15,23,42,.30)'; ctx.setLineDash([3, 3]); ctx.beginPath(); ctx.moveTo(x, a.top); ctx.lineTo(x, a.bottom); ctx.stroke(); ctx.restore();
            }
        };
        const syncTo = (dst) => (evt, els) => {
            if (!dst) return;
            if (!els.length) { dst.setActiveElements([]); dst.tooltip.setActiveElements([], {x: 0, y: 0}); dst.update('none'); return; }
            const i = els[0].index, pt = dst.getDatasetMeta(dst === bot ? 0 : 1).data[i]; if (!pt) return;
            const act = [{datasetIndex: dst === bot ? 0 : 1, index: i}];
            dst.setActiveElements(act); dst.tooltip.setActiveElements(act, {x: pt.x, y: pt.y}); dst.update('none');
        };

        function build() {
            if (top) top.destroy(); if (bot) bot.destroy();
            const keys = days ? PM_KEYS.slice(-days) : PM_KEYS, n = keys.length;
            const monthStep = n <= 220 ? 1 : n <= 420 ? 2 : n <= 800 ? 3 : 6;
            const ticks = new Map(); let first = true;
            keys.forEach((k, i) => {
                const d = new Date(k + 'T12:00:00');
                if (d.getDate() === 1 && d.getMonth() % monthStep === 0) {
                    let t = d.toLocaleDateString('fr-FR', {month: 'short'}).toUpperCase();
                    if (first || d.getMonth() === 0) t += ' ' + d.getFullYear();
                    ticks.set(i, t); first = false;
                }
            });
            const tsb = keys.map(k => PM_ALL[k].tsb);
            const lo = Math.min(-40, Math.floor(Math.min(...tsb) - 5)), hi = Math.max(35, Math.ceil(Math.max(...tsb) + 5));
            const common = {
                maintainAspectRatio: false, animation: false, layout: {padding: {right: 6}},
                interaction: {mode: 'index', intersect: false},
            };
            const xAxis = show => ({grid: {display: false}, border: {display: false},
                ticks: {display: show, autoSkip: false, maxRotation: 0, color: C.txt, font: {size: 10, weight: '600'}, callback: (v, i) => ticks.get(i) || ''}});

            top = new Chart('pmc', {
                type: 'bar',
                data: {labels: keys, datasets: [
                    {type: 'line', label: 'CTL (forme)', data: keys.map(k => PM_ALL[k].ctl), borderColor: C.ctl, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 4, cubicInterpolationMode: 'monotone', order: 1},
                    {type: 'line', label: 'ATL (fatigue)', data: keys.map(k => PM_ALL[k].atl), borderColor: C.atl, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 4, cubicInterpolationMode: 'monotone', order: 2},
                    {type: 'bar', label: 'Charge (TSS)', data: keys.map(k => PM_ALL[k].tss), backgroundColor: C.bar, borderWidth: 0, borderRadius: 1, categoryPercentage: 0.7, barPercentage: 1, order: 3},
                ]},
                options: {...common,
                    onHover: (e, els) => syncTo(bot)(e, els),
                    scales: {
                        x: xAxis(true),
                        y: {min: 0, grid: {display: false}, border: {display: false}, ticks: {color: C.txt, font: {size: 10}, maxTicksLimit: 6}, afterFit: a => { a.width = AXIS_W; }},
                    },
                    plugins: {legend: {display: false}, tooltip: {callbacks: {
                        title: it => fmtDate(keys[it[0].dataIndex]),
                        label: c => ` ${c.dataset.label} : ${Math.round(c.parsed.y * 10) / 10}`,
                        footer: it => { const t = PM_ALL[keys[it[0].dataIndex]].tsb; return `TSB : ${t.toFixed(1)} · ${zoneOf(t).label}`; },
                    }}},
                },
                plugins: [crossPlugin],
            });
            bot = new Chart('tsb', {
                type: 'line',
                data: {labels: keys, datasets: [{label: 'TSB (fraîcheur)', data: tsb, borderWidth: 2.5, pointRadius: 0, pointHoverRadius: 4, cubicInterpolationMode: 'monotone',
                    borderColor: C.tsb, segment: {borderColor: ctx => zoneOf((ctx.p0.parsed.y + ctx.p1.parsed.y) / 2).color},
                    pointHoverBackgroundColor: ctx => zoneOf(tsb[ctx.dataIndex] ?? 0).color}]},
                options: {...common,
                    onHover: (e, els) => syncTo(top)(e, els),
                    scales: {
                        x: xAxis(false),
                        y: {min: lo, max: hi, grid: {display: false}, border: {display: false}, ticks: {display: false}, afterFit: a => { a.width = AXIS_W; }},
                    },
                    plugins: {legend: {display: false}, tooltip: {callbacks: {
                        title: it => fmtDate(keys[it[0].dataIndex]),
                        label: c => { const z = zoneOf(c.parsed.y); return ` TSB : ${c.parsed.y.toFixed(1)} · ${z.label}`; },
                    }}},
                },
                plugins: [bandsPlugin, crossPlugin],
            });
            document.querySelectorAll('#pmcRange button').forEach(b => { if (+b.dataset.days === days) b.removeAttribute('data-variant'); else b.dataset.variant = 'outline'; });
        }
        document.querySelectorAll('#pmcRange button').forEach(b => b.onclick = () => { days = +b.dataset.days; try { localStorage.pmcRange = days; } catch (e) {} build(); });
        build();
    })();

    const wk = <?= json_encode($weeks) ?>;
    const W = Object.keys(wk);
    new Chart('weekly', {
        type: 'bar',
        data: {
            labels: W,
            datasets: [
                { label: 'Vélo (TSS)', data: W.map(k => wk[k].ride || 0), backgroundColor: '#0284c7', borderRadius: 4 },
                { label: 'Course (rTSS)', data: W.map(k => wk[k].run || 0), backgroundColor: '#10b981', borderRadius: 4 },
                { label: 'Autre (hrTSS)', data: W.map(k => wk[k].other || 0), backgroundColor: '#8b5cf6', borderRadius: 4 }
            ]
        },
        options: {
            maintainAspectRatio: false,
            scales: { x: { stacked: true }, y: { stacked: true, title: { display: true, text: 'TSS total' } } }
        }
    });

    const zt = <?= json_encode($zt) ?>;
    new Chart('zones', {
        type: 'bar',
        data: {
            labels: ['Z1 Récup', 'Z2 Endurance', 'Z3 Tempo', 'Z4 Seuil', 'Z5 VO2max', 'Z6 Anaérobie', 'Z7 Neuromusc.'],
            datasets: [{
                data: zt.map(s => +(s / 3600).toFixed(1)),
                backgroundColor: ['#94a3b8', '#0ea5e9', '#10b981', '#f59e0b', '#f97316', '#f43f5e', '#a855f7'],
                borderRadius: 5
            }]
        },
        options: {
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { title: { display: true, text: 'Heures' } } }
        }
    });
    </script>
    <?php foot(); exit;
}

/* ========================================================
   ACTIVITÉS (ACTIVITIES LIST)
   ======================================================== */
if ($p === 'activities') {
    head(t('Activités'), 'activities');
    if (!$count) { empty_state(); foot(); exit; }

    $sport = in_array($_GET['sport'] ?? '', ['ride', 'run', 'swim', 'other'], true) ? $_GET['sport'] : null;
    $search = trim($_GET['q'] ?? '');
    $page = max(1, (int)($_GET['page'] ?? 1));
    $per = 30;

    $where = [];
    $params = [];
    if ($sport) {
        $where[] = 'sport = ?';
        $params[] = $sport;
    }
    if ($search) {
        $where[] = '(name LIKE ? OR type LIKE ?)';
        $params[] = "%$search%";
        $params[] = "%$search%";
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $st = $pdo->prepare("SELECT " . ACT_COLS . " FROM activities $whereSql ORDER BY date DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($params);
    $rows = $st->fetchAll();
    ?>
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Activités</h1>
        <p class="text-sm text-muted-foreground">Historique de vos entraînements et métriques clés</p>
      </div>
      <?php if (isset($_GET['deleted'])): ?><div class="alert"><h3>Séance supprimée.</h3></div><?php endif; ?>

      <div class="flex items-center gap-2 flex-wrap">
        <form method="get" class="flex items-center gap-2">
          <input type="hidden" name="p" value="activities">
          <?php if ($sport): ?><input type="hidden" name="sport" value="<?= h($sport) ?>"><?php endif; ?>
          <input class="input text-sm h-8" type="search" name="q" placeholder="Rechercher une séance…" value="<?= h($search) ?>">
        </form>

        <div class="flex items-center gap-1 bg-muted p-1 rounded-lg">
          <?php foreach ([null => 'Toutes', 'ride' => 'Vélo', 'run' => 'Course', 'swim' => 'Natation'] as $k => $l): ?>
            <a href="?p=activities<?= $k ? "&sport=$k" : '' ?>" class="btn text-xs <?= $sport === $k ? 'bg-background shadow-xs font-semibold' : '' ?>" data-variant="ghost" data-size="sm">
              <?= $l ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div class="card p-0">
      <div class="table-container border-0 rounded-none">
        <table class="table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Activité</th>
              <th>Durée</th>
              <th>Dist.</th>
              <th>D+</th>
              <th>NP / Vitesse</th>
              <th>IF</th>
              <th>Charge</th>
              <th>VI</th>
              <th>EF</th>
              <th>Découpl.</th>
              <th>kJ</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $r): ?>
              <tr>
                <td class="whitespace-nowrap text-xs text-muted-foreground"><?= h(substr($r['date'], 0, 10)) ?></td>
                <td>
                  <a href="?p=activity&id=<?= h($r['id']) ?>" class="font-medium hover:underline text-sm">
                    <?= h($r['name'] ?: $r['type']) ?>
                  </a>
                  <div class="mt-0.5"><?= sport_badge($r['sport'], $r['type']) ?></div>
                </td>
                <td class="tabular-nums text-xs"><?= fmt_dur((int)$r['duration']) ?></td>
                <td class="tabular-nums text-xs"><?= n($r['distance'] / 1000, 1) ?> km</td>
                <td class="tabular-nums text-xs"><?= n($r['elev']) ?> m</td>
                <td class="tabular-nums font-semibold text-xs">
                  <?= $r['sport'] === 'run' ? pace($r['avg_speed'] ? (float)$r['avg_speed'] : null) . ' /km' : ($r['np'] ? n($r['np']) . ' W' : '–') ?>
                </td>
                <td class="tabular-nums text-xs"><?= n($r['if_'], 2) ?></td>
                <td><?= tss_badge($r['tss'] !== null ? (float)$r['tss'] : null, $r['tss_type'] ?? 'power') ?></td>
                <td class="tabular-nums text-xs"><?= n($r['vi'], 2) ?></td>
                <td class="tabular-nums text-xs"><?= n($r['ef'], 2) ?></td>
                <td class="tabular-nums text-xs">
                  <?= $r['decoupling'] !== null ? (abs((float)$r['decoupling']) > 5 ? '<span class="text-amber-500 font-medium">' . n($r['decoupling'], 1) . ' %</span>' : n($r['decoupling'], 1) . ' %') : '–' ?>
                </td>
                <td class="tabular-nums text-xs"><?= n($r['kj']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="flex items-center justify-between">
      <div class="text-xs text-muted-foreground">Affichage page <?= $page ?></div>
      <div class="flex items-center gap-2">
        <?php if ($page > 1): ?>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=activities&page=<?= $page - 1 ?><?= $sport ? "&sport=$sport" : '' ?><?= $search ? "&q=" . urlencode($search) : '' ?>">← Précédent</a>
        <?php endif; ?>
        <?php if (count($rows) === $per): ?>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=activities&page=<?= $page + 1 ?><?= $sport ? "&sport=$sport" : '' ?><?= $search ? "&q=" . urlencode($search) : '' ?>">Suivant →</a>
        <?php endif; ?>
      </div>
    </div>
    <?php foot(); exit;
}

/* ========================================================
   DÉTAIL ACTIVITÉ & ANALYSE COMPLETE WKO5 / TRAININGPEAKS
   ======================================================== */
/* ---------- Post : adopter une FTP estimée depuis une séance ---------- */
if ($p === 'activity' && $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('ftp_adopt', $_POST)) {
    $v = (int)($_POST['ftp_val'] ?? 0);
    if ($v >= 50 && $v <= 1000) cfg_set('ftp', (string)$v);
    header('Location: ?p=activity&id=' . urlencode(trim((string)($_POST['act_id'] ?? ''))) . '&ftpadopt=1');
    exit;
}

/* Suppression d'une séance (bouton de la fiche activité — poubelle en haut à droite) */
if ($p === 'activity' && $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('act_delete', $_POST)) {
    $pdo->prepare('DELETE FROM activities WHERE id=?')->execute([trim((string)($_POST['act_id'] ?? ''))]);
    header('Location: ?p=activities&deleted=1');
    exit;
}

if ($p === 'activity') {
    $st = $pdo->prepare('SELECT * FROM activities WHERE id=?');
    $st->execute([$_GET['id'] ?? '']);
    $a = $st->fetch();

    head($a['name'] ?? 'Activité', 'activities');
    if (!$a) {
        echo '<div class="alert" data-variant="destructive"><h3>Activité introuvable</h3></div>';
        foot(); exit;
    }

    $FEEL_LB = ['top' => 'Au top', 'bien' => 'Bien', 'normal' => 'Normal', 'dur' => 'Dur', 'epuise' => 'Épuisé'];
    $actRpe = ($a['rpe'] ?? null) !== null && $a['rpe'] !== '' ? (int)$a['rpe'] : null;
    $actFeel = ($a['feel'] ?? null) ?: null;
    $askFeel = $actRpe === null || $actFeel === null;

    $S = $a['streams'] ? (json_decode(gzuncompress($a['streams']), true) ?: []) : [];
    $isRun = $a['sport'] === 'run';
    $wko = !empty($a['wko_metrics']) ? (json_decode($a['wko_metrics'], true) ?: []) : [];

    // Helper sécurisé pour éviter tout Undefined array key en PHP 8.1+
    $wval = function(string $k, string $unit = '', string $default = '–') use ($wko) {
        if (!isset($wko[$k]) || $wko[$k] === null || $wko[$k] === '') return $default;
        return $wko[$k] . ($unit ? " $unit" : '');
    };

    // Un seul pas d'échantillonnage pour toutes les séries (le temps du graphique = indice × pas)
    $nStream = stream_length($S);
    $step = max(1, (int)ceil($nStream / 800));
    $ds = function (array $x) use ($step): array {
        $x = clean($x);
        if ($step === 1) return $x;
        $o = [];
        for ($i = 0, $n = count($x); $i < $n; $i += $step) {
            $c = array_slice($x, $i, $step);
            $o[] = round(array_sum($c) / count($c), 1);
        }
        return $o;
    };
    $rawWatts = clean($S['watts'] ?? []);

    $smooth30 = [];
    if ($rawWatts) {
        $w30 = 0.0;
        for ($i = 0; $i < count($rawWatts); $i++) {
            $w30 += $rawWatts[$i];
            if ($i >= 30) $w30 -= $rawWatts[$i - 30];
            $smooth30[] = $i >= 29 ? round($w30 / 30, 1) : $rawWatts[$i];
        }
    }

    $powerSeries = $rawWatts ? $ds($rawWatts) : [];
    $power30Series = $smooth30 ? $ds($smooth30) : [];
    $hrSeries = !empty($S['heartrate']) ? $ds($S['heartrate']) : [];
    $cadSeries = !empty($S['cadence']) ? $ds($S['cadence']) : [];
    $spdSeries = !empty($S['velocity_smooth']) ? array_map(fn($v) => round($v * 3.6, 1), $ds($S['velocity_smooth'])) : [];
    $altSeries = !empty($S['altitude']) ? $ds($S['altitude']) : [];
    $gradeSeries = !empty($S['grade']) ? $ds($S['grade']) : [];
    $tempSeries  = !empty($S['temp']) ? $ds($S['temp']) : [];

    /* Vitesses (dérailleurs avant/arrière, depuis le fichier FIT Garmin — events Di2 31/32).
       Flux en pas-de-vis 1 Hz : 0 = pas encore de capteur ; downsample = dernière valeur du bucket
       (une moyenne brouillerait les paliers). Prolongé jusqu'à la fin de séance (le pignon reste engagé). */
    $frontGearAll = !empty($S['front_gear']) ? clean($S['front_gear']) : [];
    $rearGearAll  = !empty($S['rear_gear']) ? clean($S['rear_gear']) : [];
    $gearShifts = function (array $x): int {
        $c = 0; $prev = null;
        foreach ($x as $v) { if ($v <= 0) continue; if ($prev !== null && $v !== $prev) $c++; $prev = $v; }
        return $c;
    };
    $gearPrep = function (array $x) use ($step, $nStream): array {
        if (!$x) return [];
        while (count($x) < $nStream) $x[] = end($x);
        if ($step === 1) return $x;
        $o = [];
        for ($i = 0, $n = count($x); $i < $n; $i += $step) $o[] = $x[min($i + $step - 1, $n - 1)];
        return $o;
    };
    $frontGearSeries = $gearPrep($frontGearAll);
    $rearGearSeries  = $gearPrep($rearGearAll);
    $frontGearArr = array_values(array_filter($frontGearAll, fn($v) => $v > 0));
    $rearGearArr  = array_values(array_filter($rearGearAll, fn($v) => $v > 0));

    /* Couple (N·m) : flux intervals.icu « torque » si disponible, sinon calcul local
       couple = puissance / (2π × cadence/60) — exact pour un capteur de puissance pédalier */
    if (!empty($S['torque'])) {
        $torqueSeries = $ds(clean($S['torque']));
    } elseif ($rawWatts && !empty($S['cadence'])) {
        $cadRaw = clean($S['cadence']);
        $mTq = min(count($rawWatts), count($cadRaw));
        $tq = [];
        for ($i = 0; $i < $mTq; $i++) {
            $rpm = $cadRaw[$i];
            $tq[] = ($rpm > 0 && $rawWatts[$i] > 0) ? round($rawWatts[$i] * 60 / (2 * M_PI * $rpm), 2) : 0;
        }
        $torqueSeries = $tq ? $ds($tq) : [];
    } else {
        $torqueSeries = [];
    }

    $wb = null;
    $cpm = null;
    if ($rawWatts) {
        $mm = $pdo->query("SELECT mmp FROM activities WHERE sport='ride' AND mmp IS NOT NULL AND date >= date('now','-90 days')");
        $curve = [];
        foreach ($mm as $r) foreach (json_decode($r['mmp'], true) as $d => $v) $curve[$d] = max($curve[$d] ?? 0, (float)$v);
        if ($cpm = cp_model($curve)) {
            $wb = $ds(array_map('floatval', wbal_series($rawWatts, $cpm['cp'], $cpm['wp'])));
        }
    }

    $zones = $a['zones'] ? json_decode($a['zones'], true) : null;
    $hrZones = $a['hr_zones'] ? json_decode($a['hr_zones'], true) : null;
    $intervals = $a['intervals'] ? (json_decode($a['intervals'], true) ?: []) : [];
    [$laps, $lapSource] = laps_for_view($a, $S, (float)$ftp);
    // Diagnostic automatique (règles) : ne doit jamais empêcher l'affichage de la page
    try { $diag = activity_diagnostic($a, $S, $laps, $lapSource, (float)$ftp, (float)cfg('lthr', 0)); }
    catch (Throwable $e) { $diag = null; error_log('diagnostic: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()); }
    // Prévu vs réalisé : séance planifiée du jour (ou liée à la main) et pourcentage de respect
    $planPair = null; $planCmp = null; $planCand = [];
    try {
        $planPair = plan_pair_for_activity($a);
        if ($planPair) { $planCmp = pc_compare($planPair, $a, $S, (float)$ftp, (float)cfg('lthr', 0)); plan_cmp_store($planPair, $a, $planCmp); }
        else $planCand = plan_candidates($a);
    } catch (Throwable $e) { error_log('plan_compare: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()); }
    /* Plan prévu en overlay des graphiques (gris clair) : séries bas/haut de la séance structurée liée,
       converties en unités réelles (% FTP pour la puissance, % LTHR pour la FC) et alignées sur le pas des flux */
    $planPwrLo = []; $planPwrHi = []; $planHrLo = []; $planHrHi = [];
    try {
        if ($planPair && !empty($planPair['structure'])) {
            $pSegs = pc_expand(json_decode((string)$planPair['structure'], true) ?: []);
            $planSeriesFor = function (int $n, float $thr) use ($pSegs, $step): array {
                $lo = array_fill(0, $n, null); $hi = array_fill(0, $n, null);
                if ($thr <= 0 || !$pSegs || $n <= 0 || $step <= 0) return [$lo, $hi];
                $start = 0.0;
                foreach ($pSegs as $g) {
                    $d = (float)($g['dur'] ?? 0); if ($d <= 0) continue;
                    $gLo = (float)$g['lo']; $gHi = (float)$g['hi']; if ($gLo > $gHi) { $t2 = $gLo; $gLo = $gHi; $gHi = $t2; }
                    $i0 = max(0, (int)floor($start / $step));
                    $i1 = min($n - 1, (int)floor(($start + $d) / $step));
                    for ($i = $i0; $i <= $i1; $i++) {
                        $f = max(0.0, min(1.0, (($i + 0.5) * $step - $start) / $d));
                        if (!empty($g['ramp'])) { $lo[$i] = round(($gLo + ($gHi - $gLo) * $f) * $thr / 100, 1); $hi[$i] = $lo[$i]; }
                        else { $lo[$i] = round($gLo * $thr / 100, 1); $hi[$i] = round($gHi * $thr / 100, 1); }
                    }
                    $start += $d;
                    if ($start / $step > $n) break;
                }
                return [$lo, $hi];
            };
            if (pc_mode($planPair) === 'hr') {
                if ($hrSeries && (float)cfg('lthr', 0) > 0) [$planHrLo, $planHrHi] = $planSeriesFor(count($hrSeries), (float)cfg('lthr', 0));
            } elseif ($powerSeries && (float)$ftp > 0) {
                [$planPwrLo, $planPwrHi] = $planSeriesFor(count($powerSeries), (float)$ftp);
            }
        }
    } catch (Throwable $e) { $planPwrLo = $planPwrHi = $planHrLo = $planHrHi = []; }
    // Carte : trace déjà stockée, sinon récupération à la volée (une seule fois) via sync.php?action=fetch_gps
    $gpsPayload = !empty($S['latlng']) ? gps_payload($S) : null;
    $showMap = $gpsPayload !== null || (!empty($S) && empty($S['gps_checked']));
    $lapLabel = ['manual' => 'tours personnalisés', 'icu' => 'tours (appareil / intervals.icu)', 'auto' => 'intervalles détectés', 'split' => 'splits de 1 km'][$lapSource] ?? 'tours';
    $lapLabelN = count($laps) . ' ' . ($lapSource === 'manual' && count($laps) === 1 ? 'tour personnalisé' : $lapLabel);

    $seasonBestMmp = [];
    $sBestQuery = $pdo->prepare("SELECT mmp FROM activities WHERE sport = ? AND mmp IS NOT NULL AND date >= date('now','-90 days')");
    $sBestQuery->execute([$a['sport']]);
    foreach ($sBestQuery as $r) {
        foreach (json_decode($r['mmp'], true) ?: [] as $d => $v) {
            $seasonBestMmp[(int)$d] = max($seasonBestMmp[(int)$d] ?? 0, (float)$v);
        }
    }
    $workoutMmp = $a['mmp'] ? json_decode($a['mmp'], true) : [];

    /* FTP estimée par les meilleurs efforts de la séance : 100 % du meilleur 60 min, sinon 95 % du meilleur 20 min (classique) */
    $ftpEst = null; $ftpSrc = ''; $best20 = 0.0;
    if ($a['sport'] === 'ride' && $rawWatts) {
        $best20 = (float)($workoutMmp[1200] ?? 0);
        if ($best20 <= 0) $best20 = pr_best_mean($rawWatts, 1200);
        $best60 = (float)($workoutMmp[3600] ?? 0);
        if ($best60 <= 0) $best60 = pr_best_mean($rawWatts, 3600);
        if ($best60 > 0) { $ftpEst = round($best60); $ftpSrc = '60'; }
        elseif ($best20 > 0) { $ftpEst = round($best20 * 0.95); $ftpSrc = '20'; }
    }
    $curFtp = (float)cfg('ftp', 0);
    /* nouveau record 20 min ? — meilleur 20 min des 90 jours SANS cette séance */
    $prevBest20 = 0.0;
    if ($a['sport'] === 'ride' && $best20 > 0) {
        $qpb = $pdo->prepare("SELECT mmp FROM activities WHERE sport='ride' AND mmp IS NOT NULL AND id <> ? AND date >= date('now','-90 days')");
        $qpb->execute([$a['id']]);
        foreach ($qpb as $r) foreach (json_decode($r['mmp'], true) ?: [] as $d => $v) if ((int)$d === 1200) $prevBest20 = max($prevBest20, (float)$v);
    }
    $newRec20 = $prevBest20 > 0 && $best20 > $prevBest20 + 0.5;
    /* carte affichée seulement si l'estimation est crédible (≥ 95 % de la FTP actuelle, ou pas de FTP définie) */
    $ftpUseful = $ftpEst !== null && ($curFtp <= 0 || $ftpEst >= $curFtp * 0.95);
    $ftpSuggest = $ftpEst !== null && ($curFtp <= 0 || $ftpEst >= ceil($curFtp * 1.02));
    ?>
    <div class="space-y-6">
      <?php if (isset($_GET['ftpadopt'])): ?>
        <div class="alert"><h2><?= t('FTP mise à jour') ?> : <?= n((float)cfg('ftp', 0), 0) ?> W</h2><p class="text-xs text-muted-foreground"><?= t('Tes zones, TSS et diagnostics utilisent désormais cette valeur.') ?></p></div>
      <?php endif; ?>
      <!-- En-tête séance : empilé + badges wrapables sur mobile, une seule ligne sur sm+ -->
      <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <a class="text-xs text-muted-foreground hover:underline flex items-center gap-1" href="?p=activities">
          ← Retour aux activités
        </a>
        <div class="flex flex-wrap items-center gap-1.5 sm:gap-2 sm:justify-end">
          <button type="button" class="btn" data-variant="outline" data-size="sm" title="RPE & ressenti de la séance" onclick="document.getElementById('modal-feel').showModal()">
            <span id="feelChipText"><span class="font-semibold">RPE</span> <?= $actRpe !== null ? $actRpe . '/10' : '—' ?><?= $actFeel !== null && isset($FEEL_LB[$actFeel]) ? ' · ' . h($FEEL_LB[$actFeel]) : '' ?></span>
          </button>
          <?= tss_badge($a['tss'] !== null ? (float)$a['tss'] : null, $a['tss_type'] ?? 'power') ?>
          <?= sport_badge($a['sport'], $a['type']) ?>
          <?= activity_source_badge($a) ?>
          <?php if (($a['source'] ?? '') === 'manual'): ?><span class="badge" data-variant="secondary" title="Séance saisie à la main depuis le calendrier (sans données montre)"><?= ico('pen') ?> <?= t('Saisie manuelle') ?></span><?php endif ?>
        </div>
      </div>

      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b pb-4">
        <div>
          <div class="flex items-center gap-1.5">
            <h1 class="text-2xl font-bold tracking-tight" id="actName"><?= h($a['name'] ?: $a['type']) ?></h1>
            <span id="actRaceBadge" style="display: <?= !empty($a['is_race']) ? 'inline-flex' : 'none' ?>" class="items-center gap-1 rounded-full border border-red-500/40 bg-red-500/10 px-2 py-0.5 text-xs font-semibold text-red-600 dark:text-red-400"><?= ico('flag') ?> <?= t('Course') ?></span>
            <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" aria-label="Renommer la séance" title="Renommer la séance" onclick="actEditName()">
              <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/></svg>
            </button>
          </div>
          <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
            <span><?= h($a['date']) ?> · Analysée le <?= date('Y-m-d') ?></span>
            <label class="inline-flex cursor-pointer items-center gap-1.5 font-medium hover:text-foreground" title="Marquer cette séance comme une course (chip rouge + drapeau dans le calendrier)">
              <input type="checkbox" id="actRaceChk" class="size-3.5 accent-red-500" <?= !empty($a['is_race']) ? 'checked' : '' ?> onchange="toggleActRace(this)">
              <span class="inline-flex items-center gap-1"><?= ico('flag') ?> <?= t('Course') ?></span>
            </label>
          </div>
          <div id="actNameEdit" class="hidden mt-1.5 flex items-center gap-2">
            <input id="actNameInput" class="input h-8 w-64 text-sm" maxlength="120" value="<?= h($a['name']) ?>" placeholder="Nom de la séance"
                   onkeydown="if (event.key === 'Enter') { event.preventDefault(); actSaveName(); } else if (event.key === 'Escape') { actCancelName(); }">
            <button type="button" class="btn" data-size="sm" onclick="actSaveName()">Enregistrer</button>
            <button type="button" class="btn" data-variant="outline" data-size="sm" onclick="actCancelName()">Annuler</button>
          </div>
        </div>
        <div class="flex items-center gap-2 self-end sm:self-auto">
          <details class="relative" id="actActionsMenu">
            <summary class="btn cursor-pointer select-none list-none [&::-webkit-details-marker]:hidden" data-variant="outline" data-size="sm" title="Actions sur la séance" aria-label="Actions sur la séance">
              <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="currentColor" stroke="none"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>
              Actions
            </summary>
            <div class="absolute right-0 z-20 mt-1 w-48 rounded-lg border bg-popover p-1 text-popover-foreground shadow-md">
              <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-sm hover:bg-muted" onclick="document.getElementById('actActionsMenu').removeAttribute('open'); openShare()">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" x2="15.42" y1="13.51" y2="17.49"/><line x1="15.41" x2="8.59" y1="6.51" y2="10.49"/></svg>
                Partager
              </button>
              <button type="button" id="actResyncBtn" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-sm hover:bg-muted" onclick="document.getElementById('actActionsMenu').removeAttribute('open'); actResync(this)">
                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/></svg>
                Synchroniser
              </button>
              <?php if (!empty($laps) && $lapSource !== 'manual' && $lapSource !== 'split'): ?>
              <button type="button" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-sm hover:bg-muted" onclick="document.getElementById('actActionsMenu').removeAttribute('open'); clearDetectedLaps()">
                <?= ico('flag') ?> Supprimer les tours détectés
              </button>
              <?php endif; ?>
              <div class="my-1 border-t"></div>
              <form method="post" action="?p=activity" onsubmit="return confirm('Supprimer définitivement cette séance ? Cette action est irréversible.');">
                <input type="hidden" name="act_delete" value="1">
                <input type="hidden" name="act_id" value="<?= h($a['id']) ?>">
                <button type="submit" class="flex w-full items-center gap-2 rounded px-2 py-1.5 text-left text-sm text-destructive hover:bg-muted"><?= ico('trash') ?> Supprimer</button>
              </form>
            </div>
          </details>
        </div>
      </div>

      <script>
      async function toggleActRace(chk) {
        const v = chk.checked ? 1 : 0;
        try {
          await call('act_race', {id: <?= json_encode($a['id']) ?>, val: v});
          const b = document.getElementById('actRaceBadge');
          if (b) b.style.display = v ? 'inline-flex' : 'none';
        } catch (e) { chk.checked = !chk.checked; alert(e.message); }
      }
      async function actResync(btn) {
        if (btn) { btn.disabled = true; btn.style.opacity = '0.6'; }
        try {
          await call('activity_resync', {id: <?= json_encode($a['id']) ?>});
          location.reload();
        } catch (e) {
          if (btn) { btn.disabled = false; btn.style.opacity = ''; }
          alert(e.message);
        }
      }
      function actEditName() {
        const inp = document.getElementById('actNameInput');
        inp.value = document.getElementById('actName').textContent;
        document.getElementById('actName').classList.add('hidden');
        document.getElementById('actNameEdit').classList.remove('hidden');
        inp.focus(); inp.select();
      }
      function actCancelName() {
        document.getElementById('actName').classList.remove('hidden');
        document.getElementById('actNameEdit').classList.add('hidden');
      }
      async function actSaveName() {
        const inp = document.getElementById('actNameInput');
        const name = inp.value.trim();
        if (!name) return;
        try {
          const r = await call('activity_rename', {id: <?= json_encode($a['id']) ?>, name});
          document.getElementById('actName').textContent = (r && r.name) || name;
          actCancelName();
        } catch (e) { alert(e.message); }
      }
      </script>

      <dialog class="dialog" id="modal-share"
              onpointerdown="this.dataset.backdropPress = event.target === this"
              onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
        <div class="sm:max-w-md w-full">
          <header class="flex items-center justify-between pb-3 border-b mb-4">
            <div>
              <h3 class="text-base font-semibold">Partager la séance</h3>
              <p class="text-xs text-muted-foreground">PNG 1080×1920 · fond transparent · tracé ou stats seules</p>
            </div>
            <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" aria-label="Fermer" onclick="document.getElementById('modal-share').close()">
              <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
            </button>
          </header>
          <div class="flex justify-center gap-1 mb-3">
            <button type="button" id="shareTabTrace" class="btn" data-size="sm" onclick="setShareVariant('trace')">Tracé & stats</button>
            <button type="button" id="shareTabStats" class="btn" data-size="sm" data-variant="outline" onclick="setShareVariant('stats')">Stats seules</button>
          </div>
          <div class="rounded-lg border p-3 flex justify-center" style="background:#26262b">
            <canvas id="sharePreview" width="1080" height="1920" class="max-w-full h-auto rounded" style="max-height:56vh"></canvas>
          </div>
          <div class="flex justify-end gap-2 mt-4">
            <button type="button" class="btn" data-variant="outline" onclick="document.getElementById('modal-share').close()">Fermer</button>
            <button type="button" class="btn" id="shareDownloadBtn">Télécharger PNG</button>
          </div>
        </div>
      </dialog>

      <script>
      const SHARE_META = {
        name: <?= json_encode($a['name'] ?: $a['type']) ?>,
        date: <?= json_encode(date('d/m/Y', strtotime($a['date']))) ?>,
        km: <?= json_encode($a['distance'] !== null && $a['distance'] !== '' ? n(floatval($a['distance']) / 1000, 1) : '—') ?>,
        tps: <?= json_encode(fmt_dur((int)$a['duration'])) ?>,
        tss: <?= json_encode($a['tss'] !== null && $a['tss'] !== '' ? n(floatval($a['tss']), 0) : '—') ?>,
        dp: <?= json_encode(($a['elev'] !== null && $a['elev'] !== '') ? n(floatval($a['elev']), 0) . ' m' : '—') ?>,
        file: <?= json_encode(preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$a['id'])) ?>
      };

      let shareVariant = 'trace';
      function hasShareGps() { const g = window.trqGps; return !!(g && g.pts && g.pts.length >= 2); }

      function drawShareStats(cv, logo) {
        const W = 1080, H = 1920, MG = 72;
        const F = '"Segoe UI", -apple-system, Roboto, "Helvetica Neue", Arial, sans-serif';
        const bl = a => 'rgba(15,58,178,' + a + ')';
        cv.width = W; cv.height = H;
        const ctx = cv.getContext('2d');
        ctx.clearRect(0, 0, W, H);
        const availW = W - 2 * MG;
        let fs = 56;
        do { ctx.font = '700 ' + fs + 'px ' + F; fs--; } while (ctx.measureText(SHARE_META.name).width > availW && fs > 30);
        ctx.fillStyle = bl(0.92);
        ctx.textAlign = 'center';
        ctx.fillText(SHARE_META.name, W / 2, 150);
        ctx.font = '500 32px ' + F;
        ctx.fillStyle = bl(0.55);
        ctx.fillText(SHARE_META.date, W / 2, 204);
        const cols = [[SHARE_META.km, 'KM'], [SHARE_META.tps, 'TEMPS'], [SHARE_META.tss, 'TSS'], [SHARE_META.dp, 'D+']];
        const top = 400, bot = 1600, bh = (bot - top) / cols.length;
        cols.forEach(([v, l], i) => {
          const yb = top + i * bh;
          let vs = bh * 0.52;
          do { ctx.font = '800 ' + Math.round(vs) + 'px ' + F; vs -= 2; } while (ctx.measureText(v).width > availW && vs > 40);
          ctx.fillStyle = bl(0.9);
          ctx.fillText(v, W / 2, yb + bh * 0.58);
          ctx.font = '600 34px ' + F;
          ctx.fillStyle = bl(0.5);
          ctx.fillText(l.toUpperCase(), W / 2, yb + bh * 0.84);
          if (i) { ctx.fillStyle = bl(0.12); ctx.fillRect(MG, yb, availW, 2); }
        });
        ctx.textAlign = 'left';
        if (logo) {
          const ls = 132, r = 32, x0 = W - MG - ls, y0 = H - 52 - ls;
          ctx.save();
          ctx.beginPath();
          if (ctx.roundRect) ctx.roundRect(x0, y0, ls, ls, r);
          else ctx.rect(x0, y0, ls, ls);
          ctx.clip();
          ctx.drawImage(logo, x0, y0, ls, ls);
          ctx.restore();
        } else {
          ctx.font = '800 34px ' + F;
          ctx.fillStyle = bl(0.55);
          ctx.fillText('TRQ', W - MG - ctx.measureText('TRQ').width, H - 60);
        }
      }

      function renderShare() {
        const cv = document.getElementById('sharePreview');
        if (shareVariant === 'trace' && hasShareGps()) drawShareImage(cv, window.trqGps.pts, window.__shareLogo || null);
        else drawShareStats(cv, window.__shareLogo || null);
      }

      function shareTabs() {
        const t = document.getElementById('shareTabTrace'), s = document.getElementById('shareTabStats');
        const on = shareVariant === 'trace';
        t.dataset.variant = on ? '' : 'outline';
        s.dataset.variant = on ? 'outline' : '';
        t.disabled = !hasShareGps();
        t.style.opacity = hasShareGps() ? '' : '0.5';
      }

      function setShareVariant(v) {
        if (v === 'trace' && !hasShareGps()) return;
        shareVariant = v;
        shareTabs();
        renderShare();
      }

      function drawShareImage(cv, P, logo) {
        const W = 1080, H = 1920, MG = 72, T = 300, B = 1380;
        const F = '"Segoe UI", -apple-system, Roboto, "Helvetica Neue", Arial, sans-serif';
        cv.width = W; cv.height = H;
        const ctx = cv.getContext('2d');
        ctx.clearRect(0, 0, W, H);
        const lat0 = P.reduce((s, p) => s + p[0], 0) / P.length, k = Math.cos(lat0 * Math.PI / 180);
        let minX = 1e99, maxX = -1e99, minY = 1e99, maxY = -1e99;
        const pts = P.map(p => { const x = p[1] * k, y = -p[0]; if (x < minX) minX = x; if (x > maxX) maxX = x; if (y < minY) minY = y; if (y > maxY) maxY = y; return [x, y]; });
        const extX = (maxX - minX) || 1e-6, extY = (maxY - minY) || 1e-6;
        const availW = W - 2 * MG, availH = B - T;
        const s = Math.min(availW / extX, availH / extY);
        const ox = (availW - extX * s) / 2, oy = (availH - extY * s) / 2;
        const off = document.createElement('canvas'); off.width = W; off.height = H;
        const o = off.getContext('2d');
        o.lineJoin = 'round'; o.lineCap = 'round';
        o.beginPath();
        pts.forEach((p, i) => { const X = MG + (p[0] - minX) * s + ox, Y = T + (p[1] - minY) * s + oy; if (i) o.lineTo(X, Y); else o.moveTo(X, Y); });
        o.strokeStyle = '#fff'; o.lineWidth = 16; o.stroke();
        o.globalCompositeOperation = 'source-in';
        o.fillStyle = 'rgba(15,58,178,0.8)'; o.fillRect(0, 0, W, H);
        ctx.drawImage(off, 0, 0);
        const bl = a => 'rgba(15,58,178,' + a + ')';
        let fs = 64;
        do { ctx.font = '700 ' + fs + 'px ' + F; fs--; } while (ctx.measureText(SHARE_META.name).width > availW && fs > 30);
        ctx.fillStyle = bl(0.92);
        ctx.fillText(SHARE_META.name, MG, 154);
        ctx.font = '500 32px ' + F;
        ctx.fillStyle = bl(0.55);
        ctx.fillText(SHARE_META.date, MG, 204);
        ctx.fillStyle = bl(0.18);
        ctx.fillRect(MG, 1520, availW, 3);
        const cols = [[SHARE_META.km, 'KM'], [SHARE_META.tps, 'TEMPS'], [SHARE_META.tss, 'TSS'], [SHARE_META.dp, 'D+']];
        const colW = availW / 4;
        cols.forEach(([v, l], i) => {
          const x = MG + i * colW;
          let vs = 76;
          do { ctx.font = '800 ' + vs + 'px ' + F; vs--; } while (ctx.measureText(v).width > colW - 10 && vs > 22);
          ctx.fillStyle = bl(0.9);
          ctx.fillText(v, x, 1664);
          ctx.font = '600 30px ' + F;
          ctx.fillStyle = bl(0.5);
          ctx.fillText(l, x, 1724);
        });
        if (logo) {
          const ls = 132, r = 32, x0 = W - MG - ls, y0 = H - 52 - ls;
          ctx.save();
          ctx.beginPath();
          if (ctx.roundRect) ctx.roundRect(x0, y0, ls, ls, r);
          else ctx.rect(x0, y0, ls, ls);
          ctx.clip();
          ctx.drawImage(logo, x0, y0, ls, ls);
          ctx.restore();
        } else {
          ctx.font = '800 34px ' + F;
          ctx.fillStyle = bl(0.55);
          ctx.fillText('TRQ', W - MG - ctx.measureText('TRQ').width, H - 60);
        }
      }

      function loadShareLogo() {
        if (window.__shareLogo !== undefined) return Promise.resolve(window.__shareLogo);
        const tryOne = src => new Promise(res => { const i = new Image(); i.onload = () => res(i); i.onerror = () => res(null); i.src = src; });
        return tryOne('assets/logo-512.png').then(i => i || tryOne('assets/logo-192.png')).then(img => {
          window.__shareLogo = img;
          return img;
        });
      }

      async function openShare() {
        if (!hasShareGps()) {
          try { const j = await call('fetch_gps', {id: <?= json_encode($a['id']) ?>}); if (j && j.gps && j.gps.pts && j.gps.pts.length >= 2) window.trqGps = j.gps; } catch (e) { }
        }
        loadShareLogo().then(logo => {
          window.__shareLogo = logo;
          shareVariant = hasShareGps() ? 'trace' : 'stats';
          shareTabs();
          renderShare();
          document.getElementById('modal-share').showModal();
        });
      }

      document.getElementById('shareDownloadBtn').addEventListener('click', () => {
        const cv = document.getElementById('sharePreview');
        cv.toBlob(b => {
          if (!b) return;
          const u = URL.createObjectURL(b);
          const a = document.createElement('a');
          a.href = u;
          a.download = (shareVariant === 'trace' ? 'trq-seance-' : 'trq-stats-') + SHARE_META.file + '.png';
          document.body.appendChild(a); a.click(); a.remove();
          setTimeout(() => URL.revokeObjectURL(u), 4000);
        }, 'image/png');
      });
      </script>

      <dialog class="dialog" id="modal-feel"
              onpointerdown="this.dataset.backdropPress = event.target === this"
              onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
        <div class="sm:max-w-md w-full">
          <header class="flex items-center justify-between pb-3 border-b mb-4">
            <div>
              <h3 class="text-base font-semibold">RPE & ressenti de la séance</h3>
              <p class="text-xs text-muted-foreground">Charge perçue et sensation — complètent la charge objective (TSS)</p>
            </div>
            <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
          </header>
          <section class="space-y-4">
            <div class="field">
              <label class="text-xs font-medium">RPE — effort perçu (1 à 10)</label>
              <div class="flex items-center gap-3 mt-1">
                <input type="range" min="1" max="10" step="1" id="feelRpe" value="<?= $actRpe ?? 5 ?>" class="w-full accent-primary" oninput="document.getElementById('feelRpeVal').textContent = this.value + '/10';">
                <span class="text-sm font-semibold tabular-nums w-12 text-right" id="feelRpeVal"><?= $actRpe !== null ? $actRpe . '/10' : '5/10' ?></span>
              </div>
              <p class="mt-1 text-[11px] text-muted-foreground">1 = très très facile · 5 = soutenu · 7 = dur · 10 = maximal</p>
            </div>
            <div class="field">
              <label class="text-xs font-medium">Sensation générale</label>
              <div class="flex flex-wrap gap-1.5 mt-1" id="feelOptions">
                <?php foreach ($FEEL_LB as $k => $v): ?>
                <button type="button" class="btn" data-size="sm" data-k="<?= h($k) ?>" <?= $actFeel === $k ? '' : 'data-variant="outline"' ?> onclick="actPickFeel(this)"><?= h($v) ?></button>
                <?php endforeach; ?>
              </div>
            </div>
          </section>
          <footer class="flex items-center justify-between gap-2 pt-3 border-t mt-4">
            <span class="text-[11px] text-muted-foreground">Modifiable à tout moment via le badge en haut.</span>
            <div class="flex items-center gap-2">
              <button type="button" class="btn" data-variant="ghost" data-size="sm" onclick="this.closest('dialog').close()">Plus tard</button>
              <button type="button" class="btn" data-size="sm" onclick="actSaveFeel()">Enregistrer</button>
            </div>
          </footer>
        </div>
      </dialog>
      <script>
      const FEEL_LB = <?= json_encode($FEEL_LB, JSON_UNESCAPED_UNICODE) ?>;
      let actFeelSel = <?= json_encode($actFeel ?? 'bien') ?>;
      function actPickFeel(btn) {
        actFeelSel = btn.dataset.k;
        document.querySelectorAll('#feelOptions button').forEach(b => { if (b === btn) b.removeAttribute('data-variant'); else b.setAttribute('data-variant', 'outline'); });
      }
      async function actSaveFeel() {
        const rpe = document.getElementById('feelRpe').value;
        try {
          await call('activity_feel', {id: <?= json_encode($a['id']) ?>, rpe, feel: actFeelSel});
          document.getElementById('feelChipText').innerHTML = '<span class="font-semibold">RPE</span> ' + rpe + '/10' + (actFeelSel && FEEL_LB[actFeelSel] ? ' · ' + FEEL_LB[actFeelSel] : '');
          document.getElementById('modal-feel').close();
        } catch (e) { alert(e.message); }
      }
      <?php if ($askFeel): ?>
      document.getElementById('modal-feel').showModal();
      <?php endif; ?>
      </script>

      <!-- Métriques phares WKO5 & TrainingPeaks -->
      <?php
      $icoDur = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
      $icoDist = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="6" cy="19" r="3"/><circle cx="18" cy="5" r="3"/><path d="M12.5 19h4.5a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h3"/></svg>';
      $icoLoad = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/></svg>';
      $icoPwr = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>';
      $icoHr = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/><path d="M3.22 12H9.5l.5-1 2 4.5 2-7 1.5 3.5h5.27"/></svg>';
      $icoEnr = '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>';
      ?>
      <?php
      /* Mesures min/moy/max calculées depuis les flux bruts (affichage épuré type "résumé") */
      $hrS = clean($S['hr'] ?? []);
      $pwrS = clean($S['watts'] ?? []);
      $spdS = clean($S['speed'] ?? []);
      $cadS = clean($S['cadence'] ?? []);
      $hrMin = $hrS ? min($hrS) : null;
      $pwrMax = $pwrS ? max($pwrS) : null;
      $spdMax = $spdS ? max($spdS) * 3.6 : null;
      $cadMax = $cadS ? max($cadS) : null;
      $plannedDur = !empty($planCmp) && (int)$planCmp['dur']['planned'] > 0 ? fmt_dur((int)$planCmp['dur']['planned']) : null;
      $plannedTss = !empty($planCmp) && (int)$planCmp['tss']['planned'] > 0 ? (string)round($planCmp['tss']['planned']) : null;
      /* % de réalisation durée/TSS vs plan -> couleur de fond du réalisé (vert = dans la cible, orange = écart modéré, rouge = écart important) */
      $realCol = function ($real, $plan): ?string {
        if (!$plan || !is_numeric($real) || (float)$real <= 0) return null;
        $pct = (float)$real / (float)$plan * 100;
        if ($pct >= 90 && $pct <= 115) return 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300';
        if ($pct >= 75 && $pct <= 130) return 'bg-amber-500/15 text-amber-700 dark:text-amber-300';
        return 'bg-red-500/15 text-red-700 dark:text-red-300';
      };
      $planDurVal = !empty($planCmp) && (int)$planCmp['dur']['planned'] > 0 ? (int)$planCmp['dur']['planned'] : 0;
      $durPct = $planDurVal > 0 ? (int)round((int)$a['duration'] / $planDurVal * 100) : null;
      $planTssVal = !empty($planCmp) && (float)$planCmp['tss']['planned'] > 0 ? (float)$planCmp['tss']['planned'] : 0;
      $tssPct = $planTssVal > 0 && (float)$a['tss'] > 0 ? (int)round((float)$a['tss'] / $planTssVal * 100) : null;
      $durCol = $durPct !== null ? $realCol($a['duration'], $planDurVal) : null;
      $tssCol = $tssPct !== null ? $realCol($a['tss'], $planTssVal) : null;
      /* Lignes "Mesures" : label, min, moy, max (null = caché) */
      $mesures = [];
      if ($hrS || $a['avg_hr']) $mesures[] = ['Fréquence cardiaque', $icoHr, $hrMin !== null ? round($hrMin) . ' bpm' : null, $a['avg_hr'] ? round($a['avg_hr']) . ' bpm' : null, $a['max_hr'] ? round($a['max_hr']) . ' bpm' : null];
      if ($pwrS || $a['avg_w']) $mesures[] = ['Puissance', $icoPwr, null, $a['avg_w'] ? n($a['avg_w']) . ' W' : null, $pwrMax !== null ? n($pwrMax) . ' W' : null];
      if ($spdS || $a['avg_speed']) $mesures[] = ['Vitesse', $icoDist, null, $a['avg_speed'] ? n($a['avg_speed'] * 3.6, 1) . ' km/h' : null, $spdMax !== null ? n($spdMax, 1) . ' km/h' : null];
      if ($a['cadence'] || $cadMax) $mesures[] = ['Cadence', $icoEnr, null, $a['cadence'] ? round($a['cadence']) . ' rpm' : null, $cadMax ? round($cadMax) . ' rpm' : null];
      if ($torqueSeries) {
          $tqAvg = !empty($wko['avg_torque']) ? n($wko['avg_torque'], 1) . ' N·m' : n(round(array_sum($torqueSeries) / count($torqueSeries), 1), 1) . ' N·m';
          $mesures[] = ['Couple', $icoPwr, n(min($torqueSeries), 1) . ' N·m', $tqAvg, n(max($torqueSeries), 1) . ' N·m'];
      }
      /* Lignes "Détails de la séance" : label -> valeur */
      $details = [
        ['Durée', fmt_dur_full((int)$a['duration']), trim(($plannedDur !== null ? 'planifié ' . $plannedDur : '') . ($durPct !== null ? ' · ' . $durPct . ' %' : '')), $durCol],
        ['Distance', n($a['distance'] / 1000, 2) . ' km', '', null],
        [$isRun ? 'Allure moyenne' : 'Vitesse moyenne', $isRun ? (pace((float)$a['avg_speed']) . ' /km') : (n($a['avg_speed'] * 3.6, 2) . ' km/h'), '', null],
        ['Charge (TSS)', n($a['tss']), trim(($plannedTss !== null ? 'planifié ' . $plannedTss : '') . ($tssPct !== null ? ' · ' . $tssPct . ' %' : '')), $tssCol],
        ['Intensité (IF)', n($a['if_'], 2), ''],
        [$isRun ? 'Puissance moyenne' : 'Puissance normalisée', n($a['np'] ?: $a['avg_w']) . ' W', 'moyenne ' . n($a['avg_w']) . ' W'],
        ['Variabilité (VI)', n($a['vi'], 2), ''],
        ['Efficience (EF)', n($a['ef'], 2), ''],
        ['Énergie', n($a['kj']) . ' kJ', n($a['kj'] ? $a['kj'] * 1.05 : 0) . ' kcal'],
        ['Dénivelé +', n($a['elev']) . ' m', ''],
        ['Cadence moyenne', $a['cadence'] ? round($a['cadence']) . ' rpm' : '–', ''],
      ];
      if ($torqueSeries) {
          $details[] = ['Couple moyen', !empty($wko['avg_torque']) ? n($wko['avg_torque'], 1) . ' N·m' : n(round(array_sum($torqueSeries) / count($torqueSeries), 1), 1) . ' N·m', !empty($wko['max_torque']) ? 'max ' . n($wko['max_torque'], 1) . ' N·m' : ''];
      }
      ?>
      <div class="card" aria-label="Résumé de la séance">
        <section class="p-4 grid grid-cols-2 sm:grid-cols-3 gap-x-6 gap-y-4">
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Durée</p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= fmt_dur_full((int)$a['duration']) ?></p>
            <p class="text-[11px] text-muted-foreground tabular-nums"><?= $plannedDur !== null ? 'Planifié : ' . h($plannedDur) : '&nbsp;' ?></p>
          </div>
          <div class="sm:border-l sm:border-border sm:pl-6">
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Distance</p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= n($a['distance'] / 1000, 2) ?> <span class="text-xs font-medium text-muted-foreground">km</span></p>
            <p class="text-[11px] text-muted-foreground tabular-nums"><?= $isRun ? h(pace((float)$a['avg_speed'])) . ' /km' : n($a['avg_speed'] * 3.6, 1) . ' km/h' ?></p>
          </div>
          <div class="sm:border-l sm:border-border sm:pl-6">
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Charge</p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= n($a['tss']) ?> <span class="text-xs font-medium text-muted-foreground">TSS</span></p>
            <p class="text-[11px] text-muted-foreground tabular-nums">IF <?= n($a['if_'], 2) ?><?= $plannedTss !== null ? ' · planifié ' . h($plannedTss) : '' ?></p>
          </div>
          <div class="border-t pt-3">
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground"><span class="inline-block size-3.5 align-[-2px] mr-1 text-rose-500"><?= $icoHr ?></span>FC moyenne</p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= $a['avg_hr'] ? round($a['avg_hr']) : '–' ?> <span class="text-xs font-medium text-muted-foreground">bpm</span></p>
            <p class="text-[11px] text-muted-foreground tabular-nums"><?= $a['max_hr'] ? 'Max ' . round($a['max_hr']) . ' bpm' : '&nbsp;' ?></p>
          </div>
          <div class="border-t pt-3 sm:border-l sm:pl-6">
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground"><span class="inline-block size-3.5 align-[-2px] mr-1 text-cyan-500"><?= $icoPwr ?></span><?= $isRun ? 'Puissance' : 'Puiss. normalisée' ?></p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= n($a['np'] ?: $a['avg_w']) ?> <span class="text-xs font-medium text-muted-foreground">W</span></p>
            <p class="text-[11px] text-muted-foreground tabular-nums">Moy <?= n($a['avg_w']) ?> W · VI <?= n($a['vi'], 2) ?></p>
          </div>
          <div class="border-t pt-3 sm:border-l sm:pl-6">
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground"><span class="inline-block size-3.5 align-[-2px] mr-1 text-orange-500"><?= $icoEnr ?></span>Énergie &amp; D+</p>
            <p class="mt-0.5 text-lg sm:text-xl font-semibold tabular-nums"><?= n($a['kj']) ?> <span class="text-xs font-medium text-muted-foreground">kJ</span></p>
            <p class="text-[11px] text-muted-foreground tabular-nums"><?= n($a['kj'] ? $a['kj'] * 1.05 : 0) ?> kcal · <?= n($a['elev']) ?> m D+</p>
          </div>
        </section>
      </div>

      <?php if (!empty($wko['gear'])): $G = $wko['gear'];
        /* Habitudes historiques : combos dominants et cadence moyenne sur les côtes de pente
           similaire (± 1,2 %) des 30 dernières sorties avec canaux gear — pour lire chaque côte
           de cette sortie face à ce que tu fais d'habitude. */
        $gearHabit = [];
        try {
            $stH = db()->prepare("SELECT wko_metrics FROM activities WHERE id != ? AND sport = 'ride' AND wko_metrics LIKE '%\"gear\"%' ORDER BY date DESC LIMIT 30");
            $stH->execute([$a['id']]);
            $histClimbs = [];
            foreach ($stH->fetchAll(PDO::FETCH_COLUMN) as $jm) {
                foreach ((array)(json_decode((string)$jm, true)['gear']['climbs'] ?? []) as $hc) {
                    if (!empty($hc['grade'])) $histClimbs[] = $hc;
                }
            }
            foreach (($G['climbs'] ?? []) as $gi => $gc) {
                $sim = array_values(array_filter($histClimbs, fn($h) => abs((float)$h['grade'] - (float)$gc['grade']) <= 1.2));
                if (count($sim) < 2) { $gearHabit[$gi] = null; continue; }
                $cnt = []; $cs = 0; $cn = 0;
                foreach ($sim as $h) {
                    $k = (int)($h['f'] ?? 0) . 'x' . (int)($h['r'] ?? 0);
                    $cnt[$k] = ($cnt[$k] ?? 0) + 1;
                    if (!empty($h['cad'])) { $cs += (float)$h['cad']; $cn++; }
                }
                arsort($cnt);
                [$hf, $hr2] = explode('x', (string)array_key_first($cnt));
                $gearHabit[$gi] = ['f' => (int)$hf, 'r' => (int)$hr2, 'cad' => $cn ? round($cs / $cn) : null];
            }
        } catch (Throwable $e) { }
      ?>
      <div class="card" id="gearCard" aria-label="Transmission">
        <header class="p-4 border-b flex items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold flex items-center gap-1.5"><?= ico('gear') ?> Transmission</h3>
            <p class="text-xs text-muted-foreground">Braquets Di2 lus dans le fichier FIT — temps engagé, chaîne croisée, côtes</p>
          </div>
          <span class="badge bg-lime-500/15 text-lime-600 dark:text-lime-400 border border-lime-500/25"><?= $G['mode'] === 'teeth' ? 'dents' : 'index' ?></span>
        </header>
        <section class="p-4 grid grid-cols-2 sm:grid-cols-4 gap-4">
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Changements</p>
            <p class="mt-0.5 text-lg font-semibold tabular-nums"><?= (int)($G['shifts_front'] ?? 0) + (int)($G['shifts_rear'] ?? 0) ?></p>
            <p class="text-[11px] text-muted-foreground"><?= $G['mode'] === 'teeth' && !empty($G['front']) ? h((string)min($G['front']) . '–' . max($G['front']) . ' × ' . min($G['rear']) . '–' . max($G['rear']) . ' dents · ') : '' ?>avant <?= (int)($G['shifts_front'] ?? 0) ?> · arrière <?= (int)($G['shifts_rear'] ?? 0) ?></p>
          </div>
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Chaîne croisée</p>
            <p class="mt-0.5 text-lg font-semibold tabular-nums <?= ($G['cross_pct'] ?? 0) > 10 ? 'text-amber-600 dark:text-amber-400' : '' ?>"><?= n((float)($G['cross_pct'] ?? 0), 1) ?> %</p>
            <p class="text-[11px] text-muted-foreground"><?= fmt_dur_full((int)($G['cross_sec'] ?? 0)) ?> en combos extrêmes</p>
          </div>
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Cadence habituelle</p>
            <p class="mt-0.5 text-lg font-semibold tabular-nums"><?= !empty($G['habit_cad']) ? (int)$G['habit_cad'] . ' rpm' : '–' ?></p>
            <p class="text-[11px] text-muted-foreground"><?= (int)($G['shifts_low_cad'] ?? 0) ?> passages sous cette cadence</p>
          </div>
          <div>
            <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Pignons peu servis</p>
            <p class="mt-0.5 text-lg font-semibold tabular-nums"><?= !empty($G['gaps']) ? h(implode(' · ', array_map('strval', $G['gaps']))) : '–' ?></p>
            <p class="text-[11px] text-muted-foreground"><?= !empty($G['gaps']) ? ($G['mode'] === 'teeth' ? 'dents jamais engagées (probable)' : 'positions jamais engagées (probable)') : 'cassette bien couverte' ?></p>
          </div>
        </section>
        <?php if (!empty($G['combos'])): ?>
        <section class="px-4 pb-4">
          <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground mb-2">Temps et énergie par braquet (top <?= min(5, count($G['combos'])) ?>)</p>
          <?php foreach (array_slice($G['combos'], 0, 5) as $c): ?>
            <div class="flex items-center gap-2 mb-1.5 text-xs">
              <span class="w-14 shrink-0 font-semibold tabular-nums"><?= (int)$c['f'] ?>×<?= (int)$c['r'] ?></span>
              <div class="flex-1 h-2 rounded-full bg-muted overflow-hidden"><div class="h-full rounded-full bg-lime-500" style="width:<?= min(100, (float)$c['pct'] * 2.5) ?>%"></div></div>
              <span class="w-40 shrink-0 text-right text-muted-foreground tabular-nums"><?= n((float)$c['pct'], 1) ?> % · <?= fmt_dur_full((int)$c['sec']) ?><?= !empty($c['kj']) ? ' · ' . (int)$c['kj'] . ' kJ' : '' ?></span>
            </div>
          <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <?php if (!empty($G['rear_time'])): ?>
        <section class="px-4 pb-4">
          <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground mb-2">Positions sur la cassette — temps et énergie par pignon</p>
          <?php foreach ($G['rear_time'] as $r => $pct): ?>
            <div class="flex items-center gap-2 mb-1.5 text-xs">
              <span class="w-14 shrink-0 font-semibold tabular-nums"><?= $G['mode'] === 'teeth' ? (int)$r . ' dents' : 'P' . (int)$r ?></span>
              <div class="flex-1 h-2 rounded-full bg-muted overflow-hidden"><div class="h-full rounded-full bg-sky-500" style="width:<?= min(100, (float)$pct * 2.5) ?>%"></div></div>
              <span class="w-40 shrink-0 text-right text-muted-foreground tabular-nums"><?= n((float)$pct, 1) ?> %<?= !empty($G['rear_kj'][$r]) ? ' · ' . (int)$G['rear_kj'][$r] . ' kJ' : '' ?></span>
            </div>
          <?php endforeach; ?>
          <?php if (!empty($G['front_kj'])): $totKj = array_sum($G['front_kj']); if ($totKj > 0): ?>
          <p class="mt-2 text-[11px] text-muted-foreground">Énergie par plateau : <?= implode(' · ', array_map(fn($f, $kj) => h('plateau ' . $f) . ' : ' . (int)$kj . ' kJ (' . round($kj / $totKj * 100) . ' %)', array_keys($G['front_kj']), array_values($G['front_kj']))) ?><?= !empty($G['kj']) ? ' — total ' . (int)$G['kj'] . ' kJ' : '' ?></p>
          <?php endif; endif; ?>
        </section>
        <?php endif; ?>
        <?php if (!empty($G['climbs'])): ?>
        <section class="px-4 pb-4">
          <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground mb-2">Côtes (pente moy &gt; 4 % pendant ≥ 1 min)</p>
          <div class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead><tr class="text-left text-muted-foreground border-b">
                <th class="py-1 pr-3 font-medium">À</th><th class="py-1 pr-3 font-medium">Durée</th><th class="py-1 pr-3 font-medium">Pente</th><th class="py-1 pr-3 font-medium">D+</th><th class="py-1 pr-3 font-medium">Braquet</th><th class="py-1 pr-3 font-medium">Cadence</th><th class="py-1 font-medium">Tes habitudes</th>
              </tr></thead>
              <tbody>
              <?php foreach ($G['climbs'] as $gi2 => $c): $hb = $gearHabit[$gi2] ?? null; ?>
                <tr class="border-b last:border-0 tabular-nums">
                  <td class="py-1 pr-3"><?= sprintf('%02d:%02d', intdiv((int)$c['t0'], 3600), intdiv((int)$c['t0'] % 3600, 60)) ?></td>
                  <td class="py-1 pr-3"><?= fmt_dur_full((int)$c['dur']) ?></td>
                  <td class="py-1 pr-3"><?= n((float)$c['grade'], 1) ?> %</td>
                  <td class="py-1 pr-3"><?= (int)$c['dplus'] ?> m</td>
                  <td class="py-1 pr-3 font-semibold"><?= (int)$c['f'] ?>×<?= (int)$c['r'] ?></td>
                  <td class="py-1 pr-3"><?= !empty($c['cad']) ? (int)$c['cad'] . ' rpm' : '–' ?><?= !empty($c['w']) ? ' · ' . (int)$c['w'] . ' W' : '' ?></td>
                  <td class="py-1 text-muted-foreground"><?= $hb ? ((int)$hb['f'] . '×' . (int)$hb['r'] . (!empty($hb['cad']) ? ' · ' . (int)$hb['cad'] . ' rpm' : '')) : '–' ?></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="mt-2 text-[11px] text-muted-foreground">« Tes habitudes » : braquet le plus fréquent et cadence moyenne sur les côtes de pente similaire de tes 30 dernières sorties.</p>
        </section>
        <?php endif; ?>
      </div>
      <?php endif; /* fin carte Transmission (if !empty($wko['gear'])) */ ?>

      
      <nav id="actAnchorBar" aria-label="Sommaire de la séance" class="sticky top-14 z-30 flex items-center gap-1 overflow-x-auto rounded-lg border bg-background/95 px-1.5 py-1.5 shadow-xs backdrop-blur [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <a href="#sec-synthese" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Synthèse</a>
        <a href="#sec-parcours" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Parcours</a>
        <a href="#sec-telemetrie" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Télémétrie</a>
        <?php if (!empty($laps)): ?><a href="#sec-intervalles" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Intervalles</a><?php endif; ?>
        <a href="#sec-analyses" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Analyses avancées</a>
        <a href="#sec-distributions" class="act-anchor shrink-0 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-medium text-muted-foreground hover:bg-muted hover:text-foreground"> Distributions</a>
      </nav>

      <div id="sec-synthese" class="space-y-6 scroll-mt-24">

      <div class="card" id="mesuresCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Mesures</h3>
          <p class="text-xs text-muted-foreground">Valeurs extrêmes et moyennes issues des flux de la sortie</p>
        </header>
        <section class="divide-y">
          <?php foreach ($mesures as $m): if ($m[2] === null && $m[3] === null && $m[4] === null) continue; $parts = [];
              if ($m[2] !== null) $parts[] = 'Min <b class="font-semibold text-foreground">' . h($m[2]) . '</b>';
              if ($m[3] !== null) $parts[] = 'Moy <b class="font-semibold text-foreground">' . h($m[3]) . '</b>';
              if ($m[4] !== null) $parts[] = 'Max <b class="font-semibold text-foreground">' . h($m[4]) . '</b>'; ?>
          <div class="grid gap-1 px-4 py-3 text-sm sm:grid-cols-[1fr_auto] sm:items-center sm:gap-4">
            <span class="flex items-center gap-2 font-medium"><span class="text-muted-foreground"><?= $m[1] ?></span><?= h($m[0]) ?></span>
            <span class="tabular-nums text-muted-foreground whitespace-nowrap sm:text-right"><?php
              echo implode(' <span class="mx-1 text-border">·</span> ', $parts);
            ?></span>
          </div>
          <?php endforeach; ?>
        </section>
      </div>

      <div class="card" id="detailsCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Détails de la séance</h3>
          <p class="text-xs text-muted-foreground">Toutes les mesures calculées<?= !empty($planCmp) ? ' · comparaison détaillée avec le plan dans la carte ci-dessous' : '' ?></p>
        </header>
        <section class="p-4 grid gap-x-10 sm:grid-cols-2">
          <?php foreach ($details as $d): ?>
          <div class="flex items-center justify-between gap-3 border-b py-2 text-sm last:border-0">
            <span class="text-muted-foreground"><?= h($d[0]) ?></span>
            <span class="font-semibold tabular-nums"><?= ($d[3] ?? null) !== null ? '<span class="rounded-md px-2 py-0.5 ' . $d[3] . '" title="Pourcentage de réalisation par rapport au plan">' . $d[1] . '</span>' : $d[1] ?><?= $d[2] !== '' ? ' <span class="text-xs font-normal text-muted-foreground">· ' . h($d[2]) . '</span>' : '' ?></span>
          </div>
          <?php endforeach; ?>
        </section>
      </div>

      <div class="card" id="privateNoteCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold"><?= ico('lock') ?> Note privée</h3>
          <p class="text-xs text-muted-foreground">Visible uniquement par toi — non synchronisée vers intervals.icu, invisible des coaches</p>
        </header>
        <section class="p-4 space-y-3">
          <textarea id="actNote" rows="4" class="input w-full text-sm" placeholder="Ressenti, météo, matériel, sensations…"><?= h((string)($a['notes'] ?? '')) ?></textarea>
          <div class="flex items-center gap-3">
            <button type="button" class="btn" data-size="sm" onclick="saveActNote()">Enregistrer la note</button>
            <span id="actNoteMsg" class="text-xs text-muted-foreground"></span>
          </div>
        </section>
      </div>

      <script>
      async function saveActNote() {
        const msg = document.getElementById('actNoteMsg');
        try {
          await call('act_note', {id: <?= json_encode((string)$a['id']) ?>, note: document.getElementById('actNote').value});
          msg.textContent = '\u2713 Enregistr\u00e9e \u00e0 ' + new Date().toLocaleTimeString('fr-FR', {hour: '2-digit', minute: '2-digit'});
        } catch (e) { msg.textContent = '\u2717 ' + e.message; }
      }
      </script>

      <!-- Nutrition (statement UCI 2026) -->
      <?php $nutPlan = nutrition_session_plan($a, nutrition_weight(), (float)$ftp); $nob = $nutPlan['onbike']; $nutPost = $nutPlan['post']; ?>
      <div class="card" id="nutritionCard">
        <header class="p-4 border-b flex flex-wrap items-center justify-between gap-3">
          <div>
            <h3 class="text-base font-semibold">Nutrition de la séance</h3>
            <p class="text-xs text-muted-foreground">Cibles calculées depuis la durée, l'intensité (IF) et l'énergie de la sortie · <?= h(NUTRITION_REF_SHORT) ?></p>
          </div>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=nutrition">Module nutrition →</a>
        </header>
        <section class="p-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Dépense estimée</p>
            <p class="mt-1 text-xl font-bold tabular-nums"><?= n($nutPlan['kcal']) ?> kcal</p>
            <p class="text-xs text-muted-foreground tabular-nums"><?= n($a['kj']) ?> kJ mécaniques · durée <?= fmt_dur_full((int)$a['duration']) ?></p>
          </div>
          <div>
            <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Glucides pendant</p>
            <p class="mt-1 text-xl font-bold tabular-nums"><?= $nob['target'] > 0 ? n($nob['target']) . ' g/h' : h(ucfirst($nob['mode'])) ?></p>
            <p class="text-xs text-muted-foreground"><?php if ($nob['total_g'] > 0): ?>≈ <?= $nob['total_g'] ?> g au total<?php elseif ($nob['mode'] === 'rincage'): ?>Rincage buccal suffisant<?php else: ?>Aucun glucide nécessaire<?php endif; ?></p>
          </div>
          <div>
            <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Hydratation</p>
            <p class="mt-1 text-xl font-bold tabular-nums"><?= $nutPlan['hydration']['ml_h'] > 0 ? n($nutPlan['hydration']['ml_h']) . ' ml/h' : '–' ?></p>
            <p class="text-xs text-muted-foreground tabular-nums"><?= $nutPlan['hydration']['ml_total'] > 0 ? '≈ ' . n($nutPlan['hydration']['ml_total']) . ' ml au total · pertes < 2 % du poids' : 'Pesez-vous avant/après pour calibrer' ?></p>
          </div>
          <div>
            <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Récupération (4 h)</p>
            <p class="mt-1 text-xl font-bold tabular-nums"><?= $nutPost['cho_g'] !== null ? $nutPost['cho_g'] . ' g CHO' : '–' ?></p>
            <p class="text-xs text-muted-foreground"><?= $nutPost['pro_g'] !== null ? '+ ' . $nutPost['pro_g'] . ' g protéines · ' . n($nutPost['cho_g_kg_h'], 1) . ' g/kg/h' : 'Renseignez votre poids' ?></p>
          </div>
        </section>
        <footer class="px-4 pb-3 text-[11px] text-muted-foreground"><?= h($nob['note']) ?> · Fourchettes de référence, pas un conseil diététique personnalisé. <a class="hover:underline" href="<?= h(NUTRITION_REF_DOI) ?>" target="_blank" rel="noopener">Source (DOI)</a></footer>
      </div>

      <!-- Diagnostic automatique -->
      <?php if (!empty($diag)): $dgColor = ['good' => '#10b981', 'info' => 'var(--primary)', 'warn' => '#f59e0b'][$diag['main']['level']] ?? 'var(--primary)'; ?>
        <div class="card" id="diagCard">
          <section class="p-5">
            <div class="flex items-center gap-2 text-xs font-medium text-muted-foreground">
              <span class="inline-block size-2 rounded-full" style="background:<?= $dgColor ?>"></span> Diagnostic automatique
            </div>
            <p class="mt-1.5 text-base font-medium leading-snug"><?= h($diag['main']['text']) ?></p>
            <?php if (!empty($diag['narrative'])): ?>
              <p class="mt-2 border-l-2 pl-3 text-sm leading-relaxed text-muted-foreground" style="border-color:<?= $dgColor ?>"><?= h($diag['narrative']) ?></p>
            <?php endif; ?>
            <?php if (!empty($diag['simple'])): ?>
              <p class="mt-2 rounded-lg bg-muted/50 px-3 py-2 text-xs leading-relaxed text-muted-foreground"><?= h($diag['simple']) ?></p>
            <?php endif; ?>
            <?php if (!empty($diag['extra'])): ?>
              <details class="mt-3 group">
                <summary class="cursor-pointer select-none text-xs text-muted-foreground hover:text-foreground"><?= count($diag['extra']) ?> autre<?= count($diag['extra']) > 1 ? 's' : '' ?> observation<?= count($diag['extra']) > 1 ? 's' : '' ?></summary>
                <ul class="mt-2 space-y-2 text-sm">
                  <?php foreach ($diag['extra'] as $ex): $c = ['good' => '#10b981', 'info' => 'var(--primary)', 'warn' => '#f59e0b'][$ex['level']] ?? 'var(--primary)'; ?>
                    <li class="flex gap-2"><span class="mt-1.5 inline-block size-1.5 shrink-0 rounded-full" style="background:<?= $c ?>"></span><span><?= h($ex['text']) ?></span></li>
                  <?php endforeach; ?>
                </ul>
                <p class="mt-3 text-[11px] text-muted-foreground">Analyse automatique indicative, calculée à partir de vos seuils (FTP, LTHR) et des données de la sortie.</p>
              </details>
            <?php endif; ?>
          </section>
        </div>
      <?php endif; ?>

      <!-- Commentaires de tes coaches -->
      <?php $myCmts = coach_comments_current((string)$a['id']); ?>
      <?php if ($myCmts): ?>
        <div class="card">
          <section class="p-4 space-y-2">
            <h3 class="text-sm font-semibold"><?= ico('chat') ?> <?= t('Ton coach') ?></h3>
            <?php foreach ($myCmts as $mc): ?>
              <p class="border-l-2 border-primary/40 pl-3 text-sm leading-relaxed"><b><?= h($mc['coach_name']) ?></b> · <span class="text-xs text-muted-foreground"><?= date('d/m/Y H:i', (int)$mc['ts']) ?></span><br><?= h($mc['body']) ?></p>
            <?php endforeach; ?>
          </section>
        </div>
      <?php endif; ?>

      <!-- Prévu vs réalisé · analyse d'adhérence -->
      <?php $lvCol = ['good' => '#10b981', 'warn' => '#f59e0b', 'bad' => '#ef4444', 'info' => 'var(--primary)']; ?>
      <?php if (!empty($planCmp)): $pc = $planCmp; $pp = $planPair; $lc = $lvCol[$pc['level']] ?? 'var(--primary)';
            $pctOf = fn($v) => $v === null ? '–' : $v . '%'; $barCol = fn($v) => $v === null ? 'var(--muted)' : ($v >= 90 ? '#10b981' : ($v >= 75 ? '#84cc16' : ($v >= 60 ? '#f59e0b' : '#ef4444'))); ?>
        <div class="card" id="planCard">
          <header class="p-4 border-b flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
              <p class="text-xs font-medium text-muted-foreground">Analyse d’adhérence · séance du <?= h(date('d/m/Y', strtotime($pp['date']))) ?></p>
              <h3 class="truncate text-base font-semibold"><?php if (!empty($pp['structure'])): ?><a class="hover:underline" href="?p=workouts&plan=<?= (int)$pp['id'] ?>" title="Ouvrir dans le builder"><?= ico('grid') ?> <?= h($pp['title']) ?></a><?php else: ?><?= ico('pen') ?> <?= h($pp['title']) ?><?php endif; ?></h3>
              <p class="text-xs text-muted-foreground tabular-nums">Prévu <?= fmt_dur((int)$pc['dur']['planned']) ?> · <?= round($pc['tss']['planned']) ?> TSS · cibles en <?= $pc['mode'] === 'hr' ? 'fréquence cardiaque' : 'puissance' ?></p>
            </div>
            <?php if (!empty($pp['activity_id'])): ?><button type="button" class="btn" data-variant="ghost" data-size="sm" onclick="planUnlink(<?= (int)$pp['id'] ?>)" title="Dissocier cette sortie de la séance planifiée">Délier</button><?php endif; ?>
          </header>
          <section class="space-y-4 p-4">
            <?php $qDur = $pc['dur']['planned'] > 0 ? $pc['dur']['actual'] / $pc['dur']['planned'] : null;
                  $qTss = $pc['tss']['planned'] > 0 ? $pc['tss']['actual'] / $pc['tss']['planned'] : null;
                  $dSub = function ($q, float $lo, float $hi): string {
                      if ($q === null || ($q >= $lo && $q <= $hi)) return '';
                      return ' (' . ($q > 1 ? '+' : '−') . round(abs($q - 1) * 100) . '% ' . t('du plan') . ')';
                  }; ?>
            <div class="flex flex-col items-start gap-4 sm:flex-row sm:items-center">
              <div class="relative size-24 shrink-0" role="img" aria-label="Score de respect <?= (int)$pc['score'] ?> %">
                <svg viewBox="0 0 100 100" class="size-full -rotate-90" aria-hidden="true">
                  <circle cx="50" cy="50" r="44" fill="none" stroke="var(--muted)" stroke-width="7"/>
                  <circle cx="50" cy="50" r="44" fill="none" stroke="<?= $lc ?>" stroke-width="7" stroke-linecap="round" stroke-dasharray="<?= round(2 * M_PI * 44, 2) ?>" stroke-dashoffset="<?= round(2 * M_PI * 44 * (1 - max(0, min(100, (int)$pc['score'])) / 100), 2) ?>"/>
                </svg>
                <div class="absolute inset-0 grid place-items-center"><span class="text-2xl font-bold tabular-nums" style="color:<?= $lc ?>"><?= (int)$pc['score'] ?>%</span></div>
              </div>
              <div class="min-w-0">
                <p class="text-sm font-semibold" style="color:<?= $lc ?>"><?= h($pc['verdict']) ?></p>
                <?php if ($pc['summary']): ?><p class="text-sm text-muted-foreground"><?= h($pc['summary']) ?></p><?php endif; ?>
                <?php if ($pc['note']): ?><p class="text-xs text-muted-foreground"><?= h($pc['note']) ?></p><?php endif; ?>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <?php foreach ([['Respect cibles', $pc['parts']['structure'], $pc['parts']['structure'] === null ? 'non évalué' : 'étape par étape'],
                              ['Durée', $pc['parts']['duration'], fmt_dur((int)$pc['dur']['planned']) . ' → ' . fmt_dur((int)$pc['dur']['actual']) . $dSub($qDur, 0.95, 1.10)],
                              ['Charge TSS', $pc['parts']['load'], round($pc['tss']['planned']) . ' → ' . round($pc['tss']['actual']) . $dSub($qTss, 0.9, 1.1)]] as [$lbl, $val, $sub]): ?>
                <div class="rounded-lg border p-3">
                  <p class="text-[10px] uppercase tracking-wide text-muted-foreground"><?= $lbl ?></p>
                  <p class="text-xl font-semibold tabular-nums" style="color:<?= $barCol($val) ?>"><?= $pctOf($val) ?></p>
                  <div class="my-1 h-1.5 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" style="width:<?= (int)($val ?? 0) ?>%;background:<?= $barCol($val) ?>"></div></div>
                  <p class="text-[11px] text-muted-foreground tabular-nums"><?= h($sub) ?></p>
                </div>
              <?php endforeach; ?>
              <div class="rounded-lg border p-3">
                <p class="text-[10px] uppercase tracking-wide text-muted-foreground">Départ</p>
                <p class="text-xl font-semibold tabular-nums" style="color:<?= $pc['chart'] ? (abs((int)$pc['offset']) <= 60 ? '#10b981' : '#f59e0b') : 'var(--muted)' ?>"><?= $pc['chart'] ? ($pc['offset'] >= 0 ? '+' : '−') . fmt_dur(abs((int)$pc['offset'])) : '–' ?></p>
                <p class="mt-1 text-[11px] text-muted-foreground"><?= $pc['offset'] === 0
                  ? ($pc['mode'] === 'hr' ? 'départ aligné (latence FC incluse)' : 'départ aligné sur le plan')
                  : ($pc['mode'] === 'hr' ? 'décalage détecté (latence FC incluse)' : 'décalage détecté avec le plan') ?></p>
              </div>
            </div>
            <?php if ($pc['chart']): ?>
              <div>
                <div class="h-64 w-full"><canvas id="planChart"></canvas></div>
                <div class="mt-1 flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-muted-foreground">
                  <span class="inline-flex items-center gap-1.5"><span class="inline-block h-2.5 w-4 rounded-sm" style="background:color-mix(in oklab, var(--primary) 35%, transparent);border:1px dashed var(--primary)"></span> Prévu (cible)</span>
                  <span class="inline-flex items-center gap-1.5"><span class="inline-block h-0.5 w-4 rounded" style="background:#ea580c"></span> Réalisé (<?= h($pc['unit']) ?>, lissé)</span>
                  <span class="ml-auto hidden items-center gap-1.5 sm:inline-flex">Respect par étape :
                    <?php foreach ([['#10b981', '≥ 90%'], ['#84cc16', '75–90%'], ['#f59e0b', '50–75%'], ['#ef4444', '< 50%']] as [$c, $t]): ?><span class="inline-flex items-center gap-1"><span class="inline-block size-2 rounded-sm" style="background:<?= $c ?>"></span><?= $t ?></span><?php endforeach; ?></span>
                </div>
                <div class="relative mt-2 h-3" style="margin-left:44px;margin-right:6px" aria-label="Respect par étape">
                  <?php foreach ($pc['steps'] as $stp): $sc = $stp['score']; ?>
                    <span class="absolute top-0 h-full rounded-[2px]" title="<?= h($stp['label'] . ($stp['rep'] ? ' (' . $stp['rep'] . ')' : '') . ' : ' . round($sc * 100) . '% de respect') ?>"
                          style="left:<?= round(($pc['chart']['off'] + $stp['start']) / $pc['chart']['n'] * 100, 3) ?>%;width:calc(<?= round($stp['dur'] / $pc['chart']['n'] * 100, 3) ?>% - 1px);background:<?= $sc >= 0.9 ? '#10b981' : ($sc >= 0.75 ? '#84cc16' : ($sc >= 0.5 ? '#f59e0b' : '#ef4444')) ?>"></span>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($pc['steps']): ?>
              <details>
                <summary class="cursor-pointer select-none text-sm font-semibold hover:text-foreground">Détail par étape (<?= count($pc['steps']) ?>)</summary>
                <div class="mt-2 overflow-x-auto"><table class="table text-xs"><thead><tr><th>Étape</th><th>Début</th><th>Durée</th><th>Cible</th><th>Réalisé</th><th>Écart</th><th class="text-right">Respect</th></tr></thead><tbody>
                  <?php foreach ($pc['steps'] as $stp): $sp = (int)round($stp['score'] * 100); ?>
                    <tr><td class="whitespace-nowrap font-medium"><?= h($stp['label']) ?><?= $stp['rep'] ? ' <span class="text-muted-foreground">(' . h($stp['rep']) . ')</span>' : '' ?></td>
                      <td class="tabular-nums"><?= fmt_dur((int)$stp['start']) ?></td><td class="tabular-nums"><?= fmt_dur((int)$stp['dur']) ?></td>
                      <td class="whitespace-nowrap tabular-nums"><?= h($stp['target']) ?></td>
                      <td class="tabular-nums"><?= $stp['actual'] === null ? '–' : (int)$stp['actual'] . ' ' . h($pc['unit']) ?></td>
                      <td class="tabular-nums <?= abs($stp['dev_pct']) >= 5 ? ($stp['dev_pct'] < 0 ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400') : 'text-muted-foreground' ?>"><?= $stp['dev_pct'] == 0 ? 'dans la cible' : ($stp['dev_pct'] > 0 ? '+' : '−') . abs($stp['dev_pct']) . '%' ?></td>
                      <td class="text-right font-semibold tabular-nums" style="color:<?= $barCol($sp) ?>"><?= $sp ?>%</td></tr>
                  <?php endforeach; ?></tbody></table></div>
              </details>
            <?php endif; ?>
            <details>
              <summary class="cursor-pointer select-none text-xs text-muted-foreground hover:text-foreground">Comment est calculé le pourcentage de respect ?</summary>
              <div class="mt-2 space-y-1 text-xs text-muted-foreground">
                <p><b>60 % cibles</b> : pour chaque étape, la moyenne réelle (fenêtre centrale, sans les transitions) est comparée à la plage cible. Dans la cible (±3 %) = 100 % ; à 20 % d’écart ou plus = 0 %. Les efforts comptent double par rapport aux récupérations et échauffements ; récupérer plus doucement n’est pas pénalisé.</p>
                <p><b>20 % durée</b> : 100 % entre 95 % et 110 % de la durée prévue. <b>20 % charge</b> : 100 % si le TSS réalisé est à ±10 % du TSS prévu.</p>
                <p>La séance réalisée est décalée dans le temps (jusqu’à −1 min / +10 min) pour retrouver le meilleur alignement avec le plan. Sans structure ou sans données de puissance / FC, seules la durée et la charge sont comparées.</p>
              </div>
            </details>
          </section>
        </div>
      <?php elseif (!empty($planCand)): ?>
        <div class="card" id="planLinkCard">
          <section class="space-y-2 p-4">
            <p class="text-sm font-medium">Une séance planifiée correspond-elle à cette sortie ?</p>
            <?php foreach ($planCand as $c2): ?>
              <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-2 text-sm">
                <span class="min-w-0 truncate"><?= !empty($c2['structure']) ? ico('grid') : ico('pen') ?> <b><?= h($c2['title']) ?></b> <span class="text-xs text-muted-foreground tabular-nums">· <?= h(date('d/m', strtotime($c2['date']))) ?> · <?= fmt_dur((int)$c2['duration']) ?> · <?= round($c2['tss']) ?> TSS</span></span>
                <button type="button" class="btn" data-size="sm" data-variant="outline" onclick='planLink(<?= (int)$c2['id'] ?>, <?= json_encode((string)$a['id']) ?>)'>Associer à cette sortie</button>
              </div>
            <?php endforeach; ?>
          </section>
        </div>
      <?php endif; ?>
      <script>
      async function planLink(planId, actId) { try { await call('plan_link', {plan_id: planId, activity_id: actId}); location.reload(); } catch (e) { alert(e.message); } }
      async function planUnlink(planId) { try { await call('plan_unlink', {plan_id: planId}); location.reload(); } catch (e) { alert(e.message); } }
      </script>

      </div>

      <div id="sec-parcours" class="space-y-6 scroll-mt-24">

      <!-- Aperçu du parcours (carte) -->
      <?php if ($showMap): ?>
        <div class="card" id="mapCard">
          <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <h3 class="text-base font-semibold">Parcours</h3>
              <p class="text-xs text-muted-foreground">Trace colorée selon la métrique · survolez un tour pour le repérer sur la carte</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <div class="flex items-center gap-1 flex-wrap" id="mapMetricTabs"></div>
              <select id="mapTiles" class="select h-8 w-48 text-sm" aria-label="Fond de carte">
                <option value="osm">Plan · OpenStreetMap</option>
                <option value="cycle">Vélo · CyclOSM</option>
                <option value="topo">Relief · OpenTopoMap</option>
                <option value="sat">Satellite · Esri</option>
              </select>
            </div>
          </header>
          <section class="p-0">
            <div class="relative isolate">
              <div id="mapBox" class="h-[380px] w-full rounded-b-xl"></div>
              <div id="mapMsg" class="absolute inset-0 z-[500] flex items-center justify-center text-sm text-muted-foreground">Chargement de la carte…</div>
              <div id="mapLegend" class="absolute bottom-6 left-2 z-[500] rounded-md border bg-background/90 px-2 py-1 text-[11px] shadow" style="display:none"></div>
            </div>
          </section>
        </div>
      <?php endif; ?>
      </div>

      <div id="sec-telemetrie" class="space-y-6 scroll-mt-24">

      <!-- Graphique Multi-Flux Télémétrique Moderne avec sélecteur de flux & Switcher Empilé / Unique -->
      <div class="card" id="telemetryCard">
        <header class="p-4 border-b flex flex-col lg:flex-row lg:items-center justify-between gap-3">
          <div>
            <h3 class="text-base font-semibold">Télémétrie 1 Hz & Profil de l'effort</h3>
            <p class="text-xs text-muted-foreground">Glissez sur un graphe pour lire les valeurs · molette / pincer pour zoomer · réglages dans Réglages</p>
          </div>

          <div class="flex items-center gap-3 flex-wrap">
            <!-- Réglages des graphiques : menu dépliable -->
            <details class="group">
              <summary class="inline-flex cursor-pointer select-none list-none items-center gap-1.5 rounded-lg bg-muted px-2.5 py-1.5 text-xs font-medium hover:bg-muted/70 [&::-webkit-details-marker]:hidden">
                Réglages <span class="group-open:hidden">▸</span><span class="hidden group-open:inline">▾</span>
              </summary>
              <div class="mt-2 w-72 max-w-[85vw] space-y-3 rounded-lg border bg-background p-3 text-xs shadow-md">
                <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Affichage</p>
            <!-- Sélecteur de mode d'affichage -->
            <div class="inline-flex items-center p-0.5 rounded-lg bg-muted text-xs">
              <button type="button" id="btn-layout-overlay" class="px-2.5 py-1 rounded-md font-semibold bg-background shadow-xs transition" onclick="switchTelemetryLayout('overlay')">
                Graphique unique
              </button>
              <button type="button" id="btn-layout-stacked" class="px-2.5 py-1 rounded-md font-medium text-muted-foreground hover:text-foreground transition" onclick="switchTelemetryLayout('stacked')">
                Empilé par métrique
              </button>
            </div>
                <div class="py-1 space-y-1.5">
                  <div class="flex items-center justify-between gap-2">
                    <span>Lissage des courbes</span>
                    <span id="smoothVal" class="tabular-nums text-muted-foreground">58 %</span>
                  </div>
                  <input type="range" id="rngSmooth" min="0" max="100" step="5" value="58" class="w-full accent-[#0f3ab2]" oninput="setSmoothingLvl(this.value)" aria-label="Niveau de lissage des courbes">
                  <p class="text-[10px] text-muted-foreground">0 % = données brutes · au-delà : moyenne glissante croissante (jusqu'à ~90 s à 100 %)</p>
                </div>
                <label class="flex items-center justify-between gap-2 py-1">
                  <span>Mode « tour » <span class="text-muted-foreground">(glisser pour sélectionner une portion)</span></span>
                  <input type="checkbox" id="chkTour" class="accent-[#0f3ab2]" onchange="setTourMode(this.checked)">
                </label>
                <p class="text-[10px] font-semibold uppercase tracking-wider text-muted-foreground">Graphes affichés</p>
            <div class="flex items-center gap-1.5 flex-wrap text-xs" id="streamFilters">
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-cyan-600 dark:text-cyan-400 font-semibold border border-cyan-500/20 text-[11px]">
                <input type="checkbox" id="chk-power" checked onchange="toggleDataset(0, this.checked)"> Watts
              </label>
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-indigo-500 font-semibold border border-indigo-500/20 text-[11px]">
                <input type="checkbox" id="chk-power30" checked onchange="toggleDataset(1, this.checked)"> 30s
              </label>
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-rose-500 font-semibold border border-rose-500/20 text-[11px]">
                <input type="checkbox" id="chk-hr" checked onchange="toggleDataset(2, this.checked)"> FC
              </label>
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-emerald-500 font-semibold border border-emerald-500/20 text-[11px]">
                <input type="checkbox" id="chk-spd" checked onchange="toggleDataset(3, this.checked)"> Vitesse
              </label>
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-amber-500 font-semibold border border-amber-500/20 text-[11px]">
                <input type="checkbox" id="chk-cad" checked onchange="toggleDataset(4, this.checked)"> Cadence
              </label>
              <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-slate-400 font-semibold border border-slate-500/20 text-[11px]">
                <input type="checkbox" id="chk-alt" checked onchange="toggleDataset(5, this.checked)"> Alt.
              </label>
              <?php if (!empty($gradeSeries)): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-teal-500 font-semibold border border-teal-500/20 text-[11px]">
                  <input type="checkbox" id="chk-grade" checked onchange="toggleDataset(<?= $wb ? 7 : 6 ?>, this.checked)"> Pente
                </label>
              <?php endif; ?>
              <?php if (!empty($tempSeries)): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-orange-500 font-semibold border border-orange-500/20 text-[11px]">
                  <input type="checkbox" id="chk-temp" checked onchange="toggleDataset(<?= ($wb ? 7 : 6) + (!empty($gradeSeries) ? 1 : 0) ?>, this.checked)"> Temp.
                </label>
              <?php endif; ?>
              <?php if ($wb): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-purple-500 font-semibold border border-purple-500/20 text-[11px]">
                  <input type="checkbox" id="chk-wb" checked onchange="toggleDataset(6, this.checked)"> W'bal
                </label>
              <?php endif; ?>
              <?php if (!empty($torqueSeries)): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-fuchsia-600 dark:text-fuchsia-400 font-semibold border border-fuchsia-500/20 text-[11px]">
                  <input type="checkbox" id="chk-torque" checked onchange="toggleDataset(<?= 6 + ($wb ? 1 : 0) + (!empty($gradeSeries) ? 1 : 0) + (!empty($tempSeries) ? 1 : 0) ?>, this.checked)"> Couple
                </label>
              <?php endif; ?>
              <?php if (!empty($frontGearSeries) && !empty($rearGearSeries) && !empty($cadSeries) && (($wko['gear']['mode'] ?? '') === 'teeth')): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-purple-600 dark:text-purple-400 font-semibold border border-purple-500/20 text-[11px]">
                  <input type="checkbox" id="chk-theo" onchange="toggleDataset(<?= 6 + ($wb ? 1 : 0) + (!empty($gradeSeries) ? 1 : 0) + (!empty($tempSeries) ? 1 : 0) + (!empty($torqueSeries) ? 1 : 0) ?>, this.checked)"> Vitesse théo.
                </label>
              <?php endif; ?>
              <?php if (!empty($frontGearSeries)): ?>
                <label class="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-muted/60 cursor-pointer text-lime-600 dark:text-lime-400 font-semibold border border-lime-500/20 text-[11px]">
                  <input type="checkbox" id="chk-gearcolor" onchange="toggleGearColor(this.checked)"> Plateaux
                </label>
              <?php endif; ?>
            </div>
              </div>
            </details>
          </div>
        </header>

        <section class="p-4">
          <div class="flex items-center justify-between gap-2 mb-2 text-[11px] text-muted-foreground">
            <span>Molette / pincer : zoom · Double-clic : dézoomer · Glisser : lire les valeurs (mode « tour » dans Réglages)</span>
            <span class="flex items-center gap-1 shrink-0">
              <button type="button" class="px-2 py-0.5 rounded-md border hover:bg-muted font-semibold" title="Zoom arrière (voir plus large)" onclick="zoomStep(1.4)">−</button>
              <button type="button" class="px-2 py-0.5 rounded-md border hover:bg-muted font-semibold" title="Zoom avant" onclick="zoomStep(1 / 1.4)">+</button>
              <button type="button" class="px-2 py-0.5 rounded-md border hover:bg-muted font-semibold" title="Plein écran (tourner le téléphone pour lire)" onclick="trqFsToggle('telemetryCard')"><?= ico('expand') ?></button>
              <button type="button" id="zoomReset" class="hidden shrink-0 px-2 py-0.5 rounded-md border hover:bg-muted" onclick="zoomReset()">Réinitialiser le zoom</button>
            </span>
          </div>

          <!-- 1. Conteneur Graphique Unique (Superposé) -->
          <div id="container-overlay" class="w-full">
            <div class="h-96 w-full"><canvas id="fullTelemetry"></canvas></div>
          </div>

          <!-- 2. Conteneur Graphiques Empilés par Type de Donnée (Panels Synchronisés WKO5) -->
          <div id="container-stacked" class="space-y-4 hidden w-full">
            <?php if (!empty($powerSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="power">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-cyan-600 dark:text-cyan-400 flex items-center gap-1.5">
                    <?= ico('bolt') ?> Puissance instantanée & 30s lissée (Watts)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= n($a['avg_w']) ?> W</strong> · NP: <strong><?= n($a['np']) ?> W</strong> · Pmax: <strong><?= $wval('pmax_1s', 'W') ?></strong> · Seuil FTP: <strong><?= n($ftp) ?> W</strong>
                  </span>
                </div>
                <div class="h-44 w-full"><canvas id="stkPower"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($hrSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="hr">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-rose-500 flex items-center gap-1.5">
                    <?= ico('heart') ?> Fréquence Cardiaque (bpm)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= round($a['avg_hr']) ?> bpm</strong> · Max: <strong><?= round($a['max_hr']) ?> bpm</strong> · LTHR: <strong><?= n(cfg('lthr', 172)) ?> bpm</strong>
                  </span>
                </div>
                <div class="h-36 w-full"><canvas id="stkHr"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($spdSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="spd">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-emerald-500 flex items-center gap-1.5">
                    <?= ico('gauge') ?> Vitesse (km/h)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= $wval('avg_speed') ?> km/h</strong> · Max: <strong><?= $wval('max_speed', 'km/h') ?></strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkSpd"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($cadSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="cad">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-amber-500 flex items-center gap-1.5">
                    <?= ico('refresh') ?> Cadence de pédalage (rpm)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= round($a['cadence'] ?? 0) ?> rpm</strong> · Max: <strong><?= $wval('cad_max', 'rpm') ?></strong> · Couple: <strong><?= $wval('avg_torque', 'N.m') ?></strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkCad"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($torqueSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="torque">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-fuchsia-600 dark:text-fuchsia-400 flex items-center gap-1.5">
                    <?= ico('disc') ?> Couple de pédalage (N·m)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= !empty($wko['avg_torque']) ? n($wko['avg_torque'], 1) . ' N·m' : n(round(array_sum($torqueSeries) / max(1, count($torqueSeries)), 1), 1) . ' N·m' ?></strong> · Max: <strong><?= !empty($wko['max_torque']) ? n($wko['max_torque'], 1) . ' N·m' : n(round(max($torqueSeries), 1), 1) . ' N·m' ?></strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkTorque"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($altSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="alt">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-slate-400 flex items-center gap-1.5">
                    <?= ico('mountain') ?> Altitude & Profil de dénivelé (m)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    D+ total: <strong><?= n($a['elev']) ?> m</strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkAlt"></canvas></div>
              </div>
            <?php endif; ?>
            <?php if (!empty($gradeSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="grade">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-teal-500 flex items-center gap-1.5">
                    <?= ico('trending-up') ?> Pente instantanée (%)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Max: <strong><?= number_format(max($gradeSeries), 1, ',', ' ') ?> %</strong> · Min: <strong><?= number_format(min($gradeSeries), 1, ',', ' ') ?> %</strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkGrade"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($tempSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="temp">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-orange-500 flex items-center gap-1.5">
                    <?= ico('thermometer') ?> Température extérieure (°C)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    Moy: <strong><?= number_format(array_sum($tempSeries) / count($tempSeries), 1, ',', ' ') ?> °C</strong> · Min/Max: <strong><?= min($tempSeries) ?> / <?= max($tempSeries) ?> °C</strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkTemp"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if (!empty($frontGearSeries) || !empty($rearGearSeries)): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="gear">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-lime-600 dark:text-lime-400 flex items-center gap-1.5">
                    <?= ico('gear') ?> Vitesses (dérailleurs — fichier FIT)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    <?php if (!empty($frontGearArr)): ?>Avant: <strong><?= (int)min($frontGearArr) ?>–<?= (int)max($frontGearArr) ?> dents</strong> · <?php endif ?>
                    <?php if (!empty($rearGearArr)): ?>Arrière: <strong><?= (int)min($rearGearArr) ?>–<?= (int)max($rearGearArr) ?> dents</strong> · <?php endif ?>
                    Changements: <strong><?= ($gearShifts)($frontGearAll) + ($gearShifts)($rearGearAll) ?></strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkGear"></canvas></div>
              </div>
            <?php endif; ?>

            <?php if ($wb): ?>
              <div class="border rounded-lg p-3 bg-muted/10" data-metric="wb">
                <div class="flex items-center justify-between mb-1.5 text-xs">
                  <span class="font-bold text-purple-500 flex items-center gap-1.5">
                    <?= ico('battery') ?> Batterie anaérobie W'bal (kJ)
                  </span>
                  <span class="tabular-nums text-muted-foreground text-[11px]">
                    W'bal min: <strong><?= $wval('min_wbal', 'kJ') ?> (<?= $wval('min_wbal_pct', '%') ?>)</strong> · W' initial: <strong><?= $cpm ? round($cpm['wp']/1000, 1) . ' kJ' : '20.0 kJ' ?></strong>
                  </span>
                </div>
                <div class="h-32 w-full"><canvas id="stkWb"></canvas></div>
              </div>
            <?php endif; ?>
          </div>
        
          <!-- Sélection : stats + création de tour -->
          <div id="selPanel" class="hidden mt-4 space-y-3 rounded-lg border bg-muted/40 p-3">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm">
              <span class="font-semibold tabular-nums" id="selTime"></span>
              <span class="flex flex-wrap items-center gap-1.5 text-xs" id="selStats"></span>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <input id="selLabel" class="input h-8 w-56 text-sm" maxlength="40" placeholder="Nom du tour (optionnel)">
              <label class="inline-flex items-center gap-1.5 text-xs"><input type="checkbox" id="selWork" checked> Effort <span class="text-muted-foreground">(décoché = récupération)</span></label>
              <button type="button" class="btn" data-size="sm" onclick="selCreate()">＋ Créer un tour</button>
              <button type="button" class="btn" data-size="sm" data-variant="ghost" onclick="selClear()">Effacer la sélection (Échap)</button>
            </div>
            <p class="text-xs text-destructive" id="selMsg"></p>
            <p class="text-[11px] text-muted-foreground">Vos tours remplacent l'affichage des tours automatiques ; on peut les supprimer un par un ou revenir aux tours automatiques à tout moment.</p>
          </div>
        </section>
      </div>

      </div>

      <?php if (!empty($laps)): ?>
      <div id="sec-intervalles" class="space-y-6 scroll-mt-24">

      <!-- Graphique par tour (laps appareil / intervals.icu, intervalles détectés, ou splits 1 km en course) -->
      <?php if (!empty($laps)): ?>
        <div class="card" id="lapCard">
          <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <h3 class="text-base font-semibold">Graphique par tour</h3>
              <p class="text-xs text-muted-foreground"><?= h($lapLabelN) ?> · largeur = durée · survolez une barre, cliquez pour voir la ligne du tableau</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <?php if ($lapSource === 'manual'): ?><button type="button" class="btn" data-size="sm" data-variant="outline" onclick="clearManualLaps()">↺ Tours automatiques</button><?php endif; ?>
              <div class="flex items-center gap-1 flex-wrap" id="lapMetricTabs"></div>
            </div>
          </header>
          <section class="p-4">
            <div id="lapChartBox" class="relative w-full">
              <div id="lapTip" class="pointer-events-none absolute z-10 hidden rounded-md border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-md" style="display:none"></div>
            </div>
          </section>
        </div>
      <?php endif; ?>

      <!-- Analyse des intervalles & Laps (Tableau) -->
      <?php if (!empty($laps)): ?>
      <?php
      /* Enrichissement par tour : P max, D+, régularité (écart à la moyenne des tours de
         travail, inspiration e-FORT : « Lap 1 : 328 W, Lap 7 : 269 W » se lit en un clin
         d'œil) et écart vs plan pour les séances structurées liées (cible = moyenne des
         bornes lo/hi du plan sur la fenêtre du tour). Fenêtres : indices start/end quand
         les tours en portent (FIT, détectés, personnalisés), sinon reconstruits par durée
         cumulée — les tours sont consécutifs. */
      $hasPlanPwr = !empty($planPwrLo) && !empty($planPwrHi) && (float)$ftp > 0;
      $lapExtra = [];
      try {
          $wAll = isset($S['watts']) ? clean($S['watts']) : [];
          $altAll = isset($S['altitude']) ? clean($S['altitude']) : [];
          $cum = 0;
          foreach ($laps as $li => $iv) {
              $hasIdx = isset($iv['start'], $iv['end']) && (int)$iv['end'] > (int)$iv['start'];
              $s0 = $hasIdx ? (int)$iv['start'] : $cum;
              $e0 = $hasIdx ? (int)$iv['end'] : $cum + (int)($iv['duration'] ?? 0);
              $cum = max($cum, $e0);
              $ex = [];
              $pwNz = array_filter(array_slice($wAll, $s0, max(0, $e0 - $s0)), fn($x) => $x > 0);
              $ex['pmax'] = $pwNz ? round(max($pwNz)) : null;
              $al = array_slice($altAll, $s0, max(0, $e0 - $s0));
              $dp = 0.0;
              if (count($al) > 10) { $prevA = $al[0]; for ($i = 5; $i < count($al); $i += 5) { $dz = $al[$i] - $prevA; if ($dz > 0) $dp += $dz; $prevA = $al[$i]; } }
              $ex['dplus'] = round($dp);
              if ($hasPlanPwr) {
                  $i0 = max(0, (int)floor($s0 / $step)); $i1 = min(count($planPwrLo) - 1, (int)floor($e0 / $step));
                  $tg = [];
                  for ($i = $i0; $i <= $i1; $i++) {
                      if (isset($planPwrLo[$i], $planPwrHi[$i]) && $planPwrLo[$i] !== null && $planPwrHi[$i] !== null) $tg[] = ((float)$planPwrLo[$i] + (float)$planPwrHi[$i]) / 2;
                  }
                  $ex['plan_t'] = $tg ? round(array_sum($tg) / count($tg)) : null;
                  $ex['plan_d'] = ($ex['plan_t'] && !empty($iv['avg_w'])) ? round(((float)$iv['avg_w'] - $ex['plan_t']) / $ex['plan_t'] * 100, 1) : null;
              }
              $lapExtra[$li] = $ex;
          }
          $workW = [];
          foreach ($laps as $li => $iv) if (!empty($iv['is_work']) && !empty($iv['avg_w'])) $workW[$li] = (float)$iv['avg_w'];
          if (count($workW) >= 2) {
              $meanW = array_sum($workW) / count($workW);
              foreach ($workW as $li => $aw) $lapExtra[$li]['reg'] = $meanW > 0 ? round(($aw - $meanW) / $meanW * 100, 1) : null;
          }
      } catch (Throwable $e) { $lapExtra = []; }
      ?>
        <div class="card">
          <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="text-base font-semibold">Tours & intervalles</h3>
              <p class="text-xs text-muted-foreground">L'essentiel par bloc — cliquez sur un tour pour déplier le détail (NP, FC, cadence, W'bal…)</p>
            </div>
            <div class="flex items-center gap-2">
              <button type="button" class="btn" data-size="sm" data-variant="outline" onclick="toggleAllLaps(this)">Tout déplier</button>
              <span class="badge" data-variant="secondary"><?= h($lapLabelN) ?></span>
            </div>
          </header>
          <section class="p-0">
            <?php foreach ($laps as $li => $iv): $lx = $lapExtra[$li] ?? []; $ivW = !empty($iv['is_work']); ?>
            <details class="lap-details border-b last:border-0 <?= $ivW ? 'bg-primary/5' : '' ?>" data-lap="<?= (int)($iv['id'] ?? 0) ?>">
              <summary class="block px-3 py-2 cursor-pointer select-none list-none hover:bg-muted/50 [&::-webkit-details-marker]:hidden sm:flex sm:items-center sm:gap-x-2 sm:px-3 sm:py-1.5">
                <div class="flex flex-1 items-center gap-x-2">
                  <span class="w-6 shrink-0 text-[11px] font-bold tabular-nums text-muted-foreground"><?= $iv['id'] ?? 1 ?></span>
                  <span class="badge text-[10px] <?= $ivW ? 'bg-primary/15 text-primary font-semibold' : '' ?>" data-variant="<?= $ivW ? 'outline' : 'secondary' ?>"><?= !empty($iv['label']) ? h($iv['label']) : ($ivW ? 'Effort' : 'Récup') ?></span>
                  <span class="w-12 shrink-0 text-[11px] tabular-nums text-muted-foreground"><?= fmt_dur($iv['duration'] ?? 0) ?></span>
                  <span class="w-16 shrink-0 text-sm font-semibold tabular-nums leading-none <?= $ivW ? 'text-cyan-600 dark:text-cyan-400' : 'text-muted-foreground' ?>"><?= !empty($iv['avg_w']) ? n($iv['avg_w']) . '<span class="ml-0.5 text-[10px] font-medium">W</span>' : '–' ?></span>
                  <span class="badge text-[10px] hidden sm:inline-flex" data-variant="outline"><?= h($iv['zone'] ?? 'Z1') ?></span>
                  <span class="ml-auto hidden sm:flex items-center gap-x-1.5 shrink-0">
                    <?php if (!empty($lx['dplus'])): ?><span class="text-[11px] tabular-nums text-muted-foreground"><?= ico('mountain', 'size-3') ?> +<?= n((float)$lx['dplus']) ?> m</span><?php endif; ?>
                    <?php if (isset($lx['reg'])): $ar = abs((float)$lx['reg']); ?>
                    <span class="badge text-[10px] <?= $ar <= 3 ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($ar <= 7 ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400' : 'bg-red-500/15 text-red-600 dark:text-red-400') ?>" title="Écart à la moyenne des tours de travail"><?= $lx['reg'] > 0 ? '+' : '' ?><?= n((float)$lx['reg'], 1) ?> %</span>
                    <?php endif; ?>
                    <?php if ($hasPlanPwr && isset($lx['plan_d'])): $pd = (float)$lx['plan_d']; $ad = abs($pd); ?>
                    <span class="badge text-[10px] <?= $ad <= 3 ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($ad <= 7 ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400' : 'bg-red-500/15 text-red-600 dark:text-red-400') ?>" title="Écart vs cible du plan lié">Plan <?= $pd > 0 ? '+' : '' ?><?= n($pd, 1) ?> %</span>
                    <?php endif; ?>
                    <?php if ($lapSource === 'manual'): ?><button type="button" class="btn" data-size="icon-sm" data-variant="ghost" title="Supprimer ce tour" aria-label="Supprimer ce tour" onclick="event.preventDefault(); deleteLap(<?= (int)$iv['id'] ?>)"><?= ico('trash') ?></button><?php endif; ?>
                    <svg class="lap-chev shrink-0 text-muted-foreground transition-transform" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
                  </span>
                  <svg class="lap-chev ml-auto shrink-0 text-muted-foreground transition-transform sm:hidden" xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
                </div>
                <div class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-0.5 pl-8 text-[11px] text-muted-foreground sm:hidden">
                  <span class="badge text-[10px]" data-variant="outline"><?= h($iv['zone'] ?? 'Z1') ?></span>
                  <?php if (!empty($lx['dplus'])): ?><span class="tabular-nums"><?= ico('mountain', 'size-3') ?> +<?= n((float)$lx['dplus']) ?> m</span><?php endif; ?>
                  <?php if (isset($lx['reg'])): $ar = abs((float)$lx['reg']); ?>
                  <span class="badge text-[10px] <?= $ar <= 3 ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($ar <= 7 ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400' : 'bg-red-500/15 text-red-600 dark:text-red-400') ?>" title="Écart à la moyenne des tours de travail"><?= $lx['reg'] > 0 ? '+' : '' ?><?= n((float)$lx['reg'], 1) ?> %</span>
                  <?php endif; ?>
                  <?php if ($hasPlanPwr && isset($lx['plan_d'])): $pd = (float)$lx['plan_d']; $ad = abs($pd); ?>
                  <span class="badge text-[10px] <?= $ad <= 3 ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400' : ($ad <= 7 ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400' : 'bg-red-500/15 text-red-600 dark:text-red-400') ?>" title="Écart vs cible du plan lié">Plan <?= $pd > 0 ? '+' : '' ?><?= n($pd, 1) ?> %</span>
                  <?php endif; ?>
                  <?php if ($lapSource === 'manual'): ?><button type="button" class="btn -my-1" data-size="icon-sm" data-variant="ghost" title="Supprimer ce tour" aria-label="Supprimer ce tour" onclick="event.preventDefault(); deleteLap(<?= (int)$iv['id'] ?>)"><?= ico('trash') ?></button><?php endif; ?>
                </div>
              </summary>
              <div class="grid grid-cols-2 gap-2 border-t bg-muted/30 p-3 sm:grid-cols-4 lg:grid-cols-6">
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">Distance</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['distance']) ? n($iv['distance'] / 1000, 2) . ' km' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">P Max</p><p class="text-sm font-semibold tabular-nums"><?= !empty($lx['pmax']) ? n($lx['pmax']) . ' W' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">NP</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['np']) ? n($iv['np']) . ' W' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">IF</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['if_']) ? n($iv['if_'], 2) : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">VI</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['vi']) ? n($iv['vi'], 2) : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">EF</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['ef']) ? n($iv['ef'], 2) : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">FC moy.</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['avg_hr']) ? round($iv['avg_hr']) . ' bpm' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">FC max</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['max_hr']) ? round($iv['max_hr']) . ' bpm' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">Cadence</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['cadence']) ? round($iv['cadence']) . ' rpm' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">Vitesse</p><p class="text-sm font-semibold tabular-nums"><?= !empty($iv['avg_speed']) ? n($iv['avg_speed'], 1) . ' km/h' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">W'bal min</p><p class="text-sm font-semibold tabular-nums text-purple-500"><?= isset($iv['min_wbal']) ? $iv['min_wbal'] . ' kJ' : '–' ?></p></div>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">Énergie</p><p class="text-sm font-semibold tabular-nums"><?= n($iv['kj'] ?? 0) ?> kJ</p></div>
                <?php if ($hasPlanPwr && !empty($lx['plan_t'])): ?>
                <div class="rounded-lg border bg-background p-2"><p class="text-[10px] font-medium uppercase tracking-wider text-muted-foreground">Cible plan</p><p class="text-sm font-semibold tabular-nums"><?= n((float)$lx['plan_t']) ?> W</p></div>
                <?php endif; ?>
              </div>
            </details>
            <?php endforeach; ?>
          </section>
        </div>
      <?php endif; ?>

      <?php /* Secteurs de côtes (V3) : détection à l'affichage depuis les courbes (pente lissée
         > 4 %, ≥ 60 s) — rien à synchroniser. Yield = D+ / énergie (m par kJ dépensé). */
      try { $climbSectors = (!empty($S['grade']) || !empty($S['altitude'])) ? climb_sectors($S) : []; } catch (Throwable $e) { $climbSectors = []; }
      /* Terrain vallonné doux (rouleurs 2,5-3,5 %) : rien à 4 %/60 s → on élargit à 3 %/45 s,
         sinon la card disparaissait complètement sur des séances qui montent pourtant 500 m. */
      $climbThr = 4; $climbMin = 60;
      if (!$climbSectors && !empty($S['altitude'])) {
          try { $climbSectors = climb_sectors($S, 3.0, 45); $climbThr = 3; $climbMin = 45; } catch (Throwable $e) { $climbSectors = []; }
      }
      if ($climbSectors): ?>
        <div class="card">
          <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <h3 class="text-base font-semibold"><?= ico('mountain') ?> Secteurs de côtes</h3>
              <p class="text-xs text-muted-foreground"><?= count($climbSectors) ?> montée(s) de plus de <?= $climbMin ?> s à plus de <?= $climbThr ?> % détectée(s) automatiquement · yield = D+ ÷ énergie (m/kJ)</p>
            </div>
            <span class="badge" data-variant="secondary">Détection auto</span>
          </header>
          <section class="p-0">
            <div class="table-container border-0 rounded-none">
              <table class="table">
                <thead>
                  <tr>
                    <th>À</th>
                    <th>Durée</th>
                    <th>Pente moy.</th>
                    <th>D+</th>
                    <th>Énergie</th>
                    <th>Yield</th>
                    <th>P moy</th>
                    <th>FC moy</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($climbSectors as $csi => $cs):
                      $csYield = $cs['yield'];
                      $csYCls = $csYield === null ? '' : ($csYield >= 8 ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30'
                                                          : ($csYield >= 5 ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30'
                                                                          : 'bg-rose-500/15 text-rose-600 dark:text-rose-400 border border-rose-500/30'));
                  ?>
                  <tr>
                    <td class="font-medium tabular-nums"><?= fmt_dur((int)$cs['t0']) ?></td>
                    <td class="tabular-nums"><?= fmt_dur((int)$cs['dur']) ?></td>
                    <td class="tabular-nums"><?= n($cs['grade'], 1) ?> %</td>
                    <td class="tabular-nums">+<?= n((float)$cs['dplus']) ?> m</td>
                    <td class="tabular-nums"><?= n((float)$cs['kj']) ?> kJ</td>
                    <td><?= $csYield !== null ? '<span class="badge ' . $csYCls . '">' . n($csYield, 2) . ' m/kJ</span>' : '–' ?></td>
                    <td class="tabular-nums"><?= $cs['p'] !== null ? n((float)$cs['p']) . ' W' : '–' ?></td>
                    <td class="tabular-nums"><?= $cs['hr'] !== null ? n((float)$cs['hr']) . ' bpm' : '–' ?></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
          <footer class="border-t px-4 py-3 text-[11px] leading-relaxed text-muted-foreground">
            Le <strong>yield</strong> (m/kJ) mesure combien de mètres tu grimpes pour chaque kilojoule dépensé : un yield élevé et régulier entre les côtes = montée efficace (allure régulière, pas d'attaque inutile). Un yield faible sur une côte courte indique souvent un démarrage trop violent. Calculé à l'affichage depuis les courbes — aucune synchronisation nécessaire.
          </footer>
        </div>
      <?php endif; ?>

      </div>
      <?php endif; ?>

      <div id="sec-analyses" class="space-y-6 scroll-mt-24">

      <!-- Grille Télémétrique Approfondie WKO5 (Protégée contre tout Undefined array key) -->
      <div class="grid md:grid-cols-2 lg:grid-cols-4 gap-4">
        <!-- Bloc Puissance WKO5 -->
        <div class="card p-4 space-y-3">
          <div class="text-xs font-bold uppercase tracking-wider text-cyan-600 dark:text-cyan-400 flex items-center justify-between">
            <span><?= ico('bolt') ?> Puissance & Anaérobie</span>
            <span>1 Hz</span>
          </div>
          <div class="space-y-2 text-xs">
            <div class="flex justify-between">
              <span class="text-muted-foreground">Pmax (1s / 5s)</span>
              <span class="font-bold tabular-nums"><?= $wval('pmax_1s', 'W') ?> / <?= $wval('pmax_5s', 'W') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Pmax 1 min / 5 min</span>
              <span class="font-bold tabular-nums"><?= $wval('pmax_1m', 'W') ?> / <?= $wval('pmax_5m', 'W') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Travail au-dessus FTP</span>
              <span class="font-bold tabular-nums text-amber-500"><?= $wval('work_above_ftp', 'kJ') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Temps au-dessus FTP</span>
              <span class="font-bold tabular-nums"><?= !empty($wko['time_above_ftp']) ? fmt_dur((int)$wko['time_above_ftp']) : '–' ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Allumettes brûlées (>120%)</span>
              <span class="font-bold tabular-nums"><?= $wko['matches_burned'] ?? 0 ?> allumette(s)</span>
            </div>
          </div>
        </div>

        <!-- Bloc W'bal Batterie -->
        <div class="card p-4 space-y-3">
          <div class="text-xs font-bold uppercase tracking-wider text-purple-500 flex items-center justify-between">
            <span><?= ico('battery') ?> Réserve W'bal</span>
            <span>Skiba</span>
          </div>
          <div class="space-y-2 text-xs">
            <div class="flex justify-between">
              <span class="text-muted-foreground">W'bal min atteint</span>
              <span class="font-bold tabular-nums text-purple-600 dark:text-purple-400">
                <?= $wval('min_wbal', 'kJ') ?>
              </span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Batterie restante minimale</span>
              <span class="font-bold tabular-nums">
                <?= !empty($wko['min_wbal_pct']) ? ($wko['min_wbal_pct'] < 20 ? '<span class="text-red-500 font-bold">' . $wko['min_wbal_pct'] . '%</span>' : $wko['min_wbal_pct'] . '%') : '–' ?>
              </span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Capacité W' initiale</span>
              <span class="font-bold tabular-nums"><?= $cpm ? round($cpm['wp'] / 1000, 1) . ' kJ' : '20.0 kJ' ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Puissance Critique (CP)</span>
              <span class="font-bold tabular-nums"><?= $cpm ? round($cpm['cp']) . ' W' : n($ftp) . ' W' ?></span>
            </div>
          </div>
        </div>

        <!-- Bloc Pédalage & Vitesse -->
        <div class="card p-4 space-y-3">
          <div class="text-xs font-bold uppercase tracking-wider text-emerald-500 flex items-center justify-between">
            <span><?= ico('gauge') ?> Vitesse & Pédalage</span>
            <span>Télémétrie</span>
          </div>
          <div class="space-y-2 text-xs">
            <div class="flex justify-between">
              <span class="text-muted-foreground">Vitesse Moy. / Max</span>
              <span class="font-bold tabular-nums"><?= $wval('avg_speed') ?> / <?= $wval('max_speed', 'km/h') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Cadence Moy. / Max</span>
              <span class="font-bold tabular-nums"><?= $a['cadence'] ? round($a['cadence']) : '–' ?> / <?= $wval('cad_max', 'rpm') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Tours de pédale totaux</span>
              <span class="font-bold tabular-nums"><?= !empty($wko['total_revs']) ? n($wko['total_revs']) : '–' ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Couple moyen (Torque)</span>
              <span class="font-bold tabular-nums"><?= $wval('avg_torque', 'N.m') ?></span>
            </div>
          </div>
        </div>

        <!-- Bloc Cardio & Découplage -->
        <div class="card p-4 space-y-3">
          <div class="text-xs font-bold uppercase tracking-wider text-rose-500 flex items-center justify-between">
            <span><?= ico('heart') ?> Cardio & Efficacité</span>
            <span>Physiologie</span>
          </div>
          <div class="space-y-2 text-xs">
            <div class="flex justify-between">
              <span class="text-muted-foreground">% LTHR</span>
              <span class="font-bold tabular-nums"><?= $wval('pct_lthr', '%') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">% FC Max</span>
              <span class="font-bold tabular-nums"><?= $wval('pct_max_hr', '%') ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Facteur d'Efficacité (EF)</span>
              <span class="font-bold tabular-nums"><?= n($a['ef'], 2) ?></span>
            </div>
            <div class="flex justify-between">
              <span class="text-muted-foreground">Découplage Pw:HR (Drift)</span>
              <span class="font-bold tabular-nums"><?= $a['decoupling'] !== null ? n($a['decoupling'], 1) . ' %' : '–' ?></span>
            </div>
          </div>
        </div>
      </div>

      <!-- Graphiques Puissance/FC & Dérive Puissance-FC -->
      <?php if (!empty($powerSeries) && !empty($hrSeries)):
          $pfcRatio = !empty($a['avg_w']) && !empty($a['avg_hr']) && (float)$a['avg_hr'] > 0
              ? number_format((float)$a['avg_w'] / (float)$a['avg_hr'], 2, '.', '')
              : null;
          $pfcDecoupling = $a['decoupling'] !== null ? number_format((float)$a['decoupling'], 1, '.', '') : null;
          $pfcLag = $wko['hr_lag'] ?? null;
          $pfcZ2 = $wko['z2_ratio'] ?? null;
          /* Récupération cardiaque : chute bpm/min après le dernier vrai effort (fin de sortie).
             Repères : >= 18 bpm/min bon signe (vert), 10–18 correct (ambre), < 10 lent (rouge). */
          $pfcRec = $wko['hr_recovery'] ?? null;
          $pfcRecRate = is_array($pfcRec) ? (float)($pfcRec['rate'] ?? 0) : null;
          $pfcRecCls = $pfcRecRate === null ? '' : ($pfcRecRate >= 18 ? 'text-emerald-600 dark:text-emerald-400' : ($pfcRecRate >= 10 ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400'));
      ?>
      <div class="grid lg:grid-cols-2 gap-6" id="pfcAnalyticsSection">
        <!-- 1. Puissance / FC dans le temps -->
        <div class="card" id="pfcCard">
          <header class="p-4 border-b">
            <h3 class="text-base font-semibold">Puissance/FC</h3>
            <div class="mt-1.5 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
              <?php if ($pfcRatio !== null): ?>
                <span>Rapport <strong class="text-foreground tabular-nums"><?= h($pfcRatio) ?></strong></span>
              <?php endif; ?>
              <?php if ($pfcDecoupling !== null): ?>
                <span>Découplage <strong class="text-foreground tabular-nums"><?= h($pfcDecoupling) ?>%</strong></span>
              <?php endif; ?>
              <?php if ($pfcLag !== null): ?>
                <span>Retard de FC <strong class="text-foreground tabular-nums"><?= (int)$pfcLag ?>s</strong></span>
              <?php endif; ?>
              <?php if ($pfcRecRate !== null): ?>
                <span>Récup FC <strong class="tabular-nums <?= $pfcRecCls ?>"><?= $pfcRecRate > 0 ? '−' . n($pfcRecRate, 1) : '0' ?> bpm/min</strong><?php if ($pfcRecRate > 0 && !empty($pfcRec['fc_end'])): ?> <span class="text-muted-foreground">(FC <?= (int)$pfcRec['fc_end'] ?>→<?= (int)$pfcRec['fc_end'] - (int)$pfcRec['bpm'] ?> en <?= (int)$pfcRec['after'] ?> s)</span><?php elseif ($pfcRecRate <= 0): ?> <span class="text-muted-foreground">(FC ne redescend pas — enregistre 2-3 min de refroidissement)</span><?php endif; ?></span>
              <?php endif; ?>
            </div>
            <?php if ($pfcZ2 !== null): ?>
              <div class="mt-1 text-center text-xs text-muted-foreground">
                Z2 <strong class="text-foreground tabular-nums"><?= h($pfcZ2) ?></strong>
              </div>
            <?php endif; ?>
          </header>
          <section class="p-4">
            <div class="flex justify-end"><button type="button" class="px-2 py-0.5 mb-1 rounded-md border text-[11px] hover:bg-muted" onclick="trqFsToggle('pfcCard')" title="Graphique en pleine page"><?= ico('expand') ?> Plein écran</button></div>
            <div class="h-64"><canvas id="chartPowerHrTime"></canvas></div>
          </section>
        </div>

        <!-- 2. Dérive puissance-FC (Premier vs Deuxième Moitié) -->
        <div class="card" id="driftCard">
          <header class="p-4 border-b text-center">
            <h3 class="text-base font-semibold text-left">Dérive puissance-FC</h3>
            <p class="mt-1 text-xs font-semibold">
              <span style="color:#a855f7;">Premier</span>
              <span class="text-muted-foreground"> vs. </span>
              <span style="color:#ef4444;">Deuxième Moitié</span>
            </p>
          </header>
          <section class="p-4">
            <div class="flex justify-end"><button type="button" class="px-2 py-0.5 mb-1 rounded-md border text-[11px] hover:bg-muted" onclick="trqFsToggle('driftCard')" title="Graphique en pleine page"><?= ico('expand') ?> Plein écran</button></div>
            <div class="h-64"><canvas id="chartPowerHrDrift"></canvas></div>
          </section>
        </div>
      </div>

      <script>
      (function () {
      const gradeData = <?= json_encode($gradeSeries) ?>;
    const tempData = <?= json_encode($tempSeries) ?>;
        const pArr = <?= json_encode($powerSeries) ?>;
        const hArr = <?= json_encode($hrSeries) ?>;
        const dtSec = <?= (int)$step ?>;
        const n = Math.min(pArr.length, hArr.length);
        if (n < 6) return;

        const pairs = [];
        for (let i = 0; i < n; i++) {
          const w = Number(pArr[i]);
          const hr = Number(hArr[i]);
          if (w > 0 && hr > 30) {
            pairs.push({ min: Number(((i * dtSec) / 60).toFixed(1)), w, hr, ratio: Number((w / hr).toFixed(2)) });
          }
        }
        if (pairs.length < 6) return;

        const bucketStep = Math.max(1, Math.ceil(pairs.length / 90));
        const sampled = [];
        for (let i = 0; i < pairs.length; i += bucketStep) {
          const chunk = pairs.slice(i, i + bucketStep);
          const avgMin = chunk.reduce((s, x) => s + x.min, 0) / chunk.length;
          const avgW = chunk.reduce((s, x) => s + x.w, 0) / chunk.length;
          const avgHr = chunk.reduce((s, x) => s + x.hr, 0) / chunk.length;
          const avgRatio = avgW / avgHr;
          sampled.push({
            min: Number(avgMin.toFixed(1)),
            w: Number(avgW.toFixed(0)),
            hr: Number(avgHr.toFixed(0)),
            ratio: Number(avgRatio.toFixed(2))
          });
        }

        const midIdx = Math.floor(sampled.length / 2);
        const firstHalf = sampled.slice(0, midIdx);
        const secondHalf = sampled.slice(midIdx);

        function linReg(pts) {
          if (pts.length < 2) return [];
          let sx = 0, sy = 0, sxy = 0, sxx = 0;
          for (const p of pts) {
            sx += p.x; sy += p.y; sxy += p.x * p.y; sxx += p.x * p.x;
          }
          const den = pts.length * sxx - sx * sx;
          if (den === 0) return [];
          const m = (pts.length * sxy - sx * sy) / den;
          const b = (sy - m * sx) / pts.length;
          const xs = pts.map(p => p.x);
          const minX = Math.min(...xs), maxX = Math.max(...xs);
          return [{ x: minX, y: m * minX + b }, { x: maxX, y: m * maxX + b }];
        }

        const purpleStyle = {
          backgroundColor: 'rgba(168, 85, 247, 0.22)',
          borderColor: '#a855f7',
          borderWidth: 1.5,
          pointRadius: 3.5
        };
        const redStyle = {
          backgroundColor: 'rgba(239, 68, 68, 0.22)',
          borderColor: '#ef4444',
          borderWidth: 1.5,
          pointRadius: 3.5
        };

        const r1 = firstHalf.map(p => ({ x: p.min, y: p.ratio }));
        const r2 = secondHalf.map(p => ({ x: p.min, y: p.ratio }));
        const trendAll = linReg([...r1, ...r2]);

        const elTime = document.getElementById('chartPowerHrTime');
        if (elTime) {
          new Chart(elTime, {
            type: 'scatter',
            data: {
              datasets: [
                { label: '1re moitié', data: r1, ...purpleStyle },
                { label: '2e moitié', data: r2, ...redStyle },
                ...(trendAll.length ? [{
                  type: 'line',
                  label: 'Tendance',
                  data: trendAll,
                  borderColor: '#2563eb',
                  borderWidth: 2,
                  borderDash: [4, 4],
                  pointRadius: 0,
                  fill: false
                }] : [])
              ]
            },
            options: {
              maintainAspectRatio: false,
              plugins: { legend: { display: false } },
              scales: {
                x: {
                  type: 'linear',
                  ticks: { callback: v => `${Math.round(v)}m`, maxTicksLimit: 8 }
                },
                y: {
                  position: 'right',
                  ticks: { callback: v => Number(v).toFixed(1).replace('.', ',') }
                }
              }
            }
          });
        }

        const d1 = firstHalf.map(p => ({ x: p.w, y: p.hr }));
        const d2 = secondHalf.map(p => ({ x: p.w, y: p.hr }));
        const line1 = linReg(d1);
        const line2 = linReg(d2);

        const elDrift = document.getElementById('chartPowerHrDrift');
        if (elDrift) {
          new Chart(elDrift, {
            type: 'scatter',
            data: {
              datasets: [
                { label: 'Premier', data: d1, ...purpleStyle },
                { label: 'Deuxième Moitié', data: d2, ...redStyle },
                ...(line1.length ? [{
                  type: 'line',
                  label: 'Premier (tendance)',
                  data: line1,
                  borderColor: '#a855f7',
                  borderWidth: 2,
                  borderDash: [4, 4],
                  pointRadius: 0,
                  fill: false
                }] : []),
                ...(line2.length ? [{
                  type: 'line',
                  label: 'Deuxième Moitié (tendance)',
                  data: line2,
                  borderColor: '#ef4444',
                  borderWidth: 2,
                  borderDash: [4, 4],
                  pointRadius: 0,
                  fill: false
                }] : [])
              ]
            },
            options: {
              maintainAspectRatio: false,
              plugins: { legend: { display: false } },
              scales: {
                x: {
                  type: 'linear',
                  ticks: { callback: v => `${Math.round(v)}w`, maxTicksLimit: 8 }
                },
                y: {
                  position: 'right'
                }
              }
            }
          });
        }
      })();
      </script>
      <?php endif; ?>
      </div>

      <div id="sec-distributions" class="space-y-6 scroll-mt-24">

      <!-- FTP estimée par la séance -->
      <?php if ($ftpUseful): ?>
      <div class="card">
        <section class="p-4 flex flex-wrap items-center justify-between gap-3">
          <div class="min-w-0">
            <h3 class="text-base font-semibold"><?= ico('target') ?> <?= t('FTP estimée') ?> : <span class="text-primary"><?= n($ftpEst) ?> W</span>
              <?php if ($newRec20): ?><span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 ml-1"><?= t('Nouveau record 20 min') ?></span><?php endif; ?>
            </h3>
            <p class="text-xs text-muted-foreground">
              <?= $ftpSrc === '60' ? t('meilleure puissance 60 min') . ' : ' . n(round((float)($workoutMmp[3600] ?? pr_best_mean($rawWatts, 3600)))) . ' W' : t('meilleure puissance 20 min') . ' : ' . n(round((float)($workoutMmp[1200] ?? $best20))) . ' W × 95 %' ?>
              · <?= t('FTP actuelle') ?> : <?= $curFtp > 0 ? n($curFtp, 0) . ' W' : t('non configurée') ?>
            </p>
          </div>
          <div class="flex items-center gap-2">
            <?php if ($ftpSuggest): ?>
              <form method="post" action="?p=activity">
                <input type="hidden" name="ftp_adopt" value="1">
                <input type="hidden" name="ftp_val" value="<?= $ftpEst ?>">
                <input type="hidden" name="act_id" value="<?= h((string)$a['id']) ?>">
                <button class="btn" data-size="sm" type="submit"><?= t('Adopter cette FTP') ?></button>
              </form>
            <?php elseif ($curFtp > 0): ?>
              <span class="badge bg-emerald-500/15 text-emerald-600 dark:text-emerald-400">✓ <?= t('cohérente avec ta FTP actuelle') ?></span>
            <?php endif; ?>
          </div>
        </section>
      </div>
      <?php endif; ?>

      <!-- Graphique PDC de la séance vs Meilleure PDC 90j de la saison -->
      <div class="grid lg:grid-cols-2 gap-6">
        <div class="card" id="mmpCard">
          <header class="p-4 border-b">
            <h3 class="text-base font-semibold">MMP de la séance vs Record 90 jours</h3>
            <p class="text-xs text-muted-foreground">Comparaison de vos meilleurs efforts de la séance face à votre enveloppe de saison</p>
          </header>
          <section class="p-4">
            <div class="flex justify-end"><button type="button" class="px-2 py-0.5 mb-1 rounded-md border text-[11px] hover:bg-muted" onclick="trqFsToggle('mmpCard')" title="Graphique en pleine page"><?= ico('expand') ?> Plein écran</button></div>
            <div class="h-64"><canvas id="mmpCompare"></canvas></div>
          </section>
        </div>

        <!-- Zones de puissance & Polarisation -->
        <div class="card" id="zonesCard">
          <header class="p-4 border-b flex items-center justify-between">
            <div>
              <h3 class="text-base font-semibold">Distribution temporelle des zones (Coggan)</h3>
              <p class="text-xs text-muted-foreground">Temps passé dans chaque zone d'entraînement</p>
            </div>
            <?php if (!empty($wko['polarization']['low'])): ?>
              <span class="text-[11px] text-muted-foreground">
                Basse: <?= $wko['polarization']['low'] ?>% · Moy: <?= $wko['polarization']['mid'] ?>% · Haute: <?= $wko['polarization']['high'] ?>%
              </span>
            <?php endif; ?>
          </header>
          <section class="p-4">
            <div class="flex justify-end"><button type="button" class="px-2 py-0.5 mb-1 rounded-md border text-[11px] hover:bg-muted" onclick="trqFsToggle('zonesCard')" title="Graphique en pleine page"><?= ico('expand') ?> Plein écran</button></div>
            <div class="h-64"><canvas id="zonesChart"></canvas></div>
          </section>
        </div>
      </div>

<!-- Histogrammes de distribution en pic par type de donnée -->
      <?php $peaks = !empty($S) ? peak_histograms($S, (float)$ftp) : []; ?>
      <?php if (array_filter($peaks)): ?>
      <div class="card" id="peakHistCard">
        <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">Distribution en pic par type de données</h3>
            <p class="text-xs text-muted-foreground">Temps passé (MM:SS) dans chaque plage de valeurs au cours de la séance</p>
          </div>
          <span class="badge" data-variant="secondary">Histogrammes 1 Hz</span>
        </header>
        <section class="p-4">
          <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
            <?php
            $peakMeta = [
                'power'   => ['title' => 'Puissance', 'color' => '#8b5cf6', 'unit' => 'W',    'dec' => 0],
                'torque'  => ['title' => 'Couple',    'color' => '#c026d3', 'unit' => 'N.m',  'dec' => 0],
                'hr'      => ['title' => 'FC',        'color' => '#be3a68', 'unit' => 'bpm',  'dec' => 0],
                'speed'   => ['title' => 'Vitesse',   'color' => '#4db6ac', 'unit' => 'km/h', 'dec' => 1],
                'cadence' => ['title' => 'Cadence',   'color' => '#c8963e', 'unit' => 'rpm',  'dec' => 0],
                'grade'   => ['title' => 'Pente',     'color' => '#14b8a6', 'unit' => '%',    'dec' => 1],
            ];
            foreach ($peakMeta as $key => $meta):
                if (empty($peaks[$key])) continue;
            ?>
              <div class="rounded-lg border bg-muted/15 p-3">
                <div class="text-center text-xs font-semibold mb-2"><?= h($meta['title']) ?></div>
                <div class="h-52 w-full"><canvas id="peakHist_<?= $key ?>"></canvas></div>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      </div>

      <script>
      (function () {
        const PEAKS = <?= json_encode($peaks) ?>;
        const META = <?= json_encode($peakMeta) ?>;
        const dark = document.documentElement.classList.contains('dark');
        const gridCol = dark ? 'rgba(148,163,184,0.14)' : 'rgba(100,116,139,0.18)';
        const txtCol = dark ? '#9ca3af' : '#64748b';

        const fmtMmSs = sec => {
          sec = Math.max(0, Math.round(sec));
          const h = Math.floor(sec / 3600);
          const m = Math.floor((sec % 3600) / 60);
          const s = sec % 60;
          if (h > 0) return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
          return `${m}:${String(s).padStart(2, '0')}`;
        };

        Object.keys(META).forEach(key => {
          const d = PEAKS[key];
          const m = META[key];
          const el = document.getElementById('peakHist_' + key);
          if (!d || !el) return;

          const fmtVal = v => m.dec > 0 ? Number(v).toFixed(m.dec) : String(Math.round(v));
          const xLabels = d.labels.map(pair => fmtVal(pair[0]));
          const ranges = d.labels.map(pair => `${fmtVal(pair[0])} – ${fmtVal(pair[1])} ${m.unit}`);

          new Chart(el, {
            type: 'bar',
            data: {
              labels: xLabels,
              datasets: [{
                label: m.title,
                data: d.sec,
                backgroundColor: m.color,
                borderWidth: 0,
                borderRadius: 1,
                barPercentage: 0.92,
                categoryPercentage: 0.94
              }]
            },
            options: {
              maintainAspectRatio: false,
              animation: false,
              plugins: {
                legend: { display: false },
                tooltip: {
                  callbacks: {
                    title: items => items[0] ? `${m.title} : ${ranges[items[0].dataIndex]}` : '',
                    label: ctx => ` Durée : ${fmtMmSs(ctx.parsed.y)} (${ctx.parsed.y}s)`
                  }
                }
              },
              scales: {
                x: {
                  grid: { display: false },
                  ticks: { color: txtCol, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 11 }
                },
                y: {
                  beginAtZero: true,
                  grid: { display: false },
                  ticks: {
                    color: txtCol,
                    font: { size: 10 },
                    maxTicksLimit: 6,
                    callback: v => fmtMmSs(v)
                  }
                }
              }
            }
          });
        });
      })();
      </script>
      <?php endif; ?>
      </div>

    </div>

    <script>
    const powerData = <?= json_encode($powerSeries) ?>;
    const power30Data = <?= json_encode($power30Series) ?>;
    const hrData = <?= json_encode($hrSeries) ?>;
    const spdData = <?= json_encode($spdSeries) ?>;
    const cadData = <?= json_encode($cadSeries) ?>;
    const altData = <?= json_encode($altSeries) ?>;
    const wbData = <?= json_encode($wb ?: []) ?>;
    const gradeData = <?= json_encode($gradeSeries ?? []) ?>;
    const tempData = <?= json_encode($tempSeries ?? []) ?>;
    const torqueData = <?= json_encode($torqueSeries ?? []) ?>;
    const gearFrontData = <?= json_encode($frontGearSeries ?? []) ?>;
    const gearRearData = <?= json_encode($rearGearSeries ?? []) ?>;
    /* Vitesse théorique (km/h) = (dents avant / dents arrière) × circonférence roue (m) × cadence (rpm) × 60/1000.
       Comparée à la vitesse réelle (dataset « Vitesse ») : le fossé entre les deux montre quand tu mouline
       en chaîne croisée, roues libres, ou quand le capteur vitesse diverge du braquet engagé.
       Uniquement en mode « dents » : en mode « index », 2/6 n'est pas un ratio mais deux positions. */
    const wheelCirc = <?= json_encode((float)(cfg('wheel_circ', 2.105) ?: 2.105)) ?>;
    const gearTeethMode = <?= json_encode((($wko['gear']['mode'] ?? '') === 'teeth')) ?>;
    const theoSpeedData = (gearTeethMode && gearFrontData.length && gearRearData.length) ? gearFrontData.map((f, i) => {
        const r = gearRearData[i] ?? 0, c = cadData[i] ?? 0;
        return (f > 0 && r > 0 && c > 0) ? +(f / r * wheelCirc * c * 0.06).toFixed(1) : null;
    }) : [];
    const step = <?= $step ?>;
    const ftpValue = <?= (float)$ftp ?>;

    /* ---------- Plan prévu (séance structurée liée) : bande grise très légère derrière la courbe ----------
       Deux séries (borne basse / borne haute) remplies entre elles ; les rampes donnent une seule ligne. */
    const planPwrLo = <?= json_encode($planPwrLo) ?>;
    const planPwrHi = <?= json_encode($planPwrHi) ?>;
    const planHrLo = <?= json_encode($planHrLo) ?>;
    const planHrHi = <?= json_encode($planHrHi) ?>;
    const planBand = (lo, hi, yId) => {
        if (!lo.length || !hi.length) return [];
        const base = { pointRadius: 0, borderWidth: 1, borderDash: [6, 4], tension: 0, spanGaps: true, plan: true };
        const ax = yId ? { yAxisID: yId } : {};
        return [
            { ...base, ...ax, label: 'Plan prévu (min)', data: lo, borderColor: 'rgba(148, 163, 184, 0.45)', fill: false },
            { ...base, ...ax, label: 'Plan prévu (max)', data: hi, borderColor: 'rgba(148, 163, 184, 0.55)', backgroundColor: 'rgba(148, 163, 184, 0.13)', fill: '-1' },
        ];
    };

    const baseSeries = [powerData, hrData, spdData, altData, cadData].find(s => s.length) || [];
    const labels = baseSeries.map((_, i) => (i * step / 60).toFixed(0) + ' min');

    /* ---------- Bandes de zone (traits colorés sous les courbes) ----------
       Affichées uniquement si les seuils existent dans Paramètres :
       Puissance -> 7 zones Coggan en % de FTP (même couleur que zoneColor),
       FC -> 5 zones en % de LTHR (0.81 / 0.89 / 0.93 / 0.99 — identique à hr_zones()). */
    const ZCOLS = ['#94a3b8', '#0ea5e9', '#10b981', '#f59e0b', '#f97316', '#f43f5e', '#a855f7'];
    const ZHRCOLS = ['#94a3b8', '#0ea5e9', '#10b981', '#f59e0b', '#f43f5e'];
    const lthrValue = <?= (float)cfg('lthr', 172) ?>;
    const zoneOfW = w => { if (!(w > 0) || !(ftpValue > 0)) return 0; const r = w / ftpValue; return r > 1.5 ? 7 : r > 1.2 ? 6 : r > 1.05 ? 5 : r > 0.9 ? 4 : r > 0.75 ? 3 : r > 0.55 ? 2 : 1; };
    const zoneOfHr = h => { if (!(h > 0) || !(lthrValue > 0)) return 0; const r = h / lthrValue; return r > 0.99 ? 5 : r > 0.93 ? 4 : r > 0.89 ? 3 : r > 0.81 ? 2 : 1; };
    const zoneBandPlugin = {
        id: 'zoneBands',
        afterDatasetsDraw(chart) {
            const zc = chart.options.plugins && chart.options.plugins.zoneBands;
            if (!zc || !zc.bands || !zc.bands.length) return;
            const {ctx, chartArea, scales} = chart;
            if (!chartArea || !scales || !scales.x) return;
            const xs = scales.x, px = v => xs.getPixelForValue(v);
            const bH = 5, gap = 2, bands = zc.bands;
            ctx.save();
            ctx.beginPath();
            ctx.rect(chartArea.left - 1, chartArea.top - 1, chartArea.width + 2, chartArea.height + 2);
            ctx.clip();
            bands.forEach((b, bi) => {
                const n = b.vals.length; if (!n) return;
                const ty = chartArea.bottom - (bands.length - bi) * (bH + gap);
                for (let i = 0; i < n; i++) {
                    const z = b.vals[i]; if (!z) continue;
                    const xc = px(i);
                    let w = 4;
                    if (n > 1) w = Math.abs((i + 1 < n ? px(i + 1) : xc - (xc - px(i - 1))) - xc);
                    if (!w) continue;
                    ctx.fillStyle = b.cols[z - 1];
                    ctx.fillRect(xc - w / 2, ty, w, bH);
                }
            });
            ctx.restore();
        }
    };
    const zoneBandsPower = (powerData.length && ftpValue > 0) ? [{cols: ZCOLS, vals: powerData.map(zoneOfW)}] : [];
    const zoneBandsHr = (hrData.length && lthrValue > 0) ? [{cols: ZHRCOLS, vals: hrData.map(zoneOfHr)}] : [];
    const zoneBandsTelemetry = [...zoneBandsPower, ...zoneBandsHr];

    const datasets = [
        { label: 'Puissance (W)', data: powerData, borderColor: '#06b6d4', borderWidth: 1.2, pointRadius: 0, yAxisID: 'y', metric: 'power' },
        { label: 'Puissance 30s', data: power30Data, borderColor: '#6366f1', borderWidth: 2, pointRadius: 0, yAxisID: 'y', metric: 'p30' },
        { label: 'FC (bpm)', data: hrData, borderColor: '#f43f5e', borderWidth: 1.5, pointRadius: 0, yAxisID: 'y1', metric: 'hr' },
        { label: 'Vitesse (km/h)', data: spdData, borderColor: '#10b981', borderWidth: 1.5, pointRadius: 0, yAxisID: 'y2', metric: 'spd' },
        { label: 'Cadence (rpm)', data: cadData, borderColor: '#f59e0b', borderWidth: 1.2, pointRadius: 0, yAxisID: 'y3', metric: 'cad' },
        { label: 'Altitude (m)', data: altData, borderColor: '#64748b', borderWidth: 1, fill: true, backgroundColor: 'rgba(100, 116, 139, 0.15)', pointRadius: 0, yAxisID: 'y4', metric: 'alt' },
        ...(wbData.length ? [{ label: "W'bal (kJ)", data: wbData, borderColor: '#a855f7', borderWidth: 2, pointRadius: 0, yAxisID: 'y5', metric: 'wb' }] : []),
        ...(gradeData.length ? [{ label: 'Pente (%)', data: gradeData, borderColor: '#14b8a6', borderWidth: 1.3, pointRadius: 0, yAxisID: 'y6', metric: 'grade' }] : []),
        ...(tempData.length ? [{ label: 'Température (°C)', data: tempData, borderColor: '#f97316', borderWidth: 1.3, pointRadius: 0, yAxisID: 'y7', metric: 'temp' }] : []),
        ...(torqueData.length ? [{ label: 'Couple (N·m)', data: torqueData, borderColor: '#d946ef', borderWidth: 1.5, pointRadius: 0, yAxisID: 'y8', metric: 'torque' }] : []),
        ...(theoSpeedData.length ? [{ label: 'Vitesse théorique (braquets)', data: theoSpeedData, borderColor: '#a855f7', borderDash: [5, 3], borderWidth: 1.2, pointRadius: 0, yAxisID: 'y2', metric: 'theo', hidden: true }] : []),
        ...planBand(planPwrLo, planPwrHi, 'y'),
        ...planBand(planHrLo, planHrHi, 'y1'),
    ];

    // =============================================================
    // Sélection d'une portion (glisser) -> stats exactes -> création d'un tour
    // =============================================================
    const ACTIVITY_ID = <?= json_encode($a['id']) ?>;
    const SEL_IS_RUN = <?= $isRun ? 'true' : 'false' ?>;
    let SEL = null;                       // {a, b} en secondes (flux 1 Hz)
    const selCharts = [];
    let stackedCharts = [];               // panneaux empilés (déclaré tôt : utilisé par applySmoothing)
    let stackedInitialized = false;
    /* Mode « tour » : glisser sélectionne une portion et crée un tour.
       Désactivé par défaut sur écran tactile : glisser lit alors simplement les valeurs (tooltip). */
    let tourMode = (() => { try { const sv = localStorage.getItem('trq_tour_mode'); if (sv !== null) return sv === '1'; } catch (e) {} return !(window.matchMedia && matchMedia('(pointer: coarse)').matches); })();
    function setTourMode(on) {
        tourMode = !!on;
        try { localStorage.setItem('trq_tour_mode', tourMode ? '1' : '0'); } catch (e) {}
        const cb = document.getElementById('chkTour'); if (cb) cb.checked = tourMode;
        selCharts.forEach(c => { c.canvas.style.cursor = tourMode ? 'crosshair' : 'default'; });
        if (!tourMode && SEL) selClear();
    }
    const selHms = s => { s = Math.round(s); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return h ? `${h}:${String(m).padStart(2, '0')}:${String(x).padStart(2, '0')}` : `${m}:${String(x).padStart(2, '0')}`; };
    const selPace = kmh => { if (!(kmh > 0)) return '–'; const s = Math.round(3600 / kmh); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') + '/km'; };

    Chart.register({
        id: 'selOverlay',
        afterDatasetsDraw(chart) {
            if (!SEL || !chart.$sel) return;
            const x = chart.scales.x, area = chart.chartArea, ctx = chart.ctx;
            const x1 = x.getPixelForValue(SEL.a / step), x2 = x.getPixelForValue(SEL.b / step);
            ctx.save();
            ctx.fillStyle = 'rgba(59,130,246,.18)'; ctx.fillRect(x1, area.top, x2 - x1, area.bottom - area.top);
            ctx.strokeStyle = 'rgba(59,130,246,.95)'; ctx.lineWidth = 1.5; ctx.beginPath();
            ctx.moveTo(x1, area.top); ctx.lineTo(x1, area.bottom); ctx.moveTo(x2, area.top); ctx.lineTo(x2, area.bottom); ctx.stroke();
            ctx.restore();
        }
    });

    // =============================================================
    // Graphes liés : survol synchronisé (index temporel commun) + zoom molette
    // =============================================================
    const linkedCharts = [];
    let syncHover = false;
    const zoomState = { a: null, b: null };       // bornes d'index (null = vue complète)

    Chart.register({
        id: 'crosshairLine',
        afterDatasetsDraw(chart) {
            const i = chart.$hoverIndex;
            if (i == null || !chart.$link) return;
            const x = chart.scales.x, area = chart.chartArea, ctx = chart.ctx;
            const px = x.getPixelForValue(i);
            if (!isFinite(px) || px < area.left || px > area.right) return;
            ctx.save(); ctx.strokeStyle = 'rgba(148,163,184,.65)'; ctx.lineWidth = 1; ctx.setLineDash([4, 3]);
            ctx.beginPath(); ctx.moveTo(px, area.top); ctx.lineTo(px, area.bottom); ctx.stroke(); ctx.restore();
        }
    });
    Chart.register({
        id: 'idxLink',
        afterEvent(chart, args) {
            if (syncHover || !chart.$link || chart.canvas.offsetParent === null) return;
            const ev = args.event;
            if (ev.type !== 'mousemove' && ev.type !== 'mouseout') return;
            if (ev.type === 'mousemove' && !args.inChartArea) return;
            const els = ev.type === 'mouseout' ? [] : chart.getElementsAtEventForMode(ev, 'nearest', { intersect: false, axis: 'x' }, true);
            const idx = els.length ? els[0].index : null;
            syncHover = true;
            linkedCharts.forEach(c => { if (c.canvas.offsetParent !== null) setLinkHover(c, idx); });
            syncHover = false;
        }
    });

    function setLinkHover(chart, idx) {
        chart.$hoverIndex = idx;
        let di = -1;
        if (idx != null) di = chart.data.datasets.findIndex(ds => !ds.hidden && ds.data && ds.data[idx] != null);
        const els = di >= 0 ? [{ datasetIndex: di, index: idx }] : [];
        const pos = { x: chart.chartArea.left, y: chart.chartArea.top };
        chart.setActiveElements(els, pos);
        chart.tooltip.setActiveElements(els, pos);
        chart.update('none');
    }

    function applyZoom() {
        linkedCharts.forEach(c => { c.options.scales.x.min = zoomState.a; c.options.scales.x.max = zoomState.b; c.update('none'); });
        const b = document.getElementById('zoomReset');
        if (b) b.classList.toggle('hidden', zoomState.a == null);
    }
    function zoomAt(chart, ev, factor) {
        const n = labels.length;
        if (!n) return;
        const r = chart.canvas.getBoundingClientRect();
        const raw = chart.scales.x.getValueForPixel(ev.clientX - r.left);
        const cur = Math.max(0, Math.min(n - 1, raw));
        const a0 = zoomState.a ?? 0, b0 = zoomState.b ?? n - 1;
        let a = cur - (cur - a0) * factor, b = cur + (b0 - cur) * factor;
        const MINW = Math.min(9, n - 1);
        if (b - a < MINW) { const m = (a + b) / 2; a = m - MINW / 2; b = m + MINW / 2; }
        a = Math.max(0, Math.round(a)); b = Math.min(n - 1, Math.round(b));
        if (b - a < 1) return;
        zoomState.a = a; zoomState.b = b; applyZoom();
    }
    function zoomReset() {
        if (zoomState.a == null) return;
        zoomState.a = zoomState.b = null; applyZoom();
    }
    function zoomStep(factor) {                       // boutons + / − : zoom centré sur le graphe visible
        const c = chartInstance && chartInstance.canvas.offsetParent !== null ? chartInstance
                 : (linkedCharts.find(x => x.canvas.offsetParent !== null) || chartInstance);
        if (!c) return;
        const r = c.canvas.getBoundingClientRect();
        zoomAt(c, {clientX: r.left + r.width / 2, clientY: 0}, factor);
    }
    function attachZoom(chart) {
        chart.canvas.addEventListener('wheel', ev => {
            if (ev.deltaY > 0 && zoomState.a == null) return;      // déjà dézoomé à fond : laisser défiler la page
            ev.preventDefault();
            zoomAt(chart, ev, ev.deltaY > 0 ? 1.15 : 1 / 1.15);
        }, { passive: false });
        chart.canvas.addEventListener('dblclick', zoomReset);
    }

    function selRedraw() { selCharts.forEach(c => c.draw()); }
    function selClear() {
        SEL = null;
        document.getElementById('selPanel').classList.add('hidden');
        selRedraw();
        if (window.mapHighlightLap) window.mapHighlightLap(null);
    }
    async function selPreview() {
        const panel = document.getElementById('selPanel'), stats = document.getElementById('selStats'), msg = document.getElementById('selMsg');
        panel.classList.remove('hidden'); msg.textContent = '';
        document.getElementById('selTime').textContent = `${selHms(SEL.a)} → ${selHms(SEL.b)} · ${selHms(SEL.b - SEL.a)}`;
        stats.innerHTML = '<span class="text-muted-foreground">Calcul…</span>';
        const wanted = JSON.stringify(SEL);
        try {
            const j = await call('lap_preview', {id: ACTIVITY_ID, start: SEL.a, end: SEL.b});
            if (!SEL || JSON.stringify(SEL) !== wanted) return;          // la sélection a changé entre-temps
            const s = j.stats, chip = t => `<span class="badge" data-variant="secondary">${t}</span>`, out = [];
            if (s.avg_w > 0) out.push(chip(`<b>${Math.round(s.avg_w)} W</b>${ftpValue ? ' · ' + Math.round(s.avg_w / ftpValue * 100) + ' % FTP' : ''}`), chip(`NP ${Math.round(s.np)} W`), chip(s.zone));
            if (s.avg_hr > 0) out.push(chip(`FC ${Math.round(s.avg_hr)} <span class="opacity-60">(max ${Math.round(s.max_hr)})</span> bpm`));
            if (s.cadence > 0) out.push(chip(`${Math.round(s.cadence)} rpm`));
            if (s.avg_speed > 0) out.push(chip(SEL_IS_RUN ? selPace(s.avg_speed) : s.avg_speed.toFixed(1) + ' km/h'));
            if (s.distance > 0) out.push(chip((s.distance / 1000).toFixed(2) + ' km'));
            if (s.elev > 0) out.push(chip('D+ ' + s.elev + ' m'));
            if (s.kj > 0) out.push(chip(s.kj + ' kJ'));
            stats.innerHTML = out.join('');
        } catch (e) { stats.innerHTML = ''; msg.textContent = e.message; }
    }
    /* ---------- Tactile : affichage continu de l'info sous le doigt ---------- */
    function showTip(chart, ev) {
        try {
            const els = chart.getElementsAtEventForMode(ev, 'index', { intersect: false }, false);
            if (!els.length) return;
            chart.tooltip.setActiveElements(els.map(e => ({datasetIndex: e.datasetIndex, index: e.index})), {x: ev.clientX, y: ev.clientY});
            chart.draw();
        } catch (e) {}
    }
    let SEL_TOUCH = false;
    function toggleSelMode() {
        SEL_TOUCH = !SEL_TOUCH;
        const b = document.getElementById('selModeBtn');
        if (b) { b.classList.toggle('bg-primary/15', SEL_TOUCH); b.classList.toggle('font-semibold', SEL_TOUCH); }
    }
    if (window.matchMedia && matchMedia('(pointer:coarse)').matches) {
        const sb = document.getElementById('selModeBtn'); if (sb) sb.classList.remove('hidden');
    }

    /* ---------- Plein écran des graphes : overlay fixe (PC = plein écran natif) ; sur téléphone en portrait, l'overlay pivote (lecture en horizontal) ---------- */
    let trqFsState = null;
    function trqFsFit() {
        if (!trqFsState) return;
        const {card, rot} = trqFsState;
        const hh = rot.clientHeight || window.innerHeight;
        const cvs = Array.from(card.querySelectorAll('canvas')).filter(cv => cv.offsetParent !== null);
        if (!cvs.length) return;
        const per = cvs.length > 1 ? Math.max(150, Math.round((hh - 140) / cvs.length)) : Math.max(200, Math.round(hh - 150));
        cvs.forEach(cv => { const p = cv.parentElement; if (!p) return; if (p.dataset.prevH === undefined) p.dataset.prevH = p.style.height || ''; p.style.height = per + 'px'; });
        window.dispatchEvent(new Event('resize'));
    }
    function trqFsToggle(cardId) {
        const card = document.getElementById(cardId);
        if (!card) return;
        if (trqFsState) { trqFsExit(); return; }
        const parent = card.parentElement, next = card.nextSibling;
        const rot = document.createElement('div');
        rot.className = 'trq-fs-rot';
        parent.insertBefore(rot, card);
        rot.appendChild(card);
        document.body.appendChild(rot);
        document.body.classList.add('trq-no-scroll');
        trqFsState = {card, parent, next, rot};
        trqFsFit();
        try { if (card.requestFullscreen) card.requestFullscreen().catch(() => {}); } catch (e) {}
        try { if (screen.orientation && screen.orientation.lock) screen.orientation.lock('landscape').catch(() => {}); } catch (e) {}
        trqFsState.on = () => trqFsFit();
        window.addEventListener('resize', trqFsState.on);
        window.addEventListener('orientationchange', trqFsState.on);
    }
    function trqFsExit() {
        if (!trqFsState) return;
        const {card, parent, next, rot} = trqFsState;
        window.removeEventListener('resize', trqFsState.on);
        window.removeEventListener('orientationchange', trqFsState.on);
        card.querySelectorAll('canvas').forEach(cv => { const p = cv.parentElement; if (p && p.dataset.prevH !== undefined) { p.style.height = p.dataset.prevH; delete p.dataset.prevH; } });
        parent.insertBefore(card, next);
        rot.remove();
        document.body.classList.remove('trq-no-scroll');
        try { if (document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(() => {}); } catch (e) {}
        try { if (screen.orientation && screen.orientation.unlock) screen.orientation.unlock(); } catch (e) {}
        window.dispatchEvent(new Event('resize'));
        trqFsState = null;
    }
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && trqFsState) trqFsExit(); });

    function attachSelection(chart) {
        chart.$sel = true; selCharts.push(chart);
        chart.$link = true; linkedCharts.push(chart);
        attachZoom(chart);
        const cv = chart.canvas; cv.style.touchAction = 'pan-y'; cv.style.cursor = tourMode ? 'crosshair' : 'default';
        let drag = null;
        const pinchPts = new Map(); let pinchDist = 0;                    // pincement à 2 doigts = zoom horizontal
        const idx = ev => { const r = cv.getBoundingClientRect(); const v = chart.scales.x.getValueForPixel(ev.clientX - r.left); return Math.max(0, Math.min(labels.length - 1, Math.round(v))); };
        cv.addEventListener('pointerdown', ev => {
            if (ev.button !== 0) return;
            pinchPts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
            if (pinchPts.size === 2) {                                    // début de pincement : on annule la sélection
                const [p1, p2] = [...pinchPts.values()];
                pinchDist = Math.hypot(p1.x - p2.x, p1.y - p2.y);
                drag = null; SEL = null; selRedraw();
                return;
            }
            if (!tourMode) return;                                        // mobile : glisser = lire les valeurs
            drag = idx(ev); SEL = {a: drag * step, b: drag * step}; cv.setPointerCapture(ev.pointerId);
        });
        cv.addEventListener('pointermove', ev => {
            if (pinchPts.has(ev.pointerId)) pinchPts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
            if (pinchPts.size === 2) {
                const [p1, p2] = [...pinchPts.values()];
                const d = Math.hypot(p1.x - p2.x, p1.y - p2.y);
                if (d > 0 && pinchDist > 0) zoomAt(chart, {clientX: (p1.x + p2.x) / 2, clientY: (p1.y + p2.y) / 2}, Math.min(1.5, Math.max(0.6, pinchDist / d)));
                pinchDist = d;
                return;
            }
            if (drag === null) return; const b = idx(ev); SEL = {a: Math.min(drag, b) * step, b: Math.max(drag, b) * step}; selRedraw();
        });
        const end = ev => {
            pinchPts.delete(ev && ev.pointerId); if (pinchPts.size < 2) pinchDist = 0;
            if (drag === null) return; drag = null;
            if (!SEL || SEL.b - SEL.a < 5) { selClear(); return; }       // simple clic = désélection
            if (window.mapHighlightLap) window.mapHighlightLap(SEL.a, SEL.b);
            selPreview();
        };
        cv.addEventListener('pointerup', end); cv.addEventListener('pointercancel', end);
    }
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && SEL) selClear(); });

    async function selCreate() {
        const msg = document.getElementById('selMsg'); msg.textContent = '';
        try {
            await call('lap_add', {id: ACTIVITY_ID, start: SEL.a, end: SEL.b, label: document.getElementById('selLabel').value.trim(), is_work: document.getElementById('selWork').checked ? 1 : 0});
            location.hash = 'lapCard'; location.reload();
        } catch (e) { msg.textContent = e.message; }
    }
    async function deleteLap(n) {
        try { await call('lap_delete', {id: ACTIVITY_ID, lap: n}); location.hash = 'lapCard'; location.reload(); } catch (e) { alert(e.message); }
    }
    async function clearManualLaps() {
        if (!confirm('Supprimer vos tours personnalisés et revenir aux tours automatiques ?')) return;
        try { await call('lap_clear', {id: ACTIVITY_ID}); location.hash = 'lapCard'; location.reload(); } catch (e) { alert(e.message); }
    }
    async function clearDetectedLaps() {
        if (!confirm('Supprimer les tours détectés (appareil / intervalles automatiques) ? Les tours personnalisés sont conservés. La page va se recharger.')) return;
        try { await call('lap_clear_detected', {id: ACTIVITY_ID}); location.reload(); } catch (e) { alert(e.message); }
    }
    function toggleAllLaps(btn) {
        const open = btn.dataset.mode !== '1';
        document.querySelectorAll('details.lap-details').forEach(d => { d.open = open; });
        btn.dataset.mode = open ? '1' : '0';
        btn.textContent = open ? 'Tout replier' : 'Tout déplier';
    }

    const chartInstance = new Chart('fullTelemetry', {
        type: 'line',
        plugins: [zoneBandPlugin],
        data: { labels: labels, datasets: datasets },
        options: {
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { zoneBands: { bands: zoneBandsTelemetry } },
            scales: {
                x: { ticks: { maxTicksLimit: 12 } },
                y: { title: { display: true, text: 'Watts' }, position: 'left' },
                y1: { title: { display: true, text: 'FC (bpm)' }, position: 'right', grid: { drawOnChartArea: false } },
                y2: { display: false },
                y3: { display: false },
                y4: { display: false },
                y5: { display: false },
                y6: { display: false },
                y7: { display: false },
                y8: { display: false },
                
            }
        }
    });

    /* Lissage des courbes : mémorisé, appliqué au graphe unique et aux panneaux empilés
       (déclaré AVANT le premier appel applySmoothing() ci-dessous — let = pas de hoisting) */
    let smoothLvl = (() => {
        try {
            const sv = localStorage.getItem('trq_smooth_lvl');
            if (sv !== null) return Math.max(0, Math.min(100, parseInt(sv, 10) || 0));
            if (localStorage.getItem('trq_smooth') === '0') return 0;   /* ancien réglage binaire (case décochée) */
        } catch (e) {}
        return 58;
    })();
    const RAW_DATA = new WeakMap();                    /* dataset -> données brutes (avant lissage) */
    function movAvg(a, w) {                            /* moyenne glissante centrée, O(n) par sommes préfixées */
        const n = a.length; if (n < 3 || w < 3) return a;
        const h = w >> 1, pre = new Float64Array(n + 1);
        for (let i = 0; i < n; i++) { const v = a[i]; pre[i + 1] = pre[i] + (typeof v === 'number' && isFinite(v) ? v : 0); }
        const out = new Array(n);
        for (let i = 0; i < n; i++) {
            const lo = Math.max(0, i - h), hi = Math.min(n - 1, i + h);
            out[i] = (pre[hi + 1] - pre[lo]) / (hi - lo + 1);
        }
        return out;
    }
    function applySmoothing() {
        const w = Math.round((smoothLvl / 100) * 90);  /* fenêtre en points (flux ~1 Hz) : 0 = brut, 100 % = ±45 s */
        [chartInstance, ...stackedCharts].forEach(c => {
            if (!c || !c.data) return;
            c.data.datasets.forEach(ds => {
                if (ds.plan) { ds.tension = 0; return; }              // le plan prévu reste une marche nette, jamais lissée
                ds.tension = smoothLvl > 0 ? 0.35 : 0;
                if (!ds.data || !ds.data.length) return;
                if (typeof ds.data.find(v => v !== null && v !== undefined) !== 'number') return;   /* ne touche pas aux séries {x,y} */
                if (!RAW_DATA.has(ds)) RAW_DATA.set(ds, ds.data);
                const raw = RAW_DATA.get(ds);
                ds.data = w >= 3 ? movAvg(raw, w) : raw;
            });
            c.update('none');
        });
    }
    function setSmoothingLvl(v) {
        smoothLvl = Math.max(0, Math.min(100, parseInt(v, 10) || 0));
        try { localStorage.setItem('trq_smooth_lvl', String(smoothLvl)); } catch (e) {}
        const lb = document.getElementById('smoothVal'); if (lb) lb.textContent = smoothLvl + ' %';
        applySmoothing();
    }

    attachSelection(chartInstance);
    setTourMode(tourMode);
    applySmoothing();
    const _rngS = document.getElementById('rngSmooth');
    if (_rngS) { _rngS.value = smoothLvl; const _lbS = document.getElementById('smoothVal'); if (_lbS) _lbS.textContent = smoothLvl + ' %'; }

    function toggleDataset(index, visible) {
        if (chartInstance && chartInstance.data.datasets[index]) {
            const ds = chartInstance.data.datasets[index];
            ds.hidden = !visible;
            chartInstance.update();
            if (ds.metric) {                                  // masque aussi le panneau empilé correspondant
                const pan = document.querySelector('[data-metric="' + ds.metric + '"]');
                if (pan) pan.classList.toggle('hidden', !visible);
            }
        }
    }

    /* Overlay « Plateaux » : colore chaque segment de la courbe Puissance selon le plateau engagé
       (canal front_gear du FIT Di2) — petit plateau ambre, grand bleu, 3e violet. Simple lecture
       visuelle : on voit d'un coup d'œil quand on change de plateau, sans même lire le graphe empilé. */
    function toggleGearColor(on) {
        if (!chartInstance) return;
        const ds = chartInstance.data.datasets[0];   // Puissance
        if (!on || !gearFrontData.length) { delete ds.segment; chartInstance.update(); return; }
        const vals = [...new Set(gearFrontData.filter(v => v > 0))].sort((a, b) => a - b);
        const cols = ['#f59e0b', '#0ea5e9', '#a855f7'];   // petit, grand, 3e plateau
        ds.segment = { borderColor: ctx => { const v = gearFrontData[ctx.p0DataIndex]; const idx = vals.indexOf(v); return idx < 0 ? undefined : cols[Math.min(idx, cols.length - 1)]; } };
        chartInstance.update();
    }

    // -------------------------------------------------------------
    // Gestion du Switcher Layout : Graphique Unique vs Empilé
    // -------------------------------------------------------------

    function initStackedCharts() {
        if (stackedInitialized) return;
        stackedInitialized = true;

        const commonOptions = {
            maintainAspectRatio: false,
            animation: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        title: (items) => items[0] ? 'Temps : ' + items[0].label : ''
                    }
                }
            }
        };

       

        // 1. Stacked Power
        const elPwr = document.getElementById('stkPower');
        if (elPwr && powerData.length) {
            const pwrDatasets = [
                {
                    label: 'Puissance (W)',
                    data: powerData,
                    borderColor: '#06b6d4',
                    borderWidth: 1.2,
                    pointRadius: 0
                },
                {
                    label: '30s lissée (W)',
                    data: power30Data,
                    borderColor: '#6366f1',
                    borderWidth: 2,
                    pointRadius: 0
                }
            ];
            if (ftpValue > 0) {
                pwrDatasets.push({
                    label: 'Seuil FTP (' + ftpValue + ' W)',
                    data: labels.map(() => ftpValue),
                    borderColor: 'rgba(239, 68, 68, 0.65)',
                    borderDash: [5, 5],
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: false
                });
            }
            pwrDatasets.push(...planBand(planPwrLo, planPwrHi, null));
            stackedCharts.push(new Chart(elPwr, {
                type: 'line',
                plugins: [zoneBandPlugin],
                data: { labels: labels, datasets: pwrDatasets },
                options: {
                    ...commonOptions,
                    plugins: { ...(commonOptions.plugins || {}), zoneBands: { bands: zoneBandsPower } },
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'Watts' }, min: 0 }
                    }
                }
            }));
        }

        // 2. Stacked Heart Rate
        const elHr = document.getElementById('stkHr');
        if (elHr && hrData.length) {
            const lthrVal = <?= (float)cfg('lthr', 172) ?>;
            const hrDatasets = [
                {
                    label: 'FC (bpm)',
                    data: hrData,
                    borderColor: '#f43f5e',
                    backgroundColor: 'rgba(244, 63, 94, 0.08)',
                    fill: true,
                    borderWidth: 1.8,
                    pointRadius: 0
                }
            ];
            if (lthrVal > 0) {
                hrDatasets.push({
                    label: 'LTHR (' + lthrVal + ' bpm)',
                    data: labels.map(() => lthrVal),
                    borderColor: 'rgba(249, 115, 22, 0.7)',
                    borderDash: [4, 4],
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: false
                });
            }
            hrDatasets.push(...planBand(planHrLo, planHrHi, null));
            stackedCharts.push(new Chart(elHr, {
                type: 'line',
                plugins: [zoneBandPlugin],
                data: { labels: labels, datasets: hrDatasets },
                options: {
                    ...commonOptions,
                    plugins: { ...(commonOptions.plugins || {}), zoneBands: { bands: zoneBandsHr } },
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'bpm' }, min: 60 }
                    }
                }
            }));
        }

        // 3. Stacked Speed
        const elSpd = document.getElementById('stkSpd');
        if (elSpd && spdData.length) {
            stackedCharts.push(new Chart(elSpd, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Vitesse (km/h)',
                        data: spdData,
                        borderColor: '#10b981',
                        backgroundColor: 'rgba(16, 185, 129, 0.08)',
                        fill: true,
                        borderWidth: 1.6,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'km/h' }, min: 0 }
                    }
                }
            }));
        }

        // 4. Stacked Cadence
        const elCad = document.getElementById('stkCad');
        if (elCad && cadData.length) {
            stackedCharts.push(new Chart(elCad, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Cadence (rpm)',
                        data: cadData,
                        borderColor: '#f59e0b',
                        borderWidth: 1.4,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'rpm' }, min: 30 }
                    }
                }
            }));
        }

        // 5. Stacked Altitude
        const elAlt = document.getElementById('stkAlt');
        if (elAlt && altData.length) {
            stackedCharts.push(new Chart(elAlt, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Altitude (m)',
                        data: altData,
                        borderColor: '#64748b',
                        backgroundColor: 'rgba(100, 116, 139, 0.2)',
                        fill: true,
                        borderWidth: 1.2,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: wbData.length === 0, ticks: { maxTicksLimit: 12 } },
                        y: { title: { display: true, text: 'm' } }
                    }
                }
            }));
        }

        // 6. Stacked W'bal
        const elWb = document.getElementById('stkWb');
        if (elWb && wbData.length) {
            stackedCharts.push(new Chart(elWb, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [
                        {
                            label: "W'bal (kJ)",
                            data: wbData,
                            borderColor: '#a855f7',
                            backgroundColor: 'rgba(168, 85, 247, 0.1)',
                            fill: true,
                            borderWidth: 2,
                            pointRadius: 0
                        },
                        {
                            label: 'Épuisement (0 kJ)',
                            data: labels.map(() => 0),
                            borderColor: 'rgba(239, 68, 68, 0.5)',
                            borderDash: [3, 3],
                            borderWidth: 1.2,
                            pointRadius: 0,
                            fill: false
                        }
                    ]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: true, ticks: { maxTicksLimit: 12 }, title: { display: true, text: 'Temps écoulé' } },
                        y: { title: { display: true, text: 'kJ' } }
                    }
                }
            }));
        }

         // 7. Stacked Grade
        const elGrade = document.getElementById('stkGrade');
        if (elGrade && gradeData.length) {
            stackedCharts.push(new Chart(elGrade, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Pente (%)',
                        data: gradeData,
                        borderColor: '#14b8a6',
                        backgroundColor: 'rgba(20, 184, 166, 0.12)',
                        fill: true,
                        borderWidth: 1.3,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: '%' } }
                    }
                }
            }));
        }

        // 8. Stacked Temperature
        const elTemp = document.getElementById('stkTemp');
        if (elTemp && tempData.length) {
            stackedCharts.push(new Chart(elTemp, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Température (°C)',
                        data: tempData,
                        borderColor: '#f97316',
                        backgroundColor: 'rgba(249, 115, 22, 0.08)',
                        fill: true,
                        borderWidth: 1.4,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: wbData.length === 0 && !gradeData.length, ticks: { maxTicksLimit: 12 } },
                        y: { title: { display: true, text: '°C' } }
                    }
                }
            }));
        }
        // 9. Stacked Couple (N·m)
        const elTq = document.getElementById('stkTorque');
        if (elTq && torqueData.length) {
            stackedCharts.push(new Chart(elTq, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Couple (N·m)',
                        data: torqueData,
                        borderColor: '#d946ef',
                        backgroundColor: 'rgba(217, 70, 239, 0.08)',
                        fill: true,
                        borderWidth: 1.4,
                        pointRadius: 0
                    }]
                },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'N·m' }, min: 0 }
                    }
                }
            }));
        }
        // 10. Stacked Gears (dérailleurs Di2, fichier FIT)
        const elGear = document.getElementById('stkGear');
        if (elGear && (gearFrontData.length || gearRearData.length)) {
            const gearSets = [];
            if (gearFrontData.length) gearSets.push({ label: '<?= (($wko['gear']['mode'] ?? '') === 'index') ? 'Plateau (position)' : 'Avant (dents)' ?>', data: gearFrontData, borderColor: '#84cc16', stepped: true, borderWidth: 1.4, pointRadius: 0 });
            if (gearRearData.length) gearSets.push({ label: '<?= (($wko['gear']['mode'] ?? '') === 'index') ? 'Pignon (position)' : 'Arrière (dents)' ?>', data: gearRearData, borderColor: '#94a3b8', stepped: true, borderWidth: 1.2, pointRadius: 0 });
            stackedCharts.push(new Chart(elGear, {
                type: 'line',
                data: { labels: labels, datasets: gearSets },
                options: {
                    ...commonOptions,
                    scales: {
                        x: { display: false },
                        y: { title: { display: true, text: 'dents' }, beginAtZero: false }
                    }
                }
            }));
        }
        stackedCharts.forEach(attachSelection);
        applyZoom();
        applySmoothing();
    }

    function switchTelemetryLayout(mode) {
        const overlay = document.getElementById('container-overlay');
        const stacked = document.getElementById('container-stacked');
        const btnOverlay = document.getElementById('btn-layout-overlay');
        const btnStacked = document.getElementById('btn-layout-stacked');

        if (mode === 'stacked') {
            overlay.classList.add('hidden');
            stacked.classList.remove('hidden');

            btnOverlay.className = 'px-2.5 py-1 rounded-md font-medium text-muted-foreground hover:text-foreground transition';
            btnStacked.className = 'px-2.5 py-1 rounded-md font-semibold bg-background shadow-xs text-foreground transition';

            if (!stackedInitialized) {
                initStackedCharts();
            } else {
                stackedCharts.forEach(c => {
                    c.resize();
                    c.update();
                });
            }
            try { localStorage.setItem('velo_telemetry_layout', 'stacked'); } catch(e) {}
        } else {
            stacked.classList.add('hidden');
            overlay.classList.remove('hidden');

            btnOverlay.className = 'px-2.5 py-1 rounded-md font-semibold bg-background shadow-xs text-foreground transition';
            btnStacked.className = 'px-2.5 py-1 rounded-md font-medium text-muted-foreground hover:text-foreground transition';

            chartInstance.resize();
            chartInstance.update();
            try { localStorage.setItem('velo_telemetry_layout', 'overlay'); } catch(e) {}
        }
    }

    // Restaurer le choix de l'utilisateur s'il avait choisi 'stacked'
    try {
        if (localStorage.getItem('velo_telemetry_layout') === 'stacked') {
            switchTelemetryLayout('stacked');
        }
    } catch(e) {}

    <?php if (!empty($planCmp) && !empty($planCmp['chart'])): ?>
    // ===== Prévu vs réalisé : bande cible + courbe réalisée (axe du temps de la sortie) =====
    (function () {
        const C = <?= json_encode($planCmp['chart']) ?>, UNIT = <?= json_encode($planCmp['unit']) ?>;
        const cv = document.getElementById('planChart'); if (!cv) return;
        const dark = document.documentElement.classList.contains('dark');
        const col = {plan: dark ? '#7da2ff' : '#0f3ab2', actual: dark ? '#fb923c' : '#ea580c', grid: dark ? 'rgba(148,163,184,.14)' : 'rgba(100,116,139,.20)', txt: dark ? '#7b8aa0' : '#64748b'};
        const labels = C.planned.map((_, i) => { const s = i * C.step, h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60); return h ? `${h}h${String(m).padStart(2, '0')}` : `${m} min`; });
        const all = [].concat(C.actual, C.planned).filter(v => v != null), top = Math.max(...all), low = Math.min(...all);
        new Chart(cv, {
            type: 'line',
            data: {labels, datasets: [
                {label: 'Cible max', data: C.hi, borderWidth: 0, pointRadius: 0, fill: '+1', backgroundColor: col.plan + '38', order: 3},
                {label: 'Cible min', data: C.lo, borderWidth: 0, pointRadius: 0, fill: false, order: 3},
                {label: 'Prévu', data: C.planned, borderColor: col.plan, borderWidth: 1.5, borderDash: [5, 4], pointRadius: 0, fill: false, order: 2},
                {label: 'Réalisé', data: C.actual, borderColor: col.actual, borderWidth: 2.2, pointRadius: 0, pointHoverRadius: 3, cubicInterpolationMode: 'monotone', fill: false, order: 1},
            ]},
            options: {
                maintainAspectRatio: false, animation: false, layout: {padding: {right: 6}}, interaction: {mode: 'index', intersect: false}, spanGaps: false,
                scales: {
                    x: {grid: {display: false}, border: {display: false}, ticks: {color: col.txt, maxTicksLimit: 10, maxRotation: 0, font: {size: 10}}},
                    y: {min: UNIT === 'bpm' ? Math.max(0, Math.floor(low * 0.85 / 10) * 10) : 0, suggestedMax: top * 1.08, grid: {display: false}, border: {display: false}, ticks: {color: col.txt, font: {size: 10}, maxTicksLimit: 6}, afterFit: a => { a.width = 44; }},
                },
                plugins: {legend: {display: false}, tooltip: {filter: i => i.datasetIndex >= 2, callbacks: {label: c => ` ${c.dataset.label} : ${c.parsed.y} ${UNIT}`}}},
            },
        });
    })();
    <?php endif; ?>

    <?php if ($showMap): ?>
// ===== Carte du parcours (Leaflet + fonds sans clé), couleur selon la métrique, survol d'un tour = surbrillance =====
(function () {
  const card = document.getElementById('mapCard');
  if (!card) return;
  const box = document.getElementById('mapBox'), msg = document.getElementById('mapMsg'),
        tabs = document.getElementById('mapMetricTabs'), legend = document.getElementById('mapLegend');
  const ACT_ID = <?= json_encode($a['id']) ?>, MAP_IS_RUN = <?= $isRun ? 'true' : 'false' ?>;
  const initial = <?= $gpsPayload ? json_encode($gpsPayload) : 'null' ?>;
  const dark = document.documentElement.classList.contains('dark');
  const LABELS = {track: 'Trace', watts: 'Puissance', hr: 'FC', speed: 'Vitesse', alt: 'Altitude'};
  const UNITS = {watts: 'W', hr: 'bpm', speed: 'km/h', alt: 'm'};
  let map, layers, hl, G, cur, avail, tileLayer, tileKey;
  // Fonds de carte SANS clé API. Usage personnel / léger : respectez les conditions de chaque service de tuiles.
  const OSM = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';
  const TILES = {
    osm:   {url: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', tint: true,  opt: {maxZoom: 19, attribution: OSM}},
    cycle: {url: 'https://{s}.tile-cyclosm.openstreetmap.fr/cyclosm/{z}/{x}/{y}.png', tint: true, opt: {subdomains: 'abc', maxZoom: 20, attribution: '<a href="https://www.cyclosm.org">CyclOSM</a> | ' + OSM}},
    topo:  {url: 'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png', tint: true, opt: {subdomains: 'abc', maxZoom: 17, attribution: OSM + ', SRTM | <a href="https://opentopomap.org">OpenTopoMap</a> (CC-BY-SA)'}},
    sat:   {url: 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', tint: false, opt: {maxZoom: 19, attribution: 'Tiles © Esri — Esri, Maxar, Earthstar Geographics'}},
  };
  function setTiles(k) {
    tileKey = k;
    if (tileLayer) tileLayer.remove();
    tileLayer = L.tileLayer(TILES[k].url, TILES[k].opt).addTo(map);
    tileLayer.bringToBack();
    box.classList.toggle('map-dark', dark && TILES[k].tint);   // mode sombre : inversion douce des tuiles claires
  }

  const stops = [[59, 130, 246], [16, 185, 129], [245, 158, 11], [239, 68, 68]];
  const grad = t => { const x = Math.min(.999, Math.max(0, t)) * 3, i = Math.floor(x), f = x - i, a = stops[i], b = stops[i + 1];
    return 'rgb(' + a.map((v, k) => Math.round(v + (b[k] - v) * f)).join(',') + ')'; };
  const zoneColor = r => r > 1.5 ? '#a855f7' : r > 1.2 ? '#f43f5e' : r > 1.05 ? '#f97316' : r > 0.9 ? '#f59e0b' : r > 0.75 ? '#10b981' : r > 0.55 ? '#0ea5e9' : '#94a3b8';
  const fmtMetric = (k, v) => k === 'speed' && MAP_IS_RUN ? (v > 0 ? Math.floor(3600 / v / 60) + ':' + String(Math.round(3600 / v) % 60).padStart(2, '0') + '/km' : '–') : Math.round(v) + ' ' + UNITS[k];

  function drawTabs() {
    tabs.innerHTML = avail.map(k => `<button type="button" class="btn" data-size="sm" ${k === cur ? '' : 'data-variant="outline"'} data-k="${k}">${LABELS[k]}</button>`).join('');
    tabs.querySelectorAll('button').forEach(b => b.onclick = () => { cur = b.dataset.k; drawTabs(); draw(); });
  }
  function draw() {
    if (layers) layers.clearLayers(); else layers = L.layerGroup().addTo(map);
    const P = G.pts;
    L.polyline(P, {color: dark ? '#000' : '#fff', weight: 8, opacity: .55, lineJoin: 'round'}).addTo(layers);
    let lg = '';
    if (cur === 'track') {
      L.polyline(P, {color: '#3b82f6', weight: 4, lineJoin: 'round'}).addTo(layers);
    } else {
      const v = G[cur], s = v.filter(x => x > 0).sort((a, b) => a - b);
      const lo = s[Math.floor(s.length * .05)] || 0, hi = s[Math.floor(s.length * .95)] || 1;
      const colAt = i => cur === 'watts' ? zoneColor((v[i] || 0) / (ftpValue || 1)) : grad(Math.round(((v[i] - lo) / ((hi - lo) || 1)) * 12) / 12);
      let runCol = colAt(1), run = [P[0], P[1]];
      for (let i = 2; i < P.length; i++) {
        const c = colAt(i);
        if (c === runCol) run.push(P[i]);
        else { L.polyline(run, {color: runCol, weight: 4, lineJoin: 'round'}).addTo(layers); runCol = c; run = [P[i - 1], P[i]]; }
      }
      L.polyline(run, {color: runCol, weight: 4, lineJoin: 'round'}).addTo(layers);
      lg = cur === 'watts'
        ? '<div class="flex items-center gap-1">' + ['Z1', 'Z2', 'Z3', 'Z4', 'Z5', 'Z6', 'Z7'].map((z, i) => `<span style="background:${zoneColor([0.4, 0.65, 0.85, 1, 1.12, 1.35, 1.7][i])}" class="rounded px-1 text-[10px] font-semibold text-white">${z}</span>`).join('') + '</div>'
        : `<div class="flex items-center gap-2"><span>${fmtMetric(cur, lo)}</span><span class="h-2 w-24 rounded" style="background:linear-gradient(90deg,${grad(0)},${grad(.33)},${grad(.66)},${grad(1)})"></span><span>${fmtMetric(cur, hi)}</span></div>`;
    }
    legend.innerHTML = lg; legend.style.display = lg ? 'block' : 'none';
    L.circleMarker(P[0], {radius: 7, color: '#fff', weight: 2, fillColor: '#22c55e', fillOpacity: 1}).bindTooltip('Départ').addTo(layers);
    L.circleMarker(P[P.length - 1], {radius: 7, color: '#fff', weight: 2, fillColor: '#ef4444', fillOpacity: 1}).bindTooltip('Arrivée').addTo(layers);
  }
  function init(g) {
    if (!g || !g.pts || g.pts.length < 2) { card.remove(); return; }
    G = g; window.trqGps = g; msg.style.display = 'none';
    avail = ['track'].concat(['watts', 'hr', 'speed', 'alt'].filter(k => g[k] && g[k].some(x => x > 0)));
    cur = MAP_IS_RUN && avail.includes('speed') ? 'speed' : avail.includes('watts') ? 'watts' : avail.includes('speed') ? 'speed' : 'track';
    map = L.map(box, {scrollWheelZoom: false});
    window.trqMap = map;
    setTiles(localStorage.mapTiles && TILES[localStorage.mapTiles] ? localStorage.mapTiles : 'osm');
    const sel = document.getElementById('mapTiles');
    sel.value = tileKey; sel.onchange = e => { localStorage.mapTiles = e.target.value; setTiles(e.target.value); };
    map.fitBounds(L.latLngBounds(g.pts), {padding: [30, 30]});
    window.trqMapFit = () => map.fitBounds(L.latLngBounds(G.pts), { padding: [30, 30] });
    map.on('focus', () => map.scrollWheelZoom.enable()); map.on('blur', () => map.scrollWheelZoom.disable());
    drawTabs(); draw();
    setTimeout(() => map.invalidateSize(), 250);
  }
  window.mapHighlightLap = function (s, e) {
    if (!map || !G) return;
    if (hl) { hl.remove(); hl = null; }
    if (s == null) return;
    const a = Math.floor(s / G.step), b = Math.max(a + 1, Math.ceil(e / G.step)), seg = G.pts.slice(a, b + 1);
    if (seg.length < 2) return;
    hl = L.layerGroup([L.polyline(seg, {color: '#000', weight: 11, opacity: .6}), L.polyline(seg, {color: '#fbbf24', weight: 6})]).addTo(map);
  };
  if (initial) init(initial);
  else fetch('sync.php', {method: 'POST', body: new URLSearchParams({action: 'fetch_gps', id: ACT_ID})})
    .then(r => r.json())
    .then(j => { if (j.ok) init(j.gps); else msg.textContent = 'Carte indisponible : ' + j.error; })
    .catch(e => msg.textContent = 'Carte indisponible : ' + e.message);
})();
    <?php endif; ?>

    <?php if (!empty($laps)): ?>
// ===== Graphique par tour : largeur = durée, survol = détail, clic = ligne du tableau =====
const LAPS = <?= json_encode(array_values($laps)) ?>;
const IS_RUN_PAGE = <?= $isRun ? 'true' : 'false' ?>;
(function () {
  const box = document.getElementById('lapChartBox');
  if (!box || !LAPS.length) return;
  const tip = document.getElementById('lapTip'), tabs = document.getElementById('lapMetricTabs');
  const pace = kmh => { if (!(kmh > 0)) return '–'; const s = Math.round(3600 / kmh); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') + '/km'; };
  const hms = s => { s = Math.round(s); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return h ? `${h}:${String(m).padStart(2, '0')}:${String(x).padStart(2, '0')}` : `${m}:${String(x).padStart(2, '0')}`; };
  const M = {
    power: {label: 'Puissance', unit: 'W', get: l => l.avg_w, fmt: v => Math.round(v) + ' W'},
    hr:    {label: 'FC', unit: 'bpm', get: l => l.avg_hr, fmt: v => Math.round(v) + ' bpm'},
    cad:   {label: 'Cadence', unit: 'rpm', get: l => l.cadence, fmt: v => Math.round(v) + ' rpm'},
    speed: {label: IS_RUN_PAGE ? 'Allure' : 'Vitesse', unit: 'km/h', get: l => l.avg_speed, fmt: v => IS_RUN_PAGE ? pace(v) : v.toFixed(1) + ' km/h'},
  };
  const avail = Object.keys(M).filter(k => LAPS.some(l => M[k].get(l) > 0));
  if (!avail.length) { box.closest('.card').remove(); return; }
  let cur = IS_RUN_PAGE && avail.includes('speed') ? 'speed' : (avail.includes('power') ? 'power' : avail[0]);
  const zoneColor = r => r > 1.5 ? '#a855f7' : r > 1.2 ? '#f43f5e' : r > 1.05 ? '#f97316' : r > 0.9 ? '#f59e0b' : r > 0.75 ? '#10b981' : r > 0.55 ? '#0ea5e9' : '#94a3b8';
  let cum = 0;
  LAPS.forEach(l => { l._s = l.start != null ? l.start : cum; l._e = l.end != null ? l.end : l._s + l.duration; cum = l._e; });
  const total = Math.max(1, <?= (int)$nStream ?>, ...LAPS.map(l => l._e));

  function drawTabs() {
    tabs.innerHTML = avail.map(k => `<button type="button" class="btn" data-size="sm" ${k === cur ? '' : 'data-variant="outline"'} data-k="${k}">${M[k].label}</button>`).join('');
    tabs.querySelectorAll('button').forEach(b => b.onclick = () => { cur = b.dataset.k; drawTabs(); render(); });
  }
  function render() {
    const W = Math.max(360, box.clientWidth), H = 320, m = {l: 54, r: 54, t: 16, b: 34};
    const iw = W - m.l - m.r, ih = H - m.t - m.b, sx = iw / total;
    const vals = LAPS.map(l => M[cur].get(l) || 0), vmax = (Math.max(...vals) * 1.12) || 1;
    const y = v => m.t + ih - (v / vmax) * ih;
    let s = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Graphique par tour" style="display:block;width:100%;height:auto">`;
    for (let i = 0; i <= 4; i++) {
      const v = vmax * i / 4, yy = y(v);
      s += `<line x1="${m.l}" x2="${W - m.r}" y1="${yy}" y2="${yy}" stroke="var(--border)"/>`
         + `<text x="${m.l - 8}" y="${yy + 4}" text-anchor="end" font-size="11" style="fill:var(--muted-foreground)">${Math.round(v)}</text>`;
    }
    s += `<text x="${m.l - 8}" y="${m.t - 4}" text-anchor="end" font-size="10" style="fill:var(--muted-foreground)">${M[cur].unit}</text>`;
    const step = [30, 60, 120, 300, 600, 900, 1800, 3600, 7200].find(t => total / t <= 10) || 7200;
    for (let t = 0; t <= total; t += step)
      s += `<text x="${m.l + t * sx}" y="${H - 10}" text-anchor="middle" font-size="11" style="fill:var(--muted-foreground)">${hms(t)}</text>`;
    let x = m.l; const xs = [];
    LAPS.forEach((l, i) => {
      const x = m.l + l._s * sx, w = Math.max(1, (l._e - l._s) * sx - 1.5), v = vals[i], yy = y(v), h = Math.max(0, m.t + ih - yy);
      const col = cur === 'power' ? zoneColor((l.avg_w || 0) / (ftpValue || 1)) : cur === 'hr' ? '#ef4444' : cur === 'cad' ? '#06b6d4' : '#3b82f6';
      s += `<g class="lap" data-i="${i}" style="cursor:pointer"><rect x="${x}" y="${yy}" width="${w}" height="${h}" rx="3" fill="${col}" opacity="${l.is_work ? 0.95 : 0.5}"/>`;
      if (w > 26) s += `<text x="${x + w / 2}" y="${m.t + ih - 6}" text-anchor="middle" font-size="11" font-weight="600" fill="#fff" style="pointer-events:none">${l.id}</text>`;
      if (w > 64 && h > 52) s += `<text x="${x + w / 2}" y="${m.t + ih - 24}" text-anchor="middle" font-size="11" fill="#fff" style="pointer-events:none">${M[cur].fmt(v)}</text>`;
      s += '</g>'; xs.push(x + w / 2);
    });
    if (cur === 'power' && ftpValue > 0 && ftpValue < vmax)
      s += `<line x1="${m.l}" x2="${W - m.r}" y1="${y(ftpValue)}" y2="${y(ftpValue)}" stroke="#ef4444" stroke-dasharray="5 4" opacity=".8"/>`
         + `<text x="${W - m.r + 4}" y="${y(ftpValue) + 4}" font-size="11" fill="#ef4444">FTP</text>`;
    if (cur !== 'hr' && avail.includes('hr')) {
      const hv = LAPS.map(l => l.avg_hr || 0), pos = hv.filter(v => v > 0);
      const lo = Math.min(...pos) - 6, hi = Math.max(...pos) + 6, yh = v => m.t + ih - ((v - lo) / (hi - lo)) * ih;
      const pts = hv.map((v, i) => v > 0 ? [xs[i], yh(v)] : null).filter(Boolean);
      s += `<polyline fill="none" stroke="#ef4444" stroke-width="1.5" stroke-dasharray="4 3" opacity=".75" points="${pts.map(p => p.join(',')).join(' ')}"/>`
         + pts.map(p => `<circle cx="${p[0]}" cy="${p[1]}" r="3.5" fill="#ef4444" style="pointer-events:none"/>`).join('');
      for (let i = 0; i <= 2; i++) { const v = lo + (hi - lo) * i / 2; s += `<text x="${W - m.r + 8}" y="${yh(v) + 4}" font-size="11" fill="#ef4444">${Math.round(v)}</text>`; }
    }
    box.innerHTML = s + '</svg>';
    box.querySelectorAll('.lap').forEach(g => {
      const l = LAPS[+g.dataset.i];
      g.onmousemove = e => {
        const r = box.getBoundingClientRect();
        const lines = [`<div class="font-semibold">${l.label || ('Tour ' + l.id)}${l.is_work ? '' : ' · récup'}</div>`,
          `<div>${hms(l.duration)}${l.distance ? ' · ' + (l.distance / 1000).toFixed(2) + ' km' : ''}</div>`];
        if (l.avg_w > 0) lines.push(`<div>${Math.round(l.avg_w)} W${ftpValue ? ' (' + Math.round(l.avg_w / ftpValue * 100) + ' % FTP)' : ''} · NP ${Math.round(l.np)} W</div>`);
        if (l.avg_hr > 0) lines.push(`<div>FC ${Math.round(l.avg_hr)} bpm (max ${Math.round(l.max_hr)})</div>`);
        if (l.cadence > 0) lines.push(`<div>Cadence ${Math.round(l.cadence)} rpm</div>`);
        if (l.avg_speed > 0) lines.push(`<div>${IS_RUN_PAGE ? pace(l.avg_speed) : l.avg_speed.toFixed(1) + ' km/h'}</div>`);
        tip.innerHTML = lines.join('');
        tip.style.display = 'block';
        tip.style.left = Math.min(e.clientX - r.left + 14, r.width - tip.offsetWidth - 4) + 'px';
        tip.style.top = Math.max(0, e.clientY - r.top - tip.offsetHeight - 12) + 'px';
      };
      g.addEventListener('mouseenter', () => window.mapHighlightLap && window.mapHighlightLap(l.start, l.end));
      g.onmouseleave = () => { tip.style.display = 'none'; window.mapHighlightLap && window.mapHighlightLap(null); };
      g.onclick = () => {
        const row = document.querySelector(`details[data-lap="${l.id}"]`);
        if (row) { row.open = true; row.scrollIntoView({block: 'center', behavior: 'smooth'}); row.classList.remove('lap-flash'); void row.offsetWidth; row.classList.add('lap-flash'); }
      };
    });
  }
  drawTabs(); render();
  let raf; new ResizeObserver(() => { cancelAnimationFrame(raf); raf = requestAnimationFrame(render); }).observe(box);
})();
    <?php endif; ?>

    // Graphe MMP Séance vs 90 jours
    const wMmp = <?= json_encode($workoutMmp) ?>;
    const sMmp = <?= json_encode($seasonBestMmp) ?>;
    const mmpKeys = Array.from(new Set([...Object.keys(wMmp), ...Object.keys(sMmp)])).map(Number).sort((a,b)=>a-b);
    const lblFmt = s => s < 60 ? s + 's' : s < 3600 ? Math.round(s / 60) + 'min' : (s / 3600).toFixed(1) + 'h';

    new Chart('mmpCompare', {
        type: 'line',
        data: {
            labels: mmpKeys.map(lblFmt),
            datasets: [
                {
                    label: 'Cette séance',
                    data: mmpKeys.map(d => wMmp[d] || null),
                    borderColor: '#6366f1',
                    backgroundColor: 'rgba(99, 102, 241, 0.12)',
                    fill: true,
                    tension: 0.25,
                    borderWidth: 2.2,
                    pointRadius: 2
                },
                {
                    label: 'Record 90 jours (Saison)',
                    data: mmpKeys.map(d => sMmp[d] || null),
                    borderColor: '#f43f5e',
                    borderDash: [4, 4],
                    tension: 0.25,
                    borderWidth: 2,
                    pointRadius: 2
                }
            ]
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { y: { title: { display: true, text: 'Watts' } } }
        }
    });

    // Graphe Zones
    <?php if ($zones): ?>
    new Chart('zonesChart', {
        type: 'bar',
        data: {
            labels: ['Z1 Récup', 'Z2 Endur.', 'Z3 Tempo', 'Z4 Seuil', 'Z5 VO2', 'Z6 Anaér.', 'Z7 Neuro.'],
            datasets: [{
                data: <?= json_encode(array_map(fn($s) => round($s / 60, 1), $zones)) ?>,
                backgroundColor: ['#94a3b8', '#0ea5e9', '#10b981', '#f59e0b', '#f97316', '#f43f5e', '#a855f7'],
                borderRadius: 5
            }]
        },
        options: {
            maintainAspectRatio: false,
            plugins: { legend: { display: false } },
            scales: { y: { title: { display: true, text: 'Minutes' } } }
        }
    });
    <?php endif; ?>
    </script>
    <script>
    (function () {
      const bar = document.getElementById('actAnchorBar');
      if (!bar) return;
      const links = [...bar.querySelectorAll('a')];
      bar.addEventListener('click', ev => {
        const a = ev.target.closest('a');
        if (!a) return;
        const el = document.querySelector(a.getAttribute('href'));
        if (!el) return;
        ev.preventDefault();
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        history.replaceState(null, '', a.getAttribute('href'));
      });
      const secs = links.map(a => document.querySelector(a.getAttribute('href'))).filter(Boolean);
      const mark = () => {
        let cur = secs[0];
        for (const s of secs) { if (s.getBoundingClientRect().top <= 110) cur = s; }
        links.forEach(a => {
          const on = cur && a.getAttribute('href') === '#' + cur.id;
          a.classList.toggle('bg-muted', !!on);
          a.classList.toggle('text-foreground', !!on);
        });
      };
      addEventListener('scroll', mark, { passive: true });
      mark();
    })();
    </script>
    <?php foot(); exit;
}

/* ========================================================
   COURBES DE PUISSANCE WKO5 MULTI-SAISONS (PDC)
   ======================================================== */
/* ========================================================
   RECORDS & PERFORMANCES (records détectés + FTP détectée)
   ======================================================== */
/* Post : adopter la FTP détectée comme FTP de référence */
if ($p === 'records' && $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists('ftp_adopt', $_POST)) {
    $v = (int)($_POST['ftp_val'] ?? 0);
    if ($v >= 50 && $v <= 1000) cfg_set('ftp', (string)$v);
    header('Location: ?p=records&ftpadopt=1');
    exit;
}

if ($p === 'records') {
    head(t('Records'), 'records');
    $curFtp = (float)cfg('ftp', 250);
    $durLbl = [5 => '5 s', 15 => '15 s', 30 => '30 s', 60 => '1 min', 120 => '2 min', 180 => '3 min', 300 => '5 min', 600 => '10 min', 1200 => '20 min', 1800 => '30 min', 3600 => '60 min'];
    $runDurs = [60, 300, 600, 1200, 1800, 3600];
    $rideBest = []; $runBest = []; $rideCurve = [];
    $rec = ['dist' => null, 'elev' => null, 'dur' => null, 'hr' => null, 'tss' => null, 'np' => null];
    $recLbl = ['dist' => 'Plus longue sortie', 'elev' => 'Plus gros D+', 'dur' => 'Sortie la plus longue', 'hr' => 'FC max observée', 'tss' => 'Plus grosse charge (TSS)', 'np' => 'Meilleure NP (vélo)'];
    $recUnit = ['dist' => 'km', 'elev' => 'm', 'dur' => '', 'hr' => 'bpm', 'tss' => '', 'np' => ' W'];
    foreach ($pdo->query('SELECT id,date,name,sport,duration,distance,elev,max_hr,avg_w,np,tss,mmp FROM activities ORDER BY date DESC') as $r) {
        $m = $r['mmp'] ? (json_decode($r['mmp'], true) ?: []) : [];
        foreach ($m as $d => $v) {
            $d = (int)$d; $v = (float)$v;
            if ($v <= 0) continue;
            if ($r['sport'] === 'ride') {
                $rideCurve[$d] = max($rideCurve[$d] ?? 0, $v);
                if (isset($durLbl[$d]) && $v > ($rideBest[$d]['v'] ?? 0)) $rideBest[$d] = ['v' => $v, 'id' => $r['id'], 'date' => $r['date'], 'name' => $r['name']];
            } elseif ($r['sport'] === 'run' && in_array($d, $runDurs, true)) {
                /* Garder-fou : un flux vitesse en m/min (footpod déréglé) donne des valeurs ×60
                   impossibles en course (> 54 km/h) — on ramène en m/s pour l'affichage. */
                if ($v > 15) $v /= 60;
                if ($v > ($runBest[$d]['v'] ?? 0)) $runBest[$d] = ['v' => $v, 'id' => $r['id'], 'date' => $r['date'], 'name' => $r['name']];
            }
        }
        $cand = [
            'dist' => [(float)$r['distance'], $r], 'elev' => [(float)$r['elev'], $r], 'dur' => [(int)$r['duration'], $r],
            'hr' => [(int)$r['max_hr'], $r], 'tss' => [(float)$r['tss'], $r], 'np' => ($r['sport'] === 'ride' ? [(float)$r['np'], $r] : [0, $r]),
        ];
        foreach ($cand as $k => [$v, $r2]) if ($v > 0 && $v > ($rec[$k]['v'] ?? 0)) $rec[$k] = ['v' => $v, 'id' => $r2['id'], 'date' => $r2['date'], 'name' => $r2['name']];
    }
    ksort($rideCurve);
    $cp = cp_model($rideCurve);
    $best20 = $rideBest[1200] ?? null;
    $ftpDet = $cp['eftp'] ?? ($best20 ? round($best20['v'] * 0.95) : null);
    $fmtPace = function ($vMs): string {
        if ($vMs <= 0) return '–';
        $t = (int)round(1000 / $vMs);
        return floor($t / 60) . ':' . str_pad((string)($t % 60), 2, '0', STR_PAD_LEFT);
    };
    $recVal = function (string $k) use ($rec, $fmtPace): string {
        if (!isset($rec[$k])) return '–';
        return match ($k) {
            'dist' => round($rec[$k]['v'] / 1000, 1),   // distance stockée en mètres → affichage km
            'dur' => fmt_dur((int)$rec[$k]['v']),
            'hr' => (string)(int)$rec[$k]['v'],
            'np' => (string)round($rec[$k]['v']),
            default => (string)round($rec[$k]['v']),
        };
    };
    $recent = fn(?string $d): bool => $d !== null && strtotime((string)$d) >= strtotime('-30 days');
    ?>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Records & Performances</h1>
        <p class="text-sm text-muted-foreground">Records détectés automatiquement dans tes sorties · FTP détectée depuis ta meilleure puissance 20 min</p>
      </div>
      <?php if (isset($_GET['ftpadopt'])): ?><div class="alert"><h3>FTP mise à jour</h3><p class="text-xs text-muted-foreground">La nouvelle FTP est appliquée aux prochains calculs (TSS, zones, IF). Clique sur « Recalculer l’historique » dans les Paramètres pour mettre à jour les séances passées.</p></div><?php endif; ?>

      <div class="grid gap-4 sm:grid-cols-3">
        <div class="card p-5">
          <p class="text-xs font-medium text-muted-foreground">FTP détectée</p>
          <?php if ($ftpDet): ?>
          <p class="mt-1 text-3xl font-bold tabular-nums"><?= (int)round($ftpDet) ?> <span class="text-sm font-medium text-muted-foreground">W</span></p>
          <p class="mt-1 text-xs text-muted-foreground tabular-nums"><?= $best20 ? '95 % du meilleur 20 min (' . round($best20['v']) . ' W, le ' . date('d/m/Y', strtotime((string)$best20['date'])) . ')' : 'modèle CP/W’' ?></p>
          <p class="mt-1 text-xs tabular-nums <?= abs($ftpDet - $curFtp) < 2 ? 'text-muted-foreground' : ($ftpDet > $curFtp ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400') ?>">FTP actuelle : <?= (int)$curFtp ?> W<?= abs($ftpDet - $curFtp) >= 2 ? ' · écart ' . ($ftpDet > $curFtp ? '+' : '−') . abs((int)round($ftpDet - $curFtp)) . ' W' : ' (à jour)' ?></p>
          <?php if (abs($ftpDet - $curFtp) >= 2): ?>
          <form method="post" class="mt-2"><input type="hidden" name="ftp_adopt" value="1"><input type="hidden" name="ftp_val" value="<?= (int)round($ftpDet) ?>"><button type="submit" class="btn" data-size="sm">Adopter comme FTP</button></form>
          <?php endif; ?>
          <?php else: ?><p class="mt-1 text-3xl font-bold">–</p><p class="mt-1 text-xs text-muted-foreground">Aucune donnée de puissance détectée pour l’instant (séances avec capteur de puissance requises).</p><?php endif; ?>
        </div>
        <div class="card p-5">
          <p class="text-xs font-medium text-muted-foreground">Modèle CP / W’</p>
          <?php if ($cp): ?>
          <p class="mt-1 text-3xl font-bold tabular-nums"><?= (int)$cp['cp'] ?> <span class="text-sm font-medium text-muted-foreground">W</span></p>
          <p class="mt-1 text-xs text-muted-foreground tabular-nums">W’ = <?= (int)$cp['wp'] ?> J · Pmax ≈ <?= (int)$cp['pmax'] ?> W</p>
          <p class="mt-1 text-xs text-muted-foreground">Régression linéaire sur les meilleurs 3–20 min de l’historique</p>
          <?php else: ?><p class="mt-1 text-3xl font-bold">–</p><p class="mt-1 text-xs text-muted-foreground">Il faut au moins 3 durées clés (3, 5, 10, 20 min) dans l’historique.</p><?php endif; ?>
        </div>
        <div class="card p-5">
          <p class="text-xs font-medium text-muted-foreground">Puissance max (5 s)</p>
          <?php if (!empty($rideBest[5])): ?>
          <p class="mt-1 text-3xl font-bold tabular-nums"><?= round($rideBest[5]['v']) ?> <span class="text-sm font-medium text-muted-foreground">W</span></p>
          <p class="mt-1 text-xs text-muted-foreground">le <?= date('d/m/Y', strtotime((string)$rideBest[5]['date'])) ?> · <a class="underline decoration-dotted hover:text-foreground" href="?p=activity&id=<?= urlencode((string)$rideBest[5]['id']) ?>"><?= h(mb_strimwidth((string)$rideBest[5]['name'], 0, 28, '…')) ?></a></p>
          <?php else: ?><p class="mt-1 text-3xl font-bold">–</p><p class="mt-1 text-xs text-muted-foreground">Aucun sprint détecté pour l’instant.</p><?php endif; ?>
        </div>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <div class="card p-5">
          <header class="mb-2 flex items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Records de puissance · vélo</h2>
            <span class="text-xs text-muted-foreground">moyenne max (MMP) · tout l’historique</span>
          </header>
          <div class="overflow-x-auto"><table class="table text-sm">
            <thead><tr><th>Durée</th><th>Puissance</th><th>W/kg</th><th>Date</th><th>Séance</th></tr></thead><tbody>
            <?php $anyRide = false; foreach ($durLbl as $d => $lbl): if (empty($rideBest[$d])) continue; $anyRide = true; $b = $rideBest[$d]; $wkg = $curFtp > 0 ? $b['v'] / $curFtp : null; ?>
              <tr>
                <td class="font-medium"><?= $lbl ?></td>
                <td class="font-semibold tabular-nums"><?= round($b['v']) ?> W</td>
                <td class="tabular-nums text-muted-foreground"><?= $wkg ? number_format($wkg, 2, ',', ' ') : '–' ?></td>
                <td class="tabular-nums"><?= date('d/m/Y', strtotime((string)$b['date'])) ?><?= $recent((string)$b['date']) ? ' <span class="badge" data-variant="default">nouveau</span>' : '' ?></td>
                <td class="min-w-0 max-w-52 truncate"><a class="hover:underline" href="?p=activity&id=<?= urlencode((string)$b['id']) ?>" title="<?= h((string)$b['name']) ?>"><?= h((string)$b['name']) ?></a></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$anyRide): ?><tr><td colspan="5" class="text-muted-foreground">Aucune séance avec capteur de puissance pour l’instant.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
        <div class="card p-5">
          <header class="mb-2 flex items-center justify-between gap-3">
            <h2 class="text-base font-semibold">Records d’allure · course</h2>
            <span class="text-xs text-muted-foreground">vitesse moyenne max · tout l’historique</span>
          </header>
          <div class="overflow-x-auto"><table class="table text-sm">
            <thead><tr><th>Durée</th><th>Allure</th><th>Vitesse</th><th>Date</th><th>Séance</th></tr></thead><tbody>
            <?php $anyRun = false; foreach ($runDurs as $d): if (empty($runBest[$d])) continue; $anyRun = true; $b = $runBest[$d]; ?>
              <tr>
                <td class="font-medium"><?= $durLbl[$d] ?></td>
                <td class="font-semibold tabular-nums"><?= $fmtPace($b['v']) ?> /km</td>
                <td class="tabular-nums text-muted-foreground"><?= round($b['v'] * 3.6, 1) ?> km/h</td>
                <td class="tabular-nums"><?= date('d/m/Y', strtotime((string)$b['date'])) ?><?= $recent((string)$b['date']) ? ' <span class="badge" data-variant="default">nouveau</span>' : '' ?></td>
                <td class="min-w-0 max-w-52 truncate"><a class="hover:underline" href="?p=activity&id=<?= urlencode((string)$b['id']) ?>" title="<?= h((string)$b['name']) ?>"><?= h((string)$b['name']) ?></a></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$anyRun): ?><tr><td colspan="5" class="text-muted-foreground">Aucune course avec GPS pour l’instant.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
      </div>

      <div class="card p-5">
        <header class="mb-3 flex items-center justify-between gap-3">
          <h2 class="text-base font-semibold">Autres records</h2>
          <span class="text-xs text-muted-foreground">toutes disciplines</span>
        </header>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <?php foreach (['dist', 'elev', 'dur', 'hr', 'tss', 'np'] as $k): ?>
          <div class="rounded-lg border p-3">
            <p class="text-xs text-muted-foreground"><?= $recLbl[$k] ?></p>
            <p class="mt-0.5 text-xl font-semibold tabular-nums"><?= $recVal($k) ?><?= $rec[$k] ? ' <span class="text-xs font-normal text-muted-foreground">' . $recUnit[$k] . '</span>' : '' ?></p>
            <?php if ($rec[$k]): ?>
            <p class="mt-0.5 text-xs text-muted-foreground">le <?= date('d/m/Y', strtotime((string)$rec[$k]['date'])) ?><?= $recent((string)$rec[$k]['date']) ? ' · <span class="badge" data-variant="default">nouveau</span>' : '' ?><br><a class="hover:underline" href="?p=activity&id=<?= urlencode((string)$rec[$k]['id']) ?>"><?= h(mb_strimwidth((string)$rec[$k]['name'], 0, 32, '…')) ?></a></p>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php foot(); exit;
}

/* ========================================================
   DIAGNOSTIC (état du déploiement + logs serveur — admin)
   ======================================================== */
if ($p === 'diag') {
    head(t('Diagnostic'), 'diag');
    if (auth_enabled() && !is_admin()) {
        echo '<div class="max-w-3xl mx-auto px-4 py-8"><div class="card p-5 text-sm">Accès réservé aux administrateurs.</div></div>';
        foot(); exit;
    }
    /* Testeur FIT : un vrai .FIT/.TCX/.GPX (export « fichier original » de Garmin Connect) est passé
       dans le MÊME parser que le webhook (fit_lib.php) — le résultat affiché est exactement ce
       qu'importera un push Garmin, sans attendre la prochaine sortie. */
    $fitTest = null;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_FILES['fitfile']) && is_array($_FILES['fitfile'])) {
        $ff = $_FILES['fitfile'];
        if (($ff['error'] ?? 1) !== UPLOAD_ERR_OK || $ff['size'] <= 0 || $ff['size'] > 30 * 1024 * 1024) {
            $fitTest = ['error' => 'Fichier invalide, vide ou > 30 Mo.'];
        } else {
            $bin = (string)file_get_contents($ff['tmp_name']);
            $head = substr($bin, 0, 300);
            $ftype = (strlen($bin) > 14 && substr($bin, 8, 4) === '.FIT') ? 'FIT'
                   : (str_contains($head, '<gpx') ? 'GPX'
                   : (str_contains($head, 'TrainingCenterDatabase') ? 'TCX' : ''));
            if ($ftype === '') {
                $fitTest = ['error' => 'Format non reconnu — il faut le fichier original Garmin (.FIT), un .GPX ou un .TCX.'];
            } else {
                try {
                    [$S, $lapDefs, $evSeen] = match ($ftype) {
                        'TCX' => tcx_parse_streams($bin),
                        'GPX' => gpx_parse_streams($bin),
                        default => fit_parse_streams($bin),
                    };
                    $n = stream_length($S);
                    $spd = array_values(array_filter($S['velocity_smooth'] ?? [], fn($x) => $x > 0));
                    $fg = array_values(array_filter($S['front_gear'] ?? [], fn($x) => $x > 0));
                    $rg = array_values(array_filter($S['rear_gear'] ?? [], fn($x) => $x > 0));
                    $shifts = function (array $x): int { $c = 0; $prev = null; foreach ($x as $v) { if ($v <= 0) continue; if ($prev !== null && $v !== $prev) $c++; $prev = $v; } return $c; };
                    $fitTest = [
                        'type'    => $ftype,
                        'size'    => strlen($bin),
                        'points'  => $n,
                        'dur'     => $n,
                        'dist'    => !empty($S['distance']) ? (float)end($S['distance']) : 0,
                        'elev'    => !empty($S['altitude']) ? garmin_elev_gain($S['altitude']) : 0,
                        'spd_avg' => $spd ? round(array_sum($spd) / count($spd) * 3.6, 1) : 0,
                        'spd_max' => $spd ? round(max($spd) * 3.6, 1) : 0,
                        'streams' => array_map('count', $S),
                        'laps'    => count($lapDefs),
                        'front'   => $fg ? [min($fg), max($fg), $shifts($S['front_gear'])] : null,
                        'rear'    => $rg ? [min($rg), max($rg), $shifts($S['rear_gear'])] : null,
                        'events'  => $evSeen ?? [],
                        'verdict' => $n >= 5,
                    ];
                } catch (Throwable $e) {
                    $fitTest = ['error' => $e->getMessage(), 'type' => $ftype, 'size' => strlen($bin)];
                }
            }
        }
    }
    $diagFiles = ['index.php', 'lib.php', 'auth_lib.php', 'garmin_webhook.php', 'garmin_lib.php', 'sync.php', 'oauth_garmin.php'];
    $diagTail = function (string $f, int $n = 60): string {
        if (!is_file($f)) return '(fichier absent — rien enregistré)';
        $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        if (!$lines) return '(vide)';
        return implode("\n", array_slice($lines, -$n));
    };
    $diagWh = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/garmin_webhook.php';
    $diagLast = json_decode((string)gcfg('garmin_webhook_last', ''), true);
?>
      <div class="flex items-center justify-between gap-3 flex-wrap">
        <div>
          <h1 class="text-2xl font-bold tracking-tight">Diagnostic</h1>
          <p class="text-sm text-muted-foreground">État du déploiement + logs serveur (php-error.log, fatals webhook) — tout ce qui est normalement caché dans data/</p>
        </div>
        <a class="btn" data-variant="outline" data-size="sm" href="?p=diag">Rafraîchir</a>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <div class="card p-5">
          <h2 class="text-base font-semibold">Déploiement</h2>
          <p class="mt-1 text-xs text-muted-foreground">PHP <?= h(PHP_VERSION) ?> · <?= h(PHP_OS) ?> · date serveur <?= date('d/m H:i') ?></p>
          <table class="mt-3 w-full text-xs">
            <tbody>
            <?php foreach ($diagFiles as $df): $mt = @filemtime(__DIR__ . '/' . $df); ?>
              <tr class="border-t"><td class="py-1 pr-2 font-mono"><?= h($df) ?></td><td class="py-1 text-right tabular-nums <?= $mt && (time() - $mt) < 86400 ? 'text-emerald-600 dark:text-emerald-400 font-medium' : 'text-muted-foreground' ?>"><?= $mt ? date('d/m H:i', $mt) : 'absent' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          <p class="mt-2 text-xs text-muted-foreground">Vert = modifié il y a moins de 24 h. Si un fichier vient d'être poussé mais reste ancien ici, le déploiement n'est pas passé.</p>
        </div>
        <div class="card p-5">
          <h2 class="text-base font-semibold">Webhook Garmin</h2>
          <p class="mt-2 text-xs break-all font-mono bg-muted rounded p-2"><?= h($diagWh) ?></p>
          <p class="mt-2 text-xs text-muted-foreground">URL à enregistrer dans le portail (le ?token= est retiré par le portail — les push sans token sont acceptés). Ouvre-la dans un navigateur : elle doit répondre un JSON avec <code>version</code>, <code>php</code> et <code>build</code>.</p>
          <p class="mt-3 text-xs font-medium">Dernière réception (global) :</p>
          <pre class="mt-1 text-xs whitespace-pre-wrap bg-muted rounded p-2 max-h-40 overflow-auto"><?= h($diagLast ? json_encode($diagLast, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '(aucune)') ?></pre>
        </div>
      </div>

      <div class="card p-5">
        <h2 class="text-base font-semibold">Testeur de fichier FIT</h2>
        <p class="mt-1 text-xs text-muted-foreground">Dépose un <strong>fichier original</strong> exporté de Garmin Connect (séance → roue dentée → « Exporter au format original » → .FIT) : il passe dans le même parser que le webhook (fit_lib.php). Si les flux s'affichent ici, le push Garmin importera exactement pareil.</p>
        <form method="post" enctype="multipart/form-data" class="mt-3 flex flex-col sm:flex-row items-start sm:items-center gap-2">
          <input type="file" name="fitfile" accept=".fit,.tcx,.gpx" class="input h-9 text-sm" required>
          <button class="btn" data-size="sm" type="submit">Tester la lecture</button>
        </form>
        <?php if ($fitTest !== null): ?>
          <?php if (!empty($fitTest['error'])): ?>
            <p class="mt-3 text-sm text-red-600 dark:text-red-400">✗ Erreur : <?= h($fitTest['error']) ?><?= isset($fitTest['type']) ? ' (format ' . h($fitTest['type']) . ', ' . (int)($fitTest['size'] / 1024) . ' Ko)' : '' ?></p>
          <?php else: ?>
            <div class="mt-3 space-y-2">
              <p class="text-sm font-medium <?= $fitTest['verdict'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400' ?>">
                <?= $fitTest['verdict'] ? '✓ Fichier lisible — le webhook l\'importera avec ces données :' : '✗ Aucune donnée exploitable — copie ce résultat pour le diagnostic' ?>
                (<?= h($fitTest['type']) ?> · <?= (int)($fitTest['size'] / 1024) ?> Ko · <?= (int)$fitTest['points'] ?> points · <?= h(fmt_dur((int)$fitTest['dur'])) ?><?= $fitTest['dist'] > 0 ? ' · ' . n($fitTest['dist'] / 1000, 2) . ' km' : '' ?><?= $fitTest['elev'] > 0 ? ' · D+ ' . n($fitTest['elev'], 0) . ' m' : '' ?><?= $fitTest['spd_max'] > 0 ? ' · vitesse moy/max ' . n($fitTest['spd_avg'], 1) . '/' . n($fitTest['spd_max'], 1) . ' km/h' : '' ?>)
              </p>
              <p class="text-xs text-muted-foreground">Flux extraits : <?= h(implode(', ', array_map(fn($k, $c) => $k . ' (' . $c . ')', array_keys($fitTest['streams']), $fitTest['streams']))) ?></p>
              <p class="text-xs text-muted-foreground">Tours appareil : <?= (int)$fitTest['laps'] ?><?= $fitTest['front'] ? ' · Dérailleur avant : ' . (int)$fitTest['front'][0] . '–' . (int)$fitTest['front'][1] . ' dents (' . (int)$fitTest['front'][2] . ' changements)' : '' ?><?= $fitTest['rear'] ? ' · Dérailleur arrière : ' . (int)$fitTest['rear'][0] . '–' . (int)$fitTest['rear'][1] . ' dents (' . (int)$fitTest['rear'][2] . ' changements)' : '' ?></p>
                        <?php $evNAMES = [0 => 'timer', 3 => 'workout', 5 => 'power_down', 6 => 'power_up', 8 => 'session', 9 => 'lap', 11 => 'battery', 26 => 'activity', 28 => 'length', 32 => 'user_marker', 36 => 'calibration', 42 => 'front_gear', 43 => 'rear_gear', 44 => 'rider_position']; $evL = []; foreach (($fitTest['events'] ?? []) as $evT => $evC) { $evL[] = ($evNAMES[$evT] ?? 'type ' . $evT) . ' × ' . $evC; } if ($evL) : ?><p class="text-xs text-muted-foreground">Événements FIT vus : <?= htmlspecialchars(implode(' · ', $evL)) ?></p><?php endif ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="card p-5">
        <h2 class="text-base font-semibold">data/php-error.log <span class="text-xs font-normal text-muted-foreground">(60 dernières lignes)</span></h2>
        <pre class="mt-2 text-xs whitespace-pre-wrap bg-muted rounded p-3 max-h-96 overflow-auto"><?= h($diagTail(__DIR__ . '/data/php-error.log')) ?></pre>
      </div>
      <div class="card p-5">
        <h2 class="text-base font-semibold">data/garmin_webhook_fatal.log <span class="text-xs font-normal text-muted-foreground">(crashs au chargement du webhook)</span></h2>
        <pre class="mt-2 text-xs whitespace-pre-wrap bg-muted rounded p-3 max-h-96 overflow-auto"><?= h($diagTail(__DIR__ . '/data/garmin_webhook_fatal.log')) ?></pre>
      </div>
    <?php foot(); exit;
}

if ($p === 'power') {
    head(t('Courbes de puissance'), 'power');
    $sport = ($_GET['sport'] ?? 'ride') === 'run' ? 'run' : 'ride';
    $isRun = $sport === 'run';

    $availableSeasons = get_seasons_list();
    $s1 = $_GET['s1'] ?? array_key_first($availableSeasons) ?? 'd90';
    $s2 = $_GET['s2'] ?? (count($availableSeasons) > 1 ? array_keys($availableSeasons)[1] : 'all');

    $data1 = get_season_mmp($s1, $sport);
    $data2 = get_season_mmp($s2, $sport);

    $c1 = $data1['curve'];
    $m1 = $data1['model'];
    $c2 = $data2['curve'];
    $m2 = $data2['model'];

    $durations = [1, 5, 10, 15, 30, 60, 120, 180, 300, 600, 1200, 1800, 3600, 5400];
    ?>
    <div class="space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold tracking-tight">Courbes de puissance & Comparaison</h1>
          <p class="text-sm text-muted-foreground">Power Duration Curve (PDC), modèle Critical Power (CP/W') et comparaison inter-saisons</p>
        </div>
        <div class="flex items-center gap-1 bg-muted p-1 rounded-lg">
          <?php foreach (['ride' => 'Vélo (Watts)', 'run' => 'Course (Vitesse)'] as $k => $l): ?>
            <a href="?p=power&sport=<?= $k ?>&s1=<?= $s1 ?>&s2=<?= $s2 ?>" class="btn text-xs <?= $sport === $k ? 'bg-background shadow-xs font-semibold' : '' ?>" data-variant="ghost" data-size="sm">
              <?= $l ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card p-4">
        <form method="get" class="flex flex-col sm:flex-row items-center gap-4">
          <input type="hidden" name="p" value="power">
          <input type="hidden" name="sport" value="<?= h($sport) ?>">

          <div class="flex items-center gap-2 w-full sm:w-auto">
            <span class="text-xs font-semibold text-cyan-500 whitespace-nowrap">● Période A :</span>
            <select class="select text-sm h-9" name="s1" onchange="this.form.submit()">
              <?php foreach ($availableSeasons as $k => $l): ?>
                <option value="<?= $k ?>" <?= $s1 === $k ? 'selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="text-xs text-muted-foreground font-bold">VS</div>

          <div class="flex items-center gap-2 w-full sm:w-auto">
            <span class="text-xs font-semibold text-rose-500 whitespace-nowrap">● Période B :</span>
            <select class="select text-sm h-9" name="s2" onchange="this.form.submit()">
              <?php foreach ($availableSeasons as $k => $l): ?>
                <option value="<?= $k ?>" <?= $s2 === $k ? 'selected' : '' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <button class="btn" data-variant="outline" data-size="sm" type="submit">Actualiser la comparaison</button>
        </form>
      </div>

      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <?php
        if ($m1 && !$isRun) {
            $diffCp = $m2 ? $m1['cp'] - $m2['cp'] : 0;
            stat_card('Puissance Critique (CP)', n($m1['cp']) . ' W', $m2 ? 'Diff. : <span class="' . ($diffCp >= 0 ? 'text-emerald-500 font-bold' : 'text-red-500 font-bold') . '">' . sprintf('%+d W', $diffCp) . '</span>' : 'Modèle CP');
            stat_card("W' (Capacité anaérobie)", n($m1['wp'] / 1000, 1) . ' kJ', $m2 ? 'Pér. B : ' . n($m2['wp'] / 1000, 1) . ' kJ' : '');
            stat_card('eFTP estimé', n($m1['eftp']) . ' W', $weight ? n($m1['eftp'] / $weight, 2) . ' W/kg' : '');
            stat_card('Pmax (Sprint 5s)', n($m1['pmax']) . ' W', $m2 ? 'Pér. B : ' . n($m2['pmax']) . ' W' : '');
        } else {
            stat_card('Modèle CP', '–', 'Données insuffisantes');
            stat_card("W'", '–', '');
            stat_card('eFTP', '–', '');
            stat_card('Pmax', '–', '');
        }
        ?>
      </div>

      <div class="card">
        <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">Superposition des courbes Power Duration Curve</h3>
            <p class="text-xs text-muted-foreground"><?= $availableSeasons[$s1] ?? $s1 ?> (Cyan) vs <?= $availableSeasons[$s2] ?? $s2 ?> (Rose)</p>
          </div>
        </header>
        <section class="p-4">
          <div class="h-96"><canvas id="pdc"></canvas></div>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Tableau comparatif détaillé & Gains / Pertes</h3>
        </header>
        <section class="p-0">
          <div class="table-container border-0 rounded-none">
            <table class="table">
              <thead>
                <tr>
                  <th>Durée</th>
                  <th><?= $availableSeasons[$s1] ?? 'Période A' ?> (Watts)</th>
                  <?= $weight ? '<th>W/kg</th>' : '' ?>
                  <th><?= $availableSeasons[$s2] ?? 'Période B' ?> (Watts)</th>
                  <th>Delta (W)</th>
                  <th>Évolution (%)</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($durations as $d):
                    $v1 = $c1[$d] ?? null;
                    $v2 = $c2[$d] ?? null;
                    if (!$v1 && !$v2) continue;
                    $diff = ($v1 !== null && $v2 !== null) ? ($v1 - $v2) : null;
                    $pct = ($diff !== null && $v2 > 0) ? ($diff / $v2) * 100 : null;
                ?>
                  <tr>
                    <td class="font-medium text-xs"><?= fmt_label($d) ?></td>
                    <td class="tabular-nums font-bold text-cyan-600 dark:text-cyan-400">
                      <?= $v1 ? ($isRun ? pace((float)$v1) . ' /km' : n($v1) . ' W') : '–' ?>
                    </td>
                    <?php if ($weight): ?>
                      <td class="tabular-nums text-xs text-muted-foreground"><?= $v1 ? n($v1 / $weight, 2) : '–' ?></td>
                    <?php endif; ?>
                    <td class="tabular-nums font-medium text-rose-600 dark:text-rose-400">
                      <?= $v2 ? ($isRun ? pace((float)$v2) . ' /km' : n($v2) . ' W') : '–' ?>
                    </td>
                    <td class="tabular-nums font-semibold text-xs">
                      <?php if ($diff !== null): ?>
                        <span class="<?= $diff >= 0 ? 'text-emerald-500' : 'text-red-500' ?>">
                          <?= sprintf('%+d W', round($diff)) ?>
                        </span>
                      <?php else: ?>–<?php endif; ?>
                    </td>
                    <td>
                      <?php if ($pct !== null): ?>
                        <span class="badge <?= $pct >= 0 ? 'bg-emerald-500/15 text-emerald-600 border border-emerald-500/30' : 'bg-red-500/15 text-red-600 border border-red-500/30' ?>">
                          <?= sprintf('%+.1f %%', $pct) ?>
                        </span>
                      <?php else: ?>–<?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>

    <script>
    const c1 = <?= json_encode($c1) ?>;
    const c2 = <?= json_encode($c2) ?>;
    const m1 = <?= json_encode($m1) ?>;
    const m2 = <?= json_encode($m2) ?>;
    const isRun = <?= json_encode($isRun) ?>;

    const allKeys = Array.from(new Set([...Object.keys(c1), ...Object.keys(c2)])).map(Number).sort((a,b)=>a-b);
    const lbl = s => s < 60 ? s + 's' : s < 3600 ? Math.round(s / 60) + 'min' : (s / 3600).toFixed(1) + 'h';

    new Chart('pdc', {
        type: 'line',
        data: {
            labels: allKeys.map(lbl),
            datasets: [
                {
                    label: '<?= addslashes($availableSeasons[$s1] ?? 'Période A') ?>',
                    data: allKeys.map(d => c1[d] || null),
                    borderColor: '#06b6d4',
                    backgroundColor: 'rgba(6, 182, 212, 0.12)',
                    fill: true,
                    tension: 0.25,
                    borderWidth: 2.5,
                    pointRadius: 3
                },
                {
                    label: '<?= addslashes($availableSeasons[$s2] ?? 'Période B') ?>',
                    data: allKeys.map(d => c2[d] || null),
                    borderColor: '#f43f5e',
                    tension: 0.25,
                    borderWidth: 2,
                    borderDash: [5, 4],
                    pointRadius: 2
                },
                ...(m1 ? [{
                    label: 'Modèle CP (Pér. A)',
                    data: allKeys.map(d => d >= 120 ? +(m1.cp + m1.wp / d).toFixed(1) : null),
                    borderColor: '#38bdf8',
                    borderDash: [2, 2],
                    pointRadius: 0
                }] : [])
            ]
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                y: { title: { display: true, text: isRun ? 'Vitesse (km/h)' : 'Puissance (Watts)' } }
            }
        }
    });
    </script>
    <?php foot(); exit;
}

/* ========================================================
   WELLNESS & SANTÉ (HRV, FC REPOS, SOMMEIL)
   ======================================================== */
if ($p === 'wellness') {
    head(t('Wellness & Récupération'), 'wellness');
    $summary = get_wellness_summary(60);
    $history = $summary['history'] ?? [];
    $todayRow = end($history) ?: null;
    ?>
    <div class="space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold tracking-tight">Wellness, Récupération & Sommeil</h1>
          <p class="text-sm text-muted-foreground">Suivi de la Variabilité de Fréquence Cardiaque (HRV rMSSD), Fréquence Cardiaque de repos et score de readiness</p>
        </div>
        <div class="flex items-center gap-2">
          <button class="btn" onclick="openWellnessModal()">
            ＋ Enregistrer une mesure
          </button>
          <button class="btn" data-variant="outline" onclick="call('sync_wellness').then(()=>location.reload()).catch(e=>alert(e.message))">
            Synchroniser intervals.icu
          </button>
        </div>
      </div>

      <?php if (isset($_GET['saved'])): ?>
        <div class="alert"><h3>Mesure enregistrée avec succès</h3></div>
      <?php endif; ?>

      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <?php
        stat_card('Score de Readiness', !empty($todayRow['readiness']) ? round($todayRow['readiness']) . ' / 100' : '–', readiness_badge($todayRow['readiness'] ?? null));
        stat_card('HRV rMSSD', !empty($todayRow['hrv']) ? round($todayRow['hrv'], 1) . ' ms' : '–', 'Baseline 45j : ' . ($summary['baseline'] ?? '–') . ' ms');
        stat_card('FC au repos', !empty($todayRow['resting_hr']) ? round($todayRow['resting_hr']) . ' bpm' : '–', 'Normal : ' . cfg('rest_hr', '48') . ' bpm');
        stat_card('Sommeil', !empty($todayRow['sleep_h']) ? n($todayRow['sleep_h'], 1) . ' h' : '–', !empty($todayRow['sleep_score']) ? 'Score : ' . round($todayRow['sleep_score']) . '/100' : '');
        ?>
      </div>

      <div class="card">
        <header class="p-4 border-b flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">Tendance HRV rMSSD & Couloir de normalité</h3>
            <p class="text-xs text-muted-foreground">Détection du surmenage parasympathique et de la fatigue nerveuse</p>
          </div>
          <div class="flex items-center gap-3 text-xs">
            <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-cyan-500"></span> HRV du jour</span>
            <span class="inline-flex items-center gap-1.5"><span class="w-3 h-0.5 bg-emerald-500"></span> Moyenne 7j</span>
            <span class="inline-flex items-center gap-1.5"><span class="w-3 h-2 bg-muted border border-dashed rounded"></span> Couloir normal</span>
          </div>
        </header>
        <section class="p-4">
          <div class="h-80"><canvas id="hrvChart"></canvas></div>
        </section>
      </div>

      <div class="grid lg:grid-cols-2 gap-6">
        <div class="card">
          <header class="p-4 border-b">
            <h3 class="text-base font-semibold">Fréquence cardiaque au repos (bpm)</h3>
            <p class="text-xs text-muted-foreground">Une élévation persistante signale fatigue ou infection</p>
          </header>
          <section class="p-4">
            <div class="h-64"><canvas id="rhrChart"></canvas></div>
          </section>
        </div>

        <div class="card">
          <header class="p-4 border-b">
            <h3 class="text-base font-semibold">Durée & Qualité du sommeil</h3>
            <p class="text-xs text-muted-foreground">Heures de sommeil et score de récupération nocturne</p>
          </header>
          <section class="p-4">
            <div class="h-64"><canvas id="sleepChart"></canvas></div>
          </section>
        </div>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Historique des entrées de santé</h3>
        </header>
        <section class="p-0">
          <div class="table-container border-0 rounded-none">
            <table class="table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Readiness</th>
                  <th>HRV</th>
                  <th>FC Repos</th>
                  <th>Sommeil</th>
                  <th>Poids</th>
                  <th>Fatigue</th>
                  <th>Stress</th>
                  <th>Courbatures</th>
                  <th>Notes</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (array_reverse($history) as $r): ?>
                  <tr>
                    <td class="font-medium text-xs whitespace-nowrap"><?= h($r['date']) ?></td>
                    <td><?= readiness_badge($r['readiness']) ?></td>
                    <td class="tabular-nums font-semibold text-xs"><?= !empty($r['hrv']) ? round($r['hrv'], 1) . ' ms' : '–' ?></td>
                    <td class="tabular-nums text-xs"><?= !empty($r['resting_hr']) ? round($r['resting_hr']) . ' bpm' : '–' ?></td>
                    <td class="tabular-nums text-xs"><?= !empty($r['sleep_h']) ? n($r['sleep_h'], 1) . ' h' : '–' ?></td>
                    <td class="tabular-nums text-xs"><?= !empty($r['weight']) ? n($r['weight'], 1) . ' kg' : '–' ?></td>
                    <td class="tabular-nums text-xs"><?= $r['fatigue'] ?? '–' ?> / 5</td>
                    <td class="tabular-nums text-xs"><?= $r['stress'] ?? '–' ?> / 5</td>
                    <td class="tabular-nums text-xs"><?= $r['soreness'] ?? '–' ?> / 5</td>
                    <td class="text-xs text-muted-foreground max-w-xs truncate"><?= h($r['comments'] ?? '') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </section>
      </div>
    </div>

    <script>
    const hist = <?= json_encode(array_values($history)) ?>;
    const D = hist.map(r => r.date);
    const upper = <?= json_encode($summary['upper_corridor'] ?? 75) ?>;
    const lower = <?= json_encode($summary['lower_corridor'] ?? 55) ?>;

    new Chart('hrvChart', {
        type: 'line',
        data: {
            labels: D,
            datasets: [
                {
                    label: 'HRV rMSSD',
                    data: hist.map(r => r.hrv),
                    borderColor: '#06b6d4',
                    pointRadius: 3,
                    backgroundColor: '#06b6d4',
                    borderWidth: 1.5,
                    tension: 0.2
                },
                {
                    label: 'Moyenne 7j',
                    data: hist.map(r => r.hrv_7d),
                    borderColor: '#10b981',
                    borderWidth: 2,
                    pointRadius: 0,
                    tension: 0.25
                },
                {
                    label: 'Limite Haute (Normal)',
                    data: D.map(() => upper),
                    borderColor: 'rgba(148, 163, 184, 0.4)',
                    borderDash: [4, 4],
                    pointRadius: 0
                },
                {
                    label: 'Limite Basse (Normal)',
                    data: D.map(() => lower),
                    borderColor: 'rgba(148, 163, 184, 0.4)',
                    borderDash: [4, 4],
                    pointRadius: 0,
                    fill: '-1',
                    backgroundColor: 'rgba(148, 163, 184, 0.08)'
                }
            ]
        },
        options: {
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { x: { ticks: { maxTicksLimit: 10 } }, y: { title: { display: true, text: 'rMSSD (ms)' } } }
        }
    });

    new Chart('rhrChart', {
        type: 'line',
        data: {
            labels: D,
            datasets: [{
                label: 'FC repos (bpm)',
                data: hist.map(r => r.resting_hr),
                borderColor: '#f43f5e',
                backgroundColor: 'rgba(244, 63, 94, 0.12)',
                fill: true,
                tension: 0.2,
                pointRadius: 2.5
            }]
        },
        options: {
            maintainAspectRatio: false,
            scales: { x: { ticks: { maxTicksLimit: 8 } }, y: { title: { display: true, text: 'bpm' } } }
        }
    });

    new Chart('sleepChart', {
        type: 'bar',
        data: {
            labels: D,
            datasets: [
                {
                    type: 'line',
                    label: 'Score Sommeil',
                    data: hist.map(r => r.sleep_score),
                    borderColor: '#a855f7',
                    borderWidth: 2,
                    pointRadius: 0,
                    yAxisID: 'y1'
                },
                {
                    label: 'Heures de sommeil',
                    data: hist.map(r => r.sleep_h),
                    backgroundColor: '#0ea5e9',
                    borderRadius: 4
                }
            ]
        },
        options: {
            maintainAspectRatio: false,
            scales: {
                x: { ticks: { maxTicksLimit: 8 } },
                y: { title: { display: true, text: 'Heures' }, min: 4, max: 11 },
                y1: { position: 'right', grid: { drawOnChartArea: false }, min: 40, max: 100 }
            }
        }
    });
    </script>
    <?php foot(); exit;
}

/* ========================================================
   CALENDRIER D'ENTRAÎNEMENT STYLE TRAININGPEAKS
   ======================================================== */
if ($p === 'atp') {
    /* ---------- Plan annuel (ATP, style TrainingPeaks) ----------
       V0 : grille hebdo prévu vs réalisé ; V1 : projection CTL/ATL/TSB depuis les séances
       planifiées + ramp rate ; V2 : phases de périodisation avec cible de TSS hebdo.
       Tout est calculé à l'affichage (atp_data, lib.php) — rien à synchroniser. */
    head(t('Plan annuel (ATP)'), 'atp');
    $atpYear = (int)($_GET['y'] ?? date('Y'));
    if ($atpYear < 2000 || $atpYear > (int)date('Y') + 2) $atpYear = (int)date('Y');
    $A = atp_data($atpYear);
    $nextRace = $A['nextRace'];
    $tsbCls = function (float $t): string {
        if ($t >= 5) return 'text-emerald-600 dark:text-emerald-400';
        if ($t >= -10) return '';
        if ($t >= -25) return 'text-amber-600 dark:text-amber-400';
        return 'text-red-600 dark:text-red-400';
    };
    $rampCls = function (?float $r): string {
        if ($r === null) return 'text-muted-foreground';
        if ($r > 8) return 'text-red-600 dark:text-red-400 font-semibold';
        if ($r > 4) return 'text-amber-600 dark:text-amber-400';
        return 'text-muted-foreground';
    };
    $ecCls = function (?float $e): string {
        if ($e === null) return 'text-muted-foreground';
        $a = abs($e);
        if ($a <= 5) return 'text-emerald-600 dark:text-emerald-400';
        if ($a <= 15) return 'text-amber-600 dark:text-amber-400';
        return 'text-red-600 dark:text-red-400';
    };
    /* Palette de phases inspirée de TrainingPeaks : Prépa bleu-gris, Base bleu,
       Build/Développement vert, Peak/Affûtage jaune, Course rouge, Transition gris.
       Détection par mots-clés dans le nom de la phase (l'utilisateur nomme librement). */
    $phaseColor = function (string $name): string {
        $n = mb_strtolower($name);
        if (preg_match('/transition|r[ée]cup|off|repos|hiver/', $n)) return '#94a3b8';
        if (preg_match('/pr[ée]pa/', $n)) return '#64748b';
        if (preg_match('/aff[ûu]t|peak|sp[ée]cifique|pole|fin/', $n)) return '#f59e0b';
        if (preg_match('/course|race|comp[ée]tition/', $n)) return '#ef4444';
        if (preg_match('/build|d[ée]velopp|construction|progress|intens/', $n)) return '#10b981';
        if (preg_match('/base|fond|endurance/', $n)) return '#0ea5e9';
        return '#6366f1';
    };
    /* Phase de la semaine (atp_phases OU calendrier) + n° de semaine dans la phase.
       On lit la grille $A['weeks'] (qui fusionne déjà les deux sources) et on compte
       les semaines consécutives de même nom pour obtenir « 2/4 ». */
    $phaseOf = function (string $ws) use ($A): ?array {
        $nbW = count($A['weeks']);
        foreach ($A['weeks'] as $i => $wk) {
            if ($wk['ws'] !== $ws) continue;
            if (empty($wk['phase'])) return null;
            $b = 0;
            for ($j = $i; $j > 0 && ($A['weeks'][$j - 1]['phase'] ?? null) === $wk['phase']; $j--) $b++;
            $a = 0;
            for ($j = $i + 1; $j < $nbW && ($A['weeks'][$j]['phase'] ?? null) === $wk['phase']; $j++) $a++;
            return ['name' => (string)$wk['phase'], 'num' => $b + 1, 'total' => $b + 1 + $a, 'src' => $wk['phaseSrc'] ?? null];
        }
        return null;
    };
    /* Prochaine course à partir du lundi de la semaine (compte à rebours style TP) */
    $nextRaceFor = function (string $ws) use ($A): ?array {
        foreach ($A['races'] as $rc) if ((string)$rc['date'] >= $ws) return $rc;
        return null;
    };
    $yStart = $atpYear . '-01-01';
    $yDays = (new DateTime($yStart))->diff(new DateTime(($atpYear + 1) . '-01-01'))->days;
    $sumPlan = 0.0; $sumReal = 0.0;
    foreach ($A['weeks'] as $wk) {
        $sumPlan += (float)$wk['planned'];
        if ($wk['past'] || $wk['current']) $sumReal += (float)$wk['real'];
    }
?>
    <div class="space-y-6">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div>
          <h1 class="text-2xl font-bold tracking-tight">Plan annuel (ATP)</h1>
          <p class="text-sm text-muted-foreground">Charge planifiée vs réalisée par semaine, projection de forme et périodisation</p>
        </div>
        <div class="flex items-center gap-1.5">
          <a class="btn" data-variant="outline" data-size="sm" href="?p=atp&y=<?= $atpYear - 1 ?>" aria-label="Année précédente">←</a>
          <span class="text-lg font-semibold tabular-nums px-1"><?= $atpYear ?></span>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=atp&y=<?= $atpYear + 1 ?>" aria-label="Année suivante">→</a>
          <a class="btn" data-variant="outline" data-size="sm" href="?p=calendar"><?= ico('calendar') ?> Calendrier</a>
        </div>
      </div>

      <?php if (isset($_GET['generated'])): ?>
      <div class="rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-700 dark:text-emerald-400"><?= (int)$_GET['generated'] ?> phases générées depuis ta prochaine course — ajuste les cibles si besoin dans « Phases de périodisation ».</div>
      <?php elseif (!empty($_GET['nogen'])): ?>
      <div class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400">Aucune course à venir dans le calendrier — ajoute d'abord une course (table « races » ou séance cochée « course ») pour générer un plan.</div>
      <?php endif; ?>

      <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <?php
        stat_card('CTL (forme)', n($A['now']['ctl'], 1), 'fitness actuelle');
        stat_card('TSB (fraîcheur)', n($A['now']['tsb'], 1), $A['now']['tsb'] >= 5 ? 'frais' : ($A['now']['tsb'] >= -10 ? 'neutre' : ($A['now']['tsb'] >= -25 ? 'fatigué' : 'épuisé')));
        stat_card('TSS prévu 7 j', n($A['weekTss7']), 'séances planifiées à venir');
        stat_card('Prochaine course', $nextRace ? date('d/m/y', strtotime((string)$nextRace['date'])) : '–',
            $nextRace ? h((string)$nextRace['name']) . ' · J+' . (int)$nextRace['days'] . ($nextRace['tsb_j7'] !== null ? ' · TSB J-7 : ' . n((float)$nextRace['tsb_j7'], 1) : '') : 'aucune course planifiée');
        ?>
      </div>

      <div class="card">
        <header class="p-4 border-b flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">Vue annuelle <?= $atpYear ?></h3>
            <p class="text-xs text-muted-foreground">Barres hebdomadaires empilées par sport — pleines = réalisé (passé), contour = planifié (à venir), contour gris = cible de la phase quand rien n'est planifié — bandeau : phases de l'année</p>
          </div>
          <div class="flex items-center gap-4 text-xs text-muted-foreground">
            <span>Prévu <b class="text-foreground tabular-nums"><?= n($sumPlan) ?></b> TSS</span>
            <span>Réalisé <b class="text-foreground tabular-nums"><?= n($sumReal) ?></b> TSS</span>
          </div>
        </header>
        <section class="p-4">
          <?php
          /* Bandeau de phases au-dessus du graphique (façon TrainingPeaks) : blocs colorés
             positionnés en % de l'année, alignés sur les mois du graphique. */
          $legend = [];
          $yEnd = $atpYear . '-12-31';
          foreach ($A['phases'] as $ph) {
              $ps = max(substr((string)$ph['start_date'], 0, 10), $yStart);
              $pe = min(substr((string)$ph['end_date'], 0, 10), $yEnd);
              if ($pe < $yStart || $ps > $yEnd) continue;
              $legend[(string)$ph['name']] = $phaseColor((string)$ph['name']);
          }
          /* Données du bar chart empilé : une barre par semaine, TSS réparti par sport.
             Passé/semaine en cours = barres PLEINES (réalisé, PMC ride/run/other) ;
             à venir = barres EN CONTOUR (planifié, même répartition par sport) — style TP. */
          $bars = ['l' => [], 'pRide' => [], 'pRun' => [], 'pOther' => [], 'fRide' => [], 'fRun' => [], 'fOther' => [], 'tgt' => []];
          foreach ($A['weeks'] as $wk) {
              $past = $wk['past'] || $wk['current'];
              $bars['l'][] = date('d/m', strtotime($wk['ws']));
              $bars['pRide'][] = $past ? (float)$wk['realS']['ride'] : null;
              $bars['pRun'][] = $past ? (float)$wk['realS']['run'] : null;
              $bars['pOther'][] = $past ? (float)$wk['realS']['other'] : null;
              $bars['fRide'][] = !$past ? (float)$wk['planS']['ride'] : null;
              $bars['fRun'][] = !$past ? (float)$wk['planS']['run'] : null;
              $bars['fOther'][] = !$past ? (float)$wk['planS']['other'] : null;
              /* Semaine future SANS rien de planifié mais avec une phase cible : barre
                 contour grise à la hauteur de la cible (sinon le graphique paraît vide
                 tant qu'aucune séance n'a été posée au calendrier — ex. année 2027). */
              $bars['tgt'][] = (!$past && $wk['planned'] == 0 && $wk['target'] !== null) ? (float)$wk['target'] : null;
          }
          ?>
          <?php if ($legend): ?>
          <div class="relative mb-3 h-6 overflow-hidden rounded-md border bg-muted/40">
            <?php foreach ($A['phases'] as $ph):
                $ps = max(substr((string)$ph['start_date'], 0, 10), $yStart);
                $pe = min(substr((string)$ph['end_date'], 0, 10), $yEnd);
                if ($pe < $yStart || $ps > $yEnd) continue;
                $left = (new DateTime($yStart))->diff(new DateTime($ps))->days / $yDays * 100;
                $width = ((new DateTime($ps))->diff(new DateTime($pe))->days + 1) / $yDays * 100;
                $pc = $phaseColor((string)$ph['name']);
            ?>
            <div class="absolute inset-y-0 flex items-center overflow-hidden" style="left:<?= $left ?>%;width:<?= $width ?>%;background:<?= $pc ?>e6" title="<?= h((string)$ph['name']) ?> : <?= date('d/m', strtotime($ps)) ?> → <?= date('d/m', strtotime($pe)) ?> · <?= n((float)$ph['weekly_tss']) ?> TSS/sem">
              <span class="px-1.5 text-[10px] font-semibold text-white truncate"><?= h((string)$ph['name']) ?></span>
            </div>
            <?php endforeach; ?>
            <?php for ($m = 1; $m < 12; $m++):
                $mx = (new DateTime($yStart))->diff(new DateTime($atpYear . '-' . str_pad((string)($m + 1), 2, '0', STR_PAD_LEFT) . '-01'))->days / $yDays * 100; ?>
            <div class="absolute inset-y-0 w-px bg-background/60" style="left:<?= $mx ?>%"></div>
            <?php endfor; ?>
          </div>
          <?php endif; ?>
          <div style="height:300px"><canvas id="atpBars"></canvas></div>
          <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-muted-foreground">
            <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:#0ea5e9"></span>Vélo</span>
            <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:#10b981"></span>Course à pied</span>
            <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:#a78bfa"></span>Autre</span>
            <span class="inline-flex items-center gap-1.5"><span class="inline-block h-2.5 w-4 rounded-sm border border-muted-foreground"></span>contour = planifié (à venir)</span>
            <span class="inline-flex items-center gap-1.5"><span class="inline-block h-2.5 w-4 rounded-sm border border-dashed border-muted-foreground/70"></span>contour gris = cible de la phase (si rien de planifié)</span>
            <?php foreach ($legend as $ln => $lc): ?>
            <span class="inline-flex items-center gap-1.5"><span class="inline-block size-2.5 rounded-sm" style="background:<?= $lc ?>"></span><?= h((string)$ln) ?></span>
            <?php endforeach; ?>
            <?php if (empty($A['phases'])): ?><span>— aucune phase définie : génère un plan ou crée des blocs en bas de page pour le bandeau</span><?php endif; ?>
          </div>
          <script>
          (function () {
            var B = <?= json_encode($bars) ?>;
            if (!window.Chart || !B.l.length) return;
            /* Barres empilées : 3 datasets pleins (réalisé) + 3 datasets contour (prévu).
               Les nulls rendent chaque semaine soit pleine soit en contour, jamais les deux. */
            var ds = function (label, data, col, hollow) {
              return { label: label, data: data, stack: 'tss', borderRadius: 1,
                       backgroundColor: hollow ? 'transparent' : col,
                       borderColor: hollow ? col : undefined, borderWidth: hollow ? 1.5 : 0,
                       barPercentage: 0.9, categoryPercentage: 0.9 };
            };
            new Chart(document.getElementById('atpBars'), {
              type: 'bar',
              data: { labels: B.l, datasets: [
                ds('Vélo réalisé', B.pRide, '#0ea5e9', false),
                ds('Course réalisé', B.pRun, '#10b981', false),
                ds('Autre réalisé', B.pOther, '#a78bfa', false),
                ds('Vélo prévu', B.fRide, '#0ea5e9', true),
                ds('Course prévu', B.fRun, '#10b981', true),
                ds('Autre prévu', B.fOther, '#a78bfa', true),
                ds('Cible phase', B.tgt, '#94a3b8', true)
              ]},
              options: { responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { display: false } },
                scales: { x: { stacked: true, ticks: { maxTicksLimit: 12, autoSkip: true }, grid: { display: false } },
                          y: { stacked: true, beginAtZero: true, title: { display: true, text: 'TSS / semaine' } } }
              }
            });
          })();
          </script>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Forme réelle & projetée <?= $atpYear ?></h3>
          <p class="text-xs text-muted-foreground">Trait plein = réalisé · pointillé = projection depuis tes séances planifiées (mêmes constantes que le PMC : CTL /42 j, ATL /7 j) — déplace ou ajoute des séances au calendrier pour voir la projection bouger</p>
        </header>
        <section class="p-4"><div style="height:320px"><canvas id="atpChart"></canvas></div></section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Grille hebdomadaire <?= $atpYear ?></h3>
          <p class="text-xs text-muted-foreground">Écart = réalisé vs prévu (semaines passées) ou prévu vs cible (semaines à venir) · Rampe = variation hebdomadaire du CTL — au-delà de +5/sem la progression est difficile à tenir, au-delà de +8 le risque de surmenage grimpe</p>
        </header>
        <section class="p-0 overflow-x-auto">
          <table class="w-full text-sm tabular-nums min-w-[1080px]">
            <thead>
              <tr class="text-[11px] uppercase tracking-wider text-muted-foreground border-b">
                <th class="text-left font-medium px-3 py-2">Semaine</th>
                <th class="text-left font-medium px-3 py-2">Période</th>
                <th class="text-right font-medium px-3 py-2">Avant course</th>
                <th class="text-left font-medium px-3 py-2">Course</th>
                <th class="text-right font-medium px-3 py-2">Cible</th>
                <th class="text-right font-medium px-3 py-2">Prévu</th>
                <th class="text-right font-medium px-3 py-2">Réalisé</th>
                <th class="text-right font-medium px-3 py-2">Écart</th>
                <th class="text-right font-medium px-3 py-2">CTL</th>
                <th class="text-right font-medium px-3 py-2">ATL</th>
                <th class="text-right font-medium px-3 py-2">TSB</th>
                <th class="text-right font-medium px-3 py-2">Rampe</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($A['weeks'] as $wk):
                $ec = null;
                if ($wk['past'] || $wk['current']) { if ($wk['planned'] > 0) $ec = ($wk['real'] - $wk['planned']) / $wk['planned'] * 100; }
                elseif ($wk['target']) { $ec = ($wk['planned'] - $wk['target']) / $wk['target'] * 100; }
            ?>
              <tr class="border-b last:border-0 <?= $wk['current'] ? 'bg-primary/5' : '' ?>">
                <td class="px-3 py-1.5 whitespace-nowrap">
                  <span class="font-medium">S<?= str_pad((string)$wk['isoweek'], 2, '0', STR_PAD_LEFT) ?></span>
                  <span class="text-[11px] text-muted-foreground ml-1"><?= date('d/m', strtotime($wk['ws'])) ?>–<?= date('d/m', strtotime($wk['we'])) ?></span>
                </td>
                <?php $pw = $phaseOf($wk['ws']); $nr = $nextRaceFor($wk['ws']); $pc2 = $pw ? $phaseColor($pw['name']) : null; ?>
                <td class="px-3 py-1.5 whitespace-nowrap"><?php if ($pw): ?><?php if (($pw['src'] ?? '') === 'calendar'): ?><span class="badge text-[10px] font-semibold" data-variant="outline" title="Phase saisie dans le calendrier (pas de cible TSS)"><?= h($pw['name']) ?> <span class="font-normal opacity-75"><?= $pw['num'] ?>/<?= $pw['total'] ?></span></span><?php else: ?><span class="badge text-[10px] font-semibold" style="background:<?= $pc2 ?>22;color:<?= $pc2 ?>;border:1px solid <?= $pc2 ?>55" title="Semaine <?= $pw['num'] ?> sur <?= $pw['total'] ?>"><?= h($pw['name']) ?> <span class="font-normal opacity-75"><?= $pw['num'] ?>/<?= $pw['total'] ?></span></span><?php endif; ?><?php else: ?><span class="text-muted-foreground/50">—</span><?php endif; ?></td>
                <td class="px-3 py-1.5 text-right whitespace-nowrap"><?php if ($nr): $wa = (int)floor((strtotime((string)$nr['date']) - strtotime($wk['ws'])) / 86400 / 7); ?><span class="<?= $wa <= 8 ? 'font-semibold text-red-600 dark:text-red-400' : 'text-muted-foreground' ?>"><?= $wa <= 0 ? 'sem. J' : $wa . ' sem' ?></span><?php else: ?><span class="text-muted-foreground/50">—</span><?php endif; ?></td>
                <td class="px-3 py-1.5 whitespace-nowrap"><?php if ($nr): $pr = (string)($nr['priority'] ?? '-'); ?><span class="inline-flex items-center gap-1 text-[11px] font-medium text-red-600 dark:text-red-400"><?= ico('flag', 'size-3') ?> <?= h((string)$nr['name']) ?></span><span class="badge text-[9px] ml-1 <?= $pr === 'A' ? 'bg-red-500/15 text-red-600 dark:text-red-400' : ($pr === 'B' ? 'bg-amber-500/15 text-amber-600 dark:text-amber-400' : 'bg-muted text-muted-foreground') ?>"><?= h($pr) ?></span><?php else: ?><span class="text-muted-foreground/50">—</span><?php endif; ?></td>
                <td class="px-3 py-1.5 text-right"><?= $wk['target'] !== null ? n($wk['target']) : '—' ?></td>
                <td class="px-3 py-1.5 text-right font-medium"><?= $wk['planned'] > 0 ? n($wk['planned']) : '—' ?></td>
                <td class="px-3 py-1.5 text-right font-medium"><?= ($wk['past'] || $wk['current']) ? n($wk['real']) : '—' ?></td>
                <td class="px-3 py-1.5 text-right <?= $ecCls($ec) ?>"><?= $ec !== null ? ($ec > 0 ? '+' : '') . n($ec) . ' %' : '—' ?></td>
                <td class="px-3 py-1.5 text-right <?= $wk['proj'] ? 'italic text-muted-foreground' : '' ?>"><?= n($wk['ctl'], 1) ?></td>
                <td class="px-3 py-1.5 text-right text-muted-foreground <?= $wk['proj'] ? 'italic' : '' ?>"><?= n($wk['atl'], 1) ?></td>
                <td class="px-3 py-1.5 text-right font-medium <?= $tsbCls((float)$wk['tsb']) ?>"><?= n($wk['tsb'], 1) ?></td>
                <td class="px-3 py-1.5 text-right <?= $rampCls($wk['ramp'] !== null ? (float)$wk['ramp'] : null) ?>"><?= $wk['ramp'] !== null ? ($wk['ramp'] > 0 ? '+' : '') . n($wk['ramp'], 1) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b flex flex-wrap items-start justify-between gap-2">
          <div>
            <h3 class="text-base font-semibold">Phases de périodisation</h3>
            <p class="text-xs text-muted-foreground">Découpe l'année en blocs avec une cible de charge hebdo (ex. Base 6 sem à 400 TSS, Développement 8 sem à 500, Affûtage 2 sem à 250) — la cible s'affiche dans la grille et sert de repère au plan</p>
          </div>
          <a class="btn shrink-0" data-variant="outline" data-size="sm" href="?p=atp&y=<?= $atpYear ?>&suggest=1">✨ Générer depuis ma prochaine course</a>
        </header>
        <section class="p-4 space-y-2">
          <?php if (!empty($_GET['suggest'])): $sug = atp_suggestion($atpYear); ?>
            <?php if ($sug): ?>
            <div class="rounded-lg border bg-muted/30 p-3 space-y-2">
              <p class="text-sm">Plan suggéré sur l'année pour <b><?= count($sug['races']) ?> course<?= count($sug['races']) > 1 ? 's' : '' ?></b> : <?= implode(' · ', array_map(fn($r) => h($r['name']) . ' (' . date('d/m', strtotime($r['date'])) . ($r['priority'] !== '-' ? ', ' . h($r['priority']) : '') . ($r['distance'] > 0 ? ', ' . n($r['distance']) . ' km' : '') . ')', $sug['races'])) ?> — charge de référence : <b class="tabular-nums"><?= $sug['base'] ?> TSS/sem</b> (moyenne réelle des 4 dernières semaines, modulée par phase)</p>
              <p class="text-xs text-muted-foreground">Appliquer REMPLACE les phases générées précédemment (elles sont marquées automatiques) — tes phases créées à la main sont conservées. Re-clique après avoir ajouté une course pour mettre le plan à jour.</p>
              <table class="w-full text-sm tabular-nums">
                <thead><tr class="text-[11px] uppercase tracking-wider text-muted-foreground border-b"><th class="text-left py-1 font-medium">Phase</th><th class="text-left py-1 font-medium">Dates</th><th class="text-left py-1 font-medium">Durée</th><th class="text-right py-1 font-medium">TSS/sem</th></tr></thead>
                <tbody>
                <?php foreach ($sug['blocks'] as $b): $nbD = (new DateTime($b['start']))->diff(new DateTime($b['end']))->days + 1; $nbW = (int)ceil($nbD / 7); ?>
                  <tr class="border-b last:border-0">
                    <td class="py-1 font-medium"><?= h($b['name']) ?></td>
                    <td class="py-1 text-muted-foreground"><?= date('d/m', strtotime($b['start'])) ?> → <?= date('d/m', strtotime($b['end'])) ?></td>
                    <td class="py-1 text-muted-foreground"><?= $nbW ?> sem</td>
                    <td class="py-1 text-right font-medium"><?= $b['weekly_tss'] ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
              <form method="post" action="?p=atp" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="atp_generate" value="1">
                <input type="hidden" name="y" value="<?= $atpYear ?>">
                <button class="btn" data-size="sm">Appliquer ce plan (<?= count($sug['blocks']) ?> phases)</button>
                <a class="btn" data-variant="ghost" data-size="sm" href="?p=atp&y=<?= $atpYear ?>">Annuler</a>
              </form>
            </div>
            <?php else: ?>
            <div class="rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-700 dark:text-amber-400">Aucune course à venir dans le calendrier — ajoute une course (table « races » ou séance cochée « course ») puis relance la génération.</div>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (empty($A['phases'])): ?><p class="text-sm text-muted-foreground">Aucune phase pour l'instant — ajoute ta première ci-dessous, génère un plan depuis ta prochaine course, ou planifie simplement tes semaines au calendrier : la projection fonctionne déjà.</p><?php endif; ?>
          <?php foreach ($A['phases'] as $ph): ?>
          <form method="post" action="?p=atp" class="flex flex-wrap items-center gap-2 rounded-lg border p-2">
            <input type="hidden" name="id" value="<?= (int)$ph['id'] ?>">
            <input class="input text-sm w-44" name="name" value="<?= h((string)$ph['name']) ?>" placeholder="Nom de la phase" aria-label="Nom de la phase">
            <input class="input text-sm" type="date" name="start_date" value="<?= h((string)$ph['start_date']) ?>" aria-label="Début">
            <span class="text-muted-foreground text-sm">→</span>
            <input class="input text-sm" type="date" name="end_date" value="<?= h((string)$ph['end_date']) ?>" aria-label="Fin">
            <label class="text-xs text-muted-foreground">Cible TSS/sem</label>
            <input class="input text-sm w-20" type="number" name="weekly_tss" value="<?= n((float)$ph['weekly_tss']) ?>" step="10" min="0" aria-label="Cible TSS par semaine">
            <button class="btn" data-size="sm">Enregistrer</button>
            <button class="btn" data-size="sm" data-variant="ghost" name="phase_del" value="<?= (int)$ph['id'] ?>" onclick="return confirm('Supprimer cette phase ?')"><?= ico('trash', 'size-4') ?></button>
          </form>
          <?php endforeach; ?>
          <form method="post" action="?p=atp" class="flex flex-wrap items-center gap-2 rounded-lg border border-dashed p-2">
            <input class="input text-sm w-44" name="name" placeholder="Nouvelle phase (ex. Base)" aria-label="Nom de la nouvelle phase">
            <input class="input text-sm" type="date" name="start_date" aria-label="Début">
            <span class="text-muted-foreground text-sm">→</span>
            <input class="input text-sm" type="date" name="end_date" aria-label="Fin">
            <label class="text-xs text-muted-foreground">Cible TSS/sem</label>
            <input class="input text-sm w-20" type="number" name="weekly_tss" placeholder="400" step="10" min="0" aria-label="Cible TSS par semaine">
            <button class="btn" data-size="sm">Ajouter</button>
          </form>
        </section>
      </div>

      <script>
      (function () {
        var D = <?= json_encode($A['chart']) ?>;
        if (!window.Chart || !D.d || !D.d.length) return;
        var fmtTick = function (v) { var l = this.getLabelForValue(v); return l ? String(l).slice(5) : ''; };
        var ds = function (label, data, color, dashed) {
          return { label: label, data: data, borderColor: color, backgroundColor: color,
                   borderWidth: dashed ? 2 : 1.6, borderDash: dashed ? [6, 4] : undefined,
                   pointRadius: 0, pointHitRadius: 8, tension: .3, spanGaps: true };
        };
        new Chart(document.getElementById('atpChart'), {
          type: 'line',
          data: { labels: D.d, datasets: [
            ds('CTL réel', D.ctlReal, '#0ea5e9', false),
            ds('ATL réel', D.atlReal, '#f59e0b', false),
            ds('TSB réel', D.tsbReal, '#10b981', false),
            ds('CTL projeté', D.ctlProj, '#0ea5e9', true),
            ds('ATL projeté', D.atlProj, '#f59e0b', true),
            ds('TSB projeté', D.tsbProj, '#10b981', true)
          ]},
          options: { responsive: true, maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { boxWidth: 12 } } },
            scales: { x: { ticks: { maxTicksLimit: 12, callback: fmtTick }, grid: { display: false } } }
          }
        });
      })();
      </script>
    </div>
    <?php foot(); exit;
}

if ($p === 'calendar') {
    head(t('Calendrier d’entraînement'), 'calendar');

    $today = date('Y-m-d');
    $mParam = $_GET['m'] ?? date('Y-m');
    $firstDayOfMonth = new DateTime($mParam . '-01');
    $yearMonth = $firstDayOfMonth->format('Y-m');
    $prevM = (clone $firstDayOfMonth)->modify('-1 month')->format('Y-m');
    $nextM = (clone $firstDayOfMonth)->modify('+1 month')->format('Y-m');

    $monthStart = clone $firstDayOfMonth;
    if ((int)$monthStart->format('N') > 1) $monthStart->modify('-' . ((int)$monthStart->format('N') - 1) . ' days');
    $monthEnd = (clone $firstDayOfMonth)->modify('last day of this month');
    if ((int)$monthEnd->format('N') < 7) $monthEnd->modify('+' . (7 - (int)$monthEnd->format('N')) . ' days');

    /* vue semaine (mobile) : le paramètre ?d= des boutons ←/→ est désormais lu (avant : toujours la semaine d'aujourd'hui) */
    $dParam = (string)($_GET['d'] ?? '');
    $weekBase = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dParam) ? new DateTime($dParam) : new DateTime('today');
    $weekStart = (clone $weekBase)->modify('monday this week');
    $weekEnd = (clone $weekStart)->modify('+6 days');
    $prevW = (clone $weekStart)->modify('-7 days')->format('Y-m-d');
    $nextW = (clone $weekStart)->modify('+7 days')->format('Y-m-d');

    $calMoisFr = [1 => t('janvier'), t('février'), t('mars'), t('avril'), t('mai'), t('juin'), t('juillet'), t('août'), t('septembre'), t('octobre'), t('novembre'), t('décembre')];
    $calJoursFr = [1 => t('Lundi'), t('Mardi'), t('Mercredi'), t('Jeudi'), t('Vendredi'), t('Samedi'), t('Dimanche')];

    $loadRange = function (string $from, string $to) use ($pdo): array {
        $byDay = [];
        $st = $pdo->prepare('SELECT ' . ACT_COLS . ' FROM activities WHERE date >= ? AND date <= ? ORDER BY date ASC');
        $st->execute([$from . 'T00:00:00', $to . 'T23:59:59']);
        foreach ($st->fetchAll() as $r) $byDay[substr($r['date'], 0, 10)]['acts'][] = $r;
        $st = $pdo->prepare('SELECT * FROM planned_workouts WHERE date >= ? AND date <= ?');
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) $byDay[$r['date']]['planned'][] = $r;
        $st = $pdo->prepare('SELECT * FROM wellness WHERE date >= ? AND date <= ?');
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) $byDay[$r['date']]['well'] = $r;
        return $byDay;
    };
    $byDayM = $loadRange($monthStart->format('Y-m-d'), $monthEnd->format('Y-m-d'));
    $byDayW = $loadRange($weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d'));

    /* PMC (CTL/ATL/TSB par jour, jusqu'à aujourd'hui) pour le rail résumé semaine */
    $pmAll = pmc(null);
    /* Banque de séances structurées (workouts) pour le drag & drop vers les jours */
    $calLib = [];
    $calCats = [];
    try {
        $calLib = $pdo->query('SELECT id, name, sport, mode, profile, duration, tss, category FROM workouts ORDER BY updated_at DESC LIMIT 300')->fetchAll();
        $calCats = wo_cat_list();
    } catch (Throwable $e) { $calLib = []; }

    /* Notes du calendrier : on charge tout ce qui chevauche min/max (mois, semaine) puis on expande jour par jour */
    $noteByDay = [];
    try {
        $nLo = min($weekStart->format('Y-m-d'), $monthStart->format('Y-m-d'));
        $nHi = max($weekEnd->format('Y-m-d'), $monthEnd->format('Y-m-d'));
        $st = $pdo->prepare('SELECT * FROM calendar_notes WHERE end_date >= ? AND start_date <= ? ORDER BY created_at ASC LIMIT 200');
        $st->execute([$nLo, $nHi]);
        $nGuard = 0;
        foreach ($st->fetchAll() as $nr) {
            $nr['sm'] = substr((string)$nr['start_date'], 0, 7);
            $nS = max((string)$nr['start_date'], $nLo);
            $nE = min((string)$nr['end_date'], $nHi);
            for ($nd = $nS; $nd <= $nE; $nd = date('Y-m-d', strtotime($nd . ' +1 day'))) {
                if ($nGuard++ > 400) break 2;
                $noteByDay[$nd][] = $nr;
            }
        }
    } catch (Throwable $e) {
        $noteByDay = [];
    }

    /* Courses / objectifs : chargées sur la plage mois + semaine, expandues jour par jour */
    $raceByDay = [];
    try {
        $rLo = min($weekStart->format('Y-m-d'), $monthStart->format('Y-m-d'));
        $rHi = max($weekEnd->format('Y-m-d'), $monthEnd->format('Y-m-d'));
        $st = $pdo->prepare('SELECT * FROM races WHERE date >= ? AND date <= ? ORDER BY date ASC');
        $st->execute([$rLo, $rHi]);
        foreach ($st->fetchAll() as $rr) $raceByDay[(string)$rr['date']][] = $rr;
    } catch (Throwable $e) {
        $raceByDay = [];
    }

    $cmpByPlan = []; $cmpByAct = []; $manualRows = []; $reserved = plan_reserved_ids();
    foreach ($pdo->query("SELECT activity_id FROM planned_workouts WHERE activity_id IS NOT NULL AND activity_id <> ''")->fetchAll(PDO::FETCH_COLUMN) as $mid) {
        $ms = $pdo->prepare('SELECT ' . ACT_COLS . ' FROM activities WHERE id=?'); $ms->execute([$mid]); if ($mr = $ms->fetch()) $manualRows[$mid] = $mr;
    }
    foreach ([$byDayM, $byDayW] as $byDay) {
        foreach ($byDay as $dd) {
            if (empty($dd['planned'])) continue;
            $pairs = plan_pair_day($dd['planned'], $dd['acts'] ?? [], $manualRows, $reserved);
            foreach ($dd['planned'] as $plRow) {
                if (!isset($pairs[$plRow['id']]) || isset($cmpByPlan[$plRow['id']])) continue;
                $pAct = $pairs[$plRow['id']];
                $cmpBudget = 10;
                $sum = plan_cmp_summary($plRow, $pAct, $cmpBudget);
                $cmpByPlan[$plRow['id']] = ['act' => $pAct, 'sum' => $sum];
                if ($sum) $cmpByAct[$pAct['id']] = ['score' => $sum['score'], 'level' => $sum['level']];
            }
        }
    }

    $lvlChip = fn(?array $sm) => $sm ? ['good' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300', 'warn' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300', 'bad' => 'bg-red-500/15 text-red-700 dark:text-red-300', 'info' => 'bg-muted text-muted-foreground'][$sm['level']] ?? 'bg-muted text-muted-foreground' : 'bg-muted text-muted-foreground';

    $renderChip = function (array $a, bool $big) use ($cmpByAct, $lvlChip): string {
        /* Séance marquée « course » (page d'analyse) : même langage visuel rouge + drapeau que les courses planifiées */
        $isRace = !empty($a['is_race']);
        $color = $isRace
            ? 'border-l-red-500 bg-red-500/10 hover:bg-red-500/15 dark:text-red-100 text-red-950'
            : match ($a['sport']) {
                'ride' => 'border-l-sky-500 bg-sky-500/10 hover:bg-sky-500/15 dark:text-sky-100 text-sky-950',
                'run' => 'border-l-emerald-500 bg-emerald-500/10 hover:bg-emerald-500/15 dark:text-emerald-100 text-emerald-950',
                'swim' => 'border-l-cyan-500 bg-cyan-500/10 hover:bg-cyan-500/15 dark:text-cyan-100 text-cyan-950',
                default => 'border-l-purple-500 bg-purple-500/10 hover:bg-purple-500/15 dark:text-purple-100 text-purple-950',
            };
        $ico = $isRace
            ? ico('flag')
            : match ($a['sport']) {
                'ride' => ico('bike'), 'run' => ico('run'), 'swim' => ico('swim'),
                default => ico('bolt'),
            };
        $titleSize = $big ? 'text-sm' : 'text-xs';
        $out = '<a href="?p=activity&id=' . h($a['id']) . '" class="block p-2 rounded-lg border-l-[3px] ' . $color . ' transition shadow-2xs">';
        $out .= '<div class="flex items-center justify-between font-semibold leading-snug ' . $titleSize . '"><span class="truncate">' . $ico . ' ' . h($a['name'] ?: $a['type']) . '</span>'
              . '<span class="shrink-0 rounded-full bg-background/70 px-1.5 py-0.5 text-[11px] font-bold tabular-nums">' . round((float)($a['tss'] ?? 0)) . '</span></div>';
        $met = '<span>⏱ ' . fmt_dur((int)$a['duration']) . '</span>';
        if (!empty($a['distance'])) $met .= '<span>' . ico('ruler') . ' ' . round((float)$a['distance'] / 1000, 1) . ' km</span>';
        if (!empty($a['elev'])) $met .= '<span>' . ico('mountain') . ' ' . round((float)$a['elev']) . ' m</span>';
        $out .= '<div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 opacity-90 tabular-nums ' . ($big ? 'text-sm' : 'text-[12px]') . '">' . $met . '</div>';
        $extra = $a['sport'] === 'run'
            ? 'allure ' . pace($a['avg_speed'] ? (float)$a['avg_speed'] : null) . '/km'
            : (!empty($a['np']) ? round((float)$a['np']) . ' W NP' : (!empty($a['avg_w']) ? round((float)$a['avg_w']) . ' W' : ''));
        if (!empty($a['avg_hr'])) $extra .= ' · ' . round((float)$a['avg_hr']) . ' bpm';
        if ($extra !== '') $out .= '<div class="text-[11px] opacity-75 tabular-nums mt-0.5">' . h($extra) . '</div>';
        if (isset($cmpByAct[$a['id']])):
            $ca = $cmpByAct[$a['id']];
            $out .= '<div class="mt-1 inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-bold ' . $lvlChip(['level' => $ca['level']]) . '">' . ico('target') . ' ' . (int)$ca['score'] . ' % du plan</div>';
        endif;
        return $out . '</a>';
    };

    /* Séances déjà envoyées vers Garmin Connect (badge ◉ bleu) */
    $gmPushed = [];
    try { $gmPushed = json_decode((string)cfg('garmin_pushed', '{}'), true) ?: []; } catch (Throwable $e) {}
    $renderPlan = function (array $pl, bool $big) use ($cmpByPlan, $lvlChip, $gmPushed): string {
        $hasStruct = !empty($pl['profile']);
        $canDrag = empty($pl['activity_id'] ?? null) && !isset($cmpByPlan[$pl['id']]);   // déjà réalisée = non déplaçable
        $isRace = !empty($pl['is_race']);
        $out = '<div class="group/pl relative p-2 rounded-lg border ' . ($isRace ? 'border-red-500/50 bg-red-500/10' : 'border-dashed border-muted-foreground/40 bg-muted/20') . ' ' . ($big ? 'text-sm' : 'text-xs') . ' leading-tight' . ($canDrag ? ' draggable-plan cursor-grab active:cursor-grabbing' : '') . '"'
             . ($canDrag ? ' data-plan-id="' . (int)$pl['id'] . '" title="Glisser vers un autre jour pour déplacer la séance"' : '') . '>';
        if (!empty($pl['icu_text']) && cfg('api_key')) {
            $sent = !empty($pl['icu_event_id']);
            $out .= '<button type="button" class="absolute right-6 top-1 flex size-5 items-center justify-center rounded text-xs hover:bg-muted ' . ($sent ? 'text-emerald-600' : 'hidden text-muted-foreground group-hover/pl:flex') . '" onclick="pushPlanned(' . (int)$pl['id'] . ')" title="' . ($sent ? 'Envoyée à intervals.icu (cliquer pour mettre à jour)' : 'Envoyer à intervals.icu') . '" aria-label="Envoyer à intervals.icu">' . ($sent ? '✓' : '↗') . '</button>';
        }
        $out .= '<button type="button" class="absolute right-1 top-1 hidden size-5 items-center justify-center rounded text-muted-foreground hover:bg-muted group-hover/pl:flex" onclick="deletePlanned(' . (int)$pl['id'] . ')" title="Supprimer la séance planifiée" aria-label="Supprimer">✕</button>';
        if ($canDrag) {
            $mtTitle = h(json_encode((string)$pl['title'], JSON_UNESCAPED_UNICODE));
            $out .= '<button type="button" class="absolute bottom-1 right-1 flex size-6 items-center justify-center rounded text-xs text-muted-foreground transition hover:bg-muted" onclick="calStartMove(\'plan\', ' . (int)$pl['id'] . ', ' . $mtTitle . ')" title="Déplacer vers un autre jour (touche le jour de destination ensuite)" aria-label="Déplacer">' . ico('plus') . '</button>';
        }
        if (isset($gmPushed[(int)$pl['id']])) {
            $out .= '<span class="absolute left-1 top-1 flex size-5 items-center justify-center rounded font-bold text-[11px] group-hover/pl:hidden" style="color:#007cc3" title="Planifiée sur Garmin Connect (calendrier → montre à la synchro)">◉</span>';
        }
        /* Coche « course » : drapeau rouge affiché si cochée (masqué au survol), bouton de bascule au survol à la même place */
        $raceLeft = isset($gmPushed[(int)$pl['id']]) ? 'left-7' : 'left-1';
        $raceTip = $isRace ? t('Séance course — cliquer pour retirer') : t('Marquer comme course');
        if ($isRace) {
            $out .= '<span class="absolute ' . $raceLeft . ' top-1 flex size-5 items-center justify-center rounded text-xs text-red-500 group-hover/pl:hidden" title="' . h($raceTip) . '">' . ico('flag') . '</span>';
        }
        $out .= '<button type="button" class="absolute ' . $raceLeft . ' top-1 hidden size-5 items-center justify-center rounded text-xs hover:bg-muted ' . ($isRace ? 'text-red-500' : 'text-muted-foreground') . ' group-hover/pl:flex" onclick="togglePlanRace(' . (int)$pl['id'] . ', ' . ($isRace ? 0 : 1) . ')" title="' . h($raceTip) . '" aria-label="' . h(t('Course')) . '">' . ico('flag') . '</button>';
        if ($hasStruct) {
            $out .= '<a href="?p=workouts&plan=' . (int)$pl['id'] . '" class="block truncate pr-8 font-semibold hover:underline" title="Ouvrir dans le builder">' . ico('grid') . ' ' . h($pl['title']) . '</a>'
                  . '<div class="mt-1">' . workout_mini_svg(json_decode($pl['profile'], true) ?: [], ($pl['tss_type'] ?? '') === 'hrtss' ? 'hr' : 'power', 160, 26) . '</div>';
        } else {
            $out .= '<div class="truncate pr-8 font-semibold text-muted-foreground">' . ico('pen') . ' ' . h($pl['title']) . '</div>';
        }
        $out .= '<div class="mt-1 flex items-center justify-between text-muted-foreground tabular-nums ' . ($big ? 'text-sm' : 'text-xs') . '"><span>⏱ ' . fmt_dur((int)$pl['duration']) . '</span><span class="font-bold">' . round((float)$pl['tss']) . ' TSS</span></div>';
        $cp = $cmpByPlan[$pl['id']] ?? null;
        if ($cp) {
            $sm = $cp['sum'];
            $out .= '<a href="?p=activity&id=' . h($cp['act']['id']) . '" class="mt-1.5 flex items-center justify-between rounded px-1.5 py-1 font-semibold ' . $lvlChip($sm) . '" title="' . h('Réalisée : ' . ($cp['act']['name'] ?: $cp['act']['type'])) . '"><span>✓ Réalisée</span><span class="tabular-nums">' . ($sm ? (int)$sm['score'] . ' %' : '…') . '</span></a>';
        } elseif ($pl['date'] < date('Y-m-d')) {
            $out .= '<div class="mt-1.5 rounded bg-red-500/10 px-1.5 py-1 font-medium text-red-600 dark:text-red-400">✗ Non réalisée</div>';
        }
        /* « Fait sans montre » : saisie manuelle (durée/TSS/notes) pour une séance du jour ou passée non réalisée */
        if (!$cp && empty($pl['activity_id']) && $pl['date'] <= date('Y-m-d')) {
            $out .= '<button type="button" class="mt-1 flex w-full items-center justify-center gap-1 rounded border border-dashed border-muted-foreground/40 px-1.5 py-0.5 text-[11px] font-medium text-muted-foreground transition hover:border-emerald-500/50 hover:text-emerald-600" onclick="planDoneOpen(' . (int)$pl['id'] . ', ' . (int)round(((int)$pl['duration']) / 60) . ', ' . round((float)$pl['tss']) . ', ' . h(json_encode((string)$pl['title'], JSON_UNESCAPED_UNICODE)) . ')" title="Marquer comme faite (saisie manuelle — sans données montre)">' . ico('check', 'inline-block size-3 shrink-0 align-[-1px]') . ' ' . t('Fait sans montre') . '</button>';
        }
        return $out . '</div>';
    };

    /* Données de santé du jour : note cliquable (sommeil, FC repos, HRV…) qui ouvre une popup de détail au lieu d'afficher les chiffres en vrac dans la case */
    $healthByDay = [];
    foreach ([$byDayM, $byDayW] as $hRange) {
        foreach ($hRange as $hDate => $hData) {
            if (!empty($hData['well'])) $healthByDay[(string)$hDate] = $hData['well'];
        }
    }
    $renderWell = function (array $w): string {
        $d = h(substr((string)($w['date'] ?? ''), 0, 10));
        return '<button type="button" class="mb-1 inline-flex max-w-full items-center gap-1.5 rounded-md border border-border/60 bg-muted/60 px-1.5 py-0.5 text-[11px] font-medium transition hover:opacity-80" onclick="openHealthModal(\'' . $d . '\')" title="' . h(t('Voir les données de santé du jour')) . '">'
            . ico('heart') . ' <span class="truncate">' . t('Donnée de santé') . '</span></button>';
    };

    $renderNote = function (array $nr) use ($NOTE_TYPES): string {
        $nt = $NOTE_TYPES[$nr['type']] ?? $NOTE_TYPES['custom'];
        $isCustom = $nr['type'] === 'custom' && $nr['label'] !== '' && $nr['label'] !== null;
        $lbl = $isCustom ? $nr['label'] : t($nt[1]);
        $notes = trim((string)($nr['notes'] ?? ''));
        $title = htmlspecialchars($isCustom ? $nr['label'] : $nt[1], ENT_QUOTES | ENT_HTML5);
        if ($notes !== '') $title .= ' — ' . htmlspecialchars($notes, ENT_QUOTES | ENT_HTML5);
        $confirm = addslashes(t('Supprimer cette note ?'));
        return '<form method="post" action="?p=calendar" class="inline-flex">'
            . '<input type="hidden" name="note_del" value="1">'
            . '<input type="hidden" name="note_id" value="' . (int)$nr['id'] . '">'
            . '<input type="hidden" name="note_m" value="' . htmlspecialchars((string)$nr['sm'], ENT_QUOTES | ENT_HTML5) . '">'
            . '<button type="submit" class="inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-[11px] font-medium max-w-full overflow-hidden text-ellipsis whitespace-nowrap ' . $nt[2] . ' transition hover:opacity-80" title="' . $title . '" onclick="return confirm(\'' . $confirm . '\')">'
            . '<span aria-hidden="true">' . $nt[0] . '</span><span class="truncate">' . htmlspecialchars((string)$lbl, ENT_QUOTES | ENT_HTML5) . '</span>'
            . '</button></form>';
    };

    $dayTssOf = function (array $dayData): float {
        $t = 0.0;
        foreach ($dayData['acts'] ?? [] as $ac) $t += (float)($ac['tss'] ?? 0);
        foreach ($dayData['planned'] ?? [] as $pl) if (empty($dayData['acts'])) $t += (float)($pl['tss'] ?? 0);
        return $t;
    };

    /* Puce course / objectif dans les cases du calendrier (couleur selon priorité A/B/C) */
    $renderRace = function (array $rr) use ($RACE_SPORTS, $RACE_PRIOS): string {
        $prio = isset($RACE_PRIOS[$rr['priority']]) ? $rr['priority'] : 'B';
        $col = $prio === 'A'
            ? 'border-l-red-500 bg-red-500/10 text-red-950 dark:text-red-100'
            : ($prio === 'B' ? 'border-l-amber-500 bg-amber-500/10 text-amber-950 dark:text-amber-100' : 'border-l-slate-400 bg-muted/40');
        $ico = $RACE_SPORTS[(string)$rr['sport']] ?? $RACE_SPORTS['other'];
        $notes = trim((string)($rr['notes'] ?? ''));
        $title = h((string)$rr['name']) . ' · ' . h($prio) . ($notes !== '' ? ' — ' . h($notes) : '');
        $confirm = addslashes(t('Supprimer cette course ?'));
        return '<div class="group/race relative flex items-center gap-1.5 rounded-lg border-l-[3px] border border-border/60 px-2 py-1 ' . $col . '" title="' . $title . '">'
            . '<span aria-hidden="true" class="shrink-0 text-sm">' . ico('flag') . '</span>'
            . '<span class="min-w-0 flex-1 truncate text-xs font-bold">' . $ico . ' ' . h((string)$rr['name']) . '</span>'
            . (!empty($rr['distance']) ? '<span class="shrink-0 text-[11px] tabular-nums opacity-80">' . n((float)$rr['distance'], 1) . ' km</span>' : '')
            . '<span class="shrink-0 rounded-full border px-1.5 py-0.5 text-[10px] font-black">' . h($prio) . '</span>'
            . '<form method="post" action="?p=calendar" class="shrink-0">'
            . '<input type="hidden" name="race_del" value="1">'
            . '<input type="hidden" name="race_id" value="' . (int)$rr['id'] . '">'
            . '<input type="hidden" name="race_m" value="' . h(substr((string)$rr['date'], 0, 7)) . '">'
            . '<button type="submit" class="hidden size-5 items-center justify-center rounded text-xs text-muted-foreground hover:bg-background/70 group-hover/race:flex" onclick="return confirm(\'' . $confirm . '\')" title="' . h(t('Supprimer la course')) . '" aria-label="Supprimer">✕</button>'
            . '</form>'
            . '</div>';
    };

    /* Phases d'entraînement par semaine (style Coros) : lues pour le mois affiché, clés = lundis */
    $calPhaseList = ['' => t('Phase…')] + array_map(fn($l) => t($l), week_phase_list());
    $calPhaseDot = ['' => 'bg-muted-foreground/30', 'prep' => 'bg-sky-500', 'base' => 'bg-blue-600', 'build' => 'bg-amber-500', 'peak' => 'bg-purple-500', 'race' => 'bg-red-500', 'recover' => 'bg-emerald-500'];
    /* Plage globale du graphique de charge (~6 mois) : alignée sur les lundis pour que chaque bande de fond couvre une semaine entière */
    $gLo = min(date('Y-m-d', strtotime($monthEnd->format('Y-m-d') . ' -179 days')), $weekStart->format('Y-m-d'));
    if ((int)(new DateTime($gLo))->format('N') > 1) $gLo = date('Y-m-d', strtotime($gLo . ' previous monday'));
    $gHi = max($monthEnd->format('Y-m-d'), $weekEnd->format('Y-m-d'));
    $calPhases = [];
    try {
        $stPh = $pdo->prepare('SELECT week_start, phase FROM calendar_weeks WHERE week_start >= ? AND week_start <= ?');
        $stPh->execute([$gLo, $gHi]);
        foreach ($stPh->fetchAll() as $pr) $calPhases[(string)$pr['week_start']] = (string)$pr['phase'];
    } catch (Throwable $e) { $calPhases = []; }

    /* Données du graphique de charge : TSS réalisé/prévu par jour sur ~6 mois (agrégé en SQL),
       puis découpé en 3 plages (semaine affichée / mois affiché / 6 mois) que le JS bascule sans reload.
       Barres = TSS du jour (réalisé plein / prévu translucide, jamais les deux : le plan compte seulement les jours sans séance réalisée), ligne = CTL (null sur le futur). */
    $yReal = []; $yPlan = [];
    try {
        $stY = $pdo->prepare('SELECT substr(date,1,10) d, SUM(tss) s FROM activities WHERE date >= ? AND date <= ? GROUP BY d');
        $stY->execute([$gLo . 'T00:00:00', $gHi . 'T23:59:59']);
        foreach ($stY->fetchAll() as $yr) $yReal[(string)$yr['d']] = (float)$yr['s'];
        $stY = $pdo->prepare('SELECT date d, SUM(tss) s FROM planned_workouts WHERE date >= ? AND date <= ? GROUP BY d');
        $stY->execute([$gLo, $gHi]);
        foreach ($stY->fetchAll() as $yr) $yPlan[(string)$yr['d']] = (float)$yr['s'];
    } catch (Throwable $e) { $yReal = []; $yPlan = []; }
    $loadSlice = function (string $from, string $to) use ($yReal, $yPlan, $pmAll, $today): array {
        $out = ['labels' => [], 'real' => [], 'plan' => [], 'ctl' => []];
        $guard = 0;
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            if (++$guard > 800) break;
            $hasActs = array_key_exists($d, $yReal);
            $out['labels'][] = date('j/n', strtotime($d));
            $out['real'][] = round($hasActs ? (float)$yReal[$d] : 0);
            $out['plan'][] = round($hasActs ? 0 : (float)($yPlan[$d] ?? 0));
            $out['ctl'][] = ($d <= $today && isset($pmAll[$d])) ? round((float)$pmAll[$d]['ctl'], 1) : null;
        }
        return $out;
    };
    $loadWeek = $loadSlice($weekStart->format('Y-m-d'), $weekEnd->format('Y-m-d'));
    $loadMonth = $loadSlice(min($monthStart->format('Y-m-d'), $weekStart->format('Y-m-d')), max($monthEnd->format('Y-m-d'), $weekEnd->format('Y-m-d')));
    $loadHalf = $loadSlice($gLo, $gHi);

    /* Couleur de fond des semaines dans le graphique : teinte très légère de la phase choisie (null = pas de phase).
       Toutes les plages commencent un lundi et finissent un dimanche : une bande = 7 index. */
    $calPhaseBg = ['' => null, 'prep' => 'rgba(14, 165, 233, 0.08)', 'base' => 'rgba(37, 99, 235, 0.08)', 'build' => 'rgba(245, 158, 11, 0.10)', 'peak' => 'rgba(168, 85, 247, 0.09)', 'race' => 'rgba(239, 68, 68, 0.09)', 'recover' => 'rgba(16, 185, 129, 0.09)'];
    $phaseBandsFor = function (string $from, int $n) use ($calPhases, $calPhaseBg): array {
        $out = []; $ws = $from;
        for ($k = 0; $k * 7 < $n; $k++) {
            $ph = $calPhases[$ws] ?? '';
            $out[] = $calPhaseBg[$ph] ?? null;
            $ws = date('Y-m-d', strtotime($ws . ' +7 days'));
        }
        return $out;
    };
    $loadWeek['bands'] = $phaseBandsFor($weekStart->format('Y-m-d'), count($loadWeek['labels']));
    $loadMonth['bands'] = $phaseBandsFor(min($monthStart->format('Y-m-d'), $weekStart->format('Y-m-d')), count($loadMonth['labels']));
    $loadHalf['bands'] = $phaseBandsFor($gLo, count($loadHalf['labels']));
    ?>
    <div class="space-y-4">
      <!-- Graphique de charge (style Coros) : barres TSS jour + courbe CTL sur la période affichée -->
      <div class="card p-4">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
          <h3 class="flex items-center gap-1.5 text-sm font-bold"><?= ico('trending-up') ?> <?= t('Charge d’entraînement') ?></h3>
          <div class="flex flex-wrap items-center justify-end gap-x-3 gap-y-2">
            <div class="flex items-center gap-3 text-[11px] text-muted-foreground">
              <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-sm bg-sky-500"></span> <?= t('TSS réalisé') ?></span>
              <span class="inline-flex items-center gap-1"><span class="size-2.5 rounded-sm bg-sky-500/25 border border-sky-500/40"></span> <?= t('TSS prévu') ?></span>
              <span class="inline-flex items-center gap-1"><span class="h-0.5 w-4 rounded bg-purple-500"></span> CTL</span>
            </div>
            <div id="calLoadRange" class="flex items-center gap-1" role="group" aria-label="<?= h(t('Période du graphique')) ?>">
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-range="week"><?= t('Semaine') ?></button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-range="month"><?= t('Mois') ?></button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-range="half">6 mois</button>
            </div>
          </div>
        </div>
        <div class="h-44 md:h-56"><canvas id="calLoad"></canvas></div>
      </div>

      <!-- Barre de navigation : Mois (desktop) / Semaine (mobile), commutée par le responsive -->
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-muted/30 p-3 rounded-xl border">
        <div class="max-md:contents">
          <div class="hidden md:flex items-center gap-2">
            <a class="btn" data-variant="outline" data-size="sm" aria-label="Mois précédent" href="?p=calendar&m=<?= $prevM ?>">←</a>
            <a class="btn" data-variant="outline" data-size="sm" href="?p=calendar">Aujourd’hui</a>
            <a class="btn" data-variant="outline" data-size="sm" aria-label="Mois suivant" href="?p=calendar&m=<?= $nextM ?>">→</a>
            <span class="text-lg font-bold ml-1 capitalize"><?= h($calMoisFr[(int)$firstDayOfMonth->format('n')] . ' ' . $firstDayOfMonth->format('Y')) ?></span>
          </div>
          <div class="flex md:hidden items-center gap-2">
            <a class="btn" data-variant="outline" data-size="sm" aria-label="Semaine précédente" href="?p=calendar&d=<?= $prevW ?>">←</a>
            <a class="btn" data-variant="outline" data-size="sm" href="?p=calendar">Aujourd’hui</a>
            <a class="btn" data-variant="outline" data-size="sm" aria-label="Semaine suivante" href="?p=calendar&d=<?= $nextW ?>">→</a>
            <span class="text-base font-bold ml-1"><?= h($weekStart->format('j') . ' ' . $calMoisFr[(int)$weekStart->format('n')] . ' – ' . $weekEnd->format('j') . ' ' . $calMoisFr[(int)$weekEnd->format('n')]) ?></span>
            <span class="text-xs font-semibold text-muted-foreground">· sem. <?= h($weekStart->format('W')) ?></span>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <?php if ($calLib || $calCats): ?>
          <button class="btn" data-variant="outline" data-size="sm" onclick="calOpenBank()" title="<?= h(t('Ouvrir la banque de séances')) ?>"><?= ico('layers') ?> <span class="hidden sm:inline"><?= t('Banque') ?></span></button>
          <?php endif; ?>
          <button class="btn" data-size="sm" onclick="openRaceModal()"><?= ico('flag') ?> <?= t('Course') ?></button>
          <button class="btn" data-size="sm" onclick="openNoteModal()"><?= ico('pen') ?> <?= t('Note') ?></button>
          <button class="btn" data-size="sm" onclick="openWorkoutModal()">＋ <?= t('Planifier') ?></button>
        </div>
      </div>

      <?php if (isset($_GET['note'])): ?>
        <?php if ($_GET['note'] === '1'): ?>
          <div class="alert"><h3><?= t('Note ajoutée au calendrier.') ?></h3></div>
        <?php else: ?>
          <div class="alert" data-variant="destructive"><h3><?= t('La note n’a pas pu être enregistrée.') ?></h3><p class="text-xs text-muted-foreground"><?= t('Un type personnalisé doit avoir un libellé.') ?></p></div>
        <?php endif; ?>
      <?php endif; ?>

      <?php
      /* ===================== BANQUE DE SÉANCES (dropdown + arborescence repliable + recherche) ===================== */
      $calGroups = [];
      foreach ($calLib as $cw) {
          $g = trim((string)($cw['category'] ?? ''));
          $calGroups[$g][] = $cw;
      }
      foreach ($calCats as $cc) if (!isset($calGroups[(string)$cc['name']])) $calGroups[(string)$cc['name']] = [];   // rubriques vides visibles aussi
      uksort($calGroups, fn($x, $y) => $x === '' ? 1 : ($y === '' ? -1 : strcasecmp($x, $y)));   // « sans rubrique » en dernier
      ?>
      <?php if ($calLib || $calCats): ?>
      <!-- Banque de séances en drawer latéral droit (fermé par défaut, ouvert via le bouton Banque de la barre de nav) -->
      <div id="bankBackdrop" class="fixed inset-0 z-40 hidden bg-black/50" onclick="calCloseBank()" aria-hidden="true"></div>
      <aside id="bankDrawer" class="fixed inset-y-0 right-0 z-50 flex w-full max-w-sm translate-x-full flex-col border-l bg-background shadow-2xl transition-transform duration-200" role="dialog" aria-modal="true" aria-label="<?= h(t('Banque de séances')) ?>">
        <header class="flex items-center justify-between border-b px-4 py-3">
          <h3 class="flex items-center gap-1.5 text-sm font-bold uppercase tracking-wider text-muted-foreground"><?= ico('layers') ?> <?= t('Banque de séances') ?> <span class="text-primary"><?= count($calLib) ?></span></h3>
          <button type="button" class="btn" data-variant="ghost" data-size="sm" onclick="calCloseBank()" aria-label="<?= h(t('Fermer')) ?>">✕</button>
        </header>
        <div class="flex-1 space-y-2 overflow-y-auto px-4 py-3">
          <div class="flex flex-wrap items-center gap-2">
            <input type="search" id="bankSearch" class="input h-8 min-w-44 flex-1 text-sm" placeholder="<?= h(t('Rechercher une séance…')) ?>" autocomplete="off">
            <button type="button" class="btn" data-size="sm" data-variant="outline" id="bankNewCat" title="<?= h(t('Créer une nouvelle rubrique')) ?>">＋ <?= t('Rubrique') ?></button>
          </div>
          <div id="bankTree" class="space-y-1.5">
          <?php if (!$calGroups): ?><p class="py-3 text-center text-sm text-muted-foreground"><?= t('Aucune séance enregistrée pour l’instant.') ?></p><?php endif; ?>
          <?php foreach ($calGroups as $gName => $items): $isNone = $gName === ''; ?>
            <details class="bank-folder group rounded-lg border bg-background" data-cat="<?= h($gName) ?>" open>
              <summary class="cursor-pointer select-none list-none px-2.5 py-1.5 text-sm font-medium flex items-center gap-2 [&::-webkit-details-marker]:hidden">
                <span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span>
                <span class="min-w-0 truncate"><?= $isNone ? ico('folder') : ico('folder-open') ?> <?= $isNone ? t('Sans rubrique') : h($gName) ?></span>
                <span class="bank-count text-xs text-muted-foreground tabular-nums">(<?= count($items) ?>)</span>
                <span class="flex-1"></span>
                <?php if (!$isNone): ?>
                <button type="button" class="bank-renamecat shrink-0 rounded px-1 text-muted-foreground hover:text-foreground" data-cat="<?= h($gName) ?>" title="<?= h(t('Renommer la rubrique')) ?>"><?= ico('pen') ?></button>
                <button type="button" class="bank-delcat shrink-0 rounded px-1 text-muted-foreground hover:text-destructive" data-cat="<?= h($gName) ?>" title="<?= h(t('Supprimer la rubrique (les séances redeviennent sans rubrique)')) ?>"><?= ico('trash') ?></button>
                <?php endif; ?>
              </summary>
              <div class="flex flex-wrap gap-2 px-2.5 pb-2.5">
                <?php foreach ($items as $cw): $cwProfile = json_decode((string)$cw['profile'], true) ?: []; ?>
                <div class="draggable-wo max-w-56 cursor-grab rounded-lg border bg-background p-2 text-xs shadow-2xs transition hover:border-foreground/30" data-wo-id="<?= (int)$cw['id'] ?>"
                     data-search="<?= h(mb_strtolower((string)$cw['name'])) ?> <?= h(mb_strtolower($gName)) ?>"
                     onclick="if (!window.__calJustDragged) location.href='?p=workouts&id=<?= (int)$cw['id'] ?>'"
                     title="<?= h(t('Cliquer : ouvrir dans le builder · Glisser : planifier sur un jour')) ?>">
                  <div class="flex items-start gap-1">
                    <div class="min-w-0 flex-1 truncate font-semibold"><?= ico('grid') ?> <?= h((string)$cw['name']) ?></div>
                    <details class="wo-move relative shrink-0" data-movemenu>
                      <summary class="cursor-pointer select-none list-none rounded px-1 leading-4 hover:bg-muted [&::-webkit-details-marker]:hidden" title="<?= h(t('Déplacer vers une rubrique')) ?>" onclick="event.stopPropagation()"><?= ico('folder-open') ?></summary>
                      <div class="absolute right-0 z-20 mt-1 w-44 rounded-lg border bg-popover p-1 text-popover-foreground shadow-md" onclick="event.stopPropagation()">
                        <p class="px-2 py-1 text-[10px] uppercase tracking-wide text-muted-foreground"><?= t('Déplacer vers…') ?></p>
                        <?php foreach ($calGroups as $mName => $mItems): if ($mName === $gName) continue; ?>
                        <button type="button" class="block w-full truncate rounded px-2 py-1 text-left text-xs hover:bg-muted" data-cat="<?= h($mName) ?>" onclick="bankMove(<?= (int)$cw['id'] ?>, this)"><?= $mName === '' ? ico('folder') . ' ' . t('Sans rubrique') : ico('folder-open') . ' ' . h($mName) ?></button>
                        <?php endforeach; ?>
                        <button type="button" class="block w-full rounded px-2 py-1 text-left text-xs font-medium text-primary hover:bg-muted" data-cat="__new__" onclick="bankMove(<?= (int)$cw['id'] ?>, this)">＋ <?= t('Nouvelle rubrique…') ?></button>
                      </div>
                    </details>
                  </div>
                  <?php if ($cwProfile): ?><div class="mt-1"><?= workout_mini_svg($cwProfile, ($cw['mode'] ?? '') === 'hr' ? 'hr' : 'power', 110, 20) ?></div><?php endif; ?>
                  <div class="mt-1 flex items-center gap-2 text-[11px] text-muted-foreground tabular-nums">
                    <span>⏱ <?= fmt_dur((int)$cw['duration']) ?></span><span class="font-bold text-foreground"><?= n((float)$cw['tss']) ?> TSS</span>
                  </div>
                  <button type="button" class="mt-1.5 inline-flex items-center gap-1 rounded-md border px-1.5 py-0.5 text-[11px] hover:bg-muted" onclick="event.stopPropagation(); calStartMove('wo', <?= (int)$cw['id'] ?>, <?= h(json_encode((string)$cw['name'], JSON_UNESCAPED_UNICODE)) ?>)">><?= ico('calendar') ?> <?= t('Planifier un jour') ?></button>
                </div>
                <?php endforeach; ?>
              </div>
            </details>
          <?php endforeach; ?>
          <p id="bankEmpty" class="hidden py-3 text-center text-sm text-muted-foreground"><?= t('Aucune séance ne correspond.') ?></p>
          </div>
        </div>
        <footer class="border-t px-4 py-2 text-[11px] text-muted-foreground"><?= t('Glisse une séance sur un jour du calendrier pour la planifier.') ?></footer>
      </aside>
      <?php endif; ?>

      <!-- Popup détail des données de santé d'un jour (ouverte par les notes "Donnée de santé" des cases) -->
      <dialog class="dialog" id="modal-health"
              onpointerdown="this.dataset.backdropPress = event.target === this"
              onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
        <div class="w-full sm:max-w-sm">
          <header class="mb-4 flex items-center justify-between border-b pb-3">
            <div>
              <h3 class="text-base font-semibold"><?= t('Donnée de santé') ?></h3>
              <p class="text-xs text-muted-foreground" id="healthDate"></p>
            </div>
            <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
          </header>
          <section id="healthBody" class="grid grid-cols-2 gap-2"></section>
        </div>
      </dialog>

      <dialog class="dialog" id="modal-plandone"
              onpointerdown="this.dataset.backdropPress = event.target === this"
              onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
        <div class="w-full sm:max-w-sm">
          <header class="mb-4 flex items-center justify-between border-b pb-3">
            <div>
              <h3 class="text-base font-semibold"><?= t('Séance faite sans montre') ?></h3>
              <p class="text-xs text-muted-foreground" id="pdTitle"></p>
            </div>
            <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
          </header>
          <section>
            <form id="pdForm" class="space-y-3">
              <input type="hidden" id="pdPlanId">
              <div class="grid grid-cols-2 gap-3">
                <div class="field">
                  <label class="text-xs font-medium"><?= t('Durée (min)') ?></label>
                  <input class="input text-sm" type="number" id="pdDuration" min="1" max="600" required>
                </div>
                <div class="field">
                  <label class="text-xs font-medium"><?= t('Charge (TSS)') ?></label>
                  <input class="input text-sm" type="number" id="pdTss" min="0" max="400" step="1">
                </div>
              </div>
              <div class="field">
                <label class="text-xs font-medium"><?= t('Ressenti / notes (facultatif)') ?></label>
                <textarea class="textarea text-sm" id="pdNotes" rows="2" maxlength="500" placeholder="<?= h(t('Ex : gainage + gainage, dur mais ok…')) ?>"></textarea>
              </div>
              <p class="text-xs text-muted-foreground"><?= t('Ces valeurs alimentent ta charge d\'entraînement et le comparatif prévu vs réalisé.') ?></p>
              <footer class="flex items-center justify-end gap-2 pt-2 border-t">
                <button class="btn" data-variant="outline" type="button" onclick="this.closest('dialog').close()"><?= t('Annuler') ?></button>
                <button class="btn" type="submit" id="pdSubmit"><?= t('Marquer comme faite') ?></button>
              </footer>
            </form>
          </section>
        </div>
      </dialog>

      <?php /* ===================== VUE SEMAINE (mobile) ===================== */ ?>
      <div class="md:hidden space-y-3">
        <?php
        $cursor = clone $weekStart;
        while ($cursor <= $weekEnd):
            $cDate = $cursor->format('Y-m-d');
            $dayData = $byDayW[$cDate] ?? [];
            $isToday = $cDate === $today;
            $dayTss = $dayTssOf($dayData);
        ?>
          <div class="rounded-xl border <?= $isToday ? 'ring-2 ring-primary/70 bg-primary/5 border-primary/30' : 'bg-background' ?> shadow-xs">
            <header class="flex items-center justify-between gap-2 px-3.5 pt-3 pb-2 border-b border-border/50">
              <div class="flex items-center gap-2.5 min-w-0">
                <span class="w-11 shrink-0 text-sm font-bold uppercase tracking-wide text-muted-foreground"><?= h(mb_substr($calJoursFr[(int)$cursor->format('N')], 0, 3)) ?></span>
                <span class="grid place-items-center size-9 shrink-0 rounded-full text-lg font-bold <?= $isToday ? 'bg-primary text-primary-foreground' : 'text-foreground' ?>"><?= (int)$cursor->format('j') ?></span>
                <?php if ($isToday): ?><span class="badge">Aujourd’hui</span><?php endif; ?>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <?php if ($dayTss > 0): ?><span class="rounded-full bg-muted px-2.5 py-1 text-xs font-bold tabular-nums"><?= round($dayTss) ?> TSS</span><?php endif; ?>
                <button type="button" onclick="openWorkoutModal('<?= $cDate ?>')" class="btn" data-variant="ghost" data-size="sm" aria-label="Ajouter une séance le <?= $cDate ?>" title="Ajouter une séance">＋</button>
              </div>
            </header>
            <section class="p-3 space-y-2 cal-drop" data-date="<?= $cDate ?>">
              <?php if (!empty($dayData['well'])) echo $renderWell($dayData['well']); ?>
              <?php foreach ($raceByDay[$cDate] ?? [] as $rr) echo $renderRace($rr); ?>
              <?php foreach ($noteByDay[$cDate] ?? [] as $nt) echo $renderNote($nt); ?>
              <?php if (empty($dayData['acts']) && empty($dayData['planned'])): ?>
                <p class="py-3 text-center text-sm text-muted-foreground">Aucune séance</p>
              <?php endif; ?>
              <?php foreach ($dayData['planned'] ?? [] as $pl) echo $renderPlan($pl, true); ?>
              <?php foreach ($dayData['acts'] ?? [] as $ac) echo $renderChip($ac, true); ?>
            </section>
          </div>
        <?php $cursor->modify('+1 day'); endwhile; ?>

        <div class="rounded-xl border bg-muted/40 p-4">
          <div class="flex items-center justify-between border-b pb-2 mb-3">
            <span class="text-xs font-bold uppercase tracking-wider text-muted-foreground">Semaine <?= h($weekStart->format('W')) ?></span>
            <span class="text-xl font-black text-primary tabular-nums"><?= round(array_sum(array_map($dayTssOf, $byDayW))) ?> TSS</span>
          </div>
          <?php $mWsKey = $weekStart->format('Y-m-d'); $mCurPhase = $calPhases[$mWsKey] ?? ''; ?>
          <div class="mb-3 flex items-center gap-1.5">
            <span class="cal-phase-dot size-2 shrink-0 rounded-full <?= $calPhaseDot[$mCurPhase] ?? 'bg-muted-foreground/30' ?>" data-week="<?= $mWsKey ?>"></span>
            <select class="cal-phase-sel w-full min-w-0 rounded-md border bg-background px-1.5 py-1 text-xs font-semibold text-foreground" data-week="<?= $mWsKey ?>" onchange="calSetPhase(this)" title="<?= h(t('Phase d’entraînement de la semaine')) ?>">
              <?php foreach ($calPhaseList as $pk => $pl): ?><option value="<?= h($pk) ?>" <?= $pk === $mCurPhase ? 'selected' : '' ?>><?= h($pl) ?></option><?php endforeach; ?>
            </select>
          </div>
          <?php
          $wt = ['dur' => 0, 'ride' => 0.0, 'rideT' => 0, 'run' => 0.0, 'runT' => 0, 'swim' => 0.0];
          foreach ($byDayW as $dd) foreach ($dd['acts'] ?? [] as $ac) {
              $wt['dur'] += (int)($ac['duration'] ?? 0);
              if ($ac['sport'] === 'ride') { $wt['ride'] += (float)($ac['distance'] ?? 0); $wt['rideT'] += (int)($ac['duration'] ?? 0); }
              elseif ($ac['sport'] === 'run') { $wt['run'] += (float)($ac['distance'] ?? 0); $wt['runT'] += (int)($ac['duration'] ?? 0); }
              elseif ($ac['sport'] === 'swim') $wt['swim'] += (float)($ac['distance'] ?? 0);
          }
          ?>
          <?php
          $pmWEnd = $weekEnd->format('Y-m-d') > $today ? $today : $weekEnd->format('Y-m-d');
          $pmWRow = $pmAll[$pmWEnd] ?? null;
          $wTssPlan = 0.0;
          foreach ($byDayW as $dd) foreach ($dd['planned'] ?? [] as $pl) $wTssPlan += (float)($pl['tss'] ?? 0);
          ?>
          <div class="grid grid-cols-2 gap-3 text-sm">
            <div><p class="text-xs text-muted-foreground">Volume total</p><p class="font-bold tabular-nums"><?= fmt_dur($wt['dur']) ?></p></div>
            <?php if ($pmWRow): ?>
            <div><p class="text-xs text-muted-foreground">Forme / Fraîcheur (PMC)</p><p class="font-bold tabular-nums"><?= n($pmWRow['ctl'], 1) ?> · <?= sprintf('%+.0f', $pmWRow['tsb']) ?></p></div>
            <?php endif; ?>
            <?php if ($wTssPlan > 0): ?><div><p class="text-xs text-muted-foreground">Charge planifiée</p><p class="font-semibold text-sky-600 dark:text-sky-400 tabular-nums"><?= round($wTssPlan) ?> TSS</p></div><?php endif; ?>
            <?php if ($wt['ride'] > 0): ?><div class="text-sky-600 dark:text-sky-400"><p class="text-xs opacity-80"><?= ico('bike') ?> Vélo</p><p class="font-semibold tabular-nums"><?= round($wt['ride'] / 1000, 1) ?> km (<?= fmt_dur($wt['rideT']) ?>)</p></div><?php endif; ?>
            <?php if ($wt['run'] > 0): ?><div class="text-emerald-600 dark:text-emerald-400"><p class="text-xs opacity-80"><?= ico('run') ?> Course</p><p class="font-semibold tabular-nums"><?= round($wt['run'] / 1000, 1) ?> km (<?= fmt_dur($wt['runT']) ?>)</p></div><?php endif; ?>
            <?php if ($wt['swim'] > 0): ?><div class="text-cyan-600 dark:text-cyan-400"><p class="text-xs opacity-80"><?= ico('swim') ?> Natation</p><p class="font-semibold tabular-nums"><?= round($wt['swim']) ?> m</p></div><?php endif; ?>
          </div>
        </div>
      </div>

      <?php /* ===================== VUE MOIS (desktop) ===================== */ ?>
      <div class="hidden md:block">
        <div class="border rounded-xl overflow-hidden bg-background shadow-xs">
          <div class="grid grid-cols-8 border-b bg-muted/60 text-center text-xs font-bold uppercase tracking-wide divide-x divide-border">
            <div class="py-3">Lun</div><div class="py-3">Mar</div><div class="py-3">Mer</div><div class="py-3">Jeu</div><div class="py-3">Ven</div><div class="py-3">Sam</div><div class="py-3">Dim</div>
            <div class="py-3 bg-muted/90 text-primary text-[11px]">Résumé semaine</div>
          </div>

          <?php
          $cursor = clone $monthStart;
          while ($cursor <= $monthEnd):
              $wActs = [];
              for ($i = 0; $i < 7; $i++) {
                  $wActs[] = ['date' => $cursor->format('Y-m-d'), 'in_month' => $cursor->format('Y-m') === $yearMonth, 'is_today' => $cursor->format('Y-m-d') === $today, 'day_num' => (int)$cursor->format('j'), 'data' => $byDayM[$cursor->format('Y-m-d')] ?? []];
                  $cursor->modify('+1 day');
              }
              $weekTss = 0.0; $weekDuration = 0; $weekDistRide = 0.0; $weekDistRun = 0.0; $weekDistSwim = 0.0; $weekTimeRide = 0; $weekTimeRun = 0;
              foreach ($wActs as $wd) foreach ($wd['data']['acts'] ?? [] as $ac) {
                  $weekTss += (float)($ac['tss'] ?? 0); $weekDuration += (int)($ac['duration'] ?? 0);
                  if ($ac['sport'] === 'ride') { $weekDistRide += (float)($ac['distance'] ?? 0); $weekTimeRide += (int)$ac['duration']; }
                  elseif ($ac['sport'] === 'run') { $weekDistRun += (float)($ac['distance'] ?? 0); $weekTimeRun += (int)$ac['duration']; }
                  elseif ($ac['sport'] === 'swim') $weekDistSwim += (float)($ac['distance'] ?? 0);
              }
              $weekNum = $wActs[0]['date'] ? date('W', strtotime($wActs[0]['date'])) : '';
              /* rail résumé : charge planifiée + PMC en fin de semaine (aujourd'hui si semaine en cours) */
              $weekTssPlan = 0.0;
              foreach ($wActs as $wd) foreach ($wd['data']['planned'] ?? [] as $pl) $weekTssPlan += (float)($pl['tss'] ?? 0);
              $pmEndDay = $wActs[6]['date'] > $today ? $today : $wActs[6]['date'];
              $pmRow = $pmAll[$pmEndDay] ?? null;
          ?>
          <div class="grid grid-cols-8 divide-x divide-border border-b last:border-b-0">
            <?php foreach ($wActs as $wd):
                $dayData = $wd['data'];
            ?>
              <div class="p-2.5 flex flex-col justify-between min-h-[180px] <?= $wd['is_today'] ? 'bg-primary/5 ring-1 ring-primary/60 ring-inset' : ($wd['in_month'] ? 'hover:bg-muted/15' : 'bg-muted/20 opacity-50') ?> transition relative group cal-drop" data-date="<?= $wd['date'] ?>">
                <div class="flex items-center justify-between mb-2">
                  <span class="<?= $wd['is_today'] ? 'grid place-items-center size-7 rounded-full bg-primary text-primary-foreground' : '' ?> text-sm font-bold tabular-nums"><?= $wd['day_num'] ?></span>
                  <div class="flex items-center gap-1.5">
                    <?php if (($dt = $dayTssOf($dayData)) > 0): ?><span class="text-[11px] font-bold px-1.5 py-0.5 rounded-full bg-muted text-muted-foreground tabular-nums"><?= round($dt) ?></span><?php endif; ?>
                    <button type="button" onclick="openWorkoutModal('<?= $wd['date'] ?>')" class="size-5 rounded hover:bg-muted text-muted-foreground flex items-center justify-center text-sm opacity-60 group-hover:opacity-100 transition" title="Ajouter une séance">+</button>
                  </div>
                </div>

                <?php if (!empty($dayData['well'])) echo $renderWell($dayData['well']); ?>

                <div class="flex-1 space-y-2 overflow-y-auto max-h-[320px]">
                  <?php foreach ($raceByDay[$wd['date']] ?? [] as $rr) echo $renderRace($rr); ?>
                  <?php foreach ($noteByDay[$wd['date']] ?? [] as $nt) echo $renderNote($nt); ?>
                  <?php foreach ($dayData['planned'] ?? [] as $pl) echo $renderPlan($pl, false); ?>
                  <?php foreach ($dayData['acts'] ?? [] as $ac) echo $renderChip($ac, false); ?>
                </div>
              </div>
            <?php endforeach; ?>

            <div class="p-3.5 bg-muted/40 flex flex-col justify-between border-l border-border">
              <div>
                <div class="flex items-center justify-between border-b pb-1.5 mb-2.5">
                  <span class="text-[11px] font-bold text-muted-foreground uppercase tracking-wider">Sem. <?= $weekNum ?></span>
                  <span class="text-base font-black text-primary tabular-nums"><?= round($weekTss) ?></span>
                </div>
                <?php $wsKey = $wActs[0]['date']; $curPhase = $calPhases[$wsKey] ?? ''; ?>
                <div class="mb-2 flex items-center gap-1.5">
                  <span class="cal-phase-dot size-2 shrink-0 rounded-full <?= $calPhaseDot[$curPhase] ?? 'bg-muted-foreground/30' ?>" data-week="<?= $wsKey ?>"></span>
                  <select class="cal-phase-sel w-full min-w-0 rounded-md border bg-background px-1 py-0.5 text-[11px] font-semibold text-foreground" data-week="<?= $wsKey ?>" onchange="calSetPhase(this)" title="<?= h(t('Phase d’entraînement de la semaine')) ?>">
                    <?php foreach ($calPhaseList as $pk => $pl): ?><option value="<?= h($pk) ?>" <?= $pk === $curPhase ? 'selected' : '' ?>><?= h($pl) ?></option><?php endforeach; ?>
                  </select>
                </div>
                <div class="space-y-2 text-xs">
                  <div class="flex items-center justify-between gap-1"><span class="text-muted-foreground">Volume</span><span class="font-bold tabular-nums"><?= fmt_dur($weekDuration) ?></span></div>
                  <?php if ($weekTssPlan > 0): ?><div class="flex items-center justify-between gap-1"><span class="text-muted-foreground">Prévu</span><span class="font-semibold text-sky-600 dark:text-sky-400 tabular-nums"><?= round($weekTssPlan) ?> TSS</span></div><?php endif; ?>
                  <?php if ($weekDistRide > 0): ?><div class="flex items-center justify-between gap-1 text-sky-600 dark:text-sky-400"><span><?= ico('bike') ?></span><span class="font-semibold tabular-nums"><?= round($weekDistRide / 1000, 1) ?> km</span></div><?php endif; ?>
                  <?php if ($weekDistRun > 0): ?><div class="flex items-center justify-between gap-1 text-emerald-600 dark:text-emerald-400"><span><?= ico('run') ?></span><span class="font-semibold tabular-nums"><?= round($weekDistRun / 1000, 1) ?> km</span></div><?php endif; ?>
                  <?php if ($weekDistSwim > 0): ?><div class="flex items-center justify-between gap-1 text-cyan-600 dark:text-cyan-400"><span><?= ico('swim') ?></span><span class="font-semibold tabular-nums"><?= round($weekDistSwim) ?> m</span></div><?php endif; ?>
                </div>
                <?php if ($pmRow): ?>
                <div class="mt-2 grid grid-cols-3 gap-1 border-t border-border/60 pt-2 text-center">
                  <div><p class="text-[10px] text-muted-foreground">Forme</p><p class="font-bold tabular-nums"><?= n($pmRow['ctl'], 1) ?></p></div>
                  <div><p class="text-[10px] text-muted-foreground">Fatigue</p><p class="font-bold tabular-nums"><?= n($pmRow['atl'], 1) ?></p></div>
                  <div><p class="text-[10px] text-muted-foreground">Fraîcheur</p><p class="font-bold tabular-nums <?= $pmRow['tsb'] > 5 ? 'text-emerald-600 dark:text-emerald-400' : ($pmRow['tsb'] < -30 ? 'text-red-600 dark:text-red-400' : '') ?>"><?= sprintf('%+.0f', $pmRow['tsb']) ?></p></div>
                </div>
                <?php endif; ?>
              </div>
              <div class="mt-3 pt-2.5 border-t border-border/60">
                <div class="text-[11px] text-muted-foreground flex justify-between"><span>Charge</span><span class="font-medium"><?= $weekTss > 400 ? 'Élevée' : ($weekTss > 250 ? 'Modérée' : 'Récup') ?></span></div>
                <div class="w-full bg-muted rounded-full h-2 mt-1.5 overflow-hidden"><div class="bg-primary h-2 rounded-full" style="width: <?= min(100, round(($weekTss / 600) * 100)) ?>%"></div></div>
              </div>
            </div>
          </div>
          <?php endwhile; ?>
        </div>
      </div>
    </div>

    <?php /* ===================== Drag & drop (souris + tactile) ===================== */ ?>
    <style>
      .cal-drop-active { outline: 2px dashed var(--primary); outline-offset: -3px; }
      .cal-cat-active { outline: 2px dashed var(--primary); outline-offset: -3px; background: color-mix(in srgb, var(--primary) 8%, transparent); }
      .cal-move-target { outline: 2px dashed var(--primary); outline-offset: -3px; cursor: pointer; }
      .draggable-plan, .draggable-wo { -webkit-user-select: none; user-select: none; -webkit-touch-callout: none; }
      #calDnDGhost { position: fixed; z-index: 9999; pointer-events: none; opacity: .92; transform: rotate(2deg); box-shadow: 0 12px 30px rgba(0,0,0,.28); }
      #calMoveBar { animation: calMoveIn .15s ease-out; }
      @keyframes calMoveIn { from { opacity: 0; transform: translate(-50%, 8px); } to { opacity: 1; transform: translate(-50%, 0); } }
    </style>
    <script>
    (() => {
      const st = { el: null, type: '', id: 0, ghost: null, active: false, sx: 0, sy: 0, timer: null, touch: false, over: null, overFolder: null, moved: false };
      const drops = () => document.querySelectorAll('.cal-drop');
      async function send(action, params) {
        const r = await fetch('sync.php', { method: 'POST', body: new URLSearchParams({ action, ...params }) });
        let j = null; try { j = await r.json(); } catch (e) {}
        if (!r.ok || !j || !j.ok) { alert('Déplacement impossible : ' + ((j && j.error) || ('HTTP ' + r.status))); return false; }
        if (j.push && j.push.length) {                       /* envoi auto intervals.icu / Garmin */
          const ok = j.push.filter(x => x.ok).map(x => '✓ ' + x.target);
          const ko = j.push.filter(x => !x.ok).map(x => '✗ ' + x.target + ' : ' + (x.error || '?'));
          try { NOTIF_NS.toast({ level: ko.length ? 'warn' : 'good', title: 'Séance planifiée', body: ok.concat(ko).join(' · ') }); } catch (e) {}
        }
        location.reload(); return true;
      }
      function begin(x, y) {
        if (st.active || !st.el) return;
        st.active = true; window.__calJustDragged = true;
        const r = st.el.getBoundingClientRect();
        const g = st.el.cloneNode(true);
        g.id = 'calDnDGhost';
        g.style.cssText += ';width:' + Math.max(90, Math.min(r.width, 240)) + 'px;top:' + (y - 18) + 'px;left:' + (x - 90) + 'px';
        document.body.appendChild(g);
        st.ghost = g;
        st.el.style.opacity = '.35';
        drops().forEach(c => { if (!c.contains(st.el)) c.classList.add('cal-drop-active'); });
        /* dossiers de rubriques de la banque : cibles si on glisse une séance de la bibliothèque */
        if (st.type === 'wo') {
          document.querySelectorAll('.bank-folder').forEach(f => { if (!f.contains(st.el)) f.classList.add('cal-cat-active'); });
        }
        if (window.bankDim) window.bankDim(true);   // estompe le drawer banque s'il est ouvert (laisse voir les jours)
      }
      function end(cancelled) {
        if (st.timer) { clearTimeout(st.timer); st.timer = null; }
        if (st.ghost) { st.ghost.remove(); st.ghost = null; }
        if (st.el) st.el.style.opacity = '';
        document.querySelectorAll('.cal-drop-active').forEach(c => c.classList.remove('cal-drop-active'));
        document.querySelectorAll('.cal-cat-active').forEach(c => c.classList.remove('cal-cat-active'));
        if (window.bankDim) window.bankDim(false);
        const cell = cancelled ? null : st.over;
        const folder = cancelled ? null : st.overFolder;
        const wasActive = st.active, type = st.type, id = st.id;
        st.active = false; st.el = null; st.over = null; st.overFolder = null;
        if (folder && wasActive && type === 'wo' && id) {       /* déposé sur un dossier de rubrique */
          const cat = folder.dataset.cat || '';
          if (!folder.querySelector('.draggable-wo[data-wo-id="' + id + '"]')) {
            send('wo_cat_move', { id, category: cat });
            setTimeout(() => { window.__calJustDragged = false; }, 300);
            return;
          }
        }
        if (cell && wasActive && id) {
          const date = cell.dataset.date || '';
          if (date && type === 'plan') { send('plan_move', { id, date }); setTimeout(() => { window.__calJustDragged = false; }, 300); return; }
          if (date && type === 'wo')   { send('plan_from_workout', { workout_id: id, date }); setTimeout(() => { window.__calJustDragged = false; }, 300); return; }
        }
        if (wasActive) setTimeout(() => { window.__calJustDragged = false; }, 200); else window.__calJustDragged = false;
      }

      /* ---- Mode "jour cible" (secours mobile / précision) : tap sur Déplacer puis tap sur le jour ---- */
      let move = null;   // {type, id, title}
      const bar = document.createElement('div');
      bar.id = 'calMoveBar';
      bar.className = 'hidden fixed bottom-3 left-1/2 -translate-x-1/2 z-50 flex-wrap items-center gap-3 rounded-full border bg-popover px-4 py-2 shadow-lg';
      bar.style.display = 'none';
      bar.innerHTML = '<span id="calMoveTxt" class="text-sm font-medium"></span>' +
                      '<button type="button" id="calMoveCancel" class="border rounded-full px-3 py-1 text-xs hover:bg-muted">Annuler</button>';
      document.body.appendChild(bar);
      document.addEventListener('click', e => {
        if (e.target.closest && e.target.closest('#calMoveCancel')) { calEndMove(); return; }
        if (!move) return;
        const cell = e.target.closest ? e.target.closest('.cal-drop') : null;
        if (cell) {
          e.preventDefault(); e.stopPropagation();
          const date = cell.dataset.date || '';
          const m = move; calEndMove();
          if (date && m) {
            if (m.type === 'plan') send('plan_move', { id: m.id, date });
            else send('plan_from_workout', { workout_id: m.id, date });
          }
          return;
        }
        if (!e.target.closest || !e.target.closest('.draggable-plan, .draggable-wo')) calEndMove();  // tap ailleurs = annule
      });
      window.calStartMove = function (type, id, title) {
        if (st.active) return;
        if (window.calCloseBank) window.calCloseBank();   // mode "jour cible" : referme le drawer pour voir les jours
        move = { type, id, title: title || '' };
        const txt = document.getElementById('calMoveTxt');
        if (txt) txt.textContent = (type === 'wo' ? 'Touche le jour où planifier' : 'Touche le jour de destination') + ' : ' + (title || '') + ' (Annuler en touchant ailleurs)';
        bar.classList.remove('hidden'); bar.style.display = 'flex';
        document.querySelectorAll('.cal-drop').forEach(c => c.classList.add('cal-move-target'));
      };
      function calEndMove() {
        move = null;
        bar.classList.add('hidden'); bar.style.display = 'none';
        document.querySelectorAll('.cal-move-target').forEach(c => c.classList.remove('cal-move-target'));
      }
      document.addEventListener('pointerdown', e => {
        if (e.button !== undefined && e.button > 0) return;
        const src = e.target.closest ? e.target.closest('.draggable-plan, .draggable-wo') : null;
        if (!src || (e.target.closest && e.target.closest('button, a, form, select, input, textarea'))) return;
        st.el = src; st.type = src.classList.contains('draggable-wo') ? 'wo' : 'plan';
        st.id = st.type === 'wo' ? (src.dataset.woId || '') : (src.dataset.planId || '');
        st.sx = e.clientX; st.sy = e.clientY; st.touch = (e.pointerType === 'touch'); st.moved = false;
        if (st.touch) st.timer = setTimeout(() => { st.timer = null; if (!st.moved) begin(st.sx, st.sy); }, 300);
      });
      document.addEventListener('pointermove', e => {
        if (!st.el) return;
        const dx = e.clientX - st.sx, dy = e.clientY - st.sy;
        if (!st.active) {
          if (Math.hypot(dx, dy) > 8) st.moved = true;            // scroll ou mouvement : on annule le long-press
          if (st.touch || Math.hypot(dx, dy) < 4) return;
          begin(e.clientX, e.clientY); return;
        }
        e.preventDefault();
        st.ghost.style.left = (e.clientX - st.ghost.offsetWidth / 2) + 'px';
        st.ghost.style.top = (e.clientY - 20) + 'px';
        const hit = document.elementFromPoint(e.clientX, e.clientY);
        const cell = hit && hit.closest ? hit.closest('.cal-drop') : null;
        const fold = (!cell && hit && hit.closest) ? hit.closest('.bank-folder') : null;
        if (st.over && st.over !== cell) st.over.classList.remove('cal-drop-active');
        st.over = cell;
        if (cell) cell.classList.add('cal-drop-active');
        if (st.overFolder && st.overFolder !== fold) st.overFolder.classList.remove('cal-cat-active');
        st.overFolder = fold;
        if (fold) fold.classList.add('cal-cat-active');
      }, { passive: false });
      document.addEventListener('touchmove', e => { if (st.active) e.preventDefault(); }, { passive: false });
      document.addEventListener('pointerup', e => { if (st.el) end(false); });
      document.addEventListener('pointercancel', e => { if (st.el) end(true); });
      document.addEventListener('keydown', e => { if (e.key === 'Escape' && st.el) end(true); });
    })();
    </script>
    <script>
    /* ===== Graphique de charge (mois affiché) + drawer banque + phase d'entraînement par semaine ===== */
    (function () {
      const el = document.getElementById('calLoad');
      if (!el || !window.Chart) return;
      const RANGES = {
        week: <?= json_encode($loadWeek) ?>,
        month: <?= json_encode($loadMonth) ?>,
        half: <?= json_encode($loadHalf) ?>,
      };
      const css = getComputedStyle(document.documentElement);
      const txt = css.getPropertyValue('--muted-foreground').trim() || '#71717a';
      const ds = r => [
        { type: 'line', label: 'CTL', data: r.ctl, borderColor: '#8b5cf6', borderWidth: 2, pointRadius: 0, pointHoverRadius: 4, cubicInterpolationMode: 'monotone', spanGaps: true, order: 1, stack: 'ctl' },
        { label: 'TSS réalisé', data: r.real, backgroundColor: '#0ea5e9', borderRadius: 2, categoryPercentage: 0.75, barPercentage: 0.9, order: 3, stack: 'tss' },
        { label: 'TSS prévu', data: r.plan, backgroundColor: 'rgba(14,165,233,.25)', borderColor: 'rgba(14,165,233,.55)', borderWidth: 1, borderRadius: 2, categoryPercentage: 0.75, barPercentage: 0.9, order: 4, stack: 'tss' },
      ];
      /* Bandes de fond par semaine : teinte de la phase d'entraînement (7 index par bande, dessinées sous les données) */
      const phaseBgPlugin = {
        id: 'phaseBg',
        beforeDatasetsDraw(chart) {
          const bands = chart.options.plugins && chart.options.plugins.phaseBg && chart.options.plugins.phaseBg.bands;
          if (!bands || !bands.length) return;
          const area = chart.chartArea, x = chart.scales && chart.scales.x;
          if (!area || !x) return;
          const n = chart.data.labels.length; if (!n) return;
          const per = (area.right - area.left) / n;
          const ctx = chart.ctx;
          ctx.save();
          bands.forEach((c, k) => {
            if (!c) return;
            const i0 = 7 * k; if (i0 >= n) return;
            const i1 = Math.min(n, i0 + 7);
            ctx.fillStyle = c;
            ctx.fillRect(area.left + i0 * per, area.top, (i1 - i0) * per, area.bottom - area.top);
          });
          ctx.restore();
        },
      };
      let chart = null;
      function build(key) {
        const r = RANGES[key] || RANGES.month;
        if (chart) { chart.data = { labels: r.labels, datasets: ds(r) }; chart.options.plugins.phaseBg = { bands: r.bands || [] }; chart.update(); return; }
        chart = new Chart(el, {
          type: 'bar',
          plugins: [phaseBgPlugin],
          data: { labels: r.labels, datasets: ds(r) },
          options: {
            maintainAspectRatio: false, animation: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
              x: { stacked: true, grid: { display: false }, border: { display: false }, ticks: { color: txt, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 14 } },
              y: { stacked: true, beginAtZero: true, grid: { display: false }, border: { display: false }, ticks: { color: txt, font: { size: 10 }, maxTicksLimit: 6 } },
            },
            plugins: {
              phaseBg: { bands: r.bands || [] },
              legend: { display: false },
              tooltip: { callbacks: { label: c => ' ' + c.dataset.label + ' : ' + (c.parsed.y === null || c.parsed.y === undefined ? '–' : c.parsed.y) } },
            },
          },
        });
      }
      function mark(key) {
        document.querySelectorAll('#calLoadRange button').forEach(b => {
          if (b.dataset.range === key) b.removeAttribute('data-variant'); else b.dataset.variant = 'outline';
        });
      }
      document.querySelectorAll('#calLoadRange button').forEach(b => b.addEventListener('click', () => {
        const key = b.dataset.range;
        if (!RANGES[key]) return;
        try { localStorage.calLoadRange = key; } catch (e) {}
        build(key); mark(key);
      }));
      let init = 'half';
      try { init = localStorage.calLoadRange || 'half'; } catch (e) {}
      if (!RANGES[init]) init = 'half';
      build(init); mark(init);
    })();

    /* ===== Popup "Donnée de santé" d'un jour du calendrier ===== */
    const HEALTH_ICONS = { moon: '<?= ico('moon') ?>', heart: '<?= ico('heart') ?>', pulse: '<?= ico('pulse') ?>', scale: '<?= ico('scale') ?>', gauge: '<?= ico('gauge') ?>', battery: '<?= ico('battery') ?>', alert: '<?= ico('alert') ?>', bolt: '<?= ico('bolt') ?>', pen: '<?= ico('pen') ?>' };
    const HEALTH_DATA = <?= json_encode($healthByDay) ?>;
    function openHealthModal(dateStr) {
      const d = document.getElementById('modal-health'); if (!d) return;
      const w = HEALTH_DATA[dateStr] || null;
      const t = document.getElementById('healthDate');
      if (t) { try { t.textContent = new Date(dateStr + 'T00:00:00').toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }); } catch (e) { t.textContent = dateStr; } }
      const b = document.getElementById('healthBody');
      if (b) {
        if (!w) {
          b.innerHTML = '<p class="col-span-2 py-4 text-center text-sm text-muted-foreground"><?= t('Aucune donnée de santé pour ce jour.') ?></p>';
        } else {
          const has = v => v !== null && v !== undefined && v !== '';
          const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
          const items = [
            [HEALTH_ICONS.moon, 'Sommeil', has(w.sleep_sec) ? String(Math.round(w.sleep_sec / 360) / 10).replace('.', ',') + ' h' + (has(w.sleep_score) ? ' · score ' + Math.round(w.sleep_score) : '') : null],
            [HEALTH_ICONS.pulse, 'FC repos', has(w.resting_hr) ? Math.round(w.resting_hr) + ' bpm' : null],
            [HEALTH_ICONS.heart, 'HRV', has(w.hrv) ? Math.round(w.hrv) + ' ms' : null],
            [HEALTH_ICONS.scale, 'Poids', has(w.weight) ? String(Math.round(w.weight * 10) / 10).replace('.', ',') + ' kg' : null],
            [HEALTH_ICONS.gauge, 'Readiness', has(w.readiness) ? Math.round(w.readiness) + '/100' : null],
            [HEALTH_ICONS.battery, 'Fatigue', has(w.fatigue) ? w.fatigue + '/5' : null],
            [HEALTH_ICONS.alert, 'Stress', has(w.stress) ? w.stress + '/5' : null],
            [HEALTH_ICONS.bolt, 'Courbatures', has(w.soreness) ? w.soreness + '/4' : null],
          ];
          let html = '';
          items.forEach(it => {
            if (it[2] === null) return;
            html += '<div class="rounded-lg border p-2.5"><p class="flex items-center gap-1 text-[11px] text-muted-foreground">' + it[0] + ' ' + it[1] + '</p><p class="mt-0.5 font-bold tabular-nums">' + it[2] + '</p></div>';
          });
          if (w.comments) html += '<div class="col-span-2 rounded-lg border p-2.5"><p class="flex items-center gap-1 text-[11px] text-muted-foreground">' + HEALTH_ICONS.pen + ' Sensations / Notes</p><p class="mt-0.5 text-sm">' + esc(w.comments) + '</p></div>';
          if (!html) html = '<p class="col-span-2 py-4 text-center text-sm text-muted-foreground"><?= t('Aucune donnée de santé pour ce jour.') ?></p>';
          b.innerHTML = html;
        }
      }
      d.showModal();
    }

    function calOpenBank() {
      const d = document.getElementById('bankDrawer'); if (!d) return;
      d.classList.remove('translate-x-full');
      const b = document.getElementById('bankBackdrop'); if (b) b.classList.remove('hidden');
      document.body.style.overflow = 'hidden';
      const s = document.getElementById('bankSearch'); if (s) setTimeout(() => s.focus(), 220);
    }
    function calCloseBank() {
      const d = document.getElementById('bankDrawer'); if (!d) return;
      d.classList.add('translate-x-full');
      const b = document.getElementById('bankBackdrop'); if (b) b.classList.add('hidden');
      document.body.style.overflow = '';
    }
    /* Pendant un drag depuis le drawer : on l'estompe et on masque le backdrop pour que
       elementFromPoint atteigne les cases du calendrier en dessous (mobile comme desktop). */
    function bankDim(on) {
      const d = document.getElementById('bankDrawer'); if (!d) return;
      d.classList.toggle('opacity-40', on);
      d.classList.toggle('pointer-events-none', on);
      const b = document.getElementById('bankBackdrop');
      if (b) b.classList.toggle('hidden', on || d.classList.contains('translate-x-full'));
    }
    document.addEventListener('keydown', e => { if (e.key === 'Escape') calCloseBank(); });

    const CAL_PHASE_DOT = <?= json_encode($calPhaseDot) ?>;
    async function calSetPhase(sel) {
      const wk = sel.dataset.week || '', ph = sel.value || '';
      try {
        const r = await fetch('sync.php', { method: 'POST', body: new URLSearchParams({ action: 'week_phase_set', week: wk, phase: ph }) });
        let j = null; try { j = await r.json(); } catch (e) {}
        if (!r.ok || !j || !j.ok) throw new Error((j && j.error) || ('HTTP ' + r.status));
        document.querySelectorAll('.cal-phase-dot[data-week="' + wk + '"]').forEach(d => {
          d.className = 'cal-phase-dot size-2 shrink-0 rounded-full ' + (CAL_PHASE_DOT[ph] || CAL_PHASE_DOT['']);
        });
      } catch (e) {
        alert('Phase non enregistrée : ' + e.message);
        location.reload();
      }
    }
    </script>
    <script>
    /* ===== Banque de séances : recherche live, rubriques (+/suppression/déplacement/renommage) ===== */
    async function togglePlanRace(id, v) {
      try { await call('plan_race', { id, val: v }); location.reload(); } catch (e) { alert(e.message); }
    }
    /* ===== Séance faite sans montre : saisie manuelle durée/TSS/notes ===== */
    function planDoneOpen(planId, durMin, tss, title) {
      document.getElementById('pdPlanId').value = planId;
      document.getElementById('pdDuration').value = durMin || '';
      document.getElementById('pdTss').value = tss || '';
      document.getElementById('pdNotes').value = '';
      document.getElementById('pdTitle').textContent = title || '';
      document.getElementById('modal-plandone').showModal();
    }
    document.getElementById('pdForm')?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const b = document.getElementById('pdSubmit');
      b.disabled = true;
      try {
        await call('plan_done', {
          plan_id: document.getElementById('pdPlanId').value,
          duration: document.getElementById('pdDuration').value,
          tss: document.getElementById('pdTss').value,
          notes: document.getElementById('pdNotes').value,
        });
        location.reload();
      } catch (e) { alert(e.message); b.disabled = false; }
    });
    async function bankRenameCat(btn) {
      const cat = btn.dataset.cat || '';
      const name = prompt('Nouveau nom de la rubrique :', cat);
      if (name === null) return;
      const nn = name.trim();
      if (!nn || nn === cat) return;
      try { await call('wo_cat_rename', { name: cat, new: nn }); location.reload(); } catch (e) { alert(e.message); }
    }
    async function bankMove(id, btn) {
      const dd = btn.closest('details[data-movemenu]'); if (dd) dd.open = false;
      let cat = btn.dataset.cat || '';
      if (cat === '__new__') {
        const name = prompt('Nom de la nouvelle rubrique :');
        if (name === null || !name.trim()) return;
        try { await call('wo_cat_add', { name }); } catch (e) { alert(e.message); return; }
        cat = name.trim();
      }
      try { await call('wo_cat_move', { id, category: cat }); location.reload(); } catch (e) { alert(e.message); }
    }
    (function () {
      const newBtn = document.getElementById('bankNewCat');
      newBtn && newBtn.addEventListener('click', async () => {
        const name = prompt('Nom de la nouvelle rubrique :');
        if (name === null || !name.trim()) return;
        try { await call('wo_cat_add', { name }); location.reload(); } catch (e) { alert(e.message); }
      });
      document.querySelectorAll('.bank-renamecat').forEach(b => b.addEventListener('click', async e => {
        e.preventDefault(); e.stopPropagation();
        bankRenameCat(b);
      }));
      document.querySelectorAll('.bank-delcat').forEach(b => b.addEventListener('click', async e => {
        e.preventDefault(); e.stopPropagation();
        const cat = b.dataset.cat || '';
        if (!confirm('Supprimer la rubrique « ' + cat + ' » ? Les séances redeviennent sans rubrique.')) return;
        try { await call('wo_cat_del', { name: cat }); location.reload(); } catch (e2) { alert(e2.message); }
      }));
      const inp = document.getElementById('bankSearch');
      inp && inp.addEventListener('input', () => {
        const q = inp.value.trim().toLowerCase();
        let anyVisible = false;
        document.querySelectorAll('#bankTree .bank-folder').forEach(f => {
          let vis = 0;
          f.querySelectorAll('[data-search]').forEach(it => {
            const hit = !q || (it.dataset.search || '').indexOf(q) !== -1;
            it.classList.toggle('hidden', !hit);
            if (hit) vis++;
          });
          if (q !== '') f.open = vis > 0;                 // recherche : dossiers ouverts automatiquement
          f.classList.toggle('hidden', vis === 0);
          if (vis > 0) anyVisible = true;
          const cnt = f.querySelector('.bank-count');
          if (cnt && q !== '') cnt.textContent = '(' + vis + ')';
        });
        const empty = document.getElementById('bankEmpty');
        if (empty) empty.classList.toggle('hidden', anyVisible);
      });
    })();
    </script>
    <?php foot(); exit;
}

/* ========================================================
   ZONES PHYSIOLOGIQUES (POWER & HR)
   ======================================================== */
/* ================= ENTRAÎNEMENTS (Workout Builder) ================= */
if ($p === 'workouts') {
    head(t('Entraînements'), 'workouts');
    $woId = (int)($_GET['id'] ?? 0); $planId = (int)($_GET['plan'] ?? 0);
    $woData = null; $planDate = null; $notice = '';
    if ($woId) {
        $st = $pdo->prepare('SELECT * FROM workouts WHERE id=?'); $st->execute([$woId]); $r = $st->fetch();
        if ($r) $woData = ['id' => (int)$r['id'], 'name' => $r['name'], 'sport' => $r['sport'], 'mode' => $r['mode'], 'unit' => $r['unit'], 'notes' => $r['notes'], 'structure' => json_decode($r['structure'] ?: '[]', true) ?: []];
        else $notice = 'Séance introuvable.';
    } elseif ($planId) {
        $st = $pdo->prepare('SELECT * FROM planned_workouts WHERE id=?'); $st->execute([$planId]); $r = $st->fetch();
        if ($r && !empty($r['structure'])) {
            $woData = ['id' => null, 'name' => $r['title'], 'sport' => $r['sport'] === 'run' ? 'run' : 'ride', 'mode' => ($r['tss_type'] ?? '') === 'hrtss' ? 'hr' : 'power', 'unit' => 'pct', 'notes' => $r['notes'], 'structure' => json_decode($r['structure'], true) ?: []];
            $planDate = $r['date']; $notice = 'Copie de la séance planifiée du ' . $r['date'] . ' : modifiez-la puis enregistrez-la ou planifiez-la à nouveau.';
        } else $notice = 'Cette séance planifiée n’a pas de structure (créée depuis le calendrier).';
    }
    $lib = $pdo->query('SELECT id, name, sport, mode, profile, duration, tss, if_, category FROM workouts ORDER BY updated_at DESC')->fetchAll();
    $libCats = wo_cat_list();
    $woCfg = ['ftp' => (float)cfg('ftp', 250), 'hasFtp' => (bool)cfg('ftp'), 'lthr' => (float)cfg('lthr', 170), 'hasLthr' => (bool)cfg('lthr'),
              'rest' => (float)cfg('rest_hr', 55), 'today' => date('Y-m-d'), 'planDate' => $planDate, 'workout' => $woData];
    ?>
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Entraînements</h1>
        <p class="text-sm text-muted-foreground">Construisez une séance structurée à la puissance ou à la fréquence cardiaque, puis planifiez-la ou exportez-la.</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <select id="woTemplates" class="select h-8 w-56 text-sm" aria-label="Modèles"></select>
        <button type="button" id="woNew" class="btn" data-variant="outline" data-size="sm">Nouveau</button>
        <button type="button" id="woSave" class="btn" data-size="sm"><?= ico('save') ?> Enregistrer</button>
        <button type="button" id="woPlanBtn" class="btn" data-variant="outline" data-size="sm"><?= ico('calendar') ?> Planifier</button>
        <button type="button" id="woExportBtn" class="btn" data-variant="outline" data-size="sm"><?= ico('download') ?> Exporter</button>
        <button type="button" id="woImportBtn" class="btn" data-variant="outline" data-size="sm" title="Importer des séances au format JSON intervals.icu (plusieurs fichiers possibles)"><?= ico('upload') ?> Importer JSON</button>
        <input type="file" id="woImportFile" accept=".json,application/json" multiple class="hidden">
      </div>
    </div>

    <?php if (isset($_GET['saved'])): ?><div class="alert"><h2>Séance enregistrée dans la bibliothèque</h2></div><?php endif; ?>
    <?php if (isset($_GET['imported'])): ?><div class="alert"><h2><?= (int)$_GET['imported'] ?> séance(s) importée(s) dans la bibliothèque</h2><p class="text-xs text-muted-foreground">Vérifiez durée, TSS et zones dans le builder — valeurs estimées à l'import.</p></div><?php endif; ?>
    <?php if ($notice): ?><div class="alert"><h2><?= h($notice) ?></h2></div><?php endif; ?>

    <div class="grid gap-6 lg:grid-cols-5">
      <div class="space-y-4 lg:col-span-2">
        <div class="card">
          <header class="p-4 border-b"><h3 class="text-base font-semibold">Séance</h3></header>
          <section class="space-y-3 p-4">
            <div class="grid grid-cols-3 gap-3">
              <div class="col-span-2"><label class="text-xs font-medium">Nom</label><input id="woName" class="input text-sm" maxlength="80" placeholder="Ex : Sweet Spot 3×15"></div>
              <div><label class="text-xs font-medium">Discipline</label><select id="woSport" class="select text-sm"><option value="ride">Vélo</option><option value="run">Course</option></select></div>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
              <div class="flex items-center gap-1" role="group" aria-label="Mode de cible">
                <button type="button" class="btn" data-size="sm" data-mode="power"><?= ico('bolt') ?> Puissance</button>
                <button type="button" class="btn" data-size="sm" data-mode="hr" data-variant="outline"><?= ico('heart') ?> Fréquence cardiaque</button>
              </div>
              <div class="flex items-center gap-1" role="group" aria-label="Unité">
                <button type="button" class="btn" data-size="sm" data-unit="pct">% FTP</button>
                <button type="button" class="btn" data-size="sm" data-unit="abs" data-variant="outline">Watts</button>
              </div>
            </div>
            <p class="text-xs text-muted-foreground" id="woModeHint"></p>
            <div><label class="text-xs font-medium">Description / consignes (optionnel)</label><textarea id="woNotes" class="textarea text-sm" rows="2" maxlength="2000" placeholder="Objectif de la séance, cadence, ressenti…"></textarea></div>
          </section>
        </div>
        <div class="card">
          <header class="p-4 border-b flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-base font-semibold">Étapes</h3>
            <div class="flex flex-wrap gap-1">
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-add="warmup">＋ Échauffement</button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-add="work">＋ Effort</button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-add="rest">＋ Récup</button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-add="steady">＋ Palier</button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" data-add="cooldown">＋ Retour au calme</button>
              <button type="button" class="btn" data-size="sm" data-add="repeat"><?= ico('repeat') ?> Bloc répété</button>
            </div>
          </header>
          <section class="p-4"><div id="woSteps" class="space-y-2"></div></section>
        </div>
      </div>

      <div class="lg:col-span-3">
        <div class="card lg:sticky lg:top-20">
          <header class="p-4 border-b"><h3 class="text-base font-semibold">Profil de la séance</h3><p class="text-xs text-muted-foreground">Cliquez sur une barre pour retrouver son étape. Les plages (min–max) apparaissent en bande plus claire.</p></header>
          <section class="space-y-4 p-4">
            <p id="woWarn" class="text-xs text-amber-600 dark:text-amber-400"></p>
            <div id="woTiles" class="grid grid-cols-2 gap-3 sm:grid-cols-4"></div>
            <div class="relative w-full">
              <div id="woChart" class="w-full"></div>
              <div id="woTip" class="pointer-events-none absolute z-10 rounded-md border bg-popover px-3 py-2 text-xs text-popover-foreground shadow-md" style="display:none"></div>
            </div>
            <div id="woZones"></div>
          </section>
        </div>
      </div>
    </div>

    <?php
    /* ===================== BIBLIOTHÈQUE (arborescence repliable + recherche + rubriques) ===================== */
    $libGroups = [];
    foreach ($lib as $w) {
        $g = trim((string)($w['category'] ?? ''));
        $libGroups[$g][] = $w;
    }
    foreach ($libCats as $lc) if (!isset($libGroups[(string)$lc['name']])) $libGroups[(string)$lc['name']] = [];   // rubriques vides visibles aussi
    uksort($libGroups, fn($x, $y) => $x === '' ? 1 : ($y === '' ? -1 : strcasecmp($x, $y)));   // « sans rubrique » en dernier
    ?>
    <div class="space-y-3" id="libSection">
      <div class="flex flex-wrap items-center gap-2">
        <h2 class="text-lg font-semibold">Bibliothèque <span class="text-sm font-normal text-muted-foreground">(<?= count($lib) ?>)</span></h2>
        <input type="search" id="libSearch" class="input h-8 min-w-44 max-w-72 flex-1 text-sm" placeholder="<?= h(t('Rechercher une séance…')) ?>" autocomplete="off">
        <button type="button" class="btn" data-size="sm" data-variant="outline" id="libNewCat" title="<?= h(t('Créer une nouvelle rubrique')) ?>">＋ <?= t('Rubrique') ?></button>
      </div>
      <?php if (!$lib): ?>
        <p class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">Aucune séance enregistrée pour l’instant.</p>
      <?php else: ?>
      <div id="libTree" class="space-y-2">
      <?php foreach ($libGroups as $gName => $items): $isNone = $gName === ''; ?>
        <details class="lib-folder group rounded-xl border bg-background" data-cat="<?= h($gName) ?>" open>
          <summary class="cursor-pointer select-none list-none px-3 py-2 text-sm font-semibold flex items-center gap-2 rounded-xl hover:bg-muted/40 [&::-webkit-details-marker]:hidden">
            <span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span>
            <span class="min-w-0 truncate"><?= $isNone ? ico('folder') : ico('folder-open') ?> <?= $isNone ? t('Sans rubrique') : h($gName) ?></span>
            <span class="bank-count text-xs font-normal text-muted-foreground tabular-nums">(<?= count($items) ?>)</span>
            <span class="flex-1"></span>
            <?php if (!$isNone): ?>
            <button type="button" class="lib-renamecat shrink-0 rounded px-1 text-muted-foreground hover:text-foreground" data-cat="<?= h($gName) ?>" title="<?= h(t('Renommer la rubrique')) ?>"><?= ico('pen') ?></button>
            <button type="button" class="lib-delcat shrink-0 rounded px-1 text-muted-foreground hover:text-destructive" data-cat="<?= h($gName) ?>" title="<?= h(t('Supprimer la rubrique (les séances redeviennent sans rubrique)')) ?>"><?= ico('trash') ?></button>
            <?php endif; ?>
          </summary>
          <div class="grid gap-4 px-3 pb-3 sm:grid-cols-2 xl:grid-cols-3">
          <?php foreach ($items as $w): ?>
            <div class="lib-card card p-4 space-y-2 <?= (int)$w['id'] === $woId ? 'ring-2 ring-primary' : '' ?>"
                 draggable="true" data-wo-id="<?= (int)$w['id'] ?>"
                 data-search="<?= h(mb_strtolower((string)$w['name'])) ?> <?= h(mb_strtolower($gName)) ?>">
              <div class="flex items-start justify-between gap-2">
                <a href="?p=workouts&id=<?= (int)$w['id'] ?>" class="min-w-0 flex-1 truncate font-semibold leading-tight hover:underline"><?= $w['sport'] === 'run' ? ico('run') : ico('bike') ?> <?= h($w['name']) ?></a>
                <details class="wo-move relative shrink-0" data-movemenu>
                  <summary class="cursor-pointer select-none list-none rounded px-1 hover:bg-muted [&::-webkit-details-marker]:hidden" title="<?= h(t('Déplacer vers une rubrique')) ?>"><?= ico('folder-open') ?></summary>
                  <div class="absolute right-0 z-20 mt-1 w-44 rounded-lg border bg-popover p-1 text-popover-foreground shadow-md">
                    <p class="px-2 py-1 text-[10px] uppercase tracking-wide text-muted-foreground"><?= t('Déplacer vers…') ?></p>
                    <?php foreach ($libGroups as $mName => $mItems): if ($mName === $gName) continue; ?>
                    <button type="button" class="block w-full truncate rounded px-2 py-1 text-left text-xs hover:bg-muted" data-cat="<?= h($mName) ?>" onclick="libMove(<?= (int)$w['id'] ?>, this)"><?= $mName === '' ? ico('folder') . ' ' . t('Sans rubrique') : ico('folder-open') . ' ' . h($mName) ?></button>
                    <?php endforeach; ?>
                    <button type="button" class="block w-full rounded px-2 py-1 text-left text-xs font-medium text-primary hover:bg-muted" data-cat="__new__" onclick="libMove(<?= (int)$w['id'] ?>, this)">＋ <?= t('Nouvelle rubrique…') ?></button>
                  </div>
                </details>
                <span class="badge shrink-0" data-variant="secondary"><?= $w['mode'] === 'hr' ? ico('heart') . ' FC' : ico('bolt') . ' Watts' ?></span>
              </div>
              <?= workout_mini_svg(json_decode($w['profile'] ?: '[]', true) ?: [], $w['mode'], 240, 44) ?>
              <div class="flex items-center justify-between text-xs text-muted-foreground tabular-nums">
                <span>⏱ <?= fmt_dur((int)$w['duration']) ?></span><span><?= round((float)$w['tss']) ?> TSS</span><span>IF <?= $w['if_'] !== null ? number_format((float)$w['if_'], 2) : '–' ?></span>
              </div>
              <div class="flex gap-1 pt-1">
                <a class="btn" data-size="sm" data-variant="outline" href="?p=workouts&id=<?= (int)$w['id'] ?>"><?= t('Ouvrir') ?></a>
                <a class="btn" data-size="sm" data-variant="outline" href="?p=workouts&id=<?= (int)$w['id'] ?>#plan"><?= ico('calendar') ?> <?= t('Planifier') ?></a>
                <span class="flex-1"></span>
                <button type="button" class="btn" data-size="icon-sm" data-variant="ghost" title="<?= t('Supprimer') ?>" aria-label="<?= t('Supprimer') ?>" onclick="deleteWorkout(<?= (int)$w['id'] ?>)"><?= ico('trash') ?></button>
              </div>
            </div>
          <?php endforeach; ?>
          </div>
        </details>
      <?php endforeach; ?>
      <p id="libEmpty" class="hidden py-6 text-center text-sm text-muted-foreground"><?= t('Aucune séance ne correspond.') ?></p>
      </div>
      <?php endif; ?>
    </div>

    <dialog class="dialog" id="woExportDlg"
            onpointerdown="this.dataset.backdropPress = event.target === this"
            onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
      <div class="sm:max-w-xl w-full">
        <header class="flex items-center justify-between pb-3 border-b mb-4">
          <div><h3 class="text-base font-semibold">Exporter la séance</h3><p class="text-xs text-muted-foreground">Collez le texte dans la description d’un entraînement intervals.icu, ou téléchargez un fichier.</p></div>
          <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
        </header>
        <section class="space-y-3">
          <textarea id="woText" class="textarea font-mono text-xs" rows="12" readonly></textarea>
          <div class="flex flex-wrap gap-2">
            <button type="button" class="btn" data-size="sm" id="woCopy">Copier le texte</button>
            <button type="button" class="btn" data-size="sm" data-variant="outline" id="woDlTxt"><?= ico('download') ?> .txt</button>
            <button type="button" class="btn" data-size="sm" data-variant="outline" id="woDlZwo"><?= ico('download') ?> .zwo (Zwift)</button>
            <button type="button" class="btn" data-size="sm" data-variant="outline" id="woDlMrc"><?= ico('download') ?> .mrc (% FTP)</button>
            <button type="button" class="btn" data-size="sm" data-variant="outline" id="woDlErg"><?= ico('download') ?> .erg (watts)</button>
          </div>
        </section>
      </div>
    </dialog>

    <dialog class="dialog" id="woPlanDlg"
            onpointerdown="this.dataset.backdropPress = event.target === this"
            onclick="if (event.target === this && this.dataset.backdropPress === 'true') this.close()">
      <div class="sm:max-w-sm w-full">
        <header class="flex items-center justify-between pb-3 border-b mb-4">
          <h3 class="text-base font-semibold">Planifier au calendrier</h3>
          <button type="button" class="btn" data-variant="ghost" data-size="icon" onclick="this.closest('dialog').close()">✕</button>
        </header>
        <section class="space-y-4">
          <div><label class="text-xs font-medium">Date</label><input type="date" id="woPlanDate" class="input text-sm"></div>
          <label class="flex items-start gap-2 text-sm"><input type="checkbox" id="woPush" class="mt-1" <?= cfg('api_key') ? 'checked' : 'disabled' ?>>
            <span>Envoyer aussi à intervals.icu<br><span class="text-xs text-muted-foreground"><?= cfg('api_key') ? 'La séance sera créée dans votre calendrier intervals.icu (mise à jour si elle existe déjà).' : 'Clé API non configurée (Paramètres).' ?></span></span></label>
          <p class="text-xs text-destructive" id="woPlanMsg"></p>
          <button type="button" class="btn w-full" id="woPlanGo">Planifier</button>
        </section>
      </div>
    </dialog>
    <div id="woToast" style="display:none"></div>

    <script>window.WO_CFG = <?= json_encode($woCfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
    <script src="assets/workout-builder.js"></script>
    <style>.lib-folder.lib-droptarget { outline: 2px dashed var(--primary); outline-offset: -3px; }</style>
    <script>
    /* ===== Bibliothèque : recherche live, rubriques (+/suppression/déplacement/renommage), glisser-déposer vers les dossiers ===== */
    async function libRenameCat(btn) {
      const cat = btn.dataset.cat || '';
      const name = prompt('Nouveau nom de la rubrique :', cat);
      if (name === null) return;
      const nn = name.trim();
      if (!nn || nn === cat) return;
      try { await call('wo_cat_rename', { name: cat, new: nn }); location.reload(); } catch (e) { alert(e.message); }
    }
    async function libMove(id, btn) {
      const dd = btn.closest('details[data-movemenu]'); if (dd) dd.open = false;
      let cat = btn.dataset.cat || '';
      if (cat === '__new__') {
        const name = prompt('Nom de la nouvelle rubrique :');
        if (name === null || !name.trim()) return;
        try { await call('wo_cat_add', { name }); } catch (e) { alert(e.message); return; }
        cat = name.trim();
      }
      try { await call('wo_cat_move', { id, category: cat }); location.reload(); } catch (e) { alert(e.message); }
    }
    /* Import JSON (format intervals.icu ou export TRQ) : création directe dans la banque. */
    (function () {
      const btn = document.getElementById('woImportBtn'), file = document.getElementById('woImportFile');
      if (!btn || !file) return;
      btn.addEventListener('click', () => file.click());
      file.addEventListener('change', async () => {
        const files = Array.from(file.files || []);
        if (!files.length) return;
        btn.disabled = true;
        const okN = [], errs = [];
        for (const f of files) {
          try {
            const txt = await f.text();
            const r = await call('wo_import_json', { name: f.name, json: txt });
            okN.push(r.id);
          } catch (e) { errs.push(f.name + ' — ' + e.message); }
        }
        btn.disabled = false;
        file.value = '';
        if (errs.length) alert('Importés : ' + okN.length + '\nÉchecs :\n' + errs.join('\n'));
        if (okN.length) location.href = '?p=workouts&imported=' + okN.length + (errs.length ? '&failed=' + errs.length : '');
      });
    })();
    (function () {
      const newBtn = document.getElementById('libNewCat');
      newBtn && newBtn.addEventListener('click', async () => {
        const name = prompt('Nom de la nouvelle rubrique :');
        if (name === null || !name.trim()) return;
        try { await call('wo_cat_add', { name }); location.reload(); } catch (e) { alert(e.message); }
      });
      document.querySelectorAll('.lib-renamecat').forEach(b => b.addEventListener('click', async e => {
        e.preventDefault(); e.stopPropagation();
        libRenameCat(b);
      }));
      document.querySelectorAll('.lib-delcat').forEach(b => b.addEventListener('click', async e => {
        e.preventDefault(); e.stopPropagation();
        const cat = b.dataset.cat || '';
        if (!confirm('Supprimer la rubrique « ' + cat + ' » ? Les séances redeviennent sans rubrique.')) return;
        try { await call('wo_cat_del', { name: cat }); location.reload(); } catch (e2) { alert(e2.message); }
      }));

      /* recherche live : filtre les cartes puis les dossiers */
      const inp = document.getElementById('libSearch');
      inp && inp.addEventListener('input', () => {
        const q = inp.value.trim().toLowerCase();
        let anyVisible = false;
        document.querySelectorAll('#libTree .lib-folder').forEach(f => {
          let vis = 0;
          f.querySelectorAll('[data-search]').forEach(it => {
            const hit = !q || (it.dataset.search || '').indexOf(q) !== -1;
            it.classList.toggle('hidden', !hit);
            if (hit) vis++;
          });
          if (q !== '') f.open = vis > 0;
          f.classList.toggle('hidden', vis === 0);
          if (vis > 0) anyVisible = true;
          const cnt = f.querySelector('.bank-count');
          if (cnt && q !== '') cnt.textContent = '(' + vis + ')';
        });
        const empty = document.getElementById('libEmpty');
        if (empty) empty.classList.toggle('hidden', anyVisible);
      });

      /* glisser-déposer d'une carte de séance sur un dossier de l'arborescence */
      let dragId = null;
      document.querySelectorAll('.lib-card[draggable="true"]').forEach(c => {
        c.addEventListener('dragstart', e => { dragId = c.dataset.woId || null; try { e.dataTransfer.setData('text/plain', dragId); } catch (err) {} });
        c.addEventListener('dragend', () => {
          dragId = null;
          document.querySelectorAll('.lib-folder.lib-droptarget').forEach(f => f.classList.remove('lib-droptarget'));
        });
      });
      document.querySelectorAll('.lib-folder').forEach(f => {
        f.addEventListener('dragover', e => { if (dragId) { e.preventDefault(); f.classList.add('lib-droptarget'); } });
        f.addEventListener('dragleave', () => f.classList.remove('lib-droptarget'));
        f.addEventListener('drop', async e => {
          e.preventDefault(); f.classList.remove('lib-droptarget');
          const id = dragId || (e.dataTransfer ? e.dataTransfer.getData('text/plain') : '');
          if (!id) return;
          const cat = f.dataset.cat || '';
          if ((f.querySelector('.lib-card[data-wo-id="' + id + '"]'))) return;   // déjà dedans
          try { await call('wo_cat_move', { id, category: cat }); location.reload(); } catch (e2) { alert(e2.message); }
        });
      });

      /* glisser-déposer tactile (long-press) : le drag natif HTML5 ne marche pas au doigt */
      let libJustDragged = false;
      const t = { el: null, ghost: null, active: false, sx: 0, sy: 0, timer: null, over: null };
      function tBegin(x, y) {
        if (t.active || !t.el) return;
        t.active = true; libJustDragged = true;
        const r = t.el.getBoundingClientRect();
        const g = t.el.cloneNode(true);
        g.id = 'libDnDGhost';
        g.style.cssText += ';width:' + Math.max(120, Math.min(r.width, 260)) + 'px;top:' + (y - 24) + 'px;left:' + (x - 60) + 'px;position:fixed;z-index:9999;pointer-events:none;opacity:.92;transform:rotate(2deg);box-shadow:0 12px 30px rgba(0,0,0,.28);margin:0';
        document.body.appendChild(g);
        t.ghost = g;
        t.el.style.opacity = '.35';
        document.querySelectorAll('.lib-folder').forEach(f => { if (!f.contains(t.el)) f.classList.add('lib-droptarget'); });
      }
      function tEnd(cancelled) {
        if (t.timer) { clearTimeout(t.timer); t.timer = null; }
        if (t.ghost) { t.ghost.remove(); t.ghost = null; }
        if (t.el) t.el.style.opacity = '';
        document.querySelectorAll('.lib-folder.lib-droptarget').forEach(f => f.classList.remove('lib-droptarget'));
        const fold = cancelled ? null : t.over, id = t.el ? (t.el.dataset.woId || '') : '';
        const wasActive = t.active;
        t.active = false; t.el = null; t.over = null;
        if (fold && wasActive && id && !fold.querySelector('.lib-card[data-wo-id="' + id + '"]')) {
          const cat = fold.dataset.cat || '';
          fetch('sync.php', { method: 'POST', body: new URLSearchParams({ action: 'wo_cat_move', id, category: cat }) })
            .then(() => location.reload())
            .catch(e2 => alert('Déplacement impossible : ' + e2.message));
          return;
        }
        if (wasActive) setTimeout(() => { libJustDragged = false; }, 200); else libJustDragged = false;
      }
      document.addEventListener('pointerdown', e => {
        if (e.pointerType === 'mouse') return;                       // PC : drag natif HTML5
        const src = e.target.closest ? e.target.closest('.lib-card[draggable="true"]') : null;
        if (!src || (e.target.closest && e.target.closest('button, a, form, select, input, textarea, details[data-movemenu]'))) return;
        t.el = src; t.sx = e.clientX; t.sy = e.clientY;
        t.timer = setTimeout(() => { t.timer = null; tBegin(t.sx, t.sy); }, 300);
      });
      document.addEventListener('pointermove', e => {
        if (!t.el) return;
        if (!t.active) {
          if (Math.hypot(e.clientX - t.sx, e.clientY - t.sy) > 8) { tEnd(true); return; }   // scroll
          return;
        }
        e.preventDefault();
        t.ghost.style.left = (e.clientX - t.ghost.offsetWidth / 2) + 'px';
        t.ghost.style.top = (e.clientY - 24) + 'px';
        const hit = document.elementFromPoint(e.clientX, e.clientY);
        const fold = hit && hit.closest ? hit.closest('.lib-folder') : null;
        if (t.over && t.over !== fold) t.over.classList.remove('lib-droptarget');
        t.over = fold;
        if (fold) fold.classList.add('lib-droptarget');
      }, { passive: false });
      document.addEventListener('touchmove', e => { if (t.active) e.preventDefault(); }, { passive: false });
      document.addEventListener('pointerup', e => { if (t.el) tEnd(false); });
      document.addEventListener('pointercancel', e => { if (t.el) tEnd(true); });
      document.addEventListener('keydown', e => { if (e.key === 'Escape' && t.el) tEnd(true); });
      /* un drag tactile ne doit pas déclencher le clic d'ouverture de la carte */
      document.addEventListener('click', e => {
        if (libJustDragged && e.target.closest && e.target.closest('.lib-card')) {
          e.preventDefault(); e.stopPropagation();
        }
      }, true);
    })();
    </script>
    <?php foot(); exit;
}

/* ================= ADMINISTRATION (comptes) ================= */
if ($p === 'admin') {
    head(t('Administration'), 'admin');
    if (!auth_enabled() || !is_admin()) { echo '<div class="alert" data-variant="destructive"><h2>Accès réservé aux administrateurs.</h2></div>'; foot(); exit; }
    $users = auth_users_list(); $regMode = (string)trq_config('registration');
    ?>
    <div class="space-y-1">
      <h1 class="text-2xl font-bold tracking-tight">Administration</h1>
      <p class="text-sm text-muted-foreground"><?= count($users) ?> compte(s) · inscriptions : <b><?= ['open' => 'ouvertes', 'invite' => 'sur invitation', 'closed' => 'fermées'][$regMode] ?? h($regMode) ?></b> (modifiable dans <code>config.local.php</code>)</p>
    </div>
    <div class="card"><section class="overflow-x-auto p-0">
      <table class="table"><thead><tr><th>#</th><th>Nom</th><th>E-mail</th><th>Rôle</th><th>Créé le</th><th>Dernière connexion</th><th>Données</th><th>Statut</th><th></th></tr></thead><tbody>
      <?php foreach ($users as $u): $self = (int)$u['id'] === current_uid(); ?>
        <tr>
          <td><?= (int)$u['id'] ?></td><td class="font-medium"><?= h($u['name']) ?><?= $self ? ' <span class="badge" data-variant="secondary">vous</span>' : '' ?></td><td><?= h($u['email']) ?></td>
          <td><span class="badge" data-variant="<?= $u['role'] === 'admin' ? 'default' : 'outline' ?>"><?= $u['role'] === 'admin' ? 'admin' : ($u['role'] === 'coach' ? 'coach' : 'utilisateur') ?></span></td>
          <td class="whitespace-nowrap text-xs"><?= h(substr((string)$u['created_at'], 0, 10)) ?></td>
          <td class="whitespace-nowrap text-xs"><?= $u['last_login'] ? h(substr((string)$u['last_login'], 0, 16)) : '–' ?></td>
          <td class="text-xs tabular-nums"><?= (int)$u['db_kb'] ?> Ko</td>
          <td><span class="badge" data-variant="<?= $u['active'] ? 'secondary' : 'destructive' ?>"><?= $u['active'] ? 'actif' : 'désactivé' ?></span></td>
          <td class="whitespace-nowrap text-right">
            <?php if (!$self): ?>
              <button type="button" class="btn" data-size="sm" data-variant="outline" onclick="adminAct('admin_toggle', <?= (int)$u['id'] ?>)"><?= $u['active'] ? 'Désactiver' : 'Réactiver' ?></button>
              <button type="button" class="btn" data-size="sm" data-variant="outline" title="Générer un lien de réinitialisation de mot de passe (valable 24 h)" onclick="adminResetPw(<?= (int)$u['id'] ?>)"><?= ico('key') ?> Mot de passe</button>
              <button type="button" class="btn" data-size="icon-sm" data-variant="ghost" title="Supprimer le compte et ses données" aria-label="Supprimer" onclick="if (confirm('Supprimer ce compte et TOUTES ses données ?')) adminAct('admin_delete', <?= (int)$u['id'] ?>)"><?= ico('trash') ?></button>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?></tbody></table>
    </section></div>
    <script>
    async function adminAct(action, id) { try { await call(action, {id}); location.reload(); } catch (e) { alert(e.message); } }
    async function adminResetPw(id) {
      try {
        const r = await call('admin_resetpw', {id});
        const msg = r.mail
          ? 'Lien envoyé par e-mail. Copie de secours (valable 24 h) — Ctrl+C pour copier :'
          : 'Lien de réinitialisation (valable 24 h) — transmets-le à l\'utilisateur, Ctrl+C pour copier :';
        prompt(msg, r.link);
      } catch (e) { alert(e.message); }
    }
    </script>
    <?php foot(); exit;
}

if ($p === 'coach') {
    head(t('Mes athlètes'), 'coach');
    if (!coach_enabled() || !coach_is_coach()) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Accès réservé aux coaches.') . '</h2><p class="text-xs text-muted-foreground">' . t('Active le rôle coach dans tes Paramètres, puis fais-toi confier des athlètes via leur code d’invitation.') . '</p></div>';
        foot(); exit;
    }
    /* Rafraîchissement des snapshots : au plus 10 par chargement, les plus périmés d'abord
       (limite les hits et le temps CPU — important sur mutualisé) ; ?refresh=1 force tout. */
    $force = isset($_GET['refresh']);
    $roster = coach_roster(current_uid());
    $stale = array_values(array_filter($roster, fn($r) => $force || !(int)($r['computed_at'] ?? 0) || (int)$r['computed_at'] < time() - 900));
    usort($stale, fn($a, $b) => ((int)($a['computed_at'] ?? 0)) <=> ((int)($b['computed_at'] ?? 0)));
    foreach (array_slice($stale, 0, 10) as $r) { try { coach_snapshot_refresh((int)$r['athlete_id']); } catch (Throwable $e) {} }
    if ($stale) $roster = coach_roster(current_uid());
    $nAlert = count(array_filter($roster, fn($r) => (int)($r['alert_level'] ?? 0) > 0));
    $ALERT = [
        0 => [t('Sain'), 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30'],
        1 => [t('Vigilance'), 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30'],
        2 => [t('Surmenage'), 'bg-red-500/15 text-red-600 dark:text-red-400 border border-red-500/30'],
        3 => [t('Inactif'), 'bg-slate-500/15 text-slate-600 dark:text-slate-400 border border-slate-500/30'],
    ];
    ?>
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="space-y-1">
        <h1 class="text-2xl font-bold tracking-tight"><?= t('Mes athlètes') ?></h1>
        <p class="text-sm text-muted-foreground"><?= count($roster) ?> <?= t('athlète(s)') ?> · <?= $nAlert ?> <?= t('en vigilance ou plus') ?></p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <input class="input h-9 w-56 text-sm" type="search" id="rosterSearch" placeholder="<?= h(t('Rechercher un athlète…')) ?>">
        <a class="btn" data-variant="outline" data-size="sm" href="?p=coach&refresh=1" title="<?= h(t('Recalcule les indicateurs depuis les bases des athlètes')) ?>"><?= t('Actualiser') ?></a>
      </div>
    </div>

    <?php if (!$roster): ?>
    <div class="alert">
      <h3><?= t('Aucun athlète pour l’instant.') ?></h3>
      <p class="text-xs text-muted-foreground"><?= t('Chaque athlète génère son code dans Paramètres → Module coach : entre-le dans l’encadré coach de cette même page pour recevoir une demande d’accès.') ?></p>
    </div>
    <?php endif; ?>

    <p id="rosterEmpty" class="hidden text-sm text-muted-foreground py-6"><?= t('Aucun athlète ne correspond à ta recherche.') ?></p>

    <div id="rosterGrid" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
    <?php foreach ($roster as $r): $al = (int)($r['alert_level'] ?? 0); $lab = $ALERT[$al][0]; $cls = $ALERT[$al][1];
          $ini = mb_strtoupper(mb_substr(trim((string)$r['name']) ?: '?', 0, 1));
          $tsb = $r['tsb'] === null ? null : (float)$r['tsb'];
          $lastAct = $r['last_activity'] ? substr((string)$r['last_activity'], 0, 10) : null;
          $lastSync = $r['last_sync'] ? substr((string)$r['last_sync'], 0, 10) : null; ?>
      <a class="card p-4 space-y-3 block hover:border-primary/50 transition" data-roster-card="<?= h(($r['name'] ?? '') . ' ' . ($r['email'] ?? '')) ?>" href="?p=coach_athlete&id=<?= (int)$r['athlete_id'] ?>" title="<?= h(t('Voir la fiche complète')) ?>">
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-semibold text-primary-foreground"><?= h($ini) ?></span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold"><?= h((string)$r['name']) ?></p>
            <p class="truncate text-xs text-muted-foreground"><?= h((string)$r['email']) ?></p>
          </div>
          <span class="badge <?= $cls ?>"><?= $lab ?></span>
        </div>
        <div class="grid grid-cols-4 gap-2 text-center">
          <div class="rounded-lg border py-1.5"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">CTL</p><p class="text-sm font-semibold tabular-nums"><?= $r['ctl'] !== null ? round((float)$r['ctl']) : '–' ?></p></div>
          <div class="rounded-lg border py-1.5"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">ATL</p><p class="text-sm font-semibold tabular-nums"><?= $r['atl'] !== null ? round((float)$r['atl']) : '–' ?></p></div>
          <div class="rounded-lg border py-1.5"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">TSB</p><p class="text-sm font-semibold tabular-nums <?= $tsb === null ? '' : ($tsb > 5 ? 'text-emerald-600 dark:text-emerald-400' : ($tsb < -10 ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-400')) ?>"><?= $tsb === null ? '–' : ($tsb > 0 ? '+' : '') . round($tsb) ?></p></div>
          <div class="rounded-lg border py-1.5"><p class="text-[10px] uppercase tracking-wide text-muted-foreground"><?= t('Charge 7 j') ?></p><p class="text-sm font-semibold tabular-nums"><?= ($r['tss_7j'] !== null && (int)$r['tss_7j'] > 0) ? (int)$r['tss_7j'] : '–' ?></p></div>
        </div>
        <div class="flex flex-wrap justify-between gap-x-4 gap-y-0.5 text-[11px] text-muted-foreground">
          <span><?= t('Dernière séance') ?> : <b class="font-medium text-foreground/80"><?= $lastAct ?: '–' ?></b></span>
          <?php if ($lastSync): ?><span><?= t('Dernier sync') ?> : <?= $lastSync ?></span><?php endif; ?>
        </div>
      </a>
    <?php endforeach; ?>
    </div>

    <div class="flex justify-center py-2">
      <button type="button" class="btn" data-variant="outline" data-size="sm" id="rosterMore"><?= t('Afficher plus') ?></button>
    </div>

    <script>
    (function () {
      const PER = 24;
      let shown = PER;
      const cards = Array.from(document.querySelectorAll('[data-roster-card]'));
      const search = document.getElementById('rosterSearch');
      const more = document.getElementById('rosterMore');
      const empty = document.getElementById('rosterEmpty');
      function apply() {
        const s = (search && search.value || '').trim().toLowerCase();
        let vis = 0;
        cards.forEach(c => {
          const ok = !s || (c.dataset.rosterCard || '').includes(s);
          const show = ok && (s !== '' || vis < shown);
          c.classList.toggle('hidden', !show);
          if (show) vis++;
        });
        if (more) more.classList.toggle('hidden', s !== '' || shown >= cards.length);
        if (empty) empty.classList.toggle('hidden', !(s !== '' && vis === 0));
      }
      search && search.addEventListener('input', apply);
      more && more.addEventListener('click', () => { shown += PER; apply(); });
      apply();
    })();
    </script>
    <?php foot(); exit;
}

if ($p === 'coach_athlete') {
    head(t('Fiche athlète'), 'coach');
    if (!coach_enabled() || !coach_is_coach()) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Accès réservé aux coaches.') . '</h2><p class="text-xs text-muted-foreground">' . t('Active le rôle coach dans tes Paramètres, puis fais-toi confier des athlètes via leur code d’invitation.') . '</p></div>';
        foot(); exit;
    }
    $aid = (int)($_GET['id'] ?? 0);
    if ($aid <= 0 || !coach_is_active(current_uid(), $aid)) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Tu ne suis pas cet athlète (ou l’accès a été révoqué).') . '</h2><p class="text-xs text-muted-foreground"><a class="underline" href="?p=coach">' . t('← Retour au roster') . '</a></p></div>';
        foot(); exit;
    }
    $au = auth_db()->prepare('SELECT name, email, last_login FROM users WHERE id = ?'); $au->execute([$aid]); $ath = $au->fetch();
    $lk = auth_db()->prepare('SELECT activated_at FROM coach_links WHERE coach_id = ? AND athlete_id = ? AND status = \'active\'');
    $lk->execute([current_uid(), $aid]); $since = (int)($lk->fetchColumn() ?: 0);

    $apd = coach_open_db($aid);   // lecture seule de la base de l'athlète
    /* snapshot : recalcule si périmé (> 15 min) puis relit */
    $qs = auth_db()->prepare('SELECT ctl, atl, tsb, tss_7j, tss_28j, last_activity, last_sync, alert_level, computed_at FROM coach_snapshots WHERE athlete_id = ?');
    $qs->execute([$aid]); $snap = $qs->fetch();
    if ($apd && (!$snap || (int)($snap['computed_at'] ?? 0) < time() - 900)) { coach_snapshot_refresh($aid); $qs->execute([$aid]); $snap = $qs->fetch(); }
    if (!$apd) {
        echo '<div class="alert"><h2>' . t('Aucune donnée pour cet athlète.') . '</h2><p class="text-xs text-muted-foreground">' . t('Sa base TRQ n’existe pas encore (il n’a probablement jamais synchronisé).') . '</p></div>';
        foot(); exit;
    }

    $ALERT = [
        0 => [t('Sain'), 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30'],
        1 => [t('Vigilance'), 'bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30'],
        2 => [t('Surmenage'), 'bg-red-500/15 text-red-600 dark:text-red-400 border border-red-500/30'],
        3 => [t('Inactif'), 'bg-slate-500/15 text-slate-600 dark:text-slate-400 border border-slate-500/30'],
    ];
    $al = (int)($snap['alert_level'] ?? 0);
    $ini = mb_strtoupper(mb_substr(trim((string)($ath['name'] ?? '?')) ?: '?', 0, 1));

    /* PMC recalculé côté coach (même algorithme que pmc()) — 90 derniers jours pour le graphe */
    $pmc90 = [];
    $byDate = [];
    foreach ($apd->query('SELECT substr(date,1,10) d, SUM(COALESCE(tss,0)) t FROM activities GROUP BY d ORDER BY d')->fetchAll() as $q) $byDate[$q['d']] = (float)$q['t'];
    $n30 = (int)$apd->query("SELECT COUNT(*) FROM activities WHERE substr(date,1,10) >= date('now','-29 days')")->fetchColumn();
    if ($byDate) {
        $ctl = $atl = 0.0; $ser = [];
        $d = new DateTime(array_key_first($byDate));
        for ($end = new DateTime('today'); $d <= $end; $d->modify('+1 day')) {
            $k = $d->format('Y-m-d'); $t = $byDate[$k] ?? 0.0;
            $tsb = $ctl - $atl; $ctl += ($t - $ctl) / 42; $atl += ($t - $atl) / 7;
            $ser[] = ['k' => $k, 'ctl' => round($ctl, 1), 'atl' => round($atl, 1), 'tsb' => round($tsb, 1)];
        }
        $pmc90 = array_slice($ser, -90);
    }

    $acts = $apd->query('SELECT ' . ACT_COLS . ' FROM activities ORDER BY date DESC LIMIT 20')->fetchAll();
    $wells = $apd->query('SELECT date, hrv, resting_hr, sleep_sec, sleep_score, readiness FROM wellness ORDER BY date DESC LIMIT 7')->fetchAll();
    ?>
    <a href="?p=coach" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">← <?= t('Retour au roster') ?></a>

    <div class="card p-5 flex flex-wrap items-center gap-4">
      <span class="flex size-14 shrink-0 items-center justify-center rounded-full bg-primary text-xl font-semibold text-primary-foreground"><?= h($ini) ?></span>
      <div class="min-w-0 flex-1">
        <h1 class="truncate text-xl font-bold tracking-tight"><?= h((string)$ath['name']) ?></h1>
        <p class="truncate text-sm text-muted-foreground"><?= h((string)$ath['email']) ?> · <?= t('accès depuis') ?> <?= date('d/m/Y', $since) ?><?= $ath['last_login'] ? ' · ' . t('Dernière connexion') . ' : ' . h(substr((string)$ath['last_login'], 0, 10)) : '' ?></p>
      </div>
      <span class="badge <?= $ALERT[$al][1] ?>"><?= $ALERT[$al][0] ?></span>
    </div>

    <div class="grid grid-cols-3 sm:grid-cols-5 gap-3">
      <div class="card p-3 border-t-2 border-t-[#0f3ab2] dark:border-t-[#6b8cf0]"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">CTL · <?= t('forme') ?></p><p class="text-xl font-bold tabular-nums text-[#0f3ab2] dark:text-[#6b8cf0]"><?= ($snap['ctl'] ?? null) !== null ? round((float)$snap['ctl']) : '–' ?></p></div>
      <div class="card p-3 border-t-2 border-t-rose-500 dark:border-t-rose-400"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">ATL · <?= t('fatigue') ?></p><p class="text-xl font-bold tabular-nums text-rose-600 dark:text-rose-400"><?= ($snap['atl'] ?? null) !== null ? round((float)$snap['atl']) : '–' ?></p></div>
      <?php $tsb = ($snap['tsb'] ?? null) === null ? null : (float)$snap['tsb']; ?>
      <div class="card p-3 border-t-2 border-t-amber-500 dark:border-t-amber-400"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">TSB · <?= t('fraîcheur') ?></p><p class="text-xl font-bold tabular-nums <?= $tsb === null ? '' : ($tsb > 5 ? 'text-emerald-600 dark:text-emerald-400' : ($tsb < -10 ? 'text-red-600 dark:text-red-400' : 'text-amber-600 dark:text-amber-400')) ?>"><?= $tsb === null ? '–' : ($tsb > 0 ? '+' : '') . round($tsb) ?></p></div>
      <div class="card p-3 border-t-2 border-t-[#0f3ab2]/50 dark:border-t-[#6b8cf0]/50"><p class="text-[10px] uppercase tracking-wide text-muted-foreground"><?= t('Charge 7 j') ?></p><p class="text-xl font-bold tabular-nums text-[#0f3ab2] dark:text-[#6b8cf0]"><?= (int)($snap['tss_7j'] ?? 0) > 0 ? (int)$snap['tss_7j'] : '–' ?></p></div>
      <div class="card p-3"><p class="text-[10px] uppercase tracking-wide text-muted-foreground"><?= t('Séances (30 j)') ?></p><p class="text-xl font-bold tabular-nums"><?= $n30 ?></p></div>
    </div>

    <div class="card"><section class="p-4 space-y-2">
      <h3 class="text-sm font-semibold"><?= t('Progression de la forme (90 jours)') ?></h3>
      <div class="h-64"><canvas id="caPmc"></canvas></div>
      <?php if (!$pmc90): ?><p class="text-xs text-muted-foreground"><?= t('Aucune donnée pour tracer la courbe.') ?></p><?php endif; ?>
    </section></div>

    <div class="card">
      <details class="group" open>
      <summary class="cursor-pointer select-none list-none px-4 py-3 text-sm font-semibold flex items-center gap-2 [&::-webkit-details-marker]:hidden"><span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span><?= t('Séances récentes') ?> <span class="ml-auto text-xs font-normal text-muted-foreground"><?= count($acts) ?></span></summary>
      <?php if (!$acts): ?><p class="p-4 text-sm text-muted-foreground"><?= t('Aucune séance enregistrée.') ?></p>
      <?php else: ?>
      <div class="table-container border-0"><table class="table">
        <thead><tr><th><?= t('Date') ?></th><th><?= t('Séance') ?></th><th><?= t('Durée') ?></th><th><?= t('Dist.') ?></th><th><?= t('Charge') ?></th><th>IF</th><th><?= t('Puiss./Allure') ?></th><th><?= ico('chat') ?></th></tr></thead>
        <tbody>
        <?php $cmtsAll = coach_comment_list($aid) ?: []; $cmtsByAct = [];
        foreach ($cmtsAll as $cq) $cmtsByAct[(string)$cq['activity_id']][] = $cq; ?>
        <?php foreach ($acts as $a): ?>
          <tr>
            <td class="whitespace-nowrap text-xs text-muted-foreground"><?= h(substr((string)$a['date'], 0, 10)) ?></td>
            <td><div class="font-medium text-sm"><a class="hover:underline" href="?p=coach_activity&aid=<?= $aid ?>&id=<?= h((string)$a['id']) ?>"><?= !empty($cmtsByAct[(string)$a['id']]) ? ico('chat') . ' ' : '' ?><?= h((string)($a['name'] ?: $a['type'])) ?></a></div><div class="mt-0.5"><?= sport_badge((string)$a['sport'], (string)$a['type']) ?></div></td>
            <td class="tabular-nums text-xs"><?= fmt_dur((int)$a['duration']) ?></td>
            <td class="tabular-nums text-xs"><?= $a['distance'] ? n($a['distance'] / 1000, 1) . ' km' : '–' ?></td>
            <td><?= tss_badge($a['tss'] !== null ? (float)$a['tss'] : null, $a['tss_type'] ?? 'power') ?></td>
            <td class="tabular-nums text-xs"><?= n($a['if_'], 2) ?></td>
            <td class="tabular-nums font-semibold text-xs"><?= $a['sport'] === 'run' ? ($a['avg_speed'] ? pace((float)$a['avg_speed']) . ' /km' : '–') : ($a['np'] ? n($a['np']) . ' W' : '–') ?></td>
            <td class="align-top">
              <?php $ca = $cmtsByAct[(string)$a['id']] ?? []; ?>
              <details>
                <summary class="cursor-pointer select-none text-xs text-muted-foreground hover:text-foreground"><?= t('Commenter') ?><?= $ca ? ' (' . count($ca) . ')' : '' ?></summary>
                <div class="mt-1 w-64 space-y-1">
                  <?php foreach ($ca as $cc): ?>
                    <p class="rounded bg-muted/50 px-2 py-1 text-[11px] leading-snug"><b><?= h($cc['coach_name']) ?></b> · <?= date('d/m H:i', (int)$cc['ts']) ?><br><?= h($cc['body']) ?></p>
                  <?php endforeach; ?>
                  <form method="post" action="?p=coach_athlete" class="space-y-1">
                    <input type="hidden" name="coach_cmt_act" value="c">
                    <input type="hidden" name="athlete_id" value="<?= $aid ?>">
                    <input type="hidden" name="activity_id" value="<?= h((string)$a['id']) ?>">
                    <textarea class="input text-xs" name="body" rows="2" maxlength="2000" placeholder="<?= h(t('Un mot pour ton athlète…')) ?>"></textarea>
                    <button class="btn w-full" data-size="sm" data-variant="outline" type="submit"><?= t('Envoyer') ?></button>
                  </form>
                </div>
              </details>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      </details>
    </div>

    <div class="card">
      <details class="group" open>
      <summary class="cursor-pointer select-none list-none px-4 py-3 text-sm font-semibold flex items-center gap-2 [&::-webkit-details-marker]:hidden"><span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span><?= t('Wellness (7 derniers jours)') ?></summary>
      <?php if (!$wells): ?><p class="p-4 text-sm text-muted-foreground"><?= t('Aucune donnée wellness.') ?></p>
      <?php else: ?>
      <div class="table-container border-0"><table class="table">
        <thead><tr><th><?= t('Date') ?></th><th>HRV</th><th><?= t('Sommeil') ?></th><th><?= t('FC repos') ?></th><th><?= t('Readiness') ?></th></tr></thead>
        <tbody>
        <?php foreach ($wells as $w): ?>
          <tr>
            <td class="whitespace-nowrap text-xs text-muted-foreground"><?= h($w['date']) ?></td>
            <td class="tabular-nums text-xs"><?= $w['hrv'] !== null ? n($w['hrv'], 1) . ' ms' : '–' ?></td>
            <td class="tabular-nums text-xs"><?= $w['sleep_sec'] ? fmt_dur((int)$w['sleep_sec']) : '–' ?></td>
            <td class="tabular-nums text-xs"><?= $w['resting_hr'] !== null ? n($w['resting_hr'], 0) . ' bpm' : '–' ?></td>
            <td><?= readiness_badge($w['readiness'] !== null ? (float)$w['readiness'] : null) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      </details>
    </div>

    <?php
    $plans = coach_plan_list($aid);
    /* bibliothèque structurée du coach (sa propre base) : structures en % → réutilisables sur tout le roster */
    $libJs = [];
    foreach (coach_library(current_uid()) as $wo) {
        $prof = json_decode((string)$wo['profile'], true) ?: [];
        $libJs[$wo['id']] = [
            'name' => (string)$wo['name'], 'sport' => (string)$wo['sport'], 'mode' => (string)$wo['mode'], 'unit' => (string)$wo['unit'],
            'duration' => (int)$wo['duration'], 'tss' => (float)$wo['tss'],
            'structure' => (string)$wo['structure'], 'profile' => (string)$wo['profile'],
            'category' => trim((string)($wo['category'] ?? '')),
            'svg' => $prof ? workout_mini_svg($prof, ($wo['mode'] ?? '') === 'hr' ? 'hr' : 'power') : '',
        ];
    }
    ?>
    <?php if (isset($_GET['err'])): ?>
      <div class="alert" data-variant="destructive"><h2><?= h((string)$_GET['err']) ?></h2></div>
    <?php elseif (isset($_GET['cmt'])): ?>
      <div class="alert"><h2><?= t('Commentaire envoyé à ton athlète.') ?></h2></div>
    <?php elseif (isset($_GET['plan'])): ?>
      <div class="alert"><h2><?= $_GET['plan'] === '0' ? t('La séance n’a pas pu être ajoutée.') : t('Séance planifiée ajoutée dans le calendrier de ton athlète.') ?></h2></div>
    <?php endif; ?>

    <div class="card">
      <details class="group" open>
      <summary class="cursor-pointer select-none list-none px-4 py-3 text-sm font-semibold flex items-center gap-2 [&::-webkit-details-marker]:hidden"><span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span><?= t('Séances planifiées (à venir)') ?> <span class="ml-auto text-xs font-normal text-muted-foreground"><?= count($plans) ?></span></summary>
        <p class="px-4 pb-1 text-xs text-muted-foreground"><?= t('Elles apparaissent dans le calendrier de ton athlète, avec les rappels habituels.') ?></p>
      <?php if (!$plans): ?><p class="p-4 text-sm text-muted-foreground"><?= t('Aucune séance planifiée pour l’instant.') ?></p>
      <?php else: ?>
      <div class="table-container border-0"><table class="table">
        <thead><tr><th><?= t('Date') ?></th><th><?= t('Séance') ?></th><th><?= t('Durée') ?></th><th><?= t('Charge') ?></th><th><?= t('Notes') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($plans as $pl): ?>
          <tr>
            <td class="whitespace-nowrap text-xs text-muted-foreground"><?= h(date('d/m', strtotime((string)$pl['date']))) ?></td>
            <td><div class="font-medium text-sm"><?= !empty($pl['structure']) ? ico('grid') . ' ' : '' ?><?= h((string)$pl['title']) ?></div><div class="mt-0.5"><?= sport_badge((string)$pl['sport']) ?></div></td>
            <td class="tabular-nums text-xs"><?= $pl['duration'] ? fmt_dur((int)$pl['duration']) : '–' ?></td>
            <td class="tabular-nums text-xs"><?= $pl['tss'] !== null && (float)$pl['tss'] > 0 ? n((float)$pl['tss'], 0) : '–' ?></td>
            <td class="text-xs text-muted-foreground"><?= $pl['notes'] ? h((string)$pl['notes']) : '–' ?></td>
            <td class="text-right">
              <form method="post" action="?p=coach_athlete" onsubmit="return confirm('<?php echo t('Supprimer') ?> ?')">
                <input type="hidden" name="coach_plan_act" value="del">
                <input type="hidden" name="athlete_id" value="<?= $aid ?>">
                <input type="hidden" name="plan_id" value="<?= (int)$pl['id'] ?>">
                <button class="btn" data-variant="ghost" data-size="sm" type="submit"><?= t('Supprimer') ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
      </details>
    </div>

    <div class="card">
      <section class="p-4 pb-0"><h3 class="text-sm font-semibold"><?= t('Planifier une séance') ?></h3>
        <p class="text-xs text-muted-foreground"><?= t('Elle sera visible par l’athlète dès l’enregistrement.') ?></p></section>
      <form method="post" action="?p=coach_athlete" id="coachPlanForm" class="p-4 grid grid-cols-2 md:grid-cols-4 gap-3 items-end">
        <input type="hidden" name="coach_plan_act" value="add">
        <input type="hidden" name="athlete_id" value="<?= $aid ?>">
        <input type="hidden" name="wo_id" value="0">
        <input type="hidden" name="structure" id="woStructure" value="">
        <input type="hidden" name="profile" id="woProfile" value="">
        <input type="hidden" name="mode" id="woMode" value="power">
        <?php if ($libJs): ?>
        <div class="col-span-2 md:col-span-4 space-y-1">
          <details class="rounded-lg border bg-muted/30 group" open>
            <summary class="cursor-pointer select-none list-none px-3 py-2 text-xs font-bold uppercase tracking-wider text-muted-foreground [&::-webkit-details-marker]:hidden"><span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span> <?= ico('book') ?> <?= t('Bibliothèque de séances structurées') ?> <span class="text-primary"><?= count($libJs) ?></span> — <?= t('touche une séance pour remplir le formulaire') ?></summary>
            <div class="px-3 pb-3 space-y-2">
              <input type="search" id="coachLibSearch" class="input h-8 w-full text-sm" placeholder="<?= h(t('Rechercher une séance…')) ?>" autocomplete="off">
              <div id="coachLibTree" class="space-y-1.5">
              <?php $libGroups = [];
              foreach ($libJs as $woIdL => $woL) $libGroups[$woL['category']][] = $woIdL;
              uksort($libGroups, fn($x, $y) => $x === '' ? 1 : ($y === '' ? -1 : strcasecmp($x, $y)));   /* « sans rubrique » en dernier */
              foreach ($libGroups as $lgName => $lgIds): $lgNone = $lgName === ''; ?>
                <details class="coach-lib-folder group rounded-lg border bg-background" data-cat="<?= h($lgName) ?>" open>
                  <summary class="cursor-pointer select-none list-none px-2.5 py-1.5 text-sm font-medium flex items-center gap-2 [&::-webkit-details-marker]:hidden">
                    <span class="text-[10px] text-muted-foreground transition-transform group-open:rotate-90">▸</span>
                    <span class="min-w-0 truncate"><?= $lgNone ? ico('folder') : ico('folder-open') ?> <?= $lgNone ? t('Sans rubrique') : h($lgName) ?></span>
                    <span class="coach-lib-count text-xs text-muted-foreground tabular-nums">(<?= count($lgIds) ?>)</span>
                  </summary>
                  <div class="flex flex-wrap gap-2 px-2.5 pb-2.5">
                  <?php foreach ($lgIds as $woIdL): $woL = $libJs[$woIdL]; ?>
                    <button type="button" class="coach-lib-chip max-w-56 rounded-lg border bg-background p-2 text-left text-xs shadow-2xs transition hover:border-foreground/30" data-wo-id="<?= (int)$woIdL ?>"
                            data-search="<?= h(mb_strtolower((string)$woL['name'])) ?> <?= h(mb_strtolower($lgName)) ?>"
                            onclick="coachPick(<?= (int)$woIdL ?>)" title="<?= h(t('Remplit le formulaire ci-dessous')) ?>">
                      <?php if ($woL['svg']): ?><div class="mb-1"><?= $woL['svg'] ?></div><?php endif; ?>
                      <div class="truncate font-semibold"><?= h($woL['name']) ?></div>
                      <div class="mt-0.5 flex items-center gap-2 text-[11px] text-muted-foreground tabular-nums">
                        <span>⏱ <?= $woL['duration'] > 0 ? h(fmt_dur($woL['duration'])) : '–' ?></span>
                        <span class="font-bold text-foreground"><?= $woL['tss'] > 0 ? h(n($woL['tss'], 0)) . ' TSS' : '' ?></span>
                      </div>
                    </button>
                  <?php endforeach; ?>
                  </div>
                </details>
              <?php endforeach; ?>
              <p id="coachLibEmpty" class="hidden py-2 text-center text-sm text-muted-foreground"><?= t('Aucune séance ne correspond.') ?></p>
              </div>
            </div>
          </details>
          <p class="text-[11px] text-muted-foreground"><?= t('Astuce : organise tes séances en rubriques depuis la page Entraînements (bouton +, renommage, glisser-déposer).') ?></p>
        </div>
        <div class="col-span-2 md:col-span-4 flex items-center gap-3">
          <div id="woSvg" class="w-40 shrink-0"></div>
          <p id="woAbsWarn" class="hidden text-xs text-amber-600 dark:text-amber-400"><?= t('Séance en valeurs absolues — vérifie qu’elle correspond au niveau de ton athlète.') ?></p>
        </div>
        <?php endif; ?>
        <label class="text-xs font-medium space-y-1"><span><?= t('Date') ?></span>
          <input class="input" type="date" name="date" required value="<?= date('Y-m-d') ?>"></label>
        <label class="text-xs font-medium space-y-1"><span><?= t('Discipline') ?></span>
          <select class="input" name="sport">
            <option value="ride"><?= t('Vélo') ?></option>
            <option value="run"><?= t('Course à pied') ?></option>
            <option value="swim"><?= t('Natation') ?></option>
            <option value="other"><?= t('Autre') ?></option>
          </select></label>
        <label class="text-xs font-medium space-y-1 col-span-2"><span><?= t('Titre') ?></span>
          <input class="input" type="text" name="title" maxlength="120" placeholder="<?= h(t('Séance planifiée')) ?>"></label>
        <label class="text-xs font-medium space-y-1"><span><?= t('Durée (min)') ?></span>
          <input class="input" type="number" name="duration_min" min="0" max="600" value="60"></label>
        <label class="text-xs font-medium space-y-1"><span><?= t('Distance (km)') ?></span>
          <input class="input" type="number" name="distance_km" min="0" max="500" step="0.1"></label>
        <label class="text-xs font-medium space-y-1"><span>TSS</span>
          <input class="input" type="number" name="tss" min="0" max="500" step="1"></label>
        <label class="text-xs font-medium space-y-1 col-span-2 md:col-span-1"><span><?= t('Notes') ?></span>
          <input class="input" type="text" name="notes" maxlength="255" placeholder="<?= h(t('optionnel')) ?>"></label>
        <div class="col-span-2 md:col-span-1"><button class="btn w-full" data-size="sm" type="submit"><?= t('Planifier') ?></button></div>
      </form>
    </div>

    <?php if ($libJs): ?>
    <script>
    (function () {
      const WOLIB = <?= json_encode($libJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
      const f = document.getElementById('coachPlanForm');
      if (!f) return;
      let cur = null;
      const svgBox = document.getElementById('woSvg'), warnBox = document.getElementById('woAbsWarn');
      function clearSel() {
        cur = null;
        f.wo_id.value = '0';
        document.getElementById('woStructure').value = '';
        document.getElementById('woProfile').value = '';
        document.getElementById('woMode').value = 'power';
        if (svgBox) svgBox.innerHTML = '';
        if (warnBox) warnBox.classList.add('hidden');
        document.querySelectorAll('.coach-lib-chip').forEach(c => { c.classList.remove('ring-2'); c.classList.remove('ring-primary'); });
      }
      window.coachPick = function (id) {
        const w = WOLIB[id];
        if (!w) return;
        if (cur === String(id)) { clearSel(); return; }        /* re-clic = désélection */
        cur = String(id);
        document.querySelectorAll('.coach-lib-chip').forEach(c => {
          const on = c.dataset.woId === cur;
          c.classList.toggle('ring-2', on); c.classList.toggle('ring-primary', on);
        });
        f.wo_id.value = id;
        f.title.value = w.name;
        f.duration_min.value = w.duration > 0 ? Math.round(w.duration / 60) : '';
        f.tss.value = w.tss > 0 ? Math.round(w.tss) : '';
        if (f.sport.querySelector('option[value="' + w.sport + '"]')) f.sport.value = w.sport;
        f.distance_km.value = '';
        document.getElementById('woStructure').value = w.structure || '';
        document.getElementById('woProfile').value = w.profile || '';
        document.getElementById('woMode').value = w.mode || 'power';
        if (svgBox) svgBox.innerHTML = w.svg || '';
        if (warnBox) warnBox.classList.toggle('hidden', w.unit !== 'abs');
        f.title.scrollIntoView({ behavior: 'smooth', block: 'center' });
      };
      /* recherche live : filtre les chips puis les dossiers */
      const inp = document.getElementById('coachLibSearch');
      inp && inp.addEventListener('input', () => {
        const q = inp.value.trim().toLowerCase();
        let anyVisible = false;
        document.querySelectorAll('#coachLibTree .coach-lib-folder').forEach(fo => {
          let vis = 0;
          fo.querySelectorAll('.coach-lib-chip').forEach(it => {
            const hit = !q || (it.dataset.search || '').indexOf(q) !== -1;
            it.classList.toggle('hidden', !hit);
            if (hit) vis++;
          });
          if (q !== '') fo.open = vis > 0;
          fo.classList.toggle('hidden', vis === 0);
          if (vis > 0) anyVisible = true;
          const cnt = fo.querySelector('.coach-lib-count');
          if (cnt && q !== '') cnt.textContent = '(' + vis + ')';
        });
        const empty = document.getElementById('coachLibEmpty');
        if (empty) empty.classList.toggle('hidden', anyVisible);
      });
    })();
    </script>
    <?php endif; ?>
    <script>
    (function () {
      const pmcL = <?= json_encode(array_map(fn($x) => substr($x['k'], 8, 2) . '/' . substr($x['k'], 5, 2), $pmc90)) ?>,
            pmcCtl = <?= json_encode(array_column($pmc90, 'ctl')) ?>,
            pmcAtl = <?= json_encode(array_column($pmc90, 'atl')) ?>,
            pmcTsb = <?= json_encode(array_column($pmc90, 'tsb')) ?>;
      if (typeof Chart === 'undefined' || !pmcL.length) return;
      new Chart('caPmc', {
        type: 'line',
        data: { labels: pmcL, datasets: [
          { label: 'CTL (<?= t('forme') ?>)', data: pmcCtl, borderColor: '#6366f1', borderWidth: 2, pointRadius: 0, tension: 0.3 },
          { label: 'ATL (<?= t('fatigue') ?>)', data: pmcAtl, borderColor: '#f43f5e', borderWidth: 1.5, pointRadius: 0, tension: 0.3 },
          { label: 'TSB (<?= t('fraîcheur') ?>)', data: pmcTsb, borderColor: '#10b981', borderWidth: 1.5, pointRadius: 0, tension: 0.3 }
        ] },
        options: { maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
          plugins: { legend: { labels: { boxWidth: 12, font: { size: 11 } } } },
          scales: { x: { ticks: { maxTicksLimit: 10, font: { size: 10 } } }, y: { ticks: { font: { size: 10 } } } } }
      });
    })();
    </script>
    <?php foot(); exit;
}

/* ========================================================
   COACH — DÉTAIL D'UNE SÉANCE DE L'ATHLÈTE (graphes / laps / commentaires)
   ======================================================== */
if ($p === 'coach_activity') {
    head(t('Séance (vue coach)'), 'coach');
    if (!coach_enabled() || !coach_is_coach()) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Accès réservé aux coaches.') . '</h2></div>';
        foot(); exit;
    }
    $aid = (int)($_GET['aid'] ?? 0);
    $actId = trim((string)($_GET['id'] ?? ''));
    if ($aid <= 0 || $actId === '' || !coach_is_active(current_uid(), $aid)) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Tu ne suis pas cet athlète (ou l’accès a été révoqué).') . '</h2><p class="text-xs text-muted-foreground"><a class="underline" href="?p=coach">' . t('← Retour au roster') . '</a></p></div>';
        foot(); exit;
    }
    $apd = coach_open_db($aid);
    $a = null;
    if ($apd) { $stG = $apd->prepare('SELECT * FROM activities WHERE id = ?'); $stG->execute([$actId]); $a = $stG->fetch(); }
    if (!$a) {
        echo '<div class="alert" data-variant="destructive"><h2>' . t('Séance introuvable (vue coach).') . '</h2><p class="text-xs text-muted-foreground"><a class="underline" href="?p=coach_athlete&id=' . $aid . '">' . t('← Retour à la fiche') . '</a></p></div>';
        foot(); exit;
    }

    /* séries réduites côté serveur (même principe que la page détail : 1 pas, moyennes par bloc) */
    $S = $a['streams'] ? (json_decode(gzuncompress($a['streams']), true) ?: []) : [];
    $nStream = stream_length($S);
    $step = max(1, (int)ceil($nStream / 700));
    $ds = function (array $x) use ($step): array {
        $x = clean($x);
        if ($step === 1) return $x;
        $o = [];
        for ($i = 0, $n = count($x); $i < $n; $i += $step) {
            $c = array_slice($x, $i, $step);
            $o[] = round(array_sum($c) / count($c), 1);
        }
        return $o;
    };
    $pwSeries = !empty($S['watts']) ? $ds($S['watts']) : [];
    $hrSeries = !empty($S['heartrate']) ? $ds($S['heartrate']) : [];
    $spdSeries = !empty($S['velocity_smooth']) ? array_map(fn($v) => round($v * 3.6, 1), $ds($S['velocity_smooth'])) : [];
    $altSeries = !empty($S['altitude']) ? $ds($S['altitude']) : [];
    $nAxis = max(count($pwSeries), count($hrSeries), count($spdSeries), count($altSeries));
    $xAxis = array_map(fn($i) => round($i * $step / 60, 1), range(0, max(0, $nAxis - 1)));

    /* ftp/lthr de l'ATHLÈTE (sa base) si disponibles → zones / repères */
    $aFtp = 0.0; $aLthr = 0.0;
    try {
        foreach ($apd->query("SELECT k, v FROM settings WHERE k IN ('ftp','lthr')")->fetchAll() as $kv) {
            if ($kv['k'] === 'ftp') $aFtp = (float)$kv['v'];
            if ($kv['k'] === 'lthr') $aLthr = (float)$kv['v'];
        }
    } catch (\Throwable $e) {}
    [$laps, $lapSource] = laps_for_view($a, $S, $aFtp);
    $cmts = coach_comment_list($aid, $actId);
    ?>
    <a href="?p=coach_athlete&id=<?= $aid ?>" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">← <?= t('Fiche athlète') ?></a>

    <?php if (isset($_GET['cmt'])): ?><div class="alert"><h2><?= t('Commentaire envoyé à ton athlète.') ?></h2></div><?php endif; ?>
    <?php if (isset($_GET['err'])): ?><div class="alert" data-variant="destructive"><h2><?= h((string)$_GET['err']) ?></h2></div><?php endif; ?>

    <div class="card p-5 flex flex-wrap items-center gap-4">
      <div class="min-w-0 flex-1">
        <h1 class="truncate text-xl font-bold tracking-tight"><?= h((string)($a['name'] ?: $a['type'])) ?></h1>
        <p class="text-sm text-muted-foreground"><?= h(substr((string)$a['date'], 0, 10)) ?> · <?= fmt_dur((int)$a['duration']) ?> · <?= $a['distance'] ? n($a['distance'] / 1000, 1) . ' km · ' : '' ?><?= tss_badge($a['tss'] !== null ? (float)$a['tss'] : null, $a['tss_type'] ?? 'power') ?></p>
      </div>
      <span class="flex items-center gap-1.5"><?= sport_badge((string)$a['sport'], (string)$a['type']) ?></span>
    </div>

    <?php if (!$nStream): ?>
      <div class="alert"><h2><?= t('Pas de streams pour cette séance (aucun fichier importé).') ?></h2></div>
    <?php else: ?>
    <div class="card"><section class="p-4 space-y-2">
      <h3 class="text-sm font-semibold"><?= t('Courbes (puissance / FC / vitesse)') ?></h3>
      <div class="h-64"><canvas id="caStreams"></canvas></div>
      <p class="text-xs text-muted-foreground"><?= $aFtp > 0 ? 'FTP de l’athlète : ' . n($aFtp, 0) . ' W · ' . t('LTHR') . ' : ' . n($aLthr, 0) . ' bpm' : t('FTP/LTHR de l’athlète non configurés (chez lui).') ?></p>
    </section></div>

    <?php if ($laps): ?>
    <div class="card">
      <section class="p-4 pb-0"><h3 class="text-sm font-semibold"><?= t('Séquences détectées') ?></h3>
        <p class="text-xs text-muted-foreground"><?= $lapSource === 'manual' ? t('découpage personnalisé') : ($lapSource === 'icu' ? t('tours de l’appareil') : t('intervalles détectés')) ?></p></section>
      <div class="table-container border-0"><table class="table">
        <thead><tr><th>#</th><th><?= t('Séance') ?></th><th><?= t('Durée') ?></th><th><?= t('Dist.') ?></th><th><?= t('Puiss.') ?></th><th>IF</th><th><?= t('FC moy.') ?></th><th><?= t('FC max') ?></th></tr></thead>
        <tbody>
        <?php foreach ($laps as $iv): ?>
          <tr class="<?= !empty($iv['is_work']) ? 'bg-primary/5 font-medium' : '' ?>">
            <td class="font-bold text-xs"><?= (int)($iv['id'] ?? 0) ?></td>
            <td><span class="badge" data-variant="<?= !empty($iv['is_work']) ? 'default' : 'outline' ?>"><?= h((string)($iv['label'] ?? (!empty($iv['is_work']) ? 'Effort' : 'Récup'))) ?></span></td>
            <td class="tabular-nums text-xs"><?= fmt_dur((int)($iv['duration'] ?? 0)) ?></td>
            <td class="tabular-nums text-xs"><?= !empty($iv['distance']) ? n($iv['distance'] / 1000, 2) . ' km' : '–' ?></td>
            <td class="tabular-nums text-xs font-semibold"><?= !empty($iv['avg_w']) ? n((float)$iv['avg_w']) . ' W' : '–' ?></td>
            <td class="tabular-nums text-xs"><?= !empty($iv['if_']) ? n((float)$iv['if_'], 2) : '–' ?></td>
            <td class="tabular-nums text-xs"><?= !empty($iv['avg_hr']) ? round((float)$iv['avg_hr']) : '–' ?></td>
            <td class="tabular-nums text-xs"><?= !empty($iv['max_hr']) ? round((float)$iv['max_hr']) : '–' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <div class="card">
      <section class="p-4 pb-0"><h3 class="text-sm font-semibold"><?= t('Commentaires du coach') ?><?= $cmts ? ' (' . count($cmts) . ')' : '' ?></h3></section>
      <div class="p-4 space-y-2">
        <?php foreach ($cmts as $cc): ?>
          <p class="rounded bg-muted/50 px-3 py-2 text-sm"><b><?= h($cc['coach_name']) ?></b> · <span class="text-xs text-muted-foreground"><?= date('d/m/Y H:i', (int)$cc['ts']) ?></span><br><?= h($cc['body']) ?></p>
        <?php endforeach; ?>
        <?php if (!$cmts): ?><p class="text-sm text-muted-foreground"><?= t('Aucun commentaire pour l’instant.') ?></p><?php endif; ?>
        <form method="post" action="?p=coach_activity" class="space-y-2">
          <input type="hidden" name="coach_cmt_act" value="c">
          <input type="hidden" name="athlete_id" value="<?= $aid ?>">
          <input type="hidden" name="activity_id" value="<?= h($actId) ?>">
          <textarea class="input" name="body" rows="3" maxlength="2000" placeholder="<?= h(t('Un mot pour ton athlète…')) ?>"></textarea>
          <button class="btn" data-size="sm" type="submit"><?= t('Envoyer') ?></button>
        </form>
      </div>
    </div>

    <?php if ($nStream): ?>
    <script>
    (function () {
      const x = <?= json_encode($xAxis) ?>,
            pw = <?= json_encode($pwSeries) ?>,
            hr = <?= json_encode($hrSeries) ?>,
            spd = <?= json_encode($spdSeries) ?>;
      if (typeof Chart === 'undefined' || !x.length) return;
      const D = [
        { label: 'W', data: pw, yAxisID: 'y', borderColor: '#10b981', borderWidth: 1.5, pointRadius: 0, tension: 0.2 },
        { label: 'bpm', data: hr, yAxisID: 'y1', borderColor: '#f43f5e', borderWidth: 1.5, pointRadius: 0, tension: 0.2 },
        { label: 'km/h', data: spd, yAxisID: 'y1', borderColor: '#3b82f6', borderWidth: 1.5, pointRadius: 0, tension: 0.2 }
      ].filter(d => d.data.length);
      new Chart('caStreams', {
        type: 'line',
        data: { labels: x, datasets: D },
        options: { maintainAspectRatio: false, animation: false,
          plugins: { legend: { labels: { boxWidth: 12, font: { size: 11 } } } },
          interaction: { mode: 'index', intersect: false },
          scales: { x: { ticks: { maxTicksLimit: 10, font: { size: 10 } }, title: { display: true, text: 'min', font: { size: 10 } } },
            y: { position: 'left', ticks: { font: { size: 10 } }, title: { display: true, text: 'W', font: { size: 10 } } },
            y1: { position: 'right', grid: { drawOnChartArea: false }, ticks: { font: { size: 10 } }, title: { display: true, text: 'bpm / km/h', font: { size: 10 } } }
          } }
      });
    })();
    </script>
    <?php endif; ?>
    <?php foot(); exit;
}

if ($p === 'zones') {
    head(t('Zones d’entraînement'), 'zones');
    $lthr = (float)cfg('lthr', 0);
    $runThrPace = (int)cfg('run_thr_pace', 0);

    $coggan = [
        ['Z1 Récupération active', 0, 0.55, 'Récupération post-séance intense, amélioration du retour veineux', '#94a3b8'],
        ['Z2 Endurance fondamentale', 0.56, 0.75, 'Capacité aérobie, oxydation des lipides, endurance de base', '#0ea5e9'],
        ['Z3 Tempo / Allure course', 0.76, 0.90, 'Rythme soutenu aérobie, développement de l’endurance de force', '#10b981'],
        ['Z4 Seuil lactique (FTP)', 0.91, 1.05, 'Amélioration de la puissance au seuil et clairance des lactates', '#f59e0b'],
        ['Z5 VO2max / Puissance aérobie', 1.06, 1.20, 'Capacité cardio-vasculaire maximale et consommation d’O2', '#f97316'],
        ['Z6 Capacité anaérobie', 1.21, 1.50, 'Efforts courts violents (30s à 2min), tolérance lactique', '#f43f5e'],
        ['Z7 Puissance neuromusculaire', 1.51, null, 'Sprints explosifs maximaux (< 20s), recrutement moteur', '#a855f7'],
    ];

    $hz = [
        ['Z1 Récupération', 0, 0.81],
        ['Z2 Aérobie / Endurance', 0.82, 0.89],
        ['Z3 Tempo', 0.90, 0.93],
        ['Z4 Seuil (Seuil LTHR)', 0.94, 0.99],
        ['Z5 Anaérobie / Max', 1.00, null],
    ];
    ?>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Zones d'entraînement physiologiques</h1>
        <p class="text-sm text-muted-foreground">Calibration des zones Coggan pour le vélo et seuil LTHR pour la fréquence cardiaque</p>
      </div>

      <div class="grid lg:grid-cols-2 gap-6">
        <div class="card">
          <header class="p-4 border-b flex items-center justify-between">
            <div>
              <h3 class="text-base font-semibold">Zones de Puissance (Modèle Coggan)</h3>
              <p class="text-xs text-muted-foreground">Basé sur votre FTP de <strong><?= n($ftp) ?> W</strong></p>
            </div>
            <a href="?p=settings" class="text-xs text-primary hover:underline">Modifier FTP →</a>
          </header>
          <section class="p-0">
            <div class="table-container border-0 rounded-none">
              <table class="table">
                <thead>
                  <tr><th>Zone</th><th>Plage Watts</th><th>Description physiologique</th></tr>
                </thead>
                <tbody>
                  <?php foreach ($coggan as [$l, $a, $b, $desc, $col]): ?>
                    <tr>
                      <td class="font-semibold text-xs whitespace-nowrap">
                        <span class="inline-block w-2.5 h-2.5 rounded-full mr-1.5" style="background-color: <?= $col ?>"></span>
                        <?= $l ?>
                      </td>
                      <td class="tabular-nums font-bold text-xs whitespace-nowrap">
                        <?= $b === null ? '> ' . round($ftp * $a) . ' W' : round($ftp * $a) . ' – ' . round($ftp * $b) . ' W' ?>
                      </td>
                      <td class="text-xs text-muted-foreground"><?= $desc ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <div class="space-y-6">
          <div class="card">
            <header class="p-4 border-b flex items-center justify-between">
              <div>
                <h3 class="text-base font-semibold">Zones Fréquence Cardiaque (Friel LTHR)</h3>
                <p class="text-xs text-muted-foreground">Basé sur votre LTHR de <strong><?= $lthr ? n($lthr) . ' bpm' : 'Non configuré' ?></strong></p>
              </div>
              <a href="?p=settings" class="text-xs text-primary hover:underline">Modifier LTHR →</a>
            </header>
            <section class="p-0">
              <?php if ($lthr > 0): ?>
                <div class="table-container border-0 rounded-none">
                  <table class="table">
                    <thead><tr><th>Zone</th><th>Plage FC</th><th>% LTHR</th></tr></thead>
                    <tbody>
                      <?php foreach ($hz as [$l, $a, $b]): ?>
                        <tr>
                          <td class="font-medium text-xs"><?= $l ?></td>
                          <td class="tabular-nums font-bold text-xs">
                            <?= $b === null ? '> ' . round($lthr * $a) . ' bpm' : round($lthr * $a) . ' – ' . round($lthr * $b) . ' bpm' ?>
                          </td>
                          <td class="tabular-nums text-xs text-muted-foreground">
                            <?= $b === null ? '> ' . round($a * 100) . '%' : round($a * 100) . ' – ' . round($b * 100) . '%' ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php else: ?>
                <div class="p-4 text-xs text-muted-foreground">Renseignez votre seuil de fréquence cardiaque (LTHR) dans les paramètres.</div>
              <?php endif; ?>
            </section>
          </div>

          <div class="card">
            <header class="p-4 border-b">
              <h3 class="text-base font-semibold">Allure Seuil Course à pied (rTSS)</h3>
              <p class="text-xs text-muted-foreground">Référence pour le calcul de la charge en course</p>
            </header>
            <section class="p-4 text-sm">
              <div class="flex items-center justify-between">
                <span>Allure seuil actuelle :</span>
                <span class="font-bold tabular-nums text-primary">
                  <?= $runThrPace ? sprintf('%d:%02d /km', intdiv($runThrPace, 60), $runThrPace % 60) : 'Non configurée' ?>
                </span>
              </div>
            </section>
          </div>
        </div>
      </div>
    </div>
    <?php foot(); exit;
}

/* ========================================================
   PROGRESSION (RAPPORT HEBDO / EFFICIENCE / RECORDS)
   ======================================================== */
if ($p === 'progress') {
    head(t('Progression'), 'progress');
    if (!$count) { empty_state(); foot(); exit; }

    $wks = array_values(progress_weeks(10));
    $curW = end($wks);
    $prevW = count($wks) > 1 ? $wks[count($wks) - 2] : null;
    $eff = progress_efficiency();
    $prs = progress_prs();
    $alerts = progress_alerts();
    $rpeAvg = $curW['rpe_n'] ? round($curW['rpe_sum'] / $curW['rpe_n'], 1) : null;
    $dsub = function (float $cur, ?float $prev, int $dec = 0, string $unit = ''): string {
        if ($prev === null) return 'pas de semaine précédente';
        $d = $cur - $prev;
        return sprintf('%s%s%s vs semaine précédente', $d > 0 ? '+' : ($d < 0 ? '−' : '='), n(abs($d), $dec), $unit);
    };
    $dfmt = fn(?string $d): string => $d ? date('d/m/y', strtotime($d)) : '–';
    $feelLb = ['top' => 'Au top', 'bien' => 'Bien', 'normal' => 'Normal', 'dur' => 'Dur', 'epuise' => 'Épuisé'];
    $gs = progress_goal_status();

    /* Volume annuel : heures et km par sport — année civile (1er janvier → 31 décembre), année sélectionnable */
    $volYr = (int)($_GET['voly'] ?? date('Y'));
    $volYrMin = (int)$pdo->query("SELECT MIN(substr(date,1,4)) FROM activities WHERE date IS NOT NULL AND date <> ''")->fetchColumn() ?: (int)date('Y');
    if ($volYrMin < 2000 || $volYrMin > (int)date('Y')) $volYrMin = (int)date('Y');
    if ($volYr < $volYrMin || $volYr > (int)date('Y')) $volYr = (int)date('Y');
    $volYears = [];
    for ($y = $volYrMin; $y <= (int)date('Y'); $y++) $volYears[] = $y;
    $volYear = [];
    $volMonths = [];
    $stVol = $pdo->prepare("SELECT substr(date,1,10) d, sport, duration, distance, tss FROM activities WHERE substr(date,1,10) >= ? AND substr(date,1,10) <= ?");
    $stVol->execute([$volYr . '-01-01', $volYr . '-12-31']);
    foreach ($stVol->fetchAll() as $r) {
        $sp = $r['sport'];
        $m = substr($r['d'], 0, 7);
        $h = (int)$r['duration'] / 3600;
        $km = (float)$r['distance'] / 1000;
        if (!isset($volYear[$sp])) $volYear[$sp] = ['h' => 0.0, 'km' => 0.0, 'tss' => 0.0, 'n' => 0];
        $volYear[$sp]['h'] += $h;
        $volYear[$sp]['km'] += $km;
        $volYear[$sp]['tss'] += (float)$r['tss'];
        $volYear[$sp]['n']++;
        if (!isset($volMonths[$m][$sp])) $volMonths[$m][$sp] = ['h' => 0.0, 'km' => 0.0, 'n' => 0];
        $volMonths[$m][$sp]['h'] += $h;
        $volMonths[$m][$sp]['km'] += $km;
        $volMonths[$m][$sp]['n']++;
    }
    $volSports = ['ride' => 'Vélo', 'run' => 'Course', 'swim' => 'Natation', 'other' => 'Autre'];
    $volColors = ['ride' => '#0284c7', 'run' => '#10b981', 'swim' => '#06b6d4', 'other' => '#8b5cf6'];
    $volMsFr = [1 => 'janv.', 2 => 'févr.', 3 => 'mars', 4 => 'avr.', 5 => 'mai', 6 => 'juin', 7 => 'juil.', 8 => 'août', 9 => 'sept.', 10 => 'oct.', 11 => 'nov.', 12 => 'déc.'];
    $volRows = [];   /* [label, h, km, n, per-sport] — 12 mois de l'année civilé, janvier → décembre */
    for ($m = 1; $m <= 12; $m++) {
        $mk = sprintf('%04d-%02d', $volYr, $m);
        $rowS = $volMonths[$mk] ?? [];
        $th = 0.0;
        $tkm = 0.0;
        $tn = 0;
        foreach ($rowS as $s) { $th += $s['h']; $tkm += $s['km']; $tn += $s['n']; }
        $volRows[] = ['m' => $mk, 'lbl' => $volMsFr[(int)substr($mk, 5, 2)] . ' ' . substr($mk, 2, 2), 'h' => $th, 'km' => $tkm, 'n' => $tn, 'sp' => $rowS];
    }
    /* séries des camemberts : sports réellement pratiqués */
    $volCLbl = [];
    $volCCol = [];
    $volCH = [];
    $volCK = [];
    foreach ($volSports as $vk => $vl) {
        $vy = $volYear[$vk] ?? null;
        if ($vy && ($vy['h'] > 0.01 || $vy['km'] > 0.01)) {
            $volCLbl[] = $vl;
            $volCCol[] = $volColors[$vk];
            $volCH[] = round($vy['h'], 1);
            $volCK[] = round($vy['km']);
        }
    }
    ?>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Progression</h1>
        <p class="text-sm text-muted-foreground">Rapport hebdomadaire, efficience (TSS/RPE), records personnels et signaux de surmenage</p>
      </div>

      <!-- Rapport de la semaine -->
      <div class="card" id="weekCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Rapport de la semaine</h3>
          <p class="text-xs text-muted-foreground">Semaine en cours (du <?= date('d/m', strtotime($curW['monday'])) ?> au <?= date('d/m') ?>), comparée à la précédente</p>
        </header>
        <section class="p-4 space-y-4">
          <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-4">
            <?php
            stat_card('Séances', (string)$curW['sessions'], $dsub($curW['sessions'], $prevW ? $prevW['sessions'] : null));
            stat_card('Temps', fmt_dur($curW['time']), $dsub($curW['time'], $prevW ? $prevW['time'] : null));
            stat_card('Distance', n($curW['km'], 1) . ' km', $dsub($curW['km'], $prevW ? $prevW['km'] : null, 1, ' km'));
            stat_card('Charge', n($curW['tss']) . ' TSS', $dsub($curW['tss'], $prevW ? $prevW['tss'] : null, 0, ' TSS'));
            stat_card('RPE moyen', $rpeAvg !== null ? n($rpeAvg, 1) : '–', 'sur ' . $curW['rpe_n'] . ' séance(s) notée(s)');
            ?>
          </div>

          <!-- Objectifs de la semaine -->
          <div class="flex items-center justify-between gap-2">
            <h4 class="text-sm font-semibold">Objectifs de la semaine</h4>
            <a href="#" onclick="goalsToggle(); return false;" class="text-xs text-muted-foreground hover:underline"><?= $gs['goals_set'] ? 'Modifier' : 'Définir' ?> les objectifs</a>
          </div>
          <div id="goalsForm" class="hidden card p-4 border bg-muted/20">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
              <?php foreach (PROGRESS_GOAL_SPORTS as $sp => $lb): ?>
                <div class="space-y-2">
                  <p class="text-sm font-medium"><?= h($lb) ?></p>
                  <label class="text-xs text-muted-foreground flex items-center justify-between gap-2">TSS / semaine
                    <input id="g-tss-<?= $sp ?>" type="number" min="0" max="3000" step="10" value="<?= (int)$gs['sports'][$sp]['goal_tss'] ?>" class="input h-8 w-24 text-sm">
                  </label>
                  <label class="text-xs text-muted-foreground flex items-center justify-between gap-2">Heures / semaine
                    <input id="g-time-<?= $sp ?>" type="number" min="0" max="28" step="0.5" value="<?= $gs['sports'][$sp]['goal_time'] > 0 ? round($gs['sports'][$sp]['goal_time'] / 3600, 1) : '0' ?>" class="input h-8 w-24 text-sm">
                  </label>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="mt-4 flex items-center gap-2">
              <button type="button" class="btn" data-size="sm" onclick="goalsSave()">Enregistrer</button>
              <button type="button" class="btn" data-size="sm" data-variant="ghost" onclick="goalsToggle()">Annuler</button>
            </div>
          </div>
          <?php if ($gs['goals_set']): ?>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
              <?php render_goals_grid($gs); ?>
            </div>
          <?php else: ?>
            <p class="text-xs text-muted-foreground">Aucun objectif défini — clique sur « Définir les objectifs » pour fixer tes cibles TSS et heures par sport. Les jauges apparaîtront ici et sur le tableau de bord.</p>
          <?php endif; ?>

          <div class="table-container">
            <table class="table text-sm">
              <thead>
                <tr>
                  <th>Semaine</th>
                  <th>Séances</th>
                  <th>Temps</th>
                  <th>dont vélo</th>
                  <th>dont course</th>
                  <th>Charge</th>
                  <th>RPE moyen</th>
                  <th>Ressentis</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($wks as $w): ?>
                  <tr class="<?= $w === $curW ? 'bg-muted/40 font-semibold' : '' ?>">
                    <td>Sem. <?= date('W', strtotime($w['monday'])) ?> <span class="text-muted-foreground font-normal">(du <?= date('d/m', strtotime($w['monday'])) ?>)</span></td>
                    <td><?= $w['sessions'] ?></td>
                    <td><?= fmt_dur($w['time']) ?></td>
                    <td><?= n($w['km_sport']['ride']) ?> km</td>
                    <td><?= n($w['km_sport']['run']) ?> km</td>
                    <td><?= n($w['tss']) ?></td>
                    <td><?= $w['rpe_n'] ? n($w['rpe_sum'] / $w['rpe_n'], 1) : '–' ?></td>
                    <td class="text-xs">
                      <?php if ($w['feel']): foreach ($w['feel'] as $fk => $fnb): ?>
                        <span class="whitespace-nowrap mr-2"><?= (int)$fnb ?> × <?= $feelLb[$fk] ?? h($fk) ?></span>
                      <?php endforeach; else: ?><span class="text-muted-foreground">–</span><?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <p class="text-xs text-muted-foreground">Le RPE moyen et les ressentis se remplissent depuis le badge en haut de chaque séance — plus de séances notées, plus le rapport est précis.</p>
        </section>
      </div>

      <!-- Volume annuel -->
      <div class="card" id="volCard">
        <header class="p-4 border-b flex items-start justify-between gap-3 flex-wrap">
          <div>
            <h3 class="text-base font-semibold">Volume annuel — heures &amp; kilomètres</h3>
            <p class="text-xs text-muted-foreground">Année <?= $volYr ?> · du 1er janvier au 31 décembre, répartition par sport — camemberts + mois par mois</p>
          </div>
          <label class="flex items-center gap-2 text-xs text-muted-foreground">Année
            <select class="input h-8 w-24 text-sm" onchange="if (this.value) location.href = '?p=progress&voly=' + this.value + '#volCard'">
              <?php foreach ($volYears as $vy2): ?>
                <option value="<?= $vy2 ?>"<?= $vy2 === $volYr ? ' selected' : '' ?>><?= $vy2 ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </header>
        <section class="p-4 space-y-4">
          <?php
          $volTh = array_sum(array_column($volYear, 'h'));
          $volTkm = array_sum(array_column($volYear, 'km'));
          $volTn = array_sum(array_column($volYear, 'n'));
          ?>
          <div class="grid sm:grid-cols-2 gap-4">
            <div class="rounded-lg border p-3">
              <p class="mb-2 text-xs font-medium text-muted-foreground">Heures par sport (<?= $volYr ?>)</p>
              <div class="h-56 w-full"><canvas id="volHours"></canvas></div>
            </div>
            <div class="rounded-lg border p-3">
              <p class="mb-2 text-xs font-medium text-muted-foreground">Kilomètres par sport (<?= $volYr ?>)</p>
              <div class="h-56 w-full"><canvas id="volKm"></canvas></div>
            </div>
          </div>
          <div class="table-container">
            <table class="table text-sm">
              <thead>
                <tr>
                  <th>Mois</th>
                  <th>Séances</th>
                  <th>Temps</th>
                  <th class="text-sky-600 dark:text-sky-400">Vélo</th>
                  <th class="text-emerald-600 dark:text-emerald-400">Course</th>
                  <th class="text-cyan-600 dark:text-cyan-400">Natation</th>
                  <th class="text-purple-600 dark:text-purple-400">Autre</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach (array_reverse($volRows) as $vr): ?>
                <tr class="<?= $vr['m'] === date('Y-m') ? 'bg-muted/40 font-semibold' : '' ?><?= $vr['n'] === 0 ? ' opacity-50' : '' ?>">
                  <td class="font-medium"><?= h(ucfirst($vr['lbl'])) ?></td>
                  <td class="tabular-nums"><?= $vr['n'] ?: '–' ?></td>
                  <td class="tabular-nums font-semibold"><?= $vr['h'] > 0 ? n($vr['h'], 1) . ' h' : '–' ?></td>
                  <?php foreach (['ride', 'run', 'swim', 'other'] as $vk): $vs = $vr['sp'][$vk] ?? null; ?>
                    <td class="tabular-nums text-xs"><?= $vs ? n($vs['h'], 1) . ' h · ' . n($vs['km'], ($vk === 'swim' && $vs['km'] < 100) ? 1 : 0) . ' km' : '–' ?></td>
                  <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr class="bg-muted/40 border-t font-semibold">
                  <td>Total <?= $volYr ?></td>
                  <td class="tabular-nums"><?= $volTn ?></td>
                  <td class="tabular-nums"><?= n($volTh, 0) ?> h</td>
                  <?php foreach (['ride', 'run', 'swim', 'other'] as $vk): $vy = $volYear[$vk] ?? null; ?>
                    <td class="tabular-nums text-xs"><?= $vy && $vy['n'] > 0 ? n($vy['h'], 0) . ' h · ' . n($vy['km'], 0) . ' km' : '–' ?></td>
                  <?php endforeach; ?>
                </tr>
              </tfoot>
            </table>
          </div>
        </section>
        <script>
        (function () {
          const lb = <?= json_encode($volCLbl, JSON_UNESCAPED_UNICODE) ?>;
          const cc = <?= json_encode($volCCol) ?>;
          if (!lb.length) return;
          const opt = { maintainAspectRatio: false, cutout: '55%', plugins: { legend: { position: 'bottom' } } };
          new Chart('volHours', { type: 'doughnut', data: { labels: lb, datasets: [{ data: <?= json_encode($volCH) ?>, backgroundColor: cc, borderWidth: 0 }] }, options: opt });
          new Chart('volKm', { type: 'doughnut', data: { labels: lb, datasets: [{ data: <?= json_encode($volCK) ?>, backgroundColor: cc, borderWidth: 0 }] }, options: opt });
        })();
        </script>
      </div>

      <!-- Efficience TSS/RPE -->
      <div class="card" id="effCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Efficience — ratio TSS / RPE</h3>
          <p class="text-xs text-muted-foreground">Charge physique produite par unité d'effort perçu : une hausse régulière signifie que tu encaisses plus de charge pour une sensation identique (~90 jours)</p>
        </header>
        <section class="p-4">
          <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
            <?php
            stat_card('30 derniers jours', $eff['avg30'] !== null ? n($eff['avg30'], 1) : '–', 'TSS/RPE moyen');
            stat_card('30 j précédents', $eff['avgPrev'] !== null ? n($eff['avgPrev'], 1) : '–', 'comparaison');
            stat_card('Tendance', $eff['delta'] !== null ? sprintf('%+.1f', $eff['delta']) : '–', $eff['delta'] !== null ? ($eff['delta'] > 0 ? 'en progression' : ($eff['delta'] < 0 ? 'en baisse — surveille' : 'stable')) : 'pas assez de données');
            stat_card('Séances notées', (string)count($eff['vals']), 'avec TSS et RPE renseignés (90 j)');
            ?>
          </div>
          <?php if ($eff['vals']): ?>
            <div class="h-64 w-full"><canvas id="effChart"></canvas></div>
          <?php else: ?>
            <p class="text-sm text-muted-foreground">Renseigne le RPE de quelques séances pour construire la courbe.</p>
          <?php endif; ?>
        </section>
      </div>

      <!-- Records personnels -->
      <?php if (!empty($prs['pending'])): ?>
        <div class="alert">
          <h3>Analyse des flux en cours</h3>
          <p class="text-xs text-muted-foreground"><?= (int)$prs['pending'] ?> séance(s) restante(s) à analyser pour les records (60 par chargement, pour ne pas ralentir la page). Recharge dans quelques instants pour la suite.</p>
        </div>
      <?php endif; ?>
      <div class="grid lg:grid-cols-2 gap-6" id="prCard">
        <?php foreach ([['key' => 'pw', 'title' => 'Puissance (vélo)', 'lab' => PR_POWER_LABELS, 'unit' => ' W'], ['key' => 'hr', 'title' => 'Fréquence cardiaque', 'lab' => PR_HR_LABELS, 'unit' => ' bpm']] as $grp): $store = $prs[$grp['key']] ?? []; ?>
        <div class="card">
          <header class="p-4 border-b">
            <h3 class="text-base font-semibold">Records — <?= $grp['title'] ?></h3>
            <p class="text-xs text-muted-foreground">Meilleures moyennes glissantes détectées automatiquement dans les flux (1 Hz)</p>
          </header>
          <section class="p-0">
            <div class="table-container border-0 rounded-none">
              <table class="table text-sm">
                <thead>
                  <tr>
                    <th>Durée</th>
                    <th>Record</th>
                    <th>Δ vs précédent</th>
                    <th>Date</th>
                    <th>Séance</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($grp['lab'] as $d => $lab): $rec = $store[$d] ?? null; $prevVal = ($rec && !empty($rec['hist'])) ? end($rec['hist'])['val'] : null; $dv = ($rec && $prevVal !== null) ? (float)$rec['val'] - $prevVal : null; ?>
                  <tr>
                    <td class="font-medium"><?= h($lab) ?></td>
                    <td class="tabular-nums font-semibold"><?= $rec ? n($rec['val']) . $grp['unit'] : '–' ?></td>
                    <td class="tabular-nums <?= $dv !== null && $dv > 0 ? 'text-emerald-600 dark:text-emerald-400' : '' ?>"><?= $dv !== null ? ($dv > 0 ? '+' . n($dv) : '0') . $grp['unit'] : '–' ?></td>
                    <td><?= $rec ? $dfmt($rec['date'] ?? null) : '–' ?></td>
                    <td class="max-w-[180px] truncate">
                      <?php if ($rec && !empty($rec['act_id'])): ?>
                        <a class="hover:underline" href="?p=activity&id=<?= h($rec['act_id']) ?>"><?= h($rec['name'] ?: 'Séance #' . $rec['act_id']) ?></a>
                      <?php else: ?>–<?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>
        </div>
        <?php endforeach; ?>
      </div>

      <?php $heat = progress_heatmap(); $heatLvl = function (float $tss): string {
          if ($tss <= 0) return 'bg-muted';
          if ($tss < 100) return 'bg-emerald-500/25';
          if ($tss < 200) return 'bg-emerald-500/45';
          if ($tss < 350) return 'bg-emerald-500/70';
          return 'bg-emerald-500';
      }; ?>
      <div class="card" id="heatCard">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Assiduité — 12 derniers mois</h3>
          <p class="text-xs text-muted-foreground">Une case par jour, intensité selon le TSS (tous sports) · série en cours : <?= (int)$heat['streak'] ?> jour(s) · record : <?= (int)$heat['longest'] ?> jours</p>
        </header>
        <section class="p-4 space-y-3">
          <div class="overflow-x-auto pb-1">
            <div class="flex gap-[3px] w-max mx-auto sm:mx-0">
              <?php foreach (array_chunk($heat['cells'], 7, true) as $chunk): ?>
                <div class="flex flex-col gap-[3px]">
                  <?php foreach ($chunk as $k => $c): ?>
                    <span class="inline-block h-3 w-3 rounded-[3px] <?= $heatLvl($c['tss']) ?>" title="<?= h(date('d/m', strtotime($k)) . ' — ' . ($c['n'] ? $c['n'] . ' séance(s), ' . round($c['tss']) . ' TSS' : 'repos')) ?>"></span>
                  <?php endforeach; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-muted-foreground">
            <span><?= n($heat['sessions']) ?> séances</span>
            <span><?= n($heat['active_days']) ?> jours actifs</span>
            <span><?= n($heat['tss']) ?> TSS cumulés</span>
            <span class="inline-flex items-center gap-1.5 ml-auto">Moins
              <span class="inline-block h-3 w-3 rounded-[3px] bg-muted"></span>
              <span class="inline-block h-3 w-3 rounded-[3px] bg-emerald-500/25"></span>
              <span class="inline-block h-3 w-3 rounded-[3px] bg-emerald-500/45"></span>
              <span class="inline-block h-3 w-3 rounded-[3px] bg-emerald-500/70"></span>
              <span class="inline-block h-3 w-3 rounded-[3px] bg-emerald-500"></span>
            Plus</span>
          </div>
        </section>
      </div>


      <!-- Alertes -->
      <div class="card" id="progressAlerts">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Alertes &amp; signaux de surmenage</h3>
          <p class="text-xs text-muted-foreground">Charge, fraîcheur (TSB), ressenti et restitution (HRV, FC repos) — indicateurs indicatifs, pas un diagnostic médical</p>
        </header>
        <section class="p-4 grid sm:grid-cols-2 xl:grid-cols-3 gap-3">
          <?php if (!$alerts): ?>
            <p class="text-sm text-muted-foreground col-span-full">Aucun signal d'alerte — charge et récupération sont cohérentes.</p>
          <?php else: foreach ($alerts as $al): $sev = alert_sev($al['sev']); ?>
            <div class="rounded-lg border p-3 <?= $sev['box'] ?>">
              <div class="flex items-center gap-2 text-sm font-medium mb-1"><?= $sev['dot'] ?><?= h($al['title']) ?></div>
              <p class="text-xs text-muted-foreground"><?= h($al['msg']) ?></p>
            </div>
          <?php endforeach; endif; ?>
        </section>
      </div>
    </div>

    <script>
    (() => {
      const eff = <?= json_encode($eff['vals']) ?>;
      if (!eff.length) return;
      const labels = eff.map(v => v.date.slice(8, 10) + '/' + v.date.slice(5, 7));
      new Chart('effChart', {
        type: 'line',
        data: {
          labels,
          datasets: [{
            label: 'TSS / RPE',
            data: eff.map(v => v.ratio),
            borderColor: '#0284c7',
            backgroundColor: 'rgba(2,132,199,.12)',
            fill: true,
            tension: .3,
            pointRadius: 2,
            borderWidth: 2
          }]
        },
        options: {
          maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            y: { title: { display: true, text: 'TSS par unité de RPE' } },
            x: { ticks: { maxTicksLimit: 12 } }
          }
        }
      });
    })();
    </script>
    <script>
    function goalsToggle() {
      document.getElementById('goalsForm').classList.toggle('hidden');
    }

    async function goalsSave() {
      try {
        const goals = {};
        for (const sp of ['ride', 'run', 'other']) {
          goals[sp] = {
            tss: Math.max(0, parseInt(document.getElementById('g-tss-' + sp).value || '0', 10) || 0),
            time: Math.round(Math.max(0, parseFloat((document.getElementById('g-time-' + sp).value || '0').replace(',', '.')) || 0) * 3600)
          };
        }
        await call('week_goals_set', { goals: JSON.stringify(goals) });
        location.reload();
      } catch (e) {
        alert(e.message);
      }
    }
    </script>
    <?php foot(); exit;
}

/* ========================================================
   PARAMÈTRES (SETTINGS)
   ======================================================== */
if ($p === 'settings') {
    head(t('Paramètres'), 'settings');
    $pt = (int)cfg('run_thr_pace', 0);
    $f = fn($k, $d = '') => h(cfg($k, $d));
    $gs = garmin_status();
    $gsUidErr = '';
    if ($gs['connected'] && $gs['user_id'] === '') {
        try { garmin_permissions(); $gs['user_id'] = (string)cfg('garmin_user_id', ''); $gs['display'] = (string)cfg('garmin_user_display', ''); } catch (Throwable $e) { $gsUidErr = $e->getMessage(); }
    }
    $zs = zepp_status();
    $isAdm = !auth_enabled() || is_admin();
    $icuOk = trim((string)cfg('api_key', '')) !== '';
    ?>
    <div class="space-y-6">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Paramètres</h1>
        <p class="text-sm text-muted-foreground">Compte, connexions, seuils d'entraînement et module coach — tout se règle ici</p>
      </div>

      <div id="settingsTabs" class="flex w-fit gap-1 rounded-lg border p-1">
        <button type="button" data-stab="params" class="rounded-md px-3 py-1.5 text-sm">Paramètres</button>
        <button type="button" data-stab="connexions" class="rounded-md px-3 py-1.5 text-sm">Connexions</button>
      </div>

      <?php if (isset($_GET['purged'])): ?><div class="alert" data-variant="destructive"><h2>Base réinitialisée : toutes les données locales ont été supprimées.</h2></div><?php endif; ?>

      <?php if (isset($_GET['saved'])): ?>
        <div class="alert">
          <h3>Paramètres enregistrés</h3>
          <p class="text-xs text-muted-foreground">Les nouveaux seuils seront appliqués aux prochains calculs. Cliquez sur « Recalculer l’historique » pour mettre à jour les séances passées.</p>
        </div>
      <?php endif; ?>

      <?php if (isset($_GET['welcome'])): ?>
        <div class="alert"><h3>Bienvenue sur TRQ</h3><p class="text-xs text-muted-foreground">Pour commencer : renseignez votre clé API intervals.icu et vos seuils ci-dessous, enregistrez, puis lancez « Synchroniser ». Vous pouvez aussi générer des données de démonstration depuis le tableau de bord.</p></div>
      <?php endif; ?>

      <?php if (isset($_GET['err'])): ?>
        <div class="alert" data-variant="destructive"><h2><?= h((string)$_GET['err']) ?></h2></div>
      <?php endif; ?>

      <?php if (isset($_GET['garmin'])): ?>
        <?php if ((int)$_GET['garmin'] === 1): ?>
        <?php $gmAdmin = !auth_enabled() || ((current_user()['role'] ?? '') === 'admin'); ?>
        <div class="alert"><h3>Compte Garmin Connect lié ✓</h3><p class="text-xs text-muted-foreground"><?= $gmAdmin ? "Reste 2 étapes : ① enregistrer l'URL du webhook (affichée dans la carte Garmin) sur les endpoints push du portail Garmin — c'est elle qui fera arriver séances, sommeil, FC repos et HRV ; ② « Envoyer (7 j) » pour pousser tes séances structurées vers la montre." : 'C\'est tout : Garmin enverra automatiquement tes séances et tes données de santé dès que ta montre se synchronise.' ?></p></div>
        <?php else: ?>
        <div class="alert"><h3>Garmin déconnecté</h3><p class="text-xs text-muted-foreground">Aucune donnée Garmin n'est conservée : les clés d'accès ont été supprimées de ta base.</p></div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if (auth_enabled()): $cu = current_user(); ?>
      <div id="compte" class="card p-6 space-y-4 scroll-mt-20 sgroup-params max-w-3xl">
        <header class="flex items-start justify-between gap-3">
          <div><h3 class="text-base font-semibold">Mon compte</h3>
            <p class="text-xs text-muted-foreground"><?= h($cu['name']) ?> · <?= h($cu['email']) ?> · <?= $cu['role'] === 'admin' ? 'administrateur' : ($cu['role'] === 'coach' ? 'coach' : 'utilisateur') ?></p></div>
          <form method="post" action="login.php?a=logout"><button class="btn" data-variant="outline" data-size="sm" type="submit">Se déconnecter</button></form>
        </header>
        <form method="post" enctype="multipart/form-data" action="?p=settings" class="flex flex-wrap items-center gap-3">
          <input type="hidden" name="avatar_post" value="1">
          <?php $av = avatar_info(); ?>
          <?php if ($av): ?><img class="size-12 rounded-full object-cover border" alt="" src="?p=avatar&v=<?= (int)$av['ts'] ?>"><?php else: ?><span class="flex size-12 shrink-0 items-center justify-center rounded-full bg-primary text-lg font-semibold text-primary-foreground"><?= h(mb_strtoupper(mb_substr(trim((string)$cu['name']) ?: '?', 0, 1))) ?></span><?php endif; ?>
          <div class="min-w-0">
            <p class="text-sm font-medium">Photo de profil</p>
            <p class="text-xs text-muted-foreground">JPEG, PNG, WebP ou GIF · 4 Mo max · recadrée en carré 256px si possible</p>
          </div>
          <input class="input h-9 w-auto max-w-full text-sm" type="file" name="avatar_file" accept="image/jpeg,image/png,image/webp,image/gif">
          <button class="btn" data-size="sm" type="submit">Enregistrer la photo</button>
          <?php if ($av): ?><button class="btn" data-variant="ghost" data-size="sm" type="submit" name="avatar_remove" value="1">Supprimer</button><?php endif; ?>
        </form>
        <div class="grid gap-3 sm:grid-cols-3">
          <div class="field"><label class="text-xs font-medium">Mot de passe actuel</label><input class="input text-sm" type="password" id="pwCur" autocomplete="current-password"></div>
          <div class="field"><label class="text-xs font-medium">Nouveau mot de passe</label><input class="input text-sm" type="password" id="pwNew" autocomplete="new-password"></div>
          <div class="field"><label class="text-xs font-medium">Confirmer</label><input class="input text-sm" type="password" id="pwNew2" autocomplete="new-password"></div>
        </div>
        <div class="flex flex-wrap items-center gap-3"><button type="button" class="btn" data-size="sm" id="pwChangeBtn">Changer le mot de passe</button><span class="text-xs" id="pwMsg"></span></div>
        <details class="rounded-lg border p-3">
          <summary class="cursor-pointer text-sm font-medium text-destructive">Supprimer mon compte</summary>
          <p class="mt-2 text-xs text-muted-foreground">Supprime définitivement votre compte et toutes vos données (activités, séances, réglages). Cette action est irréversible.</p>
          <div class="mt-3 flex flex-wrap items-center gap-2"><input class="input h-8 w-56 text-sm" type="password" id="accDelPw" placeholder="Votre mot de passe" autocomplete="current-password"><button type="button" class="btn" data-variant="destructive" data-size="sm" id="accDelBtn">Supprimer définitivement</button><span class="text-xs text-destructive" id="accDelMsg"></span></div>
        </details>
        <div class="rounded-lg border p-3 space-y-3">
          <p class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Apparence & langue</p>
          <div class="grid gap-4 sm:grid-cols-2">
            <div class="field">
              <label class="text-xs font-medium">Style</label>
              <select id="styleSel" class="select h-9 text-sm">
                <?php foreach (['vega', 'nova', 'maia', 'lyra', 'mira', 'luma', 'sera', 'rhea'] as $s) echo '<option value="' . $s . '">' . ucfirst($s) . '</option>'; ?>
              </select>
            </div>
            <form method="post" action="?p=settings" class="field">
              <label class="text-xs font-medium" for="langSel">Langue / Language</label>
              <select id="langSel" name="lang" class="select h-9 text-sm" onchange="this.form.submit()">
                <?php foreach (trq_langs() as $trqLc => $trqLn): ?>
                <option value="<?= $trqLc ?>"<?= trq_lang() === $trqLc ? ' selected' : '' ?>><?= htmlspecialchars($trqLn, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
              </select>
              <noscript><button class="btn mt-2" data-size="sm" type="submit">OK</button></noscript>
            </form>
          </div>
        </div>
      </div>
      <script>
      document.addEventListener('click', async (ev) => {   // délégation : la carte coach est rendue plus bas dans le DOM
      const btn = ev.target instanceof Element ? ev.target.closest('#coachCodeCopy') : null;
      if (!btn) return;
      const code = (btn.closest('div.card')?.querySelector('code')?.textContent ?? '').trim();
      if (!code) return;
      try { await navigator.clipboard.writeText(code); btn.textContent = '✓'; }
      catch (e) { btn.textContent = code; }
      setTimeout(() => { btn.textContent = <?= json_encode(t('Copier')) ?>; }, 1600);
    });
    document.getElementById('pwChangeBtn')?.addEventListener('click', async () => {
        const m = document.getElementById('pwMsg'); m.className = 'text-xs text-muted-foreground'; m.textContent = '…';
        try {
          await call('account_password', {current: pwCur.value, new: pwNew.value, new2: pwNew2.value});
          m.className = 'text-xs text-emerald-600 dark:text-emerald-400'; m.textContent = '✓ Mot de passe modifié'; pwCur.value = pwNew.value = pwNew2.value = '';
        } catch (e) { m.className = 'text-xs text-destructive'; m.textContent = e.message; }
      });
      document.getElementById('accDelBtn')?.addEventListener('click', async () => {
        if (!confirm('Supprimer définitivement votre compte et toutes vos données ?')) return;
        try { await call('account_delete', {password: accDelPw.value}); location.href = 'login.php'; }
        catch (e) { document.getElementById('accDelMsg').textContent = e.message; }
      });
      </script>
      <?php endif; ?>

      <form method="post" class="space-y-6">
        <div id="connexions" class="scroll-mt-20 space-y-3 sgroup-connex">
          <div>
            <h2 class="text-lg font-semibold tracking-tight">Connexions</h2>
            <p class="text-xs text-muted-foreground">Un service par carte : séances, données de santé, envoi des entraînements structurés</p>
          </div>
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
        <div id="connexion-icu" class="card p-5 space-y-3 scroll-mt-20">
          <header class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-orange-500/15 font-bold text-orange-500"><svg viewBox="0 0 24 24" class="size-6" fill="currentColor"><circle cx="12" cy="5" r="2.2"/><rect x="10.2" y="9.5" width="3.6" height="11" rx="1.8"/></svg></span>
              <div>
                <h3 class="text-base font-semibold">intervals.icu</h3>
                <p class="text-xs text-muted-foreground">Séances, TSS, calendrier — la source principale de tes données d'entraînement</p>
              </div>
            </div>
            <span class="badge" data-variant="<?= $icuOk ? 'default' : 'outline' ?>"><?= $icuOk ? '✓ Connecté' : 'Clé à renseigner' ?></span>
          </header>
          <?php if ($icuOk): ?><p class="text-sm"><?= (int)cfg('icu_linked_at', '0') > 0 ? 'Connecté depuis le <b>' . h(date('d/m/Y', (int)cfg('icu_linked_at', '0'))) . '</b>' : 'Connecté' ?><?= (string)cfg('athlete_id', '0') !== '0' ? ' <span class="text-xs text-muted-foreground">· athlète #' . h(cfg('athlete_id', '0')) . '</span>' : '' ?></p><?php endif; ?>
          <?php $icuFold = $icuOk && !$isAdm; ?>
          <?php if ($icuFold): ?><details class="rounded-lg border p-3"><summary class="cursor-pointer text-sm font-medium">Modifier la clé API ou l’ID athlète</summary><div class="mt-3 grid gap-4"><?php else: ?><div class="grid gap-4"><?php endif; ?>
            <div class="field">
              <label class="text-xs font-medium">Clé API intervals.icu</label>
              <input class="input text-sm" type="password" name="api_key" value="<?= $f('api_key') ?>" autocomplete="off" placeholder="ex: 123456789abcdef">
            </div>
            <div class="field">
              <label class="text-xs font-medium">ID Athlète (laissez 0 pour votre propre profil)</label>
              <input class="input text-sm" type="text" name="athlete_id" value="<?= $f('athlete_id', '0') ?>" inputmode="numeric">
              <p class="text-[11px] text-muted-foreground">Nombre seul, sans « i » ni espaces (ex : 12345 — depuis une URL intervals.icu/athlete/<b>i12345</b>, ne gardez que 12345).</p>
            </div>
          <?php if ($icuFold): ?></div></details><?php else: ?></div><?php endif; ?>
        </div>

        <?php if (!auth_enabled() || (($cu['role'] ?? '') === 'admin')): ?>
        <div class="card p-6 space-y-4">
          <header>
            <h3 class="text-base font-semibold">Connexion sécurisée (SSL)</h3>
            <p class="text-xs text-muted-foreground">À régler uniquement si la connexion à intervals.icu échoue avec « certificat SSL » (antivirus ou proxy qui inspecte le HTTPS).</p>
          </header>
          <div class="grid gap-4">
            <div class="field">
              <label class="text-xs font-medium">Bundle de certificats personnalisé (optionnel)</label>
              <input class="input text-sm" type="text" name="ca_bundle" value="<?= $f('ca_bundle') ?>" placeholder="C:\wamp64\bin\php\cacert.pem">
              <p class="mt-1 text-[11px] text-muted-foreground">Fichier .pem. Une copie du bundle Mozilla est déjà fournie (<code>assets/cacert.pem</code>) ; pour un antivirus ou un proxy d’entreprise, ajoutez-y le certificat racine de cet outil (exportable depuis son interface).</p>
            </div>
            <label class="flex items-start gap-2 text-sm">
              <input type="checkbox" name="ssl_noverify" value="1" class="mt-1" <?= cfg('ssl_verify', '1') === '0' ? 'checked' : '' ?>>
              <span>Ne pas vérifier le certificat SSL d’intervals.icu <span class="badge" data-variant="destructive">déconseillé</span><br>
                <span class="text-xs text-muted-foreground">Dépannage rapide : la connexion reste chiffrée mais l’identité du serveur n’est plus contrôlée. À éviter sur un Wi-Fi public.</span></span>
            </label>
            <div class="flex flex-wrap items-center gap-3">
              <button type="button" class="btn" data-variant="outline" data-size="sm" id="icuTestBtn">Tester la connexion</button>
              <span class="text-xs" id="icuTestMsg"></span>
            </div>
            <p class="text-[11px] text-muted-foreground">Le test utilise les réglages déjà <b>enregistrés</b> : cliquez d’abord sur « Enregistrer ».</p>
          </div>
        </div>
        <?php endif; ?>

        <div id="connexion-garmin" class="card p-5 space-y-3 scroll-mt-20">
          <header class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-[#007cc3]/15 text-[#007cc3] dark:text-[#4db2ff]"><svg viewBox="0 0 24 24" class="size-6" fill="currentColor"><path d="M12 3.2 21.8 20.8H2.2Z"/></svg></span>
              <div>
                <h3 class="text-base font-semibold">Garmin Connect</h3>
                <p class="text-xs text-muted-foreground">Accès Starter activé — santé &amp; activités en push, envoi des séances structurées vers la montre</p>
              </div>
            </div>
            <span class="badge" data-variant="<?= $gs['connected'] ? 'default' : 'outline' ?>"><?= $gs['connected'] ? '✓ Connecté' : ($gs['configured'] ? 'Prêt à connecter' : ($isAdm ? 'Clés à renseigner' : 'Bientôt disponible')) ?></span>
          </header>

          <?php if ($gs['connected']): ?>
          <div class="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm">
            <span><?= $gs['linked_at'] > 0 ? 'Connecté depuis le <b>' . h(date('d/m/Y', (int)$gs['linked_at'])) . '</b>' : 'Compte lié' ?> : <b><?= $gs['display'] !== '' ? h($gs['display']) : 'Garmin Connect' ?></b></span>
            <?php if ($gs['user_id'] !== ''): ?><span class="text-xs text-muted-foreground">ID Garmin : <code class="text-foreground" id="garminUid"><?= h($gs['user_id']) ?></code> <button type="button" class="underline decoration-dotted hover:text-foreground" onclick="navigator.clipboard.writeText('<?= h($gs['user_id']) ?>').then(()=>{this.textContent='Copié ✓';setTimeout(()=>this.textContent='Copier',1500)})">Copier</button> <span class="opacity-60">(identifiant du routage des push webhook)</span></span>
            <?php else: ?><span class="text-xs text-amber-600 dark:text-amber-400">ID Garmin indisponible<?= $gsUidErr !== '' ? ' — ' . h($gsUidErr) : '' ?>. Il se remplira automatiquement au prochain push webhook, ou via « Tester la connexion ».</span><?php endif; ?>
            <span class="text-xs text-muted-foreground">Connexion permanente — le token se renouvelle tout seul (aucune reconnexion à faire tant que tu ne te déconnectes pas toi-même)</span>
            <?php if (!empty($gs['token_note'])): ?><span class="text-xs text-amber-600 dark:text-amber-400"><?= h($gs['token_note']) ?></span><?php endif; ?>
            <a class="btn ml-auto" data-variant="destructive" data-size="sm" href="oauth_garmin.php?disconnect=1">Déconnecter</a>
          </div>
          <?php else: ?>
          <p class="text-sm text-muted-foreground">Fichier .FIT complet analysé (puissance, FC, GPS, couple…), sommeil &amp; FC repos/HRV en push, et envoi des séances structurées vers la montre.</p>
          <?php if (!$gs['configured'] && !$isAdm): ?><p class="text-xs text-muted-foreground">La connexion Garmin sera disponible dès que l’administrateur aura renseigné les clés de l’application.</p><?php endif; ?>
          <p class="text-[11px] text-muted-foreground">Données stockées uniquement dans ta base TRQ locale. Liaison révocable à tout moment depuis cette carte.</p>
          <?php endif; ?>

          <!-- Une ligne par flux (à la intervals.icu) -->
          <div class="rounded-lg border divide-y">
            <div class="p-3">
              <p class="text-sm font-medium"><?= ico('download') ?> Recevoir (push)</p>
              <p class="text-xs text-muted-foreground">Dernière réception : <?= !empty($gs['webhook_last']['when']) ? date('d/m H:i', (int)$gs['webhook_last']['when']) : '— en attente du premier push' ?><?php if (!empty($gs['webhook_last']['when'])): ?> · <?= (int)($gs['webhook_last']['res']['activities'] ?? 0) ?> séance(s) importée(s)<?= !empty($gs['webhook_last']['res']['skipped']) ? ', ' . (int)$gs['webhook_last']['res']['skipped'] . ' déjà présente(s) (doublon)' : '' ?><?= !empty($gs['webhook_last']['res']['pings']) ? ', ' . (int)$gs['webhook_last']['res']['pings'] . ' ping(s)' : '' ?><?= !empty($gs['webhook_last']['res']['pulled']) ? ', ' . (int)$gs['webhook_last']['res']['pulled'] . ' rappel(s) callback' : '' ?>, <?= (int)($gs['webhook_last']['res']['wellness'] ?? 0) ?> résumé(s) santé<?= !empty($gs['webhook_last']['res']['files']) ? ', ' . (int)$gs['webhook_last']['res']['files'] . ' FIT' : '' ?><?= !empty($gs['webhook_last']['res']['uid']) ? ' · <b>ID Garmin : ' . h((string)$gs['webhook_last']['res']['uid']) . '</b>' : '' ?><?= !empty($gs['webhook_last']['res']['errors']) ? ' · ' . ico('alert') . ' ' . h(implode(' ; ', array_slice($gs['webhook_last']['res']['errors'], 0, 2))) : '' ?><?php if (!empty($gs['webhook_last']['res']['ignored'])): ?> · <?= ico('alert') ?> <?= h((string)$gs['webhook_last']['res']['ignored']) ?><?php endif ?><?php if (!empty($gs['webhook_last']['res']['types'])): ?> <span class="opacity-60">(push : <?= h(implode(', ', array_map(fn($k, $v) => $k . ' ×' . $v, array_keys($gs['webhook_last']['res']['types']), $gs['webhook_last']['res']['types']))) ?>)</span><?php endif ?><?php elseif (!empty($gs['webhook_last']['error'])): ?> · <?= ico('alert') ?> <?= h((string)($gs['webhook_last']['error'] ?? '')) ?><?php endif ?></p>
              <?php if (!empty($gs['webhook_last']['res']['types']['activity']) && empty($gs['webhook_last']['res']['files']) && empty($gs['webhook_last']['res']['pings'])): ?>
              <p class="mt-1 text-[11px] text-amber-600 dark:text-amber-400"><?= ico('alert') ?> Séance reçue <b>sans fichier FIT</b> — Garmin n'a envoyé que le résumé (push : <?= h(implode(', ', array_keys($gs['webhook_last']['res']['types']))) ?>). Sur le portail Garmin (healthapi.garmin.com → Endpoint Configuration), coche « Enabled » + l'URL du webhook pour <b>Activity Files</b> (sans elle aucun FIT n'est jamais poussé, spec Health API §5), puis relance « Importer (30 j) » : le backfill régénère aussi les fichiers (spec révision 2.9.4).</p>
              <?php endif ?>
              <?php if (!auth_enabled() || (($cu['role'] ?? '') === 'admin')): ?>
              <p class="mt-1 text-[11px] text-muted-foreground break-all">URL à enregistrer dans le portail Garmin sur <b>tous</b> les endpoints push — <b>y compris « Activity Files », « Activity Details » et « Manual Activities »</b> : <code class="rounded bg-muted px-1" id="garminWebhookUri"><?= h(garmin_redirect_uri_url_base()) ?>/garmin_webhook.php</code> — <b>sans ?token=</b> : le portail supprime les paramètres de requête à l'enregistrement, l'authentification des push se fait par la signature officielle Garmin (X-Garmin-Signature).</p>
              <?php else: ?>
              <p class="mt-1 text-[11px] text-muted-foreground">Important : aucun réglage de ton côté. Garde simplement ta montre synchronisée avec Garmin Connect — TRQ est notifié automatiquement.</p>
              <?php endif; ?>
            </div>
            <div class="p-3 flex items-center justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="text-sm font-medium"><?= ico('download') ?> Importer les activités Garmin</p>
                <p class="text-xs text-muted-foreground">Pull direct des 30 derniers jours (inclut les séances créées manuellement) — utile si les push n'arrivent pas</p>
                <p class="text-xs text-destructive whitespace-pre-line" id="garminPullMsg"></p>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <button type="button" class="btn" data-variant="outline" data-size="sm" id="garminSimBtn">Simuler un push</button>
                <button type="button" class="btn" data-size="sm" id="garminBackfillBtn" <?= $gs['connected'] ? '' : 'disabled' ?>>Importer (30 j)</button>
              </div>
            </div>
            <div class="p-3 flex items-center justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="text-sm font-medium"><?= ico('upload') ?> Envoyer les séances planifiées</p>
                <p class="text-xs text-muted-foreground">Séances structurées → calendrier Garmin → montre</p>
                <p class="text-xs text-destructive whitespace-pre-line" id="garminPushMsg"></p>
              </div>
              <div class="flex items-center gap-2 shrink-0">
                <button type="button" class="btn" data-variant="ghost" data-size="sm" id="garminPushAllBtn" <?= $gs['connected'] ? '' : 'disabled' ?>>Envoyer (30 j)</button>
                <button type="button" class="btn" data-size="sm" id="garminPushBtn" <?= $gs['connected'] ? '' : 'disabled' ?>>Envoyer (7 j)</button>
              </div>
            </div>
            <?php if ($isAdm): ?>
            <div class="p-3 flex items-center justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="text-sm font-medium"><?= ico('key') ?> Autorisations Garmin</p>
                <p class="text-xs text-muted-foreground" id="garminPermsTxt"><?= !empty($gs['permissions']) && empty($gs['permissions']['err']) ? h(implode(' · ', array_map('strval', $gs['permissions']))) : 'non encore vérifiées' ?></p>
              </div>
              <button type="button" class="btn shrink-0" data-variant="outline" data-size="sm" id="garminTestBtn" <?= $gs['configured'] ? '' : 'disabled' ?>>Tester la connexion</button>
            </div>
            <?php endif; ?>
          </div>

          <?php if ($isAdm): ?>
          <details class="rounded-lg border p-3">
            <summary class="cursor-pointer text-sm font-medium">Paramètres développeur &amp; statut technique</summary>
            <div class="mt-3 grid gap-4 sm:grid-cols-2" id="garminKeys">
              <div class="field">
                <label class="text-xs font-medium">Client ID (portail développeur Garmin)</label>
                <input class="input text-sm" type="text" name="garmin_client_id" value="<?= h(garmin_client_creds()[0]) ?>" autocomplete="off" placeholder="ex : 4a2b8c…">
              </div>
              <div class="field">
                <label class="text-xs font-medium">Client Secret</label>
                <input class="input text-sm" type="password" name="garmin_client_secret" value="" autocomplete="new-password" placeholder="<?= $gs['configured'] ? 'déjà enregistré — laisser vide pour conserver' : 'à renseigner' ?>">
                <p class="text-[11px] text-muted-foreground">Champ write-only : ne le remplis que pour définir/remplacer le secret. Puis « Enregistrer » en bas de page, et « Se connecter ».</p>
              </div>
            </div>
            <ul class="mt-3 space-y-1 text-xs text-muted-foreground">
              <li>Clés développeur Garmin : <?= $gs['configured'] ? '✓ configurées' : 'à renseigner ci-dessus' ?></li>
              <li>Liaison du compte : <?= $gs['connected'] ? '✓ connecté' : 'pas encore liée' ?></li>
              <li>URL de rappel OAuth à enregistrer chez Garmin : <code class="rounded bg-muted px-1"><?= h(garmin_redirect_uri()) ?></code> (OAuth 2.0 + PKCE)</li>
              <li>URL de rappel webhook push (tous les endpoints) : <code class="rounded bg-muted px-1">garmin_webhook.php</code> (sans paramètre — le portail strip le ?token= ; auth par signature X-Garmin-Signature) — Garmin pousse, TRQ importe et répond ACK.</li>
              <li>Envoi des séances : Training API (<code>apis.garmin.com/training-api</code>) — en cas d'erreur, le détail est affiché dans la ligne « Envoyer » ci-dessus.</li>
            </ul>
            <?php $whLog = json_decode((string)gcfg('garmin_webhook_log', '[]'), true) ?: []; ?>
            <?php if ($whLog): ?>
            <details class="mt-3 rounded-lg border p-3">
              <summary class="cursor-pointer text-xs font-medium">Journal des push Garmin (<?= count($whLog) ?> derniers)</summary>
              <ul class="mt-2 space-y-1.5 text-[11px] text-muted-foreground">
                <?php foreach ($whLog as $e): ?>
                  <li class="break-all border-b pb-1 last:border-b-0">
                    <b class="text-foreground"><?= date('d/m H:i:s', (int)($e['when'] ?? 0)) ?></b>
                    — <?= h((string)($e['outcome'] ?? '')) ?> · signature : <?= h((string)($e['sig'] ?? '?')) ?> · token URL : <?= h((string)($e['tok'] ?? '?')) ?>
                    <?= !empty($e['msg']) ? ' · ' . h((string)$e['msg']) : '' ?>
                    <?= !empty($e['res']) ? ' · ' . h(json_encode($e['res'], JSON_UNESCAPED_UNICODE)) : '' ?>
                    <?= !empty($e['body']) ? '<br><code class="text-[10px] opacity-70">' . h((string)$e['body']) . '…</code>' : '' ?>
                  </li>
                <?php endforeach; ?>
              </ul>
            </details>
            <?php endif; ?>
            <?php
            /* Journal fichier persistant (indépendant du ring de 20 ci-dessus) : toutes les
               réceptions, téléchargements FIT, imports, erreurs… — lignes JSON dans data/. */
            $glogUser = @is_file(garmin_log_path($pdo)) ? array_slice(@file(garmin_log_path($pdo), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -30) : [];
            $glogGlob = @is_file(garmin_log_path(null)) ? array_slice(@file(garmin_log_path(null), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -10) : [];
            ?>
            <details class="mt-3 rounded-lg border p-3">
              <summary class="cursor-pointer text-xs font-medium">Journal fichier complet (réceptions, FIT, erreurs)</summary>
              <p class="mt-1 break-all text-[10px] text-muted-foreground">Fichier de ce compte : <code class="rounded bg-muted px-1"><?= h(garmin_log_path($pdo)) ?></code> · global : <code class="rounded bg-muted px-1"><?= h(garmin_log_path(null)) ?></code></p>
              <?php if ($glogUser): ?>
              <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-all rounded bg-muted/40 p-2 text-[10px] leading-relaxed"><?php foreach ($glogUser as $l) echo h($l) . "\n"; ?></pre>
              <?php else: ?>
              <p class="mt-2 text-[11px] text-muted-foreground">Aucune ligne pour ce compte — le fichier se remplit à chaque réception Garmin.</p>
              <?php endif; ?>
              <?php if ($glogGlob): ?>
              <p class="mt-2 text-[10px] font-medium text-muted-foreground">Événements globaux (hors compte) :</p>
              <pre class="mt-1 max-h-32 overflow-auto whitespace-pre-wrap break-all rounded bg-muted/40 p-2 text-[10px] leading-relaxed"><?php foreach ($glogGlob as $l) echo h($l) . "\n"; ?></pre>
              <?php endif; ?>
            </details>
          </details>
          <?php endif; ?>

          <?php if (!$gs['connected'] && $gs['configured']): ?>
          <div class="flex items-center gap-3 flex-wrap">
            <button type="button" class="btn" id="garminConnectBtn">Se connecter</button>
            <a class="text-xs text-muted-foreground underline decoration-dotted" href="oauth_garmin.php" target="_blank" rel="noopener">ou ouvrir dans un nouvel onglet</a>
          </div>
          <?php endif; ?>
        </div>

        <div id="connexion-zepp" class="card p-5 space-y-3 scroll-mt-20">
          <header class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-amber-500/15 text-sm font-black text-amber-600 dark:text-amber-400" aria-hidden="true">Z</span>
              <div>
                <h3 class="text-base font-semibold">Zepp / Amazfit</h3>
                <p class="text-xs text-muted-foreground">Zepp Open Platform — séances .FIT en push, sommeil &amp; santé, synchronisation à la demande</p>
              </div>
            </div>
            <span class="badge" data-variant="<?= $zs['connected'] ? 'default' : 'outline' ?>"><?= $zs['connected'] ? '✓ Connecté' : ($zs['configured'] ? 'Prêt à connecter' : ($isAdm ? 'Clés à renseigner' : 'Bientôt disponible')) ?></span>
          </header>

          <?php if ($zs['connected']): ?>
          <div class="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm">
            <span><?= $zs['linked_at'] > 0 ? 'Connecté depuis le <b>' . h(date('d/m/Y', (int)$zs['linked_at'])) . '</b>' : 'Compte lié' ?> : <b><?= $zs['display'] !== '' ? h($zs['display']) : 'Zepp' ?></b><?= $zs['user_id'] !== '' ? ' <span class="text-xs text-muted-foreground">· ' . h($zs['user_id']) . '</span>' : '' ?></span>
            <span class="text-xs text-muted-foreground">Token renouvelé tout seul en arrière-plan (aucune reconnexion à faire tant que tu ne te déconnectes pas toi-même)</span>
            <?php if (!empty($zs['token_note'])): ?><span class="text-xs text-amber-600 dark:text-amber-400"><?= h($zs['token_note']) ?></span><?php endif; ?>
            <a class="btn ml-auto" data-variant="destructive" data-size="sm" href="oauth_zepp.php?disconnect=1">Déconnecter</a>
          </div>
          <?php else: ?>
          <p class="text-sm text-muted-foreground">Séances .FIT complètes en push (FC, GPS, altitude…), sommeil, et synchronisation à la demande des 90 derniers jours.</p>
          <?php if (!$zs['configured'] && !$isAdm): ?><p class="text-xs text-muted-foreground">La connexion Zepp sera disponible dès que l’administrateur aura renseigné les clés de l’application.</p><?php endif; ?>
          <?php endif; ?>

          <div class="rounded-lg border divide-y">
            <div class="p-3">
              <p class="text-sm font-medium"><?= ico('download') ?> Recevoir (push)</p>
              <p class="text-xs text-muted-foreground">Dernière réception : <?= !empty($zs['webhook_last']['when']) ? date('d/m H:i', (int)$zs['webhook_last']['when']) : '— en attente du premier événement' ?><?php if (!empty($zs['webhook_last']['res']['activities']) || !empty($zs['webhook_last']['res']['wellness']) || !empty($zs['webhook_last']['res']['files'])): ?> · <?= (int)$zs['webhook_last']['res']['activities'] ?> séance(s), <?= (int)$zs['webhook_last']['res']['wellness'] ?> résumé(s) santé<?= !empty($zs['webhook_last']['res']['files']) ? ', ' . (int)$zs['webhook_last']['res']['files'] . ' FIT' : '' ?><?= !empty($zs['webhook_last']['res']['errors']) ? ' · ' . ico('alert') . ' ' . h(implode(' ; ', array_slice($zs['webhook_last']['res']['errors'], 0, 2))) : '' ?><?php endif ?></p>
              <?php if (!auth_enabled() || (($cu['role'] ?? '') === 'admin')): ?>
              <p class="mt-1 text-[11px] text-muted-foreground break-all">URL « Data Callback » à enregistrer dans le portail Zepp : <code class="rounded bg-muted px-1" id="zeppWebhookUri"><?= h(zepp_webhook_uri()) ?></code></p>
              <?php endif; ?>
            </div>
            <div class="p-3 flex items-center justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="text-sm font-medium"><?= ico('upload') ?> Tirer les données</p>
                <p class="text-xs text-muted-foreground">Séances + sommeil des 90 derniers jours</p>
                <p class="text-xs text-destructive whitespace-pre-line" id="zeppSyncMsg"></p>
              </div>
              <button type="button" class="btn shrink-0" data-size="sm" id="zeppSyncBtn" <?= $zs['connected'] ? '' : 'disabled' ?>>Synchroniser</button>
            </div>
            <?php if ($isAdm): ?>
            <div class="p-3 flex items-center justify-between gap-3 flex-wrap">
              <div class="min-w-0">
                <p class="text-sm font-medium"><?= ico('key') ?> Connexion Zepp</p>
                <p class="text-xs text-muted-foreground" id="zeppTestTxt"><?= $zs['connected'] ? 'compte lié' : 'non connecté' ?></p>
              </div>
              <button type="button" class="btn shrink-0" data-variant="outline" data-size="sm" id="zeppTestBtn" <?= $zs['connected'] ? '' : 'disabled' ?>>Vérifier</button>
            </div>
            <?php endif; ?>
          </div>

          <?php if ($isAdm): ?>
          <details class="rounded-lg border p-3">
            <summary class="cursor-pointer text-sm font-medium">Paramètres développeur &amp; statut technique</summary>
            <div class="mt-3 grid gap-4 sm:grid-cols-2" id="zeppKeys">
              <div class="field">
                <label class="text-xs font-medium">Client ID (portail Zepp Open Platform)</label>
                <input class="input text-sm" type="text" name="zepp_client_id" value="<?= h($zs['client_id']) ?>" autocomplete="off" placeholder="ex : 8f3c1a…">
              </div>
              <div class="field">
                <label class="text-xs font-medium">Client Secret</label>
                <input class="input text-sm" type="password" name="zepp_client_secret" value="" autocomplete="new-password" placeholder="<?= $zs['configured'] ? 'déjà enregistré — laisser vide pour conserver' : 'à renseigner' ?>">
                <p class="text-[11px] text-muted-foreground">Champ write-only : ne le remplis que pour définir/remplacer le secret. Puis « Enregistrer » en bas de page, et « Se connecter ».</p>
              </div>
            </div>
            <ul class="mt-3 space-y-1 text-xs text-muted-foreground">
              <li>Clés d'application Zepp : <?= $zs['configured'] ? '✓ configurées' : 'à renseigner ci-dessus' ?></li>
              <li>Liaison du compte : <?= $zs['connected'] ? '✓ connecté' : 'pas encore liée' ?></li>
              <li>URL de rappel OAuth à enregistrer chez Zepp : <code class="rounded bg-muted px-1"><?= h(zepp_redirect_uri()) ?></code> (OAuth 2.0, refresh token via <code>token=["access","refresh"]</code>)</li>
              <li>URL Data Callback (séances ping-pull + santé push) : <code class="rounded bg-muted px-1">zepp_webhook.php?token=…</code></li>
              <li>Limites connues : 90 j max par requête API (TRQ découpe en blocs de 30 j) · le pull /sports ne renvoie que les types « simples » (course, marche…) — le reste arrive par le webhook FIT · backfill historique : 30 j max/requête, 50 req/h par application · prérequis : compte développeur + vérification entreprise (<a class="underline decoration-dotted" href="https://devopen.zepp.com/docs/getting-started/partner-onboarding" target="_blank" rel="noopener">doc Zepp Open Platform</a>).</li>
            </ul>
          </details>
          <?php endif; ?>

          <?php if (!$zs['connected'] && $zs['configured']): ?>
          <div class="flex items-center gap-3 flex-wrap">
            <button type="button" class="btn" id="zeppConnectBtn">Se connecter</button>
            <a class="text-xs text-muted-foreground underline decoration-dotted" href="oauth_zepp.php" target="_blank" rel="noopener">ou ouvrir dans un nouvel onglet</a>
          </div>
          <?php endif; ?>
        </div>

        <?php /* Futures connexions — cartes indicatives, à activer au fil des intégrations */ ?>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-orange-500/15 text-sm font-black text-orange-500" aria-hidden="true">S</span>
              <div>
                <h3 class="text-sm font-semibold">Strava</h3>
                <p class="text-xs text-muted-foreground">Import des séances &amp; segments</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-red-500/15 text-sm font-black text-red-500" aria-hidden="true">Su</span>
              <div>
                <h3 class="text-sm font-semibold">Suunto</h3>
                <p class="text-xs text-muted-foreground">Montres &amp; Suunto App</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-rose-600/15 text-sm font-black text-rose-600" aria-hidden="true">P</span>
              <div>
                <h3 class="text-sm font-semibold">Polar</h3>
                <p class="text-xs text-muted-foreground">Montres &amp; Polar Flow</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-slate-500/15 text-sm font-black text-slate-600 dark:text-slate-300" aria-hidden="true">C</span>
              <div>
                <h3 class="text-sm font-semibold">Coros</h3>
                <p class="text-xs text-muted-foreground">Montres PACE, APEX, VERTIX…</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-amber-500/15 text-sm font-black text-amber-600 dark:text-amber-400" aria-hidden="true">Z</span>
              <div>
                <h3 class="text-sm font-semibold">Zwift</h3>
                <p class="text-xs text-muted-foreground">Séances indoor vélo &amp; course</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-emerald-500/15 text-sm font-black text-emerald-600 dark:text-emerald-400" aria-hidden="true">W</span>
              <div>
                <h3 class="text-sm font-semibold">Whoop</h3>
                <p class="text-xs text-muted-foreground">Récupération, sommeil &amp; strain</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-sky-500/15 text-sm font-black text-sky-600 dark:text-sky-400" aria-hidden="true">Wa</span>
              <div>
                <h3 class="text-sm font-semibold">Wahoo</h3>
                <p class="text-xs text-muted-foreground">ELEMNT, KICKR &amp; capteurs</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        <div class="card p-5 flex flex-col gap-3 border-dashed opacity-90">
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-3">
              <span class="flex size-9 items-center justify-center rounded-lg bg-neutral-500/15 text-sm font-black text-neutral-700 dark:text-neutral-300" aria-hidden="true"><?= ico('heart') ?></span>
              <div>
                <h3 class="text-sm font-semibold">Santé mobile</h3>
                <p class="text-xs text-muted-foreground">Apple Santé / Google Fit</p>
              </div>
            </div>
            <span class="badge" data-variant="outline">Bientôt</span>
          </div>
          <button type="button" class="btn mt-auto w-full" data-variant="outline" data-size="sm" disabled>Connecter</button>
        </div>
        </div><!-- /.grid connexions -->
        <script>
        (function () {
          function gmMsg(id, txt, err) {
            const el = document.getElementById(id);
            el.textContent = txt;
            el.className = 'text-xs whitespace-pre-line ' + (err ? 'text-destructive' : 'text-emerald-600 dark:text-emerald-400');
          }
          document.getElementById('garminBackfillBtn')?.addEventListener('click', async (ev) => {
            const b = ev.currentTarget;
            gmMsg('garminPullMsg', 'import depuis Garmin (30 j)…', false);
            b.disabled = true;
            try {
              const r = await call('garmin_backfill', {days: 30});
              const res = r.res || {};
              if (res.triggered) {
                gmMsg('garminPullMsg', '✓ Demande envoyée à Garmin (doc : backfill asynchrone) — les séances des 30 derniers jours vont arriver par push dans les prochaines minutes. Laisse cette page ouverte ou reviens plus tard.', false);
                setTimeout(() => location.reload(), 4000);
              } else {
                gmMsg('garminPullMsg', '✗ Garmin n\'a pas accepté la demande' + ((res.errors || []).length ? ' : ' + res.errors.join(' ; ') : ''), true);
              }
            } catch (e) { gmMsg('garminPullMsg', '✗ ' + e.message, true); }
            b.disabled = false;
          });
          document.getElementById('garminSimBtn')?.addEventListener('click', async (ev) => {
            const b = ev.currentTarget;
            gmMsg('garminPullMsg', 'simulation push (activité TEST)…', false);
            b.disabled = true;
            try {
              const r = await call('garmin_simulate', {});
              const res = r.res || {};
              const types = Object.entries(res.types || {}).map(([k, v]) => k + ' ×' + v).join(', ') || 'aucun';
              gmMsg('garminPullMsg', '✓ pipeline OK — ' + (res.activities || 0) + ' séance importée(s), ' + (res.skipped || 0) + ' déjà présente(s) (types : ' + types + ').\nLe traitement fonctionne : si les vrais push n\'arrivent toujours pas, le problème est côté portail Garmin (endpoints Enabled ? URLs correctes ?).', false);
              if ((res.activities || 0) > 0) setTimeout(() => location.reload(), 2500);
            } catch (e) { gmMsg('garminPullMsg', '✗ ' + e.message, true); }
            b.disabled = false;
          });
          const gmTest = document.getElementById('garminTestBtn');
          gmTest?.addEventListener('click', async () => {
            gmMsg('garminPermsTxt', 'vérification…', false);
            try {
              const r = await call('garmin_test', {});
              let txt = (r.permissions && r.permissions.length ? r.permissions.join(' · ') : 'aucune permission renvoyée') + (r.user_id ? ' — userId ' + r.user_id : '');
              if (r.probe && typeof r.probe === 'object') {
                txt += '\n\nSonde Training API :\n' + Object.keys(r.probe).map(k => k + ' → ' + r.probe[k]).join('\n');
              }
              if (!r.user_id && r.raw) {
                txt += '\n\nRéponse brute /user/permissions :\n' + JSON.stringify(r.raw);
              }
              gmMsg('garminPermsTxt', txt, false);
            } catch (e) { gmMsg('garminPermsTxt', '✗ ' + e.message, true); }
          });
          async function gmPush(days) {
            gmMsg('garminPushMsg', 'envoi vers Garmin Connect…', false);
            try {
              const r = await call('garmin_push', {days: days});
              const fails = (r.results || []).filter(x => !x.ok);
              let txt = r.pushed + ' séance(s) envoyée(s) vers Garmin Connect (' + r.window + ').';
              if (fails.length) txt += '\nÉchecs :\n' + fails.map(x => (x.name || 'séance') + ' — ' + (x.error || '?')).join('\n');
              gmMsg('garminPushMsg', txt, fails.length > 0);
            } catch (e) { gmMsg('garminPushMsg', '✗ ' + e.message, true); }
          }
          document.getElementById('garminPushBtn')?.addEventListener('click', () => gmPush(7));
          document.getElementById('garminPushAllBtn')?.addEventListener('click', () => gmPush(30));
          const gwu = document.getElementById('garminWebhookUri');
          gwu?.addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(gwu.textContent.trim()); gwu.title = '✓ copié'; } catch (e) {}
          });
          /* Connexion Garmin : pop-up classique (fenêtre Garmin + autorisation, fermeture auto).
             Si le navigateur bloque les pop-ups → repli en onglet classique. */
          document.getElementById('garminConnectBtn')?.addEventListener('click', () => {
            const w = window.open('oauth_garmin.php?popup=1', 'garminOauth', 'width=520,height=760,menubar=no,toolbar=no');
            if (!w) location.href = 'oauth_garmin.php';
          });
          /* Zepp / Amazfit : mêmes patterns — pop-up OAuth, vérif profil, pull manuel */
          document.getElementById('zeppConnectBtn')?.addEventListener('click', () => {
            const w = window.open('oauth_zepp.php?popup=1', 'zeppOauth', 'width=520,height=760,menubar=no,toolbar=no');
            if (!w) location.href = 'oauth_zepp.php';
          });
          document.getElementById('zeppTestBtn')?.addEventListener('click', async () => {
            const el = document.getElementById('zeppTestTxt');
            el.textContent = 'vérification…';
            try {
              const r = await call('zepp_test', {});
              el.textContent = '✓ ' + (r.name || 'compte Zepp') + (r.user_id ? ' — userId ' + r.user_id : '');
            } catch (e) { el.textContent = '✗ ' + e.message; }
          });
          document.getElementById('zeppSyncBtn')?.addEventListener('click', async () => {
            const el = document.getElementById('zeppSyncMsg');
            el.textContent = 'synchronisation Zepp… (séances + sommeil, quelques secondes)';
            try {
              const r = await call('zepp_sync', {days: 90});
              const res = r.res || {};
              let txt = res.activities + ' séance(s), ' + res.wellness + ' nuit(s)/résumé(s), ' + (res.skipped || 0) + ' déjà présent(s).';
              if ((res.errors || []).length) txt += '\nErreurs :\n' + res.errors.slice(0, 3).join('\n');
              el.textContent = txt;
            } catch (e) { el.textContent = '✗ ' + e.message; }
          });
          const zwu = document.getElementById('zeppWebhookUri');
          zwu?.addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(zwu.textContent.trim()); zwu.title = '✓ copié'; } catch (e) {}
          });
        })();
        </script>
        </div><!-- /#connexions -->

        <div class="sgroup-params space-y-6 max-w-3xl">
        <div id="entrainement" class="card p-6 space-y-4 scroll-mt-20">
          <header>
            <h3 class="text-base font-semibold">Profil athlète</h3>
            <p class="text-xs text-muted-foreground">Personnalise les diagnostics et les conseils du coach selon ton expérience et tes disciplines</p>
          </header>
          <div class="grid sm:grid-cols-2 gap-4">
            <div class="field">
              <label class="text-xs font-medium" for="profileLevel">Niveau</label>
              <select id="profileLevel" name="profile_level" class="select h-9 text-sm">
                <?php foreach (['debutant' => 'Débutant', 'intermediaire' => 'Intermédiaire', 'confirme' => 'Confirmé', 'elite' => 'Élite', 'pro' => 'Pro'] as $k => $l): ?>
                  <option value="<?= $k ?>"<?= cfg('profile_level', 'intermediaire') === $k ? ' selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label class="text-xs font-medium">Disciplines</label>
              <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                <?php $curSports = array_map('trim', explode(',', (string)cfg('profile_sports', 'road'))); ?>
                <?php foreach (['road' => 'Vélo route', 'mtb' => 'VTT', 'run' => 'Course à pied', 'tri' => 'Triathlon'] as $k => $l): ?>
                  <label class="flex items-center gap-1.5"><input type="checkbox" name="profile_sports[]" value="<?= $k ?>"<?= in_array($k, $curSports, true) ? ' checked' : '' ?>> <?= $l ?></label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
          <p class="text-[11px] text-muted-foreground">Utilisé par la carte « Ta forme du jour » et le diagnostic des sorties : seuils de charge et conseils adaptés à ton niveau (un 300 TSS sur une sortie ne veut pas dire la même chose pour un débutant et un pro). Les calculs physiologiques (CTL, ATL, TSB) restent inchangés.</p>
        </div>

        <div class="card p-6 space-y-4">
          <header>
            <h3 class="text-base font-semibold">Seuils physiologiques de performance</h3>
            <p class="text-xs text-muted-foreground">Utilisés pour le calcul du TSS différencié (Power TSS, hrTSS, rTSS) et les zones</p>
          </header>
          <div class="grid sm:grid-cols-2 gap-4">
            <div class="field">
              <label class="text-xs font-medium">FTP Vélo (Watts)</label>
              <input class="input text-sm" type="number" name="ftp" value="<?= $f('ftp', '250') ?>" required>
            </div>
            <div class="field">
              <label class="text-xs font-medium">Poids de l'athlète (kg)</label>
              <input class="input text-sm" type="number" step="0.1" name="weight" value="<?= $f('weight', '68.5') ?>">
            </div>
            <div class="field">
              <label class="text-xs font-medium">Masse grasse (%) </label>
              <input class="input text-sm" type="number" step="0.1" min="3" max="60" name="body_fat" value="<?= $f('body_fat', '') ?>" placeholder="ex : 15">
            </div>
            <div class="field">
              <label class="text-xs font-medium">Seuil Fréquence Cardiaque (LTHR, bpm)</label>
              <input class="input text-sm" type="number" name="lthr" value="<?= $f('lthr', '172') ?>">
            </div>
            <div class="field">
              <label class="text-xs font-medium">FC Maximale (bpm)</label>
              <input class="input text-sm" type="number" name="max_hr" value="<?= $f('max_hr', '194') ?>">
            </div>
            <div class="field">
              <label class="text-xs font-medium">FC au repos (bpm)</label>
              <input class="input text-sm" type="number" name="rest_hr" value="<?= $f('rest_hr', '48') ?>">
            </div>
            <div class="field">
              <label class="text-xs font-medium">HRV rMSSD Baseline (ms)</label>
              <input class="input text-sm" type="number" name="base_hrv" value="<?= $f('base_hrv', '65') ?>">
            </div>
            <div class="field sm:col-span-2">
              <label class="text-xs font-medium">Allure seuil course à pied (min:s /km)</label>
              <input class="input text-sm" type="text" name="run_thr_pace" placeholder="4:00" value="<?= $pt ? sprintf('%d:%02d', intdiv($pt, 60), $pt % 60) : '4:00' ?>">
            </div>
          </div>
        </div>

        <div class="flex items-center justify-between gap-4 flex-wrap">
          <button class="btn" type="submit">Enregistrer les paramètres</button>
          
          <div class="flex items-center gap-2 flex-wrap">
            <button class="btn" data-variant="outline" type="button" onclick="call('import_settings').then(()=>location.reload()).catch(e=>alert(e.message))">
              Importer depuis intervals.icu
            </button>
            <button class="btn" data-variant="outline" type="button" onclick="runSync(365, true)">
              Recalculer l’historique
            </button>
          </div>
        </div>
        </div><!-- /.sgroup-params (entraînement + seuils) -->
      </form>

        <div class="sgroup-params space-y-6 max-w-3xl">
        <?php if (auth_enabled()): ?>
        <?php $cuC = current_user(); $isCoach = coach_is_coach();
              $myCoaches = coach_coached_by((int)$me['id']);
              $pendingReq = coach_pending((int)$me['id']);
              $myInvite = coach_invite_get((int)$me['id']);
              $coachFlash = $_SESSION['coach_flash'] ?? null; if ($coachFlash !== null) unset($_SESSION['coach_flash']);
              $coachMsg = $_SESSION['coach_flash_msg'] ?? null; if ($coachMsg !== null) unset($_SESSION['coach_flash_msg']); ?>
        <div id="coach" class="card p-6 space-y-4 scroll-mt-20">
          <header>
            <h3 class="text-base font-semibold">Module coach</h3>
            <p class="text-xs text-muted-foreground">Partage entraîneur/athlète : c'est toi qui invites, qui acceptes et qui peux révoquer à tout moment</p>
          </header>

          <?php if ($coachMsg): ?>
            <div class="rounded-lg border px-3 py-2 text-sm <?= $coachMsg['ok'] ? 'text-emerald-600 dark:text-emerald-400' : 'text-destructive' ?>"><?= h((string)$coachMsg['msg']) ?></div>
          <?php endif; ?>

          <?php if ($isCoach): ?>
          <div class="rounded-lg border p-3 space-y-3">
            <div class="flex flex-wrap items-center gap-3">
              <span class="badge" data-variant="default">Coach</span>
              <p class="text-xs text-muted-foreground flex-1 min-w-56">Ton compte a le rôle coach : le tableau de bord de pilotage de tes athlètes arrivera dans la prochaine brique du module.</p>
              <?php if (($cuC['role'] ?? '') === 'admin'): ?>
                <span class="badge" data-variant="secondary" title="Ton compte est administrateur : il dispose du rôle coach de fait, non retirable ici.">admin = coach de fait</span>
              <?php else: ?>
                <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="role"><button class="btn" data-variant="outline" data-size="sm" type="submit">Ne plus être coach</button></form>
              <?php endif; ?>
            </div>
            <form method="post" action="?p=settings" class="flex flex-wrap items-end gap-2">
              <input type="hidden" name="coach_act" value="join">
              <div class="field"><label class="text-xs font-medium" for="coachJoinCode">Rejoindre un athlète : entre son code d’invitation</label>
                <input class="input h-9 w-40 font-mono uppercase tracking-widest text-sm" name="code" id="coachJoinCode" maxlength="6" placeholder="A7K3QZ" autocomplete="off" required></div>
              <button class="btn" data-size="sm" type="submit">Envoyer la demande</button>
            </form>
          </div>
          <?php else: ?>
          <div class="flex flex-wrap items-center gap-3">
            <p class="text-xs text-muted-foreground flex-1 min-w-56">Tu encordes des athlètes ? Passe ton compte en rôle coach pour pouvoir recevoir leurs données et suivre leur entraînement.</p>
            <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="role"><button class="btn" data-variant="outline" data-size="sm" type="submit">Devenir coach</button></form>
          </div>
          <?php endif; ?>

          <?php if ($pendingReq): ?>
          <div class="space-y-2">
            <p class="text-sm font-medium">Demandes d’accès à ton compte <span class="text-muted-foreground">(<?= count($pendingReq) ?>)</span></p>
            <?php foreach ($pendingReq as $pr): ?>
            <div class="flex flex-wrap items-center gap-2 rounded-lg border p-2.5">
              <div class="min-w-0 flex-1"><p class="text-sm font-medium truncate"><?= h((string)$pr['name']) ?></p>
                <p class="text-xs text-muted-foreground truncate"><?= h((string)$pr['email']) ?></p></div>
              <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="accept"><input type="hidden" name="link_id" value="<?= (int)$pr['id'] ?>"><button class="btn" data-size="sm" type="submit">Accepter</button></form>
              <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="reject"><input type="hidden" name="link_id" value="<?= (int)$pr['id'] ?>"><button class="btn" data-variant="ghost" data-size="sm" type="submit">Refuser</button></form>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

          <?php if ($myCoaches): ?>
          <div class="space-y-2">
            <p class="text-sm font-medium"><?= count($myCoaches) > 1 ? 'Tes coaches' : 'Ton coach' ?> <span class="text-muted-foreground">(<?= count($myCoaches) ?>)</span></p>
            <?php foreach ($myCoaches as $mc): ?>
            <div class="flex flex-wrap items-center gap-2 rounded-lg border p-2.5">
              <div class="min-w-0 flex-1"><p class="text-sm font-medium truncate"><?= h((string)$mc['name']) ?></p>
                <p class="text-xs text-muted-foreground truncate"><?= h((string)$mc['email']) ?> · accès total depuis <?= date('d/m/Y', (int)$mc['activated_at']) ?></p></div>
              <form method="post" action="?p=settings" onsubmit="return confirm('Révoquer l’accès de ce coach ? Une fois révoqué, il ne voit plus rien de tes données.')"><input type="hidden" name="coach_act" value="revoke"><input type="hidden" name="coach_id" value="<?= (int)$mc['coach_id'] ?>"><button class="btn" data-variant="destructive" data-size="sm" type="submit">Révoquer</button></form>
            </div>
            <?php endforeach; ?>
            <p class="text-[11px] text-muted-foreground">Un coach actif voit tout : séances, diagnostic, forme, récupération et planification. Tu peux le révoquer à tout instant — il ne conserve aucune copie.</p>
          </div>
          <?php endif; ?>

          <?php if ($myInvite): $hrs = max(1, (int)ceil(((int)$myInvite['expires_at'] - time()) / 3600));
                $codeShow = (string)($coachFlash['code'] ?? ($myInvite['code'] ?? '')); ?>
          <div class="rounded-lg border border-primary/40 bg-primary/5 px-3 py-3 space-y-2">
            <p class="text-sm font-medium">Ton code d’invitation — encore valable ≈ <?= $hrs ?> h, utilisable une seule fois :</p>
            <?php if ($codeShow !== ''): ?>
            <div class="flex flex-wrap items-center gap-3">
              <code class="font-mono text-2xl tracking-widest font-semibold"><?= h($codeShow) ?></code>
              <button type="button" class="btn" data-size="sm" id="coachCodeCopy"><?= t('Copier') ?></button>
            </div>
            <?php else: ?>
            <p class="text-xs text-muted-foreground">Ce code a été créé avant l’affichage permanent et ne peut plus être retrouvé : régénère-en un ci-dessous.</p>
            <?php endif; ?>
            <p class="text-xs text-muted-foreground">Communique-le à un seul coach : il l’entre de son côté, puis tu reçois une demande à accepter ci-dessous. Tu peux le réafficher ici tant qu’il est valable.</p>
          </div>
          <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="invite_cancel"><button class="btn" data-variant="ghost" data-size="sm" type="submit">Annuler le code</button></form>
          <?php else: ?>
          <div class="flex flex-wrap items-center gap-3">
            <p class="text-xs text-muted-foreground flex-1 min-w-56">Pour être suivi par un coach : génère un code et communique-le-lui (valable 24 h, usage unique).</p>
            <form method="post" action="?p=settings"><input type="hidden" name="coach_act" value="invite"><button class="btn" data-size="sm" type="submit">Générer un code d’invitation</button></form>
          </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
        </div><!-- /.sgroup-params (coach) -->

    </div>
    <?php ?>
    <script>
    document.getElementById('icuTestBtn')?.addEventListener('click', async () => {
      const msg = document.getElementById('icuTestMsg'), btn = document.getElementById('icuTestBtn');
      btn.disabled = true; msg.className = 'text-xs text-muted-foreground'; msg.textContent = 'Test en cours…';
      try {
        const j = await call('icu_test');
        msg.className = 'text-xs text-emerald-600 dark:text-emerald-400';
        msg.textContent = '✓ Connexion réussie : ' + j.name + (j.ssl_verify ? '' : ' (vérification SSL désactivée)');
      } catch (e) { msg.className = 'text-xs text-destructive'; msg.textContent = '✗ ' + e.message; }
      btn.disabled = false;
    });
    // Onglets Paramètres / Connexions
    (function () {
      const tabs = document.querySelectorAll('#settingsTabs [data-stab]');
      function stTab(name) {
        const cx = name === 'connexions';
        document.querySelectorAll('.sgroup-connex').forEach(el => el.classList.toggle('hidden', !cx));
        document.querySelectorAll('.sgroup-params').forEach(el => el.classList.toggle('hidden', cx));
        tabs.forEach(b => {
          const act = b.dataset.stab === name;
          b.classList.toggle('bg-primary', act);
          b.classList.toggle('text-primary-foreground', act);
        });
      }
      tabs.forEach(b => b.addEventListener('click', () => stTab(b.dataset.stab)));
      const h = location.hash;
      if (h.indexOf('#connexion') === 0 || new URLSearchParams(location.search).has('garmin')) {
        stTab('connexions');
        const tgt = (h !== '' ? document.querySelector(h) : null) || document.getElementById('connexions');
        setTimeout(() => { try { tgt.scrollIntoView({behavior: 'smooth'}); } catch (e) {} }, 60);
      } else {
        stTab('params');
      }
    })();
    </script>
    <?php foot(); exit;
}

/* ========================================================
   PAGE 404
   ======================================================== */
/* ========================================================
   PAGE NUTRITION — cibles issues du statement UCI 2026
   ======================================================== */
if ($p === 'nutrition') {
    head(t('Nutrition'), 'nutrition');
    $kg = nutrition_weight();
    $bfRaw = cfg('body_fat');
    $bf = ($bfRaw !== null && (float)$bfRaw > 0) ? (float)$bfRaw : null;
    $ffm = nutrition_ffm($kg, $bf);
    $review = nutrition_weekly_review($pdo, $kg);
    $nutTot = $pdo->query('SELECT COUNT(*) c, MAX(substr(date,1,10)) d FROM activities')->fetch();
    $nut7st = $pdo->prepare("SELECT COUNT(*) FROM activities WHERE substr(date,1,10) >= date('now','-6 days')");
    $nut7st->execute();
    $nut7 = (int)$nut7st->fetchColumn();
    $today = null;
    foreach ($review['days'] as $d) if ($d['date'] === date('Y-m-d')) $today = $d;

    $simDur = (int)($_GET['dur'] ?? 0);
    $simInt = (int)($_GET['inten'] ?? 75);
    $simHot = !empty($_GET['hot']);
    $simGut = !empty($_GET['gut']);
    $sim = $simDur > 0 ? nutrition_race_simulation(min(720, max(15, $simDur)), (float)min(130, max(40, $simInt)), $kg, $simHot, $simGut, (float)cfg('ftp', 250)) : null;
    ?>
    <div class="space-y-6 max-w-5xl">
      <div>
        <h1 class="text-2xl font-bold tracking-tight">Nutrition</h1>
        <p class="text-sm text-muted-foreground">Cibles glucidiques, hydratation et énergie calculées à partir de vos séances réalisées ·
          <a class="hover:underline" href="<?= h(NUTRITION_REF_DOI) ?>" target="_blank" rel="noopener">Source : statement UCI 2026 (Burke et al., IJSNEM 36(6):700-726)</a> — fourchettes de référence, pas un conseil diététique personnalisé.</p>
      </div>

      <?php if ($kg === null): ?>
        <div class="alert"><h3>Poids manquant</h3><p class="text-xs text-muted-foreground">Renseignez votre poids dans Wellness ou Paramètres pour activer les cibles personnalisées.</p></div>
      <?php endif; ?>

      <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <?php
        stat_card('Poids', $kg !== null ? n($kg, 1) . ' kg' : '–', 'dernière saisie (Wellness ou Paramètres)');
        stat_card('Masse maigre', $ffm !== null ? n($ffm, 1) . ' kg' : '–', $bf !== null ? n($bf, 0) . ' % de masse grasse' : 'renseignez la masse grasse (Paramètres)');
        stat_card('Dépense 7 jours', n($review['ea_risk']['week_kcal']) . ' kcal', 'kJ des sorties + estimation hors vélo');
        stat_card('Jours actifs (7 j)', (string)$review['ea_risk']['active_days'], 'séances ≥ 1 h');
        ?>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Cibles du jour (<?= date('d/m/Y') ?>)</h3>
          <p class="text-xs text-muted-foreground">Catégorie glucidique selon le volume réellement réalisé (Table 2 du statement) · protéines 1,6-2,1 g/kg/j réparties · lipides 20-35 % de l'énergie</p>
        </header>
        <section class="p-4">
          <?php if ($today === null): ?>
            <p class="text-sm text-muted-foreground">Aucune séance enregistrée aujourd'hui.</p>
          <?php else: $tb = $today['band']; ?>
            <div class="grid gap-4 sm:grid-cols-3">
              <div>
                <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Catégorie du jour</p>
                <p class="mt-1 text-sm font-semibold"><?= h($tb['label']) ?></p>
                <p class="text-xs text-muted-foreground">Table 2 du statement : <?= h($tb['raw']) ?></p>
              </div>
              <div>
                <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Glucides visés</p>
                <p class="mt-1 text-xl font-bold tabular-nums"><?= $today['cho_g'] !== null ? n($tb['range'][0], 1) . '-' . n($tb['range'][1], 1) . ' g/kg ≈ ' . $today['cho_g'] . ' g' : '–' ?></p>
                <p class="text-xs text-muted-foreground">poids <?= $kg !== null ? n($kg, 1) . ' kg' : 'manquant' ?></p>
              </div>
              <div>
                <p class="text-xs font-medium text-muted-foreground uppercase tracking-wider">Volume & dépense du jour</p>
                <p class="mt-1 text-xl font-bold tabular-nums"><?= fmt_dur((int)round($today['hours'] * 3600)) ?></p>
                <p class="text-xs text-muted-foreground tabular-nums">≈ <?= n($today['kcal']) ?> kcal dépensées</p>
              </div>
            </div>
          <?php endif; ?>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">7 derniers jours</h3>
          <p class="text-xs text-muted-foreground">Volume réel, catégorie glucidique associée et dépense estimée</p>
        </header>
        <section class="p-4 pt-0 overflow-x-auto table-container mt-4">
          <?php if (!$nutTot || (int)$nutTot['c'] === 0): ?>
            <p class="text-sm text-amber-600 dark:text-amber-400 mb-3">Aucune séance dans la base : lance une synchro (intervals.icu ou Garmin) pour alimenter ce bilan.</p>
          <?php elseif ($nut7 === 0): ?>
            <p class="text-sm text-amber-600 dark:text-amber-400 mb-3"><?= (int)$nutTot['c'] ?> séance(s) dans la base, dernière le <?= h((string)($nutTot['d'] ?? '–')) ?> — aucune sur les 7 derniers jours glissants.</p>
          <?php endif; ?>
          <table class="w-full text-sm">
            <thead><tr class="border-b text-left text-xs text-muted-foreground">
              <th class="py-2 px-3 font-medium">Date</th>
              <th class="py-2 px-3 font-medium">Volume</th>
              <th class="py-2 px-3 font-medium">Catégorie glucidique</th>
              <th class="py-2 px-3 font-medium text-right">Cible CHO (g/jour)</th>
              <th class="py-2 px-3 font-medium text-right">Dépense (kcal)</th>
            </tr></thead>
            <tbody>
            <?php foreach (array_reverse($review['days']) as $d): ?>
              <tr class="border-b last:border-0">
                <td class="py-2 px-3"><?= h(date('d/m', strtotime($d['date']))) ?><?= $d['date'] === date('Y-m-d') ? ' <span class="badge ml-1">aujourd\'hui</span>' : '' ?></td>
                <td class="py-2 px-3 tabular-nums"><?= $d['hours'] > 0 ? fmt_dur((int)round($d['hours'] * 3600)) : '–' ?></td>
                <td class="py-2 px-3"><?= h($d['band']['label']) ?> <span class="text-xs text-muted-foreground">(<?= h($d['band']['raw']) ?>)</span></td>
                <td class="py-2 px-3 text-right tabular-nums"><?= $d['cho_g'] !== null ? $d['cho_g'] : '–' ?></td>
                <td class="py-2 px-3 text-right tabular-nums"><?= n($d['kcal']) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Signaux à surveiller (apport énergétique)</h3>
          <p class="text-xs text-muted-foreground">Disponibilité énergétique cible ≈ 40-45 kcal/kg de masse maigre/jour — non calculable sans suivi alimentaire ; proxys ci-dessous</p>
        </header>
        <section class="p-4 space-y-2">
          <?php if (!$review['ea_risk']['reasons']): ?>
            <p class="text-sm text-emerald-600 dark:text-emerald-400">✓ Aucun signal d'alerte sur la période.</p>
          <?php else: foreach ($review['ea_risk']['reasons'] as $r): ?>
            <p class="text-sm flex gap-2"><span class="text-amber-500"><?= ico('alert') ?></span><span><?= h((string)$r) ?></span></p>
          <?php endforeach; endif; ?>
          <p class="text-[11px] text-muted-foreground">Le statement UCI recommande un suivi régulier (outil REDs CAT2) et un accompagnement par un médecin ou diététicien du sport en cas de signes d'apport insuffisant (fatigue persistante, cycles irréguliers, baisse de performance).</p>
        </section>
      </div>

      <div class="card">
        <header class="p-4 border-b">
          <h3 class="text-base font-semibold">Simulateur de ravitaillement</h3>
          <p class="text-xs text-muted-foreground">Plan horodaté pour une course ou une longue sortie (durée, intensité, température)</p>
        </header>
        <section class="p-4">
          <form method="get" class="flex flex-wrap items-end gap-3">
            <input type="hidden" name="p" value="nutrition">
            <div class="field">
              <label class="text-xs font-medium">Durée (min)</label>
              <input class="input text-sm w-28" type="number" name="dur" min="15" max="720" value="<?= (int)($simDur ?: 180) ?>" required>
            </div>
            <div class="field">
              <label class="text-xs font-medium">Intensité (% FTP)</label>
              <input class="input text-sm w-28" type="number" name="inten" min="40" max="130" value="<?= (int)($simInt ?: 75) ?>">
            </div>
            <label class="flex items-center gap-2 text-sm pb-2"><input type="checkbox" name="hot" <?= $simHot ? 'checked' : '' ?>> Chaleur</label>
            <label class="flex items-center gap-2 text-sm pb-2" title="Limite à 60 g/h la première saison d'entraînement digestif"><input type="checkbox" name="gut" <?= $simGut ? 'checked' : '' ?>> Montée digestive progressive</label>
            <button class="btn" type="submit">Simuler</button>
          </form>

          <?php if ($sim):
              $sob = $sim['onbike']; ?>
            <div class="mt-5 space-y-4">
              <div class="grid gap-3 sm:grid-cols-4">
                <div><p class="text-xs text-muted-foreground uppercase tracking-wider">Glucides</p><p class="text-lg font-bold tabular-nums"><?= $sob['target'] > 0 ? n($sob['target']) . ' g/h' : h($sob['mode']) ?></p></div>
                <div><p class="text-xs text-muted-foreground uppercase tracking-wider">Boisson</p><p class="text-lg font-bold tabular-nums"><?= $sim['hydration']['ml_h'] > 0 ? n($sim['hydration']['ml_h']) . ' ml/h' : '–' ?></p></div>
                <div><p class="text-xs text-muted-foreground uppercase tracking-wider">Repas pré (J-2h30)</p><p class="text-lg font-bold tabular-nums"><?= $sim['prep']['g'] !== null ? $sim['prep']['g'] . ' g CHO' : '–' ?></p></div>
                <div><p class="text-xs text-muted-foreground uppercase tracking-wider">Totaux</p><p class="text-lg font-bold tabular-nums"><?= $sim['totals']['cho_g'] ?> g CHO · <?= n($sim['totals']['fluid_ml']) ?> ml</p><p class="text-xs text-muted-foreground tabular-nums">effort ≈ <?= n($sim['totals']['effort_kcal']) ?> kcal · CHO ≈ <?= n($sim['totals']['kcal_cho']) ?> kcal</p></div>
              </div>
              <div class="table-container">
                <table class="w-full text-sm">
                  <thead><tr class="border-b text-left text-xs text-muted-foreground">
                    <th class="py-2 px-3 font-medium">Horaire</th>
                    <th class="py-2 px-3 font-medium">Action</th>
                    <th class="py-2 px-3 font-medium text-right">CHO (g)</th>
                    <th class="py-2 px-3 font-medium text-right">Boisson (ml)</th>
                    <th class="py-2 px-3 font-medium">Note</th>
                  </tr></thead>
                  <tbody>
                  <?php foreach ($sim['steps'] as $s): ?>
                    <tr class="border-b last:border-0">
                      <td class="py-2 px-3 tabular-nums whitespace-nowrap"><?= h($s['t']) ?></td>
                      <td class="py-2 px-3"><?= h($s['label']) ?></td>
                      <td class="py-2 px-3 text-right tabular-nums"><?= (int)$s['cho_g'] ?></td>
                      <td class="py-2 px-3 text-right tabular-nums"><?= (int)$s['fluid_ml'] ?></td>
                      <td class="py-2 px-3 text-xs text-muted-foreground"><?= h((string)$s['note']) ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <p class="text-xs text-muted-foreground"><?= h($sob['note']) ?> · <?= h($sim['discipline_note']) ?></p>
            </div>
          <?php endif; ?>
        </section>
        <footer class="px-4 pb-3 text-[11px] text-muted-foreground">Le rincage buccal (5-10 s de contact en bouche) est indiqué pour les courses de 40-75 min ; au-dessus de 60 g/h, utilisez des mélanges glucose+fructose et entraînez votre tolérance digestive à l'entraînement.</footer>
      </div>
    </div>
    <?php foot(); exit;
}

http_response_code(404);
head(t('Page introuvable'), '');
echo '<div class="card p-8 text-center max-w-md mx-auto my-12">';
echo '<h2 class="text-xl font-bold">Page introuvable</h2>';
echo '<p class="text-sm text-muted-foreground mt-2 mb-4">La page demandée n’existe pas.</p>';
echo '<a href="?p=dashboard" class="btn">Retour au tableau de bord</a>';
echo '</div>';
foot();