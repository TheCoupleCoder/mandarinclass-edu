<?php
$pageTitle = 'Attendance Board';

require_once __DIR__ . '/../../../includes/header.php';

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}
require_feature('module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacherId = null;

$selectedDate = $_GET['date'] ?? date('Y-m-d');

function classColor($classId)
{
    $colors = [
        ['bg' => '#FFF4DF', 'border' => '#FFA726'],
        ['bg' => '#E3F2FD', 'border' => '#42A5F5'],
        ['bg' => '#E8F5E9', 'border' => '#66BB6A'],
        ['bg' => '#F3E5F5', 'border' => '#AB47BC'],
        ['bg' => '#DDF6F9', 'border' => '#25CBD6'],
        ['bg' => '#FCE4EC', 'border' => '#EC407A'],
        ['bg' => '#F1F8E9', 'border' => '#9CCC65'],
        ['bg' => '#E0F7FA', 'border' => '#26C6DA'],
        ['bg' => '#FFFDE7', 'border' => '#FFCA28'],
        ['bg' => '#EDE7F6', 'border' => '#7E57C2']
    ];

    return $colors[$classId % count($colors)];
}

function getSessionDateForSelectedWeek(string $selectedDate, string $dayOfWeek): string
{
    $dayMap = [
        'MONDAY' => 1,
        'TUESDAY' => 2,
        'WEDNESDAY' => 3,
        'THURSDAY' => 4,
        'FRIDAY' => 5,
        'SATURDAY' => 6,
        'SUNDAY' => 7
    ];

    $selectedTimestamp = strtotime($selectedDate);
    $selectedDayNumber = (int)date('N', $selectedTimestamp);

    $mondayTimestamp = strtotime('-' . ($selectedDayNumber - 1) . ' days', $selectedTimestamp);

    $targetOffset = $dayMap[$dayOfWeek] - 1;

    return date('Y-m-d', strtotime('+' . $targetOffset . ' days', $mondayTimestamp));
}

if ($isTeacher) {
    $stmt = $pdo->prepare("
        SELECT id 
        FROM teachers 
        WHERE user_id = :user_id 
        LIMIT 1
    ");
    $stmt->execute([
        'user_id' => $_SESSION['user_id']
    ]);

    $teacher = $stmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $teacherId = $teacher['id'];

    $branchStmt = $pdo->prepare("
        SELECT DISTINCT 
            b.id,
            b.branch_name,
            b.branch_code
        FROM branches b
        INNER JOIN classes c ON b.id = c.branch_id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.teacher_id = :teacher_id
          AND c.status = 'ACTIVE'
          AND cs.status = 'ACTIVE'
          AND b.status = 'ACTIVE'
        ORDER BY b.branch_name
    ");

    $branchStmt->execute([
        'teacher_id' => $teacherId
    ]);
} else {
    $branchStmt = $pdo->query("
        SELECT DISTINCT 
            b.id,
            b.branch_name,
            b.branch_code
        FROM branches b
        INNER JOIN classes c ON b.id = c.branch_id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.status = 'ACTIVE'
          AND cs.status = 'ACTIVE'
          AND b.status = 'ACTIVE'
        ORDER BY b.branch_name
    ");
}

$branches = $branchStmt->fetchAll();

$selectedBranchId = (int)($_GET['branch_id'] ?? 0);

if ($selectedBranchId === 0 && !empty($branches)) {
    $selectedBranchId = (int)$branches[0]['id'];
}

$selectedBranch = null;

foreach ($branches as $branch) {
    if ((int)$branch['id'] === $selectedBranchId) {
        $selectedBranch = $branch;
        break;
    }
}

$sessions = [];

if ($selectedBranch) {
    if ($isTeacher) {
        $stmt = $pdo->prepare("
            SELECT 
                cs.id AS class_session_id,
                cs.day_of_week,
                cs.start_time,
                cs.end_time,
                c.id AS class_id,
                c.class_code,
                c.class_name,
                b.branch_name,
                b.branch_code,
                u.full_name AS teacher_name,
                COUNT(sc.student_id) AS student_count
            FROM class_sessions cs
            INNER JOIN classes c ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.teacher_id = :teacher_id
              AND c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
              AND cs.status = 'ACTIVE'
            GROUP BY 
                cs.id,
                cs.day_of_week,
                cs.start_time,
                cs.end_time,
                c.id,
                c.class_code,
                c.class_name,
                b.branch_name,
                b.branch_code,
                u.full_name
            ORDER BY 
                FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                cs.start_time
        ");

        $stmt->execute([
            'teacher_id' => $teacherId,
            'branch_id' => $selectedBranchId
        ]);
    } else {
        $stmt = $pdo->prepare("
            SELECT 
                cs.id AS class_session_id,
                cs.day_of_week,
                cs.start_time,
                cs.end_time,
                c.id AS class_id,
                c.class_code,
                c.class_name,
                b.branch_name,
                b.branch_code,
                u.full_name AS teacher_name,
                COUNT(sc.student_id) AS student_count
            FROM class_sessions cs
            INNER JOIN classes c ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
              AND cs.status = 'ACTIVE'
            GROUP BY 
                cs.id,
                cs.day_of_week,
                cs.start_time,
                cs.end_time,
                c.id,
                c.class_code,
                c.class_name,
                b.branch_name,
                b.branch_code,
                u.full_name
            ORDER BY 
                FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                cs.start_time
        ");

        $stmt->execute([
            'branch_id' => $selectedBranchId
        ]);
    }

    $sessions = $stmt->fetchAll();
}

$days = [
    'MONDAY' => 'Monday',
    'TUESDAY' => 'Tuesday',
    'WEDNESDAY' => 'Wednesday',
    'THURSDAY' => 'Thursday',
    'FRIDAY' => 'Friday',
    'SATURDAY' => 'Saturday',
    'SUNDAY' => 'Sunday'
];

$sessionsByDay = [];

foreach ($days as $dayKey => $dayLabel) {
    $sessionsByDay[$dayKey] = [];
}

foreach ($sessions as $session) {
    $sessionsByDay[$session['day_of_week']][] = $session;
}

$visibleDays = [];

foreach ($sessionsByDay as $dayKey => $daySessions) {
    if (!empty($daySessions)) {
        $visibleDays[$dayKey] = $days[$dayKey];
    }
}

$currentDayKey = strtoupper(date('l', strtotime($selectedDate)));
$defaultOpenDay = null;

if (isset($visibleDays[$currentDayKey])) {
    $defaultOpenDay = $currentDayKey;
} elseif (!empty($visibleDays)) {
    $defaultOpenDay = array_key_first($visibleDays);
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<style>
    .attendance-toolbar {
        margin-bottom: 24px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }

    .branch-filter {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 20px;
    }

    .branch-filter select,
    .branch-filter input[type="date"] {
        padding: 10px 14px;
        border: 1px solid #d8cabb;
        border-radius: 8px;
        min-width: 220px;
        background: #f9f3ec;
        font-family: 'Inter', Arial, sans-serif;
        color: #2c160d;
    }

    .branch-filter button {
        padding: 10px 20px;
        border: none;
        background: #2c160d;
        color: #f5eee4;
        border-radius: 8px;
        cursor: pointer;
        font-weight: 600;
        font-family: 'Inter', Arial, sans-serif;
        transition: background 0.18s ease;
    }

    .branch-filter button:hover {
        background: #1a0d07;
    }

    .attendance-accordion {
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    .day-section {
        background: #fffaf5;
        border: 1px solid #e8ddd3;
        border-radius: 16px;
        overflow: hidden;
    }

    .day-toggle {
        width: 100%;
        border: none;
        background: #f5eee4;
        padding: 16px 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        cursor: pointer;
        text-align: left;
        font-family: 'Inter', Arial, sans-serif;
        transition: background 0.15s ease;
    }

    .day-toggle:hover {
        background: #ede3d8;
    }

    .day-title-wrap {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .chevron {
        font-size: 14px;
        transition: transform 0.2s ease;
        color: #6d584a;
    }

    .day-section.open .chevron {
        transform: rotate(90deg);
    }

    .day-title {
        font-size: 16px;
        font-weight: 700;
        color: #2c160d;
        font-family: 'Playfair Display', serif;
    }

    .class-count {
        font-size: 11px;
        background: rgba(139, 69, 30, 0.12);
        color: #6e3415;
        border-radius: 999px;
        padding: 5px 12px;
        font-weight: 700;
        letter-spacing: 0.3px;
    }

    .day-content {
        display: none;
        padding: 16px;
    }

    .day-section.open .day-content {
        display: block;
    }

    .class-list {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(290px, 1fr));
        gap: 14px;
    }

    .class-card {
        display: block;
        background: #fffaf5;
        border-left: 5px solid #8b451e;
        border-radius: 14px;
        padding: 16px;
        text-decoration: none;
        color: inherit;
        box-shadow: 0 4px 14px rgba(44, 22, 13, 0.08);
        transition: all 0.18s ease;
    }

    .class-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 8px 24px rgba(44, 22, 13, 0.14);
        text-decoration: none;
        color: inherit;
    }

    .class-card-title {
        font-size: 15px;
        font-weight: 700;
        color: #2c160d;
        margin-bottom: 6px;
        line-height: 1.3;
        font-family: 'Playfair Display', serif;
    }

    .class-card-code {
        font-size: 11px;
        color: #6d584a;
        font-weight: 700;
        margin-bottom: 12px;
        letter-spacing: 0.5px;
        text-transform: uppercase;
    }

    .class-detail {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        font-size: 13px;
        color: #3f2416;
        margin-bottom: 7px;
        line-height: 1.4;
    }

    .class-detail-label {
        font-weight: 700;
        color: #2c160d;
        min-width: 60px;
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.3px;
    }

    .class-card-footer {
        margin-top: 14px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
        padding-top: 12px;
        border-top: 1px solid #e8ddd3;
    }

    .student-pill {
        background: rgba(139, 69, 30, 0.08);
        border: 1px solid rgba(139, 69, 30, 0.15);
        color: #6e3415;
        font-size: 12px;
        font-weight: 700;
        padding: 5px 10px;
        border-radius: 999px;
    }

    .view-pill {
        color: #8b451e;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: 0.2px;
    }

    .empty-calendar-message {
        padding: 24px;
        color: #6d584a;
        background: #f5eee4;
        border-radius: 12px;
        font-style: italic;
    }

    .quick-actions {
        display: flex;
        gap: 10px;
        margin-bottom: 18px;
        flex-wrap: wrap;
    }

    .quick-action-btn {
        border: 1px solid #d8cabb;
        background: #fffaf5;
        color: #3f2416;
        padding: 8px 14px;
        border-radius: 8px;
        cursor: pointer;
        font-size: 13px;
        font-weight: 600;
        font-family: 'Inter', Arial, sans-serif;
        transition: all 0.15s ease;
    }

    .quick-action-btn:hover {
        background: #f5eee4;
        border-color: #8b451e;
        color: #6e3415;
    }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Board</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="attendance-toolbar">
                <div>
                    <h2 style="margin-bottom:6px;">Weekly Class Board</h2>
                    <p style="margin:0;color:#627d98;">
                        Select a branch and week date. Each session will use the correct date based on its scheduled day.
                    </p>
                </div>
            </div>

            <?php if (empty($branches)): ?>
                <p class="empty-calendar-message">No branch with active classes available.</p>
            <?php else: ?>
                <form method="get" class="branch-filter">
                    <label><strong>Branch:</strong></label>

                    <select name="branch_id">
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (int)$branch['id'] === $selectedBranchId ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label><strong>Week Date:</strong></label>
                    <input type="date" name="date" value="<?php echo e($selectedDate); ?>">

                    <button type="submit">View</button>
                </form>

                <h3 style="margin:24px 0 8px;">
                    <?php echo e($selectedBranch['branch_name']); ?>
                    <small style="font-size:14px;color:#777;">
                        (<?php echo e($selectedBranch['branch_code']); ?>)
                    </small>
                </h3>

                <p style="color:#627d98;margin-top:0;">
                    Attendance Date:
                    <strong><?php echo e($selectedDate); ?></strong>
                </p>

                <?php if (empty($sessions)): ?>
                    <p class="empty-calendar-message">No active class sessions found for this branch.</p>
                <?php elseif (empty($visibleDays)): ?>
                    <p class="empty-calendar-message">No class schedule available.</p>
                <?php else: ?>
                    <div class="quick-actions">
                        <button type="button" class="quick-action-btn" onclick="openAllDays()">Expand All</button>
                        <button type="button" class="quick-action-btn" onclick="closeAllDays()">Collapse All</button>
                    </div>

                    <div class="attendance-accordion">
                        <?php foreach ($visibleDays as $dayKey => $dayLabel): ?>
                            <?php
                            $daySessions = $sessionsByDay[$dayKey];
                            $isOpen = $dayKey === $defaultOpenDay;
                            ?>

                            <div class="day-section <?php echo $isOpen ? 'open' : ''; ?>" data-day-section>
                                <button type="button" class="day-toggle" onclick="toggleDay(this)">
                                    <div class="day-title-wrap">
                                        <span class="chevron">▶</span>
                                        <span class="day-title"><?php echo e($dayLabel); ?></span>
                                    </div>

                                    <span class="class-count">
                                        <?php echo count($daySessions); ?> sessions
                                    </span>
                                </button>

                                <div class="day-content">
                                    <div class="class-list">
                                        <?php foreach ($daySessions as $session): ?>
                                            <?php $color = classColor((int)$session['class_id']); ?>

                                            <?php
                                            $sessionDate = getSessionDateForSelectedWeek($selectedDate, $session['day_of_week']);
                                            ?>

                                            <a
                                                href="view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($selectedDate); ?>"
                                                class="class-card"
                                                style="background:<?php echo $color['bg']; ?>;border-color:<?php echo $color['border']; ?>;"
                                            >
                                                <div class="class-card-title">
                                                    <?php echo e($session['class_name']); ?>
                                                </div>

                                                <div class="class-card-code">
                                                    <?php echo e($session['class_code']); ?>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Date</span>
                                                    <span><?php echo e($sessionDate); ?></span>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Time</span>
                                                    <span>
                                                        <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                                        -
                                                        <?php echo e(substr($session['end_time'], 0, 5)); ?>
                                                    </span>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Teacher</span>
                                                    <span><?php echo e($session['teacher_name'] ?? '-'); ?></span>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Branch</span>
                                                    <span><?php echo e($session['branch_name']); ?></span>
                                                </div>

                                                <div class="class-card-footer">
                                                    <span class="student-pill">
                                                        <?php echo e($session['student_count']); ?> students
                                                    </span>

                                                    <span class="view-pill">
                                                        View Attendance →
                                                    </span>
                                                </div>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<script>
    function toggleDay(button) {
        const section = button.closest('[data-day-section]');
        section.classList.toggle('open');
    }

    function openAllDays() {
        document.querySelectorAll('[data-day-section]').forEach(function (section) {
            section.classList.add('open');
        });
    }

    function closeAllDays() {
        document.querySelectorAll('[data-day-section]').forEach(function (section) {
            section.classList.remove('open');
        });
    }
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>