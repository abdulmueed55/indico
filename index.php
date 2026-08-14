<?php
/**
 * Indico Bulk Email Tool
 *
 * Standalone tool to send bulk emails to Indico event registrants
 * through the Indico platform's own email system.
 *
 * Usage: php -S localhost:8000
 * Then open http://localhost:8000 in your browser.
 */

session_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/indico-api.php';

$config  = load_config();
$action  = $_POST['action'] ?? $_GET['action'] ?? '';
$message = null;

// ── Save settings ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_settings') {
    $url   = trim($_POST['indico_url'] ?? '');
    $token = trim($_POST['api_token'] ?? '');
    if ($url && $token) {
        save_config($url, $token);
        $config = load_config();
        $message = ['type' => 'ok', 'text' => 'Settings saved successfully.'];
    } else {
        $message = ['type' => 'bad', 'text' => 'Both URL and token are required.'];
    }
}

// ── Fetch registrants ───────────────────────────────────────────
$registrants = [];
$fetchError  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'fetch') {
    $eventUrl  = trim($_POST['event_url'] ?? '');
    $eventId   = (int) ($_POST['event_id'] ?? 0);
    $regFormId = (int) ($_POST['regform_id'] ?? 0);

    if ($eventUrl) {
        $parsed = indico_parse_url($eventUrl);
        if ($parsed['event_id'])   $eventId   = $parsed['event_id'];
        if ($parsed['regform_id']) $regFormId  = $parsed['regform_id'];
    }

    if ($eventId <= 0) {
        $fetchError = 'Event ID is required. Paste the Indico URL or enter the ID manually.';
    } elseif ($regFormId <= 0) {
        $fetchError = 'Registration form ID is required (the number after /registration/ in the URL).';
    } else {
        $res = indico_fetch_registrants($config['indico_url'], $config['api_token'], $eventId, $regFormId);
        if (!$res['ok']) {
            $fetchError = $res['error'];
        } elseif (empty($res['registrants'])) {
            $fetchError = 'API returned success but no registrants found. The event may have no registrations, or the response format is different.';
        } else {
            $registrants = $res['registrants'];
            $_SESSION['registrants'] = $registrants;
            $_SESSION['event_id']    = $eventId;
            $_SESSION['regform_id']  = $regFormId;
            $message = ['type' => 'ok', 'text' => "Loaded {$res['total']} registrants via {$res['endpoint']}."];
        }
    }
}

// ── Upload CSV ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'upload_csv') {
    if (empty($_FILES['csv_file']['tmp_name']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        $fetchError = 'Please select a CSV file.';
    } else {
        $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
        $header = fgetcsv($fh);
        if (!$header) {
            $fetchError = 'CSV is empty.';
            fclose($fh);
        } else {
            $header   = array_map(fn($h) => strtolower(trim($h)), $header);
            $emailCol = array_search('email', $header);
            $nameCol  = array_search('name', $header);
            if ($nameCol === false) $nameCol = array_search('full_name', $header);
            if ($nameCol === false) $nameCol = array_search('first_name', $header);

            if ($emailCol === false) {
                $fetchError = 'CSV must have an "Email" column. Found: ' . implode(', ', $header);
                fclose($fh);
            } else {
                $parsed = [];
                $row = 0;
                while (($line = fgetcsv($fh)) !== false) {
                    $email = trim($line[$emailCol] ?? '');
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
                    $name = $nameCol !== false ? trim($line[$nameCol] ?? '') : '';
                    $parsed[] = [
                        'id'    => ++$row,
                        'email' => $email,
                        'name'  => $name ?: '(no name)',
                        'state' => 'csv',
                    ];
                }
                fclose($fh);
                if (empty($parsed)) {
                    $fetchError = 'No valid emails found in CSV.';
                } else {
                    $registrants = $parsed;
                    $_SESSION['registrants'] = $registrants;
                    $_SESSION['event_id']    = (int) ($_POST['csv_event_id'] ?? 0);
                    $_SESSION['regform_id']  = 0;
                }
            }
        }
    }
}

// ── Send email ──────────────────────────────────────────────────
$sendResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'send_email') {
    $subject   = trim($_POST['subject'] ?? '');
    $body      = trim($_POST['email_body'] ?? '');
    $eventId   = (int) ($_SESSION['event_id'] ?? 0);
    $regFormId = (int) ($_SESSION['regform_id'] ?? 0);
    $stored    = $_SESSION['registrants'] ?? [];

    if (empty($subject) || empty($body)) {
        $sendResult = ['ok' => false, 'error' => 'Subject and body are required.'];
    } elseif (empty($stored)) {
        $sendResult = ['ok' => false, 'error' => 'No registrants loaded. Fetch or upload first.'];
    } else {
        $ids = array_column($stored, 'id');
        $res = indico_send_email($config['indico_url'], $config['api_token'], $eventId, $regFormId, $ids, $subject, $body);

        if ($res['ok']) {
            $sendResult = ['ok' => true, 'count' => count($stored)];
            log_send($eventId, $subject, count($stored), 'sent');
            unset($_SESSION['registrants'], $_SESSION['event_id'], $_SESSION['regform_id']);
        } else {
            $sendResult = ['ok' => false, 'error' => $res['error']];
            log_send($eventId, $subject, count($stored), 'failed', $res['error']);
        }
    }
}

