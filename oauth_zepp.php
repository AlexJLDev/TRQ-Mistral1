<?php
/* Zepp OAuth — callback / start de connexion (endpoint officiel enregistré chez Zepp).

   Tant que zepp_status()['configured'] est false, ce endpoint affiche
   « Connexion Zepp pas encore disponible » et ne fait AUCUN appel réseau.

   Une fois les clés en place :
     - GET sans ?code             → redirige vers le consentement Zepp (zepp_authorize_url())
     - GET avec ?code             → échange le code (zepp_exchange_code()), stocke les tokens
     - GET ?popup=1               → démarre le flux en mode POP-UP (fermeture auto + reload de l'ouvreuse)
     - ?disconnect=1 (settings)   → zepp_disconnect()

   Particularité Zepp : la demande d'autorisation porte token=["access","refresh"]
   (posée par zepp_authorize_url) — sans elle, pas de refresh token et la liaison
   meurt après 1 h.
*/
require_once __DIR__ . '/lib.php';
bootstrap_errors();
require_login();

$zs = zepp_status();

/* Détecte le mode pop-up : flag de session OU préfixe du state renvoyé par Zepp. */
$state       = (string)($_GET['state'] ?? '');
$popupFlag   = !empty($_SESSION['zepp_oauth_popup']) || str_starts_with($state, 'p');

/* Mini-page autonome rendue DANS la pop-up (thème sombre cohérent avec TRQ). */
function zepp_popup_page(string $title, string $msg, string $color, bool $success): void {
    $goBack = "index.php?p=settings" . ($success ? '&zepp=1' : '') . "#connexion-zepp";
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($title) ?> — TRQ</title>
<style>
    body { font-family: ui-sans-serif, system-ui, sans-serif; background:#0b0b0d; color:#fafafa; display:grid; place-items:center; min-height:100vh; margin:0; }
    .box { max-width:26rem; margin:1rem; padding:2rem; border:1px solid #27272a; border-radius:1rem; background:#111113; text-align:center; }
    h1 { font-size:1.05rem; margin:0 0 .5rem; color:<?= $color ?>; }
    p { font-size:.85rem; color:#a1a1aa; line-height:1.6; margin:.4rem 0; }
    a, button { color:#60a5fa; font-size:.8rem; background:none; border:1px solid #27272a; border-radius:.5rem; padding:.4rem .8rem; cursor:pointer; text-decoration:none; display:inline-block; margin-top:.75rem; }
</style>
</head>
<body>
<div class="box">
    <h1><?= htmlspecialchars($title) ?></h1>
    <p><?= htmlspecialchars($msg) ?></p>
    <p style="font-size:.75rem;color:#71717a">Cette fenêtre va se fermer automatiquement…</p>
    <button onclick="window.close()">Fermer</button>
    <br><a href="<?= $goBack ?>" target="_blank">Si rien ne se passe, ouvrir les paramètres</a>
</div>
<script>
    try {
        if (window.opener && !window.opener.closed) {
            window.opener.location.href = <?= json_encode($goBack) ?>;
        }
    } catch (e) {}
    setTimeout(function () { try { window.close(); } catch (e) {} }, 1200);
</script>
</body>
</html>
    <?php
    exit;
}

/* Déconnexion (appelée depuis les Paramètres) */
if (isset($_GET['disconnect'])) {
    unset($_SESSION['zepp_oauth_popup']);
    zepp_disconnect();
    header('Location: index.php?p=settings&zepp=0');
    exit;
}

/* Callback : échange du code d'autorisation */
if (isset($_GET['code'])) {
    try {
        if (!$zs['configured']) throw new RuntimeException('Connexion Zepp non configurée.');
        zepp_exchange_code((string)$_GET['code']);
        cfg_set('zepp_linked_at', (string)time());
        /* identité du compte (non bloquant) */
        try {
            $p = zepp_api_get('/users/-/profile');
            if (!empty($p['userId'])) cfg_set('zepp_user_id', (string)$p['userId']);
            if (!empty($p['nickName'])) cfg_set('zepp_user_display', (string)$p['nickName']);
        } catch (Throwable $e) {}
        if ($popupFlag) zepp_popup_page('Zepp connecté', 'Compte Zepp lié à TRQ.', '#34d399', true);
        header('Location: index.php?p=settings&zepp=1#connexion-zepp');
        exit;
    } catch (Throwable $e) {
        if ($popupFlag) zepp_popup_page('Échec de connexion Zepp', $e->getMessage(), '#f87171', false);
        http_response_code(500);
        echo 'Erreur Zepp : ' . htmlspecialchars($e->getMessage());
        exit;
    }
}

if (isset($_GET['error'])) {
    $msg = (string)($_GET['error_description'] ?? $_GET['error'] ?? 'Autorisation refusée.');
    if ($popupFlag) zepp_popup_page('Connexion Zepp annulée', $msg, '#f87171', false);
    http_response_code(400);
    echo htmlspecialchars($msg);
    exit;
}

/* Start du flux : redirection vers le consentement Zepp */
if (!$zs['configured']) {
    http_response_code(503);
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>TRQ — Zepp</title></head>'
       . '<body style="font-family:ui-sans-serif,system-ui,sans-serif;background:#0b0b0d;color:#fafafa;display:grid;place-items:center;min-height:100vh;margin:0">'
       . '<div style="max-width:30rem;text-align:center;padding:2rem;border:1px solid #27272a;border-radius:1rem">'
       . '<h1 style="font-size:1.05rem">Connexion Zepp pas encore disponible</h1>'
       . '<p style="font-size:.85rem;color:#a1a1aa;line-height:1.6">Renseigne d\'abord le <b>Client ID</b> et le <b>Client Secret</b> de l\'application Zepp dans la carte « Zepp / Amazfit » des Paramètres.</p>'
       . '<p style="font-size:.75rem;color:#71717a;line-height:1.6">Rappel : les accès API Zepp Open Platform nécessitent une inscription partenaire (compte développeur, vérification entreprise, permissions de données) sur devopen.zepp.com.</p>'
       . '<p><a href="?p=settings#connexion-zepp" style="color:#60a5fa;font-size:.8rem">← Retour aux paramètres</a></p>'
       . '</div></body></html>';
    exit;
}

if (!empty($_GET['popup'])) $_SESSION['zepp_oauth_popup'] = 1;
header('Location: ' . zepp_authorize_url(!empty($_GET['popup'])));
exit;
