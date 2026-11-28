<?php
/**
 * Kapan Batches Register (સેક્શન ૬.૩ & Units & Rough Cost Merging)
 * Diamond ERP
 */

declare(strict_types=1);

$pageTitle = 'Kapan અને Packets રજિસ્ટર (MFG Kapan)';
require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();
ensure_boil_reassort_columns();

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$sql = "SELECT k.*, rp.purchase_no,
               (SELECT COUNT(*) FROM packets WHERE kapan_id = k.id AND COALESCE(is_reassorted, 0) = 0 AND status != 'reassorted') as packet_count,
               (SELECT COUNT(*) FROM packets WHERE kapan_id = k.id AND current_stage = 'polish_stock' AND COALESCE(is_reassorted, 0) = 0 AND status != 'reassorted') as finished_count,
               (SELECT COUNT(*) FROM packets WHERE kapan_id = k.id AND COALESCE(is_reassorted, 0) = 1) as reassort_count,
               (SELECT COUNT(*) FROM packets WHERE kapan_id = k.id AND (current_stage IN ('factory', 'polish_stock') OR polish_weight > 0)) as advanced_count
        FROM kapans k
        LEFT JOIN rough_purchases rp ON k.rough_purchase_id = rp.id
        WHERE 1=1";
$params = [];

if (!empty($search)) {
    $sql .= " AND (k.kapan_code LIKE ? OR k.kapan_name LIKE ? OR k.rough_numbers LIKE ? OR rp.purchase_no LIKE ?)";
    $term = "%$search%";
    $params = array_merge($params, [$term, $term, $term, $term]);
}

if (!empty($statusFilter)) {
    $sql .= " AND k.status = ?";
    $params[] = $statusFilter;
}

$sql .= " ORDER BY k.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$kapans = $stmt->fetchAll();

$kapanCount = count($kapans);

$totWeight = 0.000;
$totPackets = 0;
$totFinished = 0;
foreach ($kapans as $kp) {
    $totWeight += (float)$kp['total_weight'];
    $totPackets += (int)($kp['packet_count'] ?? 0);
    $totFinished += (int)($kp['finished_count'] ?? 0);
}

