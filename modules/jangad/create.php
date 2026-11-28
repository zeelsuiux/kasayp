<?php
/**
 * GIA Jangad for sell, Parcel Polish Jangad & Rough Jangad Form
 * (GIA હીરા વેચાણ મેમો, પાર્સલ પોલિશ જાંગડ & રફ જાંગડ વાઉચર)
 * Diamond ERP - Surat & Mumbai
 * Business Rule:
 * Only ready, completed Polish Stock can be issued on Polish Sales Jangad.
 * Only in-stock Rough Packets can be issued on Rough Jangad.
 * Manufacturing/Jobwork stages use Jobwork tracking, not Sales Jangad.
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
ensure_jangad_sales_columns();

// Determine Jangad Type across 4 distinct types:
// 1. 'rough_sell'  (Rough Sell Jangad)
// 2. 'parcel_sell' (Polish Parcel Sell Jangad)
// 3. 'gia_sell'    (Polish GIA Sell Jangad)
// 4. 'gia_send'    (Polish GIA ma moklel Jangad)
$typeParam = trim((string)($_GET['type'] ?? ''));
$catParam  = trim((string)($_GET['category'] ?? ''));

if ($typeParam === 'gia_send' || $typeParam === 'lab_gia' || $catParam === 'lab_gia') {
    $jangadType = 'gia_send';
} elseif ($typeParam === 'rough' || $typeParam === 'rough_sell') {
    $jangadType = 'rough_sell';
} elseif ($typeParam === 'parcel' || $typeParam === 'parcel_sell') {
    $jangadType = 'parcel_sell';
} else {
    $jangadType = 'gia_sell';
}

$isRoughSell  = ($jangadType === 'rough_sell');
$isParcelSell = ($jangadType === 'parcel_sell');
$isGiaSell    = ($jangadType === 'gia_sell');
$isGiaSend    = ($jangadType === 'gia_send');

// Backward compatibility boolean aliases
$isRoughJangad  = $isRoughSell;
$isParcelJangad = $isParcelSell;
$isGiaJangad    = ($isGiaSell || $isGiaSend);

// Automatic Backend Category: Determined by Jangad Type, not from frontend dropdown
$backendCategory = $isGiaSend ? 'lab_gia' : 'memo_party';

// Optional preselected Stock ID
$preselectedStockId = (int)($_GET['stock_id'] ?? 0);

$activeStocksJs = [];

if ($isRoughJangad) {
    // Fetch only in-stock Rough Packets/Lots
    $roughPurchases = $pdo->query("
        SELECT rp.id, rp.purchase_no, rp.pcs, rp.weight, rp.available_pcs, rp.available_weight,
               rp.color_tag, rp.color_description, rp.tag, rp.process_tag,
               rp.payment_currency, rp.dollar_per_carat, rp.price_per_carat_inr,
               p.party_name as seller_name
        FROM rough_purchases rp
        LEFT JOIN parties p ON rp.party_id = p.id
        WHERE rp.available_weight > 0.0005 AND rp.status != 'merged'
        ORDER BY rp.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($roughPurchases as $rp) {
        $purCurrency = (!empty($rp['payment_currency']) && strtoupper((string)$rp['payment_currency']) === 'USD') ? 'USD' : 'INR';
        $dollarRate = round((float)($rp['dollar_per_carat'] ?? 0), 2);

        $colorDesc = trim((string)($rp['color_description'] ?: ($rp['color_tag'] ?? '')));
        $clarityVal = trim((string)($rp['tag'] ?: ($rp['process_tag'] ?? '')));

        $activeStocksJs[] = [
            'id'                => (int)$rp['id'],
            'packet_no'         => (string)$rp['purchase_no'],
            'stock_type'        => 'rough_packet',
            'is_gia'            => false,
            'source_label'      => (string)$rp['purchase_no'],
            'shape'             => 'ROUGH',
            'color'             => '',
            'color_tag'         => (string)($rp['color_tag'] ?? ''),
            'color_description' => $colorDesc,
            'clarity'           => $clarityVal,
            'available_pcs'     => (int)($rp['available_pcs'] ?? 0),
            'available_weight'  => round((float)($rp['available_weight'] ?? 0), 3),
            'cost_per_carat'    => round((float)($rp['price_per_carat_inr'] ?? 0), 2),
            'dollar_per_carat'  => $dollarRate,
            'default_currency'  => ($purCurrency === 'USD' || $dollarRate > 0) ? 'USD' : 'INR',
            'location'          => 'Surat',
            'linked_packet_id'  => 0,
            'display_text'      => (string)$rp['purchase_no']
        ];
    }
} else {
    // Fetch COMPLETED Polish Diamonds filtered by type:
    // Polish GIA Sell: ONLY GIA Certified Stock (stock_type='gia_single' OR gia_number IS NOT NULL)
    // Polish Parcel Sell: ONLY Polish Parcel Stock (stock_type='parcel' / non-GIA)
    // Polish GIA ma moklel: In-house ready Polish stones to be sent to GIA Laboratory
    $readyPolishStocks = get_ready_polish_stocks_for_jangad(
        $preselectedStockId > 0 ? [$preselectedStockId] : [],
        $isGiaSell ? 'gia' : ($isParcelSell ? 'parcel' : null)
    );

    foreach ($readyPolishStocks as $ps) {
        $sourceLabel = !empty($ps['kapan_code'])
            ? $ps['kapan_code']
            : (!empty($ps['purchase_no']) ? $ps['purchase_no'] : 'Direct');
        $shapeVal = trim((string)($ps['shape'] ?: 'ROUND'));
        $colorVal = trim((string)($ps['color'] ?? ''));
        $clarityVal = trim((string)($ps['clarity'] ?: ($ps['clarity_tag'] ?? '')));
        $giaNo = trim((string)($ps['gia_number'] ?? ''));

        $specs = trim("{$shapeVal} {$colorVal} {$clarityVal}");
        $giaLabel = !empty($giaNo) ? " • GIA: {$giaNo}" : '';

        $colorDesc = trim((string)($ps['color_description'] ?: ($ps['pp_color_description'] ?: ($ps['detail'] ?: ''))));
        if ($colorDesc === '') {
            $colorParts = array_filter([$ps['color'] ?? '', $ps['color_tag'] ?? '', $shapeVal]);
            $colorDesc = implode(' ', $colorParts);
        }

        $purCurrency = (!empty($ps['pur_currency']) && strtoupper((string)$ps['pur_currency']) === 'USD') ? 'USD' : 'INR';
        $dollarRate = round((float)($ps['pur_dollar_per_carat'] ?? ($ps['visionary_price'] ?? 0)), 2);

        $isGiaStock = (!empty($giaNo) || ($ps['stock_type'] ?? '') === 'gia_single');

        $lenVal = (float)($ps['length_mm'] ?? 0);
        $widVal = (float)($ps['width_mm'] ?? 0);
        $depVal = (float)($ps['depth_mm'] ?? 0);
        $ratioVal = ($lenVal > 0 && $widVal > 0) ? round($lenVal / $widVal, 2) : (float)($ps['ratio'] ?? 0);
        $depthPctVal = ($depVal > 0 && $widVal > 0) ? round(($depVal / $widVal) * 100, 2) : (float)($ps['depth_pct'] ?? 0);

        $activeStocksJs[] = [
            'id'                   => (int)$ps['id'],
            'packet_no'            => (string)$ps['packet_no'],
            'stock_type'           => (string)($ps['stock_type'] ?? 'gia_single'),
            'is_gia'               => $isGiaStock,
            'gia_number'           => $giaNo,
            'source_label'         => $sourceLabel,
            'shape'                => $shapeVal,
            'color'                => $colorVal,
            'color_tag'            => (string)($ps['color_tag'] ?? ''),
            'color_description'    => $colorDesc,
            'clarity'              => $clarityVal,
            'length_mm'            => $lenVal > 0 ? number_format($lenVal, 2, '.', '') : '',
            'width_mm'             => $widVal > 0 ? number_format($widVal, 2, '.', '') : '',
            'depth_mm'             => $depVal > 0 ? number_format($depVal, 2, '.', '') : '',
            'polish'               => (string)($ps['polish'] ?? ''),
            'symmetry'             => (string)($ps['symmetry'] ?? ''),
            'ratio'                => $ratioVal > 0 ? number_format($ratioVal, 2, '.', '') : '',
            'depth_percentage'     => $depthPctVal > 0 ? number_format($depthPctVal, 2, '.', '') : '',
            'depth_pct_display'    => $depthPctVal > 0 ? (number_format($depthPctVal, 2, '.', '') . '%') : '',
            'available_pcs'        => (int)($ps['available_pcs'] ?? 0),
            'available_weight'     => round((float)($ps['available_weight'] ?? 0), 3),
            'cost_per_carat'       => round((float)($ps['cost_per_carat'] ?? 0), 2),
            'sale_price_per_carat' => round((float)($ps['sale_price_per_carat'] ?? 0), 2),
            'dollar_per_carat'     => $dollarRate,
            'default_currency'     => ($purCurrency === 'USD' || $dollarRate > 0) ? 'USD' : 'INR',
            'location'             => (string)($ps['current_location'] ?: 'Surat'),
            'linked_packet_id'     => (int)($ps['linked_packet_id'] ?? 0),
            'display_text'         => (string)$ps['packet_no']
        ];
    }

    // In GIA mode, prioritize GIA stones at top of array
    if ($isGiaJangad) {
        usort($activeStocksJs, function ($a, $b) {
            if ($a['is_gia'] === $b['is_gia']) {
                return $b['id'] <=> $a['id'];
            }
            return $a['is_gia'] ? -1 : 1;
        });
    }
}

// Fetch Parties grouped by Sales Jangad categories
$partiesByCategory = [
    'memo_party'  => get_parties_by_jangad_category('memo_party'),
    'memo_broker' => get_parties_by_jangad_category('memo_broker'),
    'lab_gia'     => get_parties_by_jangad_category('lab_gia'),
    'all'         => get_parties_by_jangad_category(null)
];

// Brokers for broker selection (Active only)
$brokers = $pdo->query("SELECT id, party_name, city FROM parties WHERE (status != 'blocked' OR status IS NULL) AND (party_type IN ('broker', 'both') OR roles LIKE '%broker%') ORDER BY party_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Non-editable auto-generated Jangad No
$defaultJangadNo = generate_next_code('JNG', 'jangad_vouchers', 'jangad_no');

$allowedSalesCategories = ['memo_party', 'memo_broker', 'lab_gia'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    validate_csrf();

    $submittedType  = trim((string)($_POST['jangad_type'] ?? $jangadType));
    if ($submittedType === 'gia_send' || $submittedType === 'lab_gia') {
        $submittedType = 'gia_send';
    } elseif ($submittedType === 'rough' || $submittedType === 'rough_sell') {
        $submittedType = 'rough_sell';
    } elseif ($submittedType === 'parcel' || $submittedType === 'parcel_sell') {
        $submittedType = 'parcel_sell';
    } else {
        $submittedType = 'gia_sell';
    }

    $isRoughSell  = ($submittedType === 'rough_sell');
    $isParcelSell = ($submittedType === 'parcel_sell');
    $isGiaSell    = ($submittedType === 'gia_sell');
    $isGiaSend    = ($submittedType === 'gia_send');

    $isRoughJangad  = $isRoughSell;
    $isParcelJangad = $isParcelSell;
    $isGiaJangad    = ($isGiaSell || $isGiaSend);

    $jangadNo   = generate_next_code('JNG', 'jangad_vouchers', 'jangad_no');

    // AUTOMATIC BACKEND CATEGORY: Determined by Jangad Type (No frontend dropdown)
    $category   = $isGiaSend ? 'lab_gia' : 'memo_party';

    $partyId    = (int)($_POST['party_id'] ?? 0);
    $brokerId   = !empty($_POST['broker_id']) ? (int)$_POST['broker_id'] : null;
    $issueDate  = !empty($_POST['issue_date']) ? trim((string)$_POST['issue_date']) : date('Y-m-d');
    $remarks    = trim((string)($_POST['remarks'] ?? ''));

    $submittedItems = $_POST['items'] ?? [];
    $errors = [];

    if ($partyId <= 0) {
        $errors[] = 'માન્ય પાર્ટી પસંદ કરો.';
    } elseif (is_party_blocked($partyId)) {
        $errors[] = '🛑 પસંદ કરેલ પાર્ટી બ્લોક (Blocked) છે! તેને જાંગડ આપી શકાશે નહીં.';
    }

    if (!empty($brokerId) && is_party_blocked((int)$brokerId)) {
        $errors[] = '🛑 પસંદ કરેલ દલાલ બ્લોક (Blocked) છે! તેના દ્વારા જાંગડ બની શકશે નહીં.';
    }

    if (empty($submittedItems) || !is_array($submittedItems)) {
        $errors[] = $isRoughJangad 
            ? 'કૃપા કરીને ઓછામાં ઓછો એક રફ લોટ / પેકેટ ઉમેરો.' 
            : 'કૃપા કરીને ઓછામાં ઓછો એક તૈયાર પોલિશ હીરો ઉમેરો.';
    }

    $validatedItems = [];
    $seenStockIds = [];
    $totalJangadPcs = 0;
    $totalJangadWeight = 0.000;

    if (empty($errors)) {
        if ($isRoughJangad) {
            $rpLookupStmt = $pdo->prepare("
                SELECT id, purchase_no, pcs, weight, available_pcs, available_weight,
                       color_tag, color_description, tag, process_tag, payment_currency, dollar_per_carat
                FROM rough_purchases
                WHERE id = ? AND status != 'merged'
            ");

            foreach ($submittedItems as $rowIdx => $itemRow) {
                $lineNo = (int)$rowIdx + 1;
                $stockId = (int)($itemRow['stock_id'] ?? ($itemRow['rough_purchase_id'] ?? ($itemRow['polish_stock_id'] ?? 0)));
                $issueWt = round((float)($itemRow['issued_weight'] ?? 0), 3);
                $colorDesc = trim((string)($itemRow['color_description'] ?? ''));
                $clarity = trim((string)($itemRow['clarity'] ?? ''));
                $currency = strtoupper(trim((string)($itemRow['asking_currency'] ?? 'INR'))) === 'USD' ? 'USD' : 'INR';
                $askingRate = round((float)($itemRow['asking_rate'] ?? 0), 2);
                $issuePcs = (int)($itemRow['issued_pcs'] ?? 0);

                if ($stockId <= 0 && $issueWt <= 0) {
                    continue;
                }

                if ($stockId <= 0) {
                    $errors[] = "લાઇન #{$lineNo}: રફ પેકેટ (Packet No) પસંદ કરો.";
                    continue;
                }

                if (in_array($stockId, $seenStockIds, true)) {
                    $errors[] = "લાઇન #{$lineNo}: એક જ રફ પેકેટ એકથી વધુ વખત પસંદ કરી શકાતું નથી.";
                    continue;
                }
                $seenStockIds[] = $stockId;

                if ($issueWt <= 0) {
                    $errors[] = "લાઇન #{$lineNo}: જાંગડ વજન (Weight) શૂન્ય કરતા વધુ હોવું જોઈએ.";
                    continue;
                }

                $rpLookupStmt->execute([$stockId]);
                $rp = $rpLookupStmt->fetch(PDO::FETCH_ASSOC);
                if (!$rp) {
                    $errors[] = "લાઇન #{$lineNo}: પસંદ કરેલ રફ સ્ટોક મળ્યો નથી.";
                    continue;
                }

                $availPcs = (int)$rp['available_pcs'];
                $availWt  = round((float)$rp['available_weight'], 3);

                if ($issueWt > $availWt + 0.0005) {
                    $errors[] = "લાઇન #{$lineNo} ({$rp['purchase_no']}): ઇસ્યુ વજન ({$issueWt} Ct) હાજર રફ સ્ટોક કરતાં વધુ છે (હાજર: {$availWt} Ct).";
                    continue;
                }

                if ($issuePcs <= 0) {
                    if ($availPcs === 1 || $issueWt >= $availWt - 0.0005) {
                        $issuePcs = max(1, $availPcs);
                    } else {
                        $ratio = $availWt > 0 ? ($issueWt / $availWt) : 1;
                        $issuePcs = max(1, (int)round($ratio * max(1, $availPcs)));
                        if ($availPcs > 0 && $issuePcs > $availPcs) {
                            $issuePcs = $availPcs;
                        }
                    }
                } elseif ($availPcs > 0 && $issuePcs > $availPcs) {
                    $errors[] = "લાઇન #{$lineNo} ({$rp['purchase_no']}): ઇસ્યુ નંગ ({$issuePcs}) હાજર નંગ ({$availPcs}) કરતાં વધુ છે.";
                    continue;
                }

                if ($colorDesc === '') {
                    $colorDesc = trim((string)($rp['color_description'] ?: ($rp['color_tag'] ?? '')));
                }
                if ($clarity === '') {
                    $clarity = trim((string)($rp['tag'] ?: ($rp['process_tag'] ?? '')));
                }

                $lineTotal = round($issueWt * $askingRate, 2);

                $totalJangadPcs += $issuePcs;
                $totalJangadWeight = round($totalJangadWeight + $issueWt, 3);

                $validatedItems[] = [
                    'rough'                => $rp,
                    'stock_id'             => $stockId,
                    'item_type'            => 'rough_packet',
                    'description'          => "Rough: {$rp['purchase_no']}",
                    'color_description'    => $colorDesc,
                    'color_tag'            => (string)($rp['color_tag'] ?? ''),
                    'clarity'              => $clarity,
                    'shape'                => 'ROUGH',
                    'length_mm'            => null,
                    'width_mm'             => null,
                    'depth_mm'             => null,
                    'polish'               => null,
                    'symmetry'             => null,
                    'ratio'                => null,
                    'depth_percentage'     => null,
                    'issued_pcs'           => $issuePcs,
                    'issued_wt'            => $issueWt,
                    'asking_currency'      => $currency,
                    'asking_rate'          => $askingRate,
                    'total_amount'         => $lineTotal
                ];
            }

            if (empty($validatedItems) && empty($errors)) {
                $errors[] = 'કૃપા કરીને ઓછામાં ઓછો એક માન્ય રફ સ્ટોક લોટ પસંદ કરો.';
            }
        } else {
            // Polish Stocks validation (GIA & Parcel)
            $stkLookupStmt = $pdo->prepare("
                SELECT ps.*, k.kapan_code, p.id as linked_packet_id, p.kapan_id as pkt_kapan_id
                FROM polish_stocks ps
                LEFT JOIN packets p ON p.polish_stock_id = ps.id
                LEFT JOIN kapans k ON COALESCE(ps.kapan_id, p.kapan_id) = k.id
                WHERE ps.id = ?
            ");

            foreach ($submittedItems as $rowIdx => $itemRow) {
                $lineNo = (int)$rowIdx + 1;
                $stockId = (int)($itemRow['stock_id'] ?? ($itemRow['polish_stock_id'] ?? 0));
                $issueWt = round((float)($itemRow['issued_weight'] ?? 0), 3);
                $colorDesc = trim((string)($itemRow['color_description'] ?? ''));
                $clarity = trim((string)($itemRow['clarity'] ?? ''));
                $shape = trim((string)($itemRow['shape'] ?? ''));
                $currency = strtoupper(trim((string)($itemRow['asking_currency'] ?? ($isGiaJangad ? 'USD' : 'INR')))) === 'USD' ? 'USD' : 'INR';
                $askingRate = round((float)($itemRow['asking_rate'] ?? 0), 2);
                $issuePcs = (int)($itemRow['issued_pcs'] ?? 0);

                if ($stockId <= 0 && $issueWt <= 0) {
                    continue;
                }

                if ($stockId <= 0) {
                    $errors[] = "લાઇન #{$lineNo}: તૈયાર પોલિશ સ્ટોક (Packet Details) પસંદ કરો.";
                    continue;
                }

                if (in_array($stockId, $seenStockIds, true)) {
                    $errors[] = "લાઇન #{$lineNo}: એક જ પોલિશ પેકેટ એકથી વધુ વખત પસંદ કરી શકાતું નથી.";
                    continue;
                }
                $seenStockIds[] = $stockId;

                if ($issueWt <= 0) {
                    $errors[] = "લાઇન #{$lineNo}: જાંગડ વજન (Weight) શૂન્ય કરતા વધુ હોવું જોઈએ.";
                    continue;
                }

                $stkLookupStmt->execute([$stockId]);
                $stk = $stkLookupStmt->fetch(PDO::FETCH_ASSOC);
                if (!$stk) {
                    $errors[] = "લાઇન #{$lineNo}: પસંદ કરેલ પોલિશ સ્ટોક મળ્યો નથી (માત્ર તૈયાર પોલિશ સ્ટોક જ ઉમેરી શકાય છે).";
                    continue;
                }

                $isStkGia = (!empty($stk['gia_number']) || $stk['stock_type'] === 'gia_single');
                if ($isGiaSell && !$isStkGia) {
                    $errors[] = "લાઇન #{$lineNo} ({$stk['packet_no']}): GIA વેચાણ જાંગડમાં માત્ર GIA સ્ટોક જ ઉમેરી શકાય છે (Non-GIA સ્ટોક માન્ય નથી).";
                    continue;
                }
                if ($isParcelSell && $isStkGia) {
                    $errors[] = "લાઇન #{$lineNo} ({$stk['packet_no']}): પાર્સલ જાંગડમાં માત્ર Polish Parcel સ્ટોક જ ઉમેરી શકાય છે (GIA સ્ટોક માન્ય નથી).";
                    continue;
                }

                $availPcs = (int)$stk['available_pcs'];
                $availWt  = round((float)$stk['available_weight'], 3);

                if ($issueWt > $availWt + 0.0005) {
                    $errors[] = "લાઇન #{$lineNo} ({$stk['packet_no']}): ઇસ્યુ વજન ({$issueWt} Ct) હાજર પોલિશ સ્ટોક કરતાં વધુ છે (હાજર: {$availWt} Ct).";
                    continue;
                }

                // Default shape if empty
                if ($shape === '') {
                    $shape = trim((string)($stk['shape'] ?: 'ROUND'));
                }

                // Derive issued_pcs if not provided or 0
                if ($issuePcs <= 0) {
                    if ($availPcs === 1 || $issueWt >= $availWt - 0.0005) {
                        $issuePcs = max(1, $availPcs);
                    } else {
                        $ratio = $availWt > 0 ? ($issueWt / $availWt) : 1;
                        $issuePcs = max(1, (int)round($ratio * max(1, $availPcs)));
                        if ($availPcs > 0 && $issuePcs > $availPcs) {
                            $issuePcs = $availPcs;
                        }
                    }
                } elseif ($availPcs > 0 && $issuePcs > $availPcs) {
                    $errors[] = "લાઇન #{$lineNo} ({$stk['packet_no']}): ઇસ્યુ નંગ ({$issuePcs}) હાજર નંગ ({$availPcs}) કરતાં વધુ છે.";
                    continue;
                }

                $itemType = (!empty($stk['gia_number']) || $stk['stock_type'] === 'gia_single' || $isGiaJangad)
                    ? 'polish_gia'
                    : (($stk['stock_type'] === 'parcel' || $availPcs > 1) ? 'polish_parcel' : 'polish_single');

                $specStr = trim(($shape ?: 'ROUND') . ' ' . ($stk['color'] ?? '') . '/' . ($clarity ?: ($stk['clarity'] ?? '')));
                $desc = "{$stk['packet_no']} ({$specStr})";
                if (!empty($stk['gia_number'])) {
                    $desc .= " GIA: {$stk['gia_number']}";
                }

                $lineTotal = round($issueWt * $askingRate, 2);

                $totalJangadPcs += $issuePcs;
                $totalJangadWeight = round($totalJangadWeight + $issueWt, 3);

                $colorTag = trim((string)($itemRow['color_tag'] ?? ($stk['color_tag'] ?? '')));
                $lengthMm = isset($itemRow['length_mm']) && $itemRow['length_mm'] !== '' ? round((float)$itemRow['length_mm'], 2) : (!empty($stk['length_mm']) ? round((float)$stk['length_mm'], 2) : null);
                $widthMm = isset($itemRow['width_mm']) && $itemRow['width_mm'] !== '' ? round((float)$itemRow['width_mm'], 2) : (!empty($stk['width_mm']) ? round((float)$stk['width_mm'], 2) : null);
                $depthMm = isset($itemRow['depth_mm']) && $itemRow['depth_mm'] !== '' ? round((float)$itemRow['depth_mm'], 2) : (!empty($stk['depth_mm']) ? round((float)$stk['depth_mm'], 2) : null);
                $polishVal = trim((string)($itemRow['polish'] ?? ($stk['polish'] ?? '')));
                $symmetryVal = trim((string)($itemRow['symmetry'] ?? ($stk['symmetry'] ?? '')));
                $ratioVal = isset($itemRow['ratio']) && $itemRow['ratio'] !== '' ? round((float)$itemRow['ratio'], 2) : (!empty($stk['ratio']) ? round((float)$stk['ratio'], 2) : (($lengthMm > 0 && $widthMm > 0) ? round($lengthMm / $widthMm, 2) : null));
                $depthPctRaw = str_replace('%', '', (string)($itemRow['depth_percentage'] ?? ($stk['depth_pct'] ?? '')));
                $depthPctVal = $depthPctRaw !== '' ? round((float)$depthPctRaw, 2) : (($depthMm > 0 && $widthMm > 0) ? round(($depthMm / $widthMm) * 100, 2) : null);

                $validatedItems[] = [
                    'stock'                => $stk,
                    'stock_id'             => $stockId,
                    'item_type'            => $itemType,
                    'description'          => $desc,
                    'color_description'    => $colorDesc,
                    'color_tag'            => $colorTag,
                    'clarity'              => $clarity,
                    'shape'                => $shape,
                    'length_mm'            => $lengthMm,
                    'width_mm'             => $widthMm,
                    'depth_mm'             => $depthMm,
                    'polish'               => $polishVal,
                    'symmetry'             => $symmetryVal,
                    'ratio'                => $ratioVal,
                    'depth_percentage'     => $depthPctVal,
                    'issued_pcs'           => $issuePcs,
                    'issued_wt'            => $issueWt,
                    'asking_currency'      => $currency,
                    'asking_rate'          => $askingRate,
                    'total_amount'         => $lineTotal
                ];
            }

            if (empty($validatedItems) && empty($errors)) {
                $errors[] = 'કૃપા કરીને ઓછામાં ઓછો એક માન્ય પોલિશ હીરો પસંદ કરો.';
            }
        }
    }

    if (!empty($errors)) {
        set_flash('error', implode('<br>', $errors));
    } else {
        try {
            $pdo->beginTransaction();

            // 1. Insert Jangad Voucher
            $insVoucher = $pdo->prepare("
                INSERT INTO jangad_vouchers (
                    jangad_no, voucher_type, category, party_id, broker_id,
                    issue_date, total_pcs, total_weight,
                    returned_pcs, returned_weight, pending_weight, total_tops_weight,
                    status, remarks, created_by
                ) VALUES (
                    ?, 'issue', ?, ?, ?,
                    ?, ?, ?,
                    0, 0.000, ?, 0.000,
                    'issued', ?, ?
                )
            ");
            $insVoucher->execute([
                $jangadNo, $category, $partyId, $brokerId,
                $issueDate, $totalJangadPcs, $totalJangadWeight,
                $totalJangadWeight, $remarks, (int)$user['id']
            ]);
            $jangadId = (int)$pdo->lastInsertId();

            $pNameStmt = $pdo->prepare("SELECT party_name FROM parties WHERE id = ?");
            $pNameStmt->execute([$partyId]);
            $partyName = (string)($pNameStmt->fetchColumn() ?: '');

            $insItemStmt = $pdo->prepare("
                INSERT INTO jangad_items (
                    jangad_id, item_type, packet_id, polish_stock_id, kapan_id, rough_purchase_id,
                    description, color_description, color_tag, clarity, shape,
                    length_mm, width_mm, depth_mm, polish, symmetry, ratio, depth_percentage,
                    issued_pcs, issued_weight, sold_pcs, sold_weight, returned_pcs, returned_weight,
                    loss_weight, charges, asking_currency, asking_rate_usd, total_amount, status
                ) VALUES (
                    ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, 0, 0.000, 0, 0.000,
                    0.000, ?, ?, ?, ?, 'issued'
                )
            ");

            if ($isRoughJangad) {
                $lockRpStmt = $pdo->prepare("SELECT id, available_pcs, available_weight FROM rough_purchases WHERE id = ? FOR UPDATE");
                $updRpStmt = $pdo->prepare("UPDATE rough_purchases SET available_pcs = ?, available_weight = ? WHERE id = ?");

                foreach ($validatedItems as $vi) {
                    $lockRpStmt->execute([$vi['stock_id']]);
                    $lockedRp = $lockRpStmt->fetch(PDO::FETCH_ASSOC);

                    $curAvailPcs = (int)$lockedRp['available_pcs'];
                    $curAvailWt  = round((float)$lockedRp['available_weight'], 3);

                    if ($vi['issued_wt'] > $curAvailWt + 0.0005) {
                        throw new \RuntimeException("રફ સ્ટોક '{$vi['rough']['purchase_no']}' નો હાજર જથ્થો બદલાઈ ગયો છે.");
                    }

                    $rateUsd = ($vi['asking_currency'] === 'USD') ? $vi['asking_rate'] : 0.00;

                    $insItemStmt->execute([
                        $jangadId,
                        'rough_packet',
                        null,
                        null,
                        null,
                        $vi['stock_id'],
                        $vi['description'],
                        $vi['color_description'],
                        $vi['color_tag'] ?? null,
                        $vi['clarity'],
                        $vi['shape'],
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        null,
                        $vi['issued_pcs'],
                        $vi['issued_wt'],
                        $vi['asking_rate'],
                        $vi['asking_currency'],
                        $rateUsd,
                        $vi['total_amount']
                    ]);

                    $remPcs = max(0, $curAvailPcs - $vi['issued_pcs']);
                    $remWt  = max(0.0, round($curAvailWt - $vi['issued_wt'], 3));

                    $updRpStmt->execute([$remPcs, $remWt, $vi['stock_id']]);
                }
            } else {
                $lockStkStmt = $pdo->prepare("SELECT id, available_pcs, available_weight FROM polish_stocks WHERE id = ? FOR UPDATE");
                $updStkStmt = $pdo->prepare("UPDATE polish_stocks SET available_pcs = ?, available_weight = ?, status = ? WHERE id = ?");
                $updPktStmt = $pdo->prepare("
                    UPDATE packets SET jangad_id = ?, assigned_party_id = ?, current_location = ?, diamond_status = 'assigned_to_jangad'
                    WHERE id = ?
                ");

                foreach ($validatedItems as $vi) {
                    $lockStkStmt->execute([$vi['stock_id']]);
                    $lockedStk = $lockStkStmt->fetch(PDO::FETCH_ASSOC);

                    $curAvailPcs = (int)$lockedStk['available_pcs'];
                    $curAvailWt  = round((float)$lockedStk['available_weight'], 3);

                    if ($vi['issued_wt'] > $curAvailWt + 0.0005) {
                        throw new \RuntimeException("સ્ટોક '{$vi['stock']['packet_no']}' નો હાજર જથ્થો બદલાઈ ગયો છે.");
                    }

                    $linkedPktId = !empty($vi['stock']['linked_packet_id']) ? (int)$vi['stock']['linked_packet_id'] : null;
                    $sourceKapanId = !empty($vi['stock']['kapan_id']) ? (int)$vi['stock']['kapan_id'] : (!empty($vi['stock']['pkt_kapan_id']) ? (int)$vi['stock']['pkt_kapan_id'] : null);

                    $rateUsd = ($vi['asking_currency'] === 'USD') ? $vi['asking_rate'] : 0.00;

                    $insItemStmt->execute([
                        $jangadId,
                        $vi['item_type'],
                        $linkedPktId,
                        $vi['stock_id'],
                        $sourceKapanId,
                        null,
                        $vi['description'],
                        $vi['color_description'],
                        $vi['color_tag'] ?? null,
                        $vi['clarity'],
                        $vi['shape'],
                        $vi['length_mm'] ?? null,
                        $vi['width_mm'] ?? null,
                        $vi['depth_mm'] ?? null,
                        $vi['polish'] ?? null,
                        $vi['symmetry'] ?? null,
                        $vi['ratio'] ?? null,
                        $vi['depth_percentage'] ?? null,
                        $vi['issued_pcs'],
                        $vi['issued_wt'],
                        $vi['asking_rate'],
                        $vi['asking_currency'],
                        $rateUsd,
                        $vi['total_amount']
                    ]);

                    $remPcs = max(0, $curAvailPcs - $vi['issued_pcs']);
                    $remWt  = max(0.0, round($curAvailWt - $vi['issued_wt'], 3));
                    $newStkStatus = ($remWt > 0.0005 && $remPcs > 0) ? 'partially_on_jangad' : 'on_jangad';

                    $updStkStmt->execute([$remPcs, $remWt, $newStkStatus, $vi['stock_id']]);

                    // If linked to an individual packet record, log Sales Jangad issuance in diamond journey
                    if ($linkedPktId) {
                        $updPktStmt->execute([$jangadId, $partyId, "Sales Jangad: {$partyName}", $linkedPktId]);
                        $pdo->prepare("
                            INSERT INTO diamond_stage_history (
                                packet_id, diamond_no, stage_code, stage_name, party_id, party_name,
                                jangad_id, jangad_no, assignment_id, given_weight, received_weight,
                                difference_weight, pending_weight, diff_classification,
                                assigned_date, outgoing_location, receiving_location, status, notes, created_at
                            ) VALUES (
                                ?, ?, 'sales_jangad', 'Sales Jangad (Approval)', ?, ?,
                                ?, ?, 0, ?, 0.000,
                                0.000, ?, 'pending',
                                ?, ?, '', 'in_process', ?, NOW()
                            )
                        ")->execute([
                            $linkedPktId,
                            $vi['stock']['packet_no'],
                            $partyId,
                            $partyName,
                            $jangadId,
                            $jangadNo,
                            $vi['issued_wt'],
                            $vi['issued_wt'],
                            $issueDate,
                            "Sales Jangad: {$partyName}",
                            "પોલિશ તૈયાર થયા બાદ વેચાણ મેમો #{$jangadNo} પર આપેલ"
                        ]);
                    }
                }
            }

            $pdo->commit();
            $logTitle = match($jangadType) {
                'rough'  => 'Rough Jangad Created',
                'parcel' => 'Parcel Polish Jangad Created',
                default  => 'GIA Jangad for sell Created'
            };
            $voucherLabel = match($jangadType) {
                'rough'  => 'Rough Jangad (રફ જાંગડ)',
                'parcel' => 'Parcel Polish Jangad',
                default  => 'GIA Jangad for sell'
            };
            log_activity($logTitle, 'Jangad', $jangadId, "Created {$logTitle} $jangadNo: $totalJangadWeight ct ($totalJangadPcs Pcs) to Party #$partyId");
            set_flash('success', "{$voucherLabel} વાઉચર '$jangadNo' સફળતાપૂર્વક ઇસ્યુ થઈ ગયો છે ($totalJangadPcs Pcs / " . format_carat($totalJangadWeight) . ").");
            header('Location: ' . BASE_URL . '/modules/jangad/view.php?id=' . $jangadId);
            exit;
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'Jangad સેવ કરવામાં ક્ષતિ: ' . $ex->getMessage());
        }
    }
}

$pageTitle = match($jangadType) {
    'rough'  => 'Rough Jangad Form (રફ હીરા જાંગડ)',
    'parcel' => 'Parcel Polish Jangad Form (પાર્સલ પોલિશ જાંગડ)',
    default  => 'GIA Jangad for sell (GIA હીરા વેચાણ મેમો)'
};
require_once __DIR__ . '/../../includes/header.php';
?>

<?= render_page_header(
    match($jangadType) {
        'rough_sell'  => '🪨 Rough Sell Jangad (રફ વેચાણ જાંગડ)',
        'parcel_sell' => '📦 Polish Parcel Sell Jangad (પાર્સલ પોલિશ વેચાણ જાંગડ)',
        'gia_send'    => '🔬 Polish GIA ma moklel Jangad (GIA માં મોકલેલ પોલિશ જાંગડ)',
        default       => '💎 Polish GIA Sell Jangad (GIA હીરા વેચાણ મેમો)'
    },
    match($jangadType) {
        'rough_sell'  => 'રફ પેકેટ્સ / લોટ ગ્રાહક કે દલાલને વેચાણ / જોવા (Memo) માટે આપો',
        'parcel_sell' => 'તૈયાર પોલિશ પાર્સલ સ્ટોક ગ્રાહક કે દલાલને વેચાણ / જોવા (Memo) માટે આપો',
        'gia_send'    => 'પોલિશ હીરા GIA / IGI લેબોરેટરીમાં સર્ટિફિકેશન / ગ્રેડિંગ માટે મોકલો',
        default       => 'GIA સર્ટિફાઇડ પોલિશ હીરા ગ્રાહક કે દલાલને વેચાણ / જોવા (Memo) માટે આપો'
    },
    'file-invoice',
    ($isRoughSell 
        ? '<a href="' . BASE_URL . '/modules/rough/index.php?tab=stock" class="btn btn-outline-primary btn-sm px-3">' . svg_icon('shapes', 'me-1') . 'હાજર Rough Stock</a>'
        : '<a href="' . BASE_URL . '/modules/polish/index.php?tab=' . ($isGiaSell ? 'gia_stock' : ($isParcelSell ? 'parcel_stock' : 'gia_stock')) . '" class="btn btn-outline-primary btn-sm px-3">' . svg_icon('gem', 'me-1') . 'તૈયાર પોલિશ સ્ટોક</a>') .
    '<a href="' . BASE_URL . '/modules/jangad/index.php" class="btn btn-outline-secondary btn-sm px-3 ms-2">' . svg_icon('arrow-left', 'me-1') . 'Jangad યાદી</a>',
    'primary'
) ?>

<div class="d-flex justify-content-end mb-3">
    <span class="badge bg-light text-dark font-mono border py-2 px-3">
        <?= svg_icon('lock', 'me-1 text-muted') ?>Jangad No: <strong><?= e($defaultJangadNo) ?></strong>
    </span>
</div>

<!-- Business Rule Notice -->
<div class="alert alert-success border d-flex align-items-center gap-3 rounded-3 mb-3 py-2 px-3" style="background: #f0fdf4; border-color: #bbf7d0 !important;">
    <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 32px; height: 32px; background: #dcfce7; color: #15803d;">
        <?= svg_icon('circle-info') ?>
    </div>
    <div class="small text-dark">
        <strong>નિયમ (<?= match($jangadType) {
            'rough_sell'  => 'Rough Sell Jangad',
            'parcel_sell' => 'Polish Parcel Sell Jangad',
            'gia_send'    => 'Polish GIA ma moklel Jangad',
            default       => 'Polish GIA Sell Jangad'
        } ?>):</strong>
        <?php if ($isRoughSell): ?>
            આ ફોર્મમાં <strong>માત્ર રફ સ્ટોક (Rough Stock)</strong> જ પસંદ કરી શકાશે (Polish સ્ટોક આમાં આવશે નહીં).
        <?php elseif ($isParcelSell): ?>
            આ ફોર્મમાં <strong>માત્ર પોલિશ પાર્સલ સ્ટોક (Polish Parcel Stock)</strong> જ પસંદ કરી શકાશે (GIA સ્ટોક આમાં આવશે નહીં).
        <?php elseif ($isGiaSell): ?>
            આ ફોર્મમાં <strong>માત્ર GIA સર્ટિફાઇડ પોલિશ સ્ટોક (GIA Stock)</strong> જ પસંદ કરી શકાશે (Non-GIA સ્ટોક આમાં આવશે નહીં).
        <?php else: ?>
            આ ફોર્મમાં <strong>GIA / IGI લેબોરેટરીમાં સર્ટિફિકેશન માટે મોકલવાના પોલિશ હીરા</strong> પસંદ થશે.
        <?php endif; ?>
    </div>
</div>

<?php if (empty($activeStocksJs)): ?>
    <div class="card-erp p-5 text-center">
        <div class="mb-3"><?= svg_icon('gem', 'text-muted opacity-50', 36) ?></div>
        <h5 class="fw-bold text-dark">
            <?php if ($isRoughSell): ?>
                હાલમાં કોઈ ઉપલબ્ધ રફ સ્ટોક (Rough Stock) નથી
            <?php elseif ($isGiaSell): ?>
                હાલમાં કોઈ તૈયાર GIA પોલિશ સ્ટોક (GIA Stock) ઉપલબ્ધ નથી
            <?php elseif ($isParcelSell): ?>
                હાલમાં કોઈ તૈયાર પોલિશ પાર્સલ સ્ટોક (Polish Parcel Stock) ઉપલબ્ધ નથી
            <?php else: ?>
                હાલમાં GIA મોકલવા માટે કોઈ તૈયાર પોલિશ સ્ટોક ઉપલબ્ધ નથી
            <?php endif; ?>
        </h5>
        <p class="text-muted small mb-4">
            <?php if ($isRoughSell): ?>
                રફ જાંગડ બનાવવા માટે પહેલા રફ ખરીદી (Rough Purchase) હોવી જરૂરી છે.
            <?php elseif ($isGiaSell): ?>
                GIA વેચાણ જાંગડ બનાવવા માટે પહેલા GIA ખરીદી (Polish GIA Purchase) અથવા સિંગલ પોલિશ સ્ટોક હોવો જરૂરી છે.
            <?php elseif ($isParcelSell): ?>
                પાર્સલ જાંગડ બનાવવા માટે પહેલા પાર્સલ ખરીદી (Polish Parcel Purchase) અથવા પાર્સલ સ્ટોક હોવો જરૂરી છે.
            <?php else: ?>
                GIA મોકલવા માટે પહેલા ફેક્ટરી અથવા ખરીદીમાંથી તૈયાર પોલિશ સ્ટોક હોવો જરૂરી છે.
            <?php endif; ?>
        </p>
        <div class="d-flex justify-content-center gap-2">
            <?php if ($isRoughSell): ?>
                <a href="<?= BASE_URL ?>/modules/rough/index.php?tab=stock" class="btn btn-primary px-4">
                    <?= svg_icon('shapes', 'me-1') ?>Rough Stock માં જાઓ
                </a>
                <a href="<?= BASE_URL ?>/modules/rough_purchase/create.php" class="btn btn-outline-primary px-4">
                    <?= svg_icon('plus', 'me-1') ?>નવી Rough Purchase કરો
                </a>
            <?php else: ?>
                <a href="<?= BASE_URL ?>/modules/polish/index.php?tab=<?= $isGiaSell ? 'gia_stock' : ($isParcelSell ? 'parcel_stock' : 'gia_stock') ?>" class="btn btn-primary px-4">
                    <?= svg_icon('award', 'me-1') ?>Polish Stock માં જાઓ
                </a>
                <a href="<?= BASE_URL ?>/modules/polish_purchase/create.php?type=<?= $isParcelSell ? 'parcel' : 'gia' ?>" class="btn btn-outline-primary px-4">
                    <?= svg_icon('plus', 'me-1') ?>નવી Polish Purchase કરો
                </a>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <form action="<?= BASE_URL ?>/modules/jangad/create.php?type=<?= e($jangadType) ?>" method="POST" id="salesJangadForm" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="jangad_type" value="<?= e($jangadType) ?>">

        <!-- ================= SECTION 1: HEADER FIELDS ================= -->
        <div class="card-erp mb-4 shadow-xs border">
            <div class="card-header bg-white py-3 px-3 border-bottom d-flex align-items-center justify-content-between">
                <h6 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2">
                    <span class="rounded p-1 bg-primary-subtle text-primary d-inline-flex"><?= svg_icon('file-lines') ?></span>
                    <span>૧. મુખ્ય વિગતો (<?= match($jangadType) {
                        'rough_sell'  => 'Rough Sell Jangad Header',
                        'parcel_sell' => 'Parcel Polish Jangad Header',
                        'gia_send'    => 'GIA Lab Outward Header',
                        default       => 'GIA Sell Jangad Header'
                    } ?>)</span>
                </h6>
                <span class="badge bg-primary-subtle text-primary border font-mono small">
                    <?= match($jangadType) {
                        'rough_sell'  => '🪨 Rough Packets Stock',
                        'parcel_sell' => '📦 Parcel Polish Stock',
                        'gia_send'    => '🔬 GIA Lab Outward',
                        default       => '💎 GIA Certified Polish'
                    } ?>
                </span>
            </div>
            <div class="card-body p-3">
                <div class="row g-3">
                    <!-- 1. Party Name -->
                    <div class="col-md-5">
                        <label class="form-label small fw-bold text-dark mb-1">
                            <?= $isGiaSend ? 'Lab / Party (લેબ / પાર્ટીનું નામ)' : 'Party (પાર્ટી / ગ્રાહકનું નામ)' ?> <span class="text-danger">*</span>
                        </label>
                        <select name="party_id" id="party_select" class="form-select" required>
                            <option value="">પાર્ટી શોધો અથવા પસંદ કરો...</option>
                        </select>
                        <div class="form-text small text-muted">
                            <?= $isGiaSend ? 'જે GIA / IGI લેબોરેટરી અથવા પાર્ટીને મોકલવાના છે' : 'જે પાર્ટીને જાંગડ પર હીરા જોવા/વેચાણ માટે આપવાના છે' ?>
                        </div>
                    </div>

                    <!-- 2. Broker Name -->
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-dark mb-1">
                            Broker (દલાલનું નામ)
                        </label>
                        <select name="broker_id" id="broker_select" class="form-select">
                            <option value="">Direct (કોઈ દલાલ નથી)</option>
                            <?php foreach ($brokers as $br): ?>
                                <option value="<?= (int)$br['id'] ?>"><?= e($br['party_name']) ?><?= !empty($br['city']) ? ' (' . e($br['city']) . ')' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text small text-muted">જો દલાલ મારફત હોય તો દલાલ પસંદ કરો</div>
                    </div>

                    <!-- 3. Issue Date (Default Today but editable) -->
                    <div class="col-md-3">
                        <label class="form-label small fw-bold text-dark mb-1">
                            Issue Date (ઇસ્યુ તારીખ) <span class="text-danger">*</span>
                        </label>
                        <input type="date" name="issue_date" id="issue_date_input" class="form-control font-mono fw-semibold" value="<?= date('Y-m-d') ?>" required>
                        <div class="form-text small text-muted">આજની તારીખ (Default Today but editable)</div>
                    </div>

                    <!-- Supporting fields (Category dropdown REMOVED from frontend; clean 3-col 4+4+4 grid) -->
                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted mb-1">જાંગડ નંબર (Auto No)</label>
                        <input type="text" name="jangad_no" class="form-control font-mono bg-light text-dark fw-bold" value="<?= e($defaultJangadNo) ?>" readonly>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label small fw-bold text-muted mb-1">નોંધ (Remarks)</label>
                        <input type="text" name="remarks" class="form-control" placeholder="<?= $isRoughSell ? 'Rough Approval, ભાવ ચર્ચા...' : ($isGiaSend ? 'GIA Lab Certification, વિગત...' : ($isGiaSell ? 'GIA Approval, ભાવ ચર્ચા...' : 'Parcel Approval, ભાવ ચર્ચા...')) ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- ================= SECTION 2: STOCK TABLE ================= -->
        <div class="card-erp mb-4 shadow-xs border">
            <div class="card-header bg-white py-3 px-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h6 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2">
                        <span class="rounded p-1 <?= $isRoughSell ? 'bg-warning-subtle text-warning' : ($isGiaSend ? 'bg-purple-subtle text-purple' : 'bg-success-subtle text-success') ?> d-inline-flex">
                            <?= svg_icon($isRoughSell ? 'diamond' : ($isGiaSend ? 'award' : 'gem')) ?>
                        </span>
                        <span>
                            <?= match($jangadType) {
                                'rough_sell'  => '૨. રફ હીરા વિગત ટેબલ (Rough Diamonds Table)',
                                'parcel_sell' => '૨. પાર્સલ પોલિશ હીરા વિગત ટેબલ (Parcel Polish Diamonds Table)',
                                'gia_send'    => '૨. GIA મોકલેલ પોલિશ હીરા ટેબલ (Polish GIA Outward Table)',
                                default       => '૨. GIA હીરા વિગત ટેબલ (GIA Polish Diamonds Table)'
                            } ?>
                        </span>
                    </h6>
                    <small class="text-muted">માત્ર ઉપલબ્ધ <?= $isRoughSell ? 'Rough Stock' : 'Polish Stock' ?> (કુલ <?= count($activeStocksJs) ?> પેકેટ્સ હાજર) જ ઉમેરી શકાશે</small>
                </div>
                <button type="button" class="btn btn-primary btn-sm px-3 fw-bold shadow-xs" id="addPolishRowBtn">
                    <?= svg_icon('plus', 'me-1') ?>+ નવી લાઇન ઉમેરો (+ Add Row)
                </button>
            </div>

            <div class="card-body p-3">
                <div class="table-responsive mb-3" style="min-height: 180px;">
                    <table class="table table-bordered align-middle mb-0" id="polishJangadTable" style="min-width: <?= $isGiaSend ? '1460px' : ($isGiaSell ? '1120px' : ($isRoughJangad ? '1020px' : '980px')) ?>;">
                        <?php if ($isRoughJangad): ?>
                            <!-- ROUGH JANGAD COLUMNS: Sr No, Packet No, Color Description, Clarity, Weight, Price per ct (₹ & $), Total, Action -->
                            <colgroup>
                                <col style="width: 60px;">  <!-- Sr No -->
                                <col style="width: 250px;"> <!-- Packet No -->
                                <col style="width: 180px;"> <!-- Color Description -->
                                <col style="width: 120px;"> <!-- Clarity -->
                                <col style="width: 110px;"> <!-- Weight -->
                                <col style="width: 180px;"> <!-- Price per ct (₹ & $) -->
                                <col style="width: 130px;"> <!-- Total -->
                                <col style="width: 50px;">  <!-- Action -->
                            </colgroup>
                            <thead class="table-light text-center small text-uppercase fw-bold text-secondary">
                                <tr>
                                    <th class="text-center py-2.5 text-nowrap" style="white-space: nowrap;">Sr No</th>
                                    <th class="text-start py-2.5 text-nowrap">Packet No *</th>
                                    <th class="text-start py-2.5 text-nowrap">Color Desc</th>
                                    <th class="text-center py-2.5 text-nowrap">Clarity</th>
                                    <th class="text-end py-2.5 text-nowrap">Wt (Ct) *</th>
                                    <th class="text-start py-2.5 text-nowrap">Price/Ct (₹ &amp; $)</th>
                                    <th class="text-end py-2.5 text-nowrap">Total</th>
                                    <th class="text-center py-2.5 text-nowrap">Action</th>
                                </tr>
                            </thead>
                        <?php elseif ($isGiaSend): ?>
                            <!-- GIA CERTIFICATION JANGAD COLUMNS:
                                 SR NO, PACKET NO (CLIENT PACKET NO), WEIGHT(CT), SHAPE, COLOR TAG, COLOR DESCRIPTION, CLARITY, LENGTH, WIDTH, DEPTH, POLISH, SYMMETRY, RATIO, DEPTH%, ACTION -->
                            <colgroup>
                                <col style="width: 60px;">  <!-- Sr No -->
                                <col style="width: 200px;"> <!-- Packet No -->
                                <col style="width: 95px;">  <!-- Weight (Ct) -->
                                <col style="width: 95px;">  <!-- Shape -->
                                <col style="width: 100px;"> <!-- Color Tag -->
                                <col style="width: 140px;"> <!-- Color Description -->
                                <col style="width: 85px;">  <!-- Clarity -->
                                <col style="width: 75px;">  <!-- Length -->
                                <col style="width: 75px;">  <!-- Width -->
                                <col style="width: 75px;">  <!-- Depth -->
                                <col style="width: 75px;">  <!-- Polish -->
                                <col style="width: 90px;">  <!-- Symmetry -->
                                <col style="width: 90px;">  <!-- Ratio -->
                                <col style="width: 95px;">  <!-- Depth % -->
                                <col style="width: 50px;">  <!-- Action -->
                            </colgroup>
                            <thead class="table-light text-center small text-uppercase fw-bold text-secondary">
                                <tr>
                                    <th class="text-center py-2.5 text-nowrap" style="white-space: nowrap;">Sr No</th>
                                    <th class="text-start py-2.5 text-nowrap">Packet No *</th>
                                    <th class="text-end py-2.5 text-nowrap">Wt (Ct) *</th>
                                    <th class="text-center py-2.5 text-nowrap">Shape</th>
                                    <th class="text-center py-2.5 text-nowrap">Color Tag</th>
                                    <th class="text-start py-2.5 text-nowrap">Color Desc</th>
                                    <th class="text-center py-2.5 text-nowrap">Clarity</th>
                                    <th class="text-end py-2.5 text-nowrap">Length</th>
                                    <th class="text-end py-2.5 text-nowrap">Width</th>
                                    <th class="text-end py-2.5 text-nowrap">Depth</th>
                                    <th class="text-center py-2.5 text-nowrap">Polish</th>
                                    <th class="text-center py-2.5 text-nowrap">Symmetry</th>
                                    <th class="text-end py-2.5 text-nowrap">Ratio</th>
                                    <th class="text-end py-2.5 text-nowrap">Depth %</th>
                                    <th class="text-center py-2.5 text-nowrap">Action</th>
                                </tr>
                            </thead>
                        <?php elseif ($isGiaSell): ?>
                            <!-- GIA JANGAD COLUMNS: Sr No, Packet Details, Color Desc, Clarity, Shape, Weight, Asking Price Per Ct($ or ₹), Total, Action -->
                            <colgroup>
                                <col style="width: 60px;">  <!-- Sr No -->
                                <col style="width: 250px;"> <!-- Packet Details -->
                                <col style="width: 150px;"> <!-- Color Desc -->
                                <col style="width: 90px;">  <!-- Clarity -->
                                <col style="width: 95px;">  <!-- Shape -->
                                <col style="width: 95px;">  <!-- Weight -->
                                <col style="width: 165px;"> <!-- Asking Price Per Ct($ or ₹) -->
                                <col style="width: 120px;"> <!-- Total -->
                                <col style="width: 45px;">  <!-- Action -->
                            </colgroup>
                            <thead class="table-light text-center small text-uppercase fw-bold text-secondary">
                                <tr>
                                    <th class="text-center py-2.5 text-nowrap" style="white-space: nowrap;">Sr No</th>
                                    <th class="text-start py-2.5 text-nowrap">Packet Info *</th>
                                    <th class="text-start py-2.5 text-nowrap">Color Desc</th>
                                    <th class="text-center py-2.5 text-nowrap">Clarity</th>
                                    <th class="text-center py-2.5 text-nowrap">Shape</th>
                                    <th class="text-end py-2.5 text-nowrap">Wt (Ct) *</th>
                                    <th class="text-start py-2.5 text-nowrap">Price/Ct ($/₹)</th>
                                    <th class="text-end py-2.5 text-nowrap">Total</th>
                                    <th class="text-center py-2.5 text-nowrap">Action</th>
                                </tr>
                            </thead>
                        <?php else: ?>
                            <!-- PARCEL POLISH JANGAD COLUMNS: Sr No, Packet No, Color Desc, Clarity, Weight, Asking Price per ct (INR & $), Total, Return, Action -->
                            <colgroup>
                                <col style="width: 60px;">  <!-- Sr No -->
                                <col style="width: 240px;"> <!-- Packet No -->
                                <col style="width: 160px;"> <!-- Color Desc -->
                                <col style="width: 100px;"> <!-- Clarity -->
                                <col style="width: 100px;"> <!-- Weight -->
                                <col style="width: 170px;"> <!-- Asking Price per ct (INR & $) -->
                                <col style="width: 120px;"> <!-- Total -->
                                <col style="width: 95px;">  <!-- Return -->
                                <col style="width: 50px;">  <!-- Action -->
                            </colgroup>
                            <thead class="table-light text-center small text-uppercase fw-bold text-secondary">
                                <tr>
                                    <th class="text-center py-2.5 text-nowrap" style="white-space: nowrap;">Sr No</th>
                                    <th class="text-start py-2.5 text-nowrap">Packet No *</th>
                                    <th class="text-start py-2.5 text-nowrap">Color Desc</th>
                                    <th class="text-start py-2.5 text-nowrap">Clarity</th>
                                    <th class="text-end py-2.5 text-nowrap">Wt (Ct) *</th>
                                    <th class="text-start py-2.5 text-nowrap">Price/Ct (₹/$)</th>
                                    <th class="text-end py-2.5 text-nowrap">Total</th>
                                    <th class="text-center py-2.5 text-nowrap">Return</th>
                                    <th class="text-center py-2.5 text-nowrap">Action</th>
                                </tr>
                            </thead>
                        <?php endif; ?>

                        <tbody id="polishJangadBody"></tbody>
                        <tfoot class="table-light fw-bold" style="background: #f8fafc; border-top: 2px solid #cbd5e1;">
                            <?php if ($isGiaSend): ?>
                                <tr>
                                    <td colspan="2" class="text-end text-dark py-2.5">
                                        કુલ જાંગડ સમરી (<span id="sum_item_count" class="font-mono text-primary">0</span> આઇટમ):
                                    </td>
                                    <td class="text-end font-mono text-primary fs-6 py-2.5" id="sum_total_wt">0.000 Ct</td>
                                    <td colspan="12" class="text-muted small py-2.5 text-start ps-3">
                                        <?= svg_icon('award', 'text-primary me-1', 14) ?>GIA લેબોરેટરી સર્ટિફિકેશન જાંગડ (GIA Lab Certification Outward)
                                    </td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="<?= $isGiaSell ? '5' : '4' ?>" class="text-end text-dark py-2.5">
                                        કુલ જાંગડ સમરી (<span id="sum_item_count" class="font-mono text-primary">0</span> આઇટમ):
                                    </td>
                                    <td class="text-end font-mono text-primary fs-6 py-2.5" id="sum_total_wt">0.000 Ct</td>
                                    <td class="text-end text-muted small py-2.5">કુલ માંગ રકમ:</td>
                                    <td class="text-end font-mono text-success fs-6 py-2.5" id="sum_total_val"><?= $isGiaSell ? '$ 0.00' : '₹ 0.00' ?></td>
                                    <td colspan="2" class="text-center small text-muted py-2.5" id="sum_extra_curr"></td>
                                </tr>
                            <?php endif; ?>
                        </tfoot>
                    </table>
                </div>

                <div class="d-flex justify-content-between align-items-center pt-3 border-top flex-wrap gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm px-3" id="addAnotherRowBtn">
                        <?= svg_icon('plus', 'me-1') ?>બીજી લાઇન ઉમેરો (+ Add Row)
                    </button>
                    <div class="d-flex gap-2">
                        <a href="<?= BASE_URL ?>/modules/jangad/index.php" class="btn btn-outline-secondary px-4">રદ કરો (Cancel)</a>
                        <button type="submit" class="btn btn-primary px-4 fw-bold shadow-sm">
                            <?= svg_icon('file-invoice', 'me-1') ?><span><?= match($jangadType) {
                                'rough_sell'  => 'Rough Sell Jangad ઇસ્યુ કરો &amp; પ્રિન્ટ જુઓ',
                                'parcel_sell' => 'Polish Parcel Jangad ઇસ્યુ કરો &amp; પ્રિન્ટ જુઓ',
                                'gia_send'    => 'GIA Lab Outward Jangad ઇસ્યુ કરો &amp; પ્રિન્ટ જુઓ',
                                default       => 'GIA Sell Jangad ઇસ્યુ કરો &amp; પ્રિન્ટ જુઓ'
                            } ?></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </form>
<?php endif; ?>

<style>
.locked-input {
    background-color: #f1f5f9 !important;
    color: #1e293b !important;
    cursor: not-allowed !important;
    border-color: #cbd5e1 !important;
    font-weight: 600;
}
.locked-input:focus {
    box-shadow: none !important;
    border-color: #cbd5e1 !important;
    outline: none !important;
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const jangadType = '<?= $jangadType ?>';
    const isRoughMode = (jangadType === 'rough_sell' || jangadType === 'rough');
    const isParcelMode = (jangadType === 'parcel_sell' || jangadType === 'parcel');
    const isGiaSellMode = (jangadType === 'gia_sell' || jangadType === 'gia');
    const isGiaSendMode = (jangadType === 'gia_send' || jangadType === 'lab_gia');
    const isGiaMode = (isGiaSellMode || isGiaSendMode);
    const stocks = <?= json_encode($activeStocksJs, JSON_UNESCAPED_UNICODE) ?>;
    const preselectedStockId = <?= (int)$preselectedStockId ?>;
    const partiesByCategory = <?= json_encode($partiesByCategory, JSON_UNESCAPED_UNICODE) ?>;
    const activeCategory = '<?= $backendCategory ?>';

    // 1. Party Dropdown (Searchable TomSelect) - Category set automatically in backend
    const partySelect = document.getElementById('party_select');
    let partyTs = null;

    function populatePartyDropdown(category) {
        if (!partySelect) return;
        let list = partiesByCategory[category] || [];
        if (list.length === 0) {
            list = partiesByCategory['all'] || [];
        }

        if (partyTs) {
            partyTs.destroy();
            partyTs = null;
        }
        partySelect.innerHTML = '<option value="">પાર્ટી શોધો અથવા પસંદ કરો...</option>';
        list.forEach(p => {
            const opt = document.createElement('option');
            opt.value = p.id;
            opt.textContent = p.party_name + (p.city ? ` (${p.city})` : '');
            partySelect.appendChild(opt);
        });

        if (typeof TomSelect !== 'undefined') {
            partyTs = new TomSelect(partySelect, {
                dropdownParent: 'body',
                create: false,
                placeholder: 'પાર્ટી શોધો અથવા પસંદ કરો...',
                searchField: ['text']
            });
        }
    }

    populatePartyDropdown(activeCategory);

    // Broker TomSelect
    if (typeof TomSelect !== 'undefined' && document.getElementById('broker_select')) {
        new TomSelect('#broker_select', {
            dropdownParent: 'body',
            allowEmptyOption: true,
            placeholder: 'દલાલ પસંદ કરો...'
        });
    }

    // 2. Dynamic Table Rows Engine
    const tbody = document.getElementById('polishJangadBody');
    const addBtn = document.getElementById('addPolishRowBtn');
    const addAnotherBtn = document.getElementById('addAnotherRowBtn');
    if (!tbody || !addBtn) return;

    let rowCounter = 0;

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function getStockOptionsHtml(selectedId = 0) {
        const placeholder = isRoughMode 
            ? 'રફ પેકેટ પસંદ કરો...' 
            : (isGiaSendMode 
                ? 'GIA મોકલવા માટે પેકેટ પસંદ કરો...' 
                : (isGiaSellMode ? 'GIA પેકેટ પસંદ કરો...' : 'પોલિશ પાર્સલ પેકેટ પસંદ કરો...'));
        let html = '<option value="">' + placeholder + '</option>';
        stocks.forEach(s => {
            const sel = (s.id === selectedId) ? 'selected' : '';
            const searchExtra = escapeHtml(`${s.packet_no} ${s.color_description || ''} ${s.clarity || ''} ${s.available_weight}ct`);
            html += `<option value="${s.id}" data-search="${searchExtra}" ${sel}>${escapeHtml(s.packet_no)}</option>`;
        });
        return html;
    }

    function renumberRows() {
        const rows = tbody.querySelectorAll('.polish-jangad-row');
        rows.forEach((row, idx) => {
            const srCell = row.querySelector('.row-sr-no');
            if (srCell) {
                srCell.textContent = (idx + 1);
            }
        });
    }

    function addRow(defaultStockId = 0) {
        const idx = rowCounter++;
        const tr = document.createElement('tr');
        tr.className = 'polish-jangad-row';
        tr.dataset.idx = idx;

        if (isRoughMode) {
            // ROUGH JANGAD ROW LAYOUT:
            // Serial No, Packet No, Color Description, Clarity, Wt, Price per ct (₹ & $), Total, Action
            // Specs (Color, Clarity, Wt) are LOCKED / DISABLED (readonly).
            // Price is EDITABLE.
            tr.innerHTML = `
                <!-- 1. Serial No -->
                <td class="text-center font-mono fw-bold text-secondary row-sr-no">
                    1
                </td>

                <!-- 2. Packet No (Shows ONLY Packet No) -->
                <td>
                    <select name="items[${idx}][stock_id]" class="form-select form-select-sm polish-stock-select font-mono fw-bold" required>
                        ${getStockOptionsHtml(defaultStockId)}
                    </select>
                    <input type="hidden" name="items[${idx}][issued_pcs]" class="issue-pcs-input" value="0">
                </td>

                <!-- 3. Color Description (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][color_description]" class="form-control form-control-sm color-desc-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 4. Clarity (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][clarity]" class="form-control form-control-sm font-mono text-center clarity-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 5. Weight (Ct) (Disabled / Readonly) -->
                <td>
                    <input type="number" name="items[${idx}][issued_weight]" class="form-control form-control-sm font-mono text-end fw-bold issue-wt-input locked-input" readonly tabindex="-1" min="0.001" step="0.001" value="0.000" required>
                </td>

                <!-- 6. Price Per Ct (₹ & $) (EDITABLE - Default 0.00) -->
                <td>
                    <div class="input-group input-group-sm">
                        <select name="items[${idx}][asking_currency]" class="form-select form-select-sm asking-currency-select fw-semibold" style="max-width: 78px; padding-left: 6px; padding-right: 18px;">
                            <option value="INR">₹ INR</option>
                            <option value="USD">$ USD</option>
                        </select>
                        <input type="number" name="items[${idx}][asking_rate]" class="form-control form-control-sm font-mono text-end fw-bold asking-rate-input" min="0" step="0.01" value="0.00" placeholder="ભાવ / Ct">
                    </div>
                </td>

                <!-- 7. Total (Calculated) -->
                <td class="text-end font-mono fw-bold text-success row-value-cell" style="font-size: 0.9rem;">
                    ₹ 0.00
                </td>

                <!-- 8. Action -->
                <td class="text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm p-1 remove-row-btn" title="હટાવો">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <line x1="10" y1="11" x2="10" y2="17"></line>
                            <line x1="14" y1="11" x2="14" y2="17"></line>
                        </svg>
                    </button>
                </td>
            `;
        } else if (isGiaSendMode) {
            // GIA CERTIFICATION JANGAD ROW LAYOUT:
            // SERIAL NO, PACKET NO (CLIENT PACKET NO), Wt(CT), SHAPE, COLOR TAG, COLOR DESCRIPTION, CLARITY,
            // LENGTH, WIDTH, DEPTH, POLISH, SYMETTERY, RATION(LENGTH/WIDTH), DEPTH%({DEPTH/WIDTH}*100), ACTION
            // All fetched diamond specs are LOCKED / DISABLED (readonly).
            tr.innerHTML = `
                <!-- 1. Serial No -->
                <td class="text-center font-mono fw-bold text-secondary row-sr-no">
                    1
                </td>

                <!-- 2. Packet No (Client Packet No) (Shows ONLY Packet No) -->
                <td>
                    <select name="items[${idx}][stock_id]" class="form-select form-select-sm polish-stock-select font-mono fw-bold" required>
                        ${getStockOptionsHtml(defaultStockId)}
                    </select>
                    <input type="hidden" name="items[${idx}][issued_pcs]" class="issue-pcs-input" value="1">
                    <input type="hidden" name="items[${idx}][asking_rate]" class="asking-rate-input" value="0.00">
                    <input type="hidden" name="items[${idx}][asking_currency]" class="asking-currency-select" value="USD">
                </td>

                <!-- 3. Weight (Ct) (Disabled / Readonly) -->
                <td>
                    <input type="number" name="items[${idx}][issued_weight]" class="form-control form-control-sm font-mono text-end fw-bold issue-wt-input locked-input" readonly tabindex="-1" min="0.001" step="0.001" value="0.000" required>
                </td>

                <!-- 4. Shape (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][shape]" class="form-control form-control-sm font-mono text-center shape-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 5. Color Tag (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][color_tag]" class="form-control form-control-sm font-mono text-center color-tag-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 6. Color Description (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][color_description]" class="form-control form-control-sm color-desc-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 7. Clarity (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][clarity]" class="form-control form-control-sm font-mono text-center clarity-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 8. Length (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][length_mm]" class="form-control form-control-sm font-mono text-end length-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 9. Width (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][width_mm]" class="form-control form-control-sm font-mono text-end width-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 10. Depth (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][depth_mm]" class="form-control form-control-sm font-mono text-end depth-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 11. Polish (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][polish]" class="form-control form-control-sm font-mono text-center polish-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 12. Symetterry (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][symmetry]" class="form-control form-control-sm font-mono text-center symmetry-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 13. Ration (Length/Width) (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][ratio]" class="form-control form-control-sm font-mono text-end ratio-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 14. Depth% ({Depth/Width}*100) (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][depth_percentage]" class="form-control form-control-sm font-mono text-end depth-pct-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 15. Action (Remove row) -->
                <td class="text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm p-1 remove-row-btn" title="હટાવો">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <line x1="10" y1="11" x2="10" y2="17"></line>
                            <line x1="14" y1="11" x2="14" y2="17"></line>
                        </svg>
                    </button>
                </td>
            `;
        } else if (isGiaSellMode) {
            // GIA JANGAD ROW LAYOUT:
            // Serial No, Packet Info, Color Describtion, Clarity, Shape, Wt, Asking Price Per Ct($ or ₹), Total, Action
            // Specs (Color, Clarity, Shape, Wt) are LOCKED / DISABLED (readonly).
            // Asking Price is EDITABLE.
            tr.innerHTML = `
                <!-- 1. Serial No -->
                <td class="text-center font-mono fw-bold text-secondary row-sr-no">
                    1
                </td>

                <!-- 2. Packet Details (Shows ONLY Packet No) -->
                <td>
                    <select name="items[${idx}][stock_id]" class="form-select form-select-sm polish-stock-select font-mono fw-bold" required>
                        ${getStockOptionsHtml(defaultStockId)}
                    </select>
                    <input type="hidden" name="items[${idx}][issued_pcs]" class="issue-pcs-input" value="1">
                </td>

                <!-- 3. Color Describtion (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][color_description]" class="form-control form-control-sm color-desc-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 4. Clarity (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][clarity]" class="form-control form-control-sm font-mono text-center clarity-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 5. Shape (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][shape]" class="form-control form-control-sm font-mono text-center shape-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 6. Weight (Ct) (Disabled / Readonly) -->
                <td>
                    <input type="number" name="items[${idx}][issued_weight]" class="form-control form-control-sm font-mono text-end fw-bold issue-wt-input locked-input" readonly tabindex="-1" min="0.001" step="0.001" value="0.000" required>
                </td>

                <!-- 7. Asking Price Per Ct ($ or ₹) (EDITABLE - Default 0.00) -->
                <td>
                    <div class="input-group input-group-sm">
                        <select name="items[${idx}][asking_currency]" class="form-select form-select-sm asking-currency-select fw-semibold" style="max-width: 76px; padding-left: 6px; padding-right: 18px;">
                            <option value="USD">$ USD</option>
                            <option value="INR">₹ INR</option>
                        </select>
                        <input type="number" name="items[${idx}][asking_rate]" class="form-control form-control-sm font-mono text-end fw-bold asking-rate-input" min="0" step="0.01" value="0.00" placeholder="ભાવ / Ct">
                    </div>
                </td>

                <!-- 8. Total (Calculated) -->
                <td class="text-end font-mono fw-bold text-success row-value-cell" style="font-size: 0.9rem;">
                    $ 0.00
                </td>

                <!-- 9. Action -->
                <td class="text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm p-1 remove-row-btn" title="હટાવો">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <line x1="10" y1="11" x2="10" y2="17"></line>
                            <line x1="14" y1="11" x2="14" y2="17"></line>
                        </svg>
                    </button>
                </td>
            `;
        } else {
            // PARCEL JANGAD ROW LAYOUT:
            // Serial No, Packet No, Info Color Description, Clearity, Wt, Asking Price per ct (INR & $), Total, Return, Action
            // Specs (Color, Clarity, Wt) are LOCKED / DISABLED (readonly).
            // Asking Price is EDITABLE.
            tr.innerHTML = `
                <!-- 1. Serial No -->
                <td class="text-center font-mono fw-bold text-secondary row-sr-no">
                    1
                </td>

                <!-- 2. Packet No (Shows ONLY Packet No) -->
                <td>
                    <select name="items[${idx}][stock_id]" class="form-select form-select-sm polish-stock-select font-mono fw-bold" required>
                        ${getStockOptionsHtml(defaultStockId)}
                    </select>
                    <input type="hidden" name="items[${idx}][issued_pcs]" class="issue-pcs-input" value="0">
                </td>

                <!-- 3. Details Color Description (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][color_description]" class="form-control form-control-sm color-desc-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 4. Clearity (Disabled / Readonly) -->
                <td>
                    <input type="text" name="items[${idx}][clarity]" class="form-control form-control-sm font-mono text-center clarity-input locked-input" readonly tabindex="-1" placeholder="—" value="">
                </td>

                <!-- 5. Weight (Ct) (Disabled / Readonly) -->
                <td>
                    <input type="number" name="items[${idx}][issued_weight]" class="form-control form-control-sm font-mono text-end fw-bold issue-wt-input locked-input" readonly tabindex="-1" min="0.001" step="0.001" value="0.000" required>
                </td>

                <!-- 6. Asking Price per ct (INR & $) (EDITABLE - Default 0.00) -->
                <td>
                    <div class="input-group input-group-sm">
                        <select name="items[${idx}][asking_currency]" class="form-select form-select-sm asking-currency-select fw-semibold" style="max-width: 78px; padding-left: 6px; padding-right: 18px;">
                            <option value="INR">₹ INR</option>
                            <option value="USD">$ USD</option>
                        </select>
                        <input type="number" name="items[${idx}][asking_rate]" class="form-control form-control-sm font-mono text-end fw-bold asking-rate-input" min="0" step="0.01" value="0.00" placeholder="ભાવ / Ct">
                    </div>
                </td>

                <!-- 7. Total (Calculated) -->
                <td class="text-end font-mono fw-bold text-success row-value-cell" style="font-size: 0.9rem;">
                    ₹ 0.00
                </td>

                <!-- 8. Return -->
                <td class="text-center">
                    <span class="badge bg-warning-subtle text-warning border font-mono small">પેન્ડિંગ (Issue)</span>
                </td>

                <!-- 9. Action -->
                <td class="text-center">
                    <button type="button" class="btn btn-outline-danger btn-sm p-1 remove-row-btn" title="હટાવો">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="3 6 5 6 21 6"></polyline>
                            <path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                            <line x1="10" y1="11" x2="10" y2="17"></line>
                            <line x1="14" y1="11" x2="14" y2="17"></line>
                        </svg>
                    </button>
                </td>
            `;
        }
        tbody.appendChild(tr);

        const selectEl = tr.querySelector('.polish-stock-select');
        const colorTagIn = tr.querySelector('.color-tag-input');
        const colorDescIn = tr.querySelector('.color-desc-input');
        const clarityIn = tr.querySelector('.clarity-input');
        const shapeIn = tr.querySelector('.shape-input');
        const wtIn = tr.querySelector('.issue-wt-input');
        const lengthIn = tr.querySelector('.length-input');
        const widthIn = tr.querySelector('.width-input');
        const depthIn = tr.querySelector('.depth-input');
        const polishIn = tr.querySelector('.polish-input');
        const symmetryIn = tr.querySelector('.symmetry-input');
        const ratioIn = tr.querySelector('.ratio-input');
        const depthPctIn = tr.querySelector('.depth-pct-input');
        const pcsHiddenIn = tr.querySelector('.issue-pcs-input');
        const currSelect = tr.querySelector('.asking-currency-select');
        const rateIn = tr.querySelector('.asking-rate-input');

        function onStockPicked(val) {
            const sid = parseInt(val || '0', 10);
            const stk = stocks.find(p => p.id === sid);

            if (stk) {
                if (pcsHiddenIn) pcsHiddenIn.value = stk.available_pcs;
                if (wtIn) wtIn.value = stk.available_weight.toFixed(3);

                if (colorTagIn) colorTagIn.value = stk.color_tag || '';
                if (colorDescIn) colorDescIn.value = stk.color_description || (stk.color ? (stk.color + ' ' + (stk.color_tag || '')).trim() : (stk.color_tag || ''));
                if (clarityIn) clarityIn.value = stk.clarity || '';
                if (shapeIn) {
                    shapeIn.value = stk.shape || (isRoughMode ? 'ROUGH' : 'ROUND');
                }

                if (lengthIn) lengthIn.value = stk.length_mm || '';
                if (widthIn) widthIn.value = stk.width_mm || '';
                if (depthIn) depthIn.value = stk.depth_mm || '';
                if (polishIn) polishIn.value = stk.polish || '';
                if (symmetryIn) symmetryIn.value = stk.symmetry || '';
                if (ratioIn) ratioIn.value = stk.ratio || '';
                if (depthPctIn) depthPctIn.value = stk.depth_pct_display || (stk.depth_percentage ? stk.depth_percentage + '%' : '');

                if (currSelect) {
                    if (stk.dollar_per_carat > 0 || stk.default_currency === 'USD') {
                        currSelect.value = 'USD';
                    } else {
                        currSelect.value = 'INR';
                    }
                }
                if (rateIn) {
                    // Asking Price defaults to 0.00 across all Jangad
                    rateIn.value = '0.00';
                }
            } else {
                if (pcsHiddenIn) pcsHiddenIn.value = 0;
                if (wtIn) wtIn.value = '0.000';
                if (colorTagIn) colorTagIn.value = '';
                if (colorDescIn) colorDescIn.value = '';
                if (clarityIn) clarityIn.value = '';
                if (shapeIn) shapeIn.value = '';
                if (lengthIn) lengthIn.value = '';
                if (widthIn) widthIn.value = '';
                if (depthIn) depthIn.value = '';
                if (polishIn) polishIn.value = '';
                if (symmetryIn) symmetryIn.value = '';
                if (ratioIn) ratioIn.value = '';
                if (depthPctIn) depthPctIn.value = '';
                if (currSelect) currSelect.value = isGiaMode ? 'USD' : 'INR';
                if (rateIn) rateIn.value = '0.00';
            }
            recalcTotals();
        }

        if (typeof TomSelect !== 'undefined') {
            const ts = new TomSelect(selectEl, {
                dropdownParent: 'body',
                create: false,
                maxOptions: 500,
                placeholder: isRoughMode ? 'રફ પેકેટ પસંદ કરો...' : 'પેકેટ પસંદ કરો...',
                searchField: ['text', 'search'],
                render: {
                    item: function(data, escape) {
                        return '<div><strong class="font-mono text-dark">' + escape(data.text) + '</strong></div>';
                    },
                    option: function(data, escape) {
                        const extra = data.search ? data.search.replace(data.text, '').trim() : '';
                        return '<div class="py-1 px-1 d-flex justify-content-between align-items-center">' +
                               '<div><strong class="font-mono text-dark">' + escape(data.text) + '</strong></div>' +
                               (extra ? '<span class="text-muted font-mono small ms-2">' + escape(extra) + '</span>' : '') +
                               '</div>';
                    }
                }
            });
            ts.on('change', onStockPicked);
            tr._tomselect = ts;
        } else {
            selectEl.addEventListener('change', () => onStockPicked(selectEl.value));
        }

        // Event listeners for recalculating
        [wtIn, rateIn, currSelect].forEach(inp => {
            if (inp) {
                inp.addEventListener('input', recalcTotals);
                inp.addEventListener('change', recalcTotals);
            }
        });

        // Remove row handler
        tr.querySelector('.remove-row-btn').addEventListener('click', () => {
            if (tbody.querySelectorAll('.polish-jangad-row').length <= 1) {
                alert('ઓછામાં ઓછી એક લાઇન જરૂરી છે.');
                return;
            }
            if (tr._tomselect) {
                tr._tomselect.destroy();
            }
            tr.remove();
            renumberRows();
            recalcTotals();
        });

        renumberRows();

        if (defaultStockId > 0) {
            onStockPicked(defaultStockId);
        } else {
            recalcTotals();
        }
    }

    function recalcTotals() {
        let count = 0;
        let totWt = 0;
        let totValInr = 0;
        let totValUsd = 0;

        tbody.querySelectorAll('.polish-jangad-row').forEach(tr => {
            const selVal = tr.querySelector('.polish-stock-select')?.value;
            const wt = parseFloat(tr.querySelector('.issue-wt-input')?.value || '0') || 0;
            const rate = parseFloat(tr.querySelector('.asking-rate-input')?.value || '0') || 0;
            const curr = tr.querySelector('.asking-currency-select')?.value || (isGiaMode ? 'USD' : 'INR');

            const lineVal = wt * rate;
            const valueCell = tr.querySelector('.row-value-cell');

            if (valueCell) {
                if (curr === 'USD') {
                    valueCell.textContent = '$ ' + lineVal.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                    if (selVal) totValUsd += lineVal;
                } else {
                    valueCell.textContent = '₹ ' + lineVal.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                    if (selVal) totValInr += lineVal;
                }
            }

            if (selVal) {
                count++;
                totWt += wt;
            }
        });

        document.getElementById('sum_item_count').textContent = count;
        document.getElementById('sum_total_wt').textContent = totWt.toFixed(3) + ' Ct';

        let primarySummary = '';
        let extraSummary = '';
        if (isGiaMode) {
            primarySummary = '$ ' + totValUsd.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            if (totValInr > 0) {
                primarySummary += ' & ₹ ' + totValInr.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                extraSummary = `INR: ₹ ${totValInr.toFixed(2)}`;
            }
        } else {
            primarySummary = '₹ ' + totValInr.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            if (totValUsd > 0) {
                primarySummary += ' & $ ' + totValUsd.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                extraSummary = `USD: $ ${totValUsd.toFixed(2)}`;
            }
        }

        const sumTotValEl = document.getElementById('sum_total_val');
        if (sumTotValEl) {
            sumTotValEl.textContent = primarySummary;
        }
        const extraCell = document.getElementById('sum_extra_curr');
        if (extraCell) {
            extraCell.textContent = extraSummary;
        }
    }

    addBtn.addEventListener('click', () => addRow(0));
    if (addAnotherBtn) {
        addAnotherBtn.addEventListener('click', () => addRow(0));
    }

    // Add first row
    addRow(preselectedStockId);
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
