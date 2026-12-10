<?php
/*
 * Сервер сайта питомника: каталог, заказы, регистрация и вход, админ-панель.
 * Один файл, PHP 7.4+, база MySQL (рекомендуется) или SQLite. Настройки — в config.php.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

define('API_DIR', __DIR__);
define('SITE_DIR', dirname(__DIR__));
define('DATA_DIR', __DIR__ . '/data');
define('UPLOAD_DIR', SITE_DIR . '/uploads');
const COOKIE = 'kp_s';
const SESSION_SHORT = 86400;        // сутки без «Запомнить меня»
const SESSION_LONG = 2592000;       // 30 дней
const MAX_BODY = 2097152;
const MAX_IMG = 12582912;
const STATUSES = ['new', 'confirmed', 'ready', 'done', 'cancelled'];
const SETTING_KEYS = ['name', 'tagline', 'hero_title', 'hero_text', 'phone', 'email', 'notify_email', 'address', 'hours',
    'map_url', 'telegram', 'whatsapp', 'pickup_text', 'delivery_text'];

$CFG = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
if (!is_array($CFG)) $CFG = [];

set_exception_handler(function ($e) {
    error_log('pitomnik: ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    if ($e instanceof PDOException && strpos($e->getMessage(), 'SQLSTATE[HY000] [') === 0) {
        out(500, ['ok' => false, 'error' => 'Не удалось подключиться к базе данных. Проверьте имя базы, пользователя и пароль в файле api/config.php.']);
    }
    out(500, ['ok' => false, 'error' => 'Ошибка на сервере. Попробуйте ещё раз через минуту.']);
});

/* ================= ответы ================= */
function out(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $code, string $msg, array $extra = []): void { out($code, ['ok' => false, 'error' => $msg] + $extra); }
function ok(array $extra = []): void { out(200, ['ok' => true] + $extra); }
function len(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s); }
function cut(string $s, int $n): string { return function_exists('mb_substr') ? mb_substr($s, 0, $n, 'UTF-8') : substr($s, 0, $n); }
function str($v, int $max = 200): string { return cut(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$v) ?? ''), $max); }

