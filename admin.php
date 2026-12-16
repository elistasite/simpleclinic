<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_name('clinic_admin');
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");

$pdo = db();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];
$flash = '';

function admin_hash(PDO $pdo): string {
    $r = $pdo->query("SELECT v FROM settings WHERE k = 'admin_hash'")->fetchColumn();
    return $r ? (string)$r : ADMIN_PASSWORD_HASH;
}
function check_csrf(): void {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Сессия устарела, обновите страницу.'); }
}
function redirect(string $to): never { header('Location: ' . $to); exit; }

// ---------- вход / выход ----------
if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); redirect('admin.php'); }

if (empty($_SESSION['ok'])) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_csrf();
        if (throttled('login', 6, 900)) { $err = 'Слишком много попыток. Подождите 15 минут.'; }
        elseif (password_verify((string)($_POST['password'] ?? ''), admin_hash($pdo))) {
            session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['csrf'] = bin2hex(random_bytes(16));
            redirect('admin.php');
        } else { usleep(400000); $err = 'Неверный пароль.'; }
    }
    ?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Вход · Simple Clinic</title><style><?php echo ADMIN_CSS; ?></style></head>
<body class="login"><form method="post" class="card"><h1>Simple Clinic</h1><p class="muted">Панель администратора</p>
<?php if ($err) echo '<div class="err">' . h($err) . '</div>'; ?>
<input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
<label>Пароль<input type="password" name="password" autofocus required autocomplete="current-password"></label>
<button class="btn">Войти</button></form></body></html><?php
    exit;
}

// ---------- действия ----------
$page = in_array($_GET['p'] ?? '', ['leads', 'prices', 'pass'], true) ? $_GET['p'] : 'leads';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = (string)($_POST['do'] ?? '');
    if ($a === 'lead_done' || $a === 'lead_new') {
        $st = $a === 'lead_done' ? 'done' : 'new';
        $pdo->prepare('UPDATE leads SET status = ? WHERE id = ?')->execute([$st, (int)$_POST['id']]);
        redirect('admin.php?p=leads&f=' . urlencode((string)($_GET['f'] ?? '')));
    } elseif ($a === 'lead_delete') {
        $pdo->prepare('DELETE FROM leads WHERE id = ?')->execute([(int)$_POST['id']]);
        redirect('admin.php?p=leads&f=' . urlencode((string)($_GET['f'] ?? '')));
    } elseif ($a === 'cat_add') {
        $n = trim((string)$_POST['name']);
        if ($n !== '') {
            $m = (int)$pdo->query('SELECT COALESCE(MAX(sort),0) FROM categories')->fetchColumn();
            $pdo->prepare('INSERT INTO categories(name, sort) VALUES(?, ?)')->execute([mb_substr($n, 0, 80), $m + 10]);
        }
        redirect('admin.php?p=prices');
    } elseif ($a === 'cat_save') {
        $cid = (int)$_POST['cid'];
        $pdo->beginTransaction();
        if (isset($_POST['delete_cat'])) {
            $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$cid]);
        } else {
            $n = trim((string)$_POST['cname']);
            if ($n !== '') $pdo->prepare('UPDATE categories SET name = ?, sort = ? WHERE id = ?')->execute([mb_substr($n, 0, 80), (int)$_POST['csort'], $cid]);
            $upd = $pdo->prepare('UPDATE services SET name = ?, price = ?, sort = ? WHERE id = ? AND category_id = ?');
            $del = $pdo->prepare('DELETE FROM services WHERE id = ? AND category_id = ?');
            foreach ((array)($_POST['s'] ?? []) as $sid => $row) {
                $sid = (int)$sid;
                if (!empty($row['del'])) { $del->execute([$sid, $cid]); continue; }
                $nm = trim((string)($row['name'] ?? ''));
                if ($nm === '') continue;
                $upd->execute([mb_substr($nm, 0, 160), max(0, (int)preg_replace('/\D+/', '', (string)($row['price'] ?? '0'))), (int)($row['sort'] ?? 0), $sid, $cid]);
            }
            $nn = trim((string)($_POST['new_name'] ?? ''));
            if ($nn !== '') {
                $m = (int)$pdo->query('SELECT COALESCE(MAX(sort),0) FROM services WHERE category_id = ' . $cid)->fetchColumn();
                $pdo->prepare('INSERT INTO services(category_id, name, price, sort) VALUES(?, ?, ?, ?)')
                    ->execute([$cid, mb_substr($nn, 0, 160), max(0, (int)preg_replace('/\D+/', '', (string)($_POST['new_price'] ?? '0'))), $m + 10]);
            }
        }
        $pdo->commit();
        redirect('admin.php?p=prices#c' . $cid);
    } elseif ($a === 'pass') {
        $old = (string)($_POST['old'] ?? ''); $new = (string)($_POST['new'] ?? '');
        if (!password_verify($old, admin_hash($pdo))) $flash = 'Текущий пароль указан неверно.';
        elseif (mb_strlen($new) < 10) $flash = 'Новый пароль должен быть не короче 10 символов.';
        elseif ($new !== (string)($_POST['new2'] ?? '')) $flash = 'Пароли не совпадают.';
        else {
            $pdo->prepare("INSERT INTO settings(k, v) VALUES('admin_hash', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v")
                ->execute([password_hash($new, PASSWORD_DEFAULT)]);
            $flash = 'Пароль изменён.';
        }
        $page = 'pass';
    }
}

