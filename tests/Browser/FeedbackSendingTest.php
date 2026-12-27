<?php

/*
 * What a person must be able to count on in the plain feedback window (no follow-up URL):
 * typed text is never lost, and sending never fails silently.
 *
 * The same file runs against every release line. Video tests skip where the widget cannot record.
 * The request limit is the widget property `requestTimeoutMs` (default 120000).
 */

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Uteq\FeedbackHub\Models\FeedbackReport;
use Uteq\FeedbackHub\Tests\Support\BrowserTestLayout;
use Uteq\FeedbackHub\Tests\Support\User;

const SENDING_NOT_SENT = 'Niet verstuurd, je tekst staat er nog.';
const SENDING_PRIMARY = '.fh-footer .fh-primary';
const SENDING_CANCEL = '.fh-footer .fh-secondary';
const SENDING_CROSS = '.fh-header .fh-icon';

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('local');
    config()->set('ai.providers.anthropic.key', null);
    config()->set('feedback-hub.ai.enabled', false);
    // Small pieces, so a short recording travels in several requests.
    config()->set('feedback-hub.video.chunk_kilobytes', 1);
    $user = User::query()->create(['name' => 'Browser Tester', 'email' => 'sending@example.test']);

    Route::get('/_fhs/blank', fn () => '<!DOCTYPE html><html><body>Blank</body></html>');
    Route::get('/_fhs/assets/{file}', fn (string $file) => response(
        file_get_contents(__DIR__.'/../../resources/js/'.basename($file)),
        200, ['Content-Type' => 'text/javascript'],
    ));
    Route::middleware('web')->get('/_fhs/{mode}', function (string $mode) use ($user) {
        test()->actingAs($user);

        return BrowserTestLayout::render(sendingScript($mode).sendingBody($mode));
    });
});

