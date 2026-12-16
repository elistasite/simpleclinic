<?php
// ===== Настройки Simple Clinic =====
// Папка с базой данных. Лучше держать её ВНЕ публичной папки сайта,
// например: dirname(__DIR__) . '/clinic-data'. Если оставить как есть — внутри уже лежит .htaccess, закрывающий доступ.
define('DATA_DIR', __DIR__ . '/data');

// Случайная часть имени файла базы (на случай, если хостинг не читает .htaccess). Не меняйте после запуска.
define('DB_FILE_KEY', '80fd9f6c9a485b26e10f');

// Пароль администратора по умолчанию задаётся хешем. Сменить пароль можно в админке (раздел «Пароль»).
define('ADMIN_PASSWORD_HASH', '$2y$10$JIrjeSohQvoM/u.ILMLa8OQJVoZokI65yqQjVx3BUhZ9.hMElUUeS');

// Уведомления о новых заявках в Telegram (необязательно). Оставьте пустыми, если не нужно.
define('TELEGRAM_BOT_TOKEN', '');
define('TELEGRAM_CHAT_ID', '');

// Сколько заявок в 10 минут можно отправить с одного адреса.
define('LEADS_PER_10_MIN', 5);

date_default_timezone_set('Europe/Moscow');
