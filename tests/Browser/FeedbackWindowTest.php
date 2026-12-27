<?php

/*
 * The plain window (no follow-up URL) between the page and the person: the keyboard stays in it, leaving the page
 * does not cost the text, and sending never looks stuck. The same file runs against every release line.
 */

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Uteq\FeedbackHub\Models\FeedbackReport;
use Uteq\FeedbackHub\Tests\Support\BrowserTestLayout;
use Uteq\FeedbackHub\Tests\Support\User;

beforeEach(function (): void {
    Queue::fake();
    config()->set('feedback-hub.ai.enabled', false);
    $user = User::query()->create(['name' => 'Browser Tester', 'email' => 'window@example.test']);

    Route::get('/_fhw/blank', fn () => '<!DOCTYPE html><html><body>Blank</body></html>');
    Route::get('/_fhw/assets/{file}', fn (string $file) => response(
        file_get_contents(__DIR__.'/../../resources/js/'.basename($file)),
        200, ['Content-Type' => 'text/javascript'],
    ));
    Route::middleware('web')->get('/_fhw/{name}', function (string $name) use ($user) {
        test()->actingAs($user);

        return BrowserTestLayout::render(<<<HTML
            <script>
                if (!window.widget) {
                    // Without screen capture the button leads straight to pointing in every release line.
                    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: undefined });
                    window.widget = () => window.Alpine.\$data(document.querySelector('[data-feedback-hub-widget]'));
                    window.leaving = () => { const event = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(event); return event.defaultPrevented; };
                    window.leaveListeners = new Set();
                    for (const [method, change] of [['addEventListener', 'add'], ['removeEventListener', 'delete']]) {
                        const original = window[method];
                        window[method] = function (type, listener, ...rest) {
                            if (type === 'beforeunload') window.leaveListeners[change](listener);
                            return original.call(this, type, listener, ...rest);
                        };
                    }
                    // Holds the report until the test calls answer().
                    const fetchBefore = window.fetch.bind(window);
                    window.hold = false;
                    window.fetch = (url, options) => window.hold && options?.method === 'POST'
                        ? new Promise(resolve => { window.answer = resolve; })
                        : fetchBefore(url, options);
                    window.reply = (body, status) => window.answer(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
                }
            </script>
            <h1 id="target">Pagina {$name}</h1>
            <a id="behind" href="/_fhw/second" wire:navigate>Naar de tweede pagina</a>
            <x-feedback-hub::floating-button />
            <a href="/_fhw/blank">Onderaan de pagina</a>
            <script type="module" src="/_fhw/assets/feedback-inspector.js"></script>
            HTML);
    });
});

function windowPage(bool $touch = false): mixed
{
    $page = visit('/_fhw/blank');
    $page->navigate('/_fhw/first');
    $page->assertScript("!!document.querySelector('[data-feedback-hub-widget]')._x_dataStack && !!window.FeedbackHubInspector?.highlightOverlay");
    if ($touch) {
        $page->script("const matches = window.matchMedia.bind(window); window.matchMedia = query => query === '(pointer: coarse)' ? { matches: true } : matches(query); null");
    }
    $page->click('button[aria-label="Feedback geven"]')->click('#target')->assertVisible('.fh-modal');

    return $page;
}

function windowKey(mixed $page, string $key): void
{
    $page->withKeyDown($key, fn () => null);
}

it('starts in the title, or on touch in the window itself so no keyboard jumps up', function (bool $touch): void {
    $page = windowPage($touch);

    $page->assertScript($touch ? "document.activeElement.matches('.fh-modal')" : "document.activeElement.id === 'feedback-hub-title'")
        ->assertScript("getComputedStyle(document.querySelector('.fh-modal')).outlineStyle", 'none');
})->with(['mouse' => false, 'touch' => true]);

