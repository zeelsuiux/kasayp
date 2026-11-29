        </main>
        <footer class="app-footer d-flex justify-content-between align-items-center text-muted mt-auto">
            <span>&copy; <?= date('Y') ?> <strong class="text-dark"><?= APP_NAME ?></strong></span>
            <span>v<?= APP_VERSION ?></span>
        </footer>
    </div>
</div>

<!-- ================= GLOBAL COMMAND PALETTE (CTRL + K) ================= -->
<div class="modal fade command-palette-modal" id="globalCommandModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 650px;">
        <div class="modal-content shadow-lg border-0">
            <div class="command-search-header">
                <span class="text-primary fs-5 flex-shrink-0"><?= svg_icon('search', '', 20) ?></span>
                <input type="text" class="command-search-input" id="commandModalInput" placeholder="પાર્ટી, ખરીદી નં, જાંગડ કે કાપન સર્ચ કરો... (Esc = બંધ)" autocomplete="off">
                <button type="button" class="btn-close shadow-none" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="command-results-list" id="commandModalResults">
                <!-- Dynamically populated via AJAX -->
            </div>
            <div class="d-flex justify-content-between align-items-center px-3 py-2 bg-light border-top text-muted small" style="font-size: 0.74rem;">
                <div><span class="fw-bold font-mono">↑↓</span> નેવિગેટ • <span class="fw-bold font-mono">Enter</span> સિલેક્ટ • <span class="fw-bold font-mono">Esc</span> બંધ</div>
                <div><strong class="text-dark">Kasyap Diamond ERP</strong> • Enterprise Search</div>
            </div>
        </div>
    </div>
</div>

<!-- ================= GLOBAL ERP ALERT / CONFIRM DIALOG ================= -->
<div class="modal fade" id="erpGlobalDialog" tabindex="-1" aria-hidden="true" style="z-index: 1065;">
    <div class="modal-dialog modal-dialog-centered modal-sm" style="max-width: 430px;">
        <div class="modal-content erp-dialog-content border-0 shadow-lg">
            <div class="erp-dialog-accent" id="erp_dialog_accent"></div>
            <div class="modal-body px-4 pt-4 pb-3 text-center">
                <div id="erp_dialog_icon" class="erp-dialog-icon mb-3"></div>
                <h6 id="erp_dialog_title" class="fw-bold text-dark mb-2">માહિતી</h6>
                <div id="erp_dialog_message" class="text-secondary small lh-base">-</div>
            </div>
            <div id="erp_dialog_footer" class="modal-footer border-0 px-4 pb-4 justify-content-center gap-2">
                <button type="button" id="erp_dialog_cancel" class="btn btn-light border rounded-pill px-4" data-bs-dismiss="modal">રદ</button>
                <button type="button" id="erp_dialog_confirm" class="btn btn-primary rounded-pill px-4">ઓકે</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>/assets/js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/chart.umd.js"></script>
<script src="<?= BASE_URL ?>/assets/vendor/tom-select/tom-select.complete.min.js?v=<?= filemtime(__DIR__ . '/../assets/vendor/tom-select/tom-select.complete.min.js') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/diamond.js?v=<?= filemtime(__DIR__ . '/../assets/css/diamond.css') ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/i18n.js?v=<?= filemtime(__DIR__ . '/../assets/js/i18n.js') ?>"></script>

