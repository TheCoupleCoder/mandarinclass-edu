<?php
/**
 * Activity log (audit_logs), redesigned 2026-12.
 *
 * Every entry says who did what to which record, at which branch, and for a
 * change the before → after values. Only the Owner can read it (the log page
 * and the History panel on record pages). Entries are kept one year.
 *
 * Writing: audit_log($action, $module, $description, $ctx) in functions.php.
 * $ctx (all optional):
 *   'entity'  => ['student', 123]  or ['student', 123, 'Ali bin Abu (KJG001)']
 *   'branch'  => 7                  (worked out from the record when omitted)
 *   'changes' => audit_changes($before, $after, ['field' => 'Label', ...])
 *                or a ready list [['Label', 'old', 'new'], ...]
 */

/** Record types the log knows, with the words and the page that opens one. */
function audit_entity_types(): array
{
    return [
        'student'      => ['Student',      'modules/admin/students/view.php?id='],
        'bill'         => ['Bill',         'modules/admin/billing/view.php?id='],
        'class'        => ['Class',        'modules/admin/classes/students.php?id='],
        'user'         => ['Account',      'modules/admin/users/view.php?id='],
        'teacher'      => ['Teacher',      'modules/account/profile.php?teacher_id='],
        'branch'       => ['Branch',       'modules/admin/branches/edit.php?id='],
        'role'         => ['Role',         'modules/admin/roles/edit.php?id='],
        'package'      => ['Package',      'modules/admin/packages/edit.php?id='],
        'registration' => ['Registration', 'modules/admin/enrolments/view.php?id='],
        'setting'      => ['Setting',      null],
    ];
}

/** Adds the redesign's columns to audit_logs. Safe to run more than once. */
function audit_ensure_schema(PDO $pdo): void
{
    $have = [];
    foreach ($pdo->query("SHOW COLUMNS FROM audit_logs")->fetchAll() as $c) {
        $have[$c['Field']] = true;
    }
    $add = [
        'real_user_id' => "ADD COLUMN real_user_id INT UNSIGNED NULL AFTER user_id",
        'actor_name'   => "ADD COLUMN actor_name VARCHAR(150) NULL AFTER real_user_id",
        'entity_type'  => "ADD COLUMN entity_type VARCHAR(30) NULL AFTER description",
        'entity_id'    => "ADD COLUMN entity_id INT UNSIGNED NULL AFTER entity_type",
        'entity_label' => "ADD COLUMN entity_label VARCHAR(190) NULL AFTER entity_id",
        'branch_id'    => "ADD COLUMN branch_id INT NULL AFTER entity_label",
        'changes'      => "ADD COLUMN changes TEXT NULL AFTER branch_id",
    ];
    $parts = [];
    foreach ($add as $col => $sql) {
        if (!isset($have[$col])) {
            $parts[] = $sql;
        }
    }
    if ($parts) {
        $pdo->exec("ALTER TABLE audit_logs " . implode(', ', $parts));
    }
    $idx = [];
    foreach ($pdo->query("SHOW INDEX FROM audit_logs")->fetchAll() as $i) {
        $idx[$i['Key_name']] = true;
    }
    if (!isset($idx['idx_al_entity'])) {
        $pdo->exec("ALTER TABLE audit_logs ADD INDEX idx_al_entity (entity_type, entity_id)");
    }
    if (!isset($idx['idx_al_branch'])) {
        $pdo->exec("ALTER TABLE audit_logs ADD INDEX idx_al_branch (branch_id)");
    }
}

/**
 * The fields that changed between two rows: [[label, old, new], ...].
 * $labels maps a field to its words, or to [words, formatter] where the
 * formatter turns a raw value into what people read (e.g. 'audit_money').
 */
function audit_changes(array $before, array $after, array $labels): array
{
    $out = [];
    foreach ($labels as $field => $label) {
        $fmt = null;
        if (is_array($label)) {
            [$label, $fmt] = $label;
        }
        if (!array_key_exists($field, $after)) {
            continue;
        }
        $old = $before[$field] ?? null;
        $new = $after[$field];
        if (is_numeric($old) && is_numeric($new) ? (float)$old === (float)$new : (string)$old === (string)$new) {
            continue;
        }
        $out[] = [$label, audit_value($old, $fmt), audit_value($new, $fmt)];
    }
    return $out;
}

/** A value as people read it in the log. */
function audit_value($v, ?callable $fmt = null): string
{
    if ($v === null || $v === '') {
        return '—';
    }
    if ($fmt) {
        return (string)$fmt($v);
    }
    if (is_bool($v)) {
        return $v ? 'Yes' : 'No';
    }
    if (is_array($v)) {
        return implode(', ', array_map('strval', $v)) ?: '—';
    }
    return mb_substr((string)$v, 0, 300);
}

