<?php
/**
 * Create New Party / Broker Entry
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

$outsourceStages = [];
$hasQcGalaxyService = false;
$hasFactoryService = false;
$hasBoilService = false;
$boilServiceRole = '';
foreach (get_active_processing_stages() as $stage) {
    $stageCode = strtolower(trim((string)($stage['stage_code'] ?? '')));
    $stageName = trim((string)($stage['stage_name'] ?? $stageCode));
    $stageNameLower = strtolower($stageName);
    if ($stageCode === 'qc_galaxy' || str_contains($stageNameLower, 'qc galaxy')) {
        $hasQcGalaxyService = true;
    }
    if (
        $stageCode === ''
        || $stageCode === 'lotting'
    ) {
        continue;
    }

    $defaultCategory = strtolower(trim((string)($stage['default_category'] ?? '')));
    $role = match (true) {
        in_array($stageCode, ['galaxy'], true) => 'outsource_galaxy',
        in_array($stageCode, ['ls', 'laser', 'laser_sawing', 'sawing'], true) => 'outsource_ls',
        in_array($stageCode, ['factory', 'outsource_factory', 'mfg', 'mfg_polish', 'polishing', 'faceting'], true) => 'outsource_factory',
        in_array($stageCode, ['sarin'], true) => 'outsource_sarin',
        in_array($stageCode, ['lab_gia', 'gia', 'lab', 'qc_galaxy', 'final_checking', 'qc'], true) => 'lab_gia',
        in_array($defaultCategory, ['outsource_galaxy', 'outsource_ls', 'outsource_factory', 'lab_gia'], true) => $defaultCategory,
        default => 'stage_' . $stageCode,
    };
    if ($role === 'outsource_factory') {
        $hasFactoryService = true;
    }
    if ($stageCode === 'boil' || str_contains($stageNameLower, 'boil')) {
        $hasBoilService = true;
        $boilServiceRole = $role;
    }

    $outsourceStages[] = [
        'code' => $stageCode,
        'name' => $stageName,
        'role' => $role,
        'icon' => trim((string)($stage['stage_icon'] ?? 'industry')),
        'is_boil' => $stageCode === 'boil' || str_contains($stageNameLower, 'boil'),
    ];
}

// Determine Mode: party, broker, or outsource
$typeParam = trim($_GET['type'] ?? 'party');
if (in_array($typeParam, ['broker', 'rough_broker', 'polish_broker', 'sell_broker', 'rough_sale_broker', 'polish_sale_broker', 'rough_purchase_broker', 'polish_purchase_broker'])) {
    $mode = 'broker';
} elseif (in_array($typeParam, ['outsource', 'outsource_galaxy', 'outsource_ls', 'outsource_factory', 'lab_gia', 'galaxy', 'ls', 'factory', 'lab', 'boil', 'stage_boil'])) {
    $mode = 'outsource';
} else {
    $mode = 'party';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validate_csrf();

    $name    = trim($_POST['party_name'] ?? '');
    $type    = trim($_POST['party_type'] ?? ($mode === 'broker' ? 'broker' : ($mode === 'outsource' ? 'outsource_factory' : 'party')));
    $roles   = isset($_POST['roles']) && is_array($_POST['roles']) ? array_values(array_filter($_POST['roles'])) : [];
    $boilPricePerCarat = $hasBoilService && in_array($boilServiceRole, $roles, true)
        ? max(0.0, round((float)($_POST['boil_price_per_carat'] ?? 0), 2))
        : 0.0;
    
    // Auto-align party_type based on active mode & selected roles
    if ($mode === 'outsource') {
        if (!empty($roles[0]) && in_array($roles[0], ['outsource_galaxy', 'outsource_ls', 'outsource_factory', 'lab_gia'], true)) {
            $type = $roles[0];
        } else {
            $type = 'outsource_factory';
        }
    } elseif ($mode === 'broker') {
        $type = 'broker';
    } else {
        $type = 'party';
    }

    $rolesJson = !empty($roles) ? json_encode($roles, JSON_UNESCAPED_UNICODE) : null;
    $contact = trim($_POST['contact_person'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $city    = $_POST['city'] ?? 'Surat';
    $address = trim($_POST['address'] ?? '');
    $panGst  = trim($_POST['pan_gst'] ?? '');
    $notes   = trim($_POST['notes'] ?? '');

    if (empty($name)) {
        set_flash('error', 'કૃપા કરીને નામ દાખલ કરો.');
    } elseif (empty($roles)) {
        set_flash('error', 'કૃપા કરીને ઓછામાં ઓછો એક રોલ (વેપાર ક્ષેત્ર) સિલેક્ટ કરો.');
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO parties (party_name, party_type, roles, contact_person, phone, city, address, pan_gst, notes, boil_price_per_carat)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $type, $rolesJson, $contact, $phone, $city, $address, $panGst, $notes, $boilPricePerCarat]);
            $partyId = (int)$pdo->lastInsertId();

            if (in_array('outsource_galaxy', $roles, true)) {
                $sizeMin = $_POST['galaxy_size_min'] ?? [];
                $sizeMax = $_POST['galaxy_size_max'] ?? [];
                $priceValues = $_POST['galaxy_price'] ?? [];
                $types = $_POST['galaxy_calculation_type'] ?? [];
                $validRanges = [];
                $galaxyErrors = [];

                foreach (array_keys(is_array($sizeMin) ? $sizeMin : []) as $index) {
                    $min = round((float)($sizeMin[$index] ?? 0), 3);
                    $max = round((float)($sizeMax[$index] ?? 0), 3);
                    $rowPrice = max(0.0, round((float)($priceValues[$index] ?? 0), 2));
                    $rowType = ($types[$index] ?? 'pcs') === 'weight' ? 'weight' : 'pcs';

                    if ($min < 0 || $max <= $min) {
                        $galaxyErrors[] = 'Galaxy Size Range valid નથી.';
                        continue;
                    }
                    foreach ($validRanges as $existing) {
                        if ($min < (float)$existing['size_max'] && $max > (float)$existing['size_min']) {
                            $galaxyErrors[] = 'Galaxy Size Range overlap થઈ રહી છે.';
                        }
                    }
                    $validRanges[] = [
                        'size_min' => $min,
                        'size_max' => $max,
                        'price' => $rowPrice,
                        'calculation_type' => $rowType,
                    ];
                }

                if (!empty($galaxyErrors)) {
                    throw new RuntimeException(implode('<br>', array_unique($galaxyErrors)));
                }

                if (!empty($validRanges)) {
                    $masterStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_lists (party_id, service_type, name, status, created_by)
                        VALUES (?, 'galaxy', ?, 'active', ?)
                        ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', updated_at = CURRENT_TIMESTAMP
                    ");
                    $masterStmt->execute([$partyId, $name . ' - Galaxy Price List', (int)$user['id']]);

                    $priceListId = (int)$pdo->query(
                        "SELECT id FROM galaxy_price_lists WHERE party_id = " . (int)$partyId . " AND service_type = 'galaxy' LIMIT 1"
                    )->fetchColumn();
                    $detailStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_list_details
                            (price_list_id, serial_no, size_min, size_max, pcs, weight, price, calculation_type)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    foreach ($validRanges as $serial => $range) {
                        $detailStmt->execute([
                            $priceListId,
                            $serial + 1,
                            $range['size_min'],
                            $range['size_max'],
                            0,
                            0,
                            $range['price'],
                            $range['calculation_type'],
                        ]);
                    }
                }
            }

            if ($hasQcGalaxyService && in_array('lab_gia', $roles, true)) {
                $sizeMin = $_POST['qc_galaxy_size_min'] ?? [];
                $sizeMax = $_POST['qc_galaxy_size_max'] ?? [];
                $priceValues = $_POST['qc_galaxy_price'] ?? [];
                $types = $_POST['qc_galaxy_calculation_type'] ?? [];
                $validRanges = [];
                $qcGalaxyErrors = [];

                foreach (array_keys(is_array($sizeMin) ? $sizeMin : []) as $index) {
                    $min = round((float)($sizeMin[$index] ?? 0), 3);
                    $max = round((float)($sizeMax[$index] ?? 0), 3);
                    $rowPrice = max(0.0, round((float)($priceValues[$index] ?? 0), 2));
                    $rowType = ($types[$index] ?? 'pcs') === 'weight' ? 'weight' : 'pcs';

                    if ($min < 0 || $max <= $min) {
                        $qcGalaxyErrors[] = 'QC Galaxy Size Range valid નથી.';
                        continue;
                    }
                    foreach ($validRanges as $existing) {
                        if ($min < (float)$existing['size_max'] && $max > (float)$existing['size_min']) {
                            $qcGalaxyErrors[] = 'QC Galaxy Size Range overlap થઈ રહી છે.';
                        }
                    }
                    $validRanges[] = [
                        'size_min' => $min,
                        'size_max' => $max,
                        'price' => $rowPrice,
                        'calculation_type' => $rowType,
                    ];
                }

                if (!empty($qcGalaxyErrors)) {
                    throw new RuntimeException(implode('<br>', array_unique($qcGalaxyErrors)));
                }

                if (!empty($validRanges)) {
                    $masterStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_lists (party_id, service_type, name, status, created_by)
                        VALUES (?, 'qc_galaxy', ?, 'active', ?)
                        ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', updated_at = CURRENT_TIMESTAMP
                    ");
                    $masterStmt->execute([$partyId, $name . ' - QC Galaxy Price List', (int)$user['id']]);
                    $priceListStmt = $pdo->prepare("SELECT id FROM galaxy_price_lists WHERE party_id = ? AND service_type = 'qc_galaxy' LIMIT 1");
                    $priceListStmt->execute([$partyId]);
                    $priceListId = (int)$priceListStmt->fetchColumn();

                    $detailStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_list_details
                            (price_list_id, serial_no, size_min, size_max, pcs, weight, price, calculation_type)
                        VALUES (?, ?, ?, ?, 0, 0, ?, ?)
                    ");
                    foreach ($validRanges as $serial => $range) {
                        $detailStmt->execute([
                            $priceListId,
                            $serial + 1,
                            $range['size_min'],
                            $range['size_max'],
                            $range['price'],
                            $range['calculation_type'],
                        ]);
                    }
                }
            }

            if ($hasFactoryService && in_array('outsource_factory', $roles, true)) {
                $sizeMin = $_POST['factory_size_min'] ?? [];
                $sizeMax = $_POST['factory_size_max'] ?? [];
                $prices = $_POST['factory_price'] ?? [];
                $types = $_POST['factory_type'] ?? [];
                $validRanges = [];
                $factoryErrors = [];

                foreach (array_keys(is_array($sizeMin) ? $sizeMin : []) as $index) {
                    $min = round((float)($sizeMin[$index] ?? 0), 3);
                    $max = round((float)($sizeMax[$index] ?? 0), 3);
                    $type = strtolower(trim((string)($types[$index] ?? 'normal')));
                    $price = max(0.0, round((float)($prices[$index] ?? 0), 2));

                    if (!in_array($type, ['scap', 'coating', 'normal'], true)) {
                        $factoryErrors[] = 'Factory Type valid નથી.';
                        continue;
                    }
                    if ($min < 0 || $max <= $min) {
                        $factoryErrors[] = 'Factory Size Range valid નથી.';
                        continue;
                    }
                    foreach ($validRanges as $existing) {
                        if ($type === $existing['factory_type'] && $min < (float)$existing['size_max'] && $max > (float)$existing['size_min']) {
                            $factoryErrors[] = 'એક જ Factory Typeની Size Range overlap થઈ રહી છે.';
                        }
                    }
                    $validRanges[] = [
                        'factory_type' => $type,
                        'size_min' => $min,
                        'size_max' => $max,
                        'price' => $price,
                        'calculation_type' => $type === 'scap' ? 'pcs' : 'weight',
                    ];
                }

                if (!empty($factoryErrors)) {
                    throw new RuntimeException(implode('<br>', array_unique($factoryErrors)));
                }

                if (!empty($validRanges)) {
                    $masterStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_lists (party_id, service_type, name, status, created_by)
                        VALUES (?, 'factory', ?, 'active', ?)
                        ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', updated_at = CURRENT_TIMESTAMP
                    ");
                    $masterStmt->execute([$partyId, $name . ' - Factory Price List', (int)$user['id']]);
                    $priceListStmt = $pdo->prepare("SELECT id FROM galaxy_price_lists WHERE party_id = ? AND service_type = 'factory' LIMIT 1");
                    $priceListStmt->execute([$partyId]);
                    $priceListId = (int)$priceListStmt->fetchColumn();

                    $detailStmt = $pdo->prepare("
                        INSERT INTO galaxy_price_list_details
                            (price_list_id, serial_no, size_min, size_max, factory_type, pcs, weight, price, calculation_type)
                        VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?)
                    ");
                    foreach ($validRanges as $serial => $range) {
                        $detailStmt->execute([
                            $priceListId,
                            $serial + 1,
                            $range['size_min'],
                            $range['size_max'],
                            $range['factory_type'],
                            $range['price'],
                            $range['calculation_type'],
                        ]);
                    }
                }
            }

            $pdo->commit();

            $logLabel = match($mode) {
                'broker' => 'Broker Created',
                'outsource' => 'Outsource Unit Created',
                default => 'Party Created'
            };
            log_activity($logLabel, 'Party', $partyId, "Added $name ($type) in $city");
            
            $successMsg = match($mode) {
                'broker' => "નવા દલાલ '$name' સફળતાપૂર્વક ઉમેરાયા છે.",
                'outsource' => "આઉટસોર્સ યુનિટ '$name' સફળતાપૂર્વક ઉમેરાઈ ગયું છે.",
                default => "પાર્ટી '$name' સફળતાપૂર્વક ઉમેરાઈ ગઈ છે."
            };
            set_flash('success', $successMsg);

            $redirectUrl = match($mode) {
                'broker' => BASE_URL . '/modules/parties/index.php?type=broker',
                'outsource' => BASE_URL . '/modules/parties/index.php?type=outsource',
                default => BASE_URL . '/modules/parties/index.php?type=party'
            };
            header('Location: ' . $redirectUrl);
            exit;
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', 'ઉમેરવામાં ક્ષતિ: ' . $ex->getMessage());
        }
    }
}

// Initial Roles Pre-selection (Default: all unselected)
$initialRoles = [];
if ($typeParam === 'rough_sale') {
    $initialRoles = ['rough_sale'];
} elseif ($typeParam === 'polish_sale') {
    $initialRoles = ['polish_sale'];
} elseif ($typeParam === 'rough_purchase') {
    $initialRoles = ['rough_purchase'];
} elseif ($typeParam === 'polish_purchase') {
    $initialRoles = ['polish_purchase'];
} elseif ($typeParam === 'rough_broker' || $typeParam === 'rough_sale_broker') {
    $initialRoles = ['rough_sale_broker'];
} elseif ($typeParam === 'polish_broker' || $typeParam === 'polish_sale_broker') {
    $initialRoles = ['polish_sale_broker'];
} elseif ($typeParam === 'galaxy' || $typeParam === 'outsource_galaxy') {
    $initialRoles = ['outsource_galaxy'];
} elseif ($typeParam === 'ls' || $typeParam === 'outsource_ls') {
    $initialRoles = ['outsource_ls'];
} elseif ($typeParam === 'factory' || $typeParam === 'outsource_factory') {
    $initialRoles = ['outsource_factory'];
} elseif ($typeParam === 'lab_gia' || $typeParam === 'lab') {
    $initialRoles = ['lab_gia'];
} elseif (($typeParam === 'boil' || $typeParam === 'stage_boil') && $boilServiceRole !== '') {
    $initialRoles = [$boilServiceRole];
}

$pageTitle = match($mode) {
    'broker' => 'નવો દલાલ ઉમેરો (Add Broker)',
    'outsource' => 'નવું Outsource યુનિટ ઉમેરો (Add Outsource & Labs)',
    default => 'નવો ગ્રાહક / પાર્ટી ઉમેરો (Add Customer / Party)'
};

require_once __DIR__ . '/../../includes/header.php';
?>

<?= render_page_header(
    $pageTitle,
    $mode === 'broker' ? 'હીરા બજારના નવા દલાલની એન્ટ્રી (Brokers)' : ($mode === 'outsource' ? 'Galaxy, Laser Sawing, કારખાનું અથવા લેબ' : 'નવા ગ્રાહક / સપ્લાયરની એન્ટ્રી (Customers & Suppliers)'),
    $mode === 'broker' ? 'handshake' : ($mode === 'outsource' ? 'industry' : 'user-plus'),
    '<a href="' . BASE_URL . '/modules/parties/index.php' . ($mode === 'broker' ? '?type=broker' : ($mode === 'outsource' ? '?type=outsource' : '?type=party')) . '" class="btn btn-outline-secondary btn-sm rounded-pill px-3">' . svg_icon('arrow-left', 'me-1', 13) . 'ડિરેક્ટરી</a>'
) ?>

<div class="row justify-content-center">
    <div class="col-12 col-xl-8">
        <form action="<?= BASE_URL ?>/modules/parties/create.php?type=<?= $mode ?>" method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="party_type" value="<?= ($mode === 'broker') ? 'broker' : (($mode === 'outsource') ? 'outsource_factory' : 'party') ?>">

            <!-- Section 1: Basic Information -->
            <div class="erp-form-card">
                <div class="erp-card-header">
                    <h6 class="header-title">
                        <span class="header-icon"><?= svg_icon($mode === 'broker' ? 'handshake' : ($mode === 'outsource' ? 'industry' : 'building')) ?></span>
                        ૧. <?= $mode === 'broker' ? 'દલાલ મૂળભૂત વિગત (Broker Profile)' : ($mode === 'outsource' ? 'આઉટસોર્સ પ્રોફાઇલ (Outsource Profile)' : 'પાર્ટી મૂળભૂત વિગત (Party Basic Profile)') ?>
                    </h6>
                </div>
                <div class="erp-card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label small fw-bold text-muted">
                                <?php if ($mode === 'broker'): ?>
                                    દલાલનું નામ (Broker) *
                                <?php elseif ($mode === 'outsource'): ?>
                                    આઉટસોર્સ યુનિટ / કારખાનાનું નામ (Unit) *
                                <?php else: ?>
                                    પાર્ટીનું નામ (Party) *
                                <?php endif; ?>
                            </label>
                            <input type="text" name="party_name" class="form-control form-control-lg fw-bold" placeholder="<?php
                                if ($mode === 'broker') echo 'દા.ત. મુકેશભાઈ દલાલ (સુરત)';
                                elseif ($mode === 'outsource') echo 'દા.ત. શ્રી ગણેશ લેસર / ગેલેક્સી હબ';
                                else echo 'દા.ત. શ્રી હરિકૃષ્ણ ડાયમંડ્સ';
                            ?>" required autofocus>
                        </div>

                        <!-- ========================================================= -->
                        <!-- 1. PARTY ROLES (PURCHASE ROUGH, SELL ROUGH, PURCHASE POLISH, SELL POLISH) -->
                        <!-- ========================================================= -->
                        <?php if ($mode === 'party'): ?>
                        <div class="col-12 mt-1">
                            <div class="d-flex justify-content-between align-items-center mb-1.5 flex-wrap gap-2">
                                <label class="form-label small fw-bold text-dark mb-0">
                                    <?= svg_icon('tags', 'text-primary me-1') ?>વેપાર ક્ષેત્ર (Business Roles) <span class="text-danger">*</span>
                                </label>
                                <div>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0.5 px-2.5 rounded-pill" onclick="toggleSelectAll()" style="font-size: 0.75rem; font-weight: 600;"><?= svg_icon('check-double', 'me-1', 11) ?>બધા (All)</button>
                                </div>
                            </div>
                            
                            <div class="p-2.5 bg-light rounded-3 border" id="roleBoxContainer">
                                <div class="row g-2">
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('rough_purchase', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="rough_purchase" class="form-check-input role-check" <?= in_array('rough_purchase', $initialRoles) ? 'checked' : '' ?>>
                                            <span>રફ ખરીદી સપ્લાયર</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('rough_sale', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="rough_sale" class="form-check-input role-check" <?= in_array('rough_sale', $initialRoles) ? 'checked' : '' ?>>
                                            <span>રફ વેચાણ ગ્રાહક</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('polish_purchase', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="polish_purchase" class="form-check-input role-check" <?= in_array('polish_purchase', $initialRoles) ? 'checked' : '' ?>>
                                            <span>પોલિશ ખરીદી સપ્લાયર</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('polish_sale', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="polish_sale" class="form-check-input role-check" <?= in_array('polish_sale', $initialRoles) ? 'checked' : '' ?>>
                                            <span>પોલિશ વેચાણ ગ્રાહક</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ========================================================= -->
                        <!-- 2. BROKER ROLES (PURCHASE ROUGH, SELL ROUGH, PURCHASE POLISH, SELL POLISH BROKER) -->
                        <!-- ========================================================= -->
                        <?php elseif ($mode === 'broker'): ?>
                        <div class="col-12 mt-1">
                            <div class="d-flex justify-content-between align-items-center mb-1.5 flex-wrap gap-2">
                                <label class="form-label small fw-bold text-dark mb-0">
                                    <?= svg_icon('tags', 'text-primary me-1') ?>દલાલી કાર્યક્ષેત્ર (Brokerage Roles) <span class="text-danger">*</span>
                                </label>
                                <div>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0.5 px-2.5 rounded-pill" onclick="toggleSelectAll()" style="font-size: 0.75rem; font-weight: 600;"><?= svg_icon('check-double', 'me-1', 11) ?>બધા (All)</button>
                                </div>
                            </div>
                            
                            <div class="p-2.5 bg-light rounded-3 border" id="roleBoxContainer">
                                <div class="row g-2">
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('rough_purchase_broker', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="rough_purchase_broker" class="form-check-input role-check" <?= in_array('rough_purchase_broker', $initialRoles) ? 'checked' : '' ?>>
                                            <span>રફ ખરીદી દલાલ</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('rough_sale_broker', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="rough_sale_broker" class="form-check-input role-check" <?= in_array('rough_sale_broker', $initialRoles) ? 'checked' : '' ?>>
                                            <span>રફ વેચાણ દલાલ</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('polish_purchase_broker', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="polish_purchase_broker" class="form-check-input role-check" <?= in_array('polish_purchase_broker', $initialRoles) ? 'checked' : '' ?>>
                                            <span>પોલિશ ખરીદી દલાલ</span>
                                        </label>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="erp-role-compact <?= in_array('polish_sale_broker', $initialRoles) ? 'active' : '' ?>">
                                            <input type="checkbox" name="roles[]" value="polish_sale_broker" class="form-check-input role-check" <?= in_array('polish_sale_broker', $initialRoles) ? 'checked' : '' ?>>
                                            <span>પોલિશ વેચાણ દલાલ</span>
                                        </label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ========================================================= -->
                        <!-- 3. OUTSOURCE & LABS ONLY -->
                        <!-- ========================================================= -->
                        <?php elseif ($mode === 'outsource'): ?>
                        <div class="col-12 mt-1">
                            <div class="d-flex justify-content-between align-items-center mb-1.5 flex-wrap gap-2">
                                <label class="form-label small fw-bold text-dark mb-0">
                                    <?= svg_icon('industry', 'text-secondary me-1') ?>સર્વિસ પ્રકાર (Outsource Services) <span class="text-danger">*</span>
                                </label>
                            </div>
                            
                            <div class="p-2.5 bg-light rounded-3 border" id="roleBoxContainer">
                                <div class="row g-2">
                                    <?php foreach ($outsourceStages as $service): ?>
                                        <div class="col-6 col-md-3">
                                            <label class="erp-role-compact <?= in_array($service['role'], $initialRoles) ? 'active' : '' ?>">
                                                <input type="checkbox"
                                                       name="roles[]"
                                                       value="<?= e($service['role']) ?>"
                                                       class="form-check-input role-check"
                                                       data-boil-service="<?= !empty($service['is_boil']) ? '1' : '0' ?>"
                                                       <?= in_array($service['role'], $initialRoles) ? 'checked' : '' ?>>
                                                <span><?= svg_icon($service['icon'] ?: 'industry', 'me-1', 13) ?><?= e($service['name']) ?></span>
                                            </label>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (empty($outsourceStages)): ?>
                                        <div class="col-12 text-muted small">Settingsમાં active Outsource stages ઉમેરો.</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php if ($hasBoilService): ?>
                            <div id="createBoilPriceBox" class="p-3 bg-light rounded-3 border mt-3" style="display:none;">
                                <label class="form-label small fw-bold text-dark mb-1">Boiling Price ₹/Ct</label>
                                <input type="number" step="0.01" min="0" name="boil_price_per_carat" class="form-control fw-bold font-mono" value="0.00" placeholder="0.00">
                            </div>
                            <?php endif; ?>
                            <div id="createGalaxyPriceBox" class="p-3 bg-light rounded-3 border mt-3" style="display:none;">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">Galaxy Price List</h6>
                                        <small class="text-muted">Min/Max બંને સામેલ; બે rangeની સરખી boundary હોય તો તે આગળની rangeમાં ગણાશે.</small>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addCreateGalaxyPriceRow()">Row Add</button>
                                </div>
                                <div class="table-responsive bg-white rounded-2 border shadow-xs mb-2">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width:60px">Sr.</th>
                                                <th>Size Range (CT)</th>
                                                <th>Price</th>
                                                <th>Calculation</th>
                                                <th style="width:45px"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="createGalaxyPriceRows"></tbody>
                                    </table>
                                </div>
                            </div>
                            <?php if ($hasQcGalaxyService): ?>
                            <div id="createQcGalaxyPriceBox" class="p-3 bg-light rounded-3 border mt-3" style="display:none;">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">QC Galaxy Price List</h6>
                                        <small class="text-muted">Min/Max બંને સામેલ; બે rangeની સરખી boundary હોય તો તે આગળની rangeમાં ગણાશે.</small>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addCreateQcGalaxyPriceRow()">Row Add</button>
                                </div>
                                <div class="table-responsive bg-white rounded-2 border shadow-xs mb-2">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width:60px">Sr.</th>
                                                <th>Size Range (CT)</th>
                                                <th>Price</th>
                                                <th>Calculation</th>
                                                <th style="width:45px"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="createQcGalaxyPriceRows"></tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>
                            <?php if ($hasFactoryService): ?>
                            <div id="createFactoryPriceBox" class="p-3 bg-light rounded-3 border mt-3" style="display:none;">
                                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark">Factory Price List</h6>
                                        <small class="text-muted">SCAP: Per Pcs; Coating / Normal: Per Weight.</small>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addCreateFactoryPriceRow()">Row Add</button>
                                </div>
                                <div class="table-responsive bg-white rounded-2 border shadow-xs mb-2">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width:60px">Sr.</th>
                                                <th>Type</th>
                                                <th>Size Range (CT)</th>
                                                <th>Price</th>
                                                <th>Calculation</th>
                                                <th style="width:45px"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="createFactoryPriceRows"></tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                    </div>
                </div>
            </div>

            <!-- Section 2: Contact & Address -->
            <div class="erp-form-card">
                <div class="erp-card-header">
                    <h6 class="header-title">
                        <span class="header-icon icon-emerald"><?= svg_icon('address-book') ?></span>
                        ૨. સંપર્ક અને સરનામું (Contact & Location)
                    </h6>
                </div>
                <div class="erp-card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">સંપર્ક વ્યક્તિ (Contact Person)</label>
                            <div class="input-group">
                                <span class="input-group-text"><?= svg_icon('user', 'text-muted') ?></span>
                                <input type="text" name="contact_person" class="form-control" placeholder="સંપર્ક વ્યક્તિનું નામ">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">ફોન / મોબાઈલ નંબર</label>
                            <div class="input-group">
                                <span class="input-group-text"><?= svg_icon('phone', 'text-muted') ?></span>
                                <input type="text" name="phone" class="form-control font-mono" placeholder="98250 XXXXX">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-bold text-muted">શહેર (City) *</label>
                            <select name="city" class="form-select fw-semibold">
                                <option value="Surat" selected>Surat (સુરત - મહિધરપુરા/કતારગામ)</option>
                                <option value="Mumbai">Mumbai (મુંબઈ - BDB BKC / Opera)</option>
                                <option value="Other">Other (અન્ય)</option>
                            </select>
                        </div>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-7">
                            <label class="form-label small fw-bold text-muted">સરનામું (Office / Cabin Address)</label>
                            <input type="text" name="address" class="form-control" placeholder="ઓફિસ / કેબિન / માર્કેટ સરનામું">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold text-muted">PAN અથવા GST No.</label>
                            <input type="text" name="pan_gst" class="form-control font-mono" placeholder="GSTIN / PAN">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 3: Notes & Actions -->
            <div class="erp-form-card">
                <div class="erp-card-header">
                    <h6 class="header-title">
                        <span class="header-icon icon-gold"><?= svg_icon('note-sticky') ?></span>
                        ૩. શેરો અને શરતો (Notes & Remarks)
                    </h6>
                </div>
                <div class="erp-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted">ખાસ નોંધ / કમિશન નિયમો</label>
                        <textarea name="notes" class="form-control" rows="2" placeholder="દલાલી દર, મુદતના નિયમો અથવા સંદર્ભ..."></textarea>
                    </div>

                    <div class="d-flex justify-content-end gap-2 pt-2 border-top">
                        <a href="<?= BASE_URL ?>/modules/parties/index.php<?= $mode === 'broker' ? '?type=broker' : ($mode === 'outsource' ? '?type=outsource' : '?type=party') ?>" class="btn btn-secondary px-4">રદ કરો</a>
                        <button type="submit" class="btn btn-primary px-4 fw-bold shadow-sm">
                            <?= svg_icon('floppy-disk', 'me-2') ?>
                            <?= $mode === 'broker' ? 'દલાલ સેવ કરો (Save Broker)' : ($mode === 'outsource' ? 'આઉટસોર્સ યુનિટ સેવ કરો' : 'પાર્ટી સેવ કરો (Save Party)') ?>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
function toggleSelectAll() {
    const checks = document.querySelectorAll('.role-check');
    const allChecked = Array.from(checks).every(c => c.checked);
    checks.forEach(c => {
        c.checked = !allChecked;
        const card = c.closest('.erp-role-compact');
        if (card) {
            if (c.checked) card.classList.add('active');
            else card.classList.remove('active');
        }
    });
    const container = document.getElementById('roleBoxContainer');
    if (container && document.querySelectorAll('.role-check:checked').length > 0) {
        container.style.border = '';
    }
    syncCreateGalaxyPriceBox();
    syncCreateQcGalaxyPriceBox();
    syncCreateFactoryPriceBox();
    syncCreateBoilPriceBox();
}

function updateCreateGalaxySerials() {
    document.querySelectorAll('#createGalaxyPriceRows .create-galaxy-row').forEach(function(row, index) {
        const serial = row.querySelector('.create-galaxy-sr');
        if (serial) serial.textContent = String(index + 1);
    });
}

function addCreateGalaxyPriceRow() {
    const tbody = document.getElementById('createGalaxyPriceRows');
    if (!tbody) return;
    const row = document.createElement('tr');
    row.className = 'create-galaxy-row';
    row.innerHTML = `
        <td class="create-galaxy-sr font-mono text-muted"></td>
        <td>
            <div class="d-flex align-items-center gap-1">
                <input type="number" step="0.001" min="0" name="galaxy_size_min[]" class="form-control form-control-sm font-mono" value="0.000" required>
                <span>–</span>
                <input type="number" step="0.001" min="0" name="galaxy_size_max[]" class="form-control form-control-sm font-mono" value="1.000" required>
            </div>
        </td>
        <td><input type="number" step="0.01" min="0" name="galaxy_price[]" class="form-control form-control-sm font-mono" value="0.00" required></td>
        <td>
            <select name="galaxy_calculation_type[]" class="form-select form-select-sm">
                <option value="pcs">Per Pcs</option>
                <option value="weight">Per Weight</option>
            </select>
        </td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove(); updateCreateGalaxySerials();" title="રો કાઢી નાખો (Delete Row)" aria-label="Delete Row"><?= svg_icon('trash', '', 14) ?></button></td>`;
    tbody.appendChild(row);
    updateCreateGalaxySerials();
}

function syncCreateGalaxyPriceBox() {
    const galaxyChecked = document.querySelector('.role-check[value="outsource_galaxy"]:checked');
    const box = document.getElementById('createGalaxyPriceBox');
    if (!box) return;
    box.style.display = galaxyChecked ? 'block' : 'none';
    box.querySelectorAll('input, select').forEach(field => { field.disabled = !galaxyChecked; });
    if (galaxyChecked && document.querySelectorAll('#createGalaxyPriceRows .create-galaxy-row').length === 0) {
        addCreateGalaxyPriceRow();
    }
}

function updateCreateQcGalaxyPriceSerials() {
    document.querySelectorAll('#createQcGalaxyPriceRows .create-qc-galaxy-row').forEach(function(row, index) {
        const serial = row.querySelector('.create-qc-galaxy-sr');
        if (serial) serial.textContent = String(index + 1);
    });
}

function updateCreateFactoryPriceSerials() {
    document.querySelectorAll('#createFactoryPriceRows .create-factory-row').forEach(function(row, index) {
        const serial = row.querySelector('.create-factory-sr');
        if (serial) serial.textContent = String(index + 1);
    });
}

function addCreateFactoryPriceRow() {
    const tbody = document.getElementById('createFactoryPriceRows');
    if (!tbody) return;
    const row = document.createElement('tr');
    row.className = 'create-factory-row';
    row.innerHTML = `
        <td class="create-factory-sr font-mono text-muted"></td>
        <td>
            <select name="factory_type[]" class="form-select form-select-sm" onchange="updateCreateFactoryCalculation(this)">
                <option value="scap">SCAP</option>
                <option value="coating">Coating</option>
                <option value="normal" selected>Normal</option>
            </select>
        </td>
        <td>
            <div class="d-flex align-items-center gap-1">
                <input type="number" step="0.001" min="0" name="factory_size_min[]" class="form-control form-control-sm font-mono" value="0.000" required>
                <span>–</span>
                <input type="number" step="0.001" min="0" name="factory_size_max[]" class="form-control form-control-sm font-mono" value="1.000" required>
            </div>
        </td>
        <td><input type="number" step="0.01" min="0" name="factory_price[]" class="form-control form-control-sm font-mono" value="0.00" required></td>
        <td class="create-factory-calculation">Per Weight</td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove(); updateCreateFactoryPriceSerials();" title="રો કાઢી નાખો (Delete Row)" aria-label="Delete Row"><?= svg_icon('trash', '', 14) ?></button></td>`;
    tbody.appendChild(row);
    updateCreateFactoryCalculation(row.querySelector('select[name="factory_type[]"]'));
    updateCreateFactoryPriceSerials();
}

function updateCreateFactoryCalculation(select) {
    const row = select.closest('tr');
    const label = row ? row.querySelector('.create-factory-calculation') : null;
    if (label) label.textContent = select.value === 'scap' ? 'Per Pcs' : 'Per Weight';
}

function syncCreateFactoryPriceBox() {
    const factoryChecked = document.querySelector('.role-check[value="outsource_factory"]:checked');
    const box = document.getElementById('createFactoryPriceBox');
    if (!box) return;
    box.style.display = factoryChecked ? 'block' : 'none';
    box.querySelectorAll('input, select').forEach(field => { field.disabled = !factoryChecked; });
    if (factoryChecked && document.querySelectorAll('#createFactoryPriceRows .create-factory-row').length === 0) {
        addCreateFactoryPriceRow();
    }
}

function syncCreateBoilPriceBox() {
    const boilChecked = document.querySelector('.role-check[data-boil-service="1"]:checked');
    const box = document.getElementById('createBoilPriceBox');
    if (!box) return;
    box.style.display = boilChecked ? 'block' : 'none';
    box.querySelectorAll('input').forEach(field => { field.disabled = !boilChecked; });
}

function addCreateQcGalaxyPriceRow() {
    const tbody = document.getElementById('createQcGalaxyPriceRows');
    if (!tbody) return;
    const row = document.createElement('tr');
    row.className = 'create-qc-galaxy-row';
    row.innerHTML = `
        <td class="create-qc-galaxy-sr font-mono text-muted"></td>
        <td>
            <div class="d-flex align-items-center gap-1">
                <input type="number" step="0.001" min="0" name="qc_galaxy_size_min[]" class="form-control form-control-sm font-mono" value="0.000" required>
                <span>–</span>
                <input type="number" step="0.001" min="0" name="qc_galaxy_size_max[]" class="form-control form-control-sm font-mono" value="1.000" required>
            </div>
        </td>
        <td><input type="number" step="0.01" min="0" name="qc_galaxy_price[]" class="form-control form-control-sm font-mono" value="0.00" required></td>
        <td>
            <select name="qc_galaxy_calculation_type[]" class="form-select form-select-sm">
                <option value="pcs">Per Pcs</option>
                <option value="weight">Per Weight</option>
            </select>
        </td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest('tr').remove(); updateCreateQcGalaxyPriceSerials();" title="રો કાઢી નાખો (Delete Row)" aria-label="Delete Row"><?= svg_icon('trash', '', 14) ?></button></td>`;
    tbody.appendChild(row);
    updateCreateQcGalaxyPriceSerials();
}

function syncCreateQcGalaxyPriceBox() {
    const qcGalaxyChecked = document.querySelector('.role-check[value="lab_gia"]:checked');
    const box = document.getElementById('createQcGalaxyPriceBox');
    if (!box) return;
    box.style.display = qcGalaxyChecked ? 'block' : 'none';
    box.querySelectorAll('input, select').forEach(field => { field.disabled = !qcGalaxyChecked; });
    if (qcGalaxyChecked && document.querySelectorAll('#createQcGalaxyPriceRows .create-qc-galaxy-row').length === 0) {
        addCreateQcGalaxyPriceRow();
    }
}

document.querySelectorAll('.role-check').forEach(c => {
    c.addEventListener('change', function() {
        const card = this.closest('.erp-role-compact');
        if (card) {
            if (this.checked) card.classList.add('active');
            else card.classList.remove('active');
        }
        const container = document.getElementById('roleBoxContainer');
        if (container && document.querySelectorAll('.role-check:checked').length > 0) {
            container.style.border = '';
        }
        syncCreateGalaxyPriceBox();
        syncCreateQcGalaxyPriceBox();
        syncCreateFactoryPriceBox();
        syncCreateBoilPriceBox();
    });
});

syncCreateGalaxyPriceBox();
syncCreateQcGalaxyPriceBox();
syncCreateFactoryPriceBox();
syncCreateBoilPriceBox();

const partyForm = document.querySelector('form');
if (partyForm) {
    partyForm.addEventListener('submit', function(e) {
        const checked = document.querySelectorAll('.role-check:checked');
        if (checked.length === 0) {
            e.preventDefault();
            const container = document.getElementById('roleBoxContainer');
            if (container) {
                container.style.border = '2px solid #ef4444';
                container.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            alert('કૃપા કરીને ઓછામાં ઓછો ૧ રોલ (ખરીદી/વેચાણ) સિલેક્ટ કરો!');
            return false;
        }
    });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
