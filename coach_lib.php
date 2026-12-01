<?php
/**
 * TRQ – module coach (bibliothèque).
 *
 * Partage entraîneur/athlète sans copie de données :
 * - l'ATHLÈTE invite : il génère un code à usage unique (24 h) dans ses
 *   Paramètres, le coach le saisit de son côté, l'athlète accepte ou refuse ;
 * - le coach actif peut consulter (lecture seule) les bases de ses athlètes,
 *   planifier des séances dans leur calendrier et commenter leurs séances ;
 * - l'athlète révoque à tout instant : le coach ne conserve alors aucune copie.
 *
 * Stockage :
 * - data/auth.sqlite : coach_links (statut pending/active), coach_invites
 *   (codes d'invitation), coach_snapshots (CTL/ATL/TSB recalculés) — tables
 *   créées à la volée par coach_db_init(), appelée par chaque fonction ;
 * - base de l'ATHLÈTE (data/users/u{id}.sqlite) : commentaires coach
 *   (table coach_comments, créée si besoin) et séances planifiées
 *   (planned_workouts, colonne coach_id ajoutée si besoin) ;
 * - notifications in-app : dans la base du DESTINATAIRE (l'athlète reçoit
 *   les séances planifiées/commentaires, le coach les acceptations).
 *
 * Aucune fonction ne fatale : les absences de base (athlète jamais
 * synchronisé) renvoient null / [] et les erreurs SQL sont avalées ou
 * lancées comme RuntimeException pour être affichées par les vues.
 */

require_once __DIR__ . '/auth_lib.php';

/* ---------- porte d'entrée / rôles ---------- */

/** Module actif dès que l'authentification multi-comptes l'est. */
function coach_enabled(): bool {
    return auth_enabled();
}

/** Rôle courant : coach (ou admin, coach de fait). */
function coach_is_coach(): bool {
    if (!coach_enabled()) return false;
    $u = current_user();
    return $u !== null && in_array((string)($u['role'] ?? 'user'), ['coach', 'admin'], true);
}

/** Bascule du rôle user <-> coach du compte $uid ; un admin n'est jamais rétrogradé. */
function coach_role_toggle(int $uid): string {
    coach_db_init();
    $st = auth_db()->prepare('SELECT role FROM users WHERE id = ?');
    $st->execute([$uid]);
    $role = (string)($st->fetchColumn() ?: 'user');
    if ($role === 'admin') return 'admin';           // coach de fait : non retirable
    $new = $role === 'coach' ? 'user' : 'coach';
    auth_db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$new, $uid]);
    return $new;
}

/* ---------- schéma auth (lazy) ---------- */

