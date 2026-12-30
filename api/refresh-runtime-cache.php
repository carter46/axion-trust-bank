<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/security.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo 'Admin sign-in required.';
    exit;
}

$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::validateCSRFToken($_POST['csrf_token'] ?? '')) {
        http_response_code(400);
        $result = 'Invalid request token. Reload this page and try again.';
    } else {
        clearstatcache(true);
        if (function_exists('opcache_reset') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
            $result = opcache_reset()
                ? 'PHP OPcache was reset. Reload the dashboard and admin user page.'
                : 'The hosting server refused the OPcache reset. Ask the host to restart PHP-FPM or clear OPcache.';
        } else {
            $result = 'OPcache is not enabled for this PHP runtime. The live site may be serving another document root or a host-level page cache.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Refresh deployed PHP cache</title>
  <style>body{font:16px system-ui,sans-serif;background:#f1f5f9;color:#0f172a;margin:0;padding:32px}.panel{max-width:620px;margin:auto;background:white;border:1px solid #dbe3ee;border-radius:14px;padding:24px;box-shadow:0 8px 28px #0f172a12}button,a{display:inline-block;border:0;border-radius:8px;padding:11px 15px;background:#12345a;color:#fff;text-decoration:none;font:inherit;font-weight:650;cursor:pointer}.result{padding:12px;background:#eff6ff;border-radius:8px;margin:18px 0}</style>
</head>
<body><main class="panel">
  <h1>Refresh deployed PHP cache</h1>
  <p>This clears PHP OPcache when the hosting server allows it. It does not change database data or application files.</p>
  <?php if ($result !== null): ?><div class="result"><?php echo htmlspecialchars($result, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Security::generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
    <button type="submit">Clear PHP cache</button>
  </form>
  <p><a href="<?php echo htmlspecialchars(SITE_URL . '/dashboard', ENT_QUOTES, 'UTF-8'); ?>">Return to dashboard</a></p>
</main></body></html>