/** A scripted server in front of the real one, plus what the tests read from the page. */
function sendingScript(string $mode): string
{
    return str_replace('__MODE__', $mode, <<<'HTML'
        <script>
            (() => {
                // Livewire runs this again on a page it navigates to; the first run keeps counting.
                if (window.server) return;
                const mode = '__MODE__';
                window.server = { post: 'ok', csrf: 'ok', chunks: 'ok' };
                window.requests = [];
                window.held = [];
                window.toasts = [];
                window.csrfRequests = 0;
                window.hangingPieces = 0;
                window.navigations = 0;
                window.addEventListener('feedback-hub:toast', e => window.toasts.push(e.detail));
                document.addEventListener('livewire:navigate', () => window.navigations++);

                const realFetch = window.fetch.bind(window);
                const json = (body, status) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
                // No answer at all. Like the real fetch it still gives up when the caller aborts.
                const silence = signal => new Promise((resolve, reject) => {
                    if (signal?.aborted) return reject(signal.reason);
                    signal?.addEventListener('abort', () => reject(signal.reason), { once: true });
                });
                window.fetch = (url, options = {}) => {
                    const path = new URL(url, location.href).pathname;
                    if (path === '/feedback-hub/session/csrf') {
                        window.csrfRequests++;
                        return server.csrf === 'silent' ? silence(options.signal) : Promise.resolve(json({ token: 'fresh-csrf-fixture' }, 200));
                    }
                    if (path === '/feedback-hub/video/chunks' && server.chunks === 'silent') {
                        window.hangingPieces++;
                        return silence(options.signal);
                    }
                    if (path !== '/feedback-hub' || options.method !== 'POST') return realFetch(url, options);

                    window.requests.push({ token: options.headers['X-CSRF-TOKEN'] });
                    if (server.post === 'error') return Promise.resolve(json({ message: 'Server Error' }, 500));
                    if (server.post === 'offline') return Promise.reject(new TypeError('Failed to fetch'));
                    if (server.post === 'silent') return silence(options.signal);
                    if (server.post === 'signed-out') return Promise.resolve(json({ message: 'Unauthenticated.' }, 401));
                    if (server.post === 'expired-token') {
                        server.post = 'ok';
                        return Promise.resolve(json({ message: 'CSRF token mismatch.' }, 419));
                    }
                    if (server.post === 'slow') return new Promise(resolve => window.held.push(() => resolve(realFetch(url, options))));

                    return realFetch(url, options);
                };

                window.widget = () => window.Alpine.$data(document.querySelector('[data-feedback-hub-widget]'));

                // The visible "not sent" message: the smallest element that starts with it and, if any, gives a reason.
                window.notSent = () => {
                    const start = 'Niet verstuurd, je tekst staat er nog.';
                    const found = [...document.querySelectorAll('.fh-modal *')]
                        .filter(el => el.checkVisibility() && el.textContent.trim().startsWith(start))
                        .reverse()
                        .sort((a, b) => a.textContent.trim().length - b.textContent.trim().length);

                    return found.find(el => el.textContent.trim().length > start.length) || found[0];
                };

                if (mode !== 'video') {
                    // Without screen capture the button opens the window directly in every release line.
                    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: undefined });
                    return;
                }

                // The same stand-in for the screen as the video tests use: a painted canvas.
                window.paintedFrames = 0;
                window.denyDisplay = false;
                window.emptyRecording = false;
                Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: {
                    getDisplayMedia() {
                        if (window.denyDisplay) return Promise.reject(new DOMException('Permission denied', 'NotAllowedError'));
                        const canvas = document.createElement('canvas');
                        canvas.width = 160; canvas.height = 90;
                        const context = canvas.getContext('2d');
                        clearInterval(window.paint);
                        window.paint = setInterval(() => { context.fillStyle = 'hsl(' + (window.paintedFrames++ * 30) + ',70%,50%)'; context.fillRect(0, 0, 160, 90); }, 40);

                        return Promise.resolve(canvas.captureStream(15));
                    },
                    getUserMedia() { return Promise.reject(new DOMException('Permission denied', 'NotAllowedError')); },
                } });

                // A recording that ends without any data, on demand.
                const Recorder = window.MediaRecorder;
                const unlessEmpty = listener => function (event) { if (!window.emptyRecording) listener.call(this, event); };
                window.MediaRecorder = class extends Recorder {
                    set ondataavailable(listener) { super.ondataavailable = unlessEmpty(listener); }
                    addEventListener(type, listener, options) {
                        super.addEventListener(type, type === 'dataavailable' ? unlessEmpty(listener) : listener, options);
                    }
                };

                // True only when the address still holds a video that really loads.
                window.playable = url => new Promise(resolve => {
                    const video = document.createElement('video');
                    video.muted = true;
                    video.onloadeddata = () => resolve(true);
                    video.onerror = () => resolve(false);
                    setTimeout(() => resolve(false), 1500);
                    video.src = url;
                });
            })();
        </script>
        HTML);
}

function sendingBody(string $mode): string
{
    if ($mode === 'host') {
        return sendingHostWindow();
    }

    $inspector = $mode === 'inspector' ? '<script type="module" src="/_fhs/assets/feedback-inspector.js"></script>' : '';

    return <<<HTML
        <h1 id="capture-target">Een onderdeel om feedback over te geven</h1>
        <a id="navigate-target" href="/_fhs/plain" wire:navigate>Naar een andere pagina</a>
        <x-feedback-hub::floating-button />
        {$inspector}
        HTML;
}

/**
 * A window of its own around the shared script, the way another package builds one: it replaces openModal and
 * closeModal, never sets showModal, and resets whenever its window closes.
 */
