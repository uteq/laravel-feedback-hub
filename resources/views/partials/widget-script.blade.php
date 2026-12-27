{{--
    Shared behaviour of the feedback widget: chat, summary, form, submit, CSRF retry and redaction.

    It defines window.FeedbackHubWidget(config), a factory that returns the Alpine component object.
    A widget registers it under its own markup and overrides only the UI hooks:

        document.addEventListener('alpine:init', () => {
            Alpine.data('feedbackHubWidget', (config) => ({
                ...window.FeedbackHubWidget(config),
                openModal() { ... },
                closeModal() { ... },
                notify(heading, text, variant) { ... },
            }));
        });

    config: { endpoint, chatEndpoint, csrfEndpoint, chatEnabled }.
    The defaults below toggle a `showModal` boolean and toast through window.Flux.toast,
    falling back to a cancelable `feedback-hub:toast` window event, followed by
    `mortel-toast` unless the host calls preventDefault().
    A window of its own calls reset() when it closes. A report still on its way then never touches the next one.
--}}
@once
    <script>
        window.FeedbackHubWidget = (config) => ({
            endpoint: config.endpoint,
            chatEndpoint: config.chatEndpoint,
            csrfEndpoint: config.csrfEndpoint,
            chatEnabled: Boolean(config.chatEnabled),
            mode: config.chatEnabled ? 'chat' : 'form',
            chatMessages: [],
            chatInput: '',
            chatBusy: false,
            intent: { goal: '', expected: '', actual: '' },
            showModal: false,
            submitting: false,
            // Every request gives up after this long, also while its answer is being read.
            requestTimeoutMs: 120000,
            // Tells one report from the next: reset() starts a new one.
            draftId: 0,
            error: '',
            type: 'bug',
            title: '',
            description: '',
            screenshot: null,
            elementSelector: null,
            elementRect: null,
            sessionData: null,
            consoleErrors: [],
            networkRequests: [],
            formState: null,

            openModal() {
                this.showModal = true;
            },

            closeModal() {
                this.showModal = false;
            },

            notify(heading, text, variant) {
                if (window.Flux?.toast) {
                    window.Flux.toast({ heading, text, variant });
                    return;
                }

                const detail = { heading, text: text || heading, variant };

                // A host that shows its own toast cancels this event (Alpine: .prevent).
                if (window.dispatchEvent(new CustomEvent('feedback-hub:toast', { detail, cancelable: true }))) {
                    window.dispatchEvent(new CustomEvent('mortel-toast', { detail }));
                }
            },

            start() {
                if (this.submitting) { this.openModal(); return; }
                this.reset();

                if (window.FeedbackHubInspector) {
                    window.FeedbackHubInspector.activate();
                    return;
                }

                this.openModal();
            },

            // Escape and a click outside close the window only when that loses nothing.
            dismiss() {
                if (this.submitting || this.hasInput()) return;
                this.close();
            },
            // The automatic screenshot does not count: nobody typed that.
            hasInput() {
                return Boolean(this.title.trim() || this.description.trim() || this.chatInput.trim()
                    || this.chatMessages.some((message) => message.role === 'user'));
            },

            close() {
                this.closeModal();
                this.reset();
            },

            handleCapture(detail) {
                this.screenshot = detail.screenshot;
                this.elementSelector = detail.elementSelector;
                this.elementRect = detail.elementRect;
                this.sessionData = detail.sessionData;
                this.consoleErrors = detail.consoleErrors || [];
                this.networkRequests = detail.networkRequests || [];
                this.formState = detail.formState || null;
                this.openModal();
            },

            handleScreenshot(detail) {
                if (detail.screenshot) {
                    this.screenshot = detail.screenshot;
                }
            },

            reset() {
                this.draftId++;
                this.submitting = false;
                this.error = '';
                this.type = 'bug';
                this.title = '';
                this.description = '';
                this.screenshot = null;
                this.elementSelector = null;
                this.elementRect = null;
                this.sessionData = null;
                this.consoleErrors = [];
                this.networkRequests = [];
                this.formState = null;
                this.mode = this.chatEnabled ? 'chat' : 'form';
                this.chatMessages = this.chatEnabled ? [{ role: 'assistant', content: 'Waar liep je tegenaan?' }] : [];
                this.chatInput = '';
                this.chatBusy = false;
                this.intent = { goal: '', expected: '', actual: '' };
            },

            chatUnavailableMessage: 'De chat is even niet beschikbaar. Vul het formulier in, dan komt je feedback alsnog aan.',

            async sendTurn() {
                const content = this.chatInput.trim();
                if (!content || this.chatBusy) return;

                this.chatMessages.push({ role: 'user', content });
                // reset() swaps the array; a reply that arrives after a reset is dropped.
                const messages = this.chatMessages;
                this.chatInput = '';
                this.chatBusy = true;
                this.error = '';

                try {
                    const response = await this.postJson(this.chatEndpoint, this.redactPayload({
                        messages: this.chatMessages,
                        url: this.currentUrl(),
                        element_selector: this.elementSelector,
                        screenshot: this.screenshot,
                        console_errors: this.consoleErrors,
                        network_requests: this.networkRequests,
                    }));

                    const data = await this.readJson(response);

                    if (this.chatMessages !== messages) return;

                    if (this.sessionEnded(response)) {
                        // Put the answer back in the input; the user logs in and sends it again.
                        this.chatMessages.pop();
                        this.chatInput = content;
                        this.error = this.sessionMessage;
                        return;
                    }

                    if (!response.ok || data.fallback) {
                        this.error = this.chatUnavailableMessage;
                        this.mode = 'form';
                        return;
                    }

                    this.chatMessages.push({ role: 'assistant', content: data.reply });

                    if (data.ready && data.summary) {
                        this.type = data.summary.type || 'bug';
                        this.title = String(data.summary.title || '').slice(0, 255);
                        this.description = String(data.summary.description || '').slice(0, 5000);
                        this.intent = {
                            goal: String(data.summary.goal || '').slice(0, 2000),
                            expected: String(data.summary.expected || '').slice(0, 2000),
                            actual: String(data.summary.actual || '').slice(0, 2000),
                        };
                        this.mode = 'summary';
                    }
                } catch (error) {
                    if (this.chatMessages !== messages) return;

                    this.error = this.chatUnavailableMessage;
                    this.mode = 'form';
                } finally {
                    if (this.chatMessages === messages) this.chatBusy = false;
                }
            },

            async submit() {
                if (!this.title || this.submitting) return;

                const draft = this.draftId;
                const isCurrent = () => this.draftId === draft;
                this.error = '';
                this.submitting = true;

                try {
                    // Everything that is sent is taken before the first await, so it all belongs to this report.
                    const payload = this.redactPayload({
                        type: this.type,
                        title: this.title,
                        description: this.description,
                        url: this.currentUrl(),
                        element_selector: this.elementSelector,
                        element_rect: this.elementRect,
                        screenshot: this.screenshot,
                        session_data: this.sessionData || this.collectSessionData(),
                        console_errors: this.consoleErrors,
                        network_requests: this.networkRequests,
                        form_state: this.formState,
                        intent: this.intent,
                        transcript: this.chatMessages,
                    });

                    const response = await this.postJson(this.endpoint, payload);
                    if (this.sessionEnded(response)) throw this.failure(this.sessionMessage);

                    const data = await this.readJson(response);
                    if (!response.ok) throw this.failure(this.refusal(response, data));

                    if (isCurrent()) this.close();
                    this.notify('Feedback verzonden', data.reference ? `Referentie: ${data.reference}` : '', 'success');
                } catch (error) {
                    if (!isCurrent()) {
                        this.notify('Er ging iets mis', 'Je vorige feedback is niet verstuurd.', 'danger');
                        return;
                    }
                    this.error = `Niet verstuurd, je tekst staat er nog. ${error.reason || 'Probeer het opnieuw.'}`;
                    // The window shows this itself, right above its buttons.
                    if (!this.showModal) this.notify('Er ging iets mis', this.error, 'danger');
                } finally {
                    if (isCurrent()) this.submitting = false;
                }
            },

            sessionMessage: 'Je bent uitgelogd. Laat dit venster open, log in een ander tabblad in en probeer het daarna hier opnieuw.',
            noConnectionMessage: 'Er is geen verbinding.',

            // An error whose reason may be shown to a person; any other error only gets a general text.
            failure(reason) {
                return Object.assign(new Error(reason), { reason });
            },

            // Why the server refused, without Laravel's untranslated validation text or a bare "Server Error".
            refusal(response, data) {
                const reason = response.status === 422 && (Object.values(data.errors || {}).flat()[0] || data.message);

                return typeof reason === 'string' && reason && !/^(the |validation)/i.test(reason)
                    ? reason
                    : 'Er ging iets mis op de server. Probeer het straks opnieuw.';
            },

            csrfToken() {
                return document.querySelector('meta[name="csrf-token"]')?.content
                    || document.querySelector('input[name="_token"]')?.value
                    || window.Livewire?.csrfToken?.();
            },

            // 401 and a redirect to the login page mean the session is gone. A 419 that survives the retry in postJson
            // ends up here too. In every case the text stays in the modal.
            sessionEnded(response) {
                return response.status === 401 || response.status === 419 || response.type === 'opaqueredirect';
            },

            // A 419 means Laravel rejected the CSRF token before anything ran, so one retry with a fresh token is safe.
            // Never retried after a 401 or a redirect to login: the session is gone and the user has to sign in.
            async postJson(url, payload) {
                const send = (token) => this.request(url, {
                    method: 'POST',
                    redirect: 'manual',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'Accept': 'application/json' },
                    body: JSON.stringify(payload),
                });

                const response = await send(this.csrfToken());
                if (response.status !== 419) return response;

                const token = await this.refreshCsrfToken();

                return token ? await send(token) : response;
            },

            // Resolves to a fresh token only while the user is still signed in; null otherwise.
            async refreshCsrfToken() {
                const response = await this.request(this.csrfEndpoint, {
                    redirect: 'manual',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' },
                });
                const token = response.ok ? (await this.readJson(response)).token : null;
                if (!token) return null;

                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) meta.content = token;

                return token;
            },

            async request(url, options, limit = this.requestTimeoutMs) {
                try {
                    return await fetch(url, { ...options, signal: this.timeLimit(limit) });
                } catch (error) {
                    throw this.failure(this.noConnectionMessage);
                }
            },

            timeLimit(ms) {
                if (window.AbortSignal?.timeout) return AbortSignal.timeout(ms);
                if (!window.AbortController) return undefined;

                const controller = new AbortController();
                setTimeout(() => controller.abort(), ms);

                return controller.signal;
            },

            // An answer without JSON is an empty one; an answer that breaks off is no answer.
            async readJson(response) {
                try {
                    return (await response.json()) || {};
                } catch (error) {
                    if (!response.body || error.name === 'SyntaxError') return {};
                    throw this.failure(this.noConnectionMessage);
                }
            },

            currentUrl() {
                return this.redactText(window.location.href);
            },

            redactText(value) {
                if (!value) return value;

                if (window.FeedbackHubInspector?.redactText) {
                    return window.FeedbackHubInspector.redactText(value);
                }

                return String(value)
                    .replace(/([?&])([^=&#]*(?:password|passwd|token|secret|authorization|cookie|csrf|api_key|apikey|key)[^=&#]*)=([^&#\s]*)/gi, '$1$2=[filtered]')
                    .replace(/\b(Bearer\s+)[A-Za-z0-9._~+/=-]+/gi, '$1[filtered]')
                    .replace(/\b(password|passwd|token|secret|authorization|cookie|csrf|api_key|apikey)\s*[:=]\s*([^\s,;&#]+)/gi, '$1=[filtered]');
            },

            redactPayload(value, key = null) {
                if (key && this.isSensitiveKey(key)) return '[filtered]';
                if (Array.isArray(value)) return value.map((item) => this.redactPayload(item));
                if (value && typeof value === 'object') {
                    return Object.fromEntries(
                        Object.entries(value).map(([entryKey, entryValue]) => [entryKey, this.redactPayload(entryValue, entryKey)])
                    );
                }
                if (typeof value === 'string') return this.redactText(value);

                return value;
            },

            isSensitiveKey(key) {
                return ['password', 'passwd', 'hidden', 'token', 'secret', 'authorization', 'cookie', 'csrf', '_token', 'api_key', 'apikey'].some((part) => String(key).toLowerCase().includes(part));
            },

            collectSessionData() {
                return {
                    url: this.currentUrl(),
                    userAgent: navigator.userAgent,
                    viewport: { width: window.innerWidth, height: window.innerHeight },
                    screen: { width: window.screen.width, height: window.screen.height },
                    locale: navigator.language,
                    timestamp: new Date().toISOString(),
                };
            },
        });
    </script>
@endonce
