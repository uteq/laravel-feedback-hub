# Laravel Feedback Hub

Reusable Laravel feedback widget for UTEQ projects. It stores feedback locally, then creates GitHub and Linear issues and sends a Telegram notification.

## Install

Use a path repository while developing locally:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-feedback-hub",
            "options": {
                "symlink": true
            }
        }
    ],
    "require": {
        "uteq/laravel-feedback-hub": "*"
    }
}
```

Then run:

```bash
composer update uteq/laravel-feedback-hub
php artisan feedback-hub:install
php artisan migrate
```

Add the inspector asset to `resources/js/app.js`:

```js
import './vendor/feedback-hub/feedback-inspector';
```

Add the widget inside an authenticated layout:

```blade
<x-feedback-hub::floating-button />
```

Pass `:floating="false"` to hide the round button and open the widget from your own control with `window.dispatchEvent(new CustomEvent('open-feedback-hub'))`.

## Configuration

Set these values in `.env`:

```dotenv
FEEDBACK_HUB_PROJECT="Project name"
FEEDBACK_HUB_GITHUB_TOKEN=
FEEDBACK_HUB_GITHUB_REPO=owner/repo
FEEDBACK_HUB_GITHUB_LABELS=feedback
FEEDBACK_HUB_GITHUB_ASSIGNEES=
FEEDBACK_HUB_LINEAR_TOKEN=
FEEDBACK_HUB_LINEAR_TEAM_ID=
FEEDBACK_HUB_LINEAR_PROJECT_ID=
FEEDBACK_HUB_LINEAR_LABEL_IDS=
FEEDBACK_HUB_TELEGRAM_BOT_TOKEN=
FEEDBACK_HUB_TELEGRAM_CHAT_ID=
```

Existing project env names also work as fallbacks: `GITHUB_API_TOKEN`, `GITHUB_TOKEN`, `GH_TOKEN`, `GITHUB_REPO`, `GITHUB_REPOSITORY`, `LINEAR_API_KEY`, `LINEAR_API_TOKEN`, `LINEAR_TOKEN`, `LINEAR_TEAM_ID`, `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHANNEL_CHAT_ID` and `TELEGRAM_CHAT_ID`.

For admin routes, publish the config and set middleware:

```php
'admin_middleware' => ['web', 'auth', 'role:admin'],
```

## Checks

```bash
php artisan feedback-hub:health
php artisan feedback-hub:health --live
php artisan feedback-hub:test-delivery
php artisan feedback-hub:test-delivery --send
php artisan feedback-hub:telegram-discover
php artisan feedback-hub:telegram-resolve @public_channel
php artisan feedback-hub:telegram-resolve --chat=-100123
php artisan feedback-hub:telegram-test "Feedback Hub test"
```

If discovery shows no channel, add the bot as channel admin, post once in the channel, or forward a channel post to the bot.

## Telegram channel setup

1. Create a dedicated Telegram channel or group for feedback notifications.
2. Add the bot from `FEEDBACK_HUB_TELEGRAM_BOT_TOKEN` as a member. For channels, make it an admin so it can post.
3. For public channels, run `php artisan feedback-hub:telegram-resolve @public_channel`.
4. For private channels or groups, post once or forward a post to the bot, then run `php artisan feedback-hub:telegram-discover`.
5. Set the returned ID as `FEEDBACK_HUB_TELEGRAM_CHAT_ID`.
6. Run `php artisan feedback-hub:health --live` and `php artisan feedback-hub:test-delivery --send`.

## OS inbox

The optional OS inbox destination is off by default. Set both environment values to enable it:

```dotenv
FEEDBACK_HUB_OS_INBOX_URL=https://your-os.example/inbox-endpoint
FEEDBACK_HUB_OS_INBOX_KEY=
```

After Telegram, the package posts a version 1 multipart payload with the report summary,
intent, page URL and selector, reporter details, browser information, the last 30 console
errors and network requests, GitHub/Linear links, UUID, reference and creation time.
It attaches the screenshot when available. The transcript and form state are never sent.
The receiver deduplicates reports on `uuid`, including job retries.

A 4xx answer means the receiver refused the report and a retry will not help: the report is marked `failed`
with the status and a short excerpt of the answer in `last_error`, the job is not retried, and (when Telegram
is configured) one warning is sent as a reply to the report's Telegram message. After fixing the receiver,
dispatch `ProcessFeedbackReportJob` for the report again: Telegram is skipped and the OS inbox send runs again.
5xx and connection errors are still retried by the queue.

A URL without a key logs a warning and skips delivery.
The health command checks configuration only for this destination; use test delivery to
exercise the endpoint.

## Privacy

The browser sends field names, types and filled state only. Passwords, hidden fields, tokens, secrets and sensitive URL query values are excluded in the browser and filtered again on the server.

## AI intake chat

Install the optional AI SDK to use the intake chat backend:

```bash
composer require laravel/ai:^0.4
```

Set `FEEDBACK_HUB_AI_ENABLED=true` and `ANTHROPIC_API_KEY` in your environment.
Optionally configure `FEEDBACK_HUB_AI_PROVIDER` (default `anthropic`),
`FEEDBACK_HUB_AI_MODEL` (default `claude-haiku-4-5`) and
`FEEDBACK_HUB_AI_MAX_TURNS` (default `6`). Without a provider key, the chat
falls back to the form.

Set `FEEDBACK_HUB_AI_KEY` to use a dedicated API key for the feedback chat.
It uses the configured provider's settings without changing the app's provider
key. When empty, the chat continues to use the app's key (such as `ANTHROPIC_API_KEY`).

Authenticated clients can POST their message history and page URL to
`feedback-hub.chat`. The response contains a reply and, when ready, a structured
summary. Submit that summary with `intent` and `transcript` to `feedback-hub.store`.

When the chat is available, the widget opens in chat mode, shows the summary
for review and submits it with `intent` and `transcript`. Without the chat, or
when a chat turn fails, it shows the plain form.

### Reusing the widget logic

The Alpine behaviour lives in the view `feedback-hub::partials.widget-script`.
It renders one `<script>` per page that defines
`window.FeedbackHubWidget(config)`, a factory for the Alpine component object
(`config`: `endpoint`, `chatEndpoint`, `csrfEndpoint`, `chatEnabled`). A widget
with its own markup includes the partial, spreads the factory into its own
`Alpine.data` and overrides only the UI hooks:

```blade
@include('feedback-hub::partials.widget-script')

