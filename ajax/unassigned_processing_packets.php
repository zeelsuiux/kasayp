<?php
/**
 * Search packets available for manual assignment to an Outsource Unit.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function unassigned_packets_response(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!is_logged_in()) {
    unassigned_packets_response(401, ['success' => false, 'message' => 'સત્ર સમાપ્ત થયું છે. ફરીથી લોગિન કરો.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    unassigned_packets_response(405, ['success' => false, 'message' => 'આ request માન્ય નથી.']);
}

$partyId = (int)($_GET['party_id'] ?? 0);
$requestedStage = strtolower(trim((string)($_GET['stage'] ?? '')));
$factoryType = trim((string)($_GET['factory_type'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
$search = substr($search, 0, 100);

if ($partyId <= 0 || $requestedStage === '') {
    unassigned_packets_response(400, ['success' => false, 'message' => 'Outsource Unit અને Processing Stage પસંદ કરો.']);
}

if ($factoryType !== '' && !in_array($factoryType, ['scap', 'coating', 'normal'], true)) {
    unassigned_packets_response(400, ['success' => false, 'message' => 'Factory Type અમાન્ય છે.']);
}

try {
    $pdo = getDbConnection();
    $partyStmt = $pdo->prepare("SELECT id, party_name, party_type, roles, status, boil_price_per_carat FROM parties WHERE id = ? LIMIT 1");
    $partyStmt->execute([$partyId]);
    $party = $partyStmt->fetch(PDO::FETCH_ASSOC);
    if (!$party || ($party['status'] ?? 'active') === 'blocked') {
        unassigned_packets_response(404, ['success' => false, 'message' => 'સક્રિય Outsource Unit મળ્યું નથી.']);
    }

    $selectedStage = null;
    foreach (get_active_processing_stages() as $stage) {
        if (strtolower(trim((string)($stage['stage_code'] ?? ''))) === $requestedStage) {
            $selectedStage = $stage;
            break;
        }
    }
    if (!$selectedStage) {
        unassigned_packets_response(400, ['success' => false, 'message' => 'Processing Stage માન્ય નથી.']);
    }

    if (get_processing_stage_party_role($selectedStage) === null || !party_can_handle_processing_stage($party, $selectedStage)) {
        unassigned_packets_response(403, ['success' => false, 'message' => 'આ Outsource Unit આ Stage માટે માન્ય નથી.']);
    }

    $stageCode = strtolower(trim((string)$selectedStage['stage_code']));
    $serviceType = get_outsource_service_type_for_stage($selectedStage);

    $priceRanges = [];
    if (in_array($serviceType, ['galaxy', 'qc_galaxy', 'factory'], true)) {
        $priceStmt = $pdo->prepare("
            SELECT d.size_min, d.size_max, d.factory_type, d.price, d.calculation_type
            FROM galaxy_price_lists pl
            JOIN galaxy_price_list_details d ON d.price_list_id = pl.id
            WHERE pl.party_id = ? AND pl.service_type = ? AND pl.status = 'active'
            ORDER BY d.serial_no ASC, d.size_min ASC
        ");
        $priceStmt->execute([$partyId, $serviceType]);
        $priceRanges = $priceStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $packetSql = "
        SELECT p.id, p.packet_no, p.diamond_no, p.barcode, p.current_stage, p.pcs,
               COALESCE(p.current_weight, p.weight) AS current_weight,
               k.kapan_code
        FROM packets p
        LEFT JOIN kapans k ON k.id = p.kapan_id
        WHERE p.assigned_party_id IS NULL
          AND (p.status = 'in_process' OR p.diamond_status IN ('available', 'assigned_to_jangad', 'in_process', 'partially_returned'))
          AND p.current_stage != 'polish_stock'
          AND p.status NOT IN ('completed', 'in_polish_stock', 'boil_ready', 'sold', 'reassorted')
          AND COALESCE(p.is_reassorted, 0) = 0
    ";
    $params = [];
    if ($search !== '') {
        $packetSql .= " AND (p.packet_no LIKE ? OR p.diamond_no LIKE ? OR p.barcode LIKE ? OR k.kapan_code LIKE ?)";
        $needle = '%' . $search . '%';
        array_push($params, $needle, $needle, $needle, $needle);
    }
    $packetSql .= " ORDER BY p.id DESC LIMIT 101";

    $packetStmt = $pdo->prepare($packetSql);
    $packetStmt->execute($params);
    $rows = $packetStmt->fetchAll(PDO::FETCH_ASSOC);
    $hasMore = count($rows) > 100;
    if ($hasMore) {
        $rows = array_slice($rows, 0, 100);
    }

    $stageNames = [];
    foreach (get_active_processing_stages() as $stage) {
        $code = strtolower(trim((string)($stage['stage_code'] ?? '')));
        if ($code !== '') {
            $stageNames[$code] = (string)($stage['stage_name'] ?? ucfirst($code));
        }
    }

    foreach ($rows as &$row) {
        $weight = (float)$row['current_weight'];
        $pcs = max(0, (int)$row['pcs']);
        $pricing = calculate_outsource_packet_pricing(
            $priceRanges,
            $serviceType,
            $weight,
            $pcs,
            $factoryType,
            max(0.0, (float)($party['boil_price_per_carat'] ?? 0))
        );

        $row['current_stage_name'] = $stageNames[strtolower((string)$row['current_stage'])]
            ?? ucfirst(str_replace('_', ' ', (string)$row['current_stage']));
        $row['pcs'] = $pcs;
        $row['weight'] = round($weight, 3);
        $row['rate'] = $pricing['rate'];
        $row['rate_basis'] = $pricing['rate_basis'];
        $row['amount'] = $pricing['amount'];
        $row['price_note'] = $pricing['note'];
    }
    unset($row);

    unassigned_packets_response(200, [
        'success' => true,
        'packets' => $rows,
        'has_more' => $hasMore,
    ]);
} catch (Throwable $ex) {
    error_log('Unassigned packet search failed: ' . $ex->getMessage());
    unassigned_packets_response(500, ['success' => false, 'message' => 'Packet list લોડ કરવામાં ક્ષતિ થઈ.']);
}