function coach_db_init(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    auth_db()->exec("
        CREATE TABLE IF NOT EXISTS coach_links(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            coach_id INTEGER NOT NULL,
            athlete_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            requested_at INTEGER,
            activated_at INTEGER,
            UNIQUE(coach_id, athlete_id));
        CREATE INDEX IF NOT EXISTS idx_cl_athlete ON coach_links(athlete_id, status);
        CREATE INDEX IF NOT EXISTS idx_cl_coach ON coach_links(coach_id, status);
        CREATE TABLE IF NOT EXISTS coach_invites(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            athlete_id INTEGER NOT NULL,
            code TEXT NOT NULL UNIQUE,
            created_at INTEGER,
            expires_at INTEGER);
        CREATE TABLE IF NOT EXISTS coach_snapshots(
            athlete_id INTEGER PRIMARY KEY,
            ctl REAL, atl REAL, tsb REAL,
            tss_7j REAL, tss_28j REAL,
            last_activity TEXT, last_sync TEXT,
            alert_level INTEGER DEFAULT 0,
            computed_at INTEGER);");
}

/* ---------- codes d'invitation (côté athlète) ---------- */

/** Génère le code d'invitation de l'athlète (un seul actif, 24 h, usage unique). */
function coach_invite_create(int $athleteUid): array {
    coach_db_init();
    auth_db()->prepare('DELETE FROM coach_invites WHERE athlete_id = ?')->execute([$athleteUid]);
    /* alphabet sans O/0/I/1 pour éviter les confusions à la dictée */
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($try = 0; $try < 5; $try++) {
        $code = '';
        for ($i = 0; $i < 6; $i++) $code .= $alpha[random_int(0, strlen($alpha) - 1)];
        try {
            auth_db()->prepare('INSERT INTO coach_invites(athlete_id, code, created_at, expires_at) VALUES (?,?,?,?)')
                ->execute([$athleteUid, $code, time(), time() + 86400]);
            return ['ok' => true, 'code' => $code];
        } catch (Throwable $e) { /* collision d'unicité : on retire */ }
    }
    throw new RuntimeException('Impossible de générer un code unique, réessaie.');
}

/** Code d'invitation actif de l'athlète (null si aucun ou expiré). */
function coach_invite_get(int $athleteUid): ?array {
    coach_db_init();
    $st = auth_db()->prepare('SELECT code, expires_at FROM coach_invites WHERE athlete_id = ? AND expires_at > ? ORDER BY id DESC LIMIT 1');
    $st->execute([$athleteUid, time()]);
    $r = $st->fetch();
    return $r ?: null;
}

function coach_invite_revoke(int $athleteUid): void {
    coach_db_init();
    auth_db()->prepare('DELETE FROM coach_invites WHERE athlete_id = ?')->execute([$athleteUid]);
}

/* ---------- liens coach <-> athlète ---------- */

/** Le coach demande l'accès via le code de l'athlète → lien 'pending' à accepter. */
function coach_request_via_code(int $coachUid, string $code): array {
    coach_db_init();
    $code = strtoupper(trim($code));
    if ($code === '') return ['ok' => false, 'msg' => 'Entre le code d’invitation communiqué par ton athlète.'];
    $st = auth_db()->prepare('SELECT athlete_id, expires_at FROM coach_invites WHERE code = ?');
    $st->execute([$code]);
    $inv = $st->fetch();
    if (!$inv) return ['ok' => false, 'msg' => 'Code inconnu : vérifie-le auprès de ton athlète.'];
    if ((int)$inv['expires_at'] < time()) return ['ok' => false, 'msg' => 'Ce code a expiré : demande-en un nouveau à ton athlète.'];
    $aid = (int)$inv['athlete_id'];
    if ($aid === $coachUid) return ['ok' => false, 'msg' => 'Tu ne peux pas te suivre toi-même.'];
    $au = auth_db()->prepare('SELECT name, email FROM users WHERE id = ? AND active = 1');
    $au->execute([$aid]);
    $ath = $au->fetch();
    if (!$ath) return ['ok' => false, 'msg' => 'Ce compte athlète n’est plus disponible.'];
    $who = trim((string)$ath['name']) !== '' ? (string)$ath['name'] : (string)$ath['email'];
    $ex = auth_db()->prepare('SELECT status FROM coach_links WHERE coach_id = ? AND athlete_id = ?');
    $ex->execute([$coachUid, $aid]);
    $cur = $ex->fetchColumn();
    if ($cur === 'active') return ['ok' => false, 'msg' => 'Tu suis déjà cet athlète.'];
    if ($cur === 'pending') return ['ok' => false, 'msg' => 'Une demande est déjà en attente de la réponse de ' . $who . '.'];
    auth_db()->prepare("INSERT INTO coach_links(coach_id, athlete_id, status, requested_at) VALUES (?,?, 'pending', ?)
                        ON CONFLICT(coach_id, athlete_id) DO UPDATE SET status = 'pending', requested_at = excluded.requested_at")
        ->execute([$coachUid, $aid, time()]);
    return ['ok' => true, 'msg' => 'Demande envoyée : ' . $who . ' doit maintenant l’accepter dans ses Paramètres.'];
}

/** L'athlète accepte la demande du coach (accès total à partir de maintenant). */
function coach_accept(int $athleteUid, int $linkId): void {
    coach_db_init();
    $st = auth_db()->prepare("SELECT coach_id FROM coach_links WHERE id = ? AND athlete_id = ? AND status = 'pending'");
    $st->execute([$linkId, $athleteUid]);
    $coachId = (int)($st->fetchColumn() ?: 0);
    if ($coachId <= 0) return;
    auth_db()->prepare("UPDATE coach_links SET status = 'active', activated_at = ? WHERE id = ?")->execute([time(), $linkId]);
    auth_db()->prepare('DELETE FROM coach_invites WHERE athlete_id = ?')->execute([$athleteUid]);   // usage unique
    /* notification chez le coach (best effort : sa base peut ne pas exister encore) */
    try {
        $cu = auth_db()->prepare('SELECT name, email FROM users WHERE id = ?');
        $cu->execute([$athleteUid]);
        $au = $cu->fetch() ?: [];
        $who = trim((string)($au['name'] ?? '')) !== '' ? (string)$au['name'] : (string)($au['email'] ?? 'Un athlète');
        coach_notify($coachId, 'coach_link', 'link:' . $linkId, 'Nouvel athlète suivi',
            $who . ' a accepté ta demande d’accès.', '?p=coach');
    } catch (Throwable $e) {}
}

/** L'athlète refuse la demande du coach (le lien disparaît, il peut redemander plus tard). */
function coach_reject(int $athleteUid, int $linkId): void {
    coach_db_init();
    auth_db()->prepare("DELETE FROM coach_links WHERE id = ? AND athlete_id = ? AND status = 'pending'")
        ->execute([$linkId, $athleteUid]);
}

/** L'athlète révoque un coach (tous statuts) : plus aucun accès. */
function coach_revoke(int $athleteUid, int $coachId): void {
    coach_db_init();
    auth_db()->prepare('DELETE FROM coach_links WHERE coach_id = ? AND athlete_id = ?')
        ->execute([$coachId, $athleteUid]);
}

/** Accès actif du coach sur cet athlète ? */
function coach_is_active(int $coachId, int $athleteId): bool {
    if (!coach_enabled() || $coachId <= 0 || $athleteId <= 0) return false;
    coach_db_init();
    $st = auth_db()->prepare("SELECT 1 FROM coach_links WHERE coach_id = ? AND athlete_id = ? AND status = 'active' LIMIT 1");
    $st->execute([$coachId, $athleteId]);
    return (bool)$st->fetchColumn();
}

/** Coaches actifs d'un athlète : coach_id, name, email, activated_at (unix). */
function coach_coached_by(int $athleteUid): array {
    coach_db_init();
    try {
        $st = auth_db()->prepare("SELECT l.coach_id, u.name, u.email, l.activated_at
            FROM coach_links l JOIN users u ON u.id = l.coach_id
            WHERE l.athlete_id = ? AND l.status = 'active' AND u.active = 1
            ORDER BY l.activated_at");
        $st->execute([$athleteUid]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Demandes d'accès en attente de la réponse de l'athlète : id, name, email. */
function coach_pending(int $athleteUid): array {
    coach_db_init();
    try {
        $st = auth_db()->prepare("SELECT l.id, u.name, u.email
            FROM coach_links l JOIN users u ON u.id = l.coach_id
            WHERE l.athlete_id = ? AND l.status = 'pending' AND u.active = 1
            ORDER BY l.requested_at");
        $st->execute([$athleteUid]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* ---------- roster et snapshots (côté coach) ---------- */

/** Liste des athlètes suivis + dernier snapshot : athlete_id, name, email, ctl, atl, tsb, tss_7j, tss_28j, last_activity, last_sync, alert_level, computed_at. */
function coach_roster(int $coachUid): array {
    coach_db_init();
    try {
        $st = auth_db()->prepare("SELECT l.athlete_id, u.name, u.email,
                s.ctl, s.atl, s.tsb, s.tss_7j, s.tss_28j, s.last_activity, s.last_sync, s.alert_level, s.computed_at
            FROM coach_links l
            JOIN users u ON u.id = l.athlete_id
            LEFT JOIN coach_snapshots s ON s.athlete_id = l.athlete_id
            WHERE l.coach_id = ? AND l.status = 'active' AND u.active = 1
            ORDER BY u.name COLLATE NOCASE");
        $st->execute([$coachUid]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/**
 * Recalcule le snapshot du jour de l'athlète (CTL/ATL/TSB, charges 7/28 j,
 * dernières activités/sync, niveau d'alerte) et l'UPSERT dans coach_snapshots.
 * Algorithme strictement identique à pmc() / à la fiche athlète :
 * boucle quotidienne $ctl += ($t-$ctl)/42 ; $atl += ($t-$atl)/7 ; $tsb = $ctl-$atl.
 * Alertes : 3 = inactif (aucune séance depuis 14 j), 2 = TSB < -30,
 * 1 = TSB < -10, 0 = sain (l'inactivité prime : pas de surmenage sans entraînement).
 */
function coach_snapshot_refresh(int $athleteId): void {
    coach_db_init();
    $apd = coach_open_db($athleteId);
    $ctl = $atl = $tsb = $t7 = $t28 = null;
    $lastAct = $lastSync = null;
    $alert = 3;
    if ($apd) {
        try {
            $byDate = [];
            foreach ($apd->query('SELECT substr(date,1,10) d, SUM(COALESCE(tss,0)) t FROM activities GROUP BY d ORDER BY d')->fetchAll() as $q) {
                $byDate[$q['d']] = (float)$q['t'];
            }
            if ($byDate) {
                $c = $a = 0.0;
                $d = new DateTime(array_key_first($byDate));
                for ($end = new DateTime('today'); $d <= $end; $d->modify('+1 day')) {
                    $t = $byDate[$d->format('Y-m-d')] ?? 0.0;
                    $c += ($t - $c) / 42;
                    $a += ($t - $a) / 7;
                }
                $ctl = round($c, 1);
                $atl = round($a, 1);
                $tsb = round($c - $a, 1);
            }
            $t7 = (float)$apd->query("SELECT COALESCE(SUM(COALESCE(tss,0)),0) FROM activities WHERE substr(date,1,10) >= date('now','-6 days')")->fetchColumn();
            $t28 = (float)$apd->query("SELECT COALESCE(SUM(COALESCE(tss,0)),0) FROM activities WHERE substr(date,1,10) >= date('now','-27 days')")->fetchColumn();
            $lastAct = (string)($apd->query('SELECT MAX(substr(date,1,10)) FROM activities')->fetchColumn() ?: '');
            $wMax = (string)($apd->query('SELECT MAX(substr(date,1,10)) FROM wellness')->fetchColumn() ?: '');
            $lastSync = max($lastAct, $wMax) ?: null;
        } catch (Throwable $e) {}
    }
    if ($lastAct !== '' && $lastAct !== null && strtotime($lastAct) !== false && strtotime($lastAct) >= strtotime('-14 days')) {
        $alert = ($tsb !== null && $tsb < -30) ? 2 : (($tsb !== null && $tsb < -10) ? 1 : 0);
    }
    auth_db()->prepare('INSERT INTO coach_snapshots(athlete_id, ctl, atl, tsb, tss_7j, tss_28j, last_activity, last_sync, alert_level, computed_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?)
                        ON CONFLICT(athlete_id) DO UPDATE SET
                            ctl = excluded.ctl, atl = excluded.atl, tsb = excluded.tsb,
                            tss_7j = excluded.tss_7j, tss_28j = excluded.tss_28j,
                            last_activity = excluded.last_activity, last_sync = excluded.last_sync,
                            alert_level = excluded.alert_level, computed_at = excluded.computed_at')
        ->execute([$athleteId, $ctl, $atl, $tsb, $t7, $t28, $lastAct ?: null, $lastSync, $alert, time()]);
}

/* ---------- accès aux bases athlètes ---------- */

/** PDO de la base d'un utilisateur existant (null si absente) — usage interne. */
function coach_athlete_pdo(int $uid, bool $create = false): ?PDO {
    static $cache = [];
    $path = user_db_path($uid);
    $key = $path . ($create ? '#w' : '#r');
    if (array_key_exists($key, $cache)) return $cache[$key];
    if (!is_file($path) && !$create) return $cache[$key] = null;
    try {
        if (!is_file($path)) @mkdir(dirname($path), 0775, true);
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        /* commentaires coach + notifications in-app (idempotent, base existante ou neuve) */
        $pdo->exec("CREATE TABLE IF NOT EXISTS coach_comments(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            activity_id TEXT,
            coach_id INTEGER,
            coach_name TEXT,
            body TEXT,
            ts INTEGER)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS notifications(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ts INTEGER, type TEXT, ref TEXT, level TEXT DEFAULT 'info',
            title TEXT, body TEXT, link TEXT, read_at INTEGER)");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_notif_ref ON notifications(type, ref)');
        return $cache[$key] = $pdo;
    } catch (Throwable $e) {
        return $cache[$key] = null;
    }
}

/**
 * Base de l'athlète en lecture (les vues coach) — NULL si le fichier n'existe
 * pas encore (athlète jamais synchronisé) : jamais de création accidentelle.
 */
function coach_open_db(int $athleteId): ?PDO {
    return coach_athlete_pdo($athleteId, false);
}

/* ---------- planification (le coach écrit dans le calendrier de l'athlète) ---------- */

/** Ajoute les colonnes étendues si la table planned_workouts est ancienne (idempotent). */
function coach_ensure_plan_cols(PDO $apd): void {
    $cols = array_column($apd->query('PRAGMA table_info(planned_workouts)')->fetchAll(), 'name');
    foreach (['coach_id' => 'INTEGER'] as $c => $t) {
        if (!in_array($c, $cols, true)) {
            try { $apd->exec("ALTER TABLE planned_workouts ADD COLUMN $c $t"); } catch (Throwable $e) {}
        }
    }
}

/**
 * Insère une séance planifiée dans la base de l'ATHLÈTE (calendrier) + notification.
 * $structure/$profile : JSON de la bibliothèque du coach (cibles en % → portables).
 * $mode : 'power' | 'hr' → tss_type 'power' | 'hrtss' (même convention que workout_plan()).
 */
function coach_plan_add(int $coachId, int $athleteId, string $date, string $sport, string $title,
                        int $durationSec, float $distM, ?float $tss, string $notes,
                        ?string $structure, ?string $profile, ?int $woId, string $mode = 'power'): bool {
    if (!coach_is_active($coachId, $athleteId)) return false;
    $date = substr(trim($date), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return false;
    /* la base de l'athlète peut ne pas exister (jamais synchronisé) : on la crée
       avec le minimum vital — le bootstrap complet de lib.php la complètera */
    $apd = coach_athlete_pdo($athleteId, true);
    if (!$apd) return false;
    $cols = array_column($apd->query("SELECT name FROM sqlite_master WHERE type='table' AND name='planned_workouts'")->fetchAll(), 'name');
    if (!$cols) {
        $apd->exec("CREATE TABLE IF NOT EXISTS planned_workouts(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            date TEXT, sport TEXT, title TEXT, duration INTEGER, distance REAL,
            tss REAL, tss_type TEXT DEFAULT 'power', notes TEXT, completed INTEGER DEFAULT 0,
            structure TEXT, profile TEXT, workout_id INTEGER, icu_event_id TEXT,
            icu_text TEXT, activity_id TEXT, cmp_key TEXT, cmp_json TEXT)");
    }
    coach_ensure_plan_cols($apd);
    $st = $apd->prepare('INSERT INTO planned_workouts(date, sport, title, duration, distance, tss, tss_type, notes, structure, profile, workout_id, coach_id)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([
        $date,
        in_array($sport, ['ride', 'run'], true) ? $sport : 'ride',
        mb_substr(trim($title) ?: 'Séance planifiée', 0, 120),
        max(0, $durationSec), max(0.0, $distM), $tss,
        $mode === 'hr' ? 'hrtss' : 'power',
        mb_substr($notes, 0, 8000),
        $structure !== null && $structure !== '' ? $structure : null,
        $profile !== null && $profile !== '' ? $profile : null,
        $woId ?: null, $coachId,
    ]);
    $planId = (int)$apd->lastInsertId();
    try {
        $apd->prepare('INSERT INTO notifications(ts, type, ref, level, title, body, link, read_at) VALUES (?,?,?,?,?,?,?,NULL)
                       ON CONFLICT(type, ref) DO UPDATE SET
                           ts = excluded.ts, level = excluded.level, title = excluded.title,
                           body = excluded.body, link = excluded.link, read_at = NULL')
            ->execute([time(), 'coach_plan', 'plan:' . $planId, 'info', 'Nouvelle séance planifiée par ton coach',
                       trim($title) . ' · ' . date('d/m', strtotime($date)), '?p=calendar']);
    } catch (Throwable $e) {}
    return true;
}

/** Retire une séance planifiée du calendrier de l'athlète (les siennes uniquement). */
function coach_plan_del(int $coachId, int $athleteId, int $planId): void {
    if (!coach_is_active($coachId, $athleteId) || $planId <= 0) return;
    $apd = coach_open_db($athleteId);
    if (!$apd) return;
    try { coach_ensure_plan_cols($apd); } catch (Throwable $e) {}
    $st = $apd->prepare('SELECT workout_id FROM planned_workouts WHERE id = ? AND coach_id = ?');
    $st->execute([$planId, $coachId]);
    $woId = $st->fetchColumn();
    if ($woId === false) {
        /* séance antérieure à la colonne coach_id : identifiable uniquement
           si elle vient de la bibliothèque du coach (workout_id connu de lui) */
        $st = $apd->prepare('SELECT workout_id FROM planned_workouts WHERE id = ? AND coach_id IS NULL AND workout_id IS NOT NULL');
        $st->execute([$planId]);
        $woId = $st->fetchColumn();
        if ($woId !== false) {
            $own = db()->prepare('SELECT 1 FROM workouts WHERE id = ? LIMIT 1');
            $own->execute([(int)$woId]);
            if (!$own->fetchColumn()) $woId = false;
        }
    }
    if ($woId !== false) $apd->prepare('DELETE FROM planned_workouts WHERE id = ?')->execute([$planId]);
}

/** Séances planifiées à venir d'un athlète : id, date, title, sport, duration, distance, tss, notes, structure. */
function coach_plan_list(int $athleteId): array {
    $apd = coach_open_db($athleteId);
    if (!$apd) return [];
    try {
        return $apd->query("SELECT id, date, title, sport, duration, distance, tss, notes, structure
            FROM planned_workouts
            WHERE (completed IS NULL OR completed = 0) AND substr(date,1,10) >= date('now')
            ORDER BY date LIMIT 60")->fetchAll();
    } catch (Throwable $e) { return []; }
}

/**
 * Rend le texte lisible d'une structure de séance (JSON du builder, même
 * format que workouts.structure) : blocs {kind, dur, lo, hi, ramp?} et
 * répétitions {reps, steps:[…]} — cibles en % FTP ou % LTHR selon $mode.
 */
function coach_plan_text(string $structure, string $mode = 'power'): string {
    $blocks = json_decode($structure, true);
    if (!is_array($blocks) || !$blocks) return '';
    $unit = $mode === 'hr' ? '% LTHR' : '% FTP';
    $kind = ['warmup' => 'Échauffement', 'work' => 'Effort', 'rest' => 'Récupération',
             'cooldown' => 'Retour au calme', 'steady' => 'Palier'];
    $walk = null;
    $walk = function (array $list, int $depth) use (&$walk, $unit, $kind): array {
        $lines = [];
        $ind = str_repeat('  ', $depth);
        foreach ($list as $b) {
            $b = (array)$b;
            if (isset($b['steps']) && is_array($b['steps'])) {
                $reps = max(1, (int)($b['reps'] ?? 1));
                $lines[] = $ind . $reps . ' × (';
                foreach ($walk(array_map(fn($s) => (array)$s, $b['steps']), $depth + 1) as $l) $lines[] = $l;
                $lines[] = $ind . ')';
                continue;
            }
            $dur = max(0, (int)($b['dur'] ?? 0));
            $lo = (float)($b['lo'] ?? 100);
            $hi = (float)($b['hi'] ?? $lo);
            $label = $kind[(string)($b['kind'] ?? 'work')] ?? (string)($b['kind'] ?? 'work');
            $rng = abs($hi - $lo) < 0.5
                ? round($lo) . ' '
                : round(min($lo, $hi)) . '–' . round(max($lo, $hi)) . ' ';
            $lines[] = $ind . $label . ' — ' . fmt_dur($dur) . ' @ ' . $rng . $unit;
        }
        return $lines;
    };
    return implode("\n", $walk($blocks, 0));
}

/* ---------- bibliothèque du coach (sa propre base) ---------- */

/** Séances structurées du coach (structures en % → réutilisables sur tout le roster). */
function coach_library(int $coachUid): array {
    try {
        return db()->query("SELECT id, name, sport, mode, unit, duration, tss, structure, profile
            FROM workouts
            WHERE structure IS NOT NULL AND trim(structure) NOT IN ('', '[]', 'null')
            ORDER BY updated_at DESC LIMIT 200")->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* ---------- commentaires coach sur les séances (base de l'ATHLÈTE) ---------- */

function coach_comment_add(int $coachId, int $athleteId, string $activityId, string $body): void {
    $body = trim($body);
    if ($body === '') throw new RuntimeException('Commentaire vide.');
    if (!coach_is_active($coachId, $athleteId)) throw new RuntimeException('Accès à cet athlète non autorisé.');
    $apd = coach_open_db($athleteId);
    if (!$apd) throw new RuntimeException('La base de l’athlète n’existe pas encore (aucune synchronisation).');
    $u = current_user() ?: [];
    $name = trim((string)($u['name'] ?? '')) !== '' ? (string)$u['name'] : (string)($u['email'] ?? 'Coach');
    $apd->prepare('INSERT INTO coach_comments(activity_id, coach_id, coach_name, body, ts) VALUES (?,?,?,?,?)')
        ->execute([mb_substr($activityId, 0, 64), $coachId, mb_substr($name, 0, 80), mb_substr($body, 0, 4000), time()]);
    $cid = (int)$apd->lastInsertId();
    try {
        $apd->prepare('INSERT INTO notifications(ts, type, ref, level, title, body, link, read_at) VALUES (?,?,?,?,?,?,?,NULL)')
            ->execute([time(), 'coach_comment', 'cmt:' . $cid, 'info', 'Commentaire de ton coach',
                       mb_substr($body, 0, 120), $activityId !== '' ? '?p=activity&id=' . urlencode($activityId) : '?p=dashboard']);
    } catch (Throwable $e) {}
}

/** Commentaires d'un athlète (tous, ou ceux d'une séance) : coach_name, coach_id, activity_id, body, ts. */
function coach_comment_list(int $athleteId, ?string $activityId = null): array {
    $apd = coach_open_db($athleteId);
    if (!$apd) return [];
    try {
        if ($activityId !== null && $activityId !== '') {
            $st = $apd->prepare('SELECT coach_name, coach_id, activity_id, body, ts FROM coach_comments WHERE activity_id = ? ORDER BY ts DESC');
            $st->execute([$activityId]);
        } else {
            $st = $apd->query('SELECT coach_name, coach_id, activity_id, body, ts FROM coach_comments ORDER BY ts DESC');
        }
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}

/* ---------- notifications in-app (dans la base du destinataire) ---------- */

/** Notifie un utilisateur via SA base (silencieux si elle n'existe pas encore). */
function coach_notify(int $uid, string $type, string $ref, string $title, string $body = '', string $link = ''): void {
    $pdo = coach_athlete_pdo($uid, false);
    if (!$pdo) return;
    try {
        $pdo->prepare('INSERT INTO notifications(ts, type, ref, level, title, body, link, read_at) VALUES (?,?,?,?,?,?,?,NULL)
                       ON CONFLICT(type, ref) DO UPDATE SET
                           ts = excluded.ts, level = excluded.level, title = excluded.title,
                           body = excluded.body, link = excluded.link, read_at = NULL')
            ->execute([time(), $type, $ref, 'info', $title, $body, $link]);
    } catch (Throwable $e) {}
}
