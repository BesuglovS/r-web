<?php
/**
 * Минимальный парсер XLSX для расписания.
 * Читает ZIP-архив, sharedStrings, workbook, sheets.
 * Использует DOMDocument+XPath для надёжного разбора XML с namespace-префиксами.
 */

define('ML_NS', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
define('REL_NS', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

function parse_xlsx(string $filepath): array
{
    $zip = new ZipArchive();
    if ($zip->open($filepath) !== true) {
        throw new RuntimeException("Не удалось открыть XLSX: $filepath");
    }

    $strings = read_shared_strings($zip);
    $sheet_map = read_sheet_map($zip);
    $results = [];

    foreach ($sheet_map as $info) {
        $name = $info['name'];

        // Импортируем только листы с датой в названии («ПН 02.09», «пн 7.09»).
        // Листы без даты («вт», «ср», …) не привязать к календарю — пропускаем.
        if (parse_sheet_date($name)['date'] === '') {
            continue;
        }

        $file = $info['file'];
        $data = $zip->getFromName("xl/$file");
        if ($data === false) continue;

        $lessons = parse_sheet($data, $strings, $name);
        $results = array_merge($results, $lessons);
    }

    $zip->close();
    return $results;
}

function xpath_first(DOMXPath $xpath, string $query, ?DOMNode $context = null): ?DOMNode
{
    $list = $xpath->query($query, $context);
    return $list->length > 0 ? $list->item(0) : null;
}

function get_text(DOMXPath $xpath, DOMNode $node): string
{
    // Ячейка может состоять из нескольких <t> (rich text) — конкатенируем все
    $parts = [];
    $t_list = $xpath->query('.//s:t', $node);
    for ($i = 0; $i < $t_list->length; $i++) {
        $parts[] = $t_list->item($i)->textContent;
    }
    return implode('', $parts);
}

function read_shared_strings(ZipArchive $zip): array
{
    $data = $zip->getFromName('xl/sharedStrings.xml');
    if ($data === false) return [];

    $doc = new DOMDocument();
    // LIBXML_NONET — запрет сетевых загрузок сущностей (XXE-оборона:
    // XLSX приходит из внешнего источника)
    if (!$doc->loadXML($data, LIBXML_NONET | LIBXML_COMPACT)) return [];

    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('s', ML_NS);

    $strings = [];
    $si_list = $xpath->query('//s:si');
    for ($i = 0; $i < $si_list->length; $i++) {
        $strings[] = get_text($xpath, $si_list->item($i));
    }
    return $strings;
}

function read_sheet_map(ZipArchive $zip): array
{
    $wb = $zip->getFromName('xl/workbook.xml');
    if ($wb === false) return [];

    $rels_data = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($rels_data === false) return [];

    $rid_map = [];
    $doc = new DOMDocument();
    if ($doc->loadXML($rels_data, LIBXML_NONET | LIBXML_COMPACT)) {
        foreach ($doc->getElementsByTagName('Relationship') as $rel) {
            $rid_map[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }
    }

    $doc2 = new DOMDocument();
    if (!$doc2->loadXML($wb, LIBXML_NONET | LIBXML_COMPACT)) return [];

    $xpath = new DOMXPath($doc2);
    $xpath->registerNamespace('s', ML_NS);
    $xpath->registerNamespace('r', REL_NS);

    $sheets = [];
    foreach ($xpath->query('//s:sheet') as $sheet) {
        $name = $sheet->getAttribute('name');
        $rid = $sheet->getAttributeNS(REL_NS, 'id');
        $file = $rid_map[$rid] ?? '';
        if ($file) {
            $sheets[] = ['name' => $name, 'file' => $file];
        }
    }
    return $sheets;
}

function col_to_index(string $col): int
{
    $col = strtoupper(trim($col));
    $result = 0;
    for ($i = 0; $i < strlen($col); $i++) {
        $result = $result * 26 + (ord($col[$i]) - ord('A') + 1);
    }
    return $result - 1;
}

function parse_sheet(string $xml_data, array $strings, string $sheet_name): array
{
    $doc = new DOMDocument();
    if (!$doc->loadXML($xml_data, LIBXML_NONET | LIBXML_COMPACT)) return [];

    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('s', ML_NS);

    $rows = [];
    $row_list = $xpath->query('//s:row');
    for ($ri = 0; $ri < $row_list->length; $ri++) {
        $row = $row_list->item($ri);
        $rn = (int)$row->getAttribute('r');
        $cells = [];

        $c_list = $xpath->query('.//s:c', $row);
        for ($ci = 0; $ci < $c_list->length; $ci++) {
            $c = $c_list->item($ci);
            $ref = $c->getAttribute('r');
            $col_letter = preg_replace('/\d+/', '', $ref);
            $col_idx = col_to_index($col_letter);
            $type = $c->getAttribute('t');
            $v = '';

            $v_node = xpath_first($xpath, './/s:v', $c);
            if ($v_node) {
                $v = $v_node->textContent;
                if ($type === 's' && is_numeric($v)) {
                    $idx = (int)$v;
                    $v = $strings[$idx] ?? '';
                }
            } elseif ($type === 'inlineStr') {
                // Инлайн-строки (<is><t>…</t></is>): один файл может смешивать
                // способы хранения (часть ячеек — shared strings, часть inline).
                // Без этого ветки такие ячейки читались как пустые и терялись.
                $v = get_text($xpath, $c);
            }
            $cells[$col_idx] = $v;
        }
        $rows[$rn] = $cells;
    }
    ksort($rows);

    // Handle merged cells: fill empty cells with value from top-left of merge range
    // Only vertical merges (consecutive identical lessons) — skip horizontal to avoid duplicates
    $merge_list = $xpath->query('//s:mergeCells/s:mergeCell');
    if ($merge_list && $merge_list->length > 0) {
        for ($mi = 0; $mi < $merge_list->length; $mi++) {
            $ref = $merge_list->item($mi)->getAttribute('ref');
            if (!preg_match('/^([A-Z]+)(\d+):([A-Z]+)(\d+)$/', $ref, $m)) continue;

            $start_col = col_to_index($m[1]);
            $start_row = (int)$m[2];
            $end_col   = col_to_index($m[3]);
            $end_row   = (int)$m[4];

            // Skip horizontal-only merges
            if ($start_row === $end_row) continue;

            $val = $rows[$start_row][$start_col] ?? '';
            if ($val === '') continue;

            for ($r = $start_row + 1; $r <= $end_row; $r++) {
                if (!isset($rows[$r])) $rows[$r] = [];
                if (empty($rows[$r][$start_col])) {
                    $rows[$r][$start_col] = $val;
                }
            }
        }
    }

    $blocks = extract_blocks($rows);
    $lessons = [];
    $sheet_day = parse_sheet_date($sheet_name)['day_of_week'];

    foreach ($blocks as $block) {
        // Блок с чужим днём недели в левом верхнем углу (не совпадает с днём
        // в названии листа) — не импортируем: его данные относятся к другому дню.
        if ($sheet_day !== '' && !empty($block['day'])
            && mb_strtolower($block['day']) !== $sheet_day) {
            continue;
        }

        $class_name = $block['class'];
        foreach ($block['lessons'] as $lesson) {
            $parsed = parse_lesson_cell($lesson['cell'] ?? '');
            if (!$parsed) continue;

            $lessons[] = [
                'sheet_name'    => $sheet_name,
                'class_name'    => $class_name,
                'lesson_num'    => $lesson['num'],
                'time_start'    => $lesson['time_start'],
                'time_end'      => $lesson['time_end'],
                'subject'       => $parsed['subject'],
                'teacher'       => $parsed['teacher'],
                'room'          => $parsed['room'],
                'parallel_group'=> $parsed['group'],
            ];
        }
    }

    return $lessons;
}

/**
 * Извлекает блоки уроков из строк таблицы.
 * «Пояс» — группа колонок одного класса (день/время, №, предмет, резерв).
 * Начала поясов определяются динамически: по колонкам с названиями дней
 * недели в заголовках, где встречаются строки со временем. Это работает
 * и со сдвинутой разметкой (например, «пн 7.09» — вся сетка с колонки B).
 * Строка-заголовок содержит имена классов в каждом поясе.
 * Строка-урок содержит время, номер и предмет в каждом поясе.
 * Пустая строка — разделитель блоков (все пояса).
 */
function extract_blocks(array $rows): array
{
    // Единый паттерн времени «ЧЧ:ММ-ЧЧ:ММ» — допускаем пробелы вокруг дефиса
    // и однозначные часы («9:00-10:45»), чтобы не терять уроки из-за формата.
    $time_pattern = '/^\s*\d{1,2}:\d{2}\s*-\s*\d{1,2}:\d{2}\s*$/';
    $day_pattern = '/^(ПОНЕДЕЛЬНИК|ВТОРНИК|СРЕДА|ЧЕТВЕРГ|ПЯТНИЦА|СУББОТА|ВОСКРЕСЕНЬЕ)$/u';
    $class_pattern = '/^\d{1,2}[А-Я]$/u';

    // Колонки, где встречаются названия дней недели
    $day_cols = [];
    foreach ($rows as $cells) {
        foreach ($cells as $col => $val) {
            if ($val !== '' && preg_match($day_pattern, $val)) {
                $day_cols[(int)$col] = true;
            }
        }
    }

    // Пояс = колонка с днём недели, в которой есть строки со временем
    // (отсекаем случайные «дни» не в разметке расписания)
    $bands = [];
    foreach (array_keys($day_cols) as $off) {
        foreach ($rows as $cells) {
            $v = $cells[$off] ?? '';
            if ($v !== '' && preg_match($time_pattern, $v)) {
                $bands[] = ['offset' => (int)$off, 'class' => null, 'day' => '', 'lessons' => [], 'skip' => false];
                break;
            }
        }
    }
    if (empty($bands)) {
        return [];
    }
    usort($bands, fn($a, $b) => $a['offset'] <=> $b['offset']);

    $completed_blocks = [];

    // Заголовки — по-поясные: строка-заголовок одной полосы не должна
    // обрывать обработку данных остальных полос этой же строки (иначе сдвинутая
    // на пару строк полоса «съедает» уроки соседних классов).
    foreach ($rows as $rn => $cells) {
        $is_header_any = false;
        $band_classes = [];
        $band_days = [];
        foreach ($bands as $bi => $band) {
            $go = $band['offset'];
            $cell0 = $cells[$go] ?? '';
            $cell2 = $cells[$go + 2] ?? '';
            if ($cell0 && preg_match($day_pattern, $cell0)
                && $cell2 && preg_match($class_pattern, $cell2)) {
                $band_classes[$bi] = $cell2;
                // День недели из левого верхнего угла блока — сверяется с
                // днём из названия листа, чтобы не импортировать чужой блок.
                $band_days[$bi] = $cell0;
                $is_header_any = true;
            } else {
                $band_classes[$bi] = null;
                $band_days[$bi] = null;
            }
        }

        // Check if this is an empty row (no time in any band)
        $has_time = false;
        foreach ($bands as $band) {
            $go = $band['offset'];
            $cell0 = $cells[$go] ?? '';
            if ($cell0 && preg_match($time_pattern, $cell0)) {
                $has_time = true;
                break;
            }
        }

        if (!$is_header_any && !$has_time) {
            // Separator: save all active bands (класс сохраняем — блок продолжается)
            foreach ($bands as $bi => $band) {
                if ($band['class'] && !empty($band['lessons'])) {
                    $completed_blocks[] = [
                        'class'   => $band['class'],
                        'day'     => $band['day'],
                        'lessons' => $band['lessons'],
                    ];
                    $bands[$bi]['lessons'] = [];
                }
            }
            continue;
        }

        // По-поясная обработка строки
        foreach ($bands as $bi => $band) {
            $go = $band['offset'];

            // Заголовок принадлежит только этой полосе: финализируем её буфер
            // и меняем её класс. Остальные полосы обрабатываются ниже как данные.
            if ($band_classes[$bi] !== null) {
                if ($band['class'] && !empty($band['lessons'])) {
                    $completed_blocks[] = [
                        'class'   => $band['class'],
                        'day'     => $band['day'],
                        'lessons' => $band['lessons'],
                    ];
                }
                // Полоса вне основного блока с дублирующим классом (например,
                // «5Ж» справа от сетки 5-х классов) — не импортируем:
                // класс уже занят другой активной полосой.
                $dup = false;
                foreach ($bands as $oj => $other) {
                    if ($oj !== $bi && !$other['skip'] && $other['class'] === $band_classes[$bi]) {
                        $dup = true;
                        break;
                    }
                }
                $bands[$bi]['class'] = $dup ? null : $band_classes[$bi];
                $bands[$bi]['day'] = $band_days[$bi] ?? '';
                $bands[$bi]['skip'] = $dup;
                $bands[$bi]['lessons'] = [];
                continue;
            }

            if (empty($band['class']) || !empty($band['skip'])) continue;

            $time_cell = $cells[$go] ?? '';
            if (!$time_cell || !preg_match($time_pattern, $time_cell)) continue;

            $num_cell = $cells[$go + 1] ?? '';
            $lesson_cell = $cells[$go + 2] ?? '';
            $alt_cell = $cells[$go + 3] ?? '';

            if (!$lesson_cell && !$alt_cell) continue;

            // Время строго в формате «ЧЧ:ММ-ЧЧ:ММ» (допускаем пробелы вокруг дефиса)
            if (!preg_match('/^\s*(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})\s*$/', $time_cell, $tm)) {
                continue; // некорректная ячейка времени — пропускаем, не роняя импорт
            }
            $time_start = $tm[1];
            $time_end = $tm[2];
            $num = is_numeric($num_cell) ? (int)$num_cell : 0;

            if ($lesson_cell) {
                $bands[$bi]['lessons'][] = [
                    'num'        => $num,
                    'time_start' => $time_start,
                    'time_end'   => $time_end,
                    'cell'       => $lesson_cell,
                ];
            }
            if ($alt_cell) {
                $bands[$bi]['lessons'][] = [
                    'num'        => $num,
                    'time_start' => $time_start,
                    'time_end'   => $time_end,
                    'cell'       => $alt_cell,
                ];
            }
        }
    }

    // Save remaining active bands
    foreach ($bands as $bi => $band) {
        if ($band['class'] && !empty($band['lessons'])) {
            $completed_blocks[] = [
                'class'   => $band['class'],
                'day'     => $band['day'],
                'lessons' => $band['lessons'],
            ];
        }
    }

    return $completed_blocks;
}

function parse_lesson_cell(string $cell): ?array
{
    $cell = trim($cell);
    if ($cell === '') return null;

    $parts = preg_split('/\//', $cell, -1, PREG_SPLIT_NO_EMPTY);
    if (count($parts) < 2) {
        return [
            'subject' => $cell,
            'teacher' => '',
            'room'    => '',
            'group'   => null,
        ];
    }

    $teacher_part = array_pop($parts);
    $subject_part = implode('/', $parts);

    $teacher = $teacher_part;
    $room = '';
    $group = null;

    // Последний сегмент может быть чистой группой: «Физика/Сидоров (205)/(1.2)».
    // Тогда предыдущий сегмент — учитель (и кабинет).
    if (preg_match('/^\(([А-Яа-яёЁ0-9]+\.[А-Яа-яёЁ0-9]+)\)$/', $teacher_part, $gm)) {
        $group = $gm[1];
        $teacher_part = array_pop($parts) ?? '';
        $subject_part = implode('/', $parts);
        $teacher = $teacher_part;
    }

    if (preg_match('/^(.+?)\s*\(([^)]+)\)\s*$/', $teacher_part, $m)) {
        $teacher = trim($m[1]);
        $room = trim($m[2]);
    }

    if (preg_match('/\(([А-Яа-яёЁ0-9]+\.[А-Яа-яёЁ0-9]+)\)\s*$/', $subject_part, $gm)) {
        $group = $gm[1];
        $subject_part = trim(preg_replace('/\(' . preg_quote($gm[1], '/') . '\)\s*$/', '', $subject_part));
    }

    return [
        'subject' => $subject_part,
        'teacher' => $teacher,
        'room'    => $room,
        'group'   => $group,
    ];
}

/**
 * Номер дня недели по русскому названию (ISO: 1 — понедельник … 7 — воскресенье).
 * 0 — день не распознан.
 */
function sheet_weekday_number(string $day_of_week): int
{
    static $map = [
        'понедельник' => 1, 'вторник' => 2, 'среда' => 3, 'четверг' => 4,
        'пятница' => 5,     'суббота' => 6,  'воскресенье' => 7,
    ];
    return $map[mb_strtolower(trim($day_of_week))] ?? 0;
}

/**
 * Сдвигает дату на тот же день недели внутри той же недели (пн–вс).
 *
 * В названиях листов источника встречаются опечатки: «СР 3.12», хотя среда —
 * 2.12, из-за чего уроки попадают на соседние дни, а «СБ 6.12» оказывается
 * в воскресенье. День недели в названии листа считаем приоритетным.
 * Если день не распознан или дата некорректна — возвращаем дату как есть.
 */
function align_date_to_weekday(string $date, string $day_of_week): string
{
    $want = sheet_weekday_number($day_of_week);
    if ($date === '' || $want === 0) {
        return $date;
    }

    $dt = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) {
        return $date;
    }

    $diff = $want - (int)$dt->format('N');
    if ($diff !== 0) {
        $dt->modify(($diff > 0 ? '+' : '') . $diff . ' days');
    }
    return $dt->format('Y-m-d');
}

function parse_sheet_date(string $sheet_name): array
{
    $day_map = [
        'пн' => 'понедельник', 'вт' => 'вторник', 'ср' => 'среда',
        'чт' => 'четверг',     'пт' => 'пятница', 'сб' => 'суббота',
        'вс' => 'воскресенье',
    ];

    $short = mb_strtolower(mb_substr($sheet_name, 0, 2));
    $day_of_week = $day_map[$short] ?? '';

    if (preg_match('/(\d{1,2})\.(\d{1,2})/', $sheet_name, $dm)) {
        $day = (int)$dm[1];
        $month = (int)$dm[2];

        // Расчёты «сегодня/года» — в самарском времени (UTC+4), а не в TZ
        // сервера: на проде TZ обычно UTC, и в новогоднюю ночь (00:00–04:00
        // по Самаре) эвристика учебного года могла выбрать неверный год.
        $now = new DateTime('now', new DateTimeZone('Europe/Samara'));
        $sixMonthsAgo = (new DateTime('now', new DateTimeZone('Europe/Samara')))->modify('-6 months');
        $oneYearAhead = (new DateTime('now', new DateTimeZone('Europe/Samara')))->modify('+1 year');

        // Валидация: месяц 1-12, день допустим для месяца — иначе мусорная
        // дата вроде «2026-45-67» попала бы в БД и сломала выборку.
        // Год-кандидат вычисляем ДО проверки: «29.02» валиден только в
        // високосный год-кандидат (проверка по текущему году отвергла бы
        // корректный лист на 29 февраля следующего года).
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return ['date' => '', 'day_of_week' => $day_of_week];
        }

        $year = (int)$now->format('Y');
        if (!checkdate($month, $day, $year)) {
            // 29.02 в невисокосный текущий год — пробуем следующий
            if (!checkdate($month, $day, $year + 1)) {
                return ['date' => '', 'day_of_week' => $day_of_week];
            }
            $year++;
        }
        // Учебный год: если дата листа уже в далёком прошлом (более 6 месяцев назад),
        // она относится к следующему учебному году (например, «ПН 15.01»,
        // импортированный в декабре, — это январь будущего года; «ПН 01.09»
        // в мае — сентябрь будущего года).
        $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
        if ($candidate < $sixMonthsAgo->format('Y-m-d')) {
            $year++;
            // После инкремента года дата обязана остаться валидной
            // (29.02 → невисокосный год невозможен здесь: кандидаты отличаются
            // не более чем на год, один из них високосный — проверено выше,
            // но перестраховываемся)
            if (!checkdate($month, $day, $year)) {
                return ['date' => '', 'day_of_week' => $day_of_week];
            }
            // Пересчитываем ПОСЛЕ инкремента года
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
        }
        // Защита от опечаток: дата дальше чем на год вперёд — явно ошибочная
        if ($candidate > $oneYearAhead->format('Y-m-d')) {
            return ['date' => '', 'day_of_week' => $day_of_week];
        }
        $date = $candidate;
        // День недели из названия листа приоритетнее цифр даты: опечатка
        // вроде «СБ 6.12» (суббота — 5.12) иначе ставит уроки на воскресенье.
        $date = align_date_to_weekday($date, $day_of_week);
    } else {
        $date = '';
    }

    return ['date' => $date, 'day_of_week' => $day_of_week];
}