/* ================= база данных ================= */
function ensureDir(string $dir, bool $deny = false): void
{
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('mkdir ' . $dir);
    if ($deny && !is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        @file_put_contents($dir . '/index.html', '');
    }
}
function db(): PDO
{
    static $pdo = null;
    global $CFG;
    if ($pdo) return $pdo;
    $c = $CFG['db'] ?? [];
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    ensureDir(DATA_DIR, true);
    if (trim((string)($c['name'] ?? '')) !== '') {
        define('DRIVER', 'mysql');
        $dsn = 'mysql:host=' . ($c['host'] ?? 'localhost') . ';port=' . (int)($c['port'] ?? 3306) . ';dbname=' . $c['name'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, (string)($c['user'] ?? ''), (string)($c['pass'] ?? ''), $opts);
    } else {
        define('DRIVER', 'sqlite');
        $nameFile = DATA_DIR . '/dbname.php';
        if (!is_file($nameFile)) file_put_contents($nameFile, "<?php return 'shop-" . bin2hex(random_bytes(10)) . ".sqlite';\n", LOCK_EX);
        $name = require $nameFile;
        $pdo = new PDO('sqlite:' . DATA_DIR . '/' . $name, null, null, $opts);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    migrate($pdo);
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement
{
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}
function one(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function all(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }

function migrate(PDO $pdo): void
{
    $installed = false;
    try { $installed = (bool)$pdo->query("SELECT v FROM kp_meta WHERE k = 'schema'")->fetchColumn(); } catch (Throwable $e) { }
    if ($installed) return;
    $lock = fopen(DATA_DIR . '/install.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        try { if ($pdo->query("SELECT v FROM kp_meta WHERE k = 'schema'")->fetchColumn()) return; } catch (Throwable $e) { }
        $my = DRIVER === 'mysql';
        $id = $my ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $text = $my ? 'MEDIUMTEXT' : 'TEXT';
        $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $ddl = [
            "CREATE TABLE IF NOT EXISTS kp_meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v $text)$tail",
            "CREATE TABLE IF NOT EXISTS kp_settings (k VARCHAR(40) NOT NULL PRIMARY KEY, v $text)$tail",
            "CREATE TABLE IF NOT EXISTS kp_users (id $id, login VARCHAR(64) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL DEFAULT '', phone VARCHAR(40) NOT NULL DEFAULT '', pass VARCHAR(255) NOT NULL, role VARCHAR(16) NOT NULL DEFAULT 'customer', created INT NOT NULL DEFAULT 0)$tail",
            "CREATE TABLE IF NOT EXISTS kp_sessions (token CHAR(64) NOT NULL PRIMARY KEY, user_id INT NOT NULL, expires INT NOT NULL, remember INT NOT NULL DEFAULT 0, created INT NOT NULL DEFAULT 0)$tail",
            "CREATE TABLE IF NOT EXISTS kp_attempts (id $id, ip VARCHAR(64) NOT NULL, kind VARCHAR(16) NOT NULL, at INT NOT NULL)$tail",
            "CREATE TABLE IF NOT EXISTS kp_categories (id $id, name VARCHAR(120) NOT NULL, slug VARCHAR(160) NOT NULL UNIQUE, color VARCHAR(16) NOT NULL DEFAULT '#2e6a4e', sort INT NOT NULL DEFAULT 0)$tail",
            "CREATE TABLE IF NOT EXISTS kp_products (id $id, slug VARCHAR(160) NOT NULL UNIQUE, name VARCHAR(200) NOT NULL, latin VARCHAR(200) NOT NULL DEFAULT '', category_id INT NULL, price INT NOT NULL DEFAULT 0, old_price INT NOT NULL DEFAULT 0, variants $text, specs $text, description $text, images $text, art $text, in_stock INT NOT NULL DEFAULT 1, active INT NOT NULL DEFAULT 1, hit INT NOT NULL DEFAULT 0, sort INT NOT NULL DEFAULT 0, created INT NOT NULL DEFAULT 0, updated INT NOT NULL DEFAULT 0)$tail",
            "CREATE TABLE IF NOT EXISTS kp_orders (id $id, user_id INT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(40) NOT NULL, email VARCHAR(120) NOT NULL DEFAULT '', delivery VARCHAR(16) NOT NULL DEFAULT 'pickup', address VARCHAR(300) NOT NULL DEFAULT '', comment $text, total INT NOT NULL DEFAULT 0, status VARCHAR(16) NOT NULL DEFAULT 'new', created INT NOT NULL DEFAULT 0, updated INT NOT NULL DEFAULT 0)$tail",
            "CREATE TABLE IF NOT EXISTS kp_order_items (id $id, order_id INT NOT NULL, product_id INT NULL, name VARCHAR(200) NOT NULL, variant VARCHAR(120) NOT NULL DEFAULT '', price INT NOT NULL DEFAULT 0, qty INT NOT NULL DEFAULT 1)$tail",
        ];
        foreach ($ddl as $s) $pdo->exec($s);
        $idx = [
            'CREATE INDEX kp_sessions_user ON kp_sessions (user_id)',
            'CREATE INDEX kp_attempts_ip ON kp_attempts (ip, kind, at)',
            'CREATE INDEX kp_orders_user ON kp_orders (user_id)',
            'CREATE INDEX kp_items_order ON kp_order_items (order_id)',
            'CREATE INDEX kp_products_cat ON kp_products (category_id)',
        ];
        foreach ($idx as $s) { try { $pdo->exec($s); } catch (Throwable $e) { } }
        // стартовый каталог — только если база пустая
        if ((int)$pdo->query('SELECT COUNT(*) FROM kp_products')->fetchColumn() === 0 && is_file(API_DIR . '/seed.json')) {
            $seed = json_decode((string)file_get_contents(API_DIR . '/seed.json'), true) ?: [];
            $pdo->beginTransaction();
            $now = time();
            $ci = $pdo->prepare('INSERT INTO kp_categories (id, name, slug, color, sort) VALUES (?, ?, ?, ?, ?)');
            foreach ($seed['categories'] ?? [] as $c) $ci->execute([$c['id'], $c['name'], $c['slug'], $c['color'], $c['sort']]);
            $pi = $pdo->prepare('INSERT INTO kp_products (id, slug, name, latin, category_id, price, old_price, variants, specs, description, images, art, in_stock, active, hit, sort, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($seed['products'] ?? [] as $p) {
                $pi->execute([$p['id'], $p['slug'], $p['name'], $p['latin'], $p['category_id'], $p['price'], $p['old_price'],
                    jenc($p['variants']), jenc($p['specs']), $p['description'], jenc($p['images']), jenc($p['art']),
                    $p['in_stock'], $p['active'], $p['hit'], $p['sort'], $now, $now]);
            }
            $si = $pdo->prepare('INSERT INTO kp_settings (k, v) VALUES (?, ?)');
            foreach ($seed['settings'] ?? [] as $k => $v) $si->execute([$k, (string)$v]);
            $pdo->commit();
        }
        $pdo->prepare('INSERT INTO kp_meta (k, v) VALUES (?, ?)')->execute(['schema', '1']);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function jenc($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function jdec($s, $def) { $v = json_decode((string)$s, true); return $v === null ? $def : $v; }

/* ================= запрос и защита ================= */
function isHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443)
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}
function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0'), 0, 64); }
function body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, MAX_BODY);
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) fail(400, 'Сервер получил неполные данные. Обновите страницу и повторите.');
    return $j;
}
function post(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') fail(405, 'Неверный запрос.');
    if (($_SERVER['HTTP_X_KP'] ?? '') !== '1') fail(403, 'Запрос отклонён.');
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $host = strtolower((string)parse_url($origin, PHP_URL_HOST));
        $self = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        if ($host !== $self) fail(403, 'Запрос отклонён.');
    }
    return strpos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === 0 ? body() : [];
}
/** не больше $max событий вида $kind с одного адреса за $window секунд */
function limited(string $kind, int $max, int $window): bool
{
    q('DELETE FROM kp_attempts WHERE at < ?', [time() - 86400]);
    return (int)val('SELECT COUNT(*) FROM kp_attempts WHERE ip = ? AND kind = ? AND at > ?', [ip(), $kind, time() - $window]) >= $max;
}
function note(string $kind): void { q('INSERT INTO kp_attempts (ip, kind, at) VALUES (?, ?, ?)', [ip(), $kind, time()]); }

