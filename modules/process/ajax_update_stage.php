<?php
/**
 * AJAX Single, Bulk & Rapid Barcode Stage Update Handler
 * Diamond ERP
 */

declare(strict_types=1);

ob_start();

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/helpers.php';

if (ob_get_length()) {
    ob_clean();
}
header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'સત્ર સમાપ્ત થઈ ગયું છે. કૃપા કરીને ફરી લોગિન કરો.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

// Read either POST parameters or JSON body
$rawInput = file_get_contents('php://input');
$jsonData = json_decode($rawInput, true);
if (!is_array($jsonData)) {
    $jsonData = [];
}

$csrfToken   = $_POST['csrf_token'] ?? $jsonData['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$targetStage = trim((string)($_POST['target_stage'] ?? $jsonData['target_stage'] ?? ''));
$actionMode  = trim((string)($_POST['action_mode'] ?? $jsonData['action_mode'] ?? ''));
$barcode     = trim((string)($_POST['barcode'] ?? $jsonData['barcode'] ?? ''));
$undoLastStage = (string)($_POST['undo_last_stage'] ?? $jsonData['undo_last_stage'] ?? '') === '1';

// Validate CSRF
if (empty($csrfToken) || !hash_equals($_SESSION['csrf_token'] ?? '', $csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'સિક્યોરિટી ટોકન અમાન્ય છે (Invalid CSRF).']);
    exit;
}

// Parse target packet IDs (supports single packet_id, array packet_ids[], JSON string, or comma-separated)
$packetIds = [];
$rawIds = $_POST['packet_ids'] ?? $jsonData['packet_ids'] ?? null;
if (is_array($rawIds)) {
    $packetIds = $rawIds;
} elseif (is_string($rawIds) && trim($rawIds) !== '') {
    $decoded = json_decode($rawIds, true);
    $packetIds = is_array($decoded) ? $decoded : explode(',', $rawIds);
}
$singleId = (int)($_POST['packet_id'] ?? $jsonData['packet_id'] ?? 0);
if ($singleId > 0) {
    $packetIds[] = $singleId;
}
$packetIds = array_values(array_unique(array_filter(array_map('intval', $packetIds), fn(int $id) => $id > 0)));

// Build ordered active stage pipeline from Master Settings
$activeStages = get_active_processing_stages();
$validStages = [];
$stageDefaultLocs = [];
$stagePartyRoles = [];
$orderedStageCodes = [];
foreach ($activeStages as $stg) {
    $code = (string)$stg['stage_code'];
    $validStages[$code] = (string)$stg['stage_name'];
    $stageDefaultLocs[$code] = (string)($stg['default_location'] ?? '');
    $stagePartyRoles[$code] = get_processing_stage_party_role($stg);
    $orderedStageCodes[] = $code;
}
if (!isset($validStages['polish_stock'])) {
    $validStages['polish_stock'] = 'Polish Stock';
    $stageDefaultLocs['polish_stock'] = 'Surat';
    $stagePartyRoles['polish_stock'] = null;
    $orderedStageCodes[] = 'polish_stock';
}

// Ensure Polish Return is a recognized stage in pipeline between boil and polish_stock
if (!isset($validStages['polish_return'])) {
    $validStages['polish_return'] = 'Polish Return';
    $stageDefaultLocs['polish_return'] = 'Surat';
    $stagePartyRoles['polish_return'] = null;
    $psIdx = array_search('polish_stock', $orderedStageCodes, true);
    if ($psIdx !== false) {
        array_splice($orderedStageCodes, $psIdx, 0, ['polish_return']);
    } else {
        $orderedStageCodes[] = 'polish_return';
    }
}

// Alias mapping for backward compatibility across modules
$stageAliases = [
    'lot'            => 'lot',
    'assort'         => 'assort',
    'assortment'     => 'assort',
    'galaxy'         => 'galaxy',
    '4p'             => '4p',
    'blocking'       => '4p',
    'bruting'        => '4p',
    'mfg'            => '4p',
    'ls'             => 'laser',
    'laser_sawing'   => 'laser',
    'ls_return'      => 'laser',
    'sawing'         => 'laser',
    'laser'          => 'laser',
    'qc'             => 'final_checking',
    'final_checking' => 'final_checking',
    'planning'       => 'planner',
    'planner'        => 'planner',
    'sarin'          => 'sarin',
    'sarin_final'    => 'blocking',
    'bruting'        => 'blocking',
    'mfg'            => 'blocking',
    'blocking'       => 'blocking',
    'faceting'       => 'faceting',
    'mfg_polish'     => 'polishing',
    'factory'        => 'polishing',
    'polishing'      => 'polishing',
    'boil_polish'    => 'boil',
    'weekly_boil'    => 'boil',
    'boil'           => 'boil',
    'boil_return'    => 'polish_return',
    'polish_return'  => 'polish_return',
    'polish_stock'   => 'polish_stock'
];

$isNextMode = ($actionMode === 'next_stage' || $targetStage === '__NEXT__');

if (!$undoLastStage && !$isNextMode) {
    if (!array_key_exists($targetStage, $validStages) && isset($stageAliases[$targetStage])) {
        $aliasCandidate = $stageAliases[$targetStage];
        $targetStage = $aliasCandidate;
    }
    $validStages['ls'] = $validStages['ls'] ?? 'Laser Sawing';
    $validStages['factory'] = $validStages['factory'] ?? 'Polishing';
    $validStages['boil'] = $validStages['boil'] ?? 'Weekly Boil';
    $validStages['laser'] = $validStages['laser'] ?? 'Laser Sawing';
    $validStages['blocking'] = $validStages['blocking'] ?? 'Manufacturing / Blocking';
    $validStages['polishing'] = $validStages['polishing'] ?? 'Polishing';
    $validStages['final_checking'] = $validStages['final_checking'] ?? 'Final QC';
    $validStages['reassort'] = '⚡ Re-Assort (નવો લોટ)';

    if (!array_key_exists($targetStage, $validStages)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'અમાન્ય ટાર્ગેટ સ્ટેજ (Invalid target stage).']);
        exit;
    }
}

$pdo = getDbConnection();
ensure_packets_dynamic_stage_column();
$user = current_user();

// Resolve packets either by barcode or by ID list
if ($barcode !== '' && empty($packetIds)) {
    $bStmt = $pdo->prepare("
        SELECT p.*, k.kapan_code, k.kapan_name, pt.party_name as vendor_name
        FROM packets p
        JOIN kapans k ON p.kapan_id = k.id
        LEFT JOIN parties pt ON p.assigned_party_id = pt.id
        WHERE p.barcode = ? OR p.packet_no = ?
        LIMIT 1
    ");
    $bStmt->execute([$barcode, $barcode]);
    $found = $bStmt->fetch(PDO::FETCH_ASSOC);
    if (!$found) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => "બારકોડ '{$barcode}' મળ્યો નથી."]);
        exit;
    }
    $packets = [$found];
} else {
    if (empty($packetIds)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'ઓછામાં ઓછો ૧ હીરો / પેકેટ પસંદ કરો.']);
        exit;
    }
    $placeholders = implode(',', array_fill(0, count($packetIds), '?'));
    $pStmt = $pdo->prepare("
        SELECT p.*, k.kapan_code, k.kapan_name, pt.party_name as vendor_name
        FROM packets p
        JOIN kapans k ON p.kapan_id = k.id
        LEFT JOIN parties pt ON p.assigned_party_id = pt.id
        WHERE p.id IN ({$placeholders})
        ORDER BY p.id ASC
    ");
    $pStmt->execute($packetIds);
    $packets = $pStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($packets)) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'પસંદ કરેલ પેકેટ્સ મળ્યા નથી.']);
        exit;
    }
}

