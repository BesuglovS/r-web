<?php if (PHP_SAPI !== "cli") { http_response_code(404); exit; } ?>
<?php
/**
 * CLI-тесты миграции v12 → v13: даты расписания/архива/истории выравниваются
 * по дню недели из названия листа.
 *
 * Регрессия: в источнике встретилась опечатка «СБ 6.12» (суббота — 5.12),
 * из-за чего уроки попадали в воскресенье.
 *
 * Запуск: php tests/realign_dates_test.php
 */

$tmp = sys_get_temp_dir() . '/rweb_realign_test';
@mkdir($tmp, 0775, true);
$db_file = $tmp . '/schedule.db';
@unlink($db_file);
@unlink($db_file . '-wal');
@unlink($db_file . '-shm');
putenv('SCHEDULE_DB_PATH=' . $db_file);

require_once __DIR__ . '/../src/db.php';
require_once __DIR__ . '/../src/parser.php';

$failures = 0;
$checks = 0;
function check(string $name, bool $cond): void
{
    global $failures, $checks;
    $checks++;
    echo ($cond ? "  OK    " : "  FAIL  ") . $name . "\n";
    if (!$cond) $failures++;
}

$pdo = get_db();
if ($pdo === null) {
    fwrite(STDERR, "DB fail\n");
    exit(1);
}
init_db($pdo);

// Строки с ошибочной датой: среда 3.12 (на самом деле 2.12), суббота 6.12
// (на самом деле 5.12). Корректная дата (5В, 2.12) не должна меняться.
$ins = $pdo->prepare(
    "INSERT INTO schedule
        (sheet_name, date, day_of_week, class_name, lesson_num, time_start,
         time_end, subject, teacher, room, parallel_group, imported_at)
     VALUES (?, ?, ?, ?, 1, '09:00', '09:45', ?, 'Иванов', '204', '', '2026-11-29 00:00:00')"
);
$ins->execute(['ср 3.12', '2026-12-03', 'среда', '5А', 'Математика']);
$ins->execute(['сб 6.12', '2026-12-06', 'суббота', '5Б', 'Физика']);
$ins->execute(['ср 2.12', '2026-12-02', 'среда', '5В', 'Химия']);

$pdo->prepare(
    "INSERT INTO schedule_archive
        (source_id, week_key, date, day_of_week, class_name, lesson_num, time_start,
         time_end, subject, teacher, room, parallel_group, archived_at)
     VALUES (13, 's13', ?, ?, '5Б', 1, '09:00', '09:45', 'Физика', 'Иванов', '204', '', '2026-11-29 00:00:00')"
)->execute(['2026-12-06', 'суббота']);

$pdo->prepare(
    "INSERT INTO schedule_history
        (version, change_type, date, day_of_week, class_name, lesson_num, time_start,
         time_end, subject, teacher, room, old_room, parallel_group, changed_at)
     VALUES (1, 'added', ?, ?, '5Б', 1, '09:00', '09:45', 'Физика', 'Иванов', '204', '', '', '2026-11-29 00:00:00')"
)->execute(['2026-12-06', 'суббота']);

// Запускаем миграцию v12 → v13 на новом соединении (init_db кешируется по PDO).
$pdo->exec('PRAGMA user_version = 12');
$pdo2 = new PDO('sqlite:' . $db_file);
$pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
init_db($pdo2);

check('схема обновлена до v13', (int)$pdo2->query('PRAGMA user_version')->fetchColumn() === 13);

$by_class = [];
foreach ($pdo2->query("SELECT class_name, date, sheet_name FROM schedule") as $r) {
    $by_class[$r['class_name']] = $r;
}
check('«ср 3.12» → 2.12', ($by_class['5А']['date'] ?? '') === '2026-12-02'
    && ($by_class['5А']['sheet_name'] ?? '') === 'ср 2.12');
check('«сб 6.12» → 5.12 (нет воскресенья)', ($by_class['5Б']['date'] ?? '') === '2026-12-05'
    && ($by_class['5Б']['sheet_name'] ?? '') === 'сб 5.12');
check('корректная дата не изменилась', ($by_class['5В']['date'] ?? '') === '2026-12-02');

$sunday = (int)$pdo2->query("SELECT COUNT(*) FROM schedule WHERE CAST(strftime('%w', date) AS INTEGER) = 0")->fetchColumn();
check('в расписании нет уроков в воскресенье', $sunday === 0);

$arch = $pdo2->query("SELECT date FROM schedule_archive")->fetchColumn();
check('БД-архив выровнен', $arch === '2026-12-05');

$hist = $pdo2->query("SELECT date FROM schedule_history")->fetchColumn();
check('история выровнена', $hist === '2026-12-05');

// Идемпотентность: повторная миграция ничего не меняет.
$pdo2->exec('PRAGMA user_version = 12');
$pdo3 = new PDO('sqlite:' . $db_file);
$pdo3->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
init_db($pdo3);
$sunday = (int)$pdo3->query("SELECT COUNT(*) FROM schedule WHERE CAST(strftime('%w', date) AS INTEGER) = 0")->fetchColumn();
check('повторный запуск идемпотентен', $sunday === 0);

echo "\nИтого: {$checks} проверок, {$failures} провалено\n";
exit($failures > 0 ? 1 : 0);
