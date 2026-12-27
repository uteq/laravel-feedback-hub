<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Uteq\FeedbackHub\Http\Controllers\StoreFeedbackReportController;
use Uteq\FeedbackHub\Tests\Support\User;

// An app may render JSON errors for its own API only. A redirect for the widget looks exactly like being signed out.

class StricterStoreController extends StoreFeedbackReportController
{
    protected function validationRules(): array
    {
        return ['extra' => ['required', 'string']] + parent::validationRules();
    }
}

beforeEach(function (): void {
    Queue::fake();
    app(ExceptionHandler::class)->shouldRenderJsonWhen(fn (): bool => false);
    config()->set('feedback-hub.ai.enabled', true);
    config()->set('ai.providers.anthropic.key', 'fake-api-key-for-tests');
    Route::middleware('web')->post('_own-page', fn () => request()->validate(['name' => 'required']));
    Route::middleware('web')->post('_stricter-store', StricterStoreController::class);
    $this->actingAs(User::query()->create(['name' => 'Tester', 'email' => 'json@example.test']));
});

it('answers a refused request with JSON, whatever the app renders', function (string $url, string $field): void {
    $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(session()->has('errors'))->toBeFalse();
})->with([
    'report' => ['/feedback-hub', 'title'],
    'controller of an app' => ['/_stricter-store', 'extra'],
    'chat' => ['/feedback-hub/chat', 'messages'],
    'piece of video' => ['/feedback-hub/video/chunks', 'offset'],
]);

it('leaves the routes of the app itself alone', function (): void {
    $this->postJson('/_own-page', [])->assertRedirect();
});
