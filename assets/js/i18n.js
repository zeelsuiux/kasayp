(function() {
    'use strict';

    const language = ['en', 'hi', 'gu'].includes(document.documentElement.lang)
        ? document.documentElement.lang
        : 'gu';
    const endpointBase = document.querySelector('meta[name="base-url"]')?.content || '';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const endpoint = endpointBase + '/ajax/translate_ui.php';
    const selectors = [
        'table thead th',
        'table caption',
        'h1, h2, h3, h4, h5, h6',
        'legend',
        'label',
        '.card-subtitle',
        'input[placeholder]',
        'textarea[placeholder]',
        '.btn',
        'button',
        '.nav-link',
        '.nav-segment-item',
        '.dropdown-item',
        '.card-header',
        '.card-title',
        '.modal-title',
        '.kpi-label',
        '.breadcrumb-item',
        '.form-text',
        '.help-text',
        '.empty-state',
        '.form-subhead',
        '.app-footer'
    ].join(', ');
    const skipSelector = [
        'script',
        'style',
        'svg',
        'code',
        'pre',
        'input',
        'textarea',
        'select',
        '.font-mono',
        '.kpi-value',
        '.text-nowrap',
        '.date-no-wrap',
        '.user-profile-btn',
        '.user-avatar-circle',
        'table tbody',
        '[data-ui-copy-skip]',
        '[data-i18n-skip]',
        '[contenteditable="true"]'
    ].join(', ');
    const pending = new Set();
    const translated = new Map();
    const translatedAttributes = new WeakMap();
    let processing = false;
    let failureShown = false;

    function eligible(node) {
        const parent = node.parentElement;
        if (!parent || parent.closest(skipSelector)) return false;
        const value = node.nodeValue.trim();
        return value.length > 1
            && !/[0-9\u0966-\u096F\u0AE6-\u0AEF]/.test(value)
            && /[A-Za-z\u0900-\u097F\u0A80-\u0AFF]/.test(value);
    }

    function collect(root) {
        const elements = [];
        if (root.nodeType === Node.ELEMENT_NODE && root.matches(selectors)) {
            elements.push(root);
        }
        if (root.querySelectorAll) {
            elements.push.apply(elements, root.querySelectorAll(selectors));
        }

        elements.forEach(function(element) {
            if (element.matches('input[placeholder], textarea[placeholder]')) {
                queueAttribute(element, 'placeholder');
            }
            if (!element.closest(skipSelector)) {
                queueAttribute(element, 'title');
                queueAttribute(element, 'aria-label');
            }
            const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT);
            let node;
            while ((node = walker.nextNode())) {
                if (eligible(node) && !translated.has(node)) {
                    pending.add(node);
                    translated.set(node, null);
                }
            }
        });

        schedule();
    }

    function queueAttribute(element, attribute) {
        const scope = attribute === 'placeholder' ? element.parentElement : element;
        if (!scope || scope.closest(skipSelector)) return;
        const value = element.getAttribute(attribute);
        if (
            !value
            || value.trim().length < 2
            || value.length > 400
            || /[0-9\u0966-\u096F\u0AE6-\u0AEF]/.test(value)
        ) return;

        let attributes = translatedAttributes.get(element);
        if (!attributes) {
            attributes = new Set();
            translatedAttributes.set(element, attributes);
        }
        if (attributes.has(attribute)) return;

        const item = { node: element, attribute: attribute };
        attributes.add(attribute);
        translated.set(item, null);
        pending.add(item);
    }

    function showFailure(message) {
        if (failureShown) return;
        failureShown = true;
        pending.clear();
    }

    async function requestTranslations(nodes) {
        const originals = nodes.map(function(item) {
            return item.nodeType === Node.TEXT_NODE
                ? item.nodeValue.trim()
                : item.node.getAttribute(item.attribute).trim();
        });
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
                target_language: language,
                texts: originals
            })
        });
        const payload = await response.json();

        if (!response.ok || !payload.success) {
            throw new Error(payload.error || 'Translation request failed.');
        }
        if (!Array.isArray(payload.translations) || payload.translations.length !== nodes.length) {
            throw new Error('The translation service returned an invalid response.');
        }

        nodes.forEach(function(item, index) {
            const node = item.nodeType === Node.TEXT_NODE ? item : item.node;
            if (!node.isConnected || typeof payload.translations[index] !== 'string') return;
            const isTextNode = item.nodeType === Node.TEXT_NODE;
            const current = isTextNode ? node.nodeValue : node.getAttribute(item.attribute);
            if (typeof current !== 'string') return;
            const leading = (current.match(/^\s*/) || [''])[0];
            const trailing = (current.match(/\s*$/) || [''])[0];
            const value = payload.translations[index].trim();
            if (!value) return;

            if (isTextNode) {
                node.nodeValue = leading + value + trailing;
            } else {
                node.setAttribute(item.attribute, leading + value + trailing);
            }
            translated.set(item, value);
        });
    }

    async function drainQueue() {
        if (processing || failureShown || pending.size === 0) return;
        processing = true;

        try {
            while (pending.size > 0) {
                const batch = Array.from(pending).slice(0, 32);
                batch.forEach(function(node) { pending.delete(node); });
                await requestTranslations(batch);
            }
        } catch (error) {
            showFailure(error instanceof Error ? error.message : String(error));
            pending.clear();
        } finally {
            processing = false;
        }
    }

    let timer = null;
    function schedule() {
        if (timer !== null || failureShown) return;
        timer = window.setTimeout(function() {
            timer = null;
            drainQueue();
        }, 80);
    }

    function initialize() {
        document.documentElement.lang = language;
        collect(document);

        const observer = new MutationObserver(function(mutations) {
            mutations.forEach(function(mutation) {
                mutation.addedNodes.forEach(function(node) {
                    if (node.nodeType === Node.ELEMENT_NODE) {
                        collect(node);
                    } else if (node.nodeType === Node.TEXT_NODE && eligible(node)) {
                        pending.add(node);
                        schedule();
                    }
                });
            });
        });
        observer.observe(document.body, { childList: true, subtree: true });
    }

    window.KasyapI18n = {
        language: language
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize, { once: true });
    } else {
        initialize();
    }
})();
