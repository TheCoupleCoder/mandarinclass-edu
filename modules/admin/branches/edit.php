<?php
$pageTitle = 'Edit Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('edit', 'module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_branch_address_columns($pdo); // city / state address columns
ensure_branch_short_codes($pdo);     // short form that starts student codes
ensure_teacher_clock_location_schema($pdo); // latitude / longitude / geofence_m for teacher check-in

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM branches WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$branch = $stmt->fetch();

if (!$branch) {
    redirect('modules/admin/branches/index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchCode = strtoupper(trim($_POST['branch_code'] ?? ''));
    $branchName = trim($_POST['branch_name'] ?? '');
    $shortCode  = strtoupper(trim($_POST['short_code'] ?? ''));

    // Branch location for the teacher check-in geofence. Both or neither.
    $latIn = trim($_POST['latitude'] ?? '');
    $lngIn = trim($_POST['longitude'] ?? '');
    $lat = $latIn === '' ? null : filter_var($latIn, FILTER_VALIDATE_FLOAT);
    $lng = $lngIn === '' ? null : filter_var($lngIn, FILTER_VALIDATE_FLOAT);
    $geofence = (int)($_POST['geofence_m'] ?? 150);
    $locationCheck = !empty($_POST['location_check']) ? 1 : 0;

    if ($branchCode === '' || $branchName === '') {
        $error = 'Please fill in branch code and branch name.';
    } elseif ($shortCode !== '' && !preg_match('/^[A-Z]{1,6}$/', $shortCode)) {
        $error = 'Short form must be 1 to 6 letters, e.g. MLW.';
    } elseif (($lat === null) !== ($lng === null)) {
        $error = 'Enter both latitude and longitude for the branch location, or leave both blank.';
    } elseif ($lat === false || $lng === false || ($lat !== null && ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180))) {
        $error = 'That branch location is not a valid latitude / longitude.';
    } elseif ($geofence < 20 || $geofence > 2000) {
        $error = 'Check-in radius must be between 20 and 2000 metres.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE branches
                SET
                    branch_code = :branch_code,
                    short_code = :short_code,
                    branch_name = :branch_name,
                    contact_number = :contact_number,
                    email = :email,
                    address1 = :address1,
                    address2 = :address2,
                    address3 = :address3,
                    address4 = :address4,
                    city = :city,
                    state = :state,
                    postcode = :postcode,
                    country = :country,
                    status = :status,
                    latitude = :latitude,
                    longitude = :longitude,
                    geofence_m = :geofence_m,
                    location_check = :location_check
                WHERE id = :id
            ");

            $branchAfter = [
                'branch_code' => $branchCode,
                'short_code' => $shortCode !== '' ? $shortCode : null,
                'branch_name' => $branchName,
                'contact_number' => trim($_POST['contact_number'] ?? ''),
                'email' => trim($_POST['email'] ?? ''),
                'address1' => trim($_POST['address1'] ?? ''),
                'address2' => trim($_POST['address2'] ?? ''),
                'address3' => trim($_POST['address3'] ?? ''),
                'address4' => trim($_POST['address4'] ?? ''),
                'city' => trim($_POST['city'] ?? ''),
                'state' => trim($_POST['state'] ?? ''),
                'postcode' => trim($_POST['postcode'] ?? ''),
                'country' => trim($_POST['country'] ?? ''),
                'status' => $_POST['status'],
                'latitude' => $lat,
                'longitude' => $lng,
                'geofence_m' => $geofence,
                'location_check' => $locationCheck,
            ];
            $stmt->execute($branchAfter + ['id' => $id]);

            $auditChanges = audit_changes($branch, $branchAfter, [
                'branch_name'    => 'Name',
                'branch_code'    => 'Code',
                'short_code'     => 'Short form',
                'contact_number' => 'Phone',
                'email'          => 'Email',
                'address1'       => 'Address line 1',
                'address2'       => 'Address line 2',
                'address3'       => 'Address line 3',
                'address4'       => 'Address line 4',
                'city'           => 'City',
                'state'          => 'State',
                'postcode'       => 'Postcode',
                'country'        => 'Country',
                'status'         => ['Status', 'audit_words'],
                'latitude'       => ['Latitude', fn($v) => rtrim(rtrim(number_format((float)$v, 7, '.', ''), '0'), '.')],
                'longitude'      => ['Longitude', fn($v) => rtrim(rtrim(number_format((float)$v, 7, '.', ''), '0'), '.')],
                'geofence_m'     => ['Check-in radius', fn($v) => (int)$v . ' m'],
                'location_check' => ['Location check on check-in', 'audit_yesno'],
            ]);
            audit_log('UPDATE_BRANCH', 'BRANCHES',
                'Edited branch ' . $branchName . ' (' . $branchCode . ')' . ($auditChanges ? '' : ' — nothing changed'),
                ['entity' => ['branch', $id, $branchName], 'branch' => $id, 'changes' => $auditChanges]);

            redirect('modules/admin/branches/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to update branch. Branch code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Branch</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Branch Code *</label>
                <input name="branch_code" value="<?php echo e($branch['branch_code']); ?>" required
                       class="form-control">

                <label>Short form</label>
                <input name="short_code" value="<?php echo e($branch['short_code'] ?? ''); ?>" maxlength="6"
                       placeholder="e.g. MLW" class="form-control" style="text-transform:uppercase;">
                <p class="muted-text" style="margin:-6px 0 12px;">Letters only. New student codes start with it (MLW001, MLW002 …). Existing students keep their codes.</p>

                <label>Branch Name *</label>
                <input name="branch_name" value="<?php echo e($branch['branch_name']); ?>" required
                       class="form-control">

                <label>Contact Number</label>
                <input name="contact_number" value="<?php echo e($branch['contact_number']); ?>"
                       class="form-control">

                <label>Email</label>
                <input type="email" name="email" value="<?php echo e($branch['email']); ?>"
                       class="form-control-lg">

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" value="<?php echo e($branch['address1']); ?>" class="form-control">

                <label>Address 2</label>
                <input name="address2" value="<?php echo e($branch['address2']); ?>" class="form-control">

                <label>Address 3</label>
                <input name="address3" value="<?php echo e($branch['address3']); ?>" class="form-control">

                <label>Address 4</label>
                <input name="address4" value="<?php echo e($branch['address4']); ?>" class="form-control">

                <label>City</label>
                <input name="city" value="<?php echo e($branch['city'] ?? ''); ?>" class="form-control">

                <label>State</label>
                <input name="state" value="<?php echo e($branch['state'] ?? ''); ?>" class="form-control">

                <label>Postcode</label>
                <input name="postcode" value="<?php echo e($branch['postcode']); ?>" class="form-control">

                <label>Country</label>
                <input name="country" value="<?php echo e($branch['country']); ?>" class="form-control">

                <h3>Location for teacher check-in</h3>
                <?php $formLocCheck = $_SERVER['REQUEST_METHOD'] === 'POST' ? !empty($_POST['location_check']) : ((int)($branch['location_check'] ?? 1) === 1); ?>
                <label style="display:flex;align-items:center;gap:8px;font-weight:600;margin-bottom:4px;">
                    <input type="checkbox" name="location_check" value="1" <?php echo $formLocCheck ? 'checked' : ''; ?> style="width:auto;margin:0;">
                    Check teachers' location when they check in and out at this branch
                </label>
                <p class="muted-text" style="margin:0 0 12px;">
                    Untick to let teachers check in and out here without sharing their location (times are marked
                    "Location check off" for the office).
                </p>
                <p class="muted-text" style="margin:-6px 0 12px;">
                    When the check is on, teachers must be within the radius below to check in or out of an in-person class here.
                    Click the map to place the branch, use your current location while at the branch, or paste
                    coordinates from Google Maps (right-click the spot → click the numbers to copy them).
                </p>

                <?php
                $formLat = $_POST['latitude'] ?? ($branch['latitude'] ?? '');
                $formLng = $_POST['longitude'] ?? ($branch['longitude'] ?? '');
                $formGeo = $_POST['geofence_m'] ?? ($branch['geofence_m'] ?? 150);
                ?>
                <label>Paste coordinates</label>
                <input id="geoPaste" class="form-control" placeholder="e.g. 3.2091, 101.7489" autocomplete="off">

                <div style="display:flex;gap:12px;flex-wrap:wrap;">
                    <div style="flex:1 1 160px;">
                        <label>Latitude</label>
                        <input id="geoLat" name="latitude" class="form-control" inputmode="decimal" value="<?php echo e((string)$formLat); ?>">
                    </div>
                    <div style="flex:1 1 160px;">
                        <label>Longitude</label>
                        <input id="geoLng" name="longitude" class="form-control" inputmode="decimal" value="<?php echo e((string)$formLng); ?>">
                    </div>
                    <div style="flex:1 1 120px;">
                        <label>Radius (metres)</label>
                        <input id="geoRadius" type="number" name="geofence_m" class="form-control" min="20" max="2000" step="10" value="<?php echo e((string)$formGeo); ?>">
                    </div>
                </div>
                <div style="margin:4px 0 8px;">
                    <button type="button" id="geoHere" class="btn btn-sm">📍 Use my current location</button>
                    <button type="button" id="geoClear" class="btn btn-sm">Clear</button>
                    <span id="geoMsg" class="muted-text" style="margin-left:8px;"></span>
                </div>
                <div id="geoMap" style="height:320px;border-radius:12px;border:1px solid var(--border);margin-bottom:16px;"></div>

                <label>Status</label>
                <select name="status" required class="form-control-lg">
                    <option value="ACTIVE" <?php echo $branch['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $branch['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <button type="submit" class="primary-btn">
                    Update Branch
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
(function () {
    var latEl = document.getElementById('geoLat'), lngEl = document.getElementById('geoLng');
    var radEl = document.getElementById('geoRadius'), msg = document.getElementById('geoMsg');
    if (!window.L) { document.getElementById('geoMap').textContent = 'The map could not load — enter the coordinates by hand.'; return; }

    var start = (parseFloat(latEl.value) && parseFloat(lngEl.value)) ? [parseFloat(latEl.value), parseFloat(lngEl.value)] : null;
    var map = L.map('geoMap').setView(start || [3.139, 101.6869], start ? 17 : 10); // default: Kuala Lumpur
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
    var marker = null, circle = null;

    function draw(fit) {
        var lat = parseFloat(latEl.value), lng = parseFloat(lngEl.value), r = parseInt(radEl.value, 10) || 150;
        if (marker) { marker.remove(); marker = null; }
        if (circle) { circle.remove(); circle = null; }
        if (isNaN(lat) || isNaN(lng)) { return; }
        circle = L.circle([lat, lng], { radius: r, color: '#8b451e', weight: 2, fillOpacity: 0.12 }).addTo(map);
        marker = L.marker([lat, lng], { draggable: true }).addTo(map);
        marker.on('dragend', function () { set(marker.getLatLng().lat, marker.getLatLng().lng, false); });
        if (fit) { map.fitBounds(circle.getBounds(), { maxZoom: 18 }); }
    }
    function set(lat, lng, fit) {
        latEl.value = lat.toFixed(7);
        lngEl.value = lng.toFixed(7);
        draw(fit);
    }

    map.on('click', function (e) { set(e.latlng.lat, e.latlng.lng, false); });
    [latEl, lngEl, radEl].forEach(function (el) { el.addEventListener('change', function () { draw(true); }); });
    document.getElementById('geoPaste').addEventListener('input', function () {
        var m = this.value.match(/(-?\d{1,3}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/);
        if (m) { set(parseFloat(m[1]), parseFloat(m[2]), true); msg.textContent = 'Coordinates placed on the map.'; }
    });
    document.getElementById('geoClear').addEventListener('click', function () { latEl.value = ''; lngEl.value = ''; draw(false); msg.textContent = 'Cleared — check-ins here will not be location-checked.'; });
    document.getElementById('geoHere').addEventListener('click', function () {
        if (!navigator.geolocation) { msg.textContent = 'This browser cannot share its location.'; return; }
        msg.textContent = 'Finding your location…';
        navigator.geolocation.getCurrentPosition(function (p) {
            set(p.coords.latitude, p.coords.longitude, true);
            msg.textContent = 'Placed at your location (±' + Math.round(p.coords.accuracy) + ' m). Drag the pin to adjust.';
        }, function () { msg.textContent = 'Could not read your location.'; }, { enableHighAccuracy: true, timeout: 20000 });
    });
    draw(true);
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>