// ---------- выгрузка CSV ----------
if ($page === 'leads' && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="zayavki-' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $o = fopen('php://output', 'w');
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($o, ['Дата', 'Имя', 'Телефон', 'Услуга', 'Статус'], ';');
    foreach ($pdo->query('SELECT * FROM leads ORDER BY id DESC') as $r)
        fputcsv($o, [$r['created_at'], $safe($r['name']), $safe($r['phone']), $safe($r['service']), $r['status'] === 'done' ? 'обработана' : 'новая'], ';');
    exit;
}

$newCount = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE status = 'new'")->fetchColumn();
?><!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Simple Clinic · админка</title><style><?php echo ADMIN_CSS; ?></style></head><body>
<header><b>Simple Clinic</b>
<nav><a href="?p=leads" class="<?php echo $page === 'leads' ? 'on' : ''; ?>">Заявки<?php if ($newCount) echo ' <span class="bd">' . $newCount . '</span>'; ?></a>
<a href="?p=prices" class="<?php echo $page === 'prices' ? 'on' : ''; ?>">Цены</a>
<a href="?p=pass" class="<?php echo $page === 'pass' ? 'on' : ''; ?>">Пароль</a>
<a href="?logout=1">Выйти</a></nav></header><main>
<?php if ($flash) echo '<div class="ok">' . h($flash) . '</div>';

