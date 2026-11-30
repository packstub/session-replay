# Watching replays

## The gate

One ability decides who may watch: `viewSessionReplay`.

```php
use Illuminate\Support\Facades\Gate;
use Packstub\SessionReplay\Models\ReplaySession;

Gate::define('viewSessionReplay', function ($user, ?ReplaySession $session = null): bool {
    return $user->is_admin;
});
```

- It is called **without a recording** for the list.
- It is called **with the recording** for the player page and for every data route behind it: the manifest, each chunk, each stylesheet. A guessed URL gets a 403, and the player component is protected wherever you embed it.
- **Until your app defines it, only the `local` environment is let in.** A forgotten setup never exposes a recording.

### A policy instead of the gate

Without the gate, a policy registered for `ReplaySession` decides: its `viewAny` for the list and its `view` for a recording, the player page and every data route behind it. That is the shape [Filament Shield](https://github.com/bezhanSalleh/filament-shield) generates, so its permissions cover the player's data too.

```php
Gate::policy(ReplaySession::class, \App\Policies\ReplaySessionPolicy::class);
```

When both exist, the gate decides. Without either, only the `local` environment is let in.

`php artisan session-replay:install` publishes `App\Providers\SessionReplayServiceProvider` with the gate in it, the way Telescope and Horizon do.

### Examples

Support may watch customers, never other staff:

```php
Gate::define('viewSessionReplay', function ($user, ?ReplaySession $session = null): bool {
    if (! $user->is_staff) {
        return false;
    }

    // The list ($session is null) is open to staff; a single replay only when it is a customer's.
    return ! $session?->user?->is_staff;
});
```

Only recordings of my own team:

```php
Gate::define('viewSessionReplay', function ($user, ?ReplaySession $session = null): bool {
    if ($session === null) {
        return $user->isTeamAdmin();
    }

    return $user->isTeamAdmin()
        && $session->tenant_type === $user->currentTeam->getMorphClass()
        && $session->tenant_id === (string) $user->currentTeam->getKey();
});
```

The gate decides about one recording at a time, so by itself it cannot shorten a list. When it narrows single recordings, tell the list the same rule as a query, and rows the gate would refuse stay out of sight while every page stays full:

```php
use Illuminate\Database\Eloquent\Builder;
use Packstub\SessionReplay\Facades\SessionReplay;

SessionReplay::visibleUsing(function (Builder $query, $viewer): void {
    $query->where('tenant_type', $viewer->currentTeam->getMorphClass())
        ->where('tenant_id', (string) $viewer->currentTeam->getKey());
});
```

The built-in list applies it, `packstub/filament-session-replay` applies it to its resource, relation manager and widget, and your own page can with `SessionReplay::visibleTo(ReplaySession::query())`. Without it the list shows every recording to whoever may open the list; opening one always asks the gate.

The rule runs as one group of its own (`where(fn ($query) => ...)`), so an `orWhere()` in it only ever narrows: `$query->where('user_id', (string) $viewer->getKey())->orWhereNull('user_id')` shows a viewer their own recordings and guests', and still only in the workspace a panel is scoped to and within the list's filters.

**In a multi-tenant app, define `visibleUsing()` whenever someone who is not an operator may open the list.** A gate that lets every workspace admin open the list (`$session === null`) and checks the workspace only for a single recording keeps each replay safe, but the built-in list at `/session-replay` would still show every workspace's rows. When the recordings are watched in a Filament panel, turn the built-in pages off with `viewer.enabled = false`; the panel scopes its own lists.

Check the rule yourself with `SessionReplay::check()`:

```php
use Packstub\SessionReplay\Facades\SessionReplay;

SessionReplay::check();                 // the list, for the current viewer
SessionReplay::check($session);         // one recording
SessionReplay::check($session, $user);  // for someone else
```

## The built-in viewer

`/session-replay` lists recordings, newest first: person, start, length, pages, errors and rage clicks, the vitals rating, the first page. Filters: **User ID**, **From**, **To**, **With errors**, **Reported a problem** (recordings with a `report` marker, from [`SessionReplay.send()`](recording.md#the-browser-api); they also carry a "reported" badge). A recording that received events in the last two minutes is marked live, with when its page was last heard from ("last seen 40 s ago"), and the **Live now** tab lists only those (`?live=1`, most recently active first). With [Assist](assist.md) on and Holler installed, a live recording has **Offer help**.

`/session-replay/{session}` shows the facts of one recording and the player with its marker list.

| Key | Default | Meaning |
| --- | --- | --- |
| `path` | `session-replay` | The prefix of every package route |
| `domain` | `null` | Serve the routes on one domain only |
| `viewer.enabled` | `true` | `false` removes the two pages; the data routes and the component stay |
| `viewer.middleware` | `['web', 'auth']` | In front of the gate, for the pages and the data routes |
| `viewer.guard` | `null` | The guard whose user is handed to the gate (`null`: the default guard); a plain `auth` in `viewer.middleware` then asks this guard too |
| `viewer.per_page` | `25` | Recordings per page |
| `viewer.user_label` | `email` | The attribute shown for a person, after [`userLabelUsing()`](#naming-people); falls back to `#id`, and to "Guest" |
| `viewer.autoplay` | `false` | Start playing as soon as the player is ready; with `?t=` or `?at=`, from that moment |

With a guard of its own, set the guard; the `auth` middleware follows it (`auth:admin`), so the login and the gate ask the same guard:

```php
'viewer' => [
    'guard' => 'admin',
],
```

A middleware list that names a guard itself (`auth:staff`) is left as it is.

### Naming people

The list, the player page and Assist's pages name a person by `viewer.user_label` (`email`), or `#key` when their model cannot be loaded. Name them your own way with `userLabelUsing()`, which gets the recording and may return null to fall through to the default:

```php
use Packstub\SessionReplay\Models\ReplaySession;

SessionReplay::userLabelUsing(fn (ReplaySession $session): ?string => $session->user?->full_name);
```

On a central console of a database-per-tenant app, the people live in their tenant's database; look each one up there ([Multi-tenant apps](multi-tenancy.md#a-central-console)). In a Filament panel, Filament Session Replay's `SessionReplayPlugin::make()->userLabelUsing()` names them in the panel.

The viewer's own pages are never recorded.

### Content Security Policy

The player rebuilds the recorded page inside an iframe from the `<style>` elements and `style` attributes rrweb recorded, and lays out its own controls with `style` attributes too. A nonce covers none of that: a `style-src` that names a nonce blocks every inline style without one, and browsers ignore `'unsafe-inline'` once a nonce or a hash stands next to it. So the pages a replay is watched on, the built-in viewer and your own page with `<x-session-replay::player>`, need a `style-src` without a nonce and with `'unsafe-inline'`; under a nonce-only policy the player stays blank and the viewer's pages lose their styling:

```
style-src 'self' 'unsafe-inline'
```

With one policy for the whole app, that is the app's policy; with a policy per route group, give the package's routes (everything under `path`) their own. Everything else fits a strict policy: the player's script and stylesheet are served from your origin and carry `Vite::cspNonce()` (`@sessionReplayPlayerAssets` included), the viewer's own stylesheet carries it too, the manifest, chunks and stylesheets are fetched from your origin (`connect-src 'self'`), and the replay runs no script (the iframe is sandboxed without `allow-scripts`), so `script-src` stays as strict as the rest of the app.

## The player

Markers sit on the timeline in their colour and in a list next to the player; a click jumps to one second before the moment.

| Marker | Colour |
| --- | --- |
| `error` | red |
| `request` | orange |
| `console` | amber |
| `rage-click` | purple |
| `navigation` | blue |
| `vital` | green (hidden in the list until its chip is pressed) |
| `custom` | slate |
| `report` | rose |

The controller plays at 1x, 2x, 4x and 8x, skips inactivity and goes full screen.

**Marker details.** A click on a marker also opens its details under the list: what the index stores about it, row by row. A server error shows the exception class, the status, the method and path, its report id and, with `capture.server_errors = 'message'`, the message; a failed request its status and URL; a console marker its arguments; a rage click where it happened; a page its URL and title. Under the rows, **Copy link to this moment** copies the link to that marker's second, **Copy report id** (server errors) copies the id the exception's log lines carry as `session_replay_report`, and **Open in logs** appears when your app says where a marker's log lines are read:

```php
use Packstub\SessionReplay\Facades\SessionReplay;
use Packstub\SessionReplay\Models\ReplayMarker;

SessionReplay::logUrlUsing(fn (ReplayMarker $marker): ?string => is_string($marker->payload['report'] ?? null)
    ? url('/log-viewer?'.http_build_query(['query' => $marker->payload['report']]))
    : null);
```

The closure is called for every marker the player shows and may return `null`; see [Error tracking](error-tracking.md#from-the-replay-to-the-logs) for the report id and more examples.

`?t=83` opens a replay at 1:23:

```
https://app.test/session-replay/0b1c…?t=83
```

`?at=` with a time in milliseconds since the epoch opens it three seconds before that time; the log context's `session_replay_moment` link uses it (see [Error tracking](error-tracking.md)).

**Copy link to this moment**, under the controller, copies that link for the second the replay is at, to paste into a ticket or a chat. It is the page's own URL, so it opens only for someone the gate lets in. On a site served over plain `http://` the browser offers no clipboard and the link is shown to copy by hand.

## Your own page

Embed the player anywhere; the data routes check the gate for that recording on every request.

```blade
<x-session-replay::player :session="$session" />
```

| Prop | Default | Meaning |
| --- | --- | --- |
| `session` | required | A `ReplaySession` or its id |
| `markers` | `true` | Show the marker list next to the player |
| `copy-link` | `true` | Show "Copy link to this moment" under the controller |
| `autoplay` | `viewer.autoplay` | Start playing as soon as the player is ready |
| `assets` | `true` | Include the player's stylesheet and script (once per page) |

Other attributes (`class`, `id`) pass through to the element. To load the player's files yourself, for example in `<head>`:

```blade
<head>
    @sessionReplayPlayerAssets
</head>
<body>
    <x-session-replay::player :session="$session" :assets="false" />
</body>
```

In the browser, `window.SessionReplayPlayer.mount(element, { manifestUrl, autoplay })` mounts a player on an element (it reads `data-manifest` when `manifestUrl` is left out, and `data-autoplay` when `autoplay` is; `autoPlay` is accepted too), `mountAll()` mounts every `[data-session-replay-player]` element, `unmount(element)` stops one and empties its element, and the element dispatches `session-replay:ready` once the player is up. An element you write yourself may also carry `data-markers="false"` (no marker list), `data-copy-link="false"` and `data-labels` (the JSON of `session-replay::player`, the strings in the app's language; English without it):

```js
document.addEventListener('session-replay:ready', (event) => {
    const { player, manifest } = event.detail;

    player.goto(30_000, true); // rrweb-player's API
});
```

With Livewire's `wire:navigate` the player's script runs once per tab (its tag has `data-navigate-once`). On `livewire:navigating` every player on the page is paused and destroyed with its listeners, so a replay watched earlier does not stay in memory; on `livewire:navigated` the players of the new page are mounted.

### Mouse trail and clicks

The player draws where the mouse went as a line that fades over a second and a half, and marks every click with a ring that spreads and a dot that lingers. Both run on the replay's clock: they freeze on pause, keep pace at 2x to 8x, and nothing is drawn for a stretch a seek jumps over. The colour is `--sr-pointer` on the player:

```css
.sr-player {
    --sr-pointer: #f59e0b;
}
```

### Links

`$session->url()` is the recording's page in the built-in viewer. When replays are watched somewhere else (your own page, a panel), say where:

```php
SessionReplay::urlUsing(fn (ReplaySession $session): string => route('support.replays.show', $session));
```

With `viewer.enabled = false` and no `urlUsing()`, `url()` is `null`. The same URL is what the [log context](error-tracking.md) carries.

## Models and scopes

Add the trait to the model people sign in with:

```php
use Packstub\SessionReplay\Concerns\HasSessionReplays;

class User extends Authenticatable
{
    use HasSessionReplays;
}
```

```php
$user->sessionReplays()->latest('started_at')->first()?->url();
```

`ReplaySession` has `user()`, `tenant()` and `impersonator()` (morph relations; `impersonator()` is `null` when [`impersonatorUsing()`](recording.md#who-is-recorded) gave a key, not a model), `chunks()`, `markers()`, and these scopes:

```php
use Packstub\SessionReplay\Models\ReplaySession;

ReplaySession::query()->forUser($user)->withErrors()->latest('started_at')->get();
ReplaySession::query()->forTenant($team)->poorVitals()->count();
```

| Scope | Recordings |
| --- | --- |
| `forUser($user)` | of that person |
| `forTenant($tenant)` | of that workspace |
| `withErrors()` | with at least one `error` or `request` marker |
| `reported()` | where the person reported a problem (`SessionReplay.send()`, a `report` marker) |
| `poorVitals()` | with LCP over 4000 ms, INP over 500 ms or CLS over 0.25 |
| `prunable($days)` | older than the window and not pinned |

Helpers: `durationMs()`, `durationForHumans()` ("4m 12s"), `isLive()` (and the `live()` scope), `lastSeenSeconds()`, `vitalsRating()` (`good`, `needs-improvement`, `poor` or `null`). Filter on markers through the relation:

```php
ReplaySession::query()
    ->whereHas('markers', fn ($query) => $query->where('type', 'request')->where('label', 'like', '%(419)%'))
    ->get();
```

`ReplaySessionStarted` is dispatched when the first batch of a new recording is stored:

```php
use Packstub\SessionReplay\Events\ReplaySessionStarted;

Event::listen(function (ReplaySessionStarted $event): void {
    logger()->info('Recording started', ['url' => $event->session->url()]);
});
```

`ReplayReported` is dispatched once for every problem a person reported with `SessionReplay.send()`, when the batch with it is stored. It carries the recording and the `report` marker (its label and payload), so support can be told with a link:

```php
use Packstub\SessionReplay\Events\ReplayReported;

Event::listen(function (ReplayReported $event): void {
    Notification::route('slack', config('services.slack.support'))
        ->notify(new ProblemReported($event->marker->label, $event->session->url()));
});
```
