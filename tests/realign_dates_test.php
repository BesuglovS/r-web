<?php if (PHP_SAPI !== "cli") { http_response_code(404); exit; } ?>
<?php
/**
 * CLI-тесты миграций v12 → v14:
 *   v13 — даты расписания/архива/истории выравниваются по дню недели
 *         из названия листа (регрессия: «СБ 6.12» при субботе 5.12 ставила
 *         уроки в воскресенье);
 *   v14 — last_dates источников пересобираются из БД-архива, а даты,
 *         снесённые автоочисткой после v13, возвращаются в расписание.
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

function new_pdo(string $db_file): PDO
{
    $pdo = new PDO('sqlite:' . $db_file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout=10000');
    return $pdo;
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

$arch_ins = $pdo->prepare(
    "INSERT INTO schedule_archive
        (source_id, week_key, date, day_of_week, class_name, lesson_num, time_start,
         time_end, subject, teacher, room, parallel_group, archived_at)
     VALUES (13, 's13', ?, ?, ?, 1, '09:00', '09:45', ?, 'Иванов', '204', '', '2026-11-29 00:00:00')"
);
$arch_ins->execute(['2026-12-06', 'суббота', '5Б', 'Физика']);
$arch_ins->execute(['2026-12-03', 'среда', '5А', 'Математика']);
$arch_ins->execute(['2026-12-02', 'среда', '5В', 'Химия']);

$pdo->prepare(
    "INSERT INTO schedule_history
        (version, change_type, date, day_of_week, class_name, lesson_num, time_start,
         time_end, subject, teacher, room, old_room, parallel_group, changed_at)
     VALUES (1, 'added', ?, ?, '5Б', 1, '09:00', '09:45', 'Физика', 'Иванов', '204', '', '', '2026-11-29 00:00:00')"
)->execute(['2026-12-06', 'суббота']);

// ── v13: выравнивание дат ────────────────────────────────────────────────
$pdo->exec('PRAGMA user_version = 12');
$pdo2 = new_pdo($db_file);
init_db($pdo2);

check('схема обновлена до v14', (int)$pdo2->query('PRAGMA user_version')->fetchColumn() === 14);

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

$arch_dates = array_map('strval', $pdo2->query("SELECT date FROM schedule_archive ORDER BY date")->fetchAll(PDO::FETCH_COLUMN));
check('БД-архив выровнен', $arch_dates === ['2026-12-02', '2026-12-02', '2026-12-05']);

$hist = (string)$pdo2->query("SELECT date FROM schedule_history ORDER BY id")->fetchColumn();
check('история выровнена', $hist === '2026-12-05');

// ── v14: восстановление даты, снесённой автоочисткой после v13 ───────────
// Автоочистка смотрела на старые last_dates (без 12-02) и удалила 12-02.
$pdo2->exec("DELETE FROM schedule WHERE date = '2026-12-02'");
$pdo2->prepare(
    "INSERT INTO schedule_sources (id, url, label, is_active, last_dates)
     VALUES (13, 'https://example.test/13', 'тест', 1, ?)"
)->execute([json_encode(['2026-11-30', '2026-12-01', '2026-12-03', '2026-12-05'])]);

$pdo2->exec('PRAGMA user_version = 13');
$pdo3 = new_pdo($db_file);
init_db($pdo3);

$restored = (int)$pdo3->query("SELECT COUNT(*) FROM schedule WHERE date = '2026-12-02'")->fetchColumn();
check('v14: дата 12-02 возвращена из архива', $restored === 2);

$last_dates = json_decode((string)$pdo3->query("SELECT last_dates FROM schedule_sources WHERE id = 13")->fetchColumn(), true);
$last_dates = is_array($last_dates) ? $last_dates : [];
check('v14: last_dates пересобраны из архива (2.12 на месте)', in_array('2026-12-02', $last_dates, true));

$added = (int)$pdo3->query("SELECT COUNT(*) FROM schedule_history WHERE change_type = 'added' AND date = '2026-12-02'")->fetchColumn();
check('v14: возврат уроков записан в историю', $added === 2);

// ── Идемпотентность: повторная миграция ничего не ломает ─────────────────
$pdo3->exec('PRAGMA user_version = 13');
$pdo4 = new_pdo($db_file);
init_db($pdo4);
$restored = (int)$pdo4->query("SELECT COUNT(*) FROM schedule WHERE date = '2026-12-02'")->fetchColumn();
$doubled = (int)$pdo4->query("SELECT COUNT(*) FROM schedule WHERE date = '2026-12-02'")->fetchColumn();
check('повторный запуск идемпотентен', $restored === 2 && $doubled === 2);
$sunday = (int)$pdo4->query("SELECT COUNT(*) FROM schedule WHERE CAST(strftime('%w', date) AS INTEGER) = 0")->fetchColumn();
check('в расписании по-прежнему нет воскресенья', $sunday === 0);

echo "\nИтого: {$checks} проверок, {$failures} провалено\n";
exit($failures > 0 ? 1 : 0);
