<?php
error_reporting(0);
ini_set('display_errors', 0);
ob_start();
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../models/Account.php';
require_once __DIR__ . '/../models/User.php';
ob_end_clean();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || ($_SESSION['user_role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON input']);
    exit;
}

$accountId = (int)($input['account_id'] ?? 0);
$freeze = !empty($input['freeze']);
$days = array_key_exists('days', $input) ? (int)$input['days'] : 365; // Compatibility with the existing bulk-freeze controls.
$reason = trim((string)($input['reason'] ?? 'Administrative funds freeze'));
$sendEmail = !empty($input['send_email']);
if ($accountId <= 0 || ($freeze && ($days < 1 || $days > 365))) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Select an account and a freeze duration from 1 to 365 days']);
    exit;
}
enforceDemoUserAdminAccessForAccountId($accountId);

try {
    $db = Database::getInstance();
    $stmt = $db->query('SELECT a.*, u.id AS owner_id, u.email, u.full_name, u.role FROM accounts a JOIN users u ON u.id = a.user_id WHERE a.id = ? LIMIT 1', [$accountId]);
    $row = dbFetchRow($stmt);
    if (!$row || ($row['role'] ?? '') === 'admin') {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account not found']);
        exit;
    }
    if (($row['status'] ?? '') === 'closed') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Closed accounts cannot be frozen']);
        exit;
    }

    if ($freeze) {
        $until = (new DateTimeImmutable('now'))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
        $ok = $db->query('UPDATE accounts SET funds_frozen = 1, funds_frozen_until = ?, funds_freeze_reason = ?, updated_at = NOW() WHERE id = ?', [$until, substr($reason !== '' ? $reason : 'Administrative funds freeze', 0, 255), $accountId]);
        $action = 'ADMIN_ACCOUNT_FUNDS_FROZEN';
        $message = 'Account funds frozen until ' . $until;
    } else {
        $ok = $db->query("UPDATE accounts SET funds_frozen = 0, funds_frozen_until = NULL, funds_freeze_reason = NULL, status = IF(status = 'frozen', 'active', status), updated_at = NOW() WHERE id = ?", [$accountId]);
        $action = 'ADMIN_ACCOUNT_FUNDS_UNFROZEN';
        $message = 'Account funds unfrozen';
    }
    if (!$ok) {
        throw new RuntimeException('Account update failed');
    }
    logActivity((int)$_SESSION['user_id'], $action, ($freeze ? 'Froze funds in ' : 'Unfroze funds in ') . $row['account_number'] . ' for user ' . $row['email']);

    $emailSent = false;
    if ($freeze && $sendEmail && !empty($row['email'])) {
        $siteName = htmlspecialchars(getSiteName(), ENT_QUOTES, 'UTF-8');
        $name = htmlspecialchars($row['full_name'] ?? 'Customer', ENT_QUOTES, 'UTF-8');
        $number = htmlspecialchars($row['account_number'], ENT_QUOTES, 'UTF-8');
        $safeReason = htmlspecialchars($reason !== '' ? $reason : 'Administrative review', ENT_QUOTES, 'UTF-8');
        $untilLabel = htmlspecialchars(date('F j, Y g:i A', strtotime($until)), ENT_QUOTES, 'UTF-8');
        $body = '<p>Hello ' . $name . ',</p><p>Funds in your ' . htmlspecialchars(ucfirst($row['account_type']) . ' account', ENT_QUOTES, 'UTF-8') . ' ending in ' . substr($number, -4) . ' have been temporarily frozen. Your account access remains available, but transfers from this account are disabled during the freeze.</p><p><strong>Reason:</strong> ' . $safeReason . '<br><strong>Until:</strong> ' . $untilLabel . '</p><p>Please contact support if you have questions.</p><p>' . $siteName . '</p>';
        $emailSent = (bool)sendEmail($row['email'], 'Temporary account funds freeze - ' . getSiteName(), $body);
    }
    echo json_encode(['success' => true, 'message' => $message, 'email_sent' => $emailSent, 'frozen_until' => $freeze ? $until : null]);
} catch (Throwable $e) {
    error_log('admin-freeze-account: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to update account funds freeze status']);
}
