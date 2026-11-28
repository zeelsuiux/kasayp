<?php
/**
 * AJAX Quick Set Payment for Sales (Zendenta-Style)
 * Handles both Polish and Rough sales payment recording
 * Diamond ERP
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'અમાન્ય વિનંતી (Invalid Request Method)']);
    exit;
}

require_login();
$user = current_user();
$pdo = getDbConnection();

$csrf = $_POST['csrf_token'] ?? '';
if (!validate_csrf_token($csrf)) {
    echo json_encode(['success' => false, 'message' => 'સિક્યોરિટી ટોકન એક્સપાયર થઈ ગયું છે. પેજ રીફ્રેશ કરો.']);
    exit;
}

$saleType = strtolower(trim($_POST['sale_type'] ?? 'polish')); // 'polish' or 'rough'
$saleId = (int)($_POST['sale_id'] ?? 0);
$payAmount = round((float)($_POST['payment_amount'] ?? 0.0), 2);
$payDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
$payMethod = trim($_POST['payment_method'] ?? 'bank');
$notes = trim($_POST['notes'] ?? '');

if ($saleId <= 0) {
    echo json_encode(['success' => false, 'message' => 'અમાન્ય સેલ્સ આઈડી (Invalid Sale ID)']);
    exit;
}

if ($payAmount <= 0) {
    echo json_encode(['success' => false, 'message' => 'કૃપા કરીને માન્ય રકમ દાખલ કરો (Amount must be greater than 0)']);
    exit;
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) {
    $payDate = date('Y-m-d');
}

$table = ($saleType === 'rough') ? 'rough_sales' : 'polish_sales';

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE id = ? FOR UPDATE");
    $stmt->execute([$saleId]);
    $sale = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$sale) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'સેલ્સ રેકોર્ડ મળ્યો નથી.']);
        exit;
    }

    $netAmount = (float)$sale['net_amount'];
    $currentReceived = (float)($sale['received_amount'] ?? 0.0);
    $newReceived = round($currentReceived + $payAmount, 2);

    $newStatus = 'pending';
    if ($newReceived >= $netAmount) {
        $newStatus = 'paid';
    } elseif ($newReceived > 0) {
        $newStatus = 'partial';
    }

    $combinedNotes = trim((string)($sale['notes'] ?? ''));
    $paymentLog = sprintf(
        "[%s] પેમેન્ટ મળેલ: ₹%s (પદ્ધતિ: %s)%s",
        $payDate,
        number_format($payAmount, 2),
        $payMethod,
        $notes ? " - " . $notes : ""
    );
    $combinedNotes = $combinedNotes ? ($combinedNotes . "\n" . $paymentLog) : $paymentLog;

    $updateStmt = $pdo->prepare("
        UPDATE {$table} 
        SET received_amount = ?, 
            received_date = ?, 
            payment_status = ?, 
            notes = ?
        WHERE id = ?
    ");
    $updateStmt->execute([
        $newReceived,
        $payDate,
        $newStatus,
        $combinedNotes,
        $saleId
    ]);

    // Optional: Record in account_transactions if table exists
    try {
        $actStmt = $pdo->prepare("
            INSERT INTO account_transactions 
            (transaction_type, reference_type, reference_id, party_id, amount, transaction_date, payment_method, notes, created_by, created_at)
            VALUES ('credit', ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $actStmt->execute([
            $table,
            $saleId,
            (int)$sale['party_id'],
            $payAmount,
            $payDate,
            $payMethod,
            $notes ?: 'સેલ્સ બિલ પેમેન્ટ જમા',
            (int)($user['id'] ?? 1)
        ]);
    } catch (\Throwable $ignored) {
        // Table or columns might differ; main sales update succeeded
    }

    $pdo->commit();

    $remainingBalance = max(0.0, $netAmount - $newReceived);

    echo json_encode([
        'success' => true,
        'message' => 'પેમેન્ટ સફળતાપૂર્વક નોંધાયું!',
        'new_status' => $newStatus,
        'new_received' => number_format($newReceived, 2),
        'new_received_raw' => $newReceived,
        'new_balance' => number_format($remainingBalance, 2),
        'new_balance_raw' => $remainingBalance,
        'is_fully_paid' => ($newStatus === 'paid')
    ]);
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode([
        'success' => false,
        'message' => 'ડેટાબેઝ એરર: ' . $e->getMessage()
    ]);
}