$masterStages = $pdo->query("
    SELECT stage_code, stage_name, sort_order 
    FROM processing_stages 
    ORDER BY sort_order ASC, id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$kapanIds = array_values(array_filter(array_map(fn($kp) => (int)$kp['id'], $kapans)));
$kapanExpenseMap = [];
$pktSummaryMap = [];
$historyByKapan = [];
$currentByKapan = [];

if ($kapanIds !== []) {
    $placeholders = implode(',', array_fill(0, count($kapanIds), '?'));
    
    // 1. Packets count & weights summary
    $pktStmt = $pdo->prepare("
        SELECT 
            kapan_id,
            COUNT(*) AS total_pcs,
            COALESCE(SUM(weight), 0) AS rough_weight,
            COALESCE(SUM(polish_weight), 0) AS polish_weight
        FROM packets
        WHERE kapan_id IN ($placeholders)
        GROUP BY kapan_id
    ");
    $pktStmt->execute($kapanIds);
    foreach ($pktStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pktSummaryMap[(int)$row['kapan_id']] = $row;
    }

    // 2. Stage history with costs
    $historyCostExpression = "COALESCE(
        NULLIF(pph.cost, 0),
        CAST(JSON_UNQUOTE(JSON_EXTRACT(pph.outsource_rate_snapshot, '$.amount')) AS DECIMAL(15,2)),
        0
    )";
    $expenseStmt = $pdo->prepare("
        SELECT
            p.kapan_id,
            LOWER(TRIM(pph.stage)) AS stage_code,
            COUNT(DISTINCT pph.packet_id) AS packet_pcs,
            COALESCE(SUM(pph.input_weight), 0) AS input_weight,
            COALESCE(SUM(pph.output_weight), 0) AS output_weight,
            COALESCE(SUM($historyCostExpression), 0) AS stage_cost
        FROM packet_process_history pph
        INNER JOIN packets p ON p.id = pph.packet_id
        WHERE p.kapan_id IN ($placeholders)
        GROUP BY p.kapan_id, LOWER(TRIM(pph.stage))
    ");
    $expenseStmt->execute($kapanIds);
    foreach ($expenseStmt->fetchAll(PDO::FETCH_ASSOC) as $expenseRow) {
        $historyByKapan[(int)$expenseRow['kapan_id']][$expenseRow['stage_code']] = $expenseRow;
    }

    // 3. Current packets per stage
    $curStageStmt = $pdo->prepare("
        SELECT
            kapan_id,
            LOWER(TRIM(current_stage)) AS stage_code,
            COUNT(*) AS packet_pcs,
            COALESCE(SUM(weight), 0) AS input_weight,
            COALESCE(SUM(polish_weight), 0) AS output_weight
        FROM packets
        WHERE kapan_id IN ($placeholders)
        GROUP BY kapan_id, LOWER(TRIM(current_stage))
    ");
    $curStageStmt->execute($kapanIds);
    foreach ($curStageStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $currentByKapan[(int)$row['kapan_id']][$row['stage_code']] = $row;
    }
}

foreach ($kapans as $kapan) {
    $kapanId = (int)$kapan['id'];
    $pktSummary = $pktSummaryMap[$kapanId] ?? null;
    $histMap = $historyByKapan[$kapanId] ?? [];
    $curMap = $currentByKapan[$kapanId] ?? [];

    $totalPcs = (int)($pktSummary['total_pcs'] ?? $kapan['total_pcs'] ?? 0);
    $roughWt = (float)($kapan['total_weight'] ?? 0);
    if ($roughWt <= 0 && $pktSummary) {
        $roughWt = (float)$pktSummary['rough_weight'];
    }
    $polWt = (float)($kapan['total_polish_weight'] ?? 0);
    if ($polWt <= 0 && $pktSummary) {
        $polWt = (float)$pktSummary['polish_weight'];
    }

    $stageRows = [];
    // 1. Rough Purchase Row
    $stageRows[] = [
        'stage' => 'Rough Purchase',
        'stage_code' => 'rough_purchase',
        'packet_pcs' => $totalPcs > 0 ? $totalPcs : null,
        'input_weight' => $roughWt > 0 ? $roughWt : null,
        'output_weight' => null,
        'stage_cost' => (float)$kapan['rough_cost'],
    ];

    $totalProcCost = 0.0;
    // 2. All Master Stages from ERP processing_stages
    foreach ($masterStages as $ms) {
        $code = strtolower(trim($ms['stage_code']));
        $hist = $histMap[$code] ?? null;
        $cur = $curMap[$code] ?? null;

        // Check potential aliases in process history or packet stages
        if (!$hist) {
            if ($code === 'ls' && isset($histMap['laser'])) $hist = $histMap['laser'];
            elseif ($code === 'boil' && isset($histMap['boiling'])) $hist = $histMap['boiling'];
            elseif ($code === 'polished' && isset($histMap['polish_stock'])) $hist = $histMap['polish_stock'];
        }
        if (!$cur) {
            if ($code === 'ls' && isset($curMap['laser'])) $cur = $curMap['laser'];
            elseif ($code === 'boil' && isset($curMap['boiling'])) $cur = $curMap['boiling'];
            elseif ($code === 'polished' && isset($curMap['polish_stock'])) $cur = $curMap['polish_stock'];
        }

        $pcs = null;
        $inWt = null;
        $outWt = null;
        $cost = 0.0;

        if ($hist) {
            $pcs = (int)$hist['packet_pcs'];
            $inWt = (float)$hist['input_weight'];
            $outWt = (float)$hist['output_weight'];
            $cost = (float)$hist['stage_cost'];
        }
        if ($cur) {
            $pcs = max((int)$pcs, (int)$cur['packet_pcs']);
            $inWt = max((float)$inWt, (float)$cur['input_weight']);
            $outWt = max((float)$outWt, (float)$cur['output_weight']);
        }

        // Fallback to Kapan header cost fields if stage history has no cost
        if ($cost <= 0) {
            if ($code === 'galaxy' && (float)$kapan['galaxy_cost'] > 0) {
                $cost = (float)$kapan['galaxy_cost'];
            } elseif (($code === 'ls' || $code === 'laser') && (float)$kapan['ls_cost'] > 0) {
                $cost = (float)$kapan['ls_cost'];
            } elseif (($code === 'factory' || $code === 'labour') && (float)$kapan['labour_cost'] > 0) {
                $cost = (float)$kapan['labour_cost'];
            } elseif (($code === 'boil' || $code === 'boiling') && (float)$kapan['other_cost'] > 0) {
                $cost = (float)$kapan['other_cost'];
            }
        }

        $totalProcCost += $cost;

        $stageRows[] = [
            'stage' => '#' . $ms['sort_order'] . ' ' . $ms['stage_name'],
            'stage_code' => $ms['stage_code'],
            'packet_pcs' => $pcs > 0 ? $pcs : null,
            'input_weight' => $inWt > 0 ? $inWt : null,
            'output_weight' => $outWt > 0 ? $outWt : null,
            'stage_cost' => $cost,
        ];
    }

    $grossCost = (float)$kapan['rough_cost'] + $totalProcCost;
    $costPerCarat = $roughWt > 0 ? round($grossCost / $roughWt, 2) : 0.0;

    $kapanExpenseMap[$kapanId] = [
        'stage_rows' => $stageRows,
        'processing_cost' => $totalProcCost,
        'gross_cost' => $grossCost,
        'cost_per_carat' => $costPerCarat,
        'rough_weight' => $roughWt,
        'polish_weight' => $polWt,
    ];
}
?>

<!-- Page Header with Action Buttons -->
<?= render_page_header(
    'Kapan રજિસ્ટર અને પેકેટ્સ મેનેજમેન્ટ (Units & Rough Cost)',
    '',
    'boxes-stacked',
    '<div class="d-flex gap-2">
        <a href="' . BASE_URL . '/modules/kapan/create.php" class="btn btn-primary px-3 shadow-sm fw-bold">
            ' . svg_icon('plus', 'me-1') . 'નવા Kapan બનાવો (Units & Rough Cost)
        </a>
    </div>',
    'primary'
) ?>

<!-- Top Stat Cards (Donezo Design System) -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('સક્રિય Kapan બેચ', (string)$kapanCount, 'કુલ એન્ટ્રીઓ', 'કાપન યાદી', 'hero', null) ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('કુલ રફ વજન (Carats)', format_carat($totWeight), 'મેન્યુફેક્ચરિંગ ઇનપુટ', 'કુલ વજન', 'white', null, 'pill-mint') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('કુલ પેકેટ્સ (Packets)', (string)$totPackets, 'બારકોડ લેબલ્સ', 'ઉત્પાદન પેકેટ્સ', 'white', null, 'pill-mint') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('તૈયાર Polish નંગ', (string)$totFinished, 'સ્ટોકમાં પૂર્ણ થયેલ', 'આખરી આઉટપુટ', 'white', null, 'pill-coral') ?>
    </div>
</div>

<!-- Filter Bar -->
<div class="erp-filter-card mb-3">
    <form method="GET" class="row g-2 align-items-center">
        <div class="col-12 col-md-5">
            <div class="input-group">
                <span class="input-group-text bg-white"><?= svg_icon('magnifying-glass', 'text-muted') ?></span>
                <input type="text" name="search" class="form-control" placeholder="કાપન કોડ, નામ અથવા Rough પેકેટ નં..." value="<?= e($search) ?>">
            </div>
        </div>
        <div class="col-6 col-md-3">
            <select name="status" class="form-select">
                <option value="">બધી સ્થિતિ (All Status)</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active (ચાલુ)</option>
                <option value="in_production" <?= $statusFilter === 'in_production' ? 'selected' : '' ?>>In Production</option>
                <option value="boil_completed" <?= $statusFilter === 'boil_completed' ? 'selected' : '' ?>>Boil Completed</option>
                <option value="closed" <?= $statusFilter === 'closed' ? 'selected' : '' ?>>Closed (બંધ)</option>
            </select>
        </div>
        <div class="col-6 col-md-4 d-flex gap-2">
            <button type="submit" class="btn btn-primary rounded-pill px-3"><?= svg_icon('filter', 'me-1') ?>ફિલ્ટર</button>
            <?php if (!empty($search) || !empty($statusFilter)): ?>
                <a href="<?= BASE_URL ?>/modules/kapan/index.php" class="btn btn-outline-secondary rounded-pill px-3">રીસેટ</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0 align-middle">
                <thead>
                    <tr>
                        <th style="width: 16%;">કાપન કોડ / નામ</th>
                        <th style="width: 20%;">Rough No.(s) સંદર્ભ</th>
                        <th style="width: 9%;" class="text-center">કુલ નંગ</th>
                        <th style="width: 11%;" class="text-end">કુલ વજન (Ct)</th>
                        <th style="width: 12%;" class="text-end">Rough Cost</th>
                        <th style="width: 12%;">બારકોડ પેકેટ્સ</th>
                        <th style="width: 8%;">Yield %</th>
                        <th style="width: 6%;">સ્થિતિ</th>
                        <th style="width: 6%;" class="text-end">એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($kapans)): ?>
                        <tr><td colspan="9" class="text-center py-5 text-muted"><div class="erp-table-empty-state"><div class="mb-2 text-primary"><?= svg_icon('boxes-stacked', '', 32) ?></div><div class="fw-bold text-dark mb-1">કોઈ કાપન મળ્યો નથી.</div><small class="text-muted">નવો કાપન બનાવવા ઉપર આપેલ બટન પર ક્લિક કરો.</small></div></td></tr>
                    <?php else: ?>
                        <?php foreach ($kapans as $k): ?>
                            <?php 
                            $canDelRow = ($k['status'] !== 'closed' && (int)($k['advanced_count'] ?? 0) === 0);
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-dark font-mono fs-6"><?= e($k['kapan_code']) ?></div>
                                    <div class="text-primary fw-semibold small"><?= e($k['kapan_name']) ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($k['rough_numbers'])): ?>
                                        <div class="badge bg-light text-dark border font-mono small text-wrap text-start p-1.5" style="max-width: 220px; line-height: 1.4;">
                                            <?= svg_icon('gem', 'text-primary me-1') ?><?= e($k['rough_numbers']) ?>
                                        </div>
                                    <?php elseif (!empty($k['purchase_no'])): ?>
                                        <a href="<?= BASE_URL ?>/modules/rough_purchase/view.php?id=<?= $k['rough_purchase_id'] ?>" class="badge bg-light text-primary border text-decoration-none">
                                            <?= e($k['purchase_no']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center font-mono"><?= (int)$k['total_pcs'] ?> Pcs</td>
                                <td class="text-end font-mono fw-bold text-primary"><?= format_carat($k['total_weight']) ?></td>
                                <td class="text-end font-mono fw-bold text-dark"><?= format_inr($k['rough_cost']) ?></td>
                                <td>
                                    <span class="badge bg-light text-dark border font-mono">
                                        <?= svg_icon('barcode', 'me-1 text-primary') ?><?= (int)$k['packet_count'] ?> Packets
                                    </span>
                                    <div class="small text-muted font-mono"><?= (int)$k['finished_count'] ?> Polish માં</div>
                                    <?php if ((int)($k['reassort_count'] ?? 0) > 0): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border font-mono mt-1" style="font-size: 0.7rem;">
                                            Re-Assort: <?= (int)$k['reassort_count'] ?> Pcs (નીકળેલ)
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ((float)$k['yield_percentage'] > 0): ?>
                                        <span class="badge bg-success-subtle text-success border fw-bold"><?= number_format((float)$k['yield_percentage'], 2) ?>%</span>
                                    <?php else: ?>
                                        <span class="text-muted small">પ્રોસેસમાં</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($k['status'] === 'boil_completed'): ?>
                                        <span class="badge bg-success-subtle text-success border">Boil પૂર્ણ</span>
                                    <?php elseif ($k['status'] === 'in_production'): ?>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border">પ્રોડક્શન</span>
                                    <?php else: ?>
                                        <span class="badge bg-primary-subtle text-primary border"><?= e($k['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="btn-group">
                                        <button type="button"
                                                class="btn btn-sm btn-outline-purple"
                                                title="Processing Stage-wise ખર્ચ જુઓ"
                                                onclick='openKapanExpenseModal(<?= json_encode([
                                                    "id" => (int)$k['id'],
                                                    "code" => $k['kapan_code'],
                                                    "name" => $k['kapan_name'],
                                                    "total_weight" => (float)($kapanExpenseMap[(int)$k['id']]['rough_weight'] ?? $k['total_weight']),
                                                    "total_polish_weight" => (float)($kapanExpenseMap[(int)$k['id']]['polish_weight'] ?? $k['total_polish_weight']),
                                                    "rough_cost" => (float)$k['rough_cost'],
                                                    "processing_cost" => (float)($kapanExpenseMap[(int)$k['id']]['processing_cost'] ?? 0),
                                                    "gross_cost" => (float)($kapanExpenseMap[(int)$k['id']]['gross_cost'] ?? $k['rough_cost']),
                                                    "cost_per_carat" => (float)($kapanExpenseMap[(int)$k['id']]['cost_per_carat'] ?? $k['cost_per_carat']),
                                                    "galaxy_cost" => (float)$k['galaxy_cost'],
                                                    "ls_cost" => (float)$k['ls_cost'],
                                                    "labour_cost" => (float)$k['labour_cost'],
                                                    "other_cost" => (float)$k['other_cost'],
                                                    "stage_costs" => $kapanExpenseMap[(int)$k['id']]['stage_rows'] ?? []
                                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                            <?= svg_icon('calculator') ?>
                                        </button>
                                        <a href="<?= BASE_URL ?>/modules/kapan/view.php?id=<?= (int)$k['id'] ?>&fullscreen=1"
                                           class="btn btn-sm btn-outline-secondary"
                                           title="આ Kapan fullscreenમાં ખોલો"
                                           aria-label="આ Kapan fullscreenમાં ખોલો">
                                            <?= svg_icon('expand') ?>
                                        </a>
                                        <a href="<?= BASE_URL ?>/modules/kapan/view.php?id=<?= $k['id'] ?>" class="btn btn-sm btn-outline-primary" title="વિગત જુઓ">
                                            <?= svg_icon('eye') ?>
                                        </a>
                                        <a href="<?= BASE_URL ?>/modules/kapan/edit.php?id=<?= $k['id'] ?>" class="btn btn-sm btn-outline-secondary" title="કાપન એડિટ કરો">
                                            <?= svg_icon('pen-to-square') ?>
                                        </a>
                                        <a href="<?= BASE_URL ?>/modules/kapan/print_barcode.php?kapan_id=<?= $k['id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark" title="બારકોડ પ્રિન્ટ">
                                            <?= svg_icon('print') ?>
                                        </a>
                                        <?php if ($canDelRow): ?>
                                            <button type="button" class="btn btn-sm btn-outline-danger" title="કાપન ડિલીટ કરો" onclick="confirmDeleteKapan(<?= $k['id'] ?>, '<?= addslashes(e($k['kapan_code'])) ?>', '<?= addslashes(e($k['kapan_name'])) ?>')">
                                                <?= svg_icon('trash') ?>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Kapan Processing Expense Modal -->
<div class="modal fade" id="kapanExpenseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg" style="border-radius:20px; overflow:hidden;">
            <div class="modal-header border-bottom py-3 px-4 bg-light">
                <div class="d-flex align-items-center gap-2">
                    <span class="p-2 rounded-3 bg-primary-subtle text-primary">
                        <?= svg_icon('calculator', '', 18) ?>
                    </span>
                    <div>
                        <h5 class="modal-title fw-bold text-dark mb-0" id="kapanExpenseTitle">Kapan Stage-wise ખર્ચ</h5>
                        <div class="small text-muted" id="kapanExpenseSubtitle">કાપન પ્રોસેસિંગ પડતર વિશ્લેષણ</div>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body px-4 pt-3 pb-4">
                <div class="row g-2 mb-3">
                    <div class="col-6 col-md-3">
                        <div class="p-2.5 rounded-3 border bg-light text-center h-100">
                            <div class="small text-muted fw-semibold mb-1">Rough ખરીદી ખર્ચ</div>
                            <strong id="kepRoughCost" class="font-mono fs-6 text-dark d-block">₹0.00</strong>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2.5 rounded-3 border bg-light text-center h-100">
                            <div class="small text-muted fw-semibold mb-1">કુલ Processing ખર્ચ</div>
                            <strong id="kepProcessingCost" class="font-mono fs-6 text-primary d-block">₹0.00</strong>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2.5 rounded-3 border bg-light text-center h-100">
                            <div class="small text-muted fw-semibold mb-1">કુલ Kapan પડતર</div>
                            <strong id="kepTotalCost" class="font-mono fs-6 text-indigo d-block" style="color:#4f46e5;">₹0.00</strong>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2.5 rounded-3 border bg-light text-center h-100">
                            <div class="small text-muted fw-semibold mb-1">પડતર / Ct</div>
                            <strong id="kepPerCaratCost" class="font-mono fs-6 text-success d-block">₹0.00</strong>
                        </div>
                    </div>
                </div>
                <div class="table-responsive border rounded-3">
                    <table class="table table-sm table-bordered align-middle mb-0 w-100">
                        <thead class="table-light">
                            <tr class="text-uppercase small text-muted">
                                <th class="ps-3 py-2">Processing Stage</th>
                                <th class="text-center py-2">Diamond Pcs</th>
                                <th class="text-end py-2">Input Wt</th>
                                <th class="text-end py-2">Output Wt</th>
                                <th class="text-end pe-3 py-2">Stage ખર્ચ</th>
                            </tr>
                        </thead>
                        <tbody id="kapanExpenseStageBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-top bg-light py-2 px-4 d-flex justify-content-between">
                <a id="kepCostingDetailLink" href="#" class="btn btn-sm btn-outline-primary fw-semibold px-3">
                    <?= svg_icon('chart-pie', 'me-1') ?>સંપૂર્ણ Costing & Shape વિશ્લેષણ
                </a>
                <button type="button" class="btn btn-sm btn-secondary px-3" data-bs-dismiss="modal">બંધ કરો</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal for Quick Delete Confirmation from Index -->
<div class="modal fade" id="indexDeleteKapanModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header border-bottom-0 pb-0">
                <h5 class="modal-title fw-bold text-danger">
                    <?= svg_icon('triangle-exclamation', 'me-2') ?>કાપન ડિલીટ કરવાની પુષ્ટિ
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="<?= BASE_URL ?>/modules/kapan/delete.php" method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="id" id="modal_delete_kapan_id" value="">
                <div class="modal-body py-3">
                    <p class="mb-2">શું તમે ખરેખર કાપન <strong class="text-dark font-mono" id="modal_delete_kapan_code"></strong> (<span id="modal_delete_kapan_name"></span>) ને ડિલીટ કરવા માંગો છો?</p>
                    <div class="alert alert-warning small mb-0">
                        <?= svg_icon('shield-halved', 'me-1') ?>
                        આ કાપનમાં ફાળવેલા તમામ <strong>Rough પેકેટ્સ આપમેળે મુક્ત (Available)</strong> થઈને ફરીથી નવા કાપન બનાવવા માટે ઉપલબ્ધ થઈ જશે.
                    </div>
                </div>
                <div class="modal-footer border-top-0 pt-0">
                    <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="submit" class="btn btn-danger px-4 fw-bold">
                        <?= svg_icon('trash', 'me-1') ?>હા, ડિલીટ કરો
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
window.openKapanExpenseModal = function(data) {
    if (!data) return;
    const escapeModalText = function(value) {
        const node = document.createElement('div');
        node.textContent = String(value ?? '');
        return node.innerHTML;
    };
    const formatInr = function(value) {
        return '₹' + Number(value || 0).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    };
    const formatWeight = function(value) {
        return Number(value || 0).toLocaleString('en-IN', {minimumFractionDigits: 3, maximumFractionDigits: 3}) + ' Ct';
    };

    document.getElementById('kapanExpenseTitle').textContent =
        (data.code || '') + ' — ' + (data.name || '') + ' Stage-wise ખર્ચ';

    if (document.getElementById('kapanExpenseSubtitle')) {
        document.getElementById('kapanExpenseSubtitle').textContent =
            (data.name || 'Kapan') + ' ની તમામ સ્ટેજવાર પ્રોસેસિંગ વિગતો';
    }

    if (document.getElementById('kepRoughCost')) {
        document.getElementById('kepRoughCost').textContent = formatInr(data.rough_cost);
    }
    if (document.getElementById('kepProcessingCost')) {
        document.getElementById('kepProcessingCost').textContent = formatInr(data.processing_cost);
    }
    if (document.getElementById('kepTotalCost')) {
        document.getElementById('kepTotalCost').textContent = formatInr(data.gross_cost || (Number(data.rough_cost || 0) + Number(data.processing_cost || 0)));
    }
    if (document.getElementById('kepPerCaratCost')) {
        document.getElementById('kepPerCaratCost').textContent = formatInr(data.cost_per_carat);
    }
    if (document.getElementById('kepCostingDetailLink') && data.id) {
        document.getElementById('kepCostingDetailLink').href = '<?= BASE_URL ?>/modules/costing/view_kapan_costing.php?id=' + data.id;
    }

    const stageBody = document.getElementById('kapanExpenseStageBody');
    const stageCosts = Array.isArray(data.stage_costs) ? data.stage_costs : [];

    const weightSummaryRows =
        '<tr class="table-light">' +
            '<th colspan="2" class="ps-3 py-2">કાપનનું કુલ Rough વજન</th>' +
            '<td colspan="3" class="text-end fw-bold pe-3 py-2 font-mono text-dark">' + formatWeight(data.total_weight) + '</td>' +
        '</tr>' +
        '<tr class="table-success">' +
            '<th colspan="2" class="ps-3 py-2">Polish પછીનું કુલ વજન</th>' +
            '<td colspan="3" class="text-end fw-bold pe-3 py-2 font-mono text-success">' + formatWeight(data.total_polish_weight) + '</td>' +
        '</tr>';

    if (stageCosts.length === 0) {
        stageBody.innerHTML = weightSummaryRows +
            '<tr><td colspan="5" class="text-center text-muted py-4">હજુ processing stage ખર્ચ record નથી.</td></tr>';
    } else {
        let total = 0;
        stageBody.innerHTML = weightSummaryRows + stageCosts.map(function(row) {
            const cost = Number(row.stage_cost || 0);
            total += cost;
            const stageName = String(row.stage || '');
            const packetPcs = (row.packet_pcs === null || row.packet_pcs === undefined || row.packet_pcs === '')
                ? '<span class="text-muted">-</span>'
                : Number(row.packet_pcs) + ' Pcs';
            const inputWeight = (row.input_weight === null || row.input_weight === undefined || row.input_weight === '')
                ? '<span class="text-muted">-</span>'
                : formatWeight(row.input_weight);
            const outputWeight = (row.output_weight === null || row.output_weight === undefined || row.output_weight === '')
                ? '<span class="text-muted">-</span>'
                : formatWeight(row.output_weight);

            const isRough = stageName.toLowerCase().indexOf('rough') !== -1;
            const rowClass = isRough ? 'table-light' : '';
            const costClass = cost > 0 ? 'text-primary fw-bold' : 'text-muted';

            return '<tr class="' + rowClass + '">' +
                '<td class="ps-3 py-2"><strong class="text-dark">' + escapeModalText(stageName) + '</strong></td>' +
                '<td class="text-center font-mono py-2">' + packetPcs + '</td>' +
                '<td class="text-end font-mono py-2">' + inputWeight + '</td>' +
                '<td class="text-end font-mono py-2">' + outputWeight + '</td>' +
                '<td class="text-end font-mono pe-3 py-2 ' + costClass + '">' + formatInr(cost) + '</td>' +
            '</tr>';
        }).join('') +
        '<tr class="table-primary">' +
            '<td colspan="4" class="text-end fw-bold ps-3 py-2">કુલ Kapan ખર્ચ:</td>' +
            '<td class="text-end fw-bold text-primary pe-3 py-2 font-mono fs-6">' + formatInr(total) + '</td>' +
        '</tr>';
    }

    bootstrap.Modal.getOrCreateInstance(document.getElementById('kapanExpenseModal')).show();
};

function confirmDeleteKapan(id, code, name) {
    document.getElementById('modal_delete_kapan_id').value = id;
    document.getElementById('modal_delete_kapan_code').innerText = code;
    document.getElementById('modal_delete_kapan_name').innerText = name;
    const modal = new bootstrap.Modal(document.getElementById('indexDeleteKapanModal'));
    modal.show();
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
