<?php
/**
 * Aavak - Javak (Cash & Bank Book / Income & Expense Management)
 * Kasyap Diamond ERP - Surat & Mumbai
 * Complete Cash In / Cash Out Voucher Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/helpers.php';

require_login();
$user = current_user();
$pdo = getDbConnection();

// Handle New Aavak / Javak Voucher Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_transaction') {
    validate_csrf();

    $accountId = (int)($_POST['bank_account_id'] ?? 0);
    $type      = $_POST['type'] ?? 'debit'; // 'credit' = આવક, 'debit' = જાવક
    $amount    = (float)($_POST['amount'] ?? 0);
    $category  = trim($_POST['category'] ?? 'General');
    $partyId   = !empty($_POST['party_id']) ? (int)$_POST['party_id'] : null;
    $refNo     = trim($_POST['reference_no'] ?? '');
    $payMode   = $_POST['payment_mode'] ?? 'cash';
    $txDate    = !empty($_POST['transaction_date']) ? $_POST['transaction_date'] : date('Y-m-d');
    $notes     = trim($_POST['notes'] ?? '');

    if ($accountId <= 0) {
        set_flash('error', 'કૃપા કરીને માન્ય બેંક અથવા રોકડ (Cash) ખાતું પસંદ કરો.');
    } elseif ($amount <= 0) {
        set_flash('error', 'કૃપા કરીને શૂન્યથી વધુ રકમ દાખલ કરો.');
    } else {
        try {
            $pdo->beginTransaction();

            // 1. Fetch current account
            $stmtAcc = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ? FOR UPDATE");
            $stmtAcc->execute([$accountId]);
            $acc = $stmtAcc->fetch();

            if (!$acc) {
                throw new Exception("પસંદ કરેલું ખાતું મળ્યું નથી.");
            }

            // 1.1 Strict Insufficient Balance Check for Outgoing Payments (Debits)
            if ($type === 'debit') {
                $curBal = (float)$acc['current_balance'];
                if ($curBal < $amount) {
                    throw new Exception("ખાતામાં પૂરતી સિલક નથી! '{$acc['account_name']}' માં હાલની સિલક ₹" . number_format($curBal, 2) . " છે, જ્યારે ચૂકવવાની રકમ ₹" . number_format($amount, 2) . " છે. સિલક કરતાં વધુ રકમની ચુકવણી થઈ શકે નહીં.");
                }
            }

            // 2. Insert transaction record
            $sqlTx = "INSERT INTO account_transactions 
                      (bank_account_id, type, amount, related_type, category, party_id, reference_no, payment_mode, transaction_date, notes, created_by)
                      VALUES (?, ?, ?, 'other', ?, ?, ?, ?, ?, ?, ?)";
            $stmtTx = $pdo->prepare($sqlTx);
            $stmtTx->execute([
                $accountId,
                $type,
                $amount,
                $category,
                $partyId,
                $refNo,
                $payMode,
                $txDate,
                $notes,
                (int)$user['id']
            ]);
            $txId = (int)$pdo->lastInsertId();

            // 3. Update Bank Account Balance
            if ($type === 'credit') {
                // આવક -> રકમ જમા
                $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?")
                    ->execute([$amount, $accountId]);
            } else {
                // જાવક -> રકમ ઉધાર
                $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance - ? WHERE id = ?")
                    ->execute([$amount, $accountId]);
            }

            $typeLabel = ($type === 'credit') ? 'આવક (Receipt)' : 'જાવક (Payment)';
            log_activity("Transaction $typeLabel", 'Finance', $txId, "Voucher #$txId: $typeLabel of ₹$amount in {$acc['account_name']} ($category)");

            $pdo->commit();
            set_flash('success', "$typeLabel ₹" . number_format($amount, 2) . " સફળતાપૂર્વક નોંધાઈ ગઈ છે.");
            header('Location: ' . BASE_URL . '/modules/finance/transactions.php');
            exit;
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'વાઉચર નોંધવામાં ક્ષતિ: ' . $ex->getMessage());
        }
    }
}

// Handle Transaction Deletion (Reversal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_transaction') {
    validate_csrf();
    $delId = (int)($_POST['transaction_id'] ?? 0);

    try {
        $pdo->beginTransaction();

        $stmtTx = $pdo->prepare("SELECT * FROM account_transactions WHERE id = ? FOR UPDATE");
        $stmtTx->execute([$delId]);
        $tx = $stmtTx->fetch();

        if ($tx) {
            $amount = (float)$tx['amount'];
            $accId = (int)$tx['bank_account_id'];

            // Reverse balance
            if ($tx['type'] === 'credit') {
                // Was credit, reverse by debiting - verify balance first
                $accSt = $pdo->prepare("SELECT current_balance, account_name FROM bank_accounts WHERE id = ? FOR UPDATE");
                $accSt->execute([$accId]);
                $accData = $accSt->fetch();
                if ($accData && (float)$accData['current_balance'] < $amount) {
                    throw new Exception("આ આવક વાઉચર ડિલીટ કરી શકાય તેમ નથી, કારણ કે '{$accData['account_name']}' માં હાલની સિલક ₹" . number_format((float)$accData['current_balance'], 2) . " છે, જ્યારે ઉલટાવવાની રકમ ₹" . number_format($amount, 2) . " છે.");
                }
                $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance - ? WHERE id = ?")
                    ->execute([$amount, $accId]);
            } else {
                // Was debit, reverse by crediting
                $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?")
                    ->execute([$amount, $accId]);
            }

            // Delete transaction
            $pdo->prepare("DELETE FROM account_transactions WHERE id = ?")->execute([$delId]);

            log_activity('Transaction Deleted', 'Finance', $delId, "Reversed and deleted voucher #$delId of ₹$amount");
            $pdo->commit();
            set_flash('success', 'વાઉચર સફળતાપૂર્વક કાઢી નાખવામાં આવ્યું અને ખાતાનું બેલેન્સ રિસ્ટોર થયું.');
        } else {
            $pdo->rollBack();
            set_flash('error', 'વાઉચર મળ્યું નથી.');
        }
    } catch (\Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', 'વાઉચર રદ કરવામાં ક્ષતિ: ' . $ex->getMessage());
    }
    header('Location: ' . BASE_URL . '/modules/finance/transactions.php');
    exit;
}

// Handle Inter-Account Fund Transfer (Same Currency & Cross-Currency FX Transfer - Rule 3)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'transfer_funds') {
    validate_csrf();

    $fromAccId = (int)($_POST['from_account_id'] ?? 0);
    $toAccId   = (int)($_POST['to_account_id'] ?? 0);
    $amount    = (float)($_POST['amount'] ?? 0);
    $txDate    = !empty($_POST['transfer_date']) ? $_POST['transfer_date'] : date('Y-m-d');
    $payMode   = $_POST['payment_mode'] ?? 'neft_rtgs';
    $refNo     = trim($_POST['reference_no'] ?? '');
    $notes     = trim($_POST['notes'] ?? '');

    if ($fromAccId <= 0 || $toAccId <= 0) {
        set_flash('error', 'કૃપા કરીને રકમ મોકલનાર (From) અને જમા લેનાર (To) બંને ખાતાઓ પસંદ કરો.');
    } elseif ($fromAccId === $toAccId) {
        set_flash('error', 'એકના એક ખાતામાં રકમ ટ્રાન્સફર કરી શકાશે નહીં. કૃપા કરીને બે અલગ અલગ ખાતા પસંદ કરો.');
    } elseif ($amount <= 0) {
        set_flash('error', 'કૃપા કરીને શૂન્યથી વધુ ટ્રાન્સફર રકમ દાખલ કરો.');
    } else {
        try {
            $pdo->beginTransaction();

            // Lock accounts in consistent order to prevent deadlock
            $firstId = min($fromAccId, $toAccId);
            $secondId = max($fromAccId, $toAccId);
            $stmtAcc = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ? FOR UPDATE");
            $stmtAcc->execute([$firstId]);
            $accA = $stmtAcc->fetch();
            $stmtAcc->execute([$secondId]);
            $accB = $stmtAcc->fetch();

            $fromAcc = ($fromAccId === (int)$accA['id']) ? $accA : $accB;
            $toAcc   = ($toAccId === (int)$accA['id']) ? $accA : $accB;

            if (!$fromAcc || !$toAcc) {
                throw new Exception("ખાતાની વિગત મળી નથી.");
            }

            $fromCurr = strtoupper($fromAcc['currency'] ?? 'INR');
            $toCurr   = strtoupper($toAcc['currency'] ?? 'INR');
            $fromCurBal = (float)$fromAcc['current_balance'];

            $rate = 1.0;
            $expense = max(0.0, (float)($_POST['bank_expense'] ?? 0));
            $debitAmt = 0.0;
            $creditAmt = 0.0;
            $fromNote = "";
            $toNote = "";

            if ($fromCurr === $toCurr) {
                // Same Currency (INR -> INR or USD -> USD)
                $debitAmt  = round($amount + $expense, 2);
                $creditAmt = round($amount, 2);

                $fromNote = "Internal Transfer to {$toAcc['account_name']}" . ($expense > 0 ? " (Inc. Exp: " . ($fromCurr === 'USD' ? '$' : '₹') . "{$expense})" : "") . ($notes ? " - $notes" : "");
                $toNote   = "Internal Transfer from {$fromAcc['account_name']}" . ($notes ? " - $notes" : "");
            } elseif ($fromCurr === 'INR' && $toCurr === 'USD') {
                // INR to USD Transfer
                $rate = (float)($_POST['exchange_rate'] ?? 0);
                if ($rate <= 0) {
                    throw new Exception("INR થી USD ક્રોસ-કરન્સી ટ્રાન્સફર માટે કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરવો ફરજિયાત છે.");
                }

                $creditAmt = round($amount / $rate, 2); // credited in USD
                $debitAmt  = round($amount + $expense, 2); // debited from INR

                $fromNote = "FX Transfer to {$toAcc['account_name']}: $ {$creditAmt} USD @ ₹{$rate}" . ($expense > 0 ? " + Exp ₹{$expense}" : "") . " (Total: ₹{$debitAmt})" . ($notes ? " - $notes" : "");
                $toNote   = "FX Transfer from {$fromAcc['account_name']}: ₹{$amount} INR @ ₹{$rate} = $ {$creditAmt} USD" . ($notes ? " - $notes" : "");
            } elseif ($fromCurr === 'USD' && $toCurr === 'INR') {
                // USD to INR Transfer
                $rate = (float)($_POST['exchange_rate'] ?? 0);
                if ($rate <= 0) {
                    throw new Exception("USD થી INR ક્રોસ-કરન્સી ટ્રાન્સફર માટે કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરવો ફરજિયાત છે.");
                }

                $creditAmt = round($amount * $rate, 2); // credited in INR
                $debitAmt  = round($amount + $expense, 2); // debited from USD

                $fromNote = "FX Transfer to {$toAcc['account_name']}: ₹{$creditAmt} INR @ ₹{$rate}" . ($expense > 0 ? " + Exp \${$expense}" : "") . " (Total: \${$debitAmt})" . ($notes ? " - $notes" : "");
                $toNote   = "FX Transfer from {$fromAcc['account_name']}: $ {$amount} USD @ ₹{$rate} = ₹{$creditAmt} INR" . ($notes ? " - $notes" : "");
            }

            // Insufficient balance check on source account
            if ($fromCurBal < $debitAmt) {
                $sign = ($fromCurr === 'USD') ? '$' : '₹';
                throw new Exception("ખાતામાં પૂરતી સિલક નથી! '{$fromAcc['account_name']}' માં હાલની સિલક {$sign}" . number_format($fromCurBal, 2) . " છે, જ્યારે કુલ કપાત રકમ {$sign}" . number_format($debitAmt, 2) . " થાય છે. સિલક કરતાં વધુ રકમ ટ્રાન્સફર થઈ શકે નહીં.");
            }

            // 1. Debit Source Account
            $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance - ? WHERE id = ?")
                ->execute([$debitAmt, $fromAccId]);

            // 2. Credit Destination Account
            $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance + ? WHERE id = ?")
                ->execute([$creditAmt, $toAccId]);

            // 3. Record Debit Transaction in account_transactions
            $stmtTx = $pdo->prepare("INSERT INTO account_transactions 
                (bank_account_id, type, amount, related_type, related_id, category, reference_no, payment_mode, transaction_date, notes, created_by)
                VALUES (?, 'debit', ?, 'transfer', ?, 'Internal Transfer', ?, ?, ?, ?, ?)");
            $stmtTx->execute([
                $fromAccId,
                $debitAmt,
                $toAccId,
                $refNo,
                $payMode,
                $txDate,
                $fromNote,
                (int)$user['id']
            ]);
            $debitTxId = (int)$pdo->lastInsertId();

            // 4. Record Credit Transaction in account_transactions
            $stmtTx->execute([
                $toAccId,
                $creditAmt,
                $fromAccId,
                $refNo,
                $payMode,
                $txDate,
                $toNote,
                (int)$user['id']
            ]);
            $creditTxId = (int)$pdo->lastInsertId();

            log_activity("Account Transfer", 'Finance', $debitTxId, "Fund transfer: {$fromAcc['account_name']} (-{$debitAmt} {$fromCurr}) -> {$toAcc['account_name']} (+{$creditAmt} {$toCurr})");

            $pdo->commit();

            $successMsg = ($fromCurr === $toCurr)
                ? "ખાતા ટ્રાન્સફર સફળ! '{$fromAcc['account_name']}' માંથી " . ($fromCurr === 'USD' ? '$' : '₹') . number_format($debitAmt, 2) . " ઉધાર થઈ '{$toAcc['account_name']}' માં " . ($toCurr === 'USD' ? '$' : '₹') . number_format($creditAmt, 2) . " જમા થયા છે."
                : "ક્રોસ-કરન્સી ટ્રાન્સફર સફળ! '{$fromAcc['account_name']}' માંથી " . ($fromCurr === 'USD' ? '$' : '₹') . number_format($debitAmt, 2) . " ઉધાર થઈ @ ₹{$rate} રેટ મુજબ '{$toAcc['account_name']}' માં " . ($toCurr === 'USD' ? '$' : '₹') . number_format($creditAmt, 2) . " જમા થયા છે.";

            set_flash('success', $successMsg);
            header('Location: ' . BASE_URL . '/modules/finance/transactions.php');
            exit;
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'ખાતા ટ્રાન્સફરમાં ક્ષતિ: ' . $ex->getMessage());
        }
    }
}

// Filters & Query Parameters
$fromDate    = trim($_GET['from_date'] ?? '');
$toDate      = trim($_GET['to_date'] ?? '');
$accFilter   = (int)($_GET['account_id'] ?? 0);
$typeFilter  = trim($_GET['type'] ?? '');
$search      = trim($_GET['search'] ?? '');

$sql = "SELECT t.*, a.account_name, a.account_type, a.currency, p.party_name, u.full_name as created_user
        FROM account_transactions t
        JOIN bank_accounts a ON t.bank_account_id = a.id
        LEFT JOIN parties p ON t.party_id = p.id
        LEFT JOIN users u ON t.created_by = u.id
        WHERE 1=1";
$params = [];

if (!empty($fromDate)) {
    $sql .= " AND t.transaction_date >= ?";
    $params[] = $fromDate;
}
if (!empty($toDate)) {
    $sql .= " AND t.transaction_date <= ?";
    $params[] = $toDate;
}
if ($accFilter > 0) {
    $sql .= " AND t.bank_account_id = ?";
    $params[] = $accFilter;
}
if (!empty($typeFilter) && in_array($typeFilter, ['credit', 'debit'])) {
    $sql .= " AND t.type = ?";
    $params[] = $typeFilter;
}
if (!empty($search)) {
    $sql .= " AND (t.reference_no LIKE ? OR t.notes LIKE ? OR t.category LIKE ? OR p.party_name LIKE ?)";
    $term = "%$search%";
    $params = array_merge($params, [$term, $term, $term, $term]);
}

$sql .= " ORDER BY t.transaction_date DESC, t.id DESC LIMIT 150";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

// Fetch Active Accounts for Dropdown
$accounts = $pdo->query("SELECT * FROM bank_accounts WHERE status = 'active' ORDER BY account_type DESC, account_name ASC")->fetchAll();
$parties = $pdo->query("SELECT id, party_name, party_type, city FROM parties ORDER BY party_name ASC")->fetchAll();

// Aggregation Stats
$companyBalance = get_total_company_balance();
$today = date('Y-m-d');
$monthStart = date('Y-m-01');

$todayInStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM account_transactions WHERE type = 'credit' AND transaction_date = ?");
$todayInStmt->execute([$today]);
$todayIn = (float)$todayInStmt->fetchColumn();

$todayOutStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM account_transactions WHERE type = 'debit' AND transaction_date = ?");
$todayOutStmt->execute([$today]);
$todayOut = (float)$todayOutStmt->fetchColumn();

$monthInStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM account_transactions WHERE type = 'credit' AND transaction_date >= ?");
$monthInStmt->execute([$monthStart]);
$monthIn = (float)$monthInStmt->fetchColumn();

$monthOutStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM account_transactions WHERE type = 'debit' AND transaction_date >= ?");
$monthOutStmt->execute([$monthStart]);
$monthOut = (float)$monthOutStmt->fetchColumn();

$pageTitle = 'આવક - જાવક રોજમેળ (Cash & Bank Book)';
require_once __DIR__ . '/../../includes/header.php';

$duePayableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_purchases WHERE party_payment_status != 'paid' AND status != 'merged') + (SELECT COUNT(*) FROM polish_purchases WHERE payment_status != 'paid')")->fetchColumn();
$dueReceivableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_sales WHERE payment_status != 'paid') + (SELECT COUNT(*) FROM polish_sales WHERE payment_status != 'paid')")->fetchColumn();
?>


<?= render_finance_tabs('transactions') ?>

<!-- Standardized Enterprise Page Header -->
<?= render_page_header(
    'આવક - જાવક રોજમેળ (Cash & Bank Book)',
    'રોકડ કેશ અને બેંક ખાતાઓની આવક, જાવક, ઓફિસ ખર્ચ, પાર્ટી ચુકવણી અને દૈનિક વાઉચર એન્ટ્રી',
    'book-bookmark',
    '
    <button class="btn btn-success px-3 shadow-sm fw-bold" data-bs-toggle="modal" data-bs-target="#newIncomeModal">
        ' . svg_icon('arrow-down-left', 'me-1') . 'નવી આવક (Cash In / Receipt)
    </button>
    <button class="btn btn-danger px-3 shadow-sm fw-bold" data-bs-toggle="modal" data-bs-target="#newExpenseModal">
        ' . svg_icon('arrow-up-right', 'me-1') . 'નવી જાવક (Cash Out / Expense)
    </button>
    <button class="btn btn-primary px-3 shadow-sm fw-bold" data-bs-toggle="modal" data-bs-target="#newTransferModal">
        ' . svg_icon('arrow-right-arrow-left', 'me-1') . 'ખાતા ટ્રાન્સફર (Transfer)
    </button>
    <a href="' . BASE_URL . '/modules/reports/export.php?type=transactions' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-success px-3 shadow-sm fw-semibold">
        ' . svg_icon('file-excel', 'me-1') . 'Excel માં Export
    </a>
    <button onclick="window.print()" class="btn btn-outline-dark px-3 shadow-sm">
        ' . svg_icon('print', 'me-1') . 'પ્રિન્ટ રોજમેળ
    </button>
    '
) ?>

<!-- 5 Donezo Master Financial Metric Cards -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-sm-6 col-xl">
        <?= render_stat_card('આજની આવક (Today Inflow)', format_inr($todayIn), 'આવક', date('d-M-Y'), 'white', null, 'pill-mint', 'arrow-down-left') ?>
    </div>
    <div class="col-12 col-sm-6 col-xl">
        <?= render_stat_card('આજની જાવક (Today Outflow)', format_inr($todayOut), 'જાવક', 'આજનો કુલ ખર્ચ', 'white', null, 'pill-coral', 'arrow-up-right') ?>
    </div>
    <div class="col-12 col-sm-6 col-xl">
        <?= render_stat_card('મહિનાની આવક (Month Inflow)', format_inr($monthIn), date('M Y'), 'જમા થયેલ રકમ', 'white', null, 'pill-mint', 'calendar-check') ?>
    </div>
    <div class="col-12 col-sm-6 col-xl">
        <?= render_stat_card('મહિનાની જાવક (Month Outflow)', format_inr($monthOut), date('M Y'), 'કુલ ચૂકવેલ રકમ', 'white', null, 'pill-coral', 'calendar-xmark') ?>
    </div>
    <div class="col-12 col-sm-6 col-xl">
        <?= render_stat_card('કંપની કુલ બેલેન્સ (Net Liquidity)', format_inr($companyBalance), count($accounts) . ' ખાતા', 'સુરત & મુંબઈ', 'hero', BASE_URL . '/modules/finance/accounts.php', '', 'building-columns') ?>
    </div>
</div>

<!-- Filters Bar -->
<div class="card-erp p-2 px-3 mb-3">
    <form method="GET" action="<?= BASE_URL ?>/modules/finance/transactions.php" class="row g-2 align-items-center">
        <div class="col-12 col-md-3">
            <input type="text" name="search" class="form-control" placeholder="સંદર્ભ નં, વિગત, પાર્ટી શોધો..." value="<?= e($search) ?>">
        </div>
        <div class="col-6 col-md-2">
            <select name="type" class="form-select">
                <option value="">બધા પ્રકાર (All)</option>
                <option value="credit" <?= $typeFilter === 'credit' ? 'selected' : '' ?>>આવક (Credit / In)</option>
                <option value="debit" <?= $typeFilter === 'debit' ? 'selected' : '' ?>>જાવક (Debit / Out)</option>
            </select>
        </div>
        <div class="col-6 col-md-3">
            <select name="account_id" class="form-select">
                <option value="0">બધા ખાતા (All Accounts)</option>
                <?php foreach ($accounts as $acc): ?>
                    <option value="<?= $acc['id'] ?>" <?= $accFilter === (int)$acc['id'] ? 'selected' : '' ?>>
                        <?= e($acc['account_name']) ?> (<?= strtoupper($acc['account_type']) ?> - <?= format_inr($acc['current_balance']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <input type="date" name="from_date" class="form-control font-mono" value="<?= e($fromDate) ?>" title="તારીખથી">
        </div>
        <div class="col-6 col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary rounded-pill flex-grow-1"><?= svg_icon('filter', 'me-1') ?>ફિલ્ટર</button>
            <?php if (!empty($search) || !empty($typeFilter) || $accFilter > 0 || !empty($fromDate)): ?>
                <a href="<?= BASE_URL ?>/modules/finance/transactions.php" class="btn btn-outline-secondary rounded-pill">રીસેટ</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<!-- Transactions Master Ledger Table -->
<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>વાઉચર નં / તારીખ</th>
                        <th>ખાતું (Account)</th>
                        <th>પ્રકાર</th>
                        <th>કેટેગરી</th>
                        <th>પાર્ટી / વ્યક્તિ</th>
                        <th>રકમ (Amt)</th>
                        <th>મોડ & રેફરન્સ</th>
                        <th>શેરો / વિગત (Notes)</th>
                        <th class="text-end table-actions">એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr><td colspan="9" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-primary"><?= svg_icon('receipt', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ આવક-જાવક એન્ટ્રી મળી નથી.</div><small class="text-muted">નવો વ્યવહાર નોંધવા ઉપર 'નવી આવક' અથવા 'નવી જાવક' બટન દબાવો.</small></div></td></tr>
                    <?php else: ?>
                        <?php foreach ($transactions as $tx): ?>
                            <tr>
                                <td>
                                    <div class="fw-bold font-mono text-dark">#V-<?= str_pad((string)$tx['id'], 5, '0', STR_PAD_LEFT) ?></div>
                                    <small class="text-muted"><?= svg_icon('calendar', 'me-1') ?><?= format_date($tx['transaction_date']) ?></small>
                                </td>
                                <td>
                                    <strong><?= e($tx['account_name']) ?></strong>
                                    <span class="badge <?= $tx['account_type'] === 'cash' ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary' ?> border ms-1" style="font-size: 0.80rem;">
                                        <?= strtoupper($tx['account_type']) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($tx['type'] === 'credit'): ?>
                                        <span class="badge bg-success text-white px-2 py-1">
                                            <?= svg_icon('arrow-down-left', 'me-1') ?>આવક
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-danger text-white px-2 py-1">
                                            <?= svg_icon('arrow-up-right', 'me-1') ?>જાવક
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border fw-bold"><?= e($tx['category'] ?? 'General') ?></span>
                                </td>
                                <td>
                                    <?php if (!empty($tx['party_name']) && !empty($tx['party_id'])): ?>
                                        <a href="<?= BASE_URL ?>/modules/parties/view.php?id=<?= $tx['party_id'] ?>&tab=finance" class="fw-semibold text-primary text-decoration-none" title="પાર્ટીનું Finance લેજર જુઓ">
                                            <?= e($tx['party_name']) ?>
                                        </a>
                                    <?php elseif (!empty($tx['party_name'])): ?>
                                        <span class="fw-semibold"><?= e($tx['party_name']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $txCurr = strtoupper($tx['currency'] ?? 'INR'); ?>
                                    <strong class="font-mono <?= $tx['type'] === 'credit' ? 'text-success' : 'text-danger' ?>">
                                        <?= $tx['type'] === 'credit' ? '+' : '-' ?> <?= ($txCurr === 'USD' ? '$ ' . number_format((float)$tx['amount'], 2) : format_inr($tx['amount'])) ?>
                                    </strong>
                                    <?php if ($txCurr === 'USD'): ?>
                                        <span class="badge bg-success-subtle text-success border ms-1 font-mono" style="font-size: 0.70rem;">USD</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="text-uppercase small fw-bold"><?= e($tx['payment_mode']) ?></div>
                                    <?php if (!empty($tx['reference_no'])): ?>
                                        <small class="text-muted font-mono"><?= e($tx['reference_no']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <small class="text-muted text-truncate d-inline-block" style="max-width: 140px;"><?= e($tx['notes'] ?? '-') ?></small>
                                    <div class="small text-muted" style="font-size: 0.80rem;">બાય: <?= e($tx['created_user'] ?? 'Admin') ?></div>
                                </td>
                                <td class="text-end table-actions">
                                    <form action="<?= BASE_URL ?>/modules/finance/transactions.php" method="POST" class="d-inline" onsubmit="return erpConfirmForm(event, 'આ વાઉચર Delete કરવું છે? બેલેન્સ Reverse થશે.', {danger:true})">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_transaction">
                                        <input type="hidden" name="transaction_id" value="<?= $tx['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger px-2 py-1" title="વાઉચર રદ કરો">
                                            <?= svg_icon('trash') ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal 1: નવી આવક એન્ટ્રી (Income / Receipt / Cash In) -->
<div class="modal fade" id="newIncomeModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="<?= BASE_URL ?>/modules/finance/transactions.php" method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_transaction">
                <input type="hidden" name="type" value="credit">

                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fw-bold">
                        <?= svg_icon('arrow-down-left', 'me-2') ?>નવી આવક એન્ટ્રી (Income / Cash In / જમા)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">ખાતું પસંદ કરો (Account) *</label>
                        <select name="bank_account_id" class="form-select form-select-lg fw-bold" required>
                            <?php foreach ($accounts as $acc): ?>
                                <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                <option value="<?= $acc['id'] ?>">
                                    <?= e($acc['account_name']) ?> (<?= strtoupper($acc['account_type']) ?> • <?= $accCurr ?> - હાજર: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold text-muted">આવક રકમ (Amt INR) *</label>
                            <input type="number" step="0.01" name="amount" class="form-control form-control-lg font-mono fw-bold text-success" placeholder="0.00" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-muted">તારીખ (Date) *</label>
                            <input type="date" name="transaction_date" class="form-control form-control-lg font-mono" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">આવક કેટેગરી (Income Category) *</label>
                        <select name="category" class="form-select" required>
                            <option value="હીરા વેચાણ રકમ જમા" selected>હીરા વેચાણ રકમ જમા (Diamond Sale Payment)</option>
                            <option value="પાર્ટી એડવાન્સ જમા">પાર્ટી એડવાન્સ જમા (Party Advance)</option>
                            <option value="દલાલી આવક">દલાલી આવક (Brokerage Income)</option>
                            <option value="બેંકમાંથી રોકડ ઉપાડ">બેંકમાંથી રોકડ ઉપાડ (Cash Withdrawal for Office)</option>
                            <option value="અન્ય આવક / વ્યાજ">અન્ય આવક / વ્યાજ (Interest / Other Income)</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">સંબંધિત પાર્ટી / ગ્રાહક (જો હોય તો)</label>
                        <select name="party_id" class="form-select">
                            <option value="">-- કોઈ પાર્ટી નહીં / સામાન્ય --</option>
                            <?php foreach ($parties as $p): ?>
                                <option value="<?= $p['id'] ?>"><?= e($p['party_name']) ?> (<?= e($p['city']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">પેમેન્ટ મોડ (Payment Mode)</label>
                            <select name="payment_mode" class="form-select">
                                <option value="cash" selected>Cash (રોકડ)</option>
                                <option value="cheque">Cheque (ચેક)</option>
                                <option value="neft_rtgs">NEFT / RTGS</option>
                                <option value="upi">UPI / GPay</option>
                                <option value="other">Other / Angadia</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">રેફરન્સ / ચેક નં</label>
                            <input type="text" name="reference_no" class="form-control font-mono" placeholder="Chq No / UPI Ref">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold text-muted">વિગત / લખાણ (Narration / શેરો)</label>
                        <textarea name="notes" rows="2" class="form-control" placeholder="દા.ત. સુરત પાર્ટી પાસેથી બિલ નં. ૧૨ પેટે રોકડા મળ્યા"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" class="btn btn-success fw-bold px-4">
                        <?= svg_icon('check', 'me-1') ?>આવક જમા કરો (Save Income)
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal 2: નવી જાવક એન્ટ્રી (Expense / Payment / Cash Out) -->
<div class="modal fade" id="newExpenseModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="<?= BASE_URL ?>/modules/finance/transactions.php" method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_transaction">
                <input type="hidden" name="type" value="debit">

                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title fw-bold">
                        <?= svg_icon('arrow-up-right', 'me-2') ?>નવી જાવક એન્ટ્રી (Expense / Cash Out / ઉધાર)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">કયા ખાતામાંથી રકમ ગઈ? (Account) *</label>
                        <select name="bank_account_id" id="debitAccSelect" class="form-select form-select-lg fw-bold" required>
                            <?php foreach ($accounts as $acc): ?>
                                <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                <option value="<?= $acc['id'] ?>" data-balance="<?= (float)$acc['current_balance'] ?>" data-name="<?= e($acc['account_name']) ?>" data-currency="<?= $accCurr ?>">
                                    <?= e($acc['account_name']) ?> (<?= strtoupper($acc['account_type']) ?> • <?= $accCurr ?> - હાજર: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold text-muted">જાવક રકમ (Amt INR) *</label>
                            <input type="number" step="0.01" name="amount" id="debitAmountInput" class="form-control form-control-lg font-mono fw-bold text-danger" placeholder="0.00" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-muted">તારીખ (Date) *</label>
                            <input type="date" name="transaction_date" class="form-control form-control-lg font-mono" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>
                    <div id="debitBalanceWarning" class="alert alert-danger py-2 px-3 small d-none mb-3">
                        <?= svg_icon('exclamation-triangle', 'me-1') ?>
                        <span id="debitWarningText">ખાતામાં પૂરતી સિલક નથી!</span>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">જાવક કેટેગરી (Expense Category) *</label>
                        <select name="category" class="form-select" required>
                            <option value="પાર્ટી ખરીદી પેમેન્ટ" selected>પાર્ટી ખરીદી પેમેન્ટ (Rough/Polish Purchase Payment)</option>
                            <option value="દલાલી ચુકવણી">દલાલી ચુકવણી (Brokerage Payment)</option>
                            <option value="કારખાનું મજૂરી / ઘસાઈ Labour">કારખાનું મજૂરી / ઘસાઈ Labour (Factory Outsource)</option>
                            <option value="સ્ટાફ પગાર / ઉપાડ">સ્ટાફ પગાર / ઉપાડ (Staff Salary / Advance)</option>
                            <option value="ઓફિસ ચા-પાણી / નાસ્તો / Canteen">ઓફિસ ચા-પાણી / નાસ્તો / Canteen</option>
                            <option value="ઓફિસ ખર્ચ / સ્ટેશનરી">ઓફિસ ખર્ચ / સ્ટેશનરી (Office Expense)</option>
                            <option value="ઓફિસ / કારખાનું ભાડું">ઓફિસ / કારખાનું ભાડું (Rent)</option>
                            <option value="વીજળી લાઈટ બિલ">વીજળી લાઈટ બિલ (Electricity)</option>
                            <option value="ટ્રાવેલિંગ / આંગડિયા / કુરિયર">ટ્રાવેલિંગ / આંગડિયા / કુરિયર (Travel / Courier)</option>
                            <option value="બેંકમાં રોકડ જમા">બેંકમાં રોકડ જમા (Cash Deposit to Bank)</option>
                            <option value="પરચૂરણ જાવક">અન્ય પરચૂરણ જાવક (Miscellaneous)</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">કોને રકમ ચૂકવી? (પાર્ટી / વેન્ડર)</label>
                        <select name="party_id" class="form-select">
                            <option value="">-- સામાન્ય ઓફિસ ખર્ચ / કોઈ પાર્ટી નહીં --</option>
                            <?php foreach ($parties as $p): ?>
                                <option value="<?= $p['id'] ?>"><?= e($p['party_name']) ?> (<?= e($p['city']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">પેમેન્ટ મોડ (Payment Mode)</label>
                            <select name="payment_mode" class="form-select">
                                <option value="cash" selected>Cash (રોકડ)</option>
                                <option value="cheque">Cheque (ચેક)</option>
                                <option value="neft_rtgs">NEFT / RTGS</option>
                                <option value="upi">UPI / GPay</option>
                                <option value="other">Other / Angadia</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">રેફરન્સ / ચેક નં</label>
                            <input type="text" name="reference_no" class="form-control font-mono" placeholder="Chq No / Voucher Ref">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold text-muted">વિગત / શેરો (Narration / Notes)</label>
                        <textarea name="notes" rows="2" class="form-control" placeholder="દા.ત. રફ ખરીદી પેટે ૨ લાખ આપ્યા અથવા ઓફિસ લાઈટ બિલ ભર્યું"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" id="btnSubmitDebit" class="btn btn-danger fw-bold px-4">
                        <?= svg_icon('check', 'me-1') ?>જાવક ઉધાર કરો (Save Expense)
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal 3: ખાતા ટ્રાન્સફર વાઉચર (Inter-Account Fund Transfer / Remittance - Rule 3) -->
<div class="modal fade" id="newTransferModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form action="<?= BASE_URL ?>/modules/finance/transactions.php" method="POST" id="formTransferFunds" onsubmit="return validateFundTransfer(this);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="transfer_funds">

                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title fw-bold">
                        <?= svg_icon('arrow-right-arrow-left', 'me-2') ?>ખાતા ટ્રાન્સફર વાઉચર (Inter-Account Transfer)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-danger">
                                <?= svg_icon('arrow-up-right', 'text-danger me-1') ?>કયા ખાતામાંથી રકમ મોકલવી? (From Account - Debit) *
                            </label>
                            <select name="from_account_id" id="trFromAcc" class="form-select form-select-lg fw-bold border-danger" required onchange="onTransferAccountChange()">
                                <option value="">-- મોકલનાર ખાતું પસંદ કરો --</option>
                                <?php foreach ($accounts as $acc): ?>
                                    <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                    <option value="<?= $acc['id'] ?>" data-currency="<?= $accCurr ?>" data-balance="<?= (float)$acc['current_balance'] ?>" data-name="<?= e($acc['account_name']) ?>">
                                        <?= e($acc['account_name']) ?> (<?= $accCurr ?> - Bal: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-success">
                                <?= svg_icon('arrow-down-left', 'text-success me-1') ?>કયા ખાતામાં રકમ જમા કરવી? (To Account - Credit) *
                            </label>
                            <select name="to_account_id" id="trToAcc" class="form-select form-select-lg fw-bold border-success" required onchange="onTransferAccountChange()">
                                <option value="">-- જમા લેનાર ખાતું પસંદ કરો --</option>
                                <?php foreach ($accounts as $acc): ?>
                                    <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                    <option value="<?= $acc['id'] ?>" data-currency="<?= $accCurr ?>" data-balance="<?= (float)$acc['current_balance'] ?>" data-name="<?= e($acc['account_name']) ?>">
                                        <?= e($acc['account_name']) ?> (<?= $accCurr ?> - Bal: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold text-muted" id="trAmountLabel">
                                ટ્રાન્સફર રકમ (Transfer Amount) *
                            </label>
                            <input type="number" step="0.01" name="amount" id="trAmount" class="form-control form-control-lg font-mono fw-bold text-primary" placeholder="0.00" required oninput="recalcTransferFX()">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-muted">ટ્રાન્સફર તારીખ (Date) *</label>
                            <input type="date" name="transfer_date" class="form-control form-control-lg font-mono" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>

                    <!-- Dynamic Cross-Currency Section (Rule 3) -->
                    <div class="cross-currency-box border border-primary-subtle rounded-3 p-3 mb-3 bg-light" id="trFxBox" style="display: none;">
                        <div class="d-flex align-items-center gap-1.5 mb-2 text-primary fw-bold small">
                            <?= svg_icon('arrow-right-arrow-left') ?>
                            <span id="trFxTitle">ક્રોસ કરન્સી ટ્રાન્સફર (FX Remittance Details)</span>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-bold text-muted mb-1">કન્વર્ઝન રેટ (₹/$) *</label>
                                <input type="number" step="0.0001" name="exchange_rate" id="trRate" class="form-control font-mono" value="86.50" placeholder="86.50" oninput="recalcTransferFX()">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-bold text-muted mb-1" id="trExpLabel">બેંક ચાર્જ / ખર્ચ (Expense)</label>
                                <input type="number" step="0.01" name="bank_expense" id="trExpense" class="form-control font-mono" value="0.00" placeholder="0.00" oninput="recalcTransferFX()">
                            </div>
                        </div>
                    </div>

                    <!-- Live Calculation Summary Card -->
                    <div class="card bg-light border p-3 mb-3" id="trSummaryCard" style="display: none;">
                        <div class="font-mono small" id="trSummaryContent">
                            <!-- Filled dynamically by JS -->
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">ટ્રાન્સફર મોડ (Payment Mode)</label>
                            <select name="payment_mode" class="form-select">
                                <option value="neft_rtgs" selected>NEFT / RTGS / Net Banking</option>
                                <option value="cheque">Cheque (ચેક)</option>
                                <option value="upi">UPI / Online Transfer</option>
                                <option value="cash">Internal Cash</option>
                                <option value="other">Other / Wire / TT</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted">રેફરન્સ / UTR / ચેક નં</label>
                            <input type="text" name="reference_no" class="form-control font-mono" placeholder="UTR No / Ref No">
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold text-muted">વિગત / શેરો (Notes)</label>
                        <textarea name="notes" rows="2" class="form-control" placeholder="ટ્રાન્સફર અંગેની નોંધ..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" id="btnSubmitTransfer" class="btn btn-primary fw-bold px-4">
                        <?= svg_icon('arrow-right-arrow-left', 'me-1') ?>ટ્રાન્સફર પૂર્ણ કરો (Execute Transfer)
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function onTransferAccountChange() {
    const fromSelect = document.getElementById('trFromAcc');
    const toSelect = document.getElementById('trToAcc');
    const fxBox = document.getElementById('trFxBox');
    const amountLabel = document.getElementById('trAmountLabel');
    const expLabel = document.getElementById('trExpLabel');
    const fxTitle = document.getElementById('trFxTitle');

    if (!fromSelect || !toSelect) return;

    const fromOpt = fromSelect.selectedOptions[0];
    const toOpt = toSelect.selectedOptions[0];

    const fromCurr = (fromOpt?.getAttribute('data-currency') || 'INR').toUpperCase();
    const toCurr = (toOpt?.getAttribute('data-currency') || 'INR').toUpperCase();

    if (amountLabel) {
        amountLabel.innerText = 'ટ્રાન્સફર રકમ (' + (fromCurr === 'USD' ? 'USD $' : 'INR ₹') + ') *';
    }

    if (fromOpt && toOpt && fromOpt.value && toOpt.value && fromCurr !== toCurr) {
        if (fxBox) fxBox.style.display = 'block';
        if (fxTitle) fxTitle.innerText = '🔄 ' + fromCurr + ' થી ' + toCurr + ' ક્રોસ-કરન્સી કન્વર્ઝન વિગત (Cross-Currency FX)';
        if (expLabel) expLabel.innerText = 'બેંક ચાર્જ / ખર્ચ (' + (fromCurr === 'USD' ? 'USD $' : 'INR ₹') + ')';
    } else {
        if (fxBox) fxBox.style.display = 'none';
    }

    recalcTransferFX();
}

function recalcTransferFX() {
    const fromSelect = document.getElementById('trFromAcc');
    const toSelect = document.getElementById('trToAcc');
    const amtInput = document.getElementById('trAmount');
    const rateInput = document.getElementById('trRate');
    const expInput = document.getElementById('trExpense');
    const summaryCard = document.getElementById('trSummaryCard');
    const summaryContent = document.getElementById('trSummaryContent');
    const submitBtn = document.getElementById('btnSubmitTransfer');

    if (!fromSelect || !toSelect || !amtInput || !summaryCard || !summaryContent) return;

    const fromOpt = fromSelect.selectedOptions[0];
    const toOpt = toSelect.selectedOptions[0];

    if (!fromOpt || !toOpt || !fromOpt.value || !toOpt.value) {
        summaryCard.style.display = 'none';
        return;
    }

    if (fromOpt.value === toOpt.value) {
        summaryCard.style.display = 'block';
        summaryContent.innerHTML = '<div class="alert alert-danger p-2 mb-0 fw-bold">⚠️ બંને ખાતા એક જ સમાન છે! બે અલગ અલગ ખાતા પસંદ કરો.</div>';
        if (submitBtn) submitBtn.disabled = true;
        return;
    }

    const fromCurr = (fromOpt.getAttribute('data-currency') || 'INR').toUpperCase();
    const toCurr = (toOpt.getAttribute('data-currency') || 'INR').toUpperCase();
    const fromBal = parseFloat(fromOpt.getAttribute('data-balance') || '0');
    const fromName = fromOpt.getAttribute('data-name') || fromOpt.text;
    const toName = toOpt.getAttribute('data-name') || toOpt.text;

    const amount = parseFloat(amtInput.value || '0');
    const rate = parseFloat(rateInput?.value || '1');
    const expense = parseFloat(expInput?.value || '0');

    if (amount <= 0) {
        summaryCard.style.display = 'none';
        return;
    }

    summaryCard.style.display = 'block';

    let totalDebit = 0;
    let totalCredit = 0;
    let html = '';

    if (fromCurr === toCurr) {
        // Same Currency
        totalDebit = amount + expense;
        totalCredit = amount;
        const sign = fromCurr === 'USD' ? '$' : '₹';
        const isLow = totalDebit > fromBal;

        html = '<div class="d-flex justify-content-between mb-1"><span>' + fromName + ' માંથી ઉધાર (Debit):</span> <strong class="text-danger">' + sign + ' ' + (fromCurr === 'USD' ? totalDebit.toFixed(2) : totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2})) + '</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>' + toName + ' માં જમા (Credit):</span> <strong class="text-success">' + sign + ' ' + (toCurr === 'USD' ? totalCredit.toFixed(2) : totalCredit.toLocaleString('en-IN', {minimumFractionDigits: 2})) + '</strong></div>' +
               (expense > 0 ? '<div class="d-flex justify-content-between mb-1 small text-muted"><span>સમાવિષ્ટ બેંક ચાર્જ:</span> <span>' + sign + ' ' + expense.toFixed(2) + '</span></div>' : '') +
               '<div class="small text-muted mt-1">' + fromName + ' હાજર સિલક: ' + sign + ' ' + (fromCurr === 'USD' ? fromBal.toFixed(2) : fromBal.toLocaleString('en-IN', {minimumFractionDigits: 2})) + '</div>';

        if (isLow) {
            html += '<div class="alert alert-danger p-1.5 mb-0 mt-2 small fw-bold">⚠️ ખાતામાં પૂરતી સિલક નથી! ' + sign + ' ' + totalDebit.toFixed(2) + ' ટ્રાન્સફર કરી શકાય તેમ નથી.</div>';
            if (submitBtn) submitBtn.disabled = true;
        } else {
            if (submitBtn) submitBtn.disabled = false;
        }
    } else if (fromCurr === 'INR' && toCurr === 'USD') {
        // INR to USD
        totalDebit = amount + expense;
        totalCredit = rate > 0 ? (amount / rate) : 0;
        const isLow = totalDebit > fromBal;

        html = '<div class="d-flex justify-content-between mb-1"><span>ટ્રાન્સફર રકમ (INR):</span> <strong>₹ ' + amount.toLocaleString('en-IN', {minimumFractionDigits: 2}) + '</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ઝન રેટ:</span> <strong>₹ ' + rate.toFixed(2) + ' / $</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>+ બેંક ચાર્જ (INR):</span> <strong>₹ ' + expense.toFixed(2) + '</strong></div>' +
               '<hr class="my-1.5">' +
               '<div class="d-flex justify-content-between mb-1"><span>' + fromName + ' માંથી કુલ ઉધાર:</span> <strong class="' + (isLow ? 'text-danger' : 'text-primary') + ' fs-6">₹ ' + totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' INR</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>' + toName + ' માં કુલ જમા:</span> <strong class="text-success fs-6">$ ' + totalCredit.toFixed(2) + ' USD</strong></div>' +
               '<div class="small text-muted mt-1">' + fromName + ' હાજર સિલક: ₹ ' + fromBal.toLocaleString('en-IN', {minimumFractionDigits: 2}) + '</div>';

        if (isLow) {
            html += '<div class="alert alert-danger p-1.5 mb-0 mt-2 small fw-bold">⚠️ ખાતામાં પૂરતી સિલક નથી! ₹ ' + totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' ટ્રાન્સફર કરી શકાય તેમ નથી.</div>';
            if (submitBtn) submitBtn.disabled = true;
        } else {
            if (submitBtn) submitBtn.disabled = false;
        }
    } else if (fromCurr === 'USD' && toCurr === 'INR') {
        // USD to INR
        totalDebit = amount + expense;
        totalCredit = amount * rate;
        const isLow = totalDebit > fromBal;

        html = '<div class="d-flex justify-content-between mb-1"><span>ટ્રાન્સફર રકમ (USD):</span> <strong>$ ' + amount.toFixed(2) + '</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ઝન રેટ:</span> <strong>₹ ' + rate.toFixed(2) + ' / $</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>+ બેંક ચાર્જ (USD):</span> <strong>$ ' + expense.toFixed(2) + '</strong></div>' +
               '<hr class="my-1.5">' +
               '<div class="d-flex justify-content-between mb-1"><span>' + fromName + ' માંથી કુલ ઉધાર:</span> <strong class="' + (isLow ? 'text-danger' : 'text-primary') + ' fs-6">$ ' + totalDebit.toFixed(2) + ' USD</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>' + toName + ' માં કુલ જમા:</span> <strong class="text-success fs-6">₹ ' + totalCredit.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' INR</strong></div>' +
               '<div class="small text-muted mt-1">' + fromName + ' હાજર સિલક: $ ' + fromBal.toFixed(2) + '</div>';

        if (isLow) {
            html += '<div class="alert alert-danger p-1.5 mb-0 mt-2 small fw-bold">⚠️ ખાતામાં પૂરતી સિલક નથી! $ ' + totalDebit.toFixed(2) + ' ટ્રાન્સફર કરી શકાય તેમ નથી.</div>';
            if (submitBtn) submitBtn.disabled = true;
        } else {
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    summaryContent.innerHTML = html;
}

function validateFundTransfer(form) {
    const fromSelect = document.getElementById('trFromAcc');
    const toSelect = document.getElementById('trToAcc');
    const amtInput = document.getElementById('trAmount');

    if (!fromSelect || !toSelect || !amtInput) return true;

    if (!fromSelect.value || !toSelect.value) {
        alert('કૃપા કરીને રકમ મોકલનાર અને જમા લેનાર બંને ખાતાઓ પસંદ કરો.');
        return false;
    }

    if (fromSelect.value === toSelect.value) {
        alert('એકના એક ખાતામાં રકમ ટ્રાન્સફર કરી શકાશે નહીં. કૃપા કરીને બે અલગ અલગ ખાતા પસંદ કરો.');
        return false;
    }

    const fromOpt = fromSelect.selectedOptions[0];
    const fromCurr = (fromOpt.getAttribute('data-currency') || 'INR').toUpperCase();
    const toOpt = toSelect.selectedOptions[0];
    const toCurr = (toOpt.getAttribute('data-currency') || 'INR').toUpperCase();
    const fromBal = parseFloat(fromOpt.getAttribute('data-balance') || '0');
    const fromName = fromOpt.getAttribute('data-name') || fromOpt.text;

    const amt = parseFloat(amtInput.value || '0');
    if (amt <= 0) {
        alert('કૃપા કરીને શૂન્યથી વધુ રકમ દાખલ કરો.');
        amtInput.focus();
        return false;
    }

    const expense = parseFloat(document.getElementById('trExpense')?.value || '0');
    let totalDebit = amt + expense;

    if (fromCurr !== toCurr) {
        const rate = parseFloat(document.getElementById('trRate')?.value || '0');
        if (rate <= 0) {
            alert('કૃપા કરીને માન્ય કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરો.');
            document.getElementById('trRate')?.focus();
            return false;
        }
    }

    if (totalDebit > fromBal) {
        const sign = fromCurr === 'USD' ? '$' : '₹';
        alert('ખાતામાં પૂરતી સિલક નથી!\n\n' + fromName + ' માં હાલની સિલક ' + sign + ' ' + (fromCurr === 'USD' ? fromBal.toFixed(2) : fromBal.toLocaleString('en-IN', {minimumFractionDigits: 2})) + ' છે, જ્યારે કુલ ઉધાર ' + sign + ' ' + (fromCurr === 'USD' ? totalDebit.toFixed(2) : totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2})) + ' થાય છે.\n\nસિલક કરતાં વધુ રકમ ટ્રાન્સફર થઈ શકશે નહીં.');
        amtInput.focus();
        return false;
    }

    return true;
}

document.addEventListener('DOMContentLoaded', function() {
    const accSelect = document.getElementById('debitAccSelect');
    const amtInput = document.getElementById('debitAmountInput');
    const warnDiv = document.getElementById('debitBalanceWarning');
    const warnText = document.getElementById('debitWarningText');
    const submitBtn = document.getElementById('btnSubmitDebit');

    function checkDebitBalance() {
        if (!accSelect || !amtInput) return;
        const selectedOpt = accSelect.options[accSelect.selectedIndex];
        if (!selectedOpt) return;

        const maxBalance = parseFloat(selectedOpt.getAttribute('data-balance') || '0');
        const accName = selectedOpt.getAttribute('data-name') || selectedOpt.text;
        const enterAmount = parseFloat(amtInput.value || '0');

        if (enterAmount > 0 && enterAmount > maxBalance) {
            warnDiv.classList.remove('d-none');
            warnText.innerText = 'પસંદ કરેલ ખાતા (' + accName + ') માં માત્ર ₹' + maxBalance.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' ઉપલબ્ધ છે. ₹' + enterAmount.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' ની ચુકવણી થઈ શકશે નહીં!';
            if (submitBtn) submitBtn.disabled = true;
        } else {
            warnDiv.classList.add('d-none');
            if (submitBtn) submitBtn.disabled = false;
        }
    }

    if (accSelect) accSelect.addEventListener('change', checkDebitBalance);
    if (amtInput) amtInput.addEventListener('input', checkDebitBalance);
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
