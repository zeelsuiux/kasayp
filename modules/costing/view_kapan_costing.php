<?php
/**
 * Detailed Kapan Costing & Shape Distribution (સેક્શન ૬.૭)
 * Diamond ERP
 */

declare(strict_types=1);

$pageTitle = 'Kapan Costing & Shape વિશ્લેષણ';
require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();
$id = (int)($_GET['id'] ?? $_GET['kapan_id'] ?? 0);

$stmt = $pdo->prepare("SELECT k.*, rp.purchase_no, rp.purchase_date, p.party_name
                       FROM kapans k
                       LEFT JOIN rough_purchases rp ON k.rough_purchase_id = rp.id
                       LEFT JOIN parties p ON rp.party_id = p.id
                       WHERE k.id = ?");
$stmt->execute([$id]);
$kapan = $stmt->fetch();

if (!$kapan) {
    set_flash('error', 'Kapan રેકોર્ડ મળ્યો નથી.');
    header('Location: ' . BASE_URL . '/modules/costing/index.php');
    exit;
}

// Shape-wise breakdown of packets under this Kapan
$shapeStmt = $pdo->prepare("SELECT 
    COALESCE(expected_shape, 'Unassigned') as shape,
    COUNT(*) as total_pcs,
    COALESCE(SUM(weight), 0) as rough_weight,
    COALESCE(SUM(polish_weight), 0) as polish_weight
FROM packets
WHERE kapan_id = ?
GROUP BY expected_shape
ORDER BY total_pcs DESC");
$shapeStmt->execute([$id]);
$shapes = $shapeStmt->fetchAll();

// Tops recovery value from this Kapan
$topsStmt = $pdo->prepare("SELECT COALESCE(SUM(total_value), 0) FROM tops_records WHERE kapan_id = ?");
$topsStmt->execute([$id]);
$topsRecoveryValue = (float)$topsStmt->fetchColumn();

// Master Stages in exact ERP order
$masterStages = $pdo->query("
    SELECT stage_code, stage_name, sort_order 
    FROM processing_stages 
    ORDER BY sort_order ASC, id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$historyCostExpression = "COALESCE(
    NULLIF(pph.cost, 0),
    CAST(JSON_UNQUOTE(JSON_EXTRACT(pph.outsource_rate_snapshot, '$.amount')) AS DECIMAL(15,2)),
    0
)";

// Stage-wise processing history
$stageStmt = $pdo->prepare("
    SELECT
        LOWER(TRIM(pph.stage)) AS stage_code,
        COUNT(DISTINCT pph.packet_id) AS packet_pcs,
        COALESCE(SUM($historyCostExpression), 0) AS stage_cost,
        COALESCE(SUM(pph.input_weight), 0) AS input_weight,
        COALESCE(SUM(pph.output_weight), 0) AS output_weight
    FROM packet_process_history pph
    INNER JOIN packets p ON p.id = pph.packet_id
    WHERE p.kapan_id = ?
    GROUP BY LOWER(TRIM(pph.stage))
");
$stageStmt->execute([$id]);
$histMap = [];
foreach ($stageStmt->fetchAll(PDO::FETCH_ASSOC) as $hr) {
    $histMap[$hr['stage_code']] = $hr;
}

// Current packets per stage
$curStmt = $pdo->prepare("
    SELECT
        LOWER(TRIM(current_stage)) AS stage_code,
        COUNT(*) AS packet_pcs,
        COALESCE(SUM(weight), 0) AS input_weight,
        COALESCE(SUM(polish_weight), 0) AS output_weight
    FROM packets
    WHERE kapan_id = ?
    GROUP BY LOWER(TRIM(current_stage))
");
$curStmt->execute([$id]);
$curMap = [];
foreach ($curStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
    $curMap[$cr['stage_code']] = $cr;
}

$stageCosts = [];
$stageRecordedCost = 0.0;

foreach ($masterStages as $ms) {
    $code = strtolower(trim($ms['stage_code']));
    $hist = $histMap[$code] ?? null;
    $cur = $curMap[$code] ?? null;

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

    $stageRecordedCost += $cost;
    $stageCosts[] = [
        'stage' => '#' . $ms['sort_order'] . ' ' . $ms['stage_name'],
        'packet_pcs' => $pcs > 0 ? $pcs : null,
        'input_weight' => $inWt > 0 ? $inWt : null,
        'output_weight' => $outWt > 0 ? $outWt : null,
        'stage_cost' => $cost
    ];
}

// Cost calculations
$processCost = max($stageRecordedCost, (float)$kapan['galaxy_cost'] + (float)$kapan['ls_cost'] + (float)$kapan['labour_cost'] + (float)$kapan['other_cost']);
$grossCost = (float)$kapan['rough_cost'] + $processCost;
$netCost = max(0, $grossCost - $topsRecoveryValue);

$roughWt = (float)$kapan['total_weight'];
$polWt   = (float)$kapan['total_polish_weight'];
$polPcs  = (int)$kapan['total_polish_pcs'];
$topsWt  = (float)$kapan['total_tops_weight'];

$yield = ($roughWt > 0 && $polWt > 0) ? round(($polWt / $roughWt) * 100, 2) : (float)$kapan['yield_percentage'];
$perPc = ($polPcs > 0) ? round($netCost / $polPcs, 2) : 0;
$perCt = ($polWt > 0) ? round($netCost / $polWt, 2) : 0;
?>

<?= render_page_header(
    $kapan['kapan_name'] . ' (' . $kapan['kapan_code'] . ') Costing & Shape વિશ્લેષણ',
    '',
    'calculator',
    '<button onclick="window.print()" class="btn btn-dark px-3 shadow-sm me-2">' . svg_icon('print', 'me-1') . 'પ્રિન્ટ રિપોર્ટ</button><a href="' . BASE_URL . '/modules/costing/index.php" class="btn btn-outline-secondary px-3">' . svg_icon('arrow-left', 'me-1') . 'Costing યાદી</a>',
    'purple'
) ?>

<!-- Donezo Metric Stat Cards -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-md-3">
        <?= render_stat_card('ચોખ્ખો પડતર ખર્ચ (Net Cost)', format_inr($netCost), 'Gross - Tops ઉપજ', 'ચોખ્ખી પડતર', 'hero', null, '', 'calculator') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('Yield % (ઉત્પાદન ટકા)', $yield . '%', 'Rough &rarr; Polish', 'રિકવરી ગુણોત્તર', 'white', null, 'pill-mint', 'chart-line') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('પ્રતિ નંગ ખર્ચ (Per Pc)', format_inr($perPc), 'Polish હીરા દીઠ', 'નંગ દીઠ પડતર', 'white', null, 'pill-mint', 'gem') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('પ્રતિ Carat ખર્ચ (Per Ct)', format_inr($perCt), 'કેરેટ દીઠ સરેરાશ', 'કેરેટ દીઠ ભાવ', 'white', null, 'pill-mint', 'scale-balanced') ?>
    </div>
</div>

<style>
.kapan-costing-tables .table-responsive {
    overflow-x: hidden !important;
}

.kapan-costing-tables .table-responsive > .table {
    width: 100% !important;
    min-width: 0 !important;
    max-width: 100% !important;
    table-layout: fixed;
}

.kapan-costing-tables .table th,
.kapan-costing-tables .table td {
    white-space: normal !important;
    overflow-wrap: anywhere;
}

.kapan-costing-tables .table td.text-end {
    overflow-wrap: normal;
}
</style>

<div class="row g-4 mb-4 kapan-costing-tables">
    <!-- Cost Breakdown Table -->
    <div class="col-12 col-lg-6">
        <div class="erp-form-card h-100">
            <div class="erp-card-header">
                <h6 class="header-title">
                    <span class="header-icon icon-purple"><?= svg_icon('receipt') ?></span>
                    વિગતવાર ખર્ચ વિશ્લેષણ (Cost Elements)
                </h6>
            </div>
            <div class="erp-card-body p-0">
                <div class="table-responsive">
                    <table class="table table-diamond table-sm-fit mb-0">
                        <tbody>
                            <tr>
                                <td><strong>Rough ખરીદી પડતર:</strong></td>
                                <td class="text-end fw-bold"><?= format_inr($kapan['rough_cost']) ?></td>
                            </tr>
                            <tr>
                                <td>Galaxy 3D સ્કેનિંગ ખર્ચ:</td>
                                <td class="text-end"><?= format_inr($kapan['galaxy_cost']) ?></td>
                            </tr>
                            <tr>
                                <td>Laser Sawing (LS) ખર્ચ:</td>
                                <td class="text-end"><?= format_inr($kapan['ls_cost']) ?></td>
                            </tr>
                            <tr>
                                <td>કારખાનું ઘસાઈ Labour ખર્ચ:</td>
                                <td class="text-end"><?= format_inr($kapan['labour_cost']) ?></td>
                            </tr>
                            <tr>
                                <td>અન્ય પરચૂરણ / બોઈલ ખર્ચ:</td>
                                <td class="text-end"><?= format_inr($kapan['other_cost']) ?></td>
                            </tr>
                            <tr class="table-light">
                                <td class="fw-bold fs-6">કુલ Kapan પડતર (Gross Cost):</td>
                                <td class="text-end fw-bold fs-6 text-primary"><?= format_inr($grossCost) ?></td>
                            </tr>
                            <tr>
                                <td>Tops (Scrap) રદિયો મૂલ્ય કપાત:</td>
                                <td class="text-end fw-bold text-success">- <?= format_inr($topsRecoveryValue) ?></td>
                            </tr>
                            <tr class="table-success">
                                <td class="fw-bold fs-6">ચોખ્ખી Kapan પડતર (Net Cost):</td>
                                <td class="text-end fw-bold fs-6 text-success"><?= format_inr($netCost) ?></td>
                            </tr>
                            <tr>
                                <td>Tops (Scrap) રદિયો વજન:</td>
                                <td class="text-end fw-bold text-warning"><?= format_carat($topsWt) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="border-top px-3 py-2 bg-light">
                    <div class="fw-bold text-dark d-flex align-items-center gap-2 mb-2">
                        <?= svg_icon('layer-group', 'text-primary', 15) ?>
                        <span>Processing Stage-wise ખર્ચ</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0 bg-white">
                            <thead class="table-light">
                                <tr>
                                    <th>Processing Stage</th>
                                    <th class="text-center">Diamond Pcs</th>
                                    <th class="text-end">Input Wt</th>
                                    <th class="text-end">Output Wt</th>
                                    <th class="text-end">ખર્ચ</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($stageCosts)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-3">હજુ processing history મુજબ કોઈ stage ખર્ચ નથી.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($stageCosts as $stageCost): 
                                        $pcsVal = $stageCost['packet_pcs'] !== null ? number_format((int)$stageCost['packet_pcs']) . ' Pcs' : '<span class="text-muted">-</span>';
                                        $inWtVal = $stageCost['input_weight'] !== null ? format_carat((float)$stageCost['input_weight']) : '<span class="text-muted">-</span>';
                                        $outWtVal = $stageCost['output_weight'] !== null ? format_carat((float)$stageCost['output_weight']) : '<span class="text-muted">-</span>';
                                        $costVal = (float)$stageCost['stage_cost'];
                                        $costClass = $costVal > 0 ? 'text-primary fw-bold' : 'text-muted';
                                    ?>
                                        <tr>
                                            <td><strong class="text-dark"><?= e((string)$stageCost['stage']) ?></strong></td>
                                            <td class="text-center font-mono"><?= $pcsVal ?></td>
                                            <td class="text-end font-mono"><?= $inWtVal ?></td>
                                            <td class="text-end font-mono"><?= $outWtVal ?></td>
                                            <td class="text-end font-mono <?= $costClass ?>"><?= format_inr($costVal) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr class="table-primary">
                                        <td colspan="4" class="fw-bold text-end">કુલ Stage ખર્ચ:</td>
                                        <td class="text-end fw-bold text-primary"><?= format_inr($stageRecordedCost) ?></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Shape-wise Distribution Table -->
    <div class="col-12 col-lg-6">
        <div class="erp-form-card h-100">
            <div class="erp-card-header">
                <h6 class="header-title">
                    <span class="header-icon icon-emerald"><?= svg_icon('shapes') ?></span>
                    Kapan માંથી કયા Shape ના કેટલા હીરા આવ્યા
                </h6>
            </div>
            <div class="erp-card-body p-0">
                <div class="table-responsive">
                    <table class="table table-diamond table-sm-fit mb-0">
                        <thead>
                            <tr>
                                <th>આકાર (Shape)</th>
                                <th>પેકેટ્સ / નંગ</th>
                                <th>Rough વજન</th>
                                <th class="text-end">Polish વજન</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($shapes)): ?>
                                <tr><td colspan="4" class="text-center py-4 text-muted">કોઈ Shape ડેટા નથી.</td></tr>
                            <?php else: ?>
                                <?php foreach ($shapes as $sh): ?>
                                    <tr>
                                        <td><strong><?= e($sh['shape']) ?></strong></td>
                                        <td><?= (int)$sh['total_pcs'] ?> Pcs</td>
                                        <td><?= format_carat($sh['rough_weight']) ?></td>
                                        <td class="text-end fw-bold text-success"><?= format_carat($sh['polish_weight']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
