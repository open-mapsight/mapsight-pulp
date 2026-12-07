<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs\Http;

/**
 * The jobs dashboard: one page, its assets and the JSON API, below one URL.
 *
 * | Path        | Serves                                                    |
 * | ----------- | --------------------------------------------------------- |
 * | `/`         | The page                                                  |
 * | `/assets/…` | The built interface (Mapsight app shell and jobs UI)      |
 * | `/api/…`    | `JobsApi`                                                 |
 *
 * The host authenticates the visitor first and passes whether they may run, pause and resume jobs.
 * The page loads no inline scripts or styles, so it works under a strict Content Security Policy,
 * which it also sends.
 */
final readonly class JobsDashboard
{
    private const TYPES = [
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'json' => 'application/json',
        'map' => 'application/json',
    ];

    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; object-src 'none'";

    private string $assets;

    /**
     * @param array{title?: string, csrfToken?: string, homeUrl?: string, homeLabel?: string} $page
     *        `title` names the page (default "Pulp Jobs"); `homeUrl` and `homeLabel` add a link back
     *        to the host application; `csrfToken` is sent with every change as `X-CSRF-Token`.
     * @param ?string $assets Directory of the built interface (default: the package's `web/`).
     */
    public function __construct(
        private JobsApi $api,
        private array $page = [],
        ?string $assets = null,
    ) {
        $this->assets = rtrim($assets ?? dirname(__DIR__, 2) . '/web', '/');
    }

    public function handle(HttpRequest $request, bool $canOperate = false): HttpResponse
    {
        $path = ltrim($request->path, '/');

        if ($path === 'api' || str_starts_with($path, 'api/')) {
            return $this->api->handle($request->withPath(substr($path, 3)), $canOperate);
        }

        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return HttpResponse::error(405, 'Use GET.', ['Allow' => 'GET']);
        }

        if ($path === '') {
            return $this->page($request->base);
        }

        if (str_starts_with($path, 'assets/')) {
            return $this->asset(substr($path, 7), $request);
        }

        return new HttpResponse(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not found.');
    }

    /**
     * Serves a request from PHP's globals and sends the response.
     */
    public function serve(string $base, bool $canOperate = false): void
    {
        $this->handle(HttpRequest::fromGlobals($base), $canOperate)->send();
    }

    private function page(string $base): HttpResponse
    {
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = $this->page['title'] ?? 'Pulp Jobs';
        $data = array_filter([
            'api' => 'api/',
            'title' => $title,
            'csrf-token' => $this->page['csrfToken'] ?? null,
            'home-url' => $this->page['homeUrl'] ?? null,
            'home-label' => $this->page['homeLabel'] ?? null,
        ], static fn(?string $value): bool => $value !== null && $value !== '');

        $attributes = '';
        foreach ($data as $name => $value) {
            $attributes .= sprintf(' data-%s="%s"', $name, $escape($value));
        }

        $html = <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <meta name="color-scheme" content="light dark">
              <meta name="referrer" content="no-referrer">
              <meta name="robots" content="noindex">
              <title>{$escape($title)}</title>
              <base href="{$escape(rtrim($base, '/') . '/')}">
              <link rel="stylesheet" href="assets/app-shell/fonts.css">
              <link rel="stylesheet" href="assets/app-shell/app-shell.css">
              <link rel="stylesheet" href="assets/jobs-ui/jobs-ui.css">
              <link rel="modulepreload" href="assets/app-shell/index.js">
              <script type="module" src="assets/jobs-ui/boot.js"></script>
            </head>
            <body>
              <div id="pulp-jobs"{$attributes}></div>
              <noscript>The jobs dashboard needs JavaScript.</noscript>
            </body>
            </html>

            HTML;

        return new HttpResponse(200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ], $html);
    }

    private function asset(string $path, HttpRequest $request): HttpResponse
    {
        $notFound = new HttpResponse(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not found.');
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        $root = realpath($this->assets);
        $file = realpath($this->assets . '/' . $path);

        if ($type === null || $root === false || $file === false || !is_file($file) || !str_starts_with($file, $root . '/')) {
            return $notFound;
        }

        $etag = sprintf('"%x-%x"', (int) filemtime($file), (int) filesize($file));
        $headers = [
            'Content-Type' => $type,
            'Cache-Control' => 'no-cache',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($request->header('If-None-Match') === $etag) {
            return new HttpResponse(304, $headers);
        }

        return new HttpResponse(200, $headers, $request->method === 'HEAD' ? '' : (string) file_get_contents($file));
    }
}
