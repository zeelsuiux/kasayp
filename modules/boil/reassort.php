<?php
/**
 * Re-Assort Register & Diamond Tracking
 * Lists all lots and individual diamonds that have been re-assorted from Boil.
 * Diamond ERP
 */

declare(strict_types=1);

$pageTitle = 'Re-Assort રજિસ્ટર (ફરીથી Assort થયેલા હીરા & લોટ)';
require_once __DIR__ . '/../../includes/header.php';

$pdo = getDbConnection();
ensure_boil_reassort_columns();

// Filters & Tab State
$activeTab = trim($_GET['tab'] ?? 'lots');
if (!in_array($activeTab, ['lots', 'diamonds'], true)) {
    $activeTab = 'lots';
}

$search = trim($_GET['search'] ?? '');
$statusFilter = trim($_GET['status'] ?? 'all');
$filterLotId = (int)($_GET['packet_id'] ?? ($_GET['lot_id'] ?? 0));
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');

// Global Metric Totals
$statsStmt = $pdo->query("
    SELECT 
        COUNT(*) as total_lots,
        COALESCE(SUM(total_pcs), 0) as total_pcs,
        COALESCE(SUM(total_weight), 0.0) as total_weight,
        SUM(CASE WHEN status = 'pending_assort' THEN 1 ELSE 0 END) as pending_lots_count,
        COALESCE(SUM(CASE WHEN status = 'pending_assort' THEN total_pcs ELSE 0 END), 0) as pending_pcs,
        COALESCE(SUM(CASE WHEN status = 'pending_assort' THEN total_weight ELSE 0.0 END), 0.0) as pending_weight,
        SUM(CASE WHEN status = 'assorted' THEN 1 ELSE 0 END) as assorted_lots_count,
        COALESCE(SUM(CASE WHEN status = 'assorted' THEN total_pcs ELSE 0 END), 0) as assorted_pcs,
        COALESCE(SUM(CASE WHEN status = 'assorted' THEN total_weight ELSE 0.0 END), 0.0) as assorted_weight
    FROM boil_reassort_lots
");
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total_lots' => 0, 'total_pcs' => 0, 'total_weight' => 0.0,
    'pending_lots_count' => 0, 'pending_pcs' => 0, 'pending_weight' => 0.0,
    'assorted_lots_count' => 0, 'assorted_pcs' => 0, 'assorted_weight' => 0.0
];

// Query 1: Re-Assort Lots
$lotWhere = ['1=1'];
$lotParams = [];

if ($search !== '') {
    $lotWhere[] = '(brl.lot_no LIKE ? OR brl.source_kapan_codes LIKE ? OR bb.batch_no LIKE ? OR at.task_no LIKE ?)';
    $wild = '%' . $search . '%';
    $lotParams[] = $wild;
    $lotParams[] = $wild;
    $lotParams[] = $wild;
    $lotParams[] = $wild;
}

if ($statusFilter === 'pending_assort') {
    $lotWhere[] = "brl.status = 'pending_assort'";
} elseif ($statusFilter === 'assorted') {
    $lotWhere[] = "brl.status = 'assorted'";
}

if ($filterLotId > 0) {
    $lotWhere[] = 'brl.id = ?';
    $lotParams[] = $filterLotId;
}

if ($dateFrom !== '') {
    $lotWhere[] = 'brl.return_date >= ?';
    $lotParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $lotWhere[] = 'brl.return_date <= ?';
    $lotParams[] = $dateTo;
}

$lotSql = "
    SELECT brl.*,
           bb.batch_no as boil_batch_no, bb.boil_date,
           at.task_no as assort_task_no, at.assort_date, at.status as assort_task_status,
           u.full_name as created_by_name,
           (SELECT COUNT(*) FROM boil_reassort_lot_items WHERE reassort_lot_id = brl.id) as actual_item_count
    FROM boil_reassort_lots brl
    LEFT JOIN boil_batches bb ON brl.boil_batch_id = bb.id
    LEFT JOIN assort_tasks at ON brl.assort_task_id = at.id
    LEFT JOIN users u ON brl.created_by = u.id
    WHERE " . implode(' AND ', $lotWhere) . "
    ORDER BY brl.id DESC