function sendingHostWindow(): string
{
    $config = e(json_encode([
        'endpoint' => route('feedback-hub.store'),
        'chatEndpoint' => route('feedback-hub.chat'),
        'csrfEndpoint' => route('feedback-hub.csrf'),
    ]));

    return <<<HTML
        @include('feedback-hub::partials.widget-script')
        <script>
            document.addEventListener('alpine:init', () => {
                Alpine.data('hostFeedback', (config) => ({
                    ...window.FeedbackHubWidget(config),
                    openModal() { window.dispatchEvent(new CustomEvent('host-window-show')); },
                    closeModal() { window.dispatchEvent(new CustomEvent('host-window-close')); },
                }));
            });
        </script>
        <div x-data="hostFeedback({$config})" data-feedback-hub-widget x-on:host-window-closed="reset()">
            <button type="button" id="host-open" x-on:click="start">Open</button>
            <div id="host-window" x-data="{ open: false }" x-show="open" style="display: none"
                x-on:host-window-show.window="open = true"
                x-on:host-window-close.window="if (open) { open = false; \$dispatch('host-window-closed') }">
                <input id="host-title" x-model="title">
                <textarea id="host-description" x-model="description"></textarea>
                <button type="button" id="host-send" x-on:click="submit" :disabled="submitting || !title">Versturen</button>
                <button type="button" id="host-cancel" x-on:click="closeModal()">Annuleren</button>
                <p x-text="error"></p>
            </div>
        </div>
        HTML;
}

/** Waits for the condition and fails with the broken promise as the message. */
function sendingHolds(mixed $page, string $condition, string $promise, int $within = 2000): void
{
    $held = $page->script(<<<JS
        new Promise(resolve => {
            const until = Date.now() + {$within};
            const check = () => {
                let ok = false;
                try { ok = Boolean({$condition}); } catch (_) {}
                if (ok || Date.now() > until) return resolve(ok);
                setTimeout(check, 25);
            };
            check();
        })
        JS);

    expect($held)->toBeTrue($promise);
}

function sendingPage(string $mode = 'plain'): mixed
{
    $page = visit('/_fhs/blank');
    $page->navigate('/_fhs/'.$mode);
    sendingHolds($page, "!!document.querySelector('[data-feedback-hub-widget]')._x_dataStack", 'The widget did not start.', 4000);

    return $page;
}

function sendingOpen(mixed $page): void
{
    $page->click('button[aria-label="Feedback geven"]');
    sendingHolds($page, "widget().showModal && document.querySelector('.fh-modal').checkVisibility()", 'The window did not open.');
}

/** The way a person gets a screenshot: press the button, then point at something on the page. */
function sendingOpenWithScreenshot(mixed $page): void
{
    sendingHolds($page, '!!window.FeedbackHubInspector?.highlightOverlay', 'The inspector did not start.', 4000);
    $page->click('button[aria-label="Feedback geven"]');
    sendingHolds($page, 'window.FeedbackHubInspector.active', 'Pointing did not start.');
    $page->click('#capture-target');
    sendingHolds($page, "widget().showModal && widget().screenshot?.startsWith('data:image/') && document.querySelector('.fh-modal').checkVisibility()", 'The window did not open with a screenshot.', 4000);
}

/** A real click at the place of an element, also when it is switched off and Playwright would wait for it. */
function sendingClickAt(mixed $page, string $selector): void
{
    $point = $page->script("(() => { const r = document.querySelector('{$selector}').getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()");
    $page->page()->locator('.fh-backdrop')->click(['position' => $point]);
}

/** Clicks into a field and presses a key, so a locked field simply stays as it is. */
function sendingTypeAt(mixed $page, string $selector, string $key): void
{
    sendingClickAt($page, $selector);
    $page->withKeyDown($key, fn () => null);
}

function sendingDismiss(mixed $page, string $how): void
{
    if ($how === 'Escape') {
        $page->withKeyDown('Escape', fn () => null);

        return;
    }

    // The dark area around the window.
    $page->page()->locator('.fh-backdrop')->click(['position' => ['x' => 8, 'y' => 8]]);
}

function sendingValueIs(mixed $page, string $selector, string $value, string $promise): void
{
    sendingHolds($page, "document.querySelector('{$selector}').value === ".json_encode($value), $promise);
}

