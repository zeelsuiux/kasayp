<?php
/**
 * Boil Batch Details, Office Return & Send to Re-Assort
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
ensure_boil_reassort_columns();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    set_flash('error', 'અમાન્ય Boil બેચ ID.');
    header('Location: ' . BASE_URL . '/modules/boil/index.php');
    exit;
}

$bStmt = $pdo->prepare("
    SELECT b.*, u.full_name as created_by_name
    FROM boil_batches b
    LEFT JOIN users u ON b.created_by = u.id
    WHERE b.id = ?
");
$bStmt->execute([$id]);
$batch = $bStmt->fetch(PDO::FETCH_ASSOC);

if (!$batch) {
    set_flash('error', 'Boil બેચ મળ્યો નથી.');
    header('Location: ' . BASE_URL . '/modules/boil/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validate_csrf();

    $action = trim($_POST['action'] ?? '');
    $selectedIds = array_values(array_unique(array_filter(array_map('intval', $_POST['packet_ids'] ?? []), fn($v) => $v > 0)));
    $returnDate = trim($_POST['return_date'] ?? date('Y-m-d'));
    if ($returnDate === '') {
        $returnDate = date('Y-m-d');
    }
    $notes = trim($_POST['notes'] ?? '');

    if (empty($selectedIds)) {
        set_flash('error', 'કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.');
        header('Location: ' . BASE_URL . '/modules/boil/view.php?id=' . $id);
        exit;
    }

    try {
        $pdo->beginTransaction();
        if ($action === 'to_polish_stock') {
            $colorTag = trim($_POST['color_tag'] ?? 'WHITE');
            $lotMode = trim($_POST['lot_mode'] ?? 'new');
            $targetStockId = !empty($_POST['target_polish_stock_id']) ? (int)$_POST['target_polish_stock_id'] : null;
            $newLotNo = trim($_POST['new_lot_no'] ?? '');
            $visionaryPrice = max(0.0, (float)($_POST['visionary_price'] ?? 0));
            $salePricePerCt = max(0.0, (float)($_POST['sale_price_per_carat'] ?? 0));

            $res = process_boil_return_to_polish_stock(
                $id,
                $selectedIds,
                $returnDate,
                $notes,
                $user['id'] ?? null,
                $colorTag,
                $lotMode,
                $targetStockId,
                $newLotNo,
                $visionaryPrice,
                $salePricePerCt
            );
            $pdo->commit();
            log_activity('Boil Return to Polish Stock', 'Production', $id, "Boil batch {$batch['batch_no']}: {$res['count']} pcs ({$res['weight']} ct) moved to Polish Stock Parcel {$res['lot_no']}");
            $viewStockUrl = BASE_URL . '/modules/polish/index.php?section=parcel&tab=parcel_stock';
            set_flash('success', "{$res['count']} પેકેટ્સ (" . format_carat($res['weight']) . ") Polish Stock Parcel લોટ '{$res['lot_no']}' (" . e($res['color_tag'] ?? $colorTag) . ") માં સફળતાપૂર્વક જમા કરાયા. <a href='{$viewStockUrl}' class='fw-bold text-decoration-underline text-white ms-1'>Polish Parcel સ્ટોક જુઓ &rarr;</a>");
            header('Location: ' . BASE_URL . '/modules/boil/view.php?id=' . $id);
            exit;
        } elseif ($action === 'to_reassort') {
            $packetMode = trim($_POST['packet_mode'] ?? 'new');
            $targetLotId = ($packetMode === 'existing') ? (int)($_POST['target_lot_id'] ?? 0) : null;
            $lotNo = trim($_POST['lot_no'] ?? '');
            $lotRate = max(0.0, (float)($_POST['lot_rate'] ?? 0));

            $res = process_boil_return_to_reassort($id, $selectedIds, $lotNo, $returnDate, $notes, $user['id'] ?? null, $lotRate, $targetLotId);
            $pdo->commit();

            if (!empty($res['is_existing'])) {
                $msg = "{$res['pcs']} પેકેટ્સ (" . format_carat($res['weight']) . ") હાલના Re-Assort પેકેટ '{$res['lot_no']}' માં સફળતાપૂર્વક ઉમેરાયા.";
            } else {
                $msg = "નવું Re-Assort પેકેટ '{$res['lot_no']}' બન્યું અને {$res['pcs']} પેકેટ્સ (" . format_carat($res['weight']) . ") જૂની કાપનમાંથી નીકળી પેકેટમાં જમા થયા.";
            }
            log_activity('Boil Return -> Re-Assort', 'Production', $id, "Boil batch {$batch['batch_no']}: {$res['pcs']} pcs ({$res['weight']} ct) returned to Re-Assort Packet {$res['lot_no']}");
            set_flash('success', $msg);
            header('Location: ' . BASE_URL . '/modules/boil/view.php?id=' . $id);
            exit;
        } else {
            $pdo->rollBack();
            set_flash('error', 'અમાન્ય એક્શન.');
        }
    } catch (\Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('error', 'પ્રોસેસ કરવામાં ક્ષતિ: ' . $ex->getMessage());
    }
}

// Refresh batch & packets
$bStmt->execute([$id]);
$batch = $bStmt->fetch(PDO::FETCH_ASSOC);

$pStmt = $pdo->prepare("
    SELECT p.*, k.kapan_code, k.kapan_name,
           ps.status as ps_status, ps.packet_no as ps_packet_no,
           brli.reassort_lot_id as item_lot_id, brl.lot_no as item_lot_no, brl.assort_task_id as item_assort_task_id, brl.status as item_lot_status
    FROM packets p
    JOIN kapans k ON p.kapan_id = k.id
    LEFT JOIN polish_stocks ps ON p.polish_stock_id = ps.id
    LEFT JOIN boil_reassort_lot_items brli ON brli.packet_id = p.id AND brli.boil_batch_id = ?
    LEFT JOIN boil_reassort_lots brl ON brl.id = COALESCE(p.reassort_lot_id, brli.reassort_lot_id)
    WHERE p.boil_batch_id = ? OR brli.boil_batch_id = ?
    ORDER BY p.id ASC
");
$pStmt->execute([$id, $id, $id]);
$packets = $pStmt->fetchAll(PDO::FETCH_ASSOC);

$lotsStmt = $pdo->prepare("
    SELECT brl.*, at.task_no as assort_task_no
    FROM boil_reassort_lots brl
    LEFT JOIN assort_tasks at ON brl.assort_task_id = at.id
    WHERE brl.boil_batch_id = ?
    ORDER BY brl.id DESC
");
$lotsStmt->execute([$id]);
$reassortLots = $lotsStmt->fetchAll(PDO::FETCH_ASSOC);

$defaultLotNo = generate_next_reassort_lot_no();

$openReassortLots = $pdo->query("
    SELECT id, lot_no, total_pcs, total_weight, return_date, source_kapan_codes
    FROM boil_reassort_lots
    WHERE status = 'pending_assort'
    ORDER BY id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Polish Color Tags from Settings (master_color_tags)
$polishColorTags = get_master_color_tags('polish', true);
if (empty($polishColorTags)) {
    $polishColorTags = [
        ['tag_name' => 'WHITE', 'color_hex' => '#f8fafc', 'description' => 'Clean White Diamond Parcels'],
        ['tag_name' => 'LB',    'color_hex' => '#e2e8f0', 'description' => 'Light Brown Parcels'],
        ['tag_name' => 'LC',    'color_hex' => '#cbd5e1', 'description' => 'Light Color / Light Cognac Parcels'],
        ['tag_name' => 'TTL',   'color_hex' => '#fef9c3', 'description' => 'Top Top Light Parcels'],
        ['tag_name' => 'TTLB',  'color_hex' => '#fed7aa', 'description' => 'Top Top Light Brown Parcels'],
        ['tag_name' => 'FANCY', 'color_hex' => '#fed7aa', 'description' => 'Fancy Mix Parcels'],
    ];
}

// Existing Polish Parcel Stock lots for selection
$existingPolishLots = $pdo->query("
    SELECT id, packet_no, color_tag, color_description, total_pcs, total_weight, available_pcs, available_weight,
           visionary_price, total_visionary_price, sale_price_per_carat, cost_per_carat
    FROM polish_stocks
    WHERE stock_type = 'parcel' AND status != 'sold' AND (available_pcs > 0 OR available_weight > 0)
    ORDER BY id DESC
")->fetchAll(PDO::FETCH_ASSOC);

// Next lot numbers per color tag
$nextLotNosByTag = [];
foreach ($polishColorTags as $pct) {
    $tTag = (string)$pct['tag_name'];
    $nextLotNosByTag[$tTag] = generate_next_polish_parcel_lot_no($tTag);
}

$eligibleCount = 0;
$inBoilCount = 0;
$polishReadyCount = 0;
$reassortedCount = 0;
foreach ($packets as $pkt) {
    $isRea = !empty($pkt['is_reassorted']) || ($pkt['status'] ?? '') === 'reassorted';
    $isSold = ($pkt['status'] ?? '') === 'sold' || ($pkt['ps_status'] ?? '') === 'sold';
    $isOnJangad = ($pkt['diamond_status'] ?? '') === 'assigned_to_jangad' || in_array(($pkt['ps_status'] ?? ''), ['on_jangad', 'partially_on_jangad'], true);
    if ($isRea) {
        $reassortedCount++;
    } else {
        if (($pkt['current_stage'] ?? '') === 'boil') {
            $inBoilCount++;
        } else {
            $polishReadyCount++;
        }
        if (!$isSold && !$isOnJangad) {
            $eligibleCount++;
        }
    }
}

$pageTitle = 'Boil બેચ વિગત & ઓફિસ Return: ' . $batch['batch_no'];
require_once __DIR__ . '/../../includes/header.php';
?>

<?= render_page_header(
    'Boil બેચ: ' . $batch['batch_no'],
    'તારીખ: ' . format_date($batch['boil_date']) . ' • કુલ: ' . (int)$batch['total_pcs'] . ' Pcs (' . format_carat($batch['total_weight']) . ')',
    'fire-burner',
    '<div class="d-flex gap-2">
        <a href="' . BASE_URL . '/modules/boil/reassort.php" class="btn btn-outline-purple btn-sm">' . svg_icon('recycle', 'me-1') . 'Re-Assort લિસ્ટ</a>
        <a href="' . BASE_URL . '/modules/assort/index.php" class="btn btn-outline-primary btn-sm">' . svg_icon('layer-group', 'me-1') . 'Assort રજિસ્ટર</a>
        <a href="' . BASE_URL . '/modules/boil/index.php" class="btn btn-outline-secondary btn-sm">' . svg_icon('arrow-left', 'me-1') . 'બોઈલ લિસ્ટ</a>
    </div>',
    'rose'
) ?>

<!-- Summary Cards -->
<div class="row g-2.5 mb-4">
    <div class="col-6 col-md-3">
        <div class="erp-form-card p-3">
            <small class="text-muted d-block">કુલ Boil બેચ</small>
            <strong class="fs-5 text-dark font-mono"><?= (int)$batch['total_pcs'] ?> Pcs</strong>
            <div class="small text-muted font-mono"><?= format_carat($batch['total_weight']) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="erp-form-card p-3">
            <small class="text-muted d-block">Boil ચાલુ (Pending Return)</small>
            <strong class="fs-5 text-warning-emphasis font-mono"><?= $inBoilCount ?> Pcs</strong>
            <div class="small text-muted">ઓફિસ પરત બાકી</div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="erp-form-card p-3">
            <small class="text-muted d-block">Polish Stock માં</small>
            <strong class="fs-5 text-success font-mono"><?= $polishReadyCount ?> Pcs</strong>
            <div class="small text-muted font-mono"><?= format_carat($batch['polish_weight'] ?? 0) ?></div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="erp-form-card p-3">
            <small class="text-muted d-block">Re-Assort થયેલ (નવા લોટ)</small>
            <strong class="fs-5 text-primary font-mono"><?= $reassortedCount ?> Pcs</strong>
            <div class="small text-muted font-mono"><?= format_carat($batch['reassort_weight'] ?? 0) ?></div>
        </div>
    </div>
</div>

<?php if (!empty($reassortLots)): ?>
<!-- Re-Assort Lots Created From This Boil Batch -->
<div class="erp-form-card mb-4">
    <div class="erp-card-header bg-white py-3 px-3">
        <h6 class="header-title mb-0">
            <span class="header-icon icon-purple"><?= svg_icon('layer-group') ?></span>
            આ Boil બેચમાંથી Re-Assort થયેલા પેકેટ્સ (Re-Assort Packets)
        </h6>
    </div>
    <div class="erp-card-body p-0">
        <div class="table-responsive">
            <table class="table table-diamond mb-0 align-middle">
                <thead>
                    <tr>
                        <th>પેકેટ નંબર (Packet No)</th>
                        <th>ઓફિસ Return તારીખ</th>
                        <th>જૂની કાપન (Old Kapan History)</th>
                        <th>નંગ &amp; વજન</th>
                        <th>સ્થિતિ</th>
                        <th class="text-end">એક્શન</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($reassortLots as $lot): ?>
                        <tr>
                            <td><strong class="font-mono text-primary fs-6"><?= e($lot['lot_no']) ?></strong></td>
                            <td><?= format_date($lot['return_date']) ?></td>
                            <td><span class="badge bg-light text-dark border font-mono"><?= e($lot['source_kapan_codes'] ?: '-') ?></span></td>
                            <td class="font-mono"><strong><?= format_carat($lot['total_weight']) ?></strong> <small class="text-muted">(<?= (int)$lot['total_pcs'] ?> Pcs)</small></td>
                            <td>
                                <span class="badge bg-success-subtle text-success border">
                                    <?= svg_icon('circle-check', 'me-1', 11) ?>Re-Assort પેકેટ સ્ટોકમાં
                                </span>
                            </td>
                            <td class="text-end">
                                <a href="<?= BASE_URL ?>/modules/boil/reassort.php?packet_id=<?= (int)$lot['id'] ?>" class="btn btn-sm btn-primary fw-bold shadow-sm">
                                    <?= svg_icon('gem', 'me-1') ?>પેકેટના હીરા જુઓ (<?= (int)$lot['total_pcs'] ?>) &rarr;
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Packets Form for Office Return -> Polish Stock OR Re-Assort -->
<form method="POST" action="<?= BASE_URL ?>/modules/boil/view.php?id=<?= $id ?>" id="boilReturnForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" id="hidden_action" value="">
    <input type="hidden" name="color_tag" id="hidden_color_tag" value="WHITE">
    <input type="hidden" name="lot_mode" id="hidden_lot_mode" value="new">
    <input type="hidden" name="target_polish_stock_id" id="hidden_target_polish_stock_id" value="">
    <input type="hidden" name="new_lot_no" id="hidden_new_lot_no" value="">
    <input type="hidden" name="visionary_price" id="hidden_visionary_price" value="">
    <input type="hidden" name="sale_price_per_carat" id="hidden_sale_price_per_carat" value="">

    <div class="erp-form-card mb-4">
        <div class="erp-card-header bg-white py-3 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="header-title mb-0">
                    <span class="header-icon icon-rose"><?= svg_icon('gem') ?></span>
                    બેચના હીરા / પેકેટ્સ (Select Packets for Office Return / Re-Assort)
                </h6>
                <small class="text-muted">Boil થઈને ઓફિસ પર આવ્યા બાદ અહીંથી હીરાને Polish Stock માં જમા કરી અથવા નવો લોટ નંબર આપી ફરીથી Assort માં મોકલી શકાય છે.</small>
            </div>
            <?php if ($eligibleCount > 0): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleAllEligible()">બધા પસંદ / અનસિલેક્ટ કરો</button>
            <?php endif; ?>
        </div>
        <div class="erp-card-body p-0">
            <div class="table-responsive">
                <table class="table table-diamond mb-0 align-middle">
                    <thead>
                        <tr>
                            <th style="width: 45px;">
                                <input type="checkbox" id="selectAllElig" class="form-check-input" onclick="document.querySelectorAll('.elig-pkt-check').forEach(c => { if(!c.disabled) c.checked = this.checked; })">
                            </th>
                            <th>ડાયમંડ નં.</th>
                            <th>જૂની કાપન (Old Kapan)</th>
                            <th>શેપ</th>
                            <th class="text-end">Polish વજન</th>
                            <th>હાલની સ્થિતિ (Status)</th>
                            <th>Re-Assort લોટ / ટ્રેક</th>
                            <th class="text-end">ઇતિહાસ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($packets)): ?>
                            <tr><td colspan="8" class="text-center py-4 text-muted">આ બેચમાં કોઈ પેકેટ મળ્યું નથી.</td></tr>
                        <?php else: ?>
                            <?php foreach ($packets as $pkt):
                                $dNo = !empty($pkt['diamond_no']) ? $pkt['diamond_no'] : $pkt['packet_no'];
                                $wt = (float)$pkt['polish_weight'] > 0 ? (float)$pkt['polish_weight'] : (float)($pkt['current_weight'] ?: $pkt['weight']);
                                $isRea = !empty($pkt['is_reassorted']) || ($pkt['status'] ?? '') === 'reassorted';
                                $isSold = ($pkt['status'] ?? '') === 'sold' || ($pkt['ps_status'] ?? '') === 'sold';
                                $isOnJangad = ($pkt['diamond_status'] ?? '') === 'assigned_to_jangad' || in_array(($pkt['ps_status'] ?? ''), ['on_jangad', 'partially_on_jangad'], true);
                                $canSelect = !$isRea && !$isSold && !$isOnJangad;
                            ?>
                                <tr class="<?= $isRea ? 'table-light' : '' ?>">
                                    <td>
                                        <input type="checkbox" name="packet_ids[]" value="<?= (int)$pkt['id'] ?>"
                                               class="form-check-input elig-pkt-check"
                                               data-weight="<?= $wt ?>"
                                               data-diamond="<?= e($dNo) ?>"
                                               <?= $canSelect ? (($pkt['current_stage'] === 'boil') ? 'checked' : '') : 'disabled' ?>>
                                    </td>
                                    <td>
                                        <strong class="font-mono text-dark"><?= e($dNo) ?></strong>
                                        <small class="text-muted d-block font-mono"><?= e($pkt['barcode']) ?></small>
                                    </td>
                                    <td>
                                        <a href="<?= BASE_URL ?>/modules/kapan/view.php?id=<?= (int)$pkt['kapan_id'] ?>" class="badge bg-light text-dark border text-decoration-none font-mono">
                                            <?= e($pkt['kapan_code']) ?> — <?= e($pkt['kapan_name']) ?>
                                        </a>
                                    </td>
                                    <td><?= e($pkt['expected_shape'] ?? 'Round') ?></td>
                                    <td class="text-end"><strong class="font-mono text-success"><?= format_carat($wt) ?></strong></td>
                                    <td>
                                        <?php if ($isRea): ?>
                                            <span class="badge bg-primary-subtle text-primary border">જૂની કાપનમાંથી નીકળી Re-Assort થયેલ</span>
                                        <?php elseif ($isSold): ?>
                                            <span class="badge bg-dark-subtle text-dark border">વેચાઈ ગયેલ (Sold)</span>
                                        <?php elseif ($isOnJangad): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border">સેલ્સ જાંગડ પર</span>
                                        <?php elseif (($pkt['current_stage'] ?? '') === 'boil'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border">Boil ચાલુ (ઓફિસ Return બાકી)</span>
                                        <?php else: ?>
                                            <span class="badge bg-success-subtle text-success border">Polish Stock (<?= e($pkt['ps_packet_no'] ?? 'Ready') ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isRea && !empty($pkt['item_lot_no'])): ?>
                                            <a href="<?= BASE_URL ?>/modules/boil/reassort.php?packet_id=<?= (int)$pkt['item_lot_id'] ?>"
                                               class="badge bg-purple-subtle text-purple border font-mono fs-6 text-decoration-none shadow-2xs"
                                               title="આ Re-Assort પેકેટ જુઓ">
                                                <?= svg_icon('layer-group', 'me-1', 11) ?><?= e($pkt['item_lot_no']) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted small">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <a href="<?= BASE_URL ?>/modules/process/diamond_journey.php?id=<?= (int)$pkt['id'] ?>" class="btn btn-sm btn-outline-secondary" title="ડાયમંડ જર્ની / ઇતિહાસ">
                                            <?= svg_icon('clock-rotate-left', 'me-1') ?>ઇતિહાસ
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($eligibleCount > 0): ?>
    <!-- Office Return Action Terminal -->
    <div class="erp-form-card mb-4">
        <div class="erp-card-header bg-white py-3 px-3">
            <h6 class="header-title mb-0">
                <span class="header-icon icon-emerald"><?= svg_icon('arrows-rotate') ?></span>
                ઓફિસ Return એક્શન — Polish Stock અથવા Re-Assort પેકેટ
            </h6>
        </div>
        <div class="erp-card-body">
            <div class="row g-3 mb-3">
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted">ઓફિસ Return તારીખ *</label>
                    <input type="date" name="return_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="col-md-5">
                    <label class="form-label small fw-bold text-dark d-flex align-items-center justify-content-between mb-1">
                        <span>Re-Assort પેકેટ પસંદગી (Select Packet) *</span>
                        <span class="badge bg-purple-subtle text-purple border">પેકેટ ઓપ્શન</span>
                    </label>

                    <div class="d-flex align-items-center gap-3 mb-2">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="radio" name="packet_mode" id="pktModeNew" value="new" checked onchange="togglePacketMode()">
                            <label class="form-check-label small fw-semibold cursor-pointer" for="pktModeNew">નવું પેકેટ બનાવો</label>
                        </div>
                        <?php if (!empty($openReassortLots)): ?>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="radio" name="packet_mode" id="pktModeExisting" value="existing" onchange="togglePacketMode()">
                            <label class="form-check-label small fw-semibold cursor-pointer" for="pktModeExisting">હાલના પેકેટમાં ઉમેરો (<?= count($openReassortLots) ?> ઉપલબ્ધ)</label>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- New Packet input -->
                    <div id="newPacketWrap">
                        <input type="text" name="lot_no" id="lotNoInput" class="form-control fw-bold font-mono" value="<?= e($defaultLotNo) ?>" placeholder="દા.ત. LOT-2026-0002 અથવા PKT-01">
                        <small class="text-muted d-block mt-1" style="font-size: 0.73rem;">નવા પેકેટનો નંબર અહીં દર્શાવેલ છે અથવા તમારી જરૂર મુજબ બદલી શકો છો.</small>
                    </div>

                    <!-- Existing Packet select -->
                    <?php if (!empty($openReassortLots)): ?>
                    <div id="existingPacketWrap" style="display: none;">
                        <select name="target_lot_id" id="targetLotSelect" class="form-select fw-bold font-mono">
                            <?php foreach ($openReassortLots as $ol): ?>
                                <option value="<?= (int)$ol['id'] ?>">
                                    <?= e($ol['lot_no']) ?> — <?= (int)$ol['total_pcs'] ?> Pcs (<?= format_carat((float)$ol['total_weight']) ?>) • જૂની કાપન: <?= e($ol['source_kapan_codes'] ?: '-') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted d-block mt-1" style="font-size: 0.73rem;">જે ખુલ્લા પેકેટમાં આ હીરા ઉમેરવા હોય તે પેકેટ પસંદ કરો.</small>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-dark">પેકેટ રેટ ₹/Ct (Optional)</label>
                    <input type="number" step="0.01" min="0" name="lot_rate" class="form-control fw-bold font-mono" placeholder="0.00">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-bold text-muted">નોંધ (Notes)</label>
                    <input type="text" name="notes" class="form-control" placeholder="રીટર્ન નોંધ / કારણ...">
                </div>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-3 border-top">
                <div class="text-muted small">
                    <span class="badge bg-light text-secondary border font-mono">Boil Return</span>
                    હીરા ઓફિસ Return થઈ પેકેટમાં જમા થશે. (Re-Assort લિસ્ટમાં પેકેટ મુજબ જોઈ શકાશે)
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($inBoilCount > 0): ?>
                        <button type="button" class="btn btn-success px-4 fw-bold shadow-sm"
                                onclick="openPolishStockReassortModal(event);">
                            <?= svg_icon('gem', 'me-1') ?>પસંદ કરેલ &rarr; Polish Stock માં જમા કરો (Re-Assort)
                        </button>
                    <?php endif; ?>
                    <button type="submit" name="action" value="to_reassort" class="btn btn-primary px-4 fw-bold shadow-sm"
                            onclick="return submitReassort(event);">
                        <?= svg_icon('recycle', 'me-1') ?>Boil Return &rarr; Re-Assort પેકેટમાં જમા કરો
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</form>

<!-- Modal: Polish Stock Re-Assort (Color Tag & Lot Selection) -->
<div class="modal fade" id="modalPolishStockReassort" tabindex="-1" aria-labelledby="modalPolishStockReassortLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" style="max-width: 840px;">
        <div class="modal-content shadow-lg border-0 rounded-4 overflow-hidden">
            
            <div class="modal-header px-4 py-3 border-bottom bg-white">
                <div class="d-flex align-items-center gap-2.5">
                    <div class="kpi-icon-tile kpi-icon-green" style="width: 36px; height: 36px; border-radius: 10px;">
                        <?= svg_icon('gem', '', 18) ?>
                    </div>
                    <div>
                        <h6 class="modal-title fw-bold mb-0 text-dark" id="modalPolishStockReassortLabel">Polish Stock Re-Assort (કલર ટેગ &amp; લોટ પસંદગી)</h6>
                        <small class="text-muted">પસંદ કરેલા હીરા Polish Stock (Parcel) માં કયા કલર ટેગ અને કયા લોટમાં ઉમેરવા છે તે પસંદ કરો.</small>
                    </div>
                </div>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-4 bg-white">
                <!-- 1. Color Tag Selection from Settings -->
                <div class="mb-4">
                    <label class="form-label small fw-bold text-dark d-flex align-items-center justify-content-between mb-2">
                        <span>1. Polish કલર ટેગ પસંદ કરો (Color Tag from Settings) *</span>
                        <span class="badge bg-primary text-white border font-mono px-2.5 py-1" id="psr_selected_tag_badge">WHITE</span>
                    </label>
                    <div class="d-flex flex-wrap gap-2" id="psr_color_tag_pills">
                        <?php foreach ($polishColorTags as $idx => $ct): 
                            $tagName = e((string)$ct['tag_name']);
                            $isFirst = ($idx === 0);
                        ?>
                            <button type="button" 
                                    class="btn psr-tag-btn <?= $isFirst ? 'btn-primary active text-white fw-bold shadow-xs' : 'btn-outline-secondary' ?> px-3 py-2 text-start rounded-3"
                                    data-tag="<?= $tagName ?>"
                                    data-desc="<?= e((string)($ct['description'] ?? '')) ?>"
                                    onclick="psrSelectColorTag('<?= $tagName ?>', this)">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="rounded-circle border" style="width: 12px; height: 12px; background: <?= e((string)($ct['color_hex'] ?: '#cbd5e1')) ?>; display: inline-block;"></span>
                                    <span class="font-mono fw-bold"><?= $tagName ?></span>
                                </div>
                                <?php if (!empty($ct['description'])): ?>
                                    <div class="small opacity-75 mt-0.5" style="font-size: 0.72rem;"><?= e((string)$ct['description']) ?></div>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="psr_color_tag_input" value="<?= e((string)($polishColorTags[0]['tag_name'] ?? 'WHITE')) ?>">
                </div>

                <!-- 2. Lot Selection Mode: Existing Lot vs New Lot -->
                <div class="mb-4 p-3 rounded-3 bg-light border">
                    <label class="form-label small fw-bold text-dark d-flex align-items-center justify-content-between mb-2">
                        <span>2. કયા પેકેટ / લોટ માં ઉમેરવા છે? (Lot Selection Option) *</span>
                    </label>
                    <div class="d-flex align-items-center gap-4 mb-3">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="radio" name="modal_lot_mode" id="psr_lot_mode_existing" value="existing" onchange="psrToggleLotMode()">
                            <label class="form-check-label fw-semibold cursor-pointer text-dark" for="psr_lot_mode_existing">
                                હાલના લોટમાં ઉમેરો (Add to Existing Lot)
                            </label>
                        </div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="radio" name="modal_lot_mode" id="psr_lot_mode_new" value="new" checked onchange="psrToggleLotMode()">
                            <label class="form-check-label fw-semibold cursor-pointer text-dark" for="psr_lot_mode_new">
                                નવો લોટ બનાવો (Create New Lot)
                            </label>
                        </div>
                    </div>

                    <!-- Existing Lot Selector (Filtered by Color Tag) -->
                    <div id="psr_existing_lot_wrap" style="display: none;">
                        <label class="form-label small fw-semibold text-secondary mb-1">આ કલર ટેગના હાલના ઉપલબ્ધ લોટ (Existing Lots for <span class="psr-current-tag-text font-mono text-primary">WHITE</span>):</label>
                        <select id="psr_target_stock_id" class="form-select fw-bold font-mono" onchange="psrOnTargetLotChange()">
                            <!-- Populated dynamically via JS -->
                        </select>
                        <div id="psr_no_existing_note" class="alert alert-warning py-2 px-3 small mt-2 mb-0" style="display: none;">
                            <?= svg_icon('triangle-exclamation', 'me-1', 13) ?>આ કલર ટેગ માટે હાલમાં કોઈ ખુલ્લો લોટ નથી. નવો લોટ બનશે.
                        </div>
                    </div>

                    <!-- New Lot Number Input -->
                    <div id="psr_new_lot_wrap">
                        <label class="form-label small fw-semibold text-secondary mb-1">નવો લોટ નંબર (New Lot Number):</label>
                        <div class="input-group">
                            <span class="input-group-text font-mono bg-white"><?= svg_icon('boxes-stacked', '', 14) ?></span>
                            <input type="text" id="psr_new_lot_no" class="form-control fw-bold font-mono" placeholder="LOT-WHITE-2026-001">
                        </div>
                        <small class="text-muted d-block mt-1" style="font-size: 0.73rem;">કલર ટેગ મુજબ સિસ્ટમ આપમેળે નવો લોટ નંબર આપે છે, જરૂર મુજબ બદલી શકો છો.</small>
                    </div>
                </div>

                <!-- 3. Live 3-Column Statistics Card (Current Lot, Incoming Diamonds, Combined Total & Avg Size) -->
                <div class="card border rounded-3 overflow-hidden mb-4 shadow-2xs">
                    <div class="card-header bg-white py-2.5 px-3 border-bottom d-flex align-items-center justify-content-between">
                        <span class="small fw-bold text-dark d-flex align-items-center gap-1.5">
                            <?= svg_icon('calculator', 'text-primary', 14) ?>લાઇવ ગણતરી &amp; સરેરાશ સાઇઝ (Live Pcs, Carats &amp; Average Size)
                        </span>
                        <span class="badge bg-light text-dark border font-mono small" id="psr_summary_lot_badge">નવો લોટ</span>
                    </div>
                    <div class="card-body p-3 bg-light-subtle">
                        <div class="row g-2 text-center">
                            <!-- Col 1: Current Lot -->
                            <div class="col-4 border-end">
                                <div class="p-2 rounded bg-white border h-100">
                                    <small class="text-muted d-block mb-1 fw-semibold">હાલનો લોટ (Current)</small>
                                    <div class="fw-bold font-mono text-dark fs-6" id="psr_stat_curr_pcs">0 Pcs</div>
                                    <div class="font-mono text-secondary small" id="psr_stat_curr_wt">0.00 ct</div>
                                    <div class="text-muted small mt-1 font-mono" style="font-size: 0.72rem;" id="psr_stat_curr_avg">સરેરાશ: —</div>
                                    <div class="small font-mono text-muted mt-1" style="font-size: 0.70rem;" id="psr_stat_curr_price">ભાવ: —</div>
                                </div>
                            </div>

                            <!-- Col 2: Incoming Selected Diamonds -->
                            <div class="col-4 border-end">
                                <div class="p-2 rounded bg-white border border-success-subtle h-100">
                                    <small class="text-success d-block mb-1 fw-bold">ઉમેરાતા હીરા (Incoming)</small>
                                    <div class="fw-bold font-mono text-success fs-6" id="psr_stat_in_pcs">0 Pcs</div>
                                    <div class="font-mono text-success small fw-semibold" id="psr_stat_in_wt">0.00 ct</div>
                                    <div class="text-success small mt-1 font-mono fw-semibold" style="font-size: 0.72rem;" id="psr_stat_in_avg">સરેરાશ: 0.000 ct/pc</div>
                                </div>
                            </div>

                            <!-- Col 3: Combined Total & Avg Size -->
                            <div class="col-4">
                                <div class="p-2 rounded bg-primary-subtle border border-primary-subtle h-100">
                                    <small class="text-primary d-block mb-1 fw-bold">કુલ નવો લોટ (Combined)</small>
                                    <div class="fw-bold font-mono text-primary fs-6" id="psr_stat_comb_pcs">0 Pcs</div>
                                    <div class="font-mono text-primary small fw-bold" id="psr_stat_comb_wt">0.00 ct</div>
                                    <div class="badge bg-primary text-white font-mono mt-1 px-2 py-0.5" style="font-size: 0.72rem;" id="psr_stat_comb_avg">સરેરાશ: 0.000 ct/pc</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 4. Visionary Price Range & Selling Price -->
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-dark d-flex align-items-center justify-content-between mb-1">
                            <span>વિઝનરી ભાવ / કિંમત રેન્જ (Visionary Price ₹/Ct)</span>
                            <span class="badge bg-purple-subtle text-purple border">વિઝનરી રેન્જ</span>
                        </label>
                        <div class="input-group">
                            <span class="input-group-text font-mono bg-white">₹</span>
                            <input type="number" step="0.01" min="0" id="psr_visionary_price" class="form-control fw-bold font-mono" placeholder="દા.ત. 45000.00" oninput="psrRecalculateTotals()">
                            <span class="input-group-text font-mono small text-muted">/ Ct</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-1">
                            <small class="text-muted" style="font-size: 0.73rem;">પ્રતિ કેરેટ વિઝનરી અંદાજિત કિંમત</small>
                            <span class="font-mono small fw-bold text-purple" id="psr_tot_visionary_val">કુલ: ₹ 0</span>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-dark mb-1">
                            વેચાણ ભાવ (Sale Price ₹/Ct - Optional)
                        </label>
                        <div class="input-group">
                            <span class="input-group-text font-mono bg-white">₹</span>
                            <input type="number" step="0.01" min="0" id="psr_sale_price_per_carat" class="form-control fw-bold font-mono" placeholder="દા.ત. 48000.00">
                            <span class="input-group-text font-mono small text-muted">/ Ct</span>
                        </div>
                        <small class="text-muted d-block mt-1" style="font-size: 0.73rem;">જો ખાલી રાખશો તો કાપનની પડતર મુજબ આપમેળે ગણાશે.</small>
                    </div>
                </div>

                <div class="row g-3 mb-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-muted mb-1">ઓફિસ રીટર્ન તારીખ *</label>
                        <input type="date" id="psr_return_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-bold text-muted mb-1">નોંધ (Notes)</label>
                        <input type="text" id="psr_notes" class="form-control" placeholder="રીટર્ન / કલર ટેગ / સાઇઝ નોંધ...">
                    </div>
                </div>
            </div>

            <div class="modal-footer px-4 py-3 bg-light border-top d-flex justify-content-between align-items-center">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">રદ કરો</button>
                <button type="button" class="btn btn-success px-4 fw-bold shadow-sm" onclick="psrSubmitPolishStock(event)">
                    <?= svg_icon('gem', 'me-1') ?>હા, Polish Stock માં જમા કરો
                </button>
            </div>
        </div>
    </div>
</div>

<script>
window.psrColorTags = <?= json_encode($polishColorTags, JSON_UNESCAPED_UNICODE) ?>;
window.psrExistingLots = <?= json_encode($existingPolishLots, JSON_UNESCAPED_UNICODE) ?>;
window.psrNextLots = <?= json_encode($nextLotNosByTag, JSON_UNESCAPED_UNICODE) ?>;
window.psrIncomingPcs = 0;
window.psrIncomingWeight = 0.0;
window.psrSelectedTag = '<?= e((string)($polishColorTags[0]['tag_name'] ?? 'WHITE')) ?>';

function togglePacketMode() {
    var isNew = document.getElementById('pktModeNew') && document.getElementById('pktModeNew').checked;
    var newWrap = document.getElementById('newPacketWrap');
    var existWrap = document.getElementById('existingPacketWrap');
    if (newWrap) newWrap.style.display = isNew ? '' : 'none';
    if (existWrap) existWrap.style.display = isNew ? 'none' : '';
}

function toggleAllEligible() {
    var checks = Array.from(document.querySelectorAll('.elig-pkt-check')).filter(c => !c.disabled);
    var anyUnchecked = checks.some(c => !c.checked);
    checks.forEach(c => c.checked = anyUnchecked);
    var master = document.getElementById('selectAllElig');
    if (master) master.checked = anyUnchecked;
}

function hasSelectedPackets() {
    return document.querySelectorAll('.elig-pkt-check:checked').length > 0;
}

function checkAnySelected(e) {
    if (!hasSelectedPackets()) {
        if (window.erpAlert) erpAlert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.', 'error');
        else alert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.');
        if (e && e.preventDefault) e.preventDefault();
        return false;
    }
    return true;
}

function submitReassort(e) {
    if (!hasSelectedPackets()) {
        if (window.erpAlert) erpAlert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.', 'error');
        else alert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.');
        if (e && e.preventDefault) e.preventDefault();
        return false;
    }
    var isExisting = document.getElementById('pktModeExisting') && document.getElementById('pktModeExisting').checked;
    var promptMsg = isExisting
        ? 'પસંદ કરેલ હીરાને પસંદ કરેલા હાલના Re-Assort પેકેટમાં ઉમેરવા છે?'
        : 'પસંદ કરેલ હીરા માટે નવું Re-Assort પેકેટ બનાવી તેમાં જમા કરવા છે?';
    return erpConfirmSubmitButton(e, promptMsg, {
        danger: false,
        confirmText: 'હા, પેકેટમાં જમા કરો',
        cancelText: 'રદ',
        title: 'Boil Return કન્ફર્મેશન'
    });
}

function openPolishStockReassortModal(e) {
    if (e && e.preventDefault) e.preventDefault();
    var checked = Array.from(document.querySelectorAll('.elig-pkt-check:checked')).filter(c => !c.disabled);
    if (checked.length === 0) {
        if (window.erpAlert) erpAlert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.', 'error');
        else alert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.');
        return false;
    }

    var inPcs = checked.length;
    var inWt = 0.0;
    checked.forEach(function(c) {
        inWt += parseFloat(c.getAttribute('data-weight') || '0');
    });
    inWt = Math.round(inWt * 1000) / 1000;
    window.psrIncomingPcs = inPcs;
    window.psrIncomingWeight = inWt;

    var initialTag = window.psrSelectedTag || (window.psrColorTags[0] ? window.psrColorTags[0].tag_name : 'WHITE');
    psrSelectColorTag(initialTag);

    var modalEl = document.getElementById('modalPolishStockReassort');
    var modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
    modal.show();
    return false;
}

function psrSelectColorTag(tagName, btnEl) {
    window.psrSelectedTag = tagName;
    var tagInput = document.getElementById('psr_color_tag_input');
    if (tagInput) tagInput.value = tagName;

    var badge = document.getElementById('psr_selected_tag_badge');
    if (badge) badge.textContent = tagName;

    document.querySelectorAll('.psr-tag-btn').forEach(function(btn) {
        var isThis = btn.getAttribute('data-tag') === tagName;
        btn.classList.toggle('btn-primary', isThis);
        btn.classList.toggle('active', isThis);
        btn.classList.toggle('text-white', isThis);
        btn.classList.toggle('fw-bold', isThis);
        btn.classList.toggle('shadow-xs', isThis);
        btn.classList.toggle('btn-outline-secondary', !isThis);
    });

    document.querySelectorAll('.psr-current-tag-text').forEach(function(el) {
        el.textContent = tagName;
    });

    var defaultNewNo = (window.psrNextLots && window.psrNextLots[tagName]) ? window.psrNextLots[tagName] : ('LOT-' + tagName + '-<?= date("Y") ?>-001');
    var newLotInput = document.getElementById('psr_new_lot_no');
    if (newLotInput) newLotInput.value = defaultNewNo;

    var sel = document.getElementById('psr_target_stock_id');
    var matching = (window.psrExistingLots || []).filter(function(l) {
        return (l.color_tag || '').toUpperCase() === tagName.toUpperCase();
    });

    if (sel) {
        sel.innerHTML = '';
        var noExistNote = document.getElementById('psr_no_existing_note');
        var existRadio = document.getElementById('psr_lot_mode_existing');
        var newRadio = document.getElementById('psr_lot_mode_new');

        if (matching.length > 0) {
            matching.forEach(function(l) {
                var opt = document.createElement('option');
                opt.value = l.id;
                var pcs = parseInt(l.available_pcs || l.total_pcs || 0);
                var wt = parseFloat(l.available_weight || l.total_weight || 0).toFixed(2);
                var rate = parseFloat(l.sale_price_per_carat > 0 ? l.sale_price_per_carat : (l.cost_per_carat || 0));
                var vis = parseFloat(l.visionary_price || 0);
                var text = l.packet_no + ' — ' + pcs + ' Pcs (' + wt + ' ct) • કિંમત: ₹' + rate.toLocaleString('en-IN');
                if (vis > 0) {
                    text += ' • વિઝનરી: ₹' + vis.toLocaleString('en-IN');
                }
                opt.textContent = text;
                sel.appendChild(opt);
            });
            if (noExistNote) noExistNote.style.display = 'none';
            if (existRadio) existRadio.disabled = false;
        } else {
            if (noExistNote) noExistNote.style.display = '';
            if (newRadio) newRadio.checked = true;
            if (existRadio) existRadio.disabled = true;
        }
    }

    psrToggleLotMode();
}

function psrToggleLotMode() {
    var isNew = document.getElementById('psr_lot_mode_new') && document.getElementById('psr_lot_mode_new').checked;
    var newWrap = document.getElementById('psr_new_lot_wrap');
    var existWrap = document.getElementById('psr_existing_lot_wrap');
    if (newWrap) newWrap.style.display = isNew ? '' : 'none';
    if (existWrap) existWrap.style.display = isNew ? 'none' : '';
    psrRecalculateTotals();
}

function psrOnTargetLotChange() {
    psrRecalculateTotals();
}

function psrRecalculateTotals() {
    var inPcs = window.psrIncomingPcs || 0;
    var inWt = window.psrIncomingWeight || 0.0;
    var inAvg = inPcs > 0 ? (inWt / inPcs) : 0.0;

    var inPcsEl = document.getElementById('psr_stat_in_pcs');
    var inWtEl = document.getElementById('psr_stat_in_wt');
    var inAvgEl = document.getElementById('psr_stat_in_avg');
    if (inPcsEl) inPcsEl.textContent = inPcs + ' Pcs';
    if (inWtEl) inWtEl.textContent = inWt.toFixed(2) + ' ct';
    if (inAvgEl) inAvgEl.textContent = 'સરેરાશ: ' + inAvg.toFixed(3) + ' ct/pc';

    var isNew = document.getElementById('psr_lot_mode_new') && document.getElementById('psr_lot_mode_new').checked;
    var currPcs = 0;
    var currWt = 0.0;
    var currAvg = 0.0;
    var currPriceText = '—';
    var lotBadgeText = 'નવો લોટ';

    if (!isNew) {
        var selId = parseInt(document.getElementById('psr_target_stock_id').value || '0');
        var selLot = (window.psrExistingLots || []).find(function(l) { return parseInt(l.id) === selId; });
        if (selLot) {
            currPcs = parseInt(selLot.available_pcs || selLot.total_pcs || 0);
            currWt = parseFloat(selLot.available_weight || selLot.total_weight || 0);
            currAvg = currPcs > 0 ? (currWt / currPcs) : 0.0;
            var r = parseFloat(selLot.sale_price_per_carat > 0 ? selLot.sale_price_per_carat : (selLot.cost_per_carat || 0));
            currPriceText = '₹' + r.toLocaleString('en-IN') + '/ct';
            lotBadgeText = selLot.packet_no;

            var visInput = document.getElementById('psr_visionary_price');
            if (visInput && !visInput.value && parseFloat(selLot.visionary_price || 0) > 0) {
                visInput.value = parseFloat(selLot.visionary_price);
            }
        }
    }

    var currPcsEl = document.getElementById('psr_stat_curr_pcs');
    var currWtEl = document.getElementById('psr_stat_curr_wt');
    var currAvgEl = document.getElementById('psr_stat_curr_avg');
    var currPriceEl = document.getElementById('psr_stat_curr_price');
    var badgeEl = document.getElementById('psr_summary_lot_badge');

    if (currPcsEl) currPcsEl.textContent = currPcs + ' Pcs';
    if (currWtEl) currWtEl.textContent = currWt.toFixed(2) + ' ct';
    if (currAvgEl) currAvgEl.textContent = currPcs > 0 ? ('સરેરાશ: ' + currAvg.toFixed(3) + ' ct/pc') : 'સરેરાશ: —';
    if (currPriceEl) currPriceEl.textContent = 'ભાવ: ' + currPriceText;
    if (badgeEl) badgeEl.textContent = lotBadgeText;

    var combPcs = currPcs + inPcs;
    var combWt = Math.round((currWt + inWt) * 1000) / 1000;
    var combAvg = combPcs > 0 ? (combWt / combPcs) : 0.0;

    var combPcsEl = document.getElementById('psr_stat_comb_pcs');
    var combWtEl = document.getElementById('psr_stat_comb_wt');
    var combAvgEl = document.getElementById('psr_stat_comb_avg');

    if (combPcsEl) combPcsEl.textContent = combPcs + ' Pcs';
    if (combWtEl) combWtEl.textContent = combWt.toFixed(2) + ' ct';
    if (combAvgEl) combAvgEl.textContent = 'સરેરાશ: ' + combAvg.toFixed(3) + ' ct/pc';

    var visPrice = parseFloat(document.getElementById('psr_visionary_price').value || '0');
    var totVis = Math.round(combWt * visPrice);
    var totVisEl = document.getElementById('psr_tot_visionary_val');
    if (totVisEl) {
        totVisEl.textContent = 'કુલ: ₹ ' + totVis.toLocaleString('en-IN');
    }
}

function psrSubmitPolishStock(e) {
    if (e && e.preventDefault) e.preventDefault();
    if (!hasSelectedPackets()) {
        if (window.erpAlert) erpAlert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.', 'error');
        else alert('કૃપા કરીને ઓછામાં ઓછું એક પેકેટ પસંદ કરો.');
        return false;
    }

    var isExisting = document.getElementById('psr_lot_mode_existing') && document.getElementById('psr_lot_mode_existing').checked;
    var lotMode = isExisting ? 'existing' : 'new';
    var targetStockId = document.getElementById('psr_target_stock_id') ? document.getElementById('psr_target_stock_id').value : '';
    var newLotNo = document.getElementById('psr_new_lot_no') ? document.getElementById('psr_new_lot_no').value.trim() : '';

    if (isExisting && (!targetStockId || targetStockId === '0')) {
        if (window.erpAlert) erpAlert('કૃપા કરીને હાલનો લોટ પસંદ કરો અથવા નવો લોટ પસંદ કરો.', 'warning');
        else alert('કૃપા કરીને હાલનો લોટ પસંદ કરો અથવા નવો લોટ પસંદ કરો.');
        return false;
    }

    document.getElementById('hidden_action').value = 'to_polish_stock';
    document.getElementById('hidden_color_tag').value = document.getElementById('psr_color_tag_input').value;
    document.getElementById('hidden_lot_mode').value = lotMode;
    document.getElementById('hidden_target_polish_stock_id').value = targetStockId;
    document.getElementById('hidden_new_lot_no').value = newLotNo;
    document.getElementById('hidden_visionary_price').value = document.getElementById('psr_visionary_price').value;
    document.getElementById('hidden_sale_price_per_carat').value = document.getElementById('psr_sale_price_per_carat').value;

    var rDate = document.getElementById('psr_return_date') ? document.getElementById('psr_return_date').value : '';
    var rNotes = document.getElementById('psr_notes') ? document.getElementById('psr_notes').value : '';
    if (rDate) {
        var formDate = document.querySelector('input[name="return_date"]');
        if (formDate) formDate.value = rDate;
    }
    if (rNotes) {
        var formNotes = document.querySelector('input[name="notes"]');
        if (formNotes) formNotes.value = rNotes;
    }

    document.getElementById('boilReturnForm').submit();
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
