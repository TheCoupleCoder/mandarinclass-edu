<?php
/**
 * Feedback — teachers and admins tell us what's hard, what to improve and
 * what's broken. Saved to portal_feedback, then emailed to the team.
 */
$pageTitle = 'Feedback';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/feedback.php';
require_once __DIR__ . '/../../config/database.php';

$pdo = (new Database())->connect();
ensure_feedback_schema($pdo);

$userId = (int)($_SESSION['user_id'] ?? 0);
$areas  = feedback_area_options();
$maxLen = 4000;
$error  = '';
$form   = ['page_area' => '', 'problem' => '', 'improvement' => '', 'bug' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['problem', 'improvement', 'bug'] as $k) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $form['page_area'] = (string)($_POST['page_area'] ?? '');
    if (!array_key_exists($form['page_area'], $areas)) {
        $form['page_area'] = '';
    }

    if ($form['problem'] === '' && $form['improvement'] === '' && $form['bug'] === '') {
        $error = 'Please write something in at least one of the three boxes.';
    } elseif (max(mb_strlen($form['problem']), mb_strlen($form['improvement']), mb_strlen($form['bug'])) > $maxLen) {
        $error = 'Each box can hold up to ' . number_format($maxLen) . ' characters. Please shorten it a little.';
    } elseif (feedback_recent_count($pdo, $userId) >= 10) {
        $error = 'You’ve sent a lot of feedback in the last hour. Thank you! Please try again a bit later.';
    } else {
        $up = feedback_store_screenshots('screenshots');
        $error = $up['error'];
    }
    if ($error === '') {
        $row = [
            'user_id'     => $userId,
            'role'        => (string)($_SESSION['role'] ?? ''),
            'full_name'   => mb_substr((string)($_SESSION['full_name'] ?? ''), 0, 100),
            'email'       => mb_substr((string)($_SESSION['email'] ?? ''), 0, 100),
            'page_area'   => $form['page_area'],
            'problem'     => $form['problem'] !== '' ? $form['problem'] : null,
            'improvement' => $form['improvement'] !== '' ? $form['improvement'] : null,
            'bug'         => $form['bug'] !== '' ? $form['bug'] : null,
            'screenshots' => $up['files'] ? json_encode($up['files']) : null,
            'user_agent'  => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ];
        $pdo->prepare("
            INSERT INTO portal_feedback (user_id, role, full_name, email, page_area, problem, improvement, bug, screenshots, user_agent)
            VALUES (:user_id, :role, :full_name, :email, :page_area, :problem, :improvement, :bug, :screenshots, :user_agent)
        ")->execute($row);
        $row['id'] = (int)$pdo->lastInsertId();

        $status = send_feedback_email($row);
        $pdo->prepare("UPDATE portal_feedback SET email_status = :s WHERE id = :id")->execute(['s' => $status, 'id' => $row['id']]);
        audit_log('SUBMIT_FEEDBACK', 'ACCOUNT', 'Sent portal feedback #' . $row['id']);

        flash_set('success', 'Thank you! We’ve received your feedback (#' . $row['id'] . '). We’ll look into it as soon as possible.');
        redirect('modules/account/feedback.php');
    }
}

$hist = $pdo->prepare("SELECT id, page_area, problem, improvement, bug, screenshots, created_at FROM portal_feedback WHERE user_id = :u ORDER BY id DESC LIMIT 10");
$hist->execute(['u' => $userId]);
$history = $hist->fetchAll();

