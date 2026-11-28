<?php
/**
 * Polish Hub (પોલિશ વેપાર & સ્ટોક મેનેજમેન્ટ) - Unified Purchases, Sales & Completed Stock
 * Kasyap Diamond ERP - Surat & Mumbai
 * Executive AeuxGlobal / Donezo Design
 */

declare(strict_types=1);

$rawTab = trim((string)($_GET['tab'] ?? 'gia_stock'));

// Legacy / alias tab mapping
$tabAliases = [
    'purchase'        => 'gia_purchase',
    'sell'            => 'gia_sell',
    'gia'             => 'gia_stock',
    'parcel'          => 'parcel_stock',
    'stock'           => 'gia_stock',
    'sell_memo'       => 'sell_jangad',
    'gia_memo'        => 'gia_jangad',
    'memo'            => 'sell_jangad',
];
$tab = $tabAliases[$rawTab] ?? $rawTab;

if (!in_array($tab, ['gia_stock', 'parcel_stock', 'sell_jangad', 'gia_jangad', 'gia_purchase', 'parcel_purchase', 'gia_sell', 'parcel_sell'], true)) {
    $tab = 'gia_stock';
}

$section = trim((string)($_GET['section'] ?? ''));
if ($section === 'parcel') {
    $isPolishParcel = true;
    $isPolishGia = false;
} elseif ($section === 'gia') {
    $isPolishGia = true;
    $isPolishParcel = false;
} else {
    if (in_array($tab, ['parcel_stock', 'parcel_purchase', 'parcel_sell'], true)) {
        $section = 'parcel';
        $isPolishParcel = true;
        $isPolishGia = false;
    } else {
        $section = 'gia';
        $isPolishGia = true;
        $isPolishParcel = false;
    }
}

require_once __DIR__ . '/../../includes/helpers.php';

// Time Period & Date Range Filter: Current Financial Year ('fy'), Month, Today, Custom, or All History ('all')
$period   = trim((string)($_GET['period'] ?? 'fy'));
$fromDate = !empty($_GET['from_date']) ? trim((string)$_GET['from_date']) : null;
$toDate   = !empty($_GET['to_date']) ? trim((string)$_GET['to_date']) : null;
$pInfo    = get_filter_period_dates($period, $fromDate, $toDate);
$period   = $pInfo['period'];
$purDateFrom = $pInfo['from_date'];
$purDateTo   = $pInfo['to_date'];
$fyLabel     = $pInfo['fy_label'];

$locationFilter = trim((string)($_GET['location'] ?? '')); // 'Surat', 'Mumbai', or ''

$pageTitle = match($tab) {
    'gia_stock'       => '💎 GIA સ્ટોક',
    'parcel_stock'    => '📦 Parcel સ્ટોક',
    'sell_jangad'     => '🤝 Sell જાંગડ',
    'gia_jangad'      => '🔬 GIA જાંગડ',
    'gia_purchase'    => '💎 GIA ખરીદી',
    'parcel_purchase' => '📦 Parcel ખરીદી',
    'gia_sell'        => '💎 GIA વેચાણ',
    'parcel_sell'     => '📦 Parcel વેચાણ',
};

require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();

// Sync any finished manufacturing packets into polish_stocks
sync_all_completed_packets_to_polish_stock();

$isConsolidated = false;
$scJoinP_pp   = "";
$scJoinB_pp   = "";
$scJoinP_ps   = "";
$scJoinB_ps   = "";
$scJoinStk_ps = "";
$scShape_pp   = "";
$scShape_ps   = "";
$scKapan_stk  = "";
$scPur_stk    = "";
$scPty_stk    = "";
$scPkt_stk    = "";
$scSa_col     = "";
$scSa_join    = "";

// ─────────────────────────────────────────────────────────────────
// LIVE AGGREGATES: RESPECTING FINANCIAL YEAR, CUSTOM DATES & ALL HISTORY
// ─────────────────────────────────────────────────────────────────
$purDateSql = "";
$purParams = [];
if ($purDateFrom && $purDateTo) {
    $purDateSql = " AND purchase_date BETWEEN ? AND ?";
    $purParams = [$purDateFrom, $purDateTo];
}

$saleDateSql = "";
$saleParams = [];
if ($purDateFrom && $purDateTo) {
    $saleDateSql = " AND ps.sale_date BETWEEN ? AND ?";
    $saleParams = [$purDateFrom, $purDateTo];
}

$periodParams = ['period' => $period] + ($period === 'custom' && $purDateFrom && $purDateTo ? ['from_date' => $purDateFrom, 'to_date' => $purDateTo] : []) + (!empty($section) ? ['section' => $section] : []);
$periodQueryStr = '&' . http_build_query($periodParams);

// 1. GIA Purchases
$giaPurStmt = $pdo->prepare("
    SELECT 
        COUNT(*) as bills,
        COALESCE(SUM(pcs), 0) as pcs,
        COALESCE(SUM(weight), 0) as weight,
        COALESCE(SUM(net_payment), 0) as total_amount
    FROM polish_purchases
    WHERE (stock_type = 'gia_single' OR (gia_number IS NOT NULL AND gia_number != ''))
    $purDateSql
");
$giaPurStmt->execute($purParams);
$giaPurStats = $giaPurStmt->fetch(PDO::FETCH_ASSOC);

// 2. Parcel Purchases
$parcelPurStmt = $pdo->prepare("
    SELECT 
        COUNT(*) as bills,
        COALESCE(SUM(pcs), 0) as pcs,
        COALESCE(SUM(weight), 0) as weight,
        COALESCE(SUM(net_payment), 0) as total_amount
    FROM polish_purchases
    WHERE (stock_type = 'parcel' OR (stock_type != 'gia_single' AND (gia_number IS NULL OR gia_number = '')))
    $purDateSql
");
$parcelPurStmt->execute($purParams);
$parcelPurStats = $parcelPurStmt->fetch(PDO::FETCH_ASSOC);

// 3. GIA Sales
$giaSaleStmt = $pdo->prepare("
    SELECT 
        COUNT(ps.id) as bills,
        COALESCE(SUM(ps.pcs), 0) as pcs,
        COALESCE(SUM(ps.weight), 0) as weight,
        COALESCE(SUM(ps.net_amount), 0) as total_amount
    FROM polish_sales ps
    JOIN polish_stocks stk ON ps.polish_stock_id = stk.id $scJoinStk_ps
    WHERE (stk.stock_type = 'gia_single' OR (stk.gia_number IS NOT NULL AND stk.gia_number != ''))
    $saleDateSql
");
$giaSaleStmt->execute($saleParams);
$giaSaleStats = $giaSaleStmt->fetch(PDO::FETCH_ASSOC);

// 4. Parcel Sales
$parcelSaleStmt = $pdo->prepare("
    SELECT 
        COUNT(ps.id) as bills,
        COALESCE(SUM(ps.pcs), 0) as pcs,
        COALESCE(SUM(ps.weight), 0) as weight,
        COALESCE(SUM(ps.net_amount), 0) as total_amount
    FROM polish_sales ps
    JOIN polish_stocks stk ON ps.polish_stock_id = stk.id $scJoinStk_ps
    WHERE (stk.stock_type = 'parcel' OR (stk.stock_type != 'gia_single' AND (stk.gia_number IS NULL OR stk.gia_number = '')))
    $saleDateSql
");
$parcelSaleStmt->execute($saleParams);
$parcelSaleStats = $parcelSaleStmt->fetch(PDO::FETCH_ASSOC);

// 5. GIA Stock Aggregates (Available / હાજર સ્ટોક)
$giaStockAgg = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type = 'gia_single' OR (gia_number IS NOT NULL AND gia_number != ''))
")->fetch(PDO::FETCH_ASSOC);

// GIA Stock by Location (Surat vs Mumbai)
$giaSuratStock = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type = 'gia_single' OR (gia_number IS NOT NULL AND gia_number != ''))
      AND (current_location LIKE '%Surat%' OR current_location IS NULL OR current_location = '' OR current_location = 'Vault')
")->fetch(PDO::FETCH_ASSOC);

$giaMumbaiStock = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type = 'gia_single' OR (gia_number IS NOT NULL AND gia_number != ''))
      AND current_location LIKE '%Mumbai%'
")->fetch(PDO::FETCH_ASSOC);

// 6. PARCEL Stock Aggregates (Available / હાજર સ્ટોક)
$parcelStockAgg = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type != 'gia_single' AND (gia_number IS NULL OR gia_number = ''))
")->fetch(PDO::FETCH_ASSOC);

// Parcel Stock by Location (Surat vs Mumbai)
$parcelSuratStock = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type != 'gia_single' AND (gia_number IS NULL OR gia_number = ''))
      AND (current_location LIKE '%Surat%' OR current_location IS NULL OR current_location = '' OR current_location = 'Vault')
")->fetch(PDO::FETCH_ASSOC);

$parcelMumbaiStock = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * sale_price_per_carat), 0) as total_val
    FROM polish_stocks 
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (stock_type != 'gia_single' AND (gia_number IS NULL OR gia_number = ''))
      AND current_location LIKE '%Mumbai%'
")->fetch(PDO::FETCH_ASSOC);

$totGiaPurWeight     = (float)($giaPurStats['weight'] ?? 0);
$totGiaPurPcs        = (int)($giaPurStats['pcs'] ?? 0);
$totGiaPurBills      = (int)($giaPurStats['bills'] ?? 0);
$totGiaPurAmount     = (float)($giaPurStats['total_amount'] ?? 0);

$totParcelPurWeight  = (float)($parcelPurStats['weight'] ?? 0);
$totParcelPurPcs     = (int)($parcelPurStats['pcs'] ?? 0);
$totParcelPurBills   = (int)($parcelPurStats['bills'] ?? 0);
$totParcelPurAmount  = (float)($parcelPurStats['total_amount'] ?? 0);

$totGiaSaleWeight    = (float)($giaSaleStats['weight'] ?? 0);
$totGiaSalePcs       = (int)($giaSaleStats['pcs'] ?? 0);
$totGiaSaleBills     = (int)($giaSaleStats['bills'] ?? 0);
$totGiaSaleAmount    = (float)($giaSaleStats['total_amount'] ?? 0);

$totParcelSaleWeight = (float)($parcelSaleStats['weight'] ?? 0);
$totParcelSalePcs    = (int)($parcelSaleStats['pcs'] ?? 0);
$totParcelSaleBills  = (int)($parcelSaleStats['bills'] ?? 0);
$totParcelSaleAmount = (float)($parcelSaleStats['total_amount'] ?? 0);

$totGiaWeight        = (float)($giaStockAgg['weight'] ?? 0);
$totGiaPcs           = (int)($giaStockAgg['pcs'] ?? 0);
$totGiaLots          = (int)($giaStockAgg['cnt'] ?? 0);
$totGiaStockVal      = (float)($giaStockAgg['total_val'] ?? 0);

$totParcelWeight     = (float)($parcelStockAgg['weight'] ?? 0);
$totParcelPcs        = (int)($parcelStockAgg['pcs'] ?? 0);
$totParcelLots       = (int)($parcelStockAgg['cnt'] ?? 0);
$totParcelStockVal   = (float)($parcelStockAgg['total_val'] ?? 0);

// 7. Sell mate gayelo Jangad Stock (memo_broker, memo_party)
$sellJangadAgg = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(GREATEST(0, total_pcs - COALESCE(sold_pcs, 0) - COALESCE(returned_pcs, 0))), 0) as pending_pcs,
        COALESCE(SUM(GREATEST(0, total_weight - COALESCE(sold_weight, 0) - COALESCE(returned_weight, 0) - COALESCE(total_tops_weight, 0))), 0) as pending_weight
    FROM jangad_vouchers 
    WHERE voucher_type = 'issue' 
      AND category IN ('memo_broker', 'memo_party')
      AND status IN ('issued', 'partially_returned')
")->fetch(PDO::FETCH_ASSOC);

// 8. GIA ma gayelo Jangad Stock (lab_gia)
$giaJangadAgg = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(GREATEST(0, total_pcs - COALESCE(sold_pcs, 0) - COALESCE(returned_pcs, 0))), 0) as pending_pcs,
        COALESCE(SUM(GREATEST(0, total_weight - COALESCE(sold_weight, 0) - COALESCE(returned_weight, 0) - COALESCE(total_tops_weight, 0))), 0) as pending_weight
    FROM jangad_vouchers 
    WHERE voucher_type = 'issue' 
      AND category = 'lab_gia'
      AND status IN ('issued', 'partially_returned')
")->fetch(PDO::FETCH_ASSOC);

$totSellJangadWeight   = (float)($sellJangadAgg['pending_weight'] ?? 0);
$totSellJangadPcs      = (int)($sellJangadAgg['pending_pcs'] ?? 0);
$totSellJangadVouchers = (int)($sellJangadAgg['cnt'] ?? 0);

$totGiaJangadWeight    = (float)($giaJangadAgg['pending_weight'] ?? 0);
$totGiaJangadPcs       = (int)($giaJangadAgg['pending_pcs'] ?? 0);
$totGiaJangadVouchers  = (int)($giaJangadAgg['cnt'] ?? 0);

