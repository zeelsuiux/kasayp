<?php
/**
 * AJAX Endpoint: Get Diamonds Inside Polish Parcel Lot
 * Diamond ERP
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$stockId = (int)($_GET['stock_id'] ?? $_POST['stock_id'] ?? 0);
if ($stockId <= 0) {
    echo json_encode(['success' => false, 'error' => 'અમાન્ય Polish Stock ID.']);
    exit;
}

$pdo = getDbConnection();

// Fetch Lot Details
$lotStmt = $pdo->prepare("
    SELECT ps.*, k.kapan_code, k.kapan_name
    FROM polish_stocks ps
    LEFT JOIN kapans k ON ps.kapan_id = k.id
    WHERE ps.id = ?
    LIMIT 1
");
$lotStmt->execute([$stockId]);
$lot = $lotStmt->fetch(PDO::FETCH_ASSOC);

if (!$lot) {
    echo json_encode(['success' => false, 'error' => 'Polish Stock Lot મળ્યો નથી.']);
    exit;
}

// Fetch sales aggregates
$salesStmt = $pdo->prepare("
    SELECT COALESCE(SUM(pcs), 0) as sold_pcs,
           COALESCE(SUM(weight), 0.0) as sold_weight,
           COALESCE(SUM(payment_amount), 0.0) as sold_amount
    FROM polish_sales
    WHERE polish_stock_id = ?
");
$salesStmt->execute([$stockId]);
$sales = $salesStmt->fetch(PDO::FETCH_ASSOC) ?: ['sold_pcs' => 0, 'sold_weight' => 0.0, 'sold_amount' => 0.0];

// Fetch individual diamonds linked to this Polish Stock lot
$pktsStmt = $pdo->prepare("
    SELECT p.id, p.packet_no, p.diamond_no, p.barcode, p.weight, p.polish_weight, p.current_weight,
           p.expected_shape, p.status as pkt_status, p.diamond_status, p.current_stage,
           k.kapan_code, k.kapan_name,
           bb.id as boil_batch_id, bb.batch_no as boil_batch_no
    FROM packets p
    LEFT JOIN kapans k ON p.kapan_id = k.id
    LEFT JOIN boil_batches bb ON p.boil_batch_id = bb.id
    WHERE p.polish_stock_id = ?
    ORDER BY p.id ASC
");
$pktsStmt->execute([$stockId]);
$rawPackets = $pktsStmt->fetchAll(PDO::FETCH_ASSOC);

$diamonds = [];
$totalDiaWeight = 0.0;
foreach ($rawPackets as $pkt) {
    $wt = (float)$pkt['polish_weight'] > 0
        ? (float)$pkt['polish_weight']
        : ((float)$pkt['current_weight'] > 0 ? (float)$pkt['current_weight'] : (float)$pkt['weight']);
    $totalDiaWeight = round($totalDiaWeight + $wt, 3);

    $isSold = ($pkt['pkt_status'] ?? '') === 'sold';
    $isOnJangad = ($pkt['diamond_status'] ?? '') === 'assigned_to_jangad';
    
    $statusText = 'હાજર સ્ટોક (In Stock)';
    $statusClass = 'bg-success-subtle text-success border border-success-subtle';
    if ($isSold) {
        $statusText = 'વેચાઈ ગયેલ (Sold)';
        $statusClass = 'bg-dark-subtle text-dark border border-dark-subtle';
    } elseif ($isOnJangad) {
        $statusText = 'જાંગડ પર (On Jangad)';
        $statusClass = 'bg-warning-subtle text-warning-emphasis border border-warning-subtle';
    }

    $diamonds[] = [
        'id'            => (int)$pkt['id'],
        'diamond_no'    => (string)(!empty($pkt['diamond_no']) ? $pkt['diamond_no'] : $pkt['packet_no']),
        'packet_no'     => (string)$pkt['packet_no'],
        'barcode'       => (string)($pkt['barcode'] ?: '-'),
        'kapan_code'    => (string)($pkt['kapan_code'] ?: '-'),
        'kapan_name'    => (string)($pkt['kapan_name'] ?: '-'),
        'boil_batch_no' => (string)($pkt['boil_batch_no'] ?: '-'),
        'shape'         => (string)($pkt['expected_shape'] ?: 'Round'),
        'weight'        => (float)$wt,
        'weight_fmt'    => format_carat($wt),
        'status_text'   => $statusText,
        'status_class'  => $statusClass,
        'journey_url'   => BASE_URL . '/modules/process/diamond_journey.php?id=' . (int)$pkt['id'],
    ];
}

$diaCount = count($diamonds);
$avgSize = ($diaCount > 0 && $totalDiaWeight > 0) ? round($totalDiaWeight / $diaCount, 3) : 0.0;

// Fallback to lot totals if no individual packets recorded
$lotTotPcs = (int)($lot['total_pcs'] ?? 0);
$lotTotWt = (float)($lot['total_weight'] ?? 0);
$lotAvailPcs = (int)($lot['available_pcs'] ?? 0);
$lotAvailWt = (float)($lot['available_weight'] ?? 0);
$lotSoldPcs = (int)($sales['sold_pcs'] ?? max(0, $lotTotPcs - $lotAvailPcs));
$lotSoldWt = (float)($sales['sold_weight'] ?? max(0.0, round($lotTotWt - $lotAvailWt, 3)));
$lotAvgSize = ($lotTotPcs > 0 && $lotTotWt > 0) ? round($lotTotWt / $lotTotPcs, 3) : 0.0;

$response = [
    'success' => true,
    'lot' => [
        'id'                  => (int)$lot['id'],
        'packet_no'           => (string)$lot['packet_no'],
        'color_tag'           => (string)($lot['color_tag'] ?: 'WHITE'),
        'color_description'   => (string)($lot['color_description'] ?: ''),
        'shape'               => (string)($lot['shape'] ?: 'Round'),
        'total_pcs'           => $lotTotPcs,
        'total_weight'        => $lotTotWt,
        'total_weight_fmt'    => format_carat($lotTotWt),
        'available_pcs'       => $lotAvailPcs,
        'available_weight'    => $lotAvailWt,
        'available_weight_fmt'=> format_carat($lotAvailWt),
        'sold_pcs'            => $lotSoldPcs,
        'sold_weight'         => $lotSoldWt,
        'sold_weight_fmt'     => format_carat($lotSoldWt),
        'avg_size'            => $lotAvgSize,
        'visionary_price'     => (float)($lot['visionary_price'] ?? 0),
        'visionary_price_fmt' => format_inr((float)($lot['visionary_price'] ?? 0)),
        'total_visionary'     => (float)($lot['total_visionary_price'] ?? 0),
        'total_visionary_fmt' => format_inr((float)($lot['total_visionary_price'] ?? 0)),
        'sale_price'          => (float)($lot['sale_price_per_carat'] ?? 0),
        'sale_price_fmt'      => format_inr((float)($lot['sale_price_per_carat'] ?? 0)),
        'cost_price'          => (float)($lot['cost_per_carat'] ?? 0),
        'cost_price_fmt'      => format_inr((float)($lot['cost_per_carat'] ?? 0)),
        'created_at'          => format_date($lot['created_at'] ?? date('Y-m-d')),
    ],
    'diamonds' => $diamonds,
    'summary' => [
        'count'          => $diaCount,
        'weight'         => $totalDiaWeight,
        'weight_fmt'     => format_carat($totalDiaWeight),
        'avg_size'       => $avgSize,
        'sold_pcs'       => $lotSoldPcs,
        'sold_weight'    => $lotSoldWt,
    ]
];

echo json_encode($response, JSON_UNESCAPED_UNICODE);