/** Fills in a report and sends it to a server that only answers on sendingAnswer(). */
function sendingSlowly(mixed $page, ?string $description = 'De knop reageert niet.'): void
{
    $page->script("server.post = 'slow'");
    sendingOpen($page);
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    if ($description !== null) {
        $page->fill('#feedback-hub-description', $description);
    }
    $page->click(SENDING_PRIMARY);
    sendingHolds($page, 'window.held.length === 1 && widget().submitting', 'Sending did not start.');
}

function sendingAnswer(mixed $page): void
{
    $page->script('window.held.shift()()');
}

function sendingArrived(mixed $page, int $times = 1): void
{
    sendingHolds($page, '!widget().showModal && !widget().submitting', 'The window did not close after sending.', 4000);
    sendingHolds($page, "window.toasts.filter(t => t.variant === 'success' && t.heading === 'Feedback verzonden').length === {$times}", "Expected {$times} success message(s).");
    sendingHolds($page, "window.toasts.length === {$times}", 'Another message appeared besides the success message.');
    expect(FeedbackReport::query()->count())->toBe($times, 'The number of saved reports is wrong.');
}

function sendingFailureIsShown(mixed $page, int $within = 2000): void
{
    sendingHolds($page, '!!window.notSent()', 'No visible message starting with "'.SENDING_NOT_SENT.'".', $within);
}

function sendingCanRetry(mixed $page): void
{
    sendingHolds($page, "!widget().submitting && !document.querySelector('".SENDING_PRIMARY."').disabled && document.querySelector('".SENDING_PRIMARY."').innerText.trim() === 'Versturen'", 'The button "Versturen" is not usable again.');
    sendingHolds($page, "!document.querySelector('".SENDING_CANCEL."').disabled && !document.querySelector('".SENDING_CROSS."').disabled", '"Annuleren" or the cross stays switched off after a failure.');
}

/** Records about half a second and presses Stop, once the recording bar is there. */
function sendingStopRecording(mixed $page): void
{
    sendingHolds($page, 'widget().recording', 'Recording did not start.');
    $page->script('window.framesAtStart = window.paintedFrames');
    sendingHolds($page, 'window.paintedFrames >= window.framesAtStart + 15', 'The stand-in screen did not paint.');
    $page->click('[data-feedback-hub-recording] button:has-text("Stop")');
    sendingHolds($page, '!widget().recording && widget().showModal', 'The window did not come back after Stop.');
}

function sendingRecordedPage(): mixed
{
    $page = sendingPage('video');
    $page->click('button[aria-label="Feedback geven"]')->click('button:has-text("Video opnemen")');
    sendingStopRecording($page);
    sendingHolds($page, '!!widget().videoUrl', 'There is no first recording.');
    $page->script('window.firstRecording = widget().videoUrl');

    return $page;
}

function sendingKeptFirstRecording(mixed $page): void
{
    sendingHolds($page, 'widget().videoUrl === window.firstRecording', 'The previous recording is gone.');
    expect($page->script('window.playable(window.firstRecording)'))->toBeTrue('The previous recording no longer loads.');
    sendingHolds($page, "(() => { const video = document.querySelector('.fh-modal video'); return video.checkVisibility() && video.getAttribute('src') === window.firstRecording && video.readyState >= 1; })()", 'The window no longer shows the previous recording.');
}

$cannotRecord = fn (): bool => ! str_contains(
    file_get_contents(__DIR__.'/../../resources/views/partials/widget-script.blade.php'),
    'startRecording',
);

// Typed text stays until the person says otherwise.

it('keeps the window and the typed text', function (string $field, string $how): void {
    $page = sendingPage();
    sendingOpen($page);
    $page->fill($field, 'Knop werkt niet');

    sendingDismiss($page, $how);

    sendingHolds($page, 'widget().showModal', "The window closed on {$how} although it held text.");
    sendingValueIs($page, $field, 'Knop werkt niet', 'The typed text is gone.');
})->with([
    'title, click outside' => ['#feedback-hub-title', 'a click outside'],
    'title, Escape' => ['#feedback-hub-title', 'Escape'],
    'description only, click outside' => ['#feedback-hub-description', 'a click outside'],
    'description only, Escape' => ['#feedback-hub-description', 'Escape'],
]);

