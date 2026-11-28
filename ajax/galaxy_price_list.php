<?php
/**
 * Unit-wise Galaxy Outsource Price List API
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function galaxy_price_response(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!is_logged_in()) {
    galaxy_price_response(401, ['success' => false, 'message' => 'Unauthorized']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    galaxy_price_response(405, ['success' => false, 'message' => 'Method not allowed']);
}

$partyId = (int)($_GET['party_id'] ?? 0);
if ($partyId <= 0) {
    galaxy_price_response(400, ['success' => false, 'message' => 'Outsource Unit required']);
}

try {
    $pdo = getDbConnection();
    $partyStmt = $pdo->prepare("SELECT id, party_name, party_type, roles FROM parties WHERE id = ? LIMIT 1");
    $partyStmt->execute([$partyId]);
    $party = $partyStmt->fetch(PDO::FETCH_ASSOC);
    if (!$party) {
        galaxy_price_response(404, ['success' => false, 'message' => 'Outsource Unit not found']);
    }

    $roles = (string)($party['roles'] ?? '');
    $isGalaxy = $party['party_type'] === 'outsource_galaxy'
        || stripos($roles, 'outsource_galaxy') !== false
        || stripos($roles, 'galaxy') !== false;
    if (!$isGalaxy) {
        galaxy_price_response(200, [
            'success' => true,
            'found' => false,
            'message' => 'No Galaxy Price List Found For This Outsource Unit.',
            'ranges' => [],
        ]);
    }

    $masterStmt = $pdo->prepare("
        SELECT id, name, status
        FROM galaxy_price_lists
        WHERE party_id = ? AND service_type = 'galaxy' AND status = 'active'
        LIMIT 1
    ");
    $masterStmt->execute([$partyId]);
    $master = $masterStmt->fetch(PDO::FETCH_ASSOC);
    if (!$master) {
        galaxy_price_response(200, [
            'success' => true,
            'found' => false,
            'message' => 'No Galaxy Price List Found For This Outsource Unit.',
            'ranges' => [],
        ]);
    }

    $detailStmt = $pdo->prepare("
        SELECT id, serial_no, size_min, size_max, pcs, weight, price, calculation_type
        FROM galaxy_price_list_details
        WHERE price_list_id = ?
        ORDER BY serial_no ASC, size_min ASC
    ");
    $detailStmt->execute([(int)$master['id']]);
    $ranges = $detailStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($ranges as &$range) {
        $range['id'] = (int)$range['id'];
        $range['serial_no'] = (int)$range['serial_no'];
        $range['size_min'] = number_format((float)$range['size_min'], 3, '.', '');
        $range['size_max'] = number_format((float)$range['size_max'], 3, '.', '');
        $range['pcs'] = (int)$range['pcs'];
        $range['weight'] = number_format((float)$range['weight'], 3, '.', '');
        $range['price'] = number_format((float)$range['price'], 2, '.', '');
    }
    unset($range);

    galaxy_price_response(200, [
        'success' => true,
        'found' => true,
        'party_name' => $party['party_name'],
        'price_list_name' => $master['name'],
        'ranges' => $ranges,
    ]);
} catch (Throwable $ex) {
    error_log('Galaxy price list API error: ' . $ex->getMessage());
    galaxy_price_response(500, ['success' => false, 'message' => 'Galaxy Price List load થઈ શક્યું નથી.']);
}
