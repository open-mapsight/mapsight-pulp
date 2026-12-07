<?php

declare(strict_types=1);

namespace OpenMapsight\pulplaravel\Http;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenMapsight\pulpjobs\Http\HttpRequest;
use OpenMapsight\pulpjobs\Http\JobsApi;
use OpenMapsight\pulpjobs\Http\JobsDashboard;

/**
 * Serves the jobs dashboard (page, assets and API) below `pulp-jobs.dashboard.path`.
 *
 * Visitors need the `viewPulpJobs` gate, and `operatePulpJobs` to run, pause and resume jobs. Without
 * a gate definition only the `local` environment gets in.
 */
final readonly class DashboardController
{
    public function __construct(
        private JobsApi $api,
        private Gate $gate,
        private Repository $config,
        private Application $app,
        private UrlGenerator $url,
    ) {}

    public function __invoke(Request $request, ?string $path = null): Response
    {
        $settings = (array) $this->config->get('pulp-jobs.dashboard', []);

        if (!$this->allows((string) ($settings['view_ability'] ?? 'viewPulpJobs'))) {
            return new Response('Forbidden.', 403, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        // From the URL generator, so a root URL forced behind a proxy (`URL::forceRootUrl()`) applies.
        $base = rtrim((string) parse_url($this->url->to(trim((string) ($settings['path'] ?? 'pulp-jobs'), '/')), PHP_URL_PATH), '/');
        $home = (array) ($settings['home'] ?? []);

        $dashboard = new JobsDashboard($this->api, array_filter([
            'title' => (string) ($settings['title'] ?? ''),
            'csrfToken' => $request->hasSession() ? (string) $request->session()->token() : '',
            'homeUrl' => ($home['url'] ?? '') !== '' ? $this->url->to((string) $home['url']) : '',
            'homeLabel' => (string) ($home['label'] ?? ''),
        ], static fn(string $value): bool => $value !== ''));

        $response = $dashboard->handle(
            new HttpRequest(
                $request->getMethod(),
                $path === null ? '/' : '/' . $path,
                $request->query->all(),
                (string) $request->getContent(),
                array_map(static fn(array $values): string => (string) ($values[0] ?? ''), $request->headers->all()),
                $base,
            ),
            $this->allows((string) ($settings['operate_ability'] ?? 'operatePulpJobs')),
        );

        return new Response($response->body, $response->status, $response->headers);
    }

    private function allows(string $ability): bool
    {
        return $this->gate->has($ability) ? $this->gate->allows($ability) : $this->app->environment('local');
    }
}
