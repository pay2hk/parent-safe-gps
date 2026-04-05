<?php
/**
 * Parking QR Alert System (Single-file PHP)
 * ------------------------------------------------------------
 * Shared-hosting friendly script with:
 * - Public QR alert page:  ?q={vehicle_token}
 * - Admin panel:            ?admin=1
 * - Modern dashboard UI (vanilla HTML/CSS/JS)
 * - Operator configuration (multiple API providers)
 * - Generic provider API dispatch via cURL
 *
 * Requirements:
 * - PHP 8.0+
 * - PDO SQLite extension enabled
 * - cURL extension enabled
 */

declare(strict_types=1);
session_start();
date_default_timezone_set('UTC');

const APP_NAME = 'Parking QR Alert System';
const DB_FILE = __DIR__ . '/parking_qr.sqlite';
const DEFAULT_ADMIN_USER = 'admin';
const DEFAULT_ADMIN_PASS = 'admin123'; // change after first login

$pdo = new PDO('sqlite:' . DB_FILE, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
initDb($pdo);
route($pdo);

function route(PDO $pdo): void
{
    $qToken = trim((string)($_GET['q'] ?? ''));
    $isAdmin = isset($_GET['admin']) || (isset($_SESSION['admin']) && $_SESSION['admin'] === true);

    if ($qToken !== '') {
        handlePublicFlow($pdo, $qToken);
        return;
    }

    if ($isAdmin) {
        handleAdminFlow($pdo);
        return;
    }

    renderLanding();
}

function initDb(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS admins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS operators (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            provider_type TEXT NOT NULL,
            endpoint_url TEXT NOT NULL,
            api_key TEXT,
            api_secret TEXT,
            sender_id TEXT,
            extra_headers TEXT,
            enabled INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS owners (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            full_name TEXT NOT NULL,
            phone TEXT NOT NULL,
            whatsapp TEXT,
            created_at TEXT NOT NULL
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS vehicles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id INTEGER NOT NULL,
            plate_number TEXT NOT NULL,
            nickname TEXT,
            qr_token TEXT UNIQUE NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            FOREIGN KEY (owner_id) REFERENCES owners(id)
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS alerts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            vehicle_id INTEGER NOT NULL,
            operator_id INTEGER,
            channel TEXT NOT NULL,
            reason TEXT NOT NULL,
            scanner_note TEXT,
            scanner_ip TEXT,
            status TEXT NOT NULL,
            request_payload TEXT,
            provider_response TEXT,
            created_at TEXT NOT NULL,
            FOREIGN KEY (vehicle_id) REFERENCES vehicles(id),
            FOREIGN KEY (operator_id) REFERENCES operators(id)
        )"
    );

    $admin = $pdo->query("SELECT * FROM admins LIMIT 1")->fetch();
    if (!$admin) {
        $stmt = $pdo->prepare("INSERT INTO admins (username, password_hash, created_at) VALUES (?, ?, ?)");
        $stmt->execute([
            DEFAULT_ADMIN_USER,
            password_hash(DEFAULT_ADMIN_PASS, PASSWORD_DEFAULT),
            nowUtc(),
        ]);
    }
}

function handlePublicFlow(PDO $pdo, string $qToken): void
{
    $vehicle = findVehicleByToken($pdo, $qToken);
    if (!$vehicle || (int)$vehicle['active'] !== 1) {
        renderPage('Invalid QR', '<p>This QR code is invalid or inactive.</p>');
        return;
    }

    $operators = getEnabledOperators($pdo);
    $errors = [];
    $success = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!validateCsrf($_POST['csrf'] ?? '')) {
            $errors[] = 'Invalid session token. Please refresh and try again.';
        }

        $channel = trim((string)($_POST['channel'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        $operatorId = (int)($_POST['operator_id'] ?? 0);

        if (!in_array($channel, ['call', 'whatsapp'], true)) {
            $errors[] = 'Select a valid alert channel.';
        }
        if ($reason === '') {
            $errors[] = 'Please select a reason.';
        }
        if ($operatorId <= 0) {
            $errors[] = 'No operator selected.';
        }

        if (!$errors) {
            $operator = findOperator($pdo, $operatorId);
            if (!$operator || (int)$operator['enabled'] !== 1) {
                $errors[] = 'Selected operator is unavailable.';
            } else {
                $payload = [
                    'event' => 'parking_alert',
                    'channel' => $channel,
                    'vehicle_plate' => $vehicle['plate_number'],
                    'vehicle_nickname' => $vehicle['nickname'],
                    'owner_phone' => $vehicle['phone'],
                    'owner_whatsapp' => $vehicle['whatsapp'] ?: $vehicle['phone'],
                    'reason' => $reason,
                    'scanner_note' => $note,
                    'masked_mode' => true,
                    'timestamp' => nowUtc(),
                ];

                [$status, $response, $rawRequest] = dispatchToOperator($operator, $payload);
                saveAlert($pdo, [
                    'vehicle_id' => (int)$vehicle['id'],
                    'operator_id' => (int)$operator['id'],
                    'channel' => $channel,
                    'reason' => $reason,
                    'scanner_note' => $note,
                    'scanner_ip' => getClientIp(),
                    'status' => $status,
                    'request_payload' => $rawRequest,
                    'provider_response' => $response,
                ]);

                if ($status === 'sent') {
                    $success = 'Alert sent successfully. The owner will be notified via masked channel.';
                } else {
                    $errors[] = 'Alert failed to send. Please try another operator or retry.';
                }
            }
        }
    }

    $title = 'Report Parking Risk';
    ob_start();
    ?>
    <div class="card">
        <h1><?= e($title) ?></h1>
        <p class="muted">Vehicle: <strong><?= e($vehicle['plate_number']) ?></strong><?= $vehicle['nickname'] ? ' (' . e($vehicle['nickname']) . ')' : '' ?></p>
        <p>This system keeps both numbers private and sends only masked communication.</p>

        <?php if ($success): ?>
            <div class="alert success"><?= e($success) ?></div>
        <?php endif; ?>

        <?php foreach ($errors as $error): ?>
            <div class="alert error"><?= e($error) ?></div>
        <?php endforeach; ?>

        <form method="post" class="stack">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">

            <label>Notify by</label>
            <select name="channel" required>
                <option value="">Choose channel</option>
                <option value="call">Masked Call</option>
                <option value="whatsapp">Masked WhatsApp</option>
            </select>

            <label>Reason</label>
            <select name="reason" required>
                <option value="">Choose reason</option>
                <option>Wrong parking / blocking</option>
                <option>Car at risk or tow zone</option>
                <option>Lights are on</option>
                <option>Window open / possible security issue</option>
                <option>Other</option>
            </select>

            <label>Operator</label>
            <select name="operator_id" required>
                <option value="">Choose operator API</option>
                <?php foreach ($operators as $op): ?>
                    <option value="<?= (int)$op['id'] ?>"><?= e($op['name']) ?> (<?= e($op['provider_type']) ?>)</option>
                <?php endforeach; ?>
            </select>

            <label>Optional note</label>
            <textarea name="note" rows="3" maxlength="200" placeholder="Short message..."></textarea>

            <button class="btn">Send Alert</button>
        </form>
    </div>
    <?php
    renderPage($title, ob_get_clean());
}

function handleAdminFlow(PDO $pdo): void
{
    if (isset($_GET['logout'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: ?admin=1');
        exit;
    }

    if (!isAdminAuth()) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
            $u = trim((string)($_POST['username'] ?? ''));
            $p = (string)($_POST['password'] ?? '');
            $admin = $pdo->prepare("SELECT * FROM admins WHERE username = ? LIMIT 1");
            $admin->execute([$u]);
            $row = $admin->fetch();
            if ($row && password_verify($p, $row['password_hash'])) {
                $_SESSION['admin'] = true;
                $_SESSION['csrf'] = bin2hex(random_bytes(24));
                header('Location: ?admin=1');
                exit;
            }
            renderAdminLogin('Invalid credentials.');
            return;
        }
        renderAdminLogin();
        return;
    }

    $flash = null;
    $error = null;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!validateCsrf($_POST['csrf'] ?? '')) {
            $error = 'Invalid CSRF token.';
        } else {
            $action = (string)($_POST['action'] ?? '');
            if ($action === 'create_owner_vehicle') {
                [$flash, $error] = createOwnerVehicle($pdo, $_POST);
            } elseif ($action === 'create_operator') {
                [$flash, $error] = createOperator($pdo, $_POST);
            } elseif ($action === 'toggle_operator') {
                [$flash, $error] = toggleOperator($pdo, (int)($_POST['operator_id'] ?? 0));
            } elseif ($action === 'regen_qr') {
                [$flash, $error] = regenerateQr($pdo, (int)($_POST['vehicle_id'] ?? 0));
            }
        }
    }

    $stats = [
        'owners' => (int)$pdo->query('SELECT COUNT(*) FROM owners')->fetchColumn(),
        'vehicles' => (int)$pdo->query('SELECT COUNT(*) FROM vehicles')->fetchColumn(),
        'operators' => (int)$pdo->query('SELECT COUNT(*) FROM operators')->fetchColumn(),
        'alerts' => (int)$pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn(),
    ];

    $owners = $pdo->query("SELECT * FROM owners ORDER BY id DESC LIMIT 100")->fetchAll();
    $vehicles = $pdo->query("SELECT v.*, o.full_name, o.phone FROM vehicles v JOIN owners o ON o.id=v.owner_id ORDER BY v.id DESC LIMIT 200")->fetchAll();
    $operators = $pdo->query("SELECT * FROM operators ORDER BY id DESC")->fetchAll();
    $alerts = $pdo->query("SELECT a.*, v.plate_number, o.name AS operator_name
        FROM alerts a
        JOIN vehicles v ON v.id=a.vehicle_id
        LEFT JOIN operators o ON o.id=a.operator_id
        ORDER BY a.id DESC LIMIT 100")->fetchAll();

    ob_start();
    ?>
    <header class="topbar">
        <h1><?= e(APP_NAME) ?> — Admin</h1>
        <a href="?admin=1&logout=1" class="link-btn">Logout</a>
    </header>

    <?php if ($flash): ?><div class="alert success"><?= e($flash) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>

    <section class="grid stats">
        <div class="stat"><span>Owners</span><strong><?= $stats['owners'] ?></strong></div>
        <div class="stat"><span>Vehicles</span><strong><?= $stats['vehicles'] ?></strong></div>
        <div class="stat"><span>Operators</span><strong><?= $stats['operators'] ?></strong></div>
        <div class="stat"><span>Alerts</span><strong><?= $stats['alerts'] ?></strong></div>
    </section>

    <section class="grid cols-2">
        <div class="card">
            <h2>Add Owner + Vehicle</h2>
            <form method="post" class="stack">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="action" value="create_owner_vehicle">
                <input name="full_name" placeholder="Owner full name" required>
                <input name="phone" placeholder="Owner phone" required>
                <input name="whatsapp" placeholder="Owner WhatsApp (optional)">
                <input name="plate_number" placeholder="Plate number" required>
                <input name="nickname" placeholder="Car nickname (optional)">
                <button class="btn">Create Vehicle QR</button>
            </form>
        </div>

        <div class="card">
            <h2>Add Operator API</h2>
            <form method="post" class="stack">
                <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="action" value="create_operator">
                <input name="name" placeholder="Operator name (e.g. Twilio Prod)" required>
                <input name="provider_type" placeholder="Provider type (twilio/custom)" required>
                <input name="endpoint_url" placeholder="API endpoint URL" required>
                <input name="api_key" placeholder="API key">
                <input name="api_secret" placeholder="API secret / token">
                <input name="sender_id" placeholder="Masked sender number/id">
                <textarea name="extra_headers" rows="3" placeholder='JSON headers: {"X-API-VERSION":"v1"}'></textarea>
                <button class="btn">Save Operator</button>
            </form>
        </div>
    </section>

    <section class="card">
        <h2>Operators</h2>
        <table>
            <thead><tr><th>ID</th><th>Name</th><th>Type</th><th>Endpoint</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($operators as $op): ?>
                <tr>
                    <td><?= (int)$op['id'] ?></td>
                    <td><?= e($op['name']) ?></td>
                    <td><?= e($op['provider_type']) ?></td>
                    <td class="mono"><?= e($op['endpoint_url']) ?></td>
                    <td><?= (int)$op['enabled'] ? 'Enabled' : 'Disabled' ?></td>
                    <td>
                        <form method="post">
                            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                            <input type="hidden" name="action" value="toggle_operator">
                            <input type="hidden" name="operator_id" value="<?= (int)$op['id'] ?>">
                            <button class="btn small" type="submit"><?= (int)$op['enabled'] ? 'Disable' : 'Enable' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <section class="card">
        <h2>Vehicles & QR Links</h2>
        <table>
            <thead><tr><th>Plate</th><th>Owner</th><th>Phone</th><th>QR URL</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($vehicles as $v): ?>
                <tr>
                    <td><?= e($v['plate_number']) ?></td>
                    <td><?= e($v['full_name']) ?></td>
                    <td><?= e(maskPhone($v['phone'])) ?></td>
                    <td class="mono"><?= e(qrUrl($v['qr_token'])) ?></td>
                    <td>
                        <form method="post" class="inline">
                            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                            <input type="hidden" name="action" value="regen_qr">
                            <input type="hidden" name="vehicle_id" value="<?= (int)$v['id'] ?>">
                            <button class="btn small" type="submit">Regenerate QR</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <section class="card">
        <h2>Recent Alerts</h2>
        <table>
            <thead><tr><th>Time (UTC)</th><th>Plate</th><th>Channel</th><th>Reason</th><th>Operator</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($alerts as $a): ?>
                <tr>
                    <td><?= e($a['created_at']) ?></td>
                    <td><?= e($a['plate_number']) ?></td>
                    <td><?= e($a['channel']) ?></td>
                    <td><?= e($a['reason']) ?></td>
                    <td><?= e($a['operator_name'] ?: '-') ?></td>
                    <td><?= e($a['status']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php
    renderPage('Admin Dashboard', ob_get_clean(), true);
}

function createOwnerVehicle(PDO $pdo, array $data): array
{
    $fullName = trim((string)($data['full_name'] ?? ''));
    $phone = trim((string)($data['phone'] ?? ''));
    $whatsapp = trim((string)($data['whatsapp'] ?? ''));
    $plate = strtoupper(trim((string)($data['plate_number'] ?? '')));
    $nickname = trim((string)($data['nickname'] ?? ''));

    if ($fullName === '' || $phone === '' || $plate === '') {
        return [null, 'Name, phone, and plate are required.'];
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO owners (full_name, phone, whatsapp, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$fullName, $phone, $whatsapp, nowUtc()]);
        $ownerId = (int)$pdo->lastInsertId();

        $v = $pdo->prepare('INSERT INTO vehicles (owner_id, plate_number, nickname, qr_token, active, created_at) VALUES (?, ?, ?, ?, 1, ?)');
        $v->execute([$ownerId, $plate, $nickname, generateToken(), nowUtc()]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return [null, 'Could not create owner/vehicle: ' . $e->getMessage()];
    }

    return ['Owner + vehicle created successfully.', null];
}

function createOperator(PDO $pdo, array $data): array
{
    $name = trim((string)($data['name'] ?? ''));
    $providerType = trim((string)($data['provider_type'] ?? ''));
    $endpoint = trim((string)($data['endpoint_url'] ?? ''));
    $key = trim((string)($data['api_key'] ?? ''));
    $secret = trim((string)($data['api_secret'] ?? ''));
    $senderId = trim((string)($data['sender_id'] ?? ''));
    $extra = trim((string)($data['extra_headers'] ?? ''));

    if ($name === '' || $providerType === '' || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
        return [null, 'Provide valid operator name, type, and endpoint URL.'];
    }

    if ($extra !== '') {
        json_decode($extra, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [null, 'Extra headers must be valid JSON.'];
        }
    }

    $stmt = $pdo->prepare('INSERT INTO operators (name, provider_type, endpoint_url, api_key, api_secret, sender_id, extra_headers, enabled, created_at, updated_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
    $stmt->execute([$name, $providerType, $endpoint, $key, $secret, $senderId, $extra, nowUtc(), nowUtc()]);

    return ['Operator API saved.', null];
}

function toggleOperator(PDO $pdo, int $id): array
{
    if ($id <= 0) {
        return [null, 'Invalid operator ID.'];
    }
    $op = findOperator($pdo, $id);
    if (!$op) {
        return [null, 'Operator not found.'];
    }
    $new = ((int)$op['enabled'] === 1) ? 0 : 1;
    $stmt = $pdo->prepare('UPDATE operators SET enabled = ?, updated_at = ? WHERE id = ?');
    $stmt->execute([$new, nowUtc(), $id]);
    return ['Operator status updated.', null];
}

function regenerateQr(PDO $pdo, int $vehicleId): array
{
    if ($vehicleId <= 0) {
        return [null, 'Invalid vehicle ID.'];
    }
    $stmt = $pdo->prepare('UPDATE vehicles SET qr_token = ? WHERE id = ?');
    $stmt->execute([generateToken(), $vehicleId]);
    if ($stmt->rowCount() === 0) {
        return [null, 'Vehicle not found.'];
    }
    return ['QR token regenerated.', null];
}

function dispatchToOperator(array $operator, array $payload): array
{
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    if (!empty($operator['api_key'])) {
        $headers[] = 'X-API-KEY: ' . $operator['api_key'];
    }
    if (!empty($operator['api_secret'])) {
        $headers[] = 'X-API-SECRET: ' . $operator['api_secret'];
    }
    if (!empty($operator['sender_id'])) {
        $payload['sender_id'] = $operator['sender_id'];
    }

    if (!empty($operator['extra_headers'])) {
        $extra = json_decode((string)$operator['extra_headers'], true);
        if (is_array($extra)) {
            foreach ($extra as $k => $v) {
                $headers[] = $k . ': ' . $v;
            }
        }
    }

    $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $ch = curl_init((string)$operator['endpoint_url']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $jsonPayload,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);

    $response = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($error) {
        return ['failed', 'cURL error: ' . $error, (string)$jsonPayload];
    }

    if ($code >= 200 && $code < 300) {
        return ['sent', (string)$response, (string)$jsonPayload];
    }

    return ['failed', 'HTTP ' . $code . ' response: ' . (string)$response, (string)$jsonPayload];
}

function saveAlert(PDO $pdo, array $d): void
{
    $stmt = $pdo->prepare('INSERT INTO alerts (vehicle_id, operator_id, channel, reason, scanner_note, scanner_ip, status, request_payload, provider_response, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $d['vehicle_id'],
        $d['operator_id'],
        $d['channel'],
        $d['reason'],
        $d['scanner_note'],
        $d['scanner_ip'],
        $d['status'],
        $d['request_payload'],
        $d['provider_response'],
        nowUtc(),
    ]);
}

function findVehicleByToken(PDO $pdo, string $token): ?array
{
    $stmt = $pdo->prepare('SELECT v.*, o.phone, o.whatsapp FROM vehicles v JOIN owners o ON o.id=v.owner_id WHERE v.qr_token = ? LIMIT 1');
    $stmt->execute([$token]);
    $r = $stmt->fetch();
    return $r ?: null;
}

function findOperator(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM operators WHERE id=? LIMIT 1');
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r ?: null;
}

function getEnabledOperators(PDO $pdo): array
{
    $stmt = $pdo->query('SELECT * FROM operators WHERE enabled=1 ORDER BY id DESC');
    return $stmt->fetchAll();
}

function renderLanding(): void
{
    $html = '<div class="card"><h1>' . e(APP_NAME) . '</h1><p>Scan vehicle QR to report wrong parking/risk.</p><p><a class="btn" href="?admin=1">Open Admin Dashboard</a></p></div>';
    renderPage(APP_NAME, $html);
}

function renderAdminLogin(?string $error = null): void
{
    ob_start();
    ?>
    <div class="card login">
        <h1>Admin Login</h1>
        <p class="muted">Default: <code>admin / admin123</code> (change immediately).</p>
        <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
        <form method="post" class="stack">
            <input type="hidden" name="action" value="login">
            <input name="username" placeholder="Username" required autofocus>
            <input name="password" type="password" placeholder="Password" required>
            <button class="btn">Login</button>
        </form>
    </div>
    <?php
    renderPage('Admin Login', ob_get_clean(), true);
}

function renderPage(string $title, string $content, bool $admin = false): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($title) . '</title>';
    ?>
    <style>
        :root{--bg:#0b1220;--card:#111a2e;--line:#24324f;--text:#e7edf8;--muted:#9fb0d1;--brand:#4f8cff;--ok:#1faa76;--err:#e44c65}
        *{box-sizing:border-box} body{margin:0;font-family:Inter,Segoe UI,Arial,sans-serif;background:linear-gradient(180deg,#0a1020,#0f1630 35%,#0a1020);color:var(--text)}
        .wrap{max-width:1180px;margin:30px auto;padding:0 16px}
        .card{background:rgba(17,26,46,.95);border:1px solid var(--line);border-radius:14px;padding:18px;margin-bottom:16px;box-shadow:0 10px 35px rgba(0,0,0,.25)}
        h1,h2{margin:0 0 10px} h1{font-size:1.4rem} h2{font-size:1.1rem}
        .muted{color:var(--muted)} .mono{font-family:ui-monospace,Menlo,monospace;font-size:.9rem}
        .grid{display:grid;gap:12px} .cols-2{grid-template-columns:repeat(auto-fit,minmax(290px,1fr))}
        .stats{grid-template-columns:repeat(auto-fit,minmax(140px,1fr))} .stat{background:#0d1529;border:1px solid var(--line);border-radius:10px;padding:12px}.stat span{color:var(--muted);display:block}.stat strong{font-size:1.5rem}
        .topbar{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:16px}
        .stack{display:flex;flex-direction:column;gap:10px} .inline{display:inline}
        input,select,textarea{width:100%;background:#0a1326;color:var(--text);border:1px solid #28395d;border-radius:10px;padding:10px 12px;outline:none}
        input:focus,select:focus,textarea:focus{border-color:var(--brand);box-shadow:0 0 0 2px rgba(79,140,255,.2)}
        .btn{appearance:none;border:none;background:linear-gradient(180deg,#5c97ff,#3b75f8);color:#fff;padding:10px 14px;border-radius:10px;font-weight:700;cursor:pointer;display:inline-block;text-decoration:none}
        .btn.small{padding:8px 10px;font-size:.85rem} .link-btn{color:#fff;text-decoration:none;background:#1f2e52;border:1px solid #2c4376;border-radius:8px;padding:8px 10px}
        .alert{padding:10px 12px;border-radius:10px;margin:8px 0} .alert.success{background:rgba(31,170,118,.18);border:1px solid rgba(31,170,118,.4)} .alert.error{background:rgba(228,76,101,.15);border:1px solid rgba(228,76,101,.4)}
        table{width:100%;border-collapse:collapse;overflow:auto;display:block} th,td{border-bottom:1px solid #223456;padding:10px 8px;text-align:left;font-size:.92rem} th{color:#bdd0f5;background:#111b34;position:sticky;top:0}
        code{background:#0a1326;border:1px solid #24375c;padding:2px 6px;border-radius:7px;color:#d1def9}
        .login{max-width:460px;margin:40px auto}
    </style>
    <?php
    echo '</head><body><div class="wrap">' . $content . '</div></body></html>';
}

function qrUrl(string $token): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $base = strtok($_SERVER['REQUEST_URI'] ?? '/parking_qr_system.php', '?');
    return $scheme . '://' . $host . $base . '?q=' . urlencode($token);
}

function generateToken(): string
{
    return rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['csrf'];
}

function validateCsrf(string $token): bool
{
    return hash_equals((string)($_SESSION['csrf'] ?? ''), $token);
}

function isAdminAuth(): bool
{
    return !empty($_SESSION['admin']) && $_SESSION['admin'] === true;
}

function nowUtc(): string
{
    return gmdate('Y-m-d H:i:s');
}

function getClientIp(): string
{
    $keys = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
    foreach ($keys as $k) {
        if (!empty($_SERVER[$k])) {
            return trim(explode(',', (string)$_SERVER[$k])[0]);
        }
    }
    return 'unknown';
}

function maskPhone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) < 4) {
        return '***';
    }
    return str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