require_once __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Feedback</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-card" style="max-width:760px;">
            <p style="margin:0 0 6px;font-weight:600;">Help us make the portal better.</p>
            <p class="rd-muted" style="margin:0 0 16px;">Tell us what’s hard, what we should improve, or anything that doesn’t work. Fill in any box you like, you don’t need all three. If it’s a bug, we’ll fix it as soon as possible.</p>

            <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="rd-stack" style="gap:16px;" id="fbForm">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <div class="rd-field"><label for="fb-area">Which part of the portal is it about?</label>
                    <select id="fb-area" name="page_area" class="rd-input">
                        <?php foreach ($areas as $k => $label): ?>
                            <option value="<?php echo e($k); ?>" <?php echo $form['page_area'] === $k ? 'selected' : ''; ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="rd-field"><label for="fb-problem">What problem are you facing?</label>
                    <textarea id="fb-problem" name="problem" class="rd-input" maxlength="<?php echo $maxLen; ?>" placeholder="e.g. I find it hard to find where to take attendance for yesterday’s class."><?php echo e($form['problem']); ?></textarea>
                </div>

                <div class="rd-field"><label for="fb-improve">What should we improve?</label>
                    <textarea id="fb-improve" name="improvement" class="rd-input" maxlength="<?php echo $maxLen; ?>" placeholder="e.g. Show my classes for the whole month on the Dashboard."><?php echo e($form['improvement']); ?></textarea>
                </div>

                <div class="rd-field"><label for="fb-bug">Found a bug? Tell us what happened</label>
                    <textarea id="fb-bug" name="bug" class="rd-input" maxlength="<?php echo $maxLen; ?>" placeholder="What did you click, what did you expect, and what happened instead? Include the class and date if you can."><?php echo e($form['bug']); ?></textarea>
                </div>

                <div class="rd-field"><label for="fb-shots">Screenshots <span class="rd-muted" style="font-weight:400;">(optional, up to <?php echo FEEDBACK_MAX_SHOTS; ?>)</span></label>
                    <input id="fb-shots" type="file" name="screenshots[]" accept="image/*" multiple class="rd-input" style="padding:9px 12px;">
                    <span class="rd-muted rd-small">A picture of the screen helps us find the problem faster. On a phone, take a screenshot first, then choose it here.</span>
                    <div id="fb-previews" class="rd-row" style="gap:10px;flex-wrap:wrap;"></div>
                    <div id="fb-shot-err" class="alert-error" style="display:none;"></div>
                </div>

                <div class="rd-row" style="justify-content:flex-end;border-top:1px solid var(--border-light);padding-top:16px;">
                    <button type="submit" class="rd-btn rd-btn-primary">Send feedback</button>
                </div>
            </form>
        </div>

        <?php if ($history): ?>
        <div class="rd-card" style="max-width:760px;">
            <p style="margin:0 0 10px;font-weight:600;">Your recent feedback</p>
            <div class="rd-stack" style="gap:10px;">
                <?php foreach ($history as $h): ?>
                    <?php $summary = $h['bug'] ?: ($h['problem'] ?: $h['improvement']); ?>
                    <div style="border-top:1px solid var(--border-light);padding-top:10px;">
                        <div class="rd-muted rd-small">#<?php echo (int)$h['id']; ?> · <?php echo e(date('j M Y, g:i A', strtotime((string)$h['created_at']))); ?> · <?php echo e($areas[$h['page_area']] ?? 'General'); ?><?php echo $h['bug'] ? ' · Bug' : ''; ?></div>
                        <div style="white-space:pre-wrap;"><?php echo e(mb_strimwidth((string)$summary, 0, 220, '…')); ?></div>
                        <?php $hShots = feedback_screenshot_list($h['screenshots']); ?>
                        <?php if ($hShots): ?>
                            <div class="rd-row" style="gap:8px;margin-top:8px;flex-wrap:wrap;">
                                <?php foreach ($hShots as $i => $unused): ?>
                                    <?php $src = BASE_URL . '/modules/account/feedback-file.php?id=' . (int)$h['id'] . '&n=' . $i; ?>
                                    <a href="<?php echo e($src); ?>" target="_blank" rel="noopener" title="Open screenshot <?php echo $i + 1; ?>"><img src="<?php echo e($src); ?>" alt="Screenshot <?php echo $i + 1; ?>" style="width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid var(--border-light);"></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
<script>
/* Screenshots: preview, enforce the limit, and shrink big phone pictures in the
   browser (max 1800 px, JPEG) so uploads stay small and fast on mobile data. */
(function () {
    var input = document.getElementById('fb-shots');
    var box = document.getElementById('fb-previews');
    var err = document.getElementById('fb-shot-err');
    var form = document.getElementById('fbForm');
    var MAX = <?php echo FEEDBACK_MAX_SHOTS; ?>, MAX_BYTES = <?php echo FEEDBACK_MAX_SHOT_BYTES; ?>, EDGE = 1800;
    var busy = false;
    if (!input || !window.DataTransfer) return;

    function showErr(msg) { err.textContent = msg; err.style.display = msg ? '' : 'none'; }

    function shrink(file) {
        return new Promise(function (resolve) {
            if (!/^image\/(jpeg|png|webp)$/.test(file.type) || (file.size < 900 * 1024)) return resolve(file);
            var url = URL.createObjectURL(file), img = new Image();
            img.onload = function () {
                var s = Math.min(1, EDGE / Math.max(img.width, img.height));
                var c = document.createElement('canvas');
                c.width = Math.round(img.width * s); c.height = Math.round(img.height * s);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (b) {
                    if (!b || b.size >= file.size) return resolve(file);
                    resolve(new File([b], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
                }, 'image/jpeg', 0.85);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    input.addEventListener('change', function () {
        showErr('');
        box.innerHTML = '';
        var files = Array.prototype.slice.call(input.files || []);
        if (files.length > MAX) {
            showErr('You can attach up to ' + MAX + ' screenshots. Please choose again.');
            input.value = '';
            return;
        }
        busy = true;
        Promise.all(files.map(shrink)).then(function (out) {
            busy = false;
            var dt = new DataTransfer();
            for (var i = 0; i < out.length; i++) {
                if (out[i].size > MAX_BYTES) {
                    showErr('“' + out[i].name + '” is too big (over 5 MB). Please choose a smaller picture.');
                    input.value = ''; box.innerHTML = '';
                    return;
                }
                dt.items.add(out[i]);
                var im = document.createElement('img');
                im.src = URL.createObjectURL(out[i]);
                im.alt = 'Screenshot ' + (i + 1);
                im.style.cssText = 'width:84px;height:84px;object-fit:cover;border-radius:8px;border:1px solid var(--border-light);';
                box.appendChild(im);
            }
            input.files = dt.files;
        });
    });

    form.addEventListener('submit', function (e) {
        if (busy) { e.preventDefault(); showErr('Still preparing your screenshots. Please tap Send again in a moment.'); }
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
