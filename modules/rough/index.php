<?php
/**
 * Rough Hub (રફ વેપાર મેનેજમેન્ટ) - Unified Purchases, Sales, Kapan/Assort & Live Stock
 * Kasyap Diamond ERP - Surat & Mumbai
 * Executive AeuxGlobal / Donezo Design
 */

declare(strict_types=1);

$tab = trim((string)($_GET['tab'] ?? 'purchase'));
if (!in_array($tab, ['purchase', 'stock', 'kapan_assort', 'rough_jangad', 'sell'], true)) {
    $tab = 'purchase';
}

$pageTitle = match($tab) {
    'purchase'     => 'Rough ખરીદી',
    'stock'        => 'Rough સ્ટોક',
    'kapan_assort' => 'કાપન & એસોર્ટ',
    'rough_jangad' => 'Rough જાંગડ',
    'sell'         => 'Rough વેચાણ'
};

require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();

// Period & Custom Date Range Filtering
$period   = trim((string)($_GET['period'] ?? 'fy'));
$fromDate = !empty($_GET['from_date']) ? trim((string)$_GET['from_date']) : null;
$toDate   = !empty($_GET['to_date']) ? trim((string)$_GET['to_date']) : null;
$periodInfo   = get_filter_period_dates($period, $fromDate, $toDate);
$activePeriod = $periodInfo['period'];
$purDateFrom  = $periodInfo['from_date'];
$purDateTo    = $periodInfo['to_date'];
$fyLabel      = $periodInfo['fy_label'];

$rpDateSql = "";
$rpDateParams = [];
if ($purDateFrom && $purDateTo) {
    $rpDateSql = " AND purchase_date BETWEEN ? AND ?";
    $rpDateParams = [$purDateFrom, $purDateTo];
}

$rsDateSql = "";
$rsDateParams = [];
if ($purDateFrom && $purDateTo) {
    $rsDateSql = " AND sale_date BETWEEN ? AND ?";
    $rsDateParams = [$purDateFrom, $purDateTo];
}

$rjDateSql = "";
$rjDateParams = [];
if ($purDateFrom && $purDateTo) {
    $rjDateSql = " AND jv.issue_date BETWEEN ? AND ?";
    $rjDateParams = [$purDateFrom, $purDateTo];
}