it('keeps Tab inside the window', function (bool $back): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    $page->script("window.visited = []; document.addEventListener('focusin', event => window.visited.push(event.target.closest('.fh-modal') ? event.target.textContent.trim() || event.target.id : 'OUTSIDE'))");

    $tabs = function () use ($page): void {
        for ($i = 0; $i < 12; $i++) {
            windowKey($page, 'Tab');
        }
    };
    $back ? $page->withKeyDown('Shift', $tabs) : $tabs();

    $page->assertScript("window.visited.includes('OUTSIDE')", false)
        ->assertScript("['×', 'feedback-hub-description', 'Annuleren'].every(stop => window.visited.includes(stop)) && window.visited.length >= 12")
        ->assertScript("!!document.activeElement.closest('.fh-modal')");

    // When the focus did get lost, Tab brings it back.
    $page->script('document.activeElement.blur()');
    windowKey($page, 'Tab');
    $page->assertScript("!!document.activeElement.closest('.fh-modal')");
})->with(['Tab' => false, 'Shift+Tab' => true]);

it('holds the focus on the window while sending and gives it back to Versturen after a failure', function (): void {
    $page = windowPage();
    $page->script('window.hold = true');
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->click('.fh-footer .fh-primary')
        ->assertScript("document.activeElement.matches('.fh-modal')");
    windowKey($page, 'Tab');
    $page->assertScript("document.activeElement.matches('.fh-modal')");

    $page->script("reply({ message: 'Server Error' }, 500)");

    $page->assertScript("document.activeElement.matches('.fh-footer .fh-primary') && !document.activeElement.disabled");
});

it('keeps the window and the page it is about across wire:navigate and Back', function (): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    $stays = "widget().showModal && document.querySelector('.fh-modal').checkVisibility() && document.querySelector('#feedback-hub-title').value === 'Knop werkt niet'";

    // A click only: with mousedown as well Livewire starts two visits, and the second can arrive after Back.
    $page->script("document.querySelector('#behind').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }))");
    $page->assertScript('location.pathname', '/_fhw/second')->assertSee('Pagina second')->assertScript($stays);

    $page->script('history.back()');
    $page->assertScript('location.pathname', '/_fhw/first')->assertSee('Pagina first')->assertScript($stays);

    $page->script('history.forward()');
    $page->assertScript('location.pathname', '/_fhw/second')->assertSee('Pagina second')->assertScript($stays);
    $page->click('.fh-footer .fh-primary')->assertScript('widget().showModal', false);

    $report = FeedbackReport::query()->sole();
    expect(parse_url($report->page_url, PHP_URL_PATH))->toBe('/_fhw/first')
        ->and(parse_url($report->session_data['url'], PHP_URL_PATH))->toBe('/_fhw/first');
});

it('warns before the page is left only while that would cost something', function (): void {
    $page = windowPage();
    $page->assertScript('leaving()', false)->assertScript('window.leaveListeners.size', 0);

    $page->fill('#feedback-hub-title', 'Knop werkt niet')->assertScript('leaving()', true);
    $page->fill('#feedback-hub-title', '')->assertScript('leaving()', false)->assertScript('window.leaveListeners.size', 0);

    $page->script('window.hold = true');
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->click('.fh-footer .fh-primary')
        ->assertScript('widget().submitting && leaving()', true);
    $page->script("reply({ id: 1, reference: 'FH-1' }, 201)");
    $page->assertScript('widget().showModal', false)
        ->assertScript('leaving()', false)->assertScript('window.leaveListeners.size', 0);
});

it('drops the warning together with the widget', function (): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->assertScript('leaving()', true);

    $page->script("document.querySelector('[data-feedback-hub-widget]').remove()");

    $page->assertScript('window.leaveListeners.size', 0);
});

it('does not bring the warning back when an answer comes after the widget is gone', function (): void {
    $page = windowPage();
    $page->script('window.hold = true');
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->click('.fh-footer .fh-primary')->assertScript('leaving()', true);
    $page->script("window.gone = widget(); document.querySelector('[data-feedback-hub-widget]').remove()");
    $page->assertScript('window.leaveListeners.size', 0);

    $page->script("reply({ message: 'Server Error' }, 500)");

    $page->assertScript('window.gone.submitting', false)
        ->assertScript('window.leaveListeners.size', 0);
});

