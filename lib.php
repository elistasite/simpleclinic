<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0750, true);
    $pdo = new PDO('sqlite:' . DATA_DIR . '/clinic-' . DB_FILE_KEY . '.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=4000;');
    $pdo->exec('CREATE TABLE IF NOT EXISTS categories(id INTEGER PRIMARY KEY, name TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0);
      CREATE TABLE IF NOT EXISTS services(id INTEGER PRIMARY KEY, category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
        name TEXT NOT NULL, price INTEGER NOT NULL DEFAULT 0, sort INTEGER NOT NULL DEFAULT 0);
      CREATE TABLE IF NOT EXISTS leads(id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, name TEXT NOT NULL, phone TEXT NOT NULL,
        service TEXT NOT NULL DEFAULT "", status TEXT NOT NULL DEFAULT "new", ip_hash TEXT NOT NULL DEFAULT "");
      CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL);
      CREATE TABLE IF NOT EXISTS attempts(kind TEXT NOT NULL, ip_hash TEXT NOT NULL, t INTEGER NOT NULL);
      CREATE INDEX IF NOT EXISTS i_att ON attempts(kind, ip_hash, t);');
    seed($pdo);
    return $pdo;
}

function seed(PDO $pdo): void {
    if ((int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() > 0) return;
    $f = __DIR__ . '/seed.json';
    if (!is_file($f)) return;
    $data = json_decode((string)file_get_contents($f), true);
    if (!is_array($data)) return;
    $pdo->beginTransaction();
    $ic = $pdo->prepare('INSERT INTO categories(name, sort) VALUES(?, ?)');
    $is = $pdo->prepare('INSERT INTO services(category_id, name, price, sort) VALUES(?, ?, ?, ?)');
    foreach ($data as $i => $c) {
        $ic->execute([$c['name'], ($i + 1) * 10]);
        $cid = (int)$pdo->lastInsertId();
        foreach ($c['items'] as $k => $it) $is->execute([$cid, $it['name'], (int)$it['price'], ($k + 1) * 10]);
    }
    $pdo->commit();
}

function client_hash(): string {
    return substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|clinic-salt'), 0, 24);
}

/** true, если лимит исчерпан. Иначе записывает попытку. */
function throttled(string $kind, int $limit, int $window): bool {
    $pdo = db(); $h = client_hash(); $now = time();
    $pdo->prepare('DELETE FROM attempts WHERE t < ?')->execute([$now - 86400]);
    $st = $pdo->prepare('SELECT COUNT(*) FROM attempts WHERE kind = ? AND ip_hash = ? AND t > ?');
    $st->execute([$kind, $h, $now - $window]);
    if ((int)$st->fetchColumn() >= $limit) return true;
    $pdo->prepare('INSERT INTO attempts(kind, ip_hash, t) VALUES(?, ?, ?)')->execute([$kind, $h, $now]);
    return false;
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function prices_payload(): array {
    $pdo = db();
    $out = [];
    $cats = $pdo->query('SELECT id, name FROM categories ORDER BY sort, id')->fetchAll();
    $st = $pdo->prepare('SELECT name, price FROM services WHERE category_id = ? ORDER BY sort, id');
    foreach ($cats as $c) {
        $st->execute([$c['id']]);
        $items = array_map(fn($r) => ['name' => $r['name'], 'price' => (int)$r['price']], $st->fetchAll());
        if ($items) $out[] = ['name' => $c['name'], 'items' => $items];
    }
    return ['categories' => $out];
}

function notify_telegram(string $text): void {
    if (TELEGRAM_BOT_TOKEN === '' || TELEGRAM_CHAT_ID === '' || !function_exists('curl_init')) return;
    $ch = curl_init('https://api.telegram.org/bot' . TELEGRAM_BOT_TOKEN . '/sendMessage');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4,
        CURLOPT_POSTFIELDS => ['chat_id' => TELEGRAM_CHAT_ID, 'text' => $text]]);
    @curl_exec($ch); curl_close($ch);
}

const ADMIN_CSS = <<<'CSS'
*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#efe9dc;color:#231d12}
header{display:flex;flex-wrap:wrap;gap:12px 28px;align-items:center;justify-content:space-between;padding:14px 20px;background:#231d12;color:#f1ecdf}
header b{letter-spacing:.14em;text-transform:uppercase;color:#cdb57c}nav{display:flex;flex-wrap:wrap;gap:6px}
nav a{color:#f1ecdf;text-decoration:none;padding:6px 14px;border-radius:99px}nav a.on,nav a:hover{background:#a98a47;color:#231d12}
.bd{background:#c0392b;color:#fff;border-radius:99px;padding:0 7px;font-size:12px}
main{max-width:980px;margin:0 auto;padding:22px 16px 60px}h1{font-size:26px;margin:6px 0 14px}h2{font-size:18px;margin:0 0 10px}
.muted{color:#6b6150}.card{background:#f7f3ea;border:1px solid #cfc3a8;border-radius:16px;padding:18px;margin:0 0 18px}.narrow{max-width:420px}
input,select{font:inherit;padding:9px 12px;border:1px solid #bfb391;border-radius:10px;background:#fff;color:inherit;width:100%}
label{display:block;margin:0 0 12px;font-weight:600}label input{margin-top:5px;font-weight:400}
.btn{font:inherit;font-weight:700;background:#a98a47;color:#231d12;border:0;border-radius:99px;padding:10px 22px;cursor:pointer}.btn:hover{background:#bfa466}
.sm{font:inherit;font-size:13px;border:1px solid #a98a47;background:transparent;color:#231d12;border-radius:99px;padding:5px 12px;cursor:pointer}.sm.red{border-color:#c0392b;color:#c0392b}
.tw{overflow-x:auto;background:#f7f3ea;border:1px solid #cfc3a8;border-radius:16px}table{border-collapse:collapse;width:100%}
th,td{padding:10px 12px;text-align:left;border-bottom:1px solid #e0d6bf;vertical-align:middle}th{font-size:12px;text-transform:uppercase;letter-spacing:.08em;color:#6b6150}
tr.done td{opacity:.5}td.act{white-space:nowrap;text-align:right}td.act form{display:inline-flex;gap:6px}td.act button input{display:none}
.tools{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px}.chip{padding:6px 14px;border:1px solid #a98a47;border-radius:99px;text-decoration:none;color:#231d12}.chip.on{background:#a98a47}
.ch{display:flex;gap:12px;align-items:center;margin-bottom:10px}.cn{font-weight:700;font-size:17px}.so{margin:0;white-space:nowrap;display:flex;align-items:center;gap:8px;font-weight:400}.so input{width:80px;margin:0}
.ps th,.ps td{padding:6px 6px}.pr{width:110px}td.c{text-align:center}td.c input{width:auto}.new td{border-bottom:0}
.bar{display:flex;justify-content:space-between;gap:12px;margin-top:12px;flex-wrap:wrap}
.ok{background:#e4efd9;border:1px solid #9bbd7e;border-radius:12px;padding:10px 14px;margin-bottom:14px}.err{background:#f6dcd8;border:1px solid #d99a92;border-radius:12px;padding:10px 14px;margin-bottom:14px}
body.login{display:grid;place-items:center;min-height:100vh;padding:16px}body.login .card{width:100%;max-width:360px}body.login h1{margin:0}
@media(max-width:640px){.ps .pr{width:78px}.ch{flex-wrap:wrap}}
CSS;