// Lot-stage guard: individual Pcs weight is mandatory before moving forward.
$lotStageCodes = [];
foreach ($activeStages as $stg) {
    $code = strtolower(trim((string)$stg['stage_code']));
    $name = strtolower(trim((string)$stg['stage_name']));
    if ($code === 'lot' || str_contains($name, 'lot')) {
        $lotStageCodes[] = $code;
    }
}
if (empty($lotStageCodes)) {
    $lotStageCodes[] = 'lot';
}

$packetPresentWeightsRaw = $_POST['packet_present_weights'] ?? $jsonData['packet_present_weights'] ?? [];
if (is_string($packetPresentWeightsRaw)) {
    $packetPresentWeightsDecoded = json_decode($packetPresentWeightsRaw, true);
    $packetPresentWeights = is_array($packetPresentWeightsDecoded) ? $packetPresentWeightsDecoded : [];
} else {
    $packetPresentWeights = is_array($packetPresentWeightsRaw) ? $packetPresentWeightsRaw : [];
}

$lotWithoutWeight = [];
foreach ($packets as $pkt) {
    $oldStage = strtolower(trim((string)($pkt['current_stage'] ?? '')));
    $destStage = $isNextMode
        ? resolve_next_stage_code($oldStage, $orderedStageCodes, $stageAliases)
        : strtolower($targetStage);

    $pId = (int)$pkt['id'];
    $pktWeight = max(
        (float)($packetPresentWeights[$pId] ?? 0),
        (float)($pkt['weight'] ?? 0),
        (float)($pkt['current_weight'] ?? 0),
        (float)($pkt['polish_weight'] ?? 0)
    );
    if (in_array($oldStage, $lotStageCodes, true) && $destStage !== $oldStage && $pktWeight <= 0) {
        $lotWithoutWeight[] = (string)($pkt['packet_no'] ?: ($pkt['diamond_no'] ?: '#' . $pkt['id']));
    }
}

if (!$undoLastStage && !empty($lotWithoutWeight)) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Lot stage માં વજન ફરજિયાત છે. આગળના/બીજા stage માં જવા પહેલાં Pcs weight નાખો: ' . implode(', ', $lotWithoutWeight)
    ]);
    exit;
}

$assignedPartyId = (int)($_POST['assigned_party_id'] ?? $jsonData['assigned_party_id'] ?? 0);
$assignedFactoryType = trim((string)($_POST['assigned_factory_type'] ?? $jsonData['assigned_factory_type'] ?? ''));
$polishBillingType = trim((string)($_POST['polish_billing_type'] ?? $jsonData['polish_billing_type'] ?? ''));
$requireUnassigned = (string)($_POST['require_unassigned'] ?? $jsonData['require_unassigned'] ?? '') === '1';
$customLocation  = trim((string)($_POST['current_location'] ?? $jsonData['current_location'] ?? ''));
$remarks         = trim((string)($_POST['remarks'] ?? $jsonData['remarks'] ?? ''));
$returnDate      = trim((string)($_POST['return_date'] ?? $jsonData['return_date'] ?? ''));
$presentWeight   = (float)($_POST['present_weight'] ?? $jsonData['present_weight'] ?? 0);
$polishWeight    = (float)($_POST['polish_weight'] ?? $jsonData['polish_weight'] ?? 0);

$packetPresentWeightsRaw = $_POST['packet_present_weights'] ?? $jsonData['packet_present_weights'] ?? [];
if (is_string($packetPresentWeightsRaw)) {
    $packetPresentWeightsDecoded = json_decode($packetPresentWeightsRaw, true);
    $packetPresentWeights = is_array($packetPresentWeightsDecoded) ? $packetPresentWeightsDecoded : [];
} else {
    $packetPresentWeights = is_array($packetPresentWeightsRaw) ? $packetPresentWeightsRaw : [];
}
$packetReturnDatesRaw = $_POST['packet_return_dates'] ?? $jsonData['packet_return_dates'] ?? [];
if (is_string($packetReturnDatesRaw)) {
    $packetReturnDatesDecoded = json_decode($packetReturnDatesRaw, true);
    $packetReturnDates = is_array($packetReturnDatesDecoded) ? $packetReturnDatesDecoded : [];
} else {
    $packetReturnDates = is_array($packetReturnDatesRaw) ? $packetReturnDatesRaw : [];
}

$packetPolishWeightsRaw = $_POST['packet_polish_weights'] ?? $jsonData['packet_polish_weights'] ?? [];
if (is_string($packetPolishWeightsRaw)) {
    $packetPolishWeightsDecoded = json_decode($packetPolishWeightsRaw, true);
    $packetPolishWeights = is_array($packetPolishWeightsDecoded) ? $packetPolishWeightsDecoded : [];
} else {
    $packetPolishWeights = is_array($packetPolishWeightsRaw) ? $packetPolishWeightsRaw : [];
}

$predictedShape = trim((string)($_POST['predicted_shape'] ?? $jsonData['predicted_shape'] ?? ''));
$packetPredictedShapesRaw = $_POST['packet_predicted_shapes'] ?? $jsonData['packet_predicted_shapes'] ?? [];
if (is_string($packetPredictedShapesRaw)) {
    $packetPredictedShapesDecoded = json_decode($packetPredictedShapesRaw, true);
    $packetPredictedShapes = is_array($packetPredictedShapesDecoded) ? $packetPredictedShapesDecoded : [];
} else {
    $packetPredictedShapes = is_array($packetPredictedShapesRaw) ? $packetPredictedShapesRaw : [];
}

$predictedPolishWeight = isset($_POST['predicted_polish_weight']) ? (float)$_POST['predicted_polish_weight'] : (isset($jsonData['predicted_polish_weight']) ? (float)$jsonData['predicted_polish_weight'] : null);
$packetPredictedPolishWeightsRaw = $_POST['packet_predicted_polish_weights'] ?? $jsonData['packet_predicted_polish_weights'] ?? [];
if (is_string($packetPredictedPolishWeightsRaw)) {
    $packetPredictedPolishWeightsDecoded = json_decode($packetPredictedPolishWeightsRaw, true);
    $packetPredictedPolishWeights = is_array($packetPredictedPolishWeightsDecoded) ? $packetPredictedPolishWeightsDecoded : [];
} else {
    $packetPredictedPolishWeights = is_array($packetPredictedPolishWeightsRaw) ? $packetPredictedPolishWeightsRaw : [];
}

