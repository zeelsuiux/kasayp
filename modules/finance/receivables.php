<?php
/**
 * Finance Receivables Schedule (વસૂલાત મુદત Schedule)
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

// Handle quick collection settlement (Receivables Collection)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'settle_collection') {
    validate_csrf();
    $billType  = trim($_POST['bill_type'] ?? '');
    $billId    = (int)($_POST['bill_id'] ?? 0);
    $paidDate  = trim($_POST['received_date'] ?? date('Y-m-d'));
    $bankAccId = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;

    try {
        $pdo->beginTransaction();

        if ($billType === 'rough_sale') {
            $st = $pdo->prepare("SELECT net_amount, received_amount, invoice_no, party_id, payment_currency, dollar_per_carat, dollar_rate, weight FROM rough_sales WHERE id = ?");
            $st->execute([$billId]);
            $b = $st->fetch();

            if ($b) {
                $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                if ($billCurr !== 'USD') $billCurr = 'INR';

                if ($billCurr === 'USD') {
                    $rate = (float)($b['dollar_rate'] ?? 0);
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

                if ($billCurr === 'USD') {
                    $rate = (float)($b['dollar_rate'] ?? 0);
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
        set_flash('success', 'વસૂલાત રકમ સફળતાપૂર્વક જમા થઈ ગઈ છે (Collection Recorded).');
        header('Location: ' . BASE_URL . '/modules/finance/receivables.php');
        exit;
    } catch (\Throwable $ex) {
        $pdo->rollBack();
        set_flash('error', 'વસૂલાત નોંધવામાં ક્ષતિ: ' . $ex->getMessage());
    }
}

$bankAccounts = $pdo->query("SELECT id, account_name, current_balance, currency FROM bank_accounts WHERE status = 'active'")->fetchAll();

// Receivables Schedule Query (માત્ર વેચાણ અને વસૂલાત લેણું)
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
    SELECT 'rough_sale' as bill_type, 'Rough Sale' as category, id, invoice_no as doc_no, sale_date as bill_date,
            party_id, net_amount as total_amt, received_amount as paid_amount, (net_amount - received_amount) as balance,
            due_days, due_date, payment_status as status, received_date as chukvya_date, 'receivable' as direction,
            payment_currency, dollar_per_carat, dollar_rate, weight,
            ROUND(COALESCE(weight, 0) * COALESCE(dollar_per_carat, 0), 2) as dollar_total,
            COALESCE(gst_amount, 0) as gst_amount, COALESCE(gst_percent, 0) as gst_percent, bank_account_id
     FROM rough_sales
    UNION ALL
    SELECT 'polish_sale' as bill_type, 'Polish Sale' as category, id, invoice_no as doc_no, sale_date as bill_date,
            party_id, net_amount as total_amt, received_amount as paid_amount, (net_amount - received_amount) as balance,
            due_days, due_date, payment_status as status, received_date as chukvya_date, 'receivable' as direction,
            payment_currency, dollar_per_carat, dollar_rate, weight,
            ROUND(COALESCE(weight, 0) * COALESCE(dollar_per_carat, 0), 2) as dollar_total,
            COALESCE(gst_amount, 0) as gst_amount, COALESCE(gst_percent, 0) as gst_percent, bank_account_id
     FROM polish_sales
";

// 1. Calculate Summary Totals for Receivables Only (INR લેણું, બેંકમાં આવવાના, રોકડ & Dollar લેણું)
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

$totReceivableInr = 0.00;
$totReceivableUsd = 0.00;
$totBankReceivableInr = 0.00;
$totCashReceivableInr = 0.00;
$bankBillCount = 0;
$cashBillCount = 0;
$standDollarReceivableCount = 0;
$overdueCount = 0;

foreach ($summaryBills as $b) {
    $isStand = is_stand_dollar($b);
    $dollarTotal = (float)($b['dollar_total'] ?? 0);
    $isBank = ((float)($b['gst_amount'] ?? 0) > 0 || (float)($b['gst_percent'] ?? 0) > 0 || !empty($b['bank_account_id']));

    if ($isStand) {
        $totReceivableUsd += $dollarTotal;
        $standDollarReceivableCount++;
    } else {
        $bal = (float)$b['balance'];
        $totReceivableInr += $bal;
        if ($isBank) {
            $totBankReceivableInr += $bal;
            $bankBillCount++;
        } else {
            $totCashReceivableInr += $bal;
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

$pageTitle = 'વસૂલાત મુદત Schedule (Receivables Schedule)';
require_once __DIR__ . '/../../includes/header.php';

$duePayableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_purchases WHERE party_payment_status != 'paid' AND status != 'merged') + (SELECT COUNT(*) FROM polish_purchases WHERE payment_status != 'paid')")->fetchColumn();
$dueReceivableCount = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM rough_sales WHERE payment_status != 'paid') + (SELECT COUNT(*) FROM polish_sales WHERE payment_status != 'paid')")->fetchColumn();
$bankCount = (int)$pdo->query("SELECT COUNT(*) FROM bank_accounts WHERE status = 'active'")->fetchColumn();
?>


<?= render_finance_tabs('receivables') ?>

<!-- Standardized Enterprise Page Header -->
<?= render_page_header(
    'વસૂલાત મુદત Schedule (Receivables Schedule)',
    'ગ્રાહકો પાસેથી બેંક મારફત (GST) અને રોકડ વસૂલ કરવાપાત્ર રકમનો સચોટ હિસાબ',
    'hand-holding-dollar',
    '
    <a href="' . BASE_URL . '/modules/reports/export.php?type=payment_schedule&direction=receivable' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-success px-3 shadow-sm fw-semibold">
        ' . svg_icon('file-excel', 'me-1') . 'Excel માં Export
    </a>
    <button onclick="window.print()" class="btn btn-outline-dark px-3 shadow-sm">
        ' . svg_icon('print', 'me-1') . 'પ્રિન્ટ Schedule
    </button>
    '
) ?>

<!-- Metric Stat Cards: બેંકમાં આવવાના, રોકડ ઉઘરાણી & Stand Dollar -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            'કુલ વસૂલવાપાત્ર લેણું (INR ₹)', 
            format_inr($totReceivableInr), 
            'કુલ વેચાણ રકમ', 
            'ગ્રાહક પાસેથી રૂપિયા કલેક્શન', 
            ($channelFilter === 'all' && $currFilter !== 'usd') ? 'green' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=all', 
            'pill-mint', 
            'hand-holding-dollar'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            '🏦 બેંકમાં આવવાના (Bank Receivables)', 
            format_inr($totBankReceivableInr), 
            $bankBillCount . ' GST બિલો', 
            'GST વાળા વેચાણ (બેંક આવક)', 
            $channelFilter === 'bank' ? 'emerald' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=bank', 
            'pill-emerald', 
            'building-columns'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            '💵 રોકડ / અન્ય ઉઘરાણી', 
            format_inr($totCashReceivableInr), 
            $cashBillCount . ' સામાન્ય બિલો', 
            'કેશ / આંગડિયા કલેક્શન', 
            $channelFilter === 'cash' ? 'slate' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=inr&channel=cash', 
            'pill-slate', 
            'money-bill'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card(
            'Stand Dollar લેણું ($ USD)', 
            '$' . number_format($totReceivableUsd, 2), 
            $standDollarReceivableCount . ' લૉટ્સ દર બાકી', 
            'ડોલર વેચાણ કલેક્શન (દર બાકી)', 
            $currFilter === 'usd' ? 'blue' : 'white', 
            '?filter=' . urlencode($filter) . '&curr=usd&channel=all', 
            'pill-purple', 
            'coins'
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
                <a href="?filter=<?= urlencode($filter) ?>&curr=<?= urlencode($currFilter) ?>&channel=bank" class="btn btn-sm <?= $channelFilter === 'bank' ? 'btn-success text-white' : 'btn-outline-success' ?>" title="GST બિલો જે બેંક દ્વારા જમા આવવાના છે">
                    <?= svg_icon('building-columns', 'me-1') ?>🏦 માત્ર બેંક આવક (GST)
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
                <?= svg_icon('clock', 'me-1') ?>૭ દિવસમાં Due
            </a>
            <a href="?filter=paid&curr=<?= urlencode($currFilter) ?>" class="btn btn-sm <?= $filter === 'paid' ? 'btn-success text-white' : 'btn-outline-success' ?>">
                <?= svg_icon('check', 'me-1') ?>જમા થયેલ (Paid)
            </a>
            <a href="?filter=all&curr=<?= urlencode($currFilter) ?>" class="btn btn-sm <?= $filter === 'all' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                બધા (All Status)
            </a>
        </div>

        <div class="d-flex flex-wrap gap-1 align-items-center border-start ps-md-3 mt-2 mt-md-0">
            <span class="small fw-bold text-muted me-1"><?= svg_icon('coins', 'me-1 text-primary') ?>કરન્સી હિસાબ:</span>
            <a href="?filter=<?= urlencode($filter) ?>&curr=all" class="btn btn-sm <?= $currFilter === 'all' ? 'btn-dark' : 'btn-outline-secondary' ?>">
                બંને હિસાબ (All)
            </a>
            <a href="?filter=<?= urlencode($filter) ?>&curr=inr" class="btn btn-sm <?= $currFilter === 'inr' ? 'btn-primary' : 'btn-outline-primary' ?>">
                🇮🇳 માત્ર Rupee (₹) લેણું
            </a>
            <a href="?filter=<?= urlencode($filter) ?>&curr=usd" class="btn btn-sm <?= $currFilter === 'usd' ? 'btn-danger text-white' : 'btn-outline-danger' ?>">
                <span class="stand-dollar-dot"></span> માત્ર Stand Dollar ($) લેણું
            </a>
        </div>
    </div>
</div>

<!-- Receivables Table -->
<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>Due Date (પાકતી તારીખ)</th>
                        <th>વેચાણ પ્રકાર</th>
                        <th>ઇન્વોઇસ નં</th>
                        <th>ગ્રાહક / પાર્ટી</th>
                        <th>કરન્સી</th>
                        <th class="text-end">કુલ રકમ</th>
                        <th class="text-end">બાકી રકમ (Balance)</th>
                        <th>સ્થિતિ / મુદત</th>
                        <th class="text-end">વસૂલાત એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bills)): ?>
                        <tr><td colspan="9" class="text-center py-5 text-muted">કોઈ વસૂલાત બિલો મળ્યા નથી.</td></tr>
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
                                        <div class="mt-0.5"><span class="badge bg-success-subtle text-success border border-success-subtle font-sans" style="font-size: 0.70rem;"><?= svg_icon('building-columns', '', 10) ?> 🏦 બેંક આવક (GST)</span></div>
                                    <?php else: ?>
                                        <div class="mt-0.5"><span class="badge bg-light text-muted border font-sans" style="font-size: 0.70rem;"><?= svg_icon('money-bill', '', 10) ?> 💵 રોકડ/સામાન્ય</span></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/modules/parties/view.php?id=<?= $b['party_id'] ?>&tab=sales" class="fw-semibold text-primary text-decoration-none" title="પાર્ટી લેજર જુઓ">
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
                                        <strong class="fs-6 text-success">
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
                                        <button class="btn btn-sm btn-outline-success d-inline-flex align-items-center gap-1 shadow-sm px-2.5 py-1" data-bs-toggle="modal" data-bs-target="#collectModal<?= $b['bill_type'] . $b['id'] ?>">
                                            <?= svg_icon('arrow-down-left', '', 12) ?>
                                            <span>જમા લો</span>
                                        </button>

                                        <!-- Quick Collection Modal -->
                                        <?php 
                                            $billCurr = strtoupper($b['payment_currency'] ?? 'INR');
                                            if ($billCurr !== 'USD') $billCurr = 'INR';
                                            $isUsdBill = ($billCurr === 'USD');
                                            $rate = (float)($b['dollar_rate'] ?? 0);

                                            if ($isUsdBill) {
                                                $usdTotal = round((float)$b['weight'] * (float)$b['dollar_per_carat'], 2);
                                                if ($usdTotal <= 0 && (float)$b['net_amount'] > 0 && $rate > 0) {
                                                    $usdTotal = round((float)$b['net_amount'] / $rate, 2);
                                                }
                                                $usdRcv = ($rate > 0) ? round((float)$b['received_amount'] / $rate, 2) : 0.00;
                                                $nativeBal = max(0.0, round($usdTotal - $usdRcv, 2));
                                                $currSign = '$';
                                            } else {
                                                $nativeBal = max(0.0, (float)$b['balance']);
                                                $currSign = '₹';
                                            }

                                            // Rule 1: Only show bank accounts matching the bill's currency!
                                            $matchingAccounts = array_filter($bankAccounts, function($a) use ($billCurr) {
                                                return strtoupper($a['currency'] ?? 'INR') === $billCurr;
                                            });
                                        ?>
                                        <div class="modal fade" id="collectModal<?= $b['bill_type'] . $b['id'] ?>" tabindex="-1">
                                            <div class="modal-dialog modal-dialog-centered text-start">
                                                <div class="modal-content">
                                                    <form action="<?= BASE_URL ?>/modules/finance/receivables.php" method="POST">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="settle_collection">
                                                        <input type="hidden" name="bill_type" value="<?= e($b['bill_type']) ?>">
                                                        <input type="hidden" name="bill_id" value="<?= $b['id'] ?>">

                                                        <div class="modal-header bg-success text-white">
                                                            <h6 class="modal-title fw-bold">
                                                                <?= svg_icon('arrow-down-left', 'me-2') ?>વસૂલાત સેટલમેન્ટ (Collection): <?= e($b['doc_no']) ?>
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
                                                                        <strong>✓ GST સોદો (બેંક આવક):</strong> આ વેચાણમાં GST હોવાથી રકમ નીચે દર્શાવેલ બેંક ખાતામાં જ જમા લેવાની રહેશે.
                                                                    </div>
                                                                </div>
                                                            <?php endif; ?>

                                                            <div class="p-2.5 bg-light rounded-3 mb-3 border">
                                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                                    <span>ગ્રાહક / પાર્ટી: <strong><?= e($b['party_name']) ?></strong></span>
                                                                    <span class="badge <?= $isUsdBill ? 'bg-success' : 'bg-primary' ?> px-2 py-1 font-mono">
                                                                        <?= $isUsdBill ? 'USD ($)' : 'INR (₹)' ?>
                                                                    </span>
                                                                </div>
                                                                <div>કુલ બાકી લેણું: 
                                                                    <?php if ($isUsdBill): ?>
                                                                        <strong class="text-success fs-5 font-mono">$ <?= number_format($nativeBal, 2) ?></strong>
                                                                        <small class="text-muted ms-1">(₹ <?= format_inr($b['balance']) ?> @ ₹<?= number_format($rate, 2) ?>)</small>
                                                                    <?php else: ?>
                                                                        <strong class="text-success fs-5 font-mono"><?= format_inr($b['balance']) ?></strong>
                                                                    <?php endif; ?>
                                                                </div>
                                                            </div>

                                                            <div class="mb-3">
                                                                <label class="form-label small fw-bold text-muted">જમા લેવાની રકમ (Collection Amt <?= $billCurr === 'USD' ? 'USD $' : 'INR ₹' ?>) *</label>
                                                                <input type="number" step="0.01" name="settle_amount" class="form-control fw-bold text-success font-mono" value="<?= $nativeBal ?>" max="<?= $nativeBal ?>" required>
                                                                <small class="text-muted">પૂરેપૂરી રકમ અથવા અંશતઃ (Partial) રકમ દાખલ કરો.</small>
                                                            </div>

                                                            <div class="mb-3">
                                                                <label class="form-label small fw-bold text-muted">જમા તારીખ (Received Date) *</label>
                                                                <input type="date" name="received_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                                                            </div>

                                                            <div class="mb-3">
                                                                <label class="form-label small fw-bold text-muted">
                                                                    <?= svg_icon('building-columns', 'text-success me-1') ?>કયા Bank / Cash ખાતામાં રકમ જમા થઈ? (માત્ર <span class="badge bg-success-subtle text-success"><?= $billCurr ?></span> ખાતાઓ) *
                                                                </label>
                                                                <select name="bank_account_id" class="form-select no-search fw-semibold" required>
                                                                    <?php if (empty($matchingAccounts)): ?>
                                                                        <option value="" disabled selected>⚠️ સિસ્ટમમાં કોઈ સક્રિય <?= $billCurr ?> બેંક/રોકડ ખાતું નથી!</option>
                                                                    <?php else: ?>
                                                                        <option value="">-- <?= $billCurr ?> ખાતું પસંદ કરો --</option>
                                                                        <?php foreach ($matchingAccounts as $acc): ?>
                                                                            <option value="<?= $acc['id'] ?>">
                                                                                <?= e($acc['account_name']) ?> (<?= $billCurr ?> - Bal: <?= ($billCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)
                                                                            </option>
                                                                        <?php endforeach; ?>
                                                                    <?php endif; ?>
                                                                </select>
                                                                <small class="text-muted">નિયમ મુજબ વેચાણ કલેક્શન માત્ર બિલના ચલણ (<?= $billCurr ?>) વાળા ખાતામાં જ જમા લઈ શકાશે.</small>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">રદ કરો</button>
                                                            <button type="submit" class="btn btn-success btn-sm fw-bold" <?= empty($matchingAccounts) ? 'disabled' : '' ?>>
                                                                <?= svg_icon('arrow-down-left', 'me-1') ?>રકમ જમા લો (Confirm Collection)
                                                            </button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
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

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
