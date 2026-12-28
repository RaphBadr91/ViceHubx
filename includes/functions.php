<?php
/**
 * ViceHub X — Fonctions utilitaires partagées.
 */

declare(strict_types=1);

/* ================================================================== */
/*  Sécurité & affichage                                              */
/* ================================================================== */

/** Échappe une chaîne pour le HTML (anti-XSS). */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Redirection HTTP propre (fonctionne même après un début d'affichage). */
function redirect(string $path): void
{
    // Jette toute sortie déjà mise en tampon pour pouvoir envoyer l'en-tête Location.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Location: ' . $path);
    } else {
        // Filet de sécurité (en-têtes réellement partis) : redirection navigateur.
        echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($path, ENT_QUOTES) . '">'
            . '<script>location.replace(' . json_encode($path) . ');</script>';
    }
    exit;
}

/** Génère/récupère le jeton CSRF de session. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Champ caché CSRF prêt à insérer dans un formulaire. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Vérifie le jeton CSRF d'une requête POST. */
function verify_csrf(): bool
{
    $sent = $_POST['csrf'] ?? '';
    return is_string($sent) && hash_equals($_SESSION['csrf'] ?? '', $sent);
}

/**
 * Verrou des scripts d'installation/maintenance (make-hero, optimize-images,
 * fetch-*, install, diag…). Bloque l'accès PUBLIC : autorisé seulement si connecté
 * en admin, ou si la variable d'environnement VICEHUB_SETUP=1 est présente (à retirer
 * après usage). L'idéal reste de SUPPRIMER ces fichiers une fois l'installation faite.
 *
 * @param bool $allowAdmin false = exige VICEHUB_SETUP=1 (scripts les plus sensibles).
 */