if ($requireUnassigned) {
    foreach ($packets as $packet) {
        $isActive = (
            ($packet['status'] ?? '') === 'in_process'
            || in_array(($packet['diamond_status'] ?? ''), ['available', 'assigned_to_jangad', 'in_process', 'partially_returned'], true)
        )
            && ($packet['current_stage'] ?? '') !== 'polish_stock'
            && !in_array(($packet['status'] ?? ''), ['completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted'], true)
            && empty($packet['is_reassorted']);
        if (!empty($packet['assigned_party_id']) || !$isActive) {
            http_response_code(409);
            echo json_encode([
                'success' => false,
                'message' => 'પસંદ કરેલ packet હવે unassigned નથી અથવા active processingમાં નથી. List refresh કરીને ફરી પસંદ કરો.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

$partyName = '';
$partyCity = '';
if ($assignedPartyId > 0) {
    $ptStmt = $pdo->prepare("SELECT party_name, city, status FROM parties WHERE id = ?");
    $ptStmt->execute([$assignedPartyId]);
    $pRow = $ptStmt->fetch(PDO::FETCH_ASSOC);
    if ($pRow) {
        if (($pRow['status'] ?? 'active') === 'blocked') {
            echo json_encode([
                'success' => false,
                'error'   => "આ પાર્ટી/યુનિટ '{$pRow['party_name']}' બ્લોક (Blocked) કરેલ છે. તેમને કામ સોંપી શકાશે નહીં."
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $partyName = (string)$pRow['party_name'];
        $partyCity = (string)($pRow['city'] ?? '');
    } else {
        $assignedPartyId = 0;
    }
}

/**
 * Resolve exact next active stage code for a packet's current stage
 */
function resolve_next_stage_code(string $currentStage, array $orderedStageCodes, array $stageAliases): ?string {
    $idx = array_search($currentStage, $orderedStageCodes, true);
    if ($idx === false) {
        $normCur = $stageAliases[$currentStage] ?? $currentStage;
        foreach ($orderedStageCodes as $i => $code) {
            if (($stageAliases[$code] ?? $code) === $normCur) {
                $idx = $i;
                break;
            }
        }
    }
    if ($idx === false) {
        return $orderedStageCodes[1] ?? ($orderedStageCodes[0] ?? null);
    }
    return $orderedStageCodes[$idx + 1] ?? null;
}

/**
 * Apply atomic stage + party transition on one packet inside an active transaction
 */
function apply_packet_stage_transition(
    PDO $pdo,
    array $packet,
    string $destStage,
    int $assignedPartyId,
    string $assignedFactoryType,
    string $partyName,
    string $partyCity,
    string $customLocation,
    string $remarks,
    array $validStages,
    array $stageDefaultLocs,
    array $stagePartyRoles,
    array $user,
    string $returnDate = '',
    float $presentWeight = 0,
    string $polishBillingType = '',
    float $polishWeight = 0,
    string $expectedShape = '',
    float $predictedPolishWeight = 0
): array {
    $packetId = (int)$packet['id'];
    $oldStage = (string)($packet['current_stage'] ?? 'galaxy');

    $locationMap = [
        'galaxy'         => 'Galaxy',
        'planner'        => 'Surat',
        'sarin'          => 'Surat',
        'ls'             => 'LS',
        'laser'          => 'LS',
        'laser_sawing'   => 'LS',
        'sarin_final'    => 'Surat',
        'factory'        => 'Katargam Karkhanu',
        'blocking'       => 'Katargam Karkhanu',
        'polishing'      => 'Katargam Karkhanu',
        'boil'           => 'Surat',
        'weekly_boil'    => 'Surat',
        'final_checking' => 'Surat',
        'polish_return'  => 'Surat',
        'polish_stock'   => 'Surat'
    ];
    $newLocation = !empty($customLocation)
        ? $customLocation
        : (!empty($partyCity)
            ? $partyCity
            : (!empty($stageDefaultLocs[$destStage])
                ? $stageDefaultLocs[$destStage]
                : ($locationMap[$destStage] ?? ($packet['current_location'] ?: 'Surat'))));

    $destStage = trim($destStage);
    if ($destStage === '') {
        throw new \RuntimeException('ટાર્ગેટ સ્ટેજ ખાલી હોઈ શકે નહીં.');
    }

    if ($presentWeight > 0) {
        $packet['current_weight'] = $presentWeight;
        $packet['weight'] = $presentWeight;
        // Do NOT overwrite original_weight; original_weight must remain the initial diamond carat weight
    } else {
        $existingWeight = max(
            (float)($packet['current_weight'] ?? 0),
            (float)($packet['weight'] ?? 0),
            (float)($packet['original_weight'] ?? 0)
        );
        if ($existingWeight <= 0) {
            $wStmt = $pdo->prepare("SELECT weight, original_weight, current_weight, kapan_id FROM packets WHERE id = ?");
            $wStmt->execute([$packetId]);
            $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
            if ($wRow) {
                $dbWt = max(
                    (float)($wRow['current_weight'] ?? 0),
                    (float)($wRow['weight'] ?? 0),
                    (float)($wRow['original_weight'] ?? 0)
                );
                if ($dbWt > 0) {
                    $presentWeight = $dbWt;
                } elseif (!empty($wRow['kapan_id'])) {
                    $kStmt = $pdo->prepare("SELECT total_weight, total_pcs, avg_weight FROM kapans WHERE id = ?");
                    $kStmt->execute([(int)$wRow['kapan_id']]);
                    $kRow = $kStmt->fetch(PDO::FETCH_ASSOC);
                    if ($kRow && (int)($kRow['total_pcs'] ?? 0) > 0 && (float)($kRow['total_weight'] ?? 0) > 0) {
                        $presentWeight = round((float)$kRow['total_weight'] / (int)$kRow['total_pcs'], 3);
                    } elseif (!empty($kRow['avg_weight']) && (float)$kRow['avg_weight'] > 0) {
                        $presentWeight = (float)$kRow['avg_weight'];
                    }
                }
            }
        } else {
            $presentWeight = $existingWeight;
        }
        $packet['current_weight'] = $presentWeight;
        $packet['weight'] = $presentWeight;
    }

    $lsStatus = $packet['ls_status'] ?? 'pending';
    if (in_array($destStage, ['ls', 'laser', 'laser_sawing', 'sawing'], true)) {
        $lsStatus = 'pending';
    } elseif (in_array($oldStage, ['ls', 'laser', 'laser_sawing', 'sawing'], true)) {
        $lsStatus = 'completed';
    }

    $packetStatus = ($destStage === 'polish_stock') ? 'in_polish_stock' : 'in_process';
    if ($polishWeight > 0) {
        $packet['polish_weight'] = $polishWeight;
        $outputWeight = $polishWeight;
    } else {
        $outputWeight = (float)($packet['polish_weight'] ?? 0) > 0
            ? (float)$packet['polish_weight']
            : (float)($packet['current_weight'] ?? $packet['weight'] ?? 0);
        if ($outputWeight <= 0 && $presentWeight > 0) {
            $outputWeight = $presentWeight;
        }
        if ($outputWeight <= 0 && (float)($packet['weight'] ?? 0) > 0) {
            $outputWeight = (float)$packet['weight'];
        }
    }
    if (strtolower($destStage) === 'factory' && $outputWeight <= 0 && $presentWeight <= 0) {
        throw new \InvalidArgumentException('Factory stage માટે હાજર વજન ફરજિયાત છે.');
    }

    // Determine candidate party and validate against parties table
    $candidatePartyId = $assignedPartyId;
    $validPartyId = null;
    $validPartyName = '';
    $assignedFactoryTypeToSave = null;

    $isRepairing = in_array(strtolower($destStage), ['repairing', 'repairing_polished', 'repair'], true);
    if ($isRepairing) {
        $prevFactory = get_packet_previous_factory($pdo, $packetId);
        if ($prevFactory && !empty($prevFactory['party_id'])) {
            $candidatePartyId = (int)$prevFactory['party_id'];
            $partyName = (string)$prevFactory['party_name'];
            $partyCity = (string)($prevFactory['city'] ?? '');
        }
    }

    if (strtolower($oldStage) === 'polished'
        && in_array(strtolower($destStage), ['boil', 'weekly_boil', 'boil_polish'], true)) {
        if (in_array(strtolower($polishBillingType), ['scap', 'coating', 'normal'], true)) {
            $assignedFactoryTypeToSave = strtolower($polishBillingType);
        } else {
            $pktId = (int)$packet['id'];
            $pktWt = (float)($packet['polish_weight'] ?? 0) > 0 ? (float)$packet['polish_weight'] : (float)($packet['current_weight'] ?? $packet['weight']);
            $pPartyId = (int)($packet['assigned_party_id'] ?? 0);
            $labourInfo = get_packet_factory_labour_info($pdo, $pktId, $pktWt, $pPartyId > 0 ? $pPartyId : null);
            $assignedFactoryTypeToSave = !empty($labourInfo['auto_type']) ? $labourInfo['auto_type'] : 'normal';
        }
    }
    $requiredDestRole = $stagePartyRoles[$destStage] ?? null;
    if ($requiredDestRole !== null && $candidatePartyId <= 0) {
        // Auto-fallback to first matching party for this stage instead of failing
        $autoStmt = $pdo->prepare("SELECT id, party_name, city FROM parties WHERE (status != 'blocked' OR status IS NULL) AND (party_type = ? OR roles LIKE ?) ORDER BY id ASC LIMIT 1");
        $autoStmt->execute([$requiredDestRole, '%' . $requiredDestRole . '%']);
        $autoPt = $autoStmt->fetch(PDO::FETCH_ASSOC);
        if ($autoPt) {
            $candidatePartyId = (int)$autoPt['id'];
            $partyName = (string)$autoPt['party_name'];
            $partyCity = (string)($autoPt['city'] ?? '');
        } else {
            throw new \InvalidArgumentException('આ ટાર્ગેટ સ્ટેજ માટે પાર્ટી / કારખાનું પસંદ કરવું ફરજિયાત છે.');
        }
    }

    if ($candidatePartyId > 0) {
        $chkStmt = $pdo->prepare("SELECT id, party_name, party_type, roles FROM parties WHERE id = ?");
        $chkStmt->execute([$candidatePartyId]);
        $partyRow = $chkStmt->fetch(PDO::FETCH_ASSOC);
        if (!$partyRow) {
            throw new \InvalidArgumentException('પસંદ કરેલ પાર્ટી મળી નથી. ફરીથી પાર્ટી પસંદ કરો.');
        }
        $requiredRole = $stagePartyRoles[$destStage] ?? null;
        if ($requiredRole !== null
            && !in_array($requiredRole, get_party_processing_roles($partyRow), true)) {
            throw new \InvalidArgumentException('પસંદ કરેલ પાર્ટી આ ટાર્ગેટ સ્ટેજ માટે માન્ય નથી. યોગ્ય સ્ટેજની પાર્ટી પસંદ કરો.');
        }
        $validPartyId = (int)$partyRow['id'];
        $validPartyName = (string)$partyRow['party_name'];
        if ($requiredRole === 'outsource_factory' && strtolower($destStage) === 'polished') {
            $factoryTypeResolution = resolve_outsource_factory_type(
                $pdo,
                $validPartyId,
                $outputWeight,
                $assignedFactoryType !== ''
                    ? $assignedFactoryType
                    : (($oldStage === $destStage && (int)($packet['assigned_party_id'] ?? 0) === $candidatePartyId)
                        ? (string)($packet['assigned_factory_type'] ?? '')
                        : '')
            );
            if ($factoryTypeResolution['needs_selection']) {
                $matchedTypes = array_map('strtoupper', $factoryTypeResolution['matched_types']);
                $typeText = $matchedTypes !== [] ? implode(' અથવા ', $matchedTypes) : 'SCAP, Coating અથવા Normal';
                throw new \InvalidArgumentException("આ વજન માટે {$typeText}માંથી કારખાનાનો ભાવ પ્રકાર પસંદ કરો.");
            }
            if ($factoryTypeResolution['type'] === '') {
                throw new \InvalidArgumentException('આ વજન માટે Factory Size Range મળ્યું નથી.');
            }
            $assignedFactoryTypeToSave = $factoryTypeResolution['type'];
        }
        $validPartyId = (int)$partyRow['id'];
        $validPartyName = (string)$partyRow['party_name'];
    }

    $effectivePartyName = $partyName !== '' ? $partyName : ($validPartyName ?: (string)($packet['vendor_name'] ?? ''));

    $targetPacketPartyId = $validPartyId;
    $rateSnapshot = null;
    if ($validPartyId !== null) {
        $rateWeight = (float)($packet['current_weight'] ?? 0);
        if ($rateWeight <= 0) {
            $rateWeight = (float)($packet['weight'] ?? 0);
        }
        $rateSnapshot = get_outsource_packet_rate_snapshot(
            $pdo,
            $validPartyId,
            [
                'stage_code' => $destStage,
                'default_category' => $stagePartyRoles[$destStage] ?? '',
            ],
            $rateWeight,
            max(0, (int)($packet['pcs'] ?? 0)),
            (string)($assignedFactoryTypeToSave ?? '')
        );
    }
    $rateSnapshotJson = $rateSnapshot === null
        ? null
        : json_encode($rateSnapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $upd = $pdo->prepare("UPDATE packets SET
        current_stage = ?,
        current_location = ?,
        assigned_party_id = ?,
        assigned_factory_type = ?,
        ls_status = ?,
        status = ?,
        current_weight = CASE WHEN ? > 0 THEN ? WHEN ? > 0 THEN ? ELSE current_weight END,
        weight = CASE WHEN ? > 0 THEN ? WHEN ? > 0 THEN ? ELSE weight END,
        polish_weight = CASE WHEN ? > 0 THEN ? ELSE polish_weight END,
        expected_shape = CASE WHEN ? != '' THEN ? ELSE expected_shape END,
        predicted_polish_weight = CASE WHEN ? > 0 THEN ? ELSE predicted_polish_weight END
        WHERE id = ?");
    $upd->execute([
        $destStage, $newLocation, $targetPacketPartyId, $assignedFactoryTypeToSave, $lsStatus, $packetStatus,
        $presentWeight, $presentWeight, $polishWeight, $polishWeight,
        $presentWeight, $presentWeight, $polishWeight, $polishWeight,
        $polishWeight, $polishWeight,
        $expectedShape, $expectedShape,
        $predictedPolishWeight, $predictedPolishWeight,
        $packetId
    ]);

    if ($polishWeight > 0 && in_array(strtolower($destStage), ['polished', 'polish_stock'], true)) {
        $prevPolishWeight = (float)($packet['polish_weight'] ?? 0);
        $kapanId = (int)($packet['kapan_id'] ?? 0);
        if ($kapanId > 0) {
            if ($prevPolishWeight <= 0) {
                $pdo->prepare("UPDATE kapans SET total_polish_weight = total_polish_weight + ?, total_polish_pcs = total_polish_pcs + 1 WHERE id = ?")
                    ->execute([$polishWeight, $kapanId]);
            } elseif ($polishWeight !== $prevPolishWeight) {
                $delta = $polishWeight - $prevPolishWeight;
                $pdo->prepare("UPDATE kapans SET total_polish_weight = total_polish_weight + ? WHERE id = ?")
                    ->execute([$delta, $kapanId]);
            }
            $pdo->prepare("UPDATE kapans SET
                yield_percentage = IF(total_weight > 0, ROUND((total_polish_weight / total_weight) * 100, 2), 0),
                cost_per_carat = IF(total_polish_weight > 0, ROUND(total_cost / total_polish_weight, 2), 0)
                WHERE id = ?")->execute([$kapanId]);
        }
    }

    $histDetails = "Stage changed from {$oldStage} to {$destStage}"
        . ($effectivePartyName ? " (કારખાનું: {$effectivePartyName})" : '')
        . ($isRepairing ? " [રીપેરિંગ - કોઈ વધારાનો ચાર્જ નહીં]" : '')
        . ($remarks ? " - {$remarks}" : '');

    $snapshotCost = $isRepairing ? 0.00 : (float)($rateSnapshot['amount'] ?? 0.00);

    $hist = $pdo->prepare("INSERT INTO packet_process_history
                           (packet_id, stage, action, party_id, input_weight, output_weight, tops_weight, cost, outsource_rate_snapshot, details, logged_by)
                           VALUES (?, ?, 'Stage & Workshop Update', ?, ?, ?, 0.000, ?, ?, ?, ?)");
    $hist->execute([
        $packetId,
        $destStage,
        $validPartyId, // Null when no party assigned, prevents FK 1452 violation
        $packet['weight'],
        $outputWeight,
        $snapshotCost,
        $rateSnapshotJson,
        $histDetails,
        $user['id']
    ]);

    $availWeight = get_diamond_current_available_weight($packetId);
    record_diamond_stage_return($packetId, $oldStage, $availWeight, 'loss', 0.0, 0.0, 0.0, 'Surat Stock', "Stage updated from {$oldStage}", $returnDate);
    // Ensure packet stage assignment keeps the updated stage and location
    $pdo->prepare("UPDATE packets SET current_stage = ?, current_location = ?, status = ? WHERE id = ?")
        ->execute([$destStage, $newLocation, $packetStatus, $packetId]);
    record_diamond_stage_assignment(
        $packetId,
        $destStage,
        $validStages[$destStage] ?? ucfirst($destStage),
        $validPartyId ?? 0,
        $effectivePartyName,
        0,
        '',
        0,
        (float)$availWeight,
        $newLocation,
        !empty($remarks) ? $remarks : "Stage assigned to {$destStage}" . ($effectivePartyName ? " ({$effectivePartyName})" : '')
    );

    $syncedPolishStockId = 0;
    if ($destStage === 'polish_stock') {
        $syncedPolishStockId = sync_packet_to_polish_stock($packetId, (float)$outputWeight, $packet['expected_shape'] ?: null);
    }

    return [
        'packet_id'       => $packetId,
        'packet_no'       => (string)($packet['packet_no'] ?: ($packet['diamond_no'] ?: '#' . $packetId)),
        'barcode'         => (string)($packet['barcode'] ?? ''),
        'kapan_code'      => (string)($packet['kapan_code'] ?? ''),
        'kapan_name'      => (string)($packet['kapan_name'] ?? ''),
        'weight'          => round((float)$availWeight, 3),
        'old_stage'       => $oldStage,
        'new_stage'       => $destStage,
        'new_stage_title' => $validStages[$destStage] ?? ucfirst($destStage),
        'old_party_id'    => (int)($packet['assigned_party_id'] ?? 0),
        'old_factory_type'=> (string)($packet['assigned_factory_type'] ?? ''),
        'old_location'    => (string)($packet['current_location'] ?? ''),
        'party_id'        => $validPartyId,
        'factory_type'    => $assignedFactoryTypeToSave,
        'party_name'      => $effectivePartyName,
        'new_location'    => $newLocation,
        'polish_stock_id' => $syncedPolishStockId,
    ];
}

try {
    $pdo->beginTransaction();

    $splitPartsRaw = $_POST['split_parts'] ?? $jsonData['split_parts'] ?? [];
    if (is_string($splitPartsRaw) && trim($splitPartsRaw) !== '') {
        $decodedSplitParts = json_decode($splitPartsRaw, true);
        $splitPartsRaw = is_array($decodedSplitParts) ? $decodedSplitParts : [];
    }

    if (is_array($splitPartsRaw) && $splitPartsRaw !== [] && !$undoLastStage) {
        if (count($packets) !== 1) {
            throw new \InvalidArgumentException('Sarin diamond splitting માટે એક સમયે માત્ર એક diamond પસંદ કરો.');
        }
        $parentPacket = $packets[0];
        $parentStage = strtolower(trim((string)($parentPacket['current_stage'] ?? '')));
        if ($parentStage !== 'sarin') {
            throw new \InvalidArgumentException('Diamond splitting માત્ર Sarin stage પર કરી શકાય.');
        }

        $parentId = (int)$parentPacket['id'];
        $parentDiamondNo = trim((string)($parentPacket['diamond_no'] ?: ($parentPacket['packet_no'] ?: ('#' . $parentId))));
        $parentDepth = (int)($parentPacket['split_depth'] ?? 0);

        $childStmt = $pdo->prepare("
            SELECT diamond_no
            FROM packets
            WHERE parent_diamond_id = ?
            ORDER BY id ASC
        ");
        $childStmt->execute([$parentId]);
        $existingChildren = $childStmt->fetchAll(PDO::FETCH_COLUMN);

        $usedSuffixes = [];
        foreach ($existingChildren as $existingChildNo) {
            $prefix = $parentDiamondNo . '.';
            if (str_starts_with((string)$existingChildNo, $prefix)) {
                $usedSuffixes[strtoupper(substr((string)$existingChildNo, strlen($prefix)))] = true;
            }
        }

        $nextSuffixIndex = 2;
        $makeSuffix = static function (int $index): string {
            $result = '';
            $number = $index - 1;
            while ($number >= 0) {
                $result = chr(65 + ($number % 26)) . $result;
                $number = intdiv($number, 26) - 1;
            }
            return $result;
        };
        $validParts = [];
        foreach ($splitPartsRaw as $splitPart) {
            $weight = is_array($splitPart)
                ? round((float)($splitPart['weight'] ?? 0), 3)
                : 0.0;
            if ($weight > 0) {
                $validParts[] = $weight;
            }
        }
        if ($validParts === []) {
            throw new \InvalidArgumentException('Split કરેલા ભાગોનું વજન દાખલ કરો.');
        }

        $maxPartWeight = (float)($parentPacket['current_weight'] ?? $parentPacket['weight'] ?? 0);
        $splitTotalWeight = array_sum($validParts);
        if ($maxPartWeight > 0 && $splitTotalWeight > $maxPartWeight + 0.001) {
            throw new \InvalidArgumentException('Split ભાગોનું કુલ વજન ಮೂಲ diamond વજન કરતાં વધારે નથી શકે.');
        }

        $insertPart = $pdo->prepare("
            INSERT INTO packets (
                kapan_id, packet_no, barcode, pcs, weight, current_stage, current_location,
                assigned_party_id, assigned_factory_type, diamond_status, diamond_no,
                parent_diamond_id, parent_diamond_no, rough_purchase_id, rough_number,
                assort_task_id, assort_part_id, assort_number, kapan_number,
                original_weight, current_weight, split_depth, status, created_at
            ) VALUES (
                ?, ?, ?, 1, ?, ?, ?, ?, ?, 'available', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'in_process', NOW()
            )
        ");

        $createdChildren = [];
        foreach ($validParts as $partWeight) {
            do {
                $suffix = $makeSuffix($nextSuffixIndex);
                $nextSuffixIndex++;
            } while (isset($usedSuffixes[$suffix]));

            $usedSuffixes[$suffix] = true;
            $childDiamondNo = $parentDiamondNo . '.' . $suffix;
            $childPacketNo = $childDiamondNo;
            $childBarcode = generate_next_code('BAR', 'packets', 'barcode');

            $insertPart->execute([
                (int)$parentPacket['kapan_id'],
                $childPacketNo,
                $childBarcode,
                $partWeight,
                $parentStage,
                (string)($parentPacket['current_location'] ?: 'Surat'),
                (int)($parentPacket['assigned_party_id'] ?? 0) ?: null,
                (string)($parentPacket['assigned_factory_type'] ?? '') ?: null,
                $childDiamondNo,
                $parentId,
                $parentDiamondNo,
                (int)($parentPacket['rough_purchase_id'] ?? 0) ?: null,
                (string)($parentPacket['rough_number'] ?? '') ?: null,
                (int)($parentPacket['assort_task_id'] ?? 0) ?: null,
                (int)($parentPacket['assort_part_id'] ?? 0) ?: null,
                (string)($parentPacket['assort_number'] ?? '') ?: null,
                (string)($parentPacket['kapan_number'] ?? '') ?: null,
                $partWeight,
                $partWeight,
                $parentDepth + 1
            ]);
            $createdChildren[] = $childDiamondNo;
        }

        $pdo->prepare("
            UPDATE packets
            SET diamond_status = 'split',
                pcs = 0,
                weight = 0.000,
                original_weight = 0.000,
                current_weight = 0.000
            WHERE id = ?
        ")->execute([$parentId]);

        log_activity(
            'Diamond Parts Split',
            'Process',
            $parentId,
            "{$parentDiamondNo} split into " . implode(', ', $createdChildren)
        );
    }

    if (!$undoLastStage && $targetStage !== 'reassort') {
        $missingReturnDates = [];
        $validatedPacketReturnDates = [];
        $sarinToFactoryErrors = [];
        $missingPolishBillingTypes = [];
        foreach ($packets as &$packet) {
            $packetIdForDate = (int)$packet['id'];
            $oldPacketStage = strtolower(trim((string)($packet['current_stage'] ?? '')));
            $resolvedDestStage = $isNextMode
                ? strtolower(trim((string)resolve_next_stage_code($oldPacketStage, $orderedStageCodes, $stageAliases)))
                : strtolower(trim((string)$targetStage));

            $isOldSarin = in_array($oldPacketStage, ['sarin', 'sarine', 'planning', 'planner', 'sarin_final'], true);
            $isDestFactory = in_array($resolvedDestStage, ['factory', 'polishing', 'mfg', 'mfg_polish', 'blocking', 'faceting'], true);
            $isSarinToFactory = $isOldSarin && $isDestFactory;

            if ($isSarinToFactory) {
                // 1. Predicted Shape
                $candidateShape = trim((string)($packetPredictedShapes[$packetIdForDate] ?? $predictedShape ?: ($packet['expected_shape'] ?? '')));

                // 2. Predicted Polish Weight
                $candidatePredPolishWt = 0.0;
                if (isset($packetPredictedPolishWeights[$packetIdForDate]) && trim((string)$packetPredictedPolishWeights[$packetIdForDate]) !== '') {
                    $candidatePredPolishWt = round((float)$packetPredictedPolishWeights[$packetIdForDate], 3);
                } elseif ($predictedPolishWeight !== null && (float)$predictedPolishWeight > 0) {
                    $candidatePredPolishWt = round((float)$predictedPolishWeight, 3);
                } else {
                    $candidatePredPolishWt = round((float)($packet['predicted_polish_weight'] ?? 0), 3);
                }

                // 3. Recent Weight
                $candidateRecentWt = 0.0;
                if (isset($packetPresentWeights[$packetIdForDate]) && trim((string)$packetPresentWeights[$packetIdForDate]) !== '') {
                    $candidateRecentWt = round((float)$packetPresentWeights[$packetIdForDate], 3);
                } elseif ($presentWeight > 0 && count($packets) === 1) {
                    $candidateRecentWt = round((float)$presentWeight, 3);
                } else {
                    $candidateRecentWt = round(max((float)($packet['current_weight'] ?? 0), (float)($packet['weight'] ?? 0), (float)($packet['original_weight'] ?? 0)), 3);
                }

                $pktLabel = (string)($packet['packet_no'] ?: ($packet['diamond_no'] ?: ('#' . $packetIdForDate)));
                $missingFields = [];
                if ($candidateShape === '') {
                    $missingFields[] = 'Predicted Shape (આકાર)';
                }
                if ($candidatePredPolishWt <= 0) {
                    $missingFields[] = 'Predicted Polish Weight (અંદાજિત પોલિશ વજન > 0)';
                }
                if ($candidateRecentWt <= 0) {
                    $missingFields[] = 'Recent Weight (હાજર વજન > 0)';
                }

                if (!empty($missingFields)) {
                    $sarinToFactoryErrors[] = "• પેકેટ {$pktLabel}: " . implode(', ', $missingFields);
                } else {
                    $pdo->prepare("
                        UPDATE packets 
                        SET expected_shape = ?, 
                            predicted_polish_weight = ?, 
                            current_weight = ?,
                            weight = ?
                        WHERE id = ?
                    ")->execute([$candidateShape, $candidatePredPolishWt, $candidateRecentWt, $candidateRecentWt, $packetIdForDate]);
                    $packet['expected_shape'] = $candidateShape;
                    $packet['predicted_polish_weight'] = $candidatePredPolishWt;
                    $packet['current_weight'] = $candidateRecentWt;
                    $packet['weight'] = $candidateRecentWt;
                }
            }
            $isPolishedToBilling = $oldPacketStage === 'polished'
                && in_array(strtolower(trim($targetStage)), ['boil', 'weekly_boil', 'boil_polish'], true);
            if ($isPolishedToBilling) {
                $pktId = (int)$packet['id'];
                $pktWt = (float)($packet['polish_weight'] ?? 0) > 0 ? (float)$packet['polish_weight'] : (float)($packet['current_weight'] ?? $packet['weight']);
                $pPartyId = (int)($packet['assigned_party_id'] ?? 0);
                $labourInfo = get_packet_factory_labour_info($pdo, $pktId, $pktWt, $pPartyId > 0 ? $pPartyId : null);
                if (!empty($labourInfo['requires_choice'])) {
                    if (!in_array(strtolower($polishBillingType), ['coating', 'normal'], true)) {
                        $missingPolishBillingTypes[] = (string)($packet['packet_no'] ?: ('#' . $pktId));
                    }
                } else {
                    if (empty($polishBillingType)) {
                        $polishBillingType = !empty($labourInfo['auto_type']) ? $labourInfo['auto_type'] : (!empty($packet['assigned_factory_type']) ? $packet['assigned_factory_type'] : 'normal');
                    }
                }
            }
            $packetIdForDate = (int)$packet['id'];
            $candidateDate = trim((string)($packetReturnDates[$packetIdForDate] ?? $returnDate));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidateDate)) {
                $dateStmt = $pdo->prepare("
                    SELECT return_date
                    FROM diamond_stage_history
                    WHERE packet_id = ?
                      AND stage_code = ?
                      AND return_date IS NOT NULL
                      AND return_date != ''
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $dateStmt->execute([$packetIdForDate, (string)$packet['current_stage']]);
                $candidateDate = (string)$dateStmt->fetchColumn();
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidateDate)) {
                $dateStmt = $pdo->prepare("
                    SELECT return_date
                    FROM diamond_stage_history
                    WHERE packet_id = ?
                      AND return_date IS NOT NULL
                      AND return_date != ''
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $dateStmt->execute([$packetIdForDate]);
                $candidateDate = (string)$dateStmt->fetchColumn();
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $candidateDate)) {
                $candidateDate = date('Y-m-d');
            }
            $validatedPacketReturnDates[$packetIdForDate] = $candidateDate;
        }
        unset($packet);

        if (!empty($sarinToFactoryErrors)) {
            throw new \InvalidArgumentException(
                "સરીન (Sarin) માંથી ફેક્ટરી (Factory) માં મોકલવા માટે આ 3 વિગતો (Predicted Shape, Predicted Polish Weight અને Recent Weight) હોવી ફરજિયાત છે:\n" .
                implode("\n", $sarinToFactoryErrors)
            );
        }

        if ($missingPolishBillingTypes !== []) {
            throw new \InvalidArgumentException(
                'Polishedથી Boiling મોકલતા પહેલાં Pcs/Coating/Normal ભાવ પ્રકાર પસંદ કરો: ' .
                implode(', ', $missingPolishBillingTypes)
            );
        }
    }

    if ($undoLastStage) {
        if (count($packets) !== 1) {
            throw new \InvalidArgumentException('એક સમયે માત્ર એક packetનું છેલ્લું stage Undo કરી શકાય.');
        }

        $packet = $packets[0];
        $packetId = (int)$packet['id'];
        $currentStage = strtolower(trim((string)($packet['current_stage'] ?? '')));

        $historyStmt = $pdo->prepare("
            SELECT stage_code, party_id, party_name, outgoing_location, receiving_location
            FROM diamond_stage_history
            WHERE packet_id = ?
              AND stage_code IS NOT NULL
              AND stage_code != ''
            ORDER BY id DESC
        ");
        $historyStmt->execute([$packetId]);
        $historyRows = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

        $distinctStages = [];
        foreach ($historyRows as $historyRow) {
            $historyStage = strtolower(trim((string)$historyRow['stage_code']));
            if ($historyStage === '') continue;
            if (!in_array($historyStage, $distinctStages, true)) {
                $distinctStages[] = $historyStage;
            }
        }

        $previousStage = '';
        $previousPartyId = 0;
        $previousPartyName = '';
        $previousLocation = '';
        foreach ($distinctStages as $historyStage) {
            if ($historyStage !== $currentStage) {
                $previousStage = $historyStage;
                break;
            }
        }

        if ($previousStage === '' && count($distinctStages) >= 2) {
            $previousStage = $distinctStages[1];
        }

        if ($previousStage === '') {
            $previousStage = 'lot';
        }

        foreach ($historyRows as $historyRow) {
            if (strtolower(trim((string)$historyRow['stage_code'])) === $previousStage) {
                $previousPartyId = (int)($historyRow['party_id'] ?? 0);
                $previousPartyName = (string)($historyRow['party_name'] ?? '');
                $previousLocation = (string)($historyRow['receiving_location'] ?: ($historyRow['outgoing_location'] ?? ''));
                break;
            }
        }

        if ($previousPartyId <= 0) {
            $previousHistoryStmt = $pdo->prepare("
                SELECT party_id, outsource_rate_snapshot
                FROM packet_process_history
                WHERE packet_id = ? AND stage = ?
                ORDER BY id DESC LIMIT 1
            ");
            $previousHistoryStmt->execute([$packetId, $previousStage]);
            $previousHistory = $previousHistoryStmt->fetch(PDO::FETCH_ASSOC);
            if ($previousHistory) {
                $previousPartyId = (int)($previousHistory['party_id'] ?? 0);
            }
        }

        $factoryType = '';
        $snapshotStmt = $pdo->prepare("
            SELECT outsource_rate_snapshot
            FROM packet_process_history
            WHERE packet_id = ? AND stage = ? AND outsource_rate_snapshot IS NOT NULL
            ORDER BY id DESC LIMIT 1
        ");
        $snapshotStmt->execute([$packetId, $previousStage]);
        $snapshotJson = (string)$snapshotStmt->fetchColumn();
        if ($snapshotJson !== '') {
            $snapshotData = json_decode($snapshotJson, true);
            if (is_array($snapshotData)) {
                $factoryType = (string)($snapshotData['factory_type'] ?? '');
            }
        }
        if (!in_array($factoryType, ['scap', 'coating', 'normal'], true)
            && strtolower($previousStage) !== 'factory') {
            $factoryType = '';
        }

        $undoResult = apply_packet_stage_transition(
            $pdo,
            $packet,
            $previousStage,
            $previousPartyId,
            $factoryType,
            $previousPartyName,
            '',
            $previousLocation,
            'Stage change undo - previous stage restore',
            $validStages,
            $stageDefaultLocs,
            $stagePartyRoles,
            $user,
            '',
            0
        );

        $pdo->commit();
        log_activity(
            'Packet Stage Undo',
            'Process',
            $packetId,
            "Undid {$undoResult['old_stage']} to {$undoResult['new_stage']} for {$undoResult['packet_no']}"
        );

        echo json_encode([
            'success' => true,
            'message' => "સ્ટેજ Undo થઈને '{$undoResult['new_stage_title']}' પર પાછું આવ્યું.",
            'updated_count' => 1,
            'packet_id' => $packetId,
            'packet_no' => $undoResult['packet_no'],
            'old_stage' => $undoResult['old_stage'],
            'new_stage' => $undoResult['new_stage'],
            'new_stage_title' => $undoResult['new_stage_title'],
            'party_name' => $undoResult['party_name'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($requireUnassigned) {
        $lockedPlaceholders = implode(',', array_fill(0, count($packetIds), '?'));
        $lockStmt = $pdo->prepare("
            SELECT id, assigned_party_id, current_stage, status, diamond_status, is_reassorted
            FROM packets
            WHERE id IN ({$lockedPlaceholders})
            FOR UPDATE
        ");
        $lockStmt->execute($packetIds);
        $lockedPackets = $lockStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($lockedPackets) !== count($packetIds)) {
            throw new \InvalidArgumentException('એક અથવા વધુ પસંદ કરેલા packets હવે ઉપલબ્ધ નથી.');
        }
        foreach ($lockedPackets as $lockedPacket) {
            $isActive = (
                $lockedPacket['status'] === 'in_process'
                || in_array($lockedPacket['diamond_status'], ['available', 'assigned_to_jangad', 'in_process', 'partially_returned'], true)
            )
                && $lockedPacket['current_stage'] !== 'polish_stock'
                && !in_array($lockedPacket['status'], ['completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted'], true)
                && empty($lockedPacket['is_reassorted']);
            if (!empty($lockedPacket['assigned_party_id']) || !$isActive) {
                throw new \InvalidArgumentException('પસંદ કરેલ packet હવે unassigned નથી અથવા active processingમાં નથી. List refresh કરીને ફરી પસંદ કરો.');
            }
        }
    }

    if ($targetStage === 'reassort') {
        $boilReturnStages = ['boil', 'boil_return', 'polish_return', 'boil_polish', 'weekly_boil'];
        $invalidPkts = [];
        foreach ($packets as $p) {
            $st = strtolower(trim((string)($p['current_stage'] ?? '')));
            if (!in_array($st, $boilReturnStages, true)) {
                $invalidPkts[] = ($p['packet_no'] ?? '#' . $p['id']) . " (" . ($p['current_stage'] ?? '-') . ")";
            }
        }
        if (!empty($invalidPkts)) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'માત્ર બોઇલ રિટર્ન (Boil Return) થયેલા હીરા જ Re-Assort થઈ શકે છે. નીચેના હીરા અન્ય સ્ટેજમાં હોવાથી Re-Assort થઈ શકે નહીં: ' . implode(', ', $invalidPkts)
            ]);
            exit;
        }

        $pktIdList = array_map(fn($p) => (int)$p['id'], $packets);
        $lotNo = trim((string)($_POST['reassort_lot_no'] ?? $jsonData['reassort_lot_no'] ?? ''));
        if ($lotNo === '') {
            $lotNo = generate_next_reassort_lot_no();
        }
        $lotRate = max(0.0, (float)($_POST['reassort_lot_rate'] ?? $jsonData['reassort_lot_rate'] ?? 0));
        $returnDate = date('Y-m-d');
        $notes = trim((string)($_POST['remarks'] ?? $jsonData['remarks'] ?? 'Kanban Stage Re-Assort Exit'));

        $existingBatchId = null;
        foreach ($packets as $p) {
            if (!empty($p['boil_batch_id'])) {
                $existingBatchId = (int)$p['boil_batch_id'];
                break;
            }
        }

        $res = process_boil_return_to_reassort($existingBatchId, $pktIdList, $lotNo, $returnDate, $notes, $user['id'] ?? null, $lotRate);
        $pdo->commit();

        log_activity('Packet Stage Re-Assort', 'Process', $pktIdList[0], "Moved " . count($pktIdList) . " packets to Re-Assort Lot {$res['lot_no']}");

        echo json_encode([
            'success'         => true,
            'message'         => count($pktIdList) . " હીરા જૂની કાપનમાંથી નીકળી નવા Re-Assort લોટ '{$res['lot_no']}' માં ટ્રાન્સફર થયા!",
            'updated_count'   => count($pktIdList),
            'reassort_lot_id' => $res['reassort_lot_id'],
            'lot_no'          => $res['lot_no'],
            'redirect_url'    => BASE_URL . '/modules/assort/create.php?reassort_lot_id=' . $res['reassort_lot_id'],
        ]);
        exit;
    }

    $updatedPackets = [];
    $skippedCount = 0;

    foreach ($packets as $pkt) {
        $oldStage = (string)($pkt['current_stage'] ?? 'galaxy');
        $destStage = $isNextMode
            ? resolve_next_stage_code($oldStage, $orderedStageCodes, $stageAliases)
            : $targetStage;

        if ($destStage === null) {
            $skippedCount++;
            continue;
        }
        $factoryTypeChanged = ($stagePartyRoles[$destStage] ?? null) === 'outsource_factory'
            && $assignedPartyId > 0
            && $assignedFactoryType !== (string)($pkt['assigned_factory_type'] ?? '');
        if ($oldStage === $destStage
            && ($assignedPartyId === 0 || $assignedPartyId === (int)($pkt['assigned_party_id'] ?? 0))
            && !$factoryTypeChanged) {
            $skippedCount++;
            continue;
        }

        $pktPartyId = $assignedPartyId;
        $pktPartyName = $partyName;
        $pktPartyCity = $partyCity;
        if (in_array(strtolower($destStage), ['repairing', 'repairing_polished', 'repair'], true)) {
            $prevFactory = get_packet_previous_factory($pdo, (int)$pkt['id']);
            if ($prevFactory && !empty($prevFactory['party_id'])) {
                $pktPartyId = (int)$prevFactory['party_id'];
                $pktPartyName = (string)$prevFactory['party_name'];
                $pktPartyCity = (string)($prevFactory['city'] ?? '');
            }
        }

        $pktShape = trim((string)($packetPredictedShapes[(int)$pkt['id']] ?? (count($packets) === 1 ? $predictedShape : '')));
        $pktPredPolish = (float)($packetPredictedPolishWeights[(int)$pkt['id']] ?? (count($packets) === 1 ? ($predictedPolishWeight ?? 0) : 0));

        $res = apply_packet_stage_transition(
            $pdo,
            $pkt,
            $destStage,
            $pktPartyId,
            $assignedFactoryType,
            $pktPartyName,
            $pktPartyCity,
            $customLocation,
            $remarks,
            $validStages,
            $stageDefaultLocs,
            $stagePartyRoles,
            $user,
            (string)($validatedPacketReturnDates[(int)$pkt['id']] ?? $packetReturnDates[(int)$pkt['id']] ?? $returnDate),
            (float)($packetPresentWeights[(int)$pkt['id']] ?? (count($packets) === 1 ? $presentWeight : (float)($pkt['current_weight'] ?? $pkt['weight'] ?? 0))),
            $polishBillingType,
            (float)($packetPolishWeights[(int)$pkt['id']] ?? $polishWeight),
            $pktShape,
            $pktPredPolish
        );
        $updatedPackets[] = $res;
    }

    $pdo->commit();

    $updatedCount = count($updatedPackets);
    if ($updatedCount === 0) {
        $infoMsg = $isNextMode
            ? 'પસંદ કરેલ હીરા પહેલેથી આખરી સ્ટેજ (Polish Stock) પર છે.'
            : 'પેકેટ પહેલેથી આ જ સ્ટેજ અને કારખાનામાં છે.';
        echo json_encode([
            'success'         => true,
            'message'         => $infoMsg,
            'updated_count'   => 0,
            'skipped_count'   => $skippedCount,
            'updated_packets' => [],
            'packet_id'       => (int)($packets[0]['id'] ?? 0),
            'packet_no'       => (string)($packets[0]['packet_no'] ?? ''),
            'old_stage'       => (string)($packets[0]['current_stage'] ?? ''),
            'new_stage'       => (string)($packets[0]['current_stage'] ?? ''),
        ]);
        exit;
    }

    if ($updatedCount === 1) {
        $first = $updatedPackets[0];
        log_activity('Packet Stage Updated', 'Process', $first['packet_id'], "Moved {$first['packet_no']} from {$first['old_stage']} to {$first['new_stage']}" . ($partyName ? " via {$partyName}" : ''));
        $successMsg = ($first['new_stage'] === 'polish_stock')
            ? "પેકેટ {$first['packet_no']} પોલિશ કમ્પ્લીટ થઈને Polish Stock માં જમા થઈ ગયું છે!"
            : "પેકેટ {$first['packet_no']} '{$first['new_stage_title']}'" . ($first['party_name'] ? " ({$first['party_name']})" : '') . " માં ટ્રાન્સફર થયું.";
        echo json_encode(array_merge([
            'success'         => true,
            'message'         => $successMsg,
            'updated_count'   => 1,
            'skipped_count'   => $skippedCount,
            'updated_packets' => $updatedPackets,
        ], $first));
    } else {
        $totWt = array_sum(array_column($updatedPackets, 'weight'));
        $stageSummary = $isNextMode ? 'આગળના સ્ટેજ' : ($validStages[$targetStage] ?? $targetStage);
        log_activity('Bulk Packet Stage Updated', 'Process', $updatedPackets[0]['packet_id'], "Moved {$updatedCount} packets (" . number_format($totWt, 3) . " ct) to {$stageSummary}");
        $successMsg = "{$updatedCount} હીરા (" . number_format($totWt, 3) . " ct) સફળતાપૂર્વક '{$stageSummary}' માં ટ્રાન્સફર થઈ ગયા!"
            . ($skippedCount > 0 ? " ({$skippedCount} પહેલેથી પૂર્ણ હતા)" : '');
        echo json_encode([
            'success'         => true,
            'message'         => $successMsg,
            'updated_count'   => $updatedCount,
            'skipped_count'   => $skippedCount,
            'updated_packets' => $updatedPackets,
        ]);
    }
} catch (\Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code($ex instanceof \InvalidArgumentException ? 400 : 500);
    echo json_encode([
        'success' => false,
        'message' => 'સ્ટેજ અપડેટ કરવામાં ક્ષતિ: ' . $ex->getMessage(),
    ]);
}
exit;