/* ================= пользователи и сессии ================= */
function cookieSet(string $v, int $exp, bool $persist): void
{
    setcookie(COOKIE, $v, ['expires' => $persist ? $exp : 0, 'path' => '/', 'secure' => isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
}
function startSession(int $uid, bool $remember): void
{
    $t = bin2hex(random_bytes(32));
    $exp = time() + ($remember ? SESSION_LONG : SESSION_SHORT);
    q('INSERT INTO kp_sessions (token, user_id, expires, remember, created) VALUES (?, ?, ?, ?, ?)', [hash('sha256', $t), $uid, $exp, $remember ? 1 : 0, time()]);
    q('DELETE FROM kp_sessions WHERE expires < ?', [time()]);
    cookieSet($t, $exp, $remember);
}
function me(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    $t = (string)($_COOKIE[COOKIE] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $t)) return null;
    $h = hash('sha256', $t);
    $s = one('SELECT * FROM kp_sessions WHERE token = ? AND expires > ?', [$h, time()]);
    if (!$s) return null;
    $u = one('SELECT id, login, name, phone, role, created FROM kp_users WHERE id = ?', [(int)$s['user_id']]);
    if ($u && (int)$s['remember'] === 1 && (int)$s['expires'] - time() < SESSION_LONG - 86400) {
        $exp = time() + SESSION_LONG;
        q('UPDATE kp_sessions SET expires = ? WHERE token = ?', [$exp, $h]);
        cookieSet($t, $exp, true);
    }
    return $u;
}
function isAdmin(?array $u): bool
{
    global $CFG;
    if (!$u) return false;
    if (!empty($CFG['all_users_admin'])) return true;
    if ($u['role'] === 'admin') return true;
    return in_array($u['login'], array_map('strtolower', (array)($CFG['admin_logins'] ?? [])), true);
}
function pubUser(?array $u): ?array
{
    if (!$u) return null;
    return ['id' => (int)$u['id'], 'login' => $u['login'], 'name' => $u['name'], 'phone' => $u['phone'], 'role' => $u['role'], 'admin' => isAdmin($u)];
}
function needUser(): array { $u = me(); if (!$u) fail(401, 'Войдите в аккаунт.'); return $u; }
function needAdmin(): array { $u = needUser(); if (!isAdmin($u)) fail(403, 'Нет доступа к админ-панели.'); return $u; }

/* ================= данные ================= */
function settings(bool $private = false): array
{
    $s = [];
    foreach (all('SELECT k, v FROM kp_settings') as $r) $s[$r['k']] = $r['v'];
    foreach (SETTING_KEYS as $k) if (!isset($s[$k])) $s[$k] = '';
    if (!$private) unset($s['notify_email']);
    return $s;
}
function categories(): array
{
    return array_map(function ($c) { $c['id'] = (int)$c['id']; $c['sort'] = (int)$c['sort']; return $c; },
        all('SELECT id, name, slug, color, sort FROM kp_categories ORDER BY sort, id'));
}
function productRow(array $p): array
{
    return [
        'id' => (int)$p['id'], 'slug' => $p['slug'], 'name' => $p['name'], 'latin' => $p['latin'],
        'category_id' => $p['category_id'] === null ? null : (int)$p['category_id'],
        'price' => (int)$p['price'], 'old_price' => (int)$p['old_price'],
        'variants' => jdec($p['variants'], []), 'specs' => jdec($p['specs'], new stdClass()),
        'description' => (string)$p['description'], 'images' => jdec($p['images'], []), 'art' => jdec($p['art'], new stdClass()),
        'in_stock' => (int)$p['in_stock'], 'active' => (int)$p['active'], 'hit' => (int)$p['hit'], 'sort' => (int)$p['sort'],
        'updated' => (int)$p['updated'],
    ];
}
function products(bool $all = false): array
{
    $rows = all('SELECT * FROM kp_products' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY sort, id');
    return array_map('productRow', $rows);
}
function ordersWithItems(array $orders): array
{
    if (!$orders) return [];
    $ids = array_map(function ($o) { return (int)$o['id']; }, $orders);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $items = [];
    foreach (all("SELECT * FROM kp_order_items WHERE order_id IN ($in) ORDER BY id", $ids) as $i) {
        $items[(int)$i['order_id']][] = ['product_id' => $i['product_id'] === null ? null : (int)$i['product_id'], 'name' => $i['name'], 'variant' => $i['variant'], 'price' => (int)$i['price'], 'qty' => (int)$i['qty']];
    }
    return array_map(function ($o) use ($items) {
        return ['id' => (int)$o['id'], 'user_id' => $o['user_id'] === null ? null : (int)$o['user_id'], 'name' => $o['name'], 'phone' => $o['phone'],
            'email' => $o['email'], 'delivery' => $o['delivery'], 'address' => $o['address'], 'comment' => (string)$o['comment'],
            'total' => (int)$o['total'], 'status' => $o['status'], 'created' => (int)$o['created'], 'updated' => (int)$o['updated'],
            'items' => $items[(int)$o['id']] ?? []];
    }, $orders);
}
function translit(string $s): string
{
    $map = ['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'c','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'];
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    $s = strtr($s, $map);
    $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    return substr($s !== '' ? $s : 'rastenie', 0, 120);
}
function uniqueSlug(string $table, string $base, int $exceptId = 0): string
{
    $slug = $base;
    for ($i = 2; one("SELECT id FROM $table WHERE slug = ? AND id <> ?", [$slug, $exceptId]); $i++) $slug = $base . '-' . $i;
    return $slug;
}
function money(int $n): string { return number_format($n, 0, ',', ' ') . ' ₽'; }
function notifyOrder(array $o, array $items): void
{
    $to = trim(settings(true)['notify_email'] ?? '');
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('mail')) return;
    $s = settings(true);
    $lines = ["Новый заказ № {$o['id']} на сайте «{$s['name']}»", '', "Имя: {$o['name']}", "Телефон: {$o['phone']}"];
    if ($o['email'] !== '') $lines[] = "Почта: {$o['email']}";
    $lines[] = 'Получение: ' . ($o['delivery'] === 'delivery' ? 'доставка — ' . $o['address'] : 'самовывоз');
    if ($o['comment'] !== '') $lines[] = "Комментарий: {$o['comment']}";
    $lines[] = '';
    foreach ($items as $i) $lines[] = "— {$i['name']}" . ($i['variant'] !== '' ? " ({$i['variant']})" : '') . ", {$i['qty']} шт. × " . money($i['price']);
    $lines[] = '';
    $lines[] = 'Итого: ' . money($o['total']);
    $host = preg_replace('/[^a-z0-9.-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $headers = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nFrom: =?UTF-8?B?" . base64_encode((string)$s['name']) . "?= <noreply@$host>";
    @mail($to, '=?UTF-8?B?' . base64_encode("Новый заказ № {$o['id']}") . '?=', implode("\n", $lines), $headers);
}

/* ================= проверка товара из админки ================= */
function cleanProduct(array $p): array
{
    $name = str($p['name'] ?? '', 200);
    if (len($name) < 2) fail(400, 'Укажите название растения.');
    $variants = [];
    foreach ((array)($p['variants'] ?? []) as $v) {
        if (!is_array($v)) continue;
        $label = str($v['label'] ?? '', 120);
        $price = (int)($v['price'] ?? 0);
        if ($label === '' && $price === 0) continue;
        if ($label === '') fail(400, 'У каждого варианта нужно название, например «C3, 60–80 см».');
        if ($price <= 0 || $price > 10000000) fail(400, "Укажите цену для варианта «{$label}».");
        $variants[] = ['label' => $label, 'price' => $price];
        if (count($variants) >= 20) break;
    }
    $price = $variants ? min(array_column($variants, 'price')) : (int)($p['price'] ?? 0);
    if ($price <= 0 || $price > 10000000) fail(400, 'Укажите цену.');
    $old = max(0, min(10000000, (int)($p['old_price'] ?? 0)));
    $sp = is_array($p['specs'] ?? null) ? $p['specs'] : [];
    $light = array_values(array_intersect(['sun', 'part', 'shade'], (array)($sp['light'] ?? [])));
    $specs = ['height' => str($sp['height'] ?? '', 120), 'light' => $light, 'frost' => str($sp['frost'] ?? '', 120),
        'soil' => str($sp['soil'] ?? '', 120), 'season' => str($sp['season'] ?? '', 120)];
    $images = [];
    foreach ((array)($p['images'] ?? []) as $im) {
        $im = (string)$im;
        if (preg_match('#^uploads/[0-9]{8}-[0-9a-f]{16}\.(jpg|png|webp)$#', $im) && is_file(SITE_DIR . '/' . $im)) $images[] = $im;
        if (count($images) >= 12) break;
    }
    $cat = $p['category_id'] ?? null;
    $cat = ($cat === null || $cat === '' || !one('SELECT id FROM kp_categories WHERE id = ?', [(int)$cat])) ? null : (int)$cat;
    $art = is_array($p['art'] ?? null) ? $p['art'] : [];
    $artClean = [];
    foreach (['k', 'c', 'c2'] as $k) if (isset($art[$k]) && preg_match('/^[#a-z0-9-]{1,24}$/i', (string)$art[$k])) $artClean[$k] = (string)$art[$k];
    foreach (['w', 'small', 'climb', 'ball'] as $k) if (isset($art[$k]) && is_numeric($art[$k])) $artClean[$k] = (float)$art[$k];
    if (isset($art['shape']) && preg_match('/^[a-z]{1,12}$/', (string)$art['shape'])) $artClean['shape'] = (string)$art['shape'];
    return ['name' => $name, 'latin' => str($p['latin'] ?? '', 200), 'category_id' => $cat, 'price' => $price, 'old_price' => $old,
        'variants' => $variants, 'specs' => $specs, 'description' => str($p['description'] ?? '', 6000), 'images' => $images, 'art' => $artClean,
        'in_stock' => empty($p['in_stock']) ? 0 : 1, 'active' => empty($p['active']) ? 0 : 1, 'hit' => empty($p['hit']) ? 0 : 1];
}

/* ================= действия ================= */
$a = (string)($_GET['a'] ?? '');
switch ($a) {

    /* ---------- витрина ---------- */
    case 'boot':
        $u = me();
        ok(['mode' => 'server', 'settings' => settings(), 'categories' => categories(), 'products' => products(),
            'me' => pubUser($u), 'test_admin' => !empty($CFG['all_users_admin'])]);

    case 'order':
        $b = post();
        if (limited('order', 15, 3600)) fail(429, 'Слишком много заказов подряд. Позвоните нам — оформим по телефону.');
        $name = str($b['name'] ?? '', 120);
        $phone = str($b['phone'] ?? '', 40);
        $email = str($b['email'] ?? '', 120);
        $delivery = ($b['delivery'] ?? '') === 'delivery' ? 'delivery' : 'pickup';
        $address = str($b['address'] ?? '', 300);
        $comment = str($b['comment'] ?? '', 1000);
        if (len($name) < 2) fail(400, 'Укажите имя — так мы будем знать, к кому обращаться.', ['field' => 'name']);
        if (strlen(preg_replace('/\D/', '', $phone)) < 10) fail(400, 'Укажите телефон полностью, например +7 900 000-00-00.', ['field' => 'phone']);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail(400, 'Проверьте адрес почты или оставьте поле пустым.', ['field' => 'email']);
        if ($delivery === 'delivery' && len($address) < 5) fail(400, 'Укажите адрес доставки.', ['field' => 'address']);
        $lines = is_array($b['items'] ?? null) ? array_slice($b['items'], 0, 100) : [];
        if (!$lines) fail(400, 'Корзина пуста.');
        $items = [];
        $total = 0;
        foreach ($lines as $l) {
            $pid = (int)($l['id'] ?? 0);
            $qty = max(1, min(999, (int)($l['qty'] ?? 1)));
            $row = one('SELECT * FROM kp_products WHERE id = ? AND active = 1', [$pid]);
            if (!$row) fail(409, 'Одного из растений больше нет в каталоге. Обновите страницу и проверьте корзину.', ['product' => $pid]);
            $p = productRow($row);
            if (!$p['in_stock']) fail(409, "{$p['name']} — сейчас нет в наличии. Уберите это растение из корзины.", ['product' => $pid]);
            $vi = (int)($l['v'] ?? -1);
            if ($p['variants']) {
                if (!isset($p['variants'][$vi])) $vi = 0;
                $price = (int)$p['variants'][$vi]['price'];
                $variant = (string)$p['variants'][$vi]['label'];
            } else {
                $price = $p['price'];
                $variant = '';
            }
            $items[] = ['product_id' => $pid, 'name' => $p['name'], 'variant' => $variant, 'price' => $price, 'qty' => $qty];
            $total += $price * $qty;
        }
        $u = me();
        $now = time();
        db()->beginTransaction();
        q('INSERT INTO kp_orders (user_id, name, phone, email, delivery, address, comment, total, status, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$u ? (int)$u['id'] : null, $name, $phone, $email, $delivery, $delivery === 'delivery' ? $address : '', $comment, $total, 'new', $now, $now]);
        $oid = (int)db()->lastInsertId();
        $ins = db()->prepare('INSERT INTO kp_order_items (order_id, product_id, name, variant, price, qty) VALUES (?,?,?,?,?,?)');
        foreach ($items as $i) $ins->execute([$oid, $i['product_id'], $i['name'], $i['variant'], $i['price'], $i['qty']]);
        db()->commit();
        note('order');
        $o = ['id' => $oid, 'name' => $name, 'phone' => $phone, 'email' => $email, 'delivery' => $delivery, 'address' => $address, 'comment' => $comment, 'total' => $total];
        notifyOrder($o, $items);
        ok(['order' => ['id' => $oid, 'total' => $total]]);

    /* ---------- аккаунт ---------- */
    case 'register':
        $b = post();
        if (limited('register', 10, 3600)) fail(429, 'Слишком много регистраций с этого адреса. Попробуйте через час.');
        $login = strtolower(str($b['login'] ?? '', 64));
        $pass = (string)($b['password'] ?? '');
        if (!preg_match('/^[a-z0-9._@+-]{3,64}$/', $login)) fail(400, 'Логин — от 3 символов: латинские буквы, цифры, точка, дефис или почта.', ['field' => 'login']);
        if (len($pass) < 8) fail(400, 'Пароль — не короче 8 символов.', ['field' => 'password']);
        if (len($pass) > 200) fail(400, 'Пароль слишком длинный.', ['field' => 'password']);
        if (one('SELECT id FROM kp_users WHERE login = ?', [$login])) fail(409, 'Такой логин уже занят. Придумайте другой или войдите.', ['field' => 'login']);
        note('register');
        q('INSERT INTO kp_users (login, name, phone, pass, role, created) VALUES (?, ?, ?, ?, ?, ?)',
            [$login, str($b['name'] ?? '', 120), str($b['phone'] ?? '', 40), password_hash($pass, PASSWORD_DEFAULT), 'customer', time()]);
        $uid = (int)db()->lastInsertId();
        startSession($uid, true);
        ok(['me' => pubUser(one('SELECT id, login, name, phone, role FROM kp_users WHERE id = ?', [$uid]))]);

    case 'login':
        $b = post();
        if (limited('login', 10, 900)) fail(429, 'Слишком много неверных попыток. Попробуйте через 15 минут.');
        $login = strtolower(str($b['login'] ?? '', 64));
        $u = one('SELECT * FROM kp_users WHERE login = ?', [$login]);
        // если логина нет, всё равно тратим время на проверку — чтобы по скорости ответа нельзя было угадать логины
        $hash = $u ? (string)$u['pass'] : password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        if (!password_verify((string)($b['password'] ?? ''), $hash) || !$u) {
            note('login');
            usleep(400000);
            fail(401, 'Неверный логин или пароль.');
        }
        if (password_needs_rehash($u['pass'], PASSWORD_DEFAULT)) q('UPDATE kp_users SET pass = ? WHERE id = ?', [password_hash((string)$b['password'], PASSWORD_DEFAULT), $u['id']]);
        startSession((int)$u['id'], !empty($b['remember']));
        ok(['me' => pubUser($u)]);

    case 'logout':
        post();
        $t = (string)($_COOKIE[COOKIE] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/', $t)) q('DELETE FROM kp_sessions WHERE token = ?', [hash('sha256', $t)]);
        cookieSet('', time() - 3600, true);
        ok();

    case 'profile':
        $b = post();
        $u = needUser();
        q('UPDATE kp_users SET name = ?, phone = ? WHERE id = ?', [str($b['name'] ?? '', 120), str($b['phone'] ?? '', 40), $u['id']]);
        ok(['me' => pubUser(one('SELECT id, login, name, phone, role FROM kp_users WHERE id = ?', [$u['id']]))]);

    case 'password':
        $b = post();
        $u = needUser();
        $row = one('SELECT pass FROM kp_users WHERE id = ?', [$u['id']]);
        if (!password_verify((string)($b['old'] ?? ''), (string)$row['pass'])) fail(400, 'Текущий пароль указан неверно.', ['field' => 'old']);
        $new = (string)($b['new'] ?? '');
        if (len($new) < 8 || len($new) > 200) fail(400, 'Новый пароль — не короче 8 символов.', ['field' => 'new']);
        q('UPDATE kp_users SET pass = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
        q('DELETE FROM kp_sessions WHERE user_id = ? AND token <> ?', [$u['id'], hash('sha256', (string)($_COOKIE[COOKIE] ?? ''))]);
        ok();

    case 'myorders':
        $u = needUser();
        ok(['orders' => ordersWithItems(all('SELECT * FROM kp_orders WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$u['id']]))]);

    /* ---------- админ-панель ---------- */
    case 'adm_products':
        needAdmin();
        ok(['products' => products(true), 'categories' => categories()]);

    case 'adm_product_save':
        $b = post();
        needAdmin();
        $id = (int)($b['id'] ?? 0);
        $p = cleanProduct($b);
        $now = time();
        if ($id > 0) {
            $cur = one('SELECT id, art FROM kp_products WHERE id = ?', [$id]);
            if (!$cur) fail(404, 'Это растение уже удалено.');
            if (!$p['art']) $p['art'] = jdec($cur['art'], []);
            q('UPDATE kp_products SET name=?, latin=?, category_id=?, price=?, old_price=?, variants=?, specs=?, description=?, images=?, art=?, in_stock=?, active=?, hit=?, updated=? WHERE id=?',
                [$p['name'], $p['latin'], $p['category_id'], $p['price'], $p['old_price'], jenc($p['variants']), jenc($p['specs']), $p['description'],
                    jenc($p['images']), jenc($p['art'] ?: new stdClass()), $p['in_stock'], $p['active'], $p['hit'], $now, $id]);
        } else {
            $slug = uniqueSlug('kp_products', translit($p['name']));
            $sort = (int)val('SELECT COALESCE(MAX(sort), 0) + 1 FROM kp_products');
            q('INSERT INTO kp_products (slug, name, latin, category_id, price, old_price, variants, specs, description, images, art, in_stock, active, hit, sort, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$slug, $p['name'], $p['latin'], $p['category_id'], $p['price'], $p['old_price'], jenc($p['variants']), jenc($p['specs']), $p['description'],
                    jenc($p['images']), jenc($p['art'] ?: new stdClass()), $p['in_stock'], $p['active'], $p['hit'], $sort, $now, $now]);
            $id = (int)db()->lastInsertId();
        }
        ok(['product' => productRow(one('SELECT * FROM kp_products WHERE id = ?', [$id]))]);

    case 'adm_product_delete':
        $b = post();
        needAdmin();
        q('DELETE FROM kp_products WHERE id = ?', [(int)($b['id'] ?? 0)]);
        ok();

    case 'adm_upload':
        post();
        needAdmin();
        $f = $_FILES['photo'] ?? null;
        if (!$f || !is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) fail(400, 'Фото не загрузилось. Попробуйте ещё раз.');
        if ((int)$f['size'] > MAX_IMG) fail(413, 'Фото слишком большое — до 12 МБ.');
        $info = @getimagesize((string)$f['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($types[$info[2]]) || $info[0] < 10 || $info[1] < 10) fail(415, 'Это не фото. Выберите JPG, PNG или WebP.');
        ensureDir(UPLOAD_DIR);
        if (!is_file(UPLOAD_DIR . '/.htaccess')) {
            @file_put_contents(UPLOAD_DIR . '/.htaccess', "Options -Indexes -ExecCGI\nRemoveHandler .php .phtml .phar\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|cgi|pl|py|sh)$\">\n  <IfModule mod_authz_core.c>\n    Require all denied\n  </IfModule>\n  <IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n  </IfModule>\n</FilesMatch>\n");
        }
        $name = date('Ymd') . '-' . bin2hex(random_bytes(8)) . '.' . $types[$info[2]];
        if (!move_uploaded_file((string)$f['tmp_name'], UPLOAD_DIR . '/' . $name)) fail(500, 'Не удалось сохранить фото на сервере.');
        @chmod(UPLOAD_DIR . '/' . $name, 0644);
        ok(['path' => 'uploads/' . $name]);

    case 'adm_category_save':
        $b = post();
        needAdmin();
        $id = (int)($b['id'] ?? 0);
        $name = str($b['name'] ?? '', 120);
        if (len($name) < 2) fail(400, 'Укажите название категории.');
        $color = preg_match('/^#[0-9a-f]{6}$/i', (string)($b['color'] ?? '')) ? (string)$b['color'] : '#2e6a4e';
        if ($id > 0) {
            q('UPDATE kp_categories SET name = ?, color = ? WHERE id = ?', [$name, $color, $id]);
        } else {
            $sort = (int)val('SELECT COALESCE(MAX(sort), 0) + 1 FROM kp_categories');
            q('INSERT INTO kp_categories (name, slug, color, sort) VALUES (?, ?, ?, ?)', [$name, uniqueSlug('kp_categories', translit($name)), $color, $sort]);
        }
        ok(['categories' => categories()]);

    case 'adm_category_delete':
        $b = post();
        needAdmin();
        $id = (int)($b['id'] ?? 0);
        $n = (int)val('SELECT COUNT(*) FROM kp_products WHERE category_id = ?', [$id]);
        if ($n > 0) fail(409, "В этой категории есть растения ($n). Перенесите их в другую категорию или удалите, затем удаляйте категорию.");
        q('DELETE FROM kp_categories WHERE id = ?', [$id]);
        ok(['categories' => categories()]);

    case 'adm_category_order':
        $b = post();
        needAdmin();
        foreach (array_values((array)($b['ids'] ?? [])) as $i => $cid) q('UPDATE kp_categories SET sort = ? WHERE id = ?', [$i, (int)$cid]);
        ok(['categories' => categories()]);

    case 'adm_orders':
        needAdmin();
        ok(['orders' => ordersWithItems(all('SELECT * FROM kp_orders ORDER BY id DESC LIMIT 300'))]);

    case 'adm_order_status':
        $b = post();
        needAdmin();
        $st = (string)($b['status'] ?? '');
        if (!in_array($st, STATUSES, true)) fail(400, 'Неизвестный статус.');
        q('UPDATE kp_orders SET status = ?, updated = ? WHERE id = ?', [$st, time(), (int)($b['id'] ?? 0)]);
        ok();

    case 'adm_users':
        needAdmin();
        $rows = all('SELECT u.id, u.login, u.name, u.phone, u.role, u.created, (SELECT COUNT(*) FROM kp_orders o WHERE o.user_id = u.id) AS orders FROM kp_users u ORDER BY u.id DESC LIMIT 500');
        ok(['users' => array_map(function ($r) { return ['id' => (int)$r['id'], 'login' => $r['login'], 'name' => $r['name'], 'phone' => $r['phone'], 'role' => $r['role'], 'created' => (int)$r['created'], 'orders' => (int)$r['orders']]; }, $rows),
            'test_admin' => !empty($CFG['all_users_admin'])]);

    case 'adm_user_role':
        $b = post();
        needAdmin();
        $role = ($b['role'] ?? '') === 'admin' ? 'admin' : 'customer';
        q('UPDATE kp_users SET role = ? WHERE id = ?', [$role, (int)($b['id'] ?? 0)]);
        ok();

    case 'adm_settings':
        needAdmin();
        ok(['settings' => settings(true)]);

    case 'adm_settings_save':
        $b = post();
        needAdmin();
        $s = is_array($b['settings'] ?? null) ? $b['settings'] : [];
        if (isset($s['notify_email']) && trim((string)$s['notify_email']) !== '' && !filter_var(trim((string)$s['notify_email']), FILTER_VALIDATE_EMAIL)) fail(400, 'Проверьте почту для уведомлений о заказах.');
        foreach (SETTING_KEYS as $k) {
            if (!array_key_exists($k, $s)) continue;
            $v = str($s[$k], 2000);
            if (in_array($k, ['map_url', 'telegram', 'whatsapp'], true) && $v !== '' && !preg_match('#^https://#i', $v)) fail(400, 'Ссылки на карту, Telegram и WhatsApp должны начинаться с https://');
            q('DELETE FROM kp_settings WHERE k = ?', [$k]);
            q('INSERT INTO kp_settings (k, v) VALUES (?, ?)', [$k, $v]);
        }
        ok(['settings' => settings(true)]);

    default:
        fail(404, 'Неизвестное действие.');
}