// 1. Live Aggregates for Top Cards (Respecting Period / Custom Date Range)
$rpStmt = $pdo->prepare("
    SELECT 
        COUNT(*) as bills,
        COALESCE(SUM(pcs), 0) as pcs,
        COALESCE(SUM(weight), 0) as weight,
        COALESCE(SUM(available_weight), 0) as avail_weight,
        COALESCE(SUM(net_payment), 0) as total_amount
    FROM rough_purchases
    WHERE status != 'merged' $rpDateSql
");
$rpStmt->execute($rpDateParams);
$rpStats = $rpStmt->fetch(PDO::FETCH_ASSOC);

$rsStmt = $pdo->prepare("
    SELECT 
        COUNT(*) as bills,
        COALESCE(SUM(pcs), 0) as pcs,
        COALESCE(SUM(weight), 0) as weight,
        COALESCE(SUM(net_amount), 0) as total_amount
    FROM rough_sales
    WHERE 1=1 $rsDateSql
");
$rsStmt->execute($rsDateParams);
$rsStats = $rsStmt->fetch(PDO::FETCH_ASSOC);

// Rough Stock: Lots with available weight (હજુ શરૂ બાકી)
$rStockStats = $pdo->query("
    SELECT 
        COUNT(*) as total_lots,
        COALESCE(SUM(available_pcs), 0) as avail_pcs,
        COALESCE(SUM(available_weight), 0) as avail_weight,
        COALESCE(SUM(available_weight * price_per_carat_inr), 0) as total_value
    FROM rough_purchases
    WHERE available_weight > 0 OR status IN ('in_stock', 'pending')
")->fetch(PDO::FETCH_ASSOC);

$totPurchaseWeight = (float)($rpStats['weight'] ?? 0);
$totPurchasePcs    = (int)($rpStats['pcs'] ?? 0);
$totPurchaseBills  = (int)($rpStats['bills'] ?? 0);
$totPurchaseAmount = (float)($rpStats['total_amount'] ?? 0);

$totSaleWeight     = (float)($rsStats['weight'] ?? 0);
$totSalePcs        = (int)($rsStats['pcs'] ?? 0);
$totSaleBills      = (int)($rsStats['bills'] ?? 0);
$totSaleAmount     = (float)($rsStats['total_amount'] ?? 0);

$totRStockWeight   = (float)($rStockStats['avail_weight'] ?? 0);
$totRStockPcs      = (int)($rStockStats['avail_pcs'] ?? 0);
$totRStockLots     = (int)($rStockStats['total_lots'] ?? 0);
$totRStockValue    = (float)($rStockStats['total_value'] ?? 0);

// Actual Assorted / In Process weight from assort_tasks
$actualAssortedWeight = (float)$pdo->query("SELECT COALESCE(SUM(total_input_weight), 0) FROM assort_tasks")->fetchColumn();
$totAssortedWeight = $actualAssortedWeight > 0 ? $actualAssortedWeight : max(0.0, round($totPurchaseWeight - $totRStockWeight, 3));
$totAssortedLots   = (int)$pdo->query("SELECT COUNT(*) FROM rough_purchases WHERE status = 'assorted' OR (status != 'merged' AND available_weight < weight)")->fetchColumn();

// Rough Jangad Aggregates (Issued, Returned, Sold & Pending on Memo)
$rjStatsStmt = $pdo->prepare("
    SELECT 
        COUNT(DISTINCT jv.id) as vouchers_count,
        COUNT(ji.id) as total_items,
        COALESCE(SUM(ji.issued_pcs), 0) as issued_pcs,
        COALESCE(SUM(ji.issued_weight), 0) as issued_weight,
        COALESCE(SUM(ji.returned_pcs), 0) as returned_pcs,
        COALESCE(SUM(ji.returned_weight), 0) as returned_weight,
        COALESCE(SUM(ji.sold_pcs), 0) as sold_pcs,
        COALESCE(SUM(ji.sold_weight), 0) as sold_weight,
        COALESCE(SUM(GREATEST(0, ji.issued_weight - COALESCE(ji.returned_weight, 0) - COALESCE(ji.sold_weight, 0))), 0) as pending_weight,
        COALESCE(SUM(GREATEST(0, ji.issued_pcs - COALESCE(ji.returned_pcs, 0) - COALESCE(ji.sold_pcs, 0))), 0) as pending_pcs,
        COALESCE(SUM(ji.total_amount), 0) as total_value
    FROM jangad_items ji
    JOIN jangad_vouchers jv ON ji.jangad_id = jv.id
    WHERE (ji.item_type = 'rough_packet' OR ji.rough_purchase_id IS NOT NULL) $rjDateSql
");
$rjStatsStmt->execute($rjDateParams);
$rjStats = $rjStatsStmt->fetch(PDO::FETCH_ASSOC);

$totRoughJangadWeight        = (float)($rjStats['issued_weight'] ?? 0);
$totRoughJangadPendingWeight = (float)($rjStats['pending_weight'] ?? 0);
$totRoughJangadPcs           = (int)($rjStats['issued_pcs'] ?? 0);
$totRoughJangadPendingPcs    = (int)($rjStats['pending_pcs'] ?? 0);
$totRoughJangadVouchers      = (int)($rjStats['vouchers_count'] ?? 0);
$totRoughJangadValue         = (float)($rjStats['total_value'] ?? 0);

// Search & Filter
$search = trim((string)($_GET['search'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$tagFilter = trim((string)($_GET['tag'] ?? ''));
$processTagFilter = trim((string)($_GET['process_tag'] ?? ''));
$standDollarFilter = trim((string)($_GET['stand_dollar'] ?? ''));

$allTags = get_all_tags();
$allProcessTags = get_all_process_tags();

if ($tab === 'purchase') {
    $sql = "SELECT rp.*, p.party_name, b.party_name as broker_name, mp.purchase_no as merged_into_no,
                   COALESCE(ast.completed_assort_count, 0) as completed_assort_count,
                   COALESCE(ast.total_assort_count, 0) as total_assort_count
            FROM rough_purchases rp
            JOIN parties p ON rp.party_id = p.id
            LEFT JOIN parties b ON rp.broker_id = b.id
            LEFT JOIN rough_purchases mp ON rp.merged_into_id = mp.id
            LEFT JOIN (
                SELECT rough_purchase_id,
                       SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_assort_count,
                       COUNT(*) as total_assort_count
                FROM assort_tasks
                WHERE rough_purchase_id IS NOT NULL
                GROUP BY rough_purchase_id
            ) ast ON ast.rough_purchase_id = rp.id
            WHERE 1=1";
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (rp.purchase_no LIKE ? OR p.party_name LIKE ? OR rp.product_description LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND rp.status = ?";
        $params[] = $statusFilter;
    }
    if (!empty($tagFilter)) {
        $sql .= " AND rp.tag = ?";
        $params[] = $tagFilter;
    }
    if (!empty($processTagFilter)) {
        $sql .= " AND rp.process_tag = ?";
        $params[] = $processTagFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    }
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND rp.purchase_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    $sql .= " ORDER BY rp.purchase_date DESC, rp.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allPurchases = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagDataBuy = get_pagination_data(count($allPurchases), 25);
    $purchases = array_slice($allPurchases, $pagDataBuy['offset'], $pagDataBuy['per_page']);

} elseif ($tab === 'sell') {
    $sql = "SELECT rs.*, p.party_name, b.party_name as broker_name,
                   rp.id as purchase_id, rp.purchase_no, rp.party_id as supplier_id, supp.party_name as supplier_name,
                   rp.destination, rp.safe, rp.dabba, rp.tag, rp.process_tag, rp.color_tag, rp.color_description,
                   ap.part_name, at.task_no as assort_task_no
            FROM rough_sales rs
            JOIN parties p ON rs.party_id = p.id
            LEFT JOIN parties b ON rs.broker_id = b.id
            LEFT JOIN rough_purchases rp ON rs.rough_purchase_id = rp.id
            LEFT JOIN parties supp ON rp.party_id = supp.id
            LEFT JOIN assort_parts ap ON rs.assort_part_id = ap.id
            LEFT JOIN assort_tasks at ON ap.assort_task_id = at.id
            WHERE 1=1";
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (rs.invoice_no LIKE ? OR p.party_name LIKE ? OR rp.purchase_no LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND rs.payment_status = ?";
        $params[] = $statusFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((rs.payment_currency = 'USD' OR COALESCE(rs.dollar_per_carat, 0) > 0) AND COALESCE(rs.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((rs.payment_currency = 'USD' OR COALESCE(rs.dollar_per_carat, 0) > 0) AND COALESCE(rs.dollar_rate, 0) <= 0)";
    }
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND rs.sale_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    $sql .= " ORDER BY rs.sale_date DESC, rs.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allSales = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagDataSell = get_pagination_data(count($allSales), 25);
    $sales = array_slice($allSales, $pagDataSell['offset'], $pagDataSell['per_page']);

} elseif ($tab === 'kapan_assort') {
    $sql = "SELECT at.*, 
                   rp.id as rough_purchase_id, rp.purchase_no, rp.purchase_date, rp.destination, rp.safe, rp.dabba, 
                   rp.tag, rp.process_tag, rp.color_tag, rp.color_description, rp.dollar_per_carat, rp.dollar_rate, 
                   rp.price_per_carat_inr, rp.payment_amount, rp.ac_percent, rp.brokerage_amount, rp.gst_amount, 
                   rp.net_payment, rp.due_days, rp.due_date, rp.chukvya_date, rp.brokerage_chukvya_date, 
                   rp.payment_currency,
                   p.party_name, b.party_name as broker_name,
                   k.kapan_code
            FROM assort_tasks at
            LEFT JOIN rough_purchases rp ON at.rough_purchase_id = rp.id
            LEFT JOIN parties p ON rp.party_id = p.id
            LEFT JOIN parties b ON rp.broker_id = b.id
            LEFT JOIN kapans k ON (k.rough_purchase_id = rp.id)
            WHERE 1=1";
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (at.task_no LIKE ? OR rp.purchase_no LIKE ? OR p.party_name LIKE ? OR at.lot_no LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND at.status = ?";
        $params[] = $statusFilter;
    }
    if (!empty($tagFilter)) {
        $sql .= " AND rp.tag = ?";
        $params[] = $tagFilter;
    }
    if (!empty($processTagFilter)) {
        $sql .= " AND rp.process_tag = ?";
        $params[] = $processTagFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    }
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND at.assort_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    $sql .= " ORDER BY at.assort_date DESC, at.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allAssortTasks = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagDataAssort = get_pagination_data(count($allAssortTasks), 25);
    $assortTasks = array_slice($allAssortTasks, $pagDataAssort['offset'], $pagDataAssort['per_page']);

} elseif ($tab === 'rough_jangad') {
    $sql = "SELECT jv.*, p.party_name, p.city, b.party_name as broker_name,
                   COUNT(ji.id) as rj_items_count,
                   COALESCE(SUM(ji.issued_pcs), 0) as rj_issued_pcs,
                   COALESCE(SUM(ji.issued_weight), 0) as rj_issued_weight,
                   COALESCE(SUM(ji.returned_pcs), 0) as rj_returned_pcs,
                   COALESCE(SUM(ji.returned_weight), 0) as rj_returned_weight,
                   COALESCE(SUM(ji.sold_pcs), 0) as rj_sold_pcs,
                   COALESCE(SUM(ji.sold_weight), 0) as rj_sold_weight,
                   COALESCE(SUM(GREATEST(0, ji.issued_weight - COALESCE(ji.returned_weight, 0) - COALESCE(ji.sold_weight, 0))), 0) as rj_pending_weight,
                   COALESCE(SUM(GREATEST(0, ji.issued_pcs - COALESCE(ji.returned_pcs, 0) - COALESCE(ji.sold_pcs, 0))), 0) as rj_pending_pcs,
                   COALESCE(SUM(ji.total_amount), 0) as rj_total_amount
            FROM jangad_vouchers jv
            JOIN parties p ON jv.party_id = p.id
            LEFT JOIN parties b ON jv.broker_id = b.id
            JOIN jangad_items ji ON ji.jangad_id = jv.id
            WHERE (ji.item_type = 'rough_packet' OR ji.rough_purchase_id IS NOT NULL)";
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (jv.jangad_no LIKE ? OR p.party_name LIKE ? OR b.party_name LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($statusFilter)) {
        $sql .= " AND jv.status = ?";
        $params[] = $statusFilter;
    }
    if ($purDateFrom && $purDateTo) {
        $sql .= " AND jv.issue_date BETWEEN ? AND ?";
        $params[] = $purDateFrom;
        $params[] = $purDateTo;
    }
    $sql .= " GROUP BY jv.id ORDER BY jv.issue_date DESC, jv.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allRoughJangads = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagDataRoughJangad = get_pagination_data(count($allRoughJangads), 25);
    $roughJangads = array_slice($allRoughJangads, $pagDataRoughJangad['offset'], $pagDataRoughJangad['per_page']);

} else {
    // TAB === 'stock': Rough Stock (હજુ શરૂ બાકી)
    $safeFilter = trim((string)($_GET['safe'] ?? ''));
    $dabbaFilter = trim((string)($_GET['dabba'] ?? ''));

    $sql = "SELECT rp.*, p.party_name, b.party_name as broker_name,
            (rp.weight - COALESCE(rp.available_weight, 0)) as used_weight
            FROM rough_purchases rp
            JOIN parties p ON rp.party_id = p.id
            LEFT JOIN parties b ON rp.broker_id = b.id
            WHERE 1=1";
    $params = [];
    if (!empty($search)) {
        $sql .= " AND (rp.purchase_no LIKE ? OR p.party_name LIKE ? OR rp.product_description LIKE ?)";
        $term = "%$search%";
        $params = array_merge($params, [$term, $term, $term]);
    }
    if (!empty($safeFilter)) {
        $sql .= " AND rp.safe = ?";
        $params[] = $safeFilter;
    }
    if (!empty($dabbaFilter)) {
        $sql .= " AND rp.dabba = ?";
        $params[] = $dabbaFilter;
    }
    if (!empty($tagFilter)) {
        $sql .= " AND rp.tag = ?";
        $params[] = $tagFilter;
    }
    if (!empty($processTagFilter)) {
        $sql .= " AND rp.process_tag = ?";
        $params[] = $processTagFilter;
    }
    if ($standDollarFilter === '1') {
        $sql .= " AND ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    } elseif ($standDollarFilter === '0') {
        $sql .= " AND NOT ((rp.payment_currency = 'USD' OR COALESCE(rp.dollar_per_carat, 0) > 0) AND COALESCE(rp.dollar_rate, 0) <= 0)";
    }
    if ($statusFilter === 'in_stock') {
        $sql .= " AND (rp.available_weight > 0 OR rp.status = 'in_stock')";
    } elseif ($statusFilter === 'assorted') {
        $sql .= " AND rp.status = 'assorted'";
    } elseif (!empty($statusFilter)) {
        $sql .= " AND rp.status = ?";
        $params[] = $statusFilter;
    }
    $sql .= " ORDER BY (rp.available_weight > 0) DESC, rp.purchase_date DESC, rp.id DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $allRoughStockLots = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $pagDataStock = get_pagination_data(count($allRoughStockLots), 25);
    $roughStockLots = array_slice($allRoughStockLots, $pagDataStock['offset'], $pagDataStock['per_page']);

    $allSafes = $pdo->query("SELECT DISTINCT safe FROM rough_purchases WHERE safe IS NOT NULL AND safe != '' ORDER BY safe ASC")->fetchAll(PDO::FETCH_COLUMN);
    $allDabbas = $pdo->query("SELECT DISTINCT dabba FROM rough_purchases WHERE dabba IS NOT NULL AND dabba != '' ORDER BY dabba ASC")->fetchAll(PDO::FETCH_COLUMN);
}

// 26 Master Columns Registry (Gujarati + English + Default State)
$masterRoughColumns = [
    'serial_no'           => ['label' => 'SR NO',               'gu' => 'ક્રમ',              'align' => 'text-center', 'cat' => 'ઓળખ'],
    'purchase_no'         => ['label' => 'PURCHASE NO',          'gu' => 'ખરીદી નં',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'purchase_date'       => ['label' => 'PURCHASE DATE',        'gu' => 'તારીખ',            'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'packet_no'           => ['label' => 'PACKET NO',            'gu' => 'પેકેટ નં',         'align' => 'text-start',  'cat' => 'ઓળખ'],
    'destination'         => ['label' => 'Destination',          'gu' => 'ડેસ્ટિનેશન',       'align' => 'text-start',  'cat' => 'સ્થાન'],
    'safe'                => ['label' => 'Safe',                 'gu' => 'સેફ',              'align' => 'text-center', 'cat' => 'સ્થાન'],
    'dabba'               => ['label' => 'Dabba',                'gu' => 'ડબ્બો',            'align' => 'text-center', 'cat' => 'સ્થાન'],
    'tag'                 => ['label' => 'TAG',                  'gu' => 'ટેગ',              'align' => 'text-nowrap', 'cat' => 'ટેગ'],
    'process_tag'         => ['label' => 'PROCESS TAG',          'gu' => 'પ્રોસેસ',          'align' => 'text-nowrap', 'cat' => 'ટેગ'],
    'pc'                  => ['label' => 'PC',                   'gu' => 'નંગ',              'align' => 'text-end',    'cat' => 'જથ્થો'],
    'weight'              => ['label' => 'WEIGHT',               'gu' => 'વજન',              'align' => 'text-end',    'cat' => 'જથ્થો'],
    'avg_size'            => ['label' => 'AVG SIZE',             'gu' => 'સરેરાશ',           'align' => 'text-end',    'cat' => 'જથ્થો'],
    'price'               => ['label' => 'PRICE',                'gu' => 'ભાવ/Ct',           'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'payment'             => ['label' => 'PAYMENT',              'gu' => 'પેમેન્ટ',          'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'less'                => ['label' => 'LESS(%)',              'gu' => 'લેસ (%)',          'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'brokerage'           => ['label' => 'BROKERAGE',            'gu' => 'દલાલી',            'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'gst'                 => ['label' => 'GST',                  'gu' => 'GST',              'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'net_payment'         => ['label' => 'NET PAYMENT',          'gu' => 'નેટ રકમ',          'align' => 'text-end',    'cat' => 'ભાવ & રકમ'],
    'party_name'          => ['label' => 'PARTY NAME',           'gu' => 'પાર્ટી',           'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'broker_name'         => ['label' => 'BROKER NAME',          'gu' => 'દલાલ',             'align' => 'text-start',  'cat' => 'પાર્ટી / દલાલ'],
    'due_days'            => ['label' => 'DUE DAYS',             'gu' => 'મુદત',             'align' => 'text-center', 'cat' => 'તારીખ & મુદત'],
    'due_date'            => ['label' => 'DUE DATE',             'gu' => 'મુદત તા.',         'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'payment_paid_date'   => ['label' => 'PAID DATE',            'gu' => 'ચુકવણી તા.',       'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'brokerage_paid_date' => ['label' => 'BROKERAGE PAID',       'gu' => 'દલાલી તા.',        'align' => 'text-nowrap', 'cat' => 'તારીખ & મુદત'],
    'color_tag'           => ['label' => 'COLOR TAG',            'gu' => 'કલર ટેગ',          'align' => 'text-nowrap', 'cat' => 'કલર'],
    'color_descriptions'  => ['label' => 'COLOR DESCRIPTIONS',   'gu' => 'કલર વિગત',        'align' => 'text-start',  'cat' => 'કલર'],
];

function render_rough_cell(string $col, array $row, string $tabType, int $srNo): string {
    switch ($col) {
        case 'serial_no':
            return '<td data-col="serial_no" class="text-center font-mono text-muted small">' . $srNo . '</td>';

        case 'purchase_no':
            $ind = render_stand_dollar_indicator($row);
            if ($tabType === 'purchase') {
                $mergedHtml = ($row['status'] === 'merged') 
                    ? '<span class="badge bg-secondary-subtle text-secondary border font-mono ms-1 small" style="font-size: 0.70rem;">🔀 #' . e($row['merged_into_no'] ?? (string)$row['merged_into_id']) . '</span>' 
                    : '';
                $isAssortDone = ($row['status'] === 'assorted' || (int)($row['completed_assort_count'] ?? 0) > 0 || ((float)($row['available_weight'] ?? 0) <= 0.0005 && $row['status'] !== 'merged'));
                $isInAssort = ($row['status'] === 'in_assort' || ((int)($row['total_assort_count'] ?? 0) > 0 && !$isAssortDone));
                $assortBadge = '';
                if ($row['status'] !== 'merged') {
                    if ($isAssortDone) {
                        $assortBadge = ' <span class="badge bg-purple-subtle text-purple border font-mono ms-1 small" style="font-size: 0.68rem;" title="એસોર્ટિંગ પૂર્ણ થયેલ">✓ Assort Done</span>';
                    } elseif ($isInAssort) {
                        $assortBadge = ' <span class="badge bg-warning-subtle text-warning-emphasis border font-mono ms-1 small" style="font-size: 0.68rem;" title="એસોર્ટિંગ ચાલુ">⚙️ In Assort</span>';
                    } else {
                        $assortBadge = ' <span class="badge bg-light text-secondary border font-mono ms-1 small" style="font-size: 0.68rem;" title="એસોર્ટિંગ બાકી">⏳ Assort Pending</span>';
                    }
                }
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/rough_purchase/view.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a>' . $mergedHtml . $assortBadge . '</td>';
            } elseif ($tabType === 'stock') {
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/rough_purchase/view.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">#' . e($row['purchase_no']) . '</a></td>';
            } elseif ($tabType === 'kapan_assort') {
                $sub = !empty($row['purchase_no']) ? '<div class="small text-muted font-mono"><a href="' . BASE_URL . '/modules/rough_purchase/view.php?id=' . ($row['rough_purchase_id'] ?? $row['purchase_id'] ?? '') . '" class="text-muted text-decoration-none">Lot #' . e($row['purchase_no']) . '</a></div>' : '';
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/assort/view.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">' . e($row['task_no']) . '</a>' . $sub . '</td>';
            } else { // sell
                $sub = !empty($row['purchase_no']) ? '<div class="small text-muted font-mono"><a href="' . BASE_URL . '/modules/rough_purchase/view.php?id=' . ($row['purchase_id'] ?? '') . '" class="text-muted text-decoration-none">Lot #' . e($row['purchase_no']) . '</a></div>' : '';
                return '<td data-col="purchase_no" class="font-mono fw-bold text-nowrap">' . $ind . '<a href="' . BASE_URL . '/modules/rough_sales/view.php?id=' . $row['id'] . '" class="text-primary text-decoration-none">' . e($row['invoice_no']) . '</a>' . $sub . '</td>';
            }

        case 'purchase_date':
            $date = $row['purchase_date'] ?? $row['sale_date'] ?? $row['assort_date'] ?? null;
            return '<td data-col="purchase_date" class="text-nowrap font-mono small">' . (!empty($date) ? format_date($date) : '—') . '</td>';

        case 'packet_no':
            $pkt = $row['lot_no'] ?? $row['part_name'] ?? $row['purchase_no'] ?? '—';
            return '<td data-col="packet_no" class="font-mono text-dark fw-semibold text-nowrap">' . e((string)$pkt) . '</td>';

        case 'destination':
            $dest = $row['destination'] ?? '—';
            return '<td data-col="destination" class="small text-muted">' . e((string)$dest) . '</td>';

        case 'safe':
            $safe = $row['safe'] ?? '';
            return '<td data-col="safe" class="text-center font-mono">' . (!empty($safe) ? '<span class="badge bg-primary-subtle text-primary border border-primary-subtle">' . e($safe) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'dabba':
            $dabba = $row['dabba'] ?? '';
            return '<td data-col="dabba" class="text-center font-mono">' . (!empty($dabba) ? '<span class="badge bg-light text-dark border">' . e($dabba) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'tag':
            $tag = $row['tag'] ?? ($tabType === 'sell' ? 'Sell' : 'Rough');
            return '<td data-col="tag" class="text-nowrap">' . render_tag_badge($tag) . '</td>';

        case 'process_tag':
            $ptag = $row['process_tag'] ?? ($tabType === 'sell' ? 'Rough Sell' : 'Assort');
            return '<td data-col="process_tag" class="text-nowrap">' . render_process_tag_badge($ptag) . '</td>';

        case 'pc':
            $pcs = (int)($row['available_pcs'] ?? $row['pcs'] ?? $row['total_input_pcs'] ?? 0);
            return '<td data-col="pc" class="text-end font-mono">' . number_format($pcs) . '</td>';

        case 'weight':
            $wt = (float)($row['available_weight'] ?? $row['weight'] ?? $row['total_input_weight'] ?? 0);
            return '<td data-col="weight" class="text-end font-mono fw-bold text-dark">' . format_carat($wt) . '</td>';

        case 'avg_size':
            $pcs = (int)($row['available_pcs'] ?? $row['pcs'] ?? $row['total_input_pcs'] ?? 0);
            $wt = (float)($row['available_weight'] ?? $row['weight'] ?? $row['total_input_weight'] ?? 0);
            $avg = ($pcs > 0 && $wt > 0) ? ($wt / $pcs) : 0;
            return '<td data-col="avg_size" class="text-end font-mono text-dark fw-semibold">' . ($avg > 0 ? number_format($avg, 3) : '—') . '</td>';

        case 'price':
            if (is_stand_dollar($row)) {
                $usd = (float)($row['dollar_per_carat'] ?? 0);
                return '<td data-col="price" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ભાવ દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usd, 2) . '</span></td>';
            } else {
                $inr = (float)($row['price_per_carat_inr'] ?? $row['lot_rate'] ?? 0);
                return '<td data-col="price" class="text-end font-mono"><span class="font-mono text-dark fw-semibold">' . format_inr($inr) . '</span></td>';
            }

        case 'payment':
            if (is_stand_dollar($row)) {
                $usd = (float)($row['dollar_per_carat'] ?? 0);
                $wt = (float)($row['weight'] ?? $row['total_input_weight'] ?? 0);
                $usdVal = $usd * $wt;
                return '<td data-col="payment" class="text-end font-mono"><span class="badge bg-danger-subtle text-danger border border-danger-subtle font-mono fw-bold px-2 py-1" title="Stand Dollar: ચુકવણી દર બાકી"><span class="stand-dollar-dot me-1"></span>$' . number_format($usdVal, 2) . ' <small class="text-muted">(દર બાકી)</small></span></td>';
            } else {
                $pay = (float)($row['payment_amount'] ?? ($row['price_per_carat_inr'] ?? 0) * ($row['weight'] ?? 0));
                return '<td data-col="payment" class="text-end font-mono"><span class="font-mono text-dark fw-bold">' . format_inr($pay) . '</span></td>';
            }

        case 'less':
            $ac = (float)($row['ac_percent'] ?? 0);
            return '<td data-col="less" class="text-end font-mono">' . ($ac > 0 ? number_format($ac, 2) . '%' : '<span class="text-muted">—</span>') . '</td>';

        case 'brokerage':
            $brk = (float)($row['brokerage_amount'] ?? 0);
            return '<td data-col="brokerage" class="text-end font-mono">' . ($brk > 0 ? format_inr($brk) : '<span class="text-muted">—</span>') . '</td>';

        case 'gst':
            $gst = (float)($row['gst_amount'] ?? $row['ac_gst_amount'] ?? 0);
            return '<td data-col="gst" class="text-end font-mono">' . ($gst > 0 ? format_inr($gst) : '<span class="text-muted">—</span>') . '</td>';

        case 'net_payment':
            if (is_stand_dollar($row)) {
                return '<td data-col="net_payment" class="text-end font-mono"><span class="text-muted small">દર બાકી</span></td>';
            } else {
                $net = (float)($row['net_payment'] ?? $row['net_amount'] ?? $row['total_lot_value'] ?? 0);
                return '<td data-col="net_payment" class="text-end font-mono fw-bold text-success">' . format_inr($net) . '</td>';
            }

        case 'party_name':
            $p = $row['party_name'] ?? '—';
            return '<td data-col="party_name" class="fw-semibold text-dark text-nowrap">' . e((string)$p) . '</td>';

        case 'broker_name':
            $b = $row['broker_name'] ?? '—';
            return '<td data-col="broker_name" class="text-muted text-nowrap">' . e((string)$b) . '</td>';

        case 'due_days':
            $dd = (int)($row['due_days'] ?? 0);
            return '<td data-col="due_days" class="text-center font-mono">' . ($dd > 0 ? $dd . ' d' : '<span class="text-muted">—</span>') . '</td>';

        case 'due_date':
            $ddate = $row['due_date'] ?? null;
            return '<td data-col="due_date" class="font-mono text-nowrap small">' . (!empty($ddate) ? format_date($ddate) : '<span class="text-muted">—</span>') . '</td>';

        case 'payment_paid_date':
            $ppDate = $row['chukvya_date'] ?? $row['received_date'] ?? null;
            return '<td data-col="payment_paid_date" class="font-mono text-nowrap small">' . (!empty($ppDate) ? format_date($ppDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'brokerage_paid_date':
            $bpDate = $row['brokerage_chukvya_date'] ?? null;
            return '<td data-col="brokerage_paid_date" class="font-mono text-nowrap small">' . (!empty($bpDate) ? format_date($bpDate) : '<span class="text-muted">—</span>') . '</td>';

        case 'color_tag':
            $ct = $row['color_tag'] ?? '';
            return '<td data-col="color_tag" class="text-nowrap">' . (!empty($ct) ? '<span class="badge bg-secondary-subtle text-dark border px-2 py-1">' . e($ct) . '</span>' : '<span class="text-muted">—</span>') . '</td>';

        case 'color_descriptions':
            $cd = $row['color_description'] ?? '';
            return '<td data-col="color_descriptions" class="small text-truncate" style="max-width: 170px;" title="' . e($cd) . '">' . (!empty($cd) ? e($cd) : '<span class="text-muted">—</span>') . '</td>';

        default:
            return '<td data-col="' . e($col) . '">—</td>';
    }
}
?>

<?= render_page_header(
    'Rough (રફ)',
    '',
    'shapes',
    match($tab) {
        'purchase' => '
            <a href="' . BASE_URL . '/modules/rough_purchase/import.php" class="btn btn-outline-success">' . svg_icon('file-excel', '', 15) . 'બલ્ક આયાત (Excel)</a>
            <a href="' . BASE_URL . '/modules/reports/export.php?type=rough_purchase' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-secondary">' . svg_icon('file-arrow-down', '', 15) . 'Export</a>
            <a href="' . BASE_URL . '/modules/rough_sales/create.php" class="btn btn-outline-primary">' . svg_icon('plus', '', 15) . 'નવું વેચાણ</a>
            <a href="' . BASE_URL . '/modules/rough_purchase/create.php" class="btn btn-primary">' . svg_icon('plus', '', 15) . 'નવી ખરીદી</a>
        ',
        'sell' => '
            <a href="' . BASE_URL . '/modules/reports/export.php?type=rough_sales' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-secondary">' . svg_icon('file-arrow-down', '', 15) . 'Export</a>
            <a href="' . BASE_URL . '/modules/jangad/create.php?type=rough" class="btn btn-outline-dark">' . svg_icon('gem', '', 15) . 'Rough Jangad</a>
            <a href="' . BASE_URL . '/modules/rough_purchase/create.php" class="btn btn-outline-primary">' . svg_icon('plus', '', 15) . 'નવી ખરીદી</a>
            <a href="' . BASE_URL . '/modules/rough_sales/create.php" class="btn btn-primary">' . svg_icon('plus', '', 15) . 'નવું વેચાણ</a>
        ',
        'kapan_assort' => '
            <a href="' . BASE_URL . '/modules/assort/index.php" class="btn btn-outline-secondary">' . svg_icon('layer-group', '', 15) . 'પૂર્ણ Assort રજિસ્ટર</a>
            <a href="' . BASE_URL . '/modules/kapan/create.php" class="btn btn-outline-primary">' . svg_icon('scissors', '', 15) . 'નવો કાપન</a>
            <a href="' . BASE_URL . '/modules/assort/create.php" class="btn btn-primary">' . svg_icon('plus', '', 15) . 'નવો એસોર્ટ ટાસ્ક</a>
        ',
        'rough_jangad' => '
            <a href="' . BASE_URL . '/modules/reports/export.php?type=jangad&category=memo_party' . (!empty($_SERVER['QUERY_STRING']) ? '&' . htmlspecialchars($_SERVER['QUERY_STRING']) : '') . '" class="btn btn-outline-secondary">' . svg_icon('file-arrow-down', '', 15) . 'Export</a>
            <a href="' . BASE_URL . '/modules/jangad/index.php" class="btn btn-outline-secondary">' . svg_icon('arrow-left', '', 15) . 'તમામ જાંગડ</a>
            <a href="' . BASE_URL . '/modules/jangad/create.php?type=rough" class="btn btn-primary">' . svg_icon('plus', '', 15) . '+ નવું Rough Jangad</a>
        ',
        'stock' => '
            <a href="' . BASE_URL . '/modules/rough_purchase/import.php" class="btn btn-outline-success">' . svg_icon('file-excel', '', 15) . 'બલ્ક આયાત (Excel)</a>
            <a href="' . BASE_URL . '/modules/jangad/create.php?type=rough" class="btn btn-outline-dark">' . svg_icon('gem', '', 15) . 'Rough Jangad</a>
            <a href="' . BASE_URL . '/modules/rough_sales/create.php" class="btn btn-outline-primary">' . svg_icon('plus', '', 15) . 'નવું વેચાણ</a>
            <a href="' . BASE_URL . '/modules/rough_purchase/create.php" class="btn btn-outline-secondary">' . svg_icon('plus', '', 15) . 'નવી ખરીદી</a>
            <a href="' . BASE_URL . '/modules/kapan/create.php" class="btn btn-primary">' . svg_icon('scissors', '', 15) . 'નવો કાપન</a>
        '
    }
) ?>

<?php
$periodQueryStr = '&period=' . urlencode($activePeriod) . ($activePeriod === 'custom' && $purDateFrom && $purDateTo ? '&from_date=' . urlencode($purDateFrom) . '&to_date=' . urlencode($purDateTo) : '');
?>

<!-- Period Switcher & Custom Date Filter Toolbar -->
<div class="finora-card p-2.5 mb-3">
    <div class="d-flex flex-wrap align-items-center justify-content-start gap-2">
        <?= render_period_filter_toolbar($activePeriod, $purDateFrom, $purDateTo, BASE_URL . '/modules/rough/index.php', ['tab' => $tab]) ?>
    </div>
</div>

<!-- Top Category Cards: 5 Cards (ROUGH PURCHASE = ROUGH STOCK + ASSORT & KAPAN + ROUGH JANGAD + ROUGH SELL) -->
<div class="row g-2.5 mb-3">
    <!-- 1. Rough Purchase -->
    <div class="col-12 col-sm-6 col-md-4 col-xl">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=purchase<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'purchase' ? 'kpi-tone-blue' : 'bg-white border' ?> h-100">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div class="kpi-icon-tile kpi-icon-blue"><?= svg_icon('shapes', '', 19) ?></div>
                    <span class="kpi-arrow-wrap"><?= svg_icon('chevron-right', '', 16) ?></span>
                </div>
                <div class="kpi-label">Rough Purchase</div>
                <div class="kpi-value"><?= format_carat($totPurchaseWeight) ?></div>
                <div class="d-flex align-items-center gap-2 mt-2">
                    <span class="finora-pill finora-pill-blue"><?= number_format($totPurchasePcs) ?> Pcs</span>
                    <span class="kpi-subtext"><?= $totPurchaseBills ?> બિલો</span>
                </div>
                <div class="mt-1.5 pt-1.5 border-top d-flex justify-content-between small text-muted font-mono">
                    <span>ખરીદી રકમ:</span>
                    <strong class="text-dark"><?= format_inr($totPurchaseAmount) ?></strong>
                </div>
            </div>
        </a>
    </div>

    <!-- 2. Rough Stock -->
    <div class="col-12 col-sm-6 col-md-4 col-xl">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=stock<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'stock' ? 'kpi-tone-green' : 'bg-white border' ?> h-100">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div class="kpi-icon-tile kpi-icon-green"><?= svg_icon('boxes-stacked', '', 19) ?></div>
                    <span class="kpi-arrow-wrap"><?= svg_icon('chevron-right', '', 16) ?></span>
                </div>
                <div class="kpi-label">Rough Stock</div>
                <div class="kpi-value text-success"><?= format_carat($totRStockWeight) ?></div>
                <div class="d-flex align-items-center gap-2 mt-2">
                    <span class="finora-pill finora-pill-green"><?= number_format($totRStockPcs) ?> Pcs</span>
                    <span class="kpi-subtext"><?= $totRStockLots ?> લૉટ્સ હાજર</span>
                </div>
                <div class="mt-1.5 pt-1.5 border-top d-flex justify-content-between small text-muted font-mono">
                    <span>સ્ટોક રકમ:</span>
                    <strong class="text-success"><?= format_inr($totRStockValue) ?></strong>
                </div>
            </div>
        </a>
    </div>

    <!-- 3. Assort & Kapan -->
    <div class="col-12 col-sm-6 col-md-4 col-xl">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=kapan_assort<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'kapan_assort' ? 'kpi-tone-purple' : 'bg-white border' ?> h-100">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div class="kpi-icon-tile kpi-icon-purple"><?= svg_icon('layer-group', '', 19) ?></div>
                    <span class="kpi-arrow-wrap"><?= svg_icon('chevron-right', '', 16) ?></span>
                </div>
                <div class="kpi-label">Assort &amp; Kapan</div>
                <div class="kpi-value text-primary"><?= format_carat($totAssortedWeight) ?></div>
                <div class="d-flex align-items-center gap-2 mt-2">
                    <span class="finora-pill finora-pill-purple"><?= $totAssortedLots ?> લૉટ્સ ઇશ્યુ</span>
                    <span class="kpi-subtext">ઉત્પાદનમાં ચાલુ</span>
                </div>
                <div class="mt-1.5 pt-1.5 border-top d-flex justify-content-between small text-muted font-mono">
                    <span>સ્ટેજ:</span>
                    <span class="text-primary fw-semibold">એસોર્ટ / મેકિંગ</span>
                </div>
            </div>
        </a>
    </div>

    <!-- 4. Rough Jangad -->
    <div class="col-12 col-sm-6 col-md-4 col-xl">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=rough_jangad<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'rough_jangad' ? 'kpi-tone-rose' : 'bg-white border' ?> h-100">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div class="kpi-icon-tile kpi-icon-rose"><?= svg_icon('file-invoice', '', 19) ?></div>
                    <span class="kpi-arrow-wrap"><?= svg_icon('chevron-right', '', 16) ?></span>
                </div>
                <div class="kpi-label">Rough Jangad</div>
                <div class="kpi-value text-danger"><?= format_carat($totRoughJangadPendingWeight) ?></div>
                <div class="d-flex align-items-center gap-2 mt-2">
                    <span class="finora-pill finora-pill-rose"><?= number_format($totRoughJangadPendingPcs) ?> Pcs બાકી</span>
                    <span class="kpi-subtext"><?= $totRoughJangadVouchers ?> વાઉચર્સ</span>
                </div>
                <div class="mt-1.5 pt-1.5 border-top d-flex justify-content-between small text-muted font-mono">
                    <span>જાંગડ રકમ:</span>
                    <strong class="text-dark"><?= format_inr($totRoughJangadValue) ?></strong>
                </div>
            </div>
        </a>
    </div>

    <!-- 5. Rough Sell -->
    <div class="col-12 col-sm-6 col-md-4 col-xl">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=sell<?= $periodQueryStr ?>" class="text-decoration-none d-block h-100">
            <div class="stat-card-finora <?= $tab === 'sell' ? 'kpi-tone-amber' : 'bg-white border' ?> h-100">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div class="kpi-icon-tile kpi-icon-amber"><?= svg_icon('hand-holding-dollar', '', 19) ?></div>
                    <span class="kpi-arrow-wrap"><?= svg_icon('chevron-right', '', 16) ?></span>
                </div>
                <div class="kpi-label">Rough Sell</div>
                <div class="kpi-value text-warning-emphasis"><?= format_carat($totSaleWeight) ?></div>
                <div class="d-flex align-items-center gap-2 mt-2">
                    <span class="finora-pill finora-pill-amber"><?= number_format($totSalePcs) ?> Pcs</span>
                    <span class="kpi-subtext"><?= $totSaleBills ?> બિલો</span>
                </div>
                <div class="mt-1.5 pt-1.5 border-top d-flex justify-content-between small text-muted font-mono">
                    <span>વેચાણ રકમ:</span>
                    <strong class="text-dark"><?= format_inr($totSaleAmount) ?></strong>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- Executive Reconciliation Strip (ROUGH PURCHASE = ROUGH STOCK + ASSORT & KAPAN + ROUGH JANGAD + ROUGH SELL) -->
<div class="alert alert-light border rounded-3 py-2 px-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2 shadow-sm" style="background: #f8fafc;">
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-primary px-2 py-1"><?= svg_icon('scale-balanced', 'me-1', 13) ?>રફ મેળ (Reconciliation)</span>
        <span class="small text-muted d-none d-md-inline">કુલ ખરીદીમાંથી સ્ટોક, પ્રોસેસ, જાંગડ અને વેચાણની ચોક્કસ ગણતરી:</span>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2 font-mono small">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=purchase<?= $periodQueryStr ?>" class="text-decoration-none" title="ROUGH PURCHASE">
            <span class="badge <?= $tab === 'purchase' ? 'bg-primary text-white shadow-xs' : 'bg-white text-dark border' ?>">ROUGH PURCHASE: <strong><?= format_carat($totPurchaseWeight) ?></strong></span>
        </a>
        <span class="fw-bold fs-6 text-muted">=</span>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=stock<?= $periodQueryStr ?>" class="text-decoration-none" title="ROUGH STOCK">
            <span class="badge <?= $tab === 'stock' ? 'bg-success text-white shadow-xs' : 'bg-success-subtle text-success border border-success-subtle' ?>">ROUGH STOCK: <strong><?= format_carat($totRStockWeight) ?></strong></span>
        </a>
        <span class="fw-bold fs-6 text-muted">+</span>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=kapan_assort<?= $periodQueryStr ?>" class="text-decoration-none" title="ASSORT & KAPAN">
            <span class="badge <?= $tab === 'kapan_assort' ? 'bg-primary text-white shadow-xs' : 'bg-primary-subtle text-primary border border-primary-subtle' ?>">ASSORT &amp; KAPAN: <strong><?= format_carat($totAssortedWeight) ?></strong></span>
        </a>
        <span class="fw-bold fs-6 text-muted">+</span>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=rough_jangad<?= $periodQueryStr ?>" class="text-decoration-none" title="ROUGH JANGAD">
            <span class="badge <?= $tab === 'rough_jangad' ? 'bg-danger text-white shadow-xs' : 'bg-danger-subtle text-danger border border-danger-subtle' ?>">ROUGH JANGAD: <strong><?= format_carat($totRoughJangadPendingWeight) ?></strong></span>
        </a>
        <span class="fw-bold fs-6 text-muted">+</span>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=sell<?= $periodQueryStr ?>" class="text-decoration-none" title="ROUGH SELL">
            <span class="badge <?= $tab === 'sell' ? 'bg-warning text-dark shadow-xs' : 'bg-warning-subtle text-warning-emphasis border border-warning-subtle' ?>">ROUGH SELL: <strong><?= format_carat($totSaleWeight) ?></strong></span>
        </a>
    </div>
</div>

<!-- Tab Switcher Navigation Pills (ROUGH PURCHASE | ROUGH STOCK | ASSORT & KAPAN | ROUGH JANGAD | ROUGH SELL) -->
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div class="btn-group border location-capsule-track" role="group">
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=purchase<?= $periodQueryStr ?>" class="btn btn-sm rounded-pill px-3 py-1.5 fw-bold <?= $tab === 'purchase' ? 'btn-primary shadow-xs' : 'btn-light text-secondary' ?>">
            <?= svg_icon('shapes', 'me-1') ?>📦 ROUGH PURCHASE
        </a>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=stock<?= $periodQueryStr ?>" class="btn btn-sm rounded-pill px-3 py-1.5 fw-bold <?= $tab === 'stock' ? 'btn-primary shadow-xs' : 'btn-light text-secondary' ?>">
            <?= svg_icon('boxes-stacked', 'me-1') ?>🗄️ ROUGH STOCK
        </a>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=kapan_assort<?= $periodQueryStr ?>" class="btn btn-sm rounded-pill px-3 py-1.5 fw-bold <?= $tab === 'kapan_assort' ? 'btn-primary shadow-xs' : 'btn-light text-secondary' ?>">
            <?= svg_icon('layer-group', 'me-1') ?>⚙️ ASSORT &amp; KAPAN
        </a>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=rough_jangad<?= $periodQueryStr ?>" class="btn btn-sm rounded-pill px-3 py-1.5 fw-bold <?= $tab === 'rough_jangad' ? 'btn-primary shadow-xs' : 'btn-light text-secondary' ?>">
            <?= svg_icon('file-invoice', 'me-1') ?>📄 ROUGH JANGAD
            <?php if ($totRoughJangadPendingWeight > 0): ?>
                <span class="badge bg-danger text-white ms-1 rounded-pill"><?= format_carat($totRoughJangadPendingWeight) ?></span>
            <?php endif; ?>
        </a>
        <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=sell<?= $periodQueryStr ?>" class="btn btn-sm rounded-pill px-3 py-1.5 fw-bold <?= $tab === 'sell' ? 'btn-primary shadow-xs' : 'btn-light text-secondary' ?>">
            <?= svg_icon('hand-holding-dollar', 'me-1') ?>💰 ROUGH SELL
        </a>
    </div>
    <span class="badge bg-light text-dark font-mono border py-2 px-3">
        <?= svg_icon('layer-group', 'me-1 text-muted') ?>સક્રિય ટૅબ: <strong><?= strtoupper(str_replace('_', ' ', $tab)) ?></strong>
    </span>
</div>

<?php if ($tab === 'purchase'): ?>
    <div class="finora-card mb-4">
        <div class="finora-card-header flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h6 class="finora-card-title mb-0">Rough Purchase રજિસ્ટર</h6>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5" onclick="openColumnCustomizer('purchase')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary d-none shadow-sm rounded-pill" id="btn_open_merge_modal" onclick="openMergeModal()">
                    <?= svg_icon('code-merge', 'me-1', 14) ?>ખરીદી મર્જ કરો (<span id="merge_selected_count">0</span>)
                </button>
            </div>
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="tab" value="purchase">
                <input type="hidden" name="period" value="<?= e($activePeriod) ?>">
                <?php if ($activePeriod === 'custom' && $purDateFrom && $purDateTo): ?>
                    <input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>">
                    <input type="hidden" name="to_date" value="<?= e($purDateTo) ?>">
                <?php endif; ?>
                <div class="input-group input-group-sm" style="width: 200px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ખરીદી નં, પાર્ટી..." value="<?= e($search) ?>">
                </div>
                <select name="tag" class="form-select form-select-sm" style="width: 130px;" onchange="this.form.submit()">
                    <option value="">બધા TAG</option>
                    <?php foreach ($allTags as $tg): ?>
                        <option value="<?= e($tg['name']) ?>" <?= $tagFilter === $tg['name'] ? 'selected' : '' ?>><?= e($tg['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="process_tag" class="form-select form-select-sm" style="width: 145px;" onchange="this.form.submit()">
                    <option value="">બધા PROCESS TAG</option>
                    <?php foreach ($allProcessTags as $ptg): ?>
                        <option value="<?= e($ptg['name']) ?>" <?= $processTagFilter === $ptg['name'] ? 'selected' : '' ?>><?= e($ptg['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="status" class="form-select form-select-sm" style="width: 120px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="in_stock" <?= $statusFilter === 'in_stock' ? 'selected' : '' ?>>In Stock</option>
                    <option value="in_assort" <?= $statusFilter === 'in_assort' ? 'selected' : '' ?>>In Assort</option>
                    <option value="assorted" <?= $statusFilter === 'assorted' ? 'selected' : '' ?>>Assorted</option>
                    <option value="merged" <?= $statusFilter === 'merged' ? 'selected' : '' ?>>Merged (મર્જ)</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો (All)</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || !empty($tagFilter) || !empty($processTagFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=purchase" class="btn btn-sm btn-outline-danger" title="રીસેટ ફિલ્ટર"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 table-customizable-purchase" id="table_rough_purchase">
                    <thead>
                        <tr>
                            <th data-col="cb" class="ps-3 text-center" style="width: 40px;">
                                <input type="checkbox" class="form-check-input" id="check_all_purchases" title="બધી પસંદ કરો">
                            </th>
                            <?php foreach ($masterRoughColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($purchases)): ?>
                            <tr><td colspan="30" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-primary"><?= svg_icon('boxes-stacked', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ Rough ખરીદી રેકોર્ડ નથી.</div><small class="text-muted">નવી ખરીદી નોંધવા 'નવી Rough ખરીદી' બટન દબાવો.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($purchases as $idx => $rp): 
                                $srNo = $pagDataBuy['offset'] + $idx + 1;
                                $isMerged = ($rp['status'] === 'merged');
                                $isAssortDone = ($rp['status'] === 'assorted' || (int)($rp['completed_assort_count'] ?? 0) > 0 || ((float)$rp['available_weight'] <= 0.0005 && !$isMerged));
                                $isInAssort = ($rp['status'] === 'in_assort' || ((int)($rp['total_assort_count'] ?? 0) > 0 && !$isAssortDone));
                            ?>
                                <tr class="<?= $isMerged ? 'opacity-75 bg-light-subtle' : ($isAssortDone ? 'bg-light-subtle' : '') ?>">
                                    <td data-col="cb" class="ps-3 text-center">
                                        <?php if ($isMerged): ?>
                                            <span class="text-muted small" title="આ ખરીદી પહેલેથી જ મર્જ થયેલી છે">—</span>
                                        <?php elseif ($isAssortDone): ?>
                                            <span class="badge bg-secondary-subtle text-secondary border font-mono small" style="font-size: 0.68rem; padding: 2px 5px;" title="આ રફનું એસોર્ટિંગ પૂર્ણ થઈ ગયું હોવાથી મર્જ કરી શકાશે નહીં">🔒 Assort Done</span>
                                        <?php elseif ($isInAssort): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border font-mono small" style="font-size: 0.68rem; padding: 2px 5px;" title="આ રફ એસોર્ટ પ્રોસેસમાં હોવાથી મર્જ કરી શકાશે નહીં">🔒 In Assort</span>
                                        <?php else: ?>
                                            <input type="checkbox" class="form-check-input purchase-select-cb" 
                                                value="<?= $rp['id'] ?>"
                                                data-id="<?= $rp['id'] ?>"
                                                data-purchase-no="<?= e($rp['purchase_no']) ?>"
                                                data-party="<?= e($rp['party_name']) ?>"
                                                data-weight="<?= (float)$rp['weight'] ?>"
                                                data-avail-weight="<?= (float)$rp['available_weight'] ?>"
                                                data-pcs="<?= (int)$rp['pcs'] ?>"
                                                data-price="<?= (float)$rp['price_per_carat_inr'] ?>"
                                                data-net="<?= (float)$rp['net_payment'] ?>"
                                                data-date="<?= format_date($rp['purchase_date']) ?>">
                                        <?php endif; ?>
                                    </td>
                                    <?php foreach (array_keys($masterRoughColumns) as $colKey): ?>
                                        <?= render_rough_cell($colKey, $rp, 'purchase', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <?php if ($rp['status'] !== 'merged' && (float)$rp['available_weight'] > 0): ?>
                                                <a href="<?= BASE_URL ?>/modules/assort/create.php?rough_id=<?= $rp['id'] ?>" class="btn btn-xs btn-success text-white d-inline-flex align-items-center gap-1 shadow-sm px-2" title="ભાગ પાડો (Assort)">
                                                    <?= svg_icon('layer-group', '', 12) ?>
                                                    <span>એસોર્ટ</span>
                                                </a>
                                            <?php endif; ?>
                                            <a href="<?= BASE_URL ?>/modules/rough_purchase/view.php?id=<?= $rp['id'] ?>" class="btn btn-xs btn-outline-primary" title="જુઓ"><?= svg_icon('eye', '', 13) ?></a>
                                            <?php if ($rp['status'] !== 'merged'): ?>
                                                <a href="<?= BASE_URL ?>/modules/rough_purchase/edit.php?id=<?= $rp['id'] ?>" class="btn btn-xs btn-outline-secondary" title="એડિટ"><?= svg_icon('pen-to-square', '', 13) ?></a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagDataBuy, BASE_URL . '/modules/rough/index.php', ['tab' => 'purchase'] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($tagFilter) ? ['tag' => $tagFilter] : []) + (!empty($processTagFilter) ? ['process_tag' => $processTagFilter] : [])) ?>
        </div>
    </div>

<?php elseif ($tab === 'sell'): ?>
    <div class="finora-card mb-4">
        <div class="finora-card-header flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h6 class="finora-card-title mb-0">Rough Sell રજિસ્ટર</h6>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5" onclick="openColumnCustomizer('sell')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
            </div>
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="tab" value="sell">
                <input type="hidden" name="period" value="<?= e($activePeriod) ?>">
                <?php if ($activePeriod === 'custom' && $purDateFrom && $purDateTo): ?>
                    <input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>">
                    <input type="hidden" name="to_date" value="<?= e($purDateTo) ?>">
                <?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ઇન્વોઇસ નં, પાર્ટી..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો (All)</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=sell" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 table-customizable-sell" id="table_rough_sell">
                    <thead>
                        <tr>
                            <?php foreach ($masterRoughColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sales)): ?>
                            <tr><td colspan="30" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-success"><?= svg_icon('file-invoice', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ Rough વેચાણ રેકોર્ડ નથી.</div><small class="text-muted">નવું વેચાણ નોંધવા 'નવું વેચાણ' બટન દબાવો.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($sales as $idx => $s): 
                                $srNo = $pagDataSell['offset'] + $idx + 1;
                            ?>
                                <tr>
                                    <?php foreach (array_keys($masterRoughColumns) as $colKey): ?>
                                        <?= render_rough_cell($colKey, $s, 'sell', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/rough_sales/view.php?id=<?= $s['id'] ?>" class="btn btn-xs btn-outline-primary py-1 px-2" title="સંપૂર્ણ હિસ્ટ્રી / વિગત જુઓ">
                                                <?= svg_icon('eye', 'me-1', 12) ?>હિસ્ટ્રી
                                            </a>
                                            <a href="<?= BASE_URL ?>/modules/rough_sales/edit.php?id=<?= $s['id'] ?>" class="btn btn-xs btn-outline-secondary py-1 px-2" title="એડિટ">
                                                <?= svg_icon('pen-to-square', 'me-1', 12) ?>એડિટ
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagDataSell, BASE_URL . '/modules/rough/index.php', ['tab' => 'sell'] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : [])) ?>
        </div>
    </div>

<?php elseif ($tab === 'kapan_assort'): ?>
    <div class="finora-card mb-4">
        <div class="finora-card-header flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h6 class="finora-card-title mb-0">કાપન & એસોર્ટ રજિસ્ટર (In Process)</h6>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5" onclick="openColumnCustomizer('kapan_assort')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
            </div>
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="tab" value="kapan_assort">
                <input type="hidden" name="period" value="<?= e($activePeriod) ?>">
                <?php if ($activePeriod === 'custom' && $purDateFrom && $purDateTo): ?>
                    <input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>">
                    <input type="hidden" name="to_date" value="<?= e($purDateTo) ?>">
                <?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="ટાસ્ક નં, લોટ, પાર્ટી..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending (ચાલુ)</option>
                    <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed (પૂર્ણ)</option>
                </select>
                <select name="tag" class="form-select form-select-sm" style="width: 130px;" onchange="this.form.submit()">
                    <option value="">બધા TAG</option>
                    <?php foreach ($allTags as $tg): ?>
                        <option value="<?= e($tg['name']) ?>" <?= $tagFilter === $tg['name'] ? 'selected' : '' ?>><?= e($tg['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="process_tag" class="form-select form-select-sm" style="width: 145px;" onchange="this.form.submit()">
                    <option value="">બધા PROCESS TAG</option>
                    <?php foreach ($allProcessTags as $ptg): ?>
                        <option value="<?= e($ptg['name']) ?>" <?= $processTagFilter === $ptg['name'] ? 'selected' : '' ?>><?= e($ptg['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો (All)</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter) || !empty($tagFilter) || !empty($processTagFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=kapan_assort" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 table-customizable-kapan_assort" id="table_rough_kapan_assort">
                    <thead>
                        <tr>
                            <?php foreach ($masterRoughColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($assortTasks)): ?>
                            <tr><td colspan="30" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-warning"><?= svg_icon('fire-burner', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ કાપન & એસોર્ટ ટાસ્ક રેકોર્ડ નથી.</div><small class="text-muted">કાપન એસોર્ટ શરૂ કરવા 'નવું કાપન & એસોર્ટ' બટન દબાવો.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($assortTasks as $idx => $atRow): 
                                $srNo = $pagDataAssort['offset'] + $idx + 1;
                            ?>
                                <tr>
                                    <?php foreach (array_keys($masterRoughColumns) as $colKey): ?>
                                        <?= render_rough_cell($colKey, $atRow, 'kapan_assort', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/assort/view.php?id=<?= $atRow['id'] ?>" class="btn btn-xs btn-outline-primary" title="જુઓ"><?= svg_icon('eye', '', 13) ?></a>
                                            <a href="<?= BASE_URL ?>/modules/assort/edit.php?id=<?= $atRow['id'] ?>" class="btn btn-xs btn-outline-secondary" title="એડિટ"><?= svg_icon('pen-to-square', '', 13) ?></a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagDataAssort, BASE_URL . '/modules/rough/index.php', ['tab' => 'kapan_assort'] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($tagFilter) ? ['tag' => $tagFilter] : []) + (!empty($processTagFilter) ? ['process_tag' => $processTagFilter] : [])) ?>
        </div>
    </div>

<?php elseif ($tab === 'rough_jangad'): ?>
    <!-- TAB === 'rough_jangad': Rough Jangad Register -->
    <div class="finora-card mb-4">
        <div class="finora-card-header flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h6 class="finora-card-title mb-0">Rough Jangad રજિસ્ટર (રફ જાંગડ મેમો)</h6>
                <span class="badge bg-danger-subtle text-danger border font-mono small">
                    કુલ બાકી: <strong><?= format_carat($totRoughJangadPendingWeight) ?></strong> (<?= $totRoughJangadPendingPcs ?> Pcs)
                </span>
                <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=rough" class="btn btn-sm btn-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5 ms-2">
                    <?= svg_icon('plus', '', 14) ?>
                    <span class="fw-semibold">+ નવું Rough Jangad</span>
                </a>
            </div>
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="tab" value="rough_jangad">
                <input type="hidden" name="period" value="<?= e($activePeriod) ?>">
                <?php if ($activePeriod === 'custom' && $purDateFrom && $purDateTo): ?>
                    <input type="hidden" name="from_date" value="<?= e($purDateFrom) ?>">
                    <input type="hidden" name="to_date" value="<?= e($purDateTo) ?>">
                <?php endif; ?>
                <div class="input-group input-group-sm" style="width: 220px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="જાંગડ નં, પાર્ટી, દલાલ..." value="<?= e($search) ?>">
                </div>
                <select name="status" class="form-select form-select-sm" style="width: 155px;" onchange="this.form.submit()">
                    <option value="">બધી સ્થિતિ (Status)</option>
                    <option value="issued" <?= $statusFilter === 'issued' ? 'selected' : '' ?>>બાકી (Pending Issue)</option>
                    <option value="partially_returned" <?= $statusFilter === 'partially_returned' ? 'selected' : '' ?>>અંશતઃ પરત</option>
                    <option value="returned" <?= $statusFilter === 'returned' ? 'selected' : '' ?>>પૂર્ણ પરત (Completed)</option>
                </select>
                <?php if (!empty($search) || !empty($statusFilter)): ?>
                    <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=rough_jangad" class="btn btn-sm btn-outline-danger" title="Reset"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0" id="table_rough_jangad">
                    <thead>
                        <tr>
                            <th class="text-center" style="width: 50px;">ક્રમ</th>
                            <th>Jangad નંબર</th>
                            <th>ઇસ્યુ તારીખ</th>
                            <th>પાર્ટી / ગ્રાહક</th>
                            <th>દલાલ</th>
                            <th class="text-center">આઇટમ્સ / Pcs</th>
                            <th class="text-end">ઇસ્યુ વજન (Ct)</th>
                            <th class="text-center">પરત તારીખ</th>
                            <th class="text-end">પરત વજન</th>
                            <th class="text-end">વેચેલ વજન</th>
                            <th class="text-end">પેન્ડિંગ વજન</th>
                            <th class="text-end">માંગ રકમ</th>
                            <th class="text-center">સ્થિતિ</th>
                            <th class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($roughJangads)): ?>
                            <tr>
                                <td colspan="14" class="text-center py-5 text-muted">
                                    <div class="py-3">
                                        <?= svg_icon('file-invoice', 'text-muted mb-2', 36) ?>
                                        <div class="fw-semibold text-dark">કોઈ Rough Jangad રેકોર્ડ મળ્યો નથી.</div>
                                        <a href="<?= BASE_URL ?>/modules/jangad/create.php?type=rough" class="btn btn-sm btn-primary rounded-pill px-3 shadow-sm">
                                            <?= svg_icon('plus', 'me-1', 14) ?>+ નવું Rough Jangad બનાવો
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($roughJangads as $idx => $rj): 
                                $srNo = $pagDataRoughJangad['offset'] + $idx + 1;
                                $pendWt = (float)$rj['rj_pending_weight'];
                                $pendPcs = (int)$rj['rj_pending_pcs'];
                            ?>
                                <tr>
                                    <td class="text-center font-mono text-muted small"><?= $srNo ?></td>
                                    <td>
                                        <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= $rj['id'] ?>" class="fw-bold font-mono text-primary text-decoration-none">
                                            <?= e($rj['jangad_no']) ?>
                                        </a>
                                    </td>
                                    <td class="font-mono text-nowrap small"><?= format_date($rj['issue_date']) ?></td>
                                    <td>
                                        <strong class="text-dark"><?= e($rj['party_name']) ?></strong>
                                        <?php if (!empty($rj['city'])): ?>
                                            <small class="text-muted d-block"><?= e($rj['city']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= !empty($rj['broker_name']) ? e($rj['broker_name']) : '<span class="text-muted">Direct</span>' ?>
                                    </td>
                                    <td class="text-center font-mono small">
                                        <?= (int)$rj['rj_items_count'] ?> લૉટ / <?= (int)$rj['rj_issued_pcs'] ?> Pcs
                                    </td>
                                    <td class="text-end font-mono fw-bold text-dark"><?= format_carat((float)$rj['rj_issued_weight']) ?></td>
                                    <td class="text-center font-mono small text-muted">
                                        <?= !empty($rj['expected_return_date']) ? format_date($rj['expected_return_date']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono text-success">
                                        <?= (float)$rj['rj_returned_weight'] > 0 ? format_carat((float)$rj['rj_returned_weight']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono text-primary">
                                        <?= (float)$rj['rj_sold_weight'] > 0 ? format_carat((float)$rj['rj_sold_weight']) : '—' ?>
                                    </td>
                                    <td class="text-end font-mono fw-bold <?= $pendWt > 0.0005 ? 'text-danger' : 'text-muted' ?>">
                                        <?= format_carat($pendWt) ?>
                                    </td>
                                    <td class="text-end font-mono fw-semibold text-dark">
                                        <?= (float)$rj['rj_total_amount'] > 0 ? format_inr((float)$rj['rj_total_amount']) : '—' ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($rj['status'] === 'returned' || $pendWt <= 0.0005): ?>
                                            <span class="finora-pill finora-pill-green">પૂર્ણ પરત</span>
                                        <?php elseif ($rj['status'] === 'partially_returned' || (float)$rj['rj_returned_weight'] > 0 || (float)$rj['rj_sold_weight'] > 0): ?>
                                            <span class="finora-pill finora-pill-amber">અંશતઃ પરત</span>
                                        <?php else: ?>
                                            <span class="finora-pill finora-pill-rose">બાકી (Pending)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= $rj['id'] ?>" class="btn btn-xs btn-outline-primary" title="જુઓ">
                                                <?= svg_icon('eye', '', 13) ?>
                                            </a>
                                            <?php if ($pendWt > 0.0005): ?>
                                                <a href="<?= BASE_URL ?>/modules/jangad/return.php?id=<?= $rj['id'] ?>" class="btn btn-xs btn-outline-success" title="પરત જમા / સેટલમેન્ટ">
                                                    <?= svg_icon('rotate-left', '', 13) ?>
                                                </a>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <?php if (!empty($roughJangads)): ?>
                        <tfoot class="table-light fw-bold font-mono" style="background: #f8fafc; border-top: 2px solid #cbd5e1;">
                            <tr>
                                <td colspan="6" class="text-end text-dark">કુલ સમરી:</td>
                                <td class="text-end font-mono text-dark"><?= format_carat($totRoughJangadWeight) ?></td>
                                <td></td>
                                <td class="text-end font-mono text-success"><?= format_carat((float)($rjStats['returned_weight'] ?? 0)) ?></td>
                                <td class="text-end font-mono text-primary"><?= format_carat((float)($rjStats['sold_weight'] ?? 0)) ?></td>
                                <td class="text-end font-mono text-danger"><?= format_carat($totRoughJangadPendingWeight) ?></td>
                                <td class="text-end font-mono text-dark"><?= format_inr($totRoughJangadValue) ?></td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>
            <?= render_table_pagination($pagDataRoughJangad, BASE_URL . '/modules/rough/index.php', ['tab' => 'rough_jangad'] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : [])) ?>
        </div>
    </div>

<?php else: ?>
    <!-- TAB === 'stock': Rough Stock (હજુ શરૂ બાકી) -->
    <div class="finora-card mb-4">
        <div class="finora-card-header flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h6 class="finora-card-title mb-0">Rough Stock રજિસ્ટર (હાજર સ્ટોક)</h6>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 shadow-2xs d-inline-flex align-items-center gap-1.5" onclick="openColumnCustomizer('stock')">
                    <?= svg_icon('sliders', '', 14) ?>
                    <span class="fw-semibold">⚙️ કૉલમ્સ કસ્ટમાઇઝ</span>
                </button>
            </div>
            <form method="GET" action="" class="d-flex flex-wrap gap-2 align-items-center mb-0">
                <input type="hidden" name="tab" value="stock">
                <div class="input-group input-group-sm" style="width: 200px;">
                    <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 14) ?></span>
                    <input type="text" name="search" class="form-control" placeholder="પેકેટ નં, વિગત, પાર્ટી..." value="<?= e($search) ?>">
                </div>
                
                <select name="tag" class="form-select form-select-sm" style="width: 130px;" onchange="this.form.submit()">
                    <option value="">બધા TAG</option>
                    <?php foreach ($allTags ?? [] as $tg): ?>
                        <option value="<?= e($tg['name']) ?>" <?= ($tagFilter ?? '') === $tg['name'] ? 'selected' : '' ?>><?= e($tg['name']) ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="process_tag" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા PROCESS TAG</option>
                    <?php foreach ($allProcessTags ?? [] as $ptg): ?>
                        <option value="<?= e($ptg['name']) ?>" <?= ($processTagFilter ?? '') === $ptg['name'] ? 'selected' : '' ?>><?= e($ptg['name']) ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="safe" class="form-select form-select-sm" style="width: 120px;" onchange="this.form.submit()">
                    <option value="">બધા SAFE</option>
                    <?php foreach ($allSafes ?? [] as $sf): ?>
                        <option value="<?= e($sf) ?>" <?= ($safeFilter ?? '') === $sf ? 'selected' : '' ?>><?= e($sf) ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="dabba" class="form-select form-select-sm" style="width: 120px;" onchange="this.form.submit()">
                    <option value="">બધા DABBA</option>
                    <?php foreach ($allDabbas ?? [] as $db): ?>
                        <option value="<?= e($db) ?>" <?= ($dabbaFilter ?? '') === $db ? 'selected' : '' ?>><?= e($db) ?></option>
                    <?php endforeach; ?>
                </select>

                <select name="status" class="form-select form-select-sm" style="width: 130px;" onchange="this.form.submit()">
                    <option value="">બધો સ્ટોક</option>
                    <option value="in_stock" <?= $statusFilter === 'in_stock' ? 'selected' : '' ?>>In Stock</option>
                    <option value="assorted" <?= $statusFilter === 'assorted' ? 'selected' : '' ?>>Assorted</option>
                </select>

                <select name="stand_dollar" class="form-select form-select-sm" style="width: 140px;" onchange="this.form.submit()">
                    <option value="">બધા દરો (All)</option>
                    <option value="1" <?= $standDollarFilter === '1' ? 'selected' : '' ?>>🔴 Stand Dollar</option>
                    <option value="0" <?= $standDollarFilter === '0' ? 'selected' : '' ?>>Regular (Locked)</option>
                </select>

                <?php if (!empty($search) || !empty($statusFilter) || !empty($safeFilter) || !empty($dabbaFilter) || !empty($tagFilter) || !empty($processTagFilter) || $standDollarFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=stock" class="btn btn-sm btn-outline-danger" title="રીસેટ"><?= svg_icon('xmark', '', 14) ?></a>
                <?php endif; ?>
            </form>
        </div>

        <div class="p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 table-customizable-stock" id="table_rough_stock">
                    <thead>
                        <tr>
                            <?php foreach ($masterRoughColumns as $colKey => $colDef): ?>
                                <th data-col="<?= $colKey ?>" class="<?= $colDef['align'] ?> text-nowrap" title="<?= e($colDef['label']) ?>">
                                    <?= e($colDef['gu']) ?>
                                </th>
                            <?php endforeach; ?>
                            <th data-col="action" class="text-end pe-3 table-sticky-action">એક્શન</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($roughStockLots)): ?>
                            <tr><td colspan="30" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-primary"><?= svg_icon('layer-group', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ Rough સ્ટોક રેકોર્ડ નથી.</div><small class="text-muted">હાજર રફ ખરીદીઓમાંથી સ્ટોક આપોઆપ અહીં દેખાશે.</small></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($roughStockLots as $idx => $stk): 
                                $srNo = $pagDataStock['offset'] + $idx + 1;
                                $curWt = (float)($stk['available_weight'] ?? $stk['weight']);
                                $isPendingStart = ($curWt > 0 || $stk['status'] === 'in_stock');
                            ?>
                                <tr>
                                    <?php foreach (array_keys($masterRoughColumns) as $colKey): ?>
                                        <?= render_rough_cell($colKey, $stk, 'stock', $srNo) ?>
                                    <?php endforeach; ?>
                                    <td data-col="action" class="text-end pe-3 text-nowrap table-sticky-action">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <?php if ($isPendingStart): ?>
                                                <a href="<?= BASE_URL ?>/modules/assort/create.php?rough_id=<?= $stk['id'] ?>" class="btn btn-xs btn-outline-success" title="ભાગ પાડો (Assort)">
                                                    <?= svg_icon('layer-group', '', 13) ?>
                                                    <span>એસોર્ટ</span>
                                                </a>
                                                <a href="<?= BASE_URL ?>/modules/kapan/create.php?rough_id=<?= $stk['id'] ?>" class="btn btn-xs btn-outline-primary" title="કાપન બનાવો">
                                                    <?= svg_icon('scissors', '', 13) ?>
                                                    <span>કાપન</span>
                                                </a>
                                            <?php endif; ?>
                                            <a href="<?= BASE_URL ?>/modules/rough_purchase/view.php?id=<?= $stk['id'] ?>" class="btn btn-xs btn-outline-secondary" title="જુઓ"><?= svg_icon('eye', '', 13) ?></a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= render_table_pagination($pagDataStock, BASE_URL . '/modules/rough/index.php', ['tab' => 'stock'] + (!empty($search) ? ['search' => $search] : []) + (!empty($statusFilter) ? ['status' => $statusFilter] : []) + (!empty($safeFilter) ? ['safe' => $safeFilter] : []) + (!empty($dabbaFilter) ? ['dabba' => $dabbaFilter] : [])) ?>
        </div>
    </div>
<?php endif; ?>

<!-- Floating Sticky Merge Action Bar -->
<div id="sticky_merge_bar" class="position-fixed bottom-0 start-50 translate-middle-x mb-4 shadow-lg p-2.5 px-4 bg-dark text-white rounded-pill d-none align-items-center gap-3 border border-secondary" style="z-index: 1050;">
    <div class="d-flex align-items-center gap-2">
        <span class="badge bg-primary rounded-pill fs-7 px-2.5 py-1" id="sticky_count">0</span>
        <span class="fw-semibold small">ખરીદી પસંદ કરેલ છે</span>
    </div>
    <div class="vr bg-secondary" style="height: 20px;"></div>
    <button type="button" class="btn btn-sm btn-primary fw-bold px-3 rounded-pill d-flex align-items-center gap-1.5 shadow-sm" onclick="openMergeModal()">
        <?= svg_icon('code-merge', '', 14) ?>
        <span>પસંદ કરેલ ખરીદી મર્જ કરો (Merge)</span>
    </button>
    <button type="button" class="btn btn-sm btn-link text-white-50 text-decoration-none p-0 ms-1" onclick="clearSelectedPurchases()">રદ કરો</button>
</div>

<!-- Modal: રફ ખરીદી મર્જ કરો (Merge Rough Purchases) -->
<div class="modal fade" id="modalMergePurchases" tabindex="-1" aria-labelledby="modalMergePurchasesLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-light border-bottom py-3 px-4">
                <div class="d-flex align-items-center gap-2">
                    <span class="p-2 bg-primary-subtle text-primary rounded-3">
                        <?= svg_icon('code-merge', '', 20) ?>
                    </span>
                    <div>
                        <h5 class="modal-title fw-bold text-dark mb-0" id="modalMergePurchasesLabel">રફ ખરીદી મર્જ કરો (Merge Rough Purchases)</h5>
                        <small class="text-muted">પસંદ કરેલી ખરીદીઓનું વજન, નંગ અને ભાવ ભેગા કરીને સિંગલ લોટ બનશે.</small>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="formMergePurchases" method="POST" action="<?= BASE_URL ?>/modules/rough_purchase/merge.php">
                <?= csrf_field() ?>
                <input type="hidden" name="purchase_ids" id="merge_hidden_ids">
                <div class="modal-body p-4">
                    <!-- 1. Table of Selected Purchases -->
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted text-uppercase mb-1.5">પસંદ કરેલ ખરીદીઓ (Selected Purchases to Merge):</label>
                        <div class="table-responsive border rounded-3 bg-white">
                            <table class="table table-sm table-hover mb-0" id="merge_items_table">
                                <thead class="table-light">
                                    <tr class="small text-muted">
                                        <th class="ps-3 text-center" style="width: 70px;">Master</th>
                                        <th>ખરીદી નં.</th>
                                        <th>તારીખ</th>
                                        <th>પાર્ટી</th>
                                        <th class="text-end">નંગ</th>
                                        <th class="text-end">કુલ વજન</th>
                                        <th class="text-end">હાજર વજન</th>
                                        <th class="text-end">ભાવ/Ct</th>
                                        <th class="text-end pe-3">નેટ રકમ</th>
                                    </tr>
                                </thead>
                                <tbody id="merge_items_tbody">
                                    <!-- Populated dynamically via JS -->
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- 2. Target Configuration -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-dark">માસ્ટર ખરીદી લોટ (Target Master Lot) *</label>
                            <select name="target_id" id="merge_target_select" class="form-select form-select-lg fw-bold font-mono text-primary" required onchange="syncMasterSelectionFromDropdown(this.value)">
                                <!-- populated dynamically -->
                            </select>
                            <div class="form-text small text-muted">અન્ય તમામ ખરીદી આ માસ્ટર ખરીદીમાં મર્જ થઈ જશે.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-dark">નવો ખરીદી નંબર આપવો હોય તો (Custom Purchase No)</label>
                            <input type="text" name="custom_purchase_no" id="merge_custom_purchase_no" class="form-control form-control-lg font-mono" placeholder="ખાલી = માસ્ટર નંબર જળવાશે">
                            <div class="form-text small text-muted">દા.ત. '1+5' અથવા નવો સંયુક્ત નંબર આપવા માટે.</div>
                        </div>
                    </div>

                    <!-- 3. Live Calculated Merge Summary -->
                    <div class="p-3 bg-light rounded-3 border mb-3">
                        <div class="row text-center g-2">
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block" style="font-size:0.75rem;">કુલ સંયુક્ત નંગ</small>
                                <strong class="fs-6 font-mono text-dark" id="merge_calc_pcs">0 Pcs</strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block" style="font-size:0.75rem;">કુલ સંયુક્ત વજન</small>
                                <strong class="fs-6 font-mono text-primary" id="merge_calc_weight">0.00 ct</strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block" style="font-size:0.75rem;">હાજર વજન (Available)</small>
                                <strong class="fs-6 font-mono text-success" id="merge_calc_avail_weight">0.00 ct</strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <small class="text-muted d-block" style="font-size:0.75rem;">નવો સરેરાશ ભાવ (Avg Rate)</small>
                                <strong class="fs-6 font-mono text-dark" id="merge_calc_avg_rate">₹ 0.00 / Ct</strong>
                            </div>
                            <div class="col-12 border-top pt-2 mt-2">
                                <div class="d-flex justify-content-between align-items-center px-2">
                                    <span class="text-muted small">કુલ સંયુક્ત નેટ રકમ (Total Merged Net Value):</span>
                                    <strong class="fs-5 font-mono text-success" id="merge_calc_net">₹ 0.00</strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 4. Merge Notes -->
                    <div class="mb-0">
                        <label class="form-label small fw-bold text-muted">મર્જ નોંધ (Notes / Reason):</label>
                        <input type="text" name="notes" id="merge_notes" class="form-control" placeholder="દા.ત. ખરીદી ૫ અને ૧ એક જ માલ હોવાથી મર્જ કર્યા.">
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-2.5 px-4">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4 shadow-sm" id="btn_submit_merge">
                        <?= svg_icon('code-merge', 'me-1') ?>કન્ફર્મ મર્જ કરો (Execute Merge)
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: કૉલમ્સ કસ્ટમાઇઝેશન (Customize Columns Modal) -->
<div class="modal fade" id="modalColumnCustomizer" tabindex="-1" aria-labelledby="modalColumnCustomizerLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header bg-light border-bottom py-3 px-4">
                <div class="d-flex align-items-center gap-2.5">
                    <span class="p-2 bg-primary-subtle text-primary rounded-3">
                        <?= svg_icon('sliders', '', 20) ?>
                    </span>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="modal-title fw-bold text-dark mb-0" id="modalColumnCustomizerLabel">કૉલમ સેટિંગ્સ</h5>
                            <span class="badge bg-primary text-white font-mono px-2 py-0.5" id="customizerTableBadge">Rough Purchase</span>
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
                        <input type="text" id="colSearchInput" class="form-control" placeholder="કૉલમ શોધો..." oninput="filterCustomizerCols(this.value)">
                    </div>
                    <div class="d-flex align-items-center gap-1.5 flex-wrap">
                        <button type="button" class="btn btn-xs btn-outline-primary" onclick="setAllColsVisibility(true)">
                            <?= svg_icon('check', 'me-1', 12) ?>બધા બતાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-secondary" onclick="setAllColsVisibility(false)">
                            <?= svg_icon('xmark', 'me-1', 12) ?>બધા છુપાવો
                        </button>
                        <button type="button" class="btn btn-xs btn-outline-danger" onclick="resetColsToDefault()">
                            <?= svg_icon('arrow-rotate-left', 'me-1', 12) ?>ડિફોલ્ટ રીસેટ
                        </button>
                        <span class="badge bg-light text-dark border font-mono px-2 py-1 ms-1" id="customizerActiveCount">0 / 26 સક્રિય</span>
                    </div>
                </div>

                <div class="alert alert-light border py-2 px-3 small text-muted mb-3 d-flex align-items-center justify-content-between">
                    <div>
                        <span class="text-primary fw-bold me-1">💡 મદદ:</span>
                        <span>કૉલમ છુપાવવા ચેકબોક્સ અનચેક કરો. ક્રમ બદલવા માટે જમણી બાજુના <strong>▲ ઉપર</strong> અથવા <strong>▼ નીચે</strong> બટન પર ક્લિક કરો અથવા માઉસથી ડ્રેગ કરો.</span>
                    </div>
                </div>

                <!-- Reorderable & Checkable List -->
                <ul class="list-group list-group-flush border rounded-3 p-0" id="columnCustomizerList" style="max-height: 420px; overflow-y: auto;">
                    <!-- Dynamically populated via JS -->
                </ul>
            </div>
            <div class="modal-footer bg-light border-top py-2.5 px-4 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">રદ કરો</button>
                <button type="button" class="btn btn-primary fw-bold px-4 shadow-sm d-inline-flex align-items-center gap-1.5" onclick="saveAndApplyCustomizerCols()">
                    <?= svg_icon('floppy-disk', '', 14) ?>
                    <span>લાગુ કરો અને સાચવો (Apply & Save)</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Column Configuration Registry & Engine
const MASTER_ROUGH_COLUMNS = <?= json_encode($masterRoughColumns, JSON_UNESCAPED_UNICODE) ?>;
const DEFAULT_VISIBLE_COLS = [
    'serial_no', 'purchase_no', 'purchase_date', 'packet_no', 'tag', 'process_tag', 
    'pc', 'weight', 'avg_size', 'price', 'payment', 'net_payment', 
    'party_name', 'broker_name', 'due_date', 'color_tag', 'color_descriptions'
];
const CURRENT_TAB = <?= json_encode($tab) ?>;
let activeCustomizerTableId = CURRENT_TAB;
let draggedColItem = null;

function getStoredTableConfig(tableId) {
    const storageKey = 'kasyap_tbl_cols_' + tableId;
    const allColKeys = Object.keys(MASTER_ROUGH_COLUMNS);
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
        visibility[k] = DEFAULT_VISIBLE_COLS.includes(k);
    });
    return { order: [...allColKeys], visibility: visibility };
}

function openColumnCustomizer(tableId) {
    activeCustomizerTableId = tableId || CURRENT_TAB;
    const tableLabels = {
        'purchase': 'Rough Purchase (ખરીદી)',
        'stock': 'Rough Stock (હાજર સ્ટોક)',
        'kapan_assort': 'કાપન & એસોર્ટ (In Process)',
        'sell': 'Rough Sell (વેચાણ)'
    };
    const badgeEl = document.getElementById('customizerTableBadge');
    if (badgeEl) badgeEl.innerText = tableLabels[activeCustomizerTableId] || activeCustomizerTableId;

    const config = getStoredTableConfig(activeCustomizerTableId);
    renderCustomizerList(config);

    const searchInput = document.getElementById('colSearchInput');
    if (searchInput) searchInput.value = '';

    const modalEl = document.getElementById('modalColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function renderCustomizerList(config) {
    const listEl = document.getElementById('columnCustomizerList');
    if (!listEl) return;
    listEl.innerHTML = '';

    config.order.forEach((colId) => {
        const meta = MASTER_ROUGH_COLUMNS[colId];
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
                    <input class="form-check-input col-toggle-cb" type="checkbox" id="col_chk_${colId}" data-col-id="${colId}" ${isChecked ? 'checked' : ''} onchange="onCustomizerCheckChange()">
                </div>
                <label for="col_chk_${colId}" class="form-check-label mb-0 cursor-pointer d-flex flex-column text-truncate" style="cursor: pointer;">
                    <span class="fw-semibold text-dark fs-7">${meta.gu}</span>
                    <span class="text-muted font-mono" style="font-size: 0.72rem;">${meta.label}</span>
                </label>
            </div>
            <div class="d-flex align-items-center gap-1.5 ms-2 flex-shrink-0">
                <span class="badge bg-light text-secondary border font-mono small px-1.5 py-0.5 d-none d-sm-inline" style="font-size: 0.68rem;">${meta.cat}</span>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="moveCustomizerItem(this, -1)" title="ઉપર ખસેડો (Move Up)">
                    ▲
                </button>
                <button type="button" class="btn btn-xs btn-outline-secondary py-0.5 px-2 btn-move-col" onclick="moveCustomizerItem(this, 1)" title="નીચે ખસેડો (Move Down)">
                    ▼
                </button>
            </div>
        `;

        setupDragEvents(li);
        listEl.appendChild(li);
    });

    updateCustomizerCount();
    updateMoveButtonStates();
}

function moveCustomizerItem(btn, dir) {
    const li = btn.closest('.customizer-item');
    if (!li) return;
    if (dir === -1) {
        const prev = li.previousElementSibling;
        if (prev) {
            li.parentNode.insertBefore(li, prev);
            updateMoveButtonStates();
        }
    } else if (dir === 1) {
        const next = li.nextElementSibling;
        if (next) {
            li.parentNode.insertBefore(next, li);
            updateMoveButtonStates();
        }
    }
}

function setupDragEvents(li) {
    li.addEventListener('dragstart', function (e) {
        draggedColItem = this;
        this.classList.add('bg-light', 'opacity-50');
        e.dataTransfer.effectAllowed = 'move';
    });
    li.addEventListener('dragend', function () {
        this.classList.remove('bg-light', 'opacity-50');
        draggedColItem = null;
        updateMoveButtonStates();
    });
    li.addEventListener('dragover', function (e) {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
    });
    li.addEventListener('drop', function (e) {
        e.preventDefault();
        if (draggedColItem && draggedColItem !== this) {
            const list = this.parentNode;
            const allItems = Array.from(list.children);
            const draggedIndex = allItems.indexOf(draggedColItem);
            const targetIndex = allItems.indexOf(this);
            if (draggedIndex < targetIndex) {
                list.insertBefore(draggedColItem, this.nextSibling);
            } else {
                list.insertBefore(draggedColItem, this);
            }
            updateMoveButtonStates();
        }
    });
}

function updateMoveButtonStates() {
    const items = document.querySelectorAll('#columnCustomizerList .customizer-item');
    items.forEach((item, idx) => {
        const upBtn = item.querySelectorAll('.btn-move-col')[0];
        const downBtn = item.querySelectorAll('.btn-move-col')[1];
        if (upBtn) upBtn.disabled = (idx === 0);
        if (downBtn) downBtn.disabled = (idx === items.length - 1);
    });
}

function onCustomizerCheckChange() {
    updateCustomizerCount();
}

function updateCustomizerCount() {
    const total = document.querySelectorAll('#columnCustomizerList .col-toggle-cb').length;
    const checked = document.querySelectorAll('#columnCustomizerList .col-toggle-cb:checked').length;
    const counterEl = document.getElementById('customizerActiveCount');
    if (counterEl) {
        counterEl.innerText = `${checked} / ${total} સક્રિય`;
    }
}

function setAllColsVisibility(flag) {
    document.querySelectorAll('#columnCustomizerList .col-toggle-cb').forEach(cb => {
        cb.checked = flag;
    });
    updateCustomizerCount();
}

function resetColsToDefault() {
    const allColKeys = Object.keys(MASTER_ROUGH_COLUMNS);
    const visibility = {};
    allColKeys.forEach(k => {
        visibility[k] = DEFAULT_VISIBLE_COLS.includes(k);
    });
    renderCustomizerList({ order: [...allColKeys], visibility: visibility });
}

function filterCustomizerCols(searchStr) {
    const term = (searchStr || '').trim().toLowerCase();
    document.querySelectorAll('#columnCustomizerList .customizer-item').forEach(li => {
        const text = li.innerText.toLowerCase();
        li.style.display = (term === '' || text.includes(term)) ? '' : 'none';
    });
}

function saveAndApplyCustomizerCols() {
    const listEl = document.getElementById('columnCustomizerList');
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
    localStorage.setItem('kasyap_tbl_cols_' + activeCustomizerTableId, JSON.stringify(config));

    // If currently viewing this table, apply changes instantly
    if (activeCustomizerTableId === CURRENT_TAB) {
        applyTableColumnConfig(CURRENT_TAB, config);
    }

    const modalEl = document.getElementById('modalColumnCustomizer');
    bootstrap.Modal.getOrCreateInstance(modalEl).hide();
}

function applyTableColumnConfig(tableId, config) {
    const table = document.querySelector('.table-customizable-' + tableId) || document.getElementById('table_rough_' + tableId);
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
    Object.keys(MASTER_ROUGH_COLUMNS).forEach(colId => {
        const isVis = config.visibility[colId] !== false;
        table.querySelectorAll(`[data-col="${colId}"]`).forEach(el => {
            el.style.display = isVis ? '' : 'none';
        });
    });
}

// Initialization and Event Listeners
document.addEventListener('DOMContentLoaded', function () {
    // 1. Apply column configuration for the active table
    const currentConfig = getStoredTableConfig(CURRENT_TAB);
    applyTableColumnConfig(CURRENT_TAB, currentConfig);

    // 2. Purchase selection & merge handling
    const checkAll = document.getElementById('check_all_purchases');
    const checkboxes = document.querySelectorAll('.purchase-select-cb');
    const btnOpenModal = document.getElementById('btn_open_merge_modal');
    const stickyBar = document.getElementById('sticky_merge_bar');
    const countBadge = document.getElementById('merge_selected_count');
    const stickyCount = document.getElementById('sticky_count');

    function updateSelectionState() {
        const checked = document.querySelectorAll('.purchase-select-cb:checked');
        const count = checked.length;
        if (countBadge) countBadge.innerText = count;
        if (stickyCount) stickyCount.innerText = count;

        if (count >= 2) {
            btnOpenModal?.classList.remove('d-none');
            stickyBar?.classList.remove('d-none');
            stickyBar?.classList.add('d-flex');
        } else {
            btnOpenModal?.classList.add('d-none');
            stickyBar?.classList.add('d-none');
            stickyBar?.classList.remove('d-flex');
        }
    }

    checkAll?.addEventListener('change', function () {
        checkboxes.forEach(cb => {
            if (!cb.disabled) {
                cb.checked = checkAll.checked;
            }
        });
        updateSelectionState();
    });

    checkboxes.forEach(cb => {
        cb.addEventListener('change', function () {
            updateSelectionState();
            if (checkAll) {
                const totalActive = document.querySelectorAll('.purchase-select-cb:not(:disabled)').length;
                const totalChecked = document.querySelectorAll('.purchase-select-cb:checked').length;
                checkAll.checked = totalActive > 0 && totalActive === totalChecked;
            }
        });
    });

    window.clearSelectedPurchases = function() {
        checkboxes.forEach(cb => cb.checked = false);
        if (checkAll) checkAll.checked = false;
        updateSelectionState();
    };

    window.openMergeModal = function () {
        const checked = Array.from(document.querySelectorAll('.purchase-select-cb:checked'));
        if (checked.length < 2) {
            alert('મર્જ કરવા માટે ઓછામાં ઓછી ૨ ખરીદી પસંદ કરવી જરૂરી છે.');
            return;
        }

        const ids = checked.map(cb => cb.value);
        document.getElementById('merge_hidden_ids').value = ids.join(',');

        const targetSelect = document.getElementById('merge_target_select');
        const itemsTbody = document.getElementById('merge_items_tbody');
        targetSelect.innerHTML = '';
        itemsTbody.innerHTML = '';

        let totPcs = 0;
        let totWeight = 0;
        let totAvailWeight = 0;
        let totNet = 0;

        checked.forEach((cb, idx) => {
            const id = cb.dataset.id;
            const pNo = cb.dataset.purchaseNo;
            const party = cb.dataset.party;
            const wt = parseFloat(cb.dataset.Wt) || 0;
            const avWt = parseFloat(cb.dataset.availWeight) || 0;
            const pcs = parseInt(cb.dataset.pcs) || 0;
            const price = parseFloat(cb.dataset.price) || 0;
            const net = parseFloat(cb.dataset.net) || 0;
            const date = cb.dataset.date;

            totPcs += pcs;
            totWeight += wt;
            totAvailWeight += avWt;
            totNet += net;

            const isDefaultTarget = (idx === 0);

            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td class="ps-3 text-center">
                    <input type="radio" class="form-check-input merge-radio-target" name="merge_radio_pick" value="${id}" ${isDefaultTarget ? 'checked' : ''} onchange="syncMasterSelectionFromRadio(this.value)">
                </td>
                <td class="font-mono fw-bold text-dark">#${pNo}</td>
                <td class="text-nowrap small text-muted">${date}</td>
                <td class="fw-semibold text-truncate" style="max-width:140px;">${party}</td>
                <td class="text-end font-mono">${pcs}</td>
                <td class="text-end font-mono fw-bold text-primary">${wt.toFixed(2)}</td>
                <td class="text-end font-mono text-success">${avWt.toFixed(2)}</td>
                <td class="text-end font-mono small">₹${price.toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 2})}</td>
                <td class="text-end font-mono fw-bold pe-3">₹${net.toLocaleString('en-IN', {minimumFractionDigits: 0, maximumFractionDigits: 2})}</td>
            `;
            itemsTbody.appendChild(tr);

            const opt = document.createElement('option');
            opt.value = id;
            opt.text = `ખરીદી #${pNo} (${party} - ${wt.toFixed(2)} ct)`;
            if (isDefaultTarget) opt.selected = true;
            targetSelect.appendChild(opt);
        });

        const avgRate = totWeight > 0 ? (totNet / totWeight) : 0;
        document.getElementById('merge_calc_pcs').innerText = totPcs + ' Pcs';
        document.getElementById('merge_calc_weight').innerText = totWeight.toFixed(2) + ' ct';
        document.getElementById('merge_calc_avail_weight').innerText = totAvailWeight.toFixed(2) + ' ct';
        document.getElementById('merge_calc_avg_rate').innerText = '₹ ' + avgRate.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' / Ct';
        document.getElementById('merge_calc_net').innerText = '₹ ' + totNet.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});

        const pNos = checked.map(cb => cb.dataset.purchaseNo);
        document.getElementById('merge_notes').value = `ખરીદી નં. ${pNos.join(' અને ')} મર્જ કર્યા.`;

        const modalEl = document.getElementById('modalMergePurchases');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    };

    window.syncMasterSelectionFromDropdown = function(val) {
        document.querySelectorAll('.merge-radio-target').forEach(r => {
            r.checked = (r.value === val);
        });
    };

    window.syncMasterSelectionFromRadio = function(val) {
        const sel = document.getElementById('merge_target_select');
        if (sel) sel.value = val;
    };

    document.getElementById('formMergePurchases')?.addEventListener('submit', function () {
        const btn = document.getElementById('btn_submit_merge');
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>મર્જ થઈ રહ્યું છે...`;
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