it('still closes an empty window', function (string $how): void {
    $page = sendingPage();
    sendingOpen($page);
    $page->fill('#feedback-hub-title', 'x')->fill('#feedback-hub-title', '');

    sendingDismiss($page, $how);

    sendingHolds($page, '!widget().showModal', "An empty window did not close on {$how}.");
})->with(['a click outside', 'Escape']);

it('still closes a window that only holds the automatic screenshot', function (string $how): void {
    $page = sendingPage('inspector');
    sendingOpenWithScreenshot($page);

    sendingDismiss($page, $how);

    sendingHolds($page, '!widget().showModal', "A window with only a screenshot did not close on {$how}.");
})->with(['a click outside', 'Escape']);

it('always closes with Annuleren and the cross when nothing is being sent', function (string $button): void {
    $page = sendingPage();
    sendingOpen($page);
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->fill('#feedback-hub-description', 'De knop reageert niet.');

    sendingClickAt($page, $button);

    sendingHolds($page, '!widget().showModal', "The window did not close on {$button}.");
})->with(['Annuleren' => SENDING_CANCEL, 'cross' => SENDING_CROSS]);

// While a report is on its way nothing can interrupt it.

it('switches Annuleren and the cross off while sending', function (): void {
    $page = sendingPage();
    sendingSlowly($page);

    sendingHolds($page, "document.querySelector('".SENDING_CANCEL."').disabled", '"Annuleren" is still usable while sending.');
    sendingHolds($page, "document.querySelector('".SENDING_CROSS."').disabled", 'The cross is still usable while sending.');
    sendingClickAt($page, SENDING_CANCEL);
    sendingClickAt($page, SENDING_CROSS);
    sendingHolds($page, 'widget().showModal', 'The window closed while sending.');

    sendingAnswer($page);
    sendingArrived($page);
    sendingHolds($page, 'window.requests.length === 1', 'More than one request was made.');
});

it('stays open while sending a report with only a title', function (string $how): void {
    $page = sendingPage();
    sendingSlowly($page, description: null);

    sendingDismiss($page, $how);

    sendingHolds($page, 'widget().showModal', "The window closed on {$how} while sending.");
    sendingValueIs($page, '#feedback-hub-title', 'Knop werkt niet', 'The title is gone while sending.');
    sendingAnswer($page);
    sendingArrived($page);
    sendingHolds($page, 'window.requests.length === 1', 'More than one request was made.');
})->with(['a click outside', 'Escape']);

it('does not let the title or description change while sending', function (): void {
    $page = sendingPage();
    sendingSlowly($page);

    sendingTypeAt($page, '#feedback-hub-title', 'z');
    sendingTypeAt($page, '#feedback-hub-description', 'z');

    sendingValueIs($page, '#feedback-hub-title', 'Knop werkt niet', 'The title could be changed while sending.');
    sendingValueIs($page, '#feedback-hub-description', 'De knop reageert niet.', 'The description could be changed while sending.');
    sendingAnswer($page);
    sendingArrived($page);
});

