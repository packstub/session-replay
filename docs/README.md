# Session Replay for Laravel

Record what a person did in the browser with rrweb, keep the recording on your own disk and database, and watch it inside your own app behind a gate you define. One Blade directive records; nothing has to be built or published. Assist adds live help on the visitor's page: help requests, co-browsing, remote control and calls. Free and open source (MIT).

- Repository: [github.com/packstub/session-replay](https://github.com/packstub/session-replay)
- Packagist: [packstub/session-replay](https://packagist.org/packages/packstub/session-replay)
- Support: [GitHub issues](https://github.com/packstub/session-replay/issues)
- Demo app: [packstub/session-replay-demo](https://github.com/packstub/session-replay-demo), a small Laravel shop with recordings to watch, ready to run locally

In a Filament panel, [Filament Session Replay](https://github.com/packstub/filament-session-replay/tree/main/docs) puts the sessions, the player and the masking macros on top of this package.

## Features

- **[One Blade directive](recording.md#the-directive)**: `@sessionReplay` before `</body>` records the page, with nothing to build or publish.
- **[Private by default](privacy.md)**: every input masked, no IP address stored, consent and an anonymous mode when you need them.
- **[Recordings stay with you](storage.md)**: gzip chunks on any filesystem disk (local, S3, R2), the index in seven tables on your connection.
- **[Markers on the timeline](recording.md#markers)**: errors, failed Livewire requests, web vitals, rage clicks, page views and your own moments.
- **[Only when something goes wrong](recording.md#recording-only-when-something-goes-wrong)**: keep the last minute in the browser and upload it on an error, after asking if you like.
- **[Small recordings](storage.md#sizes)**: stylesheets stored once, unused attributes dropped, batches gzipped in the browser.
- **[A gate decides who watches](watching.md#the-gate)**: `viewSessionReplay` guards the list, the player and every file behind them.
- **[Identity without a session](recording.md#who-is-recorded)**: who is signed in travels in a signed token, so any guard and any tenancy setup works.
- **[A link in every log line](error-tracking.md)**: the recording's id and URL in Laravel's `Context`.
- **[A frontend on its own origin](standalone.md)**: `@packstub/session-replay` on npm records a Vue or React app served apart from Laravel, with a token from your own sign-in.
- **[Help requests](assist.md)**: a visitor asks for help from the page they are on, support takes it from a list or offers it from a live recording.
- **[Live co-browsing, calls and remote control](assist.md#the-live-stage)**: with Holler for Laravel, the visitor's page mirrored as it happens, the agent's pointer and drawings on it, remote control, audio, video and screen share, each with the visitor's yes.

## Guides

| Guide | What it covers |
| --- | --- |
| [Installation](installation.md) | Requirements, the install command, the directive, the gate, the scheduler, the routes |
| [Recording](recording.md) | The directive and its options, who is recorded, sessions and sampling, markers, the browser API, Livewire, CSP, known limits |
| [Privacy](privacy.md) | What is and is not recorded, masking and blocking, consent, guests, retention, wording for a privacy policy |
| [Watching replays](watching.md) | The `viewSessionReplay` gate, the built-in viewer, the player component, links, models and scopes |
| [Storage](storage.md) | Disk layout, the tables, sizes and limits, pruning, S3 |
| [Multi-tenant apps](multi-tenancy.md) | Filament's own tenancy, stancl/tenancy (one database or one per tenant), spatie/laravel-multitenancy, a central console |
| [Error tracking](error-tracking.md) | The recording in Laravel's `Context`, and where it shows up |
| [Standalone frontend](standalone.md) | The npm package for a Vue or React app on its own origin: the token route, CORS, the log-context header, Vue and React examples |
| [Assist](assist.md) | Help requests in both directions, who may help, the routes, the timeouts, the events, with and without Holler |
| [Configuration](configuration.md) | Every key in `config/session-replay.php` |