";
$lStmt = $pdo->prepare($lotSql);
$lStmt->execute($lotParams);
$lots = $lStmt->fetchAll(PDO::FETCH_ASSOC);

// Query 2: Re-Assorted Individual Diamonds / Packets
$diaWhere = ['1=1'];
$diaParams = [];

if ($search !== '') {
    $diaWhere[] = '(brli.old_diamond_no LIKE ? OR p.packet_no LIKE ? OR p.diamond_no LIKE ? OR brl.lot_no LIKE ? OR brli.old_kapan_code LIKE ? OR bb.batch_no LIKE ?)';
    $wild = '%' . $search . '%';
    $diaParams[] = $wild;
    $diaParams[] = $wild;
    $diaParams[] = $wild;
    $diaParams[] = $wild;
    $diaParams[] = $wild;
    $diaParams[] = $wild;
}

if ($statusFilter === 'pending_assort') {
    $diaWhere[] = "brl.status = 'pending_assort'";
} elseif ($statusFilter === 'assorted') {
    $diaWhere[] = "brl.status = 'assorted'";
}

if ($filterLotId > 0) {
    $diaWhere[] = 'brli.reassort_lot_id = ?';
    $diaParams[] = $filterLotId;
}

if ($dateFrom !== '') {
    $diaWhere[] = 'brl.return_date >= ?';
    $diaParams[] = $dateFrom;
}
if ($dateTo !== '') {
    $diaWhere[] = 'brl.return_date <= ?';
    $diaParams[] = $dateTo;
}

$diaSql = "
    SELECT brli.*,
           brl.lot_no as reassort_lot_no, brl.status as lot_status, brl.return_date, brl.assort_task_id, brl.lot_rate,
           bb.batch_no as boil_batch_no,
           p.packet_no, p.diamond_no, p.current_stage, p.status as packet_status,
           COALESCE(p.expected_shape, 'Round') as shape,
           p.polish_weight, p.current_weight, p.is_reassorted,
           k.kapan_code as origin_kapan_code, k.kapan_name as origin_kapan_name,
           at.task_no as assort_task_no
    FROM boil_reassort_lot_items brli
    JOIN boil_reassort_lots brl ON brli.reassort_lot_id = brl.id
    LEFT JOIN boil_batches bb ON brli.boil_batch_id = bb.id
    LEFT JOIN packets p ON brli.packet_id = p.id
    LEFT JOIN kapans k ON brli.old_kapan_id = k.id
    LEFT JOIN assort_tasks at ON brl.assort_task_id = at.id
    WHERE " . implode(' AND ', $diaWhere) . "
    ORDER BY brli.id DESC
";
$dStmt = $pdo->prepare($diaSql);
$dStmt->execute($diaParams);
$diamonds = $dStmt->fetchAll(PDO::FETCH_ASSOC);

