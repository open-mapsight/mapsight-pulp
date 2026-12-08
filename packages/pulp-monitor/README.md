# Pulp Monitor

Checks that the files your Pulp jobs publish are fresh and complete. It keeps a sample history, sends outage and recovery alerts, and serves a public status page.

## Features

- **Feeds next to jobs:** Feeds are a `feeds` section in the [pulp-jobs](https://github.com/open-mapsight/mapsight-pulp/tree/main/packages/pulp-jobs) manifest. A feed is not a job. One job can produce several feeds, and a feed can be hidden from the public.
- **Checks:** GeoJSON files (feature count and age), any files (age), HTTP endpoints (status and `Last-Modified`) or your own `Check` class.
- **One writer:** Only `pulp:monitor` writes the history and the alert state. Schedule it as a job. Page views never change what operators and alerts see, and a stopped monitor shows as *stalled* instead of as fresh data.
- **Alerts on streaks:** An outage alert goes out after a number of failed samples in a row, and a recovery alert follows when the feed is back. Feeds of paused jobs stay quiet. Alerts are mails written to an outbox directory, or anything else behind the `AlertTransport` interface.
- **Public status page:** A server-rendered page and a JSON endpoint, without login or JavaScript, in English or German. They list only public feeds and never show file names, check messages or jobs.

## Installation

```bash
composer require mapsight/pulp-monitor
```

Requires PHP 8.3 and `mapsight/pulp-jobs` 1.0 or later.

## Define Feeds

Add a `feeds` list to the jobs manifest:

```json
{
    "jobs": [
        { "name": "parking", "script": "pipelines/parking.php", "calendar": "*:0/5" },
        { "name": "monitor", "class": "OpenMapsight\\pulpmonitor\\MonitorJob", "calendar": "*:0/5" }
    ],
    "feeds": [
        {
            "name": "example-parking",
            "title": "Parking",
            "description": "Free spaces in car parks",
            "job": "parking",
            "public": true,
            "check": { "type": "geojson", "files": "public/parking.geojson", "timestamp": "member:buildTimestamp" },
            "warningAge": "15m",
            "errorAge": "1h",
            "minFeatures": 1,
            "alert": { "after": 3, "recipients": ["data-team@example.org"] }
        },
        {
            "name": "example-tiles",
            "check": { "type": "file", "files": ["tiles/index.json", "tiles/style.json"] },
            "errorAge": "2d",
            "alert": false
        },
        {
            "name": "example-api",
            "check": { "type": "http", "url": "https://data.example.org/api/health", "status": [200, 204], "timeout": "5s" }
        }
    ]
}
```

```php
use OpenMapsight\pulpmonitor\FeedRegistry;

$feeds = FeedRegistry::fromManifest(__DIR__ . '/pulp-jobs.json', jobs: $jobs);
```

| Key | Meaning |
| --- | ------- |
| `name` | Letters, digits, `-` and `_`; also used for file names. |
| `title`, `description` | Shown on the status page and in alerts. The title defaults to the name. |
| `check` | How to look at the output; see below. |
| `warningAge`, `errorAge` | Durations such as `900`, `"15m"` or `"1h 30min"`. Older data is a warning or an error. They need a check with a timestamp. |
| `minFeatures` | Fewer features are an error. It needs a check that counts features. |
| `job` | The pulp-jobs job that produces the feed. With `jobs:`, `fromManifest()` rejects names that are not defined. While the job is paused, the feed raises no alerts. |
| `public` | List the feed on the public status page and JSON (default `false`). |
| `alert` | `false`, or an object with `after` (failed samples in a row, default 2), `on` (`"error"`, the default, or `"warning"`), `recovery` (default `true`) and `recipients`. |

Relative paths resolve against the manifest's directory, or against the `baseDirectory` argument of `fromManifest()`. Unknown keys are rejected, so a typo fails instead of silently turning a check off.

### Checks

| `type` | Keys | Reports |
| ------ | ---- | ------- |
| `geojson` | `files` (a path or a list), `timestamp`: `"mtime"` (default) or `"member:<name>"`, also nested as `"member:metadata.updated"` | Features of all files; the oldest timestamp. A missing file, invalid JSON or a document that is not a FeatureCollection is an error. |
| `file` | `files` | The oldest modification time. |
| `http` | `url`, `method` (`GET` or `HEAD`), `status` (default 200), `headers`, `timeout` (default 10s), `lastModified` | Errors on other statuses or no response. With `"lastModified": true`, the `Last-Modified` header is the timestamp. |
| `class` | `class`, `options` | Whatever the class reports. |

Timestamp members may hold an ISO 8601 date and time or Unix seconds. Relative dates such as `"now"` are not accepted, because they would make a stale file look fresh.

A custom check implements `Check`. `observe()` returns an `Observation` with a timestamp, a feature count and details, or `Observation::failure()`. The manifest constructs it with `options` as its only argument; pass `instantiate:` to `fromManifest()` to build it from a container instead:

```php
use OpenMapsight\pulpmonitor\Check\Check;
use OpenMapsight\pulpmonitor\Observation;

final class QueueCheck implements Check
{
    public function __construct(private array $options) {}

    public function observe(): Observation
    {
        // When the oldest job still waiting in the queue was added.
        $oldest = $this->oldestPendingJob($this->options['queue']);

        return new Observation(timestamp: $oldest);
    }

    public function countsFeatures(): bool { return false; }

    public function hasTimestamp(): bool { return true; }
}
```

### Statuses

Each run turns a check's observation into a sample:

- **error:** the check failed, there are fewer features than `minFeatures`, or the data is older than `errorAge`;
- **warning:** the data is older than `warningAge`;
- **ok:** otherwise.

## Run the Monitor

`pulp:monitor` checks every feed once, records the samples and sends alerts. It fails only when an alert could not be sent; that alert is tried again on the next run. A feed being down is a result, not a failure of the monitor.

Schedule it with pulp-jobs, either as the class job above or as a script:

```json
{ "name": "monitor", "script": "vendor/mapsight/pulp-monitor/bin/pulp-monitor", "arguments": ["pulp:monitor"], "calendar": "*:0/5" }
```

As a class job, the run history shows how many feeds were ok, warning or error, and how many alerts went out. When scheduling `pulp-monitor` as a script job, set `PULP_JOBS_MANIFEST` (and any other path variables) to absolute paths, because `pulp-jobs` runs scripts with the script's directory as working directory.

The `pulp-monitor` binary and `MonitorJob` read the same environment as `pulp-jobs`:

| Variable | Default | |
| -------- | ------- | - |
| `PULP_JOBS_MANIFEST` | (required) | The manifest with `jobs` and `feeds`. |
| `PULP_MONITOR_BASE_DIR` | the manifest's directory | Base for relative feed files. |
| `PULP_MONITOR_STATE_DIR` | `.pulp-monitor` next to the manifest | History and alert state. |
| `PULP_JOBS_STATE_DIR` | `.pulp-jobs` next to the manifest | Read to see paused jobs. |
| `PULP_MONITOR_OUTBOX` | none | Directory for alert mails. Without it, no alerts are sent. |
| `PULP_MONITOR_MAIL_FROM`, `PULP_MONITOR_MAIL_TO` | none | Sender and comma-separated default recipients. |
| `PULP_MONITOR_STALE_AFTER` | `15m` | Time without a monitor run before the status counts as stalled. |
| `PULP_JOBS_TIMEZONE` | PHP's | Time zone for times in alerts and pages. |

```console
$ vendor/bin/pulp-monitor pulp:monitor
$ vendor/bin/pulp-monitor pulp:feeds          # latest recorded status, without checking
$ vendor/bin/pulp-monitor pulp:feeds --json   # the same, with every operator detail
```

### Alerts

The outbox transport writes one RFC 5322 mail per alert, such as `20270115T100000-example-parking-outage-1a2b3c4d.eml`. Files appear atomically, so a mail transfer agent's pickup directory or a small forwarder can deliver them. Feeds with `recipients` use those; the others use `PULP_MONITOR_MAIL_TO`.

For other channels, implement `AlertTransport::send(Alert $alert)` and throw when delivery fails. `Alert::subject()` and `Alert::text()` give a plain-text message.

## Status Page

`StatusPage` serves the public page at its root and the JSON at `/status.json`:

```php
// public/status/index.php, served for every path below /status/
use OpenMapsight\pulpmonitor\Console\Standalone;

require __DIR__ . '/../../vendor/autoload.php';

Standalone::statusPage(getenv(), dirname(__DIR__, 2), ['title' => 'Open data status', 'lang' => 'de'])
    ->serve('/status/');
```

The page has no scripts. Its only inline style is allowed by hash in a strict Content Security Policy. Responses may be cached for a minute, and the JSON allows cross-origin requests. The page and the JSON show each public feed's status, last update, feature count and the last 24 hours of samples. Messages, file names and jobs stay out.

When the monitor's last run is older than `PULP_MONITOR_STALE_AFTER`, the overall status is `stalled`: the samples no longer say anything about the feeds. Set it to a few times the monitor job's interval.

In a framework, build the parts yourself:

```php
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpmonitor\Http\StatusData;
use OpenMapsight\pulpmonitor\Http\StatusPage;
use OpenMapsight\pulpmonitor\Monitor;
use OpenMapsight\pulpmonitor\Store\FileMonitorStore;
use OpenMapsight\pulpmonitor\Transport\OutboxTransport;

$store = new FileMonitorStore('/var/lib/app/monitor');
$monitor = new Monitor($feeds, $store, new OutboxTransport('/var/spool/app-mail', 'monitor@example.org', ['ops@example.org']), $jobStore);

$status = new StatusData($feeds, $store, staleAfter: 900);
$operatorView = $status->build(public: false);  // messages, jobs, failure streaks, limits
$response = (new StatusPage($status))->handle(HttpRequest::fromGlobals('/status/'));
```

## Development

Run `vendor/bin/phpunit --testsuite pulp-monitor` from the monorepo root. The tests use made-up feeds and never touch the network.
