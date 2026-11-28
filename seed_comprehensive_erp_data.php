<?php
/**
 * Comprehensive ERP Test Data Seeder
 * Populates realistic, mathematically sound data across all Diamond ERP modules.
 * STRICT CONSTRAINT: Does NOT modify system_settings or master tables!
 */

declare(strict_types=1);
require_once __DIR__ . '/config/database.php';

$pdo = getDbConnection();
$pdo->beginTransaction();

try {
    echo "--- [1/8] Clearing previous transactional test data (preserving masters & settings) ---\n";
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");
    $pdo->exec("TRUNCATE TABLE account_transactions;");
    $pdo->exec("TRUNCATE TABLE jangad_returns;");
    $pdo->exec("TRUNCATE TABLE jangad_items;");
    $pdo->exec("TRUNCATE TABLE jangad_vouchers;");
    $pdo->exec("TRUNCATE TABLE polish_sales;");
    $pdo->exec("TRUNCATE TABLE polish_stocks;");
    $pdo->exec("TRUNCATE TABLE polish_purchases;");
    $pdo->exec("TRUNCATE TABLE packet_process_history;");
    $pdo->exec("TRUNCATE TABLE diamond_stage_history;");
    $pdo->exec("TRUNCATE TABLE boil_batches;");
    $pdo->exec("TRUNCATE TABLE packets;");
    $pdo->exec("TRUNCATE TABLE kapan_rough_mapping;");
    $pdo->exec("TRUNCATE TABLE kapans;");
    $pdo->exec("TRUNCATE TABLE assort_parts;");
    $pdo->exec("TRUNCATE TABLE assort_tasks;");
    $pdo->exec("TRUNCATE TABLE rough_purchases;");
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
    echo "✓ Cleaned transactional tables successfully.\n\n";

    echo "--- [2/8] Seeding Rough Purchases ---\n";
    // RP-2026-001 (INR In Stock)
    $stmt = $pdo->prepare("INSERT INTO rough_purchases 
        (purchase_no, purchase_date, payment_currency, party_id, broker_id, pcs, weight, available_weight, available_pcs, 
         dollar_per_carat, dollar_rate, price_per_carat_inr, payment_amount, brokerage_percent, brokerage_amount, 
         gst_percent, ac_percent, ac_amount, gst_amount, ac_gst_amount, net_payment, due_days, due_date, 
         party_payment_status, paid_amount, safe, dabba, destination, tag, process_tag, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $stmt->execute([
        'RP-2026-001', '2026-11-10', 'INR', 5, 6, 120, 85.500, 85.500, 120,
        0, 0, 18500.00, 1581750.00, 1.00, 15817.50,
        0, 1.00, 15817.50, 0, 0, 1565932.50, 60, '2026-12-15',
        'partial', 250000.00, 'OFC', 'D-101', 'Surat', 'Rough', 'Assort', 'in_stock'
    ]);
    $rp1_id = (int)$pdo->lastInsertId();

    // RP-2026-002 (USD Assorted to Kapan)
    $stmt->execute([
        'RP-2026-002', '2026-11-05', 'USD', 11, 7, 45, 112.300, 0.000, 0,
        420.00, 86.50, 36330.00, 4079859.00, 0.50, 20399.30,
        0, 0, 0, 0, 0, 4079859.00, 45, '2026-11-30',
        'pending', 0.00, 'OFC', 'D-102', 'Surat', 'Rough', 'Assort', 'assorted'
    ]);
    $rp2_id = (int)$pdo->lastInsertId();

    // RP-2026-003 (INR Small rough In Stock)
    $stmt->execute([
        'RP-2026-003', '2026-11-15', 'INR', 5, 6, 250, 64.200, 64.200, 250,
        0, 0, 9200.00, 590640.00, 1.00, 5906.40,
        0, 1.00, 5906.40, 0, 0, 584733.60, 30, '2026-11-28',
        'pending', 0.00, 'OFC', 'D-103', 'Surat', 'Rough', 'Assort', 'in_stock'
    ]);
    $rp3_id = (int)$pdo->lastInsertId();

    // RP-2026-004 (Sold rough lot)
    $stmt->execute([
        'RP-2026-004', '2026-10-25', 'INR', 14, 6, 80, 42.000, 0.000, 0,
        0, 0, 12000.00, 504000.00, 1.00, 5040.00,
        0, 0, 0, 0, 0, 504000.00, 30, '2026-11-24',
        'paid', 504000.00, 'OFC', 'D-104', 'Surat', 'Rough', 'Direct Sell', 'sold'
    ]);
    echo "✓ Inserted 4 Rough Purchases (INR & USD, In Stock, Assorted, Sold).\n\n";

    echo "--- [3/8] Seeding Assortment Tasks & Parts ---\n";
    $stmt = $pdo->prepare("INSERT INTO assort_tasks 
        (task_no, source_type, rough_purchase_id, lot_no, lot_rate, total_lot_value, assort_date, 
         total_input_pcs, total_input_weight, total_output_pcs, total_output_weight, weight_difference, pcs_difference, status, notes)
        VALUES (?, 'rough_purchase', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?)");
    $stmt->execute([
        'ASRT-2026-001', $rp2_id, 'RP-2026-002', 36330.00, 4079859.00, '2026-11-06',
        45, 112.300, 45, 112.300, 0.000, 0, 'Clean sorting into Kapan MFG, MFG Later and Sell lots'
    ]);
    $assort_task_id = (int)$pdo->lastInsertId();

    $stmt_part = $pdo->prepare("INSERT INTO assort_parts 
        (assort_task_id, source_type, rough_purchase_id, assort_number, rough_number, part_name, part_type, pcs, weight, cost_per_carat, target_kapan_name, status)
        VALUES (?, 'rough_purchase', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    // Part 1: Kapan A (MFG Tag -> Kapan)
    $stmt_part->execute([$assort_task_id, $rp2_id, 'ASRT-001-P1', 'RP-2026-002', 'KAPAN-RUSSIAN-01', 'mfg', 28, 72.500, 38000.00, 'K-2026-001', 'in_kapan']);
    $part1_id = (int)$pdo->lastInsertId();

    // Part 2: MFG Later
    $stmt_part->execute([$assort_task_id, $rp2_id, 'ASRT-001-P2', 'RP-2026-002', 'MFG-HOLD-LOT', 'mfg_later', 10, 24.800, 34500.00, null, 'available']);

    // Part 3: Sell Tag
    $stmt_part->execute([$assort_task_id, $rp2_id, 'ASRT-001-P3', 'RP-2026-002', 'SELL-ROUGH-LOT', 'sell_tag', 5, 11.200, 32000.00, null, 'available']);

    // Part 4: Ghat Reject
    $stmt_part->execute([$assort_task_id, $rp2_id, 'ASRT-001-P4', 'RP-2026-002', 'GHAT-REJECT', 'ghat', 2, 3.800, 15000.00, null, 'available']);
    echo "✓ Inserted Assortment Task with 4 parts (MFG, MFG Later, Sell Tag, Ghat).\n\n";

    echo "--- [4/8] Seeding Kapans, Mapping & Boil Batches ---\n";
    $stmt_kapan = $pdo->prepare("INSERT INTO kapans 
        (kapan_code, kapan_name, rough_numbers, rough_purchase_id, assort_part_id, total_pcs, total_weight, 
         rough_cost, galaxy_cost, ls_cost, labour_cost, other_cost, total_cost, total_polish_pcs, total_polish_weight, 
         total_tops_weight, yield_percentage, cost_per_piece, cost_per_carat, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $stmt_kapan->execute([
        'K-2026-001', 'RUSSIAN-ROUGH-01', 'RP-2026-002', $rp2_id, $part1_id, 28, 72.500,
        2755000.00, 14500.00, 18200.00, 85000.00, 5000.00, 2877700.00, 14, 26.800,
        2.100, 36.97, 102775.00, 39692.41, 'in_production'
    ]);
    $kapan1_id = (int)$pdo->lastInsertId();

    $stmt_kapan->execute([
        'K-2026-002', 'BOTSWANA-FANCY-02', 'RP-2026-001', $rp1_id, null, 15, 35.400,
        1150000.00, 0.00, 0.00, 0.00, 0.00, 1150000.00, 0, 0.000,
        0.000, 0.00, 76666.67, 32485.88, 'active'
    ]);
    $kapan2_id = (int)$pdo->lastInsertId();

    // Map Kapan 1
    $pdo->prepare("INSERT INTO kapan_rough_mapping (kapan_id, rough_packet_id, rough_packet_type, rough_number, allocated_pcs, allocated_weight, allocated_cost)
        VALUES (?, ?, 'assort_part', 'RP-2026-002', 28, 72.500, 2755000.00)")->execute([$kapan1_id, $part1_id]);

    // Insert Boil Batch
    $stmt_bb = $pdo->prepare("INSERT INTO boil_batches (batch_no, boil_date, total_pcs, total_weight, status, notes) VALUES (?, ?, ?, ?, 'in_boil', ?)");
    $stmt_bb->execute(['BOIL-2026-001', '2026-11-20', 1, 1.950, 'Sent to BB Boil for deep acid cleaning']);
    $boil_batch_1_id = (int)$pdo->lastInsertId();
    echo "✓ Inserted 2 Kapans, rough mapping and 1 Boil Batch.\n\n";

    echo "--- [5/8] Seeding Polish Purchases & Polish Stocks first (to allow valid foreign keys) ---\n";
    // Polish Purchases
    $stmt_pp = $pdo->prepare("INSERT INTO polish_purchases 
        (purchase_no, purchase_date, payment_currency, party_id, broker_id, stock_type, gia_number, shape, color, clarity, 
         cut, polish, symmetry, fluorescence, place, destination, safe, dabba, pcs, weight, price_per_carat_inr, 
         payment_amount, brokerage_percent, brokerage_amount, net_payment, due_days, due_date, payment_status, paid_amount)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $stmt_pp->execute([
        'PP-2026-001', '2026-11-12', 'INR', 5, 16, 'gia_single', '6485923101', 'Round', 'D', 'VVS1',
        'EX', 'EX', 'EX', 'NONE', 'Surat', 'Surat', 'OFC', 'GIA-01', 1, 1.510, 325000.00,
        490750.00, 1.00, 4907.50, 490750.00, 30, '2026-12-12', 'pending', 0.00
    ]);
    $pp1_id = (int)$pdo->lastInsertId();

    $stmt_pp->execute([
        'PP-2026-002', '2026-11-14', 'INR', 13, 16, 'parcel', null, 'Round', 'F-G', 'VS',
        'VG', 'VG', 'VG', 'FAINT', 'Surat', 'Surat', 'OFC', 'PARCEL-01', 25, 14.800, 68000.00,
        1006400.00, 1.00, 10064.00, 1006400.00, 45, '2026-12-28', 'pending', 0.00
    ]);
    $pp2_id = (int)$pdo->lastInsertId();

    // Polish Stocks
    $stmt_ps = $pdo->prepare("INSERT INTO polish_stocks 
        (packet_no, stock_type, gia_number, source_type, kapan_id, polish_purchase_id, shape, clarity, color, 
         cut, polish, symmetry, fluorescence, total_pcs, total_weight, available_pcs, available_weight, 
         cost_per_carat, sale_price_per_carat, current_location, destination, safe, dabba, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    // Stock 1: GIA Single Stone in Surat Safe (Available)
    $stmt_ps->execute([
        'GIA-6485923101', 'gia_single', '6485923101', 'polish_purchase', null, $pp1_id, 'Round', 'VVS1', 'D',
        'EX', 'EX', 'EX', 'NONE', 1, 1.510, 1, 1.510,
        325000.00, 375000.00, 'Surat', 'Surat', 'OFC', 'GIA-01', 'available'
    ]);
    $ps1_id = (int)$pdo->lastInsertId();

    // Stock 2: Parcel Loose Diamonds in Surat (Available)
    $stmt_ps->execute([
        'PRC-2026-01', 'parcel', null, 'polish_purchase', null, $pp2_id, 'Round', 'VS', 'F-G',
        'VG', 'VG', 'VG', 'FAINT', 25, 14.800, 25, 14.800,
        68000.00, 82000.00, 'Surat', 'Surat', 'OFC', 'PARCEL-01', 'available'
    ]);
    $ps2_id = (int)$pdo->lastInsertId();

    // Stock 3: Parcel Loose Diamonds in Mumbai Vault (Available)
    $stmt_ps->execute([
        'PRC-MUM-01', 'parcel', null, 'mfg', $kapan1_id, null, 'Princess', 'VVS', 'E-F',
        'EX', 'EX', 'VG', 'NONE', 12, 9.600, 12, 9.600,
        95000.00, 115000.00, 'Mumbai', 'Mumbai', 'BKC-VAULT', 'BOX-A', 'available'
    ]);
    $ps3_id = (int)$pdo->lastInsertId();

    // Stock 4: Single Stone on Jangad Memo
    $stmt_ps->execute([
        'GIA-2194810234', 'gia_single', '2194810234', 'mfg', $kapan1_id, null, 'Cushion', 'VVS2', 'E',
        'EX', 'EX', 'EX', 'NONE', 1, 2.030, 0, 0.000,
        410000.00, 480000.00, 'Surat', 'Surat', 'OFC', 'MEMO-01', 'on_jangad'
    ]);
    $ps4_id = (int)$pdo->lastInsertId();

    // Stock 5: Sold Stone
    $stmt_ps->execute([
        'GIA-5541092837', 'gia_single', '5541092837', 'mfg', $kapan1_id, null, 'Round', 'VS1', 'G',
        'EX', 'EX', 'EX', 'NONE', 1, 1.150, 0, 0.000,
        125000.00, 145000.00, 'Surat', 'Surat', 'OFC', 'SOLD-01', 'sold'
    ]);
    $ps5_id = (int)$pdo->lastInsertId();
    echo "✓ Inserted 2 Polish Purchases & 5 Polish Stocks (Surat & Mumbai, Available, On Jangad, Sold).\n\n";

    echo "--- [6/8] Seeding Diamond Packets across all Processing Stages ---\n";
    $stmt_pkt = $pdo->prepare("INSERT INTO packets 
        (kapan_id, packet_no, barcode, pcs, weight, original_weight, current_weight, current_stage, current_location, 
         assigned_party_id, assigned_factory_type, expected_shape, can_make_second_part, secondary_shape, 
         ls_required, ls_status, polish_weight, tops_weight, boil_batch_id, polish_stock_id, status, diamond_status, diamond_no, kapan_number)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $stmt_hist = $pdo->prepare("INSERT INTO diamond_stage_history 
        (packet_id, diamond_no, stage_code, stage_name, party_id, party_name, jangad_no, given_weight, received_weight, difference_weight, assigned_date, status, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $packets_data = [
        // 1. Galaxy Stage (Outsource to Party 18: SAGAR OUTSOURCE)
        [
            'no' => 'PKT-K01-001', 'pcs' => 1, 'wt' => 3.450, 'stage' => 'galaxy', 'party' => 18, 'party_name' => 'SAGAR OUTSOURCE',
            'fact_type' => null, 'shape' => 'Round', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 0, 'tops_wt' => 0, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-20'
        ],
        // 2. LS Stage (Outsource to Party 24: JAYKAR)
        [
            'no' => 'PKT-K01-002', 'pcs' => 1, 'wt' => 2.850, 'stage' => 'ls', 'party' => 24, 'party_name' => 'JAYKAR',
            'fact_type' => null, 'shape' => 'Princess', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'yes', 'ls_stat' => 'pending',
            'pol_wt' => 0, 'tops_wt' => 0, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-19'
        ],
        // 3. Sarin Stage (Outsource to Party 31: MANISH)
        [
            'no' => 'PKT-K01-003', 'pcs' => 1, 'wt' => 4.120, 'stage' => 'sarin', 'party' => 31, 'party_name' => 'MANISH',
            'fact_type' => null, 'shape' => 'Emerald', 'sec_part' => 1, 'sec_shape' => 'Round', 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 0, 'tops_wt' => 0, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-21'
        ],
        // 4. Factory Normal (Party 26: HASMUKH)
        [
            'no' => 'PKT-K01-004', 'pcs' => 1, 'wt' => 2.150, 'stage' => 'factory', 'party' => 26, 'party_name' => 'HASMUKH',
            'fact_type' => 'normal', 'shape' => 'Round', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 0, 'tops_wt' => 0, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-18'
        ],
        // 5. Factory Coating (Party 27: DWARKESH)
        [
            'no' => 'PKT-K01-005', 'pcs' => 1, 'wt' => 3.800, 'stage' => 'factory', 'party' => 27, 'party_name' => 'DWARKESH',
            'fact_type' => 'coating', 'shape' => 'Oval', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 0, 'tops_wt' => 0, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-17'
        ],
        // 6. Boil Stage (Party 28: BB BOIL, linked to boil_batch_1_id)
        [
            'no' => 'PKT-K01-006', 'pcs' => 1, 'wt' => 1.950, 'stage' => 'boil', 'party' => 28, 'party_name' => 'BB BOIL',
            'fact_type' => null, 'shape' => 'Cushion', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 0.820, 'tops_wt' => 0.080, 'batch' => $boil_batch_1_id, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-20'
        ],
        // 7. Polish Return Stage
        [
            'no' => 'PKT-K01-007', 'pcs' => 1, 'wt' => 2.500, 'stage' => 'polish_return', 'party' => 26, 'party_name' => 'HASMUKH',
            'fact_type' => 'normal', 'shape' => 'Round', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 1.050, 'tops_wt' => 0.050, 'batch' => null, 'stock_id' => null, 'stat' => 'in_process', 'd_stat' => 'in_process', 'date' => '2026-11-19'
        ],
        // 8. Polished (Ready for Boil/Grading)
        [
            'no' => 'PKT-K01-008', 'pcs' => 1, 'wt' => 3.100, 'stage' => 'polished', 'party' => 32, 'party_name' => 'In House sagar',
            'fact_type' => null, 'shape' => 'Round', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 1.500, 'tops_wt' => 0.120, 'batch' => null, 'stock_id' => null, 'stat' => 'boil_ready', 'd_stat' => 'available', 'date' => '2026-11-16'
        ],
        // 9. In Polish Stock (Surat GIA Single)
        [
            'no' => 'PKT-K01-009', 'pcs' => 1, 'wt' => 2.450, 'stage' => 'in_polish_stock', 'party' => null, 'party_name' => 'Office Vault',
            'fact_type' => null, 'shape' => 'Cushion', 'sec_part' => 0, 'sec_shape' => null, 'ls_req' => 'no', 'ls_stat' => 'not_needed',
            'pol_wt' => 2.030, 'tops_wt' => 0.080, 'batch' => null, 'stock_id' => $ps4_id, 'stat' => 'in_polish_stock', 'd_stat' => 'available', 'date' => '2026-11-15'
        ],
    ];

    $created_packets = [];
    foreach ($packets_data as $pd) {
        $barcode = 'BC-' . str_replace('-', '', $pd['no']);
        $stmt_pkt->execute([
            $kapan1_id, $pd['no'], $barcode, $pd['pcs'], $pd['wt'], $pd['wt'], $pd['wt'], $pd['stage'], 'Surat',
            $pd['party'], $pd['fact_type'], $pd['shape'], $pd['sec_part'], $pd['sec_shape'],
            $pd['ls_req'], $pd['ls_stat'], $pd['pol_wt'], $pd['tops_wt'], $pd['batch'], $pd['stock_id'],
            $pd['stat'], $pd['d_stat'], $pd['no'], 'K-2026-001'
        ]);
        $pkt_id = (int)$pdo->lastInsertId();
        $created_packets[$pd['no']] = $pkt_id;

        $stmt_hist->execute([
            $pkt_id, $pd['no'], $pd['stage'], ucfirst($pd['stage']), $pd['party'], $pd['party_name'],
            'JNG-OUT-' . substr($pd['no'], -3), $pd['wt'], ($pd['pol_wt'] > 0 ? $pd['pol_wt'] : 0.000),
            0.000, $pd['date'], 'in_process', 'Jobwork stage assigned'
        ]);
    }
    echo "✓ Inserted 9 Diamond Packets across Galaxy, LS, Sarin, Factory, Boil, Polish Return, Polished, In Stock.\n\n";

    echo "--- [7/8] Seeding Jangad Vouchers, Items & Polish Sales ---\n";
    // 1. Jangad Memo Issue (To Party 13: SAGAR ABC)
    $stmt_jng = $pdo->prepare("INSERT INTO jangad_vouchers 
        (jangad_no, voucher_type, category, party_id, broker_id, issue_date, expected_return_date, 
         total_pcs, total_weight, pending_weight, status, remarks)
        VALUES (?, 'issue', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $stmt_jng->execute([
        'JNG-MEMO-001', 'memo_party', 13, 16, '2026-11-21', '2026-11-28',
        1, 2.030, 2.030, 'issued', 'Issued fine GIA cushion stone for party viewing'
    ]);
    $jng1_id = (int)$pdo->lastInsertId();

    $stmt_jng_item = $pdo->prepare("INSERT INTO jangad_items 
        (jangad_id, item_type, polish_stock_id, shape, clarity, color_description, issued_pcs, issued_weight, asking_rate_usd, total_amount, expected_return_date, status)
        VALUES (?, 'polish_gia', ?, 'Cushion', 'VVS2', 'E Color Triple EX', 1, 2.030, 0, 974400.00, '2026-11-28', 'issued')");
    $stmt_jng_item->execute([$jng1_id, $ps4_id]);

    // 2. Jangad GIA Lab Voucher
    $stmt_jng->execute([
        'JNG-LAB-001', 'lab_gia', 22, null, '2026-11-18', '2026-11-25',
        1, 1.050, 1.050, 'issued', 'Sent to GIA Lab for Dossier grading'
    ]);
    $jng2_id = (int)$pdo->lastInsertId();

    // 3. Jangad Outsource Factory Voucher (Past Due for follow-up testing!)
    $stmt_jng->execute([
        'JNG-OUT-004', 'outsource_factory', 26, null, '2026-11-15', '2026-11-20',
        1, 2.150, 2.150, 'issued', 'Urgent factory jobwork'
    ]);
    $jng3_id = (int)$pdo->lastInsertId();

    // Polish Sale (INV-2026-001)
    $stmt_sale = $pdo->prepare("INSERT INTO polish_sales 
        (invoice_no, sale_date, payment_currency, party_id, broker_id, polish_stock_id, pcs, weight, 
         price_per_carat_inr, payment_amount, brokerage_percent, brokerage_amount, net_amount, due_days, due_date, payment_status, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    $stmt_sale->execute([
        'INV-2026-001', '2026-11-22', 'INR', 13, 16, $ps5_id, 1, 1.150,
        145000.00, 166750.00, 1.00, 1667.50, 166750.00, 30, '2026-12-22', 'pending', 'Single stone sale on 30 days due credit'
    ]);
    $sale1_id = (int)$pdo->lastInsertId();
    echo "✓ Inserted 3 Jangad Vouchers and 1 Polish Sale.\n\n";

    echo "--- [8/8] Seeding Bank Accounts & Cash Ledger Transactions ---\n";
    // Update Bank Accounts opening/current balances
    $pdo->prepare("UPDATE bank_accounts SET opening_balance = 500000.00, current_balance = 675000.00 WHERE id = 1")->execute();
    $pdo->prepare("UPDATE bank_accounts SET opening_balance = 2500000.00, current_balance = 2750000.00 WHERE id = 2")->execute();

    $stmt_tx = $pdo->prepare("INSERT INTO account_transactions 
        (bank_account_id, type, amount, related_type, category, related_id, party_id, reference_no, payment_mode, transaction_date, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    // Tx 1: Opening cash deposit
    $stmt_tx->execute([1, 'credit', 200000.00, 'deposit', 'Capital Deposit', null, null, 'CASH-DEP-01', 'cash', '2026-11-01', 'Initial cash balance deposit']);
    // Tx 2: Jobwork payment debit
    $stmt_tx->execute([1, 'debit', 25000.00, 'outsource', 'Factory Jobwork', null, 26, 'CHQ-89012', 'cash', '2026-11-18', 'Jobwork charges paid to Hasmukh']);
    // Tx 3: Customer advance credit
    $stmt_tx->execute([2, 'credit', 500000.00, 'polish_sale', 'Customer Advance', $sale1_id, 13, 'NEFT-8912450', 'neft_rtgs', '2026-11-20', 'Customer advance payment for stock order']);
    // Tx 4: Rough purchase partial payment debit
    $stmt_tx->execute([2, 'debit', 250000.00, 'rough_purchase', 'Rough Purchase Payment', $rp1_id, 5, 'RTGS-991204', 'neft_rtgs', '2026-11-21', 'Partial payment against RP-2026-001 to Vikrambhai']);

    echo "✓ Updated Bank Balances and inserted 4 Credit/Debit Ledger Transactions.\n\n";

    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    echo "========================================================\n";
    echo "🎉 ALL TEST DATA POPULATED SUCCESSFULLY WITH ZERO ERRORS!\n";
    echo "========================================================\n";

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "❌ ERROR: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . " Line: " . $e->getLine() . "\n";
    exit(1);
}
