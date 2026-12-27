<?php

/*
 * What happens around a report that is on its way: what stays locked, what a person is told, and what a late
 * answer may still touch. The same file runs against every release line.
 */

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Uteq\FeedbackHub\Tests\Support\BrowserTestLayout;
use Uteq\FeedbackHub\Tests\Support\User;

beforeEach(function (): void {
    Queue::fake();
    config()->set('ai.providers.anthropic.key', null);
    $user = User::query()->create(['name' => 'Browser Tester', 'email' => 'failure@example.test']);

    Route::get('/_fhx/blank', fn () => '<!DOCTYPE html><html><body>Blank</body></html>');
    Route::middleware('web')->get('/_fhx/page', function () use ($user) {
        test()->actingAs($user);

        return BrowserTestLayout::render(<<<'HTML'
            <script>
                window.toasts = []; window.posts = []; window.pending = [];
                window.addEventListener('feedback-hub:toast', e => window.toasts.push(e.detail));
                window.json = (body, status) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
                window.answer = () => new Promise(resolve => window.pending.push(resolve));
                window.fetch = (url, options) => { window.posts.push(JSON.parse(options.body)); return window.answer(options); };
                window.widget = () => window.Alpine.$data(document.querySelector('[data-feedback-hub-widget]'));
                window.shownError = () => [...document.querySelectorAll('.fh-modal .fh-error')].find(el => el.checkVisibility())?.textContent;
            </script>
            <x-feedback-hub::floating-button />
            HTML);
    });
});

function failurePage(): mixed
{
    $page = visit('/_fhx/blank');
    $page->navigate('/_fhx/page');
    $page->assertScript("!!document.querySelector('[data-feedback-hub-widget]')._x_dataStack");
    $page->script('widget().openModal()');

    return $page->assertVisible('.fh-modal');
}

function failureSend(mixed $page, string $title = 'Knop werkt niet'): mixed
{
    return $page->fill('#feedback-hub-title', $title)->click('.fh-footer .fh-primary');
}

it('locks the whole form while sending and sends a double click once', function (): void {
    $page = failurePage();
    $page->fill('#feedback-hub-title', 'Knop werkt niet');
    $page->script("const send = document.querySelector('.fh-footer .fh-primary'); send.click(); send.click()");

    $page->assertScript('window.posts.length', 1)
        ->assertScript("[...document.querySelectorAll('.fh-body :is(button, input, textarea)')].every(field => field.matches(':disabled'))");

    $page->script("window.dispatchEvent(new CustomEvent('open-feedback-hub'))");
    $page->assertScript('widget().showModal && widget().title', 'Knop werkt niet');

    $page->script('window.pending.shift()(json({ id: 1 }, 201))');
    $page->assertScript('!widget().showModal && !widget().submitting && widget().title', '')
        ->assertScript('window.toasts.length', 1);
});

it('explains why the server refused, in Dutch or not at all', function (int $status, array $body, string $reason): void {
    $page = failurePage();
    $page->script('window.answer = () => Promise.resolve(json('.json_encode($body).", {$status})); null");
    failureSend($page);

    $page->assertScript('window.shownError()', 'Niet verstuurd, je tekst staat er nog. '.$reason)
        ->assertScript('window.toasts.length', 0);
})->with([
    'validation in Dutch' => [422, ['message' => 'Titel is verplicht. (and 1 more error)', 'errors' => ['title' => ['Titel is verplicht.']]], 'Titel is verplicht.'],
    'validation without a translation' => [422, ['message' => 'The url field is required.', 'errors' => ['url' => ['The url field is required.']]], 'Er ging iets mis op de server. Probeer het straks opnieuw.'],
    'a server error' => [500, ['message' => 'Server Error'], 'Er ging iets mis op de server. Probeer het straks opnieuw.'],
]);

it('does not call a report sent without a confirmation of the server', function (string $answer): void {
    $page = failurePage();
    $page->script("window.answer = () => Promise.resolve({$answer}); null");
    failureSend($page);

    $page->assertScript('window.shownError()', 'Niet verstuurd, je tekst staat er nog. Er ging iets mis op de server. Probeer het straks opnieuw.')
        ->assertScript('widget().showModal && widget().title', 'Knop werkt niet')
        ->assertScript('window.toasts.length', 0);
})->with([
    'the sign-in page of a network' => ["new Response('<!DOCTYPE html><title>Wifi</title>', { status: 200, headers: { 'Content-Type': 'text/html' } })"],
    'an empty answer' => ['json({}, 200)'],
]);