it('starts the next report empty and keeps what is typed there', function (): void {
    $page = sendingPage();
    sendingSlowly($page);
    sendingAnswer($page);
    sendingArrived($page);

    sendingOpen($page);
    sendingValueIs($page, '#feedback-hub-title', '', 'The next report does not start with an empty title.');
    sendingValueIs($page, '#feedback-hub-description', '', 'The next report does not start with an empty description.');
    sendingHolds($page, "!widget().error && !window.notSent() && !document.querySelector('".SENDING_CANCEL."').disabled && !document.querySelector('".SENDING_CROSS."').disabled", 'The next report starts with an error or switched off buttons.');
    sendingTypeAt($page, '#feedback-hub-title', 'N');
    $page->fill('#feedback-hub-description', 'Een tweede melding.');

    // There is no state to wait for: the point is that nothing wipes the text during this second.
    $page->script('new Promise(resolve => setTimeout(resolve, 1000))');
    sendingValueIs($page, '#feedback-hub-title', 'N', 'The new title did not stay.');
    sendingValueIs($page, '#feedback-hub-description', 'Een tweede melding.', 'The new description did not stay.');

    $page->click(SENDING_PRIMARY);
    sendingHolds($page, 'window.held.length === 1', 'The second report was not sent.');
    sendingAnswer($page);
    sendingArrived($page, 2);
});

// Sending never fails silently.

it('shows in view that nothing was sent, keeps the text and lets the person retry', function (string $failure, ?array $size): void {
    $page = sendingPage('inspector');
    if ($size !== null) {
        $page->resize(...$size);
    }
    sendingOpenWithScreenshot($page);
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->fill('#feedback-hub-description', 'De knop reageert niet.');
    // The person has scrolled back up to look at the screenshot.
    $page->script("server.post = '{$failure}'; document.querySelector('.fh-body').scrollTop = 0");

    $page->click(SENDING_PRIMARY);

    sendingFailureIsShown($page);
    sendingHolds($page, <<<'JS'
        (() => {
            const message = window.notSent();
            const box = message.getBoundingClientRect();
            const modal = document.querySelector('.fh-modal').getBoundingClientRect();
            const button = document.querySelector('.fh-footer .fh-primary').getBoundingClientRect();
            const middle = box.left + box.width / 2;

            return box.height > 0 && box.top >= modal.top && box.bottom <= innerHeight
                && box.bottom <= button.top + 1 && button.top - box.bottom <= 80
                && [box.top + 2, box.bottom - 2].every(y => message.contains(document.elementFromPoint(middle, y)));
        })()
        JS, 'The message is not in view just above the buttons without scrolling.');
    sendingHolds($page, '(() => { const [r, g, b] = getComputedStyle(window.notSent()).color.match(/[\\d.]+/g).map(Number); return r >= 120 && r > 2 * g && r > 2 * b; })()', 'The message is not red.');
    expect($page->script('window.notSent().textContent'))
        ->not->toMatch('/Failed to fetch|TypeError|NetworkError|Load failed|abort|timed out|Server Error/i', 'The message holds English text from the browser or the server.');
    if ($failure === 'offline') {
        sendingHolds($page, "window.notSent().textContent.includes('Er is geen verbinding.')", 'The message does not say "Er is geen verbinding.".');
    }
    sendingCanRetry($page);
    sendingValueIs($page, '#feedback-hub-title', 'Knop werkt niet', 'The title is gone after a failure.');
    sendingValueIs($page, '#feedback-hub-description', 'De knop reageert niet.', 'The description is gone after a failure.');

    $page->fill($failure === 'offline' ? '#feedback-hub-description' : '#feedback-hub-title', 'Knop werkt nog niet');
    sendingHolds($page, '!window.notSent()', 'The message stays after the person types.');

    $page->script("server.post = 'ok'; window.toasts.length = 0");
    $page->click(SENDING_PRIMARY);
    sendingArrived($page);
})->with([
    'server error' => ['error', null],
    'server error, low window' => ['error', [1000, 500]],
    'no connection' => ['offline', null],
    'no connection, low window' => ['offline', [1000, 500]],
]);

it('gives a request two minutes by default', function (): void {
    $page = sendingPage();

    sendingHolds($page, 'widget().requestTimeoutMs === 120000', 'requestTimeoutMs is not 120000 by default.');
});

