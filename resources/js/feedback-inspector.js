window.FeedbackHubInspector = {
    active: false,
    // From the click that picks something until its picture is there: a second click must not reach the page.
    capturing: false,
    screenshotTimeout: 10000,
    // Left out of the screenshot, so never something to point at either: what you point at is what the screenshot shows.
    captureExclude: ['[data-feedback-hub-widget]', '[data-feedback-hub-exclude]', '#feedback-hub-instruction-banner', '#feedback-hub-interaction-blocker', '#feedback-hub-highlight-overlay'],
    selectedElement: null,
    highlightOverlay: null,
    interactionBlocker: null,
    instructionBanner: null,
    // A page can act before the click: Livewire's wire:navigate opens a link on mousedown and mouseup.
    pressEvents: ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'dblclick'],
    boundHandleEscape: null,
    boundHandleDocumentClick: null,
    boundHandlePointerMove: null,
    boundHandlePress: null,
    originalFetch: null,
    originalConsoleError: null,
    originalBodyCursor: null,

    init() {
        if (this.highlightOverlay) return;

        this.boundHandleEscape = this.handleEscape.bind(this);
        this.boundHandleDocumentClick = this.handleDocumentClick.bind(this);
        this.boundHandlePointerMove = this.handlePointerMove.bind(this);
        this.boundHandlePress = this.handlePress.bind(this);
        this.createOverlay();
        this.createInteractionBlocker();
        this.createInstructionBanner();
        this.setupConsoleCapture();
        this.setupNetworkCapture();
    },

    cleanup() {
        if (this.active) this.deactivate();
        this.releasePage();

        document.getElementById('feedback-hub-highlight-overlay')?.remove();
        document.getElementById('feedback-hub-interaction-blocker')?.remove();
        document.getElementById('feedback-hub-instruction-banner')?.remove();
        document.getElementById('feedback-hub-inspector-styles')?.remove();

        this.active = false;
        this.selectedElement = null;
        this.highlightOverlay = null;
        this.interactionBlocker = null;
        this.instructionBanner = null;
    },

    reinit() {
        this.cleanup();
        this.init();
    },

    activate() {
        this.active = true;
        this.originalBodyCursor = document.body.style.cursor || '';
        document.body.style.cursor = 'crosshair';
        this.showInstructionBanner();
        this.showInteractionBlocker();
        document.addEventListener('keydown', this.boundHandleEscape);
        document.addEventListener('mousemove', this.boundHandlePointerMove, true);
        this.holdPage(true);
    },

    deactivate() {
        this.active = false;
        this.hideInstructionBanner();
        this.hideInteractionBlocker();
        this.hideOverlay();
        document.body.style.cursor = this.originalBodyCursor || '';
        document.removeEventListener('keydown', this.boundHandleEscape);
        document.removeEventListener('mousemove', this.boundHandlePointerMove, true);
        this.holdPage(false);
    },

    // Keeps every press and click away from the page.
    holdPage(on) {
        if (on) {
            document.addEventListener('click', this.boundHandleDocumentClick, true);
            this.pressEvents.forEach((name) => window.addEventListener(name, this.boundHandlePress, true));
        } else {
            document.removeEventListener('click', this.boundHandleDocumentClick, true);
            this.pressEvents.forEach((name) => window.removeEventListener(name, this.boundHandlePress, true));
        }
    },

    releasePage() {
        this.capturing = false;
        if (!this.active) this.holdPage(false);
    },

    createInstructionBanner() {
        this.instructionBanner = document.createElement('div');
        this.instructionBanner.id = 'feedback-hub-instruction-banner';
        this.instructionBanner.innerHTML = '<strong>Selecteer een element</strong><span>Klik op het onderdeel waarover je feedback wilt geven. ESC annuleert.</span>';
        this.instructionBanner.style.cssText = [
            'position:fixed',
            'top:0',
            'left:0',
            'right:0',
            'z-index:999999',
            'display:none',
            'gap:10px',
            'align-items:center',
            'padding:14px 22px',
            'background:#135d66',
            'color:white',
            'font-family:system-ui,-apple-system,sans-serif',
            'box-shadow:0 8px 24px rgba(15,23,42,.18)'
        ].join(';');
        document.body.appendChild(this.instructionBanner);

        const style = document.createElement('style');
        style.id = 'feedback-hub-inspector-styles';
        style.textContent = '#feedback-hub-instruction-banner span{font-size:13px;opacity:.92}';
        document.head.appendChild(style);
    },

    showInstructionBanner() {
        if (this.instructionBanner) this.instructionBanner.style.display = 'flex';
    },

    hideInstructionBanner() {
        if (this.instructionBanner) this.instructionBanner.style.display = 'none';
    },

    createInteractionBlocker() {
        this.interactionBlocker = document.createElement('div');
        this.interactionBlocker.id = 'feedback-hub-interaction-blocker';
        this.interactionBlocker.style.cssText = 'position:fixed;inset:0;z-index:99998;display:none;pointer-events:none';

        document.body.appendChild(this.interactionBlocker);
    },

    showInteractionBlocker() {
        if (this.interactionBlocker) this.interactionBlocker.style.display = 'block';
    },

    hideInteractionBlocker() {
        if (this.interactionBlocker) this.interactionBlocker.style.display = 'none';
    },

    getElementAtPoint(x, y) {
        const blockerDisplay = this.interactionBlocker?.style.display;
        const overlayDisplay = this.highlightOverlay?.style.display;

        if (this.interactionBlocker) this.interactionBlocker.style.display = 'none';
        if (this.highlightOverlay) this.highlightOverlay.style.display = 'none';

        const stack = document.elementsFromPoint(x, y);

        if (this.interactionBlocker) this.interactionBlocker.style.display = blockerDisplay;
        if (this.highlightOverlay) this.highlightOverlay.style.display = overlayDisplay;

        if (stack[0] && (stack[0] === this.instructionBanner || this.instructionBanner?.contains(stack[0]))) return null;

        // The feedback button, its status pill and host chrome are not in the screenshot: pointing at them would leave
        // only an empty marker. Take what lies beneath them instead.
        const excluded = this.captureExclude.join(',');

        return stack.find((element) => !element.closest(excluded)) ?? null;
    },

    handlePress(event) {
        if (!this.active && !this.capturing) return;

        event.preventDefault();
        event.stopImmediatePropagation();
    },

    handleDocumentClick(event) {
        this.handlePress(event);
        if (!this.active) return;

        const element = this.getElementAtPoint(event.clientX, event.clientY);
        if (!element || element === document.body || element === document.documentElement) return;

        this.selectedElement = element;
        this.deactivate();
        this.capturing = true;
        this.holdPage(true);
        this.captureAndOpen().finally(() => {
            this.releasePage();
            this.coverPage();
        });
    },

    // The window shows a frame after it was asked for; until then a click falls on this cover.
    coverPage() {
        const cover = this.interactionBlocker;
        if (!cover) return;

        cover.style.pointerEvents = 'auto';
        cover.style.display = 'block';
        requestAnimationFrame(() => requestAnimationFrame(() => {
            cover.style.pointerEvents = 'none';
            if (!this.active) cover.style.display = 'none';
        }));
    },

    handlePointerMove(event) {
        if (!this.active) return;

        this.highlightElement(this.getElementAtPoint(event.clientX, event.clientY));
    },

    handleEscape(event) {
        if (event.key === 'Escape' && this.active) this.deactivate();
    },

    createOverlay() {
        this.highlightOverlay = document.createElement('div');
        this.highlightOverlay.id = 'feedback-hub-highlight-overlay';
        this.highlightOverlay.style.cssText = 'position:fixed;pointer-events:none;border:2px solid #135d66;background:rgba(19,93,102,.12);z-index:99999;display:none;transition:all .08s ease';
        document.body.appendChild(this.highlightOverlay);
    },

    highlightElement(element) {
        if (!element || element === document.body || element === document.documentElement) {
            this.hideOverlay();
            return;
        }

        const rect = element.getBoundingClientRect();
        this.highlightOverlay.style.display = 'block';
        this.highlightOverlay.style.top = `${rect.top}px`;
        this.highlightOverlay.style.left = `${rect.left}px`;
        this.highlightOverlay.style.width = `${rect.width}px`;
        this.highlightOverlay.style.height = `${rect.height}px`;
    },

    hideOverlay() {
        if (this.highlightOverlay) this.highlightOverlay.style.display = 'none';
    },

    getSelector(element) {
        if (element.id) return `#${element.id}`;

        const path = [];
        while (element && element.nodeType === Node.ELEMENT_NODE) {
            let selector = element.nodeName.toLowerCase();
            if (element.className && typeof element.className === 'string') {
                const classes = element.className.split(/\s+/).filter((name) => name && !name.includes(':')).slice(0, 2);
                if (classes.length) selector += `.${classes.join('.')}`;
            }
            path.unshift(selector);
            element = element.parentNode;
        }

        return path.slice(-4).join(' > ');
    },

    redactText(value) {
        if (!value) return value;

        return String(value)
            .replace(/([?&])([^=&#]*(?:password|passwd|token|secret|authorization|cookie|csrf|api_key|apikey|key)[^=&#]*)=([^&#\s]*)/gi, '$1$2=[filtered]')
            .replace(/\b(Bearer\s+)[A-Za-z0-9._~+/=-]+/gi, '$1[filtered]')
            .replace(/\b(password|passwd|token|secret|authorization|cookie|csrf|api_key|apikey)\s*[:=]\s*([^\s,;&#]+)/gi, '$1=[filtered]');
    },

    async captureScreenshot() {
        let timeout;

        try {
            this.highlightElement(this.selectedElement);

            const redaction = {
                name: 'feedback-hub-redaction',
                afterClone({ clone }) {
                    const sensitive = /password|passwd|token|secret|csrf|authorization|cookie|api_key|apikey/i;
                    clone.querySelectorAll('input, textarea').forEach((field) => {
                        if (field.type !== 'password' && !sensitive.test(field.name) && !sensitive.test(field.id)) return;

                        field.value = '';
                        field.setAttribute('value', '');
                        if (field.tagName === 'TEXTAREA') field.textContent = '';
                    });
                },
            };

            const capture = async () => {
                const { snapdom } = await import('./snapdom.mjs');
                const image = await snapdom.toPng(document.documentElement, {
                    clip: 'viewport',
                    scale: 1,
                    dpr: 1, // Keep CSS-pixel dimensions on retina screens too.
                    exclude: this.captureExclude.filter((selector) => selector !== '#feedback-hub-highlight-overlay'),
                    plugins: [redaction],
                });

                return image.src;
            };

            return await Promise.race([
                capture(),
                new Promise((_, reject) => {
                    timeout = setTimeout(() => reject(new Error('Screenshot capture timed out.')), this.screenshotTimeout);
                }),
            ]);
        } catch (error) {
            console.warn('Feedback screenshot capture failed:', error.message);
            return this.createPlaceholderScreenshot();
        } finally {
            clearTimeout(timeout);
            this.hideOverlay();
        }
    },

    createPlaceholderScreenshot() {
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d');
        canvas.width = Math.min(window.innerWidth, 1200);
        canvas.height = Math.min(window.innerHeight, 800);

        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, canvas.width, canvas.height);

        context.strokeStyle = '#e2e8f0';
        context.lineWidth = 2;
        context.strokeRect(1, 1, canvas.width - 2, canvas.height - 2);

        context.fillStyle = '#cbd5e1';
        context.beginPath();
        context.arc(canvas.width / 2, canvas.height / 2 - 42, 40, 0, 2 * Math.PI);
        context.fill();

        context.fillStyle = '#475569';
        context.font = '18px system-ui, -apple-system, sans-serif';
        context.textAlign = 'center';
        context.fillText('Screenshot niet beschikbaar', canvas.width / 2, canvas.height / 2 + 28);

        context.font = '14px system-ui, -apple-system, sans-serif';
        context.fillStyle = '#64748b';
        context.fillText('Pagina-context is wel vastgelegd', canvas.width / 2, canvas.height / 2 + 54);

        return canvas.toDataURL('image/png');
    },

    setupConsoleCapture() {
        if (this.originalConsoleError) return;

        window.__feedbackHubConsoleErrors = [];
        this.originalConsoleError = console.error;

        console.error = (...args) => {
            window.__feedbackHubConsoleErrors.push({
                type: 'error',
                message: this.redactText(args.map((value) => String(value)).join(' ')).slice(0, 500),
                timestamp: new Date().toISOString(),
            });
            window.__feedbackHubConsoleErrors = window.__feedbackHubConsoleErrors.slice(-30);
            this.originalConsoleError.apply(console, args);
        };
    },

    setupNetworkCapture() {
        if (this.originalFetch) return;

        window.__feedbackHubNetworkRequests = [];
        this.originalFetch = window.fetch;

        window.fetch = async (...args) => {
            const start = Date.now();
            const url = this.redactText(typeof args[0] === 'string' ? args[0] : args[0]?.url);
            const method = args[1]?.method || 'GET';

            try {
                const response = await this.originalFetch.apply(window, args);
                if (!response.ok) {
                    window.__feedbackHubNetworkRequests.push({
                        url,
                        method,
                        status: response.status,
                        duration: Date.now() - start,
                        timestamp: new Date().toISOString(),
                    });
                    window.__feedbackHubNetworkRequests = window.__feedbackHubNetworkRequests.slice(-30);
                }

                return response;
            } catch (error) {
                window.__feedbackHubNetworkRequests.push({
                    url,
                    method,
                    error: error.message,
                    duration: Date.now() - start,
                    timestamp: new Date().toISOString(),
                });
                window.__feedbackHubNetworkRequests = window.__feedbackHubNetworkRequests.slice(-30);
                throw error;
            }
        };
    },

    collectContext() {
        return {
            url: this.redactText(window.location.href),
            userAgent: navigator.userAgent,
            viewport: { width: window.innerWidth, height: window.innerHeight },
            screen: { width: screen.width, height: screen.height },
            locale: navigator.language,
            timestamp: new Date().toISOString(),
        };
    },

    collectFormState() {
        const fields = {};

        document.querySelectorAll('input, select, textarea').forEach((element, index) => {
            const type = (element.type || element.tagName.toLowerCase()).toLowerCase();
            const name = element.name || element.id || `field_${index}`;
            const normalized = name.toLowerCase();

            if (['password', 'hidden'].includes(type)) return;
            if (['token', 'secret', 'csrf', 'password', 'authorization', 'cookie'].some((part) => normalized.includes(part))) return;

            fields[name] = {
                type,
                filled: type === 'checkbox' || type === 'radio' ? Boolean(element.checked) : Boolean(element.value),
            };
        });

        return fields;
    },

    async captureAndOpen() {
        const rect = this.selectedElement?.getBoundingClientRect();
        // Taken before the picture: that takes a while, and another page may follow meanwhile.
        const detail = {
            elementSelector: this.selectedElement ? this.getSelector(this.selectedElement) : null,
            elementRect: rect ? { x: rect.x, y: rect.y, width: rect.width, height: rect.height } : null,
            sessionData: this.collectContext(),
            title: document.title,
            consoleErrors: [...(window.__feedbackHubConsoleErrors || [])],
            networkRequests: [...(window.__feedbackHubNetworkRequests || [])],
            formState: this.collectFormState(),
        };
        const screenshot = await this.captureScreenshot();

        window.dispatchEvent(new CustomEvent('feedback-hub-captured', { detail: { screenshot, ...detail } }));

        if (screenshot) {
            window.dispatchEvent(new CustomEvent('feedback-hub-screenshot-captured', {
                detail: { screenshot },
            }));
        }
    },
};

function initializeFeedbackHubInspector() {
    window.FeedbackHubInspector.init();
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeFeedbackHubInspector, { once: true });
} else {
    initializeFeedbackHubInspector();
}

document.addEventListener('livewire:navigated', () => {
    window.FeedbackHubInspector.reinit();
});