if ($page === 'leads') {
    $f = ($_GET['f'] ?? '') === 'new' ? 'new' : (($_GET['f'] ?? '') === 'done' ? 'done' : '');
    $q = 'SELECT * FROM leads' . ($f ? ' WHERE status = ' . $pdo->quote($f) : '') . ' ORDER BY id DESC LIMIT 500';
    $rows = $pdo->query($q)->fetchAll();
    ?><h1>Заявки</h1>
<p class="tools"><a href="?p=leads" class="chip <?php echo $f === '' ? 'on' : ''; ?>">Все</a><a href="?p=leads&f=new" class="chip <?php echo $f === 'new' ? 'on' : ''; ?>">Новые</a><a href="?p=leads&f=done" class="chip <?php echo $f === 'done' ? 'on' : ''; ?>">Обработанные</a><a class="chip" href="?p=leads&csv=1">Скачать CSV</a></p>
<?php if (!$rows) echo '<p class="muted">Пока нет заявок.</p>'; else { ?>
<div class="tw"><table><tr><th>Дата</th><th>Имя</th><th>Телефон</th><th>Услуга</th><th></th></tr>
<?php foreach ($rows as $r): $done = $r['status'] === 'done'; ?>
<tr class="<?php echo $done ? 'done' : ''; ?>"><td><?php echo h(date('d.m H:i', strtotime($r['created_at']))); ?></td><td><?php echo h($r['name']); ?></td>
<td><a href="tel:<?php echo h($r['phone']); ?>"><?php echo h($r['phone']); ?></a></td><td><?php echo h($r['service']); ?></td>
<td class="act"><form method="post" action="?p=leads&f=<?php echo h($f); ?>"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
<button class="sm" name="do" value="<?php echo $done ? 'lead_new' : 'lead_done'; ?>"><?php echo $done ? 'Вернуть' : 'Обработана'; ?></button>
<button class="sm red" name="do" value="lead_delete" onclick="return confirm('Удалить заявку?')">Удалить</button></form></td></tr>
<?php endforeach; ?></table></div><?php }
} elseif ($page === 'prices') {
    $cats = $pdo->query('SELECT * FROM categories ORDER BY sort, id')->fetchAll();
    $st = $pdo->prepare('SELECT * FROM services WHERE category_id = ? ORDER BY sort, id');
    ?><h1>Цены и услуги</h1><p class="muted">Изменения сразу появляются на сайте. Цена пишется как «от …».</p>
<?php foreach ($cats as $c): $st->execute([$c['id']]); $items = $st->fetchAll(); ?>
<form method="post" class="card cat" id="c<?php echo (int)$c['id']; ?>"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="do" value="cat_save"><input type="hidden" name="cid" value="<?php echo (int)$c['id']; ?>">
<div class="ch"><input name="cname" value="<?php echo h($c['name']); ?>" class="cn" maxlength="80"><label class="so">порядок <input name="csort" type="number" value="<?php echo (int)$c['sort']; ?>"></label></div>
<table class="ps"><tr><th>Услуга</th><th>Цена, ₽</th><th>Порядок</th><th>Удалить</th></tr>
<?php foreach ($items as $s): ?><tr><td><input name="s[<?php echo (int)$s['id']; ?>][name]" value="<?php echo h($s['name']); ?>" maxlength="160"></td>
<td><input name="s[<?php echo (int)$s['id']; ?>][price]" value="<?php echo (int)$s['price']; ?>" inputmode="numeric" class="pr"></td>
<td><input name="s[<?php echo (int)$s['id']; ?>][sort]" type="number" value="<?php echo (int)$s['sort']; ?>" class="pr"></td>
<td class="c"><input type="checkbox" name="s[<?php echo (int)$s['id']; ?>][del]" value="1"></td></tr><?php endforeach; ?>
<tr class="new"><td><input name="new_name" placeholder="+ Новая услуга" maxlength="160"></td><td><input name="new_price" placeholder="Цена" inputmode="numeric" class="pr"></td><td></td><td></td></tr></table>
<div class="bar"><button class="btn">Сохранить</button>
<button class="sm red" name="delete_cat" value="1" onclick="return confirm('Удалить категорию вместе со всеми услугами?')">Удалить категорию</button></div></form>
<?php endforeach; ?>
<form method="post" class="card"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="do" value="cat_add"><h2>Новая категория</h2>
<div class="ch"><input name="name" placeholder="Название категории" required maxlength="80" class="cn"><button class="btn">Добавить</button></div></form>
<?php } else { ?><h1>Смена пароля</h1>
<form method="post" class="card narrow"><input type="hidden" name="csrf" value="<?php echo h($csrf); ?>"><input type="hidden" name="do" value="pass">
<label>Текущий пароль<input type="password" name="old" required autocomplete="current-password"></label>
<label>Новый пароль (от 10 символов)<input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
<label>Повторите новый пароль<input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
<button class="btn">Сменить пароль</button></form><?php } ?>
</main></body></html>