it('keeps shortcuts of the site away while the window is open', function (string $target, bool $capture): void {
    $page = windowPage();
    $listen = json_encode($capture);
    $page->script(<<<JS
        window.shortcuts = [];
        ['keydown', 'keyup'].forEach(type => {$target}.addEventListener(type, event => {
            if (event.ctrlKey || event.metaKey || event.altKey) window.shortcuts.push(event.key);
        }, {$listen}));
        null; // Playwright would call a function that comes last.
        JS);
    $page->fill('#feedback-hub-title', 'Knop werkt niet');

    foreach (['Control', 'Meta', 'Alt'] as $modifier) {
        $page->withKeyDown($modifier, fn () => windowKey($page, 'k'));
    }
    $page->assertScript('window.shortcuts.join()', '');

    // The browser itself still does its work.
    $page->withKeyDown('Control', fn () => windowKey($page, 'a'));
    windowKey($page, 'x');
    $page->assertValue('#feedback-hub-title', 'x');
    $page->withKeyDown('Control', fn () => windowKey($page, 'z'));
    $page->assertValue('#feedback-hub-title', 'Knop werkt niet');
    windowKey($page, 'Tab');
    $page->assertScript("document.activeElement.id === 'feedback-hub-description'");

    // And the site has its shortcuts back once the window is closed.
    $page->click('.fh-footer .fh-secondary')->assertScript('widget().showModal', false);
    $page->withKeyDown('Control', fn () => windowKey($page, 'k'));
    $page->assertScript("window.shortcuts.includes('k')");
})->with([
    'document' => ['document', false],
    'window' => ['window', false],
    'document, capture phase' => ['document', true],
]);

it('keeps the cursor where it was after a click outside', function (): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->click('#feedback-hub-description');

    $page->page()->locator('.fh-backdrop')->click(['position' => ['x' => 8, 'y' => 8]]);
    windowKey($page, 'x');

    $page->assertValue('#feedback-hub-description', 'x')->assertScript('widget().showModal');
});

it('brings the cursor back into the window after wire:navigate and Back', function (bool $sending): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    $inside = $sending ? "document.activeElement.matches('.fh-modal')" : "document.activeElement.id === 'feedback-hub-title'";
    if ($sending) {
        $page->script('window.hold = true');
        $page->click('.fh-footer .fh-primary')->assertScript('widget().submitting');
    }

    $page->script("Livewire.navigate('/_fhw/second')");
    $page->assertSee('Pagina second')->assertScript($inside);

    $page->script('history.back()');
    $page->assertSee('Pagina first')->assertScript($inside);
})->with(['typing' => false, 'sending' => true]);

it('explains a long wait without calling it an error', function (): void {
    $page = windowPage();
    $page->assertScript('widget().slowNoticeMs', 15000);
    $page->script('window.hold = true; widget().slowNoticeMs = 200');
    $page->fill('#feedback-hub-title', 'Knop werkt niet')->click('.fh-footer .fh-primary');
    $note = "[...document.querySelectorAll('.fh-modal > [role=\"status\"]')].find(el => el.checkVisibility())";

    $page->assertScript("{$note}?.textContent", 'Dit duurt langer dan normaal. Je tekst blijft staan.')
        ->assertScript("(() => { const [r, g, b] = getComputedStyle({$note}).color.match(/\\d+/g).map(Number); return r < 120; })()")
        ->assertScript("(() => { const gap = document.querySelector('.fh-footer .fh-primary').getBoundingClientRect().top - {$note}.getBoundingClientRect().bottom; return gap >= 0 && gap <= 80; })()");

    $page->script("reply({ message: 'Server Error' }, 500)");
    $page->assertScript('widget().submitting', false)->assertScript("!!{$note}", false);

    // An answer in time leaves nothing behind for the next report.
    $page->click('.fh-footer .fh-primary');
    $page->script("widget().slowNoticeMs = 15000; reply({ id: 1, reference: 'FH-1' }, 201); new Promise(resolve => setTimeout(resolve, 300))");
    $page->assertScript('widget().showModal || widget().slow', false);
});

it('does not send a title of only spaces', function (): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', '   ')->assertScript("document.querySelector('.fh-footer .fh-primary').disabled", true);
    $page->script('widget().submit()');

    $page->assertScript('widget().submitting', false);
    expect(FeedbackReport::query()->count())->toBe(0);
});

it('leaves the text alone when a control of the host asks for the window again', function (): void {
    $page = windowPage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    $page->script("window.dispatchEvent(new CustomEvent('open-feedback-hub'))");

    $page->assertScript('widget().showModal && widget().title', 'Knop werkt niet');
});
