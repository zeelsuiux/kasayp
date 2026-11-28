<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$partyId = (int)($_GET['party_id'] ?? 0);
$weight = (float)($_GET['weight'] ?? 0);

if ($partyId <= 0) {
    http_response_code(200);
    echo json_encode(['success' => true, 'matched_types' => [], 'auto_type' => '', 'needs_selection' => false]);
    exit;
}

$pdo = getDbConnection();
$stmt = $pdo->prepare("
    SELECT d.factory_type, d.size_min, d.size_max
    FROM galaxy_price_lists pl
    JOIN galaxy_price_list_details d ON d.price_list_id = pl.id
    WHERE pl.party_id = ?
      AND pl.service_type = 'factory'
      AND pl.status = 'active'
    ORDER BY d.serial_no ASC, d.size_min ASC
");
$stmt->execute([$partyId]);
$matchedTypes = [];

foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $range) {
    $type = strtolower(trim((string)($range['factory_type'] ?? '')));
    $min = (float)$range['size_min'];
    $max = (float)$range['size_max'];
    if (in_array($type, ['scap', 'coating', 'normal'], true)
        && $weight >= $min
        && $weight <= $max
        && !in_array($type, $matchedTypes, true)) {
        $matchedTypes[] = $type;
    }
}

$needsSelection = count($matchedTypes) > 1;
$autoType = count($matchedTypes) === 1 ? $matchedTypes[0] : '';

echo json_encode([
    'success' => true,
    'matched_types' => $matchedTypes,
    'auto_type' => $autoType,
    'needs_selection' => $needsSelection,
], JSON_UNESCAPED_UNICODE);
