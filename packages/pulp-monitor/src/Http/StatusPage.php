<?php

declare(strict_types=1);

namespace OpenMapsight\pulpmonitor\Http;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpjobs\Http\HttpResponse;
use OpenMapsight\pulpmonitor\Format;

/**
 * The public status page and its JSON: server-rendered, without login, admin chrome or JavaScript.
 * Lists only public feeds and never shows check messages, file names or jobs.
 *
 * Routes below its root: `/` (HTML) and `/status.json`.
 */
final readonly class StatusPage
{
    private const BUCKETS = 48;

    private const TEXTS = [
        'en' => [
            'title' => 'Data status',
            'status.ok' => 'Up to date',
            'status.warning' => 'Delayed',
            'status.error' => 'Unavailable',
            'status.unknown' => 'Not checked yet',
            'status.stalled' => 'Monitoring stalled',
            'summary.ok' => 'All data is up to date.',
            'summary.warning' => 'Some data is delayed.',
            'summary.error' => 'Some data is unavailable.',
            'summary.unknown' => 'Not all data has been checked yet.',
            'summary.stalled' => 'The checks last ran %s ago, so this status may be out of date.',
            'summary.never' => 'The checks have not run yet.',
            'updated' => 'Updated',
            'ago' => '%s ago',
            'features' => 'Features',
            'history' => 'Last %d h: %s%% up to date',
            'history.empty' => 'Last %d h: no checks',
            'checked' => 'Last checked %s.',
            'json' => 'JSON',
            'none' => 'There is no public data to show.',
        ],
        'de' => [
            'title' => 'Datenstatus',
            'status.ok' => 'Aktuell',
            'status.warning' => 'Verzögert',
            'status.error' => 'Nicht verfügbar',
            'status.unknown' => 'Noch nicht geprüft',
            'status.stalled' => 'Prüfung ausgefallen',
            'summary.ok' => 'Alle Daten sind aktuell.',
            'summary.warning' => 'Einige Daten sind verzögert.',
            'summary.error' => 'Einige Daten sind nicht verfügbar.',
            'summary.unknown' => 'Noch nicht alle Daten wurden geprüft.',
            'summary.stalled' => 'Die Prüfung lief zuletzt vor %s; dieser Stand ist eventuell veraltet.',
            'summary.never' => 'Die Prüfung ist noch nicht gelaufen.',
            'updated' => 'Aktualisiert',
            'ago' => 'vor %s',
            'features' => 'Objekte',
            'history' => 'Letzte %d h: %s %% aktuell',
            'history.empty' => 'Letzte %d h: keine Prüfungen',
            'checked' => 'Zuletzt geprüft: %s.',
            'json' => 'JSON',
            'none' => 'Es gibt keine öffentlichen Daten.',
        ],
    ];

    private const STYLE = <<<'CSS'
        :root { color-scheme: light dark; --bg: #fff; --fg: #1c1f24; --muted: #5b6270; --line: #d9dde3; --card: #f6f7f9;
            --ok: #1f7a3d; --warning: #9a6200; --error: #b3261e; --unknown: #6b7280; --none: #e3e6ea; }
        @media (prefers-color-scheme: dark) { :root { --bg: #14161a; --fg: #e8eaee; --muted: #a2a9b5; --line: #2c3038; --card: #1c1f25;
            --ok: #5cc27e; --warning: #e0a63a; --error: #f07167; --unknown: #9aa1ad; --none: #2c3038; } }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--fg); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 52rem; margin: 0 auto; padding: 2rem 1rem 3rem; }
        h1 { font-size: 1.75rem; margin: 0 0 1rem; }
        h2 { font-size: 1.05rem; margin: 0; }
        .summary { margin: 0 0 1.5rem; padding: .75rem 1rem; border-radius: .5rem; background: var(--card); border-left: .35rem solid var(--unknown); }
        .summary--ok { border-color: var(--ok); } .summary--warning { border-color: var(--warning); }
        .summary--error, .summary--stalled { border-color: var(--error); }
        .feeds { list-style: none; margin: 0; padding: 0; display: grid; gap: .75rem; }
        .feed { padding: 1rem; border: 1px solid var(--line); border-radius: .5rem; }
        .feed__head { display: flex; flex-wrap: wrap; gap: .5rem 1rem; justify-content: space-between; align-items: baseline; }
        .feed p { margin: .25rem 0 0; color: var(--muted); }
        .badge { font-weight: 600; white-space: nowrap; }
        .badge::before { content: ""; display: inline-block; width: .6rem; height: .6rem; margin-right: .4rem; border-radius: 50%; background: currentColor; }
        .badge--ok { color: var(--ok); } .badge--warning { color: var(--warning); } .badge--error { color: var(--error); }
        .badge--unknown { color: var(--unknown); }
        dl { display: flex; flex-wrap: wrap; gap: .25rem 1.5rem; margin: .5rem 0 0; }
        dt { color: var(--muted); } dt::after { content: ":"; } dd { margin: 0 0 0 .35rem; }
        dl div { display: flex; }
        .bar { display: block; width: 100%; height: .6rem; margin-top: .75rem; }
        .bar .ok { fill: var(--ok); } .bar .warning { fill: var(--warning); } .bar .error { fill: var(--error); } .bar .none { fill: var(--none); }
        .foot { margin-top: 2rem; color: var(--muted); font-size: .875rem; }
        a { color: inherit; }
        CSS;

    /** @var array<string, string> */
    private array $texts;

    /**
     * @param array{title?: string, lang?: 'en'|'de', intro?: string} $page Page title, language
     *        (`en` or `de`) and an optional introduction.
     * @param ?DateTimeZone $timezone Time zone for displayed times (default: `StatusData`'s, or PHP's).
     */
    public function __construct(
        private StatusData $data,
        private array $page = [],
        private ?DateTimeZone $timezone = null,
    ) {
        $lang = $page['lang'] ?? 'en';
        if (!isset(self::TEXTS[$lang])) {
            throw new InvalidArgumentException(sprintf('The status page speaks "en" and "de", not "%s".', $lang));
        }

        $this->texts = self::TEXTS[$lang];
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return new HttpResponse(405, ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'], 'Use GET.');
        }

        $response = match (rtrim($request->path, '/')) {
            '' => $this->html($request->base),
            '/status.json' => HttpResponse::json(200, $this->data->build(true), [
                'Cache-Control' => 'public, max-age=60',
                'Access-Control-Allow-Origin' => '*',
            ]),
            default => new HttpResponse(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not found.'),
        };

        return $request->method === 'HEAD' ? new HttpResponse($response->status, $response->headers) : $response;
    }

    /**
     * Handles the current request from PHP's globals and sends the response.
     */
    public function serve(string $base): void
    {
        $this->handle(HttpRequest::fromGlobals($base))->send();
    }

    private function html(string $base): HttpResponse
    {
        $status = $this->data->build(true);
        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = $this->page['title'] ?? $this->texts['title'];
        $hours = max(1, (int) round($status['window'] / 3600));
        $generatedAt = $this->displayTime($status['generatedAt']) ?? new DateTimeImmutable('now', $this->displayZone());
        $lastRun = $this->displayTime($status['monitor']['lastRun']);

        $summary = $this->texts['summary.' . $status['status']] ?? $this->texts['summary.unknown'];
        if ($status['status'] === 'stalled') {
            $summary = $lastRun instanceof DateTimeImmutable
                ? sprintf($summary, Format::duration($generatedAt->getTimestamp() - $lastRun->getTimestamp()))
                : $this->texts['summary.never'];
        }

        $items = '';
        foreach ($status['feeds'] as $feed) {
            $items .= $this->feedHtml($feed, $status['window'], $hours, $generatedAt->getTimestamp(), $e);
        }

        $body = sprintf('<h1>%s</h1>', $e($title));
        if (($this->page['intro'] ?? '') !== '') {
            $body .= sprintf('<p>%s</p>', $e($this->page['intro']));
        }

        $body .= sprintf('<p class="summary summary--%s" role="status"><strong>%s</strong></p>', $e($status['status']), $e($summary));
        $body .= $items !== '' ? sprintf('<ul class="feeds">%s</ul>', $items) : sprintf('<p>%s</p>', $e($this->texts['none']));

        $body .= '<p class="foot">';
        if ($lastRun instanceof DateTimeImmutable) {
            $body .= sprintf($e($this->texts['checked']), sprintf('<time datetime="%s">%s</time>', $e($lastRun->format(DATE_RFC3339)), $e($lastRun->format('Y-m-d H:i T')))) . ' ';
        }

        $body .= sprintf('<a href="%s/status.json">%s</a></p>', $e(rtrim($base, '/')), $e($this->texts['json']));

        $html = sprintf(
            "<!doctype html>\n<html lang=\"%s\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>%s</title>\n<style>%s</style>\n</head>\n<body>\n<main>\n%s\n</main>\n</body>\n</html>\n",
            $e($this->page['lang'] ?? 'en'),
            $e($title),
            self::STYLE,
            $body,
        );

        return new HttpResponse(200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'public, max-age=60',
            'Content-Security-Policy' => sprintf(
                "default-src 'none'; style-src 'sha256-%s'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
                base64_encode(hash('sha256', self::STYLE, true)),
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ], $html);
    }

    /**
     * @param array<string, mixed> $feed
     * @param Closure(string): string $e
     */
    private function feedHtml(array $feed, int $window, int $hours, int $end, Closure $e): string
    {
        $status = is_string($feed['status'] ?? null) ? $feed['status'] : 'unknown';
        $html = sprintf(
            '<li class="feed"><div class="feed__head"><h2>%s</h2><span class="badge badge--%s">%s</span></div>',
            $e((string) $feed['title']),
            $e($status),
            $e($this->texts['status.' . $status] ?? $status),
        );

        if (($feed['description'] ?? '') !== '') {
            $html .= sprintf('<p>%s</p>', $e((string) $feed['description']));
        }

        $facts = '';
        $updated = $this->displayTime($feed['updatedAt'] ?? null);
        if ($updated instanceof DateTimeImmutable && is_int($feed['age'] ?? null)) {
            $facts .= sprintf(
                '<div><dt>%s</dt><dd><time datetime="%s" title="%s">%s</time></dd></div>',
                $e($this->texts['updated']),
                $e($updated->format(DATE_RFC3339)),
                $e($updated->format('Y-m-d H:i T')),
                $e(sprintf($this->texts['ago'], Format::duration($feed['age']))),
            );
        }

        if (is_int($feed['features'] ?? null)) {
            $facts .= sprintf('<div><dt>%s</dt><dd>%s</dd></div>', $e($this->texts['features']), $e(number_format($feed['features'], 0, '', ' ')));
        }

        if ($facts !== '') {
            $html .= '<dl>' . $facts . '</dl>';
        }

        return $html . $this->historyHtml($feed['history']['samples'] ?? [], $feed['history']['counts'] ?? [], $window, $hours, $end, $e) . '</li>';
    }

    /**
     * @param list<array{at: string, status: string}> $samples
     * @param array<string, int> $counts
     * @param Closure(string): string $e
     */
    private function historyHtml(array $samples, array $counts, int $window, int $hours, int $end, Closure $e): string
    {
        $total = array_sum($counts);
        if ($total === 0) {
            return sprintf('<p>%s</p>', $e(sprintf($this->texts['history.empty'], $hours)));
        }

        $start = $end - $window;
        $severity = ['none' => -1, 'ok' => 0, 'warning' => 1, 'error' => 2];
        $buckets = array_fill(0, self::BUCKETS, 'none');
        foreach ($samples as $sample) {
            $time = $this->time($sample['at'])?->getTimestamp();
            if ($time === null || $time < $start || !isset($severity[$sample['status']])) {
                continue;
            }

            $index = min(self::BUCKETS - 1, intdiv(($time - $start) * self::BUCKETS, max(1, $window)));
            if ($severity[$sample['status']] > $severity[$buckets[$index]]) {
                $buckets[$index] = $sample['status'];
            }
        }

        $percent = number_format(100 * ($counts['ok'] ?? 0) / $total, ($counts['ok'] ?? 0) === $total ? 0 : 1);
        $label = sprintf($this->texts['history'], $hours, $percent);
        $rects = '';
        foreach ($buckets as $index => $bucket) {
            $rects .= sprintf('<rect class="%s" x="%d" y="0" width="0.8" height="1"/>', $bucket, $index);
        }

        return sprintf(
            '<svg class="bar" viewBox="0 0 %d 1" preserveAspectRatio="none" role="img" aria-label="%s">%s</svg><p>%s</p>',
            self::BUCKETS,
            $e($label),
            $rects,
            $e($label),
        );
    }

    private function displayZone(): DateTimeZone
    {
        return $this->timezone ?? $this->data->timezone() ?? new DateTimeZone(date_default_timezone_get());
    }

    private function displayTime(mixed $value): ?DateTimeImmutable
    {
        return $this->time($value)?->setTimezone($this->displayZone());
    }

    private function time(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }
}