it('gives up on a request that gets no answer', function (string $silent): void {
    $page = sendingPage();
    sendingOpen($page);
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->fill('#feedback-hub-description', 'De knop reageert niet.');
    $page->script('widget().requestTimeoutMs = 300');
    // Either the report itself, or fetching a new security code after the old one was refused.
    $page->script($silent === 'report' ? "server.post = 'silent'" : "server.post = 'expired-token'; server.csrf = 'silent'");

    $page->click(SENDING_PRIMARY);

    sendingFailureIsShown($page);
    if ($silent === 'report') {
        sendingHolds($page, "window.notSent().textContent.includes('Er is geen verbinding.')", 'The message does not say "Er is geen verbinding.".');
    }
    sendingCanRetry($page);
    sendingValueIs($page, '#feedback-hub-title', 'Knop werkt niet', 'The title is gone after the time limit.');
    sendingValueIs($page, '#feedback-hub-description', 'De knop reageert niet.', 'The description is gone after the time limit.');

    $page->script("server.post = 'ok'; server.csrf = 'ok'; window.toasts.length = 0");
    $page->click(SENDING_PRIMARY);
    sendingArrived($page);
})->with(['the report' => 'report', 'a new security code' => 'security code']);

it('gives up on a piece of video that gets no answer', function (): void {
    $page = sendingRecordedPage();
    $page->fill('#feedback-hub-title', 'Zo gaat het mis');
    $page->script(<<<'JS'
        server.chunks = 'silent';
        widget().requestTimeoutMs = 150;
        // Shorten the pauses between the widget's own retries of a piece.
        const later = window.setTimeout.bind(window);
        window.setTimeout = (callback, ms, ...rest) => later(callback, ms >= 1000 && ms <= 8000 ? ms / 50 : ms, ...rest);
        JS);

    $page->click(SENDING_PRIMARY);

    sendingFailureIsShown($page, 4000);
    sendingCanRetry($page);
    sendingValueIs($page, '#feedback-hub-title', 'Zo gaat het mis', 'The title is gone after the time limit.');
    sendingHolds($page, 'widget().videoUrl === window.firstRecording && window.hangingPieces > 0 && window.requests.length === 0', 'The recording is gone, or the report went out without it.');
})->skip($cannotRecord, 'This version of the widget cannot record video.');

it('tells a signed out person to sign in elsewhere and then sends with the same button', function (): void {
    $page = sendingPage();
    $page->script("server.post = 'signed-out'");
    sendingOpen($page);
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->fill('#feedback-hub-description', 'De knop reageert niet.');

    $page->click(SENDING_PRIMARY);

    sendingHolds($page, "['Laat dit venster open', 'ander tabblad'].every(part => document.querySelector('.fh-modal').innerText.includes(part))", 'The message does not say to keep this window open and sign in in another tab.');
    sendingHolds($page, 'widget().showModal', 'The window closed although the person was signed out.');
    sendingValueIs($page, '#feedback-hub-title', 'Knop werkt niet', 'The title is gone after signing out.');
    sendingValueIs($page, '#feedback-hub-description', 'De knop reageert niet.', 'The description is gone after signing out.');

    // Signed in again in another tab: this page still has the old security code.
    $page->script("server.post = 'expired-token'; window.toasts.length = 0");
    $page->click(SENDING_PRIMARY);

    sendingArrived($page);
    sendingHolds($page, "window.csrfRequests === 1 && window.requests.length === 3 && window.requests[2].token === 'fresh-csrf-fixture'", 'The report was not sent again with a new security code.');
});

// Recording again never costs the recording there already is.

it('keeps the previous recording when the browser refuses a new one', function (): void {
    $page = sendingRecordedPage();
    $page->script('window.denyDisplay = true');

    $page->click('button:has-text("Opnieuw opnemen")');

    sendingHolds($page, '!widget().recording && widget().showModal', 'The window did not come back.');
    sendingKeptFirstRecording($page);
    sendingHolds($page, "/geen nieuwe opname/i.test(document.querySelector('.fh-modal').innerText)", 'No message says that no new recording was started.');
})->skip($cannotRecord, 'This version of the widget cannot record video.');

