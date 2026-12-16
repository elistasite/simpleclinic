<?php
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out(array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (($_GET['action'] ?? '') === 'prices') out(prices_payload());
        out(['error' => 'not_found'], 404);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'method'], 405);

    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) out(['error' => 'too_large'], 413);
    $in = json_decode($raw, true);
    if (!is_array($in)) $in = $_POST;

    if (($in['website'] ?? '') !== '') out(['ok' => true]);            // ловушка для ботов: молча «принимаем»

    $name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
    $service = trim((string)($in['service'] ?? ''));
    $digits = preg_replace('/\D+/', '', (string)($in['phone'] ?? ''));
    if (strlen($digits) === 11 && $digits[0] === '8') $digits = '7' . substr($digits, 1);
    if (strlen($digits) === 10) $digits = '7' . $digits;
    if (mb_strlen($name) < 2 || mb_strlen($name) > 60) out(['error' => 'name'], 422);
    if (strlen($digits) < 10 || strlen($digits) > 15) out(['error' => 'phone'], 422);
    $service = mb_substr($service, 0, 80);

    if (throttled('lead', LEAD_LIMIT_SAFE(), 600)) out(['error' => 'rate'], 429);

    $phone = '+' . $digits;
    db()->prepare('INSERT INTO leads(created_at, name, phone, service, ip_hash) VALUES(?, ?, ?, ?, ?)')
        ->execute([date('Y-m-d H:i:s'), $name, $phone, $service, client_hash()]);
    notify_telegram("Новая заявка с сайта\n$name\n$phone\n$service");
    out(['ok' => true]);
} catch (Throwable $e) {
    error_log('simple-clinic api: ' . $e->getMessage());
    out(['error' => 'server'], 500);
}

function LEAD_LIMIT_SAFE(): int { return defined('LEADS_PER_10_MIN') ? (int)LEADS_PER_10_MIN : 5; }
