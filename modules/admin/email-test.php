<?php
$pageTitle = 'Email Test';

require_once __DIR__ . '/../../includes/header.php';

// Super-admin-only tool (like Backup / Feature Flags).
if (!access_gate('@system.email', current_user_role() === ROLE_SUPER_ADMIN)) {
    redirect(dashboard_path_by_role(current_user_role() ?? ''));
}

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_email_log_table($pdo); // DDL — outside any transaction

$cfg          = mail_config();
$configured   = mail_is_configured();
$error        = '';
$success      = '';

$myStmt = $pdo->prepare("SELECT email FROM users WHERE id = :id LIMIT 1");
$myStmt->execute(['id' => $_SESSION['user_id']]);
$myEmail = (string)($myStmt->fetchColumn() ?: '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $to = trim($_POST['to_email'] ?? '');

    if (!$configured) {
        $error = 'Mail is not configured or not enabled. Edit config/mail.php (set a password and enabled => true).';
    } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid recipient email.';
    } else {
        $html = email_layout('Test Email', '<p>This is a test message from the EDU Mandarin portal.</p>'
            . '<p>If you received this, Zoho SMTP is working correctly.</p>'
            . '<p style="color:#8a8170;font-size:13px;">Sent ' . e(date('j M Y, g:i a')) . '.</p>');

        $mailer = new SmtpMailer($cfg);
        $ok = $mailer->send(
            $cfg['from_email'] ?? $cfg['username'],
            $cfg['from_name'] ?? '',
            $to, '', 'Test email from EDU Mandarin portal', $html, '', $cfg['reply_to'] ?? ''
        );
        email_log_record($to, 'Test email from EDU Mandarin portal', $ok ? 'SENT' : 'FAILED', $ok ? '' : $mailer->error, 'test', null);

        if ($ok) {
            $success = 'Test email sent to ' . $to . '. Check the inbox (and spam folder).';
        } else {
            $error = 'Send failed: ' . $mailer->error;
        }
    }
}

$logRows = $pdo->query("
    SELECT to_email, subject, status, error, related_type, created_at
    FROM email_log
    ORDER BY id DESC
    LIMIT 20
")->fetchAll();

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Email Test</h1>
    </div>

    <div class="page-content">
        <?php if ($success): ?>
            <div class="alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <h2>SMTP Status</h2>
            <?php if ($configured): ?>
                <p><span class="pill pill-success">Configured</span></p>
            <?php else: ?>
                <p><span class="pill pill-danger">Not configured</span> — edit
                    <code>config/mail.php</code>: set <code>password</code> and <code>enabled =&gt; true</code>.</p>
            <?php endif; ?>
            <p>
                Automated notifications:
                <?php if (email_notifications_enabled()): ?>
                    <span class="pill pill-success">On</span>
                <?php else: ?>
                    <span class="pill pill-danger">Off</span>
                <?php endif; ?>
                <span class="muted-text">— toggle in <a href="<?php echo BASE_URL; ?>/modules/admin/features/index.php">Feature Flags</a>. This test page sends regardless.</span>
            </p>
            <table>
                <tbody>
                    <tr><td data-label="Host"><strong>Host</strong></td><td><?php echo e($cfg['host'] ?? '—'); ?>:<?php echo e($cfg['port'] ?? '—'); ?> (<?php echo e($cfg['secure'] ?? '—'); ?>)</td></tr>
                    <tr><td data-label="From"><strong>From</strong></td><td><?php echo e(($cfg['from_name'] ?? '') . ' <' . ($cfg['from_email'] ?? '') . '>'); ?></td></tr>
                    <tr><td data-label="Username"><strong>Username</strong></td><td><?php echo e($cfg['username'] ?? '—'); ?></td></tr>
                </tbody>
            </table>
        </div>

        <div class="content-card">
            <h2>Send a Test Email</h2>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <label>Recipient Email *</label>
                <input type="email" name="to_email" required class="form-control"
                       value="<?php echo e($_POST['to_email'] ?? $myEmail); ?>"
                       placeholder="you@example.com">
                <button type="submit" class="primary-btn">Send Test Email</button>
            </form>
        </div>

        <div class="content-card">
            <h2>Recent Email Log</h2>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>When</th>
                        <th>To</th>
                        <th>Subject</th>
                        <th>Status</th>
                        <th>Detail</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($logRows)): ?>
                        <tr><td data-label="" colspan="5">No emails logged yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($logRows as $row): ?>
                        <tr>
                            <td data-label="When"><?php echo e(date('j M H:i', strtotime($row['created_at']))); ?></td>
                            <td data-label="To"><?php echo e($row['to_email']); ?></td>
                            <td data-label="Subject"><?php echo e($row['subject']); ?></td>
                            <td data-label="Status">
                                <?php
                                $cls = $row['status'] === 'SENT' ? 'pill-success' : ($row['status'] === 'FAILED' ? 'pill-danger' : 'pill-neutral');
                                echo '<span class="pill ' . $cls . '">' . e($row['status']) . '</span>';
                                ?>
                            </td>
                            <td data-label="Detail"><?php echo $row['error'] ? e($row['error']) : '<span class="muted-text">—</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
