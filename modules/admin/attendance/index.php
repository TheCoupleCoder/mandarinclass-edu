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

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacherId = null;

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
                u.full_name AS teacher_name,
                COUNT(sc.student_id) AS student_count
            FROM classes c
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.teacher_id = :teacher_id
              AND c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
            GROUP BY c.id
            ORDER BY 
                FIELD(c.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                c.start_time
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
                u.full_name AS teacher_name,
                COUNT(sc.student_id) AS student_count
            FROM classes c
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            LEFT JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.branch_id = :branch_id
              AND c.status = 'ACTIVE'
            GROUP BY c.id
            ORDER BY 
                FIELD(c.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                c.start_time
        ");

        $stmt->execute([
            'branch_id' => $selectedBranchId
        ]);
    }

    $classes = $stmt->fetchAll();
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

$classesByDay = [];

foreach ($days as $dayKey => $dayLabel) {
    $classesByDay[$dayKey] = [];
}

foreach ($classes as $class) {
    $classesByDay[$class['day_of_week']][] = $class;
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

    .board-wrapper {
        overflow-x: auto;
        padding-bottom: 8px;
    }

    .attendance-board {
        display: grid;
        grid-template-columns: repeat(7, minmax(260px, 1fr));
        gap: 18px;
        min-width: 1500px;
    }

    .day-column {
        background: #f8fafc;
        border: 1px solid #e5e7eb;
        border-radius: 16px;
        padding: 14px;
        min-height: 420px;
    }

    .day-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 14px;
        padding-bottom: 10px;
        border-bottom: 1px solid #e5e7eb;
    }

    .day-title {
        font-size: 17px;
        font-weight: 700;
        color: #102a43;
    }

    .class-count {
        font-size: 12px;
        background: #e6f7f9;
        color: #006d77;
        border-radius: 999px;
        padding: 4px 9px;
        font-weight: 700;
    }

    .class-card {
        display: block;
        background: #ffffff;
        border-left: 6px solid #25CBD6;
        border-radius: 14px;
        padding: 14px;
        margin-bottom: 12px;
        text-decoration: none;
        color: inherit;
        box-shadow: 0 4px 14px rgba(15, 23, 42, 0.08);
        transition: all 0.18s ease;
    }

    .class-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 8px 24px rgba(15, 23, 42, 0.13);
        text-decoration: none;
        color: inherit;
    }

    .class-card-title {
        font-size: 16px;
        font-weight: 800;
        color: #102a43;
        margin-bottom: 8px;
        line-height: 1.3;
    }

    .class-card-code {
        font-size: 12px;
        color: #829ab1;
        font-weight: 700;
        margin-bottom: 10px;
    }

    .class-detail {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        font-size: 13px;
        color: #52616b;
        margin-bottom: 7px;
        line-height: 1.35;
    }

    .class-detail-label {
        font-weight: 700;
        color: #334e68;
        min-width: 64px;
    }

    .class-card-footer {
        margin-top: 12px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
    }

    .student-pill {
        background: rgba(255, 255, 255, 0.7);
        border: 1px solid rgba(15, 23, 42, 0.08);
        color: #334e68;
        font-size: 12px;
        font-weight: 700;
        padding: 6px 9px;
        border-radius: 999px;
    }

    .view-pill {
        color: #006d77;
        font-size: 12px;
        font-weight: 800;
    }

    .empty-day {
        color: #9aa6b2;
        font-size: 13px;
        padding: 18px 8px;
        text-align: center;
        border: 1px dashed #d6dee6;
        border-radius: 12px;
        background: #ffffff;
    }

    .empty-calendar-message {
        padding: 24px;
        color: #777;
        background: #f8fafc;
        border-radius: 12px;
    }

    @media (max-width: 900px) {
        .attendance-board {
            grid-template-columns: repeat(7, 260px);
            min-width: 1900px;
        }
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
                        Select a branch and click a class card to view attendance records.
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

                    <button type="submit">View</button>
                </form>

                <h3 style="margin:24px 0 14px;">
                    <?php echo e($selectedBranch['branch_name']); ?>
                    <small style="font-size:14px;color:#777;">
                        (<?php echo e($selectedBranch['branch_code']); ?>)
                    </small>
                </h3>

                <?php if (empty($classes)): ?>
                    <p class="empty-calendar-message">No active classes found for this branch.</p>
                <?php else: ?>
                    <div class="board-wrapper">
                        <div class="attendance-board">
                            <?php foreach ($days as $dayKey => $dayLabel): ?>
                                <?php $dayClasses = $classesByDay[$dayKey]; ?>

                                <div class="day-column">
                                    <div class="day-header">
                                        <div class="day-title"><?php echo e($dayLabel); ?></div>
                                        <div class="class-count">
                                            <?php echo count($dayClasses); ?>
                                        </div>
                                    </div>

                                    <?php if (empty($dayClasses)): ?>
                                        <div class="empty-day">
                                            No classes
                                        </div>
                                    <?php else: ?>
                                        <?php foreach ($dayClasses as $class): ?>
                                            <?php $color = classColor((int)$class['id']); ?>

                                            <a
                                                href="view.php?class_id=<?php echo e($class['id']); ?>"
                                                class="class-card"
                                                style="background:<?php echo $color['bg']; ?>;border-color:<?php echo $color['border']; ?>;"
                                            >
                                                <div class="class-card-title">
                                                    <?php echo e($class['class_name']); ?>
                                                </div>

                                                <div class="class-card-code">
                                                    <?php echo e($class['class_code']); ?>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Time</span>
                                                    <span>
                                                        <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                                        -
                                                        <?php echo e(substr($class['end_time'], 0, 5)); ?>
                                                    </span>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Teacher</span>
                                                    <span><?php echo e($class['teacher_name'] ?? '-'); ?></span>
                                                </div>

                                                <div class="class-detail">
                                                    <span class="class-detail-label">Branch</span>
                                                    <span><?php echo e($class['branch_name']); ?></span>
                                                </div>

                                                <div class="class-card-footer">
                                                    <span class="student-pill">
                                                        <?php echo e($class['student_count']); ?> students
                                                    </span>

                                                    <span class="view-pill">
                                                        View Attendance →
                                                    </span>
                                                </div>
                                            </a>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>