// Selected Lot Info if filtering by lot
$filteredLotInfo = null;
if ($filterLotId > 0) {
    foreach ($lots as $l) {
        if ((int)$l['id'] === $filterLotId) {
            $filteredLotInfo = $l;
            break;
        }
    }
    if (!$filteredLotInfo) {
        $flStmt = $pdo->prepare("SELECT * FROM boil_reassort_lots WHERE id = ?");
        $flStmt->execute([$filterLotId]);
        $filteredLotInfo = $flStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

// Prepare Lot Metadata & Diamonds grouped by Lot for Instant Modal Display
$lotMeta = [];
foreach ($lots as $l) {
    $lid = (int)$l['id'];
    $lotMeta[$lid] = [
        'id' => $lid,
        'lot_no' => (string)$l['lot_no'],
        'total_pcs' => (int)$l['total_pcs'],
        'total_weight' => format_carat((float)$l['total_weight']),
        'source_kapan_codes' => (string)($l['source_kapan_codes'] ?: '-'),
        'boil_batch_no' => (string)($l['boil_batch_no'] ?: '-'),
        'return_date' => format_date($l['return_date']),
        'status' => (string)($l['status'] ?? 'in_stock')
    ];
}

$allItemsStmt = $pdo->query("
    SELECT brli.*,
           bb.batch_no as boil_batch_no,
           p.packet_no, p.diamond_no, p.current_stage,
           COALESCE(p.expected_shape, 'Round') as shape,
           p.polish_weight, p.current_weight
    FROM boil_reassort_lot_items brli
    LEFT JOIN boil_batches bb ON brli.boil_batch_id = bb.id
    LEFT JOIN packets p ON brli.packet_id = p.id
    ORDER BY brli.id ASC
");
$allItems = $allItemsStmt->fetchAll(PDO::FETCH_ASSOC);

$itemsByLot = [];
foreach ($allItems as $it) {
    $lid = (int)$it['reassort_lot_id'];
    $dNo = !empty($it['old_diamond_no']) ? $it['old_diamond_no'] : (!empty($it['diamond_no']) ? $it['diamond_no'] : $it['packet_no']);
    $wt = (float)$it['weight'] > 0 ? (float)$it['weight'] : (float)($it['polish_weight'] ?: $it['current_weight']);
    $itemsByLot[$lid][] = [
        'id' => (int)$it['id'],
        'packet_id' => (int)$it['packet_id'],
        'diamond_no' => (string)$dNo,
        'packet_no' => (string)($it['packet_no'] ?? ''),
        'kapan_code' => (string)($it['old_kapan_code'] ?? '-'),
        'boil_batch_no' => (string)($it['boil_batch_no'] ?? '-'),
        'weight' => format_carat($wt),
        'shape' => (string)($it['shape'] ?: 'Round'),
        'created_at' => format_date($it['created_at']),
        'journey_url' => !empty($it['packet_id']) ? (BASE_URL . '/modules/process/diamond_journey.php?id=' . (int)$it['packet_id']) : '#'
    ];
}
?>

<!-- Standardized Enterprise Page Header -->
<?= render_page_header(
    'Re-Assort પેકેટ રજિસ્ટર (Re-Assort Packet Register)',
    'Boil થઈને ઓફિસ આવ્યા બાદ Re-Assort પેકેટમાં જમા થયેલા પોલિશ હીરાનું સંપૂર્ણ રજિસ્ટર',
    'recycle',
    '<a href="' . BASE_URL . '/modules/boil/index.php" class="btn btn-outline-secondary px-3 shadow-sm">' . svg_icon('fire-burner', 'me-1') . 'Boiling બેચ લિસ્ટ</a>',
    'purple'
) ?>

<!-- Top Metric Stat Cards -->
<div class="row g-2.5 mb-3">
    <div class="col-12 col-md-4">
        <?= render_stat_card(
            'કુલ Re-Assort વજન',
            format_carat((float)$stats['total_weight']),
            (int)$stats['total_pcs'] . ' Pcs',
            'પોલિશ હીરા Re-Assort સ્ટોક',
            'hero',
            null,
            '',
            'gem'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-md-4">
        <?= render_stat_card(
            'કુલ Re-Assort પેકેટ્સ',
            (string)(int)$stats['total_lots'] . ' પેકેટ',
            (int)$stats['total_pcs'] . ' હીરા',
            'બનેલા કુલ પેકેટ્સ',
            'white',
            null,
            'pill-purple',
            'layer-group'
        ) ?>
    </div>
    <div class="col-12 col-sm-6 col-md-4">
        <?= render_stat_card(
            'હાજર પેકેટ્સ (In Stock)',
            (string)(int)$stats['pending_lots_count'] . ' પેકેટ',
            format_carat((float)$stats['pending_weight']) . ' (' . (int)$stats['pending_pcs'] . ' Pcs)',
            'હાલ સ્ટોકમાં ઉપલબ્ધ પેકેટ્સ',
            'white',
            null,
            'pill-mint',
            'circle-check'
        ) ?>
    </div>
</div>

<!-- Active Lot Filter Alert Banner if filtering -->
<?php if ($filteredLotInfo): ?>
<div class="alert alert-info py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 rounded-3 border shadow-sm">
    <div class="d-flex align-items-center gap-2">
        <span class="fs-5 text-primary"><?= svg_icon('filter') ?></span>
        <div>
            <strong>ફિલ્ટર લાગુ:</strong> લોટ નંબર <span class="badge bg-primary font-mono fs-6"><?= e($filteredLotInfo['lot_no']) ?></span>
            <span class="text-muted ms-2">(<?= (int)$filteredLotInfo['total_pcs'] ?> Pcs • <?= format_carat((float)$filteredLotInfo['total_weight']) ?> • જૂની કાપન: <?= e($filteredLotInfo['source_kapan_codes'] ?: '-') ?>)</span>
        </div>
    </div>
    <a href="<?= BASE_URL ?>/modules/boil/reassort.php?tab=<?= urlencode($activeTab) ?>" class="btn btn-sm btn-outline-danger">
        <?= svg_icon('xmark', 'me-1') ?>ફિલ્ટર દૂર કરો (Show All)
    </a>
</div>
<?php endif; ?>

<!-- Filter & Search Toolbar -->
<div class="card-erp mb-3">
    <div class="card-body py-2.5 px-3">
        <form method="GET" action="<?= BASE_URL ?>/modules/boil/reassort.php" class="row g-2 align-items-center">
            <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
            <?php if ($filterLotId > 0): ?>
                <input type="hidden" name="lot_id" value="<?= $filterLotId ?>">
            <?php endif; ?>

            <div class="col-12 col-md-4">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-light text-muted border-end-0"><?= svg_icon('search', '', 14) ?></span>
                    <input type="text" name="search" class="form-control border-start-0" placeholder="લોટ નં, ડાયમંડ નં, જૂની કાપન કે Boil બેચ સર્ચ કરો..." value="<?= e($search) ?>">
                </div>
            </div>

            <div class="col-6 col-md-2">
                <select name="status" class="form-select form-select-sm">
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>બધી સ્થિતિ (All Status)</option>
                    <option value="pending_assort" <?= $statusFilter === 'pending_assort' ? 'selected' : '' ?>>ભાગ પાડવા બાકી (Pending)</option>
                    <option value="assorted" <?= $statusFilter === 'assorted' ? 'selected' : '' ?>>Assort પૂર્ણ (Completed)</option>
                </select>
            </div>

            <div class="col-6 col-md-2">
                <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>" placeholder="શરૂઆત તારીખ">
            </div>

            <div class="col-6 col-md-2">
                <input type="date" name="date_to" class="form-control form-control-sm" value="<?= e($dateTo) ?>" placeholder="અંતિમ તારીખ">
            </div>

            <div class="col-6 col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-primary flex-grow-1 fw-bold">
                    <?= svg_icon('search', 'me-1') ?>ફિલ્ટર
                </button>
                <a href="<?= BASE_URL ?>/modules/boil/reassort.php?tab=<?= urlencode($activeTab) ?>" class="btn btn-sm btn-light border" title="રીસેટ">
                    <?= svg_icon('rotate-left') ?>
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Tab Navigation Header -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills gap-1.5 p-1 bg-light rounded-pill border" style="width: fit-content;">
        <li class="nav-item">
            <a class="nav-link rounded-pill px-3.5 py-1.5 fw-bold <?= $activeTab === 'lots' ? 'active shadow-sm' : 'text-dark' ?>"
               href="<?= BASE_URL ?>/modules/boil/reassort.php?tab=lots<?= $search ? '&search=' . urlencode($search) : '' ?><?= $statusFilter !== 'all' ? '&status=' . urlencode($statusFilter) : '' ?><?= $filterLotId ? '&lot_id=' . $filterLotId : '' ?>">
                <?= svg_icon('layer-group', 'me-1.5', 14) ?>Re-Assort પેકેટ્સ (<?= count($lots) ?>)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link rounded-pill px-3.5 py-1.5 fw-bold <?= $activeTab === 'diamonds' ? 'active shadow-sm' : 'text-dark' ?>"
               href="<?= BASE_URL ?>/modules/boil/reassort.php?tab=diamonds<?= $search ? '&search=' . urlencode($search) : '' ?><?= $statusFilter !== 'all' ? '&status=' . urlencode($statusFilter) : '' ?><?= $filterLotId ? '&lot_id=' . $filterLotId : '' ?>">
                <?= svg_icon('gem', 'me-1.5', 14) ?>બધા Re-Assort થયેલા હીરા (<?= count($diamonds) ?>)
            </a>
        </li>
    </ul>

    <div class="text-muted small">
        <?php if ($activeTab === 'lots'): ?>
            કુલ <strong><?= count($lots) ?></strong> પેકેટ મળ્યા
        <?php else: ?>
            કુલ <strong><?= count($diamonds) ?></strong> Re-Assorted હીરા મળ્યા
        <?php endif; ?>
    </div>
</div>

<!-- TAB 1: RE-ASSORT LOTS LIST -->
<?php if ($activeTab === 'lots'): ?>
<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0 align-middle">
                <thead>
                    <tr>
                        <th>પેકેટ નંબર (Packet No)</th>
                        <th>ઓફિસ Return તારીખ</th>
                        <th>Boil બેચ</th>
                        <th>જૂની કાપન હિસ્ટ્રી (Old Kapan)</th>
                        <th class="text-end">હીરા નંગ &amp; વજન</th>
                        <th class="text-end">લોટ રેટ / રકમ</th>
                        <th>પેકેટ સ્થિતિ (Status)</th>
                        <th>નોંધ</th>
                        <th class="text-end">હીરાનું લિસ્ટ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($lots)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-5 text-muted">
                                <div class="py-4">
                                    <div class="text-secondary mb-2"><?= svg_icon('layer-group', '', 36) ?></div>
                                    <div class="fw-bold text-dark mb-1">કોઈ Re-Assort પેકેટ મળ્યું નથી.</div>
                                    <small class="text-muted">Boil બેચમાંથી હીરાને ઓફિસ Return કરતી વખતે 'Re-Assort પેકેટ' પસંદ કરવાથી અહીં પેકેટ બનશે.</small>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($lots as $lot): ?>
                            <tr>
                                <td>
                                    <a href="javascript:void(0)" onclick="openPacketDiamonds(<?= (int)$lot['id'] ?>)" class="text-decoration-none" title="આ પેકેટના તમામ હીરા જોવા ક્લિક કરો">
                                        <span class="badge bg-purple-subtle text-purple border font-mono fs-6 px-2.5 py-1.5 shadow-sm" style="cursor: pointer;">
                                            <?= svg_icon('layer-group', 'me-1', 13) ?><?= e($lot['lot_no']) ?>
                                            <?= svg_icon('arrow-right', 'ms-1', 10) ?>
                                        </span>
                                    </a>
                                    <small class="text-muted font-mono d-block mt-0.5">ID: #<?= (int)$lot['id'] ?> • <?= (int)$lot['total_pcs'] ?> હીરા</small>
                                </td>
                                <td>
                                    <span class="fw-semibold text-dark"><?= format_date($lot['return_date']) ?></span>
                                    <?php if (!empty($lot['created_at'])): ?>
                                        <small class="text-muted d-block" style="font-size: 0.72rem;"><?= date('H:i', strtotime($lot['created_at'])) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($lot['boil_batch_no'])): ?>
                                        <a href="<?= BASE_URL ?>/modules/boil/view.php?id=<?= (int)$lot['boil_batch_id'] ?>" class="fw-semibold text-decoration-none">
                                            <?= svg_icon('fire-burner', 'text-danger me-1', 13) ?><?= e($lot['boil_batch_no']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border font-mono">
                                        <?= e($lot['source_kapan_codes'] ?: '-') ?>
                                    </span>
                                </td>
                                <td class="text-end font-mono">
                                    <strong class="text-dark fs-6"><?= format_carat((float)$lot['total_weight']) ?></strong>
                                    <small class="text-muted d-block">(<?= (int)$lot['total_pcs'] ?> Pcs)</small>
                                </td>
                                <td class="text-end font-mono">
                                    <?php if ((float)$lot['lot_rate'] > 0): ?>
                                        <span class="text-dark fw-semibold">₹<?= number_format((float)$lot['lot_rate'], 2) ?>/Ct</span>
                                        <?php if ((float)$lot['total_lot_value'] > 0): ?>
                                            <small class="text-muted d-block">₹<?= number_format((float)$lot['total_lot_value'], 2) ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">0.00</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-success-subtle text-success border">
                                        <?= svg_icon('circle-check', 'me-1', 11) ?>પેકેટ સ્ટોકમાં (In Stock)
                                    </span>
                                </td>
                                <td class="small text-muted" style="max-width: 180px;">
                                    <?= e($lot['notes'] ?: '-') ?>
                                </td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-sm btn-primary fw-bold text-nowrap shadow-sm" onclick="openPacketDiamonds(<?= (int)$lot['id'] ?>)">
                                        <?= svg_icon('gem', 'me-1') ?>હીરા જુઓ (<?= (int)$lot['total_pcs'] ?>)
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

<!-- TAB 2: RE-ASSORTED DIAMONDS / PACKETS LIST -->
<?php else: ?>
<div class="card-erp">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0 align-middle">
                <thead>
                    <tr>
                        <th>ડાયમંડ નં. / પેકેટ નં.</th>
                        <th>નવો Re-Assort લોટ</th>
                        <th>મૂળ કાપન (Old Kapan)</th>
                        <th>Boil બેચ</th>
                        <th class="text-end">Polish વજન</th>
                        <th>શેપ (Shape)</th>
                        <th>Return તારીખ</th>
                        <th>હાલની સ્થિતિ</th>
                        <th class="text-end">ઇતિહાસ / એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($diamonds)): ?>
                        <tr>
                            <td colspan="9" class="text-center py-5 text-muted">
                                <div class="py-4">
                                    <div class="text-secondary mb-2"><?= svg_icon('gem', '', 36) ?></div>
                                    <div class="fw-bold text-dark mb-1">કોઈ Re-Assorted પેકેટ મળ્યું નથી.</div>
                                    <small class="text-muted">Boil બેચમાંથી હીરા Re-Assort થયા પછી તમામ પેકેટ્સ અહીં લિસ્ટ થશે.</small>
                                </div>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($diamonds as $dia):
                            $dNo = !empty($dia['old_diamond_no']) ? $dia['old_diamond_no'] : (!empty($dia['diamond_no']) ? $dia['diamond_no'] : $dia['packet_no']);
                            $wt = (float)$dia['weight'] > 0 ? (float)$dia['weight'] : (float)($dia['polish_weight'] ?: $dia['current_weight']);
                        ?>
                            <tr>
                                <td>
                                    <div class="fw-bold text-primary font-mono fs-6"><?= e($dNo) ?></div>
                                    <?php if (!empty($dia['packet_no']) && $dia['packet_no'] !== $dNo): ?>
                                        <small class="text-muted font-mono">Pkt: <?= e($dia['packet_no']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="<?= BASE_URL ?>/modules/boil/reassort.php?tab=lots&lot_id=<?= (int)$dia['reassort_lot_id'] ?>"
                                       class="badge bg-purple-subtle text-purple border font-mono fs-6 text-decoration-none px-2 py-1">
                                        <?= e($dia['reassort_lot_no']) ?>
                                    </a>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border font-mono">
                                        <?= e($dia['old_kapan_code'] ?: ($dia['origin_kapan_code'] ?: '-')) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($dia['boil_batch_no'])): ?>
                                        <a href="<?= BASE_URL ?>/modules/boil/view.php?id=<?= (int)$dia['boil_batch_id'] ?>" class="text-decoration-none small fw-semibold">
                                            <?= svg_icon('fire-burner', 'text-danger me-1', 12) ?><?= e($dia['boil_batch_no']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end font-mono">
                                    <strong class="text-dark fs-6"><?= format_carat($wt) ?></strong>
                                </td>
                                <td>
                                    <span class="badge bg-light text-secondary border font-mono">
                                        <?= e($dia['shape'] ?: 'Round') ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="small fw-semibold text-dark"><?= format_date($dia['return_date']) ?></span>
                                </td>
                                <td>
                                    <span class="badge bg-success-subtle text-success border">
                                        <?= svg_icon('circle-check', 'me-1', 11) ?>Re-Assort સ્ટોકમાં
                                    </span>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <button type="button" class="btn btn-sm btn-outline-purple text-nowrap"
                                                onclick="openPacketDiamonds(<?= (int)$dia['reassort_lot_id'] ?>)"
                                                title="પેકેટના બધા હીરા જુઓ">
                                            <?= svg_icon('layer-group', 'me-1') ?>પેકેટ જુઓ
                                        </button>
                                        <?php if (!empty($dia['packet_id'])): ?>
                                            <a href="<?= BASE_URL ?>/modules/process/diamond_journey.php?id=<?= (int)$dia['packet_id'] ?>"
                                               class="btn btn-sm btn-outline-secondary text-nowrap"
                                               title="ડાયમંડ જર્ની / ઇતિહાસ">
                                                <?= svg_icon('clock-rotate-left', 'me-1') ?>ઇતિહાસ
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
    </div>
</div>
<?php endif; ?>

<!-- ================= MODAL: PACKET DIAMONDS LIST ================= -->
<div class="modal fade" id="packetDiamondsModal" tabindex="-1" aria-labelledby="packetDiamondsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content shadow-lg border-0 rounded-4">
            <div class="modal-header border-bottom py-3 px-4 bg-light">
                <div class="d-flex align-items-center gap-2">
                    <span class="d-flex align-items-center justify-content-center p-2 rounded-3 bg-purple-subtle text-purple fs-5">
                        <?= svg_icon('layer-group') ?>
                    </span>
                    <div>
                        <h5 class="modal-title fw-bold text-dark mb-0" id="packetDiamondsModalLabel">
                            પેકેટ: <span id="modalPacketNo" class="font-mono text-primary"></span> — હીરાનું લિસ્ટ
                        </h5>
                        <small class="text-muted">આ પેકેટમાં રહેલા તમામ હીરા / પેકેટ્સની સંપૂર્ણ વિગત</small>
                    </div>
                </div>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            
            <div class="modal-body p-4">
                <!-- Meta stats bar inside modal -->
                <div class="row g-2 mb-3 p-3 bg-light rounded-3 border align-items-center">
                    <div class="col-6 col-md-3">
                        <small class="text-muted d-block">કુલ હીરા (Diamonds)</small>
                        <strong class="fs-6 font-mono text-dark" id="modalPacketPcs">-</strong>
                    </div>
                    <div class="col-6 col-md-3">
                        <small class="text-muted d-block">કુલ વજન (Carats)</small>
                        <strong class="fs-6 font-mono text-primary" id="modalPacketWt">-</strong>
                    </div>
                    <div class="col-6 col-md-3">
                        <small class="text-muted d-block">જૂની કાપન (Old Kapan)</small>
                        <span class="badge bg-light text-dark border font-mono" id="modalPacketKapan">-</span>
                    </div>
                    <div class="col-6 col-md-3">
                        <small class="text-muted d-block">Boil બેચ / તારીખ</small>
                        <span class="small fw-semibold text-dark font-mono" id="modalPacketBoil">-</span>
                    </div>
                </div>

                <!-- Diamonds table -->
                <div class="table-responsive rounded-3 border">
                    <table class="table table-diamond table-hover mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 45px;">#</th>
                                <th>ડાયમંડ નં. / પેકેટ નં.</th>
                                <th>જૂની કાપન</th>
                                <th>Boil બેચ</th>
                                <th class="text-end">Polish વજન</th>
                                <th>શેપ (Shape)</th>
                                <th>તારીખ</th>
                                <th class="text-end">ઇતિહાસ</th>
                            </tr>
                        </thead>
                        <tbody id="modalDiamondsBody">
                            <!-- Populated dynamically via JS -->
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="modal-footer border-top py-2.5 px-4 bg-light d-flex justify-content-end align-items-center">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">બંધ કરો</button>
            </div>
        </div>
    </div>
</div>

<script>
const packetMetaData = <?= json_encode($lotMeta, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const packetDiamondsData = <?= json_encode($itemsByLot, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function openPacketDiamonds(lotId) {
    var meta = packetMetaData[lotId];
    if (!meta) return;

    document.getElementById('modalPacketNo').textContent = meta.lot_no;
    document.getElementById('modalPacketPcs').textContent = meta.total_pcs + ' Pcs';
    document.getElementById('modalPacketWt').textContent = meta.total_weight;
    document.getElementById('modalPacketKapan').textContent = meta.source_kapan_codes;
    document.getElementById('modalPacketBoil').textContent = meta.boil_batch_no + ' (' + meta.return_date + ')';

    var tbody = document.getElementById('modalDiamondsBody');
    tbody.innerHTML = '';

    var items = packetDiamondsData[lotId] || [];
    if (items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="8" class="text-center py-4 text-muted">આ પેકેટમાં કોઈ હીરા મળ્યા નથી.</td></tr>';
    } else {
        items.forEach(function(it, idx) {
            var tr = document.createElement('tr');
            var pktExtra = (it.packet_no && it.packet_no !== it.diamond_no)
                ? '<small class="text-muted font-mono d-block">Pkt: ' + escapeHtml(it.packet_no) + '</small>'
                : '';
            tr.innerHTML = `
                <td class="text-muted font-mono small">${idx + 1}</td>
                <td>
                    <strong class="font-mono text-primary fs-6">${escapeHtml(it.diamond_no)}</strong>
                    ${pktExtra}
                </td>
                <td><span class="badge bg-light text-dark border font-mono">${escapeHtml(it.kapan_code)}</span></td>
                <td><span class="small font-mono fw-semibold">${escapeHtml(it.boil_batch_no)}</span></td>
                <td class="text-end font-mono fw-bold fs-6">${escapeHtml(it.weight)}</td>
                <td><span class="badge bg-light text-secondary border font-mono">${escapeHtml(it.shape)}</span></td>
                <td><span class="small text-muted font-mono">${escapeHtml(it.created_at)}</span></td>
                <td class="text-end">
                    <a href="${it.journey_url}" class="btn btn-sm btn-outline-secondary" title="ઇતિહાસ જુઓ">
                        <?= svg_icon('clock-rotate-left', 'me-1', 12) ?>ઇતિહાસ
                    </a>
                </td>
            `;
            tbody.appendChild(tr);
        });
    }

    var modalEl = document.getElementById('packetDiamondsModal');
    if (modalEl && typeof bootstrap !== 'undefined') {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

document.addEventListener('DOMContentLoaded', function() {
    var initialLotId = <?= $filterLotId > 0 ? $filterLotId : '0' ?>;
    if (initialLotId > 0 && packetMetaData[initialLotId]) {
        openPacketDiamonds(initialLotId);
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