// 9. Mfg Polish Aggregates & Net Calculation (Mfg Polish - GIA Certification Jangad)
$mfgPolishAgg = $pdo->query("
    SELECT 
        COUNT(*) as cnt,
        COALESCE(SUM(available_pcs), 0) as pcs,
        COALESCE(SUM(available_weight), 0) as weight,
        COALESCE(SUM(available_weight * cost_per_carat), 0) as total_val
    FROM polish_stocks
    WHERE status IN ('available', 'partially_on_jangad', 'in_stock')
      AND available_weight > 0
      AND (source_type = 'mfg' OR kapan_id IS NOT NULL)
")->fetch(PDO::FETCH_ASSOC);

$kapanPolishAgg = $pdo->query("
    SELECT 
        COALESCE(SUM(total_polish_weight), 0) as total_mfg_weight,
        COALESCE(SUM(total_polish_pcs), 0) as total_mfg_pcs
    FROM kapans
")->fetch(PDO::FETCH_ASSOC);

$totMfgPolishWeight = (float)($mfgPolishAgg['weight'] ?? 0);
$totMfgPolishPcs    = (int)($mfgPolishAgg['pcs'] ?? 0);
$totMfgPolishLots   = (int)($mfgPolishAgg['cnt'] ?? 0);
$totMfgPolishVal    = (float)($mfgPolishAgg['total_val'] ?? 0);

if ($totMfgPolishWeight <= 0 && (float)($kapanPolishAgg['total_mfg_weight'] ?? 0) > 0) {
    $totMfgPolishWeight = (float)$kapanPolishAgg['total_mfg_weight'];
    $totMfgPolishPcs    = (int)$kapanPolishAgg['total_mfg_pcs'];
}

$mfgMinusGiaWeight  = max(0.000, $totMfgPolishWeight - $totGiaJangadWeight);

// Search & Filter
$search = trim((string)($_GET['search'] ?? ''));
$sourceFilter = trim((string)($_GET['source'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$standDollarFilter = trim((string)($_GET['stand_dollar'] ?? ''));
$kapanFilter  = (int)($_GET['kapan_id'] ?? 0);
$shapeFilter  = trim((string)($_GET['shape'] ?? ''));
$kapansList   = [];

if (in_array($tab, ['gia_stock', 'parcel_stock'], true)) {
    $kapansList = $pdo->query("
        SELECT DISTINCT k.id, k.kapan_code, k.kapan_name
        FROM polish_stocks ps
        JOIN kapans k ON ps.kapan_id = k.id
        ORDER BY k.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// ─────────────────────────────────────────────────────────────────
// DATA QUERIES PER ACTIVE TAB
// ─────────────────────────────────────────────────────────────────
if ($tab === 'gia_purchase') {
    $sql = "SELECT pp.*, p.party_name, b.party_name as broker_name
            FROM polish_purchases pp
            JOIN parties p ON pp.party_id = p.id $scJoinP_pp
            LEFT JOIN parties b ON pp.broker_id = b.id $scJoinB_pp
            WHERE (pp.stock_type = 'gia_single' OR (pp.gia_number IS NOT NULL AND pp.gia_number != ''))";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND pp.purchase_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (pp.purchase_no LIKE ? OR p.party_name LIKE ? OR pp.gia_number LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND pp.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((pp.payment_currency = 'USD' OR COALESCE(pp.dollar_per_carat, 0) > 0) AND COALESCE(pp.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((pp.payment_currency = 'USD' OR COALESCE(pp.dollar_per_carat, 0) > 0) AND COALESCE(pp.dollar_rate, 0) <= 0)";
    }
    $sql .= " ORDER BY pp.purchase_date DESC, pp.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allGiaPurchases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allGiaPurchases), 25);
    $giaPurchases = array_slice($allGiaPurchases, $pagData['offset'], $pagData['per_page']);

} elseif ($tab === 'parcel_purchase') {
    $sql = "SELECT pp.*, p.party_name, b.party_name as broker_name,
                   (SELECT COUNT(*) FROM polish_parcel_shapes WHERE transaction_type = 'purchase' AND transaction_id = pp.id $scShape_pp) as shape_count
            FROM polish_purchases pp
            JOIN parties p ON pp.party_id = p.id $scJoinP_pp
            LEFT JOIN parties b ON pp.broker_id = b.id $scJoinB_pp
            WHERE (pp.stock_type = 'parcel' OR (pp.stock_type != 'gia_single' AND (pp.gia_number IS NULL OR pp.gia_number = '')))";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND pp.purchase_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (pp.purchase_no LIKE ? OR p.party_name LIKE ? OR pp.shape LIKE ? OR pp.color_tag LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND pp.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((pp.payment_currency = 'USD' OR COALESCE(pp.dollar_per_carat, 0) > 0) AND COALESCE(pp.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((pp.payment_currency = 'USD' OR COALESCE(pp.dollar_per_carat, 0) > 0) AND COALESCE(pp.dollar_rate, 0) <= 0)";
    }
    $sql .= " ORDER BY pp.purchase_date DESC, pp.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allParcelPurchases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allParcelPurchases), 25);
    $parcelPurchases = array_slice($allParcelPurchases, $pagData['offset'], $pagData['per_page']);

} elseif ($tab === 'gia_sell') {
    $sql = "SELECT ps.*, p.party_name, b.party_name as broker_name,
                   stk.packet_no, stk.shape, stk.gia_number, stk.color, stk.clarity, stk.cut
            FROM polish_sales ps
            JOIN parties p ON ps.party_id = p.id $scJoinP_ps
            LEFT JOIN parties b ON ps.broker_id = b.id $scJoinB_ps
            JOIN polish_stocks stk ON ps.polish_stock_id = stk.id $scJoinStk_ps
            WHERE (stk.stock_type = 'gia_single' OR (stk.gia_number IS NOT NULL AND stk.gia_number != ''))";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND ps.sale_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (ps.invoice_no LIKE ? OR p.party_name LIKE ? OR stk.gia_number LIKE ? OR stk.packet_no LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND ps.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((ps.payment_currency = 'USD' OR COALESCE(ps.dollar_per_carat, 0) > 0) AND COALESCE(ps.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((ps.payment_currency = 'USD' OR COALESCE(ps.dollar_per_carat, 0) > 0) AND COALESCE(ps.dollar_rate, 0) <= 0)";
    }
    $sql .= " ORDER BY ps.sale_date DESC, ps.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allGiaSales = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allGiaSales), 25);
    $giaSales = array_slice($allGiaSales, $pagData['offset'], $pagData['per_page']);

} elseif ($tab === 'parcel_sell') {
    $sql = "SELECT ps.*, p.party_name, b.party_name as broker_name,
                   stk.packet_no, stk.shape, stk.color_tag, stk.clarity_tag,
                   (SELECT COUNT(*) FROM polish_parcel_shapes WHERE transaction_type = 'sale' AND transaction_id = ps.id $scShape_ps) as shape_count
            FROM polish_sales ps
            JOIN parties p ON ps.party_id = p.id $scJoinP_ps
            LEFT JOIN parties b ON ps.broker_id = b.id $scJoinB_ps
            JOIN polish_stocks stk ON ps.polish_stock_id = stk.id $scJoinStk_ps
            WHERE (stk.stock_type = 'parcel' OR (stk.stock_type != 'gia_single' AND (stk.gia_number IS NULL OR stk.gia_number = '')))";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND ps.sale_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (ps.invoice_no LIKE ? OR p.party_name LIKE ? OR stk.packet_no LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND ps.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((ps.payment_currency = 'USD' OR COALESCE(ps.dollar_per_carat, 0) > 0) AND COALESCE(ps.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((ps.payment_currency = 'USD' OR COALESCE(ps.dollar_per_carat, 0) > 0) AND COALESCE(ps.dollar_rate, 0) <= 0)";
    }
    $sql .= " ORDER BY ps.sale_date DESC, ps.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allParcelSales = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allParcelSales), 25);
    $parcelSales = array_slice($allParcelSales, $pagData['offset'], $pagData['per_page']);

} elseif ($tab === 'sell_jangad') {
    $sql = "SELECT jv.*, p.party_name, p.city, b.party_name as broker_name
            FROM jangad_vouchers jv
            JOIN parties p ON jv.party_id = p.id
            LEFT JOIN parties b ON jv.broker_id = b.id
            WHERE jv.voucher_type = 'issue'
              AND jv.category IN ('memo_broker', 'memo_party')";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND jv.issue_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (jv.jangad_no LIKE ? OR p.party_name LIKE ? OR b.party_name LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND jv.status = ?";
        $params[] = $statusFilter;
    }
    $sql .= " ORDER BY jv.issue_date DESC, jv.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allSellJangad = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allSellJangad), 25);
    $sellJangadVouchers = array_slice($allSellJangad, $pagData['offset'], $pagData['per_page']);

} elseif ($tab === 'gia_jangad') {
    $sql = "SELECT jv.*, p.party_name, p.city, b.party_name as broker_name
            FROM jangad_vouchers jv
            JOIN parties p ON jv.party_id = p.id
            LEFT JOIN parties b ON jv.broker_id = b.id
            WHERE jv.voucher_type = 'issue'
              AND jv.category = 'lab_gia'";
    $params = [];
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND jv.issue_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    if (!empty($search)) {
        $sql .= " AND (jv.jangad_no LIKE ? OR p.party_name LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND jv.status = ?";
        $params[] = $statusFilter;
    }
    $sql .= " ORDER BY jv.issue_date DESC, jv.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allGiaJangad = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allGiaJangad), 25);
    $giaJangadVouchers = array_slice($allGiaJangad, $pagData['offset'], $pagData['per_page']);

} else {
    // TAB === 'gia_stock' OR 'parcel_stock'
    $sql = "SELECT ps.*, k.kapan_code, k.kapan_name, pp.purchase_no, pp.purchase_date, pp.place as pur_place, pty.party_name,
                   b.party_name as broker_name, pp.due_days as pp_due_days, pp.due_date as pp_due_date,
                   pp.chukvya_date as pp_chukvya_date, pp.brokerage_chukvya_date as pp_brokerage_chukvya_date,
                   pp.ac_percent as pp_ac_percent, pp.brokerage_amount as pp_brokerage_amount,
                   pp.gst_amount as pp_gst_amount, pp.ac_gst_amount as pp_ac_gst_amount,
                   pp.other_expense as pp_other_expense, pp.net_payment as pp_net_payment,
                   pp.payment_currency as pp_payment_currency, pp.dollar_per_carat as pp_dollar_per_carat,
                   pp.dollar_rate as pp_dollar_rate, pp.price_per_carat_inr as pp_price_per_carat_inr,
                   pp.payment_amount as pp_payment_amount, pp.color_description as pp_color_description,
                   pkt.id as linked_packet_id, pkt.barcode as linked_barcode,
                   (SELECT COUNT(*) FROM packets WHERE polish_stock_id = ps.id) as mfg_packets_count,
                   COALESCE(sa.sold_pcs, 0) as s_pcs,
                   COALESCE(sa.sold_weight, 0.000) as s_weight,
                   COALESCE(sa.sold_amount, 0.00) as s_amount
            FROM polish_stocks ps
            LEFT JOIN kapans k ON ps.kapan_id = k.id $scKapan_stk
            LEFT JOIN polish_purchases pp ON ps.polish_purchase_id = pp.id $scPur_stk
            LEFT JOIN parties pty ON pp.party_id = pty.id $scPty_stk
            LEFT JOIN parties b ON pp.broker_id = b.id
            LEFT JOIN packets pkt ON pkt.polish_stock_id = ps.id $scPkt_stk
            LEFT JOIN (
                SELECT polish_stock_id $scSa_col,
                       SUM(pcs) as sold_pcs,
                       SUM(weight) as sold_weight,
                       SUM(payment_amount) as sold_amount
                FROM polish_sales
                GROUP BY polish_stock_id $scSa_col
            ) sa ON sa.polish_stock_id = ps.id $scSa_join
            WHERE 1=1";
    $params = [];

    if ($tab === 'gia_stock') {
        $sql .= " AND (ps.stock_type = 'gia_single' OR (ps.gia_number IS NOT NULL AND ps.gia_number != ''))";
    } else {
        $sql .= " AND (ps.stock_type = 'parcel' OR (ps.stock_type != 'gia_single' AND (ps.gia_number IS NULL OR ps.gia_number = '')))";
        if ($sourceFilter === 'mfg') {
            $sql .= " AND (ps.source_type = 'mfg' OR ps.kapan_id IS NOT NULL)";
        }
    }

    // Default to Showing Available Stock (હાજર સ્ટોક)
    if (!empty($statusFilter)) {
        $sql .= " AND ps.status = ?";
        $params[] = $statusFilter;
    } else {
        $sql .= " AND ps.status IN ('available', 'partially_on_jangad', 'in_stock') AND ps.available_weight > 0";
    }

    // Surat vs Mumbai Location Filter
    if ($locationFilter === 'Surat') {
        $sql .= " AND (ps.current_location LIKE '%Surat%' OR ps.current_location IS NULL OR ps.current_location = '' OR ps.current_location = 'Vault')";
    } elseif ($locationFilter === 'Mumbai') {
        $sql .= " AND ps.current_location LIKE '%Mumbai%'";
    }

    if (!empty($search)) {
        $sql .= " AND (ps.packet_no LIKE ? OR ps.gia_number LIKE ? OR ps.shape LIKE ? OR k.kapan_code LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term, $term]);
    }
    if ($kapanFilter > 0) {
        $sql .= " AND ps.kapan_id = ?";
        $params[] = $kapanFilter;
    }
    $sql .= " ORDER BY ps.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allPolishStocks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagData = get_pagination_data(count($allPolishStocks), 25);
    $polishStocks = array_slice($allPolishStocks, $pagData['offset'], $pagData['per_page']);
}

// 26 Master Columns Registry for Polish Parcel Purchase & Polish Parcel Stock
$masterPolishColumns = [
    'serial_no'             => ['label' => 'Sr No',                 'gu' => 'ક્રમ નં.',           'align' => 'text-center', 'cat' => 'ઓળખ'],
    'purchase_no'           => ['label' => 'PURCHASE NO',           'gu' => 'ખરીદી નં.',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'purchase_date'         => ['label' => 'PURCHASE DATE',         'gu' => 'ખરીદી તારીખ',        'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'packet_no'             => ['label' => 'PACKET NO',             'gu' => 'પેકેટ નં.',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'pc'                    => ['label' => 'PC',                    'gu' => 'નંગ (Pcs)',         'align' => 'text-center', 'cat' => 'જથ્થો'],
    'weight'                => ['label' => 'WEIGHT',                'gu' => 'વજન (Ct)',          'align' => 'text-end',    'cat' => 'જથ્થો'],
    'price'                 => ['label' => 'PRICE',                 'gu' => 'ભાવ / Ct',          'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'less'                  => ['label' => 'LESS',                  'gu' => 'લેસ (%)',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'payment'               => ['label' => 'PAYMENT',               'gu' => 'ચુકવણી (Payment)',   'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'brokerage'             => ['label' => 'BROKERAGE',             'gu' => 'દલાલી રકમ',         'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'gst'                   => ['label' => 'GST',                   'gu' => 'GST રકમ',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'other_expense'         => ['label' => 'OTHER EXPNESE',         'gu' => 'અન્ય ખર્ચ',         'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'net_payment'           => ['label' => 'NET PAYMENT',           'gu' => 'નેટ રકમ',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'broker_name'           => ['label' => 'BROKER NAME',           'gu' => 'દલાલનું નામ',       'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'party_name'            => ['label' => 'PARTY NAME',            'gu' => 'પાર્ટીનું નામ',     'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'due_days'              => ['label' => 'DUE DAYS',              'gu' => 'મુદ્દત (દિવસ)',     'align' => 'text-center', 'cat' => 'તારીખ & મુદત'],
    'due_date'              => ['label' => 'DUE DATE',              'gu' => 'પાકતી તારીખ',        'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'paid_date'             => ['label' => 'PAID DATE',             'gu' => 'ચૂકવ્યા તારીખ',      'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'brokerage_paid_date'   => ['label' => 'BROKERAGE PAID DATE',    'gu' => 'દલાલી ચૂકવ્યા તા.',  'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'color_tag'             => ['label' => 'COLOR TAG',             'gu' => 'કલર ટેગ',           'align' => 'text-nowrap', 'cat' => 'કલર'],
    'color_description'     => ['label' => 'COLOR DISCRIPTION',     'gu' => 'કલર વિગત',         'align' => 'text-start',  'cat' => 'કલર'],
    'destination'           => ['label' => 'Destination',           'gu' => 'ડેસ્ટિનેશન',        'align' => 'text-start',  'cat' => 'સ્થાન'],
    'safe'                  => ['label' => 'SAFE',                  'gu' => 'SAFE',              'align' => 'text-center', 'cat' => 'સ્થાન'],
    'dabba'                 => ['label' => 'DABBA',                 'gu' => 'DABBA',             'align' => 'text-center', 'cat' => 'સ્થાન'],
    'visionary_price'       => ['label' => 'VISIONARY PRICE',       'gu' => 'વિઝનરી ભાવ/Ct',     'align' => 'text-end',    'cat' => 'વિઝનરી રેટ'],
    'total_visionary_price' => ['label' => 'TOTAL VISIONARY PRICE', 'gu' => 'કુલ વિઝનરી રકમ',   'align' => 'text-end',    'cat' => 'વિઝનરી રેટ'],
];

if (!function_exists('render_polish_parcel_cell')) {
function render_polish_parcel_cell(string $col, array $row, string $tabType, int $srNo): string {
    switch ($col) {
        case 'serial_no':
            return '<td data-col="serial_no" class="text-center font-mono text-muted small">' . $srNo . '</td>';

        case 'purchase_no':
            $ind = render_stand_dollar_indicator($row);
            if ($tabType === 'parcel_purchase') {
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/polish_purchase/edit.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a></td>';
            } else { // parcel_stock
                if (!empty($row['purchase_no'])) {
                    return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/polish_purchase/edit.php?id=' . ($row['polish_purchase_id'] ?? '') . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a></td>';
                } elseif (!empty($row['kapan_code'])) {
                    return '<td data-col="purchase_no" class="font-mono text-muted text-nowrap">Kapan #' . e($row['kapan_code']) . '</td>';
                } else {
                    return '<td data-col="purchase_no" class="text-muted text-center">—</td>';
                }
            }

        case 'purchase_date':
            $date = $row['purchase_date'] ?? $row['created_at'] ?? null;
            return '<td data-col="purchase_date" class="text-nowrap font-mono small">' . (!empty($date) ? format_date($date) : '—') . '</td>';

        case 'packet_no':
            if ($tabType === 'parcel_purchase') {
                $pkt = $row['stock_id_custom'] ?: $row['purchase_no'];
                return '<td data-col="packet_no" class="font-mono text-dark fw-semibold text-nowrap">' . e((string)$pkt) . '</td>';
            } else {
                $mfgCount = (int)($row['mfg_packets_count'] ?? 0);
                $stkId = (int)($row['id'] ?? 0);
                $lotNo = e((string)$row['packet_no']);
                $html = '<td data-col="packet_no" class="font-mono fw-bold text-nowrap">';
                $html .= '<a href="javascript:void(0)" onclick="openPolishLotDiamondsModal(' . $stkId . ', \'' . $lotNo . '\')" class="text-primary text-decoration-none d-inline-flex align-items-center gap-1" title="આ લોટના બધા હીરા જુઓ">';
                $html .= svg_icon('gem', 'text-primary', 12) . '<span>' . $lotNo . '</span>';
                $html .= '</a>';
                if ($mfgCount > 0) {
                    $html .= '<span class="badge bg-purple-subtle text-purple border ms-1 font-mono" style="font-size:0.68rem;" title="' . $mfgCount . ' ઉત્પાદન હીરા">' . $mfgCount . ' Pcs</span>';
                }
                $html .= '</td>';
                return $html;
            }

        case 'pc':
            if ($tabType === 'parcel_purchase') {
                return '<td data-col="pc" class="text-center font-mono fw-bold text-dark">' . number_format((int)$row['pcs']) . '</td>';
            }
            $availPcs = (int)($row['available_pcs'] ?? 0);
            $totPcs = (int)($row['total_pcs'] ?? 0);
            $soldPcs = (int)($row['s_pcs'] ?? max(0, $totPcs - $availPcs));
            $html = '<td data-col="pc" class="text-center font-mono fw-bold text-dark">';
            $html .= '<span class="fs-6">' . number_format($availPcs) . '</span>';
            if ($totPcs > 0 && ($soldPcs > 0 || $totPcs != $availPcs)) {
                $html .= '<div class="small text-muted font-mono" style="font-size:0.72rem;">કુલ: ' . $totPcs . ' | <span class="text-danger fw-semibold">વેચાયા: ' . $soldPcs . '</span></div>';
            } elseif ($totPcs > 0) {
                $html .= '<div class="small text-muted font-mono" style="font-size:0.72rem;">કુલ: ' . $totPcs . '</div>';
            }
            $html .= '</td>';
            return $html;

        case 'weight':
            if ($tabType === 'parcel_purchase') {
                return '<td data-col="weight" class="text-end font-mono fw-bold text-dark">' . format_carat((float)$row['weight']) . '</td>';
            }
            $availWt = (float)($row['available_weight'] ?? 0);
            $totWt = (float)($row['total_weight'] ?? 0);
            $soldWt = (float)($row['s_weight'] ?? max(0.0, round($totWt - $availWt, 3)));
            $totPcs = (int)($row['total_pcs'] ?? 0);
            $avgSize = ($totPcs > 0 && $totWt > 0) ? round($totWt / $totPcs, 3) : 0.0;

            $html = '<td data-col="weight" class="text-end font-mono fw-bold text-dark">';
            $html .= '<span class="fs-6">' . format_carat($availWt) . '</span>';
            $metaParts = [];
            if ($avgSize > 0) {
                $metaParts[] = 'Avg: ' . number_format($avgSize, 3) . ' ct';
            }
            if ($soldWt > 0) {
                $metaParts[] = '<span class="text-danger">વેચાયા: ' . format_carat($soldWt) . '</span>';
            }
            if (!empty($metaParts)) {
                $html .= '<div class="small text-muted font-mono" style="font-size:0.72rem;">' . implode(' | ', $metaParts) . '</div>';
            }
            $html .= '</td>';
            return $html;

        case 'price':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                $usd = (float)($row['dollar_per_carat'] ?? $row['pp_dollar_per_carat'] ?? 0);
                return '<td data-col="price" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ભાવ દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usd, 2) . '</span></td>';
            } else {
                $rate = (float)($row['price_per_carat_inr'] ?? ($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0)));
                $vis = (float)($row['visionary_price'] ?? 0);
                $html = '<td data-col="price" class="text-end font-mono">';
                $html .= '<span class="font-mono text-dark fw-semibold">' . format_inr($rate) . '</span>';
                if ($vis > 0) {
                    $html .= '<div class="small font-mono text-purple" style="font-size:0.70rem;" title="વિઝનરી ભાવ">વિઝનરી: ' . format_inr($vis) . '</div>';
                }
                $html .= '</td>';
                return $html;
            }

        case 'less':
            $ac = (float)($row['ac_percent'] ?? $row['pp_ac_percent'] ?? 0);
            return '<td data-col="less" class="text-end font-mono">' . ($ac > 0 ? number_format($ac, 2) . '%' : '<span class="text-muted">—</span>') . '</td>';

        case 'payment':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                $usdRate = (float)($row['dollar_per_carat'] ?? $row['pp_dollar_per_carat'] ?? 0);
                $wt = (float)($row['weight'] ?? $row['available_weight'] ?? 0);
                $usdVal = $usdRate * $wt;
                return '<td data-col="payment" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ચુકવણી દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usdVal, 2) . ' <small class="text-muted">(દર બાકી)</small></span></td>';
            } else {
                $pay = (float)($row['payment_amount'] ?? $row['pp_payment_amount'] ?? (($row['price_per_carat_inr'] ?? ($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0))) * ($row['weight'] ?? $row['available_weight'] ?? 0)));
                return '<td data-col="payment" class="text-end font-mono"><span class="font-mono text-dark fw-bold">' . format_inr($pay) . '</span></td>';
            }

        case 'brokerage':
            $brk = (float)($row['brokerage_amount'] ?? $row['pp_brokerage_amount'] ?? 0);
            return '<td data-col="brokerage" class="text-end font-mono">' . ($brk > 0 ? format_inr($brk) : '<span class="text-muted">—</span>') . '</td>';

        case 'gst':
            $gst = (float)($row['gst_amount'] ?? $row['ac_gst_amount'] ?? $row['pp_gst_amount'] ?? $row['pp_ac_gst_amount'] ?? 0);
            return '<td data-col="gst" class="text-end font-mono">' . ($gst > 0 ? format_inr($gst) : '<span class="text-muted">—</span>') . '</td>';

        case 'other_expense':
            $oth = (float)($row['other_expense'] ?? $row['pp_other_expense'] ?? 0);
            return '<td data-col="other_expense" class="text-end font-mono">' . ($oth > 0 ? format_inr($oth) : '<span class="text-muted">—</span>') . '</td>';

        case 'net_payment':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                return '<td data-col="net_payment" class="text-end font-mono"><span class="text-muted small">દર બાકી</span></td>';
            } else {
                $net = (float)($row['net_payment'] ?? $row['pp_net_payment'] ?? 0);
                if ($net <= 0 && $tabType === 'parcel_stock') {
                    $rate = (float)($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0));
                    $net = round(((float)($row['available_weight'] ?? 0)) * $rate, 2);
                }
                return '<td data-col="net_payment" class="text-end font-mono fw-bold text-success">' . format_inr($net) . '</td>';
            }

        case 'broker_name':
            $b = $row['broker_name'] ?? '—';
            return '<td data-col="broker_name" class="text-muted text-nowrap">' . e((string)$b) . '</td>';

        case 'party_name':
            $p = $row['party_name'] ?? '—';
            return '<td data-col="party_name" class="fw-semibold text-dark text-nowrap">' . e((string)$p) . '</td>';

        case 'due_days':
            $dd = (int)($row['due_days'] ?? $row['pp_due_days'] ?? 0);
            return '<td data-col="due_days" class="text-center font-mono">' . ($dd > 0 ? $dd . ' d' : '<span class="text-muted">—</span>') . '</td>';

        case 'due_date':
            $ddate = $row['due_date'] ?? $row['pp_due_date'] ?? null;
            return '<td data-col="due_date" class="font-mono text-nowrap small">' . (!empty($ddate) ? format_date($ddate) : '<span class="text-muted">—</span>') . '</td>';

        case 'paid_date':
            $pDate = $row['chukvya_date'] ?? $row['pp_chukvya_date'] ?? null;
            return '<td data-col="paid_date" class="font-mono text-nowrap small">' . (!empty($pDate) ? format_date($pDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'brokerage_paid_date':
            $bpDate = $row['brokerage_chukvya_date'] ?? $row['pp_brokerage_chukvya_date'] ?? null;
            return '<td data-col="brokerage_paid_date" class="font-mono text-nowrap small">' . (!empty($bpDate) ? format_date($bpDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'color_tag':
            $ct = $row['color_tag'] ?? '';
            return '<td data-col="color_tag" class="text-nowrap">' . (!empty($ct) ? '<span class="badge bg-secondary-subtle text-dark border px-2 py-1">' . e($ct) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'color_description':
            $cd = $row['color_description'] ?? $row['pp_color_description'] ?? $row['color'] ?? $row['detail'] ?? '';
            return '<td data-col="color_description" class="small text-truncate" style="max-width: 170px;" title="' . e($cd) . '">' . (!empty($cd) ? e($cd) : '<span class="text-muted">—</span>') . '</td>';

        case 'destination':
            $dest = $row['destination'] ?? $row['place'] ?? $row['current_location'] ?? '—';
            return '<td data-col="destination" class="small text-muted">' . e((string)$dest) . '</td>';

        case 'safe':
            $safe = $row['safe'] ?? '';
            return '<td data-col="safe" class="text-center font-mono">' . (!empty($safe) ? '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">' . e($safe) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'dabba':
            $dabba = $row['dabba'] ?? '';
            return '<td data-col="dabba" class="text-center font-mono">' . (!empty($dabba) ? '<span class="badge bg-light text-dark border">' . e($dabba) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'visionary_price':
            $visPrice = (float)($row['visionary_price'] ?? 0);
            return '<td data-col="visionary_price" class="text-end font-mono fw-semibold text-primary">' . ($visPrice > 0 ? format_inr($visPrice) : '<span class="text-muted">—</span>') . '</td>';

        case 'total_visionary_price':
            $visPrice = (float)($row['visionary_price'] ?? 0);
            $totVis = (float)($row['total_visionary_price'] ?? 0);
            if ($totVis <= 0 && $visPrice > 0) {
                $wt = (float)($row['weight'] ?? $row['available_weight'] ?? 0);
                $totVis = $visPrice * $wt;
            }
            return '<td data-col="total_visionary_price" class="text-end font-mono fw-bold text-primary">' . ($totVis > 0 ? format_inr($totVis) : '<span class="text-muted">—</span>') . '</td>';

        default:
            return '<td data-col="' . e($col) . '">—</td>';
    }
}
}

// 36 Master Columns Registry for Polish GIA Purchase & Polish GIA Stock
$masterPolishGiaColumns = [
    'serial_no'             => ['label' => 'Sr No',                 'gu' => 'ક્રમ નં.',           'align' => 'text-center', 'cat' => 'ઓળખ'],
    'purchase_no'           => ['label' => 'PURCHASE NO',           'gu' => 'ખરીદી નં.',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'packet_no'             => ['label' => 'PACKET NO',             'gu' => 'પેકેટ નં.',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'destination'           => ['label' => 'DESTINATION',           'gu' => 'ડેસ્ટિનેશન',        'align' => 'text-start',  'cat' => 'સ્થાન'],
    'safe'                  => ['label' => 'SAFE',                  'gu' => 'SAFE',              'align' => 'text-center', 'cat' => 'સ્થાન'],
    'dabba'                 => ['label' => 'DABBA',                 'gu' => 'DABBA',             'align' => 'text-center', 'cat' => 'સ્થાન'],
    'weight'                => ['label' => 'WEIGHT',                'gu' => 'વજન (Ct)',          'align' => 'text-end',    'cat' => 'જથ્થો'],
    'shape'                 => ['label' => 'SHAPE',                 'gu' => 'શેપ (Shape)',       'align' => 'text-start',  'cat' => 'ડાયમંડ 4Cs'],
    'price'                 => ['label' => 'PRICE',                 'gu' => 'ભાવ / Ct',          'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'less'                  => ['label' => 'LESS',                  'gu' => 'લેસ (%)',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'payment'               => ['label' => 'PAYMENT',               'gu' => 'ચુકવણી (Payment)',   'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'brokerage'             => ['label' => 'BROKERAGE',             'gu' => 'દલાલી રકમ',         'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'gst'                   => ['label' => 'GST',                   'gu' => 'GST રકમ',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'other_expense'         => ['label' => 'EXTRA EXPENSE',         'gu' => 'અન્ય ખર્ચ',         'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'net_payment'           => ['label' => 'NET PAYMENT',           'gu' => 'નેટ રકમ',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'party_name'            => ['label' => 'PARTY NAME',            'gu' => 'પાર્ટીનું નામ',     'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'broker_name'           => ['label' => 'BROKER NAME',           'gu' => 'દલાલનું નામ',       'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'due_days'              => ['label' => 'DUE DAYS',              'gu' => 'મુદ્દત (દિવસ)',     'align' => 'text-center', 'cat' => 'તારીખ & મુદત'],
    'due_date'              => ['label' => 'DUE DATE',              'gu' => 'પાકતી તારીખ',        'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'paid_date'             => ['label' => 'PAID DATE',             'gu' => 'ચૂકવ્યા તારીખ',      'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'brokerage_paid_date'   => ['label' => 'BROKERAGE PAID DATE',    'gu' => 'દલાલી ચૂકવ્યા તા.',  'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'color_tag'             => ['label' => 'COLOR TAG',             'gu' => 'કલર ટેગ',           'align' => 'text-nowrap', 'cat' => 'કલર'],
    'color_description'     => ['label' => 'COLOR DISCRIPTION',     'gu' => 'કલર વિગત',         'align' => 'text-start',  'cat' => 'કલર'],
    'clarity'               => ['label' => 'CLAIRTY',               'gu' => 'ક્લેરિટી',          'align' => 'text-center', 'cat' => 'ડાયમંડ 4Cs'],
    'polish'                => ['label' => 'POLISH',                'gu' => 'પોલિશ (Pol)',       'align' => 'text-center', 'cat' => 'કટ & ફિનિશ'],
    'symmetry'              => ['label' => 'SYMETTERY',             'gu' => 'સિમેટ્રી (Sym)',     'align' => 'text-center', 'cat' => 'કટ & ફિનિશ'],
    'fluorescence'          => ['label' => 'FLORO',                 'gu' => 'ફ્લોરોસેન્સ (Floro)', 'align' => 'text-center', 'cat' => 'કટ & ફિનિશ'],
    'key_symbols'           => ['label' => 'KEY TO SYMBOL',         'gu' => 'Key to Symbols',    'align' => 'text-start',  'cat' => 'વિગત'],
    'length_mm'             => ['label' => 'LENGTH',                'gu' => 'લંબાઈ (L mm)',      'align' => 'text-end',    'cat' => 'માપ (Measurements)'],
    'width_mm'              => ['label' => 'WIDTH',                 'gu' => 'પહોળાઈ (W mm)',     'align' => 'text-end',    'cat' => 'માપ (Measurements)'],
    'depth_mm'              => ['label' => 'DEPTH',                 'gu' => 'ઊંડાઈ (D mm)',      'align' => 'text-end',    'cat' => 'માપ (Measurements)'],
    'ratio'                 => ['label' => 'RATIO',                 'gu' => 'રેશિયો (Ratio)',    'align' => 'text-end',    'cat' => 'માપ (Measurements)'],
    'depth_pct'             => ['label' => 'DEPTH %',               'gu' => 'ડેપ્થ %',           'align' => 'text-end',    'cat' => 'માપ (Measurements)'],
    'gia_number'            => ['label' => 'GIA NO',                'gu' => 'GIA રિપોર્ટ નં.',   'align' => 'text-nowrap', 'cat' => 'ઓળખ'],
    'details'               => ['label' => 'DETAILS',               'gu' => 'વિગત (Details)',   'align' => 'text-start',  'cat' => 'વિગત'],
    'visionary_price'       => ['label' => 'visionary price',       'gu' => 'વિઝનરી ભાવ/Ct',     'align' => 'text-end',    'cat' => 'વિઝનરી રેટ'],
];

if (!function_exists('render_polish_gia_cell')) {
function render_polish_gia_cell(string $col, array $row, string $tabType, int $srNo): string {
    switch ($col) {
        case 'serial_no':
            return '<td data-col="serial_no" class="text-center font-mono text-muted small">' . $srNo . '</td>';

        case 'purchase_no':
            $ind = render_stand_dollar_indicator($row);
            if ($tabType === 'gia_purchase') {
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/polish_purchase/edit.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a></td>';
            } else { // gia_stock
                if (!empty($row['purchase_no'])) {
                    return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/polish_purchase/edit.php?id=' . ($row['polish_purchase_id'] ?? '') . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a></td>';
                } elseif (!empty($row['kapan_code'])) {
                    return '<td data-col="purchase_no" class="font-mono text-muted text-nowrap">Kapan #' . e($row['kapan_code']) . '</td>';
                } else {
                    return '<td data-col="purchase_no" class="font-mono text-muted text-nowrap">—</td>';
                }
            }

        case 'packet_no':
            if ($tabType === 'gia_purchase') {
                $pkt = !empty($row['stock_id_custom']) ? $row['stock_id_custom'] : ('#' . $row['id']);
                return '<td data-col="packet_no" class="font-mono fw-bold text-nowrap">' . e((string)$pkt) . '</td>';
            } else {
                return '<td data-col="packet_no" class="font-mono fw-bold text-nowrap"><span class="d-inline-flex align-items-center gap-1">' . svg_icon('gem', 'text-warning', 13) . '<span>' . e((string)$row['packet_no']) . '</span></span></td>';
            }

        case 'destination':
            $dest = !empty($row['destination']) ? $row['destination'] : (!empty($row['current_location']) ? $row['current_location'] : ($row['place'] ?? $row['pur_place'] ?? '—'));
            return '<td data-col="destination" class="text-start font-mono small text-truncate" style="max-width:130px;" title="' . e($dest) . '">' . e($dest) . '</td>';

        case 'safe':
            $safe = !empty($row['safe']) ? $row['safe'] : '—';
            return '<td data-col="safe" class="text-center font-mono small text-truncate" style="max-width:90px;" title="' . e($safe) . '">' . e($safe) . '</td>';

        case 'dabba':
            $dabba = !empty($row['dabba']) ? $row['dabba'] : '—';
            return '<td data-col="dabba" class="text-center font-mono small text-truncate" style="max-width:90px;" title="' . e($dabba) . '">' . e($dabba) . '</td>';

        case 'weight':
            $wt = ($tabType === 'gia_purchase') ? (float)$row['weight'] : (float)($row['available_weight'] ?? $row['total_weight'] ?? $row['weight'] ?? 0);
            return '<td data-col="weight" class="text-end font-mono fw-bold text-primary">' . format_carat($wt) . '</td>';

        case 'shape':
            $shape = !empty($row['shape']) ? $row['shape'] : 'Round';
            return '<td data-col="shape" class="text-start font-mono fw-semibold text-dark text-nowrap">' . e($shape) . '</td>';

        case 'price':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                $usd = (float)($row['dollar_per_carat'] ?? $row['pp_dollar_per_carat'] ?? 0);
                return '<td data-col="price" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ભાવ દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usd, 2) . '</span></td>';
            } else {
                $rate = (float)($row['price_per_carat_inr'] ?? ($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0)));
                return '<td data-col="price" class="text-end font-mono"><span class="font-mono text-dark fw-semibold">' . format_inr($rate) . '</span></td>';
            }

        case 'less':
            $ac = (float)($row['ac_percent'] ?? $row['pp_ac_percent'] ?? 0);
            return '<td data-col="less" class="text-end font-mono">' . ($ac > 0 ? number_format($ac, 2) . '%' : '<span class="text-muted">—</span>') . '</td>';

        case 'payment':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                $usdRate = (float)($row['dollar_per_carat'] ?? $row['pp_dollar_per_carat'] ?? 0);
                $wt = (float)($row['weight'] ?? $row['available_weight'] ?? 0);
                $usdVal = $usdRate * $wt;
                return '<td data-col="payment" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ચુકવણી દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usdVal, 2) . ' <small class="text-muted">(દર બાકી)</small></span></td>';
            } else {
                $pay = (float)($row['payment_amount'] ?? $row['pp_payment_amount'] ?? 0);
                if ($pay <= 0 && $tabType === 'gia_stock') {
                    $rate = (float)($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0));
                    $wt = (float)($row['available_weight'] ?? $row['total_weight'] ?? 0);
                    $pay = $rate * $wt;
                }
                return '<td data-col="payment" class="text-end font-mono font-mono text-dark">' . format_inr($pay) . '</td>';
            }

        case 'brokerage':
            $brk = (float)($row['brokerage_amount'] ?? $row['pp_brokerage_amount'] ?? 0);
            return '<td data-col="brokerage" class="text-end font-mono">' . ($brk > 0 ? format_inr($brk) : '<span class="text-muted">—</span>') . '</td>';

        case 'gst':
            $gst = (float)($row['gst_amount'] ?? $row['pp_gst_amount'] ?? $row['ac_gst_amount'] ?? $row['pp_ac_gst_amount'] ?? 0);
            return '<td data-col="gst" class="text-end font-mono">' . ($gst > 0 ? format_inr($gst) : '<span class="text-muted">—</span>') . '</td>';

        case 'other_expense':
            $exp = (float)($row['other_expense'] ?? $row['pp_other_expense'] ?? 0);
            return '<td data-col="other_expense" class="text-end font-mono">' . ($exp > 0 ? format_inr($exp) : '<span class="text-muted">—</span>') . '</td>';

        case 'net_payment':
            if (is_stand_dollar($row) || (!empty($row['pp_dollar_per_carat']) && (float)$row['pp_dollar_per_carat'] > 0 && (float)($row['pp_dollar_rate'] ?? 0) <= 0)) {
                return '<td data-col="net_payment" class="text-end font-mono"><span class="text-muted small">દર બાકી</span></td>';
            } else {
                $net = (float)($row['net_payment'] ?? $row['pp_net_payment'] ?? 0);
                if ($net <= 0 && $tabType === 'gia_stock') {
                    $rate = (float)($row['sale_price_per_carat'] > 0 ? $row['sale_price_per_carat'] : ($row['cost_per_carat'] ?? 0));
                    $wt = (float)($row['available_weight'] ?? $row['total_weight'] ?? 0);
                    $net = $rate * $wt;
                }
                return '<td data-col="net_payment" class="text-end font-mono fw-bold text-dark">' . format_inr($net) . '</td>';
            }

        case 'party_name':
            $pty = $row['party_name'] ?? '—';
            return '<td data-col="party_name" class="text-start fw-semibold text-dark text-truncate" style="max-width:140px;" title="' . e($pty) . '">' . e($pty) . '</td>';

        case 'broker_name':
            $brkName = $row['broker_name'] ?? '—';
            return '<td data-col="broker_name" class="text-start text-muted small text-truncate" style="max-width:130px;" title="' . e($brkName) . '">' . e($brkName) . '</td>';

        case 'due_days':
            $days = $row['due_days'] ?? $row['pp_due_days'] ?? '';
            return '<td data-col="due_days" class="text-center font-mono small">' . ($days !== '' && $days !== null ? (int)$days : '—') . '</td>';

        case 'due_date':
            $dDate = $row['due_date'] ?? $row['pp_due_date'] ?? '';
            return '<td data-col="due_date" class="font-mono small text-nowrap">' . (!empty($dDate) ? format_date($dDate) : '—') . '</td>';

        case 'paid_date':
            $pDate = $row['chukvya_date'] ?? $row['pp_chukvya_date'] ?? '';
            return '<td data-col="paid_date" class="font-mono small text-nowrap">' . (!empty($pDate) ? format_date($pDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'brokerage_paid_date':
            $bpDate = $row['brokerage_chukvya_date'] ?? $row['pp_brokerage_chukvya_date'] ?? '';
            return '<td data-col="brokerage_paid_date" class="font-mono small text-nowrap">' . (!empty($bpDate) ? format_date($bpDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'color_tag':
            $colTag = $row['color_tag'] ?? '';
            if (!empty($colTag)) {
                return '<td data-col="color_tag" class="text-nowrap"><span class="badge bg-secondary-subtle text-secondary border font-mono small px-2 py-0.5">' . e($colTag) . '</span></td>';
            }
            return '<td data-col="color_tag" class="text-muted font-mono small">—</td>';

        case 'color_description':
            $desc = $row['color_description'] ?? $row['pp_color_description'] ?? '';
            return '<td data-col="color_description" class="text-start small text-truncate" style="max-width:140px;" title="' . e($desc) . '">' . (!empty($desc) ? e($desc) : '<span class="text-muted">—</span>') . '</td>';

        case 'clarity':
            $clarity = $row['clarity'] ?? '';
            return '<td data-col="clarity" class="text-center font-mono small">' . (!empty($clarity) ? '<span class="badge bg-light text-dark border">' . e($clarity) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'polish':
            $pol = $row['polish'] ?? '';
            return '<td data-col="polish" class="text-center font-mono small">' . (!empty($pol) ? e($pol) : '<span class="text-muted">—</span>') . '</td>';

        case 'symmetry':
            $sym = $row['symmetry'] ?? '';
            return '<td data-col="symmetry" class="text-center font-mono small">' . (!empty($sym) ? e($sym) : '<span class="text-muted">—</span>') . '</td>';

        case 'fluorescence':
            $floro = $row['fluorescence'] ?? '';
            return '<td data-col="fluorescence" class="text-center font-mono small">' . (!empty($floro) ? e($floro) : '<span class="text-muted">—</span>') . '</td>';

        case 'key_symbols':
            $ks = $row['key_symbols'] ?? '';
            return '<td data-col="key_symbols" class="text-start font-mono small text-muted text-truncate" style="max-width:130px;" title="' . e($ks) . '">' . (!empty($ks) ? e($ks) : '<span class="text-muted">—</span>') . '</td>';

        case 'length_mm':
            $val = !empty($row['length_mm']) ? number_format((float)$row['length_mm'], 2) : '';
            return '<td data-col="length_mm" class="text-end font-mono small">' . ($val !== '' ? $val : '<span class="text-muted">—</span>') . '</td>';

        case 'width_mm':
            $val = !empty($row['width_mm']) ? number_format((float)$row['width_mm'], 2) : '';
            return '<td data-col="width_mm" class="text-end font-mono small">' . ($val !== '' ? $val : '<span class="text-muted">—</span>') . '</td>';

        case 'depth_mm':
            $val = !empty($row['depth_mm']) ? number_format((float)$row['depth_mm'], 2) : '';
            return '<td data-col="depth_mm" class="text-end font-mono small">' . ($val !== '' ? $val : '<span class="text-muted">—</span>') . '</td>';

        case 'ratio':
            $val = !empty($row['ratio']) ? number_format((float)$row['ratio'], 2) : '';
            return '<td data-col="ratio" class="text-end font-mono small">' . ($val !== '' ? $val : '<span class="text-muted">—</span>') . '</td>';

        case 'depth_pct':
            $val = !empty($row['depth_pct']) ? number_format((float)$row['depth_pct'], 2) . '%' : '';
            return '<td data-col="depth_pct" class="text-end font-mono small">' . ($val !== '' ? $val : '<span class="text-muted">—</span>') . '</td>';

        case 'gia_number':
            $gia = $row['gia_number'] ?? '';
            if (!empty($gia)) {
                return '<td data-col="gia_number" class="text-nowrap font-mono"><span class="badge bg-warning-subtle text-dark border px-2 py-0.5">' . svg_icon('certificate', 'text-warning me-1', 11) . e($gia) . '</span></td>';
            }
            return '<td data-col="gia_number" class="text-muted font-mono small">—</td>';

        case 'details':
            $det = $row['detail'] ?? $row['notes'] ?? '';
            return '<td data-col="details" class="text-start small text-truncate" style="max-width:130px;" title="' . e($det) . '">' . (!empty($det) ? e($det) : '<span class="text-muted">—</span>') . '</td>';

        case 'visionary_price':
            $vis = (float)($row['visionary_price'] ?? 0);
            return '<td data-col="visionary_price" class="text-end font-mono fw-semibold text-primary">' . ($vis > 0 ? format_inr($vis) : '<span class="text-muted">—</span>') . '</td>';

        default:
            return '<td data-col="' . e($col) . '">—</td>';
    }
}
}
?>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- ENTERPRISE HEADER WITH FINANCIAL YEAR / HISTORY SWITCHER & ACTIONS -->
<!-- ───────────────────────────────────────────────────────────────── -->
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2.5 mb-3">
    <div>
        <h3 class="fw-bold mb-1 text-dark d-flex align-items-center gap-2">
            <?= svg_icon($isPolishGia ? 'certificate' : ($isPolishParcel ? 'boxes-stacked' : 'gem'), 'text-primary') ?>
            <span><?= $isPolishGia ? 'Polish GIA (GIA સર્ટિફાઇડ પોલિશ)' : ($isPolishParcel ? 'Polish Parcel (પાર્સલ હીરા)' : 'Polish (પોલિશ હબ - GIA & Parcel)') ?></span>
        </h3>
        <div class="small text-muted">
            <?= $isPolishGia ? 'GIA સર્ટિફાઇડ હાજર સ્ટોક, ખરીદી, વેચાણ અને લેબ/મેમો જાંગડ હિસાબ' : ($isPolishParcel ? 'Parcel સ્ટોકની ખરીદી, વેચાણ અને સુરત/મુંબઈ હાજર સ્ટોક રજિસ્ટર' : 'GIA સર્ટિફાઇડ & PARCEL સ્ટોકની ખરીદી, વેચાણ અને સુરત/મુંબઈ હાજર સ્ટોક રજિસ્ટર') ?>
        </div>
    </div>

    <div class="d-flex flex-wrap align-items-center gap-2">
        <!-- Financial Year, Custom Date Range & All History Switcher -->
        <?= render_period_filter_toolbar($period, $purDateFrom, $purDateTo, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($locationFilter) ? ['location' => $locationFilter] : [])) ?>

        <!-- Surat vs Mumbai Modal Button -->
        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold px-2.5 shadow-xs" data-bs-toggle="modal" data-bs-target="#locationStockModal">
            <?= svg_icon('location-dot', 'text-secondary me-1') ?>Surat & Mumbai સ્ટોક વિગત
        </button>

        <!-- Polish Sell Bulk Upload Button -->
        <a href="<?= BASE_URL ?>/modules/polish_sales/import.php" class="btn btn-sm btn-outline-success fw-bold px-2.5 shadow-xs" title="Excel અથવા CSV ફાઇલ દ્વારા એકસાથે વેચાણ અપલોડ કરો">
            <?= svg_icon('file-arrow-up', 'me-1') ?>Bulk વેચાણ અપલોડ
        </a>

        <!-- Dynamic Action Button based on Active Tab -->
        <?php if ($tab === 'gia_purchase'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=gia" class="btn btn-sm btn-primary fw-bold px-3 shadow-xs">
                <?= svg_icon('plus', 'me-1') ?>નવી GIA ખરીદી
            </a>
        <?php elseif ($tab === 'parcel_purchase'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=parcel" class="btn btn-sm btn-success text-white fw-bold px-3 shadow-xs">
                <?= svg_icon('plus', 'me-1') ?>નવી Parcel ખરીદી
            </a>
        <?php elseif ($tab === 'gia_sell'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=gia" class="btn btn-sm btn-primary fw-bold px-3 shadow-xs">
                <?= svg_icon('plus', 'me-1') ?>નવું GIA વેચાણ
            </a>
        <?php elseif ($tab === 'parcel_sell'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=parcel" class="btn btn-sm text-white fw-bold px-3 shadow-xs" style="background:#8b5cf6;">
                <?= svg_icon('plus', 'me-1') ?>નવું Parcel વેચાણ
            </a>
        <?php elseif ($tab === 'sell_jangad'): ?>
            <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=gia" class="btn btn-sm btn-primary fw-bold px-3 shadow-xs">
                <?= svg_icon('gem', 'me-1') ?>+ GIA Jangad for sell
            </a>
            <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=parcel" class="btn btn-sm btn-outline-primary fw-semibold px-2.5 shadow-xs">
                <?= svg_icon('boxes-stacked', 'me-1') ?>+ Parcel Jangad
            </a>
        <?php elseif ($tab === 'gia_jangad'): ?>
            <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=gia&category=lab_gia" class="btn btn-sm text-white fw-bold px-3 shadow-xs" style="background:#7c3aed;">
                <?= svg_icon('plus', 'me-1') ?>નવો GIA લેબ જાંગડ
            </a>
        <?php elseif ($tab === 'gia_stock'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=gia" class="btn btn-sm btn-outline-primary fw-semibold px-2.5 shadow-xs">
                <?= svg_icon('plus', 'me-1') ?>GIA ખરીદી
            </a>
            <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=gia" class="btn btn-sm btn-outline-warning text-dark fw-semibold px-2.5 shadow-xs">
                <?= svg_icon('file-invoice', 'me-1') ?>GIA Jangad
            </a>
            <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=gia" class="btn btn-sm btn-primary fw-bold px-3 shadow-xs">
                <?= svg_icon('cart-shopping', 'me-1') ?>GIA વેચાણ
            </a>
        <?php elseif ($tab === 'parcel_stock'): ?>
            <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=parcel" class="btn btn-sm btn-outline-success fw-semibold px-2.5 shadow-xs">
                <?= svg_icon('plus', 'me-1') ?>Parcel ખરીદી
            </a>
            <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=parcel" class="btn btn-sm btn-success text-white fw-bold px-3 shadow-xs">
                <?= svg_icon('cart-shopping', 'me-1') ?>Parcel વેચાણ
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- DYNAMIC KPI CARDS: GIA (5 CARDS), PARCEL (4 CARDS) OR ALL (8 CARDS) -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php if ($isPolishGia): ?>
<!-- ───────────────────────────────────────────────────────────────── -->
<!-- POLISH GIA: EXACT 5 SPECIALIZED KPI CARDS                         -->
<!-- 1. GIA Available Stock                                            -->
<!-- 2. GIA Polish Purchase                                            -->
<!-- 3. GIA Certification mate gayel Jangad                            -->
<!-- 4. GIA sell mate gayel Jangad                                     -->
<!-- 5. GIA Sell                                                       -->
<!-- ───────────────────────────────────────────────────────────────── -->
<div class="row g-2.5 mb-3">
    <!-- 1. GIA Available Stock -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=gia_stock<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_stock' ? 'kpi-tone-blue border-primary shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('gem', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small">હાજર સ્ટોક</span>
                </div>
                <div class="kpi-label">💎 GIA Stock</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaLots ?> લૉટ્સ • <?= $totGiaPcs ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaStockVal) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 2. GIA Polish Purchase -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=gia_purchase<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_purchase' ? 'kpi-tone-blue border-primary shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('certificate', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">💎 GIA ખરીદી</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaPurWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaPurBills ?> બિલો • <?= $totGiaPurPcs ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaPurAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 3. GIA Certification mate gayel Jangad -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=gia_jangad<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_jangad' ? 'kpi-tone-purple border-purple shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('microscope', '', 18) ?></div>
                    <span class="badge bg-purple-subtle text-purple border font-mono small">GIA લેબ</span>
                </div>
                <div class="kpi-label">🔬 GIA Lab જાંગડ</div>
                <div class="kpi-value" style="color: #7c3aed;"><?= format_carat($totGiaJangadWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaJangadVouchers ?> વાઉચર્સ • <?= number_format($totGiaJangadPcs) ?> Pcs</span>
                    <span class="fw-semibold text-muted">લેબ પ્રમાણીકરણ</span>
                </div>
            </div>
        </a>
    </div>

    <!-- 4. GIA sell mate gayel Jangad -->
    <div class="col-12 col-sm-6 col-lg-6 col-xl">
        <a href="?tab=sell_jangad<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'sell_jangad' ? 'kpi-tone-amber border-warning shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-amber"><?= svg_icon('handshake', '', 18) ?></div>
                    <span class="badge bg-warning-subtle text-dark border font-mono small">મેમો / જાંગડ</span>
                </div>
                <div class="kpi-label">🤝 GIA Sell જાંગડ</div>
                <div class="kpi-value text-dark"><?= format_carat($totSellJangadWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totSellJangadVouchers ?> વાઉચર્સ • <?= number_format($totSellJangadPcs) ?> Pcs</span>
                    <span class="fw-semibold text-muted">દલાલ/પાર્ટી મેમો</span>
                </div>
            </div>
        </a>
    </div>

    <!-- 5. GIA Sell -->
    <div class="col-12 col-sm-6 col-lg-6 col-xl">
        <a href="?tab=gia_sell<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_sell' ? 'kpi-tone-blue border-primary shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('cart-shopping', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">💎 GIA વેચાણ</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaSaleWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaSaleBills ?> બિલો • <?= $totGiaSalePcs ?> Stones</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaSaleAmount) ?></span>
                </div>
            </div>
        </a>
    </div>
</div>

<?php elseif ($isPolishParcel): ?>
<!-- ───────────────────────────────────────────────────────────────── -->
<!-- POLISH PARCEL: EXACT 5 SPECIALIZED KPI CARDS                       -->
<!-- 1. Polish Parcel Stock                                            -->
<!-- 2. Polish Parcel Purchase                                         -->
<!-- 3. Mfg Polish (Mfg Polish - GIA Certification Jangad)             -->
<!-- 4. Polish Parcel Sell Jangad                                      -->
<!-- 5. Polish Sell                                                    -->
<!-- ───────────────────────────────────────────────────────────────── -->
<div class="row g-2.5 mb-3">
    <!-- 1. Polish Parcel Stock -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=parcel_stock&section=parcel<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= ($tab === 'parcel_stock' && empty($sourceFilter)) ? 'kpi-tone-green border-success shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-green"><?= svg_icon('shapes', '', 18) ?></div>
                    <span class="badge bg-success-subtle text-success border font-mono small">હાજર સ્ટોક</span>
                </div>
                <div class="kpi-label">📦 Parcel Stock</div>
                <div class="kpi-value text-success"><?= format_carat($totParcelWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelLots ?> લૉટ્સ • <?= number_format($totParcelPcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelStockVal) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 2. Polish Parcel Purchase -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=parcel_purchase&section=parcel<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'parcel_purchase' ? 'kpi-tone-green border-success shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-green"><?= svg_icon('boxes-stacked', '', 18) ?></div>
                    <span class="badge bg-success-subtle text-success border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">📦 Parcel ખરીદી</div>
                <div class="kpi-value text-success"><?= format_carat($totParcelPurWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelPurBills ?> બિલો • <?= number_format($totParcelPurPcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelPurAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 3. Mfg Polish (Mfg Polish - GIA Certification Jangad) -->
    <div class="col-12 col-sm-6 col-lg-4 col-xl">
        <a href="?tab=parcel_stock&section=parcel&source=mfg<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100" title="Mfg Polish (Mfg Polish - GIA Certification Jangad)">
            <div class="stat-card-finora <?= ($tab === 'parcel_stock' && $sourceFilter === 'mfg') ? 'kpi-tone-purple border-purple shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('gears', '', 18) ?></div>
                    <span class="badge bg-purple-subtle text-purple border font-mono small">Mfg - GIA Lab</span>
                </div>
                <div class="kpi-label">⚙️ Mfg Polish</div>
                <div class="kpi-value" style="color: #7c3aed;"><?= format_carat($mfgMinusGiaWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span title="કુલ Mfg Polish વજન">કુલ Mfg: <?= format_carat($totMfgPolishWeight) ?></span>
                    <span class="fw-semibold text-danger" title="GIA લેબમાં ગયેલ જાંગડ">GIA: -<?= format_carat($totGiaJangadWeight) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 4. Polish Parcel Sell Jangad -->
    <div class="col-12 col-sm-6 col-lg-6 col-xl">
        <a href="?tab=sell_jangad&section=parcel<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'sell_jangad' ? 'kpi-tone-amber border-warning shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-amber"><?= svg_icon('handshake', '', 18) ?></div>
                    <span class="badge bg-warning-subtle text-dark border font-mono small">મેમો / જાંગડ</span>
                </div>
                <div class="kpi-label">🤝 Parcel Sell જાંગડ</div>
                <div class="kpi-value text-dark"><?= format_carat($totSellJangadWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totSellJangadVouchers ?> વાઉચર્સ • <?= number_format($totSellJangadPcs) ?> Pcs બાકી</span>
                    <span class="fw-semibold text-muted">દલાલ/પાર્ટી મેમો</span>
                </div>
            </div>
        </a>
    </div>

    <!-- 5. Polish Sell -->
    <div class="col-12 col-sm-6 col-lg-6 col-xl">
        <a href="?tab=parcel_sell&section=parcel<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'parcel_sell' ? 'kpi-tone-purple border-purple shadow-xs' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('bag-shopping', '', 18) ?></div>
                    <span class="badge bg-purple-subtle text-purple border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">📦 Parcel વેચાણ</div>
                <div class="kpi-value" style="color: #7c3aed;"><?= format_carat($totParcelSaleWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelSaleBills ?> બિલો • <?= number_format($totParcelSalePcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelSaleAmount) ?></span>
                </div>
            </div>
        </a>
    </div>
</div>

<?php else: ?>
<!-- ───────────────────────────────────────────────────────────────── -->
<!-- 8 COMPREHENSIVE KPI CARDS: PURCHASES, SALES, STOCKS & JANGAD      -->
<!-- ───────────────────────────────────────────────────────────────── -->
<div class="row g-2.5 mb-3">
    <!-- 1. GIA Purchase -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=gia_purchase<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_purchase' ? 'kpi-tone-blue border-primary' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('certificate', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">💎 GIA ખરીદી</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaPurWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaPurBills ?> બિલો • <?= $totGiaPurPcs ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaPurAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 2. GIA Sell -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=gia_sell<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_sell' ? 'kpi-tone-blue border-primary' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('cart-shopping', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">💎 GIA વેચાણ</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaSaleWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaSaleBills ?> બિલો • <?= $totGiaSalePcs ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaSaleAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 3. Parcel Purchase -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=parcel_purchase<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'parcel_purchase' ? 'kpi-tone-green border-success' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-green"><?= svg_icon('boxes-stacked', '', 18) ?></div>
                    <span class="badge bg-success-subtle text-success border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">📦 Parcel ખરીદી</div>
                <div class="kpi-value text-success"><?= format_carat($totParcelPurWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelPurBills ?> બિલો • <?= number_format($totParcelPurPcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelPurAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 4. Parcel Sell -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=parcel_sell<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'parcel_sell' ? 'kpi-tone-purple border-purple' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('bag-shopping', '', 18) ?></div>
                    <span class="badge bg-purple-subtle text-purple border font-mono small"><?= e($pInfo['label']) ?></span>
                </div>
                <div class="kpi-label">📦 Parcel વેચાણ</div>
                <div class="kpi-value" style="color: #7c3aed;"><?= format_carat($totParcelSaleWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelSaleBills ?> બિલો • <?= number_format($totParcelSalePcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelSaleAmount) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 5. GIA Stock hajar -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=gia_stock<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_stock' ? 'kpi-tone-blue border-primary' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('gem', '', 18) ?></div>
                    <span class="badge bg-primary-subtle text-primary border font-mono small">હાજર સ્ટોક</span>
                </div>
                <div class="kpi-label">💎 GIA Stock</div>
                <div class="kpi-value text-primary"><?= format_carat($totGiaWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaLots ?> લૉટ્સ • <?= $totGiaPcs ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totGiaStockVal) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 6. Parcel Stock Hajar -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=parcel_stock<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'parcel_stock' ? 'kpi-tone-green border-success' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-green"><?= svg_icon('shapes', '', 18) ?></div>
                    <span class="badge bg-success-subtle text-success border font-mono small">હાજર સ્ટોક</span>
                </div>
                <div class="kpi-label">📦 Parcel Stock</div>
                <div class="kpi-value text-success"><?= format_carat($totParcelWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totParcelLots ?> લૉટ્સ • <?= number_format($totParcelPcs) ?> Pcs</span>
                    <span class="fw-semibold text-dark"><?= format_inr($totParcelStockVal) ?></span>
                </div>
            </div>
        </a>
    </div>

    <!-- 7. વેચાણ માટે ગયેલ જાંગડ -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=sell_jangad<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'sell_jangad' ? 'kpi-tone-amber border-warning' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-amber"><?= svg_icon('handshake', '', 18) ?></div>
                    <span class="badge bg-warning-subtle text-dark border font-mono small">મેમો / જાંગડ</span>
                </div>
                <div class="kpi-label">🤝 Sell જાંગડ</div>
                <div class="kpi-value text-dark"><?= format_carat($totSellJangadWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totSellJangadVouchers ?> વાઉચર્સ • <?= number_format($totSellJangadPcs) ?> Pcs</span>
                    <span class="fw-semibold text-muted">દલાલ/પાર્ટી મેમો</span>
                </div>
            </div>
        </a>
    </div>

    <!-- 8. GIA માં ગયેલ જાંગડ -->
    <div class="col-12 col-sm-6 col-xl-3">
        <a href="?tab=gia_jangad<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'gia_jangad' ? 'kpi-tone-purple border-purple' : 'bg-white border' ?> h-100 p-3">
                <div class="d-flex justify-content-between align-items-start mb-1.5">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('microscope', '', 18) ?></div>
                    <span class="badge bg-purple-subtle text-purple border font-mono small">GIA લેબ</span>
                </div>
                <div class="kpi-label">🔬 GIA જાંગડ</div>
                <div class="kpi-value" style="color: #7c3aed;"><?= format_carat($totGiaJangadWeight) ?></div>
                <div class="d-flex align-items-center justify-content-between mt-1 text-muted small font-mono">
                    <span><?= $totGiaJangadVouchers ?> વાઉચર્સ • <?= number_format($totGiaJangadPcs) ?> Stones લેબમાં</span>
                    <span class="fw-semibold text-muted">લેબ પ્રમાણીકરણ</span>
                </div>
            </div>
        </a>
    </div>
</div>
<?php endif; ?>



<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB 1: GIA PURCHASE REGISTER                                      -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php if ($tab === 'gia_purchase'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom">
            <div class="d-flex align-items-center gap-2">
                <?= svg_icon('certificate', 'text-primary', 18) ?>
                <h6 class="finora-card-title mb-0">💎 GIA સર્ટિફાઇડ ખરીદી રજિસ્ટર (GIA Diamond Purchases)</h6>
                <span class="badge bg-primary-subtle text-primary border font-mono"><?= count($giaPurchases) ?> Bills</span>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5 ms-1" onclick="openPolishGiaColumnCustomizer('gia_purchase')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
            </div>
            <form method="GET" action="" class="d-flex gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="gia_purchase">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ખરીદી નં, પાર્ટી, GIA..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=gia_purchase&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=gia" class="btn btn-sm btn-primary fw-bold shadow-xs text-nowrap">
                    <?= svg_icon('plus', 'me-1') ?>નવી GIA ખરીદી
                </a>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle table-customizable-gia_purchase" id="table_polish_gia_purchase">
                    <thead>
                        <tr>
                            <?php foreach ($masterPolishGiaColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($giaPurchases)): ?>
                            <tr><td colspan="<?= count($masterPolishGiaColumns) + 1 ?>" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="text-primary mb-2"><?= svg_icon('gem', '', 36) ?></div><div class="fw-bold text-dark mb-1">કોઈ GIA ખરીદી રેકોર્ડ મળ્યો નથી.</div><small class="text-muted">નવી ખરીદી નોંધવા 'નવી GIA ખરીદી' બટન દબાવો.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($giaPurchases as $ppIdx => $pp): ?>
                                <?php $srNo = $pagData['offset'] + $ppIdx + 1; ?>
                                <tr>
                                    <?php foreach (array_keys($masterPolishGiaColumns) as $colKey): ?>
                                        <?= render_polish_gia_cell($colKey, $pp, 'gia_purchase', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/polish_purchase/edit.php?id=<?= $pp['id'] ?>" class="btn btn-xs btn-outline-secondary py-1 px-2" title="એડિટ"><?= svg_icon('pen-to-square', '', 12) ?> એડિટ</a>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/polish_purchase/delete.php" class="d-inline mb-0"                                             onsubmit="return erpConfirmForm(event, 'GIA Bill <?= e($pp['purchase_no']) ?> Delete કરો?', {danger:true});">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$pp['id'] ?>">
                                                <input type="hidden" name="return_tab" value="gia_purchase">
                                                <button type="submit" class="btn btn-xs btn-outline-danger py-1 px-2" title="રદ કરો"><?= svg_icon('trash', '', 12) ?></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($locationFilter) ? ['location' => $locationFilter] : []) + (!empty($kapanFilter) ? ['kapan_id' => $kapanFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB 2: PARCEL PURCHASE REGISTER                                   -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php elseif ($tab === 'parcel_purchase'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?= svg_icon('boxes-stacked', 'text-success', 18) ?>
                <h6 class="finora-card-title mb-0">📦 PARCEL લૂઝ હીરા ખરીદી રજિસ્ટર (Parcel Diamond Purchases)</h6>
                <span class="badge bg-success-subtle text-success border font-mono"><?= count($parcelPurchases) ?> Bills</span>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5" onclick="openPolishColumnCustomizer('parcel_purchase')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
            </div>
            <form method="GET" action="" class="d-flex gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="parcel_purchase">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ખરીદી નં, પાર્ટી, શેપ..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=parcel_purchase&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=parcel" class="btn btn-sm btn-success text-white fw-bold shadow-xs text-nowrap">
                    <?= svg_icon('plus', 'me-1') ?>નવી Parcel ખરીદી
                </a>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle table-customizable-parcel_purchase" id="table_polish_parcel_purchase">
                    <thead>
                        <tr>
                            <?php foreach ($masterPolishColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($parcelPurchases)): ?>
                            <tr><td colspan="30" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="text-success mb-2"><?= svg_icon('boxes-stacked', '', 36) ?></div><div class="fw-bold text-dark mb-1">કોઈ Parcel ખરીદી રેકોર્ડ મળ્યો નથી.</div><small class="text-muted">નવી ખરીદી નોંધવા 'નવી Parcel ખરીદી' બટન દબાવો.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($parcelPurchases as $idx => $pp): 
                                $srNo = $pagData['offset'] + $idx + 1;
                            ?>
                                <tr>
                                    <?php foreach (array_keys($masterPolishColumns) as $colKey): ?>
                                        <?= render_polish_parcel_cell($colKey, $pp, 'parcel_purchase', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/polish_purchase/edit.php?id=<?= $pp['id'] ?>" class="btn btn-xs btn-outline-secondary py-1 px-2" title="એડિટ"><?= svg_icon('pen-to-square', '', 12) ?> એડિટ</a>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/polish_purchase/delete.php" class="d-inline mb-0"                                             onsubmit="return erpConfirmForm(event, 'Parcel Bill <?= e($pp['purchase_no']) ?> Delete કરો?', {danger:true});">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$pp['id'] ?>">
                                                <input type="hidden" name="return_tab" value="parcel_purchase">
                                                <button type="submit" class="btn btn-xs btn-outline-danger py-1 px-2" title="રદ કરો"><?= svg_icon('trash', '', 12) ?></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($locationFilter) ? ['location' => $locationFilter] : []) + (!empty($kapanFilter) ? ['kapan_id' => $kapanFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB 3: GIA SELL REGISTER                                          -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php elseif ($tab === 'gia_sell'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom">
            <div class="d-flex align-items-center gap-2">
                <?= svg_icon('cart-shopping', 'text-primary', 18) ?>
                <h6 class="finora-card-title mb-0">💎 GIA સર્ટિફાઇડ વેચાણ રજિસ્ટર (GIA Diamond Sales)</h6>
                <span class="badge bg-primary-subtle text-primary border font-mono"><?= count($giaSales) ?> Bills</span>
            </div>
            <form method="GET" action="" class="d-flex gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="gia_sell">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ઇન્વોઇસ નં, પાર્ટી, GIA..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=gia_sell&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=gia" class="btn btn-sm btn-primary fw-bold shadow-xs text-nowrap">
                    <?= svg_icon('plus', 'me-1') ?>નવું GIA વેચાણ
                </a>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle">
                    <thead>
                        <tr>
                            <th class="ps-3">ઇન્વોઇસ નં / તારીખ</th>
                            <th>GIA રિપોર્ટ નં.</th>
                            <th>ગ્રાહક પાર્ટી & દલાલ</th>
                            <th>સ્ટોક પેકેટ</th>
                            <th>Shape & 4Cs</th>
                            <th class="text-center">નંગ</th>
                            <th class="text-end">વજન (Ct)</th>
                            <th class="text-end">ભાવ / Ct</th>
                            <th class="text-end">નેટ રકમ</th>
                            <th>સ્થિતિ</th>
                            <th class="text-end pe-3">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($giaSales)): ?>
                            <tr><td colspan="11" class="text-center py-5 text-muted">કોઈ GIA વેચાણ રેકોર્ડ મળ્યો નથી. નવું વેચાણ નોંધવા <strong>નવું GIA વેચાણ</strong> બટન દબાવો.</td></tr>
                        <?php else: ?>
                            <?php foreach ($giaSales as $s): ?>
                                <tr>
                                    <td class="ps-3 font-mono fw-bold text-nowrap">
                                        <?= render_stand_dollar_indicator($s) ?>
                                        <span class="text-primary"><?= e($s['invoice_no']) ?></span>
                                        <div class="small text-muted font-mono"><?= format_date($s['sale_date']) ?></div>
                                    </td>
                                    <td>
                                        <span class="badge bg-warning-subtle text-dark border font-mono">
                                            <?= svg_icon('certificate', 'text-warning me-1', 11) ?><?= e($s['gia_number'] ?: '-') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($s['party_name']) ?></div>
                                        <small class="text-muted"><?= e($s['broker_name'] ?? '—') ?></small>
                                    </td>
                                    <td class="font-mono text-muted small"><?= e($s['packet_no'] ?? '-') ?></td>
                                    <td class="small font-mono">
                                        <span class="fw-bold text-dark"><?= e($s['shape'] ?: 'Round') ?></span>
                                        <span class="badge bg-light text-dark border ms-1"><?= e($s['color'] ?? '') ?> / <?= e($s['clarity'] ?? '') ?></span>
                                    </td>
                                    <td class="text-center font-mono fw-bold text-dark"><?= (int)$s['pcs'] ?></td>
                                    <td class="text-end font-mono fw-bold text-primary"><?= format_carat((float)$s['weight']) ?></td>
                                    <td class="text-end font-mono">
                                        <?php if (is_stand_dollar($s)): ?>
                                            <span class="text-danger fw-bold">$<?= number_format((float)$s['dollar_per_carat'], 2) ?></span>
                                        <?php else: ?>
                                            <?= format_inr((float)$s['price_per_carat_inr']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end font-mono fw-bold text-dark">
                                        <?php if (is_stand_dollar($s)): ?>
                                            <span class="text-muted small">દર બાકી</span>
                                        <?php else: ?>
                                            <?= format_inr((float)$s['net_amount']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <?php if ($s['payment_status'] === 'paid'): ?>
                                            <span class="finora-pill finora-pill-green">Paid (ચુકતે)</span>
                                            <?php if (!empty($s['received_date'])): ?>
                                                <div class="small text-success font-mono mt-1" style="font-size:0.73rem;">
                                                    <?= svg_icon('check-circle', 'me-0.5', 11) ?><?= format_date($s['received_date']) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php elseif ($s['payment_status'] === 'partial'): ?>
                                            <span class="finora-pill finora-pill-amber">Partial (અંશતઃ)</span>
                                            <div class="small text-muted font-mono mt-1" style="font-size:0.73rem;">
                                                Due: <?= format_date($s['due_date']) ?>
                                            </div>
                                        <?php else: ?>
                                            <?php $isOverdue = (!empty($s['due_date']) && $s['due_date'] < date('Y-m-d')); ?>
                                            <span class="finora-pill <?= $isOverdue ? 'finora-pill-rose' : 'finora-pill-sky' ?>">
                                                <?= $isOverdue ? 'Overdue (મુદત વીતી)' : 'Pending (બાકી)' ?>
                                            </span>
                                            <div class="small font-mono mt-1 <?= $isOverdue ? 'text-danger fw-bold' : 'text-muted' ?>" style="font-size:0.73rem;">
                                                Due: <?= format_date($s['due_date']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3">
                                        <div class="d-inline-flex gap-1">
                                            <a href="<?= BASE_URL ?>/modules/polish_sales/edit.php?id=<?= $s['id'] ?>" class="btn btn-sm btn-outline-secondary" title="એડિટ"><?= svg_icon('pen-to-square', '', 13) ?> એડિટ</a>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/polish_sales/delete.php" class="d-inline mb-0"                                             onsubmit="return erpConfirmForm(event, 'GIA Sale <?= e($s['invoice_no']) ?> Delete કરો?', {danger:true});">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                                <input type="hidden" name="return_tab" value="gia_sell">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="રદ કરો"><?= svg_icon('trash', '', 13) ?></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($locationFilter) ? ['location' => $locationFilter] : []) + (!empty($kapanFilter) ? ['kapan_id' => $kapanFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB 4: PARCEL SELL REGISTER                                       -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php elseif ($tab === 'parcel_sell'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom">
            <div class="d-flex align-items-center gap-2">
                <?= svg_icon('bag-shopping', 'text-purple', 18) ?>
                <h6 class="finora-card-title mb-0">📦 PARCEL હીરા વેચાણ રજિસ્ટર (Parcel Diamond Sales)</h6>
                <span class="badge bg-purple-subtle text-purple border font-mono"><?= count($parcelSales) ?> Bills</span>
            </div>
            <form method="GET" action="" class="d-flex gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="parcel_sell">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ઇન્વોઇસ નં, પાર્ટી, પેકેટ..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=parcel_sell&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=parcel" class="btn btn-sm text-white fw-bold shadow-xs text-nowrap" style="background:#8b5cf6;">
                    <?= svg_icon('plus', 'me-1') ?>નવું Parcel વેચાણ
                </a>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle">
                    <thead>
                        <tr>
                            <th class="ps-3">ઇન્વોઇસ નં / તારીખ</th>
                            <th>ગ્રાહક પાર્ટી & દલાલ</th>
                            <th>પેકેટ / સ્ટોક સંદર્ભ</th>
                            <th>શેપ & ટેગ્સ</th>
                            <th>Shape Breakdown</th>
                            <th class="text-center">વેચાયેલ નંગ</th>
                            <th class="text-end">વેચાયેલ વજન (Ct)</th>
                            <th class="text-end">ભાવ / Ct</th>
                            <th class="text-end">નેટ રકમ</th>
                            <th>સ્થિતિ</th>
                            <th class="text-end pe-3">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($parcelSales)): ?>
                            <tr><td colspan="11" class="text-center py-5 text-muted">કોઈ Parcel વેચાણ રેકોર્ડ મળ્યો નથી. નવું વેચાણ નોંધવા <strong>નવું Parcel વેચાણ</strong> બટન દબાવો.</td></tr>
                        <?php else: ?>
                            <?php foreach ($parcelSales as $s): ?>
                                <tr>
                                    <td class="ps-3 font-mono fw-bold text-nowrap">
                                        <?= render_stand_dollar_indicator($s) ?>
                                        <span style="color:#7c3aed;"><?= e($s['invoice_no']) ?></span>
                                        <div class="small text-muted font-mono"><?= format_date($s['sale_date']) ?></div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($s['party_name']) ?></div>
                                        <small class="text-muted"><?= e($s['broker_name'] ?? '—') ?></small>
                                    </td>
                                    <td class="font-mono text-muted small"><?= e($s['packet_no'] ?? '-') ?></td>
                                    <td>
                                        <span class="fw-bold text-dark font-mono"><?= e($s['shape'] ?: 'Mix') ?></span>
                                        <?php if (!empty($s['color_tag']) || !empty($s['clarity_tag'])): ?>
                                            <span class="badge bg-light text-dark border font-mono ms-1" style="font-size:0.7rem;"><?= e($s['color_tag'] ?: '-') ?> / <?= e($s['clarity_tag'] ?: '-') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int)($s['shape_count'] ?? 0) > 0): ?>
                                            <span class="badge bg-purple-subtle text-purple border font-mono">
                                                ✓ <?= (int)$s['shape_count'] ?> Sold Shapes
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted small">Standard</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center font-mono fw-bold text-dark"><?= (int)$s['pcs'] ?></td>
                                    <td class="text-end font-mono fw-bold" style="color:#7c3aed;"><?= format_carat((float)$s['weight']) ?></td>
                                    <td class="text-end font-mono">
                                        <?php if (is_stand_dollar($s)): ?>
                                            <span class="text-danger fw-bold">$<?= number_format((float)$s['dollar_per_carat'], 2) ?></span>
                                        <?php else: ?>
                                            <?= format_inr((float)$s['price_per_carat_inr']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end font-mono fw-bold text-dark">
                                        <?php if (is_stand_dollar($s)): ?>
                                            <span class="text-muted small">દર બાકી</span>
                                        <?php else: ?>
                                            <?= format_inr((float)$s['net_amount']) ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <?php if ($s['payment_status'] === 'paid'): ?>
                                            <span class="finora-pill finora-pill-green">Paid (ચુકતે)</span>
                                            <?php if (!empty($s['received_date'])): ?>
                                                <div class="small text-success font-mono mt-1" style="font-size:0.73rem;">
                                                    <?= svg_icon('check-circle', 'me-0.5', 11) ?><?= format_date($s['received_date']) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php elseif ($s['payment_status'] === 'partial'): ?>
                                            <span class="finora-pill finora-pill-amber">Partial (અંશતઃ)</span>
                                            <div class="small text-muted font-mono mt-1" style="font-size:0.73rem;">
                                                Due: <?= format_date($s['due_date']) ?>
                                            </div>
                                        <?php else: ?>
                                            <?php $isOverdue = (!empty($s['due_date']) && $s['due_date'] < date('Y-m-d')); ?>
                                            <span class="finora-pill <?= $isOverdue ? 'finora-pill-rose' : 'finora-pill-sky' ?>">
                                                <?= $isOverdue ? 'Overdue (મુદત વીતી)' : 'Pending (બાકી)' ?>
                                            </span>
                                            <div class="small font-mono mt-1 <?= $isOverdue ? 'text-danger fw-bold' : 'text-muted' ?>" style="font-size:0.73rem;">
                                                Due: <?= format_date($s['due_date']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3">
                                        <div class="d-inline-flex gap-1">
                                            <a href="<?= BASE_URL ?>/modules/polish_sales/edit.php?id=<?= $s['id'] ?>" class="btn btn-sm btn-outline-secondary" title="એડિટ"><?= svg_icon('pen-to-square', '', 13) ?> એડિટ</a>
                                            <form method="POST" action="<?= BASE_URL ?>/modules/polish_sales/delete.php" class="d-inline mb-0"                                             onsubmit="return erpConfirmForm(event, 'Parcel Sale <?= e($s['invoice_no']) ?> Delete કરો?', {danger:true});">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                                <input type="hidden" name="return_tab" value="parcel_sell">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="રદ કરો"><?= svg_icon('trash', '', 13) ?></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($locationFilter) ? ['location' => $locationFilter] : []) + (!empty($kapanFilter) ? ['kapan_id' => $kapanFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB: SELL MATE GAYELO JANGAD STOCK (વેચાણ જાંગડ / મેમો)           -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php elseif ($tab === 'sell_jangad'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom gap-2">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <?= svg_icon('handshake', 'text-warning', 18) ?>
                    <h6 class="finora-card-title mb-0">🤝 વેચાણ માટે ગયેલ જાંગડ સ્ટોક (Sales Memo Jangad Register)</h6>
                    <span class="badge bg-warning text-dark border font-mono"><?= count($sellJangadVouchers) ?> Vouchers</span>
                </div>
                <div class="small text-muted mt-0.5">
                    દલાલ કે પાર્ટી પાસે વેચાણ અર્થે ગયેલ હીરાનો હિસાબ • કુલ બાકી વજન: <strong><?= format_carat($totSellJangadWeight) ?></strong> (<?= number_format($totSellJangadPcs) ?> Pcs)
                </div>
            </div>

            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="sell_jangad">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="જાંગડ નં, પાર્ટી, દલાલ..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="issued" <?= $statusFilter === 'issued' ? 'selected' : '' ?>>Issued (પેન્ડિંગ)</option>
                    <option value="partially_returned" <?= $statusFilter === 'partially_returned' ? 'selected' : '' ?>>Partial Return</option>
                    <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter)): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=sell_jangad&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <div class="d-flex gap-1.5 ms-auto">
                    <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=gia" class="btn btn-sm btn-primary fw-bold shadow-xs text-nowrap">
                        <?= svg_icon('gem', 'me-1') ?>+ GIA Jangad for sell
                    </a>
                    <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=parcel" class="btn btn-sm btn-outline-primary fw-semibold shadow-xs text-nowrap">
                        <?= svg_icon('boxes-stacked', 'me-1') ?>+ Parcel Jangad
                    </a>
                </div>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle">
                    <thead>
                        <tr>
                            <th class="ps-3">જાંગડ નં / તારીખ</th>
                            <th>ગ્રાહક પાર્ટી & દલાલ</th>
                            <th>હેતુ (Category)</th>
                            <th class="text-center">ઇસ્યુ નંગ</th>
                            <th class="text-end">ઇસ્યુ વજન (Ct)</th>
                            <th class="text-end">વેચાયેલ (Ct)</th>
                            <th class="text-end">પરત આવેલ (Ct)</th>
                            <th class="text-end">બાકી વજન (Pending Ct)</th>
                            <th>સ્થિતિ</th>
                            <th class="text-end pe-3">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sellJangadVouchers)): ?>
                            <tr>
                                <td colspan="10" class="text-center py-5 text-muted">
                                    <div class="erp-table-empty-state">
                                        <div class="text-warning mb-2"><?= svg_icon('handshake', 'text-warning', 32) ?></div>
                                        <div class="fw-bold text-dark mb-1">કોઈ વેચાણ જાંગડ રેકોર્ડ મળ્યો નથી.</div>
                                        <small class="text-muted">વેચાણ મેમો બનાવવા ઉપર આપેલ બટન પર ક્લિક કરો.</small>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($sellJangadVouchers as $jv): 
                                $pendWt = max(0.0, (float)$jv['total_weight'] - (float)($jv['sold_weight'] ?? 0) - (float)($jv['returned_weight'] ?? 0) - (float)($jv['total_tops_weight'] ?? 0));
                                $pendPcs = max(0, (int)$jv['total_pcs'] - (int)($jv['sold_pcs'] ?? 0) - (int)($jv['returned_pcs'] ?? 0));
                            ?>
                                <tr>
                                    <td class="ps-3 font-mono fw-bold text-nowrap">
                                        <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= (int)$jv['id'] ?>" class="text-primary text-decoration-none">
                                            <?= e($jv['jangad_no']) ?>
                                        </a>
                                        <div class="small text-muted font-mono"><?= format_date($jv['issue_date']) ?></div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($jv['party_name']) ?></div>
                                        <small class="text-muted"><?= e($jv['broker_name'] ?? '—') ?><?= !empty($jv['city']) ? ' (' . e($jv['city']) . ')' : '' ?></small>
                                    </td>
                                    <td>
                                        <?php if ($jv['category'] === 'memo_broker'): ?>
                                            <span class="badge bg-warning-subtle text-dark border">🤝 દલાલ મેમો</span>
                                        <?php else: ?>
                                            <span class="badge bg-info-subtle text-dark border">🏢 પાર્ટી મેમો</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center font-mono"><?= (int)$jv['total_pcs'] ?></td>
                                    <td class="text-end font-mono fw-bold"><?= format_carat((float)$jv['total_weight']) ?></td>
                                    <td class="text-end font-mono text-success">
                                        <?= (float)$jv['sold_weight'] > 0 ? format_carat((float)$jv['sold_weight']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono text-muted">
                                        <?= (float)$jv['returned_weight'] > 0 ? format_carat((float)$jv['returned_weight']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono fw-bold <?= $pendWt > 0 ? 'text-danger' : 'text-success' ?>">
                                        <?= format_carat($pendWt) ?>
                                        <div class="small text-muted font-mono"><?= $pendPcs ?> Pcs</div>
                                    </td>
                                    <td>
                                        <?php if ($jv['status'] === 'completed'): ?>
                                            <span class="badge bg-success-subtle text-success border">પૂરો થયેલ</span>
                                        <?php elseif ($jv['status'] === 'partially_returned'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border">અંશતઃ પરત</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger-subtle text-danger border">પેન્ડિંગ (ચાલુ)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3 text-nowrap">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= (int)$jv['id'] ?>" class="btn btn-sm btn-outline-primary py-1 px-2" title="જુઓ">
                                                <?= svg_icon('eye', '', 12) ?> જુઓ
                                            </a>
                                            <?php if ($jv['status'] !== 'completed'): ?>
                                                <a href="<?= BASE_URL ?>/modules/jangad/return.php?id=<?= (int)$jv['id'] ?>" class="btn btn-sm btn-success py-1 px-2" title="પરત / વેચાણ સેટલ">
                                                    <?= svg_icon('rotate-left', 'me-1', 12) ?>પરત/સેટલ
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB: GIA MA GAYELO JANGAD STOCK (GIA લેબ જાંગડ)                    -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php elseif ($tab === 'gia_jangad'): ?>
    <div class="finora-card mb-4 border">
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom gap-2">
            <div>
                <div class="d-flex align-items-center gap-2">
                    <?= svg_icon('microscope', 'text-purple', 18) ?>
                    <h6 class="finora-card-title mb-0">🔬 GIA લેબમાં ગયેલ જાંગડ સ્ટોક (GIA Lab Certification Jangad)</h6>
                    <span class="badge bg-purple text-white border font-mono" style="background:#7c3aed !important;"><?= count($giaJangadVouchers) ?> Vouchers</span>
                </div>
                <div class="small text-muted mt-0.5">
                    GIA લેબમાં પ્રમાણીકરણ માટે મોકલેલ હીરા • લેબમાં બાકી વજન: <strong><?= format_carat($totGiaJangadWeight) ?></strong> (<?= number_format($totGiaJangadPcs) ?> Stones)
                </div>
            </div>

            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="gia_jangad">
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="જાંગડ નં, લેબ..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="issued" <?= $statusFilter === 'issued' ? 'selected' : '' ?>>Issued (લેબમાં)</option>
                    <option value="partially_returned" <?= $statusFilter === 'partially_returned' ? 'selected' : '' ?>>Partial Return</option>
                    <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter)): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=gia_jangad&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/jangad/create.php?category=lab_gia" class="btn btn-sm text-white fw-bold shadow-xs text-nowrap" style="background:#7c3aed;">
                    <?= svg_icon('plus', 'me-1') ?>નવો GIA લેબ જાંગડ
                </a>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle">
                    <thead>
                        <tr>
                            <th class="ps-3">જાંગડ નં / તારીખ</th>
                            <th>GIA લેબ પાર્ટી</th>
                            <th>અપેક્ષિત પરત તારીખ</th>
                            <th class="text-center">કુલ Stones</th>
                            <th class="text-end">કુલ વજન (Ct)</th>
                            <th class="text-end">પરત આવેલ (Ct)</th>
                            <th class="text-end">લેબમાં બાકી વજન (Pending Ct)</th>
                            <th>સ્થિતિ</th>
                            <th class="text-end pe-3">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($giaJangadVouchers)): ?>
                            <tr>
                                <td colspan="9" class="text-center py-5 text-muted">
                                    <div class="erp-table-empty-state">
                                        <div class="text-primary mb-2"><?= svg_icon('microscope', 'text-primary', 32) ?></div>
                                        <div class="fw-bold text-dark mb-1">GIA લેબમાં મોકલેલ કોઈ જાંગડ મળ્યો નથી.</div>
                                        <small class="text-muted">લેબમાં મોકલવા માટે 'નવો GIA લેબ જાંગડ' બટન દબાવો.</small>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($giaJangadVouchers as $jv): 
                                $pendWt = max(0.0, (float)$jv['total_weight'] - (float)($jv['sold_weight'] ?? 0) - (float)($jv['returned_weight'] ?? 0) - (float)($jv['total_tops_weight'] ?? 0));
                                $pendPcs = max(0, (int)$jv['total_pcs'] - (int)($jv['sold_pcs'] ?? 0) - (int)($jv['returned_pcs'] ?? 0));
                            ?>
                                <tr>
                                    <td class="ps-3 font-mono fw-bold text-nowrap">
                                        <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= (int)$jv['id'] ?>" class="text-purple text-decoration-none" style="color:#7c3aed;">
                                            <?= e($jv['jangad_no']) ?>
                                        </a>
                                        <div class="small text-muted font-mono"><?= format_date($jv['issue_date']) ?></div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($jv['party_name']) ?></div>
                                        <small class="text-muted"><?= !empty($jv['city']) ? e($jv['city']) : 'GIA India Lab' ?></small>
                                    </td>
                                    <td class="font-mono text-muted">
                                        <?= !empty($jv['expected_return_date']) ? format_date($jv['expected_return_date']) : '—' ?>
                                    </td>
                                    <td class="text-center font-mono fw-bold"><?= (int)$jv['total_pcs'] ?></td>
                                    <td class="text-end font-mono fw-bold"><?= format_carat((float)$jv['total_weight']) ?></td>
                                    <td class="text-end font-mono text-success">
                                        <?= (float)$jv['returned_weight'] > 0 ? format_carat((float)$jv['returned_weight']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono fw-bold <?= $pendWt > 0 ? 'text-primary' : 'text-success' ?>">
                                        <?= format_carat($pendWt) ?>
                                        <div class="small text-muted font-mono"><?= $pendPcs ?> Stones</div>
                                    </td>
                                    <td>
                                        <?php if ($jv['status'] === 'completed'): ?>
                                            <span class="badge bg-success-subtle text-success border">લેબમાંથી પરત આવેલ</span>
                                        <?php elseif ($jv['status'] === 'partially_returned'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border">અંશતઃ પરત</span>
                                        <?php else: ?>
                                            <span class="badge bg-info-subtle text-info border">🔬 લેબમાં ચકાસણી હેઠળ</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3 text-nowrap">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= (int)$jv['id'] ?>" class="btn btn-sm btn-outline-primary py-1 px-2" title="જુઓ">
                                                <?= svg_icon('eye', '', 12) ?> જુઓ
                                            </a>
                                            <?php if ($jv['status'] !== 'completed'): ?>
                                                <a href="<?= BASE_URL ?>/modules/jangad/return.php?id=<?= (int)$jv['id'] ?>" class="btn btn-sm btn-info text-dark py-1 px-2" title="લેબમાંથી પરત સ્વીકારો">
                                                    <?= svg_icon('rotate-left', 'me-1', 12) ?>પરત સ્વીકારો
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : [])) ?>
        </div>
    </div>

<!-- ───────────────────────────────────────────────────────────────── -->
<!-- TAB 5 & 6: GIA STOCK & PARCEL STOCK (હાજર સ્ટોક & SURAT/MUMBAI)   -->
<!-- ───────────────────────────────────────────────────────────────── -->
<?php else: ?>
    <?php
    $isGiaStock = ($tab === 'gia_stock');
    $tabTitle = $isGiaStock
        ? '💎 GIA સર્ટિફાઇડ સ્ટોક'
        : ($sourceFilter === 'mfg'
            ? '⚙️ MFG PARCEL સ્ટોક'
            : '📦 Parcel હાજર સ્ટોક');
    ?>
    <div class="finora-card mb-4 border">
        <!-- Stock Sub-Header with Active Location Filter & Quick Switch -->
        <div class="finora-card-header flex-wrap py-2.5 px-3 bg-white border-bottom gap-2">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h6 class="finora-card-title mb-0"><?= $tabTitle ?></h6>
                    <span class="badge bg-success text-white border font-mono">🟢 હાજર સ્ટોક</span>
                    <?php if ($isGiaStock): ?>
                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2.5 py-0.5 shadow-2xs d-inline-flex align-items-center gap-1 font-mono small" onclick="openPolishGiaColumnCustomizer('gia_stock')">
                            <?= svg_icon('sliders', '', 13) ?>
                            <span>કૉલમ્સ</span>
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-2.5 py-0.5 shadow-2xs d-inline-flex align-items-center gap-1 font-mono small" onclick="openPolishColumnCustomizer('parcel_stock')">
                            <?= svg_icon('sliders', '', 13) ?>
                            <span>કૉલમ્સ</span>
                        </button>
                    <?php endif; ?>
                    <?php if ($sourceFilter === 'mfg'): ?>
                        <span class="badge bg-purple text-white border font-mono">⚙️ MFG <a href="?tab=parcel_stock&section=parcel<?= $periodQueryStr ?>" class="text-white text-decoration-none ms-1 fw-bold" title="ફિલ્ટર હટાવો">✕</a></span>
                    <?php endif; ?>
                    <?php if (!empty($locationFilter)): ?>
                        <span class="badge bg-primary text-white border font-mono">📍 <?= e($locationFilter) ?></span>
                    <?php endif; ?>
                </div>
                <div class="d-flex align-items-center gap-1.5 flex-wrap mt-1">
                    <span class="finora-pill finora-pill-blue font-mono" style="font-size: 0.74rem;">કુલ: <strong><?= $isGiaStock ? ($totGiaLots . ' Stones') : ($totParcelLots . ' Pkts') ?></strong> / <strong><?= format_carat($isGiaStock ? $totGiaWeight : $totParcelWeight) ?></strong></span>
                    <span class="finora-pill finora-pill-slate font-mono" style="font-size: 0.74rem;">📍 સુરત: <?= format_carat((float)($isGiaStock ? $giaSuratStock['weight'] : $parcelSuratStock['weight'])) ?></span>
                    <span class="finora-pill finora-pill-slate font-mono" style="font-size: 0.74rem;">🏙️ મુંબઈ: <?= format_carat((float)($isGiaStock ? $giaMumbaiStock['weight'] : $parcelMumbaiStock['weight'])) ?></span>
                </div>
            </div>

            <!-- Filters & Location Tabs -->
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="section" value="<?= e($section) ?>">
                <input type="hidden" name="tab" value="<?= e($tab) ?>">
                <?php if (!empty($sourceFilter)): ?><input type="hidden" name="source" value="<?= e($sourceFilter) ?>"><?php endif; ?>
                <input type="hidden" name="period" value="<?= e($period) ?>"><?php if ($period === 'custom' && $purDateFrom && $purDateTo): ?><input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>"><input type="hidden" name="to_date" value="<?= e($purDateTo) ?>"><?php endif; ?>

                <!-- Surat vs Mumbai Location Filter Pill (Zendenta Capsule Track) -->
                <div class="btn-group btn-group-sm border location-capsule-track" role="group">
                    <a href="?tab=<?= e($tab) ?>&section=<?= e($section) ?>&period=<?= $period ?><?= !empty($sourceFilter) ? '&source=' . urlencode($sourceFilter) : '' ?>" class="btn <?= empty($locationFilter) ? 'btn-primary fw-bold' : 'btn-light text-muted' ?>">બધા સ્થળ</a>
                    <a href="?tab=<?= e($tab) ?>&section=<?= e($section) ?>&period=<?= $period ?>&location=Surat<?= !empty($sourceFilter) ? '&source=' . urlencode($sourceFilter) : '' ?>" class="btn <?= $locationFilter === 'Surat' ? 'btn-primary fw-bold' : 'btn-light text-muted' ?>">📍 Surat</a>
                    <a href="?tab=<?= e($tab) ?>&section=<?= e($section) ?>&period=<?= $period ?>&location=Mumbai<?= !empty($sourceFilter) ? '&source=' . urlencode($sourceFilter) : '' ?>" class="btn <?= $locationFilter === 'Mumbai' ? 'btn-primary fw-bold' : 'btn-light text-muted' ?>">🏙️ Mumbai</a>
                </div>

                <div class="input-group input-group-sm" style="width: 180px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="<?= $isGiaStock ? 'GIA નં, પેકેટ...' : 'પેકેટ નં, શેપ...' ?>" value="<?= e($search) ?>">
                </div>

                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="" <?= empty($statusFilter) ? 'selected' : '' ?>>🟢 ફક્ત હાજર સ્ટોક</option>
                    <option value="partially_on_jangad" <?= $statusFilter === 'partially_on_jangad' ? 'selected' : '' ?>>Partial Jangad</option>
                    <option value="on_jangad" <?= $statusFilter === 'on_jangad' ? 'selected' : '' ?>>On Jangad</option>
                    <option value="sold" <?= $statusFilter === 'sold' ? 'selected' : '' ?>>Sold (વેચાયેલ)</option>
                </select>

                <?php if (!empty($search) || !empty($statusFilter) || !empty($locationFilter)): ?>
                    <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=<?= e($tab) ?>&period=<?= $period ?>" class="btn btn-sm btn-outline-danger" title="Reset Filters"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>

                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#locationStockModal">
                    <?= svg_icon('location-dot', 'text-danger me-1', 13) ?>🏢 લોકેશન સ્ટોક
                </button>

                <?php if ($isGiaStock): ?>
                    <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=gia" class="btn btn-sm btn-primary fw-bold shadow-xs text-nowrap">
                        <?= svg_icon('plus', 'me-1') ?>નવું GIA વેચાણ
                    </a>
                <?php else: ?>
                    <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?type=parcel" class="btn btn-sm btn-success text-white fw-bold shadow-xs text-nowrap">
                        <?= svg_icon('plus', 'me-1') ?>નવું Parcel વેચાણ
                    </a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle <?= $isGiaStock ? 'table-customizable-gia_stock' : 'table-customizable-parcel_stock' ?>" id="<?= $isGiaStock ? 'table_polish_gia_stock' : 'table_polish_parcel_stock' ?>">
                    <thead>
                        <?php if (!$isGiaStock): ?>
                            <!-- PARCEL STOCK TABLE HEADERS (26 Customizer Columns) -->
                            <tr>
                                <?php foreach ($masterPolishColumns as $colKey => $colDef): ?>
                                    <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                        <?= e($colDef['gu']) ?>
                                    </th>
                                <?php endforeach; ?>
                                <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                            </tr>
                        <?php else: ?>
                            <!-- GIA STOCK TABLE HEADERS (36 Customizer Columns) -->
                            <tr>
                                <?php foreach ($masterPolishGiaColumns as $colKey => $colDef): ?>
                                    <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                        <?= e($colDef['gu']) ?>
                                    </th>
                                <?php endforeach; ?>
                                <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                            </tr>
                        <?php endif; ?>
                    </thead>
                    <tbody>
                        <?php if (empty($polishStocks)): ?>
                            <tr>
                                <td colspan="<?= $isGiaStock ? count($masterPolishGiaColumns) + 1 : count($masterPolishColumns) + 1 ?>" class="text-center py-5 text-muted">
                                    <div class="erp-table-empty-state">
                                        <div class="text-success mb-2"><?= svg_icon('gem', 'text-success', 36) ?></div>
                                        <div class="fw-bold text-dark fs-6 mb-1">હાલ કોઈ <?= $isGiaStock ? 'GIA' : 'PARCEL' ?> હાજર સ્ટોક ઉપલબ્ધ નથી.</div>
                                        <small class="text-muted">નવી ખરીદી નોંધવાથી અથવા પ્રોસેસ પૂરી થવાથી સ્ટોક આપોઆપ અહીં હાજર દેખાશે.</small>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php 
                            $rowNum = 0;
                            foreach ($polishStocks as $ps): 
                                $rowNum++;
                                $availPcs = (int)($ps['available_pcs'] ?? 0);
                                $availWt  = (float)($ps['available_weight'] ?? 0);
                                $linkedPktId = (int)($ps['linked_packet_id'] ?? 0);
                                $rateCt = (float)($ps['sale_price_per_carat'] > 0 ? $ps['sale_price_per_carat'] : $ps['cost_per_carat']);
                                $totalVal = round($availWt * $rateCt, 2);
                                $locText = !empty($ps['current_location']) ? $ps['current_location'] : (!empty($ps['pur_place']) ? $ps['pur_place'] : 'Surat');
                                $isMumbai = stripos($locText, 'Mumbai') !== false;
                            ?>
                                <?php if (!$isGiaStock): ?>
                                <!-- PARCEL ROW (26 Customizer Columns) -->
                                <tr>
                                    <?php foreach (array_keys($masterPolishColumns) as $colKey): ?>
                                        <?= render_polish_parcel_cell($colKey, $ps, 'parcel_stock', $rowNum) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <button type="button" class="btn btn-xs btn-outline-primary py-1 px-2 fw-semibold" onclick="openPolishLotDiamondsModal(<?= (int)$ps['id'] ?>, '<?= e((string)$ps['packet_no']) ?>')" title="આ લોટના હીરા જુઓ">
                                                <?= svg_icon('gem', '', 11) ?>
                                                <span>હીરા</span>
                                            </button>
                                            <?php if ($availWt > 0 && $availPcs > 0): ?>
                                                <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?stock_id=<?= (int)$ps['id'] ?>&type=parcel" class="btn btn-xs btn-success text-white py-1 px-2 fw-semibold" style="font-size: 0.75rem;">
                                                    <?= svg_icon('cart-shopping', '', 11) ?>
                                                    <span>વેચાણ</span>
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($linkedPktId > 0): ?>
                                                <button type="button" class="btn btn-xs btn-outline-secondary py-0 px-1" onclick="openDiamondHistoryModal(<?= $linkedPktId ?>)" title="ઇતિહાસ">
                                                    <?= svg_icon('clock-rotate-left', '', 11) ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php else: ?>
                                <!-- GIA ROW (36 Customizer Columns) -->
                                <tr>
                                    <?php foreach (array_keys($masterPolishGiaColumns) as $colKey): ?>
                                        <?= render_polish_gia_cell($colKey, $ps, 'gia_stock', $rowNum) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <?php if ($availWt > 0): ?>
                                                <a href="<?= BASE_URL ?>/modules/polish_sales/create.php?stock_id=<?= (int)$ps['id'] ?>&type=gia" class="btn btn-xs btn-primary py-1 px-2.5 fw-bold shadow-xs">
                                                    <?= svg_icon('cart-shopping', 'me-1', 12) ?>GIA વેચાણ
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($linkedPktId > 0): ?>
                                                <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-1.5" onclick="openDiamondHistoryModal(<?= $linkedPktId ?>)" title="ઇતિહાસ">
                                                    <?= svg_icon('clock-rotate-left', '', 12) ?>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagData, BASE_URL . '/modules/polish/index.php', ['tab' => $tab] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($locationFilter) ? ['location' => $locationFilter] : []) + (!empty($kapanFilter) ? ['kapan_id' => $kapanFilter] : [])) ?>
        </div>
    </div>

<?php endif; ?>

<!-- ───────────────────────────────────────────────────────────────── -->
<div class="modal fade" id="locationStockModal" tabindex="-1" aria-labelledby="locationStockModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light py-2.5 px-3 border-bottom">
                <h6 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="locationStockModalLabel">
                    <?= svg_icon('location-dot', 'text-danger') ?>
                    <span>Surat & Mumbai હાજર સ્ટોક વિભાજન (Location Breakdown)</span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-3">
                <div class="row g-3">
                    <!-- SURAT SUMMARY CARD -->
                    <div class="col-md-6">
                        <div class="card h-100 border border-primary-subtle rounded-3 p-3 bg-primary-subtle bg-opacity-10">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <strong class="text-primary fs-6">📍 Surat ઓફિસ / તિજોરી સ્ટોક</strong>
                                <span class="badge bg-primary text-white">Surat Vault</span>
                            </div>
                            <hr class="my-2 border-primary-subtle">
                            <div class="mb-2">
                                <div class="small text-muted fw-bold">💎 GIA સર્ટિફાઇડ સિંગલ સ્ટોક:</div>
                                <div class="font-mono fs-6 fw-bold text-dark">
                                    <?= format_carat((float)$giaSuratStock['weight']) ?>
                                    <small class="text-muted">(<?= (int)$giaSuratStock['pcs'] ?> Stones)</small>
                                </div>
                                <div class="small text-muted font-mono">અંદાજિત વેલ્યુ: <?= format_inr((float)$giaSuratStock['total_val']) ?></div>
                            </div>
                            <div class="mb-3">
                                <div class="small text-muted fw-bold">📦 PARCEL લૂઝ પેકેટ સ્ટોક:</div>
                                <div class="font-mono fs-6 fw-bold text-success">
                                    <?= format_carat((float)$parcelSuratStock['weight']) ?>
                                    <small class="text-muted">(<?= number_format((int)$parcelSuratStock['pcs']) ?> Pcs / <?= (int)$parcelSuratStock['cnt'] ?> લૉટ્સ)</small>
                                </div>
                                <div class="small text-muted font-mono">અંદાજિત વેલ્યુ: <?= format_inr((float)$parcelSuratStock['total_val']) ?></div>
                            </div>
                            <div class="d-flex gap-2 mt-auto">
                                <a href="?tab=gia_stock&location=Surat&period=<?= $period ?>" class="btn btn-sm btn-outline-primary flex-fill">
                                    Surat GIA સ્ટોક &rarr;
                                </a>
                                <a href="?tab=parcel_stock&location=Surat&period=<?= $period ?>" class="btn btn-sm btn-primary flex-fill text-white">
                                    Surat Parcel સ્ટોક &rarr;
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- MUMBAI SUMMARY CARD -->
                    <div class="col-md-6">
                        <div class="card h-100 border border-info-subtle rounded-3 p-3 bg-info-subtle bg-opacity-10">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <strong class="text-info-emphasis fs-6">🏙️ Mumbai ઓફિસ / BDB સ્ટોક</strong>
                                <span class="badge bg-info text-white">Mumbai Vault</span>
                            </div>
                            <hr class="my-2 border-info-subtle">
                            <div class="mb-2">
                                <div class="small text-muted fw-bold">💎 GIA સર્ટિફાઇડ સિંગલ સ્ટોક:</div>
                                <div class="font-mono fs-6 fw-bold text-dark">
                                    <?= format_carat((float)$giaMumbaiStock['weight']) ?>
                                    <small class="text-muted">(<?= (int)$giaMumbaiStock['pcs'] ?> Stones)</small>
                                </div>
                                <div class="small text-muted font-mono">અંદાજિત વેલ્યુ: <?= format_inr((float)$giaMumbaiStock['total_val']) ?></div>
                            </div>
                            <div class="mb-3">
                                <div class="small text-muted fw-bold">📦 PARCEL લૂઝ પેકેટ સ્ટોક:</div>
                                <div class="font-mono fs-6 fw-bold text-purple" style="color:#7c3aed;">
                                    <?= format_carat((float)$parcelMumbaiStock['weight']) ?>
                                    <small class="text-muted">(<?= number_format((int)$parcelMumbaiStock['pcs']) ?> Pcs / <?= (int)$parcelMumbaiStock['cnt'] ?> લૉટ્સ)</small>
                                </div>
                                <div class="small text-muted font-mono">અંદાજિત વેલ્યુ: <?= format_inr((float)$parcelMumbaiStock['total_val']) ?></div>
                            </div>
                            <div class="d-flex gap-2 mt-auto">
                                <a href="?tab=gia_stock&location=Mumbai&period=<?= $period ?>" class="btn btn-sm btn-outline-info flex-fill">
                                    Mumbai GIA સ્ટોક &rarr;
                                </a>
                                <a href="?tab=parcel_stock&location=Mumbai&period=<?= $period ?>" class="btn btn-sm text-white flex-fill" style="background:#8b5cf6;">
                                    Mumbai Parcel સ્ટોક &rarr;
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2 px-3 bg-light border-top d-flex justify-content-between align-items-center">
                <span class="small text-muted">Surat અને Mumbai બંને લોકેશનનો સ્ટોક રીયલ-ટાઇમમાં ટ્રેક થાય છે.</span>
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">બંધ કરો</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Polish Parcel કૉલમ્સ કસ્ટમાઇઝેશન (Customize Columns Modal) -->
<div class="modal fade" id="modalPolishColumnCustomizer" tabindex="-1" aria-labelledby="modalPolishColumnCustomizerLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-light border-bottom py-3 px-4">
                <div class="d-flex align-items-center gap-2.5">
                    <span class="p-2 bg-primary-subtle text-primary rounded-3">
                        <?= svg_icon('sliders', '', 20) ?>
                    </span>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="modal-title fw-bold text-dark mb-0" id="modalPolishColumnCustomizerLabel">કૉલમ સેટિંગ્સ</h5>
                            <span class="badge bg-primary text-white font-mono px-2 py-0.5" id="polishCustomizerTableBadge">Polish Parcel Purchase</span>
                        </div>
                        <small class="text-muted">જરૂરિયાત મુજબ કૉલમ બતાવો/છુપાવો અને આગળ/પાછળ ક્રમ સેટ કરો. દરેક ટેબલ માટે સ્વતંત્ર સેટિંગ સાચવવામાં આવશે.</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Toolbar: Search + Quick Select + Reset -->
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                    <div class="input-group input-group-sm" style="max-width: 250px;">
                        <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                        <input type="text" id="polishColSearchInput" class="form-control" placeholder="કૉલમ શોધો..." oninput="filterPolishCustomizerCols(this.value)">
                    </div>
                    <div class="d-flex align-items-center gap-1.5 flex-wrap">
                        <button type="button" class="btn btn-xs btn-outline-primary" onclick="setAllPolishColsVisibility(true)">
                            <?= svg_icon('check', 'me-1', 12) ?>બધા બતાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-secondary" onclick="setAllPolishColsVisibility(false)">
                            <?= svg_icon('xmark', 'me-1', 12) ?>બધા છુપાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-danger" onclick="resetPolishColsToDefault()">
                            <?= svg_icon('arrow-rotate-left', 'me-1', 12) ?>ડિફોલ્ટ રીસેટ
                        </button>
                        <span class="badge bg-light text-dark border font-mono px-2 py-1 ms-1" id="polishCustomizerActiveCount">0 / 26 સક્રિય</span>
                    </div>
                </div>

                <div class="alert alert-light border py-2 px-3 small text-muted mb-3 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-primary fw-bold me-1">💡 મદદ:</span>
                        <span>કૉલમ છુપાવવા ચેકબોક્સ અનચેક કરો. ક્રમ બદલવા માટે જમણી બાજુના <strong>▲ ઉપર</strong> અથવા <strong>▼ નીચે</strong> બટન પર ક્લિક કરો અથવા માઉસથી ડ્રેગ કરો.</span>
                    </div>
                </div>

                <!-- Reorderable & Checkable List -->
                <ul class="list-group list-group-flush border rounded-3 p-0" id="polishColumnCustomizerList" style="max-height: 420px; overflow-y: auto;">
                    <!-- Dynamically populated via JS -->
                </ul>
            </div>
            <div class="modal-footer bg-light border-top py-2.5 px-4 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">રદ કરો</button>
                <button type="button" class="btn btn-primary fw-bold px-4 shadow-sm d-inline-flex align-items-center gap-1.5" onclick="saveAndApplyPolishCustomizerCols()">
                    <?= svg_icon('floppy-disk', '', 14) ?>
                    <span>લાગુ કરો અને સાચવો (Apply & Save)</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Polish Parcel Column Configuration Registry & Engine
const MASTER_POLISH_COLUMNS = <?= json_encode($masterPolishColumns, JSON_UNESCAPED_UNICODE) ?>;
const DEFAULT_VISIBLE_POLISH_COLS = [
    'serial_no', 'purchase_no', 'purchase_date', 'packet_no', 'pc', 'weight', 
    'price', 'payment', 'net_payment', 'broker_name', 'party_name', 'due_date', 
    'color_tag', 'color_description', 'destination', 'safe', 'dabba', 'visionary_price', 'total_visionary_price'
];
const CURRENT_POLISH_TAB = <?= json_encode($tab) ?>;
let activePolishCustomizerTableId = CURRENT_POLISH_TAB;
let draggedPolishColItem = null;

function getStoredPolishTableConfig(tableId) {
    const storageKey = 'kasyap_tbl_cols_' + tableId;
    const allColKeys = Object.keys(MASTER_POLISH_COLUMNS);
    try {
        const raw = localStorage.getItem(storageKey);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && Array.isArray(parsed.order) && parsed.visibility) {
                const order = parsed.order.filter(k => allColKeys.includes(k));
                allColKeys.forEach(k => {
                    if (!order.includes(k)) order.push(k);
                });
                return { order: order, visibility: parsed.visibility };
            }
        }
    } catch (e) {
        console.warn('Failed to parse column config for ' + tableId, e);
    }
    const visibility = {};
    allColKeys.forEach(k => {
        visibility[k] = DEFAULT_VISIBLE_POLISH_COLS.includes(k);
    });
    return { order: [...allColKeys], visibility: visibility };
}

function openPolishColumnCustomizer(tableId) {
    activePolishCustomizerTableId = tableId || CURRENT_POLISH_TAB;
    const tableLabels = {
        'parcel_purchase': 'Polish Parcel Purchase (ખરીદી)',
        'parcel_stock': 'Polish Parcel Stock (હાજર સ્ટોક)'
    };
    const badgeEl = document.getElementById('polishCustomizerTableBadge');
    if (badgeEl) badgeEl.innerText = tableLabels[activePolishCustomizerTableId] || activePolishCustomizerTableId;

    const config = getStoredPolishTableConfig(activePolishCustomizerTableId);
    renderPolishCustomizerList(config);

    const searchInput = document.getElementById('polishColSearchInput');
    if (searchInput) searchInput.value = '';

    const modalEl = document.getElementById('modalPolishColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function renderPolishCustomizerList(config) {
    const listEl = document.getElementById('polishColumnCustomizerList');
    if (!listEl) return;
    listEl.innerHTML = '';

    config.order.forEach((colId) => {
        const meta = MASTER_POLISH_COLUMNS[colId];
        if (!meta) return;
        const isChecked = config.visibility[colId] !== false;

        const li = document.createElement('li');
        li.className = 'list-group-item d-flex align-items-center justify-content-between p-2.5 customizer-item';
        li.dataset.colId = colId;
        li.setAttribute('draggable', 'true');

        li.innerHTML = `
            <div class="d-flex align-items-center gap-2.5 flex-grow-1 overflow-hidden">
                <span class="customizer-drag-handle text-muted cursor-grab" title="ડ્રેગ કરીને ક્રમ બદલો" style="cursor: grab; user-select: none;">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><circle cx="8" cy="4" r="2"/><circle cx="16" cy="4" r="2"/><circle cx="8" cy="12" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="8" cy="20" r="2"/><circle cx="16" cy="20" r="2"/></svg>
                </span>
                <div class="form-check m-0">
                    <input class="form-check-input col-toggle-cb" type="checkbox" id="col_chk_polish_${colId}" data-col-id="${colId}" ${isChecked ? 'checked' : ''} onchange="onPolishCustomizerCheckChange()">
                </div>
                <label for="col_chk_polish_${colId}" class="form-check-label mb-0 cursor-pointer d-flex flex-column text-truncate" style="cursor: pointer;">
                    <span class="fw-semibold text-dark fs-7">${meta.gu}</span>
                    <span class="text-muted font-mono" style="font-size: 0.72rem;">${meta.label}</span>
                </label>
            </div>
            <div class="d-flex align-items-center gap-1.5 ms-2 flex-shrink-0">
                <span class="badge bg-light text-secondary border font-mono small px-1.5 py-0.5 d-none d-sm-inline" style="font-size: 0.68rem;">${meta.cat}</span>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="movePolishCustomizerItem(this, -1)" title="ઉપર ખસેડો (Move Up)">
                    ▲
                </button>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="movePolishCustomizerItem(this, 1)" title="નીચે ખસેડો (Move Down)">
                    ▼
                </button>
            </div>
        `;

        setupPolishDragEvents(li);
        listEl.appendChild(li);
    });

    updatePolishCustomizerCount();
    updatePolishMoveButtonStates();
}

function movePolishCustomizerItem(btn, dir) {
    const li = btn.closest('.customizer-item');
    if (!li) return;
    if (dir === -1) {
        const prev = li.previousElementSibling;
        if (prev) {
            li.parentNode.insertBefore(li, prev);
            updatePolishMoveButtonStates();
        }
    } else if (dir === 1) {
        const next = li.nextElementSibling;
        if (next) {
            li.parentNode.insertBefore(next, li);
            updatePolishMoveButtonStates();
        }
    }
}

function setupPolishDragEvents(li) {
    li.addEventListener('dragstart', function (e) {
        draggedPolishColItem = this;
        this.classList.add('bg-light', 'opacity-50');
        e.dataTransfer.effectAllowed = 'move';
    });
    li.addEventListener('dragend', function () {
        this.classList.remove('bg-light', 'opacity-50');
        draggedPolishColItem = null;
        updatePolishMoveButtonStates();
    });
    li.addEventListener('dragover', function (e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
    });
    li.addEventListener('drop', function (e) {
        e.preventDefault();
        if (draggedPolishColItem && draggedPolishColItem !== this) {
            const list = this.parentNode;
            const allItems = Array.from(list.children);
            const draggedIndex = allItems.indexOf(draggedPolishColItem);
            const targetIndex = allItems.indexOf(this);
            if (draggedIndex < targetIndex) {
                list.insertBefore(draggedPolishColItem, this.nextSibling);
            } else {
                list.insertBefore(draggedPolishColItem, this);
            }
            updatePolishMoveButtonStates();
        }
    });
}

function updatePolishMoveButtonStates() {
    const items = document.querySelectorAll('#polishColumnCustomizerList .customizer-item');
    items.forEach((item, idx) => {
        const upBtn = item.querySelectorAll('.btn-move-col')[0];
        const downBtn = item.querySelectorAll('.btn-move-col')[1];
        if (upBtn) upBtn.disabled = (idx === 0);
        if (downBtn) downBtn.disabled = (idx === items.length - 1);
    });
}

function onPolishCustomizerCheckChange() {
    updatePolishCustomizerCount();
}

function updatePolishCustomizerCount() {
    const total = document.querySelectorAll('#polishColumnCustomizerList .col-toggle-cb').length;
    const checked = document.querySelectorAll('#polishColumnCustomizerList .col-toggle-cb:checked').length;
    const counterEl = document.getElementById('polishCustomizerActiveCount');
    if (counterEl) {
        counterEl.innerText = `${checked} / ${total} સક્રિય`;
    }
}

function setAllPolishColsVisibility(flag) {
    document.querySelectorAll('#polishColumnCustomizerList .col-toggle-cb').forEach(cb => {
        cb.checked = flag;
    });
    updatePolishCustomizerCount();
}

function resetPolishColsToDefault() {
    const allColKeys = Object.keys(MASTER_POLISH_COLUMNS);
    const visibility = {};
    allColKeys.forEach(k => {
        visibility[k] = DEFAULT_VISIBLE_POLISH_COLS.includes(k);
    });
    renderPolishCustomizerList({ order: [...allColKeys], visibility: visibility });
}

function filterPolishCustomizerCols(searchStr) {
    const term = (searchStr || '').trim().toLowerCase();
    document.querySelectorAll('#polishColumnCustomizerList .customizer-item').forEach(li => {
        const text = li.innerText.toLowerCase();
        li.style.display = (term === '' || text.includes(term)) ? '' : 'none';
    });
}

function saveAndApplyPolishCustomizerCols() {
    const listEl = document.getElementById('polishColumnCustomizerList');
    if (!listEl) return;
    const items = listEl.querySelectorAll('.customizer-item');
    const order = [];
    const visibility = {};

    items.forEach(li => {
        const colId = li.dataset.colId;
        order.push(colId);
        const cb = li.querySelector('.col-toggle-cb');
        visibility[colId] = cb ? cb.checked : true;
    });

    const config = { order: order, visibility: visibility };
    localStorage.setItem('kasyap_tbl_cols_' + activePolishCustomizerTableId, JSON.stringify(config));

    // If currently viewing this table, apply changes instantly
    if (activePolishCustomizerTableId === CURRENT_POLISH_TAB) {
        applyPolishTableColumnConfig(CURRENT_POLISH_TAB, config);
    }

    const modalEl = document.getElementById('modalPolishColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
}

function applyPolishTableColumnConfig(tableId, config) {
    const table = document.querySelector('.table-customizable-' + tableId) || document.getElementById('table_polish_' + tableId);
    if (!table || !config || !Array.isArray(config.order)) return;

    // 1. Reorder thead th
    const theadTr = table.querySelector('thead tr');
    if (theadTr) {
        const cbTh = theadTr.querySelector('[data-col="cb"]');
        config.order.forEach(colId => {
            const th = theadTr.querySelector(`[data-col="${colId}"]`);
            if (th) theadTr.appendChild(th);
        });
        const actTh = theadTr.querySelector('[data-col="action"]');
        if (actTh) theadTr.appendChild(actTh);

        if (cbTh) theadTr.prepend(cbTh);
    }

    // 2. Reorder each tbody tr td
    table.querySelectorAll('tbody tr').forEach(tr => {
        const cbTd = tr.querySelector('[data-col="cb"]');
        config.order.forEach(colId => {
            const td = tr.querySelector(`[data-col="${colId}"]`);
            if (td) tr.appendChild(td);
        });
        const actTd = tr.querySelector('[data-col="action"]');
        if (actTd) tr.appendChild(actTd);

        if (cbTd) tr.prepend(cbTd);
    });

    // 3. Toggle column visibility
    Object.keys(MASTER_POLISH_COLUMNS).forEach(colId => {
        const isVis = config.visibility[colId] !== false;
        table.querySelectorAll(`[data-col="${colId}"]`).forEach(el => {
            el.style.display = isVis ? '' : 'none';
        });
    });
}

// Initialization on DOMContentLoaded
document.addEventListener('DOMContentLoaded', function () {
    if (CURRENT_POLISH_TAB === 'parcel_purchase' || CURRENT_POLISH_TAB === 'parcel_stock') {
        const currentConfig = getStoredPolishTableConfig(CURRENT_POLISH_TAB);
        applyPolishTableColumnConfig(CURRENT_POLISH_TAB, currentConfig);
    }
});
</script>

<!-- Modal: Polish GIA કૉલમ્સ કસ્ટમાઇઝેશન (Customize GIA Columns Modal) -->
<div class="modal fade" id="modalPolishGiaColumnCustomizer" tabindex="-1" aria-labelledby="modalPolishGiaColumnCustomizerLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-light border-bottom py-3 px-4">
                <div class="d-flex align-items-center gap-2.5">
                    <span class="p-2 bg-primary-subtle text-primary rounded-3">
                        <?= svg_icon('sliders', '', 20) ?>
                    </span>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="modal-title fw-bold text-dark mb-0" id="modalPolishGiaColumnCustomizerLabel">GIA કૉલમ સેટિંગ્સ</h5>
                            <span class="badge bg-primary text-white font-mono px-2 py-0.5" id="polishGiaCustomizerTableBadge">Polish GIA Purchase</span>
                        </div>
                        <small class="text-muted">જરૂરિયાત મુજબ કૉલમ બતાવો/છુપાવો અને આગળ/પાછળ ક્રમ સેટ કરો. દરેક ટેબલ માટે સ્વતંત્ર સેટિંગ સાચવવામાં આવશે.</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Toolbar: Search + Quick Select + Reset -->
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-3 mb-3 border-bottom">
                    <div class="input-group input-group-sm" style="max-width: 250px;">
                        <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                        <input type="text" id="polishGiaColSearchInput" class="form-control" placeholder="કૉલમ શોધો..." oninput="filterPolishGiaCustomizerCols(this.value)">
                    </div>
                    <div class="d-flex align-items-center gap-1.5 flex-wrap">
                        <button type="button" class="btn btn-xs btn-outline-primary" onclick="setAllPolishGiaColsVisibility(true)">
                            <?= svg_icon('check', 'me-1', 12) ?>બધા બતાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-secondary" onclick="setAllPolishGiaColsVisibility(false)">
                            <?= svg_icon('xmark', 'me-1', 12) ?>બધા છુપાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-danger" onclick="resetPolishGiaColsToDefault()">
                            <?= svg_icon('arrow-rotate-left', 'me-1', 12) ?>ડિફોલ્ટ રીસેટ
                        </button>
                        <span class="badge bg-light text-dark border font-mono px-2 py-1 ms-1" id="polishGiaCustomizerActiveCount">0 / 36 સક્રિય</span>
                    </div>
                </div>

                <div class="alert alert-light border py-2 px-3 small text-muted mb-3 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-primary fw-bold me-1">💡 મદદ:</span>
                        <span>કૉલમ છુપાવવા ચેકબોક્સ અનચેક કરો. ક્રમ બદલવા માટે જમણી બાજુના <strong>▲ ઉપર</strong> અથવા <strong>▼ નીચે</strong> બટન પર ક્લિક કરો અથવા માઉસથી ડ્રેગ કરો.</span>
                    </div>
                </div>

                <!-- Reorderable & Checkable List -->
                <ul class="list-group list-group-flush border rounded-3 p-0" id="polishGiaColumnCustomizerList" style="max-height: 420px; overflow-y: auto;">
                    <!-- Dynamically populated via JS -->
                </ul>
            </div>
            <div class="modal-footer bg-light border-top py-2.5 px-4 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">રદ કરો</button>
                <button type="button" class="btn btn-primary fw-bold px-4 shadow-sm d-inline-flex align-items-center gap-1.5" onclick="saveAndApplyPolishGiaCustomizerCols()">
                    <?= svg_icon('floppy-disk', '', 14) ?>
                    <span>લાગુ કરો અને સાચવો (Apply & Save)</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Polish Parcel Lot Diamonds List -->
<div class="modal fade" id="modalPolishLotDiamonds" tabindex="-1" aria-labelledby="modalPolishLotDiamondsLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl" style="max-width: 950px;">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <div class="modal-header bg-white border-bottom py-3 px-4">
                <div class="d-flex align-items-center gap-2.5">
                    <div class="kpi-icon-tile kpi-icon-purple" style="width: 36px; height: 36px; border-radius: 10px;">
                        <?= svg_icon('gem', '', 18) ?>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="modal-title fw-bold text-dark mb-0" id="modalPolishLotDiamondsLabel">Polish Parcel લોટ વિગત</h5>
                            <span class="badge bg-primary text-white font-mono px-2.5 py-0.5 fs-6" id="pld_lot_no_badge">-</span>
                            <span class="badge bg-secondary-subtle text-dark border font-mono" id="pld_color_tag_badge">-</span>
                        </div>
                        <small class="text-muted" id="pld_lot_desc">આ Polish Parcel લોટમાં રહેલા તમામ ઉત્પાદન / Re-Assort હીરાની સંપૂર્ણ વિગત</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-4 bg-white">
                <!-- Loading State -->
                <div id="pld_loading" class="text-center py-5">
                    <div class="spinner-border text-primary" role="status" style="width: 2.2rem; height: 2.2rem;">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <div class="mt-2 text-muted small">હીરાની વિગત લોડ થઈ રહી છે...</div>
                </div>

                <!-- Error State -->
                <div id="pld_error" class="alert alert-danger py-3 px-4 mb-0" style="display: none;"></div>

                <!-- Content Container -->
                <div id="pld_content" style="display: none;">
                    <!-- Metrics Bar -->
                    <div class="row g-2 mb-3">
                        <div class="col-6 col-md-3">
                            <div class="p-2.5 rounded-3 bg-light border text-center">
                                <small class="text-muted d-block" style="font-size: 0.72rem;">હાજર જથ્થો (Available)</small>
                                <strong class="fs-6 text-dark font-mono" id="pld_stat_avail_pcs">0 Pcs</strong>
                                <div class="small font-mono text-success fw-semibold" id="pld_stat_avail_wt">0.00 ct</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2.5 rounded-3 bg-light border text-center">
                                <small class="text-muted d-block" style="font-size: 0.72rem;">કુલ સ્ટોક (Total Lot)</small>
                                <strong class="fs-6 text-dark font-mono" id="pld_stat_tot_pcs">0 Pcs</strong>
                                <div class="small font-mono text-secondary" id="pld_stat_tot_wt">0.00 ct</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2.5 rounded-3 bg-light border text-center">
                                <small class="text-muted d-block" style="font-size: 0.72rem;">સરેરાશ સાઇઝ (Average Size)</small>
                                <strong class="fs-6 text-primary font-mono" id="pld_stat_avg_size">0.000 ct/pc</strong>
                                <div class="small text-muted font-mono" id="pld_stat_shape">Shape: Round</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2.5 rounded-3 bg-light border text-center">
                                <small class="text-muted d-block" style="font-size: 0.72rem;">વેચાયેલ (Sold)</small>
                                <strong class="fs-6 text-danger font-mono" id="pld_stat_sold_pcs">0 Pcs</strong>
                                <div class="small font-mono text-danger" id="pld_stat_sold_wt">0.00 ct</div>
                            </div>
                        </div>
                    </div>

                    <!-- Rates Card -->
                    <div class="p-2.5 rounded-3 border bg-light-subtle d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 small font-mono">
                        <div>
                            <span class="text-muted me-1">વિઝનરી ભાવ:</span>
                            <strong class="text-purple" id="pld_stat_visionary">₹ 0 / Ct</strong>
                            <span class="text-muted ms-2">(કુલ: <span id="pld_stat_tot_visionary">₹ 0</span>)</span>
                        </div>
                        <div>
                            <span class="text-muted me-1">વેચાણ દર:</span>
                            <strong class="text-dark" id="pld_stat_sale_rate">₹ 0 / Ct</strong>
                        </div>
                    </div>

                    <!-- Diamonds Table -->
                    <div class="table-responsive rounded-3 border">
                        <table class="table table-diamond table-sm mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width: 45px;">#</th>
                                    <th>ડાયમંડ નં. / પેકેટ</th>
                                    <th>બારકોડ</th>
                                    <th>કાપન (Kapan)</th>
                                    <th>Boil બેચ</th>
                                    <th>શેપ</th>
                                    <th class="text-end">Polish વજન</th>
                                    <th class="text-center">સ્થિતિ (Status)</th>
                                    <th class="text-end pe-3">જર્ની</th>
                                </tr>
                            </thead>
                            <tbody id="pld_tbody">
                                <!-- Populated dynamically -->
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="modal-footer py-2 px-4 bg-light border-top d-flex justify-content-between align-items-center">
                <span class="small text-muted font-mono" id="pld_footer_summary">કુલ 0 હીરા</span>
                <button type="button" class="btn btn-sm btn-secondary px-3" data-bs-dismiss="modal">બંધ કરો</button>
            </div>
        </div>
    </div>
</div>

<script>
// Polish GIA Column Configuration Registry & Engine
const MASTER_POLISH_GIA_COLUMNS = <?= json_encode($masterPolishGiaColumns, JSON_UNESCAPED_UNICODE) ?>;
const DEFAULT_VISIBLE_POLISH_GIA_COLS = [
    'serial_no', 'purchase_no', 'packet_no', 'weight', 'shape', 'price', 
    'payment', 'net_payment', 'party_name', 'broker_name', 'due_date', 
    'color_tag', 'clarity', 'polish', 'symmetry', 'fluorescence', 'gia_number', 'visionary_price'
];
let activePolishGiaCustomizerTableId = CURRENT_POLISH_TAB;
let draggedPolishGiaColItem = null;

function getStoredPolishGiaTableConfig(tableId) {
    const storageKey = 'kasyap_tbl_cols_' + tableId;
    const allColKeys = Object.keys(MASTER_POLISH_GIA_COLUMNS);
    try {
        const raw = localStorage.getItem(storageKey);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && Array.isArray(parsed.order) && parsed.visibility) {
                const order = parsed.order.filter(k => allColKeys.includes(k));
                allColKeys.forEach(k => {
                    if (!order.includes(k)) order.push(k);
                });
                return { order: order, visibility: parsed.visibility };
            }
        }
    } catch (e) {
        console.warn('Failed to parse column config for GIA ' + tableId, e);
    }
    const visibility = {};
    allColKeys.forEach(k => {
        visibility[k] = DEFAULT_VISIBLE_POLISH_GIA_COLS.includes(k);
    });
    return { order: [...allColKeys], visibility: visibility };
}

function openPolishGiaColumnCustomizer(tableId) {
    activePolishGiaCustomizerTableId = tableId || CURRENT_POLISH_TAB;
    const tableLabels = {
        'gia_purchase': 'Polish GIA Purchase (ખરીદી)',
        'gia_stock': 'Polish GIA Stock (હાજર સ્ટોક)'
    };
    const badgeEl = document.getElementById('polishGiaCustomizerTableBadge');
    if (badgeEl) badgeEl.innerText = tableLabels[activePolishGiaCustomizerTableId] || activePolishGiaCustomizerTableId;

    const config = getStoredPolishGiaTableConfig(activePolishGiaCustomizerTableId);
    renderPolishGiaCustomizerList(config);

    const searchInput = document.getElementById('polishGiaColSearchInput');
    if (searchInput) searchInput.value = '';

    const modalEl = document.getElementById('modalPolishGiaColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function renderPolishGiaCustomizerList(config) {
    const listEl = document.getElementById('polishGiaColumnCustomizerList');
    if (!listEl) return;
    listEl.innerHTML = '';

    config.order.forEach((colId) => {
        const meta = MASTER_POLISH_GIA_COLUMNS[colId];
        if (!meta) return;
        const isChecked = config.visibility[colId] !== false;

        const li = document.createElement('li');
        li.className = 'list-group-item d-flex align-items-center justify-content-between p-2.5 customizer-item';
        li.dataset.colId = colId;
        li.setAttribute('draggable', 'true');

        li.innerHTML = `
            <div class="d-flex align-items-center gap-2.5 flex-grow-1 overflow-hidden">
                <span class="customizer-drag-handle text-muted cursor-grab" title="ડ્રેગ કરીને ક્રમ બદલો" style="cursor: grab; user-select: none;">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><circle cx="8" cy="4" r="2"/><circle cx="16" cy="4" r="2"/><circle cx="8" cy="12" r="2"/><circle cx="16" cy="12" r="2"/><circle cx="8" cy="20" r="2"/><circle cx="16" cy="20" r="2"/></svg>
                </span>
                <div class="form-check m-0">
                    <input class="form-check-input col-toggle-cb" type="checkbox" id="col_chk_gia_${colId}" data-col-id="${colId}" ${isChecked ? 'checked' : ''} onchange="onPolishGiaCustomizerCheckChange()">
                </div>
                <label for="col_chk_gia_${colId}" class="form-check-label mb-0 cursor-pointer d-flex flex-column text-truncate" style="cursor: pointer;">
                    <span class="fw-semibold text-dark fs-7">${meta.gu}</span>
                    <span class="text-muted font-mono" style="font-size: 0.72rem;">${meta.label}</span>
                </label>
            </div>
            <div class="d-flex align-items-center gap-1.5 ms-2 flex-shrink-0">
                <span class="badge bg-light text-secondary border font-mono small px-1.5 py-0.5 d-none d-sm-inline" style="font-size: 0.68rem;">${meta.cat}</span>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="movePolishGiaCustomizerItem(this, -1)" title="ઉપર ખસેડો (Move Up)">
                    ▲
                </button>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="movePolishGiaCustomizerItem(this, 1)" title="નીચે ખસેડો (Move Down)">
                    ▼
                </button>
            </div>
        `;

        setupPolishGiaDragEvents(li);
        listEl.appendChild(li);
    });

    updatePolishGiaCustomizerCount();
    updatePolishGiaMoveButtonStates();
}

function movePolishGiaCustomizerItem(btn, dir) {
    const li = btn.closest('.customizer-item');
    if (!li) return;
    if (dir === -1) {
        const prev = li.previousElementSibling;
        if (prev) {
            li.parentNode.insertBefore(li, prev);
            updatePolishGiaMoveButtonStates();
        }
    } else if (dir === 1) {
        const next = li.nextElementSibling;
        if (next) {
            li.parentNode.insertBefore(next, li);
            updatePolishGiaMoveButtonStates();
        }
    }
}

function setupPolishGiaDragEvents(li) {
    li.addEventListener('dragstart', function (e) {
        draggedPolishGiaColItem = this;
        this.classList.add('bg-light', 'opacity-50');
        e.dataTransfer.effectAllowed = 'move';
    });
    li.addEventListener('dragend', function () {
        this.classList.remove('bg-light', 'opacity-50');
        draggedPolishGiaColItem = null;
        updatePolishGiaMoveButtonStates();
    });
    li.addEventListener('dragover', function (e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
    });
    li.addEventListener('drop', function (e) {
        e.preventDefault();
        if (draggedPolishGiaColItem && draggedPolishGiaColItem !== this) {
            const list = this.parentNode;
            const allItems = Array.from(list.children);
            const draggedIndex = allItems.indexOf(draggedPolishGiaColItem);
            const targetIndex = allItems.indexOf(this);
            if (draggedIndex < targetIndex) {
                list.insertBefore(draggedPolishGiaColItem, this.nextSibling);
            } else {
                list.insertBefore(draggedPolishGiaColItem, this);
            }
            updatePolishGiaMoveButtonStates();
        }
    });
}

function updatePolishGiaMoveButtonStates() {
    const items = document.querySelectorAll('#polishGiaColumnCustomizerList .customizer-item');
    items.forEach((item, idx) => {
        const upBtn = item.querySelectorAll('.btn-move-col')[0];
        const downBtn = item.querySelectorAll('.btn-move-col')[1];
        if (upBtn) upBtn.disabled = (idx === 0);
        if (downBtn) downBtn.disabled = (idx === items.length - 1);
    });
}

function onPolishGiaCustomizerCheckChange() {
    updatePolishGiaCustomizerCount();
}

function updatePolishGiaCustomizerCount() {
    const total = document.querySelectorAll('#polishGiaColumnCustomizerList .col-toggle-cb').length;
    const checked = document.querySelectorAll('#polishGiaColumnCustomizerList .col-toggle-cb:checked').length;
    const counterEl = document.getElementById('polishGiaCustomizerActiveCount');
    if (counterEl) {
        counterEl.innerText = `${checked} / ${total} સક્રિય`;
    }
}

function setAllPolishGiaColsVisibility(flag) {
    document.querySelectorAll('#polishGiaColumnCustomizerList .col-toggle-cb').forEach(cb => {
        cb.checked = flag;
    });
    updatePolishGiaCustomizerCount();
}

function resetPolishGiaColsToDefault() {
    const allColKeys = Object.keys(MASTER_POLISH_GIA_COLUMNS);
    const visibility = {};
    allColKeys.forEach(k => {
        visibility[k] = DEFAULT_VISIBLE_POLISH_GIA_COLS.includes(k);
    });
    renderPolishGiaCustomizerList({ order: [...allColKeys], visibility: visibility });
}

function filterPolishGiaCustomizerCols(searchStr) {
    const term = (searchStr || '').trim().toLowerCase();
    document.querySelectorAll('#polishGiaColumnCustomizerList .customizer-item').forEach(li => {
        const text = li.innerText.toLowerCase();
        li.style.display = (term === '' || text.includes(term)) ? '' : 'none';
    });
}

function saveAndApplyPolishGiaCustomizerCols() {
    const listEl = document.getElementById('polishGiaColumnCustomizerList');
    if (!listEl) return;
    const items = listEl.querySelectorAll('.customizer-item');
    const order = [];
    const visibility = {};

    items.forEach(li => {
        const colId = li.dataset.colId;
        order.push(colId);
        const cb = li.querySelector('.col-toggle-cb');
        visibility[colId] = cb ? cb.checked : true;
    });

    const config = { order: order, visibility: visibility };
    localStorage.setItem('kasyap_tbl_cols_' + activePolishGiaCustomizerTableId, JSON.stringify(config));

    // If currently viewing this table, apply changes instantly
    if (activePolishGiaCustomizerTableId === CURRENT_POLISH_TAB) {
        applyPolishGiaTableColumnConfig(CURRENT_POLISH_TAB, config);
    }

    const modalEl = document.getElementById('modalPolishGiaColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
}

function applyPolishGiaTableColumnConfig(tableId, config) {
    const table = document.querySelector('.table-customizable-' + tableId) || document.getElementById('table_polish_' + tableId);
    if (!table || !config || !Array.isArray(config.order)) return;

    // 1. Reorder thead th
    const theadTr = table.querySelector('thead tr');
    if (theadTr) {
        const cbTh = theadTr.querySelector('[data-col="cb"]');
        config.order.forEach(colId => {
            const th = theadTr.querySelector(`[data-col="${colId}"]`);
            if (th) theadTr.appendChild(th);
        });
        const actTh = theadTr.querySelector('[data-col="action"]');
        if (actTh) theadTr.appendChild(actTh);

        if (cbTh) theadTr.prepend(cbTh);
    }

    // 2. Reorder each tbody tr td
    table.querySelectorAll('tbody tr').forEach(tr => {
        const cbTd = tr.querySelector('[data-col="cb"]');
        config.order.forEach(colId => {
            const td = tr.querySelector(`[data-col="${colId}"]`);
            if (td) tr.appendChild(td);
        });
        const actTd = tr.querySelector('[data-col="action"]');
        if (actTd) tr.appendChild(actTd);

        if (cbTd) tr.prepend(cbTd);
    });

    // 3. Toggle column visibility
    Object.keys(MASTER_POLISH_GIA_COLUMNS).forEach(colId => {
        const isVis = config.visibility[colId] !== false;
        table.querySelectorAll(`[data-col="${colId}"]`).forEach(el => {
            el.style.display = isVis ? '' : 'none';
        });
    });
}

// Initialization for GIA tables
document.addEventListener('DOMContentLoaded', function () {
    if (CURRENT_POLISH_TAB === 'gia_purchase' || CURRENT_POLISH_TAB === 'gia_stock') {
        const currentGiaConfig = getStoredPolishGiaTableConfig(CURRENT_POLISH_TAB);
        applyPolishGiaTableColumnConfig(CURRENT_POLISH_TAB, currentGiaConfig);
    }
});

function openPolishLotDiamondsModal(stockId, lotNo) {
    var modalEl = document.getElementById('modalPolishLotDiamonds');
    if (!modalEl) return;

    var modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
    modal.show();

    var loadingEl = document.getElementById('pld_loading');
    var errorEl = document.getElementById('pld_error');
    var contentEl = document.getElementById('pld_content');

    if (loadingEl) loadingEl.style.display = '';
    if (errorEl) errorEl.style.display = 'none';
    if (contentEl) contentEl.style.display = 'none';

    document.getElementById('pld_lot_no_badge').textContent = lotNo || ('#' + stockId);

    fetch('<?= BASE_URL ?>/ajax/polish_lot_diamonds.php?stock_id=' + encodeURIComponent(stockId))
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (loadingEl) loadingEl.style.display = 'none';

            if (!data.success) {
                if (errorEl) {
                    errorEl.textContent = data.error || 'ક્ષતિ: ડેટા લોડ થઈ શક્યો નથી.';
                    errorEl.style.display = '';
                }
                return;
            }

            var lot = data.lot || {};
            var diamonds = data.diamonds || [];
            var summary = data.summary || {};

            document.getElementById('pld_lot_no_badge').textContent = lot.packet_no || ('#' + stockId);
            document.getElementById('pld_color_tag_badge').textContent = lot.color_tag || 'WHITE';
            var desc = lot.color_description || '';
            document.getElementById('pld_lot_desc').textContent = desc ? desc : 'આ Polish Parcel લોટમાં રહેલા તમામ ઉત્પાદન / Re-Assort હીરાની સંપૂર્ણ વિગત';

            document.getElementById('pld_stat_avail_pcs').textContent = (lot.available_pcs || 0) + ' Pcs';
            document.getElementById('pld_stat_avail_wt').textContent = (lot.available_weight_fmt || '0.00 ct');
            document.getElementById('pld_stat_tot_pcs').textContent = (lot.total_pcs || 0) + ' Pcs';
            document.getElementById('pld_stat_tot_wt').textContent = (lot.total_weight_fmt || '0.00 ct');
            document.getElementById('pld_stat_avg_size').textContent = (lot.avg_size ? lot.avg_size.toFixed(3) : '0.000') + ' ct/pc';
            document.getElementById('pld_stat_shape').textContent = 'Shape: ' + (lot.shape || 'Round');
            document.getElementById('pld_stat_sold_pcs').textContent = (lot.sold_pcs || 0) + ' Pcs';
            document.getElementById('pld_stat_sold_wt').textContent = (lot.sold_weight_fmt || '0.00 ct');

            document.getElementById('pld_stat_visionary').textContent = lot.visionary_price > 0 ? ('₹ ' + lot.visionary_price_fmt + ' / Ct') : '—';
            document.getElementById('pld_stat_tot_visionary').textContent = lot.total_visionary > 0 ? ('₹ ' + lot.total_visionary_fmt) : '₹ 0';
            document.getElementById('pld_stat_sale_rate').textContent = lot.sale_price > 0 ? ('₹ ' + lot.sale_price_fmt + ' / Ct') : (lot.cost_price > 0 ? ('₹ ' + lot.cost_price_fmt + ' (પડતર)') : '—');

            var tbody = document.getElementById('pld_tbody');
            tbody.innerHTML = '';

            if (diamonds.length === 0) {
                tbody.innerHTML = '<tr><td colspan="9" class="text-center py-4 text-muted">આ લોટમાં સીધા લિંક થયેલા ઉત્પાદન હીરા મળ્યા નથી (સીધો પાર્સલ ખરીદીનો લોટ હોઈ શકે છે).</td></tr>';
            } else {
                diamonds.forEach(function(d, idx) {
                    var tr = document.createElement('tr');
                    tr.innerHTML = '<td class="text-center font-mono text-muted small">' + (idx + 1) + '</td>' +
                        '<td><strong class="font-mono text-dark">' + d.diamond_no + '</strong></td>' +
                        '<td class="font-mono text-muted small">' + d.barcode + '</td>' +
                        '<td class="font-mono small">' + d.kapan_code + '</td>' +
                        '<td class="font-mono small">' + d.boil_batch_no + '</td>' +
                        '<td>' + d.shape + '</td>' +
                        '<td class="text-end font-mono fw-bold text-success">' + d.weight_fmt + '</td>' +
                        '<td class="text-center"><span class="badge ' + d.status_class + ' font-mono px-2 py-0.5" style="font-size:0.72rem;">' + d.status_text + '</span></td>' +
                        '<td class="text-end pe-3">' +
                            '<a href="' + d.journey_url + '" class="btn btn-xs btn-outline-secondary py-0.5 px-1.5" target="_blank" title="ડાયમંડ જર્ની જુઓ">' +
                                '<?= svg_icon("clock-rotate-left", "", 11) ?>' +
                            '</a>' +
                        '</td>';
                    tbody.appendChild(tr);
                });
            }

            document.getElementById('pld_footer_summary').textContent = 'કુલ ' + diamonds.length + ' હીરા લિંક થયેલ છે • વજન: ' + (summary.weight_fmt || '0.00 ct');
            if (contentEl) contentEl.style.display = '';
        })
        .catch(function(err) {
            if (loadingEl) loadingEl.style.display = 'none';
            if (errorEl) {
                errorEl.textContent = 'નેટવર્ક ક્ષતિ: ' + err.message;
                errorEl.style.display = '';
            }
        });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
