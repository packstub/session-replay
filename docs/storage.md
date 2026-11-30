# Storage

The bytes go to a filesystem disk, the index goes to the database.

## The disk

```php
'storage' => [
    'disk' => env('SESSION_REPLAY_DISK', 'local'),
    'directory' => 'session-replay',
],
```

```
session-replay/
├── sessions/
│   └── 0b1c6a0e-…/          one folder per recording
│       ├── 000000.json.gz   one file per uploaded batch, in upload order
│       └── 000001.json.gz
└── assets/
    ├── c8/
    │   └── c87f92ce….css.gz  a stylesheet, named by the SHA-256 of its content
    └── 4f/
        └── 4fa6c27f….json.gz a shared page snapshot, the same way (opt-in, see below)
```

Everything on the disk is gzip. A batch the browser compressed is stored as sent; one that arrived as plain JSON (an older browser, the final batch of a closing page) is compressed by the server, so the disk has one shape. Chunks, stylesheets and shared snapshots are served with `Content-Encoding: gzip`, so the viewer's browser inflates them and PHP only streams.

Use a private disk. On S3 or R2:

```php
// config/filesystems.php
'replays' => [
    'driver' => 's3',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION'),
    'bucket' => env('SESSION_REPLAY_BUCKET'),
    'visibility' => 'private',
],
```

```dotenv
SESSION_REPLAY_DISK=replays
```

The files are always read through the package's gated routes, never through a public URL.

## The tables