it('keeps the previous recording when the new one ends up empty', function (): void {
    $page = sendingRecordedPage();
    $page->script('window.emptyRecording = true');

    $page->click('button:has-text("Opnieuw opnemen")');
    sendingStopRecording($page);

    sendingKeptFirstRecording($page);
})->skip($cannotRecord, 'This version of the widget cannot record video.');

it('replaces the recording when recording again succeeds', function (): void {
    $page = sendingRecordedPage();

    $page->click('button:has-text("Opnieuw opnemen")');
    sendingStopRecording($page);

    sendingHolds($page, '!!widget().videoUrl && widget().videoUrl !== window.firstRecording', 'The new recording did not replace the previous one.');
    expect($page->script('window.playable(widget().videoUrl)'))->toBeTrue('The new recording does not load.');
    sendingHolds($page, "document.querySelector('.fh-modal video').getAttribute('src') === widget().videoUrl", 'The window does not show the new recording.');
})->skip($cannotRecord, 'This version of the widget cannot record video.');

// Pointing at a link must not open it.

it('opens the window instead of the link that is pointed at', function (): void {
    $page = sendingPage('inspector');
    sendingHolds($page, '!!window.FeedbackHubInspector?.highlightOverlay', 'The inspector did not start.', 4000);
    $page->click('button[aria-label="Feedback geven"]');
    sendingHolds($page, 'window.FeedbackHubInspector.active', 'Pointing did not start.');

    $page->click('#navigate-target');
    // Livewire opens a link one frame after the mouse is released.
    $page->script('new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');

    sendingHolds($page, 'window.navigations === 0', 'The link was opened by pointing at it.');
    sendingHolds($page, "widget().showModal && widget().screenshot?.startsWith('data:image/')", 'The window did not open with a screenshot.', 4000);
    sendingHolds($page, "location.pathname === '/_fhs/inspector'", 'The address changed.');
});

// A window of its own around the shared script.

it('closes and empties a window of its own after sending, and opens it again', function (): void {
    $page = sendingPage('host');
    $shown = "document.querySelector('#host-window').checkVisibility()";

    $page->click('#host-open')->fill('#host-title', 'Knop werkt niet')->click('#host-send');

    sendingHolds($page, "window.toasts.filter(t => t.variant === 'success').length === 1 && window.toasts.length === 1 && window.requests.length === 1", 'Expected one request and one success message.', 4000);
    sendingHolds($page, "!{$shown}", 'The window stays open after sending.');
    sendingHolds($page, "widget().title === '' && !widget().submitting", 'The sent text is still there.');
    expect(FeedbackReport::query()->count())->toBe(1);

    $page->click('#host-open');
    sendingHolds($page, $shown, 'The window does not open again.');
    sendingValueIs($page, '#host-title', '', 'The reopened window is not empty.');
    $page->fill('#host-title', 'Toch niet')->click('#host-cancel');
    sendingHolds($page, "!{$shown}", 'Annuleren did not close the window.');
    $page->click('#host-open');
    sendingHolds($page, $shown, 'The window does not open after cancelling.');
    sendingValueIs($page, '#host-title', '', 'The window is not empty after cancelling.');
});

it('leaves a new report alone when a window of its own was closed while sending', function (): void {
    $page = sendingPage('host');
    $page->script("server.post = 'slow'");
    $page->click('#host-open')->fill('#host-title', 'Eerste melding')->click('#host-send');
    sendingHolds($page, 'window.held.length === 1', 'Sending did not start.');

    $page->click('#host-cancel')->click('#host-open')->fill('#host-title', 'Tweede melding');
    sendingAnswer($page);

    sendingHolds($page, "!widget().submitting && window.toasts.filter(t => t.variant === 'success').length === 1", 'The first report was not confirmed.', 4000);
    sendingValueIs($page, '#host-title', 'Tweede melding', 'The answer to the first report wiped the new title.');
    sendingHolds($page, "document.querySelector('#host-window').checkVisibility()", 'The answer to the first report closed the new window.');
});
