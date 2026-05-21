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

if ($isTeacher) {
    $stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $stmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $stmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $teacherId = $teacher['id'];
}

if ($isTeacher) {
    $stmt = $pdo->prepare("
        SELECT 
            c.*,
            b.branch_name,
            u.full_name AS teacher_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.teacher_id = :teacher_id
          AND c.status = 'ACTIVE'
        ORDER BY c.day_of_week, c.start_time
    ");
    $stmt->execute(['teacher_id' => $teacherId]);
} else {
    $stmt = $pdo->query("
        SELECT 
            c.*,
            b.branch_name,
            u.full_name AS teacher_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.status = 'ACTIVE'
        ORDER BY c.day_of_week, c.start_time
    ");
}

$classes = $stmt->fetchAll();

$days = [
    'MONDAY',
    'TUESDAY',
    'WEDNESDAY',
    'THURSDAY',
    'FRIDAY',
    'SATURDAY',
    'SUNDAY'
];

$timeSlots = [];
for ($hour = 8; $hour <= 22; $hour++) {
    $timeSlots[] = sprintf('%02d:00:00', $hour);
}

function classColor($classId)
{
    $colors = [
        '#DDF6F9',
        '#E8F5E9',
        '#FFF3E0',
        '#F3E5F5',
        '#E3F2FD',
        '#FCE4EC',
        '#F1F8E9',
        '#E0F7FA',
        '#FFFDE7',
        '#EDE7F6'
    ];

    return $colors[$classId % count($colors)];
}

function isClassInSlot($class, $slotStart)
{
    $slotEnd = date('H:i:s', strtotime($slotStart . ' +1 hour'));

    return $class['start_time'] < $slotEnd && $class['end_time'] > $slotStart;
}

$classesByDay = [];

foreach ($days as $day) {
    $classesByDay[$day] = array_filter($classes, function ($class) use ($day) {
        return $class['day_of_week'] === $day;
    });
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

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
            <p>Select a class to take or view attendance.</p>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;min-width:1200px;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="width:90px;padding:12px;border:1px solid #e5e7eb;text-align:left;">Time</th>
                        <?php foreach ($days as $day): ?>
                            <th style="padding:12px;border:1px solid #e5e7eb;text-align:center;">
                                <?php echo e($day); ?>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                    </thead>

                    <tbody>
                    <?php foreach ($timeSlots as $slot): ?>
                        <tr>
                            <td style="padding:12px;border:1px solid #e5e7eb;background:#fafafa;font-weight:bold;">
                                <?php echo e(substr($slot, 0, 5)); ?>
                            </td>

                            <?php foreach ($days as $day): ?>
                                <?php
                                $slotClasses = array_filter($classesByDay[$day], function ($class) use ($slot) {
                                    return isClassInSlot($class, $slot);
                                });
                                ?>

                                <td style="vertical-align:top;padding:8px;border:1px solid #e5e7eb;height:95px;">
                                    <?php if (!empty($slotClasses)): ?>
                                        <div style="display:flex;gap:8px;align-items:stretch;">
                                            <?php foreach ($slotClasses as $class): ?>
                                                <div style="
                                                    flex:1;
                                                    background:<?php echo classColor((int)$class['id']); ?>;
                                                    border-left:5px solid #25CBD6;
                                                    border-radius:10px;
                                                    padding:10px;
                                                    min-width:130px;
                                                    box-shadow:0 2px 8px rgba(0,0,0,0.06);
                                                ">
                                                    <div style="font-weight:bold;font-size:14px;color:#102a43;">
                                                        <?php echo e($class['class_name']); ?>
                                                    </div>

                                                    <div style="font-size:12px;margin-top:4px;color:#52616b;">
                                                        <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                                        -
                                                        <?php echo e(substr($class['end_time'], 0, 5)); ?>
                                                    </div>

                                                    <div style="font-size:12px;margin-top:4px;color:#52616b;">
                                                        <?php echo e($class['branch_name']); ?>
                                                    </div>

                                                    <div style="font-size:12px;margin-top:4px;color:#52616b;">
                                                        <?php echo e($class['teacher_name'] ?? '-'); ?>
                                                    </div>

                                                    <div style="margin-top:10px;font-size:12px;">
                                                        <a href="take.php?class_id=<?php echo e($class['id']); ?>"
                                                           style="color:#006d77;font-weight:bold;text-decoration:none;">
                                                            Take
                                                        </a>
                                                        |
                                                        <a href="view.php?class_id=<?php echo e($class['id']); ?>"
                                                           style="color:#006d77;font-weight:bold;text-decoration:none;">
                                                            View
                                                        </a>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>