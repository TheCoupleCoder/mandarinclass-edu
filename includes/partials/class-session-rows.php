<?php
/**
 * Weekly-session rows + "Add Session" button for the class create/edit forms.
 * Include with: require __DIR__ . '/../../../includes/partials/class-session-rows.php';
 *
 * Expects (optional) in scope before include:
 *   $renderSessions — array of ['day_of_week','start_time','end_time'] to pre-fill.
 *                     Defaults to one empty row (the create case).
 *   $days           — weekday list. Defaults to Mon–Sun.
 *
 * Pairs with assets/js/class-form.js (addSessionRow / removeSessionRow).
 */
$sessionDays = (isset($days) && is_array($days) && $days)
    ? $days
    : ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];

$sessionRows = (isset($renderSessions) && is_array($renderSessions) && $renderSessions)
    ? $renderSessions
    : [['day_of_week' => '', 'start_time' => '', 'end_time' => '']];
?>
<div id="session-wrapper">
    <?php foreach ($sessionRows as $s): ?>
    <div class="session-row">
        <div>
            <label>Day *</label>
            <select name="session_day_of_week[]" required class="form-control">
                <option value="">-- Select Day --</option>
                <?php foreach ($sessionDays as $day): ?>
                    <option value="<?php echo $day; ?>" <?php echo ($s['day_of_week'] ?? '') === $day ? 'selected' : ''; ?>>
                        <?php echo $day; ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <label>Start Time *</label>
            <input type="time" name="session_start_time[]" required class="form-control"
                   value="<?php echo e(substr($s['start_time'] ?? '', 0, 5)); ?>">
        </div>

        <div>
            <label>End Time *</label>
            <input type="time" name="session_end_time[]" required class="form-control"
                   value="<?php echo e(substr($s['end_time'] ?? '', 0, 5)); ?>">
        </div>

        <button type="button" onclick="removeSessionRow(this)" class="btn-danger">
            Remove
        </button>
    </div>
    <?php endforeach; ?>
</div>

<button type="button" onclick="addSessionRow()" class="btn-dark mb-20">
    + Add Session
</button>
