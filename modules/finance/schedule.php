<?php
/**
 * Integrated Payment Schedule (સેક્શન ૬.૮ ચુકવણી Schedule)
 * Diamond ERP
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

// Handle quick payment settlement (Payables & Receivables)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'settle_payment') {
    validate_csrf();

    $billType = $_POST['bill_type'] ?? '';
    $billId = (int)($_POST['bill_id'] ?? 0);
    $paidDate = $_POST['chukvya_date'] ?? date('Y-m-d');
    $bankAccId = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;

    try {
        $pdo->beginTransaction();

        if ($billType === 'rough_purchase') {
            $st = $pdo->prepare("SELECT net_payment, paid_amount, purchase_no, party_id, payment_currency, dollar_per_carat, dollar_rate, weight FROM rough_purchases WHERE id = ?");
            $st->execute([$billId]);
            $b = $st->fetch();

            if ($b) {
                $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                if ($billCurr !== 'USD') $billCurr = 'INR';
                $rate = (float)($b['dollar_rate'] ?? 0);

                if ($billCurr === 'USD') {
                    $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
                    if ($usdTotal <= 0 && (float)$b['net_payment'] > 0 && $rate > 0) {
                        $usdTotal = round((float)$b['net_payment'] / $rate, 2);
                    }
                    $usdPaid = ($rate > 0) ? round((float)$b['paid_amount'] / $rate, 2) : 0.00;
                    $balance = max(0.0, round($usdTotal - $usdPaid, 2));
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                } else {
                    $balance = max(0, (float)$b['net_payment'] - (float)$b['paid_amount']);
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                }

                $debitAmount = $settleAmt;
                $nativePaid = $settleAmt;
                $txnNote = "Rough purchase payment settlement for {$b['purchase_no']}";

                if ($bankAccId) {
                    $accSt = $pdo->prepare("SELECT currency, account_name, current_balance FROM bank_accounts WHERE id = ?");
                    $accSt->execute([$bankAccId]);
                    $accRow = $accSt->fetch();
                    $accCurr = strtoupper($accRow['currency'] ?? 'INR');

                    if ($accCurr !== $billCurr) {
                        // Cross-currency payment (Rule 2)
                        $exchangeRate = (float)($_POST['exchange_rate'] ?? 0);
                        $bankExpense = max(0.0, (float)($_POST['bank_expense'] ?? 0));
                        if ($exchangeRate <= 0) {
                            throw new Exception("ક્રોસ-કરન્સી ચુકવણી માટે કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરવો ફરજિયાત છે.");
                        }

                        if ($billCurr === 'USD' && $accCurr === 'INR') {
                            $converted = round($settleAmt * $exchangeRate, 2);
                            $debitAmount = round($converted + $bankExpense, 2);
                            $nativePaid = ($rate > 0) ? round($settleAmt * $rate, 2) : $converted;
                            $txnNote = "Cross-currency payment for {$b['purchase_no']}: Settled $ {$settleAmt} USD @ Rate ₹{$exchangeRate}" . ($bankExpense > 0 ? " + Exp ₹{$bankExpense}" : "") . " (Total Debited: ₹{$debitAmount})";
                        } elseif ($billCurr === 'INR' && $accCurr === 'USD') {
                            $converted = round($settleAmt / $exchangeRate, 2);
                            $debitAmount = round($converted + $bankExpense, 2);
                            $nativePaid = $settleAmt;
                            $txnNote = "Cross-currency payment for {$b['purchase_no']}: Settled ₹{$settleAmt} INR @ Rate ₹{$exchangeRate}" . ($bankExpense > 0 ? " + Exp \${$bankExpense}" : "") . " (Total Debited: \${$debitAmount})";
                        }
                    } else {
                        // Same currency
                        if ($billCurr === 'USD') {
                            $nativePaid = ($rate > 0) ? round($settleAmt * $rate, 2) : $settleAmt;
                            $txnNote = "Rough purchase payment settlement for {$b['purchase_no']} ($ {$settleAmt} USD)";
                        } else {
                            $nativePaid = $settleAmt;
                        }
                    }

                    // Validate bank balance for debit amount
                    $chk = check_bank_account_balance($bankAccId, $debitAmount);
                    if (!$chk['sufficient']) {
                        throw new Exception($chk['message']);
                    }
                }

                $newPaid = (float)$b['paid_amount'] + $nativePaid;
                $newStatus = ($newPaid >= (float)$b['net_payment'] - 0.01) ? 'paid' : 'partial';

                $upd = $pdo->prepare("UPDATE rough_purchases SET party_payment_status = ?, paid_amount = ?, chukvya_date = ?, bank_account_id = ? WHERE id = ?");
                $upd->execute([$newStatus, $newPaid, $paidDate, $bankAccId, $billId]);

                if ($bankAccId && $debitAmount > 0) {
                    record_account_transaction($bankAccId, 'debit', $debitAmount, 'rough_purchase', $billId, $b['purchase_no'], $paidDate, $txnNote, $user['id']);
                }
                update_party_balance((int)$b['party_id'], +$nativePaid);
            }
        } elseif ($billType === 'polish_purchase') {
            $st = $pdo->prepare("SELECT net_payment, paid_amount, purchase_no, party_id, payment_currency, dollar_per_carat, dollar_rate, weight FROM polish_purchases WHERE id = ?");
            $st->execute([$billId]);
            $b = $st->fetch();

            if ($b) {
                $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                if ($billCurr !== 'USD') $billCurr = 'INR';
                $rate = (float)($b['dollar_rate'] ?? 0);

                if ($billCurr === 'USD') {
                    $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
                    if ($usdTotal <= 0 && (float)$b['net_payment'] > 0 && $rate > 0) {
                        $usdTotal = round((float)$b['net_payment'] / $rate, 2);
                    }
                    $usdPaid = ($rate > 0) ? round((float)$b['paid_amount'] / $rate, 2) : 0.00;
                    $balance = max(0.0, round($usdTotal - $usdPaid, 2));
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                } else {
                    $balance = max(0, (float)$b['net_payment'] - (float)$b['paid_amount']);
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                }

                $debitAmount = $settleAmt;
                $nativePaid = $settleAmt;
                $txnNote = "Polish purchase settlement for {$b['purchase_no']}";

                if ($bankAccId) {
                    $accSt = $pdo->prepare("SELECT currency, account_name, current_balance FROM bank_accounts WHERE id = ?");
                    $accSt->execute([$bankAccId]);
                    $accRow = $accSt->fetch();
                    $accCurr = strtoupper($accRow['currency'] ?? 'INR');

                    if ($accCurr !== $billCurr) {
                        // Cross-currency payment (Rule 2)
                        $exchangeRate = (float)($_POST['exchange_rate'] ?? 0);
                        $bankExpense = max(0.0, (float)($_POST['bank_expense'] ?? 0));
                        if ($exchangeRate <= 0) {
                            throw new Exception("ક્રોસ-કરન્સી ચુકવણી માટે કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરવો ફરજિયાત છે.");
                        }

                        if ($billCurr === 'USD' && $accCurr === 'INR') {
                            $converted = round($settleAmt * $exchangeRate, 2);
                            $debitAmount = round($converted + $bankExpense, 2);
                            $nativePaid = ($rate > 0) ? round($settleAmt * $rate, 2) : $converted;
                            $txnNote = "Cross-currency payment for {$b['purchase_no']}: Settled $ {$settleAmt} USD @ Rate ₹{$exchangeRate}" . ($bankExpense > 0 ? " + Exp ₹{$bankExpense}" : "") . " (Total Debited: ₹{$debitAmount})";
                        } elseif ($billCurr === 'INR' && $accCurr === 'USD') {
                            $converted = round($settleAmt / $exchangeRate, 2);
                            $debitAmount = round($converted + $bankExpense, 2);
                            $nativePaid = $settleAmt;
                            $txnNote = "Cross-currency payment for {$b['purchase_no']}: Settled ₹{$settleAmt} INR @ Rate ₹{$exchangeRate}" . ($bankExpense > 0 ? " + Exp \${$bankExpense}" : "") . " (Total Debited: \${$debitAmount})";
                        }
                    } else {
                        // Same currency
                        if ($billCurr === 'USD') {
                            $nativePaid = ($rate > 0) ? round($settleAmt * $rate, 2) : $settleAmt;
                            $txnNote = "Polish diamond purchase settlement for {$b['purchase_no']} ($ {$settleAmt} USD)";
                        } else {
                            $nativePaid = $settleAmt;
                        }
                    }

                    // Validate bank balance for debit amount
                    $chk = check_bank_account_balance($bankAccId, $debitAmount);
                    if (!$chk['sufficient']) {
                        throw new Exception($chk['message']);
                    }
                }

                $newPaid = (float)$b['paid_amount'] + $nativePaid;
                $newStatus = ($newPaid >= (float)$b['net_payment'] - 0.01) ? 'paid' : 'partial';

                $upd = $pdo->prepare("UPDATE polish_purchases SET payment_status = ?, paid_amount = ?, chukvya_date = ?, bank_account_id = ? WHERE id = ?");
                $upd->execute([$newStatus, $newPaid, $paidDate, $bankAccId, $billId]);

                if ($bankAccId && $debitAmount > 0) {
                    record_account_transaction($bankAccId, 'debit', $debitAmount, 'polish_purchase', $billId, $b['purchase_no'], $paidDate, $txnNote, $user['id']);
                }
                update_party_balance((int)$b['party_id'], +$nativePaid);
            }
        } elseif ($billType === 'rough_sale') {
            $st = $pdo->prepare("SELECT net_amount, received_amount, invoice_no, party_id, payment_currency, dollar_per_carat, dollar_rate, weight FROM rough_sales WHERE id = ?");
            $st->execute([$billId]);
            $b = $st->fetch();

            if ($b) {
                $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                if ($billCurr !== 'USD') $billCurr = 'INR';
                $rate = (float)($b['dollar_rate'] ?? 0);

                if ($billCurr === 'USD') {
                    $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
                    if ($usdTotal <= 0 && (float)$b['net_amount'] > 0 && $rate > 0) {
                        $usdTotal = round((float)$b['net_amount'] / $rate, 2);
                    }
                    $usdRcv = ($rate > 0) ? round((float)$b['received_amount'] / $rate, 2) : 0.00;
                    $balance = max(0.0, round($usdTotal - $usdRcv, 2));
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                    $settleInr = ($rate > 0) ? round($settleAmt * $rate, 2) : $settleAmt;
                } else {
                    $balance = max(0, (float)$b['net_amount'] - (float)$b['received_amount']);
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                    $settleInr = $settleAmt;
                }

                if ($bankAccId) {
                    $accSt = $pdo->prepare("SELECT currency, account_name FROM bank_accounts WHERE id = ?");
                    $accSt->execute([$bankAccId]);
                    $accRow = $accSt->fetch();
                    $accCurr = strtoupper($accRow['currency'] ?? 'INR');
                    if ($accCurr !== $billCurr) {
                        throw new Exception("વેચાણ કલેક્શન માત્ર બિલના ચલણ ({$billCurr}) વાળા બેંક ખાતામાં જ જમા લઈ શકાય છે. પસંદ કરેલ ખાતું '{$accRow['account_name']}' ({$accCurr}) છે.");
                    }
                }

                $newRcv = (float)$b['received_amount'] + $settleInr;
                $newStatus = ($newRcv >= (float)$b['net_amount'] - 0.01) ? 'paid' : 'partial';

                $upd = $pdo->prepare("UPDATE rough_sales SET payment_status = ?, received_amount = ?, received_date = ? WHERE id = ?");
                $upd->execute([$newStatus, $newRcv, $paidDate, $billId]);

                if ($bankAccId && $settleAmt > 0) {
                    $txnNote = ($billCurr === 'USD')
                        ? "Rough sale collection for {$b['invoice_no']} ($ {$settleAmt} USD @ Rate {$b['dollar_rate']})"
                        : "Rough sale collection for {$b['invoice_no']}";
                    record_account_transaction($bankAccId, 'credit', $settleAmt, 'rough_sale', $billId, $b['invoice_no'], $paidDate, $txnNote, $user['id']);
                }
                update_party_balance((int)$b['party_id'], -$settleInr);
            }
        } elseif ($billType === 'polish_sale') {
            $st = $pdo->prepare("SELECT net_amount, received_amount, invoice_no, party_id, payment_currency, dollar_per_carat, dollar_rate, weight FROM polish_sales WHERE id = ?");
            $st->execute([$billId]);
            $b = $st->fetch();

            if ($b) {
                $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                if ($billCurr !== 'USD') $billCurr = 'INR';
                $rate = (float)($b['dollar_rate'] ?? 0);

                if ($billCurr === 'USD') {
                    $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
                    if ($usdTotal <= 0 && (float)$b['net_amount'] > 0 && $rate > 0) {
                        $usdTotal = round((float)$b['net_amount'] / $rate, 2);
                    }
                    $usdRcv = ($rate > 0) ? round((float)$b['received_amount'] / $rate, 2) : 0.00;
                    $balance = max(0.0, round($usdTotal - $usdRcv, 2));
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                    $settleInr = ($rate > 0) ? round($settleAmt * $rate, 2) : $settleAmt;
                } else {
                    $balance = max(0, (float)$b['net_amount'] - (float)$b['received_amount']);
                    $settleAmt = !empty($_POST['settle_amount']) ? min($balance, (float)$_POST['settle_amount']) : $balance;
                    if ($settleAmt <= 0) $settleAmt = $balance;
                    $settleInr = $settleAmt;
                }

                if ($bankAccId) {
                    $accSt = $pdo->prepare("SELECT currency, account_name FROM bank_accounts WHERE id = ?");
                    $accSt->execute([$bankAccId]);
                    $accRow = $accSt->fetch();
                    $accCurr = strtoupper($accRow['currency'] ?? 'INR');
                    if ($accCurr !== $billCurr) {
                        throw new Exception("વેચાણ કલેક્શન માત્ર બિલના ચલણ ({$billCurr}) વાળા બેંક ખાતામાં જ જમા લઈ શકાય છે. પસંદ કરેલ ખાતું '{$accRow['account_name']}' ({$accCurr}) છે.");
                    }
                }

                $newRcv = (float)$b['received_amount'] + $settleInr;
                $newStatus = ($newRcv >= (float)$b['net_amount'] - 0.01) ? 'paid' : 'partial';

                $upd = $pdo->prepare("UPDATE polish_sales SET payment_status = ?, received_amount = ?, received_date = ? WHERE id = ?");
                $upd->execute([$newStatus, $newRcv, $paidDate, $billId]);

                if ($bankAccId && $settleAmt > 0) {
                    $txnNote = ($billCurr === 'USD')
                        ? "Polish diamond sale collection for {$b['invoice_no']} ($ {$settleAmt} USD @ Rate {$b['dollar_rate']})"
                        : "Polish diamond sale collection for {$b['invoice_no']}";
                    record_account_transaction($bankAccId, 'credit', $settleAmt, 'polish_sale', $billId, $b['invoice_no'], $paidDate, $txnNote, $user['id']);
                }
                update_party_balance((int)$b['party_id'], -$settleInr);
            }
        }

        $pdo->commit();
        set_flash('success', 'ચુકવણી સફળતાપૂર્વક સેટલ થઈ ગઈ છે (Payment / Collection Recorded).');
        header('Location: ' . BASE_URL . '/modules/finance/schedule.php');
        exit;
    } catch (\Throwable $ex) {
        $pdo->rollBack();
        set_flash('error', 'ચુકવણી સેટલ કરવામાં ક્ષતિ: ' . $ex->getMessage());
    }
}

$bankAccounts = $pdo->query("SELECT id, account_name, current_balance, currency FROM bank_accounts WHERE status = 'active'")->fetchAll();

// Payables Schedule Query (માત્ર ખરીદી અને ચુકવણી દેવું)
$filter = trim($_GET['filter'] ?? 'pending');
$currFilter = trim($_GET['curr'] ?? 'all');
if (!in_array($currFilter, ['all', 'inr', 'usd'], true)) {
    $currFilter = 'all';
}
$channelFilter = trim($_GET['channel'] ?? 'all');
if (!in_array($channelFilter, ['all', 'bank', 'cash'], true)) {
    $channelFilter = 'all';
}

$query = "
    SELECT 'rough_purchase' as bill_type, 'Rough Purchase' as category, id, purchase_no as doc_no, purchase_date as bill_date,
            party_id, net_payment as total_amt, paid_amount, (net_payment - paid_amount) as balance,
            due_days, due_date, party_payment_status as status, chukvya_date, 'payable' as direction,
            payment_currency, dollar_per_carat, dollar_rate, weight,
            ROUND(COALESCE(weight, 0) * COALESCE(dollar_per_carat, 0), 2) as dollar_total,
            COALESCE(gst_amount, 0) as gst_amount, COALESCE(gst_percent, 0) as gst_percent, bank_account_id
     FROM rough_purchases WHERE status != 'merged'
    UNION ALL
    SELECT 'polish_purchase' as bill_type, 'Polish Purchase' as category, id, purchase_no as doc_no, purchase_date as bill_date,
            party_id, net_payment as total_amt, paid_amount, (net_payment - paid_amount) as balance,
            due_days, due_date, payment_status as status, chukvya_date, 'payable' as direction,
            payment_currency, dollar_per_carat, dollar_rate, weight,
            ROUND(COALESCE(weight, 0) * COALESCE(dollar_per_carat, 0), 2) as dollar_total,
            COALESCE(gst_amount, 0) as gst_amount, COALESCE(gst_percent, 0) as gst_percent, bank_account_id
     FROM polish_purchases
";

// 1. Calculate Summary Totals for Payables Only (INR દેવું, બેંકથી ચૂકવવાના, રોકડ & Dollar દેવું)
$summaryWhere = " WHERE 1=1";
if ($filter === 'pending') {
    $summaryWhere .= " AND s.status != 'paid'";
} elseif ($filter === 'paid') {
    $summaryWhere .= " AND s.status = 'paid'";
} elseif ($filter === 'overdue') {
    $summaryWhere .= " AND s.status != 'paid' AND s.due_date < CURDATE()";
} elseif ($filter === 'due7') {
    $summaryWhere .= " AND s.status != 'paid' AND s.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
}

$summaryBills = $pdo->query("SELECT s.* FROM ($query) s $summaryWhere")->fetchAll();

$totPayableInr = 0.00;
$totPayableUsd = 0.00;
$totBankPayableInr = 0.00;
$totCashPayableInr = 0.00;
$bankBillCount = 0;
$cashBillCount = 0;
$standDollarPayableCount = 0;
$overdueCount = 0;

foreach ($summaryBills as $b) {
    $isStand = is_stand_dollar($b);
    $dollarTotal = (float)($b['dollar_total'] ?? 0);
    $isBank = ((float)($b['gst_amount'] ?? 0) > 0 || (float)($b['gst_percent'] ?? 0) > 0 || !empty($b['bank_account_id']));

    if ($isStand) {
        $totPayableUsd += $dollarTotal;
        $standDollarPayableCount++;
    } else {
        $bal = (float)$b['balance'];
        $totPayableInr += $bal;
        if ($isBank) {
            $totBankPayableInr += $bal;
            $bankBillCount++;
        } else {
            $totCashPayableInr += $bal;
            $cashBillCount++;
        }
    }

    if ($b['status'] !== 'paid' && !empty($b['due_date']) && strtotime($b['due_date']) < strtotime('today')) {
        $overdueCount++;
    }
}

// 2. Query for filtered table list
$where = " WHERE 1=1";
if ($filter === 'pending') {
    $where .= " AND s.status != 'paid'";
} elseif ($filter === 'paid') {
    $where .= " AND s.status = 'paid'";
} elseif ($filter === 'overdue') {
    $where .= " AND s.status != 'paid' AND s.due_date < CURDATE()";
} elseif ($filter === 'due7') {
    $where .= " AND s.status != 'paid' AND s.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)";
}

if ($currFilter === 'inr') {
    $where .= " AND NOT ((s.payment_currency = 'USD' OR COALESCE(s.dollar_per_carat, 0) > 0) AND COALESCE(s.dollar_rate, 0) <= 0)";
} elseif ($currFilter === 'usd') {
    $where .= " AND ((s.payment_currency = 'USD' OR COALESCE(s.dollar_per_carat, 0) > 0) AND COALESCE(s.dollar_rate, 0) <= 0)";
}

if ($channelFilter === 'bank') {
    $where .= " AND (COALESCE(s.gst_amount, 0) > 0 OR COALESCE(s.gst_percent, 0) > 0 OR s.bank_account_id IS NOT NULL)";
} elseif ($channelFilter === 'cash') {
    $where .= " AND NOT (COALESCE(s.gst_amount, 0) > 0 OR COALESCE(s.gst_percent, 0) > 0 OR s.bank_account_id IS NOT NULL)";
}

$finalSql = "SELECT s.*, p.party_name, p.phone, p.city 
             FROM ($query) s
             JOIN parties p ON s.party_id = p.id
             $where
             ORDER BY s.due_date ASC";

$bills = $pdo->query($finalSql)->fetchAll();

$pageTitle = 'ચુકવણી મુદત Schedule (Payables Schedule)';
require_once __DIR__ . '/../../includes/header.php';

$duePayableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_purchases WHERE party_payment_status != 'paid' AND status != 'merged') + (SELECT COUNT(*) FROM polish_purchases WHERE payment_status != 'paid')")->fetchColumn();
$dueReceivableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_sales WHERE payment_status != 'paid') + (SELECT COUNT(*) FROM polish_sales WHERE payment_status != 'paid')")->fetchColumn();
$bankCount = (int)$pdo->query("SELECT COUNT(*) FROM bank_accounts WHERE status = 'active'")->fetchColumn();
?>


<?= render_finance_tabs('schedule') ?>

<!-- Standardized Enterprise Page Header -->
<?= render_page_header(
    'ચુકવણી મુદત Schedule (Payables Schedule)',
    'સપ્લાયરોને બેંક મારફત (GST) અને રોકડ ચૂકવવાપાત્ર રકમનો સચોટ હિસાબ',
    'calendar-days',
    '
    <a href="' . BASE_URL . '/modules/reports/export.php?type=payment_schedule&direction=payable' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-success px-3 shadow-sm fw-semibold">
        ' . svg_icon('file-excel', 'me-1') . 'Excel માં Export
    </a>
    <button onclick="window.print()" class="btn btn-outline-dark px-3 shadow-sm">
        ' . svg_icon('print', 'me-1') . 'પ્રિન્ટ Schedule
    </button>
    '
) ?>

<!-- Metric Stat Cards: બેંક ચૂકવવાના, રોકડ ચૂકવવાના & Stand Dollar -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            'કુલ ચૂકવવાપાત્ર દેવું (INR ₹)', 
            format_inr($totPayableInr), 
            'કુલ ખરીદી રકમ', 
            'રૂપિયામાં કુલ પાકતી ચુકવણી', 
            ($channelFilter === 'all' && $currFilter !== 'usd') ? 'rose' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=all', 
            'pill-coral', 
            'clock-rotate-left'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            '🏦 બેંકથી ચૂકવવાના (Bank Payables)', 
            format_inr($totBankPayableInr), 
            $bankBillCount . ' GST બિલો', 
            'GST વાળી ખરીદી (બેંક ચુકવણી)', 
            $channelFilter === 'bank' ? 'emerald' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=bank', 
            'pill-emerald', 
            'building-columns'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            '💵 રોકડ / અન્ય ચૂકવવાના', 
            format_inr($totCashPayableInr), 
            $cashBillCount . ' સામાન્ય બિલો', 
            'કેશ / આંગડિયા ચુકવણી', 
            $channelFilter === 'cash' ? 'slate' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=cash', 
            'pill-slate', 
            'money-bill'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            'Stand Dollar દેવું ($ USD)', 
            '$' . number_format($totPayableUsd, 2), 
            $standDollarPayableCount . ' લૉટ્સ દર બાકી', 
            'ડોલર રેટ નક્કી કરવા બાકી', 
            $currFilter === 'usd' ? 'amber' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=usd&channel=all', 
            'pill-amber', 
            'dollar-sign'
        ) ?>
    </div>
</div>

<!-- Filter Tabs: Status, Currency & Payment Channel (બેંક vs કેશ) -->
<div class="erp-filter-card mb-3">
    <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <div class="d-flex flex-wrap gap-1 align-items-center">
            <span class="small fw-bold text-muted me-1"><?= svg_icon('filter', 'me-1') ?>મુદત:</span>
            <a href="?filter=pending&curr=<?= urlencode($currFilter) ?>&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $filter === 'pending' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                <?= svg_icon('hourglass-start', 'me-1') ?>Pending Bills
            </a>
            <a href="?filter=overdue&curr=<?= urlencode($currFilter) ?>&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $filter === 'overdue' ? 'btn-danger' : 'btn-outline-danger' ?>">
                <?= svg_icon('triangle-exclamation', 'me-1') ?>ઓવરડ્યુ (Overdue)
            </a>
            <a href="?filter=due7&curr=<?= urlencode($currFilter) ?>&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $filter === 'due7' ? 'btn-warning text-dark' : 'btn-outline-warning text-dark' ?>">
                <?= svg_icon('clock', 'me-1') ?>૭ દિવસમાં Due
            </a>
            <a href="?filter=paid&curr=<?= urlencode($currFilter) ?>&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $filter === 'paid' ? 'btn-success text-white' : 'btn-outline-success' ?>">
                <?= svg_icon('check', 'me-1') ?>ચૂકવેલ (Paid)
            </a>
            <a href="?filter=all&curr=<?= urlencode($currFilter) ?>&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $filter === 'all' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                બધા (All Status)
            </a>
        </div>

        <div class="d-flex flex-wrap gap-2 align-items-center mt-2 mt-md-0">
            <!-- Payment Channel Filter: બેંક vs રોકડ -->
            <div class="d-flex flex-wrap gap-1 align-items-center border-start ps-md-2">
                <span class="small fw-bold text-muted me-1"><?= svg_icon('building-columns', 'me-1 text-success') ?>માધ્યમ:</span>
                <a href="?filter=<?= urlencode($filter) ?>&curr=<?= urlencode($currFilter) ?>&channel=all" class="btn btn-sm <?= $channelFilter === 'all' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    બધા
                </a>
                <a href="?filter=<?= urlencode($filter) ?>&curr=<?= urlencode($currFilter) ?>&channel=bank" class="btn btn-sm <?= $channelFilter === 'bank' ? 'btn-success text-white' : 'btn-outline-success' ?>" title="GST બિલો જે બેંક દ્વારા ચૂકવવાના છે">
                    <?= svg_icon('building-columns', 'me-1') ?>🏦 માત્ર બેંક ચૂકવણી (GST)
                </a>
                <a href="?filter=<?= urlencode($filter) ?>&curr=<?= urlencode($currFilter) ?>&channel=cash" class="btn btn-sm <?= $channelFilter === 'cash' ? 'btn-secondary text-white' : 'btn-outline-secondary' ?>" title="નોન-GST / રોકડ બિલો">
                    <?= svg_icon('money-bill', 'me-1') ?>💵 માત્ર રોકડ/અન્ય
                </a>
            </div>

            <div class="d-flex flex-wrap gap-1 align-items-center border-start ps-md-2">
                <span class="small fw-bold text-muted me-1"><?= svg_icon('coins', 'me-1 text-primary') ?>કરન્સી:</span>
                <a href="?filter=<?= urlencode($filter) ?>&curr=all&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $currFilter === 'all' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                    બંને
                </a>
                <a href="?filter=<?= urlencode($filter) ?>&curr=inr&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $currFilter === 'inr' ? 'btn-primary' : 'btn-outline-primary' ?>">
                    🇮🇳 Rupee (₹)
                </a>
                <a href="?filter=<?= urlencode($filter) ?>&curr=usd&channel=<?= urlencode($channelFilter) ?>" class="btn btn-sm <?= $currFilter === 'usd' ? 'btn-danger text-white' : 'btn-outline-danger' ?>">
                    <span class="stand-dollar-dot"></span> Stand Dollar ($)
                </a>
            </div>
        </div>
    </div>
</div>

<!-- Schedule Table -->
<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>Due Date (પાકતી તારીખ)</th>
                        <th>ખરીદી પ્રકાર</th>
                        <th>બિલ નં</th>
                        <th>સપ્લાયર / પાર્ટી</th>
                        <th>કરન્સી</th>
                        <th class="text-end">કુલ રકમ</th>
                        <th class="text-end">બાકી રકમ (Balance)</th>
                        <th>સ્થિતિ / મુદત</th>
                        <th class="text-end">ચુકવણી એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $settleModals = [];
                    if (empty($bills)): 
                    ?>
                        <tr><td colspan="9" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-success"><?= svg_icon('circle-check', '', 36) ?></div><div class="fw-bold text-dark mb-1">આ ફિલ્ટર મુજબ કોઈ મુદતના બિલો બાકી નથી.</div><small class="text-muted">બધા વેપારીઓ અને દલાલોના બિલો નિયમિત સમયસર ચૂકવાયેલા છે.</small></div></td></tr>
                    <?php else: ?>
                        <?php foreach ($bills as $b): 
                            $isStand = is_stand_dollar($b);
                            $dollarTotal = (float)($b['dollar_total'] ?? 0);
                        ?>
                            <tr>
                                <td>
                                    <strong class="fs-6 text-dark"><?= format_date($b['due_date']) ?></strong>
                                    <div class="small text-muted"><?= (int)$b['due_days'] ?> Days Terms</div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= e($b['category']) ?></span>
                                </td>
                                <td class="font-mono text-nowrap">
                                    <?= render_stand_dollar_indicator($b) ?>
                                    <strong><?= e($b['doc_no']) ?></strong>
                                    <?php 
                                    $isBankBillRow = ((float)($b['gst_amount'] ?? 0) > 0 || (float)($b['gst_percent'] ?? 0) > 0 || !empty($b['bank_account_id']));
                                    if ($isBankBillRow): ?>
                                        <div class="mt-0.5"><span class="badge bg-success-subtle text-success border border-success-subtle font-sans" style="font-size: 0.70rem;"><?= svg_icon('building-columns', '', 10) ?> 🏦 બેંક ચૂકવણી (GST)</span></div>
                                    <?php else: ?>
                                        <div class="mt-0.5"><span class="badge bg-light text-muted border font-sans" style="font-size: 0.70rem;"><?= svg_icon('money-bill', '', 10) ?> 💵 રોકડ/સામાન્ય</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/modules/parties/view.php?id=<?= $b['party_id'] ?>&tab=<?= str_starts_with($b['bill_type'], 'rough_purchase') ? 'rough' : (str_starts_with($b['bill_type'], 'polish_purchase') ? 'polish' : 'sales') ?>" class="fw-semibold text-primary text-decoration-none" title="પાર્ટી લેજર જુઓ">
                                        <?= e($b['party_name']) ?>
                                    </a>
                                    <small class="text-muted d-block"><?= e($b['city']) ?></small>
                                </td>

                                <td>
                                    <?php if ($isStand): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono"><span class="stand-dollar-dot me-1"></span>Stand Dollar ($)</span>
                                    <?php elseif (($b['payment_currency'] ?? '') === 'USD' || (float)$b['dollar_rate'] > 0): ?>
                                        <span class="badge bg-success-subtle text-success border font-mono">USD ($ Locked)</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary-subtle text-primary border font-mono">INR (₹)</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-mono">
                                    <?php if ($isStand): ?>
                                        <strong class="text-danger fs-6">$<?= number_format($dollarTotal, 2) ?></strong>
                                        <div class="small text-muted font-mono"><?= (float)$b['weight'] ?> ct @ $<?= number_format((float)$b['dollar_per_carat'], 2) ?></div>
                                    <?php else: ?>
                                        <strong class="text-dark fs-6"><?= format_inr($b['total_amt']) ?></strong>
                                        <?php if ((float)$b['dollar_rate'] > 0 && (float)$b['dollar_per_carat'] > 0): ?>
                                            <div class="small text-muted font-mono">$<?= number_format($dollarTotal, 2) ?> @ ₹<?= number_format((float)$b['dollar_rate'], 2) ?></div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-mono">
                                    <?php if ($isStand): ?>
                                        <strong class="fs-6 text-danger">$<?= number_format($dollarTotal, 2) ?></strong>
                                        <div class="small text-danger fw-semibold">ડોલર રેટ બાકી</div>
                                    <?php else: ?>
                                        <strong class="fs-6 <?= $b['direction'] === 'payable' ? 'text-danger' : 'text-success' ?>">
                                            <?= format_inr($b['balance']) ?>
                                        </strong>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= get_due_badge($b['due_date'], $b['status']) ?>
                                    <?php if ($b['status'] === 'paid' && $b['chukvya_date']): ?>
                                        <div class="small text-muted mt-1">તારીખ: <?= format_date($b['chukvya_date']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <?php if ($isStand): ?>
                                        <?php 
                                            $editUrl = match($b['bill_type']) {
                                                'rough_purchase' => BASE_URL . '/modules/rough_purchase/edit.php?id=' . $b['id'],
                                                'polish_purchase' => BASE_URL . '/modules/polish_purchase/edit.php?id=' . $b['id'],
                                                'rough_sale' => BASE_URL . '/modules/rough_sales/edit.php?id=' . $b['id'],
                                                'polish_sale' => BASE_URL . '/modules/polish_sales/edit.php?id=' . $b['id'],
                                                default => '#'
                                            };
                                        ?>
                                        <a href="<?= $editUrl ?>" class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1 shadow-sm px-2.5 py-1" title="ડોલર રેટ નક્કી કરી લોક કરો">
                                            <?= svg_icon('pen-to-square', '', 12) ?>
                                            <span>રેટ નક્કી કરો</span>
                                        </a>
                                    <?php elseif ($b['status'] !== 'paid'): ?>
                                        <?php if ($b['direction'] === 'receivable'): ?>
                                            <button class="btn btn-sm btn-outline-success d-inline-flex align-items-center gap-1 shadow-sm px-2.5 py-1" data-bs-toggle="modal" data-bs-target="#payModal<?= $b['bill_type'] . $b['id'] ?>">
                                                <?= svg_icon('arrow-down-left', '', 12) ?>
                                                <span>જમા લો</span>
                                            </button>
                                        <?php else: ?>
                                            <button class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1 shadow-sm px-2.5 py-1" data-bs-toggle="modal" data-bs-target="#payModal<?= $b['bill_type'] . $b['id'] ?>">
                                                <?= svg_icon('check', '', 12) ?>
                                                <span>ચૂકવો</span>
                                            </button>
                                        <?php endif; ?>
                                        <?php $settleModals[] = $b; ?>
                                    <?php else: ?>
                                        <span class="badge bg-success-subtle text-success"><?= svg_icon('check', 'me-1') ?>Settled</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Quick Settle Modals Rendered Outside Table To Prevent Backdrop Freeze & Stacking Traps -->
<?php if (!empty($settleModals)): ?>
    <?php foreach ($settleModals as $b): 
        $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
        if ($billCurr !== 'USD') $billCurr = 'INR';
        $isUsdBill = ($billCurr === 'USD');
        $rate = (float)($b['dollar_rate'] ?? 0);
        $isReceivable = ($b['direction'] === 'receivable');

        if ($isUsdBill) {
            $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
            if ($usdTotal <= 0 && (float)$b['total_amt'] > 0 && $rate > 0) {
                $usdTotal = round((float)$b['total_amt'] / $rate, 2);
            }
            $usdPaid = ($rate > 0) ? round((float)$b['paid_amount'] / $rate, 2) : 0.00;
            $nativeBal = max(0.0, round($usdTotal - $usdPaid, 2));
            $currSign = '$';
        } else {
            $nativeBal = max(0.0, (float)$b['balance']);
            $currSign = '₹';
        }

        // Rule 1: For receivables, ONLY show bank accounts matching the bill's currency!
        if ($isReceivable) {
            $availAccounts = array_filter($bankAccounts, function($a) use ($billCurr) {
                return strtoupper($a['currency'] ?? 'INR') === $billCurr;
            });
        } else {
            // Rule 2: For payables, can pay from ANY account!
            $availAccounts = $bankAccounts;
        }
        $modalKey = $b['bill_type'] . $b['id'];
    ?>
    <div class="modal fade" id="payModal<?= $modalKey ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered text-start">
            <div class="modal-content shadow border-0 rounded-4">
                <form action="<?= BASE_URL ?>/modules/finance/schedule.php" method="POST" id="form_<?= $modalKey ?>" data-bill-currency="<?= $billCurr ?>" onsubmit="return validateScheduleSettle(this);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="settle_payment">
                    <input type="hidden" name="bill_type" value="<?= e($b['bill_type']) ?>">
                    <input type="hidden" name="bill_id" value="<?= $b['id'] ?>">
                    <input type="hidden" name="direction" value="<?= e($b['direction']) ?>">

                    <div class="modal-header <?= $isReceivable ? 'bg-success text-white' : 'bg-danger text-white' ?>">
                        <h6 class="modal-title fw-bold">
                            <?= $isReceivable ? svg_icon('arrow-down-left', 'me-2') . 'વસૂલાત સેટલમેન્ટ (Collection): ' : svg_icon('check', 'me-2') . 'ચુકવણી સેટલમેન્ટ (Payment): ' ?><?= e($b['doc_no']) ?>
                        </h6>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php 
                        $isBankBillModal = ((float)($b['gst_amount'] ?? 0) > 0 || (float)($b['gst_percent'] ?? 0) > 0 || !empty($b['bank_account_id']));
                        if ($isBankBillModal): ?>
                            <div class="alert alert-success py-2 px-2.5 mb-2.5 small d-flex align-items-center gap-2 rounded-2">
                                <?= svg_icon('building-columns', 'text-success flex-shrink-0', 16) ?>
                                <div>
                                    <strong>✓ GST સોદો (બેંક પેમેન્ટ જરૂરી):</strong> આ બિલમાં GST હોવાથી ચુકવણી નીચે દર્શાવેલ બેંક ખાતામાંથી જ કરવાની રહેશે.
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="p-2.5 bg-light rounded-3 mb-3 border">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span>પાર્ટીનું નામ: <strong><?= e($b['party_name']) ?></strong></span>
                                <span class="badge <?= $isUsdBill ? 'bg-success' : 'bg-primary' ?> px-2 py-1 font-mono">
                                    <?= $isUsdBill ? 'USD ($)' : 'INR (₹)' ?>
                                </span>
                            </div>
                            <div>કુલ બાકી રકમ: 
                                <?php if ($isUsdBill): ?>
                                    <strong class="<?= $isReceivable ? 'text-success' : 'text-danger' ?> fs-5 font-mono">$ <?= number_format($nativeBal, 2) ?></strong>
                                    <small class="text-muted ms-1">(₹ <?= format_inr($b['balance']) ?> @ ₹<?= number_format($rate, 2) ?>)</small>
                                <?php else: ?>
                                    <strong class="<?= $isReceivable ? 'text-success' : 'text-danger' ?> fs-5 font-mono"><?= format_inr($b['balance']) ?></strong>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted"><?= $isReceivable ? 'જમા લેવાની રકમ (Collection Amount ' . ($isUsdBill ? 'USD $' : 'INR ₹') . ') *' : 'સેટલ કરવાની રકમ (Settle Amount ' . ($isUsdBill ? 'USD $' : 'INR ₹') . ') *' ?></label>
                            <input type="number" step="0.01" name="settle_amount" class="form-control fw-bold font-mono <?= $isReceivable ? 'text-success' : 'text-danger' ?>" value="<?= $nativeBal ?>" max="<?= $nativeBal ?>" required oninput="recalcScheduleFX('<?= $modalKey ?>')">
                            <small class="text-muted">પૂરેપૂરી રકમ અથવા અંશતઃ (Partial) રકમ દાખલ કરો.</small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted"><?= $isReceivable ? 'જમા તારીખ (Received Date) *' : 'ચુકવણી તારીખ (Paid Date) *' ?></label>
                            <input type="date" name="chukvya_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold text-muted">
                                <?= svg_icon('building-columns', 'text-primary me-1') ?><?= $isReceivable ? 'કયા Bank / Cash ખાતામાં રકમ જમા થઈ? (માત્ર <span class="badge bg-success-subtle text-success">' . $billCurr . '</span> ખાતાઓ) *' : 'કયા Bank / Cash ખાતામાંથી ચુકવણી કરવી? *' ?>
                            </label>
                            <select name="bank_account_id" class="form-select no-search fw-semibold" required onchange="onScheduleAccountChange(this, '<?= $modalKey ?>', '<?= $billCurr ?>')">
                                <?php if (empty($availAccounts)): ?>
                                    <option value="" disabled selected>⚠️ સિસ્ટમમાં કોઈ સક્રિય <?= $billCurr ?> બેંક/રોકડ ખાતું નથી!</option>
                                <?php else: ?>
                                    <option value="">-- ખાતું પસંદ કરો --</option>
                                    <?php foreach ($availAccounts as $acc): ?>
                                        <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                        <option value="<?= $acc['id'] ?>" data-balance="<?= (float)$acc['current_balance'] ?>" data-name="<?= e($acc['account_name']) ?>" data-currency="<?= $accCurr ?>">
                                            <?= e($acc['account_name']) ?> (<?= $accCurr ?> - Bal: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                            <?php if ($isReceivable): ?>
                                <small class="text-muted">વેચાણ કલેક્શન માત્ર બિલના ચલણ (<?= $billCurr ?>) વાળા ખાતામાં જ જમા લઈ શકાશે.</small>
                            <?php endif; ?>
                        </div>

                        <?php if (!$isReceivable): ?>
                            <!-- Dynamic Cross-Currency Box for Payables (Rule 2) -->
                            <div class="cross-currency-box border border-primary-subtle rounded-3 p-3 mb-3 bg-primary-subtle bg-opacity-10" id="cc_box_<?= $modalKey ?>" style="display: none;">
                                <div class="d-flex align-items-center gap-1.5 mb-2 text-primary fw-bold small">
                                    <?= svg_icon('arrow-right-arrow-left') ?>
                                    <span>ક્રોસ કરન્સી ચુકવણી વિગત (Cross-Currency FX)</span>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-muted mb-1">કન્વર્ઝન રેટ (₹/$) *</label>
                                        <input type="number" step="0.0001" name="exchange_rate" class="form-control form-control-sm font-mono cc-rate" value="<?= $rate > 0 ? $rate : 86.50 ?>" placeholder="86.50" oninput="recalcScheduleFX('<?= $modalKey ?>')">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-bold text-muted mb-1">બેંક ખર્ચ / ફી (Expense)</label>
                                        <input type="number" step="0.01" name="bank_expense" class="form-control form-control-sm font-mono cc-expense" value="0.00" placeholder="0.00" oninput="recalcScheduleFX('<?= $modalKey ?>')">
                                    </div>
                                </div>
                                <div class="p-2.5 bg-white rounded border small font-mono cc-summary text-dark" id="cc_summary_<?= $modalKey ?>">
                                    <!-- Computed by JS -->
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">રદ કરો</button>
                        <button type="submit" class="btn <?= $isReceivable ? 'btn-success' : 'btn-danger' ?> btn-sm fw-bold px-3 py-1.5" <?= ($isReceivable && empty($availAccounts)) ? 'disabled' : '' ?>>
                            <?= $isReceivable ? svg_icon('arrow-down-left', 'me-1') . 'રકમ જમા લો (Confirm Collection)' : svg_icon('check', 'me-1') . 'ચુકવણી જમા કરો (Confirm Payment)' ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<script>
function onScheduleAccountChange(selectEl, modalKey, billCurr) {
    const form = selectEl.closest('form');
    if (!form) return;
    const dir = form.querySelector('input[name="direction"]')?.value || 'payable';
    if (dir !== 'payable') return;

    const opt = selectEl.options[selectEl.selectedIndex];
    const ccBox = document.getElementById('cc_box_' + modalKey);
    if (!ccBox) return;

    if (!opt || !opt.value) {
        ccBox.style.display = 'none';
        return;
    }

    const accCurr = (opt.getAttribute('data-currency') || 'INR').toUpperCase();
    const bCurr = (billCurr || 'INR').toUpperCase();

    if (accCurr !== bCurr) {
        ccBox.style.display = 'block';
        recalcScheduleFX(modalKey);
    } else {
        ccBox.style.display = 'none';
    }
}

function recalcScheduleFX(modalKey) {
    const form = document.getElementById('form_' + modalKey);
    if (!form) return;

    const accSelect = form.querySelector('select[name="bank_account_id"]');
    const amtInput = form.querySelector('input[name="settle_amount"]');
    const rateInput = form.querySelector('input[name="exchange_rate"]');
    const expInput = form.querySelector('input[name="bank_expense"]');
    const summaryBox = document.getElementById('cc_summary_' + modalKey);
    if (!accSelect || !amtInput || !summaryBox) return;

    const opt = accSelect.options[accSelect.selectedIndex];
    if (!opt || !opt.value) return;

    const accCurr = (opt.getAttribute('data-currency') || 'INR').toUpperCase();
    const billCurr = (form.getAttribute('data-bill-currency') || 'INR').toUpperCase();
    const accBal = parseFloat(opt.getAttribute('data-balance') || '0');
    const accName = opt.getAttribute('data-name') || opt.text;

    const settleAmt = parseFloat(amtInput.value || '0');
    const rate = parseFloat(rateInput?.value || '1');
    const expense = parseFloat(expInput?.value || '0');

    if (accCurr === billCurr) return;

    let converted = 0;
    let totalDebit = 0;
    let html = '';

    if (billCurr === 'USD' && accCurr === 'INR') {
        converted = settleAmt * (rate > 0 ? rate : 1);
        totalDebit = converted + expense;
        const isLow = totalDebit > accBal;

        html = '<div class="d-flex justify-content-between mb-1"><span>બિલ સેટલમેન્ટ:</span> <strong>$ ' + settleAmt.toFixed(2) + ' USD</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ઝન રેટ:</span> <strong>₹ ' + rate.toFixed(2) + ' / $</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ટ રકમ:</span> <strong>₹ ' + converted.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>+ બેંક ચાર્જ / ખર્ચ:</span> <strong>₹ ' + expense.toFixed(2) + '</strong></div>' +
               '<hr class="my-1.5">' +
               '<div class="d-flex justify-content-between align-items-center"><span class="fw-bold">ખાતામાંથી કુલ ઉધાર:</span> <strong class="' + (isLow ? 'text-danger' : 'text-primary') + ' fs-6">₹ ' + totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' INR</strong></div>' +
               '<div class="small text-muted mt-1">ખાતું: ' + accName + ' (હાજર સિલક: ₹ ' + accBal.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ')</div>';

        if (isLow) {
            html += '<div class="alert alert-danger p-1.5 mb-0 mt-2 small fw-bold">⚠️ પસંદ કરેલ ખાતામાં સિલક ઓછી છે! આ ટ્રાન્ઝેક્શન થઈ શકશે નહીં.</div>';
        }
    } else if (billCurr === 'INR' && accCurr === 'USD') {
        converted = rate > 0 ? (settleAmt / rate) : 0;
        totalDebit = converted + expense;
        const isLow = totalDebit > accBal;

        html = '<div class="d-flex justify-content-between mb-1"><span>બિલ સેટલમેન્ટ:</span> <strong>₹ ' + settleAmt.toLocaleString('en-IN', {minimumFractionDigits: 2}) + ' INR</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ઝન રેટ:</span> <strong>₹ ' + rate.toFixed(2) + ' / $</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>કન્વર્ટ રકમ:</span> <strong>$ ' + converted.toFixed(2) + ' USD</strong></div>' +
               '<div class="d-flex justify-content-between mb-1"><span>+ બેંક ચાર્જ / ખર્ચ:</span> <strong>$ ' + expense.toFixed(2) + '</strong></div>' +
               '<hr class="my-1.5">' +
               '<div class="d-flex justify-content-between align-items-center"><span class="fw-bold">ખાતામાંથી કુલ ઉધાર:</span> <strong class="' + (isLow ? 'text-danger' : 'text-primary') + ' fs-6">$ ' + totalDebit.toFixed(2) + ' USD</strong></div>' +
               '<div class="small text-muted mt-1">ખાતું: ' + accName + ' (હાજર સિલક: $ ' + accBal.toFixed(2) + ')</div>';

        if (isLow) {
            html += '<div class="alert alert-danger p-1.5 mb-0 mt-2 small fw-bold">⚠️ પસંદ કરેલ ખાતામાં સિલક ઓછી છે! આ ટ્રાન્ઝેક્શન થઈ શકશે નહીં.</div>';
        }
    }

    summaryBox.innerHTML = html;
}

function validateScheduleSettle(form) {
    const dir = form.querySelector('input[name="direction"]')?.value || 'payable';
    if (dir !== 'payable') return true; // collections/receivables add money

    const accSelect = form.querySelector('select[name="bank_account_id"]');
    const amtInput = form.querySelector('input[name="settle_amount"]');
    if (!accSelect || !amtInput) return true;

    const opt = accSelect.options[accSelect.selectedIndex];
    if (!opt || !opt.value) return true;

    const accCurr = (opt.getAttribute('data-currency') || 'INR').toUpperCase();
    const billCurr = (form.getAttribute('data-bill-currency') || 'INR').toUpperCase();
    const accBal = parseFloat(opt.getAttribute('data-balance') || '0');
    const accName = opt.getAttribute('data-name') || opt.text;
    const settleAmt = parseFloat(amtInput.value || '0');

    let totalDebit = settleAmt;
    let currSymbol = accCurr === 'USD' ? '$' : '₹';

    if (accCurr !== billCurr) {
        // Cross-currency validation
        const rateInput = form.querySelector('input[name="exchange_rate"]');
        const rate = parseFloat(rateInput?.value || '0');
        const expense = parseFloat(form.querySelector('input[name="bank_expense"]')?.value || '0');

        if (rate <= 0) {
            alert('કૃપા કરીને માન્ય કન્વર્ઝન રેટ (Exchange Rate) દાખલ કરો.');
            rateInput?.focus();
            return false;
        }

        if (billCurr === 'USD' && accCurr === 'INR') {
            totalDebit = (settleAmt * rate) + expense;
        } else if (billCurr === 'INR' && accCurr === 'USD') {
            totalDebit = (settleAmt / rate) + expense;
        }
    }

    if (totalDebit > accBal) {
        alert('ખાતામાં પૂરતી સિલક નથી!\n\n' + accName + ' માં હાલની સિલક ' + currSymbol + ' ' + (accCurr === 'USD' ? accBal.toFixed(2) : accBal.toLocaleString('en-IN', {minimumFractionDigits: 2})) + ' છે, જ્યારે કુલ ઉધાર રકમ ' + currSymbol + ' ' + (accCurr === 'USD' ? totalDebit.toFixed(2) : totalDebit.toLocaleString('en-IN', {minimumFractionDigits: 2})) + ' થાય છે.\n\nકૃપા કરીને પૂરતી સિલક ધરાવતું ખાતું પસંદ કરો.');
        accSelect.focus();
        return false;
    }
    return true;
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