it('gives up on an answer that breaks off half way', function (string $browser): void {
    $page = failurePage();
    if ($browser === 'without AbortSignal.timeout') {
        $page->script('AbortSignal.timeout = undefined');
    }
    $page->script(<<<'JS'
        widget().requestTimeoutMs = 200;
        window.answer = ({ signal }) => Promise.resolve(new Response(new ReadableStream({
            start(controller) {
                controller.enqueue(new TextEncoder().encode('{"id":'));
                signal.addEventListener('abort', () => controller.error(signal.reason));
            },
        }), { status: 201 }));
        null; // Playwright would call a function that comes last.
        JS);
    failureSend($page);

    $page->assertScript('window.shownError()', 'Niet verstuurd, je tekst staat er nog. Er is geen verbinding.')
        ->assertScript('widget().submitting', false)
        ->assertValue('#feedback-hub-title', 'Knop werkt niet');
})->with(['with AbortSignal.timeout', 'without AbortSignal.timeout']);

it('sends without a limit in a browser that knows no abort at all', function (): void {
    $page = failurePage();
    $page->script("window.AbortSignal = undefined; window.AbortController = undefined; window.answer = () => Promise.resolve(json({ id: 1, reference: 'FH-1' }, 201)); null");
    failureSend($page);

    $page->assertScript('window.toasts[0]?.text', 'Referentie: FH-1')->assertScript('widget().showModal', false);
});

it('keeps the answer to an earlier report away from the next one', function (string $answer): void {
    $page = failurePage();
    failureSend($page, 'Eerste melding')->assertScript('window.pending.length', 1);

    // A window of its own resets the widget as soon as it closes, also while sending.
    $page->script('widget().reset()');
    failureSend($page, 'Tweede melding')->assertScript('window.pending.length', 2);
    $page->script("window.pending[0]({$answer})");

    $page->assertScript('window.toasts.length', 1)
        ->assertScript('widget().submitting && widget().showModal && widget().error', '')
        ->assertScript('widget().title', 'Tweede melding')
        ->assertScript('window.toasts[0].text', str_contains($answer, '500') ? 'Je vorige feedback is niet verstuurd.' : 'Referentie: FH-1');

    $page->script("window.pending[1](json({ id: 2, reference: 'FH-2' }, 201))");
    $page->assertScript('window.toasts[1]?.text', 'Referentie: FH-2')
        ->assertScript('window.posts.map(post => post.title).join()', 'Eerste melding,Tweede melding')
        ->assertScript('widget().showModal', false);
})->with(['sent' => "json({ id: 1, reference: 'FH-1' }, 201)", 'refused' => "json({ message: 'Server Error' }, 500)"]);

it('keeps a chat that a person typed in, and closes one with only the greeting', function (string $typed): void {
    $page = failurePage();
    $page->script('widget().chatEnabled = true; widget().reset(); widget().openModal()');
    $page->assertVisible('#feedback-hub-chat-input');
    if ($typed !== 'nothing') {
        $page->fill('#feedback-hub-chat-input', 'De knop reageert niet');
    }
    if ($typed === 'a message') {
        $page->script("window.answer = () => Promise.resolve(json({ reply: 'Welke knop?' }, 200)); null");
        $page->click('button:has-text("Stuur"):visible')->assertSee('Welke knop?');
    }

    $page->withKeyDown('Escape', fn () => null);

    $page->assertScript('widget().showModal', $typed !== 'nothing');
})->with(['nothing', 'an answer', 'a message']);

it('does not say that a report was not sent when only the chat failed', function (int $status, string $message): void {
    $page = failurePage();
    $page->script("widget().chatEnabled = true; widget().reset(); widget().openModal(); window.answer = () => Promise.resolve(json({}, {$status})); null");
    $page->fill('#feedback-hub-chat-input', 'De knop reageert niet')->click('button:has-text("Stuur"):visible');

    $page->assertScript('window.shownError()', $message);
})->with([
    'signed out' => [401, 'Je bent uitgelogd. Laat dit venster open, log in een ander tabblad in en probeer het daarna hier opnieuw.'],
    'unavailable' => [500, 'De chat is even niet beschikbaar. Vul het formulier in, dan komt je feedback alsnog aan.'],
]);