function setup_guard(bool $allowAdmin = true): void
{
    $envOk   = getenv('VICEHUB_SETUP') === '1';
    $adminOk = $allowAdmin && is_logged_in() && is_admin();
    if ($envOk || $adminOk) {
        return;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Désactivé</title>'
       . '<div style="font-family:system-ui,Arial;max-width:560px;margin:12vh auto;padding:26px;background:#141225;color:#e9e6f5;border-radius:14px;border:1px solid #2a2740">'
       . '<h1 style="font-size:18px;margin:.2rem 0 1rem">🔒 Script d\'installation désactivé</h1>'
       . '<p style="color:#cfc9dd;font-size:14px;line-height:1.6">Par sécurité, ce script ne s\'exécute pas en accès public.</p>'
       . '<p style="color:#cfc9dd;font-size:14px;line-height:1.6"><strong>Supprime ce fichier</strong> du serveur une fois l\'installation faite. Pour le relancer : connecte-toi en <strong>admin</strong>, ou ajoute temporairement <code>VICEHUB_SETUP=1</code> dans ton <code>.env</code>.</p>'
       . '</div>';
    exit;
}

/* ------------------------------------------------------------------ */
/*  Anti-force-brute (connexions & réinitialisation) — par IP          */
/* ------------------------------------------------------------------ */
function client_ip(): string
{
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return substr((string) $ip, 0, 64);
}
/** Table des tentatives (auto-installée). */
function auth_attempts_table(): void
{
    static $done = false;
    if ($done) { return; }
    db()->exec(
        'CREATE TABLE IF NOT EXISTS auth_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip VARCHAR(64) NOT NULL,
            action VARCHAR(32) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ip (ip, action, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $done = true;
}
/** true si l'action est encore autorisée pour cette IP (sous le seuil). */
function throttle_ok(string $action, int $max = 8, int $minutes = 15): bool
{
    try {
        auth_attempts_table();
        $st = db()->prepare('SELECT COUNT(*) FROM auth_attempts WHERE ip = ? AND action = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)');
        $st->execute([client_ip(), $action, $minutes]);
        return (int) $st->fetchColumn() < $max;
    } catch (Throwable $e) {
        return true; // en cas de souci base : on ne bloque jamais l'utilisateur légitime
    }
}
/** Enregistre une tentative échouée (+ purge légère de l'historique ancien). */
function throttle_hit(string $action): void
{
    try {
        auth_attempts_table();
        db()->prepare('INSERT INTO auth_attempts (ip, action) VALUES (?, ?)')->execute([client_ip(), $action]);
        if (random_int(1, 12) === 1) {
            db()->exec('DELETE FROM auth_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        }
    } catch (Throwable $e) { /* silencieux */ }
}
/** Remet le compteur à zéro (après un succès). */
function throttle_clear(string $action): void
{
    try {
        auth_attempts_table();
        db()->prepare('DELETE FROM auth_attempts WHERE ip = ? AND action = ?')->execute([client_ip(), $action]);
    } catch (Throwable $e) { /* silencieux */ }
}

/* ------------------------------------------------------------------ */
/*  « Rester connecté » — jeton persistant sécurisé (selector:validator) */
/* ------------------------------------------------------------------ */
function remember_tokens_table(): void
{
    static $done = false;
    if ($done) { return; }
    db()->exec(
        'CREATE TABLE IF NOT EXISTS remember_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            selector VARCHAR(32) NOT NULL,
            validator_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_selector (selector),
            INDEX idx_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $done = true;
}
/** Émet un cookie « Rester connecté » (30 j par défaut) lié à l'utilisateur. */
function set_remember_cookie(int $userId, int $days = 30): void
{
    if ($userId <= 0) { return; }
    try {
        remember_tokens_table();
        $selector  = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $expires   = time() + $days * 86400;
        db()->prepare('INSERT INTO remember_tokens (user_id, selector, validator_hash, expires_at) VALUES (?, ?, ?, FROM_UNIXTIME(?))')
            ->execute([$userId, $selector, hash('sha256', $validator), $expires]);
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie('vhx_remember', $selector . ':' . $validator, [
            'expires' => $expires, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    } catch (Throwable $e) { /* silencieux */ }
}
/** Connexion automatique via le cookie « Rester connecté » (appelée dans config). */
function try_remember_login(): void
{
    if (!empty($_SESSION['user_id'])) { return; }
    $raw = (string) ($_COOKIE['vhx_remember'] ?? '');
    if (strpos($raw, ':') === false) { return; }
    [$selector, $validator] = explode(':', $raw, 2);
    try {
        remember_tokens_table();
        $st = db()->prepare('SELECT user_id, validator_hash FROM remember_tokens WHERE selector = ? AND expires_at > NOW() LIMIT 1');
        $st->execute([$selector]);
        $row = $st->fetch();
        if ($row && hash_equals((string) $row['validator_hash'], hash('sha256', $validator))) {
            $chk = db()->prepare('SELECT 1 FROM users WHERE id = ? LIMIT 1');
            $chk->execute([(int) $row['user_id']]);
            if ($chk->fetchColumn()) { $_SESSION['user_id'] = (int) $row['user_id']; }
        }
    } catch (Throwable $e) { /* silencieux */ }
}
/** Supprime le jeton « Rester connecté » (à la déconnexion). */
function clear_remember_cookie(): void
{
    $raw = (string) ($_COOKIE['vhx_remember'] ?? '');
    if (strpos($raw, ':') !== false) {
        [$selector] = explode(':', $raw, 2);
        try { remember_tokens_table(); db()->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]); } catch (Throwable $e) {}
    }
    setcookie('vhx_remember', '', ['expires' => time() - 3600, 'path' => '/']);
    unset($_COOKIE['vhx_remember']);
}

/* ================================================================== */
/*  Internationalisation                                              */
/* ================================================================== */

/** Détermine la langue active (fr/en) via ?lang, session, puis défaut. */
/** Langues disponibles (code => libellé natif). Ajoutez une langue = un fichier lang/<code>.php. */
function available_languages(): array
{
    // Seules les langues réellement traduites ET peuplées de contenu (articles, fiches).
    // ES/DE réactivables ici dès qu'il y a du contenu, sinon elles afficheraient des pages vides.
    return ['fr' => '🇫🇷 Français', 'en' => '🇬🇧 English'];
}

function resolve_language(): string
{
    $allowed = array_keys(available_languages());
    if (isset($_GET['lang']) && in_array($_GET['lang'], $allowed, true)) {
        $_SESSION['lang'] = $_GET['lang'];
    }
    $l = $_SESSION['lang'] ?? 'fr';
    return in_array($l, $allowed, true) ? $l : 'fr';
}

/** Traduit une clé (langue active → repli anglais → clé). */
function t(string $key): string
{
    return $GLOBALS['LANG'][$key] ?? ($GLOBALS['LANG_FALLBACK'][$key] ?? $key);
}

/** Code langue courant. */
function lang(): string
{
    return $GLOBALS['LANG_CODE'] ?? 'fr';
}

/** Construit une URL en conservant la langue active. */
function with_lang(string $url): string
{
    if (lang() === 'fr') {
        return $url; // langue par défaut : pas de paramètre
    }
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . 'lang=' . lang();
}

/** URL de la page courante dans une autre langue (préserve le chemin et les paramètres). */
function lang_url(string $code): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $parts = explode('?', $uri, 2);
    parse_str($parts[1] ?? '', $q);
    $q['lang'] = $code;
    return $parts[0] . '?' . http_build_query($q);
}

/* ================================================================== */
/*  Liens / assets                                                    */
/* ================================================================== */

function asset(string $path): string
{
    $rel  = 'public/assets/' . ltrim($path, '/');
    $url  = BASE_URL . '/' . $rel;
    $full = ROOT_PATH . '/' . $rel;
    // Anti-cache : ?v=<date de modif> → toute mise à jour (CSS, JS, vidéo, image)
    // est servie fraîche aux visiteurs, sans cache navigateur périmé.
    if (is_file($full)) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . 'v=' . filemtime($full);
    }
    return $url;
}

/**
 * Génère une URL PROPRE (sans « /pages/ » ni « .php ») :
 *   index.php               → /
 *   pages/news.php          → /news
 *   pages/article.php?slug= → /article/<slug>
 *   pages/product.php?slug= → /produit/<slug>
 *   pages/forum-thread.php?id= → /sujet/<id>
 *   pages/forum-category.php?cat= → /categorie/<cat>
 *   pages/profil.php?u=     → /membre/<u>
 * Les URL admin et les endpoints racine (like.php…) restent inchangés.
 * Le routage réel est assuré par .htaccess.
 */
function url(string $path): string
{
    $path = ltrim($path, '/');
    $query = '';
    if (($qpos = strpos($path, '?')) !== false) {
        $query = substr($path, $qpos + 1);
        $path  = substr($path, 0, $qpos);
    }
    parse_str($query, $params);
    $pretty = static function (string $prefix, string $value, string $key) use ($params): string {
        unset($params[$key]);
        $rest = $params ? '?' . http_build_query($params) : '';
        return BASE_URL . '/' . $prefix . '/' . rawurlencode($value) . $rest;
    };

    if ($path === '' || $path === 'index.php') {
        $rest = $params ? '?' . http_build_query($params) : '';
        return BASE_URL . '/' . $rest;
    }
    if ($path === 'pages/article.php' && isset($params['slug']))        { return $pretty('article', (string) $params['slug'], 'slug'); }
    if ($path === 'pages/product.php' && isset($params['slug']))        { return $pretty('produit', (string) $params['slug'], 'slug'); }
    if ($path === 'pages/forum-thread.php' && isset($params['id']))     { return $pretty('sujet', (string) $params['id'], 'id'); }
    if ($path === 'pages/forum-category.php' && isset($params['cat']))  { return $pretty('categorie', (string) $params['cat'], 'cat'); }
    if ($path === 'pages/profil.php' && isset($params['u']))            { return $pretty('membre', (string) $params['u'], 'u'); }
    if (preg_match('#^pages/([a-z0-9-]+)\.php$#', $path, $m)) {
        return BASE_URL . '/' . $m[1] . ($query !== '' ? '?' . $query : '');
    }
    // Pages admin : /admin/analytics.php → /admin/analytics (query préservé).
    if (preg_match('#^admin/([a-z0-9-]+)\.php$#', $path, $m)) {
        return BASE_URL . '/admin/' . $m[1] . ($query !== '' ? '?' . $query : '');
    }
    return BASE_URL . '/' . $path . ($query !== '' ? '?' . $query : '');
}

/** Slug SEO à partir d'un titre. */
function slugify(string $text): string
{
    $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text;
    $text = strtolower(trim($text));
    $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
    return trim($text, '-') ?: 'article';
}

/**
 * Slug SEO GARANTI UNIQUE dans une table (ajoute -2, -3… en cas de collision).
 * Évite les erreurs « Duplicate entry … for key 'slug' » à l'insertion/édition.
 * $exceptId : id de la ligne courante à ignorer (utile en modification).
 */
function unique_slug(string $base, string $table = 'articles', string $column = 'slug', ?int $exceptId = null): string
{
    $base = slugify($base);
    if ($base === '') { return ''; }
    // Sécurité : table/colonne jamais issues d'une entrée utilisateur (liste blanche stricte).
    $table  = preg_replace('/[^a-z_]/', '', $table) ?: 'articles';
    $column = preg_replace('/[^a-z_]/', '', $column) ?: 'slug';
    $sql = "SELECT 1 FROM `$table` WHERE `$column` = ?" . ($exceptId ? ' AND id <> ' . (int) $exceptId : '') . ' LIMIT 1';
    $chk = db()->prepare($sql);
    $slug = $base;
    for ($i = 2; $i <= 200; $i++) {
        $chk->execute([$slug]);
        if (!$chk->fetchColumn()) { return $slug; }
        $slug = $base . '-' . $i;
    }
    return $base . '-' . substr(md5($base . microtime()), 0, 6);
}

/** Formate une date courte localisée. */
function fmt_date(?string $datetime): string
{
    if (!$datetime) {
        return '';
    }
    $ts = strtotime($datetime);
    return $ts ? date('d/m/Y', $ts) : '';
}

/* ================================================================== */
/*  Badges de fiabilité (Leaks Lab)                                   */
/* ================================================================== */

/** Liste des badges disponibles. */
function badges(): array
{
    return [
        'confirmed' => ['fr' => 'Confirmé',  'en' => 'Confirmed', 'class' => 'badge--confirmed'],
        'official'  => ['fr' => 'Officiel',  'en' => 'Official',  'class' => 'badge--official'],
        'probable'  => ['fr' => 'Probable',  'en' => 'Likely',    'class' => 'badge--probable'],
        'rumor'     => ['fr' => 'Rumeur',    'en' => 'Rumor',     'class' => 'badge--rumor'],
        'analysis'  => ['fr' => 'Analyse',   'en' => 'Analysis',  'class' => 'badge--analysis'],
        'leak'      => ['fr' => 'Leak',      'en' => 'Leak',      'class' => 'badge--leak'],
        'fake'      => ['fr' => 'Faux',      'en' => 'Fake',      'class' => 'badge--fake'],
    ];
}

/** Rendu HTML d'un badge. */
function badge_html(?string $key): string
{
    if (!$key) {
        return '';
    }
    $b = badges()[$key] ?? null;
    if (!$b) {
        return '';
    }
    return '<span class="badge ' . $b['class'] . '">' . e($b[lang()] ?? $b['en']) . '</span>';
}

/* ================================================================== */
/*  Authentification admin                                            */
/* ================================================================== */

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']);
}

function current_user(): ?array
{
    if (!is_logged_in()) {
        return null;
    }
    static $cache = null;
    if ($cache !== null && (int) $cache['id'] === (int) $_SESSION['user_id']) {
        return $cache;
    }
    $stmt = db()->prepare('SELECT id, username, email, display_name, role FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$_SESSION['user_id']]);
    return $cache = ($stmt->fetch() ?: null);
}

function user_role(): string
{
    return current_user()['role'] ?? '';
}
/** Membre du staff (peut accéder à l'admin). */
function is_admin(): bool
{
    return in_array(user_role(), ['admin', 'editor'], true);
}
/** Nom affiché public d'un utilisateur. */
function display_name(?array $u = null): string
{
    $u = $u ?? current_user();
    if (!$u) {
        return 'Anonyme';
    }
    return $u['display_name'] ?: $u['username'];
}

/** Garde-fou admin : session valide ET rôle staff. */
function require_admin(): void
{
    if (!is_logged_in()) {
        redirect(url('admin/login.php'));
    }
    if (!is_admin()) {
        redirect(with_lang(url('pages/account.php')));
    }
}
/** Garde-fou membre : impose une connexion (toute rôle). */
function require_login(): void
{
    if (!is_logged_in()) {
        redirect(with_lang(url('pages/login.php')));
    }
}

/* ------------------------------------------------------------------ */
/*  Comptes membres / contributeurs                                    */
/* ------------------------------------------------------------------ */
function register_user(string $username, string $email, string $password, string $display = ''): int
{
    $username = trim($username);
    $email = trim(mb_strtolower($email));
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/', $username)) {
        throw new RuntimeException('Identifiant invalide (3-64 caractères : lettres, chiffres, . _ -).');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Adresse e-mail invalide.');
    }
    if (strlen($password) < 8) {
        throw new RuntimeException('Le mot de passe doit faire au moins 8 caractères.');
    }
    $stmt = db()->prepare('SELECT 1 FROM users WHERE username = ? OR email = ? LIMIT 1');
    $stmt->execute([$username, $email]);
    if ($stmt->fetch()) {
        throw new RuntimeException('Cet identifiant ou cet e-mail est déjà utilisé.');
    }
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    $ins = db()->prepare('INSERT INTO users (username, email, display_name, password_hash, role) VALUES (?, ?, ?, ?, ?)');
    $ins->execute([$username, $email, $display !== '' ? $display : $username, $hash, 'member']);
    $newId = (int) db()->lastInsertId();
    // Message de bienvenue (et notification) depuis l'équipe
    $adminId = (int) (db()->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0);
    if ($adminId && $adminId !== $newId) {
        send_message($adminId, $newId, 'Bienvenue à Vice City ! 🌴 Présente-toi sur le forum, partage tes fan-arts, débloque des trophées et grimpe les rangs. Bon jeu et à bientôt sur ViceHub X !');
    }
    // E-mail de bienvenue (non bloquant : n'empêche jamais l'inscription).
    try {
        $name = $display !== '' ? $display : $username;
        send_mail($email, 'Bienvenue sur ' . APP_NAME . ' 🌴', email_layout(
            'Bienvenue, ' . $name . ' !',
            '<p>Ton compte <strong>ViceHub X</strong> est créé. Tu peux dès maintenant participer au forum, publier des fan-arts, suivre l\'actu GTA VI et grimper les rangs de Vice City.</p>'
            . '<p>À très vite sur le site ! 🌴</p>',
            'Aller sur le site', rtrim(site_base_url(), '/') . '/'
        ));
    } catch (Throwable $e) { /* silencieux */ }
    return $newId;
}

/** Base absolue du site (schéma + hôte), pour les liens dans les e-mails. */
function site_base_url(): string
{
    if (BASE_URL !== '') {
        return rtrim(BASE_URL, '/');
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'vicehubx.com');
}

/** Gabarit HTML d'e-mail (identité ViceHub X) avec bouton d'action optionnel. */
function email_layout(string $heading, string $bodyHtml, string $ctaLabel = '', string $ctaUrl = ''): string
{
    $btn = ($ctaLabel !== '' && $ctaUrl !== '')
        ? '<a href="' . e($ctaUrl) . '" style="display:inline-block;margin:18px 0;padding:12px 24px;background:linear-gradient(90deg,#ff2e88,#8a3cff);color:#fff;text-decoration:none;border-radius:10px;font-weight:700">' . e($ctaLabel) . '</a>'
        : '';
    return '<div style="font-family:Arial,Helvetica,sans-serif;background:#0b0a14;padding:24px">'
        . '<div style="max-width:520px;margin:auto;background:#141225;border:1px solid #2a2740;border-radius:16px;padding:28px;color:#e9e6f5">'
        . '<div style="font-size:22px;font-weight:800;color:#fff;margin-bottom:2px">Vice<span style="color:#ff2e88">Hub</span> <span style="color:#2bd6ff">X</span></div>'
        . '<h1 style="font-size:19px;color:#fff;margin:.5rem 0 1rem">' . e($heading) . '</h1>'
        . '<div style="font-size:14px;line-height:1.6;color:#cfc9dd">' . $bodyHtml . '</div>'
        . $btn
        . '<hr style="border:none;border-top:1px solid #2a2740;margin:20px 0">'
        . '<p style="font-size:12px;color:#8a86a0">ViceHub X — média fan indépendant et non officiel dédié à GTA VI / Vice City.</p>'
        . '</div></div>';
}

/** Crée la table des jetons de réinitialisation si besoin (auto-installation). */
function ensure_password_resets_table(): void
{
    static $done = false;
    if ($done) { return; }
    db()->exec(
        'CREATE TABLE IF NOT EXISTS password_resets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $done = true;
}

/**
 * Crée un jeton de réinitialisation pour un e-mail (s'il correspond à un compte)
 * et envoie le lien par e-mail. Retourne toujours true côté appelant : on ne révèle
 * jamais si l'e-mail existe (anti-énumération).
 */
function request_password_reset(string $email): void
{
    $email = trim(mb_strtolower($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { return; }
    ensure_password_resets_table();
    $st = db()->prepare('SELECT id, username, display_name FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch();
    if (!$u) { return; } // e-mail inconnu : on ne fait rien (mais l'appelant affiche le même message)

    // Un seul jeton actif par e-mail.
    db()->prepare('DELETE FROM password_resets WHERE email = ?')->execute([$email]);
    $raw = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO password_resets (email, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))')
        ->execute([$email, hash('sha256', $raw)]);

    // Un SEUL paramètre opaque (pas de '&' dans l'URL) → robuste avec tous les clients mail.
    $link = site_base_url() . '/pages/reinitialiser.php?t=' . $raw;
    $name = (string) ($u['display_name'] ?: $u['username']);
    send_mail($email, 'Réinitialisation de ton mot de passe — ' . APP_NAME, email_layout(
        'Réinitialise ton mot de passe',
        '<p>Bonjour ' . e($name) . ',</p>'
        . '<p>Tu as demandé à réinitialiser ton mot de passe sur <strong>ViceHub X</strong>. Clique sur le bouton ci-dessous (lien valable <strong>1 heure</strong>) :</p>'
        . '<p style="font-size:12px;color:#8a86a0">Si tu n\'es pas à l\'origine de cette demande, ignore cet e-mail : ton mot de passe reste inchangé.</p>',
        'Réinitialiser mon mot de passe', $link
    ));
}

/** Nettoie un jeton reçu (retire espaces/retours à la ligne éventuels des e-mails). */
function clean_reset_token(string $rawToken): string
{
    return (string) preg_replace('/[^a-f0-9]/i', '', trim($rawToken));
}

/** Vérifie un jeton de réinitialisation (recherché par son hash). Retourne l'id utilisateur ou null. */
function verify_password_reset(string $rawToken): ?int
{
    $rawToken = clean_reset_token($rawToken);
    if ($rawToken === '') { return null; }
    ensure_password_resets_table();
    $st = db()->prepare('SELECT email FROM password_resets WHERE token_hash = ? AND expires_at > NOW() ORDER BY id DESC LIMIT 1');
    $st->execute([hash('sha256', $rawToken)]);
    $email = (string) $st->fetchColumn();
    if ($email === '') { return null; }
    $u = db()->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $u->execute([$email]);
    $id = (int) $u->fetchColumn();
    return $id ?: null;
}

/** Applique un nouveau mot de passe après jeton valide, puis invalide le jeton. */
function complete_password_reset(string $rawToken, string $newPassword): bool
{
    $uid = verify_password_reset($rawToken);
    if (!$uid || strlen($newPassword) < 8) { return false; }
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]), $uid]);
    db()->prepare('DELETE FROM password_resets WHERE token_hash = ?')
        ->execute([hash('sha256', clean_reset_token($rawToken))]);
    return true;
}

/** Authentifie par identifiant OU e-mail. Retourne l'utilisateur ou null. */
function login_attempt(string $login, string $password): ?array
{
    $login = trim($login);
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1');
    $stmt->execute([$login, mb_strtolower($login)]);
    $user = $stmt->fetch();
    if ($user && password_verify($password, $user['password_hash'])) {
        return $user;
    }
    return null;
}

/* ------------------------------------------------------------------ */
/*  Forum communautaire                                                */
/* ------------------------------------------------------------------ */
function get_forum_categories(): array
{
    return db()->query(
        "SELECT c.*,
            (SELECT COUNT(*) FROM forum_threads t WHERE t.category_id = c.id) AS thread_count,
            (SELECT COUNT(*) FROM forum_posts p JOIN forum_threads t ON t.id = p.thread_id WHERE t.category_id = c.id) AS post_count,
            (SELECT MAX(t.last_post_at) FROM forum_threads t WHERE t.category_id = c.id) AS last_at
         FROM forum_categories c ORDER BY c.sort ASC, c.id ASC"
    )->fetchAll();
}
function get_forum_category(string $slug): ?array
{
    $stmt = db()->prepare('SELECT * FROM forum_categories WHERE slug = ? LIMIT 1');
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}
function get_threads(int $categoryId): array
{
    $stmt = db()->prepare(
        "SELECT t.*, u.username, u.display_name,
            (SELECT COUNT(*) FROM forum_posts p WHERE p.thread_id = t.id) AS reply_count
         FROM forum_threads t LEFT JOIN users u ON u.id = t.user_id
         WHERE t.category_id = ? ORDER BY t.pinned DESC, t.last_post_at DESC"
    );
    $stmt->execute([$categoryId]);
    return $stmt->fetchAll();
}
function get_thread(int $id): ?array
{
    $stmt = db()->prepare(
        'SELECT t.*, c.name AS cat_name, c.slug AS cat_slug, u.username, u.display_name
         FROM forum_threads t JOIN forum_categories c ON c.id = t.category_id
         LEFT JOIN users u ON u.id = t.user_id WHERE t.id = ? LIMIT 1'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}
function get_thread_posts(int $threadId): array
{
    $stmt = db()->prepare(
        'SELECT p.*, u.username, u.display_name, u.role FROM forum_posts p
         LEFT JOIN users u ON u.id = p.user_id WHERE p.thread_id = ? ORDER BY p.created_at ASC, p.id ASC'
    );
    $stmt->execute([$threadId]);
    return $stmt->fetchAll();
}
function create_thread(int $categoryId, int $userId, string $title, string $body): int
{
    $title = trim($title);
    $body  = trim($body);
    if (mb_strlen($title) < 4) {
        throw new RuntimeException('Le titre doit faire au moins 4 caractères.');
    }
    if (mb_strlen($body) < 4) {
        throw new RuntimeException('Le message doit faire au moins 4 caractères.');
    }
    $slug = slugify($title) . '-' . base_convert((string) time(), 10, 36);
    $stmt = db()->prepare('INSERT INTO forum_threads (category_id, user_id, title, slug) VALUES (?, ?, ?, ?)');
    $stmt->execute([$categoryId, $userId, mb_substr($title, 0, 200), $slug]);
    $tid = (int) db()->lastInsertId();
    add_post($tid, $userId, $body);
    return $tid;
}
function add_post(int $threadId, int $userId, string $body): void
{
    $body = trim($body);
    if (mb_strlen($body) < 2) {
        throw new RuntimeException('Message trop court.');
    }
    db()->prepare('INSERT INTO forum_posts (thread_id, user_id, body) VALUES (?, ?, ?)')
        ->execute([$threadId, $userId, mb_substr($body, 0, 5000)]);
    db()->prepare('UPDATE forum_threads SET last_post_at = NOW() WHERE id = ?')->execute([$threadId]);
    // Notifie l'auteur du sujet (si ce n'est pas lui qui répond)
    $t = db()->prepare('SELECT user_id, title FROM forum_threads WHERE id = ?');
    $t->execute([$threadId]);
    if ($row = $t->fetch()) {
        $owner = (int) ($row['user_id'] ?? 0);
        if ($owner && $owner !== $userId) {
            $nm = db()->prepare('SELECT COALESCE(display_name, username) FROM users WHERE id = ?');
            $nm->execute([$userId]);
            $who = (string) ($nm->fetchColumn() ?: 'Quelqu’un');
            notify($owner, $who . ' a répondu à votre sujet « ' . $row['title'] . ' »', '/pages/forum-thread.php?id=' . $threadId);
        }
    }
}

/* ------------------------------------------------------------------ */
/*  Likes / réactions                                                  */
/* ------------------------------------------------------------------ */
function like_count(string $kind, int $item): int
{
    $st = db()->prepare('SELECT COUNT(*) FROM likes WHERE kind = ? AND item_id = ?');
    $st->execute([$kind, $item]);
    return (int) $st->fetchColumn();
}
function user_liked(string $kind, int $item, ?int $uid): bool
{
    if (!$uid) {
        return false;
    }
    $st = db()->prepare('SELECT 1 FROM likes WHERE user_id = ? AND kind = ? AND item_id = ? LIMIT 1');
    $st->execute([$uid, $kind, $item]);
    return (bool) $st->fetchColumn();
}
function like_toggle(string $kind, int $item, int $uid): bool
{
    if (user_liked($kind, $item, $uid)) {
        db()->prepare('DELETE FROM likes WHERE user_id = ? AND kind = ? AND item_id = ?')->execute([$uid, $kind, $item]);
        return false;
    }
    db()->prepare('INSERT IGNORE INTO likes (user_id, kind, item_id) VALUES (?, ?, ?)')->execute([$uid, $kind, $item]);
    return true;
}

/* ------------------------------------------------------------------ */
/*  Notifications                                                      */
/* ------------------------------------------------------------------ */
function notify(int $uid, string $body, string $link = ''): void
{
    if ($uid <= 0) {
        return;
    }
    db()->prepare('INSERT INTO notifications (user_id, body, link) VALUES (?, ?, ?)')
        ->execute([$uid, mb_substr($body, 0, 255), $link]);
}
function unread_count(int $uid): int
{
    if ($uid <= 0) {
        return 0;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $st->execute([$uid]);
    return (int) $st->fetchColumn();
}
function get_notifications(int $uid, int $limit = 40): array
{
    $st = db()->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . (int) $limit);
    $st->execute([$uid]);
    return $st->fetchAll();
}
function mark_notifications_read(int $uid): void
{
    db()->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$uid]);
}

/* ------------------------------------------------------------------ */
/*  Profils publics                                                    */
/* ------------------------------------------------------------------ */
function get_user_by_username(string $u): ?array
{
    $st = db()->prepare('SELECT id, username, display_name, role, created_at FROM users WHERE username = ? LIMIT 1');
    $st->execute([$u]);
    return $st->fetch() ?: null;
}
function user_recent_posts(int $uid, int $limit = 8): array
{
    $st = db()->prepare('SELECT p.body, p.created_at, t.id AS tid, t.title FROM forum_posts p JOIN forum_threads t ON t.id = p.thread_id WHERE p.user_id = ? ORDER BY p.id DESC LIMIT ' . (int) $limit);
    $st->execute([$uid]);
    return $st->fetchAll();
}
function user_fanarts(int $uid, int $limit = 12): array
{
    $st = db()->prepare("SELECT * FROM fanarts WHERE user_id = ? AND status = 'approved' ORDER BY id DESC LIMIT " . (int) $limit);
    $st->execute([$uid]);
    return $st->fetchAll();
}

/* ------------------------------------------------------------------ */
/*  Messagerie privée                                                  */
/* ------------------------------------------------------------------ */
function send_message(int $from, int $to, string $body): bool
{
    $body = trim($body);
    if ($from <= 0 || $to <= 0 || $from === $to || mb_strlen($body) < 1) {
        return false;
    }
    db()->prepare('INSERT INTO messages (from_id, to_id, body) VALUES (?, ?, ?)')
        ->execute([$from, $to, mb_substr($body, 0, 4000)]);
    $nm = db()->prepare('SELECT username, COALESCE(display_name, username) FROM users WHERE id = ?');
    $nm->execute([$from]);
    if ($r = $nm->fetch(PDO::FETCH_NUM)) {
        notify($to, $r[1] . ' t’a envoyé un message privé 💌', '/pages/messages.php?u=' . $r[0]);
    }
    return true;
}
function unread_messages_count(int $uid): int
{
    if ($uid <= 0) {
        return 0;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM messages WHERE to_id = ? AND is_read = 0');
    $st->execute([$uid]);
    return (int) $st->fetchColumn();
}
function get_conversations(int $uid): array
{
    $st = db()->prepare('SELECT IF(from_id = ?, to_id, from_id) AS other_id, MAX(id) AS last_id FROM messages WHERE from_id = ? OR to_id = ? GROUP BY other_id ORDER BY last_id DESC');
    $st->execute([$uid, $uid, $uid]);
    $convs = [];
    foreach ($st->fetchAll() as $row) {
        $oid = (int) $row['other_id'];
        $m = db()->prepare('SELECT * FROM messages WHERE id = ?');
        $m->execute([(int) $row['last_id']]);
        $last = $m->fetch();
        $u = db()->prepare('SELECT username, COALESCE(display_name, username) AS name FROM users WHERE id = ?');
        $u->execute([$oid]);
        $usr = $u->fetch();
        if (!$usr) {
            continue;
        }
        $un = db()->prepare('SELECT COUNT(*) FROM messages WHERE from_id = ? AND to_id = ? AND is_read = 0');
        $un->execute([$oid, $uid]);
        $convs[] = ['other_id' => $oid, 'username' => $usr['username'], 'name' => $usr['name'], 'last' => $last, 'unread' => (int) $un->fetchColumn()];
    }
    return $convs;
}
function get_conversation(int $uid, int $other): array
{
    $st = db()->prepare('SELECT * FROM messages WHERE (from_id = ? AND to_id = ?) OR (from_id = ? AND to_id = ?) ORDER BY id ASC LIMIT 300');
    $st->execute([$uid, $other, $other, $uid]);
    $rows = $st->fetchAll();
    db()->prepare('UPDATE messages SET is_read = 1 WHERE to_id = ? AND from_id = ?')->execute([$uid, $other]);
    return $rows;
}

/* ------------------------------------------------------------------ */
/*  Gamification : XP & rangs (façon GTA)                              */
/* ------------------------------------------------------------------ */
function rank_tiers(): array
{
    return [
        [0,    'Touriste',           '🧳'],
        [50,   'Bizut',              '🛹'],
        [150,  'Chauffeur',          '🚗'],
        [350,  'Braqueur',           '💰'],
        [700,  'Lieutenant',         '🕶️'],
        [1200, 'Caïd',               '👑'],
        [2000, 'Boss de Vice City',  '🌴'],
        [3500, 'Légende de Leonida', '⭐'],
    ];
}
/** Stats d'activité forum d'un membre (posts, sujets, XP). */
function user_xp_stats(int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) {
        return $cache[$uid];
    }
    $st = db()->prepare('SELECT (SELECT COUNT(*) FROM forum_posts WHERE user_id = ?) AS posts, (SELECT COUNT(*) FROM forum_threads WHERE user_id = ?) AS threads');
    $st->execute([$uid, $uid]);
    $r = $st->fetch() ?: [];
    $posts = (int) ($r['posts'] ?? 0);
    $threads = (int) ($r['threads'] ?? 0);
    return $cache[$uid] = ['posts' => $posts, 'threads' => $threads, 'xp' => $posts * 10 + $threads * 20];
}
/** Rang correspondant à un total d'XP (+ palier suivant). */
function rank_for_xp(int $xp): array
{
    $tiers = rank_tiers();
    $cur = $tiers[0];
    $next = null;
    foreach ($tiers as $i => $t) {
        if ($xp >= $t[0]) {
            $cur = $t;
            $next = $tiers[$i + 1] ?? null;
        }
    }
    return ['min' => $cur[0], 'name' => $cur[1], 'emoji' => $cur[2], 'next' => $next];
}
/** Puce de rang affichable (forum, profil). */
function rank_chip_html(?int $uid): string
{
    if (!$uid) {
        return '';
    }
    $s = user_xp_stats($uid);
    $r = rank_for_xp($s['xp']);
    return '<span class="rank-chip" title="' . e($r['name'] . ' · ' . $s['xp'] . ' XP') . '">' . $r['emoji'] . ' ' . e($r['name']) . '</span>';
}
/** Galerie de fan-arts (approuvés par défaut). */
function get_fanarts(bool $approvedOnly = true, int $limit = 60): array
{
    $sql = "SELECT f.*, u.username, COALESCE(u.display_name, u.username) AS author
            FROM fanarts f LEFT JOIN users u ON u.id = f.user_id";
    if ($approvedOnly) {
        $sql .= " WHERE f.status = 'approved'";
    }
    $sql .= " ORDER BY f.id DESC LIMIT " . (int) $limit;
    return db()->query($sql)->fetchAll();
}

/** Événements à venir (et récents) avec compte à rebours. */
function get_events(int $limit = 12): array
{
    $stmt = db()->prepare('SELECT * FROM events ORDER BY event_date ASC LIMIT ?');
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/** Succès/trophées d'un membre, calculés à partir de son activité. */
function user_achievements(int $uid): array
{
    $s = user_xp_stats($uid);
    $u = (int) $uid;
    $articles = (int) db()->query('SELECT COUNT(*) FROM articles WHERE author_id = ' . $u . " AND status='published'")->fetchColumn();
    $arts = (int) db()->query('SELECT COUNT(*) FROM fanarts WHERE user_id = ' . $u . " AND status='approved'")->fetchColumn();
    $likesGiven = (int) db()->query('SELECT COUNT(*) FROM likes WHERE user_id = ' . $u)->fetchColumn();
    $likesRecv = (int) db()->query("SELECT COUNT(*) FROM likes l WHERE (l.kind='post' AND l.item_id IN (SELECT id FROM forum_posts WHERE user_id=$u)) OR (l.kind='fanart' AND l.item_id IN (SELECT id FROM fanarts WHERE user_id=$u))")->fetchColumn();
    $msgs = (int) db()->query('SELECT COUNT(*) FROM messages WHERE from_id = ' . $u)->fetchColumn();
    $age = (int) db()->query('SELECT COALESCE(DATEDIFF(NOW(), created_at),0) FROM users WHERE id = ' . $u)->fetchColumn();
    return [
        ['🎟️', 'Bienvenue à Vice City', 'Crée ton compte', true],
        ['💬', 'Première prise de parole', 'Poste ton 1er message', $s['posts'] >= 1],
        ['🧵', 'Lanceur de sujet', 'Ouvre ton 1er sujet', $s['threads'] >= 1],
        ['🗣️', 'Bavard', 'Atteins 10 messages', $s['posts'] >= 10],
        ['🏛️', 'Pilier du forum', 'Atteins 50 messages', $s['posts'] >= 50],
        ['✍️', 'Plume de Vice City', 'Publie un article', $articles >= 1],
        ['🎨', 'Artiste de Leonida', 'Fais valider un fan-art', $arts >= 1],
        ['💜', 'Généreux', 'Aime 5 publications', $likesGiven >= 5],
        ['🔥', 'Apprécié', 'Reçois 10 likes', $likesRecv >= 10],
        ['💌', 'Sociable', 'Envoie un message privé', $msgs >= 1],
        ['📅', 'Vétéran', 'Membre depuis 30 jours', $age >= 30],
        ['👑', 'Légende', 'Atteins 2000 XP', $s['xp'] >= 2000],
    ];
}

/** Classement des membres les plus actifs du forum. */
function leaderboard(int $limit = 30): array
{
    $sql = "SELECT u.id, u.username, u.display_name, u.role,
                (SELECT COUNT(*) FROM forum_posts p WHERE p.user_id = u.id) AS posts,
                (SELECT COUNT(*) FROM forum_threads t WHERE t.user_id = u.id) AS threads
            FROM users u
            HAVING posts > 0 OR threads > 0
            ORDER BY (posts * 10 + threads * 20) DESC, posts DESC
            LIMIT " . (int) $limit;
    $rows = db()->query($sql)->fetchAll();
    foreach ($rows as &$r) {
        $r['xp'] = (int) $r['posts'] * 10 + (int) $r['threads'] * 20;
        $r['rank'] = rank_for_xp($r['xp']);
    }
    return $rows;
}

/* ================================================================== */
/*  Accès aux données                                                 */
/* ================================================================== */

function get_categories(): array
{
    return db()->query('SELECT * FROM categories ORDER BY name ASC')->fetchAll();
}

/**
 * Articles publiés, filtrables par catégorie (slug) et langue.
 */
/**
 * Liste d'articles publiés. Par défaut SANS le corps (MEDIUMTEXT) ni le prompt
 * image : les listes n'affichent que titre/extrait/image. Charger le corps de
 * centaines d'articles à chaque page gonflait fortement le temps de réponse.
 * Passer 'with_body' => true si le corps est réellement nécessaire.
 */
function get_articles(array $filters = []): array
{
    $cols = !empty($filters['with_body'])
        ? 'a.*'
        : 'a.id, a.category_id, a.lang, a.title, a.slug, a.excerpt, a.meta_title, a.meta_description, a.badge, a.image, a.author_id, a.source_id, a.status, a.published_at, a.created_at';
    $sql = "SELECT $cols, c.slug AS category_slug, c.name AS category_name
            FROM articles a
            LEFT JOIN categories c ON c.id = a.category_id
            WHERE a.status = 'published'";
    $params = [];

    if (!empty($filters['category'])) {
        $sql .= ' AND c.slug = ?';
        $params[] = $filters['category'];
    }
    if (!empty($filters['lang'])) {
        $sql .= ' AND a.lang = ?';
        $params[] = $filters['lang'];
    }
    if (!empty($filters['badges'])) {
        $in = implode(',', array_fill(0, count($filters['badges']), '?'));
        $sql .= " AND a.badge IN ($in)";
        $params = array_merge($params, $filters['badges']);
    }

    $sql .= ' ORDER BY a.published_at DESC, a.id DESC';
    if (!empty($filters['limit'])) {
        $sql .= ' LIMIT ' . (int) $filters['limit'];
        if (!empty($filters['offset'])) {
            $sql .= ' OFFSET ' . max(0, (int) $filters['offset']);
        }
    }

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Nombre d'articles publiés (mêmes filtres catégorie/langue que get_articles). */
function count_articles(array $filters = []): int
{
    $sql = "SELECT COUNT(*) FROM articles a LEFT JOIN categories c ON c.id = a.category_id WHERE a.status = 'published'";
    $params = [];
    if (!empty($filters['category'])) { $sql .= ' AND c.slug = ?'; $params[] = $filters['category']; }
    if (!empty($filters['lang']))     { $sql .= ' AND a.lang = ?';  $params[] = $filters['lang']; }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

/**
 * Pagination des listes (News / Guides / Leaks) : liens crawlables ?page=N.
 * Retourne [page courante, nb pages, offset].
 */
function list_page(int $total, int $perPage): array
{
    $pages = max(1, (int) ceil($total / max(1, $perPage)));
    $page  = max(1, min($pages, (int) ($_GET['page'] ?? 1)));
    // Anti-doublon : ?page=1, ?page=999, ?page=abc → 301 vers l'URL correcte.
    if (isset($_GET['page']) && PHP_SAPI !== 'cli' && ((string) $_GET['page'] !== (string) $page || $page === 1)) {
        $q = $_GET;
        unset($q['page']);
        if ($page > 1) { $q['page'] = $page; }
        $path = strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
        header('Location: ' . $path . ($q ? '?' . http_build_query($q) : ''), true, 301);
        exit;
    }
    return [$page, $pages, ($page - 1) * $perPage];
}

/** Liens Précédent / Suivant + numéros (balises <a> simples, suivies par Google). */
function pagination_html(int $page, int $pages, string $baseUrl): string
{
    if ($pages <= 1) { return ''; }
    $fr  = lang() === 'fr';
    $sep = str_contains($baseUrl, '?') ? '&' : '?';
    $u   = static fn(int $p): string => with_lang($p <= 1 ? $baseUrl : $baseUrl . $sep . 'page=' . $p);
    $out = '<nav class="pager" aria-label="Pagination" style="display:flex;flex-wrap:wrap;gap:.5rem;justify-content:center;margin:2rem 0">';
    if ($page > 1) { $out .= '<a class="btn btn--ghost" rel="prev" href="' . e($u($page - 1)) . '">← ' . ($fr ? 'Précédent' : 'Previous') . '</a>'; }
    $from = max(1, $page - 2); $to = min($pages, $page + 2);
    for ($p = $from; $p <= $to; $p++) {
        $out .= $p === $page
            ? '<span class="btn" aria-current="page">' . $p . '</span>'
            : '<a class="btn btn--ghost" href="' . e($u($p)) . '">' . $p . '</a>';
    }
    if ($page < $pages) { $out .= '<a class="btn btn--ghost" rel="next" href="' . e($u($page + 1)) . '">' . ($fr ? 'Suivant' : 'Next') . ' →</a>'; }
    return $out . '</nav>';
}

function get_article_by_slug(string $slug): ?array
{
    $stmt = db()->prepare(
        "SELECT a.*, c.slug AS category_slug, c.name AS category_name
         FROM articles a LEFT JOIN categories c ON c.id = a.category_id
         WHERE a.slug = ? LIMIT 1"
    );
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}

function get_vehicles(): array
{
    return db()->query('SELECT * FROM vehicles ORDER BY id ASC')->fetchAll();
}

function get_characters(): array
{
    return db()->query('SELECT * FROM characters ORDER BY id ASC')->fetchAll();
}

function get_map_zones(): array
{
    return db()->query('SELECT * FROM map_zones ORDER BY id ASC')->fetchAll();
}

function get_trailer_analyses(): array
{
    return db()->query('SELECT * FROM trailer_analyses ORDER BY importance DESC, id ASC')->fetchAll();
}

function get_deals(): array
{
    // Ordre d'affichage : colonne `sort` si elle existe (catalogue rangé par
    // catégorie), sinon repli sur l'id. Robuste si la colonne n'a pas encore
    // été ajoutée (ancienne base).
    try {
        return db()->query("SELECT * FROM affiliate_links WHERE active = 1 ORDER BY sort ASC, id ASC")->fetchAll();
    } catch (Throwable $e) {
        return db()->query("SELECT * FROM affiliate_links WHERE active = 1 ORDER BY id ASC")->fetchAll();
    }
}

/** Produits de la boutique (filtrables par catégorie). */
function get_products(?string $category = null, ?int $limit = null, ?string $subcategory = null): array
{
    $sql = "SELECT * FROM products WHERE active = 1";
    $args = [];
    if ($category !== null && $category !== '' && $category !== 'all') {
        $sql .= " AND category = ?";
        $args[] = $category;
    }
    if ($subcategory !== null && $subcategory !== '' && $subcategory !== 'all') {
        $sql .= " AND subcategory = ?";
        $args[] = $subcategory;
    }
    $limitSql = $limit !== null ? ' LIMIT ' . (int) $limit : '';
    // Best-sellers (featured) d'abord → conversion. Repli si la colonne n'existe pas.
    try {
        $stmt = db()->prepare($sql . ' ORDER BY featured DESC, sort ASC, id ASC' . $limitSql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        $stmt = db()->prepare($sql . ' ORDER BY sort ASC, id ASC' . $limitSql);
        $stmt->execute($args);
        return $stmt->fetchAll();
    }
}

/**
 * Encart promotionnel « Boutique » à insérer dans un article (CTA).
 * Priorité aux produits « propulsés » (cta=1) choisis par l'admin, tous types
 * confondus (wallpapers, t-shirts, mugs…), sinon repli sur les wallpapers vedette.
 */
/**
 * Pool de produits « propulsés » en rotation.
 * L'admin choisit un nombre (réglage cta_count) ; on sélectionne ce nombre de
 * produits, en rotation quotidienne (déterministe par jour) pour l'immersion.
 * Candidats : produits cochés 🚀 par l'admin, sinon tout produit vendable.
 */
function cta_pool(): array
{
    try {
        $count = max(1, min(50, (int) get_setting('cta_count', '6')));
        $cand = db()->query("SELECT * FROM products WHERE active=1 AND cta=1")->fetchAll();
        if (!$cand) {
            $cand = db()->query("SELECT * FROM products WHERE active=1 AND sale_type='stripe' AND image IS NOT NULL AND image <> ''")->fetchAll();
        }
        if (!$cand) {
            $cand = db()->query("SELECT * FROM products WHERE active=1 AND category='wallpaper'")->fetchAll();
        }
        if (!$cand) {
            return [];
        }
        // Rotation stable sur la journée : ordre déterministe par (id, jour), puis on garde N.
        $day = date('Ymd');
        usort($cand, fn($a, $b) => strcmp(md5($a['id'] . '-' . $day), md5($b['id'] . '-' . $day)));
        return array_slice($cand, 0, $count);
    } catch (Throwable $e) {
        return [];
    }
}

function article_shop_cta(string $variant = 'full'): string
{
    static $pool = null;
    if ($pool === null) {
        $pool = cta_pool();
    }
    if (!$pool) {
        return '';
    }
    $p = $pool[array_rand($pool)];
    $fr = lang() === 'fr';
    $is_wp = !empty($p['digital_file']);
    $purl = with_lang(url('pages/product.php?slug=' . urlencode($p['slug'])));
    $allurl = with_lang(url('pages/shop.php' . ($is_wp ? '?cat=wallpaper' : '')));
    $price = price_html($p['price'], active_currency());
    $cats = product_categories();
    $badge = $is_wp ? 'HD' : ($p['badge'] ?: ($cats[$p['category']] ?? '★'));

    if ($variant === 'inline') {
        $msg = $is_wp
            ? ($fr ? 'Tu aimes l’univers de Vice City&nbsp;? Habille ton écran avec nos wallpapers HD.' : 'Love the Vice City vibe? Dress up your screen with our HD wallpapers.')
            : ($fr ? 'Soutiens le site et affiche ton style avec nos goodies Vice City.' : 'Support the site and show your style with our Vice City goodies.');
        return '<aside class="art-cta art-cta--inline">'
            . '<span class="art-cta__tag">🛍️ ' . ($fr ? 'Boutique' : 'Shop') . '</span>'
            . '<p>' . $msg . '</p>'
            . '<a class="btn btn--primary" href="' . e($allurl) . '">' . ($fr ? 'Voir la boutique' : 'Browse the shop') . ' →</a>'
            . '</aside>';
    }

    $title = $is_wp
        ? ($fr ? 'Habille ton écran avec Vice City' : 'Bring Vice City to your screen')
        : ($fr ? 'Le style Vice City, sur toi' : 'Wear the Vice City vibe');
    $desc = $is_wp
        ? ($fr ? 'Qualité magnifique, livrée sans filigrane en PNG, JPEG et PDF après achat.' : 'Gorgeous quality, delivered watermark-free in PNG, JPEG and PDF after purchase.')
        : ($fr ? 'Édition fan ViceHub X. Paiement sécurisé Stripe.' : 'ViceHub X fan edition. Secure Stripe checkout.');
    $cta1 = $is_wp ? ($fr ? 'Voir ce wallpaper' : 'View this wallpaper') : ($fr ? 'Voir le produit' : 'View product');

    // Achat DIRECT : produit externe (Amazon…) → lien revendeur tagué ; produit
    // ViceHub (Stripe) → sa fiche. « Les gens peuvent acheter directement. »
    $isExt = ($p['sale_type'] ?? 'external') === 'external' && !empty($p['url']);
    $buyBtn = $isExt
        ? '<a class="btn btn--primary" href="' . e(amazon_url((string) $p['url'])) . '" target="_blank" rel="sponsored nofollow noopener">'
            . ($fr ? 'Acheter' : 'Buy') . ' · ' . e($p['merchant'] ?: 'Amazon') . ' ↗</a>'
        : '<a class="btn btn--primary" href="' . e($purl) . '">' . $cta1 . ' →</a>';

    return '<aside class="art-cta">'
        . '<a class="art-cta__media" href="' . e($isExt ? amazon_url((string) $p['url']) : $purl) . '"' . ($isExt ? ' target="_blank" rel="sponsored nofollow noopener"' : '') . ' aria-label="' . e($p['name']) . '">'
        . picture_html((string) $p['image'], (string) $p['name'], '', 'loading="lazy" decoding="async" onerror="(this.closest(\'picture\')||this).style.display=\'none\'"')
        . '<span class="art-cta__badge">' . e($badge) . '</span></a>'
        . '<div class="art-cta__body">'
        . '<span class="art-cta__tag">🛍️ ' . ($fr ? 'Boutique ViceHub X' : 'ViceHub X Shop') . '</span>'
        . '<h3>' . $title . '</h3>'
        . '<p>« ' . e($p['name']) . ' » — <strong>' . $price . '</strong>. ' . $desc . '</p>'
        . '<div class="art-cta__btns">'
        . $buyBtn
        . '<a class="btn btn--ghost" href="' . e($allurl) . '">' . ($fr ? 'La boutique' : 'The shop') . '</a>'
        . '</div></div></aside>';
}

/** Insère un bloc HTML après le n-ième paragraphe d'un corps d'article. */
function inject_after_paragraph(string $html, int $after, string $insert): string
{
    if ($insert === '') {
        return $html;
    }
    $parts = explode('</p>', $html);
    if (count($parts) <= $after) {
        return $html . $insert;
    }
    $out = '';
    $last = count($parts) - 1;
    foreach ($parts as $i => $part) {
        $out .= $part . ($i < $last ? '</p>' : '');
        if ($i === $after - 1) {
            $out .= $insert;
        }
    }
    return $out;
}

/**
 * Retire tout marqueur technique laissé par l'IA (===FIN===, ===CORPS===, ===DEBUT===…),
 * seul ou enveloppé dans un <p>. Les lecteurs ne doivent JAMAIS voir ces balises :
 * un article doit se lire comme s'il était écrit par un humain.
 */
function clean_ai_markers(string $text): string
{
    if ($text === '' || strpos($text, '==') === false) {
        return $text;
    }
    // <p>=== FIN ===</p>  →  supprimé
    $text = preg_replace('#<p>\s*={2,}\s*[A-Za-zÀ-ÿ_\- ]{1,24}\s*={2,}\s*</p>#u', '', $text) ?? $text;
    // === FIN ===  (nu, n'importe où)  →  supprimé
    $text = preg_replace('#={2,}\s*[A-Za-zÀ-ÿ_\- ]{1,24}\s*={2,}#u', '', $text) ?? $text;
    return trim($text);
}

/**
 * Extrait les paires Question/Réponse d'une section FAQ (structure générée :
 * <h2>FAQ</h2> puis <h3>Question ?</h3><p>Réponse</p>). Sert au balisage
 * schema.org FAQPage → rich snippets Google + éligibilité AI Overview.
 * @return array<int,array{q:string,a:string}>
 */
function faq_from_html(string $html): array
{
    if ($html === '' || stripos($html, 'faq') === false) {
        return [];
    }
    // On part de la dernière rubrique <h2> contenant « FAQ ».
    if (!preg_match('#<h2[^>]*>[^<]*faq[^<]*</h2>(.*)$#is', $html, $m)) {
        return [];
    }
    $out = [];
    if (preg_match_all('#<h3[^>]*>(.*?)</h3>\s*<p[^>]*>(.*?)</p>#is', $m[1], $pairs, PREG_SET_ORDER)) {
        foreach ($pairs as $p) {
            $q = trim(strip_tags($p[1]));
            $a = trim(strip_tags($p[2]));
            if ($q !== '' && $a !== '' && mb_strlen($q) <= 300) {
                $out[] = ['q' => $q, 'a' => mb_substr($a, 0, 1200)];
            }
            if (count($out) >= 10) {
                break;
            }
        }
    }
    return $out;
}

/** Mots-clés significatifs d'un texte (pour lier pubs internes au sujet de l'article). */
function article_keywords(string $text, int $min = 4, int $max = 6): array
{
    $text = mb_strtolower(strip_tags($text));
    $text = preg_replace('/[^a-zà-ÿ0-9\s]/u', ' ', $text) ?? '';
    $stop = ['avec', 'pour', 'dans', 'les', 'des', 'une', 'que', 'qui', 'sur', 'par', 'plus',
        'vice', 'city', 'sont', 'cette', 'vos', 'leur', 'tout', 'tous', 'est', 'son', 'ses',
        'aux', 'the', 'and', 'gta', 'nous', 'vous', 'être', 'faire', 'comme', 'entre', 'ainsi'];
    $out = [];
    foreach (preg_split('/\s+/', $text) ?: [] as $w) {
        if (mb_strlen($w) >= $min && !in_array($w, $stop, true) && !ctype_digit($w)) {
            $out[$w] = true;
        }
    }
    return array_slice(array_keys($out), 0, $max);
}

/** Encart FORUM lié à l'article : un sujet pertinent, sinon le plus actif. */
function article_forum_cta(array $article): string
{
    static $shown = [];
    try {
        $fr = lang() === 'fr';
        $kw = article_keywords((string) ($article['title'] ?? '') . ' ' . (string) ($article['excerpt'] ?? ''));
        $excl = $shown ? (' AND t.id NOT IN (' . implode(',', array_map('intval', $shown)) . ')') : '';
        $thread = null;
        if ($kw) {
            $likes = []; $args = [];
            foreach ($kw as $w) { $likes[] = 't.title LIKE ?'; $args[] = '%' . $w . '%'; }
            $st = db()->prepare(
                "SELECT t.id, t.title, (SELECT COUNT(*) FROM forum_posts p WHERE p.thread_id=t.id) AS replies
                 FROM forum_threads t WHERE (" . implode(' OR ', $likes) . ")$excl
                 ORDER BY replies DESC, t.last_post_at DESC LIMIT 1"
            );
            $st->execute($args);
            $thread = $st->fetch() ?: null;
        }
        if (!$thread) {
            $thread = db()->query(
                "SELECT t.id, t.title, (SELECT COUNT(*) FROM forum_posts p WHERE p.thread_id=t.id) AS replies
                 FROM forum_threads t WHERE 1=1" . ($shown ? ' AND t.id NOT IN (' . implode(',', array_map('intval', $shown)) . ')' : '') . "
                 ORDER BY t.pinned DESC, replies DESC, t.last_post_at DESC LIMIT 1"
            )->fetch() ?: null;
        }
        if (!$thread) { return ''; }
        static $vi = 0;
        $shown[] = (int) $thread['id'];
        $url = with_lang(url('pages/forum-thread.php?id=' . (int) $thread['id']));
        $rep = (int) $thread['replies'];
        $ttl = e($thread['title']);

        // Copywriting persuasif (accroche + bénéfice + bouton), en rotation pour varier.
        if ($fr) {
            $variants = $rep >= 3 ? [
                ['🔥 Tout le monde en parle en ce moment',
                 '<strong>' . $rep . ' fans</strong> ont déjà lâché leur théorie sur <strong>« ' . $ttl . ' »</strong>. Il ne manque plus que <strong>la tienne</strong>.',
                 'Je donne mon avis'],
                ['💬 Ne reste pas spectateur',
                 'Pendant que tu lis, <strong>' . $rep . ' passionnés</strong> refont GTA&nbsp;VI en direct sur <strong>« ' . $ttl . ' »</strong>. Rejoins-les avant que ça se calme.',
                 'Rejoindre le débat'],
                ['👀 Tu vas vouloir réagir',
                 '<strong>« ' . $ttl . ' »</strong> — ' . $rep . ' réponses, des théories qui fusent, des infos que tu ne verras nulle part ailleurs.',
                 'Voir ce qui se dit'],
                ['⭐ Les vrais fans sont déjà là',
                 'Débats, leaks, prédictions&nbsp;: <strong>« ' . $ttl . ' »</strong> réunit <strong>' . $rep . ' membres</strong>. Ta place t’attend, gratuitement.',
                 'Je rejoins la communauté'],
            ] : [
                ['🚀 Sois le premier à réagir',
                 'Le sujet <strong>« ' . $ttl . ' »</strong> vient d’ouvrir. Pose <strong>ta</strong> théorie avant tout le monde et lance le débat.',
                 'Ouvrir la discussion'],
                ['💬 Ton avis peut tout lancer',
                 'Personne n’a encore le dernier mot sur <strong>« ' . $ttl . ' »</strong>. Donne le ton sur le forum ViceHub X.',
                 'Je participe'],
            ];
        } else {
            $variants = $rep >= 3 ? [
                ['🔥 Everyone’s talking about this',
                 '<strong>' . $rep . ' fans</strong> already dropped their theory on <strong>“' . $ttl . '”</strong>. Yours is the one that’s missing.',
                 'Share my take'],
                ['💬 Don’t just watch',
                 'Right now <strong>' . $rep . ' fans</strong> are reshaping GTA&nbsp;VI over <strong>“' . $ttl . '”</strong>. Jump in before it cools down.',
                 'Join the debate'],
            ] : [
                ['🚀 Be the first to react',
                 'The thread <strong>“' . $ttl . '”</strong> just opened. Drop your theory before anyone else.',
                 'Start the discussion'],
            ];
        }
        $scenes = ['nightlife.png', 'pool-party.png', 'street-market.png', 'downtown.png', 'artdeco.png'];
        $v   = $variants[$vi % count($variants)];
        $img = '/public/assets/img/scenes/' . $scenes[$vi % count($scenes)];
        $vi++;
        $badge = $rep > 0 ? '💬 ' . $rep : '💬';

        return '<aside class="art-cta">'
            . '<a class="art-cta__media" href="' . e($url) . '" aria-label="' . ($fr ? 'Forum ViceHub X' : 'ViceHub X Forum') . '">'
            . picture_html($img, $fr ? 'Forum ViceHub X — la communauté GTA VI' : 'ViceHub X Forum', '', 'loading="lazy" decoding="async" onerror="(this.closest(\'picture\')||this).style.display=\'none\'"')
            . '<span class="art-cta__badge">' . $badge . '</span></a>'
            . '<div class="art-cta__body">'
            . '<span class="art-cta__tag">💬 ' . ($fr ? 'Forum ViceHub X' : 'ViceHub X Forum') . '</span>'
            . '<h3>' . $v[0] . '</h3>'
            . '<p>' . $v[1] . '</p>'
            . '<div class="art-cta__btns">'
            . '<a class="btn btn--primary" href="' . e($url) . '">' . $v[2] . ' →</a>'
            . '<a class="btn btn--ghost" href="' . e(with_lang(url('pages/forum.php'))) . '">' . ($fr ? 'Tout le forum' : 'The forum') . '</a>'
            . '</div></div></aside>';
    } catch (Throwable $e) {
        return '';
    }
}

/** Encart « À lire aussi » : un autre article (même catégorie, sinon Blog). */
function article_blog_cta(array $article): string
{
    static $shown = [];
    try {
        $fr = lang() === 'fr';
        $lang = (string) ($article['lang'] ?? lang());
        $selfId = (int) ($article['id'] ?? 0);
        $cats = array_values(array_unique(array_filter([(string) ($article['category_slug'] ?? ''), 'blog', ''])));
        $pick = null;
        foreach ($cats as $cat) {
            $rows = get_articles($cat !== '' ? ['category' => $cat, 'lang' => $lang, 'limit' => 12] : ['lang' => $lang, 'limit' => 12]);
            foreach ($rows as $r) {
                if ((int) $r['id'] !== $selfId && !in_array((int) $r['id'], $shown, true)) { $pick = $r; break 2; }
            }
        }
        if (!$pick) { return ''; }
        static $hi = 0;
        $shown[] = (int) $pick['id'];
        $url   = with_lang(url('pages/article.php?slug=' . urlencode((string) $pick['slug'])));
        $tease = mb_substr(strip_tags((string) ($pick['excerpt'] ?? '')), 0, 110);
        $img   = !empty($pick['image']) ? (string) $pick['image'] : '/public/assets/img/scenes/downtown.png';
        $hooks = $fr
            ? ['🔥 À dévorer juste après', '📰 Ça va te plaire', '👉 Pour aller plus loin', '⭐ L’article que les fans adorent']
            : ['🔥 Read this next', '📰 You’ll love this', '👉 Go deeper', '⭐ Fan favourite'];
        $hook  = $hooks[$hi % count($hooks)]; $hi++;
        return '<aside class="art-cta">'
            . '<a class="art-cta__media" href="' . e($url) . '" aria-label="' . e((string) $pick['title']) . '">'
            . picture_html($img, (string) $pick['title'], '', 'loading="lazy" decoding="async" onerror="(this.closest(\'picture\')||this).style.display=\'none\'"')
            . '<span class="art-cta__badge">📖</span></a>'
            . '<div class="art-cta__body">'
            . '<span class="art-cta__tag">📰 ' . ($fr ? 'À lire aussi' : 'Read next') . '</span>'
            . '<h3>' . e($hook) . '</h3>'
            . '<p><strong>« ' . e($pick['title']) . ' »</strong>' . ($tease !== '' ? ' — ' . e($tease) . '…' : '') . '</p>'
            . '<div class="art-cta__btns">'
            . '<a class="btn btn--primary" href="' . e($url) . '">' . ($fr ? 'Lire l’article' : 'Read the article') . ' →</a>'
            . '</div></div></aside>';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Insère 3 à 6 PUBS INTERNES variées (Boutique / Forum / Blog) réparties dans le
 * corps de l'article (~2000 mots), en rapport avec le sujet pour rester cohérent.
 */
/** Encart « Dossier complet GTA 6 » — maillage interne fort (ancre mot-clé) vers
 *  le hub /gta6 depuis chaque article, pour le faire monter vers le top 5. */
function article_hub_cta(): string
{
    $fr    = lang() === 'fr';
    $href  = e(with_lang(url('pages/gta6.php')));
    $tag   = $fr ? '📌 À lire aussi' : '📌 Read next';
    $label = $fr
        ? 'GTA 6 : tout savoir — date de sortie, prix, map, personnages'
        : 'GTA 6: everything you need to know — release date, price, map, characters';
    return '<aside class="art-cta art-cta--hub">'
        . '<span class="art-cta__tag">' . $tag . '</span>'
        . '<a class="art-hub-link" href="' . $href . '">' . e($label) . ' →</a>'
        . '</aside>';
}

/** Icône (vhx_icon) représentant une catégorie de produit, pour la vignette par défaut. */
function deal_cat_icon(string $badge): string
{
    switch (mb_strtolower(trim($badge))) {
        case 'console': case 'premium': case 'petit prix': case 'manette': case 'pro': return 'controller';
        case 'conduite': return 'car';
        case 'audio': case 'streaming': return 'live';
        case 'stockage': return 'folder';
        case 'écran': case 'ecran': case 'vr': case 'pc': return 'monitor';
        case 'jeu': return 'play';
        case 'déco': case 'deco': return 'palm';
        case 'goodies': return 'bag';
        case 'setup': case 'confort': case 'collector': return 'trophy';
        default: return 'tag';
    }
}

/** Vignette d'un produit : la PHOTO si fournie (champ image), sinon une tuile
 *  dégradée avec l'icône de la catégorie. Donne toujours un visuel attrayant
 *  sans enfreindre les règles Amazon (pas d'image Amazon « hotlinkée »). */
/** Photo SPÉCIFIQUE à un produit (console/manette précise) selon son nom, pour que
 *  chaque modèle ait SON visuel distinct (PS5 Slim ≠ PS5 Pro ≠ Xbox…). Prioritaire
 *  sur l'image de catégorie. Vide si aucun modèle précis reconnu. */
function deal_product_image(string $title): string
{
    $cdn = 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/';
    $t = mb_strtolower($title);
    $has = static fn (string $s): bool => str_contains($t, $s);
    $ps5 = $has('playstation 5') || $has('ps5');
    // Ordre : du plus spécifique au plus générique.
    if ($ps5 && $has('pro'))                                   { $f = 'hf_20261023_091626_1dc514d1-5dad-433e-8e0d-254c6604054f_min.webp'; }
    elseif ($ps5 && $has('digital'))                           { $f = 'hf_20261023_091624_a9f0953d-4c28-4b6a-a223-f3495056416f_min.webp'; }
    elseif ($has('xbox series x'))                             { $f = 'hf_20261023_091624_99abefae-26c5-49f0-9035-5e7ec745df3e_min.webp'; }
    elseif ($has('xbox series s'))                             { $f = 'hf_20261023_091625_5774814f-0d0b-4ba8-a68f-8c96bad91d0e_min.webp'; }
    elseif ($has('dualsense edge'))                            { $f = 'hf_20261023_091624_9dfbbbe6-48bc-4c6f-b3db-550b01b966ca_min.webp'; }
    elseif ($has('xbox elite') || ($has('xbox') && $has('elite'))) { $f = 'hf_20261023_091624_8b15e78b-e245-4c7d-98af-0c3ba7d29aca_min.webp'; }
    elseif ($has('dualsense'))                                 { $f = 'hf_20261023_091625_5aa87fcd-8814-495f-b6dd-81e8f5978d7d_min.webp'; }
    elseif ($has('xbox') && $has('manette'))                   { $f = 'hf_20261023_091625_2b8720d9-0ce7-4d2c-bc53-6ac139bd2416_min.webp'; }
    // Casques
    elseif ($has('pulse 3d'))                                  { $f = 'hf_20261023_092331_aca52ac0-5e04-4776-9541-f308a57196e1_min.webp'; }
    elseif ($has('arctis'))                                    { $f = 'hf_20261023_092331_c6fbd5c2-9faa-479b-87fe-15a509901a9c_min.webp'; }
    elseif ($has('hyperx cloud'))                              { $f = 'hf_20261023_092330_1aef1716-0578-487d-b953-e4a01e0eb50e_min.webp'; }
    elseif ($has('wh-1000') || $has('xm5'))                    { $f = 'hf_20261023_092331_cd848c6c-8591-438b-984e-07822064199a_min.webp'; }
    // Stockage
    elseif ($has('sn850p'))                                    { $f = 'hf_20261023_092333_e82db2c5-622f-4af0-b74a-817f48ab0ab5_min.webp'; }
    elseif ($has('990 pro'))                                   { $f = 'hf_20261023_092330_960d0086-9600-4328-8cf7-c0685a57a03a_min.webp'; }
    elseif ($has('seagate') || ($has('extension') && $has('xbox'))) { $f = 'hf_20261023_092330_0406d276-400e-4a27-b36e-590a5934f4e2_min.webp'; }
    // Écrans
    elseif ($has('oled') || $has(' c4'))                       { $f = 'hf_20261023_092332_60a57012-b1a6-49d6-814b-f367ec940204_min.webp'; }
    elseif ($has('bravia'))                                    { $f = 'hf_20261023_092333_8d300d1c-eb50-4399-b951-6f3a1edb523d_min.webp'; }
    // Volants
    elseif ($has('g29'))                                       { $f = 'hf_20261023_092333_ad97b007-a299-4a47-ac5f-f87ef9875d63_min.webp'; }
    elseif ($has('t248') || $has('thrustmaster'))              { $f = 'hf_20261023_092332_5ad663ed-910c-49f2-ab61-a7b4da33b58d_min.webp'; }
    // VR
    elseif ($has('vr2') || $has('quest'))                      { $f = 'hf_20261023_092332_b59c720b-4e40-4ca7-8b99-d192c878d833_min.webp'; }
    elseif ($ps5)                                              { $f = 'hf_20261023_091626_550f9655-283a-4574-a3e1-a87174488e7a_min.webp'; }
    else                                                       { return ''; }
    return $cdn . $f;
}

/** Photo par défaut d'une catégorie de produit (visuels néon Vice City générés,
 *  hébergés sur le CDN du site). Donne une vraie image attrayante à chaque carte
 *  même sans photo propre. L'admin peut toujours surcharger avec une photo dédiée. */
function deal_cat_image(string $badge): string
{
    $cdn = 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/';
    $map = [
        'console'    => 'hf_20261022_142952_99a07c64-2466-489a-b4ac-e6effdd23019_min.webp',
        'premium'    => 'hf_20261022_142952_99a07c64-2466-489a-b4ac-e6effdd23019_min.webp',
        'petit prix' => 'hf_20261022_142952_99a07c64-2466-489a-b4ac-e6effdd23019_min.webp',
        'manette'    => 'hf_20261022_142953_8fa02a56-80bf-4c06-a07f-d34249d15a45_min.webp',
        'pro'        => 'hf_20261022_142953_8fa02a56-80bf-4c06-a07f-d34249d15a45_min.webp',
        'audio'      => 'hf_20261022_142953_286b5c8b-a7e1-4bb6-b766-298405fa17f1_min.webp',
        'stockage'   => 'hf_20261022_142952_a6338dbb-2b27-47c1-9126-e9e970a36622_min.webp',
        'écran'      => 'hf_20261022_142954_170d66db-c590-4c4d-acf2-57605780481a_min.webp',
        'ecran'      => 'hf_20261022_142954_170d66db-c590-4c4d-acf2-57605780481a_min.webp',
        'conduite'   => 'hf_20261022_142952_7c55d303-2b30-4a99-bc97-565073c697dc_min.webp',
        'setup'      => 'hf_20261022_142952_f3a878ad-73c5-42de-8390-19c0971ae774_min.webp',
        'confort'    => 'hf_20261022_142952_f3a878ad-73c5-42de-8390-19c0971ae774_min.webp',
        'pc'         => 'hf_20261022_142954_f72c96f9-080b-4ecf-ba0b-578082720390_min.webp',
        'accessoire' => 'hf_20261022_142954_f72c96f9-080b-4ecf-ba0b-578082720390_min.webp',
        'vr'         => 'hf_20261022_142951_159edec3-0f95-49ad-aa5d-052080e905fc_min.webp',
        'streaming'  => 'hf_20261022_142954_795c79a6-a373-443f-b3bc-7d49c4c9ceb5_min.webp',
        'jeu'          => 'hf_20261022_142953_d9c50c37-5a9d-4f32-8b21-70f1430d8ff3_min.webp',
        'carte cadeau' => 'hf_20261022_142953_d9c50c37-5a9d-4f32-8b21-70f1430d8ff3_min.webp',
        'abonnement'   => 'hf_20261022_142953_d9c50c37-5a9d-4f32-8b21-70f1430d8ff3_min.webp',
        'goodies'    => 'hf_20261022_142955_bd213522-41da-4bba-ba25-a475f1b62d3a_min.webp',
        'collector'  => 'hf_20261022_142955_bd213522-41da-4bba-ba25-a475f1b62d3a_min.webp',
        'déco'       => 'hf_20261022_142955_bd213522-41da-4bba-ba25-a475f1b62d3a_min.webp',
        'deco'       => 'hf_20261022_142955_bd213522-41da-4bba-ba25-a475f1b62d3a_min.webp',
    ];
    $k = mb_strtolower(trim($badge));
    return isset($map[$k]) ? $cdn . $map[$k] : '';
}

/** URL de l'image finale d'un produit (même logique que deal_visual, sans HTML) :
 *  photo admin → photo modèle → photo catégorie → '' (tuile). Sert au sitemap images. */
function deal_resolved_image(array $d): string
{
    $img = trim((string) ($d['image'] ?? ''));
    if ($img !== '') { return preg_match('#^https?://#i', $img) ? $img : (BASE_URL . '/' . ltrim($img, '/')); }
    $p = deal_product_image((string) ($d['title'] ?? ($d['name'] ?? '')));
    if ($p !== '') { return $p; }
    return deal_cat_image((string) ($d['badge'] ?? ''));
}

function deal_visual(array $d): string
{
    $img = trim((string) ($d['image'] ?? ''));
    $alt = e((string) ($d['title'] ?? ($d['name'] ?? '')));
    // 1) Photo propre renseignée dans l'admin → prioritaire.
    if ($img !== '') {
        $src = preg_match('#^https?://#i', $img) ? $img : (BASE_URL . '/' . ltrim($img, '/'));
        return '<span class="deal-media"><img src="' . e($src) . '" alt="' . $alt . '" loading="lazy" decoding="async"'
            . ' onerror="var m=this.closest(\'.deal-media\'); if(m){m.classList.add(\'deal-media--ph\'); m.innerHTML=\'\';}"></span>';
    }
    // 2) Photo SPÉCIFIQUE au modèle (PS5 Slim ≠ PS5 Pro ≠ Xbox…) d'après le nom.
    $prodImg = deal_product_image((string) ($d['title'] ?? ($d['name'] ?? '')));
    if ($prodImg !== '') {
        return '<span class="deal-media"><img src="' . e($prodImg) . '" alt="' . $alt . '" loading="lazy" decoding="async"'
            . ' onerror="var m=this.closest(\'.deal-media\'); if(m){m.classList.add(\'deal-media--ph\'); m.innerHTML=\'\';}"></span>';
    }
    $badge = (string) ($d['badge'] ?? '');
    // 3) Sinon, la photo néon générée pour cette catégorie.
    $catImg = deal_cat_image($badge);
    if ($catImg !== '') {
        return '<span class="deal-media"><img src="' . e($catImg) . '" alt="' . $alt . '" loading="lazy" decoding="async"'
            . ' onerror="var m=this.closest(\'.deal-media\'); if(m){m.classList.add(\'deal-media--ph\'); m.innerHTML=\'\';}"></span>';
    }
    // 3) Dernier repli : tuile dégradée + icône.
    return '<span class="deal-media deal-media--ph">' . vhx_icon(deal_cat_icon($badge))
        . '<i class="deal-media__lbl">' . e($badge !== '' ? $badge : 'GTA 6') . '</i></span>';
}

/** Puce d'URGENCE « J-X avant GTA 6 » (conversion) — calcule le compte à rebours
 *  côté serveur, bascule en « c'est sorti » après le lancement. */
function launch_countdown_chip(): string
{
    $fr  = lang() === 'fr';
    $ts  = strtotime(RELEASE_DATE) ?: strtotime('2026-11-19');
    $now = time();
    if ($now >= $ts) {
        return '<span class="launch-chip launch-chip--out">🎉 ' . ($fr ? 'GTA 6 est SORTI !' : 'GTA 6 is OUT!') . '</span>';
    }
    $days = (int) ceil(($ts - $now) / 86400);
    $txt  = $fr
        ? '⏳ GTA 6 dans ' . $days . ' jour' . ($days > 1 ? 's' : '') . ' — prépare ton setup'
        : '⏳ GTA 6 in ' . $days . ' day' . ($days > 1 ? 's' : '') . ' — get your setup ready';
    return '<span class="launch-chip">' . e($txt) . '</span>';
}

/** Bandeau de réassurance (conversion) : paiement sécurisé, livraison, support.
 *  Rassure le visiteur avant l'achat → augmente le taux de conversion. */
function trust_row(): string
{
    $fr = lang() === 'fr';
    $items = $fr ? [
        ['🔒', 'Paiement 100% sécurisé'],
        ['⚡', 'Livraison immédiate par e-mail'],
        ['🌴', 'Éditions fan ViceHub X'],
        ['💬', 'Support réactif'],
    ] : [
        ['🔒', '100% secure payment'],
        ['⚡', 'Instant delivery by email'],
        ['🌴', 'ViceHub X fan editions'],
        ['💬', 'Responsive support'],
    ];
    $h = '<div class="trust-row">';
    foreach ($items as [$ic, $tx]) {
        $h .= '<span class="trust-item"><b aria-hidden="true">' . $ic . '</b> ' . e($tx) . '</span>';
    }
    return $h . '</div>';
}

/** Fil d'Ariane réutilisable (affichage visible + schema BreadcrumbList inline)
 *  pour les pages piliers/guides. $trail = [[label, href|''], …] ; le dernier
 *  élément (href vide) est la page courante. */
function breadcrumb_bar(array $trail): string
{
    if (!$trail) { return ''; }
    $items = [];
    $html  = '';
    $n     = count($trail);
    foreach ($trail as $i => $row) {
        $label = (string) ($row[0] ?? '');
        $href  = (string) ($row[1] ?? '');
        $isLast = ($i === $n - 1);
        if (!$isLast && $href !== '') {
            $html .= '<a href="' . e($href) . '">' . e($label) . '</a><span aria-hidden="true">›</span>';
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $label, 'item' => $href];
        } else {
            $html .= '<span class="breadcrumb__current">' . e($label) . '</span>';
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $label];
        }
    }
    $ld = json_encode(['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '<nav class="breadcrumb" aria-label="' . (lang() === 'fr' ? 'Fil d’Ariane' : 'Breadcrumb') . '">' . $html . '</nav>'
        . '<script type="application/ld+json">' . $ld . '</script>';
}

/** Bandeau de cross-sell « matériel GTA 6 » (affiliation) : incite à découvrir les
 *  bons plans depuis la boutique / une fiche produit. */
function gear_crosssell_banner(): string
{
    $fr = lang() === 'fr';
    return '<aside class="gear-banner glass">'
        . '<div class="gear-banner__txt">'
        . '<span class="art-cta__tag">🛒 ' . ($fr ? 'Matériel pour GTA 6' : 'GTA 6 gear') . '</span>'
        . '<h3>' . ($fr ? 'Prépare ton setup pour le 19 novembre' : 'Get your setup ready for November 19') . '</h3>'
        . '<p class="muted">' . ($fr ? 'Consoles, manettes, casques, SSD, écrans 4K et goodies Vice City — notre sélection.' : 'Consoles, controllers, headsets, SSDs, 4K screens and Vice City goodies — our pick.') . '</p>'
        . '</div>'
        . '<a class="btn btn--primary" href="' . e(with_lang(url('pages/deals.php'))) . '">' . ($fr ? 'Voir le matériel' : 'See the gear') . ' →</a>'
        . '</aside>';
}

/** Grille de cartes produits (affiliation) pour une/des catégorie(s) de badge.
 *  Réutilisée par les guides d'achat (SSD, manette, casque, écran…). */
function render_deal_picks(array $badges, int $limit = 6): string
{
    $badges = array_values(array_filter(array_map('strval', $badges), static fn ($b) => $b !== ''));
    if (!$badges) { return ''; }
    $in = implode(',', array_fill(0, count($badges), '?'));
    try {
        $st = db()->prepare("SELECT * FROM affiliate_links WHERE active=1 AND badge IN ($in) ORDER BY sort ASC, id ASC LIMIT " . max(1, (int) $limit));
        $st->execute($badges);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return ''; }
    if (!$rows) { return ''; }
    $fr = lang() === 'fr';
    $h = '<div class="cards" style="margin:1rem 0 1.4rem">';
    foreach ($rows as $d) {
        $h .= '<a class="deal glass reveal" href="' . e(amazon_url((string) $d['url'])) . '" rel="sponsored nofollow" target="_blank">'
            . deal_visual($d)
            . '<div class="deal-body">'
            . '<span class="tag">' . e((string) $d['platform']) . (!empty($d['badge']) ? ' · ' . e((string) $d['badge']) : '') . '</span>'
            . '<h3>' . e((string) $d['title']) . '</h3>'
            . '<p class="muted">' . e((string) $d['description']) . '</p>'
            . '<span class="btn btn--primary" style="align-self:flex-start">' . ($fr ? 'Voir le produit' : 'View product') . ' →</span>'
            . '</div></a>';
    }
    return $h . '</div>';
}

/**
 * Carte produit CONTEXTUELLE insérée dans l'article : choisit un produit Amazon
 * en rapport avec le SUJET de l'article (stockage, conduite, graphismes, audio…)
 * et l'affiche avec une vignette + bouton d'achat. Monétise chaque article de
 * façon pertinente. Repli : une console, puis n'importe quel produit actif.
 */
function article_deal_cta(array $article, string $hay = ''): string
{
    $fr  = lang() === 'fr';
    $hay = mb_strtolower($hay . ' ' . (string) ($article['title'] ?? ''));

    // Sujet de l'article → catégorie (badge) de produit la plus pertinente.
    $rules = [
        'Stockage' => ['storage', 'stockage', ' ssd', 'install size', 'espace', 'gigaoctet', ' go ', 'disque', 'mémoire', 'memory'],
        'Conduite' => ['driving', 'conduite', 'voiture', ' car ', 'vehicle', 'véhicule', 'physics', 'racing', 'course', 'volant', 'supercar', 'moto', 'bike'],
        'Écran'    => ['graphics', 'graphique', 'ray tracing', 'ray-tracing', 'resolution', 'résolution', '120hz', ' 4k', 'rage engine', 'visual', 'écran', 'screen'],
        'Audio'    => ['soundtrack', 'bande-son', 'bande son', 'music', 'musique', 'radio', ' son ', 'audio'],
        'Streaming'=> ['stream', 'streamer', 'twitch', 'youtube', 'creator', 'créateur'],
        'Manette'  => ['controller', 'manette', 'gameplay', 'combat', 'shooting', 'aim', 'fusillade', 'co-op', 'coop', 'multijoueur', 'multiplayer'],
        'VR'       => [' vr ', 'réalité virtuelle', 'virtual reality'],
        'Jeu'      => ['preorder', 'pre-order', 'précommande', 'edition', 'édition', 'acheter', ' buy ', 'prix', 'price'],
        'Console'  => ['ps5', 'playstation', 'xbox', 'console', 'hardware', 'specs', 'performance', 'next-gen', 'next gen'],
    ];
    $targets = [];
    foreach ($rules as $badge => $kws) {
        foreach ($kws as $kw) { if (str_contains($hay, $kw)) { $targets[] = $badge; break; } }
    }
    try {
        $p = null;
        foreach ($targets as $b) {
            $st = db()->prepare("SELECT * FROM affiliate_links WHERE active=1 AND badge=? ORDER BY RAND() LIMIT 1");
            $st->execute([$b]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if ($p) { break; }
        }
        if (!$p) {
            $p = db()->query("SELECT * FROM affiliate_links WHERE active=1 AND badge IN ('Console','Premium') ORDER BY RAND() LIMIT 1")->fetch(PDO::FETCH_ASSOC)
              ?: db()->query("SELECT * FROM affiliate_links WHERE active=1 ORDER BY RAND() LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) { return ''; }
    if (!$p) { return ''; }

    $buy      = amazon_url((string) $p['url']);
    $dealsUrl = with_lang(url('pages/deals.php'));
    return '<aside class="art-cta art-cta--deal">'
        . '<a class="art-cta__media" href="' . e($buy) . '" target="_blank" rel="sponsored nofollow noopener" aria-label="' . e((string) $p['title']) . '">'
        . deal_visual($p)
        . '<span class="art-cta__badge">' . e((string) ($p['badge'] ?: 'Amazon')) . '</span></a>'
        . '<div class="art-cta__body">'
        . '<span class="art-cta__tag">🛒 ' . ($fr ? 'Notre reco matériel pour GTA 6' : 'Our GTA 6 gear pick') . '</span>'
        . '<h3>' . e((string) $p['title']) . '</h3>'
        . '<p>' . e((string) $p['description']) . '</p>'
        . '<p style="margin:.1rem 0 .5rem">' . launch_countdown_chip() . '</p>'
        . '<div class="art-cta__btns">'
        . '<a class="btn btn--primary" href="' . e($buy) . '" target="_blank" rel="sponsored nofollow noopener">' . ($fr ? 'Voir sur Amazon' : 'View on Amazon') . ' ↗</a>'
        . '<a class="btn btn--ghost" href="' . e($dealsUrl) . '">' . ($fr ? 'Tout le matériel' : 'All the gear') . '</a>'
        . '</div></div></aside>';
}

function inject_internal_ads(string $html, array $article): string
{
    $paraCount = substr_count($html, '</p>');
    // Dossier GTA 6 (hub) tôt dans CHAQUE article → maillage interne fort vers /gta6
    // (ancre mot-clé). L'encart ne contient pas de </p> : $paraCount reste valide.
    $hub = article_hub_cta();
    if ($hub !== '' && $paraCount >= 1) {
        $html = inject_after_paragraph($html, min(1, $paraCount - 1), $hub);
    }
    if ($paraCount < 4) {
        // Article court : une reco produit Amazon CONTEXTUELLE (repli boutique).
        $deal = article_deal_cta($article, $html);
        return $html . ($deal !== '' ? $deal : article_shop_cta('full'));
    }
    // ~1 pub toutes les 4 paragraphes, borné entre 3 et 6, sans dépasser l'espace dispo.
    $n = max(3, min(6, (int) floor($paraCount / 4)));
    $n = min($n, max(1, $paraCount - 1));

    // Rotation Reco produit (Amazon, contextuelle) → Boutique → Forum → Blog.
    // Le produit Amazon arrive en 1er (position la plus haute) = visible tôt.
    $blocks = [];
    for ($i = 0; $i < $n; $i++) {
        $type = ['deal', 'shop', 'forum', 'blog'][$i % 4];
        $b = $type === 'deal' ? article_deal_cta($article, $html)
            : ($type === 'shop' ? article_shop_cta('full')
            : ($type === 'forum' ? article_forum_cta($article) : article_blog_cta($article)));
        if ($b === '') { $b = article_deal_cta($article, $html) ?: article_shop_cta('full'); }
        if ($b !== '') { $blocks[] = $b; }
    }
    if (!$blocks) { return $html; }

    // Positions réparties régulièrement.
    $step = max(2, (int) floor($paraCount / (count($blocks) + 1)));
    $positions = [];
    for ($i = 0; $i < count($blocks); $i++) {
        $positions[$i] = min($paraCount - 1, $step * ($i + 1));
    }
    // Insertion de la position la PLUS GRANDE à la plus petite (les blocs contiennent
    // des </p> ; injecter en descendant préserve les indices des positions plus petites).
    for ($i = count($blocks) - 1; $i >= 0; $i--) {
        $html = inject_after_paragraph($html, $positions[$i], $blocks[$i]);
    }
    return $html;
}

/** Thèmes de wallpapers (sous-catégories) avec libellés bilingues + emoji. */
function wallpaper_themes(): array
{
    return lang() === 'fr'
        ? ['pack' => '📦 Packs', 'voiture' => '🚗 Voiture', 'avion' => '✈️ Avion', 'ville' => '🌆 Ville', 'nuit' => '🌃 Nuit', 'fille' => '💃 Fille']
        : ['pack' => '📦 Bundles', 'voiture' => '🚗 Cars', 'avion' => '✈️ Planes', 'ville' => '🌆 City', 'nuit' => '🌃 Night', 'fille' => '💃 Girls'];
}

/** Produits mis en avant (page d'accueil). */
function get_featured_products(int $limit = 4): array
{
    $stmt = db()->prepare("SELECT * FROM products WHERE active = 1 AND featured = 1 ORDER BY sort ASC, id ASC LIMIT ?");
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_product_by_slug(string $slug): ?array
{
    $stmt = db()->prepare("SELECT * FROM products WHERE slug = ? AND active = 1 LIMIT 1");
    $stmt->execute([$slug]);
    return $stmt->fetch() ?: null;
}

/** Catégories de la boutique avec libellés bilingues. */
function product_categories(): array
{
    return lang() === 'fr'
        ? ['poster' => 'Affiches', 'wallpaper' => 'Wallpapers', 'game' => 'Jeux', 'console' => 'Consoles', 'apparel' => 'Vêtements', 'accessory' => 'Accessoires', 'collectible' => 'Collectors']
        : ['poster' => 'Posters', 'wallpaper' => 'Wallpapers', 'game' => 'Games', 'console' => 'Consoles', 'apparel' => 'Apparel', 'accessory' => 'Accessories', 'collectible' => 'Collectibles'];
}

/** Prix formaté (ex. « 24,90 € »). */
function price_html($price, string $currency = 'EUR'): string
{
    if ($price === null || $price === '') {
        return '';
    }
    $symbols = ['EUR' => '€', 'USD' => '$', 'GBP' => '£'];
    $sym = $symbols[$currency] ?? $currency;
    $val = number_format((float) $price, 2, lang() === 'fr' ? ',' : '.', lang() === 'fr' ? ' ' : ',');
    return lang() === 'fr' ? $val . ' ' . $sym : $sym . $val;
}

/* ------------------------------------------------------------------ */
/*  Stripe (paiement direct des produits ViceHub)                      */
/* ------------------------------------------------------------------ */
function shop_currency(): string
{
    return strtoupper((string) (get_setting('shop_currency', 'EUR') ?: 'EUR'));
}
/**
 * Devise affichée/encaissée selon l'audience :
 *   francophones (fr) → EUR (5 €) · anglophones & autres (en) → USD (5 $).
 * Même montant, devise différente. Surchargeable via le réglage 'shop_currency_en'.
 */
function active_currency(): string
{
    if (lang() === 'fr') {
        return 'EUR';
    }
    return strtoupper((string) (get_setting('shop_currency_en', 'USD') ?: 'USD'));
}
function stripe_secret(): string
{
    return (string) (getenv('STRIPE_SECRET_KEY') ?: get_setting('stripe_secret_key', ''));
}
function stripe_pk(): string
{
    return (string) (getenv('STRIPE_PUBLISHABLE_KEY') ?: get_setting('stripe_publishable_key', ''));
}
function stripe_webhook_secret(): string
{
    return (string) (getenv('STRIPE_WEBHOOK_SECRET') ?: get_setting('stripe_webhook_secret', ''));
}
/** Le paiement direct est-il configuré ? */
function stripe_enabled(): bool
{
    $sk = stripe_secret();
    return $sk !== '' && str_starts_with($sk, 'sk_');
}
/** Appel REST minimal à l'API Stripe (sans SDK, via cURL). */
function stripe_api(string $method, string $path, array $params = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL est requis pour Stripe.');
    }
    $ch = curl_init('https://api.stripe.com/v1/' . ltrim($path, '/'));
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . stripe_secret()],
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_TIMEOUT        => 25,
    ];
    if ($params) {
        $opts[CURLOPT_POSTFIELDS] = http_build_query($params); // notation imbriquée OK
    }
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Connexion à Stripe impossible : ' . $err);
    }
    $data = json_decode((string) $raw, true) ?: [];
    if ($code >= 400) {
        throw new RuntimeException($data['error']['message'] ?? ('Erreur Stripe (' . $code . ')'));
    }
    return $data;
}

/* ------------------------------------------------------------------ */
/*  Panier (session)                                                   */
/* ------------------------------------------------------------------ */
function cart_get(): array
{
    return (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) ? $_SESSION['cart'] : [];
}
function cart_set(array $cart): void
{
    $_SESSION['cart'] = $cart;
}
function cart_clear(): void
{
    unset($_SESSION['cart']);
}
function cart_count(): int
{
    return (int) array_sum(cart_get());
}
/** Lignes du panier hydratées (produits Stripe actifs uniquement). */
function cart_lines(): array
{
    $cart = cart_get();
    if (!$cart) {
        return [];
    }
    $ids = array_map('intval', array_keys($cart));
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("SELECT * FROM products WHERE id IN ($in) AND active = 1 AND sale_type = 'stripe'");
    $stmt->execute($ids);
    $lines = [];
    foreach ($stmt->fetchAll() as $p) {
        $qty = max(1, (int) ($cart[$p['id']] ?? 1));
        $p['qty'] = $qty;
        $p['line_total'] = (float) $p['price'] * $qty;
        $lines[] = $p;
    }
    return $lines;
}
function cart_total(): float
{
    $t = 0.0;
    foreach (cart_lines() as $l) {
        $t += $l['line_total'];
    }
    return $t;
}

/**
 * Ajoute le tag d'affiliation Amazon (réglage 'amazon_tag') à un lien Amazon,
 * pour que chaque vente génère une commission. Sans effet sur les liens non-Amazon
 * ou déjà tagués. Prépare le site à monétiser via Amazon Partenaires.
 */
function amazon_url(string $url): string
{
    $url = trim($url);
    if ($url === '' || !preg_match('#(^|//|\.)amazon\.[a-z.]+#i', $url)) {
        return $url;
    }
    $tag = trim((string) get_setting('amazon_tag', ''));
    if ($tag === '' || preg_match('/[?&]tag=/i', $url)) {
        return $url;
    }
    return $url . (strpos($url, '?') !== false ? '&' : '?') . 'tag=' . rawurlencode($tag);
}

/** Bouton d'achat contextuel : panier Stripe (produit direct) ou lien revendeur (Amazon). */
function product_buy_button(array $p, bool $small = true): string
{
    $cls = 'btn btn--primary product__buy' . ($small ? '' : ' btn--lg');
    if (($p['sale_type'] ?? 'external') === 'stripe') {
        return '<form method="post" action="' . e(with_lang(url('pages/cart.php'))) . '" class="add-cart-form">'
            . csrf_field()
            . '<input type="hidden" name="action" value="add">'
            . '<input type="hidden" name="id" value="' . (int) $p['id'] . '">'
            . '<button class="' . $cls . '" type="submit">🛒 ' . e(t('add_to_cart')) . '</button>'
            . '</form>';
    }
    $merchant = !empty($p['merchant']) ? ' · ' . e($p['merchant']) : '';
    return '<a class="' . $cls . '" href="' . e(amazon_url((string) ($p['url'] ?? '#'))) . '" target="_blank" rel="sponsored nofollow noopener">'
        . e(t('shop_buy')) . $merchant . ' ↗</a>';
}

/**
 * Réglages : TOUTE la table est chargée en 1 seule requête par page, puis servie
 * depuis la mémoire (avant : 1 requête SQL par appel, des dizaines par page →
 * temps de réponse serveur gonflé). set_setting() met le cache à jour.
 */
function &vhx_settings_cache(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = ['v' => [], 'big' => [], 'ok' => false];
        try {
            // 1 requête : valeurs des petits réglages + NOMS des gros (file de briefs IA…),
            // ces derniers étant lus à la demande par get_setting().
            $rows = db()->query(
                'SELECT `key`, CASE WHEN CHAR_LENGTH(value) > 2048 THEN NULL ELSE value END AS v,
                        (CHAR_LENGTH(value) > 2048) AS big
                 FROM settings'
            )->fetchAll(PDO::FETCH_NUM);
            foreach ($rows as $r) {
                if ((int) $r[2] === 1) { $cache['big'][(string) $r[0]] = true; }
                else { $cache['v'][(string) $r[0]] = $r[1]; }
            }
            $cache['ok'] = true;
        } catch (Throwable $e) {
            // préchargement impossible → get_setting() lira chaque clé en base
        }
    }
    return $cache;
}

function get_setting(string $key, ?string $default = null): ?string
{
    $c = &vhx_settings_cache();
    // Lecture FRAÎCHE en base : tâches de fond (verrous/compteurs partagés entre
    // processus), gros réglages non préchargés, ou préchargement en échec.
    $fresh = PHP_SAPI === 'cli' || defined('VHX_BG') || ignore_user_abort()
        || isset($c['big'][$key]) || !$c['ok'];
    if ($fresh) {
        $stmt = db()->prepare('SELECT value FROM settings WHERE `key` = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        return $row['value'] ?? $default;
    }
    return array_key_exists($key, $c['v']) ? ($c['v'][$key] ?? $default) : $default;
}

/** Enregistre/écrase un réglage. */
function set_setting(string $key, string $value): void
{
    $stmt = db()->prepare(
        'INSERT INTO settings (`key`, value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value)'
    );
    $stmt->execute([$key, $value]);
    $c = &vhx_settings_cache();
    if (strlen($value) > 2048) { $c['big'][$key] = true; unset($c['v'][$key]); }
    else { $c['v'][$key] = $value; unset($c['big'][$key]); }
}

/**
 * Table de redirections 301 (consolidation anti-cannibalisation : plusieurs
 * articles proches → 1 article maître). Créée à la demande côté admin.
 */
function redirects_ensure_table(): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS redirects (
                from_slug  VARCHAR(220) PRIMARY KEY,
                to_slug    VARCHAR(220) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB"
        );
    } catch (Throwable $e) {
        // Table déjà présente ou droits DDL limités.
    }
}

/**
 * Slug maître vers lequel rediriger (301) un slug d'article consolidé, ou ''.
 * Sur le chemin de lecture on NE crée PAS la table (juste un SELECT tolérant) :
 * si elle n'existe pas encore, aucune redirection.
 */
function redirect_target(string $slug): string
{
    if ($slug === '') { return ''; }
    try {
        $q = db()->prepare('SELECT to_slug FROM redirects WHERE from_slug = ? LIMIT 1');
        $q->execute([$slug]);
        return (string) ($q->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return ''; // table absente → pas de redirection
    }
}

/**
 * Garantit les colonnes SEO dédiées `meta_title` / `meta_description` sur `articles`
 * (titre & meta rédigés pour le CTR, distincts du H1/extrait). Best-effort, une fois.
 */
function article_ensure_seo_cols(): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $n = (int) db()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'articles'
               AND COLUMN_NAME IN ('meta_title', 'meta_description')"
        )->fetchColumn();
        if ($n < 2) {
            try { db()->exec("ALTER TABLE articles ADD COLUMN meta_title VARCHAR(90) DEFAULT NULL"); } catch (Throwable $e) {}
            try { db()->exec("ALTER TABLE articles ADD COLUMN meta_description VARCHAR(200) DEFAULT NULL"); } catch (Throwable $e) {}
        }
    } catch (Throwable $e) {
        // Colonnes déjà présentes ou droits DDL limités : on continue.
    }
}

/**
 * Profils sociaux publics du média (renseignés dans Admin → Réglages).
 * Sert à deux choses cruciales pour être reconnu comme ENTITÉ par Google
 * (et cité dans l'Aperçu IA) : le `sameAs` du schéma Organization + les
 * icônes du pied de page. Retourne un tableau clé => [label, url, icon].
 * Les profils vides sont ignorés.
 */
function social_profiles(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $defs = [
        'instagram' => ['Instagram', '📸'],
        'tiktok'    => ['TikTok', '♪'],
        'youtube'   => ['YouTube', '▶'],
        'x'         => ['X / Twitter', '𝕏'],
        'facebook'  => ['Facebook', 'f'],
        'discord'   => ['Discord', '💬'],
    ];
    $out = [];
    foreach ($defs as $key => [$label, $icon]) {
        $url = trim((string) get_setting('profile_' . $key, ''));
        if ($url !== '') {
            $out[$key] = ['label' => $label, 'url' => $url, 'icon' => $icon];
        }
    }
    return $cache = $out;
}

/**
 * Retire les hashtags « attrape-vues » (#fyp, #foryou, #viral, #trending,
 * #gamingcommunity, #gtafans…) de n'importe quelle légende. TikTok/Instagram
 * les traitent comme de la manipulation de reach et BRIDENT la publication
 * (« non éligible au fil Pour Toi »). Filet de sécurité appliqué à TOUTES les
 * légendes (IA, saisie manuelle, repli), pour que ça ne se reproduise plus.
 */
function strip_reach_bait_tags(string $text): string
{
    static $banned = [
        'fyp', 'fypage', 'fypp', 'foryou', 'foryoupage', 'fypviral', 'pourtoi', 'pourtoipage',
        'viral', 'viralvideo', 'viralvideos', 'viralpost', 'viralreels', 'viraltiktok', 'goviral', 'makethisviral',
        'trending', 'trend', 'trendingnow', 'blowup', 'blowthisup', 'blewup', 'xyzbca', 'xyz',
        'explore', 'explorepage', 'reelsviral', 'reelitfeelit',
        'gamingcommunity', 'gtafans', 'gtacommunity', 'gta6community', 'likeforlike', 'followme', 'follow4follow', 'l4l', 'f4f',
    ];
    $out = preg_replace_callback('/#([\p{L}0-9_]+)/u', static function ($m) use ($banned) {
        return in_array(mb_strtolower($m[1]), $banned, true) ? '' : $m[0];
    }, $text);
    if ($out === null) { return trim($text); } // regex en échec : on ne casse rien
    // Nettoie les espaces / lignes vides laissés par les suppressions.
    $out = preg_replace('/[ \t]{2,}/', ' ', $out);
    $out = preg_replace('/[ \t]+(\R)/u', '$1', $out);
    $out = preg_replace('/\R{3,}/u', "\n\n", $out);
    return trim((string) $out);
}

/**
 * « Cron gratuit » déclenché par le TRAFIC : sur une visite de page publique,
 * si assez de temps s'est écoulé (throttle), on renvoie D'ABORD la page au
 * visiteur (litespeed/fastcgi_finish_request), PUIS on publie en arrière-plan
 * sur Facebook / Instagram / TikTok. Aucun ralentissement pour le visiteur, et
 * pas besoin de configurer un cron externe. (Le cron externe reste possible en
 * renfort pour les périodes sans trafic.)
 */
function vhx_auto_heartbeat(): void
{
    if (PHP_SAPI === 'cli') { return; }

    // Throttle : au plus une fois toutes les ~10 min (verrou en base).
    try {
        $last = (int) get_setting('vhx_hb', '0');
        if (time() - $last < 600) { return; }
        set_setting('vhx_hb', (string) time());
    } catch (Throwable $e) {
        return;
    }

    // Avec détachement (LiteSpeed/FPM) : gros budget, AUCUN impact visiteur.
    // Sans détachement : petit budget en fin de script (poste 1-2 éléments) —
    // impact minime, une seule fois toutes les 10 min. Ainsi l'auto-publication
    // fonctionne même si l'hébergement n'expose pas *_finish_request().
    $canDetach = function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
    $budget    = $canDetach ? 25 : 9;

    register_shutdown_function(static function () use ($canDetach, $budget): void {
        // Envoie D'ABORD la page au visiteur (vide le tampon de sortie) — sinon on
        // risque une page blanche quand on détache la connexion.
        while (ob_get_level() > 0) { @ob_end_flush(); }
        @flush();
        if ($canDetach) {
            if (function_exists('litespeed_finish_request')) { @litespeed_finish_request(); }
            elseif (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        // Tâches de fond : réglages relus en base (verrous partagés entre processus).
        if (!defined('VHX_BG')) { define('VHX_BG', true); }
        try {
            if (defined('ROOT_PATH')) {
                if (is_file(ROOT_PATH . '/includes/ai.php'))     { require_once ROOT_PATH . '/includes/ai.php'; }
                // GÉNÈRE les articles en file (réécritures veille manuelles + auto) : sans
                // ceci, les briefs restent bloqués en file si shell_exec ET le cron sont
                // absents (hébergement mutualisé) → les articles semblent « perdus ». Le
                // trafic du site suffit désormais à les générer (verrou anti-double + budget).
                // Mode noyau SEO : appliqué une seule fois, automatiquement, après le déploiement
                // (avant toute publication : il met aussi en pause la production automatique).
                if (function_exists('prune_core_autorun')) { prune_core_autorun(); }
                if (function_exists('ai_drain_queue')) { ai_drain_queue($budget); }
                if (is_file(ROOT_PATH . '/includes/social.php')) { require_once ROOT_PATH . '/includes/social.php'; }
                // Garde le jeton Meta en vie tout seul (ré-étend avant expiration).
                if (function_exists('social_token_autorenew')) { social_token_autorenew(); }
                if (function_exists('social_any_ready') && social_any_ready()) { social_drain($budget); }
                if (is_file(ROOT_PATH . '/includes/tiktok.php')) {
                    require_once ROOT_PATH . '/includes/tiktok.php';
                    if (function_exists('tiktok_ready') && tiktok_ready()) { tiktok_drain($budget); }
                }
                // Veille concurrents : récupère les nouveaux articles GTA 6 et (si activé)
                // lance automatiquement NOTRE version. Auto-throttlé (~30 min).
                if (is_file(ROOT_PATH . '/includes/veille.php')) {
                    require_once ROOT_PATH . '/includes/veille.php';
                    if (function_exists('veille_auto_tick')) { veille_auto_tick(); }
                }
            }
        } catch (Throwable $e) {
            // silencieux : ne jamais casser une page publique
        }
    });
}

/* ================================================================== */
/*  Date de sortie & compte à rebours                                 */
/* ================================================================== */

/**
 * Maillage interne automatique : transforme certaines expressions-clés du corps
 * d'un article en liens vers les pages piliers (GTA 6, carte, persos, boutique…).
 * Sûr (hrefs contrôlés), appliqué après strip_tags. Une fois par expression et
 * par article, hors titres/liens existants, plafonné pour rester naturel.
 */
function internal_autolink(string $html): string
{
    // Dictionnaire indexé par langue : sans jeu EN, aucun lien interne n'était injecté
    // sur les articles anglais (clusters EN orphelins). Cache par langue (1 build/req).
    static $cache = [];
    $__lc = lang();
    if (!isset($cache[$__lc])) {
        $defs = $__lc === 'en' ? [
            'Lucia Caminos'     => 'pages/characters.php',
            'Jason Duval'       => 'pages/characters.php',
            'Jason and Lucia'   => 'pages/characters.php',
            'Mount Kalaga'      => 'pages/map.php',
            'Port Gellhorn'     => 'pages/map.php',
            'Leonida map'       => 'pages/map.php',
            'state of Leonida'  => 'pages/map.php',
            'Vintage Vice City' => 'pages/gta-6-prix-editions.php',
            'Ultimate edition'  => 'pages/gta-6-prix-editions.php',
            'Standard edition'  => 'pages/gta-6-prix-editions.php',
            'release date'      => 'pages/gta-6-date-de-sortie.php',
            'launch day'        => 'pages/gta-6-launch-live.php',
            'pre-order'         => 'pages/gta-6-prix-editions.php',
            'wallpapers'        => 'pages/fonds-ecran-gta6.php',
            'best gear'         => 'pages/deals.php',
            'accessories'       => 'pages/deals.php',
            'SSD'               => 'pages/gta-6-meilleur-ssd.php',
            'best controller'   => 'pages/gta-6-meilleure-manette.php',
            'RAGE engine'       => 'pages/gta-6-rage-engine.php',
            'RAGE Engine'       => 'pages/gta-6-rage-engine.php',
            'headset'           => 'pages/gta-6-meilleur-casque.php',
            'GTA 5'             => 'pages/gta6-vs-gta5.php',
            'GTA V'             => 'pages/gta6-vs-gta5.php',
            'Leonida'           => 'pages/map.php',
            'Vice City'         => 'pages/map.php',
            'vehicles'          => 'pages/vehicles.php',
            'shop'              => 'pages/shop.php',
        ] : [
            'Lucia Caminos'     => 'pages/characters.php',
            'Jason Duval'       => 'pages/characters.php',
            'Jason et Lucia'    => 'pages/characters.php',
            'Mount Kalaga'      => 'pages/map.php',
            'Port Gellhorn'     => 'pages/map.php',
            'carte de Leonida'  => 'pages/map.php',
            'État de Leonida'   => 'pages/map.php',
            'Vintage Vice City' => 'pages/gta-6-prix-editions.php',
            'édition Ultimate'  => 'pages/gta-6-prix-editions.php',
            'édition Standard'  => 'pages/gta-6-prix-editions.php',
            'date de sortie'    => 'pages/gta-6-date-de-sortie.php',
            'jour de la sortie' => 'pages/gta-6-launch-live.php',
            'précommande'       => 'pages/gta-6-prix-editions.php',
            'fonds d’écran'     => 'pages/fonds-ecran-gta6.php',
            'matériel'          => 'pages/deals.php',
            'accessoires'       => 'pages/deals.php',
            'SSD'               => 'pages/gta-6-meilleur-ssd.php',
            'meilleure manette' => 'pages/gta-6-meilleure-manette.php',
            'RAGE Engine'       => 'pages/gta-6-rage-engine.php',
            'casque gaming'     => 'pages/gta-6-meilleur-casque.php',
            'GTA 5'             => 'pages/gta6-vs-gta5.php',
            'GTA V'             => 'pages/gta6-vs-gta5.php',
            'Leonida'           => 'pages/map.php',
            'Vice City'         => 'pages/map.php',
            'véhicules'         => 'pages/vehicles.php',
            'boutique'          => 'pages/shop.php',
        ];
        // Plus longue expression d'abord (évite de capter « Leonida » avant « État de Leonida »).
        uksort($defs, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $cache[$__lc] = $defs;
    }
    $defs = $cache[$__lc];

    $segments = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $store = [];
    $usedPage = [];       // une page liée au plus 2 fois / article
    $usedPhrase = [];     // une expression au plus 1 fois / article
    $total = 0; $maxTotal = 6; $skip = 0;

    foreach ($segments as $idx => $seg) {
        if ($seg === '') {
            continue;
        }
        if ($seg[0] === '<') {
            if (preg_match('~^<\s*(h[1-6]|a|aside|blockquote)\b~i', $seg)) {
                $skip++;
            } elseif (preg_match('~^<\s*/\s*(h[1-6]|a|aside|blockquote)\b~i', $seg) && $skip > 0) {
                $skip--;
            }
            continue;
        }
        if ($skip > 0 || $total >= $maxTotal) {
            continue;
        }
        foreach ($defs as $phrase => $page) {
            if ($total >= $maxTotal) {
                break;
            }
            if (isset($usedPhrase[$phrase]) || ($usedPage[$page] ?? 0) >= 2) {
                continue;
            }
            $pat = '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u';
            $cnt = 0;
            $seg = preg_replace_callback($pat, static function ($m) use ($page, &$store) {
                $token = "\x01" . count($store) . "\x01";
                $store[$token] = '<a href="' . e(with_lang(url($page))) . '">' . $m[0] . '</a>';
                return $token;
            }, $seg, 1, $cnt);
            if ($cnt > 0) {
                $usedPhrase[$phrase] = true;
                $usedPage[$page] = ($usedPage[$page] ?? 0) + 1;
                $total += $cnt;
            }
        }
        $segments[$idx] = $seg;
    }

    $out = implode('', $segments);
    return $store ? strtr($out, $store) : $out;
}

/** Date de sortie GTA VI (surchargée par le réglage release_date). */
function release_date(): string
{
    return get_setting('release_date', RELEASE_DATE) ?: RELEASE_DATE;
}

/** Date de sortie formatée et localisée (ex. "Disponible le 19 novembre 2026"). */
function release_human(): string
{
    $ts = strtotime(release_date());
    if (!$ts) {
        return '';
    }
    $d = (int) date('j', $ts);
    $m = (int) date('n', $ts);
    $y = date('Y', $ts);
    $fr = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    $en = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    return lang() === 'fr'
        ? "Disponible le {$d} {$fr[$m]} {$y}"
        : "Coming {$en[$m]} {$d}, {$y}";
}

/* ================================================================== */
/*  Publicité / Google AdSense                                        */
/* ================================================================== */

/** Identifiant client AdSense (ca-pub-...) ou null. */
function adsense_client(): ?string
{
    $c = trim((string) get_setting('adsense_client', ''));
    return $c !== '' ? $c : null;
}

/**
 * Emplacement publicitaire. Affiche le bloc AdSense uniquement si configuré
 * (client + slot). Sinon : rien (aucune zone "réservée" visible).
 */
function ad_slot(string $slotId = '', string $label = 'Publicité'): string
{
    $client = adsense_client();
    if (!$client || $slotId === '') {
        return ''; // pas de pub configurée → on n'affiche rien
    }
    return '<div class="ad-slot"><ins class="adsbygoogle" style="display:block"'
        . ' data-ad-client="' . e($client) . '"'
        . ' data-ad-slot="' . e($slotId) . '"'
        . ' data-ad-format="auto" data-full-width-responsive="true"></ins>'
        . '<script>(adsbygoogle = window.adsbygoogle || []).push({});</script></div>';
}

/* ================================================================== */
/*  Niveaux d'importance (Trailer Lab)                                */
/* ================================================================== */

function importance_label(int $level): string
{
    $map = lang() === 'fr'
        ? [1 => 'Mineur', 2 => 'Notable', 3 => 'Important', 4 => 'Majeur', 5 => 'Critique']
        : [1 => 'Minor', 2 => 'Notable', 3 => 'Important', 4 => 'Major', 5 => 'Critical'];
    return $map[$level] ?? (string) $level;
}

/* ================================================================== */
/*  Médias de carte (vraie image + repli)                             */
/* ================================================================== */

/**
 * Clé IndexNow (générée une fois, stockée en base). Sert à prévenir Bing/Yandex
 * instantanément quand un article est publié → indexation en minutes, pas en jours.
 */
function indexnow_key(): string
{
    $k = (string) get_setting('indexnow_key', '');
    if (!preg_match('/^[a-f0-9]{32}$/', $k)) {
        $k = bin2hex(random_bytes(16));
        set_setting('indexnow_key', $k);
    }
    return $k;
}

/**
 * Prévient les moteurs (IndexNow : Bing, Yandex, DuckDuckGo, Ecosia…) qu'une ou
 * plusieurs URLs viennent d'être publiées/mises à jour. Best-effort, non bloquant.
 */
function indexnow_ping(array $urls): void
{
    $urls = array_values(array_filter(array_map('strval', $urls), static fn($u) => $u !== ''));
    if (!$urls || !function_exists('curl_init')) { return; }
    $base = defined('BASE_URL') && BASE_URL !== '' ? rtrim(BASE_URL, '/') : '';
    $host = (string) parse_url($base, PHP_URL_HOST);
    if ($base === '' || $host === '') { return; }
    $key = indexnow_key();
    $payload = json_encode([
        'host'        => $host,
        'key'         => $key,
        'keyLocation' => $base . '/' . $key . '.txt',
        'urlList'     => array_slice($urls, 0, 100),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ch = curl_init('https://api.indexnow.org/indexnow');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
        CURLOPT_POSTFIELDS     => $payload,
    ]);
    @curl_exec($ch);
    @curl_close($ch);
}

/** Petit GET HTTP (curl si dispo, sinon file_get_contents). */
function http_get(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
        $data = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($data !== false && $code < 400) {
            return (string) $data;
        }
    }
    if (ini_get('allow_url_fopen')) {
        $data = @file_get_contents($url);
        if ($data !== false) {
            return $data;
        }
    }
    return null;
}

/**
 * Chemin local du fichier propre d'un wallpaper. S'il est absent, on tente de
 * le télécharger depuis le CDN (config/wallpapers.php) et de le mettre en cache.
 */
function wallpaper_path(string $name): ?string
{
    $name = preg_replace('/[^a-z0-9_-]/i', '', $name);
    if ($name === '') {
        return null;
    }
    foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) {
        $p = ROOT_PATH . '/storage/wallpapers/' . $name . '.' . $ext;
        if (is_file($p)) {
            return $p;
        }
    }
    // Amorçage depuis le CDN
    static $sources = null;
    if ($sources === null) {
        $f = ROOT_PATH . '/config/wallpapers.php';
        $sources = is_file($f) ? (require $f) : [];
    }
    $src = $sources[$name] ?? '';
    if ($src !== '') {
        $data = http_get($src);
        if ($data !== null && strlen($data) > 1000) {
            $dest = ROOT_PATH . '/storage/wallpapers/' . $name . '.png';
            if (is_dir(dirname($dest)) && is_writable(dirname($dest)) && @file_put_contents($dest, $data) !== false) {
                return $dest;
            }
        }
    }
    return null;
}

/** URL CDN d'un visuel à partir de son nom de fichier (ou '' si inconnu). */
function cdn_url(string $filename): string
{
    static $map = null;
    if ($map === null) {
        $f = ROOT_PATH . '/config/cdn_map.php';
        $map = is_file($f) ? (require $f) : [];
    }
    return $map[$filename] ?? '';
}

/**
 * Icône SVG néon de section (remplace les emojis d'« eyebrow » par un jeu cohérent
 * façon synthwave/GTA). Hérite de la couleur du texte (currentColor) → s'accorde à
 * la teinte de l'eyebrow. Usage : <?= vhx_icon('map') ?>
 */
function vhx_icon(string $name, string $class = ''): string
{
    static $p = null;
    if ($p === null) {
        $p = [
            'controller' => '<rect x="3" y="8" width="18" height="9" rx="4.2"/><line x1="7.2" y1="12.5" x2="9.2" y2="12.5"/><line x1="8.2" y1="11.5" x2="8.2" y2="13.5"/><circle cx="15.4" cy="12" r=".9"/><circle cx="17.4" cy="14" r=".9"/>',
            'palm'       => '<path d="M12 21c0-5 .2-8 .3-9"/><path d="M12.3 12C10 8.5 6 8.3 3.5 10.3 7 9 10 10 12.3 12Zm0 0C14.6 8.5 18.6 8.3 21 10.3 17.6 9 14.6 10 12.3 12Zm0 0C11 8.4 12.6 4.7 15.8 3.6 13.4 5.6 12.6 9 12.3 12Zm0 0C11 8.4 9.4 4.7 6.2 3.6 8.6 5.6 11.4 9 12.3 12Z"/>',
            'news'       => '<path d="M4 6h12v13H6a2 2 0 0 1-2-2Z"/><path d="M16 9h4v8a2 2 0 0 1-2 2"/><line x1="7" y1="9.5" x2="13" y2="9.5"/><line x1="7" y1="13" x2="13" y2="13"/><line x1="7" y1="16" x2="10.5" y2="16"/>',
            'book'       => '<path d="M5 4.5h9a2 2 0 0 1 2 2V20H7a2 2 0 0 1-2-2Z"/><path d="M16 6.5h3V20H7"/>',
            'flask'      => '<path d="M10 3h4"/><path d="M11 3.5v5.5l-4.6 7.4A2 2 0 0 0 8.1 19h7.8a2 2 0 0 0 1.7-2.6L13 9V3.5"/><line x1="8.8" y1="14" x2="15.2" y2="14"/>',
            'play'       => '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M10 9.2 15 12l-5 2.8Z"/>',
            'map'        => '<path d="m9 4-5 2v14l5-2 6 2 5-2V4l-5 2-6-2Z"/><line x1="9" y1="4" x2="9" y2="18"/><line x1="15" y1="6" x2="15" y2="20"/>',
            'user'       => '<circle cx="12" cy="8" r="3.6"/><path d="M5 20a7 7 0 0 1 14 0"/>',
            'car'        => '<path d="M4 13 6 8a3 3 0 0 1 2.8-2h6.4A3 3 0 0 1 18 8l2 5"/><path d="M3.5 13h17v4h-17z"/><circle cx="7.5" cy="17.5" r="1.6"/><circle cx="16.5" cy="17.5" r="1.6"/>',
            'bag'        => '<path d="M6.5 8h11l-1 11.5H7.5Z"/><path d="M9.2 8a2.8 2.8 0 0 1 5.6 0"/>',
            'monitor'    => '<rect x="3" y="4.5" width="18" height="12" rx="2.2"/><line x1="9" y1="20" x2="15" y2="20"/><line x1="12" y1="16.5" x2="12" y2="20"/>',
            'chat'       => '<path d="M4.5 5.5h15v10h-9l-4 3.5v-3.5h-2Z"/>',
            'pen'        => '<path d="M4 20h4L18.5 9.5 14.5 5.5 4 16Z"/><line x1="13.5" y1="6.5" x2="17.5" y2="10.5"/>',
            'image'      => '<rect x="3.5" y="5" width="17" height="14" rx="2.2"/><circle cx="9" cy="10" r="1.6"/><path d="m5 18 5-4.5 3.5 3 2.5-2 4 3.5"/>',
            'trophy'     => '<path d="M7 4.5h10v3.5a5 5 0 0 1-10 0Z"/><path d="M7 6.5H4v1a3 3 0 0 0 3 3M17 6.5h3v1a3 3 0 0 1-3 3"/><line x1="12" y1="13" x2="12" y2="16.5"/><path d="M8.5 19.5h7"/>',
            'folder'     => '<path d="M3.5 6.5h5.5l2 2h9.5v10h-17Z"/>',
            'tag'        => '<path d="M4 12.5 12 4.5h6.5V11l-8 8Z"/><circle cx="15" cy="9" r="1.3"/>',
            'dice'       => '<rect x="4.5" y="4.5" width="15" height="15" rx="3.2"/><circle cx="9" cy="9" r="1.1"/><circle cx="15" cy="15" r="1.1"/><circle cx="12" cy="12" r="1.1"/>',
            'calendar'   => '<rect x="3.5" y="5.5" width="17" height="15" rx="2.2"/><line x1="3.5" y1="9.5" x2="20.5" y2="9.5"/><line x1="8" y1="3.5" x2="8" y2="6.5"/><line x1="16" y1="3.5" x2="16" y2="6.5"/>',
            'megaphone'  => '<path d="M4 10v4l11 4V6Z"/><path d="M15 8.5a4 4 0 0 1 0 7"/><path d="M6 14v3.5a1.5 1.5 0 0 0 3 0V15"/>',
            'chart'      => '<path d="M4 4v16h16"/><path d="m7 15 3.5-4 3 2.5 5-6"/>',
            'versus'     => '<path d="M4 5l6 6"/><path d="M10 13 4 19"/><path d="M20 5l-6 6"/><path d="m14 13 6 6"/>',
            'price'      => '<circle cx="12" cy="12" r="8.5"/><path d="M15.5 8.6A4.2 4.2 0 0 0 8 12a4.2 4.2 0 0 0 7.5 3.4"/><line x1="6.5" y1="11" x2="12.5" y2="11"/>',
            'live'       => '<circle cx="12" cy="12" r="3.2"/><path d="M6.5 6.5a8 8 0 0 0 0 11M17.5 6.5a8 8 0 0 1 0 11"/>',
        ];
    }
    $inner = $p[$name] ?? $p['news'];
    $cls = 'vhx-ico' . ($class !== '' ? ' ' . $class : '');
    return '<svg class="' . $cls . '" viewBox="0 0 24 24" aria-hidden="true">' . $inner . '</svg>';
}

/**
 * Source d'une image, en privilégiant une variante WebP STATIQUE locale (légère,
 * servie directement par le serveur web → ultra-rapide, sans PHP par image).
 * Ordre : WebP local → original local → variante _min.webp du CDN → original.
 * Les SVG, data: et /preview.php sont laissés tels quels.
 */
function img_src(?string $path): string
{
    $path = trim((string) $path);
    if ($path === '' || str_contains($path, '/preview.php') || str_contains($path, '/img.php') || str_starts_with($path, 'data:')) {
        return $path;
    }
    // URL distante → telle quelle (déjà servie par un CDN).
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    $rel = ltrim($path, '/');
    // 1) Variante WebP locale (statique, légère) — la plus rapide.
    if (preg_match('#\.(png|jpe?g)$#i', $rel)) {
        $webp = preg_replace('#\.(png|jpe?g)$#i', '.webp', $rel);
        if (is_file(ROOT_PATH . '/' . $webp)) {
            return BASE_URL . '/' . $webp;
        }
    }
    // 2) Fichier original local.
    if (is_file(ROOT_PATH . '/' . $rel)) {
        return $path;
    }
    // 3) Sinon, l'original du CDN (CloudFront, fiable et rapide). PAS de variante
    //    devinée (_min.webp) : elle n'existe pas toujours → requêtes en échec = lenteur.
    $cdn = cdn_url(basename($rel));
    return $cdn !== '' ? $cdn : $path;
}

/**
 * Variante WebP légère d'une image (chargement rapide).
 *  · CDN Higgsfield : « …_<id>.png » → « …_<id>_min.webp »
 *  · Fichier local  : « image.png » → « image.webp » s'il existe
 * Retourne '' si aucune variante n'est connue.
 */
function webp_variant(string $src): string
{
    if ($src === '') {
        return '';
    }
    // On NE devine PLUS de variante CDN (_min.webp) : elle n'existe pas toujours et
    // un <source> en 404 casse la balise <picture> (image vide). Seul le WebP LOCAL
    // (généré par optimize-images.php) est utilisé comme source WebP fiable.
    if (preg_match('#^https?://#i', $src)) {
        return '';
    }
    $rel = ltrim($src, '/');
    if (preg_match('/\.(png|jpe?g)$/i', $rel)) {
        $cand = preg_replace('/\.(png|jpe?g)$/i', '.webp', $rel);
        if (is_file(ROOT_PATH . '/' . $cand)) {
            return '/' . $cand;
        }
    }
    return '';
}

/** <picture> avec variante WebP légère + repli PNG/JPEG, pour une image locale ou CDN. */
function picture_html(string $img, string $alt = '', string $class = '', string $attrs = 'loading="lazy" decoding="async"'): string
{
    $src = img_src($img);
    if ($src === '') {
        return '';
    }
    $cls = $class !== '' ? ' class="' . e($class) . '"' : '';
    $tag = '<img' . $cls . ' src="' . e($src) . '" alt="' . e($alt) . '" ' . $attrs . '>';
    $webp = webp_variant($src);
    return $webp !== '' ? '<picture><source srcset="' . e($webp) . '" type="image/webp">' . $tag . '</picture>' : $tag;
}

/** Bloc média d'une carte : image réelle si dispo, sinon emoji sur dégradé. */
/**
 * Portrait IA d'un personnage (généré via Higgsfield, style Vice City néon).
 * Priorité au fichier LOCAL s'il a été rapatrié (fetch-character-images.php),
 * sinon l'image servie par le CDN. '' si le personnage n'a pas de portrait.
 */
function character_image(string $name): string
{
    $key = mb_strtolower(trim($name));
    $cdn = [
        'lucia'      => 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/hf_20260710_211644_aff2f239-80b7-48cf-bdee-3faf6271dc8a_min.webp',
        'jason'      => 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/hf_20260710_211647_99550546-15b5-42f2-abad-bce54c1be2a2_min.webp',
        'le maire'   => 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/hf_20260710_210421_0c3c9be9-cf79-491f-9dc9-efaf672aa214_min.webp',
        'dj solaris' => 'https://d8j0ntlcm91z4.cloudfront.net/user_3DO7HqDJu2i1Hy0ZwCkmP0PQX9E/hf_20260710_210423_d3a12ac6-212d-49bd-9692-a9859d2db0f7_min.webp',
    ];
    if (!isset($cdn[$key])) {
        return '';
    }
    $slug  = ['lucia' => 'lucia', 'jason' => 'jason', 'le maire' => 'le-maire', 'dj solaris' => 'dj-solaris'][$key] ?? '';
    $local = 'public/assets/img/characters/' . $slug . '.webp';
    if ($slug !== '' && is_file(ROOT_PATH . '/' . $local)) {
        return '/' . $local;
    }
    return $cdn[$key];
}

function media_html(?string $img, string $emoji, string $alt = ''): string
{
    $src = img_src($img);
    $alt = $alt !== '' ? $alt : 'Illustration GTA VI — ViceHub X';
    $out = '<div class="card__media"><span class="card__emoji" aria-hidden="true">' . $emoji . '</span>';
    if ($src !== '') {
        $img_tag = '<img class="card__img" src="' . e($src) . '" alt="' . e($alt)
            . '" loading="lazy" decoding="async" onerror="(this.closest(\'picture\')||this).remove()">';
        $webp = webp_variant($src);
        if ($webp !== '') {
            $out .= '<picture><source srcset="' . e($webp) . '" type="image/webp">' . $img_tag . '</picture>';
        } else {
            $out .= $img_tag;
        }
    }
    return $out . '</div>';
}

/** Indice de fiabilité (0-100) associé à un badge, pour la jauge Leaks Lab. */
function badge_reliability(?string $key): int
{
    return [
        'confirmed' => 100, 'official' => 100, 'probable' => 72,
        'analysis' => 58, 'leak' => 46, 'rumor' => 34, 'fake' => 6,
    ][$key] ?? 50;
}

/** Icône SVG inline pour un module (24x24, stroke currentColor). */
function os_icon(string $key): string
{
    $p = [
        'news'       => '<path d="M4 5h16v14H4z"/><path d="M8 9h8M8 13h8M8 17h5"/>',
        'map'        => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2-6-2z"/><path d="M9 4v14M15 6v14"/>',
        'trailer'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M10 9l5 3-5 3z"/>',
        'leaks'      => '<path d="M9 3h6M10 3v5l-4 9a2 2 0 0 0 2 3h8a2 2 0 0 0 2-3l-4-9V3"/>',
        'vehicles'   => '<path d="M3 13l2-5a2 2 0 0 1 2-1h10a2 2 0 0 1 2 1l2 5v5h-3M6 18H3v-5M6 18a2 2 0 1 0 4 0M18 18a2 2 0 1 0-4 0"/>',
        'characters' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'community'  => '<path d="M21 15a2 2 0 0 1-2 2H8l-4 4V5a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z"/>',
        'deals'      => '<path d="M3 8a2 2 0 0 1 2-2h9l7 7-7 7-9-9z"/><circle cx="8" cy="11" r="1.4"/>',
    ];
    $d = $p[$key] ?? '<circle cx="12" cy="12" r="9"/>';
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/** Miniature YouTube (maxres) pour un ID donné. */
function yt_thumb(string $id): string
{
    return 'https://i.ytimg.com/vi/' . rawurlencode($id) . '/maxresdefault.jpg';
}

/**
 * Bandeau « Weazel News » : fil d'actualité défilant, immersif (univers GTA / Vice City).
 * Mêle les vrais titres news aux gros titres satiriques de Leonida + horloge en direct.
 */
function weazel_ticker_html(): string
{
    $fr = lang() === 'fr';
    // Gros titres « in-universe » (satire façon GTA, indépendants du contenu réel)
    $flavor = $fr ? [
        'Météo Vice City : 35°C et 100 % de chances de braquage en fin de journée',
        'Bouchon monstre sur le pont de Leonida après un airboat égaré sur la voie rapide',
        'Le cours du dollar local s’effondre, les flamants roses entrent en panique',
        'Un alligator élu maire honoraire de Vice Beach à l’unanimité',
        'Course-poursuite en direct sur Ocean Drive : la police a perdu la trace',
        'Les radios de Leonida se disputent le tube de l’été',
        'Record battu au marché de nuit : les néons consomment plus que la ville',
    ] : [
        'Vice City weather: 95°F and a 100% chance of a heist by sundown',
        'Massive jam on the Leonida bridge after a stray airboat hits the freeway',
        'Local dollar crashes — the flamingos are officially panicking',
        'An alligator elected honorary mayor of Vice Beach by a landslide',
        'Live chase on Ocean Drive: police have lost the trail',
        'Leonida radio stations fight over the song of the summer',
        'Night market breaks records: the neon now outdraws the whole city',
    ];
    // Vrais titres récents (news) pour relier au contenu du site
    $real = [];
    foreach (get_articles(['category' => 'news', 'lang' => lang(), 'limit' => 6]) as $a) {
        $real[] = ['t' => $a['title'], 'u' => with_lang(url('pages/article.php?slug=' . urlencode($a['slug'])))];
    }
    // Construit la liste entrelacée
    $items = [];
    $max = max(count($flavor), count($real));
    for ($i = 0; $i < $max; $i++) {
        if (isset($real[$i])) {
            $items[] = '<a class="wz-item" href="' . e($real[$i]['u']) . '"><span class="wz-dot"></span>' . e($real[$i]['t']) . '</a>';
        }
        if (isset($flavor[$i])) {
            $items[] = '<span class="wz-item wz-item--flavor"><span class="wz-dot"></span>' . e($flavor[$i]) . '</span>';
        }
    }
    if (!$items) {
        return '';
    }
    $track = implode('', $items);
    $live  = $fr ? 'EN DIRECT' : 'LIVE';
    $brand = $fr ? 'WEAZEL NEWS' : 'WEAZEL NEWS';
    // Le ruban est dupliqué pour un défilement continu sans couture.
    return '<div class="weazel" role="complementary" aria-label="Weazel News">'
        . '<div class="weazel__brand"><span class="weazel__live">● ' . $live . '</span> ' . $brand . '</div>'
        . '<div class="weazel__viewport"><div class="weazel__track">' . $track . $track . '</div></div>'
        . '<div class="weazel__clock"><span aria-hidden="true">📡</span> LEONIDA <b data-leonida-clock>--:--</b></div>'
        . '</div>'
        . '<script>(function(){var b=document.querySelector("[data-leonida-clock]");if(!b)return;'
        . 'function p(n){return(n<10?"0":"")+n;}function tick(){var d=new Date();'
        . 'b.textContent=p(d.getHours())+":"+p(d.getMinutes())+":"+p(d.getSeconds());}tick();setInterval(tick,1000);})();</script>';
}

/* ================================================================== */
/*  Upload d'image sécurisé (admin)                                   */
/* ================================================================== */

/**
 * Valide et enregistre une image téléversée.
 * Retourne l'URL publique relative, ou null si aucun fichier.
 * @throws RuntimeException en cas de fichier invalide.
 */
function handle_image_upload(string $field): ?string
{
    if (empty($_FILES[$field]['name']) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Échec du téléversement (code ' . $file['error'] . ').');
    }
    if ($file['size'] > UPLOAD_MAX_BYTES) {
        throw new RuntimeException('Fichier trop volumineux (max 3 Mo).');
    }

    // Validation réelle du type MIME, pas l'extension fournie
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']) ?: '';
    if (!in_array($mime, UPLOAD_ALLOWED, true)) {
        throw new RuntimeException('Format non autorisé (JPG, PNG, WebP uniquement).');
    }

    $ext = match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        default      => 'bin',
    };

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0775, true);
    }

    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $dest = UPLOAD_DIR . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        throw new RuntimeException('Impossible d’enregistrer le fichier.');
    }

    db()->prepare('INSERT INTO media (filename, mime) VALUES (?, ?)')->execute([$name, $mime]);
    return UPLOAD_URL . '/' . $name;
}

/* ================================================================== */
/*  Livraison numérique : conversion JPEG/PDF + envoi par e-mail       */
/* ================================================================== */

/** Convertit une image (chemin) en JPEG (binaire), via GD. */
function image_to_jpeg(string $path, int $quality = 92): ?string
{
    $data = @file_get_contents($path);
    if ($data === false) {
        return null;
    }
    $im = @imagecreatefromstring($data);
    if (!$im) {
        return null;
    }
    ob_start();
    imagejpeg($im, null, $quality);
    $out = ob_get_clean();
    imagedestroy($im);
    return $out ?: null;
}

/** Génère un PDF d'une seule page contenant un JPEG (sans librairie). */
function jpeg_to_pdf(string $jpeg, int $w, int $h): string
{
    $pw = 842.0;                 // largeur page (paysage ~A4)
    $ph = $w > 0 ? $pw * $h / $w : 595.0;
    $pwF = number_format($pw, 2, '.', '');
    $phF = number_format($ph, 2, '.', '');
    $content = "q\n$pwF 0 0 $phF 0 0 cm\n/Im0 Do\nQ";
    $pdf = "%PDF-1.4\n";
    $off = [];
    $add = function (string $s) use (&$pdf, &$off) { $off[] = strlen($pdf); $pdf .= $s; };
    $add("1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n");
    $add("2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n");
    $add("3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $pwF $phF] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>\nendobj\n");
    $add("4 0 obj\n<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream\nendobj\n");
    $add("5 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n" . $content . "\nendstream\nendobj\n");
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n";
    foreach ($off as $o) {
        $pdf .= sprintf("%010d 00000 n \n", $o);
    }
    $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
    return $pdf;
}

/* ------------------------------------------------------------------ */
/*  E-mail : Resend (API) avec repli sur mail()                         */
/* ------------------------------------------------------------------ */

/** Clé API Resend (env prioritaire, sinon réglage admin). */
function resend_api_key(): string
{
    return (string) (getenv('RESEND_API_KEY') ?: get_setting('resend_api_key', ''));
}
/** Resend est-il configuré ? (clé « re_… »). */
function resend_enabled(): bool
{
    return str_starts_with(resend_api_key(), 're_');
}
/** Adresse d'expédition (réglage mail_from, sinon no-reply@domaine). */
function mail_from_address(): string
{
    $host = preg_replace('/^www\./', '', $_SERVER['HTTP_HOST'] ?? 'vicehubx.fr');
    return (string) (get_setting('mail_from', '') ?: 'no-reply@' . $host);
}
/** Nom d'expéditeur affiché. */
function mail_from_name(): string
{
    return (string) (get_setting('mail_from_name', '') ?: APP_NAME);
}
/**
 * Envoie un e-mail via l'API Resend (HTTPS, sans SDK).
 * @param array $attachments  [['name'=>…, 'data'=>binaire], …]
 */
function resend_send(string $to, string $subject, string $html, array $attachments = []): bool
{
    if (!function_exists('curl_init') || !resend_enabled()) {
        return false;
    }
    $payload = [
        'from'    => mail_from_name() . ' <' . mail_from_address() . '>',
        'to'      => [$to],
        'subject' => $subject,
        'html'    => $html,
    ];
    if ($attachments) {
        $payload['attachments'] = array_map(
            static fn($a) => ['filename' => $a['name'], 'content' => base64_encode($a['data'])],
            $attachments
        );
    }
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . resend_api_key(),
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT    => 25,
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $raw !== false && $code >= 200 && $code < 300;
}

/** Envoie un e-mail HTML simple (Resend si configuré, sinon mail()). */
function send_mail(string $to, string $subject, string $html): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if (resend_enabled()) {
        return resend_send($to, $subject, $html);
    }
    $headers = 'From: ' . mail_from_name() . ' <' . mail_from_address() . ">\r\n"
        . 'Reply-To: ' . mail_from_address() . "\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, $headers);
}

/** Envoie un e-mail HTML avec pièces jointes (Resend si configuré, sinon mail() multipart). */
function send_mail_attachments(string $to, string $subject, string $html, array $attachments): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    // Resend gère nativement les pièces jointes (PNG/JPEG/PDF en base64).
    if (resend_enabled()) {
        return resend_send($to, $subject, $html, $attachments);
    }
    $sender = mail_from_address();
    $b = 'vhx_' . bin2hex(random_bytes(10));
    $from = mail_from_name();
    $headers = "From: $from <$sender>\r\nReply-To: $sender\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: multipart/mixed; boundary=\"$b\"\r\n";
    $msg = "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n";
    foreach ($attachments as $a) {
        $msg .= "--$b\r\nContent-Type: " . $a['mime'] . "; name=\"" . $a['name'] . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $a['name'] . "\"\r\n\r\n"
            . chunk_split(base64_encode($a['data'])) . "\r\n";
    }
    $msg .= "--$b--";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $msg, $headers);
}