// Restore from session
if (empty($registrants) && !empty($_SESSION['registrants'])) {
    $registrants = $_SESSION['registrants'];
}
$eventId   = $_SESSION['event_id'] ?? 0;
$regFormId = $_SESSION['regform_id'] ?? 0;

$configured = !empty($config['api_token']);
$sendLog    = load_send_log();

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Indico Bulk Email Tool</title>
<link rel="stylesheet" href="style.css">
</head>
<body>

<header>
  <div class="header-inner">
    <div class="brand">
      <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="18" rx="2"/><path d="M2 8h20"/><path d="m9 13 2 2 4-4"/></svg>
      <div>
        <div class="brand-name">Indico Bulk Email</div>
        <div class="brand-sub">Send emails to event registrants</div>
      </div>
    </div>
    <div class="status-pill <?= $configured ? 'ok' : 'bad' ?>">
      <?= $configured ? 'Connected' : 'Not configured' ?>
    </div>
  </div>
</header>

<main>
  <?php if ($message): ?>
    <div class="alert <?= $message['type'] ?>">
      <?= $e($message['text']) ?>
    </div>
  <?php endif; ?>

  <!-- ── Settings ──────────────────────────────────────────── -->
  <div class="card" id="settings">
    <div class="card-head">
      <h2>Connection Settings</h2>
      <button class="toggle-btn" onclick="this.closest('.card').classList.toggle('collapsed')">
        <?= $configured ? 'Edit' : 'Setup' ?>
      </button>
    </div>
    <div class="card-body <?= $configured ? 'initially-hidden' : '' ?>" id="settings-body">
      <form method="post">
        <input type="hidden" name="action" value="save_settings">
        <div class="form-row">
          <label>
            <span>Indico URL</span>
            <input type="url" name="indico_url" value="<?= $e($config['indico_url']) ?>" placeholder="https://indico.un.org" required>
            <small>Your Indico instance base URL</small>
          </label>
          <label>
            <span>API Token</span>
            <input type="password" name="api_token" value="<?= $e($config['api_token']) ?>" placeholder="Your API token" required>
            <small>Get from Indico &rarr; My Profile &rarr; API Tokens</small>
          </label>
        </div>
        <button type="submit" class="btn">Save Connection</button>
      </form>
    </div>
  </div>

  <?php if ($configured): ?>

  <!-- ── Step 1: Fetch ─────────────────────────────────────── -->
  <div class="card">
    <div class="card-head">
      <h2>Step 1 &mdash; Load Registrants</h2>
    </div>
    <div class="card-body">
      <?php if ($fetchError): ?>
        <div class="alert bad"><?= $e($fetchError) ?></div>
        <?php if (!empty($res['debug'])): ?>
          <details style="margin-top:8px">
            <summary>Debug info (click to expand)</summary>
            <pre style="background:#f5f5f7;padding:12px;border-radius:6px;font-size:12px;overflow:auto;margin-top:8px"><?= $e($res['debug']) ?></pre>
          </details>
        <?php endif; ?>
      <?php endif; ?>

      <form method="post">
        <input type="hidden" name="action" value="fetch">
        <label>
          <span>Indico Event URL <small>(paste the full URL)</small></span>
          <input type="url" name="event_url"
                 placeholder="https://indico.un.org/event/1024169/manage/registration/26913/registrations/"
                 value="<?= $e($_POST['event_url'] ?? '') ?>">
        </label>

        <details>
          <summary>Or enter IDs manually</summary>
          <div class="form-row" style="margin-top:10px">
            <label>
              <span>Event ID</span>
              <input type="number" name="event_id" value="<?= $eventId ?: '' ?>" placeholder="1024169">
            </label>
            <label>
              <span>Registration Form ID</span>
              <input type="number" name="regform_id" value="<?= $regFormId ?: '' ?>" placeholder="26913">
            </label>
          </div>
        </details>

        <button type="submit" class="btn" style="margin-top:12px">Fetch Registrants</button>
      </form>

      <hr style="margin:20px 0;border:none;border-top:1px solid #e5e5e5">

      <h3 style="margin:0 0 10px;font-size:14px;color:#666">Alternative: Upload CSV</h3>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="action" value="upload_csv">
        <div class="form-row">
          <label>
            <span>CSV file (must have "Email" column)</span>
            <input type="file" name="csv_file" accept=".csv,.txt">
          </label>
          <label>
            <span>Event ID (optional, for logging)</span>
            <input type="number" name="csv_event_id" placeholder="1024169">
          </label>
        </div>
        <button type="submit" class="btn btn-outline">Upload CSV</button>
      </form>
    </div>
  </div>

  <!-- ── Step 2: Send ──────────────────────────────────────── -->
  <?php if ($registrants): ?>
  <div class="card">
    <div class="card-head">
      <h2>Step 2 &mdash; Compose & Send</h2>
      <span class="status-pill ok"><?= count($registrants) ?> registrants</span>
    </div>
    <div class="card-body">
      <?php if ($sendResult && $sendResult['ok']): ?>
        <div class="alert ok">
          Email sent to <?= (int)$sendResult['count'] ?> registrants successfully!
        </div>
      <?php elseif ($sendResult && !$sendResult['ok']): ?>
        <div class="alert bad">
          Send failed: <?= $e($sendResult['error']) ?>
        </div>
      <?php endif; ?>

      <div class="split">
        <div>
          <form method="post">
            <input type="hidden" name="action" value="send_email">
            <label>
              <span>Subject</span>
              <input type="text" name="subject" required placeholder="Email subject line" value="<?= $e($_POST['subject'] ?? '') ?>">
            </label>
            <label>
              <span>Email Body</span>
              <textarea name="email_body" rows="14" required placeholder="Write your email here..."><?= $e($_POST['email_body'] ?? '') ?></textarea>
            </label>
            <div class="alert warn" style="margin:12px 0">
              This will send to <b><?= count($registrants) ?></b> registrants via Indico. This cannot be undone.
            </div>
            <button type="submit" class="btn btn-red"
                    onclick="return confirm('Send this email to <?= count($registrants) ?> registrants? This cannot be undone.')">
              Send to <?= count($registrants) ?> Registrants
            </button>
          </form>
        </div>

        <div>
          <h3>Registrant Preview <small>(first 50)</small></h3>
          <div class="table-scroll">
            <table>
              <thead><tr><th>#</th><th>Name</th><th>Email</th><th>Status</th></tr></thead>
              <tbody>
                <?php foreach (array_slice($registrants, 0, 50) as $i => $r): ?>
                  <tr>
                    <td><?= $i + 1 ?></td>
                    <td><?= $e($r['name'] ?? $r['full_name'] ?? '') ?></td>
                    <td class="mono"><?= $e($r['email']) ?></td>
                    <td><span class="pill <?= ($r['state'] ?? '') === 'complete' ? 'ok' : '' ?>"><?= $e($r['state'] ?? 'loaded') ?></span></td>
                  </tr>
                <?php endforeach; ?>
                <?php if (count($registrants) > 50): ?>
                  <tr><td colspan="4" class="more">... and <?= count($registrants) - 50 ?> more</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php endif; ?>

  <!-- ── Send history ────────────────────────────────────────── -->
  <?php if ($sendLog): ?>
  <div class="card">
    <div class="card-head"><h2>Send History</h2></div>
    <div class="card-body">
      <table>
        <thead><tr><th>Date</th><th>Event</th><th>Subject</th><th>Recipients</th><th>Status</th></tr></thead>
        <tbody>
          <?php foreach (array_reverse($sendLog) as $log): ?>
            <tr>
              <td class="mono"><?= $e($log['date']) ?></td>
              <td><?= (int)$log['event_id'] ?></td>
              <td><?= $e($log['subject']) ?></td>
              <td><?= (int)$log['count'] ?></td>
              <td><span class="pill <?= $log['status'] === 'sent' ? 'ok' : 'bad' ?>"><?= $e($log['status']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>

  <!-- ── Setup guide ─────────────────────────────────────────── -->
  <?php if (!$configured): ?>
  <div class="card">
    <div class="card-head"><h2>How to Get Your Indico API Token</h2></div>
    <div class="card-body">
      <ol>
        <li>Log in to your Indico instance (e.g. <b>indico.un.org</b>)</li>
        <li>Click your name (top right) &rarr; <b>My Profile</b></li>
        <li>Go to <b>API Tokens</b></li>
        <li>Click <b>Create new token</b></li>
        <li>Name: <code>Bulk Email Tool</code></li>
        <li>Scopes: check <b>Event registrants</b> and <b>Everything (all methods)</b></li>
        <li>Click <b>Save</b> and copy the token</li>
        <li>Paste it above in the Connection Settings</li>
      </ol>
    </div>
  </div>
  <?php endif; ?>

</main>

<footer>
  <p>Indico Bulk Email Tool &mdash; Sends emails through the Indico platform so they come from the official Indico address.</p>
</footer>

<script>
document.querySelectorAll('.initially-hidden').forEach(el => el.style.display = 'none');
document.querySelectorAll('.toggle-btn').forEach(btn => {
  btn.addEventListener('click', () => {
    const body = btn.closest('.card').querySelector('.card-body');
    if (body.style.display === 'none') {
      body.style.display = '';
      btn.textContent = 'Hide';
    } else {
      body.style.display = 'none';
      btn.textContent = 'Edit';
    }
  });
});
</script>

</body>
</html>
