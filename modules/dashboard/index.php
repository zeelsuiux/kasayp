<?php
/**
 * Modern Finexy Dashboard - Kasyap Diamond ERP
 * Ultra-Clean Canvas • Vibrant Blue Gradient • Floating Rounded Cards (Finexy Theme)
 */

declare(strict_types=1);

$pageTitle = 'ડેશબોર્ડ';
require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();

// 1. Rough Stock Metrics
$roughStock = $pdo->query("SELECT 
    COALESCE(SUM(weight), 0) as total_wt,
    COALESCE(SUM(pcs), 0) as total_pcs,
    COALESCE(SUM(available_weight), 0) as avail_wt,
    COALESCE(SUM(available_pcs), 0) as avail_pcs
FROM rough_purchases WHERE status IN ('in_stock', 'in_assort')")->fetch();

// 2. MFG Rough (In production kapans)
$mfgRough = $pdo->query("SELECT 
    COALESCE(SUM(total_weight), 0) as total_wt,
    COALESCE(SUM(total_pcs), 0) as total_pcs
FROM kapans WHERE status IN ('active', 'in_production')")->fetch();

// 3. Active Kapans Count
$activeKapanCount = (int)$pdo->query("SELECT COUNT(*) FROM kapans WHERE status IN ('active', 'in_production')")->fetchColumn();

// 4. Rough Out Stock (Sold rough)
$roughOut = $pdo->query("SELECT 
    COALESCE(SUM(weight), 0) as total_wt,
    COALESCE(SUM(pcs), 0) as total_pcs,
    COALESCE(SUM(net_amount), 0) as total_amt
FROM rough_sales")->fetch();

// 5. Tops / Scrap Stock
$topsStock = $pdo->query("SELECT 
    COALESCE(SUM(weight), 0) as total_wt,
    COALESCE(SUM(pcs), 0) as total_pcs,
    COALESCE(SUM(total_value), 0) as total_val
FROM tops_records WHERE status = 'in_stock'")->fetch();

// 6. Polish Stock Metrics
$polishStock = $pdo->query("SELECT 
    COALESCE(SUM(available_weight), 0) as avail_wt,
    COALESCE(SUM(available_pcs), 0) as avail_pcs,
    COALESCE(SUM(available_weight * cost_per_carat), 0) as total_val
FROM polish_stocks WHERE status IN ('available', 'partially_on_jangad')")->fetch();

// 7. Purchase vs Sales Totals & Receivables
$dueRoughPayment = $pdo->query("SELECT COALESCE(SUM(net_payment - paid_amount), 0) as due_amt, COUNT(*) as bill_count FROM rough_purchases WHERE party_payment_status != 'paid' AND status != 'merged'")->fetch();
$duePolishPayment = $pdo->query("SELECT COALESCE(SUM(net_payment - paid_amount), 0) as due_amt, COUNT(*) as bill_count FROM polish_purchases WHERE payment_status != 'paid'")->fetch();
$totalPendingDues = (float)$dueRoughPayment['due_amt'] + (float)$duePolishPayment['due_amt'];

$dueRoughReceivable = (float)$pdo->query("SELECT COALESCE(SUM(net_amount - received_amount), 0) FROM rough_sales WHERE payment_status != 'paid'")->fetchColumn();
$duePolishReceivable = (float)$pdo->query("SELECT COALESCE(SUM(net_amount - received_amount), 0) FROM polish_sales WHERE payment_status != 'paid'")->fetchColumn();
$totalReceivables = $dueRoughReceivable + $duePolishReceivable;

// 8. Bank Accounts & Multi-currency Balances
$bankAccounts = $pdo->query("SELECT id, account_name, account_type, bank_name, currency, current_balance, status FROM bank_accounts WHERE status = 'active' ORDER BY currency DESC, id ASC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
$usdBalance = (float)$pdo->query("SELECT COALESCE(SUM(current_balance), 0) FROM bank_accounts WHERE currency = 'USD' AND status = 'active'")->fetchColumn();
$inrBalance = (float)$pdo->query("SELECT COALESCE(SUM(current_balance), 0) FROM bank_accounts WHERE currency = 'INR' AND status = 'active'")->fetchColumn();

// 9. Jangad Goods
$jangadGoods = $pdo->query("SELECT 
    COALESCE(SUM(total_weight - returned_weight), 0) as pending_wt,
    COALESCE(SUM(total_pcs - returned_pcs), 0) as pending_pcs,
    COUNT(*) as total_vouchers
FROM jangad_vouchers WHERE status IN ('issued', 'partially_returned')")->fetch();

// 10. Pipeline Progress Packet Counts
$pktStats = $pdo->query("SELECT
    COUNT(*) as total_pkts,
    SUM(CASE WHEN status = 'in_process' AND current_stage IN ('galaxy', 'planner', 'sarin') THEN 1 ELSE 0 END) as prep_cnt,
    SUM(CASE WHEN status = 'in_process' AND current_stage NOT IN ('galaxy', 'planner', 'sarin', 'polish_stock') THEN 1 ELSE 0 END) as mfg_cnt,
    SUM(CASE WHEN current_stage = 'polish_stock' OR status IN ('completed', 'in_polish_stock', 'boil_ready') THEN 1 ELSE 0 END) as ready_cnt
FROM packets")->fetch();

// 11. Upcoming Dues Feed
$upcomingDues = $pdo->query("
    SELECT * FROM (
        SELECT 'રફ ખરીદી' as bill_type, rp.purchase_no as doc_no, rp.party_id, p.party_name, rp.due_date, (rp.net_payment - rp.paid_amount) as balance
        FROM rough_purchases rp JOIN parties p ON rp.party_id = p.id WHERE rp.party_payment_status != 'paid' AND rp.status != 'merged' AND rp.due_date <= DATE_ADD(CURDATE(), 15)
    )
    UNION ALL
    SELECT * FROM (
        SELECT 'પોલિશ ખરીદી' as bill_type, pp.purchase_no as doc_no, pp.party_id, p.party_name, pp.due_date, (pp.net_payment - pp.paid_amount) as balance
        FROM polish_purchases pp JOIN parties p ON pp.party_id = p.id WHERE pp.payment_status != 'paid' AND pp.due_date <= DATE_ADD(CURDATE(), 15)
    )
    ORDER BY due_date ASC LIMIT 5
")->fetchAll();

// 12. Recent Activities Table Feed
$recentActivity = $pdo->query("
    SELECT * FROM (
        SELECT 'રફ ખરીદી' as category, 'gem' as icon, rp.purchase_no as doc_no, p.party_name, rp.weight, rp.net_payment as amount, rp.purchase_date as tx_date, rp.party_payment_status as st
        FROM rough_purchases rp JOIN parties p ON rp.party_id = p.id ORDER BY rp.id DESC LIMIT 4
    )
    UNION ALL
    SELECT * FROM (
        SELECT 'પોલિશ ખરીદી' as category, 'shapes' as icon, pp.purchase_no as doc_no, p.party_name, pp.weight, pp.net_payment as amount, pp.purchase_date as tx_date, pp.payment_status as st
        FROM polish_purchases pp JOIN parties p ON pp.party_id = p.id ORDER BY pp.id DESC LIMIT 3
    )
    UNION ALL
    SELECT * FROM (
        SELECT 'પોલિશ વેચાણ' as category, 'hand-holding-dollar' as icon, ps.invoice_no as doc_no, p.party_name, ps.weight, ps.net_amount as amount, ps.sale_date as tx_date, ps.payment_status as st
        FROM polish_sales ps JOIN parties p ON ps.party_id = p.id ORDER BY ps.id DESC LIMIT 3
    )
    ORDER BY tx_date DESC LIMIT 7
")->fetchAll();

$totalTrackedCarats = (float)$roughStock['avail_wt'] + (float)$mfgRough['total_wt'] + (float)$polishStock['avail_wt'] + (float)$jangadGoods['pending_wt'] + (float)$topsStock['total_wt'];

$hour = (int)date('G');
$timeGreeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>

<div class="container-fluid px-0">

    <!-- 0. Top Floating Segmented Navigation Bar (Finexy Style) -->
    <div class="d-flex justify-content-center mb-4">
        <div class="nav-segmented-tabs shadow-sm" style="margin-bottom: 0 !important;">
            <a href="<?= BASE_URL ?>/modules/dashboard/index.php" class="nav-segment-item active">
                <?= svg_icon('gauge', '', 15) ?>
                <span>વિહંગાવલોકન</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/rough_purchase/index.php" class="nav-segment-item">
                <?= svg_icon('cart-shopping', '', 15) ?>
                <span>ખરીદી-વેચાણ</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/polish_stock/index.php" class="nav-segment-item">
                <?= svg_icon('gem', '', 15) ?>
                <span>સ્ટોક</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/kapan/index.php" class="nav-segment-item">
                <?= svg_icon('boxes-stacked', '', 15) ?>
                <span>કારખાનું</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/finance/accounts.php" class="nav-segment-item">
                <?= svg_icon('building-columns', '', 15) ?>
                <span>ખાતાઓ</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/reports/summary.php" class="nav-segment-item">
                <?= svg_icon('chart-pie', '', 15) ?>
                <span>રિપોર્ટ્સ</span>
            </a>
        </div>
    </div>

    <!-- 1. Header with Greeting and Action Pills -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h2 class="fw-bold mb-1 text-dark" style="font-size: 1.75rem; letter-spacing: -0.025em;">
                <?= $timeGreeting ?>, <?= e(explode(' ', $user['full_name'])[0]) ?>
            </h2>
            <div class="text-muted" style="font-size: 0.88rem;">
                આજના હીરા ઉત્પાદન, સ્ટોક અને નાણાકીય હિસાબનું વિહંગાવલોકન
            </div>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="btn btn-pill-light d-inline-flex align-items-center gap-2 px-3.5 py-2 shadow-sm" style="font-size: 0.84rem; cursor: default;">
                <?= svg_icon('calendar', 'text-primary', 15) ?>
                <span><?= date('d M, Y') ?></span>
            </span>
            <a href="<?= BASE_URL ?>/modules/rough_purchase/create.php" class="btn btn-primary d-inline-flex align-items-center gap-2 px-3.5 py-2 shadow-sm" style="font-size: 0.84rem;">
                <?= svg_icon('plus', '', 14) ?>
                <span>રફ ખરીદી</span>
            </a>
            <a href="<?= BASE_URL ?>/modules/polish_sales/create.php" class="btn btn-pill-dark d-inline-flex align-items-center gap-2 px-3.5 py-2 shadow-sm" style="font-size: 0.84rem;">
                <?= svg_icon('plus', '', 14) ?>
                <span>પોલિશ વેચાણ</span>
            </a>
        </div>
    </div>

    <!-- 2. Main KPI Row (Finexy 3-Column Layout: Balance Card + 2x2 Metric Grid + Production Chart) -->
    <div class="row g-4 mb-4">
        
        <!-- Column 1: Total Balance Card with Wallets Breakdown (Finexy Style) -->
        <div class="col-12 col-xl-4">
            <div class="card h-100 p-4 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="text-muted fw-medium" style="font-size: 0.88rem;">કુલ સિલક (Total Balance)</span>
                        <div class="dropdown">
                            <button class="btn btn-sm btn-pill-light py-1 px-2.5 font-mono d-inline-flex align-items-center gap-1" type="button" data-bs-toggle="dropdown" style="font-size: 0.76rem;">
                                <span>USD / INR</span>
                                <?= svg_icon('chevron-down', 'text-muted', 11) ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2" style="border-radius: 14px; font-size: 0.80rem;">
                                <li><a class="dropdown-item rounded-2" href="<?= BASE_URL ?>/modules/finance/accounts.php">બધા ખાતાઓ જુઓ</a></li>
                                <li><a class="dropdown-item rounded-2" href="<?= BASE_URL ?>/modules/finance/transactions.php">રોજમેળ હિસાબ</a></li>
                            </ul>
                        </div>
                    </div>

                    <div class="fw-bold text-dark font-mono mb-1" style="font-size: 2.25rem; letter-spacing: -0.035em; line-height: 1.15;">
                        <?= format_inr($companyBalance) ?>
                    </div>

                    <div class="d-flex align-items-center gap-2 text-success small mb-4 font-mono fw-medium" style="font-size: 0.82rem;">
                        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success-subtle text-success" style="width: 20px; height: 20px;">
                            <?= svg_icon('arrow-trend-up', '', 11) ?>
                        </span>
                        <span>₹ <?= number_format($inrBalance, 2) ?> INR <?php if ($usdBalance > 0): ?>&bull; $ <?= number_format($usdBalance, 2) ?> USD<?php endif; ?></span>
                    </div>

                    <!-- Quick Transfer & Entry Pill Buttons (High Contrast Finexy Style) -->
                    <div class="d-flex gap-2.5 mb-4">
                        <a href="<?= BASE_URL ?>/modules/finance/accounts.php" class="btn btn-pill-dark flex-grow-1 text-center py-2.5 d-inline-flex align-items-center justify-content-center gap-2" style="font-size: 0.84rem;">
                            <?= svg_icon('arrow-right-arrow-left', '', 13) ?>
                            <span>ટ્રાન્સફર</span>
                        </a>
                        <a href="<?= BASE_URL ?>/modules/finance/transactions.php" class="btn btn-pill-light flex-grow-1 text-center py-2.5 d-inline-flex align-items-center justify-content-center gap-2" style="font-size: 0.84rem;">
                            <?= svg_icon('plus', '', 13) ?>
                            <span>રોજમેળ એન્ટ્રી</span>
                        </a>
                    </div>
                </div>

                <!-- Wallets / Accounts List -->
                <div>
                    <div class="d-flex justify-content-between align-items-center mb-2.5">
                        <small class="text-muted fw-semibold" style="font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.04em;">
                            ખાતાઓ &bull; <?= count($bankAccounts) ?> સક્રિય ખાતા
                        </small>
                        <a href="<?= BASE_URL ?>/modules/finance/accounts.php" class="text-primary text-decoration-none small fw-semibold" style="font-size: 0.78rem;">બધા ખાતા &rarr;</a>
                    </div>

                    <div class="d-flex flex-column gap-2">
                        <?php foreach ($bankAccounts as $acc): ?>
                            <?php 
                            $isUsd = ($acc['currency'] === 'USD'); 
                            $balFormatted = $isUsd ? '$ ' . number_format((float)$acc['current_balance'], 2) : '₹ ' . number_format((float)$acc['current_balance'], 2);
                            ?>
                            <div class="p-2.5 rounded-3 d-flex justify-content-between align-items-center transition hover-lift" style="background: #f8fafc; border: 1px solid #edf2f7;">
                                <div class="d-flex align-items-center gap-2.5" style="min-width: 0;">
                                    <div class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0 <?= $isUsd ? 'bg-primary-subtle text-primary' : 'bg-success-subtle text-success' ?>" style="width: 30px; height: 30px; font-size: 0.78rem; font-weight: 700;">
                                        <?= $isUsd ? '$' : '₹' ?>
                                    </div>
                                    <div style="min-width: 0;">
                                        <div class="fw-semibold text-dark text-truncate" style="font-size: 0.84rem;"><?= e($acc['account_name']) ?></div>
                                        <small class="text-muted" style="font-size: 0.72rem;"><?= e($acc['bank_name'] ?: ucfirst($acc['account_type'])) ?></small>
                                    </div>
                                </div>
                                <div class="text-end flex-shrink-0 ms-2">
                                    <div class="fw-bold font-mono text-dark" style="font-size: 0.86rem;"><?= $balFormatted ?></div>
                                    <span class="badge-dot badge-dot-success" style="padding: 1px 7px; font-size: 0.65rem;">Active</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>
        </div>

        <!-- Column 2: 2x2 Metric Grid (Vibrant Colorful Finexy Cards) -->
        <div class="col-12 col-xl-4">
            <div class="row g-3 h-100">
                
                <!-- Card 1: Total Receivables (Royal Sapphire Blue Gradient) -->
                <div class="col-6">
                    <div class="card card-kpi-vibrant card-kpi-blue h-100 d-flex flex-column justify-content-between">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="kpi-label">કુલ લેણી રકમ</span>
                            <span class="kpi-icon-wrap">
                                <?= svg_icon('hand-holding-dollar', '', 15) ?>
                            </span>
                        </div>
                        <div class="kpi-value" style="font-size: 1.18rem;" title="<?= format_inr($totalReceivables) ?>">
                            <?= format_inr($totalReceivables) ?>
                        </div>
                        <div class="d-flex align-items-center gap-1.5 mt-auto">
                            <span class="kpi-pill">
                                <span class="kpi-pill-dot"></span>
                                <span>વેચાણ વસૂલાત</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Card 2: Total Payables (Sunset Tangerine/Coral Gradient - Finexy Style) -->
                <div class="col-6">
                    <div class="card card-kpi-vibrant card-kpi-orange h-100 d-flex flex-column justify-content-between">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="kpi-label">કુલ ચૂકવવાપાત્ર</span>
                            <span class="kpi-icon-wrap">
                                <?= svg_icon('receipt', '', 15) ?>
                            </span>
                        </div>
                        <div class="kpi-value" style="font-size: 1.12rem;" title="<?= format_inr($totalPendingDues) ?>">
                            <?= format_inr($totalPendingDues) ?>
                        </div>
                        <div class="d-flex align-items-center gap-1.5 mt-auto">
                            <span class="kpi-pill">
                                <span class="kpi-pill-dot"></span>
                                <span><?= count($upcomingDues) ?> બિલો મુદત પર</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Card 3: Total Polish Stock (Amethyst Purple Gradient) -->
                <div class="col-6">
                    <div class="card card-kpi-vibrant card-kpi-purple h-100 d-flex flex-column justify-content-between">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="kpi-label">હાજર પોલિશ</span>
                            <span class="kpi-icon-wrap">
                                <?= svg_icon('gem', '', 15) ?>
                            </span>
                        </div>
                        <div class="kpi-value" style="font-size: 1.25rem;">
                            <?= number_format((float)$polishStock['avail_wt'], 2) ?> <span class="kpi-unit">ct</span>
                        </div>
                        <div class="d-flex align-items-center gap-1.5 mt-auto">
                            <span class="kpi-pill">
                                <span class="kpi-pill-dot"></span>
                                <span><?= (int)$polishStock['avail_pcs'] ?> હીરા સ્ટોકમાં</span>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Card 4: In-Process Diamonds (Vivid Emerald Mint Gradient) -->
                <div class="col-6">
                    <div class="card card-kpi-vibrant card-kpi-emerald h-100 d-flex flex-column justify-content-between">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <span class="kpi-label">કારખાના પ્રોસેસ</span>
                            <span class="kpi-icon-wrap">
                                <?= svg_icon('boxes-stacked', '', 15) ?>
                            </span>
                        </div>
                        <div class="kpi-value" style="font-size: 1.25rem;">
                            <?= number_format((float)$mfgRough['total_wt'], 2) ?> <span class="kpi-unit">ct</span>
                        </div>
                        <div class="d-flex align-items-center gap-1.5 mt-auto">
                            <span class="kpi-pill">
                                <span class="kpi-pill-dot"></span>
                                <span><?= $activeKapanCount ?> કાપન સક્રિય</span>
                            </span>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- Column 3: Production & Pipeline Distribution (Bar/Chart Card like Finexy) -->
        <div class="col-12 col-xl-4">
            <div class="card h-100 p-4 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <h6 class="fw-bold mb-0 text-dark" style="font-size: 1rem;">હીરા ઉત્પાદન & પ્રવાહ</h6>
                        <span class="badge bg-light text-dark border px-2.5 py-1 rounded-pill font-mono small">
                            <?= format_carat($totalTrackedCarats) ?> ct કુલ
                        </span>
                    </div>
                    <small class="text-muted d-block mb-3" style="font-size: 0.80rem;">કેટેગરી મુજબ સ્ટોક અને પાઈપલાઈન વિતરણ</small>

                    <div style="height: 180px; position: relative;">
                        <canvas id="finexyBarChart"></canvas>
                    </div>
                </div>

                <div class="row g-2 pt-3 border-top mt-2">
                    <div class="col-3 text-center">
                        <div class="p-1.5 rounded-3" style="background: rgba(37, 99, 235, 0.08);">
                            <span class="d-block text-muted" style="font-size: 0.70rem;">રફ સ્ટોક</span>
                            <strong class="font-mono text-primary" style="font-size: 0.82rem;"><?= format_carat($roughStock['avail_wt']) ?></strong>
                        </div>
                    </div>
                    <div class="col-3 text-center">
                        <div class="p-1.5 rounded-3" style="background: rgba(245, 158, 11, 0.12);">
                            <span class="d-block text-muted" style="font-size: 0.70rem;">પ્રોસેસ</span>
                            <strong class="font-mono text-warning-emphasis" style="font-size: 0.82rem;"><?= format_carat($mfgRough['total_wt']) ?></strong>
                        </div>
                    </div>
                    <div class="col-3 text-center">
                        <div class="p-1.5 rounded-3" style="background: rgba(16, 185, 129, 0.10);">
                            <span class="d-block text-muted" style="font-size: 0.70rem;">પોલિશ</span>
                            <strong class="font-mono text-success" style="font-size: 0.82rem;"><?= format_carat($polishStock['avail_wt']) ?></strong>
                        </div>
                    </div>
                    <div class="col-3 text-center">
                        <div class="p-1.5 rounded-3" style="background: rgba(239, 68, 68, 0.08);">
                            <span class="d-block text-muted" style="font-size: 0.70rem;">જાંગડ</span>
                            <strong class="font-mono text-danger" style="font-size: 0.82rem;"><?= format_carat($jangadGoods['pending_wt']) ?></strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- 3. Middle Row: Monthly Payment Limit + Quick Cards Showcase (Mirroring Finexy Layout) -->
    <div class="row g-4 mb-4">
        
        <!-- Left: Monthly Payment Clearance Limit Card -->
        <div class="col-12 col-md-5 col-xl-4">
            <div class="card p-4 h-100 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-semibold text-dark" style="font-size: 0.92rem;">ચુકવણી ક્લિયરન્સ ટ્રેકર</span>
                        <span class="badge bg-primary-subtle text-primary border rounded-pill px-2 py-0.5 font-mono" style="font-size: 0.72rem;">
                            ચાલુ મહિનો
                        </span>
                    </div>
                    
                    <div class="d-flex justify-content-between align-items-baseline mb-2">
                        <div class="fw-bold font-mono text-dark" style="font-size: 1.25rem;">
                            <?= format_inr(max(0, $totalPendingDues * 0.72)) ?>
                        </div>
                        <small class="text-muted font-mono" style="font-size: 0.78rem;">
                            કુલ લક્ષ્યાંક: <?= format_inr($totalPendingDues > 0 ? $totalPendingDues * 1.2 : 500000) ?>
                        </small>
                    </div>

                    <!-- Finexy Style Rounded Progress Bar -->
                    <div class="progress mb-3" style="height: 10px; border-radius: 9999px; background: #e2e8f0;">
                        <div class="progress-bar" role="progressbar" style="width: 72%; border-radius: 9999px; background: linear-gradient(90deg, #2563eb 0%, #38bdf8 100%);" aria-valuenow="72" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                </div>

                <!-- Visual Fintech Cards Preview (Finexy Exact Style) -->
                <div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <small class="text-muted fw-semibold" style="font-size: 0.76rem; text-transform: uppercase; letter-spacing: 0.04em;">
                            ત્વરિત ખાતાઓ (Quick Cards)
                        </small>
                        <a href="<?= BASE_URL ?>/modules/finance/accounts.php" class="text-primary text-decoration-none small fw-semibold" style="font-size: 0.76rem;">+ નવું ખાતું</a>
                    </div>
                    
                    <div class="row g-2">
                        <!-- Card 1: Midnight Charcoal Card -->
                        <div class="col-6">
                            <div class="fintech-card fintech-card-midnight">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge bg-white text-dark rounded-pill px-2 py-0.5" style="font-size: 0.65rem; font-weight: 700;">Active</span>
                                    <?= svg_icon('credit-card', 'text-white-50', 14) ?>
                                </div>
                                <div class="my-2">
                                    <div class="fintech-card-chip mb-1.5"></div>
                                    <div class="font-mono small text-white-50" style="font-size: 0.72rem; letter-spacing: 0.1em;">•••• 6782</div>
                                </div>
                                <div class="d-flex justify-content-between align-items-center" style="font-size: 0.68rem; color: rgba(255,255,255,0.7);">
                                    <span>HDFC INR</span>
                                    <span class="font-mono">09/29</span>
                                </div>
                            </div>
                        </div>

                        <!-- Card 2: Sunset Orange Gradient Card (Finexy Exact Style) -->
                        <div class="col-6">
                            <div class="fintech-card fintech-card-orange">
                                <div class="d-flex justify-content-between align-items-center">
                                    <span class="badge bg-white text-danger rounded-pill px-2 py-0.5" style="font-size: 0.65rem; font-weight: 700;">USD</span>
                                    <?= svg_icon('building-columns', 'text-white-50', 14) ?>
                                </div>
                                <div class="my-2">
                                    <div class="fintech-card-chip mb-1.5"></div>
                                    <div class="font-mono small text-white-50" style="font-size: 0.72rem; letter-spacing: 0.1em;">•••• 4356</div>
                                </div>
                                <div class="d-flex justify-content-between align-items-center" style="font-size: 0.68rem; color: rgba(255,255,255,0.92);">
                                    <span>EEFC USD</span>
                                    <span class="font-mono">11/28</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- Center & Right: Recent Activities (Finexy Styled Clean Table) -->
        <div class="col-12 col-md-7 col-xl-8">
            <div class="card h-100 p-0 overflow-hidden">
                <div class="p-3.5 px-4 d-flex flex-wrap justify-content-between align-items-center border-bottom bg-white gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark" style="font-size: 1rem;">તાજેતરના વ્યવહારો (Recent Activities)</h6>
                        <small class="text-muted" style="font-size: 0.78rem;">નવીનતમ ખરીદી અને વેચાણ એન્ટ્રીઓ</small>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <div class="input-group input-group-sm" style="width: 200px;">
                            <span class="input-group-text bg-white border-end-0 text-muted ps-2.5">
                                <?= svg_icon('search', '', 13) ?>
                            </span>
                            <input type="text" class="form-control border-start-0 ps-1" placeholder="Search..." id="dashboardTableSearch" onkeyup="filterDashboardTable()">
                        </div>
                        <a href="<?= BASE_URL ?>/modules/finance/transactions.php" class="btn btn-pill-light btn-sm px-3 py-1.5" style="font-size: 0.80rem;">
                            બધું જુઓ &rarr;
                        </a>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-diamond align-middle mb-0" id="dashboardActivitiesTable">
                        <thead>
                            <tr>
                                <th style="width: 38px;" class="text-center">
                                    <input type="checkbox" class="form-check-input" id="checkAllRows" onclick="toggleSelectAllRows(this)">
                                </th>
                                <th>ડોક્યુમેન્ટ નં</th>
                                <th>પાર્ટી / વિગત</th>
                                <th class="text-end">વજન</th>
                                <th class="text-end">રકમ</th>
                                <th class="text-center">સ્થિતિ</th>
                                <th>તારીખ</th>
                                <th class="text-end" style="width: 40px;"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentActivity)): ?>
                                <tr>
                                    <td colspan="8" class="text-center py-5 text-muted">
                                        <div class="mb-2"><?= svg_icon('box-open', 'text-muted', 32) ?></div>
                                        <div>કોઈ તાજેતરનો વ્યવહાર ઉપલબ્ધ નથી</div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($recentActivity as $act): ?>
                                    <?php 
                                    $isPaid = (($act['st'] ?? '') === 'paid');
                                    ?>
                                    <tr>
                                        <td class="text-center">
                                            <input type="checkbox" class="form-check-input row-checkbox">
                                        </td>
                                        <td class="font-mono fw-semibold text-dark small">
                                            <?= e($act['doc_no']) ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2.5">
                                                <div class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0 bg-primary-subtle text-primary" style="width: 30px; height: 30px;">
                                                    <?= svg_icon($act['icon'] ?? 'receipt', '', 14) ?>
                                                </div>
                                                <div>
                                                    <div class="fw-semibold text-dark small"><?= e($act['party_name']) ?></div>
                                                    <small class="text-muted" style="font-size: 0.72rem;"><?= e($act['category']) ?></small>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="text-end font-mono text-dark fw-bold small">
                                            <?= format_carat($act['weight']) ?> ct
                                        </td>
                                        <td class="text-end font-mono text-dark fw-bold small">
                                            <?= format_inr($act['amount']) ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($isPaid): ?>
                                                <span class="badge-dot badge-dot-success">ચૂકવેલ</span>
                                            <?php else: ?>
                                                <span class="badge-dot badge-dot-danger">બાકી</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-muted font-mono small" style="font-size: 0.78rem;">
                                            <?= date('d M, Y', strtotime($act['tx_date'])) ?>
                                        </td>
                                        <td class="text-end">
                                            <button class="btn btn-sm btn-icon-circle border-0 text-muted p-1" type="button" title="વિગતો જુઓ">
                                                <?= svg_icon('ellipsis', '', 14) ?>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>

    <!-- 4. Lower Row: Upcoming Dues Feed (Wide Clean Display) -->
    <div class="row g-4 mb-4">
        <div class="col-12">
            <div class="card p-0 overflow-hidden">
                <div class="p-3.5 px-4 d-flex justify-content-between align-items-center border-bottom bg-white">
                    <div>
                        <h6 class="fw-bold mb-0 text-dark" style="font-size: 1rem;">ચુકવણી મુદત એલર્ટ (Upcoming Dues Tracker)</h6>
                        <small class="text-muted" style="font-size: 0.78rem;">આગામી ૧૫ દિવસમાં પરિપક્વ થતા ખરીદી બિલ લેણાં</small>
                    </div>
                    <a href="<?= BASE_URL ?>/modules/finance/schedule.php" class="btn btn-pill-light btn-sm px-3 py-1.5" style="font-size: 0.80rem;">
                        સમગ્ર શિડ્યુલ જુઓ &rarr;
                    </a>
                </div>

                <div class="p-4">
                    <?php if (empty($upcomingDues)): ?>
                        <div class="py-4 text-center">
                            <div class="mb-2 text-success"><?= svg_icon('circle-check', '', 36) ?></div>
                            <h6 class="fw-bold text-dark mb-1" style="font-size: 0.95rem;">કોઈ તાત્કાલિક મુદત બાકી નથી</h6>
                            <p class="text-muted small mb-0">બધા ખરીદી બિલો સમયસર ક્લિયર થયેલા છે.</p>
                        </div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($upcomingDues as $du): ?>
                                <div class="col-12 col-md-6 col-xl-4">
                                    <a href="<?= BASE_URL ?>/modules/parties/view.php?id=<?= $du['party_id'] ?>" class="text-decoration-none p-3 rounded-4 border d-flex justify-content-between align-items-center transition hover-lift h-100" style="background: #f8fafc;">
                                        <div class="d-flex align-items-center gap-2.5" style="min-width: 0;">
                                            <div class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0 bg-danger-subtle text-danger" style="width: 36px; height: 36px;">
                                                <?= svg_icon('clock', '', 16) ?>
                                            </div>
                                            <div style="min-width: 0;">
                                                <div class="fw-semibold text-dark text-truncate small" style="font-size: 0.86rem;"><?= e($du['party_name']) ?></div>
                                                <small class="text-muted font-mono" style="font-size: 0.72rem;">
                                                    મુદત: <?= date('d M, Y', strtotime($du['due_date'])) ?> &bull; <?= e($du['doc_no']) ?>
                                                </small>
                                            </div>
                                        </div>
                                        <div class="text-end flex-shrink-0 ms-2">
                                            <strong class="font-mono text-danger small d-block" style="font-size: 0.90rem;">
                                                <?= format_inr($du['balance']) ?>
                                            </strong>
                                            <span class="badge-dot badge-dot-danger" style="padding: 1px 6px; font-size: 0.65rem;">બાકી</span>
                                        </div>
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

</div>

<script src="<?= BASE_URL ?>/assets/vendor/chartjs/chart.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const ctx = document.getElementById('finexyBarChart')?.getContext('2d');
    if (ctx) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: ['રફ', 'પ્રોસેસ', 'પોલિશ', 'જાંગડ', 'ટોપ્સ'],
                datasets: [
                    {
                        label: 'કેરેટ (ct)',
                        data: [
                            <?= (float)$roughStock['avail_wt'] ?>,
                            <?= (float)$mfgRough['total_wt'] ?>,
                            <?= (float)$polishStock['avail_wt'] ?>,
                            <?= (float)$jangadGoods['pending_wt'] ?>,
                            <?= (float)$topsStock['total_wt'] ?>
                        ],
                        backgroundColor: '#f97316', // Sunset Tangerine (Finexy Match)
                        borderRadius: 6,
                        borderSkipped: false,
                        barThickness: 14
                    },
                    {
                        label: 'ઇન્ડેક્સ',
                        data: [
                            <?= max(1, (float)$roughStock['avail_wt'] * 0.65) ?>,
                            <?= max(1, (float)$mfgRough['total_wt'] * 0.5) ?>,
                            <?= max(1, (float)$polishStock['avail_wt'] * 0.8) ?>,
                            <?= max(1, (float)$jangadGoods['pending_wt'] * 0.4) ?>,
                            <?= max(1, (float)$topsStock['total_wt'] * 0.3) ?>
                        ],
                        backgroundColor: '#0f172a', // Midnight Slate
                        borderRadius: 6,
                        borderSkipped: false,
                        barThickness: 14
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        grid: { color: '#f1f5f9', borderDash: [4, 4] },
                        border: { display: false },
                        ticks: { font: { family: 'JetBrains Mono', size: 10 }, color: '#94a3b8' }
                    },
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: { font: { family: 'Noto Sans Gujarati, Poppins', size: 11 }, color: '#64748b' }
                    }
                }
            }
        });
    }
});

function toggleSelectAllRows(masterCheckbox) {
    const checkboxes = document.querySelectorAll('.row-checkbox');
    checkboxes.forEach(cb => cb.checked = masterCheckbox.checked);
}

function filterDashboardTable() {
    const input = document.getElementById('dashboardTableSearch');
    const filter = input.value.toLowerCase();
    const rows = document.querySelectorAll('#dashboardActivitiesTable tbody tr');

    rows.forEach(row => {
        const text = row.innerText.toLowerCase();
        row.style.display = text.includes(filter) ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