/** Reconstruit les lignes numériques d'une commande depuis une spec « id:qty,id:qty ». */
function digital_items_from_spec(string $spec): array
{
    $items = [];
    $byId = db()->prepare('SELECT id, name, price, digital_file FROM products WHERE id = ? LIMIT 1');
    $push = static function (array $p, int $qty) use (&$items) {
        if (empty($p['digital_file'])) {
            return;
        }
        $items[] = [
            'id'           => (int) $p['id'],
            'name'         => $p['name'],
            'qty'          => max(1, $qty),
            'price'        => (float) $p['price'],
            'digital_file' => $p['digital_file'],
        ];
    };
    foreach (array_filter(array_map('trim', explode(',', $spec))) as $pair) {
        [$id, $qty] = array_pad(explode(':', $pair, 2), 2, '1');
        $id = (int) $id;
        $qty = max(1, (int) $qty);
        if ($id <= 0) {
            continue;
        }
        // Un bundle s'expanse en ses produits constituants (livrés ensemble).
        $bs = db()->prepare('SELECT bundle_items FROM products WHERE id = ? LIMIT 1');
        $bs->execute([$id]);
        $spec2 = (string) ($bs->fetchColumn() ?: '');
        if ($spec2 !== '') {
            foreach (array_filter(array_map('intval', explode(',', $spec2))) as $cid) {
                $byId->execute([$cid]);
                if ($p = $byId->fetch()) {
                    $push($p, $qty);
                }
            }
            continue;
        }
        $byId->execute([$id]);
        if ($p = $byId->fetch()) {
            $push($p, $qty);
        }
    }
    return $items;
}

