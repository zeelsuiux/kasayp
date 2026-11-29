<?php
/**
 * Quick Stage & Factory Transfer Modal
 * Diamond ERP - Designed by Senior UI/UX & Frontend Architecture
 * 
 * Reusable modal for updating diamond stage and assigning factory/workshop
 * with real-time interactive search and instant visual feedback.
 */

declare(strict_types=1);

if (!isset($modalParties)) {
    $pdoModal = $pdo ?? getDbConnection();
    $modalParties = $pdoModal->query("SELECT id, party_name, party_type, roles, city FROM parties WHERE (status != 'blocked' OR status IS NULL) ORDER BY party_name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

if (!isset($modalStagesList)) {
    $modalStagesList = get_active_processing_stages();
}
// Ensure Polish Return is present in modal target stage dropdown
$hasPolishReturnInModal = false;
foreach ($modalStagesList as $stg) {
    if (($stg['stage_code'] ?? '') === 'polish_return') {
        $hasPolishReturnInModal = true;
        break;
    }
}
if (!$hasPolishReturnInModal) {
    $newModalStages = [];
    $insertedPr = false;
    foreach ($modalStagesList as $stg) {
        if (($stg['stage_code'] ?? '') === 'polish_stock' && !$insertedPr) {
            $newModalStages[] = [
                'stage_code' => 'polish_return',
                'stage_name' => 'Polish Return (બોઇલ રિટર્ન / Re-Assort)',
                'default_location' => 'Office Safe / Surat',
                'color_code' => '#4f46e5'
            ];
            $insertedPr = true;
        }
        $newModalStages[] = $stg;
    }
    if (!$insertedPr) {
        $newModalStages[] = [
            'stage_code' => 'polish_return',
            'stage_name' => 'Polish Return (બોઇલ રિટર્ન / Re-Assort)',
            'default_location' => 'Office Safe / Surat',
            'color_code' => '#4f46e5'
        ];
    }
    $modalStagesList = $newModalStages;
}
?>

<!-- Quick Stage & Factory Transfer Modal -->
<div class="modal fade" id="quickStageModal" tabindex="-1" aria-labelledby="quickStageModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 600px;">
        <div class="modal-content shadow-lg border-0 rounded-4 overflow-hidden">
            
            <!-- Modal Header (Clean Finora) -->
            <div class="modal-header px-4 py-3 border-bottom bg-white">
                <div class="d-flex align-items-center gap-2.5">
                    <div class="kpi-icon-tile kpi-icon-blue" style="width: 36px; height: 36px; border-radius: 10px;">
                        <?= svg_icon('arrows-split-up-and-left', '', 18) ?>
                    </div>
                    <h6 class="modal-title fw-bold mb-0 text-dark" id="quickStageModalLabel">સ્ટેજ ટ્રાન્સફર</h6>
                </div>
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <!-- Modal Body -->
            <div class="modal-body p-4 bg-white">
                
                <!-- Diamond Summary Card -->
                <div class="p-3 rounded-4 mb-3 border bg-light-subtle d-flex flex-wrap justify-content-between align-items-center gap-2" 
                     style="background: #f8fafc;">
                    <div>
                        <span class="text-secondary small d-block">પેકેટ / હીરા નં.</span>
                        <div class="font-mono fw-bold text-dark d-flex align-items-center gap-1.5 mt-0.5" id="qmodal_packet_no" style="font-size: 1.05rem;">-</div>
                        <span class="small text-muted font-mono" id="qmodal_barcode">-</span>
                    </div>
                    <div class="text-center px-2">
                        <span class="text-secondary small d-block">હાજર વજન</span>
                        <div class="font-mono fw-bold text-success d-flex align-items-center justify-content-center gap-1 mt-0.5" style="font-size: 1.15rem;">
                            <?= svg_icon('gem', 'text-success', 15) ?>
                            <input type="number" id="qmodal_weight_input" class="form-control form-control-sm text-end font-mono fw-bold text-success bg-light"
                                   style="width: 95px; cursor: not-allowed;" step="0.001" min="0.001" value="" readonly disabled
                                   title="હાજર વજન બદલી શકાશે નહીં">
                            <span id="qmodal_weight" class="d-none">0.000 ct</span>
                        </div>
                    </div>
                    <div class="text-end">
                        <span class="text-secondary small d-block">હાલનું સ્ટેજ</span>
                        <div class="mt-1">
                            <span class="finora-pill finora-pill-blue font-mono" id="qmodal_cur_stage_badge">-</span>
                        </div>
                    </div>
                </div>

                <form id="quickStageModalForm" onsubmit="event.preventDefault(); submitQuickStageUpdate();">
                    <input type="hidden" id="qmodal_packet_id" value="0">
                    <input type="hidden" id="qmodal_packet_ids" value="">

                    <input type="hidden" id="qmodal_current_stage" value="">
                    <input type="hidden" id="qmodal_csrf" value="<?= get_csrf_token() ?>">
                    <input type="hidden" id="qmodal_party_select" value="">
                    <input type="hidden" id="qmodal_current_mode" value="transfer">

                    <!-- Boil Return Action Selector Cards (Visible ONLY for Boil Return Packets) -->
                    <div id="qmodal_boil_decision_cards" class="row g-2 mb-3" style="display: none;">
                        <div class="col-6">
                            <div id="qmodal_card_stock" 
                                 class="p-2.5 rounded-3 border text-center transition-all h-100" 
                                 style="cursor: pointer; border-width: 2px !important; border-color: #22c55e !important; background: #f0fdf4;" 
                                 onclick="setBoilActionChoice('polish_stock')">
                                <div class="text-success mb-1"><?= svg_icon('gem', '', 20) ?></div>
                                <div class="fw-bold text-dark small">Polish Stock માં જમા</div>
                                <small class="text-muted d-block" style="font-size: 0.70rem;">હીરો તૈયાર છે (ઓફિસ સેફ)</small>
                                <span class="badge bg-success text-white rounded-pill mt-1 px-2 py-0.5" id="badge_choice_stock" style="font-size: 0.68rem;">પસંદ ✓</span>
                            </div>
                        </div>
                        <div class="col-6">
                            <div id="qmodal_card_reassort" 
                                 class="p-2.5 rounded-3 border text-center transition-all h-100" 
                                 style="cursor: pointer; border-width: 1.5px !important; border-color: #cbd5e1 !important; background: #ffffff;" 
                                 onclick="setBoilActionChoice('reassort')">
                                <div class="text-warning-emphasis mb-1"><?= svg_icon('fire-burner', '', 20) ?></div>
                                <div class="fw-bold text-dark small">⚡ Re-Assort (ભાગ પાડવા)</div>
                                <small class="text-muted d-block" style="font-size: 0.70rem;">નવો લોટ પાડો &amp; Assort</small>
                                <span class="badge bg-warning text-dark rounded-pill mt-1 px-2 py-0.5" id="badge_choice_reassort" style="font-size: 0.68rem; display: none;">પસંદ કરો</span>
                            </div>
                        </div>
                    </div>

                    <!-- Target Stage Dropdown Wrap -->
                    <div class="mb-3" id="qmodal_target_stage_wrap">
                        <label class="form-label fw-bold text-dark mb-1.5 d-flex align-items-center gap-1.5">
                            <?= svg_icon('layer-group', 'text-primary', 15) ?>
                            <span>ટાર્ગેટ સ્ટેજ *</span>
                        </label>
                        <select id="qmodal_target_stage" class="form-select fw-semibold text-dark" required onchange="onQuickModalStageChange(this.value)">
                            <?php foreach ($modalStagesList as $idx => $stg): ?>
                                <option value="<?= e($stg['stage_code']) ?>" data-party-role="<?= e(get_processing_stage_party_role($stg) ?? '') ?>">
                                    <?= ($idx + 1) ?>. <?= e($stg['stage_name']) ?><?= (!empty($stg['default_location']) && $stg['default_location'] !== 'In House') ? ' (' . e($stg['default_location']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="reassort" id="qmodal_opt_reassort" class="text-warning-emphasis fw-bold bg-warning-subtle" style="display: none;">
                                ⚡ Re-Assort (નવો લોટ)
                            </option>
                        </select>
                    </div>

                    <!-- Predicted Shape Wrap (Visible when target is Factory or current is Sarin) -->
                    <div class="mb-3" id="qmodal_shape_wrap" style="display: none;">
                        <label class="form-label fw-bold text-dark mb-1.5 d-flex align-items-center gap-1.5">
                            <?= svg_icon('gem', 'text-primary', 15) ?>
                            <span>આકાર (Predicted Shape) *</span>
                        </label>
                        <select id="qmodal_predicted_shape" class="form-select fw-semibold text-dark">
                            <option value="">-- આકાર પસંદ કરો (Select Shape) * --</option>
                            <option value="Round">Round Brilliant</option>
                            <option value="Princess">Princess</option>
                            <option value="Emerald">Emerald</option>
                            <option value="Oval">Oval</option>
                            <option value="Pear">Pear</option>
                            <option value="Marquise">Marquise</option>
                            <option value="Cushion">Cushion</option>
                        </select>
                    </div>

                    <!-- Predicted Polish Weight Field (Required when moving Sarin to Factory) -->
                    <div class="mb-3" id="qmodal_pred_polish_weight_wrap" style="display: none;">
                        <div class="p-3 rounded-4 border bg-primary-subtle border-primary-subtle">
                            <label class="form-label fw-bold text-dark mb-1.5 d-flex align-items-center justify-content-between">
                                <span class="d-flex align-items-center gap-1.5 text-primary">
                                    <?= svg_icon('gem', 'text-primary', 16) ?>
                                    <span>અંદાજિત પોલિશ વજન (Predicted Polish Wt) *</span>
                                </span>
                            </label>
                            <div class="input-group input-group-sm">
                                <input type="number" id="qmodal_predicted_polish_weight" class="form-control fw-bold font-mono text-primary text-end"
                                       style="font-size: 1.05rem;" step="0.001" min="0.001" placeholder="0.000">
                                <span class="input-group-text font-mono fw-bold bg-white text-primary">ct</span>
                            </div>
                            <div class="form-text text-muted mt-1" style="font-size: 0.72rem;">સરીન પ્લાનિંગ મુજબ અંદાજિત તૈયાર પોલિશ વજન (Ct)</div>
                        </div>
                    </div>

                    <!-- Polish Weight Field (Editable when moving Factory to Polish / Boil / Polish Stock) -->
                    <div class="mb-3" id="qmodal_polish_weight_wrap" style="display: none;">
                        <div class="p-3 rounded-4 border bg-success-subtle border-success-subtle">
                            <label class="form-label fw-bold text-dark mb-1.5 d-flex align-items-center justify-content-between">
                                <span class="d-flex align-items-center gap-1.5 text-success">
                                    <?= svg_icon('gem', 'text-success', 16) ?>
                                    <span>પોલિશ વજન (Polish Weight) *</span>
                                </span>
                                <span class="small text-muted font-mono" id="qmodal_predicted_wt_hint" style="font-size: 0.74rem;"></span>
                            </label>
                            <div class="input-group input-group-sm">
                                <input type="number" id="qmodal_polish_weight_input" class="form-control fw-bold font-mono text-success text-end"
                                       style="font-size: 1.05rem;" step="0.001" min="0.001" placeholder="0.000">
                                <span class="input-group-text font-mono fw-bold bg-white text-success">ct</span>
                            </div>
                            <div class="form-text text-muted mt-1" style="font-size: 0.72rem;">ફેક્ટરીમાંથી તૈયાર થયેલ હીરાનું આખરી પોલિશ વજન (Polish Weight)</div>
                        </div>
                    </div>

                    <!-- Re-Assort Box -->
                    <div id="qmodal_reassort_box" class="p-3.5 rounded-4 border border-warning-subtle bg-warning-subtle mb-3" style="display: none;">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <div class="fw-bold text-dark d-flex align-items-center gap-2">
                                <?= svg_icon('fire-burner', 'text-warning-emphasis', 17) ?>
                                <span class="fs-6">⚡ Re-Assort વિગત (નવો લોટ &amp; રેટ)</span>
                            </div>
                            <span class="badge bg-warning text-dark fw-bold rounded-pill px-2 py-0.5 font-mono">NEW LOT</span>
                        </div>
                        <p class="small text-secondary mb-3" style="font-size: 0.82rem; line-height: 1.4;">
                            આ હીરા જૂની કાપનના સ્ટોકમાંથી બહાર નીકળશે અને <strong>નવા લોટ</strong> તરીકે Assort (ભાગ પાડવા) માટે જશે. જૂની કાપનની તમામ પ્રોસેસ હિસ્ટ્રી કાયમ સચવાશે.
                        </p>
                        <div class="row g-2 mb-2">
                            <div class="col-sm-6">
                                <label class="form-label small fw-bold text-dark mb-1">નવો લોટ નંબર (Lot No) *</label>
                                <input type="text" id="qmodal_reassort_lot_no" class="form-control form-control-sm font-mono fw-bold text-primary" value="<?= e(generate_next_reassort_lot_no()) ?>">
                                <div class="form-text text-muted" style="font-size: 0.72rem;">દા.ત. LOT-2026-0001 (ઓટો અથવા કસ્ટમ)</div>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label small fw-bold text-dark mb-1">લોટ રેટ ₹/Ct (વૈકલ્પિક)</label>
                                <input type="number" step="0.01" min="0" id="qmodal_reassort_lot_rate" class="form-control form-control-sm font-mono fw-bold" placeholder="0.00">
                                <div class="form-text text-muted" style="font-size: 0.72rem;">કેરેટ દીઠ અંદાજિત કિંમત</div>
                            </div>
                        </div>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" id="qmodal_go_to_assort" checked>
                            <label class="form-check-label small fw-semibold text-dark" for="qmodal_go_to_assort">
                                સેવ કર્યા બાદ તરત જ <strong>Assort (ભાગ પાડવા)</strong> પેજ ખોલો
                            </label>
                        </div>
                    </div>

                    <!-- Repairing Polished Notice Banner -->
                    <div id="qmodal_repairing_notice" class="p-2.5 rounded-3 border border-primary-subtle bg-primary-subtle mb-3 text-primary small d-flex align-items-center gap-2" style="display: none;">
                        <?= svg_icon('circle-info', 'text-primary flex-shrink-0', 16) ?>
                        <div>
                            <strong>રીપેરિંગ પોલિશ:</strong> હીરો જે કારખાનામાં ગયો હતો તે જ કારખાનાને <strong>આપોઆપ એસાઇન થશે</strong> અને તેનો <strong>કોઈ વધારાનો ચાર્જ થશે નહીં (₹0.00)</strong>.
                        </div>
                    </div>

                    <!-- Factory & Workshop Card -->
                    <div class="p-3 rounded-4 border mb-3 bg-white" id="qmodal_party_card_wrap">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label fw-bold text-dark mb-0 small d-flex align-items-center gap-1.5">
                                <?= svg_icon('industry', 'text-primary', 15) ?>
                                <span>કારખાનું / પાર્ટી *</span>
                            </label>
                            <span class="small text-muted font-mono" id="qmodal_party_count"><?= count($modalParties) ?> કારખાના</span>
                        </div>

                        <div class="position-relative mb-2">
                            <span class="position-absolute top-50 text-muted" style="left: 12px; transform: translateY(-50%); pointer-events: none;"><?= svg_icon('search', '', 14) ?></span>
                            <input type="text" id="qmodal_party_search" class="form-control form-control-sm" 
                                   placeholder="કારખાનું અથવા પાર્ટી સર્ચ કરો..." 
                                   style="padding-left: 34px; padding-right: 32px; height: 38px;"
                                   oninput="filterQuickParties(this.value)" autocomplete="off">
                            <button type="button" id="qmodal_search_clear_btn" 
                                    class="btn btn-link position-absolute top-50 p-0 text-muted text-decoration-none" 
                                    style="right: 10px; transform: translateY(-50%); display: none;"
                                    onclick="clearPartySearch()" title="Clear">
                                <?= svg_icon('circle-xmark', '', 15) ?>
                            </button>
                        </div>

                        <div id="qmodal_party_list" class="qmodal-party-list-container" 
                             style="max-height: 180px; overflow-y: auto; display: flex; flex-direction: column; gap: 6px; padding-right: 2px;">
                            
                            <div class="qmodal-party-item active" data-party-id="" data-party-name="ઇન-હાઉસ / પોતાની ઓફિસ" data-city="Surat" onclick="selectQuickParty(this)"
                                 style="display: flex !important; flex-direction: row !important; align-items: center !important; gap: 10px !important; padding: 8px 12px !important; border-radius: 8px !important; border: 1.5px solid #3b82f6 !important; background: #ebf4ff !important; cursor: pointer !important;">
                                <div class="party-avatar inhouse" style="width: 32px !important; height: 32px !important; min-width: 32px !important; border-radius: 7px !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; flex-shrink: 0 !important; background: #e2e8f0; color: #475569;"><?= svg_icon('building', '', 14) ?></div>
                                <div class="party-info" style="flex: 1 1 auto !important; min-width: 0 !important;">
                                    <div class="party-name" style="font-size: 0.86rem !important; font-weight: 700 !important; color: #1d4ed8 !important; white-space: nowrap !important; overflow: hidden !important; text-overflow: ellipsis !important; line-height: 1.3 !important;">ઇન-હાઉસ / પોતાની ઓફિસ</div>
                                    <div class="party-meta" style="display: flex !important; align-items: center !important; gap: 6px !important; font-size: 0.72rem !important; color: #64748b !important; margin-top: 2px !important;"><span class="party-city">Surat</span></div>
                                </div>
                                <div class="party-check" style="margin-left: auto !important; flex-shrink: 0 !important; display: inline-flex !important; align-items: center !important; color: #2563eb !important;"><?= svg_icon('circle-check', '', 16) ?></div>
                            </div>

                            <?php foreach ($modalParties as $pt): 
                                $partyRoles = get_party_processing_roles($pt);
                                $ptType = $pt['party_type'] ?? 'party';
                                $ptTypeBadge = match($ptType) {
                                    'outsource_factory' => 'કારખાનું',
                                    'outsource_ls'      => 'LS',
                                    'outsource_galaxy'  => 'Galaxy',
                                    'outsource_sarin'   => 'Sarin',
                                    'broker'            => 'દલાલ',
                                    'lab_gia'           => 'GIA Lab',
                                    default             => 'પાર્ટી'
                                };
                                $avatarClass = match($ptType) {
                                    'outsource_factory' => 'avatar-factory',
                                    'outsource_ls'      => 'avatar-ls',
                                    'outsource_galaxy'  => 'avatar-galaxy',
                                    'outsource_sarin'   => 'avatar-sarin',
                                    'broker'            => 'avatar-broker',
                                    'lab_gia'           => 'avatar-lab',
                                    default             => 'avatar-party'
                                };
                                $avatarIcon = match($ptType) {
                                    'outsource_factory' => 'industry',
                                    'outsource_ls'      => 'bolt',
                                    'outsource_galaxy'  => 'atom',
                                    'outsource_sarin'   => 'compass-drafting',
                                    'broker'            => 'handshake',
                                    'lab_gia'           => 'certificate',
                                    default             => 'user'
                                };
                                $cityText = !empty($pt['city']) ? $pt['city'] : 'Surat';
                            ?>
                                <div class="qmodal-party-item" data-party-id="<?= (int)$pt['id'] ?>" data-party-name="<?= e($pt['party_name']) ?>" data-party-roles="<?= e('|' . implode('|', $partyRoles) . '|') ?>" data-city="<?= e($cityText) ?>" onclick="selectQuickParty(this)"
                                     style="display: flex !important; flex-direction: row !important; align-items: center !important; gap: 10px !important; padding: 8px 12px !important; border-radius: 8px !important; border: 1.5px solid #e2e8f0 !important; background: #ffffff !important; cursor: pointer !important;">
                                    <div class="party-avatar <?= $avatarClass ?>" style="width: 32px !important; height: 32px !important; min-width: 32px !important; border-radius: 7px !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; flex-shrink: 0 !important;"><?= svg_icon($avatarIcon, '', 14) ?></div>
                                    <div class="party-info" style="flex: 1 1 auto !important; min-width: 0 !important;">
                                        <div class="party-name" style="font-size: 0.86rem !important; font-weight: 600 !important; color: #1e293b !important; white-space: nowrap !important; overflow: hidden !important; text-overflow: ellipsis !important; line-height: 1.3 !important;"><?= e($pt['party_name']) ?></div>
                                        <div class="party-meta" style="display: flex !important; align-items: center !important; gap: 6px !important; font-size: 0.72rem !important; color: #64748b !important; margin-top: 2px !important;">
                                            <span class="badge-type <?= $avatarClass ?>"><?= $ptTypeBadge ?></span>
                                            <span class="party-city"><?= e($cityText) ?></span>
                                        </div>
                                    </div>
                                    <div class="party-check" style="margin-left: auto !important; flex-shrink: 0 !important; display: inline-flex !important; align-items: center !important; color: #cbd5e1 !important;"><?= svg_icon('circle-check', '', 16) ?></div>
                                </div>
                            <?php endforeach; ?>

                            <div id="qmodal_party_empty" class="text-center py-3 text-muted" style="display: none;">
                                <?= svg_icon('building-circle-xmark', 'text-secondary mb-1', 24) ?>
                                <div class="small fw-semibold">કોઈ કારખાનું કે પાર્ટી મળી નથી</div>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3" id="qmodal_factory_type_wrap" style="display:none;">
                        <label for="qmodal_factory_type" class="form-label small fw-bold text-muted mb-1">કારખાનાનો ભાવ પ્રકાર</label>
                        <div id="qmodal_factory_type" class="d-flex flex-wrap gap-2">
                            <label class="finora-radio-card px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_factory_type" value="scap" class="form-check-input me-1"> SCAP
                            </label>
                            <label class="finora-radio-card px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_factory_type" value="coating" class="form-check-input me-1"> Coating
                            </label>
                            <label class="finora-radio-card px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_factory_type" value="normal" class="form-check-input me-1"> Normal
                            </label>
                        </div>
                    </div>

                    <div class="mb-3" id="qmodal_polish_billing_wrap" style="display:none;">
                        <label class="form-label small fw-bold text-muted mb-1">Polish ભાવ પ્રકાર</label>
                        <div class="d-flex flex-wrap gap-2">
                            <label class="px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_polish_billing_type" value="scap" class="form-check-input me-1"> Pcs Wise
                            </label>
                            <label class="px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_polish_billing_type" value="coating" class="form-check-input me-1"> Coating
                            </label>
                            <label class="px-3 py-2 border rounded-pill">
                                <input type="radio" name="qmodal_polish_billing_type" value="normal" class="form-check-input me-1"> Normal
                            </label>
                        </div>
                    </div>

                    <div class="row g-2 mb-1">
                        <div class="col-sm-4" id="qmodal_location_col">
                            <label class="form-label small fw-bold text-muted mb-1 d-flex align-items-center gap-1">
                                <?= svg_icon('location-dot', 'text-danger', 14) ?>
                                <span>સ્થળ</span>
                            </label>
                            <select id="qmodal_location" class="form-select form-select-sm">
                                <option value="Surat">Surat Office</option>
                                <option value="Mumbai">Mumbai Office</option>
                                <option value="Galaxy">Galaxy Hub</option>
                                <option value="LS">LS Sawing Center</option>
                                <option value="Katargam Karkhanu">Katargam Karkhanu</option>
                                <option value="GIA">GIA Laboratory</option>
                            </select>
                        </div>
                        <div class="col-sm-8">
                            <label class="form-label small fw-bold text-muted mb-1 d-flex align-items-center gap-1">
                                <?= svg_icon('comment-dots', 'text-secondary', 14) ?>
                                <span>નોંધ</span>
                            </label>
                            <input type="text" id="qmodal_remarks" class="form-control form-control-sm" placeholder="નોંધ...">
                        </div>
                    </div>
                </form>
            </div>

            <!-- Modal Footer -->
            <div class="modal-footer px-4 py-3 bg-light border-top d-flex justify-content-between align-items-center">
                <div class="d-flex align-items-center gap-2" id="qmodal_single_actions">
                    <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" onclick="openDiamondHistoryModal(document.getElementById('qmodal_packet_id').value)">
                        <?= svg_icon('clock-rotate-left', '', 14) ?>
                        <span>હિસ્ટ્રી</span>
                    </button>
                    <a id="qmodal_full_page_link" href="#" class="btn btn-sm btn-outline-secondary rounded-pill" target="_blank">
                        <?= svg_icon('arrow-up-right-from-square', '', 14) ?>
                        <span>વિસ્તૃત ફોર્મ</span>
                    </a>
                </div>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <button type="button" class="btn btn-sm btn-light border rounded-pill px-3" data-bs-dismiss="modal">રદ કરો</button>
                    <button type="button" id="qmodal_undo_stage_btn" class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="undoLastPacketStage()">
                        <?= svg_icon('rotate-left', '', 14) ?>
                        <span>છેલ્લું સ્ટેજ Undo</span>
                    </button>
                    <button type="button" id="qmodal_submit_btn" class="btn btn-sm btn-primary rounded-pill px-3" onclick="submitQuickStageUpdate()">
                        <?= svg_icon('check', '', 14) ?>
                        <span>સેવ કરો</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Sticky Bottom Bulk Stage Action Bar -->
<div id="bulkStageStickyBar" class="bulk-stage-sticky-bar shadow-lg" style="display: none;">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2.5 w-100">
        <div class="d-flex align-items-center gap-2.5">
            <div class="kpi-icon-tile kpi-icon-blue" style="width: 34px; height: 34px; border-radius: 10px;">
                <?= svg_icon('gem', '', 16) ?>
            </div>
            <div>
                <div class="fw-bold text-dark small lh-sm" id="bulk_bar_count">0 હીરા સિલેક્ટ</div>
                <div class="font-mono text-primary fw-bold small lh-sm" id="bulk_bar_weight">0.000 ct</div>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <input type="date"
                   id="bulk_bar_return_date"
                   class="form-control form-control-sm font-mono"
                   style="width: 145px;"
                   title="સિલેક્ટેડ પેકેટની રિટર્ન તારીખ">
            <button type="button"
                    class="btn btn-sm btn-success rounded-pill fw-semibold px-3"
                    onclick="saveSelectedReturnDates()">
                <?= svg_icon('check', 'me-1', 13) ?>Date Save
            </button>
            <button type="button" class="btn btn-sm btn-primary rounded-pill fw-semibold px-3" onclick="openBulkModalFromSelection()">
                <?= svg_icon('arrows-split-up-and-left', 'me-1', 13) ?>સ્ટેજ &amp; કારખાનું પસંદ કરો
            </button>
            <button type="button" id="bulk_reassort_btn" class="btn btn-sm btn-warning rounded-pill fw-bold text-dark px-3 shadow-sm" style="display: none;" onclick="openBulkReassortFromSelection()">
                <?= svg_icon('fire-burner', 'me-1', 13) ?>Re-Assort (નવો લોટ)
            </button>
            <button type="button" class="btn btn-sm btn-light border rounded-pill text-secondary px-2.5" onclick="clearBulkSelection()" title="સિલેક્શન ક્લિયર કરો">
                <?= svg_icon('xmark', '', 14) ?>
            </button>
        </div>
    </div>
</div>

<style>
/* Custom Interactive Party Item Styles */
.qmodal-party-list-container::-webkit-scrollbar {
    width: 5px;
}
.qmodal-party-list-container::-webkit-scrollbar-track {
    background: #f1f5f9;
    border-radius: 8px;
}
.qmodal-party-list-container::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 8px;
}
.qmodal-party-list-container::-webkit-scrollbar-thumb:hover {
    background: #94a3b8;
}

.qmodal-party-item {
    display: flex !important;
    flex-direction: row !important;
    align-items: center !important;
    gap: 10px !important;
    padding: 8px 12px !important;
    border-radius: 8px !important;
    border: 1.5px solid #e2e8f0 !important;
    background: #ffffff !important;
    cursor: pointer !important;
    transition: all 0.15s ease-in-out !important;
    user-select: none !important;
    margin-bottom: 5px !important;
}
.qmodal-party-item:hover {
    background: #f8fafc !important;
    border-color: #cbd5e1 !important;
}
.qmodal-party-item.active {
    background: #ebf4ff !important;
    border-color: #3b82f6 !important;
    box-shadow: 0 1px 4px rgba(59, 130, 246, 0.14) !important;
}
.qmodal-party-item.active .party-name {
    color: #1d4ed8 !important;
    font-weight: 700 !important;
}
.qmodal-party-item .party-check {
    color: #cbd5e1 !important;
    margin-left: auto !important;
    transition: color 0.15s ease !important;
    flex-shrink: 0 !important;
}
.qmodal-party-item.active .party-check {
    color: #2563eb !important;
}
.party-avatar {
    width: 32px !important;
    height: 32px !important;
    min-width: 32px !important;
    border-radius: 7px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    font-size: 0.85rem !important;
    flex-shrink: 0 !important;
}
.party-avatar.inhouse       { background: #e2e8f0 !important; color: #475569 !important; }
.party-avatar.avatar-factory { background: #e0f2fe !important; color: #0284c7 !important; }
.party-avatar.avatar-ls      { background: #fef3c7 !important; color: #d97706 !important; }
.party-avatar.avatar-galaxy  { background: #ccfbf1 !important; color: #0d9488 !important; }
.party-avatar.avatar-sarin   { background: #ede9fe !important; color: #7c3aed !important; }
.party-avatar.avatar-broker  { background: #f3e8ff !important; color: #9333ea !important; }
.party-avatar.avatar-lab     { background: #e0e7ff !important; color: #4f46e5 !important; }
.party-avatar.avatar-party   { background: #dcfce7 !important; color: #16a34a !important; }

.party-info {
    flex: 1 1 auto !important;
    min-width: 0 !important;
}
.party-name {
    font-size: 0.86rem !important;
    font-weight: 600 !important;
    color: #1e293b !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.3 !important;
}
.party-meta {
    display: flex !important;
    align-items: center !important;
    gap: 6px !important;
    font-size: 0.72rem !important;
    color: #64748b !important;
    margin-top: 2px !important;
}
.badge-type {
    font-size: 0.68rem !important;
    padding: 1px 6px !important;
    border-radius: 4px !important;
    font-weight: 500 !important;
}
.badge-type.type-inhouse     { background: #f1f5f9 !important; color: #475569 !important; }
.badge-type.avatar-factory   { background: #f0f9ff !important; color: #0369a1 !important; border: 1px solid #bae6fd !important; }
.badge-type.avatar-ls        { background: #fffbeb !important; color: #b45309 !important; border: 1px solid #fde68a !important; }
.badge-type.avatar-galaxy    { background: #f0fdfa !important; color: #0f766e !important; border: 1px solid #99f6e4 !important; }
.badge-type.avatar-sarin     { background: #f5f3ff !important; color: #6d28d9 !important; border: 1px solid #ddd6fe !important; }
.badge-type.avatar-broker    { background: #faf5ff !important; color: #7e22ce !important; border: 1px solid #e9d5ff !important; }
.badge-type.avatar-lab       { background: #eef2ff !important; color: #4338ca !important; border: 1px solid #c7d2fe !important; }
.badge-type.avatar-party     { background: #f0fdf4 !important; color: #15803d !important; border: 1px solid #bbf7d0 !important; }
.party-city {
    font-family: var(--font-mono);
}
.bulk-stage-sticky-bar {
    position: fixed;
    bottom: 20px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 1045;
    background: #ffffff;
    border: 1.5px solid #bfdbfe;
    border-radius: 18px;
    padding: 10px 18px;
    min-width: min(94vw, 660px);
    max-width: 96vw;
    box-shadow: 0 12px 35px rgba(37, 99, 235, 0.16) !important;
}
body.erp-fullscreen-panel-active .bulk-stage-sticky-bar {
    z-index: 2100 !important;
}
</style>

<script>
// Select a party from the interactive list
function selectQuickParty(el) {
    if (!el) return;

    document.querySelectorAll('#qmodal_party_list .qmodal-party-item').forEach(item => {
        setQuickPartyActiveState(item, item === el);
    });

    // Update hidden input
    const partyId = el.getAttribute('data-party-id') || '';
    document.getElementById('qmodal_party_select').value = partyId;

    // Auto-update Location if city provided
    const city = el.getAttribute('data-city');
    if (city) {
        const locSelect = document.getElementById('qmodal_location');
        if (locSelect) {
            for (let i = 0; i < locSelect.options.length; i++) {
                if (locSelect.options[i].value.toLowerCase() === city.toLowerCase()) {
                    locSelect.selectedIndex = i;
                    break;
                }
            }
        }
    }
    updateQuickFactoryTypeFromRanges();
}

function syncQuickModalWeightInput(input) {
    const weight = parseFloat(input?.value || '0') || 0;
    const text = document.getElementById('qmodal_weight');
    if (text) text.textContent = weight.toFixed(3) + ' ct';
    updateQuickFactoryTypeFromRanges();
}

function updateQuickFactoryTypeFromRanges() {
    const targetSelect = document.getElementById('qmodal_target_stage');
    const targetRole = targetSelect?.selectedOptions[0]?.getAttribute('data-party-role') || '';
    const targetCode = String(targetSelect?.value || '').toLowerCase();
    const partyId = document.getElementById('qmodal_party_select')?.value || '0';
    const radioWrap = document.getElementById('qmodal_factory_type');
    if (!radioWrap || targetCode !== 'polished' || targetRole !== 'outsource_factory' || parseInt(partyId, 10) <= 0) return;

    const weightInput = document.getElementById('qmodal_weight_input');
    const weight = parseFloat(weightInput?.value || '0') || 0;

    fetch(`<?= BASE_URL ?>/ajax/factory_price_list.php?party_id=${encodeURIComponent(partyId)}&weight=${encodeURIComponent(weight.toFixed(3))}`)
        .then(res => res.json())
        .then(data => {
            if (!data.success) return;
            const matched = Array.isArray(data.matched_types) ? data.matched_types : [];
            const radios = Array.from(radioWrap.querySelectorAll('input[type="radio"]'));
            radios.forEach(radio => {
                radio.closest('label').style.display =
                    matched.length === 0 || matched.includes(radio.value) ? '' : 'none';
            });

            const currentValue = radioWrap.querySelector('input[type="radio"]:checked')?.value || '';
            if (data.auto_type) {
                const radio = radioWrap.querySelector(`input[value="${data.auto_type}"]`);
                if (radio) radio.checked = true;
            } else if (!matched.includes(currentValue)) {
                radios.forEach(radio => { radio.checked = false; });
            }
        })
        .catch(() => {});
}

function setQuickPartyActiveState(item, active) {
    if (!item) return;
    item.classList.toggle('active', active);
    item.style.setProperty('border', active ? '1.5px solid #2563eb' : '1.5px solid #e2e8f0', 'important');
    item.style.setProperty('background', active ? '#eff6ff' : '#ffffff', 'important');
    item.setAttribute('aria-pressed', active ? 'true' : 'false');
    const check = item.querySelector('.party-check');
    if (check) {
        check.style.setProperty('color', active ? '#2563eb' : '#cbd5e1', 'important');
        check.style.setProperty('transform', active ? 'scale(1.1)' : 'scale(1)', 'important');
    }
    const name = item.querySelector('.party-name');
    if (name) {
        name.style.setProperty('color', active ? '#1d4ed8' : '#1e293b', 'important');
        name.style.setProperty('font-weight', active ? '700' : '600', 'important');
    }
}

// Clear search input
function clearPartySearch() {
    const input = document.getElementById('qmodal_party_search');
    if (input) {
        input.value = '';
        filterQuickParties('');
        input.focus();
    }
}

// Live Filter for Factory / Workshop list
function filterQuickParties(query) {
    const q = (query || '').toLowerCase().trim();
    const clearBtn = document.getElementById('qmodal_search_clear_btn');
    const counter = document.getElementById('qmodal_party_count');
    const emptyState = document.getElementById('qmodal_party_empty');
    const items = document.querySelectorAll('#qmodal_party_list .qmodal-party-item');
    const targetSelect = document.getElementById('qmodal_target_stage');
    const targetRole = targetSelect?.selectedOptions[0]?.getAttribute('data-party-role') || '';

    if (clearBtn) {
        clearBtn.style.display = q ? 'block' : 'none';
    }

    let matchCount = 0;
    let partyMatchCount = 0;
    items.forEach(item => {
        const partyId = item.getAttribute('data-party-id');
        const partyRoles = (item.getAttribute('data-party-roles') || '').split('|');
        const roleMatches = targetRole ? (partyId && partyRoles.includes(targetRole)) : true;

        if (!roleMatches) {
            item.style.setProperty('display', 'none', 'important');
            return;
        }

        // Always show in-house if query is empty
        if (!partyId && !q) {
            item.style.setProperty('display', 'flex', 'important');
            matchCount++;
            return;
        }

        const name = (item.getAttribute('data-party-name') || '').toLowerCase();
        const city = (item.getAttribute('data-city') || '').toLowerCase();
        const text = item.textContent.toLowerCase();

        const matches = name.includes(q) || city.includes(q) || text.includes(q);
        item.style.setProperty('display', matches ? 'flex' : 'none', 'important');
        if (matches) {
            matchCount++;
            if (partyId) partyMatchCount++;
        }
    });

    if (emptyState) {
        emptyState.style.display = (matchCount === 0) ? 'block' : 'none';
    }

    if (counter) {
        if (q) {
            counter.textContent = matchCount + ' મળ્યા';
            counter.style.background = matchCount > 0 ? '#eff6ff' : '#fee2e2';
            counter.style.color = matchCount > 0 ? '#2563eb' : '#b91c1c';
            counter.style.borderColor = matchCount > 0 ? '#bfdbfe' : '#fca5a5';
        } else {
            counter.textContent = partyMatchCount + ' કારખાના/પાર્ટી';
            counter.style.background = '#eff6ff';
            counter.style.color = '#2563eb';
            counter.style.borderColor = '#bfdbfe';
        }
    }
}

function selectQuickModalPartyById(targetPartyId) {
    const visibleItems = Array.from(document.querySelectorAll('#qmodal_party_list .qmodal-party-item'))
        .filter(item => item.style.display !== 'none');

    let matchedItem = null;
    const targetSelect = document.getElementById('qmodal_target_stage');
    const targetRole = targetSelect?.selectedOptions[0]?.getAttribute('data-party-role') || '';

    if (targetPartyId !== '' && targetPartyId !== null && targetPartyId !== undefined) {
        matchedItem = visibleItems.find(item => (item.getAttribute('data-party-id') || '') === String(targetPartyId));
    }

    if (!matchedItem && visibleItems.length > 0) {
        // If stage requires an outsource party role, prefer first visible party with valid id
        if (targetRole) {
            matchedItem = visibleItems.find(item => (item.getAttribute('data-party-id') || '') !== '') || visibleItems[0];
        } else {
            matchedItem = visibleItems[0];
        }
    }

    document.querySelectorAll('#qmodal_party_list .qmodal-party-item').forEach(item => {
        setQuickPartyActiveState(item, item === matchedItem);
    });

    if (matchedItem) {
        const pId = matchedItem.getAttribute('data-party-id') || '';
        document.getElementById('qmodal_party_select').value = pId;
        matchedItem.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

        const city = matchedItem.getAttribute('data-city');
        if (city) {
            const locSelect = document.getElementById('qmodal_location');
            if (locSelect) {
                for (let i = 0; i < locSelect.options.length; i++) {
                    if (locSelect.options[i].value.toLowerCase() === city.toLowerCase()) {
                        locSelect.selectedIndex = i;
                        break;
                    }
                }
            }
        }
    } else {
        document.getElementById('qmodal_party_select').value = '';
    }
    updateQuickFactoryTypeFromRanges();
}

function selectQuickModalStageByCur(curStage, forceExplicitStage) {
    const targetSelect = document.getElementById('qmodal_target_stage');
    if (!targetSelect) return;
    if (forceExplicitStage) {
        targetSelect.selectedIndex = 0;
        return;
    }
    const cleanCur = String(curStage || '').toLowerCase().trim();
    if (cleanCur === 'polish_return' || cleanCur === 'boil_return') {
        targetSelect.value = 'polish_stock';
        return;
    }
    if (cleanCur === 'boil' || cleanCur === 'weekly_boil' || cleanCur === 'boil_polish') {
        targetSelect.value = 'polish_return';
        return;
    }
    if (cleanCur === 'sarin' || cleanCur === 'sarine' || cleanCur === 'sarin_final') {
        // When transferring from Sarin, the next stage is Factory!
        for (let i = 0; i < targetSelect.options.length; i++) {
            const val = targetSelect.options[i].value.toLowerCase();
            if (val === 'factory' || val === 'polishing' || val === 'mfg' || val === 'blocking') {
                targetSelect.selectedIndex = i;
                return;
            }
        }
    }
    const stageNormMap = {
        ls: 'laser',
        laser_sawing: 'laser',
        ls_return: 'laser',
        sawing: 'laser',
        planning: 'planner',
        sarin_final: 'factory',
        sarin: 'factory',
        sarine: 'factory',
        bruting: 'blocking',
        mfg: 'blocking',
        mfg_polish: 'polishing',
        factory: 'polishing',
        qc: 'final_checking',
        boil_polish: 'boil',
        weekly_boil: 'boil',
        polish_return: 'polish_return',
        boil_return: 'polish_return'
    };
    const normStage = stageNormMap[cleanCur] || cleanCur;

    let found = false;
    for (let i = 0; i < targetSelect.options.length; i++) {
        if (targetSelect.options[i].value === cleanCur || targetSelect.options[i].value === normStage) {
            targetSelect.selectedIndex = i;
            found = true;
            break;
        }
    }
    if (!found && targetSelect.options.length > 0) {
        targetSelect.selectedIndex = 0;
    }
}

function showQuickStageModalUi() {
    const modalEl = document.getElementById('quickStageModal');
    if (!modalEl) return;
    if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    } else if (typeof $ !== 'undefined') {
        $(modalEl).modal('show');
    }
}

// Switch between Polish Stock and Re-Assort for Boil Return packets
function setBoilActionChoice(choice) {
    const cardStock = document.getElementById('qmodal_card_stock');
    const cardReassort = document.getElementById('qmodal_card_reassort');
    const badgeStock = document.getElementById('badge_choice_stock');
    const badgeReassort = document.getElementById('badge_choice_reassort');

    if (choice === 'reassort') {
        if (cardReassort) {
            cardReassort.style.borderWidth = '2px';
            cardReassort.style.borderColor = '#f59e0b';
            cardReassort.style.background = '#fffbeb';
        }
        if (badgeReassort) {
            badgeReassort.style.display = 'inline-block';
            badgeReassort.textContent = 'પસંદ ✓';
            badgeReassort.className = 'badge bg-warning text-dark rounded-pill mt-1 px-2 py-0.5';
        }
        if (cardStock) {
            cardStock.style.borderWidth = '1.5px';
            cardStock.style.borderColor = '#cbd5e1';
            cardStock.style.background = '#ffffff';
        }
        if (badgeStock) {
            badgeStock.style.display = 'none';
        }
        setQuickModalMode('reassort');
    } else {
        if (cardStock) {
            cardStock.style.borderWidth = '2px';
            cardStock.style.borderColor = '#22c55e';
            cardStock.style.background = '#f0fdf4';
        }
        if (badgeStock) {
            badgeStock.style.display = 'inline-block';
            badgeStock.textContent = 'પસંદ ✓';
            badgeStock.className = 'badge bg-success text-white rounded-pill mt-1 px-2 py-0.5';
        }
        if (cardReassort) {
            cardReassort.style.borderWidth = '1.5px';
            cardReassort.style.borderColor = '#cbd5e1';
            cardReassort.style.background = '#ffffff';
        }
        if (badgeReassort) {
            badgeReassort.style.display = 'none';
        }
        setQuickModalMode('transfer');
        const targetSelect = document.getElementById('qmodal_target_stage');
        if (targetSelect) {
            targetSelect.value = 'polish_stock';
        }
    }
}

// Switch Between Normal Stage Transfer & Re-Assort Mode
function setQuickModalMode(mode) {
    const currentModeInput = document.getElementById('qmodal_current_mode');
    if (currentModeInput) currentModeInput.value = mode;

    const tabTransfer = document.getElementById('qmodal_tab_transfer');
    const tabReassort = document.getElementById('qmodal_tab_reassort');
    const stageWrap = document.getElementById('qmodal_target_stage_wrap');
    const partyWrap = document.getElementById('qmodal_party_card_wrap');
    const reassortBox = document.getElementById('qmodal_reassort_box');
    const locationCol = document.getElementById('qmodal_location_col');
    const callout = document.getElementById('qmodal_reassort_callout');
    const submitBtn = document.getElementById('qmodal_submit_btn');
    const targetSelect = document.getElementById('qmodal_target_stage');

    if (mode === 'reassort') {
        if (tabTransfer) {
            tabTransfer.className = 'btn btn-sm flex-fill rounded-pill fw-bold py-2 border-0 d-flex align-items-center justify-content-center gap-1.5 text-secondary';
            tabTransfer.style.backgroundColor = 'transparent';
        }
        if (tabReassort) {
            tabReassort.className = 'btn btn-sm flex-fill rounded-pill fw-bold py-2 border-0 d-flex align-items-center justify-content-center gap-1.5 bg-warning text-dark shadow-sm';
            tabReassort.style.backgroundColor = '';
        }
        if (stageWrap) stageWrap.style.display = 'none';
        if (partyWrap) partyWrap.style.display = 'none';
        if (locationCol) locationCol.style.display = 'none';
        if (callout) callout.style.display = 'none';
        if (reassortBox) reassortBox.style.display = 'block';

        if (targetSelect) targetSelect.value = 'reassort';

        if (submitBtn) {
            submitBtn.className = 'btn btn-sm btn-warning text-dark fw-bold rounded-pill px-4 shadow-sm';
            submitBtn.innerHTML = (window.svgIcon ? window.svgIcon('fire-burner', 'me-1', 14) : '') + '<span>⚡ Re-Assort કરો (નવો લોટ બનાવો) &rarr;</span>';
        }
    } else {
        if (tabTransfer) {
            tabTransfer.className = 'btn btn-sm flex-fill rounded-pill fw-bold py-2 border-0 d-flex align-items-center justify-content-center gap-1.5 bg-white text-primary shadow-sm';
            tabTransfer.style.backgroundColor = '#ffffff';
        }
        if (tabReassort) {
            tabReassort.className = 'btn btn-sm flex-fill rounded-pill fw-bold py-2 border-0 d-flex align-items-center justify-content-center gap-1.5 text-secondary';
            tabReassort.style.backgroundColor = 'transparent';
        }
        if (stageWrap) stageWrap.style.display = 'block';
        if (partyWrap) partyWrap.style.display = 'block';
        if (locationCol) locationCol.style.display = 'block';
        if (reassortBox) reassortBox.style.display = 'none';

        if (targetSelect && targetSelect.value === 'reassort') {
            targetSelect.selectedIndex = 0;
        }

        if (submitBtn) {
            submitBtn.className = 'btn btn-sm btn-primary rounded-pill px-4';
            submitBtn.innerHTML = (window.svgIcon ? window.svgIcon('check', '', 14) : '') + '<span>સેવ કરો</span>';
        }
    }
}

function onQuickModalStageChange(val) {
    if (val === 'reassort') {
        setQuickModalMode('reassort');
    } else {
        setQuickModalMode('transfer');
    }

    const targetSelect = document.getElementById('qmodal_target_stage');
    const targetRole = targetSelect?.selectedOptions[0]?.getAttribute('data-party-role') || '';
    const targetCode = String(val || '').toLowerCase();
    const currentStage = String(document.getElementById('qmodal_current_stage')?.value || '').trim().toLowerCase();
    const isRepairing = targetCode === 'repairing';
    const repNotice = document.getElementById('qmodal_repairing_notice');
    if (repNotice) repNotice.style.display = isRepairing ? 'flex' : 'none';

    const polishBillingWrap = document.getElementById('qmodal_polish_billing_wrap');
    const showPolishBilling = currentStage === 'polished'
        && ['boil', 'weekly_boil', 'boil_polish'].includes(targetCode);
    if (polishBillingWrap) polishBillingWrap.style.display = showPolishBilling ? 'block' : 'none';
    const factoryTypeWrap = document.getElementById('qmodal_factory_type_wrap');
    const factoryTypeSelect = document.getElementById('qmodal_factory_type');
    const showFactoryType = targetCode === 'polished'
        && val !== 'reassort'
        && targetRole === 'outsource_factory';
    if (factoryTypeWrap) factoryTypeWrap.style.display = showFactoryType ? 'block' : 'none';
    if (factoryTypeSelect) factoryTypeSelect.required = false;

    // Show/Hide Predicted Shape & Predicted Polish Wt (Visible when target is Factory or coming from Sarin)
    const shapeWrap = document.getElementById('qmodal_shape_wrap');
    const predPolishWtWrap = document.getElementById('qmodal_pred_polish_weight_wrap');
    const isSarinStage = ['sarin', 'sarine', 'planning', 'planner', 'sarin_final'].includes(currentStage);
    const isFactoryTarget = ['factory', 'polishing', 'mfg', 'mfg_polish', 'blocking', 'faceting'].includes(targetCode);
    const showSarinFields = (isFactoryTarget || isSarinStage);
    if (shapeWrap) {
        shapeWrap.style.display = showSarinFields ? 'block' : 'none';
    }
    if (predPolishWtWrap) {
        predPolishWtWrap.style.display = showSarinFields ? 'block' : 'none';
    }

    // Show/Hide Polish Weight (Visible when coming from Factory or moving into Polish / Boiling / Stock)
    const isFromFactoryToPolish = (currentStage === 'factory' || currentStage === 'polishing' || currentStage === 'mfg')
        || ['polished', 'boil', 'weekly_boil', 'boil_polish', 'polish_return', 'polish_stock'].includes(targetCode);
    const polishWtWrap = document.getElementById('qmodal_polish_weight_wrap');
    if (polishWtWrap) {
        polishWtWrap.style.display = (isFromFactoryToPolish && targetCode !== 'reassort') ? 'block' : 'none';
    }

    const searchInput = document.getElementById('qmodal_party_search');
    filterQuickParties(searchInput ? searchInput.value : '');

    if (isRepairing && window._currentQuickPacket && window._currentQuickPacket.previous_factory_id) {
        selectQuickModalPartyById(String(window._currentQuickPacket.previous_factory_id));
    } else {
        // Ensure a valid visible party is selected for the target stage
        const curPartyId = document.getElementById('qmodal_party_select')?.value || '';
        const activeParty = document.querySelector('#qmodal_party_list .qmodal-party-item.active');
        const activePartyRoles = (activeParty?.getAttribute('data-party-roles') || '').split('|');
        const activeIsValid = activeParty && activeParty.style.display !== 'none'
            && (!targetRole || ((activeParty.getAttribute('data-party-id') || '') !== '' && activePartyRoles.includes(targetRole)));

        if (!activeIsValid) {
            selectQuickModalPartyById('');
        } else {
            updateQuickFactoryTypeFromRanges();
        }
    }
}

// Helper: Check if a stage represents Boil Return
function isBoilReturnStage(st) {
    if (!st) return false;
    const s = String(st).toLowerCase().trim();
    return ['boil', 'boil_return', 'polish_return', 'boil_polish', 'weekly_boil'].includes(s);
}


// Open Quick Stage & Factory Transfer Modal (Single Packet)
function openQuickStageModal(pkt, initialMode = 'transfer') {
    if (!pkt || !pkt.id) return;
    window._currentQuickPacket = pkt;
    const presentInput = document.querySelector(`input[name="packet_present_weights[${pkt.id}]"]`);
    if (presentInput) {
        const editedWeight = parseFloat(presentInput.value || '0') || 0;
        if (editedWeight > 0) pkt.Wt = editedWeight;
    }

    document.querySelectorAll('#qmodal_factory_type input[type="radio"]').forEach(radio => { radio.checked = false; });
    document.getElementById('qmodal_packet_id').value = pkt.id;
    document.getElementById('qmodal_packet_ids').value = '';
    document.getElementById('qmodal_packet_no').innerHTML = (window.svgIcon ? window.svgIcon('gem', 'text-primary', 15) : '') + ' ' + escapeHtml(pkt.packet_no || ('#' + pkt.id));
    document.getElementById('qmodal_barcode').textContent = pkt.barcode || '';
    document.getElementById('qmodal_weight_input').value = (parseFloat(pkt.Wt || pkt.weight) || 0).toFixed(3);
    document.getElementById('qmodal_weight').textContent = (parseFloat(pkt.Wt || pkt.weight) || 0).toFixed(3) + ' ct';
    updateQuickFactoryTypeFromRanges();

    const curStage = String(pkt.stage || 'galaxy').toLowerCase();
    const tableShapeSelect = document.querySelector(`select[name="packet_predicted_shapes[${pkt.id}]"]`);
    const tablePredPolishInput = document.querySelector(`input[name="packet_predicted_polish_weights[${pkt.id}]"]`);
    const liveShape = (tableShapeSelect && tableShapeSelect.value) ? tableShapeSelect.value : (pkt.expected_shape || '');
    const livePredPolish = (tablePredPolishInput && parseFloat(tablePredPolishInput.value || '0') > 0)
        ? parseFloat(tablePredPolishInput.value)
        : (parseFloat(pkt.predicted_polish_weight || '0') || 0);

    const tablePolishInput = document.querySelector(`input[name="packet_polish_weights[${pkt.id}]"]`);

    // Populate Polish Weight input and hint
    const polInput = document.getElementById('qmodal_polish_weight_input');
    const hintEl = document.getElementById('qmodal_predicted_wt_hint');
    const predWt = livePredPolish > 0 ? livePredPolish : (parseFloat(pkt.predicted_polish_weight || '0') || 0);
    const curPolWt = parseFloat(pkt.polish_weight || '0') || 0;
    const curPktWt = parseFloat(pkt.Wt || pkt.weight || '0') || 0;
    if (polInput) {
        polInput.value = tablePolishInput
            ? tablePolishInput.value
            : (curPolWt > 0
                ? curPolWt.toFixed(3)
                : (curStage === 'polished' ? '' : (predWt > 0 ? predWt.toFixed(3) : (curPktWt > 0 ? curPktWt.toFixed(3) : ''))));
    }
    if (hintEl) {
        hintEl.textContent = predWt > 0 ? `(અંદાજિત: ${predWt.toFixed(3)} ct)` : '';
    }
    
    document.getElementById('qmodal_current_stage').value = String(curStage).toLowerCase();
    document.querySelectorAll('#qmodal_polish_billing_wrap input[type="radio"]').forEach(radio => { radio.checked = false; });
    const stageBadge = document.getElementById('qmodal_cur_stage_badge');
    if (stageBadge) {
        stageBadge.textContent = curStage.toUpperCase().replace('_', ' ');
    }

    // STRICT CHECK: ONLY Boil Return packets can be reassorted
    const isBoilReturn = isBoilReturnStage(curStage);
    const boilDecisionCards = document.getElementById('qmodal_boil_decision_cards');
    const reassortOpt = document.getElementById('qmodal_opt_reassort');

    if (boilDecisionCards) {
        boilDecisionCards.style.display = isBoilReturn ? 'flex' : 'none';
    }
    if (reassortOpt) {
        reassortOpt.style.display = isBoilReturn ? '' : 'none';
        reassortOpt.disabled = !isBoilReturn;
    }

    // If not boil return, strictly enforce normal transfer mode
    if (!isBoilReturn) {
        initialMode = 'transfer';
    }

    selectQuickModalStageByCur(curStage, false);

    const searchInput = document.getElementById('qmodal_party_search');
    if (searchInput) searchInput.value = '';
    onQuickModalStageChange(document.getElementById('qmodal_target_stage').value);

    selectQuickModalPartyById(pkt.party_id ? String(pkt.party_id) : '');

    const locSelect = document.getElementById('qmodal_location');
    if (locSelect) {
        const curLoc = pkt.location || 'Surat';
        let locFound = false;
        for (let i = 0; i < locSelect.options.length; i++) {
            if (locSelect.options[i].value.toLowerCase() === curLoc.toLowerCase()) {
                locSelect.selectedIndex = i;
                locFound = true;
                break;
            }
        }
        if (!locFound) locSelect.value = 'Surat';
    }

    document.getElementById('qmodal_remarks').value = '';
    const shapeSelect = document.getElementById('qmodal_predicted_shape');
    if (shapeSelect) {
        shapeSelect.value = liveShape || '';
    }
    const predPolInput = document.getElementById('qmodal_predicted_polish_weight');
    if (predPolInput) {
        predPolInput.value = livePredPolish > 0 ? livePredPolish.toFixed(3) : '';
    }
    const singleActions = document.getElementById('qmodal_single_actions');
    if (singleActions) {
        singleActions.classList.remove('d-none');
        singleActions.classList.add('d-flex');
    }
    const undoBtn = document.getElementById('qmodal_undo_stage_btn');
    if (undoBtn) undoBtn.classList.remove('d-none');

    const advLink = document.getElementById('qmodal_full_page_link');
    if (advLink) {
        advLink.href = '<?= BASE_URL ?>/modules/process/update_stage.php?id=' + pkt.id;
    }

    if (isBoilReturn) {
        setBoilActionChoice(initialMode === 'reassort' ? 'reassort' : 'polish_stock');
    } else {
        setQuickModalMode(initialMode);
    }
    showQuickStageModalUi();
}

// Convenience function to open modal directly in Re-Assort mode
function openQuickReassortModal(pkt) {
    if (!isBoilReturnStage(pkt.stage)) {
        alert('માત્ર બોઇલ રિટર્ન (Boil Return) થયેલા હીરા જ Re-Assort થઈ શકે છે. અન્ય કોઈ સ્ટેજના હીરા Re-Assort થશે નહીં.');
        return;
    }
    openQuickStageModal(pkt, 'reassort');
}

// Open Bulk Stage & Factory Transfer Modal (Multiple Packets)
function openBulkStageModal(pkts, initialMode = 'transfer') {
    if (!Array.isArray(pkts) || pkts.length === 0) return;
    if (pkts.length === 1) {
        openQuickStageModal(pkts[0], initialMode);
        return;
    }

    document.querySelectorAll('#qmodal_factory_type input[type="radio"]').forEach(radio => { radio.checked = false; });
    const ids = pkts.map(p => p.id);
    const totWt = pkts.reduce((acc, p) => {
        const row = document.querySelector(`.pkt-bulk-cb[data-id="${p.id}"]`)?.closest('tr');
        const origInput = row?.querySelector('input[name^="packet_original_weights["]') || document.querySelector(`input[name="packet_original_weights[${p.id}]"]`);
        const presInput = row?.querySelector('input[name^="packet_present_weights["]') || document.querySelector(`input[name="packet_present_weights[${p.id}]"]`);
        const inputVal = parseFloat(presInput?.value || origInput?.value || '0') || 0;
        const pWeight = parseFloat(p.weight || '0') || 0;
        return acc + (inputVal > 0 ? inputVal : pWeight);
    }, 0);
    const stages = [...new Set(pkts.map(p => p.stage || 'galaxy'))];
    document.getElementById('qmodal_current_stage').value = stages.length === 1 ? String(stages[0]).toLowerCase() : '';
    document.querySelectorAll('#qmodal_polish_billing_wrap input[type="radio"]').forEach(radio => { radio.checked = false; });
    const sampleNames = pkts.slice(0, 3).map(p => p.packet_no).join(', ') + (pkts.length > 3 ? ' +' + (pkts.length - 3) : '');

    document.getElementById('qmodal_packet_id').value = '0';
    document.getElementById('qmodal_packet_ids').value = ids.join(',');
    document.getElementById('qmodal_packet_no').innerHTML = (window.svgIcon ? window.svgIcon('layer-group', 'text-primary', 15) : '') + ` ${pkts.length} હીરા બલ્ક ટ્રાન્સફર`;
    document.getElementById('qmodal_barcode').textContent = sampleNames;
    document.getElementById('qmodal_weight').textContent = totWt.toFixed(3) + ' ct';
    document.getElementById('qmodal_weight_input').value = totWt.toFixed(3);
    updateQuickFactoryTypeFromRanges();

    // Populate Bulk Polish Weight input
    const polInput = document.getElementById('qmodal_polish_weight_input');
    const hintEl = document.getElementById('qmodal_predicted_wt_hint');
    const totPolWt = pkts.reduce((acc, p) => {
        const checkbox = document.querySelector(`.pkt-bulk-cb[data-id="${p.id}"]`);
        const tablePolInput = checkbox?.closest('tr')?.querySelector('input[name^="packet_polish_weights["]');
        const pw = tablePolInput ? (parseFloat(tablePolInput.value || '0') || 0) : (parseFloat(checkbox?.getAttribute('data-polish-weight') || '0') || 0);
        return acc + (pw > 0 ? pw : (parseFloat(p.weight) || 0));
    }, 0);
    if (polInput) {
        polInput.value = totPolWt > 0 ? totPolWt.toFixed(3) : '';
    }
    if (hintEl) {
        hintEl.textContent = `${pkts.length} હીરા (કુલ: ${totPolWt.toFixed(3)} ct)`;
    }

    const stageBadge = document.getElementById('qmodal_cur_stage_badge');
    if (stageBadge) {
        stageBadge.textContent = stages.length === 1 ? stages[0].toUpperCase().replace('_', ' ') : 'મિક્સ સ્ટેજ (' + stages.length + ')';
    }

    // STRICT CHECK FOR BULK: all must be boil return
    const allBoilReturn = pkts.every(p => isBoilReturnStage(p.stage));
    const boilDecisionCards = document.getElementById('qmodal_boil_decision_cards');
    const reassortOpt = document.getElementById('qmodal_opt_reassort');

    if (boilDecisionCards) {
        boilDecisionCards.style.display = allBoilReturn ? 'flex' : 'none';
    }
    if (reassortOpt) {
        reassortOpt.style.display = allBoilReturn ? '' : 'none';
        reassortOpt.disabled = !allBoilReturn;
    }

    if (!allBoilReturn) {
        initialMode = 'transfer';
    }

    selectQuickModalStageByCur(stages[0], stages.length > 1);

    const searchInput = document.getElementById('qmodal_party_search');
    if (searchInput) searchInput.value = '';
    onQuickModalStageChange(document.getElementById('qmodal_target_stage').value);
    selectQuickModalPartyById('');
    document.getElementById('qmodal_remarks').value = '';
    const firstTableShape = document.querySelector(`select[name="packet_predicted_shapes[${pkts[0]?.id}]"]`)?.value || pkts[0]?.expected_shape || '';
    const firstTablePredPol = document.querySelector(`input[name="packet_predicted_polish_weights[${pkts[0]?.id}]"]`)?.value || pkts[0]?.predicted_polish_weight || '';
    const shapeSelect = document.getElementById('qmodal_predicted_shape');
    if (shapeSelect) {
        shapeSelect.value = firstTableShape || '';
    }
    const predPolInput = document.getElementById('qmodal_predicted_polish_weight');
    if (predPolInput) {
        const firstPredWt = parseFloat(firstTablePredPol || '0') || 0;
        predPolInput.value = firstPredWt > 0 ? firstPredWt.toFixed(3) : '';
    }

    const singleActions = document.getElementById('qmodal_single_actions');
    if (singleActions) {
        singleActions.classList.add('d-none');
        singleActions.classList.remove('d-flex');
    }
    const undoBtn = document.getElementById('qmodal_undo_stage_btn');
    if (undoBtn) undoBtn.classList.add('d-none');

    if (allBoilReturn) {
        setBoilActionChoice(initialMode === 'reassort' ? 'reassort' : 'polish_stock');
    } else {
        setQuickModalMode(initialMode);
    }
    showQuickStageModalUi();
}

function openBulkReassortFromSelection() {
    const checked = getCheckedPackets();
    if (checked.length === 0) {
        alert('કૃપા કરીને ઓછામાં ઓછો એક હીરો પસંદ કરો.');
        return;
    }
    const nonBoilReturn = checked.filter(p => !isBoilReturnStage(p.stage));
    if (nonBoilReturn.length > 0) {
        alert('માત્ર બોઇલ રિટર્ન (Boil Return) થયેલા હીરા જ Re-Assort થઈ શકે છે. પસંદ કરેલા હીરામાં અન્ય સ્ટેજના હીરા છે.');
        return;
    }
    openBulkStageModal(checked, 'reassort');
}

// Submit AJAX Stage & Factory Update (Handles both Single & Bulk cleanly)
function submitQuickStageUpdate() {
    const packetId = document.getElementById('qmodal_packet_id').value;
    const packetIds = document.getElementById('qmodal_packet_ids').value;
    const currentMode = document.getElementById('qmodal_current_mode')?.value || 'transfer';
    let targetStage = document.getElementById('qmodal_target_stage').value;
    if (currentMode === 'reassort') {
        targetStage = 'reassort';
    }
    let partyId = document.getElementById('qmodal_party_select').value;
    const location = document.getElementById('qmodal_location').value;
    const remarks = document.getElementById('qmodal_remarks').value.trim();
    const csrfToken = document.getElementById('qmodal_csrf').value;
    const presentWeight = parseFloat(document.getElementById('qmodal_weight_input')?.value || '0') || 0;
    const submitBtn = document.getElementById('qmodal_submit_btn');
    const currentStage = String(document.getElementById('qmodal_current_stage')?.value || '').trim().toLowerCase();
    const polishBillingType = document.querySelector('#qmodal_polish_billing_wrap input[type="radio"]:checked')?.value || '';

    if (currentStage === 'polished'
        && ['boil', 'weekly_boil', 'boil_polish'].includes(targetStage)
        && !polishBillingType) {
        alert('Polishedથી Boiling માટે Pcs/Coating/Normal ભાવ પ્રકાર પસંદ કરો.');
        document.querySelector('#qmodal_polish_billing_wrap input[type="radio"]')?.focus();
        return;
    }

    if (targetStage === 'factory' && presentWeight <= 0) {
        alert('Factory stage માટે હાજર વજન ફરજિયાત છે.');
        document.getElementById('qmodal_weight_input')?.focus();
        return;
    }

    // STRICT CHECK FOR SARIN -> FACTORY:
    // Only allow issue to factory IF:
    // 1. Predicted Shape is present
    // 2. Predicted Polish Weight > 0
    // 3. Recent Weight > 0
    const isTargetFactoryStage = ['factory', 'polishing', 'mfg', 'mfg_polish', 'blocking', 'faceting'].includes(targetStage);
    if (isTargetFactoryStage) {
        const modalShape = document.getElementById('qmodal_predicted_shape')?.value || '';
        const modalPredPolishWt = parseFloat(document.getElementById('qmodal_predicted_polish_weight')?.value || '0') || 0;
        const modalRecentWt = parseFloat(document.getElementById('qmodal_weight_input')?.value || '0') || 0;

        const idsToCheck = packetIds
            ? packetIds.split(',').map(s => s.trim()).filter(Boolean)
            : (packetId && packetId !== '0' ? [String(packetId)] : []);

        const sarinValidationErrors = [];

        idsToCheck.forEach(id => {
            const cb = document.querySelector(`.pkt-bulk-cb[data-id="${id}"]`);
            const tr = cb?.closest('tr');
            const rowStage = String(cb?.getAttribute('data-stage') || currentStage).toLowerCase();
            const isSarinPacket = ['sarin', 'sarine', 'planning', 'planner', 'sarin_final'].includes(rowStage);

            if (isSarinPacket) {
                const rowShapeSelect = tr ? tr.querySelector(`select[name="packet_predicted_shapes[${id}]"]`) : null;
                const rowPredPolishInput = tr ? tr.querySelector(`input[name="packet_predicted_polish_weights[${id}]"]`) : null;
                const rowPresentInput = tr ? tr.querySelector(`input[name="packet_present_weights[${id}]"]`) : null;

                const effectiveShape = (rowShapeSelect && rowShapeSelect.value)
                    ? rowShapeSelect.value
                    : (modalShape || cb?.getAttribute('data-predicted-shape') || (window._currentQuickPacket && String(window._currentQuickPacket.id) === String(id) ? (window._currentQuickPacket.expected_shape || '') : ''));

                const effectivePredPolish = (rowPredPolishInput && parseFloat(rowPredPolishInput.value || '0') > 0)
                    ? parseFloat(rowPredPolishInput.value)
                    : (modalPredPolishWt > 0
                        ? modalPredPolishWt
                        : (parseFloat(cb?.getAttribute('data-predicted-polish-weight') || '0') || (window._currentQuickPacket && String(window._currentQuickPacket.id) === String(id) ? (parseFloat(window._currentQuickPacket.predicted_polish_weight || '0') || 0) : 0)));

                const effectiveRecentWt = (rowPresentInput && parseFloat(rowPresentInput.value || '0') > 0)
                    ? parseFloat(rowPresentInput.value)
                    : (idsToCheck.length === 1 && modalRecentWt > 0
                        ? modalRecentWt
                        : (parseFloat(cb?.getAttribute('data-weight') || '0') || (window._currentQuickPacket && String(window._currentQuickPacket.id) === String(id) ? (parseFloat(window._currentQuickPacket.weight || window._currentQuickPacket.Wt || '0') || 0) : 0)));

                const pktNo = cb?.getAttribute('data-packet-no') || (window._currentQuickPacket && String(window._currentQuickPacket.id) === String(id) ? (window._currentQuickPacket.packet_no || `#${id}`) : `#${id}`);
                const missing = [];
                if (!effectiveShape) missing.push('Predicted Shape (આકાર)');
                if (effectivePredPolish <= 0) missing.push('Predicted Polish Weight (> 0)');
                if (effectiveRecentWt <= 0) missing.push('Recent Weight (> 0)');

                if (missing.length > 0) {
                    sarinValidationErrors.push(`${pktNo}: ${missing.join(', ')}`);
                }
            }
        });

        if (sarinValidationErrors.length > 0) {
            alert("સરીન (Sarin) માંથી ફેક્ટરી (Factory) માં મોકલવા માટે આ 3 વિગતો હોવી ફરજિયાત છે:\n1. Predicted Shape (આકાર)\n2. Predicted Polish Weight (અંદાજિત પોલિશ વજન > 0)\n3. Recent Weight (હાજર વજન > 0)\n\nખૂટતી વિગતો વાળા પેકેટ્સ:\n• " + sarinValidationErrors.join("\n• "));
            return;
        }
    }

    const targetSelect = document.getElementById('qmodal_target_stage');
    const targetRole = targetSelect?.selectedOptions[0]?.getAttribute('data-party-role') || '';
    if (targetRole && (!partyId || partyId === '0')) {
        const visibleFirst = Array.from(document.querySelectorAll('#qmodal_party_list .qmodal-party-item'))
            .find(item => item.style.display !== 'none' && (item.getAttribute('data-party-id') || '') !== '');
        if (visibleFirst) {
            selectQuickParty(visibleFirst);
            partyId = document.getElementById('qmodal_party_select').value;
        } else {
            alert('કૃપા કરીને કારખાનું / પાર્ટી પસંદ કરો.');
            return;
        }
    }

    if ((!packetIds || packetIds === '') && (!packetId || packetId === '0')) {
        alert('પેકેટ પસંદ થયેલ નથી.');
        return;
    }

    if (!targetStage) {
        alert('કૃપા કરીને ટાર્ગેટ સ્ટેજ પસંદ કરો.');
        return;
    }

    const origBtnHtml = submitBtn.innerHTML;
    submitBtn.disabled = true;
    submitBtn.innerHTML = (window.svgIcon ? window.svgIcon('spinner', 'svg-spin me-1', 14) : '') + 'સેવ થઈ રહ્યું છે...';

    const postData = new URLSearchParams();
    postData.append('csrf_token', csrfToken);
    if (packetIds) {
        postData.append('packet_ids', packetIds);
    } else {
        postData.append('packet_id', packetId);
    }
    postData.append('target_stage', targetStage);
    postData.append(
        'polish_billing_type',
        document.querySelector('#qmodal_polish_billing_wrap input[type="radio"]:checked')?.value || ''
    );
    const shapeVal = document.getElementById('qmodal_predicted_shape')?.value || '';
    if (shapeVal) {
        postData.append('predicted_shape', shapeVal);
    }
    const packetPredictedShapes = {};
    if (packetIds) {
        packetIds.split(',').forEach(id => {
            const rowShapeSelect = document.querySelector(`select[name="packet_predicted_shapes[${id}]"]`);
            if (rowShapeSelect && rowShapeSelect.value) {
                packetPredictedShapes[id] = rowShapeSelect.value;
            } else if (shapeVal) {
                packetPredictedShapes[id] = shapeVal;
            }
        });
        postData.append('packet_predicted_shapes', JSON.stringify(packetPredictedShapes));
    } else if (packetId) {
        const rowShapeSelect = document.querySelector(`select[name="packet_predicted_shapes[${packetId}]"]`);
        const effShape = (rowShapeSelect && rowShapeSelect.value) ? rowShapeSelect.value : shapeVal;
        if (effShape) {
            postData.append('predicted_shape', effShape);
            postData.append('packet_predicted_shapes', JSON.stringify({ [packetId]: effShape }));
        }
    }

    const predPolishVal = parseFloat(document.getElementById('qmodal_predicted_polish_weight')?.value || '0') || 0;
    const packetPredictedPolishWeights = {};
    if (packetIds) {
        packetIds.split(',').forEach(id => {
            const rowPredInput = document.querySelector(`input[name="packet_predicted_polish_weights[${id}]"]`);
            const rVal = parseFloat(rowPredInput?.value || '0') || 0;
            if (rVal > 0) {
                packetPredictedPolishWeights[id] = rVal.toFixed(3);
            } else if (predPolishVal > 0) {
                packetPredictedPolishWeights[id] = predPolishVal.toFixed(3);
            }
        });
        postData.append('packet_predicted_polish_weights', JSON.stringify(packetPredictedPolishWeights));
    } else if (packetId) {
        const rowPredInput = document.querySelector(`input[name="packet_predicted_polish_weights[${packetId}]"]`);
        const rVal = parseFloat(rowPredInput?.value || '0') || 0;
        const effPredPolish = predPolishVal > 0 ? predPolishVal : rVal;
        if (effPredPolish > 0) {
            postData.append('predicted_polish_weight', effPredPolish.toFixed(3));
            postData.append('packet_predicted_polish_weights', JSON.stringify({ [packetId]: effPredPolish.toFixed(3) }));
        }
    }
    const packetReturnDates = {};
    if (packetIds) {
        packetIds.split(',').forEach(id => {
            const checkbox = document.querySelector(`.pkt-bulk-cb[data-id="${id}"]`);
            const dateInput = checkbox?.closest('tr')?.querySelector('input[name^="packet_return_dates["]');
            packetReturnDates[id] = checkbox?.getAttribute('data-return-date') || dateInput?.value || '';
        });
        postData.append('packet_return_dates', JSON.stringify(packetReturnDates));
    } else if (packetId) {
        const checkbox = document.querySelector(`.pkt-bulk-cb[data-id="${packetId}"]`);
        const dateInput = checkbox?.closest('tr')?.querySelector('input[name^="packet_return_dates["]');
        postData.append('packet_return_dates', JSON.stringify({
            [packetId]: checkbox?.getAttribute('data-return-date') || dateInput?.value || ''
        }));
    }
    postData.append('present_weight', presentWeight.toFixed(3));
    const packetPresentWeights = {};
    if (packetIds) {
        packetIds.split(',').forEach(id => {
            const cb = document.querySelector(`.pkt-bulk-cb[data-id="${id}"]`);
            const tr = cb?.closest('tr');
            const origInput = tr?.querySelector('input[name^="packet_original_weights["]');
            const presInput = tr?.querySelector('input[name^="packet_present_weights["]');
            const wt = parseFloat(presInput?.value || origInput?.value || cb?.getAttribute('data-weight') || '0') || 0;
            if (wt > 0) {
                packetPresentWeights[id] = wt;
            }
        });
        postData.append('packet_present_weights', JSON.stringify(packetPresentWeights));
    } else if (packetId) {
        const presInput = document.querySelector(`input[name="packet_present_weights[${packetId}]"]`);
        const cb = document.querySelector(`.pkt-bulk-cb[data-id="${packetId}"]`);
        const tr = cb?.closest('tr');
        const origInput = tr?.querySelector('input[name^="packet_original_weights["]');
        const modalWeightInput = parseFloat(document.getElementById('qmodal_weight_input')?.value || '0') || 0;
        const rowVal = parseFloat(presInput?.value || origInput?.value || cb?.getAttribute('data-weight') || '0') || 0;
        const wt = modalWeightInput > 0 ? modalWeightInput : (rowVal > 0 ? rowVal : presentWeight);
        if (wt > 0) {
            packetPresentWeights[packetId] = wt;
            postData.set('present_weight', wt.toFixed(3));
        }
        postData.append('packet_present_weights', JSON.stringify(packetPresentWeights));
    }
    const polishWeight = parseFloat(document.getElementById('qmodal_polish_weight_input')?.value || '0') || 0;
    postData.append('polish_weight', polishWeight > 0 ? polishWeight.toFixed(3) : '');
    const packetPolishWeights = {};
    if (packetIds) {
        packetIds.split(',').forEach(id => {
            const checkbox = document.querySelector(`.pkt-bulk-cb[data-id="${id}"]`);
            const polInput = checkbox?.closest('tr')?.querySelector('input[name^="packet_polish_weights["]');
            const pw = polInput?.value || checkbox?.getAttribute('data-polish-weight') || '';
            if (pw) packetPolishWeights[id] = pw;
        });
        postData.append('packet_polish_weights', JSON.stringify(packetPolishWeights));
    }
    if (targetStage === 'reassort') {
        const lotNo = document.getElementById('qmodal_reassort_lot_no')?.value || '';
        const lotRate = document.getElementById('qmodal_reassort_lot_rate')?.value || '0';
        postData.append('reassort_lot_no', lotNo);
        postData.append('reassort_lot_rate', lotRate);
    }
    postData.append('assigned_party_id', partyId);
    postData.append('assigned_factory_type', document.querySelector('#qmodal_factory_type input[type="radio"]:checked')?.value || '');
    postData.append('current_location', location);
    postData.append('remarks', remarks);

    fetch('<?= BASE_URL ?>/modules/process/ajax_update_stage.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: postData.toString()
    })
    .then(async res => {
        const text = await res.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            const cleanErr = text.replace(/<[^>]*>?/gm, ' ').replace(/\s+/g, ' ').trim();
            throw new Error(cleanErr || 'સર્વર પ્રતિસાદ અમાન્ય છે.');
        }
        return data;
    })
    .then(data => {
        if (data.success) {
            const modalEl = document.getElementById('quickStageModal');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                const modal = bootstrap.Modal.getInstance(modalEl);
                if (modal) modal.hide();
            }

            const goToAssort = (targetStage === 'reassort' && document.getElementById('qmodal_go_to_assort')?.checked && data.redirect_url);

            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: 'success',
                    title: 'સ્ટેજ અપડેટ થઈ ગયું!',
                    text: data.message || 'સફળતાપૂર્વક ટ્રાન્સફર થયું.',
                    timer: goToAssort ? 1200 : 1400,
                    showConfirmButton: false
                }).then(() => {
                    if (goToAssort) {
                        window.location.href = data.redirect_url;
                    } else {
                        window.location.reload();
                    }
                });
            } else {
                alert(data.message || 'સ્ટેજ સફળતાપૂર્વક અપડેટ થયું!');
                if (goToAssort) {
                    window.location.href = data.redirect_url;
                } else {
                    window.location.reload();
                }
            }
        } else {
            alert('ક્ષતિ: ' + (data.message || 'સ્ટેજ અપડેટ થઈ શક્યું નથી.'));
            submitBtn.disabled = false;
            submitBtn.innerHTML = origBtnHtml;
        }
    })
    .catch(err => {
        console.error('AJAX Error:', err);
        alert('સર્વર સાથે સંપર્ક કરવામાં ક્ષતિ: ' + err.message);
        submitBtn.disabled = false;
        submitBtn.innerHTML = origBtnHtml;
    });
}

// ---------- SHARED BULK SELECTION & ONE-CLICK NEXT-STAGE HELPERS ----------
function getCheckedPackets() {
    const list = [];
    document.querySelectorAll('.pkt-bulk-cb:checked').forEach(cb => {
        const tr = cb.closest('tr');
        const origInput = tr ? tr.querySelector('input[name^="packet_original_weights["]') : null;
        const presInput = tr ? tr.querySelector('input[name^="packet_present_weights["]') : null;
        const shapeSelect = tr ? tr.querySelector('select[name^="packet_predicted_shapes["]') : null;
        const predPolInput = tr ? tr.querySelector('input[name^="packet_predicted_polish_weights["]') : null;

        const enteredWt = parseFloat(presInput?.value || origInput?.value || '0') || 0;
        const attrWt = parseFloat(cb.getAttribute('data-weight') || '0') || 0;
        const effectiveWt = enteredWt > 0 ? enteredWt : attrWt;

        const effectiveShape = (shapeSelect && shapeSelect.value) ? shapeSelect.value : (cb.getAttribute('data-predicted-shape') || '');
        const effectivePredPol = (predPolInput && parseFloat(predPolInput.value || '0') > 0)
            ? parseFloat(predPolInput.value)
            : (parseFloat(cb.getAttribute('data-predicted-polish-weight') || '0') || 0);

        list.push({
            id: parseInt(cb.getAttribute('data-id') || '0', 10),
            packet_no: cb.getAttribute('data-packet-no') || '',
            barcode: cb.getAttribute('data-barcode') || '',
            weight: effectiveWt,
            stage: cb.getAttribute('data-stage') || 'galaxy',
            location: cb.getAttribute('data-location') || 'Surat',
            party_id: parseInt(cb.getAttribute('data-party-id') || '0', 10),
            return_date: cb.getAttribute('data-return-date') || '',
            polish_weight: parseFloat(cb.getAttribute('data-polish-weight') || '0') || 0,
            expected_shape: effectiveShape,
            predicted_polish_weight: effectivePredPol
        });
    });
    return list.filter(p => p.id > 0);
}

function refreshBulkSelectionBar() {
    const selected = getCheckedPackets();
    const bar = document.getElementById('bulkStageStickyBar');
    if (!bar) return;
    if (selected.length === 0) {
        bar.style.display = 'none';
        return;
    }
    const totWt = selected.reduce((acc, p) => acc + p.weight, 0);
    const cntEl = document.getElementById('bulk_bar_count');
    const wtEl = document.getElementById('bulk_bar_weight');
    if (cntEl) cntEl.textContent = selected.length + ' હીરા સિલેક્ટ';
    if (wtEl) wtEl.textContent = totWt.toFixed(3) + ' ct';

    // Show Re-Assort button in bulk bar ONLY if ALL selected packets are in Boil Return
    const allBoilReturn = selected.length > 0 && selected.every(p => isBoilReturnStage(p.stage));
    const bulkReassortBtn = document.getElementById('bulk_reassort_btn');
    if (bulkReassortBtn) {
        bulkReassortBtn.style.display = allBoilReturn ? 'inline-flex' : 'none';
    }

    bar.style.display = 'flex';
}

function toggleKapanSelectAll(masterCb, containerId) {
    const container = document.getElementById(containerId);
    if (!container) return;
    const isChecked = !!masterCb.checked;
    container.querySelectorAll('.pkt-bulk-cb').forEach(cb => {
        cb.checked = isChecked;
    });
    refreshBulkSelectionBar();
}

function syncKapanMasterCheckbox(containerId) {
    const container = document.getElementById(containerId);
    if (!container) return;
    const masters = container.querySelectorAll('.kapan-select-all');
    const cbs = container.querySelectorAll('.pkt-bulk-cb');
    if (masters.length > 0 && cbs.length > 0) {
        const checkedCnt = container.querySelectorAll('.pkt-bulk-cb:checked').length;
        const allChecked = (checkedCnt === cbs.length);
        const isIndeterminate = (checkedCnt > 0 && checkedCnt < cbs.length);
        masters.forEach(master => {
            master.checked = allChecked;
            master.indeterminate = isIndeterminate;
        });
    }
    refreshBulkSelectionBar();
}

function applyKapanRangeSelect(inputEl, containerId) {
    const container = document.getElementById(containerId);
    if (!container || !inputEl) return;
    const raw = (inputEl.value || '').trim();
    if (!raw) return;

    const pickedIndices = new Set();
    raw.split(',').forEach(part => {
        const clean = part.trim();
        if (!clean) return;
        if (clean.includes('-')) {
            const [s, e] = clean.split('-').map(n => parseInt(n.trim(), 10));
            if (!isNaN(s) && !isNaN(e)) {
                const start = Math.min(s, e);
                const end = Math.max(s, e);
                for (let i = start; i <= end; i++) pickedIndices.add(i);
            }
        } else {
            const single = parseInt(clean, 10);
            if (!isNaN(single)) pickedIndices.add(single);
        }
    });

    if (pickedIndices.size === 0) return;
    container.querySelectorAll('.pkt-bulk-cb').forEach(cb => {
        const rIdx = parseInt(cb.getAttribute('data-row-idx') || '0', 10);
        if (pickedIndices.has(rIdx)) cb.checked = true;
    });
    syncKapanMasterCheckbox(containerId);
}

function clearBulkSelection() {
    document.querySelectorAll('.pkt-bulk-cb, .kapan-select-all').forEach(cb => {
        cb.checked = false;
        cb.indeterminate = false;
    });
    refreshBulkSelectionBar();
}

function openBulkModalFromSelection() {
    const selected = getCheckedPackets();
    if (selected.length > 0) openBulkStageModal(selected);
}

function saveSelectedReturnDates() {
    const dateInput = document.getElementById('bulk_bar_return_date');
    const returnDate = dateInput?.value || '';
    const selected = getCheckedPackets();

    if (selected.length === 0) {
        alert('પહેલા 1 અથવા વધુ packet select કરો.');
        return;
    }
    if (!returnDate) {
        alert('રિટર્ન તારીખ select કરો.');
        dateInput?.focus();
        return;
    }

    const weightForm = document.getElementById('jobWorkOriginalWeightForm') || document.getElementById('kapanWeightsForm');
    if (!weightForm) {
        alert('Table save form મળી નથી.');
        return;
    }

    selected.forEach(packet => {
        const checkbox = document.querySelector(`.pkt-bulk-cb[data-id="${packet.id}"]`);
        if (!checkbox) return;
        const row = checkbox.closest('tr');
        let dateField = row?.querySelector('input[name^="packet_return_dates["]');
        if (!dateField) {
            dateField = document.createElement('input');
            dateField.type = 'hidden';
            dateField.name = `packet_return_dates[${packet.id}]`;
            weightForm.appendChild(dateField);
        }
        dateField.value = returnDate;
        checkbox.setAttribute('data-return-date', returnDate);
    });

    if (typeof weightForm.requestSubmit === 'function') {
        weightForm.requestSubmit();
    } else {
        weightForm.submit();
    }
}

function undoLastPacketStage() {
    const packetId = parseInt(document.getElementById('qmodal_packet_id')?.value || '0', 10);
    const packetIds = document.getElementById('qmodal_packet_ids')?.value || '';
    if (!packetId || packetIds) {
        alert('માત્ર એક પેકેટ માટે છેલ્લું સ્ટેજ Undo કરી શકાય.');
        return;
    }
    erpConfirmAction('છેલ્લું stage Undo કરો?', () => undoLastPacketStageConfirmed(packetId), {danger:true});
}

function undoLastPacketStageConfirmed(packetId) {

    const csrfToken = document.getElementById('qmodal_csrf')?.value || '';
    const postData = new URLSearchParams();
    postData.append('csrf_token', csrfToken);
    postData.append('packet_id', String(packetId));
    postData.append('undo_last_stage', '1');

    const btn = document.getElementById('qmodal_undo_stage_btn');
    if (btn) { btn.disabled = true; }

    fetch('<?= BASE_URL ?>/modules/process/ajax_update_stage.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: postData.toString()
    })
    .then(res => res.json())
    .then(data => {
        if (!data.success) throw new Error(data.message || 'Stage Undo નિષ્ફળ ગયું.');
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'success',
                title: 'સ્ટેજ Undo થયું',
                text: data.message,
                timer: 1300,
                showConfirmButton: false
            }).then(() => window.location.reload());
        } else {
            alert(data.message);
            window.location.reload();
        }
    })
    .catch(err => {
        alert(err.message);
        if (btn) { btn.disabled = false; }
    });
}
</script>
