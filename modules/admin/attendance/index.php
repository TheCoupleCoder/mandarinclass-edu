<?php
$pageTitle = 'Attendance Calendar';

require_once __DIR__ . '/../../../includes/header.php';

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacherId = null;

function timeToMinutes($time)
{
    $parts = explode(':', $time);
    return ((int)$parts[0] * 60) + (int)$parts[1];
}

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

function calculateOverlapLayout($classes)
{
    usort($classes, function ($a, $b) {
        return timeToMinutes($a['start_time']) - timeToMinutes($b['start_time']);
    });

    $groups = [];
    $currentGroup = [];
    $currentGroupEnd = null;

    foreach ($classes as $class) {
        $start = timeToMinutes($class['start_time']);
        $end = timeToMinutes($class['end_time']);

        if (empty($currentGroup)) {
            $currentGroup[] = $class;
            $currentGroupEnd = $end;
            continue;
        }

        if ($start < $currentGroupEnd) {
            $currentGroup[] = $class;
            $currentGroupEnd = max($currentGroupEnd, $end);
        } else {
            $groups[] = $currentGroup;
            $currentGroup = [$class];
            $currentGroupEnd = $end;
        }
    }

    if (!empty($currentGroup)) {
        $groups[] = $currentGroup;
    }

    $layout = [];

    foreach ($groups as $group) {
        $columns = [];

        foreach ($group as $class) {
            $placed = false;
            $start = timeToMinutes($class['start_time']);

            foreach ($columns as $colIndex => $column) {
                $lastClass = end($column);
                $lastEnd = timeToMinutes($lastClass['end_time']);

                if ($start >= $lastEnd) {
                    $columns[$colIndex][] = $class;
                    $layout[$class['id']] = [
                        'column' => $colIndex,
                        'columns' => count($columns)
                    ];
                    $placed = true;
                    break;
                }
            }

            if (!$placed) {
                $columns[] = [$class];
                $layout[$class['id']] = [
                    'column' => count($columns) - 1,
                    'columns' => count($columns)
                ];
            }
        }

        $totalColumns = count($columns);

        foreach ($group as $class) {
            $layout[$class['id']]['columns'] = $totalColumns;
        }
    }

    return $layout;
}