/** Récupère (ou crée) l'identifiant d'une commande à partir de sa session Stripe. */
function order_id_for_session(string $sessionId): int
{
    if ($sessionId === '') {
        return 0;
    }
    $q = db()->prepare('SELECT id FROM orders WHERE stripe_session = ? LIMIT 1');
    $q->execute([$sessionId]);
    return (int) $q->fetchColumn();
}

/** Livre par e-mail les fichiers numériques d'une commande payée (PNG+JPEG+PDF). Idempotent. */
function deliver_order(int $orderId): bool
{
    $st = db()->prepare('SELECT * FROM orders WHERE id = ? LIMIT 1');
    $st->execute([$orderId]);
    $o = $st->fetch();
    if (!$o || $o['status'] !== 'paid' || (int) $o['delivered'] === 1) {
        return false;
    }
    $email = (string) ($o['email'] ?? '');
    $items = json_decode((string) $o['items'], true) ?: [];
    $attach = [];
    foreach ($items as $it) {
        if (empty($it['digital_file'])) {
            continue;
        }
        $name = pathinfo((string) $it['digital_file'], PATHINFO_FILENAME);
        $path = function_exists('wallpaper_path') ? wallpaper_path($name) : null;
        if (!$path || !is_file($path)) {
            continue;
        }
        $png = @file_get_contents($path);
        $base = preg_replace('/[^a-z0-9._-]/i', '-', (string) ($it['name'] ?? $name));
        if ($png !== false) {
            $attach[] = ['name' => $base . '.png', 'mime' => 'image/png', 'data' => $png];
        }
        $jpeg = image_to_jpeg($path, 92);
        if ($jpeg !== null) {
            $attach[] = ['name' => $base . '.jpg', 'mime' => 'image/jpeg', 'data' => $jpeg];
            $sz = @getimagesizefromstring($jpeg);
            $attach[] = ['name' => $base . '.pdf', 'mime' => 'application/pdf', 'data' => jpeg_to_pdf($jpeg, (int) ($sz[0] ?? 1376), (int) ($sz[1] ?? 768))];
        }
    }
    if (!$attach || $email === '') {
        // Rien à livrer (ou pas d'e-mail) : on marque tout de même pour ne pas réessayer indéfiniment
        db()->prepare('UPDATE orders SET delivered = 1 WHERE id = ?')->execute([$orderId]);
        return false;
    }
    $html = '<div style="font-family:sans-serif"><h2>Merci pour ton achat sur ViceHub X ! 🌴</h2>'
        . '<p>Tes wallpapers haute qualité sont en pièces jointes, en <strong>PNG, JPEG et PDF</strong>, sans filigrane.</p>'
        . '<p>Bon jeu à Vice City,<br>— L’équipe ViceHub X</p></div>';
    $ok = send_mail_attachments($email, 'Tes wallpapers ViceHub X 🌴', $html, $attach);
    db()->prepare('UPDATE orders SET delivered = 1 WHERE id = ?')->execute([$orderId]);
    return $ok;
}