<script>
(function() {
    function updateFullscreenButton(panel, isFullscreen) {
        const button = panel.querySelector('[onclick*="toggleErpFullscreenPanel"]');
        if (!button) return;
        const enterIcon = button.querySelector('[data-fullscreen-enter]');
        const exitIcon = button.querySelector('[data-fullscreen-exit]');
        if (enterIcon) enterIcon.classList.toggle('d-none', isFullscreen);
        if (exitIcon) exitIcon.classList.toggle('d-none', !isFullscreen);
        button.setAttribute('aria-pressed', isFullscreen ? 'true' : 'false');
        button.setAttribute('aria-label', isFullscreen ? 'Exit full screen' : 'Full screen');
        button.title = isFullscreen ? 'Exit full screen' : 'Full screen';
    }

    function exitFullscreen(panel) {
        panel.classList.remove('erp-fullscreen-panel');
        document.body.classList.toggle('erp-fullscreen-panel-active', !!document.querySelector('.erp-fullscreen-panel'));
        updateFullscreenButton(panel, false);

        const currentUrl = new URL(window.location.href);
        if (currentUrl.pathname.endsWith('/modules/kapan/view.php') && currentUrl.searchParams.get('fullscreen') === '1') {
            currentUrl.searchParams.delete('fullscreen');
            window.history.replaceState(null, '', currentUrl.pathname + currentUrl.search + currentUrl.hash);
        }

        const collapse = panel.querySelector('.jw-rep-collapse');
        delete panel.dataset.fullscreenWasCollapsed;
    }

    window.toggleErpFullscreenPanel = function(button, event) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }
        const panel = button.closest('[data-erp-fullscreen-panel]');
        if (!panel) return;

        if (panel.classList.contains('erp-fullscreen-panel')) {
            exitFullscreen(panel);
            return;
        }

        document.querySelectorAll('.erp-fullscreen-panel').forEach(function(activePanel) {
            exitFullscreen(activePanel);
        });

        const collapse = panel.querySelector('.jw-rep-collapse');
        if (collapse) {
            collapse.classList.add('show');
            if (window.bootstrap && window.bootstrap.Collapse) {
                window.bootstrap.Collapse.getOrCreateInstance(collapse, {toggle: false}).show();
            }
            const header = panel.querySelector('.jw-rep-header-bar');
            if (header) {
                header.classList.remove('collapsed');
                header.setAttribute('aria-expanded', 'true');
            }
        }

        panel.classList.add('erp-fullscreen-panel');
        document.body.classList.add('erp-fullscreen-panel-active');
        updateFullscreenButton(panel, true);
    };

    // When panel is in Fullscreen mode: keep it ALWAYS OPEN, prevent collapsing
    document.addEventListener('click', function(event) {
        const header = event.target.closest('.jw-rep-header-bar');
        if (!header) return;
        const panel = header.closest('.erp-fullscreen-panel');
        if (!panel) return;

        // In Fullscreen mode: always keep open
        event.preventDefault();
        event.stopPropagation();

        const collapse = panel.querySelector('.jw-rep-collapse');
        if (collapse) {
            collapse.classList.add('show');
            if (window.bootstrap && window.bootstrap.Collapse) {
                window.bootstrap.Collapse.getOrCreateInstance(collapse, {toggle: false}).show();
            }
        }
        header.classList.remove('collapsed');
        header.setAttribute('aria-expanded', 'true');
    }, true);

    document.addEventListener('keydown', function(event) {
        if (event.key !== 'Escape') return;
        const panel = document.querySelector('.erp-fullscreen-panel');
        if (panel) exitFullscreen(panel);
    });
})();
</script>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        const dropdownPlaceholderText = 'પસંદ કરો';

        function applyGlobalActionColumns(root) {
            if (!root || !root.querySelectorAll) return;
            const tables = [];
            if (root.matches && root.matches('table')) tables.push(root);
            root.querySelectorAll('table').forEach(function(table) {
                tables.push(table);
            });

            function findCellAtColumn(row, targetColumn) {
                let column = 0;
                for (const cell of row.cells) {
                    const span = Math.max(1, cell.colSpan || 1);
                    if (targetColumn >= column && targetColumn < column + span) {
                        return cell;
                    }
                    column += span;
                }
                return null;
            }

            tables.forEach(function(table) {
                let maxActionControls = 0;
                const rows = table.querySelectorAll('thead tr');
                rows.forEach(function(headerRow) {
                    let column = 0;
                    Array.from(headerRow.cells).forEach(function(header) {
                        const label = header.textContent.replace(/\s+/g, ' ').trim();
                        const isActionHeader = /(?:^|[^a-z])(Action|Actions|એક્શન|એક્શન્સ|વિગતવાર|વસૂલાત એક્શન|ચુકવણી એક્શન)(?:$|[^a-z])/i.test(label)
                            || header.getAttribute('data-col') === 'action'
                            || header.classList.contains('table-actions')
                            || header.classList.contains('table-sticky-action');
                        if (isActionHeader) {
                            header.classList.add('global-action-column');
                            const actionColumn = column;

                            table.querySelectorAll('tbody tr, tfoot tr').forEach(function(dataRow) {
                                const cell = findCellAtColumn(dataRow, actionColumn);
                                if (!cell || cell.colSpan !== 1) return;
                                cell.classList.add('global-action-column');
                                maxActionControls = Math.max(
                                    maxActionControls,
                                    cell.querySelectorAll('button, a.btn, .button').length
                                );
                            });
                        }
                        column += Math.max(1, header.colSpan || 1);
                    });
                });

                table.querySelectorAll('td[data-col="action"], td.table-actions, td.table-sticky-action').forEach(function(actionCell) {
                    if (actionCell.colSpan !== 1) return;
                    actionCell.classList.add('global-action-column');
                    maxActionControls = Math.max(
                        maxActionControls,
                        actionCell.querySelectorAll('button, a.btn, .button').length
                    );
                });

                if (maxActionControls > 0) {
                    const actionWidth = Math.min(220, Math.max(92, maxActionControls * 36 + 16));
                    table.style.setProperty('--erp-action-column-width', actionWidth + 'px');
                }

                table.querySelectorAll('td.global-action-column').forEach(function(actionCell) {
                    actionCell.querySelectorAll('button, a.btn').forEach(function(control) {
                        const label = control.textContent.replace(/\s+/g, ' ').trim();
                        if (label) {
                            control.setAttribute('aria-label', label);
                            if (!control.getAttribute('title')) control.setAttribute('title', label);
                        }
                    });
                });
            });
        }

        function addDropdownPlaceholders(root) {
            if (!root || !root.querySelectorAll) return;
            const selects = [];
            if (root.matches && root.matches('select')) selects.push(root);
            root.querySelectorAll('select').forEach(function(select) {
                selects.push(select);
            });

            selects.forEach(function(select) {
                if (select.multiple || select.size > 1) return;
                if (select.dataset.dropdownPlaceholderApplied === 'true') return;

                const currentValue = select.value;
                let emptyOption = null;
                Array.from(select.options).forEach(function(option) {
                    if (option.value === '' && emptyOption === null) emptyOption = option;
                });

                if (emptyOption) {
                    const emptyText = emptyOption.textContent.trim();
                    const isPlaceholderOption = emptyText === '' || /^(-+|--.*--|select|choose|please select|પસંદ કરો)$/i.test(emptyText);
                    if (isPlaceholderOption) {
                        if (!emptyOption.disabled) {
                            emptyOption.disabled = true;
                            emptyOption.hidden = true;
                        }
                        emptyOption.textContent = dropdownPlaceholderText;
                        if (select.value === '' || select.selectedIndex < 0) {
                            emptyOption.selected = true;
                        }
                        select.setAttribute('aria-placeholder', dropdownPlaceholderText);
                    }
                } else if (currentValue === '') {
                    emptyOption = document.createElement('option');
                    emptyOption.value = '';
                    emptyOption.textContent = dropdownPlaceholderText;
                    emptyOption.disabled = true;
                    emptyOption.hidden = true;
                    emptyOption.selected = true;
                    select.insertBefore(emptyOption, select.firstChild);
                }

                if (emptyOption) {
                    select.setAttribute('aria-placeholder', dropdownPlaceholderText);
                    if (select.tomselect) {
                        select.tomselect.settings.placeholder = dropdownPlaceholderText;
                        select.tomselect.inputState();
                    }
                }
                select.dataset.dropdownPlaceholderApplied = 'true';
            });
        }

        const conciseReplacements = [
            [/\bPlease select\b/gi, 'Select'],
            [/\bPlease enter\b/gi, 'Enter'],
            [/\bPlease choose\b/gi, 'Choose'],
            [/\bPlease provide\b/gi, 'Enter'],
            [/\bNo records found\b/gi, 'No records'],
            [/\bNo data available\b/gi, 'No data'],
            [/\bView details\b/gi, 'View'],
            [/\bin order to\b/gi, 'to'],
            [/\bsuccessfully saved\b/gi, 'saved'],
            [/\bTotal number of\b/gi, 'Total'],
            [/\bView Details\b/gi, 'View'],
            [/\bBack to List\b/gi, 'Back'],
            [/\bCreate New\b/gi, 'New'],
            [/\bNew Record\b/gi, 'New'],
            [/\bSave Changes\b/gi, 'Save'],
            [/\bUpdate Changes\b/gi, 'Save'],
            [/\bDelete Record\b/gi, 'Delete'],
            [/\bSearch Records\b/gi, 'Search'],
            [/\bTotal Records\b/gi, 'Records'],
            [/\bMFG Later Tag Created Date\b/gi, 'Tag Date'],
            [/\bKapan Created Date\b/gi, 'Kapan Date'],
            [/\bTotal Rough Inventory\b/gi, 'Rough Stock'],
            [/\bPending Assortment Lots\b/gi, 'Pending Assort'],
            [/\bAll Tasks History\b/gi, 'Task History'],
            [/\bParts Allocation & Routing\b/gi, 'Parts / Route'],
            [/\bSerial Number\b/gi, 'Sr No.'],
            [/\bAssort Number\b/gi, 'Assort No.'],
            [/\bPurchase Number\b/gi, 'Purchase No.'],
            [/\bPacket Number\b/gi, 'Packet No.'],
            [/\bKapan Number\b/gi, 'Kapan No.'],
            [/\bPurchase Date\b/gi, 'Pur. Date'],
            [/\bComplete Date\b/gi, 'Done Date'],
            [/\bParty Name\b/gi, 'Party'],
            [/\bBroker Name\b/gi, 'Broker'],
            [/\bAverage\b/gi, 'Avg'],
            [/\bPcs\s*\/\s*Weight\b/gi, 'Pcs / Wt'],
            [/\bApprox(?:imate)? Price\b/gi, 'Rate'],
            [/\bEstimated Price\b/gi, 'Est. Rate'],
            [/\bEstimated\b/gi, 'Est.'],
            [/\bApproximate\b/gi, 'Approx.'],
            [/\bWeight\b/gi, 'Wt'],
            [/\bQuantity\b/gi, 'Qty'],
            [/\bAmount\b/gi, 'Amt'],
            [/\bNumber\b/gi, 'No.'],
            [/કૃપા કરીને/g, 'કૃપા કરી'],
            [/સફળતાપૂર્વક/g, 'સફળ'],
            [/વધુ વિગતો/g, 'વિગતો'],
            [/વિગતવાર માહિતી/g, 'વિગતો'],
            [/વિગતો? જુઓ/g, 'જુઓ'],
            [/લિસ્ટ પર પાછા જાઓ/g, 'પાછા'],
            [/લિસ્ટ જુઓ/g, 'લિસ્ટ'],
            [/\s+\((?:View|Edit|Delete|Save|Cancel)\)/gi, '']
        ];

        const conciseCopySelector = 'table thead th, table caption, h1, h2, h3, h4, h5, h6, legend, label, input[placeholder], textarea[placeholder], .btn, button, .nav-link, .card-header, .card-title, .card-subtitle, .modal-title, .kpi-label, .breadcrumb-item, .alert, [role="alert"], .toast, .form-text, .help-text, .empty-state, .card .small.text-muted, .card-erp .small.text-muted';

        function makeConcise(text) {
            conciseReplacements.forEach(function(replacement) {
                text = text.replace(replacement[0], replacement[1]);
            });
            return text;
        }

        function shortenUiCopy(root) {
            const elements = [];
            if (root.matches && root.matches(conciseCopySelector)) {
                elements.push(root);
            }
            if (root.querySelectorAll) {
                elements.push.apply(elements, root.querySelectorAll(conciseCopySelector));
            }

            elements.forEach(function(element) {
                if (element.dataset.conciseCopyApplied === 'true') return;

                const isPlaceholder = element.matches('input[placeholder], textarea[placeholder]');
                const original = isPlaceholder
                    ? element.getAttribute('placeholder')
                    : element.textContent.replace(/\s+/g, ' ').trim();
                if (!original) return;

                if (isPlaceholder) {
                    element.setAttribute('placeholder', makeConcise(original));
                } else {
                    const textWalker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT, {
                        acceptNode: function(node) {
                            const parent = node.parentElement;
                            if (!parent || parent.closest('table tbody, .font-mono, code, pre, input, textarea, select, [data-ui-copy-skip]')) {
                                return NodeFilter.FILTER_REJECT;
                            }
                            return NodeFilter.FILTER_ACCEPT;
                        }
                    });
                    const textNodes = [];
                    let textNode;
                    while ((textNode = textWalker.nextNode())) {
                        textNodes.push(textNode);
                    }

                    textNodes.forEach(function(node) {
                        node.nodeValue = makeConcise(node.nodeValue);
                    });
                }

                const shortened = isPlaceholder
                    ? element.getAttribute('placeholder')
                    : element.textContent.replace(/\s+/g, ' ').trim();
                if (shortened !== original) {
                    if (!element.hasAttribute('aria-label')) element.setAttribute('aria-label', original);
                }
                element.dataset.conciseCopyApplied = 'true';
            });
        }

        applyGlobalActionColumns(document);
        addDropdownPlaceholders(document);
        shortenUiCopy(document);
        const conciseCopyObserver = new MutationObserver(function(mutations) {
            mutations.forEach(function(mutation) {
                mutation.addedNodes.forEach(function(node) {
                    if (node.nodeType === Node.ELEMENT_NODE) {
                        applyGlobalActionColumns(node);
                        addDropdownPlaceholders(node);
                        shortenUiCopy(node);
                    }
                });
            });
        });
        conciseCopyObserver.observe(document.body, { childList: true, subtree: true });
    });

    // ----------------------------------------------------
    // Enterprise Table Density Management
    // ----------------------------------------------------
    window.toggleTableDensity = function() {
        const isCompact = document.body.classList.toggle('table-compact');
        localStorage.setItem('erp_table_density', isCompact ? 'compact' : 'comfortable');
        const btn = document.getElementById('densityToggleBtn');
        if (btn) {
            btn.classList.toggle('text-primary', isCompact);
        }
    };

    if (localStorage.getItem('erp_table_density') === 'compact') {
        document.body.classList.add('table-compact');
        document.getElementById('densityToggleBtn')?.classList.add('text-primary');
    }

    // ----------------------------------------------------
    // Global Command Palette / Spotlight Search (Ctrl + K)
    // ----------------------------------------------------
    let commandModalInstance = null;
    let searchDebounceTimer = null;

    window.openGlobalCommandPalette = function() {
        const modalEl = document.getElementById('globalCommandModal');
        if (!modalEl) return;
        if (!commandModalInstance) {
            commandModalInstance = new bootstrap.Modal(modalEl);
        }
        commandModalInstance.show();
        setTimeout(() => {
            const inp = document.getElementById('commandModalInput');
            if (inp) {
                inp.value = '';
                inp.focus();
                loadCommandResults('');
            }
        }, 150);
    };

    function loadCommandResults(query) {
        const container = document.getElementById('commandModalResults');
        if (!container) return;
        container.innerHTML = '<div class="text-center py-4 text-muted small"><span class="spinner-border spinner-border-sm me-2"></span>શોધી રહ્યું છે...</div>';

        fetch(window.BASE_URL + '/ajax/global_search.php?q=' + encodeURIComponent(query))
            .then(res => res.json())
            .then(data => {
                if (!data.success || !data.categories || data.categories.length === 0) {
                    container.innerHTML = '<div class="text-center py-4 text-muted small">કોઈ પરિણામ મળ્યા નથી. કૃપા કરીને અન્ય કીવર્ડથી પ્રયાસ કરો.</div>';
                    return;
                }

                let html = '';
                data.categories.forEach(cat => {
                    html += `<div class="command-category-title">${escapeHtml(cat.name)}</div>`;
                    cat.items.forEach(item => {
                        html += `
                        <a href="${item.url}" class="command-item">
                            <div class="d-flex align-items-center gap-2.5 overflow-hidden">
                                <span class="badge bg-${item.badge_color || 'primary'}-subtle text-${item.badge_color || 'primary'} border border-${item.badge_color || 'primary'}-subtle font-mono command-badge flex-shrink-0">${escapeHtml(item.badge || 'Link')}</span>
                                <div class="overflow-hidden">
                                    <div class="fw-bold text-dark text-truncate command-title fs-7">${escapeHtml(item.title)}</div>
                                    <div class="text-muted small text-truncate" style="font-size: 0.75rem;">${escapeHtml(item.subtitle || '')}</div>
                                </div>
                            </div>
                            <span class="text-muted small ms-2">➔</span>
                        </a>`;
                    });
                });
                container.innerHTML = html;
            })
            .catch(() => {
                container.innerHTML = '<div class="text-center py-4 text-danger small">સર્ચ સર્વર સાથે સંપર્ક થઈ શક્યો નથી.</div>';
            });
    }

    document.getElementById('commandModalInput')?.addEventListener('input', function() {
        clearTimeout(searchDebounceTimer);
        const q = this.value.trim();
        searchDebounceTimer = setTimeout(() => {
            loadCommandResults(q);
        }, 180);
    });

    // ----------------------------------------------------
    // Keyboard Shortcuts & Enter-To-Next-Field Navigation
    // ----------------------------------------------------
    window.addEventListener('keydown', function(e) {
        // Ctrl+K or Cmd+K opens Command Palette
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            openGlobalCommandPalette();
            return;
        }

        // Enter key to Next Field inside data entry forms (ignoring textarea, buttons, search)
        if (e.key === 'Enter' && e.target.matches('input:not([type=submit]):not([type=button]):not([type=checkbox]):not([type=radio]), select')) {
            if (e.target.closest('#globalCommandModal') || e.target.id === 'globalSearchInput') return;
            const form = e.target.form;
            if (!form) return;

            const focusables = Array.from(form.querySelectorAll('input:not([type=hidden]):not([readonly]):not([disabled]), select:not([disabled]), textarea:not([disabled])'));
            const idx = focusables.indexOf(e.target);
            if (idx > -1 && idx < focusables.length - 1) {
                e.preventDefault();
                focusables[idx + 1].focus();
            }
        }
    });

    // Auto-focus on first visible input inside shown modals
    document.addEventListener('shown.bs.modal', function(e) {
        if (e.target.id === 'globalCommandModal') return;
        const firstInput = e.target.querySelector('input:not([type=hidden]):not([readonly]):not([disabled]), select:not([disabled])');
        if (firstInput) firstInput.focus();
    });

    // Auto dismiss Bootstrap floating toasts after 4 seconds
    document.querySelectorAll('.app-floating-toast').forEach(tEl => {
        const toast = new bootstrap.Toast(tEl, { delay: 4000 });
        toast.show();
    });

    // Responsive Sidebar Toggle
    (function() {
        const sidebar = document.getElementById('sidebar-wrapper');
        const toggleBtn = document.getElementById('sidebarToggle');
        if (!sidebar) return;

        let tooltip = document.getElementById('sidebar-flyout-tooltip');
        if (!tooltip) {
            tooltip = document.createElement('div');
            tooltip.id = 'sidebar-flyout-tooltip';
            tooltip.className = 'sidebar-flyout-tooltip';
            document.body.appendChild(tooltip);
        }

        if (toggleBtn) {
            toggleBtn.addEventListener('click', function(e) {
                e.preventDefault();
                if (window.innerWidth < 992) {
                    sidebar.classList.toggle('show-mobile');
                    let backdrop = document.querySelector('.sidebar-backdrop');
                    if (sidebar.classList.contains('show-mobile')) {
                        if (!backdrop) {
                            backdrop = document.createElement('div');
                            backdrop.className = 'sidebar-backdrop';
                            document.body.appendChild(backdrop);
                            backdrop.addEventListener('click', function() {
                                sidebar.classList.remove('show-mobile');
                                backdrop.remove();
                            });
                        }
                    } else if (backdrop) {
                        backdrop.remove();
                    }
                } else {
                    sidebar.classList.toggle('collapsed');
                    localStorage.setItem('sidebar_collapsed', sidebar.classList.contains('collapsed') ? '1' : '0');
                }
                tooltip.classList.remove('show');
            });
        }

        const closeBtn = document.getElementById('sidebarCloseBtn');
        if (closeBtn) {
            closeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                sidebar.classList.remove('show-mobile');
                const backdrop = document.querySelector('.sidebar-backdrop');
                if (backdrop) backdrop.remove();
                tooltip.classList.remove('show');
            });
        }

        function showFlyout(targetEl) {
            if (!sidebar.classList.contains('collapsed') || window.innerWidth < 992) {
                tooltip.classList.remove('show');
                return;
            }
            const title = targetEl.getAttribute('data-title') || targetEl.querySelector('span')?.textContent?.trim();
            if (!title) return;
            const rect = targetEl.getBoundingClientRect();
            tooltip.textContent = title;
            tooltip.style.top = Math.round(rect.top + (rect.height / 2)) + 'px';
            tooltip.style.left = Math.round(rect.right + 10) + 'px';
            tooltip.classList.add('show');
        }

        function hideFlyout() {
            tooltip.classList.remove('show');
        }

        const navItems = sidebar.querySelectorAll('.nav-link, .brand-icon-box');
        navItems.forEach(item => {
            item.addEventListener('mouseenter', function() { showFlyout(this); });
            item.addEventListener('mouseleave', hideFlyout);
            item.addEventListener('click', hideFlyout);
        });

        const scrollArea = sidebar.querySelector('.sidebar-scroll');
        if (scrollArea) {
            scrollArea.addEventListener('scroll', hideFlyout, { passive: true });
        }
        window.addEventListener('scroll', hideFlyout, { passive: true });
    })();