function audit_money($v): string
{
    return 'RM' . number_format((float)$v, 2);
}

function audit_yesno($v): string
{
    return (int)$v ? 'Yes' : 'No';
}

/** Words for a stored code such as PAID or BANK_TRANSFER. */
function audit_words($v): string
{
    return ucfirst(strtolower(str_replace('_', ' ', (string)$v)));
}

/** A short name for a record, kept with the entry so it still reads after the record is gone. */
/** Branch names for a list of ids, e.g. "Puchong, Subang". */
function audit_branch_names(PDO $pdo, array $ids): string
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) {
        return '—';
    }
    $names = $pdo->query('SELECT branch_name FROM branches WHERE id IN (' . implode(',', $ids) . ') ORDER BY branch_name')
        ->fetchAll(PDO::FETCH_COLUMN);
    return $names ? implode(', ', $names) : '—';
}

function audit_entity_label(PDO $pdo, string $type, int $id): ?string
{
    $sql = [
        'student' => "SELECT CONCAT(u.full_name, ' (', s.student_code, ')') FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :id",
        'bill'    => "SELECT CONCAT('#', p.id, ' · ', u.full_name, ' · RM', FORMAT(p.amount_due, 2)) FROM student_class_payments p JOIN students s ON s.id = p.student_id JOIN users u ON u.id = s.user_id WHERE p.id = :id",
        'class'   => "SELECT CONCAT(class_name, ' (', class_code, ')') FROM classes WHERE id = :id",
        'user'    => "SELECT CONCAT(full_name, ' (', username, ')') FROM users WHERE id = :id",
        'teacher' => "SELECT CONCAT(u.full_name, ' (', t.employee_code, ')') FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :id",
        'branch'  => "SELECT branch_name FROM branches WHERE id = :id",
        'role'    => "SELECT name FROM roles WHERE id = :id",
        'package' => "SELECT label FROM packages WHERE id = :id",
        'registration' => "SELECT CONCAT('#', id, ' · ', full_name) FROM enrolment_submissions WHERE id = :id",
    ][$type] ?? null;
    if ($sql === null || $id <= 0) {
        return null;
    }
    try {
        $q = $pdo->prepare($sql);
        $q->execute(['id' => $id]);
        $v = $q->fetchColumn();
        return $v === false || $v === null ? null : mb_substr((string)$v, 0, 190);
    } catch (Throwable $e) {
        return null;
    }
}

/** The branch a record belongs to (a student's first branch), or null. */
function audit_entity_branch(PDO $pdo, string $type, int $id): ?int
{
    $sql = [
        'student' => "SELECT MIN(branch_id) FROM student_branches WHERE student_id = :id",
        'bill'    => "SELECT MIN(sb.branch_id) FROM student_class_payments p JOIN student_branches sb ON sb.student_id = p.student_id WHERE p.id = :id",
        'class'   => "SELECT branch_id FROM classes WHERE id = :id",
        'user'    => "SELECT COALESCE(u.branch_id,
                        (SELECT MIN(sb.branch_id) FROM students s JOIN student_branches sb ON sb.student_id = s.id WHERE s.user_id = u.id),
                        (SELECT MIN(tb.branch_id) FROM teachers t JOIN teacher_branches tb ON tb.teacher_id = t.id WHERE t.user_id = u.id))
                      FROM users u WHERE u.id = :id",
        'branch'  => "SELECT id FROM branches WHERE id = :id",
        'registration' => "SELECT branch_id FROM enrolment_submissions WHERE id = :id",
    ][$type] ?? null;
    if ($sql === null || $id <= 0) {
        return null;
    }
    try {
        $q = $pdo->prepare($sql);
        $q->execute(['id' => $id]);
        $v = $q->fetchColumn();
        return $v === false || $v === null ? null : (int)$v;
    } catch (Throwable $e) {
        return null;
    }
}

/** Entries older than a year are removed (the agreed keeping time). */
function audit_purge(PDO $pdo): void
{
    try {
        $pdo->exec("DELETE FROM audit_logs WHERE created_at < (NOW() - INTERVAL 1 YEAR) LIMIT 5000");
    } catch (Throwable $e) {
    }
}

/** Only the Owner reads the log (never through "Log in as" or a second role). */
function audit_can_read(): bool
{
    return current_user_role() === ROLE_SUPER_ADMIN && empty($_SESSION['impersonator_id']);
}