| Table | One row per | What it holds |
| --- | --- | --- |
| `replay_sessions` | recording | Who (`user_type`, `user_id`), workspace (`tenant_type`, `tenant_id`), `impersonator_id`, `write_key` (the SHA-256 of the key the browser made with the recording and sends with every upload; an upload without it is refused), `properties`, first URL, user agent, device, viewport, counters (`page_count`, `event_count`, `chunk_count`, `bytes`, `error_count`, `rage_click_count`, `active_ms`), worst vitals (`lcp_ms`, `inp_ms`, `cls`), `pinned`, `truncated`, `started_at`, `last_activity_at`. The id is the UUID the browser generated, stored in lower case. Indexed for a workspace's list by `tenant_type`, `tenant_id`, `started_at`. |
| `replay_chunks` | uploaded batch | `seq`, the file's `path`, `bytes`, `event_count`, first and last event time. Unique per recording and `seq`, which makes a retried upload harmless. A batch's chunk row, markers, counters and snapshot references are written in one transaction, so a batch that failed half way is stored in full when it is retried. |
| `replay_markers` | marker | `type`, `label`, `payload`, `at_ms`. This table is what lets a list filter without opening a file. |
| `replay_assets` | stylesheet or shared snapshot | `hash`, `kind` (`stylesheet` or `snapshot`), `path`, stored and raw size, `last_seen_at`. Stored once, whichever recordings point at it. A shared snapshot whose content is also sent as a stylesheet becomes a stylesheet, and recordings that point at it as a snapshot still get it. |
| `replay_asset_owners` | workspace that sent an asset | `hash`, `tenant_key` (a hash of the workspace's type and key, or of none). Written when a stylesheet or a snapshot arrives with content that matches its hash. A recording may point at an asset only when its own workspace is an owner: a hash learned elsewhere, of another workspace's theme or page, opens nothing, and the first recording of a workspace to meet a stylesheet another workspace stored uploads it once more. |
| `replay_assist_requests` | help request ([Assist](assist.md)) | `status`, `opened_by`, who and workspace, the recording (`replay_session_id`, nullable, moved to the tab's next recording), `secret_hash` (the SHA-256 of the secret the visitor's tab presents), `identity` (a keyed hash of who the token named, salted per request), the agent (`agent_id`, `agent_name`, `agent_avatar`), `call_id`, `message`, `page_url`, the `grants` log, when the page and the agent were last seen, `claimed_at`, `started_at`, `ended_at`, `end_reason`. `lock_key` is unique and set while the request is going, so a recording has one at a time (on SQL Server, which allows one NULL in a unique index, the index is filtered to rows that have a key). |
| `replay_session_assets` | stylesheet or shared snapshot a recording points at | `replay_session_id`, `hash`. What the viewer checks before it serves a stylesheet or a shared snapshot (the hash alone opens nothing), and what keeps either from being pruned while a recording that is left needs it. |

User and tenant keys are stored as strings, so integer, UUID and ULID keys all fit. Chunks, markers, snapshot references and assist requests are removed with their recording by foreign key; deleting a `ReplaySession` model also deletes its folder on the disk.

## Multi-tenant apps

Tell the package which workspace a recording belongs to, and who is who:

```php
use Packstub\SessionReplay\Facades\SessionReplay;

SessionReplay::tenantUsing(fn ($request) => $request->user()?->currentTeam);
SessionReplay::impersonatorUsing(fn ($request) => session('impersonated_by'));
SessionReplay::propertiesUsing(fn ($request) => ['plan' => $request->user()?->currentTeam?->plan]);
SessionReplay::userUsing(fn ($request) => auth('customer')->user());
```

The closures run when the page renders, where the tenant is known (a subdomain, a path segment, a panel). Their results are signed into the token the recorder uploads with, so the ingest route needs no tenancy middleware.

In a **database-per-tenant** app, keep the tables on the central connection, so operators see every workspace in one place and no tenant database grows with recordings:

```dotenv
SESSION_REPLAY_DB_CONNECTION=central
```

```php
'storage' => ['connection' => env('SESSION_REPLAY_DB_CONNECTION')],
'run_migrations' => false,
```

With `run_migrations` off, publish the migrations and run them where your central migrations live:

```bash
php artisan vendor:publish --tag=session-replay-migrations
```

The models and the migrations both follow `storage.connection`.

Keep the files central too, on a disk of their own. Recordings are uploaded in one request and played back in another, and a tenancy package that moves a disk's root per tenant would write them in one place and look for them in another (the player then gets a 404 for every chunk). With [stancl/tenancy](https://tenancyforlaravel.com) that is every disk in `tenancy.filesystem.disks` (`local` and `public` by default, `s3` once you add it), so give the recordings a disk that is not on that list:

```php
// config/filesystems.php
'session-replay' => [
    'driver' => 'local',
    'root' => storage_path('app/private'), // your `local` disk's root, so recordings made so far keep playing
    'throw' => false,
],
```

```dotenv
SESSION_REPLAY_DISK=session-replay
```

On S3 or R2, copy your `s3` entry under a new name instead (same bucket and keys) and point `SESSION_REPLAY_DISK` at it. Run `php artisan config:clear` after the change.

The people stay where they are: the recorded user, the workspace and the impersonator load on their model's own connection, or on the default one when the model declares none. With [stancl/tenancy](https://tenancyforlaravel.com), users that live in each tenant's database are found once tenancy is initialised, so run your tenancy middleware before `auth` on the viewer:

```php
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

'viewer' => ['middleware' => ['web', InitializeTenancyByDomain::class, PreventAccessFromCentralDomains::class, 'auth']],
```

`PreventAccessFromCentralDomains` answers the viewer on your central domain with a 404 instead of stancl's "tenant could not be identified" error. On stancl/tenancy 4 it is `PreventAccessFromUnwantedDomains`, and `ScopeSessions` goes after it, as on your other tenant routes.

Then return the tenant model itself from `tenantUsing()` (not its id: a bare id is dropped), and keep each workspace to its own recordings in both places, the gate for a single recording and `visibleUsing()` for the list. The list rule alone is not enough: the player and its files ask only the gate, and a recording of another workspace would show the person of this workspace who has the same id.

```php
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Packstub\SessionReplay\Models\ReplaySession;

SessionReplay::tenantUsing(fn ($request) => tenant());

Gate::define('viewSessionReplay', function ($user, ?ReplaySession $session = null): bool {
    $tenant = tenant();

    if ($tenant === null || ! $user->is_support) { // is_support: your own rule
        return false;
    }

    // No recording: the gate is asked for the list itself, which visibleUsing() below scopes to the tenant.
    if ($session === null) {
        return true;
    }

    return $session->tenant_type === $tenant->getMorphClass()
        && $session->tenant_id === (string) $tenant->getKey();
});

SessionReplay::visibleUsing(function (Builder $query): void {
    $query->where('tenant_type', tenant()->getMorphClass())
        ->where('tenant_id', (string) tenant()->getKey());
});
```

The upload route needs no tenancy: the token knows the workspace. [Assist](assist.md) is the exception: when a visitor's page picks up a claim, the call is started in the visitor's request and the agent is loaded there, from the tenant's database. Its visitor routes share `ingest.middleware`, so with your users in each tenant's database, initialise tenancy there too:

```php
'ingest' => ['middleware' => [InitializeTenancyByDomain::class]],
```

In a Filament panel, add the tenancy middleware to the panel as persistent middleware (`->middleware([InitializeTenancyByDomain::class, ...], isPersistent: true)`) and use Filament Session Replay 1.2.1 or later, which records the panel's pages with `tenantUsing()`'s workspace when the panel has no Filament tenant of its own.

All of the above runs end to end on stancl/tenancy 3 and 4, with the recordings on a local disk and on S3, in [packstub/session-replay-tenancy](https://github.com/packstub/session-replay-tenancy): two shops with the same user ids, the viewer, a Filament panel and Assist.

## Sizes

A full snapshot of a server-rendered page is mostly stylesheet. Four things keep recordings small:

- **Stylesheets are stored once.** The recorder replaces every stylesheet of `size.dedupe_min_bytes` (2048) or more with a reference to the SHA-256 of its content. The server says which hashes it does not have, and the browser uploads only those. The server checks that the content matches the hash, so a stylesheet can never be stored under a name another recording points at. The player puts the text back before it plays. A deploy that changes your CSS simply adds one file.
- **Attributes the player never uses are dropped** (`size.strip_attributes`): `wire:*`, `x-*`, `@*`, `:*`, `ax-load*`, except `size.keep_attributes` (`x-cloak` and Livewire's `wire:loading*`, `wire:offline*` and `wire:dirty*`, which stylesheets select on).
- **Comments, scripts and head metadata are left out** of snapshots.
- **Mouse, scroll, media and input events are sampled** (`size.sampling`).

Stylesheet deduplication and shared snapshots need `crypto.subtle`, which browsers provide on HTTPS and on `localhost`. Without it stylesheets stay inside the snapshots and everything else works the same.

### Shared snapshots

A full page load stores the whole page, even when the page looks the same for everyone who opens it. For pages like that you can store the snapshot once, the way stylesheets are:

```php
'snapshots' => [
    'share_routes' => ['pricing', 'docs.*', 'login'],
    'share_paths' => ['legal/*'],
],
```

On those pages the recorder hashes the snapshot after masking, attribute stripping and stylesheet deduplication, uploads it once per hash and keeps only the hash in the recording. The player puts the page back before it plays. A page that changes gets a new snapshot next to the old one, so older recordings keep the page they showed. Everything that happens after the page loaded (typing, clicks, a table filling in) is recorded as before. Only a page load is shared: a page reached with `wire:navigate` is stored inside the recording, because its snapshot is numbered after the pages before it and would never match.

Only pages that are identical for every visit share anything. Measured on the store's public pages and a Filament 5 panel (headless Chrome, two visitors, two loads each, the snapshot after the processing above):

| Page | Snapshot (gzip) | Identical across loads | Identical across people |
| --- | --- | --- | --- |
| Storefront home, plugin list, a plugin page, docs index, guides, privacy | 4 to 11 KB | yes | yes |
| A Filament sign-in page (the store's and a panel's) | 5 KB | yes | yes |
| Panel pages: a create form, a table, a kanban board | 11 to 30 KB | yes, with `volatile_ids` | no: the user menu shows the person's name and avatar |

What already keeps two loads apart is taken out before hashing: the CSRF token's meta tag (left out with the other head metadata), hidden inputs' values (CSRF `_token` included), `wire:id` and `wire:snapshot`, and rrweb's node ids, which are numbered in page order and come out the same for the same page. What is left to break a match is what differs on the page itself: a name, a flash message, a timestamp, a table of somebody's data, and ids a script makes up on every load (Filament's dropdown panels, renamed by `snapshots.volatile_ids`). Share a page only when it shows nothing about the person looking at it; a panel page shared anyway only saves space when the same person reloads it.

The upload says nothing about what is stored: the server checks the content against the hash and counts it against the daily limit whether it had the snapshot or not, and answers the same either way. A recording points at a snapshot only when its own workspace sent it (`replay_asset_owners`): a page another workspace shares is uploaded by each workspace that sees it and stored once. The viewer serves a shared snapshot only for a recording that points at it, behind the gate. A browser sends each snapshot once an hour at most, and the final request of a closing page always carries its snapshot inline.

### What to expect

Measured on a Filament 5 panel (a table of 50 rows, a modal form, a create page with a rich editor and a file upload; headless Chrome, everything above switched on). Stored means gzip on the disk.

| What happens on the page | Stored |
| --- | --- |
| The first snapshot of the 50-row table page | 34 KB |
| The Filament stylesheet, once for every recording | 65 KB |
| The page open and nobody touching it | 0.2 KB per minute |
| The same table polling every 2 s (`wire:poll`), a cell changing in every row each time | 8 KB per minute |
| A search or a sort that re-renders the table | 10 to 30 KB each time, by how many rows come back |
| An edit modal (four fields) opened, filled in and saved, the table refreshing behind it | about 16 KB each time |
| A create page opened, a paragraph typed into the rich editor, a file uploaded | about 26 KB, 16 KB of it the page |
| Another page, as a full page load | 8 to 34 KB, the size of its snapshot |
| Another page with `wire:navigate` | the same: the recorder pauses while Livewire swaps the page and stores the new page as a snapshot |

A visit is mostly looking, so whole recordings come out far below the busiest rows: the store's own numbers are 38 KB for a 39-second visit across four storefront pages and 24 KB for two pages of a customer panel. The lab's scripted hands never rest (a search or a sort every two seconds stored 430 KB per minute, a modal every five seconds 160 KB per minute); nobody keeps that up, so read the table per action and let `retention.days` and `sample_rate` set the total.

### Assist

Every time the live view starts, and again on every reconnect (either side reloads, or the agent comes back after leaving), the visitor's page takes one more full snapshot, so the agent's mirror starts from the page as it is. It goes into the stored recording like any other snapshot: expect one extra snapshot's worth per start and reconnect, about the size of the page's first one. Measured on the workbench pages (stored, gzip):

| Page | One extra snapshot |
| --- | --- |
| The Filament 50-row table page (a panel's Orders list) | 37 KB (650 KB before compression) |
| A small plain Blade page (the core workbench) | 1.2 KB (4 KB before compression) |

Stylesheets are not sent again: they are stored once by hash as always, and on the live channel each one goes once per connection. Nothing else of the live view is stored: the mirror, audio, video and screen share go peer to peer and are not kept. A help request is one row in `replay_assist_requests` (about 1 KB with a short grants log).

### Planning disk and database

The recording itself lives on the disk; the database only holds the index, and it stays small:

| Table | A row per | About |
| --- | --- | --- |
| `replay_sessions` | recording | 0.4 KB |
| `replay_chunks` | upload (at most one every `flush_seconds` while something happens, and one per page load or `wire:navigate` page) | 175 bytes |
| `replay_markers` | page view, vital, error, failed request, rage click | 155 bytes |
| `replay_assets` | distinct stylesheet or shared snapshot | 200 bytes |
| `replay_session_assets` | stylesheet or shared snapshot a recording points at | 100 bytes |

In the lab's navigation run (19 page loads in 46 seconds) that came to 55 chunk rows and 75 marker rows, about 21 KB of rows next to 311 KB on the disk.

A page costs about its snapshot, and reading it costs next to nothing, so a rough plan goes by pages. Someone opening four to six pages a minute stores about 65 to 100 KB per minute on the disk, with full page loads or `wire:navigate`, and about 7 KB per minute in the database. That is an estimate scaled from the lab, not a measurement of people: about 5 MB of disk and 0.4 MB of rows per hour of continuous use. With the default 30 days of retention, 100 active hours a month hold about 0.5 GB on the disk and 40 MB in the database. `sample_rate`, `recordWhen()` and `retention.days` are the three dials.

**On the person's side.** The recorder is 32 KB of JavaScript (gzip), loaded with `defer`. With the CPU slowed down four times, the same scripted work with and without the recorder gave the same interaction latency (75th percentile 40 ms and 32 ms with it, 64 ms and 40 ms without it, which is noise) and about one second more main-thread work over 50 seconds of constant clicking. Uploads are compressed off the main thread by the browser (`CompressionStream`).

**Memory.** What the recorder holds is small and short-lived: the events since the last upload (at most `flush_seconds` of them, a long page's snapshot going up at once), the stylesheets' text until the server confirms it has them, and, in mode `on_error`, the window (`on_error.max_buffer_mb`). Batches waiting behind a slow server, or for a retry, wait compressed. Measured the same way (the Filament package's `workbench/lab/memory.mjs`: JS heap, DOM nodes kept alive and the renderer's RSS, with the recorder on and off): on a 50-row table the recorder adds a few MB; on a 500-row table page (6.7 MB of HTML, which Chrome holds at 500 to 700 MB on its own while it polls every two seconds) about 100 MB at the peak and 10 MB after a garbage collection; and a tab that navigates with `wire:navigate` for a minute keeps the same heap with the recorder as without it. Recorder builds before rrweb 2.2.0 (1.0.0 and the betas) grew by one page snapshot per `wire:navigate` for as long as the tab lived, because rrweb kept the buffer of every run it had stopped; that is what a tab left open on a long table all day turned into hundreds of MB.

The lab behind these numbers ships with the Filament package (`workbench/lab/measure.mjs` and `memory.mjs`), so you can run it against your own pages.

## Limits

| Key | Default | What happens at the limit |
| --- | --- | --- |
| `ingest.max_batch_kb` | 1536 | The browser splits a batch that compresses to more; the server answers 413 to a larger upload. A gzip batch that inflates to more than 40 times this is refused (422). A shared snapshot has the same limits; one that is refused stays inside its batch. |
| `ingest.max_session_mb` | 50 | The recording is marked `truncated` and the recorder is told to stop. |
| `ingest.max_asset_kb` | 1536 | The limit on a stylesheet as sent (compressed); it may inflate to eight times this. A larger one is refused and stays missing in the replay. |
| the index next to a batch (`meta`) | 256 KB | The markers, counts and hashes the browser sends next to the events; larger is refused (422), and it counts toward `daily_mb` like the events. At most 200 markers per batch are stored, and 5,000 per recording: past that the counters (errors, rage clicks, vitals) still see every marker, the rows are not written. |
| `ingest.requests_per_minute` | 240 | Uploads per minute, per signed-in person, or per rendered page for guests (a value in the signed token). Never per IP address. The 429 carries `Retry-After` and the recorder waits that long. `null` turns it off. |
| `ingest.global_requests_per_minute` | off | Uploads per minute for the whole app (batches, stylesheets and snapshots together), one cache counter per minute. Past it the answer is 503 with `Retry-After`: the rest of the minute plus up to two minutes at random, so the tabs refused together come back apart; the recorder pauses every upload of the tab for that long and keeps what it has. Counted after the per-person limit, so one person past theirs does not use up everybody's. Set it to what your disk and database take comfortably next to your app's own traffic; with `on_error`, an outage ends with every open tab sending its window. |

**PHP's upload limit.** Both defaults stay under PHP's default `upload_max_filesize` of `2M`; a file above PHP's limit never reaches the package. Typical batches are tens of kilobytes and a typical stylesheet compresses to well under 100 KB. If your `upload_max_filesize` or `post_max_size` is lower than 2M, lower both keys to match; to raise them, raise PHP's limits first.

## Pruning

```bash
php artisan session-replay:prune            # retention.days (default 30)
php artisan session-replay:prune --days=7
```

- Deletes recordings whose last activity is older than the window, one by one, with their files. A recording whose files could not be removed (the disk did not answer) keeps its row and is tried again on the next run, so nothing is left on the disk that the index no longer knows.
- Keeps pinned recordings: `$session->forceFill(['pinned' => true])->save()`.
- Deletes stylesheets that were last referenced before the window and that no recording that is left points at, so a pinned recording keeps its styling for as long as it stays, without keeping every other stylesheet of its day. Recordings made before the references were stored (1.0.0-beta.5 and earlier) point at nothing: while a pinned one of those is left, stylesheets last seen since it started stay too.
- Deletes shared snapshots no recording that is left points at, a day after they were last sent. Sending one again moves that date once it is an hour old, so the batch that points at it always has at least 23 hours to arrive.
- Deletes finished assist requests that never had a recording (a tab that recorded nothing) once they are older than the window; the others go with their recording.
- Refuses a window under one day.

Schedule it daily:

```php
Schedule::command('session-replay:prune')->daily();
```