<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('feedbackHubWidget', (config) => ({
            ...window.FeedbackHubWidget(config),
            openModal() { /* show your modal */ },
            closeModal() { /* hide your modal */ },
            notify(heading, text, variant) { /* show your toast */ },
        }));
    });
</script>
```

By default `openModal()` and `closeModal()` toggle a `showModal` boolean, and
`notify()` uses `window.Flux.toast` when present. Otherwise it dispatches the
cancelable `feedback-hub:toast` window event, followed by `mortel-toast` unless
the first event was canceled. A host showing its own toast adds `.prevent`,
for example `x-on:feedback-hub:toast.window.prevent="..."`.

### Closing, sending and failing

A click outside the window and Escape leave it open when it holds typed text
or a chat message; "Annuleren" and the cross always close it. While a
report is on its way the form is locked.

In the package's own window the keyboard focus starts in the first field and Tab stays
inside. Key combinations with Ctrl, Cmd or Alt pressed in the window do not reach the
site; the browser's own (copy, paste, undo) keep working. The browser asks for
confirmation before a page load that would cost typed text; the window survives
`wire:navigate`, and the report keeps the page of its screenshot. Sending for longer
than `slowNoticeMs` (15000) shows a short explanation.

An answer counts as sent only with an `id` or `reference`, so a `store_controller`
of your own must return one. Invalid input always gets a 422 with JSON, whatever
the app sets with `shouldRenderJsonWhen()`.

A failed report keeps its text and shows the reason in `error`, right above the
buttons. The danger toast only appears when the window is not open (`showModal`
is false), so a window of its own shows `error` itself and still gets the toast.
Requests give up after `requestTimeoutMs` (120000).

A window of its own calls `reset()` when it closes. That starts a new report: the
answer to the earlier one is still announced, but no longer closes, empties or
blocks the window.

## Upgrading to 0.5

Screenshots now draw the page without asking for browser permission. A host with
a published copy keeps the old script (and its browser prompt) until it runs:

```bash
php artisan vendor:publish --tag=feedback-hub-assets --force
```

This publishes both the inspector and `snapdom.mjs` beside it. Alternatively,
import the package script directly, as uteq/os does:

```js
import '../../vendor/uteq/laravel-feedback-hub/resources/js/feedback-inspector.js';
```

A host handling `feedback-hub:toast` itself adds `.prevent` to its Alpine listener
to avoid a second toast from `mortel-toast`.

Only sensitive input fields are blanked in screenshots; text on the page is not;
cross-origin iframes and images without CORS remain empty.
