<?php
/**
 * Job Work Stock Report (કયા જોબ વર્કમાં કેટલો સ્ટોક છે તે)
 * Kasyap Diamond ERP - Surat & Mumbai
 * Real-time breakdown of diamonds/packets across manufacturing stages & parties
 */

declare(strict_types=1);

$pageTitle = 'જોબવર્ક વાઇઝ સ્ટોક (Job Work Stock Report)';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/csrf.php';
require_once __DIR__ . '/../../includes/helpers.php';

require_login();

if (($_GET['view'] ?? '') === 'outsource') {
    header('Location: ' . BASE_URL . '/modules/parties/index.php?type=outsource');
    exit;
}

$pdo = getDbConnection();
ensure_packets_dynamic_stage_column();

// Auto-heal and keep weight, original_weight, current_weight consistent and non-zero
try {
    $pdo->exec("
        UPDATE packets
        SET current_weight = CASE WHEN COALESCE(current_weight, 0) <= 0 THEN weight ELSE current_weight END,
            original_weight = CASE WHEN COALESCE(original_weight, 0) <= 0 THEN weight ELSE original_weight END
        WHERE COALESCE(weight, 0) > 0 AND (COALESCE(current_weight, 0) <= 0 OR COALESCE(original_weight, 0) <= 0)
    ");
    $pdo->exec("
        UPDATE packets
        SET weight = CASE WHEN COALESCE(weight, 0) <= 0 THEN current_weight ELSE weight END,
            original_weight = CASE WHEN COALESCE(original_weight, 0) <= 0 THEN current_weight ELSE original_weight END
        WHERE COALESCE(current_weight, 0) > 0 AND (COALESCE(weight, 0) <= 0 OR COALESCE(original_weight, 0) <= 0)
    ");
    $pdo->exec("
        UPDATE packets
        SET weight = (SELECT ROUND(k.total_weight / k.total_pcs, 3) FROM kapans k WHERE k.id = packets.kapan_id),
            original_weight = (SELECT ROUND(k.total_weight / k.total_pcs, 3) FROM kapans k WHERE k.id = packets.kapan_id),
            current_weight = (SELECT ROUND(k.total_weight / k.total_pcs, 3) FROM kapans k WHERE k.id = packets.kapan_id)
        WHERE (COALESCE(weight, 0) <= 0 AND COALESCE(current_weight, 0) <= 0 AND COALESCE(original_weight, 0) <= 0)
          AND kapan_id IN (SELECT id FROM kapans WHERE total_pcs > 0 AND total_weight > 0)
    ");
} catch (\Throwable $e) {
    // Non-fatal
}

// Batch edit original Pcs weights directly from Job Work Stock.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'update_packet_original_weights')) {
    validate_csrf();
    $weights = $_POST['packet_original_weights'] ?? [];
    $presentWeights = $_POST['packet_present_weights'] ?? [];
    $returnDates = $_POST['packet_return_dates'] ?? [];
    $predictedShapes = $_POST['packet_predicted_shapes'] ?? [];
    $predictedPolishWeights = $_POST['packet_predicted_polish_weights'] ?? [];
    $polishWeights = $_POST['packet_polish_weights'] ?? [];
    $assignedParties = $_POST['packet_assigned_parties'] ?? [];
    $splitParts = $_POST['split_weights'] ?? [];
    $updatedCount = 0;

    $allPacketIds = array_unique(array_filter(array_map('intval', array_merge(
        is_array($weights) ? array_keys($weights) : [],
        is_array($presentWeights) ? array_keys($presentWeights) : [],
        is_array($returnDates) ? array_keys($returnDates) : [],
        is_array($predictedShapes) ? array_keys($predictedShapes) : [],
        is_array($predictedPolishWeights) ? array_keys($predictedPolishWeights) : [],
        is_array($polishWeights) ? array_keys($polishWeights) : [],
        is_array($assignedParties) ? array_keys($assignedParties) : []
    ))));

    if (empty($allPacketIds) && empty($splitParts)) {
        set_flash('error', 'કોઈ ફેરફાર ભરાયો નથી.');
    } else {
        try {
            $pdo->beginTransaction();

            $updateStmt = $pdo->prepare("
                UPDATE packets
                SET weight = ?, original_weight = ?, current_weight = ?
                WHERE id = ? AND kapan_id = ?
            ");

            $affectedKapanIds = [];
            foreach ($allPacketIds as $packetId) {
                if ($packetId <= 0) continue;

                $packetStmt = $pdo->prepare("
                    SELECT id, kapan_id, current_stage, packet_no, diamond_no, assigned_party_id,
                           weight, original_weight, current_weight, expected_shape, predicted_polish_weight, polish_weight
                    FROM packets
                    WHERE id = ? LIMIT 1
                ");
                $packetStmt->execute([$packetId]);
                $packet = $packetStmt->fetch(PDO::FETCH_ASSOC);
                if (!$packet) continue;

                $kapanId = (int)$packet['kapan_id'];
                $stageCode = strtolower(trim((string)$packet['current_stage']));
                $rowChanged = false;

                // 1. Actual Weight (if submitted)
                if (isset($weights[$packetId]) && trim((string)$weights[$packetId]) !== '') {
                    $weight = round((float)$weights[$packetId], 3);
                    $oldWeight = isset($packet['weight']) ? round((float)$packet['weight'], 3) : 0.0;
                    if ($weight > 0 && abs($weight - $oldWeight) > 0.0001) {
                        $updateStmt->execute([$weight, $weight, $weight, $packetId, $kapanId]);
                        $rowChanged = true;
                    }
                }

                // 2. Recent Weight (if submitted)
                if (isset($presentWeights[$packetId]) && trim((string)$presentWeights[$packetId]) !== '') {
                    $presentWeight = round((float)$presentWeights[$packetId], 3);
                    $oldCurWeight = isset($packet['current_weight']) ? round((float)$packet['current_weight'], 3) : 0.0;
                    if ($presentWeight > 0 && abs($presentWeight - $oldCurWeight) > 0.0001) {
                        $pdo->prepare("UPDATE packets SET current_weight = ? WHERE id = ?")->execute([$presentWeight, $packetId]);
                        $rowChanged = true;
                    }
                }

                // 3. Predicted Shape (if submitted)
                if (isset($predictedShapes[$packetId])) {
                    $allowedShapes = ['Round', 'Princess', 'Emerald', 'Oval', 'Pear', 'Marquise', 'Cushion'];
                    $shape = trim((string)$predictedShapes[$packetId]);
                    $oldShape = trim((string)($packet['expected_shape'] ?? ''));
                    if ($shape !== '' && in_array($shape, $allowedShapes, true)) {
                        if ($shape !== $oldShape) {
                            $pdo->prepare("UPDATE packets SET expected_shape = ? WHERE id = ?")->execute([$shape, $packetId]);
                            $rowChanged = true;
                        }
                    } elseif ($shape === '' && $oldShape !== '') {
                        $pdo->prepare("UPDATE packets SET expected_shape = NULL WHERE id = ?")->execute([$packetId]);
                        $rowChanged = true;
                    }
                }

                // 4. Predicted Polish Weight (if submitted)
                if (isset($predictedPolishWeights[$packetId])) {
                    $rawPred = trim((string)$predictedPolishWeights[$packetId]);
                    $oldPred = isset($packet['predicted_polish_weight']) && $packet['predicted_polish_weight'] !== null
                        ? round((float)$packet['predicted_polish_weight'], 3)
                        : null;
                    if ($rawPred !== '') {
                        $val = round((float)$rawPred, 3);
                        if ($val >= 0 && ($oldPred === null || abs($val - $oldPred) > 0.0001)) {
                            $pdo->prepare("UPDATE packets SET predicted_polish_weight = ? WHERE id = ?")->execute([$val, $packetId]);
                            $rowChanged = true;
                        }
                    } elseif ($oldPred !== null && $rawPred === '') {
                        $pdo->prepare("UPDATE packets SET predicted_polish_weight = NULL WHERE id = ?")->execute([$packetId]);
                        $rowChanged = true;
                    }
                }

                // 5. Polished Weight (if submitted)
                if (array_key_exists($packetId, $polishWeights)) {
                    $rawPolWt = trim((string)$polishWeights[$packetId]);
                    if ($rawPolWt !== '') {
                        $polWt = round((float)$rawPolWt, 3);
                        $oldPolWt = isset($packet['polish_weight']) && $packet['polish_weight'] !== null
                            ? round((float)$packet['polish_weight'], 3)
                            : null;
                        if ($polWt >= 0 && ($oldPolWt === null || abs($polWt - $oldPolWt) > 0.0001)) {
                            $pdo->prepare("UPDATE packets SET polish_weight = ? WHERE id = ?")->execute([$polWt, $packetId]);
                            if ($polWt > 0 && in_array($stageCode, ['factory', 'mfg', 'mfg_polish', 'polishing', 'polished'], true)) {
                                $pdo->prepare("UPDATE packets SET current_weight = ? WHERE id = ?")->execute([$polWt, $packetId]);
                            }
                            $rowChanged = true;
                        }
                    }
                }

                // 6. Assigned Party (e.g. Galaxy Assign Name)
                if (isset($assignedParties[$packetId])) {
                    $newPartyId = (int)$assignedParties[$packetId];
                    if ($newPartyId > 0 && $newPartyId !== (int)($packet['assigned_party_id'] ?? 0)) {
                        $pdo->prepare("UPDATE packets SET assigned_party_id = ? WHERE id = ?")->execute([$newPartyId, $packetId]);
                        $chkP = $pdo->prepare("SELECT party_name FROM parties WHERE id = ?");
                        $chkP->execute([$newPartyId]);
                        $pName = (string)$chkP->fetchColumn();

                        $histStmt = $pdo->prepare("SELECT id FROM diamond_stage_history WHERE packet_id = ? AND stage_code = ? ORDER BY id DESC LIMIT 1");
                        $histStmt->execute([$packetId, (string)$packet['current_stage']]);
                        $hId = $histStmt->fetchColumn();
                        if ($hId) {
                            $pdo->prepare("UPDATE diamond_stage_history SET party_id = ?, party_name = ? WHERE id = ?")->execute([$newPartyId, $pName, (int)$hId]);
                        }
                        $rowChanged = true;
                    }
                }

                // 7. Return Date (if submitted)
                if (array_key_exists($packetId, $returnDates)) {
                    $rawReturnDate = trim((string)$returnDates[$packetId]);
                    $returnDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawReturnDate) ? $rawReturnDate : null;

                    $histStmt = $pdo->prepare("SELECT id, return_date FROM diamond_stage_history WHERE packet_id = ? AND stage_code = ? ORDER BY id DESC LIMIT 1");
                    $histStmt->execute([$packetId, (string)$packet['current_stage']]);
                    $histRow = $histStmt->fetch(PDO::FETCH_ASSOC);

                    if ($histRow) {
                        $existingRetDate = $histRow['return_date'] ? substr((string)$histRow['return_date'], 0, 10) : null;
                        if ($returnDate !== $existingRetDate) {
                            $pdo->prepare("UPDATE diamond_stage_history SET return_date = ? WHERE id = ?")->execute([$returnDate, (int)$histRow['id']]);
                            $rowChanged = true;
                        }
                    } elseif ($returnDate !== null) {
                        $dNo = $packet['diamond_no'] ?: $packet['packet_no'];
                        $pdo->prepare("
                            INSERT INTO diamond_stage_history (
                                packet_id, diamond_no, stage_code, stage_name, given_weight, received_weight,
                                assigned_date, return_date, status, notes, created_at
                            ) VALUES (?, ?, ?, ?, 0.000, 0.000, CURDATE(), ?, 'in_process', 'Table editable return date', NOW())
                        ")->execute([
                            $packetId,
                            $dNo,
                            (string)$packet['current_stage'],
                            ucfirst(str_replace('_', ' ', (string)$packet['current_stage'])),
                            $returnDate
                        ]);
                        $rowChanged = true;
                    }
                }

                if ($rowChanged) {
                    $updatedCount++;
                    $affectedKapanIds[$kapanId] = true;
                }
            }

            if (is_array($splitParts)) {
                foreach ($splitParts as $parentId => $rawChildWeights) {
                    $parentId = (int)$parentId;
                    if ($parentId <= 0 || !is_array($rawChildWeights)) continue;

                    $parentStmt = $pdo->prepare("
                        SELECT *
                        FROM packets
                        WHERE id = ?
                        LIMIT 1
                    ");
                    $parentStmt->execute([$parentId]);
                    $parent = $parentStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$parent) continue;
                    if (strtolower(trim((string)$parent['current_stage'])) !== 'sarin') continue;

                    $validWeights = [];
                    foreach ($rawChildWeights as $rawChildWeight) {
                        $childWeight = round((float)$rawChildWeight, 3);
                        if ($childWeight > 0) $validWeights[] = $childWeight;
                    }
                    if ($validWeights === []) continue;

                    $parentNo = trim((string)($parent['diamond_no'] ?: ($parent['packet_no'] ?: ('#' . $parentId))));
                    $parentWeight = (float)($parent['current_weight'] ?? $parent['weight'] ?? 0);
                    $childWeightTotal = array_sum($validWeights);
                    if ($parentWeight > 0 && $childWeightTotal > $parentWeight + 0.001) {
                        throw new \InvalidArgumentException("{$parentNo} ના split ભાગોનું કુલ વજન મૂળ {$parentWeight} ct વજન કરતાં વધી શકશે નહીં.");
                    }

                    $childLookup = $pdo->prepare("
                        SELECT diamond_no
                        FROM packets
                        WHERE parent_diamond_id = ?
                        ORDER BY id ASC
                    ");
                    $childLookup->execute([$parentId]);
                    $usedSuffixes = [];
                    foreach ($childLookup->fetchAll(PDO::FETCH_COLUMN) as $existingChildNo) {
                        $prefix = $parentNo . '.';
                        if (str_starts_with((string)$existingChildNo, $prefix)) {
                            $usedSuffixes[strtoupper(substr((string)$existingChildNo, strlen($prefix)))] = true;
                        }
                    }

                    $makeSuffix = static function (int $index): string {
                        $number = $index - 1;
                        $result = '';
                        while ($number >= 0) {
                            $result = chr(65 + ($number % 26)) . $result;
                            $number = intdiv($number, 26) - 1;
                        }
                        return $result;
                    };

                    $insertChild = $pdo->prepare("
                        INSERT INTO packets (
                            kapan_id, packet_no, barcode, pcs, weight, original_weight, current_weight,
                            current_stage, current_location, assigned_party_id, assigned_factory_type,
                            diamond_status, diamond_no, parent_diamond_id, parent_diamond_no,
                            rough_purchase_id, rough_number, assort_task_id, assort_part_id,
                            assort_number, kapan_number, split_depth, status, created_at
                        ) VALUES (
                            ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, 'available', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'in_process', NOW()
                        )
                    ");

                    $nextIndex = 2;
                    $createdNames = [];
                    foreach ($validWeights as $childWeight) {
                        do {
                            $suffix = $makeSuffix($nextIndex++);
                        } while (isset($usedSuffixes[$suffix]));
                        $usedSuffixes[$suffix] = true;
                        $childNo = $parentNo . '.' . $suffix;
                        $barcode = generate_next_code('BAR', 'packets', 'barcode');

                        $insertChild->execute([
                            (int)$parent['kapan_id'],
                            $childNo,
                            $barcode,
                            $childWeight,
                            $childWeight,
                            $childWeight,
                            (string)$parent['current_stage'],
                            (string)($parent['current_location'] ?: 'Surat'),
                            (int)($parent['assigned_party_id'] ?? 0) ?: null,
                            (string)($parent['assigned_factory_type'] ?? '') ?: null,
                            $childNo,
                            $parentId,
                            $parentNo,
                            (int)($parent['rough_purchase_id'] ?? 0) ?: null,
                            (string)($parent['rough_number'] ?? '') ?: null,
                            (int)($parent['assort_task_id'] ?? 0) ?: null,
                            (int)($parent['assort_part_id'] ?? 0) ?: null,
                            (string)($parent['assort_number'] ?? '') ?: null,
                            (string)($parent['kapan_number'] ?? '') ?: null,
                            (int)($parent['split_depth'] ?? 0) + 1
                        ]);
                        $createdNames[] = $childNo;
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
                    $affectedKapanIds[(int)$parent['kapan_id']] = true;
                    log_activity('Diamond Parts Split', 'Process', $parentId, "{$parentNo} split into " . implode(', ', $createdNames));
                }
            }

            foreach (array_keys($affectedKapanIds) as $kapanId) {
                $sumStmt = $pdo->prepare("
                    SELECT
                        COUNT(*) AS pcs,
                        COALESCE(SUM(COALESCE(weight, 0)), 0) AS original_total,
                        COALESCE(SUM(COALESCE(current_weight, weight, 0)), 0) AS available_total
                    FROM packets
                    WHERE kapan_id = ?
                      AND COALESCE(is_reassorted, 0) = 0
                      AND status NOT IN ('reassorted')
                ");
                $sumStmt->execute([(int)$kapanId]);
                $sum = $sumStmt->fetch(PDO::FETCH_ASSOC);
                $pdo->prepare("
                    UPDATE kapans
                    SET total_pcs = ?, total_weight = ?, cost_per_carat = CASE
                        WHEN COALESCE(?, 0) > 0 THEN ROUND(COALESCE(total_cost, rough_cost, 0) / ?, 2)
                        ELSE 0
                    END
                    WHERE id = ?
                ")->execute([
                    (int)($sum['pcs'] ?? 0),
                    round((float)($sum['original_total'] ?? 0), 3),
                    round((float)($sum['available_total'] ?? 0), 3),
                    round((float)($sum['available_total'] ?? 0), 3),
                    (int)$kapanId
                ]);
            }

            $pdo->commit();
            if ($updatedCount > 0) {
                set_flash('success', "{$updatedCount} પેકેટ્સના ફેરફારો સફળતાપૂર્વક સાચવવામાં આવ્યા.");
            } else {
                set_flash('info', "બધી વિગતો પહેલેથી જ સાચવેલી છે.");
            }
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('error', $ex->getMessage());
        }

        $redirect = BASE_URL . '/modules/process/jobwork_stock.php';
        $query = [];
        if (trim((string)($_GET['stage'] ?? '')) !== '') $query['stage'] = trim((string)$_GET['stage']);
        if ((int)($_GET['kapan_id'] ?? 0) > 0) $query['kapan_id'] = (int)$_GET['kapan_id'];
        if ((int)($_GET['party_id'] ?? 0) > 0) $query['party_id'] = (int)$_GET['party_id'];
        if (trim((string)($_GET['q'] ?? '')) !== '') $query['q'] = trim((string)($_GET['q'] ?? ''));
        if (!empty($query)) {
            $redirect .= '?' . http_build_query($query);
        }
        header('Location: ' . $redirect);
        exit;
    }
}

require_once __DIR__ . '/../../includes/header.php';

// Active stages from DB
$dynamicStages = get_active_processing_stages();

// Build cards directly from active stages configured in Settings.
$stageDefinitions = [];
foreach ($dynamicStages as $stage) {
    $code = (string)($stage['stage_code'] ?? '');
    if ($code === '') continue;
    $color = trim((string)($stage['color_code'] ?? '#3b82f6'));
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
        $color = '#3b82f6';
    }
    $stageDefinitions[$code] = [
        'name' => (string)($stage['stage_name'] ?? $code),
        'gu' => (string)($stage['stage_name'] ?? $code),
        'icon' => (string)($stage['stage_icon'] ?? 'gem'),
        'color' => $color,
        'bg' => $color . '18',
        'sort_order' => (int)($stage['sort_order'] ?? 0)
    ];
}

$stageMap = [];
foreach ($stageDefinitions as $code => $definition) {
    $stageMap[$code] = $code;
}
$legacyStageMap = [
    'planning' => 'sarin',
    'planner' => 'sarin',
    'laser' => 'galaxy',
    'ls' => 'galaxy',
    'ls_return' => 'galaxy',
    'laser_sawing' => 'galaxy',
    'sawing' => 'galaxy',
    'bruting' => '4p',
    'blocking' => '4p',
    'sarin_final' => '4p',
    'faceting' => 'polishing',
    'mfg_polish' => 'polishing',
    'factory' => 'polishing',
    'qc' => 'final_grading',
    'final_checking' => 'final_grading',
    'polish_return' => 'final_grading',
    'weekly_boil' => 'boil',
    'boil_polish' => 'boil',
    'boil_return' => 'boil'
];
// Configured stage codes take precedence over legacy aliases.
$stageMap = array_merge($legacyStageMap, $stageMap);

// Filters
$filterStage = trim((string)($_GET['stage'] ?? ''));
if (isset($stageMap[$filterStage])) {
    $filterStage = $stageMap[$filterStage];
}
$filterKapan = (int)($_GET['kapan_id'] ?? 0);
$filterParty = (int)($_GET['party_id'] ?? 0);
$searchQuery = trim((string)($_GET['q'] ?? ''));

// Fetch Kapans & Parties for filter dropdowns
$kapans = $pdo->query("SELECT id, kapan_code, kapan_name FROM kapans ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$parties = $pdo->query("SELECT id, party_name, party_type FROM parties ORDER BY party_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$galaxyParties = $pdo->query("
    SELECT id, party_name 
    FROM parties 
    WHERE (party_type IN ('outsource_galaxy', 'both') OR roles LIKE '%galaxy%')
      AND (status IS NULL OR status != 'blocked')
    ORDER BY party_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

function normalize_process_stage(string $stage): string {
    $s = strtolower(trim($stage));
    if (in_array($s, ['lot', 'loting'], true)) return 'lot';
    if ($s === 'galaxy') return 'galaxy';
    if (in_array($s, ['qc_galaxy', 'galaxy_qc', 'qc', 'final_checking'], true)) return 'qc_galaxy';
    if (in_array($s, ['ls', 'laser', 'laser_sawing', 'sawing'], true)) return 'ls';
    if (in_array($s, ['sarin', 'planning', 'planner'], true)) return 'sarin';
    if (in_array($s, ['factory', 'mfg', 'mfg_polish', 'polishing', 'blocking', 'faceting'], true)) return 'factory';
    if (in_array($s, ['polished', 'polish'], true)) return 'polished';
    return $s;
}

// 1. Live Aggregates across all Job Work stages (excludes completed Polish Stock & Sold)
$stmtAgg = $pdo->query("
    SELECT 
        p.current_stage,
        COUNT(p.id) as pcs,
        COALESCE(SUM(COALESCE(p.current_weight, p.weight)), 0) as weight
    FROM packets p
    WHERE (p.status = 'in_process' OR p.diamond_status IN ('available', 'assigned_to_jangad', 'in_process', 'partially_returned'))
      AND p.current_stage != 'polish_stock'
      AND p.status NOT IN ('completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted')
      AND COALESCE(p.is_reassorted, 0) = 0
    GROUP BY p.current_stage
");
$rawAgg = $stmtAgg->fetchAll(PDO::FETCH_ASSOC);

// Map aggregate counts to standard 8 stages
$stageStats = [];
foreach ($stageDefinitions as $k => $def) {
    $stageStats[$k] = [
        'def'    => $def,
        'pcs'    => 0,
        'weight' => 0.000,
        'parties'=> []
    ];
}

$totPcs = 0;
$totWeight = 0.000;

foreach ($rawAgg as $row) {
    $dbStage = (string)($row['current_stage'] ?? '');
    $mappedKey = $stageMap[$dbStage] ?? $dbStage;
    if (!isset($stageStats[$mappedKey])) {
        $mappedKey = array_key_first($stageDefinitions);
    }
    if ($mappedKey === null) continue;
    $pcs = (int)$row['pcs'];
    $wt = (float)$row['weight'];
    
    $stageStats[$mappedKey]['pcs'] += $pcs;
    $stageStats[$mappedKey]['weight'] += $wt;
    
    $totPcs += $pcs;
    $totWeight += $wt;
}

// 2. Fetch Detailed Diamond List with optional filters
$detailSql = "
    SELECT 
        p.id,
        p.packet_no,
        p.diamond_no,
        p.barcode,
        CASE
            WHEN COALESCE(p.weight, 0) > 0 THEN p.weight
            WHEN COALESCE(p.original_weight, 0) > 0 THEN p.original_weight
            WHEN COALESCE(p.current_weight, 0) > 0 THEN p.current_weight
            ELSE 0
        END as orig_weight,
        CASE
            WHEN COALESCE(p.current_weight, 0) > 0 THEN p.current_weight
            WHEN COALESCE(p.weight, 0) > 0 THEN p.weight
            WHEN COALESCE(p.original_weight, 0) > 0 THEN p.original_weight
            ELSE 0
        END as cur_weight,
        p.current_stage,
        p.current_location,
        p.expected_shape,
        p.predicted_polish_weight,
        p.polish_weight,
        p.status,
        p.diamond_status,
        p.kapan_id,
        p.created_at as packet_created_at,
        (
            SELECT COALESCE(dsh_curr.assigned_date, DATE(dsh_curr.created_at))
            FROM diamond_stage_history dsh_curr
            WHERE dsh_curr.packet_id = p.id
              AND dsh_curr.stage_code = p.current_stage
            ORDER BY dsh_curr.id DESC
            LIMIT 1
        ) AS current_stage_issue_date,
        (
            SELECT COALESCE(dsh_lot.assigned_date, DATE(dsh_lot.created_at))
            FROM diamond_stage_history dsh_lot
            WHERE dsh_lot.packet_id = p.id
              AND dsh_lot.stage_code IN ('lot', 'loting')
            ORDER BY dsh_lot.id DESC
            LIMIT 1
        ) AS loting_date,
        (
            SELECT dsh.return_date
            FROM diamond_stage_history dsh
            WHERE dsh.packet_id = p.id
              AND dsh.stage_code = p.current_stage
              AND dsh.return_date IS NOT NULL
              AND dsh.return_date != ''
            ORDER BY dsh.id DESC
            LIMIT 1
        ) AS current_return_date,
        (
            SELECT dsh.party_id
            FROM diamond_stage_history dsh
            WHERE dsh.packet_id = p.id
              AND dsh.stage_code IN ('factory', 'outsource_factory', 'mfg', 'mfg_polish', 'polishing', 'faceting')
              AND dsh.party_id IS NOT NULL AND dsh.party_id > 0
            ORDER BY dsh.id DESC
            LIMIT 1
        ) AS previous_factory_id,
        (
            SELECT COALESCE(pt_f.party_name, dsh_f.party_name)
            FROM diamond_stage_history dsh_f
            LEFT JOIN parties pt_f ON dsh_f.party_id = pt_f.id
            WHERE dsh_f.packet_id = p.id
              AND dsh_f.stage_code IN ('factory', 'outsource_factory', 'mfg', 'mfg_polish', 'polishing', 'faceting')
              AND dsh_f.party_id IS NOT NULL AND dsh_f.party_id > 0
            ORDER BY dsh_f.id DESC
            LIMIT 1
        ) AS previous_factory_name,
        k.kapan_code,
        k.kapan_name,
        pt.id as party_id,
        pt.party_name,
        jv.id as jv_id,
        jv.jangad_no,
        jv.issue_date
    FROM packets p
    LEFT JOIN kapans k ON p.kapan_id = k.id
    LEFT JOIN parties pt ON p.assigned_party_id = pt.id
    LEFT JOIN jangad_vouchers jv ON p.jangad_id = jv.id
    WHERE (p.status = 'in_process' OR p.diamond_status IN ('available', 'assigned_to_jangad', 'in_process', 'partially_returned'))
      AND p.current_stage != 'polish_stock'
      AND p.status NOT IN ('completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted')
      AND COALESCE(p.is_reassorted, 0) = 0
";
$params = [];

if ($filterStage !== '') {
    // Find all db keys that map to this filter
    $matchingDbStages = [];
    foreach ($stageMap as $dStage => $mStage) {
        if ($mStage === $filterStage) {
            $matchingDbStages[] = $dStage;
        }
    }
    if (!empty($matchingDbStages)) {
        $inPlaceholders = implode(',', array_fill(0, count($matchingDbStages), '?'));
        $detailSql .= " AND p.current_stage IN ($inPlaceholders)";
        $params = array_merge($params, $matchingDbStages);
    }
}

if ($filterKapan > 0) {
    $detailSql .= " AND p.kapan_id = ?";
    $params[] = $filterKapan;
}

if ($filterParty > 0) {
    $detailSql .= " AND p.assigned_party_id = ?";
    $params[] = $filterParty;
}

if ($searchQuery !== '') {
    $detailSql .= " AND (p.packet_no LIKE ? OR p.diamond_no LIKE ? OR p.barcode LIKE ? OR k.kapan_name LIKE ? OR pt.party_name LIKE ?)";
    $qParam = '%' . $searchQuery . '%';
    $params[] = $qParam;
    $params[] = $qParam;
    $params[] = $qParam;
    $params[] = $qParam;
    $params[] = $qParam;
}

$detailSql .= " ORDER BY p.kapan_id DESC, p.id ASC LIMIT 500";
$stmtDetail = $pdo->prepare($detailSql);
$stmtDetail->execute($params);
$diamondRecords = $stmtDetail->fetchAll(PDO::FETCH_ASSOC);

// Count active stages with stock
$activeStageCount = 0;
foreach ($stageStats as $s) {
    if ($s['pcs'] > 0) {
        $activeStageCount++;
    }
}
?>

<!-- Finora Page Header -->
<?= render_page_header(
    'Job Work Stock',
    '',
    'boxes-stacked',
    '
    <a href="' . BASE_URL . '/modules/process/barcode_scanner.php?mode=rapid" class="btn btn-outline-primary rounded-pill">' . svg_icon('bolt', 'me-1', 14) . 'સળંગ સ્કેન</a>
    <a href="' . BASE_URL . '/modules/polish/index.php?tab=stock" class="btn btn-outline-primary rounded-pill">' . svg_icon('gem', 'me-1', 15) . 'Polish સ્ટોક</a>
    <button onclick="window.print()" class="btn btn-outline-secondary rounded-pill">' . svg_icon('print', 'me-1', 15) . 'પ્રિન્ટ</button>
    '
) ?>

<!-- Top 4 Pastel Summary Cards -->
<div class="row g-3 mb-3">
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('કુલ નંગ', number_format($totPcs) . ' Pcs', 'ઉત્પાદન હેઠળ', '', 'blue', null, '', 'gem') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('કુલ વજન', format_carat($totWeight), 'ચાલુ પ્રોસેસ', '', 'green', null, '', 'scale-balanced') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('સક્રિય સ્ટેજ', (string)$activeStageCount . ' / ' . count($stageDefinitions), 'સ્ટેજ', '', 'amber', null, '', 'layer-group') ?>
    </div>
    <div class="col-12 col-sm-6 col-md-3">
        <?= render_stat_card('જોબવર્ક પાર્ટીઓ', (string)count($parties), 'કારખાના', '', 'rose', null, '', 'users') ?>
    </div>
</div>

<!-- Job Work Stage Cards Grid: 2 Balanced Workflow Rows -->
<?php
$allStages = array_keys($stageDefinitions);
?>
<!-- Single Line: All 9 Process Stages -->
<div class="d-flex gap-2 mb-3 pb-1 flex-nowrap overflow-x-auto align-items-stretch" style="scrollbar-width: thin; -webkit-overflow-scrolling: touch;">
    <?php foreach ($allStages as $stCode): 
        if (!isset($stageStats[$stCode])) continue;
        $st = $stageStats[$stCode];
        $def = $st['def'];
        $isActiveFilter = ($filterStage === $stCode);
        $pct = $totWeight > 0 ? round(($st['weight'] / $totWeight) * 100, 1) : 0;
    ?>
        <div style="flex: 1 1 0; min-width: 128px;">
            <a href="<?= BASE_URL ?>/modules/process/jobwork_stock.php?stage=<?= urlencode($stCode) ?>" class="text-decoration-none d-block h-100">
                <div class="stat-card-finora <?= $isActiveFilter ? 'kpi-tone-blue' : 'bg-white border' ?> h-100 p-2 rounded-3 <?= ($stCode === 'polish_return') ? 'border-primary-subtle' : '' ?>" title="<?= e($def['name']) ?>" style="border-left: 3px solid <?= $def['color'] ?> !important;">
                    <div class="d-flex align-items-center justify-content-between mb-1 gap-1">
                        <div class="kpi-icon-tile rounded-2" style="width: 24px; height: 24px; background: <?= $def['bg'] ?>; color: <?= $def['color'] ?>; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center;">
                            <?= svg_icon($def['icon'], '', 12) ?>
                        </div>
                        <span class="font-mono text-muted fw-semibold" style="font-size: 0.65rem;"><?= $pct ?>%</span>
                    </div>
                    <strong class="text-dark d-block text-truncate mb-1" style="max-width: 112px; font-size: 0.72rem;"><?= e($def['name']) ?></strong>
                    <div class="d-flex justify-content-between align-items-baseline pt-1 border-top border-light-subtle">
                        <span class="text-muted font-mono" style="font-size: 0.70rem;"><?= number_format($st['pcs']) ?> Pcs</span>
                        <strong class="font-mono fw-bold" style="color: <?= $def['color'] ?>; font-size: 0.88rem;"><?= format_carat($st['weight']) ?></strong>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<?php
$jwReportKapans = [];
foreach ($diamondRecords as $pkt) {
    $kId = (int)($pkt['kapan_id'] ?? 0);
    $kName = !empty($pkt['kapan_name']) ? $pkt['kapan_name'] : 'અન્ય હીરા';
    $kCode = !empty($pkt['kapan_code']) ? $pkt['kapan_code'] : 'NO-KAPAN';
    
    if (!isset($jwReportKapans[$kId])) {
        $jwReportKapans[$kId] = [
            'kapan_id'     => $kId,
            'kapan_name'   => $kName,
            'kapan_code'   => $kCode,
            'total_pcs'    => 0,
            'total_weight' => 0.000,
            'packets'      => []
        ];
    }
    
    $pWt = (float)($pkt['cur_weight'] ?? $pkt['orig_weight']);
    $jwReportKapans[$kId]['total_pcs']++;
    $jwReportKapans[$kId]['total_weight'] += $pWt;
    $jwReportKapans[$kId]['packets'][] = $pkt;
}

// Natural sort packets ascending (1, 2, 3... 23) instead of reverse
foreach ($jwReportKapans as &$kRep) {
    usort($kRep['packets'], function ($a, $b) {
        $noA = (string)($a['packet_no'] ?: ($a['diamond_no'] ?: ''));
        $noB = (string)($b['packet_no'] ?: ($b['diamond_no'] ?: ''));
        $cmp = strnatcasecmp($noA, $noB);
        return $cmp !== 0 ? $cmp : ((int)$a['id'] <=> (int)$b['id']);
    });
}
unset($kRep);
?>

<!-- Outsource / Job Work Stage Navigation Segmented Pills -->
<?php
$stageNavList = [
    ''          => ['label' => 'બધા સ્ટેજ (All)', 'icon' => 'boxes-stacked'],
    'lot'       => ['label' => '1. Loting', 'icon' => 'box-open'],
    'galaxy'    => ['label' => '2. Galaxy', 'icon' => 'atom'],
    'qc_galaxy' => ['label' => '3. QC Galaxy', 'icon' => 'circle-check'],
    'ls'        => ['label' => '4. LS', 'icon' => 'bolt'],
    'sarin'     => ['label' => '5. Sarin', 'icon' => 'diamond'],
    'factory'   => ['label' => '6. Factory', 'icon' => 'industry'],
    'polished'  => ['label' => '7. Polished', 'icon' => 'gem']
];
$normActiveStage = normalize_process_stage($filterStage);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills gap-1 p-1 bg-white rounded-pill border shadow-2xs" style="width: fit-content; overflow-x: auto; max-width: 100%;">
        <?php foreach ($stageNavList as $stKey => $stInfo): 
            $isPillActive = ($stKey === '' && $filterStage === '') || ($stKey !== '' && $normActiveStage === $stKey);
            $pillUrl = BASE_URL . '/modules/process/jobwork_stock.php';
            $pParams = [];
            if ($stKey !== '') $pParams['stage'] = $stKey;
            if ($filterKapan > 0) $pParams['kapan_id'] = $filterKapan;
            if ($filterParty > 0) $pParams['party_id'] = $filterParty;
            if (!empty($isOutsourceView)) $pParams['view'] = 'outsource';
            if ($searchQuery !== '') $pParams['q'] = $searchQuery;
            if (!empty($pParams)) $pillUrl .= '?' . http_build_query($pParams);
        ?>
            <li class="nav-item">
                <a class="nav-link rounded-pill px-3 py-1.5 fw-bold <?= $isPillActive ? 'active shadow-sm' : 'text-dark' ?>" href="<?= e($pillUrl) ?>">
                    <?= svg_icon($stInfo['icon'], 'me-1', 13) ?><?= e($stInfo['label']) ?>
                    <?php if ($stKey !== '' && isset($stageStats[$stKey])): ?>
                        <span class="badge rounded-pill <?= $isPillActive ? 'bg-white text-primary' : 'bg-light text-dark' ?> font-mono ms-1" style="font-size: 0.70rem;"><?= (int)$stageStats[$stKey]['pcs'] ?></span>
                    <?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
    
    <div class="text-muted small">
        <?php if ($normActiveStage !== '' && isset($stageNavList[$normActiveStage])): ?>
            સ્ટેજ ફિલ્ટર: <strong class="text-primary font-mono"><?= e($stageNavList[$normActiveStage]['label']) ?></strong>
        <?php else: ?>
            કુલ: <strong><?= count($diamondRecords) ?></strong> પેકેટ્સ
        <?php endif; ?>
    </div>
</div>

<div class="finora-card mb-4">
    <div class="finora-card-header d-flex flex-wrap justify-content-between align-items-center gap-2.5 py-2.5">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <h6 class="finora-card-title mb-0 d-flex align-items-center gap-2" style="font-size: 0.92rem;">
                <?= svg_icon('boxes-stacked', 'text-primary', 16) ?>
                <span>કાપન વાઇઝ વિગત (<?= count($diamondRecords) ?>)</span>
            </h6>
            <?php if ($filterStage !== ''): ?>
                <span class="finora-pill finora-pill-blue font-mono"><?= e($stageDefinitions[$filterStage]['name'] ?? $filterStage) ?></span>
            <?php endif; ?>
            <div class="d-inline-flex gap-1 ms-1">
                <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1" onclick="toggleAllJwStockKapans(true)">
                    <?= svg_icon('angles-down', 'me-1', 11) ?>ખોલો
                </button>
                <button type="button" class="btn btn-xs btn-outline-secondary rounded-pill px-2.5 py-1" onclick="toggleAllJwStockKapans(false)">
                    <?= svg_icon('angles-up', 'me-1', 11) ?>બંધ
                </button>
            </div>
        </div>
        
        <form method="GET" action="" class="d-flex align-items-center gap-2 mb-0 flex-nowrap overflow-x-auto pb-1 pb-md-0" style="scrollbar-width: thin;">
            <div class="input-group input-group-sm" style="width: 170px; flex-shrink: 0;">
                <span class="input-group-text bg-white"><?= svg_icon('search', 'text-muted', 13) ?></span>
                <input type="text" name="q" class="form-control" placeholder="પેકેટ / બારકોડ..." value="<?= e($searchQuery) ?>">
            </div>

            <select name="stage" class="form-select form-select-sm" style="width: 120px; flex-shrink: 0;" onchange="this.form.submit()">
                <option value="">બધા સ્ટેજ</option>
                <?php foreach ($stageDefinitions as $stCode => $def): ?>
                    <option value="<?= $stCode ?>" <?= $filterStage === $stCode ? 'selected' : '' ?>>
                        <?= e($def['name']) ?> (<?= $stageStats[$stCode]['pcs'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="kapan_id" class="form-select form-select-sm" style="width: 130px; flex-shrink: 0;" onchange="this.form.submit()">
                <option value="0">બધા Kapans</option>
                <?php foreach ($kapans as $kp): ?>
                    <option value="<?= $kp['id'] ?>" <?= $filterKapan === (int)$kp['id'] ? 'selected' : '' ?>>
                        <?= e($kp['kapan_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <select name="party_id" class="form-select form-select-sm" style="width: 130px; flex-shrink: 0;" onchange="this.form.submit()">
                <option value="0">બધી પાર્ટી</option>
                <?php foreach ($parties as $pt): ?>
                    <option value="<?= $pt['id'] ?>" <?= $filterParty === (int)$pt['id'] ? 'selected' : '' ?>>
                        <?= e($pt['party_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <?php if ($filterStage !== '' || $filterKapan > 0 || $filterParty > 0 || $searchQuery !== ''): ?>
                <a href="<?= BASE_URL ?>/modules/process/jobwork_stock.php" class="btn btn-sm btn-outline-danger d-inline-flex align-items-center justify-content-center" style="width: 31px; height: 31px; flex-shrink: 0;" title="Reset Filters">
                    <?= svg_icon('xmark', '', 14) ?>
                </a>
            <?php endif; ?>
        </form>
    </div>

    <div class="p-3" style="background: #f8fafc;">
        <form method="POST" id="jobWorkOriginalWeightForm" novalidate onsubmit="return validateJobWorkSplitWeights(event);" action="<?= BASE_URL ?>/modules/process/jobwork_stock.php<?= ($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . e($_SERVER['QUERY_STRING']) : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_packet_original_weights">
        <?php if (empty($jwReportKapans)): ?>
            <div class="text-center py-5 text-muted bg-white rounded-3 border">કોઈ ડાયમંડ મળ્યા નથી.</div>
        <?php else: ?>
            <div class="d-flex flex-column gap-2.5 jobwork-stock-table-wrap" style="padding-bottom: 95px;">
                <?php 
                $repCounter = 0;
                $renderActionButtons = function(array $row, string $rNoDisplay, float $rCurWt, string $rawSt, bool $canReassort): void {
                ?>
                    <div class="d-inline-flex align-items-center gap-1">
                        <button type="button" class="btn btn-sm rounded-pill btn-outline-primary py-1 px-2.5"
                                style="font-size: 0.74rem;"
                                onclick='openQuickStageModal(<?= json_encode([
                                    "id"                     => (int)$row["id"],
                                    "packet_no"              => $rNoDisplay,
                                    "diamond_no"             => (string)($row["diamond_no"] ?? ""),
                                    "barcode"                => $row["barcode"] ?? "",
                                    "weight"                 => $rCurWt,
                                    "stage"                  => $rawSt,
                                    "location"               => $row["current_location"] ?: "Surat",
                                    "party_id"               => (int)($row["party_id"] ?? 0),
                                    "polish_weight"          => (float)($row["polish_weight"] ?? 0),
                                    "expected_shape"         => (string)($row["expected_shape"] ?? ""),
                                    "predicted_polish_weight"=> (float)($row["predicted_polish_weight"] ?? 0),
                                    "previous_factory_id"    => (int)($row["previous_factory_id"] ?? 0),
                                    "previous_factory_name"  => (string)($row["previous_factory_name"] ?? "")
                                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                            <?= svg_icon('arrows-split-up-and-left', '', 12) ?>
                            <span>સ્ટેજ</span>
                        </button>
                        <?php if ($canReassort): ?>
                            <button type="button" 
                                    class="btn btn-sm rounded-pill px-2.5 py-1 fw-bold d-inline-flex align-items-center gap-1 shadow-none bg-warning text-dark border-0" 
                                    style="font-size: 0.74rem;"
                                    title="Re-Assort કરો (નવો લોટ પાડો & કાપનમાંથી એક્ઝિટ)"
                                    onclick='openQuickReassortModal(<?= json_encode([
                                        "id"        => (int)$row["id"],
                                        "packet_no" => $rNoDisplay,
                                        "barcode"   => $row["barcode"] ?? "",
                                        "weight"    => $rCurWt,
                                        "stage"     => $rawSt,
                                        "location"  => $row["current_location"] ?: "Surat",
                                        "party_id"  => (int)($row["party_id"] ?? 0)
                                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                <?= svg_icon('fire-burner', 'text-dark', 12) ?>
                                <span>⚡ Re-Assort</span>
                            </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm rounded-pill btn-outline-secondary py-1 px-2" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" title="હિસ્ટ્રી">
                            <?= svg_icon('clock-rotate-left', '', 12) ?>
                        </button>
                    </div>
                <?php
                };

                foreach ($jwReportKapans as $kId => $kData): 
                    $repCounter++;
                    $collapseId = 'jw_rep_kapan_' . $kId;
                    $avgWt = $kData['total_pcs'] > 0 ? ($kData['total_weight'] / $kData['total_pcs']) : 0;
                    $isExpanded = ($repCounter === 1 || !empty($searchQuery));

                    // Determine stage context for this card (exact stage if filtered, or if all packets match)
                    $cardStage = normalize_process_stage($filterStage);
                    if ($cardStage === '' && !empty($kData['packets'])) {
                        $firstStage = normalize_process_stage($kData['packets'][0]['current_stage'] ?? '');
                        $allSame = true;
                        foreach ($kData['packets'] as $p) {
                            if (normalize_process_stage($p['current_stage'] ?? '') !== $firstStage) {
                                $allSame = false;
                                break;
                            }
                        }
                        if ($allSame) {
                            $cardStage = $firstStage;
                        }
                    }

                    // Total and footer colspans
                    $totalCols = match($cardStage) {
                        'lot' => 8,
                        'galaxy', 'qc_galaxy', 'ls' => 10,
                        'sarin', 'factory' => 12,
                        'polished' => 14,
                        default => 15,
                    };
                    $leftColspan = match($cardStage) {
                        'lot' => 6,
                        'galaxy', 'qc_galaxy', 'ls' => 7,
                        'sarin', 'factory' => 8,
                        'polished' => 10,
                        default => 10,
                    };
                    $rightColspan = $totalCols - $leftColspan;
                    $canBulkWeight = in_array($cardStage, ['lot', 'galaxy', 'ls', 'all'], true);
                    $canBulkReturnDate = in_array($cardStage, ['galaxy', 'qc_galaxy', 'ls', 'sarin', 'factory', 'polished', 'all'], true);
                ?>
                    <div class="card rounded-4 border overflow-hidden bg-white shadow-xs" data-erp-fullscreen-panel>
                        <div class="p-3 d-flex flex-wrap justify-content-between align-items-center jw-rep-header-bar <?= $isExpanded ? '' : 'collapsed' ?>"
                             role="button"
                             data-bs-toggle="collapse"
                             data-bs-target="#<?= $collapseId ?>"
                             aria-expanded="<?= $isExpanded ? 'true' : 'false' ?>"
                             style="cursor: pointer;">
                            
                            <div class="d-flex align-items-center gap-2.5">
                                <div class="kpi-icon-tile kpi-icon-blue" style="width: 36px; height: 36px; border-radius: 10px;">
                                    <?= svg_icon('boxes-stacked', '', 17) ?>
                                </div>
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark" style="font-size: 0.92rem;"><?= e($kData['kapan_name']) ?></h6>
                                    <small class="text-muted font-mono"><?= e($kData['kapan_code']) ?></small>
                                </div>
                            </div>

                            <div class="d-flex align-items-center gap-3 gap-md-4 mt-2 mt-md-0 flex-nowrap">
                                <div class="text-end px-2 border-end border-light-subtle">
                                    <small class="text-muted d-block font-mono" style="font-size: 0.70rem;">નંગ</small>
                                    <strong class="font-mono text-dark" style="font-size: 0.92rem;"><?= number_format($kData['total_pcs']) ?> Pcs</strong>
                                </div>
                                <div class="text-end px-2 border-end border-light-subtle">
                                    <small class="text-muted d-block font-mono" style="font-size: 0.70rem;">કુલ વજન</small>
                                    <strong class="font-mono fw-bold text-primary" style="font-size: 1.05rem;"><?= format_carat($kData['total_weight']) ?></strong>
                                </div>
                                <div class="text-end px-2 d-none d-sm-block border-end border-light-subtle">
                                    <small class="text-muted d-block font-mono" style="font-size: 0.70rem;">સરેરાશ</small>
                                    <span class="font-mono text-secondary" style="font-size: 0.85rem;"><?= format_carat($avgWt) ?></span>
                                </div>
                                <button type="button" class="btn btn-sm btn-light border px-2 py-1" onclick="toggleErpFullscreenPanel(this, event)" aria-label="Full screen" title="Full screen" aria-pressed="false">
                                    <span data-fullscreen-enter><?= svg_icon('expand', '', 15) ?></span>
                                    <span data-fullscreen-exit class="d-none"><?= svg_icon('compress', '', 15) ?></span>
                                </button>
                                <div class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 d-inline-flex align-items-center gap-1.5" style="font-size: 0.78rem; white-space: nowrap;">
                                    <span><?= $kData['total_pcs'] ?> પેકેટ્સ</span>
                                    <?= svg_icon('chevron-down', 'jw-rep-chevron', 13) ?>
                                </div>
                            </div>
                        </div>

                        <div class="collapse <?= $isExpanded ? 'show' : '' ?> jw-rep-collapse" id="<?= $collapseId ?>">
                            <div class="border-top bg-light px-3 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <label class="d-inline-flex align-items-center gap-2 small fw-semibold text-dark mb-0 cursor-pointer">
                                    <input type="checkbox" class="form-check-input mt-0 kapan-select-all"
                                           onchange="toggleKapanSelectAll(this, '<?= $collapseId ?>')">
                                    <span>બધા સિલેક્ટ કરો (<?= $kData['total_pcs'] ?>)</span>
                                </label>
                                <div class="d-inline-flex align-items-center gap-1.5">
                                    <span class="small text-muted">રેન્જ:</span>
                                    <input type="text" class="form-control form-control-sm font-mono" style="width: 120px; height: 28px; font-size: 0.76rem;"
                                           placeholder="1-10, 12"
                                           onkeydown="if(event.key==='Enter'){event.preventDefault(); applyKapanRangeSelect(this, '<?= $collapseId ?>');}">
                                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill py-0 px-2.5" style="height: 28px; font-size: 0.74rem;"
                                            onclick="applyKapanRangeSelect(this.previousElementSibling, '<?= $collapseId ?>')">ટિક કરો</button>
                                </div>
                            </div>
                            <div class="border-top p-0 bg-white">
                                <div class="table-responsive">
                                    <table class="table table-diamond jobwork-table-compact mb-0" data-stage="<?= e($cardStage) ?>">
                                        <thead>
                                            <?php if ($cardStage === 'lot'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th class="text-end" style="width: 85px;">Actual<br>Weight</th>
                                                    <th style="width: 95px;">Loting<br>Date</th>
                                                    <th class="text-center" style="width: 65px;" data-col="action">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'galaxy'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 80px;">Galaxy<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th class="text-end" style="width: 85px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 85px;">Galaxy<br>Assign</th>
                                                    <th class="text-center" style="width: 65px;" data-col="action">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'qc_galaxy'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 80px;">QC Galaxy<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th class="text-end" style="width: 85px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 85px;">QC Galaxy<br>Assign</th>
                                                    <th class="text-center" style="width: 65px;" data-col="action">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'ls'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 80px;">LS<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th class="text-end" style="width: 85px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 85px;">LS<br>Assign</th>
                                                    <th class="text-center" style="width: 65px;" data-col="action">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'sarin'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 78px;">Sarin<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th style="width: 95px;">Predicted<br>Shape</th>
                                                    <th class="text-end" style="width: 86px;">Predicted<br>Polish Wt</th>
                                                    <th class="text-end" style="width: 68px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 86px;">Recent<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 80px;">Sarin<br>Assign</th>
                                                    <th class="text-center" data-col="action" style="width: 65px;">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'factory'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 78px;">Factory<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th style="width: 80px;">Predicted<br>Shape</th>
                                                    <th class="text-end" style="width: 78px;">Predicted<br>Polish Wt</th>
                                                    <th class="text-end" style="width: 68px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 86px;">Recent<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 80px;">Factory<br>Assign</th>
                                                    <th class="text-center" data-col="action" style="width: 65px;">Action</th>
                                                </tr>
                                            <?php elseif ($cardStage === 'polished'): ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th style="width: 72px;">Lotting<br>Date</th>
                                                    <th style="width: 78px;">Polished<br>Issue Date</th>
                                                    <th style="width: 75px;">Kapan<br>No.</th>
                                                    <th style="width: 80px;">Packet<br>No.</th>
                                                    <th style="width: 75px;">Predicted<br>Shape</th>
                                                    <th class="text-end" style="width: 75px;">Predicted<br>Polish Wt</th>
                                                    <th class="text-end" style="width: 65px;">Actual<br>Weight</th>
                                                    <th class="text-end" style="width: 65px;">Recent<br>Weight</th>
                                                    <th class="text-end" style="width: 86px;">Polished<br>Weight</th>
                                                    <th class="text-end" style="width: 105px;">Return<br>Date</th>
                                                    <th style="width: 80px;">Factory<br>Assign</th>
                                                    <th class="text-center" data-col="action" style="width: 65px;">Action</th>
                                                </tr>
                                            <?php else: ?>
                                                <tr>
                                                    <th class="ps-2 text-center" style="width: 28px;"></th>
                                                    <th class="text-center" style="width: 32px;">#</th>
                                                    <th>પેકેટ /<br>ડાયમંડ</th>
                                                    <th>બારકોડ</th>
                                                    <th>સ્ટેજ</th>
                                                    <th>Predicted<br>Shape</th>
                                                    <th class="text-end">Predicted<br>Polish Wt</th>
                                                    <th class="text-end">Polished<br>Weight</th>
                                                    <th class="text-end">Diff</th>
                                                    <th class="text-end">મૂળ<br>વજન</th>
                                                    <th class="text-end">હાજર<br>વજન</th>
                                                    <th class="text-end">રિટર્ન<br>તારીખ</th>
                                                    <th>સ્થળ /<br>પાર્ટી</th>
                                                    <th>સ્થિતિ</th>
                                                    <th class="text-center" data-col="action">એક્શન</th>
                                                </tr>
                                            <?php endif; ?>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($kData['packets'] as $pIdx => $row): 
                                                $rawSt = $row['current_stage'] ?? '';
                                                $mappedSt = $stageMap[$rawSt] ?? $rawSt;
                                                $stDef = $stageDefinitions[$mappedSt] ?? ['name' => $rawSt, 'color' => '#2563eb', 'bg' => '#eff6ff'];
                                                $rNoDisplay = $row['packet_no'] ?: ($row['diamond_no'] ?: '#' . $row['id']);
                                                $rawPktNo = trim((string)$rNoDisplay);
                                                $pktParts = explode('.', $rawPktNo);
                                                if (count($pktParts) >= 3) {
                                                    $pktDisplay = implode('.', array_slice($pktParts, 2));
                                                } elseif (count($pktParts) === 2 && is_numeric($pktParts[1])) {
                                                    $pktDisplay = $pktParts[1];
                                                } else {
                                                    $cleanedPkt = preg_replace('/^(?:kapan[\s\-_]+|[a-z0-9]+[\-_]+pkt[\-_]+|pkt[\-_]+)/i', '', $rawPktNo);
                                                    $pktDisplay = ($cleanedPkt !== '' && $cleanedPkt !== $rawPktNo) ? $cleanedPkt : $rawPktNo;
                                                }
                                                $rCurWt = (float)($row['cur_weight'] > 0 ? $row['cur_weight'] : ($row['orig_weight'] > 0 ? $row['orig_weight'] : 0));
                                                $rOrigWt = (float)($row['orig_weight'] > 0 ? $row['orig_weight'] : ($row['cur_weight'] > 0 ? $row['cur_weight'] : 0));
                                                if ($rOrigWt <= 0 && !empty($kData['total_pcs']) && (int)$kData['total_pcs'] > 0 && (float)$kData['total_weight'] > 0) {
                                                    $rOrigWt = round((float)$kData['total_weight'] / (int)$kData['total_pcs'], 3);
                                                    $rCurWt = $rOrigWt;
                                                }
                                                $predictedPolishWt = (float)($row['predicted_polish_weight'] ?? 0);
                                                $storedPolishWt = (float)($row['polish_weight'] ?? 0);
                                                $isPolishedStage = strtolower(trim((string)$rawSt)) === 'polished';
                                                $showPolishDiff = $predictedPolishWt > 0 && $storedPolishWt > 0;
                                                $polishDiff = $storedPolishWt - $predictedPolishWt;
                                                $issueDateDisplay = $row['current_stage_issue_date'] ?: ($row['packet_created_at'] ? date('Y-m-d', strtotime($row['packet_created_at'])) : '—');
                                                $lotingDateDisplay = $row['loting_date'] ?: ($row['packet_created_at'] ? date('Y-m-d', strtotime($row['packet_created_at'])) : '—');
                                                $rawKName = trim((string)($kData['kapan_name'] ?: $kData['kapan_code']));
                                                $cleanKName = preg_replace('/^kapan[\s\-_]+/i', '', $rawKName);
                                                $kapanDisplay = $cleanKName !== '' ? $cleanKName : $rawKName;
                                                $canReassort = in_array(strtolower($rawSt), ['boil', 'boil_return', 'polish_return', 'boil_polish', 'weekly_boil'], true);
                                            ?>
                                                <?php if ($cardStage === 'lot'): ?>
                                                    <!-- Loting Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td>
                                                            <div class="input-group input-group-sm" style="width: 115px;">
                                                                <input type="number"
                                                                       name="packet_original_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $rOrigWt > 0 ? number_format($rOrigWt, 3, '.', '') : '' ?>"
                                                                       step="0.001" min="0" placeholder="0.000"
                                                                       class="form-control font-mono fw-bold text-end jobwork-original-weight"
                                                                       title="Actual Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="font-mono small text-secondary text-nowrap">
                                                            <?= e($lotingDateDisplay) ?>
                                                        </td>
                                                        <td class="text-nowrap" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'galaxy'): ?>
                                                    <!-- Galaxy Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td>
                                                            <div class="input-group input-group-sm" style="width: 115px;">
                                                                <input type="number"
                                                                       name="packet_original_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $rOrigWt > 0 ? number_format($rOrigWt, 3, '.', '') : '' ?>"
                                                                       step="0.001" min="0" placeholder="0.000"
                                                                       class="form-control font-mono fw-bold text-end jobwork-original-weight"
                                                                       title="Actual Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono"
                                                                   style="width: 125px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <select name="packet_assigned_parties[<?= (int)$row['id'] ?>]"
                                                                    class="form-select form-select-sm fw-semibold"
                                                                    style="min-width: 145px;"
                                                                    title="Galaxy Assign Name">
                                                                <option value="0">પસંદ કરો</option>
                                                                <?php foreach ($galaxyParties as $gp): ?>
                                                                    <option value="<?= (int)$gp['id'] ?>" <?= (int)($row['party_id'] ?? 0) === (int)$gp['id'] ? 'selected' : '' ?>>
                                                                        <?= e($gp['party_name']) ?>
                                                                    </option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </td>
                                                        <td class="text-nowrap" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'qc_galaxy'): ?>
                                                    <!-- QC Galaxy Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td class="font-mono fw-bold text-dark">
                                                            <?= $rOrigWt > 0 ? format_carat($rOrigWt) : '—' ?>
                                                        </td>
                                                        <td>
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono"
                                                                   style="width: 125px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark small"><?= e($row['party_name'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-nowrap" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'ls'): ?>
                                                    <!-- LS Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 86px;">
                                                                <input type="number"
                                                                       name="packet_original_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $rOrigWt > 0 ? number_format($rOrigWt, 3, '.', '') : '' ?>"
                                                                       step="0.001" min="0" placeholder="0.000"
                                                                       class="form-control font-mono fw-bold text-end px-1 jobwork-original-weight"
                                                                       title="Actual Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono ms-auto px-1"
                                                                   style="width: 108px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark small"><?= e($row['party_name'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-center text-nowrap px-1" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'sarin'): ?>
                                                    <!-- Sarin Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-primary rounded-pill px-2 mt-1 d-block"
                                                                    onclick='addJobWorkSplitPart(<?= (int)$row['id'] ?>, <?= json_encode($rNoDisplay, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                                                <?= svg_icon('code-fork', 'me-1', 12) ?>Part ઉમેરો
                                                            </button>
                                                        </td>
                                                        <td>
                                                            <select name="packet_predicted_shapes[<?= (int)$row['id'] ?>]"
                                                                    class="form-select form-select-sm fw-semibold"
                                                                    style="width: 95px; min-width: 90px; padding: 1px 3px; font-size: 0.76rem;"
                                                                    title="Predicted Shape">
                                                                <option value="" <?= empty($row['expected_shape']) ? 'selected' : '' ?>>પસંદ કરો</option>
                                                                <?php foreach (['Round' => 'Round Brilliant', 'Princess' => 'Princess', 'Emerald' => 'Emerald', 'Oval' => 'Oval', 'Pear' => 'Pear', 'Marquise' => 'Marquise', 'Cushion' => 'Cushion'] as $shapeValue => $shapeLabel): ?>
                                                                    <option value="<?= e($shapeValue) ?>" <?= ($row['expected_shape'] ?? '') === $shapeValue ? 'selected' : '' ?>><?= e($shapeLabel) ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 86px;">
                                                                <input type="number"
                                                                       name="packet_predicted_polish_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $predictedPolishWt > 0 ? number_format($predictedPolishWt, 3, '.', '') : '' ?>"
                                                                       step="0.001" min="0"
                                                                       class="form-control font-mono fw-bold text-end px-1"
                                                                       placeholder="0.000"
                                                                       title="Predicted Polish Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold text-dark">
                                                            <?= $rOrigWt > 0 ? format_carat($rOrigWt) : '—' ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 86px;">
                                                                <input type="number"
                                                                       name="packet_present_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                       step="0.001" min="0"
                                                                       class="form-control font-mono fw-bold text-end px-1 jobwork-present-weight"
                                                                       title="Recent Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono ms-auto px-1"
                                                                   style="width: 108px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark small"><?= e($row['party_name'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-center text-nowrap px-1" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'factory'): ?>
                                                    <!-- Factory Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td>
                                                            <span class="finora-pill finora-pill-slate"><?= e($row['expected_shape'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold <?= $predictedPolishWt > 0 ? 'text-primary' : 'text-muted' ?>">
                                                            <?= $predictedPolishWt > 0 ? format_carat($predictedPolishWt) : '—' ?>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold text-dark">
                                                            <?= $rOrigWt > 0 ? format_carat($rOrigWt) : '—' ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 86px;">
                                                                <input type="number"
                                                                       name="packet_present_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                       step="0.001" min="0"
                                                                       class="form-control font-mono fw-bold text-end px-1 jobwork-present-weight"
                                                                       title="Recent Weight">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono ms-auto px-1"
                                                                   style="width: 108px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark small"><?= e($row['party_name'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-center text-nowrap px-1" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php elseif ($cardStage === 'polished'): ?>
                                                    <!-- Polished Stage Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($lotingDateDisplay) ?>
                                                        </td>
                                                        <td class="font-mono small text-secondary">
                                                            <?= e($issueDateDisplay) ?>
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark font-mono"><?= e($kapanDisplay) ?></span>
                                                        </td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                        </td>
                                                        <td>
                                                            <span class="finora-pill finora-pill-slate"><?= e($row['expected_shape'] ?: '—') ?></span>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold <?= $predictedPolishWt > 0 ? 'text-primary' : 'text-muted' ?>">
                                                            <?= $predictedPolishWt > 0 ? format_carat($predictedPolishWt) : '—' ?>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold text-dark">
                                                            <?= $rOrigWt > 0 ? format_carat($rOrigWt) : '—' ?>
                                                        </td>
                                                        <td class="text-end font-mono fw-bold text-dark">
                                                            <?= format_carat($rCurWt) ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 86px;">
                                                                <input type="number"
                                                                       name="packet_polish_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $storedPolishWt > 0 ? number_format($storedPolishWt, 3, '.', '') : '' ?>"
                                                                       step="0.001" min="0"
                                                                       class="form-control font-mono fw-bold text-end text-success px-1"
                                                                       placeholder="0.000"
                                                                       title="Polished Weight"
                                                                       oninput="syncPacketTablePolishWeight(this, <?= (int)$row['id'] ?>)">
                                                                <span class="input-group-text font-mono small px-1 text-success fw-bold">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono ms-auto px-1"
                                                                   style="width: 108px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="Return Date">
                                                        </td>
                                                        <td>
                                                            <span class="fw-semibold text-dark small"><?= e($row['previous_factory_name'] ?: ($row['party_name'] ?: '—')) ?></span>
                                                        </td>
                                                        <td class="text-center text-nowrap px-1" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>

                                                <?php else: ?>
                                                    <!-- Comprehensive / All Stages Table Row -->
                                                    <tr>
                                                        <td class="ps-3" data-label="પસંદ">
                                                            <input type="checkbox" class="form-check-input pkt-bulk-cb"
                                                                   data-id="<?= (int)$row['id'] ?>"
                                                                   data-row-idx="<?= $pIdx + 1 ?>"
                                                                   data-packet-no="<?= e($rNoDisplay) ?>"
                                                                   data-barcode="<?= e($row['barcode'] ?? '') ?>"
                                                                   data-weight="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                   data-stage="<?= e($rawSt) ?>"
                                                                   data-location="<?= e($row['current_location'] ?: 'Surat') ?>"
                                                                   data-party-id="<?= (int)($row['party_id'] ?? 0) ?>"
                                                                   data-return-date="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   data-polish-weight="<?= number_format($storedPolishWt, 3, '.', '') ?>"
                                                                   data-predicted-shape="<?= e($row['expected_shape'] ?? '') ?>"
                                                                   data-predicted-polish-weight="<?= (float)($row['predicted_polish_weight'] ?? 0) ?>"
                                                                   onchange="syncKapanMasterCheckbox('<?= $collapseId ?>')">
                                                        </td>
                                                        <td class="text-muted font-mono small"><?= $pIdx + 1 ?></td>
                                                        <td>
                                                            <a href="javascript:void(0)" onclick="openDiamondHistoryModal(<?= (int)$row['id'] ?>)" class="text-dark text-decoration-none font-mono fw-bold" title="<?= e($rNoDisplay) ?>">
                                                                <?= e($pktDisplay) ?>
                                                            </a>
                                                            <?php if (in_array(strtolower(trim((string)$rawSt)), ['sarin', 'planning', 'planner'], true)): ?>
                                                                <button type="button"
                                                                        class="btn btn-sm btn-outline-primary rounded-pill px-2 mt-1"
                                                                        onclick='addJobWorkSplitPart(<?= (int)$row['id'] ?>, <?= json_encode($rNoDisplay, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                                                    <?= svg_icon('code-fork', 'me-1', 12) ?>Part ઉમેરો
                                                                </button>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="font-mono small text-muted"><?= e($row['barcode']) ?></td>
                                                        <td>
                                                            <span class="finora-pill" style="background: <?= $stDef['bg'] ?>; color: <?= $stDef['color'] ?>;">
                                                                <?= e($stDef['name']) ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <?php if (in_array(strtolower(trim((string)$rawSt)), ['sarin', 'planning', 'planner'], true)): ?>
                                                                <select name="packet_predicted_shapes[<?= (int)$row['id'] ?>]"
                                                                        class="form-select form-select-sm fw-semibold"
                                                                        style="min-width: 125px;">
                                                                    <option value="" <?= empty($row['expected_shape']) ? 'selected' : '' ?>>પસંદ કરો</option>
                                                                    <?php foreach (['Round' => 'Round Brilliant', 'Princess' => 'Princess', 'Emerald' => 'Emerald', 'Oval' => 'Oval', 'Pear' => 'Pear', 'Marquise' => 'Marquise', 'Cushion' => 'Cushion'] as $shapeValue => $shapeLabel): ?>
                                                                        <option value="<?= e($shapeValue) ?>" <?= ($row['expected_shape'] ?? '') === $shapeValue ? 'selected' : '' ?>><?= e($shapeLabel) ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            <?php else: ?>
                                                                <span class="finora-pill finora-pill-slate"><?= e($row['expected_shape'] ?: '—') ?></span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <?php if (in_array(strtolower(trim((string)$rawSt)), ['sarin', 'planning', 'planner'], true)): ?>
                                                                <div class="input-group input-group-sm ms-auto" style="width: 115px;">
                                                                    <input type="number"
                                                                           name="packet_predicted_polish_weights[<?= (int)$row['id'] ?>]"
                                                                           value="<?= $predictedPolishWt > 0 ? number_format($predictedPolishWt, 3, '.', '') : '' ?>"
                                                                           step="0.001" min="0"
                                                                           class="form-control font-mono fw-bold text-end"
                                                                           placeholder="0.000"
                                                                           title="Predicted Polish Weight">
                                                                    <span class="input-group-text font-mono small px-1">ct</span>
                                                                </div>
                                                            <?php else: ?>
                                                                <span class="font-mono fw-bold <?= $predictedPolishWt > 0 ? 'text-primary' : 'text-muted' ?>">
                                                                    <?= $predictedPolishWt > 0 ? format_carat($predictedPolishWt) : '—' ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <?php if (in_array(strtolower(trim((string)$rawSt)), ['factory', 'mfg', 'mfg_polish', 'polishing', 'polished'], true)): ?>
                                                                <div class="input-group input-group-sm ms-auto" style="width: 115px;">
                                                                    <input type="number"
                                                                           name="packet_polish_weights[<?= (int)$row['id'] ?>]"
                                                                           value="<?= $storedPolishWt > 0 ? number_format($storedPolishWt, 3, '.', '') : (!$isPolishedStage && $rCurWt > 0 ? number_format($rCurWt, 3, '.', '') : '') ?>"
                                                                           step="0.001" min="0"
                                                                           class="form-control font-mono fw-bold text-end text-success"
                                                                           placeholder="0.000"
                                                                           title="Polished Weight"
                                                                           oninput="syncPacketTablePolishWeight(this, <?= (int)$row['id'] ?>)">
                                                                    <span class="input-group-text font-mono small px-1 text-success fw-bold">ct</span>
                                                                </div>
                                                            <?php else: ?>
                                                                <span class="font-mono fw-bold <?= $storedPolishWt > 0 ? 'text-success' : 'text-muted' ?>">
                                                                    <?= $storedPolishWt > 0 ? format_carat($storedPolishWt) : '—' ?>
                                                                </span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end">
                                                            <span class="font-mono small jobwork-polish-diff <?= $showPolishDiff ? 'text-dark' : 'text-muted' ?>"
                                                                  data-predicted-weight="<?= number_format($predictedPolishWt, 3, '.', '') ?>">
                                                                <?= $showPolishDiff ? (($polishDiff >= 0 ? '+' : '') . number_format($polishDiff, 3, '.', '') . ' ct') : '—' ?>
                                                            </span>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 105px;">
                                                                <input type="number"
                                                                       name="packet_original_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= $rOrigWt > 0 ? number_format($rOrigWt, 3, '.', '') : '' ?>"
                                                                       data-original="<?= $rOrigWt ?>"
                                                                       data-stage="<?= e(strtolower((string)$rawSt)) ?>"
                                                                       step="0.001" min="0" placeholder="0.000"
                                                                       class="form-control font-mono fw-bold text-end jobwork-original-weight"
                                                                       title="મૂળ Pcs વજન">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <div class="input-group input-group-sm ms-auto" style="width: 105px;">
                                                                <input type="number"
                                                                       name="packet_present_weights[<?= (int)$row['id'] ?>]"
                                                                       value="<?= number_format($rCurWt, 3, '.', '') ?>"
                                                                       step="0.001" min="0"
                                                                       class="form-control font-mono fw-bold text-end jobwork-present-weight"
                                                                       title="હાજર Pcs વજન">
                                                                <span class="input-group-text font-mono small px-1">ct</span>
                                                            </div>
                                                        </td>
                                                        <td class="text-end">
                                                            <input type="date"
                                                                   name="packet_return_dates[<?= (int)$row['id'] ?>]"
                                                                   value="<?= e($row['current_return_date'] ?? '') ?>"
                                                                   class="form-control form-control-sm font-mono ms-auto"
                                                                   style="width: 135px;"
                                                                   oninput="syncPacketTableReturnDate(this, <?= (int)$row['id'] ?>)"
                                                                   title="રિટર્ન તારીખ">
                                                        </td>
                                                        <td>
                                                            <?php if (!empty($row['party_name'])): ?>
                                                                <div class="fw-semibold text-dark small"><?= e($row['party_name']) ?></div>
                                                            <?php endif; ?>
                                                            <small class="text-muted"><?= e($row['current_location'] ?: 'Surat') ?></small>
                                                        </td>
                                                        <td>
                                                            <?php if (!empty($row['jangad_no'])): ?>
                                                                <a href="<?= BASE_URL ?>/modules/jangad/view.php?id=<?= $row['jv_id'] ?>" class="finora-pill finora-pill-amber text-decoration-none font-mono"><?= e($row['jangad_no']) ?></a>
                                                            <?php else: ?>
                                                                <span class="finora-pill finora-pill-slate">પ્રોસેસમાં</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-end pe-4 text-nowrap" data-col="action">
                                                            <?php $renderActionButtons($row, $rNoDisplay, $rCurWt, $rawSt, $canReassort); ?>
                                                        </td>
                                                    </tr>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </tbody>
                                        <tfoot class="table-light border-top">
                                            <tr>
                                                <td colspan="<?= $leftColspan ?>" class="ps-3">
                                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                                        <?php if ($canBulkWeight): ?>
                                                            <strong class="small text-muted">બલ્ક મૂળ વજન:</strong>
                                                            <div class="input-group input-group-sm" style="width: 140px;">
                                                                <input type="number"
                                                                       id="bulkJobWorkOriginalWeight_<?= (int)$kId ?>"
                                                                       step="0.001"
                                                                       min="0.001"
                                                                       class="form-control font-mono fw-bold"
                                                                       placeholder="All Pcs">
                                                                <span class="input-group-text font-mono small">ct</span>
                                                            </div>
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-primary"
                                                                    onclick="applyBulkJobWorkWeight(<?= (int)$kId ?>, false)">
                                                                All
                                                            </button>
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-secondary"
                                                                    onclick="applyBulkJobWorkWeight(<?= (int)$kId ?>, true)">
                                                                Blank
                                                            </button>
                                                        <?php endif; ?>

                                                        <?php if ($canBulkReturnDate): ?>
                                                            <strong class="small text-muted ms-<?= $canBulkWeight ? '2' : '0' ?>">બલ્ક રિટર્ન તારીખ:</strong>
                                                            <input type="date"
                                                                   id="bulkJobWorkReturnDate_<?= (int)$kId ?>"
                                                                   class="form-control form-control-sm font-mono"
                                                                   style="width: 140px;">
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-primary"
                                                                    onclick="applyBulkJobWorkReturnDate(<?= (int)$kId ?>, false)">
                                                                સિલેક્ટેડ All Date
                                                            </button>
                                                            <button type="button"
                                                                    class="btn btn-sm btn-outline-secondary"
                                                                    onclick="applyBulkJobWorkReturnDate(<?= (int)$kId ?>, true)">
                                                                સિલેક્ટેડ Blank Date
                                                            </button>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                                <td colspan="<?= $rightColspan ?>" class="text-end pe-3">
                                                    <button type="submit" class="btn btn-sm btn-success px-3 fw-bold">
                                                        <?= svg_icon('check', 'me-1') ?>Save
                                                    </button>
                                                </td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        </form>

        <!-- Floating Action Save Bar (Bottom Right Abstract) -->
        <div class="jobwork-floating-save-container position-fixed end-0 bottom-0 p-3 p-md-4" style="z-index: 1060; pointer-events: none;">
            <div class="shadow-lg rounded-pill p-1.5 bg-white border border-2 border-primary-subtle d-inline-flex align-items-center gap-2" style="pointer-events: auto;">
                <button type="submit" form="jobWorkOriginalWeightForm" class="btn btn-primary rounded-pill px-4 py-2 fw-bold d-inline-flex align-items-center gap-2 shadow-sm">
                    <?= svg_icon('floppy-disk', '', 17) ?>
                    <span style="font-size: 0.95rem;">બધા ફેરફારો સાચવો (Save All)</span>
                </button>
                <span class="badge bg-light text-muted border rounded-pill px-2.5 py-1.5 me-2 d-none d-md-inline-block font-mono small" title="Keyboard Shortcut: Ctrl + S">Ctrl + S</span>
            </div>
        </div>
    </div>
</div>

<script>
window.escapeHtml = window.escapeHtml || function(value) {
    const div = document.createElement('div');
    div.textContent = String(value ?? '');
    return div.innerHTML;
};

window.validateJobWorkSplitWeights = function(event) {
    try {
        const dynamicRows = document.querySelectorAll('.jobwork-dynamic-split-row');
        if (!dynamicRows || dynamicRows.length === 0) return true;

        const grouped = {};
        dynamicRows.forEach(function(row) {
            const parentId = row.getAttribute('data-parent-id');
            if (parentId) {
                if (!grouped[parentId]) grouped[parentId] = [];
                grouped[parentId].push(row);
            }
        });

        for (const parentId in grouped) {
            const parentRow = document.querySelector('button[onclick*="addJobWorkSplitPart(' + parentId + ',"]')?.closest('tr');
            const parentName = parentRow?.querySelector('td:nth-child(3)')?.textContent.trim() || ('#' + parentId);
            const parentInput = document.querySelector('input[name="packet_original_weights[' + parentId + ']"]')
                || document.querySelector('input[name="packet_present_weights[' + parentId + ']"]');
            const parentWeight = parseFloat(parentInput?.value || parentRow?.getAttribute('data-weight') || '0') || 0;
            let splitTotal = 0;
            for (const row of grouped[parentId]) {
                const input = row.querySelector('.jobwork-split-weight');
                if (!input) continue;
                const weight = parseFloat(input.value || '0') || 0;
                if (weight > 0 && parentWeight > 0 && weight > parentWeight + 0.001) {
                    alert(parentName + ' નો વ્યક્તિગત ભાગ વજન મૂળ હીરાના વજન (' + parentWeight.toFixed(3) + ' ct) થી વધારે ન હોઈ શકે.');
                    input.focus();
                    return false;
                }
                splitTotal += weight;
            }
            if (splitTotal > 0 && parentWeight > 0 && splitTotal > parentWeight + 0.001) {
                alert(parentName + ' ના split ભાગોનું કુલ વજન મૂળ હીરાના વજન (' + parentWeight.toFixed(3) + ' ct) થી વધારે ન હોઈ શકે.');
                return false;
            }
        }
    } catch (e) {
        console.warn('Split validation error ignored:', e);
    }
    return true;
};

function jobWorkExcelLetter(index) {
    let number = index - 1;
    let result = '';
    while (number >= 0) {
        result = String.fromCharCode(65 + (number % 26)) + result;
        number = Math.floor(number / 26) - 1;
    }
    return result;
}

window.addJobWorkSplitPart = function(parentId, parentNo) {
    const parentButton = document.querySelector(
        'button[onclick*="addJobWorkSplitPart(' + parentId + ',"]'
    );
    const parentRow = parentButton?.closest('tr');
    if (!parentRow) return;

    let insertAfter = parentRow;
    const existingRows = parentRow.parentElement.querySelectorAll(
        'tr.jobwork-dynamic-split-row[data-parent-id="' + parentId + '"]'
    );
    existingRows.forEach(function(row) {
        insertAfter = row;
    });

    const suffix = jobWorkExcelLetter(existingRows.length + 2);
    const splitName = parentNo + '.' + suffix;

    const row = document.createElement('tr');
    row.className = 'jobwork-dynamic-split-row table-primary-subtle';
    row.setAttribute('data-parent-id', parentId);

    const totalCells = parentRow.children.length;
    if (totalCells === 12) {
        // Sarin Stage columns: 1:Cb, 2:Sr, 3:IssueDate, 4:Kapan, 5:Packet, 6:Shape, 7:PredWt, 8:ActWt, 9:RecentWt, 10:ReturnDate, 11:AssignName, 12:Action
        const issueDate = parentRow.children[2]?.textContent.trim() || '—';
        const kapanName = parentRow.children[3]?.textContent.trim() || '';
        const returnInput = parentRow.querySelector('input[name^="packet_return_dates["]');
        const partyName = parentRow.children[10]?.textContent.trim() || '—';

        row.innerHTML =
            '<td class="ps-3"></td>' +
            '<td class="text-muted font-mono small">' + (existingRows.length + 1) + '</td>' +
            '<td class="font-mono small text-muted">' + escapeHtml(issueDate) + '</td>' +
            '<td class="font-mono small text-muted">' + escapeHtml(kapanName) + '</td>' +
            '<td><span class="font-mono fw-bold text-primary">' + escapeHtml(splitName) + '</span></td>' +
            '<td><span class="text-muted font-mono small">—</span></td>' +
            '<td><span class="text-muted font-mono small">—</span></td>' +
            '<td class="text-end"><span class="text-muted font-mono small">—</span></td>' +
            '<td class="text-end">' +
                '<div class="input-group input-group-sm ms-auto" style="width:110px">' +
                    '<input type="number" name="split_weights[' + parentId + '][]" step="0.001" min="0.001" class="form-control font-mono fw-bold text-end jobwork-split-weight" placeholder="0.000">' +
                    '<span class="input-group-text font-mono small px-1">ct</span>' +
                '</div>' +
            '</td>' +
            '<td class="text-end">' +
                (returnInput ? '<span class="text-muted font-mono small">' + escapeHtml(returnInput.value || '') + '</span>' : '—') +
            '</td>' +
            '<td><span class="text-muted small">' + escapeHtml(partyName) + '</span></td>' +
            '<td class="text-end pe-4">' +
                '<button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2" onclick="this.closest(\'tr\').remove()">×</button>' +
            '</td>';
    } else {
        const barcode = parentRow.querySelector('td:nth-child(4)')?.textContent.trim() || '';
        const stageHtml = parentRow.querySelector('td:nth-child(5)')?.innerHTML || '';
        const shapeHtml = parentRow.querySelector('td:nth-child(6)')?.innerHTML || '';
        const predictedHtml = parentRow.querySelector('td:nth-child(7)')?.innerHTML || '—';
        const presentInput = parentRow.querySelector('input[name^="packet_present_weights["]');
        const returnInput = parentRow.querySelector('input[name^="packet_return_dates["]');
        const locationHtml = parentRow.querySelector('td:nth-child(11)')?.innerHTML || '';

        row.innerHTML =
            '<td class="ps-3"></td>' +
            '<td class="text-muted font-mono small">' + (existingRows.length + 1) + '</td>' +
            '<td>' +
                '<span class="font-mono fw-bold text-primary">' + escapeHtml(splitName) + '</span>' +
            '</td>' +
            '<td class="font-mono small text-muted">' + escapeHtml(barcode) + '</td>' +
            '<td>' + stageHtml + '</td>' +
            '<td>' + shapeHtml + '</td>' +
            '<td class="text-end">' + predictedHtml + '</td>' +
            '<td class="text-end"><span class="text-muted">—</span></td>' +
            '<td class="text-end"><span class="text-muted">—</span></td>' +
            '<td class="text-end">' +
                '<div class="input-group input-group-sm ms-auto" style="width:105px">' +
                    '<input type="number" name="split_weights[' + parentId + '][]" step="0.001" min="0.001" class="form-control font-mono fw-bold text-end jobwork-split-weight" placeholder="0.000">' +
                    '<span class="input-group-text font-mono small px-1">ct</span>' +
                '</div>' +
            '</td>' +
            '<td class="text-end">' +
                (presentInput ? '<span class="text-muted font-mono small">0.000 ct</span>' : '—') +
            '</td>' +
            '<td>' +
                (returnInput ? '<span class="text-muted font-mono small">' + escapeHtml(returnInput.value || '') + '</span>' : '—') +
            '</td>' +
            '<td>' + locationHtml + '</td>' +
            '<td>' +
                '<span class="finora-pill finora-pill-slate">Split</span>' +
            '</td>' +
            '<td class="text-end pe-4">' +
                '<button type="button" class="btn btn-sm btn-outline-danger rounded-pill px-2" onclick="this.closest(\'tr\').remove()">×</button>' +
            '</td>';
    }

    insertAfter.insertAdjacentElement('afterend', row);
    row.querySelector('.jobwork-split-weight')?.focus();
};

window.syncPacketTableReturnDate = function(input, packetId) {
    const checkbox = input.closest('tr')?.querySelector('.pkt-bulk-cb');
    if (checkbox) checkbox.setAttribute('data-return-date', input.value || '');
};

window.syncPacketTablePolishWeight = function(input, packetId) {
    const row = input.closest('tr');
    const checkbox = row?.querySelector('.pkt-bulk-cb');
    if (checkbox) checkbox.setAttribute('data-polish-weight', input.value || '');

    const diffEl = row?.querySelector('.jobwork-polish-diff');
    if (!diffEl) return;
    const predictedWeight = parseFloat(diffEl.getAttribute('data-predicted-weight') || '0') || 0;
    const polishedWeight = parseFloat(input.value || '0') || 0;
    if (predictedWeight <= 0 || polishedWeight <= 0) {
        diffEl.textContent = '—';
        diffEl.classList.add('text-muted');
        diffEl.classList.remove('text-dark');
        return;
    }

    const difference = polishedWeight - predictedWeight;
    diffEl.textContent = (difference >= 0 ? '+' : '') + difference.toFixed(3) + ' ct';
    diffEl.classList.add('text-dark');
    diffEl.classList.remove('text-muted');
};

window.applyBulkJobWorkReturnDate = function(kapanId, fillBlankOnly) {
    const bulkInput = document.getElementById('bulkJobWorkReturnDate_' + kapanId);
    if (!bulkInput) return;
    const bulkDate = bulkInput.value || '';
    if (!bulkDate) {
        bulkInput.classList.add('border-danger');
        bulkInput.focus();
        alert('બલ્ક રિટર્ન તારીખ દાખલ કરો.');
        return;
    }

    const table = bulkInput.closest('table');
    if (!table) return;
    const selected = table.querySelectorAll('.pkt-bulk-cb:checked');
    if (selected.length === 0) {
        bulkInput.classList.add('border-danger');
        bulkInput.focus();
        alert('પહેલા અછામાં ઓછા 1 packet select કરો.');
        return;
    }
    selected.forEach(function(checkbox) {
        const row = checkbox.closest('tr');
        const dateInput = row?.querySelector('input[name^="packet_return_dates["]');
        if (!dateInput) return;
        const current = dateInput.value || '';
        if (!fillBlankOnly || current === '') {
            dateInput.value = bulkDate;
            checkbox.setAttribute('data-return-date', bulkDate);
        }
    });
    bulkInput.classList.remove('border-danger');
};

window.applyBulkJobWorkWeight = function(kapanId, fillBlankOnly) {
    const bulkInput = document.getElementById('bulkJobWorkOriginalWeight_' + kapanId);
    if (!bulkInput) return;
    const bulkWeight = parseFloat(bulkInput.value) || 0;
    if (bulkWeight <= 0) {
        bulkInput.classList.add('border-danger');
        bulkInput.focus();
        alert('બલ્ક Weight દાખલ કરો.');
        return;
    }

    const table = bulkInput.closest('table');
    if (!table) return;
    table.querySelectorAll('.jobwork-original-weight').forEach(function(input) {
        const current = parseFloat(input.value) || 0;
        if (!fillBlankOnly || current <= 0) {
            input.value = bulkWeight.toFixed(3);
        }
    });
    bulkInput.classList.remove('border-danger');
};

document.addEventListener('DOMContentLoaded', function() {
    const weightForm = document.getElementById('jobWorkOriginalWeightForm');
    if (!weightForm) return;

    // Ctrl + S (or Cmd + S) shortcut to save all changes
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && (e.key === 's' || e.key === 'S')) {
            e.preventDefault();
            if (typeof validateJobWorkSplitWeights === 'function' && !validateJobWorkSplitWeights(e)) {
                return false;
            }
            weightForm.requestSubmit();
        }
    });
});

function toggleAllJwStockKapans(expand) {
    document.querySelectorAll('.jw-rep-collapse').forEach(function(el) {
        if (typeof bootstrap !== 'undefined' && bootstrap.Collapse) {
            var c = bootstrap.Collapse.getOrCreateInstance(el, { toggle: false });
            if (expand) {
                c.show();
            } else {
                c.hide();
            }
        } else {
            if (expand) {
                el.classList.add('show');
            } else {
                el.classList.remove('show');
            }
        }
    });
}
</script>

<style>
.jw-rep-header-bar:hover {
    background: #f8fafc !important;
}
.jw-rep-header-bar:not(.collapsed) .jw-rep-chevron {
    transform: rotate(180deg);
}
.jw-rep-header-bar[aria-expanded="true"] .jw-rep-chevron {
    transform: rotate(180deg);
}
.jw-rep-chevron {
    transition: transform 0.25s ease;
}
.jobwork-table-compact {
    width: 100% !important;
    min-width: 0 !important;
    table-layout: auto;
}
.jw-rep-collapse .table-diamond th,
.jw-rep-collapse .table-diamond td {
    padding: 3px 4px !important;
    vertical-align: middle;
}
.jw-rep-collapse .table-diamond thead th {
    white-space: normal !important;
    word-break: normal;
    overflow-wrap: break-word;
    font-size: 0.69rem !important;
    line-height: 1.15 !important;
    letter-spacing: 0 !important;
    text-transform: uppercase;
    color: #475569;
    background: #f8fafc !important;
    padding: 5px 3px !important;
}
.jw-rep-collapse .table-diamond th[data-col="action"],
.jw-rep-collapse .table-diamond td[data-col="action"] {
    width: auto !important;
    min-width: 65px !important;
    text-align: center !important;
    padding: 2px 2px !important;
}
.jw-rep-collapse .table-diamond td .input-group-sm > .form-control,
.jw-rep-collapse .table-diamond td .input-group-sm > .input-group-text,
.jw-rep-collapse .table-diamond td input[type="date"].form-control-sm,
.jw-rep-collapse .table-diamond td select.form-select-sm {
    padding: 1px 4px !important;
    font-size: 0.75rem !important;
    height: 25px !important;
}
.jw-rep-collapse .table-diamond td .input-group-text {
    padding: 0 3px !important;
    font-size: 0.68rem !important;
}
.jw-rep-collapse .table-diamond td .btn-sm {
    padding: 1px 6px !important;
    font-size: 0.70rem !important;
}
</style>

<!-- Quick Stage & Factory Transfer Modal -->
<?php require_once __DIR__ . '/_quick_stage_modal.php'; ?>
<!-- Diamond History & Multi-Stage Journey Modal -->
<?php require_once __DIR__ . '/_diamond_history_modal.php'; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