if ($isTeacher) {
    $stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $stmt->execute(['user_id' => $_SESSION['user_id']]);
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
        WHERE c.teacher_id = :teacher_id
          AND c.status = 'ACTIVE'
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
        WHERE c.status = 'ACTIVE'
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

$classes = [];

if ($selectedBranch) {
    if ($isTeacher) {
        $stmt = $pdo->prepare("
            SELECT 
                c.*,
                b.branch_name,
                b.branch_code,
                u.full_name AS teacher_name
            FROM classes c
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            WHERE c.teacher_id = :teacher_id
              AND c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
            ORDER BY c.day_of_week, c.start_time
        ");

        $stmt->execute([
            'teacher_id' => $teacherId,
            'branch_id' => $selectedBranchId
        ]);
    } else {
        $stmt = $pdo->prepare("
            SELECT 
                c.*,
                b.branch_name,
                b.branch_code,
                u.full_name AS teacher_name
            FROM classes c
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            WHERE c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
            ORDER BY c.day_of_week, c.start_time
        ");

        $stmt->execute([
            'branch_id' => $selectedBranchId
        ]);
    }

    $classes = $stmt->fetchAll();
}

$days = [
    'MONDAY',
    'TUESDAY',
    'WEDNESDAY',
    'THURSDAY',
    'FRIDAY',
    'SATURDAY',
    'SUNDAY'
];

$dayLabels = [
    'MONDAY' => 'Mon',
    'TUESDAY' => 'Tue',
    'WEDNESDAY' => 'Wed',
    'THURSDAY' => 'Thu',
    'FRIDAY' => 'Fri',
    'SATURDAY' => 'Sat',
    'SUNDAY' => 'Sun'
];

$hourHeight = 100;
$calendarStartHour = 8;
$calendarEndHour = 22;

if (!empty($classes)) {
    $minStartMinutes = 24 * 60;
    $maxEndMinutes = 0;

    foreach ($classes as $class) {
        $minStartMinutes = min($minStartMinutes, timeToMinutes($class['start_time']));
        $maxEndMinutes = max($maxEndMinutes, timeToMinutes($class['end_time']));
    }

    $calendarStartHour = max(0, (int)floor($minStartMinutes / 60));
    $calendarEndHour = min(24, (int)ceil($maxEndMinutes / 60));

    if ($calendarEndHour <= $calendarStartHour) {
        $calendarEndHour = $calendarStartHour + 1;
    }
}

$totalCalendarHeight = ($calendarEndHour - $calendarStartHour) * $hourHeight;

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<style>
    .branch-filter {
        margin-bottom: 24px;
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }

    .branch-filter select {
        padding: 10px 14px;
        border: 1px solid #ddd;
        border-radius: 8px;
        min-width: 300px;
        background: #ffffff;
    }

    .branch-filter button {
        padding: 10px 18px;
        border: none;
        background: #102a43;
        color: white;
        border-radius: 8px;
        cursor: pointer;
        font-weight: 600;
    }

    .calendar-scroll {
        overflow-x: auto;
        border: 1px solid #e5e7eb;
        border-radius: 14px;
        background: #ffffff;
    }

    .calendar-grid {
        min-width: 1680px;
        display: grid;
        grid-template-columns: 90px repeat(7, 220px);
    }

    .calendar-header {
        background: #f4f7fb;
        padding: 14px 12px;
        font-weight: bold;
        text-align: center;
        border-bottom: 1px solid #e5e7eb;
        border-right: 1px solid #e5e7eb;
        position: sticky;
        top: 0;
        z-index: 10;
    }

    .time-column {
        position: relative;
        height: <?php echo $totalCalendarHeight; ?>px;
        border-right: 1px solid #e5e7eb;
        background: #fafafa;
    }

    .time-label {
        position: absolute;
        left: 12px;
        transform: translateY(-50%);
        font-size: 12px;
        color: #52616b;
    }

    .day-column {
        position: relative;
        height: <?php echo $totalCalendarHeight; ?>px;
        border-right: 1px solid #e5e7eb;
        background:
            repeating-linear-gradient(
                to bottom,
                #ffffff 0,
                #ffffff <?php echo ($hourHeight / 2) - 1; ?>px,
                #f1f3f5 <?php echo ($hourHeight / 2); ?>px
            );
    }

    .day-column::before,
    .time-column::before {
        content: "";
        position: absolute;
        inset: 0;
        background:
            repeating-linear-gradient(
                to bottom,
                transparent 0,
                transparent <?php echo $hourHeight - 1; ?>px,
                #e5e7eb <?php echo $hourHeight; ?>px
            );
        pointer-events: none;
        z-index: 1;
    }

    .class-block {
        position: absolute;
        border-left: 5px solid;
        border-radius: 12px;
        padding: 12px;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.10);
        overflow: hidden;
        z-index: 3;
        cursor: pointer;
        transition: all 0.2s ease;
        text-decoration: none;
        color: inherit;
        display: block;
    }

    .class-block:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 22px rgba(0, 0, 0, 0.14);
        text-decoration: none;
        color: inherit;
    }

    .class-title {
        font-weight: 700;
        color: #102a43;
        font-size: 14px;
        margin-bottom: 6px;
        line-height: 1.25;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .class-time {
        color: #334e68;
        font-size: 13px;
        margin-bottom: 5px;
        line-height: 1.3;
    }

    .class-teacher {
        color: #627d98;
        font-size: 12px;
        line-height: 1.3;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .empty-calendar-message {
        padding: 24px;
        color: #777;
        background: #f8fafc;
        border-radius: 12px;
    }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Calendar</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Weekly Class Timetable</h2>
            <p>Select a branch to view its class timetable. Click a class card to view attendance records.</p>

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

                    <button type="submit">View</button>
                </form>

                <h3 style="margin-bottom:14px;">
                    <?php echo e($selectedBranch['branch_name']); ?>
                    <small style="font-size:14px;color:#777;">
                        (<?php echo e($selectedBranch['branch_code']); ?>)
                    </small>
                </h3>

                <?php if (empty($classes)): ?>
                    <p class="empty-calendar-message">No active classes found for this branch.</p>
                <?php else: ?>
                    <div class="calendar-scroll">
                        <div class="calendar-grid">
                            <div class="calendar-header">Time</div>

                            <?php foreach ($days as $day): ?>
                                <div class="calendar-header">
                                    <?php echo e($dayLabels[$day]); ?>
                                </div>
                            <?php endforeach; ?>

                            <div class="time-column">
                                <?php for ($hour = $calendarStartHour; $hour <= $calendarEndHour; $hour++): ?>
                                    <?php
                                    $top = ($hour - $calendarStartHour) * $hourHeight;
                                    ?>
                                    <div class="time-label" style="top: <?php echo $top; ?>px;">
                                        <?php echo sprintf('%02d:00', $hour); ?>
                                    </div>
                                <?php endfor; ?>
                            </div>

                            <?php foreach ($days as $day): ?>
                                <?php
                                $dayClasses = array_values(array_filter($classes, function ($class) use ($day) {
                                    return $class['day_of_week'] === $day;
                                }));

                                $layout = calculateOverlapLayout($dayClasses);
                                ?>

                                <div class="day-column">
                                    <?php foreach ($dayClasses as $class): ?>
                                        <?php
                                        $startMinutes = timeToMinutes($class['start_time']);
                                        $endMinutes = timeToMinutes($class['end_time']);

                                        $calendarStartMinutes = $calendarStartHour * 60;

                                        $top = (($startMinutes - $calendarStartMinutes) / 60) * $hourHeight;
                                        $height = (($endMinutes - $startMinutes) / 60) * $hourHeight;

                                        $column = $layout[$class['id']]['column'];
                                        $columns = $layout[$class['id']]['columns'];

                                        $width = 100 / $columns;
                                        $left = $column * $width;

                                        $color = classColor((int)$class['id']);

                                        $displayHeight = max($height - 8, 90);
                                        ?>

                                        <a
                                            href="view.php?class_id=<?php echo e($class['id']); ?>"
                                            class="class-block"
                                            style="
                                                top: <?php echo $top; ?>px;
                                                height: <?php echo $displayHeight; ?>px;
                                                left: calc(<?php echo $left; ?>% + 8px);
                                                width: calc(<?php echo $width; ?>% - 16px);
                                                background: <?php echo $color['bg']; ?>;
                                                border-color: <?php echo $color['border']; ?>;
                                            "
                                            title="<?php echo e($class['class_name']); ?>"
                                        >
                                            <div class="class-title">
                                                <?php echo e($class['class_name']); ?>
                                            </div>

                                            <div class="class-time">
                                                <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                                -
                                                <?php echo e(substr($class['end_time'], 0, 5)); ?>
                                            </div>

                                            <div class="class-teacher">
                                                <?php echo e($class['teacher_name'] ?? '-'); ?>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>