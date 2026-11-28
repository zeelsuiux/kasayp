<?php
/**
 * Outsource Vendor Bills & Payments (Galaxy, LS, Factory, Boiling)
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
$selectedPartyId = max(0, (int)($_GET['party_id'] ?? 0));
$boilServiceRole = 'stage_boil';
foreach (get_active_processing_stages() as $stage) {
    if (strtolower(trim((string)($stage['stage_code'] ?? ''))) === 'boil') {
        $boilServiceRole = get_processing_stage_party_role($stage) ?? 'stage_boil';
        break;
    }
}
$serviceRoleMap = [
    'galaxy' => 'outsource_galaxy',
    'ls' => 'outsource_ls',
    'factory' => 'outsource_factory',
    'boil' => $boilServiceRole,
];

$vendors = $pdo->query("
    SELECT id, party_name, party_type, roles, city, boil_price_per_carat
    FROM parties
    WHERE (status != 'blocked' OR status IS NULL)
      AND (
        party_type IN ('outsource_galaxy', 'outsource_ls', 'outsource_factory', 'lab_gia')
        OR roles LIKE '%outsource_galaxy%'
        OR roles LIKE '%outsource_ls%'
        OR roles LIKE '%outsource_factory%'
        OR roles LIKE '%lab_gia%'
        OR roles LIKE '%stage_%'
      )
    ORDER BY party_name ASC
")->fetchAll();
foreach ($vendors as &$vendor) {
    $vendorRoles = get_party_processing_roles($vendor);
    $vendorServices = [];
    foreach ($serviceRoleMap as $serviceType => $requiredRole) {
        if (in_array($requiredRole, $vendorRoles, true)) {
            $vendorServices[] = $serviceType;
        }
    }
    $vendor['bill_services'] = $vendorServices;
}
unset($vendor);
$selectedVendor = null;
foreach ($vendors as $vendor) {
    if ((int)$vendor['id'] === $selectedPartyId) {
        $selectedVendor = $vendor;
        break;
    }
}
if ($selectedPartyId > 0 && $selectedVendor === null) {
    $selectedVendorStmt = $pdo->prepare("
        SELECT id, party_name, party_type, roles, city, boil_price_per_carat
        FROM parties
        WHERE id = ?
        LIMIT 1
    ");
    $selectedVendorStmt->execute([$selectedPartyId]);
    $selectedVendor = $selectedVendorStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($selectedVendor !== null) {
        $selectedVendor['bill_services'] = [];
        $selectedVendorRoles = get_party_processing_roles($selectedVendor);
        foreach ($serviceRoleMap as $serviceType => $requiredRole) {
            if (in_array($requiredRole, $selectedVendorRoles, true)) {
                $selectedVendor['bill_services'][] = $serviceType;
            }
        }
    }
}
$selectedServiceType = trim((string)($_GET['service_type'] ?? ''));
if ($selectedVendor !== null) {
    if (!in_array($selectedServiceType, $selectedVendor['bill_services'], true)) {
        $selectedServiceType = $selectedVendor['bill_services'][0] ?? 'factory';
    }
} elseif (!in_array($selectedServiceType, ['galaxy', 'ls', 'factory', 'boil'], true)) {
    $selectedServiceType = 'factory';
}
$returnUrl = BASE_URL . '/modules/staff_outsource/outsource_bills.php'
    . ($selectedPartyId > 0 ? '?party_id=' . $selectedPartyId : '');
$bankAccounts = $pdo->query("SELECT id, account_name, current_balance, currency FROM bank_accounts WHERE status = 'active'")->fetchAll();

// Handle new bill creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_bill') {
    validate_csrf();

    $partyId = (int)($_POST['party_id'] ?? 0);
    $selectedPartyId = $partyId;
    $returnUrl = BASE_URL . '/modules/staff_outsource/outsource_bills.php'
        . ($selectedPartyId > 0 ? '?party_id=' . $selectedPartyId : '');
    $serviceType = trim((string)($_POST['service_type'] ?? 'factory'));
    if (!array_key_exists($serviceType, $serviceRoleMap)) {
        $serviceType = '';
    }
    $billNo = trim($_POST['bill_no'] ?? '');
    $billDate = $_POST['bill_date'] ?? date('Y-m-d');
    $pcs = (int)($_POST['total_pcs'] ?? 0);
    $weight = (float)($_POST['total_weight'] ?? 0.000);
    $rate = (float)($_POST['rate_per_unit'] ?? 0.00);
    $totalAmt = (float)($_POST['total_amount'] ?? 0.00);
    $isPaid = isset($_POST['mark_paid']);
    $bankAccId = !empty($_POST['bank_account_id']) ? (int)$_POST['bank_account_id'] : null;
    $notes = trim($_POST['notes'] ?? '');
    $galaxyRanges = [];

    if ($partyId > 0 && $serviceType !== '') {
        $partyStmt = $pdo->prepare("SELECT id, party_type, roles, boil_price_per_carat FROM parties WHERE id = ? AND (status != 'blocked' OR status IS NULL) LIMIT 1");
        $partyStmt->execute([$partyId]);
        $billParty = $partyStmt->fetch(PDO::FETCH_ASSOC);
        if (!$billParty || !in_array($serviceRoleMap[$serviceType], get_party_processing_roles($billParty), true)) {
            set_flash('error', 'પસંદ કરેલ Outsource Unit આ Service માટે ઉપલબ્ધ નથી.');
            header('Location: ' . $returnUrl);
            exit;
        }
        if ($serviceType === 'boil') {
            $pcs = max(0, $pcs);
            $weight = max(0.0, $weight);
            $rate = max(0.0, (float)$billParty['boil_price_per_carat']);
            $totalAmt = round($weight * $rate, 2);
        }
    }

    if ($serviceType === 'galaxy') {
        $rangeDetailId = $_POST['range_detail_id'] ?? [];
        $rangePcs = $_POST['range_pcs'] ?? [];
        $rangeWeight = $_POST['range_weight'] ?? [];

        $pcs = 0;
        $weight = 0.000;
        $totalAmt = 0.00;
        $weightedRateBasis = 0.0;
        $weightedRateAmount = 0.0;

        $masterStmt = $pdo->prepare("
            SELECT id FROM galaxy_price_lists
            WHERE party_id = ? AND service_type = 'galaxy' AND status = 'active'
            LIMIT 1
        ");
        $masterStmt->execute([$partyId]);
        $priceListId = (int)$masterStmt->fetchColumn();
        if ($priceListId <= 0) {
            set_flash('error', 'No Galaxy Price List Found For This Outsource Unit.');
            header('Location: ' . $returnUrl);
            exit;
        }

        $detailStmt = $pdo->prepare("
            SELECT id, size_min, size_max, price, calculation_type
            FROM galaxy_price_list_details
            WHERE price_list_id = ? AND id = ?
            LIMIT 1
        ");
        $seenRangeIds = [];

        foreach (array_keys(is_array($rangeDetailId) ? $rangeDetailId : []) as $index) {
            $detailId = (int)($rangeDetailId[$index] ?? 0);
            $rowPcs = max(0, (int)($rangePcs[$index] ?? 0));
            $rowWeight = max(0.0, (float)($rangeWeight[$index] ?? 0));
            if ($detailId <= 0) continue;
            if (isset($seenRangeIds[$detailId])) {
                set_flash('error', 'એક જ Size Range બિલમાં એકથી વધુ વાર ઉમેરી શકાતી નથી.');
                header('Location: ' . $returnUrl);
                exit;
            }
            $seenRangeIds[$detailId] = true;

            $detailStmt->execute([$priceListId, $detailId]);
            $detail = $detailStmt->fetch(PDO::FETCH_ASSOC);
            if (!$detail) {
                set_flash('error', 'No Matching Galaxy Price Found For This Size Range.');
                header('Location: ' . $returnUrl);
                exit;
            }

            $sizeMin = (float)$detail['size_min'];
            $sizeMax = (float)$detail['size_max'];
            $mode = $detail['calculation_type'] === 'weight' ? 'weight' : 'pcs';
            $rowRate = (float)$detail['price'];
            $basis = $mode === 'pcs' ? (float)$rowPcs : $rowWeight;
            $rowAmount = round($basis * $rowRate, 2);

            if ($rowPcs <= 0 && $rowWeight <= 0) {
                continue;
            }

            $galaxyRanges[] = [
                'size_min' => $sizeMin,
                'size_max' => $sizeMax,
                'pcs' => $rowPcs,
                'weight' => round($rowWeight, 3),
                'mode' => $mode,
                'rate' => round($rowRate, 2),
                'amount' => $rowAmount,
            ];
            $pcs += $rowPcs;
            $weight += $rowWeight;
            $totalAmt += $rowAmount;
            $weightedRateBasis += $basis;
            $weightedRateAmount += $rowAmount;
        }

        $weight = round($weight, 3);
        $totalAmt = round($totalAmt, 2);
        $rate = $weightedRateBasis > 0 ? round($weightedRateAmount / $weightedRateBasis, 2) : 0.00;

        if (empty($galaxyRanges)) {
            set_flash('error', 'Galaxy બિલમાં ઓછામાં ઓછી એક Size Range row નાખો.');
            header('Location: ' . $returnUrl);
            exit;
        }
    }

    if ($partyId <= 0 || empty($billNo) || $totalAmt <= 0) {
        set_flash('error', 'કૃપા કરીને વેન્ડર, બિલ નંબર અને રકમ યોગ્ય રીતે દાખલ કરો.');
    } elseif (is_party_blocked($partyId)) {
        set_flash('error', '🛑 આ આઉટસોર્સ વેન્ડર બ્લોક (Blocked) કરેલ છે! તેના નામ પર નવું બિલ બની શકશે નહીં.');
    } else {
        try {
            $pdo->beginTransaction();

            $status = $isPaid ? 'paid' : 'pending';
            $paidAmt = $isPaid ? $totalAmt : 0.00;
            $payDate = $isPaid ? date('Y-m-d') : null;

            $stmt = $pdo->prepare("INSERT INTO outsource_bills (party_id, service_type, bill_no, bill_date, total_pcs, total_weight, rate_per_unit, total_amount, paid_amount, payment_status, bank_account_id, payment_date, notes, created_by)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$partyId, $serviceType, $billNo, $billDate, $pcs, $weight, $rate, $totalAmt, $paidAmt, $status, $bankAccId, $payDate, $notes, $user['id']]);
            $billId = (int)$pdo->lastInsertId();

            if ($serviceType === 'galaxy' && !empty($galaxyRanges)) {
                $rangeStmt = $pdo->prepare("INSERT INTO outsource_bill_ranges
                    (bill_id, size_min, size_max, pcs, weight, calculation_mode, rate, amount, sort_order)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($galaxyRanges as $sortOrder => $range) {
                    $rangeStmt->execute([
                        $billId,
                        $range['size_min'],
                        $range['size_max'],
                        $range['pcs'],
                        $range['weight'],
                        $range['mode'],
                        $range['rate'],
                        $range['amount'],
                        $sortOrder,
                    ]);
                }
            }

            if ($isPaid && $bankAccId && $totalAmt > 0) {
                $chk = check_bank_account_balance($bankAccId, $totalAmt);
                if (!$chk['sufficient']) {
                    throw new Exception($chk['message']);
                }
                $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance - ? WHERE id = ?")->execute([$totalAmt, $bankAccId]);
                $pdo->prepare("INSERT INTO account_transactions
                               (bank_account_id, type, amount, related_type, related_id, category, party_id, reference_no, transaction_date, notes, created_by)
                               VALUES (?, 'debit', ?, 'outsource', ?, 'Outsource', ?, ?, ?, 'Outsource vendor payment', ?)")
                    ->execute([$bankAccId, $totalAmt, $billId, $partyId, $billNo, $payDate, $user['id']]);
            }

            $pdo->commit();
            log_activity('Outsource Bill Added', 'Outsource', $billId, "Added bill $billNo for $totalAmt ($serviceType)");
            set_flash('success', "વેન્ડર બિલ $billNo સફળતાપૂર્વક નોંધાઈ ગયું છે.");
            header('Location: ' . $returnUrl);
            exit;
        } catch (\Throwable $ex) {
            $pdo->rollBack();
            set_flash('error', 'બિલ સેવ કરવામાં ક્ષતિ: ' . $ex->getMessage());
        }
    }
}

$billSql = "SELECT ob.*, p.party_name, p.city, ba.account_name
            FROM outsource_bills ob
            JOIN parties p ON ob.party_id = p.id
            LEFT JOIN bank_accounts ba ON ob.bank_account_id = ba.id";
if ($selectedPartyId > 0) {
    $billSql .= " WHERE ob.party_id = ?";
}
$billSql .= " ORDER BY ob.bill_date DESC, ob.id DESC";
$billStmt = $pdo->prepare($billSql);
$billStmt->execute($selectedPartyId > 0 ? [$selectedPartyId] : []);
$bills = $billStmt->fetchAll(PDO::FETCH_ASSOC);

$billRanges = [];
if ($bills !== []) {
    try {
        $billIds = array_map(static fn(array $bill): int => (int)$bill['id'], $bills);
        $billPlaceholders = implode(',', array_fill(0, count($billIds), '?'));
        $rangeStmt = $pdo->prepare("
            SELECT *
            FROM outsource_bill_ranges
            WHERE bill_id IN ($billPlaceholders)
            ORDER BY bill_id ASC, sort_order ASC, id ASC
        ");
        $rangeStmt->execute($billIds);
        foreach ($rangeStmt->fetchAll(PDO::FETCH_ASSOC) as $rangeRow) {
            $billRanges[(int)$rangeRow['bill_id']][] = $rangeRow;
        }
    } catch (PDOException $rangeError) {
        error_log('Outsource bill ranges table is not available yet: ' . $rangeError->getMessage());
    }
}

$packetTransactions = [];
$activeAssignments = [];
$financeTransactions = [];
$activeAssignmentTotal = 0.0;
$activeAssignmentUnpriced = 0;
$rateSnapshotsByPacketStage = [];
$serviceByStage = [];
$stageNameByCode = [];
if ($selectedPartyId > 0 && $selectedVendor !== null) {
    foreach (get_active_processing_stages() as $stage) {
        $stageCode = strtolower(trim((string)($stage['stage_code'] ?? '')));
        if ($stageCode === '') {
            continue;
        }
        $serviceByStage[$stageCode] = get_outsource_service_type_for_stage($stage);
        $stageNameByCode[$stageCode] = (string)($stage['stage_name'] ?? ucfirst($stageCode));
    }
    $serviceByStage += [
        'galaxy' => 'galaxy',
        'ls' => 'ls',
        'laser' => 'ls',
        'laser_sawing' => 'ls',
        'sawing' => 'ls',
        'factory' => 'factory',
        'blocking' => 'factory',
        'faceting' => 'factory',
        'polishing' => 'factory',
        'boil' => 'boil',
        'final_checking' => 'qc_galaxy',
        'qc' => 'qc_galaxy',
    ];

    $historyStmt = $pdo->prepare("
        SELECT ph.id, ph.packet_id, ph.stage, ph.action, ph.input_weight, ph.output_weight,
               ph.outsource_rate_snapshot,
               ph.cost, ph.details, ph.process_date, ph.created_at,
               p.packet_no, p.diamond_no, p.pcs, p.assigned_factory_type, k.kapan_code
        FROM packet_process_history ph
        LEFT JOIN packets p ON p.id = ph.packet_id
        LEFT JOIN kapans k ON k.id = p.kapan_id
        WHERE ph.party_id = ?
        ORDER BY COALESCE(ph.process_date, DATE(ph.created_at)) DESC, ph.id DESC
    ");
    $historyStmt->execute([$selectedPartyId]);
    foreach ($historyStmt->fetchAll(PDO::FETCH_ASSOC) as $event) {
        $stageCode = strtolower(trim((string)$event['stage']));
        $weight = (float)$event['input_weight'];
        if ($weight <= 0) {
            $weight = (float)$event['output_weight'];
        }
        $snapshot = null;
        $snapshotIsInvalid = false;
        if (!empty($event['outsource_rate_snapshot'])) {
            try {
                $snapshot = json_decode((string)$event['outsource_rate_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $snapshotError) {
                error_log('Invalid outsource rate snapshot for packet history ' . (int)$event['id'] . ': ' . $snapshotError->getMessage());
                $snapshotIsInvalid = true;
            }
        }
        $event['stage_label'] = $stageNameByCode[$stageCode] ?? ucfirst(str_replace('_', ' ', $stageCode));
        $event['calculation_weight'] = $weight;
        $snapshotIsValid = is_array($snapshot)
            && (int)($snapshot['version'] ?? 0) === 1
            && is_numeric($snapshot['weight'] ?? null)
            && is_numeric($snapshot['pcs'] ?? null)
            && is_string($snapshot['service_type'] ?? null)
            && (in_array($snapshot['calculation_type'] ?? null, ['pcs', 'weight'], true)
                || ($snapshot['calculation_type'] ?? null) === null)
            && (($snapshot['rate'] ?? null) === null || is_numeric($snapshot['rate']))
            && (($snapshot['amount'] ?? null) === null || is_numeric($snapshot['amount']));
        if (!$snapshotIsValid && !$snapshotIsInvalid && !empty($event['outsource_rate_snapshot'])) {
            error_log('Malformed outsource rate snapshot for packet history ' . (int)$event['id']);
        }
        $packetId = (int)($event['packet_id'] ?? 0);
        if ($packetId > 0 && !array_key_exists($stageCode, $rateSnapshotsByPacketStage[$packetId] ?? [])) {
            $rateSnapshotsByPacketStage[$packetId][$stageCode] = $snapshotIsValid ? $snapshot : null;
        }
        if ($snapshotIsValid) {
            $event['calculation_weight'] = (float)($snapshot['weight'] ?? $weight);
            $event['calculation_pcs'] = (int)$snapshot['pcs'];
            $event['calculated_rate'] = is_numeric($snapshot['rate'] ?? null) ? (float)$snapshot['rate'] : null;
            $event['calculated_basis'] = ($snapshot['calculation_type'] ?? '') === 'pcs' ? 'Pcs' : (($snapshot['calculation_type'] ?? '') === 'weight' ? 'Ct' : '');
            $event['calculated_amount'] = is_numeric($snapshot['amount'] ?? null) ? (float)$snapshot['amount'] : null;
            $event['snapshot_range_min'] = $snapshot['range_min'] ?? null;
            $event['snapshot_range_max'] = $snapshot['range_max'] ?? null;
            $event['calculation_note'] = (string)($snapshot['note'] ?? '');
        } else {
            $event['calculated_rate'] = null;
            $event['calculation_pcs'] = (int)($event['pcs'] ?? 0);
            $event['calculated_basis'] = '';
            $event['calculated_amount'] = null;
            $event['snapshot_range_min'] = null;
            $event['snapshot_range_max'] = null;
            $event['calculation_note'] = $snapshotIsInvalid || !empty($event['outsource_rate_snapshot'])
                ? 'Rate snapshot data અમાન્ય છે'
                : 'જૂના transactionમાં તે સમયનો rate snapshot ઉપલબ્ધ નથી';
        }
        if (in_array($stageCode, ['repairing', 'repairing_polished', 'repair'], true)) {
            $event['calculated_rate'] = 0.0;
            $event['calculated_amount'] = 0.0;
            $event['calculated_basis'] = 'Pcs';
            $event['calculation_note'] = 'રિપેરિંગ (કોઈ વધારાનો ચાર્જ નહીં)';
        }
        $packetTransactions[] = $event;
    }

    $assignmentStmt = $pdo->prepare("
        SELECT p.id, p.packet_no, p.diamond_no, p.current_stage, p.pcs,
               COALESCE(p.current_weight, p.weight) AS current_weight,
               p.assigned_factory_type, k.kapan_code
        FROM packets p
        LEFT JOIN kapans k ON k.id = p.kapan_id
        WHERE p.assigned_party_id = ?
          AND (p.status = 'in_process' OR p.diamond_status IN ('available', 'assigned_to_jangad', 'in_process', 'partially_returned'))
          AND p.current_stage != 'polish_stock'
          AND p.status NOT IN ('completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted')
          AND COALESCE(p.is_reassorted, 0) = 0
        ORDER BY p.current_stage ASC, p.id DESC
    ");
    $assignmentStmt->execute([$selectedPartyId]);
    foreach ($assignmentStmt->fetchAll(PDO::FETCH_ASSOC) as $assignment) {
        $stageCode = strtolower(trim((string)$assignment['current_stage']));
        $assignmentPacketId = (int)$assignment['id'];
        $assignmentSnapshot = $rateSnapshotsByPacketStage[$assignmentPacketId][$stageCode] ?? null;
        $assignment['stage_label'] = $stageNameByCode[$stageCode] ?? ucfirst(str_replace('_', ' ', $stageCode));
        $assignment['calculation_pcs'] = is_array($assignmentSnapshot)
            ? (int)($assignmentSnapshot['pcs'] ?? $assignment['pcs'])
            : (int)$assignment['pcs'];
        $assignment['calculation_weight'] = is_array($assignmentSnapshot)
            ? (float)($assignmentSnapshot['weight'] ?? $assignment['current_weight'])
            : (float)$assignment['current_weight'];
        $assignment['snapshot_range_min'] = is_array($assignmentSnapshot) ? ($assignmentSnapshot['range_min'] ?? null) : null;
        $assignment['snapshot_range_max'] = is_array($assignmentSnapshot) ? ($assignmentSnapshot['range_max'] ?? null) : null;
        $assignment['rate'] = is_array($assignmentSnapshot) && is_numeric($assignmentSnapshot['rate'] ?? null)
            ? (float)$assignmentSnapshot['rate']
            : null;
        $assignment['rate_basis'] = is_array($assignmentSnapshot)
            ? (($assignmentSnapshot['calculation_type'] ?? '') === 'pcs' ? 'Pcs' : (($assignmentSnapshot['calculation_type'] ?? '') === 'weight' ? 'Ct' : ''))
            : '';
        $assignment['amount'] = is_array($assignmentSnapshot) && is_numeric($assignmentSnapshot['amount'] ?? null)
            ? (float)$assignmentSnapshot['amount']
            : null;
        $assignment['price_note'] = is_array($assignmentSnapshot)
            ? (string)($assignmentSnapshot['note'] ?? '')
            : 'જૂના assignmentમાં rate snapshot save નહોતું';
        if (in_array($stageCode, ['repairing', 'repairing_polished', 'repair'], true)) {
            $assignment['rate'] = 0.0;
            $assignment['amount'] = 0.0;
            $assignment['rate_basis'] = 'Pcs';
            $assignment['price_note'] = 'રિપેરિંગ (કોઈ વધારાનો ચાર્જ નહીં)';
        }
        if ($assignment['amount'] !== null) {
            $activeAssignmentTotal += $assignment['amount'];
        } else {
            $activeAssignmentUnpriced++;
        }
        $activeAssignments[] = $assignment;
    }

    $financeStmt = $pdo->prepare("
        SELECT t.*, ba.account_name
        FROM account_transactions t
        LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id
        WHERE t.party_id = ?
           OR (t.related_type = 'outsource'
               AND t.related_id IN (SELECT ob.id FROM outsource_bills ob WHERE ob.party_id = ?))
        ORDER BY t.transaction_date DESC, t.id DESC
    ");
    $financeStmt->execute([$selectedPartyId, $selectedPartyId]);
    $financeTransactions = $financeStmt->fetchAll(PDO::FETCH_ASSOC);
}

$totBillAmt = 0.00;
$totPaidAmt = 0.00;
foreach ($bills as $b) {
    $totBillAmt += (float)$b['total_amount'];
    $totPaidAmt += (float)$b['paid_amount'];
}
$totDueAmt = max(0.0, $totBillAmt - $totPaidAmt);

$pageTitle = 'Outsource બિલો અને ચુકવણી (Vendor Bills)';
require_once __DIR__ . '/../../includes/header.php';

$billCount = count($bills);
?>

<!-- Standardized Enterprise Page Header -->
<?= render_page_header(
    $selectedVendor !== null
        ? 'Outsource વ્યવહાર: ' . e($selectedVendor['party_name'])
        : 'Outsource અને કારખાના લેબર બિલો (Vendor & Labour Bills)',
    $selectedVendor !== null
        ? 'વેન્ડરના packet transactions, rate મુજબની ગણતરી, બિલ અને ચુકવણી'
        : 'Galaxy, LS અને કારખાનાના કામના બિલો, સુરત 0.30ct લેબર નિયમ, ખર્ચ હિસાબ અને પેમેન્ટ ટ્રેકિંગ',
    'receipt',
    '
    <button class="btn btn-primary px-3 shadow-sm" data-bs-toggle="modal" data-bs-target="#newBillModal">
        ' . svg_icon('plus', 'me-1') . 'નવું વેન્ડર બિલ ઉમેરો (Add Bill)
    </button>
    ' . ($selectedPartyId > 0 ? '<a href="' . BASE_URL . '/modules/staff_outsource/outsource_bills.php" class="btn btn-outline-primary px-3">' . svg_icon('list', 'me-1') . 'બધા વેન્ડર બિલો</a>' : '') . '
    <a href="' . BASE_URL . '/modules/staff_outsource/index.php" class="btn btn-outline-secondary px-3">
        ' . svg_icon('users', 'me-1') . 'સ્ટાફ ડિરેક્ટરી
    </a>
    ',
    'emerald'
) ?>

<!-- Donezo Metric Stat Cards -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-sm-6 <?= $selectedVendor !== null ? 'col-xl-3' : 'col-md-4' ?>">
        <?= render_stat_card('કુલ વેન્ડર બિલિંગ (Total Billed)', format_inr($totBillAmt), count($bills) . ' કુલ બિલો', 'લેબર અને આઉટસોર્સ', 'hero', null, '', 'receipt') ?>
    </div>
    <div class="col-12 col-sm-6 <?= $selectedVendor !== null ? 'col-xl-3' : 'col-md-4' ?>">
        <?= render_stat_card('ચૂકવેલ રકમ (Total Paid)', format_inr($totPaidAmt), 'ચૂકવણી પૂર્ણ', 'ક્લીયર હિસાબ', 'white', null, 'pill-mint', 'circle-check') ?>
    </div>
    <div class="col-12 col-sm-6 <?= $selectedVendor !== null ? 'col-xl-3' : 'col-md-4' ?>">
        <?= render_stat_card('બાકી ચુકવણી (Pending Dues)', format_inr($totDueAmt), 'બાકી રકમ', 'વેન્ડર ચૂકવણી બાકી', 'white', null, 'pill-coral', 'hourglass-half') ?>
    </div>
    <?php if ($selectedVendor !== null): ?>
    <div class="col-12 col-sm-6 col-xl-3">
        <?= render_stat_card('સોંપાયેલું સક્રિય કામ', format_inr($activeAssignmentTotal), count($activeAssignments) . ' પેકેટ • ' . $activeAssignmentUnpriced . ' rate વગર', 'સોંપતી વખતે સાચવેલા rate મુજબ', 'white', null, 'pill-mint', 'boxes-stacked') ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($selectedVendor !== null): ?>
<div class="card-erp mb-3">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0 text-dark"><?= svg_icon('clock-rotate-left', 'text-primary me-2') ?>Packet processing transactions અને rate ગણતરી</h6>
        <span class="small text-muted">દરેક transactionનો saved range/rate સ્થિર રહે છે; જૂના snapshot વગરના રેકોર્ડ ફરી ગણાતા નથી.</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>તારીખ</th>
                        <th>પેકેટ / કાપન</th>
                        <th>સ્ટેજ / વ્યવહાર</th>
                        <th class="text-end">નંગ</th>
                        <th class="text-end">વજન (Ct)</th>
                        <th>Rate formula</th>
                        <th class="text-end">History cost</th>
                        <th class="text-end">Rate મુજબ રકમ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($packetTransactions === []): ?>
                        <tr><td colspan="8" class="text-center py-4 text-muted">આ વેન્ડર માટે packet processing transaction નોંધાયેલ નથી.</td></tr>
                    <?php else: ?>
                        <?php foreach ($packetTransactions as $event): ?>
                            <tr>
                                <td><?= format_date($event['process_date'] ?: $event['created_at']) ?></td>
                                <td>
                                    <strong class="font-monospace"><?= e($event['packet_no'] ?? ('#' . $event['packet_id'])) ?></strong>
                                    <div class="small text-muted"><?= e($event['kapan_code'] ?? '-') ?><?= !empty($event['diamond_no']) ? ' • ' . e($event['diamond_no']) : '' ?></div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= e($event['stage_label']) ?></span>
                                    <div class="small text-muted"><?= e($event['action']) ?></div>
                                    <?php if (!empty($event['details'])): ?>
                                        <div class="small text-muted"><?= e($event['details']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-monospace"><?= (int)$event['calculation_pcs'] ?></td>
                                <td class="text-end font-monospace"><?= format_carat((float)$event['calculation_weight']) ?></td>
                                <td class="small">
                                    <?php if ($event['calculated_rate'] !== null): ?>
                                        <?php $quantity = $event['calculated_basis'] === 'Pcs'
                                            ? (string)(int)$event['calculation_pcs'] . ' pcs'
                                            : format_carat((float)$event['calculation_weight']) . ' Ct'; ?>
                                        <?php if ($event['snapshot_range_min'] !== null && $event['snapshot_range_max'] !== null): ?>
                                            <div class="text-muted">
                                                <?= number_format((float)$event['snapshot_range_min'], 3) ?>–<?= number_format((float)$event['snapshot_range_max'], 3) ?> Ct range
                                            </div>
                                        <?php endif; ?>
                                        <div><?= format_inr((float)$event['calculated_rate']) ?> / <?= e($event['calculated_basis']) ?></div>
                                        <div class="text-muted"><?= $quantity ?> × <?= format_inr((float)$event['calculated_rate']) ?></div>
                                    <?php else: ?>
                                        <span class="text-muted"><?= e($event['calculation_note']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-monospace"><?= format_inr((float)$event['cost']) ?></td>
                                <td class="text-end font-monospace fw-bold">
                                    <?= $event['calculated_amount'] !== null ? format_inr((float)$event['calculated_amount']) : '<span class="text-muted">—</span>' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card-erp mb-3">
    <div class="card-header bg-white py-3">
        <h6 class="fw-bold mb-0 text-dark"><?= svg_icon('boxes-stacked', 'text-info me-2') ?>હાલમાં વેન્ડર પાસે રહેલું કામ</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>પેકેટ / કાપન</th>
                        <th>સ્ટેજ</th>
                        <th class="text-end">નંગ</th>
                        <th class="text-end">વજન (Ct)</th>
                        <th>દર / ફોર્મ્યુલા</th>
                        <th class="text-end">અંદાજીત રકમ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($activeAssignments === []): ?>
                        <tr><td colspan="6" class="text-center py-4 text-muted">હાલમાં આ વેન્ડરને કોઈ સક્રિય packet સોંપાયેલું નથી.</td></tr>
                    <?php else: ?>
                        <?php foreach ($activeAssignments as $assignment): ?>
                            <tr>
                                <td>
                                    <strong class="font-monospace"><?= e($assignment['packet_no']) ?></strong>
                                    <div class="small text-muted"><?= e($assignment['kapan_code'] ?? '-') ?><?= !empty($assignment['diamond_no']) ? ' • ' . e($assignment['diamond_no']) : '' ?></div>
                                </td>
                                <td><?= e($assignment['stage_label']) ?></td>
                                <td class="text-end font-monospace"><?= (int)$assignment['calculation_pcs'] ?></td>
                                <td class="text-end font-monospace"><?= format_carat((float)$assignment['calculation_weight']) ?></td>
                                <td class="small">
                                    <?php if ($assignment['rate'] !== null): ?>
                                        <?php $quantity = $assignment['rate_basis'] === 'Pcs'
                                    ? (string)(int)$assignment['calculation_pcs'] . ' pcs'
                                    : format_carat((float)$assignment['calculation_weight']) . ' Ct'; ?>
                                        <?php if ($assignment['snapshot_range_min'] !== null && $assignment['snapshot_range_max'] !== null): ?>
                                            <div class="text-muted">
                                                <?= number_format((float)$assignment['snapshot_range_min'], 3) ?>–<?= number_format((float)$assignment['snapshot_range_max'], 3) ?> Ct range
                                            </div>
                                        <?php endif; ?>
                                        <?= format_inr((float)$assignment['rate']) ?> / <?= e($assignment['rate_basis']) ?>
                                        <div class="text-muted"><?= $quantity ?> × <?= format_inr((float)$assignment['rate']) ?></div>
                                    <?php else: ?>
                                        <span class="text-muted"><?= e($assignment['price_note']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-monospace fw-bold">
                                    <?= $assignment['amount'] !== null ? format_inr((float)$assignment['amount']) : '<span class="text-muted">—</span>' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card-erp mb-3">
    <div class="card-header bg-white py-3">
        <h6 class="fw-bold mb-0 text-dark"><?= svg_icon('money-bill-transfer', 'text-success me-2') ?>બેંક / રોકડ ચુકવણી વ્યવહાર</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>તારીખ / વાઉચર</th>
                        <th>ખાતું</th>
                        <th>પ્રકાર</th>
                        <th>વિગત</th>
                        <th class="text-end">રકમ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($financeTransactions === []): ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">હજી કોઈ bank/cash ચુકવણી નોંધાયેલ નથી.</td></tr>
                    <?php else: ?>
                        <?php foreach ($financeTransactions as $transaction): ?>
                            <tr>
                                <td>
                                    <strong class="font-monospace">#V-<?= str_pad((string)$transaction['id'], 5, '0', STR_PAD_LEFT) ?></strong>
                                    <div class="small text-muted"><?= format_date($transaction['transaction_date']) ?></div>
                                </td>
                                <td><?= e($transaction['account_name'] ?? '-') ?></td>
                                <td><?= e(strtoupper((string)$transaction['type'])) ?></td>
                                <td>
                                    <?= e($transaction['category'] ?? 'Outsource') ?>
                                    <div class="small text-muted"><?= e($transaction['notes'] ?? '') ?></div>
                                    <div class="small text-muted"><?= e($transaction['reference_no'] ?? '') ?></div>
                                </td>
                                <td class="text-end font-monospace fw-bold"><?= format_inr((float)$transaction['amount']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0">
                <thead>
                    <tr>
                        <th>બિલ નં / તારીખ</th>
                        <th>વેન્ડરનું નામ</th>
                        <th>સેવા પ્રકાર (Service)</th>
                        <th>કામ નંગ & Carats</th>
                        <th>દર / યુનિટ (Rate)</th>
                        <th>બિલ રકમ (Total INR)</th>
                        <th>ચૂકવેલ રકમ</th>
                        <th>સ્થિતિ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bills)): ?>
                        <tr><td colspan="8" class="text-center py-5 text-muted">કોઈ વેન્ડર બિલો મળ્યા નથી.</td></tr>
                    <?php else: ?>
                        <?php foreach ($bills as $b): ?>
                            <tr>
                                <td>
                                    <strong class="text-dark"><?= e($b['bill_no']) ?></strong>
                                    <div class="small text-muted"><?= svg_icon('calendar', 'me-1') ?><?= format_date($b['bill_date']) ?></div>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/modules/staff_outsource/outsource_bills.php?party_id=<?= (int)$b['party_id'] ?>" class="fw-semibold text-primary text-decoration-none" title="આ પેજ પર વેન્ડરના વ્યવહાર જુઓ">
                                        <?= e($b['party_name']) ?>
                                    </a>
                                    <small class="text-muted d-block"><?= e($b['city']) ?></small>
                                </td>
                                <td><span class="badge bg-light text-dark border text-uppercase"><?= e($b['service_type']) ?></span></td>
                                <td>
                                    <div><?= format_carat($b['total_weight']) ?></div>
                                    <small class="text-muted"><?= (int)$b['total_pcs'] ?> Pcs</small>
                                    <?php if ($b['service_type'] === 'galaxy' && !empty($billRanges[$b['id']])): ?>
                                        <div class="mt-1 d-flex flex-column gap-1">
                                            <?php foreach ($billRanges[$b['id']] as $range): ?>
                                                <small class="text-muted font-mono" title="<?= e($range['calculation_mode']) ?> wise">
                                                    <?= number_format((float)$range['size_min'], 2) ?>–<?= number_format((float)$range['size_max'], 2) ?>:
                                                    <?= (int)$range['pcs'] ?> Pcs / <?= format_carat((float)$range['weight']) ?>
                                                </small>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= format_inr($b['rate_per_unit']) ?>
                                    <?php if ($b['service_type'] === 'galaxy' && !empty($billRanges[$b['id']])): ?>
                                        <div class="small text-muted">
                                            <?php foreach ($billRanges[$b['id']] as $range):
                                                $rangeIsPerPcs = $range['calculation_mode'] === 'pcs';
                                                $rangeQuantity = $rangeIsPerPcs ? (int)$range['pcs'] . ' pcs' : format_carat((float)$range['weight']) . ' Ct';
                                            ?>
                                                <div>
                                                    <?= number_format((float)$range['size_min'], 2) ?>–<?= number_format((float)$range['size_max'], 2) ?> Ct:
                                                    <?= $rangeQuantity ?> × <?= format_inr((float)$range['rate']) ?>
                                                    = <?= format_inr((float)$range['amount']) ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php elseif ($b['service_type'] === 'boil'): ?>
                                        <small class="text-muted d-block">
                                            <?= format_carat((float)$b['total_weight']) ?> Ct × <?= format_inr((float)$b['rate_per_unit']) ?> / Ct
                                        </small>
                                    <?php elseif ($b['service_type'] === 'factory' && (int)$b['total_pcs'] > 0): ?>
                                        <small class="text-muted d-block">
                                            <?php if ((float)$b['total_weight'] / (int)$b['total_pcs'] < 0.30): ?>
                                                <?= (int)$b['total_pcs'] ?> pcs × <?= format_inr((float)$b['rate_per_unit']) ?> / pc
                                            <?php else: ?>
                                                <?= format_carat((float)$b['total_weight']) ?> Ct × <?= format_inr((float)$b['rate_per_unit']) ?> / Ct
                                            <?php endif; ?>
                                            = <?= format_inr((float)$b['total_amount']) ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                                <td><strong class="text-danger fs-6"><?= format_inr($b['total_amount']) ?></strong></td>
                                <td><strong class="text-success"><?= format_inr($b['paid_amount']) ?></strong></td>
                                <td>
                                    <?php if ($b['payment_status'] === 'paid'): ?>
                                        <span class="badge bg-success-subtle text-success border">Paid (ચૂકવાઈ ગયું)</span>
                                    <?php elseif ($b['payment_status'] === 'partial'): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border">Partial (અંશત: ચૂકવેલ)</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger-subtle text-danger border">Pending</span>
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

<!-- Modal: New Bill -->
<div class="modal fade" id="newBillModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content">
            <form action="<?= e($returnUrl) ?>" method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_bill">

                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-dark"><?= svg_icon('file-invoice-dollar', 'me-2 text-primary') ?>નવું Outsource વેન્ડર બિલ ઉમેરો</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">સેવા પ્રકાર (Service) *</label>
                        <select name="service_type" id="bill_service_type" class="form-select" onchange="onBillServiceChange(this.value)">
                            <option value="galaxy" <?= $selectedServiceType === 'galaxy' ? 'selected' : '' ?>>Galaxy Scanning</option>
                            <option value="ls" <?= $selectedServiceType === 'ls' ? 'selected' : '' ?>>Laser Sawing (LS)</option>
                            <option value="factory" <?= $selectedServiceType === 'factory' ? 'selected' : '' ?>>કારખાનું Labour (Polish)</option>
                            <option value="boil" <?= $selectedServiceType === 'boil' ? 'selected' : '' ?>>Boiling</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">સેવા પ્રમાણે Outsource Unit *</label>
                        <select name="party_id" id="bill_party_id" class="form-select fw-semibold" onchange="loadGalaxyPriceList(this.value); updateBoilBillRate()" required>
                            <option value="">પહેલાં Service Type પસંદ કરો...</option>
                            <?php foreach ($vendors as $v): ?>
                                <option value="<?= $v['id'] ?>" <?= (int)$v['id'] === $selectedPartyId ? 'selected' : '' ?>
                                        data-services="<?= e(implode(',', $v['bill_services'])) ?>"
                                        data-boil-rate="<?= number_format((float)$v['boil_price_per_carat'], 2, '.', '') ?>">
                                    <?= e($v['party_name']) ?> (<?= e($v['party_type']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">બિલ નંબર *</label>
                            <input type="text" name="bill_no" class="form-control" placeholder="દા.ત. GAL-9821" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">બિલ તારીખ *</label>
                            <input type="date" name="bill_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">કુલ બિલ રકમ (Total INR) *</label>
                            <input type="number" step="0.01" name="total_amount" id="bill_total_amount" class="form-control fw-bold text-danger fs-6" placeholder="0.00" required>
                        </div>
                    </div>

                    <!-- Galaxy Party-wise Size Range Calculator -->
                    <div id="galaxy_range_box" class="p-3 bg-light rounded border mb-3" style="display: none;">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div>
                                <h6 class="fw-bold mb-0 text-dark small"><?= svg_icon('atom', 'text-primary me-1') ?>Galaxy Size Range (Party-wise)</h6>
                                <div class="small text-muted">દરેક Outsource Party માટે અલગ rows ઉમેરો.</div>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="galaxy_add_range_button" onclick="addGalaxyRangeRow()">
                                <?= svg_icon('plus', 'me-1') ?>Range Row ઉમેરો
                            </button>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-2" id="galaxyRangeTable">
                                <thead class="table-light">
                                    <tr>
                                        <th style="min-width: 150px;">Size Range (CT)</th>
                                        <th style="min-width: 82px;">Pcs</th>
                                        <th style="min-width: 90px;">Weight</th>
                                        <th style="min-width: 120px;">Calculation</th>
                                        <th style="min-width: 100px;">Rate</th>
                                        <th style="min-width: 110px;">Total</th>
                                        <th style="width: 42px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="galaxyRangeRows">
                                    <tr>
                                        <td colspan="7" class="text-center py-3 text-muted" id="galaxyPriceLoadMessage">Outsource Unit પસંદ કરો.</td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="table-light">
                                        <th colspan="2" class="text-end">કુલ</th>
                                        <th id="galaxyTotalPcs" class="font-mono">0 Pcs</th>
                                        <th id="galaxyTotalWeight" class="font-mono">0.000 ct</th>
                                        <th id="galaxyAvgRate" class="font-mono">Rows ₹ 0.00</th>
                                        <th></th>
                                        <th id="galaxyGrandTotal" class="font-mono text-danger">₹ 0.00</th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>

                    <div id="boil_calculator_box" class="p-3 bg-light rounded border mb-3" style="display:none;">
                        <h6 class="fw-bold mb-2 text-dark small"><?= svg_icon('fire-burner', 'text-danger me-1') ?>Boiling Price Calculation</h6>
                        <div class="row g-2">
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted">નંગ (Pcs)</label>
                                <input type="number" name="total_pcs" id="boil_calc_pcs" class="form-control form-control-sm" value="0" min="0">
                            </div>
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted">વજન (Ct) *</label>
                                <input type="number" step="0.001" name="total_weight" id="boil_calc_weight" class="form-control form-control-sm" value="0.000" min="0" oninput="recalcBoilBill()">
                            </div>
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted">ભાવ (₹/Ct)</label>
                                <input type="number" step="0.01" id="boil_calc_rate" class="form-control form-control-sm" value="0.00" readonly>
                            </div>
                        </div>
                        <div class="small text-muted mt-2">કુલ બિલ = વજન × Outsource Unitનો Boiling ભાવ.</div>
                    </div>

                    <!-- Factory Labour Smart Calculator (0.30ct Rule & Quotin/Normal Rates) -->
                    <div id="factory_labour_box" class="p-3 bg-light rounded border mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-dark small"><?= svg_icon('calculator', 'text-primary me-1') ?>કારખાનું ઘસાઈ મજૂરી ગણતરી (Labour Calculator)</h6>
                            <span id="labour_rule_badge" class="badge bg-primary-subtle text-primary border">ઓટો-ડિટેક્શન</span>
                        </div>

                        <!-- Polish Type: Normal vs Quotin -->
                        <div class="mb-2">
                            <label class="form-label small fw-bold text-muted d-block mb-1">પોલિશ પ્રકાર (Polish Type):</label>
                            <div class="btn-group w-100" role="group">
                                <input type="radio" class="btn-check" name="polish_type" id="pt_normal" value="normal" checked onchange="recalcLabourBill()">
                                <label class="btn btn-sm btn-outline-primary" for="pt_normal"><?= svg_icon('shapes', 'me-1') ?>Normal Polish (નોર્મલ)</label>

                                <input type="radio" class="btn-check" name="polish_type" id="pt_quotin" value="quotin" onchange="recalcLabourBill()">
                                <label class="btn btn-sm btn-outline-danger" for="pt_quotin"><?= svg_icon('award', 'me-1') ?>Quotin Polish (કવોટિન)</label>
                            </div>
                        </div>

                        <div class="row g-2 mb-2">
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted">નંગ (Qty) *</label>
                                <input type="number" name="total_pcs" id="calc_pcs" class="form-control form-control-sm" value="1" min="1" oninput="recalcLabourBill()">
                            </div>
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted">Carats (વજન) *</label>
                                <input type="number" step="0.001" name="total_weight" id="calc_weight" class="form-control form-control-sm" placeholder="0.000" oninput="recalcLabourBill()">
                            </div>
                            <div class="col-4">
                                <label class="form-label small fw-bold text-muted" id="rate_label">દર (Rate) *</label>
                                <input type="number" step="0.01" name="rate_per_unit" id="calc_rate" class="form-control form-control-sm fw-bold" placeholder="0.00" oninput="recalcLabourBill()">
                            </div>
                        </div>

                        <!-- Quick Presets -->
                        <div class="small text-muted mb-2">
                            <span class="fw-bold me-1">રેટ પ્રીસેટ્સ:</span>
                            <button type="button" class="badge bg-light text-dark border p-1 cursor-pointer me-1" onclick="applyLabourPreset(150, 1800)">Normal (₹150/pc \| ₹1800/ct)</button>
                            <button type="button" class="badge bg-light text-danger border p-1 cursor-pointer" onclick="applyLabourPreset(280, 3200)">Quotin (₹280/pc \| ₹3200/ct)</button>
                        </div>

                        <!-- Live Calculation Formula Notice -->
                        <div id="labour_formula_display" class="small p-2 bg-white rounded border font-monospace text-primary">
                            વિગત: નંગ અને વજન દાખલ કરો. (0.30 ct નીચે: નંગ દીઠ | 0.30 ct ઉપર: કેરેટ દીઠ)
                        </div>
                    </div>

                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" name="mark_paid" id="mark_paid">
                        <label class="form-check-label small fw-bold" for="mark_paid">આ બિલ ચૂકવાઈ ગયું છે (Mark as Paid)</label>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">Bank ખાતું (જો ચૂકવાઈ ગયું હોય)</label>
                        <select name="bank_account_id" class="form-select">
                            <option value="">ખાતું પસંદ કરો...</option>
                            <?php foreach ($bankAccounts as $acc): ?>
                                <?php $accCurr = $acc['currency'] ?? 'INR'; ?>
                                <option value="<?= $acc['id'] ?>"><?= e($acc['account_name']) ?> (<?= $accCurr ?> - Bal: <?= ($accCurr === 'USD' ? '$ ' . number_format((float)$acc['current_balance'], 2) : format_inr($acc['current_balance'])) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" class="btn btn-primary fw-bold">બિલ સેવ કરો (Save Bill)</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleLabourCalc(serviceType) {
    const box = document.getElementById('factory_labour_box');
    const galaxyBox = document.getElementById('galaxy_range_box');
    const boilBox = document.getElementById('boil_calculator_box');
    const isFactory = serviceType === 'factory';
    const isBoil = serviceType === 'boil';
    if (box) {
        box.style.display = isFactory ? 'block' : 'none';
        box.querySelectorAll('input, select').forEach(field => { field.disabled = !isFactory; });
    }
    if (galaxyBox) {
        galaxyBox.style.display = (serviceType === 'galaxy') ? 'block' : 'none';
    }
    if (boilBox) {
        boilBox.style.display = isBoil ? 'block' : 'none';
        boilBox.querySelectorAll('input').forEach(field => { field.disabled = !isBoil; });
    }
    if (serviceType === 'galaxy') {
        recalcGalaxyRanges();
    } else if (serviceType === 'factory') {
        recalcLabourBill();
    } else if (isBoil) {
        recalcBoilBill();
    }
}

function filterVendorsByService(serviceType) {
    const select = document.getElementById('bill_party_id');
    if (!select) return;
    const placeholder = select.options[0];
    let availableCount = 0;
    Array.from(select.options).forEach(function(option, index) {
        if (index === 0) return;
        const services = (option.dataset.services || '').split(',').filter(Boolean);
        const available = services.includes(serviceType);
        option.hidden = !available;
        option.disabled = !available;
        if (available) availableCount++;
    });
    if (placeholder) {
        placeholder.textContent = availableCount > 0
            ? 'Outsource Unit પસંદ કરો...'
            : 'આ Service માટે Outsource Unit ઉપલબ્ધ નથી.';
    }
    const selected = select.options[select.selectedIndex];
    if (selected && selected.disabled) {
        select.value = '';
        loadGalaxyPriceList('');
        updateBoilBillRate();
    }
}

function onBillServiceChange(serviceType) {
    filterVendorsByService(serviceType);
    toggleLabourCalc(serviceType);
}

function updateBoilBillRate() {
    const partySelect = document.getElementById('bill_party_id');
    const rateInput = document.getElementById('boil_calc_rate');
    const selected = partySelect && partySelect.selectedOptions.length ? partySelect.selectedOptions[0] : null;
    if (rateInput) rateInput.value = selected ? (parseFloat(selected.dataset.boilRate || '0') || 0).toFixed(2) : '0.00';
    recalcBoilBill();
}

function recalcBoilBill() {
    const weight = parseFloat(document.getElementById('boil_calc_weight')?.value || '0') || 0;
    const rate = parseFloat(document.getElementById('boil_calc_rate')?.value || '0') || 0;
    const total = document.getElementById('bill_total_amount');
    if (total) total.value = (Math.round(weight * rate * 100) / 100).toFixed(2);
}

let galaxyPriceRanges = [];

async function loadGalaxyPriceList(partyId) {
    const tbody = document.getElementById('galaxyRangeRows');
    if (!tbody) return;
    galaxyPriceRanges = [];
    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-muted">Loading...</td></tr>';

    if (!partyId) {
        tbody.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-muted">Outsource Unit પસંદ કરો.</td></tr>';
        recalcGalaxyRanges();
        return;
    }

    try {
        const response = await fetch(window.BASE_URL + '/ajax/galaxy_price_list.php?party_id=' + encodeURIComponent(partyId), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const payload = await response.json();
        if (!response.ok || !payload.success) throw new Error(payload.message || 'Galaxy Price List load થઈ શક્યું નથી.');

        if (!payload.found || !Array.isArray(payload.ranges) || payload.ranges.length === 0) {
            tbody.innerHTML = `<tr><td colspan="7" class="text-center py-3 text-danger">No Galaxy Price List Found For This Outsource Unit.</td></tr>`;
            recalcGalaxyRanges();
            return;
        }

        galaxyPriceRanges = payload.ranges;
        tbody.innerHTML = '';
        galaxyPriceRanges.forEach(function(range) {
            addGalaxyRangeRow(range);
        });
        recalcGalaxyRanges();
    } catch (error) {
        tbody.innerHTML = `<tr><td colspan="7" class="text-center py-3 text-danger">${escapeHtml(error.message)}</td></tr>`;
        recalcGalaxyRanges();
    }
}

function addGalaxyRangeRow(range) {
    const tbody = document.getElementById('galaxyRangeRows');
    if (!tbody) return;
    if (!range) {
        const usedIds = new Set(Array.from(document.querySelectorAll('#galaxyRangeRows .range-detail-id')).map(function(select) {
            return String(select.value);
        }));
        range = galaxyPriceRanges.find(function(item) { return !usedIds.has(String(item.id)); });
        if (!range) {
            erpAlert('All ranges added.', 'info');
            return;
        }
    }

    const row = document.createElement('tr');
    row.className = 'galaxy-range-row';
    row.innerHTML = `
        <td>
            <select name="range_detail_id[]" class="form-select form-select-sm range-detail-id" onchange="recalcGalaxyRanges(); refreshGalaxyRangeOptions()">
                ${galaxyPriceRanges.map(function(item) {
                    return `<option value="${item.id}" ${String(item.id) === String(range.id) ? 'selected' : ''}>${escapeHtml(item.size_min)} – ${escapeHtml(item.size_max)} CT</option>`;
                }).join('')}
            </select>
        </td>
        <td><input type="number" name="range_pcs[]" class="form-control form-control-sm range-pcs" value="0" min="0" oninput="recalcGalaxyRanges()"></td>
        <td><input type="number" step="0.001" name="range_weight[]" class="form-control form-control-sm range-weight" value="0.000" min="0" oninput="recalcGalaxyRanges()"></td>
        <td><input type="text" class="form-control form-control-sm range-mode" value="${range.calculation_type === 'weight' ? 'Per Weight' : 'Per Pcs'}" readonly></td>
        <td><input type="number" step="0.01" class="form-control form-control-sm range-rate" value="${escapeHtml(range.price)}" readonly></td>
        <td><input type="number" step="0.01" class="form-control form-control-sm range-total fw-bold text-danger" value="0.00" readonly></td>
        <td><button type="button" class="btn btn-sm btn-outline-danger border-0" onclick="removeGalaxyRangeRow(this)" title="Row remove"><?= svg_icon('trash', '', 14) ?></button></td>`;
    tbody.appendChild(row);
    refreshGalaxyRangeOptions();
    recalcGalaxyRanges();
}

function refreshGalaxyRangeOptions() {
    const selects = Array.from(document.querySelectorAll('#galaxyRangeRows .range-detail-id'));
    selects.forEach(function(select) {
        const usedByOtherRows = new Set(selects
            .filter(function(other) { return other !== select; })
            .map(function(other) { return String(other.value); }));
        Array.from(select.options).forEach(function(option) {
            option.disabled = usedByOtherRows.has(String(option.value));
        });
    });

    const addButton = document.getElementById('galaxy_add_range_button');
    if (addButton) addButton.disabled = selects.length >= galaxyPriceRanges.length;
}

function removeGalaxyRangeRow(button) {
    const row = button?.closest('tr');
    if (row) row.remove();
    refreshGalaxyRangeOptions();
    recalcGalaxyRanges();
}

function recalcGalaxyRanges() {
    const rows = document.querySelectorAll('#galaxyRangeRows .galaxy-range-row');
    let totalPcs = 0;
    let totalWeight = 0;
    let grandTotal = 0;

    rows.forEach(function(row) {
        const detailId = parseInt(row.querySelector('.range-detail-id')?.value || '0', 10);
        const range = galaxyPriceRanges.find(function(item) { return item.id === detailId; });
        if (!range) return;

        const pcs = parseFloat(row.querySelector('.range-pcs')?.value || '0') || 0;
        const weight = parseFloat(row.querySelector('.range-weight')?.value || '0') || 0;
        const mode = range.calculation_type === 'weight' ? 'weight' : 'pcs';
        const rate = parseFloat(range.price || '0') || 0;
        const basis = mode === 'weight' ? weight : pcs;
        const amount = Math.round(basis * rate * 100) / 100;

        totalPcs += pcs;
        totalWeight += weight;
        grandTotal += amount;

        const modeInput = row.querySelector('.range-mode');
        const rateInput = row.querySelector('.range-rate');
        const totalInput = row.querySelector('.range-total');
        if (modeInput) modeInput.value = mode === 'weight' ? 'Per Weight' : 'Per Pcs';
        if (rateInput) rateInput.value = rate.toFixed(2);
        if (totalInput) totalInput.value = amount.toFixed(2);
    });

    const basisTotal = grandTotal;
    const avgRate = basisTotal > 0
        ? (grandTotal / rows.length)
        : 0;
    const totalPcsEl = document.getElementById('galaxyTotalPcs');
    const totalWeightEl = document.getElementById('galaxyTotalWeight');
    const avgRateEl = document.getElementById('galaxyAvgRate');
    const grandTotalEl = document.getElementById('galaxyGrandTotal');
    const billAmount = document.getElementById('bill_total_amount');
    const calcPcs = document.getElementById('calc_pcs');
    const calcWeight = document.getElementById('calc_weight');
    const calcRate = document.getElementById('calc_rate');

    if (totalPcsEl) totalPcsEl.textContent = Math.round(totalPcs) + ' Pcs';
    if (totalWeightEl) totalWeightEl.textContent = totalWeight.toFixed(3) + ' ct';
    if (avgRateEl) avgRateEl.textContent = 'Rows ₹ ' + avgRate.toFixed(2);
    if (grandTotalEl) grandTotalEl.textContent = '₹ ' + grandTotal.toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    if (billAmount) billAmount.value = grandTotal.toFixed(2);
    if (calcPcs) calcPcs.value = Math.round(totalPcs);
    if (calcWeight) calcWeight.value = totalWeight.toFixed(3);
    if (calcRate) calcRate.value = avgRate.toFixed(2);
}

function applyLabourPreset(belowRate, aboveRate) {
    const pcs = parseInt(document.getElementById('calc_pcs')?.value || '1') || 1;
    const wt = parseFloat(document.getElementById('calc_weight')?.value || '0') || 0;
    const avgWeight = pcs > 0 ? (wt / pcs) : wt;
    const rateInput = document.getElementById('calc_rate');
    
    if (rateInput) {
        if (avgWeight < 0.30 && wt > 0) {
            rateInput.value = belowRate.toFixed(2);
        } else {
            rateInput.value = aboveRate.toFixed(2);
        }
    }
    recalcLabourBill();
}

function recalcLabourBill() {
    const pcs = parseInt(document.getElementById('calc_pcs')?.value || '0') || 0;
    const wt = parseFloat(document.getElementById('calc_weight')?.value || '0') || 0;
    const rate = parseFloat(document.getElementById('calc_rate')?.value || '0') || 0;
    const isQuotin = document.getElementById('pt_quotin')?.checked || false;
    const polishName = isQuotin ? 'Quotin Polish' : 'Normal Polish';

    const avgWeight = pcs > 0 ? (wt / pcs) : wt;
    const badge = document.getElementById('labour_rule_badge');
    const rateLabel = document.getElementById('rate_label');
    const formulaDisplay = document.getElementById('labour_formula_display');
    const totalInput = document.getElementById('bill_total_amount');

    if (!badge || !formulaDisplay) return;

    let totalLabour = 0;
    let formulaText = '';

    if (wt <= 0 && pcs <= 0) {
        formulaDisplay.innerHTML = 'વિગત: નંગ અને વજન દાખલ કરો.';
        return;
    }

    if (avgWeight < 0.30) {
        // Rule 1.1: Below 0.30 ct -> QTY WISE LABOUR
        badge.className = 'badge bg-warning-subtle text-warning-emphasis border';
        badge.innerHTML = window.svgIcon('gem', 'me-1') + '0.30 ct નીચે: નંગ દીઠ (Qty Wise)';
        if (rateLabel) rateLabel.innerText = 'દર / નંગ (₹/pc) *';
        totalLabour = pcs * rate;
        formulaText = `નિયમ: ${polishName} (0.30ct નીચે) &rarr; ${pcs} નંગ × ₹ ${rate.toFixed(2)} / નંગ = <strong>₹ ${totalLabour.toLocaleString('en-IN', {minimumFractionDigits: 2})}</strong>`;
    } else {
        // Rule 1.2: 0.30 ct and above -> PER CARAT WISE LABOUR
        badge.className = 'badge bg-success-subtle text-success border';
        badge.innerHTML = window.svgIcon('diamond', 'me-1') + '0.30 ct ઉપર: કેરેટ દીઠ (Carat Wise)';
        if (rateLabel) rateLabel.innerText = 'દર / કેરેટ (₹/ct) *';
        totalLabour = wt * rate;
        formulaText = `નિયમ: ${polishName} (0.30ct ઉપર) &rarr; ${wt.toFixed(3)} Carat × ₹ ${rate.toFixed(2)} / ct = <strong>₹ ${totalLabour.toLocaleString('en-IN', {minimumFractionDigits: 2})}</strong>`;
    }

    formulaDisplay.innerHTML = formulaText;
    if (totalLabour > 0 && totalInput) {
        totalInput.value = totalLabour.toFixed(2);
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const serviceSelect = document.getElementById('bill_service_type');
    const partySelect = document.getElementById('bill_party_id');
    if (serviceSelect) {
        onBillServiceChange(serviceSelect.value);
    }
    if (partySelect && partySelect.value) {
        loadGalaxyPriceList(partySelect.value);
    }
    updateBoilBillRate();
    recalcGalaxyRanges();
    recalcLabourBill();
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