</script>

<script>
(function() {
    function getDialog() {
        return document.getElementById('erpGlobalDialog');
    }

    window.erpAlert = function(message, type) {
        type = type || 'info';
        const modalEl = getDialog();
        if (!modalEl || typeof bootstrap === 'undefined') return;
        const accent = document.getElementById('erp_dialog_accent');
        const icon = document.getElementById('erp_dialog_icon');
        const title = document.getElementById('erp_dialog_title');
        const text = document.getElementById('erp_dialog_message');
        const cancel = document.getElementById('erp_dialog_cancel');
        const confirm = document.getElementById('erp_dialog_confirm');
        const isDanger = type === 'error';
        accent.style.background = isDanger ? '#dc2626' : (type === 'success' ? '#16a34a' : '#2563eb');
        icon.className = 'erp-dialog-icon mb-3' + (isDanger ? ' danger' : (type === 'success' ? ' success' : ''));
        icon.innerHTML = window.svgIcon ? window.svgIcon(isDanger ? 'triangle-exclamation' : (type === 'success' ? 'circle-check' : 'circle-info'), '', 24) : '!';
        title.textContent = isDanger ? 'ભૂલ' : (type === 'success' ? 'સફળ' : 'માહિતી');
        text.textContent = String(message || '');
        cancel.style.display = 'none';
        confirm.textContent = 'ઓકે';
        confirm.className = 'btn rounded-pill px-4 ' + (isDanger ? 'btn-danger' : 'btn-primary');
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
    };

    window.erpConfirm = function(message, options) {
        options = options || {};
        const modalEl = getDialog();
        if (!modalEl || typeof bootstrap === 'undefined' || !bootstrap.Modal) {
            return Promise.resolve(window.confirm(message));
        }
        return new Promise(resolve => {
            const accent = document.getElementById('erp_dialog_accent');
            const icon = document.getElementById('erp_dialog_icon');
            const title = document.getElementById('erp_dialog_title');
            const text = document.getElementById('erp_dialog_message');
            const cancel = document.getElementById('erp_dialog_cancel');
            const confirm = document.getElementById('erp_dialog_confirm');

            if (!accent || !icon || !title || !text || !cancel || !confirm) {
                resolve(window.confirm(message));
                return;
            }

            accent.style.background = options.danger === false ? '#2563eb' : '#dc2626';
            icon.className = 'erp-dialog-icon mb-3' + (options.danger === false ? '' : ' danger');
            icon.innerHTML = window.svgIcon ? window.svgIcon(options.danger === false ? 'circle-info' : 'triangle-exclamation', '', 24) : '?';
            title.textContent = options.title || 'ખાતરી કરો (Confirm)';
            text.textContent = String(message || '');
            cancel.style.display = '';
            cancel.textContent = options.cancelText || 'રદ';
            confirm.textContent = options.confirmText || 'હા (Confirm)';
            confirm.className = 'btn rounded-pill px-4 ' + (options.danger === false ? 'btn-primary' : 'btn-danger');

            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            let settled = false;
            const cleanup = () => {
                confirm.onclick = null;
                cancel.onclick = null;
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
            };
            const onHidden = () => {
                cleanup();
                if (!settled) {
                    settled = true;
                    resolve(false);
                }
            };
            modalEl.addEventListener('hidden.bs.modal', onHidden, { once: true });
            cancel.onclick = () => {
                if (!settled) {
                    settled = true;
                    cleanup();
                    modal.hide();
                    resolve(false);
                }
            };
            confirm.onclick = () => {
                if (!settled) {
                    settled = true;
                    cleanup();
                    modal.hide();
                    resolve(true);
                }
            };
            modal.show();
        });
    };

    window.erpConfirmForm = function(event, message, options) {
        const form = event ? (event.currentTarget || event.target) : null;
        if (form && form.dataset && form.dataset.erpConfirmed === '1') {
            delete form.dataset.erpConfirmed;
            return true;
        }
        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }
        if (!form) return false;
        window.erpConfirm(message, options).then(accepted => {
            if (accepted) {
                form.dataset.erpConfirmed = '1';
                HTMLFormElement.prototype.submit.call(form);
            }
        });
        return false;
    };

    window.erpConfirmAction = function(message, onConfirm, options) {
        window.erpConfirm(message, options).then(accepted => {
            if (accepted && typeof onConfirm === 'function') onConfirm();
        });
    };

    window.erpConfirmSubmitButton = function(event, message, options) {
        const button = event ? (event.currentTarget || event.target) : null;
        if (button && button.dataset && button.dataset.erpConfirmed === '1') {
            delete button.dataset.erpConfirmed;
            return true;
        }
        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }
        if (!button) return false;
        const form = button.closest('form');
        if (!form) return false;

        window.erpConfirm(message, options).then(accepted => {
            if (!accepted) return;
            button.dataset.erpConfirmed = '1';

            if (button.name) {
                let submitterValue = form.querySelector('input[type="hidden"][data-erp-submitter="1"]');
                if (!submitterValue) {
                    submitterValue = document.createElement('input');
                    submitterValue.type = 'hidden';
                    submitterValue.setAttribute('data-erp-submitter', '1');
                    form.appendChild(submitterValue);
                }
                submitterValue.name = button.name;
                submitterValue.value = button.value;
            }

            if (typeof form.requestSubmit === 'function') {
                try {
                    form.requestSubmit(button);
                    return;
                } catch (e) {
                    // Fallback to submit
                }
            }
            HTMLFormElement.prototype.submit.call(form);
        });
        return false;
    };

    const nativeAlert = window.alert;
    window.alert = function(message) {
        window.erpAlert(message, 'info');
    };
})();
</script>

</body>
</html>