/** "Ms Chow", or "Owner Name, logged in as Ms Chow". */
function audit_actor_text(array $row): string
{
    $who = (string)($row['full_name'] ?? $row['actor_name'] ?? '');
    if ($who === '') {
        $who = $row['user_id'] ? 'Account #' . (int)$row['user_id'] : 'Visitor / system';
    }
    if (!empty($row['real_user_id'])) {
        $real = (string)($row['real_name'] ?? ('Account #' . (int)$row['real_user_id']));
        return $real . ', logged in as ' . $who;
    }
    return $who;
}

/** The changes of an entry as a small list (HTML, escaped). */
function audit_changes_html(?string $json): string
{
    $list = json_decode((string)$json, true);
    if (!is_array($list) || !$list) {
        return '';
    }
    $h = '<ul class="audit-changes">';
    foreach ($list as $c) {
        if (!is_array($c) || count($c) < 3) {
            continue;
        }
        $h .= '<li><span class="audit-field">' . e((string)$c[0]) . ':</span> '
            . '<span class="audit-old">' . e((string)$c[1]) . '</span> → '
            . '<span class="audit-new">' . e((string)$c[2]) . '</span></li>';
    }
    return $h . '</ul>';
}

/** Link (HTML) to the record an entry is about, or its saved name. */
function audit_entity_html(array $row): string
{
    $type = (string)($row['entity_type'] ?? '');
    if ($type === '') {
        return '';
    }
    $def = audit_entity_types()[$type] ?? [ucfirst($type), null];
    $label = (string)($row['entity_label'] ?? '') ?: ($def[0] . ' #' . (int)$row['entity_id']);
    $text = '<span class="audit-type">' . e($def[0]) . '</span> ' . e($label);
    if ($def[1] && (int)$row['entity_id'] > 0) {
        return '<a href="' . e(rtrim(BASE_URL, '/') . '/' . $def[1] . (int)$row['entity_id']) . '">' . $text . '</a>';
    }
    return $text;
}

/** Shared CSS for the log page and History panels. */
function audit_css(): string
{
    return '<style>
.audit-changes{margin:4px 0 0;padding:0;list-style:none;font-size:13px}
.audit-changes li{margin:2px 0}
.audit-field{color:var(--muted,#6b5e55)}
.audit-old{text-decoration:line-through;color:#9a3412}
.audit-new{color:#166534;font-weight:600}
.audit-type{display:inline-block;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted,#6b5e55);margin-right:2px}
.audit-history{margin-top:16px}
.audit-history summary{cursor:pointer;font-weight:600}
.audit-history ol{list-style:none;padding:0;margin:10px 0 0}
.audit-history li{padding:8px 0;border-top:1px solid rgba(0,0,0,.07)}
.audit-history .audit-when{font-size:12px;color:var(--muted,#6b5e55)}
</style>';
}

/**
 * "History" panel for a record page: the newest entries about it. Shows for
 * the Owner only, and prints nothing for anyone else.
 */
function audit_history_panel(PDO $pdo, string $type, int $id, int $limit = 30): void
{
    if (!audit_can_read() || $id <= 0) {
        return;
    }
    try {
        audit_ensure_schema($pdo);
        $q = $pdo->prepare("
            SELECT al.*, u.full_name, ru.full_name AS real_name
            FROM audit_logs al
            LEFT JOIN users u  ON u.id = al.user_id
            LEFT JOIN users ru ON ru.id = al.real_user_id
            WHERE al.entity_type = :t AND al.entity_id = :id
            ORDER BY al.created_at DESC, al.id DESC
            LIMIT " . (int)$limit
        );
        $q->execute(['t' => $type, 'id' => $id]);
        $rows = $q->fetchAll();
    } catch (Throwable $e) {
        return;
    }
    $all = rtrim(BASE_URL, '/') . '/modules/admin/audit/index.php?type=' . urlencode($type) . '&id=' . $id;
    echo audit_css();
    echo '<details class="content-card audit-history"><summary>History (' . count($rows) . ($rows && count($rows) >= $limit ? '+' : '') . ')</summary>';
    if (!$rows) {
        echo '<p class="muted-text">Nothing recorded yet.</p>';
    } else {
        echo '<ol>';
        foreach ($rows as $r) {
            echo '<li><div class="audit-when">' . e(date('j M Y, g:i a', strtotime((string)$r['created_at']))) . ' · ' . e(audit_actor_text($r)) . '</div>'
                . '<div>' . e((string)$r['description']) . '</div>' . audit_changes_html($r['changes'] ?? null) . '</li>';
        }
        echo '</ol>';
    }
    echo '<p><a href="' . e($all) . '">Open in the activity log</a></p></details>';
}
