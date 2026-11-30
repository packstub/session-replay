# Session Replay for Laravel

<div class="filament-hidden">

![Session Replay for Laravel — watch what happened, inside your own Laravel app](https://raw.githubusercontent.com/packstub/art/main/session-replay/banner.jpg)

[![Latest Version on Packagist](https://img.shields.io/packagist/v/packstub/session-replay.svg?style=flat-square)](https://packagist.org/packages/packstub/session-replay)
[![Tests](https://img.shields.io/github/actions/workflow/status/packstub/session-replay/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/packstub/session-replay/actions/workflows/tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/packstub/session-replay.svg?style=flat-square)](https://packagist.org/packages/packstub/session-replay)
[![License](https://img.shields.io/packagist/l/packstub/session-replay.svg?style=flat-square)](https://github.com/packstub/session-replay/blob/main/LICENSE.md)
[![Sponsor](https://img.shields.io/badge/sponsor-%E2%9D%A4-ea4aaa?style=flat-square&logo=githubsponsors&logoColor=white)](https://github.com/sponsors/icaliman)

</div>

Record what a person did in the browser, keep the recording on your own disk and database, and watch it inside your own app, behind a gate you define. Built on [rrweb](https://github.com/rrweb-io/rrweb). Free and open source (MIT).

"The form did nothing when I clicked save" becomes a 40-second replay with the console error and the failed Livewire request marked on the timeline. And when someone needs help right now, [Assist](#live-help-with-assist) puts support on their page while it happens: co-browsing, a pointer and drawings, remote control, audio, video and screen share, each with their yes.

![A replay in the built-in viewer: the pointer clicks "Pay" again and again, the payment fails, and the server error's details open with its report id and "Open in logs"](https://raw.githubusercontent.com/packstub/art/main/session-replay/demo.gif)

- Docs: [docs/](https://github.com/packstub/session-replay/tree/main/docs)
- Support: [GitHub issues](https://github.com/packstub/session-replay/issues)
- Demo app: [packstub/session-replay-demo](https://github.com/packstub/session-replay-demo), a small Laravel shop with recordings to watch, ready to run locally
- Featured on Laravel News: [Session Replay for Laravel: Self-Hosted Browser Recordings](https://laravel-news.com/laravel-session-replay)

## Features

- **[One Blade directive](#quick-start)**: `@sessionReplay` before `</body>` records the page, with nothing to build or publish.
- **[Private by default](#privacy-defaults)**: every input masked, no IP address stored, an anonymous mode, sensitive pages left out.
- **[Recordings stay with you](docs/storage.md)**: gzip chunks on any Laravel disk, the index in seven tables on your connection.
- **[Markers on the timeline](docs/recording.md#markers)**: errors, failed Livewire requests, web vitals, rage clicks, page views and your own moments.
- **[Only when something goes wrong](docs/recording.md#recording-only-when-something-goes-wrong)**: keep the last minute in the browser and upload it on an error, after asking if you like.
- **[Small recordings](docs/storage.md#sizes)**: stylesheets stored once, unused attributes dropped, batches gzipped in the browser.
- **[A gate decides who watches](docs/watching.md#the-gate)**: `viewSessionReplay` guards the list, the player and every file behind them.
- **[A link in every log line](docs/error-tracking.md)**: the recording's id and URL in Laravel's `Context`, so error reports point at the replay.
- **[A frontend on its own origin](docs/standalone.md)**: `@packstub/session-replay` on npm records a Vue or React app served apart from Laravel, with a token from your own sign-in.
- **[Multi-tenant aware](docs/multi-tenancy.md)**: a recording stays in one workspace, the tables can live on your central connection, and the setup for Filament's own tenancy, stancl/tenancy and spatie/laravel-multitenancy is spelled out.
- **[Friendly to cached pages](docs/recording.md#cached-pages)**: the recorder's token can outlive a full-page cache.
- **[Help requests](docs/assist.md)**: a visitor asks from the page they are on (your button or a built-in "Get help"), support takes it from a list or offers help on a live recording.
- **[Live co-browsing, calls and remote control](#live-help-with-assist)**: with [Holler for Laravel](https://github.com/packstub/holler), the visitor's page mirrored live, remote control, audio, video and screen share.
- **Five languages**: the viewer and the player in English, German, Spanish, Romanian and Russian.

## Quick start

```bash
composer require packstub/session-replay
php artisan session-replay:install
```

Put the recorder in the layouts you want recorded:

```blade
    @sessionReplay
</body>
```

Decide who may watch, in the `app/Providers/SessionReplayServiceProvider.php` the installer published:

```php
use Illuminate\Support\Facades\Gate;
use Packstub\SessionReplay\Models\ReplaySession;

Gate::define('viewSessionReplay', function ($user, ?ReplaySession $session = null): bool {
    return $user->is_admin;
});
```

Schedule the clean-up in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('session-replay:prune')->daily();
```

Sign in, click around, then open `/session-replay`.

## How it works

1. **Recorder.** `@sessionReplay` renders a small config object and a deferred script. The script records the DOM and what happens to it with rrweb, one recording per browser tab, continued across page loads until the tab sits idle.
2. **Signed token.** When the page renders, the server signs who is signed in, the workspace, an impersonator and your own properties with the app key (signed, not encrypted: the page's source shows them). The recorder sends that token back with every upload, so the ingest endpoint needs no session, no cookie and no CSRF token.
3. **Ingest.** Every few seconds the recorder uploads a gzip batch with a small index next to it (markers, counts, the stylesheets the batch references). The server stores the file and updates the index; it never parses the events.
4. **Storage.** Chunks go to `sessions/{id}/{seq}.json.gz` on your disk, stylesheets to `assets/` under the hash of their content, the index to `replay_sessions`, `replay_chunks`, `replay_markers` and `replay_assets`.
5. **Viewer.** `/session-replay` lists recordings; the player loads the manifest, the chunks and the stylesheets through routes that check the `viewSessionReplay` gate for that recording on every request.

## Privacy defaults

| Default | Setting |
| --- | --- |
| Every input masked, passwords always | `privacy.mask_all_inputs` |
| Guests are not recorded | `guests` |
| No IP address stored | not configurable |
| Livewire component state (`wire:snapshot`) never enters a recording | `size.strip_attributes` |
| Recordings deleted after 30 days | `retention.days` |
| Nobody can watch outside `local` until the gate exists | `viewSessionReplay` |

See [Privacy](docs/privacy.md) for masking, consent and wording for your privacy policy.

## Live help with Assist

A replay tells you what happened; Assist lets you help while it is happening. Turn it on and every recorded page can ask for help:

```env
SESSION_REPLAY_ASSIST=true
```

```js
await SessionReplay.assist.request({ message: 'The checkout button does nothing' })
```

Or switch on the floating **Get help** button. The request lands on the viewer's **Requests** page; support claims it, or sees someone on the **Live** tab and offers help ("Ana would like to help you with this page", Accept or Not now). On its own, that is a help queue your team answers its own way. Add [Holler for Laravel](https://github.com/packstub/holler) (`composer require packstub/holler`, `php artisan migrate`, `Holler::routes()`) and the two meet on a **live stage**:

- **Co-browsing**: the visitor's page mirrored as it happens, peer to peer over WebRTC, masked exactly like the recording.
- **A pointer and drawings**: the visitor sees the agent's named cursor where they point, and strokes that fade after a few seconds.
- **Remote control**: clicks, drags, scrolling and typing, across the pages of a flow; passwords are never filled, and Escape takes control back.
- **Audio and video calls**, and **screen share** both ways.
- **On hold**: step out to ask a colleague and come back to the same session.

Each step is the visitor's choice, asked in its own question and written to a grants log, your record of consent. Audio, video and screens are never stored, and the visitor's panel never shows up in a recording. The visitor's part is a separate script, loaded only when it is needed (a request, an offer, or the Get help button), so a page where nobody asks never downloads it. [Read more](docs/assist.md)

## Documentation

| Guide | What it covers |
| --- | --- |
| [Installation](docs/installation.md) | Requirements, the install command, the directive, the gate, the scheduler |
| [Recording](docs/recording.md) | The directive and its options, who is recorded, sessions and sampling, markers, Livewire, CSP |
| [Privacy](docs/privacy.md) | What is recorded, masking and blocking, consent, retention, policy wording |
| [Watching replays](docs/watching.md) | The gate, the built-in viewer, the player component, models and scopes |
| [Storage](docs/storage.md) | Disk layout, tables, multi-tenant apps, sizes and limits, pruning |
| [Error tracking](docs/error-tracking.md) | The recording's id and URL in Laravel's `Context` |
| [Assist](docs/assist.md) | Help requests: a visitor asks (`SessionReplay.assist.request()` or a "Get help" button), support claims it or offers help from the Live tab; with Holler for Laravel, a live stage in the viewer: the visitor's page mirrored as it happens, remote control, annotations, audio and screen share, each with the visitor's consent |
| [Configuration](docs/configuration.md) | Every key in `config/session-replay.php` |

Guide: [Session replay in Laravel and Filament, on your own server](https://packstub.dev/guides/laravel-session-replay-self-hosted), a walkthrough from the first recording to watching it behind your own gate, with measured storage sizes.

## In a Filament panel

[packstub/filament-session-replay](https://github.com/packstub/filament-session-replay/tree/main/docs) puts the sessions inside a Filament v5 panel: a filterable resource, the player with timeline tabs, a relation manager for your users, masking declared on the form field, and Assist's help requests and live view in the panel, beside [Filament Holler](https://github.com/packstub/filament-holler). It requires this package and records through it.

## Alongside other tools

PostHog, Sentry, Microsoft Clarity and OpenReplay are great choices for product analytics, error monitoring and replay as a platform. This package is for replay inside your own app, next to your own models, on your own storage. They work well together.

## Testing and development

```bash
composer test     # Pest
composer lint     # Pint
npm test          # the recorder's and the stage's pure functions
npm run build     # resources/js -> resources/dist
composer serve    # a page to record and the viewer, on :8000 (/agent signs in as support for Assist)
npm run test:e2e  # Assist end to end in two Chromium browsers (npx playwright install chromium first)
```

## More from Packstub

Other Packstub packages that sit well next to this one:

- **[Filament Tenancy](https://packstub.dev/plugins/filament-tenancy)** (paid): a database per tenant for Filament panels, built on stancl/tenancy. Session Replay keeps every recording in its workspace and its tables can stay on the central connection, so the two fit together.
- **[Account Switcher for Laravel](https://packstub.dev/plugins/account-switcher)**: impersonation, linked accounts and one-click developer logins, with every switch in an audit log.
- **[Agents for Laravel](https://packstub.dev/plugins/agents)**: an AI agent and an MCP server from one list of tools, under your app's own authorization.
- **[Filament Flow](https://packstub.dev/plugins/filament-flow)**: visual workflow automations for a Filament panel, with triggers, conditions and actions drawn on a canvas.
- **[Filament Kanban](https://packstub.dev/plugins/filament-kanban)**: a Kanban board for Filament with instant drag and drop and rules checked on the server.
- **[Nitpick](https://packstub.dev/plugins/filament-nitpick)**: themes for Filament panels, and a way for every person to pick their own.

All plugins: [packstub.dev/plugins](https://packstub.dev/plugins).

Packstub is made by [XLITE](https://xlite.dev), a small studio that also builds Laravel and Filament apps for clients.

## Credits

- [rrweb](https://github.com/rrweb-io/rrweb) (MIT) records and replays the DOM.
- [web-vitals](https://github.com/GoogleChrome/web-vitals) (Apache-2.0) measures LCP, INP and CLS.

## License

MIT. See [LICENSE.md](LICENSE.md).
